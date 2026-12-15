<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use SmolCms\TestUtils\SimpleTestCase;

use function array_diff;
use function array_map;
use function array_unique;
use function array_values;
use function basename;
use function count;
use function file_get_contents;
use function glob;
use function implode;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function sort;
use function sprintf;

final class FrontendModuleRegistrationTest extends SimpleTestCase
{
    public function testRunnerImportsAndRegistersEveryTestModule(): void
    {
        $runnerPath = ROOT_DIR . '/tests/frontend/runner.html';
        self::assertFileExists($runnerPath);
        $runner = file_get_contents($runnerPath);
        self::assertIsString($runner);

        $directoryModules = self::discoverTestModules();
        self::assertNotEmpty($directoryModules, 'tests/frontend must contain at least one *.test.js module.');

        self::assertNotFalse(
            preg_match_all("/import \\* as \\w+ from ['\"]\\.\\/([^'\"]+)\\.test\\.js['\"];/", $runner, $importMatches),
            'runner.html test module imports could not be parsed.',
        );
        $importedModules = $importMatches[1];
        sort($importedModules);
        self::assertSame(
            count($importedModules),
            $importedModules |> array_unique(...) |> count(...),
            'runner.html imports at least one test module more than once.',
        );
        self::assertSame(
            $directoryModules,
            $importedModules,
            'runner.html imports must match tests/frontend/*.test.js.'
            . self::describeDiff($directoryModules, $importedModules),
        );

        self::assertNotFalse(
            preg_match_all(
                '/<script type="module" data-test-module="([^"]+)">(.*?)<\/script>/s',
                $runner,
                $blocks,
                PREG_SET_ORDER,
            ),
            'runner.html test module registrations could not be parsed.',
        );
        $registeredModules = [];
        foreach ($blocks as $block) {
            $name = $block[1];
            $body = $block[2];
            $quotedName = preg_quote($name, '/');
            self::assertSame(
                1,
                preg_match("/import \\* as \\w+ from ['\"]\\.\\/{$quotedName}\\.test\\.js['\"];/", $body),
                sprintf('The runner block for "%s" must import "./%s.test.js".', $name, $name),
            );
            self::assertStringContainsString(
                "window.__frontendTestModules.push(['{$name}',",
                $body,
                sprintf('The runner block for "%s" must register the module under its own name.', $name),
            );
            $registeredModules[] = $name;
        }
        sort($registeredModules);
        self::assertSame(
            $importedModules,
            $registeredModules,
            'Every module imported by runner.html must also be registered for execution.'
            . self::describeDiff($importedModules, $registeredModules),
        );
    }

    /** @return array<int, string> */
    private static function discoverTestModules(): array
    {
        $modules = (glob(ROOT_DIR . '/tests/frontend/*.test.js') ?: [])
            |> array_map(basename(?, '.test.js'), ?);
        sort($modules);
        return $modules;
    }

    /** @param array<int, string> $expected @param array<int, string> $actual */
    private static function describeDiff(array $expected, array $actual): string
    {
        $missing = $expected
            |> array_diff(?, $actual)
            |> array_values(...);
        $extra = $actual
            |> array_diff(?, $expected)
            |> array_values(...);
        $parts = [];
        if ($missing !== []) {
            $parts[] = 'missing from runner.html: ' . implode(', ', $missing);
        }
        if ($extra !== []) {
            $parts[] = 'extra in runner.html: ' . implode(', ', $extra);
        }
        return $parts === [] ? '' : ' (' . implode('; ', $parts) . ')';
    }
}
