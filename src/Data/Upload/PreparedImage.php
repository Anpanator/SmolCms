<?php

declare(strict_types=1);

namespace SmolCms\Data\Upload;

use SmolCms\Data\Image\ImageType;

/**
 * One upload after the single read/hash/type-detection/decode pass: the original
 * bytes, their checksum, the detected type, and the validated dimensions. The
 * upload service and storage reuse these values instead of reading, hashing, or
 * decoding the content again.
 */
final readonly class PreparedImage
{
    public function __construct(
        public string    $content,
        public string    $checksum,
        public ImageType $imageType,
        public int       $width,
        public int       $height,
    ) {
    }
}
