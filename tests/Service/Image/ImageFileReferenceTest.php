<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use InvalidArgumentException;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Image\ImageFileReference;
use SmolCms\TestUtils\SimpleTestCase;

class ImageFileReferenceTest extends SimpleTestCase
{
    public function testOriginalReferenceCarriesChecksumExtensionAndStoredName(): void
    {
        $reference = ImageFileReference::original('/private/upload/checksum.png', 'checksum', 'png');

        self::assertSame(ImageFileVariant::ORIGINAL, $reference->variant);
        self::assertSame('/private/upload/checksum.png', $reference->path);
        self::assertSame('checksum.png', $reference->fileName);
        self::assertSame('checksum', $reference->checksum);
        self::assertSame('png', $reference->extension);
    }

    public function testVariantReferenceCarriesVariantFilenameAndPath(): void
    {
        $reference = ImageFileReference::variant(
            ImageFileVariant::THUMB,
            'thumb.avif',
            '/private/thumb/aa/thumb.avif',
        );

        self::assertSame(ImageFileVariant::THUMB, $reference->variant);
        self::assertSame('/private/thumb/aa/thumb.avif', $reference->path);
        self::assertSame('thumb.avif', $reference->fileName);
        self::assertNull($reference->checksum);
        self::assertNull($reference->extension);
    }

    public function testVariantReferenceRejectsOriginalVariant(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Original files are referenced by checksum');

        ImageFileReference::variant(ImageFileVariant::ORIGINAL, 'checksum.png', '/private/upload/checksum.png');
    }
}
