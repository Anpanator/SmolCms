<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class AppConfigTest extends SimpleTestCase
{
    public function testDebugModeIsExplicitlyDisabledByDefault(): void
    {
        self::assertTrue(defined('APP_DEBUG'));
        self::assertFalse(APP_DEBUG);
    }

    public function testEntrypointUsesTheApplicationDebugFlagForDisplayErrors(): void
    {
        $appSource = file_get_contents(ROOT_DIR . '/src/app.php');
        self::assertIsString($appSource);
        self::assertStringContainsString("ini_set('display_errors', APP_DEBUG ? '1' : '0');", $appSource);
    }

    public function testExceptionResponsesDoNotReadThePhpDisplayErrorsSetting(): void
    {
        $serviceSource = file_get_contents(ROOT_DIR . '/src/Service/Core/ExceptionResponseService.php');
        self::assertIsString($serviceSource);
        self::assertStringNotContainsString('ini_get', $serviceSource);
        self::assertStringNotContainsString('display_errors', $serviceSource);
        self::assertStringContainsString('return new Response($status);', $serviceSource);
    }

    public function testJsonRequestBodyLimitDefaultsTo64KiB(): void
    {
        self::assertTrue(defined('JSON_REQUEST_MAX_BYTES'));
        self::assertSame(64 * 1024, JSON_REQUEST_MAX_BYTES);
    }

    public function testAbuseProtectionConfigurationDefaultsAreSafe(): void
    {
        self::assertTrue(defined('ALLOWED_HOSTS'));
        self::assertSame([], ALLOWED_HOSTS, 'Host validation stays opt-in for existing deployments');

        foreach ([
            RATE_LIMIT_WINDOW_SECONDS,
            RATE_LIMIT_LOGIN_MAX_FAILURES,
            RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
            RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
            RATE_LIMIT_REGISTER_WINDOW_SECONDS,
            RATE_LIMIT_REGISTER_MAX_ATTEMPTS,
            RATE_LIMIT_REGISTER_COOLDOWN_SECONDS,
            RATE_LIMIT_UPLOAD_MAX_ATTEMPTS,
            RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS,
            RATE_LIMIT_API_KEY_MAX_ATTEMPTS,
            RATE_LIMIT_API_KEY_COOLDOWN_SECONDS,
        ] as $value) {
            self::assertGreaterThan(0, $value);
        }

        self::assertGreaterThanOrEqual(
            RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
            RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
        );
    }
}
