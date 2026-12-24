<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Service\Audit\AuditLogCleanupService;
use SmolCms\Service\Core\LoggingService;
use Throwable;

final readonly class AuditLogCleanupExecutor implements CliCommandExecutor
{
    public function __construct(
        private AuditLogCleanupService $auditLogCleanupService,
        private LoggingService $loggingService,
    ) {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::CLEANUP_AUDIT_LOG;
    }

    public function helptext(): string
    {
        return 'Delete audit log entries older than the configured retention. '
            . 'Usage: --cleanup-audit-log [batch-size]';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $batchSize = $this->parseBatchSize($arguments);
        if ($batchSize === null) {
            echo "Usage: --cleanup-audit-log [batch-size]\n";
            echo 'Batch size must be a positive integer; default is '
                . AuditLogCleanupService::DEFAULT_BATCH_SIZE . ".\n";
            return;
        }

        try {
            $result = $this->auditLogCleanupService->cleanup($batchSize);
        } catch (Throwable $exception) {
            $this->loggingService->log(
                LogLevel::ERROR,
                sprintf('Audit log cleanup failed with %s: %s', $exception::class, $exception->getMessage()),
            );
            throw $exception;
        }

        $message = sprintf(
            'Deleted %d audit log entry(s) older than %s (retention: %d month(s)).',
            $result['deleted'],
            $result['cutoff'],
            $result['retentionMonths'],
        );
        $this->loggingService->log(LogLevel::INFO, 'Audit log cleanup: ' . $message);
        echo $message . "\n";
    }

    private function parseBatchSize(array $arguments): ?int
    {
        $raw = $arguments[0] ?? null;
        if ($raw === null) {
            return AuditLogCleanupService::DEFAULT_BATCH_SIZE;
        }
        if (!is_string($raw) || !ctype_digit($raw) || (int)$raw < 1) {
            return null;
        }
        return (int)$raw;
    }
}
