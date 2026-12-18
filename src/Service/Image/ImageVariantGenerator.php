<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use ErrorException;
use GdImage;
use RuntimeException;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\GeneratedImageVariants;
use SmolCms\Data\Image\ImageProcessingCandidate;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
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
        private LoggingService $loggingService,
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

        $thumbImage = ImageResizer::resizeToFit($image, self::THUMB_MAX_SIZE, self::THUMB_MAX_SIZE);
        $thumbContent = GdImageEncoder::encode($thumbImage, ImageType::AVIF, self::VARIANT_QUALITY);

        $sampleImage = ImageResizer::resizeToFit($image, self::SAMPLE_MAX_SIZE, self::SAMPLE_MAX_SIZE);
        $sampleContent = GdImageEncoder::encode($sampleImage, ImageType::WEBP, self::VARIANT_QUALITY);

        $downloadImage = ImageResizer::resizeToFit($image, self::DOWNLOAD_MAX_SIZE, self::DOWNLOAD_MAX_SIZE);
        [$downloadContent, $downloadType] = $this->buildDownloadContent($downloadImage, $originalType);

        // The frontend metadata sidebar shows the download image's dimensions, format and
        // file size, so the entity metadata mirrors the download variant.
        $downloadChecksum = hash('sha256', $downloadContent);
        $downloadExtension = $downloadType->getFileExtension();

        $thumbFilename = ImagePathLayout::fileName(
            hash('sha256', $thumbContent),
            ImageType::AVIF->getFileExtension(),
        );
        $sampleFilename = ImagePathLayout::fileName(
            hash('sha256', $sampleContent),
            ImageType::WEBP->getFileExtension(),
        );
        $downloadFilename = ImagePathLayout::fileName($downloadChecksum, $downloadExtension);

        $thumbRelativePath = ImagePathLayout::relativePathForFileName($thumbFilename);
        $sampleRelativePath = ImagePathLayout::relativePathForFileName($sampleFilename);
        $downloadRelativePath = ImagePathLayout::relativePathForFileName($downloadFilename);
        $token = bin2hex(random_bytes(8));
        $temporaryPaths = [];

        try {
            $thumbTemporaryPath = $this->thumbStorage->storeTemporaryBytes(
                $thumbContent,
                $thumbRelativePath,
                $token,
            );
            $temporaryPaths[] = $thumbTemporaryPath;

            $sampleTemporaryPath = $this->sampleStorage->storeTemporaryBytes(
                $sampleContent,
                $sampleRelativePath,
                $token,
            );
            $temporaryPaths[] = $sampleTemporaryPath;

            $downloadTemporaryPath = $this->downloadStorage->storeTemporaryBytes(
                $downloadContent,
                $downloadRelativePath,
                $token,
            );
            $temporaryPaths[] = $downloadTemporaryPath;
        } catch (Throwable $throwable) {
            $this->deleteTemporaryPaths($temporaryPaths);
            throw $throwable;
        }

        return new GeneratedImageVariants(
            thumbFilename: $thumbFilename,
            sampleFilename: $sampleFilename,
            downloadFilename: $downloadFilename,
            thumbRelativePath: $thumbRelativePath,
            sampleRelativePath: $sampleRelativePath,
            downloadRelativePath: $downloadRelativePath,
            thumbTemporaryPath: $thumbTemporaryPath,
            sampleTemporaryPath: $sampleTemporaryPath,
            downloadTemporaryPath: $downloadTemporaryPath,
            width: imagesx($downloadImage),
            height: imagesy($downloadImage),
            format: $downloadExtension,
            fileSize: strlen($downloadContent),
        );
    }

    /** @param list<string> $paths */
    private function deleteTemporaryPaths(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if ($this->fileSystemAccessService->fileExists($path)) {
                    $this->fileSystemAccessService->deleteFile($path);
                }
            } catch (Throwable $throwable) {
                $this->loggingService->log(
                    LogLevel::WARNING,
                    "Could not delete temporary image file $path: {$throwable->getMessage()}"
                );
            }
        }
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
