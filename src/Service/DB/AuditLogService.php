<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Persistence\AuditLogEntity;

/**
 * Writes audit entries. Domain services call this from inside the transaction
 * that performs the audited change, so a rolled-back change never leaves an
 * entry behind. Reading the log is handled by AuditLogQueryService, which keeps
 * this service free of a UserService dependency for use by UserService itself.
 * Contexts are truncated to the 255-character column limit.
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

    private static function truncateContext(string $context): string
    {
        return mb_strlen($context) > self::MAX_CONTEXT_LENGTH
            ? mb_substr($context, 0, self::MAX_CONTEXT_LENGTH)
            : $context;
    }
}
