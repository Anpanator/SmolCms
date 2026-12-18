<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use GdImage;
use SmolCms\Service\Image\GdImageNormalizer;
use SmolCms\TestUtils\SimpleTestCase;

class GdImageNormalizerTest extends SimpleTestCase
{
    public function testToTruecolorConvertsPaletteImage(): void
    {
        $palette = imagecreate(2, 2);
        self::assertInstanceOf(GdImage::class, $palette);
        $color = imagecolorallocate($palette, 12, 34, 56);
        self::assertIsInt($color);
        self::assertTrue(imagefill($palette, 0, 0, $color));

        $normalized = GdImageNormalizer::toTruecolor($palette);

        self::assertTrue(imageistruecolor($normalized));
        self::assertSame(2, imagesx($normalized));
        self::assertSame(2, imagesy($normalized));
    }

    public function testFailurePathsUseReferenceCleanupInsteadOfDeprecatedApi(): void
    {
        $source = file_get_contents(ROOT_DIR . '/src/Service/Image/GdImageNormalizer.php');
        self::assertIsString($source);

        // Valid GD images cannot reliably force these allocation/copy failures;
        // guard both branches so the obsolete API cannot be reintroduced.
        self::assertStringNotContainsString('imagedestroy(', $source);
        self::assertSame(2, substr_count($source, 'unset($truecolor);'));
    }
}
