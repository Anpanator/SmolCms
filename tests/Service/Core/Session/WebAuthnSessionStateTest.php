<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Session;

use DateTime;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\ControllableClock;

class WebAuthnSessionStateTest extends SimpleTestCase
{
    #[StubAttribute(AuditLogService::class)]
    private AuditLogService|Stub $auditLogService;

    private ControllableClock $clock;
    private SessionService $sessionService;
    private RequestInput $requestInput;

    /** @var array<string, mixed> */
    private array $originalSession;

    /** @var array<string, int|string|bool> */
    private array $originalCookieParams;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalSession = $_SESSION ?? [];
        $this->originalCookieParams = session_get_cookie_params();
        $this->closeActiveSession();
        $_SESSION = [];

        $this->clock = new ControllableClock();
        $this->clock->setNow(new DateTime('2026-12-30 10:00:00'));
        $this->requestInput = new RequestInput(server: [], cookies: []);
        $this->sessionService = new SessionService(
            auditLogService: $this->auditLogService,
            clock: $this->clock,
            requestInput: $this->requestInput,
        );
    }

    protected function tearDown(): void
    {
        $this->closeActiveSession();
        session_set_cookie_params($this->originalCookieParams);
        $_SESSION = $this->originalSession;
        parent::tearDown();
    }

    public function testRegistrationChallengeIsConstantTimeComparedAndSingleUse(): void
    {
        $this->signIn(7, 'Registration User');
        $challenge = $this->sessionService->beginWebAuthnRegistration(7);

        self::assertSame(
            WebAuthnLimits::CHALLENGE_BYTES,
            strlen(Base64Url::decode($challenge)),
        );
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge(7, 'wrong-challenge'));
        self::assertNull(
            $this->sessionService->consumeWebAuthnRegistrationChallenge(7),
            'a mismatched attempt must still consume the challenge',
        );

        $second = $this->sessionService->beginWebAuthnRegistration(7);
        self::assertSame(
            $second,
            $this->sessionService->consumeWebAuthnRegistrationChallenge(7, $second),
        );
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge(7));
    }

    public function testRegistrationChallengeExpiresAfterTtlAndReplacementInvalidatesPriorChallenge(): void
    {
        $this->signIn(8, 'Expiry User');
        $first = $this->sessionService->beginWebAuthnRegistration(8);
        $second = $this->sessionService->beginWebAuthnRegistration(8);
        self::assertNotSame($first, $second);
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge(8, $first));

        $third = $this->sessionService->beginWebAuthnRegistration(8);
        $this->clock->setNow(new DateTime('2026-12-30 10:04:59'));
        self::assertSame(
            $third,
            $this->sessionService->consumeWebAuthnRegistrationChallenge(8),
        );

        $fourth = $this->sessionService->beginWebAuthnRegistration(8);
        $this->clock->setNow(new DateTime('2026-12-30 10:10:00'));
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge(8));
        self::assertNotSame('', $fourth);
    }

    public function testPendingLoginIsUnauthenticatedAndChallengeRefreshReplacesAndExtends(): void
    {
        $this->signIn(5, 'Previous User');
        $this->sessionService->setQuickTagsEnabled(true);
        $first = $this->sessionService->beginWebAuthnLogin(9, 'alice', '203.0.113.4');

        self::assertNull($this->sessionService->getUserData());
        self::assertFalse($this->sessionService->getQuickTagsEnabled());
        self::assertNull($this->sessionService->getCsrfToken());
        self::assertIsString($this->sessionService->getPreSessionCsrfToken());
        $pending = $this->sessionService->getPendingWebAuthnLogin();
        self::assertNotNull($pending);
        self::assertSame(9, $pending->userId);
        self::assertSame('alice', $pending->loginName);
        self::assertSame('203.0.113.4', $pending->clientAddress);
        self::assertSame(
            WebAuthnLimits::CHALLENGE_BYTES,
            strlen(Base64Url::decode($first)),
        );

        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge(9, 'wrong-challenge'));
        self::assertNotNull(
            $this->sessionService->getPendingWebAuthnLogin(),
            'a failed assertion challenge must leave the pending login context usable',
        );

        $this->clock->setNow(new DateTime('2026-12-30 10:03:00'));
        $refreshed = $this->sessionService->refreshWebAuthnLoginChallenge();
        self::assertNotNull($refreshed);
        self::assertNotSame($first, $refreshed);

        $this->clock->setNow(new DateTime('2026-12-30 10:06:00'));
        self::assertNotNull(
            $this->sessionService->getPendingWebAuthnLogin(),
            'fresh options must extend the pending login TTL',
        );
        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge(9, $first));
        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge(9));

        $third = $this->sessionService->refreshWebAuthnLoginChallenge();
        self::assertNotNull($third);
        self::assertSame(
            $third,
            $this->sessionService->consumeWebAuthnLoginChallenge(9),
        );
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());

        $this->sessionService->clearWebAuthnPendingLogin();
        self::assertNull($this->sessionService->getPendingWebAuthnLogin());
        self::assertNull($this->sessionService->refreshWebAuthnLoginChallenge());
    }

    public function testPendingLoginExpiresAfterTtl(): void
    {
        $challenge = $this->sessionService->beginWebAuthnLogin(9, 'alice', null);
        self::assertNotSame('', $challenge);
        $this->clock->setNow(new DateTime('2026-12-30 10:05:00'));

        self::assertNull($this->sessionService->getPendingWebAuthnLogin());
        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge(9));
        self::assertNull($this->sessionService->refreshWebAuthnLoginChallenge());
    }

    public function testReauthChallengeAndConfirmationAreSingleUseBoundAndExpire(): void
    {
        $this->signIn(4, 'Reauth User');
        $first = $this->sessionService->beginWebAuthnReauth(4);
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge(4, 'wrong-challenge'));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge(4));

        $second = $this->sessionService->beginWebAuthnReauth(4);
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge(5));
        $third = $this->sessionService->beginWebAuthnReauth(4);
        self::assertNotSame($first, $second);
        self::assertSame(
            $third,
            $this->sessionService->consumeWebAuthnReauthChallenge(4, $third),
        );
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge(4));

        $this->sessionService->setWebAuthnReauthConfirmation(4);
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation(4));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation(5));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation(4));
        $this->sessionService->setWebAuthnReauthConfirmation(4);
        self::assertTrue($this->sessionService->consumeWebAuthnReauthConfirmation(4));
        self::assertFalse($this->sessionService->consumeWebAuthnReauthConfirmation(4));

        $this->sessionService->setWebAuthnReauthConfirmation(4);
        $this->clock->setNow(new DateTime('2026-12-30 10:15:00'));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation(4));
        self::assertFalse($this->sessionService->consumeWebAuthnReauthConfirmation(4));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge(4));
    }

    public function testStateClearsOnUserChangeLogoutAndDestroy(): void
    {
        $this->signIn(4, 'First User');
        $this->sessionService->beginWebAuthnRegistration(4);
        $this->sessionService->beginWebAuthnReauth(4);
        $this->sessionService->setWebAuthnReauthConfirmation(4);

        $this->signIn(5, 'Second User');
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge(5));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge(5));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation(5));

        $this->sessionService->beginWebAuthnRegistration(5);
        $this->sessionService->beginWebAuthnReauth(5);
        $this->sessionService->setWebAuthnReauthConfirmation(5);
        $this->sessionService->logout(5, '203.0.113.8');
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge(5));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge(5));
        self::assertFalse($this->sessionService->consumeWebAuthnReauthConfirmation(5));

        $this->signIn(5, 'Second User');
        $this->sessionService->beginWebAuthnRegistration(5);
        $this->sessionService->destroySession();
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge(5));
    }

    public function testClearWebAuthnStateRemovesAllCeremonyState(): void
    {
        $this->signIn(6, 'Clear User');
        $this->sessionService->beginWebAuthnRegistration(6);
        $this->sessionService->beginWebAuthnReauth(6);
        $this->sessionService->setWebAuthnReauthConfirmation(6);

        $this->sessionService->clearWebAuthnState();

        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge(6));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge(6));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation(6));
    }

    private function signIn(int $userId, string $displayName): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->sessionService->startSession();
        }
        $this->sessionService->setUserData(new SessionUserData($userId, $displayName));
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
