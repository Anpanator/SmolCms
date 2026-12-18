<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use GdImage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Image\ImageType;
use SmolCms\Service\Image\GdImageProcessor;
use SmolCms\TestUtils\SimpleTestCase;

class GdImageProcessorTest extends SimpleTestCase
{
    #[DataProvider('imageTypes')]
    public function testGetType_returnsInjectedType(ImageType $imageType): void
    {
        $testee = new GdImageProcessor($imageType);

        self::assertSame($imageType, $testee->getType());
    }

    public function testConstructor_acceptsStringType(): void
    {
        $testee = new GdImageProcessor(ImageType::WEBP->value);

        self::assertSame(ImageType::WEBP, $testee->getType());
    }

    #[DataProvider('validImages')]
    public function testSanitize_validImage_returnsGdImage(ImageType $imageType, string $imageData): void
    {
        $testee = new GdImageProcessor($imageType);

        $image = $testee->sanitize($imageData);

        self::assertInstanceOf(GdImage::class, $image);
        self::assertGreaterThan(0, imagesx($image));
        self::assertGreaterThan(0, imagesy($image));
    }

    public function testSanitize_palettePng_returnsTruecolor(): void
    {
        $content = self::createPalettePng();
        $decoded = imagecreatefromstring($content);
        self::assertInstanceOf(GdImage::class, $decoded);
        self::assertFalse(imageistruecolor($decoded), 'The fixture must exercise GD palette decoding.');

        $image = (new GdImageProcessor(ImageType::PNG))->sanitize($content);

        self::assertTrue(imageistruecolor($image));
    }

    #[DataProvider('imageTypes')]
    public function testSanitize_invalidImageData_throwsTypeSpecificException(ImageType $imageType): void
    {
        $this->assertMalformedImageRejected(
            new GdImageProcessor($imageType),
            'invalid image data',
            'Invalid ' . strtoupper($imageType->value) . ' image data',
        );
    }

    #[DataProvider('imageTypes')]
    public function testSanitize_emptyImageData_throwsTypeSpecificException(ImageType $imageType): void
    {
        $this->assertMalformedImageRejected(
            new GdImageProcessor($imageType),
            '',
            'Invalid ' . strtoupper($imageType->value) . ' image data',
        );
    }

    /** @return iterable<string, array{ImageType}> */
    public static function imageTypes(): iterable
    {
        foreach (ImageType::cases() as $imageType) {
            yield $imageType->value => [$imageType];
        }
    }

    /** @return iterable<string, array{ImageType, string}> */
    public static function validImages(): iterable
    {
        yield 'png' => [
            ImageType::PNG,
            file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png'),
        ];
        yield 'jpeg' => [
            ImageType::JPEG,
            file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.jpg'),
        ];
        yield 'avif' => [
            ImageType::AVIF,
            file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.avif'),
        ];
        yield 'webp' => [ImageType::WEBP, self::generateWebp(50, 50)];
    }

    private function assertMalformedImageRejected(
        GdImageProcessor $processor,
        string $imageData,
        string $exceptionMessage,
    ): void {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            if ($severity !== E_WARNING) {
                return false;
            }
            $warnings[] = $message;
            return true;
        });
        try {
            try {
                $processor->sanitize($imageData);
                self::fail('Expected malformed image input to be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($exceptionMessage, $exception->getMessage());
            }
        } finally {
            restore_error_handler();
        }

        self::assertNotEmpty($warnings, 'GD should issue a warning for malformed image data.');
        self::assertStringContainsString('imagecreatefromstring', $warnings[0]);
    }

    private static function createPalettePng(): string
    {
        $image = imagecreate(2, 2);
        $color = imagecolorallocate($image, 255, 0, 0);
        imagefill($image, 0, 0, $color);
        $obLevel = ob_get_level();
        ob_start();
        try {
            self::assertTrue(imagepng($image));
            $content = ob_get_clean();
        } finally {
            if (ob_get_level() > $obLevel) {
                ob_end_clean();
            }
        }
        self::assertIsString($content);
        self::assertNotSame('', $content);
        return $content;
    }

    private static function generateWebp(int $width, int $height, int $color = 0xFF0000): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, $color);

        $obLevel = ob_get_level();
        ob_start();
        try {
            $success = imagewebp($image, null, 100);
            $content = ob_get_clean();
        } finally {
            if (ob_get_level() > $obLevel) {
                ob_end_clean();
            }
        }
        if (!$success || $content === false || $content === '') {
            self::fail('Failed to generate test WebP image');
        }
        return $content;
    }
}
