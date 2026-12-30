<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Controller\AuthController;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\LoginRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Authentication\AuthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Authentication\WebAuthnLoginService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class AuthControllerLoginTest extends SimpleTestCase
{
    private AuthController $controller;

    #[Mock(AuthenticationService::class)]
    private AuthenticationService|MockObject $authenticationService;

    #[Mock(SessionService::class)]
    private SessionService|MockObject $sessionService;

    #[Mock(UserService::class)]
    private UserService|MockObject $userService;

    #[Stub(RateLimitService::class)]
    private RateLimitService|\PHPUnit\Framework\MockObject\Stub $rateLimitService;

    #[Stub(RequestIdentityService::class)]
    private RequestIdentityService|\PHPUnit\Framework\MockObject\Stub $requestIdentityService;

    #[Stub(GlobalSettingsService::class)]
    private GlobalSettingsService|\PHPUnit\Framework\MockObject\Stub $globalSettingsService;

    #[Stub(WebAuthnLoginService::class)]
    private WebAuthnLoginService|\PHPUnit\Framework\MockObject\Stub $webAuthnLoginService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->globalSettingsService->method('getRateLimitLoginMaxFailures')->willReturn(RATE_LIMIT_LOGIN_MAX_FAILURES);
        $this->globalSettingsService->method('getRateLimitWindowSeconds')->willReturn(RATE_LIMIT_WINDOW_SECONDS);
        $this->globalSettingsService->method('getRateLimitLoginCooldownSeconds')->willReturn(RATE_LIMIT_LOGIN_COOLDOWN_SECONDS);
        $this->globalSettingsService->method('getRateLimitLoginCooldownCapSeconds')->willReturn(RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS);
        $this->controller = new AuthController(
            $this->authenticationService,
            $this->sessionService,
            $this->userService,
            $this->rateLimitService,
            $this->requestIdentityService,
            $this->globalSettingsService,
            $this->webAuthnLoginService,
        );
    }

    public function testUnknownLoginNameStillPerformsARealPasswordVerification(): void
    {
        $password = 'supplied-password-123';
        $loginName = 'missing-user';
        $clientAddress = '203.0.113.99';
        $request = new LoginRequest(
            new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
                method: HttpMethod::POST,
                clientAddress: $clientAddress,
            ),
            $loginName,
            $password,
        );

        $this->userService
            ->expects(self::once())
            ->method('findOneByLoginName')
            ->with($loginName)
            ->willReturn(null);
        $this->authenticationService
            ->expects(self::once())
            ->method('authenticateUnknownUser')
            ->with($password);
        $this->authenticationService
            ->expects(self::never())
            ->method('authenticate');
        $this->sessionService->expects(self::never())->method('startSession');
        $this->sessionService->expects(self::never())->method('regenerateId');
        $this->sessionService->expects(self::never())->method('setUserData');

        $response = $this->controller->postAction($request);

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testFreshAccountRejectionDoesNotCreateASessionFromStaleUserData(): void
    {
        $password = 'supplied-password-123';
        $loginName = 'disabled-during-login';
        $clientAddress = '203.0.113.100';
        $user = new UserEntity(
            id: 7,
            loginName: $loginName,
            password: 'legacy-hash',
            displayName: 'Stale Name',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::FELLOW,
        );
        $request = new LoginRequest(
            new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
                method: HttpMethod::POST,
                clientAddress: $clientAddress,
            ),
            $loginName,
            $password,
        );

        $this->userService
            ->expects(self::once())
            ->method('findOneByLoginName')
            ->with($loginName)
            ->willReturn($user);
        $this->authenticationService
            ->expects(self::once())
            ->method('authenticate')
            ->with($password, $user)
            ->willReturn(true);
        $this->userService
            ->expects(self::once())
            ->method('recordSuccessfulLogin')
            ->with(7, $clientAddress)
            ->willReturn(null);
        $this->sessionService->expects(self::never())->method('startSession');
        $this->sessionService->expects(self::never())->method('regenerateId');
        $this->sessionService->expects(self::never())->method('setUserData');

        $response = $this->controller->postAction($request);

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        self::assertNull($response->getContent());
    }
}
