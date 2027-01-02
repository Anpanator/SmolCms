<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Image\ImageFileReference;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ImageFileCleanupServiceTest extends SimpleTestCase
{
    private const string ORIGINAL_PATH = '/private/upload/test-cleanup/checksum.png';
    private const string THUMB_PATH = '/private/thumb/aa/thumb.avif';
    private const string SAMPLE_PATH = '/private/sample/bb/sample.webp';
    private const string DOWNLOAD_PATH = '/private/download/cc/download.webp';

    #[Mock(ImageEntityService::class)]
    private ImageEntityService|MockObject $imageEntityService;

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    #[Mock(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    private ImageFileCleanupService $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testee = new ImageFileCleanupService(
            $this->imageEntityService,
            $this->fileSystemAccessService,
            $this->loggingService,
        );
    }

    public function testDeleteUnreferencedFilesKeepsSharedOriginalAndVariantReferences(): void
    {
        $original = ImageFileReference::original(self::ORIGINAL_PATH, 'checksum', 'png');
        $thumb = ImageFileReference::variant(ImageFileVariant::THUMB, 'thumb.avif', self::THUMB_PATH);

        $this->imageEntityService->expects(self::once())
            ->method('isInTransaction')
            ->willReturn(false);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('hasOriginalReference')
            ->with('checksum', 'png')
            ->willReturn(true);
        $this->imageEntityService->expects(self::once())
            ->method('hasVariantFilenameReference')
            ->with(ImageFileVariant::THUMB, 'thumb.avif')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::never())->method('fileExists');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');
        $this->loggingService->expects(self::never())->method('log');

        self::assertSame(0, $this->testee->deleteUnreferencedFiles([$original, $thumb], 'skip', 'failed'));
    }

    public function testDeleteUnreferencedOriginalDeletesWhenNoRowReferencesChecksum(): void
    {
        $original = ImageFileReference::original(self::ORIGINAL_PATH, 'checksum', 'png');

        $this->imageEntityService->expects(self::once())
            ->method('isInTransaction')
            ->willReturn(false);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('hasOriginalReference')
            ->with('checksum', 'png')
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::once())
            ->method('fileExists')
            ->with(self::ORIGINAL_PATH)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->with(self::ORIGINAL_PATH);
        $this->loggingService->expects(self::never())->method('log');

        self::assertSame(1, $this->testee->deleteUnreferencedFiles([$original], 'skip', 'failed'));
    }

    /** @return iterable<string, array{ImageFileVariant, string, string}> */
    public static function variantProvider(): iterable
    {
        yield 'thumb' => [ImageFileVariant::THUMB, 'thumb.avif', self::THUMB_PATH];
        yield 'sample' => [ImageFileVariant::SAMPLE, 'sample.webp', self::SAMPLE_PATH];
        yield 'download' => [ImageFileVariant::DOWNLOAD, 'download.webp', self::DOWNLOAD_PATH];
    }

    #[DataProvider('variantProvider')]
    public function testDeleteUnreferencedVariantChecksItsRecordedFilename(
        ImageFileVariant $variant,
        string $fileName,
        string $path,
    ): void {
        $reference = ImageFileReference::variant($variant, $fileName, $path);

        $this->imageEntityService->expects(self::once())
            ->method('isInTransaction')
            ->willReturn(false);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('hasVariantFilenameReference')
            ->with($variant, $fileName)
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::once())
            ->method('fileExists')
            ->with($path)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->with($path);
        $this->loggingService->expects(self::never())->method('log');

        self::assertSame(1, $this->testee->deleteUnreferencedFiles([$reference], 'skip', 'failed'));
    }

    public function testDeleteUnreferencedFilesCallsBeforeDeleteOnlyForUnreferencedFiles(): void
    {
        $referenced = ImageFileReference::variant(ImageFileVariant::THUMB, 'thumb.avif', self::THUMB_PATH);
        $unreferenced = ImageFileReference::variant(ImageFileVariant::SAMPLE, 'sample.webp', self::SAMPLE_PATH);
        $seen = [];

        $this->imageEntityService->expects(self::once())
            ->method('isInTransaction')
            ->willReturn(false);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::exactly(2))
            ->method('hasVariantFilenameReference')
            ->willReturnCallback(static fn(ImageFileVariant $variant): bool => $variant === ImageFileVariant::THUMB);
        $this->fileSystemAccessService->expects(self::once())
            ->method('fileExists')
            ->with(self::SAMPLE_PATH)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->with(self::SAMPLE_PATH);
        $this->loggingService->expects(self::never())->method('log');

        $deleted = $this->testee->deleteUnreferencedFiles(
            [$referenced, $unreferenced],
            'skip',
            'failed',
            static function (ImageFileReference $file) use (&$seen): void {
                $seen[] = $file->path;
            },
        );

        self::assertSame(1, $deleted);
        self::assertSame([self::SAMPLE_PATH], $seen);
    }

    public function testDeleteUnreferencedFilesSkipsWhileOuterTransactionIsOpen(): void
    {
        $reference = ImageFileReference::variant(ImageFileVariant::THUMB, 'thumb.avif', self::THUMB_PATH);

        $this->imageEntityService->expects(self::once())
            ->method('isInTransaction')
            ->willReturn(true);
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->imageEntityService->expects(self::never())->method('hasVariantFilenameReference');
        $this->fileSystemAccessService->expects(self::never())->method('fileExists');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');
        $this->loggingService->expects(self::once())
            ->method('log')
            ->with(LogLevel::WARNING, 'Skipped cleanup because an outer transaction is open.');

        $deleted = $this->testee->deleteUnreferencedFiles(
            [$reference],
            'Skipped cleanup because an outer transaction is open.',
            'failed',
        );
        self::assertSame(0, $deleted);
    }

    public function testDeleteUnreferencedFilesLogsFailedDeletionAndContinues(): void
    {
        $first = ImageFileReference::variant(ImageFileVariant::THUMB, 'first.avif', self::THUMB_PATH);
        $second = ImageFileReference::variant(ImageFileVariant::SAMPLE, 'second.webp', self::SAMPLE_PATH);
        $deletedPaths = [];

        $this->imageEntityService->expects(self::once())
            ->method('isInTransaction')
            ->willReturn(false);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::exactly(2))
            ->method('hasVariantFilenameReference')
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('fileExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                if ($path === self::THUMB_PATH) {
                    throw new RuntimeException('disk failure');
                }
                $deletedPaths[] = $path;
            });
        $this->loggingService->expects(self::once())
            ->method('log')
            ->with(
                LogLevel::WARNING,
                'Could not delete image file ' . self::THUMB_PATH . ': disk failure',
            );

        $deleted = $this->testee->deleteUnreferencedFiles([$first, $second], 'skip', 'failed');

        self::assertSame(1, $deleted);
        self::assertSame([self::SAMPLE_PATH], $deletedPaths);
    }

    public function testDeleteUnreferencedFilesLogsTransactionFailure(): void
    {
        $reference = ImageFileReference::variant(ImageFileVariant::THUMB, 'thumb.avif', self::THUMB_PATH);

        $this->imageEntityService->expects(self::once())
            ->method('isInTransaction')
            ->willReturn(false);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willThrowException(new RuntimeException('database is locked'));
        $this->fileSystemAccessService->expects(self::never())->method('fileExists');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');
        $this->loggingService->expects(self::once())
            ->method('log')
            ->with(LogLevel::WARNING, 'Could not clean up variants: database is locked');

        self::assertSame(
            0,
            $this->testee->deleteUnreferencedFiles([$reference], 'skip', 'Could not clean up variants'),
        );
    }

    public function testDeleteTemporaryFilesDeletesExistingFilesAndLogsFailures(): void
    {
        $first = '/private/thumb/aa/first.tmp';
        $second = '/private/thumb/bb/second.tmp';
        $third = '/private/thumb/cc/third.tmp';
        $deletedPaths = [];

        $this->imageEntityService->expects(self::never())->method('isInTransaction');
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('fileExists')
            ->willReturnCallback(static fn(string $path): bool => $path !== $third);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use ($first, &$deletedPaths): void {
                if ($path === $first) {
                    throw new RuntimeException('read-only filesystem');
                }
                $deletedPaths[] = $path;
            });
        $this->loggingService->expects(self::once())
            ->method('log')
            ->with(LogLevel::WARNING, 'Could not delete image file ' . $first . ': read-only filesystem');

        $this->testee->deleteTemporaryFiles([$first, $second, $third]);

        self::assertSame([$second], $deletedPaths);
    }

    public function testDeleteFileIfExistsReportsMissingFilesWithoutLogging(): void
    {
        $this->imageEntityService->expects(self::never())->method('isInTransaction');
        $this->fileSystemAccessService->expects(self::once())
            ->method('fileExists')
            ->with(self::THUMB_PATH)
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');
        $this->loggingService->expects(self::never())->method('log');

        self::assertFalse($this->testee->deleteFileIfExists(self::THUMB_PATH));
    }
}
