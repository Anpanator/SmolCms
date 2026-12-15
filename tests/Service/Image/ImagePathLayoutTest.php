<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\Image\ImagePathLayout;
use SmolCms\TestUtils\SimpleTestCase;

class ImagePathLayoutTest extends SimpleTestCase
{
    private const string CHECKSUM = 'ab89d3c4d1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b1c2d3e4f5a6b7c8';

    public function testFileName_buildsChecksumExtensionName(): void
    {
        self::assertSame(self::CHECKSUM . '.png', ImagePathLayout::fileName(self::CHECKSUM, 'png'));
    }

    public function testRelativePath_prefixesTwoCharSubdirectory(): void
    {
        self::assertSame(
            'ab/' . self::CHECKSUM . '.jpeg',
            ImagePathLayout::relativePath(self::CHECKSUM, 'jpeg')
        );
    }

    public function testOriginalRelativePathIsFlat(): void
    {
        self::assertSame(
            self::CHECKSUM . '.jpeg',
            ImagePathLayout::originalRelativePath(self::CHECKSUM, 'jpeg'),
        );
    }

    public function testFileName_shortChecksum_throwsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Checksum must be at least 2 characters long.');

        ImagePathLayout::fileName('a', 'png');
    }

    public function testFileName_emptyExtension_throwsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Extension must not be empty.');

        ImagePathLayout::fileName(self::CHECKSUM, '');
    }

    public static function pathSeparatorProvider(): array
    {
        return [
            'forward slash' => ['../' . self::CHECKSUM . '.png'],
            'backslash' => ['..\\' . self::CHECKSUM . '.png'],
        ];
    }

    #[DataProvider('pathSeparatorProvider')]
    public function testRelativePathForFileName_rejectsPathSeparators(string $fileName): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('File name must be a basename without path separators.');

        ImagePathLayout::relativePathForFileName($fileName);
    }

    public static function storedFileNameProvider(): array
    {
        return [
            'png' => [self::CHECKSUM . '.png'],
            'jpeg' => [self::CHECKSUM . '.jpeg'],
            'avif' => [self::CHECKSUM . '.avif'],
            'webp' => [self::CHECKSUM . '.webp'],
        ];
    }

    #[DataProvider('storedFileNameProvider')]
    public function testRelativePathForFileName_acceptsStoredFileNames(string $fileName): void
    {
        self::assertSame(
            substr($fileName, 0, ImagePathLayout::SUBDIR_PREFIX_LENGTH) . '/' . $fileName,
            ImagePathLayout::relativePathForFileName($fileName),
        );
    }

    public function testIsStoredFileName_acceptsValidStoredImageNames(): void
    {
        self::assertTrue(ImagePathLayout::isStoredFileName(self::CHECKSUM . '.png'));
        self::assertTrue(ImagePathLayout::isStoredFileName(self::CHECKSUM . '.jpeg'));
        self::assertTrue(ImagePathLayout::isStoredFileName(self::CHECKSUM . '.avif'));
        self::assertTrue(ImagePathLayout::isStoredFileName(self::CHECKSUM . '.webp'));
    }

    public function testIsStoredFileName_rejectsNonStoredNames(): void
    {
        self::assertFalse(ImagePathLayout::isStoredFileName(self::CHECKSUM . '.avif.tmp-token'));
        self::assertFalse(ImagePathLayout::isStoredFileName(strtoupper(self::CHECKSUM) . '.png'));
        self::assertFalse(ImagePathLayout::isStoredFileName(self::CHECKSUM . '.gif'));
        self::assertFalse(ImagePathLayout::isStoredFileName('aa/' . self::CHECKSUM . '.png'));
    }

    public function testIsTemporaryFileName_acceptsTemporaryVariantNames(): void
    {
        self::assertTrue(ImagePathLayout::isTemporaryFileName(self::CHECKSUM . '.avif.tmp-0123456789abcdef'));
        self::assertTrue(ImagePathLayout::isTemporaryFileName(self::CHECKSUM . '.webp.tmp-AbC123'));
        self::assertTrue(ImagePathLayout::isTemporaryFileName(self::CHECKSUM . '.jpeg.tmp-' . str_repeat('a', 32)));
    }

    public static function nonTemporaryFileNameProvider(): array
    {
        return [
            'final variant' => [self::CHECKSUM . '.avif'],
            'empty' => [''],
            'uppercase checksum' => [strtoupper(self::CHECKSUM) . '.avif.tmp-token'],
            'unsupported extension' => [self::CHECKSUM . '.gif.tmp-token'],
            'missing token' => [self::CHECKSUM . '.avif.tmp-'],
            'invalid token character' => [self::CHECKSUM . '.avif.tmp-token_1'],
            'token too long' => [self::CHECKSUM . '.avif.tmp-' . str_repeat('a', 33)],
            'extra suffix' => [self::CHECKSUM . '.avif.tmp-token.extra'],
            'path separator' => ['aa/' . self::CHECKSUM . '.avif.tmp-token'],
        ];
    }

    #[DataProvider('nonTemporaryFileNameProvider')]
    public function testIsTemporaryFileName_rejectsOtherNames(string $fileName): void
    {
        self::assertFalse(ImagePathLayout::isTemporaryFileName($fileName));
    }

    public static function malformedStoredFileNameProvider(): array
    {
        return [
            'parent directory' => ['..'],
            'dot-prefixed segment' => ['..abc'],
            'leading dot' => ['.' . self::CHECKSUM . '.png'],
            'hidden name' => ['.hidden'],
            'empty' => [''],
            'single character' => ['a'],
            'short checksum' => ['abc.png'],
            'long checksum' => [self::CHECKSUM . '0.png'],
            'uppercase checksum' => [strtoupper(self::CHECKSUM) . '.png'],
            'non-hex checksum' => [str_repeat('z', 64) . '.png'],
            'missing extension' => [self::CHECKSUM],
            'uppercase extension' => [self::CHECKSUM . '.PNG'],
            'unsupported extension' => [self::CHECKSUM . '.gif'],
            'extra dot' => [self::CHECKSUM . '.png.jpg'],
            'space in name' => [self::CHECKSUM . ' .png'],
            'non-ascii extension' => [self::CHECKSUM . '.pñg'],
        ];
    }

    #[DataProvider('malformedStoredFileNameProvider')]
    public function testRelativePathForFileName_rejectsMalformedStoredFileNames(string $fileName): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('File name must be a stored image name');

        ImagePathLayout::relativePathForFileName($fileName);
    }
}
