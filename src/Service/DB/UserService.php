<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use InvalidArgumentException;
use PDO;
use SensitiveParameter;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\BlacklistedTagLimits;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\Constant\UserTheme;
use SmolCms\Data\Persistence\UserBlacklistedTagEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Exception\UserUpdateForbiddenException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\User\UserManagementPolicy;

readonly class UserService extends EntityService
{
    public const int SEARCH_PER_PAGE = 30;

    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private AuditLogService $auditLogService,
        private UserManagementPolicy $userManagementPolicy,
        private SessionEntityService $sessionEntityService,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    public function findOneById(int $id): ?UserEntity
    {
        $qc = new QueryCriteria();
        $qc->select(UserEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $id])
            ->maxResults(1);
        $result = $this->execute($qc);
        return $result[0] ?? null;
    }

    /** Deletes a user row and its database sessions; returns false when the id does not exist. */
    public function deleteById(int $id): bool
    {
        return $this->withinTransaction(function () use ($id): bool {
            $criteria = new QueryCriteria();
            $criteria->delete(UserEntity::class)
                ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
                ->withParameters(['id' => $id]);
            $statement = $this->prepare($criteria);
            $statement->execute();
            $deleted = $statement->rowCount() > 0;
            if ($deleted) {
                $this->sessionEntityService->deleteForUser($id);
            }
            return $deleted;
        });
    }

    /**
     * @return array{users: list<array{id: int, loginName: string, displayName: string, accessLevel: AccessLevel, registerDate: string}>, page: int, perPage: int, total: int}
     */
    public function searchUsers(int $page, string $q): array
    {
        if ($page < 1 || $page > intdiv(PHP_INT_MAX, self::SEARCH_PER_PAGE) + 1) {
            throw new InvalidArgumentException('Page must be a positive integer.');
        }

        $countCriteria = new QueryCriteria();
        $countCriteria->select(UserEntity::class);
        self::applySearchFilter($countCriteria, $q);
        $total = $this->countResults($countCriteria);

        $criteria = new QueryCriteria();
        $criteria->select(UserEntity::class)
            ->orderByColumn('id')
            ->maxResults(self::SEARCH_PER_PAGE)
            ->skipResults(($page - 1) * self::SEARCH_PER_PAGE);
        self::applySearchFilter($criteria, $q);
        $users = $this->execute($criteria) ?? [];

        return [
            'users' => array_map(
                static fn(UserEntity $user): array => [
                    'id' => $user->getId() ?? 0,
                    'loginName' => $user->getLoginName(),
                    'displayName' => $user->getDisplayName(),
                    'accessLevel' => $user->getAccessLevel(),
                    'registerDate' => $user->getRegisterDate()->format(DateTimeFormat::SQL),
                ],
                $users,
            ),
            'page' => $page,
            'perPage' => self::SEARCH_PER_PAGE,
            'total' => $total,
        ];
    }

    public function updateUser(
        int $id,
        string $displayName,
        AccessLevel $accessLevel,
        int $actorId,
        ?string $loginName = null,
        ?string $state = null,
    ): ?UserEntity
    {
        $displayName = mb_trim($displayName);
        $loginName = $loginName === null ? null : mb_trim($loginName);
        return $this->withinTransaction(function () use ($id, $displayName, $accessLevel, $actorId, $loginName, $state): ?UserEntity {
            $actor = $this->findOneById($actorId);
            if ($actor === null) {
                throw new UserUpdateForbiddenException('The user making this update no longer exists.');
            }

            $user = $this->findOneById($id);
            if ($user === null) {
                return null;
            }

            if (!$this->userManagementPolicy->canUpdate(
                $actorId,
                $actor->getAccessLevel(),
                $id,
                $user->getAccessLevel(),
                $accessLevel,
            )) {
                throw new UserUpdateForbiddenException('The user is not allowed to update this account or access level.');
            }

            $previousState = $user->getState();
            $previousLoginName = $user->getLoginName();
            $previousDisplayName = $user->getDisplayName();
            $previousAccessLevel = $user->getAccessLevel();
            if ($loginName !== null) {
                $user->setLoginName($loginName);
            }
            $user->setDisplayName($displayName);
            $user->setAccessLevel($accessLevel);
            if ($state !== null) {
                $user->setState($state);
            }
            $this->update($user);
            if ($loginName !== null && $loginName !== $previousLoginName) {
                $this->auditLogService->record(
                    $actorId,
                    AuditActionType::USER_LOGIN_NAME_CHANGED,
                    sprintf('target_user_id=%d;login_name=%s->%s', $id, $previousLoginName, $loginName),
                );
            }
            if ($displayName !== $previousDisplayName) {
                $this->auditLogService->record(
                    $actorId,
                    AuditActionType::USER_DISPLAY_NAME_CHANGED,
                    sprintf('target_user_id=%d;display_name=%s->%s', $id, $previousDisplayName, $displayName),
                );
            }
            if ($accessLevel !== $previousAccessLevel) {
                $this->auditLogService->record(
                    $actorId,
                    AuditActionType::USER_ACCESS_LEVEL_CHANGED,
                    sprintf(
                        'target_user_id=%d;access_level=%d->%d',
                        $id,
                        $previousAccessLevel->value,
                        $accessLevel->value,
                    ),
                );
            }
            if ($state !== null && $state !== $previousState) {
                $this->auditLogService->record(
                    $actorId,
                    AuditActionType::USER_STATE_CHANGED,
                    sprintf('target_user_id=%d;state=%s->%s', $id, $previousState, $state),
                );
            }
            return $user;
        });
    }

    /**
     * Changes only the display name. A full entity update would write every
     * column and can revert a concurrent role, state, or password change that
     * happened after authorization loaded the request user. The caller passes
     * the display name it loaded so the audit context can show the old value
     * without an extra read inside this update.
     */
    public function updateDisplayName(
        int $id,
        string $displayName,
        int $actorId,
        ?string $previousDisplayName = null,
    ): bool
    {
        $displayName = mb_trim($displayName);
        return $this->withinTransaction(function () use (
            $id,
            $displayName,
            $actorId,
            $previousDisplayName,
        ): bool {
            $statement = $this->pdo->prepare(
                'UPDATE user SET display_name = :display_name WHERE id = :id'
            );
            $statement->execute([
                'display_name' => $displayName,
                'id' => $id,
            ]);
            $updated = $statement->rowCount() > 0;
            if ($updated && $previousDisplayName !== $displayName) {
                $context = sprintf('target_user_id=%d;display_name=', $id);
                if ($previousDisplayName !== null) {
                    $context .= $previousDisplayName . '->';
                }
                $this->auditLogService->record(
                    $actorId,
                    AuditActionType::USER_DISPLAY_NAME_CHANGED,
                    $context . $displayName,
                );
            }
            return $updated;
        });
    }

    /**
     * Upgrades only the password hash, and only if the hash that was verified is
     * still current. In particular, a legacy login must not write a stale full
     * user row over a concurrent administrative state, role, or profile update.
     */
    public function updatePassword(
        int $id,
        #[SensitiveParameter] string $newPassword,
        #[SensitiveParameter] string $expectedPassword,
    ): bool
    {
        $criteria = new QueryCriteria();
        $criteria->update(UserEntity::class)
            ->updateFields(['password'])
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('password', QueryCriteria::OPERATOR_EQUALS, 'expected_password')
            ->withParameters([
                'id' => $id,
                'expected_password' => $expectedPassword,
                'password' => $newPassword,
            ]);
        $statement = $this->prepare($criteria);
        $statement->execute();

        return $statement->rowCount() > 0;
    }

    /**
     * Changes only the password hash after re-checking the expected hash inside
     * the write transaction. A missing user or a concurrent password change
     * returns false without writing or recording an audit entry.
     */
    public function changePassword(
        int $id,
        #[SensitiveParameter] string $newPassword,
        #[SensitiveParameter] string $expectedPassword,
        int $actorId,
    ): bool {
        return $this->withinTransaction(function () use (
            $id,
            $newPassword,
            $expectedPassword,
            $actorId,
        ): bool {
            $user = $this->findOneById($id);
            if ($user === null || $user->getPassword() !== $expectedPassword) {
                return false;
            }
            if (!$this->updatePassword($id, $newPassword, $expectedPassword)) {
                return false;
            }
            $this->auditLogService->record(
                $actorId,
                AuditActionType::USER_PASSWORD_CHANGED,
                sprintf('target_user_id=%d', $id),
            );
            return true;
        });
    }

    /**
     * Changes only the actor's theme preference. The targeted UPDATE is
     * intentionally independent of the authorization entity snapshot so a
     * concurrent role, state, profile, or password change cannot be reverted.
     */
    public function updateTheme(int $id, string $theme): bool
    {
        if (UserTheme::tryFrom($theme) === null) {
            throw new InvalidArgumentException('Theme must be either light or dark.');
        }

        return $this->withinTransaction(function () use ($id, $theme): bool {
            $criteria = new QueryCriteria();
            $criteria->update(UserEntity::class)
                ->updateFields(['theme'])
                ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
                ->withParameters([
                    'id' => $id,
                    'theme' => $theme,
                ]);
            $statement = $this->prepare($criteria);
            $statement->execute();

            return $statement->rowCount() > 0;
        });
    }

    /** @return list<string> */
    public function getBlacklistedTags(int $userId): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(UserBlacklistedTagEntity::class)
            ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
            ->withParameters(['user_id' => $userId])
            ->orderByColumn('position');
        return array_map(
            static fn(UserBlacklistedTagEntity $entry): string => $entry->getTagName(),
            $this->execute($criteria) ?? [],
        );
    }

    /**
     * Replaces the user's ordered tag blacklist. Entries are normalized like
     * tag names, de-duplicated, and limited to BlacklistedTagLimits::MAX_COUNT.
     *
     * @return list<string>|null Null when the user does not exist.
     */
    public function updateBlacklistedTags(int $userId, string $rawTags): ?array
    {
        $tags = self::normalizeBlacklistedTags($rawTags);
        return $this->withinTransaction(function () use ($userId, $tags): ?array {
            if ($this->findOneById($userId) === null) {
                return null;
            }

            $criteria = new QueryCriteria();
            $criteria->delete(UserBlacklistedTagEntity::class)
                ->andWhereColumn('user_id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
                ->withParameters(['user_id' => $userId]);
            $this->execute($criteria);

            foreach ($tags as $position => $tagName) {
                $this->saveAsNew(new UserBlacklistedTagEntity(
                    id: null,
                    userId: $userId,
                    tagName: $tagName,
                    position: $position,
                ));
            }
            return $tags;
        });
    }

    /** Creates a self-registered user and records the public registration. */
    public function register(UserEntity $user): void
    {
        $user->setLoginName(mb_trim($user->getLoginName()));
        $user->setDisplayName(mb_trim($user->getDisplayName()));
        $this->withinTransaction(function () use ($user): void {
            $this->saveAsNew($user);
            $userId = (int)$user->getId();
            foreach (BlacklistedTagLimits::DEFAULTS as $position => $tagName) {
                $this->saveAsNew(new UserBlacklistedTagEntity(
                    id: null,
                    userId: $userId,
                    tagName: $tagName,
                    position: $position,
                ));
            }
            $this->auditLogService->record(
                null,
                AuditActionType::USER_REGISTERED,
                sprintf(
                    'target_user_id=%d;login_name=%s',
                    $userId,
                    $user->getLoginName(),
                ),
            );
        });
    }

    public function recordSuccessfulLogin(int $id, ?string $clientAddress = null): ?UserEntity
    {
        return $this->withinTransaction(function () use ($id, $clientAddress): ?UserEntity {
            // The write transaction takes the SQLite write lock before this read
            // on the production connection. Recheck the account here, rather
            // than trusting the entity loaded before password verification.
            $user = $this->findOneById($id);
            if ($user === null || $user->getState() !== UserState::ACTIVE->value) {
                return null;
            }

            $lastLoginDate = new DateTime();
            if (!$this->updateLastLogin($id, $user, $lastLoginDate)) {
                // A concurrent account or credential change invalidated the
                // fresh row. Do not create a session from it.
                return null;
            }
            $user->setLastLoginDate($lastLoginDate);
            $this->auditLogService->record(
                $id,
                AuditActionType::LOGIN_SUCCEEDED,
                'login_name=' . $user->getLoginName() . ';client=' . ($clientAddress ?? 'unknown'),
            );
            return $user;
        });
    }

    private function updateLastLogin(int $id, UserEntity $user, DateTime $lastLoginDate): bool
    {
        $criteria = new QueryCriteria();
        $criteria->update(UserEntity::class)
            ->updateFields(['last_login_date'])
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->andWhereColumn('state', QueryCriteria::OPERATOR_EQUALS, 'expected_state')
            ->andWhereColumn('access_level', QueryCriteria::OPERATOR_EQUALS, 'expected_access_level')
            ->andWhereColumn('login_name', QueryCriteria::OPERATOR_EQUALS, 'expected_login_name')
            ->andWhereColumn('display_name', QueryCriteria::OPERATOR_EQUALS, 'expected_display_name')
            ->andWhereColumn('password', QueryCriteria::OPERATOR_EQUALS, 'expected_password')
            ->withParameters([
                'id' => $id,
                'expected_state' => $user->getState(),
                'expected_access_level' => $user->getAccessLevel()->value,
                'expected_login_name' => $user->getLoginName(),
                'expected_display_name' => $user->getDisplayName(),
                'expected_password' => $user->getPassword(),
                'last_login_date' => $lastLoginDate->format(DateTimeFormat::SQL),
            ]);
        $statement = $this->prepare($criteria);
        $statement->execute();

        return $statement->rowCount() > 0;
    }

    public function findOneByLoginName(string $loginName): ?UserEntity
    {
        $loginName = mb_trim($loginName);
        $qc = new QueryCriteria();
        $qc->select(UserEntity::class)
            ->andWhereColumn('login_name', QueryCriteria::OPERATOR_EQUALS, 'loginName')
            ->withParameters(['loginName' => $loginName])
            ->maxResults(1);
        $result = $this->execute($qc);
        return $result[0] ?? null;
    }

    /**
     * @param list<int> $userIds
     * @return array<int, UserEntity> Keyed by user ID.
     */
    public function findByIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $result = [];
        foreach ($userIds |> array_unique(...) |> array_values(...) |> array_chunk(?, 500) as $chunk) {
            $placeholders = [];
            $parameters = [];
            foreach ($chunk as $index => $userId) {
                $parameterName = 'user_id_' . $index;
                $placeholders[] = ':' . $parameterName;
                $parameters[$parameterName] = $userId;
            }

            $criteria = new QueryCriteria();
            $criteria->select(UserEntity::class)
                ->andWhereRaw('id IN (' . implode(', ', $placeholders) . ')')
                ->withParameters($parameters);

            foreach ($this->execute($criteria) ?? [] as $user) {
                $userId = $user->getId();
                if ($userId !== null) {
                    $result[$userId] = $user;
                }
            }
        }
        return $result;
    }

    /** @return list<string> */
    private static function normalizeBlacklistedTags(string $rawTags): array
    {
        $normalized = [];
        foreach (TagName::split($rawTags) as $tag) {
            $name = TagName::normalizeTag($tag);
            $normalized[$name] = $name;
        }
        if (count($normalized) > BlacklistedTagLimits::MAX_COUNT) {
            throw new InvalidArgumentException(
                sprintf('At most %d blacklisted tags are allowed.', BlacklistedTagLimits::MAX_COUNT),
            );
        }
        return array_values($normalized);
    }

    private static function applySearchFilter(QueryCriteria $criteria, string $q): void
    {
        if ($q === '') {
            return;
        }

        $pattern = '%' . SqlHelper::escapeLikePattern($q) . '%';
        $parameters = [
            'login_name_query' => $pattern,
            'display_name_query' => $pattern,
        ];
        $numericId = self::parseNumericId($q);
        if ($numericId !== null) {
            $parameters['user_id'] = $numericId;
        }
        $criteria->andWhereGroup(static function (QueryCriteria $group) use ($numericId): void {
            if ($numericId === null) {
                $group->andWhereRaw("login_name LIKE :login_name_query ESCAPE '\\'")
                    ->orWhereRaw("display_name LIKE :display_name_query ESCAPE '\\'");
                return;
            }
            $group->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'user_id')
                ->orWhereRaw("login_name LIKE :login_name_query ESCAPE '\\'")
                ->orWhereRaw("display_name LIKE :display_name_query ESCAPE '\\'");
        });
        $criteria->withParameters($parameters);
    }
}
