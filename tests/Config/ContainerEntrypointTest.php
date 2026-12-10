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
}
