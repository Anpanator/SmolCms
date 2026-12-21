<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use InvalidArgumentException;
use JsonException;
use Throwable;

use function array_column;
use function array_search;
use function array_unique;
use function array_values;
use function fclose;
use function feof;
use function floor;
use function fread;
use function fwrite;
use function implode;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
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
use function sprintf;
use function str_contains;
use function stream_select;
use function stream_set_blocking;
use function strlen;
use function strpos;
use function substr;
use function trim;
use function usleep;

/**
 * Synchronous Chrome DevTools Protocol transport over --remote-debugging-pipe.
 *
 * Chromium reads NUL-terminated JSON commands from fd 3 and writes
 * NUL-terminated JSON responses and events on fd 4. Protocol events are
 * buffered while waiting for command responses so callers can wait for or
 * drain them later.
 */
final class CdpPipeTransport
{
    private const int MAX_OUTPUT_BYTES = 262144;
    private const float SHUTDOWN_TERMINATE_TIMEOUT = 0.5;

    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes;

    /** @var array<int, bool> */
    private array $closedPipes = [];

    private string $readBuffer = '';
    private string $stdoutBuffer = '';
    private string $stderrBuffer = '';

    /** @var array<int, array{method: string, params: array<string, mixed>, sessionId: ?string}> */
    private array $events = [];

    private int $nextCommandId = 1;
    private int $pid;
    private float $defaultCommandTimeout;
    private bool $closed = false;

    /** @var array{running: bool, exitcode: int, termsig: int, stopsig: int}|null */
    private ?array $lastStatus = null;

    /**
     * Starts a child process that speaks CDP over fd 3 (commands) and fd 4 (responses).
     *
     * @param list<string> $command
     * @param array<string, string>|null $environment
     */
    public static function start(array $command, float $commandTimeout = 10.0, ?array $environment = null): self
    {
        if ($command === []) {
            throw new InvalidArgumentException('A CDP process command is required.');
        }
        if ($commandTimeout <= 0.0) {
            throw new InvalidArgumentException('The CDP command timeout must be greater than zero.');
        }

        $descriptorSpec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
            3 => ['pipe', 'r'],
            4 => ['pipe', 'w'],
        ];

        $pipes = [];
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $process = proc_open($command, $descriptorSpec, $pipes, null, $environment);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            throw new CdpException(
                'Could not start CDP process: ' . ($warning ?? 'proc_open returned no process.'),
            );
        }

        foreach ([1, 2, 3, 4] as $fd) {
            if (!isset($pipes[$fd]) || !is_resource($pipes[$fd])) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_terminate($process, 9);
                proc_close($process);
                throw new CdpException(sprintf('CDP process did not provide pipe fd %d.', $fd));
            }
            stream_set_blocking($pipes[$fd], false);
        }

        $status = proc_get_status($process);
        return new self($process, $pipes, (int) $status['pid'], $commandTimeout);
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct($process, array $pipes, int $pid, float $defaultCommandTimeout)
    {
        $this->process = $process;
        $this->pipes = $pipes;
        $this->pid = $pid;
        $this->defaultCommandTimeout = $defaultCommandTimeout;
    }

    public function __destruct()
    {
        try {
            $this->shutdown();
        } catch (Throwable) {
            // Destructors must not throw.
        }
    }

    /**
     * Sends one command and waits for its matching response.
     *
     * Params are always encoded as a JSON object (empty params become `{}`),
     * even when the caller supplies an empty PHP array.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function sendCommand(
        string $method,
        array $params = [],
        ?string $sessionId = null,
        ?float $timeout = null,
    ): array {
        if ($this->closed) {
            throw new CdpException('The CDP transport is closed.');
        }

        $commandTimeout = $timeout ?? $this->defaultCommandTimeout;
        if ($commandTimeout <= 0.0) {
            throw new InvalidArgumentException('The CDP command timeout must be greater than zero.');
        }

        $id = $this->nextCommandId++;
        $message = [
            'id' => $id,
            'method' => $method,
            'params' => (object) $params,
        ];
        if ($sessionId !== null && $sessionId !== '') {
            $message['sessionId'] = $sessionId;
        }

        try {
            $encoded = json_encode($message, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new CdpException(
                sprintf('Could not encode CDP command %s: %s', $method, $exception->getMessage()),
                0,
                $exception,
            );
        }

        $deadline = microtime(true) + $commandTimeout;
        $this->writeAll($encoded . "\0", $deadline, $method, $commandTimeout);

        while (true) {
            $response = $this->processMessages($id, $method);
            if ($response !== null) {
                return $response;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                throw $this->timeoutException($method, $commandTimeout);
            }

            if ($this->openReadStreams() === []) {
                throw $this->closedException($method);
            }

            $this->readOnce($remaining);
        }
    }

    /** @return list<array{method: string, params: array<string, mixed>, sessionId: ?string}> */
    public function takeEvents(): array
    {
        $this->drainAvailable();
        $this->processMessages(null, null);
        $events = $this->events;
        $this->events = [];
        return $events;
    }

    /**
     * Waits for and removes the first buffered event matching the method and predicate.
     *
     * @param (callable(array{method: string, params: array<string, mixed>, sessionId: ?string}): bool)|null $predicate
     * @return array{method: string, params: array<string, mixed>, sessionId: ?string}
     */
    public function waitForEvent(string $method, ?callable $predicate = null, float $timeout = 5.0): array
    {
        if ($timeout < 0.0) {
            throw new InvalidArgumentException('The CDP event timeout cannot be negative.');
        }

        $deadline = microtime(true) + $timeout;
        while (true) {
            $this->processMessages(null, null);
            $event = $this->removeBufferedEvent($method, $predicate);
            if ($event !== null) {
                return $event;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                $bufferedMethods = $this->events
                    |> array_column(?, 'method')
                    |> array_unique(...)
                    |> array_values(...);
                $suffix = $bufferedMethods === []
                    ? ''
                    : ' Buffered event methods: ' . implode(', ', $bufferedMethods) . '.';
                throw new CdpException(
                    sprintf('Timed out waiting for CDP event %s after %.2f seconds.%s', $method, $timeout, $suffix),
                );
            }

            if ($this->openReadStreams() === []) {
                throw $this->closedException('event ' . $method);
            }

            $this->readOnce($remaining);
        }
    }

    public function clearEvents(): void
    {
        $this->events = [];
    }

    public function processId(): int
    {
        return $this->pid;
    }

    public function isRunning(): bool
    {
        return $this->refreshStatus()['running'];
    }

    public function stdout(): string
    {
        return $this->stdoutBuffer;
    }

    public function stderr(): string
    {
        return $this->stderrBuffer;
    }

    /** Sends a signal to the child process when it is still running. */
    public function terminate(int $signal = 15): void
    {
        if (!is_resource($this->process) || !$this->isRunning()) {
            return;
        }
        proc_terminate($this->process, $signal);
    }

    /** Polls process status while draining stdout/stderr so pipes cannot block the child. */
    public function waitForExit(float $timeout): bool
    {
        $deadline = microtime(true) + max(0.0, $timeout);
        while (true) {
            $this->drainAvailable(20);
            if (!$this->isRunning()) {
                $this->drainAvailable();
                return true;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                return false;
            }

            if ($this->openReadStreams() !== []) {
                $this->readOnce(min($remaining, 0.05));
            } else {
                usleep((int) min(10000, max(1, $remaining * 1000000)));
            }
        }
    }

    /**
     * Terminates the child if necessary, drains output, closes all pipes and reaps the process.
     * Safe to call more than once.
     */
    public function shutdown(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        try {
            if ($this->isRunning()) {
                $this->terminate();
                if (!$this->waitForExit(self::SHUTDOWN_TERMINATE_TIMEOUT)) {
                    $this->terminate(9);
                    $this->waitForExit(self::SHUTDOWN_TERMINATE_TIMEOUT);
                }
            }
            if ($this->isRunning()) {
                $this->terminate(9);
                $this->waitForExit(self::SHUTDOWN_TERMINATE_TIMEOUT);
            }
            $this->drainAvailable();
        } catch (Throwable) {
            // Cleanup must continue even if a pipe read fails.
        } finally {
            foreach ($this->pipes as $fd => $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
                $this->closedPipes[$fd] = true;
            }
            $this->pipes = [];

            if (is_resource($this->process)) {
                $status = proc_get_status($this->process);
                if ($status['running']) {
                    proc_terminate($this->process, 9);
                }
                proc_close($this->process);
            }
            $this->process = null;
        }
    }

    private function writeAll(string $data, float $deadline, string $method, float $timeout): void
    {
        $stream = $this->pipes[3] ?? null;
        if (!is_resource($stream)) {
            throw new CdpException(sprintf('CDP transport is not writable while sending %s.', $method));
        }

        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, substr($data, $offset));
            if ($written === false) {
                throw new CdpException(sprintf('Could not write CDP command %s.', $method));
            }
            if ($written > 0) {
                $offset += $written;
                continue;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                throw $this->timeoutException($method, $timeout);
            }

            $read = null;
            $write = [$stream];
            $selected = $this->selectStreams($read, $write, $remaining);
            if ($selected === 0 && $deadline - microtime(true) <= 0.0) {
                throw $this->timeoutException($method, $timeout);
            }
        }
    }

    /** @return array<int, resource> */
    private function openReadStreams(): array
    {
        $streams = [];
        foreach ([1, 2, 4] as $fd) {
            if (!isset($this->closedPipes[$fd]) && isset($this->pipes[$fd]) && is_resource($this->pipes[$fd])) {
                $streams[$fd] = $this->pipes[$fd];
            }
        }
        return $streams;
    }

    /** Reads all currently ready pipe data without blocking. */
    private function drainAvailable(int $maxIterations = 1000): void
    {
        $iterations = 0;
        while ($iterations < $maxIterations && $this->readOnce(0.0)) {
            $iterations++;
        }
    }

    /** Returns true when at least one stream was ready; false on timeout. */
    private function readOnce(float $timeout): bool
    {
        $streams = array_values($this->openReadStreams());
        if ($streams === []) {
            return false;
        }

        $ready = $this->selectReadable($streams, $timeout);
        foreach ($ready as $stream) {
            $fd = array_search($stream, $this->pipes, true);
            if (is_int($fd)) {
                $this->readStream($fd, $stream);
            }
        }
        return $ready !== [];
    }

    /** @param resource $stream */
    private function readStream(int $fd, $stream): void
    {
        $chunk = fread($stream, 65536);
        if ($chunk === false || $chunk === '') {
            if (feof($stream)) {
                $this->closedPipes[$fd] = true;
            }
            return;
        }

        if ($fd === 4) {
            $this->readBuffer .= $chunk;
            return;
        }

        if ($fd === 1) {
            $this->stdoutBuffer = $this->appendOutput($this->stdoutBuffer, $chunk);
            return;
        }

        if ($fd === 2) {
            $this->stderrBuffer = $this->appendOutput($this->stderrBuffer, $chunk);
        }
    }

    private function appendOutput(string $buffer, string $chunk): string
    {
        $combined = $buffer . $chunk;
        return strlen($combined) > self::MAX_OUTPUT_BYTES
            ? substr($combined, -self::MAX_OUTPUT_BYTES)
            : $combined;
    }

    /**
     * Decodes all complete NUL-terminated messages in the read buffer.
     *
     * @return array<string, mixed>|null the matching command result, if present
     */
    private function processMessages(?int $expectedId, ?string $expectedMethod): ?array
    {
        $response = null;
        while (($position = strpos($this->readBuffer, "\0")) !== false) {
            $rawMessage = substr($this->readBuffer, 0, $position);
            $this->readBuffer = substr($this->readBuffer, $position + 1);
            if ($rawMessage === '') {
                continue;
            }

            try {
                $message = json_decode($rawMessage, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new CdpException('Received malformed CDP JSON: ' . $exception->getMessage(), 0, $exception);
            }
            if (!is_array($message)) {
                throw new CdpException('Received a non-object CDP message.');
            }

            if (isset($message['id'])) {
                if ($expectedId === null || (int) $message['id'] !== $expectedId) {
                    continue;
                }
                if (isset($message['error']) && is_array($message['error'])) {
                    throw $this->commandError($expectedMethod ?? 'unknown', $message['error']);
                }
                $result = $message['result'] ?? [];
                $response = is_array($result) ? $result : [];
                continue;
            }

            if (isset($message['method']) && is_string($message['method'])) {
                $params = is_array($message['params'] ?? null) ? $message['params'] : [];
                $sessionId = is_string($message['sessionId'] ?? null) ? $message['sessionId'] : null;
                $this->events[] = [
                    'method' => $message['method'],
                    'params' => $params,
                    'sessionId' => $sessionId,
                ];
                continue;
            }

            throw new CdpException('Received a CDP message without an id or method.');
        }

        return $response;
    }

    /** @param array<string, mixed> $error */
    private function commandError(string $method, array $error): CdpException
    {
        $errorMessage = is_string($error['message'] ?? null) ? $error['message'] : 'Unknown CDP error';
        $code = isset($error['code']) && is_int($error['code']) ? $error['code'] : null;
        $data = is_string($error['data'] ?? null) && $error['data'] !== '' ? $error['data'] : null;

        $message = 'CDP command ' . $method . ' failed';
        if ($code !== null) {
            $message .= ' (code ' . $code . ')';
        }
        $message .= ': ' . $errorMessage;
        if ($data !== null) {
            $message .= ' (' . $data . ')';
        }
        return new CdpException($message);
    }

    /**
     * @param callable(array{method: string, params: array<string, mixed>, sessionId: ?string}): bool|null $predicate
     * @return array{method: string, params: array<string, mixed>, sessionId: ?string}|null
     */
    private function removeBufferedEvent(string $method, ?callable $predicate): ?array
    {
        foreach ($this->events as $index => $event) {
            if ($event['method'] !== $method) {
                continue;
            }
            if ($predicate !== null && !$predicate($event)) {
                continue;
            }
            unset($this->events[$index]);
            $this->events = array_values($this->events);
            return $event;
        }
        return null;
    }

    /** @param array<int, resource> $streams @return array<int, resource> */
    private function selectReadable(array $streams, float $timeout): array
    {
        $read = array_values($streams);
        $write = null;
        $selected = $this->selectStreams($read, $write, $timeout);
        return $selected > 0 ? $read : [];
    }

    /**
     * @param array<int, resource>|null $read
     * @param array<int, resource>|null $write
     */
    private function selectStreams(?array &$read, ?array &$write, float $timeout): int
    {
        $seconds = (int) floor(max(0.0, $timeout));
        $microseconds = (int) round((max(0.0, $timeout) - $seconds) * 1000000);
        if ($microseconds >= 1000000) {
            $seconds++;
            $microseconds = 0;
        }

        $except = null;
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

        if ($selected === false) {
            if ($warning !== null && str_contains($warning, 'Interrupted system call')) {
                return 0;
            }
            throw new CdpException('stream_select failed' . ($warning !== null ? ': ' . $warning : '.'));
        }
        return $selected;
    }

    /** @return array{running: bool, exitcode: int, termsig: int, stopsig: int} */
    private function refreshStatus(): array
    {
        if (!is_resource($this->process)) {
            return ['running' => false, 'exitcode' => -1, 'termsig' => 0, 'stopsig' => 0];
        }
        if ($this->lastStatus !== null && !$this->lastStatus['running']) {
            return $this->lastStatus;
        }

        $status = proc_get_status($this->process);
        $this->lastStatus = [
            'running' => (bool) $status['running'],
            'exitcode' => (int) $status['exitcode'],
            'termsig' => (int) $status['termsig'],
            'stopsig' => (int) $status['stopsig'],
        ];
        return $this->lastStatus;
    }

    private function timeoutException(string $method, float $timeout): CdpException
    {
        return new CdpException(
            sprintf('CDP command %s timed out after %.2f seconds.%s', $method, $timeout, $this->formatOutputSuffix()),
        );
    }

    private function closedException(string $method): CdpException
    {
        $status = $this->refreshStatus();
        if ($status['running'] && $this->waitForExit(0.05)) {
            $status = $this->refreshStatus();
        }
        $reason = $status['running']
            ? 'CDP pipes closed while the process is still running'
            : sprintf(
                'process exited with code %d (signal %d)',
                $status['exitcode'],
                $status['termsig'],
            );
        return new CdpException(
            sprintf('CDP command %s failed: %s.%s', $method, $reason, $this->formatOutputSuffix()),
        );
    }

    private function formatOutputSuffix(): string
    {
        $stderr = trim($this->stderrBuffer);
        if ($stderr !== '') {
            return ' stderr: ' . $this->truncateForMessage($stderr);
        }
        $stdout = trim($this->stdoutBuffer);
        if ($stdout !== '') {
            return ' stdout: ' . $this->truncateForMessage($stdout);
        }
        return '';
    }

    private function truncateForMessage(string $output): string
    {
        return strlen($output) > 2000 ? substr($output, -2000) : $output;
    }
}
