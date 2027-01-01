<?php

declare(strict_types=1);

namespace SmolCms\Data\Image;

use InvalidArgumentException;
use SmolCms\Data\Constant\ImageFileVariant;

/**
 * One content-addressed image file on disk and the row fields that can
 * reference it: original files by checksum and extension, generated variants
 * by their recorded filename.
 */
final readonly class ImageFileReference
{
    private function __construct(
        public ImageFileVariant $variant,
        public string $path,
        public string $fileName,
        public ?string $checksum,
        public ?string $extension,
    ) {
    }

    public static function original(string $path, string $checksum, string $extension): self
    {
        return new self(
            variant: ImageFileVariant::ORIGINAL,
            path: $path,
            fileName: $checksum . '.' . $extension,
            checksum: $checksum,
            extension: $extension,
        );
    }

    public static function variant(ImageFileVariant $variant, string $fileName, string $path): self
    {
        if ($variant === ImageFileVariant::ORIGINAL) {
            throw new InvalidArgumentException(
                'Original files are referenced by checksum, not by variant filename.'
            );
        }
        return new self(
            variant: $variant,
            path: $path,
            fileName: $fileName,
            checksum: null,
            extension: null,
        );
    }
}
