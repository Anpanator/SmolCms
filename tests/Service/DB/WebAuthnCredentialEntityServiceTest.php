<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use PDO;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;
use SmolCms\TestUtils\WebAuthnCredentialFixtureTrait;

class WebAuthnCredentialEntityServiceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use UserFixtureTrait;
    use WebAuthnCredentialFixtureTrait;

    #[Autowire]
    private WebAuthnCredentialEntityService $credentialService;

    #[Autowire]
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    public function testRoundTripUpdateAndLookups(): void
    {
        $owner = $this->createCredentialUser('owner');
        $other = $this->createCredentialUser('other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: 'credential-round-trip',
            publicKey: 'cHVibGljLWtleS1yb3VuZC10cmlw',
            algorithm: WebAuthnCredentialEntity::ALGORITHM_RS256,
            signCount: 4,
            name: 'Work key',
            transports: 'usb,nfc',
            createdAt: new DateTime('2026-12-30 09:00:00'),
            lastUsedAt: new DateTime('2026-12-30 11:00:00'),
        );
        $credentialId = IdTestUtils::requireId($credential->getId());
        $hash = hash('sha256', 'credential-round-trip');

        $loaded = $this->credentialService->findOneByCredentialIdHash($hash);
        self::assertNotNull($loaded);
        self::assertSame($credentialId, $loaded->getId());
        self::assertSame($ownerId, $loaded->getUserId());
        self::assertSame('credential-round-trip', $loaded->getCredentialId());
        self::assertSame($hash, $loaded->getCredentialIdHash());
        self::assertSame('cHVibGljLWtleS1yb3VuZC10cmlw', $loaded->getPublicKey());
        self::assertSame(WebAuthnCredentialEntity::ALGORITHM_RS256, $loaded->getAlgorithm());
        self::assertSame(4, $loaded->getSignCount());
        self::assertSame('Work key', $loaded->getName());
        self::assertSame('usb,nfc', $loaded->getTransports());
        self::assertSame('2026-12-30 09:00:00', $loaded->getCreatedAt()->format(DateTimeFormat::SQL));
        self::assertSame('2026-12-30 11:00:00', $loaded->getLastUsedAt()?->format(DateTimeFormat::SQL));

        self::assertSame(
            $credentialId,
            $this->credentialService->findOneByIdAndUserId($credentialId, $ownerId)?->getId(),
        );
        self::assertNull($this->credentialService->findOneByIdAndUserId($credentialId, $otherId));
        self::assertNull($this->credentialService->findOneByIdAndUserId($credentialId + 1000, $ownerId));
        self::assertNull($this->credentialService->findOneByCredentialIdHash(str_repeat('f', 64)));

        $loaded->setName('Renamed key');
        $loaded->setTransports(null);
        $loaded->setSignCount(8);
        $loaded->setLastUsedAt(new DateTime('2026-12-30 12:30:00'));
        $this->credentialService->update($loaded);

        $updated = $this->credentialService->findOneByCredentialIdHash($hash);
        self::assertNotNull($updated);
        self::assertSame('Renamed key', $updated->getName());
        self::assertNull($updated->getTransports());
        self::assertSame(8, $updated->getSignCount());
        self::assertSame('2026-12-30 12:30:00', $updated->getLastUsedAt()?->format(DateTimeFormat::SQL));
    }

    public function testFindByUserIdOrdersNewestFirstAndScopesToUser(): void
    {
        $owner = $this->createCredentialUser('list-owner');
        $other = $this->createCredentialUser('list-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());

        $older = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            createdAt: new DateTime('2026-12-30 09:00:00'),
        );
        $newer = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            createdAt: new DateTime('2026-12-30 12:00:00'),
        );
        $tieNewer = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            createdAt: new DateTime('2026-12-30 12:00:00'),
        );
        $foreign = $this->createWebAuthnCredentialFixture(
            userId: $otherId,
            createdAt: new DateTime('2026-12-30 13:00:00'),
        );

        self::assertSame(
            [$tieNewer->getId(), $newer->getId(), $older->getId()],
            $this->credentialService->findByUserId($ownerId)
                |> array_map(static fn(WebAuthnCredentialEntity $entity): ?int => $entity->getId(), ?),
        );
        self::assertSame(
            [$foreign->getId()],
            $this->credentialService->findByUserId($otherId)
                |> array_map(static fn(WebAuthnCredentialEntity $entity): ?int => $entity->getId(), ?),
        );
        self::assertSame([], $this->credentialService->findByUserId(999_999));

        self::assertSame(3, $this->credentialService->countByUserId($ownerId));
        self::assertSame(1, $this->credentialService->countByUserId($otherId));
        self::assertSame(0, $this->credentialService->countByUserId(999_999));
        self::assertTrue($this->credentialService->hasByUserId($ownerId));
        self::assertTrue($this->credentialService->hasByUserId($otherId));
        self::assertFalse($this->credentialService->hasByUserId(999_999));
    }

    public function testDuplicateCredentialHashReturnsFalseAndRejectsNonUniqueFailures(): void
    {
        $owner = $this->createCredentialUser('duplicate');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $first = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: 'original-credential',
        );
        $firstId = IdTestUtils::requireId($first->getId());
        $hash = hash('sha256', 'original-credential');

        $duplicate = self::newWebAuthnCredentialEntity(
            id: null,
            userId: $ownerId,
            credentialId: 'other-credential',
            credentialIdHash: $hash,
        );
        self::assertFalse($this->credentialService->saveAsNewIfUnique($duplicate));
        self::assertNull($duplicate->getId());
        self::assertSame($firstId, $this->credentialService->findOneByCredentialIdHash($hash)?->getId());
        self::assertSame(1, $this->credentialService->countByUserId($ownerId));

        $unique = self::newWebAuthnCredentialEntity(
            id: null,
            userId: $ownerId,
            credentialId: 'unique-credential',
        );
        self::assertTrue($this->credentialService->saveAsNewIfUnique($unique));
        self::assertNotNull($unique->getId());
        self::assertSame(2, $this->credentialService->countByUserId($ownerId));

        $duplicateDirect = self::newWebAuthnCredentialEntity(
            id: null,
            userId: $ownerId,
            credentialId: 'direct-duplicate',
            credentialIdHash: $hash,
        );
        $this->assertThrows(
            PersistenceException::class,
            fn() => $this->credentialService->saveAsNew($duplicateDirect),
        );

        $orphan = self::newWebAuthnCredentialEntity(
            id: null,
            userId: 999_999,
            credentialId: 'orphan-credential',
        );
        $this->assertThrows(
            PersistenceException::class,
            fn() => $this->credentialService->saveAsNewIfUnique($orphan),
        );
    }

    public function testUpdateSignCountIsConditionalAndUpdatesOnlyCounterAndTimestamp(): void
    {
        $owner = $this->createCredentialUser('counter-owner');
        $other = $this->createCredentialUser('counter-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: 'counter-credential',
            publicKey: 'cHVibGljLWtleQ',
            signCount: 0,
            name: 'Counter key',
            transports: 'internal',
            createdAt: new DateTime('2026-12-30 09:00:00'),
        );
        $credentialId = IdTestUtils::requireId($credential->getId());

        self::assertTrue($this->credentialService->updateSignCount(
            $credentialId,
            $ownerId,
            0,
            5,
            new DateTime('2026-12-30 12:00:00'),
        ));
        $updated = $this->credentialService->findOneByIdAndUserId($credentialId, $ownerId);
        self::assertNotNull($updated);
        self::assertSame(5, $updated->getSignCount());
        self::assertSame('2026-12-30 12:00:00', $updated->getLastUsedAt()?->format(DateTimeFormat::SQL));
        self::assertSame('Counter key', $updated->getName());
        self::assertSame('cHVibGljLWtleQ', $updated->getPublicKey());
        self::assertSame('2026-12-30 09:00:00', $updated->getCreatedAt()->format(DateTimeFormat::SQL));

        self::assertFalse($this->credentialService->updateSignCount(
            $credentialId,
            $ownerId,
            0,
            9,
            new DateTime('2026-12-30 13:00:00'),
        ));
        self::assertFalse($this->credentialService->updateSignCount(
            $credentialId,
            $otherId,
            5,
            6,
            new DateTime('2026-12-30 13:00:00'),
        ));
        self::assertFalse($this->credentialService->updateSignCount(
            $credentialId + 1000,
            $ownerId,
            5,
            6,
            new DateTime('2026-12-30 13:00:00'),
        ));
        $unchanged = $this->credentialService->findOneByIdAndUserId($credentialId, $ownerId);
        self::assertNotNull($unchanged);
        self::assertSame(5, $unchanged->getSignCount());
        self::assertSame('2026-12-30 12:00:00', $unchanged->getLastUsedAt()?->format(DateTimeFormat::SQL));

        self::assertTrue($this->credentialService->updateSignCount(
            $credentialId,
            $ownerId,
            5,
            5,
            new DateTime('2026-12-30 14:00:00'),
        ));
        $sameCounter = $this->credentialService->findOneByIdAndUserId($credentialId, $ownerId);
        self::assertNotNull($sameCounter);
        self::assertSame(5, $sameCounter->getSignCount());
        self::assertSame('2026-12-30 14:00:00', $sameCounter->getLastUsedAt()?->format(DateTimeFormat::SQL));
    }

    public function testNonzeroCounterRaceRollsBackTheLosingAssertionClaim(): void
    {
        $owner = $this->createCredentialUser('counter-race-owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: 'counter-race-credential',
            signCount: 4,
        );
        $credentialId = IdTestUtils::requireId($credential->getId());

        self::assertTrue($this->credentialService->updateSignCount(
            $credentialId,
            $ownerId,
            4,
            5,
            new DateTime('2026-12-30 12:00:00'),
            'assertion-winner',
        ));
        self::assertFalse($this->credentialService->updateSignCount(
            $credentialId,
            $ownerId,
            4,
            6,
            new DateTime('2026-12-30 12:01:00'),
            'assertion-loser',
        ));

        $stored = $this->credentialService->findOneByIdAndUserId($credentialId, $ownerId);
        self::assertNotNull($stored);
        self::assertSame(5, $stored->getSignCount());
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM webauthn_assertion_claim')->fetchColumn());
        self::assertSame(
            'assertion-winner',
            $this->pdo->query('SELECT assertion_hash FROM webauthn_assertion_claim')->fetchColumn(),
        );
    }

    public function testZeroToZeroUpdateRequiresASingleUseAssertionHash(): void
    {
        $owner = $this->createCredentialUser('zero-update-owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: 'zero-update-credential',
            signCount: 0,
        );
        $credentialId = IdTestUtils::requireId($credential->getId());
        $claimedAt = new DateTime('2026-12-30 12:00:00');

        self::assertFalse($this->credentialService->updateSignCount(
            $credentialId,
            $ownerId,
            0,
            0,
            $claimedAt,
        ));
        self::assertTrue($this->credentialService->updateSignCount(
            $credentialId,
            $ownerId,
            0,
            0,
            $claimedAt,
            'assertion-one',
        ));
        self::assertFalse($this->credentialService->updateSignCount(
            $credentialId,
            $ownerId,
            0,
            0,
            $claimedAt,
            'assertion-one',
        ));
        self::assertTrue($this->credentialService->updateSignCount(
            $credentialId,
            $ownerId,
            0,
            0,
            $claimedAt,
            'assertion-two',
        ));
        self::assertSame(2, (int)$this->pdo->query('SELECT COUNT(*) FROM webauthn_assertion_claim')->fetchColumn());
    }

    public function testDeleteByIdAndUserIdAndDeleteAllByUserId(): void
    {
        $owner = $this->createCredentialUser('delete-owner');
        $other = $this->createCredentialUser('delete-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $first = $this->createWebAuthnCredentialFixture($ownerId, credentialId: 'delete-first');
        $second = $this->createWebAuthnCredentialFixture($ownerId, credentialId: 'delete-second');
        $foreign = $this->createWebAuthnCredentialFixture($otherId, credentialId: 'delete-foreign');
        $firstId = IdTestUtils::requireId($first->getId());
        $foreignId = IdTestUtils::requireId($foreign->getId());

        self::assertFalse($this->credentialService->deleteByIdAndUserId($firstId, $otherId));
        self::assertNotNull($this->credentialService->findOneByCredentialIdHash(hash('sha256', 'delete-first')));
        self::assertTrue($this->credentialService->deleteByIdAndUserId($firstId, $ownerId));
        self::assertFalse($this->credentialService->deleteByIdAndUserId($firstId, $ownerId));
        self::assertNull($this->credentialService->findOneByCredentialIdHash(hash('sha256', 'delete-first')));

        self::assertSame(1, $this->credentialService->deleteAllByUserId($ownerId));
        self::assertSame(0, $this->credentialService->deleteAllByUserId($ownerId));
        self::assertSame(0, $this->credentialService->countByUserId($ownerId));
        self::assertNull($this->credentialService->findOneByCredentialIdHash(hash('sha256', 'delete-second')));
        self::assertNotNull($this->credentialService->findOneByIdAndUserId($foreignId, $otherId));
    }

    public function testDeletingUserCascadesToCredentials(): void
    {
        $owner = $this->createCredentialUser('cascade-owner');
        $otherOwner = $this->createCredentialUser('cascade-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($otherOwner->getId());
        $this->createWebAuthnCredentialFixture($ownerId, credentialId: 'cascade-owner-credential');
        $otherCredential = $this->createWebAuthnCredentialFixture(
            $otherId,
            credentialId: 'cascade-other-credential',
        );

        self::assertTrue($this->fixtureUserService->deleteById($ownerId));

        self::assertSame([], $this->credentialService->findByUserId($ownerId));
        self::assertSame(0, $this->credentialService->countByUserId($ownerId));
        self::assertFalse($this->credentialService->hasByUserId($ownerId));
        self::assertNull(
            $this->credentialService->findOneByCredentialIdHash(hash('sha256', 'cascade-owner-credential')),
        );
        self::assertNotNull(
            $this->credentialService->findOneByIdAndUserId(
                IdTestUtils::requireId($otherCredential->getId()),
                $otherId,
            ),
        );
    }

    private function createCredentialUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'webauthn-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'WebAuthn ' . $suffix,
        );
    }
}
