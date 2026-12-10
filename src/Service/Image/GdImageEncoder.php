<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use GdImage;
use RuntimeException;
use SmolCms\Data\Image\ImageType;

/**
 * Encodes a GD image into the bytes of the requested file type. Encoding is
 * done through output buffering so the caller always receives a string.
 */
final class GdImageEncoder
{
    private function __construct()
    {
    }

    /**
     * PNG is lossless and always uses compression level 9; JPEG, AVIF, and
     * WebP use $quality as their lossy quality setting.
     */
    public static function encode(GdImage $image, ImageType $imageType, int $quality): string
    {
        $obLevel = ob_get_level();
        ob_start();
        try {
            $success = match ($imageType) {
                ImageType::PNG => imagepng($image, null, 9),
                ImageType::JPEG => imagejpeg($image, null, $quality),
                ImageType::AVIF => imageavif($image, null, $quality),
                ImageType::WEBP => imagewebp($image, null, $quality),
            };
            $content = ob_get_clean();
        } finally {
            if (ob_get_level() > $obLevel) {
                ob_end_clean();
            }
        }

        if (!$success || $content === false || $content === '') {
            throw new RuntimeException("Failed to encode image as {$imageType->value} with quality $quality.");
        }
        return $content;
    }
}
