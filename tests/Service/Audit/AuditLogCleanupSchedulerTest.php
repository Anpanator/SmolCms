<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Audit;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Audit\AuditLogCleanupScheduler;
use SmolCms\Service\Audit\AuditLogCleanupService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\ControllableClock;

class AuditLogCleanupSchedulerTest extends SimpleTestCase
{
    #[Mock(AuditLogCleanupService::class)]
    private AuditLogCleanupService|MockObject $cleanupService;

    #[Stub(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    private ControllableClock $clock;
    private AuditLogCleanupScheduler $scheduler;

    /** @var list<array{level: LogLevel, message: string}> */
    private array $logEntries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new ControllableClock();
        $this->logEntries = [];
        $this->loggingService
            ->method('log')
            ->willReturnCallback(function (LogLevel $level, string $message): void {
                $this->logEntries[] = ['level' => $level, 'message' => $message];
            });
        $this->scheduler = new AuditLogCleanupScheduler(
            $this->cleanupService,
            $this->clock,
            $this->loggingService,
        );
    }

    public function testFirstTickRunsCleanupImmediatelyAndLogsTheResult(): void
    {
        $this->clock->setNow(new DateTime('2026-12-24 12:00:00'));
        $this->cleanupService
            ->expects($this->once())
            ->method('cleanup')
            ->willReturn($this->cleanupResult(deleted: 4))
            ->seal();

        $this->scheduler->tick();

        self::assertSame(
            [[
                'level' => LogLevel::INFO,
                'message' => 'Scheduled audit log cleanup deleted 4 audit log entry(s) older than '
                    . '2026-09-24 12:00:00 (retention: 3 month(s)).',
            ]],
            $this->logEntries,
        );
    }

    public function testTicksRunHourlyAndSkipWhenNotDue(): void
    {
        $this->cleanupService
            ->expects($this->exactly(3))
            ->method('cleanup')
            ->willReturn($this->cleanupResult())
            ->seal();

        foreach ([
            '2026-12-24 12:00:00',
            '2026-12-24 12:59:59',
            '2026-12-24 13:00:00',
            '2026-12-24 13:59:59',
            '2026-12-24 14:00:00',
        ] as $time) {
            $this->clock->setNow(new DateTime($time));
            $this->scheduler->tick();
        }

        self::assertCount(3, $this->logEntries);
    }

    public function testFailureIsLoggedAndDoesNotPreventLaterScheduledRuns(): void
    {
        $attempt = 0;
        $this->cleanupService
            ->expects($this->exactly(2))
            ->method('cleanup')
            ->willReturnCallback(function () use (&$attempt): array {
                $attempt++;
                if ($attempt === 1) {
                    throw new RuntimeException('cleanup failed');
                }
                return $this->cleanupResult(deleted: 2);
            })
            ->seal();

        $this->clock->setNow(new DateTime('2026-12-24 12:00:00'));
        $this->scheduler->tick();

        $this->clock->setNow(new DateTime('2026-12-24 12:59:59'));
        $this->scheduler->tick();

        $this->clock->setNow(new DateTime('2026-12-24 13:00:00'));
        $this->scheduler->tick();

        self::assertSame(
            [
                [
                    'level' => LogLevel::ERROR,
                    'message' => 'Scheduled audit log cleanup failed with RuntimeException: cleanup failed',
                ],
                [
                    'level' => LogLevel::INFO,
                    'message' => 'Scheduled audit log cleanup deleted 2 audit log entry(s) older than '
                        . '2026-09-24 12:00:00 (retention: 3 month(s)).',
                ],
            ],
            $this->logEntries,
        );
    }

    public function testReentrantTickDoesNotOverlapARunningCleanup(): void
    {
        $this->clock->setNow(new DateTime('2026-12-24 12:00:00'));
        $cleanupCalls = 0;
        $scheduler = null;
        $this->cleanupService
            ->expects($this->exactly(2))
            ->method('cleanup')
            ->willReturnCallback(function () use (&$cleanupCalls, &$scheduler): array {
                $cleanupCalls++;
                $scheduler->tick();
                return $this->cleanupResult();
            })
            ->seal();
        $scheduler = $this->scheduler;

        $scheduler->tick();
        self::assertSame(1, $cleanupCalls);

        $this->clock->setNow(new DateTime('2026-12-24 13:00:00'));
        $scheduler->tick();
        self::assertSame(2, $cleanupCalls);
    }

    /** @return array{deleted: int, retentionMonths: int, cutoff: string} */
    private function cleanupResult(int $deleted = 0): array
    {
        return [
            'deleted' => $deleted,
            'retentionMonths' => 3,
            'cutoff' => '2026-09-24 12:00:00',
        ];
    }
}
