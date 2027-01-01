<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use ErrorException;
use GdImage;
use RuntimeException;
use SmolCms\Data\Image\GeneratedImageVariants;
use SmolCms\Data\Image\ImageProcessingCandidate;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\File\FileSystemAccessService;
use Throwable;

/**
 * Verifies and reads the original, encodes every variant, and writes the bytes to
 * temporary files. This is the expensive part of the pipeline and deliberately
 * runs outside the database write lock. Partial temporary files are removed when
 * generation fails.
 */
readonly class ImageVariantGenerator
{
    private const int THUMB_MAX_SIZE = 512;
    private const int SAMPLE_MAX_SIZE = 2048;
    private const int DOWNLOAD_MAX_SIZE = 16384;
    private const int VARIANT_QUALITY = 66;

    public function __construct(
        private ImageStorageService $thumbStorage,
        private ImageStorageService $sampleStorage,
        private ImageStorageService $downloadStorage,
        private string $originalStoragePath,
        private FileSystemAccessService $fileSystemAccessService,
        private ImageFileCleanupService $imageFileCleanupService,
    ) {
    }

    public function generate(ImageProcessingCandidate $candidate, ImageEntity $entity): GeneratedImageVariants
    {
        // The file name is the stored checksum plus extension, so the association is
        // verified without reading and hashing the whole original up front. The bytes
        // are read once, only when variants actually need to be generated.
        if ($candidate->fileName !== ImagePathLayout::fileName($candidate->checksum, $candidate->extension)) {
            throw new RuntimeException("Original {$candidate->fileName} does not match its stored checksum.");
        }

        $originalPath = $this->originalStoragePath . '/' . $candidate->fileName;
        $originalContent = $this->fileSystemAccessService->readFile($originalPath);

        $image = $this->decodeOriginal($originalContent, $entity);
        $originalType = ImageType::from($entity->getOriginalExtension());

        $thumb = $this->encodeResizedVariant(
            $image,
            self::THUMB_MAX_SIZE,
            ImageType::AVIF,
            self::VARIANT_QUALITY,
        );
        $sample = $this->encodeResizedVariant(
            $image,
            self::SAMPLE_MAX_SIZE,
            ImageType::WEBP,
            self::VARIANT_QUALITY,
        );
        $download = $this->encodeDownloadVariant($image, $originalType);

        $token = bin2hex(random_bytes(8));
        [$thumbTemporaryPath, $sampleTemporaryPath, $downloadTemporaryPath] = $this->storeTemporaryVariants(
            [
                ['storage' => $this->thumbStorage, 'variant' => $thumb],
                ['storage' => $this->sampleStorage, 'variant' => $sample],
                ['storage' => $this->downloadStorage, 'variant' => $download],
            ],
            $token,
        );

        return new GeneratedImageVariants(
            thumbFilename: $thumb['filename'],
            sampleFilename: $sample['filename'],
            downloadFilename: $download['filename'],
            thumbRelativePath: $thumb['relativePath'],
            sampleRelativePath: $sample['relativePath'],
            downloadRelativePath: $download['relativePath'],
            thumbTemporaryPath: $thumbTemporaryPath,
            sampleTemporaryPath: $sampleTemporaryPath,
            downloadTemporaryPath: $downloadTemporaryPath,
            width: $download['width'],
            height: $download['height'],
            format: $download['format'],
            fileSize: $download['fileSize'],
        );
    }

    /**
     * @return array{content: string, filename: string, relativePath: string}
     */
    private function encodeResizedVariant(GdImage $image, int $maxSize, ImageType $type, int $quality): array
    {
        $resizedImage = ImageResizer::resizeToFit($image, $maxSize, $maxSize);
        $content = GdImageEncoder::encode($resizedImage, $type, $quality);
        return $this->describeVariant($content, $type);
    }

    /**
     * The frontend metadata sidebar shows the download image's dimensions, format and
     * file size, so the entity metadata mirrors the download variant.
     *
     * @return array{
     *     content: string,
     *     filename: string,
     *     relativePath: string,
     *     width: int,
     *     height: int,
     *     format: string,
     *     fileSize: int
     * }
     */
    private function encodeDownloadVariant(GdImage $image, ImageType $originalType): array
    {
        $downloadImage = ImageResizer::resizeToFit($image, self::DOWNLOAD_MAX_SIZE, self::DOWNLOAD_MAX_SIZE);
        [$content, $type] = $this->buildDownloadContent($downloadImage, $originalType);
        $variant = $this->describeVariant($content, $type);

        return [
            'content' => $variant['content'],
            'filename' => $variant['filename'],
            'relativePath' => $variant['relativePath'],
            'width' => imagesx($downloadImage),
            'height' => imagesy($downloadImage),
            'format' => $type->getFileExtension(),
            'fileSize' => strlen($content),
        ];
    }

    /**
     * @return array{content: string, filename: string, relativePath: string}
     */
    private function describeVariant(string $content, ImageType $type): array
    {
        $filename = ImagePathLayout::fileName(hash('sha256', $content), $type->getFileExtension());
        return [
            'content' => $content,
            'filename' => $filename,
            'relativePath' => ImagePathLayout::relativePathForFileName($filename),
        ];
    }

    /**
     * Stores every variant next to its content-addressed destination. Temporary
     * files written before a later store failure are removed.
     *
     * @param list<array{
     *     storage: ImageStorageService,
     *     variant: array{content: string, relativePath: string}
     * }> $variants
     * @return list<string>
     */
    private function storeTemporaryVariants(array $variants, string $token): array
    {
        $temporaryPaths = [];
        try {
            foreach ($variants as $variant) {
                $temporaryPaths[] = $variant['storage']->storeTemporaryBytes(
                    $variant['variant']['content'],
                    $variant['variant']['relativePath'],
                    $token,
                );
            }
        } catch (Throwable $throwable) {
            $this->imageFileCleanupService->deleteTemporaryFiles($temporaryPaths);
            throw $throwable;
        }
        return $temporaryPaths;
    }

    private function decodeOriginal(string $content, ImageEntity $entity): GdImage
    {
        if (ImageDimensions::fromString($content) === null) {
            throw new RuntimeException(
                "Stored original of image {$entity->getId()} has invalid or over-limit dimensions."
            );
        }

        set_error_handler(
            static function (int $severity, string $message, string $file, int $line): never {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }
        );
        try {
            $image = imagecreatefromstring($content);
        } finally {
            restore_error_handler();
        }

        if ($image === false) {
            throw new RuntimeException("Stored original of image {$entity->getId()} is not decodable image data.");
        }
        return GdImageNormalizer::toTruecolor($image);
    }

    /**
     * Re-encodes the download variant in its original format, except PNG which is
     * converted to pixel-lossless WebP as before. GD cannot reliably recover an image's
     * original encoder settings, so use a high JPEG quality (90, not the wasteful 100),
     * lossless WebP, and AVIF quality 75. Re-encoding also removes metadata such as EXIF.
     *
     * @return array{0: string, 1: ImageType} The download bytes and the format they are stored in.
     */
    private function buildDownloadContent(GdImage $downloadImage, ImageType $originalType): array
    {
        return match ($originalType) {
            ImageType::PNG => [GdImageEncoder::encode($downloadImage, ImageType::WEBP, IMG_WEBP_LOSSLESS), ImageType::WEBP],
            ImageType::JPEG => [GdImageEncoder::encode($downloadImage, ImageType::JPEG, 90), ImageType::JPEG],
            ImageType::WEBP => [GdImageEncoder::encode($downloadImage, ImageType::WEBP, IMG_WEBP_LOSSLESS), ImageType::WEBP],
            ImageType::AVIF => [GdImageEncoder::encode($downloadImage, ImageType::AVIF, 75), ImageType::AVIF],
        };
    }
}
