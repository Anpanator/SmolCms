<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use GdImage;
use SmolCms\Data\Image\ImageType;
use SmolCms\Service\Image\GdImageEncoder;
use SmolCms\TestUtils\SimpleTestCase;

class GdImageEncoderTest extends SimpleTestCase
{
    public function testEncodeProducesDecodableBytesForEveryImageType(): void
    {
        $image = $this->createTestImage();

        $qualityByType = [
            ImageType::PNG->value => 9,
            ImageType::JPEG->value => 90,
            ImageType::AVIF->value => 75,
            ImageType::WEBP->value => 80,
        ];
        foreach (ImageType::cases() as $imageType) {
            $content = GdImageEncoder::encode($image, $imageType, $qualityByType[$imageType->value]);
            $decoded = imagecreatefromstring($content);
            self::assertInstanceOf(GdImage::class, $decoded, "Could not decode {$imageType->value} bytes.");
            self::assertSame(10, imagesx($decoded));
            self::assertSame(10, imagesy($decoded));
        }
    }

    public function testEncodeDoesNotLeakTheOutputBuffer(): void
    {
        $image = $this->createTestImage();
        $levelBefore = ob_get_level();

        $content = GdImageEncoder::encode($image, ImageType::PNG, 9);

        self::assertNotSame('', $content);
        self::assertSame($levelBefore, ob_get_level());
    }

    public function testQualityChangesTheEncodedBytes(): void
    {
        $image = $this->createTestImage();

        $lowQuality = GdImageEncoder::encode($image, ImageType::JPEG, 10);
        $highQuality = GdImageEncoder::encode($image, ImageType::JPEG, 90);

        self::assertNotSame($lowQuality, $highQuality);
    }

    private function createTestImage(): GdImage
    {
        $image = imagecreatetruecolor(10, 10);
        self::assertInstanceOf(GdImage::class, $image);
        imagefill($image, 0, 0, 0x3366CC);

        return $image;
    }
}
