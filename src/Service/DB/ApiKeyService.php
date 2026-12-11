<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use PDO;
use SensitiveParameter;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\ApiKeyEntity;
use SmolCms\Service\Core\CaseConverter;

readonly class ApiKeyService extends EntityService
{
    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private UserService $userService,
        private AuditLogService $auditLogService,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /** Generates and stores the hash of a new API key, replacing any existing key for the user. */
    public function generateForUser(int $userId, ?DateTime $expiresAt = null): string
    {
        $apiKey = bin2hex(random_bytes(32));

        $this->withinTransaction(function () use ($userId, $apiKey, $expiresAt): void {
            $replaced = $this->deleteForUserWithoutAudit($userId);
            $this->saveAsNew(new ApiKeyEntity(
                id: null,
                userId: $userId,
                keyHash: hash('sha256', $apiKey),
                created: new DateTime(),
                lastUsedAt: null,
                expiresAt: $expiresAt,
            ));
            $context = 'user_id=' . $userId;
            if ($replaced) {
                $context .= ';replaced=true';
            }
            $this->auditLogService->record($userId, AuditActionType::API_KEY_GENERATED, $context);
        });

        return $apiKey;
    }

    public function findForUser(int $userId): ?ApiKeyEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(ApiKeyEntity::class)
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['user_id' => $userId])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    public function hasForUser(int $userId): bool
    {
        return $this->findForUser($userId) !== null;
    }

    public function deleteForUser(int $userId): bool
    {
        return $this->withinTransaction(function () use ($userId): bool {
            if (!$this->deleteForUserWithoutAudit($userId)) {
                return false;
            }
            $this->auditLogService->record(
                $userId,
                AuditActionType::API_KEY_DELETED,
                'user_id=' . $userId,
            );
            return true;
        });
    }

    private function deleteForUserWithoutAudit(int $userId): bool
    {
        $criteria = new QueryCriteria();
        $criteria->delete(ApiKeyEntity::class)
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['user_id' => $userId]);
        $statement = $this->prepare($criteria);
        $statement->execute();
        return $statement->rowCount() > 0;
    }

    public function findUserDataByApiKey(#[SensitiveParameter] string $apiKey): ?SessionUserData
    {
        $criteria = new QueryCriteria();
        $criteria->select(ApiKeyEntity::class)
            ->andWhereColumn('key_hash', QueryCriteria::OPERATOR_EQUALS, 'key_hash')
            ->withParameters(['key_hash' => hash('sha256', $apiKey)])
            ->maxResults(1);
        $apiKeyEntity = ($this->execute($criteria) ?? [])[0] ?? null;
        if ($apiKeyEntity === null) {
            return null;
        }

        $now = new DateTime();
        if ($apiKeyEntity->getExpiresAt() !== null && $apiKeyEntity->getExpiresAt() <= $now) {
            return null;
        }

        $user = $this->userService->findOneById($apiKeyEntity->getUserId());

        // Keep an orphaned key's owner ID so authorization can return 403 instead of treating it as invalid.
        if ($user === null) {
            return new SessionUserData(
                id: $apiKeyEntity->getUserId(),
                displayName: '',
                accessLevel: AccessLevel::NOVICE,
            );
        }

        if ($user->getState() !== UserState::ACTIVE->value) {
            return null;
        }

        $apiKeyEntity->setLastUsedAt($now);
        $this->update($apiKeyEntity);

        return new SessionUserData(
            id: (int)$user->getId(),
            displayName: $user->getDisplayName(),
            accessLevel: $user->getAccessLevel(),
        );
    }
}
