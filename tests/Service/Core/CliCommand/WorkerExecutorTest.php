<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\Audit\AuditLogCleanupScheduler;
use SmolCms\Service\Core\CliCommand\WorkerExecutor;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageProcessingService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\FileSystemTestUtils;

class WorkerExecutorTest extends SimpleTestCase
{
    private const string LOCK_DIR = '/private/upload/test-worker';

    private string $lockFilePath;

    private FileSystemAccessService $fileSystemAccessService;

    #[Mock(ImageProcessingService::class)]
    private ImageProcessingService|MockObject $imageProcessingService;

    #[Mock(AuditLogCleanupScheduler::class)]
    private AuditLogCleanupScheduler|MockObject $auditLogCleanupScheduler;

    #[Stub(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lockFilePath = ROOT_DIR . self::LOCK_DIR . '/worker-' . bin2hex(random_bytes(8)) . '.lock';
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


    private function createTestee(?FileSystemAccessService $fileSystemAccessService = null): WorkerExecutor
    {
        return new WorkerExecutor(
            $this->imageProcessingService,
            $this->lockFilePath,
            $this->loggingService,
            $fileSystemAccessService ?? $this->fileSystemAccessService,
            $this->auditLogCleanupScheduler,
        );
    }

    public function testHandles_returnsWorker(): void
    {
        $this->auditLogCleanupScheduler->expects($this->never())->method('tick')->seal();
        $this->imageProcessingService->expects($this->never())->method('processBatch')->seal();
        self::assertSame(CliCommandFlag::WORKER, $this->createTestee()->handles());
    }

    public function testExecute_processesBatchesInOneRunAndSleepsOnlyWhenIdle(): void
    {
        $this->auditLogCleanupScheduler->expects($this->exactly(3))->method('tick')->seal();
        $this->imageProcessingService
            ->expects($this->exactly(3))
            ->method('processBatch')
            ->with(25)
            ->willReturnOnConsecutiveCalls(2, 0, 0)
            ->seal();

        $sleeps = [];
        $testee = $this->createTestee();
        $testee->setMaximumIterations(3);
        $testee->setSleeper(static function (int $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $testee->execute(['25'], true);

        self::assertSame([1, 1], $sleeps);
        self::assertFileExists($this->lockFilePath);
    }

    public function testExecute_noSuccessfulBatchKeepsRetryingWithOneSecondSleep(): void
    {
        $this->auditLogCleanupScheduler->expects($this->exactly(3))->method('tick')->seal();
        $this->imageProcessingService
            ->expects($this->exactly(3))
            ->method('processBatch')
            ->with(100)
            ->willReturn(0)
            ->seal();

        $sleeps = [];
        $testee = $this->createTestee();
        $testee->setMaximumIterations(3);
        $testee->setSleeper(static function (int $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $testee->execute([], true);

        self::assertSame([1, 1, 1], $sleeps);
    }

    public function testExecute_processingFailureIsLoggedAndLoopContinues(): void
    {
        $this->auditLogCleanupScheduler->expects($this->exactly(2))->method('tick')->seal();
        $this->imageProcessingService
            ->expects($this->exactly(2))
            ->method('processBatch')
            ->willThrowException(new RuntimeException('worker failed'))
            ->seal();
        $logEntries = [];
        $this->loggingService
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $testee = $this->createTestee();
        $testee->setMaximumIterations(2);
        $testee->setSleeper(static function (int $seconds): void {
        });
        $testee->execute([], true);

        self::assertSame(
            [
                [LogLevel::ERROR, 'Image processing worker failed with RuntimeException: worker failed'],
                [LogLevel::ERROR, 'Image processing worker failed with RuntimeException: worker failed'],
            ],
            $logEntries,
        );
    }

    public function testExecute_heldLock_isCleanNoOp(): void
    {
        $lock = $this->fileSystemAccessService->acquireLock($this->lockFilePath);
        self::assertNotNull($lock);
        try {
            $this->auditLogCleanupScheduler->expects($this->never())->method('tick')->seal();
            $this->imageProcessingService
                ->expects($this->never())
                ->method('processBatch')
                ->seal();

            $testee = $this->createTestee();
            $testee->setMaximumIterations(1);
            $testee->setSleeper(static function (int $seconds): void {
            });
            $this->expectOutputString('');
            $testee->execute([], true);
        } finally {
            $lock->release();
        }
    }

    public function testExecute_retriesTheLockWhenAnotherWorkerReleasesIt(): void
    {
        $lock = $this->fileSystemAccessService->acquireLock($this->lockFilePath);
        self::assertNotNull($lock);

        $this->auditLogCleanupScheduler->expects($this->exactly(2))->method('tick')->seal();
        $this->imageProcessingService
            ->expects($this->exactly(2))
            ->method('processBatch')
            ->with(5)
            ->willReturn(0)
            ->seal();

        $released = false;
        $testee = $this->createTestee();
        $testee->setMaximumIterations(2);
        $testee->setSleeper(static function (int $seconds) use ($lock, &$released): void {
            if (!$released) {
                $released = true;
                $lock->release();
            }
        });
        $testee->execute(['5'], true);
        self::assertTrue($released);
    }

    public function testExecute_rejectsLockOutsideWhitelist(): void
    {
        $restrictedService = new FileSystemAccessService(ROOT_DIR . self::LOCK_DIR);
        $outsideLockPath = ROOT_DIR . '/private/img/worker-' . bin2hex(random_bytes(8)) . '.lock';
        $testee = new WorkerExecutor(
            $this->imageProcessingService,
            $outsideLockPath,
            $this->loggingService,
            $restrictedService,
            $this->auditLogCleanupScheduler,
        );
        $testee->setMaximumIterations(1);

        $this->auditLogCleanupScheduler->expects($this->never())->method('tick')->seal();
        $this->imageProcessingService
            ->expects($this->never())
            ->method('processBatch')
            ->seal();

        $this->expectException(FileAccessException::class);
        $testee->execute([], true);
    }

    public function testExecute_nonNumericBatchSize_printsUsageWithoutProcessing(): void
    {
        $this->auditLogCleanupScheduler->expects($this->never())->method('tick')->seal();
        $this->imageProcessingService
            ->expects($this->never())
            ->method('processBatch')
            ->seal();

        $this->expectOutputString(
            "Usage: --worker [batch-size]\n"
            . "Batch size must be a positive integer; default is 100.\n"
        );
        $this->createTestee()->execute(['abc'], true);
    }

    public static function overflowingBatchSizeProvider(): array
    {
        return [
            'max-plus-one' => [substr((string)PHP_INT_MAX, 0, -1) . '8'],
            'beyond-max-length' => [(string)PHP_INT_MAX . '0'],
        ];
    }

    #[DataProvider('overflowingBatchSizeProvider')]
    public function testExecute_overflowingBatchSize_printsUsageWithoutProcessing(string $batchSize): void
    {
        $this->auditLogCleanupScheduler->expects($this->never())->method('tick')->seal();
        $this->imageProcessingService
            ->expects($this->never())
            ->method('processBatch')
            ->seal();

        $this->expectOutputString(
            "Usage: --worker [batch-size]\n"
            . "Batch size must be a positive integer; default is 100.\n"
        );
        $this->createTestee()->execute([$batchSize], true);
    }

    public function testHelptext_mentionsFlagAndUsage(): void
    {
        $this->auditLogCleanupScheduler->expects($this->never())->method('tick')->seal();
        $this->imageProcessingService->expects($this->never())->method('processBatch')->seal();
        self::assertStringContainsString('--worker', $this->createTestee()->helptext());
    }

    public function testExecute_runsCleanupBeforeEachImageBatchEvenWithABacklog(): void
    {
        $events = [];
        $this->auditLogCleanupScheduler
            ->expects($this->exactly(2))
            ->method('tick')
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'cleanup';
            })
            ->seal();
        $this->imageProcessingService
            ->expects($this->exactly(2))
            ->method('processBatch')
            ->with(100)
            ->willReturnCallback(static function (int $batchSize) use (&$events): int {
                $events[] = 'process';
                return $batchSize;
            })
            ->seal();
        $sleeps = [];
        $testee = $this->createTestee();
        $testee->setMaximumIterations(2);
        $testee->setSleeper(static function (int $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $testee->execute([], true);

        self::assertSame(['cleanup', 'process', 'cleanup', 'process'], $events);
        self::assertSame([], $sleeps);
    }

    public function testExecute_cleanupSchedulerFailureIsLoggedAndImageProcessingContinues(): void
    {
        $this->auditLogCleanupScheduler
            ->expects($this->exactly(2))
            ->method('tick')
            ->willThrowException(new RuntimeException('cleanup failed'))
            ->seal();
        $this->imageProcessingService
            ->expects($this->exactly(2))
            ->method('processBatch')
            ->willReturn(0)
            ->seal();
        $logEntries = [];
        $this->loggingService
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $testee = $this->createTestee();
        $testee->setMaximumIterations(2);
        $testee->setSleeper(static function (int $seconds): void {
        });
        $testee->execute([], true);

        self::assertSame(
            [
                [LogLevel::ERROR, 'Audit log cleanup scheduler failed with RuntimeException: cleanup failed'],
                [LogLevel::ERROR, 'Audit log cleanup scheduler failed with RuntimeException: cleanup failed'],
            ],
            $logEntries,
        );
    }
}
