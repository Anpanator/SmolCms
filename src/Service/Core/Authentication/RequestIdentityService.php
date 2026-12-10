<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Service\Core\ContextService;

/**
 * Request-scoped identity for the current HTTP request.
 *
 * The identity comes either from the cookie session or from a Bearer API key and
 * is stored in ContextService, so it is discarded with the request. It never
 * writes session data; SessionService remains the only owner of the cookie
 * session (login, logout, CSRF token, and session-page data).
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
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, false);
    }

    public function setSessionUser(SessionUserData $userData): void
    {
        $this->setUserData($userData, authenticatedViaApi: false);
    }

    public function setApiUser(SessionUserData $userData): void
    {
        $this->setUserData($userData, authenticatedViaApi: true);
    }

    public function getUserData(): ?SessionUserData
    {
        $userData = $this->contextService->getContext(ContextKey::REQUEST_USER);

        return $userData instanceof SessionUserData ? $userData : null;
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

    private function setUserData(SessionUserData $userData, bool $authenticatedViaApi): void
    {
        $this->contextService->setContext(ContextKey::REQUEST_USER, $userData);
        $this->contextService->setContext(ContextKey::AUTHENTICATED_VIA_API, $authenticatedViaApi);
    }
}
