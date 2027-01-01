<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Session;

use DateTime;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class SessionLogoutGenerationTest extends FunctionalTestCase
{
    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

    #[Autowire]
    private UserService $userService;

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
        // Do not leak this functional test's database-backed handler into the
        // dependency-free SessionService tests that follow it.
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

    public function testRotationAfterGenerationAdvanceDestroysTheStaleSession(): void
    {
        $this->loginUser('logout-rotation-guard-' . bin2hex(random_bytes(4)), 'Logout Rotation Guard');
        $userData = $this->sessionService->getUserData();
        self::assertNotNull($userData);
        $userId = $userData->id;
        $oldSessionId = session_id();
        self::assertNotSame('', $oldSessionId);
        self::assertTrue(session_write_close());

        session_id($oldSessionId);
        $this->requestInput->setCookie(SessionService::SESSION_NAME, $oldSessionId);
        $this->sessionService->resumeSession();
        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame(0, $this->sessionEntityService->getLogoutGeneration($userId));

        // Simulate a concurrent logout advancing the generation while this
        // request still holds the old authenticated session.
        $this->sessionEntityService->advanceLogoutGeneration($userId);
        $this->sessionService->regenerateId(rotateCsrfToken: false);

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertNull($this->sessionService->getUserData());
        self::assertNull($this->sessionEntityService->findOneBySessionId($oldSessionId));
    }

    public function testLogoutInvalidatesAnotherSessionWithTheOldGeneration(): void
    {
        $this->loginUser('logout-generation-' . bin2hex(random_bytes(4)), 'Logout Generation User');
        $userData = $this->sessionService->getUserData();
        self::assertNotNull($userData);
        $userId = $userData->id;
        $oldSessionId = session_id();
        self::assertNotSame('', $oldSessionId);
        self::assertTrue(session_write_close());
        $oldSession = $this->sessionEntityService->findOneBySessionId($oldSessionId);
        self::assertNotNull($oldSession);

        // Keep a second authenticated row with the same old generation. Logout
        // deletes only its captured row, so this row proves user-wide revocation.
        $otherSessionId = 'logout-generation-other-' . bin2hex(random_bytes(8));
        $this->sessionEntityService->insert($otherSessionId, $oldSession->getData(), new DateTime());

        $logout = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/logout'),
            method: HttpMethod::POST,
        ));
        self::assertSame(HttpStatus::NO_CONTENT, $logout->getStatus());
        self::assertSame(1, $this->sessionEntityService->getLogoutGeneration($userId));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId($otherSessionId));

        $_SESSION = [];
        session_id($otherSessionId);
        $this->requestInput->setCookie(SessionService::SESSION_NAME, $otherSessionId);
        $this->sessionService->resumeSession();
        $resumed = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));

        self::assertSame(HttpStatus::OK, $resumed->getStatus());
        $body = json_decode((string)$resumed->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertNull($body['user']);
        self::assertFalse($body['quickTagsEnabled']);
        self::assertIsString($body['csrfToken']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $body['csrfToken']);
        self::assertNull($this->sessionEntityService->findOneBySessionId($otherSessionId));
        self::assertNotNull($this->userService->findOneById($userId));
    }
}
