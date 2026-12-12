<?php

declare(strict_types=1);

namespace SmolCms\Data\Image;

/**
 * Encoded variants written to temporary files but not yet moved into their
 * content-addressed locations. The download metadata mirrors the download
 * variant because the frontend displays it for the image.
 */
final readonly class GeneratedImageVariants
{
    public function __construct(
        public string $thumbFilename,
        public string $sampleFilename,
        public string $downloadFilename,
        public string $thumbRelativePath,
        public string $sampleRelativePath,
        public string $downloadRelativePath,
        public string $thumbTemporaryPath,
        public string $sampleTemporaryPath,
        public string $downloadTemporaryPath,
        public int $width,
        public int $height,
        public string $format,
        public int $fileSize,
    ) {
    }

    /** @return list<string> */
    public function getTemporaryPaths(): array
    {
        return [
            $this->thumbTemporaryPath,
            $this->sampleTemporaryPath,
            $this->downloadTemporaryPath,
        ];
    }
}
