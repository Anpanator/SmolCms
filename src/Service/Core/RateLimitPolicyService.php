<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\DB\RateLimitService;

/**
 * Owns the application's rate-limit policy: bucket key construction, effective
 * settings, and the login, re-authentication, registration, upload, and API-key
 * operations built on RateLimitService.
 */
readonly class RateLimitPolicyService
{
    private const string LOGIN_NAME_PREFIX = 'login:name:';
    private const string LOGIN_CLIENT_PREFIX = 'login:client:';
    private const string REAUTH_USER_PREFIX = 'reauth:user:';
    private const string REAUTH_CLIENT_PREFIX = 'reauth:client:';
    private const string REGISTER_CLIENT_PREFIX = 'register:client:';
    private const string UPLOAD_USER_PREFIX = 'upload:user:';
    private const string API_KEY_USER_PREFIX = 'api-key:user:';
    private const string UNKNOWN_CLIENT = 'unknown';

    public function __construct(
        private RateLimitService $rateLimitService,
        private GlobalSettingsService $globalSettingsService,
    ) {
    }

    /**
     * Returns the longest active login block in seconds, or null when the
     * attempt is allowed. Records the RATE_LIMITED audit entry when blocked.
     */
    public function checkLoginAttempt(string $loginName, ?string $clientAddress): ?int
    {
        return $this->rateLimitService->recordLoginRateLimitIfBlocked(
            $this->loginKeys($loginName, $clientAddress),
            $loginName,
            $clientAddress,
        );
    }

    public function recordLoginFailure(
        string $loginName,
        ?string $clientAddress,
        ?int $userId,
    ): void {
        $settings = $this->loginLimitSettings();
        $this->rateLimitService->recordLoginFailures(
            $this->loginKeys($loginName, $clientAddress),
            $settings['maxFailures'],
            $settings['windowSeconds'],
            $settings['baseCooldownSeconds'],
            $settings['maxCooldownSeconds'],
            $userId,
            $loginName,
            $clientAddress,
        );
    }

    public function resetLoginName(string $loginName): void
    {
        $this->rateLimitService->reset(self::LOGIN_NAME_PREFIX . $loginName);
    }

    /**
     * Returns the longest active re-authentication block in seconds, or null
     * when the attempt is allowed. Records the RATE_LIMITED audit entry when
     * blocked.
     */
    public function checkReauthAttempt(int $userId, ?string $clientAddress): ?int
    {
        return $this->rateLimitService->recordReauthRateLimitIfBlocked(
            $this->reauthKeys($userId, $clientAddress),
            $userId,
            $clientAddress,
        );
    }

    public function recordReauthFailure(int $userId, ?string $clientAddress): void
    {
        $settings = $this->loginLimitSettings();
        $this->rateLimitService->recordReauthFailures(
            $this->reauthKeys($userId, $clientAddress),
            $settings['maxFailures'],
            $settings['windowSeconds'],
            $settings['baseCooldownSeconds'],
            $settings['maxCooldownSeconds'],
            $userId,
            $clientAddress,
        );
    }

    public function resetReauthUser(int $userId): void
    {
        $this->rateLimitService->reset(self::REAUTH_USER_PREFIX . $userId);
    }

    public function consumeRegistrationAttempt(?string $clientAddress): ?int
    {
        $clientAddress ??= self::UNKNOWN_CLIENT;
        return $this->rateLimitService->consume(
            self::REGISTER_CLIENT_PREFIX . $clientAddress,
            $this->globalSettingsService->getRateLimitRegisterMaxAttempts(),
            $this->globalSettingsService->getRateLimitRegisterWindowSeconds(),
            $this->globalSettingsService->getRateLimitRegisterCooldownSeconds(),
            null,
            'register',
            $clientAddress,
        );
    }

    public function consumeUploadAttempt(int $userId): ?int
    {
        return $this->rateLimitService->consume(
            self::UPLOAD_USER_PREFIX . $userId,
            $this->globalSettingsService->getRateLimitUploadMaxAttempts(),
            $this->globalSettingsService->getRateLimitWindowSeconds(),
            $this->globalSettingsService->getRateLimitUploadCooldownSeconds(),
            $userId,
            'upload',
        );
    }

    public function consumeApiKeyAttempt(int $userId): ?int
    {
        return $this->rateLimitService->consume(
            self::API_KEY_USER_PREFIX . $userId,
            $this->globalSettingsService->getRateLimitApiKeyMaxAttempts(),
            $this->globalSettingsService->getRateLimitWindowSeconds(),
            $this->globalSettingsService->getRateLimitApiKeyCooldownSeconds(),
            $userId,
            'api-key',
        );
    }

    /** @return list<string> */
    private function loginKeys(string $loginName, ?string $clientAddress): array
    {
        return [
            self::LOGIN_NAME_PREFIX . $loginName,
            self::LOGIN_CLIENT_PREFIX . ($clientAddress ?? self::UNKNOWN_CLIENT),
        ];
    }

    /** @return list<string> */
    private function reauthKeys(int $userId, ?string $clientAddress): array
    {
        return [
            self::REAUTH_USER_PREFIX . $userId,
            self::REAUTH_CLIENT_PREFIX . ($clientAddress ?? self::UNKNOWN_CLIENT),
        ];
    }

    /**
     * @return array{
     *     maxFailures: int,
     *     windowSeconds: int,
     *     baseCooldownSeconds: int,
     *     maxCooldownSeconds: int
     * }
     */
    private function loginLimitSettings(): array
    {
        return [
            'maxFailures' => $this->globalSettingsService->getRateLimitLoginMaxFailures(),
            'windowSeconds' => $this->globalSettingsService->getRateLimitWindowSeconds(),
            'baseCooldownSeconds' => $this->globalSettingsService->getRateLimitLoginCooldownSeconds(),
            'maxCooldownSeconds' => $this->globalSettingsService->getRateLimitLoginCooldownCapSeconds(),
        ];
    }
}
