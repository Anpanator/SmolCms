<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AuditActionType;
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
use SmolCms\Service\DB\UserService;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\TestLogFiles;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\UserFixtureTrait;
use SmolCms\TestUtils\WebAuthnCredentialFixtureTrait;
use SmolCms\TestUtils\WebAuthnTestUtils;

class ProfilePasswordControllerTest extends FunctionalTestCase
{
    use UserFixtureTrait;
    use WebAuthnCredentialFixtureTrait;

    private const string OLD_PASSWORD = 'secure-password-123';
    private const string NEW_PASSWORD = 'new-secure-password-456';
    private const int PORT = 8443;
    private const string CLIENT_ADDRESS = '203.0.113.80';

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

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

    public function testPasswordChangeRouteIsSessionOnlySameOriginCsrfProtectedAndRequiresConfirmation(): void
    {
        $user = $this->createUser('session-only');
        $userId = IdTestUtils::requireId($user->getId());
        $apiKey = $this->apiKeyService->generateForUser($userId);
        $body = ['newPassword' => self::NEW_PASSWORD, 'newPasswordRepeat' => self::NEW_PASSWORD];

        $this->resetSession();
        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->dispatch(HttpMethod::POST, '/api/profile/password', $body),
        );

        $apiKeyOnly = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/password',
            $body,
            [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey],
        );
        $this->assertEmptyError(HttpStatus::UNAUTHORIZED, $apiKeyOnly);

        $this->signIn($user);
        $csrfToken = $this->sessionService->getCsrfToken();
        self::assertIsString($csrfToken);

        $this->assertEmptyError(
            HttpStatus::FORBIDDEN,
            $this->dispatch(HttpMethod::POST, '/api/profile/password', $body, withBrowserSignals: false),
        );
        $this->assertEmptyError(
            HttpStatus::FORBIDDEN,
            $this->dispatch(
                HttpMethod::POST,
                '/api/profile/password',
                $body,
                [
                    HttpHeader::ORIGIN->value => 'https://evil.example',
                    HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
                ],
                withBrowserSignals: false,
            ),
        );

        $withToken = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/password',
            $body,
            [HttpHeader::X_CSRF_TOKEN->value => $csrfToken],
            withBrowserSignals: false,
        );
        $this->assertEmptyError(HttpStatus::PRECONDITION_REQUIRED, $withToken);
        $stored = $this->userService->findOneById($userId);
        self::assertNotNull($stored);
        self::assertTrue(password_verify(self::OLD_PASSWORD, $stored->getPassword()));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));
    }

    public function testChangePasswordRequiresFreshConfirmationConsumesItKeepsSessionAndChangesPassword(): void
    {
        $user = $this->createUser('success');
        $userId = IdTestUtils::requireId($user->getId());
        $body = ['newPassword' => self::NEW_PASSWORD, 'newPasswordRepeat' => self::NEW_PASSWORD];
        $this->signIn($user);
        $sessionUser = $this->sessionService->getUserData();
        self::assertNotNull($sessionUser);
        $sessionId = session_id();

        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/password', $body),
        );
        $unchanged = $this->userService->findOneById($userId);
        self::assertNotNull($unchanged);
        self::assertTrue(password_verify(self::OLD_PASSWORD, $unchanged->getPassword()));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));

        $other = $this->createUser('success-other');
        $otherId = IdTestUtils::requireId($other->getId());
        $this->sessionService->setWebAuthnReauthConfirmation($otherId);
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/password', $body),
        );
        $wrongUser = $this->userService->findOneById($userId);
        self::assertNotNull($wrongUser);
        self::assertTrue(password_verify(self::OLD_PASSWORD, $wrongUser->getPassword()));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));

        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:05:00'));
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/password', $body),
        );
        $expired = $this->userService->findOneById($userId);
        self::assertNotNull($expired);
        self::assertTrue(password_verify(self::OLD_PASSWORD, $expired->getPassword()));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));

        $reauthOptions = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/reauth/options', []));
        self::assertSame(['secondFactorRequired' => false], $reauthOptions);
        $reauth = $this->dispatch(
            HttpMethod::POST,
            '/api/reauth',
            ['password' => self::OLD_PASSWORD],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));

        $success = $this->dispatch(HttpMethod::POST, '/api/profile/password', $body);
        self::assertSame(HttpStatus::NO_CONTENT, $success->getStatus());
        self::assertNull($success->getContent());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertSame($sessionUser, $this->sessionService->getUserData());
        self::assertSame($sessionId, session_id());
        $session = $this->dispatch(HttpMethod::GET, '/api/session');
        self::assertSame(HttpStatus::OK, $session->getStatus());
        self::assertSame($userId, $this->jsonBody($session)['user']['id']);

        $changed = $this->userService->findOneById($userId);
        self::assertNotNull($changed);
        self::assertFalse(password_verify(self::OLD_PASSWORD, $changed->getPassword()));
        self::assertTrue(password_verify(self::NEW_PASSWORD, $changed->getPassword()));
        $entries = $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED);
        self::assertCount(1, $entries);
        self::assertSame(sprintf('target_user_id=%d', $userId), $entries[0]['context']);
        self::assertStringNotContainsString(self::OLD_PASSWORD, $entries[0]['context']);
        self::assertStringNotContainsString(self::NEW_PASSWORD, $entries[0]['context']);
        foreach ([
            TestLogFiles::getInfoLogFilePath(),
            TestLogFiles::getErrorLogFilePath(),
        ] as $logPath) {
            $log = file_get_contents($logPath);
            self::assertIsString($log);
            self::assertStringNotContainsString(self::OLD_PASSWORD, $log);
            self::assertStringNotContainsString(self::NEW_PASSWORD, $log);
        }

        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/password', $body),
        );
        self::assertCount(1, $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));

        $this->resetSession();
        $oldLogin = $this->dispatch(
            HttpMethod::POST,
            '/login',
            ['loginName' => $user->getLoginName(), 'password' => self::OLD_PASSWORD],
        );
        $this->assertEmptyError(HttpStatus::UNAUTHORIZED, $oldLogin);
        $newLogin = $this->dispatch(
            HttpMethod::POST,
            '/login',
            ['loginName' => $user->getLoginName(), 'password' => self::NEW_PASSWORD],
        );
        self::assertSame(HttpStatus::OK, $newLogin->getStatus());
        self::assertSame($userId, $this->jsonBody($newLogin)['user']['id']);
    }

    public function testTwoFactorUserMustCompleteAssertionDuringReauthBeforePasswordChange(): void
    {
        $rawCredentialId = 'password-change-key';
        [$user, $credential] = $this->createUserWithKey($rawCredentialId);
        $userId = IdTestUtils::requireId($user->getId());
        $credentialId = Base64Url::encode($rawCredentialId);
        $body = ['newPassword' => self::NEW_PASSWORD, 'newPasswordRepeat' => self::NEW_PASSWORD];
        $this->signIn($user);

        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/password', $body),
        );
        $passwordOnly = $this->dispatch(
            HttpMethod::POST,
            '/api/reauth',
            ['password' => self::OLD_PASSWORD],
        );
        $this->assertEmptyError(HttpStatus::FORBIDDEN, $passwordOnly);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/password', $body),
        );
        $unchanged = $this->userService->findOneById($userId);
        self::assertNotNull($unchanged);
        self::assertTrue(password_verify(self::OLD_PASSWORD, $unchanged->getPassword()));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));

        $options = $this->dispatch(HttpMethod::POST, '/api/reauth/options', []);
        self::assertSame(HttpStatus::OK, $options->getStatus());
        $optionsBody = $this->jsonBody($options);
        self::assertTrue($optionsBody['secondFactorRequired']);
        $assertion = $this->assertionPayload(
            $optionsBody['publicKey']['challenge'],
            $rawCredentialId,
            'ES256',
            signCount: 1,
        );
        $reauth = $this->dispatch(
            HttpMethod::POST,
            '/api/reauth',
            ['password' => self::OLD_PASSWORD, 'credential' => $assertion],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));

        $success = $this->dispatch(HttpMethod::POST, '/api/profile/password', $body);
        self::assertSame(HttpStatus::NO_CONTENT, $success->getStatus());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        $changed = $this->userService->findOneById($userId);
        self::assertNotNull($changed);
        self::assertFalse(password_verify(self::OLD_PASSWORD, $changed->getPassword()));
        self::assertTrue(password_verify(self::NEW_PASSWORD, $changed->getPassword()));
        self::assertCount(1, $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));
        $storedCredential = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential->getCredentialId()),
        );
        self::assertNotNull($storedCredential);
        self::assertSame(1, $storedCredential->getSignCount());

        $this->resetSession();
        $oldLogin = $this->dispatch(
            HttpMethod::POST,
            '/login',
            ['loginName' => $user->getLoginName(), 'password' => self::OLD_PASSWORD],
        );
        $this->assertEmptyError(HttpStatus::UNAUTHORIZED, $oldLogin);
        $newLogin = $this->dispatch(
            HttpMethod::POST,
            '/login',
            ['loginName' => $user->getLoginName(), 'password' => self::NEW_PASSWORD],
        );
        self::assertSame(HttpStatus::OK, $newLogin->getStatus());
        $loginBody = $this->jsonBody($newLogin);
        self::assertTrue($loginBody['twoFactorRequired']);
        self::assertSame($credentialId, $loginBody['publicKey']['allowCredentials'][0]['id']);
    }

    public function testPasswordChangeValidationRejectsMalformedAndMismatchedPasswordsWithoutMutation(): void
    {
        $user = $this->createUser('validation');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $this->sessionService->setWebAuthnReauthConfirmation($userId);

        $invalidBodies = [
            [],
            ['newPassword' => self::NEW_PASSWORD],
            ['newPasswordRepeat' => self::NEW_PASSWORD],
            ['newPassword' => null, 'newPasswordRepeat' => null],
            ['newPassword' => 'short', 'newPasswordRepeat' => 'short'],
            ['newPassword' => str_repeat('a', 73), 'newPasswordRepeat' => str_repeat('a', 73)],
            ['newPassword' => str_repeat('😀', 19), 'newPasswordRepeat' => str_repeat('😀', 19)],
            ['newPassword' => self::NEW_PASSWORD, 'newPasswordRepeat' => self::NEW_PASSWORD . 'x'],
            ['newPassword' => ['x'], 'newPasswordRepeat' => ['x']],
        ];
        foreach ($invalidBodies as $index => $body) {
            $this->assertEmptyError(
                HttpStatus::BAD_REQUEST,
                $this->dispatch(HttpMethod::POST, '/api/profile/password', $body),
                "case $index",
            );
        }
        $unchanged = $this->userService->findOneById($userId);
        self::assertNotNull($unchanged);
        self::assertTrue(password_verify(self::OLD_PASSWORD, $unchanged->getPassword()));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));
        self::assertTrue(
            $this->sessionService->hasValidWebAuthnReauthConfirmation($userId),
            'validation failures must not consume the re-authentication confirmation',
        );

        $shortest = 'ten-chars!';
        $success = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/password',
            ['newPassword' => $shortest, 'newPasswordRepeat' => $shortest],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $success->getStatus());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        $changed = $this->userService->findOneById($userId);
        self::assertNotNull($changed);
        self::assertTrue(password_verify($shortest, $changed->getPassword()));
    }

    public function testPasswordChangeRejectsJsonNulBytePasswordsWithoutMutationOrErrorLog(): void
    {
        $user = $this->createUser('nul-validation');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $this->sessionService->setWebAuthnReauthConfirmation($userId);

        $jsonBody = json_encode([
            'newPassword' => "abcdefghi\0",
            'newPasswordRepeat' => "abcdefghi\0",
        ], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('\\u0000', $jsonBody);
        $payload = json_decode($jsonBody, true, 512, JSON_THROW_ON_ERROR);

        $this->assertEmptyError(
            HttpStatus::BAD_REQUEST,
            $this->dispatch(HttpMethod::POST, '/api/profile/password', $payload),
        );
        $unchanged = $this->userService->findOneById($userId);
        self::assertNotNull($unchanged);
        self::assertTrue(password_verify(self::OLD_PASSWORD, $unchanged->getPassword()));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));
        self::assertTrue(
            $this->sessionService->hasValidWebAuthnReauthConfirmation($userId),
            'validation failures must not consume the re-authentication confirmation',
        );
        self::assertSame('', file_get_contents(TestLogFiles::getErrorLogFilePath()));
        $infoLog = file_get_contents(TestLogFiles::getInfoLogFilePath());
        self::assertIsString($infoLog);
        self::assertStringNotContainsString('[ERROR]', $infoLog);
        self::assertStringNotContainsString('HTTP 500', $infoLog);
        self::assertStringContainsString('HTTP 400', $infoLog);
    }

    public function testFailedPasswordUpdateReturnsConflictWithoutConsumingConfirmationOrAuditing(): void
    {
        $user = $this->createUser('failed-update');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        $body = ['newPassword' => self::NEW_PASSWORD, 'newPasswordRepeat' => self::NEW_PASSWORD];
        $this->pdo->exec(
            'CREATE TRIGGER ignore_password_update BEFORE UPDATE ON user '
            . 'WHEN NEW.password <> OLD.password BEGIN SELECT RAISE(IGNORE); END'
        );
        try {
            $failed = $this->dispatch(HttpMethod::POST, '/api/profile/password', $body);
            $this->assertEmptyError(HttpStatus::CONFLICT, $failed);
            $unchanged = $this->userService->findOneById($userId);
            self::assertNotNull($unchanged);
            self::assertTrue(password_verify(self::OLD_PASSWORD, $unchanged->getPassword()));
            self::assertSame([], $this->auditEntries($userId, AuditActionType::USER_PASSWORD_CHANGED));
            self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        } finally {
            $this->pdo->exec('DROP TRIGGER ignore_password_update');
        }

        $success = $this->dispatch(HttpMethod::POST, '/api/profile/password', $body);
        self::assertSame(HttpStatus::NO_CONTENT, $success->getStatus());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        $changed = $this->userService->findOneById($userId);
        self::assertNotNull($changed);
        self::assertTrue(password_verify(self::NEW_PASSWORD, $changed->getPassword()));
    }

    private function createUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'profile-password-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Profile Password ' . $suffix,
            password: $this->hashTestPassword(self::OLD_PASSWORD),
        );
    }

    /**
     * @return array{0: UserEntity, 1: WebAuthnCredentialEntity}
     */
    private function createUserWithKey(string $rawCredentialId): array
    {
        $user = $this->createUser('two-factor');
        $userId = IdTestUtils::requireId($user->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode($rawCredentialId),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            algorithm: WebAuthnCredentialEntity::ALGORITHM_ES256,
            signCount: 0,
            name: 'Password Key',
            transports: 'usb',
            createdAt: new DateTime('2026-12-30 09:00:00'),
        );
        return [$user, $credential];
    }

    private function signIn(UserEntity $user): void
    {
        $this->resetSession();
        $this->sessionService->startSessionForLogin();
        $this->sessionService->setAuthenticatedUserData(new SessionUserData(
            IdTestUtils::requireId($user->getId()),
            $user->getDisplayName(),
            $user->getAccessLevel(),
        ));
    }

    private function resetSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $_COOKIE = [];
        $_SESSION = [];
    }

    /**
     * @param array<string, mixed>|null $postParams
     * @param array<string, string> $headers
     */
    private function dispatch(
        HttpMethod $method,
        string $path,
        ?array $postParams = null,
        array $headers = [],
        bool $withBrowserSignals = true,
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(
                protocol: 'https',
                host: 'localhost',
                port: self::PORT,
                path: $path,
            ),
            method: $method,
            headers: $headers,
            postParams: $postParams,
            contentType: $postParams !== null ? 'application/json' : null,
            bodyPresent: $postParams !== null,
            clientAddress: self::CLIENT_ADDRESS,
        ), $withBrowserSignals);
    }

    /** @return array<string, mixed> */
    private function assertionPayload(
        string $challenge,
        string $rawCredentialId,
        string $algorithm,
        int $signCount,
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
                'signature' => $response->signature,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function jsonBody(Response $response): array
    {
        $content = $response->getContent();
        self::assertNotNull($content);
        $body = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        return $body;
    }

    private function assertEmptyError(HttpStatus $status, Response $response, string $message = ''): void
    {
        self::assertSame($status, $response->getStatus(), $message);
        self::assertNull($response->getContent(), $message);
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
