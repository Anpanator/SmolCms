<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Action;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Action\AuthorizationPreControllerAction;
use SmolCms\Service\Core\Authentication\ApiKeyAuthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Authentication\SessionAuthenticationService;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Attribute\CorsEnabled;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\UserFixtureTrait;

class AuthorizationPreControllerActionTest extends SimpleTestCase
{
    use UserFixtureTrait;

    private AuthorizationPreControllerAction $action;

    #[Mock(SessionAuthenticationService::class)]
    private SessionAuthenticationService|MockObject $sessionAuthenticationService;

    #[Mock(ApiKeyAuthenticationService::class)]
    private ApiKeyAuthenticationService|MockObject $apiKeyAuthenticationService;

    #[Mock(SessionService::class)]
    private SessionService|MockObject $sessionService;

    #[Mock(UserService::class)]
    private UserService|MockObject $userService;

    #[Stub(Request::class)]
    private Request|MockObject $request;

    private ContextService $contextService;
    private RequestIdentityService $requestIdentityService;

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
        );
    }

    public function testProcessReturnsNullWhenNoAuthenticatedAttribute(): void
    {
        self::assertTrue($this->action->appliesTo(
            $this->request,
            new AuthorizationPreControllerActionTest_NoAuthController(),
            'handle',
        ));
        $controller = new AuthorizationPreControllerActionTest_NoAuthController();
        $request = $this->request;
        $handlerArguments = [];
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
        $this->sessionService->expects(self::never())->method('destroySession');
        $this->sessionService->expects(self::never())->method('setUserData');
        $this->sessionService->expects(self::never())->method('regenerateId');

        $result = $this->action->process($request, $controller, 'handle', $handlerArguments);

        self::assertNull($result);
        self::assertNull($this->requestIdentityService->getUserData());
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
    }

    public function testProcessRefreshesSessionSnapshotForUnprotectedHandler(): void
    {
        $controller = new AuthorizationPreControllerActionTest_NoAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Stale name', AccessLevel::NOVICE))
            ->seal();
        $this->apiKeyAuthenticationService
            ->expects(self::never())
            ->method('resolve')
            ->seal();
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Fresh name', AccessLevel::FELLOW))
            ->seal();
        $this->sessionService->method('isSessionSecurityContextValid')->willReturn(true);
        $this->sessionService
            ->expects(self::once())
            ->method('regenerateId');
        $this->sessionService
            ->expects(self::once())
            ->method('setUserData')
            ->with(self::callback(static fn(SessionUserData $data): bool => (
                $data->id === 1
                && $data->displayName === 'Fresh name'
                && $data->accessLevel === AccessLevel::FELLOW
            )));
        $this->sessionService->expects(self::never())->method('destroySession');

        $result = $this->action->process($request, $controller, 'handle', $handlerArguments);

        self::assertNull($result);
        self::assertSame(1, $this->requestIdentityService->getUserId());
        self::assertSame('Fresh name', $this->requestIdentityService->getUserData()?->displayName);
        self::assertSame(AccessLevel::FELLOW, $this->requestIdentityService->getAccessLevel());
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
    }

    public function testProcessDestroysSessionAndAllowsUnprotectedHandlerForNonActiveUser(): void
    {
        $controller = new AuthorizationPreControllerActionTest_NoAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Banned user', AccessLevel::FELLOW))
            ->seal();
        $this->apiKeyAuthenticationService->expects(self::never())->method('resolve');
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Banned user', AccessLevel::FELLOW, 'banned'))
            ->seal();
        $this->sessionService->expects(self::once())->method('destroySession');
        $this->sessionService->expects(self::never())->method('setUserData');
        $this->sessionService->expects(self::never())->method('regenerateId');

        $result = $this->action->process($request, $controller, 'handle', $handlerArguments);

        self::assertNull($result, 'the request must continue as anonymous');
    }

    public function testProcessDestroysSessionAndReturnsUnauthorizedForNonActiveUserOnProtectedHandler(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Disabled user', AccessLevel::ADMIN))
            ->seal();
        $this->apiKeyAuthenticationService->expects(self::never())->method('resolve');
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Disabled user', AccessLevel::ADMIN, 'disabled'))
            ->seal();
        $this->sessionService->expects(self::once())->method('destroySession');
        $this->sessionService->expects(self::never())->method('setUserData');

        $result = $this->action->process($request, $controller, 'restrictedFellow', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::UNAUTHORIZED, $result->getStatus());
    }

    public function testProcessReturnsUnauthorizedWhenNoSessionOrApiKeyIsPresent(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(null)
            ->seal();
        $this->apiKeyAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->with(self::identicalTo($request))
            ->willReturn(null)
            ->seal();
        $this->userService
            ->expects(self::never())
            ->method('findOneById')
            ->seal();
        $this->sessionService->expects(self::never())->method('setUserData');

        $result = $this->action->process($request, $controller, 'apiRestrictedFellow', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::UNAUTHORIZED, $result->getStatus());
    }

    public function testProcessDoesNotConsultApiKeyDelegateWhenEndpointIsNotApiEnabled(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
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

        $result = $this->action->process($request, $controller, 'restrictedFellow', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::UNAUTHORIZED, $result->getStatus());
    }

    public function testProcessRejectsCrossOriginSessionIdentityForCorsHandler(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/upload-image'),
            method: HttpMethod::POST,
            headers: [
                HttpHeader::ORIGIN->value => 'https://app.example',
                HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
            ],
        );
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Session name', AccessLevel::NOVICE))
            ->seal();
        $this->apiKeyAuthenticationService->expects(self::never())->method('resolve');
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Session name', AccessLevel::NOVICE))
            ->seal();
        $this->sessionService->method('isSessionSecurityContextValid')->willReturn(true);
        $this->sessionService->expects(self::never())->method('setUserData');
        $this->sessionService->expects(self::never())->method('destroySession');

        $result = $this->action->process($request, $controller, 'corsApiUpload', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::FORBIDDEN, $result->getStatus());
    }

    public function testProcessReturnsNullWhenSessionUserHasSufficientAccessLevel(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Stale name', AccessLevel::NOVICE))
            ->seal();
        $this->apiKeyAuthenticationService->expects(self::never())->method('resolve');
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Fresh name', AccessLevel::WIZARD))
            ->seal();
        $this->sessionService->method('isSessionSecurityContextValid')->willReturn(true);
        $this->sessionService->expects(self::once())->method('regenerateId');
        $this->sessionService->expects(self::once())->method('setUserData');
        $this->sessionService->expects(self::never())->method('destroySession');

        $result = $this->action->process($request, $controller, 'restrictedFellow', $handlerArguments);

        self::assertNull($result);
    }

    public function testProcessReturnsNullWhenSessionUserMatchesRequiredAccessLevel(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Session name', AccessLevel::FELLOW))
            ->seal();
        $this->apiKeyAuthenticationService->expects(self::never())->method('resolve');
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Session name', AccessLevel::FELLOW))
            ->seal();
        $this->sessionService->method('isSessionSecurityContextValid')->willReturn(true);
        $this->sessionService->expects(self::never())->method('regenerateId');
        $this->sessionService->expects(self::never())->method('setUserData');
        $this->sessionService->expects(self::never())->method('destroySession');

        $result = $this->action->process($request, $controller, 'restrictedFellow', $handlerArguments);

        self::assertNull($result);
        self::assertSame('Session name', $this->requestIdentityService->getUserData()?->displayName);
        self::assertSame(1, $this->requestIdentityService->getUserEntity()?->getId());
    }

    public function testProcessWritesOnlyTheDisplayNameChangeWithoutRotatingTheSession(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Old name', AccessLevel::FELLOW))
            ->seal();
        $this->apiKeyAuthenticationService->expects(self::never())->method('resolve');
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'New name', AccessLevel::FELLOW))
            ->seal();
        $this->sessionService->method('isSessionSecurityContextValid')->willReturn(true);
        $this->sessionService->expects(self::never())->method('regenerateId');
        $this->sessionService
            ->expects(self::once())
            ->method('setUserData')
            ->with(self::callback(static fn(SessionUserData $data): bool => (
                $data->id === 1
                && $data->displayName === 'New name'
                && $data->accessLevel === AccessLevel::FELLOW
            )));
        $this->sessionService->expects(self::never())->method('destroySession');

        $result = $this->action->process($request, $controller, 'restrictedFellow', $handlerArguments);

        self::assertNull($result);
        self::assertSame('New name', $this->requestIdentityService->getUserData()?->displayName);
        self::assertSame(1, $this->requestIdentityService->getUserEntity()?->getId());
    }

    public function testProcessAcceptsApiKeyAsRequestIdentityWithoutWritingSessionData(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(null)
            ->seal();
        $this->apiKeyAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->with(self::identicalTo($request))
            ->willReturn(new SessionUserData(1, 'Stale name', AccessLevel::NOVICE))
            ->seal();
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Fresh name', AccessLevel::FELLOW))
            ->seal();
        $this->sessionService->expects(self::never())->method('setUserData');
        $this->sessionService->expects(self::never())->method('destroySession');
        $this->sessionService->expects(self::never())->method('startSession');
        $this->sessionService->expects(self::never())->method('resumeSession');
        $this->sessionService->expects(self::never())->method('regenerateId');

        $result = $this->action->process($request, $controller, 'apiRestrictedFellow', $handlerArguments);

        self::assertNull($result);
        $identity = $this->requestIdentityService->getUserData();
        self::assertNotNull($identity);
        self::assertSame(1, $identity->id);
        self::assertSame('Fresh name', $identity->displayName);
        self::assertSame(AccessLevel::FELLOW, $identity->accessLevel);
        self::assertTrue($this->requestIdentityService->isAuthenticatedViaApi());
        self::assertTrue($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API));
    }

    public function testProcessAcceptsApiKeyWithoutRegeneratingSessionIdWhenLevelChanges(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(null);
        $this->apiKeyAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->with(self::identicalTo($request))
            ->willReturn(new SessionUserData(1, 'Stored name', AccessLevel::NOVICE))
            ->seal();
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Fresh name', AccessLevel::FELLOW))
            ->seal();
        $this->sessionService->expects(self::never())->method('regenerateId');
        $this->sessionService->expects(self::never())->method('setUserData');

        $result = $this->action->process($request, $controller, 'apiRestrictedFellow', $handlerArguments);

        self::assertNull($result);
        self::assertSame(AccessLevel::FELLOW, $this->requestIdentityService->getAccessLevel());
        self::assertTrue($this->requestIdentityService->isAuthenticatedViaApi());
    }

    public function testProcessClearsThePreviousApiKeyIdentityBeforeTheNextRequest(): void
    {
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::exactly(2))
            ->method('resolve')
            ->willReturn(null);
        $this->apiKeyAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'API user', AccessLevel::FELLOW));
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'API user', AccessLevel::FELLOW));
        $this->sessionService->expects(self::never())->method('setUserData');

        $apiResult = $this->action->process(
            $request,
            new AuthorizationPreControllerActionTest_WithAuthController(),
            'apiRestrictedFellow',
            $handlerArguments,
        );
        self::assertNull($apiResult);
        self::assertSame(1, $this->requestIdentityService->getUserId());

        $anonymousResult = $this->action->process(
            $request,
            new AuthorizationPreControllerActionTest_NoAuthController(),
            'handle',
            $handlerArguments,
        );

        self::assertNull($anonymousResult);
        self::assertNull($this->requestIdentityService->getUserData());
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
        self::assertFalse($this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API));
    }

    public function testProcessRejectsApiKeyOfNonActiveOwner(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(null);
        $this->apiKeyAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Banned owner', AccessLevel::ADMIN))
            ->seal();
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Banned owner', AccessLevel::ADMIN, 'banned'))
            ->seal();
        $this->sessionService->expects(self::never())->method('destroySession');
        $this->sessionService->expects(self::never())->method('setUserData');

        $result = $this->action->process($request, $controller, 'apiRestrictedFellow', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::FORBIDDEN, $result->getStatus());
        self::assertNull($this->requestIdentityService->getUserData());
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
    }

    public function testProcessForbidsApiKeyUserBelowRequiredAccessLevel(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(null);
        $this->apiKeyAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Test', AccessLevel::WIZARD))
            ->seal();
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'test', AccessLevel::FELLOW))
            ->seal();
        $this->sessionService->expects(self::never())->method('setUserData');
        $this->sessionService->expects(self::never())->method('destroySession');
        $this->sessionService->expects(self::never())->method('regenerateId');

        $result = $this->action->process($request, $controller, 'apiRestrictedWizard', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::FORBIDDEN, $result->getStatus());
        self::assertSame(AccessLevel::FELLOW, $this->requestIdentityService->getAccessLevel());
    }

    public function testProcessUsesSessionUserAndCurrentDatabaseAccessLevel(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Stale display name', AccessLevel::ADMIN))
            ->seal();
        $this->apiKeyAuthenticationService
            ->expects(self::never())
            ->method('resolve')
            ->seal();
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Current display name', AccessLevel::NOVICE))
            ->seal();
        $this->sessionService->method('isSessionSecurityContextValid')->willReturn(true);
        $this->sessionService
            ->expects(self::once())
            ->method('regenerateId');
        $this->sessionService
            ->expects(self::once())
            ->method('setUserData')
            ->with(self::callback(static fn(SessionUserData $data): bool => (
                $data->displayName === 'Current display name'
                && $data->accessLevel === AccessLevel::NOVICE
            )));

        $result = $this->action->process($request, $controller, 'restrictedWizard', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::FORBIDDEN, $result->getStatus());
    }

    public function testProcessDestroysSessionAndReturnsUnauthorizedWhenFreshSecurityContextIsInvalid(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Session name', AccessLevel::FELLOW))
            ->seal();
        $this->apiKeyAuthenticationService->expects(self::never())->method('resolve');
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Session name', AccessLevel::FELLOW))
            ->seal();
        $this->sessionService
            ->expects(self::once())
            ->method('isSessionSecurityContextValid')
            ->with(true)
            ->willReturn(false);
        $this->sessionService->expects(self::never())->method('regenerateId');
        $this->sessionService->expects(self::never())->method('setUserData');
        $this->sessionService->expects(self::once())->method('destroySession');

        $result = $this->action->process($request, $controller, 'restrictedFellow', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::UNAUTHORIZED, $result->getStatus());
        self::assertNull($this->requestIdentityService->getUserData());
    }

    public function testProcessDestroysSessionWhenSecurityContextIsInvalidAfterSnapshotRotation(): void
    {
        $controller = new AuthorizationPreControllerActionTest_NoAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'Stale name', AccessLevel::NOVICE))
            ->seal();
        $this->apiKeyAuthenticationService->expects(self::never())->method('resolve');
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(self::newUserEntity(1, 'test-user', 'Fresh name', AccessLevel::FELLOW))
            ->seal();
        $securityChecks = [];
        $this->sessionService
            ->expects(self::exactly(2))
            ->method('isSessionSecurityContextValid')
            ->willReturnCallback(static function (bool $fresh = false) use (&$securityChecks): bool {
                $securityChecks[] = $fresh;
                return $fresh;
            });
        $this->sessionService
            ->expects(self::once())
            ->method('regenerateId')
            ->with(false, false);
        $this->sessionService->expects(self::never())->method('setUserData');
        $this->sessionService->expects(self::once())->method('destroySession');

        $result = $this->action->process($request, $controller, 'handle', $handlerArguments);

        self::assertNull($result, 'the request must continue as anonymous');
        self::assertSame([true, false], $securityChecks);
        self::assertNull($this->requestIdentityService->getUserData());
    }

    public function testProcessDestroysSessionAndReturnsUnauthorizedWhenSessionUserNoLongerExists(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'deleted user', AccessLevel::ADMIN));
        $this->apiKeyAuthenticationService
            ->expects(self::never())
            ->method('resolve')
            ->seal();
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(null)
            ->seal();
        $this->sessionService
            ->expects(self::once())
            ->method('destroySession')
            ->seal();

        $result = $this->action->process($request, $controller, 'restrictedFellow', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::UNAUTHORIZED, $result->getStatus());
    }

    public function testProcessFailsClosedWithoutDestroyingSessionWhenApiKeyOwnerNoLongerExists(): void
    {
        $controller = new AuthorizationPreControllerActionTest_WithAuthController();
        $request = $this->request;
        $handlerArguments = [];
        $this->sessionAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(null);
        $this->apiKeyAuthenticationService
            ->expects(self::once())
            ->method('resolve')
            ->willReturn(new SessionUserData(1, 'deleted user', AccessLevel::WIZARD))
            ->seal();
        $this->userService
            ->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn(null)
            ->seal();
        $this->sessionService
            ->expects(self::never())
            ->method('destroySession');

        $result = $this->action->process($request, $controller, 'apiRestrictedFellow', $handlerArguments);

        self::assertNotNull($result);
        self::assertSame(HttpStatus::FORBIDDEN, $result->getStatus());
    }

}

class AuthorizationPreControllerActionTest_NoAuthController
{
    public function handle(): void
    {
    }
}

class AuthorizationPreControllerActionTest_WithAuthController
{
    #[Authenticated(AccessLevel::FELLOW)]
    public function restrictedFellow(): void
    {
    }

    #[Authenticated(AccessLevel::WIZARD)]
    public function restrictedWizard(): void
    {
    }

    #[Authenticated(AccessLevel::FELLOW, apiEnabled: true)]
    public function apiRestrictedFellow(): void
    {
    }

    #[Authenticated(AccessLevel::WIZARD, apiEnabled: true)]
    public function apiRestrictedWizard(): void
    {
    }

    #[CorsEnabled]
    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function corsApiUpload(): void
    {
    }
}
