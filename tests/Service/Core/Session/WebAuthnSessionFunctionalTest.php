<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Session;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\Session\SessionHandler;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class WebAuthnSessionFunctionalTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

    #[Autowire]
    private Validator $validator;

    #[Autowire]
    private RequestInput $requestInput;

    public static function tearDownAfterClass(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $_SESSION = [];
        session_set_save_handler(new \SessionHandler());
        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $_SESSION = [];
        parent::tearDown();
    }

    public function testPendingLoginClearsExistingIdentityAndSessionEndpointRemainsAnonymous(): void
    {
        $user = $this->createSessionUser('pending-login');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);

        $challenge = $this->sessionService->beginWebAuthnLogin(
            $userId,
            $user->getLoginName(),
            '203.0.113.9',
        );

        self::assertNotSame('', $challenge);
        self::assertNull($this->sessionService->getUserData());
        $pending = $this->sessionService->getPendingWebAuthnLogin();
        self::assertNotNull($pending);
        self::assertSame($userId, $pending->userId);
        self::assertSame('203.0.113.9', $pending->clientAddress);

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));
        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertNull($body['user']);
        self::assertFalse($body['quickTagsEnabled']);
        self::assertIsString($body['csrfToken']);
        self::assertSame('light', $body['theme']);
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());
    }

    public function testLogoutClearsPendingRegistrationReauthAndConfirmationState(): void
    {
        $user = $this->createSessionUser('logout-clear');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $this->sessionService->beginWebAuthnRegistration($userId);
        $this->sessionService->beginWebAuthnReauth($userId);
        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
        ));

        self::assertSame(HttpStatus::NO_CONTENT, $response->getStatus());
        self::assertNull($this->sessionService->getUserData());
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge($userId));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge($userId));
        self::assertFalse($this->sessionService->consumeWebAuthnReauthConfirmation($userId));
    }

    public function testLogoutClearsPendingLoginState(): void
    {
        $user = $this->createSessionUser('logout-pending');
        $userId = IdTestUtils::requireId($user->getId());
        $this->sessionService->beginWebAuthnLogin($userId, $user->getLoginName(), '203.0.113.22');
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
        ));

        self::assertSame(HttpStatus::NO_CONTENT, $response->getStatus());
        self::assertNull($this->sessionService->getPendingWebAuthnLogin());
        self::assertNull($this->sessionService->consumeWebAuthnLoginChallenge($userId));
    }

    public function testSecurityContextInvalidationClearsCeremonyState(): void
    {
        $user = $this->createSessionUser('security-invalidation');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $this->sessionService->beginWebAuthnRegistration($userId);
        $this->sessionService->beginWebAuthnReauth($userId);
        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        self::assertSame(0, $this->sessionEntityService->getLogoutGeneration($userId));

        $this->sessionEntityService->advanceLogoutGeneration($userId);
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertNull($body['user']);
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge($userId));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge($userId));
        self::assertFalse($this->sessionService->consumeWebAuthnReauthConfirmation($userId));
        self::assertSame(1, $this->sessionEntityService->getLogoutGeneration($userId));
    }

    public function testPendingLoginStateSurvivesServerSideSessionResume(): void
    {
        $user = $this->createSessionUser('pending-resume');
        $userId = IdTestUtils::requireId($user->getId());
        $this->sessionService->beginWebAuthnLogin($userId, $user->getLoginName(), null);
        $sessionId = session_id();
        self::assertNotSame('', $sessionId);
        self::assertTrue(session_write_close());

        $_SESSION = [];
        $this->requestInput->setCookie(SessionService::SESSION_NAME, $sessionId);
        $this->sessionService->resumeSession();

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame($sessionId, session_id());
        $pending = $this->sessionService->getPendingWebAuthnLogin();
        self::assertNotNull($pending);
        self::assertSame($userId, $pending->userId);
        self::assertNull($this->sessionService->getUserData());
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));
        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertNull($body['user']);
    }

    public function testOverlappingLoginChallengeClaimRejectsSecondRequest(): void
    {
        $user = $this->createSessionUser('overlapping-login');
        $userId = IdTestUtils::requireId($user->getId());
        $challenge = $this->sessionService->beginWebAuthnLogin(
            $userId,
            $user->getLoginName(),
            '203.0.113.30',
        );
        $sessionId = session_id();
        $originalState = $_SESSION;
        $secondService = $this->independentSessionService($sessionId);

        $_SESSION = $originalState;
        self::assertSame($challenge, $this->sessionService->consumeWebAuthnLoginChallenge($userId));
        $_SESSION = $originalState;
        self::assertNull($secondService->consumeWebAuthnLoginChallenge($userId));

        $stored = $this->sessionEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($stored);
        self::assertStringNotContainsString($challenge, $stored->getData());
    }

    public function testOverlappingReauthChallengeClaimRejectsSecondRequest(): void
    {
        $user = $this->createSessionUser('overlapping-reauth');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $challenge = $this->sessionService->beginWebAuthnReauth($userId);
        $sessionId = session_id();
        $originalState = $_SESSION;
        $secondService = $this->independentSessionService($sessionId);

        $_SESSION = $originalState;
        self::assertSame($challenge, $this->sessionService->consumeWebAuthnReauthChallenge($userId));
        $_SESSION = $originalState;
        self::assertNull($secondService->consumeWebAuthnReauthChallenge($userId));

        $stored = $this->sessionEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($stored);
        self::assertStringNotContainsString($challenge, $stored->getData());
    }

    private function independentSessionService(string $sessionId): SessionService
    {
        $handler = new SessionHandler($this->sessionEntityService, $this->validator);
        self::assertTrue($handler->validateId($sessionId));
        return new SessionService(
            sessionEntityService: $this->sessionEntityService,
            sessionHandler: $handler,
            requestInput: $this->requestInput,
        );
    }

    private function createSessionUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'webauthn-session-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'WebAuthn Session ' . $suffix,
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
}
