<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Action;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Action\AuthorizationPreControllerAction;
use SmolCms\Service\Core\Authentication\ApiKeyAuthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Authentication\SessionAuthenticationService;
use SmolCms\Service\Core\Attribute\AuthorizedResource;
use SmolCms\Service\Core\Authorization\ResourcePolicy;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ResourceAuthorizationPreControllerActionTest extends SimpleTestCase
{
    private AuthorizationPreControllerAction $action;

    #[Mock(SessionAuthenticationService::class)]
    private SessionAuthenticationService|MockObject $sessionAuthenticationService;

    #[Mock(ApiKeyAuthenticationService::class)]
    private ApiKeyAuthenticationService|MockObject $apiKeyAuthenticationService;

    #[Mock(SessionService::class)]
    private SessionService|MockObject $sessionService;

    #[Mock(UserService::class)]
    private UserService|MockObject $userService;

    private ContextService $contextService;
    private RequestIdentityService $requestIdentityService;

    #[Mock(ServiceBuilder::class)]
    private ServiceBuilder|MockObject $serviceBuilder;

    #[Mock(ResourceAuthorizationTestPolicy::class)]
    private ResourceAuthorizationTestPolicy|MockObject $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->contextService = new ContextService();
        $this->requestIdentityService = new RequestIdentityService($this->contextService);
        $this->action = new AuthorizationPreControllerAction(
            $this->sessionAuthenticationService,
            $this->apiKeyAuthenticationService,
            $this->sessionService,
            $this->userService,
            $this->requestIdentityService,
            new CorsService(new HandlerMetadata(), allowedOrigins: []),
            new HandlerMetadata(),
            $this->serviceBuilder,
        );
    }

    public function testAllowsAnAnonymousCallerWhenThePolicyAllowsIt(): void
    {
        $this->expectAnonymousSession();
        $request = $this->createRequest(['id' => '42']);
        $this->serviceBuilder
            ->expects(self::once())
            ->method('getService')
            ->with(ResourceAuthorizationTestPolicy::class)
            ->willReturn($this->policy)
            ->seal();
        $this->policy
            ->expects(self::once())
            ->method('canAccess')
            ->with(42, null, self::identicalTo($request))
            ->willReturn(true)
            ->seal();

        $handlerArguments = [];
        $result = $this->action->process(
            $request,
            new ResourceAuthorizationTestController(),
            'handle',
            $handlerArguments,
        );

        self::assertNull($result);
    }

    public function testForbidsWhenThePolicyDeniesAccess(): void
    {
        $this->expectAnonymousSession();
        $request = $this->createRequest(['id' => '42']);
        $this->serviceBuilder
            ->expects(self::once())
            ->method('getService')
            ->with(ResourceAuthorizationTestPolicy::class)
            ->willReturn($this->policy)
            ->seal();
        $this->policy
            ->expects(self::once())
            ->method('canAccess')
            ->willReturn(false)
            ->seal();

        $handlerArguments = [];
        $result = $this->action->process(
            $request,
            new ResourceAuthorizationTestController(),
            'handle',
            $handlerArguments,
        );

        self::assertNotNull($result);
        self::assertSame(HttpStatus::FORBIDDEN, $result->getStatus());
    }

    public function testReadsTheResourceIdFromPathArguments(): void
    {
        $this->expectAnonymousSession();
        $request = $this->createRequest();
        $this->serviceBuilder
            ->expects(self::once())
            ->method('getService')
            ->willReturn($this->policy);
        $this->policy
            ->expects(self::once())
            ->method('canAccess')
            ->with(7, null, self::identicalTo($request))
            ->willReturn(true);

        $handlerArguments = ['id' => '7'];
        $result = $this->action->process(
            $request,
            new ResourceAuthorizationTestController(),
            'handle',
            $handlerArguments,
        );

        self::assertNull($result);
    }

    public function testReadsTheResourceIdFromPostParameters(): void
    {
        $this->expectAnonymousSession();
        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/resource'),
            method: HttpMethod::POST,
            postParams: ['id' => '9'],
        );
        $this->serviceBuilder
            ->expects(self::once())
            ->method('getService')
            ->willReturn($this->policy);
        $this->policy
            ->expects(self::once())
            ->method('canAccess')
            ->with(9, null, self::identicalTo($request))
            ->willReturn(true);

        $handlerArguments = [];
        $result = $this->action->process(
            $request,
            new ResourceAuthorizationTestController(),
            'handle',
            $handlerArguments,
        );

        self::assertNull($result);
    }

    public function testLeavesMalformedResourceIdsToRequestValidation(): void
    {
        $this->expectAnonymousSession();
        $request = $this->createRequest(['id' => 'not-an-integer']);
        $this->serviceBuilder
            ->expects(self::never())
            ->method('getService')
            ->seal();
        $this->policy
            ->expects(self::never())
            ->method('canAccess');

        $handlerArguments = [];
        $result = $this->action->process(
            $request,
            new ResourceAuthorizationTestController(),
            'handle',
            $handlerArguments,
        );

        self::assertNull($result);
    }

    public function testPassesTheRefreshedSessionUserToThePolicy(): void
    {
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(3, 'Viewer', \SmolCms\Data\Constant\AccessLevel::MOD))
            ->seal();
        $this->apiKeyAuthenticationService
            ->expects(self::never())
            ->method('resolve');
        $user = new \SmolCms\Data\Persistence\UserEntity(
            id: 3,
            loginName: 'viewer',
            password: 'hash',
            displayName: 'Viewer',
            state: 'active',
            registerDate: new \DateTime('2026-01-01 00:00:00'),
            lastLoginDate: null,
            accessLevel: \SmolCms\Data\Constant\AccessLevel::MOD,
        );
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(3)
            ->willReturn($user)
            ->seal();
        $this->sessionService
            ->expects(self::never())
            ->method('setUserData');
        $this->sessionService
            ->expects(self::never())
            ->method('regenerateId');
        $this->sessionService
            ->expects(self::never())
            ->method('destroySession');

        $request = $this->createRequest(['id' => '42']);
        $this->serviceBuilder
            ->expects(self::once())
            ->method('getService')
            ->willReturn($this->policy);
        $this->policy
            ->expects(self::once())
            ->method('canAccess')
            ->with(
                42,
                self::callback(static fn(?SessionUserData $data): bool => $data?->id === 3),
                self::identicalTo($request),
            )
            ->willReturn(true);

        $handlerArguments = [];
        $result = $this->action->process(
            $request,
            new ResourceAuthorizationTestAuthenticatedController(),
            'handle',
            $handlerArguments,
        );

        self::assertNull($result);
        self::assertSame($user, $this->requestIdentityService->getUserEntity());
    }

    private function expectAnonymousSession(): void
    {
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(null)
            ->seal();
        $this->apiKeyAuthenticationService
            ->expects(self::never())
            ->method('resolve')
            ->seal();
        $this->userService
            ->expects(self::never())
            ->method('findOneById')
            ->seal();
        $this->sessionService->expects(self::never())->method('setUserData');
        $this->sessionService->expects(self::never())->method('destroySession');
        $this->sessionService->expects(self::never())->method('regenerateId');
    }

    private function createRequest(array $getParams = []): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/detail'),
            method: HttpMethod::GET,
            getParams: $getParams === [] ? null : $getParams,
        );
    }
}

class ResourceAuthorizationTestController
{
    #[AuthorizedResource(resourceIdParam: 'id', policy: ResourceAuthorizationTestPolicy::class)]
    public function handle(): void
    {
    }
}

class ResourceAuthorizationTestAuthenticatedController
{
    #[\SmolCms\Service\Core\Attribute\Authenticated(\SmolCms\Data\Constant\AccessLevel::NOVICE)]
    #[AuthorizedResource(resourceIdParam: 'id', policy: ResourceAuthorizationTestPolicy::class)]
    public function handle(): void
    {
    }
}

class ResourceAuthorizationTestPolicy implements ResourcePolicy
{
    public function canAccess(int $resourceId, ?SessionUserData $user, Request $request): bool
    {
        return true;
    }
}
