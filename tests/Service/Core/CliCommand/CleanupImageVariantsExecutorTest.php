<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\Core\CliCommand\CleanupImageVariantsExecutor;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageVariantCleanupService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\SimpleTestCase;

class CleanupImageVariantsExecutorTest extends SimpleTestCase
{
    private const string LOCK_DIR = '/private/upload/test-cleanup-image-variants';

    private string $lockFilePath;

    private FileSystemAccessService $fileSystemAccessService;

    #[Mock(ImageVariantCleanupService::class)]
    private ImageVariantCleanupService|MockObject $imageVariantCleanupService;

    #[Stub(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lockFilePath = ROOT_DIR . self::LOCK_DIR . '/processing-' . bin2hex(random_bytes(8)) . '.lock';
        if (!is_dir(ROOT_DIR . self::LOCK_DIR) && !mkdir(ROOT_DIR . self::LOCK_DIR, 0777, true)) {
            throw new RuntimeException('Could not create lock directory for tests.');
        }
        $this->fileSystemAccessService = new FileSystemAccessService(ROOT_DIR . '/private');
    }

    protected function tearDown(): void
    {
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::LOCK_DIR);
        parent::tearDown();
    }

    private function createTestee(
        ?FileSystemAccessService $fileSystemAccessService = null,
    ): CleanupImageVariantsExecutor {
        return new CleanupImageVariantsExecutor(
            $this->imageVariantCleanupService,
            $this->lockFilePath,
            $this->loggingService,
            $fileSystemAccessService ?? $this->fileSystemAccessService,
        );
    }

    public function testHandles_returnsCleanupImageVariants(): void
    {
        $this->imageVariantCleanupService->expects($this->never())->method('cleanupVariants')->seal();
        self::assertSame(
            CliCommandFlag::CLEANUP_IMAGE_VARIANTS,
            $this->createTestee()->handles(),
        );
    }

    public function testHelptext_mentionsDescriptionFlagAndUsage(): void
    {
        $this->imageVariantCleanupService->expects($this->never())->method('cleanupVariants')->seal();
        $helptext = $this->createTestee()->helptext();
        self::assertSame(
            'Delete stale temporary and unreferenced image variant files. '
            . 'Usage: --cleanup-image-variants [batch-size]',
            $helptext,
        );
    }

    public function testExecute_withoutBatchSizeArg_usesDefaultReportsSummaryAndLogsInfo(): void
    {
        $this->imageVariantCleanupService
            ->expects($this->once())
            ->method('cleanupVariants')
            ->with(100)
            ->willReturn(['candidates' => 7, 'deleted' => 5]);
        $logEntries = [];
        $this->loggingService
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $this->expectOutputString(
            "Cleaned up 5 image variant file(s) (7 cleanup candidate(s) processed).\n"
        );
        $this->createTestee()->execute([], true);

        self::assertSame(
            [[
                LogLevel::INFO,
                'Image variant cleanup: Cleaned up 5 image variant file(s) (7 cleanup candidate(s) processed).',
            ]],
            $logEntries,
        );
    }

    public function testExecute_withValidBatchSize_passesItToTheService(): void
    {
        $this->imageVariantCleanupService
            ->expects($this->once())
            ->method('cleanupVariants')
            ->with(25)
            ->willReturn(['candidates' => 25, 'deleted' => 23]);

        $this->expectOutputString(
            "Cleaned up 23 image variant file(s) (25 cleanup candidate(s) processed).\n"
        );
        $this->createTestee()->execute(['25'], true);
    }

    public function testExecute_lockIsReleasedAfterRun(): void
    {
        $this->imageVariantCleanupService
            ->expects($this->exactly(2))
            ->method('cleanupVariants')
            ->willReturn(['candidates' => 0, 'deleted' => 0])
            ->seal();

        ob_start();
        $this->createTestee()->execute([], true);
        ob_end_clean();
        ob_start();
        $this->createTestee()->execute([], true);
        $output = ob_get_clean();

        // If the lock had leaked, the second run would have been a clean no-op instead.
        self::assertIsString($output);
        self::assertStringContainsString('Cleaned up 0 image variant file(s)', $output);
        self::assertFileExists($this->lockFilePath);
    }

    public function testExecute_failureLogsErrorRethrowsAndReleasesLock(): void
    {
        $exception = new RuntimeException('cleanup failed');
        $this->imageVariantCleanupService
            ->expects($this->once())
            ->method('cleanupVariants')
            ->willThrowException($exception)
            ->seal();
        $loggedErrors = [];
        $this->loggingService
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$loggedErrors): void {
                $loggedErrors[] = [$level, $message];
            });

        try {
            $this->createTestee()->execute([], true);
            self::fail('Expected the cleanup exception to be rethrown.');
        } catch (RuntimeException $thrown) {
            self::assertSame($exception, $thrown);
        }

        self::assertSame(
            [[LogLevel::ERROR, 'Image variant cleanup failed with RuntimeException: cleanup failed']],
            $loggedErrors,
        );
        $lock = $this->fileSystemAccessService->acquireLock($this->lockFilePath);
        self::assertNotNull($lock);
        $lock->release();
    }

    public function testExecute_heldLock_isCleanNoOp(): void
    {
        $lock = $this->fileSystemAccessService->acquireLock($this->lockFilePath);
        self::assertNotNull($lock);
        try {
            $this->imageVariantCleanupService
                ->expects($this->never())
                ->method('cleanupVariants')
                ->seal();

            $this->expectOutputString('');
            $this->createTestee()->execute(['100'], true);
        } finally {
            $lock->release();
        }
    }

    public function testExecute_rejectsLockOutsideWhitelist(): void
    {
        $restrictedService = new FileSystemAccessService(ROOT_DIR . self::LOCK_DIR);
        $outsideLockPath = ROOT_DIR . '/private/img/processing-' . bin2hex(random_bytes(8)) . '.lock';
        $testee = new CleanupImageVariantsExecutor(
            $this->imageVariantCleanupService,
            $outsideLockPath,
            $this->loggingService,
            $restrictedService,
        );

        $this->imageVariantCleanupService
            ->expects($this->never())
            ->method('cleanupVariants')
            ->seal();

        $this->expectException(FileAccessException::class);
        $testee->execute(['100'], true);
    }

    public static function invalidBatchSizeProvider(): array
    {
        return [
            'non-numeric' => ['abc'],
            'zero' => ['0'],
            'negative' => ['-5'],
            'fractional' => ['1.5'],
            'max-plus-one' => [substr((string)PHP_INT_MAX, 0, -1) . '8'],
            'overflow' => [(string)PHP_INT_MAX . '0'],
        ];
    }

    #[DataProvider('invalidBatchSizeProvider')]
    public function testExecute_withInvalidBatchSize_printsUsageWithoutCleaning(string $batchSize): void
    {
        $this->imageVariantCleanupService
            ->expects($this->never())
            ->method('cleanupVariants')
            ->seal();

        $this->expectOutputString(
            "Usage: --cleanup-image-variants [batch-size]\n"
            . "Batch size must be a positive integer; default is 100.\n"
        );
        $this->createTestee()->execute([$batchSize], true);
        self::assertFileDoesNotExist($this->lockFilePath);
    }
}
