<?php

declare(strict_types=1);

namespace SmolCms\Service\DB;

use InvalidArgumentException;
use PDO;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\GlobalSettingLimits;
use SmolCms\Data\Persistence\GlobalSettingEntity;
use SmolCms\Service\Core\CaseConverter;

/**
 * Typed reads and writes for instance-wide global setting overrides.
 *
 * A stored override takes precedence over the matching config.php constant;
 * when no row exists the constant default is returned. Writes validate every
 * value before the transaction, update only changed settings, remove an
 * override when its value is set back to the configured default, and record
 * the matching audit entry in the same transaction.
 */
readonly class GlobalSettingsService extends EntityService
{
    public const string AUDIT_LOG_RETENTION_MONTHS = 'auditLogRetentionMonths';
    public const string RATE_LIMIT_WINDOW_SECONDS = 'rateLimitWindowSeconds';
    public const string RATE_LIMIT_LOGIN_MAX_FAILURES = 'rateLimitLoginMaxFailures';
    public const string RATE_LIMIT_LOGIN_COOLDOWN_SECONDS = 'rateLimitLoginCooldownSeconds';
    public const string RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS = 'rateLimitLoginCooldownCapSeconds';
    public const string RATE_LIMIT_REGISTER_WINDOW_SECONDS = 'rateLimitRegisterWindowSeconds';
    public const string RATE_LIMIT_REGISTER_MAX_ATTEMPTS = 'rateLimitRegisterMaxAttempts';
    public const string RATE_LIMIT_REGISTER_COOLDOWN_SECONDS = 'rateLimitRegisterCooldownSeconds';
    public const string RATE_LIMIT_UPLOAD_MAX_ATTEMPTS = 'rateLimitUploadMaxAttempts';
    public const string RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS = 'rateLimitUploadCooldownSeconds';
    public const string RATE_LIMIT_API_KEY_MAX_ATTEMPTS = 'rateLimitApiKeyMaxAttempts';
    public const string RATE_LIMIT_API_KEY_COOLDOWN_SECONDS = 'rateLimitApiKeyCooldownSeconds';

    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private AuditLogService $auditLogService,
    ) {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    public function getAuditLogRetentionMonths(): int
    {
        return $this->getIntValue(self::AUDIT_LOG_RETENTION_MONTHS);
    }

    public function getRateLimitWindowSeconds(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_WINDOW_SECONDS);
    }

    public function getRateLimitLoginMaxFailures(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_LOGIN_MAX_FAILURES);
    }

    public function getRateLimitLoginCooldownSeconds(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_LOGIN_COOLDOWN_SECONDS);
    }

    public function getRateLimitLoginCooldownCapSeconds(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS);
    }

    public function getRateLimitRegisterWindowSeconds(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_REGISTER_WINDOW_SECONDS);
    }

    public function getRateLimitRegisterMaxAttempts(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_REGISTER_MAX_ATTEMPTS);
    }

    public function getRateLimitRegisterCooldownSeconds(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_REGISTER_COOLDOWN_SECONDS);
    }

    public function getRateLimitUploadMaxAttempts(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_UPLOAD_MAX_ATTEMPTS);
    }

    public function getRateLimitUploadCooldownSeconds(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS);
    }

    public function getRateLimitApiKeyMaxAttempts(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_API_KEY_MAX_ATTEMPTS);
    }

    public function getRateLimitApiKeyCooldownSeconds(): int
    {
        return $this->getIntValue(self::RATE_LIMIT_API_KEY_COOLDOWN_SECONDS);
    }

    /**
     * Returns the ordered descriptor list for the settings page and API,
     * including the effective value, configured default, and override state.
     *
     * @return list<array{
     *     key: string,
     *     group: string,
     *     label: string,
     *     description: string,
     *     unit: string,
     *     value: int,
     *     default: int,
     *     overridden: bool,
     *     min: int,
     *     max: int
     * }>
     */
    public function getSettings(): array
    {
        $overrides = $this->findOverridesByStorageKey();
        $settings = [];
        foreach (self::definitions() as $key => $definition) {
            $override = $overrides[$definition['storageKey']] ?? null;
            $value = $override === null
                ? $definition['default']
                : self::parseStoredValue($override->getSettingValue(), $key, $definition);
            $settings[] = [
                'key' => $key,
                'group' => $definition['group'],
                'label' => $definition['label'],
                'description' => $definition['description'],
                'unit' => $definition['unit'],
                'value' => $value,
                'default' => $definition['default'],
                'overridden' => $override !== null,
                'min' => $definition['min'],
                'max' => $definition['max'],
            ];
        }
        return $settings;
    }

    /**
     * Validates and persists the supplied setting values.
     *
     * @param array<string, mixed> $values Map of setting field names to integer values.
     */
    public function updateSettings(array $values, ?int $actorId): void
    {
        $definitions = self::definitions();
        $normalized = [];
        foreach ($values as $key => $value) {
            if (!is_string($key) || !isset($definitions[$key])) {
                throw new InvalidArgumentException('Unknown global setting.');
            }
            if (!is_int($value)) {
                throw new InvalidArgumentException("Global setting $key must be an integer.");
            }
            self::assertWithinRange($key, $value, $definitions[$key]);
            $normalized[$key] = $value;
        }
        if ($normalized === []) {
            return;
        }

        $this->withinTransaction(function () use ($normalized, $definitions, $actorId): void {
            $overrides = $this->findOverridesByStorageKey();
            foreach ($normalized as $key => $value) {
                $definition = $definitions[$key];
                $storageKey = $definition['storageKey'];
                $override = $overrides[$storageKey] ?? null;
                $previousValue = $override === null
                    ? $definition['default']
                    : self::parseStoredValue($override->getSettingValue(), $key, $definition);
                if ($previousValue === $value) {
                    continue;
                }

                if ($value === $definition['default']) {
                    if ($override !== null) {
                        $this->deleteEntity($override);
                        $this->auditLogService->record(
                            $actorId,
                            AuditActionType::GLOBAL_SETTING_RESET,
                            sprintf(
                                'setting=%s;value=%d->%d',
                                $storageKey,
                                $previousValue,
                                $value,
                            ),
                        );
                    }
                    continue;
                }

                if ($override === null) {
                    $this->saveAsNew(new GlobalSettingEntity(
                        id: null,
                        settingKey: $storageKey,
                        settingValue: (string)$value,
                    ));
                } else {
                    $override->setSettingValue((string)$value);
                    $this->update($override);
                }
                $this->auditLogService->record(
                    $actorId,
                    AuditActionType::GLOBAL_SETTING_UPDATED,
                    sprintf(
                        'setting=%s;value=%d->%d',
                        $storageKey,
                        $previousValue,
                        $value,
                    ),
                );
            }
        });
    }

    private function getIntValue(string $key): int
    {
        $definition = self::definitions()[$key];
        $override = $this->findOneByStorageKey($definition['storageKey']);
        if ($override === null) {
            return $definition['default'];
        }
        return self::parseStoredValue($override->getSettingValue(), $key, $definition);
    }

    private function findOneByStorageKey(string $storageKey): ?GlobalSettingEntity
    {
        $criteria = new QueryCriteria();
        $criteria->select(GlobalSettingEntity::class)
            ->andWhereColumn('setting_key', QueryCriteria::OPERATOR_EQUALS, 'setting_key')
            ->withParameters(['setting_key' => $storageKey])
            ->maxResults(1);
        return ($this->execute($criteria) ?? [])[0] ?? null;
    }

    /** @return array<string, GlobalSettingEntity> */
    private function findOverridesByStorageKey(): array
    {
        $criteria = new QueryCriteria();
        $criteria->select(GlobalSettingEntity::class);
        $overrides = [];
        foreach ($this->execute($criteria) ?? [] as $override) {
            $overrides[$override->getSettingKey()] = $override;
        }
        return $overrides;
    }

    private function deleteEntity(GlobalSettingEntity $entity): void
    {
        $criteria = new QueryCriteria();
        $criteria->delete(GlobalSettingEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $entity->getId()]);
        $this->execute($criteria);
    }

    /**
     * @return array<string, array{
     *     storageKey: string,
     *     group: string,
     *     label: string,
     *     description: string,
     *     unit: string,
     *     min: int,
     *     max: int,
     *     default: int
     * }>
     */
    private static function definitions(): array
    {
        return [
            self::AUDIT_LOG_RETENTION_MONTHS => [
                'storageKey' => 'audit_log_retention_months',
                'group' => 'Audit log',
                'label' => 'Audit log retention',
                'description' => 'Audit log entries older than this period are eligible for cleanup.',
                'unit' => 'calendar months',
                'min' => GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MIN,
                'max' => GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MAX,
                'default' => AUDIT_LOG_RETENTION_MONTHS,
            ],
            self::RATE_LIMIT_WINDOW_SECONDS => [
                'storageKey' => 'rate_limit_window_seconds',
                'group' => 'Rate limits',
                'label' => 'Shared rate-limit window',
                'description' => 'Window used by login, upload, and API-key limits.',
                'unit' => 'seconds',
                'min' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
                'default' => RATE_LIMIT_WINDOW_SECONDS,
            ],
            self::RATE_LIMIT_LOGIN_MAX_FAILURES => [
                'storageKey' => 'rate_limit_login_max_failures',
                'group' => 'Rate limits',
                'label' => 'Login max failures',
                'description' => 'Failed login attempts before the account or client is blocked.',
                'unit' => 'attempts',
                'min' => GlobalSettingLimits::RATE_LIMIT_COUNT_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_COUNT_MAX,
                'default' => RATE_LIMIT_LOGIN_MAX_FAILURES,
            ],
            self::RATE_LIMIT_LOGIN_COOLDOWN_SECONDS => [
                'storageKey' => 'rate_limit_login_cooldown_seconds',
                'group' => 'Rate limits',
                'label' => 'Login cooldown',
                'description' => 'Initial login block duration; it doubles on further failures.',
                'unit' => 'seconds',
                'min' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
                'default' => RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
            ],
            self::RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS => [
                'storageKey' => 'rate_limit_login_cooldown_cap_seconds',
                'group' => 'Rate limits',
                'label' => 'Login cooldown cap',
                'description' => 'Maximum duration of an escalating login block.',
                'unit' => 'seconds',
                'min' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
                'default' => RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
            ],
            self::RATE_LIMIT_REGISTER_WINDOW_SECONDS => [
                'storageKey' => 'rate_limit_register_window_seconds',
                'group' => 'Rate limits',
                'label' => 'Registration window',
                'description' => 'Window for registration attempts per client address.',
                'unit' => 'seconds',
                'min' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
                'default' => RATE_LIMIT_REGISTER_WINDOW_SECONDS,
            ],
            self::RATE_LIMIT_REGISTER_MAX_ATTEMPTS => [
                'storageKey' => 'rate_limit_register_max_attempts',
                'group' => 'Rate limits',
                'label' => 'Registration max attempts',
                'description' => 'Registration requests allowed per client window.',
                'unit' => 'attempts',
                'min' => GlobalSettingLimits::RATE_LIMIT_COUNT_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_COUNT_MAX,
                'default' => RATE_LIMIT_REGISTER_MAX_ATTEMPTS,
            ],
            self::RATE_LIMIT_REGISTER_COOLDOWN_SECONDS => [
                'storageKey' => 'rate_limit_register_cooldown_seconds',
                'group' => 'Rate limits',
                'label' => 'Registration cooldown',
                'description' => 'Block duration after registration attempts are exhausted.',
                'unit' => 'seconds',
                'min' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
                'default' => RATE_LIMIT_REGISTER_COOLDOWN_SECONDS,
            ],
            self::RATE_LIMIT_UPLOAD_MAX_ATTEMPTS => [
                'storageKey' => 'rate_limit_upload_max_attempts',
                'group' => 'Rate limits',
                'label' => 'Upload max attempts',
                'description' => 'Upload requests allowed per user window.',
                'unit' => 'attempts',
                'min' => GlobalSettingLimits::RATE_LIMIT_COUNT_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_COUNT_MAX,
                'default' => RATE_LIMIT_UPLOAD_MAX_ATTEMPTS,
            ],
            self::RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS => [
                'storageKey' => 'rate_limit_upload_cooldown_seconds',
                'group' => 'Rate limits',
                'label' => 'Upload cooldown',
                'description' => 'Block duration after upload attempts are exhausted.',
                'unit' => 'seconds',
                'min' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
                'default' => RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS,
            ],
            self::RATE_LIMIT_API_KEY_MAX_ATTEMPTS => [
                'storageKey' => 'rate_limit_api_key_max_attempts',
                'group' => 'Rate limits',
                'label' => 'API key max attempts',
                'description' => 'API key generation requests allowed per user window.',
                'unit' => 'attempts',
                'min' => GlobalSettingLimits::RATE_LIMIT_COUNT_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_COUNT_MAX,
                'default' => RATE_LIMIT_API_KEY_MAX_ATTEMPTS,
            ],
            self::RATE_LIMIT_API_KEY_COOLDOWN_SECONDS => [
                'storageKey' => 'rate_limit_api_key_cooldown_seconds',
                'group' => 'Rate limits',
                'label' => 'API key cooldown',
                'description' => 'Block duration after API key generation attempts are exhausted.',
                'unit' => 'seconds',
                'min' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MIN,
                'max' => GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX,
                'default' => RATE_LIMIT_API_KEY_COOLDOWN_SECONDS,
            ],
        ];
    }

    /**
     * @param array{min: int, max: int} $definition
     */
    private static function parseStoredValue(string $stored, string $key, array $definition): int
    {
        if (preg_match('/^-?[0-9]+$/', $stored) !== 1) {
            throw new InvalidArgumentException("Stored global setting $key is not an integer.");
        }
        $value = (int)$stored;
        self::assertWithinRange($key, $value, $definition);
        return $value;
    }

    /**
     * @param array{min: int, max: int} $definition
     */
    private static function assertWithinRange(string $key, int $value, array $definition): void
    {
        if ($value < $definition['min'] || $value > $definition['max']) {
            throw new InvalidArgumentException(
                sprintf(
                    'Global setting %s must be between %d and %d.',
                    $key,
                    $definition['min'],
                    $definition['max'],
                ),
            );
        }
    }
}
