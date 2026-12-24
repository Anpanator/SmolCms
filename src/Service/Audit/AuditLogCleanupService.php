<?php

declare(strict_types=1);

namespace SmolCms\Service\Audit;

use DateTime;
use InvalidArgumentException;
use RuntimeException;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\GlobalSettingLimits;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\GlobalSettingsService;
use Throwable;

/**
 * Deletes audit log entries older than the effective retention period.
 *
 * The retention comes from GlobalSettingsService, so a stored override wins
 * and the configured default applies when no override exists. Invalid or
 * unreadable retention configuration aborts before any deletion, so a bad
 * value never removes entries with an unintended cutoff.
 */
readonly class AuditLogCleanupService
{
    public const int DEFAULT_BATCH_SIZE = 500;

    public function __construct(
        private AuditLogService $auditLogService,
        private GlobalSettingsService $globalSettingsService,
        private Clock $clock,
    ) {
    }

    /**
     * @return array{deleted: int, retentionMonths: int, cutoff: string}
     */
    public function cleanup(int $batchSize = self::DEFAULT_BATCH_SIZE): array
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be a positive integer.');
        }

        $retentionMonths = $this->resolveRetentionMonths();
        $cutoff = $this->cutoffFor($retentionMonths);
        $deleted = $this->auditLogService->deleteOlderThan($cutoff, $batchSize);

        return [
            'deleted' => $deleted,
            'retentionMonths' => $retentionMonths,
            'cutoff' => $cutoff->format(DateTimeFormat::SQL),
        ];
    }

    private function resolveRetentionMonths(): int
    {
        try {
            $months = $this->globalSettingsService->getAuditLogRetentionMonths();
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException(
                'Invalid audit log retention setting: ' . $exception->getMessage(),
                0,
                $exception,
            );
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Could not read the audit log retention setting: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        if ($months < GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MIN
            || $months > GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MAX) {
            throw new InvalidArgumentException(sprintf(
                'Audit log retention must be between %d and %d calendar months.',
                GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MIN,
                GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MAX,
            ));
        }

        return $months;
    }

    private function cutoffFor(int $retentionMonths): DateTime
    {
        $now = $this->clock->now();
        $targetMonthIndex = (int)$now->format('Y') * 12 + (int)$now->format('n') - 1 - $retentionMonths;
        $targetYear = intdiv($targetMonthIndex, 12);
        $targetMonth = $targetMonthIndex % 12 + 1;
        $lastDayOfTargetMonth = (int)(new DateTime(
            sprintf('%04d-%02d-01', $targetYear, $targetMonth),
            $now->getTimezone(),
        ))->format('t');
        $targetDay = min((int)$now->format('j'), $lastDayOfTargetMonth);

        $cutoff = clone $now;
        $cutoff->setDate($targetYear, $targetMonth, $targetDay);

        return $cutoff;
    }
}
