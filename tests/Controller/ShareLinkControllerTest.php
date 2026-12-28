<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ShareLinkLimits;
use SmolCms\Data\Persistence\ShareLinkEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Audit\AuditActionLabelContract;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ShareLinkEntityService;
use SmolCms\Service\ShareLink\ShareLinkSignatureService;
use SmolCms\Service\Validation\ValidationContract;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\TestServices\ControllableClock;

class ShareLinkControllerTest extends FunctionalTestCase
{
    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private ShareLinkEntityService $shareLinkEntityService;

    #[Autowire]
    private ShareLinkSignatureService $signatureService;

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

    public function testOwnerCreateListDeleteFlowAndResponseShapes(): void
    {
        $ownerId = $this->loginShareUser('flow');
        $calculationId = $this->createCalculation('Owned budget');

        $initialList = $this->simulateApiRequest(HttpMethod::GET, '/api/share-links');
        self::assertSame(HttpStatus::OK, $initialList->getStatus());
        self::assertSame(['shareLinks' => []], $this->decode($initialList));

        $createResponse = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/share-links',
            [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => (string)$calculationId],
                'name' => "  Budget share \t",
            ],
        );
        self::assertSame(HttpStatus::CREATED, $createResponse->getStatus());
        self::assertSame(
            HttpContentType::JSON->value,
            $createResponse->getHeaders()[HttpHeader::CONTENT_TYPE->value],
        );
        $createdPayload = $this->decode($createResponse);
        self::assertSame(['shareLink'], array_keys($createdPayload));
        $created = $createdPayload['shareLink'];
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
            array_keys($created),
        );
        self::assertIsInt($created['id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $created['publicId']);
        self::assertSame('expense_calculator', $created['page']);
        self::assertSame(['calculation' => (string)$calculationId], $created['parameters']);
        self::assertSame('Budget share', $created['name']);
        self::assertSame('2026-12-29 10:00:00', $created['createdAt']);
        self::assertSame('2026-12-30 10:00:00', $created['expiresAt']);
        self::assertFalse($created['permanent']);
        self::assertNull($created['lastUsedAt']);
        self::assertSame(0, $created['useCount']);
        self::assertMatchesRegularExpression(
            '/^\/expense-calculator\?calculation=' . $calculationId . '&share=[0-9a-f]{32}\.[0-9a-f]{64}$/',
            $created['url'],
        );
        self::assertArrayNotHasKey('secret', $created);
        $storedCreated = $this->shareLinkEntityService->findOneById($created['id']);
        self::assertNotNull($storedCreated);
        self::assertStringNotContainsString(
            $storedCreated->getSecret(),
            (string)$createResponse->getContent(),
        );
        $this->assertUrlSignatureVerifies($created, $storedCreated);

        $maxName = str_repeat('ä', ShareLinkLimits::MAX_NAME_LENGTH);
        $permanentResponse = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/share-links',
            [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => (string)$calculationId],
                'name' => "  $maxName  ",
                'permanent' => true,
            ],
        );
        self::assertSame(HttpStatus::CREATED, $permanentResponse->getStatus());
        $permanent = $this->decode($permanentResponse)['shareLink'];
        self::assertSame($maxName, $permanent['name']);
        self::assertNull($permanent['expiresAt']);
        self::assertTrue($permanent['permanent']);

        $listResponse = $this->simulateApiRequest(HttpMethod::GET, '/api/share-links');
        self::assertSame(HttpStatus::OK, $listResponse->getStatus());
        self::assertSame(
            ['shareLinks' => [$permanent, $created]],
            $this->decode($listResponse),
        );

        $entries = $this->auditLogQueryService->getRecentEntriesForUser($ownerId, 10);
        $createdEntries = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $entry['actionType'] === AuditActionType::SHARE_LINK_CREATED->value,
        ));
        self::assertCount(2, $createdEntries);
        self::assertEqualsCanonicalizing(
            [
                sprintf('share_link_id=%d;page=expense_calculator', $created['id']),
                sprintf('share_link_id=%d;page=expense_calculator', $permanent['id']),
            ],
            array_column($createdEntries, 'context'),
        );
        self::assertStringNotContainsString(
            $storedCreated->getSecret(),
            json_encode($entries, JSON_THROW_ON_ERROR),
        );

        $deleted = $this->simulateApiRequest(
            HttpMethod::DELETE,
            '/api/share-links/' . $created['id'],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        self::assertNull($this->shareLinkEntityService->findOneById($created['id']));

        $afterDelete = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/share-links'));
        self::assertSame([$permanent], $afterDelete['shareLinks']);

        $repeatDelete = $this->simulateApiRequest(
            HttpMethod::DELETE,
            '/api/share-links/' . $created['id'],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $repeatDelete->getStatus());
        self::assertNull($repeatDelete->getContent());

        $entries = $this->auditLogQueryService->getRecentEntriesForUser($ownerId, 10);
        $deletedEntries = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $entry['actionType'] === AuditActionType::SHARE_LINK_DELETED->value,
        ));
        self::assertCount(1, $deletedEntries);
        self::assertSame(
            sprintf('share_link_id=%d;page=expense_calculator', $created['id']),
            $deletedEntries[0]['context'],
        );
    }

    public function testAllEndpointsReturnEmptyUnauthorizedForAnonymousAndApiKeys(): void
    {
        $routes = [
            [HttpMethod::GET, '/api/share-links', []],
            [
                HttpMethod::POST,
                '/api/share-links',
                [
                    'page' => 'expense_calculator',
                    'parameters' => ['calculation' => '1'],
                ],
            ],
            [HttpMethod::DELETE, '/api/share-links/1', []],
        ];

        foreach ($routes as [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params);
            self::assertSame(
                HttpStatus::UNAUTHORIZED,
                $response->getStatus(),
                $method->value . ' ' . $path,
            );
            self::assertNull($response->getContent(), $method->value . ' ' . $path);
        }

        $ownerId = $this->loginShareUser('auth');
        $calculationId = $this->createCalculation('Auth budget');
        $link = $this->createShareLink($calculationId);
        $apiKey = $this->apiKeyService->generateForUser($ownerId);
        $this->sessionService->destroySession();
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];

        foreach ($routes as [$method, $path, $params]) {
            if ($path === '/api/share-links/1') {
                $path = '/api/share-links/' . $link['id'];
            }
            if ($method === HttpMethod::POST) {
                $params['parameters'] = ['calculation' => (string)$calculationId];
            }
            $response = $this->simulateApiRequest($method, $path, $params, $headers);
            self::assertSame(
                HttpStatus::UNAUTHORIZED,
                $response->getStatus(),
                $method->value . ' ' . $path,
            );
            self::assertNull($response->getContent(), $method->value . ' ' . $path);
        }
    }

    public function testCreateReturnsEmpty404ForForeignAndUnknownTargets(): void
    {
        $ownerLogin = 'share-controller-foreign-owner-' . bin2hex(random_bytes(4));
        $this->loginUser($ownerLogin, 'Share Link User');
        $ownerId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($ownerId);
        $this->loginShareUser('foreign-target-other');
        $foreignCalculationId = $this->createCalculation('Foreign budget');
        $this->loginUser($ownerLogin, 'Share Link User');
        foreach ([
            'foreign calculation' => (string)$foreignCalculationId,
            'unknown calculation' => '999999',
        ] as $label => $targetId) {
            $response = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/share-links',
                $this->createPayload($targetId),
            );
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        self::assertSame(
            ['shareLinks' => []],
            $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/share-links')),
        );
        self::assertSame([], $this->shareLinkEntityService->findByOwnerId($ownerId));
    }

    public function testCreateValidationRejectsInvalidPayloadsWithEmpty400(): void
    {
        $this->loginShareUser('validation');
        $parameters = ['calculation' => '5'];
        $invalidPayloads = [
            'missing page' => ['parameters' => $parameters],
            'null page' => ['page' => null, 'parameters' => $parameters],
            'unknown page' => ['page' => 'unknown', 'parameters' => $parameters],
            'non-string page' => ['page' => 1, 'parameters' => $parameters],
            'array page' => ['page' => [], 'parameters' => $parameters],
            'missing parameters' => ['page' => 'expense_calculator'],
            'null parameters' => ['page' => 'expense_calculator', 'parameters' => null],
            'string parameters' => ['page' => 'expense_calculator', 'parameters' => '5'],
            'integer parameters' => ['page' => 'expense_calculator', 'parameters' => 5],
            'empty map parameters' => ['page' => 'expense_calculator', 'parameters' => []],
            'list parameters' => ['page' => 'expense_calculator', 'parameters' => ['5']],
            'numeric key parameters' => ['page' => 'expense_calculator', 'parameters' => [0 => '5']],
            'nested parameters' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => ['5']],
            ],
            'extra parameter' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => '5', 'extra' => '1'],
            ],
            'wrong parameter key' => [
                'page' => 'expense_calculator',
                'parameters' => ['other' => '5'],
            ],
            'integer parameter value' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => 5],
            ],
            'boolean parameter value' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => true],
            ],
            'null parameter value' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => null],
            ],
            'empty parameter value' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => ''],
            ],
            'non-digit parameter value' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => '5abc'],
            ],
            'zero parameter value' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => '0'],
            ],
            'negative parameter value' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => '-1'],
            ],
            'overlong parameter value' => [
                'page' => 'expense_calculator',
                'parameters' => ['calculation' => str_repeat('9', 1001)],
            ],
            'integer name' => [
                'page' => 'expense_calculator',
                'parameters' => $parameters,
                'name' => 123,
            ],
            'array name' => [
                'page' => 'expense_calculator',
                'parameters' => $parameters,
                'name' => [],
            ],
            'too long ascii name' => [
                'page' => 'expense_calculator',
                'parameters' => $parameters,
                'name' => str_repeat('a', ShareLinkLimits::MAX_NAME_LENGTH + 1),
            ],
            'too long unicode name' => [
                'page' => 'expense_calculator',
                'parameters' => $parameters,
                'name' => str_repeat('ä', ShareLinkLimits::MAX_NAME_LENGTH + 1),
            ],
            'invalid UTF-8 name' => [
                'page' => 'expense_calculator',
                'parameters' => $parameters,
                'name' => "\xFF",
            ],
            'string permanent' => [
                'page' => 'expense_calculator',
                'parameters' => $parameters,
                'permanent' => 'true',
            ],
            'integer permanent' => [
                'page' => 'expense_calculator',
                'parameters' => $parameters,
                'permanent' => 1,
            ],
            'array permanent' => [
                'page' => 'expense_calculator',
                'parameters' => $parameters,
                'permanent' => [],
            ],
        ];

        foreach ($invalidPayloads as $label => $payload) {
            $response = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/share-links',
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        self::assertSame(
            ['shareLinks' => []],
            $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/share-links')),
        );
    }

    public function testDeleteRejectsForeignUnknownMalformedOverflowAndLeavesRows(): void
    {
        $ownerLogin = 'share-controller-delete-owner-' . bin2hex(random_bytes(4));
        $this->loginUser($ownerLogin, 'Share Link User');
        $ownerId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($ownerId);
        $ownerCalculationId = $this->createCalculation('Owner budget');
        $ownerLink = $this->createShareLink($ownerCalculationId);

        $this->loginShareUser('delete-other');
        $otherCalculationId = $this->createCalculation('Other budget');
        $foreignLink = $this->createShareLink($otherCalculationId);

        $this->loginUser($ownerLogin, 'Share Link User');
        $invalidPaths = [
            'foreign link' => (string)$foreignLink['id'],
            'unknown link' => '999999',
            'zero' => '0',
            'zero padded' => '000',
            'non-numeric' => 'abc',
            'decimal' => '1.5',
            'negative' => '-1',
            'overflow' => '9223372036854775808',
            'space' => ' ',
        ];
        foreach ($invalidPaths as $label => $segment) {
            $response = $this->simulateApiRequest(
                HttpMethod::DELETE,
                '/api/share-links/' . rawurlencode($segment),
            );
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        self::assertNotNull($this->shareLinkEntityService->findOneById($ownerLink['id']));
        self::assertNotNull($this->shareLinkEntityService->findOneById($foreignLink['id']));

        $deleted = $this->simulateApiRequest(
            HttpMethod::DELETE,
            '/api/share-links/' . $ownerLink['id'],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        self::assertNull($this->shareLinkEntityService->findOneById($ownerLink['id']));
        self::assertNotNull($this->shareLinkEntityService->findOneById($foreignLink['id']));

        $entries = $this->auditLogQueryService->getRecentEntriesForUser($ownerId, 10);
        $deletedEntries = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $entry['actionType'] === AuditActionType::SHARE_LINK_DELETED->value,
        ));
        self::assertCount(1, $deletedEntries);
        self::assertSame(
            sprintf('share_link_id=%d;page=expense_calculator', $ownerLink['id']),
            $deletedEntries[0]['context'],
        );
    }

    public function testActiveListExcludesExpiredAtExactBoundary(): void
    {
        $this->loginShareUser('expiry');
        $calculationId = $this->createCalculation('Expiring budget');
        $expiring = $this->createShareLink($calculationId);
        $permanent = $this->createShareLink($calculationId, ['permanent' => true]);

        self::assertSame(
            [$permanent, $expiring],
            $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/share-links'))['shareLinks'],
        );

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));
        self::assertSame(
            [$permanent],
            $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/share-links'))['shareLinks'],
        );
        self::assertNotNull($this->shareLinkEntityService->findOneById($expiring['id']));

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:01'));
        self::assertSame(
            [$permanent],
            $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/share-links'))['shareLinks'],
        );
    }

    public function testUrlsAndSignaturesStayValidAcrossDomainChanges(): void
    {
        $this->loginShareUser('domain');
        $calculationId = $this->createCalculation('Domain independent');
        $createResponse = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/share-links',
            $this->createPayload((string)$calculationId),
            [],
            host: 'old.example',
            protocol: 'https',
            port: 8443,
        );
        self::assertSame(HttpStatus::CREATED, $createResponse->getStatus());
        $created = $this->decode($createResponse)['shareLink'];
        self::assertStringStartsWith('/expense-calculator?calculation=', $created['url']);
        self::assertStringNotContainsString('old.example', $created['url']);
        self::assertStringNotContainsString('8443', $created['url']);

        $listResponse = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/share-links',
            host: 'new.example',
            protocol: 'http',
            port: 8080,
        );
        self::assertSame(HttpStatus::OK, $listResponse->getStatus());
        $listed = $this->decode($listResponse)['shareLinks'][0];
        self::assertSame($created, $listed);
        $stored = $this->shareLinkEntityService->findOneById($created['id']);
        self::assertNotNull($stored);
        $this->assertUrlSignatureVerifies($listed, $stored);
    }

    public function testGeneratedContractsAreCurrent(): void
    {
        $validationPath = ROOT_DIR . '/public/js/validationContract.js';
        self::assertFileExists($validationPath);
        self::assertSame(
            (new ValidationContract())->toModuleSource(),
            file_get_contents($validationPath),
        );
        self::assertSame(
            ShareLinkLimits::MAX_NAME_LENGTH,
            (new ValidationContract())->limits()['shareLinkNameMax'],
        );

        $auditPath = ROOT_DIR . '/public/js/auditActionLabels.js';
        self::assertFileExists($auditPath);
        self::assertSame(
            (new AuditActionLabelContract())->toModuleSource(),
            file_get_contents($auditPath),
        );
    }

    private function loginShareUser(string $prefix): int
    {
        $this->loginUser(
            'share-controller-' . $prefix . '-' . bin2hex(random_bytes(4)),
            'Share Link User',
        );
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);
        return $user->id;
    }

    private function createCalculation(string $title): int
    {
        $response = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/expense-calculator/calculations',
            ['title' => $title],
        );
        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        $calculation = $this->decode($response);
        self::assertIsInt($calculation['id']);
        return $calculation['id'];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createShareLink(int $calculationId, array $overrides = []): array
    {
        $response = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/share-links',
            [
                ...$this->createPayload((string)$calculationId),
                ...$overrides,
            ],
        );
        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        return $this->decode($response)['shareLink'];
    }

    /**
     * @return array<string, mixed>
     */
    private function createPayload(string $calculationId): array
    {
        return [
            'page' => 'expense_calculator',
            'parameters' => ['calculation' => $calculationId],
        ];
    }

    /**
     * @param array<string, string> $query
     */
    private function assertUrlSignatureVerifies(array $shareLink, ShareLinkEntity $entity): void
    {
        self::assertStringStartsWith('/expense-calculator?', $shareLink['url']);
        $query = parse_url($shareLink['url'], PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $queryParameters);
        self::assertSame((string)$shareLink['parameters']['calculation'], $queryParameters['calculation'] ?? null);
        self::assertIsString($queryParameters['share'] ?? null);
        $parsed = $this->signatureService->parseToken($queryParameters['share']);
        self::assertNotNull($parsed);
        self::assertSame($entity->getPublicId(), $parsed['publicId']);
        self::assertTrue($this->signatureService->verify(
            'expense_calculator',
            $shareLink['parameters'],
            $entity->getSecret(),
            $parsed['signature'],
        ));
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
