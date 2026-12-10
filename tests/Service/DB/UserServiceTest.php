<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use PDO;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Exception\UserUpdateForbiddenException;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class UserServiceTest extends FunctionalTestCase
{
    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    public function testFindOneByLoginNameAndId_returnsSavedUser(): void
    {
        $registerDate = new DateTime('2024-02-03 04:05:06');
        $lastLoginDate = new DateTime('2024-03-04 05:06:07');
        $user = new UserEntity(
            id: null,
            loginName: 'user-service-found',
            password: 'hashed-password',
            displayName: 'Found User',
            state: 'active',
            registerDate: $registerDate,
            lastLoginDate: $lastLoginDate,
            accessLevel: AccessLevel::FELLOW,
        );

        $this->userService->saveAsNew($user);

        $resultByLoginName = $this->userService->findOneByLoginName('user-service-found');
        $resultById = $this->userService->findOneById($user->getId());

        self::assertNotNull($resultByLoginName);
        self::assertNotNull($resultById);
        self::assertSame($user->getId(), $resultByLoginName->getId());
        self::assertSame($user->getId(), $resultById->getId());
        self::assertSame('Found User', $resultByLoginName->getDisplayName());
        self::assertSame('2024-02-03 04:05:06', $resultByLoginName->getRegisterDate()->format('Y-m-d H:i:s'));
        self::assertSame('2024-03-04 05:06:07', $resultByLoginName->getLastLoginDate()?->format('Y-m-d H:i:s'));
        self::assertSame(AccessLevel::FELLOW, $resultByLoginName->getAccessLevel());
    }

    public function testFindOneByLoginNameAndId_returnsNullWhenUserDoesNotExist(): void
    {
        self::assertNull($this->userService->findOneByLoginName('user-service-missing'));
        self::assertNull($this->userService->findOneById(PHP_INT_MAX));
    }

    public function testSaveOrUpdate_updatesExistingUser(): void
    {
        $user = new UserEntity(
            id: null,
            loginName: 'user-service-update',
            password: 'hashed-password',
            displayName: 'Before Update',
            state: 'active',
            registerDate: new DateTime('2024-01-01 00:00:00'),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);
        $user->setDisplayName('After Update');

        $this->userService->saveOrUpdate($user);

        $savedUser = $this->userService->findOneById($user->getId());
        self::assertNotNull($savedUser);
        self::assertSame('After Update', $savedUser->getDisplayName());
    }

    public function testUpdateUserRejectsGrantingAnAccessLevelAtOrAboveTheActor(): void
    {
        $actor = new UserEntity(
            id: null,
            loginName: 'user-service-actor',
            password: 'hashed-password',
            displayName: 'Moderator',
            state: 'active',
            registerDate: new DateTime('2026-10-20 12:00:00'),
            lastLoginDate: null,
            accessLevel: AccessLevel::MOD,
        );
        $target = new UserEntity(
            id: null,
            loginName: 'user-service-target',
            password: 'hashed-password',
            displayName: 'Novice',
            state: 'active',
            registerDate: new DateTime('2026-10-20 12:00:00'),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($actor);
        $this->userService->saveAsNew($target);

        try {
            $this->userService->updateUser(
                $target->getId(),
                'Escalated Novice',
                AccessLevel::ADMIN,
                $actor->getId(),
            );
            self::fail('A moderator must not grant an admin role.');
        } catch (UserUpdateForbiddenException) {
            $reloaded = $this->userService->findOneById($target->getId());
            self::assertNotNull($reloaded);
            self::assertSame('Novice', $reloaded->getDisplayName());
            self::assertSame(AccessLevel::NOVICE, $reloaded->getAccessLevel());
        }
    }

    public function testUpdateUserCanChangeState(): void
    {
        $actor = new UserEntity(
            id: null,
            loginName: 'user-service-state-actor',
            password: 'hashed-password',
            displayName: 'State Actor',
            state: 'active',
            registerDate: new DateTime('2026-10-20 12:00:00'),
            lastLoginDate: null,
            accessLevel: AccessLevel::MOD,
        );
        $target = new UserEntity(
            id: null,
            loginName: 'user-service-state-target',
            password: 'hashed-password',
            displayName: 'State Target',
            state: 'active',
            registerDate: new DateTime('2026-10-20 12:00:00'),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($actor);
        $this->userService->saveAsNew($target);

        $updated = $this->userService->updateUser(
            $target->getId(),
            'State Target',
            AccessLevel::NOVICE,
            $actor->getId(),
            null,
            'disabled',
        );

        self::assertNotNull($updated);
        self::assertSame('disabled', $updated->getState());
        self::assertSame('disabled', $this->userService->findOneById($target->getId())->getState());
    }

    public function testUpdateUserRecordsStateChangeAuditForDirectServiceCall(): void
    {
        $actor = $this->createUserWithAccessLevel(
            'user-audit-actor-' . bin2hex(random_bytes(4)),
            'Audit Actor',
            AccessLevel::MOD,
        );
        $target = $this->createUser('user-audit-target-' . bin2hex(random_bytes(4)), 'Audit Target');

        $updated = $this->userService->updateUser(
            $target->getId(),
            $target->getDisplayName(),
            AccessLevel::NOVICE,
            $actor->getId(),
            null,
            'disabled',
        );

        self::assertNotNull($updated);
        $entries = $this->auditEntriesFor($actor->getId(), AuditActionType::USER_STATE_CHANGED);
        self::assertCount(1, $entries);
        self::assertSame(
            sprintf('target_user_id=%d;state=active->disabled', $target->getId()),
            $entries[0]['context'],
        );
    }

    public function testUpdateUserDoesNotRecordAuditWhenStateIsUnchanged(): void
    {
        $actor = $this->createUserWithAccessLevel(
            'user-audit-noop-actor-' . bin2hex(random_bytes(4)),
            'Noop Actor',
            AccessLevel::MOD,
        );
        $target = $this->createUser('user-audit-noop-target-' . bin2hex(random_bytes(4)), 'Noop Target');

        $this->userService->updateUser(
            $target->getId(),
            $target->getDisplayName(),
            AccessLevel::NOVICE,
            $actor->getId(),
            null,
            'active',
        );

        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::USER_STATE_CHANGED));
    }

    public function testUpdateUserRollsBackWhenAuditWriteFails(): void
    {
        $actor = $this->createUserWithAccessLevel(
            'user-audit-rollback-actor-' . bin2hex(random_bytes(4)),
            'Rollback Actor',
            AccessLevel::MOD,
        );
        $target = $this->createUser('user-audit-rollback-target-' . bin2hex(random_bytes(4)), 'Rollback Target');
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );

        try {
            $this->userService->updateUser(
                $target->getId(),
                $target->getDisplayName(),
                AccessLevel::NOVICE,
                $actor->getId(),
                null,
                'disabled',
            );
            self::fail('Updating the state must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the update transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertSame('active', $this->userService->findOneById($target->getId())?->getState());
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::USER_STATE_CHANGED));
    }

    public function testRecordSuccessfulLoginUpdatesLastLoginDate(): void
    {
        $user = new UserEntity(
            id: null,
            loginName: 'user-service-last-login',
            password: 'hashed-password',
            displayName: 'Last Login User',
            state: 'active',
            registerDate: new DateTime('2026-10-20 12:00:00'),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);
        self::assertNull($user->getLastLoginDate());

        $updated = $this->userService->recordSuccessfulLogin($user->getId());

        self::assertNotNull($updated);
        self::assertNotNull($updated->getLastLoginDate());
        self::assertGreaterThan(time() - 60, $updated->getLastLoginDate()->getTimestamp());
        self::assertNull($this->userService->recordSuccessfulLogin(PHP_INT_MAX));
    }

    public function testSearchUsersEscapesLikeMetacharactersLiterally(): void
    {
        $marker = 'user-search-' . bin2hex(random_bytes(4)) . '-';
        $cases = [
            'percent' => [$marker . '%tail', $marker . 'Xtail'],
            'underscore' => [$marker . '_tail', $marker . 'Xtail'],
            'backslash' => [$marker . '\\tail', $marker . 'tail'],
        ];
        $createdDecoys = [];

        foreach ($cases as $label => [$literalQuery, $wildcardDecoy]) {
            $matchingUser = $this->createUser('login-' . $literalQuery, 'Matching ' . $label);
            if (!isset($createdDecoys[$wildcardDecoy])) {
                $this->createUser('login-' . $wildcardDecoy, 'Decoy ' . $label);
                $createdDecoys[$wildcardDecoy] = true;
            }

            $result = $this->userService->searchUsers(1, $literalQuery);

            self::assertSame(1, $result['total'], "The $label search metacharacter must be literal.");
            self::assertSame([$matchingUser->getId()], array_column($result['users'], 'id'));
        }
    }

    public function testSearchUsersNumericQueriesMatchNamesAndIdsAndHandleOverflow(): void
    {
        $numericName = '83194627';
        $loginMatch = $this->createUser('numeric-login-' . $numericName, 'Login Match');
        $displayMatch = $this->createUser('numeric-display-match', 'Display Match ' . $numericName);

        $nameMatches = $this->userService->searchUsers(1, $numericName);
        self::assertSame(2, $nameMatches['total']);
        self::assertEqualsCanonicalizing(
            [$loginMatch->getId(), $displayMatch->getId()],
            array_column($nameMatches['users'], 'id'),
        );

        $idMatches = $this->userService->searchUsers(1, (string)$loginMatch->getId());
        self::assertContains($loginMatch->getId(), array_column($idMatches['users'], 'id'));
        $leadingZeroMatches = $this->userService->searchUsers(1, '000000' . $loginMatch->getId());
        self::assertContains($loginMatch->getId(), array_column($leadingZeroMatches['users'], 'id'));

        $zeroName = $this->createUser('zero-query-000', 'Zero Query');
        $zeroMatches = $this->userService->searchUsers(1, '000');
        self::assertContains($zeroName->getId(), array_column($zeroMatches['users'], 'id'));

        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 5);
        $overflowUser = $this->createUser('numeric-overflow-' . $overflow, 'Overflow User');
        $overflowMatches = $this->userService->searchUsers(1, $overflow);
        self::assertSame([$overflowUser->getId()], array_column($overflowMatches['users'], 'id'));
    }

    public function testSearchUsersEmptyQueryReturnsUnfilteredPageMetadata(): void
    {
        $this->createUser('empty-search-' . bin2hex(random_bytes(4)), 'Empty Search');
        $expectedTotal = (int)$this->pdo->query('SELECT COUNT(*) FROM user')->fetchColumn();

        $result = $this->userService->searchUsers(1, '');

        self::assertSame($expectedTotal, $result['total']);
        self::assertSame(1, $result['page']);
        self::assertSame(30, $result['perPage']);
        self::assertCount(min(30, $expectedTotal), $result['users']);
    }

    public function testUpdateDisplayNameDoesNotRevertConcurrentRoleStateOrPasswordChanges(): void
    {
        $user = $this->createUser('display-name-lost-update', 'Original Name');
        $userId = $user->getId();
        self::assertNotNull($userId);

        // Simulate another request changing fields after this request loaded
        // its authorization row but before the display-name update.
        $concurrent = $this->userService->findOneById($userId);
        self::assertNotNull($concurrent);
        $concurrent->setAccessLevel(AccessLevel::ADMIN);
        $concurrent->setState('disabled');
        $concurrent->setPassword('concurrent-password-hash');
        $this->userService->update($concurrent);

        self::assertTrue($this->userService->updateDisplayName($userId, 'Updated Name'));
        self::assertFalse($this->userService->updateDisplayName(PHP_INT_MAX, 'Missing User'));

        $updated = $this->userService->findOneById($userId);
        self::assertNotNull($updated);
        self::assertSame('Updated Name', $updated->getDisplayName());
        self::assertSame(AccessLevel::ADMIN, $updated->getAccessLevel());
        self::assertSame('disabled', $updated->getState());
        self::assertSame('concurrent-password-hash', $updated->getPassword());
    }

    /** @return list<array{id: int, actionType: int, context: string, time: string}> */
    private function auditEntriesFor(int $userId, AuditActionType $actionType): array
    {
        return array_values(array_filter(
            $this->auditLogQueryService->getRecentEntriesForUser($userId, 50),
            static fn(array $entry): bool => $entry['actionType'] === $actionType->value,
        ));
    }

    private function createUser(string $loginName, string $displayName): UserEntity
    {
        return $this->createUserWithAccessLevel($loginName, $displayName, AccessLevel::NOVICE);
    }

    private function createUserWithAccessLevel(
        string $loginName,
        string $displayName,
        AccessLevel $accessLevel,
    ): UserEntity
    {
        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: 'hashed-password',
            displayName: $displayName,
            state: 'active',
            registerDate: new DateTime('2026-10-20 12:00:00'),
            lastLoginDate: null,
            accessLevel: $accessLevel,
        );
        $this->userService->saveAsNew($user);
        return $user;
    }
}
