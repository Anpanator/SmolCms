<?php
declare(strict_types=1);

namespace SmolCms\Service\Image;

use GdImage;
use RuntimeException;
use SmolCms\Data\Image\ImageType;
use SmolCms\Service\File\FileSystemAccessService;

readonly class ImageStorageService
{
    private const int REENCODE_QUALITY = 100;

    public function __construct(
        private string                  $storagePath,
        private FileSystemAccessService $fileSystemAccessService,
    )
    {
    }

    /**
     * Encodes a GD image as the given type and stores the result under its SHA-256
     * checksum (see ImagePathLayout). Returns the metadata of the stored file.
     */
    public function storeImage(GdImage $image, ImageType $imageType): StoredImage
    {
        $content = GdImageEncoder::encode($image, $imageType, self::REENCODE_QUALITY);
        return $this->storeContent($content, $imageType, imagesx($image), imagesy($image));
    }

    /**
     * Stores the original uploaded bytes without re-encoding them. The caller
     * supplies the already validated dimensions and the checksum it computed, so
     * the upload pipeline never decodes or hashes the same bytes a second time.
     * The image processing worker performs any required re-encoding later.
     */
    public function storeOriginal(
        string    $content,
        ImageType $imageType,
        int       $width,
        int       $height,
        string    $checksum,
    ): StoredImage {
        return $this->storeContent(
            $content,
            $imageType,
            $width,
            $height,
            flat: true,
            checksum: $checksum,
        );
    }

    private function storeContent(
        string $content,
        ImageType $imageType,
        int $width,
        int $height,
        bool $flat = false,
        ?string $checksum = null,
    ): StoredImage
    {
        $checksum ??= hash('sha256', $content);
        $extension = $imageType->getFileExtension();
        $relativePath = $flat
            ? ImagePathLayout::originalRelativePath($checksum, $extension)
            : ImagePathLayout::relativePath($checksum, $extension);
        $this->storeBytes($content, $relativePath);

        return new StoredImage(
            checksum: $checksum,
            filename: ImagePathLayout::fileName($checksum, $extension),
            relativePath: $relativePath,
            width: $width,
            height: $height,
            fileSize: strlen($content),
            type: $imageType,
        );
    }

    /**
     * Writes pre-encoded image bytes at the given relative path below the configured
     * storage path. Creates missing subdirectories and checks them against the
     * directory whitelist. Returns the absolute path of the stored file.
     */
    public function storeBytes(string $content, string $relativePath): string
    {
        $fullPath = $this->storagePath . '/' . $relativePath;
        $subdirectory = dirname($fullPath);
        $this->fileSystemAccessService->ensureDirectory($subdirectory);
        $this->fileSystemAccessService->writeFile($fullPath, $content);
        return $fullPath;
    }

    /**
     * Writes a temporary variant next to its content-addressed destination.
     * The caller moves it into place only inside the database write
     * transaction that records the filename.
     */
    public function storeTemporaryBytes(string $content, string $relativePath, string $token): string
    {
        if (preg_match('/\A[a-zA-Z0-9]{1,32}\z/', $token) !== 1) {
            throw new RuntimeException('Temporary file token contains invalid characters.');
        }
        $fullPath = $this->storagePath . '/' . $relativePath . '.tmp-' . $token;
        $this->fileSystemAccessService->ensureDirectory(dirname($fullPath));
        $this->fileSystemAccessService->writeFile($fullPath, $content);
        return $fullPath;
    }

    /** Moves a previously written temporary variant to its final relative path. */
    public function moveTemporaryFile(string $temporaryPath, string $relativePath): string
    {
        $fullPath = $this->storagePath . '/' . $relativePath;
        $this->fileSystemAccessService->ensureDirectory(dirname($fullPath));
        $this->fileSystemAccessService->moveFile($temporaryPath, $fullPath);
        return $fullPath;
    }

    public function getStoragePath(): string
    {
        return $this->storagePath;
    }

    /** Removes a stored original after a failed upload transaction. */
    public function deleteOriginal(string $checksum, ImageType $imageType): void
    {
        $path = $this->storagePath . '/' . ImagePathLayout::originalRelativePath(
            $checksum,
            $imageType->getFileExtension(),
        );
        if ($this->fileSystemAccessService->fileExists($path)) {
            $this->fileSystemAccessService->deleteFile($path);
        }
    }
}
