<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use SmolCms\TestUtils\Chromium\CdpPage;
use SmolCms\TestUtils\Chromium\ChromiumBrowser;
use SmolCms\TestUtils\SimpleTestCase;

use function array_unique;
use function is_array;
use function is_dir;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;
use function str_starts_with;

/**
 * Browser performance and coverage budgets measured through the CDP helper on
 * a representative production board with an open task panel. The default
 * FrontendTest runner stays untouched and fast; these checks launch Chromium
 * separately with generous, documented thresholds (see docs/testing.adoc).
 */
final class FrontendPerformanceBudgetTest extends SimpleTestCase
{
    private const array CHROMIUM_ARGUMENTS = ['--window-size=1280,900'];
    private const string FIXTURE_FILE = ROOT_DIR . '/tests/frontend/fixtures/performanceBoard.html';
    private const float FIXTURE_TIMEOUT = 20.0;

    // Load baselines on Chromium 159: Nodes ~858, LayoutCount 8,
    // RecalcStyleCount 12, LayoutDuration ~0.04s, TaskDuration ~0.09s,
    // heap ~2 MiB. The budgets leave 2-25x headroom for scheduler variance.
    private const int MAX_LOAD_NODES = 1500;
    private const int MAX_LOAD_LAYOUT_COUNT = 20;
    private const int MAX_LOAD_RECALC_STYLE_COUNT = 40;
    private const float MAX_LOAD_LAYOUT_DURATION_SECONDS = 0.5;
    private const float MAX_LOAD_TASK_DURATION_SECONDS = 2.0;
    private const int MAX_LOAD_HEAP_BYTES = 16 * 1024 * 1024;

    // Panel close/reopen baseline: LayoutCount +4, RecalcStyleCount +9,
    // LayoutDuration +0.002s, TaskDuration +0.01s.
    private const int MAX_INTERACTION_LAYOUT_COUNT = 10;
    private const int MAX_INTERACTION_RECALC_STYLE_COUNT = 25;
    private const float MAX_INTERACTION_LAYOUT_DURATION_SECONDS = 0.25;
    private const float MAX_INTERACTION_TASK_DURATION_SECONDS = 0.5;

    // Board + open panel baselines: 172/615 matched CSS rules (~28%) and
    // 285/903 covered production JS functions (~32%).
    private const float MIN_CSS_RULE_COVERAGE = 0.20;
    private const float MIN_JS_FUNCTION_COVERAGE = 0.25;
    private const array REQUIRED_RENDER_SCRIPTS = [
        '/public/js/views/projectBoard.js',
        '/public/js/projects/board.js',
        '/public/js/projects/taskPanel.js',
        '/public/js/projects/taskPanel/runtime.js',
        '/public/js/projects/taskPanel/comments.js',
    ];
    private const array REQUIRED_RENDER_FUNCTIONS = [
        'createProjectBoardView',
        'createProjectBoard',
        'createTaskPanel',
        'loadTask',
        'renderTask',
    ];

    public function testRepresentativeBoardLoadStaysWithinRuntimeAndLayoutBudgets(): void
    {
        self::runWithBrowser(static function (ChromiumBrowser $browser): void {
            $page = $browser->defaultPage();
            $page->sendCommand('Performance.enable');
            self::awaitFixtureReady($page);

            $metrics = self::performanceMetrics($page);
            self::assertLessThanOrEqual(
                self::MAX_LOAD_NODES,
                self::metricValue($metrics, 'Nodes'),
                'The representative board load must keep its DOM node count bounded.',
            );
            self::assertLessThanOrEqual(
                self::MAX_LOAD_LAYOUT_COUNT,
                self::metricValue($metrics, 'LayoutCount'),
                'The representative board load must not trigger excessive layouts.',
            );
            self::assertLessThanOrEqual(
                self::MAX_LOAD_RECALC_STYLE_COUNT,
                self::metricValue($metrics, 'RecalcStyleCount'),
                'The representative board load must not trigger excessive style recalcs.',
            );
            self::assertLessThanOrEqual(
                self::MAX_LOAD_LAYOUT_DURATION_SECONDS,
                self::metricValue($metrics, 'LayoutDuration'),
                'The representative board load must keep total layout time within budget.',
            );
            self::assertLessThanOrEqual(
                self::MAX_LOAD_TASK_DURATION_SECONDS,
                self::metricValue($metrics, 'TaskDuration'),
                'The representative board load must keep main-thread task time within budget.',
            );
            self::assertLessThanOrEqual(
                self::MAX_LOAD_HEAP_BYTES,
                self::metricValue($metrics, 'JSHeapUsedSize'),
                'The representative board load must keep its JS heap usage within budget.',
            );
        });
    }

    public function testPanelToggleStaysWithinInteractionLayoutAndRuntimeBudgets(): void
    {
        self::runWithBrowser(static function (ChromiumBrowser $browser): void {
            $page = $browser->defaultPage();
            $page->sendCommand('Performance.enable');
            self::awaitFixtureReady($page);
            $before = self::performanceMetrics($page);

            $result = $page->evaluate(
                <<<'JS'
                (async () => {
                    const waitFor = (predicate, label) => new Promise((resolve, reject) => {
                        const deadline = performance.now() + 5000;
                        const poll = () => {
                            if (predicate()) {
                                resolve();
                            } else if (performance.now() >= deadline) {
                                reject(new Error(`Timed out waiting for ${label}`));
                            } else {
                                setTimeout(poll, 10);
                            }
                        };
                        poll();
                    });
                    document.querySelector('.project-task-close').click();
                    await waitFor(
                        () => document.querySelector('.project-task-panel') === null,
                        'task panel close',
                    );
                    document.querySelector('.project-board-card-button').click();
                    await waitFor(
                        () => document.querySelector('.project-task-panel') !== null
                            && document.querySelectorAll('.project-task-comments > li').length === 5,
                        'task panel reopen',
                    );
                    await new Promise(
                        (resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)),
                    );
                    return {
                        panels: document.querySelectorAll('.project-task-panel').length,
                        cards: document.querySelectorAll('.project-board-card').length,
                    };
                })()
                JS,
                timeout: 15.0,
            );
            self::assertIsArray($result);
            self::assertSame(1, $result['panels'] ?? null, 'Closing and reopening must leave one task panel.');
            self::assertSame(30, $result['cards'] ?? null, 'The board cards must survive the panel toggle.');

            $after = self::performanceMetrics($page);
            $layoutCountDelta = self::metricValue($after, 'LayoutCount')
                - self::metricValue($before, 'LayoutCount');
            $recalcStyleCountDelta = self::metricValue($after, 'RecalcStyleCount')
                - self::metricValue($before, 'RecalcStyleCount');
            $layoutDurationDelta = self::metricValue($after, 'LayoutDuration')
                - self::metricValue($before, 'LayoutDuration');
            $taskDurationDelta = self::metricValue($after, 'TaskDuration')
                - self::metricValue($before, 'TaskDuration');

            self::assertGreaterThan(0, $layoutCountDelta, 'The panel toggle must perform layout work.');
            self::assertLessThanOrEqual(
                self::MAX_INTERACTION_LAYOUT_COUNT,
                $layoutCountDelta,
                'Closing and reopening the task panel must not trigger excessive layouts.',
            );
            self::assertLessThanOrEqual(
                self::MAX_INTERACTION_RECALC_STYLE_COUNT,
                $recalcStyleCountDelta,
                'Closing and reopening the task panel must not trigger excessive style recalcs.',
            );
            self::assertLessThanOrEqual(
                self::MAX_INTERACTION_LAYOUT_DURATION_SECONDS,
                $layoutDurationDelta,
                'Closing and reopening the task panel must keep layout time within budget.',
            );
            self::assertLessThanOrEqual(
                self::MAX_INTERACTION_TASK_DURATION_SECONDS,
                $taskDurationDelta,
                'Closing and reopening the task panel must keep main-thread task time within budget.',
            );
        });
    }

    public function testRepresentativeBoardMeetsCssAndJavaScriptCoverageBudgets(): void
    {
        self::runWithBrowser(static function (ChromiumBrowser $browser): void {
            $page = $browser->defaultPage();
            $page->sendCommand('DOM.enable');
            $page->sendCommand('CSS.enable');
            $page->sendCommand('Profiler.enable');
            $browser->clearEvents();
            $page->sendCommand('CSS.startRuleUsageTracking');
            $page->sendCommand('Profiler.startPreciseCoverage', [
                'callCount' => true,
                'detailed' => true,
            ]);
            self::awaitFixtureReady($page);

            $ruleUsage = $page->sendCommand('CSS.stopRuleUsageTracking')['ruleUsage'] ?? null;
            $coverage = $page->sendCommand('Profiler.takePreciseCoverage')['result'] ?? null;
            $page->sendCommand('Profiler.stopPreciseCoverage');
            self::assertIsArray($ruleUsage);
            self::assertIsArray($coverage);

            $styleSheetUrls = self::styleSheetUrls($browser);
            $usedRules = 0;
            $usedRuleSheetIds = [];
            foreach ($ruleUsage as $rule) {
                self::assertIsArray($rule);
                if (($rule['used'] ?? false) !== true) {
                    continue;
                }
                $usedRules++;
                $styleSheetId = $rule['styleSheetId'] ?? null;
                self::assertIsString($styleSheetId);
                $usedRuleSheetIds[] = $styleSheetId;
            }
            self::assertGreaterThan(0, $usedRules, 'CSS coverage tracking must report used rules.');
            foreach (array_unique($usedRuleSheetIds) as $styleSheetId) {
                self::assertArrayHasKey(
                    $styleSheetId,
                    $styleSheetUrls,
                    'CSS coverage must only reference tracked stylesheets.',
                );
                self::assertStringContainsString(
                    '/public/css/',
                    $styleSheetUrls[$styleSheetId],
                    'CSS coverage must track production stylesheets.',
                );
            }

            self::assertContains(
                'file://' . ROOT_DIR . '/public/css/main.css',
                $styleSheetUrls,
                'CSS coverage must track main.css.',
            );
            self::assertContains(
                'file://' . ROOT_DIR . '/public/css/projects-board.css',
                $styleSheetUrls,
                'CSS coverage must track the board stylesheet.',
            );

            $totalStyleRules = $page->evaluate(<<<'JS'
                (() => {
                    const seen = new Set();
                    let styleRules = 0;
                    const walk = (rules) => {
                        for (const rule of rules) {
                            if (rule instanceof CSSStyleRule) {
                                styleRules++;
                            }
                            if (rule instanceof CSSImportRule) {
                                if (rule.styleSheet !== null && !seen.has(rule.styleSheet)) {
                                    seen.add(rule.styleSheet);
                                    walk(rule.styleSheet.cssRules);
                                }
                            } else if (rule.cssRules) {
                                walk(rule.cssRules);
                            }
                        }
                    };
                    for (const sheet of document.styleSheets) {
                        if (!seen.has(sheet)) {
                            seen.add(sheet);
                            walk(sheet.cssRules);
                        }
                    }
                    return styleRules;
                })()
                JS);
            self::assertIsInt($totalStyleRules);
            self::assertGreaterThan(0, $totalStyleRules, 'The fixture must parse production stylesheet rules.');
            self::assertLessThanOrEqual(
                $totalStyleRules,
                $usedRules,
                'Used CSS rules cannot exceed the parsed stylesheet rule count.',
            );
            $cssCoverage = $usedRules / $totalStyleRules;
            self::assertGreaterThanOrEqual(
                self::MIN_CSS_RULE_COVERAGE,
                $cssCoverage,
                sprintf(
                    'CSS rule coverage %.1f%% is below the %.0f%% budget (%d/%d used rules).',
                    $cssCoverage * 100,
                    self::MIN_CSS_RULE_COVERAGE * 100,
                    $usedRules,
                    $totalStyleRules,
                ),
            );

            $productionScripts = [];
            foreach ($coverage as $script) {
                self::assertIsArray($script);
                $url = $script['url'] ?? null;
                if (is_string($url) && str_starts_with($url, 'file://' . ROOT_DIR . '/public/js/')) {
                    $productionScripts[] = $script;
                }
            }
            self::assertNotEmpty($productionScripts, 'Profiler coverage must include production scripts.');

            $scriptUrls = [];
            $executedFunctions = [];
            $coveredFunctions = 0;
            $totalFunctions = 0;
            foreach ($productionScripts as $script) {
                $url = $script['url'];
                self::assertIsString($url);
                $scriptUrls[] = $url;
                $functions = $script['functions'] ?? null;
                self::assertIsArray($functions);
                $scriptExecuted = false;
                foreach ($functions as $function) {
                    self::assertIsArray($function);
                    $totalFunctions++;
                    $ranges = $function['ranges'] ?? null;
                    self::assertIsArray($ranges);
                    $executed = false;
                    foreach ($ranges as $range) {
                        self::assertIsArray($range);
                        $count = $range['count'] ?? 0;
                        if ((is_int($count) || is_float($count)) && $count > 0) {
                            $executed = true;
                            break;
                        }
                    }
                    if ($executed) {
                        $coveredFunctions++;
                        $scriptExecuted = true;
                        $functionName = $function['functionName'] ?? null;
                        if (is_string($functionName) && $functionName !== '') {
                            $executedFunctions[$functionName] = true;
                        }
                    }
                }
                self::assertTrue(
                    $scriptExecuted,
                    sprintf('Every loaded production script must execute at least its module body: %s', $url),
                );
            }

            foreach (self::REQUIRED_RENDER_SCRIPTS as $relativePath) {
                self::assertContains(
                    'file://' . ROOT_DIR . $relativePath,
                    $scriptUrls,
                    sprintf('Profiler coverage must include %s.', $relativePath),
                );
            }
            foreach (self::REQUIRED_RENDER_FUNCTIONS as $functionName) {
                self::assertArrayHasKey(
                    $functionName,
                    $executedFunctions,
                    sprintf('Profiler coverage must show %s() executed on the representative board load.', $functionName),
                );
            }

            self::assertGreaterThan(0, $totalFunctions, 'Profiler coverage must report production functions.');
            $jsCoverage = $coveredFunctions / $totalFunctions;
            self::assertGreaterThanOrEqual(
                self::MIN_JS_FUNCTION_COVERAGE,
                $jsCoverage,
                sprintf(
                    'Production JS function coverage %.1f%% is below the %.0f%% budget (%d/%d covered functions).',
                    $jsCoverage * 100,
                    self::MIN_JS_FUNCTION_COVERAGE * 100,
                    $coveredFunctions,
                    $totalFunctions,
                ),
            );
        });
    }

    /** @param callable(ChromiumBrowser): void $test */
    private static function runWithBrowser(callable $test): void
    {
        $browser = ChromiumBrowser::launch(self::CHROMIUM_ARGUMENTS);
        $profile = $browser->userDataDir();
        $pid = $browser->processId();
        try {
            $test($browser);
        } finally {
            $browser->close();
        }

        self::assertFalse($browser->isRunning());
        self::assertDirectoryDoesNotExist($profile);
        self::assertFalse(is_dir('/proc/' . $pid), 'The Chromium process must be gone after cleanup.');
    }

    private static function awaitFixtureReady(CdpPage $page): void
    {
        $page->navigate('file://' . self::FIXTURE_FILE, self::FIXTURE_TIMEOUT);
        $ready = $page->evaluate('window.__performanceHarnessReady', timeout: self::FIXTURE_TIMEOUT);
        self::assertIsArray($ready);
        self::assertSame(30, $ready['cards'] ?? null, 'The fixture must render all 30 board cards.');
        self::assertSame(5, $ready['comments'] ?? null, 'The fixture must render all 5 task comments.');
    }

    /** @return array<string, int|float> */
    private static function performanceMetrics(CdpPage $page): array
    {
        $rawMetrics = $page->sendCommand('Performance.getMetrics')['metrics'] ?? null;
        self::assertIsArray($rawMetrics);
        $metrics = [];
        foreach ($rawMetrics as $metric) {
            self::assertIsArray($metric);
            $name = $metric['name'] ?? null;
            $value = $metric['value'] ?? null;
            self::assertIsString($name);
            self::assertTrue(
                is_int($value) || is_float($value),
                sprintf('Performance metric %s must be numeric.', $name),
            );
            $metrics[$name] = $value;
        }
        return $metrics;
    }

    /** @param array<string, int|float> $metrics */
    private static function metricValue(array $metrics, string $name): int|float
    {
        self::assertArrayHasKey($name, $metrics, sprintf('Missing Performance metric %s.', $name));
        return $metrics[$name];
    }

    /** @return array<string, string> */
    private static function styleSheetUrls(ChromiumBrowser $browser): array
    {
        $styleSheets = [];
        foreach ($browser->takeEvents() as $event) {
            if (($event['method'] ?? null) !== 'CSS.styleSheetAdded') {
                continue;
            }
            $params = $event['params'] ?? null;
            self::assertIsArray($params);
            $header = $params['header'] ?? null;
            self::assertIsArray($header);
            $styleSheetId = $header['styleSheetId'] ?? null;
            $sourceUrl = $header['sourceURL'] ?? null;
            if (is_string($styleSheetId) && is_string($sourceUrl) && $sourceUrl !== '') {
                $styleSheets[$styleSheetId] = $sourceUrl;
            }
        }
        return $styleSheets;
    }
}
