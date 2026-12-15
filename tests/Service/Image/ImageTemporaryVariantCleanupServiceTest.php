<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use RuntimeException;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\ImageTemporaryVariantCleanupService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageTemporaryVariantCleanupServiceTest extends SimpleTestCase
{
    private const string THUMB_PATH = '/private/test-variant-cleanup/thumb';
    private const string SAMPLE_PATH = '/private/test-variant-cleanup/sample';
    private const string DOWNLOAD_PATH = '/private/test-variant-cleanup/download';

    #[StubAttribute(ImageStorageService::class)]
    private ImageStorageService|Stub $thumbStorage;

    #[StubAttribute(ImageStorageService::class)]
    private ImageStorageService|Stub $sampleStorage;

    #[StubAttribute(ImageStorageService::class)]
    private ImageStorageService|Stub $downloadStorage;

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    #[Mock(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    private ImageTemporaryVariantCleanupService $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->thumbStorage->method('getStoragePath')->willReturn(self::THUMB_PATH);
        $this->sampleStorage->method('getStoragePath')->willReturn(self::SAMPLE_PATH);
        $this->downloadStorage->method('getStoragePath')->willReturn(self::DOWNLOAD_PATH);
        $this->testee = new ImageTemporaryVariantCleanupService(
            $this->thumbStorage,
            $this->sampleStorage,
            $this->downloadStorage,
            $this->fileSystemAccessService,
            $this->loggingService,
        );
    }

    public function testCleanupTemporaryFilesDeletesStaleTemporaryVariantsAcrossVariantStores(): void
    {
        $thumbTemp = hash('sha256', 'thumb') . '.avif.tmp-0123456789abcdef';
        $thumbFinal = hash('sha256', 'thumb-final') . '.avif';
        $sampleTemp = hash('sha256', 'sample') . '.webp.tmp-AbC123';
        $downloadTemp = hash('sha256', 'download') . '.webp.tmp-0000';
        $expectedDeleted = [
            self::THUMB_PATH . '/aa/' . $thumbTemp,
            self::SAMPLE_PATH . '/bb/' . $sampleTemp,
            self::DOWNLOAD_PATH . '/cc/' . $downloadTemp,
        ];
        $directoriesByPath = [
            self::THUMB_PATH => ['aa', 'not-a-shard'],
            self::SAMPLE_PATH => ['bb'],
            self::DOWNLOAD_PATH => ['cc'],
        ];
        $filesByPath = [
            self::THUMB_PATH . '/aa' => [$thumbTemp, $thumbFinal, 'notes.txt'],
            self::SAMPLE_PATH . '/bb' => [$sampleTemp],
            self::DOWNLOAD_PATH . '/cc' => [$downloadTemp],
        ];
        $deletedPaths = [];
        $logEntries = [];

        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('directoryExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('listDirectories')
            ->willReturnCallback(static fn(string $path): array => $directoriesByPath[$path]);
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('listFiles')
            ->willReturnCallback(static function (string $path) use ($filesByPath): array {
                self::assertArrayHasKey($path, $filesByPath);
                return $filesByPath[$path];
            });
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('deleteFileIfExists')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): bool {
                $deletedPaths[] = $path;
                return true;
            });
        $this->loggingService->expects(self::exactly(3))
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $this->testee->cleanupTemporaryFiles(10);

        self::assertSame($expectedDeleted, $deletedPaths);
        self::assertCount(3, $logEntries);
        foreach ($expectedDeleted as $index => $path) {
            self::assertSame(LogLevel::WARNING, $logEntries[$index][0]);
            self::assertStringContainsString('Stale temporary image variant ' . $path, $logEntries[$index][1]);
            self::assertStringContainsString('interrupted worker', $logEntries[$index][1]);
        }
    }

    public function testCleanupTemporaryFilesIgnoresNonTemporaryFileNames(): void
    {
        $temp = hash('sha256', 'valid') . '.avif.tmp-token';
        $files = [
            $temp,
            hash('sha256', 'final') . '.avif',
            hash('sha256', 'wrong-extension') . '.gif.tmp-token',
            hash('sha256', 'bad-token') . '.webp.tmp-bad_token',
            'notes.txt',
        ];

        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('directoryExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('listDirectories')
            ->willReturnOnConsecutiveCalls(['aa'], [], []);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->with(self::THUMB_PATH . '/aa')
            ->willReturn($files);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFileIfExists')
            ->with(self::THUMB_PATH . '/aa/' . $temp)
            ->willReturn(true);
        $this->loggingService->expects(self::once())->method('log');

        $this->testee->cleanupTemporaryFiles(10);
    }

    public function testCleanupTemporaryFilesRespectsBatchLimitAcrossStoresAndShards(): void
    {
        $first = hash('sha256', 'first') . '.avif.tmp-first';
        $second = hash('sha256', 'second') . '.avif.tmp-second';
        $deletedPaths = [];

        $this->fileSystemAccessService->expects(self::once())
            ->method('directoryExists')
            ->with(self::THUMB_PATH)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listDirectories')
            ->with(self::THUMB_PATH)
            ->willReturn(['aa', 'bb']);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->with(self::THUMB_PATH . '/aa')
            ->willReturn([$first, $second]);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('deleteFileIfExists')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): bool {
                $deletedPaths[] = $path;
                return true;
            });
        $this->loggingService->expects(self::exactly(2))->method('log');

        $this->testee->cleanupTemporaryFiles(2);

        self::assertSame(
            [
                self::THUMB_PATH . '/aa/' . $first,
                self::THUMB_PATH . '/aa/' . $second,
            ],
            $deletedPaths,
        );
    }

    public function testCleanupTemporaryFilesLogsDeletionFailureAndContinues(): void
    {
        $failing = hash('sha256', 'failing') . '.avif.tmp-failing';
        $second = hash('sha256', 'second') . '.avif.tmp-second';
        $deletedPaths = [];
        $logEntries = [];

        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('directoryExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('listDirectories')
            ->willReturnOnConsecutiveCalls(['aa'], [], []);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->willReturn([$failing, $second]);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('deleteFileIfExists')
            ->willReturnCallback(static function (string $path) use (
                $failing,
                &$deletedPaths,
            ): bool {
                if (str_ends_with($path, $failing)) {
                    throw new RuntimeException('permission denied');
                }
                $deletedPaths[] = $path;
                return true;
            });
        $this->loggingService->expects(self::exactly(2))
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $this->testee->cleanupTemporaryFiles(10);

        self::assertSame([self::THUMB_PATH . '/aa/' . $second], $deletedPaths);
        self::assertSame(LogLevel::WARNING, $logEntries[0][0]);
        self::assertStringContainsString(
            'Could not delete stale temporary image variant ' . self::THUMB_PATH . '/aa/' . $failing,
            $logEntries[0][1],
        );
        self::assertStringContainsString('permission denied', $logEntries[0][1]);
        self::assertStringContainsString('Stale temporary image variant', $logEntries[1][1]);
        self::assertStringContainsString(self::THUMB_PATH . '/aa/' . $second, $logEntries[1][1]);
    }

    public function testCleanupTemporaryFilesLogsScanFailureAndContinuesWithOtherStores(): void
    {
        $sampleTemp = hash('sha256', 'sample') . '.webp.tmp-token';
        $deletedPaths = [];
        $logEntries = [];

        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('directoryExists')
            ->willReturnCallback(static function (string $path): bool {
                if ($path === self::THUMB_PATH) {
                    throw new FileAccessException('scan failure');
                }
                return true;
            });
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('listDirectories')
            ->willReturnOnConsecutiveCalls(['aa'], []);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->with(self::SAMPLE_PATH . '/aa')
            ->willReturn([$sampleTemp]);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFileIfExists')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): bool {
                $deletedPaths[] = $path;
                return true;
            });
        $this->loggingService->expects(self::exactly(2))
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $this->testee->cleanupTemporaryFiles(10);

        self::assertSame([self::SAMPLE_PATH . '/aa/' . $sampleTemp], $deletedPaths);
        self::assertStringContainsString('Could not scan temporary image variants in ' . self::THUMB_PATH, $logEntries[0][1]);
        self::assertStringContainsString('scan failure', $logEntries[0][1]);
        self::assertStringContainsString('Stale temporary image variant', $logEntries[1][1]);
    }

    public function testCleanupTemporaryFilesSkipsMissingStoreDirectories(): void
    {
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('directoryExists')
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::never())->method('listDirectories');
        $this->fileSystemAccessService->expects(self::never())->method('listFiles');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFileIfExists');
        $this->loggingService->expects(self::never())->method('log');

        $this->testee->cleanupTemporaryFiles(10);
    }

    public function testCleanupTemporaryFilesDoesNothingForNonPositiveBatchSize(): void
    {
        $this->fileSystemAccessService->expects(self::never())->method('directoryExists');
        $this->fileSystemAccessService->expects(self::never())->method('listDirectories');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFileIfExists');
        $this->loggingService->expects(self::never())->method('log');

        $this->testee->cleanupTemporaryFiles(0);
        $this->testee->cleanupTemporaryFiles(-1);
    }
}
