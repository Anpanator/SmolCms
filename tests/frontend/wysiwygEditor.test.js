import {assertEqual, assertFalse, assertThrows, assertTrue, settle} from './assert.js';
import {assertNoMarkup, mockFetch, submitForm, useFetch} from './mocks.js';
import {
    attachWysiwygEditor,
    createWysiwygEditor,
    getWysiwygEditor,
    renderMarkdown,
} from '../../public/js/wysiwygEditor.js';
import {createTaskPanel} from '../../public/js/projects/taskPanel.js';
import {taskComment, taskDetail} from './fixtures/taskFixtures.js';

function renderContainer(source, fixture = null) {
    const container = document.createElement('div');
    container.append(renderMarkdown(source));
    if (fixture !== null) {
        fixture.append(container);
    }
    return container;
}

function createAttachedEditor(fixture, tag = 'textarea', value = '', options = {}) {
    const control = document.createElement(tag);
    control.className = 'field-input test-wysiwyg-control';
    control.id = `test-wysiwyg-${tag}-${Math.random().toString(36).slice(2)}`;
    control.name = 'body';
    if (tag === 'textarea') {
        control.rows = 3;
    } else {
        control.type = 'text';
    }
    control.value = value;
    fixture.append(control);
    const editor = attachWysiwygEditor(control, options);
    return {control, editor};
}

function inputValue(control, value) {
    control.value = value;
    control.dispatchEvent(new Event('input', {bubbles: true}));
}

function findTextNode(root, needle, occurrence = 0) {
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    let seen = 0;
    while (walker.nextNode()) {
        const node = walker.currentNode;
        const index = node.nodeValue.indexOf(needle);
        if (index !== -1) {
            if (seen === occurrence) {
                return {node, index};
            }
            seen++;
        }
    }
    throw new Error(`Text ${JSON.stringify(needle)} not found in ${root.textContent}`);
}

function focusEditable(root) {
    const editable = root instanceof Element && root.isContentEditable
        ? root
        : (root instanceof Element ? root.closest('[contenteditable="true"]') : null);
    if (editable !== null && editable !== undefined) {
        editable.focus({preventScroll: true});
    }
}

function selectText(root, needle, occurrence = 0) {
    focusEditable(root);
    const {node, index} = findTextNode(root, needle, occurrence);
    const range = document.createRange();
    range.setStart(node, index);
    range.setEnd(node, index + needle.length);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
    return range;
}

function placeCaretInText(root, needle, position = 'end', occurrence = 0) {
    focusEditable(root);
    const {node, index} = findTextNode(root, needle, occurrence);
    const offset = position === 'start' ? index : index + needle.length;
    const range = document.createRange();
    range.setStart(node, offset);
    range.collapse(true);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
    return range;
}

function placeCaretInBlock(block, offset = 0) {
    focusEditable(block);
    const range = document.createRange();
    range.setStart(block, offset);
    range.collapse(true);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
    return range;
}

function insertSurfaceText(editor, text) {
    editor.surface.focus();
    let inserted = false;
    try {
        inserted = document.execCommand('insertText', false, text);
    } catch {
        inserted = false;
    }
    if (!inserted) {
        const selection = window.getSelection();
        if (selection !== null && selection.rangeCount > 0) {
            const range = selection.getRangeAt(0);
            range.deleteContents();
            const node = document.createTextNode(text);
            range.insertNode(node);
            const after = document.createRange();
            after.setStartAfter(node);
            after.collapse(true);
            selection.removeAllRanges();
            selection.addRange(after);
        }
        editor.surface.dispatchEvent(new InputEvent('input', {
            bubbles: true,
            inputType: 'insertText',
            data: text,
        }));
    }
}

function pressKey(surface, key, options = {}) {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
        ...options,
    });
    surface.dispatchEvent(event);
    return event;
}

function clickCommand(editor, command) {
    const button = editor.element.querySelector(`[data-wysiwyg-command="${command}"]`);
    assertTrue(button !== null, `the ${command} toolbar button should exist`);
    button.dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
    button.click();
    return button;
}

function findMainStylesheet() {
    for (const sheet of document.styleSheets) {
        if ((sheet.href ?? '').endsWith('/public/css/main.css')) {
            return sheet;
        }
    }
    throw new Error('main.css stylesheet not found on the runner page');
}

function collectRules(sheet) {
    const rules = [];
    const visit = (cssRules) => {
        for (const rule of cssRules) {
            if (rule instanceof CSSStyleRule) {
                rules.push({
                    selector: rule.selectorText.replace(/\s+/g, ' '),
                    text: rule.cssText.replace(/\s+/g, '').toLowerCase(),
                });
                continue;
            }
            if (rule.styleSheet !== undefined && rule.styleSheet !== null) {
                visit(rule.styleSheet.cssRules);
            } else if (rule.cssRules !== undefined) {
                visit(rule.cssRules);
            }
        }
    };
    visit(sheet.cssRules);
    return rules;
}

function findRule(rules, selectorPart, textPart = '') {
    return rules.find((rule) => rule.selector.includes(selectorPart) && rule.text.includes(textPart));
}

async function mountPanel(fixture, handler, options = {}) {
    const fetchMock = mockFetch(handler);
    const restore = useFetch(fetchMock);
    const panel = createTaskPanel({taskId: 101, projectId: 1, ...options});
    fixture.append(panel.element);
    await settle();
    return {
        panel,
        fetchMock,
        restore() {
            panel.cancel();
            document.querySelectorAll('.modal-backdrop').forEach((modal) => modal.remove());
            restore();
        },
    };
}

export function testMarkdownRendersDiscordInlineFormatting() {
    const view = renderContainer(
        '**bold** *italic* _also italic_ __underline__ ~~strike~~ ||spoiler||',
    );
    assertEqual(view.querySelector('strong')?.textContent, 'bold');
    const emphasis = [...view.querySelectorAll('em')].map((node) => node.textContent);
    assertEqual(emphasis.join('|'), 'italic|also italic');
    assertEqual(view.querySelector('u')?.textContent, 'underline');
    assertEqual(view.querySelector('s')?.textContent, 'strike');
    const spoiler = view.querySelector('.wysiwyg-spoiler');
    assertEqual(spoiler?.textContent, 'spoiler');
    assertEqual(spoiler?.getAttribute('tabindex'), '0');
    assertEqual(view.textContent, 'bold italic also italic underline strike spoiler');

    const combined = renderContainer(
        '***bold italic*** __*underline italic*__ __**underline bold**__ __***all three***__',
    );
    const strongItalic = combined.querySelector('strong > em');
    assertEqual(strongItalic?.textContent, 'bold italic');
    assertEqual(combined.querySelector('u > em')?.textContent, 'underline italic');
    assertEqual(combined.querySelector('u > strong')?.textContent, 'underline bold');
    assertEqual(combined.querySelector('u > strong > em')?.textContent, 'all three');

    const inlineCode = renderContainer('Use `const x = **1**` here');
    const code = inlineCode.querySelector('code.wysiwyg-inline-code');
    assertEqual(code?.textContent, 'const x = **1**');
    assertEqual(inlineCode.querySelector('strong'), null, 'inline code must not parse nested formatting');
}

export function testMarkdownRendersBlocksListsLinksAndCodeBlocks() {
    const codeBlock = renderContainer('```const x = 1;```');
    const pre = codeBlock.querySelector('pre.wysiwyg-code-block');
    assertEqual(pre?.querySelector('code')?.textContent, 'const x = 1;');
    assertEqual(codeBlock.querySelector('.wysiwyg-paragraph'), null);

    const fenced = renderContainer('```js\nconst x = 1;\n```');
    const fencedPre = fenced.querySelector('pre.wysiwyg-code-block');
    assertEqual(fencedPre?.getAttribute('data-language'), 'js');
    assertEqual(fencedPre?.querySelector('code')?.textContent, 'const x = 1;');

    const unmatched = renderContainer('```code');
    assertEqual(unmatched.querySelector('pre'), null, 'an unmatched fence must stay literal');
    assertTrue(unmatched.textContent.includes('```code'));

    const structured = renderContainer('# Big\n## Medium\n### Small\n-# Subtle\n#NoSpace');
    assertEqual(structured.querySelector('.wysiwyg-heading--1')?.textContent, 'Big');
    assertEqual(structured.querySelector('.wysiwyg-heading--1')?.getAttribute('role'), 'heading');
    assertEqual(structured.querySelector('.wysiwyg-heading--1')?.getAttribute('aria-level'), '1');
    assertEqual(structured.querySelector('.wysiwyg-heading--2')?.textContent, 'Medium');
    assertEqual(structured.querySelector('.wysiwyg-heading--3')?.textContent, 'Small');
    assertEqual(structured.querySelector('.wysiwyg-subtext')?.textContent, 'Subtle');
    assertTrue(structured.textContent.includes('#NoSpace'), 'a heading needs a space after the hash');

    const lists = renderContainer('- one\n  - nested\n1. first\n2. second');
    const topLists = [...lists.children].filter((node) => node.classList.contains('wysiwyg-list'));
    assertEqual(topLists.length, 2, 'a bullet list followed by an ordered list should produce two lists');
    assertEqual(topLists[0].tagName, 'UL');
    assertEqual(topLists[0].querySelector('li')?.firstChild?.textContent, 'one');
    assertEqual(topLists[0].querySelector('li > ul > li')?.textContent, 'nested');
    assertEqual(topLists[1].tagName, 'OL');
    assertEqual([...topLists[1].querySelectorAll(':scope > li')].map((li) => li.textContent).join('|'),
        'first|second');

    const links = renderContainer('[docs](https://example.com/path) [mail](mailto:test@example.com)');
    const anchors = [...links.querySelectorAll('a.wysiwyg-link')];
    assertEqual(anchors.length, 2);
    assertEqual(anchors[0].getAttribute('href'), 'https://example.com/path');
    assertEqual(anchors[0].getAttribute('target'), '_blank');
    assertEqual(anchors[0].getAttribute('rel'), 'noopener noreferrer');
    assertEqual(anchors[1].getAttribute('href'), 'mailto:test@example.com');

    const unsafe = renderContainer('[bad](javascript:alert(1))');
    assertEqual(unsafe.querySelector('a'), null, 'unsafe link schemes must not become anchors');
    assertTrue(unsafe.textContent.includes('[bad](javascript:alert(1))'));
}

export function testMarkdownSupportsHorizontalRulesArrowsAndMultilineLists() {
    const rule = renderContainer('above\n\n---\n\nbelow');
    assertEqual(rule.querySelectorAll('hr.wysiwyg-hr').length, 1);
    assertEqual(rule.children[0].textContent, 'above');
    assertEqual(rule.children[1].tagName, 'HR');
    assertEqual(rule.children[2].textContent, 'below');

    const arrows = renderContainer('a <- b <-> c -> d');
    assertEqual(arrows.textContent, 'a ← b ↔ c → d');

    const code = renderContainer('`->`');
    assertEqual(code.querySelector('code.wysiwyg-inline-code')?.textContent, '->');
    const blockCode = renderContainer('```\n<-\n```');
    assertEqual(blockCode.querySelector('pre code')?.textContent, '<-');

    const link = renderContainer('[arrow](https://example.com/a->b)');
    assertEqual(link.querySelector('a')?.getAttribute('href'), 'https://example.com/a->b');

    const multiline = renderContainer('- one\n  two\n- three');
    const items = [...multiline.querySelectorAll('ul > li')];
    assertEqual(items.length, 2);
    assertTrue(items[0].textContent.includes('one'));
    assertTrue(items[0].textContent.includes('two'));
    assertEqual(items[1].textContent, 'three');
}

export function testMarkdownEscapingAndBackslashes() {
    const escaped = renderContainer(
        '\\*not italic\\* \\*\\*not bold\\*\\* \\_\\_not underline\\_\\_ '
        + '\\~\\~not strike\\~\\~ \\|\\|not spoiler\\|\\| \\`not code\\`',
    );
    assertEqual(
        escaped.textContent,
        '*not italic* **not bold** __not underline__ ~~not strike~~ ||not spoiler|| `not code`',
    );
    assertEqual(escaped.querySelectorAll('em, strong, u, s, span, code').length, 0);

    const slash = renderContainer('\\\\');
    assertEqual(slash.textContent, '\\', 'two backslashes render one normal backslash');

    const slashThenItalic = renderContainer('\\\\*italic*');
    assertEqual(slashThenItalic.textContent, '\\italic');
    assertEqual(slashThenItalic.querySelector('em')?.textContent, 'italic');

    const trailingSlash = renderContainer('abc\\');
    assertEqual(trailingSlash.textContent, 'abc\\');

    const blockEscapes = renderContainer('\\> not a quote\n\\# not a heading\n\\- not a list');
    assertEqual(blockEscapes.querySelector('blockquote'), null);
    assertEqual(blockEscapes.querySelector('.wysiwyg-heading'), null);
    assertEqual(blockEscapes.querySelector('.wysiwyg-list'), null);
    assertEqual(blockEscapes.textContent, '> not a quote\n# not a heading\n- not a list');

    const codeEscapes = renderContainer('```a\\*b\\\\c```');
    assertEqual(codeEscapes.querySelector('pre code')?.textContent, 'a\\*b\\\\c',
        'backslashes inside code blocks stay literal');
}

export function testMarkdownBlockquotesAndQuoteMarkerStyling(fixture) {
    const view = renderContainer('> quoted **bold**\n> second line', fixture);
    const quotes = view.querySelectorAll('blockquote.wysiwyg-blockquote');
    assertEqual(quotes.length, 1, 'consecutive quote lines form one block quote');
    assertEqual(quotes[0].querySelector('strong')?.textContent, 'bold');
    assertTrue(quotes[0].textContent.includes('second line'));

    const multiline = renderContainer('>>> multi\nline two\nline three', fixture);
    const multilineQuotes = multiline.querySelectorAll('blockquote.wysiwyg-blockquote');
    assertEqual(multilineQuotes.length, 1, '>>> quotes the remaining lines as one block quote');
    assertTrue(multilineQuotes[0].textContent.includes('line three'));

    const quote = quotes[0];
    const before = getComputedStyle(quote, '::before');
    assertTrue(String(before.content).includes('"'), 'block quotes should display a double-quote symbol');
    assertEqual(before.position, 'absolute');
    assertTrue(before.top !== 'auto' && before.left !== 'auto',
        'the quote symbol should sit at the top-left corner');

    const rules = collectRules(findMainStylesheet());
    const quoteRule = findRule(rules, '.wysiwyg-blockquote::before', 'content:');
    assertTrue(quoteRule !== undefined, 'the stylesheet should define the block quote symbol');
    assertTrue(quoteRule.text.includes('position:absolute') && quoteRule.text.includes('top:')
        && quoteRule.text.includes('left:'), 'the quote symbol should be positioned at the top left');
}

export function testDeeplyNestedBlockquotesAreBoundedAndNeverThrow(fixture) {
    const deepQuote = '> '.repeat(2600) + 'x';
    let view;
    try {
        view = renderContainer(deepQuote, fixture);
    } catch (error) {
        throw new Error(`deeply nested block quotes must not throw: ${error?.message ?? error}`);
    }
    const quotes = view.querySelectorAll('blockquote.wysiwyg-blockquote');
    assertTrue(quotes.length > 0, 'the outer quote levels should still render');
    assertTrue(quotes.length <= 8, `block quote nesting must be capped (got ${quotes.length})`);
    assertTrue(view.textContent.includes('x'), 'content inside deeply nested quotes must survive');
    assertTrue(view.textContent.includes('> '), 'quote markers beyond the cap stay literal text');
}

export function testEditorReplacesPreviewWithFormattedEditableField(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '**bold** and *italic*');
    assertTrue(editor.element.classList.contains('wysiwyg-editor'));
    assertTrue(editor.element.hasAttribute('data-wysiwyg-editor'));
    assertEqual(editor.element.querySelector('.wysiwyg-preview'), null, 'there must be no separate preview');
    assertTrue(editor.surface.hasAttribute('contenteditable'));
    assertEqual(editor.surface.getAttribute('contenteditable'), 'true');
    assertEqual(editor.surface.getAttribute('role'), 'textbox');
    assertEqual(editor.surface.getAttribute('aria-multiline'), 'true');
    assertEqual(control.parentElement, editor.element);
    assertTrue(control.classList.contains('wysiwyg-source'), 'the source control is kept hidden');
    assertEqual(editor.element.querySelector('textarea'), control);
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'italic');
    assertEqual(editor.surface.textContent, 'bold and italic', 'formatting tokens are hidden');
    assertEqual(control.value, '**bold** and *italic*', 'the control keeps the raw markdown');
    assertEqual(getWysiwygEditor(control), editor);
    assertEqual(createWysiwygEditor(control), editor, 'attaching twice reuses the same editor');
    assertEqual(editor.toolbar.getAttribute('role'), 'toolbar');
    assertTrue(editor.toolbar.querySelector('[data-wysiwyg-command="bold"]') !== null);

    inputValue(control, '**bo');
    assertEqual(editor.surface.querySelector('strong'), null, 'unclosed bold does not format');
    assertEqual(editor.surface.textContent, '**bo');

    inputValue(control, '> quote');
    assertEqual(editor.surface.querySelector('blockquote.wysiwyg-blockquote')?.textContent, 'quote');

    editor.setValue('');
    assertEqual(control.value, '');
    assertEqual(editor.surface.textContent, '');
}

export function testEditorSupportsTextInputsAndSurfaceTyping(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello');
    assertEqual(editor.surface.textContent, 'hello');
    placeCaretInText(editor.surface, 'hello');
    insertSurfaceText(editor, ' world');
    assertEqual(editor.surface.textContent, 'hello world');
    assertEqual(control.value, 'hello world', 'surface edits sync raw markdown to the control');

    const input = document.createElement('input');
    input.type = 'text';
    input.value = '~~gone~~';
    fixture.append(input);
    const inputEditor = attachWysiwygEditor(input, {ariaLabel: 'Result'});
    assertEqual(inputEditor.element.querySelector('input'), input);
    assertEqual(inputEditor.surface.getAttribute('aria-label'), 'Result');
    assertEqual(inputEditor.surface.querySelector('s')?.textContent, 'gone');
    input.value = '||hidden||';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    assertEqual(inputEditor.surface.querySelector('.wysiwyg-spoiler')?.textContent, 'hidden');

    const parent = inputEditor.element.parentElement;
    const nextSibling = inputEditor.element.nextSibling;
    inputEditor.destroy();
    assertEqual(getWysiwygEditor(input), null);
    assertEqual(input.parentElement, parent);
    assertEqual(input.nextSibling, nextSibling, 'destroy restores the control in its original position');
    assertFalse(inputEditor.element.isConnected, 'destroy removes the editor wrapper');

    assertThrows(() => attachWysiwygEditor(document.createElement('div')),
        'attaching to a non-input control should throw');
}

export function testEditorRollsBackWrapperWhenInitialRenderThrows(fixture) {
    const control = document.createElement('textarea');
    control.value = 'initial';
    const nextSibling = document.createElement('span');
    fixture.append(control, nextSibling);
    let reads = 0;
    Object.defineProperty(control, 'value', {
        configurable: true,
        get() {
            reads++;
            throw new Error('simulated render failure');
        },
        set() {},
    });
    const error = assertThrows(() => attachWysiwygEditor(control), 'initial render errors should propagate');
    assertEqual(error.message, 'simulated render failure');
    assertTrue(reads > 0);
    assertEqual(control.parentElement, fixture, 'the control must return to its original parent');
    assertEqual(control.nextSibling, nextSibling, 'the control must return to its original position');
    assertEqual(fixture.querySelector('.wysiwyg-editor'), null, 'no editor wrapper should remain');
    assertEqual(getWysiwygEditor(control), null, 'a failed attach must not register an editor');
    control.dispatchEvent(new Event('input', {bubbles: true}));
    assertEqual(reads, 1, 'a failed attach must not leave an input listener behind');
    delete control.value;
}

export function testToolbarSitsOnTopOfTheEditFieldAlignedRight() {
    const {editor} = createAttachedEditor(document.createElement('div'), 'textarea', 'text');
    const toolbar = editor.toolbar;
    assertEqual(toolbar.parentElement, editor.element);
    assertFalse(toolbar.contains(editor.surface), 'the toolbar must not be inside the editable surface');
    assertTrue(editor.surface.parentElement === editor.element);
    const rules = collectRules(findMainStylesheet());
    const editorRule = findRule(rules, '.wysiwyg-editor', 'position:relative');
    assertTrue(editorRule !== undefined, 'the editor wrapper should anchor the toolbar');
    const toolbarRule = findRule(rules, '.wysiwyg-toolbar', 'position:absolute');
    assertTrue(toolbarRule !== undefined, 'the toolbar should overlay the edit field');
    assertTrue(toolbarRule.text.includes('right:') && toolbarRule.text.includes('justify-content:flex-end'),
        'toolbar buttons should align to the right edge');
    assertTrue(findRule(rules, '.wysiwyg-toolbar-button') !== undefined,
        'toolbar buttons should have dedicated styling');
    assertTrue(findRule(rules, '.wysiwyg-surface') !== undefined,
        'the unified edit field should have dedicated styling');
    assertTrue(findRule(rules, '.wysiwyg-preview') === undefined,
        'preview styles should be removed');
}

export function testBoldButtonWrapsMarkedTextAndAppliesFormattingImmediately(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello world');
    const button = editor.element.querySelector('[data-wysiwyg-command="bold"]');
    assertEqual(button.getAttribute('aria-label'), 'Bold');
    assertEqual(button.getAttribute('type'), 'button');
    selectText(editor.surface, 'world');
    clickCommand(editor, 'bold');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'world');
    assertEqual(control.value, 'hello **world**');
    assertEqual(editor.surface.textContent, 'hello world', 'bold tokens stay hidden');
    assertTrue(editor.surface.querySelector('strong') !== null, 'formatting applies immediately');

    selectText(editor.surface, 'world');
    clickCommand(editor, 'bold');
    assertEqual(editor.surface.querySelector('strong'), null, 'clicking bold again removes formatting');
    assertEqual(control.value, 'hello world');
}

export function testInlineToolbarButtonsReconstructMarkdownTokens(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'sample');
    const cases = [
        ['italic', '*sample*', 'em'],
        ['underline', '__sample__', 'u'],
        ['strikethrough', '~~sample~~', 's'],
        ['spoiler', '||sample||', '.wysiwyg-spoiler'],
        ['inline-code', '`sample`', 'code'],
    ];
    for (const [command, raw, selector] of cases) {
        editor.setValue('sample');
        selectText(editor.surface, 'sample');
        clickCommand(editor, command);
        assertEqual(control.value, raw, `${command} should produce the matching markdown token`);
        assertTrue(editor.surface.querySelector(selector) !== null, `${command} should render immediately`);
    }
}

export function testListButtonMovesMarkedTextIntoNewLineAsFirstListItem(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'before selected after');
    selectText(editor.surface, 'selected');
    clickCommand(editor, 'bullet-list');
    const children = [...editor.surface.children];
    assertEqual(children.map((node) => node.tagName).join('|'), 'P|UL|P');
    assertEqual(children[0].textContent, 'before');
    assertEqual(children[1].querySelector('li')?.textContent, 'selected');
    assertEqual(children[2].textContent, 'after');
    assertEqual(control.value, 'before\n\n- selected\n\nafter');

    editor.setValue('one item');
    placeCaretInText(editor.surface, 'one item');
    clickCommand(editor, 'ordered-list');
    assertEqual(editor.surface.querySelector('ol.wysiwyg-list > li')?.textContent, 'one item');
    assertEqual(control.value, '1. one item');
}

export function testEditingPreservesFormattingTokensWhenSerializing(fixture) {
    const raw = '**bold** _italic_ __under__ ~~strike~~ ||secret|| `code` '
        + '[docs](https://example.com) end';
    const {control, editor} = createAttachedEditor(fixture, 'textarea', raw);
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'italic');
    assertEqual(editor.surface.querySelector('u')?.textContent, 'under');
    assertEqual(editor.surface.querySelector('s')?.textContent, 'strike');
    assertEqual(editor.surface.querySelector('.wysiwyg-spoiler')?.textContent, 'secret');
    assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'code');
    assertEqual(editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href'), 'https://example.com');
    placeCaretInText(editor.surface, 'end');
    insertSurfaceText(editor, '!');
    assertEqual(
        control.value,
        '**bold** _italic_ __under__ ~~strike~~ ||secret|| `code` '
            + '[docs](https://example.com) end!',
    );
}

export function testHeadingAndHorizontalRuleToolbarButtons(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'Title');
    placeCaretInText(editor.surface, 'Title');
    clickCommand(editor, 'heading');
    assertEqual(editor.surface.querySelector('.wysiwyg-heading')?.textContent, 'Title');
    assertEqual(control.value, '# Title');
    clickCommand(editor, 'heading');
    assertEqual(editor.surface.querySelector('.wysiwyg-heading'), null);
    assertEqual(control.value, 'Title');

    placeCaretInText(editor.surface, 'Title');
    clickCommand(editor, 'horizontal-rule');
    assertEqual(editor.surface.querySelectorAll('hr.wysiwyg-hr').length, 1);
    assertEqual(control.value, 'Title\n\n---\n\n');
}

export function testLoadedQuotesAndCodeBlocksHaveTrailingEditableLine(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '> quoted');
    const quote = editor.surface.querySelector('blockquote.wysiwyg-blockquote');
    assertTrue(quote !== null);
    assertTrue(quote.nextElementSibling !== null && quote.nextElementSibling.tagName === 'P',
        'a rendered quote block ends with an editable line');
    assertEqual(control.value, '> quoted');

    editor.setValue('```\ncode\n```');
    const pre = editor.surface.querySelector('pre.wysiwyg-code-block');
    assertTrue(pre !== null);
    assertTrue(pre.nextElementSibling !== null && pre.nextElementSibling.tagName === 'P',
        'a rendered code block ends with an editable line');
    assertEqual(control.value, '```\ncode\n```');
}

export function testListKeyboardCreatesItemsLineBreaksAndLeavesEmptyItems(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- one\n- two');
    assertEqual(editor.surface.querySelectorAll('ul > li').length, 2);

    placeCaretInText(editor.surface, 'one');
    pressKey(editor.surface, 'Enter');
    assertEqual(editor.surface.querySelectorAll('ul > li').length, 3);
    const items = [...editor.surface.querySelectorAll('ul > li')];
    assertEqual(items[0].textContent, 'one');
    assertEqual(items[1].textContent, '');
    assertEqual(items[2].textContent, 'two');
    insertSurfaceText(editor, 'new');
    assertEqual(editor.surface.querySelectorAll('ul > li')[1].textContent, 'new');
    assertEqual(control.value, '- one\n- new\n- two');

    placeCaretInText(editor.surface, 'one');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(editor.surface.querySelectorAll('ul > li').length, 3,
        'Shift+Enter must not create a new list item');
    assertTrue(editor.surface.querySelector('ul > li')?.querySelector('br') !== null,
        'Shift+Enter inserts a line break in the same list item');
    insertSurfaceText(editor, 'continued');
    assertTrue(editor.surface.querySelector('ul > li')?.textContent.includes('continued'));
    assertTrue(control.value.includes('- one\n  continued'),
        `raw markdown keeps the list line break (got ${JSON.stringify(control.value)})`);

    editor.setValue('- item\n- ');
    const secondItem = [...editor.surface.querySelectorAll('ul > li')][1];
    placeCaretInBlock(secondItem);
    pressKey(editor.surface, 'Enter');
    assertEqual(editor.surface.querySelectorAll('ul > li').length, 1);
    assertEqual(editor.surface.querySelector('ul')?.nextElementSibling?.tagName, 'P');
    insertSurfaceText(editor, 'normal');
    assertEqual(control.value, '- item\n\nnormal');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'item');

    editor.setValue('- ');
    const onlyItem = editor.surface.querySelector('ul > li');
    placeCaretInBlock(onlyItem);
    pressKey(editor.surface, 'Enter');
    assertEqual(editor.surface.querySelector('ul'), null, 'an empty only item leaves list mode');
    insertSurfaceText(editor, 'plain');
    assertEqual(control.value, 'plain');
}

export function testBlockquoteAndCodeBlockButtonsGenerateTrailingEditableLine(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'quoted text');
    selectText(editor.surface, 'quoted text');
    clickCommand(editor, 'blockquote');
    assertEqual(editor.surface.querySelector('blockquote.wysiwyg-blockquote')?.textContent, 'quoted text');
    assertEqual(control.value, '> quoted text\n\n');
    const quoteTrailing = editor.surface.querySelector('blockquote').nextElementSibling;
    assertTrue(quoteTrailing !== null && quoteTrailing.tagName === 'P',
        'a newline paragraph must follow the generated quote block');
    placeCaretInBlock(quoteTrailing);
    insertSurfaceText(editor, 'after');
    assertEqual(control.value, '> quoted text\n\nafter');

    editor.setValue('const x = 1;');
    selectText(editor.surface, 'const x = 1;');
    clickCommand(editor, 'code-block');
    assertEqual(editor.surface.querySelector('pre.wysiwyg-code-block code')?.textContent, 'const x = 1;');
    assertEqual(control.value, '```\nconst x = 1;\n```\n\n');
    const codeTrailing = editor.surface.querySelector('pre').nextElementSibling;
    assertTrue(codeTrailing !== null && codeTrailing.tagName === 'P',
        'a newline paragraph must follow the generated code block');
    placeCaretInBlock(codeTrailing);
    insertSurfaceText(editor, 'after code');
    assertEqual(control.value, '```\nconst x = 1;\n```\n\nafter code');
}

export function testTextSubstitutionsTurnArrowsAndCreateHorizontalRules(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    placeCaretInBlock(editor.surface.querySelector('p'));
    insertSurfaceText(editor, 'a -> b <- c <-> d');
    assertEqual(editor.surface.textContent, 'a → b ← c ↔ d');
    assertEqual(control.value, 'a → b ← c ↔ d');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    insertSurfaceText(editor, '<');
    insertSurfaceText(editor, '-');
    insertSurfaceText(editor, '>');
    assertEqual(editor.surface.textContent, '↔');
    assertEqual(control.value, '↔');

    editor.setValue('above');
    placeCaretInText(editor.surface, 'above');
    insertSurfaceText(editor, '---');
    assertEqual(editor.surface.querySelectorAll('hr.wysiwyg-hr').length, 1);
    assertEqual(editor.surface.children[0].textContent, 'above');
    assertEqual(editor.surface.children[1].tagName, 'HR');
    assertEqual(control.value, 'above\n\n---\n\n');
    const trailing = editor.surface.children[2];
    assertEqual(trailing.tagName, 'P');
    placeCaretInBlock(trailing);
    insertSurfaceText(editor, 'below');
    assertEqual(control.value, 'above\n\n---\n\nbelow');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    insertSurfaceText(editor, '---');
    assertEqual(editor.surface.querySelectorAll('hr.wysiwyg-hr').length, 1);
    assertEqual(editor.surface.children[0].tagName, 'HR');
    assertEqual(editor.surface.children[1].tagName, 'P');
    assertEqual(control.value, '---\n\n');

    editor.setValue('code');
    selectText(editor.surface, 'code');
    clickCommand(editor, 'code-block');
    insertSurfaceText(editor, '->');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'code->',
        'substitutions must not run inside code blocks');
    assertTrue(control.value.includes('code->'));
    assertFalse(control.value.includes('code→'));
}

export function testMarkdownRenderingIsSafeAgainstHostileInput(fixture) {
    const hostile = '<img src=x onerror="window.__wysiwygHostile = 1"> '
        + '<script>window.__wysiwygHostile = 1</script> '
        + '[bad](javascript:alert(1)) '
        + '[ok](https://example.com/?q="<x>") '
        + '**bold**';
    const view = renderContainer(hostile, fixture);
    assertNoMarkup(view, 'markdown rendering must never inject raw HTML');
    assertEqual(window.__wysiwygHostile, undefined);
    assertEqual(view.querySelectorAll('a').length, 1, 'only the safe masked link becomes an anchor');
    assertEqual(view.querySelector('a')?.getAttribute('href'), 'https://example.com/?q="<x>"');
    assertTrue(view.textContent.includes('<img src=x onerror='), 'raw HTML stays visible as text');
    assertTrue(view.textContent.includes('javascript:alert(1)'));
    assertEqual(view.querySelector('strong')?.textContent, 'bold');
}

export function testEditorRenderingIsSafeAgainstHostileInput(fixture) {
    const hostile = '<img src=x onerror="window.__wysiwygEditorHostile = 1"> '
        + '<script>window.__wysiwygEditorHostile = 1</script> '
        + '[bad](javascript:alert(1)) **bold**';
    const {control, editor} = createAttachedEditor(fixture, 'textarea', hostile);
    assertNoMarkup(editor.surface, 'the editor surface must never inject raw HTML');
    assertEqual(window.__wysiwygEditorHostile, undefined);
    assertEqual(editor.surface.querySelectorAll('a').length, 0);
    assertTrue(editor.surface.textContent.includes('<img src=x onerror='));
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(control.value, hostile);
}

export function testMarkdownHandlesEdgeCases() {
    const empty = renderContainer('   \n\n');
    assertEqual(empty.childNodes.length, 0);

    const crlf = renderContainer('**bold**\r\n\r\n> quote');
    assertEqual(crlf.querySelector('strong')?.textContent, 'bold');
    assertEqual(crlf.querySelector('blockquote')?.textContent, 'quote');

    const unmatched = renderContainer('**bold *italic __under ~~strike ||spoiler `code');
    assertEqual(unmatched.querySelectorAll('strong, em, u, s, span, code').length, 0,
        'unclosed formatting markers stay literal');
    assertTrue(unmatched.textContent.includes('**bold'));
    assertTrue(unmatched.textContent.includes('`code'));

    const intraword = renderContainer('snake_case_name');
    assertEqual(intraword.querySelector('em'), null, 'underscores inside words must stay literal');
    assertEqual(intraword.textContent, 'snake_case_name');

    const spaced = renderContainer('x * not italic * y');
    assertEqual(spaced.querySelector('em'), null);
    assertEqual(spaced.textContent, 'x * not italic * y');

    const nested = renderContainer('**bold *and italic* text**');
    assertEqual(nested.querySelector('strong > em')?.textContent, 'and italic');
    assertEqual(nested.textContent, 'bold and italic text');

    const adjacent = renderContainer('**one**~~two~~||three||');
    assertEqual(adjacent.querySelector('strong')?.textContent, 'one');
    assertEqual(adjacent.querySelector('s')?.textContent, 'two');
    assertEqual(adjacent.querySelector('.wysiwyg-spoiler')?.textContent, 'three');
}

export async function testTaskDescriptionUsesWysiwygEditorAndPreservesAutosave(fixture) {
    const initialDescription = '**Ship** it\n\n```js\nconst x = 1;\n```';
    let detail = taskDetail({description: initialDescription, revision: 1});
    const patches = [];
    const {panel, fetchMock, restore} = await mountPanel(fixture, (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            patches.push(body);
            detail = {...detail, ...body, revision: body.revision + 1};
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const section = panel.element.querySelector('[data-task-section="description"]');
        const editor = section.querySelector('.wysiwyg-editor');
        const description = section.querySelector('textarea[name="description"]');
        const surface = section.querySelector('.wysiwyg-surface');
        assertTrue(editor !== null, 'the description should use the reusable editor');
        assertEqual(section.querySelector('.wysiwyg-preview'), null, 'the description has no preview');
        assertEqual(description.parentElement, editor);
        assertTrue(description.classList.contains('wysiwyg-source'));
        assertEqual(description.value, initialDescription);
        assertEqual(surface.querySelector('strong')?.textContent, 'Ship');
        assertEqual(surface.querySelector('pre code')?.textContent, 'const x = 1;');

        const updated = '> **Quoted** note\n\n- one\n- two';
        inputValue(description, updated);
        assertEqual(surface.querySelector('blockquote strong')?.textContent, 'Quoted');
        assertEqual(surface.querySelectorAll('ul > li').length, 2);
        assertEqual(description.value, updated, 'the editor keeps the raw markdown in the textarea');

        const descriptionForm = section.querySelector('.project-task-description-form');
        await submitForm(descriptionForm);
        await settle();
        assertEqual(patches.length, 1, 'the editor must not break description auto-save submission');
        assertEqual(patches[0].description, updated);
        assertEqual(patches[0].revision, 1);
        assertTrue(fetchMock.calls.length > 0);
    } finally {
        restore();
    }
}

export async function testTaskDescriptionSurfaceEditsSyncRawForSaving(fixture) {
    let detail = taskDetail({description: 'Draft', revision: 1});
    const patches = [];
    const {panel, restore} = await mountPanel(fixture, (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            patches.push(body);
            detail = {...detail, ...body, revision: body.revision + 1};
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const section = panel.element.querySelector('[data-task-section="description"]');
        const description = section.querySelector('textarea[name="description"]');
        const editor = getWysiwygEditor(description);
        assertTrue(editor !== null);
        placeCaretInText(editor.surface, 'Draft');
        insertSurfaceText(editor, ' changed');
        assertEqual(description.value, 'Draft changed');
        await submitForm(section.querySelector('.project-task-description-form'));
        await settle();
        assertEqual(patches.length, 1);
        assertEqual(patches[0].description, 'Draft changed');
    } finally {
        restore();
    }
}

export async function testTaskCommentsRenderMarkdownAndUseEditors(fixture) {
    const markdownBody = '**Bold** and `code`\n\n```\nblock\n```\n\n> quoted';
    let comments = [taskComment({body: markdownBody})];
    const posted = [];
    const patched = [];
    const {panel, restore} = await mountPanel(fixture, (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            if (options.method === 'POST') {
                const body = JSON.parse(options.body).body;
                posted.push(body);
                const created = taskComment({id: 202, authorDisplayName: 'Bob', body});
                comments = [...comments, created];
                return {status: 201, body: created};
            }
            return {status: 200, body: {comments}};
        }
        if (path === '/api/projects/tasks/101/comments/201' && options.method === 'PATCH') {
            const body = JSON.parse(options.body).body;
            patched.push(body);
            comments = [taskComment({
                body,
                updated: '2026-12-06 12:00:00',
                edited: true,
            })];
            return {status: 200, body: comments[0]};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const renderedBody = panel.element.querySelector('.project-task-comment-body');
        assertEqual(renderedBody.querySelector('strong')?.textContent, 'Bold');
        assertEqual(renderedBody.querySelector('code.wysiwyg-inline-code')?.textContent, 'code');
        assertEqual(renderedBody.querySelector('pre code')?.textContent, 'block');
        assertEqual(renderedBody.querySelector('blockquote.wysiwyg-blockquote')?.textContent, 'quoted');

        const form = panel.element.querySelector('.project-task-comment-form');
        const composer = form.querySelector('textarea[name="body"]');
        const composerEditor = form.querySelector('.wysiwyg-editor');
        const composerSurface = form.querySelector('.wysiwyg-surface');
        assertTrue(composerEditor !== null, 'the comment composer should use the reusable editor');
        assertEqual(form.querySelector('.wysiwyg-preview'), null);
        assertEqual(composer.parentElement, composerEditor);
        assertEqual(composerSurface.textContent, '');

        inputValue(composer, '**New** comment');
        assertEqual(composerSurface.querySelector('strong')?.textContent, 'New');
        await submitForm(form);
        await settle();
        assertEqual(posted.length, 1);
        assertEqual(posted[0], '**New** comment');
        assertEqual(composer.value, '', 'the composer clears after adding');
        assertEqual(composerSurface.textContent, '', 'the composer surface clears after adding');
        const items = panel.element.querySelectorAll('.project-task-comment');
        assertEqual(items.length, 2);
        assertEqual(items[1].querySelector('.project-task-comment-body strong')?.textContent, 'New');

        items[0].querySelector('.project-task-comment-edit').click();
        const editForm = panel.element.querySelector('.project-task-comment-edit-form');
        assertTrue(editForm !== null);
        const editEditor = editForm.querySelector('.wysiwyg-editor');
        const editSurface = editForm.querySelector('.wysiwyg-surface');
        const editInput = editForm.querySelector('textarea');
        assertTrue(editEditor !== null, 'comment editing should use the reusable editor');
        assertEqual(editInput.value, markdownBody);
        assertEqual(editSurface.querySelector('strong')?.textContent, 'Bold');
        assertEqual(editSurface.querySelector('blockquote')?.textContent, 'quoted');

        inputValue(editInput, '> edited comment');
        assertEqual(editSurface.querySelector('blockquote')?.textContent, 'edited comment');
        await submitForm(editForm);
        await settle();
        assertEqual(patched.length, 1);
        assertEqual(patched[0], '> edited comment');
        const editedBody = panel.element.querySelector('.project-task-comment-body');
        assertEqual(editedBody.querySelector('blockquote.wysiwyg-blockquote')?.textContent, 'edited comment');
    } finally {
        restore();
    }
}

export async function testTaskPanelRendersDeeplyNestedBlockquotesWithoutBreakingComments(fixture) {
    const deepQuote = '> '.repeat(2600) + 'deep comment';
    const {panel, restore} = await mountPanel(fixture, (url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: [taskComment({body: deepQuote})]}};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail({description: deepQuote})};
        }
        return {status: 204};
    });
    try {
        const description = panel.element.querySelector('textarea[name="description"]');
        assertEqual(description.value, deepQuote);
        const editor = panel.element.querySelector('.project-task-description-field .wysiwyg-editor');
        assertTrue(editor !== null, 'the description editor should attach for deeply nested quotes');
        assertTrue(editor.querySelectorAll('blockquote.wysiwyg-blockquote').length <= 8);
        assertTrue(editor.querySelector('.wysiwyg-surface').textContent.includes('deep comment'));

        const commentBody = panel.element.querySelector('.project-task-comment-body');
        assertTrue(commentBody !== null, 'a deeply nested quote comment must still render');
        assertTrue(commentBody.querySelectorAll('blockquote.wysiwyg-blockquote').length <= 8);
        assertTrue(commentBody.textContent.includes('deep comment'));
        assertFalse(
            panel.element.querySelector('.project-task-comments-status').textContent
                .includes('Could not load comments'),
            'one deeply nested comment must not break the comments section',
        );

        inputValue(description, '> '.repeat(2600) + 'typed');
        assertTrue(editor.querySelector('.wysiwyg-surface').textContent.includes('typed'));
    } finally {
        restore();
    }
}

export function testWysiwygStylesDefineEditorSurfaceToolbarAndMonospaceCode() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.wysiwyg-editor', 'position:relative') !== undefined,
        'the editor wrapper should anchor the toolbar');
    assertTrue(findRule(rules, '.wysiwyg-source', 'position:absolute') !== undefined,
        'the original control should be hidden while keeping form value semantics');
    assertTrue(findRule(rules, '.wysiwyg-surface', 'min-height:') !== undefined,
        'the unified edit field should style the editable surface');
    assertTrue(findRule(rules, '.wysiwyg-toolbar', 'position:absolute') !== undefined,
        'the toolbar should sit on top of the edit field');
    assertTrue(findRule(rules, '.wysiwyg-toolbar', 'justify-content:flex-end') !== undefined,
        'the toolbar should align buttons to the right edge');
    assertTrue(findRule(rules, '.wysiwyg-hr') !== undefined,
        'horizontal rules should be styled');
    const codeRule = findRule(rules, '.wysiwyg-code-block', 'font-family:');
    assertTrue(codeRule !== undefined && codeRule.text.includes('monospace'),
        'code blocks should use a monospace font');
    assertTrue(findRule(rules, '.wysiwyg-spoiler', 'background:') !== undefined,
        'spoilers should be visually masked until revealed');
}
