<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use GdImage;
use RuntimeException;
use SmolCms\Service\Image\GdImageNormalizer;
use SmolCms\TestUtils\SimpleTestCase;
use WeakReference;

class GdImageNormalizerTest extends SimpleTestCase
{
    public function testToTruecolorConvertsPaletteImage(): void
    {
        $palette = $this->createPalette();

        $normalized = GdImageNormalizer::toTruecolor($palette);

        self::assertTrue(imageistruecolor($normalized));
        self::assertSame(2, imagesx($normalized));
        self::assertSame(2, imagesy($normalized));
    }

    public function testInitializationFailureReleasesAllocatedImage(): void
    {
        $this->assertFailureReleasesAllocatedImage(
            InitializationFailureGdImageNormalizer::class,
            'Could not initialize a truecolor image for 2x2.',
        );
    }

    public function testCopyFailureReleasesAllocatedImage(): void
    {
        $this->assertFailureReleasesAllocatedImage(
            CopyFailureGdImageNormalizer::class,
            'Could not copy palette pixels to a truecolor image for 2x2.',
        );
    }

    protected function tearDown(): void
    {
        FailureInjectingGdImageNormalizer::$allocated = null;
        FailureInjectingGdImageNormalizer::$allocatedWasAliveAtFailure = false;
        parent::tearDown();
    }

    /** @param class-string<GdImageNormalizer> $normalizerClass */
    private function assertFailureReleasesAllocatedImage(
        string $normalizerClass,
        string $expectedMessage,
    ): void {
        FailureInjectingGdImageNormalizer::$allocated = null;
        FailureInjectingGdImageNormalizer::$allocatedWasAliveAtFailure = false;
        $palette = $this->createPalette();

        try {
            $normalizerClass::toTruecolor($palette);
            self::fail('The injected GD operation failure must throw an exception.');
        } catch (RuntimeException $exception) {
            self::assertSame($expectedMessage, $exception->getMessage());
        }

        self::assertTrue(
            FailureInjectingGdImageNormalizer::$allocatedWasAliveAtFailure,
            'The allocated image must exist when the failure is injected.',
        );
        $reference = FailureInjectingGdImageNormalizer::$allocated;
        self::assertInstanceOf(WeakReference::class, $reference);
        self::assertNull(
            $reference->get(),
            'The allocated truecolor image must be released after the failure.',
        );
        self::assertFalse(imageistruecolor($palette), 'The source palette image must remain usable.');
        self::assertSame(2, imagesx($palette));
    }

    private function createPalette(): GdImage
    {
        $palette = imagecreate(2, 2);
        self::assertInstanceOf(GdImage::class, $palette);
        $color = imagecolorallocate($palette, 12, 34, 56);
        self::assertIsInt($color);
        self::assertTrue(imagefill($palette, 0, 0, $color));
        return $palette;
    }
}

/** Captures the allocated image weakly while retaining real GD allocation. */
abstract class FailureInjectingGdImageNormalizer extends GdImageNormalizer
{
    public static ?WeakReference $allocated = null;
    public static bool $allocatedWasAliveAtFailure = false;

    protected static function recordFailure(): void
    {
        self::$allocatedWasAliveAtFailure = self::$allocated?->get() instanceof GdImage;
    }

    protected static function createTruecolor(int $width, int $height): GdImage|false
    {
        $image = parent::createTruecolor($width, $height);
        self::$allocated = $image === false ? null : WeakReference::create($image);
        return $image;
    }
}

final class InitializationFailureGdImageNormalizer extends FailureInjectingGdImageNormalizer
{
    protected static function initializeTruecolor(GdImage $image): bool
    {
        self::recordFailure();
        return false;
    }
}

final class CopyFailureGdImageNormalizer extends FailureInjectingGdImageNormalizer
{
    protected static function copyTruecolor(
        GdImage $truecolor,
        GdImage $palette,
        int $width,
        int $height,
    ): bool {
        self::recordFailure();
        return false;
    }
}
