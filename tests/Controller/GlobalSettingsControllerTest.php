<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\GlobalSettingLimits;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\LoginWithAccessLevel;

class GlobalSettingsControllerTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;

    #[Autowire]
    private GlobalSettingsService $globalSettingsService;

    #[Autowire]
    private AuditLogQueryService $auditLogService;

    #[Autowire]
    private SessionService $sessionService;

    public function testGlobalSettingsRequireModeratorAccess(): void
    {
        $payload = $this->defaultPayload();

        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateGet()->getStatus());
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateUpdate($payload)->getStatus());

        foreach ([AccessLevel::NOVICE, AccessLevel::WIZARD] as $accessLevel) {
            $this->loginUserWithAccessLevel(
                'global-settings-denied-' . bin2hex(random_bytes(4)),
                'Denied Global Settings User',
                $accessLevel,
            );
            self::assertSame(HttpStatus::FORBIDDEN, $this->simulateGet()->getStatus());
            self::assertSame(HttpStatus::FORBIDDEN, $this->simulateUpdate($payload)->getStatus());
        }

        $this->loginUserWithAccessLevel(
            'global-settings-mod-' . bin2hex(random_bytes(4)),
            'Global Settings Mod',
            AccessLevel::MOD,
        );
        self::assertSame(HttpStatus::OK, $this->simulateGet()->getStatus());
        self::assertSame(HttpStatus::OK, $this->simulateUpdate($payload)->getStatus());
    }

    public function testGetReturnsDefaultsAndPostPersistsOverridesAndAuditEntries(): void
    {
        $loginName = 'global-settings-actor-' . bin2hex(random_bytes(4));
        $this->loginUserWithAccessLevel($loginName, 'Global Settings Actor', AccessLevel::MOD);
        $actorId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($actorId);

        $initialResponse = $this->simulateGet();
        self::assertSame(HttpStatus::OK, $initialResponse->getStatus());
        $initialBody = json_decode((string)$initialResponse->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertCount(12, $initialBody['settings']);
        $initialAudit = $this->settingByKey($initialBody, GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS);
        self::assertSame([
            'key' => GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS,
            'group' => 'Audit log',
            'label' => 'Audit log retention',
            'description' => 'Audit log entries older than this period are eligible for cleanup.',
            'unit' => 'calendar months',
            'value' => AUDIT_LOG_RETENTION_MONTHS,
            'default' => AUDIT_LOG_RETENTION_MONTHS,
            'overridden' => false,
            'min' => GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MIN,
            'max' => GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MAX,
        ], $initialAudit);

        $payload = $this->defaultPayload();
        $payload[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS] = 6;
        $payload[GlobalSettingsService::RATE_LIMIT_LOGIN_MAX_FAILURES] = 9;

        $updateResponse = $this->simulateUpdate($payload);
        self::assertSame(HttpStatus::OK, $updateResponse->getStatus());
        $updateBody = json_decode((string)$updateResponse->getContent(), true, JSON_THROW_ON_ERROR);
        $updatedAudit = $this->settingByKey($updateBody, GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS);
        self::assertSame(6, $updatedAudit['value']);
        self::assertTrue($updatedAudit['overridden']);
        $updatedLogin = $this->settingByKey($updateBody, GlobalSettingsService::RATE_LIMIT_LOGIN_MAX_FAILURES);
        self::assertSame(9, $updatedLogin['value']);
        self::assertTrue($updatedLogin['overridden']);
        self::assertFalse($this->settingByKey($updateBody, GlobalSettingsService::RATE_LIMIT_WINDOW_SECONDS)['overridden']);
        self::assertSame(6, $this->globalSettingsService->getAuditLogRetentionMonths());
        self::assertSame(9, $this->globalSettingsService->getRateLimitLoginMaxFailures());

        $updated = $this->entriesForAction($actorId, AuditActionType::GLOBAL_SETTING_UPDATED);
        self::assertCount(2, $updated);
        self::assertStringContainsString(
            'setting=audit_log_retention_months;value=3->6',
            implode("\n", array_column($updated, 'context')),
        );
        self::assertStringContainsString(
            'setting=rate_limit_login_max_failures;value=5->9',
            implode("\n", array_column($updated, 'context')),
        );

        $repeatResponse = $this->simulateUpdate($payload);
        self::assertSame(HttpStatus::OK, $repeatResponse->getStatus());
        self::assertCount(
            2,
            $this->entriesForAction($actorId, AuditActionType::GLOBAL_SETTING_UPDATED),
            'saving unchanged settings should not add audit entries',
        );

        $resetPayload = $payload;
        $resetPayload[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS] = AUDIT_LOG_RETENTION_MONTHS;
        $resetResponse = $this->simulateUpdate($resetPayload);
        self::assertSame(HttpStatus::OK, $resetResponse->getStatus());
        $resetAudit = $this->settingByKey(
            json_decode((string)$resetResponse->getContent(), true, JSON_THROW_ON_ERROR),
            GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS,
        );
        self::assertSame(AUDIT_LOG_RETENTION_MONTHS, $resetAudit['value']);
        self::assertFalse($resetAudit['overridden']);
        $resets = $this->entriesForAction($actorId, AuditActionType::GLOBAL_SETTING_RESET);
        self::assertCount(1, $resets);
        self::assertSame('setting=audit_log_retention_months;value=6->3', $resets[0]['context']);
    }

    public function testUpdateValidatesRequiredFieldsAndRanges(): void
    {
        $this->loginUserWithAccessLevel(
            'global-settings-validation-' . bin2hex(random_bytes(4)),
            'Global Settings Validation',
            AccessLevel::MOD,
        );
        $payload = $this->defaultPayload();

        $missing = $payload;
        unset($missing[GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS]);
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateUpdate($missing)->getStatus());

        $invalidValues = [
            [GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS, '6'],
            [GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS, 0],
            [GlobalSettingsService::AUDIT_LOG_RETENTION_MONTHS, GlobalSettingLimits::AUDIT_LOG_RETENTION_MONTHS_MAX + 1],
            [GlobalSettingsService::RATE_LIMIT_WINDOW_SECONDS, 0],
            [GlobalSettingsService::RATE_LIMIT_WINDOW_SECONDS, GlobalSettingLimits::RATE_LIMIT_SECONDS_MAX + 1],
            [GlobalSettingsService::RATE_LIMIT_LOGIN_MAX_FAILURES, 6.5],
            [GlobalSettingsService::RATE_LIMIT_REGISTER_MAX_ATTEMPTS, GlobalSettingLimits::RATE_LIMIT_COUNT_MAX + 1],
        ];
        foreach ($invalidValues as [$key, $value]) {
            $invalidPayload = $payload;
            $invalidPayload[$key] = $value;
            self::assertSame(
                HttpStatus::BAD_REQUEST,
                $this->simulateUpdate($invalidPayload)->getStatus(),
                "Expected $key = " . var_export($value, true) . ' to be rejected.',
            );
        }

        foreach ($this->globalSettingsService->getSettings() as $setting) {
            self::assertFalse($setting['overridden'], 'invalid updates must not persist overrides');
        }
    }

    public function testRuntimeRateLimitOverrideAppliesToLoginAttempts(): void
    {
        $this->loginUserWithAccessLevel(
            'global-settings-rate-limit-' . bin2hex(random_bytes(4)),
            'Global Settings Rate Limit',
            AccessLevel::MOD,
        );
        $payload = $this->defaultPayload();
        $payload[GlobalSettingsService::RATE_LIMIT_LOGIN_MAX_FAILURES] = 2;
        $payload[GlobalSettingsService::RATE_LIMIT_LOGIN_COOLDOWN_SECONDS] = 30;
        self::assertSame(HttpStatus::OK, $this->simulateUpdate($payload)->getStatus());
        $this->sessionService->destroySession();

        $loginName = 'unknown-global-limit-user-' . bin2hex(random_bytes(4));
        for ($attempt = 0; $attempt < 2; $attempt++) {
            self::assertSame(
                HttpStatus::UNAUTHORIZED,
                $this->simulateLogin($loginName, 'wrong-password')->getStatus(),
            );
        }
        $blocked = $this->simulateLogin($loginName, 'wrong-password');
        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $blocked->getStatus());
        $retryAfter = $blocked->getHeaders()[HttpHeader::RETRY_AFTER->value] ?? null;
        self::assertIsString($retryAfter);
        self::assertGreaterThan(0, (int)$retryAfter);
        self::assertLessThanOrEqual(30, (int)$retryAfter);
    }

    /** @return array<string, int> */
    private function defaultPayload(): array
    {
        $payload = [];
        foreach ($this->globalSettingsService->getSettings() as $setting) {
            $payload[$setting['key']] = $setting['default'];
        }
        return $payload;
    }

    /** @param array<string, mixed> $body */
    private function settingByKey(array $body, string $key): array
    {
        foreach ($body['settings'] as $setting) {
            if ($setting['key'] === $key) {
                return $setting;
            }
        }
        self::fail("Missing setting $key");
    }

    /** @return list<array{actionType: int, context: string}> */
    private function entriesForAction(int $actorId, AuditActionType $actionType): array
    {
        return $this->auditLogService->getRecentEntriesForUser($actorId, 30)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === $actionType->value)
            |> array_values(...);
    }

    private function simulateGet(): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/global-settings'),
            method: HttpMethod::GET,
        ));
    }

    /** @param array<string, mixed> $payload */
    private function simulateUpdate(array $payload): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/global-settings'),
            method: HttpMethod::POST,
            postParams: $payload,
        ));
    }

    private function simulateLogin(string $loginName, string $password): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: ['loginName' => $loginName, 'password' => $password],
        ));
    }
}
