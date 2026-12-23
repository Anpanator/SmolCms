<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use InvalidArgumentException;

use function array_search;
use function array_values;
use function fclose;
use function feof;
use function floor;
use function fread;
use function is_int;
use function is_resource;
use function ksort;
use function max;
use function microtime;
use function min;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function restore_error_handler;
use function round;
use function set_error_handler;
use function str_contains;
use function stream_select;
use function stream_set_blocking;
use function strlen;
use function substr;
use function usleep;

/**
 * Synchronous process runner that captures Chromium stdout/stderr, exit status and timeout.
 */
final class ChromiumProcess
{
    private const int READ_CHUNK_BYTES = 65536;
    private const float POLL_INTERVAL_SECONDS = 0.05;
    private const float TERMINATE_TIMEOUT_SECONDS = 1.0;
    private const int MAX_STDERR_BYTES = 262144;

    /**
     * @param list<string> $command
     */
    public static function run(array $command, float $timeout): ChromiumProcessResult
    {
        if ($command === []) {
            throw new InvalidArgumentException('A Chromium command is required.');
        }
        if ($timeout <= 0.0) {
            throw new InvalidArgumentException('The Chromium timeout must be greater than zero.');
        }
        return self::runMany([$command], $timeout)[0];
    }

    /**
     * Runs commands concurrently and returns captures in input order.
     *
     * @param list<list<string>> $commands
     * @return list<ChromiumProcessResult>
     */
    public static function runMany(array $commands, float $timeout): array
    {
        if ($commands === []) {
            throw new InvalidArgumentException('A Chromium command is required.');
        }
        if ($timeout <= 0.0) {
            throw new InvalidArgumentException('The Chromium timeout must be greater than zero.');
        }
        foreach ($commands as $command) {
            if ($command === []) {
                throw new InvalidArgumentException('A Chromium command is required.');
            }
        }

        $results = [];
        /** @var array<int, array{process:resource, openPipes:array<int,resource>, stdout:string, stderr:string, status:array{running:bool, exitcode:int, termsig:int, stopsig:int}}> $active */
        $active = [];
        foreach ($commands as $index => $command) {
            $started = self::startProcess($command);
            if ($started instanceof ChromiumProcessResult) {
                $results[$index] = $started;
            } else {
                $active[$index] = $started;
            }
        }

        $deadline = microtime(true) + $timeout;
        while ($active !== []) {
            $progress = false;
            foreach ($active as $index => &$state) {
                if ($state['openPipes'] !== []) {
                    if (self::readAvailable($state['openPipes'], $state['stdout'], $state['stderr'], 0.0)) {
                        $progress = true;
                    }
                }
                $status = proc_get_status($state['process']);
                $state['status'] = $status;
                if ($status['running']) {
                    continue;
                }
                if ($state['openPipes'] !== []) {
                    self::drainAvailable($state['openPipes'], $state['stdout'], $state['stderr']);
                    self::closePipes($state['openPipes']);
                }
                $results[$index] = self::completeProcess(
                    $state['process'],
                    $state['stdout'],
                    $state['stderr'],
                    $status,
                    false,
                );
                unset($active[$index]);
                $progress = true;
            }
            unset($state);
            if ($active === []) {
                break;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                foreach ($active as $index => &$state) {
                    self::terminateProcess(
                        $state['process'],
                        $state['openPipes'],
                        $state['stdout'],
                        $state['stderr'],
                        $state['status'],
                    );
                    $results[$index] = self::completeProcess(
                        $state['process'],
                        $state['stdout'],
                        $state['stderr'],
                        $state['status'],
                        true,
                    );
                    unset($active[$index]);
                }
                unset($state);
                break;
            }
            if (!$progress) {
                usleep((int) min(1000, max(1, (int) round($remaining * 1_000_000))));
            }
        }

        ksort($results);
        return array_values($results);
    }

    /**
     * @param list<string> $command
     * @return array{process:resource, openPipes:array<int,resource>, stdout:string, stderr:string, status:array{running:bool, exitcode:int, termsig:int, stopsig:int}}|ChromiumProcessResult
     */
    private static function startProcess(array $command): array|ChromiumProcessResult
    {
        $descriptorSpec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $process = proc_open($command, $descriptorSpec, $pipes, null, null);
        } finally {
            restore_error_handler();
        }
        if (!is_resource($process)) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            return new ChromiumProcessResult(
                '',
                '',
                null,
                startError: $warning ?? 'proc_open did not start a process.',
            );
        }

        $openPipes = [];
        foreach ([1, 2] as $fd) {
            if (!isset($pipes[$fd]) || !is_resource($pipes[$fd])) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_terminate($process, 9);
                proc_close($process);
                return new ChromiumProcessResult(
                    '',
                    '',
                    null,
                    startError: 'The Chromium process did not provide stdout/stderr pipes.',
                );
            }
            stream_set_blocking($pipes[$fd], false);
            $openPipes[$fd] = $pipes[$fd];
        }

        return [
            'process' => $process,
            'openPipes' => $openPipes,
            'stdout' => '',
            'stderr' => '',
            'status' => proc_get_status($process),
        ];
    }

    /**
     * @param resource $process
     * @param array{running:bool, exitcode:int, termsig:int, stopsig:int} $status
     */
    private static function completeProcess(
        $process,
        string $stdout,
        string $stderr,
        array $status,
        bool $timedOut,
    ): ChromiumProcessResult
    {
        $exitCode = null;
        $termSignal = 0;
        if (!$status['running']) {
            $termSignal = (int) $status['termsig'];
            $rawExitCode = (int) $status['exitcode'];
            $exitCode = $rawExitCode >= 0 ? $rawExitCode : null;
        }
        $closeExitCode = proc_close($process);
        if ($exitCode === null && $closeExitCode >= 0) {
            $exitCode = $closeExitCode;
        }
        return new ChromiumProcessResult($stdout, $stderr, $exitCode, $timedOut, $termSignal);
    }

    /**
     * @param resource $process
     * @param array<int, resource> $openPipes
     * @param array{running: bool, exitcode: int, termsig: int, stopsig: int} $status
     */
    private static function terminateProcess(
        $process,
        array &$openPipes,
        string &$stdout,
        string &$stderr,
        array &$status,
    ): void {
        foreach ([15, 9] as $signal) {
            proc_terminate($process, $signal);
            $deadline = microtime(true) + self::TERMINATE_TIMEOUT_SECONDS;
            while (true) {
                self::readAvailable($openPipes, $stdout, $stderr, 0.0);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    self::drainAvailable($openPipes, $stdout, $stderr);
                    self::closePipes($openPipes);
                    return;
                }
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    break;
                }
                self::readAvailable($openPipes, $stdout, $stderr, min(self::POLL_INTERVAL_SECONDS, $remaining));
            }
        }
        self::closePipes($openPipes);
    }

    /**
     * @param array<int, resource> $openPipes
     */
    private static function readAvailable(
        array &$openPipes,
        string &$stdout,
        string &$stderr,
        float $timeout,
    ): bool {
        if ($openPipes === []) {
            if ($timeout > 0.0) {
                usleep((int) min(50000, max(1, (int) round($timeout * 1000000))));
            }
            return false;
        }

        $read = array_values($openPipes);
        $write = null;
        $except = null;
        $seconds = (int) floor(max(0.0, $timeout));
        $microseconds = (int) round((max(0.0, $timeout) - $seconds) * 1000000);
        if ($microseconds >= 1000000) {
            $seconds++;
            $microseconds = 0;
        }

        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $selected = stream_select($read, $write, $except, $seconds, $microseconds);
        } finally {
            restore_error_handler();
        }
        if ($selected === false || $selected === 0) {
            if ($selected === false && $timeout > 0.0 && !str_contains((string) $warning, 'Interrupted system call')) {
                usleep(1000);
            }
            return false;
        }

        $progress = false;
        foreach ($read as $stream) {
            $fd = array_search($stream, $openPipes, true);
            if (!is_int($fd)) {
                continue;
            }
            $chunk = fread($stream, self::READ_CHUNK_BYTES);
            if ($chunk === false || $chunk === '') {
                if (feof($stream)) {
                    fclose($stream);
                    unset($openPipes[$fd]);
                    $progress = true;
                }
                continue;
            }
            if ($fd === 1) {
                $stdout .= $chunk;
            } else {
                $stderr = self::appendStderr($stderr, $chunk);
            }
            $progress = true;
        }
        return $progress;
    }

    /**
     * @param array<int, resource> $openPipes
     */
    private static function drainAvailable(array &$openPipes, string &$stdout, string &$stderr): void
    {
        $iterations = 0;
        while ($iterations < 1000 && $openPipes !== []) {
            if (!self::readAvailable($openPipes, $stdout, $stderr, 0.0)) {
                break;
            }
            $iterations++;
        }
    }

    /**
     * @param array<int, resource> $openPipes
     */
    private static function closePipes(array &$openPipes): void
    {
        foreach ($openPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $openPipes = [];
    }

    private static function appendStderr(string $buffer, string $chunk): string
    {
        $combined = $buffer . $chunk;
        return strlen($combined) > self::MAX_STDERR_BYTES
            ? substr($combined, -self::MAX_STDERR_BYTES)
            : $combined;
    }
}
