<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use InvalidArgumentException;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\AuditLogEntity;
use SmolCms\Exception\PersistenceException;

/**
 * Writes audit entries and deletes expired ones during retention cleanup.
 * Domain services call record() from inside the transaction that performs the
 * audited change, so a rolled-back change never leaves an entry behind.
 * Reading the log is handled by AuditLogQueryService, which keeps this service
 * free of a UserService dependency for use by UserService itself. Contexts are
 * truncated to the 255-character column limit.
 */
readonly class AuditLogService extends EntityService
{
    public const int PER_PAGE = 30;

    private const int MAX_CONTEXT_LENGTH = 255;

    public function record(?int $userId, AuditActionType $actionType, string $context): void
    {
        $this->saveAsNew(new AuditLogEntity(
            id: null,
            userId: $userId,
            actionType: $actionType,
            context: self::truncateContext($context),
            created: new DateTime(),
        ));
    }

    /**
     * Records many entries of the same action in one transaction/insert batch.
     *
     * @param list<string> $contexts
     */
    public function recordMany(?int $userId, AuditActionType $actionType, array $contexts): void
    {
        if ($contexts === []) {
            return;
        }
        $created = new DateTime();
        $entities = [];
        foreach ($contexts as $context) {
            $entities[] = new AuditLogEntity(
                id: null,
                userId: $userId,
                actionType: $actionType,
                context: self::truncateContext($context),
                created: $created,
            );
        }
        $this->saveAll($entities);
    }

    /**
     * Deletes entries with a creation timestamp strictly before $cutoff.
     *
     * Each bounded batch selects the oldest matching rows and deletes them in
     * its own immediate transaction, so the write lock is released between
     * batches and a retry or a concurrent run can safely continue from the
     * remaining rows. Cleanup never writes an audit entry of its own.
     */
    public function deleteOlderThan(DateTime $cutoff, int $batchSize): int
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be a positive integer.');
        }

        $cutoffValue = $cutoff->format(DateTimeFormat::SQL);
        $deleted = 0;
        do {
            $deletedInBatch = $this->deleteNextOlderBatch($cutoffValue, $batchSize);
            $deleted += $deletedInBatch;
        } while ($deletedInBatch === $batchSize);

        return $deleted;
    }

    private function deleteNextOlderBatch(string $cutoff, int $batchSize): int
    {
        return $this->withinTransaction(function () use ($cutoff, $batchSize): int {
            $selectCriteria = new QueryCriteria();
            $selectCriteria->select(AuditLogEntity::class)
                ->andWhereColumn('created', QueryCriteria::OPERATOR_LESS_THAN, 'cutoff')
                ->withParameters(['cutoff' => $cutoff])
                ->orderByColumn('id', QueryCriteria::ORDER_ASC)
                ->maxResults($batchSize);
            $rows = $this->execute($selectCriteria) ?? [];
            if ($rows === []) {
                return 0;
            }

            $lastRow = $rows[array_key_last($rows)];
            $maximumId = $lastRow->getId();
            if ($maximumId === null) {
                throw new PersistenceException('Selected audit log entry has no id.');
            }

            $deleteCriteria = new QueryCriteria();
            $deleteCriteria->delete(AuditLogEntity::class)
                ->andWhereColumn('created', QueryCriteria::OPERATOR_LESS_THAN, 'cutoff')
                ->andWhereColumn('id', QueryCriteria::OPERATOR_LESS_THAN_OR_EQUALS, 'maximum_id')
                ->withParameters([
                    'cutoff' => $cutoff,
                    'maximum_id' => $maximumId,
                ]);
            $statement = $this->prepare($deleteCriteria);
            $statement->execute();

            return $statement->rowCount();
        });
    }

    private static function truncateContext(string $context): string
    {
        return mb_strlen($context) > self::MAX_CONTEXT_LENGTH
            ? mb_substr($context, 0, self::MAX_CONTEXT_LENGTH)
            : $context;
    }
}
