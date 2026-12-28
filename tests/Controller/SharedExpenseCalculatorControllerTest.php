<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\ShareLinkEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\DB\ShareLinkEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\TestServices\ControllableClock;

class SharedExpenseCalculatorControllerTest extends FunctionalTestCase
{
    private const string DETAIL_PATH = '/api/shared/expense-calculator/calculation';
    private const string SUMMARY_PATH = '/api/shared/expense-calculator/summary';

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private ShareLinkEntityService $shareLinkEntityService;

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

    public function testAnonymousDetailAndSummarySucceedReadOnlyTrackUsageAndSurviveDomainChanges(): void
    {
        $owner = $this->loginOwner('shared-anonymous');
        $calculation = $this->createCalculation('Shared budget');
        $transaction = $this->createTransaction($calculation['id']);
        $expectedDetail = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $calculation['id'],
        ));
        self::assertSame([$transaction], $expectedDetail['transactions']);
        $expectedSummary = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $calculation['id'] . '/summary',
            ['view' => 'annual', 'year' => '2026'],
        ));
        self::assertSame(
            ['incomeCents' => 0, 'expenseCents' => 1500, 'netCents' => -1500],
            $expectedSummary['total'],
        );

        $link = $this->createShareLink($calculation['id']);
        $entity = $this->requireShareLink($link['id']);
        $secret = $entity->getSecret();
        $this->sessionService->destroySession();

        $this->controllableClock->setNow(new DateTime('2026-12-29 10:10:00'));
        $detailResponse = $this->simulateSharedGet(
            self::DETAIL_PATH,
            $this->query($link),
            host: 'new.example',
            protocol: 'http',
            port: 8080,
        );
        self::assertSame(HttpStatus::OK, $detailResponse->getStatus());
        self::assertSame(
            HttpContentType::JSON->value,
            $detailResponse->getHeaders()[HttpHeader::CONTENT_TYPE->value],
        );
        $detail = $this->decode($detailResponse);
        self::assertSame($expectedDetail, $detail);
        self::assertSame(['calculation', 'transactions'], array_keys($detail));
        self::assertSame(
            ['id', 'title', 'currency', 'created'],
            array_keys($detail['calculation']),
        );
        self::assertArrayNotHasKey('ownerId', $detail['calculation']);
        self::assertStringNotContainsString($secret, (string)$detailResponse->getContent());
        self::assertStringNotContainsString($link['token'], (string)$detailResponse->getContent());
        self::assertStringNotContainsString($link['publicId'], (string)$detailResponse->getContent());
        self::assertStringNotContainsString($owner['loginName'], (string)$detailResponse->getContent());
        self::assertStringNotContainsString($owner['displayName'], (string)$detailResponse->getContent());
        $this->assertUsage($link['id'], 1, '2026-12-29 10:10:00');

        $this->controllableClock->setNow(new DateTime('2026-12-29 10:15:00'));
        $summaryResponse = $this->simulateSharedGet(
            self::SUMMARY_PATH,
            $this->query($link, ['view' => 'annual', 'year' => '2026']),
            host: 'another.example',
            protocol: 'https',
            port: 9443,
        );
        self::assertSame(HttpStatus::OK, $summaryResponse->getStatus());
        self::assertSame(
            HttpContentType::JSON->value,
            $summaryResponse->getHeaders()[HttpHeader::CONTENT_TYPE->value],
        );
        $summary = $this->decode($summaryResponse);
        self::assertSame($expectedSummary, $summary);
        self::assertSame(['view', 'periods', 'total'], array_keys($summary));
        self::assertStringNotContainsString($secret, (string)$summaryResponse->getContent());
        self::assertStringNotContainsString($link['token'], (string)$summaryResponse->getContent());
        self::assertStringNotContainsString($link['publicId'], (string)$summaryResponse->getContent());
        self::assertStringNotContainsString($owner['loginName'], (string)$summaryResponse->getContent());
        self::assertStringNotContainsString($owner['displayName'], (string)$summaryResponse->getContent());
        $this->assertUsage($link['id'], 1, '2026-12-29 10:10:00');

        $this->controllableClock->setNow(new DateTime('2026-12-29 10:20:00'));
        self::assertSame(
            HttpStatus::OK,
            $this->simulateSharedGet(self::DETAIL_PATH, $this->query($link))->getStatus(),
        );
        $this->assertUsage($link['id'], 2, '2026-12-29 10:20:00');

        $this->loginOwnerAgain($owner);
        $listResponse = $this->simulateApiRequest(HttpMethod::GET, '/api/share-links');
        self::assertSame(HttpStatus::OK, $listResponse->getStatus());
        $listed = $this->decode($listResponse)['shareLinks'];
        self::assertCount(1, $listed);
        self::assertSame($link['id'], $listed[0]['id']);
        self::assertSame(2, $listed[0]['useCount']);
        self::assertSame('2026-12-29 10:20:00', $listed[0]['lastUsedAt']);
    }

    public function testLoggedInOwnerAndNonOwnerGetReadOnlyResponseWhileNormalRoutesStayProtected(): void
    {
        $owner = $this->loginOwner('shared-logged-in');
        $calculation = $this->createCalculation('Owner budget');
        $this->createTransaction($calculation['id']);
        $expectedDetail = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $calculation['id'],
        ));
        $expectedSummary = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $calculation['id'] . '/summary',
            ['view' => 'annual', 'year' => '2026'],
        ));
        $link = $this->createShareLink($calculation['id']);

        $ownerDetail = $this->simulateSharedGet(self::DETAIL_PATH, $this->query($link));
        self::assertSame(HttpStatus::OK, $ownerDetail->getStatus());
        self::assertSame($expectedDetail, $this->decode($ownerDetail));
        $ownerSummary = $this->simulateSharedGet(
            self::SUMMARY_PATH,
            $this->query($link, ['view' => 'annual', 'year' => '2026']),
        );
        self::assertSame(HttpStatus::OK, $ownerSummary->getStatus());
        self::assertSame($expectedSummary, $this->decode($ownerSummary));
        $this->assertUsage($link['id'], 1, '2026-12-29 10:00:00');

        $this->loginOwner('shared-non-owner');
        $nonOwnerDetail = $this->simulateSharedGet(self::DETAIL_PATH, $this->query($link));
        self::assertSame(HttpStatus::OK, $nonOwnerDetail->getStatus());
        self::assertSame($expectedDetail, $this->decode($nonOwnerDetail));
        $nonOwnerSummary = $this->simulateSharedGet(
            self::SUMMARY_PATH,
            $this->query($link, ['view' => 'annual', 'year' => '2026']),
        );
        self::assertSame(HttpStatus::OK, $nonOwnerSummary->getStatus());
        self::assertSame($expectedSummary, $this->decode($nonOwnerSummary));
        $this->assertUsage($link['id'], 2, '2026-12-29 10:00:00');

        $foreignNormalDetail = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $calculation['id'],
            ['share' => $link['token']],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $foreignNormalDetail->getStatus());
        self::assertNull($foreignNormalDetail->getContent());
        $foreignNormalSummary = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $calculation['id'] . '/summary',
            ['view' => 'annual', 'year' => '2026', 'share' => $link['token']],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $foreignNormalSummary->getStatus());
        self::assertNull($foreignNormalSummary->getContent());
        $foreignList = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations',
        ));
        self::assertSame([], $foreignList['calculations']);

        $this->sessionService->destroySession();
        foreach ([
            'list' => [HttpMethod::GET, '/api/expense-calculator/calculations', []],
            'detail' => [
                HttpMethod::GET,
                '/api/expense-calculator/calculations/' . $calculation['id'],
                [],
            ],
            'summary' => [
                HttpMethod::GET,
                '/api/expense-calculator/calculations/' . $calculation['id'] . '/summary',
                ['view' => 'annual', 'year' => '2026'],
            ],
            'create calculation' => [
                HttpMethod::POST,
                '/api/expense-calculator/calculations',
                ['title' => 'Anonymous budget'],
            ],
        ] as $label => [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params);
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
    }

    public function testSharedPathsRejectNonGetMethodsAndOfferNoListOrMutationRoutes(): void
    {
        $owner = $this->loginOwner('shared-methods');
        $calculation = $this->createCalculation('Method budget');
        $transaction = $this->createTransaction($calculation['id']);
        $link = $this->createShareLink($calculation['id']);

        $before = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $calculation['id'],
        ));

        foreach ([self::DETAIL_PATH, self::SUMMARY_PATH] as $path) {
            foreach ([HttpMethod::POST, HttpMethod::PATCH, HttpMethod::DELETE] as $method) {
                $response = $this->simulateApiRequest($method, $path, [], []);
                self::assertSame(HttpStatus::METHOD_NOT_ALLOWED, $response->getStatus());
                self::assertNull($response->getContent());
                self::assertSame(
                    HttpMethod::GET->value,
                    $response->getHeaders()[HttpHeader::ALLOW->value] ?? null,
                );
            }
        }
        $listResponse = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/shared/expense-calculator/calculations',
            $this->query($link),
        );
        self::assertSame(HttpStatus::NOT_FOUND, $listResponse->getStatus());
        self::assertNull($listResponse->getContent());

        self::assertSame(
            $before,
            $this->decode($this->simulateApiRequest(
                HttpMethod::GET,
                '/api/expense-calculator/calculations/' . $calculation['id'],
            )),
        );
        $this->assertUsage($link['id'], 0, null);
        self::assertSame([$transaction], $before['transactions']);
    }

    public function testMalformedTamperedExpiredDeletedDisabledAndForeignLinksReturnEmpty404(): void
    {
        $owner = $this->loginOwner('shared-invalid');
        $calculation = $this->createCalculation('Valid target');
        $otherCalculation = $this->createCalculation('Other target');
        $expiringLink = $this->createShareLink($calculation['id']);
        $permanentLink = $this->createShareLink($calculation['id'], ['permanent' => true]);
        $this->sessionService->destroySession();

        $base = $this->query($expiringLink);
        $tamperedToken = $this->tamperToken($expiringLink['token']);
        $brokenQueries = [
            'missing calculation' => ['share' => $expiringLink['token']],
            'missing share' => ['calculation' => $expiringLink['parameters']['calculation']],
            'empty share' => ['calculation' => $expiringLink['parameters']['calculation'], 'share' => ''],
            'null share' => ['calculation' => $expiringLink['parameters']['calculation'], 'share' => null],
            'integer share' => ['calculation' => $expiringLink['parameters']['calculation'], 'share' => 123],
            'array share' => ['calculation' => $expiringLink['parameters']['calculation'], 'share' => ['x']],
            'short share' => [
                'calculation' => $expiringLink['parameters']['calculation'],
                'share' => substr($expiringLink['token'], 0, -1),
            ],
            'long share' => [
                'calculation' => $expiringLink['parameters']['calculation'],
                'share' => $expiringLink['token'] . 'a',
            ],
            'uppercase share' => [
                'calculation' => $expiringLink['parameters']['calculation'],
                'share' => strtoupper($expiringLink['token']),
            ],
            'tampered share' => [
                'calculation' => $expiringLink['parameters']['calculation'],
                'share' => $tamperedToken,
            ],
            'changed calculation' => [
                'calculation' => (string)$otherCalculation['id'],
                'share' => $expiringLink['token'],
            ],
            'empty calculation' => ['calculation' => '', 'share' => $expiringLink['token']],
            'zero calculation' => ['calculation' => '0', 'share' => $expiringLink['token']],
            'negative calculation' => ['calculation' => '-1', 'share' => $expiringLink['token']],
            'non-digit calculation' => ['calculation' => 'abc', 'share' => $expiringLink['token']],
            'overflow calculation' => [
                'calculation' => '9223372036854775808',
                'share' => $expiringLink['token'],
            ],
            'overlong calculation' => [
                'calculation' => str_repeat('9', 1001),
                'share' => $expiringLink['token'],
            ],
            'array calculation' => [
                'calculation' => [(string)$calculation['id']],
                'share' => $expiringLink['token'],
            ],
            'extra page parameter' => [...$base, 'extra' => '1'],
        ];
        foreach ($brokenQueries as $label => $query) {
            $response = $this->simulateSharedGet(self::DETAIL_PATH, $query);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        $this->assertUsage($expiringLink['id'], 0, null);
        $this->assertUsage($permanentLink['id'], 0, null);

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));
        $atExpiry = $this->simulateSharedGet(self::DETAIL_PATH, $this->query($expiringLink));
        self::assertSame(HttpStatus::NOT_FOUND, $atExpiry->getStatus());
        self::assertNull($atExpiry->getContent());
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:01'));
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateSharedGet(self::DETAIL_PATH, $this->query($expiringLink))->getStatus(),
        );
        $this->assertUsage($expiringLink['id'], 0, null);

        $permanentResponse = $this->simulateSharedGet(
            self::DETAIL_PATH,
            $this->query($permanentLink),
        );
        self::assertSame(HttpStatus::OK, $permanentResponse->getStatus());
        $this->assertUsage($permanentLink['id'], 1, '2026-12-30 10:00:01');

        $deletedCalculationLink = $this->loginAndCreateLinkFor($owner, 'Deleted target');
        $this->sessionService->destroySession();
        self::assertTrue(
            $this->calculationEntityService->deleteById((int)$deletedCalculationLink['parameters']['calculation']),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateSharedGet(
                self::DETAIL_PATH,
                $this->query($deletedCalculationLink),
            )->getStatus(),
        );
        $this->assertUsage($deletedCalculationLink['id'], 0, null);

        $foreignOwnedLink = $this->loginAndCreateLinkFor($owner, 'Ownership transfer');
        $this->sessionService->destroySession();
        $foreignCalculation = $this->calculationEntityService->findOneById(
            (int)$foreignOwnedLink['parameters']['calculation'],
        );
        self::assertNotNull($foreignCalculation);
        $otherOwner = $this->loginOwner('shared-foreign-owner');
        $this->sessionService->destroySession();
        $foreignCalculation->setOwnerId($otherOwner['id']);
        $this->calculationEntityService->update($foreignCalculation);
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateSharedGet(
                self::DETAIL_PATH,
                $this->query($foreignOwnedLink),
            )->getStatus(),
        );
        $this->assertUsage($foreignOwnedLink['id'], 0, null);

        $deletedLink = $this->loginAndCreateLinkFor($owner, 'Deleted link');
        $deletedResponse = $this->simulateApiRequest(
            HttpMethod::DELETE,
            '/api/share-links/' . $deletedLink['id'],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deletedResponse->getStatus());
        $this->sessionService->destroySession();
        $afterDelete = $this->simulateSharedGet(self::DETAIL_PATH, $this->query($deletedLink));
        self::assertSame(HttpStatus::NOT_FOUND, $afterDelete->getStatus());
        self::assertNull($afterDelete->getContent());
        self::assertNull($this->shareLinkEntityService->findOneById($deletedLink['id']));

        $disabledOwner = $this->loginOwner('shared-disabled-owner');
        $disabledCalculation = $this->createCalculation('Disabled owner target');
        $disabledLink = $this->createShareLink($disabledCalculation['id']);
        $ownerEntity = $this->userService->findOneById($disabledOwner['id']);
        self::assertNotNull($ownerEntity);
        $ownerEntity->setState('disabled');
        $this->userService->update($ownerEntity);
        $this->sessionService->destroySession();
        $disabledResponse = $this->simulateSharedGet(self::DETAIL_PATH, $this->query($disabledLink));
        self::assertSame(HttpStatus::NOT_FOUND, $disabledResponse->getStatus());
        self::assertNull($disabledResponse->getContent());
        $this->assertUsage($disabledLink['id'], 0, null);
    }

    public function testSummaryValidationReturnsEmpty400AndAccessFailuresReturnEmpty404(): void
    {
        $owner = $this->loginOwner('shared-summary');
        $calculation = $this->createCalculation('Summary target');
        $this->createTransaction($calculation['id']);
        $otherCalculation = $this->createCalculation('Summary other');
        $link = $this->createShareLink($calculation['id']);
        $this->sessionService->destroySession();

        $base = $this->query($link);
        $invalidQueries = [
            'missing view' => ['year' => '2026'],
            'null view' => ['view' => null, 'year' => '2026'],
            'invalid view' => ['view' => 'quarterly', 'year' => '2026'],
            'empty view' => ['view' => '', 'year' => '2026'],
            'array view' => ['view' => ['annual'], 'year' => '2026'],
            'missing year' => ['view' => 'annual'],
            'year zero' => ['view' => 'annual', 'year' => '0'],
            'year above maximum' => ['view' => 'annual', 'year' => '10000'],
            'year nonnumeric' => ['view' => 'annual', 'year' => 'abc'],
            'year decimal' => ['view' => 'annual', 'year' => '2026.5'],
            'monthly missing month' => ['view' => 'monthly', 'year' => '2026'],
            'monthly month zero' => ['view' => 'monthly', 'year' => '2026', 'month' => '0'],
            'monthly month above maximum' => [
                'view' => 'monthly',
                'year' => '2026',
                'month' => '13',
            ],
            'monthly month nonnumeric' => [
                'view' => 'monthly',
                'year' => '2026',
                'month' => 'jan',
            ],
            'monthly with week' => [
                'view' => 'monthly',
                'year' => '2026',
                'month' => '1',
                'week' => '1',
            ],
            'weekly missing week' => ['view' => 'weekly', 'year' => '2026'],
            'weekly week zero' => ['view' => 'weekly', 'year' => '2026', 'week' => '0'],
            'weekly week above maximum' => [
                'view' => 'weekly',
                'year' => '2026',
                'week' => '54',
            ],
            'weekly week nonnumeric' => ['view' => 'weekly', 'year' => '2026', 'week' => 'x'],
            'weekly CW53 in fifty-two week year' => [
                'view' => 'weekly',
                'year' => '2025',
                'week' => '53',
            ],
            'weekly with month' => [
                'view' => 'weekly',
                'year' => '2026',
                'week' => '1',
                'month' => '1',
            ],
            'annual with month' => ['view' => 'annual', 'year' => '2026', 'month' => '1'],
            'annual with week' => ['view' => 'annual', 'year' => '2026', 'week' => '1'],
            'annual with month and week' => [
                'view' => 'annual',
                'year' => '2026',
                'month' => '1',
                'week' => '1',
            ],
        ];
        foreach ($invalidQueries as $label => $query) {
            $response = $this->simulateSharedGet(self::SUMMARY_PATH, [...$base, ...$query]);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }

        $validQuery = [...$base, 'view' => 'annual', 'year' => '2026'];
        $weekly = $this->simulateSharedGet(
            self::SUMMARY_PATH,
            [...$base, 'view' => 'weekly', 'year' => '2026', 'week' => '1'],
        );
        self::assertSame(HttpStatus::OK, $weekly->getStatus());
        $weeklySummary = $this->decode($weekly);
        self::assertSame('weekly', $weeklySummary['view']);
        self::assertSame(['view', 'periods', 'total'], array_keys($weeklySummary));

        $annual = $this->simulateSharedGet(self::SUMMARY_PATH, $validQuery);
        self::assertSame(HttpStatus::OK, $annual->getStatus());
        $annualSummary = $this->decode($annual);
        self::assertSame(
            ['incomeCents' => 0, 'expenseCents' => 1500, 'netCents' => -1500],
            $annualSummary['total'],
        );
        $this->assertUsage($link['id'], 0, null);

        $summaryFailures = [
            'tampered calculation' => [
                ...$validQuery,
                'calculation' => (string)$otherCalculation['id'],
            ],
            'tampered token' => [...$validQuery, 'share' => $this->tamperToken($link['token'])],
            'missing calculation' => [
                'share' => $link['token'],
                'view' => 'annual',
                'year' => '2026',
            ],
            'missing share' => [
                'calculation' => (string)$calculation['id'],
                'view' => 'annual',
                'year' => '2026',
            ],
            'malformed calculation' => [...$validQuery, 'calculation' => 'abc'],
            'array calculation' => [...$validQuery, 'calculation' => ['x']],
            'array share' => [...$validQuery, 'share' => ['x']],
            'extra page parameter' => [...$validQuery, 'extra' => '1'],
            'expired-like short token' => [...$validQuery, 'share' => 'short'],
        ];
        foreach ($summaryFailures as $label => $query) {
            $response = $this->simulateSharedGet(self::SUMMARY_PATH, $query);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        $this->assertUsage($link['id'], 0, null);

        $invalidWithBadToken = $this->simulateSharedGet(
            self::SUMMARY_PATH,
            ['calculation' => 'abc', 'share' => 'bad', 'view' => 'quarterly', 'year' => '0'],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $invalidWithBadToken->getStatus());
        self::assertNull($invalidWithBadToken->getContent());

        $foreignOwnedLink = $this->loginAndCreateLinkFor($owner, 'Summary foreign');
        $this->sessionService->destroySession();
        $foreignCalculation = $this->calculationEntityService->findOneById(
            (int)$foreignOwnedLink['parameters']['calculation'],
        );
        self::assertNotNull($foreignCalculation);
        $newOwner = $this->loginOwner('shared-summary-new-owner');
        $this->sessionService->destroySession();
        $foreignCalculation->setOwnerId($newOwner['id']);
        $this->calculationEntityService->update($foreignCalculation);
        $foreignSummary = $this->simulateSharedGet(
            self::SUMMARY_PATH,
            [...$this->query($foreignOwnedLink), 'view' => 'annual', 'year' => '2026'],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $foreignSummary->getStatus());
        self::assertNull($foreignSummary->getContent());
        $this->assertUsage($foreignOwnedLink['id'], 0, null);
    }

    /**
     * @return array{id: int, loginName: string, displayName: string}
     */
    private function loginOwner(string $prefix): array
    {
        $loginName = $prefix . '-' . bin2hex(random_bytes(4));
        $displayName = 'Shared User ' . $prefix;
        $this->loginUser($loginName, $displayName);
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);

        return ['id' => $user->id, 'loginName' => $loginName, 'displayName' => $displayName];
    }

    /**
     * @param array{id: int, loginName: string, displayName: string} $owner
     */
    private function loginOwnerAgain(array $owner): void
    {
        $this->loginUser($owner['loginName'], $owner['displayName']);
    }

    /**
     * @param array{id: int, loginName: string, displayName: string} $owner
     * @return array<string, mixed>
     */
    private function loginAndCreateLinkFor(array $owner, string $title): array
    {
        $this->loginOwnerAgain($owner);
        $calculation = $this->createCalculation($title);

        return $this->createShareLink($calculation['id']);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function createCalculation(string $title): array
    {
        $response = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/expense-calculator/calculations',
            ['title' => $title],
        );
        self::assertSame(HttpStatus::CREATED, $response->getStatus());

        return $this->decode($response);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function createTransaction(int $calculationId, array $overrides = []): array
    {
        $response = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/expense-calculator/calculations/' . $calculationId . '/transactions',
            [
                'amountCents' => 1500,
                'interval' => 'once',
                'startDate' => '2026-01-15',
                'endDate' => '2026-01-15',
                ...$overrides,
            ],
        );
        self::assertSame(HttpStatus::CREATED, $response->getStatus());

        return $this->decode($response);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function createShareLink(int $calculationId, array $overrides = []): array
    {
        $response = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/share-links',
            [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => (string)$calculationId],
                ...$overrides,
            ],
        );
        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        $shareLink = $this->decode($response)['shareLink'];
        $query = parse_url((string)$shareLink['url'], PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $queryParameters);
        self::assertIsString($queryParameters['share'] ?? null);
        $shareLink['token'] = $queryParameters['share'];

        return $shareLink;
    }

    private function requireShareLink(int $shareLinkId): ShareLinkEntity
    {
        $entity = $this->shareLinkEntityService->findOneById($shareLinkId);
        self::assertNotNull($entity);

        return $entity;
    }

    /**
     * @param array<string, mixed> $link
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function query(array $link, array $extra = []): array
    {
        return [
            'calculation' => (string)$link['parameters']['calculation'],
            'share' => $link['token'],
            ...$extra,
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function simulateSharedGet(
        string $path,
        array $params,
        string $host = 'localhost',
        string $protocol = 'https',
        ?int $port = null,
    ): Response {
        return $this->simulateApiRequest(
            HttpMethod::GET,
            $path,
            $params,
            [],
            $host,
            $protocol,
            $port,
        );
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    private function simulateApiRequest(
        HttpMethod $method,
        string $path,
        array $params = [],
        array $headers = [],
        string $host = 'localhost',
        string $protocol = 'https',
        ?int $port = null,
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: $protocol, host: $host, port: $port, path: $path),
            method: $method,
            headers: $headers,
            postParams: in_array($method, [HttpMethod::POST, HttpMethod::PATCH], true) ? $params : null,
            getParams: $method === HttpMethod::GET ? $params : null,
        ));
    }

    private function tamperToken(string $token): string
    {
        $replacement = $token[80] === 'a' ? 'b' : 'a';
        $tampered = substr($token, 0, 80) . $replacement . substr($token, 81);
        self::assertNotSame($token, $tampered);

        return $tampered;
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

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $decoded = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
