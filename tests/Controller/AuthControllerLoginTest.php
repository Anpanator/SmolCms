<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Controller\AuthController;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\LoginRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Authentication\AuthenticationService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogService;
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

    #[Mock(AuditLogService::class)]
    private AuditLogService|MockObject $auditLogService;

    #[Stub(RateLimitService::class)]
    private RateLimitService|\PHPUnit\Framework\MockObject\Stub $rateLimitService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new AuthController(
            $this->authenticationService,
            $this->sessionService,
            $this->userService,
            $this->auditLogService,
            $this->rateLimitService,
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
        $this->auditLogService
            ->expects(self::once())
            ->method('record')
            ->with(
                0,
                AuditActionType::LOGIN_FAILED,
                self::stringContains('login_name=' . $loginName),
            );

        $response = $this->controller->postAction($request);

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        self::assertNull($response->getContent());
    }
}
