<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication;

use LogicException;
use SensitiveParameter;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\DTO\WebAuthnLoginResult;
use SmolCms\Data\DTO\WebAuthnPendingLogin;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\Authentication\Exception\WebAuthnLoginAccountUnavailableException;
use SmolCms\Service\Core\RateLimitPolicyService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\WebAuthn\AssertionResponse;
use SmolCms\Service\WebAuthn\Exception\WebAuthnCeremonyException;
use SmolCms\Service\WebAuthn\Exception\WebAuthnValidationException;
use SmolCms\Service\WebAuthn\WebAuthnCeremonyService;

/**
 * Password-plus-WebAuthn second-factor login for cookie sessions. A successful
 * password check starts an anonymous pending login with a fresh challenge; only
 * a valid assertion against that challenge binds the authenticated session.
 */
readonly class WebAuthnLoginService
{
    public function __construct(
        private SessionService $sessionService,
        private WebAuthnCeremonyService $ceremonyService,
        private UserService $userService,
        private RateLimitPolicyService $rateLimitPolicyService,
        private LoginSessionCompletionService $loginSessionCompletionService,
    ) {
    }

    /**
     * Starts a pending second-factor login when the user has registered keys.
     *
     * @return array<string, mixed>|null Assertion options, or null when normal
     *     password-only login applies.
     */
    public function beginSecondFactor(Url $url, UserEntity $user, ?string $clientAddress): ?array
    {
        $userId = $user->getId();
        if ($userId === null || $userId < 1) {
            throw new LogicException('WebAuthn login requires a persisted user.');
        }
        if (!$this->ceremonyService->hasCredentials($userId)) {
            return null;
        }
        return $this->ceremonyService->beginLogin($url, $user, $clientAddress);
    }

    /**
     * Replaces the pending login challenge with fresh assertion options.
     *
     * @return array<string, mixed>|null Null when no unexpired pending login for
     *     an active user exists.
     */
    public function refreshOptions(Url $url): ?array
    {
        $pending = $this->sessionService->getPendingWebAuthnLogin();
        if ($pending === null) {
            return null;
        }
        $user = $this->userService->findOneById($pending->userId);
        if ($user === null || !UserState::isActive($user->getState())) {
            $this->sessionService->clearWebAuthnPendingLogin();
            return null;
        }
        return $this->ceremonyService->refreshLoginOptions($url);
    }

    /**
     * Verifies the login assertion, updates the credential and login record in
     * one transaction, and starts the authenticated session on success.
     */
    public function verify(
        Url $url,
        #[SensitiveParameter] AssertionResponse $assertion,
    ): WebAuthnLoginResult {
        $pending = $this->sessionService->getPendingWebAuthnLogin();
        if ($pending === null) {
            return WebAuthnLoginResult::invalid();
        }
        $account = $this->userService->findOneById($pending->userId);
        if ($account === null || !UserState::isActive($account->getState())) {
            $this->sessionService->clearWebAuthnPendingLogin();
            return WebAuthnLoginResult::invalid();
        }

        $retryAfter = $this->rateLimitPolicyService->checkLoginAttempt(
            $pending->loginName,
            $pending->clientAddress,
        );
        if ($retryAfter !== null) {
            $this->sessionService->consumeWebAuthnLoginChallenge($pending->userId);
            return WebAuthnLoginResult::rateLimited($retryAfter);
        }

        try {
            $challenge = $this->sessionService->consumeWebAuthnLoginChallenge($pending->userId);
            if ($challenge === null) {
                throw new WebAuthnCeremonyException('WebAuthn login challenge is missing or expired.');
            }
            $user = $this->userService->runInTransaction(function () use (
                $url,
                $pending,
                $assertion,
                $challenge,
            ): UserEntity {
                $this->ceremonyService->verifyLoginAssertion($url, $pending->userId, $assertion, $challenge);
                $loggedInUser = $this->userService->recordSuccessfulLogin(
                    $pending->userId,
                    $pending->clientAddress,
                );
                if ($loggedInUser === null) {
                    throw new WebAuthnLoginAccountUnavailableException();
                }
                return $loggedInUser;
            });
        } catch (WebAuthnLoginAccountUnavailableException) {
            $this->sessionService->clearWebAuthnPendingLogin();
            return WebAuthnLoginResult::invalid();
        } catch (WebAuthnCeremonyException|WebAuthnValidationException) {
            $this->clearChallengeAndRecordFailure($pending);
            return WebAuthnLoginResult::invalid();
        }

        $this->sessionService->clearWebAuthnPendingLogin();
        $sessionUserData = $this->loginSessionCompletionService->complete(
            $user,
            $pending->loginName,
        );
        if ($sessionUserData === null) {
            $this->sessionService->destroySession();
            return WebAuthnLoginResult::invalid();
        }
        return WebAuthnLoginResult::success($sessionUserData, $user->getTheme());
    }

    private function clearChallengeAndRecordFailure(WebAuthnPendingLogin $pending): void
    {
        $this->sessionService->consumeWebAuthnLoginChallenge($pending->userId);
        $this->rateLimitPolicyService->recordLoginFailure(
            $pending->loginName,
            $pending->clientAddress,
            $pending->userId,
        );
    }
}
