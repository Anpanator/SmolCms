<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SmolCms\Data\Image\ImageType;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\StoredImage;

/**
 * ImageStorageService double that writes the original through the real service
 * and then throws, simulating a storage failure after a completed filesystem
 * mutation. The upload pipeline must remove the written original.
 */
readonly class ThrowingAfterWriteImageStorageService extends ImageStorageService
{
    public function __construct(
        string                    $storagePath,
        FileSystemAccessService   $fileSystemAccessService,
        private OriginalWriteFailureHook $hook,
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
        $this->hook->afterOriginalWritten();
        return $stored;
    }
}
