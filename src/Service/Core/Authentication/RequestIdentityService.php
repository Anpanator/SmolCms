<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication;

use LogicException;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\ContextService;

/**
 * Request-scoped identity for the current HTTP request.
 *
 * The identity comes either from the cookie session or from a Bearer API key and
 * is stored in ContextService, so it is discarded with the request. It never
 * writes session data; SessionService remains the only owner of the cookie
 * session (login, logout, CSRF token, and session-page data).
 *
 * Authorization also stores the freshly loaded user row it used for the role
 * check. Controllers can read that row for the rest of the request instead of
 * loading the same user again; it is still refreshed from the database at the
 * start of every request.
 *
 * AUTHENTICATED_VIA_API is kept in sync because audit writers use it to append
 * the `via=api` marker.
 */
readonly class RequestIdentityService
{
    public function __construct(private ContextService $contextService)
    {
    }

    public function clear(): void
    {
        $this->contextService->setContext(ContextKey::REQUEST_USER, null);
        $this->contextService->setContext(ContextKey::REQUEST_USER_ENTITY, null);
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, false);
    }

    public function setSessionUser(SessionUserData $userData, ?UserEntity $user = null): void
    {
        $this->setUserData($userData, $user, authenticatedViaApi: false);
    }

    public function setApiUser(SessionUserData $userData, ?UserEntity $user = null): void
    {
        $this->setUserData($userData, $user, authenticatedViaApi: true);
    }

    public function getUserData(): ?SessionUserData
    {
        $userData = $this->contextService->getContext(ContextKey::REQUEST_USER);

        return $userData instanceof SessionUserData ? $userData : null;
    }

    /**
     * Identity for handlers guarded by #[Authenticated]. The authorization
     * pre-controller action rejects anonymous requests before the handler runs,
     * so a missing identity is a programming error rather than a client error.
     *
     * @throws LogicException when the handler invariant is broken.
     */
    public function requireUserData(): SessionUserData
    {
        return $this->getUserData()
            ?? throw new LogicException('An authenticated handler ran without a request identity.');
    }

    public function getUserEntity(): ?UserEntity
    {
        $user = $this->contextService->getContext(ContextKey::REQUEST_USER_ENTITY);

        return $user instanceof UserEntity ? $user : null;
    }

    public function getUserId(): ?int
    {
        return $this->getUserData()?->id;
    }

    public function getAccessLevel(): ?AccessLevel
    {
        return $this->getUserData()?->accessLevel;
    }

    public function isAuthenticatedViaApi(): bool
    {
        return $this->contextService->getContext(ContextKey::AUTHENTICATED_VIA_API) === true;
    }

    private function setUserData(
        SessionUserData $userData,
        ?UserEntity $user,
        bool $authenticatedViaApi,
    ): void {
        $this->contextService->setContext(ContextKey::REQUEST_USER, $userData);
        $this->contextService->setContext(ContextKey::REQUEST_USER_ENTITY, $user);
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, $authenticatedViaApi);
    }
}
