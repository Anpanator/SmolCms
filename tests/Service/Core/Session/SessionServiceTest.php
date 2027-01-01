<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Session;

use DateTime;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Core\TrustedProxyMatcher;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SessionCookieCaptureTrait;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\ControllableClock;

class SessionServiceTest extends SimpleTestCase
{
    use SessionCookieCaptureTrait;

    #[StubAttribute(AuditLogService::class)]
    private AuditLogService|Stub $auditLogService;

    private ControllableClock $clock;

    private SessionService $sessionService;

    /** @var array<string, mixed> */
    private array $originalCookie;

    /** @var array<string, mixed> */
    private array $originalSession;

    /** @var array<string, int|string|bool> */
    private array $originalCookieParams;

    /** @var array<string, mixed> */
    private array $originalServer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalCookie = $_COOKIE;
        $this->originalSession = $_SESSION ?? [];
        $this->originalCookieParams = session_get_cookie_params();
        $this->originalServer = $_SERVER;
        $this->closeActiveSession();
        $_COOKIE = [];
        $_SESSION = [];
        unset(
            $_SERVER['HTTPS'],
            $_SERVER['HTTP_X_FORWARDED_PROTO'],
            $_SERVER['REMOTE_ADDR'],
            $_SERVER['SERVER_PORT'],
        );

        $this->clock = new ControllableClock();
        $this->sessionService = new SessionService(clock: $this->clock);
    }

    protected function tearDown(): void
    {
        $this->closeActiveSession();
        session_set_cookie_params($this->originalCookieParams);
        $_COOKIE = $this->originalCookie;
        $_SESSION = $this->originalSession;
        $_SERVER = $this->originalServer;

        parent::tearDown();
    }

    public function testResumeSessionWithoutCookie_DoesNotStartSession(): void
    {
        $this->sessionService->resumeSession();

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], $_SESSION);
    }

    public function testResumeSessionWithCookie_RestoresSession(): void
    {
        $this->sessionService->startSession();
        $sessionId = session_id();
        $_SESSION['marker'] = 'value';
        self::assertTrue(session_write_close());

        $_SESSION = [];
        $_COOKIE['session'] = $sessionId;

        $this->sessionService->resumeSession();

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame($sessionId, session_id());
        self::assertSame('value', $_SESSION['marker']);
    }

    public function testResumeSession_refreshesCookieExpiryAndAttributes(): void
    {
        session_set_cookie_params([
            'lifetime' => 86400,
            'path' => '/smolcms-test',
            'domain' => 'example.test',
            'secure' => false,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        $this->sessionService->startSession();
        $sessionId = session_id();
        self::assertTrue(session_write_close());
        $_SESSION = [];
        $_COOKIE[SessionService::SESSION_NAME] = $sessionId;

        $beforeResume = time();

        $this->withCapturedSessionCookies($this->sessionService, function (): void {
            $this->sessionService->resumeSession();
        });

        $afterResume = time();
        $emittedCookie = $this->capturedSessionCookies()[0] ?? null;
        self::assertIsArray($emittedCookie);
        self::assertSame(SessionService::SESSION_NAME, $emittedCookie['name']);
        self::assertSame($sessionId, $emittedCookie['value']);
        self::assertGreaterThanOrEqual($beforeResume + 86400, $emittedCookie['options']['expires']);
        self::assertLessThanOrEqual($afterResume + 86400, $emittedCookie['options']['expires']);
        self::assertSame('/smolcms-test', $emittedCookie['options']['path']);
        self::assertSame('example.test', $emittedCookie['options']['domain']);
        self::assertFalse($emittedCookie['options']['secure']);
        self::assertTrue($emittedCookie['options']['httponly']);
        self::assertSame('Strict', $emittedCookie['options']['samesite']);
    }

    public function testResumeSession_doesNotEmitRefreshedCookieWhenHeadersAreSent(): void
    {
        $sessionService = new SessionService();
        $sessionService->setHeadersSentReader(static fn(): bool => true);
        $sessionService->startSession();
        $sessionId = session_id();
        self::assertTrue(session_write_close());
        $_SESSION = [];
        $_COOKIE[SessionService::SESSION_NAME] = $sessionId;
        $this->withCapturedSessionCookies($sessionService, static function () use ($sessionService): void {
            $sessionService->resumeSession();
        });

        self::assertSame([], $this->capturedSessionCookies());
        self::assertSame(PHP_SESSION_ACTIVE, session_status());
    }

    public function testDiscardStaleSessionCookie_RemovesCookieFromRequest(): void
    {
        $_COOKIE[SessionService::SESSION_NAME] = 'stale-session-id';

        $this->sessionService->discardStaleSessionCookie();

        self::assertArrayNotHasKey(SessionService::SESSION_NAME, $_COOKIE);
    }

    public function testStartSession_RegeneratesWhenAlreadyActiveInsteadOfThrowing(): void
    {
        $this->sessionService->startSession();
        $firstSessionId = session_id();

        $this->sessionService->startSession();

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertNotSame($firstSessionId, session_id());
    }

    public function testRegenerateId_ChangesIdAndKeepsSessionData(): void
    {
        $this->sessionService->startSession();
        $firstSessionId = session_id();
        $userData = new SessionUserData(7, 'Regenerated User');
        $this->sessionService->setUserData($userData);
        $firstCsrfToken = $this->sessionService->getCsrfToken();
        self::assertIsString($firstCsrfToken);

        $this->sessionService->regenerateId();

        self::assertNotSame($firstSessionId, session_id());
        self::assertSame($userData, $this->sessionService->getUserData());
        self::assertNotSame($firstCsrfToken, $this->sessionService->getCsrfToken());
    }

    public function testRegenerateId_CanPreserveCsrfTokenForAPrivilegeRefresh(): void
    {
        $this->sessionService->startSession();
        $firstSessionId = session_id();
        $this->sessionService->setUserData(new SessionUserData(7, 'Privilege User'));
        $firstCsrfToken = $this->sessionService->getCsrfToken();

        $this->sessionService->regenerateId(rotateCsrfToken: false);

        self::assertNotSame($firstSessionId, session_id());
        self::assertSame($firstCsrfToken, $this->sessionService->getCsrfToken());
    }

    public function testCsrfTokenIsNullForAnAnonymousSession(): void
    {
        $this->sessionService->startSession();

        self::assertNull($this->sessionService->getCsrfToken());
        self::assertFalse($this->sessionService->validateCsrfToken('anonymous-token'));
    }

    public function testSetUserDataCreatesAStableCsrfToken(): void
    {
        $this->sessionService->startSession();
        $this->sessionService->setUserData(new SessionUserData(9, 'CSRF User'));

        $token = $this->sessionService->getCsrfToken();
        self::assertIsString($token);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        self::assertSame($token, $this->sessionService->getCsrfToken());
        self::assertSame($token, $this->sessionService->ensureCsrfToken());
    }

    public function testGetCsrfTokenGeneratesOneForLegacyAuthenticatedSessions(): void
    {
        $this->sessionService->startSession();
        $this->sessionService->setUserData(new SessionUserData(9, 'Legacy User'));
        $legacyToken = $this->sessionService->getCsrfToken();
        self::assertIsString($legacyToken);
        $_SESSION = array_filter(
            $_SESSION,
            static fn(mixed $value): bool => $value !== $legacyToken,
        );

        $token = $this->sessionService->getCsrfToken();

        self::assertIsString($token);
        self::assertNotSame($legacyToken, $token);
        self::assertSame($token, $this->sessionService->getCsrfToken());
        self::assertTrue($this->sessionService->validateCsrfToken($token));
        self::assertFalse($this->sessionService->validateCsrfToken($legacyToken));
    }

    public function testDestroySessionClearsTheCsrfToken(): void
    {
        $this->sessionService->startSession();
        $this->sessionService->setUserData(new SessionUserData(9, 'CSRF User'));
        $token = $this->sessionService->getCsrfToken();
        self::assertIsString($token);

        $this->sessionService->destroySession();

        self::assertFalse($this->sessionService->validateCsrfToken($token));
        self::assertNull($this->sessionService->getCsrfToken());
    }

    public function testLogoutRecordsAuditForDirectServiceCall(): void
    {
        $recorded = [];
        $this->auditLogService
            ->method('record')
            ->willReturnCallback(static function (
                ?int $userId,
                AuditActionType $actionType,
                string $context,
            ) use (&$recorded): void {
                $recorded[] = [$userId, $actionType, $context];
            });
        $this->sessionService = new SessionService(auditLogService: $this->auditLogService);
        $this->sessionService->startSession();
        $this->sessionService->setUserData(new SessionUserData(42, 'Logout User'));

        $this->sessionService->logout(42, '203.0.113.9');

        self::assertSame([[42, AuditActionType::LOGOUT, 'client=203.0.113.9']], $recorded);
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertNull($this->sessionService->getUserData());
    }

    public function testRegenerateId_StartsSessionWhenNoneIsActive(): void
    {
        $this->sessionService->regenerateId();

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertNotSame('', session_id());
    }

    public function testStartSession_StoresAbsoluteLifetime(): void
    {
        $start = new DateTime('2027-01-01 12:00:00');
        $this->clock->setNow($start);

        $this->sessionService->startSession();

        self::assertFalse($this->sessionService->isAbsoluteLifetimeExceeded());
        $this->clock->setNow((clone $start)->modify('+30 days - 1 second'));
        self::assertFalse($this->sessionService->isAbsoluteLifetimeExceeded());
        $this->clock->setNow((clone $start)->modify('+30 days'));
        self::assertTrue($this->sessionService->isAbsoluteLifetimeExceeded());
    }

    public function testResumeSession_RejectsSessionPastAbsoluteLifetimeAndDeletesCookie(): void
    {
        $start = new DateTime('2027-01-01 12:00:00');
        $this->clock->setNow($start);
        $this->sessionService->startSession();
        $sessionId = session_id();
        $this->sessionService->setUserData(new SessionUserData(1, 'Expired User'));
        self::assertTrue(session_write_close());

        $_SESSION = [];
        $_COOKIE[SessionService::SESSION_NAME] = $sessionId;
        $this->clock->setNow((clone $start)->modify('+30 days'));
        $this->withCapturedSessionCookies($this->sessionService, function (): void {
            $this->sessionService->resumeSession();
        });
        $emittedCookies = $this->capturedSessionCookies();

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], $_SESSION);
        self::assertNull($this->sessionService->getUserData());
        self::assertCount(1, $emittedCookies);
        self::assertSame('', $emittedCookies[0]['value']);
        self::assertLessThan(time(), $emittedCookies[0]['options']['expires']);
    }

    public function testIsAbsoluteLifetimeExceeded_InitializesMissingDeadline(): void
    {
        $start = new DateTime('2027-01-01 12:00:00');
        $this->clock->setNow($start);
        $this->sessionService->startSession();
        $_SESSION = [];

        self::assertFalse($this->sessionService->isAbsoluteLifetimeExceeded());
        $this->clock->setNow((clone $start)->modify('+29 days'));
        self::assertFalse($this->sessionService->isAbsoluteLifetimeExceeded());
        $this->clock->setNow((clone $start)->modify('+30 days'));
        self::assertTrue($this->sessionService->isAbsoluteLifetimeExceeded());
    }

    public function testDestroySession_EmitsExpiredCookieWithAllAttributes(): void
    {
        $this->withCapturedSessionCookies($this->sessionService, function (): void {
            $this->sessionService->startSession();
            $this->sessionService->destroySession();
        });
        $emittedCookies = $this->capturedSessionCookies();

        self::assertCount(1, $emittedCookies);
        $cookie = $emittedCookies[0];
        self::assertSame(SessionService::SESSION_NAME, $cookie['name']);
        self::assertSame('', $cookie['value']);
        self::assertLessThanOrEqual(time() - 3600, $cookie['options']['expires']);
        self::assertSame('/', $cookie['options']['path']);
        self::assertTrue($cookie['options']['httponly']);
        self::assertSame('Strict', $cookie['options']['samesite']);
        self::assertArrayHasKey('secure', $cookie['options']);
    }

    public function testDiscardStaleSessionCookie_EmitsExpiredCookieWithSameSite(): void
    {
        $_COOKIE[SessionService::SESSION_NAME] = 'stale-session-id';
        $this->withCapturedSessionCookies($this->sessionService, function (): void {
            $this->sessionService->discardStaleSessionCookie();
        });
        $emittedCookies = $this->capturedSessionCookies();

        self::assertArrayNotHasKey(SessionService::SESSION_NAME, $_COOKIE);
        self::assertCount(1, $emittedCookies);
        self::assertSame('', $emittedCookies[0]['value']);
        self::assertLessThan(time(), $emittedCookies[0]['options']['expires']);
        self::assertSame('Strict', $emittedCookies[0]['options']['samesite']);
    }

    public function testSessionCookieSecure_FollowsExplicitConfiguration(): void
    {
        $_SERVER['HTTPS'] = 'on';
        self::assertTrue($this->resumeAndGetEmittedSecure(new SessionService(true)));

        unset($_SERVER['HTTPS']);
        self::assertFalse($this->resumeAndGetEmittedSecure(new SessionService(false)));
    }

    public function testSessionCookieSecure_DerivesFromRequestSchemeWhenConfigurationIsNull(): void
    {
        $_SERVER['HTTPS'] = 'on';
        self::assertTrue($this->resumeAndGetEmittedSecure(new SessionService(null)));

        unset($_SERVER['HTTPS']);
        self::assertFalse($this->resumeAndGetEmittedSecure(new SessionService(null)));

        $_SERVER['SERVER_PORT'] = '443';
        self::assertTrue($this->resumeAndGetEmittedSecure(new SessionService(null)));

        unset($_SERVER['SERVER_PORT']);
        $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        self::assertFalse(
            $this->resumeAndGetEmittedSecure(new SessionService(null)),
            'an untrusted peer must not force the Secure flag',
        );

        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
        self::assertTrue(
            $this->resumeAndGetEmittedSecure(new SessionService(null)),
            'an untrusted forwarded value must not disable the actual HTTPS scheme',
        );
        unset($_SERVER['HTTPS']);

        $trustedResolver = new RequestSchemeResolver(new TrustedProxyMatcher(['10.0.0.1']));
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http, https';
        self::assertTrue(
            $this->resumeAndGetEmittedSecure(new SessionService(null, schemeResolver: $trustedResolver)),
            'a trusted proxy forward of HTTPS must set the Secure flag',
        );

        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https, http';
        self::assertFalse(
            $this->resumeAndGetEmittedSecure(new SessionService(null, schemeResolver: $trustedResolver)),
            'the right-most forwarded value from the nearest trusted proxy wins',
        );

        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'ftp';
        $_SERVER['HTTPS'] = 'on';
        self::assertTrue(
            $this->resumeAndGetEmittedSecure(new SessionService(null, schemeResolver: $trustedResolver)),
            'a malformed forwarded value falls back to the actual HTTPS scheme',
        );
    }

    public function testSessionCookieSecureFlagIsNotHardcodedInTheSharedOptions(): void
    {
        $_SERVER['HTTPS'] = 'on';

        $cookie = $this->resumeAndGetEmittedCookie(new SessionService(false));

        self::assertFalse($cookie['options']['secure']);
        self::assertTrue($cookie['options']['httponly']);
        self::assertSame('Strict', $cookie['options']['samesite']);
    }

    /** @return array{name: string, value: string, options: array<string, int|string|bool>} */
    private function resumeAndGetEmittedCookie(SessionService $sessionService): array
    {
        $this->closeActiveSession();
        session_set_cookie_params($this->originalCookieParams);
        $_COOKIE = [];
        $_SESSION = [];

        $sessionService->startSession();
        $sessionId = session_id();
        self::assertTrue(session_write_close());
        $_SESSION = [];
        $_COOKIE[SessionService::SESSION_NAME] = $sessionId;

        $this->withCapturedSessionCookies($sessionService, static function () use ($sessionService): void {
            $sessionService->resumeSession();
        });
        $emittedCookie = $this->capturedSessionCookies()[0] ?? null;
        self::assertIsArray($emittedCookie);
        self::assertSame($sessionId, $emittedCookie['value']);

        /** @var array{name: string, value: string, options: array<string, int|string|bool>} $emittedCookie */
        return $emittedCookie;
    }

    private function resumeAndGetEmittedSecure(SessionService $sessionService): bool
    {
        return $this->resumeAndGetEmittedCookie($sessionService)['options']['secure'] === true;
    }

    public function testCookieEmitterCanBeInjectedAndCleared(): void
    {
        $emitter = static function (string $name, string $value, array $options): void {
        };

        $this->sessionService->setCookieEmitter($emitter);
        self::assertSame($emitter, $this->sessionService->getCookieEmitter());

        $this->sessionService->setCookieEmitter(null);
        self::assertNull($this->sessionService->getCookieEmitter());
    }

    public function testDestroySession_ClearsDataAndClosesSession(): void
    {
        $this->sessionService->startSession();
        $_SESSION['temporary'] = 'value';
        $this->sessionService->setUserData(new SessionUserData(1, 'Test User'));
        $this->sessionService->setQuickTagsEnabled(true);

        $this->sessionService->destroySession();

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], $_SESSION);
        self::assertNull($this->sessionService->getUserData());
        self::assertFalse($this->sessionService->getQuickTagsEnabled());
    }

    public function testQuickTagsSettingDefaultsOffAndCanBeChanged(): void
    {
        self::assertFalse($this->sessionService->getQuickTagsEnabled());

        $this->sessionService->setQuickTagsEnabled(true);
        self::assertTrue($this->sessionService->getQuickTagsEnabled());

        $this->sessionService->setQuickTagsEnabled(false);
        self::assertFalse($this->sessionService->getQuickTagsEnabled());
    }

    public function testSessionCookieIsMarkedHttpOnlyAndSameSiteStrict(): void
    {
        $cookie = $this->resumeAndGetEmittedCookie($this->sessionService);

        self::assertTrue($cookie['options']['httponly']);
        self::assertSame('Strict', $cookie['options']['samesite']);
    }

    public function testServerSideSessionGcLifetimeMatchesTheCookieLifetime(): void
    {
        $this->sessionService->startSession();

        $cookieParams = session_get_cookie_params();
        self::assertSame(24 * 60 * 60, $cookieParams['lifetime']);
        self::assertSame($cookieParams['lifetime'], (int)ini_get('session.gc_maxlifetime'));
    }

    private function closeActiveSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $_SESSION = [];
        session_destroy();
    }
}
