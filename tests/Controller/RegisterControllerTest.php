<?php
declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\TestLogFiles;

class RegisterControllerTest extends FunctionalTestCase
{
    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private AuditLogQueryService $auditLogService;

    private Url $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = new Url(
            protocol: 'https',
            host: 'localhost',
            path: '/register'
        );
    }

    public function testPostAction_SuccessfulRegistration(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => 'Test User',
                'loginName' => 'testuser',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::CREATED, $response->getStatus());
        $this->assertSame(HttpContentType::JSON->value, $response->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        $this->assertSame(['created' => true], json_decode((string)$response->getContent(), true));

        $savedUser = $this->userService->findOneByLoginName('testuser');
        $this->assertNotNull($savedUser);
        $this->assertSame('Test User', $savedUser->getDisplayName());
        $this->assertSame('testuser', $savedUser->getLoginName());
        $this->assertSame(
            ['rating: hardcore', 'ai generated'],
            $this->userService->getBlacklistedTags($savedUser->getId()),
            'new users should start with the default blacklisted tags',
        );

        $registrationEntries = $this->auditLogService->getRecentEntriesForUser(null, 10)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::USER_REGISTERED->value)
            |> array_values(...);
        $this->assertCount(1, $registrationEntries);
        $this->assertSame(
            sprintf('target_user_id=%d;login_name=testuser', $savedUser->getId()),
            $registrationEntries[0]['context'],
        );
    }

    public function testPostAction_RequiresPreSessionTokenWithoutBrowserSignals(): void
    {
        $loginName = 'csrf-register-' . bin2hex(random_bytes(4));
        $token = $this->sessionService->getPreSessionCsrfToken();
        $request = static fn(array $headers): Request => new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/register'),
            method: HttpMethod::POST,
            headers: $headers,
            postParams: [
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => 'CSRF Register User',
                'loginName' => $loginName,
            ],
        );

        $rejected = $this->simulateRequest($request([]), withBrowserSignals: false);
        self::assertSame(HttpStatus::FORBIDDEN, $rejected->getStatus());
        self::assertNull($this->userService->findOneByLoginName($loginName));

        $accepted = $this->simulateRequest(
            $request([HttpHeader::X_CSRF_TOKEN->value => $token]),
            withBrowserSignals: false,
        );
        self::assertSame(HttpStatus::CREATED, $accepted->getStatus());
        self::assertNotNull($this->userService->findOneByLoginName($loginName));
    }

    public function testPostAction_PublicRegistrationSucceedsForLoggedInUser(): void
    {
        $this->loginUser('register-session-user-' . bin2hex(random_bytes(4)), 'Existing Session User');
        $loginName = 'registered-while-logged-in-' . bin2hex(random_bytes(4));
        $displayName = 'Registered While Logged In';
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => $displayName,
                'loginName' => $loginName,
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        self::assertSame(HttpContentType::JSON->value, $response->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        self::assertSame(
            ['created' => true],
            json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR),
        );
        $savedUser = $this->userService->findOneByLoginName($loginName);
        self::assertNotNull($savedUser);
        self::assertSame($displayName, $savedUser->getDisplayName());
    }

    public function testPostAction_PasswordMismatch(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'password' => 'long-enough-password',
                'passwordRepeat' => 'different-password',
                'displayName' => 'Test User',
                'loginName' => 'testuser',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
        $this->assertNull($response->getContent());
    }

    public function testPostAction_DuplicateLoginName(): void
    {
        $existingUser = new UserEntity(
            id: null,
            loginName: 'duplicate-user',
            password: 'some-hashed-password',
            displayName: 'Existing User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($existingUser);

        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => 'Test User',
                'loginName' => 'duplicate-user',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::CONFLICT, $response->getStatus());
    }

    public function testPostAction_NullPostParams(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: null
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    public function testPostAction_ShortPassword(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'password' => 'short',
                'passwordRepeat' => 'short',
                'displayName' => 'Test User',
                'loginName' => 'testuser',
            ]
        );

        $response = $this->simulateRequest($request);

        $this->assertEquals(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    public function testPostAction_IgnoresTheRemovedEmailField(): void
    {
        $loginName = 'removed-email-' . bin2hex(random_bytes(4));
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'email' => 'not-an-email-anymore',
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => 'Removed Email User',
                'loginName' => $loginName,
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        self::assertNotNull($this->userService->findOneByLoginName($loginName));
    }

    public function testPostAction_ReturnsTooManyRequestsAndAuditEntryAfterTheClientLimitIsExceeded(): void
    {
        $clientAddress = '192.0.2.' . random_int(10, 250);
        $loginName = 'taken-login-' . bin2hex(random_bytes(4));
        $this->userService->saveAsNew(new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->hashTestPassword('long-enough-password'),
            displayName: 'Existing Register User',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        ));

        // A duplicate login name passes request validation, so every request
        // reaches the controller and is counted against the client limit.
        $register = fn(string $address): Response => $this->simulateRequest(new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'password' => 'long-enough-password',
                'passwordRepeat' => 'long-enough-password',
                'displayName' => 'Rate Limited Register',
                'loginName' => $loginName,
            ],
            clientAddress: $address,
        ));

        for ($attempt = 0; $attempt < RATE_LIMIT_REGISTER_MAX_ATTEMPTS; $attempt++) {
            self::assertSame(
                HttpStatus::CONFLICT,
                $register($clientAddress)->getStatus(),
                'requests up to the threshold must reach the controller',
            );
        }

        $response = $register($clientAddress);

        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $response->getStatus());
        self::assertNull($response->getContent());
        $retryAfter = $response->getHeaders()[HttpHeader::RETRY_AFTER->value] ?? null;
        self::assertIsString($retryAfter);
        self::assertGreaterThan(0, (int)$retryAfter);
        self::assertLessThanOrEqual(RATE_LIMIT_REGISTER_COOLDOWN_SECONDS, (int)$retryAfter);

        self::assertSame(
            HttpStatus::CONFLICT,
            $register('198.51.100.77')->getStatus(),
            'another client address must keep its own registration bucket',
        );

        $entries = $this->auditLogService->getRecentEntriesForUser(null, 10)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::RATE_LIMITED->value)
            |> array_values(...);
        self::assertCount(1, $entries);
        self::assertStringContainsString('endpoint=register', $entries[0]['context']);
        self::assertStringContainsString('client=' . $clientAddress, $entries[0]['context']);
        self::assertStringContainsString('retry_after=' . $retryAfter, $entries[0]['context']);
    }

    public function testPostAction_RejectsPasswordRepeatOverByteLimit(): void
    {
        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'password' => str_repeat('a', 72),
                'passwordRepeat' => str_repeat('ä', 40),
                'displayName' => 'Test User',
                'loginName' => 'byte-limit-repeat-' . bin2hex(random_bytes(4)),
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    public function testPostAction_Rejects72CharacterMultibytePasswordOverByteLimit(): void
    {
        $multibytePassword = str_repeat('ä', 72);
        self::assertSame(144, strlen($multibytePassword));

        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'password' => $multibytePassword,
                'passwordRepeat' => $multibytePassword,
                'displayName' => 'Test User',
                'loginName' => 'multibyte-limit-' . bin2hex(random_bytes(4)),
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
    }

    public function testPostAction_RejectsNulBytePasswordsFromJsonAndUrlEncodedRequestsWithoutCreatingUserOrErrorLog(): void
    {
        $loginName = 'nul-password-' . bin2hex(random_bytes(4));
        $jsonBody = json_encode([
            'password' => "abcdefghi\0",
            'passwordRepeat' => "abcdefghi\0",
            'displayName' => 'NUL Password User',
            'loginName' => $loginName,
        ], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('\\u0000', $jsonBody);
        $jsonPayload = json_decode($jsonBody, true, 512, JSON_THROW_ON_ERROR);

        $formBody = http_build_query([
            'password' => "abcdefghi\0",
            'passwordRepeat' => "abcdefghi\0",
            'displayName' => 'NUL Password User',
            'loginName' => $loginName,
        ]);
        self::assertStringContainsString('abcdefghi%00', $formBody);
        $formPayload = [];
        parse_str($formBody, $formPayload);

        foreach ([
            'json' => [$jsonPayload, 'application/json'],
            'url-encoded form' => [$formPayload, 'application/x-www-form-urlencoded'],
        ] as $encoding => [$postParams, $contentType]) {
            $response = $this->simulateRequest(new Request(
                url: $this->url,
                method: HttpMethod::POST,
                postParams: $postParams,
                contentType: $contentType,
                bodyPresent: true,
            ));

            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $encoding);
            self::assertNull($this->userService->findOneByLoginName($loginName), $encoding);
        }

        self::assertSame('', file_get_contents(TestLogFiles::getErrorLogFilePath()));
        $infoLog = file_get_contents(TestLogFiles::getInfoLogFilePath());
        self::assertIsString($infoLog);
        self::assertStringNotContainsString('[ERROR]', $infoLog);
        self::assertStringNotContainsString('HTTP 500', $infoLog);
        self::assertStringContainsString('HTTP 400', $infoLog);
    }

    public function testPostAction_AcceptsMultibytePasswordAtByteLimit(): void
    {
        $multibytePassword = str_repeat('ä', 36);
        self::assertSame(72, strlen($multibytePassword));

        $request = new Request(
            url: $this->url,
            method: HttpMethod::POST,
            postParams: [
                'password' => $multibytePassword,
                'passwordRepeat' => $multibytePassword,
                'displayName' => 'Test User',
                'loginName' => 'multibyte-at-limit-' . bin2hex(random_bytes(4)),
            ],
        );

        $response = $this->simulateRequest($request);

        self::assertSame(HttpStatus::CREATED, $response->getStatus());
    }
}
