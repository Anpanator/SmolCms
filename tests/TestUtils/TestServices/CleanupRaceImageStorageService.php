<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SmolCms\Data\Image\ImageType;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\StoredImage;

/**
 * ImageStorageService with test hooks at the upload original write, the worker
 * variant write/move, and the failed-upload original unlink.
 */
readonly class CleanupRaceImageStorageService extends ImageStorageService
{
    public function __construct(
        string                  $storagePath,
        FileSystemAccessService $fileSystemAccessService,
        private CleanupRaceHook $hook,
    )
    {
        parent::__construct($storagePath, $fileSystemAccessService);
    }

    public function storeOriginal(
        string    $content,
        ImageType $imageType,
        int       $width,
        int       $height,
        string    $checksum,
    ): StoredImage {
        $stored = parent::storeOriginal($content, $imageType, $width, $height, $checksum);
        $this->hook->afterOriginalStored();
        return $stored;
    }

    public function storeBytes(string $content, string $relativePath): string
    {
        $path = parent::storeBytes($content, $relativePath);
        $this->hook->afterVariantStored($relativePath);
        return $path;
    }

    public function storeTemporaryBytes(string $content, string $relativePath, string $token): string
    {
        $path = parent::storeTemporaryBytes($content, $relativePath, $token);
        $this->hook->afterTemporaryVariantStored($relativePath);
        return $path;
    }

    public function moveTemporaryFile(string $temporaryPath, string $relativePath): string
    {
        $this->hook->beforeVariantMove($relativePath);
        $path = parent::moveTemporaryFile($temporaryPath, $relativePath);
        $this->hook->afterVariantStored($relativePath);
        return $path;
    }

    public function deleteOriginal(string $checksum, ImageType $imageType): void
    {
        $this->hook->beforeDeleteOriginal();
        parent::deleteOriginal($checksum, $imageType);
    }
}
