<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication;

use LogicException;
use SensitiveParameter;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\DTO\WebAuthnLoginResult;
use SmolCms\Data\DTO\WebAuthnPendingLogin;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\Authentication\Exception\WebAuthnLoginAccountUnavailableException;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\DB\RateLimitService;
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
    private const string ACTIVE_USER_STATE = UserState::ACTIVE->value;

    public function __construct(
        private SessionService $sessionService,
        private WebAuthnCeremonyService $ceremonyService,
        private UserService $userService,
        private RateLimitService $rateLimitService,
        private GlobalSettingsService $globalSettingsService,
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
        if ($user === null || $user->getState() !== self::ACTIVE_USER_STATE) {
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
        if ($account === null || $account->getState() !== self::ACTIVE_USER_STATE) {
            $this->sessionService->clearWebAuthnPendingLogin();
            return WebAuthnLoginResult::invalid();
        }

        $rateLimitKeys = $this->loginRateLimitKeys($pending->loginName, $pending->clientAddress);
        $retryAfter = $this->rateLimitService->recordLoginRateLimitIfBlocked(
            $rateLimitKeys,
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
            $this->clearChallengeAndRecordFailure($pending, $rateLimitKeys);
            return WebAuthnLoginResult::invalid();
        }

        $userId = $user->getId();
        if ($userId === null) {
            throw new LogicException('Successful WebAuthn login has no user ID.');
        }
        $sessionUserData = new SessionUserData(
            $userId,
            $user->getDisplayName(),
            $user->getAccessLevel(),
        );
        $this->sessionService->clearWebAuthnPendingLogin();
        $this->sessionService->startSessionForLogin();
        $this->sessionService->setAuthenticatedUserData($sessionUserData);
        $this->sessionService->regenerateId();
        if (!$this->sessionService->isSessionSecurityContextValid(fresh: true)
            || $this->sessionService->getUserData() === null
        ) {
            $this->sessionService->destroySession();
            return WebAuthnLoginResult::invalid();
        }

        $this->rateLimitService->reset($this->loginNameRateLimitKey($pending->loginName));
        $this->sessionService->setQuickTagsEnabled(false);
        return WebAuthnLoginResult::success($sessionUserData, $user->getTheme());
    }

    /**
     * @param list<string> $rateLimitKeys
     */
    private function clearChallengeAndRecordFailure(
        WebAuthnPendingLogin $pending,
        array $rateLimitKeys,
    ): void {
        $this->sessionService->consumeWebAuthnLoginChallenge($pending->userId);
        $this->rateLimitService->recordLoginFailures(
            $rateLimitKeys,
            $this->globalSettingsService->getRateLimitLoginMaxFailures(),
            $this->globalSettingsService->getRateLimitWindowSeconds(),
            $this->globalSettingsService->getRateLimitLoginCooldownSeconds(),
            $this->globalSettingsService->getRateLimitLoginCooldownCapSeconds(),
            $pending->userId,
            $pending->loginName,
            $pending->clientAddress,
        );
    }

    /** @return list<string> */
    private function loginRateLimitKeys(string $loginName, ?string $clientAddress): array
    {
        return [
            $this->loginNameRateLimitKey($loginName),
            $this->loginClientRateLimitKey($clientAddress),
        ];
    }

    private function loginNameRateLimitKey(string $loginName): string
    {
        return 'login:name:' . $loginName;
    }

    private function loginClientRateLimitKey(?string $clientAddress): string
    {
        return 'login:client:' . ($clientAddress ?? 'unknown');
    }
}
