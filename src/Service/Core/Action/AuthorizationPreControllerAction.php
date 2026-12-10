<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Action;

use InvalidArgumentException;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\Authentication\ApiKeyAuthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Authentication\SessionAuthenticationService;
use SmolCms\Service\Core\Authorization\ResourcePolicy;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;

final readonly class AuthorizationPreControllerAction implements PreControllerAction
{
    private const string ACTIVE_USER_STATE = UserState::ACTIVE->value;

    private HandlerMetadata $handlerMetadata;

    public function __construct(
        private SessionAuthenticationService $sessionAuthenticationService,
        private ApiKeyAuthenticationService $apiKeyAuthenticationService,
        private SessionService $sessionService,
        private UserService $userService,
        private RequestIdentityService $requestIdentityService,
        private CorsService $corsService,
        ?HandlerMetadata $handlerMetadata = null,
        private ?ServiceBuilder $serviceBuilder = null,
    )
    {
        $this->handlerMetadata = $handlerMetadata ?? new HandlerMetadata();
    }

    public function appliesTo(Request $request, object $controller, string $handler): bool
    {
        // Always applies: it refreshes the role snapshot even for public
        // handlers and resolves resource-level policies from the attributes.
        return true;
    }

    public function process(Request $request, object $controller, string $handler, array &$handlerArguments): ?Response
    {
        // Every simulated or real request starts without an identity. The
        // request identity is request-scoped context, never session data.
        $this->requestIdentityService->clear();

        $authenticated = $this->handlerMetadata->getAuthenticated($controller, $handler);

        // Refresh the session role snapshot on every request, including handlers that
        // do not require authentication. Otherwise a demoted role would remain usable
        // on the public image list/detail/neighbor/sample routes.
        $sessionUserData = $this->sessionAuthenticationService->resolve();
        $sessionUser = null;
        if ($sessionUserData !== null) {
            $sessionUser = $this->userService->findOneById($sessionUserData->id);
            if ($sessionUser === null || $sessionUser->getState() !== self::ACTIVE_USER_STATE) {
                // The account behind this session was deleted or disabled.
                // Drop the server-side session and continue as anonymous so the
                // client can still reach /api/session, log in, or log out.
                // Protected handlers fall through to the usual 401 below.
                $this->sessionService->destroySession();
                $sessionUserData = null;
                $sessionUser = null;
            } else {
                $currentUserData = new SessionUserData(
                    $sessionUserData->id,
                    $sessionUser->getDisplayName(),
                    $sessionUser->getAccessLevel(),
                );
                $snapshotChanged = $sessionUserData->displayName !== $currentUserData->displayName
                    || $sessionUserData->accessLevel !== $currentUserData->accessLevel;
                if ($snapshotChanged) {
                    if ($sessionUserData->accessLevel !== $currentUserData->accessLevel) {
                        $this->sessionService->regenerateId(rotateCsrfToken: false);
                    }
                    // Writing an unchanged snapshot would mark the session as
                    // modified and make PHP rewrite the row on every request.
                    $this->sessionService->setUserData($currentUserData);
                }
                $sessionUserData = $currentUserData;
                $this->requestIdentityService->setSessionUser($currentUserData, $sessionUser);
            }
        }

        if ($authenticated === null) {
            return $this->authorizeResource(
                $request,
                $controller,
                $handler,
                $handlerArguments,
                $sessionUserData,
            );
        }

        $userData = $sessionUserData;
        $authenticatedViaApi = false;

        if ($userData === null && $authenticated->apiEnabled) {
            $userData = $this->apiKeyAuthenticationService->resolve($request);
            $authenticatedViaApi = $userData !== null;
        }

        if ($userData === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        // Cross-origin CORS handlers only accept API-key identities. Session
        // authentication stays same-origin even when a Bearer header is present.
        if (!$authenticatedViaApi
            && $this->handlerMetadata->isCorsEnabled($controller, $handler)
            && $this->corsService->isCrossOrigin($request)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        if ($authenticatedViaApi) {
            $sessionUser = $this->userService->findOneById($userData->id);
            if ($sessionUser === null || $sessionUser->getState() !== self::ACTIVE_USER_STATE) {
                // An orphaned or disabled key owner gets 403 without touching
                // the browser session (there may not even be one).
                return new Response(HttpStatus::FORBIDDEN);
            }
            $userData = new SessionUserData(
                $userData->id,
                $sessionUser->getDisplayName(),
                $sessionUser->getAccessLevel(),
            );
            $this->requestIdentityService->setApiUser($userData, $sessionUser);
        }

        if (!$sessionUser instanceof UserEntity) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        if ($sessionUser->getAccessLevel()->value < $authenticated->accessLevel->value) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        return $this->authorizeResource(
            $request,
            $controller,
            $handler,
            $handlerArguments,
            $userData,
        );
    }

    /**
     * @param array<string, string> $handlerArguments
     */
    private function authorizeResource(
        Request          $request,
        object           $controller,
        string           $handler,
        array            $handlerArguments,
        ?SessionUserData $userData,
    ): ?Response
    {
        $authorizedResource = $this->handlerMetadata->getAuthorizedResource($controller, $handler);
        if ($authorizedResource === null) {
            return null;
        }

        $resourceId = $this->resolveResourceId(
            $authorizedResource->resourceIdParam,
            $request,
            $handlerArguments,
        );
        if ($resourceId === null) {
            // Missing or malformed ids are reported as 400 by request mapping
            // and validation. The handler only runs with a valid resource id.
            return null;
        }

        if ($this->serviceBuilder === null) {
            throw new InvalidStateException('Resource authorization requires the service builder.');
        }
        $policy = $this->serviceBuilder->getService($authorizedResource->policy);
        if (!$policy instanceof ResourcePolicy) {
            throw new InvalidArgumentException(
                "Resource policy {$authorizedResource->policy} must implement " . ResourcePolicy::class . '.'
            );
        }

        if (!$policy->canAccess($resourceId, $userData, $request)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        return null;
    }

    /**
     * @param array<string, string> $handlerArguments
     */
    private function resolveResourceId(string $parameterName, Request $request, array $handlerArguments): ?int
    {
        $value = $handlerArguments[$parameterName]
            ?? $request->getParams[$parameterName]
            ?? $request->postParams[$parameterName]
            ?? null;

        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '' || !ctype_digit($value)) {
            return null;
        }
        $resourceId = (int)$value;

        return $resourceId > 0 ? $resourceId : null;
    }
}
