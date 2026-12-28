<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use PDO;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\ShareLinkEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\DB\ShareLinkEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class ShareLinkEntityServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private ShareLinkEntityService $shareLinkService;

    #[Autowire]
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    public function testRoundTripUpdateAndLookups(): void
    {
        $owner = $this->createShareUser('owner');
        $other = $this->createShareUser('other');
        $link = $this->createShareLink(
            ownerId: IdTestUtils::requireId($owner->getId()),
            publicId: str_repeat('a', 32),
            secret: str_repeat('b', 64),
            name: 'Budget plan',
            createdAt: '2026-12-28 10:00:00',
            expiresAt: '2026-12-29 10:00:00',
            lastUsedAt: null,
            useCount: 0,
        );
        $linkId = IdTestUtils::requireId($link->getId());
        $ownerId = IdTestUtils::requireId($owner->getId());

        $loaded = $this->shareLinkService->findOneById($linkId);
        self::assertNotNull($loaded);
        self::assertSame($linkId, $loaded->getId());
        self::assertSame(str_repeat('a', 32), $loaded->getPublicId());
        self::assertSame($ownerId, $loaded->getOwnerId());
        self::assertSame('expense_calculator', $loaded->getPageKey());
        self::assertSame('{"calculation":"5"}', $loaded->getParameters());
        self::assertSame(str_repeat('b', 64), $loaded->getSecret());
        self::assertSame('Budget plan', $loaded->getName());
        self::assertSame('2026-12-28 10:00:00', $loaded->getCreatedAt()->format(DateTimeFormat::SQL));
        self::assertSame('2026-12-29 10:00:00', $loaded->getExpiresAt()?->format(DateTimeFormat::SQL));
        self::assertNull($loaded->getLastUsedAt());
        self::assertSame(0, $loaded->getUseCount());

        self::assertSame(
            $linkId,
            $this->shareLinkService->findOneByPublicId(str_repeat('a', 32))?->getId(),
        );
        self::assertNull($this->shareLinkService->findOneByPublicId(str_repeat('f', 32)));
        self::assertNull($this->shareLinkService->findOneById($linkId + 1000));

        $loaded->setName(null);
        $loaded->setExpiresAt(null);
        $loaded->setLastUsedAt(new DateTime('2026-12-28 11:30:00'));
        $loaded->setUseCount(3);
        $this->shareLinkService->update($loaded);

        $updated = $this->shareLinkService->findOneById($linkId);
        self::assertNotNull($updated);
        self::assertNull($updated->getName());
        self::assertNull($updated->getExpiresAt());
        self::assertSame('2026-12-28 11:30:00', $updated->getLastUsedAt()?->format(DateTimeFormat::SQL));
        self::assertSame(3, $updated->getUseCount());

        self::assertNotNull(
            $this->shareLinkService->findOneByIdAndOwnerId($linkId, $ownerId),
        );
        self::assertNull(
            $this->shareLinkService->findOneByIdAndOwnerId($linkId, IdTestUtils::requireId($other->getId())),
        );
        self::assertNull($this->shareLinkService->findOneByIdAndOwnerId($linkId + 1000, $ownerId));
    }

    public function testFindByOwnerIdReturnsOwnedLinksNewestFirst(): void
    {
        $owner = $this->createShareUser('list-owner');
        $other = $this->createShareUser('list-other');
        $ownerId = IdTestUtils::requireId($owner->getId());

        $older = $this->createShareLink($ownerId, publicId: str_repeat('1', 32), createdAt: '2026-12-28 10:00:00');
        $newer = $this->createShareLink($ownerId, publicId: str_repeat('2', 32), createdAt: '2026-12-28 12:00:00');
        $tieNewer = $this->createShareLink($ownerId, publicId: str_repeat('3', 32), createdAt: '2026-12-28 12:00:00');
        $this->createShareLink(
            IdTestUtils::requireId($other->getId()),
            publicId: str_repeat('4', 32),
            createdAt: '2026-12-28 13:00:00',
        );

        self::assertSame(
            [$tieNewer->getId(), $newer->getId(), $older->getId()],
            $this->shareLinkService->findByOwnerId($ownerId)
                |> array_map(static fn(ShareLinkEntity $entity): ?int => $entity->getId(), ?),
        );
        self::assertSame([], $this->shareLinkService->findByOwnerId(999_999));
    }

    public function testFindActiveByOwnerIdExcludesExpiredAndBoundaryRows(): void
    {
        $owner = $this->createShareUser('active-owner');
        $other = $this->createShareUser('active-other');
        $ownerId = IdTestUtils::requireId($owner->getId());

        $permanent = $this->createShareLink(
            $ownerId,
            publicId: str_repeat('5', 32),
            createdAt: '2026-12-28 10:00:00',
            expiresAt: null,
        );
        $future = $this->createShareLink(
            $ownerId,
            publicId: str_repeat('6', 32),
            createdAt: '2026-12-28 11:00:00',
            expiresAt: '2026-12-29 12:00:01',
        );
        $this->createShareLink(
            $ownerId,
            publicId: str_repeat('7', 32),
            createdAt: '2026-12-28 12:00:00',
            expiresAt: '2026-12-29 12:00:00',
        );
        $this->createShareLink(
            $ownerId,
            publicId: str_repeat('8', 32),
            createdAt: '2026-12-28 13:00:00',
            expiresAt: '2026-12-29 11:59:59',
        );
        $this->createShareLink(
            IdTestUtils::requireId($other->getId()),
            publicId: str_repeat('9', 32),
            createdAt: '2026-12-28 14:00:00',
            expiresAt: null,
        );

        $now = new DateTime('2026-12-29 12:00:00');
        self::assertSame(
            [$future->getId(), $permanent->getId()],
            $this->shareLinkService->findActiveByOwnerId($ownerId, $now)
                |> array_map(static fn(ShareLinkEntity $entity): ?int => $entity->getId(), ?),
        );
        self::assertSame([], $this->shareLinkService->findActiveByOwnerId(999_999, $now));
    }

    public function testDeleteByIdAndDeleteByIdAndOwnerId(): void
    {
        $owner = $this->createShareUser('delete-owner');
        $other = $this->createShareUser('delete-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());

        $first = $this->createShareLink($ownerId, publicId: str_repeat('a', 32));
        $firstId = IdTestUtils::requireId($first->getId());
        self::assertTrue($this->shareLinkService->deleteById($firstId));
        self::assertFalse($this->shareLinkService->deleteById($firstId));
        self::assertNull($this->shareLinkService->findOneById($firstId));

        $owned = $this->createShareLink($ownerId, publicId: str_repeat('b', 32));
        $ownedId = IdTestUtils::requireId($owned->getId());
        self::assertFalse($this->shareLinkService->deleteByIdAndOwnerId($ownedId, $otherId));
        self::assertNotNull($this->shareLinkService->findOneById($ownedId));
        self::assertTrue($this->shareLinkService->deleteByIdAndOwnerId($ownedId, $ownerId));
        self::assertFalse($this->shareLinkService->deleteByIdAndOwnerId($ownedId, $ownerId));
        self::assertNull($this->shareLinkService->findOneById($ownedId));
    }

    public function testDeletingOwnerCascadesToShareLinks(): void
    {
        $owner = $this->createShareUser('cascade-owner');
        $otherOwner = $this->createShareUser('cascade-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $link = $this->createShareLink($ownerId, publicId: str_repeat('c', 32));
        $otherLink = $this->createShareLink(
            IdTestUtils::requireId($otherOwner->getId()),
            publicId: str_repeat('d', 32),
        );

        $this->pdo->exec('PRAGMA foreign_keys = ON');
        self::assertTrue($this->fixtureUserService->deleteById($ownerId));

        self::assertNull($this->shareLinkService->findOneById(IdTestUtils::requireId($link->getId())));
        self::assertSame([], $this->shareLinkService->findByOwnerId($ownerId));
        self::assertNotNull($this->shareLinkService->findOneById(IdTestUtils::requireId($otherLink->getId())));
    }

    private function createShareUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'share-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Share ' . $suffix,
        );
    }

    private function createShareLink(
        int $ownerId,
        string $publicId,
        string $pageKey = 'expense_calculator',
        string $parameters = '{"calculation":"5"}',
        string $secret = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc',
        ?string $name = null,
        string $createdAt = '2026-12-28 10:00:00',
        ?string $expiresAt = null,
        ?string $lastUsedAt = null,
        int $useCount = 0,
    ): ShareLinkEntity {
        $entity = new ShareLinkEntity(
            id: null,
            publicId: $publicId,
            ownerId: $ownerId,
            pageKey: $pageKey,
            parameters: $parameters,
            secret: $secret,
            name: $name,
            createdAt: new DateTime($createdAt),
            expiresAt: $expiresAt === null ? null : new DateTime($expiresAt),
            lastUsedAt: $lastUsedAt === null ? null : new DateTime($lastUsedAt),
            useCount: $useCount,
        );
        $this->shareLinkService->saveAsNew($entity);
        return $entity;
    }
}
