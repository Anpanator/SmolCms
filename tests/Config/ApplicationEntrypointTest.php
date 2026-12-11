<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class ApplicationEntrypointTest extends SimpleTestCase
{
    public function testEntrypointExitsZeroAfterASuccessfulCliCommand(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runEntrypoint(['--generate-migration']);

        self::assertSame(0, $exitCode, $stderr);
        self::assertStringContainsString('Usage: --generate-migration', $stdout);
    }

    public function testEntrypointExitsNonZeroAfterAFailingCliCommand(): void
    {
        $missingBackup = ROOT_DIR . '/private/init/missing-restore-'
            . bin2hex(random_bytes(4)) . '.sq3';

        [$exitCode, $stdout, $stderr] = $this->runEntrypoint(['--restore', $missingBackup]);

        self::assertSame(1, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('--restore failed:', $stderr);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runEntrypoint(array $arguments): array
    {
        $bootstrap = sprintf(
            <<<'PHP'
            declare(strict_types=1);
            $_SERVER['argv'] = %s;
            $GLOBALS['argv'] = $_SERVER['argv'];
            require %s;
            PHP,
            var_export(array_merge(['app.php'], $arguments), true),
            var_export(ROOT_DIR . '/src/app.php', true),
        );
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', $bootstrap],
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

        self::assertIsString($stdout);
        self::assertIsString($stderr);

        return [$exitCode, $stdout, $stderr];
    }
}
