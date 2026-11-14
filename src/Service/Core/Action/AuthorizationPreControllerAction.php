<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Action;

use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\ApiKeyAuthenticationService;
use SmolCms\Service\Core\Authentication\SessionAuthenticationService;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;

final readonly class AuthorizationPreControllerAction implements PreControllerAction
{
    private const string ACTIVE_USER_STATE = 'active';

    private HandlerMetadata $handlerMetadata;

    public function __construct(
        private SessionAuthenticationService $sessionAuthenticationService,
        private ApiKeyAuthenticationService $apiKeyAuthenticationService,
        private SessionService $sessionService,
        private UserService $userService,
        private ContextService $contextService,
        private CorsService $corsService,
        ?HandlerMetadata $handlerMetadata = null,
    )
    {
        $this->handlerMetadata = $handlerMetadata ?? new HandlerMetadata();
    }

    public function process(Request $request, object $controller, string $handler, array &$handlerArguments): ?Response
    {
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, false);

        $authenticated = $this->handlerMetadata->getAuthenticated($controller, $handler);

        // Refresh the session role snapshot on every request, including handlers that
        // do not require authentication. Otherwise a demoted role would remain usable
        // on the public image list/detail/neighbor/sample routes.
        $sessionUserData = $this->sessionAuthenticationService->resolve();
        $sessionUser = null;
        if ($sessionUserData !== null) {
            $sessionUser = $this->userService->findOneById($sessionUserData->id);
            if ($sessionUser === null || $sessionUser->getState() !== self::ACTIVE_USER_STATE) {
                $this->sessionService->destroySession();
                return new Response(HttpStatus::FORBIDDEN);
            }

            $currentAccessLevel = $sessionUser->getAccessLevel();
            if ($sessionUserData->accessLevel !== $currentAccessLevel) {
                $this->sessionService->regenerateId();
            }
            $sessionUserData = new SessionUserData(
                $sessionUserData->id,
                $sessionUser->getDisplayName(),
                $currentAccessLevel,
            );
            $this->sessionService->setUserData($sessionUserData);
        }

        if ($authenticated === null) {
            return null;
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
                return new Response(HttpStatus::FORBIDDEN);
            }
            $sessionUserData = new SessionUserData(
                $userData->id,
                $sessionUser->getDisplayName(),
                $sessionUser->getAccessLevel(),
            );
            $this->sessionService->setUserData($sessionUserData);
            $userData = $sessionUserData;
        }

        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, $authenticatedViaApi);

        if (!$sessionUser instanceof UserEntity) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        if ($sessionUser->getAccessLevel()->value < $authenticated->accessLevel->value) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        return null;
    }
}
