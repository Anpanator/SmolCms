<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestLogFiles;

use function array_column;
use function bin2hex;
use function count;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function json_encode;
use function microtime;
use function mkdir;
use function preg_replace;
use function random_bytes;
use function sprintf;
use function str_replace;

final class FrontendRunnerTest extends SimpleTestCase
{
    private const array PASSING_RESULTS = [
        'total' => 1,
        'passed' => 1,
        'failed' => 0,
        'failures' => [],
        'modules' => [
            'sample' => ['total' => 1, 'passed' => 1, 'failed' => 0, 'failures' => []],
        ],
    ];

    public function testProcessCapturesStdoutStderrAndExitCode(): void
    {
        $result = ChromiumProcess::run(
            [PHP_BINARY, '-r', 'fwrite(STDOUT, "out-line"); fwrite(STDERR, "err-line"); exit(7);'],
            5.0,
        );

        self::assertFalse($result->timedOut);
        self::assertNull($result->startError);
        self::assertSame(7, $result->exitCode);
        self::assertSame(0, $result->termSignal);
        self::assertSame('out-line', $result->stdout);
        self::assertSame('err-line', $result->stderr);
    }

    public function testProcessTimeoutTerminatesTheProcess(): void
    {
        $startedAt = microtime(true);
        $result = ChromiumProcess::run([PHP_BINARY, '-r', 'sleep(10);'], 0.25);

        self::assertTrue($result->timedOut);
        self::assertNull($result->startError);
        self::assertLessThan(2.5, microtime(true) - $startedAt);
    }

    public function testProcessLaunchFailureReturnsStartError(): void
    {
        $result = ChromiumProcess::run(['/nonexistent/smolcms-chromium-binary'], 1.0);

        self::assertNotNull($result->startError);
        self::assertSame('', $result->stdout);
        self::assertSame('', $result->stderr);
        self::assertNull($result->exitCode);
    }

    public function testRunKeepsFastDumpDomPathAndIgnoresChromiumNoise(): void
    {
        $captured = [];
        $outcome = FrontendRunner::run(
            '/usr/bin/chromium-test',
            ROOT_DIR . '/tests/frontend/runner.html',
            'tagList',
            12.5,
            static function (array $command, float $timeout) use (&$captured): ChromiumProcessResult {
                $captured = ['command' => $command, 'timeout' => $timeout];
                return new ChromiumProcessResult(
                    self::completeOutput(self::PASSING_RESULTS),
                    "[1:1:1221/000000.000000:WARNING:ui/base/idle/idle_linux.cc:111] "
                    . "None of the known D-Bus ScreenSaver services could be used.\n"
                    . "[1:1:1221/000000.000000:ERROR:dbus/object_proxy.cc:572] "
                    . "Failed to call method: org.freedesktop.DBus.Properties.Get: "
                    . "object_path= /org/freedesktop/portal/desktop.\n",
                    0,
                );
            },
        );

        self::assertSame(12.5, $captured['timeout']);
        $command = $captured['command'];
        self::assertSame('/usr/bin/chromium-test', $command[0]);
        self::assertContains('--dump-dom', $command);
        self::assertContains('--enable-logging=stderr', $command);
        self::assertContains('--virtual-time-budget=120000', $command);
        self::assertStringStartsWith(
            'file://' . ROOT_DIR . '/tests/frontend/runner.html?module=tagList',
            $command[count($command) - 1],
        );
        self::assertNull($outcome['problem']);
        self::assertNotNull($outcome['results']);
        self::assertSame(1, $outcome['results']['total']);
        self::assertSame(FrontendRunner::emptyDiagnostics(), $outcome['diagnostics']);
    }

    public function testRunReportsMissingRunnerWithoutLaunchingChromium(): void
    {
        $called = false;
        $outcome = FrontendRunner::run(
            '/usr/bin/chromium-test',
            ROOT_DIR . '/tests/frontend/does-not-exist.html',
            processRunner: static function () use (&$called): ChromiumProcessResult {
                $called = true;
                return new ChromiumProcessResult('', '', 0);
            },
        );

        self::assertFalse($called);
        self::assertNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('The frontend runner is missing:', $outcome['problem']);
        self::assertStringContainsString('does-not-exist.html', $outcome['problem']);
    }

    public function testRunReportsStartErrorWithoutNoisyStderr(): void
    {
        $outcome = self::runWithResult(new ChromiumProcessResult(
            '',
            "[1:1:1221/000000.000000:ERROR:dbus/object_proxy.cc:572] Failed to call method: org.freedesktop.DBus.\n",
            null,
            startError: 'posix_spawn failed: No such file or directory',
        ));

        self::assertNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('Could not start Chromium: posix_spawn failed', $outcome['problem']);
        self::assertStringNotContainsString('dbus/object_proxy.cc', $outcome['problem']);
    }

    public function testRunReportsNonZeroExitWithActionableStderr(): void
    {
        $outcome = self::runWithResult(new ChromiumProcessResult(
            '',
            "[1:1:1221/000000.000000:ERROR:dbus/object_proxy.cc:572] Failed to call method: org.freedesktop.DBus.\n"
            . "[1:1:1221/000000.000000:FATAL:base/check.cc:42] Check failed: renderer-exploded\n",
            1,
        ));

        self::assertNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('Chromium exited with code 1 while running the frontend test runner.', $outcome['problem']);
        self::assertStringContainsString('Check failed: renderer-exploded', $outcome['problem']);
        self::assertStringContainsString('Chromium diagnostics:', $outcome['problem']);
        self::assertStringNotContainsString('dbus/object_proxy.cc', $outcome['problem']);
    }

    public function testRunReportsCrashSignal(): void
    {
        $outcome = self::runWithResult(new ChromiumProcessResult('', '', null, termSignal: 11));

        self::assertNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('Chromium crashed with signal 11', $outcome['problem']);
    }

    public function testRunReportsTimeout(): void
    {
        $outcome = self::runWithResult(
            new ChromiumProcessResult(
                '',
                "[1:1:1221/000000.000000:ERROR:dbus/object_proxy.cc:572] Failed to call method: org.freedesktop.DBus.\n",
                null,
                timedOut: true,
                termSignal: 15,
            ),
            timeout: 1.5,
        );

        self::assertNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('Chromium timed out after 1.5 seconds', $outcome['problem']);
        self::assertStringNotContainsString('dbus/object_proxy.cc', $outcome['problem']);
    }

    public function testRunReportsMissingFileLoadFailure(): void
    {
        $outcome = self::runWithResult(new ChromiumProcessResult(
            '',
            "[1:1:1221/000000.000000:ERROR:dbus/object_proxy.cc:572] Failed to call method: org.freedesktop.DBus.\n"
            . "[1:1:1221/000000.000000:ERROR:components/headless/command_handler/headless_command_handler.cc:403] "
            . "Page load failed: net::ERR_FILE_NOT_FOUND\n",
            0,
        ));

        self::assertNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('Chromium could not load the frontend test runner at file://', $outcome['problem']);
        self::assertStringContainsString('missing or unreadable file', $outcome['problem']);
        self::assertStringContainsString('Page load failed: net::ERR_FILE_NOT_FOUND', $outcome['problem']);
        self::assertStringNotContainsString('dbus/object_proxy.cc', $outcome['problem']);
    }

    public function testRunReportsEmptyOutputAndFiltersNoise(): void
    {
        $outcome = self::runWithResult(new ChromiumProcessResult(
            '',
            "[1:1:1221/000000.000000:ERROR:dbus/object_proxy.cc:572] Failed to call method: org.freedesktop.DBus.\n",
            0,
        ));

        self::assertNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('Chromium did not produce any output (exit code 0).', $outcome['problem']);
        self::assertStringNotContainsString('Chromium diagnostics:', $outcome['problem']);
    }

    public function testRunReportsUnreadableResultsWithUncaughtError(): void
    {
        $outcome = self::runWithResult(new ChromiumProcessResult(
            '<!DOCTYPE html><html><body>broken driver</body></html>',
            "[1:1:1221/000000.000000:INFO:CONSOLE:1] "
            . "\"Uncaught SyntaxError: unexpected token\", source: file://" . ROOT_DIR . "/tests/frontend/runner.html (1)\n",
            0,
        ));

        self::assertNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('no readable test-results JSON', $outcome['problem']);
        self::assertStringContainsString('Uncaught SyntaxError: unexpected token', $outcome['problem']);
        self::assertCount(1, $outcome['diagnostics']['uncaught']);
    }

    public function testRunReportsIncompleteRunnerWithFailuresAndDiagnostics(): void
    {
        $results = self::PASSING_RESULTS;
        $results['total'] = 1;
        $results['passed'] = 0;
        $results['failed'] = 1;
        $failure = ['module' => 'sample', 'name' => 'testBroken', 'message' => 'assertion failed'];
        $results['failures'] = [$failure];
        $results['modules']['sample']['passed'] = 0;
        $results['modules']['sample']['failed'] = 1;
        $results['modules']['sample']['failures'] = [$failure];
        $output = str_replace('data-complete="true"', 'data-complete="false"', self::completeOutput($results));

        $outcome = self::runWithResult(new ChromiumProcessResult(
            $output,
            "[1:1:1221/000000.000000:INFO:CONSOLE:3] "
            . "\"Uncaught Error: async-boom\", source: file://" . ROOT_DIR . "/tests/frontend/runner.html (3)\n",
            0,
        ));

        self::assertNotNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('did not finish (missing data-complete="true")', $outcome['problem']);
        self::assertStringContainsString('sample::testBroken: assertion failed', $outcome['problem']);
        self::assertStringContainsString('Uncaught Error: async-boom', $outcome['problem']);
    }

    public function testCompleteRunStillFailsOnUncaughtError(): void
    {
        $outcome = self::runWithResult(new ChromiumProcessResult(
            self::completeOutput(self::PASSING_RESULTS),
            "[1:1:1221/000000.000000:INFO:CONSOLE:3] "
            . "\"Uncaught Error: late-boom\", source: file://" . ROOT_DIR . "/tests/frontend/runner.html (3)\n",
            0,
        ));

        self::assertNotNull($outcome['results']);
        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('uncaught JavaScript errors', $outcome['problem']);
        self::assertStringContainsString('Uncaught Error: late-boom', $outcome['problem']);
    }

    public function testRunnerReportsConsoleErrorsAndUncaughtErrorsInChromium(): void
    {
        $binary = FrontendRunner::locateChromiumBinary();
        self::assertIsString($binary, 'The frontend test suite requires headless Chromium.');

        $directory = TestLogFiles::getRunDirectory() . '/runner-fixture-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $runner = file_get_contents(ROOT_DIR . '/tests/frontend/runner.html');
        self::assertIsString($runner);
        $runner = preg_replace('/\s*<script type="module" data-test-module="[^"]+">.*?<\/script>/s', '', $runner);
        self::assertIsString($runner);
        $runner = str_replace(
            "import {closeAllModals} from '../../public/js/modal.js';",
            sprintf("import {closeAllModals} from 'file://%s/public/js/modal.js';", ROOT_DIR),
            $runner,
        );
        $fixtureBlock = <<<'HTML'
    <script type="module" data-test-module="diagnosticFixture">
        import * as diagnosticFixtureTests from './diagnosticFixture.test.js';
        window.__frontendTestModules.push(['diagnosticFixture', diagnosticFixtureTests]);
    </script>

HTML;
        $runner = str_replace(
            "    <script type=\"module\">\n        import {closeAllModals}",
            $fixtureBlock . "    <script type=\"module\">\n        import {closeAllModals}",
            $runner,
        );
        self::assertStringContainsString('diagnosticFixture.test.js', $runner);
        self::assertNotFalse(file_put_contents($directory . '/runner.html', $runner));
        self::assertNotFalse(file_put_contents(
            $directory . '/diagnosticFixture.test.js',
            <<<'JS'
export async function testConsoleError() {
    console.error('fixture console error', 7);
}

export async function testAsyncError() {
    setTimeout(() => {
        throw new Error('fixture async boom');
    }, 0);
    await new Promise((resolve) => setTimeout(resolve, 25));
}
JS,
        ));

        $outcome = FrontendRunner::run($binary, $directory . '/runner.html', '', 30.0);

        self::assertNull($outcome['problem']);
        self::assertNotNull($outcome['results']);
        self::assertSame(2, $outcome['results']['total']);
        self::assertGreaterThanOrEqual(2, $outcome['results']['failed']);
        $messages = implode("\n", array_column($outcome['results']['failures'], 'message'));
        self::assertStringContainsString('fixture console error 7', $messages);
        self::assertStringContainsString('fixture async boom', $messages);
        $diagnostics = FrontendRunner::formatDiagnostics($outcome['diagnostics']);
        self::assertStringContainsString('fixture async boom', $diagnostics);
        self::assertStringContainsString('fixture console error 7', $diagnostics);
    }

    public function testRunManyExecutesProcessesConcurrentlyAndPreservesOrder(): void
    {
        $directory = TestLogFiles::getRunDirectory() . '/runmany-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $firstMarker = $directory . '/first';
        $secondMarker = $directory . '/second';
        $script = <<<'PHP'
file_put_contents($argv[1], 'ready');
$deadline = microtime(true) + 2.0;
while (!file_exists($argv[2]) && microtime(true) < $deadline) {
    usleep(5000);
}
if (!file_exists($argv[2])) {
    exit(3);
}
echo basename($argv[1]);
PHP;

        $results = ChromiumProcess::runMany([
            [PHP_BINARY, '-r', $script, $firstMarker, $secondMarker],
            [PHP_BINARY, '-r', $script, $secondMarker, $firstMarker],
        ], 5.0);

        self::assertCount(2, $results);
        foreach ($results as $result) {
            self::assertNull($result->startError);
            self::assertFalse($result->timedOut);
            self::assertSame(0, $result->exitCode);
        }
        self::assertSame(['first', 'second'], array_column($results, 'stdout'));
    }

    public function testRunManyIsolatesTimeoutsAndStartErrors(): void
    {
        $results = ChromiumProcess::runMany([
            [PHP_BINARY, '-r', 'usleep(5000000); echo "slow";'],
            ['/nonexistent/smolcms-chromium-binary'],
            [PHP_BINARY, '-r', 'echo "fast";'],
        ], 0.25);

        self::assertCount(3, $results);
        self::assertTrue($results[0]->timedOut);
        self::assertNull($results[0]->startError);
        self::assertNotNull($results[1]->startError);
        self::assertFalse($results[2]->timedOut);
        self::assertNull($results[2]->startError);
        self::assertSame(0, $results[2]->exitCode);
        self::assertSame('fast', $results[2]->stdout);
    }

    public function testRunShardedMergesResultsAndDiagnostics(): void
    {
        $firstResults = [
            'total' => 2,
            'passed' => 2,
            'failed' => 0,
            'failures' => [],
            'modules' => [
                'alpha' => ['total' => 1, 'passed' => 1, 'failed' => 0, 'failures' => []],
                'beta' => ['total' => 1, 'passed' => 1, 'failed' => 0, 'failures' => []],
            ],
        ];
        $failure = ['module' => 'gamma', 'name' => 'testBroken', 'message' => 'gamma failed'];
        $secondResults = [
            'total' => 1,
            'passed' => 0,
            'failed' => 1,
            'failures' => [$failure],
            'modules' => [
                'gamma' => ['total' => 1, 'passed' => 0, 'failed' => 1, 'failures' => [$failure]],
            ],
        ];
        $captured = [];
        $outcome = FrontendRunner::runSharded(
            '/usr/bin/chromium-test',
            ROOT_DIR . '/tests/frontend/runner.html',
            [['alpha', 'beta'], ['gamma']],
            12.5,
            static function (array $commands, float $timeout) use (&$captured, $firstResults, $secondResults): array {
                $captured = ['commands' => $commands, 'timeout' => $timeout];
                return [
                    new ChromiumProcessResult(self::completeOutput($firstResults), '', 0),
                    new ChromiumProcessResult(
                        self::completeOutput($secondResults),
                        "[1:1:1221/000000.000000:INFO:CONSOLE:1] \"gamma console\"\n",
                        0,
                    ),
                ];
            },
        );

        self::assertSame(12.5, $captured['timeout']);
        self::assertCount(2, $captured['commands']);
        self::assertStringContainsString(
            'runner.html?module=alpha%2Cbeta',
            $captured['commands'][0][count($captured['commands'][0]) - 1],
        );
        self::assertStringContainsString(
            'runner.html?module=gamma',
            $captured['commands'][1][count($captured['commands'][1]) - 1],
        );
        self::assertNull($outcome['problem']);
        self::assertNotNull($outcome['results']);
        self::assertSame(3, $outcome['results']['total']);
        self::assertSame(2, $outcome['results']['passed']);
        self::assertSame(1, $outcome['results']['failed']);
        self::assertSame([$failure], $outcome['results']['failures']);
        self::assertSame(1, $outcome['results']['modules']['gamma']['failed']);
        self::assertSame(1, $outcome['results']['modules']['alpha']['passed']);
        self::assertSame(1, $outcome['results']['modules']['beta']['passed']);
        self::assertSame(['"gamma console"'], $outcome['diagnostics']['console']);
    }

    public function testRunShardedPrefixesShardProblemsAndKeepsOtherResults(): void
    {
        $outcome = FrontendRunner::runSharded(
            '/usr/bin/chromium-test',
            ROOT_DIR . '/tests/frontend/runner.html',
            [['alpha', 'beta'], ['gamma']],
            5.0,
            static fn (array $commands, float $timeout): array => [
                new ChromiumProcessResult('', '', 0, startError: 'cannot start'),
                new ChromiumProcessResult(self::completeOutput(self::PASSING_RESULTS), '', 0),
            ],
        );

        self::assertNotNull($outcome['problem']);
        self::assertStringContainsString('Frontend module shard [alpha, beta]', $outcome['problem']);
        self::assertStringContainsString('Could not start Chromium: cannot start', $outcome['problem']);
        self::assertNotNull($outcome['results']);
        self::assertSame(1, $outcome['results']['total']);
        self::assertArrayHasKey('sample', $outcome['results']['modules']);
    }

    /** @return array{results: array<string, mixed>|null, problem: string|null, diagnostics: array{stderr:list<string>,uncaught:list<string>,console:list<string>}} */
    private static function runWithResult(ChromiumProcessResult $process, float $timeout = 5.0): array
    {
        return FrontendRunner::run(
            '/usr/bin/chromium-test',
            ROOT_DIR . '/tests/frontend/runner.html',
            timeout: $timeout,
            processRunner: static fn (array $command, float $commandTimeout): ChromiumProcessResult => $process,
        );
    }

    /** @param array<string, mixed> $results */
    private static function completeOutput(array $results): string
    {
        return sprintf(
            '<!DOCTYPE html><html><body><script id="test-results" type="application/json" '
            . 'data-complete="true">%s</script></body></html>',
            json_encode($results, JSON_THROW_ON_ERROR),
        );
    }
}
