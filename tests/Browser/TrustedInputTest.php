<?php

declare(strict_types=1);

namespace SmolCms\Test\Browser;

use InvalidArgumentException;
use RuntimeException;
use SmolCms\TestUtils\Chromium\CdpPage;
use SmolCms\TestUtils\Chromium\ChromiumBrowser;
use SmolCms\TestUtils\Chromium\SharedChromiumBrowserTrait;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\SimpleTestCase;

use function array_column;
use function bin2hex;
use function ctype_alpha;
use function ctype_digit;
use function file_put_contents;
use function getenv;
use function getmypid;
use function implode;
use function in_array;
use function is_dir;
use function json_encode;
use function microtime;
use function mkdir;
use function ord;
use function random_bytes;
use function rtrim;
use function sprintf;
use function str_repeat;
use function str_split;
use function strtoupper;
use function usleep;

/**
 * Targeted trusted-input coverage through the CDP helper.
 *
 * The fast runner.html suite remains the default frontend test path; these
 * tests load the same public modules and CSS in a local fixture page and send
 * real Chromium input events for paths synthetic DOM events cannot exercise.
 */
final class TrustedInputTest extends SimpleTestCase
{
    use SharedChromiumBrowserTrait;

    private const string FIXTURE_PATH = '/tests/frontend/fixtures/trustedInput.html';

    public function testWysiwygTrustedTypingSelectionAndClipboard(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);

            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    const control = document.createElement('textarea');
    modules.fixture.append(control);
    const editor = modules.attachWysiwygEditor(control);
    window.__typedEditor = {control, editor, events: []};
    for (const type of ['keydown', 'beforeinput', 'input']) {
        editor.surface.addEventListener(type, (event) => {
            window.__typedEditor.events.push({
                type,
                trusted: event.isTrusted,
                key: event.key ?? null,
                inputType: event.inputType ?? null,
            });
        });
    }
})();
JS);

            $center = self::elementCenter($page, 'window.__typedEditor.editor.surface');
            self::clickAt($page, $center['x'], $center['y']);
            self::assertTrue(
                $page->evaluate('document.activeElement === window.__typedEditor.editor.surface'),
                'A trusted click must focus the WYSIWYG surface.',
            );

            self::typeText($page, '**bold** plain');
            $typed = $page->evaluate(<<<'JS'
({
    value: window.__typedEditor.control.value,
    text: window.__typedEditor.editor.surface.textContent,
    strong: window.__typedEditor.editor.surface.querySelector('strong')?.textContent ?? null,
    events: window.__typedEditor.events,
})
JS);
            self::assertIsArray($typed);
            self::assertSame('**bold** plain', $typed['value']);
            self::assertSame('bold plain', $typed['text']);
            self::assertSame('bold', $typed['strong']);
            $eventTypes = self::trustedEventTypes($typed['events'], 'WYSIWYG typing');
            self::assertContains('keydown', $eventTypes);
            self::assertContains('beforeinput', $eventTypes);
            // Model transactions cancel the trusted beforeinput so native
            // surface input does not run; the control receives the synced
            // raw value instead.

            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    const createEditor = (value) => {
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        return {control, editor: modules.attachWysiwygEditor(control)};
    };
    window.__clipboard = {
        source: createEditor('alpha beta'),
        target: createEditor('start '),
        markdown: createEditor(''),
        pastes: [],
        modifierKeys: [],
    };
    document.addEventListener('keydown', (event) => {
        if (event.ctrlKey && ['a', 'c', 'v'].includes(event.key)) {
            window.__clipboard.modifierKeys.push({key: event.key, trusted: event.isTrusted});
        }
    }, true);
    document.addEventListener('paste', (event) => {
        window.__clipboard.pastes.push({
            trusted: event.isTrusted,
            text: event.clipboardData?.getData('text/plain') ?? null,
        });
    }, true);
})();
JS);

            $sourceCenter = self::elementCenter($page, 'window.__clipboard.source.editor.surface');
            self::clickAt($page, $sourceCenter['x'], $sourceCenter['y']);
            self::assertTrue(
                $page->evaluate('document.activeElement === window.__clipboard.source.editor.surface'),
            );
            self::pressKey($page, 'a', 'KeyA', 65, 2, null, ['selectAll']);
            self::assertSame('alpha beta', $page->evaluate('window.getSelection().toString()'));
            self::pressKey($page, 'c', 'KeyC', 67, 2, null, ['copy']);
            self::assertSame('alpha beta', $page->evaluate('navigator.clipboard.readText()'));

            $targetCenter = self::elementCenter($page, 'window.__clipboard.target.editor.surface');
            self::clickAt($page, $targetCenter['x'], $targetCenter['y']);
            self::pressKey($page, 'End', 'End', 35);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::assertSame(
                'start alpha beta',
                $page->evaluate('window.__clipboard.target.control.value'),
                'Ctrl+V must paste the real copied clipboard text into the editor.',
            );
            self::assertSame(
                'start alpha beta',
                $page->evaluate(
                    'window.__clipboard.target.editor.surface.textContent',
                ),
            );

            $page->evaluate('navigator.clipboard.writeText("**pasted** text")');
            $markdownCenter = self::elementCenter($page, 'window.__clipboard.markdown.editor.surface');
            self::clickAt($page, $markdownCenter['x'], $markdownCenter['y']);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            $markdownPaste = $page->evaluate(<<<'JS'
({
    value: window.__clipboard.markdown.control.value,
    strong: window.__clipboard.markdown.editor.surface.querySelector('strong')?.textContent ?? null,
    pastes: window.__clipboard.pastes,
    modifierKeys: window.__clipboard.modifierKeys,
})
JS);
            self::assertIsArray($markdownPaste);
            self::assertSame('**pasted** text', $markdownPaste['value']);
            self::assertSame('pasted', $markdownPaste['strong']);
            self::assertSame(
                [
                    ['trusted' => true, 'text' => 'alpha beta'],
                    ['trusted' => true, 'text' => '**pasted** text'],
                ],
                $markdownPaste['pastes'],
                'Clipboard paste events must be trusted and carry the real clipboard text.',
            );
            $modifierKeys = $markdownPaste['modifierKeys'];
            self::assertIsArray($modifierKeys);
            self::assertSame(['a', 'c', 'v', 'v'], array_column($modifierKeys, 'key'));
            foreach ($modifierKeys as $modifierKey) {
                self::assertTrue($modifierKey['trusted'], 'Ctrl keyboard shortcuts must be trusted.');
            }
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedEscapeListHeadingAndEnter(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__mountWysiwyg = (value) => {
        window.__editor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__editor = editor;
        window.__control = control;
        window.__events = [];
        for (const type of ['keydown', 'beforeinput', 'input']) {
            editor.surface.addEventListener(type, (event) => {
                window.__events.push({
                    type,
                    trusted: event.isTrusted,
                    key: event.key ?? null,
                    inputType: event.inputType ?? null,
                });
            });
        }
        return true;
    };
})();
JS);

            $page->evaluate('window.__mountWysiwyg("**bold** _italic_")');
            $bold = self::rangeCenter($page, 'window.__editor.surface.querySelector("strong")');
            self::clickAt($page, $bold['x'], $bold['y'], 1);
            self::clickAt($page, $bold['x'], $bold['y'], 2);
            $selected = $page->evaluate(<<<'JS'
({
    selection: window.getSelection().toString(),
    active: document.activeElement === window.__editor.surface,
    pressed: window.__editor.element.querySelector('[data-wysiwyg-command="bold"]').getAttribute('aria-pressed'),
})
JS);
            self::assertIsArray($selected);
            self::assertSame('bold', $selected['selection']);
            self::assertTrue($selected['active']);
            self::assertSame('true', $selected['pressed']);

            self::pressKey($page, 'Escape', 'Escape', 27);
            $afterEscape = $page->evaluate(<<<'JS'
({
    selection: window.getSelection().toString(),
    value: window.__control.value,
    pressed: window.__editor.element.querySelector('[data-wysiwyg-command="bold"]').getAttribute('aria-pressed'),
    events: window.__events,
})
JS);
            self::assertIsArray($afterEscape);
            self::assertSame('bold', $afterEscape['selection']);
            self::assertSame('**bold** _italic_', $afterEscape['value']);
            self::assertSame('false', $afterEscape['pressed']);
            $escapeEvents = self::trustedEventTypes($afterEscape['events'], 'WYSIWYG Escape');
            self::assertContains('keydown', $escapeEvents);

            self::typeText($page, 'new');
            self::assertSame(
                'new _italic_',
                $page->evaluate('window.__control.value'),
                'Typing after a trusted Escape must replace the selection without formatting.',
            );
            self::assertNull($page->evaluate('window.__editor.surface.querySelector("strong")'));

            $page->evaluate('window.__mountWysiwyg("")');
            $emptyCenter = self::elementCenter($page, 'window.__editor.surface');
            self::clickAt($page, $emptyCenter['x'], $emptyCenter['y']);
            self::typeText($page, 'Title');
            $headingButton = self::elementCenter(
                $page,
                'window.__editor.element.querySelector("[data-wysiwyg-command=\"heading\"]")',
            );
            self::clickAt($page, $headingButton['x'], $headingButton['y']);
            $headingState = $page->evaluate(<<<'JS'
({
    active: document.activeElement === window.__editor.surface,
    value: window.__control.value,
    pressed: window.__editor.element.querySelector('[data-wysiwyg-command="heading"]').getAttribute('aria-pressed'),
    headingText: window.__editor.surface.querySelector('.wysiwyg-heading')?.textContent ?? null,
    role: window.__editor.surface.querySelector('.wysiwyg-heading')?.getAttribute('role') ?? null,
    level: window.__editor.surface.querySelector('.wysiwyg-heading')?.getAttribute('aria-level') ?? null,
})
JS);
            self::assertIsArray($headingState);
            self::assertTrue($headingState['active'], 'Toolbar mousedown must preserve editor focus.');
            self::assertSame('# Title', $headingState['value']);
            self::assertSame('true', $headingState['pressed']);
            self::assertSame('Title', $headingState['headingText']);
            self::assertSame('heading', $headingState['role']);
            self::assertSame('1', $headingState['level']);

            self::pressKey($page, 'End', 'End', 35);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'Body');
            $headingEnter = $page->evaluate(<<<'JS'
({
    value: window.__control.value,
    blocks: [...window.__editor.surface.children].map((block) => ({
        tag: block.tagName,
        text: block.textContent,
        heading: block.classList.contains('wysiwyg-heading'),
    })),
})
JS);
            self::assertIsArray($headingEnter);
            self::assertSame("# Title\n\nBody", $headingEnter['value']);
            self::assertSame(
                [
                    ['tag' => 'P', 'text' => 'Title', 'heading' => true],
                    ['tag' => 'P', 'text' => 'Body', 'heading' => false],
                ],
                $headingEnter['blocks'],
            );

            $page->evaluate('window.__mountWysiwyg("# Title")');
            $heading = self::elementCenter($page, 'window.__editor.surface.querySelector(".wysiwyg-heading")');
            self::clickAt($page, $heading['x'], $heading['y']);
            self::pressKey($page, 'End', 'End', 35);
            self::assertSame(
                'true',
                $page->evaluate('window.__editor.element.querySelector("[data-wysiwyg-command=\"heading\"]").getAttribute("aria-pressed")'),
            );
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::assertSame(
                'false',
                $page->evaluate('window.__editor.element.querySelector("[data-wysiwyg-command=\"heading\"]").getAttribute("aria-pressed")'),
            );
            self::typeText($page, 'plain');
            $headingEscape = $page->evaluate(<<<'JS'
({
    value: window.__control.value,
    headingText: window.__editor.surface.querySelector('.wysiwyg-heading')?.textContent ?? null,
    paragraphText: window.__editor.surface.querySelector('.wysiwyg-paragraph:not(.wysiwyg-heading)')?.textContent ?? null,
})
JS);
            self::assertIsArray($headingEscape);
            self::assertSame("# Title\n\nplain", $headingEscape['value']);
            self::assertSame('Title', $headingEscape['headingText']);
            self::assertSame('plain', $headingEscape['paragraphText']);

            $page->evaluate('window.__mountWysiwyg("- first")');
            $listItem = self::elementCenter($page, 'window.__editor.surface.querySelector("li")');
            self::clickAt($page, $listItem['x'], $listItem['y']);
            self::pressKey($page, 'End', 'End', 35);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'second');
            $listState = $page->evaluate(<<<'JS'
({
    value: window.__control.value,
    items: [...window.__editor.surface.querySelectorAll('li')].map((item) => item.textContent),
    allTrusted: window.__events.every((event) => event.trusted),
})
JS);
            self::assertIsArray($listState);
            self::assertSame("- first\n- second", $listState['value']);
            self::assertSame(['first', 'second'], $listState['items']);
            self::assertTrue($listState['allTrusted'], 'List Enter typing events must be trusted.');
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedNestedListEmptyItemCaretJumpsToDeepestLastItem(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__nestedMount = (value) => {
        window.__nestedEditor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__nestedEditor = editor;
        window.__nestedControl = control;
        window.__nestedEvents = [];
        for (const type of ['keydown', 'beforeinput', 'input']) {
            editor.surface.addEventListener(type, (event) => {
                window.__nestedEvents.push({
                    type,
                    trusted: event.isTrusted,
                    key: event.key ?? null,
                    inputType: event.inputType ?? null,
                });
            });
        }
        return true;
    };
    window.__nestedSnapshot = () => {
        const editor = window.__nestedEditor;
        const anchor = editor.getState().selection.anchor;
        const range = window.getSelection()?.rangeCount > 0
            ? window.getSelection().getRangeAt(0)
            : null;
        return {
            value: window.__nestedControl.value,
            path: anchor.path.join(','),
            offset: anchor.offset,
            collapsed: range?.collapsed ?? false,
            visible: range !== null && range.getClientRects().length > 0,
            items: [...editor.surface.querySelectorAll('li')].map((item) => {
                const clone = item.cloneNode(true);
                clone.querySelectorAll('ul, ol').forEach((child) => child.remove());
                return clone.textContent;
            }),
        };
    };
    return true;
})()
JS);
            $click = static function (CdpPage $page, string $expression): void {
                $center = self::elementCenter($page, $expression);
                self::clickAt($page, $center['x'], $center['y']);
            };
            $buildNestedList = static function (CdpPage $page, bool $levelThree) use ($click): void {
                self::assertTrue($page->evaluate('window.__nestedMount("- one")'));
                $click($page, 'window.__nestedEditor.surface.querySelector("li")');
                self::pressKey($page, 'End', 'End', 35);
                self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
                self::pressKey($page, 'Tab', 'Tab', 9);
                self::typeText($page, 'two');
                self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
                if ($levelThree) {
                    self::pressKey($page, 'Tab', 'Tab', 9);
                    self::typeText($page, 'three');
                    self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
                }
            };
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate('window.__nestedSnapshot()');
                self::assertIsArray($result);
                return $result;
            };

            $buildNestedList($page, false);
            $beforeDirect = $snapshot($page);
            self::assertSame("- one\n  - two\n  - ", $beforeDirect['value']);
            self::assertSame('0,items,0,lists,0,items,1', $beforeDirect['path']);
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $afterDirect = $snapshot($page);
            self::assertSame("- one\n  - two", $afterDirect['value']);
            self::assertSame('0,items,0,lists,0,items,0', $afterDirect['path']);
            self::assertSame(3, $afterDirect['offset']);
            self::assertTrue($afterDirect['collapsed'] && $afterDirect['visible']);
            self::typeText($page, 'X');
            self::assertSame("- one\n  - twoX", $snapshot($page)['value']);

            $buildNestedList($page, false);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            $leftList = $snapshot($page);
            self::assertSame("- one\n  - two\n\n", $leftList['value']);
            self::assertSame('1', $leftList['path']);
            self::assertSame(0, $leftList['offset']);
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $afterExitBackspace = $snapshot($page);
            self::assertSame("- one\n  - two", $afterExitBackspace['value']);
            self::assertSame('0,items,0,lists,0,items,0', $afterExitBackspace['path']);
            self::assertSame(3, $afterExitBackspace['offset']);
            self::assertTrue($afterExitBackspace['collapsed'] && $afterExitBackspace['visible']);
            self::typeText($page, 'X');
            $typedLevelTwo = $snapshot($page);
            self::assertSame("- one\n  - twoX", $typedLevelTwo['value']);
            self::assertSame(['one', 'twoX'], $typedLevelTwo['items']);

            $buildNestedList($page, true);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            $leftLevelThreeList = $snapshot($page);
            self::assertSame("- one\n  - two\n    - three\n\n", $leftLevelThreeList['value']);
            self::assertSame('1', $leftLevelThreeList['path']);
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $afterLevelThreeBackspace = $snapshot($page);
            self::assertSame("- one\n  - two\n    - three", $afterLevelThreeBackspace['value']);
            self::assertSame(
                '0,items,0,lists,0,items,0,lists,0,items,0',
                $afterLevelThreeBackspace['path'],
            );
            self::assertSame(5, $afterLevelThreeBackspace['offset']);
            self::assertTrue(
                $afterLevelThreeBackspace['collapsed'] && $afterLevelThreeBackspace['visible'],
            );
            self::typeText($page, 'X');
            $typedLevelThree = $snapshot($page);
            self::assertSame("- one\n  - two\n    - threeX", $typedLevelThree['value']);
            self::assertSame(['one', 'two', 'threeX'], $typedLevelThree['items']);

            $events = $page->evaluate('window.__nestedEvents');
            $eventTypes = self::trustedEventTypes($events, 'Nested list Enter/Backspace');
            self::assertContains('keydown', $eventTypes);
            self::assertContains('beforeinput', $eventTypes);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedEnterCaretAndInlineCodeBoundary(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__mountWysiwyg = (value) => {
        window.__editor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__editor = editor;
        window.__control = control;
        window.__trustedEvents = [];
        for (const type of ['keydown', 'beforeinput', 'input']) {
            editor.surface.addEventListener(type, (event) => {
                window.__trustedEvents.push({type, trusted: event.isTrusted});
            });
        }
        return true;
    };
})()
JS);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const editor = window.__editor;
    const control = window.__control;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    const paragraphs = [...editor.surface.querySelectorAll('p')];
    const paragraph = element?.closest ? element.closest('p') : null;
    return {
        value: control.value,
        paragraphs: paragraphs.map((entry) => entry.textContent),
        quoteParagraphs: [...editor.surface.querySelectorAll('blockquote p')]
            .map((entry) => entry.textContent),
        listItems: [...editor.surface.querySelectorAll('li')].map((entry) => entry.textContent),
        paragraphIndex: paragraph ? paragraphs.indexOf(paragraph) : -1,
        anchor: editor.getState().selection.anchor,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $clickSurface = static function (CdpPage $page): void {
                $center = self::elementCenter($page, 'window.__editor.surface');
                self::clickAt($page, $center['x'], $center['y']);
            };

            self::assertTrue($page->evaluate('window.__mountWysiwyg("")'));
            $clickSurface($page);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            $emptyEnter = $snapshot($page);
            self::assertSame("\n\n", $emptyEnter['value']);
            self::assertSame(['', ''], $emptyEnter['paragraphs']);
            self::assertSame(1, $emptyEnter['paragraphIndex']);
            self::assertSame([1], $emptyEnter['anchor']['path']);
            self::typeText($page, 'next');
            $emptyTyped = $snapshot($page);
            self::assertSame("\n\nnext", $emptyTyped['value']);
            self::assertSame(['', 'next'], $emptyTyped['paragraphs']);
            self::assertSame(1, $emptyTyped['paragraphIndex']);
            $events = $page->evaluate('window.__trustedEvents');
            self::assertIsArray($events);
            self::assertNotEmpty($events);
            foreach ($events as $event) {
                self::assertIsArray($event);
                self::assertTrue($event['trusted'] ?? false, 'Enter caret keyboard events must be trusted.');
            }

            self::assertTrue($page->evaluate('window.__mountWysiwyg("first")'));
            $clickSurface($page);
            self::pressKey($page, 'End', 'End', 35);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'second');
            $nonEmpty = $snapshot($page);
            self::assertSame("first\n\nsecond", $nonEmpty['value']);
            self::assertSame(['first', 'second'], $nonEmpty['paragraphs']);
            self::assertSame(1, $nonEmpty['paragraphIndex']);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'third');
            $repeated = $snapshot($page);
            self::assertSame("first\n\nsecond\n\n\n\nthird", $repeated['value']);
            self::assertSame(['first', 'second', '', 'third'], $repeated['paragraphs']);
            self::assertSame(3, $repeated['paragraphIndex']);

            self::assertTrue($page->evaluate('window.__mountWysiwyg("> quote")'));
            $quote = self::elementCenter($page, 'window.__editor.surface.querySelector("blockquote p")');
            self::clickAt($page, $quote['x'], $quote['y']);
            self::pressKey($page, 'End', 'End', 35);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'next');
            $quoteEnter = $snapshot($page);
            self::assertSame("> quote\n>\n>\n>\n> next", $quoteEnter['value']);
            self::assertSame(['quote', '', 'next'], $quoteEnter['quoteParagraphs']);

            self::assertTrue($page->evaluate('window.__mountWysiwyg("- one")'));
            $item = self::elementCenter($page, 'window.__editor.surface.querySelector("li")');
            self::clickAt($page, $item['x'], $item['y']);
            self::pressKey($page, 'End', 'End', 35);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'two');
            $listEnter = $snapshot($page);
            self::assertSame("- one\n- two", $listEnter['value']);
            self::assertSame(['one', 'two'], $listEnter['listItems']);
            self::assertSame('0,items,1', implode(',', $listEnter['anchor']['path']));

            self::assertTrue($page->evaluate('window.__mountWysiwyg("")'));
            $clickSurface($page);
            self::typeText($page, '`test`');
            $live = $snapshot($page);
            self::assertSame('`test`', $live['value']);
            self::assertSame('test', $live['codeText']);
            self::assertSame('test', $live['inCode']);
            self::typeText($page, 'more');
            $continued = $snapshot($page);
            self::assertSame('`testmore`', $continued['value']);
            self::assertSame('testmore', $continued['codeText']);
            self::assertSame('testmore', $continued['inCode']);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $exited = $snapshot($page);
            self::assertSame('`testmore`', $exited['value']);
            self::assertNull($exited['inCode']);
            self::assertSame('testmore', $exited['codeText']);
            self::typeText($page, 'X');
            $outside = $snapshot($page);
            self::assertSame('`testmore`X', $outside['value']);
            self::assertSame('testmore', $outside['codeText']);
            self::assertNull($outside['inCode']);

            self::assertTrue($page->evaluate('window.__mountWysiwyg("")'));
            $clickSurface($page);
            self::typeText($page, '`test`');
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            $enter = $snapshot($page);
            self::assertSame("`test`\n\n", $enter['value']);
            self::assertSame('test', $enter['codeText']);
            self::assertSame(1, $enter['paragraphIndex']);
            self::typeText($page, 'next');
            $enterTyped = $snapshot($page);
            self::assertSame("`test`\n\nnext", $enterTyped['value']);
            self::assertSame('test', $enterTyped['codeText']);
            self::assertNull($enterTyped['inCode']);

            self::assertTrue($page->evaluate('window.__mountWysiwyg("")'));
            $clickSurface($page);
            self::typeText($page, '`test`');
            self::pressKey($page, 'Enter', 'Enter', 13, 8, "\r");
            $lineBreak = $snapshot($page);
            self::assertSame('`test`', $lineBreak['value']);
            self::assertNull($lineBreak['inCode']);
            self::typeText($page, 'next');
            $lineTyped = $snapshot($page);
            self::assertSame("`test`\nnext", $lineTyped['value']);
            self::assertSame('test', $lineTyped['codeText']);
            self::assertNull($lineTyped['inCode']);

            self::assertTrue($page->evaluate('window.__mountWysiwyg("world")'));
            $clickSurface($page);
            self::pressKey($page, 'Home', 'Home', 36);
            self::typeText($page, '`test`more');
            $beforeText = $snapshot($page);
            self::assertSame('`testmore`world', $beforeText['value']);
            self::assertSame('testmore', $beforeText['inCode']);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            self::typeText($page, 'X');
            $beforeTextExited = $snapshot($page);
            self::assertSame('`testmore`Xworld', $beforeTextExited['value']);
            self::assertSame('testmore', $beforeTextExited['codeText']);
            self::assertNull($beforeTextExited['inCode']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedInlineCodeDeletionLinkToolbarAndEscapeAffinity(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__edgeMount = (value) => {
        window.__edgeEditor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__edgeEditor = editor;
        window.__edgeControl = control;
        return true;
    };
    window.__edgePlace = (needle, offset) => {
        const editor = window.__edgeEditor;
        editor.surface.focus();
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        let node = null;
        let base = 0;
        while (walker.nextNode()) {
            const index = walker.currentNode.nodeValue.indexOf(needle);
            if (index !== -1) {
                node = walker.currentNode;
                base = index;
                break;
            }
        }
        if (node === null) {
            throw new Error('Text not found: ' + needle);
        }
        const range = document.createRange();
        range.setStart(node, base + offset);
        range.collapse(true);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const anchor = editor.getState().selection.anchor;
        return {path: anchor.path, offset: anchor.offset, affinity: anchor.affinity ?? null};
    };
    return true;
})()
JS);
            $mount = static function (CdpPage $page, string $value): void {
                self::assertTrue($page->evaluate('window.__edgeMount(' . json_encode($value) . ')'));
            };
            $place = static function (CdpPage $page, string $needle, int $offset): array {
                $payload = json_encode([$needle, $offset]);
                $result = $page->evaluate(
                    'window.__edgePlace(...' . $payload . ')',
                );
                self::assertIsArray($result);
                return $result;
            };
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const editor = window.__edgeEditor;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: window.__edgeControl.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        codePressed: editor.element.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        suppressedInline: editor.getState().suppressedInline,
        anchor: editor.getState().selection.anchor,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
        inLink: element?.closest('a.wysiwyg-link')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $clickSurface = static function (CdpPage $page): void {
                $center = self::elementCenter($page, 'window.__edgeEditor.surface');
                self::clickAt($page, $center['x'], $center['y']);
            };

            // Backspace/Delete from inside inline code keep continuation
            // affinity after trusted arrow movement to a code boundary.
            $mount($page, '');
            $clickSurface($page);
            self::typeText($page, '`ab`');
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::assertSame(1, $snapshot($page)['anchor']['offset']);
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $backspaced = $snapshot($page);
            self::assertSame('`b`', $backspaced['value']);
            self::assertSame(0, $backspaced['anchor']['offset']);
            self::assertSame('inside-code', $backspaced['anchor']['affinity'] ?? null);
            self::assertSame('true', $backspaced['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('`Xb`', $snapshot($page)['value']);

            $mount($page, '');
            $clickSurface($page);
            self::typeText($page, '`ab`');
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::pressKey($page, 'Delete', 'Delete', 46);
            $deleted = $snapshot($page);
            self::assertSame('`a`', $deleted['value']);
            self::assertSame(1, $deleted['anchor']['offset']);
            self::assertSame('inside-code', $deleted['anchor']['affinity'] ?? null);
            self::assertSame('true', $deleted['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('`aX`', $snapshot($page)['value']);

            // Word deletion inside inline code keeps continuation affinity.
            $mount($page, '');
            $clickSurface($page);
            self::typeText($page, '`test more`');
            self::pressKey($page, 'Backspace', 'Backspace', 8, 2);
            $wordBackward = $snapshot($page);
            self::assertSame('` test  `', $wordBackward['value']);
            self::assertSame('test ', $wordBackward['codeText']);
            self::assertSame(5, $wordBackward['anchor']['offset']);
            self::assertSame('inside-code', $wordBackward['anchor']['affinity'] ?? null);
            self::typeText($page, 'X');
            self::assertSame('`test X`', $snapshot($page)['value']);

            $mount($page, '`test more`');
            $placed = $place($page, 'test more', 5);
            self::assertSame(5, $placed['offset']);
            self::assertSame('true', $snapshot($page)['codePressed']);
            self::pressKey($page, 'Delete', 'Delete', 46, 2);
            $wordForward = $snapshot($page);
            self::assertSame('` test  `', $wordForward['value']);
            self::assertSame('test ', $wordForward['codeText']);
            self::assertSame(5, $wordForward['anchor']['offset']);
            self::assertSame('inside-code', $wordForward['anchor']['affinity'] ?? null);
            self::typeText($page, 'X');
            self::assertSame('`test X`', $snapshot($page)['value']);

            $mount($page, "`test`\n\nworld");
            $placed = $place($page, 'test', 4);
            self::assertSame('inside-code', $placed['affinity']);
            self::pressKey($page, 'Delete', 'Delete', 46);
            $boundaryDelete = $snapshot($page);
            self::assertSame('`test`world', $boundaryDelete['value']);
            self::assertSame(4, $boundaryDelete['anchor']['offset']);
            self::assertSame('inside-code', $boundaryDelete['anchor']['affinity'] ?? null);
            self::assertSame('true', $boundaryDelete['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('`testX`world', $snapshot($page)['value']);

            // Typing and trusted plain-text paste at inline-code start in a
            // link stay inside code and link.
            $mount($page, '[`ab`](https://e.com)');
            self::assertSame('inside-code', $place($page, 'ab', 0)['affinity']);
            self::assertSame('true', $snapshot($page)['codePressed']);
            self::typeText($page, 'X');
            $linkTyped = $snapshot($page);
            self::assertSame('[`Xab`](https://e.com)', $linkTyped['value']);
            self::assertSame('Xab', $linkTyped['codeText']);
            self::assertSame('Xab', $linkTyped['linkText']);
            self::assertSame('https://e.com', $linkTyped['linkHref']);
            self::assertSame('Xab', $linkTyped['inCode']);
            self::assertSame('Xab', $linkTyped['inLink']);

            $mount($page, '[`ab`](https://e.com)');
            self::assertSame('inside-code', $place($page, 'ab', 0)['affinity']);
            self::assertTrue($page->evaluate(
                'navigator.clipboard.writeText("Y").then(() => true)',
            ));
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::waitForCondition(
                $page,
                'window.__edgeControl.value === "[`Yab`](https://e.com)"',
                'plain-text paste at inline-code start inside link',
            );
            $linkPasted = $snapshot($page);
            self::assertSame('Yab', $linkPasted['codeText']);
            self::assertSame('Yab', $linkPasted['linkText']);
            self::assertSame('Yab', $linkPasted['inCode']);
            self::assertSame('Yab', $linkPasted['inLink']);

            // Arrow boundary transitions around inline code inside links.
            $mount($page, '[`ab`](https://e.com)');
            $place($page, 'ab', 0);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::assertSame('false', $snapshot($page)['codePressed']);
            self::typeText($page, 'X');
            $leftExit = $snapshot($page);
            self::assertSame('X[`ab`](https://e.com)', $leftExit['value']);
            self::assertSame('ab', $leftExit['codeText']);
            self::assertSame('ab', $leftExit['linkText']);

            $mount($page, '[x `ab`](https://e.com)');
            self::assertSame('inside-code', $place($page, 'ab', 0)['affinity']);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::assertSame('false', $snapshot($page)['codePressed']);
            self::typeText($page, 'X');
            $labelExit = $snapshot($page);
            self::assertSame('[x X`ab`](https://e.com)', $labelExit['value']);
            self::assertSame('x Xab', $labelExit['linkText']);
            self::assertSame('ab', $labelExit['codeText']);
            self::assertSame('x Xab', $labelExit['inLink']);

            $mount($page, '[`ab`](https://e.com)');
            $place($page, 'ab', 0);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            self::assertSame('true', $snapshot($page)['codePressed']);
            self::typeText($page, 'X');
            $reentered = $snapshot($page);
            self::assertSame('[`aXb`](https://e.com)', $reentered['value']);
            self::assertSame('aXb', $reentered['codeText']);
            self::assertSame('aXb', $reentered['linkText']);

            $mount($page, '[link](https://e.com)`ab`');
            self::assertSame('inside-code', $place($page, 'ab', 0)['affinity']);
            self::typeText($page, 'X');
            $afterLink = $snapshot($page);
            self::assertSame('[link](https://e.com)`Xab`', $afterLink['value']);
            self::assertSame('link', $afterLink['linkText']);
            self::assertSame('Xab', $afterLink['codeText']);

            // Mid-leaf and leading boundaries activate toolbar/Escape only
            // with inside-code affinity and deactivate after Arrow exit.
            $mount($page, 'world');
            $clickSurface($page);
            self::pressKey($page, 'Home', 'Home', 36);
            self::typeText($page, '`test`');
            $midLeaf = $snapshot($page);
            self::assertSame('`test`world', $midLeaf['value']);
            self::assertSame(4, $midLeaf['anchor']['offset']);
            self::assertSame('inside-code', $midLeaf['anchor']['affinity'] ?? null);
            self::assertSame('true', $midLeaf['codePressed']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            $midLeafEscaped = $snapshot($page);
            self::assertSame('false', $midLeafEscaped['codePressed']);
            self::assertContains('inline-code', $midLeafEscaped['suppressedInline']);
            self::typeText($page, 'X');
            $midLeafTyped = $snapshot($page);
            self::assertSame('`test`Xworld', $midLeafTyped['value']);
            self::assertSame('test', $midLeafTyped['codeText']);

            $mount($page, 'world `test`');
            self::assertSame('inside-code', $place($page, 'test', 0)['affinity']);
            self::assertSame('true', $snapshot($page)['codePressed']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            $leadingEscaped = $snapshot($page);
            self::assertSame('false', $leadingEscaped['codePressed']);
            self::assertContains('inline-code', $leadingEscaped['suppressedInline']);
            self::typeText($page, 'X');
            self::assertSame('world X`test`', $snapshot($page)['value']);

            $mount($page, '`test`world');
            self::assertSame('inside-code', $place($page, 'test', 0)['affinity']);
            self::assertSame('true', $snapshot($page)['codePressed']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            $leafStartEscaped = $snapshot($page);
            self::assertSame('false', $leafStartEscaped['codePressed']);
            self::assertContains('inline-code', $leafStartEscaped['suppressedInline']);
            self::typeText($page, 'X');
            self::assertSame('X`test`world', $snapshot($page)['value']);

            $mount($page, '`test`world');
            self::assertSame('inside-code', $place($page, 'test', 0)['affinity']);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            $leadingExit = $snapshot($page);
            self::assertNull($leadingExit['anchor']['affinity'] ?? null);
            self::assertSame('false', $leadingExit['codePressed']);
            self::typeText($page, 'X');
            $leadingTyped = $snapshot($page);
            self::assertSame('X`test`world', $leadingTyped['value']);
            self::assertSame('test', $leadingTyped['codeText']);

            $mount($page, '');
            $clickSurface($page);
            self::typeText($page, '`test`');
            self::assertSame('true', $snapshot($page)['codePressed']);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $leafEndExit = $snapshot($page);
            self::assertSame('false', $leafEndExit['codePressed']);
            self::assertNull($leafEndExit['anchor']['affinity'] ?? null);
            self::typeText($page, 'X');
            $leafEndTyped = $snapshot($page);
            self::assertSame('`test`X', $leafEndTyped['value']);
            self::assertSame('test', $leafEndTyped['codeText']);
            self::assertNull($leafEndTyped['inCode']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedInlineCodeNestedContainerDeletionPasteAndEscape(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__nestedMount = (value) => {
        window.__nestedEditor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__nestedEditor = editor;
        window.__nestedControl = control;
        return true;
    };
    window.__nestedPlace = (needle, offset) => {
        const editor = window.__nestedEditor;
        editor.surface.focus();
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        let node = null;
        let base = 0;
        while (walker.nextNode()) {
            const index = walker.currentNode.nodeValue.indexOf(needle);
            if (index !== -1) {
                node = walker.currentNode;
                base = index;
                break;
            }
        }
        if (node === null) {
            throw new Error('Text not found: ' + needle);
        }
        const range = document.createRange();
        range.setStart(node, base + offset);
        range.collapse(true);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const anchor = editor.getState().selection.anchor;
        return {path: anchor.path, offset: anchor.offset, affinity: anchor.affinity ?? null};
    };
    return true;
})()
JS);
            $mount = static function (CdpPage $page, string $value): void {
                self::assertTrue($page->evaluate('window.__nestedMount(' . json_encode($value) . ')'));
            };
            $place = static function (CdpPage $page, string $needle, int $offset): array {
                $payload = json_encode([$needle, $offset]);
                $result = $page->evaluate('window.__nestedPlace(...' . $payload . ')');
                self::assertIsArray($result);
                return $result;
            };
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const editor = window.__nestedEditor;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: window.__nestedControl.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        codePressed: editor.element.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        suppressedInline: editor.getState().suppressedInline,
        anchor: editor.getState().selection.anchor,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
        inLink: element?.closest('a.wysiwyg-link')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $pastePlain = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__nestedControl.value === ' . json_encode($expected),
                    'plain-text paste ' . json_encode($text),
                );
            };

            $mount($page, '[x `ab` y](https://e.com)');
            $placed = $place($page, 'ab', 1);
            self::assertSame(3, $placed['offset']);
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $backspaced = $snapshot($page);
            self::assertSame('[x `b` y](https://e.com)', $backspaced['value']);
            self::assertSame('b', $backspaced['codeText']);
            self::assertSame('x b y', $backspaced['linkText']);
            self::assertSame('https://e.com', $backspaced['linkHref']);
            self::assertSame('inside-code', $backspaced['anchor']['affinity'] ?? null);
            self::typeText($page, 'X');
            $backspacedTyped = $snapshot($page);
            self::assertSame('[x `Xb` y](https://e.com)', $backspacedTyped['value']);
            self::assertSame('x Xb y', $backspacedTyped['linkText']);

            $mount($page, '[x `ab` y](https://e.com)');
            $place($page, 'ab', 1);
            self::pressKey($page, 'Delete', 'Delete', 46);
            $deleted = $snapshot($page);
            self::assertSame('[x `a` y](https://e.com)', $deleted['value']);
            self::assertSame('a', $deleted['codeText']);
            self::assertSame('x a y', $deleted['linkText']);
            self::assertSame('https://e.com', $deleted['linkHref']);
            self::typeText($page, 'X');
            $deletedTyped = $snapshot($page);
            self::assertSame('[x `aX` y](https://e.com)', $deletedTyped['value']);
            self::assertSame('x aX y', $deletedTyped['linkText']);

            $mount($page, '[`test more`](https://e.com)');
            $place($page, 'test more', 5);
            self::pressKey($page, 'Backspace', 'Backspace', 8, 2);
            $wordBackward = $snapshot($page);
            self::assertSame('[`more`](https://e.com)', $wordBackward['value']);
            self::assertSame('more', $wordBackward['codeText']);
            self::assertSame('more', $wordBackward['linkText']);
            self::assertSame('https://e.com', $wordBackward['linkHref']);
            self::typeText($page, 'X');
            self::assertSame('[`Xmore`](https://e.com)', $snapshot($page)['value']);

            $mount($page, '[`test more`](https://e.com)');
            $place($page, 'test more', 4);
            self::pressKey($page, 'Delete', 'Delete', 46, 2);
            $wordForward = $snapshot($page);
            self::assertSame('[`test`](https://e.com)', $wordForward['value']);
            self::assertSame('test', $wordForward['codeText']);
            self::assertSame('test', $wordForward['linkText']);
            self::assertSame('https://e.com', $wordForward['linkHref']);

            $mount($page, '**`ab`**');
            $place($page, 'ab', 1);
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $wrappedBackspace = $snapshot($page);
            self::assertSame('**`b`**', $wrappedBackspace['value']);
            self::assertSame('b', $wrappedBackspace['strongText']);
            self::assertSame('b', $wrappedBackspace['codeText']);

            $mount($page, '**[x `ab` y](https://e.com)**');
            $place($page, 'ab', 1);
            self::pressKey($page, 'Delete', 'Delete', 46);
            $wrappedLink = $snapshot($page);
            self::assertSame('**[x `a` y](https://e.com)**', $wrappedLink['value']);
            self::assertSame('x a y', $wrappedLink['strongText']);
            self::assertSame('x a y', $wrappedLink['linkText']);
            self::assertSame('https://e.com', $wrappedLink['linkHref']);
            self::assertSame('a', $wrappedLink['codeText']);

            $mount($page, '**[`ab`](https://e.com)**');
            self::assertSame('inside-code', $place($page, 'ab', 0)['affinity']);
            $pastePlain($page, 'Y', '**[`Yab`](https://e.com)**');
            $pastedStart = $snapshot($page);
            self::assertSame('Yab', $pastedStart['strongText']);
            self::assertSame('Yab', $pastedStart['linkText']);
            self::assertSame('Yab', $pastedStart['codeText']);
            self::assertSame('https://e.com', $pastedStart['linkHref']);
            self::assertSame('Yab', $pastedStart['inCode']);
            self::assertSame('Yab', $pastedStart['inLink']);

            $mount($page, '**[`ab`](https://e.com)**');
            self::assertSame('inside-code', $place($page, 'ab', 2)['affinity']);
            $pastePlain($page, 'Y', '**[`abY`](https://e.com)**');
            $pastedEnd = $snapshot($page);
            self::assertSame('abY', $pastedEnd['linkText']);
            self::assertSame('abY', $pastedEnd['codeText']);
            self::assertSame('https://e.com', $pastedEnd['linkHref']);

            $mount($page, '**[`ab`](https://e.com)**');
            $place($page, 'ab', 1);
            $pastePlain($page, 'Y', '**[`aYb`](https://e.com)**');
            $pastedInside = $snapshot($page);
            self::assertSame('aYb', $pastedInside['strongText']);
            self::assertSame('aYb', $pastedInside['linkText']);
            self::assertSame('aYb', $pastedInside['codeText']);
            self::assertSame('https://e.com', $pastedInside['linkHref']);

            $mount($page, '**`ab`**');
            self::assertSame('inside-code', $place($page, 'ab', 0)['affinity']);
            $pastePlain($page, 'Y', '**`Yab`**');
            self::assertSame('Yab', $snapshot($page)['strongText']);

            $mount($page, '**`ab`**');
            $place($page, 'ab', 1);
            $pastePlain($page, 'Y', '**`aYb`**');
            $pastedWrapperInside = $snapshot($page);
            self::assertSame('aYb', $pastedWrapperInside['strongText']);
            self::assertSame('aYb', $pastedWrapperInside['codeText']);

            $mount($page, '**`ab`**');
            self::assertSame('inside-code', $place($page, 'ab', 2)['affinity']);
            $pastePlain($page, 'Y', '**`abY`**');
            self::assertSame('abY', $snapshot($page)['strongText']);

            $mount($page, '[x `ab` y](https://e.com)');
            self::assertSame('inside-code', $place($page, 'ab', 0)['affinity']);
            self::assertSame('true', $snapshot($page)['codePressed']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            $escaped = $snapshot($page);
            self::assertSame('false', $escaped['codePressed']);
            self::assertContains('inline-code', $escaped['suppressedInline']);
            self::assertContains('link', $escaped['suppressedInline']);
            self::typeText($page, 'X');
            $escapedTyped = $snapshot($page);
            self::assertSame('[x X`ab` y](https://e.com)', $escapedTyped['value']);
            self::assertSame('x Xab y', $escapedTyped['linkText']);
            self::assertSame('https://e.com', $escapedTyped['linkHref']);
            self::assertSame('ab', $escapedTyped['codeText']);
            self::assertSame('x Xab y', $escapedTyped['inLink']);
            self::assertNull($escapedTyped['inCode']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedInlineCodeSelectionDeletionCutAndPasteAffinity(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__selMount = (value) => {
        window.__selEditor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__selEditor = editor;
        window.__selControl = control;
        return true;
    };
    window.__selPlace = (needle, offset) => {
        const editor = window.__selEditor;
        editor.surface.focus();
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        let node = null;
        let base = 0;
        while (walker.nextNode()) {
            const index = walker.currentNode.nodeValue.indexOf(needle);
            if (index !== -1) {
                node = walker.currentNode;
                base = index;
                break;
            }
        }
        if (node === null) {
            throw new Error('Text not found: ' + needle);
        }
        const range = document.createRange();
        range.setStart(node, base + offset);
        range.collapse(true);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const anchor = editor.getState().selection.anchor;
        return {path: anchor.path, offset: anchor.offset, affinity: anchor.affinity ?? null};
    };
    return true;
})()
JS);
            $mount = static function (CdpPage $page, string $value): void {
                self::assertTrue($page->evaluate('window.__selMount(' . json_encode($value) . ')'));
            };
            $place = static function (CdpPage $page, string $needle, int $offset): array {
                $payload = json_encode([$needle, $offset]);
                $result = $page->evaluate('window.__selPlace(...' . $payload . ')');
                self::assertIsArray($result);
                return $result;
            };
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const editor = window.__selEditor;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: window.__selControl.value,
        selectedText: selection?.toString() ?? '',
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        codePressed: editor.element.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        anchor: editor.getState().selection.anchor,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $selectStartChar = static function (
                CdpPage $page,
                string $needle,
                int $offset,
                string $expected,
            ) use ($place, $snapshot): void {
                $place($page, $needle, $offset);
                self::pressKey($page, 'ArrowRight', 'ArrowRight', 39, 8);
                self::assertSame($expected, $snapshot($page)['selectedText']);
            };
            $selectEndChar = static function (
                CdpPage $page,
                string $needle,
                int $offset,
                string $expected,
            ) use ($place, $snapshot): void {
                $place($page, $needle, $offset);
                self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37, 8);
                self::assertSame($expected, $snapshot($page)['selectedText']);
            };
            $pastePlain = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__selControl.value === ' . json_encode($expected),
                    'plain-text replacement paste ' . json_encode($text),
                );
            };

            $mount($page, '`ab`');
            $selectStartChar($page, 'ab', 0, 'a');
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $backspacedStart = $snapshot($page);
            self::assertSame('`b`', $backspacedStart['value']);
            self::assertSame(0, $backspacedStart['anchor']['offset']);
            self::assertSame('inside-code', $backspacedStart['anchor']['affinity'] ?? null);
            self::assertSame('true', $backspacedStart['codePressed']);
            self::assertSame('b', $backspacedStart['inCode']);
            self::typeText($page, 'X');
            $backspacedStartTyped = $snapshot($page);
            self::assertSame('`Xb`', $backspacedStartTyped['value']);
            self::assertSame('Xb', $backspacedStartTyped['codeText']);
            self::assertSame('Xb', $backspacedStartTyped['inCode']);

            $mount($page, '`ab`');
            $selectStartChar($page, 'ab', 0, 'a');
            self::pressKey($page, 'Delete', 'Delete', 46);
            $deletedStart = $snapshot($page);
            self::assertSame('`b`', $deletedStart['value']);
            self::assertSame('inside-code', $deletedStart['anchor']['affinity'] ?? null);
            self::assertSame('true', $deletedStart['codePressed']);
            self::assertSame('b', $deletedStart['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`Xb`', $snapshot($page)['value']);

            $mount($page, '`ab`');
            $selectEndChar($page, 'ab', 2, 'b');
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $backspacedEnd = $snapshot($page);
            self::assertSame('`a`', $backspacedEnd['value']);
            self::assertSame(1, $backspacedEnd['anchor']['offset']);
            self::assertSame('inside-code', $backspacedEnd['anchor']['affinity'] ?? null);
            self::assertSame('true', $backspacedEnd['codePressed']);
            self::assertSame('a', $backspacedEnd['inCode']);
            self::typeText($page, 'X');
            $backspacedEndTyped = $snapshot($page);
            self::assertSame('`aX`', $backspacedEndTyped['value']);
            self::assertSame('aX', $backspacedEndTyped['inCode']);

            $mount($page, '`ab`');
            $selectEndChar($page, 'ab', 2, 'b');
            self::pressKey($page, 'Delete', 'Delete', 46);
            $deletedEnd = $snapshot($page);
            self::assertSame('`a`', $deletedEnd['value']);
            self::assertSame('inside-code', $deletedEnd['anchor']['affinity'] ?? null);
            self::assertSame('true', $deletedEnd['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('`aX`', $snapshot($page)['value']);

            foreach ([[1, 'Alt'], [2, 'Ctrl'], [4, 'Meta']] as [$modifier, $label]) {
                foreach ([['Backspace', 8], ['Delete', 46]] as [$key, $virtualKeyCode]) {
                    $mount($page, '`ab`');
                    $selectStartChar($page, 'ab', 0, 'a');
                    self::pressKey($page, $key, $key, $virtualKeyCode, $modifier);
                    $wordDeleted = $snapshot($page);
                    self::assertSame('`b`', $wordDeleted['value'], $label . ' ' . $key);
                    self::assertSame('inside-code', $wordDeleted['anchor']['affinity'] ?? null);
                    self::assertSame('true', $wordDeleted['codePressed']);
                    self::assertSame('b', $wordDeleted['inCode']);
                    self::typeText($page, 'X');
                    self::assertSame('`Xb`', $snapshot($page)['value']);
                }
            }

            $mount($page, '[x `ab` y](https://e.com)');
            $selectStartChar($page, 'ab', 0, 'a');
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $linkedStart = $snapshot($page);
            self::assertSame('[x `b` y](https://e.com)', $linkedStart['value']);
            self::assertSame(2, $linkedStart['anchor']['offset']);
            self::assertSame('inside-code', $linkedStart['anchor']['affinity'] ?? null);
            self::assertSame('true', $linkedStart['codePressed']);
            self::assertSame('b', $linkedStart['codeText']);
            self::assertSame('x b y', $linkedStart['linkText']);
            self::assertSame('https://e.com', $linkedStart['linkHref']);
            self::assertSame('b', $linkedStart['inCode']);
            self::typeText($page, 'X');
            $linkedStartTyped = $snapshot($page);
            self::assertSame('[x `Xb` y](https://e.com)', $linkedStartTyped['value']);
            self::assertSame('x Xb y', $linkedStartTyped['linkText']);
            self::assertSame('Xb', $linkedStartTyped['codeText']);

            $mount($page, '[x `ab` y](https://e.com)');
            $selectEndChar($page, 'ab', 2, 'b');
            self::pressKey($page, 'Delete', 'Delete', 46);
            $linkedEnd = $snapshot($page);
            self::assertSame('[x `a` y](https://e.com)', $linkedEnd['value']);
            self::assertSame(3, $linkedEnd['anchor']['offset']);
            self::assertSame('inside-code', $linkedEnd['anchor']['affinity'] ?? null);
            self::assertSame('a', $linkedEnd['codeText']);
            self::assertSame('x a y', $linkedEnd['linkText']);
            self::assertSame('https://e.com', $linkedEnd['linkHref']);
            self::typeText($page, 'X');
            self::assertSame('[x `aX` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, '**[x `ab` y](https://e.com)**');
            $selectStartChar($page, 'ab', 0, 'a');
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $wrappedStart = $snapshot($page);
            self::assertSame('**[x `b` y](https://e.com)**', $wrappedStart['value']);
            self::assertSame(2, $wrappedStart['anchor']['offset']);
            self::assertSame('inside-code', $wrappedStart['anchor']['affinity'] ?? null);
            self::assertSame('x b y', $wrappedStart['strongText']);
            self::assertSame('x b y', $wrappedStart['linkText']);
            self::assertSame('https://e.com', $wrappedStart['linkHref']);
            self::typeText($page, 'X');
            $wrappedStartTyped = $snapshot($page);
            self::assertSame('**[x `Xb` y](https://e.com)**', $wrappedStartTyped['value']);
            self::assertSame('x Xb y', $wrappedStartTyped['strongText']);

            $mount($page, '`ab`');
            $selectStartChar($page, 'ab', 0, 'a');
            self::pressKey($page, 'x', 'KeyX', 88, 2, null, ['cut']);
            self::waitForCondition(
                $page,
                'window.__selControl.value === "`b`"',
                'cut selection at inline-code start',
            );
            $cutStart = $snapshot($page);
            self::assertSame(0, $cutStart['anchor']['offset']);
            self::assertSame('inside-code', $cutStart['anchor']['affinity'] ?? null);
            self::assertSame('true', $cutStart['codePressed']);
            self::assertSame('b', $cutStart['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`Xb`', $snapshot($page)['value']);

            $mount($page, '`ab`');
            $selectEndChar($page, 'ab', 2, 'b');
            self::pressKey($page, 'x', 'KeyX', 88, 2, null, ['cut']);
            self::waitForCondition(
                $page,
                'window.__selControl.value === "`a`"',
                'cut selection at inline-code end',
            );
            $cutEnd = $snapshot($page);
            self::assertSame(1, $cutEnd['anchor']['offset']);
            self::assertSame('inside-code', $cutEnd['anchor']['affinity'] ?? null);
            self::assertSame('true', $cutEnd['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('`aX`', $snapshot($page)['value']);

            $mount($page, '`abc`');
            $selectStartChar($page, 'abc', 0, 'a');
            $pastePlain($page, 'X', '`Xbc`');
            $pastedStart = $snapshot($page);
            self::assertSame(1, $pastedStart['anchor']['offset']);
            self::assertSame('true', $pastedStart['codePressed']);
            self::assertSame('Xbc', $pastedStart['codeText']);
            self::assertSame('Xbc', $pastedStart['inCode']);
            self::typeText($page, 'Y');
            $pastedStartTyped = $snapshot($page);
            self::assertSame('`XYbc`', $pastedStartTyped['value']);
            self::assertSame('XYbc', $pastedStartTyped['inCode']);

            $mount($page, '`abc`');
            $selectEndChar($page, 'abc', 3, 'c');
            $pastePlain($page, 'X', '`abX`');
            $pastedEnd = $snapshot($page);
            self::assertSame(3, $pastedEnd['anchor']['offset']);
            self::assertSame('inside-code', $pastedEnd['anchor']['affinity'] ?? null);
            self::assertSame('true', $pastedEnd['codePressed']);
            self::assertSame('abX', $pastedEnd['inCode']);
            self::typeText($page, 'Y');
            self::assertSame('`abXY`', $snapshot($page)['value']);

            $mount($page, '[x `abc` y](https://e.com)');
            $selectStartChar($page, 'abc', 0, 'a');
            $pastePlain($page, 'X', '[x `Xbc` y](https://e.com)');
            $pastedLinked = $snapshot($page);
            self::assertSame('true', $pastedLinked['codePressed']);
            self::assertSame('Xbc', $pastedLinked['codeText']);
            self::assertSame('x Xbc y', $pastedLinked['linkText']);
            self::assertSame('https://e.com', $pastedLinked['linkHref']);
            self::assertSame('Xbc', $pastedLinked['inCode']);
            self::typeText($page, 'Y');
            $pastedLinkedTyped = $snapshot($page);
            self::assertSame('[x `XYbc` y](https://e.com)', $pastedLinkedTyped['value']);
            self::assertSame('x XYbc y', $pastedLinkedTyped['linkText']);

            $mount($page, '**[x `abc` y](https://e.com)**');
            $selectStartChar($page, 'abc', 0, 'a');
            $pastePlain($page, 'X', '**[x `Xbc` y](https://e.com)**');
            $pastedWrapped = $snapshot($page);
            self::assertSame('true', $pastedWrapped['codePressed']);
            self::assertSame('x Xbc y', $pastedWrapped['strongText']);
            self::assertSame('x Xbc y', $pastedWrapped['linkText']);
            self::assertSame('https://e.com', $pastedWrapped['linkHref']);
            self::assertSame('Xbc', $pastedWrapped['inCode']);
            self::typeText($page, 'Y');
            $pastedWrappedTyped = $snapshot($page);
            self::assertSame('**[x `XYbc` y](https://e.com)**', $pastedWrappedTyped['value']);
            self::assertSame('x XYbc y', $pastedWrappedTyped['strongText']);

            $mount($page, '**`abc`**');
            $selectEndChar($page, 'abc', 3, 'c');
            $pastePlain($page, 'X', '**`abX`**');
            $pastedWrapperEnd = $snapshot($page);
            self::assertSame(3, $pastedWrapperEnd['anchor']['offset']);
            self::assertSame('inside-code', $pastedWrapperEnd['anchor']['affinity'] ?? null);
            self::assertSame('true', $pastedWrapperEnd['codePressed']);
            self::assertSame('abX', $pastedWrapperEnd['strongText']);
            self::typeText($page, 'Y');
            self::assertSame('**`abXY`**', $snapshot($page)['value']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedNonPlainPasteInsideInlineCodePreservesContainers(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__npMount = (value) => {
        window.__npEditor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__npEditor = editor;
        window.__npControl = control;
        return true;
    };
    const codeTextNode = (editor) => {
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const node = walker.currentNode;
            if (node.nodeValue.includes('abc')
                && node.parentElement?.closest('code.wysiwyg-inline-code') !== null) {
                return node;
            }
        }
        throw new Error('Inline code text not found.');
    };
    window.__npPlace = (offset) => {
        const editor = window.__npEditor;
        editor.surface.focus();
        const node = codeTextNode(editor);
        const range = document.createRange();
        range.setStart(node, node.nodeValue.indexOf('abc') + offset);
        range.collapse(true);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const anchor = editor.getState().selection.anchor;
        return {offset: anchor.offset, affinity: anchor.affinity ?? null};
    };
    window.__npSelect = (start, end) => {
        const editor = window.__npEditor;
        editor.surface.focus();
        const node = codeTextNode(editor);
        const base = node.nodeValue.indexOf('abc');
        const range = document.createRange();
        range.setStart(node, base + start);
        range.setEnd(node, base + end);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {start: state.anchor.offset, end: state.focus.offset};
    };
    return true;
})()
JS);
            $mount = static function (CdpPage $page, string $value): void {
                self::assertTrue($page->evaluate('window.__npMount(' . json_encode($value) . ')'));
            };
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const editor = window.__npEditor;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: window.__npControl.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        codePressed: editor.element.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        anchor: editor.getState().selection.anchor,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
        inLink: element?.closest('a.wysiwyg-link')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $pasteText = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__npControl.value === ' . json_encode($expected),
                    'non-plain paste ' . json_encode($text),
                );
            };

            $link = '[x `abc` y](https://e.com)';
            $nestedLink = '**[x `abc` y](https://e.com)**';

            $mount($page, '`abc`');
            self::assertTrue($page->evaluate('window.__npPlace(0) !== null'));
            $pasteText($page, '**Z**', '`Zabc`');
            $topStart = $snapshot($page);
            self::assertSame('Zabc', $topStart['codeText']);
            self::assertSame('true', $topStart['codePressed']);
            self::assertSame('Zabc', $topStart['inCode']);
            self::assertSame(1, $topStart['anchor']['offset']);
            self::typeText($page, 'X');
            $topStartTyped = $snapshot($page);
            self::assertSame('`ZXabc`', $topStartTyped['value']);
            self::assertSame('ZXabc', $topStartTyped['inCode']);

            $mount($page, '`abc`');
            $page->evaluate('window.__npPlace(1)');
            $pasteText($page, "P\n\nQ", '`aP Qbc`');
            $topMid = $snapshot($page);
            self::assertSame('aP Qbc', $topMid['codeText']);
            self::assertSame('true', $topMid['codePressed']);
            self::assertSame('aP Qbc', $topMid['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`aP QXbc`', $snapshot($page)['value']);

            $mount($page, '`abc`');
            $selected = $page->evaluate('window.__npSelect(0, 1)');
            self::assertIsArray($selected);
            self::assertSame([0, 1], [$selected['start'], $selected['end']]);
            $pasteText($page, 'a*b*', '`abbc`');
            $topSelection = $snapshot($page);
            self::assertSame('abbc', $topSelection['codeText']);
            self::assertSame('true', $topSelection['codePressed']);
            self::assertSame('abbc', $topSelection['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`abXbc`', $snapshot($page)['value']);

            $mount($page, '`abc`');
            $page->evaluate('window.__npSelect(0, 1)');
            $pasteText($page, "P\n\nQ", '`P Qbc`');
            self::assertSame('P Qbc', $snapshot($page)['codeText']);
            self::assertSame('true', $snapshot($page)['codePressed']);

            $mount($page, $link);
            $placed = $page->evaluate('window.__npPlace(0)');
            self::assertIsArray($placed);
            self::assertSame('inside-code', $placed['affinity']);
            $pasteText($page, '**Z**', '[x `Zabc` y](https://e.com)');
            $linkStart = $snapshot($page);
            self::assertSame('Zabc', $linkStart['codeText']);
            self::assertSame('x Zabc y', $linkStart['linkText']);
            self::assertSame('https://e.com', $linkStart['linkHref']);
            self::assertSame('true', $linkStart['codePressed']);
            self::assertSame('Zabc', $linkStart['inCode']);
            self::assertSame('x Zabc y', $linkStart['inLink']);
            self::typeText($page, 'X');
            $linkStartTyped = $snapshot($page);
            self::assertSame('[x `ZXabc` y](https://e.com)', $linkStartTyped['value']);
            self::assertSame('x ZXabc y', $linkStartTyped['linkText']);

            $mount($page, $link);
            $page->evaluate('window.__npPlace(1)');
            $pasteText($page, "P\n\nQ", '[x `aP Qbc` y](https://e.com)');
            $linkMid = $snapshot($page);
            self::assertSame('aP Qbc', $linkMid['codeText']);
            self::assertSame('x aP Qbc y', $linkMid['linkText']);
            self::assertSame('https://e.com', $linkMid['linkHref']);
            self::assertSame('true', $linkMid['codePressed']);
            self::assertSame('aP Qbc', $linkMid['inCode']);
            self::typeText($page, 'X');
            self::assertSame('[x `aP QXbc` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $page->evaluate('window.__npSelect(0, 1)');
            $pasteText($page, 'a*b*', '[x `abbc` y](https://e.com)');
            $linkSelection = $snapshot($page);
            self::assertSame('abbc', $linkSelection['codeText']);
            self::assertSame('x abbc y', $linkSelection['linkText']);
            self::assertSame('https://e.com', $linkSelection['linkHref']);
            self::assertSame('true', $linkSelection['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('[x `abXbc` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $page->evaluate('window.__npSelect(0, 1)');
            $pasteText($page, '**Z**', '[x `Zbc` y](https://e.com)');
            $linkSelectionMarkdown = $snapshot($page);
            self::assertSame('Zbc', $linkSelectionMarkdown['codeText']);
            self::assertSame('x Zbc y', $linkSelectionMarkdown['linkText']);
            self::assertSame('https://e.com', $linkSelectionMarkdown['linkHref']);
            self::assertSame('true', $linkSelectionMarkdown['codePressed']);

            $mount($page, $link);
            $page->evaluate('window.__npSelect(0, 1)');
            $pasteText($page, "P\n\nQ", '[x `P Qbc` y](https://e.com)');
            $linkSelectionMultiline = $snapshot($page);
            self::assertSame('P Qbc', $linkSelectionMultiline['codeText']);
            self::assertSame('x P Qbc y', $linkSelectionMultiline['linkText']);
            self::assertSame('https://e.com', $linkSelectionMultiline['linkHref']);
            self::assertSame('true', $linkSelectionMultiline['codePressed']);

            $mount($page, $nestedLink);
            $placed = $page->evaluate('window.__npPlace(0)');
            self::assertIsArray($placed);
            self::assertSame('inside-code', $placed['affinity']);
            $pasteText($page, '**Z**', '**[x `Zabc` y](https://e.com)**');
            $nestedStart = $snapshot($page);
            self::assertSame('Zabc', $nestedStart['codeText']);
            self::assertSame('x Zabc y', $nestedStart['linkText']);
            self::assertSame('x Zabc y', $nestedStart['strongText']);
            self::assertSame('https://e.com', $nestedStart['linkHref']);
            self::assertSame('true', $nestedStart['codePressed']);
            self::assertSame('Zabc', $nestedStart['inCode']);
            self::assertSame('x Zabc y', $nestedStart['inLink']);
            self::typeText($page, 'X');
            self::assertSame('**[x `ZXabc` y](https://e.com)**', $snapshot($page)['value']);

            $mount($page, $nestedLink);
            $page->evaluate('window.__npSelect(0, 1)');
            $pasteText($page, '**Z**', '**[x `Zbc` y](https://e.com)**');
            $nestedSelectionMarkdown = $snapshot($page);
            self::assertSame('Zbc', $nestedSelectionMarkdown['codeText']);
            self::assertSame('x Zbc y', $nestedSelectionMarkdown['linkText']);
            self::assertSame('x Zbc y', $nestedSelectionMarkdown['strongText']);
            self::assertSame('https://e.com', $nestedSelectionMarkdown['linkHref']);
            self::assertSame('true', $nestedSelectionMarkdown['codePressed']);

            $mount($page, $nestedLink);
            $page->evaluate('window.__npSelect(0, 1)');
            $pasteText($page, "P\n\nQ", '**[x `P Qbc` y](https://e.com)**');
            $nestedSelectionMultiline = $snapshot($page);
            self::assertSame('P Qbc', $nestedSelectionMultiline['codeText']);
            self::assertSame('x P Qbc y', $nestedSelectionMultiline['linkText']);
            self::assertSame('x P Qbc y', $nestedSelectionMultiline['strongText']);
            self::assertSame('https://e.com', $nestedSelectionMultiline['linkHref']);
            self::assertSame('true', $nestedSelectionMultiline['codePressed']);

            $mount($page, '**`abc`**');
            $placed = $page->evaluate('window.__npPlace(0)');
            self::assertIsArray($placed);
            self::assertSame('inside-code', $placed['affinity']);
            $pasteText($page, '**Z**', '**`Zabc`**');
            $strongStart = $snapshot($page);
            self::assertSame('Zabc', $strongStart['codeText']);
            self::assertSame('Zabc', $strongStart['strongText']);
            self::assertSame('true', $strongStart['codePressed']);
            self::assertSame('Zabc', $strongStart['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**`ZXabc`**', $snapshot($page)['value']);

            $mount($page, '**`abc`**');
            $page->evaluate('window.__npPlace(1)');
            $pasteText($page, "P\n\nQ", '**`aP Qbc`**');
            $strongMid = $snapshot($page);
            self::assertSame('aP Qbc', $strongMid['codeText']);
            self::assertSame('aP Qbc', $strongMid['strongText']);
            self::assertSame('true', $strongMid['codePressed']);
            self::assertSame('aP Qbc', $strongMid['inCode']);

            $mount($page, '**`abc`**');
            $page->evaluate('window.__npSelect(0, 1)');
            $pasteText($page, 'a*b*', '**`abbc`**');
            $strongSelection = $snapshot($page);
            self::assertSame('abbc', $strongSelection['codeText']);
            self::assertSame('abbc', $strongSelection['strongText']);
            self::assertSame('true', $strongSelection['codePressed']);
            self::assertSame('abbc', $strongSelection['inCode']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedPasteInlineCodeBoundariesPreserveContainers(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__pbMount = (value) => {
        window.__pbEditor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__pbEditor = editor;
        window.__pbControl = control;
        return true;
    };
    const codeTextNode = (editor) => {
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const node = walker.currentNode;
            if (node.nodeValue.includes('abc')
                && node.parentElement?.closest('code.wysiwyg-inline-code') !== null) {
                return node;
            }
        }
        throw new Error('Inline code text not found.');
    };
    window.__pbPlace = (offset) => {
        const editor = window.__pbEditor;
        editor.surface.focus();
        const node = codeTextNode(editor);
        const range = document.createRange();
        range.setStart(node, node.nodeValue.indexOf('abc') + offset);
        range.collapse(true);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            offset: state.anchor.offset,
            affinity: state.anchor.affinity ?? null,
        };
    };
    window.__pbSelect = (start, end) => {
        const editor = window.__pbEditor;
        editor.surface.focus();
        const node = codeTextNode(editor);
        const base = node.nodeValue.indexOf('abc');
        const range = document.createRange();
        range.setStart(node, base + start);
        range.setEnd(node, base + end);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            start: state.anchor.offset,
            end: state.focus.offset,
            affinity: state.anchor.affinity ?? null,
        };
    };
    return true;
})()
JS);
            $mount = static function (CdpPage $page, string $value): void {
                self::assertTrue($page->evaluate('window.__pbMount(' . json_encode($value) . ')'));
            };
            $place = static function (CdpPage $page, int $offset): array {
                $result = $page->evaluate('window.__pbPlace(' . $offset . ')');
                self::assertIsArray($result);
                return $result;
            };
            $select = static function (CdpPage $page, int $start, int $end): array {
                $result = $page->evaluate('window.__pbSelect(' . $start . ', ' . $end . ')');
                self::assertIsArray($result);
                return $result;
            };
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const editor = window.__pbEditor;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: window.__pbControl.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        codeCount: editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkCount: editor.surface.querySelectorAll('a.wysiwyg-link').length,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        strongCount: editor.surface.querySelectorAll('strong').length,
        codePressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        anchor: editor.getState().selection.anchor,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
        inLink: element?.closest('a.wysiwyg-link')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $pasteText = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__pbPasteObserved = false;
    window.__pbEditor.surface.addEventListener(
        'paste',
        () => { window.__pbPasteObserved = true; },
        {once: true},
    );
    return true;
})()
JS));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__pbControl.value === ' . json_encode($expected)
                        . ' && window.__pbPasteObserved === true',
                    'paste ' . json_encode($text),
                );
            };

            $link = '[x `abc` y](https://e.com)';
            $nestedLink = '**[x `abc` y](https://e.com)**';

            $mount($page, '`abc`');
            $page->evaluate('window.__pbPlace(0)');
            $pasteText($page, "**Z**\n", '`Zabc`');
            $topStart = $snapshot($page);
            self::assertSame('Zabc', $topStart['codeText']);
            self::assertSame('true', $topStart['codePressed']);
            self::assertSame('Zabc', $topStart['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`ZXabc`', $snapshot($page)['value']);

            $mount($page, $link);
            $placed = $place($page, 0);
            self::assertSame(2, $placed['offset']);
            self::assertSame('inside-code', $placed['affinity']);
            $pasteText($page, "**Z**\n", '[x `Zabc` y](https://e.com)');
            $linkStart = $snapshot($page);
            self::assertSame('Zabc', $linkStart['codeText']);
            self::assertSame(1, $linkStart['codeCount']);
            self::assertSame('x Zabc y', $linkStart['linkText']);
            self::assertSame(1, $linkStart['linkCount']);
            self::assertSame('https://e.com', $linkStart['linkHref']);
            self::assertSame('true', $linkStart['codePressed']);
            self::assertSame('Zabc', $linkStart['inCode']);
            self::assertSame('x Zabc y', $linkStart['inLink']);
            self::typeText($page, 'X');
            self::assertSame('[x `ZXabc` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $place($page, 0);
            $pasteText($page, "Z\n", '[x `Zabc` y](https://e.com)');
            $linkStartPlain = $snapshot($page);
            self::assertSame('Zabc', $linkStartPlain['codeText']);
            self::assertSame('true', $linkStartPlain['codePressed']);
            self::assertSame('Zabc', $linkStartPlain['inCode']);
            self::assertSame('x Zabc y', $linkStartPlain['inLink']);

            $mount($page, $link);
            $place($page, 1);
            $pasteText($page, "P\n\nQ\n", '[x `aP Qbc` y](https://e.com)');
            $linkMid = $snapshot($page);
            self::assertSame('aP Qbc', $linkMid['codeText']);
            self::assertSame('x aP Qbc y', $linkMid['linkText']);
            self::assertSame('https://e.com', $linkMid['linkHref']);
            self::assertSame('true', $linkMid['codePressed']);
            self::assertSame('aP Qbc', $linkMid['inCode']);
            self::typeText($page, 'X');
            self::assertSame('[x `aP QXbc` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $nestedLink);
            $place($page, 0);
            $pasteText($page, "**Z**\n", '**[x `Zabc` y](https://e.com)**');
            $nestedStart = $snapshot($page);
            self::assertSame('Zabc', $nestedStart['codeText']);
            self::assertSame('x Zabc y', $nestedStart['linkText']);
            self::assertSame('x Zabc y', $nestedStart['strongText']);
            self::assertSame('https://e.com', $nestedStart['linkHref']);
            self::assertSame('true', $nestedStart['codePressed']);
            self::assertSame('Zabc', $nestedStart['inCode']);
            self::assertSame('x Zabc y', $nestedStart['inLink']);

            $mount($page, '**`abc`**');
            $place($page, 0);
            $pasteText($page, "**Z**\n", '**`Zabc`**');
            $strongStart = $snapshot($page);
            self::assertSame('Zabc', $strongStart['codeText']);
            self::assertSame('Zabc', $strongStart['strongText']);
            self::assertSame('true', $strongStart['codePressed']);
            self::assertSame('Zabc', $strongStart['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**`ZXabc`**', $snapshot($page)['value']);

            foreach (["\n", "\n\n", "   "] as $blank) {
                $mount($page, $link);
                $place($page, 0);
                $pasteText($page, $blank, $link);
                $blankSnapshot = $snapshot($page);
                self::assertSame('abc', $blankSnapshot['codeText']);
                self::assertSame(1, $blankSnapshot['codeCount']);
                self::assertSame('x abc y', $blankSnapshot['linkText']);
                self::assertSame(1, $blankSnapshot['linkCount']);
                self::assertSame('true', $blankSnapshot['codePressed']);
                self::assertSame('abc', $blankSnapshot['inCode']);
                self::assertSame('x abc y', $blankSnapshot['inLink']);
                self::assertSame(2, $blankSnapshot['anchor']['offset']);
                self::assertSame('inside-code', $blankSnapshot['anchor']['affinity'] ?? null);
                self::typeText($page, 'X');
                self::assertSame('[x `Xabc` y](https://e.com)', $snapshot($page)['value']);
            }

            $mount($page, $link);
            $selected = $select($page, 0, 3);
            self::assertSame([2, 5], [$selected['start'], $selected['end']]);
            self::assertSame('inside-code', $selected['affinity']);
            $pasteText($page, '**Z**', '[x `Z` y](https://e.com)');
            $linkWhole = $snapshot($page);
            self::assertSame('Z', $linkWhole['codeText']);
            self::assertSame(1, $linkWhole['codeCount']);
            self::assertSame('x Z y', $linkWhole['linkText']);
            self::assertSame(1, $linkWhole['linkCount']);
            self::assertSame('https://e.com', $linkWhole['linkHref']);
            self::assertSame('true', $linkWhole['codePressed']);
            self::assertSame('Z', $linkWhole['inCode']);
            self::assertSame('x Z y', $linkWhole['inLink']);
            self::assertSame('inside-code', $linkWhole['anchor']['affinity'] ?? null);
            self::assertSame(0, $linkWhole['strongCount']);
            self::typeText($page, 'X');
            self::assertSame('[x `ZX` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $select($page, 0, 3);
            $pasteText($page, "P\n\nQ", '[x `P Q` y](https://e.com)');
            $linkWholeMultiline = $snapshot($page);
            self::assertSame('P Q', $linkWholeMultiline['codeText']);
            self::assertSame('x P Q y', $linkWholeMultiline['linkText']);
            self::assertSame('https://e.com', $linkWholeMultiline['linkHref']);
            self::assertSame('true', $linkWholeMultiline['codePressed']);
            self::assertSame('P Q', $linkWholeMultiline['inCode']);
            self::assertSame(1, $linkWholeMultiline['linkCount']);
            self::typeText($page, 'X');
            self::assertSame('[x `P QX` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $nestedLink);
            $select($page, 0, 3);
            $pasteText($page, '**Z**', '**[x `Z` y](https://e.com)**');
            $nestedWhole = $snapshot($page);
            self::assertSame('Z', $nestedWhole['codeText']);
            self::assertSame('x Z y', $nestedWhole['strongText']);
            self::assertSame('x Z y', $nestedWhole['linkText']);
            self::assertSame('https://e.com', $nestedWhole['linkHref']);
            self::assertSame('true', $nestedWhole['codePressed']);
            self::assertSame('Z', $nestedWhole['inCode']);
            self::assertSame(1, $nestedWhole['linkCount']);
            self::assertSame(1, $nestedWhole['strongCount']);
            self::typeText($page, 'X');
            self::assertSame('**[x `ZX` y](https://e.com)**', $snapshot($page)['value']);

            $mount($page, $nestedLink);
            $select($page, 0, 3);
            $pasteText($page, "P\n\nQ", '**[x `P Q` y](https://e.com)**');
            $nestedWholeMultiline = $snapshot($page);
            self::assertSame('P Q', $nestedWholeMultiline['codeText']);
            self::assertSame('x P Q y', $nestedWholeMultiline['strongText']);
            self::assertSame('x P Q y', $nestedWholeMultiline['linkText']);
            self::assertSame('true', $nestedWholeMultiline['codePressed']);
            self::assertSame('P Q', $nestedWholeMultiline['inCode']);
            self::assertSame(1, $nestedWholeMultiline['linkCount']);
            self::assertSame(1, $nestedWholeMultiline['strongCount']);
            self::typeText($page, 'X');
            self::assertSame('**[x `P QX` y](https://e.com)**', $snapshot($page)['value']);

            $mount($page, '**`abc`**');
            $select($page, 0, 3);
            $pasteText($page, "P\n\nQ", '**`P Q`**');
            $strongWhole = $snapshot($page);
            self::assertSame('P Q', $strongWhole['codeText']);
            self::assertSame('P Q', $strongWhole['strongText']);
            self::assertSame('true', $strongWhole['codePressed']);
            self::assertSame('P Q', $strongWhole['inCode']);
            self::assertSame(1, $strongWhole['strongCount']);
            self::typeText($page, 'X');
            self::assertSame('**`P QX`**', $snapshot($page)['value']);

            $mount($page, '`abc`');
            $select($page, 0, 3);
            $pasteText($page, 'a*b*', '`ab`');
            $topWhole = $snapshot($page);
            self::assertSame('ab', $topWhole['codeText']);
            self::assertSame('true', $topWhole['codePressed']);
            self::assertSame('ab', $topWhole['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`abX`', $snapshot($page)['value']);

            $mount($page, $link);
            $placed = $place($page, 3);
            self::assertSame(5, $placed['offset']);
            self::assertSame('inside-code', $placed['affinity']);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            self::assertSame('false', $snapshot($page)['codePressed']);
            self::assertNull($snapshot($page)['anchor']['affinity'] ?? null);
            $pasteText($page, '**Z**', '[x `abc`**Z** y](https://e.com)');
            $linkEndOutside = $snapshot($page);
            self::assertSame('abc', $linkEndOutside['codeText']);
            self::assertSame(1, $linkEndOutside['codeCount']);
            self::assertSame('x abcZ y', $linkEndOutside['linkText']);
            self::assertSame(1, $linkEndOutside['linkCount']);
            self::assertSame('https://e.com', $linkEndOutside['linkHref']);
            self::assertSame('Z', $linkEndOutside['strongText']);
            self::assertSame('false', $linkEndOutside['codePressed']);
            self::assertNull($linkEndOutside['inCode']);
            self::assertSame('x abcZ y', $linkEndOutside['inLink']);
            self::assertNull($linkEndOutside['anchor']['affinity'] ?? null);
            self::typeText($page, 'X');
            self::assertSame('[x `abc`**Z**X y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $place($page, 3);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $pasteText($page, "P\n\nQ", '[x `abc`P Q y](https://e.com)');
            $linkEndMultiline = $snapshot($page);
            self::assertSame('abc', $linkEndMultiline['codeText']);
            self::assertSame('x abcP Q y', $linkEndMultiline['linkText']);
            self::assertSame(1, $linkEndMultiline['linkCount']);
            self::assertSame('false', $linkEndMultiline['codePressed']);
            self::assertNull($linkEndMultiline['inCode']);
            self::assertSame('x abcP Q y', $linkEndMultiline['inLink']);
            self::typeText($page, 'X');
            self::assertSame('[x `abc`P QX y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $place($page, 3);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $pasteText($page, "**Z**\n", '[x `abc`**Z** y](https://e.com)');
            $linkEndTrailing = $snapshot($page);
            self::assertSame('abc', $linkEndTrailing['codeText']);
            self::assertSame('x abcZ y', $linkEndTrailing['linkText']);
            self::assertSame(1, $linkEndTrailing['linkCount']);
            self::assertSame('false', $linkEndTrailing['codePressed']);
            self::assertNull($linkEndTrailing['inCode']);

            $mount($page, $link);
            $place($page, 0);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::assertSame('false', $snapshot($page)['codePressed']);
            self::assertNull($snapshot($page)['anchor']['affinity'] ?? null);
            $pasteText($page, '**Z**', '[x **Z**`abc` y](https://e.com)');
            $linkStartOutside = $snapshot($page);
            self::assertSame('abc', $linkStartOutside['codeText']);
            self::assertSame('x Zabc y', $linkStartOutside['linkText']);
            self::assertSame(1, $linkStartOutside['linkCount']);
            self::assertSame('Z', $linkStartOutside['strongText']);
            self::assertSame('false', $linkStartOutside['codePressed']);
            self::assertNull($linkStartOutside['inCode']);
            self::assertSame('x Zabc y', $linkStartOutside['inLink']);
            self::typeText($page, 'X');
            self::assertSame('[x **Z**X`abc` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $place($page, 0);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            $pasteText($page, "P\n\nQ", '[x P Q`abc` y](https://e.com)');
            $linkStartMultiline = $snapshot($page);
            self::assertSame('abc', $linkStartMultiline['codeText']);
            self::assertSame('x P Qabc y', $linkStartMultiline['linkText']);
            self::assertSame(1, $linkStartMultiline['linkCount']);
            self::assertSame('https://e.com', $linkStartMultiline['linkHref']);
            self::assertSame('false', $linkStartMultiline['codePressed']);
            self::assertNull($linkStartMultiline['inCode']);
            self::typeText($page, 'X');
            self::assertSame('[x P QX`abc` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $nestedLink);
            $place($page, 3);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $pasteText($page, '**Z**', '**[x `abc`**Z** y](https://e.com)**');
            $nestedEndOutside = $snapshot($page);
            self::assertSame('abc', $nestedEndOutside['codeText']);
            self::assertSame('x abcZ y', $nestedEndOutside['strongText']);
            self::assertSame('x abcZ y', $nestedEndOutside['linkText']);
            self::assertSame('https://e.com', $nestedEndOutside['linkHref']);
            self::assertSame('false', $nestedEndOutside['codePressed']);
            self::assertNull($nestedEndOutside['inCode']);
            self::assertSame('x abcZ y', $nestedEndOutside['inLink']);
            self::assertSame(1, $nestedEndOutside['linkCount']);
            self::assertSame(2, $nestedEndOutside['strongCount']);

            $mount($page, $nestedLink);
            $place($page, 3);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $pasteText($page, "P\n\nQ", '**[x `abc`P Q y](https://e.com)**');
            $nestedEndMultiline = $snapshot($page);
            self::assertSame('abc', $nestedEndMultiline['codeText']);
            self::assertSame('x abcP Q y', $nestedEndMultiline['strongText']);
            self::assertSame('x abcP Q y', $nestedEndMultiline['linkText']);
            self::assertSame('false', $nestedEndMultiline['codePressed']);
            self::assertNull($nestedEndMultiline['inCode']);
            self::assertSame(1, $nestedEndMultiline['linkCount']);
            self::assertSame(1, $nestedEndMultiline['strongCount']);
            self::typeText($page, 'X');
            self::assertSame('**[x `abc`P QX y](https://e.com)**', $snapshot($page)['value']);

            $mount($page, '**`abc`**');
            $place($page, 3);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $pasteText($page, '**Z**', '**`abc`Z**');
            $strongEndOutside = $snapshot($page);
            self::assertSame('abc', $strongEndOutside['codeText']);
            self::assertSame('abcZ', $strongEndOutside['strongText']);
            self::assertSame('false', $strongEndOutside['codePressed']);
            self::assertNull($strongEndOutside['inCode']);
            self::assertSame(1, $strongEndOutside['strongCount']);
            self::typeText($page, 'X');
            self::assertSame('**`abc`Z**X', $snapshot($page)['value']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedPasteInlineCodeMultilineAndLinkBoundaries(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__mbMount = (value) => {
        window.__mbEditor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__mbEditor = editor;
        window.__mbControl = control;
        return true;
    };
    const codeTextNode = (editor) => {
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const node = walker.currentNode;
            if (node.nodeValue.includes('abc')
                && node.parentElement?.closest('code.wysiwyg-inline-code') !== null) {
                return node;
            }
        }
        throw new Error('Inline code text not found.');
    };
    window.__mbPlace = (offset) => {
        const editor = window.__mbEditor;
        editor.surface.focus();
        const node = codeTextNode(editor);
        const range = document.createRange();
        range.setStart(node, node.nodeValue.indexOf('abc') + offset);
        range.collapse(true);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            offset: state.anchor.offset,
            affinity: state.anchor.affinity ?? null,
        };
    };
    return true;
})()
JS);
            $mount = static function (CdpPage $page, string $value): void {
                self::assertTrue($page->evaluate('window.__mbMount(' . json_encode($value) . ')'));
            };
            $place = static function (CdpPage $page, int $offset): array {
                $result = $page->evaluate('window.__mbPlace(' . $offset . ')');
                self::assertIsArray($result);
                return $result;
            };
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const editor = window.__mbEditor;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: window.__mbControl.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        codeCount: editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkCount: editor.surface.querySelectorAll('a.wysiwyg-link').length,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        nestedLinkCount: editor.surface.querySelectorAll('a.wysiwyg-link a').length,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        strongCount: editor.surface.querySelectorAll('strong').length,
        listCount: editor.surface.querySelectorAll('ul, ol').length,
        quoteCount: editor.surface.querySelectorAll('blockquote').length,
        codePressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        anchor: editor.getState().selection.anchor,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
        inLink: element?.closest('a.wysiwyg-link')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $exitAt = static function (
                CdpPage $page,
                string $side,
            ) use ($place, $snapshot): array {
                $placed = $place($page, $side === 'end' ? 3 : 0);
                self::assertSame('inside-code', $placed['affinity']);
                if ($side === 'end') {
                    self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
                } else {
                    self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
                }
                $state = $snapshot($page);
                self::assertSame('false', $state['codePressed']);
                self::assertNull($state['anchor']['affinity'] ?? null);
                return $state;
            };
            $pasteText = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__mbPasteObserved = false;
    window.__mbEditor.surface.addEventListener(
        'paste',
        () => { window.__mbPasteObserved = true; },
        {once: true},
    );
    return true;
})()
JS));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__mbControl.value === ' . json_encode($expected)
                        . ' && window.__mbPasteObserved === true',
                    'paste ' . json_encode($text),
                );
            };

            $link = '[x `abc` y](https://e.com)';
            $nestedLink = '**[x `abc` y](https://e.com)**';
            $listLink = '- [x `abc` y](https://e.com)';
            $nestedListLink = "- one\n  - [x `abc` y](https://e.com)";
            $quoteLink = '> [x `abc` y](https://e.com)';
            $hardBreak = 'P' . chr(92) . "\nQ";

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText($page, "P\nQ", '[x `abc`P Q y](https://e.com)');
            $linkSoft = $snapshot($page);
            self::assertSame('abc', $linkSoft['codeText']);
            self::assertSame(1, $linkSoft['codeCount']);
            self::assertSame('x abcP Q y', $linkSoft['linkText']);
            self::assertSame(1, $linkSoft['linkCount']);
            self::assertSame(0, $linkSoft['nestedLinkCount']);
            self::assertSame('https://e.com', $linkSoft['linkHref']);
            self::assertSame('false', $linkSoft['codePressed']);
            self::assertNull($linkSoft['inCode']);
            self::assertSame('x abcP Q y', $linkSoft['inLink']);
            self::typeText($page, 'X');
            self::assertSame('[x `abc`P QX y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $exitAt($page, 'start');
            $pasteText($page, "P\nQ", '[x P Q`abc` y](https://e.com)');
            $linkStartSoft = $snapshot($page);
            self::assertSame('abc', $linkStartSoft['codeText']);
            self::assertSame('x P Qabc y', $linkStartSoft['linkText']);
            self::assertSame(1, $linkStartSoft['linkCount']);
            self::assertSame(0, $linkStartSoft['nestedLinkCount']);
            self::assertSame('false', $linkStartSoft['codePressed']);
            self::assertNull($linkStartSoft['inCode']);
            self::typeText($page, 'X');
            self::assertSame('[x P QX`abc` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText($page, $hardBreak, '[x `abc`P Q y](https://e.com)');
            $linkHard = $snapshot($page);
            self::assertSame('abc', $linkHard['codeText']);
            self::assertSame('x abcP Q y', $linkHard['linkText']);
            self::assertSame(1, $linkHard['linkCount']);
            self::assertSame(0, $linkHard['nestedLinkCount']);
            self::assertSame('false', $linkHard['codePressed']);
            self::assertNull($linkHard['inCode']);

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText($page, "**P**\nQ", '[x `abc`P Q y](https://e.com)');
            $linkFormatted = $snapshot($page);
            self::assertSame('abc', $linkFormatted['codeText']);
            self::assertSame('x abcP Q y', $linkFormatted['linkText']);
            self::assertSame(1, $linkFormatted['linkCount']);
            self::assertSame(0, $linkFormatted['strongCount']);
            self::assertSame('false', $linkFormatted['codePressed']);
            self::assertNull($linkFormatted['inCode']);

            $mount($page, $nestedLink);
            $exitAt($page, 'end');
            $pasteText($page, "P\nQ", '**[x `abc`P Q y](https://e.com)**');
            $nestedSoft = $snapshot($page);
            self::assertSame('abc', $nestedSoft['codeText']);
            self::assertSame('x abcP Q y', $nestedSoft['strongText']);
            self::assertSame('x abcP Q y', $nestedSoft['linkText']);
            self::assertSame('https://e.com', $nestedSoft['linkHref']);
            self::assertSame(1, $nestedSoft['strongCount']);
            self::assertSame(1, $nestedSoft['linkCount']);
            self::assertSame('false', $nestedSoft['codePressed']);
            self::assertNull($nestedSoft['inCode']);
            self::assertSame('x abcP Q y', $nestedSoft['inLink']);
            self::typeText($page, 'X');
            self::assertSame('**[x `abc`P QX y](https://e.com)**', $snapshot($page)['value']);

            $mount($page, $nestedLink);
            $exitAt($page, 'start');
            $pasteText($page, "**P**\nQ", '**[x P Q`abc` y](https://e.com)**');
            $nestedFormatted = $snapshot($page);
            self::assertSame('abc', $nestedFormatted['codeText']);
            self::assertSame('x P Qabc y', $nestedFormatted['strongText']);
            self::assertSame('x P Qabc y', $nestedFormatted['linkText']);
            self::assertSame(1, $nestedFormatted['strongCount']);
            self::assertSame(1, $nestedFormatted['linkCount']);
            self::assertSame('false', $nestedFormatted['codePressed']);
            self::assertNull($nestedFormatted['inCode']);

            $mount($page, '**x `abc` y**');
            $exitAt($page, 'end');
            $pasteText($page, "P\nQ", '**x `abc`P Q y**');
            $wrapperSoft = $snapshot($page);
            self::assertSame('abc', $wrapperSoft['codeText']);
            self::assertSame('x abcP Q y', $wrapperSoft['strongText']);
            self::assertSame(1, $wrapperSoft['strongCount']);
            self::assertSame(0, $wrapperSoft['linkCount']);
            self::assertSame('false', $wrapperSoft['codePressed']);
            self::assertNull($wrapperSoft['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**x `abc`P QX y**', $snapshot($page)['value']);

            $mount($page, '**x `abc` y**');
            $exitAt($page, 'start');
            $pasteText($page, $hardBreak, '**x P Q`abc` y**');
            $wrapperHard = $snapshot($page);
            self::assertSame('abc', $wrapperHard['codeText']);
            self::assertSame('x P Qabc y', $wrapperHard['strongText']);
            self::assertSame(1, $wrapperHard['strongCount']);
            self::assertSame('false', $wrapperHard['codePressed']);
            self::assertNull($wrapperHard['inCode']);

            $mount($page, $listLink);
            $exitAt($page, 'end');
            $pasteText($page, "P\nQ", '- [x `abc`P Q y](https://e.com)');
            $listSoft = $snapshot($page);
            self::assertSame('abc', $listSoft['codeText']);
            self::assertSame('x abcP Q y', $listSoft['linkText']);
            self::assertSame(1, $listSoft['linkCount']);
            self::assertSame(1, $listSoft['listCount']);
            self::assertSame('false', $listSoft['codePressed']);
            self::assertNull($listSoft['inCode']);
            self::typeText($page, 'X');
            self::assertSame('- [x `abc`P QX y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $quoteLink);
            $exitAt($page, 'end');
            $pasteText($page, $hardBreak, '> [x `abc`P Q y](https://e.com)');
            $quoteHard = $snapshot($page);
            self::assertSame('abc', $quoteHard['codeText']);
            self::assertSame('x abcP Q y', $quoteHard['linkText']);
            self::assertSame(1, $quoteHard['linkCount']);
            self::assertSame(1, $quoteHard['quoteCount']);
            self::assertSame('false', $quoteHard['codePressed']);
            self::assertNull($quoteHard['inCode']);
            self::typeText($page, 'X');
            self::assertSame('> [x `abc`P QX y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $nestedListLink);
            $exitAt($page, 'end');
            $pasteText($page, "**P**\nQ", "- one\n  - [x `abc`P Q y](https://e.com)");
            $nestedListSoft = $snapshot($page);
            self::assertSame('abc', $nestedListSoft['codeText']);
            self::assertSame('x abcP Q y', $nestedListSoft['linkText']);
            self::assertSame(1, $nestedListSoft['linkCount']);
            self::assertSame(2, $nestedListSoft['listCount']);
            self::assertSame('false', $nestedListSoft['codePressed']);
            self::assertNull($nestedListSoft['inCode']);
            self::assertSame('x abcP Q y', $nestedListSoft['inLink']);

            $mount($page, '- **x `abc` y**');
            $exitAt($page, 'end');
            $pasteText($page, "**P**\nQ", '- **x `abc`P Q y**');
            $listWrapper = $snapshot($page);
            self::assertSame('abc', $listWrapper['codeText']);
            self::assertSame('x abcP Q y', $listWrapper['strongText']);
            self::assertSame(1, $listWrapper['strongCount']);
            self::assertSame(1, $listWrapper['listCount']);
            self::assertSame('false', $listWrapper['codePressed']);
            self::assertNull($listWrapper['inCode']);

            $mount($page, '> **x `abc` y**');
            $exitAt($page, 'start');
            $pasteText($page, $hardBreak, '> **x P Q`abc` y**');
            $quoteWrapper = $snapshot($page);
            self::assertSame('abc', $quoteWrapper['codeText']);
            self::assertSame('x P Qabc y', $quoteWrapper['strongText']);
            self::assertSame(1, $quoteWrapper['strongCount']);
            self::assertSame(1, $quoteWrapper['quoteCount']);
            self::assertSame('false', $quoteWrapper['codePressed']);
            self::assertNull($quoteWrapper['inCode']);

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText($page, '[Z](https://x.com)', '[x `abc`Z y](https://e.com)');
            $linkPastedLink = $snapshot($page);
            self::assertSame('abc', $linkPastedLink['codeText']);
            self::assertSame('x abcZ y', $linkPastedLink['linkText']);
            self::assertSame(1, $linkPastedLink['linkCount']);
            self::assertSame(0, $linkPastedLink['nestedLinkCount']);
            self::assertSame('https://e.com', $linkPastedLink['linkHref']);
            self::assertSame('false', $linkPastedLink['codePressed']);
            self::assertNull($linkPastedLink['inCode']);
            self::assertSame('x abcZ y', $linkPastedLink['inLink']);
            self::typeText($page, 'X');
            self::assertSame('[x `abc`ZX y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $link);
            $exitAt($page, 'start');
            $pasteText($page, '[Z](https://x.com)', '[x Z`abc` y](https://e.com)');
            $linkStartPastedLink = $snapshot($page);
            self::assertSame('abc', $linkStartPastedLink['codeText']);
            self::assertSame('x Zabc y', $linkStartPastedLink['linkText']);
            self::assertSame(1, $linkStartPastedLink['linkCount']);
            self::assertSame(0, $linkStartPastedLink['nestedLinkCount']);
            self::assertSame('https://e.com', $linkStartPastedLink['linkHref']);
            self::assertSame('false', $linkStartPastedLink['codePressed']);
            self::assertNull($linkStartPastedLink['inCode']);
            self::typeText($page, 'X');
            self::assertSame('[x ZX`abc` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $nestedLink);
            $exitAt($page, 'end');
            $pasteText($page, '[Z](https://x.com)', '**[x `abc`Z y](https://e.com)**');
            $nestedPastedLink = $snapshot($page);
            self::assertSame('abc', $nestedPastedLink['codeText']);
            self::assertSame('x abcZ y', $nestedPastedLink['strongText']);
            self::assertSame('x abcZ y', $nestedPastedLink['linkText']);
            self::assertSame('https://e.com', $nestedPastedLink['linkHref']);
            self::assertSame(1, $nestedPastedLink['strongCount']);
            self::assertSame(1, $nestedPastedLink['linkCount']);
            self::assertSame(0, $nestedPastedLink['nestedLinkCount']);
            self::assertSame('false', $nestedPastedLink['codePressed']);
            self::assertNull($nestedPastedLink['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**[x `abc`ZX y](https://e.com)**', $snapshot($page)['value']);

            $mount($page, $nestedLink);
            $exitAt($page, 'start');
            $pasteText($page, '[Z](https://x.com)', '**[x Z`abc` y](https://e.com)**');
            $nestedStartPastedLink = $snapshot($page);
            self::assertSame('abc', $nestedStartPastedLink['codeText']);
            self::assertSame('x Zabc y', $nestedStartPastedLink['strongText']);
            self::assertSame('x Zabc y', $nestedStartPastedLink['linkText']);
            self::assertSame(1, $nestedStartPastedLink['linkCount']);
            self::assertSame(0, $nestedStartPastedLink['nestedLinkCount']);
            self::assertSame('false', $nestedStartPastedLink['codePressed']);
            self::assertNull($nestedStartPastedLink['inCode']);

            $mount($page, $listLink);
            $exitAt($page, 'end');
            $pasteText($page, '[Z](https://x.com)', '- [x `abc`Z y](https://e.com)');
            $listPastedLink = $snapshot($page);
            self::assertSame('abc', $listPastedLink['codeText']);
            self::assertSame('x abcZ y', $listPastedLink['linkText']);
            self::assertSame(1, $listPastedLink['linkCount']);
            self::assertSame(0, $listPastedLink['nestedLinkCount']);
            self::assertSame(1, $listPastedLink['listCount']);
            self::assertSame('https://e.com', $listPastedLink['linkHref']);
            self::assertSame('false', $listPastedLink['codePressed']);
            self::assertNull($listPastedLink['inCode']);
            self::typeText($page, 'X');
            self::assertSame('- [x `abc`ZX y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $quoteLink);
            $exitAt($page, 'start');
            $pasteText($page, '[Z](https://x.com)', '> [x Z`abc` y](https://e.com)');
            $quotePastedLink = $snapshot($page);
            self::assertSame('abc', $quotePastedLink['codeText']);
            self::assertSame('x Zabc y', $quotePastedLink['linkText']);
            self::assertSame(1, $quotePastedLink['linkCount']);
            self::assertSame(0, $quotePastedLink['nestedLinkCount']);
            self::assertSame(1, $quotePastedLink['quoteCount']);
            self::assertSame('https://e.com', $quotePastedLink['linkHref']);
            self::assertSame('false', $quotePastedLink['codePressed']);
            self::assertNull($quotePastedLink['inCode']);
            self::typeText($page, 'X');
            self::assertSame('> [x ZX`abc` y](https://e.com)', $snapshot($page)['value']);

            $mount($page, $nestedListLink);
            $exitAt($page, 'end');
            $pasteText(
                $page,
                '[Z](https://x.com)',
                "- one\n  - [x `abc`Z y](https://e.com)",
            );
            $nestedListPastedLink = $snapshot($page);
            self::assertSame('abc', $nestedListPastedLink['codeText']);
            self::assertSame('x abcZ y', $nestedListPastedLink['linkText']);
            self::assertSame(1, $nestedListPastedLink['linkCount']);
            self::assertSame(0, $nestedListPastedLink['nestedLinkCount']);
            self::assertSame(2, $nestedListPastedLink['listCount']);
            self::assertSame('https://e.com', $nestedListPastedLink['linkHref']);
            self::assertSame('false', $nestedListPastedLink['codePressed']);
            self::assertNull($nestedListPastedLink['inCode']);
            self::typeText($page, 'X');
            self::assertSame(
                "- one\n  - [x `abc`ZX y](https://e.com)",
                $snapshot($page)['value'],
            );
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedPasteInlineCodeLiteralMarkdownBoundaries(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__mlMount = (value) => {
        window.__mlEditor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__mlEditor = editor;
        window.__mlControl = control;
        return true;
    };
    const codeTextNode = (editor) => {
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const node = walker.currentNode;
            if (node.nodeValue.includes('abc')
                && node.parentElement?.closest('code.wysiwyg-inline-code') !== null) {
                return node;
            }
        }
        throw new Error('Inline code text not found.');
    };
    window.__mlPlace = (offset) => {
        const editor = window.__mlEditor;
        editor.surface.focus();
        const node = codeTextNode(editor);
        const range = document.createRange();
        range.setStart(node, node.nodeValue.indexOf('abc') + offset);
        range.collapse(true);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            offset: state.anchor.offset,
            affinity: state.anchor.affinity ?? null,
        };
    };
    return true;
})()
JS);
            $mount = static function (CdpPage $page, string $value): void {
                self::assertTrue($page->evaluate('window.__mlMount(' . json_encode($value) . ')'));
            };
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const editor = window.__mlEditor;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: window.__mlControl.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        codeCount: editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkCount: editor.surface.querySelectorAll('a.wysiwyg-link').length,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        nestedLinkCount: editor.surface.querySelectorAll('a.wysiwyg-link a').length,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        strongCount: editor.surface.querySelectorAll('strong').length,
        emCount: editor.surface.querySelectorAll('em').length,
        codePressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        anchor: editor.getState().selection.anchor,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
        inLink: element?.closest('a.wysiwyg-link')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $exitAt = static function (CdpPage $page, string $side) use ($snapshot): array {
                $offset = $side === 'end' ? 3 : 0;
                $placed = $page->evaluate('window.__mlPlace(' . $offset . ')');
                self::assertIsArray($placed);
                self::assertSame('inside-code', $placed['affinity']);
                if ($side === 'end') {
                    self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
                } else {
                    self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
                }
                $state = $snapshot($page);
                self::assertSame('false', $state['codePressed']);
                self::assertNull($state['anchor']['affinity'] ?? null);
                return $state;
            };
            $pasteText = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__mlPasteObserved = false;
    window.__mlEditor.surface.addEventListener(
        'paste',
        () => { window.__mlPasteObserved = true; },
        {once: true},
    );
    return true;
})()
JS));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__mlControl.value === ' . json_encode($expected)
                        . ' && window.__mlPasteObserved === true',
                    'paste ' . json_encode($text),
                );
            };

            $link = '[x `abc` y](https://e.com)';
            $nestedLink = '**[x `abc` y](https://e.com)**';
            $splitLink = "[Z\nQ](https://x.com)";
            $splitLinkHard = '[Z' . chr(92) . "\nQ](https://x.com)";
            $codeLink = "[`P\nQ`](https://x.com)";
            $splitStrongLink = "[**Z**\nQ](https://x.com)";

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText(
                $page,
                $splitLink,
                '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            );
            $literalLink = $snapshot($page);
            self::assertSame('abc', $literalLink['codeText']);
            self::assertSame(1, $literalLink['codeCount']);
            self::assertSame('x abc[Z Q](https://x.com) y', $literalLink['linkText']);
            self::assertSame(1, $literalLink['linkCount']);
            self::assertSame(0, $literalLink['nestedLinkCount']);
            self::assertSame('https://e.com', $literalLink['linkHref']);
            self::assertSame(0, $literalLink['strongCount']);
            self::assertSame(0, $literalLink['emCount']);
            self::assertSame('false', $literalLink['codePressed']);
            self::assertNull($literalLink['inCode']);
            self::typeText($page, 'X');
            self::assertSame(
                '[x `abc`\\[Z Q\\](https://x.com)X y](https://e.com)',
                $snapshot($page)['value'],
            );

            $mount($page, $link);
            $exitAt($page, 'start');
            $pasteText(
                $page,
                $splitLink,
                '[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
            );
            $literalStart = $snapshot($page);
            self::assertSame('abc', $literalStart['codeText']);
            self::assertSame('x [Z Q](https://x.com)abc y', $literalStart['linkText']);
            self::assertSame(1, $literalStart['linkCount']);
            self::assertSame(0, $literalStart['nestedLinkCount']);
            self::assertSame('false', $literalStart['codePressed']);
            self::assertNull($literalStart['inCode']);

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText(
                $page,
                $splitLinkHard,
                '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            );
            $literalHard = $snapshot($page);
            self::assertSame('abc', $literalHard['codeText']);
            self::assertSame('x abc[Z Q](https://x.com) y', $literalHard['linkText']);
            self::assertSame(1, $literalHard['linkCount']);
            self::assertSame(0, $literalHard['nestedLinkCount']);

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText(
                $page,
                $codeLink,
                '[x `abc`\\[\\`P Q\\`\\](https://x.com) y](https://e.com)',
            );
            $literalCodeLink = $snapshot($page);
            self::assertSame('abc', $literalCodeLink['codeText']);
            self::assertSame(1, $literalCodeLink['codeCount']);
            self::assertSame('x abc[`P Q`](https://x.com) y', $literalCodeLink['linkText']);
            self::assertSame(1, $literalCodeLink['linkCount']);
            self::assertSame(0, $literalCodeLink['nestedLinkCount']);
            self::assertSame(0, $literalCodeLink['strongCount']);
            self::assertSame(0, $literalCodeLink['emCount']);
            self::assertSame('false', $literalCodeLink['codePressed']);
            self::assertNull($literalCodeLink['inCode']);

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText(
                $page,
                "**P\nQ**",
                '[x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
            );
            $literalStrong = $snapshot($page);
            self::assertSame('x abc**P Q** y', $literalStrong['linkText']);
            self::assertSame(1, $literalStrong['linkCount']);
            self::assertSame(0, $literalStrong['strongCount']);
            self::assertSame(0, $literalStrong['emCount']);
            self::assertSame(0, $literalStrong['nestedLinkCount']);
            self::assertSame('false', $literalStrong['codePressed']);
            self::assertNull($literalStrong['inCode']);

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText(
                $page,
                "*P\nQ*",
                '[x `abc`\\*P Q\\* y](https://e.com)',
            );
            $literalEmphasis = $snapshot($page);
            self::assertSame('x abc*P Q* y', $literalEmphasis['linkText']);
            self::assertSame(1, $literalEmphasis['linkCount']);
            self::assertSame(0, $literalEmphasis['strongCount']);
            self::assertSame(0, $literalEmphasis['emCount']);
            self::assertSame('false', $literalEmphasis['codePressed']);

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText(
                $page,
                "![P\nQ](https://x.com/p.png)",
                '[x `abc`!\\[P Q\\](https://x.com/p.png) y](https://e.com)',
            );
            $literalImage = $snapshot($page);
            self::assertSame('abc', $literalImage['codeText']);
            self::assertSame('x abc![P Q](https://x.com/p.png) y', $literalImage['linkText']);
            self::assertSame(1, $literalImage['linkCount']);
            self::assertSame(0, $literalImage['nestedLinkCount']);
            self::assertSame(0, $literalImage['strongCount']);
            self::assertSame(0, $literalImage['emCount']);

            $mount($page, $link);
            $exitAt($page, 'end');
            $pasteText(
                $page,
                $splitStrongLink,
                '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            );
            $literalFormattedLink = $snapshot($page);
            self::assertSame('x abc[Z Q](https://x.com) y', $literalFormattedLink['linkText']);
            self::assertSame(1, $literalFormattedLink['linkCount']);
            self::assertSame(0, $literalFormattedLink['strongCount']);
            self::assertSame(0, $literalFormattedLink['nestedLinkCount']);

            $mount($page, $nestedLink);
            $exitAt($page, 'end');
            $pasteText(
                $page,
                $splitLink,
                '**[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)**',
            );
            $nestedLiteral = $snapshot($page);
            self::assertSame('abc', $nestedLiteral['codeText']);
            self::assertSame('x abc[Z Q](https://x.com) y', $nestedLiteral['strongText']);
            self::assertSame('x abc[Z Q](https://x.com) y', $nestedLiteral['linkText']);
            self::assertSame(1, $nestedLiteral['strongCount']);
            self::assertSame(1, $nestedLiteral['linkCount']);
            self::assertSame(0, $nestedLiteral['nestedLinkCount']);
            self::assertSame('https://e.com', $nestedLiteral['linkHref']);
            self::assertSame('false', $nestedLiteral['codePressed']);
            self::assertNull($nestedLiteral['inCode']);
            self::typeText($page, 'X');
            self::assertSame(
                '**[x `abc`\\[Z Q\\](https://x.com)X y](https://e.com)**',
                $snapshot($page)['value'],
            );

            $mount($page, $nestedLink);
            $exitAt($page, 'start');
            $pasteText(
                $page,
                $codeLink,
                '**[x \\[\\`P Q\\`\\](https://x.com)`abc` y](https://e.com)**',
            );
            $nestedCodeLink = $snapshot($page);
            self::assertSame('abc', $nestedCodeLink['codeText']);
            self::assertSame(1, $nestedCodeLink['codeCount']);
            self::assertSame('x [`P Q`](https://x.com)abc y', $nestedCodeLink['linkText']);
            self::assertSame('x [`P Q`](https://x.com)abc y', $nestedCodeLink['strongText']);
            self::assertSame(1, $nestedCodeLink['linkCount']);
            self::assertSame(1, $nestedCodeLink['strongCount']);
            self::assertSame(0, $nestedCodeLink['nestedLinkCount']);
            self::assertSame('false', $nestedCodeLink['codePressed']);

            $mount($page, '**x `abc` y**');
            $exitAt($page, 'end');
            $pasteText(
                $page,
                "**P\nQ**",
                '**x `abc`\\*\\*P Q\\*\\* y**',
            );
            $wrapperStrong = $snapshot($page);
            self::assertSame('abc', $wrapperStrong['codeText']);
            self::assertSame('x abc**P Q** y', $wrapperStrong['strongText']);
            self::assertSame(1, $wrapperStrong['strongCount']);
            self::assertSame(0, $wrapperStrong['linkCount']);
            self::assertSame(0, $wrapperStrong['emCount']);
            self::assertSame('false', $wrapperStrong['codePressed']);
            self::assertNull($wrapperStrong['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**x `abc`\\*\\*P Q\\*\\*X y**', $snapshot($page)['value']);

            $mount($page, '**x `abc` y**');
            $exitAt($page, 'start');
            $pasteText(
                $page,
                "*P\nQ*",
                '**x \\*P Q\\*`abc` y**',
            );
            $wrapperEmphasis = $snapshot($page);
            self::assertSame('x *P Q*abc y', $wrapperEmphasis['strongText']);
            self::assertSame(1, $wrapperEmphasis['strongCount']);
            self::assertSame(0, $wrapperEmphasis['linkCount']);
            self::assertSame(0, $wrapperEmphasis['emCount']);
            self::assertSame('false', $wrapperEmphasis['codePressed']);
            self::assertNull($wrapperEmphasis['inCode']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedEscapeSuppressedInlineCodeBoundaryPasteAndSelection(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__escMount = (value) => {
        window.__escEditor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__escEditor = editor;
        window.__escControl = control;
        return true;
    };
    window.__escSelect = (start, end) => {
        const editor = window.__escEditor;
        editor.surface.focus();
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        let node = null;
        let base = 0;
        while (walker.nextNode()) {
            const current = walker.currentNode;
            const index = current.nodeValue.indexOf('abc');
            if (index !== -1 && current.parentElement?.closest('code.wysiwyg-inline-code')) {
                node = current;
                base = index;
                break;
            }
        }
        if (node === null) {
            throw new Error('Inline code text not found.');
        }
        const range = document.createRange();
        range.setStart(node, base + start);
        range.setEnd(node, base + end);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            start: state.anchor.offset,
            end: state.focus.offset,
            affinity: state.anchor.affinity ?? null,
        };
    };
    return true;
})()
JS);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const editor = window.__escEditor;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: window.__escControl.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        codeCount: editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkCount: editor.surface.querySelectorAll('a.wysiwyg-link').length,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        nestedLinkCount: editor.surface.querySelectorAll('a.wysiwyg-link a').length,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        strongCount: editor.surface.querySelectorAll('strong').length,
        emCount: editor.surface.querySelectorAll('em').length,
        listCount: editor.surface.querySelectorAll('ul, ol').length,
        quoteCount: editor.surface.querySelectorAll('blockquote').length,
        codePressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        suppressedInline: editor.getState().suppressedInline,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $mount = static function (CdpPage $page, string $value): void {
                self::assertTrue($page->evaluate('window.__escMount(' . json_encode($value) . ')'));
            };
            $selectEscape = static function (CdpPage $page, int $start, int $end) use ($snapshot): void {
                $selected = $page->evaluate(
                    'window.__escSelect(' . json_encode($start) . ', ' . json_encode($end) . ')',
                );
                self::assertIsArray($selected);
                self::assertSame(2 + $start, $selected['start']);
                self::assertSame(2 + $end, $selected['end']);
                self::assertSame('inside-code', $selected['affinity']);
                self::pressKey($page, 'Escape', 'Escape', 27);
                $state = $snapshot($page);
                self::assertSame('false', $state['codePressed']);
                self::assertContains('inline-code', $state['suppressedInline']);
            };
            $pasteText = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__escPasteObserved = false;
    window.__escEditor.surface.addEventListener(
        'paste',
        () => { window.__escPasteObserved = true; },
        {once: true},
    );
    return true;
})()
JS));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__escControl.value === ' . json_encode($expected)
                        . ' && window.__escPasteObserved === true',
                    'escape paste ' . json_encode($text),
                );
            };
            $assertState = static function (array $state, array $expected): void {
                self::assertSame($expected['value'], $state['value']);
                self::assertSame($expected['codeText'] ?? null, $state['codeText']);
                self::assertSame($expected['codeCount'] ?? 0, $state['codeCount']);
                self::assertSame($expected['linkText'] ?? null, $state['linkText']);
                self::assertSame($expected['linkCount'] ?? 0, $state['linkCount']);
                self::assertSame($expected['linkHref'] ?? null, $state['linkHref']);
                self::assertSame(0, $state['nestedLinkCount']);
                self::assertSame($expected['strongText'] ?? null, $state['strongText']);
                self::assertSame($expected['strongCount'] ?? 0, $state['strongCount']);
                self::assertSame(0, $state['emCount']);
                self::assertSame($expected['listCount'] ?? 0, $state['listCount']);
                self::assertSame($expected['quoteCount'] ?? 0, $state['quoteCount']);
                self::assertSame([], $state['suppressedInline']);
                self::assertSame('false', $state['codePressed']);
                self::assertNull($state['inCode']);
            };
            $runPaste = static function (
                CdpPage $page,
                string $source,
                int $start,
                int $end,
                string $payload,
                array $expected,
            ) use ($mount, $selectEscape, $pasteText, $snapshot, $assertState): void {
                $mount($page, $source);
                $selectEscape($page, $start, $end);
                $pasteText($page, $payload, $expected['value']);
                $assertState($snapshot($page), $expected);
            };
            $runType = static function (
                CdpPage $page,
                string $source,
                int $start,
                int $end,
                array $expected,
            ) use ($mount, $selectEscape, $snapshot, $assertState): void {
                $mount($page, $source);
                $selectEscape($page, $start, $end);
                self::typeText($page, 'X');
                self::waitForCondition(
                    $page,
                    'window.__escControl.value === ' . json_encode($expected['value']),
                    'escape typing X',
                );
                $assertState($snapshot($page), $expected);
            };

            $link = '[x `abc` y](https://e.com)';
            $nestedLink = '**[x `abc` y](https://e.com)**';
            $listLink = '- [x `abc` y](https://e.com)';
            $quoteLink = '> [x `abc` y](https://e.com)';
            $wrapper = '**x `abc` y**';
            $splitLink = "[Z\nQ](https://x.com)";

            $runPaste($page, $link, 0, 0, $splitLink, [
                'value' => '[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x [Z Q](https://x.com)abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $link, 3, 3, $splitLink, [
                'value' => '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x abc[Z Q](https://x.com) y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $link, 0, 0, "**P\nQ**", [
                'value' => '[x \\*\\*P Q\\*\\*`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x **P Q**abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $nestedLink, 0, 0, $splitLink, [
                'value' => '**[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)**',
                'codeText' => 'abc',
                'codeCount' => 1,
                'strongText' => 'x [Z Q](https://x.com)abc y',
                'strongCount' => 1,
                'linkText' => 'x [Z Q](https://x.com)abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $wrapper, 0, 0, "**P\nQ**", [
                'value' => '**x \\*\\*P Q\\*\\*`abc` y**',
                'codeText' => 'abc',
                'codeCount' => 1,
                'strongText' => 'x **P Q**abc y',
                'strongCount' => 1,
            ]);
            $runPaste($page, $wrapper, 3, 3, $splitLink, [
                'value' => '**x `abc`\\[Z Q\\](https://x.com) y**',
                'codeText' => 'abc',
                'codeCount' => 1,
                'strongText' => 'x abc[Z Q](https://x.com) y',
                'strongCount' => 1,
            ]);
            $runPaste($page, $listLink, 0, 0, $splitLink, [
                'value' => '- [x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x [Z Q](https://x.com)abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
                'listCount' => 1,
            ]);
            $runPaste($page, $quoteLink, 3, 3, "**P\nQ**", [
                'value' => '> [x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x abc**P Q** y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
                'quoteCount' => 1,
            ]);

            $runPaste($page, $link, 0, 1, 'X', [
                'value' => '[x X`bc` y](https://e.com)',
                'codeText' => 'bc',
                'codeCount' => 1,
                'linkText' => 'x Xbc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runType($page, $link, 0, 1, [
                'value' => '[x X`bc` y](https://e.com)',
                'codeText' => 'bc',
                'codeCount' => 1,
                'linkText' => 'x Xbc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $link, 0, 1, "P\nQ", [
                'value' => '[x P Q`bc` y](https://e.com)',
                'codeText' => 'bc',
                'codeCount' => 1,
                'linkText' => 'x P Qbc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $link, 0, 1, '**Z**', [
                'value' => '[x Z`bc` y](https://e.com)',
                'codeText' => 'bc',
                'codeCount' => 1,
                'linkText' => 'x Zbc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $link, 0, 3, 'X', [
                'value' => '[x X y](https://e.com)',
                'linkText' => 'x X y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $nestedLink, 0, 1, "P\nQ", [
                'value' => '**[x P Q`bc` y](https://e.com)**',
                'codeText' => 'bc',
                'codeCount' => 1,
                'strongText' => 'x P Qbc y',
                'strongCount' => 1,
                'linkText' => 'x P Qbc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $nestedLink, 0, 3, 'X', [
                'value' => '**[x X y](https://e.com)**',
                'strongText' => 'x X y',
                'strongCount' => 1,
                'linkText' => 'x X y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runPaste($page, $listLink, 0, 1, 'X', [
                'value' => '- [x X`bc` y](https://e.com)',
                'codeText' => 'bc',
                'codeCount' => 1,
                'linkText' => 'x Xbc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
                'listCount' => 1,
            ]);
            $runPaste($page, $listLink, 0, 3, "P\nQ", [
                'value' => '- [x P Q y](https://e.com)',
                'linkText' => 'x P Q y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
                'listCount' => 1,
            ]);
            $runType($page, $quoteLink, 0, 1, [
                'value' => '> [x X`bc` y](https://e.com)',
                'codeText' => 'bc',
                'codeCount' => 1,
                'linkText' => 'x Xbc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
                'quoteCount' => 1,
            ]);
            $runPaste($page, $wrapper, 0, 1, '**Z**', [
                'value' => '**x Z`bc` y**',
                'codeText' => 'bc',
                'codeCount' => 1,
                'strongText' => 'x Zbc y',
                'strongCount' => 1,
            ]);
            $runPaste($page, $wrapper, 0, 3, 'X', [
                'value' => '**x X y**',
                'strongText' => 'x X y',
                'strongCount' => 1,
            ]);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedEscapeSuppressedInlineCodePerKeyTyping(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__escTypingMount = (value) => {
        window.__escTyping?.editor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__escTyping = {control, editor};
        return true;
    };
    return true;
})()
JS);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__escTypingSelect = (start, end) => {
        const {editor} = window.__escTyping;
        editor.surface.focus();
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        let node = null;
        let base = 0;
        while (walker.nextNode()) {
            const current = walker.currentNode;
            const index = current.nodeValue.indexOf('abc');
            if (index !== -1 && current.parentElement?.closest('code.wysiwyg-inline-code')) {
                node = current;
                base = index;
                break;
            }
        }
        if (node === null) {
            throw new Error('Inline code text not found.');
        }
        const range = document.createRange();
        range.setStart(node, base + start);
        range.setEnd(node, base + end);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            start: state.anchor.offset,
            end: state.focus.offset,
            affinity: state.anchor.affinity ?? null,
        };
    };
    return true;
})()
JS));
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__escTyping;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    const state = editor.getState();
    return {
        value: control.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        codeCount: editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkCount: editor.surface.querySelectorAll('a.wysiwyg-link').length,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        nestedLinkCount: editor.surface.querySelectorAll('a.wysiwyg-link a').length,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        strongCount: editor.surface.querySelectorAll('strong').length,
        extraInlineCount: editor.surface.querySelectorAll('em, s, u, .wysiwyg-spoiler').length,
        listCount: editor.surface.querySelectorAll('ul, ol').length,
        quoteCount: editor.surface.querySelectorAll('blockquote').length,
        codePressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        suppressedInline: state.suppressedInline,
        literalRun: state.literalInlineRun !== null && state.literalInlineRun !== undefined,
        affinity: state.selection.anchor.affinity ?? null,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $assertState = static function (array $state, array $expected): void {
                self::assertSame($expected['value'], $state['value']);
                self::assertSame($expected['codeText'] ?? null, $state['codeText']);
                self::assertSame($expected['codeCount'] ?? 0, $state['codeCount']);
                self::assertSame($expected['linkText'] ?? null, $state['linkText']);
                self::assertSame($expected['linkCount'] ?? 0, $state['linkCount']);
                self::assertSame($expected['linkHref'] ?? null, $state['linkHref']);
                self::assertSame(0, $state['nestedLinkCount']);
                self::assertSame($expected['strongText'] ?? null, $state['strongText']);
                self::assertSame($expected['strongCount'] ?? 0, $state['strongCount']);
                self::assertSame(0, $state['extraInlineCount']);
                self::assertSame($expected['listCount'] ?? 0, $state['listCount']);
                self::assertSame($expected['quoteCount'] ?? 0, $state['quoteCount']);
                self::assertSame([], $state['suppressedInline']);
                self::assertTrue($state['literalRun']);
                self::assertNull($state['affinity']);
                self::assertSame('false', $state['codePressed']);
                self::assertNull($state['inCode']);
            };
            $runTyped = static function (
                CdpPage $page,
                string $source,
                int $start,
                int $end,
                string $payload,
                array $expected,
            ) use ($snapshot, $assertState): void {
                self::assertTrue($page->evaluate('window.__escTypingMount(' . json_encode($source) . ')'));
                $selected = $page->evaluate(
                    'window.__escTypingSelect(' . json_encode($start) . ', ' . json_encode($end) . ')',
                );
                self::assertIsArray($selected);
                self::assertSame(2 + $start, $selected['start']);
                self::assertSame(2 + $end, $selected['end']);
                self::assertSame('inside-code', $selected['affinity']);
                self::pressKey($page, 'Escape', 'Escape', 27);
                $escaped = $snapshot($page);
                self::assertSame('false', $escaped['codePressed']);
                self::assertContains('inline-code', $escaped['suppressedInline']);
                self::typeText($page, $payload);
                self::waitForCondition(
                    $page,
                    'window.__escTyping.control.value === ' . json_encode($expected['value']),
                    'escape per-key typing ' . json_encode($payload),
                );
                $assertState($snapshot($page), $expected);
            };

            $link = '[x `abc` y](https://e.com)';
            $nestedLink = '**[x `abc` y](https://e.com)**';
            $listLink = '- [x `abc` y](https://e.com)';
            $quoteLink = '> [x `abc` y](https://e.com)';
            $wrapper = '**x `abc` y**';

            $runTyped($page, $link, 0, 0, '**P**', [
                'value' => '[x \\*\\*P\\*\\*`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x **P**abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $link, 3, 3, '~~Z~~', [
                'value' => '[x `abc`\\~\\~Z\\~\\~ y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x abc~~Z~~ y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $link, 0, 0, '||Z||', [
                'value' => '[x \\|\\|Z\\|\\|`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x ||Z||abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $link, 0, 0, '__Z__', [
                'value' => '[x \\_\\_Z\\_\\_`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x __Z__abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $link, 0, 0, '[Z](https://x.com)', [
                'value' => '[x \\[Z\\](https://x.com)`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x [Z](https://x.com)abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $link, 0, 0, "**P\nQ**", [
                'value' => '[x \\*\\*P Q\\*\\*`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x **P Q**abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $link, 3, 3, "~~P\nQ~~", [
                'value' => '[x `abc`\\~\\~P Q\\~\\~ y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x abc~~P Q~~ y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $nestedLink, 0, 0, '__Z__', [
                'value' => '**[x \\_\\_Z\\_\\_`abc` y](https://e.com)**',
                'codeText' => 'abc',
                'codeCount' => 1,
                'strongText' => 'x __Z__abc y',
                'strongCount' => 1,
                'linkText' => 'x __Z__abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $wrapper, 0, 0, '**P**', [
                'value' => '**x \\*\\*P\\*\\*`abc` y**',
                'codeText' => 'abc',
                'codeCount' => 1,
                'strongText' => 'x **P**abc y',
                'strongCount' => 1,
            ]);
            $runTyped($page, $wrapper, 0, 0, "**P\nQ**", [
                'value' => '**x \\*\\*P Q\\*\\*`abc` y**',
                'codeText' => 'abc',
                'codeCount' => 1,
                'strongText' => 'x **P Q**abc y',
                'strongCount' => 1,
            ]);
            $runTyped($page, $wrapper, 3, 3, '||Z||', [
                'value' => '**x `abc`\\|\\|Z\\|\\| y**',
                'codeText' => 'abc',
                'codeCount' => 1,
                'strongText' => 'x abc||Z|| y',
                'strongCount' => 1,
            ]);
            $runTyped($page, $listLink, 0, 0, '~~Z~~', [
                'value' => '- [x \\~\\~Z\\~\\~`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x ~~Z~~abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
                'listCount' => 1,
            ]);
            $runTyped($page, $quoteLink, 0, 0, '__Z__', [
                'value' => '> [x \\_\\_Z\\_\\_`abc` y](https://e.com)',
                'codeText' => 'abc',
                'codeCount' => 1,
                'linkText' => 'x __Z__abc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
                'quoteCount' => 1,
            ]);
            $runTyped($page, $link, 0, 1, '~~Z~~', [
                'value' => '[x \\~\\~Z\\~\\~`bc` y](https://e.com)',
                'codeText' => 'bc',
                'codeCount' => 1,
                'linkText' => 'x ~~Z~~bc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $link, 0, 3, '**P**', [
                'value' => '[x \\*\\*P\\*\\* y](https://e.com)',
                'linkText' => 'x **P** y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $link, 0, 3, '[Z](https://x.com)', [
                'value' => '[x \\[Z\\](https://x.com) y](https://e.com)',
                'linkText' => 'x [Z](https://x.com) y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $nestedLink, 0, 1, '__Z__', [
                'value' => '**[x \\_\\_Z\\_\\_`bc` y](https://e.com)**',
                'codeText' => 'bc',
                'codeCount' => 1,
                'strongText' => 'x __Z__bc y',
                'strongCount' => 1,
                'linkText' => 'x __Z__bc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
            ]);
            $runTyped($page, $wrapper, 0, 1, '__Z__', [
                'value' => '**x \\_\\_Z\\_\\_`bc` y**',
                'codeText' => 'bc',
                'codeCount' => 1,
                'strongText' => 'x __Z__bc y',
                'strongCount' => 1,
            ]);
            $runTyped($page, $wrapper, 0, 3, "**P\nQ**", [
                'value' => '**x \\*\\*P Q\\*\\* y**',
                'strongText' => 'x **P Q** y',
                'strongCount' => 1,
            ]);
            $runTyped($page, $listLink, 0, 1, "**P\nQ**", [
                'value' => '- [x \\*\\*P Q\\*\\*`bc` y](https://e.com)',
                'codeText' => 'bc',
                'codeCount' => 1,
                'linkText' => 'x **P Q**bc y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
                'listCount' => 1,
            ]);
            $runTyped($page, $quoteLink, 0, 3, '||Z||', [
                'value' => '> [x \\|\\|Z\\|\\| y](https://e.com)',
                'linkText' => 'x ||Z|| y',
                'linkCount' => 1,
                'linkHref' => 'https://e.com',
                'quoteCount' => 1,
            ]);

            self::assertTrue($page->evaluate('window.__escTypingMount(' . json_encode($link) . ')'));
            $selected = $page->evaluate('window.__escTypingSelect(0, 0)');
            self::assertIsArray($selected);
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, '**');
            self::assertTrue($snapshot($page)['literalRun']);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::waitForCondition(
                $page,
                'window.__escTyping.editor.getState().literalInlineRun === null',
                'caret movement to end the literal typing run',
            );
            $moved = $snapshot($page);
            self::assertFalse($moved['literalRun']);
            self::assertSame([], $moved['suppressedInline']);

            self::assertTrue($page->evaluate('window.__escTypingMount(' . json_encode($link) . ')'));
            $selected = $page->evaluate('window.__escTypingSelect(0, 0)');
            self::assertIsArray($selected);
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, '*');
            self::assertTrue($snapshot($page)['literalRun']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            $exited = $snapshot($page);
            self::assertFalse($exited['literalRun']);
            self::assertSame([], $exited['suppressedInline']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedEscapeSuppressedWhitespaceBoundaryTyping(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__wsTypingMount = (value) => {
        window.__wsTyping?.editor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__wsTyping = {control, editor};
        return true;
    };
    return true;
})()
JS);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__wsSelect = (start, end) => {
        const {editor} = window.__wsTyping;
        editor.surface.focus();
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        let node = null;
        let base = 0;
        while (walker.nextNode()) {
            const current = walker.currentNode;
            const index = current.nodeValue.indexOf('abc');
            if (index !== -1 && current.parentElement?.closest('code.wysiwyg-inline-code')) {
                node = current;
                base = index;
                break;
            }
        }
        if (node === null) {
            throw new Error('Inline code text not found.');
        }
        const range = document.createRange();
        range.setStart(node, base + start);
        range.setEnd(node, base + end);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            affinity: state.anchor.affinity ?? null,
            span: state.focus.offset - state.anchor.offset,
        };
    };
    return true;
})()
JS));
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__wsTyping;
    const state = editor.getState();
    const surface = editor.surface;
    return {
        value: control.value,
        text: surface.textContent,
        codeText: surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        codeCount: surface.querySelectorAll('code.wysiwyg-inline-code').length,
        linkText: surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkCount: surface.querySelectorAll('a.wysiwyg-link').length,
        linkHref: surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        nestedLinkCount: surface.querySelectorAll('a.wysiwyg-link a').length,
        strongText: surface.querySelector('strong')?.textContent ?? null,
        strongCount: surface.querySelectorAll('strong').length,
        emText: surface.querySelector('em')?.textContent ?? null,
        emCount: surface.querySelectorAll('em').length,
        underlineText: surface.querySelector('u')?.textContent ?? null,
        underlineCount: surface.querySelectorAll('u').length,
        strikeText: surface.querySelector('s')?.textContent ?? null,
        strikeCount: surface.querySelectorAll('s').length,
        spoilerText: surface.querySelector('.wysiwyg-spoiler')?.textContent ?? null,
        spoilerCount: surface.querySelectorAll('.wysiwyg-spoiler').length,
        listCount: surface.querySelectorAll('ul, ol').length,
        quoteCount: surface.querySelectorAll('blockquote').length,
        suppressedInline: state.suppressedInline,
        literalRun: state.literalInlineRun !== null && state.literalInlineRun !== undefined,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $assertState = static function (array $state, array $expected): void {
                self::assertSame($expected['value'], $state['value']);
                self::assertSame($expected['text'], $state['text']);
                self::assertSame($expected['codeText'], $state['codeText']);
                self::assertSame(1, $state['codeCount']);
                $linkText = $expected['linkText'] ?? null;
                self::assertSame($linkText, $state['linkText']);
                self::assertSame($linkText === null ? 0 : 1, $state['linkCount']);
                self::assertSame($linkText === null ? null : 'https://e.com', $state['linkHref']);
                self::assertSame(0, $state['nestedLinkCount']);
                $strongText = $expected['strongText'] ?? null;
                self::assertSame($strongText, $state['strongText']);
                self::assertSame($strongText === null ? 0 : 1, $state['strongCount']);
                $emText = $expected['emText'] ?? null;
                self::assertSame($emText, $state['emText']);
                self::assertSame($emText === null ? 0 : 1, $state['emCount']);
                $underlineText = $expected['underlineText'] ?? null;
                self::assertSame($underlineText, $state['underlineText']);
                self::assertSame($underlineText === null ? 0 : 1, $state['underlineCount']);
                $strikeText = $expected['strikeText'] ?? null;
                self::assertSame($strikeText, $state['strikeText']);
                self::assertSame($strikeText === null ? 0 : 1, $state['strikeCount']);
                $spoilerText = $expected['spoilerText'] ?? null;
                self::assertSame($spoilerText, $state['spoilerText']);
                self::assertSame($spoilerText === null ? 0 : 1, $state['spoilerCount']);
                self::assertSame($expected['listCount'] ?? 0, $state['listCount']);
                self::assertSame($expected['quoteCount'] ?? 0, $state['quoteCount']);
                self::assertSame([], $state['suppressedInline']);
                self::assertTrue($state['literalRun']);
            };
            $runTyped = static function (
                CdpPage $page,
                string $source,
                int $start,
                int $end,
                string $payload,
                array $expected,
            ) use ($snapshot, $assertState): void {
                self::assertTrue($page->evaluate('window.__wsTypingMount(' . json_encode($source) . ')'));
                $selected = $page->evaluate(
                    'window.__wsSelect(' . json_encode($start) . ', ' . json_encode($end) . ')',
                );
                self::assertIsArray($selected);
                self::assertSame(
                    $start === 0 || $start === $end ? 'inside-code' : null,
                    $selected['affinity'],
                );
                self::assertSame($end - $start, $selected['span']);
                self::pressKey($page, 'Escape', 'Escape', 27);
                self::typeText($page, $payload);
                self::waitForCondition(
                    $page,
                    'window.__wsTyping.control.value === ' . json_encode($expected['value']),
                    'escape whitespace typing ' . json_encode($payload),
                );
                $assertState($snapshot($page), $expected);
            };

            $runTyped($page, '# `abc`', 0, 0, ' P', [
                'value' => '# P`abc`',
                'text' => 'Pabc',
                'codeText' => 'abc',
            ]);
            $runTyped($page, '# `abc`', 0, 0, "\nP", [
                'value' => '# P`abc`',
                'text' => 'Pabc',
                'codeText' => 'abc',
            ]);
            $runTyped($page, '-# `abc`', 0, 0, ' P', [
                'value' => '-# P`abc`',
                'text' => 'Pabc',
                'codeText' => 'abc',
            ]);
            $runTyped($page, '- `abc`', 0, 0, ' P', [
                'value' => '- P`abc`',
                'text' => 'Pabc',
                'codeText' => 'abc',
                'listCount' => 1,
            ]);
            $runTyped($page, '1. `abc`', 0, 0, "\nP", [
                'value' => '1. P`abc`',
                'text' => 'Pabc',
                'codeText' => 'abc',
                'listCount' => 1,
            ]);
            $runTyped($page, "- parent\n  - `abc`", 0, 0, ' P', [
                'value' => "- parent\n  - P`abc`",
                'text' => 'parentPabc',
                'codeText' => 'abc',
                'listCount' => 2,
            ]);
            $runTyped($page, "- parent\n  - `abc`", 0, 0, "\nP", [
                'value' => "- parent\n  - P`abc`",
                'text' => 'parentPabc',
                'codeText' => 'abc',
                'listCount' => 2,
            ]);
            $runTyped($page, '# **`abc`**', 0, 0, ' P', [
                'value' => '# **P`abc`**',
                'text' => 'Pabc',
                'codeText' => 'abc',
                'strongText' => 'Pabc',
            ]);
            $runTyped($page, '# [**`abc`**](https://e.com)', 0, 0, ' P', [
                'value' => '# [ **P`abc`**](https://e.com)',
                'text' => ' Pabc',
                'codeText' => 'abc',
                'linkText' => ' Pabc',
                'strongText' => 'Pabc',
            ]);
            $runTyped($page, '**`abc`**', 0, 0, ' P', [
                'value' => ' **P`abc`**',
                'text' => ' Pabc',
                'codeText' => 'abc',
                'strongText' => 'Pabc',
            ]);
            $runTyped($page, '**`abc`**', 3, 3, 'P Q', [
                'value' => '**`abc`P Q**',
                'text' => 'abcP Q',
                'codeText' => 'abc',
                'strongText' => 'abcP Q',
            ]);
            $runTyped($page, '**`abc`**', 3, 3, "P\nQ", [
                'value' => '**`abc`P Q**',
                'text' => 'abcP Q',
                'codeText' => 'abc',
                'strongText' => 'abcP Q',
            ]);
            $runTyped($page, '__`abc`__', 3, 3, 'P Q', [
                'value' => '__`abc`P Q__',
                'text' => 'abcP Q',
                'codeText' => 'abc',
                'underlineText' => 'abcP Q',
            ]);
            $runTyped($page, '~~`abc`~~', 0, 0, ' P', [
                'value' => ' ~~P`abc`~~',
                'text' => ' Pabc',
                'codeText' => 'abc',
                'strikeText' => 'Pabc',
            ]);
            $runTyped($page, '||`abc`||', 3, 3, "P\nQ", [
                'value' => '||`abc`P Q||',
                'text' => 'abcP Q',
                'codeText' => 'abc',
                'spoilerText' => 'abcP Q',
            ]);
            $runTyped($page, '[**`abc`**](https://e.com)', 3, 3, 'P Q', [
                'value' => '[**`abc`P Q**](https://e.com)',
                'text' => 'abcP Q',
                'codeText' => 'abc',
                'linkText' => 'abcP Q',
                'strongText' => 'abcP Q',
            ]);
            $runTyped($page, '[x `abc`](https://e.com)', 3, 3, 'P Q', [
                'value' => '[x `abc`P Q](https://e.com)',
                'text' => 'x abcP Q',
                'codeText' => 'abc',
                'linkText' => 'x abcP Q',
            ]);
            $runTyped($page, '*x `abc`*', 2, 3, ' P', [
                'value' => '*x `ab` P*',
                'text' => 'x ab P',
                'codeText' => 'ab',
                'emText' => 'x ab P',
            ]);
            $runTyped($page, '**x `abc`**', 2, 3, "\nP", [
                'value' => '**x `ab` P**',
                'text' => 'x ab P',
                'codeText' => 'ab',
                'strongText' => 'x ab P',
            ]);
            $runTyped($page, '[x `abc` y](https://e.com)', 0, 1, ' P', [
                'value' => '[x  P`bc` y](https://e.com)',
                'text' => 'x  Pbc y',
                'codeText' => 'bc',
                'linkText' => 'x  Pbc y',
            ]);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedEscapeSuppressedCaretRemappingAtBlockStarts(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__caretTypingMount = (value) => {
        window.__caretTyping?.editor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__caretTyping = {control, editor};
        return true;
    };
    return true;
})()
JS);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__caretSelect = (start, end) => {
        const {editor} = window.__caretTyping;
        editor.surface.focus();
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        let node = null;
        let base = 0;
        while (walker.nextNode()) {
            const current = walker.currentNode;
            const index = current.nodeValue.indexOf('abc');
            if (index !== -1 && current.parentElement?.closest('code.wysiwyg-inline-code')) {
                node = current;
                base = index;
                break;
            }
        }
        if (node === null) {
            throw new Error('Inline code text not found.');
        }
        const range = document.createRange();
        range.setStart(node, base + start);
        range.setEnd(node, base + end);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            affinity: state.anchor.affinity ?? null,
            span: state.focus.offset - state.anchor.offset,
        };
    };
    return true;
})()
JS));
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__caretTyping;
    const state = editor.getState();
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: control.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        codeCount: editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
        pressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        selection: state.selection.anchor,
        suppressedInline: state.suppressedInline,
        literalRun: state.literalInlineRun !== null && state.literalInlineRun !== undefined,
        domInCode: element?.closest('code.wysiwyg-inline-code') !== null
            && element?.closest('code.wysiwyg-inline-code') !== undefined,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $mountSelect = static function (
                CdpPage $page,
                string $source,
                int $start,
                int $end,
            ) use ($snapshot): void {
                self::assertTrue($page->evaluate('window.__caretTypingMount(' . json_encode($source) . ')'));
                $selected = $page->evaluate(
                    'window.__caretSelect(' . json_encode($start) . ', ' . json_encode($end) . ')',
                );
                self::assertIsArray($selected);
                self::assertSame(
                    $start === 0 || $start === $end ? 'inside-code' : null,
                    $selected['affinity'],
                );
                self::assertSame($end - $start, $selected['span']);
                self::pressKey($page, 'Escape', 'Escape', 27);
                $escaped = $snapshot($page);
                self::assertSame('false', $escaped['pressed']);
                self::assertContains('inline-code', $escaped['suppressedInline']);
            };
            $assertState = static function (
                array $state,
                string $value,
                array $path,
                int $offset,
                string $codeText,
            ): void {
                self::assertSame($value, $state['value']);
                self::assertSame($codeText, $state['codeText']);
                self::assertSame(1, $state['codeCount']);
                self::assertSame($path, $state['selection']['path']);
                self::assertSame($offset, $state['selection']['offset']);
                self::assertNull($state['selection']['affinity'] ?? null);
                self::assertSame('false', $state['pressed']);
                self::assertFalse($state['domInCode']);
            };

            $blocks = [
                ['heading', '# `abc`', [0]],
                ['subtext', '-# `abc`', [0]],
                ['list', '- `abc`', [0, 'items', 0]],
                ['ordered', '1. `abc`', [0, 'items', 0]],
                ['nested', "- parent\n  - `abc`", [0, 'items', 0, 'lists', 0, 'items', 0]],
                ['quote-list', '> - `abc`', [0, 'children', 0, 'items', 0]],
                ['wrapper heading', '# **`abc`**', [0]],
            ];
            foreach ($blocks as [$label, $source, $path]) {
                foreach ([['Space', ' '], ['Enter', "\n"]] as [$kind, $whitespace]) {
                    $mountSelect($page, $source, 0, 0);
                    self::typeText($page, $whitespace);
                    $alone = $snapshot($page);
                    $assertState($alone, $source, $path, 0, 'abc');
                    self::assertTrue($alone['literalRun']);
                    self::pressKey($page, 'Backspace', 'Backspace', 8);
                    $assertState($snapshot($page), $source, $path, 0, 'abc');

                    $mountSelect($page, $source, 0, 0);
                    self::typeText($page, $whitespace);
                    self::pressKey($page, 'Delete', 'Delete', 46);
                    $assertState($snapshot($page), $source, $path, 0, 'abc');

                    $expectedP = str_replace('`abc`', 'P`abc`', $source);
                    $mountSelect($page, $source, 0, 0);
                    self::typeText($page, $whitespace . 'P');
                    $typedP = $snapshot($page);
                    $assertState($typedP, $expectedP, $path, 1, 'abc');
                    self::assertTrue($typedP['literalRun']);
                    self::pressKey($page, 'Backspace', 'Backspace', 8);
                    $assertState($snapshot($page), $source, $path, 0, 'abc');

                    $mountSelect($page, $source, 0, 0);
                    self::typeText($page, $whitespace . 'P');
                    self::pressKey($page, 'Delete', 'Delete', 46);
                    $assertState($snapshot($page), $expectedP, $path, 1, 'abc');
                }
            }

            $mountSelect($page, '# `abc`', 0, 0);
            self::typeText($page, ' P');
            $assertState($snapshot($page), '# P`abc`', [0], 1, 'abc');
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            $assertState($snapshot($page), '# P`abc`', [0], 0, 'abc');
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $assertState($snapshot($page), '# P`abc`', [0], 1, 'abc');
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $assertState($snapshot($page), '# `abc`', [0], 0, 'abc');

            foreach ($blocks as [$label, $source, $path]) {
                foreach ([['Space', ' '], ['Enter', "\n"]] as [$kind, $whitespace]) {
                    $expectedP = str_replace('`abc`', 'P`bc`', $source);
                    $expectedCode = str_replace('`abc`', '`bc`', $source);

                    $mountSelect($page, $source, 0, 1);
                    self::typeText($page, $whitespace . 'P');
                    $typedP = $snapshot($page);
                    $assertState($typedP, $expectedP, $path, 1, 'bc');
                    self::assertTrue($typedP['literalRun']);
                    self::pressKey($page, 'Backspace', 'Backspace', 8);
                    $assertState($snapshot($page), $expectedCode, $path, 0, 'bc');

                    $mountSelect($page, $source, 0, 1);
                    self::typeText($page, $whitespace . 'P');
                    self::pressKey($page, 'Delete', 'Delete', 46);
                    $assertState($snapshot($page), $expectedP, $path, 1, 'bc');

                    $mountSelect($page, $source, 0, 1);
                    self::typeText($page, $whitespace);
                    $alone = $snapshot($page);
                    $assertState($alone, $expectedCode, $path, 0, 'bc');
                    self::assertTrue($alone['literalRun']);
                    self::pressKey($page, 'Backspace', 'Backspace', 8);
                    $assertState($snapshot($page), $expectedCode, $path, 0, 'bc');

                    $mountSelect($page, $source, 0, 1);
                    self::typeText($page, $whitespace);
                    self::pressKey($page, 'Delete', 'Delete', 46);
                    $assertState($snapshot($page), $expectedCode, $path, 0, 'bc');
                }
            }
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedEscapeLiteralRunDeleteAndWhitespaceClear(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__literalRunTypingMount = (value) => {
        window.__literalRunTyping?.editor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__literalRunTyping = {control, editor};
        return true;
    };
    return true;
})()
JS);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__literalRunSelect = (start, end) => {
        const {editor} = window.__literalRunTyping;
        editor.surface.focus();
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        let node = null;
        let base = 0;
        while (walker.nextNode()) {
            const current = walker.currentNode;
            const index = current.nodeValue.indexOf('abc');
            if (index !== -1 && current.parentElement?.closest('code.wysiwyg-inline-code')) {
                node = current;
                base = index;
                break;
            }
        }
        if (node === null) {
            throw new Error('Inline code text not found.');
        }
        const range = document.createRange();
        range.setStart(node, base + start);
        range.setEnd(node, base + end);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            offset: state.anchor.offset,
            focusOffset: state.focus.offset,
            affinity: state.anchor.affinity ?? null,
        };
    };
    return true;
})()
JS));
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__literalRunTyping;
    const state = editor.getState();
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: control.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        codeCount: editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkCount: editor.surface.querySelectorAll('a.wysiwyg-link').length,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        strongCount: editor.surface.querySelectorAll('strong').length,
        listCount: editor.surface.querySelectorAll('ul, ol').length,
        quoteCount: editor.surface.querySelectorAll('blockquote').length,
        pressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        suppressedInline: state.suppressedInline,
        literalRun: state.literalInlineRun !== null && state.literalInlineRun !== undefined,
        literalVisible: state.literalInlineRun?.visible ?? null,
        selection: {
            path: state.selection.anchor.path,
            offset: state.selection.anchor.offset,
            affinity: state.selection.anchor.affinity ?? null,
        },
        domInCode: element?.closest('code.wysiwyg-inline-code') !== null
            && element?.closest('code.wysiwyg-inline-code') !== undefined,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $assertOutsideCode = static function (
                array $state,
                string $label,
                string $value,
                array $path,
                int $offset,
                string $codeText = 'abc',
            ): void {
                self::assertSame($value, $state['value'], $label . ' value');
                self::assertFalse($state['literalRun'], $label . ' literal run ended');
                self::assertSame([], $state['suppressedInline'], $label . ' suppression cleared');
                self::assertSame($path, $state['selection']['path'], $label . ' path');
                self::assertSame($offset, $state['selection']['offset'], $label . ' offset');
                self::assertNull($state['selection']['affinity'], $label . ' affinity');
                self::assertSame('false', $state['pressed'], $label . ' toolbar');
                self::assertFalse($state['domInCode'], $label . ' DOM caret outside code');
                self::assertSame($codeText, $state['codeText'], $label . ' code text');
                self::assertSame(1, $state['codeCount'], $label . ' code count');
            };

            $link = '[x `abc` y](https://e.com)';
            self::assertTrue($page->evaluate('window.__literalRunTypingMount(' . json_encode($link) . ')'));
            $selected = $page->evaluate('window.__literalRunSelect(3, 3)');
            self::assertIsArray($selected);
            self::assertSame(5, $selected['offset']);
            self::assertSame('inside-code', $selected['affinity']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            $escaped = $snapshot($page);
            self::assertContains('inline-code', $escaped['suppressedInline']);
            self::assertSame('false', $escaped['pressed']);
            self::typeText($page, 'Z');
            self::waitForCondition(
                $page,
                'window.__literalRunTyping.control.value === "[x `abc`Z y](https://e.com)"',
                'link visible literal Z',
            );
            $visible = $snapshot($page);
            self::assertSame('[x `abc`Z y](https://e.com)', $visible['value']);
            self::assertTrue($visible['literalRun']);
            self::assertSame([0], $visible['selection']['path']);
            self::assertSame(6, $visible['selection']['offset']);
            self::assertNull($visible['selection']['affinity']);
            self::assertSame('false', $visible['pressed']);
            self::assertFalse($visible['domInCode']);
            self::assertSame('abc', $visible['codeText']);
            self::assertSame('x abcZ y', $visible['linkText']);
            self::assertSame(1, $visible['linkCount']);
            self::assertSame('https://e.com', $visible['linkHref']);
            self::pressKey($page, 'Delete', 'Delete', 46);
            self::waitForCondition(
                $page,
                'window.__literalRunTyping.control.value === "[x `abc`Zy](https://e.com)"',
                'link Delete after visible literal text',
            );
            $deleted = $snapshot($page);
            $assertOutsideCode($deleted, 'link Delete', '[x `abc`Zy](https://e.com)', [0], 6);
            self::assertSame('x abcZy', $deleted['linkText']);
            self::assertSame(1, $deleted['linkCount']);
            self::assertSame('https://e.com', $deleted['linkHref']);
            self::typeText($page, '**B**');
            self::waitForCondition(
                $page,
                'window.__literalRunTyping.control.value === "[x `abc`Z**B**y](https://e.com)"',
                'link markdown typing after literal run ended',
            );
            $typed = $snapshot($page);
            $assertOutsideCode($typed, 'link markdown', '[x `abc`Z**B**y](https://e.com)', [0], 7);
            self::assertSame('B', $typed['strongText']);
            self::assertSame(1, $typed['strongCount']);
            self::assertSame('x abcZBy', $typed['linkText']);
            self::assertSame(1, $typed['linkCount']);
            self::assertSame('https://e.com', $typed['linkHref']);

            self::assertTrue($page->evaluate('window.__literalRunTypingMount(' . json_encode($link) . ')'));
            self::assertIsArray($page->evaluate('window.__literalRunSelect(3, 3)'));
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, 'Z');
            self::waitForCondition(
                $page,
                'window.__literalRunTyping.control.value === "[x `abc`Z y](https://e.com)"',
                'link visible literal Z before Backspace',
            );
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            self::waitForCondition(
                $page,
                'window.__literalRunTyping.control.value === "[x `abc` y](https://e.com)"',
                'link Backspace after visible literal text',
            );
            $back = $snapshot($page);
            $assertOutsideCode($back, 'link Backspace', $link, [0], 5);
            self::assertSame('x abc y', $back['linkText']);
            self::assertSame(1, $back['linkCount']);
            self::assertSame('https://e.com', $back['linkHref']);

            $blocks = [
                ['heading', '# `abc`', [0], '# **P**`abc`', '# `bc`', '# **P**`bc`'],
                ['subtext', '-# `abc`', [0], '-# **P**`abc`', '-# `bc`', '-# **P**`bc`'],
                ['list', '- `abc`', [0, 'items', 0], '- **P**`abc`', '- `bc`', '- **P**`bc`'],
                ['ordered', '1. `abc`', [0, 'items', 0], '1. **P**`abc`', '1. `bc`', '1. **P**`bc`'],
                ['nested', "- parent\n  - `abc`", [0, 'items', 0, 'lists', 0, 'items', 0],
                    "- parent\n  - **P**`abc`", "- parent\n  - `bc`", "- parent\n  - **P**`bc`"],
                ['quote-list', '> - `abc`', [0, 'children', 0, 'items', 0],
                    '> - **P**`abc`', '> - `bc`', '> - **P**`bc`'],
                ['wrapper heading', '# **`abc`**', [0], '# **P****`abc`**', '# **`bc`**',
                    '# **P****`bc`**'],
            ];
            foreach ($blocks as [$label, $source, $path, $expectedP, $rest, $expectedSelection]) {
                foreach ([['Space', ' '], ['Enter', "\n"]] as [$kind, $whitespace]) {
                    foreach ([['Backspace', 'Backspace', 8], ['Delete', 'Delete', 46]] as [$keyLabel, $key, $vk]) {
                        $textLabel = $label . ' Escape ' . $kind . ' ' . $keyLabel;
                        self::assertTrue($page->evaluate('window.__literalRunTypingMount(' . json_encode($source) . ')'));
                        $selected = $page->evaluate('window.__literalRunSelect(0, 0)');
                        self::assertIsArray($selected);
                        self::assertSame(0, $selected['offset']);
                        self::assertSame('inside-code', $selected['affinity']);
                        self::pressKey($page, 'Escape', 'Escape', 27);
                        $escapedState = $snapshot($page);
                        self::assertContains('inline-code', $escapedState['suppressedInline']);
                        self::assertSame('false', $escapedState['pressed']);
                        self::typeText($page, $whitespace);
                        self::waitForCondition(
                            $page,
                            'window.__literalRunTyping.editor.getState().literalInlineRun?.visible === false',
                            $textLabel . ' trimmed whitespace run',
                        );
                        $mid = $snapshot($page);
                        self::assertSame($source, $mid['value'], $textLabel . ' whitespace value');
                        self::assertTrue($mid['literalRun'], $textLabel . ' run active');
                        self::assertFalse($mid['literalVisible'], $textLabel . ' whitespace trimmed');
                        self::assertSame($path, $mid['selection']['path'], $textLabel . ' path');
                        self::assertSame(0, $mid['selection']['offset'], $textLabel . ' offset');
                        self::assertNull($mid['selection']['affinity'], $textLabel . ' affinity');
                        self::assertSame('false', $mid['pressed'], $textLabel . ' toolbar');
                        self::assertFalse($mid['domInCode'], $textLabel . ' DOM caret outside code');
                        self::assertSame('abc', $mid['codeText'], $textLabel . ' code text');
                        self::pressKey($page, $key, $key, $vk);
                        self::waitForCondition(
                            $page,
                            'window.__literalRunTyping.editor.getState().literalInlineRun === null',
                            $textLabel . ' cleared run',
                        );
                        $cleared = $snapshot($page);
                        $assertOutsideCode($cleared, $textLabel . ' cleared', $source, $path, 0);
                        self::typeText($page, '**P**');
                        self::waitForCondition(
                            $page,
                            'window.__literalRunTyping.control.value === ' . json_encode($expectedP),
                            $textLabel . ' markdown typing',
                        );
                        $typedP = $snapshot($page);
                        $assertOutsideCode($typedP, $textLabel . ' markdown', $expectedP, $path, 1);
                    }
                }
                foreach ([['Backspace', 'Backspace', 8], ['Delete', 'Delete', 46]] as [$keyLabel, $key, $vk]) {
                    $textLabel = $label . ' selection Space ' . $keyLabel;
                    self::assertTrue($page->evaluate('window.__literalRunTypingMount(' . json_encode($source) . ')'));
                    $selected = $page->evaluate('window.__literalRunSelect(0, 1)');
                    self::assertIsArray($selected);
                    self::assertSame(0, $selected['offset']);
                    self::assertSame(1, $selected['focusOffset']);
                    self::assertSame('inside-code', $selected['affinity']);
                    self::pressKey($page, 'Escape', 'Escape', 27);
                    $escapedState = $snapshot($page);
                    self::assertContains('inline-code', $escapedState['suppressedInline']);
                    self::assertSame('false', $escapedState['pressed']);
                    self::typeText($page, ' ');
                    self::waitForCondition(
                        $page,
                        'window.__literalRunTyping.editor.getState().literalInlineRun?.visible === false',
                        $textLabel . ' trimmed selection whitespace run',
                    );
                    $mid = $snapshot($page);
                    self::assertSame($rest, $mid['value'], $textLabel . ' whitespace value');
                    self::assertTrue($mid['literalRun'], $textLabel . ' run active');
                    self::assertFalse($mid['literalVisible'], $textLabel . ' whitespace trimmed');
                    self::assertSame($path, $mid['selection']['path'], $textLabel . ' path');
                    self::assertSame(0, $mid['selection']['offset'], $textLabel . ' offset');
                    self::assertNull($mid['selection']['affinity'], $textLabel . ' affinity');
                    self::assertSame('false', $mid['pressed'], $textLabel . ' toolbar');
                    self::assertFalse($mid['domInCode'], $textLabel . ' DOM caret outside code');
                    self::assertSame('bc', $mid['codeText'], $textLabel . ' code text');
                    self::pressKey($page, $key, $key, $vk);
                    self::waitForCondition(
                        $page,
                        'window.__literalRunTyping.editor.getState().literalInlineRun === null',
                        $textLabel . ' cleared run',
                    );
                    $cleared = $snapshot($page);
                    $assertOutsideCode($cleared, $textLabel . ' cleared', $rest, $path, 0, 'bc');
                    self::typeText($page, '**P**');
                    self::waitForCondition(
                        $page,
                        'window.__literalRunTyping.control.value === ' . json_encode($expectedSelection),
                        $textLabel . ' markdown typing',
                    );
                    $typedP = $snapshot($page);
                    $assertOutsideCode($typedP, $textLabel . ' markdown', $expectedSelection, $path, 1, 'bc');
                }
            }

            $tails = [
                ['heading tail', '# `abc` tail', [0], '# `abc`Z tail', '# `abc`Ztail'],
                ['subtext tail', '-# `abc` tail', [0], '-# `abc`Z tail', '-# `abc`Ztail'],
                ['list tail', '- `abc` tail', [0, 'items', 0], '- `abc`Z tail', '- `abc`Ztail'],
                ['ordered tail', '1. `abc` tail', [0, 'items', 0], '1. `abc`Z tail', '1. `abc`Ztail'],
                ['nested tail', "- parent\n  - `abc` tail", [0, 'items', 0, 'lists', 0, 'items', 0],
                    "- parent\n  - `abc`Z tail", "- parent\n  - `abc`Ztail"],
                ['quote-list tail', '> - `abc` tail', [0, 'children', 0, 'items', 0],
                    '> - `abc`Z tail', '> - `abc`Ztail'],
                ['wrapper heading tail', '# **`abc`** tail', [0],
                    '# **`abc`Z** tail', '# **`abc`Z**tail'],
            ];
            foreach ($tails as [$label, $source, $path, $midValue, $expected]) {
                self::assertTrue($page->evaluate('window.__literalRunTypingMount(' . json_encode($source) . ')'));
                $selected = $page->evaluate('window.__literalRunSelect(3, 3)');
                self::assertIsArray($selected);
                self::assertSame(3, $selected['offset']);
                self::assertSame('inside-code', $selected['affinity']);
                self::pressKey($page, 'Escape', 'Escape', 27);
                $escapedState = $snapshot($page);
                self::assertContains('inline-code', $escapedState['suppressedInline']);
                self::typeText($page, 'Z');
                self::waitForCondition(
                    $page,
                    'window.__literalRunTyping.control.value === ' . json_encode($midValue),
                    $label . ' visible literal',
                );
                $visible = $snapshot($page);
                self::assertTrue($visible['literalRun'], $label . ' run active');
                self::assertSame($path, $visible['selection']['path'], $label . ' path');
                self::assertSame(4, $visible['selection']['offset'], $label . ' offset');
                self::assertNull($visible['selection']['affinity'], $label . ' affinity');
                self::assertSame('false', $visible['pressed'], $label . ' toolbar');
                self::assertFalse($visible['domInCode'], $label . ' DOM caret outside code');
                self::pressKey($page, 'Delete', 'Delete', 46);
                self::waitForCondition(
                    $page,
                    'window.__literalRunTyping.control.value === ' . json_encode($expected),
                    $label . ' Delete outside code',
                );
                $deleted = $snapshot($page);
                $assertOutsideCode($deleted, $label, $expected, $path, 4);
            }
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygTrustedWordDeletionEndsEscapeLiteralRun(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__wordLiteralTypingMount = (value) => {
        window.__wordLiteralTyping?.editor?.destroy();
        modules.fixture.replaceChildren();
        const control = document.createElement('textarea');
        control.value = value;
        modules.fixture.append(control);
        const editor = modules.attachWysiwygEditor(control);
        window.__wordLiteralTyping = {control, editor};
        return true;
    };
    return true;
})()
JS);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__wordLiteralSelect = (start, end) => {
        const {editor} = window.__wordLiteralTyping;
        editor.surface.focus();
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        let node = null;
        let base = 0;
        while (walker.nextNode()) {
            const current = walker.currentNode;
            const index = current.nodeValue.indexOf('abc');
            if (index !== -1 && current.parentElement?.closest('code.wysiwyg-inline-code')) {
                node = current;
                base = index;
                break;
            }
        }
        if (node === null) {
            throw new Error('Inline code text not found.');
        }
        const range = document.createRange();
        range.setStart(node, base + start);
        range.setEnd(node, base + end);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        const state = editor.getState().selection;
        return {
            offset: state.anchor.offset,
            focusOffset: state.focus.offset,
            affinity: state.anchor.affinity ?? null,
        };
    };
    return true;
})()
JS));
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__wordLiteralTyping;
    const state = editor.getState();
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: control.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        codeCount: editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkCount: editor.surface.querySelectorAll('a.wysiwyg-link').length,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        strongCount: editor.surface.querySelectorAll('strong').length,
        listCount: editor.surface.querySelectorAll('ul, ol').length,
        quoteCount: editor.surface.querySelectorAll('blockquote').length,
        pressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
        suppressedInline: state.suppressedInline,
        literalRun: state.literalInlineRun !== null && state.literalInlineRun !== undefined,
        literalVisible: state.literalInlineRun?.visible ?? null,
        selection: {
            path: state.selection.anchor.path,
            offset: state.selection.anchor.offset,
            affinity: state.selection.anchor.affinity ?? null,
        },
        domInCode: element?.closest('code.wysiwyg-inline-code') !== null
            && element?.closest('code.wysiwyg-inline-code') !== undefined,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $assertOutsideCode = static function (
                array $state,
                string $label,
                string $value,
                array $path,
                int $offset,
                ?string $codeText = 'abc',
            ): void {
                self::assertSame($value, $state['value'], $label . ' value');
                self::assertFalse($state['literalRun'], $label . ' literal run ended');
                self::assertSame([], $state['suppressedInline'], $label . ' suppression cleared');
                self::assertSame($path, $state['selection']['path'], $label . ' path');
                self::assertSame($offset, $state['selection']['offset'], $label . ' offset');
                self::assertNull($state['selection']['affinity'], $label . ' affinity');
                self::assertSame('false', $state['pressed'], $label . ' toolbar');
                self::assertFalse($state['domInCode'], $label . ' DOM caret outside code');
                self::assertSame($codeText, $state['codeText'], $label . ' code text');
                self::assertSame($codeText === null ? 0 : 1, $state['codeCount'], $label . ' code count');
            };
            $assertWhitespaceRun = static function (
                array $state,
                string $label,
                string $value,
                array $path,
            ): void {
                self::assertSame($value, $state['value'], $label . ' value');
                self::assertTrue($state['literalRun'], $label . ' run active');
                self::assertFalse($state['literalVisible'], $label . ' whitespace trimmed');
                self::assertSame($path, $state['selection']['path'], $label . ' path');
                self::assertSame(0, $state['selection']['offset'], $label . ' offset');
                self::assertNull($state['selection']['affinity'], $label . ' affinity');
                self::assertSame('false', $state['pressed'], $label . ' toolbar');
                self::assertFalse($state['domInCode'], $label . ' DOM caret outside code');
                self::assertSame('abc', $state['codeText'], $label . ' code text');
                self::assertSame(1, $state['codeCount'], $label . ' code count');
            };

            $modifiers = [['Ctrl', 2], ['Meta', 4], ['Alt', 1]];
            $keys = [['Backspace', 'Backspace', 8], ['Delete', 'Delete', 46]];
            $blocks = [
                [
                    'label' => 'heading',
                    'source' => '# `abc`',
                    'path' => [0],
                    'expectedP' => '# **P**`abc`',
                    'expectedB' => '# **B**`abc`',
                    'leadingForward' => '# P',
                    'leadingForwardTyped' => '# P**B**',
                    'emptyMarker' => '# ',
                ],
                [
                    'label' => 'subtext',
                    'source' => '-# `abc`',
                    'path' => [0],
                    'expectedP' => '-# **P**`abc`',
                    'expectedB' => '-# **B**`abc`',
                    'leadingForward' => '-# P',
                    'leadingForwardTyped' => '-# P**B**',
                    'emptyMarker' => '-# ',
                ],
                [
                    'label' => 'list',
                    'source' => '- `abc`',
                    'path' => [0, 'items', 0],
                    'expectedP' => '- **P**`abc`',
                    'expectedB' => '- **B**`abc`',
                    'leadingForward' => '- P',
                    'leadingForwardTyped' => '- P**B**',
                    'emptyMarker' => '- ',
                ],
                [
                    'label' => 'ordered',
                    'source' => '1. `abc`',
                    'path' => [0, 'items', 0],
                    'expectedP' => '1. **P**`abc`',
                    'expectedB' => '1. **B**`abc`',
                    'leadingForward' => '1. P',
                    'leadingForwardTyped' => '1. P**B**',
                    'emptyMarker' => '1. ',
                ],
                [
                    'label' => 'nested',
                    'source' => "- parent\n  - `abc`",
                    'path' => [0, 'items', 0, 'lists', 0, 'items', 0],
                    'expectedP' => "- parent\n  - **P**`abc`",
                    'expectedB' => "- parent\n  - **B**`abc`",
                    'leadingForward' => "- parent\n  - P",
                    'leadingForwardTyped' => "- parent\n  - P**B**",
                    'emptyMarker' => "- parent\n  - ",
                ],
                [
                    'label' => 'quote-list',
                    'source' => '> - `abc`',
                    'path' => [0, 'children', 0, 'items', 0],
                    'expectedP' => '> - **P**`abc`',
                    'expectedB' => '> - **B**`abc`',
                    'leadingForward' => '> - P',
                    'leadingForwardTyped' => '> - P**B**',
                    'emptyMarker' => '> - ',
                ],
                [
                    'label' => 'wrapper heading',
                    'source' => '# **`abc`**',
                    'path' => [0],
                    'expectedP' => '# **P****`abc`**',
                    'expectedB' => '# **B****`abc`**',
                    'leadingForward' => '# **P**',
                    'leadingForwardTyped' => '# **P**\\**B*\\*',
                    'emptyMarker' => '# ',
                ],
            ];

            foreach ($modifiers as [$modifierLabel, $modifier]) {
                self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode('`abc`') . ')'));
                $selected = $page->evaluate('window.__wordLiteralSelect(3, 3)');
                self::assertIsArray($selected);
                self::assertSame(3, $selected['offset']);
                self::assertSame('inside-code', $selected['affinity']);
                self::pressKey($page, 'Escape', 'Escape', 27);
                $escaped = $snapshot($page);
                self::assertContains('inline-code', $escaped['suppressedInline']);
                self::assertSame('false', $escaped['pressed']);
                self::typeText($page, 'Z');
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === "`abc`Z"',
                    'paragraph visible literal Z',
                );
                $visible = $snapshot($page);
                self::assertTrue($visible['literalRun']);
                self::assertTrue($visible['literalVisible']);
                self::assertSame([0], $visible['selection']['path']);
                self::assertSame(4, $visible['selection']['offset']);
                self::assertNull($visible['selection']['affinity']);
                self::assertSame('false', $visible['pressed']);
                self::assertFalse($visible['domInCode']);
                self::assertSame('abc', $visible['codeText']);
                self::pressKey($page, 'Delete', 'Delete', 46, $modifier);
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.editor.getState().literalInlineRun === null',
                    'paragraph ' . $modifierLabel . ' Delete clear',
                );
                $cleared = $snapshot($page);
                $assertOutsideCode(
                    $cleared,
                    'paragraph ' . $modifierLabel . ' Delete',
                    '`abc`Z',
                    [0],
                    4,
                );
                self::typeText($page, '**B**');
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === "`abc`Z**B**"',
                    'paragraph ' . $modifierLabel . ' markdown after Delete',
                );
                $typed = $snapshot($page);
                $assertOutsideCode(
                    $typed,
                    'paragraph ' . $modifierLabel . ' markdown',
                    '`abc`Z**B**',
                    [0],
                    5,
                );
                self::assertSame('B', $typed['strongText']);
                self::assertSame(1, $typed['strongCount']);
            }

            foreach ($modifiers as [$modifierLabel, $modifier]) {
                foreach ($keys as [$keyLabel, $key, $vk]) {
                    $label = 'heading trimmed Space ' . $modifierLabel . ' ' . $keyLabel;
                    self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode('# `abc`') . ')'));
                    $selected = $page->evaluate('window.__wordLiteralSelect(0, 0)');
                    self::assertIsArray($selected);
                    self::assertSame(0, $selected['offset']);
                    self::assertSame('inside-code', $selected['affinity']);
                    self::pressKey($page, 'Escape', 'Escape', 27);
                    $escaped = $snapshot($page);
                    self::assertContains('inline-code', $escaped['suppressedInline']);
                    self::assertSame('false', $escaped['pressed']);
                    self::typeText($page, ' ');
                    self::waitForCondition(
                        $page,
                        'window.__wordLiteralTyping.editor.getState().literalInlineRun?.visible === false',
                        $label . ' trimmed run',
                    );
                    $assertWhitespaceRun($snapshot($page), $label, '# `abc`', [0]);
                    self::pressKey($page, $key, $key, $vk, $modifier);
                    self::waitForCondition(
                        $page,
                        'window.__wordLiteralTyping.editor.getState().literalInlineRun === null',
                        $label . ' clear',
                    );
                    $assertOutsideCode($snapshot($page), $label . ' cleared', '# `abc`', [0], 0);
                    self::typeText($page, '**P**');
                    self::waitForCondition(
                        $page,
                        'window.__wordLiteralTyping.control.value === "# **P**`abc`"',
                        $label . ' markdown',
                    );
                    $typedP = $snapshot($page);
                    $assertOutsideCode($typedP, $label . ' markdown', '# **P**`abc`', [0], 1);
                    self::assertSame('P', $typedP['strongText']);
                }
            }

            foreach ($blocks as $block) {
                foreach ([['Space', ' '], ['Enter', "\n"]] as [$kind, $whitespace]) {
                    foreach ($keys as [$keyLabel, $key, $vk]) {
                        $label = $block['label'] . ' trimmed ' . $kind . ' Ctrl ' . $keyLabel;
                        self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode($block['source']) . ')'));
                        $selected = $page->evaluate('window.__wordLiteralSelect(0, 0)');
                        self::assertIsArray($selected);
                        self::assertSame(0, $selected['offset']);
                        self::assertSame('inside-code', $selected['affinity']);
                        self::pressKey($page, 'Escape', 'Escape', 27);
                        $escaped = $snapshot($page);
                        self::assertContains('inline-code', $escaped['suppressedInline']);
                        self::assertSame('false', $escaped['pressed']);
                        self::typeText($page, $whitespace);
                        self::waitForCondition(
                            $page,
                            'window.__wordLiteralTyping.editor.getState().literalInlineRun?.visible === false',
                            $label . ' trimmed run',
                        );
                        $assertWhitespaceRun(
                            $snapshot($page),
                            $label,
                            $block['source'],
                            $block['path'],
                        );
                        self::pressKey($page, $key, $key, $vk, 2);
                        self::waitForCondition(
                            $page,
                            'window.__wordLiteralTyping.editor.getState().literalInlineRun === null',
                            $label . ' clear',
                        );
                        $assertOutsideCode(
                            $snapshot($page),
                            $label . ' cleared',
                            $block['source'],
                            $block['path'],
                            0,
                        );
                        self::typeText($page, '**P**');
                        self::waitForCondition(
                            $page,
                            'window.__wordLiteralTyping.control.value === ' . json_encode($block['expectedP']),
                            $label . ' markdown',
                        );
                        $typedP = $snapshot($page);
                        $assertOutsideCode(
                            $typedP,
                            $label . ' markdown',
                            $block['expectedP'],
                            $block['path'],
                            1,
                        );
                        self::assertSame('P', $typedP['strongText']);
                    }
                }
            }

            foreach ($modifiers as [$modifierLabel, $modifier]) {
                if ($modifierLabel === 'Ctrl') {
                    continue;
                }
                foreach (['heading', 'list', 'quote-list', 'wrapper heading'] as $blockLabel) {
                    foreach ($blocks as $block) {
                        if ($block['label'] !== $blockLabel) {
                            continue;
                        }
                        foreach ($keys as [$keyLabel, $key, $vk]) {
                            $label = $block['label'] . ' trimmed Space ' . $modifierLabel . ' ' . $keyLabel;
                            self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode($block['source']) . ')'));
                            self::assertIsArray($page->evaluate('window.__wordLiteralSelect(0, 0)'));
                            self::pressKey($page, 'Escape', 'Escape', 27);
                            self::typeText($page, ' ');
                            self::waitForCondition(
                                $page,
                                'window.__wordLiteralTyping.editor.getState().literalInlineRun?.visible === false',
                                $label . ' trimmed run',
                            );
                            $assertWhitespaceRun(
                                $snapshot($page),
                                $label,
                                $block['source'],
                                $block['path'],
                            );
                            self::pressKey($page, $key, $key, $vk, $modifier);
                            self::waitForCondition(
                                $page,
                                'window.__wordLiteralTyping.editor.getState().literalInlineRun === null',
                                $label . ' clear',
                            );
                            $assertOutsideCode(
                                $snapshot($page),
                                $label . ' cleared',
                                $block['source'],
                                $block['path'],
                                0,
                            );
                            self::typeText($page, '**P**');
                            self::waitForCondition(
                                $page,
                                'window.__wordLiteralTyping.control.value === ' . json_encode($block['expectedP']),
                                $label . ' markdown',
                            );
                            $assertOutsideCode(
                                $snapshot($page),
                                $label . ' markdown',
                                $block['expectedP'],
                                $block['path'],
                                1,
                            );
                        }
                    }
                }
            }

            foreach (['heading', 'list', 'quote-list', 'wrapper heading'] as $blockLabel) {
                foreach ($blocks as $block) {
                    if ($block['label'] !== $blockLabel) {
                        continue;
                    }
                    foreach ($keys as [$keyLabel, $key, $vk]) {
                        $label = $block['label'] . ' selection Space Ctrl ' . $keyLabel;
                        $rest = str_replace('`abc`', '`bc`', $block['source']);
                        $expected = $block['label'] === 'wrapper heading'
                            ? '# **P****`bc`**'
                            : str_replace('`abc`', '**P**`bc`', $block['source']);
                        self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode($block['source']) . ')'));
                        $selected = $page->evaluate('window.__wordLiteralSelect(0, 1)');
                        self::assertIsArray($selected);
                        self::assertSame(0, $selected['offset']);
                        self::assertSame(1, $selected['focusOffset']);
                        self::assertSame('inside-code', $selected['affinity']);
                        self::pressKey($page, 'Escape', 'Escape', 27);
                        self::typeText($page, ' ');
                        self::waitForCondition(
                            $page,
                            'window.__wordLiteralTyping.control.value === ' . json_encode($rest)
                            . ' && window.__wordLiteralTyping.editor.getState().literalInlineRun?.visible === false',
                            $label . ' trimmed run',
                        );
                        $mid = $snapshot($page);
                        self::assertTrue($mid['literalRun'], $label . ' run active');
                        self::assertFalse($mid['literalVisible'], $label . ' whitespace trimmed');
                        self::assertSame($block['path'], $mid['selection']['path'], $label . ' path');
                        self::assertSame(0, $mid['selection']['offset'], $label . ' offset');
                        self::assertNull($mid['selection']['affinity'], $label . ' affinity');
                        self::assertSame('bc', $mid['codeText'], $label . ' code text');
                        self::pressKey($page, $key, $key, $vk, 2);
                        self::waitForCondition(
                            $page,
                            'window.__wordLiteralTyping.editor.getState().literalInlineRun === null',
                            $label . ' clear',
                        );
                        $assertOutsideCode(
                            $snapshot($page),
                            $label . ' cleared',
                            $rest,
                            $block['path'],
                            0,
                            'bc',
                        );
                        self::typeText($page, '**P**');
                        self::waitForCondition(
                            $page,
                            'window.__wordLiteralTyping.control.value === ' . json_encode($expected),
                            $label . ' markdown',
                        );
                        $assertOutsideCode(
                            $snapshot($page),
                            $label . ' markdown',
                            $expected,
                            $block['path'],
                            1,
                            'bc',
                        );
                    }
                }
            }

            foreach ($blocks as $block) {
                $mid = str_replace('`abc`', 'P`abc`', $block['source']);
                self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode($block['source']) . ')'));
                self::assertIsArray($page->evaluate('window.__wordLiteralSelect(0, 0)'));
                self::pressKey($page, 'Escape', 'Escape', 27);
                self::typeText($page, 'P');
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === ' . json_encode($mid),
                    $block['label'] . ' leading P',
                );
                $visible = $snapshot($page);
                self::assertTrue($visible['literalRun'], $block['label'] . ' leading P run active');
                self::assertTrue($visible['literalVisible'], $block['label'] . ' leading P visible');
                self::assertSame($block['path'], $visible['selection']['path'], $block['label'] . ' path');
                self::assertSame(1, $visible['selection']['offset'], $block['label'] . ' offset');
                self::assertNull($visible['selection']['affinity'], $block['label'] . ' affinity');
                self::assertSame('false', $visible['pressed'], $block['label'] . ' toolbar');
                self::assertFalse($visible['domInCode'], $block['label'] . ' DOM caret outside code');
                self::pressKey($page, 'Backspace', 'Backspace', 8, 2);
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === ' . json_encode($block['source']),
                    $block['label'] . ' leading P Backspace',
                );
                $assertOutsideCode(
                    $snapshot($page),
                    $block['label'] . ' leading P Backspace',
                    $block['source'],
                    $block['path'],
                    0,
                );
                self::typeText($page, '**B**');
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === ' . json_encode($block['expectedB']),
                    $block['label'] . ' leading P Backspace markdown',
                );
                $typedBack = $snapshot($page);
                $assertOutsideCode(
                    $typedBack,
                    $block['label'] . ' leading P Backspace markdown',
                    $block['expectedB'],
                    $block['path'],
                    1,
                );
                self::assertSame('B', $typedBack['strongText']);

                self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode($block['source']) . ')'));
                self::assertIsArray($page->evaluate('window.__wordLiteralSelect(0, 0)'));
                self::pressKey($page, 'Escape', 'Escape', 27);
                self::typeText($page, 'P');
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === ' . json_encode($mid),
                    $block['label'] . ' leading P before Delete',
                );
                self::pressKey($page, 'Delete', 'Delete', 46, 2);
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === ' . json_encode($block['leadingForward']),
                    $block['label'] . ' leading P Delete',
                );
                $forward = $snapshot($page);
                self::assertSame($block['leadingForward'], $forward['value']);
                self::assertFalse($forward['literalRun'], $block['label'] . ' leading P Delete run ended');
                self::assertSame([], $forward['suppressedInline']);
                self::assertSame($block['path'], $forward['selection']['path']);
                self::assertSame(1, $forward['selection']['offset']);
                self::assertNull($forward['selection']['affinity']);
                self::assertSame('false', $forward['pressed']);
                self::assertFalse($forward['domInCode']);
                self::assertSame(0, $forward['codeCount']);
                self::typeText($page, '**B**');
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === ' . json_encode($block['leadingForwardTyped']),
                    $block['label'] . ' leading P Delete markdown',
                );
                $typedForward = $snapshot($page);
                self::assertFalse($typedForward['literalRun']);
                self::assertSame([], $typedForward['suppressedInline']);
                self::assertSame($block['leadingForwardTyped'], $typedForward['value']);
            }

            foreach ($blocks as $block) {
                $mid = str_replace('`abc`', '`abc`Z', $block['source']);
                self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode($block['source']) . ')'));
                self::assertIsArray($page->evaluate('window.__wordLiteralSelect(3, 3)'));
                self::pressKey($page, 'Escape', 'Escape', 27);
                self::typeText($page, 'Z');
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === ' . json_encode($mid),
                    $block['label'] . ' trailing Z',
                );
                $visible = $snapshot($page);
                self::assertTrue($visible['literalRun'], $block['label'] . ' trailing Z run active');
                self::assertTrue($visible['literalVisible'], $block['label'] . ' trailing Z visible');
                self::assertSame($block['path'], $visible['selection']['path']);
                self::assertSame(4, $visible['selection']['offset']);
                self::assertNull($visible['selection']['affinity']);
                self::assertSame('false', $visible['pressed']);
                self::assertFalse($visible['domInCode']);
                self::pressKey($page, 'Delete', 'Delete', 46, 2);
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.editor.getState().literalInlineRun === null',
                    $block['label'] . ' trailing Z Clear',
                );
                $assertOutsideCode(
                    $snapshot($page),
                    $block['label'] . ' trailing Z Delete',
                    $mid,
                    $block['path'],
                    4,
                );
                if ($block['label'] !== 'wrapper heading') {
                    self::typeText($page, '**B**');
                    self::waitForCondition(
                        $page,
                        'window.__wordLiteralTyping.control.value === ' . json_encode($mid . '**B**'),
                        $block['label'] . ' trailing Z markdown',
                    );
                    $typed = $snapshot($page);
                    self::assertFalse($typed['literalRun']);
                    self::assertSame([], $typed['suppressedInline']);
                    self::assertSame($mid . '**B**', $typed['value']);
                    self::assertSame('B', $typed['strongText']);
                }

                self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode($block['source']) . ')'));
                self::assertIsArray($page->evaluate('window.__wordLiteralSelect(3, 3)'));
                self::pressKey($page, 'Escape', 'Escape', 27);
                self::typeText($page, 'Z');
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === ' . json_encode($mid),
                    $block['label'] . ' trailing Z before Backspace',
                );
                self::pressKey($page, 'Backspace', 'Backspace', 8, 2);
                self::waitForCondition(
                    $page,
                    'window.__wordLiteralTyping.control.value === ' . json_encode($block['emptyMarker']),
                    $block['label'] . ' trailing Z Backspace',
                );
                $assertOutsideCode(
                    $snapshot($page),
                    $block['label'] . ' trailing Z Backspace',
                    $block['emptyMarker'],
                    $block['path'],
                    0,
                    null,
                );
            }

            $link = '[x y `abc`](https://e.com)';
            self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode($link) . ')'));
            $selected = $page->evaluate('window.__wordLiteralSelect(3, 3)');
            self::assertIsArray($selected);
            self::assertSame(7, $selected['offset']);
            self::assertSame('inside-code', $selected['affinity']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, 'Z');
            self::waitForCondition(
                $page,
                'window.__wordLiteralTyping.control.value === "[x y `abc`Z](https://e.com)"',
                'link container trailing Z',
            );
            $linkVisible = $snapshot($page);
            self::assertTrue($linkVisible['literalRun']);
            self::assertSame(8, $linkVisible['selection']['offset']);
            self::assertNull($linkVisible['selection']['affinity']);
            self::assertFalse($linkVisible['domInCode']);
            self::pressKey($page, 'Delete', 'Delete', 46, 2);
            self::waitForCondition(
                $page,
                'window.__wordLiteralTyping.editor.getState().literalInlineRun === null',
                'link container trailing Z Delete clear',
            );
            $linkCleared = $snapshot($page);
            $assertOutsideCode(
                $linkCleared,
                'link container trailing Z Delete',
                '[x y `abc`Z](https://e.com)',
                [0],
                8,
            );
            self::assertSame('x y abcZ', $linkCleared['linkText']);
            self::assertSame(1, $linkCleared['linkCount']);
            self::assertSame('https://e.com', $linkCleared['linkHref']);
            self::typeText($page, '**B**');
            self::waitForCondition(
                $page,
                'window.__wordLiteralTyping.control.value === "[x y `abc`Z**B**](https://e.com)"',
                'link container trailing Z Delete markdown',
            );
            $linkTyped = $snapshot($page);
            $assertOutsideCode(
                $linkTyped,
                'link container trailing Z Delete markdown',
                '[x y `abc`Z**B**](https://e.com)',
                [0],
                9,
            );
            self::assertSame('B', $linkTyped['strongText']);
            self::assertSame('x y abcZB', $linkTyped['linkText']);
            self::assertSame(1, $linkTyped['linkCount']);
            self::assertSame('https://e.com', $linkTyped['linkHref']);

            self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode($link) . ')'));
            self::assertIsArray($page->evaluate('window.__wordLiteralSelect(3, 3)'));
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, 'Z');
            self::waitForCondition(
                $page,
                'window.__wordLiteralTyping.control.value === "[x y `abc`Z](https://e.com)"',
                'link container trailing Z before Backspace',
            );
            self::pressKey($page, 'Backspace', 'Backspace', 8, 2);
            self::waitForCondition(
                $page,
                'window.__wordLiteralTyping.control.value === "[x y ](https://e.com)"',
                'link container trailing Z Backspace',
            );
            $linkBack = $snapshot($page);
            $assertOutsideCode(
                $linkBack,
                'link container trailing Z Backspace',
                '[x y ](https://e.com)',
                [0],
                4,
                null,
            );
            self::assertSame('x y ', $linkBack['linkText']);
            self::assertSame(1, $linkBack['linkCount']);
            self::assertSame('https://e.com', $linkBack['linkHref']);
            self::typeText($page, '**B**');
            self::waitForCondition(
                $page,
                'window.__wordLiteralTyping.control.value === "[x y **B**](https://e.com)"',
                'link container trailing Z Backspace markdown',
            );
            $linkBackTyped = $snapshot($page);
            self::assertFalse($linkBackTyped['literalRun']);
            self::assertSame([], $linkBackTyped['suppressedInline']);
            self::assertSame('B', $linkBackTyped['strongText']);
            self::assertSame('x y B', $linkBackTyped['linkText']);
            self::assertSame(1, $linkBackTyped['linkCount']);
            self::assertSame('https://e.com', $linkBackTyped['linkHref']);

            self::assertTrue($page->evaluate('window.__wordLiteralTypingMount(' . json_encode('# `abc`') . ')'));
            self::assertIsArray($page->evaluate('window.__wordLiteralSelect(3, 3)'));
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, ' ');
            self::waitForCondition(
                $page,
                'window.__wordLiteralTyping.control.value === "# `abc` "',
                'heading trailing whitespace run',
            );
            $trailingWhitespace = $snapshot($page);
            self::assertTrue($trailingWhitespace['literalRun']);
            self::assertTrue($trailingWhitespace['literalVisible']);
            self::assertSame(4, $trailingWhitespace['selection']['offset']);
            self::pressKey($page, 'Delete', 'Delete', 46, 2);
            self::waitForCondition(
                $page,
                'window.__wordLiteralTyping.editor.getState().literalInlineRun === null',
                'heading trailing whitespace Delete clear',
            );
            $assertOutsideCode(
                $snapshot($page),
                'heading trailing whitespace Delete',
                '# `abc` ',
                [0],
                4,
            );
            self::typeText($page, '**B**');
            self::waitForCondition(
                $page,
                'window.__wordLiteralTyping.control.value === "# `abc` **B**"',
                'heading trailing whitespace markdown',
            );
            $whitespaceTyped = $snapshot($page);
            $assertOutsideCode(
                $whitespaceTyped,
                'heading trailing whitespace markdown',
                '# `abc` **B**',
                [0],
                5,
            );
            self::assertSame('B', $whitespaceTyped['strongText']);
        } finally {
            $browser->closePages();
        }
    }

    public function testHotkeysAndModalsUseTrustedKeyboardAndFocus(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    const container = document.createElement('div');
    const header = document.createElement('header');
    const outside = document.createElement('button');
    outside.id = 'outside-hotkey';
    outside.textContent = 'Outside';
    header.append(outside);
    const active = document.createElement('section');
    const input = document.createElement('input');
    input.value = 'abc';
    active.append(input);
    container.append(header, active);
    modules.fixture.append(container);
    window.__hotkeys = {calls: [], raw: [], inputEvents: []};
    modules.registerViewHotkeys(active, {
        ArrowRight(event) {
            window.__hotkeys.calls.push({key: 'ArrowRight', trusted: event.isTrusted});
            event.preventDefault();
        },
        Enter(event) {
            window.__hotkeys.calls.push({key: 'Enter', trusted: event.isTrusted});
            event.preventDefault();
        },
    });
    window.__hotkeys.handler = modules.createHotkeyHandler(container, () => active);
    document.addEventListener('keydown', (event) => {
        window.__hotkeys.raw.push({
            key: event.key,
            trusted: event.isTrusted,
            prevented: event.defaultPrevented,
        });
    }, false);
    input.addEventListener('keydown', (event) => {
        window.__hotkeys.inputEvents.push({
            key: event.key,
            trusted: event.isTrusted,
            prevented: event.defaultPrevented,
        });
    }, false);
})();
JS);

            $outside = self::elementCenter($page, 'document.getElementById("outside-hotkey")');
            self::clickAt($page, $outside['x'], $outside['y']);
            self::assertSame('outside-hotkey', $page->evaluate('document.activeElement.id'));
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $outsideState = $page->evaluate('({calls: window.__hotkeys.calls, raw: window.__hotkeys.raw})');
            self::assertIsArray($outsideState);
            self::assertSame([['key' => 'ArrowRight', 'trusted' => true]], $outsideState['calls']);
            self::assertSame(
                [['key' => 'ArrowRight', 'trusted' => true, 'prevented' => true]],
                $outsideState['raw'],
            );

            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39, 8);
            self::assertCount(1, $page->evaluate('window.__hotkeys.calls'));
            self::assertCount(2, $page->evaluate('window.__hotkeys.raw'));
            self::assertFalse(
                $page->evaluate('window.__hotkeys.raw[1].prevented'),
                'Shifted shortcuts must not invoke or consume the view hotkey.',
            );

            $page->evaluate('window.__hotkeys.raw = []; window.__hotkeys.inputEvents = [];');
            $input = self::elementCenter($page, 'document.querySelector("section input")');
            self::clickAt($page, $input['x'], $input['y']);
            self::assertSame('INPUT', $page->evaluate('document.activeElement.tagName'));
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            $inputState = $page->evaluate(<<<'JS'
({
    value: document.querySelector('section input').value,
    calls: window.__hotkeys.calls,
    raw: window.__hotkeys.raw,
    inputEvents: window.__hotkeys.inputEvents,
})
JS);
            self::assertIsArray($inputState);
            self::assertSame('abc', $inputState['value']);
            self::assertCount(1, $inputState['calls'], 'Editable targets must not trigger page hotkeys.');
            self::assertSame([], $inputState['raw'], 'Editable key events must not bubble to page listeners.');
            self::assertSame(
                [
                    ['key' => 'ArrowLeft', 'trusted' => true, 'prevented' => false],
                    ['key' => 'Enter', 'trusted' => true, 'prevented' => false],
                ],
                $inputState['inputEvents'],
            );

            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    const opener = document.createElement('button');
    opener.id = 'modal-opener';
    opener.textContent = 'Open dialog';
    modules.fixture.append(opener);
    window.__modal = {result: undefined, dialog: null};
    opener.addEventListener('click', () => {
        const dialog = modules.createConfirmDialog({
            message: 'Confirm?',
            confirmLabel: 'Delete',
            cancelLabel: 'Keep',
        });
        window.__modal.dialog = dialog;
        window.__modal.result = undefined;
        dialog.result.then((value) => {
            window.__modal.result = value;
        });
    });
})();
JS);
            $opener = self::elementCenter($page, 'document.getElementById("modal-opener")');
            self::clickAt($page, $opener['x'], $opener['y']);
            $openState = $page->evaluate(<<<'JS'
({
    hasModal: document.querySelector('.modal-backdrop') !== null,
    focusedDialog: document.activeElement === window.__modal.dialog.element,
    activeClass: document.activeElement.className,
})
JS);
            self::assertIsArray($openState);
            self::assertTrue($openState['hasModal']);
            self::assertTrue($openState['focusedDialog']);
            self::assertSame('modal-backdrop', $openState['activeClass']);

            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            self::assertCount(1, $page->evaluate('window.__hotkeys.calls'), 'Hotkeys must pause while a modal is open.');

            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::waitForCondition($page, 'window.__modal.result !== undefined', 'confirm dialog Enter result');
            $confirmed = $page->evaluate(<<<'JS'
({
    result: window.__modal.result,
    hasModal: document.querySelector('.modal-backdrop') !== null,
    activeId: document.activeElement.id,
})
JS);
            self::assertIsArray($confirmed);
            self::assertTrue($confirmed['result']);
            self::assertFalse($confirmed['hasModal']);
            self::assertSame('modal-opener', $confirmed['activeId']);

            self::clickAt($page, $opener['x'], $opener['y']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::waitForCondition($page, 'window.__modal.result !== undefined', 'confirm dialog Escape result');
            $cancelled = $page->evaluate(<<<'JS'
({
    result: window.__modal.result,
    hasModal: document.querySelector('.modal-backdrop') !== null,
    activeId: document.activeElement.id,
})
JS);
            self::assertIsArray($cancelled);
            self::assertFalse($cancelled['result']);
            self::assertFalse($cancelled['hasModal']);
            self::assertSame('modal-opener', $cancelled['activeId']);

            self::clickAt($page, $opener['x'], $opener['y']);
            self::pressKey($page, 'Tab', 'Tab', 9);
            $cancelFocus = $page->evaluate(<<<'JS'
({
    activeClass: document.activeElement.className,
    activeText: document.activeElement.textContent,
})
JS);
            self::assertIsArray($cancelFocus);
            self::assertSame('button modal-cancel', $cancelFocus['activeClass']);
            self::assertSame('Keep', $cancelFocus['activeText']);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::waitForCondition($page, 'window.__modal.result !== undefined', 'confirm dialog cancel button result');
            $cancelEnter = $page->evaluate(<<<'JS'
({
    result: window.__modal.result,
    hasModal: document.querySelector('.modal-backdrop') !== null,
    activeId: document.activeElement.id,
})
JS);
            self::assertIsArray($cancelEnter);
            self::assertFalse($cancelEnter['result']);
            self::assertFalse($cancelEnter['hasModal']);
            self::assertSame('modal-opener', $cancelEnter['activeId']);
        } finally {
            $browser->closePages();
        }
    }

    public function testProjectBoardTrustedDragAndDrop(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    window.__boardState = {moves: [], opened: [], drags: []};
    const board = modules.createProjectBoard({
        onMoveTask: (taskId, stateId) => {
            window.__boardState.moves.push({taskId, stateId});
            return true;
        },
        onOpenTask: (taskId) => {
            window.__boardState.opened.push(taskId);
        },
    });
    window.__board = board;
    modules.fixture.append(board.element);
    board.render({
        columns: [
            {
                state: {id: 11, name: 'TODO', kind: 'todo', position: 2},
                tasks: [{id: 101, title: 'Card 101', projectIdValue: 'ALP-101', stateId: 11}],
                hasMore: false,
            },
            {
                state: {id: 12, name: 'WIP', kind: 'wip', position: 3},
                tasks: [],
                hasMore: false,
            },
        ],
    });
    for (const type of ['dragstart', 'dragenter', 'dragover', 'drop', 'dragend']) {
        board.element.addEventListener(type, (event) => {
            window.__boardState.drags.push({
                type,
                trusted: event.isTrusted,
                effectAllowed: event.dataTransfer?.effectAllowed ?? null,
                dropEffect: event.dataTransfer?.dropEffect ?? null,
                text: event.dataTransfer?.getData('text/plain') ?? null,
            });
        });
    }
})();
JS);

            $card = self::elementCenter($page, 'document.querySelector(".project-board-card[data-task-id=\"101\"]")');
            $target = self::elementCenter($page, 'document.querySelector(".project-board-column[data-state-id=\"12\"]")');
            $page->browser()->clearEvents();
            $page->sendCommand('Input.setInterceptDrags', ['enabled' => true]);
            try {
                $page->sendCommand('Input.dispatchMouseEvent', [
                    'type' => 'mouseMoved',
                    'x' => $card['x'],
                    'y' => $card['y'],
                ]);
                $page->sendCommand('Input.dispatchMouseEvent', [
                    'type' => 'mousePressed',
                    'x' => $card['x'],
                    'y' => $card['y'],
                    'button' => 'left',
                    'buttons' => 1,
                    'clickCount' => 1,
                ]);
                for ($step = 1; $step <= 5; $step++) {
                    $page->sendCommand('Input.dispatchMouseEvent', [
                        'type' => 'mouseMoved',
                        'x' => $card['x'] + $step * 6,
                        'y' => $card['y'] + $step * 4,
                        'button' => 'left',
                        'buttons' => 1,
                    ]);
                }

                $intercepted = $page->waitForEvent('Input.dragIntercepted', null, 5.0);
                $dragData = $intercepted['params']['data'] ?? null;
                self::assertIsArray($dragData);
                self::assertSame(16, $dragData['dragOperationsMask'] ?? null, 'Move drag mask must be 16 for effectAllowed move.');
                self::assertSame(
                    [['mimeType' => 'text/plain', 'data' => '101']],
                    $dragData['items'] ?? null,
                );

                foreach (['dragEnter', 'dragOver'] as $type) {
                    $page->sendCommand('Input.dispatchDragEvent', [
                        'type' => $type,
                        'x' => $target['x'],
                        'y' => $target['y'],
                        'data' => $dragData,
                    ]);
                }
                $dragOverState = $page->evaluate(<<<'JS'
({
    dragging: document.querySelectorAll('.project-board-card--dragging').length,
    dragOver: document.querySelectorAll('.project-board-column--drag-over').length,
})
JS);
                self::assertIsArray($dragOverState);
                self::assertSame(1, $dragOverState['dragging']);
                self::assertSame(1, $dragOverState['dragOver']);

                $page->sendCommand('Input.dispatchDragEvent', [
                    'type' => 'drop',
                    'x' => $target['x'],
                    'y' => $target['y'],
                    'data' => $dragData,
                ]);
                $page->sendCommand('Input.dispatchMouseEvent', [
                    'type' => 'mouseReleased',
                    'x' => $target['x'],
                    'y' => $target['y'],
                    'button' => 'left',
                    'buttons' => 0,
                    'clickCount' => 1,
                ]);
                self::waitForCondition(
                    $page,
                    'window.__boardState.moves.length === 1 && window.__board.isBusy() === false '
                    . '&& document.querySelectorAll(".project-board-card--dragging").length === 0 '
                    . '&& document.querySelectorAll(".project-board-column--drag-over").length === 0',
                    'board drop move completion',
                );
                $state = $page->evaluate('({moves: window.__boardState.moves, opened: window.__boardState.opened, drags: window.__boardState.drags})');
                self::assertIsArray($state);
                self::assertSame([['taskId' => '101', 'stateId' => '12']], $state['moves']);
                self::assertSame([], $state['opened']);
                $dragEvents = $state['drags'];
                self::assertIsArray($dragEvents);
                self::assertNotEmpty($dragEvents);
                $byType = [];
                foreach ($dragEvents as $dragEvent) {
                    self::assertTrue($dragEvent['trusted'], 'Drag events must be trusted.');
                    $byType[$dragEvent['type']][] = $dragEvent;
                }
                foreach (['dragstart', 'dragenter', 'dragover', 'drop', 'dragend'] as $type) {
                    self::assertNotEmpty($byType[$type] ?? [], sprintf('Missing trusted %s event.', $type));
                }
                self::assertSame('move', $byType['dragstart'][0]['effectAllowed']);
                self::assertSame('101', $byType['dragstart'][0]['text']);
                self::assertSame('move', $byType['dragover'][0]['dropEffect']);
                self::assertSame('move', $byType['drop'][0]['dropEffect']);
            } finally {
                $page->sendCommand('Input.setInterceptDrags', ['enabled' => false]);
            }
        } finally {
            $browser->closePages();
        }
    }

    public function testUploadTrustedFileSelectionAndFileChooser(): void
    {
        $scratch = self::createScratchDirectory();
        $catPath = $scratch . '/cat.png';
        $dogPath = $scratch . '/dog.png';
        $browser = null;
        try {
            self::assertSame(17, file_put_contents($catPath, str_repeat('A', 17)));
            self::assertSame(29, file_put_contents($dogPath, str_repeat('B', 29)));
            $browser = self::browser();
            $page = self::launchFixturePage($browser);

            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    const xhr = modules.mockXhr(() => ({status: 201, body: null}));
    const restore = modules.useXhr(xhr);
    const view = modules.createUploadView({navigate: () => {}});
    modules.fixture.append(view);
    const input = view.querySelector('input[name="image[]"]');
    const events = [];
    for (const type of ['input', 'change']) {
        input.addEventListener(type, (event) => {
            events.push({
                type,
                trusted: event.isTrusted,
                names: [...event.target.files].map((file) => file.name),
            });
        });
    }
    window.__upload = {view, input, events, xhr, restore};
})();
JS);
            $document = $page->sendCommand('DOM.getDocument');
            $documentRoot = $document['root'] ?? null;
            self::assertIsArray($documentRoot);
            $nodeId = $page->sendCommand('DOM.querySelector', [
                'nodeId' => $documentRoot['nodeId'],
                'selector' => 'input[name="image[]"]',
            ])['nodeId'] ?? null;
            self::assertIsInt($nodeId);
            $page->sendCommand('DOM.setFileInputFiles', [
                'nodeId' => $nodeId,
                'files' => [$catPath, $dogPath],
            ]);
            $selected = $page->evaluate(<<<'JS'
({
    files: [...window.__upload.input.files].map((file) => ({
        name: file.name,
        size: file.size,
        type: file.type,
    })),
    value: window.__upload.input.value,
    events: window.__upload.events,
})
JS);
            self::assertIsArray($selected);
            self::assertSame(
                [
                    ['name' => 'cat.png', 'size' => 17, 'type' => 'image/png'],
                    ['name' => 'dog.png', 'size' => 29, 'type' => 'image/png'],
                ],
                $selected['files'],
            );
            self::assertIsString($selected['value']);
            self::assertStringContainsString('cat.png', $selected['value']);
            self::assertSame(
                [
                    ['type' => 'input', 'trusted' => true, 'names' => ['cat.png', 'dog.png']],
                    ['type' => 'change', 'trusted' => true, 'names' => ['cat.png', 'dog.png']],
                ],
                $selected['events'],
            );

            $submit = self::elementCenter($page, 'window.__upload.view.querySelector("button[type=submit]")');
            self::clickAt($page, $submit['x'], $submit['y']);
            self::waitForCondition(
                $page,
                'window.__upload.xhr.calls.length === 2 && window.__upload.input.files.length === 0 '
                . '&& window.__upload.view.querySelector(".form-message--success").hidden === false',
                'upload completion after trusted submit click',
            );
            $uploaded = $page->evaluate(<<<'JS'
({
    calls: window.__upload.xhr.calls.map((call) => ({
        method: call.method,
        url: call.url,
        names: call.body.getAll('image[]').map((file) => file.name),
    })),
    success: window.__upload.view.querySelector('.form-message--success').textContent,
    errorsHidden: window.__upload.view.querySelector('.upload-errors').hidden,
})
JS);
            self::assertIsArray($uploaded);
            self::assertSame(
                [
                    ['method' => 'POST', 'url' => '/upload-image', 'names' => ['cat.png']],
                    ['method' => 'POST', 'url' => '/upload-image', 'names' => ['dog.png']],
                ],
                $uploaded['calls'],
            );
            self::assertSame('2 images uploaded successfully.', $uploaded['success']);
            self::assertTrue($uploaded['errorsHidden']);

            $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    const view = modules.createUploadView({navigate: () => {}});
    modules.fixture.append(view);
    const input = view.querySelector('input[name="image[]"]');
    const events = [];
    for (const type of ['input', 'change']) {
        input.addEventListener(type, (event) => {
            events.push({
                type,
                trusted: event.isTrusted,
                names: [...event.target.files].map((file) => file.name),
            });
        });
    }
    window.__chooserUpload = {view, input, events};
})();
JS);
            $page->sendCommand('Page.setInterceptFileChooserDialog', ['enabled' => true]);
            try {
                $page->browser()->clearEvents();
                $inputCenter = self::elementCenter($page, 'window.__chooserUpload.input');
                self::clickAt($page, $inputCenter['x'], $inputCenter['y']);
                $chooser = $page->waitForEvent('Page.fileChooserOpened', null, 5.0);
                $chooserParams = $chooser['params'];
                self::assertSame('selectMultiple', $chooserParams['mode'] ?? null);
                $backendNodeId = $chooserParams['backendNodeId'] ?? null;
                self::assertIsInt($backendNodeId);
                $page->sendCommand('DOM.setFileInputFiles', [
                    'files' => [$dogPath],
                    'backendNodeId' => $backendNodeId,
                ]);
            } finally {
                $page->sendCommand('Page.setInterceptFileChooserDialog', ['enabled' => false]);
            }
            $chooserState = $page->evaluate(<<<'JS'
({
    files: [...window.__chooserUpload.input.files].map((file) => ({
        name: file.name,
        size: file.size,
        type: file.type,
    })),
    events: window.__chooserUpload.events,
})
JS);
            self::assertIsArray($chooserState);
            self::assertSame(
                [['name' => 'dog.png', 'size' => 29, 'type' => 'image/png']],
                $chooserState['files'],
            );
            self::assertSame(
                [
                    ['type' => 'input', 'trusted' => true, 'names' => ['dog.png']],
                    ['type' => 'change', 'trusted' => true, 'names' => ['dog.png']],
                ],
                $chooserState['events'],
            );
        } finally {
            $browser?->closePages();
            if (is_dir($scratch)) {
                FileSystemTestUtils::removeDirectoryRecursive($scratch);
            }
        }
    }

    public function testImageViewerTrustedMouseWheelTouchAndFocus(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $geometry = $page->evaluate(<<<'JS'
(async () => {
    const modules = window.__cdpModules;
    const svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="1200">'
        + '<rect width="1600" height="1200" fill="#4a6da7"/></svg>';
    const src = 'data:image/svg+xml,' + encodeURIComponent(svg);
    const viewer = modules.createImageViewer({
        image: {
            id: 7,
            uploadDate: '2026-10-19 10:30:00',
            uploader: 'Upload User',
            width: 1600,
            height: 1200,
            format: 'WEBP',
            fileSize: 1234567,
            sampleSrc: src,
            downloadSrc: src,
        },
    });
    viewer.element.style.width = '400px';
    viewer.element.style.height = '300px';
    modules.fixture.append(viewer.element);
    const image = viewer.element.querySelector('.review-image');
    window.__viewer = {viewer, image, events: []};
    for (const type of ['click', 'pointerdown', 'pointermove', 'pointerup', 'keydown']) {
        image.addEventListener(type, (event) => {
            window.__viewer.events.push({
                type,
                trusted: event.isTrusted,
                prevented: event.defaultPrevented,
            });
        });
    }
    await new Promise((resolve, reject) => {
        if (image.complete && image.naturalWidth > 0) {
            resolve();
            return;
        }
        image.addEventListener('load', resolve, {once: true});
        image.addEventListener('error', () => reject(new Error('Image fixture failed to load.')), {once: true});
    });
    const imageRect = image.getBoundingClientRect();
    const frameRect = viewer.element.getBoundingClientRect();
    return {
        image: {
            x: imageRect.left + imageRect.width / 2,
            y: imageRect.top + imageRect.height / 2,
        },
        frame: {
            x: frameRect.left + frameRect.width / 2,
            y: frameRect.top + frameRect.height / 2,
        },
    };
})()
JS);
            self::assertIsArray($geometry);
            $imagePoint = self::pointFromEvaluation($geometry['image'] ?? null, 'image center');
            $framePoint = self::pointFromEvaluation($geometry['frame'] ?? null, 'frame center');

            self::clickAt($page, $imagePoint['x'], $imagePoint['y']);
            $enlarged = $page->evaluate(<<<'JS'
({
    fullSize: window.__viewer.viewer.element.classList.contains('review-image-frame--full-size'),
    pressed: window.__viewer.image.getAttribute('aria-pressed'),
    focused: document.activeElement === window.__viewer.image,
    scrollWidth: window.__viewer.viewer.element.scrollWidth,
    scrollHeight: window.__viewer.viewer.element.scrollHeight,
    events: window.__viewer.events,
})
JS);
            self::assertIsArray($enlarged);
            self::assertTrue($enlarged['fullSize']);
            self::assertSame('true', $enlarged['pressed']);
            self::assertTrue($enlarged['focused']);
            self::assertSame(1600, $enlarged['scrollWidth']);
            self::assertSame(1200, $enlarged['scrollHeight']);
            self::assertSame(
                ['pointerdown', 'pointerup', 'click'],
                self::eventTypeSet($enlarged['events']),
            );

            $page->sendCommand('Input.dispatchMouseEvent', [
                'type' => 'mouseWheel',
                'x' => $framePoint['x'],
                'y' => $framePoint['y'],
                'deltaX' => 70,
                'deltaY' => 90,
            ]);
            self::waitForCondition(
                $page,
                'window.__viewer.viewer.element.scrollLeft === 70 && window.__viewer.viewer.element.scrollTop === 90',
                'wheel scrolling the enlarged image frame',
            );

            $start = $page->evaluate('({left: window.__viewer.viewer.element.scrollLeft, top: window.__viewer.viewer.element.scrollTop})');
            self::assertIsArray($start);
            $page->evaluate('window.__viewer.events = []');
            $page->sendCommand('Input.dispatchMouseEvent', [
                'type' => 'mouseMoved',
                'x' => $framePoint['x'],
                'y' => $framePoint['y'],
            ]);
            $page->sendCommand('Input.dispatchMouseEvent', [
                'type' => 'mousePressed',
                'x' => $framePoint['x'],
                'y' => $framePoint['y'],
                'button' => 'left',
                'buttons' => 1,
                'clickCount' => 1,
            ]);
            $page->sendCommand('Input.dispatchMouseEvent', [
                'type' => 'mouseMoved',
                'x' => $framePoint['x'] - 40,
                'y' => $framePoint['y'] - 30,
                'button' => 'left',
                'buttons' => 1,
            ]);
            $page->sendCommand('Input.dispatchMouseEvent', [
                'type' => 'mouseMoved',
                'x' => $framePoint['x'] - 60,
                'y' => $framePoint['y'] - 40,
                'button' => 'left',
                'buttons' => 1,
            ]);
            $page->sendCommand('Input.dispatchMouseEvent', [
                'type' => 'mouseReleased',
                'x' => $framePoint['x'] - 60,
                'y' => $framePoint['y'] - 40,
                'button' => 'left',
                'buttons' => 0,
                'clickCount' => 1,
            ]);
            $expectedLeft = (float) $start['left'] + 60;
            $expectedTop = (float) $start['top'] + 40;
            self::waitForCondition(
                $page,
                sprintf(
                    'window.__viewer.viewer.element.scrollLeft === %F && window.__viewer.viewer.element.scrollTop === %F '
                    . '&& window.__viewer.viewer.element.classList.contains("review-image-frame--panning") === false',
                    $expectedLeft,
                    $expectedTop,
                ),
                'mouse drag panning the enlarged image',
            );
            $dragged = $page->evaluate(<<<'JS'
({
    fullSize: window.__viewer.viewer.element.classList.contains('review-image-frame--full-size'),
    events: window.__viewer.events,
})
JS);
            self::assertIsArray($dragged);
            self::assertTrue($dragged['fullSize'], 'Panning must suppress the trailing click toggle.');
            $dragEvents = self::trustedEventTypes($dragged['events'], 'image pan drag');
            self::assertContains('pointerdown', $dragEvents);
            self::assertContains('pointermove', $dragEvents);
            self::assertContains('pointerup', $dragEvents);

            $page->evaluate('window.__viewer.events = []; window.__viewer.viewer.element.scrollLeft = 200; window.__viewer.viewer.element.scrollTop = 150;');
            $page->sendCommand('Emulation.setTouchEmulationEnabled', ['enabled' => true, 'maxTouchPoints' => 1]);
            try {
                $page->sendCommand('Input.dispatchTouchEvent', [
                    'type' => 'touchStart',
                    'touchPoints' => [[
                        'x' => $framePoint['x'],
                        'y' => $framePoint['y'],
                        'id' => 1,
                        'radiusX' => 1,
                        'radiusY' => 1,
                        'force' => 1,
                    ]],
                ]);
                $page->sendCommand('Input.dispatchTouchEvent', [
                    'type' => 'touchMove',
                    'touchPoints' => [[
                        'x' => $framePoint['x'] - 25,
                        'y' => $framePoint['y'] - 20,
                        'id' => 1,
                        'radiusX' => 1,
                        'radiusY' => 1,
                        'force' => 1,
                    ]],
                ]);
                $page->sendCommand('Input.dispatchTouchEvent', [
                    'type' => 'touchMove',
                    'touchPoints' => [[
                        'x' => $framePoint['x'] - 50,
                        'y' => $framePoint['y'] - 40,
                        'id' => 1,
                        'radiusX' => 1,
                        'radiusY' => 1,
                        'force' => 1,
                    ]],
                ]);
                $page->sendCommand('Input.dispatchTouchEvent', [
                    'type' => 'touchEnd',
                    'touchPoints' => [],
                ]);
            } finally {
                $page->sendCommand('Emulation.setTouchEmulationEnabled', ['enabled' => false]);
            }
            self::waitForCondition(
                $page,
                'window.__viewer.viewer.element.scrollLeft === 250 && window.__viewer.viewer.element.scrollTop === 190 '
                . '&& window.__viewer.viewer.element.classList.contains("review-image-frame--panning") === false',
                'touch panning the enlarged image',
            );
            $touched = $page->evaluate(<<<'JS'
({
    fullSize: window.__viewer.viewer.element.classList.contains('review-image-frame--full-size'),
    focused: document.activeElement === window.__viewer.image,
    events: window.__viewer.events,
})
JS);
            self::assertIsArray($touched);
            self::assertTrue($touched['fullSize']);
            self::assertTrue($touched['focused']);
            $touchEvents = self::trustedEventTypes($touched['events'], 'image touch pan');
            self::assertContains('pointerdown', $touchEvents);
            self::assertContains('pointermove', $touchEvents);
            self::assertContains('pointerup', $touchEvents);

            $page->evaluate('window.__viewer.events = []');
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            $shrunk = $page->evaluate(<<<'JS'
({
    fullSize: window.__viewer.viewer.element.classList.contains('review-image-frame--full-size'),
    pressed: window.__viewer.image.getAttribute('aria-pressed'),
    events: window.__viewer.events,
})
JS);
            self::assertIsArray($shrunk);
            self::assertFalse($shrunk['fullSize']);
            self::assertSame('false', $shrunk['pressed']);
            $keyEvents = $shrunk['events'];
            self::assertIsArray($keyEvents);
            self::assertNotEmpty($keyEvents);
            self::assertSame('keydown', $keyEvents[0]['type']);
            self::assertTrue($keyEvents[0]['trusted']);
            self::assertTrue($keyEvents[0]['prevented']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygPasteClipboardTypeAndEventDataFallbacks(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $result = $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    const control = document.createElement('textarea');
    control.value = 'alpha';
    modules.fixture.append(control);
    const editor = modules.attachWysiwygEditor(control);
    editor.surface.focus();
    editor.setSelection({path: [0], offset: 5}, {path: [0], offset: 5});
    document.dispatchEvent(new Event('selectionchange'));
    const paste = new Event('paste', {bubbles: true, cancelable: true});
    Object.defineProperty(paste, 'clipboardData', {
        value: {
            getData(type) {
                if (type === 'text/markdown') {
                    throw new Error('Unsupported clipboard type');
                }
                return type === 'text/plain' ? ' beta' : '';
            },
        },
    });
    editor.surface.dispatchEvent(paste);
    const afterPaste = control.value;
    editor.setSelection({path: [0], offset: 10}, {path: [0], offset: 10});
    document.dispatchEvent(new Event('selectionchange'));
    const beforeInput = new InputEvent('beforeinput', {
        bubbles: true,
        cancelable: true,
        inputType: 'insertFromPaste',
        data: ' **bold**',
    });
    editor.surface.dispatchEvent(beforeInput);
    const afterBeforeInput = control.value;
    const strong = editor.surface.querySelector('strong')?.textContent ?? null;
    const end = editor.serialize().length;
    editor.setSelection({path: [0], offset: end}, {path: [0], offset: end});
    document.dispatchEvent(new Event('selectionchange'));
    editor.surface.dispatchEvent(new InputEvent('input', {
        bubbles: true,
        inputType: 'insertFromPaste',
        data: '!',
    }));
    return {
        pastePrevented: paste.defaultPrevented,
        beforeInputPrevented: beforeInput.defaultPrevented,
        afterPaste,
        afterBeforeInput,
        strong,
        finalValue: control.value,
        serialized: editor.serialize(),
    };
})()
JS);
            self::assertIsArray($result);
            self::assertTrue($result['pastePrevented']);
            self::assertSame('alpha beta', $result['afterPaste']);
            self::assertTrue($result['beforeInputPrevented']);
            self::assertSame('alpha beta **bold**', $result['afterBeforeInput']);
            self::assertSame('bold', $result['strong']);
            self::assertSame('alpha beta **bold**!', $result['finalValue']);
            self::assertSame('alpha beta **bold**!', $result['serialized']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygNativePasteFallbackWhenClipboardAccessIsBlocked(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $result = $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    Object.defineProperty(navigator, 'clipboard', {value: undefined, configurable: true});
    const control = document.createElement('textarea');
    control.value = 'hello';
    modules.fixture.append(control);
    const editor = modules.attachWysiwygEditor(control);
    editor.surface.focus();
    editor.setSelection({path: [0], offset: 5}, {path: [0], offset: 5});
    document.dispatchEvent(new Event('selectionchange'));
    const transfer = {
        types: ['text/plain'],
        getData() {
            throw new Error('Clipboard access disabled');
        },
    };
    const dispatch = (type, inputType = null) => {
        const event = inputType === null
            ? new Event(type, {bubbles: true, cancelable: true})
            : new InputEvent(type, {bubbles: true, cancelable: true, inputType});
        if (type === 'paste') {
            Object.defineProperty(event, 'clipboardData', {value: transfer});
        } else {
            Object.defineProperty(event, 'dataTransfer', {value: transfer});
        }
        editor.surface.dispatchEvent(event);
        return event;
    };
    const paste = dispatch('paste');
    const beforeInput = dispatch('beforeinput', 'insertFromPaste');
    const paragraph = editor.surface.querySelector('p');
    const nativeStrong = document.createElement('strong');
    nativeStrong.textContent = 'Rich';
    const nativeEm = document.createElement('em');
    nativeEm.textContent = ' text';
    paragraph.append(nativeStrong, nativeEm, document.createElement('br'), document.createTextNode('line2'));
    dispatch('input', 'insertFromPaste');
    const first = {
        pastePrevented: paste.defaultPrevented,
        beforeInputPrevented: beforeInput.defaultPrevented,
        value: control.value,
        strong: editor.surface.querySelector('strong')?.textContent ?? null,
        em: editor.surface.querySelector('em')?.textContent ?? null,
    };

    editor.setValue('hello world');
    editor.setSelection({path: [0], offset: 0}, {path: [0], offset: 5});
    document.dispatchEvent(new Event('selectionchange'));
    dispatch('beforeinput', 'insertFromPaste');
    editor.surface.querySelector('p').textContent = '**bye** world';
    dispatch('input', 'insertFromPaste');
    return {
        first,
        second: {
            value: control.value,
            strong: editor.surface.querySelector('strong')?.textContent ?? null,
            serialized: editor.serialize(),
        },
    };
})()
JS);
            self::assertIsArray($result);
            $first = $result['first'] ?? null;
            self::assertIsArray($first);
            self::assertFalse($first['pastePrevented']);
            self::assertFalse($first['beforeInputPrevented']);
            self::assertSame("helloRich text\nline2", $first['value']);
            self::assertNull($first['strong']);
            self::assertNull($first['em']);
            $second = $result['second'] ?? null;
            self::assertIsArray($second);
            self::assertSame('**bye** world', $second['value']);
            self::assertSame('bye', $second['strong']);
            self::assertSame('**bye** world', $second['serialized']);
        } finally {
            $browser->closePages();
        }
    }

    public function testWysiwygNativePasteAcceptsBlockedAndEmptyTransferMetadata(): void
    {
        $browser = self::browser();
        try {
            $page = self::launchFixturePage($browser);
            $result = $page->evaluate(<<<'JS'
(() => {
    const modules = window.__cdpModules;
    Object.defineProperty(navigator, 'clipboard', {value: undefined, configurable: true});
    const control = document.createElement('textarea');
    control.value = 'hello';
    modules.fixture.append(control);
    const editor = modules.attachWysiwygEditor(control);
    const variants = [
        ['throwing types', () => {
            const transfer = {
                getData() {
                    throw new Error('Clipboard access disabled');
                },
            };
            Object.defineProperty(transfer, 'types', {
                get() {
                    throw new Error('Clipboard metadata blocked');
                },
            });
            return transfer;
        }],
        ['empty types', () => ({types: [], getData() { return ''; }})],
        ['missing types', () => ({getData() { return ''; }})],
    ];
    const paths = ['paste', 'beforeinput', 'input'];
    const dispatch = (type, inputType, transfer) => {
        const event = inputType === null
            ? new Event(type, {bubbles: true, cancelable: true})
            : new InputEvent(type, {bubbles: true, cancelable: true, inputType});
        if (type === 'paste') {
            Object.defineProperty(event, 'clipboardData', {value: transfer});
        } else {
            Object.defineProperty(event, 'dataTransfer', {value: transfer});
        }
        editor.surface.dispatchEvent(event);
        return event;
    };
    const results = [];
    for (const [label, makeTransfer] of variants) {
        for (const path of paths) {
            editor.setValue('hello');
            editor.surface.focus();
            editor.setSelection({path: [0], offset: 5}, {path: [0], offset: 5});
            document.dispatchEvent(new Event('selectionchange'));
            const transfer = makeTransfer();
            let prePrevented = null;
            if (path === 'paste') {
                prePrevented = dispatch('paste', null, transfer).defaultPrevented;
            } else if (path === 'beforeinput') {
                prePrevented = dispatch('beforeinput', 'insertFromPaste', transfer).defaultPrevented;
            }
            editor.surface.querySelector('p').append(document.createTextNode(' pasted'));
            const inputEvent = dispatch('input', 'insertFromPaste', transfer);
            results.push({
                label,
                path,
                prePrevented,
                inputPrevented: inputEvent.defaultPrevented,
                value: control.value,
            });
        }
    }
    const blocked = [];
    for (const types of [['text/html'], ['Files']]) {
        editor.setValue('hello');
        editor.surface.focus();
        editor.setSelection({path: [0], offset: 5}, {path: [0], offset: 5});
        document.dispatchEvent(new Event('selectionchange'));
        const transfer = {
            types,
            getData(type) {
                return type === 'text/html' ? '<img src=x>' : '';
            },
        };
        const pastePrevented = dispatch('paste', null, transfer).defaultPrevented;
        const beforePrevented = dispatch('beforeinput', 'insertFromPaste', transfer).defaultPrevented;
        blocked.push({types, pastePrevented, beforePrevented, value: control.value});
    }
    return {results, blocked};
})()
JS);
            self::assertIsArray($result);
            $results = $result['results'] ?? null;
            self::assertIsArray($results);
            self::assertCount(9, $results);
            foreach ($results as $entry) {
                self::assertIsArray($entry);
                $label = (string) ($entry['label'] ?? '') . ' ' . (string) ($entry['path'] ?? '');
                self::assertSame('hello pasted', $entry['value'] ?? null, $label);
                if (($entry['prePrevented'] ?? null) !== null) {
                    self::assertFalse($entry['prePrevented'], $label . ' pre event');
                }
                self::assertFalse($entry['inputPrevented'] ?? null, $label . ' input event');
            }
            $blocked = $result['blocked'] ?? null;
            self::assertIsArray($blocked);
            foreach ($blocked as $entry) {
                self::assertIsArray($entry);
                $label = implode(',', $entry['types'] ?? []);
                self::assertTrue($entry['pastePrevented'] ?? null, $label . ' paste');
                self::assertTrue($entry['beforePrevented'] ?? null, $label . ' beforeinput');
                self::assertSame('hello', $entry['value'] ?? null, $label);
            }
        } finally {
            $browser->closePages();
        }
    }

    private static function launchFixturePage(ChromiumBrowser $browser, bool $grantClipboard = false): CdpPage
    {
        $browser->sendCommand('Browser.resetPermissions');
        if ($grantClipboard) {
            $browser->sendCommand('Browser.grantPermissions', [
                'permissions' => ['clipboardReadWrite', 'clipboardSanitizedWrite'],
                'origin' => 'file://',
            ]);
        }
        $page = $browser->createPage();
        $page->sendCommand('Page.bringToFront');
        $page->sendCommand('Emulation.setFocusEmulationEnabled', ['enabled' => true]);
        $page->navigate('file://' . ROOT_DIR . self::FIXTURE_PATH);
        self::assertTrue(
            $page->evaluate('window.__cdpFixtureReady === true'),
            'The CDP fixture page did not load its frontend modules.',
        );
        self::assertTrue($page->evaluate('document.hasFocus() === true'), 'The CDP fixture target must be focused.');
        return $page;
    }

    /** @return array{x: float, y: float} */
    private static function elementCenter(CdpPage $page, string $elementExpression): array
    {
        $center = $page->evaluate(
            '(() => { const element = ' . $elementExpression . '; '
            . 'if (!(element instanceof Element)) { throw new Error("Element not found."); } '
            . 'const rect = element.getBoundingClientRect(); '
            . 'return {x: rect.left + rect.width / 2, y: rect.top + rect.height / 2}; })()',
        );
        return self::pointFromEvaluation($center, $elementExpression);
    }

    /** @return array{x: float, y: float} */
    private static function rangeCenter(CdpPage $page, string $elementExpression): array
    {
        $center = $page->evaluate(
            '(() => { const element = ' . $elementExpression . '; '
            . 'if (!(element instanceof Element)) { throw new Error("Element not found."); } '
            . 'const range = document.createRange(); range.selectNodeContents(element); '
            . 'const rect = range.getBoundingClientRect(); '
            . 'return {x: rect.left + rect.width / 2, y: rect.top + rect.height / 2}; })()',
        );
        return self::pointFromEvaluation($center, $elementExpression);
    }

    /** @return array{x: float, y: float} */
    private static function pointFromEvaluation(mixed $point, string $description): array
    {
        self::assertIsArray($point, 'Expected a point for ' . $description);
        self::assertIsNumeric($point['x'] ?? null, 'Expected an x coordinate for ' . $description);
        self::assertIsNumeric($point['y'] ?? null, 'Expected a y coordinate for ' . $description);
        return ['x' => (float) $point['x'], 'y' => (float) $point['y']];
    }

    private static function clickAt(CdpPage $page, float $x, float $y, int $clickCount = 1): void
    {
        $page->sendCommand('Input.dispatchMouseEvent', [
            'type' => 'mousePressed',
            'x' => $x,
            'y' => $y,
            'button' => 'left',
            'clickCount' => $clickCount,
        ]);
        $page->sendCommand('Input.dispatchMouseEvent', [
            'type' => 'mouseReleased',
            'x' => $x,
            'y' => $y,
            'button' => 'left',
            'clickCount' => $clickCount,
        ]);
    }

    /** @param list<string> $commands */
    private static function pressKey(
        CdpPage $page,
        string $key,
        string $code,
        int $virtualKeyCode,
        int $modifiers = 0,
        ?string $text = null,
        array $commands = [],
    ): void {
        self::dispatchKey(
            $page,
            $text === null ? 'rawKeyDown' : 'keyDown',
            $key,
            $code,
            $virtualKeyCode,
            $modifiers,
            $text,
            $commands,
        );
        self::dispatchKey($page, 'keyUp', $key, $code, $virtualKeyCode, $modifiers, null, []);
    }

    /** @param list<string> $commands */
    private static function dispatchKey(
        CdpPage $page,
        string $type,
        string $key,
        string $code,
        int $virtualKeyCode,
        int $modifiers,
        ?string $text,
        array $commands,
    ): void {
        $params = [
            'type' => $type,
            'key' => $key,
            'code' => $code,
            'windowsVirtualKeyCode' => $virtualKeyCode,
            'nativeVirtualKeyCode' => $virtualKeyCode,
            'modifiers' => $modifiers,
        ];
        if ($text !== null) {
            $params['text'] = $text;
            $params['unmodifiedText'] = $text;
        }
        if ($commands !== []) {
            $params['commands'] = $commands;
        }
        $page->sendCommand('Input.dispatchKeyEvent', $params);
    }

    private static function typeText(CdpPage $page, string $text): void
    {
        foreach (str_split($text) as $character) {
            if ($character === "\n") {
                self::pressKey($page, 'Enter', 'Enter', 13);
                continue;
            }
            [$key, $code, $virtualKeyCode] = self::characterKey($character);
            self::pressKey($page, $key, $code, $virtualKeyCode, 0, $character);
        }
    }

    /** @return array{string, string, int} */
    private static function characterKey(string $character): array
    {
        return match (true) {
            ctype_alpha($character) => [
                $character,
                'Key' . strtoupper($character),
                ord(strtoupper($character)),
            ],
            ctype_digit($character) => [$character, 'Digit' . $character, ord($character)],
            $character === ' ' => [' ', 'Space', 32],
            $character === '*' => ['*', 'Digit8', 56],
            $character === '`' => ['`', 'Backquote', 192],
            $character === '#' => ['#', 'Digit3', 51],
            $character === '-' => ['-', 'Minus', 189],
            $character === '.' => ['.', 'Period', 190],
            $character === '!' => ['!', 'Digit1', 49],
            $character === '~' => ['~', 'Backquote', 192],
            $character === '|' => ['|', 'Backslash', 220],
            $character === '_' => ['_', 'Minus', 189],
            $character === '[' => ['[', 'BracketLeft', 219],
            $character === ']' => [']', 'BracketRight', 221],
            $character === '(' => ['(', 'Digit9', 57],
            $character === ')' => [')', 'Digit0', 48],
            $character === ':' => [':', 'Semicolon', 186],
            $character === '/' => ['/', 'Slash', 191],
            default => throw new InvalidArgumentException('Unsupported trusted typing character: ' . $character),
        };
    }

    private static function waitForCondition(
        CdpPage $page,
        string $expression,
        string $description,
        float $timeout = 3.0,
    ): void {
        $deadline = microtime(true) + $timeout;
        do {
            if ($page->evaluate($expression)) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Timed out waiting for ' . $description . '; condition: ' . $expression);
    }

    /**
     * @param mixed $events
     * @return list<string>
     */
    private static function trustedEventTypes(mixed $events, string $context): array
    {
        self::assertIsArray($events, $context . ' events must be an array.');
        $types = [];
        foreach ($events as $event) {
            self::assertIsArray($event, $context . ' event must be an array.');
            self::assertTrue($event['trusted'] ?? false, $context . ' events must be trusted.');
            $type = $event['type'] ?? null;
            self::assertIsString($type, $context . ' event must have a type.');
            $types[] = $type;
        }
        return $types;
    }

    /**
     * @param mixed $events
     * @return list<string>
     */
    private static function eventTypeSet(mixed $events): array
    {
        self::assertIsArray($events);
        $types = [];
        foreach ($events as $event) {
            self::assertIsArray($event);
            self::assertTrue($event['trusted'] ?? false);
            $type = $event['type'] ?? null;
            self::assertIsString($type);
            if (!in_array($type, $types, true)) {
                $types[] = $type;
            }
        }
        return $types;
    }

    private static function createScratchDirectory(): string
    {
        $home = getenv('HOME');
        self::assertIsString($home);
        self::assertNotSame('', $home);
        $scratchRoot = rtrim($home, '/') . '/tmp';
        if (!is_dir($scratchRoot) && !mkdir($scratchRoot, 0777, true) && !is_dir($scratchRoot)) {
            throw new RuntimeException('Could not create the CDP scratch root: ' . $scratchRoot);
        }
        $directory = $scratchRoot . '/smc-172-cdp-' . getmypid() . '-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Could not create the CDP scratch directory: ' . $directory);
        }
        return $directory;
    }
}
