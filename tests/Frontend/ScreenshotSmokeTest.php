<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use SmolCms\TestUtils\Chromium\CdpPage;
use SmolCms\TestUtils\Chromium\ChromiumBrowser;
use SmolCms\TestUtils\SimpleTestCase;

use function base64_decode;
use function count;
use function explode;
use function getenv;
use function getmypid;
use function glob;
use function imagecolorat;
use function imagecreatefromstring;
use function imagesx;
use function imagesy;
use function implode;
use function is_array;
use function is_dir;
use function is_int;
use function is_scalar;
use function is_string;
use function json_encode;
use function max;
use function rawurlencode;
use function round;
use function rtrim;
use function strlen;
use function substr;
use function trim;
use function unpack;

/**
 * CDP screenshot smoke checks for representative application views.
 *
 * This is deliberately a PHPUnit test rather than part of the fast
 * tests/frontend/runner.html module suite. It renders real views and CSS in a
 * fixture page against mocked API responses, then checks layout metrics and
 * non-blank PNG screenshots instead of comparing pixels.
 */
final class ScreenshotSmokeTest extends SimpleTestCase
{
    private const int VIEWPORT_WIDTH = 1280;
    private const int VIEWPORT_HEIGHT = 900;
    private const float VIEWPORT_SCALE = 1.0;

    private const string HOME_PROBE = <<<'JS'
(() => {
    const rect = (element) => {
        if (element === null) {
            return null;
        }
        const box = element.getBoundingClientRect();
        return {
            left: box.left,
            top: box.top,
            right: box.right,
            bottom: box.bottom,
            width: box.width,
            height: box.height,
        };
    };
    const header = document.querySelector('.site-header');
    const nav = document.querySelector('.site-header .top-nav');
    const layout = document.querySelector('.view-container > .home-layout');
    const grid = document.querySelector('.home-layout .grid');
    const tiles = [...document.querySelectorAll('.home-layout .grid a.tile')];
    const images = [...document.querySelectorAll('.home-layout .grid img.tile-image')];
    return {
        viewport: {width: innerWidth, height: innerHeight},
        devicePixelRatio,
        header: rect(header),
        nav: rect(nav),
        layout: rect(layout),
        grid: rect(grid),
        tileCount: tiles.length,
        pendingTileCount: tiles.filter((tile) => tile.classList.contains('tile-unapproved')).length,
        loadedImageCount: images.filter((image) => image.complete && image.naturalWidth > 0).length,
        tagNames: [...document.querySelectorAll('.home-layout .sidebar .tags-link')]
            .map((link) => link.textContent),
        activeNav: document.querySelector('.site-header .nav-link.active')?.textContent ?? null,
        headerHeight: getComputedStyle(document.documentElement)
            .getPropertyValue('--site-header-height')
            .trim(),
        gridColumns: grid === null ? '' : getComputedStyle(grid).gridTemplateColumns,
        documentWidth: document.documentElement.scrollWidth,
    };
})()
JS;

    private const string BOARD_PROBE = <<<'JS'
(() => {
    const rect = (element) => {
        if (element === null) {
            return null;
        }
        const box = element.getBoundingClientRect();
        return {
            left: box.left,
            top: box.top,
            right: box.right,
            bottom: box.bottom,
            width: box.width,
            height: box.height,
        };
    };
    const header = document.querySelector('.site-header');
    const page = document.querySelector('.view-container > .project-board-page');
    const layout = document.querySelector('.project-board-layout');
    const sidebar = document.querySelector('.projects-sidebar');
    const content = document.querySelector('.project-board-content');
    const columns = [...document.querySelectorAll('.project-board-column')];
    const columnsScroller = document.querySelector('.project-board-columns');
    return {
        viewport: {width: innerWidth, height: innerHeight},
        devicePixelRatio,
        header: rect(header),
        page: rect(page),
        layout: rect(layout),
        sidebar: rect(sidebar),
        content: rect(content),
        columnRects: columns.map(rect),
        columnTitles: [...document.querySelectorAll('.project-board-column-title')]
            .map((title) => title.textContent),
        cardCount: document.querySelectorAll('.project-board-card').length,
        cardTitles: [...document.querySelectorAll('.project-board-card-title')]
            .map((title) => title.textContent),
        sidebarProjects: [...document.querySelectorAll('.projects-sidebar-link')]
            .map((link) => link.textContent),
        activeProject: document.querySelector('.projects-sidebar-item--active .projects-sidebar-link')
            ?.textContent ?? null,
        columnsScrollWidth: columnsScroller?.scrollWidth ?? 0,
        columnsClientWidth: columnsScroller?.clientWidth ?? 0,
        documentWidth: document.documentElement.scrollWidth,
    };
})()
JS;

    private const string TASK_PROBE = <<<'JS'
(() => {
    const rect = (element) => {
        if (element === null) {
            return null;
        }
        const box = element.getBoundingClientRect();
        return {
            left: box.left,
            top: box.top,
            right: box.right,
            bottom: box.bottom,
            width: box.width,
            height: box.height,
        };
    };
    const header = document.querySelector('.site-header');
    const panel = document.querySelector('.project-task-panel');
    const layout = document.querySelector('.project-board-layout');
    const titleInput = panel?.querySelector('input[name="title"]') ?? null;
    const descriptionInput = panel?.querySelector('textarea[name="description"]') ?? null;
    const priorityInput = panel?.querySelector('input[name="priority"]') ?? null;
    const descriptionSurface = panel?.querySelector(
        '.project-task-description-field .wysiwyg-surface',
    ) ?? null;
    const comments = [...(panel?.querySelectorAll('.project-task-comment') ?? [])];
    const dependencyRows = [...(panel?.querySelectorAll(
        '.project-task-dependencies-table tbody tr',
    ) ?? [])];
    const membershipRows = [...(panel?.querySelectorAll('.project-task-memberships tbody tr') ?? [])];
    return {
        viewport: {width: innerWidth, height: innerHeight},
        devicePixelRatio,
        header: rect(header),
        layout: rect(layout),
        panel: rect(panel),
        panelOpen: layout?.classList.contains('project-board-layout--panel-open') ?? false,
        panelTitle: panel?.querySelector('.project-task-panel-title')?.textContent ?? null,
        titleValue: titleInput?.value ?? null,
        descriptionValue: descriptionInput?.value ?? null,
        priorityValue: priorityInput?.value ?? null,
        descriptionSurfaceText: descriptionSurface?.textContent ?? '',
        activeCardTitle: document.querySelector(
            '.project-board-card--active .project-board-card-title',
        )?.textContent ?? null,
        commentCount: comments.length,
        commentAuthors: [...(panel?.querySelectorAll('.project-task-comment-author') ?? [])]
            .map((author) => author.textContent),
        commentBodyTexts: [...(panel?.querySelectorAll('.project-task-comment-body') ?? [])]
            .map((body) => body.textContent),
        membershipCount: membershipRows.length,
        membershipText: membershipRows.map((row) => row.textContent).join(' | '),
        stateValue: panel?.querySelector('select.project-task-state-select')?.value ?? null,
        dependencyCount: dependencyRows.length,
        dependencyText: dependencyRows.map((row) => row.textContent).join(' | '),
        documentWidth: document.documentElement.scrollWidth,
    };
})()
JS;

    private const string EDITOR_PROBE = <<<'JS'
(() => {
    const rect = (element) => {
        if (element === null) {
            return null;
        }
        const box = element.getBoundingClientRect();
        return {
            left: box.left,
            top: box.top,
            right: box.right,
            bottom: box.bottom,
            width: box.width,
            height: box.height,
        };
    };
    const panel = document.querySelector('.project-task-panel');
    const section = document.querySelector('.project-task-description-section');
    const toolbar = section?.querySelector('.wysiwyg-toolbar') ?? null;
    const surface = section?.querySelector('.wysiwyg-surface') ?? null;
    const buttons = [...(section?.querySelectorAll('.wysiwyg-toolbar-button') ?? [])];
    return {
        viewport: {width: innerWidth, height: innerHeight},
        devicePixelRatio,
        panel: rect(panel),
        section: rect(section),
        toolbar: rect(toolbar),
        surface: rect(surface),
        panelScrollTop: panel?.scrollTop ?? 0,
        toolbarButtonCount: buttons.length,
        toolbarLabels: buttons.map((button) => button.getAttribute('aria-label')),
        headingCount: surface?.querySelectorAll('.wysiwyg-heading').length ?? 0,
        strongCount: surface?.querySelectorAll('strong').length ?? 0,
        emphasisCount: surface?.querySelectorAll('em').length ?? 0,
        listItemCount: surface?.querySelectorAll('li').length ?? 0,
        blockquoteCount: surface?.querySelectorAll('blockquote').length ?? 0,
        codeBlockCount: surface?.querySelectorAll('pre, .wysiwyg-code-block').length ?? 0,
        surfaceText: surface?.textContent ?? '',
        documentWidth: document.documentElement.scrollWidth,
    };
})()
JS;

    public function testKeyViewsRenderValidScreenshotsMatchingLayoutMetrics(): void
    {
        $home = getenv('HOME');
        self::assertIsString($home, 'HOME must be set to create the Chromium scratch profile.');
        self::assertNotSame('', $home, 'HOME must not be empty.');
        $profilePattern = rtrim($home, '/') . '/tmp/smolcms-chromium-' . getmypid() . '-*';
        $profilesBefore = glob($profilePattern) ?: [];

        $fixturePath = ROOT_DIR . '/tests/frontend/fixtures/screenshotSmoke.html';
        self::assertFileExists($fixturePath);

        $browser = ChromiumBrowser::launch();
        $profile = $browser->userDataDir();
        $pid = $browser->processId();
        try {
            foreach (self::viewDefinitions() as $view => $definition) {
                $page = $browser->createPage();
                try {
                    $page->sendCommand('Runtime.enable');
                    $page->sendCommand('Emulation.setDeviceMetricsOverride', [
                        'width' => self::VIEWPORT_WIDTH,
                        'height' => self::VIEWPORT_HEIGHT,
                        'deviceScaleFactor' => self::VIEWPORT_SCALE,
                        'mobile' => false,
                    ]);
                    $browser->clearEvents();

                    $url = 'file://' . $fixturePath . '?view=' . rawurlencode($view);
                    $page->navigate($url, 10.0);
                    $state = self::waitForReady($page, $view);
                    self::assertSame('ready', $state['status'] ?? null, $view . ': fixture status');
                    self::assertSame($view, $state['view'] ?? null, $view . ': fixture view');
                    self::assertSame([], $state['unexpectedRequests'] ?? null, $view . ': unexpected requests');
                    self::assertSame([], $state['errors'] ?? null, $view . ': fixture errors');
                    self::assertNotEmpty($state['requests'] ?? [], $view . ': fixture requests');
                    self::assertSame([], self::runtimeErrors($browser, $page, $view), $view . ': runtime errors');

                    $probe = $page->evaluate($definition['probe'], true, true, false, 10.0);
                    self::assertIsArray($probe, $view . ': probe result');
                    $definition['assert']($probe, $view);

                    $layout = self::readLayoutMetrics($page, $view);
                    $screenshot = self::capturePng($page, $view);
                    self::assertPngMatchesLayout($screenshot, $layout, $view);
                } finally {
                    $page->close();
                }
            }
        } finally {
            $browser->close();
        }

        self::assertFalse($browser->isRunning());
        self::assertDirectoryDoesNotExist($profile);
        self::assertFalse(is_dir('/proc/' . $pid));
        self::assertSame($profilesBefore, glob($profilePattern) ?: [], 'Chromium profiles must be cleaned up.');
    }

    /**
     * @return array<string, array{probe: string, assert: callable(array<string, mixed>, string): void}>
     */
    private static function viewDefinitions(): array
    {
        return [
            'home' => [
                'probe' => self::HOME_PROBE,
                'assert' => self::assertHomeProbe(...),
            ],
            'board' => [
                'probe' => self::BOARD_PROBE,
                'assert' => self::assertBoardProbe(...),
            ],
            'task' => [
                'probe' => self::TASK_PROBE,
                'assert' => self::assertTaskProbe(...),
            ],
            'editor' => [
                'probe' => self::EDITOR_PROBE,
                'assert' => self::assertEditorProbe(...),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function waitForReady(CdpPage $page, string $view): array
    {
        $state = $page->evaluate(<<<'JS'
new Promise((resolve, reject) => {
    const started = performance.now();
    const poll = () => {
        const state = window.__screenshotSmokeState;
        if (state?.status === 'ready') {
            resolve(state);
            return;
        }
        if (state?.status === 'error') {
            reject(new Error(state.error ?? 'Screenshot smoke fixture failed.'));
            return;
        }
        if (performance.now() - started > 8000) {
            reject(new Error('Timed out waiting for the screenshot smoke fixture.'));
            return;
        }
        setTimeout(poll, 20);
    };
    poll();
});
JS, true, true, false, 10.0);

        self::assertIsArray($state, $view . ': fixture state');
        return $state;
    }

    /** @return list<string> */
    private static function runtimeErrors(ChromiumBrowser $browser, CdpPage $page, string $view): array
    {
        $errors = [];
        foreach ($browser->takeEvents() as $event) {
            if (($event['sessionId'] ?? null) !== $page->sessionId()) {
                continue;
            }
            $method = $event['method'] ?? '';
            if ($method === 'Runtime.exceptionThrown') {
                $details = $event['params']['exceptionDetails'] ?? [];
                $errors[] = $view . ': uncaught exception: ' . self::describeException($details);
            }
            if ($method === 'Runtime.consoleAPICalled' && ($event['params']['type'] ?? null) === 'error') {
                $args = $event['params']['args'] ?? [];
                $parts = [];
                if (is_array($args)) {
                    foreach ($args as $arg) {
                        if (!is_array($arg)) {
                            continue;
                        }
                        $parts[] = is_scalar($arg['value'] ?? null)
                            ? (string) $arg['value']
                            : (string) json_encode($arg);
                    }
                }
                $errors[] = $view . ': console.error: ' . implode(' ', $parts);
            }
        }
        return $errors;
    }

    private static function describeException(mixed $details): string
    {
        if (!is_array($details)) {
            return 'unknown error';
        }
        $exception = $details['exception'] ?? null;
        if (is_array($exception) && is_string($exception['description'] ?? null)) {
            return $exception['description'];
        }
        if (is_string($details['text'] ?? null)) {
            return $details['text'];
        }
        return 'unknown error';
    }

    /**
     * @param array<string, mixed> $probe
     */
    private static function assertHomeProbe(array $probe, string $view): void
    {
        self::assertViewportProbe($probe, $view);
        $header = self::requireRect($probe['header'] ?? null, $view . ' header');
        $nav = self::requireRect($probe['nav'] ?? null, $view . ' navigation');
        $layout = self::requireRect($probe['layout'] ?? null, $view . ' home layout');
        $grid = self::requireRect($probe['grid'] ?? null, $view . ' image grid');
        self::assertGreaterThan(40, $header['height'], $view . ': shell header height');
        self::assertSame(0, $header['left'], $view . ': shell header starts at viewport left');
        self::assertSame(self::VIEWPORT_WIDTH, $header['right'], $view . ': shell header spans viewport');
        self::assertGreaterThan(1000, $nav['width'], $view . ': navigation width');
        self::assertGreaterThan(800, $layout['width'], $view . ': home layout width');
        self::assertGreaterThan(300, $layout['height'], $view . ': home layout height');
        self::assertGreaterThanOrEqual($header['bottom'] - 1, $layout['top'], $view . ': layout below header');
        self::assertLessThanOrEqual(self::VIEWPORT_WIDTH, $layout['right'], $view . ': layout right edge');
        self::assertGreaterThan(300, $grid['width'], $view . ': grid width');
        self::assertSame(8, $probe['tileCount'] ?? null, $view . ': tile count');
        self::assertSame(1, $probe['pendingTileCount'] ?? null, $view . ': pending-review tile class');
        self::assertSame(8, $probe['loadedImageCount'] ?? null, $view . ': loaded thumbnails');
        $tagNames = $probe['tagNames'] ?? null;
        self::assertIsArray($tagNames, $view . ': tag names');
        self::assertContains('nature', $tagNames, $view . ': tag list');
        self::assertContains('landscape', $tagNames, $view . ': tag list');
        self::assertCount(5, $tagNames, $view . ': tag count');
        self::assertSame('Home', $probe['activeNav'] ?? null, $view . ': active navigation item');
        $headerHeight = $probe['headerHeight'] ?? null;
        self::assertIsString($headerHeight, $view . ': header height CSS variable');
        self::assertNotSame('', $headerHeight, $view . ': header height CSS variable');
        $columns = $probe['gridColumns'] ?? null;
        self::assertIsString($columns, $view . ': grid column template');
        self::assertGreaterThanOrEqual(3, count(explode(' ', trim($columns))), $view . ': grid columns');
        self::assertLessThanOrEqual(self::VIEWPORT_WIDTH, $probe['documentWidth'] ?? null, $view . ': document width');
    }

    /**
     * @param array<string, mixed> $probe
     */
    private static function assertBoardProbe(array $probe, string $view): void
    {
        self::assertViewportProbe($probe, $view);
        $header = self::requireRect($probe['header'] ?? null, $view . ' header');
        $page = self::requireRect($probe['page'] ?? null, $view . ' page');
        $layout = self::requireRect($probe['layout'] ?? null, $view . ' board layout');
        $sidebar = self::requireRect($probe['sidebar'] ?? null, $view . ' projects sidebar');
        $content = self::requireRect($probe['content'] ?? null, $view . ' board content');
        self::assertGreaterThan(1200, $page['width'], $view . ': project board page width');
        self::assertGreaterThan(1200, $layout['width'], $view . ': project board layout width');
        self::assertGreaterThan(150, $sidebar['width'], $view . ': sidebar width');
        self::assertGreaterThan($header['bottom'] - 1, $sidebar['top'], $view . ': sidebar below header');
        self::assertLessThanOrEqual($content['left'] + 1, $sidebar['right'], $view . ': board beside sidebar');
        self::assertGreaterThan(700, $content['width'], $view . ': board content width');
        self::assertSame(
            ['Refinement', 'TODO', 'WIP', 'Done'],
            $probe['columnTitles'] ?? null,
            $view . ': board column titles',
        );
        self::assertSame(7, $probe['cardCount'] ?? null, $view . ': board card count');
        $cardTitles = $probe['cardTitles'] ?? null;
        self::assertIsArray($cardTitles, $view . ': board card titles');
        self::assertContains('Polish task panel screenshots', $cardTitles, $view . ': board card content');
        self::assertContains('Write screenshot assertions', $cardTitles, $view . ': board card content');
        self::assertSame(
            ['Alpha', 'Beta', 'Gamma'],
            $probe['sidebarProjects'] ?? null,
            $view . ': sidebar projects',
        );
        self::assertSame('Alpha', $probe['activeProject'] ?? null, $view . ': active project');
        $columnRects = $probe['columnRects'] ?? null;
        self::assertIsArray($columnRects, $view . ': column rects');
        self::assertCount(4, $columnRects, $view . ': column rect count');
        $firstColumn = self::requireRect($columnRects[0] ?? null, $view . ' first board column');
        self::assertGreaterThan(200, $firstColumn['width'], $view . ': first column width');
        self::assertGreaterThan(150, $firstColumn['height'], $view . ': first column height');
        self::assertGreaterThanOrEqual($content['left'] - 1, $firstColumn['left'], $view . ': first column left edge');
        self::assertLessThanOrEqual($content['right'] + 1, $firstColumn['right'], $view . ': first column right edge');
        self::assertGreaterThan(0, $probe['columnsScrollWidth'] ?? 0, $view . ': columns scroll width');
        self::assertGreaterThan(0, $probe['columnsClientWidth'] ?? 0, $view . ': columns client width');
        self::assertLessThanOrEqual(self::VIEWPORT_WIDTH, $probe['documentWidth'] ?? null, $view . ': document width');
    }

    /**
     * @param array<string, mixed> $probe
     */
    private static function assertTaskProbe(array $probe, string $view): void
    {
        self::assertViewportProbe($probe, $view);
        $header = self::requireRect($probe['header'] ?? null, $view . ' header');
        $layout = self::requireRect($probe['layout'] ?? null, $view . ' board layout');
        $panel = self::requireRect($probe['panel'] ?? null, $view . ' task panel');
        self::assertTrue($probe['panelOpen'] ?? false, $view . ': panel-open layout class');
        self::assertGreaterThan(1200, $layout['width'], $view . ': layout width');
        self::assertGreaterThanOrEqual(430, $panel['width'], $view . ': task panel width');
        self::assertGreaterThan(400, $panel['height'], $view . ': task panel height');
        self::assertGreaterThan($header['bottom'] - 1, $panel['top'], $view . ': panel below header');
        self::assertLessThanOrEqual(self::VIEWPORT_WIDTH, $panel['right'], $view . ': panel right edge');
        self::assertSame('Task ALP-101', $probe['panelTitle'] ?? null, $view . ': panel title');
        self::assertSame(
            'Polish task panel screenshots',
            $probe['titleValue'] ?? null,
            $view . ': task title field',
        );
        $description = $probe['descriptionValue'] ?? null;
        self::assertIsString($description, $view . ': description source');
        self::assertStringContainsString('## Release checklist', $description, $view . ': description markdown');
        self::assertSame('3', $probe['priorityValue'] ?? null, $view . ': priority field');
        self::assertSame(
            'Polish task panel screenshots',
            $probe['activeCardTitle'] ?? null,
            $view . ': active board card',
        );
        self::assertSame(2, $probe['commentCount'] ?? null, $view . ': comment count');
        $authors = $probe['commentAuthors'] ?? null;
        self::assertIsArray($authors, $view . ': comment authors');
        self::assertSame(['Alice Reviewer', 'Bob Maintainer'], $authors, $view . ': comment authors');
        $commentBodies = $probe['commentBodyTexts'] ?? null;
        self::assertIsArray($commentBodies, $view . ': comment bodies');
        self::assertStringContainsString('Verified', (string) ($commentBodies[0] ?? ''), $view . ': first comment body');
        self::assertStringContainsString('Decision recorded', (string) ($commentBodies[1] ?? ''), $view . ': second comment body');
        self::assertSame(1, $probe['membershipCount'] ?? null, $view . ': membership count');
        self::assertStringContainsString('Alpha', (string) ($probe['membershipText'] ?? ''), $view . ': membership project');
        self::assertStringContainsString('ALP-101', (string) ($probe['membershipText'] ?? ''), $view . ': membership id');
        self::assertSame('12', $probe['stateValue'] ?? null, $view . ': membership state');
        self::assertSame(1, $probe['dependencyCount'] ?? null, $view . ': dependency count');
        self::assertStringContainsString(
            'Write screenshot assertions',
            (string) ($probe['dependencyText'] ?? ''),
            $view . ': dependency title',
        );
        self::assertStringContainsString(
            'Release checklist',
            (string) ($probe['descriptionSurfaceText'] ?? ''),
            $view . ': rendered description',
        );
        self::assertLessThanOrEqual(self::VIEWPORT_WIDTH, $probe['documentWidth'] ?? null, $view . ': document width');
    }

    /**
     * @param array<string, mixed> $probe
     */
    private static function assertEditorProbe(array $probe, string $view): void
    {
        self::assertViewportProbe($probe, $view);
        $panel = self::requireRect($probe['panel'] ?? null, $view . ' task panel');
        $section = self::requireRect($probe['section'] ?? null, $view . ' description section');
        $toolbar = self::requireRect($probe['toolbar'] ?? null, $view . ' formatting toolbar');
        $surface = self::requireRect($probe['surface'] ?? null, $view . ' editor surface');
        self::assertGreaterThan(0, $probe['panelScrollTop'] ?? 0, $view . ': panel scrolled to editor');
        self::assertGreaterThan(80, $surface['height'], $view . ': editor surface height');
        self::assertGreaterThan(250, $surface['width'], $view . ': editor surface width');
        self::assertGreaterThan(0, $toolbar['height'], $view . ': toolbar height');
        self::assertGreaterThan(0, $toolbar['width'], $view . ': toolbar width');
        self::assertGreaterThanOrEqual($panel['left'] - 1, $toolbar['left'], $view . ': toolbar left edge');
        self::assertLessThanOrEqual($panel['right'] + 1, $toolbar['right'], $view . ': toolbar right edge');
        self::assertGreaterThanOrEqual($panel['top'] - 1, $toolbar['top'], $view . ': toolbar top edge');
        self::assertLessThanOrEqual($surface['top'] + 1, $toolbar['bottom'], $view . ': toolbar above surface');
        self::assertGreaterThanOrEqual($section['top'] - 1, $surface['top'], $view . ': surface below section heading');
        self::assertLessThan($panel['bottom'], $surface['top'], $view . ': surface visible in panel');
        self::assertGreaterThanOrEqual(8, $probe['toolbarButtonCount'] ?? 0, $view . ': toolbar buttons');
        $labels = $probe['toolbarLabels'] ?? null;
        self::assertIsArray($labels, $view . ': toolbar labels');
        foreach (['Bold', 'Italic', 'Heading', 'Code block', 'Bulleted list'] as $label) {
            self::assertContains($label, $labels, $view . ': toolbar label ' . $label);
        }
        self::assertGreaterThanOrEqual(1, $probe['headingCount'] ?? 0, $view . ': rendered heading');
        self::assertGreaterThanOrEqual(1, $probe['strongCount'] ?? 0, $view . ': rendered bold text');
        self::assertGreaterThanOrEqual(1, $probe['emphasisCount'] ?? 0, $view . ': rendered italic text');
        self::assertGreaterThanOrEqual(3, $probe['listItemCount'] ?? 0, $view . ': rendered list items');
        self::assertGreaterThanOrEqual(1, $probe['blockquoteCount'] ?? 0, $view . ': rendered block quote');
        self::assertGreaterThanOrEqual(1, $probe['codeBlockCount'] ?? 0, $view . ': rendered code block');
        $text = (string) ($probe['surfaceText'] ?? '');
        foreach (['Release checklist', 'Board cards', 'Editor toolbar', 'Keep the smoke checks fast.', 'const ready = true;'] as $needle) {
            self::assertStringContainsString($needle, $text, $view . ': rendered editor content');
        }
        self::assertLessThanOrEqual(self::VIEWPORT_WIDTH, $probe['documentWidth'] ?? null, $view . ': document width');
    }

    /** @param array<string, mixed> $probe */
    private static function assertViewportProbe(array $probe, string $view): void
    {
        $viewport = $probe['viewport'] ?? null;
        self::assertIsArray($viewport, $view . ': viewport');
        self::assertSame(self::VIEWPORT_WIDTH, $viewport['width'] ?? null, $view . ': viewport width');
        self::assertSame(self::VIEWPORT_HEIGHT, $viewport['height'] ?? null, $view . ': viewport height');
        self::assertSame(
            self::VIEWPORT_SCALE,
            (float) ($probe['devicePixelRatio'] ?? 0.0),
            $view . ': pixel ratio',
        );
    }

    /** @return array{left: float, top: float, right: float, bottom: float, width: float, height: float} */
    private static function requireRect(mixed $rect, string $label): array
    {
        self::assertIsArray($rect, $label . ' rect');
        foreach (['left', 'top', 'right', 'bottom', 'width', 'height'] as $key) {
            self::assertArrayHasKey($key, $rect, $label . ' rect key ' . $key);
            self::assertIsNumeric($rect[$key], $label . ' rect value ' . $key);
        }
        return $rect;
    }

    /** @return array{cssViewport: array<string, mixed>, window: array<string, mixed>} */
    private static function readLayoutMetrics(CdpPage $page, string $view): array
    {
        $layout = $page->sendCommand('Page.getLayoutMetrics', [], 10.0);
        $cssViewport = $layout['cssVisualViewport'] ?? null;
        self::assertIsArray($cssViewport, $view . ': Page.getLayoutMetrics cssVisualViewport');
        self::assertSame(self::VIEWPORT_WIDTH, (int) round((float) ($cssViewport['clientWidth'] ?? 0)), $view . ': layout viewport width');
        self::assertSame(self::VIEWPORT_HEIGHT, (int) round((float) ($cssViewport['clientHeight'] ?? 0)), $view . ': layout viewport height');
        $cssLayoutViewport = $layout['cssLayoutViewport'] ?? null;
        self::assertIsArray($cssLayoutViewport, $view . ': Page.getLayoutMetrics cssLayoutViewport');
        self::assertSame(self::VIEWPORT_WIDTH, (int) round((float) ($cssLayoutViewport['clientWidth'] ?? 0)), $view . ': layout viewport width');
        self::assertSame(self::VIEWPORT_HEIGHT, (int) round((float) ($cssLayoutViewport['clientHeight'] ?? 0)), $view . ': layout viewport height');

        $window = $page->evaluate(
            '({width: window.innerWidth, height: window.innerHeight, devicePixelRatio: window.devicePixelRatio})',
            true,
            true,
            false,
            10.0,
        );
        self::assertIsArray($window, $view . ': window metrics');
        self::assertSame(self::VIEWPORT_WIDTH, $window['width'] ?? null, $view . ': window width');
        self::assertSame(self::VIEWPORT_HEIGHT, $window['height'] ?? null, $view . ': window height');
        self::assertSame(
            self::VIEWPORT_SCALE,
            (float) ($window['devicePixelRatio'] ?? 0.0),
            $view . ': device pixel ratio',
        );

        return ['cssViewport' => $cssViewport, 'window' => $window];
    }

    private static function capturePng(CdpPage $page, string $view): string
    {
        $result = $page->sendCommand('Page.captureScreenshot', [
            'format' => 'png',
            'fromSurface' => true,
        ], 10.0);
        $encoded = $result['data'] ?? null;
        self::assertIsString($encoded, $view . ': Page.captureScreenshot data');
        self::assertNotSame('', $encoded, $view . ': screenshot data');
        $bytes = base64_decode($encoded, true);
        self::assertIsString($bytes, $view . ': screenshot base64');
        self::assertGreaterThan(1024, strlen($bytes), $view . ': screenshot size');
        return $bytes;
    }

    /**
     * @param array{cssViewport: array<string, mixed>, window: array<string, mixed>} $layout
     */
    private static function assertPngMatchesLayout(string $bytes, array $layout, string $view): void
    {
        self::assertSame("\x89PNG\r\n\x1a\n", substr($bytes, 0, 8), $view . ': PNG signature');
        self::assertSame('IHDR', substr($bytes, 12, 4), $view . ': PNG IHDR chunk');
        $header = unpack('Nwidth/Nheight', substr($bytes, 16, 8));
        self::assertIsArray($header, $view . ': PNG IHDR dimensions');
        $dpr = (float) ($layout['window']['devicePixelRatio'] ?? 1.0);
        $expectedWidth = (int) round((float) $layout['cssViewport']['clientWidth'] * $dpr);
        $expectedHeight = (int) round((float) $layout['cssViewport']['clientHeight'] * $dpr);
        self::assertSame($expectedWidth, $header['width'] ?? null, $view . ': PNG width matches layout metrics');
        self::assertSame($expectedHeight, $header['height'] ?? null, $view . ': PNG height matches layout metrics');

        $image = imagecreatefromstring($bytes);
        self::assertNotFalse($image, $view . ': PNG must decode with GD');
        self::assertSame($expectedWidth, imagesx($image), $view . ': decoded PNG width');
        self::assertSame($expectedHeight, imagesy($image), $view . ': decoded PNG height');

        $colors = [];
        $samples = 0;
        for ($y = 6; $y < $expectedHeight; $y += 16) {
            for ($x = 6; $x < $expectedWidth; $x += 16) {
                $color = imagecolorat($image, $x, $y);
                if (!is_int($color)) {
                    self::fail($view . ': imagecolorat returned a non-integer color.');
                }
                $colors[$color] = ($colors[$color] ?? 0) + 1;
                $samples++;
            }
        }
        unset($image);

        self::assertGreaterThan(0, $samples, $view . ': sampled pixels');
        self::assertGreaterThanOrEqual(8, count($colors), $view . ': rendered screenshot color variety');
        $dominantShare = max($colors) / $samples;
        self::assertLessThan(0.96, $dominantShare, $view . ': screenshot must not be a single blank color');
    }
}
