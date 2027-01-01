<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Authentication;

use DateTime;
use LogicException;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\Authentication\LoginSessionCompletionService;
use SmolCms\Service\Core\RateLimitPolicyService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class LoginSessionCompletionServiceTest extends SimpleTestCase
{
    #[Mock(SessionService::class)]
    private SessionService|MockObject $sessionService;

    #[Mock(RateLimitPolicyService::class)]
    private RateLimitPolicyService|MockObject $rateLimitPolicyService;

    private LoginSessionCompletionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new LoginSessionCompletionService(
            $this->sessionService,
            $this->rateLimitPolicyService,
        );
    }

    public function testCompleteStartsTheSessionResetsTheLoginNameAndQuickTags(): void
    {
        $user = $this->user(7, 'Completed User', AccessLevel::FELLOW);
        $statuses = [];

        $this->sessionService
            ->expects(self::once())
            ->method('startSessionForLogin')
            ->willReturnCallback(static function () use (&$statuses): void {
                $statuses[] = 'start';
            });
        $this->sessionService
            ->expects(self::once())
            ->method('setAuthenticatedUserData')
            ->with(self::callback(static function (SessionUserData $data): bool {
                return $data->id === 7
                    && $data->displayName === 'Completed User'
                    && $data->accessLevel === AccessLevel::FELLOW;
            }))
            ->willReturnCallback(static function () use (&$statuses): void {
                $statuses[] = 'authenticate';
            });
        $this->sessionService
            ->expects(self::once())
            ->method('regenerateId')
            ->willReturnCallback(static function () use (&$statuses): void {
                $statuses[] = 'regenerate';
            });
        $this->sessionService
            ->expects(self::once())
            ->method('isSessionSecurityContextValid')
            ->with(true)
            ->willReturn(true);
        $stored = new SessionUserData(7, 'Completed User', AccessLevel::FELLOW);
        $this->sessionService
            ->expects(self::once())
            ->method('getUserData')
            ->willReturn($stored);
        $this->rateLimitPolicyService
            ->expects(self::once())
            ->method('resetLoginName')
            ->with('completed-login');
        $this->sessionService
            ->expects(self::once())
            ->method('setQuickTagsEnabled')
            ->with(false);

        $result = $this->service->complete($user, 'completed-login');

        self::assertNotNull($result);
        self::assertSame(7, $result->id);
        self::assertSame('Completed User', $result->displayName);
        self::assertSame(AccessLevel::FELLOW, $result->accessLevel);
        self::assertSame(['start', 'authenticate', 'regenerate'], $statuses);
    }

    public function testCompleteReturnsNullWhenTheSecurityContextIsInvalid(): void
    {
        $this->expectSessionStartedForInvalidCompletion();
        $this->sessionService
            ->expects(self::once())
            ->method('isSessionSecurityContextValid')
            ->with(true)
            ->willReturn(false);
        $this->sessionService->expects(self::never())->method('getUserData');
        $this->rateLimitPolicyService->expects(self::never())->method('resetLoginName');
        $this->sessionService->expects(self::never())->method('setQuickTagsEnabled');

        self::assertNull($this->service->complete($this->user(7, 'Invalid'), 'invalid-login'));
    }

    public function testCompleteReturnsNullWhenTheStoredSessionUserIsMissing(): void
    {
        $this->expectSessionStartedForInvalidCompletion();
        $this->sessionService
            ->expects(self::once())
            ->method('isSessionSecurityContextValid')
            ->with(true)
            ->willReturn(true);
        $this->sessionService
            ->expects(self::once())
            ->method('getUserData')
            ->willReturn(null);
        $this->rateLimitPolicyService->expects(self::never())->method('resetLoginName');
        $this->sessionService->expects(self::never())->method('setQuickTagsEnabled');

        self::assertNull($this->service->complete($this->user(7, 'Missing'), 'missing-login'));
    }

    public function testCompleteRejectsAUserWithoutAnId(): void
    {
        $this->sessionService->expects(self::never())->method('startSessionForLogin');
        $this->sessionService->expects(self::never())->method('setAuthenticatedUserData');
        $this->sessionService->expects(self::never())->method('regenerateId');
        $this->rateLimitPolicyService->expects(self::never())->method('resetLoginName');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Successful login has no user ID.');

        $this->service->complete($this->user(null, 'Unsaved'), 'unsaved-login');
    }

    private function expectSessionStartedForInvalidCompletion(): void
    {
        $this->sessionService->expects(self::once())->method('startSessionForLogin');
        $this->sessionService->expects(self::once())->method('setAuthenticatedUserData');
        $this->sessionService->expects(self::once())->method('regenerateId');
    }

    private function user(?int $id, string $displayName, AccessLevel $accessLevel = AccessLevel::NOVICE): UserEntity
    {
        return new UserEntity(
            id: $id,
            loginName: 'login-' . ($id ?? 'none'),
            password: 'hash',
            displayName: $displayName,
            state: 'active',
            registerDate: new DateTime('2026-12-30 09:00:00'),
            lastLoginDate: null,
            accessLevel: $accessLevel,
        );
    }
}
