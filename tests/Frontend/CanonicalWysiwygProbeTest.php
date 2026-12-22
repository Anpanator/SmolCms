<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use InvalidArgumentException;
use SmolCms\TestUtils\Chromium\CdpPage;
use SmolCms\TestUtils\Chromium\ChromiumBrowser;
use SmolCms\TestUtils\SimpleTestCase;

use function count;
use function ctype_alpha;
use function ctype_digit;
use function json_encode;
use function microtime;
use function ord;
use function str_contains;
use function str_split;
use function strtoupper;
use function usleep;

/**
 * Chromium CDP trusted-input probe for the canonical WYSIWYG model and
 * controller contract (SMC-179) through the production attachWysiwygEditor
 * facade (SMC-180) with trusted browser events.
 */
final class CanonicalWysiwygProbeTest extends SimpleTestCase
{
    private const array WINDOW_ARGUMENTS = ['--window-size=1280,900'];
    private const string FIXTURE_PATH = '/tests/frontend/fixtures/canonicalWysiwyg.html';

    public function testCanonicalRoundTripMatrixInChromium(): void
    {
        $inputs = [
            '',
            "\n",
            "\n\n",
            "\n\n\n",
            "a\n",
            "a\n\n",
            "a\n\n\nb",
            "a\n\n\n\nb",
            "bold\n",
            "a\n\n b\n",
            "*italic* and **bold** and __under__ and a_b_c",
            '* two',
            '2. two',
            '-   spaced',
            '+ three',
            '-> arrow',
            '<-> both',
            'a_b_c',
            '> quote',
            '> quoted **bold**',
            "> first\n> second",
            "> outer\n> > inner",
            ">>> multi\nline two\n\nline four",
            "```\ncode\n```",
            "```js\nconst x = 1;\n```",
            '```const x = 1;```',
            '---',
            "above\n\n---\n\nbelow",
            "# Heading\n\n## Second\n\n### Third\n\n-# Subtle",
            "- one\n  - nested\n    - deeper\n- two",
            "1. first\n2. second",
            "- bullet\n1. ordered",
            '\\*not italic\\* \\`not code\\` \\\\ \\~\\~x\\~\\~',
            '~~strike~~ ||spoiler|| `code`',
            '***bold italic*** __*underline italic*__',
            '[docs](https://example.com/path) [mail](mailto:test@example.com)',
            '[bad](javascript:alert(1)) [ok](https://example.com/?q="<x>")',
            '<img src=x onerror="alert(1)"> **bold**',
            "line one\\\nline two",
            "**bold**\r\n\r\n> quote",
            "a\n\n- one\n  - two\n\n> q\n\n```\nc\n```\n",
            '  # indented heading',
            '> ',
            "> \n",
            '>>>',
            '>>> ',
            '> > ',
            "a\r\rb",
            "\r",
            "a\r",
        ];
        self::assertGreaterThanOrEqual(39, count($inputs));

        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            $result = $page->evaluate(
                '(() => { const {model} = window.__canonicalModules; return '
                . json_encode($inputs)
                . '.map((input) => ({input, output: model.serialize(model.parseDocument(input))})); })()',
            );
            self::assertIsArray($result);
            self::assertCount(count($inputs), $result);
            foreach ($result as $entry) {
                self::assertIsArray($entry);
                self::assertSame(
                    $entry['input'],
                    $entry['output'],
                    'Unchanged markdown must round-trip exactly in Chromium: ' . json_encode($entry['input']),
                );
            }

            $edited = $page->evaluate(<<<'JS'
(() => {
    const {model} = window.__canonicalModules;
    const doc = model.parseDocument('*italic* and a_b_c\n\n2.   two\n\n-> arrow');
    doc.blocks[0].inline = [...doc.blocks[0].inline, {type: 'text', text: 'X'}];
    delete doc.blocks[0].source;
    const output = model.serialize(doc);
    const roundTripped = model.serialize(model.parseDocument(output));
    const rendered = document.createElement('div');
    rendered.append(model.render(model.parseDocument('-> arrow')));
    return {
        output,
        roundTripped,
        arrowText: rendered.textContent,
        hasSentinel: rendered.innerHTML.includes('\u200b'),
        hasMarkerAttr: rendered.innerHTML.includes('data-md-marker'),
    };
})()
JS);
            self::assertIsArray($edited);
            self::assertSame("*italic* and a_b_cX\n\n2.   two\n\n-> arrow", $edited['output']);
            self::assertSame($edited['output'], $edited['roundTripped']);
            self::assertSame('→ arrow', $edited['arrowText']);
            self::assertFalse($edited['hasSentinel']);
            self::assertFalse($edited['hasMarkerAttr']);
        } finally {
            $browser->close();
        }
    }

    public function testProductionFacadePreservesRawSourceRoundTripAndEditIdempotence(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            $matrix = $page->evaluate(<<<'JS'
(() => {
    const {wysiwyg, fixture} = window.__canonicalModules;
    const inputs = [
        '',
        "\n",
        "a\n",
        "bold\n",
        'a\n\n b\n',
        '*italic* and **bold** and __under__ and a_b_c',
        '* two',
        '2. two',
        '-   spaced',
        '+ three',
        '-> arrow',
        '<-> both',
        '> quote',
        "> first\n> second",
        ">>> multi\nline two\n\nline four",
        "```js\nconst x = 1;\n```",
        '---',
        "above\n\n---\n\nbelow",
        "# Heading\n\n## Second\n\n### Third\n\n-# Subtle",
        "- one\n  - nested\n    - deeper\n- two",
        "1. first\n2. second",
        '\\*not italic\\* \\`not code\\` \\\\ \\~\\~x\\~\\~',
        '***bold italic*** __*underline italic*__',
        '[docs](https://example.com/path) [mail](mailto:test@example.com)',
        '<img src=x onerror="alert(1)"> **bold**',
        "a\n\n- one\n  - two\n\n> q\n\n```\nc\n```\n",
        '> ',
        '>>>',
    ];
    const results = [];
    for (const input of inputs) {
        const control = document.createElement('textarea');
        control.value = input;
        fixture.append(control);
        const editor = wysiwyg.attachWysiwygEditor(control);
        const expected = input === '---' ? "---\n\n" : input;
        const serialized = editor.serialize();
        const second = editor.serialize();
        results.push({
            input,
            expected,
            value: control.value,
            serialized,
            second,
            hasSentinel: editor.surface.innerHTML.includes('\u200b'),
            hasMarker: editor.surface.innerHTML.includes('data-md-marker'),
        });
        editor.destroy();
        control.remove();
    }
    return results;
})()
JS);
            self::assertIsArray($matrix);
            foreach ($matrix as $entry) {
                self::assertIsArray($entry);
                self::assertSame($entry['expected'], $entry['serialized'], 'attached editor must round-trip raw source ' . json_encode($entry['input']));
                self::assertSame($entry['serialized'], $entry['second']);
                self::assertSame($entry['input'], $entry['value']);
                self::assertFalse($entry['hasSentinel']);
                self::assertFalse($entry['hasMarker']);
            }

            self::mountEditor($page, '*italic* and **bold** and __under__ and a_b_c');
            $center = self::elementCenter($page, 'window.__canonical.editor.surface');
            self::clickAt($page, $center['x'], $center['y']);
            $page->evaluate(<<<'JS'
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const length = editor.surface.textContent.length;
    editor.setSelection(selection.createAnchor([0], length), selection.createAnchor([0], length));
    document.dispatchEvent(new Event('selectionchange'));
    return true;
})()
JS);
            self::typeText($page, 'X');
            self::assertSame(
                '*italic* and **bold** and __under__ and a_b_cX',
                $page->evaluate('window.__canonical.control.value'),
            );
            self::assertSame(
                $page->evaluate('window.__canonical.control.value'),
                $page->evaluate('window.__canonical.editor.serialize()'),
            );

            self::mountEditor($page, "* two\n\n2. two\n\n-   spaced\n\n+ three\n\n-> arrow\n");
            $center = self::elementCenter($page, 'window.__canonical.editor.surface');
            self::clickAt($page, $center['x'], $center['y']);
            $page->evaluate(<<<'JS'
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    editor.setSelection(selection.createAnchor([4], 7), selection.createAnchor([4], 7));
    document.dispatchEvent(new Event('selectionchange'));
    return true;
})()
JS);
            self::typeText($page, 'X');
            self::assertSame(
                "* two\n\n2. two\n\n-   spaced\n\n+ three\n\n-> arrowX\n",
                $page->evaluate('window.__canonical.control.value'),
            );
        } finally {
            $browser->close();
        }
    }

    public function testTrustedTypingLiveMarkdownUndoRedoAndEscape(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            self::mountEditor($page, '');
            $center = self::elementCenter($page, 'window.__canonical.editor.surface');
            self::clickAt($page, $center['x'], $center['y']);
            self::assertTrue($page->evaluate('document.activeElement === window.__canonical.editor.surface'));

            self::typeText($page, '**bold**');
            $typed = self::editorSnapshot($page);
            self::assertSame('**bold**', $typed['value']);
            self::assertSame('bold', $typed['strongText']);
            self::assertSame('bold', $typed['surfaceText']);
            self::assertFalse($typed['hasSentinel']);

            // Model-level undo/redo catches live markdown transactions through
            // trusted Ctrl+Z and Ctrl+Shift+Z keyboard events.
            self::pressKey($page, 'z', 'KeyZ', 90, 2);
            self::assertSame('**bold*', $page->evaluate('window.__canonical.control.value'));
            self::pressKey($page, 'z', 'KeyZ', 90, 2 | 8);
            self::assertSame('**bold**', $page->evaluate('window.__canonical.control.value'));
            self::assertSame('bold', $page->evaluate(
                'window.__canonical.editor.surface.querySelector("strong")?.textContent ?? null',
            ));
            // CDP editing command undo must not bypass the model history.
            self::pressKey($page, 'z', 'KeyZ', 90, 2, null, ['undo']);
            self::assertSame('**bold*', $page->evaluate('window.__canonical.control.value'));
            self::pressKey($page, 'z', 'KeyZ', 90, 2 | 8);
            self::assertSame('**bold**', $page->evaluate('window.__canonical.control.value'));

            // Toolbar command + undo/redo.
            self::mountEditor($page, 'hello world');
            self::selectRange($page, [0], 0, [0], 11);
            self::assertTrue($page->evaluate('document.activeElement === window.__canonical.editor.surface'));
            $boldButton = self::elementCenter(
                $page,
                'window.__canonical.editor.toolbar.querySelector("[data-wysiwyg-command=\\"bold\\"]")',
            );
            self::clickAt($page, $boldButton['x'], $boldButton['y']);
            self::assertSame('**hello world**', $page->evaluate('window.__canonical.control.value'));
            self::pressKey($page, 'z', 'KeyZ', 90, 2);
            self::assertSame('hello world', $page->evaluate('window.__canonical.control.value'));
            self::pressKey($page, 'y', 'KeyY', 89, 2);
            self::assertSame('**hello world**', $page->evaluate('window.__canonical.control.value'));

            // Escape disables active inline formatting without changing raw
            // markdown and makes the next trusted input unformatted.
            self::mountEditor($page, 'hello **bold**');
            self::selectRange($page, [0], 6, [0], 10);
            self::assertSame('true', $page->evaluate(
                'window.__canonical.editor.toolbar.querySelector("[data-wysiwyg-command=\\"bold\\"]").getAttribute("aria-pressed")',
            ));
            self::pressKey($page, 'Escape', 'Escape', 27);
            $escaped = self::editorSnapshot($page);
            self::assertSame('hello **bold**', $escaped['value']);
            self::assertSame('false', $escaped['boldPressed']);
            self::typeText($page, 'X');
            self::assertSame('hello X', $page->evaluate('window.__canonical.control.value'));
            self::assertSame(null, $page->evaluate(
                'window.__canonical.editor.surface.querySelector("strong")',
            ));

            // Escape from a heading leaves existing text untouched and puts
            // subsequent typing into a fresh plain paragraph.
            self::mountEditor($page, '# Title');
            self::selectRange($page, [0], 7, [0], 7);
            self::assertSame('true', $page->evaluate(
                'window.__canonical.editor.toolbar.querySelector("[data-wysiwyg-command=\\"heading\\"]").getAttribute("aria-pressed")',
            ));
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::assertSame('false', $page->evaluate(
                'window.__canonical.editor.toolbar.querySelector("[data-wysiwyg-command=\\"heading\\"]").getAttribute("aria-pressed")',
            ));
            self::assertSame('# Title', $page->evaluate('window.__canonical.control.value'));
            self::typeText($page, 'plain');
            self::assertSame("# Title\n\nplain", $page->evaluate('window.__canonical.control.value'));
        } finally {
            $browser->close();
        }
    }

    public function testTrustedEnterCaretPlacement(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    const paragraphs = [...editor.surface.querySelectorAll('p')];
    const paragraph = element?.closest ? element.closest('p') : null;
    return {
        value: control.value,
        paragraphs: paragraphs.map((entry) => entry.textContent),
        blockquoteParagraphs: [...editor.surface.querySelectorAll('blockquote p')]
            .map((entry) => entry.textContent),
        listItems: [...editor.surface.querySelectorAll('li')].map((entry) => entry.textContent),
        paragraphIndex: paragraph ? paragraphs.indexOf(paragraph) : -1,
        anchor: editor.getState().selection.anchor,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $clickSurface = static function (CdpPage $page): void {
                $center = self::elementCenter($page, 'window.__canonical.editor.surface');
                self::clickAt($page, $center['x'], $center['y']);
            };

            self::mountEditor($page, '');
            $clickSurface($page);
            $page->evaluate(<<<'JS'
(() => {
    window.__canonicalInputEvents = [];
    const surface = window.__canonical.editor.surface;
    for (const type of ['keydown', 'beforeinput', 'input']) {
        surface.addEventListener(type, (event) => {
            window.__canonicalInputEvents.push({type, trusted: event.isTrusted});
        });
    }
})()
JS);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            $emptyEnter = $snapshot($page);
            self::assertSame("\n\n", $emptyEnter['value']);
            self::assertSame('', $emptyEnter['paragraphs'][0]);
            self::assertSame('', $emptyEnter['paragraphs'][1]);
            self::assertSame(1, $emptyEnter['paragraphIndex']);
            self::assertSame([1], $emptyEnter['anchor']['path']);
            self::assertSame(0, $emptyEnter['anchor']['offset']);
            self::typeText($page, 'next');
            $emptyTyped = $snapshot($page);
            self::assertSame("\n\nnext", $emptyTyped['value']);
            self::assertSame(['', 'next'], $emptyTyped['paragraphs']);
            self::assertSame(1, $emptyTyped['paragraphIndex']);
            $events = $page->evaluate('window.__canonicalInputEvents');
            self::assertIsArray($events);
            self::assertNotEmpty($events);
            foreach ($events as $event) {
                self::assertIsArray($event);
                self::assertTrue($event['trusted'] ?? false, 'Enter caret keyboard events must be trusted.');
            }

            self::mountEditor($page, 'first');
            $clickSurface($page);
            self::pressKey($page, 'End', 'End', 35);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'second');
            $nonEmptyEnter = $snapshot($page);
            self::assertSame("first\n\nsecond", $nonEmptyEnter['value']);
            self::assertSame(['first', 'second'], $nonEmptyEnter['paragraphs']);
            self::assertSame(1, $nonEmptyEnter['paragraphIndex']);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'third');
            $repeatedEnter = $snapshot($page);
            self::assertSame("first\n\nsecond\n\n\n\nthird", $repeatedEnter['value']);
            self::assertSame(['first', 'second', '', 'third'], $repeatedEnter['paragraphs']);
            self::assertSame(3, $repeatedEnter['paragraphIndex']);
            self::assertSame([3], $repeatedEnter['anchor']['path']);

            self::mountEditor($page, '> quote');
            $quote = self::elementCenter($page, 'window.__canonical.editor.surface.querySelector("blockquote p")');
            self::clickAt($page, $quote['x'], $quote['y']);
            self::pressKey($page, 'End', 'End', 35);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'next');
            $quoteEnter = $snapshot($page);
            self::assertSame("> quote\n>\n>\n>\n> next", $quoteEnter['value']);
            self::assertSame(['quote', '', 'next'], $quoteEnter['blockquoteParagraphs']);

            self::mountEditor($page, '- one');
            $item = self::elementCenter($page, 'window.__canonical.editor.surface.querySelector("li")');
            self::clickAt($page, $item['x'], $item['y']);
            self::pressKey($page, 'End', 'End', 35);
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::typeText($page, 'two');
            $listEnter = $snapshot($page);
            self::assertSame("- one\n- two", $listEnter['value']);
            self::assertSame(['one', 'two'], $listEnter['listItems']);
            self::assertSame('0,items,1', implode(',', $listEnter['anchor']['path']));
        } finally {
            $browser->close();
        }
    }

    public function testTrustedLiveInlineCodeContinuationAndExit(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: control.value,
        inCode: element?.closest('code.wysiwyg-inline-code')?.textContent ?? null,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        paragraphIndex: [...editor.surface.querySelectorAll('p')].indexOf(element?.closest?.('p') ?? null),
        anchor: editor.getState().selection.anchor,
        surfaceText: editor.surface.textContent,
    };
})()
JS);
                self::assertIsArray($result);
                return $result;
            };
            $clickSurface = static function (CdpPage $page): void {
                $center = self::elementCenter($page, 'window.__canonical.editor.surface');
                self::clickAt($page, $center['x'], $center['y']);
            };

            self::mountEditor($page, '');
            $clickSurface($page);
            self::typeText($page, '`test`');
            $live = $snapshot($page);
            self::assertSame('`test`', $live['value']);
            self::assertSame('test', $live['codeText']);
            self::assertSame('test', $live['inCode']);
            self::assertSame(4, $live['anchor']['offset']);

            self::typeText($page, 'more');
            $continued = $snapshot($page);
            self::assertSame('`testmore`', $continued['value']);
            self::assertSame('testmore', $continued['codeText']);
            self::assertSame('testmore', $continued['inCode']);
            self::assertSame(8, $continued['anchor']['offset']);

            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $exited = $snapshot($page);
            self::assertSame('`testmore`', $exited['value']);
            self::assertNull($exited['inCode'], 'ArrowRight must move the caret outside the inline code.');
            self::assertSame('testmore', $exited['codeText']);
            self::typeText($page, 'X');
            $outsideTyped = $snapshot($page);
            self::assertSame('`testmore`X', $outsideTyped['value']);
            self::assertSame('testmore', $outsideTyped['codeText']);
            self::assertNull($outsideTyped['inCode']);

            self::mountEditor($page, 'world');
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

            self::mountEditor($page, '');
            $clickSurface($page);
            self::typeText($page, '`test`');
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            $enterExit = $snapshot($page);
            self::assertSame("`test`\n\n", $enterExit['value']);
            self::assertSame('test', $enterExit['codeText']);
            self::assertSame(1, $enterExit['paragraphIndex']);
            self::typeText($page, 'next');
            $enterTyped = $snapshot($page);
            self::assertSame("`test`\n\nnext", $enterTyped['value']);
            self::assertSame('test', $enterTyped['codeText']);
            self::assertNull($enterTyped['inCode']);

            self::mountEditor($page, '');
            $clickSurface($page);
            self::typeText($page, '`test`');
            self::pressKey($page, 'Enter', 'Enter', 13, 8, "\r");
            $lineBreakExit = $snapshot($page);
            self::assertSame('`test`', $lineBreakExit['value']);
            self::assertNull($lineBreakExit['inCode']);
            self::typeText($page, 'next');
            $lineBreakTyped = $snapshot($page);
            self::assertSame("`test`\nnext", $lineBreakTyped['value']);
            self::assertSame('test', $lineBreakTyped['codeText']);
            self::assertNull($lineBreakTyped['inCode']);

            self::mountEditor($page, '');
            $clickSurface($page);
            self::typeText($page, '`test`');
            self::pressKey($page, 'Home', 'Home', 36);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::assertNull($snapshot($page)['inCode']);
            self::typeText($page, 'X');
            $leftExited = $snapshot($page);
            self::assertSame('X`test`', $leftExited['value']);
            self::assertSame('test', $leftExited['codeText']);
        } finally {
            $browser->close();
        }
    }

    public function testTrustedInlineCodeDeletionLinkToolbarAndEscapeAffinity(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: control.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        codePressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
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
                $center = self::elementCenter($page, 'window.__canonical.editor.surface');
                self::clickAt($page, $center['x'], $center['y']);
            };
            $setInsideCode = static function (CdpPage $page, array $path, int $offset): void {
                $payload = json_encode(['path' => $path, 'offset' => $offset]);
                $placed = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const data = {$payload};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor(data.path, data.offset, 'inside-code'),
        selection.createAnchor(data.path, data.offset, 'inside-code'),
    );
    document.dispatchEvent(new Event('selectionchange'));
    const anchor = editor.getState().selection.anchor;
    return anchor.offset === data.offset
        && JSON.stringify(anchor.path) === JSON.stringify(data.path);
})()
JS);
                self::assertTrue($placed);
            };

            // Backspace from inside inline code after a trusted ArrowLeft
            // must keep continuation affinity at the code start.
            self::mountEditor($page, '');
            $clickSurface($page);
            self::typeText($page, '`ab`');
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            $interior = $snapshot($page);
            self::assertSame(1, $interior['anchor']['offset']);
            self::assertSame('true', $interior['codePressed']);
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $backspaced = $snapshot($page);
            self::assertSame('`b`', $backspaced['value']);
            self::assertSame(0, $backspaced['anchor']['offset']);
            self::assertSame('inside-code', $backspaced['anchor']['affinity'] ?? null);
            self::assertSame('true', $backspaced['codePressed']);
            self::typeText($page, 'X');
            $backspacedTyped = $snapshot($page);
            self::assertSame('`Xb`', $backspacedTyped['value']);
            self::assertSame('Xb', $backspacedTyped['codeText']);
            self::assertSame('Xb', $backspacedTyped['inCode']);

            // Delete from inside inline code must keep affinity at the code end.
            self::mountEditor($page, '');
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
            $deletedTyped = $snapshot($page);
            self::assertSame('`aX`', $deletedTyped['value']);
            self::assertSame('aX', $deletedTyped['codeText']);
            self::assertSame('aX', $deletedTyped['inCode']);

            // Ctrl+Backspace/Ctrl+Delete word deletion inside inline code.
            self::mountEditor($page, '');
            $clickSurface($page);
            self::typeText($page, '`test more`');
            self::pressKey($page, 'Backspace', 'Backspace', 8, 2);
            $wordBackward = $snapshot($page);
            self::assertSame('` test  `', $wordBackward['value']);
            self::assertSame('test ', $wordBackward['codeText']);
            self::assertSame(5, $wordBackward['anchor']['offset']);
            self::assertSame('inside-code', $wordBackward['anchor']['affinity'] ?? null);
            self::assertSame('true', $wordBackward['codePressed']);
            self::typeText($page, 'X');
            $wordBackwardTyped = $snapshot($page);
            self::assertSame('`test X`', $wordBackwardTyped['value']);
            self::assertSame('test X', $wordBackwardTyped['codeText']);

            self::mountEditor($page, '`test more`');
            $setInsideCode($page, [0], 5);
            self::assertSame('true', $snapshot($page)['codePressed'] ?? null);
            self::pressKey($page, 'Delete', 'Delete', 46, 2);
            $wordForward = $snapshot($page);
            self::assertSame('` test  `', $wordForward['value']);
            self::assertSame('test ', $wordForward['codeText']);
            self::assertSame(5, $wordForward['anchor']['offset']);
            self::assertSame('inside-code', $wordForward['anchor']['affinity'] ?? null);
            self::typeText($page, 'X');
            self::assertSame('`test X`', $snapshot($page)['value']);

            // Delete at a code boundary that merges the next block must
            // preserve continuation affinity.
            self::mountEditor($page, "`test`\n\nworld");
            $setInsideCode($page, [0], 4);
            self::assertSame('true', $snapshot($page)['codePressed'] ?? null);
            self::pressKey($page, 'Delete', 'Delete', 46);
            $boundaryDelete = $snapshot($page);
            self::assertSame('`test`world', $boundaryDelete['value']);
            self::assertSame(4, $boundaryDelete['anchor']['offset']);
            self::assertSame('inside-code', $boundaryDelete['anchor']['affinity'] ?? null);
            self::assertSame('true', $boundaryDelete['codePressed']);
            self::typeText($page, 'X');
            $boundaryTyped = $snapshot($page);
            self::assertSame('`testX`world', $boundaryTyped['value']);
            self::assertSame('testX', $boundaryTyped['codeText']);
            self::assertSame('testX', $boundaryTyped['inCode']);

            // Typing and trusted plain-text paste at inline-code start
            // inside a link must stay inside both containers.
            self::mountEditor($page, '[`ab`](https://e.com)');
            $setInsideCode($page, [0], 0);
            self::assertSame('true', $snapshot($page)['codePressed'] ?? null);
            self::typeText($page, 'X');
            $linkTyped = $snapshot($page);
            self::assertSame('[`Xab`](https://e.com)', $linkTyped['value']);
            self::assertSame('Xab', $linkTyped['codeText']);
            self::assertSame('Xab', $linkTyped['linkText']);
            self::assertSame('https://e.com', $linkTyped['linkHref']);
            self::assertSame('Xab', $linkTyped['inCode']);
            self::assertSame('Xab', $linkTyped['inLink']);

            self::mountEditor($page, '[`ab`](https://e.com)');
            $setInsideCode($page, [0], 0);
            self::assertTrue($page->evaluate(
                'navigator.clipboard.writeText("Y").then(() => true)',
            ));
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "[`Yab`](https://e.com)"',
                'plain-text paste at inline-code start inside link',
            );
            $linkPasted = $snapshot($page);
            self::assertSame('Yab', $linkPasted['codeText']);
            self::assertSame('Yab', $linkPasted['linkText']);
            self::assertSame('https://e.com', $linkPasted['linkHref']);
            self::assertSame('Yab', $linkPasted['inCode']);
            self::assertSame('Yab', $linkPasted['inLink']);

            // ArrowLeft/ArrowRight transitions at code boundaries inside links.
            self::mountEditor($page, '[`ab`](https://e.com)');
            $setInsideCode($page, [0], 0);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            $leftExit = $snapshot($page);
            self::assertNull($leftExit['anchor']['affinity'] ?? null);
            self::assertSame('false', $leftExit['codePressed']);
            self::typeText($page, 'X');
            $leftTyped = $snapshot($page);
            self::assertSame('X[`ab`](https://e.com)', $leftTyped['value']);
            self::assertSame('ab', $leftTyped['codeText']);
            self::assertSame('ab', $leftTyped['linkText']);

            self::mountEditor($page, '[x `ab`](https://e.com)');
            $setInsideCode($page, [0], 2);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::assertSame('false', $snapshot($page)['codePressed']);
            self::typeText($page, 'X');
            $labelTyped = $snapshot($page);
            self::assertSame('[x X`ab`](https://e.com)', $labelTyped['value']);
            self::assertSame('x Xab', $labelTyped['linkText']);
            self::assertSame('ab', $labelTyped['codeText']);
            self::assertSame('x Xab', $labelTyped['inLink']);

            self::mountEditor($page, '[`ab`](https://e.com)');
            $setInsideCode($page, [0], 0);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $arrowReenter = $snapshot($page);
            self::assertSame('true', $arrowReenter['codePressed']);
            self::assertSame('ab', $arrowReenter['inCode']);
            self::typeText($page, 'X');
            $arrowReenterTyped = $snapshot($page);
            self::assertSame('[`aXb`](https://e.com)', $arrowReenterTyped['value']);
            self::assertSame('aXb', $arrowReenterTyped['codeText']);
            self::assertSame('aXb', $arrowReenterTyped['linkText']);

            self::mountEditor($page, '[link](https://e.com)`ab`');
            $setInsideCode($page, [0], 4);
            self::typeText($page, 'X');
            $afterLink = $snapshot($page);
            self::assertSame('[link](https://e.com)`Xab`', $afterLink['value']);
            self::assertSame('link', $afterLink['linkText']);
            self::assertSame('Xab', $afterLink['codeText']);

            // Mid-leaf and leading code boundaries must activate toolbar
            // state and Escape suppression only with inside-code affinity.
            self::mountEditor($page, 'world');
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
            self::assertSame('false', $midLeafTyped['codePressed']);

            self::mountEditor($page, 'world `test`');
            $setInsideCode($page, [0], 6);
            $leadingMidLeaf = $snapshot($page);
            self::assertSame('true', $leadingMidLeaf['codePressed']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            $leadingMidLeafEscaped = $snapshot($page);
            self::assertSame('false', $leadingMidLeafEscaped['codePressed']);
            self::assertContains('inline-code', $leadingMidLeafEscaped['suppressedInline']);
            self::typeText($page, 'X');
            $leadingMidLeafTyped = $snapshot($page);
            self::assertSame('world X`test`', $leadingMidLeafTyped['value']);
            self::assertSame('test', $leadingMidLeafTyped['codeText']);

            self::mountEditor($page, '`test`world');
            $setInsideCode($page, [0], 0);
            self::assertSame('true', $snapshot($page)['codePressed']);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            $leadingExit = $snapshot($page);
            self::assertNull($leadingExit['anchor']['affinity'] ?? null);
            self::assertSame('false', $leadingExit['codePressed']);
            self::typeText($page, 'X');
            $leadingExitedTyped = $snapshot($page);
            self::assertSame('X`test`world', $leadingExitedTyped['value']);
            self::assertSame('test', $leadingExitedTyped['codeText']);

            self::mountEditor($page, '');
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
            $browser->close();
        }
    }

    public function testTrustedInlineCodeNestedContainerDeletionPasteAndEscape(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: control.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        codePressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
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
            $setInsideCode = static function (CdpPage $page, array $path, int $offset): void {
                $payload = json_encode(['path' => $path, 'offset' => $offset]);
                $placed = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const data = {$payload};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor(data.path, data.offset, 'inside-code'),
        selection.createAnchor(data.path, data.offset, 'inside-code'),
    );
    document.dispatchEvent(new Event('selectionchange'));
    const anchor = editor.getState().selection.anchor;
    return anchor.offset === data.offset
        && JSON.stringify(anchor.path) === JSON.stringify(data.path);
})()
JS);
                self::assertTrue($placed);
            };
            $pastePlain = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($expected),
                    'plain-text paste ' . json_encode($text),
                );
            };

            // Linked inline code keeps a single link when Backspace/Delete or
            // word deletion removes code characters.
            self::mountEditor($page, '[x `ab` y](https://e.com)');
            $setInsideCode($page, [0], 3);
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
            self::assertSame('Xb', $backspacedTyped['codeText']);
            self::assertSame('x Xb y', $backspacedTyped['linkText']);

            self::mountEditor($page, '[x `ab` y](https://e.com)');
            $setInsideCode($page, [0], 3);
            self::pressKey($page, 'Delete', 'Delete', 46);
            $deleted = $snapshot($page);
            self::assertSame('[x `a` y](https://e.com)', $deleted['value']);
            self::assertSame('a', $deleted['codeText']);
            self::assertSame('x a y', $deleted['linkText']);
            self::assertSame('https://e.com', $deleted['linkHref']);
            self::typeText($page, 'X');
            $deletedTyped = $snapshot($page);
            self::assertSame('[x `aX` y](https://e.com)', $deletedTyped['value']);
            self::assertSame('aX', $deletedTyped['codeText']);
            self::assertSame('x aX y', $deletedTyped['linkText']);

            self::mountEditor($page, '[`test more`](https://e.com)');
            $setInsideCode($page, [0], 5);
            self::pressKey($page, 'Backspace', 'Backspace', 8, 2);
            $wordBackward = $snapshot($page);
            self::assertSame('[`more`](https://e.com)', $wordBackward['value']);
            self::assertSame('more', $wordBackward['codeText']);
            self::assertSame('more', $wordBackward['linkText']);
            self::assertSame('https://e.com', $wordBackward['linkHref']);
            self::typeText($page, 'X');
            self::assertSame('[`Xmore`](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, '[`test more`](https://e.com)');
            $setInsideCode($page, [0], 4);
            self::pressKey($page, 'Delete', 'Delete', 46, 2);
            $wordForward = $snapshot($page);
            self::assertSame('[`test`](https://e.com)', $wordForward['value']);
            self::assertSame('test', $wordForward['codeText']);
            self::assertSame('test', $wordForward['linkText']);
            self::assertSame('https://e.com', $wordForward['linkHref']);

            self::mountEditor($page, '**`ab`**');
            $setInsideCode($page, [0], 1);
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            $wrappedBackspace = $snapshot($page);
            self::assertSame('**`b`**', $wrappedBackspace['value']);
            self::assertSame('b', $wrappedBackspace['strongText']);
            self::assertSame('b', $wrappedBackspace['codeText']);

            self::mountEditor($page, '**[x `ab` y](https://e.com)**');
            $setInsideCode($page, [0], 3);
            self::pressKey($page, 'Delete', 'Delete', 46);
            $wrappedLink = $snapshot($page);
            self::assertSame('**[x `a` y](https://e.com)**', $wrappedLink['value']);
            self::assertSame('x a y', $wrappedLink['strongText']);
            self::assertSame('x a y', $wrappedLink['linkText']);
            self::assertSame('https://e.com', $wrappedLink['linkHref']);
            self::assertSame('a', $wrappedLink['codeText']);

            // Plain-text paste at/inside wrapper-nested inline code follows the
            // same container-preserving path as typing.
            self::mountEditor($page, '**[`ab`](https://e.com)**');
            $setInsideCode($page, [0], 0);
            $pastePlain($page, 'Y', '**[`Yab`](https://e.com)**');
            $pastedStart = $snapshot($page);
            self::assertSame('Yab', $pastedStart['strongText']);
            self::assertSame('Yab', $pastedStart['linkText']);
            self::assertSame('Yab', $pastedStart['codeText']);
            self::assertSame('https://e.com', $pastedStart['linkHref']);
            self::assertSame('Yab', $pastedStart['inCode']);
            self::assertSame('Yab', $pastedStart['inLink']);

            self::mountEditor($page, '**[`ab`](https://e.com)**');
            $setInsideCode($page, [0], 2);
            $pastePlain($page, 'Y', '**[`abY`](https://e.com)**');
            $pastedEnd = $snapshot($page);
            self::assertSame('abY', $pastedEnd['linkText']);
            self::assertSame('abY', $pastedEnd['codeText']);
            self::assertSame('https://e.com', $pastedEnd['linkHref']);

            self::mountEditor($page, '**[`ab`](https://e.com)**');
            $setInsideCode($page, [0], 1);
            $pastePlain($page, 'Y', '**[`aYb`](https://e.com)**');
            $pastedInside = $snapshot($page);
            self::assertSame('aYb', $pastedInside['strongText']);
            self::assertSame('aYb', $pastedInside['linkText']);
            self::assertSame('aYb', $pastedInside['codeText']);
            self::assertSame('https://e.com', $pastedInside['linkHref']);

            self::mountEditor($page, '**`ab`**');
            $setInsideCode($page, [0], 0);
            $pastePlain($page, 'Y', '**`Yab`**');
            self::assertSame('Yab', $snapshot($page)['strongText']);

            self::mountEditor($page, '**`ab`**');
            $setInsideCode($page, [0], 1);
            $pastePlain($page, 'Y', '**`aYb`**');
            $pastedWrapperInside = $snapshot($page);
            self::assertSame('aYb', $pastedWrapperInside['strongText']);
            self::assertSame('aYb', $pastedWrapperInside['codeText']);

            self::mountEditor($page, '**`ab`**');
            $setInsideCode($page, [0], 2);
            $pastePlain($page, 'Y', '**`abY`**');
            self::assertSame('abY', $snapshot($page)['strongText']);

            // Escape suppression at a code start inside a labeled link must
            // insert plain text without splitting or duplicating the link.
            self::mountEditor($page, '[x `ab` y](https://e.com)');
            $setInsideCode($page, [0], 2);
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
            $browser->close();
        }
    }

    public function testTrustedInlineCodeSelectionDeletionCutAndPasteAffinity(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: control.value,
        selectedText: selection?.toString() ?? '',
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
        codePressed: editor.toolbar.querySelector('[data-wysiwyg-command="inline-code"]')?.getAttribute('aria-pressed'),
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
                array $path,
                int $offset,
                string $expected,
            ) use ($snapshot): void {
                $payload = json_encode(['path' => $path, 'offset' => $offset]);
                $result = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const data = {$payload};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor(data.path, data.offset, 'inside-code'),
        selection.createAnchor(data.path, data.offset, 'inside-code'),
    );
    document.dispatchEvent(new Event('selectionchange'));
    return true;
})()
JS);
                self::assertTrue($result);
                self::pressKey($page, 'ArrowRight', 'ArrowRight', 39, 8);
                self::assertSame($expected, $snapshot($page)['selectedText']);
            };
            $selectEndChar = static function (
                CdpPage $page,
                array $path,
                int $offset,
                string $expected,
            ) use ($snapshot): void {
                $payload = json_encode(['path' => $path, 'offset' => $offset]);
                $result = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const data = {$payload};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor(data.path, data.offset, 'inside-code'),
        selection.createAnchor(data.path, data.offset, 'inside-code'),
    );
    document.dispatchEvent(new Event('selectionchange'));
    return true;
})()
JS);
                self::assertTrue($result);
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
                    'window.__canonical.control.value === ' . json_encode($expected),
                    'plain-text replacement paste ' . json_encode($text),
                );
            };

            self::mountEditor($page, '`ab`');
            $selectStartChar($page, [0], 0, 'a');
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

            self::mountEditor($page, '`ab`');
            $selectStartChar($page, [0], 0, 'a');
            self::pressKey($page, 'Delete', 'Delete', 46);
            $deletedStart = $snapshot($page);
            self::assertSame('`b`', $deletedStart['value']);
            self::assertSame('inside-code', $deletedStart['anchor']['affinity'] ?? null);
            self::assertSame('true', $deletedStart['codePressed']);
            self::assertSame('b', $deletedStart['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`Xb`', $snapshot($page)['value']);

            self::mountEditor($page, '`ab`');
            $selectEndChar($page, [0], 2, 'b');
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

            self::mountEditor($page, '`ab`');
            $selectEndChar($page, [0], 2, 'b');
            self::pressKey($page, 'Delete', 'Delete', 46);
            $deletedEnd = $snapshot($page);
            self::assertSame('`a`', $deletedEnd['value']);
            self::assertSame('inside-code', $deletedEnd['anchor']['affinity'] ?? null);
            self::assertSame('true', $deletedEnd['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('`aX`', $snapshot($page)['value']);

            foreach ([[1, 'Alt'], [2, 'Ctrl'], [4, 'Meta']] as [$modifier, $label]) {
                foreach ([['Backspace', 8], ['Delete', 46]] as [$key, $virtualKeyCode]) {
                    self::mountEditor($page, '`ab`');
                    $selectStartChar($page, [0], 0, 'a');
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

            self::mountEditor($page, '[x `ab` y](https://e.com)');
            $selectStartChar($page, [0], 2, 'a');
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

            self::mountEditor($page, '[x `ab` y](https://e.com)');
            $selectEndChar($page, [0], 4, 'b');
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

            self::mountEditor($page, '**[x `ab` y](https://e.com)**');
            $selectStartChar($page, [0], 2, 'a');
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

            self::mountEditor($page, '`ab`');
            $selectStartChar($page, [0], 0, 'a');
            self::pressKey($page, 'x', 'KeyX', 88, 2, null, ['cut']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "`b`"',
                'cut selection at inline-code start',
            );
            $cutStart = $snapshot($page);
            self::assertSame(0, $cutStart['anchor']['offset']);
            self::assertSame('inside-code', $cutStart['anchor']['affinity'] ?? null);
            self::assertSame('true', $cutStart['codePressed']);
            self::assertSame('b', $cutStart['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`Xb`', $snapshot($page)['value']);

            self::mountEditor($page, '`ab`');
            $selectEndChar($page, [0], 2, 'b');
            self::pressKey($page, 'x', 'KeyX', 88, 2, null, ['cut']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "`a`"',
                'cut selection at inline-code end',
            );
            $cutEnd = $snapshot($page);
            self::assertSame(1, $cutEnd['anchor']['offset']);
            self::assertSame('inside-code', $cutEnd['anchor']['affinity'] ?? null);
            self::assertSame('true', $cutEnd['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('`aX`', $snapshot($page)['value']);

            self::mountEditor($page, '`abc`');
            $selectStartChar($page, [0], 0, 'a');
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

            self::mountEditor($page, '`abc`');
            $selectEndChar($page, [0], 3, 'c');
            $pastePlain($page, 'X', '`abX`');
            $pastedEnd = $snapshot($page);
            self::assertSame(3, $pastedEnd['anchor']['offset']);
            self::assertSame('inside-code', $pastedEnd['anchor']['affinity'] ?? null);
            self::assertSame('true', $pastedEnd['codePressed']);
            self::assertSame('abX', $pastedEnd['inCode']);
            self::typeText($page, 'Y');
            self::assertSame('`abXY`', $snapshot($page)['value']);

            self::mountEditor($page, '[x `abc` y](https://e.com)');
            $selectStartChar($page, [0], 2, 'a');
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

            self::mountEditor($page, '**[x `abc` y](https://e.com)**');
            $selectStartChar($page, [0], 2, 'a');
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

            self::mountEditor($page, '**`abc`**');
            $selectEndChar($page, [0], 3, 'c');
            $pastePlain($page, 'X', '**`abX`**');
            $pastedWrapperEnd = $snapshot($page);
            self::assertSame(3, $pastedWrapperEnd['anchor']['offset']);
            self::assertSame('inside-code', $pastedWrapperEnd['anchor']['affinity'] ?? null);
            self::assertSame('true', $pastedWrapperEnd['codePressed']);
            self::assertSame('abX', $pastedWrapperEnd['strongText']);
            self::typeText($page, 'Y');
            self::assertSame('**`abXY`**', $snapshot($page)['value']);
        } finally {
            $browser->close();
        }
    }

    public function testTrustedNonPlainPasteInsideInlineCodePreservesContainers(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: control.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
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
            $setCaret = static function (CdpPage $page, int $offset): void {
                $payload = json_encode(['offset' => $offset]);
                $placed = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const data = {$payload};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor([0], data.offset, 'inside-code'),
        selection.createAnchor([0], data.offset, 'inside-code'),
    );
    document.dispatchEvent(new Event('selectionchange'));
    return editor.getState().selection.anchor.offset === data.offset;
})()
JS);
                self::assertTrue($placed);
            };
            $selectRange = static function (CdpPage $page, int $start, int $end): void {
                $payload = json_encode(['start' => $start, 'end' => $end]);
                $selected = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const data = {$payload};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor([0], data.start, 'inside-code'),
        selection.createAnchor([0], data.end),
    );
    document.dispatchEvent(new Event('selectionchange'));
    const state = editor.getState().selection;
    return state.anchor.offset === data.start && state.focus.offset === data.end;
})()
JS);
                self::assertTrue($selected);
            };
            $pasteText = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($expected),
                    'non-plain paste ' . json_encode($text),
                );
            };

            $link = '[x `abc` y](https://e.com)';
            $nestedLink = '**[x `abc` y](https://e.com)**';

            self::mountEditor($page, '`abc`');
            $setCaret($page, 0);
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

            self::mountEditor($page, '`abc`');
            $setCaret($page, 1);
            $pasteText($page, "P\n\nQ", '`aP Qbc`');
            $topMid = $snapshot($page);
            self::assertSame('aP Qbc', $topMid['codeText']);
            self::assertSame('true', $topMid['codePressed']);
            self::assertSame('aP Qbc', $topMid['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`aP QXbc`', $snapshot($page)['value']);

            self::mountEditor($page, '`abc`');
            $selectRange($page, 0, 1);
            $pasteText($page, 'a*b*', '`abbc`');
            $topSelection = $snapshot($page);
            self::assertSame('abbc', $topSelection['codeText']);
            self::assertSame('true', $topSelection['codePressed']);
            self::assertSame('abbc', $topSelection['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`abXbc`', $snapshot($page)['value']);

            self::mountEditor($page, '`abc`');
            $selectRange($page, 0, 1);
            $pasteText($page, "P\n\nQ", '`P Qbc`');
            self::assertSame('P Qbc', $snapshot($page)['codeText']);
            self::assertSame('true', $snapshot($page)['codePressed']);

            self::mountEditor($page, $link);
            $setCaret($page, 2);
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

            self::mountEditor($page, $link);
            $setCaret($page, 3);
            $pasteText($page, "P\n\nQ", '[x `aP Qbc` y](https://e.com)');
            $linkMid = $snapshot($page);
            self::assertSame('aP Qbc', $linkMid['codeText']);
            self::assertSame('x aP Qbc y', $linkMid['linkText']);
            self::assertSame('https://e.com', $linkMid['linkHref']);
            self::assertSame('true', $linkMid['codePressed']);
            self::assertSame('aP Qbc', $linkMid['inCode']);
            self::typeText($page, 'X');
            self::assertSame('[x `aP QXbc` y](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, $link);
            $selectRange($page, 2, 3);
            $pasteText($page, 'a*b*', '[x `abbc` y](https://e.com)');
            $linkSelection = $snapshot($page);
            self::assertSame('abbc', $linkSelection['codeText']);
            self::assertSame('x abbc y', $linkSelection['linkText']);
            self::assertSame('https://e.com', $linkSelection['linkHref']);
            self::assertSame('true', $linkSelection['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('[x `abXbc` y](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, $link);
            $selectRange($page, 2, 3);
            $pasteText($page, '**Z**', '[x `Zbc` y](https://e.com)');
            $linkSelectionMarkdown = $snapshot($page);
            self::assertSame('Zbc', $linkSelectionMarkdown['codeText']);
            self::assertSame('x Zbc y', $linkSelectionMarkdown['linkText']);
            self::assertSame('https://e.com', $linkSelectionMarkdown['linkHref']);
            self::assertSame('true', $linkSelectionMarkdown['codePressed']);

            self::mountEditor($page, $link);
            $selectRange($page, 2, 3);
            $pasteText($page, "P\n\nQ", '[x `P Qbc` y](https://e.com)');
            $linkSelectionMultiline = $snapshot($page);
            self::assertSame('P Qbc', $linkSelectionMultiline['codeText']);
            self::assertSame('x P Qbc y', $linkSelectionMultiline['linkText']);
            self::assertSame('https://e.com', $linkSelectionMultiline['linkHref']);
            self::assertSame('true', $linkSelectionMultiline['codePressed']);

            self::mountEditor($page, $nestedLink);
            $setCaret($page, 2);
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

            self::mountEditor($page, $nestedLink);
            $selectRange($page, 2, 3);
            $pasteText($page, '**Z**', '**[x `Zbc` y](https://e.com)**');
            $nestedSelectionMarkdown = $snapshot($page);
            self::assertSame('Zbc', $nestedSelectionMarkdown['codeText']);
            self::assertSame('x Zbc y', $nestedSelectionMarkdown['linkText']);
            self::assertSame('x Zbc y', $nestedSelectionMarkdown['strongText']);
            self::assertSame('https://e.com', $nestedSelectionMarkdown['linkHref']);
            self::assertSame('true', $nestedSelectionMarkdown['codePressed']);

            self::mountEditor($page, $nestedLink);
            $selectRange($page, 2, 3);
            $pasteText($page, "P\n\nQ", '**[x `P Qbc` y](https://e.com)**');
            $nestedSelectionMultiline = $snapshot($page);
            self::assertSame('P Qbc', $nestedSelectionMultiline['codeText']);
            self::assertSame('x P Qbc y', $nestedSelectionMultiline['linkText']);
            self::assertSame('x P Qbc y', $nestedSelectionMultiline['strongText']);
            self::assertSame('https://e.com', $nestedSelectionMultiline['linkHref']);
            self::assertSame('true', $nestedSelectionMultiline['codePressed']);

            self::mountEditor($page, '**`abc`**');
            $setCaret($page, 0);
            $pasteText($page, '**Z**', '**`Zabc`**');
            $strongStart = $snapshot($page);
            self::assertSame('Zabc', $strongStart['codeText']);
            self::assertSame('Zabc', $strongStart['strongText']);
            self::assertSame('true', $strongStart['codePressed']);
            self::assertSame('Zabc', $strongStart['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**`ZXabc`**', $snapshot($page)['value']);

            self::mountEditor($page, '**`abc`**');
            $setCaret($page, 1);
            $pasteText($page, "P\n\nQ", '**`aP Qbc`**');
            $strongMid = $snapshot($page);
            self::assertSame('aP Qbc', $strongMid['codeText']);
            self::assertSame('aP Qbc', $strongMid['strongText']);
            self::assertSame('true', $strongMid['codePressed']);
            self::assertSame('aP Qbc', $strongMid['inCode']);

            self::mountEditor($page, '**`abc`**');
            $selectRange($page, 0, 1);
            $pasteText($page, 'a*b*', '**`abbc`**');
            $strongSelection = $snapshot($page);
            self::assertSame('abbc', $strongSelection['codeText']);
            self::assertSame('abbc', $strongSelection['strongText']);
            self::assertSame('true', $strongSelection['codePressed']);
            self::assertSame('abbc', $strongSelection['inCode']);
        } finally {
            $browser->close();
        }
    }

    public function testTrustedPasteInlineCodeBoundariesPreserveContainers(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
    const selection = window.getSelection();
    const node = selection?.anchorNode ?? null;
    const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    return {
        value: control.value,
        codeText: editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
        linkText: editor.surface.querySelector('a.wysiwyg-link')?.textContent ?? null,
        linkHref: editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href') ?? null,
        strongText: editor.surface.querySelector('strong')?.textContent ?? null,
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
            $setCaret = static function (CdpPage $page, int $offset): void {
                $payload = json_encode(['offset' => $offset]);
                $placed = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const data = {$payload};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor([0], data.offset, 'inside-code'),
        selection.createAnchor([0], data.offset, 'inside-code'),
    );
    document.dispatchEvent(new Event('selectionchange'));
    return editor.getState().selection.anchor.offset === data.offset;
})()
JS);
                self::assertTrue($placed);
            };
            $selectRange = static function (CdpPage $page, int $start, int $end): void {
                $payload = json_encode(['start' => $start, 'end' => $end]);
                $selected = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const data = {$payload};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor([0], data.start, 'inside-code'),
        selection.createAnchor([0], data.end),
    );
    document.dispatchEvent(new Event('selectionchange'));
    const state = editor.getState().selection;
    return state.anchor.offset === data.start && state.focus.offset === data.end;
})()
JS);
                self::assertTrue($selected);
            };
            $pasteText = static function (CdpPage $page, string $text, string $expected): void {
                self::assertTrue($page->evaluate(
                    'navigator.clipboard.writeText(' . json_encode($text) . ').then(() => true)',
                ));
                self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__pasteObserved = false;
    window.__canonical.editor.surface.addEventListener(
        'paste',
        () => { window.__pasteObserved = true; },
        {once: true},
    );
    return true;
})()
JS));
                self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($expected)
                        . ' && window.__pasteObserved === true',
                    'paste ' . json_encode($text),
                );
            };

            $link = '[x `abc` y](https://e.com)';
            $nestedLink = '**[x `abc` y](https://e.com)**';

            self::mountEditor($page, '`abc`');
            $setCaret($page, 0);
            $pasteText($page, "**Z**\n", '`Zabc`');
            self::assertSame('Zabc', $snapshot($page)['codeText']);
            self::assertSame('true', $snapshot($page)['codePressed']);
            self::typeText($page, 'X');
            self::assertSame('`ZXabc`', $snapshot($page)['value']);

            self::mountEditor($page, $link);
            $setCaret($page, 2);
            $pasteText($page, "**Z**\n", '[x `Zabc` y](https://e.com)');
            $linkStart = $snapshot($page);
            self::assertSame('Zabc', $linkStart['codeText']);
            self::assertSame('x Zabc y', $linkStart['linkText']);
            self::assertSame('https://e.com', $linkStart['linkHref']);
            self::assertSame('true', $linkStart['codePressed']);
            self::assertSame('Zabc', $linkStart['inCode']);
            self::assertSame('x Zabc y', $linkStart['inLink']);
            self::typeText($page, 'X');
            self::assertSame('[x `ZXabc` y](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, $link);
            $setCaret($page, 2);
            $pasteText($page, "Z\n", '[x `Zabc` y](https://e.com)');
            $linkStartPlain = $snapshot($page);
            self::assertSame('Zabc', $linkStartPlain['codeText']);
            self::assertSame('true', $linkStartPlain['codePressed']);
            self::assertSame('Zabc', $linkStartPlain['inCode']);
            self::assertSame('x Zabc y', $linkStartPlain['inLink']);

            self::mountEditor($page, $link);
            $setCaret($page, 3);
            $pasteText($page, "P\n\nQ\n", '[x `aP Qbc` y](https://e.com)');
            $linkMid = $snapshot($page);
            self::assertSame('aP Qbc', $linkMid['codeText']);
            self::assertSame('true', $linkMid['codePressed']);
            self::assertSame('aP Qbc', $linkMid['inCode']);
            self::assertSame('x aP Qbc y', $linkMid['linkText']);

            self::mountEditor($page, $nestedLink);
            $setCaret($page, 2);
            $pasteText($page, "**Z**\n", '**[x `Zabc` y](https://e.com)**');
            $nestedStart = $snapshot($page);
            self::assertSame('Zabc', $nestedStart['codeText']);
            self::assertSame('x Zabc y', $nestedStart['strongText']);
            self::assertSame('x Zabc y', $nestedStart['linkText']);
            self::assertSame('https://e.com', $nestedStart['linkHref']);
            self::assertSame('true', $nestedStart['codePressed']);
            self::assertSame('Zabc', $nestedStart['inCode']);

            self::mountEditor($page, '**`abc`**');
            $setCaret($page, 0);
            $pasteText($page, "**Z**\n", '**`Zabc`**');
            $strongStart = $snapshot($page);
            self::assertSame('Zabc', $strongStart['codeText']);
            self::assertSame('Zabc', $strongStart['strongText']);
            self::assertSame('true', $strongStart['codePressed']);
            self::assertSame('Zabc', $strongStart['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**`ZXabc`**', $snapshot($page)['value']);

            foreach (["\n", "\n\n", "   "] as $blank) {
                self::mountEditor($page, $link);
                $setCaret($page, 2);
                $pasteText($page, $blank, $link);
                $blankSnapshot = $snapshot($page);
                self::assertSame('abc', $blankSnapshot['codeText']);
                self::assertSame('x abc y', $blankSnapshot['linkText']);
                self::assertSame('true', $blankSnapshot['codePressed']);
                self::assertSame('abc', $blankSnapshot['inCode']);
                self::assertSame('x abc y', $blankSnapshot['inLink']);
                self::assertSame(2, $blankSnapshot['anchor']['offset']);
                self::assertSame('inside-code', $blankSnapshot['anchor']['affinity'] ?? null);
                self::typeText($page, 'X');
                self::assertSame('[x `Xabc` y](https://e.com)', $snapshot($page)['value']);
            }

            self::mountEditor($page, $link);
            $selectRange($page, 2, 5);
            $pasteText($page, '**Z**', '[x `Z` y](https://e.com)');
            $linkWhole = $snapshot($page);
            self::assertSame('Z', $linkWhole['codeText']);
            self::assertSame('x Z y', $linkWhole['linkText']);
            self::assertSame('https://e.com', $linkWhole['linkHref']);
            self::assertSame('true', $linkWhole['codePressed']);
            self::assertSame('Z', $linkWhole['inCode']);
            self::assertSame('x Z y', $linkWhole['inLink']);
            self::assertSame('inside-code', $linkWhole['anchor']['affinity'] ?? null);
            self::typeText($page, 'X');
            self::assertSame('[x `ZX` y](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, $link);
            $selectRange($page, 2, 5);
            $pasteText($page, "P\n\nQ", '[x `P Q` y](https://e.com)');
            $linkWholeMultiline = $snapshot($page);
            self::assertSame('P Q', $linkWholeMultiline['codeText']);
            self::assertSame('true', $linkWholeMultiline['codePressed']);
            self::assertSame('P Q', $linkWholeMultiline['inCode']);
            self::typeText($page, 'X');
            self::assertSame('[x `P QX` y](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, $nestedLink);
            $selectRange($page, 2, 5);
            $pasteText($page, '**Z**', '**[x `Z` y](https://e.com)**');
            $nestedWhole = $snapshot($page);
            self::assertSame('Z', $nestedWhole['codeText']);
            self::assertSame('x Z y', $nestedWhole['strongText']);
            self::assertSame('x Z y', $nestedWhole['linkText']);
            self::assertSame('https://e.com', $nestedWhole['linkHref']);
            self::assertSame('true', $nestedWhole['codePressed']);
            self::assertSame('Z', $nestedWhole['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**[x `ZX` y](https://e.com)**', $snapshot($page)['value']);

            self::mountEditor($page, $nestedLink);
            $selectRange($page, 2, 5);
            $pasteText($page, "P\n\nQ", '**[x `P Q` y](https://e.com)**');
            $nestedWholeMultiline = $snapshot($page);
            self::assertSame('P Q', $nestedWholeMultiline['codeText']);
            self::assertSame('x P Q y', $nestedWholeMultiline['strongText']);
            self::assertSame('true', $nestedWholeMultiline['codePressed']);
            self::assertSame('P Q', $nestedWholeMultiline['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**[x `P QX` y](https://e.com)**', $snapshot($page)['value']);

            self::mountEditor($page, '**`abc`**');
            $selectRange($page, 0, 3);
            $pasteText($page, "P\n\nQ", '**`P Q`**');
            $strongWhole = $snapshot($page);
            self::assertSame('P Q', $strongWhole['codeText']);
            self::assertSame('P Q', $strongWhole['strongText']);
            self::assertSame('true', $strongWhole['codePressed']);
            self::assertSame('P Q', $strongWhole['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**`P QX`**', $snapshot($page)['value']);

            self::mountEditor($page, '`abc`');
            $selectRange($page, 0, 3);
            $pasteText($page, 'a*b*', '`ab`');
            $topWhole = $snapshot($page);
            self::assertSame('ab', $topWhole['codeText']);
            self::assertSame('true', $topWhole['codePressed']);
            self::assertSame('ab', $topWhole['inCode']);
            self::typeText($page, 'X');
            self::assertSame('`abX`', $snapshot($page)['value']);

            self::mountEditor($page, $link);
            $setCaret($page, 5);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            self::assertSame('false', $snapshot($page)['codePressed']);
            self::assertNull($snapshot($page)['anchor']['affinity'] ?? null);
            $pasteText($page, '**Z**', '[x `abc`**Z** y](https://e.com)');
            $linkEndOutside = $snapshot($page);
            self::assertSame('abc', $linkEndOutside['codeText']);
            self::assertSame('x abcZ y', $linkEndOutside['linkText']);
            self::assertSame('https://e.com', $linkEndOutside['linkHref']);
            self::assertSame('Z', $linkEndOutside['strongText']);
            self::assertSame('false', $linkEndOutside['codePressed']);
            self::assertNull($linkEndOutside['inCode']);
            self::assertSame('x abcZ y', $linkEndOutside['inLink']);
            self::assertNull($linkEndOutside['anchor']['affinity'] ?? null);
            self::typeText($page, 'X');
            self::assertSame('[x `abc`**Z**X y](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, $link);
            $setCaret($page, 5);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $pasteText($page, "P\n\nQ", '[x `abc`P Q y](https://e.com)');
            $linkEndMultiline = $snapshot($page);
            self::assertSame('abc', $linkEndMultiline['codeText']);
            self::assertSame('x abcP Q y', $linkEndMultiline['linkText']);
            self::assertSame('https://e.com', $linkEndMultiline['linkHref']);
            self::assertSame('false', $linkEndMultiline['codePressed']);
            self::assertNull($linkEndMultiline['inCode']);
            self::assertSame('x abcP Q y', $linkEndMultiline['inLink']);
            self::typeText($page, 'X');
            self::assertSame('[x `abc`P QX y](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, $link);
            $setCaret($page, 5);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $pasteText($page, "**Z**\n", '[x `abc`**Z** y](https://e.com)');
            self::assertSame('abc', $snapshot($page)['codeText']);
            self::assertSame('x abcZ y', $snapshot($page)['linkText']);
            self::assertSame('false', $snapshot($page)['codePressed']);
            self::assertNull($snapshot($page)['inCode']);

            self::mountEditor($page, $link);
            $setCaret($page, 2);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::assertSame('false', $snapshot($page)['codePressed']);
            self::assertNull($snapshot($page)['anchor']['affinity'] ?? null);
            $pasteText($page, '**Z**', '[x **Z**`abc` y](https://e.com)');
            $linkStartOutside = $snapshot($page);
            self::assertSame('abc', $linkStartOutside['codeText']);
            self::assertSame('x Zabc y', $linkStartOutside['linkText']);
            self::assertSame('Z', $linkStartOutside['strongText']);
            self::assertSame('false', $linkStartOutside['codePressed']);
            self::assertNull($linkStartOutside['inCode']);
            self::assertSame('x Zabc y', $linkStartOutside['inLink']);
            self::typeText($page, 'X');
            self::assertSame('[x **Z**X`abc` y](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, $link);
            $setCaret($page, 2);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            $pasteText($page, "P\n\nQ", '[x P Q`abc` y](https://e.com)');
            $linkStartMultiline = $snapshot($page);
            self::assertSame('abc', $linkStartMultiline['codeText']);
            self::assertSame('x P Qabc y', $linkStartMultiline['linkText']);
            self::assertSame('https://e.com', $linkStartMultiline['linkHref']);
            self::assertSame('false', $linkStartMultiline['codePressed']);
            self::assertNull($linkStartMultiline['inCode']);
            self::typeText($page, 'X');
            self::assertSame('[x P QX`abc` y](https://e.com)', $snapshot($page)['value']);

            self::mountEditor($page, $nestedLink);
            $setCaret($page, 5);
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

            self::mountEditor($page, $nestedLink);
            $setCaret($page, 5);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $pasteText($page, "P\n\nQ", '**[x `abc`P Q y](https://e.com)**');
            $nestedEndMultiline = $snapshot($page);
            self::assertSame('abc', $nestedEndMultiline['codeText']);
            self::assertSame('x abcP Q y', $nestedEndMultiline['strongText']);
            self::assertSame('x abcP Q y', $nestedEndMultiline['linkText']);
            self::assertSame('false', $nestedEndMultiline['codePressed']);
            self::assertNull($nestedEndMultiline['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**[x `abc`P QX y](https://e.com)**', $snapshot($page)['value']);

            self::mountEditor($page, '**`abc`**');
            $setCaret($page, 3);
            self::pressKey($page, 'ArrowRight', 'ArrowRight', 39);
            $pasteText($page, '**Z**', '**`abc`Z**');
            $strongEndOutside = $snapshot($page);
            self::assertSame('abc', $strongEndOutside['codeText']);
            self::assertSame('abcZ', $strongEndOutside['strongText']);
            self::assertSame('false', $strongEndOutside['codePressed']);
            self::assertNull($strongEndOutside['inCode']);
            self::typeText($page, 'X');
            self::assertSame('**`abc`Z**X', $snapshot($page)['value']);
        } finally {
            $browser->close();
        }
    }

    public function testTrustedPasteInlineCodeMultilineAndLinkBoundaries(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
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
            $setInside = static function (CdpPage $page, array $path, int $offset): void {
                $payload = json_encode(['path' => $path, 'offset' => $offset]);
                $placed = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    const data = {$payload};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor(data.path, data.offset, 'inside-code'),
        selection.createAnchor(data.path, data.offset, 'inside-code'),
    );
    document.dispatchEvent(new Event('selectionchange'));
    const state = editor.getState().selection.anchor;
    return state.offset === data.offset && state.affinity === 'inside-code';
})()
JS);
                self::assertTrue($placed);
            };
            $exitAt = static function (
                CdpPage $page,
                array $path,
                string $side,
            ) use ($setInside, $snapshot): array {
                $setInside($page, $path, $side === 'end' ? 5 : 2);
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
    window.__canonical.editor.surface.addEventListener(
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
                    'window.__canonical.control.value === ' . json_encode($expected)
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

            self::mountEditor($page, $link);
            $exitAt($page, [0], 'end');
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

            self::mountEditor($page, $link);
            $exitAt($page, [0], 'start');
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

            self::mountEditor($page, $link);
            $exitAt($page, [0], 'end');
            $pasteText($page, $hardBreak, '[x `abc`P Q y](https://e.com)');
            $linkHard = $snapshot($page);
            self::assertSame('abc', $linkHard['codeText']);
            self::assertSame('x abcP Q y', $linkHard['linkText']);
            self::assertSame(1, $linkHard['linkCount']);
            self::assertSame(0, $linkHard['nestedLinkCount']);
            self::assertSame('false', $linkHard['codePressed']);
            self::assertNull($linkHard['inCode']);

            self::mountEditor($page, $link);
            $exitAt($page, [0], 'end');
            $pasteText($page, "**P**\nQ", '[x `abc`P Q y](https://e.com)');
            $linkFormatted = $snapshot($page);
            self::assertSame('abc', $linkFormatted['codeText']);
            self::assertSame('x abcP Q y', $linkFormatted['linkText']);
            self::assertSame(1, $linkFormatted['linkCount']);
            self::assertSame(0, $linkFormatted['strongCount']);
            self::assertSame('false', $linkFormatted['codePressed']);
            self::assertNull($linkFormatted['inCode']);

            self::mountEditor($page, $nestedLink);
            $exitAt($page, [0], 'end');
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

            self::mountEditor($page, $nestedLink);
            $exitAt($page, [0], 'start');
            $pasteText($page, "**P**\nQ", '**[x P Q`abc` y](https://e.com)**');
            $nestedFormatted = $snapshot($page);
            self::assertSame('abc', $nestedFormatted['codeText']);
            self::assertSame('x P Qabc y', $nestedFormatted['strongText']);
            self::assertSame('x P Qabc y', $nestedFormatted['linkText']);
            self::assertSame(1, $nestedFormatted['strongCount']);
            self::assertSame(1, $nestedFormatted['linkCount']);
            self::assertSame('false', $nestedFormatted['codePressed']);
            self::assertNull($nestedFormatted['inCode']);

            self::mountEditor($page, '**x `abc` y**');
            $exitAt($page, [0], 'end');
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

            self::mountEditor($page, '**x `abc` y**');
            $exitAt($page, [0], 'start');
            $pasteText($page, $hardBreak, '**x P Q`abc` y**');
            $wrapperHard = $snapshot($page);
            self::assertSame('abc', $wrapperHard['codeText']);
            self::assertSame('x P Qabc y', $wrapperHard['strongText']);
            self::assertSame(1, $wrapperHard['strongCount']);
            self::assertSame('false', $wrapperHard['codePressed']);
            self::assertNull($wrapperHard['inCode']);

            self::mountEditor($page, $listLink);
            $exitAt($page, [0, 'items', 0], 'end');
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

            self::mountEditor($page, $quoteLink);
            $exitAt($page, [0, 'children', 0], 'end');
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

            self::mountEditor($page, $nestedListLink);
            $exitAt(
                $page,
                [0, 'items', 0, 'lists', 0, 'items', 0],
                'end',
            );
            $pasteText($page, "**P**\nQ", "- one\n  - [x `abc`P Q y](https://e.com)");
            $nestedListSoft = $snapshot($page);
            self::assertSame('abc', $nestedListSoft['codeText']);
            self::assertSame('x abcP Q y', $nestedListSoft['linkText']);
            self::assertSame(1, $nestedListSoft['linkCount']);
            self::assertSame(2, $nestedListSoft['listCount']);
            self::assertSame('false', $nestedListSoft['codePressed']);
            self::assertNull($nestedListSoft['inCode']);
            self::assertSame('x abcP Q y', $nestedListSoft['inLink']);

            self::mountEditor($page, '- **x `abc` y**');
            $exitAt($page, [0, 'items', 0], 'end');
            $pasteText($page, "**P**\nQ", '- **x `abc`P Q y**');
            $listWrapper = $snapshot($page);
            self::assertSame('abc', $listWrapper['codeText']);
            self::assertSame('x abcP Q y', $listWrapper['strongText']);
            self::assertSame(1, $listWrapper['strongCount']);
            self::assertSame(1, $listWrapper['listCount']);
            self::assertSame('false', $listWrapper['codePressed']);
            self::assertNull($listWrapper['inCode']);

            self::mountEditor($page, '> **x `abc` y**');
            $exitAt($page, [0, 'children', 0], 'start');
            $pasteText($page, $hardBreak, '> **x P Q`abc` y**');
            $quoteWrapper = $snapshot($page);
            self::assertSame('abc', $quoteWrapper['codeText']);
            self::assertSame('x P Qabc y', $quoteWrapper['strongText']);
            self::assertSame(1, $quoteWrapper['strongCount']);
            self::assertSame(1, $quoteWrapper['quoteCount']);
            self::assertSame('false', $quoteWrapper['codePressed']);
            self::assertNull($quoteWrapper['inCode']);

            self::mountEditor($page, $link);
            $exitAt($page, [0], 'end');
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

            self::mountEditor($page, $link);
            $exitAt($page, [0], 'start');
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

            self::mountEditor($page, $nestedLink);
            $exitAt($page, [0], 'end');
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

            self::mountEditor($page, $nestedLink);
            $exitAt($page, [0], 'start');
            $pasteText($page, '[Z](https://x.com)', '**[x Z`abc` y](https://e.com)**');
            $nestedStartPastedLink = $snapshot($page);
            self::assertSame('abc', $nestedStartPastedLink['codeText']);
            self::assertSame('x Zabc y', $nestedStartPastedLink['strongText']);
            self::assertSame('x Zabc y', $nestedStartPastedLink['linkText']);
            self::assertSame(1, $nestedStartPastedLink['linkCount']);
            self::assertSame(0, $nestedStartPastedLink['nestedLinkCount']);
            self::assertSame('false', $nestedStartPastedLink['codePressed']);
            self::assertNull($nestedStartPastedLink['inCode']);

            self::mountEditor($page, $listLink);
            $exitAt($page, [0, 'items', 0], 'end');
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

            self::mountEditor($page, $quoteLink);
            $exitAt($page, [0, 'children', 0], 'start');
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

            self::mountEditor($page, $nestedListLink);
            $exitAt(
                $page,
                [0, 'items', 0, 'lists', 0, 'items', 0],
                'end',
            );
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
            $browser->close();
        }
    }

    public function testTrustedPasteInlineCodeLiteralMarkdownBoundaries(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            $snapshot = static function (CdpPage $page): array {
                $result = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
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
            $setInside = static function (CdpPage $page, int $offset): void {
                $placed = $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor} = window.__canonical;
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor([0], {$offset}, 'inside-code'),
        selection.createAnchor([0], {$offset}, 'inside-code'),
    );
    document.dispatchEvent(new Event('selectionchange'));
    const state = editor.getState().selection.anchor;
    return state.offset === {$offset} && state.affinity === 'inside-code';
})()
JS);
                self::assertTrue($placed);
            };
            $exitAt = static function (CdpPage $page, string $side) use ($setInside, $snapshot): array {
                $setInside($page, $side === 'end' ? 5 : 2);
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
    window.__canonical.editor.surface.addEventListener(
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
                    'window.__canonical.control.value === ' . json_encode($expected)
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

            self::mountEditor($page, $link);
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

            self::mountEditor($page, $link);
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

            self::mountEditor($page, $link);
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

            self::mountEditor($page, $link);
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

            self::mountEditor($page, $link);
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

            self::mountEditor($page, $link);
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

            self::mountEditor($page, $link);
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

            self::mountEditor($page, $link);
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

            self::mountEditor($page, $nestedLink);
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

            self::mountEditor($page, $nestedLink);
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

            self::mountEditor($page, '**x `abc` y**');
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

            self::mountEditor($page, '**x `abc` y**');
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
            $browser->close();
        }
    }

    public function testTrustedEscapeSuppressedInlineCodeBoundaryPasteAndSelection(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__escSelect = (start, end) => {
        const {editor} = window.__canonical;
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
    const {editor, control} = window.__canonical;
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
    window.__canonical.editor.surface.addEventListener(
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
                    'window.__canonical.control.value === ' . json_encode($expected)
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
            ) use ($selectEscape, $pasteText, $snapshot, $assertState): void {
                self::mountEditor($page, $source);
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
            ) use ($selectEscape, $snapshot, $assertState): void {
                self::mountEditor($page, $source);
                $selectEscape($page, $start, $end);
                self::typeText($page, 'X');
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($expected['value']),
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
            $browser->close();
        }
    }

    public function testTrustedEscapeSuppressedInlineCodePerKeyTyping(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__escTypingSelect = (start, end) => {
        const {editor} = window.__canonical;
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
    const {editor, control} = window.__canonical;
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
                self::mountEditor($page, $source);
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
                    'window.__canonical.control.value === ' . json_encode($expected['value']),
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

            self::mountEditor($page, $link);
            $selected = $page->evaluate('window.__escTypingSelect(0, 0)');
            self::assertIsArray($selected);
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, '**');
            self::assertTrue($snapshot($page)['literalRun']);
            self::pressKey($page, 'ArrowLeft', 'ArrowLeft', 37);
            self::waitForCondition(
                $page,
                'window.__canonical.editor.getState().literalInlineRun === null',
                'caret movement to end the literal typing run',
            );
            $moved = $snapshot($page);
            self::assertFalse($moved['literalRun']);
            self::assertSame([], $moved['suppressedInline']);

            self::mountEditor($page, $link);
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
            $browser->close();
        }
    }

    public function testTrustedEscapeSuppressedWhitespaceBoundaryTyping(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__wsSelect = (start, end) => {
        const {editor} = window.__canonical;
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
    const {editor, control} = window.__canonical;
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
                self::mountEditor($page, $source);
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
                    'window.__canonical.control.value === ' . json_encode($expected['value']),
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
            $browser->close();
        }
    }

    public function testTrustedEscapeSuppressedCaretRemappingAtBlockStarts(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__caretSelect = (start, end) => {
        const {editor} = window.__canonical;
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
    const {editor, control} = window.__canonical;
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
                self::mountEditor($page, $source);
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
            $browser->close();
        }
    }

    public function testTrustedEscapeLiteralRunDeleteAndWhitespaceClear(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__literalRunSelect = (start, end) => {
        const {editor} = window.__canonical;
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
    const {editor, control} = window.__canonical;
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
            self::mountEditor($page, $link);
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
                'window.__canonical.control.value === "[x `abc`Z y](https://e.com)"',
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
                'window.__canonical.control.value === "[x `abc`Zy](https://e.com)"',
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
                'window.__canonical.control.value === "[x `abc`Z**B**y](https://e.com)"',
                'link markdown typing after literal run ended',
            );
            $typed = $snapshot($page);
            $assertOutsideCode($typed, 'link markdown', '[x `abc`Z**B**y](https://e.com)', [0], 7);
            self::assertSame('B', $typed['strongText']);
            self::assertSame(1, $typed['strongCount']);
            self::assertSame('x abcZBy', $typed['linkText']);
            self::assertSame(1, $typed['linkCount']);
            self::assertSame('https://e.com', $typed['linkHref']);

            self::mountEditor($page, $link);
            self::assertIsArray($page->evaluate('window.__literalRunSelect(3, 3)'));
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, 'Z');
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "[x `abc`Z y](https://e.com)"',
                'link visible literal Z before Backspace',
            );
            self::pressKey($page, 'Backspace', 'Backspace', 8);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "[x `abc` y](https://e.com)"',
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
                        self::mountEditor($page, $source);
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
                            'window.__canonical.editor.getState().literalInlineRun?.visible === false',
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
                            'window.__canonical.editor.getState().literalInlineRun === null',
                            $textLabel . ' cleared run',
                        );
                        $cleared = $snapshot($page);
                        $assertOutsideCode($cleared, $textLabel . ' cleared', $source, $path, 0);
                        self::typeText($page, '**P**');
                        self::waitForCondition(
                            $page,
                            'window.__canonical.control.value === ' . json_encode($expectedP),
                            $textLabel . ' markdown typing',
                        );
                        $typedP = $snapshot($page);
                        $assertOutsideCode($typedP, $textLabel . ' markdown', $expectedP, $path, 1);
                    }
                }
                foreach ([['Backspace', 'Backspace', 8], ['Delete', 'Delete', 46]] as [$keyLabel, $key, $vk]) {
                    $textLabel = $label . ' selection Space ' . $keyLabel;
                    self::mountEditor($page, $source);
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
                        'window.__canonical.editor.getState().literalInlineRun?.visible === false',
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
                        'window.__canonical.editor.getState().literalInlineRun === null',
                        $textLabel . ' cleared run',
                    );
                    $cleared = $snapshot($page);
                    $assertOutsideCode($cleared, $textLabel . ' cleared', $rest, $path, 0, 'bc');
                    self::typeText($page, '**P**');
                    self::waitForCondition(
                        $page,
                        'window.__canonical.control.value === ' . json_encode($expectedSelection),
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
                self::mountEditor($page, $source);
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
                    'window.__canonical.control.value === ' . json_encode($midValue),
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
                    'window.__canonical.control.value === ' . json_encode($expected),
                    $label . ' Delete outside code',
                );
                $deleted = $snapshot($page);
                $assertOutsideCode($deleted, $label, $expected, $path, 4);
            }
        } finally {
            $browser->close();
        }
    }

    public function testTrustedWordDeletionEndsEscapeLiteralRun(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            self::assertTrue($page->evaluate(<<<'JS'
(() => {
    window.__wordLiteralSelect = (start, end) => {
        const {editor} = window.__canonical;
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
    const {editor, control} = window.__canonical;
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
                self::mountEditor($page, '`abc`');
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
                    'window.__canonical.control.value === "`abc`Z"',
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
                    'window.__canonical.editor.getState().literalInlineRun === null',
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
                    'window.__canonical.control.value === "`abc`Z**B**"',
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
                    self::mountEditor($page, '# `abc`');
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
                        'window.__canonical.editor.getState().literalInlineRun?.visible === false',
                        $label . ' trimmed run',
                    );
                    $assertWhitespaceRun($snapshot($page), $label, '# `abc`', [0]);
                    self::pressKey($page, $key, $key, $vk, $modifier);
                    self::waitForCondition(
                        $page,
                        'window.__canonical.editor.getState().literalInlineRun === null',
                        $label . ' clear',
                    );
                    $assertOutsideCode($snapshot($page), $label . ' cleared', '# `abc`', [0], 0);
                    self::typeText($page, '**P**');
                    self::waitForCondition(
                        $page,
                        'window.__canonical.control.value === "# **P**`abc`"',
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
                        self::mountEditor($page, $block['source']);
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
                            'window.__canonical.editor.getState().literalInlineRun?.visible === false',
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
                            'window.__canonical.editor.getState().literalInlineRun === null',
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
                            'window.__canonical.control.value === ' . json_encode($block['expectedP']),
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
                            self::mountEditor($page, $block['source']);
                            self::assertIsArray($page->evaluate('window.__wordLiteralSelect(0, 0)'));
                            self::pressKey($page, 'Escape', 'Escape', 27);
                            self::typeText($page, ' ');
                            self::waitForCondition(
                                $page,
                                'window.__canonical.editor.getState().literalInlineRun?.visible === false',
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
                                'window.__canonical.editor.getState().literalInlineRun === null',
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
                                'window.__canonical.control.value === ' . json_encode($block['expectedP']),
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
                        self::mountEditor($page, $block['source']);
                        $selected = $page->evaluate('window.__wordLiteralSelect(0, 1)');
                        self::assertIsArray($selected);
                        self::assertSame(0, $selected['offset']);
                        self::assertSame(1, $selected['focusOffset']);
                        self::assertSame('inside-code', $selected['affinity']);
                        self::pressKey($page, 'Escape', 'Escape', 27);
                        self::typeText($page, ' ');
                        self::waitForCondition(
                            $page,
                            'window.__canonical.control.value === ' . json_encode($rest)
                            . ' && window.__canonical.editor.getState().literalInlineRun?.visible === false',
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
                            'window.__canonical.editor.getState().literalInlineRun === null',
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
                            'window.__canonical.control.value === ' . json_encode($expected),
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
                self::mountEditor($page, $block['source']);
                self::assertIsArray($page->evaluate('window.__wordLiteralSelect(0, 0)'));
                self::pressKey($page, 'Escape', 'Escape', 27);
                self::typeText($page, 'P');
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($mid),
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
                    'window.__canonical.control.value === ' . json_encode($block['source']),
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
                    'window.__canonical.control.value === ' . json_encode($block['expectedB']),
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

                self::mountEditor($page, $block['source']);
                self::assertIsArray($page->evaluate('window.__wordLiteralSelect(0, 0)'));
                self::pressKey($page, 'Escape', 'Escape', 27);
                self::typeText($page, 'P');
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($mid),
                    $block['label'] . ' leading P before Delete',
                );
                self::pressKey($page, 'Delete', 'Delete', 46, 2);
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($block['leadingForward']),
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
                    'window.__canonical.control.value === ' . json_encode($block['leadingForwardTyped']),
                    $block['label'] . ' leading P Delete markdown',
                );
                $typedForward = $snapshot($page);
                self::assertFalse($typedForward['literalRun']);
                self::assertSame([], $typedForward['suppressedInline']);
                self::assertSame($block['leadingForwardTyped'], $typedForward['value']);
            }

            foreach ($blocks as $block) {
                $mid = str_replace('`abc`', '`abc`Z', $block['source']);
                self::mountEditor($page, $block['source']);
                self::assertIsArray($page->evaluate('window.__wordLiteralSelect(3, 3)'));
                self::pressKey($page, 'Escape', 'Escape', 27);
                self::typeText($page, 'Z');
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($mid),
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
                    'window.__canonical.editor.getState().literalInlineRun === null',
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
                        'window.__canonical.control.value === ' . json_encode($mid . '**B**'),
                        $block['label'] . ' trailing Z markdown',
                    );
                    $typed = $snapshot($page);
                    self::assertFalse($typed['literalRun']);
                    self::assertSame([], $typed['suppressedInline']);
                    self::assertSame($mid . '**B**', $typed['value']);
                    self::assertSame('B', $typed['strongText']);
                }

                self::mountEditor($page, $block['source']);
                self::assertIsArray($page->evaluate('window.__wordLiteralSelect(3, 3)'));
                self::pressKey($page, 'Escape', 'Escape', 27);
                self::typeText($page, 'Z');
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($mid),
                    $block['label'] . ' trailing Z before Backspace',
                );
                self::pressKey($page, 'Backspace', 'Backspace', 8, 2);
                self::waitForCondition(
                    $page,
                    'window.__canonical.control.value === ' . json_encode($block['emptyMarker']),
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
            self::mountEditor($page, $link);
            $selected = $page->evaluate('window.__wordLiteralSelect(3, 3)');
            self::assertIsArray($selected);
            self::assertSame(7, $selected['offset']);
            self::assertSame('inside-code', $selected['affinity']);
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, 'Z');
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "[x y `abc`Z](https://e.com)"',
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
                'window.__canonical.editor.getState().literalInlineRun === null',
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
                'window.__canonical.control.value === "[x y `abc`Z**B**](https://e.com)"',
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

            self::mountEditor($page, $link);
            self::assertIsArray($page->evaluate('window.__wordLiteralSelect(3, 3)'));
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, 'Z');
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "[x y `abc`Z](https://e.com)"',
                'link container trailing Z before Backspace',
            );
            self::pressKey($page, 'Backspace', 'Backspace', 8, 2);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "[x y ](https://e.com)"',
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
                'window.__canonical.control.value === "[x y **B**](https://e.com)"',
                'link container trailing Z Backspace markdown',
            );
            $linkBackTyped = $snapshot($page);
            self::assertFalse($linkBackTyped['literalRun']);
            self::assertSame([], $linkBackTyped['suppressedInline']);
            self::assertSame('B', $linkBackTyped['strongText']);
            self::assertSame('x y B', $linkBackTyped['linkText']);
            self::assertSame(1, $linkBackTyped['linkCount']);
            self::assertSame('https://e.com', $linkBackTyped['linkHref']);

            self::mountEditor($page, '# `abc`');
            self::assertIsArray($page->evaluate('window.__wordLiteralSelect(3, 3)'));
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::typeText($page, ' ');
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "# `abc` "',
                'heading trailing whitespace run',
            );
            $trailingWhitespace = $snapshot($page);
            self::assertTrue($trailingWhitespace['literalRun']);
            self::assertTrue($trailingWhitespace['literalVisible']);
            self::assertSame(4, $trailingWhitespace['selection']['offset']);
            self::pressKey($page, 'Delete', 'Delete', 46, 2);
            self::waitForCondition(
                $page,
                'window.__canonical.editor.getState().literalInlineRun === null',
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
                'window.__canonical.control.value === "# `abc` **B**"',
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
            $browser->close();
        }
    }

    public function testTrustedClipboardTrailingNewlineAndSentinelFreeCopyPaste(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);

            // Trailing-newline paste into an empty editor must keep the raw
            // trailing newline without creating an extra blank paragraph.
            self::mountEditor($page, '');
            self::assertTrue($page->evaluate(
                'navigator.clipboard.writeText("bold\\n").then(() => true)',
            ));
            $center = self::elementCenter($page, 'window.__canonical.editor.surface');
            self::clickAt($page, $center['x'], $center['y']);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "bold\\n"',
                'trailing-newline paste to commit',
            );
            $trailing = $page->evaluate(<<<'JS'
({
    value: window.__canonical.control.value,
    paragraphs: window.__canonical.editor.surface.querySelectorAll('p').length,
    text: window.__canonical.editor.surface.textContent,
    html: window.__canonical.editor.surface.innerHTML,
})
JS);
            self::assertIsArray($trailing);
            self::assertSame("bold\n", $trailing['value']);
            self::assertSame(1, $trailing['paragraphs']);
            self::assertSame('bold', $trailing['text']);
            self::assertFalse(str_contains((string) $trailing['html'], "\u{200b}"));

            // Copying formatted/multi-block content writes sentinel-free
            // markdown to the real clipboard and pasting it back restores
            // formatting without adding a blank paragraph.
            $source = "# Heading\n\n**bold** and *italic*\n\n- one\n- two";
            self::mountEditor($page, $source);
            self::clickAt($page, $center['x'], $center['y']);
            self::pressKey($page, 'a', 'KeyA', 65, 2, null, ['selectAll']);
            self::pressKey($page, 'c', 'KeyC', 67, 2, null, ['copy']);
            $clipboardText = $page->evaluate('navigator.clipboard.readText()');
            self::assertIsString($clipboardText);
            self::assertFalse(str_contains($clipboardText, "\u{200b}"));
            self::assertStringContainsString('**bold**', $clipboardText);
            self::assertStringContainsString('# Heading', $clipboardText);
            self::assertStringContainsString('- one', $clipboardText);

            self::mountEditor($page, '');
            self::clickAt($page, $center['x'], $center['y']);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value.includes("# Heading")',
                'sentinel-free clipboard paste to commit',
            );
            $pasted = $page->evaluate(<<<'JS'
({
    value: window.__canonical.control.value,
    heading: window.__canonical.editor.surface.querySelector('.wysiwyg-heading')?.textContent ?? null,
    strong: window.__canonical.editor.surface.querySelector('strong')?.textContent ?? null,
    italic: window.__canonical.editor.surface.querySelector('em')?.textContent ?? null,
    items: [...window.__canonical.editor.surface.querySelectorAll('li')].map((li) => li.textContent),
    html: window.__canonical.editor.surface.innerHTML,
})
JS);
            self::assertIsArray($pasted);
            self::assertSame($clipboardText, $pasted['value']);
            self::assertSame('Heading', $pasted['heading']);
            self::assertSame('bold', $pasted['strong']);
            self::assertSame('italic', $pasted['italic']);
            self::assertSame(['one', 'two'], $pasted['items']);
            self::assertFalse(str_contains((string) $pasted['html'], "\u{200b}"));
            self::assertFalse(str_contains((string) $pasted['value'], "\u{200b}"));

            // Live-typed formatting followed by an empty paragraph copies
            // sentinel-free markdown and pastes back without an extra block.
            self::mountEditor($page, '');
            $liveCenter = self::elementCenter($page, 'window.__canonical.editor.surface');
            self::clickAt($page, $liveCenter['x'], $liveCenter['y']);
            self::typeText($page, '**bold**');
            self::pressKey($page, 'Enter', 'Enter', 13, 0, "\r");
            self::assertSame("**bold**\n\n", $page->evaluate('window.__canonical.control.value'));
            $liveHtml = $page->evaluate('window.__canonical.editor.surface.innerHTML');
            self::assertIsString($liveHtml);
            self::assertFalse(str_contains($liveHtml, "\u{200b}"));
            self::pressKey($page, 'a', 'KeyA', 65, 2, null, ['selectAll']);
            self::pressKey($page, 'c', 'KeyC', 67, 2, null, ['copy']);
            $liveClipboard = $page->evaluate('navigator.clipboard.readText()');
            self::assertIsString($liveClipboard);
            self::assertSame("**bold**\n\n", $liveClipboard);
            self::assertFalse(str_contains($liveClipboard, "\u{200b}"));
            self::mountEditor($page, '');
            self::clickAt($page, $liveCenter['x'], $liveCenter['y']);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "**bold**\\n\\n"',
                'live-formatted blank-paragraph paste to commit',
            );
            $livePasted = $page->evaluate(<<<'JS'
({
    value: window.__canonical.control.value,
    paragraphs: window.__canonical.editor.surface.querySelectorAll('p').length,
    html: window.__canonical.editor.surface.innerHTML,
})
JS);
            self::assertIsArray($livePasted);
            self::assertSame("**bold**\n\n", $livePasted['value']);
            self::assertSame(2, $livePasted['paragraphs']);
            self::assertFalse(str_contains((string) $livePasted['html'], "\u{200b}"));

            // Partial literal marker/underscore fragments copy as
            // self-contained markdown and paste back as visible text.
            self::mountEditor($page, 'a --- b');
            self::selectRange($page, [0], 2, [0], 5);
            self::pressKey($page, 'c', 'KeyC', 67, 2, null, ['copy']);
            $markerClipboard = $page->evaluate('navigator.clipboard.readText()');
            self::assertIsString($markerClipboard);
            self::assertSame('\\---', $markerClipboard);
            self::mountEditor($page, '');
            self::clickAt($page, $center['x'], $center['y']);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value !== ""',
                'literal marker paste to commit',
            );
            $markerPasted = $page->evaluate(<<<'JS'
({
    text: window.__canonical.editor.surface.textContent,
    hr: window.__canonical.editor.surface.querySelector('hr') !== null,
})
JS);
            self::assertIsArray($markerPasted);
            self::assertSame('---', $markerPasted['text']);
            self::assertFalse($markerPasted['hr']);

            self::mountEditor($page, 'a_b_c');
            self::selectRange($page, [0], 1, [0], 4);
            self::pressKey($page, 'c', 'KeyC', 67, 2, null, ['copy']);
            $underscoreClipboard = $page->evaluate('navigator.clipboard.readText()');
            self::assertIsString($underscoreClipboard);
            self::assertSame('\\_b\\_', $underscoreClipboard);
            self::mountEditor($page, '');
            self::clickAt($page, $center['x'], $center['y']);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value !== ""',
                'literal underscore paste to commit',
            );
            $underscorePasted = $page->evaluate(<<<'JS'
({
    text: window.__canonical.editor.surface.textContent,
    em: window.__canonical.editor.surface.querySelector('em') !== null,
})
JS);
            self::assertIsArray($underscorePasted);
            self::assertSame('_b_', $underscorePasted['text']);
            self::assertFalse($underscorePasted['em']);

            // Partial code-block selections copy as safe fenced code and
            // paste back as literal code text preserving block markers and
            // underscores.
            self::mountEditor($page, "```\na --- b\n```");
            self::selectRange($page, [0], 2, [0], 5);
            self::pressKey($page, 'c', 'KeyC', 67, 2, null, ['copy']);
            $codeMarkerClipboard = $page->evaluate('navigator.clipboard.readText()');
            self::assertIsString($codeMarkerClipboard);
            self::assertStringContainsString('---', $codeMarkerClipboard);
            self::assertStringContainsString('```', $codeMarkerClipboard);
            self::mountEditor($page, '');
            self::clickAt($page, $center['x'], $center['y']);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value !== ""',
                'partial code marker paste to commit',
            );
            $codeMarkerPasted = $page->evaluate(<<<'JS'
({
    text: window.__canonical.editor.surface.querySelector('pre code')?.textContent ?? null,
    hr: window.__canonical.editor.surface.querySelector('hr') !== null,
})
JS);
            self::assertIsArray($codeMarkerPasted);
            self::assertSame('---', $codeMarkerPasted['text']);
            self::assertFalse($codeMarkerPasted['hr']);

            self::mountEditor($page, "```\na_b_c\n```");
            self::selectRange($page, [0], 1, [0], 4);
            self::pressKey($page, 'c', 'KeyC', 67, 2, null, ['copy']);
            $codeUnderscoreClipboard = $page->evaluate('navigator.clipboard.readText()');
            self::assertIsString($codeUnderscoreClipboard);
            self::assertStringContainsString('_b_', $codeUnderscoreClipboard);
            self::mountEditor($page, '');
            self::clickAt($page, $center['x'], $center['y']);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value !== ""',
                'partial code underscore paste to commit',
            );
            $codeUnderscorePasted = $page->evaluate(<<<'JS'
({
    text: window.__canonical.editor.surface.querySelector('pre code')?.textContent ?? null,
    em: window.__canonical.editor.surface.querySelector('em') !== null,
})
JS);
            self::assertIsArray($codeUnderscorePasted);
            self::assertSame('_b_', $codeUnderscorePasted['text']);
            self::assertFalse($codeUnderscorePasted['em']);
        } finally {
            $browser->close();
        }
    }

    public function testTrustedImeInPlainBoldAndList(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);

            self::mountEditor($page, 'hello world');
            self::selectRange($page, [0], 5, [0], 5);
            $page->sendCommand('Input.imeSetComposition', [
                'text' => 'にほ',
                'selectionStart' => 2,
                'selectionEnd' => 2,
            ]);
            $page->sendCommand('Input.insertText', ['text' => '日本']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "hello日本 world"',
                'plain IME composition to commit',
            );
            self::assertSame('hello日本 world', $page->evaluate('window.__canonical.control.value'));

            self::mountEditor($page, '**bold** tail');
            self::selectRange($page, [0], 4, [0], 4);
            $page->sendCommand('Input.imeSetComposition', [
                'text' => 'にほ',
                'selectionStart' => 2,
                'selectionEnd' => 2,
            ]);
            $page->sendCommand('Input.insertText', ['text' => '日本']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "**bold日本** tail"',
                'bold IME composition to commit',
            );
            self::assertSame('bold日本', $page->evaluate(
                'window.__canonical.editor.surface.querySelector("strong")?.textContent ?? null',
            ));

            self::mountEditor($page, "- one\n- two");
            self::selectRange($page, [0, 'items', 0], 3, [0, 'items', 0], 3);
            $page->sendCommand('Input.imeSetComposition', [
                'text' => 'にほ',
                'selectionStart' => 2,
                'selectionEnd' => 2,
            ]);
            $page->sendCommand('Input.insertText', ['text' => '日本']);
            self::waitForCondition(
                $page,
                'window.__canonical.control.value === "- one日本\\n- two"',
                'list IME composition to commit',
            );
            $snapshot = self::editorSnapshot($page);
            self::assertSame("- one日本\n- two", $snapshot['value']);
            self::assertSame('one日本', $page->evaluate(
                'window.__canonical.editor.surface.querySelector("ul > li")?.textContent ?? null',
            ));
            self::assertFalse($snapshot['hasSentinel']);
        } finally {
            $browser->close();
        }
    }

    public function testTrustedMaxlengthEscapeAndNestedBlockCommands(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser, grantClipboard: true);

            self::mountEditor($page, '', ['maxlength' => '5']);
            $center = self::elementCenter($page, 'window.__canonical.editor.surface');
            self::clickAt($page, $center['x'], $center['y']);
            self::typeText($page, '123456');
            self::assertSame('12345', $page->evaluate('window.__canonical.control.value'));

            self::assertTrue($page->evaluate(
                'navigator.clipboard.writeText("1234567890").then(() => true)',
            ));
            self::pressKey($page, 'a', 'KeyA', 65, 2, null, ['selectAll']);
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::assertSame(
                '12345',
                $page->evaluate('window.__canonical.control.value'),
                'over-limit paste must be rejected atomically',
            );

            // Escape pending block state survives a rejected over-limit paste
            // and a later in-budget character still creates the plain paragraph.
            self::mountEditor($page, "# Title\n\naf", ['maxlength' => '17']);
            self::selectRange($page, [0], 7, [0], 7);
            self::pressKey($page, 'Escape', 'Escape', 27);
            self::assertTrue($page->evaluate(
                'navigator.clipboard.writeText("1234567890").then(() => true)',
            ));
            self::pressKey($page, 'v', 'KeyV', 86, 2, null, ['paste']);
            self::assertSame("# Title\n\naf", $page->evaluate('window.__canonical.control.value'));
            self::assertSame('false', $page->evaluate(
                'window.__canonical.editor.toolbar.querySelector("[data-wysiwyg-command=\\"heading\\"]").getAttribute("aria-pressed")',
            ));
            self::typeText($page, 'Z');
            self::assertSame("# Title\n\nZ\n\naf", $page->evaluate('window.__canonical.control.value'));

            // Nested list block commands through trusted toolbar clicks.
            self::mountEditor($page, "- one\n  - nested a\n  - nested b\n- two");
            self::selectRange(
                $page,
                [0, 'items', 0, 'lists', 0, 'items', 0],
                0,
                [0, 'items', 0, 'lists', 0, 'items', 1],
                8,
            );
            $quoteButton = self::elementCenter(
                $page,
                'window.__canonical.editor.toolbar.querySelector("[data-wysiwyg-command=\\"blockquote\\"]")',
            );
            self::clickAt($page, $quoteButton['x'], $quoteButton['y']);
            self::assertSame(
                "- one\n\n> nested a\n>\n> nested b\n\n- two",
                $page->evaluate('window.__canonical.control.value'),
            );
            self::pressKey($page, 'z', 'KeyZ', 90, 2);
            self::assertSame(
                "- one\n  - nested a\n  - nested b\n- two",
                $page->evaluate('window.__canonical.control.value'),
                'nested block command must participate in model undo',
            );
            self::selectRange(
                $page,
                [0, 'items', 0, 'lists', 0, 'items', 0],
                0,
                [0, 'items', 0, 'lists', 0, 'items', 1],
                8,
            );
            $codeButton = self::elementCenter(
                $page,
                'window.__canonical.editor.toolbar.querySelector("[data-wysiwyg-command=\\"code-block\\"]")',
            );
            self::clickAt($page, $codeButton['x'], $codeButton['y']);
            self::assertSame(
                "- one\n\n```\nnested a\nnested b\n```\n\n- two",
                $page->evaluate('window.__canonical.control.value'),
            );
        } finally {
            $browser->close();
        }
    }

    public function testTrustedDropCommitsAtDropPointInsteadOfStaleCaret(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            self::mountEditor($page, 'hello world');
            self::selectRange($page, [0], 0, [0], 0);
            $point = $page->evaluate(<<<'JS'
(() => {
    const paragraph = window.__canonical.editor.surface.querySelector('p');
    const textNode = [...paragraph.childNodes].find((node) => node.nodeType === Node.TEXT_NODE);
    const range = document.createRange();
    range.setStart(textNode, 8);
    range.setEnd(textNode, 9);
    const rect = range.getBoundingClientRect();
    const x = rect.left + rect.width / 2;
    const y = rect.top + rect.height / 2;
    const caret = document.caretRangeFromPoint(x, y);
    return {x, y, caretOffset: caret?.startOffset ?? null};
})()
JS);
            self::assertIsArray($point);
            self::assertSame(8, $point['caretOffset'] ?? null);
            $dragData = [
                'items' => [
                    ['mimeType' => 'text/plain', 'data' => 'X', 'title' => '', 'baseURL' => ''],
                ],
                'dragOperationsMask' => 1,
            ];
            foreach (['dragEnter', 'dragOver', 'drop'] as $type) {
                $page->sendCommand('Input.dispatchDragEvent', [
                    'type' => $type,
                    'x' => $point['x'],
                    'y' => $point['y'],
                    'data' => $dragData,
                ]);
            }
            self::waitForCondition(
                $page,
                'window.__canonical.control.value !== "hello world"',
                'trusted drop to commit at the drop point',
            );
            self::assertSame('hello woXrld', $page->evaluate('window.__canonical.control.value'));
        } finally {
            $browser->close();
        }
    }

    public function testDropFallsBackToSyncedDomSelectionWithoutCaretPoint(): void
    {
        $browser = ChromiumBrowser::launch(self::WINDOW_ARGUMENTS);
        try {
            $page = self::launchFixturePage($browser);
            foreach (['unavailable', 'null', 'outside'] as $mode) {
                self::mountEditor($page, 'hello world');
                $modeJson = json_encode($mode);
                $result = $page->evaluate(<<<JS
((mode) => {
    const {editor, control} = window.__canonical;
    const {selection} = window.__canonicalModules;
    editor.surface.focus();
    editor.setSelection(selection.createAnchor([0], 0), selection.createAnchor([0], 0));
    const paragraph = editor.surface.querySelector('p');
    const textNode = [...paragraph.childNodes].find((node) => node.nodeType === Node.TEXT_NODE);
    const domRange = document.createRange();
    domRange.setStart(textNode, 8);
    domRange.collapse(true);
    const domSelection = window.getSelection();
    domSelection.removeAllRanges();
    domSelection.addRange(domRange);
    const previous = document.caretRangeFromPoint;
    if (mode === 'unavailable') {
        document.caretRangeFromPoint = undefined;
    } else if (mode === 'null') {
        document.caretRangeFromPoint = () => null;
    } else {
        const outside = document.createElement('div');
        outside.textContent = 'outside';
        const outsideRange = document.createRange();
        outsideRange.setStart(outside.firstChild, 1);
        outsideRange.collapse(true);
        document.caretRangeFromPoint = () => outsideRange;
    }
    const dropEvent = new Event('drop', {bubbles: true, cancelable: true});
    Object.defineProperty(dropEvent, 'dataTransfer', {
        value: {
            types: ['text/plain'],
            getData(type) { return type === 'text/plain' ? 'X' : ''; },
        },
    });
    editor.surface.dispatchEvent(dropEvent);
    const result = {
        prevented: dropEvent.defaultPrevented,
        value: control.value,
        path: editor.getState().selection.anchor.path.join(','),
        offset: editor.getState().selection.anchor.offset,
    };
    document.caretRangeFromPoint = previous;
    return result;
})({$modeJson})
JS);
                self::assertIsArray($result);
                self::assertTrue($result['prevented'] ?? false, $mode . ' drop must be handled');
                self::assertSame('hello woXrld', $result['value'] ?? null, $mode . ' drop must use synced DOM selection');
                self::assertSame('0', $result['path'] ?? null, $mode . ' drop path');
                self::assertSame(9, $result['offset'] ?? null, $mode . ' drop caret');
            }
        } finally {
            $browser->close();
        }
    }

    private static function launchFixturePage(ChromiumBrowser $browser, bool $grantClipboard = false): CdpPage
    {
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
        self::assertTrue($page->evaluate('window.__cdpFixtureReady === true'));
        self::assertTrue($page->evaluate('document.hasFocus() === true'));
        return $page;
    }

    /** @param array<string, string> $attributes */
    private static function mountEditor(CdpPage $page, string $value, array $attributes = []): void
    {
        $payload = json_encode([
            'value' => $value,
            'attributes' => $attributes,
        ]);
        $mounted = $page->evaluate(<<<JS
(() => {
    const {wysiwyg, fixture} = window.__canonicalModules;
    window.__canonical?.editor?.destroy();
    fixture.replaceChildren();
    const control = document.createElement('textarea');
    const payload = {$payload};
    control.value = payload.value;
    for (const [name, attributeValue] of Object.entries(payload.attributes)) {
        control.setAttribute(name, attributeValue);
    }
    fixture.append(control);
    const editor = wysiwyg.attachWysiwygEditor(control);
    window.__canonical = {control, editor};
    return true;
})()
JS);
        self::assertTrue($mounted);
        self::assertTrue($page->evaluate('window.__canonical.control.value === ' . json_encode($value)));
    }

    private static function selectRange(
        CdpPage $page,
        array $startPath,
        int $startOffset,
        array $endPath,
        int $endOffset,
    ): void {
        $anchors = json_encode(['startPath' => $startPath, 'startOffset' => $startOffset,
            'endPath' => $endPath, 'endOffset' => $endOffset]);
        $page->evaluate(<<<JS
(() => {
    const {selection} = window.__canonicalModules;
    const {editor, control} = window.__canonical;
    const data = {$anchors};
    editor.surface.focus();
    editor.setSelection(
        selection.createAnchor(data.startPath, data.startOffset),
        selection.createAnchor(data.endPath, data.endOffset),
    );
    document.dispatchEvent(new Event('selectionchange'));
    return true;
})()
JS);
        self::assertTrue($page->evaluate('document.activeElement === window.__canonical.editor.surface'));
    }

    /** @return array<string, mixed> */
    private static function editorSnapshot(CdpPage $page): array
    {
        $snapshot = $page->evaluate(<<<'JS'
(() => {
    const {editor, control} = window.__canonical;
    const edit = editor;
    return {
        value: control.value,
        surfaceText: edit.surface.textContent,
        strongText: edit.surface.querySelector('strong')?.textContent ?? null,
        boldPressed: edit.toolbar.querySelector('[data-wysiwyg-command="bold"]').getAttribute('aria-pressed'),
        hasSentinel: edit.surface.innerHTML.includes('\u200b'),
    };
})()
JS);
        self::assertIsArray($snapshot);
        return $snapshot;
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
        self::assertIsArray($center);
        self::assertIsNumeric($center['x'] ?? null);
        self::assertIsNumeric($center['y'] ?? null);
        return ['x' => (float) $center['x'], 'y' => (float) $center['y']];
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
        self::dispatchKey($page, $text === null ? 'rawKeyDown' : 'keyDown', $key, $code, $virtualKeyCode, $modifiers, $text, $commands);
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
}
