<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class ContainerEntrypointTest extends SimpleTestCase
{
    private function entrypoint(): string
    {
        $script = file_get_contents(dirname(__DIR__, 2) . '/docker/container-entrypoint.sh');
        self::assertIsString($script);
        return $script;
    }

    public function testImageWorkerIsALongRunningProcess(): void
    {
        $script = $this->entrypoint();
        self::assertStringContainsString('--worker 100', $script);
        self::assertStringNotContainsString('--process-images', $script);
        self::assertStringNotContainsString('while true', $script);
    }

    public function testEntrypointDoesNotDeleteTheLiveProcessingLock(): void
    {
        $script = $this->entrypoint();
        self::assertStringNotContainsString('rm -f "$APP_ROOT/private/img/processing.lock"', $script);
        self::assertStringNotContainsString('processing.lock', $script);
    }

    public function testEntrypointInitializesBeforeApplyingMigrations(): void
    {
        $script = $this->entrypoint();
        $initPosition = strpos($script, '--init-db');
        $migrationsPosition = strpos($script, '--migrations --noconfirm');
        self::assertIsInt($initPosition);
        self::assertIsInt($migrationsPosition);
        self::assertLessThan($migrationsPosition, $initPosition);
    }

    public function testEntrypointTrapsTheImageStopSignalAndForwardsItToChildren(): void
    {
        $script = $this->entrypoint();
        $dockerfile = file_get_contents(dirname(__DIR__, 2) . '/docker/Dockerfile');
        self::assertIsString($dockerfile);

        self::assertMatchesRegularExpression('/^STOPSIGNAL SIGTERM$/m', $dockerfile);
        self::assertMatchesRegularExpression('/trap\s+[^\n]*\bshutdown INT\b[^\n]*\bINT\b/', $script);
        self::assertMatchesRegularExpression('/trap\s+[^\n]*\bshutdown TERM\b[^\n]*\bTERM\b/', $script);
        self::assertMatchesRegularExpression('/trap\s+[^\n]*\bshutdown QUIT\b[^\n]*\bQUIT\b/', $script);
        self::assertStringContainsString('kill -s "$signal" "$php_fpm_pid" "$nginx_pid" "$image_worker_pid"', $script);
    }

    public function testEntrypointSupervisesTheWorkerAndPreservesItsOutput(): void
    {
        $script = $this->entrypoint();

        self::assertStringContainsString('php "$APP_ROOT/src/app.php" --worker 100 &', $script);
        self::assertMatchesRegularExpression('/^\s*php[^\n]*--worker 100 &$/m', $script);
        self::assertDoesNotMatchRegularExpression('/--worker 100[^\n]*\/dev\/null/', $script);
        self::assertMatchesRegularExpression(
            '/wait -n "\$php_fpm_pid" "\$nginx_pid" "\$image_worker_pid"/',
            $script,
        );
        self::assertStringContainsString('kill -0 "$image_worker_pid"', $script);
    }
}
