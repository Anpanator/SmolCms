<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use GdImage;
use RuntimeException;

/**
 * Normalizes GD's palette representation before resizing or encoding.
 * Failure paths release the local image through PHP 8 reference cleanup.
 */
final class GdImageNormalizer
{
    public static function toTruecolor(GdImage $image): GdImage
    {
        if (imageistruecolor($image)) {
            return $image;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $truecolor = imagecreatetruecolor($width, $height);
        if ($truecolor === false) {
            throw new RuntimeException("Could not allocate a truecolor image for {$width}x{$height}.");
        }

        imagealphablending($truecolor, false);
        imagesavealpha($truecolor, true);
        $transparent = imagecolorallocatealpha($truecolor, 0, 0, 0, 127);
        if ($transparent === false || !imagefill($truecolor, 0, 0, $transparent)) {
            unset($truecolor);
            throw new RuntimeException("Could not initialize a truecolor image for {$width}x{$height}.");
        }
        if (!imagecopy($truecolor, $image, 0, 0, 0, 0, $width, $height)) {
            unset($truecolor);
            throw new RuntimeException("Could not copy palette pixels to a truecolor image for {$width}x{$height}.");
        }

        return $truecolor;
    }
}
