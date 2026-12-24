<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Service\Core\ExceptionResponseService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class AppConfigTest extends SimpleTestCase
{
    #[Stub(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    public function testDebugModeIsExplicitlyDisabledByDefault(): void
    {
        self::assertTrue(defined('APP_DEBUG'));
        self::assertFalse(APP_DEBUG);
    }

    public function testEntrypointAppliesTheApplicationDebugFlagToDisplayErrors(): void
    {
        self::assertSame('0', $this->displayErrorsAfterEntrypoint(false));
        self::assertSame('1', $this->displayErrorsAfterEntrypoint(true));
    }

    public function testExceptionResponsesStayEmptyWhenPhpDisplayErrorsIsEnabled(): void
    {
        $previousDisplayErrors = ini_set('display_errors', '1');
        try {
            $response = (new ExceptionResponseService($this->loggingService))
                ->createResponseFromException(new RuntimeException('sensitive detail'));
        } finally {
            if ($previousDisplayErrors !== false) {
                ini_set('display_errors', $previousDisplayErrors);
            }
        }

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testJsonRequestBodyLimitDefaultsTo64KiB(): void
    {
        self::assertTrue(defined('JSON_REQUEST_MAX_BYTES'));
        self::assertSame(64 * 1024, JSON_REQUEST_MAX_BYTES);
    }

    public function testAuditLogRetentionDefaultsToThreeCalendarMonths(): void
    {
        self::assertTrue(defined('AUDIT_LOG_RETENTION_MONTHS'));
        self::assertSame(3, AUDIT_LOG_RETENTION_MONTHS);
    }

    public function testAbuseProtectionConfigurationDefaultsAreSafe(): void
    {
        self::assertTrue(defined('ALLOWED_HOSTS'));
        self::assertSame(
            ['localhost', '127.0.0.1', '[::1]'],
            ALLOWED_HOSTS,
            'Host validation defaults to loopback so local development works and arbitrary hosts are rejected',
        );

        self::assertTrue(defined('TRUSTED_PROXIES'));
        self::assertSame([], TRUSTED_PROXIES, 'no proxy is trusted unless the deployment opts in');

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

    private function displayErrorsAfterEntrypoint(bool $debug): string
    {
        $bootstrap = sprintf(
            <<<'PHP'
            declare(strict_types=1);
            define('APP_DEBUG', %s);
            register_shutdown_function(static function (): void {
                fwrite(STDERR, 'DISPLAY_ERRORS=' . ini_get('display_errors') . PHP_EOL);
            });
            $_SERVER['argv'] = ['app.php', '--invalid-command'];
            $GLOBALS['argv'] = $_SERVER['argv'];
            require %s;
            PHP,
            $debug ? 'true' : 'false',
            var_export(ROOT_DIR . '/src/app.php', true),
        );

        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=' . ($debug ? '0' : '1'), '-r', $bootstrap],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $stderr);
        self::assertStringContainsString('Available commands:', $stdout);
        self::assertSame(1, preg_match('~^DISPLAY_ERRORS=(.*)$~m', $stderr, $matches), $stderr);

        return $matches[1];
    }
}
