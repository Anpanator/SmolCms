<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use PDO;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class ApiKeyServiceTest extends FunctionalTestCase
{
    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private UserService $userService;

    public function testGenerateStoresOnlyAHashAndKeyLookupReturnsFreshOwnerData(): void
    {
        $user = $this->createUser('api-key-owner-' . bin2hex(random_bytes(4)), 'API Key Owner', AccessLevel::WIZARD);
        $userId = $user->getId();

        $apiKey = $this->apiKeyService->generateForUser($userId);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $apiKey);
        $statement = $this->pdo->prepare('SELECT key_hash FROM api_key WHERE user_id = :user_id');
        $statement->execute(['user_id' => $userId]);
        $storedHash = $statement->fetchColumn();
        self::assertSame(hash('sha256', $apiKey), $storedHash);
        self::assertNotSame($apiKey, $storedHash);
        self::assertSame(
            [
                'id' => $userId,
                'displayName' => 'API Key Owner',
                'accessLevel' => AccessLevel::WIZARD,
            ],
            self::userDataSummary($this->apiKeyService->findUserDataByApiKey($apiKey)),
        );
    }

    public function testRegeneratingReplacesTheExistingKeyForAUser(): void
    {
        $user = $this->createUser('api-key-rotate-' . bin2hex(random_bytes(4)), 'Key Rotation User');
        $userId = $user->getId();

        $oldKey = $this->apiKeyService->generateForUser($userId);
        $newKey = $this->apiKeyService->generateForUser($userId);

        self::assertNotSame($oldKey, $newKey);
        self::assertNull($this->apiKeyService->findUserDataByApiKey($oldKey));
        self::assertSame($userId, $this->apiKeyService->findUserDataByApiKey($newKey)?->id);
        $count = $this->pdo->query('SELECT COUNT(*) FROM api_key WHERE user_id = ' . $userId)->fetchColumn();
        self::assertSame(1, (int)$count);
    }

    public function testHasForUserReflectsWhetherTheUserHasAnApiKey(): void
    {
        $user = $this->createUser('api-key-presence-' . bin2hex(random_bytes(4)), 'API Key Presence User');
        $otherUser = $this->createUser('api-key-presence-other-' . bin2hex(random_bytes(4)), 'Other API Key User');
        $userId = $user->getId();
        $otherUserId = $otherUser->getId();

        self::assertFalse($this->apiKeyService->hasForUser($userId));
        self::assertFalse($this->apiKeyService->hasForUser($otherUserId));

        $this->apiKeyService->generateForUser($userId);

        self::assertTrue($this->apiKeyService->hasForUser($userId));
        self::assertFalse($this->apiKeyService->hasForUser($otherUserId));
    }

    public function testDeleteForUserRemovesOnlyThatUsersKeyAndAllowsRegeneration(): void
    {
        $user = $this->createUser('api-key-delete-' . bin2hex(random_bytes(4)), 'API Key Delete User');
        $otherUser = $this->createUser('api-key-delete-other-' . bin2hex(random_bytes(4)), 'Other API Key User');
        $userId = $user->getId();
        $otherUserId = $otherUser->getId();
        $apiKey = $this->apiKeyService->generateForUser($userId);
        $otherApiKey = $this->apiKeyService->generateForUser($otherUserId);

        self::assertTrue($this->apiKeyService->deleteForUser($userId));
        self::assertFalse($this->apiKeyService->hasForUser($userId));
        self::assertNull($this->apiKeyService->findUserDataByApiKey($apiKey));
        self::assertTrue($this->apiKeyService->hasForUser($otherUserId));
        self::assertSame($otherUserId, $this->apiKeyService->findUserDataByApiKey($otherApiKey)?->id);
        self::assertFalse($this->apiKeyService->deleteForUser($userId));

        $replacementKey = $this->apiKeyService->generateForUser($userId);
        self::assertTrue($this->apiKeyService->hasForUser($userId));
        self::assertSame($userId, $this->apiKeyService->findUserDataByApiKey($replacementKey)?->id);
    }

    public function testLookupReturnsNullForUnknownKey(): void
    {
        self::assertNull($this->apiKeyService->findUserDataByApiKey(str_repeat('0', 64)));
    }

    public function testLookupRecordsLastUsedAtOnSuccessfulAuthentication(): void
    {
        $user = $this->createUser('api-key-last-used-' . bin2hex(random_bytes(4)), 'Last Used User');
        $userId = $user->getId();
        $apiKey = $this->apiKeyService->generateForUser($userId);
        $before = time();

        self::assertSame($userId, $this->apiKeyService->findUserDataByApiKey($apiKey)?->id);

        $lastUsedAt = $this->pdo->query(
            'SELECT last_used_at FROM api_key WHERE user_id = ' . $userId
        )->fetchColumn();
        self::assertIsString($lastUsedAt);
        self::assertGreaterThanOrEqual($before, strtotime($lastUsedAt));
    }

    public function testLookupRejectsExpiredKeys(): void
    {
        $user = $this->createUser('api-key-expired-' . bin2hex(random_bytes(4)), 'Expired Key User');
        $expiredKey = $this->apiKeyService->generateForUser($user->getId(), new DateTime('-1 minute'));

        self::assertNull($this->apiKeyService->findUserDataByApiKey($expiredKey));
    }

    public function testLookupAcceptsKeysThatExpireInTheFuture(): void
    {
        $user = $this->createUser('api-key-expiring-' . bin2hex(random_bytes(4)), 'Expiring Key User');
        $apiKey = $this->apiKeyService->generateForUser($user->getId(), new DateTime('+1 hour'));

        self::assertSame($user->getId(), $this->apiKeyService->findUserDataByApiKey($apiKey)?->id);
    }

    public function testLookupRejectsKeysOfDisabledOrBannedOwners(): void
    {
        foreach (['disabled', 'banned'] as $state) {
            $user = $this->createUser(
                'api-key-' . $state . '-' . bin2hex(random_bytes(4)),
                'Non-active Key User',
                state: $state,
            );
            $apiKey = $this->apiKeyService->generateForUser($user->getId());

            self::assertNull(
                $this->apiKeyService->findUserDataByApiKey($apiKey),
                "An API key of a $state user must stop authenticating.",
            );
        }
    }

    public function testRejectedKeysDoNotRecordLastUsedAt(): void
    {
        $expiredOwner = $this->createUser('api-key-unused-expired-' . bin2hex(random_bytes(4)), 'Unused Expired');
        $expiredKey = $this->apiKeyService->generateForUser($expiredOwner->getId(), new DateTime('-1 minute'));
        self::assertNull($this->apiKeyService->findUserDataByApiKey($expiredKey));
        self::assertNull($this->lastUsedAtForUser($expiredOwner->getId()));

        $bannedOwner = $this->createUser(
            'api-key-unused-banned-' . bin2hex(random_bytes(4)),
            'Unused Banned',
            state: 'banned',
        );
        $bannedKey = $this->apiKeyService->generateForUser($bannedOwner->getId());
        self::assertNull($this->apiKeyService->findUserDataByApiKey($bannedKey));
        self::assertNull($this->lastUsedAtForUser($bannedOwner->getId()));
    }

    public function testLookupRetainsOwnerIdForAnOrphanedKeySoAuthorizationCanFailClosed(): void
    {
        $user = $this->createUser('api-key-orphan-' . bin2hex(random_bytes(4)), 'Orphaned Key User');
        $userId = $user->getId();
        $apiKey = $this->apiKeyService->generateForUser($userId);
        $deleteUser = $this->pdo->prepare('DELETE FROM user WHERE id = :id');
        $deleteUser->execute(['id' => $userId]);

        $userData = $this->apiKeyService->findUserDataByApiKey($apiKey);

        self::assertNotNull($userData);
        self::assertSame($userId, $userData->id);
        self::assertSame('', $userData->displayName);
        self::assertSame(AccessLevel::NOVICE, $userData->accessLevel);
    }

    private function createUser(
        string $loginName,
        string $displayName,
        AccessLevel $accessLevel = AccessLevel::NOVICE,
        string $state = 'active',
    ): UserEntity
    {
        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: 'hashed-password',
            displayName: $displayName,
            state: $state,
            registerDate: new DateTime('2026-10-20 12:00:00'),
            lastLoginDate: null,
            accessLevel: $accessLevel,
        );
        $this->userService->saveAsNew($user);
        return $user;
    }

    private function lastUsedAtForUser(int $userId): mixed
    {
        $statement = $this->pdo->prepare('SELECT last_used_at FROM api_key WHERE user_id = :user_id');
        $statement->execute(['user_id' => $userId]);
        return $statement->fetchColumn();
    }

    /** @return array{id: int, displayName: string, accessLevel: AccessLevel}|null */
    private static function userDataSummary(?\SmolCms\Data\DTO\SessionUserData $userData): ?array
    {
        if ($userData === null) {
            return null;
        }
        return [
            'id' => $userData->id,
            'displayName' => $userData->displayName,
            'accessLevel' => $userData->accessLevel,
        ];
    }
}
