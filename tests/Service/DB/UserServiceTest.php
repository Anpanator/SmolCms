<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use InvalidArgumentException;
use PDO;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Exception\UserUpdateForbiddenException;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

use function serialize;

class UserServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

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
        $actor = $this->createUserFixture(
            'user-audit-actor-' . bin2hex(random_bytes(4)),
            'Audit Actor',
            AccessLevel::MOD,
        );
        $target = $this->createUserFixture('user-audit-target-' . bin2hex(random_bytes(4)), 'Audit Target');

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
        $actor = $this->createUserFixture(
            'user-audit-noop-actor-' . bin2hex(random_bytes(4)),
            'Noop Actor',
            AccessLevel::MOD,
        );
        $target = $this->createUserFixture('user-audit-noop-target-' . bin2hex(random_bytes(4)), 'Noop Target');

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
        $actor = $this->createUserFixture(
            'user-audit-rollback-actor-' . bin2hex(random_bytes(4)),
            'Rollback Actor',
            AccessLevel::MOD,
        );
        $target = $this->createUserFixture('user-audit-rollback-target-' . bin2hex(random_bytes(4)), 'Rollback Target');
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

    public function testUpdateUserRecordsAccessLevelLoginAndDisplayNameChanges(): void
    {
        $actor = $this->createUserFixture(
            'user-profile-audit-actor-' . bin2hex(random_bytes(4)),
            'Profile Audit Actor',
            AccessLevel::ADMIN,
        );
        $target = $this->createUserFixture(
            'user-profile-audit-target-' . bin2hex(random_bytes(4)),
            'Old Display',
        );
        $newLoginName = 'user-profile-renamed-' . bin2hex(random_bytes(4));

        $updated = $this->userService->updateUser(
            $target->getId(),
            'New Display',
            AccessLevel::FELLOW,
            $actor->getId(),
            $newLoginName,
            'active',
        );

        self::assertNotNull($updated);
        $accessEntries = $this->auditEntriesFor($actor->getId(), AuditActionType::USER_ACCESS_LEVEL_CHANGED);
        self::assertCount(1, $accessEntries);
        self::assertSame(
            sprintf('target_user_id=%d;access_level=%d->%d', $target->getId(), AccessLevel::NOVICE->value, AccessLevel::FELLOW->value),
            $accessEntries[0]['context'],
        );
        $loginEntries = $this->auditEntriesFor($actor->getId(), AuditActionType::USER_LOGIN_NAME_CHANGED);
        self::assertCount(1, $loginEntries);
        self::assertSame(
            sprintf('target_user_id=%d;login_name=%s->%s', $target->getId(), $target->getLoginName(), $newLoginName),
            $loginEntries[0]['context'],
        );
        $displayEntries = $this->auditEntriesFor($actor->getId(), AuditActionType::USER_DISPLAY_NAME_CHANGED);
        self::assertCount(1, $displayEntries);
        self::assertSame(
            sprintf('target_user_id=%d;display_name=Old Display->New Display', $target->getId()),
            $displayEntries[0]['context'],
        );
    }

    public function testUpdateUserDoesNotRecordProfileAuditEntriesWhenFieldsAreUnchanged(): void
    {
        $actor = $this->createUserFixture(
            'user-profile-noop-actor-' . bin2hex(random_bytes(4)),
            'Profile Noop Actor',
            AccessLevel::MOD,
        );
        $target = $this->createUserFixture(
            'user-profile-noop-target-' . bin2hex(random_bytes(4)),
            'Unchanged Display',
        );

        $this->userService->updateUser(
            $target->getId(),
            $target->getDisplayName(),
            AccessLevel::NOVICE,
            $actor->getId(),
            $target->getLoginName(),
            'active',
        );

        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::USER_ACCESS_LEVEL_CHANGED));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::USER_LOGIN_NAME_CHANGED));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::USER_DISPLAY_NAME_CHANGED));
    }

    public function testUpdateDisplayNameRecordsTheActorAndOldValue(): void
    {
        $user = $this->createUserFixture('user-display-audit-' . bin2hex(random_bytes(4)), 'Display Before');

        self::assertTrue($this->userService->updateDisplayName(
            $user->getId(),
            'Display After',
            $user->getId(),
            'Display Before',
        ));
        self::assertTrue($this->userService->updateDisplayName(
            $user->getId(),
            'Display After',
            $user->getId(),
            'Display After',
        ));

        $entries = $this->auditEntriesFor($user->getId(), AuditActionType::USER_DISPLAY_NAME_CHANGED);
        self::assertCount(1, $entries);
        self::assertSame(
            sprintf('target_user_id=%d;display_name=Display Before->Display After', $user->getId()),
            $entries[0]['context'],
        );
    }

    public function testUpdateDisplayNameRollsBackWhenAuditWriteFails(): void
    {
        $user = $this->createUserFixture('user-display-rollback-' . bin2hex(random_bytes(4)), 'Rollback Before');
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );

        try {
            $this->userService->updateDisplayName($user->getId(), 'Rollback After', $user->getId(), 'Rollback Before');
            self::fail('Updating the display name must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the update transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertSame('Rollback Before', $this->userService->findOneById($user->getId())?->getDisplayName());
        self::assertSame([], $this->auditEntriesFor($user->getId(), AuditActionType::USER_DISPLAY_NAME_CHANGED));
    }

    public function testRegisterCreatesTheUserAndRecordsAnAnonymousAuditEntry(): void
    {
        $loginName = 'registered-audit-' . bin2hex(random_bytes(4));
        $user = self::newUserEntity(null, $loginName, 'Registered Audit User');

        $this->userService->register($user);

        self::assertNotNull($user->getId());
        self::assertNotNull($this->userService->findOneByLoginName($loginName));
        $entries = $this->auditLogQueryService->getRecentEntriesForUser(null, 10)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::USER_REGISTERED->value)
            |> array_values(...);
        self::assertCount(1, $entries);
        self::assertSame(
            sprintf('target_user_id=%d;login_name=%s', $user->getId(), $loginName),
            $entries[0]['context'],
        );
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

    public function testUpdatePasswordDoesNotRevertConcurrentAccountChanges(): void
    {
        $user = $this->createUserFixture('password-rehash-race', 'Original Name', AccessLevel::FELLOW);
        $userId = IdTestUtils::requireId($user->getId());
        $stale = $this->userService->findOneById($userId);
        $concurrent = $this->userService->findOneById($userId);
        self::assertNotNull($stale);
        self::assertNotNull($concurrent);

        $concurrent->setLoginName('renamed-during-rehash');
        $concurrent->setDisplayName('Administrative Name');
        $concurrent->setState('disabled');
        $concurrent->setAccessLevel(AccessLevel::NOVICE);
        $this->userService->update($concurrent);

        self::assertTrue($this->userService->updatePassword(
            $userId,
            'new-password-hash',
            $stale->getPassword(),
        ));
        self::assertFalse($this->userService->updatePassword(
            $userId,
            'stale-password-hash',
            $stale->getPassword(),
        ));

        $updated = $this->userService->findOneById($userId);
        self::assertNotNull($updated);
        self::assertSame('renamed-during-rehash', $updated->getLoginName());
        self::assertSame('Administrative Name', $updated->getDisplayName());
        self::assertSame('disabled', $updated->getState());
        self::assertSame(AccessLevel::NOVICE, $updated->getAccessLevel());
        self::assertSame('new-password-hash', $updated->getPassword());
    }

    public function testChangePasswordUpdatesOnlyPasswordRecordsAuditAndRejectsStaleHash(): void
    {
        $user = $this->createUserFixture(
            'password-change-' . bin2hex(random_bytes(4)),
            'Password Change User',
            AccessLevel::FELLOW,
            password: 'original-password-hash',
        );
        $userId = IdTestUtils::requireId($user->getId());
        $stale = $this->userService->findOneById($userId);
        self::assertNotNull($stale);

        $concurrent = $this->userService->findOneById($userId);
        self::assertNotNull($concurrent);
        $concurrent->setPassword('concurrent-password-hash');
        $concurrent->setDisplayName('Concurrent Name');
        $concurrent->setAccessLevel(AccessLevel::NOVICE);
        $concurrent->setState('disabled');
        $this->userService->update($concurrent);

        self::assertFalse($this->userService->changePassword(
            $userId,
            'new-password-hash',
            $stale->getPassword(),
            $userId,
        ));
        self::assertFalse($this->userService->changePassword(
            PHP_INT_MAX,
            'new-password-hash',
            'original-password-hash',
            $userId,
        ));
        $rejected = $this->userService->findOneById($userId);
        self::assertNotNull($rejected);
        self::assertSame('concurrent-password-hash', $rejected->getPassword());
        self::assertSame([], $this->auditEntriesFor($userId, AuditActionType::USER_PASSWORD_CHANGED));

        $fresh = $this->userService->findOneById($userId);
        self::assertNotNull($fresh);
        self::assertTrue($this->userService->changePassword(
            $userId,
            'new-password-hash',
            $fresh->getPassword(),
            $userId,
        ));
        $updated = $this->userService->findOneById($userId);
        self::assertNotNull($updated);
        self::assertSame('new-password-hash', $updated->getPassword());
        self::assertSame('Concurrent Name', $updated->getDisplayName());
        self::assertSame(AccessLevel::NOVICE, $updated->getAccessLevel());
        self::assertSame('disabled', $updated->getState());
        $entries = $this->auditEntriesFor($userId, AuditActionType::USER_PASSWORD_CHANGED);
        self::assertCount(1, $entries);
        self::assertSame(sprintf('target_user_id=%d', $userId), $entries[0]['context']);
    }

    public function testChangePasswordRollsBackWhenAuditWriteFails(): void
    {
        $user = $this->createUserFixture(
            'password-change-rollback-' . bin2hex(random_bytes(4)),
            'Password Rollback User',
            password: 'original-password-hash',
        );
        $userId = IdTestUtils::requireId($user->getId());
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );

        try {
            $this->userService->changePassword(
                $userId,
                'new-password-hash',
                'original-password-hash',
                $userId,
            );
            self::fail('Changing the password must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the update transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertSame('original-password-hash', $this->userService->findOneById($userId)?->getPassword());
        self::assertSame([], $this->auditEntriesFor($userId, AuditActionType::USER_PASSWORD_CHANGED));
    }

    public function testRecordSuccessfulLoginRejectsAConcurrentlyDisabledAccount(): void
    {
        $user = $this->createUserFixture('disabled-before-login-record', 'Disabled Before Login');
        $userId = IdTestUtils::requireId($user->getId());
        $current = $this->userService->findOneById($userId);
        self::assertNotNull($current);
        $current->setState('disabled');
        $this->userService->update($current);

        self::assertNull($this->userService->recordSuccessfulLogin($userId));
        self::assertNull($this->userService->findOneById($userId)?->getLastLoginDate());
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
            $matchingUser = $this->createUserFixture('login-' . $literalQuery, 'Matching ' . $label);
            if (!isset($createdDecoys[$wildcardDecoy])) {
                $this->createUserFixture('login-' . $wildcardDecoy, 'Decoy ' . $label);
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
        $loginMatch = $this->createUserFixture('numeric-login-' . $numericName, 'Login Match');
        $displayMatch = $this->createUserFixture('numeric-display-match', 'Display Match ' . $numericName);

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

        $zeroName = $this->createUserFixture('zero-query-000', 'Zero Query');
        $zeroMatches = $this->userService->searchUsers(1, '000');
        self::assertContains($zeroName->getId(), array_column($zeroMatches['users'], 'id'));

        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 5);
        $overflowUser = $this->createUserFixture('numeric-overflow-' . $overflow, 'Overflow User');
        $overflowMatches = $this->userService->searchUsers(1, $overflow);
        self::assertSame([$overflowUser->getId()], array_column($overflowMatches['users'], 'id'));
    }

    public function testSearchUsersEmptyQueryReturnsUnfilteredPageMetadata(): void
    {
        $this->createUserFixture('empty-search-' . bin2hex(random_bytes(4)), 'Empty Search');

        $result = $this->userService->searchUsers(1, '');

        self::assertSame(1, $result['total']);
        self::assertSame(1, $result['page']);
        self::assertSame(30, $result['perPage']);
        self::assertCount(1, $result['users']);
    }

    public function testUpdateDisplayNameDoesNotRevertConcurrentRoleStateOrPasswordChanges(): void
    {
        $user = $this->createUserFixture('display-name-lost-update', 'Original Name');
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

        self::assertTrue($this->userService->updateDisplayName($userId, 'Updated Name', $userId, 'Original Name'));
        self::assertFalse($this->userService->updateDisplayName(PHP_INT_MAX, 'Missing User', $userId));

        $updated = $this->userService->findOneById($userId);
        self::assertNotNull($updated);
        self::assertSame('Updated Name', $updated->getDisplayName());
        self::assertSame(AccessLevel::ADMIN, $updated->getAccessLevel());
        self::assertSame('disabled', $updated->getState());
        self::assertSame('concurrent-password-hash', $updated->getPassword());
    }

    public function testRegisterAssignsDefaultBlacklistedTags(): void
    {
        $user = self::newUserEntity(null, 'blacklist-register-' . bin2hex(random_bytes(4)), 'Blacklist Register');

        $this->userService->register($user);

        self::assertSame(
            ['rating: hardcore', 'ai generated'],
            $this->userService->getBlacklistedTags($user->getId()),
        );
    }

    public function testUpdateBlacklistedTagsNormalizesAllowsMetaTagsDeduplicatesAndClears(): void
    {
        $user = $this->createUserFixture('blacklist-update-' . bin2hex(random_bytes(4)), 'Blacklist Update');
        $userId = IdTestUtils::requireId($user->getId());
        self::assertSame([], $this->userService->getBlacklistedTags($userId));

        self::assertSame(
            ['ai generated', 'rating: hardcore', 'date: >2026-01-01'],
            $this->userService->updateBlacklistedTags(
                $userId,
                ' AI   Generated , Rating:   Hardcore, ai generated, date: >2026-01-01 ',
            ),
        );
        self::assertSame(
            ['ai generated', 'rating: hardcore', 'date: >2026-01-01'],
            $this->userService->getBlacklistedTags($userId),
        );

        try {
            $this->userService->updateBlacklistedTags(
                $userId,
                'one,two,three,four,five,six,seven',
            );
            self::fail('More than six blacklisted tags must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame(
                ['ai generated', 'rating: hardcore', 'date: >2026-01-01'],
                $this->userService->getBlacklistedTags($userId),
                'A rejected update must preserve the previous blacklist.',
            );
        }

        self::assertSame([], $this->userService->updateBlacklistedTags($userId, ' , '));
        self::assertSame([], $this->userService->getBlacklistedTags($userId));
        self::assertNull($this->userService->updateBlacklistedTags(PHP_INT_MAX, 'ai generated'));
    }

    /** @return list<array{id: int, actionType: int, context: string, time: string}> */
    private function auditEntriesFor(int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($userId, 50)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === $actionType->value)
            |> array_values(...);
    }

    public function testDeleteByIdRemovesTheUserAndSessionsAndReportsMissingIds(): void
    {
        $user = $this->createUserFixture('delete-user-' . bin2hex(random_bytes(4)), 'Delete User');
        $userId = IdTestUtils::requireId($user->getId());
        $retainedUserId = IdTestUtils::requireId(
            $this->createUserFixture('retained-user-' . bin2hex(random_bytes(4)), 'Retained User')->getId(),
        );
        $this->saveNativeSession('delete-user-session', $userId, 'Delete User');
        $this->saveNativeSession('retained-user-session', $retainedUserId, 'Retained User');

        self::assertTrue($this->userService->deleteById($userId));
        self::assertNull($this->userService->findOneById($userId));
        self::assertNull($this->sessionEntityService->findOneBySessionId('delete-user-session'));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId('retained-user-session'));
        self::assertFalse($this->userService->deleteById($userId));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId('retained-user-session'));
    }

    private function saveNativeSession(string $sessionId, int $userId, string $displayName): void
    {
        $data = 'absoluteExpiresAt|i:1800329643;user|'
            . serialize(new SessionUserData($userId, $displayName))
            . 'quickTagsEnabled|b:0;';
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sessionId,
            created: new DateTime('2026-01-01 00:00:00'),
            data: $data,
        ));
    }
}
