<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\ShareLink;

use DateTime;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Data\DTO\ResolvedShareLink;
use SmolCms\Data\Persistence\ExpenseCalculationEntity;
use SmolCms\Data\Persistence\ShareLinkEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\DB\ShareLinkEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\ShareLink\ShareLinkAccessService;
use SmolCms\Service\ShareLink\ShareLinkService;
use SmolCms\Service\ShareLink\ShareLinkSignatureService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\UserFixtureTrait;

class ShareLinkAccessServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    private const string PAGE_KEY = 'expense_calculator';
    private const string SECRET = 'abababababababababababababababababababababababababababababababab';

    #[Autowire]
    private ShareLinkAccessService $accessService;

    #[Autowire]
    private ShareLinkService $shareLinkService;

    #[Autowire]
    private ShareLinkEntityService $shareLinkEntityService;

    #[Autowire]
    private ShareLinkSignatureService $signatureService;

    #[Autowire]
    private ExpenseCalculationEntityService $calculationEntityService;

    #[Autowire]
    private UserService $userService;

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

    public function testValidResolveReturnsPayloadAndRecordsUsageOnlyWhenRequested(): void
    {
        [$ownerId, $calculationId] = $this->createOwnerAndCalculation('valid');
        $link = $this->createShareLink($ownerId, $calculationId);

        $resolved = $this->resolve($link, $calculationId, false);
        self::assertInstanceOf(ResolvedShareLink::class, $resolved);
        self::assertSame($ownerId, $resolved->ownerId);
        self::assertSame($link['id'], $resolved->linkId);
        self::assertSame(self::PAGE_KEY, $resolved->page);
        self::assertSame(['calculation' => (string)$calculationId], $resolved->parameters);
        $this->assertUsage($link['id'], 0, null);

        $this->controllableClock->setNow(new DateTime('2026-12-29 10:05:00'));
        $recorded = $this->resolve($link, $calculationId, true);
        self::assertInstanceOf(ResolvedShareLink::class, $recorded);
        self::assertSame($resolved->ownerId, $recorded->ownerId);
        self::assertSame($resolved->linkId, $recorded->linkId);
        $this->assertUsage($link['id'], 1, '2026-12-29 10:05:00');

        $this->resolve($link, $calculationId, false);
        $this->assertUsage($link['id'], 1, '2026-12-29 10:05:00');

        $this->controllableClock->setNow(new DateTime('2026-12-29 10:06:00'));
        self::assertInstanceOf(ResolvedShareLink::class, $this->resolve($link, $calculationId, true));
        $this->assertUsage($link['id'], 2, '2026-12-29 10:06:00');
    }

    public function testNormalizesIntegerAndLeadingZeroCalculationParameters(): void
    {
        [$ownerId, $calculationId] = $this->createOwnerAndCalculation('normalize');
        $link = $this->createShareLink($ownerId, $calculationId);

        foreach ([
            ['calculation' => $calculationId],
            ['calculation' => '000' . $calculationId],
        ] as $parameters) {
            $resolved = $this->accessService->resolve(
                self::PAGE_KEY,
                $parameters,
                $link['token'],
                false,
            );
            self::assertInstanceOf(ResolvedShareLink::class, $resolved);
            self::assertSame(['calculation' => (string)$calculationId], $resolved->parameters);
        }
        $this->assertUsage($link['id'], 0, null);
    }

    public function testRejectsBadPageMissingExtraChangedAndMalformedParameters(): void
    {
        [$ownerId, $calculationId] = $this->createOwnerAndCalculation('parameters');
        $otherCalculationId = $this->createOwnedCalculation($ownerId);
        $link = $this->createShareLink($ownerId, $calculationId);

        $invalidCases = [
            'unknown page' => ['other_page', ['calculation' => (string)$calculationId]],
            'empty page' => ['', ['calculation' => (string)$calculationId]],
            'null parameters' => [self::PAGE_KEY, null],
            'scalar parameters' => [self::PAGE_KEY, '5'],
            'empty parameters' => [self::PAGE_KEY, []],
            'missing calculation' => [self::PAGE_KEY, ['other' => (string)$calculationId]],
            'extra parameter' => [
                self::PAGE_KEY,
                ['calculation' => (string)$calculationId, 'extra' => '1'],
            ],
            'changed calculation' => [self::PAGE_KEY, ['calculation' => (string)$otherCalculationId]],
            'calculation array' => [self::PAGE_KEY, ['calculation' => [(string)$calculationId]]],
            'calculation zero' => [self::PAGE_KEY, ['calculation' => '0']],
            'calculation negative' => [self::PAGE_KEY, ['calculation' => '-1']],
            'calculation non-digit' => [self::PAGE_KEY, ['calculation' => '5abc']],
            'calculation whitespace' => [self::PAGE_KEY, ['calculation' => ' 5']],
            'calculation overflow' => [self::PAGE_KEY, ['calculation' => '9223372036854775808']],
            'calculation overlong' => [self::PAGE_KEY, ['calculation' => str_repeat('9', 1001)]],
        ];
        foreach ($invalidCases as $label => [$pageKey, $parameters]) {
            self::assertNull(
                $this->accessService->resolve($pageKey, $parameters, $link['token'], true),
                $label,
            );
        }
        $this->assertUsage($link['id'], 0, null);
    }

    public function testRejectsMalformedUppercaseShortAndTamperedTokens(): void
    {
        [$ownerId, $calculationId] = $this->createOwnerAndCalculation('tokens');
        $link = $this->createShareLink($ownerId, $calculationId);
        $otherLink = $this->createShareLink($ownerId, $calculationId);
        [$publicId, $signature] = explode('.', $link['token'], 2);
        [$otherPublicId, $otherSignature] = explode('.', $otherLink['token'], 2);
        $uppercasedSignature = strtoupper($signature);
        $flippedSignature = (($signature[0] === 'a') ? 'b' : 'a') . substr($signature, 1);

        $invalidTokens = [
            'empty' => '',
            'no separator' => $publicId . $signature,
            'extra separator' => $link['token'] . '.x',
            'missing signature' => $publicId . '.',
            'short signature' => $publicId . '.' . substr($signature, 0, -1),
            'long signature' => $link['token'] . 'a',
            'uppercase public id' => strtoupper($publicId) . '.' . $signature,
            'uppercase signature' => $publicId . '.' . $uppercasedSignature,
            'non-hex signature' => $publicId . '.g' . substr($signature, 1),
            'wrong signature from another link' => $publicId . '.' . $otherSignature,
            'tampered signature' => $publicId . '.' . $flippedSignature,
            'unknown public id' => str_repeat('0', 32) . '.' . $signature,
            'mismatched public id' => $otherPublicId . '.' . $signature,
        ];
        foreach ($invalidTokens as $label => $token) {
            self::assertNull(
                $this->accessService->resolve(
                    self::PAGE_KEY,
                    ['calculation' => (string)$calculationId],
                    $token,
                    true,
                ),
                $label,
            );
        }
        $this->assertUsage($link['id'], 0, null);
        $this->assertUsage($otherLink['id'], 0, null);
    }

    public function testExpiryBoundaryAndPermanentLinks(): void
    {
        [$ownerId, $calculationId] = $this->createOwnerAndCalculation('expiry');
        $expiring = $this->createShareLink($ownerId, $calculationId, false);
        $permanent = $this->createShareLink($ownerId, $calculationId, true);

        $this->controllableClock->setNow(new DateTime('2026-12-30 09:59:59'));
        self::assertInstanceOf(ResolvedShareLink::class, $this->resolve($expiring, $calculationId, true));
        $this->assertUsage($expiring['id'], 1, '2026-12-30 09:59:59');

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));
        self::assertNull($this->resolve($expiring, $calculationId, true));
        self::assertNull($this->resolve($expiring, $calculationId, false));
        $this->assertUsage($expiring['id'], 1, '2026-12-30 09:59:59');

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:01'));
        self::assertNull($this->resolve($expiring, $calculationId, true));
        $this->assertUsage($expiring['id'], 1, '2026-12-30 09:59:59');

        $this->controllableClock->setNow(new DateTime('2030-01-01 00:00:00'));
        self::assertInstanceOf(ResolvedShareLink::class, $this->resolve($permanent, $calculationId, true));
        self::assertNull($this->resolve($expiring, $calculationId, true));
        $this->assertUsage($permanent['id'], 1, '2030-01-01 00:00:00');
        $this->assertUsage($expiring['id'], 1, '2026-12-30 09:59:59');
    }

    public function testDeletedLinkDisabledOrDeletedOwnerAndOwnershipChangesInvalidate(): void
    {
        [$ownerId, $calculationId] = $this->createOwnerAndCalculation('lifecycle');
        $link = $this->createShareLink($ownerId, $calculationId);
        self::assertTrue($this->shareLinkService->deleteForOwner($ownerId, $link['id']));
        self::assertNull($this->resolve($link, $calculationId, true));

        [$otherOwnerId, $otherCalculationId] = $this->createOwnerAndCalculation('owner-state');
        $ownerLink = $this->createShareLink($otherOwnerId, $otherCalculationId);
        $owner = $this->userService->findOneById($otherOwnerId);
        self::assertNotNull($owner);
        foreach (['disabled', 'banned'] as $state) {
            $owner->setState($state);
            $this->userService->update($owner);
            self::assertNull($this->resolve($ownerLink, $otherCalculationId, true), $state);
        }
        $owner->setState('active');
        $this->userService->update($owner);
        self::assertInstanceOf(ResolvedShareLink::class, $this->resolve($ownerLink, $otherCalculationId, false));
        $this->assertUsage($ownerLink['id'], 0, null);

        self::assertTrue($this->withForeignKeysDisabled(fn() => $this->userService->deleteById($otherOwnerId)));
        self::assertNull($this->resolve($ownerLink, $otherCalculationId, true));
        $this->assertUsage($ownerLink['id'], 0, null);

        [$targetOwnerId, $targetCalculationId] = $this->createOwnerAndCalculation('target');
        $targetLink = $this->createShareLink($targetOwnerId, $targetCalculationId);
        $newOwner = $this->createUserFixture(
            'access-new-owner-' . bin2hex(random_bytes(4)),
            'New owner',
        );
        $newOwnerId = IdTestUtils::requireId($newOwner->getId());
        $calculation = $this->calculationEntityService->findOneById($targetCalculationId);
        self::assertNotNull($calculation);
        $calculation->setOwnerId($newOwnerId);
        $this->calculationEntityService->update($calculation);
        self::assertNull($this->resolve($targetLink, $targetCalculationId, true));
        $this->assertUsage($targetLink['id'], 0, null);

        $calculation->setOwnerId($targetOwnerId);
        $this->calculationEntityService->update($calculation);
        self::assertInstanceOf(ResolvedShareLink::class, $this->resolve($targetLink, $targetCalculationId, false));
        self::assertTrue($this->calculationEntityService->deleteById($targetCalculationId));
        self::assertNull($this->resolve($targetLink, $targetCalculationId, true));
        $this->assertUsage($targetLink['id'], 0, null);
    }

    public function testRejectsNonCanonicalOrMalformedStoredParametersAndPage(): void
    {
        [$ownerId, $calculationId] = $this->createOwnerAndCalculation('stored');
        $cases = [
            'integer value' => json_encode(['calculation' => $calculationId], JSON_THROW_ON_ERROR),
            'leading zeros' => json_encode(
                ['calculation' => '000' . $calculationId],
                JSON_THROW_ON_ERROR,
            ),
            'extra key' => json_encode(
                ['calculation' => (string)$calculationId, 'extra' => '1'],
                JSON_THROW_ON_ERROR,
            ),
            'malformed json' => '{not-json',
            'json scalar' => '"calculation"',
        ];
        foreach ($cases as $label => $storedParameters) {
            $publicId = substr(hash('sha256', $label), 0, 32);
            $secret = hash('sha256', 'secret-' . $label);
            $entity = new ShareLinkEntity(
                id: null,
                publicId: $publicId,
                ownerId: $ownerId,
                pageKey: self::PAGE_KEY,
                parameters: $storedParameters,
                secret: $secret,
                name: null,
                createdAt: new DateTime('2026-12-29 09:00:00'),
                expiresAt: null,
                lastUsedAt: null,
                useCount: 0,
            );
            $this->shareLinkEntityService->saveAsNew($entity);
            $linkId = IdTestUtils::requireId($entity->getId());
            $signature = $this->signatureService->sign(
                self::PAGE_KEY,
                ['calculation' => (string)$calculationId],
                $secret,
            );
            $token = $this->signatureService->buildToken($publicId, $signature);
            self::assertNull(
                $this->accessService->resolve(
                    self::PAGE_KEY,
                    ['calculation' => (string)$calculationId],
                    $token,
                    true,
                ),
                $label,
            );
            $this->assertUsage($linkId, 0, null);
        }

        $pagePublicId = str_repeat('c', 32);
        $pageEntity = new ShareLinkEntity(
            id: null,
            publicId: $pagePublicId,
            ownerId: $ownerId,
            pageKey: 'other_page',
            parameters: json_encode(['calculation' => (string)$calculationId], JSON_THROW_ON_ERROR),
            secret: self::SECRET,
            name: null,
            createdAt: new DateTime('2026-12-29 09:00:00'),
            expiresAt: null,
            lastUsedAt: null,
            useCount: 0,
        );
        $this->shareLinkEntityService->saveAsNew($pageEntity);
        $pageSignature = $this->signatureService->sign(
            self::PAGE_KEY,
            ['calculation' => (string)$calculationId],
            self::SECRET,
        );
        self::assertNull($this->accessService->resolve(
            self::PAGE_KEY,
            ['calculation' => (string)$calculationId],
            $this->signatureService->buildToken($pagePublicId, $pageSignature),
            true,
        ));
        $this->assertUsage(IdTestUtils::requireId($pageEntity->getId()), 0, null);
    }

    public function testSequentialResolvesPreserveEveryIncrementAndFailuresDoNotCount(): void
    {
        [$ownerId, $calculationId] = $this->createOwnerAndCalculation('sequential');
        $link = $this->createShareLink($ownerId, $calculationId);
        for ($index = 1; $index <= 5; $index++) {
            $time = sprintf('2026-12-29 10:00:%02d', $index);
            $this->controllableClock->setNow(new DateTime($time));
            self::assertInstanceOf(ResolvedShareLink::class, $this->resolve($link, $calculationId, true));
            $this->assertUsage($link['id'], $index, $time);
        }

        $this->controllableClock->setNow(new DateTime('2026-12-29 11:00:00'));
        self::assertNull($this->resolve($link, $calculationId + 1, true));
        self::assertNull($this->accessService->resolve(self::PAGE_KEY, [], $link['token'], true));
        self::assertNull($this->accessService->resolve(
            self::PAGE_KEY,
            ['calculation' => (string)$calculationId],
            substr($link['token'], 0, -1),
            true,
        ));
        $this->resolve($link, $calculationId, false);
        $this->assertUsage($link['id'], 5, '2026-12-29 10:00:05');
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function createOwnerAndCalculation(string $suffix): array
    {
        $owner = $this->createUserFixture(
            'access-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Access ' . $suffix,
        );
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculationId = $this->createOwnedCalculation($ownerId);

        return [$ownerId, $calculationId];
    }

    private function createOwnedCalculation(int $ownerId): int
    {
        $calculation = new ExpenseCalculationEntity(
            id: null,
            ownerId: $ownerId,
            title: 'Access calculation',
            currency: ExpenseCurrency::EUR,
            created: new DateTime('2026-12-29 09:00:00'),
        );
        $this->calculationEntityService->saveAsNew($calculation);

        return IdTestUtils::requireId($calculation->getId());
    }

    /**
     * @return array{id: int, publicId: string, token: string}
     */
    private function createShareLink(int $ownerId, int $calculationId, bool $permanent = false): array
    {
        $created = $this->shareLinkService->createForOwner(
            $ownerId,
            ShareLinkPage::EXPENSE_CALCULATOR,
            ['calculation' => (string)$calculationId],
            null,
            $permanent,
        );
        self::assertNotNull($created);
        $query = parse_url($created['url'], PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $queryParameters);
        self::assertIsString($queryParameters['share'] ?? null);

        return [
            'id' => $created['id'],
            'publicId' => $created['publicId'],
            'token' => $queryParameters['share'],
        ];
    }

    /**
     * @param array{id: int, publicId: string, token: string} $link
     */
    private function resolve(array $link, int $calculationId, bool $recordUsage): ?ResolvedShareLink
    {
        return $this->accessService->resolve(
            self::PAGE_KEY,
            ['calculation' => (string)$calculationId],
            $link['token'],
            $recordUsage,
        );
    }

    private function assertUsage(int $linkId, int $expectedCount, ?string $expectedLastUsedAt): void
    {
        $entity = $this->shareLinkEntityService->findOneById($linkId);
        self::assertNotNull($entity);
        self::assertSame($expectedCount, $entity->getUseCount());
        self::assertSame(
            $expectedLastUsedAt,
            $entity->getLastUsedAt()?->format('Y-m-d H:i:s'),
        );
    }
}
