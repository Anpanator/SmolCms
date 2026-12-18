<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use GdImage;
use RuntimeException;

/**
 * Normalizes GD's palette representation before resizing or encoding.
 * Failure paths release the local image through PHP 8 reference cleanup.
 */
class GdImageNormalizer
{
    public static function toTruecolor(GdImage $image): GdImage
    {
        if (imageistruecolor($image)) {
            return $image;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $truecolor = static::createTruecolor($width, $height);
        if ($truecolor === false) {
            throw new RuntimeException("Could not allocate a truecolor image for {$width}x{$height}.");
        }

        if (!static::initializeTruecolor($truecolor)) {
            unset($truecolor);
            throw new RuntimeException("Could not initialize a truecolor image for {$width}x{$height}.");
        }
        if (!static::copyTruecolor($truecolor, $image, $width, $height)) {
            unset($truecolor);
            throw new RuntimeException("Could not copy palette pixels to a truecolor image for {$width}x{$height}.");
        }

        return $truecolor;
    }

    protected static function createTruecolor(int $width, int $height): GdImage|false
    {
        return imagecreatetruecolor($width, $height);
    }

    protected static function initializeTruecolor(GdImage $image): bool
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        return $transparent !== false && imagefill($image, 0, 0, $transparent);
    }

    protected static function copyTruecolor(
        GdImage $truecolor,
        GdImage $palette,
        int $width,
        int $height,
    ): bool {
        return imagecopy($truecolor, $palette, 0, 0, 0, 0, $width, $height);
    }
}
