<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\UserFixtureTrait;
use SmolCms\TestUtils\WebAuthnCredentialFixtureTrait;
use SmolCms\TestUtils\WebAuthnTestUtils;

class ReauthControllerTest extends FunctionalTestCase
{
    use UserFixtureTrait;
    use WebAuthnCredentialFixtureTrait;

    private const string PASSWORD = 'secure-password-123';
    private const string CLIENT_ADDRESS = '203.0.113.50';
    private const int REAUTH_PORT = 8443;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private RateLimitService $rateLimitService;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private WebAuthnCredentialEntityService $credentialEntityService;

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
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $_COOKIE = [];
        $_SESSION = [];
        parent::tearDown();
    }

    public function testReauthEndpointsAreSessionOnlyWithSameOriginAndCsrf(): void
    {
        foreach (['/api/reauth/options', '/api/reauth'] as $path) {
            $this->sessionService->destroySession();
            $anonymous = $this->postReauth($path, ['password' => self::PASSWORD]);
            $this->assertErrorStatus(HttpStatus::UNAUTHORIZED, $anonymous);

            $user = $this->createUser('session-only');
            $this->signIn($user);
            $apiKey = $this->apiKeyService->generateForUser(IdTestUtils::requireId($user->getId()));
            $this->sessionService->destroySession();

            $apiKeyOnly = $this->postReauth(
                $path,
                ['password' => self::PASSWORD],
                [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey],
            );
            $this->assertErrorStatus(HttpStatus::UNAUTHORIZED, $apiKeyOnly);

            $otherUser = $this->createUser('csrf');
            $this->signIn($otherUser);
            $withoutToken = $this->postReauth($path, ['password' => self::PASSWORD], withBrowserSignals: false);
            $this->assertErrorStatus(HttpStatus::FORBIDDEN, $withoutToken);

            $crossOrigin = $this->postReauth(
                $path,
                ['password' => self::PASSWORD],
                [
                    HttpHeader::ORIGIN->value => 'https://evil.example',
                    HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
                ],
                withBrowserSignals: false,
            );
            $this->assertErrorStatus(HttpStatus::FORBIDDEN, $crossOrigin);

            $token = $this->sessionService->getCsrfToken();
            self::assertIsString($token);
            $withToken = $this->postReauth(
                $path,
                ['password' => self::PASSWORD],
                [HttpHeader::X_CSRF_TOKEN->value => $token],
                withBrowserSignals: false,
            );
            self::assertSame(
                $path === '/api/reauth/options' ? HttpStatus::OK : HttpStatus::NO_CONTENT,
                $withToken->getStatus(),
            );
        }
    }

    public function testNoKeyUserCanConfirmWithPasswordAloneWithoutChangingSessionIdentity(): void
    {
        $user = $this->createUser('password-only');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $sessionId = session_id();
        $sessionUser = $this->sessionService->getUserData();
        self::assertNotNull($sessionUser);

        $options = $this->postReauth('/api/reauth/options', []);
        self::assertSame(HttpStatus::OK, $options->getStatus());
        self::assertSame(
            ['secondFactorRequired' => false],
            json_decode((string)$options->getContent(), true, JSON_THROW_ON_ERROR),
        );
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge($userId));

        $reauth = $this->postReauth('/api/reauth', ['password' => self::PASSWORD]);
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertNull($reauth->getContent());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertSame($sessionUser, $this->sessionService->getUserData());
        self::assertSame($sessionId, session_id());
        self::assertNull($this->userService->findOneById($userId)?->getLastLoginDate());
        self::assertSame([], $this->auditEntries($userId, AuditActionType::LOGIN_SUCCEEDED));

        $secondUser = $this->createUser('password-only-direct');
        $secondUserId = IdTestUtils::requireId($secondUser->getId());
        $this->signIn($secondUser);
        $direct = $this->postReauth('/api/reauth', ['password' => self::PASSWORD]);
        self::assertSame(HttpStatus::NO_CONTENT, $direct->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($secondUserId));
    }

    public function testKeyedUsersRequirePasswordAndFreshAssertionAndUpdateCounterAndUsage(): void
    {
        foreach (['ES256', 'RS256'] as $algorithm) {
            $rawCredentialId = 'reauth-credential-' . $algorithm;
            [$user] = $this->createUserWithKey('keyed-' . $algorithm, $rawCredentialId, $algorithm);
            $userId = IdTestUtils::requireId($user->getId());
            $credentialId = Base64Url::encode($rawCredentialId);
            $this->signIn($user);
            $sessionId = session_id();
            $sessionUser = $this->sessionService->getUserData();

            $options = $this->postReauth('/api/reauth/options', []);
            self::assertSame(HttpStatus::OK, $options->getStatus());
            $body = json_decode((string)$options->getContent(), true, JSON_THROW_ON_ERROR);
            self::assertTrue($body['secondFactorRequired']);
            self::assertSame(
                ['challenge', 'rpId', 'timeout', 'allowCredentials', 'userVerification'],
                array_keys($body['publicKey']),
            );
            self::assertSame('localhost', $body['publicKey']['rpId']);
            self::assertSame(60000, $body['publicKey']['timeout']);
            self::assertSame('preferred', $body['publicKey']['userVerification']);
            self::assertSame(
                [[
                    'id' => $credentialId,
                    'type' => 'public-key',
                    'transports' => ['usb'],
                ]],
                $body['publicKey']['allowCredentials'],
            );
            self::assertSame(32, strlen(Base64Url::decode($body['publicKey']['challenge'])));

            $assertion = $this->assertionPayload(
                $body['publicKey']['challenge'],
                $rawCredentialId,
                $algorithm,
                signCount: 1,
            );
            $reauth = $this->postReauth('/api/reauth', [
                'password' => self::PASSWORD,
                'credential' => $assertion,
            ]);
            self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
            self::assertNull($reauth->getContent());
            self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
            self::assertSame($sessionUser, $this->sessionService->getUserData());
            self::assertSame($sessionId, session_id());
            self::assertNull($this->userService->findOneById($userId)?->getLastLoginDate());
            self::assertSame([], $this->auditEntries($userId, AuditActionType::LOGIN_SUCCEEDED));

            $stored = $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $credentialId));
            self::assertNotNull($stored);
            self::assertSame(1, $stored->getSignCount());
            self::assertSame(
                '2026-12-30 10:00:00',
                $stored->getLastUsedAt()?->format(DateTimeFormat::SQL),
            );

            self::assertTrue($this->sessionService->consumeWebAuthnReauthConfirmation($userId));
            $replay = $this->postReauth('/api/reauth', [
                'password' => self::PASSWORD,
                'credential' => $assertion,
            ]);
            $this->assertErrorStatus(HttpStatus::FORBIDDEN, $replay);
            self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
            $afterReplay = $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $credentialId));
            self::assertSame(1, $afterReplay?->getSignCount(), 'replayed assertion must not advance the counter');
        }
    }

    public function testInvalidPasswordMissingCredentialAndInvalidAssertionFailWith403AndConsumeChallenge(): void
    {
        $rawCredentialId = 'primary-key';
        [$user] = $this->createUserWithKey('failures', $rawCredentialId, 'ES256');
        $userId = IdTestUtils::requireId($user->getId());
        $credentialId = Base64Url::encode($rawCredentialId);
        $foreignRawId = 'foreign-key';
        [$foreignUser, $foreignCredential] = $this->createUserWithKey('foreign', $foreignRawId, 'ES256');
        $this->signIn($user);

        // Wrong password with a valid assertion must not verify or update the key.
        $options = $this->postReauth('/api/reauth/options', []);
        $challenge = $this->challengeFromOptions($options);
        $validAssertion = $this->assertionPayload($challenge, $rawCredentialId, 'ES256', signCount: 1);
        $wrongPassword = $this->postReauth(
            '/api/reauth',
            ['password' => 'wrong-password', 'credential' => $validAssertion],
            clientAddress: self::CLIENT_ADDRESS,
        );
        $this->assertErrorStatus(HttpStatus::FORBIDDEN, $wrongPassword);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge($userId));
        $stored = $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $credentialId));
        self::assertSame(0, $stored?->getSignCount());
        self::assertNull($stored?->getLastUsedAt());
        $this->assertReauthFailureAudit($userId, 1);

        // A missing credential is rejected after the password check.
        $options = $this->postReauth('/api/reauth/options', []);
        $missingCredential = $this->postReauth(
            '/api/reauth',
            ['password' => self::PASSWORD],
            clientAddress: self::CLIENT_ADDRESS,
        );
        $this->assertErrorStatus(HttpStatus::FORBIDDEN, $missingCredential);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge($userId));
        $this->assertReauthFailureAudit($userId, 2);
        self::assertNotNull($options->getContent());

        // A tampered signature is rejected and consumes the fresh challenge.
        $options = $this->postReauth('/api/reauth/options', []);
        $challenge = $this->challengeFromOptions($options);
        $tampered = $this->assertionPayload(
            $challenge,
            $rawCredentialId,
            'ES256',
            signCount: 1,
            signature: Base64Url::encode('tampered-signature'),
        );
        $wrongAssertion = $this->postReauth(
            '/api/reauth',
            ['password' => self::PASSWORD, 'credential' => $tampered],
            clientAddress: self::CLIENT_ADDRESS,
        );
        $this->assertErrorStatus(HttpStatus::FORBIDDEN, $wrongAssertion);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge($userId));
        $this->assertReauthFailureAudit($userId, 3);

        // A credential owned by another user is rejected.
        $options = $this->postReauth('/api/reauth/options', []);
        $challenge = $this->challengeFromOptions($options);
        $foreignAssertion = $this->assertionPayload($challenge, $foreignRawId, 'ES256', signCount: 1);
        $foreignResponse = $this->postReauth(
            '/api/reauth',
            ['password' => self::PASSWORD, 'credential' => $foreignAssertion],
            clientAddress: self::CLIENT_ADDRESS,
        );
        $this->assertErrorStatus(HttpStatus::FORBIDDEN, $foreignResponse);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge($userId));
        $this->assertReauthFailureAudit($userId, 4);
        self::assertSame(
            0,
            $this->credentialEntityService
                ->findOneByCredentialIdHash(hash('sha256', $foreignCredential->getCredentialId()))
                ?->getSignCount(),
        );
        self::assertNotNull($foreignUser->getId());
    }

    public function testNoKeyWrongPasswordAlsoReturns403AndRecordsFailure(): void
    {
        $user = $this->createUser('wrong-password-no-key');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);

        $response = $this->postReauth(
            '/api/reauth',
            ['password' => 'wrong-password'],
            clientAddress: self::CLIENT_ADDRESS,
        );

        $this->assertErrorStatus(HttpStatus::FORBIDDEN, $response);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        $this->assertReauthFailureAudit($userId, 1);
    }

    public function testChallengeIsReplacedSingleUseAndExpiresAfterFiveMinutes(): void
    {
        $rawCredentialId = 'challenge-key';
        [$user] = $this->createUserWithKey('challenges', $rawCredentialId, 'ES256');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);

        $firstOptions = $this->postReauth('/api/reauth/options', []);
        $firstChallenge = $this->challengeFromOptions($firstOptions);
        $secondOptions = $this->postReauth('/api/reauth/options', []);
        $secondChallenge = $this->challengeFromOptions($secondOptions);
        self::assertNotSame($firstChallenge, $secondChallenge);

        $staleAssertion = $this->assertionPayload($firstChallenge, $rawCredentialId, 'ES256', signCount: 1);
        $staleAttempt = $this->postReauth(
            '/api/reauth',
            ['password' => self::PASSWORD, 'credential' => $staleAssertion],
            clientAddress: self::CLIENT_ADDRESS,
        );
        $this->assertErrorStatus(HttpStatus::FORBIDDEN, $staleAttempt);
        self::assertNull(
            $this->sessionService->consumeWebAuthnReauthChallenge($userId),
            'a failed attempt must consume the current replacement challenge',
        );

        $freshOptions = $this->postReauth('/api/reauth/options', []);
        $freshChallenge = $this->challengeFromOptions($freshOptions);
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:05:00'));
        $expiredAssertion = $this->assertionPayload($freshChallenge, $rawCredentialId, 'ES256', signCount: 1);
        $expiredAttempt = $this->postReauth(
            '/api/reauth',
            ['password' => self::PASSWORD, 'credential' => $expiredAssertion],
            clientAddress: self::CLIENT_ADDRESS,
        );
        $this->assertErrorStatus(HttpStatus::FORBIDDEN, $expiredAttempt);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge($userId));
        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', Base64Url::encode($rawCredentialId)),
        );
        self::assertSame(0, $stored?->getSignCount());
    }

    public function testRateLimitedReauthReturns429WithRetryAfterAndAudit(): void
    {
        $user = $this->createUser('rate-limit');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);

        for ($attempt = 0; $attempt < RATE_LIMIT_LOGIN_MAX_FAILURES; $attempt++) {
            $failed = $this->postReauth(
                '/api/reauth',
                ['password' => 'wrong-password'],
                clientAddress: self::CLIENT_ADDRESS,
            );
            $this->assertErrorStatus(HttpStatus::FORBIDDEN, $failed);
        }

        $blocked = $this->postReauth(
            '/api/reauth',
            ['password' => self::PASSWORD],
            clientAddress: self::CLIENT_ADDRESS,
        );
        $this->assertErrorStatus(HttpStatus::TOO_MANY_REQUESTS, $blocked);
        $retryAfter = $blocked->getHeaders()[HttpHeader::RETRY_AFTER->value] ?? null;
        self::assertIsString($retryAfter);
        self::assertGreaterThan(0, (int)$retryAfter);
        self::assertLessThanOrEqual(RATE_LIMIT_LOGIN_COOLDOWN_SECONDS, (int)$retryAfter);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));

        $failedEntries = $this->auditEntries($userId, AuditActionType::LOGIN_FAILED);
        self::assertCount(RATE_LIMIT_LOGIN_MAX_FAILURES, $failedEntries);
        foreach ($failedEntries as $entry) {
            self::assertStringStartsWith(
                'endpoint=reauth;user_id=' . $userId . ';client=' . self::CLIENT_ADDRESS,
                $entry['context'],
            );
            self::assertStringNotContainsString('wrong-password', $entry['context']);
        }
        $rateLimitedEntries = $this->auditEntries($userId, AuditActionType::RATE_LIMITED);
        self::assertCount(1, $rateLimitedEntries);
        self::assertSame(
            'endpoint=reauth;user_id=' . $userId . ';client=' . self::CLIENT_ADDRESS
            . ';limit=login;retry_after=' . $retryAfter,
            $rateLimitedEntries[0]['context'],
        );
        self::assertSame(
            RATE_LIMIT_LOGIN_MAX_FAILURES,
            $this->rateLimitService->getCounter('reauth:user:' . $userId),
        );
        self::assertSame(
            RATE_LIMIT_LOGIN_MAX_FAILURES,
            $this->rateLimitService->getCounter('reauth:client:' . self::CLIENT_ADDRESS),
        );
    }

    public function testReauthValidationRejectsMalformedRequests(): void
    {
        $rawCredentialId = 'validation-key';
        [$user] = $this->createUserWithKey('validation', $rawCredentialId, 'ES256');
        $this->signIn($user);

        $options = $this->postReauth('/api/reauth/options', []);
        $challenge = $this->challengeFromOptions($options);
        $validAssertion = $this->assertionPayload($challenge, $rawCredentialId, 'ES256', signCount: 1);

        $invalidParams = [
            [],
            ['password' => null],
            ['password' => 'short'],
            ['password' => str_repeat('a', 73)],
            ['password' => str_repeat('😀', 19)],
            ['password' => self::PASSWORD, 'credential' => 'not-an-object'],
            ['password' => self::PASSWORD, 'credential' => []],
            ['password' => self::PASSWORD, 'credential' => ['type' => 'public-key']],
            ['password' => self::PASSWORD, 'credential' => [
                ...$validAssertion,
                'type' => 'public-key-other',
            ]],
            ['password' => self::PASSWORD, 'credential' => [
                ...$validAssertion,
                'response' => [
                    ...$validAssertion['response'],
                    'signature' => 'not+base64url/',
                ],
            ]],
            ['password' => self::PASSWORD, 'credential' => [
                ...$validAssertion,
                'response' => [
                    ...$validAssertion['response'],
                    'clientDataJSON' => Base64Url::encode(
                        str_repeat('c', 8193),
                    ),
                ],
            ]],
        ];

        foreach ($invalidParams as $params) {
            $response = $this->postReauth('/api/reauth', $params, clientAddress: self::CLIENT_ADDRESS);
            $this->assertErrorStatus(HttpStatus::BAD_REQUEST, $response);
        }
        self::assertSame(
            0,
            count($this->auditEntries(IdTestUtils::requireId($user->getId()), AuditActionType::LOGIN_FAILED)),
            'rejected validation requests must not count as reauth failures',
        );

        // The challenge remains usable after a validation rejection.
        $success = $this->postReauth('/api/reauth', [
            'password' => self::PASSWORD,
            'credential' => $validAssertion,
        ]);
        self::assertSame(HttpStatus::NO_CONTENT, $success->getStatus());
    }

    public function testValidPasswordAtLengthBoundariesIsAccepted(): void
    {
        $tenCharacters = 'ten-chars!';
        $user = $this->createUser('short-password', $tenCharacters);
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);

        $response = $this->postReauth('/api/reauth', ['password' => $tenCharacters]);

        self::assertSame(HttpStatus::NO_CONTENT, $response->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
    }

    private function createUser(string $suffix, string $password = self::PASSWORD): UserEntity
    {
        return $this->createUserFixture(
            'reauth-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Reauth ' . $suffix,
            password: $this->hashTestPassword($password),
        );
    }

    /**
     * @return array{0: UserEntity, 1: WebAuthnCredentialEntity}
     */
    private function createUserWithKey(
        string $suffix,
        string $rawCredentialId,
        string $algorithm,
    ): array {
        $user = $this->createUser($suffix);
        $userId = IdTestUtils::requireId($user->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode($rawCredentialId),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url($algorithm),
            algorithm: $algorithm === 'ES256'
                ? WebAuthnCredentialEntity::ALGORITHM_ES256
                : WebAuthnCredentialEntity::ALGORITHM_RS256,
            signCount: 0,
            name: $algorithm . ' Security Key',
            transports: 'usb',
            createdAt: new DateTime('2026-12-30 09:00:00'),
        );
        return [$user, $credential];
    }

    private function signIn(UserEntity $user): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->sessionService->startSession();
        }
        $this->sessionService->setAuthenticatedUserData(new SessionUserData(
            IdTestUtils::requireId($user->getId()),
            $user->getDisplayName(),
            $user->getAccessLevel(),
        ));
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    private function postReauth(
        string $path,
        array $params,
        array $headers = [],
        string $clientAddress = self::CLIENT_ADDRESS,
        bool $withBrowserSignals = true,
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', port: self::REAUTH_PORT, path: $path),
            method: HttpMethod::POST,
            headers: $headers,
            postParams: $params,
            clientAddress: $clientAddress,
        ), $withBrowserSignals);
    }

    private function assertErrorStatus(HttpStatus $status, Response $response): void
    {
        self::assertSame($status, $response->getStatus());
        self::assertNull($response->getContent());
    }

    private function challengeFromOptions(Response $response): string
    {
        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertTrue($body['secondFactorRequired']);
        self::assertIsString($body['publicKey']['challenge']);
        return $body['publicKey']['challenge'];
    }

    /** @return array<string, mixed> */
    private function assertionPayload(
        string $challenge,
        string $rawCredentialId,
        string $algorithm,
        int $signCount,
        ?string $signature = null,
    ): array {
        $authData = WebAuthnTestUtils::assertionAuthenticatorData($signCount, 0x01);
        $clientDataJson = WebAuthnTestUtils::clientDataJson('webauthn.get', $challenge);
        $response = WebAuthnTestUtils::assertionResponse(
            $challenge,
            $algorithm,
            $authData,
            $clientDataJson,
            $rawCredentialId,
        );
        return [
            'id' => $response->credentialId,
            'rawId' => $response->credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $response->clientDataJson,
                'authenticatorData' => $response->authenticatorData,
                'signature' => $signature ?? $response->signature,
            ],
        ];
    }

    private function assertReauthFailureAudit(int $userId, int $expectedCount): void
    {
        $entries = $this->auditEntries($userId, AuditActionType::LOGIN_FAILED);
        self::assertCount($expectedCount, $entries);
        $latest = $entries[0]['context'];
        self::assertStringStartsWith(
            'endpoint=reauth;user_id=' . $userId . ';client=' . self::CLIENT_ADDRESS,
            $latest,
        );
        self::assertStringNotContainsString(self::PASSWORD, $latest);
        self::assertStringNotContainsString('wrong-password', $latest);
        self::assertStringNotContainsString('signature', $latest);
        self::assertStringNotContainsString('clientData', $latest);
    }

    /**
     * @return list<array{id: int, actionType: int, context: string, time: string}>
     */
    private function auditEntries(int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($userId, 100)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === $actionType->value,
            )
            |> array_values(...);
    }
}
