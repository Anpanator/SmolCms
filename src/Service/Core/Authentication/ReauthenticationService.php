<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication;

use LogicException;
use SensitiveParameter;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\ReauthenticationResult;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\WebAuthn\AssertionResponse;
use SmolCms\Service\WebAuthn\Exception\WebAuthnCeremonyException;
use SmolCms\Service\WebAuthn\Exception\WebAuthnValidationException;
use SmolCms\Service\WebAuthn\WebAuthnCeremonyService;

/**
 * Step-up re-authentication for sensitive session actions. Re-authentication
 * verifies the current password and, when the user has WebAuthn credentials, a
 * fresh assertion; success grants a single-use session confirmation bound to
 * the user and logout generation. Gated handlers require that confirmation
 * before mutating and consume it on success.
 */
final readonly class ReauthenticationService
{
    private const string USER_RATE_LIMIT_PREFIX = 'reauth:user:';
    private const string CLIENT_RATE_LIMIT_PREFIX = 'reauth:client:';

    public function __construct(
        private SessionService $sessionService,
        private RequestIdentityService $requestIdentityService,
        private AuthenticationService $authenticationService,
        private WebAuthnCeremonyService $ceremonyService,
        private RateLimitService $rateLimitService,
        private GlobalSettingsService $globalSettingsService,
    ) {
    }

    /**
     * @return array{secondFactorRequired: false}|array{
     *     secondFactorRequired: true,
     *     publicKey: array<string, mixed>
     * }
     */
    public function createOptions(Url $url, UserEntity $user): array
    {
        $publicKey = $this->ceremonyService->createReauthOptions($url, $user);
        if ($publicKey === null) {
            return ['secondFactorRequired' => false];
        }
        return [
            'secondFactorRequired' => true,
            'publicKey' => $publicKey,
        ];
    }

    /**
     * Verifies the current password and, if the user has keys, a fresh
     * WebAuthn assertion. Every attempt consumes or clears the reauth challenge.
     */
    public function verify(
        Url $url,
        UserEntity $user,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] ?AssertionResponse $assertion,
        ?string $clientAddress,
    ): ReauthenticationResult {
        $userId = $user->getId();
        if ($userId === null || $userId < 1) {
            throw new LogicException('Re-authentication requires a persisted user.');
        }
        $rateLimitKeys = $this->rateLimitKeys($userId, $clientAddress);

        $retryAfter = $this->rateLimitService->recordReauthRateLimitIfBlocked(
            $rateLimitKeys,
            $userId,
            $clientAddress,
        );
        if ($retryAfter !== null) {
            $this->sessionService->clearWebAuthnReauthChallenge();
            return ReauthenticationResult::rateLimited($retryAfter);
        }

        if (!$this->authenticationService->authenticate($password, $user)) {
            $this->clearChallengeAndRecordFailure($rateLimitKeys, $userId, $clientAddress);
            return ReauthenticationResult::invalid();
        }

        if ($this->ceremonyService->hasCredentials($userId)) {
            if ($assertion === null) {
                $this->clearChallengeAndRecordFailure($rateLimitKeys, $userId, $clientAddress);
                return ReauthenticationResult::invalid();
            }
            try {
                $challenge = $this->sessionService->consumeWebAuthnReauthChallenge($userId);
                if ($challenge === null) {
                    throw new WebAuthnCeremonyException('WebAuthn re-authentication challenge is missing or expired.');
                }
                $this->ceremonyService->verifyReauthAssertion($url, $userId, $assertion, $challenge);
            } catch (WebAuthnCeremonyException|WebAuthnValidationException) {
                $this->clearChallengeAndRecordFailure($rateLimitKeys, $userId, $clientAddress);
                return ReauthenticationResult::invalid();
            }
        } else {
            $this->sessionService->clearWebAuthnReauthChallenge();
        }

        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        $this->rateLimitService->reset($this->userRateLimitKey($userId));
        return ReauthenticationResult::success();
    }

    /**
     * Returns an empty 428 response unless the current session actor has a
     * valid, fresh re-authentication confirmation. Gated handlers call this
     * before performing the sensitive mutation.
     */
    public function requireFreshConfirmation(): ?Response
    {
        $userId = $this->currentSessionUserId();
        if ($userId === null
            || !$this->sessionService->hasValidWebAuthnReauthConfirmation($userId)) {
            return new Response(HttpStatus::PRECONDITION_REQUIRED);
        }
        return null;
    }

    /**
     * Consumes the current actor's confirmation after a sensitive mutation
     * succeeds. Returns whether a valid confirmation was consumed.
     */
    public function consumeConfirmation(): bool
    {
        $userId = $this->currentSessionUserId();
        if ($userId === null) {
            return false;
        }
        return $this->sessionService->consumeWebAuthnReauthConfirmation($userId);
    }

    /**
     * @param list<string> $rateLimitKeys
     */
    private function clearChallengeAndRecordFailure(
        array $rateLimitKeys,
        int $userId,
        ?string $clientAddress,
    ): void {
        $this->sessionService->clearWebAuthnReauthChallenge();
        $this->rateLimitService->recordReauthFailures(
            $rateLimitKeys,
            $this->globalSettingsService->getRateLimitLoginMaxFailures(),
            $this->globalSettingsService->getRateLimitWindowSeconds(),
            $this->globalSettingsService->getRateLimitLoginCooldownSeconds(),
            $this->globalSettingsService->getRateLimitLoginCooldownCapSeconds(),
            $userId,
            $clientAddress,
        );
    }

    /** @return list<string> */
    private function rateLimitKeys(int $userId, ?string $clientAddress): array
    {
        return [
            $this->userRateLimitKey($userId),
            $this->clientRateLimitKey($clientAddress),
        ];
    }

    private function userRateLimitKey(int $userId): string
    {
        return self::USER_RATE_LIMIT_PREFIX . $userId;
    }

    private function clientRateLimitKey(?string $clientAddress): string
    {
        return self::CLIENT_RATE_LIMIT_PREFIX . ($clientAddress ?? 'unknown');
    }

    private function currentSessionUserId(): ?int
    {
        if ($this->requestIdentityService->isAuthenticatedViaApi()) {
            return null;
        }
        return $this->requestIdentityService->getUserData()?->id;
    }
}
