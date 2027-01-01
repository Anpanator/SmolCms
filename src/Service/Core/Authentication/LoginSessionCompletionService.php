<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication;

use LogicException;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\RateLimitPolicyService;
use SmolCms\Service\Core\Session\SessionService;

/**
 * Completes a verified password or WebAuthn login: binds the fresh user
 * snapshot to a new authenticated session, enforces the session security
 * context, resets the per-login-name rate limit, and resets quick tags.
 */
readonly class LoginSessionCompletionService
{
    public function __construct(
        private SessionService $sessionService,
        private RateLimitPolicyService $rateLimitPolicyService,
    ) {
    }

    /**
     * Returns the authenticated session user data, or null when the session
     * security context or stored identity cannot be validated.
     */
    public function complete(UserEntity $user, string $loginName): ?SessionUserData
    {
        $userId = $user->getId();
        if ($userId === null) {
            throw new LogicException('Successful login has no user ID.');
        }
        $sessionUserData = new SessionUserData(
            $userId,
            $user->getDisplayName(),
            $user->getAccessLevel(),
        );
        $this->sessionService->startSessionForLogin();
        $this->sessionService->setAuthenticatedUserData($sessionUserData);
        $this->sessionService->regenerateId();
        if (!$this->sessionService->isSessionSecurityContextValid(fresh: true)
            || $this->sessionService->getUserData() === null
        ) {
            return null;
        }
        $this->rateLimitPolicyService->resetLoginName($loginName);
        $this->sessionService->setQuickTagsEnabled(false);
        return $sessionUserData;
    }
}
