<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\UserFixtureTrait;

class ApiKeyServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    public function testGenerateStoresOnlyAHashAndKeyLookupReturnsFreshOwnerData(): void
    {
        $user = $this->createUserFixture('api-key-owner-' . bin2hex(random_bytes(4)), 'API Key Owner', AccessLevel::WIZARD);
        $userId = $user->getId();

        $apiKey = $this->apiKeyService->generateForUser($userId);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $apiKey);
        $stored = $this->apiKeyService->findForUser($userId);
        self::assertNotNull($stored);
        self::assertSame(hash('sha256', $apiKey), $stored->getKeyHash());
        self::assertNotSame($apiKey, $stored->getKeyHash());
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
        $user = $this->createUserFixture('api-key-rotate-' . bin2hex(random_bytes(4)), 'Key Rotation User');
        $userId = $user->getId();

        $oldKey = $this->apiKeyService->generateForUser($userId);
        $newKey = $this->apiKeyService->generateForUser($userId);

        self::assertNotSame($oldKey, $newKey);
        self::assertNull($this->apiKeyService->findUserDataByApiKey($oldKey));
        self::assertSame($userId, $this->apiKeyService->findUserDataByApiKey($newKey)?->id);
        self::assertTrue($this->apiKeyService->hasForUser($userId));
    }

    public function testHasForUserReflectsWhetherTheUserHasAnApiKey(): void
    {
        $user = $this->createUserFixture('api-key-presence-' . bin2hex(random_bytes(4)), 'API Key Presence User');
        $otherUser = $this->createUserFixture('api-key-presence-other-' . bin2hex(random_bytes(4)), 'Other API Key User');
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
        $user = $this->createUserFixture('api-key-delete-' . bin2hex(random_bytes(4)), 'API Key Delete User');
        $otherUser = $this->createUserFixture('api-key-delete-other-' . bin2hex(random_bytes(4)), 'Other API Key User');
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
        $user = $this->createUserFixture('api-key-last-used-' . bin2hex(random_bytes(4)), 'Last Used User');
        $userId = $user->getId();
        $apiKey = $this->apiKeyService->generateForUser($userId);
        $before = time();

        self::assertSame($userId, $this->apiKeyService->findUserDataByApiKey($apiKey)?->id);

        $lastUsedAt = $this->apiKeyService->findForUser($userId)?->getLastUsedAt();
        self::assertInstanceOf(DateTime::class, $lastUsedAt);
        self::assertGreaterThanOrEqual($before, $lastUsedAt->getTimestamp());
    }

    public function testLookupRejectsExpiredKeys(): void
    {
        $user = $this->createUserFixture('api-key-expired-' . bin2hex(random_bytes(4)), 'Expired Key User');
        $expiredKey = $this->apiKeyService->generateForUser($user->getId(), new DateTime('-1 minute'));

        self::assertNull($this->apiKeyService->findUserDataByApiKey($expiredKey));
    }

    public function testLookupAcceptsKeysThatExpireInTheFuture(): void
    {
        $user = $this->createUserFixture('api-key-expiring-' . bin2hex(random_bytes(4)), 'Expiring Key User');
        $apiKey = $this->apiKeyService->generateForUser($user->getId(), new DateTime('+1 hour'));

        self::assertSame($user->getId(), $this->apiKeyService->findUserDataByApiKey($apiKey)?->id);
    }

    public function testLookupRejectsKeysOfDisabledOrBannedOwners(): void
    {
        foreach (['disabled', 'banned'] as $state) {
            $user = $this->createUserFixture(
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
        $expiredOwner = $this->createUserFixture('api-key-unused-expired-' . bin2hex(random_bytes(4)), 'Unused Expired');
        $expiredKey = $this->apiKeyService->generateForUser($expiredOwner->getId(), new DateTime('-1 minute'));
        self::assertNull($this->apiKeyService->findUserDataByApiKey($expiredKey));
        self::assertNull($this->apiKeyService->findForUser($expiredOwner->getId())?->getLastUsedAt());

        $bannedOwner = $this->createUserFixture(
            'api-key-unused-banned-' . bin2hex(random_bytes(4)),
            'Unused Banned',
            state: 'banned',
        );
        $bannedKey = $this->apiKeyService->generateForUser($bannedOwner->getId());
        self::assertNull($this->apiKeyService->findUserDataByApiKey($bannedKey));
        self::assertNull($this->apiKeyService->findForUser($bannedOwner->getId())?->getLastUsedAt());
    }

    public function testLookupRetainsOwnerIdForAnOrphanedKeySoAuthorizationCanFailClosed(): void
    {
        $user = $this->createUserFixture('api-key-orphan-' . bin2hex(random_bytes(4)), 'Orphaned Key User');
        $userId = $user->getId();
        $apiKey = $this->apiKeyService->generateForUser($userId);
        self::assertTrue($this->withForeignKeysDisabled(fn() => $this->userService->deleteById($userId)));

        $userData = $this->apiKeyService->findUserDataByApiKey($apiKey);

        self::assertNotNull($userData);
        self::assertSame($userId, $userData->id);
        self::assertSame('', $userData->displayName);
        self::assertSame(AccessLevel::NOVICE, $userData->accessLevel);
    }

    public function testGenerateAndDeleteRecordOneAuditEntryPerAction(): void
    {
        $user = $this->createUserFixture('api-key-audit-' . bin2hex(random_bytes(4)), 'API Key Audit User');
        $userId = $user->getId();

        $this->apiKeyService->generateForUser($userId);
        $this->apiKeyService->generateForUser($userId);

        $generated = $this->auditEntriesFor($userId, AuditActionType::API_KEY_GENERATED);
        self::assertCount(2, $generated);
        self::assertSame(
            ['user_id=' . $userId . ';replaced=true', 'user_id=' . $userId],
            array_column($generated, 'context'),
        );
        self::assertSame([], $this->auditEntriesFor($userId, AuditActionType::API_KEY_DELETED));

        self::assertTrue($this->apiKeyService->deleteForUser($userId));
        self::assertFalse($this->apiKeyService->deleteForUser($userId));

        $deleted = $this->auditEntriesFor($userId, AuditActionType::API_KEY_DELETED);
        self::assertCount(1, $deleted);
        self::assertSame('user_id=' . $userId, $deleted[0]['context']);
    }

    /** @return list<array{id: int, actionType: int, context: string, time: string}> */
    private function auditEntriesFor(int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($userId, 50)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === $actionType->value)
            |> array_values(...);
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
