<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Service\Core\RateLimitPolicyService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class RateLimitPolicyServiceTest extends SimpleTestCase
{
    #[Mock(RateLimitService::class)]
    private RateLimitService|MockObject $rateLimitService;

    #[Mock(GlobalSettingsService::class)]
    private GlobalSettingsService|MockObject $globalSettingsService;

    private RateLimitPolicyService $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new RateLimitPolicyService(
            $this->rateLimitService,
            $this->globalSettingsService,
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLoginAttemptChecksLoginNameAndClientKeys(): void
    {
        $this->rateLimitService
            ->expects(self::once())
            ->method('recordLoginRateLimitIfBlocked')
            ->with(
                ['login:name:alice', 'login:client:203.0.113.5'],
                'alice',
                '203.0.113.5',
            )
            ->willReturn(12);

        self::assertSame(12, $this->policy->checkLoginAttempt('alice', '203.0.113.5'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLoginAttemptUsesUnknownClientWhenAddressIsMissing(): void
    {
        $this->rateLimitService
            ->expects(self::once())
            ->method('recordLoginRateLimitIfBlocked')
            ->with(
                ['login:name:alice', 'login:client:unknown'],
                'alice',
                null,
            )
            ->willReturn(null);

        self::assertNull($this->policy->checkLoginAttempt('alice', null));
    }

    public function testRecordLoginFailureReadsEffectiveSettingsOnce(): void
    {
        $this->expectLoginLimitSettings();
        $this->rateLimitService
            ->expects(self::once())
            ->method('recordLoginFailures')
            ->with(
                ['login:name:alice', 'login:client:203.0.113.5'],
                RATE_LIMIT_LOGIN_MAX_FAILURES,
                RATE_LIMIT_WINDOW_SECONDS,
                RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
                RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
                7,
                'alice',
                '203.0.113.5',
            );

        $this->policy->recordLoginFailure('alice', '203.0.113.5', 7);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResetLoginNameClearsOnlyTheLoginNameKey(): void
    {
        $this->rateLimitService
            ->expects(self::once())
            ->method('reset')
            ->with('login:name:alice');

        $this->policy->resetLoginName('alice');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReauthAttemptChecksUserAndClientKeys(): void
    {
        $this->rateLimitService
            ->expects(self::once())
            ->method('recordReauthRateLimitIfBlocked')
            ->with(
                ['reauth:user:7', 'reauth:client:203.0.113.5'],
                7,
                '203.0.113.5',
            )
            ->willReturn(9);

        self::assertSame(9, $this->policy->checkReauthAttempt(7, '203.0.113.5'));
    }

    public function testRecordReauthFailureReadsTheSameEffectiveSettingsOnce(): void
    {
        $this->expectLoginLimitSettings();
        $this->rateLimitService
            ->expects(self::once())
            ->method('recordReauthFailures')
            ->with(
                ['reauth:user:7', 'reauth:client:203.0.113.5'],
                RATE_LIMIT_LOGIN_MAX_FAILURES,
                RATE_LIMIT_WINDOW_SECONDS,
                RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
                RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
                7,
                '203.0.113.5',
            );

        $this->policy->recordReauthFailure(7, '203.0.113.5');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResetReauthUserClearsOnlyTheUserKey(): void
    {
        $this->rateLimitService
            ->expects(self::once())
            ->method('reset')
            ->with('reauth:user:7');

        $this->policy->resetReauthUser(7);
    }

    public function testRegistrationAttemptUsesClientKeyAndNormalizesMissingAddress(): void
    {
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitRegisterMaxAttempts')
            ->willReturn(RATE_LIMIT_REGISTER_MAX_ATTEMPTS);
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitRegisterWindowSeconds')
            ->willReturn(RATE_LIMIT_REGISTER_WINDOW_SECONDS);
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitRegisterCooldownSeconds')
            ->willReturn(RATE_LIMIT_REGISTER_COOLDOWN_SECONDS);
        $this->rateLimitService
            ->expects(self::once())
            ->method('consume')
            ->with(
                'register:client:unknown',
                RATE_LIMIT_REGISTER_MAX_ATTEMPTS,
                RATE_LIMIT_REGISTER_WINDOW_SECONDS,
                RATE_LIMIT_REGISTER_COOLDOWN_SECONDS,
                null,
                'register',
                'unknown',
            )
            ->willReturn(30);

        self::assertSame(30, $this->policy->consumeRegistrationAttempt(null));
    }

    public function testUploadAttemptUsesUserKeyAndSharedWindow(): void
    {
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitUploadMaxAttempts')
            ->willReturn(RATE_LIMIT_UPLOAD_MAX_ATTEMPTS);
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitWindowSeconds')
            ->willReturn(RATE_LIMIT_WINDOW_SECONDS);
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitUploadCooldownSeconds')
            ->willReturn(RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS);
        $this->rateLimitService
            ->expects(self::once())
            ->method('consume')
            ->with(
                'upload:user:7',
                RATE_LIMIT_UPLOAD_MAX_ATTEMPTS,
                RATE_LIMIT_WINDOW_SECONDS,
                RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS,
                7,
                'upload',
            )
            ->willReturn(null);

        self::assertNull($this->policy->consumeUploadAttempt(7));
    }

    public function testApiKeyAttemptUsesUserKeyAndSharedWindow(): void
    {
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitApiKeyMaxAttempts')
            ->willReturn(RATE_LIMIT_API_KEY_MAX_ATTEMPTS);
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitWindowSeconds')
            ->willReturn(RATE_LIMIT_WINDOW_SECONDS);
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitApiKeyCooldownSeconds')
            ->willReturn(RATE_LIMIT_API_KEY_COOLDOWN_SECONDS);
        $this->rateLimitService
            ->expects(self::once())
            ->method('consume')
            ->with(
                'api-key:user:7',
                RATE_LIMIT_API_KEY_MAX_ATTEMPTS,
                RATE_LIMIT_WINDOW_SECONDS,
                RATE_LIMIT_API_KEY_COOLDOWN_SECONDS,
                7,
                'api-key',
            )
            ->willReturn(null);

        self::assertNull($this->policy->consumeApiKeyAttempt(7));
    }

    private function expectLoginLimitSettings(): void
    {
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitLoginMaxFailures')
            ->willReturn(RATE_LIMIT_LOGIN_MAX_FAILURES);
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitWindowSeconds')
            ->willReturn(RATE_LIMIT_WINDOW_SECONDS);
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitLoginCooldownSeconds')
            ->willReturn(RATE_LIMIT_LOGIN_COOLDOWN_SECONDS);
        $this->globalSettingsService
            ->expects(self::once())
            ->method('getRateLimitLoginCooldownCapSeconds')
            ->willReturn(RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS);
    }
}
