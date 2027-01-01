<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Action;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\ApiKeyAuthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Authentication\SessionAuthenticationService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;

final readonly class AuthorizationPreControllerAction implements PreControllerAction
{
    public function __construct(
        private SessionAuthenticationService $sessionAuthenticationService,
        private ApiKeyAuthenticationService $apiKeyAuthenticationService,
        private SessionService $sessionService,
        private UserService $userService,
        private RequestIdentityService $requestIdentityService,
        private CorsService $corsService,
        private HandlerMetadata $handlerMetadata,
    )
    {
    }

    public function appliesTo(Request $request, object $controller, string $handler): bool
    {
        // Always applies: it refreshes the role snapshot even for public handlers.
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
        [$sessionUserData, $sessionUser] = $this->resolveSessionIdentity();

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
            && $this->corsService->isKnownCrossOrigin($request)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        if ($authenticatedViaApi) {
            $apiIdentity = $this->resolveApiIdentity($userData);
            if ($apiIdentity === null) {
                // An orphaned or disabled key owner gets 403 without touching
                // the browser session (there may not even be one).
                return new Response(HttpStatus::FORBIDDEN);
            }
            [$userData, $sessionUser] = $apiIdentity;
            $this->requestIdentityService->setApiUser($userData, $sessionUser);
        }

        if (!$sessionUser instanceof UserEntity) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        if ($sessionUser->getAccessLevel()->value < $authenticated->accessLevel->value) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        return null;
    }

    /**
     * @return array{0: ?SessionUserData, 1: ?UserEntity}
     */
    private function resolveSessionIdentity(): array
    {
        $sessionUserData = $this->sessionAuthenticationService->resolve();
        if ($sessionUserData === null) {
            return [null, null];
        }

        $sessionUser = $this->userService->findOneById($sessionUserData->id);
        if ($sessionUser === null || !UserState::isActive($sessionUser->getState())) {
            // The account behind this session was deleted or disabled.
            // Drop the server-side session and continue as anonymous so the
            // client can still reach /api/session, log in, or log out.
            // Protected handlers fall through to the usual 401 below.
            return $this->invalidateSessionIdentity();
        }
        if (!$this->sessionService->isSessionSecurityContextValid(fresh: true)) {
            // Logout may have advanced the generation after session resume
            // but before authorization. Do not use the stale snapshot.
            return $this->invalidateSessionIdentity();
        }

        $currentUserData = $this->buildSessionUserData($sessionUserData->id, $sessionUser);
        // Writing an unchanged snapshot would mark the session as modified and
        // make PHP rewrite the row on every request.
        if ($sessionUserData->displayName !== $currentUserData->displayName
            || $sessionUserData->accessLevel !== $currentUserData->accessLevel
        ) {
            if (!$this->refreshSessionSnapshot($sessionUserData, $currentUserData)) {
                return $this->invalidateSessionIdentity();
            }
        }

        $this->requestIdentityService->setSessionUser($currentUserData, $sessionUser);
        return [$currentUserData, $sessionUser];
    }

    /**
     * Rotates the session ID on an access-level change, then persists the
     * refreshed snapshot only while the security context is still valid.
     */
    private function refreshSessionSnapshot(
        SessionUserData $previousUserData,
        SessionUserData $currentUserData,
    ): bool {
        if ($previousUserData->accessLevel !== $currentUserData->accessLevel) {
            $this->sessionService->regenerateId(
                rotateCsrfToken: false,
                freshSecurityCheck: false,
            );
        }
        if (!$this->sessionService->isSessionSecurityContextValid()) {
            return false;
        }
        $this->sessionService->setUserData($currentUserData);
        return true;
    }

    /**
     * @return array{0: null, 1: null}
     */
    private function invalidateSessionIdentity(): array
    {
        $this->sessionService->destroySession();
        return [null, null];
    }

    private function buildSessionUserData(int $userId, UserEntity $user): SessionUserData
    {
        return new SessionUserData(
            $userId,
            $user->getDisplayName(),
            $user->getAccessLevel(),
        );
    }

    /**
     * @return array{0: SessionUserData, 1: UserEntity}|null
     */
    private function resolveApiIdentity(SessionUserData $apiUserData): ?array
    {
        $user = $this->userService->findOneById($apiUserData->id);
        if ($user === null || !UserState::isActive($user->getState())) {
            return null;
        }
        return [
            $this->buildSessionUserData($apiUserData->id, $user),
            $user,
        ];
    }
}
