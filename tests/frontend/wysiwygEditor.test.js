import {assertEqual, assertFalse, assertThrows, assertTrue, settle} from './assert.js';
import {assertInertAttributes, assertNoMarkup, mockFetch, submitForm, useFetch} from './mocks.js';
import {setFieldErrors} from '../../public/js/forms.js';
import {
    attachWysiwygEditor,
    createWysiwygEditor,
    getWysiwygEditor,
    renderMarkdown,
} from '../../public/js/wysiwygEditor.js';
import {createTaskPanel} from '../../public/js/projects/taskPanel.js';
import {taskComment, taskDetail, taskProject} from './fixtures/taskFixtures.js';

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

function placeCaretAtOffset(root, needle, offsetWithinNeedle, occurrence = 0) {
    focusEditable(root);
    const {node, index} = findTextNode(root, needle, occurrence);
    const range = document.createRange();
    range.setStart(node, index + offsetWithinNeedle);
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

function typeCharacters(editor, text) {
    for (const character of text) {
        insertSurfaceText(editor, character);
    }
}

function selectAcross(root, startNeedle, endNeedle) {
    focusEditable(root);
    const start = findTextNode(root, startNeedle);
    const end = findTextNode(root, endNeedle);
    const range = document.createRange();
    range.setStart(start.node, start.index);
    range.setEnd(end.node, end.index + endNeedle.length);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
    return range;
}

function selectRangeAcross(root, startNeedle, startOffset, endNeedle, endOffset) {
    focusEditable(root);
    const start = findTextNode(root, startNeedle);
    const end = findTextNode(root, endNeedle);
    const range = document.createRange();
    range.setStart(start.node, start.index + startOffset);
    range.setEnd(end.node, end.index + endOffset);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
    return range;
}

function selectTextOffsets(root, needle, startOffset, endOffset) {
    focusEditable(root);
    const {node, index} = findTextNode(root, needle);
    const range = document.createRange();
    range.setStart(node, index + startOffset);
    range.setEnd(node, index + endOffset);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
    return range;
}

function pasteIntoEditor(editor, text) {
    editor.surface.focus();
    const event = new Event('paste', {bubbles: true, cancelable: true});
    Object.defineProperty(event, 'clipboardData', {
        value: {
            getData: (type) => (type === 'text/plain' ? text : ''),
        },
    });
    editor.surface.dispatchEvent(event);
    return event;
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

async function mountPreservedDescriptionPanel(fixture, initialDescription) {
    let detail = taskDetail({description: initialDescription});
    const {panel, restore} = await mountPanel(fixture, (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            detail = taskDetail({
                description: detail.description,
                projects: [
                    ...detail.projects,
                    taskProject({
                        projectId: 2,
                        projectName: 'Beta',
                        slug: 'beta',
                        projectIdValue: 'BET-101',
                        stateId: 21,
                        stateName: 'TODO',
                        stateKind: 'todo',
                        position: 2,
                        states: [{id: 21, name: 'TODO', kind: 'todo', position: 2}],
                    }),
                ],
            });
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    return {panel, restore};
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

export function testToolbarSitsAboveTheEditFieldAlignedRight(fixture) {
    const {editor} = createAttachedEditor(fixture, 'textarea', 'text');
    const toolbar = editor.toolbar;
    assertEqual(toolbar.parentElement, editor.element);
    assertFalse(toolbar.contains(editor.surface), 'the toolbar must not be inside the editable surface');
    assertTrue(editor.surface.parentElement === editor.element);
    const toolbarRect = toolbar.getBoundingClientRect();
    const surfaceRect = editor.surface.getBoundingClientRect();
    const wrapperRect = editor.element.getBoundingClientRect();
    assertTrue(toolbarRect.height > 0 && surfaceRect.height > 0, 'the toolbar and surface should be laid out');
    assertTrue(toolbarRect.bottom <= surfaceRect.top + 0.5,
        `the toolbar must sit outside/above the edit field (toolbar bottom ${toolbarRect.bottom}, surface top ${surfaceRect.top})`);
    assertTrue(Math.abs(toolbarRect.right - surfaceRect.right) <= 1,
        'the toolbar right edge should align with the edit field right edge');
    assertTrue(Math.abs(wrapperRect.height - surfaceRect.height) <= 1,
        'the overlaid toolbar must not add flow height around the edit field');
    const rules = collectRules(findMainStylesheet());
    const editorRule = findRule(rules, '.wysiwyg-editor', 'position:relative');
    assertTrue(editorRule !== undefined, 'the editor wrapper should anchor the overlay toolbar');
    const toolbarRule = findRule(rules, '.wysiwyg-toolbar', 'position:absolute');
    assertTrue(toolbarRule !== undefined, 'the toolbar should be overlaid out of normal flow');
    assertTrue(toolbarRule.text.includes('justify-content:flex-end'),
        'toolbar buttons should align to the right edge');
    assertTrue(toolbarRule.text.includes('translatey(-100%)'),
        'the toolbar should sit above the edit field without displacing it');
    assertTrue(findRule(rules, '.wysiwyg-toolbar-button') !== undefined,
        'toolbar buttons should have dedicated styling');
    assertTrue(findRule(rules, '.wysiwyg-surface') !== undefined,
        'the unified edit field should have dedicated styling');
    assertTrue(findRule(rules, '.wysiwyg-preview') === undefined,
        'preview styles should be removed');
}

export function testToolbarButtonsAreExcludedFromTabOrder(fixture) {
    const before = document.createElement('button');
    before.type = 'button';
    before.textContent = 'Before editor';
    fixture.append(before);
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello');
    const after = document.createElement('button');
    after.type = 'button';
    after.textContent = 'After editor';
    fixture.append(after);

    const toolbarButtons = [...editor.toolbar.querySelectorAll('button')];
    assertTrue(toolbarButtons.length > 0, 'the editor toolbar should render buttons');
    assertEqual(editor.toolbar.getAttribute('role'), 'toolbar');
    assertEqual(editor.toolbar.getAttribute('aria-label'), 'Formatting');
    for (const button of toolbarButtons) {
        assertEqual(button.getAttribute('tabindex'), '-1',
            'toolbar buttons must not join the sequential Tab order');
        assertEqual(button.tabIndex, -1);
        assertEqual(button.type, 'button');
        assertTrue((button.getAttribute('aria-label') ?? '') !== '',
            'toolbar buttons should keep their accessible names');
        assertEqual(button.getAttribute('aria-pressed'), 'false');
    }

    assertEqual(before.tabIndex, 0);
    assertEqual(after.tabIndex, 0);
    assertEqual(control.tabIndex, -1, 'the hidden source control stays out of the Tab order');
    assertEqual(editor.surface.getAttribute('tabindex'), null,
        'the edit surface should keep its native sequential focusability');
    editor.focus();
    assertEqual(document.activeElement, editor.surface,
        'the visible edit surface should remain focusable');
    const tabbable = [...fixture.querySelectorAll(
        'button, input, textarea, select, a[href], [contenteditable], [tabindex]',
    )].filter((element) => {
        const explicitTabIndex = element.getAttribute('tabindex');
        if (explicitTabIndex !== null) {
            return Number.parseInt(explicitTabIndex, 10) >= 0;
        }
        if (element.disabled || element.getAttribute('aria-hidden') === 'true') {
            return false;
        }
        return element.tabIndex >= 0 || element.isContentEditable;
    });
    assertEqual(tabbable.length, 3, 'only the surrounding controls and edit surface should be tabbable');
    assertTrue(tabbable[0] === before, 'Tab should reach the control before the editor first');
    assertTrue(tabbable[1] === editor.surface, 'Tab should reach the edit surface after the previous control');
    assertTrue(tabbable[2] === after, 'Tab should skip every toolbar button and reach the next control');
    for (const button of toolbarButtons) {
        assertFalse(tabbable.includes(button), 'no toolbar button should be in the Tab sequence');
    }

    selectText(editor.surface, 'hello');
    const boldButton = editor.element.querySelector('[data-wysiwyg-command="bold"]');
    const mousedown = new MouseEvent('mousedown', {bubbles: true, cancelable: true});
    boldButton.dispatchEvent(mousedown);
    assertTrue(mousedown.defaultPrevented, 'mouse presses on toolbar buttons must keep focus on the editor');
    boldButton.click();
    assertEqual(control.value, '**hello**', 'toolbar buttons must remain clickable');
}

export function testToolbarOverlayDoesNotDisplaceFieldLabel(fixture) {
    const field = document.createElement('div');
    field.className = 'field';
    const label = document.createElement('label');
    label.className = 'field-label';
    label.setAttribute('for', 'field-flow-test');
    label.textContent = 'Field title';
    const control = document.createElement('textarea');
    control.id = 'field-flow-test';
    control.value = 'text';
    const errorElement = document.createElement('p');
    errorElement.className = 'field-error';
    errorElement.hidden = true;
    field.append(label, control, errorElement);
    fixture.append(field);
    const before = label.getBoundingClientRect();
    const editor = attachWysiwygEditor(control);
    const after = label.getBoundingClientRect();
    assertTrue(Math.abs(before.top - after.top) <= 0.5 && Math.abs(before.height - after.height) <= 0.5,
        'attaching the editor must not displace the field label/title');
    const surfaceRect = editor.surface.getBoundingClientRect();
    const wrapperRect = editor.element.getBoundingClientRect();
    assertTrue(Math.abs(wrapperRect.height - surfaceRect.height) <= 1,
        'the overlay toolbar must not add height to normal element flow');
    assertTrue(editor.toolbar.getBoundingClientRect().bottom <= surfaceRect.top + 0.5,
        'the overlaid toolbar must remain outside the edit field');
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

export function testTypingMarkdownTokensFormatsLiveWhenClosingTokenIsEntered(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const cases = [
        ['**bold**', 'strong', 'bold'],
        ['*italic*', 'em', 'italic'],
        ['_italic_', 'em', 'italic'],
        ['__under__', 'u', 'under'],
        ['~~strike~~', 's', 'strike'],
        ['||spoiler||', '.wysiwyg-spoiler', 'spoiler'],
        ['`code`', 'code.wysiwyg-inline-code', 'code'],
    ];
    for (const [markdown, selector, visible] of cases) {
        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, markdown);
        assertTrue(editor.surface.querySelector(selector) !== null,
            `typing ${markdown} should format the entered text live`);
        assertEqual(editor.surface.querySelector(selector)?.textContent, visible);
        assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), visible,
            `typing ${markdown} should hide its tokens`);
        assertEqual(control.value, markdown, `typing ${markdown} should preserve raw markdown`);
    }

    editor.setValue('');
    editor.surface.textContent = '**direct**';
    editor.surface.dispatchEvent(new Event('input', {bubbles: true}));
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'direct');
    assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), 'direct');
    assertEqual(control.value, '**direct**');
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

export function testActiveFormattingButtonHighlightsAndEscapeDisablesIt(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '**bold** _italic_');
    const boldButton = editor.element.querySelector('[data-wysiwyg-command="bold"]');
    const italicButton = editor.element.querySelector('[data-wysiwyg-command="italic"]');
    assertEqual(boldButton.getAttribute('aria-pressed'), 'false');
    selectText(editor.surface, 'bold');
    assertEqual(boldButton.getAttribute('aria-pressed'), 'true',
        'the bold button should be highlighted when bold formatting is active');
    assertTrue(boldButton.classList.contains('wysiwyg-toolbar-button--active'));
    assertEqual(italicButton.getAttribute('aria-pressed'), 'false');
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, '**bold** _italic_',
        'Escape must preserve existing formatting marks in the raw value');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold',
        'Escape must keep the existing formatted text as-is');
    assertEqual(window.getSelection().toString(), 'bold',
        'Escape must preserve the current selection');
    assertEqual(boldButton.getAttribute('aria-pressed'), 'false');
    assertFalse(boldButton.classList.contains('wysiwyg-toolbar-button--active'));
    typeCharacters(editor, 'new');
    assertEqual(control.value, 'new _italic_',
        'new input after Escape must replace the selection with unformatted text');
    assertEqual(editor.surface.querySelector('strong'), null);

    editor.setValue('**bold** _italic_');
    placeCaretInText(editor.surface, 'italic');
    assertEqual(italicButton.getAttribute('aria-pressed'), 'true',
        'the italic button should highlight for a caret inside italic text');
    const italicRange = window.getSelection().getRangeAt(0);
    const italicContainer = italicRange.startContainer;
    const italicOffset = italicRange.startOffset;
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, '**bold** _italic_',
        'Escape at a collapsed caret must preserve existing formatting');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'italic');
    assertEqual(italicButton.getAttribute('aria-pressed'), 'false');
    assertEqual(window.getSelection().getRangeAt(0).startContainer, italicContainer,
        'Escape at a collapsed caret must not move the caret away');
    assertEqual(window.getSelection().getRangeAt(0).startOffset, italicOffset);
    typeCharacters(editor, 'yz');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'italic',
        'new input after Escape must not extend the existing italic span');
    assertEqual(control.value, '**bold** _italic_yz');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    clickCommand(editor, 'bold');
    assertEqual(boldButton.getAttribute('aria-pressed'), 'true',
        'toggling bold at a collapsed caret should highlight the active formatting');
    pressKey(editor.surface, 'Escape');
    assertEqual(boldButton.getAttribute('aria-pressed'), 'false');
    insertSurfaceText(editor, 'plain');
    assertEqual(control.value, 'plain');
    assertEqual(editor.surface.querySelector('strong')?.textContent.replaceAll('\u200b', ''), '');
}

export function testEscapeDisablesActiveHeadingFormattingWithoutRemovingIt(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '# Title');
    const headingButton = editor.element.querySelector('[data-wysiwyg-command="heading"]');
    placeCaretInText(editor.surface, 'Title');
    assertEqual(headingButton.getAttribute('aria-pressed'), 'true');
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, '# Title', 'Escape must preserve the existing heading markdown');
    assertEqual(editor.surface.querySelector('.wysiwyg-heading')?.textContent, 'Title');
    assertEqual(headingButton.getAttribute('aria-pressed'), 'false');
    insertSurfaceText(editor, 'plain');
    assertEqual(editor.surface.querySelector('.wysiwyg-heading')?.textContent, 'Title',
        'new input after Escape must be outside the heading');
    assertEqual(control.value, '# Title\n\nplain');
}

export function testEnterCreatesPlaceholdersAndKeepsTypingInNewBlocks(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello');
    placeCaretInText(editor.surface, 'hello');
    const heightBefore = editor.surface.getBoundingClientRect().height;
    pressKey(editor.surface, 'Enter');
    const paragraphs = editor.surface.querySelectorAll('p');
    assertEqual(paragraphs.length, 2);
    assertTrue(paragraphs[1].querySelector('br[data-wysiwyg-placeholder]') !== null,
        'Enter at the end of a paragraph must add a placeholder break to the new block');
    assertTrue(editor.surface.getBoundingClientRect().height > heightBefore,
        'the new empty paragraph must expand the editor height');
    typeCharacters(editor, 'world');
    assertEqual(control.value, 'hello\n\nworld',
        'typing after Enter must stay in the new paragraph');
    assertEqual(editor.surface.querySelectorAll('p')[0].textContent, 'hello');
    assertEqual(editor.surface.querySelectorAll('p')[1].textContent, 'world');

    editor.setValue('hello');
    placeCaretInText(editor.surface, 'hello', 'start');
    pressKey(editor.surface, 'Enter');
    assertTrue(editor.surface.querySelector('p br[data-wysiwyg-placeholder]') !== null,
        'Enter at the start of a paragraph must create an empty placeholder paragraph');
    typeCharacters(editor, 'x');
    assertEqual(control.value, 'x\n\nhello');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'), 'x|hello');

    const followingCases = [
        ['a\n\nb', 'a', 'a\n\nx\n\nb'],
        ['a\n\n- one', 'a', 'a\n\nx\n\n- one'],
        ['# Head\n\nb', 'Head', '# Head\n\nx\n\nb'],
        ['# Head', 'Head', '# Head\n\nx'],
        ['> quote', 'quote', '> quote\n>\n> x\n\n'],
    ];
    for (const [value, needle, expected] of followingCases) {
        editor.setValue(value);
        placeCaretInText(editor.surface, needle);
        pressKey(editor.surface, 'Enter');
        typeCharacters(editor, 'x');
        assertEqual(control.value, expected,
            `Enter after ${JSON.stringify(value)} must keep typing in the new block`);
    }
    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'x');
    assertEqual(editor.surface.querySelectorAll('blockquote p').length, 2,
        'Enter at the end of a quote line must add a paragraph inside the quote');
    assertEqual(editor.surface.querySelector('blockquote p:last-child')?.textContent, 'x');

    editor.setValue('---');
    const trailing = editor.surface.querySelector('hr')?.nextElementSibling;
    assertTrue(trailing !== null && trailing.tagName === 'P');
    placeCaretInBlock(trailing);
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '---\n\n\n\nx',
        'Enter in a trailing paragraph after a rule must add a blank paragraph without prepending earlier content');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'), '|x');

    editor.setValue('- parent\n  - child');
    placeCaretInText(editor.surface, 'parent');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'a');
    assertEqual(control.value, '- parent\n  - child\n- a',
        'Enter at the end of a nested-list parent must keep the nested list on the parent');
    assertEqual(editor.surface.querySelector('ul > li ul > li')?.textContent, 'child');
    assertEqual([...editor.surface.querySelector('ul').children].map((li) => li.firstChild?.textContent).join('|'),
        'parent|a');

    editor.setValue('**bold** rest');
    placeCaretInText(editor.surface, 'bold', 'start');
    pressKey(editor.surface, 'Enter');
    assertTrue(editor.surface.querySelector('p br[data-wysiwyg-placeholder]') !== null,
        'Enter at the start of a formatted block must create an empty placeholder paragraph before it');
    typeCharacters(editor, 'x');
    assertEqual(control.value, 'x\n\n**bold** rest');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

    editor.setValue('a\n\n> quote');
    placeCaretInText(editor.surface, 'quote');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'x');
    assertEqual(control.value, 'a\n\n> quote\n>\n> x\n\n',
        'Enter at the end of a quote line must keep typing inside the quote');
    assertEqual(editor.surface.querySelector('blockquote p:last-child')?.textContent, 'x');

    editor.setValue('ab');
    placeCaretInText(editor.surface, 'ab');
    const abText = editor.surface.querySelector('p').firstChild;
    const abRange = document.createRange();
    abRange.selectNodeContents(abText);
    const abSelection = window.getSelection();
    abSelection.removeAllRanges();
    abSelection.addRange(abRange);
    editor.surface.focus();
    document.execCommand('delete');
    assertEqual(control.value, '', 'deleting all paragraph text must leave an empty raw value');
    typeCharacters(editor, 'xyz');
    assertEqual(control.value, 'xyz',
        'typing into a paragraph emptied by Backspace must not add a leading newline');

    editor.setValue('');
    editor.surface.replaceChildren(document.createTextNode('x'));
    const strayRange = document.createRange();
    strayRange.setStart(editor.surface, 0);
    strayRange.collapse(true);
    const straySelection = window.getSelection();
    straySelection.removeAllRanges();
    straySelection.addRange(strayRange);
    editor.surface.focus();
    editor.surface.dispatchEvent(new InputEvent('input', {
        bubbles: true,
        inputType: 'insertText',
        data: 'x',
    }));
    typeCharacters(editor, 'yz');
    assertEqual(control.value, 'xyz',
        'wrapping stray text must keep typing after the inserted character');
    assertEqual(editor.surface.querySelector('p')?.textContent, 'xyz');

    editor.setValue('');
    editor.surface.focus();
    editor.surface.innerHTML = '';
    const emptyRange = document.createRange();
    emptyRange.setStart(editor.surface, 0);
    emptyRange.collapse(true);
    const emptySelection = window.getSelection();
    emptySelection.removeAllRanges();
    emptySelection.addRange(emptyRange);
    editor.surface.dispatchEvent(new InputEvent('input', {
        bubbles: true,
        inputType: 'deleteContentBackward',
    }));
    assertTrue(editor.surface.querySelector('p') !== null,
        'an empty surface must get an editable paragraph after Backspace');
    typeCharacters(editor, 'xyz');
    assertEqual(control.value, 'xyz',
        'typing after deleting the last content must preserve character order');
    assertEqual(editor.surface.querySelector('p')?.textContent, 'xyz');
}

export function testEnterAfterInlineFormattingPrunesEmptyWrappers(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const cases = [
        ['**bold**', 'bold', 'strong'],
        ['*italic*', 'italic', 'em'],
        ['__under__', 'under', 'u'],
        ['~~strike~~', 'strike', 's'],
        ['||spoiler||', 'spoiler', '.wysiwyg-spoiler'],
        ['`code`', 'code', 'code.wysiwyg-inline-code'],
        ['[link](https://example.com)', 'link', 'a'],
        ['***both***', 'both', 'strong'],
    ];
    for (const [markdown, visible, selector] of cases) {
        editor.setValue(markdown);
        placeCaretInText(editor.surface, visible);
        const heightBefore = editor.surface.getBoundingClientRect().height;
        pressKey(editor.surface, 'Enter');
        const paragraphs = editor.surface.querySelectorAll('p');
        assertEqual(paragraphs.length, 2,
            `Enter at the end of ${markdown} must create a second paragraph`);
        assertTrue(paragraphs[1].querySelector('br[data-wysiwyg-placeholder]') !== null,
            `Enter after ${markdown} must give the new paragraph a placeholder break`);
        assertTrue(editor.surface.getBoundingClientRect().height > heightBefore,
            `Enter after ${markdown} must expand the editor height`);
        assertEqual(paragraphs[1].querySelector(selector), null,
            `Enter after ${markdown} must not leave an empty inline wrapper in the new paragraph`);
        typeCharacters(editor, 'x');
        assertEqual(control.value, `${markdown}\n\nx`,
            `typing after Enter at the end of ${markdown} must stay in the new plain paragraph`);
        assertEqual(editor.surface.querySelectorAll('p')[1]?.textContent, 'x');
    }

    editor.setValue('# **bold**');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '# **bold**\n\nx');
    assertEqual(editor.surface.querySelectorAll('p')[1]?.querySelector('strong'), null);

    editor.setValue('> **bold**');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Enter');
    assertTrue(editor.surface.querySelector('blockquote p:last-child br[data-wysiwyg-placeholder]') !== null,
        'Enter at the end of formatted quote text must add a placeholder inside the quote');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '> **bold**\n>\n> x\n\n');
    assertEqual(editor.surface.querySelector('blockquote p:last-child')?.textContent, 'x');
    assertEqual(editor.surface.querySelector('blockquote p:last-child strong'), null);

    editor.setValue('- **bold**');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Enter');
    const listItems = editor.surface.querySelectorAll('ul > li');
    assertEqual(listItems.length, 2);
    assertTrue(listItems[1].querySelector('br[data-wysiwyg-placeholder]') !== null,
        'Enter at the end of formatted list text must give the new item a placeholder break');
    assertEqual(listItems[1].querySelector('strong'), null,
        'Enter after formatted list text must not leave an empty wrapper in the new item');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '- **bold**\n- x');

    editor.setValue('- parent\n  - **bold**');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '- parent\n  - **bold**\n  - x');
    assertEqual(editor.surface.querySelector('ul ul li:last-child strong'), null);
}

export function testLiveFormattingClosingTokenCaretAndEscapeBoundary(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const cases = [
        ['**bold**', 'strong', 'bold', 'bold'],
        ['*italic*', 'em', 'italic', 'italic'],
        ['_italic_', 'em', 'italic', 'italic'],
        ['__under__', 'u', 'under', 'underline'],
        ['~~strike~~', 's', 'strike', 'strikethrough'],
        ['||spoiler||', '.wysiwyg-spoiler', 'spoiler', 'spoiler'],
        ['`code`', 'code.wysiwyg-inline-code', 'code', 'inline-code'],
    ];
    for (const [markdown, selector, visible, command] of cases) {
        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, markdown);
        assertEqual(control.value, markdown);
        assertEqual(editor.surface.querySelector(selector)?.textContent, visible);
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `typing ${markdown} must leave the caret in a visible trailing text node`);
        const button = editor.element.querySelector(`[data-wysiwyg-command="${command}"]`);
        assertEqual(button.getAttribute('aria-pressed'), 'true',
            `typing ${markdown} must keep the matching active formatting button highlighted`);
        typeCharacters(editor, ' text');
        assertEqual(control.value, `${markdown} text`,
            `plain text after ${markdown} must stay outside the formatting`);
        assertEqual(editor.surface.querySelector(selector)?.textContent, visible);
        assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), `${visible} text`);
    }

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    typeCharacters(editor, '**bold**');
    const boldButton = editor.element.querySelector('[data-wysiwyg-command="bold"]');
    assertEqual(boldButton.getAttribute('aria-pressed'), 'true');
    const beforeRange = window.getSelection().getRangeAt(0);
    const beforeContainer = beforeRange.startContainer;
    const beforeOffset = beforeRange.startOffset;
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, '**bold**');
    assertEqual(boldButton.getAttribute('aria-pressed'), 'false');
    const afterRange = window.getSelection().getRangeAt(0);
    assertEqual(afterRange.startContainer, beforeContainer,
        'Escape immediately after a closing token must keep the caret position');
    assertEqual(afterRange.startOffset, beforeOffset);
    typeCharacters(editor, ' text');
    assertEqual(control.value, '**bold** text');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), 'bold text');

    editor.setValue('hello world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '**big**');
    const boundaryRange = window.getSelection().getRangeAt(0);
    assertTrue(boundaryRange.startContainer.nodeType === Node.TEXT_NODE
        && boundaryRange.startContainer.nodeValue === '\u200b',
        'closing live markdown before existing text must leave a sentinel-only caret node');
    assertEqual(control.value, 'hello **big**world');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'big');
    typeCharacters(editor, 'tail');
    assertEqual(control.value, 'hello **big**tailworld',
        'typing after closing live markdown before existing text must stay outside the format');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'big');
    assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), 'hello bigtailworld');

    editor.setValue('hello world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '**big** ');
    assertEqual(control.value, 'hello **big** world');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'big');

    editor.setValue('hello world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '**big**');
    pressKey(editor.surface, 'Escape');
    typeCharacters(editor, ' tail');
    assertEqual(control.value, 'hello **big** tailworld',
        'Escape then typing before existing text must stay plain and outside the format');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'big');

    for (const [initial, expected, remainingSelector] of [
        ['hello **world**', 'hello **big**tail**world**', 'strong'],
        ['hello *world*', 'hello **big**tail*world*', 'em'],
    ]) {
        editor.setValue(initial);
        placeCaretInText(editor.surface, 'world', 'start');
        typeCharacters(editor, '**big**');
        const existingBoundary = window.getSelection().getRangeAt(0);
        assertTrue(existingBoundary.startContainer.nodeType === Node.TEXT_NODE
            && existingBoundary.startContainer.nodeValue === '\u200b',
            `closing live markdown before existing ${remainingSelector} must leave a sentinel-only caret node`);
        assertTrue([...editor.surface.querySelectorAll(remainingSelector)]
            .some((element) => element.textContent === 'world'));
        typeCharacters(editor, 'tail');
        assertEqual(control.value, expected,
            `typing after closing live markdown before existing ${remainingSelector} must stay outside it`);
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'big');
        assertTrue([...editor.surface.querySelectorAll(remainingSelector)]
            .some((element) => element.textContent === 'world'));
    }
}

export function testBackspaceAfterLiveMarkdownDeletesVisibleCharacter(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const cases = [
        ['**bold**', 'strong', 'bold', 'bol', '**bol**'],
        ['*italic*', 'em', 'italic', 'itali', '*itali*'],
        ['__under__', 'u', 'under', 'unde', '__unde__'],
        ['~~strike~~', 's', 'strike', 'strik', '~~strik~~'],
        ['||spoiler||', '.wysiwyg-spoiler', 'spoiler', 'spoile', '||spoile||'],
        ['`code`', 'code.wysiwyg-inline-code', 'code', 'cod', '`cod`'],
    ];
    for (const [markdown, selector, visible, shortened, shortenedMarkdown] of cases) {
        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, markdown);
        const sentinelRange = window.getSelection().getRangeAt(0);
        assertTrue(sentinelRange.startContainer.nodeType === Node.TEXT_NODE
            && sentinelRange.startContainer.nodeValue.includes('\u200b'),
            `typing ${markdown} must leave a trailing caret sentinel`);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, shortenedMarkdown,
            `Backspace after ${markdown} must delete the last visible character`);
        assertEqual(editor.surface.querySelector(selector)?.textContent, shortened);
        const afterRange = window.getSelection().getRangeAt(0);
        assertTrue(afterRange.startContainer.nodeType === Node.TEXT_NODE
            && afterRange.startContainer.nodeValue.includes('\u200b'),
            'Backspace after live markdown must keep the caret at the formatting boundary');
        typeCharacters(editor, 'Y');
        assertEqual(control.value, `${shortenedMarkdown}Y`,
            `typing after Backspace on ${markdown} must stay outside the formatting`);
        assertEqual(editor.surface.querySelector(selector)?.textContent, shortened);
    }

    editor.setValue('hello world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '**big**');
    for (let index = 0; index < 3; index++) {
        pressKey(editor.surface, 'Backspace');
    }
    assertEqual(control.value, 'hello world');
    assertEqual(editor.surface.querySelector('strong'), null);
    assertEqual(editor.surface.textContent, 'hello world',
        'deleting the last bold character must remove the boundary sentinel');
    const afterDeletionRange = window.getSelection().getRangeAt(0);
    assertEqual(afterDeletionRange.startContainer.nodeValue, 'hello ');
    assertEqual(afterDeletionRange.startOffset, 6);
    editor.surface.focus();
    document.execCommand('delete');
    assertEqual(control.value, 'helloworld',
        'Backspace after the sentinel is gone must delete the visible space');
    assertTrue(editor.surface.querySelector('p') !== null);

    editor.setValue('hello world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '**big**');
    pressKey(editor.surface, 'ArrowLeft', {shiftKey: true});
    assertEqual(window.getSelection().toString(), 'g',
        'Shift+ArrowLeft at the live boundary must select visible text, not the sentinel');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'hello **biX**world');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    typeCharacters(editor, '**bold**');
    pressKey(editor.surface, 'Backspace');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '**bo**');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bo');
}

export function testListTypeTogglePreservesCaretSelectionAndToolbarState(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- one\n- two');
    const ordered = editor.element.querySelector('[data-wysiwyg-command="ordered-list"]');
    const bullet = editor.element.querySelector('[data-wysiwyg-command="bullet-list"]');
    placeCaretInText(editor.surface, 'one');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '1. one\n2. two');
    assertEqual(ordered.getAttribute('aria-pressed'), 'true');
    assertEqual(bullet.getAttribute('aria-pressed'), 'false');
    assertEqual(window.getSelection().anchorNode?.nodeValue, 'one');
    assertEqual(window.getSelection().anchorOffset, 3);
    typeCharacters(editor, 'a');
    assertEqual(control.value, '1. onea\n2. two',
        'typing after switching list type must continue at the preserved caret');
    clickCommand(editor, 'bullet-list');
    assertEqual(control.value, '- onea\n- two');
    assertEqual(bullet.getAttribute('aria-pressed'), 'true');
    assertEqual(ordered.getAttribute('aria-pressed'), 'false');
    assertEqual(window.getSelection().anchorNode?.nodeValue, 'onea');
    assertEqual(window.getSelection().anchorOffset, 4);
    assertEqual(editor.surface.querySelectorAll('ul, ol').length, 1);
    typeCharacters(editor, 'b');
    assertEqual(control.value, '- oneab\n- two');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '1. oneab\n2. two');
    assertEqual(editor.surface.querySelectorAll('ul, ol').length, 1,
        'consecutive list toggles must not append extra lists');

    editor.setValue('- one\n- two');
    selectAcross(editor.surface, 'ne', 'tw');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '1. one\n2. two');
    assertEqual(window.getSelection().toString(), 'ne\ntw',
        'switching list type must preserve a range selection');
    clickCommand(editor, 'bullet-list');
    assertEqual(control.value, '- one\n- two');
    assertEqual(window.getSelection().toString(), 'ne\ntw');

    editor.setValue('- ');
    const item = editor.surface.querySelector('li');
    placeCaretInBlock(item);
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '1. ');
    assertEqual(editor.surface.querySelectorAll('ol').length, 1);
    assertEqual(window.getSelection().anchorNode, editor.surface.querySelector('li'));
    clickCommand(editor, 'bullet-list');
    assertEqual(control.value, '- ');
    assertEqual(editor.surface.querySelectorAll('ul, ol').length, 1);
    assertEqual(window.getSelection().anchorNode, editor.surface.querySelector('li'));
    assertEqual(bullet.getAttribute('aria-pressed'), 'true');
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, '- ', 'Escape on an empty list must keep the raw value unchanged');
    assertEqual(editor.serialize(), '- ',
        'Escape on an empty list must not persist a phantom empty paragraph');
    assertEqual(editor.surface.querySelectorAll('p').length, 0);
    const escapeRange = window.getSelection().getRangeAt(0);
    assertTrue(escapeRange.collapsed && escapeRange.getClientRects().length > 0,
        'Escape on an empty list must leave a visible caret');
    assertEqual(window.getSelection().anchorNode?.parentElement?.closest('li')?.tagName, 'LI');
    assertEqual(bullet.getAttribute('aria-pressed'), 'false');
}

export function testEscapePreservesInlineCaretAndCreatesFreshPlainParagraph(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello **bold** world');
    const boldButton = editor.element.querySelector('[data-wysiwyg-command="bold"]');
    const textNode = [...editor.surface.querySelector('strong').childNodes][0];
    const range = document.createRange();
    range.setStart(textNode, 2);
    range.collapse(true);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    editor.surface.focus();
    assertEqual(boldButton.getAttribute('aria-pressed'), 'true');
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, 'hello **bold** world');
    assertEqual(window.getSelection().getRangeAt(0).startContainer, textNode,
        'Escape in the middle of bold text must keep the caret in place');
    assertEqual(window.getSelection().getRangeAt(0).startOffset, 2);
    assertEqual(boldButton.getAttribute('aria-pressed'), 'false');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'hello **bo**X**ld** world',
        'typing after Escape in the middle of bold must insert plain text at the caret');
    assertEqual(editor.surface.querySelectorAll('strong').length, 2);
    assertEqual([...editor.surface.querySelectorAll('strong')].map((strong) => strong.textContent).join('|'),
        'bo|ld');

    editor.setValue('hello **bold** world');
    placeCaretAtOffset(editor.surface, 'bold', 2);
    pressKey(editor.surface, 'Escape');
    const beforeInput = new InputEvent('beforeinput', {
        bubbles: true,
        cancelable: true,
        inputType: 'insertText',
        data: 'Z',
    });
    editor.surface.dispatchEvent(beforeInput);
    assertTrue(beforeInput.defaultPrevented,
        'beforeinput after Escape must intercept typing inside an inline format');
    assertEqual(control.value, 'hello **bo**Z**ld** world',
        'beforeinput after Escape must insert plain text at the preserved caret');

    editor.setValue('**bold**');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Escape');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '**bold**\n\nx',
        'Escape then Enter at the end of bold must keep new input plain');
    assertEqual(editor.surface.querySelectorAll('p')[1]?.querySelector('strong'), null);

    editor.setValue('**bold**');
    placeCaretAtOffset(editor.surface, 'bold', 2);
    pressKey(editor.surface, 'Escape');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '**bo**\n\nx**ld**',
        'Escape then Enter in the middle of bold must keep new input plain before the split remainder');
    const splitParagraphs = editor.surface.querySelectorAll('p');
    assertEqual(splitParagraphs[0].querySelector('strong')?.textContent, 'bo');
    assertEqual(splitParagraphs[1].querySelector('strong')?.textContent, 'ld');
    assertEqual(splitParagraphs[1].firstChild?.nodeValue, 'x');

    editor.setValue('**bold**');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Enter');
    pressKey(editor.surface, 'Escape');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '**bold**\n\nx');
    assertEqual(editor.surface.querySelectorAll('p')[1]?.querySelector('strong'), null);

    editor.setValue('**bold**\n\n*italic*');
    selectAcross(editor.surface, 'bold', 'italic');
    pressKey(editor.surface, 'Escape');
    const multiBlockFullInput = new InputEvent('beforeinput', {
        bubbles: true,
        cancelable: true,
        inputType: 'insertText',
        data: 'X',
    });
    editor.surface.dispatchEvent(multiBlockFullInput);
    assertTrue(multiBlockFullInput.defaultPrevented);
    assertEqual(control.value, 'X',
        'plain input replacing a multi-block selection must not add an extra blank block');
    assertEqual(editor.surface.children.length, 1);
    assertEqual(editor.surface.querySelector('p')?.textContent, 'X');
    assertEqual(editor.surface.querySelector('strong, em'), null,
        'empty format wrappers must be removed after replacing a multi-block selection');

    editor.setValue('**bold**\n\n*italic*');
    const partialBold = findTextNode(editor.surface, 'bold');
    const partialItalic = findTextNode(editor.surface, 'italic');
    const partialRange = document.createRange();
    partialRange.setStart(partialBold.node, partialBold.index + 2);
    partialRange.setEnd(partialItalic.node, partialItalic.index + 2);
    const partialSelection = window.getSelection();
    partialSelection.removeAllRanges();
    partialSelection.addRange(partialRange);
    document.dispatchEvent(new Event('selectionchange'));
    pressKey(editor.surface, 'Escape');
    const multiBlockPartialInput = new InputEvent('beforeinput', {
        bubbles: true,
        cancelable: true,
        inputType: 'insertText',
        data: 'X',
    });
    editor.surface.dispatchEvent(multiBlockPartialInput);
    assertTrue(multiBlockPartialInput.defaultPrevented);
    assertEqual(control.value, '**bo**\n\nX\n\n*alic*');
    assertEqual([...editor.surface.children].map((child) => child.tagName).join('|'), 'P|P|P');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'),
        'bo|X|alic');
    typeCharacters(editor, 'Y');
    assertEqual(control.value, '**bo**\n\nXY\n\n*alic*');
    assertEqual(editor.surface.querySelectorAll('p')[1]?.textContent, 'XY');

    for (const listValue of ['- **one**\n- *two*', '- **one**\n- two']) {
        editor.setValue(listValue);
        selectAcross(editor.surface, 'one', 'two');
        pressKey(editor.surface, 'Escape');
        const listInput = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertText',
            data: 'X',
        });
        editor.surface.dispatchEvent(listInput);
        assertTrue(listInput.defaultPrevented);
        assertEqual(control.value, '- X',
            'typing over a multi-item list selection must keep the typed text in one list item');
        assertEqual(editor.surface.querySelectorAll('ul > li').length, 1);
        assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'X');
        assertEqual(window.getSelection().getRangeAt(0).startContainer.nodeValue, 'X');
    }

    editor.setValue('hello **bold** world');
    selectText(editor.surface, 'bold');
    const selectedContainer = window.getSelection().getRangeAt(0).startContainer;
    const selectedOffset = window.getSelection().getRangeAt(0).startOffset;
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, 'hello **bold** world');
    assertEqual(window.getSelection().toString(), 'bold',
        'Escape over a formatted selection must preserve the selection');
    assertEqual(window.getSelection().getRangeAt(0).startContainer, selectedContainer);
    assertEqual(window.getSelection().getRangeAt(0).startOffset, selectedOffset);
    assertEqual(boldButton.getAttribute('aria-pressed'), 'false');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'hello X world');
    assertEqual(editor.surface.querySelector('strong'), null);

    const blockCases = [
        ['one\n\n- two\n\nthree', 'two', 'one\n\n- two\n\nX\n\nthree', 'three', 'bullet-list'],
        ['# Title\n\nafter', 'Title', '# Title\n\nX\n\nafter', 'after', 'heading'],
        ['> quoted\n\nafter', 'quoted', '> quoted\n\nX\n\nafter', 'after', 'blockquote'],
        ['```\ncode\n```\n\nafter', 'code', '```\ncode\n```\n\nX\n\nafter', 'after', 'code-block'],
    ];
    for (const [value, needle, expected, nextText, command] of blockCases) {
        editor.setValue(value);
        placeCaretInText(editor.surface, needle);
        const button = editor.element.querySelector(`[data-wysiwyg-command="${command}"]`);
        assertEqual(button.getAttribute('aria-pressed'), 'true');
        pressKey(editor.surface, 'Escape');
        assertEqual(control.value, value,
            'Escape must not change the existing markdown before typing');
        assertEqual(button.getAttribute('aria-pressed'), 'false');
        typeCharacters(editor, 'X');
        assertEqual(control.value, expected,
            `typing after Escape must use a fresh plain paragraph instead of ${nextText}`);
        assertTrue([...editor.surface.querySelectorAll('p')].some((p) => p.textContent === nextText),
            'the existing following paragraph must remain untouched');
    }
}

export function testCodeBlockEmptyTypingAndEnterPlacement(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    placeCaretInBlock(editor.surface.querySelector('p'));
    clickCommand(editor, 'code-block');
    const emptyCode = editor.surface.querySelector('pre code');
    assertTrue(emptyCode !== null);
    assertTrue(emptyCode.contains(window.getSelection().anchorNode),
        'an empty code block caret must be inside its code element');
    typeCharacters(editor, 'abc');
    assertEqual(control.value, '```\nabc\n```\n\n');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'abc');
    assertEqual(editor.surface.querySelector('pre')?.textContent, 'abc',
        'typing in an empty code block must not place text outside the code element');

    editor.setValue('```\ncode\n```');
    placeCaretInText(editor.surface, 'code');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'more');
    assertEqual(control.value, '```\ncode\nmore\n```\n\n',
        'typing after Enter in a code block must follow the newline');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'code\nmore');

    editor.setValue('```\ncode\n```');
    placeCaretInText(editor.surface, 'code');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'more');
    assertEqual(control.value, '```\ncode\nmore\n```\n\n');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'code\nmore');

    editor.setValue('```\nabc\n```');
    placeCaretInText(editor.surface, 'abc');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '```\nabc\n\n```\n\n');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '```\nabc\n```\n\n',
        'Backspace after Enter at the end of a code block must remove the newline');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'abc');
    assertEqual(editor.surface.querySelector('pre code br'), null,
        'code block Backspace must not leave a <br> artifact');
    const codeCaret = window.getSelection().getRangeAt(0);
    assertTrue(editor.surface.querySelector('pre code').contains(codeCaret.startContainer));
    assertTrue(codeCaret.getClientRects().length > 0,
        'code block Backspace must leave a visible caret inside the code text');
    typeCharacters(editor, 'Z');
    assertEqual(control.value, '```\nabcZ\n```\n\n');

    editor.setValue('```\nabc\n```');
    const codeElement = editor.surface.querySelector('pre code');
    codeElement.replaceChildren(document.createTextNode('abc\n'), document.createElement('br'));
    const artifactRange = document.createRange();
    artifactRange.setStart(codeElement.firstChild, 4);
    artifactRange.collapse(true);
    const artifactSelection = window.getSelection();
    artifactSelection.removeAllRanges();
    artifactSelection.addRange(artifactRange);
    editor.surface.focus();
    editor.surface.dispatchEvent(new InputEvent('input', {
        bubbles: true,
        inputType: 'deleteContentBackward',
    }));
    assertEqual(codeElement.querySelector('br'), null,
        'code block input must remove browser <br> artifacts');
    assertEqual(control.value, '```\nabc\n\n```\n\n');

    editor.setValue('```\na\nb\n```');
    placeCaretInText(editor.surface, 'b');
    editor.surface.focus();
    document.execCommand('delete');
    assertEqual(control.value, '```\na\n\n```\n\n');
    const codeAfterLineDelete = editor.surface.querySelector('pre code');
    assertEqual(codeAfterLineDelete?.textContent.replaceAll('\u200b', ''), 'a\n');
    const lineDeleteRange = window.getSelection().getRangeAt(0);
    assertTrue(lineDeleteRange.getClientRects().length > 0,
        'deleting the last code line character must keep a visible caret on the new line');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '```\na\nX\n```\n\n',
        'typing after deleting the last character of a code line must use the new line');
    assertEqual(codeAfterLineDelete?.textContent.replaceAll('\u200b', ''), 'a\nX');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    clickCommand(editor, 'code-block');
    typeCharacters(editor, 'a');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'b');
    editor.surface.focus();
    document.execCommand('delete');
    assertEqual(control.value, '```\na\n\n```\n\n');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '```\na\nX\n```\n\n');

    editor.setValue('```\ncode\n```');
    const codeWalker = document.createTreeWalker(
        editor.surface.querySelector('pre code'),
        NodeFilter.SHOW_TEXT,
    );
    let codeText = null;
    while (codeWalker.nextNode()) {
        if (codeWalker.currentNode.nodeValue.includes('code')) {
            codeText = codeWalker.currentNode;
            break;
        }
    }
    const codeRange = document.createRange();
    codeRange.selectNodeContents(codeText);
    const codeSelection = window.getSelection();
    codeSelection.removeAllRanges();
    codeSelection.addRange(codeRange);
    editor.surface.focus();
    document.execCommand('delete');
    assertEqual(control.value, '```\n\n```\n\n');
    const emptiedCode = editor.surface.querySelector('pre code');
    assertTrue(emptiedCode !== null, 'deleting code content must keep the code element');
    assertTrue(emptiedCode.contains(window.getSelection().anchorNode),
        'an emptied code block must keep the caret inside its code element');
    typeCharacters(editor, 'xyz');
    assertEqual(control.value, '```\nxyz\n```\n\n');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'xyz');
}

export function testDeleteAtCodeAndQuoteBoundariesPreservesFollowingBlocks(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    editor.setValue('```\nabc\n```\n\nafter');
    placeCaretInText(editor.surface, 'abc');
    pressKey(editor.surface, 'Delete');
    assertEqual(control.value, '```\nabc\n```\n\nafter');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'abc');
    assertEqual(editor.surface.querySelector('pre')?.textContent, 'abc',
        'Delete at the end of a code block must not absorb the following paragraph');
    assertEqual(editor.surface.querySelector('pre')?.nextElementSibling?.textContent, 'after');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '```\nabcX\n```\n\nafter');

    editor.setValue('```\nabc\n```\n\n**bold**');
    placeCaretInText(editor.surface, 'abc');
    pressKey(editor.surface, 'Delete');
    assertEqual(control.value, '```\nabc\n```\n\n**bold**');
    assertEqual(editor.surface.querySelector('pre')?.textContent, 'abc');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

    editor.setValue('```\nabc\n```');
    placeCaretInText(editor.surface, 'abc');
    const codeHeight = editor.surface.getBoundingClientRect().height;
    pressKey(editor.surface, 'Delete');
    assertEqual(control.value, '```\nabc\n```');
    assertTrue(editor.surface.querySelector('pre')?.nextElementSibling?.tagName === 'P',
        'Delete at the end of a code block must preserve the trailing editable paragraph');
    assertTrue(editor.surface.getBoundingClientRect().height >= codeHeight - 0.5,
        'Delete at the end of a code block must not collapse the trailing editable line');

    editor.setValue('> quoted\n\nafter');
    placeCaretInText(editor.surface, 'quoted');
    pressKey(editor.surface, 'Delete');
    assertEqual(control.value, '> quoted\n\nafter');
    assertEqual(editor.surface.querySelector('blockquote p')?.textContent, 'quoted');
    assertEqual(editor.surface.querySelector('blockquote')?.nextElementSibling?.textContent, 'after');

    editor.setValue('> quoted\n\n- keep');
    placeCaretInText(editor.surface, 'quoted');
    pressKey(editor.surface, 'Delete');
    assertEqual(control.value, '> quoted\n\n- keep');
    assertEqual(editor.surface.querySelector('blockquote p')?.textContent, 'quoted');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'keep');

    editor.setValue('> quoted');
    placeCaretInText(editor.surface, 'quoted');
    const quoteHeight = editor.surface.getBoundingClientRect().height;
    pressKey(editor.surface, 'Delete');
    assertEqual(control.value, '> quoted');
    assertTrue(editor.surface.querySelector('blockquote')?.nextElementSibling?.tagName === 'P',
        'Delete at the end of a quote must preserve the trailing editable paragraph');
    assertTrue(editor.surface.getBoundingClientRect().height >= quoteHeight - 0.5);
}

export function testEnterAndShiftEnterNormalizeMultiBlockSelections(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    editor.setValue('a\n\nb');
    selectAcross(editor.surface, 'a', 'b');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(editor.surface.children.length, 1);
    assertEqual(editor.surface.querySelector('br')?.parentElement, editor.surface.querySelector('p'),
        'Shift+Enter over a multi-block selection must keep the line break inside a paragraph');
    const shiftRange = window.getSelection().getRangeAt(0);
    assertTrue(shiftRange.collapsed && shiftRange.getClientRects().length > 0,
        'Shift+Enter over a multi-block selection must leave a visible caret');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '\\\nX');
    assertEqual(editor.surface.children.length, 1);
    assertEqual(editor.surface.querySelector('p')?.textContent, 'X');

    editor.setValue('a\n\nb');
    selectAcross(editor.surface, 'a', 'b');
    pressKey(editor.surface, 'Enter');
    assertEqual(editor.surface.children.length, 1,
        'Enter over a multi-block selection must remove emptied blocks instead of stacking them');
    assertEqual(editor.surface.querySelector('p')?.textContent, '');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'X');
    assertEqual(editor.surface.children.length, 1);
    assertEqual(editor.surface.querySelector('p')?.textContent, 'X');

    editor.setValue('**bold**\n\n*italic*');
    selectAcross(editor.surface, 'bold', 'italic');
    pressKey(editor.surface, 'Escape');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(editor.surface.children.length, 1);
    assertEqual(editor.surface.querySelector('strong, em'), null,
        'Escape then Shift+Enter over formatted blocks must remove empty format wrappers');
    assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
    typeCharacters(editor, 'X');
    assertEqual(control.value, '\\\nX');

    editor.setValue('**bold**\n\n*italic*');
    selectAcross(editor.surface, 'bold', 'italic');
    pressKey(editor.surface, 'Escape');
    pressKey(editor.surface, 'Enter');
    assertEqual(editor.surface.children.length, 1);
    assertEqual(editor.surface.querySelector('strong, em'), null);
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'X');
    assertEqual(editor.surface.querySelector('p')?.textContent, 'X');

    editor.setValue('**bold** tail');
    selectText(editor.surface, 'bold');
    pressKey(editor.surface, 'Escape');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(editor.surface.querySelector('strong'), null,
        'Escape then Shift+Enter over bold text must not insert a break inside the strong wrapper');
    assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
    assertEqual(control.value, '\\\n tail');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '\\\nX tail');

    editor.setValue('- one\n- two');
    selectAcross(editor.surface, 'one', 'two');
    pressKey(editor.surface, 'Enter');
    assertEqual(editor.surface.querySelectorAll('ul > li').length, 1);
    assertEqual(editor.surface.querySelectorAll('ul > li')[0].textContent, '');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- X');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'X');

    editor.setValue('- one\n- two');
    selectAcross(editor.surface, 'one', 'two');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(editor.surface.querySelectorAll('ul > li').length, 1);
    assertEqual(editor.surface.querySelector('ul > br'), null,
        'Shift+Enter over a list selection must not insert a br directly under the list');
    assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- \\\n  X');
}

export function testEscapeFormattingStateSurvivesUnchangedCaretAndLinks(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '**bold**');
    const boldButton = editor.element.querySelector('[data-wysiwyg-command="bold"]');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Escape');
    assertEqual(boldButton.getAttribute('aria-pressed'), 'false');
    const before = window.getSelection().getRangeAt(0);
    const beforeContainer = before.startContainer;
    const beforeOffset = before.startOffset;
    pressKey(editor.surface, 'ArrowDown');
    const after = window.getSelection().getRangeAt(0);
    assertEqual(after.startContainer, beforeContainer);
    assertEqual(after.startOffset, beforeOffset);
    assertEqual(boldButton.getAttribute('aria-pressed'), 'false');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '**bold**X');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

    editor.setValue('hello [link](https://example.com) tail');
    placeCaretInText(editor.surface, 'link');
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, 'hello [link](https://example.com) tail');
    assertEqual(editor.surface.querySelector('a')?.textContent, 'link');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'hello [link](https://example.com)X tail');
    assertEqual(editor.surface.querySelector('a')?.textContent, 'link');

    editor.setValue('hello [link](https://example.com) tail');
    selectText(editor.surface, 'link');
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, 'hello [link](https://example.com) tail');
    assertEqual(editor.surface.querySelector('a')?.textContent, 'link');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'hello X tail');
    assertEqual(editor.surface.querySelector('a'), null);
}

export function testMaxlengthRejectsEditsWithoutDroppingTailOrBreakingFormatting(fixture) {
    const control = document.createElement('textarea');
    control.setAttribute('maxlength', '10');
    control.value = '1234567890';
    fixture.append(control);
    const editor = attachWysiwygEditor(control);
    try {
        placeCaretAtOffset(editor.surface, '1234567890', 2);
        typeCharacters(editor, 'X');
        assertEqual(control.value, '1234567890');
        assertEqual(editor.surface.textContent, '1234567890');
        const range = window.getSelection().getRangeAt(0);
        assertEqual(range.startContainer.nodeValue, '1234567890');
        assertEqual(range.startOffset, 2);
    } finally {
        editor.destroy();
    }

    const boldControl = document.createElement('textarea');
    boldControl.setAttribute('maxlength', '5');
    boldControl.value = '**ab**';
    fixture.append(boldControl);
    const boldEditor = attachWysiwygEditor(boldControl);
    try {
        placeCaretInText(boldEditor.surface, 'ab');
        typeCharacters(boldEditor, 'c');
        assertEqual(boldControl.value, '**ab**');
        assertEqual(boldEditor.surface.querySelector('strong')?.textContent, 'ab');
        assertEqual(boldEditor.surface.textContent, 'ab');
    } finally {
        boldEditor.destroy();
    }
}

export function testInlineFormatToggleSplitsPartialSelectionsCleanly(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '**bold**');
    selectText(editor.surface, 'ol');
    clickCommand(editor, 'bold');
    assertEqual(control.value, '**b**ol**d**');
    assertEqual([...editor.surface.querySelectorAll('strong')].map((strong) => strong.textContent).join('|'),
        'b|d');
    assertEqual(editor.surface.textContent, 'bold');
    assertEqual(window.getSelection().toString(), 'ol');
    assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);

    editor.setValue('**bold** plain');
    const boldNode = findTextNode(editor.surface, 'bold');
    const plainNode = findTextNode(editor.surface, ' plain');
    const range = document.createRange();
    range.setStart(boldNode.node, boldNode.index + 1);
    range.setEnd(plainNode.node, plainNode.index + 4);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
    clickCommand(editor, 'bold');
    assertEqual(control.value, '**bold pla**in');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold pla');
    assertEqual(editor.surface.textContent, 'bold plain');
    assertEqual(window.getSelection().toString(), 'old pla');
    assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
    assertEqual(editor.surface.querySelectorAll('strong').length, 1);
}

export function testMaxlengthAppliesToPasteLineBreaksAndToolbarCommands(fixture) {
    const control = document.createElement('textarea');
    control.setAttribute('maxlength', '5');
    control.value = '';
    fixture.append(control);
    const editor = attachWysiwygEditor(control);
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        pasteIntoEditor(editor, '123456');
        assertEqual(control.value, '12345', 'pasting must truncate to the maxlength budget');
        assertEqual(editor.surface.textContent, '12345');
        assertEqual(window.getSelection().getRangeAt(0).startOffset, 5);

        editor.setValue('12');
        placeCaretInText(editor.surface, '12');
        pasteIntoEditor(editor, '34567');
        assertEqual(control.value, '12345', 'pasting mid-value must not exceed maxlength');
        assertEqual(editor.surface.textContent, '12345');

        editor.setValue('12345');
        placeCaretAtOffset(editor.surface, '12345', 2);
        pressKey(editor.surface, 'Enter');
        assertEqual(control.value, '12345', 'Enter must be rejected when its raw newline exceeds maxlength');
        assertEqual(editor.surface.children.length, 1);
        const afterEnter = window.getSelection().getRangeAt(0);
        assertEqual(afterEnter.startContainer.nodeValue, '12345');
        assertEqual(afterEnter.startOffset, 2);

        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertEqual(control.value, '12345', 'Shift+Enter must be rejected when its newline exceeds maxlength');
        assertEqual(editor.surface.children.length, 1);

        editor.setValue('abc');
        selectText(editor.surface, 'b');
        clickCommand(editor, 'bold');
        assertEqual(control.value, 'abc', 'toolbar formatting must not exceed maxlength');
        assertEqual(editor.surface.querySelector('strong'), null);
        assertEqual(window.getSelection().toString(), 'b',
            'a rejected toolbar command must preserve the selection');
    } finally {
        editor.destroy();
    }

    const listControl = document.createElement('textarea');
    listControl.setAttribute('maxlength', '6');
    listControl.value = '- abc';
    fixture.append(listControl);
    const listEditor = attachWysiwygEditor(listControl);
    try {
        placeCaretInText(listEditor.surface, 'abc');
        pressKey(listEditor.surface, 'Enter');
        assertEqual(listControl.value, '- abc', 'list Enter must not exceed maxlength');
        assertEqual(listEditor.surface.querySelectorAll('ul > li').length, 1);
    } finally {
        listEditor.destroy();
    }

    const substitutionControl = document.createElement('textarea');
    substitutionControl.setAttribute('maxlength', '4');
    substitutionControl.value = 'ab';
    fixture.append(substitutionControl);
    const substitutionEditor = attachWysiwygEditor(substitutionControl);
    try {
        placeCaretInText(substitutionEditor.surface, 'ab');
        typeCharacters(substitutionEditor, '---');
        assertEqual(substitutionControl.value, 'ab--',
            'a horizontal-rule substitution that would exceed maxlength must be rejected');
        assertEqual(substitutionEditor.surface.querySelector('hr'), null);
    } finally {
        substitutionEditor.destroy();
    }
}

export function testPasteFormatsMarkdownSubstitutionsAndHorizontalRules(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pasteIntoEditor(editor, '**bold** and -> ---');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(editor.surface.querySelector('hr') !== null, true,
        'pasting --- must create a horizontal rule');
    assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), 'bold and →');
    assertEqual(control.value, '**bold** and →\n\n---\n\n',
        'pasted markdown must serialize as the formatted source, not escaped literal tokens');
}

export function testDeleteAndBackspaceAtBlockBoundariesPreserveBlocksAndData(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const deleteCases = [
        ['before\n\n```\ncode\n```', 'pre', 'code'],
        ['before\n\n> quoted', 'blockquote', 'quoted'],
        ['before\n\n- item', 'ul > li', 'item'],
        ['before\n\n# Head', '.wysiwyg-heading', 'Head'],
    ];
    for (const [value, selector, remaining] of deleteCases) {
        editor.setValue(value);
        placeCaretInText(editor.surface, 'before');
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, value,
            `forward Delete at paragraph end before ${selector} must not corrupt the next block`);
        assertEqual(editor.surface.querySelector(selector)?.textContent, remaining);
        assertEqual(editor.surface.querySelector('p')?.textContent, 'before');
    }

    const backspaceCases = [
        ['```\ncode\n```\n\nafter', 'pre', 'code'],
        ['> quoted\n\nafter', 'blockquote', 'quoted'],
        ['# Head\n\nafter', '.wysiwyg-heading', 'Head'],
    ];
    for (const [value, selector, remaining] of backspaceCases) {
        editor.setValue(value);
        placeCaretInText(editor.surface, 'after', 'start');
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, value,
            `Backspace at the start of a paragraph after ${selector} must preserve both blocks`);
        assertEqual(editor.surface.querySelector(selector)?.textContent, remaining);
        assertEqual([...editor.surface.querySelectorAll('p')].at(-1)?.textContent, 'after');
    }

    editor.setValue('- item\n\nafter');
    placeCaretInText(editor.surface, 'after', 'start');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '- itemafter',
        'Backspace at the start of a paragraph after a list must merge it into the last list item');
    assertEqual(editor.surface.querySelectorAll('p').length, 0);
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'itemafter');

    for (const key of ['Delete', 'Backspace']) {
        editor.setValue('```\nabc\n```\n\nafter');
        selectRangeAcross(editor.surface, 'bc', 0, 'af', 2);
        pressKey(editor.surface, key);
        assertEqual(control.value, '```\na\n```\n\nter',
            `${key} across a code/paragraph boundary must preserve unselected text`);
        assertEqual(editor.surface.querySelector('pre code')?.textContent, 'a');
        assertEqual(editor.surface.querySelectorAll('p').length, 1);
        assertEqual(editor.surface.querySelector('p')?.textContent, 'ter');
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0);
    }

    editor.setValue('before\n\nafter');
    placeCaretInText(editor.surface, 'before');
    pressKey(editor.surface, 'Delete');
    assertEqual(control.value, 'beforeafter', 'Delete between simple paragraphs may safely merge them');
    editor.setValue('before\n\nafter');
    placeCaretInText(editor.surface, 'after', 'start');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, 'beforeafter', 'Backspace between simple paragraphs may safely merge them');
}

export function testInlineFormatToggleRoundTripMergesAdjacentFormats(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '**bold**');
    selectText(editor.surface, 'ol');
    clickCommand(editor, 'bold');
    assertEqual(control.value, '**b**ol**d**');
    clickCommand(editor, 'bold');
    assertEqual(control.value, '**bold**',
        'toggling bold back on must merge across empty text nodes into one format');
    assertEqual(editor.surface.querySelectorAll('strong').length, 1);
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(window.getSelection().toString(), 'ol');

    editor.setValue('**b**old');
    selectText(editor.surface, 'old');
    clickCommand(editor, 'bold');
    assertEqual(control.value, '**bold**');
    assertEqual(editor.surface.querySelectorAll('strong').length, 1);
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(window.getSelection().toString(), 'old');
}

export function testAdjacentEmAndStrongSerializeUnambiguously(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'ab');
    selectText(editor.surface, 'a');
    clickCommand(editor, 'italic');
    selectText(editor.surface, 'b');
    clickCommand(editor, 'bold');
    const raw = control.value;
    assertEqual(raw, '_a_**b**',
        'italic immediately followed by bold must serialize unambiguously');
    editor.setValue(raw);
    assertEqual(editor.surface.querySelector('em')?.textContent, 'a');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'b');
    assertEqual(editor.surface.textContent, 'ab');

    editor.setValue('x *a***b** y');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'a');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'b');
    assertEqual(editor.surface.textContent, 'x ab y',
        'existing italic-then-bold markdown must round-trip without literal asterisks');
}

export function testNestedListSelectionDeletionKeepsVisibleCaretBoundary(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    for (const key of ['Delete', 'Backspace']) {
        editor.setValue('- one\n  - a\n  - b\n- two');
        selectAcross(editor.surface, 'a', 'b');
        pressKey(editor.surface, key);
        assertEqual(control.value, '- one\n- two');
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `${key} over nested items must leave a visible caret`);
        assertEqual(range.startContainer.nodeValue, 'one');
        assertEqual(range.startOffset, 3);
        typeCharacters(editor, 'X');
        assertEqual(control.value, '- oneX\n- two',
            `${key} over nested items must continue after unselected parent text`);
    }

    editor.setValue('- one\n  - a\n  - b\n- two');
    selectAcross(editor.surface, 'a', 'b');
    pasteIntoEditor(editor, 'X');
    assertEqual(control.value, '- oneX\n- two',
        'pasting over nested list items must preserve the parent text boundary');

    editor.setValue('- one\n  - a\n  - b\n- two');
    selectAcross(editor.surface, 'one', 'b');
    pressKey(editor.surface, 'Delete');
    assertEqual(control.value, '- two');
    const afterRange = window.getSelection().getRangeAt(0);
    assertTrue(afterRange.collapsed && afterRange.getClientRects().length > 0);
    assertEqual(afterRange.startContainer.nodeValue, 'two');
    assertEqual(afterRange.startOffset, 0);

    editor.setValue('- one\n- two');
    selectAcross(editor.surface, 'one', 'two');
    pressKey(editor.surface, 'Delete');
    assertEqual(control.value, '- ');
    const emptyRange = window.getSelection().getRangeAt(0);
    assertTrue(emptyRange.collapsed && emptyRange.getClientRects().length > 0,
        'deleting full list items must leave a visible caret');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- X');
}

export function testEscapeDisablesFormattingForPastedInput(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '**bold**');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Escape');
    pasteIntoEditor(editor, 'X');
    assertEqual(control.value, '**bold**X');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(editor.surface.textContent, 'boldX');

    editor.setValue('**bold**');
    placeCaretAtOffset(editor.surface, 'bold', 2);
    pressKey(editor.surface, 'Escape');
    pasteIntoEditor(editor, 'X');
    assertEqual(control.value, '**bo**X**ld**');
    assertEqual([...editor.surface.querySelectorAll('strong')].map((node) => node.textContent).join('|'),
        'bo|ld');

    editor.setValue('_italic_');
    placeCaretInText(editor.surface, 'italic');
    pressKey(editor.surface, 'Escape');
    pasteIntoEditor(editor, 'X');
    assertEqual(control.value, '_italic_X');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'italic');

    editor.setValue('hello [link](https://example.com) tail');
    placeCaretAtOffset(editor.surface, 'link', 2);
    pressKey(editor.surface, 'Escape');
    pasteIntoEditor(editor, 'X');
    assertEqual(control.value, 'hello [li](https://example.com)X[nk](https://example.com) tail');
    assertEqual(editor.surface.querySelectorAll('a').length, 2);

    editor.setValue('**bold**');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Escape');
    pasteIntoEditor(editor, '**new**');
    assertEqual(control.value, '**bold**\\*\\*new\\*\\*',
        'markdown pasted after Escape must stay plain and outside the existing format');
    assertEqual(editor.surface.querySelectorAll('strong').length, 1);
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(editor.surface.textContent, 'bold**new**');
}

export function testPasteMultiLineMarkdownCreatesMatchingBlocks(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pasteIntoEditor(editor, '```\ncode\n```');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'code');
    assertEqual(editor.surface.querySelector('p code.wysiwyg-inline-code'), null);
    assertEqual(control.value, '```\ncode\n```\n\n');
    const codeRaw = control.value;
    editor.setValue(codeRaw);
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'code');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pasteIntoEditor(editor, '**bold**\n\n- item');
    assertEqual(editor.surface.querySelector('p strong')?.textContent, 'bold');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'item');
    assertEqual(control.value, '**bold**\n\n- item');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('p strong')?.textContent, 'bold');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'item');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pasteIntoEditor(editor, 'a\n\nb');
    assertEqual([...editor.surface.querySelectorAll('p')].map((node) => node.textContent).join('|'),
        'a|b');
    assertEqual(control.value, 'a\n\nb');
}

export function testMaxlengthAllowsMarkdownTokensAndEditsOverLimitContent(fixture) {
    const control = document.createElement('textarea');
    control.setAttribute('maxlength', '8');
    control.value = '';
    fixture.append(control);
    const editor = attachWysiwygEditor(control);
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '**bold**');
        assertEqual(control.value, '**bold**',
            'maxlength must allow a complete markdown token even through transient incomplete states');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    } finally {
        editor.destroy();
    }

    const prefixControl = document.createElement('textarea');
    prefixControl.setAttribute('maxlength', '100');
    prefixControl.value = 'x'.repeat(92);
    fixture.append(prefixControl);
    const prefixEditor = attachWysiwygEditor(prefixControl);
    try {
        placeCaretInText(prefixEditor.surface, 'x'.repeat(92));
        typeCharacters(prefixEditor, '**bold**');
        assertEqual(prefixControl.value.length, 100);
        assertTrue(prefixControl.value.endsWith('**bold**'));
        assertEqual(prefixEditor.surface.querySelector('strong')?.textContent, 'bold');
    } finally {
        prefixEditor.destroy();
    }

    const overControl = document.createElement('textarea');
    overControl.setAttribute('maxlength', '10');
    overControl.value = 'before\n\nafter';
    fixture.append(overControl);
    const overEditor = attachWysiwygEditor(overControl);
    try {
        placeCaretInText(overEditor.surface, 'after', 'start');
        pressKey(overEditor.surface, 'Backspace');
        assertEqual(overControl.value, 'beforeafter',
            'editing pre-existing over-limit content down must keep DOM and control in sync');
        assertEqual(overEditor.surface.querySelector('p')?.textContent, 'beforeafter');
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0);
        typeCharacters(overEditor, 'X');
        assertEqual(overControl.value, 'beforeafter',
            'insertions over an already over-limit value must be rejected atomically');
        assertEqual(overEditor.surface.querySelector('p')?.textContent, 'beforeafter');
    } finally {
        overEditor.destroy();
    }
}

export function testModifiedDeleteAndBackspacePerformWordDeletion(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'before\n\nafter');
    placeCaretInText(editor.surface, 'before');
    pressKey(editor.surface, 'Delete', {ctrlKey: true});
    assertEqual(control.value, 'before',
        'Ctrl+Delete at a paragraph end must delete the next word instead of merging blocks');

    editor.setValue('before\n\nafter');
    placeCaretInText(editor.surface, 'after', 'start');
    pressKey(editor.surface, 'Backspace', {ctrlKey: true});
    assertEqual(control.value, 'after',
        'Ctrl+Backspace at a paragraph start must delete the previous word instead of merging blocks');

    editor.setValue('- item\n- two');
    placeCaretInText(editor.surface, 'two', 'start');
    pressKey(editor.surface, 'Backspace', {ctrlKey: true});
    assertEqual(control.value, '- two',
        'Ctrl+Backspace at a list item start must delete the previous word');
    assertEqual(editor.surface.querySelector('li')?.textContent, 'two');
}

export function testInlineFormattingTrimsSelectionWhitespaceForRoundTrip(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello world');
    selectTextOffsets(editor.surface, 'hello world', 5, 11);
    clickCommand(editor, 'bold');
    assertEqual(control.value, 'hello **world**');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'world');

    editor.setValue('hello world');
    selectTextOffsets(editor.surface, 'hello world', 0, 6);
    clickCommand(editor, 'bold');
    assertEqual(control.value, '**hello** world');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'hello');

    editor.setValue('abc de');
    selectTextOffsets(editor.surface, 'abc de', 3, 4);
    clickCommand(editor, 'bold');
    assertEqual(control.value, 'abc de');
    assertEqual(editor.surface.querySelector('strong'), null);

    for (const [command, expectedRaw, selector] of [
        ['italic', 'hello *world*', 'em'],
        ['underline', 'hello __world__', 'u'],
        ['strikethrough', 'hello ~~world~~', 's'],
        ['spoiler', 'hello ||world||', '.wysiwyg-spoiler'],
    ]) {
        editor.setValue('hello world');
        selectTextOffsets(editor.surface, 'hello world', 5, 11);
        clickCommand(editor, command);
        assertEqual(control.value, expectedRaw);
        editor.setValue(control.value);
        assertEqual(editor.surface.querySelector(selector)?.textContent, 'world');
    }
}

export function testUnderscoreFormatsRoundTripInWordContexts(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'abcde');
    selectTextOffsets(editor.surface, 'abcde', 2, 3);
    clickCommand(editor, 'underline');
    assertEqual(control.value, 'ab__c__de');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('u')?.textContent, 'c');

    editor.setValue('hello _world_ text');
    const beforeSpace = findTextNode(editor.surface, 'hello ');
    const beforeRange = document.createRange();
    beforeRange.setStart(beforeSpace.node, beforeSpace.index + 5);
    beforeRange.setEnd(beforeSpace.node, beforeSpace.index + 6);
    const beforeSelection = window.getSelection();
    beforeSelection.removeAllRanges();
    beforeSelection.addRange(beforeRange);
    editor.surface.focus();
    document.execCommand('delete');
    const afterSpace = findTextNode(editor.surface, ' text');
    const afterRange = document.createRange();
    afterRange.setStart(afterSpace.node, afterSpace.index);
    afterRange.setEnd(afterSpace.node, afterSpace.index + 1);
    const afterSelection = window.getSelection();
    afterSelection.removeAllRanges();
    afterSelection.addRange(afterRange);
    editor.surface.focus();
    document.execCommand('delete');
    assertEqual(control.value, 'hello*world*text',
        'italic inside words must switch to an unambiguous marker');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('em')?.textContent, 'world');
    assertEqual(editor.surface.textContent, 'helloworldtext');
}

export function testAdjacentIdenticalInlineFormatsMergeOnDelete(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    for (const [raw, expected, selector] of [
        ['__a__ x __b__', '__ab__', 'u'],
        ['~~a~~ x ~~b~~', '~~ab~~', 's'],
        ['||a|| x ||b||', '||ab||', '.wysiwyg-spoiler'],
        ['_a_ x _b_', '_ab_', 'em'],
        ['`a` x `b`', '`ab`', 'code.wysiwyg-inline-code'],
    ]) {
        editor.setValue(raw);
        selectText(editor.surface, ' x ');
        editor.surface.focus();
        document.execCommand('delete');
        assertEqual(control.value, expected);
        assertEqual(editor.surface.querySelector(selector)?.textContent, 'ab');
        editor.setValue(control.value);
        assertEqual(editor.surface.querySelector(selector)?.textContent, 'ab');
    }
}

export function testInlineFormattingInsideInlineCodeIsIgnored(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '`ab`');
    selectTextOffsets(editor.surface, 'ab', 1, 2);
    clickCommand(editor, 'bold');
    assertEqual(control.value, '`ab`');
    assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'ab');
    assertEqual(editor.surface.querySelector('strong'), null);
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('strong'), null);
}

export function testTypingAtStartAfterInlineFormatStaysPlain(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    for (const [raw, needle, expected, selector] of [
        ['hello **world** tail', ' tail', 'hello **world**X tail', 'strong'],
        ['**bold**text', 'text', '**bold**Xtext', 'strong'],
        ['hello *world* tail', ' tail', 'hello *world*X tail', 'em'],
        ['hello __world__ tail', ' tail', 'hello __world__X tail', 'u'],
        ['hello ~~world~~ tail', ' tail', 'hello ~~world~~X tail', 's'],
        ['hello ||world|| tail', ' tail', 'hello ||world||X tail', '.wysiwyg-spoiler'],
        ['hello `world` tail', ' tail', 'hello `world`X tail', 'code.wysiwyg-inline-code'],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'start');
        typeCharacters(editor, 'X');
        assertEqual(control.value, expected);
        assertEqual(editor.surface.querySelector(selector)?.textContent,
            raw.includes('bold') ? 'bold' : 'world');
    }

    editor.setValue('hello world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '**big**');
    pressKey(editor.surface, 'ArrowRight');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'hello **big**Xworld',
        'typing after ArrowRight at a live markdown boundary must stay plain');
}

export function testCtrlDeleteAtLiveSentinelLeavesVisibleCaret(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '**big**');
    pressKey(editor.surface, 'Delete', {ctrlKey: true});
    assertEqual(control.value, 'hello **big**');
    const range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'Ctrl+Delete at a live sentinel must leave a visible caret');
}

export function testMaxlengthSevenRejectsIncompleteMarkdownTokenAtomically(fixture) {
    const control = document.createElement('textarea');
    control.setAttribute('maxlength', '7');
    control.value = '';
    fixture.append(control);
    const editor = attachWysiwygEditor(control);
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '**bold**');
        assertEqual(control.value, '**bold*');
        assertEqual(editor.surface.textContent, '**bold*');
        assertEqual(editor.surface.querySelector('strong'), null);
        editor.setValue(control.value);
        assertEqual(editor.surface.textContent, '**bold*');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, 'X');
        assertEqual(control.value, '**bold*');
        assertEqual(editor.surface.textContent, '**bold*');
    } finally {
        editor.destroy();
    }
}

export function testPasteAfterClearingAndEscapeArrowsStayConsistent(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    editor.setValue('abc');
    selectText(editor.surface, 'abc');
    editor.surface.focus();
    document.execCommand('delete');
    pasteIntoEditor(editor, 'X');
    assertEqual(control.value, 'X');
    assertEqual(editor.surface.querySelector('p')?.textContent, 'X');

    editor.setValue('- abc');
    selectText(editor.surface, 'abc');
    editor.surface.focus();
    document.execCommand('delete');
    pasteIntoEditor(editor, 'X');
    assertEqual(control.value, '- X');
    assertEqual(editor.surface.querySelector('li')?.textContent, 'X');

    editor.setValue('**bold**');
    placeCaretInText(editor.surface, 'bold');
    pressKey(editor.surface, 'Escape');
    pasteIntoEditor(editor, '->');
    assertEqual(control.value, '**bold**→');
    assertEqual(editor.surface.textContent, 'bold→',
        'arrow substitution must update the visible DOM as well as the raw value');
}

export function testBlockPasteInsideCodeAndHeadingUsesCaretPosition(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    editor.setValue('```\nabc\n```');
    placeCaretAtOffset(editor.surface, 'abc', 1);
    pasteIntoEditor(editor, 'X\n\nY');
    assertEqual(control.value, '```\naX\n\nYbc\n```\n\n');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'aX\n\nYbc');

    editor.setValue('# Head');
    placeCaretAtOffset(editor.surface, 'Head', 2);
    pasteIntoEditor(editor, 'a\n\nb');
    assertEqual(control.value, '# He\n\na\n\nb\n\n# ad');
    assertEqual([...editor.surface.querySelectorAll('.wysiwyg-heading')]
        .map((node) => node.textContent).join('|'), 'He|ad');
}

export function testEscapeInBlockquoteAndCodeReusesTrailingParagraph(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    for (const [raw, needle, expected] of [
        ['> quote', 'quote', '> quote\n\nX'],
        ['```\nquote\n```', 'quote', '```\nquote\n```\n\nX'],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle);
        pressKey(editor.surface, 'Escape');
        assertEqual([...editor.surface.children].filter((node) => node.tagName === 'P').length, 1,
            'Escape at a block end must reuse the existing trailing editable paragraph');
        typeCharacters(editor, 'X');
        assertEqual(control.value, expected);
    }
}

export function testNestedListBlockCommandKeepsDocumentOrderForParentSelection(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- one\n  - nested\n- two');
    selectAcross(editor.surface, 'one', 'nested');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '> one\n>\n> nested\n\n- two');

    editor.setValue('- one\n  - nested\n- two');
    selectAcross(editor.surface, 'one', 'nested');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '```\none\nnested\n```\n\n- two');

    editor.setValue('- one\n  - nested a\n  - nested b\n- two');
    selectAcross(editor.surface, 'one', 'nested');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '> one\n>\n> nested\n\n- \n  - a\n  - nested b\n- two');
}

export function testLiveUnderscoreTokensFormatBeforeExistingWord(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '_it_ ');
    assertEqual(control.value, '_it_ world');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'it');
    assertEqual(editor.surface.textContent, 'it world');

    editor.setValue('world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '__u__ ');
    assertEqual(control.value, '__u__ world');
    assertEqual(editor.surface.querySelector('u')?.textContent, 'u');
    assertEqual(editor.surface.textContent, 'u world');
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
    assertEqual(items[1].textContent.replaceAll('\u200b', ''), '');
    assertEqual(items[2].textContent, 'two');
    insertSurfaceText(editor, 'new');
    assertEqual(editor.surface.querySelectorAll('ul > li')[1].textContent.replaceAll('\u200b', ''), 'new');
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

export function testBlockCommandsHandleCrossBlockAndListItemSelections(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'a\n\nb');
    selectAcross(editor.surface, 'a', 'b');
    clickCommand(editor, 'bullet-list');
    assertEqual([...editor.surface.querySelectorAll('ul > li')].map((li) => li.textContent).join('|'), 'a|b');
    assertEqual(editor.surface.querySelectorAll('p').length, 0, 'selected blocks must not be duplicated');
    assertEqual(control.value, '- a\n- b');

    editor.setValue('first\n\nsecond');
    selectAcross(editor.surface, 'first', 'second');
    clickCommand(editor, 'blockquote');
    const quoteText = editor.surface.querySelector('blockquote')?.textContent ?? '';
    assertTrue(quoteText.includes('first') && quoteText.includes('second'));
    assertEqual(editor.surface.textContent.split('second').length - 1, 1,
        'cross-block quote selection must not duplicate the last block');
    assertEqual(control.value, '> first\n>\n> second\n\n');
    assertTrue(editor.surface.lastElementChild?.tagName === 'P');

    editor.setValue('first\n\nsecond');
    selectAcross(editor.surface, 'first', 'second');
    clickCommand(editor, 'code-block');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'first\nsecond');
    assertEqual(editor.surface.textContent.split('second').length - 1, 1,
        'cross-block code selection must not duplicate the last block');
    assertEqual(control.value, '```\nfirst\nsecond\n```\n\n');

    editor.setValue('- one');
    placeCaretInText(editor.surface, 'one');
    clickCommand(editor, 'blockquote');
    assertEqual(editor.surface.querySelector('ul'), null, 'quote conversion must replace the list item');
    assertEqual(editor.surface.querySelector('blockquote')?.textContent, 'one');
    assertEqual(editor.surface.textContent.split('one').length - 1, 1,
        'list item quote conversion must not duplicate content');
    assertEqual(control.value, '> one\n\n');

    editor.setValue('- one');
    placeCaretInText(editor.surface, 'one');
    clickCommand(editor, 'code-block');
    assertEqual(editor.surface.querySelector('ul'), null, 'code conversion must replace the list item');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'one');
    assertEqual(editor.surface.textContent.split('one').length - 1, 1,
        'list item code conversion must not duplicate content');
    assertEqual(control.value, '```\none\n```\n\n');

    editor.setValue('- hello world');
    selectText(editor.surface, 'world');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- hello\n\n> world\n\n',
        'partial list-item quote must preserve the unselected before content');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'hello');
    assertEqual(editor.surface.querySelector('blockquote')?.textContent, 'world');

    editor.setValue('- hello world');
    selectText(editor.surface, 'world');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '- hello\n\n```\nworld\n```\n\n',
        'partial list-item code conversion must preserve the unselected before content');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'hello');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'world');

    editor.setValue('- one\n- two');
    selectAcross(editor.surface, 'ne', 'tw');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- o\n\n> ne\n>\n> tw\n\n- o',
        'multi-item list selection must preserve both boundary fragments');
    assertEqual([...editor.surface.querySelectorAll('ul > li')].map((li) => li.textContent).join('|'), 'o|o');

    editor.setValue('- one\n\ntwo');
    selectAcross(editor.surface, 'one', 'two');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '> one\n>\n> two\n\n',
        'list-plus-paragraph selection must convert both blocks without duplicating');
    assertEqual(editor.surface.querySelector('ul'), null);
    assertEqual(editor.surface.textContent.split('two').length - 1, 1);

    editor.setValue('one\n\n- two');
    selectAcross(editor.surface, 'one', 'two');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '> one\n>\n> two\n\n',
        'paragraph-plus-list selection must remove the emptied ancestor list');
    assertEqual(editor.surface.querySelector('ul'), null);
    assertEqual(editor.surface.textContent.split('two').length - 1, 1);

    editor.setValue('- one\n\n- two');
    selectAcross(editor.surface, 'ne', 'tw');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- o\n\n> ne\n>\n> tw\n\n- o',
        'selection across separate lists must preserve boundary fragments and order');
    assertEqual(editor.surface.querySelectorAll('ul').length, 2);

    editor.setValue('- one\n  - nested\n- two');
    selectText(editor.surface, 'nested');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- one\n\n> nested\n\n- two',
        'nested list selection must convert in place without reordering the outer list');
    assertEqual(editor.surface.querySelector('blockquote')?.textContent, 'nested');
    assertEqual(editor.surface.querySelector('blockquote ul'), null,
        'the quote must not contain a list nested inside its paragraph');
    assertEqual(editor.surface.textContent.split('nested').length - 1, 1);

    editor.setValue('- one\n  - nested\n- two');
    selectText(editor.surface, 'nested');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '- one\n\n```\nnested\n```\n\n- two',
        'nested list selection to code block must preserve the outer list order');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'nested');
    assertEqual(editor.surface.textContent.split('nested').length - 1, 1);

    editor.setValue('- one\n  - nested\n- two');
    selectText(editor.surface, 'nested');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '- one\n  1. nested\n- two',
        'nested list conversion must keep the outer list structure intact');
    assertEqual(editor.surface.querySelector('ol.wysiwyg-list > li')?.textContent, 'nested');

    editor.setValue('- one\n  - hello world\n- two');
    selectText(editor.surface, 'world');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- one\n  - hello\n\n> world\n\n- two',
        'partial nested selection must keep the unselected nested content in order');
    assertEqual(editor.surface.querySelector('ul ul li')?.textContent, 'hello');
    assertEqual(editor.surface.querySelector('blockquote')?.textContent, 'world');

    editor.setValue('a\nb');
    selectAcross(editor.surface, 'a', 'b');
    clickCommand(editor, 'code-block');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'a\nb',
        'line breaks in a paragraph must be preserved in a code block');
    assertEqual(control.value, '```\na\nb\n```\n\n');

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    insertSurfaceText(editor, 'b');
    selectAcross(editor.surface, 'a', 'b');
    clickCommand(editor, 'code-block');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'a\nb',
        'Shift+Enter line breaks must be preserved when converting to a code block');
    assertEqual(control.value, '```\na\nb\n```\n\n');
}

export function testNestedListSelectionsConvertWithoutDuplication(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- one\n  - a\n  - b\n- two');
    selectAcross(editor.surface, 'a', 'b');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- one\n\n> a\n>\n> b\n\n- two',
        'multiple nested list items must convert in place without reordering the outer list');
    assertEqual(editor.surface.querySelector('blockquote ul'), null,
        'a nested list selection must not leave a list inside the quote');
    assertEqual([...editor.surface.querySelectorAll('blockquote p')].map((p) => p.textContent).join('|'),
        'a|b');
    assertEqual([...editor.surface.querySelectorAll('ul > li')].map((li) => li.firstChild?.textContent).join('|'),
        'one|two');

    editor.setValue('- one\n  - a\n  - b\n- two');
    selectAcross(editor.surface, 'a', 'b');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '- one\n\n```\na\nb\n```\n\n- two',
        'multiple nested list items must convert to a code block without duplication or reordering');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'a\nb');
    assertEqual(editor.surface.querySelector('ul pre'), null);

    editor.setValue('- one\n  - a\n  - b\n- two');
    selectAcross(editor.surface, 'a', 'b');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '- one\n  1. a\n  2. b\n- two',
        'multiple nested list items must keep the nested list structure when changing list type');
    assertEqual([...editor.surface.querySelectorAll('ul > li > ol > li')].map((li) => li.textContent).join('|'),
        'a|b');

    editor.setValue('- one\n  - a\n  - b\n- two');
    selectAcross(editor.surface, 'a', 'b');
    clickCommand(editor, 'bold');
    assertEqual(control.value, '- one\n  - **a**\n  - **b**\n- two',
        'bold on multiple nested list items must wrap only the item content');
    assertEqual(editor.surface.querySelectorAll('strong').length, 2);
    assertEqual(editor.surface.querySelector('strong li, li > strong > ul'), null,
        'inline formatting must not wrap list elements or nested lists');
    assertEqual([...editor.surface.querySelectorAll('ul ul li')].map((li) => li.textContent).join('|'),
        'a|b');

    editor.setValue('- one\n  - nested\n- two');
    selectAcross(editor.surface, 'one', 'nested');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '> one\n>\n> nested\n\n- two',
        'a parent-plus-nested selection must convert in place before following list items');
    assertEqual(editor.surface.textContent.split('nested').length - 1, 1);
    assertEqual(editor.surface.querySelector('blockquote ul'), null);
    assertEqual(editor.surface.querySelector('blockquote')?.textContent, 'onenested');

    editor.setValue('- one\n  - nested\n- two');
    selectAcross(editor.surface, 'one', 'nested');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '```\none\nnested\n```\n\n- two');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'one\nnested');

    editor.setValue('- one\n  - nested\n- two');
    selectAcross(editor.surface, 'one', 'nested');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '1. one\n  1. nested\n2. two',
        'list conversion for a parent-plus-nested selection must remain a valid nested list');
    assertEqual(editor.surface.querySelectorAll('ol.wysiwyg-list').length, 2);
    assertEqual(editor.surface.textContent.split('nested').length - 1, 1);

    editor.setValue('- one\n  - nested\n- two');
    selectAcross(editor.surface, 'one', 'nested');
    clickCommand(editor, 'bold');
    assertEqual(control.value, '- **one**\n  - **nested**\n- two',
        'bold on a parent-plus-nested selection must format both content blocks');
    assertEqual(editor.surface.querySelectorAll('strong').length, 2);
    assertEqual(editor.surface.querySelector('strong li, li > strong > ul'), null);

    editor.setValue('- one\n  - nested\n- two');
    selectAcross(editor.surface, 'nested', 'two');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- one\n\n> nested\n>\n> two\n\n',
        'a nested-to-top-level selection must convert both blocks once');
    assertEqual(editor.surface.textContent.split('nested').length - 1, 1);
    assertEqual(editor.surface.querySelector('blockquote ul'), null);

    editor.setValue('- one\n  - nested\n- two');
    selectAcross(editor.surface, 'nested', 'two');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '- one\n\n```\nnested\ntwo\n```\n\n');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'nested\ntwo');

    editor.setValue('- one\n  - nested\n- two');
    selectAcross(editor.surface, 'nested', 'two');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '1. one\n  1. nested\n2. two');
    assertEqual(editor.surface.querySelectorAll('ol.wysiwyg-list').length, 2);

    editor.setValue('- one\n  - nested\n- two');
    selectAcross(editor.surface, 'nested', 'two');
    clickCommand(editor, 'bold');
    assertEqual(control.value, '- one\n  - **nested**\n- **two**');
    assertEqual(editor.surface.querySelectorAll('strong').length, 2);
    assertEqual(editor.surface.querySelector('strong li, li > strong > ul'), null);

    editor.setValue('- one\n  - hello world\n  - foo bar\n- two');
    selectAcross(editor.surface, 'lo', 'foo');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- one\n  - hel\n\n> lo world\n>\n> foo\n\n- \n  - bar\n- two',
        'partial nested sibling selection must keep unselected fragments in order');
    assertEqual([...editor.surface.querySelectorAll('ul ul li')].map((li) => li.textContent).join('|'),
        'hel|bar');
    assertEqual([...editor.surface.querySelectorAll('blockquote p')].map((p) => p.textContent).join('|'),
        'lo world|foo');
}

export function testNestedListAndParagraphSelectionsConvertWithoutCorruption(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- one\n  - nested\n\ntwo');
    selectAcross(editor.surface, 'nested', 'two');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- one\n\n> nested\n>\n> two\n\n',
        'nested item plus paragraph quote must stay outside the list');
    assertEqual(editor.surface.querySelector('li blockquote, li > blockquote, li p'), null);
    assertEqual(editor.surface.querySelector('blockquote')?.textContent, 'nestedtwo');
    assertEqual(editor.surface.textContent.split('nested').length - 1, 1);

    editor.setValue('- one\n  - nested\n\ntwo');
    selectAcross(editor.surface, 'nested', 'two');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '- one\n\n```\nnested\ntwo\n```\n\n');
    assertEqual(editor.surface.querySelector('li pre'), null);
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'nested\ntwo');

    editor.setValue('- one\n  - nested\n\ntwo');
    selectAcross(editor.surface, 'nested', 'two');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '- one\n\n1. nested\n2. two',
        'nested item plus paragraph ordered-list must create a valid list outside the outer list');
    assertEqual(editor.surface.querySelector('li ol, li > ol'), null);
    assertEqual([...editor.surface.querySelectorAll('ol > li')].map((li) => li.textContent).join('|'),
        'nested|two');

    editor.setValue('- one\n  - hello world\n\ntwo three');
    selectAcross(editor.surface, 'world', 'two');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- one\n  - hello\n\n> world\n>\n> two\n\nthree',
        'partial nested and paragraph boundaries must be preserved in order');
    assertEqual(editor.surface.querySelector('li blockquote, li > blockquote'), null);
    assertEqual(editor.surface.querySelector('ul ul li')?.textContent, 'hello');
    assertEqual(editor.surface.querySelector('blockquote')?.textContent, 'worldtwo');
    assertEqual(editor.surface.querySelector('blockquote')?.nextElementSibling?.textContent, 'three');

    editor.setValue('- one\n  - hello world\n\ntwo three');
    selectAcross(editor.surface, 'world', 'two');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '- one\n  - hello\n\n```\nworld\ntwo\n```\n\nthree');
    assertEqual(editor.surface.querySelector('li pre'), null);
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'world\ntwo');

    editor.setValue('- one\n  - hello world\n\ntwo three');
    selectAcross(editor.surface, 'world', 'two');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '- one\n  - hello\n\n1. world\n2. two\n\nthree');
    assertEqual(editor.surface.querySelector('li ol, li > ol'), null);

    editor.setValue('one\n\n- two\n  - nested');
    selectAcross(editor.surface, 'one', 'two');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '> one\n>\n> two\n\n- \n  - nested',
        'paragraph plus nested-list quote must preserve the unselected nested item after the quote');
    assertEqual(editor.surface.querySelector('ul ul li')?.textContent, 'nested');
    assertEqual(editor.surface.querySelector('li blockquote, li > blockquote'), null);
    assertEqual(editor.surface.textContent.split('nested').length - 1, 1);

    editor.setValue('one\n\n- two\n  - nested');
    selectAcross(editor.surface, 'one', 'two');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '```\none\ntwo\n```\n\n- \n  - nested');
    assertEqual(editor.surface.querySelector('ul ul li')?.textContent, 'nested');
    assertEqual(editor.surface.querySelector('li pre'), null);

    editor.setValue('one\n\n- two\n  - nested');
    selectAcross(editor.surface, 'one', 'two');
    clickCommand(editor, 'ordered-list');
    assertEqual(control.value, '1. one\n2. two\n\n- \n  - nested');
    assertEqual(editor.surface.querySelector('ul ul li')?.textContent, 'nested');
    assertEqual(editor.surface.querySelector('li ol, li > ol'), null);
}

export function testTypingMarkdownAfterEditingInsideEscapedLiteral(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'a \\*literal\\* b');
    assertEqual(editor.surface.textContent, 'a *literal* b');
    assertEqual(editor.surface.querySelector('em'), null);
    placeCaretAtOffset(editor.surface, '*literal*', 1);
    insertSurfaceText(editor, 'X');
    assertEqual(control.value, 'a \\*Xliteral\\* b',
        'editing inside an escaped token must keep the literal escaped');
    assertEqual(editor.surface.textContent, 'a *Xliteral* b');

    placeCaretInText(editor.surface, 'b');
    typeCharacters(editor, ' **bold**');
    assertEqual(control.value, 'a \\*Xliteral\\* b **bold**',
        'typing markup after an edited escaped token must preserve its escapes');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertEqual(editor.surface.querySelector('em'), null,
        'the edited escaped token must stay literal');
    assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), 'a *Xliteral* b bold');
}

export function testHorizontalRuleTypingPreservesListOrderAndNestedInlineOrder(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- abcd\n- two');
    placeCaretInText(editor.surface, 'abcd', 'start');
    typeCharacters(editor, '---');
    assertEqual(control.value, '---\n\nabcd\n\n- two',
        'typing --- at the start of a list item must keep abcd before the sibling item');
    assertEqual([...editor.surface.children].map((child) => child.tagName).join('|'), 'HR|P|UL');
    assertEqual(editor.surface.querySelector('p')?.textContent, 'abcd');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'two');

    editor.setValue('- abcd\n- two');
    placeCaretAtOffset(editor.surface, 'abcd', 2);
    typeCharacters(editor, '---');
    assertEqual(control.value, '- ab\n\n---\n\ncd\n\n- two',
        'typing --- in the middle of a list item must keep cd before the sibling item');
    assertEqual([...editor.surface.children].map((child) => child.tagName).join('|'), 'UL|HR|P|UL');
    assertEqual(editor.surface.children[0].querySelector('li')?.textContent, 'ab');
    assertEqual(editor.surface.children[2].textContent, 'cd');
    assertEqual(editor.surface.children[3].querySelector('li')?.textContent, 'two');

    editor.setValue('- abcd\n- two');
    placeCaretInText(editor.surface, 'abcd');
    typeCharacters(editor, '---');
    assertEqual(control.value, '- abcd\n\n---\n\n- two',
        'typing --- at the end of a list item must keep the rule before the sibling item');
    assertEqual([...editor.surface.children].map((child) => child.tagName).join('|'), 'UL|HR|UL');
    assertEqual(editor.surface.children[0].querySelector('li')?.textContent, 'abcd');
    assertEqual(editor.surface.children[2].querySelector('li')?.textContent, 'two');
    const hrCaret = window.getSelection().getRangeAt(0);
    assertTrue(hrCaret.collapsed && hrCaret.getClientRects().length > 0,
        'typing --- at the end of a list item must leave a visible caret');

    editor.setValue('- item\n  - nested');
    placeCaretInText(editor.surface, 'item');
    typeCharacters(editor, '---');
    assertEqual(control.value, '- item\n  - nested\n\n---\n\n',
        'typing --- at the end of a nested-list item must keep the rule after the list');
    const item = editor.surface.querySelector('ul > li');
    assertEqual(item?.firstChild?.nodeType, Node.TEXT_NODE);
    assertEqual(item?.firstChild?.textContent, 'item',
        'list-item inline text must stay before the nested list');
    assertEqual(item?.querySelector('ul > li')?.textContent, 'nested');

    editor.setValue('- item\n  - nested');
    placeCaretInText(editor.surface, 'item', 'start');
    typeCharacters(editor, '---');
    assertEqual(control.value, '---\n\n- item\n  - nested',
        'typing --- at the start of a nested-list item must keep item before nested');
    assertEqual([...editor.surface.children].map((child) => child.tagName).join('|'), 'HR|UL');
    const startedItem = editor.surface.querySelector('ul > li');
    assertEqual(startedItem?.firstChild?.nodeType, Node.TEXT_NODE);
    assertEqual(startedItem?.firstChild?.textContent, 'item');
    assertEqual(startedItem?.querySelector('ul > li')?.textContent, 'nested');

    editor.setValue('- item\n  - nested');
    placeCaretAtOffset(editor.surface, 'item', 2);
    typeCharacters(editor, '---');
    assertEqual(control.value, '- it\n  - nested\n\n---\n\nem',
        'typing --- in the middle of a nested-list item must split text around the rule');
    const middleItem = editor.surface.querySelector('ul > li');
    assertEqual(middleItem?.firstChild?.nodeType, Node.TEXT_NODE);
    assertEqual(middleItem?.firstChild?.textContent, 'it');
    assertEqual(middleItem?.querySelector('ul > li')?.textContent, 'nested');
    assertEqual(editor.surface.querySelector('hr.wysiwyg-hr')?.nextElementSibling?.textContent, 'em');
}

export function testTypingMarkdownInNestedListsAndPreservingEscapedLiterals(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- item\n  - nested');
    placeCaretInText(editor.surface, 'item');
    typeCharacters(editor, ' **bold**');
    assertEqual(control.value, '- item **bold**\n  - nested',
        'live formatting in a list item must preserve its nested list');
    assertEqual(editor.surface.querySelector('ul > li strong')?.textContent, 'bold');
    assertEqual(editor.surface.querySelector('ul ul li')?.textContent, 'nested');
    assertEqual(editor.surface.textContent.split('nested').length - 1, 1);

    const cases = [
        ['\\*literal\\*', '*literal*', '\\*literal\\* **bold**'],
        ['\\`not code\\`', '`not code`', '\\`not code\\` **bold**'],
        ['\\[label\\](https://example.com)', '[label](https://example.com)',
            '\\[label\\](https://example.com) **bold**'],
    ];
    for (const [raw, visible, expected] of cases) {
        editor.setValue(raw);
        assertEqual(editor.surface.textContent, visible,
            `escaped source ${raw} should render literal text`);
        placeCaretInText(editor.surface, visible);
        typeCharacters(editor, ' **bold**');
        assertEqual(control.value, expected,
            `typing markdown after escaped text must preserve ${raw}`);
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
        assertEqual(editor.surface.querySelector('em, code, a'), null,
            `escaped literal text from ${raw} must stay literal`);
        assertTrue(editor.surface.textContent.startsWith(visible));
    }
}

export function testHorizontalRulesInListsCreateValidDom(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- item');
    placeCaretInText(editor.surface, 'item');
    typeCharacters(editor, '---');
    assertEqual(control.value, '- item\n\n---\n\n',
        'typing --- in a list item must create a horizontal rule outside the list');
    assertEqual(editor.surface.querySelector('ul hr'), null);
    assertEqual(editor.surface.querySelector('ul')?.nextElementSibling?.tagName, 'HR');
    insertSurfaceText(editor, 'below');
    assertEqual(control.value, '- item\n\n---\n\nbelow');
    assertEqual(editor.surface.querySelector('hr.wysiwyg-hr')?.nextElementSibling?.textContent, 'below');

    editor.setValue('- item');
    placeCaretInText(editor.surface, 'item', 'start');
    typeCharacters(editor, '---');
    assertEqual(control.value, '---\n\nitem',
        'typing --- at the start of a list item must preserve the item text');
    assertEqual(editor.surface.querySelector('hr.wysiwyg-hr')?.nextElementSibling?.textContent, 'item');

    editor.setValue('- abcd');
    placeCaretAtOffset(editor.surface, 'abcd', 2);
    typeCharacters(editor, '---');
    assertEqual(control.value, '- ab\n\n---\n\ncd',
        'typing --- in the middle of a list item must split around the rule');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'ab');
    assertEqual(editor.surface.querySelector('hr.wysiwyg-hr')?.nextElementSibling?.textContent, 'cd');

    editor.setValue('- one\n- two');
    placeCaretInText(editor.surface, 'one');
    clickCommand(editor, 'horizontal-rule');
    assertEqual(control.value, '- one\n- two\n\n---\n\n',
        'the horizontal line button in a list must insert the rule outside the list');
    assertEqual(editor.surface.querySelector('ul hr, ul p'), null);
    assertEqual([...editor.surface.children].map((child) => child.tagName).join('|'), 'UL|HR|P');
    insertSurfaceText(editor, 'after');
    assertEqual(control.value, '- one\n- two\n\n---\n\nafter',
        'the caret must move to the trailing editable paragraph after the rule');
}

export function testEmptyNestedListItemEnterLeavesListMode(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- parent\n  - ');
    const nestedItem = editor.surface.querySelector('ul ul li');
    assertTrue(nestedItem !== null, 'the fixture should contain an empty nested list item');
    placeCaretInBlock(nestedItem);
    pressKey(editor.surface, 'Enter');
    assertEqual(editor.surface.querySelector('ul ul'), null,
        'the empty nested list must be removed after leaving it');
    assertEqual(editor.surface.querySelector('ul li p'), null,
        'the trailing paragraph must not be inserted inside the list');
    insertSurfaceText(editor, 'plain');
    assertEqual(control.value, '- parent\n\nplain',
        'typing after leaving an empty nested item must create a normal paragraph');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'parent');
    assertEqual(editor.surface.querySelector('ul')?.nextElementSibling?.textContent, 'plain');

    editor.setValue('- \n  - ');
    const emptyNested = editor.surface.querySelector('ul ul li');
    placeCaretInBlock(emptyNested);
    pressKey(editor.surface, 'Enter');
    assertEqual(editor.surface.querySelector('ul'), null,
        'leaving the only empty nested item must remove the now-empty outer list');
    insertSurfaceText(editor, 'plain');
    assertEqual(control.value, 'plain');
}

export function testToolbarInlineFormatsDoNotSetNullClass(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello world');
    const cases = [
        ['bold', 'strong', '**world**'],
        ['italic', 'em', '*world*'],
        ['underline', 'u', '__world__'],
        ['strikethrough', 's', '~~world~~'],
    ];
    for (const [command, selector, expected] of cases) {
        editor.setValue('hello world');
        selectText(editor.surface, 'world');
        clickCommand(editor, command);
        const formatted = editor.surface.querySelector(selector);
        assertTrue(formatted !== null, `${command} should create ${selector}`);
        assertFalse(formatted.hasAttribute('class'),
            `${command} must not add a class attribute or class="null"`);
        assertEqual(formatted.className, '');
        assertEqual(control.value, `hello ${expected}`);
    }
}

export function testToolbarStaysClearOfFieldLabelsAtTaskPanelWidth(fixture) {
    const panel = document.createElement('aside');
    panel.className = 'project-task-panel';
    panel.style.position = 'static';
    panel.style.width = '430px';
    panel.style.minWidth = '430px';
    panel.style.maxHeight = 'none';
    panel.style.overflow = 'visible';

    const field = document.createElement('div');
    field.className = 'field';
    const descriptionLabel = document.createElement('label');
    descriptionLabel.className = 'field-label';
    descriptionLabel.setAttribute('for', 'task-panel-description');
    descriptionLabel.textContent = 'Description';
    const descriptionControl = document.createElement('textarea');
    descriptionControl.className = 'field-input';
    descriptionControl.id = 'task-panel-description';
    descriptionControl.value = 'text';
    field.append(descriptionLabel, descriptionControl);
    panel.append(field);

    const commentForm = document.createElement('form');
    commentForm.className = 'project-task-inline-form project-task-comment-form';
    const commentLabel = document.createElement('label');
    commentLabel.className = 'field-label';
    commentLabel.setAttribute('for', 'task-panel-comment');
    commentLabel.textContent = 'Add a comment';
    const commentControl = document.createElement('textarea');
    commentControl.className = 'field-input';
    commentControl.id = 'task-panel-comment';
    commentControl.value = 'text';
    commentForm.append(commentLabel, commentControl);
    panel.append(commentForm);
    fixture.append(panel);

    const labelRectBefore = descriptionLabel.getBoundingClientRect();
    const descriptionEditor = attachWysiwygEditor(descriptionControl);
    const commentEditor = attachWysiwygEditor(commentControl);
    const labelRectAfter = descriptionLabel.getBoundingClientRect();
    assertTrue(Math.abs(labelRectBefore.top - labelRectAfter.top) <= 0.5
        && Math.abs(labelRectBefore.height - labelRectAfter.height) <= 0.5,
    'attaching the editor at 430px must not shift the field label geometry');

    for (const [editor, label] of [
        [descriptionEditor, descriptionLabel],
        [commentEditor, commentLabel],
    ]) {
        const labelRange = document.createRange();
        labelRange.selectNodeContents(label);
        const labelTextRect = labelRange.getBoundingClientRect();
        const toolbarRect = editor.toolbar.getBoundingClientRect();
        const surfaceRect = editor.surface.getBoundingClientRect();
        const wrapperRect = editor.element.getBoundingClientRect();
        assertTrue(labelTextRect.width > 0 && toolbarRect.height > 0,
            'the label text and toolbar must be laid out');
        assertTrue(toolbarRect.bottom <= surfaceRect.top + 0.5,
            'the toolbar must remain outside/above the edit surface at 430px');
        assertTrue(Math.abs(wrapperRect.height - surfaceRect.height) <= 1,
            'the toolbar must not add flow height at 430px');
        assertTrue(toolbarRect.left >= labelTextRect.right + 0.5,
            `the toolbar (left ${toolbarRect.left}) must stay clear of the ${label.textContent} label text (right ${labelTextRect.right})`);
    }
}

export function testLabelsFocusSurfaceAndValidationStateMirrors(fixture) {
    const field = document.createElement('div');
    field.className = 'field';
    const label = document.createElement('label');
    label.className = 'field-label';
    label.setAttribute('for', 'field-description-test');
    label.textContent = 'Description';
    const control = document.createElement('textarea');
    control.id = 'field-description-test';
    control.name = 'description';
    control.value = 'Text';
    const errorElement = document.createElement('p');
    errorElement.className = 'field-error';
    errorElement.hidden = true;
    field.append(label, control, errorElement);
    const editor = attachWysiwygEditor(control);
    fixture.append(field);
    try {
        assertEqual(editor.surface.id, 'field-description-test-wysiwyg');
        assertEqual(label.getAttribute('for'), editor.surface.id);
        label.click();
        assertEqual(document.activeElement, editor.surface,
            'clicking the field label should focus the visible edit surface');
        assertFalse(document.activeElement === control,
            'clicking the field label must not focus the hidden control');

        setFieldErrors(
            {description: {input: control, errorElement}},
            {description: 'Too long.'},
        );
        assertEqual(editor.surface.getAttribute('aria-invalid'), 'true');
        assertTrue(errorElement.id !== '', 'the error message should receive an id for association');
        assertTrue((editor.surface.getAttribute('aria-describedby') ?? '').split(' ').includes(errorElement.id),
            'the surface should reference its error message via aria-describedby');
        assertEqual(errorElement.textContent, 'Too long.');

        setFieldErrors(
            {description: {input: control, errorElement}},
            {description: null},
        );
        assertFalse(editor.surface.hasAttribute('aria-invalid'),
            'clearing the error should clear aria-invalid on the surface');
        assertTrue(errorElement.hidden);
    } finally {
        editor.destroy();
    }
}

export function testSurfaceMaxlengthLimitsTypedContent(fixture) {
    const control = document.createElement('textarea');
    control.setAttribute('maxlength', '5');
    control.value = '';
    fixture.append(control);
    const editor = attachWysiwygEditor(control);
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '123456');
        assertEqual(editor.surface.textContent, '12345');
        assertEqual(control.value, '12345', 'maxlength should constrain typed surface content');
        insertSurfaceText(editor, '7');
        assertEqual(editor.surface.textContent, '12345');
        assertEqual(control.value, '12345');
    } finally {
        editor.destroy();
    }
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

    editor.setValue('abc');
    placeCaretInText(editor.surface, 'abc', 'start');
    insertSurfaceText(editor, '---');
    assertEqual(control.value, '---\n\nabc', 'a rule at the start must preserve following text');
    assertEqual(editor.surface.querySelector('hr.wysiwyg-hr')?.nextElementSibling?.textContent, 'abc');
    assertEqual(editor.surface.textContent.includes('abc'), true);

    editor.setValue('abcd');
    placeCaretAtOffset(editor.surface, 'abcd', 2);
    insertSurfaceText(editor, '---');
    assertEqual(control.value, 'ab\n\n---\n\ncd', 'a rule in the middle must split the paragraph');
    assertEqual(editor.surface.children[0].textContent, 'ab');
    assertEqual(editor.surface.children[1].tagName, 'HR');
    assertEqual(editor.surface.children[2].textContent, 'cd');

    editor.setValue('abc');
    placeCaretInText(editor.surface, 'abc');
    insertSurfaceText(editor, '---');
    assertEqual(control.value, 'abc\n\n---\n\n', 'a rule at the end must preserve preceding text');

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

export async function testPreservedTaskPanelRefreshRestoresSurfaceFocusAndSelection(fixture) {
    let detail = taskDetail({description: 'Alpha beta gamma'});
    const {panel, restore} = await mountPanel(fixture, (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            detail = taskDetail({
                description: detail.description,
                projects: [
                    ...detail.projects,
                    taskProject({
                        projectId: 2,
                        projectName: 'Beta',
                        slug: 'beta',
                        projectIdValue: 'BET-101',
                        stateId: 21,
                        stateName: 'TODO',
                        stateKind: 'todo',
                        position: 2,
                        states: [{id: 21, name: 'TODO', kind: 'todo', position: 2}],
                    }),
                ],
            });
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            detail = {...detail, ...body, revision: body.revision + 1};
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const oldSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
        assertTrue(oldSurface !== null);
        const addProject = panel.element.querySelector('.project-task-project-add');
        if (addProject.getAttribute('aria-expanded') !== 'true') {
            addProject.click();
        }
        const projectForm = panel.element.querySelector('.project-task-project-form');
        assertTrue(projectForm !== null && !projectForm.hidden);
        selectText(oldSurface, 'beta');
        assertEqual(document.activeElement, oldSurface);
        projectForm.querySelector('input[name="projectId"]').value = '2';
        projectForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        const newSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
        assertTrue(newSurface !== null && newSurface !== oldSurface,
            'the membership refresh should rebuild the description editor');
        assertEqual(document.activeElement, newSurface,
            'a preserved refresh should restore focus to the rebuilt edit surface');
        assertEqual(window.getSelection().toString(), 'beta',
            'a preserved refresh should restore the surface selection');
        assertTrue(newSurface.textContent.includes('Alpha beta gamma'));
    } finally {
        restore();
    }
}

export async function testPreservedTaskPanelRefreshRestoresBlockAwareCaret(fixture) {
    let detail = taskDetail({description: 'first\n\nsecond'});
    const {panel, restore} = await mountPanel(fixture, (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            detail = taskDetail({
                description: detail.description,
                projects: [
                    ...detail.projects,
                    taskProject({
                        projectId: 2,
                        projectName: 'Beta',
                        slug: 'beta',
                        projectIdValue: 'BET-101',
                        stateId: 21,
                        stateName: 'TODO',
                        stateKind: 'todo',
                        position: 2,
                        states: [{id: 21, name: 'TODO', kind: 'todo', position: 2}],
                    }),
                ],
            });
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const oldSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
        assertTrue(oldSurface !== null);
        const addProject = panel.element.querySelector('.project-task-project-add');
        if (addProject.getAttribute('aria-expanded') !== 'true') {
            addProject.click();
        }
        const projectForm = panel.element.querySelector('.project-task-project-form');
        assertTrue(projectForm !== null && !projectForm.hidden);
        placeCaretInText(oldSurface, 'second', 'start');
        projectForm.querySelector('input[name="projectId"]').value = '2';
        projectForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        const newSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
        assertTrue(newSurface !== null && newSurface !== oldSurface);
        assertEqual(document.activeElement, newSurface);
        const range = window.getSelection().getRangeAt(0);
        assertEqual(range.startContainer.nodeValue, 'second',
            'preserved refresh must restore the caret into the second paragraph');
        assertEqual(range.startOffset, 0);
        insertSurfaceText({surface: newSurface}, 'X');
        const description = panel.element.querySelector('textarea[name="description"]');
        assertEqual(description.value, 'first\n\nXsecond');
    } finally {
        restore();
    }
}

export function testInlineFormatWhitespaceEdgeToggleAndOverlapRoundTrip(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const formats = [
        ['bold', '**hello world**', '**hello** world', 'hello **world**', 'strong'],
        ['italic', '*hello world*', '*hello* world', 'hello *world*', 'em'],
        ['underline', '__hello world__', '__hello__ world', 'hello __world__', 'u'],
        ['strikethrough', '~~hello world~~', '~~hello~~ world', 'hello ~~world~~', 's'],
        ['spoiler', '||hello world||', '||hello|| world', 'hello ||world||', '.wysiwyg-spoiler'],
    ];
    for (const [command, raw, leadingExpected, trailingExpected, selector] of formats) {
        editor.setValue(raw);
        selectRangeAcross(editor.surface, 'hello world', 5, 'hello world', 11);
        clickCommand(editor, command);
        assertEqual(control.value, leadingExpected,
            `${command} toggle-off with a leading space must move the space outside the markers`);
        editor.setValue(control.value);
        assertEqual(editor.surface.querySelector(selector)?.textContent, 'hello');

        editor.setValue(raw);
        selectRangeAcross(editor.surface, 'hello world', 0, 'hello world', 6);
        clickCommand(editor, command);
        assertEqual(control.value, trailingExpected,
            `${command} toggle-off with a trailing space must move the space outside the markers`);
        editor.setValue(control.value);
        assertEqual(editor.surface.querySelector(selector)?.textContent, 'world');
        assertEqual(editor.surface.textContent, 'hello world');
    }

    editor.setValue('abcde fghij');
    selectRangeAcross(editor.surface, 'abcde fghij', 4, 'abcde fghij', 8);
    clickCommand(editor, 'italic');
    assertEqual(control.value, 'abcd*e fg*hij');
    selectRangeAcross(editor.surface, 'e fg', 1, 'hij', 2);
    clickCommand(editor, 'inline-code');
    assertEqual(control.value, 'abcd*e* `fghi`j');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('em')?.textContent, 'e');
    assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'fghi');
    assertEqual(editor.surface.textContent, 'abcde fghij');

    for (const [command, marker] of [
        ['underline', '__'],
        ['strikethrough', '~~'],
        ['spoiler', '||'],
    ]) {
        editor.setValue('abcde fghij');
        selectRangeAcross(editor.surface, 'abcde fghij', 4, 'abcde fghij', 8);
        clickCommand(editor, command);
        selectRangeAcross(editor.surface, 'e fg', 1, 'hij', 2);
        clickCommand(editor, 'inline-code');
        assertEqual(control.value, `abcd${marker}e${marker} \`fghi\`j`);
        editor.setValue(control.value);
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'fghi');
        assertEqual(editor.surface.textContent, 'abcde fghij');
    }
}

export function testNestedListBlockCommandsPreserveOrderFromNestedAndParagraphStarts(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    editor.setValue('- one\n  - nested a\n  - nested b\n- two');
    selectAcross(editor.surface, 'nested', 'b');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '- one\n\n> nested a\n>\n> nested b\n\n- two');
    assertEqual([...editor.surface.children].map((node) => node.tagName).join('|'),
        'UL|BLOCKQUOTE|UL');

    editor.setValue('- one\n  - nested a\n  - nested b\n- two');
    selectAcross(editor.surface, 'nested', 'b');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '- one\n\n```\nnested a\nnested b\n```\n\n- two');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, 'nested a\nnested b');

    editor.setValue('one\n\n- two\n  - nested');
    selectAcross(editor.surface, 'one', 'two');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '> one\n>\n> two\n\n- \n  - nested');
    assertEqual(editor.surface.querySelector('ul ul li')?.textContent, 'nested');

    editor.setValue('one\n\n- two\n  - nested');
    selectAcross(editor.surface, 'one', 'two');
    clickCommand(editor, 'code-block');
    assertEqual(control.value, '```\none\ntwo\n```\n\n- \n  - nested');
    assertEqual(editor.surface.querySelector('ul ul li')?.textContent, 'nested');
}

export function testMultiBlockPasteInsideListItemSplitsAtCaret(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    editor.setValue('- one two');
    placeCaretInText(editor.surface, 'one', 'end');
    pasteIntoEditor(editor, 'a\n\nb');
    assertEqual(control.value, '- one\n\na\n\nb\n\n- two');
    assertEqual([...editor.surface.children].map((node) => node.tagName).join('|'), 'UL|P|P|UL');
    assertEqual([...editor.surface.querySelectorAll('ul > li')].map((li) => li.textContent).join('|'),
        'one|two');

    editor.setValue('- one two');
    placeCaretInText(editor.surface, 'one', 'start');
    pasteIntoEditor(editor, 'a\n\nb');
    assertEqual(control.value, 'a\n\nb\n\n- one two');

    editor.setValue('- one two');
    placeCaretInText(editor.surface, 'two', 'end');
    pasteIntoEditor(editor, 'a\n\nb');
    assertEqual(control.value, '- one two\n\na\n\nb');

    editor.setValue('- parent\n  - one two\n- two');
    placeCaretInText(editor.surface, 'one', 'end');
    pasteIntoEditor(editor, 'a\n\nb');
    assertEqual(control.value, '- parent\n  - one\n\na\n\nb\n\n- \n  - two\n- two');
    assertEqual([...editor.surface.querySelectorAll('ul ul li')].map((li) => li.textContent).join('|'),
        'one|two');
}

export function testTypedFenceTokensCreateRoundTrippingCodeBlock(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    placeCaretInBlock(editor.surface.querySelector('p'));
    typeCharacters(editor, '```');
    assertEqual(editor.surface.querySelector('pre, code'), null,
        'an unmatched fence must stay literal');
    assertEqual(control.value, '\\`\\`\\`');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'code');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, '```');
    assertEqual(control.value, '```\ncode\n```\n\n');
    assertEqual(editor.surface.querySelector('pre.wysiwyg-code-block code')?.textContent, 'code');
    assertEqual(editor.surface.querySelector('p code'), null,
        'typed fences must not leave an inline code-block element inside a paragraph');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('pre.wysiwyg-code-block code')?.textContent, 'code');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    typeCharacters(editor, '```code```');
    assertEqual(control.value, '```\ncode\n```\n\n');
    assertEqual(editor.surface.querySelector('pre.wysiwyg-code-block code')?.textContent, 'code');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('pre.wysiwyg-code-block code')?.textContent, 'code');
}

export function testShiftEnterInHeadingPreservesLineBreakAndRoundTrip(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '# Head');
    placeCaretInText(editor.surface, 'Head', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'X');
    assertEqual(control.value, '# Head\n\nX');
    assertEqual(editor.surface.querySelector('.wysiwyg-heading')?.textContent, 'Head');
    assertEqual(editor.surface.querySelectorAll('.wysiwyg-paragraph').length, 1);
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('.wysiwyg-heading')?.textContent, 'Head');
    assertEqual(editor.surface.querySelector('.wysiwyg-paragraph')?.textContent, 'X');

    editor.setValue('# Head');
    placeCaretAtOffset(editor.surface, 'Head', 2);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'X');
    assertEqual(control.value, '# He\n\nXad');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('.wysiwyg-heading')?.textContent, 'He');
    assertEqual(editor.surface.querySelector('.wysiwyg-paragraph')?.textContent, 'Xad');
}

export async function testPreservedTaskPanelRefreshRestoresLiveMarkdownCaretBoundaries(fixture) {
    {
        const {panel, restore} = await mountPreservedDescriptionPanel(fixture, 'hello world');
        try {
            const oldSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
            assertTrue(oldSurface !== null);
            const addProject = panel.element.querySelector('.project-task-project-add');
            if (addProject.getAttribute('aria-expanded') !== 'true') {
                addProject.click();
            }
            const projectForm = panel.element.querySelector('.project-task-project-form');
            assertTrue(projectForm !== null && !projectForm.hidden);
            const oldEditor = getWysiwygEditor(panel.element.querySelector('textarea[name="description"]'));
            placeCaretInText(oldSurface, 'world', 'start');
            typeCharacters(oldEditor, '**big**');
            assertEqual(panel.element.querySelector('textarea[name="description"]').value,
                'hello **big**world');
            projectForm.querySelector('input[name="projectId"]').value = '2';
            projectForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
            await settle();
            const newSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
            assertTrue(newSurface !== null && newSurface !== oldSurface);
            assertEqual(document.activeElement, newSurface);
            const range = window.getSelection().getRangeAt(0);
            assertEqual(range.startContainer.nodeValue, 'world');
            assertEqual(range.startOffset, 0);
            insertSurfaceText({surface: newSurface}, 'X');
            assertEqual(panel.element.querySelector('textarea[name="description"]').value,
                'hello **big**Xworld');
        } finally {
            restore();
        }
    }
    {
        const {panel, restore} = await mountPreservedDescriptionPanel(fixture, 'hello');
        try {
            const oldSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
            assertTrue(oldSurface !== null);
            const addProject = panel.element.querySelector('.project-task-project-add');
            if (addProject.getAttribute('aria-expanded') !== 'true') {
                addProject.click();
            }
            const projectForm = panel.element.querySelector('.project-task-project-form');
            assertTrue(projectForm !== null && !projectForm.hidden);
            const oldEditor = getWysiwygEditor(panel.element.querySelector('textarea[name="description"]'));
            placeCaretInText(oldSurface, 'hello', 'end');
            typeCharacters(oldEditor, ' **big**');
            assertEqual(panel.element.querySelector('textarea[name="description"]').value,
                'hello **big**');
            projectForm.querySelector('input[name="projectId"]').value = '2';
            projectForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
            await settle();
            const newSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
            assertTrue(newSurface !== null && newSurface !== oldSurface);
            assertEqual(document.activeElement, newSurface);
            const range = window.getSelection().getRangeAt(0);
            assertTrue(range.startContainer.nodeType === Node.TEXT_NODE
                && range.startContainer.parentElement === newSurface.querySelector('p')
                && !newSurface.querySelector('strong').contains(range.startContainer),
                'the caret must restore into a plain text node outside the bold wrapper');
            insertSurfaceText({surface: newSurface}, 'X');
            assertEqual(panel.element.querySelector('textarea[name="description"]').value,
                'hello **big**X');
            assertEqual(newSurface.querySelector('strong')?.textContent, 'big');
        } finally {
            restore();
        }
    }
}

export function testFormattingWhitespaceNormalizationKeepsCaretVisibleAndCorrect(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const cases = [
        ['**bold**', 'bold', '**bold** X', '**bold**'],
        ['*it*', 'it', '*it* X', '*it*'],
        ['_it_', 'it', '_it_ X', '_it_'],
        ['__u__', 'u', '__u__ X', '__u__'],
        ['~~s~~', 's', '~~s~~ X', '~~s~~'],
        ['||sp||', 'sp', '||sp|| X', '||sp||'],
    ];
    for (const [raw, needle, expectedTyped, expectedAfterBackspace] of cases) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        typeCharacters(editor, ' X');
        assertEqual(control.value, expectedTyped,
            `typing after a space at the end of ${raw} must keep the caret after the space`);
        assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0,
            `typing after ${raw} must leave a visible caret`);

        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        typeCharacters(editor, ' ');
        assertEqual(control.value, `${raw} `);
        editor.surface.focus();
        document.execCommand('delete');
        assertEqual(control.value, expectedAfterBackspace,
            `Backspace after the trailing space on ${raw} must remove the space, not formatted text`);
    }

    editor.setValue('bold');
    selectText(editor.surface, 'bold');
    clickCommand(editor, 'bold');
    placeCaretInText(editor.surface, 'bold', 'end');
    typeCharacters(editor, ' X');
    assertEqual(control.value, '**bold** X',
        'toolbar-created formatting must keep the caret after a trailing space');

    editor.setValue('**hello world**');
    placeCaretInText(editor.surface, 'world', 'end');
    pressKey(editor.surface, 'Backspace', {ctrlKey: true});
    assertEqual(control.value, '**hello** ');
    assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0,
        'Ctrl+Backspace at the end of formatted text must leave a visible caret');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '**hello** X',
        'Ctrl+Backspace must keep the caret at the deletion boundary, not at the start of the word');

    editor.setValue('**hello world** tail');
    placeCaretInText(editor.surface, 'world', 'end');
    pressKey(editor.surface, 'Backspace', {ctrlKey: true});
    typeCharacters(editor, 'X');
    assertEqual(control.value, '**hello** X tail',
        'Ctrl+Backspace before trailing text must keep typing at the deletion boundary');

    editor.setValue('**hello world**');
    selectText(editor.surface, 'hello');
    editor.surface.focus();
    document.execCommand('delete');
    assertEqual(control.value, ' **world**');
    assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0,
        'deleting the leading formatted word must leave a visible caret before the moved space');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'X **world**',
        'typing after deleting the leading formatted word must stay before the moved space');

    editor.setValue('**hello world**');
    placeCaretInText(editor.surface, 'hello', 'start');
    pressKey(editor.surface, 'Delete', {ctrlKey: true});
    assertEqual(control.value, ' **world**');
    assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0,
        'Ctrl+Delete at the start of formatted text must leave a visible caret');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'X **world**');
}

export function testToolbarNestedAndAdjacentFormatsRoundTrip(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const selectDomRange = (startNode, startOffset, endNode, endOffset) => {
        editor.surface.focus();
        const range = document.createRange();
        range.setStart(startNode, startOffset);
        range.setEnd(endNode, endOffset);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
    };
    const selectAllVisible = () => {
        const walker = document.createTreeWalker(editor.surface, NodeFilter.SHOW_TEXT);
        const nodes = [];
        while (walker.nextNode()) {
            if (walker.currentNode.nodeValue.replaceAll('\u200b', '') !== '') {
                nodes.push(walker.currentNode);
            }
        }
        const last = nodes[nodes.length - 1];
        selectDomRange(nodes[0], 0, last, last.nodeValue.length);
    };

    editor.setValue('abcdef');
    selectRangeAcross(editor.surface, 'abcdef', 2, 'abcdef', 4);
    clickCommand(editor, 'italic');
    selectText(editor.surface, 'ef');
    clickCommand(editor, 'bold');
    assertEqual(control.value, 'ab*cd***ef**');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('em')?.textContent, 'cd');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'ef');
    assertEqual(editor.surface.textContent, 'abcdef');

    editor.setValue('abcde');
    selectRangeAcross(editor.surface, 'abcde', 1, 'abcde', 3);
    clickCommand(editor, 'italic');
    selectText(editor.surface, 'de');
    clickCommand(editor, 'bold');
    assertEqual(control.value, 'a*bc***de**');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('em')?.textContent, 'bc');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'de');
    assertEqual(editor.surface.textContent, 'abcde');

    editor.setValue('fgh');
    selectRangeAcross(editor.surface, 'fgh', 0, 'fgh', 2);
    clickCommand(editor, 'bold');
    selectDomRange(editor.surface.querySelector('strong').firstChild, 0,
        findTextNode(editor.surface, 'h').node, findTextNode(editor.surface, 'h').index + 1);
    clickCommand(editor, 'italic');
    assertEqual(control.value, '_**fg**h_');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('em > strong')?.textContent, 'fg');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'fgh');
    assertEqual(editor.surface.textContent, 'fgh');

    editor.setValue('fgh');
    selectRangeAcross(editor.surface, 'fgh', 0, 'fgh', 3);
    clickCommand(editor, 'italic');
    selectRangeAcross(editor.surface, 'fgh', 0, 'fgh', 2);
    clickCommand(editor, 'bold');
    assertEqual(control.value, '_**fg**h_');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('em > strong')?.textContent, 'fg');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'fgh');

    editor.setValue('ghi');
    selectRangeAcross(editor.surface, 'ghi', 0, 'ghi', 2);
    clickCommand(editor, 'bold');
    selectDomRange(editor.surface.querySelector('strong').firstChild, 1,
        findTextNode(editor.surface, 'i').node, findTextNode(editor.surface, 'i').index + 1);
    clickCommand(editor, 'italic');
    selectAllVisible();
    clickCommand(editor, 'strikethrough');
    assertEqual(control.value, '~~**g**_**h**i_~~');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('s > strong')?.textContent, 'g');
    assertEqual(editor.surface.querySelector('s em > strong')?.textContent, 'h');
    assertEqual(editor.surface.querySelector('s em')?.textContent, 'hi');
    assertEqual(editor.surface.textContent, 'ghi');

    editor.setValue('afgh');
    selectRangeAcross(editor.surface, 'afgh', 1, 'afgh', 3);
    clickCommand(editor, 'bold');
    selectDomRange(editor.surface.querySelector('strong').firstChild, 0,
        findTextNode(editor.surface, 'h').node, findTextNode(editor.surface, 'h').index + 1);
    clickCommand(editor, 'italic');
    assertEqual(control.value, 'a***fg**h*');
    editor.setValue(control.value);
    assertEqual(editor.surface.querySelector('em > strong')?.textContent, 'fg');
    assertEqual(editor.surface.querySelector('em')?.textContent, 'fgh');
    assertEqual(editor.surface.textContent, 'afgh');
}

export function testMultiItemListPastePlacesCaretAtLastPastedItem(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const resetEmpty = () => {
        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
    };
    for (const [pasted, expectedAfterTyping] of [
        ['- one\n- two', '- one\n- twoX'],
        ['1. one\n2. two', '1. one\n2. twoX'],
        ['- one\n  - nested\n- two', '- one\n  - nested\n- twoX'],
    ]) {
        resetEmpty();
        pasteIntoEditor(editor, pasted);
        assertEqual(control.value, pasted);
        const range = window.getSelection().getRangeAt(0);
        assertEqual(range.startContainer.nodeValue, 'two');
        assertEqual(range.startOffset, 3,
            `pasting ${JSON.stringify(pasted)} must place the caret at the end of the last item`);
        typeCharacters(editor, 'X');
        assertEqual(control.value, expectedAfterTyping);
    }

    editor.setValue('- one');
    placeCaretInText(editor.surface, 'one');
    pasteIntoEditor(editor, '- a\n- b');
    assertEqual(control.value, '- one\n\n- a\n- b');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- one\n\n- a\n- bX',
        'pasting a list into a list item must place the caret at the end of the last pasted item');
}

export function testRepeatedShiftEnterKeepsSinglePlaceholderAndMatchingHeight(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'b');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, 'a\nb\\\n');
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 1,
        'repeated Shift+Enter must leave only one trailing placeholder break');
    const afterSecondShiftEnterHeight = editor.surface.getBoundingClientRect().height;
    typeCharacters(editor, 'c');
    assertEqual(control.value, 'a\nb\nc');
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 1);
    const threeLineHeight = editor.surface.getBoundingClientRect().height;
    assertTrue(Math.abs(threeLineHeight - afterSecondShiftEnterHeight) <= 1,
        'typing on the line after Shift+Enter must fill the existing line');
    editor.setValue(control.value);
    assertTrue(Math.abs(threeLineHeight - editor.surface.getBoundingClientRect().height) <= 1,
        'live Shift+Enter height must match the rendered raw value');
    const reloadedHeight = editor.surface.getBoundingClientRect().height;
    editor.setValue('a\nb\nc');
    placeCaretInText(editor.surface, 'c', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 1,
        'a third Shift+Enter must still keep a single placeholder break');
    assertTrue(editor.surface.getBoundingClientRect().height > reloadedHeight + 10,
        'each Shift+Enter must add only one visual line');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'L1');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'L2');
    assertEqual(editor.surface.querySelectorAll('blockquote p br[data-wysiwyg-placeholder]').length, 1,
        'repeated Shift+Enter inside a blockquote must keep one placeholder break');
    assertEqual(editor.surface.querySelector('blockquote p')?.textContent, 'quoteL1L2');

    editor.setValue('- one');
    placeCaretInText(editor.surface, 'one', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'L1');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'L2');
    assertEqual(editor.surface.querySelectorAll('ul > li br[data-wysiwyg-placeholder]').length, 1,
        'repeated Shift+Enter inside a list item must keep one placeholder break');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'oneL1L2');
    assertTrue(control.value.includes('- one\n  L1\n  L2'));
}

export function testEnterCreatesSuccessiveNewlines(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertVisibleCaret = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `${label} must leave a visible caret`);
    };

    placeCaretInBlock(editor.surface.querySelector('p'));
    pressKey(editor.surface, 'Enter');
    assertEqual(editor.surface.querySelectorAll('p').length, 2,
        'Enter in an empty field must add a second editable paragraph');
    assertEqual(control.value, '\n\n', 'Enter in an empty field must create a blank line');
    assertVisibleCaret('Enter in an empty field');
    typeCharacters(editor, 'abc');
    assertEqual(control.value, '\n\nabc');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'), '|abc');
    assertHeightParity('empty-field Enter followed by typing');

    editor.setValue('hi');
    placeCaretInText(editor.surface, 'hi', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, 'hi\n\n');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, 'hi\n\n\n\n',
        'successive Enter presses must create multiple successive newlines');
    assertTrue(editor.surface.querySelectorAll('p').length >= 3);
    assertVisibleCaret('successive Enter presses');
    const repeatedHeight = editor.surface.getBoundingClientRect().height;
    editor.setValue(control.value);
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'),
        'hi||', 'multiple successive newlines must round-trip through the parser');
    assertTrue(Math.abs(repeatedHeight - editor.surface.getBoundingClientRect().height) <= 1,
        'multiple successive newlines must keep their rendered height');

    editor.setValue('hi');
    placeCaretInText(editor.surface, 'hi', 'end');
    pressKey(editor.surface, 'Enter');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'hi\n\n\n\nX');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'),
        'hi||X', 'typing after successive Enter presses must stay in the final paragraph');
    assertHeightParity('successive Enter presses followed by typing');
}

export function testToolbarFormattingWhitespaceAroundInlineCodeIsIgnored(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'a `b` cd');
    const commands = ['bold', 'italic', 'underline', 'strikethrough', 'spoiler', 'inline-code'];
    for (const command of commands) {
        editor.setValue('a `b` cd');
        const paragraph = editor.surface.querySelector('p');
        const startNode = paragraph.firstChild;
        const endNode = paragraph.lastChild;
        const range = document.createRange();
        range.setStart(startNode, 1);
        range.setEnd(endNode, 1);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
        clickCommand(editor, command);
        assertEqual(control.value, 'a `b` cd',
            `${command} over boundary whitespace around inline code must not change raw markdown`);
        const code = editor.surface.querySelector('code.wysiwyg-inline-code');
        assertEqual(code?.textContent, 'b');
        assertEqual(code?.querySelector('strong, em, u, s, .wysiwyg-spoiler'), null,
            `${command} must not create formatting inside inline code`);
        const button = editor.element.querySelector(`[data-wysiwyg-command="${command}"]`);
        assertEqual(button?.getAttribute('aria-pressed'), 'false',
            `${command} must not remain active after ignoring an inline-code selection`);
    }
}

export function testIntrawordUnderscoresRemainLiteralBeforeAsterisks(fixture) {
    const literalBold = renderContainer('a_**b**_');
    assertEqual(literalBold.querySelector('em'), null,
        'intraword underscores before bold must stay literal');
    assertEqual(literalBold.querySelector('strong')?.textContent, 'b');
    assertEqual(literalBold.textContent, 'a_b_');

    const literalItalic = renderContainer('hello_*world*_');
    assertEqual(literalItalic.querySelector('strong'), null);
    assertEqual(literalItalic.querySelector('em')?.textContent, 'world');
    assertEqual(literalItalic.textContent, 'hello_world_');

    const nested = renderContainer('a***fg**h*');
    assertEqual(nested.querySelector('em > strong')?.textContent, 'fg');
    assertEqual(nested.querySelector('em')?.textContent, 'fgh');
    assertEqual(nested.textContent, 'afgh');
}

export function testEnterInListItemBeforeSpaceTrimsBoundaryWhitespace(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    for (const [raw, expected] of [
        ['- one two', '- one\n- two'],
        ['1. one two', '1. one\n2. two'],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, 'one', 'end');
        pressKey(editor.surface, 'Enter');
        assertEqual(control.value, expected,
            'splitting a list item before a space must trim the leading boundary space');
        assertEqual([...editor.surface.querySelectorAll('li')].map((li) => li.textContent).join('|'),
            'one|two');
        editor.setValue(control.value);
        assertEqual([...editor.surface.querySelectorAll('li')].map((li) => li.textContent).join('|'),
            'one|two', 'the saved list markdown must round-trip the visible item text');
    }
}

export function testBackspaceAfterShiftEnterRemovesLineBreak(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const cases = [
        ['hi', 'hi', 'hi', 'hiX'],
        ['> quote', 'quote', '> quote\n\n', '> quoteX\n\n'],
        ['- one', 'one', '- one', '- oneX'],
        ['- parent\n  - child', 'child', '- parent\n  - child', '- parent\n  - childX'],
    ];
    for (const [raw, needle, expectedAfterBackspace, expectedAfterTyping] of cases) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertTrue(editor.surface.querySelector('br[data-wysiwyg-placeholder]') !== null);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, expectedAfterBackspace,
            `Backspace after Shift+Enter in ${JSON.stringify(raw)} must remove the line break, not text`);
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            'Backspace after Shift+Enter must leave a visible caret on the previous line');
        typeCharacters(editor, 'X');
        assertEqual(control.value, expectedAfterTyping,
            'typing after Backspace must continue on the previous line');
    }

    editor.setValue('hi');
    placeCaretInText(editor.surface, 'hi', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Backspace');
    editor.surface.focus();
    document.execCommand('delete');
    assertEqual(control.value, 'h',
        'a second Backspace after removing the line break must delete the previous character normally');

    editor.setValue('hi');
    placeCaretInText(editor.surface, 'hi', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, 'hi\\\n',
        'Backspace after repeated Shift+Enter must remove only the last line break');
    let repeatedRange = window.getSelection().getRangeAt(0);
    assertTrue(repeatedRange.collapsed && repeatedRange.getClientRects().length > 0,
        'caret must remain visible on the second line after removing one line break');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, 'hi',
        'a second Backspace must remove the remaining line break without deleting text');
    repeatedRange = window.getSelection().getRangeAt(0);
    assertTrue(repeatedRange.collapsed && repeatedRange.getClientRects().length > 0,
        'caret must return to the previous line after removing the final line break');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'hiX',
        'typing after removing repeated line breaks must continue on the previous line');
}

export function testQuoteAndSpecialBlockEmptyParagraphsStayRoundTrippable(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '> quote\n>\n>\n>\n> X\n\n',
        'successive Enter presses inside a blockquote must create multiple empty quote paragraphs');
    assertEqual([...editor.surface.querySelectorAll('blockquote p')].map((p) => p.textContent).join('|'),
        'quote||X', 'repeated Enter inside a blockquote must keep its blank quote line');
    assertHeightParity('repeated Enter inside a blockquote');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '> quote\n>\n> X\n\n');
    assertEqual(editor.surface.querySelectorAll('blockquote p').length, 2,
        'Enter inside a blockquote must produce two serialized quote paragraphs');
    assertHeightParity('single Enter inside a blockquote');

    for (const [raw, expected] of [
        ['> quote', '> quote\n\n\n\n\n\nX'],
        ['---', '---\n\n\n\n\n\nX'],
        ['```\ncode\n```', '```\ncode\n```\n\n\n\n\n\nX'],
    ]) {
        editor.setValue(raw);
        placeCaretInBlock(editor.surface.lastElementChild);
        pressKey(editor.surface, 'Enter');
        pressKey(editor.surface, 'Enter');
        typeCharacters(editor, 'X');
        assertEqual(control.value, expected,
            'successive Enter presses in a trailing paragraph after a special block must create blank paragraphs');
        assertEqual([...editor.surface.children].filter((child) => child.tagName === 'P').length, 3,
            'the active and two blank paragraphs should remain after a special block');
        assertHeightParity(`trailing paragraph after ${raw}`);
    }
}

export function testShiftEnterBoundaryLineBreaksRoundTrip(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must preserve line breaks and height on reload`);
    };

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, 'a\\\n');
    assertHeightParity('Shift+Enter at the end of a paragraph');

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'b');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, 'a\nb\\\n');
    assertHeightParity('repeated Shift+Enter at the end of a paragraph');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'X');
    assertEqual(control.value, '\\\nX');
    assertTrue(editor.surface.querySelector('p')?.querySelector('br') !== null,
        'a leading Shift+Enter line break must render a break element');
    assertHeightParity('Shift+Enter at the start of a paragraph');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'X');
    assertEqual(control.value, '\\\n\\\nX');
    assertHeightParity('repeated leading Shift+Enter');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '> quote\\\n>\n\n');
    assertHeightParity('Shift+Enter at the end of a quote paragraph');

    for (const [raw, needle, expected] of [
        ['- one', 'one', '- one\\\n  '],
        ['- parent\n  - child', 'child', '- parent\n  - child\\\n    '],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertEqual(control.value, expected);
        assertHeightParity(`Shift+Enter at the end of ${JSON.stringify(raw)}`);
    }
}

export function testConsecutiveAndBoundaryShiftEnterBreaksRoundTrip(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, 'a\\\n\\\n');
    assertHeightParity('two trailing Shift+Enter breaks');

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'a\\\n\\\nX');
    assertEqual(editor.surface.querySelectorAll('p').length, 1,
        'two consecutive Shift+Enter breaks must stay inside one paragraph');
    assertHeightParity('two consecutive breaks before text');

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'x');
    assertEqual(control.value, 'a\n\n\\\nx');
    assertHeightParity('leading Shift+Enter break in a new paragraph');

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'x');
    assertEqual(control.value, 'a\n\nx');
    assertHeightParity('trailing Shift+Enter break before a new paragraph');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '> quote\n>\n> x\n\n');
    assertHeightParity('trailing Shift+Enter break in a quote paragraph');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '\\\n\\\n');
    assertHeightParity('two Shift+Enter breaks in an empty paragraph');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '\\\n');
    assertHeightParity('one Shift+Enter break in an empty paragraph');
}

export function testBackspaceAfterClearingTypedParagraphDropsEmptyBlock(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const deleteNatively = () => {
        editor.surface.focus();
        document.execCommand('delete');
    };

    editor.setValue('hi');
    placeCaretInText(editor.surface, 'hi', 'end');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'X');
    deleteNatively();
    assertEqual(control.value, 'hi\n\n');
    let emptyBlock = editor.surface.lastElementChild;
    assertEqual(emptyBlock?.querySelector('br:not([data-wysiwyg-placeholder])'), null,
        'clearing a typed paragraph must not leave a bare line-break element');
    assertTrue(emptyBlock?.querySelector('br[data-wysiwyg-placeholder]') !== null,
        'cleared paragraph must keep a placeholder break');
    let range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'clearing a typed paragraph must leave a visible caret');

    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, 'hi',
        'Backspace in a cleared paragraph must drop the empty paragraph');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'), 'hi');
    range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0);
    deleteNatively();
    assertEqual(control.value, 'h',
        'Backspace after dropping the empty paragraph must delete the previous character normally');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter');
    typeCharacters(editor, 'X');
    deleteNatively();
    assertEqual(control.value, '> quote\n>\n>\n\n');
    emptyBlock = editor.surface.querySelector('blockquote p:last-child');
    assertEqual(emptyBlock?.querySelector('br:not([data-wysiwyg-placeholder])'), null);
    assertTrue(emptyBlock?.querySelector('br[data-wysiwyg-placeholder]') !== null);
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '> quote\n\n');
    assertEqual(editor.surface.querySelectorAll('blockquote p').length, 1);
    assertEqual(editor.surface.querySelector('blockquote p')?.textContent, 'quote');
    deleteNatively();
    assertEqual(control.value, '> quot\n\n');

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    deleteNatively();
    assertEqual(control.value, '');
    const emptyParagraph = editor.surface.querySelector('p');
    assertEqual(emptyParagraph?.querySelector('br:not([data-wysiwyg-placeholder])'), null,
        'native deletion must normalize a lone bare break to a placeholder');
    assertTrue(emptyParagraph?.querySelector('br[data-wysiwyg-placeholder]') !== null);
    range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'native deletion must leave a visible caret in the empty paragraph');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '\\\n');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '');
    assertEqual(editor.surface.querySelector('p')?.querySelector('br:not([data-wysiwyg-placeholder])'), null,
        'Backspace after Shift+Enter in an empty paragraph must restore the placeholder');
    range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'Backspace after Shift+Enter must keep a visible caret in the empty paragraph');
}

export function testEnterAtStartOfShiftEnterSecondLineTrimsBreakAndShowsCaret(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('xa');
    placeCaretAtOffset(editor.surface, 'xa', 1);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, 'x\na');
    assertEqual(editor.surface.querySelector('p')?.innerHTML, 'x<br>a');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, 'x\n\na');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'), 'x|a');
    assertEqual(editor.surface.querySelector('p')?.querySelector('br'), null,
        'splitting at the start of the second visual line must consume the trailing break');
    let range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'splitting at the start of the second visual line must leave a visible caret');
    typeCharacters(editor, 'b');
    assertEqual(control.value, 'x\n\nba');
    assertHeightParity('Enter at the start of a Shift+Enter second line');

    editor.setValue('- one');
    placeCaretAtOffset(editor.surface, 'one', 2);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '- on\n  e');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '- on\n- e');
    assertEqual([...editor.surface.querySelectorAll('li')].map((li) => li.textContent).join('|'), 'on|e');
    assertEqual(editor.surface.querySelector('li')?.querySelector('br'), null,
        'splitting a list item at the start of its second visual line must consume the trailing break');
    range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'splitting a list item at the start of the second visual line must leave a visible caret');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- on\n- Xe');
    assertHeightParity('Enter at the start of a list item Shift+Enter second line');
}

export function testShiftEnterInFormattedTextMovesEdgeBreakOutAndKeepsPlaceholder(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('**b**');
    placeCaretInText(editor.surface, 'b', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '**b**\\\n');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'b');
    assertEqual(editor.surface.querySelector('strong')?.querySelector('br'), null,
        'a trailing Shift+Enter break must live outside the formatted wrapper');
    assertTrue(editor.surface.querySelector('p > br:not([data-wysiwyg-placeholder])') !== null);
    assertTrue(editor.surface.querySelector('p > br[data-wysiwyg-placeholder]') !== null);
    let range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'Shift+Enter at the end of formatted text must leave a visible caret');
    pressKey(editor.surface, 'ArrowLeft');
    range = window.getSelection().getRangeAt(0);
    assertEqual(range.startContainer.nodeValue, 'b');
    assertEqual(range.startOffset, 1, 'ArrowLeft must move the caret to the end of the formatted line');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '**bx**\\\n');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bx');
    assertEqual(editor.surface.querySelector('strong')?.querySelector('br'), null);
    assertTrue(editor.surface.querySelector('p > br[data-wysiwyg-placeholder]') !== null,
        'typing on the formatted line must keep the placeholder for the second line');
    assertTrue(editor.surface.getBoundingClientRect().height >= 64,
        'the two-line formatted field must stay expanded');
    assertHeightParity('Shift+Enter and typing in formatted text');
}

export function testListEnterAtStartAndBoundaryBackspaceKeepCaretAndRoundTrip(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('- one');
    placeCaretInText(editor.surface, 'one', 'start');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '- \n- one');
    assertEqual([...editor.surface.querySelectorAll('li')].map((li) => li.textContent.replaceAll('\u200b', '')).join('|'),
        '|one');
    let range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'Enter at the start of a list item must leave a visible caret in the new item');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- X\n- one');
    assertEqual([...editor.surface.querySelectorAll('li')].map((li) => li.textContent).join('|'), 'X|one');
    assertHeightParity('Enter at the start of a list item');

    editor.setValue('- one');
    placeCaretInText(editor.surface, 'one', 'start');
    pressKey(editor.surface, 'Enter');
    pressKey(editor.surface, 'ArrowLeft');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '- \n- one');
    assertEqual(editor.surface.querySelectorAll('.wysiwyg-surface div, .wysiwyg-surface > div').length, 0);
    assertEqual(editor.surface.querySelectorAll('li').length, 2);
    range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'ArrowLeft and Backspace in the empty first list item must keep a visible caret');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '- x\n- one');
    assertEqual([...editor.surface.querySelectorAll('li')].map((li) => li.textContent).join('|'), 'x|one');
    assertHeightParity('ArrowLeft and Backspace in an empty list item');
}

export function testEmptyHardBreakBeforeNestedListRoundTripsWithoutSentinelLine(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('- p\n  - c');
    placeCaretInText(editor.surface, 'p', 'start');
    editor.surface.focus();
    document.execCommand('forwardDelete');
    assertEqual(control.value, '- \\\n  \n  - c');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '- \\\n  \n  - c\n- ');
    const firstItem = editor.surface.querySelector('ul > li');
    assertEqual(firstItem?.querySelector('ul > li')?.textContent, 'c');
    assertEqual([...firstItem.childNodes].filter((node) => node.nodeType === Node.TEXT_NODE)
        .map((node) => node.nodeValue).join(''), '',
        'no sentinel-only text node may remain before the nested list');
    const range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'Enter after the hard-break line must leave a visible caret');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '- \\\n  \n  - c\n- x');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent.replaceAll('\u200b', ''), 'c');
    assertHeightParity('empty hard-break line before a nested list');
}

export function testShiftEnterInsideInlineCodeSplitsCodeSpanAndRoundTrips(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('`code`');
    placeCaretAtOffset(editor.surface, 'code', 4);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '`code`\\\n');
    assertEqual(editor.surface.querySelector('code')?.textContent, 'code');
    assertEqual(editor.surface.querySelector('code')?.querySelector('br'), null);
    assertTrue(editor.surface.querySelector('p > br:not([data-wysiwyg-placeholder])') !== null);
    assertTrue(editor.surface.querySelector('p > br[data-wysiwyg-placeholder]') !== null);
    let range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0);
    assertHeightParity('Shift+Enter at the end of inline code');

    editor.setValue('`code`');
    placeCaretAtOffset(editor.surface, 'code', 0);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '\\\n`code`');
    assertEqual(editor.surface.querySelector('code')?.textContent, 'code');
    assertEqual(editor.surface.querySelector('code')?.querySelector('br'), null);
    assertHeightParity('Shift+Enter at the start of inline code');

    editor.setValue('`code`');
    placeCaretAtOffset(editor.surface, 'code', 2);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '`co`\n`de`');
    assertEqual([...editor.surface.querySelectorAll('code')].map((code) => code.textContent).join('|'), 'co|de');
    assertTrue(editor.surface.querySelector('p > br:not([data-wysiwyg-placeholder])') !== null);
    assertHeightParity('Shift+Enter in the middle of inline code');

    editor.setValue('**`code`**');
    placeCaretAtOffset(editor.surface, 'code', 2);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '**`co`\n`de`**');
    assertEqual([...editor.surface.querySelectorAll('strong code')].map((code) => code.textContent).join('|'), 'co|de');
    assertHeightParity('Shift+Enter in inline code nested in bold');

    editor.setValue('`code`');
    placeCaretAtOffset(editor.surface, 'code', 4);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'x');
    assertEqual(control.value, '`code`\nx');
    assertEqual(editor.surface.querySelector('code')?.textContent, 'code');
    assertEqual(editor.surface.querySelector('p')?.textContent.replaceAll('\u200b', ''), 'codex');
    assertHeightParity('typing after Shift+Enter at the end of inline code');

    editor.setValue('`code`');
    placeCaretAtOffset(editor.surface, 'code', 4);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Backspace');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '`codex`');
    assertEqual(editor.surface.querySelector('code')?.textContent, 'codex');
    assertHeightParity('Backspace and typing after Shift+Enter in inline code');
}

export function testBackspaceDeleteAfterSoftBreakAndPastedNewlineNormalize(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const deleteBackward = () => {
        editor.surface.focus();
        document.execCommand('delete');
    };
    const deleteForward = () => {
        editor.surface.focus();
        document.execCommand('forwardDelete');
    };

    for (const [raw, pos, expectedAfter, expectedAfterX] of [
        ['a\nb', 'end', 'a\\\n', 'a\nx'],
        ['- a\n  b', 'end', '- a\\\n  ', '- a\n  x'],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, 'b', pos);
        const beforeHeight = editor.surface.getBoundingClientRect().height;
        deleteBackward();
        assertEqual(control.value, expectedAfter);
        assertEqual(editor.surface.querySelectorAll('br:not([data-wysiwyg-placeholder])').length, 1,
            'deleting after a soft break must not add a second hard break');
        assertTrue(editor.surface.querySelector('br[data-wysiwyg-placeholder]') !== null);
        assertTrue(Math.abs(editor.surface.getBoundingClientRect().height - beforeHeight) <= 1,
            'deleting the last line must not add a blank line');
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            'deleting after a soft break must leave a visible caret');
        typeCharacters(editor, 'x');
        assertEqual(control.value, expectedAfterX);
        assertHeightParity(`deleting after a soft break in ${JSON.stringify(raw)}`);
    }

    for (const [raw, expectedAfter, expectedAfterX] of [
        ['a\nb', 'a\\\n', 'a\nx'],
        ['- a\n  b', '- a\\\n  ', '- a\n  x'],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, 'b', 'start');
        deleteForward();
        assertEqual(control.value, expectedAfter);
        assertEqual(editor.surface.querySelectorAll('br:not([data-wysiwyg-placeholder])').length, 1);
        assertTrue(editor.surface.querySelector('br[data-wysiwyg-placeholder]') !== null);
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            'forward Delete after a soft break must leave a visible caret');
        typeCharacters(editor, 'x');
        assertEqual(control.value, expectedAfterX);
        assertHeightParity(`forward Delete after a soft break in ${JSON.stringify(raw)}`);
    }

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pasteIntoEditor(editor, 'a\nb');
    assertEqual(control.value, 'a\nb');
    assertEqual(editor.surface.querySelector('p')?.innerHTML, 'a<br>b',
        'pasted single newlines must render as break elements');
    deleteBackward();
    assertEqual(control.value, 'a\\\n');
    assertEqual(editor.surface.querySelectorAll('br:not([data-wysiwyg-placeholder])').length, 1);
    assertTrue(editor.surface.querySelector('br[data-wysiwyg-placeholder]') !== null);
    let range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'Backspace after pasted soft-break text must leave a visible caret');
    typeCharacters(editor, 'x');
    assertEqual(control.value, 'a\nx');
    assertHeightParity('pasted soft-break text with Backspace and typing');
}

export function testEscapedLiteralTokensSurviveLiveFormattingWithSoftBreaks(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    for (const [raw, needle, expected] of [
        ['a \\*lit\\* b\nc', 'c', 'a \\*lit\\* b\nc '],
        ['line \\_x\\_ \nline2 tail', 'tail', 'line \\_x\\_ \nline2 tail '],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        typeCharacters(editor, ' ');
        assertEqual(control.value, expected,
            'live formatting must preserve escapes before a soft line break');
        assertEqual(editor.surface.querySelector('em'), null,
            'escaped literal tokens must not become emphasis');
        assertTrue(editor.surface.querySelector('p')?.innerHTML.includes('<br>'),
            'the soft line break must stay a break element');
        assertHeightParity(`typing a space after an escaped literal in ${JSON.stringify(raw)}`);
    }

    editor.setValue('a \\*lit\\* b\nc');
    placeCaretInText(editor.surface, 'c', 'end');
    typeCharacters(editor, ' **x**');
    assertEqual(control.value, 'a \\*lit\\* b\nc **x**');
    assertEqual(editor.surface.querySelectorAll('em').length, 0,
        'closing markdown on the second line must not turn escaped stars into emphasis');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'x');
    assertHeightParity('closing markdown after an escaped literal on a soft-broken line');
}

export function testCtrlBackspaceDeleteAcrossSoftBreaksKeepsVisibleCaret(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    const cases = [
        ['alpha\nbeta', 'alpha\\\n', 'alpha\nx'],
        ['> alpha\n> beta', '> alpha\\\n>\n\n', '> alpha\n> x\n\n'],
        ['**alpha\nbeta**', '**alpha**\\\n', '**alpha**\nx'],
        ['- alpha\n  beta', '- alpha\\\n  ', '- alpha\n  x'],
    ];
    for (const [raw, expectedAfter, expectedAfterX] of cases) {
        for (const [key, position] of [['Backspace', 'end'], ['Delete', 'start']]) {
            editor.setValue(raw);
            placeCaretInText(editor.surface, 'beta', position);
            const beforeHeight = editor.surface.getBoundingClientRect().height;
            pressKey(editor.surface, key, {ctrlKey: true});
            assertEqual(control.value, expectedAfter,
                `Ctrl+${key} across a soft break must delete only the adjacent word`);
            assertEqual(editor.surface.querySelectorAll('br:not([data-wysiwyg-placeholder])').length, 1,
                'word deletion across a soft break must keep a single break');
            assertTrue(editor.surface.querySelector('br[data-wysiwyg-placeholder]') !== null,
                'word deletion across a soft break must add a placeholder');
            assertTrue(Math.abs(editor.surface.getBoundingClientRect().height - beforeHeight) <= 1,
                'word deletion across a soft break must keep the two-line height');
            const range = window.getSelection().getRangeAt(0);
            assertTrue(range.collapsed && range.getClientRects().length > 0,
                `Ctrl+${key} across a soft break must leave a visible caret`);
            typeCharacters(editor, 'x');
            assertEqual(control.value, expectedAfterX);
            assertHeightParity(`Ctrl+${key} across a soft break in ${JSON.stringify(raw)}`);
        }
    }
}

export function testArrowRightAtTrailingSentinelStaysAfterBreakOrFormat(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    for (const [raw, expected] of [
        ['code', 'code\nx'],
        ['**code**', '**code**\nx'],
        ['- code', '- code\n  x'],
        ['> code', '> code\n> x\n\n'],
        ['`code`', '`code`\nx'],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, 'code', 'end');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        pressKey(editor.surface, 'ArrowRight');
        typeCharacters(editor, 'x');
        assertEqual(control.value, expected,
            'ArrowRight at a trailing soft-break sentinel must keep typing on the new line');
        assertHeightParity(`ArrowRight after Shift+Enter in ${JSON.stringify(raw)}`);
    }
    editor.setValue('**code**');
    placeCaretInText(editor.surface, 'code', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'ArrowRight');
    typeCharacters(editor, 'x');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'code',
        'typing after ArrowRight at a trailing break sentinel must stay outside the format');
    editor.setValue('`code`');
    placeCaretInText(editor.surface, 'code', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'ArrowRight');
    typeCharacters(editor, 'x');
    assertEqual(editor.surface.querySelector('code')?.textContent, 'code',
        'typing after ArrowRight at a trailing inline-code break sentinel must stay outside the code span');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    typeCharacters(editor, '**bold**');
    pressKey(editor.surface, 'ArrowRight');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '**bold**X',
        'ArrowRight at a live closing-markdown sentinel must keep typing outside the format');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
    assertHeightParity('ArrowRight after live closing markdown');
}

export function testBlockPasteIntoSoftBrokenParagraphNormalizesSplitAndSingleLinePaste(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('alpha\nbeta');
    placeCaretInText(editor.surface, 'beta', 'start');
    pasteIntoEditor(editor, 'X\nY');
    assertEqual(control.value, 'alpha\n\nX\nY\n\nbeta');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.innerHTML).join('|'),
        'alpha|X<br>Y|beta');
    assertHeightParity('block paste into a soft-broken paragraph');

    editor.setValue('- alpha\n  beta');
    placeCaretInText(editor.surface, 'beta', 'start');
    pasteIntoEditor(editor, 'X\nY');
    assertEqual(control.value, '- alpha\n\nX\nY\n\n- beta');
    assertEqual([...editor.surface.querySelectorAll('li')].map((li) => li.innerHTML).join('|'),
        'alpha|beta');
    assertHeightParity('block paste into a soft-broken list item');

    for (const [position, expected] of [['start', 'alpha\nXbeta'], ['end', 'alpha\nbetaX']]) {
        editor.setValue('alpha\nbeta');
        placeCaretInText(editor.surface, 'beta', position);
        pasteIntoEditor(editor, 'X');
        assertEqual(control.value, expected);
        assertEqual(editor.surface.querySelector('p')?.innerHTML, 'alpha<br>' + expected.slice(6),
            'single-line paste in a soft-broken paragraph must keep a break element');
        assertHeightParity(`single-line paste at the ${position} of a soft-broken line`);
    }

    editor.setValue('alpha\nbeta');
    placeCaretInText(editor.surface, 'beta', 'end');
    typeCharacters(editor, ' ');
    assertEqual(control.value, 'alpha\nbeta ');
    assertEqual(editor.surface.querySelector('p')?.innerHTML, 'alpha<br>beta ',
        'typing at the end of a soft-broken paragraph must not leave a literal newline node');
    assertHeightParity('typing a space at the end of a soft-broken paragraph');
}

export function testEnterAtStartOfInlineCodeSecondLinePrunesEmptyCodeAndBreak(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('`co`\n`de`');
    placeCaretInText(editor.surface, 'de', 'start');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '`co`\n\n`de`');
    let firstParagraph = editor.surface.querySelector('p');
    assertEqual(firstParagraph.querySelectorAll('code').length, 1);
    assertEqual(firstParagraph.querySelector('code')?.textContent, 'co');
    assertEqual(firstParagraph.querySelector('br'), null,
        'Enter at the start of the second inline-code line must remove the trailing break');
    let range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'Enter before an inline-code second line must leave a visible caret');
    typeCharacters(editor, 'x');
    assertEqual(control.value, '`co`\n\n`xde`');
    assertHeightParity('Enter at the start of the second inline-code line');

    editor.setValue('`code`');
    placeCaretAtOffset(editor.surface, 'code', 2);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '`co`\n`de`');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '`co`\n\n`de`');
    firstParagraph = editor.surface.querySelector('p');
    assertEqual(firstParagraph.querySelectorAll('code').length, 1);
    assertEqual(firstParagraph.querySelector('code')?.textContent, 'co');
    assertEqual(firstParagraph.querySelector('br'), null);
    typeCharacters(editor, 'x');
    assertEqual(control.value, '`co`\n\n`xde`');
    assertHeightParity('Enter after splitting an inline-code span at a soft break');
}

export function testLiveMarkdownInMiddleOfEscapedLiteralPreservesEscapesAndFormats(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    for (const [raw, needle, position, typed, expected, selector, expectedText] of [
        ['x \\*lit\\* y', 'y', 'start', '**bold**', 'x \\*lit\\* **bold**y', 'strong', 'bold'],
        ['a \\*lit\\* b', 'a', 'end', ' **x**', 'a **x** \\*lit\\* b', 'strong', 'x'],
        ['hello \\*lit\\* world', 'hello', 'end', ' **x**', 'hello **x** \\*lit\\* world', 'strong', 'x'],
        ['hello \\*lit\\* world', 'world', 'start', '**bold**', 'hello \\*lit\\* **bold**world', 'strong', 'bold'],
        ['x \\*lit\\* y', 'y', 'start', '`code`', 'x \\*lit\\* `code`y', 'code.wysiwyg-inline-code', 'code'],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, position);
        typeCharacters(editor, typed);
        assertEqual(control.value, expected,
            `typing ${JSON.stringify(typed)} inside escaped literal text must format live markdown`);
        assertEqual(editor.surface.querySelector('em'), null,
            'the escaped literal token must stay literal');
        assertEqual(editor.surface.querySelector(selector)?.textContent, expectedText);
        assertHeightParity(`live markdown in the middle of ${JSON.stringify(raw)}`);
    }
}

export function testCaretStaysVisibleAfterDeletingBeforeSoftBreakOrInlineCodeBreak(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertVisibleCaret = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `${label} must leave a visible caret`);
    };
    const deleteBackward = () => {
        editor.surface.focus();
        document.execCommand('delete');
    };
    const deleteForward = () => {
        editor.surface.focus();
        document.execCommand('forwardDelete');
    };

    for (const [raw, action, expected] of [
        ['alpha\nbeta', () => {
            placeCaretInText(editor.surface, 'alpha', 'end');
            pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        }, '\\\nbeta'],
        ['alpha\nbeta', () => {
            placeCaretInText(editor.surface, 'alpha', 'start');
            pressKey(editor.surface, 'Delete', {ctrlKey: true});
        }, '\\\nbeta'],
        ['alpha\nbeta', () => {
            selectText(editor.surface, 'alpha');
            deleteBackward();
        }, '\\\nbeta'],
        ['alpha\nbeta\ngamma', () => {
            selectAcross(editor.surface, 'alpha', 'beta');
            deleteBackward();
        }, '\\\ngamma'],
        ['alpha\nbeta\ngamma', () => {
            selectAcross(editor.surface, 'alpha', 'beta');
            deleteForward();
        }, '\\\ngamma'],
        ['`alpha\nbeta`', () => {
            placeCaretInText(editor.surface, 'alpha', 'end');
            pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        }, '`\nbeta`'],
        ['`alpha\nbeta`', () => {
            placeCaretInText(editor.surface, 'beta', 'start');
            pressKey(editor.surface, 'Delete', {ctrlKey: true});
        }, '`alpha`'],
        ['```\nalpha\nbeta\n```', () => {
            placeCaretInText(editor.surface, 'alpha', 'end');
            pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        }, '```\n\nbeta\n```\n\n'],
        ['```\nalpha\nbeta\n```', () => {
            placeCaretInText(editor.surface, 'beta', 'start');
            pressKey(editor.surface, 'Delete', {ctrlKey: true});
        }, '```\nalpha\n```\n\n'],
        ['- parent\n  - child', () => {
            selectText(editor.surface, 'parent');
            deleteBackward();
        }, '- \\\n  \n  - child'],
    ]) {
        editor.setValue(raw);
        action();
        assertEqual(control.value, expected,
            `deleting before a soft/inline-code break in ${JSON.stringify(raw)} must keep the raw value consistent`);
        assertVisibleCaret(`deleting before a break in ${JSON.stringify(raw)}`);
        assertHeightParity(`deleting before a break in ${JSON.stringify(raw)}`);
    }
}

export function testClearingParagraphBlockquoteAndNestedListParentNormalizesLiveBlocks(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertVisibleCaret = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `${label} must leave a visible caret`);
    };
    const deleteNatively = () => {
        editor.surface.focus();
        document.execCommand('delete');
    };

    editor.setValue('a\n\nb');
    placeCaretInText(editor.surface, 'a', 'end');
    deleteNatively();
    assertEqual(control.value, 'b');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'), 'b',
        'clearing a non-last paragraph must remove the empty block immediately');
    assertEqual(editor.surface.querySelector('br[data-wysiwyg-placeholder]'), null);
    assertVisibleCaret('clearing the first paragraph');
    typeCharacters(editor, 'x');
    assertEqual(control.value, 'xb');
    assertHeightParity('typing after clearing the first paragraph');
    editor.setValue('a\n\nb');
    placeCaretInText(editor.surface, 'a', 'end');
    deleteNatively();
    const firstClearedHeight = editor.surface.getBoundingClientRect().height;
    assertEqual(control.value, 'b');
    editor.setValue(control.value);
    assertTrue(Math.abs(firstClearedHeight - editor.surface.getBoundingClientRect().height) <= 1,
        'clearing the first paragraph must match the reloaded height');

    editor.setValue('a\n\nb\n\nc');
    placeCaretInText(editor.surface, 'b', 'end');
    deleteNatively();
    assertEqual(control.value, 'a\n\nc');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'), 'a|c',
        'clearing a middle paragraph must remove the empty block immediately');
    assertVisibleCaret('clearing the middle paragraph');
    typeCharacters(editor, 'x');
    assertEqual(control.value, 'a\n\nxc');
    assertHeightParity('typing after clearing the middle paragraph');
    editor.setValue('a\n\nb\n\nc');
    placeCaretInText(editor.surface, 'b', 'end');
    deleteNatively();
    const middleClearedHeight = editor.surface.getBoundingClientRect().height;
    assertEqual(control.value, 'a\n\nc');
    editor.setValue(control.value);
    assertTrue(Math.abs(middleClearedHeight - editor.surface.getBoundingClientRect().height) <= 1,
        'clearing the middle paragraph must match the reloaded height');

    editor.setValue('a\n\nb');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Backspace', {ctrlKey: true});
    assertEqual(control.value, 'b');
    assertEqual(editor.surface.querySelectorAll('p').length, 1);
    assertVisibleCaret('Ctrl+Backspace clearing the first paragraph');
    assertHeightParity('Ctrl+Backspace clearing the first paragraph');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    for (let index = 0; index < 5; index++) {
        deleteNatively();
    }
    assertEqual(control.value, '>\n\n');
    assertTrue(editor.surface.querySelector('blockquote') !== null);
    assertEqual(editor.surface.querySelector('blockquote p'), null,
        'clearing a quote paragraph must not leave an unrendered empty paragraph in the quote');
    assertEqual(editor.surface.querySelectorAll('p').length, 1);
    assertVisibleCaret('clearing the quote paragraph');
    const quoteClearedHeight = editor.surface.getBoundingClientRect().height;
    editor.setValue(control.value);
    assertTrue(Math.abs(quoteClearedHeight - editor.surface.getBoundingClientRect().height) <= 1,
        'clearing the quote paragraph must match the reloaded height');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    for (let index = 0; index < 5; index++) {
        deleteNatively();
    }
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '', 'Backspace must remove the empty quote block');
    assertEqual(editor.surface.querySelector('blockquote'), null);
    assertVisibleCaret('removing the empty quote block');
    assertHeightParity('removing the empty quote block');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    for (let index = 0; index < 5; index++) {
        deleteNatively();
    }
    typeCharacters(editor, 'x');
    assertEqual(control.value, '>\n\nx');
    assertHeightParity('typing after clearing the quote paragraph');

    editor.setValue('- parent\n  - child');
    placeCaretInText(editor.surface, 'parent', 'end');
    pressKey(editor.surface, 'Backspace', {ctrlKey: true});
    assertEqual(control.value, '- \n  - child');
    const outerItem = editor.surface.querySelector('ul > li');
    assertEqual(outerItem.querySelectorAll('ul > li').length, 1);
    assertEqual([...outerItem.childNodes].filter((node) => node.nodeType === Node.TEXT_NODE).length, 0,
        'clearing a nested-list parent must not leave a sentinel-only text line');
    assertVisibleCaret('clearing the nested-list parent');
    const beforeTypingHeight = editor.surface.getBoundingClientRect().height;
    typeCharacters(editor, 'x');
    assertEqual(control.value, '- \n  - xchild');
    assertTrue(Math.abs(editor.surface.getBoundingClientRect().height - beforeTypingHeight) <= 1,
        'typing after clearing the nested-list parent must not shrink the field');
    assertHeightParity('typing after clearing the nested-list parent');
    editor.setValue('- parent\n  - child');
    placeCaretInText(editor.surface, 'parent', 'end');
    pressKey(editor.surface, 'Backspace', {ctrlKey: true});
    const listClearedHeight = editor.surface.getBoundingClientRect().height;
    assertEqual(control.value, '- \n  - child');
    editor.setValue(control.value);
    assertTrue(Math.abs(listClearedHeight - editor.surface.getBoundingClientRect().height) <= 1,
        'clearing the nested-list parent must match the reloaded height');
}

export function testTypingMarkdownImmediatelyBeforeEscapedLiteralTokens(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    for (const [raw, visible, typed, expected, selector, expectedText] of [
        ['a \\*b\\*', 'a *b*', '**bold**', 'a **bold**\\*b\\*', 'strong', 'bold'],
        ['a \\*b\\*', 'a *b*', '*x*', 'a *x*\\*b\\*', 'em', 'x'],
        ['a \\_b\\_', 'a _b_', '_x_', 'a _x_\\_b\\_', 'em', 'x'],
        ['a \\~b\\~', 'a ~b~', '~~x~~', 'a ~~x~~\\~b\\~', 's', 'x'],
        ['a \\|b\\|', 'a |b|', '||x||', 'a ||x||\\|b\\|', '.wysiwyg-spoiler', 'x'],
    ]) {
        editor.setValue(raw);
        placeCaretAtOffset(editor.surface, visible, 2);
        typeCharacters(editor, typed);
        assertEqual(control.value, expected,
            `typing ${JSON.stringify(typed)} before an escaped literal must format and keep the literal escaped`);
        assertEqual(editor.surface.querySelector(selector)?.textContent, expectedText);
        assertHeightParity(`typing ${JSON.stringify(typed)} before escaped literal ${JSON.stringify(raw)}`);
    }

    editor.setValue('a \\`b\\`');
    placeCaretAtOffset(editor.surface, 'a `b`', 2);
    typeCharacters(editor, '`');
    assertEqual(control.value, 'a \\`\\`b\\`');
    assertEqual(editor.surface.querySelector('code'), null,
        'a single typed backtick before escaped literal backticks must not corrupt them into code');
    assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), 'a ``b`');
    assertHeightParity('typing a single backtick before escaped literal backticks');

    editor.setValue('a \\`b\\`');
    placeCaretAtOffset(editor.surface, 'a `b`', 2);
    typeCharacters(editor, '`x`');
    assertEqual(control.value, 'a `x`\\`b\\`');
    assertEqual(editor.surface.querySelector('code')?.textContent, 'x',
        'typing a backtick-x-backtick span before escaped literal backticks must create inline code');
    assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), 'a x`b`');
    assertHeightParity('typing inline code before escaped literal backticks');
}

export function testClearingLastParagraphAndQuoteParagraphsMatchesReload(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const deleteNatively = () => {
        editor.surface.focus();
        document.execCommand('delete');
    };

    editor.setValue('a\n\nb');
    placeCaretInText(editor.surface, 'b', 'end');
    deleteNatively();
    assertEqual(control.value, 'a\n\n');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent.replaceAll('\u200b', '')).join('|'),
        'a|');
    assertHeightParity('clearing the last paragraph');

    editor.setValue('a\n\nb\n\nc');
    placeCaretInText(editor.surface, 'c', 'end');
    deleteNatively();
    assertEqual(control.value, 'a\n\nb\n\n');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent.replaceAll('\u200b', '')).join('|'),
        'a|b|');
    assertHeightParity('clearing the last paragraph after two paragraphs');

    editor.setValue('# title\n\nfirst');
    placeCaretInText(editor.surface, 'first', 'end');
    for (let index = 0; index < 5; index++) {
        deleteNatively();
    }
    assertEqual(control.value, '# title\n\n');
    assertEqual(editor.surface.querySelectorAll('p').length, 2);
    assertTrue(editor.surface.querySelector('.wysiwyg-heading') !== null);
    assertHeightParity('clearing the last paragraph after a heading');

    editor.setValue('> a\n>\n> b');
    placeCaretInText(editor.surface, 'b', 'end');
    deleteNatively();
    assertEqual(control.value, '> a\n>\n>\n\n');
    assertEqual([...editor.surface.querySelectorAll('blockquote p')]
        .map((p) => p.textContent.replaceAll('\u200b', '')).join('|'), 'a|');
    assertHeightParity('clearing the last paragraph of a multi-paragraph quote');

    editor.setValue('> a\n>\n> b\n\npara');
    placeCaretInText(editor.surface, 'b', 'end');
    deleteNatively();
    assertEqual(control.value, '> a\n>\n>\n\npara');
    assertEqual([...editor.surface.querySelectorAll('blockquote p')]
        .map((p) => p.textContent.replaceAll('\u200b', '')).join('|'), 'a|');
    assertEqual(editor.surface.querySelector('blockquote')?.nextElementSibling?.textContent, 'para');
    assertHeightParity('clearing the last quote paragraph before a trailing paragraph');
}

export function testEnterCreatedEmptyBlocksRoundTripThroughRaw(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, 'a\n\n');
    assertEqual(editor.surface.querySelectorAll('p').length, 2);
    assertHeightParity('Enter at the end of a paragraph');

    editor.setValue('# title');
    placeCaretInText(editor.surface, 'title', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '# title\n\n');
    assertEqual(editor.surface.querySelectorAll('p').length, 2);
    assertHeightParity('Enter at the end of a heading');

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'start');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '\n\na');
    assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent.replaceAll('\u200b', '')).join('|'),
        '|a');
    assertHeightParity('Enter at the start of a paragraph');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '> quote\n>\n>\n\n');
    assertEqual([...editor.surface.querySelectorAll('blockquote p')]
        .map((p) => p.textContent.replaceAll('\u200b', '')).join('|'), 'quote|');
    assertHeightParity('Enter at the end of a quote paragraph');

    editor.setValue('```\ncode\n```');
    placeCaretInText(editor.surface, 'code', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '```\ncode\n\n```\n\n');
    assertEqual(editor.surface.querySelector('pre code')?.textContent.replaceAll('\u200b', ''), 'code\n');
    assertHeightParity('Enter at the end of a fenced code block');

    editor.setValue('a\n\nb');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, 'a\n\n\n\nb');
    assertEqual(editor.surface.querySelectorAll('p').length, 3);
    assertHeightParity('Enter between two paragraphs');
}

export function testEnterCreatedEmptyParagraphsSurviveFollowUpEditing(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, 'a\n\n');
    assertEqual(editor.surface.querySelectorAll('p').length, 2);
    placeCaretInText(editor.surface, 'a', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'aX\n\n',
        'typing back in the first paragraph must keep the Enter-created empty paragraph');
    assertEqual([...editor.surface.querySelectorAll('p')]
        .map((p) => p.textContent.replaceAll('\u200b', '')).join('|'), 'aX|');
    assertHeightParity('typing after returning to the first paragraph');

    editor.setValue('a\n\nb');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, 'a\n\n\n\nb');
    assertEqual(editor.surface.querySelectorAll('p').length, 3);
    placeCaretInText(editor.surface, 'b', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'a\n\n\n\nbX',
        'typing in a later paragraph must keep an earlier Enter-created empty paragraph');
    assertEqual([...editor.surface.querySelectorAll('p')]
        .map((p) => p.textContent.replaceAll('\u200b', '')).join('|'), 'a||bX');
    assertHeightParity('typing in b after Enter between paragraphs');

    editor.setValue('> a\n>\n>\n>\n> b');
    assertEqual(editor.surface.querySelectorAll('blockquote p').length, 3);
    placeCaretInText(editor.surface, 'b', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '> a\n>\n>\n>\n> bX\n\n',
        'typing in a later quote paragraph must preserve an empty quote paragraph');
    assertEqual([...editor.surface.querySelectorAll('blockquote p')]
        .map((p) => p.textContent.replaceAll('\u200b', '')).join('|'), 'a||bX');
    assertHeightParity('typing in b after loading an empty quote paragraph');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '> quote\n>\n>\n\n');
    placeCaretInText(editor.surface, 'quote', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '> quoteX\n>\n>\n\n',
        'editing the quote paragraph after Enter must keep the empty quote paragraph');
    assertEqual([...editor.surface.querySelectorAll('blockquote p')]
        .map((p) => p.textContent.replaceAll('\u200b', '')).join('|'), 'quoteX|');
    assertHeightParity('editing quote after Enter');
}

export function testHorizontalRuleCommandAndSavedEmptyBlocksStayConsistent(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('a\n\nb');
    placeCaretInText(editor.surface, 'a', 'end');
    clickCommand(editor, 'horizontal-rule');
    assertEqual(control.value, 'a\n\n---\n\nb');
    assertEqual([...editor.surface.children].map((child) => child.tagName).join('|'), 'P|HR|P');
    const range = window.getSelection().getRangeAt(0);
    assertTrue(range.collapsed && range.getClientRects().length > 0,
        'the horizontal line command between paragraphs must leave a visible caret');
    assertHeightParity('horizontal line command between paragraphs');

    const savedRaw = 'a\n\n---\n\n\n\nb';
    editor.setValue(savedRaw);
    assertEqual(editor.surface.children.length, 4,
        'a saved empty paragraph after a horizontal rule must render as a block');
    assertEqual(editor.serialize(), savedRaw,
        'serializing a saved empty paragraph after a horizontal rule must preserve it');
    placeCaretInText(editor.surface, 'b', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'a\n\n---\n\n\n\nbX');
    assertEqual(editor.surface.children.length, 4,
        'typing in b must not collapse a saved empty paragraph after a horizontal rule');
    assertHeightParity('typing in b with a saved empty paragraph after a horizontal rule');
}

export function testPasteBeforeEscapedLiteralsPreservesMetadataAndEscapes(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    const pasteCases = [
        ['a \\*b\\*', 'a *b*', ' ', 'a  \\*b\\*', null, null, 'a  *b*'],
        ['a \\*b\\*', 'a *b*', '**bold**', 'a **bold**\\*b\\*', 'strong', 'bold', 'a bold*b*'],
        ['a \\*b\\*', 'a *b*', '*x*', 'a *x*\\*b\\*', 'em', 'x', 'a x*b*'],
        ['a \\`b\\`', 'a `b`', '**bold**', 'a **bold**\\`b\\`', 'strong', 'bold', 'a bold`b`'],
        ['a \\`b\\`', 'a `b`', '`x`', 'a `x`\\`b\\`', 'code', 'x', 'a x`b`'],
    ];
    for (const [raw, visible, pasted, expected, selector, selectorText, visibleText] of pasteCases) {
        editor.setValue(raw);
        placeCaretAtOffset(editor.surface, visible, 2);
        pasteIntoEditor(editor, pasted);
        assertEqual(control.value, expected,
            `pasting ${JSON.stringify(pasted)} before escaped literal ${JSON.stringify(raw)} must preserve the escape`);
        if (selector === null) {
            assertEqual(editor.surface.querySelector('em, strong, code'), null,
                'pasting plain text before an escaped literal must not create formatting');
        } else {
            assertEqual(editor.surface.querySelector(selector)?.textContent, selectorText);
        }
        assertEqual(editor.surface.textContent.replaceAll('\u200b', ''), visibleText);
        if (raw.includes('\\*')) {
            assertEqual(editor.surface.querySelectorAll('em').length, pasted === '*x*' ? 1 : 0,
                'pasting before escaped asterisks must not turn the literal into italic');
        } else {
            assertEqual(editor.surface.querySelectorAll('code').length, pasted === '`x`' ? 1 : 0,
                'pasting before escaped backticks must not turn the literal into code');
        }
        assertHeightParity(`pasting ${JSON.stringify(pasted)} before escaped literal ${JSON.stringify(raw)}`);
    }

    for (const [raw, visible, expected, selector] of [
        ['a \\~b\\~', 'a ~b~', 'a  \\~b\\~', 's'],
        ['a \\|b\\|', 'a |b|', 'a  \\|b\\|', '.wysiwyg-spoiler'],
    ]) {
        editor.setValue(raw);
        placeCaretAtOffset(editor.surface, visible, 2);
        typeCharacters(editor, ' ');
        assertEqual(control.value, expected,
            `typing a space before escaped literal ${JSON.stringify(raw)} must preserve its escapes`);
        assertEqual(editor.surface.querySelector(selector), null);
        assertHeightParity(`typing a space before escaped literal ${JSON.stringify(raw)}`);

        editor.setValue(raw);
        placeCaretAtOffset(editor.surface, visible, 2);
        pasteIntoEditor(editor, ' ');
        assertEqual(control.value, expected,
            `pasting a space before escaped literal ${JSON.stringify(raw)} must preserve its escapes`);
        assertEqual(editor.surface.querySelector(selector), null);
        assertHeightParity(`pasting a space before escaped literal ${JSON.stringify(raw)}`);
    }
}

export function testCodeBlockTrailingNewlineSentinelSurvivesFollowUpEdits(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('```\ncode\n\n```\n\nbelow');
    assertTrue((editor.surface.querySelector('pre code')?.textContent ?? '').endsWith('\n\u200b'),
        'a code block ending with a newline must keep its trailing line sentinel');
    placeCaretInText(editor.surface, 'below', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '```\ncode\n\n```\n\nbelowX');
    assertTrue((editor.surface.querySelector('pre code')?.textContent ?? '').endsWith('\n\u200b'),
        'editing another block must not strip the code block trailing line sentinel');
    assertHeightParity('editing below a code block with a trailing newline');

    editor.setValue('```\ncode\n```');
    placeCaretInText(editor.surface, 'code', 'end');
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '```\ncode\n\n```\n\n');
    placeCaretInBlock(editor.surface.lastElementChild);
    typeCharacters(editor, 'X');
    assertEqual(control.value, '```\ncode\n\n```\n\nX');
    assertTrue((editor.surface.querySelector('pre code')?.textContent ?? '').endsWith('\n\u200b'),
        'typing after leaving a code block with a trailing newline must keep its rendered line');
    assertHeightParity('typing elsewhere after Enter at the end of a code block');
}

export function testBlockFormatEscapeKeepsDocumentConsistentAndCaretVisible(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertVisibleCaret = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `${label} must leave a visible caret`);
    };

    const cases = [
        ['# Title\n\nafter', 'Title'],
        ['- one\n- two', 'two'],
        ['- one\n- two\n\nafter', 'two'],
        ['> quoted\n\nafter', 'quoted'],
        ['```\ncode\n```\n\nafter', 'code'],
    ];
    for (const [raw, needle] of cases) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        pressKey(editor.surface, 'Escape');
        assertEqual(control.value, raw,
            `Escape in block ${JSON.stringify(raw)} must not change the raw value`);
        assertEqual(editor.serialize(), raw,
            `Escape in block ${JSON.stringify(raw)} must keep serialization synchronized`);
        assertVisibleCaret(`Escape in block ${JSON.stringify(raw)}`);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, raw,
            `Backspace after Escape in block ${JSON.stringify(raw)} must not persist a phantom paragraph`);
        assertEqual(editor.serialize(), raw,
            `Backspace after Escape in block ${JSON.stringify(raw)} must keep serialization synchronized`);
        assertHeightParity(`Escape and Backspace in block ${JSON.stringify(raw)}`);
    }

    editor.setValue('# Title\n\nafter');
    placeCaretInText(editor.surface, 'Title', 'end');
    pressKey(editor.surface, 'Escape');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '# Title\n\nX\n\nafter',
        'typing after Escape in a heading must create a fresh plain paragraph before the next block');
    assertHeightParity('typing after Escape in a heading');

    editor.setValue('> quoted');
    placeCaretInText(editor.surface, 'quoted', 'end');
    pressKey(editor.surface, 'Escape');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '> quoted\n\nX',
        'typing after Escape in a quote must reuse the trailing editable paragraph');
    assertHeightParity('typing after Escape in a quote');

    editor.setValue('- one\n- two');
    placeCaretInText(editor.surface, 'two', 'end');
    pressKey(editor.surface, 'Escape');
    pressKey(editor.surface, 'ArrowUp');
    placeCaretInText(editor.surface, 'one', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- oneX\n- two',
        'typing after navigating away from a list Escape must edit the navigated list item');
    assertEqual(editor.surface.querySelectorAll('p').length, 0,
        'navigating after Escape in a list must not leave a phantom empty paragraph');
    assertFalse(control.value.endsWith('\n\n'),
        'typing after navigating away from a list Escape must not persist a trailing blank block');
    assertHeightParity('typing after navigating away from a list Escape');
}

export function testBlockCommandsOnEmptyFieldRoundTripWithVisibleCaret(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertVisibleCaret = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `${label} must leave a visible caret`);
    };
    const focusSurfaceStart = () => {
        editor.surface.focus();
        const range = document.createRange();
        range.setStart(editor.surface, 0);
        range.collapse(true);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
    };

    for (const [command, expectedRaw, selector, afterTyping] of [
        ['blockquote', '>\n\n', 'blockquote.wysiwyg-blockquote', '>\n\nX'],
        ['heading', '# ', '.wysiwyg-heading', '# X'],
        ['bullet-list', '- ', 'ul.wysiwyg-list > li', '- X'],
        ['ordered-list', '1. ', 'ol.wysiwyg-list > li', '1. X'],
    ]) {
        editor.setValue('');
        focusSurfaceStart();
        clickCommand(editor, command);
        assertEqual(control.value, expectedRaw,
            `${command} on an empty field must serialize to round-trippable markdown`);
        assertEqual(editor.serialize(), expectedRaw,
            `${command} on an empty field must keep serialization synchronized`);
        assertTrue(editor.surface.querySelector(selector) !== null,
            `${command} on an empty field must create ${selector}`);
        if (command === 'blockquote') {
            assertEqual(editor.surface.querySelector('blockquote p'), null,
                'an empty quote must not contain an unrenderable empty paragraph');
        }
        assertVisibleCaret(`${command} on an empty field`);
        assertHeightParity(`${command} on an empty field`);

        editor.setValue('');
        focusSurfaceStart();
        clickCommand(editor, command);
        typeCharacters(editor, 'X');
        assertEqual(control.value, afterTyping,
            `typing after ${command} on an empty field must stay in the created block`);
        assertHeightParity(`typing after ${command} on an empty field`);
    }
}

export function testTypingHorizontalRuleBeforeFollowingListAndQuoteReusesBlock(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertVisibleCaret = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `${label} must leave a visible caret`);
    };

    for (const [raw, needle, expected, children] of [
        ['a\n\n- b', 'a', 'a\n\n---\n\n- b', 'P|HR|UL'],
        ['a\n\n> b', 'a', 'a\n\n---\n\n> b\n\n', 'P|HR|BLOCKQUOTE|P'],
        ['- one\n\nbelow', 'one', '- one\n\n---\n\nbelow', 'UL|HR|P'],
        ['- one\n\n# below', 'one', '- one\n\n---\n\n# below', 'UL|HR|P'],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        typeCharacters(editor, '---');
        assertEqual(control.value, expected,
            `typing --- in ${JSON.stringify(raw)} must reuse the following editable block`);
        assertEqual(editor.serialize(), expected,
            `typing --- in ${JSON.stringify(raw)} must keep serialization synchronized`);
        assertEqual([...editor.surface.children].map((child) => child.tagName).join('|'), children);
        assertVisibleCaret(`typing --- in ${JSON.stringify(raw)}`);
        assertHeightParity(`typing --- in ${JSON.stringify(raw)}`);
    }
}

export function testEscapedTildeAndPipeSurviveSplitsAndBlockOperations(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('a \\~b\\~ c');
    placeCaretAtOffset(editor.surface, 'a ~b~ c', 2);
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, 'a \n\n\\~b\\~ c',
        'Enter splitting before escaped tildes must preserve their escapes');
    assertEqual(editor.surface.querySelector('s'), null);
    assertHeightParity('Enter before escaped tildes');

    editor.setValue('a \\|b\\| c');
    placeCaretAtOffset(editor.surface, 'a |b| c', 2);
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, 'a \n\\|b\\| c',
        'Shift+Enter splitting before escaped pipes must preserve their escapes');
    assertEqual(editor.surface.querySelector('.wysiwyg-spoiler'), null);
    assertHeightParity('Shift+Enter before escaped pipes');

    editor.setValue('a \\~b\\~ c');
    selectText(editor.surface, 'a ~b~ c');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '> a \\~b\\~ c\n\n',
        'block commands cloning escaped tildes must preserve their escapes');
    assertEqual(editor.surface.querySelector('blockquote s'), null);
    assertHeightParity('blockquote on escaped tildes');

    editor.setValue('a \\~b\\~ c');
    placeCaretInText(editor.surface, 'a ~b~ c');
    clickCommand(editor, 'blockquote');
    assertEqual(control.value, '> a \\~b\\~ c\n\n',
        'block commands copying a collapsed block with escaped tildes must preserve escapes');
    assertHeightParity('collapsed blockquote on escaped tildes');

    editor.setValue('a \\~b\\~ c');
    placeCaretAtOffset(editor.surface, 'a ~b~ c', 2);
    pasteIntoEditor(editor, 'X\nY');
    assertEqual(control.value, 'a \n\nX\nY\n\n\\~b\\~ c',
        'multi-line paste splitting before escaped tildes must preserve their escapes');
    assertEqual(editor.surface.querySelector('s'), null);
    assertHeightParity('multi-line paste before escaped tildes');

    editor.setValue('a \\|b\\| c');
    placeCaretAtOffset(editor.surface, 'a |b| c', 2);
    pasteIntoEditor(editor, 'X\nY');
    assertEqual(control.value, 'a \n\nX\nY\n\n\\|b\\| c',
        'multi-line paste splitting before escaped pipes must preserve their escapes');
    assertEqual(editor.surface.querySelector('.wysiwyg-spoiler'), null);
    assertHeightParity('multi-line paste before escaped pipes');
}

export function testAllBlankMultiParagraphStateRoundTrips(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('\n\n');
    assertEqual(control.value, '\n\n');
    assertEqual(editor.serialize(), '\n\n',
        'loading an all-blank multi-paragraph value must serialize it unchanged');
    assertEqual(editor.surface.children.length, 2,
        'two blank paragraphs must round-trip through the parser');
    assertHeightParity('loading two blank paragraphs');

    editor.setValue('\n\na');
    placeCaretInText(editor.surface, 'a', 'end');
    editor.surface.focus();
    document.execCommand('delete');
    assertEqual(control.value, '\n\n');
    assertEqual(editor.serialize(), '\n\n');
    assertEqual(editor.surface.children.length, 2);
    assertHeightParity('clearing a after a leading blank paragraph');

    editor.setValue('\n\na');
    placeCaretInText(editor.surface, 'a', 'start');
    editor.surface.focus();
    document.execCommand('forwardDelete');
    assertEqual(control.value, '\n\n');
    assertEqual(editor.serialize(), '\n\n');
    assertEqual(editor.surface.children.length, 2);
    assertHeightParity('forward delete clearing a after a leading blank paragraph');
}

export function testBlockFormatEscapeHandlesSelectionsAndEmptyListItems(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertVisibleSelection = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.getClientRects().length > 0,
            `${label} must leave a visible caret or selection`);
    };

    for (const [raw, needle, expectedChildren] of [
        ['# Title\n\nafter', 'Title', 2],
        ['> quoted\n\nafter', 'quoted', 2],
        ['- one\n- two\n\nafter', 'one', 2],
        ['```\ncode\n```\n\nafter', 'code', 2],
    ]) {
        editor.setValue(raw);
        selectText(editor.surface, needle);
        pressKey(editor.surface, 'Escape');
        assertEqual(control.value, raw,
            `Escape over a block selection in ${JSON.stringify(raw)} must preserve raw`);
        assertEqual(editor.serialize(), raw,
            `Escape over a block selection in ${JSON.stringify(raw)} must preserve serialization`);
        assertEqual(editor.surface.children.length, expectedChildren,
            `Escape over a block selection in ${JSON.stringify(raw)} must not add a phantom paragraph`);
        assertVisibleSelection(`Escape over a block selection in ${JSON.stringify(raw)}`);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, raw,
            `Backspace after Escape over a block selection in ${JSON.stringify(raw)} must not change raw`);
        assertEqual(editor.serialize(), raw);
        assertHeightParity(`Escape and Backspace over a block selection in ${JSON.stringify(raw)}`);
    }

    editor.setValue('# Title\n\nafter');
    selectText(editor.surface, 'Title');
    pressKey(editor.surface, 'Escape');
    placeCaretInText(editor.surface, 'after', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '# Title\n\nafterX',
        'editing another block after Escape over a heading selection must not persist a phantom paragraph');
    assertHeightParity('editing another block after Escape over a heading selection');

    editor.setValue('- ');
    const emptyItem = editor.surface.querySelector('li');
    placeCaretInBlock(emptyItem);
    pressKey(editor.surface, 'Escape');
    assertEqual(control.value, '- ');
    assertEqual(editor.serialize(), '- ',
        'Escape in an empty list item must not persist a phantom paragraph');
    assertEqual(editor.surface.querySelectorAll('p').length, 0);
    assertVisibleSelection('Escape in an empty list item');
    assertEqual(window.getSelection().anchorNode?.parentElement?.closest('li')?.tagName, 'LI');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '- ');
    assertEqual(editor.serialize(), '- ');
    assertHeightParity('Escape and Backspace in an empty list item');

    editor.setValue('- ');
    placeCaretInBlock(editor.surface.querySelector('li'));
    pressKey(editor.surface, 'Escape');
    const listBeforeInput = new InputEvent('beforeinput', {
        bubbles: true,
        cancelable: true,
        inputType: 'insertText',
        data: 'X',
    });
    editor.surface.dispatchEvent(listBeforeInput);
    assertTrue(listBeforeInput.defaultPrevented,
        'beforeinput after Escape in an empty list item must be intercepted');
    assertEqual(control.value, '- \n\nX',
        'typing after Escape in an empty list item must create a plain paragraph after the list');
    assertHeightParity('typing after Escape in an empty list item');

    editor.setValue('- ');
    placeCaretInBlock(editor.surface.querySelector('li'));
    pressKey(editor.surface, 'Escape');
    pasteIntoEditor(editor, 'X');
    assertEqual(control.value, '- \n\nX',
        'pasting after Escape in an empty list item must create a plain paragraph after the list');
    assertHeightParity('pasting after Escape in an empty list item');
}

export function testPasteAfterBlockEscapeCreatesPlainParagraph(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    for (const [raw, needle, pasted, expected] of [
        ['# Title\n\nafter', 'Title', 'X', '# Title\n\nX\n\nafter'],
        ['# Title\n\nafter', 'Title', '**bold**', '# Title\n\n**bold**\n\nafter'],
        ['- one\n- two', 'two', 'X', '- one\n- two\n\nX'],
        ['> quoted\n\nafter', 'quoted', 'X', '> quoted\n\nX\n\nafter'],
        ['```\ncode\n```\n\nafter', 'code', 'X', '```\ncode\n```\n\nX\n\nafter'],
        ['> quoted', 'quoted', 'X', '> quoted\n\nX'],
        ['```\ncode\n```', 'code', 'X', '```\ncode\n```\n\nX'],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        pressKey(editor.surface, 'Escape');
        pasteIntoEditor(editor, pasted);
        assertEqual(control.value, expected,
            `pasting ${JSON.stringify(pasted)} after block Escape in ${JSON.stringify(raw)} must use a plain paragraph`);
        assertEqual(editor.serialize(), expected);
        if (pasted === '**bold**') {
            assertEqual(editor.surface.querySelector('.wysiwyg-heading strong'), null,
                'pasted formatting after heading Escape must not stay inside the heading');
            assertEqual(editor.surface.querySelector('p strong')?.textContent, 'bold');
        }
        assertHeightParity(`pasting after block Escape in ${JSON.stringify(raw)}`);
    }

    editor.setValue('# Title\n\nafter');
    selectText(editor.surface, 'Title');
    pressKey(editor.surface, 'Escape');
    pasteIntoEditor(editor, 'X');
    assertEqual(control.value, '# Title\n\nX\n\nafter',
        'pasting after Escape over a heading selection must use a plain paragraph');
    assertHeightParity('pasting after Escape over a heading selection');
}

export function testEmptyCodeBlockSentinelSurvivesSyncElsewhere(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('```\n\n```\n\nbelow');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, '\u200b');
    placeCaretInText(editor.surface, 'below', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '```\n\n```\n\nbelowX');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, '\u200b',
        'editing another block must keep an empty code block sentinel');
    assertHeightParity('editing below an empty code block');

    editor.setValue('```\ncode\n```\n\nbelow');
    selectText(editor.surface, 'code');
    editor.surface.focus();
    document.execCommand('delete');
    placeCaretInText(editor.surface, 'below', 'end');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '```\n\n```\n\nbelowX');
    assertEqual(editor.surface.querySelector('pre code')?.textContent, '\u200b',
        'clearing code content then editing elsewhere must restore the empty code sentinel');
    assertHeightParity('clearing code content then editing below');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    clickCommand(editor, 'code-block');
    clickCommand(editor, 'code-block');
    const codeBlocks = [...editor.surface.querySelectorAll('pre code')];
    assertTrue(codeBlocks.length > 0 && codeBlocks.every((code) => code.textContent === '\u200b'),
        'every empty code block after repeated commands must retain its sentinel');
    assertHeightParity('clicking code-block twice on an empty field');
}

export function testTypingInCodeBlockPreservesCaretWithTrailingNewline(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('```\ncode\n\n```\n\nbelow');
    placeCaretAtOffset(editor.surface, 'code\n', 4);
    typeCharacters(editor, 'X');
    assertEqual(control.value, '```\ncodeX\n\n```\n\nbelow');
    typeCharacters(editor, 'Y');
    assertEqual(control.value, '```\ncodeXY\n\n```\n\nbelow',
        'typing after X before a code trailing newline must keep the caret after X');
    assertHeightParity('typing at the end of code before a trailing newline');

    editor.setValue('```\ncode\n\n```\n\nbelow');
    placeCaretAtOffset(editor.surface, 'code\n', 2);
    typeCharacters(editor, 'X');
    assertEqual(control.value, '```\ncoXde\n\n```\n\nbelow');
    typeCharacters(editor, 'Y');
    assertEqual(control.value, '```\ncoXYde\n\n```\n\nbelow',
        'typing mid-code with a trailing newline must keep the caret after X');
    assertHeightParity('typing mid-code with a trailing newline');

    editor.setValue('```\ncode\n```\n\nbelow');
    placeCaretAtOffset(editor.surface, 'code', 2);
    typeCharacters(editor, 'X');
    typeCharacters(editor, 'Y');
    assertEqual(control.value, '```\ncoXYde\n```\n\nbelow');
    assertHeightParity('typing mid-code without a trailing newline');
}

export function testTypingHorizontalRulePreservesEscapedTildeAndPipeMetadata(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    for (const [raw, visible, expected, selector] of [
        ['a \\~b\\~ c', 'a ~b~ c', 'a\n\n---\n\n\\~b\\~ c', 's'],
        ['a \\|b\\| c', 'a |b| c', 'a\n\n---\n\n\\|b\\| c', '.wysiwyg-spoiler'],
        ['- a \\~b\\~ c', 'a ~b~ c', '- a\n\n---\n\n\\~b\\~ c', 's'],
        ['- a \\|b\\| c', 'a |b| c', '- a\n\n---\n\n\\|b\\| c', '.wysiwyg-spoiler'],
        ['> a \\~b\\~ c', 'a ~b~ c', '> a\n>\n> ---\n>\n> \\~b\\~ c\n\n', 'blockquote s'],
        ['> a \\|b\\| c', 'a |b| c', '> a\n>\n> ---\n>\n> \\|b\\| c\n\n', 'blockquote .wysiwyg-spoiler'],
    ]) {
        editor.setValue(raw);
        placeCaretAtOffset(editor.surface, visible, 2);
        typeCharacters(editor, '---');
        assertEqual(control.value, expected,
            `typing --- in ${JSON.stringify(raw)} must preserve escaped ~/| metadata`);
        assertEqual(editor.serialize(), expected);
        assertEqual(editor.surface.querySelector(selector), null);
        assertHeightParity(`typing --- in ${JSON.stringify(raw)}`);
    }

    editor.setValue('a \\~b\\~ c');
    placeCaretAtOffset(editor.surface, 'a ~b~ c', 3);
    typeCharacters(editor, '---');
    assertEqual(control.value, 'a \\~\n\n---\n\nb\\~ c',
        'typing --- inside an escaped token must preserve metadata on both split fragments');
    assertEqual(editor.surface.querySelector('s'), null);
    assertHeightParity('typing --- inside an escaped token');

    editor.setValue('a \\|b\\| c');
    placeCaretAtOffset(editor.surface, 'a |b| c', 3);
    typeCharacters(editor, '---');
    assertEqual(control.value, 'a \\|\n\n---\n\nb\\| c',
        'typing --- inside an escaped pipe token must preserve metadata on both split fragments');
    assertEqual(editor.surface.querySelector('.wysiwyg-spoiler'), null);
    assertHeightParity('typing --- inside an escaped pipe token');
}

export function testOddAllBlankRawValuesNormalizeConsistently(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    editor.setValue('\n');
    assertEqual(control.value, '', 'a single newline must normalize to the empty raw value');
    assertEqual(editor.serialize(), '');
    assertEqual(editor.surface.children.length, 1);
    assertHeightParity('normalizing a single newline');

    editor.setValue('\n\n\n');
    assertEqual(control.value, '\n\n',
        'three newlines must normalize to two blank paragraphs');
    assertEqual(editor.serialize(), '\n\n');
    assertEqual(editor.surface.children.length, 2);
    assertHeightParity('normalizing three newlines');

    editor.setValue('\n\n');
    assertEqual(control.value, '\n\n');
    assertEqual(editor.serialize(), '\n\n');
    assertEqual(editor.surface.children.length, 2);

    editor.setValue('\n\n\n\n');
    assertEqual(control.value, '\n\n\n\n');
    assertEqual(editor.serialize(), '\n\n\n\n');
    assertEqual(editor.surface.children.length, 3);
    assertHeightParity('round-tripping four newlines');
}

export function testRejectedMaxlengthPasteAfterBlockEscapePreservesState(fixture) {
    const assertHeightParity = (control, editor, label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };

    for (const [label, maxLength, raw, needle, editNeedle, expectedEdited] of [
        ['heading', 13, '# Title\n\naf', 'Title', 'af', '# Title\n\nafZ'],
        ['heading-exact-budget', 14, '# Title\n\nafter', 'Title', null, null],
        ['list', 11, '- one\n\naf', 'one', 'af', '- one\n\nafZ'],
        ['quote', 17, '> quoted\n\nafter', 'quoted', 'after', '> quoted\n\nafterZ'],
        ['code', 18, '```\ncode\n```\n\naf', 'code', 'af', '```\ncode\n```\n\nafZ'],
    ]) {
        const control = document.createElement('textarea');
        control.setAttribute('maxlength', String(maxLength));
        control.value = raw;
        fixture.append(control);
        const editor = attachWysiwygEditor(control);
        try {
            placeCaretInText(editor.surface, needle, 'end');
            pressKey(editor.surface, 'Escape');
            const initialChildren = editor.surface.children.length;
            const initialHeight = editor.surface.getBoundingClientRect().height;
            pasteIntoEditor(editor, '12345678901234567890');
            assertEqual(control.value, raw,
                `${label} rejected paste after block Escape must keep the raw value`);
            assertEqual(editor.serialize(), raw,
                `${label} rejected paste after block Escape must keep serialization`);
            assertEqual(editor.surface.children.length, initialChildren,
                `${label} rejected paste after block Escape must not add a phantom paragraph`);
            assertTrue(Math.abs(editor.surface.getBoundingClientRect().height - initialHeight) <= 1,
                `${label} rejected paste after block Escape must keep the live height`);
            const range = window.getSelection().getRangeAt(0);
            assertTrue(range.getClientRects().length > 0,
                `${label} rejected paste after block Escape must keep a visible caret`);
            if (editNeedle !== null) {
                placeCaretInText(editor.surface, editNeedle, 'end');
                typeCharacters(editor, 'Z');
                assertEqual(control.value, expectedEdited,
                    `${label} editing after a rejected paste must not be blocked by a phantom paragraph`);
                assertHeightParity(control, editor, `${label} editing after a rejected paste`);
            }

            editor.setValue(raw);
            placeCaretInText(editor.surface, needle, 'end');
            pressKey(editor.surface, 'Escape');
            pasteIntoEditor(editor, '12345678901234567890');
            pressKey(editor.surface, 'Backspace');
            assertEqual(control.value, raw,
                `${label} Backspace after a rejected paste must leave the pending Escape state intact`);
            assertEqual(editor.serialize(), raw);
            assertHeightParity(control, editor, `${label} Backspace after a rejected paste`);
        } finally {
            editor.destroy();
        }
    }

    const partialControl = document.createElement('textarea');
    partialControl.setAttribute('maxlength', '15');
    partialControl.value = '# Title\n\naf';
    fixture.append(partialControl);
    const partialEditor = attachWysiwygEditor(partialControl);
    try {
        placeCaretInText(partialEditor.surface, 'Title', 'end');
        pressKey(partialEditor.surface, 'Escape');
        pasteIntoEditor(partialEditor, '12345678901234567890');
        assertEqual(partialControl.value, '# Title\n\n12\n\naf',
            'a partially fitting paste after block Escape must truncate into the new plain paragraph');
        assertEqual(partialEditor.serialize(), '# Title\n\n12\n\naf');
        assertHeightParity(partialControl, partialEditor, 'partial paste after block Escape');
    } finally {
        partialEditor.destroy();
    }

    const reuseControl = document.createElement('textarea');
    reuseControl.setAttribute('maxlength', '9');
    reuseControl.value = '# Title\n\n';
    fixture.append(reuseControl);
    const reuseEditor = attachWysiwygEditor(reuseControl);
    try {
        placeCaretInText(reuseEditor.surface, 'Title', 'end');
        pressKey(reuseEditor.surface, 'Escape');
        const initialChildren = reuseEditor.surface.children.length;
        pasteIntoEditor(reuseEditor, '12345678901234567890');
        assertEqual(reuseControl.value, '# Title\n\n',
            'rejected paste after block Escape with a trailing blank must keep the raw value');
        assertEqual(reuseEditor.serialize(), '# Title\n\n');
        assertEqual(reuseEditor.surface.children.length, initialChildren,
            'rejected paste after block Escape with a trailing blank must not add a paragraph');
        pressKey(reuseEditor.surface, 'Backspace');
        assertEqual(reuseControl.value, '# Title\n\n',
            'Backspace after rejected trailing-blank paste must leave the pending Escape state intact');
        assertHeightParity(reuseControl, reuseEditor, 'rejected trailing-blank paste after block Escape');
    } finally {
        reuseEditor.destroy();
    }
}

export function testRejectedMaxlengthTypingAfterBlockEscapeKeepsPendingState(fixture) {
    const assertHeightParity = (control, editor, label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const dispatchInsert = (editor, data) => {
        const event = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertText',
            data,
        });
        editor.surface.dispatchEvent(event);
        return event;
    };
    const pressed = (editor, command) => editor.element
        .querySelector(`[data-wysiwyg-command="${command}"]`)
        .getAttribute('aria-pressed');

    const headingControl = document.createElement('textarea');
    headingControl.setAttribute('maxlength', '13');
    headingControl.value = '# Title\n\naf';
    fixture.append(headingControl);
    const headingEditor = attachWysiwygEditor(headingControl);
    try {
        placeCaretInText(headingEditor.surface, 'Title', 'end');
        pressKey(headingEditor.surface, 'Escape');
        assertEqual(pressed(headingEditor, 'heading'), 'false');
        const xEvent = dispatchInsert(headingEditor, 'X');
        assertTrue(xEvent.defaultPrevented,
            'maxlength-rejected typing after block Escape must be intercepted');
        assertEqual(headingControl.value, '# Title\n\naf');
        assertEqual(headingEditor.serialize(), '# Title\n\naf');
        assertEqual(pressed(headingEditor, 'heading'), 'false',
            'a rejected typed character must keep the block-format Escape suppressed');
        assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
        dispatchInsert(headingEditor, 'Y');
        assertEqual(headingControl.value, '# Title\n\naf',
            'a second rejected typed character must still target the pending plain paragraph');
        assertEqual(headingEditor.serialize(), '# Title\n\naf');
        assertEqual(pressed(headingEditor, 'heading'), 'false');
        assertEqual(headingEditor.surface.querySelectorAll('p').length, 2);
        assertHeightParity(headingControl, headingEditor,
            'rejected typed characters after heading Escape');
    } finally {
        headingEditor.destroy();
    }

    const listControl = document.createElement('textarea');
    listControl.setAttribute('maxlength', '4');
    listControl.value = '- ';
    fixture.append(listControl);
    const listEditor = attachWysiwygEditor(listControl);
    try {
        placeCaretInBlock(listEditor.surface.querySelector('li'));
        pressKey(listEditor.surface, 'Escape');
        assertEqual(pressed(listEditor, 'bullet-list'), 'false');
        assertTrue(dispatchInsert(listEditor, 'X').defaultPrevented);
        assertEqual(listControl.value, '- ');
        assertEqual(listEditor.serialize(), '- ');
        assertEqual(pressed(listEditor, 'bullet-list'), 'false');
        assertTrue(dispatchInsert(listEditor, 'Y').defaultPrevented);
        assertEqual(listControl.value, '- ',
            'rejected typing after empty-list Escape must stay out of the list item');
        assertEqual(listEditor.serialize(), '- ');
        assertEqual(listEditor.surface.querySelectorAll('p').length, 0);
        assertHeightParity(listControl, listEditor,
            'rejected typed characters after empty-list Escape');
    } finally {
        listEditor.destroy();
    }

    const pasteControl = document.createElement('textarea');
    pasteControl.setAttribute('maxlength', '13');
    pasteControl.value = '# Title\n\naf';
    fixture.append(pasteControl);
    const pasteEditor = attachWysiwygEditor(pasteControl);
    try {
        placeCaretInText(pasteEditor.surface, 'Title', 'end');
        pressKey(pasteEditor.surface, 'Escape');
        pasteIntoEditor(pasteEditor, '12345678901234567890');
        assertEqual(pasteControl.value, '# Title\n\naf');
        assertEqual(pressed(pasteEditor, 'heading'), 'false');
        assertTrue(dispatchInsert(pasteEditor, 'X').defaultPrevented);
        assertEqual(pasteControl.value, '# Title\n\naf');
        assertEqual(pressed(pasteEditor, 'heading'), 'false',
            'rejected typing after a rejected paste must keep Heading suppressed');
        pressKey(pasteEditor.surface, 'Backspace');
        assertEqual(pasteControl.value, '# Title\n\naf',
            'Backspace after rejected typing must not delete the heading character');
        assertEqual(pressed(pasteEditor, 'heading'), 'false');
        assertTrue(dispatchInsert(pasteEditor, 'Y').defaultPrevented);
        assertEqual(pasteControl.value, '# Title\n\naf',
            'typing after rejected typing and Backspace must still target the plain paragraph');
        assertEqual(pasteEditor.serialize(), '# Title\n\naf');
        assertEqual(pressed(pasteEditor, 'heading'), 'false');
        assertHeightParity(pasteControl, pasteEditor,
            'rejected paste then rejected typing after heading Escape');
    } finally {
        pasteEditor.destroy();
    }
}

export function testBackspaceDeleteAfterBlockEscapePreservesPendingPlainParagraph(fixture) {
    const assertHeightParity = (control, editor, label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertNoBlockActive = (editor, label) => {
        for (const command of ['heading', 'bullet-list', 'blockquote', 'code-block']) {
            const button = editor.element.querySelector(`[data-wysiwyg-command="${command}"]`);
            assertEqual(button.getAttribute('aria-pressed'), 'false',
                `${label} must keep ${command} inactive`);
        }
    };

    for (const [label, raw, needle, key, expected] of [
        ['heading-backspace', '# Title\n\nafter', 'Title', 'Backspace', '# Title\n\nX\n\nafter'],
        ['heading-delete', '# Title\n\nafter', 'Title', 'Delete', '# Title\n\nX\n\nafter'],
        ['list-backspace', '- one\n- two', 'two', 'Backspace', '- one\n- two\n\nX'],
        ['list-delete', '- one\n- two', 'two', 'Delete', '- one\n- two\n\nX'],
        ['quote-backspace', '> quoted\n\nafter', 'quoted', 'Backspace', '> quoted\n\nX\n\nafter'],
        ['code-backspace', '```\ncode\n```\n\nafter', 'code', 'Backspace', '```\ncode\n```\n\nX\n\nafter'],
    ]) {
        const {control, editor} = createAttachedEditor(fixture, 'textarea', raw);
        try {
            placeCaretInText(editor.surface, needle, 'end');
            pressKey(editor.surface, 'Escape');
            pressKey(editor.surface, key);
            assertEqual(control.value, raw, `${label} must leave the raw value unchanged`);
            assertEqual(editor.serialize(), raw, `${label} must keep serialization synchronized`);
            assertNoBlockActive(editor, `${label} no-op`);
            typeCharacters(editor, 'X');
            assertEqual(control.value, expected,
                `${label} must keep the pending plain paragraph for subsequent typing`);
            assertEqual(editor.serialize(), expected);
            assertNoBlockActive(editor, `${label} typing`);
            assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
            assertHeightParity(control, editor, label);
        } finally {
            editor.destroy();
        }
    }
}

export function testEnterAfterBlockEscapeContinuesPlainParagraph(fixture) {
    const assertHeightParity = (control, editor, label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertNoBlockActive = (editor, label) => {
        for (const command of ['heading', 'bullet-list', 'blockquote', 'code-block']) {
            const button = editor.element.querySelector(`[data-wysiwyg-command="${command}"]`);
            assertEqual(button.getAttribute('aria-pressed'), 'false',
                `${label} must keep ${command} inactive`);
        }
    };

    for (const [label, raw, needle, shift, expected, expectedListItems] of [
        ['list-enter', '- one\n- two', 'two', false, '- one\n- two\n\n', 2],
        ['list-shift-enter', '- one\n- two', 'two', true, '- one\n- two\n\n', 2],
        ['list-trailing-enter', '- one\n- two\n\n', 'two', false, '- one\n- two\n\n', 2],
        ['quote-enter', '> quoted', 'quoted', false, '> quoted\n\n', 0],
        ['quote-shift-enter', '> quoted', 'quoted', true, '> quoted\n\n', 0],
        ['quote-after-enter', '> quoted\n\nafter', 'quoted', false, '> quoted\n\n\n\nafter', 0],
        ['code-enter', '```\ncode\n```', 'code', false, '```\ncode\n```\n\n', 0],
        ['code-shift-enter', '```\ncode\n```', 'code', true, '```\ncode\n```\n\n', 0],
        ['code-after-enter', '```\ncode\n```\n\nafter', 'code', false, '```\ncode\n```\n\n\n\nafter', 0],
        ['heading-after-enter', '# Title\n\nafter', 'Title', false, '# Title\n\n\n\nafter', 0],
    ]) {
        const {control, editor} = createAttachedEditor(fixture, 'textarea', raw);
        try {
            placeCaretInText(editor.surface, needle, 'end');
            pressKey(editor.surface, 'Escape');
            pressKey(editor.surface, 'Enter', shift ? {shiftKey: true} : {});
            assertEqual(control.value, expected,
                `${label} must continue in a fresh plain paragraph after the block`);
            assertEqual(editor.serialize(), expected);
            assertNoBlockActive(editor, label);
            const range = window.getSelection().getRangeAt(0);
            assertTrue(range.collapsed && range.getClientRects().length > 0,
                `${label} must leave a visible caret in the plain paragraph`);
            assertEqual(editor.surface.querySelectorAll('li').length, expectedListItems);
            assertEqual(editor.surface.querySelectorAll('blockquote p').length,
                raw.startsWith('> ') ? 1 : 0);
            if (raw.startsWith('```')) {
                assertEqual(editor.surface.querySelector('pre code')?.textContent, 'code',
                    `${label} must not insert a newline into the code block`);
            }
            assertHeightParity(control, editor, label);
        } finally {
            editor.destroy();
        }
    }

    const maxControl = document.createElement('textarea');
    maxControl.setAttribute('maxlength', '8');
    maxControl.value = '# Title';
    fixture.append(maxControl);
    const maxEditor = attachWysiwygEditor(maxControl);
    try {
        placeCaretInText(maxEditor.surface, 'Title', 'end');
        pressKey(maxEditor.surface, 'Escape');
        pressKey(maxEditor.surface, 'Enter');
        assertEqual(maxControl.value, '# Title',
            'a maxlength-rejected Enter after block Escape must keep the raw value');
        assertEqual(maxEditor.serialize(), '# Title');
        assertEqual(maxEditor.surface.children.length, 1);
        assertNoBlockActive(maxEditor, 'maxlength-rejected Enter');
        assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
        pressKey(maxEditor.surface, 'Backspace');
        assertEqual(maxControl.value, '# Title',
            'a rejected Enter must restore the pending Escape state');
        assertHeightParity(maxControl, maxEditor, 'maxlength-rejected Enter after block Escape');
    } finally {
        maxEditor.destroy();
    }
}

export function testNoOpArrowKeysAfterBlockEscapePreservePendingState(fixture) {
    const assertHeightParity = (control, editor, label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertNoBlockActive = (editor, label) => {
        for (const command of ['heading', 'bullet-list', 'blockquote', 'code-block']) {
            const button = editor.element.querySelector(`[data-wysiwyg-command="${command}"]`);
            assertEqual(button.getAttribute('aria-pressed'), 'false',
                `${label} must keep ${command} inactive`);
        }
    };

    for (const [label, raw, needle, arrow, expected] of [
        ['list-arrow-down', '- one\n- two', 'two', 'ArrowDown', '- one\n- two\n\nX'],
        ['heading-arrow-down', '# Title', 'Title', 'ArrowDown', '# Title\n\nX'],
        ['heading-arrow-up', '# Title', 'Title', 'ArrowUp', '# Title\n\nX'],
    ]) {
        const {control, editor} = createAttachedEditor(fixture, 'textarea', raw);
        try {
            placeCaretInText(editor.surface, needle, 'end');
            pressKey(editor.surface, 'Escape');
            pressKey(editor.surface, arrow);
            assertEqual(control.value, raw, `${label} must leave the raw value unchanged`);
            assertEqual(editor.serialize(), raw);
            assertNoBlockActive(editor, `${label} after arrow`);
            typeCharacters(editor, 'X');
            assertEqual(control.value, expected,
                `${label} must keep the pending plain paragraph for typing`);
            assertEqual(editor.serialize(), expected);
            assertNoBlockActive(editor, `${label} typing`);
            assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
            assertHeightParity(control, editor, label);
        } finally {
            editor.destroy();
        }
    }

    const {control, editor} = createAttachedEditor(fixture, 'textarea', '# Title');
    try {
        placeCaretInText(editor.surface, 'Title', 'end');
        pressKey(editor.surface, 'Escape');
        placeCaretInText(editor.surface, 'Title', 'start');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '# XTitle',
            'an actual selection change after block Escape must clear the pending state');
        assertEqual(editor.serialize(), '# XTitle');
    } finally {
        editor.destroy();
    }
}

export function testHarmlessKeysAndAlternatePastePreserveBlockEscapePendingState(fixture) {
    const assertHeightParity = (control, editor, label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertNoBlockActive = (editor, label) => {
        for (const command of ['heading', 'bullet-list', 'blockquote', 'code-block']) {
            const button = editor.element.querySelector(`[data-wysiwyg-command="${command}"]`);
            assertEqual(button.getAttribute('aria-pressed'), 'false',
                `${label} must keep ${command} inactive`);
        }
    };

    for (const [label, raw, needle, key, options, expected] of [
        ['heading-copy', '# Title', 'Title', 'c', {ctrlKey: true}, '# Title\n\nX'],
        ['list-copy', '- one\n- two', 'two', 'c', {ctrlKey: true}, '- one\n- two\n\nX'],
        ['heading-capslock', '# Title', 'Title', 'CapsLock', {}, '# Title\n\nX'],
        ['heading-f2', '# Title', 'Title', 'F2', {}, '# Title\n\nX'],
        ['heading-undo-noop', '# Title', 'Title', 'z', {ctrlKey: true}, '# Title\n\nX'],
    ]) {
        const {control, editor} = createAttachedEditor(fixture, 'textarea', raw);
        try {
            placeCaretInText(editor.surface, needle, 'end');
            pressKey(editor.surface, 'Escape');
            assertNoBlockActive(editor, `${label} before harmless key`);
            pressKey(editor.surface, key, options);
            assertEqual(control.value, raw, `${label} harmless key must keep the raw value`);
            assertEqual(editor.serialize(), raw);
            assertNoBlockActive(editor, `${label} after harmless key`);
            assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
            typeCharacters(editor, 'X');
            assertEqual(control.value, expected,
                `${label} must preserve the pending plain paragraph for typing`);
            assertEqual(editor.serialize(), expected);
            assertNoBlockActive(editor, `${label} typing`);
            assertHeightParity(control, editor, label);
        } finally {
            editor.destroy();
        }
    }

    for (const [label, raw, needle, expected] of [
        ['heading-shift-insert', '# Title', 'Title', '# Title\n\nPASTED'],
        ['list-shift-insert', '- one\n- two', 'two', '- one\n- two\n\nPASTED'],
    ]) {
        const {control, editor} = createAttachedEditor(fixture, 'textarea', raw);
        try {
            placeCaretInText(editor.surface, needle, 'end');
            pressKey(editor.surface, 'Escape');
            assertNoBlockActive(editor, `${label} before paste`);
            pressKey(editor.surface, 'Insert', {shiftKey: true});
            pasteIntoEditor(editor, 'PASTED');
            assertEqual(control.value, expected,
                `${label} paste after block Escape must use a plain paragraph`);
            assertEqual(editor.serialize(), expected);
            assertNoBlockActive(editor, `${label} after paste`);
            assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);
            assertHeightParity(control, editor, label);
        } finally {
            editor.destroy();
        }
    }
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
        const descriptionLabel = section.querySelector(`label[for="${surface.id}"]`);
        assertTrue(descriptionLabel !== null, 'the description label should point at the visible surface');
        descriptionLabel.click();
        assertEqual(document.activeElement, surface,
            'clicking the description label should focus the edit surface');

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
        const composerLabel = form.querySelector(`label[for="${composerSurface.id}"]`);
        assertTrue(composerLabel !== null, 'the comment composer label should point at the visible surface');
        composerLabel.click();
        assertEqual(document.activeElement, composerSurface,
            'clicking the comment composer label should focus the edit surface');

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

export function testEnterConvertsTypedMarkdownHeadingsAndLists(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertVisibleCaret = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(window.getSelection().rangeCount > 0 && range.collapsed
            && range.getClientRects().length > 0,
            `${label} must leave a visible caret`);
    };

    for (const [typed, expectedPrefix, selector] of [
        ['- first item', '- first item\n- ', 'ul.wysiwyg-list'],
        ['* first item', '- first item\n- ', 'ul.wysiwyg-list'],
        ['1. first item', '1. first item\n2. ', 'ol.wysiwyg-list'],
    ]) {
        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, typed);
        assertEqual(control.value, typed[0] === '-' ? '\\- first item'
            : (typed[0] === '*' ? '\\* first item' : '1\\. first item'),
        'typing a markdown list line must stay escaped in a paragraph until Enter');
        pressKey(editor.surface, 'Enter');
        assertEqual(control.value, expectedPrefix,
            `Enter after typing ${JSON.stringify(typed)} must create a markdown list`);
        assertEqual(editor.serialize(), expectedPrefix,
            `Enter after typing ${JSON.stringify(typed)} must keep serialization synchronized`);
        const list = editor.surface.querySelector(selector);
        assertTrue(list !== null, `Enter after typing ${JSON.stringify(typed)} must create ${selector}`);
        const items = [...list.querySelectorAll(':scope > li')];
        assertEqual(items.length, 2);
        assertEqual(items[0].textContent, 'first item');
        assertEqual(items[1].textContent.replaceAll('\u200b', ''), '');
        assertTrue(items[1].querySelector('br[data-wysiwyg-placeholder]') !== null);
        assertVisibleCaret(`Enter after typed list ${JSON.stringify(typed)}`);
        typeCharacters(editor, 'second');
        const completed = expectedPrefix.endsWith('2. ')
            ? '1. first item\n2. second'
            : '- first item\n- second';
        assertEqual(control.value, completed);
        editor.setValue(completed);
        assertEqual([...editor.surface.querySelectorAll(`${selector} > li`)]
            .map((li) => li.textContent).join('|'), 'first item|second',
        'converted lists must round-trip through the parser');
        assertHeightParity(`converted list ${JSON.stringify(typed)}`);
    }

    for (const [marker, level] of [['#', 1], ['##', 2], ['###', 3]]) {
        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, `${marker} Headline ${level}`);
        pressKey(editor.surface, 'Enter');
        const heading = editor.surface.querySelector(`.wysiwyg-heading--${level}`);
        assertTrue(heading !== null, `Enter after typing ${marker} Headline must create a level-${level} heading`);
        assertEqual(heading.textContent, `Headline ${level}`);
        assertEqual(heading.getAttribute('role'), 'heading');
        assertEqual(heading.getAttribute('aria-level'), String(level));
        const expected = `${marker} Headline ${level}\n\n`;
        assertEqual(control.value, expected,
            `Enter after typing ${marker} Headline must serialize as markdown`);
        assertEqual(editor.serialize(), expected);
        const nextParagraph = [...editor.surface.querySelectorAll('p')].at(-1);
        assertTrue(nextParagraph !== null && nextParagraph !== heading
            && nextParagraph.querySelector('br[data-wysiwyg-placeholder]') !== null);
        assertTrue(nextParagraph.contains(window.getSelection().anchorNode));
        assertVisibleCaret(`Enter after typed heading ${marker}`);
        typeCharacters(editor, 'next');
        assertEqual(control.value, `${expected}next`);
        editor.setValue(control.value);
        assertEqual(editor.surface.querySelector(`.wysiwyg-heading--${level}`)?.textContent,
            `Headline ${level}`, 'converted headings must round-trip through the parser');
        assertEqual(editor.surface.querySelectorAll('.wysiwyg-heading').length, 1);
        assertHeightParity(`converted heading ${marker}`);
    }
}

export function testBackspaceAfterListAndInEmptyListItems(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertVisibleCaret = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `${label} must leave a visible caret`);
    };
    const emptyItemsText = () => [...editor.surface.querySelectorAll('li')]
        .map((li) => li.textContent.replaceAll('\u200b', '')).join('|');

    editor.setValue('- item\n\nafter');
    placeCaretInText(editor.surface, 'after', 'start');
    let event = pressKey(editor.surface, 'Backspace');
    assertTrue(event.defaultPrevented,
        'Backspace at the start of a paragraph after a list must be handled');
    assertEqual(control.value, '- itemafter',
        'Backspace at the start of a paragraph after a list must merge it into the last item');
    assertEqual(editor.serialize(), '- itemafter');
    assertEqual(editor.surface.querySelectorAll('p').length, 0);
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'itemafter');
    assertVisibleCaret('merging a paragraph after a list');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- itemXafter',
        'the caret must land at the merged paragraph start inside the list item');
    assertHeightParity('merging a paragraph after a list');

    editor.setValue('1. one\n\n');
    placeCaretInBlock([...editor.surface.querySelectorAll('p')].at(-1));
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '1. one',
        'Backspace in an empty paragraph after an ordered list must move into the list');
    assertEqual(editor.surface.querySelectorAll('p').length, 0);
    assertEqual(editor.surface.querySelector('ol > li')?.textContent, 'one');
    assertVisibleCaret('backspace into an ordered list');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '1. oneX');

    for (const [raw, expected, caretText] of [
        ['- one\n- ', '- one', 'one'],
        ['1. one\n2. ', '1. one', 'one'],
    ]) {
        editor.setValue(raw);
        const emptyItem = [...editor.surface.querySelectorAll('li')].at(-1);
        placeCaretInBlock(emptyItem);
        event = pressKey(editor.surface, 'Backspace');
        assertTrue(event.defaultPrevented,
            `Backspace in an empty list item of ${JSON.stringify(raw)} must be handled`);
        assertEqual(control.value, expected,
            `Backspace in an empty list item of ${JSON.stringify(raw)} must delete the item`);
        assertEqual(editor.serialize(), expected);
        assertEqual(editor.surface.querySelectorAll('li').length, 1);
        assertEqual(editor.surface.querySelector('li')?.textContent, caretText);
        assertVisibleCaret(`deleting an empty list item of ${JSON.stringify(raw)}`);
        typeCharacters(editor, 'X');
        assertEqual(control.value, `${expected}X`,
            'Backspace in an empty trailing list item must move the caret to the previous item end');
        assertHeightParity(`deleting an empty list item of ${JSON.stringify(raw)}`);
    }

    editor.setValue('- one\n- \n- two');
    placeCaretInBlock([...editor.surface.querySelectorAll('li')][1]);
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '- one\n- two');
    assertEqual(emptyItemsText(), 'one|two');
    assertTrue(window.getSelection().anchorNode?.parentElement?.textContent.startsWith('one'),
        'deleting a middle empty list item must move the caret to the previous item');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- oneX\n- two');

    editor.setValue('- \n- one');
    placeCaretInBlock(editor.surface.querySelector('li'));
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '- one',
        'deleting an empty first list item must keep the remaining list');
    assertEqual(editor.surface.querySelectorAll('li').length, 1);
    assertVisibleCaret('deleting an empty first list item');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- Xone',
        'deleting an empty first list item must place the caret at the next item start');

    editor.setValue('- ');
    placeCaretInBlock(editor.surface.querySelector('li'));
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '',
        'deleting the only empty list item must leave list mode');
    assertEqual(editor.surface.querySelector('ul, ol'), null);
    assertTrue(editor.surface.querySelector('p') !== null);
    assertVisibleCaret('deleting the only empty list item');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'X');
    assertHeightParity('deleting the only empty list item');

    editor.setValue('- parent\n  - ');
    placeCaretInBlock(editor.surface.querySelector('ul > li ul > li'));
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '- parent',
        'deleting the only empty nested list item must leave the nested list');
    assertEqual(editor.surface.querySelector('ul > li ul'), null);
    assertVisibleCaret('deleting the only empty nested list item');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- parentX');
    assertHeightParity('deleting an empty nested list item');
}

export function testBackspaceAfterListDoesNotCrossBlockquoteBoundaries(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');

    for (const [raw, quoteText] of [
        ['- item\n\n> quote', 'quote'],
        ['- item\n\n> > deep', 'deep'],
    ]) {
        editor.setValue(raw);
        const valueBefore = control.value;
        const serializedBefore = editor.serialize();
        placeCaretInText(editor.surface, quoteText, 'start');
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, valueBefore,
            'Backspace at the start of a blockquote paragraph after a list must preserve both blocks');
        assertEqual(editor.serialize(), serializedBefore);
        assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'item',
            'the list item after a guarded blockquote Backspace must stay intact');
        assertEqual(editor.surface.querySelector('blockquote')?.textContent, quoteText,
            'the blockquote text after a guarded list Backspace must stay inside the quote');
        assertEqual(editor.surface.querySelectorAll('blockquote p').length, 1,
            'the blockquote paragraph must stay in its blockquote');
        assertEqual([...editor.surface.children].filter((child) => child.tagName === 'P').length, 1,
            'only the editable trailing paragraph may remain after the blockquote');
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            'blocked blockquote boundary Backspace must keep a visible caret');
    }

    editor.setValue('> - item\n>\n> after');
    placeCaretInText(editor.surface, 'after', 'start');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '> - itemafter\n\n',
        'Backspace must still merge a same-level paragraph after a list inside a blockquote');
    assertEqual(editor.serialize(), '> - itemafter\n\n');
    assertEqual(editor.surface.querySelector('blockquote ul > li')?.textContent, 'itemafter');
    assertEqual(editor.surface.querySelectorAll('blockquote p').length, 0);
}

export function testWysiwygStylesDefineEditorSurfaceToolbarAndMonospaceCode() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.wysiwyg-editor', 'position:relative') !== undefined,
        'the editor wrapper should anchor the overlay toolbar');
    assertTrue(findRule(rules, '.wysiwyg-source', 'position:absolute') !== undefined,
        'the original control should be hidden while keeping form value semantics');
    assertTrue(findRule(rules, '.wysiwyg-surface', 'min-height:') !== undefined,
        'the unified edit field should style the editable surface');
    const toolbarRule = findRule(rules, '.wysiwyg-toolbar', 'position:absolute');
    assertTrue(toolbarRule !== undefined,
        'the toolbar should be overlaid out of normal flow above the edit field');
    assertTrue(toolbarRule.text.includes('justify-content:flex-end'),
        'the toolbar should align buttons to the right edge');
    assertTrue(toolbarRule.text.includes('translatey(-100%)'),
        'the toolbar should sit above the surface without adding layout height');
    assertTrue(findRule(rules, '.wysiwyg-toolbar-button[aria-pressed="true"]', 'background:') !== undefined,
        'the active formatting button should be highlighted');
    assertTrue(findRule(rules, '.wysiwyg-hr') !== undefined,
        'horizontal rules should be styled');
    const codeRule = findRule(rules, '.wysiwyg-code-block', 'font-family:');
    assertTrue(codeRule !== undefined && codeRule.text.includes('monospace'),
        'code blocks should use a monospace font');
    assertTrue(findRule(rules, '.wysiwyg-spoiler', 'background:') !== undefined,
        'spoilers should be visually masked until revealed');
}

function dispatchDrop(editor, {plain = '', html = '', files = []} = {}) {
    const dataTransfer = new DataTransfer();
    if (plain !== '') {
        dataTransfer.setData('text/plain', plain);
    }
    if (html !== '') {
        dataTransfer.setData('text/html', html);
    }
    for (const file of files) {
        dataTransfer.items.add(file);
    }
    const event = new DragEvent('drop', {bubbles: true, cancelable: true, dataTransfer});
    editor.surface.dispatchEvent(event);
    return event;
}

export function testWysiwygSafeLinksRejectSchemesAndControlCharacters(fixture) {
    const source = [
        '[https](https://example.com/path)',
        '[mail](mailto:test@example.com)',
        '[js](javascript:alert(1))',
        '[upper](JaVaScRiPt:alert(1))',
        '[data](data:text/html,alert(1))',
        '[vb](vbscript:msgbox(1))',
        '[tab](java\tscript:alert(1))',
        '[c1](javascript:\u0080alert(1))',
        '[del](javascript:\u007falert(1))',
    ].join(' ');
    const view = renderContainer(source, fixture);
    const anchors = [...view.querySelectorAll('a.wysiwyg-link')];
    assertEqual(anchors.length, 2, 'only http(s) and mailto links may render as anchors');
    assertEqual(anchors[0].getAttribute('href'), 'https://example.com/path');
    assertEqual(anchors[1].getAttribute('href'), 'mailto:test@example.com');
    for (const anchor of anchors) {
        assertEqual(anchor.getAttribute('target'), '_blank');
        assertEqual(anchor.getAttribute('rel'), 'noopener noreferrer');
        assertEqual(anchor.getAttribute('onclick'), null);
    }
    for (const forbidden of [
        'javascript:alert(1)',
        'JaVaScRiPt:alert(1)',
        'data:text/html,alert(1)',
        'vbscript:msgbox(1)',
        'java\tscript:alert(1)',
        'javascript:\u0080alert(1)',
        'javascript:\u007falert(1)',
    ]) {
        assertTrue(view.textContent.includes(forbidden),
            `unsafe link syntax ${JSON.stringify(forbidden)} should remain literal text`);
    }
    assertEqual(
        [...view.querySelectorAll('[href]')]
            .filter((anchor) => /^\s*(?:javascript|data|vbscript):/i.test(anchor.getAttribute('href'))).length,
        0,
        'no rendered link may carry an active URL scheme',
    );
    assertNoMarkup(view, 'unsafe links must not inject markup');
    assertInertAttributes(view);

    const {control, editor} = createAttachedEditor(fixture, 'textarea', '[ok](https://example.com)');
    try {
        const anchor = editor.surface.querySelector('a.wysiwyg-link');
        assertTrue(anchor !== null, 'the safe link should render in the editor surface');
        const click = new MouseEvent('click', {bubbles: true, cancelable: true});
        anchor.dispatchEvent(click);
        assertTrue(click.defaultPrevented, 'editor link clicks must be blocked');
        assertEqual(control.value, '[ok](https://example.com)');
        assertEqual(anchor.getAttribute('target'), '_blank');
        assertEqual(anchor.getAttribute('rel'), 'noopener noreferrer');
    } finally {
        editor.destroy();
    }
}

export function testWysiwygDropAcceptsOnlyPlainTextAndStaysInert(fixture) {
    const hostileHtml = '<img src=x onerror="window.hostileDrop = 1"><script>window.hostileDrop = 1</script>';
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        const dragOver = new DragEvent('dragover', {
            bubbles: true,
            cancelable: true,
            dataTransfer: new DataTransfer(),
        });
        editor.surface.dispatchEvent(dragOver);
        assertTrue(dragOver.defaultPrevented, 'dragover must be accepted for custom plain-text drop handling');

        const htmlOnly = dispatchDrop(editor, {html: hostileHtml});
        assertTrue(htmlOnly.defaultPrevented);
        assertEqual(control.value, '', 'an HTML-only drop must be ignored');
        assertNoMarkup(editor.surface);
        assertEqual(window.hostileDrop, undefined);

        const fileDrop = dispatchDrop(editor, {
            files: [new File([hostileHtml], 'evil.html', {type: 'text/html'})],
        });
        assertTrue(fileDrop.defaultPrevented);
        assertEqual(control.value, '', 'a file drop must not insert file contents');
        assertNoMarkup(editor.surface);

        const plainHostile = '<img src=x onerror="window.hostileDrop = 1"> **bold**';
        const mixedDrop = dispatchDrop(editor, {plain: plainHostile, html: hostileHtml});
        assertTrue(mixedDrop.defaultPrevented);
        assertEqual(control.value, plainHostile, 'drop must insert the exact plain-text source');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
        assertNoMarkup(editor.surface, 'dropped text must never inject markup');
        assertInertAttributes(editor.surface);
        assertEqual(window.hostileDrop, undefined, 'dropped hostile payloads must not execute');
    } finally {
        editor.destroy();
    }
}

export function testWysiwygPasteUsesPlainTextOnlyAndStaysInert(fixture) {
    const hostileHtml = '<img src=x onerror="window.hostilePaste = 1"><script>window.hostilePaste = 1</script>';
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        const htmlOnly = new Event('paste', {bubbles: true, cancelable: true});
        Object.defineProperty(htmlOnly, 'clipboardData', {
            value: {
                getData: (type) => (type === 'text/html' ? hostileHtml : ''),
            },
        });
        editor.surface.dispatchEvent(htmlOnly);
        assertTrue(htmlOnly.defaultPrevented, 'paste must always prevent native HTML insertion');
        assertEqual(control.value, '', 'an HTML-only clipboard must be ignored');
        assertNoMarkup(editor.surface);
        assertEqual(window.hostilePaste, undefined);

        const plainHostile = '<img src=x onerror="window.hostilePaste = 1"> pasted';
        const mixed = new Event('paste', {bubbles: true, cancelable: true});
        Object.defineProperty(mixed, 'clipboardData', {
            value: {
                getData: (type) => (type === 'text/plain' ? plainHostile : hostileHtml),
            },
        });
        editor.surface.dispatchEvent(mixed);
        assertTrue(mixed.defaultPrevented);
        assertEqual(control.value, plainHostile, 'paste must insert the exact plain-text source');
        assertNoMarkup(editor.surface, 'pasted text must never inject markup');
        assertInertAttributes(editor.surface);
        assertEqual(window.hostilePaste, undefined, 'pasted hostile payloads must not execute');
    } finally {
        editor.destroy();
    }
}
