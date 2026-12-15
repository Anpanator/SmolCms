<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use RuntimeException;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\SimpleTestCase;

class ContainerEntrypointTest extends SimpleTestCase
{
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

    public function testEntrypointUsesGracefulStopForWebProcessesAndStopsTheWorkerImmediately(): void
    {
        $script = $this->entrypoint();
        $dockerfile = file_get_contents(dirname(__DIR__, 2) . '/docker/Dockerfile');
        self::assertIsString($dockerfile);

        self::assertMatchesRegularExpression('/^STOPSIGNAL SIGQUIT$/m', $dockerfile);
        self::assertMatchesRegularExpression("/^\\s*trap\\s+'shutdown'\\s+INT$/m", $script);
        self::assertMatchesRegularExpression("/^\\s*trap\\s+'shutdown'\\s+TERM$/m", $script);
        self::assertMatchesRegularExpression("/^\\s*trap\\s+'shutdown'\\s+QUIT$/m", $script);
        self::assertMatchesRegularExpression('/kill\s+-s\s+QUIT\s+"\$php_fpm_pid"\s+"\$nginx_pid"/', $script);
        self::assertMatchesRegularExpression('/kill\s+-s\s+TERM\s+"\$image_worker_pid"/', $script);
        self::assertStringNotContainsString('kill -s "$signal"', $script);
    }

    public function testEntrypointForwardsGracefulStopToWebProcessesAndStopsTheWorker(): void
    {
        $root = FileSystemTestUtils::createTemporaryDirectory('smolcms-entrypoint');
        $appRoot = $root . '/app';
        $binDir = $root . '/bin';
        $signalDir = $root . '/signals';
        $stdoutLog = $root . '/stdout.log';
        $stderrLog = $root . '/stderr.log';
        $process = null;

        try {
            $this->createDirectory($appRoot . '/src');
            $this->createDirectory($binDir);
            $this->createDirectory($signalDir);
            $this->writeFile($appRoot . '/src/app.php', "<?php\ndeclare(strict_types=1);\n");
            // Background jobs inherit SIGINT/SIGQUIT ignored from the shell, like
            // the real php-fpm and nginx processes; reset them before trapping.
            $this->writeExecutable($binDir . '/php', <<<'BASH'
                #!/usr/bin/env -S --default-signal=INT --default-signal=QUIT bash
                set -eu
                if [[ "${2:-}" == "--worker" ]]; then
                    trap 'printf TERM > "$SIGNAL_DIR/worker"; exit 0' TERM
                    trap 'printf QUIT > "$SIGNAL_DIR/php-worker"; exit 0' QUIT
                    printf ready > "$SIGNAL_DIR/worker.ready"
                    while true; do sleep 0.05; done
                fi
                BASH);
            $this->writeExecutable($binDir . '/php-fpm', <<<'BASH'
                #!/usr/bin/env -S --default-signal=INT --default-signal=QUIT bash
                set -eu
                trap 'printf QUIT > "$SIGNAL_DIR/php-fpm"; exit 0' QUIT
                trap 'printf TERM > "$SIGNAL_DIR/php-fpm"; exit 0' TERM
                printf ready > "$SIGNAL_DIR/php-fpm.ready"
                while true; do sleep 0.05; done
                BASH);
            $this->writeExecutable($binDir . '/nginx', <<<'BASH'
                #!/usr/bin/env -S --default-signal=INT --default-signal=QUIT bash
                set -eu
                trap 'printf QUIT > "$SIGNAL_DIR/nginx"; exit 0' QUIT
                trap 'printf TERM > "$SIGNAL_DIR/nginx"; exit 0' TERM
                printf ready > "$SIGNAL_DIR/nginx.ready"
                while true; do sleep 0.05; done
                BASH);

            $path = $binDir . ':' . (string)getenv('PATH');
            $process = proc_open(
                [dirname(__DIR__, 2) . '/docker/container-entrypoint.sh'],
                [
                    0 => ['pipe', 'r'],
                    1 => ['file', $stdoutLog, 'a'],
                    2 => ['file', $stderrLog, 'a'],
                ],
                $pipes,
                $root,
                [
                    'PATH' => $path,
                    'APP_ROOT' => $appRoot,
                    'SIGNAL_DIR' => $signalDir,
                ],
            );
            self::assertIsResource($process);
            fclose($pipes[0]);

            foreach (['php-fpm', 'nginx', 'worker'] as $processName) {
                $this->waitForFile(
                    $process,
                    $signalDir . '/' . $processName . '.ready',
                    $stdoutLog,
                    $stderrLog,
                    "the fake $processName process to start",
                );
            }

            // POSIX SIGQUIT, the container's configured stop signal.
            proc_terminate($process, 3);

            $deadline = microtime(true) + 5.0;
            $exitCode = null;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }
                usleep(10_000);
            }
            if ($exitCode === null) {
                self::fail('The entrypoint did not exit after SIGQUIT.' . $this->processLogs($stdoutLog, $stderrLog));
            }
            self::assertSame(0, $exitCode, $this->processLogs($stdoutLog, $stderrLog));

            self::assertStringEqualsFile($signalDir . '/php-fpm', 'QUIT');
            self::assertStringEqualsFile($signalDir . '/nginx', 'QUIT');
            self::assertStringEqualsFile($signalDir . '/worker', 'TERM');
            self::assertFileDoesNotExist($signalDir . '/php-worker');
        } finally {
            if (is_resource($process)) {
                $status = proc_get_status($process);
                if ($status['running']) {
                    proc_terminate($process, 15);
                    $deadline = microtime(true) + 2.0;
                    while (microtime(true) < $deadline && proc_get_status($process)['running']) {
                        usleep(10_000);
                    }
                    if (proc_get_status($process)['running']) {
                        proc_terminate($process, 9);
                    }
                }
                proc_close($process);
            }
            FileSystemTestUtils::removeDirectoryRecursive($root);
        }
    }

    public function testPhpFpmWaitsForInFlightRequestsOnGracefulStop(): void
    {
        $configuration = file_get_contents(dirname(__DIR__, 2) . '/docker/php-fpm.conf');
        self::assertIsString($configuration);

        self::assertMatchesRegularExpression('/^process_control_timeout\s*=\s*10s$/m', $configuration);
    }

    public function testDockerDocumentationDescribesGracefulShutdownWithinTheStopGracePeriod(): void
    {
        $readme = file_get_contents(dirname(__DIR__, 2) . '/docker/README.md');
        self::assertIsString($readme);

        self::assertStringContainsString('`STOPSIGNAL SIGQUIT`', $readme);
        self::assertMatchesRegularExpression('/forwards `SIGQUIT` to PHP-FPM and\s+nginx/', $readme);
        self::assertStringContainsString('stop grace period', $readme);
        self::assertStringContainsString('`SIGKILL`', $readme);
        self::assertStringContainsString('`process_control_timeout`', $readme);
        self::assertMatchesRegularExpression('/image worker\s+immediately\s+with `SIGTERM`/', $readme);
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

    private function entrypoint(): string
    {
        $script = file_get_contents(dirname(__DIR__, 2) . '/docker/container-entrypoint.sh');
        self::assertIsString($script);
        return $script;
    }

    private function createDirectory(string $path): void
    {
        if (!mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException("Could not create test directory: $path");
        }
    }

    private function writeExecutable(string $path, string $contents): void
    {
        $this->writeFile($path, $contents . "\n");
        if (!chmod($path, 0755)) {
            throw new RuntimeException("Could not mark test file executable: $path");
        }
    }

    private function writeFile(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException("Could not write test file: $path");
        }
    }

    /** @param resource $process */
    private function waitForFile(
        $process,
        string $path,
        string $stdoutLog,
        string $stderrLog,
        string $description,
    ): void {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            if (is_file($path)) {
                return;
            }
            if (!proc_get_status($process)['running']) {
                self::fail("Entrypoint exited before $description." . $this->processLogs($stdoutLog, $stderrLog));
            }
            usleep(10_000);
        }
        self::fail("Timed out waiting for $description to start." . $this->processLogs($stdoutLog, $stderrLog));
    }

    private function processLogs(string $stdoutLog, string $stderrLog): string
    {
        $stdout = is_file($stdoutLog) ? file_get_contents($stdoutLog) : '';
        $stderr = is_file($stderrLog) ? file_get_contents($stderrLog) : '';
        return "\nstdout: " . (is_string($stdout) ? $stdout : '') . "\nstderr: " . (is_string($stderr) ? $stderr : '');
    }
}
