<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Authentication;

use SmolCms\Service\Core\Authentication\LoginSessionCompletionService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class LoginSessionCompletionServiceIntegrationTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private LoginSessionCompletionService $completionService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private RateLimitService $rateLimitService;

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

    public function testCompleteBindsTheSessionResetsTheLoginNameAndDisablesQuickTags(): void
    {
        $loginName = 'completion-integration-' . bin2hex(random_bytes(4));
        $user = $this->createUserFixture($loginName, 'Completion Integration User');
        $userId = IdTestUtils::requireId($user->getId());
        $nameKey = 'login:name:' . $loginName;
        $clientKey = 'login:client:203.0.113.77';

        $this->rateLimitService->recordFailure(
            $nameKey,
            1,
            RATE_LIMIT_WINDOW_SECONDS,
            RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
            RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
        );
        $this->rateLimitService->recordFailure(
            $clientKey,
            1,
            RATE_LIMIT_WINDOW_SECONDS,
            RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
            RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
        );
        $this->sessionService->startSession();
        $this->sessionService->setQuickTagsEnabled(true);

        $sessionUserData = $this->completionService->complete($user, $loginName);

        self::assertNotNull($sessionUserData);
        self::assertSame($userId, $sessionUserData->id);
        self::assertSame('Completion Integration User', $sessionUserData->displayName);
        self::assertSame($user->getAccessLevel(), $sessionUserData->accessLevel);
        self::assertSame($userId, $this->sessionService->getUserData()?->id);
        self::assertTrue($this->sessionService->isSessionSecurityContextValid(fresh: true));
        self::assertFalse($this->sessionService->getQuickTagsEnabled());
        self::assertSame(0, $this->rateLimitService->getCounter($nameKey));
        self::assertNull($this->rateLimitService->getRetryAfterSeconds($nameKey));
        self::assertSame(1, $this->rateLimitService->getCounter($clientKey));
        self::assertIsInt($this->rateLimitService->getRetryAfterSeconds($clientKey));
    }
}
