<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\TestUtils\SimpleTestCase;

use function array_diff;
use function array_fill;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_sum;
use function array_values;
use function basename;
use function filesize;
use function getenv;
use function glob;
use function implode;
use function is_array;
use function is_file;
use function sort;
use function sprintf;
use function trim;
use function usort;

final class FrontendTest extends SimpleTestCase
{
    private const MODULE_ENV = 'FRONTEND_MODULE';
    private const int PARALLEL_SHARDS = 4;

    /** @var array{total: int, passed: int, failed: int, failures: array<int, array<string, string>>, modules: array<string, array<string, mixed>>}|null */
    private static ?array $results = null;
    private static ?string $runnerProblem = null;
    /** @var array{stderr:list<string>,uncaught:list<string>,console:list<string>} */
    private static array $diagnostics = ['stderr' => [], 'uncaught' => [], 'console' => []];
    private static string $selectedModule = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$results = null;
        self::$runnerProblem = null;
        self::$diagnostics = FrontendRunner::emptyDiagnostics();
        self::$selectedModule = trim((string) getenv(self::MODULE_ENV));

        $binary = FrontendRunner::locateChromiumBinary();
        if ($binary === null) {
            self::$runnerProblem = 'No Chromium binary found. Set the CHROMIUM_BINARY environment variable '
                . 'or install chromium so it can be located via "command -v chromium". '
                . 'The frontend test suite requires headless Chromium.';
            return;
        }

        $outcome = self::$selectedModule !== ''
            ? FrontendRunner::run(
                $binary,
                ROOT_DIR . '/tests/frontend/runner.html',
                self::$selectedModule,
            )
            : FrontendRunner::runSharded(
                $binary,
                ROOT_DIR . '/tests/frontend/runner.html',
                self::shardModules(self::discoverTestModules()),
            );
        self::$results = $outcome['results'];
        self::$runnerProblem = $outcome['problem'];
        self::$diagnostics = $outcome['diagnostics'];
    }

    /**
     * Distributes modules across Chromium shards by test file size so larger
     * suites do not share one browser process.
     *
     * @param list<string> $modules
     * @return list<list<string>>
     */
    private static function shardModules(array $modules): array
    {
        $entries = [];
        foreach ($modules as $module) {
            $path = ROOT_DIR . '/tests/frontend/' . $module . '.test.js';
            $entries[] = [
                'module' => $module,
                'weight' => is_file($path) ? (int) filesize($path) : 1,
            ];
        }
        usort(
            $entries,
            static fn (array $left, array $right): int => ($right['weight'] <=> $left['weight'])
                ?: ($left['module'] <=> $right['module']),
        );

        $shards = array_fill(0, self::PARALLEL_SHARDS, []);
        $loads = array_fill(0, self::PARALLEL_SHARDS, 0);
        foreach ($entries as $entry) {
            $target = 0;
            for ($index = 1; $index < self::PARALLEL_SHARDS; $index++) {
                if ($loads[$index] < $loads[$target]) {
                    $target = $index;
                }
            }
            $shards[$target][] = $entry['module'];
            $loads[$target] += $entry['weight'];
        }

        $groups = [];
        foreach ($shards as $shard) {
            if ($shard === []) {
                continue;
            }
            sort($shard);
            $groups[] = $shard;
        }
        return $groups;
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

    /** @return array<int, string> */
    private static function discoverTestModules(): array
    {
        $modules = (glob(ROOT_DIR . '/tests/frontend/*.test.js') ?: [])
            |> array_map(basename(?, '.test.js'), ?);
        sort($modules);
        return $modules;
    }

    /** @param array<int, array<string, string>> $failures */
    private static function formatFailures(array $failures): string
    {
        return FrontendRunner::formatFailures($failures)
            . FrontendRunner::formatDiagnostics(self::$diagnostics);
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
