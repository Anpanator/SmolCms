<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use GdImage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use RuntimeException;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Image\ImageProcessingCandidate;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\Service\Image\ImagePathLayout;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\ImageVariantGenerator;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageVariantGeneratorTest extends SimpleTestCase
{
    private const string STORAGE_PATH = '/private/upload/test-variant-generator';

    #[Mock(ImageStorageService::class)]
    private ImageStorageService|MockObject $thumbStorage;

    #[Mock(ImageStorageService::class)]
    private ImageStorageService|MockObject $sampleStorage;

    #[Mock(ImageStorageService::class)]
    private ImageStorageService|MockObject $downloadStorage;

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    #[StubAttribute(ImageEntityService::class)]
    private ImageEntityService|Stub $imageEntityService;

    #[StubAttribute(LoggingService::class)]
    private LoggingService|Stub $loggingService;

    private ImageVariantGenerator $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $imageFileCleanupService = new ImageFileCleanupService(
            $this->imageEntityService,
            $this->fileSystemAccessService,
            $this->loggingService,
        );
        $this->testee = new ImageVariantGenerator(
            $this->thumbStorage,
            $this->sampleStorage,
            $this->downloadStorage,
            self::STORAGE_PATH,
            $this->fileSystemAccessService,
            $imageFileCleanupService,
        );
    }

    public function testGenerateReadsOriginalAndReturnsEncodedVariantMetadata(): void
    {
        $content = self::encodePng(24, 16);
        $checksum = hash('sha256', $content);
        $entity = $this->createImage($checksum);
        $candidate = $this->createCandidate($checksum, $entity);
        $storedContent = [];

        $this->fileSystemAccessService->expects(self::once())
            ->method('readFile')
            ->with(self::STORAGE_PATH . '/' . $candidate->fileName)
            ->willReturn($content);
        $this->thumbStorage->expects(self::once())
            ->method('storeTemporaryBytes')
            ->willReturnCallback(
                static function (string $bytes, string $relativePath, string $token) use (&$storedContent): string {
                    $storedContent['thumb'] = $bytes;
                    $storedContent['thumbRelativePath'] = $relativePath;
                    $storedContent['thumbToken'] = $token;
                    return self::STORAGE_PATH . '/thumb/' . $relativePath . '.tmp-' . $token;
                }
            );
        $this->sampleStorage->expects(self::once())
            ->method('storeTemporaryBytes')
            ->willReturnCallback(
                static function (string $bytes, string $relativePath, string $token) use (&$storedContent): string {
                    $storedContent['sample'] = $bytes;
                    $storedContent['sampleRelativePath'] = $relativePath;
                    return self::STORAGE_PATH . '/sample/' . $relativePath . '.tmp-' . $token;
                }
            );
        $this->downloadStorage->expects(self::once())
            ->method('storeTemporaryBytes')
            ->willReturnCallback(
                static function (string $bytes, string $relativePath, string $token) use (&$storedContent): string {
                    $storedContent['download'] = $bytes;
                    $storedContent['downloadRelativePath'] = $relativePath;
                    return self::STORAGE_PATH . '/download/' . $relativePath . '.tmp-' . $token;
                }
            );

        $variants = $this->testee->generate($candidate, $entity);

        self::assertSame('ftyp', substr($storedContent['thumb'], 4, 4));
        self::assertSame('RIFF', substr($storedContent['sample'], 0, 4));
        self::assertSame('WEBP', substr($storedContent['sample'], 8, 4));
        self::assertSame('RIFF', substr($storedContent['download'], 0, 4));
        self::assertSame('WEBP', substr($storedContent['download'], 8, 4));
        self::assertSame(24, $variants->width);
        self::assertSame(16, $variants->height);
        self::assertSame('webp', $variants->format);
        self::assertSame(strlen($storedContent['download']), $variants->fileSize);
        self::assertSame(
            'thumb/' . $storedContent['thumbRelativePath'] . '.tmp-' . $storedContent['thumbToken'],
            substr($variants->thumbTemporaryPath, strlen(self::STORAGE_PATH) + 1),
        );
        self::assertSame(
            [
                $variants->thumbTemporaryPath,
                $variants->sampleTemporaryPath,
                $variants->downloadTemporaryPath,
            ],
            $variants->getTemporaryPaths(),
        );
        self::assertSame(
            ImagePathLayout::relativePathForFileName($variants->thumbFilename),
            $storedContent['thumbRelativePath'],
        );
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\.avif$/', $variants->thumbFilename);
        self::assertSame(
            ImagePathLayout::relativePathForFileName($variants->downloadFilename),
            $storedContent['downloadRelativePath'],
        );
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\.webp$/', $variants->downloadFilename);
    }

    public function testGenerateCleansAlreadyWrittenTemporaryVariantsWhenALaterStoreFails(): void
    {
        $content = self::encodePng(24, 16);
        $checksum = hash('sha256', $content);
        $entity = $this->createImage($checksum);
        $candidate = $this->createCandidate($checksum, $entity);
        $thumbTemporaryPath = self::STORAGE_PATH . '/thumb/ab/thumb.avif.tmp-token';

        $this->fileSystemAccessService->method('readFile')->willReturn($content);
        $this->thumbStorage->expects(self::once())
            ->method('storeTemporaryBytes')
            ->willReturn($thumbTemporaryPath);
        $this->sampleStorage->expects(self::once())
            ->method('storeTemporaryBytes')
            ->willThrowException(new RuntimeException('Simulated sample store failure.'));
        $this->downloadStorage->expects(self::never())->method('storeTemporaryBytes');
        $this->fileSystemAccessService->expects(self::once())
            ->method('fileExists')
            ->with($thumbTemporaryPath)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->with($thumbTemporaryPath);

        try {
            $this->testee->generate($candidate, $entity);
            self::fail('Generation must rethrow the temporary store failure.');
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated sample store failure.', $exception->getMessage());
        }
    }

    public function testGenerateCleansAllEarlierTemporaryVariantsWhenDownloadStoreFails(): void
    {
        $content = self::encodePng(24, 16);
        $checksum = hash('sha256', $content);
        $entity = $this->createImage($checksum);
        $candidate = $this->createCandidate($checksum, $entity);
        $thumbTemporaryPath = self::STORAGE_PATH . '/thumb/aa/thumb.avif.tmp-token';
        $sampleTemporaryPath = self::STORAGE_PATH . '/sample/bb/sample.webp.tmp-token';
        $deletedPaths = [];

        $this->fileSystemAccessService->method('readFile')->willReturn($content);
        $this->thumbStorage->expects(self::once())
            ->method('storeTemporaryBytes')
            ->willReturn($thumbTemporaryPath);
        $this->sampleStorage->expects(self::once())
            ->method('storeTemporaryBytes')
            ->willReturn($sampleTemporaryPath);
        $this->downloadStorage->expects(self::once())
            ->method('storeTemporaryBytes')
            ->willThrowException(new RuntimeException('Simulated download store failure.'));
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('fileExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });

        try {
            $this->testee->generate($candidate, $entity);
            self::fail('Generation must rethrow the temporary store failure.');
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated download store failure.', $exception->getMessage());
        }

        self::assertSame([$thumbTemporaryPath, $sampleTemporaryPath], $deletedPaths);
    }

    public function testGenerateRejectsMissingOrCorruptOriginalWithoutWritingTemporaryFiles(): void
    {
        $content = 'this is not decodable image data';
        $checksum = hash('sha256', $content);
        $entity = $this->createImage($checksum);
        $candidate = $this->createCandidate($checksum, $entity);

        $this->fileSystemAccessService->expects(self::once())
            ->method('readFile')
            ->with(self::STORAGE_PATH . '/' . $candidate->fileName)
            ->willReturn($content);
        $this->thumbStorage->expects(self::never())->method('storeTemporaryBytes');
        $this->sampleStorage->expects(self::never())->method('storeTemporaryBytes');
        $this->downloadStorage->expects(self::never())->method('storeTemporaryBytes');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('invalid or over-limit dimensions');

        $this->testee->generate($candidate, $entity);
    }

    private function createImage(string $checksum): ImageEntity
    {
        return new ImageEntity(
            id: 7,
            userId: 1,
            uploadDate: new DateTime('2026-01-01 00:00:00'),
            status: ImageStatus::PENDING,
            checksum: $checksum,
            originalExtension: 'png',
        );
    }

    private function createCandidate(string $checksum, ImageEntity $entity): ImageProcessingCandidate
    {
        return new ImageProcessingCandidate(
            fileName: ImagePathLayout::fileName($checksum, 'png'),
            checksum: $checksum,
            extension: 'png',
            entities: [$entity],
            uploadDate: $entity->getUploadDate(),
        );
    }

    private static function encodePng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertInstanceOf(GdImage::class, $image);
        imagefilledrectangle($image, 0, 0, $width, $height, 0x336699);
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
}
