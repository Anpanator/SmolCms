<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use LogicException;
use SmolCms\Data\Constant\GlobalSettingLimits;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateRange;

readonly class GlobalSettingsUpdateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MIN,
            max: GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MAX,
        )]
        public ?int $auditLogRetentionMonths,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
        )]
        public ?int $rateLimitWindowSeconds,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_COUNT_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_COUNT_MAX,
        )]
        public ?int $rateLimitLoginMaxFailures,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
        )]
        public ?int $rateLimitLoginCooldownSeconds,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
        )]
        public ?int $rateLimitLoginCooldownCapSeconds,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
        )]
        public ?int $rateLimitRegisterWindowSeconds,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_COUNT_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_COUNT_MAX,
        )]
        public ?int $rateLimitRegisterMaxAttempts,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
        )]
        public ?int $rateLimitRegisterCooldownSeconds,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_COUNT_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_COUNT_MAX,
        )]
        public ?int $rateLimitUploadMaxAttempts,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
        )]
        public ?int $rateLimitUploadCooldownSeconds,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_COUNT_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_COUNT_MAX,
        )]
        public ?int $rateLimitApiKeyMaxAttempts,
        #[ValidateNotNull]
        #[ValidateRange(
            min: GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
            max: GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
        )]
        public ?int $rateLimitApiKeyCooldownSeconds,
    ) {
        parent::__construct($rawRequest);
    }

    /** @return array<string, int> */
    public function toSettingValues(): array
    {
        return [
            GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => $this->required('auditLogRetentionMonths'),
            GlobalSettingsService::RATE_LIMIT_WINDOW_SECONDS => $this->required('rateLimitWindowSeconds'),
            GlobalSettingsService::RATE_LIMIT_LOGIN_MAX_FAILURES => $this->required('rateLimitLoginMaxFailures'),
            GlobalSettingsService::RATE_LIMIT_LOGIN_COOLDOWN_SECONDS => $this->required('rateLimitLoginCooldownSeconds'),
            GlobalSettingsService::RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS => $this->required('rateLimitLoginCooldownCapSeconds'),
            GlobalSettingsService::RATE_LIMIT_REGISTER_WINDOW_SECONDS => $this->required('rateLimitRegisterWindowSeconds'),
            GlobalSettingsService::RATE_LIMIT_REGISTER_MAX_ATTEMPTS => $this->required('rateLimitRegisterMaxAttempts'),
            GlobalSettingsService::RATE_LIMIT_REGISTER_COOLDOWN_SECONDS => $this->required('rateLimitRegisterCooldownSeconds'),
            GlobalSettingsService::RATE_LIMIT_UPLOAD_MAX_ATTEMPTS => $this->required('rateLimitUploadMaxAttempts'),
            GlobalSettingsService::RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS => $this->required('rateLimitUploadCooldownSeconds'),
            GlobalSettingsService::RATE_LIMIT_API_KEY_MAX_ATTEMPTS => $this->required('rateLimitApiKeyMaxAttempts'),
            GlobalSettingsService::RATE_LIMIT_API_KEY_COOLDOWN_SECONDS => $this->required('rateLimitApiKeyCooldownSeconds'),
        ];
    }

    private function required(string $property): int
    {
        return $this->{$property}
            ?? throw new LogicException("Validated global settings request is missing $property.");
    }
}
