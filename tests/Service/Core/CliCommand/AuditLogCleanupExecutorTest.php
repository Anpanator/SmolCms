<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Audit\AuditLogCleanupService;
use SmolCms\Service\Core\CliCommand\AuditLogCleanupExecutor;
use SmolCms\Service\Core\LoggingService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class AuditLogCleanupExecutorTest extends SimpleTestCase
{
    #[Mock(AuditLogCleanupService::class)]
    private AuditLogCleanupService|MockObject $cleanupService;

    #[Stub(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    private AuditLogCleanupExecutor $executor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->executor = new AuditLogCleanupExecutor($this->cleanupService, $this->loggingService);
    }

    public function testHandles_returnsCleanupAuditLog(): void
    {
        $this->cleanupService->expects($this->never())->method('cleanup')->seal();
        self::assertSame(CliCommandFlag::CLEANUP_AUDIT_LOG, $this->executor->handles());
    }

    public function testHelptext_mentionsFlagUsageAndBatchSize(): void
    {
        $this->cleanupService->expects($this->never())->method('cleanup')->seal();
        $helptext = $this->executor->helptext();
        self::assertStringContainsString('--cleanup-audit-log', $helptext);
        self::assertStringContainsString('[batch-size]', $helptext);
    }

    public function testExecute_withDefaultBatchSize_deletesLogsReportsCountAndLogsResult(): void
    {
        $this->cleanupService
            ->expects($this->once())
            ->method('cleanup')
            ->with(AuditLogCleanupService::DEFAULT_BATCH_SIZE)
            ->willReturn([
                'deleted' => 5,
                'retentionMonths' => 3,
                'cutoff' => '2026-09-24 12:00:00',
            ])
            ->seal();
        $logEntries = [];
        $this->loggingService
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        $this->expectOutputString(
            "Deleted 5 audit log entry(s) older than 2026-09-24 12:00:00 (retention: 3 month(s)).\n"
        );
        $this->executor->execute([], false);

        self::assertSame(
            [[
                LogLevel::INFO,
                'Audit log cleanup: Deleted 5 audit log entry(s) older than 2026-09-24 12:00:00 '
                . '(retention: 3 month(s)).',
            ]],
            $logEntries,
        );
    }

    public function testExecute_withBatchSize_passesItToTheService(): void
    {
        $this->cleanupService
            ->expects($this->once())
            ->method('cleanup')
            ->with(25)
            ->willReturn([
                'deleted' => 0,
                'retentionMonths' => 6,
                'cutoff' => '2026-06-24 12:00:00',
            ])
            ->seal();

        $this->expectOutputString(
            "Deleted 0 audit log entry(s) older than 2026-06-24 12:00:00 (retention: 6 month(s)).\n"
        );
        $this->executor->execute(['25'], true);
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
    public function testExecute_withInvalidBatchSize_printsUsageWithoutDeleting(string $batchSize): void
    {
        $this->cleanupService->expects($this->never())->method('cleanup')->seal();
        $this->expectOutputString(
            "Usage: --cleanup-audit-log [batch-size]\n"
            . 'Batch size must be a positive integer; default is '
            . AuditLogCleanupService::DEFAULT_BATCH_SIZE . ".\n"
        );
        $this->executor->execute([$batchSize], false);
    }

    public function testExecute_failureIsLoggedAndRethrown(): void
    {
        $failure = new RuntimeException('cleanup failed');
        $this->cleanupService
            ->expects($this->once())
            ->method('cleanup')
            ->willThrowException($failure)
            ->seal();
        $logEntries = [];
        $this->loggingService
            ->method('log')
            ->willReturnCallback(static function (LogLevel $level, string $message) use (&$logEntries): void {
                $logEntries[] = [$level, $message];
            });

        try {
            $this->executor->execute([], true);
            self::fail('Expected the cleanup failure to be rethrown.');
        } catch (RuntimeException $thrown) {
            self::assertSame($failure, $thrown);
        }

        self::assertSame(
            [[LogLevel::ERROR, 'Audit log cleanup failed with RuntimeException: cleanup failed']],
            $logEntries,
        );
    }
}
