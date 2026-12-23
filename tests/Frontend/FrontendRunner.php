<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use Closure;
use InvalidArgumentException;
use Throwable;

use function array_key_exists;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function getenv;
use function implode;
use function is_array;
use function is_executable;
use function is_file;
use function is_string;
use function json_decode;
use function preg_match;
use function rawurlencode;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

final class FrontendRunner
{
    public const float DEFAULT_TIMEOUT_SECONDS = 180.0;

    // The suite's settle() helpers advance virtual time; the Projects modules
    // and computed layout coverage pushed the total past the old 60-second budget.
    private const array CHROMIUM_FLAGS = [
        '--headless=new',
        '--no-sandbox',
        '--disable-gpu',
        '--allow-file-access-from-files',
        '--enable-logging=stderr',
        '--virtual-time-budget=120000',
        '--dump-dom',
    ];

    private const int MAX_DIAGNOSTIC_ITEMS = 20;
    private const int MAX_DIAGNOSTIC_ITEM_LENGTH = 600;

    // Chromium prints these environment warnings to stderr on healthy Linux runs.
    private const array NOISY_STDERR_FRAGMENTS = [
        'dbus/',
        'org.freedesktop.',
        'idle_linux.cc',
        'sandbox_linux.cc',
        'account_consistency_mode_manager.cc',
        'components/component_updater/',
        'components/signin/',
        'chrome/browser/signin/',
    ];

    /**
     * Runs tests/frontend/runner.html and returns parsed results or a failure problem.
     *
     * @param (Closure(list<string>, float): ChromiumProcessResult)|null $processRunner
     * @return array{
     *   results: array{total:int,passed:int,failed:int,failures:array<int,array<string,string>>,modules:array<string,array<string,mixed>>}|null,
     *   problem: string|null,
     *   diagnostics: array{stderr:list<string>,uncaught:list<string>,console:list<string>}
     * }
     */
    public static function run(
        string $binary,
        string $runnerPath,
        string $selectedModule = '',
        float $timeout = self::DEFAULT_TIMEOUT_SECONDS,
        ?Closure $processRunner = null,
    ): array {
        if (!is_file($runnerPath)) {
            return self::outcome(null, sprintf('The frontend runner is missing: %s', $runnerPath));
        }

        $url = 'file://' . $runnerPath;
        if ($selectedModule !== '') {
            $url .= '?module=' . rawurlencode($selectedModule);
        }

        $command = [$binary, ...self::CHROMIUM_FLAGS, $url];
        $execute = $processRunner ?? ChromiumProcess::run(...);
        try {
            $process = $execute($command, $timeout);
        } catch (Throwable $error) {
            return self::outcome(null, 'Could not run Chromium: ' . $error->getMessage());
        }

        return self::processOutcome($process, $url, $timeout);
    }

    /**
     * Runs disjoint module shards concurrently and merges their runner results.
     *
     * @param list<list<string>> $moduleGroups
     * @param (Closure(list<list<string>>, float): list<ChromiumProcessResult>)|null $processRunner
     * @return array{
     *   results: array{total:int,passed:int,failed:int,failures:array<int,array<string,string>>,modules:array<string,array<string,mixed>>}|null,
     *   problem: string|null,
     *   diagnostics: array{stderr:list<string>,uncaught:list<string>,console:list<string>}
     * }
     */
    public static function runSharded(
        string $binary,
        string $runnerPath,
        array $moduleGroups,
        float $timeout = self::DEFAULT_TIMEOUT_SECONDS,
        ?Closure $processRunner = null,
    ): array {
        if (!is_file($runnerPath)) {
            return self::outcome(null, sprintf('The frontend runner is missing: %s', $runnerPath));
        }
        if ($moduleGroups === []) {
            throw new InvalidArgumentException('At least one frontend module shard is required.');
        }
        $moduleGroups = array_values($moduleGroups);
        $urls = [];
        $commands = [];
        foreach ($moduleGroups as $modules) {
            if ($modules === []) {
                throw new InvalidArgumentException('A frontend module shard must contain at least one module.');
            }
            $url = 'file://' . $runnerPath . '?module=' . rawurlencode(implode(',', $modules));
            $urls[] = $url;
            $commands[] = [$binary, ...self::CHROMIUM_FLAGS, $url];
        }

        $execute = $processRunner ?? ChromiumProcess::runMany(...);
        try {
            $processes = $execute($commands, $timeout);
        } catch (Throwable $error) {
            return self::outcome(null, 'Could not run Chromium: ' . $error->getMessage());
        }
        if (count($processes) !== count($commands)) {
            return self::outcome(null, 'The Chromium batch runner must return one result per module shard.');
        }
        $processes = array_values($processes);

        $outcomes = [];
        foreach ($processes as $index => $process) {
            if (!$process instanceof ChromiumProcessResult) {
                return self::outcome(null, 'The Chromium batch runner returned an invalid process result.');
            }
            $outcome = self::processOutcome($process, $urls[$index], $timeout);
            if ($outcome['problem'] !== null) {
                $outcome['problem'] = sprintf(
                    'Frontend module shard [%s]: %s',
                    implode(', ', $moduleGroups[$index]),
                    $outcome['problem'],
                );
            }
            $outcomes[] = $outcome;
        }

        return self::mergeOutcomes($outcomes);
    }

    /**
     * @return array{
     *   results: array{total:int,passed:int,failed:int,failures:array<int,array<string,string>>,modules:array<string,array<string,mixed>>}|null,
     *   problem: string|null,
     *   diagnostics: array{stderr:list<string>,uncaught:list<string>,console:list<string>}
     * }
     */
    private static function processOutcome(
        ChromiumProcessResult $process,
        string $url,
        float $timeout,
    ): array {
        $diagnostics = self::parseDiagnostics($process->stderr);
        $diagnosticsText = self::formatDiagnostics($diagnostics);

        if ($process->startError !== null) {
            return self::outcome(
                null,
                'Could not start Chromium: ' . $process->startError . $diagnosticsText,
                $diagnostics,
            );
        }
        if ($process->timedOut) {
            return self::outcome(
                null,
                sprintf(
                    'Chromium timed out after %s seconds while running the frontend test runner.',
                    self::formatTimeout($timeout),
                ) . $diagnosticsText,
                $diagnostics,
            );
        }
        if ($process->termSignal !== 0) {
            return self::outcome(
                null,
                sprintf('Chromium crashed with signal %d while running the frontend test runner.', $process->termSignal)
                . $diagnosticsText,
                $diagnostics,
            );
        }
        if ($process->exitCode === null) {
            return self::outcome(
                null,
                'Chromium exited without an exit code while running the frontend test runner.' . $diagnosticsText,
                $diagnostics,
            );
        }
        if ($process->exitCode !== 0) {
            return self::outcome(
                null,
                sprintf('Chromium exited with code %d while running the frontend test runner.', $process->exitCode)
                . $diagnosticsText,
                $diagnostics,
            );
        }

        $output = $process->stdout;
        if (trim($output) === '') {
            if (self::findPageLoadFailure($diagnostics) !== null) {
                return self::outcome(
                    null,
                    sprintf(
                        'Chromium could not load the frontend test runner at %s (missing or unreadable file).',
                        $url,
                    ) . $diagnosticsText,
                    $diagnostics,
                );
            }
            return self::outcome(
                null,
                'Chromium did not produce any output (exit code 0).' . $diagnosticsText,
                $diagnostics,
            );
        }

        $completed = str_contains($output, 'data-complete="true"');
        $results = self::parseResults($output);
        if ($results === null) {
            return self::outcome(
                null,
                'The frontend test runner produced no readable test-results JSON. '
                . 'A syntax error or import failure in the driver script can cause this.' . $diagnosticsText,
                $diagnostics,
            );
        }
        if (!$completed) {
            return self::outcome(
                $results,
                sprintf(
                    'The frontend test runner did not finish (missing data-complete="true").%s',
                    self::formatFailures($results['failures']),
                ) . $diagnosticsText,
                $diagnostics,
            );
        }
        if ($diagnostics['uncaught'] !== [] && (int) $results['failed'] === 0) {
            return self::outcome(
                $results,
                'Chromium reported uncaught JavaScript errors while running the frontend test runner.'
                . $diagnosticsText,
                $diagnostics,
            );
        }

        return self::outcome($results, null, $diagnostics);
    }

    /**
     * @param list<array{
     *   results: array{total:int,passed:int,failed:int,failures:array<int,array<string,string>>,modules:array<string,array<string,mixed>>}|null,
     *   problem: string|null,
     *   diagnostics: array{stderr:list<string>,uncaught:list<string>,console:list<string>}
     * }> $outcomes
     * @return array{
     *   results: array{total:int,passed:int,failed:int,failures:array<int,array<string,string>>,modules:array<string,array<string,mixed>>}|null,
     *   problem: string|null,
     *   diagnostics: array{stderr:list<string>,uncaught:list<string>,console:list<string>}
     * }
     */
    private static function mergeOutcomes(array $outcomes): array
    {
        $merged = [
            'total' => 0,
            'passed' => 0,
            'failed' => 0,
            'failures' => [],
            'modules' => [],
        ];
        $diagnostics = self::emptyDiagnostics();
        $problems = [];
        $hasResults = false;
        foreach ($outcomes as $outcome) {
            if ($outcome['problem'] !== null) {
                $problems[] = $outcome['problem'];
            }
            foreach (['stderr', 'uncaught', 'console'] as $kind) {
                $diagnostics[$kind] = [...$diagnostics[$kind], ...$outcome['diagnostics'][$kind]];
            }
            $results = $outcome['results'];
            if ($results === null) {
                continue;
            }
            $hasResults = true;
            foreach (['total', 'passed', 'failed'] as $key) {
                $merged[$key] += (int) ($results[$key] ?? 0);
            }
            foreach ($results['failures'] as $failure) {
                $merged['failures'][] = $failure;
            }
            foreach ($results['modules'] as $moduleName => $report) {
                if (!is_array($report)) {
                    continue;
                }
                $name = (string) $moduleName;
                $reportFailures = is_array($report['failures'] ?? null)
                    ? array_values($report['failures'])
                    : [];
                if (!isset($merged['modules'][$name])) {
                    $merged['modules'][$name] = $report;
                    $merged['modules'][$name]['total'] = (int) ($report['total'] ?? 0);
                    $merged['modules'][$name]['passed'] = (int) ($report['passed'] ?? 0);
                    $merged['modules'][$name]['failed'] = (int) ($report['failed'] ?? 0);
                    $merged['modules'][$name]['failures'] = $reportFailures;
                    continue;
                }
                $merged['modules'][$name]['total'] = (int) ($merged['modules'][$name]['total'] ?? 0)
                    + (int) ($report['total'] ?? 0);
                $merged['modules'][$name]['passed'] = (int) ($merged['modules'][$name]['passed'] ?? 0)
                    + (int) ($report['passed'] ?? 0);
                $merged['modules'][$name]['failed'] = (int) ($merged['modules'][$name]['failed'] ?? 0)
                    + (int) ($report['failed'] ?? 0);
                $existingFailures = is_array($merged['modules'][$name]['failures'] ?? null)
                    ? $merged['modules'][$name]['failures']
                    : [];
                $merged['modules'][$name]['failures'] = [...$existingFailures, ...$reportFailures];
            }
        }
        foreach (['stderr', 'uncaught', 'console'] as $kind) {
            $diagnostics[$kind] = self::limitDiagnostics($diagnostics[$kind]);
        }
        $problem = $problems === [] ? null : implode("\n", $problems);
        return self::outcome($hasResults ? $merged : null, $problem, $diagnostics);
    }

    public static function locateChromiumBinary(): ?string
    {
        $envBinary = getenv('CHROMIUM_BINARY');
        if (is_string($envBinary) && $envBinary !== '' && is_executable($envBinary)) {
            return $envBinary;
        }

        $path = getenv('PATH');
        if (!is_string($path) || $path === '') {
            return null;
        }
        foreach (explode(PATH_SEPARATOR, $path) as $directory) {
            if ($directory === '') {
                continue;
            }
            $candidate = rtrim($directory, '/') . '/chromium';
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /** @param array<int, array<string, string>> $failures */
    public static function formatFailures(array $failures): string
    {
        if ($failures === []) {
            return '';
        }
        $lines = ['Frontend test failures:'];
        foreach ($failures as $failure) {
            $lines[] = sprintf(
                '- %s::%s: %s',
                $failure['module'] ?? 'unknown',
                $failure['name'] ?? 'unknown',
                $failure['message'] ?? 'no message',
            );
        }
        return "\n" . implode("\n", $lines);
    }

    /** @param array{stderr:list<string>,uncaught:list<string>,console:list<string>} $diagnostics */
    public static function formatDiagnostics(array $diagnostics): string
    {
        $entries = [];
        foreach ($diagnostics['uncaught'] as $line) {
            $entries[] = '- uncaught: ' . $line;
        }
        foreach ($diagnostics['console'] as $line) {
            $entries[] = '- console: ' . $line;
        }
        foreach ($diagnostics['stderr'] as $line) {
            $entries[] = '- stderr: ' . $line;
        }
        if ($entries === []) {
            return '';
        }
        return "\nChromium diagnostics:\n" . implode("\n", $entries);
    }

    /** @return array{stderr:list<string>,uncaught:list<string>,console:list<string>} */
    public static function emptyDiagnostics(): array
    {
        return ['stderr' => [], 'uncaught' => [], 'console' => []];
    }

    /**
     * @return array{total:int,passed:int,failed:int,failures:array<int,array<string,string>>,modules:array<string,array<string,mixed>>}|null
     */
    private static function parseResults(string $output): ?array
    {
        if (preg_match('/<script id="test-results"[^>]*>(.*?)<\/script>/s', $output, $matches) !== 1) {
            return null;
        }
        $results = json_decode($matches[1], true);
        if (!is_array($results)
            || !is_array($results['failures'] ?? null)
            || !is_array($results['modules'] ?? null)
            || !array_key_exists('total', $results)
            || !array_key_exists('passed', $results)
            || !array_key_exists('failed', $results)
        ) {
            return null;
        }

        return $results;
    }

    /**
     * @return array{stderr:list<string>,uncaught:list<string>,console:list<string>}
     */
    private static function parseDiagnostics(string $stderr): array
    {
        $stderrLines = [];
        $uncaught = [];
        $console = [];
        foreach (explode("\n", $stderr) as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }
            $consoleContent = self::extractConsoleContent($line);
            if ($consoleContent !== null) {
                if (str_starts_with($consoleContent, '"Uncaught')) {
                    $uncaught[] = self::truncateDiagnostic($consoleContent);
                } else {
                    $console[] = self::truncateDiagnostic($consoleContent);
                }
                continue;
            }
            if (self::isNoisyStderrLine($line)) {
                continue;
            }
            $stderrLines[] = self::truncateDiagnostic($line);
        }

        return [
            'stderr' => self::limitDiagnostics($stderrLines),
            'uncaught' => self::limitDiagnostics($uncaught),
            'console' => self::limitDiagnostics($console),
        ];
    }

    private static function extractConsoleContent(string $line): ?string
    {
        if (preg_match('/\bINFO:CONSOLE(?::\d+)?\]\s*(.*)$/s', $line, $matches) !== 1) {
            return null;
        }
        $content = trim($matches[1]);
        return $content === '' ? null : $content;
    }

    private static function isNoisyStderrLine(string $line): bool
    {
        foreach (self::NOISY_STDERR_FRAGMENTS as $fragment) {
            if (str_contains($line, $fragment)) {
                return true;
            }
        }
        return false;
    }

    /** @param array{stderr:list<string>,uncaught:list<string>,console:list<string>} $diagnostics */
    private static function findPageLoadFailure(array $diagnostics): ?string
    {
        foreach ($diagnostics['stderr'] as $line) {
            if (str_contains($line, 'Page load failed') || str_contains($line, 'net::ERR_FILE_NOT_FOUND')) {
                return $line;
            }
        }
        return null;
    }

    private static function truncateDiagnostic(string $line): string
    {
        return strlen($line) > self::MAX_DIAGNOSTIC_ITEM_LENGTH
            ? substr($line, 0, self::MAX_DIAGNOSTIC_ITEM_LENGTH) . '...'
            : $line;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function limitDiagnostics(array $lines): array
    {
        if (count($lines) <= self::MAX_DIAGNOSTIC_ITEMS) {
            return $lines;
        }
        return array_slice($lines, -self::MAX_DIAGNOSTIC_ITEMS) |> array_values(...);
    }

    private static function formatTimeout(float $timeout): string
    {
        return rtrim(rtrim(sprintf('%.3f', $timeout), '0'), '.');
    }

    /**
     * @param array{total:int,passed:int,failed:int,failures:array<int,array<string,string>>,modules:array<string,array<string,mixed>>}|null $results
     * @param array{stderr:list<string>,uncaught:list<string>,console:list<string>}|null $diagnostics
     * @return array{
     *   results: array{total:int,passed:int,failed:int,failures:array<int,array<string,string>>,modules:array<string,array<string,mixed>>}|null,
     *   problem: string|null,
     *   diagnostics: array{stderr:list<string>,uncaught:list<string>,console:list<string>}
     * }
     */
    private static function outcome(?array $results, ?string $problem, ?array $diagnostics = null): array
    {
        return [
            'results' => $results,
            'problem' => $problem,
            'diagnostics' => $diagnostics ?? self::emptyDiagnostics(),
        ];
    }
}
