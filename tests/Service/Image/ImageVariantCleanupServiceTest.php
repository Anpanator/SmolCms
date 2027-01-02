<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use RuntimeException;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\ImageVariantCleanupService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageVariantCleanupServiceTest extends SimpleTestCase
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

    #[Mock(ImageEntityService::class)]
    private ImageEntityService|MockObject $imageEntityService;

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    #[Mock(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    private ImageVariantCleanupService $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->thumbStorage->method('getStoragePath')->willReturn(self::THUMB_PATH);
        $this->sampleStorage->method('getStoragePath')->willReturn(self::SAMPLE_PATH);
        $this->downloadStorage->method('getStoragePath')->willReturn(self::DOWNLOAD_PATH);
        $imageFileCleanupService = new ImageFileCleanupService(
            $this->imageEntityService,
            $this->fileSystemAccessService,
            $this->loggingService,
        );
        $this->testee = new ImageVariantCleanupService(
            $this->thumbStorage,
            $this->sampleStorage,
            $this->downloadStorage,
            $this->imageEntityService,
            $this->fileSystemAccessService,
            $this->loggingService,
            $imageFileCleanupService,
        );
    }

    public function testCleanupVariantsDeletesStaleTemporaryAndUnreferencedFinalVariants(): void
    {
        $thumbTemp = hash('sha256', 'thumb-temp') . '.avif.tmp-0123456789abcdef';
        $thumbUnreferenced = hash('sha256', 'thumb-unreferenced') . '.avif';
        $thumbReferenced = hash('sha256', 'thumb-referenced') . '.avif';
        $sampleTemp = hash('sha256', 'sample-temp') . '.webp.tmp-AbC123';
        $sampleReferenced = hash('sha256', 'sample-referenced') . '.webp';
        $downloadUnreferenced = hash('sha256', 'download-unreferenced') . '.webp';
        $directoriesByPath = [
            self::THUMB_PATH => ['aa', 'not-a-shard'],
            self::SAMPLE_PATH => ['bb'],
            self::DOWNLOAD_PATH => ['cc'],
        ];
        $filesByPath = [
            self::THUMB_PATH . '/aa' => [
                $thumbTemp,
                $thumbUnreferenced,
                $thumbReferenced,
                'notes.txt',
            ],
            self::SAMPLE_PATH . '/bb' => [$sampleTemp, $sampleReferenced],
            self::DOWNLOAD_PATH . '/cc' => [$downloadUnreferenced],
        ];
        $expectedDeleted = [
            self::THUMB_PATH . '/aa/' . $thumbTemp,
            self::THUMB_PATH . '/aa/' . $thumbUnreferenced,
            self::SAMPLE_PATH . '/bb/' . $sampleTemp,
            self::DOWNLOAD_PATH . '/cc/' . $downloadUnreferenced,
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
        $this->imageEntityService->expects(self::exactly(3))
            ->method('findReferencedVariantFileNames')
            ->willReturnCallback(static fn(ImageFileVariant $variant): array => match ($variant) {
                ImageFileVariant::THUMB => [$thumbReferenced],
                ImageFileVariant::SAMPLE => [$sampleReferenced],
                ImageFileVariant::DOWNLOAD => [],
                ImageFileVariant::ORIGINAL => self::fail('Originals are not cleaned here.'),
            });
        $this->imageEntityService->expects(self::exactly(2))
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $referenceChecks = [];
        $this->imageEntityService->expects(self::exactly(2))
            ->method('hasVariantFilenameReference')
            ->willReturnCallback(static function (ImageFileVariant $variant, string $fileName) use (
                &$referenceChecks,
            ): bool {
                $referenceChecks[] = [$variant, $fileName];
                return false;
            });
        $this->fileSystemAccessService->expects(self::exactly(4))
            ->method('fileExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(4))
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });
        $this->loggingService->expects(self::exactly(4))
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $result = $this->testee->cleanupVariants(10);

        self::assertSame(['candidates' => 4, 'deleted' => 4], $result);
        self::assertSame($expectedDeleted, $deletedPaths);
        self::assertEqualsCanonicalizing(
            [
                [ImageFileVariant::THUMB, $thumbUnreferenced],
                [ImageFileVariant::DOWNLOAD, $downloadUnreferenced],
            ],
            $referenceChecks,
        );
        self::assertCount(4, $logEntries);
        foreach ($logEntries as [$level]) {
            self::assertSame(LogLevel::WARNING, $level);
        }
        self::assertStringContainsString('Stale temporary image variant ' . $expectedDeleted[0], $logEntries[0][1]);
        self::assertStringContainsString('interrupted worker', $logEntries[0][1]);
        self::assertStringContainsString(
            'Image variant ' . $expectedDeleted[1] . ' has no matching database image',
            $logEntries[1][1],
        );
        self::assertStringContainsString('Stale temporary image variant ' . $expectedDeleted[2], $logEntries[2][1]);
        self::assertStringContainsString(
            'Image variant ' . $expectedDeleted[3] . ' has no matching database image',
            $logEntries[3][1],
        );
    }

    public function testCleanupVariantsRechecksFinalVariantReferenceInsideTransaction(): void
    {
        $final = hash('sha256', 'referenced-after-scan') . '.avif';

        $this->fileSystemAccessService->expects(self::once())
            ->method('directoryExists')
            ->with(self::THUMB_PATH)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listDirectories')
            ->with(self::THUMB_PATH)
            ->willReturn(['aa']);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->with(self::THUMB_PATH . '/aa')
            ->willReturn([$final]);
        $this->imageEntityService->expects(self::once())
            ->method('findReferencedVariantFileNames')
            ->with(ImageFileVariant::THUMB)
            ->willReturn([]);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('hasVariantFilenameReference')
            ->with(ImageFileVariant::THUMB, $final)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::never())->method('fileExists');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');
        $this->loggingService->expects(self::never())->method('log');

        $result = $this->testee->cleanupVariants(1);
        self::assertSame(['candidates' => 1, 'deleted' => 0], $result);
    }

    public function testCleanupVariantsSkipsReferencedFinalVariantsWithoutConsumingBatch(): void
    {
        $referencedOne = hash('sha256', 'referenced-one') . '.avif';
        $referencedTwo = hash('sha256', 'referenced-two') . '.avif';
        $orphan = hash('sha256', 'orphan-after-referenced') . '.avif';
        $deletedPaths = [];
        $logEntries = [];

        $this->fileSystemAccessService->expects(self::once())
            ->method('directoryExists')
            ->with(self::THUMB_PATH)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listDirectories')
            ->with(self::THUMB_PATH)
            ->willReturn(['aa', 'bb']);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('listFiles')
            ->willReturnCallback(static fn(string $path): array => match ($path) {
                self::THUMB_PATH . '/aa' => [$referencedOne, $referencedTwo],
                self::THUMB_PATH . '/bb' => [$orphan],
                default => self::fail("Unexpected shard $path"),
            });
        $this->imageEntityService->expects(self::once())
            ->method('findReferencedVariantFileNames')
            ->with(ImageFileVariant::THUMB)
            ->willReturn([$referencedOne, $referencedTwo]);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('hasVariantFilenameReference')
            ->with(ImageFileVariant::THUMB, $orphan)
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::once())
            ->method('fileExists')
            ->with(self::THUMB_PATH . '/bb/' . $orphan)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->with(self::THUMB_PATH . '/bb/' . $orphan)
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });
        $this->loggingService->expects(self::once())
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $result = $this->testee->cleanupVariants(1);

        self::assertSame(['candidates' => 1, 'deleted' => 1], $result);
        self::assertSame([self::THUMB_PATH . '/bb/' . $orphan], $deletedPaths);
        self::assertStringContainsString($orphan, $logEntries[0][1]);
    }

    public function testCleanupVariantsRespectsBatchLimitAcrossStoresAndShards(): void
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
            ->method('fileExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });
        $this->imageEntityService->expects(self::never())->method('findReferencedVariantFileNames');
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->loggingService->expects(self::exactly(2))->method('log');

        $result = $this->testee->cleanupVariants(2);

        self::assertSame(['candidates' => 2, 'deleted' => 2], $result);
        self::assertSame(
            [
                self::THUMB_PATH . '/aa/' . $first,
                self::THUMB_PATH . '/aa/' . $second,
            ],
            $deletedPaths,
        );
    }

    public function testCleanupVariantsLogsTemporaryDeletionFailureAndContinues(): void
    {
        $failingTemp = hash('sha256', 'failing') . '.avif.tmp-failing';
        $orphan = hash('sha256', 'orphan') . '.avif';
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
            ->willReturn([$failingTemp, $orphan]);
        $this->imageEntityService->expects(self::once())
            ->method('findReferencedVariantFileNames')
            ->willReturn([]);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('hasVariantFilenameReference')
            ->with(ImageFileVariant::THUMB, $orphan)
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('fileExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (
                $failingTemp,
                &$deletedPaths,
            ): void {
                if (str_ends_with($path, $failingTemp)) {
                    throw new RuntimeException('permission denied');
                }
                $deletedPaths[] = $path;
            });
        $this->loggingService->expects(self::exactly(2))
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $result = $this->testee->cleanupVariants(10);

        self::assertSame(['candidates' => 2, 'deleted' => 1], $result);
        self::assertSame([self::THUMB_PATH . '/aa/' . $orphan], $deletedPaths);
        self::assertSame(LogLevel::WARNING, $logEntries[0][0]);
        self::assertStringContainsString(
            'Could not delete image file ' . self::THUMB_PATH . '/aa/' . $failingTemp,
            $logEntries[0][1],
        );
        self::assertStringContainsString('permission denied', $logEntries[0][1]);
        self::assertStringContainsString(
            'Image variant ' . self::THUMB_PATH . '/aa/' . $orphan . ' has no matching database image',
            $logEntries[1][1],
        );
    }

    public function testCleanupVariantsLogsFinalDeletionFailureAndContinues(): void
    {
        $first = hash('sha256', 'first-orphan') . '.avif';
        $second = hash('sha256', 'second-orphan') . '.avif';
        $firstPath = self::THUMB_PATH . '/aa/' . $first;
        $logEntries = [];

        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('directoryExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('listDirectories')
            ->willReturnOnConsecutiveCalls(['aa'], [], []);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->willReturn([$first, $second]);
        $this->imageEntityService->expects(self::once())
            ->method('findReferencedVariantFileNames')
            ->willReturn([]);
        $this->imageEntityService->expects(self::exactly(2))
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
            ->willReturnCallback(static function (string $path) use ($firstPath): void {
                if ($path === $firstPath) {
                    throw new RuntimeException('disk error');
                }
            });
        $this->loggingService->expects(self::exactly(3))
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $result = $this->testee->cleanupVariants(10);

        self::assertSame(['candidates' => 2, 'deleted' => 1], $result);
        self::assertStringContainsString($firstPath, $logEntries[0][1]);
        self::assertStringContainsString('Could not delete image file ' . $firstPath, $logEntries[1][1]);
        self::assertStringContainsString('disk error', $logEntries[1][1]);
        self::assertStringContainsString($second, $logEntries[2][1]);
    }

    public function testCleanupVariantsLogsScanFailureAndContinuesWithOtherStores(): void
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
            ->method('fileExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });
        $this->imageEntityService->expects(self::never())->method('findReferencedVariantFileNames');
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->loggingService->expects(self::exactly(2))
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $result = $this->testee->cleanupVariants(10);

        self::assertSame(['candidates' => 1, 'deleted' => 1], $result);
        self::assertSame([self::SAMPLE_PATH . '/aa/' . $sampleTemp], $deletedPaths);
        self::assertStringContainsString('Could not scan image variants in ' . self::THUMB_PATH, $logEntries[0][1]);
        self::assertStringContainsString('scan failure', $logEntries[0][1]);
        self::assertStringContainsString('Stale temporary image variant', $logEntries[1][1]);
    }

    public function testCleanupVariantsLogsShardScanFailureAndContinuesWithOtherShards(): void
    {
        $temp = hash('sha256', 'after-failed-shard') . '.avif.tmp-token';
        $deletedPaths = [];
        $logEntries = [];

        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('directoryExists')
            ->willReturnCallback(static fn(string $path): bool => $path === self::THUMB_PATH);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listDirectories')
            ->with(self::THUMB_PATH)
            ->willReturn(['aa', 'bb']);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('listFiles')
            ->willReturnCallback(static function (string $path) use ($temp): array {
                if ($path === self::THUMB_PATH . '/aa') {
                    throw new FileAccessException('shard scan failure');
                }
                self::assertSame(self::THUMB_PATH . '/bb', $path);
                return [$temp];
            });
        $this->imageEntityService->expects(self::never())->method('findReferencedVariantFileNames');
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->fileSystemAccessService->expects(self::once())
            ->method('fileExists')
            ->with(self::THUMB_PATH . '/bb/' . $temp)
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->with(self::THUMB_PATH . '/bb/' . $temp)
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });
        $this->loggingService->expects(self::exactly(2))
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $result = $this->testee->cleanupVariants(10);

        self::assertSame(['candidates' => 1, 'deleted' => 1], $result);
        self::assertSame([self::THUMB_PATH . '/bb/' . $temp], $deletedPaths);
        self::assertSame(LogLevel::WARNING, $logEntries[0][0]);
        self::assertStringContainsString(
            'Could not scan image variants in ' . self::THUMB_PATH . '/aa',
            $logEntries[0][1],
        );
        self::assertStringContainsString('shard scan failure', $logEntries[0][1]);
        self::assertStringContainsString('Stale temporary image variant', $logEntries[1][1]);
    }

    public function testCleanupVariantsLoadsReferencesOnlyOnceAfterReferenceQueryFailure(): void
    {
        $first = hash('sha256', 'first-after-reference-failure') . '.avif';
        $second = hash('sha256', 'second-after-reference-failure') . '.avif';
        $logEntries = [];

        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('directoryExists')
            ->willReturnCallback(static fn(string $path): bool => $path === self::THUMB_PATH);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listDirectories')
            ->with(self::THUMB_PATH)
            ->willReturn(['aa']);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->with(self::THUMB_PATH . '/aa')
            ->willReturn([$first, $second]);
        $this->imageEntityService->expects(self::once())
            ->method('findReferencedVariantFileNames')
            ->with(ImageFileVariant::THUMB)
            ->willThrowException(new RuntimeException('database unavailable'));
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->fileSystemAccessService->expects(self::never())->method('fileExists');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');
        $this->loggingService->expects(self::once())
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $result = $this->testee->cleanupVariants(10);

        self::assertSame(['candidates' => 0, 'deleted' => 0], $result);
        self::assertSame(LogLevel::WARNING, $logEntries[0][0]);
        self::assertStringContainsString(
            'Could not load image variant references for ' . self::THUMB_PATH,
            $logEntries[0][1],
        );
        self::assertStringContainsString('database unavailable', $logEntries[0][1]);
    }

    public function testCleanupVariantsKeepsFinalVariantsWhenReferenceQueryFails(): void
    {
        $final = hash('sha256', 'final-kept') . '.avif';
        $temp = hash('sha256', 'temp-cleaned') . '.avif.tmp-token';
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
            ->willReturn([$final, $temp]);
        $this->imageEntityService->expects(self::once())
            ->method('findReferencedVariantFileNames')
            ->willThrowException(new RuntimeException('database unavailable'));
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->fileSystemAccessService->expects(self::once())
            ->method('fileExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });
        $this->loggingService->expects(self::exactly(2))
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $result = $this->testee->cleanupVariants(10);

        self::assertSame(['candidates' => 1, 'deleted' => 1], $result);
        self::assertSame([self::THUMB_PATH . '/aa/' . $temp], $deletedPaths);
        self::assertStringContainsString('Could not load image variant references for ' . self::THUMB_PATH, $logEntries[0][1]);
        self::assertStringContainsString('database unavailable', $logEntries[0][1]);
        self::assertStringContainsString('Stale temporary image variant', $logEntries[1][1]);
    }

    public function testCleanupVariantsSkipsUnreferencedFinalCleanupWhileOuterTransactionIsOpen(): void
    {
        $final = hash('sha256', 'outer-transaction') . '.avif';

        $this->fileSystemAccessService->expects(self::once())
            ->method('directoryExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listDirectories')
            ->willReturn(['aa']);
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->willReturn([$final]);
        $this->imageEntityService->expects(self::once())
            ->method('findReferencedVariantFileNames')
            ->willReturn([]);
        $this->imageEntityService->expects(self::once())
            ->method('isInTransaction')
            ->willReturn(true);
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->imageEntityService->expects(self::never())->method('hasVariantFilenameReference');
        $this->fileSystemAccessService->expects(self::never())->method('fileExists');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');
        $this->loggingService->expects(self::once())
            ->method('log')
            ->with(
                LogLevel::WARNING,
                self::stringContains('Skipped variant cleanup of ' . self::THUMB_PATH . '/aa/' . $final),
            );

        $result = $this->testee->cleanupVariants(1);
        self::assertSame(['candidates' => 1, 'deleted' => 0], $result);
    }

    public function testCleanupVariantsSkipsMissingStoreDirectories(): void
    {
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('directoryExists')
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::never())->method('listDirectories');
        $this->fileSystemAccessService->expects(self::never())->method('listFiles');
        $this->fileSystemAccessService->expects(self::never())->method('fileExists');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');
        $this->imageEntityService->expects(self::never())->method('findReferencedVariantFileNames');
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->loggingService->expects(self::never())->method('log');

        $result = $this->testee->cleanupVariants(10);
        self::assertSame(['candidates' => 0, 'deleted' => 0], $result);
    }

    public function testCleanupVariantsDoesNothingForNonPositiveBatchSize(): void
    {
        $this->fileSystemAccessService->expects(self::never())->method('directoryExists');
        $this->fileSystemAccessService->expects(self::never())->method('listDirectories');
        $this->fileSystemAccessService->expects(self::never())->method('fileExists');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');
        $this->imageEntityService->expects(self::never())->method('findReferencedVariantFileNames');
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->loggingService->expects(self::never())->method('log');

        self::assertSame(['candidates' => 0, 'deleted' => 0], $this->testee->cleanupVariants(0));
        self::assertSame(['candidates' => 0, 'deleted' => 0], $this->testee->cleanupVariants(-1));
    }
}
