<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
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

class AuthControllerWebAuthnLoginTest extends FunctionalTestCase
{
    use UserFixtureTrait;
    use WebAuthnCredentialFixtureTrait;

    private const string PASSWORD = 'secure-password-123';
    private const string CLIENT_ADDRESS = '203.0.113.60';
    private const int PORT = 8443;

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
    private PDO $pdo;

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
        $this->resetSession();
        parent::tearDown();
    }

    public function testPasswordAndWebAuthnSecondFactorCompletesLoginForBothAlgorithms(): void
    {
        foreach ([
            ['ES256', 'dark', false],
            ['RS256', 'light', true],
        ] as [$algorithm, $theme, $flatPayload]) {
            $this->resetSession();
            $rawCredentialId = 'login-' . strtolower($algorithm) . '-credential';
            [$user] = $this->createKeyedUser(
                'success-' . $algorithm,
                $rawCredentialId,
                $algorithm,
                signCount: 4,
                theme: $theme,
            );
            $userId = IdTestUtils::requireId($user->getId());
            $loginName = $user->getLoginName();

            $preSessionResponse = $this->simulateRequest($this->request('GET', '/api/session'));
            $preSessionBody = $this->jsonBody($preSessionResponse);
            $preSessionId = session_id();
            $preSessionToken = $preSessionBody['csrfToken'];
            self::assertIsString($preSessionToken);

            $this->rateLimitService->recordFailure(
                'login:name:' . $loginName,
                RATE_LIMIT_LOGIN_MAX_FAILURES,
                RATE_LIMIT_WINDOW_SECONDS,
                RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
                RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
            );

            $loginResponse = $this->postLogin($loginName, self::PASSWORD);
            self::assertSame(HttpStatus::OK, $loginResponse->getStatus());
            $loginBody = $this->jsonBody($loginResponse);
            self::assertSame(['twoFactorRequired', 'publicKey'], array_keys($loginBody));
            self::assertTrue($loginBody['twoFactorRequired']);
            self::assertSame(
                ['challenge', 'rpId', 'timeout', 'allowCredentials', 'userVerification'],
                array_keys($loginBody['publicKey']),
            );
            $initialChallenge = $loginBody['publicKey']['challenge'];
            self::assertIsString($initialChallenge);
            self::assertSame(32, strlen(Base64Url::decode($initialChallenge)));
            self::assertSame('localhost', $loginBody['publicKey']['rpId']);
            self::assertSame(60000, $loginBody['publicKey']['timeout']);
            self::assertSame('preferred', $loginBody['publicKey']['userVerification']);
            $expectedDescriptors = [[
                'id' => Base64Url::encode($rawCredentialId),
                'type' => 'public-key',
                'transports' => ['usb'],
            ]];
            self::assertSame($expectedDescriptors, $loginBody['publicKey']['allowCredentials']);

            self::assertNull($this->sessionService->getUserData());
            $pending = $this->sessionService->getPendingWebAuthnLogin();
            self::assertNotNull($pending);
            self::assertSame($userId, $pending->userId);
            self::assertSame($loginName, $pending->loginName);
            self::assertSame(self::CLIENT_ADDRESS, $pending->clientAddress);
            self::assertNull($this->userService->findOneById($userId)?->getLastLoginDate());
            self::assertSame([], $this->auditEntries($userId, AuditActionType::LOGIN_SUCCEEDED));
            self::assertSame(
                1,
                $this->rateLimitService->getCounter('login:name:' . $loginName),
            );
            $storedBefore = $this->storedCredential($rawCredentialId);
            self::assertSame(4, $storedBefore->getSignCount());
            self::assertNull($storedBefore->getLastUsedAt());

            $sessionResponse = $this->simulateRequest($this->request('GET', '/api/session'));
            $sessionBody = $this->jsonBody($sessionResponse);
            self::assertNull($sessionBody['user']);
            self::assertFalse($sessionBody['quickTagsEnabled']);

            $protectedWhilePending = $this->simulateRequest($this->request('GET', '/api/profile'));
            $this->assertEmptyError(HttpStatus::UNAUTHORIZED, $protectedWhilePending);

            $optionsResponse = $this->postJson('/api/login/webauthn/options', null);
            self::assertSame(HttpStatus::OK, $optionsResponse->getStatus());
            $optionsBody = $this->jsonBody($optionsResponse);
            self::assertTrue($optionsBody['twoFactorRequired']);
            self::assertSame(
                ['challenge', 'rpId', 'timeout', 'allowCredentials', 'userVerification'],
                array_keys($optionsBody['publicKey']),
            );
            $refreshedChallenge = $optionsBody['publicKey']['challenge'];
            self::assertNotSame($initialChallenge, $refreshedChallenge);
            self::assertSame($expectedDescriptors, $optionsBody['publicKey']['allowCredentials']);

            $assertion = $this->assertionPayload(
                $refreshedChallenge,
                $rawCredentialId,
                $algorithm,
                signCount: 5,
                flat: $flatPayload,
            );
            $assertionResponse = $this->postJson(
                '/api/login/webauthn',
                $assertion,
                bodyPresent: true,
            );
            self::assertSame(HttpStatus::OK, $assertionResponse->getStatus());
            self::assertSame(
                [
                    'user' => [
                        'id' => $userId,
                        'displayName' => $user->getDisplayName(),
                        'accessLevel' => AccessLevel::NOVICE->value,
                    ],
                    'theme' => $theme,
                ],
                $this->jsonBody($assertionResponse),
            );
            self::assertSame($userId, $this->sessionService->getUserData()?->id);
            self::assertNotSame($preSessionId, session_id());
            self::assertNotSame($preSessionToken, $this->sessionService->getCsrfToken());
            self::assertFalse($this->sessionService->getQuickTagsEnabled());
            self::assertNull($this->sessionService->getPendingWebAuthnLogin());
            self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge($userId));

            $storedAfter = $this->storedCredential($rawCredentialId);
            self::assertSame(5, $storedAfter->getSignCount());
            self::assertSame(
                '2026-12-30 10:00:00',
                $storedAfter->getLastUsedAt()?->format(DateTimeFormat::SQL),
            );
            self::assertNotNull($this->userService->findOneById($userId)?->getLastLoginDate());
            $succeeded = $this->auditEntries($userId, AuditActionType::LOGIN_SUCCEEDED);
            self::assertCount(1, $succeeded);
            self::assertStringContainsString('login_name=' . $loginName, $succeeded[0]['context']);
            self::assertStringContainsString('client=' . self::CLIENT_ADDRESS, $succeeded[0]['context']);
            self::assertSame(0, $this->rateLimitService->getCounter('login:name:' . $loginName));
            self::assertSame(
                HttpStatus::OK,
                $this->simulateRequest($this->request('GET', '/api/profile'))->getStatus(),
            );

            $replay = $this->postJson('/api/login/webauthn', $assertion, bodyPresent: true);
            $this->assertEmptyError(HttpStatus::UNAUTHORIZED, $replay);
        }
    }

    public function testPasswordOnlyUserKeepsNormalLoginWithoutPendingState(): void
    {
        $user = $this->createUser('password-only');
        $userId = IdTestUtils::requireId($user->getId());

        $response = $this->postLogin($user->getLoginName(), self::PASSWORD);

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = $this->jsonBody($response);
        self::assertSame(['user', 'theme'], array_keys($body));
        self::assertSame($userId, $body['user']['id']);
        self::assertNull($this->sessionService->getPendingWebAuthnLogin());
        self::assertSame($userId, $this->sessionService->getUserData()?->id);
        self::assertNotNull($this->userService->findOneById($userId)?->getLastLoginDate());
        self::assertCount(1, $this->auditEntries($userId, AuditActionType::LOGIN_SUCCEEDED));
    }

    public function testPasswordStepClearsExistingSessionIdentityAndLogoutClearsPendingLogin(): void
    {
        $previousUser = $this->createUser('previous-session');
        $keyedUser = $this->createUser('pending-logout');
        $keyedUserId = IdTestUtils::requireId($keyedUser->getId());
        $this->createCredential(
            $keyedUserId,
            'pending-logout-key',
            'ES256',
            signCount: 0,
        );
        $this->signIn($previousUser);
        $this->sessionService->setQuickTagsEnabled(true);

        $loginResponse = $this->postLogin($keyedUser->getLoginName(), self::PASSWORD);

        self::assertSame(HttpStatus::OK, $loginResponse->getStatus());
        self::assertNull($this->sessionService->getUserData());
        self::assertFalse($this->sessionService->getQuickTagsEnabled());
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());
        $sessionResponse = $this->jsonBody($this->simulateRequest($this->request('GET', '/api/session')));
        self::assertNull($sessionResponse['user']);
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->simulateRequest($this->request('GET', '/api/profile')),
        );

        $logoutResponse = $this->simulateRequest($this->request('POST', '/logout'));

        self::assertSame(HttpStatus::NO_CONTENT, $logoutResponse->getStatus());
        self::assertNull($this->sessionService->getUserData());
        self::assertNull($this->sessionService->getPendingWebAuthnLogin());
        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge($keyedUserId));
    }

    public function testOptionsRequirePendingStateRefreshAndExpireAfterFiveMinutes(): void
    {
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson('/api/login/webauthn/options', null),
        );

        $rawCredentialId = 'options-key';
        [$user] = $this->createKeyedUser('options', $rawCredentialId, 'ES256');
        $loginBody = $this->jsonBody($this->postLogin($user->getLoginName(), self::PASSWORD));
        $firstChallenge = $loginBody['publicKey']['challenge'];

        $second = $this->postJson('/api/login/webauthn/options', null);
        self::assertSame(HttpStatus::OK, $second->getStatus());
        $secondBody = $this->jsonBody($second);
        self::assertTrue($secondBody['twoFactorRequired']);
        $secondChallenge = $secondBody['publicKey']['challenge'];
        self::assertNotSame($firstChallenge, $secondChallenge);

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:04:00'));
        $third = $this->postJson('/api/login/webauthn/options', null);
        self::assertSame(HttpStatus::OK, $third->getStatus());
        $thirdChallenge = $this->jsonBody($third)['publicKey']['challenge'];
        self::assertNotSame($secondChallenge, $thirdChallenge);
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:09:01'));
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson('/api/login/webauthn/options', null),
        );
        self::assertNull($this->sessionService->getPendingWebAuthnLogin());
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson(
                '/api/login/webauthn',
                $this->assertionPayload($thirdChallenge, $rawCredentialId, 'ES256', 1),
                bodyPresent: true,
            ),
        );
    }

    public function testAssertionFailuresConsumeChallengeAuditAndRateLimitWithoutUpdatingCredentials(): void
    {
        $rawCredentialId = 'owner-key';
        [$owner] = $this->createKeyedUser('failure-owner', $rawCredentialId, 'ES256', signCount: 5);
        $ownerId = IdTestUtils::requireId($owner->getId());
        $foreignUser = $this->createUser('failure-foreign');
        $foreignUserId = IdTestUtils::requireId($foreignUser->getId());
        $foreignCredential = $this->createCredential(
            $foreignUserId,
            'foreign-key',
            'ES256',
            signCount: 0,
        );
        $loginName = $owner->getLoginName();

        $loginBody = $this->jsonBody($this->postLogin($loginName, self::PASSWORD));
        $challenge = $loginBody['publicKey']['challenge'];

        $tampered = $this->assertionPayload(
            $challenge,
            $rawCredentialId,
            'ES256',
            signCount: 6,
            signature: 'tampered-signature',
        );
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson('/api/login/webauthn', $tampered, bodyPresent: true),
        );
        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge($ownerId));
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());
        $this->assertFailureState($ownerId, $rawCredentialId, 5, 1, $loginName);

        $challenge = $this->refreshChallenge();
        $foreign = $this->assertionPayload(
            $challenge,
            'foreign-key',
            'ES256',
            signCount: 1,
        );
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson('/api/login/webauthn', $foreign, bodyPresent: true),
        );
        self::assertSame(0, $this->storedCredential('foreign-key')->getSignCount());
        $this->assertFailureState($ownerId, $rawCredentialId, 5, 2, $loginName);
        self::assertNotNull($foreignCredential->getId());

        $challenge = $this->refreshChallenge();
        $counterReplay = $this->assertionPayload(
            $challenge,
            $rawCredentialId,
            'ES256',
            signCount: 5,
        );
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson('/api/login/webauthn', $counterReplay, bodyPresent: true),
        );
        $this->assertFailureState($ownerId, $rawCredentialId, 5, 3, $loginName);

        $challenge = $this->refreshChallenge();
        $unknown = $this->assertionPayload($challenge, 'unknown-key', 'ES256', signCount: 1);
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson('/api/login/webauthn', $unknown, bodyPresent: true),
        );
        $this->assertFailureState($ownerId, $rawCredentialId, 5, 4, $loginName);
        foreach ($this->auditEntries($ownerId, AuditActionType::LOGIN_FAILED) as $entry) {
            self::assertStringNotContainsString(self::PASSWORD, $entry['context']);
            self::assertStringNotContainsString('signature', $entry['context']);
            self::assertStringNotContainsString('clientData', $entry['context']);
        }

        $challenge = $this->refreshChallenge();
        $success = $this->assertionPayload(
            $challenge,
            $rawCredentialId,
            'ES256',
            signCount: 6,
        );
        $response = $this->postJson('/api/login/webauthn', $success, bodyPresent: true);
        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(6, $this->storedCredential($rawCredentialId)->getSignCount());
        self::assertCount(1, $this->auditEntries($ownerId, AuditActionType::LOGIN_SUCCEEDED));
        self::assertSame(0, $this->rateLimitService->getCounter('login:name:' . $loginName));
        self::assertSame(
            4,
            $this->rateLimitService->getCounter('login:client:' . self::CLIENT_ADDRESS),
        );
    }

    public function testPasswordAndWebAuthnFailuresShareLoginRateLimitBucketsAndAuditContext(): void
    {
        $rawCredentialId = 'parity-key';
        [$user] = $this->createKeyedUser('parity', $rawCredentialId, 'ES256');
        $userId = IdTestUtils::requireId($user->getId());
        $loginName = $user->getLoginName();

        $wrongPassword = $this->postLogin($loginName, 'incorrect-password-456');
        self::assertSame(HttpStatus::UNAUTHORIZED, $wrongPassword->getStatus());
        self::assertSame(1, $this->rateLimitService->getCounter('login:name:' . $loginName));
        self::assertSame(1, $this->rateLimitService->getCounter('login:client:' . self::CLIENT_ADDRESS));

        $loginBody = $this->jsonBody($this->postLogin($loginName, self::PASSWORD));
        self::assertTrue($loginBody['twoFactorRequired']);
        self::assertSame(
            1,
            $this->rateLimitService->getCounter('login:name:' . $loginName),
            'the password step of a second-factor login must not reset counters',
        );
        self::assertSame(1, $this->rateLimitService->getCounter('login:client:' . self::CLIENT_ADDRESS));

        $challenge = $loginBody['publicKey']['challenge'];
        $tampered = $this->assertionPayload(
            $challenge,
            $rawCredentialId,
            'ES256',
            signCount: 1,
            signature: 'tampered-signature',
        );
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson('/api/login/webauthn', $tampered, bodyPresent: true),
        );
        self::assertSame(2, $this->rateLimitService->getCounter('login:name:' . $loginName));
        self::assertSame(2, $this->rateLimitService->getCounter('login:client:' . self::CLIENT_ADDRESS));

        $failures = $this->auditEntries($userId, AuditActionType::LOGIN_FAILED);
        self::assertCount(2, $failures);
        foreach ($failures as $failure) {
            self::assertSame(
                'login_name=' . $loginName . ';client=' . self::CLIENT_ADDRESS,
                $failure['context'],
            );
        }

        for ($attempt = 2; $attempt < RATE_LIMIT_LOGIN_MAX_FAILURES; $attempt++) {
            $challenge = $this->refreshChallenge();
            $this->assertEmptyError(
                HttpStatus::UNAUTHORIZED,
                $this->postJson(
                    '/api/login/webauthn',
                    $this->assertionPayload(
                        $challenge,
                        $rawCredentialId,
                        'ES256',
                        signCount: 1,
                        signature: 'tampered-signature',
                    ),
                    bodyPresent: true,
                ),
            );
        }
        self::assertSame(
            RATE_LIMIT_LOGIN_MAX_FAILURES,
            $this->rateLimitService->getCounter('login:name:' . $loginName),
        );
        self::assertSame(
            RATE_LIMIT_LOGIN_MAX_FAILURES,
            $this->rateLimitService->getCounter('login:client:' . self::CLIENT_ADDRESS),
        );

        $blockedPassword = $this->postLogin($loginName, self::PASSWORD);
        $this->assertEmptyError(HttpStatus::TOO_MANY_REQUESTS, $blockedPassword);
        $retryAfter = $blockedPassword->getHeaders()[HttpHeader::RETRY_AFTER->value] ?? null;
        self::assertIsString($retryAfter);
        self::assertGreaterThan(0, (int)$retryAfter);
        self::assertLessThanOrEqual(RATE_LIMIT_LOGIN_COOLDOWN_SECONDS, (int)$retryAfter);
        $limitedEntries = $this->auditEntries(null, AuditActionType::RATE_LIMITED);
        self::assertCount(1, $limitedEntries);
        self::assertSame(
            'login_name=' . $loginName . ';client=' . self::CLIENT_ADDRESS
            . ';limit=login;retry_after=' . $retryAfter,
            $limitedEntries[0]['context'],
        );
    }

    public function testRateLimitedAssertionReturns429WithRetryAfterAndAudit(): void
    {
        $rawCredentialId = 'rate-limit-key';
        [$user] = $this->createKeyedUser('rate-limit', $rawCredentialId, 'ES256');
        $userId = IdTestUtils::requireId($user->getId());
        $loginName = $user->getLoginName();
        $loginBody = $this->jsonBody($this->postLogin($loginName, self::PASSWORD));
        $challenge = $loginBody['publicKey']['challenge'];
        $invalid = $this->assertionPayload(
            $challenge,
            $rawCredentialId,
            'ES256',
            signCount: 1,
            signature: 'tampered-signature',
        );

        for ($attempt = 0; $attempt < RATE_LIMIT_LOGIN_MAX_FAILURES; $attempt++) {
            $this->assertEmptyError(
                HttpStatus::UNAUTHORIZED,
                $this->postJson('/api/login/webauthn', $invalid, bodyPresent: true),
            );
        }
        self::assertSame(
            RATE_LIMIT_LOGIN_MAX_FAILURES,
            $this->rateLimitService->getCounter('login:name:' . $loginName),
        );
        self::assertSame(
            RATE_LIMIT_LOGIN_MAX_FAILURES,
            $this->rateLimitService->getCounter('login:client:' . self::CLIENT_ADDRESS),
        );
        self::assertCount(
            RATE_LIMIT_LOGIN_MAX_FAILURES,
            $this->auditEntries($userId, AuditActionType::LOGIN_FAILED),
        );

        $challenge = $this->refreshChallenge();
        $valid = $this->assertionPayload($challenge, $rawCredentialId, 'ES256', signCount: 1);
        $blocked = $this->postJson('/api/login/webauthn', $valid, bodyPresent: true);

        $this->assertEmptyError(HttpStatus::TOO_MANY_REQUESTS, $blocked);
        $retryAfter = $blocked->getHeaders()[HttpHeader::RETRY_AFTER->value] ?? null;
        self::assertIsString($retryAfter);
        self::assertGreaterThan(0, (int)$retryAfter);
        self::assertLessThanOrEqual(RATE_LIMIT_LOGIN_COOLDOWN_SECONDS, (int)$retryAfter);
        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge($userId));
        self::assertNull($this->sessionService->getUserData());
        self::assertNull($this->userService->findOneById($userId)?->getLastLoginDate());
        self::assertSame(0, $this->storedCredential($rawCredentialId)->getSignCount());
        self::assertCount(
            RATE_LIMIT_LOGIN_MAX_FAILURES,
            $this->auditEntries($userId, AuditActionType::LOGIN_FAILED),
        );

        $limitedEntries = $this->auditEntries(null, AuditActionType::RATE_LIMITED);
        self::assertCount(1, $limitedEntries);
        self::assertSame(
            'login_name=' . $loginName . ';client=' . self::CLIENT_ADDRESS
            . ';limit=login;retry_after=' . $retryAfter,
            $limitedEntries[0]['context'],
        );
    }

    public function testDisabledAndDeletedUsersBetweenStepsReturn401AndClearPendingState(): void
    {
        $rawCredentialId = 'disabled-key';
        [$disabledUser] = $this->createKeyedUser(
            'disabled-before-assertion',
            $rawCredentialId,
            'ES256',
        );
        $disabledUserId = IdTestUtils::requireId($disabledUser->getId());
        $loginBody = $this->jsonBody($this->postLogin($disabledUser->getLoginName(), self::PASSWORD));
        $challenge = $loginBody['publicKey']['challenge'];
        $this->setUserState($disabledUser, 'disabled');
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson(
                '/api/login/webauthn',
                $this->assertionPayload($challenge, $rawCredentialId, 'ES256', signCount: 1),
                bodyPresent: true,
            ),
        );
        self::assertNull($this->sessionService->getPendingWebAuthnLogin());
        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge($disabledUserId));
        self::assertNull($this->sessionService->getUserData());
        self::assertSame(0, $this->storedCredential($rawCredentialId)->getSignCount());

        $this->resetSession();
        $optionsRawId = 'disabled-options-key';
        [$optionsUser] = $this->createKeyedUser(
            'disabled-before-options',
            $optionsRawId,
            'ES256',
        );
        $this->jsonBody($this->postLogin($optionsUser->getLoginName(), self::PASSWORD));
        $this->setUserState($optionsUser, 'disabled');
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson('/api/login/webauthn/options', null),
        );
        self::assertNull($this->sessionService->getPendingWebAuthnLogin());

        $this->resetSession();
        $deletedRawId = 'deleted-key';
        [$deletedUser] = $this->createKeyedUser('deleted', $deletedRawId, 'ES256');
        $deletedUserId = IdTestUtils::requireId($deletedUser->getId());
        $deletedLogin = $deletedUser->getLoginName();
        $deletedChallenge = $this->jsonBody(
            $this->postLogin($deletedLogin, self::PASSWORD),
        )['publicKey']['challenge'];
        self::assertTrue($this->userService->deleteById($deletedUserId));
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson(
                '/api/login/webauthn',
                $this->assertionPayload($deletedChallenge, $deletedRawId, 'ES256', signCount: 1),
                bodyPresent: true,
            ),
        );
        self::assertNull($this->sessionService->getPendingWebAuthnLogin());
        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge($deletedUserId));
        self::assertNull($this->userService->findOneById($deletedUserId));
        self::assertNull($this->sessionService->getUserData());
    }

    public function testLoginEndpointsEnforceSameOriginCsrfAndRejectApiKeyAuthentication(): void
    {
        $rawCredentialId = 'csrf-key';
        [$user] = $this->createKeyedUser('csrf', $rawCredentialId, 'ES256');
        $userId = IdTestUtils::requireId($user->getId());
        $loginName = $user->getLoginName();
        $loginBody = $this->jsonBody($this->postLogin($loginName, self::PASSWORD));
        $challenge = $loginBody['publicKey']['challenge'];
        $token = $this->sessionService->getPreSessionCsrfToken();

        $this->assertEmptyError(
            HttpStatus::FORBIDDEN,
            $this->postJson('/api/login/webauthn/options', null, withBrowserSignals: false),
        );
        $this->assertEmptyError(
            HttpStatus::FORBIDDEN,
            $this->postJson(
                '/api/login/webauthn',
                $this->assertionPayload($challenge, $rawCredentialId, 'ES256', 1),
                withBrowserSignals: false,
                bodyPresent: true,
            ),
        );
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());
        self::assertCount(0, $this->auditEntries($userId, AuditActionType::LOGIN_FAILED));

        foreach (['/api/login/webauthn/options', '/api/login/webauthn'] as $path) {
            $this->assertEmptyError(
                HttpStatus::FORBIDDEN,
                $this->postJson(
                    $path,
                    $path === '/api/login/webauthn/options' ? null : $this->assertionPayload(
                        $challenge,
                        $rawCredentialId,
                        'ES256',
                        1,
                    ),
                    headers: [
                        HttpHeader::ORIGIN->value => 'https://evil.example',
                        HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
                    ],
                    withBrowserSignals: false,
                    bodyPresent: $path !== '/api/login/webauthn/options',
                ),
            );
        }

        $optionsWithToken = $this->postJson(
            '/api/login/webauthn/options',
            null,
            headers: [HttpHeader::X_CSRF_TOKEN->value => $token],
            withBrowserSignals: false,
        );
        self::assertSame(HttpStatus::OK, $optionsWithToken->getStatus());
        $refreshedChallenge = $this->jsonBody($optionsWithToken)['publicKey']['challenge'];
        $success = $this->postJson(
            '/api/login/webauthn',
            $this->assertionPayload($refreshedChallenge, $rawCredentialId, 'ES256', 1),
            headers: [HttpHeader::X_CSRF_TOKEN->value => $token],
            withBrowserSignals: false,
            bodyPresent: true,
        );
        self::assertSame(HttpStatus::OK, $success->getStatus());
        self::assertSame($userId, $this->sessionService->getUserData()?->id);

        $this->resetSession();
        $apiKeyUser = $this->createUser('api-key-login');
        $apiKey = $this->apiKeyService->generateForUser(
            IdTestUtils::requireId($apiKeyUser->getId()),
        );
        $apiHeaders = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson('/api/login/webauthn/options', null, headers: $apiHeaders),
        );
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->postJson(
                '/api/login/webauthn',
                $this->assertionPayload($challenge, $rawCredentialId, 'ES256', 1),
                headers: $apiHeaders,
                bodyPresent: true,
            ),
        );
        self::assertNull($this->sessionService->getPendingWebAuthnLogin());
        self::assertNull($this->sessionService->getUserData());
    }

    public function testValidationRejectsMalformedAssertionsWithoutConsumingChallenge(): void
    {
        $rawCredentialId = 'validation-key';
        [$user] = $this->createKeyedUser('validation', $rawCredentialId, 'ES256');
        $userId = IdTestUtils::requireId($user->getId());
        $loginBody = $this->jsonBody($this->postLogin($user->getLoginName(), self::PASSWORD));
        $challenge = $loginBody['publicKey']['challenge'];
        $valid = $this->assertionPayload($challenge, $rawCredentialId, 'ES256', 1);

        $invalidPayloads = [
            null,
            [],
            ['type' => 'public-key'],
            [...$valid, 'type' => 'public-key-other'],
            [...$valid, 'extra' => true],
            [...$valid, 'rawId' => 'not base64url!'],
            [...$valid, 'response' => [
                ...$valid['response'],
                'signature' => 'not+base64url/',
            ]],
            [...$valid, 'response' => [
                ...$valid['response'],
                'clientDataJSON' => Base64Url::encode(str_repeat('c', 8193)),
            ]],
        ];
        foreach ($invalidPayloads as $payload) {
            $this->assertEmptyError(
                HttpStatus::BAD_REQUEST,
                $this->postJson(
                    '/api/login/webauthn',
                    $payload,
                    bodyPresent: $payload !== null,
                ),
            );
        }
        self::assertCount(0, $this->auditEntries($userId, AuditActionType::LOGIN_FAILED));
        self::assertSame(0, $this->rateLimitService->getCounter('login:name:' . $user->getLoginName()));
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());

        $success = $this->postJson('/api/login/webauthn', $valid, bodyPresent: true);
        self::assertSame(HttpStatus::OK, $success->getStatus());
        self::assertSame($userId, $this->sessionService->getUserData()?->id);
    }

    public function testFailedLoginTransactionRollsBackCredentialAndLoginState(): void
    {
        $rawCredentialId = 'rollback-key';
        [$user] = $this->createKeyedUser('rollback', $rawCredentialId, 'ES256');
        $userId = IdTestUtils::requireId($user->getId());
        $this->jsonBody($this->postLogin($user->getLoginName(), self::PASSWORD));
        $challenge = $this->refreshChallenge();

        $this->pdo->exec(
            "CREATE TRIGGER fail_login_audit BEFORE INSERT ON audit_log "
            . "BEGIN SELECT RAISE(ABORT, 'audit failure'); END",
        );
        try {
            $failed = $this->postJson(
                '/api/login/webauthn',
                $this->assertionPayload($challenge, $rawCredentialId, 'ES256', signCount: 1),
                bodyPresent: true,
            );
            $this->assertEmptyError(HttpStatus::INTERNAL_SERVER_ERROR, $failed);
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_login_audit');
        }

        $stored = $this->storedCredential($rawCredentialId);
        self::assertSame(0, $stored->getSignCount());
        self::assertNull($stored->getLastUsedAt());
        self::assertNull($this->userService->findOneById($userId)?->getLastLoginDate());
        self::assertSame([], $this->auditEntries($userId, AuditActionType::LOGIN_SUCCEEDED));
        self::assertNull($this->sessionService->getUserData());
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());

        $challenge = $this->refreshChallenge();
        $success = $this->postJson(
            '/api/login/webauthn',
            $this->assertionPayload($challenge, $rawCredentialId, 'ES256', signCount: 1),
            bodyPresent: true,
        );
        self::assertSame(HttpStatus::OK, $success->getStatus());
        self::assertSame(1, $this->storedCredential($rawCredentialId)->getSignCount());
        self::assertNotNull($this->userService->findOneById($userId)?->getLastLoginDate());
    }

    private function createUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'webauthn-login-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'WebAuthn Login ' . $suffix,
            password: $this->hashTestPassword(self::PASSWORD),
        );
    }

    /**
     * @return array{0: UserEntity, 1: WebAuthnCredentialEntity}
     */
    private function createKeyedUser(
        string $suffix,
        string $rawCredentialId,
        string $algorithm,
        int $signCount = 0,
        string $theme = 'light',
    ): array {
        $user = $this->createUser($suffix);
        $userId = IdTestUtils::requireId($user->getId());
        if ($theme !== 'light') {
            $this->userService->updateTheme($userId, $theme);
            $user = $this->userService->findOneById($userId) ?? $user;
        }
        $credential = $this->createCredential(
            $userId,
            $rawCredentialId,
            $algorithm,
            $signCount,
        );
        return [$user, $credential];
    }

    private function createCredential(
        int $userId,
        string $rawCredentialId,
        string $algorithm,
        int $signCount,
    ): WebAuthnCredentialEntity {
        return $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode($rawCredentialId),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url($algorithm),
            algorithm: $algorithm === 'ES256'
                ? WebAuthnCredentialEntity::ALGORITHM_ES256
                : WebAuthnCredentialEntity::ALGORITHM_RS256,
            signCount: $signCount,
            name: $algorithm . ' Login Key',
            transports: 'usb',
            createdAt: new DateTime('2026-12-30 09:00:00'),
        );
    }

    private function postLogin(
        string $loginName,
        string $password,
        ?string $clientAddress = self::CLIENT_ADDRESS,
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', port: self::PORT, path: '/login'),
            method: HttpMethod::POST,
            postParams: ['loginName' => $loginName, 'password' => $password],
            clientAddress: $clientAddress,
        ));
    }

    /** @param array<string, mixed>|null $body
     *  @param array<string, string> $headers
     */
    private function postJson(
        string $path,
        ?array $body,
        array $headers = [],
        ?string $clientAddress = self::CLIENT_ADDRESS,
        bool $withBrowserSignals = true,
        bool $bodyPresent = false,
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', port: self::PORT, path: $path),
            method: HttpMethod::POST,
            headers: $headers,
            postParams: $body,
            contentType: $body === null ? null : 'application/json',
            bodyPresent: $bodyPresent,
            clientAddress: $clientAddress,
        ), $withBrowserSignals);
    }

    private function request(string $method, string $path): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', port: self::PORT, path: $path),
            method: HttpMethod::from($method),
            clientAddress: self::CLIENT_ADDRESS,
        );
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

    private function setUserState(UserEntity $user, string $state): void
    {
        $stored = $this->userService->findOneById(IdTestUtils::requireId($user->getId()));
        self::assertNotNull($stored);
        $stored->setState($state);
        $this->userService->update($stored);
    }

    /** @return array<string, mixed> */
    private function assertionPayload(
        string $challenge,
        string $rawCredentialId,
        string $algorithm,
        int $signCount,
        bool $flat = false,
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
            $signature,
        );
        if ($flat) {
            return [
                'id' => $response->credentialId,
                'rawId' => $response->credentialId,
                'type' => 'public-key',
                'clientDataJSON' => $response->clientDataJson,
                'authenticatorData' => $response->authenticatorData,
                'signature' => $response->signature,
            ];
        }
        return [
            'id' => $response->credentialId,
            'rawId' => $response->credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $response->clientDataJson,
                'authenticatorData' => $response->authenticatorData,
                'signature' => $response->signature,
            ],
        ];
    }

    private function refreshChallenge(): string
    {
        $response = $this->postJson('/api/login/webauthn/options', null);
        self::assertSame(HttpStatus::OK, $response->getStatus());
        $challenge = $this->jsonBody($response)['publicKey']['challenge'];
        self::assertIsString($challenge);
        return $challenge;
    }

    private function storedCredential(string $rawCredentialId): WebAuthnCredentialEntity
    {
        $credential = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', Base64Url::encode($rawCredentialId)),
        );
        self::assertNotNull($credential);
        return $credential;
    }

    private function assertFailureState(
        int $userId,
        string $rawCredentialId,
        int $expectedSignCount,
        int $expectedFailureCount,
        string $loginName,
    ): void {
        $credential = $this->storedCredential($rawCredentialId);
        self::assertSame($expectedSignCount, $credential->getSignCount());
        self::assertNull($credential->getLastUsedAt());
        self::assertSame($rawCredentialId, Base64Url::decode($credential->getCredentialId()));
        self::assertNull($this->userService->findOneById($userId)?->getLastLoginDate());
        self::assertSame([], $this->auditEntries($userId, AuditActionType::LOGIN_SUCCEEDED));
        $failures = $this->auditEntries($userId, AuditActionType::LOGIN_FAILED);
        self::assertCount($expectedFailureCount, $failures);
        self::assertStringStartsWith(
            'login_name=' . $loginName . ';client=' . self::CLIENT_ADDRESS,
            $failures[0]['context'],
        );
        self::assertSame(
            $expectedFailureCount,
            $this->rateLimitService->getCounter('login:name:' . $loginName),
        );
        self::assertSame(
            $expectedFailureCount,
            $this->rateLimitService->getCounter('login:client:' . self::CLIENT_ADDRESS),
        );
    }

    /** @return array<string, mixed> */
    private function jsonBody(Response $response): array
    {
        $content = $response->getContent();
        self::assertIsString($content);
        $body = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        return $body;
    }

    private function assertEmptyError(HttpStatus $status, Response $response): void
    {
        self::assertSame($status, $response->getStatus());
        self::assertNull($response->getContent());
    }

    /**
     * @return list<array{id: int, actionType: int, context: string, time: string}>
     */
    private function auditEntries(?int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($userId, 100)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === $actionType->value,
            )
            |> array_values(...);
    }

    private function resetSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $_SESSION = [];
    }
}
