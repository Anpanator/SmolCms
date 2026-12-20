<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\TestUtils\SimpleTestCase;

use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_sum;
use function array_values;
use function basename;
use function escapeshellarg;
use function getenv;
use function glob;
use function implode;
use function is_array;
use function is_executable;
use function is_file;
use function is_string;
use function json_decode;
use function preg_match;
use function rawurlencode;
use function shell_exec;
use function sort;
use function sprintf;
use function str_contains;
use function trim;

final class FrontendTest extends SimpleTestCase
{
    // The suite's settle() helpers advance virtual time; the Projects modules
    // and computed layout coverage pushed the total past the old 60-second budget.
    private const CHROMIUM_FLAGS = '--headless=new --no-sandbox --disable-gpu --allow-file-access-from-files --virtual-time-budget=120000 --dump-dom';
    private const MODULE_ENV = 'FRONTEND_MODULE';

    /** @var array{total: int, passed: int, failed: int, failures: array<int, array<string, string>>, modules: array<string, array<string, mixed>>}|null */
    private static ?array $results = null;
    private static ?string $runnerProblem = null;
    private static string $selectedModule = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$results = null;
        self::$runnerProblem = null;
        self::$selectedModule = trim((string) getenv(self::MODULE_ENV));

        $binary = self::findChromiumBinary();
        if ($binary === null) {
            self::$runnerProblem = 'No Chromium binary found. Set the CHROMIUM_BINARY environment variable '
                . 'or install chromium so it can be located via "command -v chromium". '
                . 'The frontend test suite requires headless Chromium.';
            return;
        }

        $runnerPath = ROOT_DIR . '/tests/frontend/runner.html';
        if (!is_file($runnerPath)) {
            self::$runnerProblem = sprintf('The frontend runner is missing: %s', $runnerPath);
            return;
        }

        $url = 'file://' . $runnerPath;
        if (self::$selectedModule !== '') {
            $url .= '?module=' . rawurlencode(self::$selectedModule);
        }

        $command = sprintf(
            '%s %s %s 2>/dev/null',
            escapeshellarg($binary),
            self::CHROMIUM_FLAGS,
            escapeshellarg($url),
        );
        $output = shell_exec($command);
        if (!is_string($output) || trim($output) === '') {
            self::$runnerProblem = 'Chromium did not produce any output.';
            return;
        }

        $completed = str_contains($output, 'data-complete="true"');
        $results = self::parseResults($output);
        if ($results === null) {
            self::$runnerProblem = 'The frontend test runner produced no readable test-results JSON. '
                . 'A syntax error or import failure in the driver script can cause this.';
            return;
        }

        self::$results = $results;
        if (!$completed) {
            self::$runnerProblem = sprintf(
                'The frontend test runner did not finish (missing data-complete="true").%s',
                self::formatFailures($results['failures']),
            );
        }
    }

    /** @return array<string, array{string}> */
    public static function frontendModuleProvider(): array
    {
        $selected = trim((string) getenv(self::MODULE_ENV));
        $modules = $selected !== '' ? [$selected] : self::discoverTestModules();
        $provider = [];
        foreach ($modules as $module) {
            $provider[$module] = [$module];
        }
        return $provider;
    }

    public function testFrontendRunnerReportsEveryModuleConsistently(): void
    {
        $results = $this->requireResults();
        self::assertGreaterThan(0, $results['total'], 'The frontend suite must contain tests.');

        $expectedModules = self::$selectedModule !== ''
            ? [self::$selectedModule]
            : self::discoverTestModules();
        $reportedModules = array_keys($results['modules'])
            |> array_diff(?, ['runner'])
            |> array_values(...);
        sort($reportedModules);

        self::assertSame(
            $expectedModules,
            $reportedModules,
            'The frontend runner must report exactly the selected test modules.'
            . $this->describeModuleDiff($expectedModules, $reportedModules),
        );

        self::assertSame(
            $results['failed'],
            $results['modules']
                |> array_map(static fn (array $module): int => (int) ($module['failed'] ?? 0), ?)
                |> array_sum(...),
            'The top-level failure count must match the per-module failure counts.',
        );

        $runnerFailures = $results['modules']['runner']['failures'] ?? [];
        self::assertSame(
            [],
            $runnerFailures,
            'The frontend runner itself reported failures.' . self::formatFailures($runnerFailures),
        );
        self::assertLessThanOrEqual(
            $results['total'],
            $results['passed'],
            'The passed count cannot exceed the total test count.',
        );
    }

    #[DataProvider('frontendModuleProvider')]
    public function testFrontendModule(string $module): void
    {
        $results = $this->requireResults();
        if (!array_key_exists($module, $results['modules'])) {
            self::fail(sprintf(
                'Frontend module "%s" reported no results. It may have failed to import or is not registered in runner.html.%s',
                $module,
                self::formatFailures($results['failures']),
            ));
        }

        $report = $results['modules'][$module];
        $failures = is_array($report['failures'] ?? null) ? $report['failures'] : [];
        self::assertSame(
            0,
            $report['failed'] ?? null,
            sprintf(
                'Frontend module "%s" has %d failing test(s).%s',
                $module,
                (int) ($report['failed'] ?? 0),
                self::formatFailures($failures),
            ),
        );
        self::assertGreaterThan(
            0,
            $report['total'] ?? 0,
            sprintf('Frontend module "%s" did not run any tests.%s', $module, self::formatFailures($failures)),
        );
        self::assertSame(
            $report['total'] ?? null,
            $report['passed'] ?? null,
            sprintf('Frontend module "%s" has inconsistent pass/total counts.', $module),
        );
    }

    /** @return array{total: int, passed: int, failed: int, failures: array<int, array<string, string>>, modules: array<string, array<string, mixed>>} */
    private function requireResults(): array
    {
        if (self::$runnerProblem !== null) {
            self::fail(self::$runnerProblem);
        }
        self::assertNotNull(self::$results);
        return self::$results;
    }

    /** @return array{total: int, passed: int, failed: int, failures: array<int, array<string, string>>, modules: array<string, array<string, mixed>>}|null */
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

    /** @return array<int, string> */
    private static function discoverTestModules(): array
    {
        $modules = (glob(ROOT_DIR . '/tests/frontend/*.test.js') ?: [])
            |> array_map(basename(?, '.test.js'), ?);
        sort($modules);
        return $modules;
    }

    private static function findChromiumBinary(): ?string
    {
        $envBinary = getenv('CHROMIUM_BINARY');
        if (is_string($envBinary) && $envBinary !== '' && is_executable($envBinary)) {
            return $envBinary;
        }
        $located = trim((string) shell_exec('command -v chromium 2>/dev/null'));
        return $located !== '' && is_executable($located) ? $located : null;
    }

    /** @param array<int, array<string, string>> $failures */
    private static function formatFailures(array $failures): string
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

    /** @param array<int, string> $expected @param array<int, string> $actual */
    private function describeModuleDiff(array $expected, array $actual): string
    {
        $missing = $expected
            |> array_diff(?, $actual)
            |> array_values(...);
        $extra = $actual
            |> array_diff(?, $expected)
            |> array_values(...);
        $parts = [];
        if ($missing !== []) {
            $parts[] = 'missing: ' . implode(', ', $missing);
        }
        if ($extra !== []) {
            $parts[] = 'extra: ' . implode(', ', $extra);
        }
        return $parts === [] ? '' : ' (' . implode('; ', $parts) . ')';
    }
}
