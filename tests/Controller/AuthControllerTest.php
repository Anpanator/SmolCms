<?php
declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\TestServices\ControllableClock;

class AuthControllerTest extends FunctionalTestCase
{
    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private Clock $clock;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private AuditLogQueryService $auditLogService;

    #[Autowire]
    private RateLimitService $rateLimitService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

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
        $this->controllableClock->setNow(new DateTime());
    }

    public function testPostAction_SuccessfulLogin(): void
    {
        $loginName = 'admin';
        $password = 'secure-password-123';

        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->hashTestPassword($password),
            displayName: 'Admin User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::FELLOW,
        );
        $this->userService->saveAsNew($user);

        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: [
                'loginName' => $loginName,
                'password' => $password
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::OK, $response->getStatus());
        $this->assertSame(HttpContentType::JSON->value, $response->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        $this->assertSame(
            [
                'user' => [
                    'id' => $user->getId(),
                    'displayName' => 'Admin User',
                    'accessLevel' => AccessLevel::FELLOW->value,
                ],
                'theme' => 'light',
            ],
            json_decode((string)$response->getContent(), true)
        );

        $sessionUserData = $this->sessionService->getUserData();
        $this->assertNotNull($sessionUserData);
        $this->assertSame($user->getId(), $sessionUserData->id);
        $this->assertSame($user->getDisplayName(), $sessionUserData->displayName);
        $this->assertSame($user->getAccessLevel(), $sessionUserData->accessLevel);
    }

    public function testPostAction_PublicLoginSucceedsWithAnExistingSession(): void
    {
        $loginName = 'already-authenticated-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Already Authenticated');
        $sessionUserData = $this->sessionService->getUserData();
        self::assertNotNull($sessionUserData);
        $previousSessionId = session_id();

        // End the helper's simulated request while retaining its session for the next request.
        session_write_close();
        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: [
                'loginName' => $loginName,
                'password' => 'secure-password-123',
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(HttpContentType::JSON->value, $response->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        self::assertNotSame($previousSessionId, session_id());
        self::assertSame(
            [
                'user' => [
                    'id' => $sessionUserData->id,
                    'displayName' => 'Already Authenticated',
                    'accessLevel' => AccessLevel::NOVICE->value,
                ],
                'theme' => 'light',
            ],
            json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR),
        );
    }

    public function testPostAction_RecordsSuccessfulLoginAndLastLoginDate(): void
    {
        $loginName = 'audit-login-success-' . bin2hex(random_bytes(4));
        $password = 'secure-password-123';
        $clientAddress = '203.0.113.10';
        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->hashTestPassword($password),
            displayName: 'Audit Login User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: ['loginName' => $loginName, 'password' => $password],
            clientAddress: $clientAddress,
        ));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $entries = $this->auditLogService->getRecentEntriesForUser($user->getId(), 5);
        $succeeded = $entries
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::LOGIN_SUCCEEDED->value)
            |> array_values(...);
        self::assertCount(1, $succeeded);
        self::assertStringContainsString('login_name=' . $loginName, $succeeded[0]['context']);
        self::assertStringContainsString('client=' . $clientAddress, $succeeded[0]['context']);
        self::assertStringNotContainsString($password, $succeeded[0]['context']);

        $reloaded = $this->userService->findOneById($user->getId());
        self::assertNotNull($reloaded);
        self::assertNotNull($reloaded->getLastLoginDate());
        self::assertGreaterThan(time() - 60, $reloaded->getLastLoginDate()->getTimestamp());
    }

    public function testPostAction_RecordsFailedLoginWithoutPassword(): void
    {
        $loginName = 'audit-login-failed-' . bin2hex(random_bytes(4));
        $password = 'secure-password-123';
        $wrongPassword = 'incorrect-password-456';
        $clientAddress = '198.51.100.20';
        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->hashTestPassword($password),
            displayName: 'Audit Failed Login User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: ['loginName' => $loginName, 'password' => $wrongPassword],
            clientAddress: $clientAddress,
        ));

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        $entries = $this->auditLogService->getRecentEntriesForUser($user->getId(), 5);
        self::assertCount(1, $entries);
        self::assertSame(AuditActionType::LOGIN_FAILED->value, $entries[0]['actionType']);
        self::assertStringContainsString('login_name=' . $loginName, $entries[0]['context']);
        self::assertStringContainsString('client=' . $clientAddress, $entries[0]['context']);
        self::assertStringNotContainsString($wrongPassword, $entries[0]['context']);

        $reloaded = $this->userService->findOneById($user->getId());
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getLastLoginDate());
    }

    public function testPostAction_RecordsFailedLoginForUnknownLoginName(): void
    {
        $loginName = 'audit-login-unknown-' . bin2hex(random_bytes(4));
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: ['loginName' => $loginName, 'password' => 'incorrect-password-456'],
            clientAddress: '192.0.2.30',
        ));

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        $matchingEntries = $this->auditLogService->getRecentEntriesForUser(null, 10)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === AuditActionType::LOGIN_FAILED->value
                    && str_contains($entry['context'], 'login_name=' . $loginName . ';'),
            )
            |> array_values(...);
        self::assertCount(1, $matchingEntries);
        self::assertStringContainsString('client=192.0.2.30', $matchingEntries[0]['context']);
    }

    public function testLogoutAction_RecordsLogout(): void
    {
        $loginName = 'audit-logout-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Audit Logout User');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
            clientAddress: '203.0.113.40',
        ));

        self::assertSame(HttpStatus::NO_CONTENT, $response->getStatus());
        $entries = $this->auditLogService->getRecentEntriesForUser($userId, 5);
        self::assertSame(AuditActionType::LOGOUT->value, $entries[0]['actionType']);
        self::assertStringContainsString('client=203.0.113.40', $entries[0]['context']);
    }

    public function testSessionPastAbsoluteLifetimeIsRejectedAndBecomesAnonymous(): void
    {
        $loginName = 'absolute-session-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Absolute Session User');
        self::assertNotNull($this->sessionService->getUserData());
        $this->controllableClock->setNow(new DateTime('+31 days'));

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertNull($body['user']);
        self::assertFalse($body['quickTagsEnabled']);
        self::assertIsString($body['csrfToken']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $body['csrfToken']);
        self::assertNull($this->sessionService->getUserData());
        self::assertSame(PHP_SESSION_ACTIVE, session_status());
    }

    public function testPostAction_BlocksRepeatedFailedLoginsForTheSameNameWithRetryAfterAndAuditEntry(): void
    {
        $loginName = 'rate-limited-login-' . bin2hex(random_bytes(4));
        $password = 'secure-password-123';
        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->hashTestPassword($password),
            displayName: 'Rate Limited Login',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);

        // Every failure uses a different client address, so only the per-name
        // bucket can reach the threshold and the per-client buckets stay low.
        for ($attempt = 0; $attempt < RATE_LIMIT_LOGIN_MAX_FAILURES; $attempt++) {
            $response = $this->login($loginName, 'incorrect-password-456', '203.0.113.' . (10 + $attempt));
            self::assertSame(
                HttpStatus::UNAUTHORIZED,
                $response->getStatus(),
                'a failed login up to the threshold must still be processed',
            );
        }

        $blocked = $this->login($loginName, $password, '203.0.113.20');
        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $blocked->getStatus());
        self::assertNull($blocked->getContent());
        $retryAfter = $blocked->getHeaders()[HttpHeader::RETRY_AFTER->value] ?? null;
        self::assertIsString($retryAfter);
        self::assertGreaterThan(0, (int)$retryAfter);
        self::assertLessThanOrEqual(RATE_LIMIT_LOGIN_COOLDOWN_SECONDS, (int)$retryAfter);

        $otherName = $this->login('another-login-name', $password, '203.0.113.20');
        self::assertSame(
            HttpStatus::UNAUTHORIZED,
            $otherName->getStatus(),
            'a blocked login name must not block another name from the same client',
        );

        $rateLimited = $this->rateLimitedLoginEntries();
        self::assertCount(1, $rateLimited);
        self::assertStringContainsString('login_name=' . $loginName, $rateLimited[0]['context']);
        self::assertStringContainsString('client=203.0.113.20', $rateLimited[0]['context']);
        self::assertStringContainsString('limit=login', $rateLimited[0]['context']);
        self::assertStringContainsString('retry_after=' . $retryAfter, $rateLimited[0]['context']);
    }

    public function testPostAction_BlocksARepeatedlyFailingClientAddressAcrossLoginNames(): void
    {
        $clientAddress = '198.18.' . random_int(0, 255) . '.' . random_int(1, 250);

        // Every failure uses a different login name, so only the per-client
        // bucket can reach the threshold and the per-name buckets stay low.
        for ($attempt = 0; $attempt < RATE_LIMIT_LOGIN_MAX_FAILURES; $attempt++) {
            $response = $this->login(
                'unknown-login-' . bin2hex(random_bytes(4)),
                'whatever-password',
                $clientAddress,
            );
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        }

        $blockedName = 'blocked-by-client-' . bin2hex(random_bytes(4));
        $blocked = $this->login($blockedName, 'whatever-password', $clientAddress);
        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $blocked->getStatus());
        self::assertNull($blocked->getContent());
        $retryAfter = $blocked->getHeaders()[HttpHeader::RETRY_AFTER->value] ?? null;
        self::assertIsString($retryAfter);
        self::assertGreaterThan(0, (int)$retryAfter);
        self::assertLessThanOrEqual(RATE_LIMIT_LOGIN_COOLDOWN_SECONDS, (int)$retryAfter);

        $otherClient = $this->login($blockedName, 'whatever-password', '198.19.100.1');
        self::assertSame(
            HttpStatus::UNAUTHORIZED,
            $otherClient->getStatus(),
            'one blocked client address must not block another client',
        );

        $rateLimited = $this->rateLimitedLoginEntries();
        self::assertCount(1, $rateLimited);
        self::assertStringContainsString('login_name=' . $blockedName, $rateLimited[0]['context']);
        self::assertStringContainsString('client=' . $clientAddress, $rateLimited[0]['context']);
    }

    public function testPostAction_SuccessfulLoginOnlyClearsTheLoginNameCounter(): void
    {
        $loginName = 'rate-limit-reset-' . bin2hex(random_bytes(4));
        $password = 'secure-password-123';
        $clientAddress = '198.51.100.' . random_int(10, 250);
        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->hashTestPassword($password),
            displayName: 'Rate Limit Reset',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);
        $nameKey = 'login:name:' . $loginName;
        $clientKey = 'login:client:' . $clientAddress;

        $failedForName = $this->login($loginName, 'wrong-password-123', $clientAddress);
        self::assertSame(HttpStatus::UNAUTHORIZED, $failedForName->getStatus());
        for ($attempt = 1; $attempt < RATE_LIMIT_LOGIN_MAX_FAILURES - 1; $attempt++) {
            $failedForOtherName = $this->login(
                'other-rate-limit-name-' . bin2hex(random_bytes(4)),
                'wrong-password-123',
                $clientAddress,
            );
            self::assertSame(HttpStatus::UNAUTHORIZED, $failedForOtherName->getStatus());
        }
        self::assertSame(1, $this->rateLimitService->getCounter($nameKey));
        self::assertSame(
            RATE_LIMIT_LOGIN_MAX_FAILURES - 1,
            $this->rateLimitService->getCounter($clientKey),
        );

        $login = $this->login($loginName, $password, $clientAddress);
        self::assertSame(HttpStatus::OK, $login->getStatus());

        self::assertSame(0, $this->rateLimitService->getCounter($nameKey));
        self::assertSame(
            RATE_LIMIT_LOGIN_MAX_FAILURES - 1,
            $this->rateLimitService->getCounter($clientKey),
            'a successful login must not clear the shared per-client counter',
        );

        // The failed attempts made before the successful login still count for
        // the client. The next failure escalates the block, and following
        // attempts from the same client are rejected.
        $failedAgain = $this->login(
            'another-rate-limit-name-' . bin2hex(random_bytes(4)),
            'wrong-password-123',
            $clientAddress,
        );
        self::assertSame(HttpStatus::UNAUTHORIZED, $failedAgain->getStatus());
        $blocked = $this->login(
            'blocked-after-success-' . bin2hex(random_bytes(4)),
            'wrong-password-123',
            $clientAddress,
        );
        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $blocked->getStatus());
    }

    public function testSessionCsrfTokenIsRequiredWithoutFetchMetadataAndAcceptedWhenPresent(): void
    {
        $this->loginUser('csrf-session-' . bin2hex(random_bytes(4)), 'CSRF Session User');
        $csrfToken = $this->sessionService->getCsrfToken();
        self::assertIsString($csrfToken);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $csrfToken);

        $blocked = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session/quick-tags'),
            method: HttpMethod::POST,
            postParams: ['enabled' => true],
        ), withBrowserSignals: false);
        self::assertSame(HttpStatus::FORBIDDEN, $blocked->getStatus());
        self::assertFalse($this->sessionService->getQuickTagsEnabled());

        $allowed = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session/quick-tags'),
            method: HttpMethod::POST,
            headers: [HttpHeader::X_CSRF_TOKEN->value => $csrfToken],
            postParams: ['enabled' => true],
        ), withBrowserSignals: false);
        self::assertSame(HttpStatus::OK, $allowed->getStatus());
        self::assertTrue($this->sessionService->getQuickTagsEnabled());

        $invalid = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session/quick-tags'),
            method: HttpMethod::POST,
            headers: [
                HttpHeader::SEC_FETCH_SITE->value => 'same-origin',
                HttpHeader::X_CSRF_TOKEN->value => 'wrong-token',
            ],
            postParams: ['enabled' => false],
        ), withBrowserSignals: false);
        self::assertSame(HttpStatus::FORBIDDEN, $invalid->getStatus());
        self::assertTrue($this->sessionService->getQuickTagsEnabled());
    }

    public function testPostAction_NoErrorOnEmptyPostParams(): void
    {
        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: null
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
        $this->assertNull($response->getContent());
    }

    public function testPostAction_RejectsWhitespaceOnlyLoginNameAsBadRequest(): void
    {
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: ['loginName' => '   ', 'password' => 'secure-password-123'],
            clientAddress: '203.0.113.5',
        ));

        self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testPostAction_UnauthorizedOnInvalidCredentials(): void
    {
        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: [
                'loginName' => 'wrong-user',
                'password' => 'wrong-password'
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::UNAUTHORIZED, $response->getStatus());
        $this->assertNull($response->getContent());
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testPostAction_UnauthorizedOnWrongPasswordWithoutAuthenticatedSession(): void
    {
        $loginName = 'wrong-password-user';
        $correctPassword = 'secure-password-123';

        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->hashTestPassword($correctPassword),
            displayName: 'Wrong Password User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);

        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: [
                'loginName' => $loginName,
                'password' => 'incorrect-password',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        $this->assertNull($response->getContent());
        $this->assertNull($this->sessionService->getUserData());
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testPostAction_MissingBrowserSignalsDoesNotReplaceTheVictimIdentity(): void
    {
        $this->loginUser('csrf-victim-' . bin2hex(random_bytes(4)), 'Victim User');
        $victim = $this->sessionService->getUserData();
        self::assertNotNull($victim);
        $attackerLogin = 'csrf-attacker-' . bin2hex(random_bytes(4));
        $attacker = new UserEntity(
            id: null,
            loginName: $attackerLogin,
            password: $this->hashTestPassword('secure-password-123'),
            displayName: 'Attacker User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($attacker);

        foreach ([[], [HttpHeader::REFERER->value => 'https://evil.example/form']] as $headers) {
            $response = $this->simulateRequest(new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
                method: HttpMethod::POST,
                headers: $headers,
                postParams: ['loginName' => $attackerLogin, 'password' => 'secure-password-123'],
            ), withBrowserSignals: false);

            self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
            self::assertNull($response->getContent());
            self::assertSame($victim->id, $this->sessionService->getUserData()?->id);
            self::assertSame('Victim User', $this->sessionService->getUserData()?->displayName);
        }
    }

    public function testPostAction_AnonymousLoginAcceptsPreSessionTokenWithoutBrowserSignals(): void
    {
        $loginName = 'csrf-pre-session-' . bin2hex(random_bytes(4));
        $attacker = new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->hashTestPassword('secure-password-123'),
            displayName: 'Pre Session Attacker',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($attacker);
        $token = $this->sessionService->getPreSessionCsrfToken();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);

        $request = static fn(array $headers): Request => new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            headers: $headers,
            postParams: ['loginName' => $loginName, 'password' => 'secure-password-123'],
        );
        $rejected = $this->simulateRequest($request([]), withBrowserSignals: false);
        self::assertSame(HttpStatus::FORBIDDEN, $rejected->getStatus());
        self::assertNull($this->sessionService->getUserData());

        $accepted = $this->simulateRequest(
            $request([HttpHeader::X_CSRF_TOKEN->value => $token]),
            withBrowserSignals: false,
        );
        self::assertSame(HttpStatus::OK, $accepted->getStatus());
        self::assertSame($attacker->getId(), $this->sessionService->getUserData()?->id);
        self::assertNotSame($token, $this->sessionService->getCsrfToken(),
            'login must rotate the pre-authentication token with the session ID');
    }

    public function testGetSessionAction_ReturnsNullUserWhenAnonymous(): void
    {
        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::OK, $response->getStatus());
        $this->assertSame(HttpContentType::JSON->value, $response->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        $this->assertNull($body['user']);
        $this->assertFalse($body['quickTagsEnabled']);
        $this->assertIsString($body['csrfToken']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $body['csrfToken']);
    }

    public function testGetSessionAction_ReturnsUserDataWhenLoggedIn(): void
    {
        $this->loginUser('session-user', 'Session User');
        $sessionUserData = $this->sessionService->getUserData();
        $this->assertNotNull($sessionUserData);

        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::OK, $response->getStatus());
        $this->assertSame(HttpContentType::JSON->value, $response->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        $this->assertSame(
            [
                'id' => $sessionUserData->id,
                'displayName' => 'Session User',
                'accessLevel' => AccessLevel::NOVICE->value,
            ],
            $body['user'],
        );
        $this->assertSame(false, $body['quickTagsEnabled']);
        $this->assertSame($this->sessionService->getCsrfToken(), $body['csrfToken']);
        $this->assertIsString($body['csrfToken']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $body['csrfToken']);
    }

    public function testQuickTagsToggleRequiresLoginPersistsWithinSessionAndResetsAfterLogout(): void
    {
        $anonymous = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session/quick-tags'),
            method: HttpMethod::POST,
            postParams: ['enabled' => true],
        ));
        self::assertSame(HttpStatus::UNAUTHORIZED, $anonymous->getStatus());

        $loginName = 'quick-tags-session-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Quick Tags User');
        self::assertFalse($this->sessionService->getQuickTagsEnabled());

        $enabled = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session/quick-tags'),
            method: HttpMethod::POST,
            postParams: ['enabled' => true],
        ));
        self::assertSame(HttpStatus::OK, $enabled->getStatus());
        self::assertSame(
            ['quickTagsEnabled' => true],
            json_decode((string)$enabled->getContent(), true, JSON_THROW_ON_ERROR),
        );

        $session = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));
        self::assertSame(true, json_decode((string)$session->getContent(), true, JSON_THROW_ON_ERROR)['quickTagsEnabled']);
        self::assertTrue($this->sessionService->getQuickTagsEnabled());

        $disabled = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session/quick-tags'),
            method: HttpMethod::POST,
            postParams: ['enabled' => false],
        ));
        self::assertSame(
            ['quickTagsEnabled' => false],
            json_decode((string)$disabled->getContent(), true, JSON_THROW_ON_ERROR),
        );

        $enabledAgain = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session/quick-tags'),
            method: HttpMethod::POST,
            postParams: ['enabled' => true],
        ));
        self::assertSame(HttpStatus::OK, $enabledAgain->getStatus());
        $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
        ));
        self::assertFalse($this->sessionService->getQuickTagsEnabled());

        $this->loginUser($loginName, 'Quick Tags User');
        $newSession = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));
        self::assertSame(false, json_decode((string)$newSession->getContent(), true, JSON_THROW_ON_ERROR)['quickTagsEnabled']);
    }

    public function testQuickTagsToggleRejectsMissingOrNonBooleanEnabledValue(): void
    {
        $this->loginUser('quick-tags-invalid-' . bin2hex(random_bytes(4)), 'Quick Tags Invalid');

        foreach ([null, ['enabled' => null], ['enabled' => 'true'], ['enabled' => 1]] as $params) {
            $response = $this->simulateRequest(new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/api/session/quick-tags'),
                method: HttpMethod::POST,
                postParams: $params,
            ));
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
        }
    }

    public function testLogoutAction_RollsBackSessionDeleteAndAuditWhenAuditWriteFails(): void
    {
        $loginName = 'audit-logout-rollback-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Logout Rollback User');
        $userId = $this->sessionService->getUserData()?->id;
        $sessionId = session_id();
        self::assertNotNull($userId);
        self::assertNotSame('', $sessionId);
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sessionId,
            created: new DateTime(),
            data: 'logout-rollback-session',
        ));
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );

        try {
            $response = $this->simulateRequest(new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
                method: HttpMethod::POST,
                clientAddress: '203.0.113.41',
            ));
            self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertNotNull(
            $this->sessionEntityService->findOneBySessionId($sessionId),
            'A failed logout must leave the server-side session row intact.',
        );
        self::assertSame($userId, $this->sessionService->getUserData()?->id);
        self::assertSame(
            [],
            $this->auditLogService->getRecentEntriesForUser($userId, 10)
                |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::LOGOUT->value)
                |> array_values(...),
        );
    }

    public function testLogoutAction_ReturnsNoContentAndDestroysSession(): void
    {
        $this->loginUser('logout-test-user', 'Admin User');
        $this->assertNotNull($this->sessionService->getUserData());

        $logoutRequest = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
            postParams: null
        );

        $response = $this->simulateRequest($logoutRequest);

        $this->assertEquals(HttpStatus::NO_CONTENT, $response->getStatus());
        $this->assertNull($response->getContent());
        $this->assertNull($this->sessionService->getUserData());
    }

    public function testLogoutAction_ReturnsNoContentWithoutActiveSession(): void
    {
        $logoutRequest = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
        );

        $response = $this->simulateRequest($logoutRequest);

        $this->assertSame(HttpStatus::NO_CONTENT, $response->getStatus());
        $this->assertNull($response->getContent());
        $this->assertNull($this->sessionService->getUserData());
    }

    public function testLogoutAction_SucceedsWithAStaleTokenFromTheSameOrigin(): void
    {
        $loginName = 'stale-token-logout-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Stale Token User');
        $this->assertNotNull($this->sessionService->getUserData());

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
            headers: [
                HttpHeader::SEC_FETCH_SITE->value => 'same-origin',
                HttpHeader::X_CSRF_TOKEN->value => 'token-from-an-older-page',
            ],
        ));

        self::assertSame(HttpStatus::NO_CONTENT, $response->getStatus());
        self::assertNull($this->sessionService->getUserData());
    }

    public function testPostAction_AllowsReloginWithAStaleTokenFromTheSameOrigin(): void
    {
        $loginName = 'stale-token-login-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Stale Login User');

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: [
                'loginName' => $loginName,
                'password' => 'secure-password-123',
            ],
            headers: [
                HttpHeader::SEC_FETCH_SITE->value => 'same-origin',
                HttpHeader::X_CSRF_TOKEN->value => 'token-from-an-older-page',
            ],
        ));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertNotNull($this->sessionService->getUserData());
    }

    public function testGetSessionAction_DropsASessionWhoseUserWasDisabled(): void
    {
        $loginName = 'disabled-session-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Disabled Session User');
        $user = $this->userService->findOneByLoginName($loginName);
        self::assertNotNull($user);

        $user->setState('disabled');
        $this->userService->update($user);

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertNull($body['user']);
        self::assertSame(false, $body['quickTagsEnabled']);
        self::assertNull($this->sessionService->getUserData());
    }

    public function testLogoutAction_DropsASessionWhoseUserWasDisabled(): void
    {
        $loginName = 'disabled-logout-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Disabled Logout User');
        $user = $this->userService->findOneByLoginName($loginName);
        self::assertNotNull($user);

        $user->setState('disabled');
        $this->userService->update($user);

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
            headers: [HttpHeader::SEC_FETCH_SITE->value => 'same-origin'],
        ));

        self::assertSame(HttpStatus::NO_CONTENT, $response->getStatus());
        self::assertNull($this->sessionService->getUserData());
    }

    public function testPostAction_ReplacesASessionWhoseUserWasDisabled(): void
    {
        $disabledLogin = 'disabled-replaced-' . bin2hex(random_bytes(4));
        $this->loginUser($disabledLogin, 'Disabled Replaced User');
        $disabledUser = $this->userService->findOneByLoginName($disabledLogin);
        self::assertNotNull($disabledUser);

        $disabledUser->setState('disabled');
        $this->userService->update($disabledUser);

        $replacementLogin = 'replacement-login-' . bin2hex(random_bytes(4));
        $replacement = new UserEntity(
            id: null,
            loginName: $replacementLogin,
            password: $this->hashTestPassword('secure-password-123'),
            displayName: 'Replacement User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($replacement);

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: [
                'loginName' => $replacementLogin,
                'password' => 'secure-password-123',
            ],
            headers: [HttpHeader::SEC_FETCH_SITE->value => 'same-origin'],
        ));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame($replacement->getId(), $this->sessionService->getUserData()?->id);
    }

    public function testPostAction_RejectsDisabledUserWithInvalidCredentialsResponse(): void
    {
        $loginName = 'disabled-login-' . bin2hex(random_bytes(4));
        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->hashTestPassword('secure-password-123'),
            displayName: 'Disabled Login User',
            state: 'disabled',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: [
                'loginName' => $loginName,
                'password' => 'secure-password-123',
            ],
        ));

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        self::assertNull($this->sessionService->getUserData());
    }

    public function testCrossOriginPostIsForbiddenBeforeControllerValidation(): void
    {
        $fetchMetadataResponse = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
            headers: [HttpHeader::SEC_FETCH_SITE->value => 'cross-site'],
        ));
        self::assertSame(HttpStatus::FORBIDDEN, $fetchMetadataResponse->getStatus());

        $originResponse = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
            headers: [HttpHeader::ORIGIN->value => 'https://evil.example'],
        ));
        self::assertSame(HttpStatus::FORBIDDEN, $originResponse->getStatus());
    }

    private function login(string $loginName, string $password, ?string $clientAddress = null): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: ['loginName' => $loginName, 'password' => $password],
            clientAddress: $clientAddress,
        ));
    }

    /** @return list<array{id: int, actionType: int, context: string, time: string}> */
    private function rateLimitedLoginEntries(): array
    {
        return $this->auditLogService->getRecentEntriesForUser(null, 20)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::RATE_LIMITED->value)
            |> array_values(...);
    }
}
