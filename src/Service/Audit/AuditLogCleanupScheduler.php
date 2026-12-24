<?php

declare(strict_types=1);

namespace SmolCms\Service\Audit;

use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\LoggingService;
use Throwable;

/**
 * Schedules audit log cleanup for the long-running worker.
 *
 * The first tick runs immediately, and later ticks run at most once per hour
 * according to the injected clock. Failures are logged and swallowed so the
 * worker keeps processing images and retries on the next interval. The
 * reentrancy guard prevents overlapping cleanup executions.
 */
class AuditLogCleanupScheduler
{
    public const int INTERVAL_SECONDS = 3600;

    private ?int $nextRunAt = null;
    private bool $running = false;

    public function __construct(
        private readonly AuditLogCleanupService $cleanupService,
        private readonly Clock $clock,
        private readonly LoggingService $loggingService,
    ) {
    }

    public function tick(): void
    {
        if ($this->running) {
            return;
        }

        $now = $this->clock->now();
        $timestamp = $now->getTimestamp();
        if ($this->nextRunAt !== null && $timestamp < $this->nextRunAt) {
            return;
        }

        $this->nextRunAt = $timestamp + self::INTERVAL_SECONDS;
        $this->running = true;
        try {
            $result = $this->cleanupService->cleanup();
            $this->loggingService->log(
                LogLevel::INFO,
                sprintf(
                    'Scheduled audit log cleanup deleted %d audit log entry(s) older than %s '
                    . '(retention: %d month(s)).',
                    $result['deleted'],
                    $result['cutoff'],
                    $result['retentionMonths'],
                ),
            );
        } catch (Throwable $exception) {
            $this->loggingService->log(
                LogLevel::ERROR,
                sprintf(
                    'Scheduled audit log cleanup failed with %s: %s',
                    $exception::class,
                    $exception->getMessage(),
                ),
            );
        } finally {
            $this->running = false;
        }
    }
}
