<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use Throwable;

use function dirname;
use function fclose;
use function fread;
use function fwrite;
use function is_resource;
use function is_string;
use function microtime;
use function preg_match;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_server;
use function str_contains;
use function str_replace;
use function strrpos;
use function substr;
use function trim;
use function usleep;

/**
 * Test-only PHP built-in HTTP server for the app fixture router.
 *
 * Each instance binds an ephemeral loopback port and serves the real SPA
 * shell/public assets plus the endpoint fixtures in fixtures/app-router.php.
 * close() terminates the child process and closes its pipes; use it in
 * try/finally just like ChromiumBrowser.
 */
final class FixtureAppServer
{
    private const float STARTUP_TIMEOUT = 5.0;
    private const float CLOSE_TIMEOUT = 2.0;

    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes;

    private string $stdoutBuffer = '';
    private string $stderrBuffer = '';
    private bool $closed = false;

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct(
        $process,
        array $pipes,
        private int $pid,
        private string $baseUrl,
    ) {
        $this->process = $process;
        $this->pipes = $pipes;
    }

    public static function start(): self
    {
        $root = dirname(__DIR__, 3);
        $port = self::findFreePort();
        $command = [
            PHP_BINARY,
            '-d',
            'display_errors=0',
            '-S',
            '127.0.0.1:' . $port,
            '-t',
            $root,
            __DIR__ . '/fixtures/app-router.php',
        ];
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
            $process = proc_open($command, $descriptorSpec, $pipes, $root);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            throw new CdpException(
                'Could not start the PHP fixture server: ' . ($warning ?? 'proc_open returned no process.'),
            );
        }
        foreach ([1, 2] as $fd) {
            if (!isset($pipes[$fd]) || !is_resource($pipes[$fd])) {
                self::closePipes($pipes);
                proc_terminate($process, 9);
                proc_close($process);
                throw new CdpException(sprintf('PHP fixture server did not provide pipe fd %d.', $fd));
            }
            stream_set_blocking($pipes[$fd], false);
        }

        $server = new self($process, $pipes, (int) proc_get_status($process)['pid'], 'http://127.0.0.1:' . $port);
        try {
            $server->waitUntilReady();
            return $server;
        } catch (Throwable $error) {
            try {
                $server->close();
            } catch (Throwable) {
                // Preserve the startup failure.
            }
            throw $error;
        }
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function url(string $path = '/'): string
    {
        return $this->baseUrl . $path;
    }

    public function processId(): int
    {
        return $this->pid;
    }

    public function isRunning(): bool
    {
        if ($this->closed || !is_resource($this->process)) {
            return false;
        }
        $this->drainOutput();
        return proc_get_status($this->process)['running'];
    }

    public function stderr(): string
    {
        $this->drainOutput();
        return $this->stderrBuffer;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        $errors = [];
        try {
            $this->drainOutput();
            if (is_resource($this->process)) {
                $status = proc_get_status($this->process);
                if ($status['running']) {
                    proc_terminate($this->process, 15);
                    $deadline = microtime(true) + self::CLOSE_TIMEOUT;
                    while (microtime(true) < $deadline) {
                        $this->drainOutput();
                        $status = proc_get_status($this->process);
                        if (!$status['running']) {
                            break;
                        }
                        usleep(10_000);
                    }
                    if ($status['running']) {
                        proc_terminate($this->process, 9);
                        $deadline = microtime(true) + self::CLOSE_TIMEOUT;
                        while (microtime(true) < $deadline) {
                            $this->drainOutput();
                            $status = proc_get_status($this->process);
                            if (!$status['running']) {
                                break;
                            }
                            usleep(10_000);
                        }
                    }
                    if ($status['running']) {
                        $errors[] = new CdpException('The PHP fixture server did not exit after termination.');
                    }
                }
                self::closePipes($this->pipes);
                $this->pipes = [];
                proc_close($this->process);
                $this->process = null;
                $this->drainOutput();
            }
        } catch (Throwable $error) {
            $errors[] = $error;
        } finally {
            self::closePipes($this->pipes);
            $this->pipes = [];
        }

        if ($errors !== []) {
            throw new CdpException(
                'Failed to close the PHP fixture server: ' . $errors[0]->getMessage(),
                0,
                $errors[0],
            );
        }
    }

    private function waitUntilReady(): void
    {
        $deadline = microtime(true) + self::STARTUP_TIMEOUT;
        while (true) {
            $this->drainOutput();
            if (!is_resource($this->process)) {
                throw new CdpException('The PHP fixture server process is no longer running.');
            }
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                throw new CdpException(sprintf(
                    'The PHP fixture server exited during startup (code %d). stderr: %s',
                    $status['exitcode'],
                    trim($this->stderrBuffer),
                ));
            }
            if ($this->probe()) {
                return;
            }
            if (microtime(true) >= $deadline) {
                throw new CdpException(
                    'Timed out waiting for the PHP fixture server at ' . $this->baseUrl
                    . '. stderr: ' . trim($this->stderrBuffer),
                );
            }
            usleep(20_000);
        }
    }

    private function probe(): bool
    {
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $errorCode = 0;
            $errorMessage = '';
            $socket = stream_socket_client(
                str_replace('http://', 'tcp://', $this->baseUrl),
                $errorCode,
                $errorMessage,
                0.5,
            );
            if (!is_resource($socket)) {
                return false;
            }
            try {
                stream_set_timeout($socket, 1);
                $written = fwrite(
                    $socket,
                    "GET /healthz HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n",
                );
                if ($written === false) {
                    return false;
                }
                $response = stream_get_contents($socket);
            } finally {
                fclose($socket);
            }
            return is_string($response) && preg_match('#^HTTP/\d(?:\.\d)? 200\b#', $response) === 1;
        } finally {
            restore_error_handler();
        }
    }

    private function drainOutput(): void
    {
        foreach ([1 => 'stdoutBuffer', 2 => 'stderrBuffer'] as $fd => $property) {
            if (!isset($this->pipes[$fd]) || !is_resource($this->pipes[$fd])) {
                continue;
            }
            while (true) {
                $chunk = fread($this->pipes[$fd], 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $this->{$property} .= $chunk;
            }
        }
    }

    private static function findFreePort(): int
    {
        set_error_handler(static fn (): bool => true);
        try {
            $errorCode = 0;
            $errorMessage = '';
            $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        } finally {
            restore_error_handler();
        }
        if (!is_resource($socket)) {
            throw new CdpException('Could not reserve a loopback port for the PHP fixture server.');
        }
        try {
            $name = stream_socket_get_name($socket, false);
        } finally {
            fclose($socket);
        }
        if (!is_string($name) || !str_contains($name, ':')) {
            throw new CdpException('Could not determine the reserved PHP fixture server port.');
        }
        $separator = strrpos($name, ':');
        if ($separator === false) {
            throw new CdpException('Could not determine the reserved PHP fixture server port.');
        }
        $port = (int) substr($name, $separator + 1);
        if ($port <= 0) {
            throw new CdpException('The reserved PHP fixture server port was invalid.');
        }
        return $port;
    }

    /** @param array<int, resource> $pipes */
    private static function closePipes(array $pipes): void
    {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
    }
}
