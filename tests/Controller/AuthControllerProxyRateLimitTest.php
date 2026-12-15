<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Response\Response;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\Factory\RequestFactory;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

/**
 * Exercises login rate limiting end to end: requests are built through
 * RequestFactory from server variables and the X-Forwarded-For header, then
 * dispatched through the real controller.
 */
class AuthControllerProxyRateLimitTest extends FunctionalTestCase
{
    private const string TRUSTED_PROXY = '10.0.0.1';

    #[Autowire]
    private RequestFactory $requestFactory;

    #[Autowire]
    private AuditLogQueryService $auditLogService;

    /** @var array<string, mixed> */
    private array $originalServer;

    /** @var array<string, mixed> */
    private array $originalGet;

    /** @var array<string, mixed> */
    private array $originalPost;

    /** @var array<string, mixed> */
    private array $originalFiles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalServer = $_SERVER;
        $this->originalGet = $_GET;
        $this->originalPost = $_POST;
        $this->originalFiles = $_FILES;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        $_GET = $this->originalGet;
        $_POST = $this->originalPost;
        $_FILES = $this->originalFiles;
        parent::tearDown();
    }

    public function testTrustedProxyRateLimitsPerForwardedClientAddress(): void
    {
        for ($attempt = 0; $attempt < RATE_LIMIT_LOGIN_MAX_FAILURES; $attempt++) {
            $response = $this->loginThroughFactory(
                self::TRUSTED_PROXY,
                '203.0.113.10',
                'proxy-client-' . bin2hex(random_bytes(4)),
            );
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        }

        $blocked = $this->loginThroughFactory(
            self::TRUSTED_PROXY,
            '203.0.113.10',
            'proxy-client-' . bin2hex(random_bytes(4)),
        );
        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $blocked->getStatus());
        $retryAfter = $blocked->getHeaders()[HttpHeader::RETRY_AFTER->value] ?? null;
        self::assertIsString($retryAfter);
        self::assertGreaterThan(0, (int)$retryAfter);
        self::assertLessThanOrEqual(RATE_LIMIT_LOGIN_COOLDOWN_SECONDS, (int)$retryAfter);

        $otherClient = $this->loginThroughFactory(
            self::TRUSTED_PROXY,
            '203.0.113.11',
            'proxy-client-' . bin2hex(random_bytes(4)),
        );
        self::assertSame(
            HttpStatus::UNAUTHORIZED,
            $otherClient->getStatus(),
            'one client exhausting its bucket must not block another client',
        );

        $rateLimited = $this->auditEntries(AuditActionType::RATE_LIMITED);
        self::assertNotEmpty($rateLimited);
        self::assertStringContainsString('client=203.0.113.10', $rateLimited[0]['context']);

        $failedEntries = $this->failedLoginEntries();
        self::assertTrue(
            array_any(
                $failedEntries,
                static fn(array $entry): bool => str_contains($entry['context'], 'client=203.0.113.10'),
            ),
            'audit entries must record the forwarded client address',
        );
        self::assertFalse(
            array_any(
                $failedEntries,
                static fn(array $entry): bool => str_contains($entry['context'], 'client=' . self::TRUSTED_PROXY),
            ),
            'audit entries must not record the trusted proxy address',
        );
    }

    public function testUntrustedPeerCannotSpoofTheForwardedAddress(): void
    {
        $peerAddress = '198.51.100.20';
        $spoofedAddress = '203.0.113.99';

        for ($attempt = 0; $attempt < RATE_LIMIT_LOGIN_MAX_FAILURES; $attempt++) {
            $response = $this->loginThroughFactory(
                $peerAddress,
                $spoofedAddress,
                'untrusted-client-' . bin2hex(random_bytes(4)),
            );
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        }

        $blocked = $this->loginThroughFactory(
            $peerAddress,
            '203.0.113.98',
            'untrusted-client-' . bin2hex(random_bytes(4)),
        );
        self::assertSame(
            HttpStatus::TOO_MANY_REQUESTS,
            $blocked->getStatus(),
            'the peer address, not the spoofed header, must identify the bucket',
        );
        $retryAfter = $blocked->getHeaders()[HttpHeader::RETRY_AFTER->value] ?? null;
        self::assertIsString($retryAfter);
        self::assertGreaterThan(0, (int)$retryAfter);
        self::assertLessThanOrEqual(RATE_LIMIT_LOGIN_COOLDOWN_SECONDS, (int)$retryAfter);

        $otherPeer = $this->loginThroughFactory(
            '198.51.100.21',
            $spoofedAddress,
            'untrusted-client-' . bin2hex(random_bytes(4)),
        );
        self::assertSame(
            HttpStatus::UNAUTHORIZED,
            $otherPeer->getStatus(),
            'a blocked spoofed address must not leak into another peer bucket',
        );

        $failedEntries = $this->failedLoginEntries();
        self::assertTrue(
            array_any(
                $failedEntries,
                static fn(array $entry): bool => str_contains($entry['context'], 'client=' . $peerAddress),
            ),
            'audit entries must record the peer address',
        );
        self::assertFalse(
            array_any(
                $failedEntries,
                static fn(array $entry): bool => str_contains($entry['context'], 'client=' . $spoofedAddress),
            ),
            'a spoofed forwarded address must not reach audit contexts',
        );
    }

    public function testMalformedForwardedAddressFallsBackToTheTrustedProxyAddress(): void
    {
        $loginName = 'proxy-fallback-' . bin2hex(random_bytes(4));

        $response = $this->loginThroughFactory(self::TRUSTED_PROXY, '198.51.100.7, not-an-ip', $loginName);

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        $entries = $this->auditLogService->getRecentEntriesForUser(null, 10);
        $matchingEntries = $entries
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === AuditActionType::LOGIN_FAILED->value
                    && str_contains($entry['context'], 'login_name=' . $loginName . ';'),
            )
            |> array_values(...);
        self::assertCount(1, $matchingEntries);
        self::assertStringContainsString('client=' . self::TRUSTED_PROXY, $matchingEntries[0]['context']);
        self::assertStringNotContainsString('not-an-ip', $matchingEntries[0]['context']);
    }

    private function loginThroughFactory(
        string $remoteAddress,
        ?string $forwardedFor,
        string $loginName,
    ): Response {
        $this->requestFactory->setTrustedProxies([self::TRUSTED_PROXY, '2001:db8::1']);
        $headers = $forwardedFor === null ? [] : ['X-Forwarded-For' => $forwardedFor];
        $this->requestFactory->setHeaderReader(static fn(): array => $headers);

        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['REQUEST_URI'] = '/login';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REMOTE_ADDR'] = $remoteAddress;
        unset(
            $_SERVER['HTTPS'],
            $_SERVER['HTTP_X_FORWARDED_PROTO'],
            $_SERVER['HTTP_X_FORWARDED_FOR'],
            $_SERVER['SERVER_PORT'],
        );
        $_GET = [];
        $_FILES = [];
        $_POST = [
            'loginName' => $loginName,
            'password' => 'incorrect-password-456',
        ];

        $request = $this->requestFactory->buildRequestFromGlobals();

        return $this->simulateRequest($request);
    }

    /**
     * @return list<array{id: int, actionType: int, context: string, time: string}>
     */
    private function failedLoginEntries(): array
    {
        return $this->auditEntries(AuditActionType::LOGIN_FAILED);
    }

    /**
     * @return list<array{id: int, actionType: int, context: string, time: string}>
     */
    private function auditEntries(AuditActionType $actionType): array
    {
        $entries = $this->auditLogService->getRecentEntriesForUser(null, 20);
        return $entries
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === $actionType->value)
            |> array_values(...);
    }
}
