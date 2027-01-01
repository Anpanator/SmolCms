<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Startup;

use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\Session\SessionHandler;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Core\Startup\ResumeSessionStartupAction;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\SessionCookieCaptureTrait;

class ResumeSessionStartupActionTest extends FunctionalTestCase
{
    use SessionCookieCaptureTrait;
    #[Autowire]
    private SessionHandler $sessionHandler;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private RequestInput $requestInput;

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        parent::tearDown();
    }

    public function testRunAction_WithoutCookieDoesNotStartSessionOrEmitCookie(): void
    {
        $this->withCapturedSessionCookies($this->sessionService, function (): void {
            $action = $this->createAction();
            $action->runAction();
        });

        self::assertSame([], $this->capturedSessionCookies());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testRunAction_DiscardsStaleCookieWithoutStartingSession(): void
    {
        $this->requestInput->setCookie(SessionService::SESSION_NAME, 'missing-session-id');
        $action = $this->createAction();

        $action->runAction();

        self::assertFalse($this->requestInput->hasCookie(SessionService::SESSION_NAME));
        self::assertNull($this->requestInput->getCookie(SessionService::SESSION_NAME));
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testRunAction_ResumesAnExistingSession(): void
    {
        $this->sessionService->startSession();
        $sessionId = session_id();
        $_SESSION['marker'] = 'value';
        self::assertTrue(session_write_close());

        $_SESSION = [];
        $this->requestInput->setCookie(SessionService::SESSION_NAME, $sessionId);
        $action = $this->createAction();

        $action->runAction();

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame('value', $_SESSION['marker']);
    }

    private function createAction(): ResumeSessionStartupAction
    {
        return new ResumeSessionStartupAction(
            $this->sessionService,
            $this->sessionHandler,
            $this->requestInput,
        );
    }
}
