<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\GlobalSettingLimits;
use SmolCms\Data\Persistence\GlobalSettingEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\UserFixtureTrait;

class GlobalSettingsServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private GlobalSettingsService $globalSettingsService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private PDO $pdo;

    public function testDefaultsFallBackToConfiguredConstants(): void
    {
        self::assertSame(3, AUDIT_LOG_RETENTION_MONTHS);

        $expected = [
            GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => AUDIT_LOG_RETENTION_MONTHS,
            GlobalSettingsService::RATE_LIMIT_WINDOW_SECONDS => RATE_LIMIT_WINDOW_SECONDS,
            GlobalSettingsService::RATE_LIMIT_LOGIN_MAX_FAILURES => RATE_LIMIT_LOGIN_MAX_FAILURES,
            GlobalSettingsService::RATE_LIMIT_LOGIN_COOLDOWN_SECONDS => RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
            GlobalSettingsService::RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS => RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
            GlobalSettingsService::RATE_LIMIT_REGISTER_WINDOW_SECONDS => RATE_LIMIT_REGISTER_WINDOW_SECONDS,
            GlobalSettingsService::RATE_LIMIT_REGISTER_MAX_ATTEMPTS => RATE_LIMIT_REGISTER_MAX_ATTEMPTS,
            GlobalSettingsService::RATE_LIMIT_REGISTER_COOLDOWN_SECONDS => RATE_LIMIT_REGISTER_COOLDOWN_SECONDS,
            GlobalSettingsService::RATE_LIMIT_UPLOAD_MAX_ATTEMPTS => RATE_LIMIT_UPLOAD_MAX_ATTEMPTS,
            GlobalSettingsService::RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS => RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS,
            GlobalSettingsService::RATE_LIMIT_API_KEY_MAX_ATTEMPTS => RATE_LIMIT_API_KEY_MAX_ATTEMPTS,
            GlobalSettingsService::RATE_LIMIT_API_KEY_COOLDOWN_SECONDS => RATE_LIMIT_API_KEY_COOLDOWN_SECONDS,
        ];

        self::assertSame($expected[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS], $this->globalSettingsService->getAuditLogRetentionMonths());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_WINDOW_SECONDS], $this->globalSettingsService->getRateLimitWindowSeconds());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_LOGIN_MAX_FAILURES], $this->globalSettingsService->getRateLimitLoginMaxFailures());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_LOGIN_COOLDOWN_SECONDS], $this->globalSettingsService->getRateLimitLoginCooldownSeconds());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS], $this->globalSettingsService->getRateLimitLoginCooldownCapSeconds());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_REGISTER_WINDOW_SECONDS], $this->globalSettingsService->getRateLimitRegisterWindowSeconds());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_REGISTER_MAX_ATTEMPTS], $this->globalSettingsService->getRateLimitRegisterMaxAttempts());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_REGISTER_COOLDOWN_SECONDS], $this->globalSettingsService->getRateLimitRegisterCooldownSeconds());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_UPLOAD_MAX_ATTEMPTS], $this->globalSettingsService->getRateLimitUploadMaxAttempts());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS], $this->globalSettingsService->getRateLimitUploadCooldownSeconds());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_API_KEY_MAX_ATTEMPTS], $this->globalSettingsService->getRateLimitApiKeyMaxAttempts());
        self::assertSame($expected[GlobalSettingsService::RATE_LIMIT_API_KEY_COOLDOWN_SECONDS], $this->globalSettingsService->getRateLimitApiKeyCooldownSeconds());

        $settings = $this->globalSettingsService->getSettings();
        self::assertCount(count($expected), $settings);
        self::assertSame(array_keys($expected), array_column($settings, 'key'));
        foreach ($settings as $setting) {
            self::assertSame($expected[$setting['key']], $setting['value']);
            self::assertSame($expected[$setting['key']], $setting['default']);
            self::assertFalse($setting['overridden']);
            self::assertLessThanOrEqual($setting['max'], $setting['value']);
            self::assertGreaterThanOrEqual($setting['min'], $setting['value']);
            self::assertNotSame('', $setting['label']);
            self::assertNotSame('', $setting['unit']);
            self::assertNotSame('', $setting['group']);
        }
        self::assertSame(
            'calendar months',
            $settings[0]['unit'],
            'audit retention should expose its unit clearly',
        );
    }

    public function testOverridesTakePrecedenceAndSettingDefaultRemovesTheOverride(): void
    {
        $actor = $this->createUserFixture('global-settings-actor-' . bin2hex(random_bytes(4)), 'Settings Actor');

        $this->globalSettingsService->updateSettings([
            GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => 6,
            GlobalSettingsService::RATE_LIMIT_LOGIN_MAX_FAILURES => 9,
        ], $actor->getId());

        self::assertSame(6, $this->globalSettingsService->getAuditLogRetentionMonths());
        self::assertSame(9, $this->globalSettingsService->getRateLimitLoginMaxFailures());
        self::assertSame(
            RATE_LIMIT_WINDOW_SECONDS,
            $this->globalSettingsService->getRateLimitWindowSeconds(),
            'unspecified settings must continue to fall back to their constants',
        );
        $byKey = $this->settingsByKey();
        self::assertSame(6, $byKey[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS]['value']);
        self::assertTrue($byKey[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS]['overridden']);
        self::assertSame(3, $byKey[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS]['default']);
        self::assertFalse($byKey[GlobalSettingsService::RATE_LIMIT_WINDOW_SECONDS]['overridden']);

        $updatedEntries = $this->entriesForAction($actor->getId(), AuditActionType::GLOBAL_SETTING_UPDATED);
        self::assertCount(2, $updatedEntries);
        self::assertStringContainsString(
            'setting=audit_log_retention_months;value=3->6',
            implode("\n", array_column($updatedEntries, 'context')),
        );
        self::assertStringContainsString(
            'setting=rate_limit_login_max_failures;value=5->9',
            implode("\n", array_column($updatedEntries, 'context')),
        );

        $this->globalSettingsService->updateSettings([
            GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => 6,
        ], $actor->getId());
        self::assertCount(
            2,
            $this->entriesForAction($actor->getId(), AuditActionType::GLOBAL_SETTING_UPDATED),
            'saving an unchanged value must not add audit entries',
        );

        $this->globalSettingsService->updateSettings([
            GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => AUDIT_LOG_RETENTION_MONTHS,
        ], $actor->getId());

        self::assertSame(AUDIT_LOG_RETENTION_MONTHS, $this->globalSettingsService->getAuditLogRetentionMonths());
        $afterReset = $this->settingsByKey();
        self::assertFalse($afterReset[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS]['overridden']);
        self::assertSame(
            0,
            (int)$this->pdo->query(
                "SELECT COUNT(*) FROM global_setting WHERE setting_key = 'audit_log_retention_months'"
            )->fetchColumn(),
            'returning to the default should remove the reset override row',
        );
        self::assertSame(
            1,
            (int)$this->pdo->query('SELECT COUNT(*) FROM global_setting')->fetchColumn(),
            'returning to the default should keep other overrides',
        );
        $resetEntries = $this->entriesForAction($actor->getId(), AuditActionType::GLOBAL_SETTING_RESET);
        self::assertCount(1, $resetEntries);
        self::assertSame(
            'setting=audit_log_retention_months;value=6->3',
            $resetEntries[0]['context'],
        );

        $this->globalSettingsService->updateSettings([
            GlobalSettingsService::RATE_LIMIT_API_KEY_MAX_ATTEMPTS => RATE_LIMIT_API_KEY_MAX_ATTEMPTS,
        ], $actor->getId());
        self::assertCount(
            0,
            $this->entriesForAction($actor->getId(), AuditActionType::GLOBAL_SETTING_RESET)
                |> array_filter(
                    ?,
                    static fn(array $entry): bool => str_contains($entry['context'], 'rate_limit_api_key_max_attempts'),
                )
                |> array_values(...),
            'saving the default without an existing override must be a no-op',
        );
    }

    public static function invalidSettingUpdateProvider(): array
    {
        return [
            'unknown key' => [['notASetting' => 1]],
            'string value' => [[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => '6']],
            'float value' => [[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => 6.0]],
            'null value' => [[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => null]],
            'boolean value' => [[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => true]],
            'audit retention zero' => [[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => 0]],
            'audit retention too large' => [
                [GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MAX + 1],
            ],
            'seconds zero' => [[GlobalSettingsService::RATE_LIMIT_WINDOW_SECONDS => 0]],
            'seconds too large' => [
                [GlobalSettingsService::RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS => GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX + 1],
            ],
            'count zero' => [[GlobalSettingsService::RATE_LIMIT_LOGIN_MAX_FAILURES => 0]],
            'count too large' => [
                [GlobalSettingsService::RATE_LIMIT_REGISTER_MAX_ATTEMPTS => GlobalSettingLimits::RATE_LIMIT_COUNT_MAX + 1],
            ],
        ];
    }

    #[DataProvider('invalidSettingUpdateProvider')]
    public function testUpdateSettingsRejectsInvalidValuesWithoutPersisting(array $values): void
    {
        $actor = $this->createUserFixture('global-settings-invalid-' . bin2hex(random_bytes(4)), 'Invalid Actor');

        try {
            $this->globalSettingsService->updateSettings($values, $actor->getId());
            self::fail('Expected invalid global setting values to be rejected.');
        } catch (InvalidArgumentException) {
        }

        self::assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM global_setting')->fetchColumn());
        self::assertSame([], $this->entriesForAction($actor->getId(), AuditActionType::GLOBAL_SETTING_UPDATED));
    }

    public function testCorruptStoredOverrideIsRejectedOnRead(): void
    {
        $this->globalSettingsService->saveAsNew(new GlobalSettingEntity(
            id: null,
            settingKey: 'audit_log_retention_months',
            settingValue: 'not-a-number',
        ));

        $this->expectException(InvalidArgumentException::class);

        $this->globalSettingsService->getAuditLogRetentionMonths();
    }

    public function testAuditWriteFailureRollsBackTheSettingChange(): void
    {
        $actor = $this->createUserFixture('global-settings-audit-fail-' . bin2hex(random_bytes(4)), 'Audit Fail Actor');
        $this->globalSettingsService->updateSettings([
            GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => 6,
        ], $actor->getId());

        $this->pdo->exec(
            'CREATE TRIGGER fail_global_setting_audit BEFORE INSERT ON audit_log '
            . "WHEN NEW.action_type = " . AuditActionType::GLOBAL_SETTING_UPDATED->value . ' '
            . "BEGIN SELECT RAISE(ABORT, 'audit failure'); END;"
        );
        try {
            try {
                $this->globalSettingsService->updateSettings([
                    GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => 9,
                ], $actor->getId());
                self::fail('Expected the audit write failure to abort the update.');
            } catch (PersistenceException) {
            }
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_global_setting_audit');
        }

        self::assertSame(6, $this->globalSettingsService->getAuditLogRetentionMonths());
        self::assertCount(1, $this->entriesForAction($actor->getId(), AuditActionType::GLOBAL_SETTING_UPDATED));
    }

    public function testLaterSettingFailureRollsBackEarlierSettingsInTheSameUpdate(): void
    {
        $actor = $this->createUserFixture('global-settings-rollback-' . bin2hex(random_bytes(4)), 'Rollback Actor');
        $this->pdo->exec(
            'CREATE TRIGGER fail_global_setting_write BEFORE INSERT ON global_setting '
            . "WHEN NEW.setting_key = 'rate_limit_window_seconds' "
            . "BEGIN SELECT RAISE(ABORT, 'setting failure'); END;"
        );
        try {
            try {
                $this->globalSettingsService->updateSettings([
                    GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS => 6,
                    GlobalSettingsService::RATE_LIMIT_WINDOW_SECONDS => 120,
                ], $actor->getId());
                self::fail('Expected the second setting write to abort the update.');
            } catch (PersistenceException) {
            }
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_global_setting_write');
        }

        self::assertSame(AUDIT_LOG_RETENTION_MONTHS, $this->globalSettingsService->getAuditLogRetentionMonths());
        self::assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM global_setting')->fetchColumn());
        self::assertSame([], $this->entriesForAction($actor->getId(), AuditActionType::GLOBAL_SETTING_UPDATED));
    }

    /** @return array<string, array{value: int, default: int, overridden: bool}> */
    private function settingsByKey(): array
    {
        $settings = [];
        foreach ($this->globalSettingsService->getSettings() as $setting) {
            $settings[$setting['key']] = $setting;
        }
        return $settings;
    }

    /** @return list<array{actionType: int, context: string}> */
    private function entriesForAction(int $actorId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($actorId, 30)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === $actionType->value)
            |> array_values(...);
    }
}
