<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\ShareLink;

use DateTime;
use InvalidArgumentException;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Data\Persistence\ExpenseCalculationEntity;
use SmolCms\Data\Persistence\ShareLinkEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\DB\ShareLinkEntityService;
use SmolCms\Service\ShareLink\ShareLinkService;
use SmolCms\Service\ShareLink\ShareLinkSignatureService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\UserFixtureTrait;

class ShareLinkServiceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use UserFixtureTrait;

    #[Autowire]
    private ShareLinkService $shareLinkService;

    #[Autowire]
    private ShareLinkEntityService $shareLinkEntityService;

    #[Autowire]
    private ShareLinkSignatureService $signatureService;

    #[Autowire]
    private ExpenseCalculationEntityService $calculationEntityService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private Clock $clock;

    private ControllableClock $controllableClock;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: Clock::class,
                class: ControllableClock::class,
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertInstanceOf(ControllableClock::class, $this->clock);
        $this->controllableClock = $this->clock;
        $this->controllableClock->setNow(new DateTime('2026-12-29 10:00:00'));
    }

    public function testCreateDefaultExpiryPermanentNamesAndPayloadShape(): void
    {
        $owner = $this->createShareUser('create-owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculationId = $this->createOwnedCalculation($ownerId);

        $default = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            ['calculation' => (string)$calculationId],
            "  Budget plan \t",
            false,
        );
        self::assertNotNull($default);
        self::assertSame(
            [
                'id',
                'publicId',
                'page',
                'parameters',
                'name',
                'createdAt',
                'expiresAt',
                'permanent',
                'lastUsedAt',
                'useCount',
                'url',
            ],
            array_keys($default),
        );
        self::assertIsInt($default['id']);
        self::assertGreaterThan(0, $default['id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $default['publicId']);
        self::assertSame('expense_calculator', $default['page']);
        self::assertSame(['calculation' => (string)$calculationId], $default['parameters']);
        self::assertSame('Budget plan', $default['name']);
        self::assertSame('2026-12-29 10:00:00', $default['createdAt']);
        self::assertSame('2026-12-30 10:00:00', $default['expiresAt']);
        self::assertFalse($default['permanent']);
        self::assertNull($default['lastUsedAt']);
        self::assertSame(0, $default['useCount']);
        self::assertMatchesRegularExpression(
            '/^\/expense-calculator\?calculation=' . $calculationId . '&share=[0-9a-f]{32}\.[0-9a-f]{64}$/',
            $default['url'],
        );
        self::assertStringNotContainsString('http', $default['url']);
        self::assertArrayNotHasKey('secret', $default);

        $storedDefault = $this->shareLinkEntityService->findOneById($default['id']);
        self::assertNotNull($storedDefault);
        self::assertStringNotContainsString(
            $storedDefault->getSecret(),
            json_encode($default, JSON_THROW_ON_ERROR),
        );
        $this->assertUrlSignatureVerifies($default, $storedDefault);

        $permanent = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            ['calculation' => (string)$calculationId],
            " \t\n ",
            true,
        );
        self::assertNotNull($permanent);
        self::assertNull($permanent['name']);
        self::assertNull($permanent['expiresAt']);
        self::assertTrue($permanent['permanent']);
        self::assertSame('2026-12-29 10:00:00', $permanent['createdAt']);
        self::assertArrayNotHasKey('secret', $permanent);

        $maxName = str_repeat('😀', 100);
        $withMaxName = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            ['calculation' => (string)$calculationId],
            "  $maxName  ",
            false,
        );
        self::assertNotNull($withMaxName);
        self::assertSame($maxName, $withMaxName['name']);
    }

    public function testCreateRejectsInvalidNamesAndParameters(): void
    {
        $owner = $this->createShareUser('invalid-owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculationId = $this->createOwnedCalculation($ownerId);

        $this->assertThrows(
            InvalidArgumentException::class,
            fn() => $this->shareLinkService->createForOwner(
                $ownerId,
                ShareLinkPage::EXPENSE_CALCULATOR,
                ['calculation' => (string)$calculationId],
                str_repeat('a', 101),
                false,
            ),
        );
        $this->assertThrows(
            InvalidArgumentException::class,
            fn() => $this->shareLinkService->createForOwner(
                $ownerId,
                ShareLinkPage::EXPENSE_CALCULATOR,
                ['calculation' => (string)$calculationId],
                "\xFF",
                false,
            ),
        );
        $this->assertThrows(
            InvalidArgumentException::class,
            fn() => $this->shareLinkService->createForOwner(
                $ownerId,
                ShareLinkPage::EXPENSE_CALCULATOR,
                ['calculation' => 'not-a-number'],
                null,
                false,
            ),
        );
        self::assertSame([], $this->shareLinkEntityService->findByOwnerId($ownerId));
    }

    public function testCreateReturnsNullForUnknownOrForeignTargets(): void
    {
        $owner = $this->createShareUser('target-owner');
        $other = $this->createShareUser('target-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $foreignCalculationId = $this->createOwnedCalculation($otherId);

        self::assertNull($this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            ['calculation' => (string)$foreignCalculationId],
            null,
            false,
        ));
        self::assertNull($this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            ['calculation' => '999999'],
            null,
            false,
        ));
        self::assertSame([], $this->shareLinkEntityService->findByOwnerId($ownerId));
        self::assertSame([], $this->auditLogQueryService->getRecentEntriesForUser($ownerId, 10));
    }

    public function testMultipleLinksForTheSameTargetHaveDistinctSecretsAndTokens(): void
    {
        $owner = $this->createShareUser('multiple-owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculationId = $this->createOwnedCalculation($ownerId);
        $parameters = ['calculation' => (string)$calculationId];

        $first = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            $parameters,
            'First',
            false,
        );
        $second = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            $parameters,
            'Second',
            false,
        );
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first['id'], $second['id']);
        self::assertNotSame($first['publicId'], $second['publicId']);
        self::assertNotSame($first['url'], $second['url']);

        $firstEntity = $this->shareLinkEntityService->findOneById($first['id']);
        $secondEntity = $this->shareLinkEntityService->findOneById($second['id']);
        self::assertNotNull($firstEntity);
        self::assertNotNull($secondEntity);
        self::assertNotSame($firstEntity->getSecret(), $secondEntity->getSecret());
        $this->assertUrlSignatureVerifies($first, $firstEntity);
        $this->assertUrlSignatureVerifies($second, $secondEntity);
    }

    public function testListActiveReturnsOnlyOwnersActiveLinksNewestFirstAndRecomputesUrls(): void
    {
        $owner = $this->createShareUser('list-owner');
        $other = $this->createShareUser('list-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $calculationId = $this->createOwnedCalculation($ownerId);
        $otherCalculationId = $this->createOwnedCalculation($otherId);
        $parameters = ['calculation' => (string)$calculationId];

        $this->controllableClock->setNow(new DateTime('2026-12-29 09:00:00'));
        $expiring = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            $parameters,
            'Expiring',
            false,
        );
        self::assertNotNull($expiring);

        $this->controllableClock->setNow(new DateTime('2026-12-29 10:00:00'));
        $older = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            $parameters,
            'Older',
            false,
        );
        $tieNewer = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            $parameters,
            'Tie newer',
            false,
        );
        self::assertNotNull($older);
        self::assertNotNull($tieNewer);

        $this->controllableClock->setNow(new DateTime('2026-12-29 11:00:00'));
        $newest = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            $parameters,
            'Newest permanent',
            true,
        );
        self::assertNotNull($newest);

        $otherLink = $this->shareLinkService->createForOwner(
            $otherId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            ['calculation' => (string)$otherCalculationId],
            'Other owner',
            false,
        );
        self::assertNotNull($otherLink);

        $this->controllableClock->setNow(new DateTime('2026-12-30 09:00:00'));
        $activeAtBoundary = $this->shareLinkService->listActiveForOwner($ownerId);
        self::assertSame(
            [$newest['id'], $tieNewer['id'], $older['id']],
            array_column($activeAtBoundary, 'id'),
        );
        self::assertNotContains($expiring['id'], array_column($activeAtBoundary, 'id'));
        $this->assertUrlSignatureVerifies(
            $activeAtBoundary[0],
            $this->shareLinkEntityService->findOneById($newest['id']),
        );

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));
        $activeAtExactExpiry = $this->shareLinkService->listActiveForOwner($ownerId);
        self::assertSame([$newest['id']], array_column($activeAtExactExpiry, 'id'));
        self::assertTrue($activeAtExactExpiry[0]['permanent']);
        self::assertNull($activeAtExactExpiry[0]['expiresAt']);
        self::assertArrayNotHasKey('secret', $activeAtExactExpiry[0]);

        self::assertSame(
            [$otherLink['id']],
            array_column($this->shareLinkService->listActiveForOwner($otherId), 'id'),
        );
        self::assertSame([], $this->shareLinkService->listActiveForOwner(999_999));
    }

    public function testListRecomputesUrlFromStoredSecretAndParameters(): void
    {
        $owner = $this->createShareUser('recompute-owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculationId = $this->createOwnedCalculation($ownerId);
        $secret = str_repeat('a', 64);
        $entity = new ShareLinkEntity(
            id: null,
            publicId: str_repeat('b', 32),
            ownerId: $ownerId,
            pageKey: 'expense_calculator',
            parameters: '{"calculation":"' . $calculationId . '"}',
            secret: $secret,
            name: 'Fixture link',
            createdAt: new DateTime('2026-12-29 08:00:00'),
            expiresAt: new DateTime('2026-12-30 08:00:00'),
            lastUsedAt: null,
            useCount: 4,
        );
        $this->shareLinkEntityService->saveAsNew($entity);
        $this->controllableClock->setNow(new DateTime('2026-12-29 12:00:00'));

        $links = $this->shareLinkService->listActiveForOwner($ownerId);
        self::assertCount(1, $links);
        $link = $links[0];
        self::assertSame('Fixture link', $link['name']);
        self::assertSame(4, $link['useCount']);
        self::assertSame('2026-12-29 08:00:00', $link['createdAt']);
        self::assertSame('2026-12-30 08:00:00', $link['expiresAt']);
        self::assertSame(
            '/expense-calculator?calculation=' . $calculationId,
            explode('&share=', $link['url'], 2)[0],
        );
        $this->assertUrlSignatureVerifies($link, $entity);
    }

    public function testDeleteOwnerOnlyAndAuditsCreateAndDeleteWithoutSecret(): void
    {
        $owner = $this->createShareUser('delete-owner');
        $other = $this->createShareUser('delete-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $calculationId = $this->createOwnedCalculation($ownerId);
        $created = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            ['calculation' => (string)$calculationId],
            'Deletable',
            false,
        );
        self::assertNotNull($created);
        $entity = $this->shareLinkEntityService->findOneById($created['id']);
        self::assertNotNull($entity);
        $secret = $entity->getSecret();
        $expectedContext = sprintf(
            'share_link_id=%d;page=expense_calculator',
            $created['id'],
        );

        $createdEntries = $this->auditLogQueryService->getRecentEntriesForUser($ownerId, 10);
        self::assertCount(1, $createdEntries);
        self::assertSame(AuditActionType::SHARE_LINK_CREATED->value, $createdEntries[0]['actionType']);
        self::assertSame($expectedContext, $createdEntries[0]['context']);
        self::assertStringNotContainsString($secret, $createdEntries[0]['context']);

        self::assertFalse($this->shareLinkService->deleteForOwner($otherId, $created['id']));
        self::assertNotNull($this->shareLinkEntityService->findOneById($created['id']));
        self::assertFalse($this->shareLinkService->deleteForOwner($ownerId, 999_999));
        self::assertCount(1, $this->auditLogQueryService->getRecentEntriesForUser($ownerId, 10));

        self::assertTrue($this->shareLinkService->deleteForOwner($ownerId, $created['id']));
        self::assertNull($this->shareLinkEntityService->findOneById($created['id']));
        self::assertFalse($this->shareLinkService->deleteForOwner($ownerId, $created['id']));

        $entries = $this->auditLogQueryService->getRecentEntriesForUser($ownerId, 10);
        self::assertCount(2, $entries);
        self::assertSame(AuditActionType::SHARE_LINK_DELETED->value, $entries[0]['actionType']);
        self::assertSame($expectedContext, $entries[0]['context']);
        self::assertSame(AuditActionType::SHARE_LINK_CREATED->value, $entries[1]['actionType']);
        self::assertSame($expectedContext, $entries[1]['context']);
        self::assertStringNotContainsString($secret, json_encode($entries, JSON_THROW_ON_ERROR));
    }

    private function createShareUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'share-service-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Share service ' . $suffix,
        );
    }

    private function createOwnedCalculation(int $ownerId): int
    {
        $calculation = new ExpenseCalculationEntity(
            id: null,
            ownerId: $ownerId,
            title: 'Owned calculation',
            currency: ExpenseCurrency::EUR,
            created: new DateTime('2026-12-29 09:00:00'),
        );
        $this->calculationEntityService->saveAsNew($calculation);
        return IdTestUtils::requireId($calculation->getId());
    }

    /**
     * @param array{url: string, page: string, parameters: array<string, string>} $payload
     */
    private function assertUrlSignatureVerifies(array $payload, ?ShareLinkEntity $entity): void
    {
        self::assertNotNull($entity);
        $query = parse_url($payload['url'], PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $queryParameters);
        self::assertIsString($queryParameters['share'] ?? null);
        $token = $queryParameters['share'];
        $parsed = $this->signatureService->parseToken($token);
        self::assertNotNull($parsed);
        self::assertSame($entity->getPublicId(), $parsed['publicId']);
        self::assertTrue($this->signatureService->verify(
            $payload['page'],
            $payload['parameters'],
            $entity->getSecret(),
            $parsed['signature'],
        ));
    }
}
