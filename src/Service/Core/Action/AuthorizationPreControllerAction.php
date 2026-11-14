<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Action;

use ReflectionMethod;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\ApiKeyAuthenticationService;
use SmolCms\Service\Core\Authentication\SessionAuthenticationService;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;

final readonly class AuthorizationPreControllerAction implements PreControllerAction
{
    private const string ACTIVE_USER_STATE = 'active';

    public function __construct(
        private SessionAuthenticationService $sessionAuthenticationService,
        private ApiKeyAuthenticationService $apiKeyAuthenticationService,
        private SessionService $sessionService,
        private UserService $userService,
        private ContextService $contextService,
        private CorsService $corsService,
    )
    {
    }

    public function process(Request $request, object $controller, string $handler, array &$handlerArguments): ?Response
    {
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, false);

        $reflectionMethod = new ReflectionMethod($controller, $handler);
        $attributes = $reflectionMethod->getAttributes(Authenticated::class);
        $authenticated = $attributes === [] ? null : $attributes[0]->newInstance();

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
            $this->sessionService->setUserData(new SessionUserData(
                $sessionUserData->id,
                $sessionUser->getDisplayName(),
                $currentAccessLevel,
            ));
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
            && $this->corsService->isCorsEnabled($controller, $handler)
            && $this->corsService->isCrossOrigin($request)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        if ($authenticatedViaApi) {
            $user = $this->userService->findOneById($userData->id);
            if ($user === null || $user->getState() !== self::ACTIVE_USER_STATE) {
                return new Response(HttpStatus::FORBIDDEN);
            }
            $this->sessionService->setUserData(new SessionUserData(
                $userData->id,
                $user->getDisplayName(),
                $user->getAccessLevel(),
            ));
            $sessionUser = $user;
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
