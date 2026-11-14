<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Authentication;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Service\Core\Authentication\SessionAuthenticationService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class SessionAuthenticationServiceTest extends SimpleTestCase
{
    private SessionAuthenticationService $service;

    #[Mock(SessionService::class)]
    private SessionService|MockObject $sessionService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new SessionAuthenticationService($this->sessionService);
    }

    public function testResolveReturnsSessionUserDataWhileLifetimeIsValid(): void
    {
        $userData = new SessionUserData(3, 'Session User');
        $this->sessionService
            ->expects(self::once())
            ->method('isAbsoluteLifetimeExceeded')
            ->willReturn(false);
        $this->sessionService
            ->expects(self::once())
            ->method('getUserData')
            ->willReturn($userData);
        $this->sessionService->expects(self::never())->method('destroySession');

        self::assertSame($userData, $this->service->resolve());
    }

    public function testResolveDestroysSessionAndReturnsNullWhenAbsoluteLifetimeIsExceeded(): void
    {
        $this->sessionService
            ->expects(self::once())
            ->method('isAbsoluteLifetimeExceeded')
            ->willReturn(true);
        $this->sessionService->expects(self::never())->method('getUserData');
        $this->sessionService->expects(self::once())->method('destroySession');

        self::assertNull($this->service->resolve());
    }
}
