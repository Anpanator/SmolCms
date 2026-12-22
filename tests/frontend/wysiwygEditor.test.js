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
import {createAnchor} from '../../public/js/wysiwygSelection.js';
import {taskComment, taskDetail, taskProject} from './fixtures/taskFixtures.js';


function setModelSelection(editor, startPath, startOffset, endPath = startPath, endOffset = startOffset) {
    editor.surface.focus();
    editor.setSelection(createAnchor(startPath, startOffset), createAnchor(endPath, endOffset));
    document.dispatchEvent(new Event('selectionchange'));
}

function copyWithEvent(editor) {
    const data = {};
    const event = new Event('copy', {bubbles: true, cancelable: true});
    Object.defineProperty(event, 'clipboardData', {
        value: {
            setData(type, value) {
                data[type] = value;
            },
            getData(type) {
                return data[type] ?? '';
            },
        },
    });
    editor.surface.dispatchEvent(event);
    assertTrue(event.defaultPrevented);
    return data;
}

function pasteWithData(editor, payload) {
    const event = new Event('paste', {bubbles: true, cancelable: true});
    Object.defineProperty(event, 'clipboardData', {
        value: {
            getData(type) {
                return payload[type] ?? '';
            },
        },
    });
    editor.surface.dispatchEvent(event);
    assertTrue(event.defaultPrevented);
    return event;
}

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

export function testRawMarkdownRoundTripsAndEditsPreserveUntouchedLexemes(fixture) {
    const inputs = [
        '',
        '\n',
        '\n\n',
        '\n\n\n',
        'a\n',
        'a\n\n',
        'a\n\n\nb',
        'a\n\n\n\nb',
        'bold\n',
        'a\n\n b\n',
        '*italic* and **bold** and __under__ and a_b_c',
        '* two',
        '2. two',
        '-   spaced',
        '+ three',
        '-> arrow',
        '<-> both',
        'a_b_c',
        '> quote',
        '> quoted **bold**',
        '> first\n> second',
        '> outer\n> > inner',
        '>>> multi\nline two\n\nline four',
        '```\ncode\n```',
        '```js\nconst x = 1;\n```',
        '```const x = 1;```',
        '---',
        'above\n\n---\n\nbelow',
        '# Heading\n\n## Second\n\n### Third\n\n-# Subtle',
        '- one\n  - nested\n    - deeper\n- two',
        '1. first\n2. second',
        '- bullet\n1. ordered',
        '\\*not italic\\* \\`not code\\` \\\\ \\~\\~x\\~\\~',
        '~~strike~~ ||spoiler|| `code`',
        '***bold italic*** __*underline italic*__',
        '[docs](https://example.com/path) [mail](mailto:test@example.com)',
        '[bad](javascript:alert(1)) [ok](https://example.com/?q="<x>")',
        '<img src=x onerror="alert(1)"> **bold**',
        'line one\\\nline two',
        '**bold**\r\n\r\n> quote',
        'a\n\n- one\n  - two\n\n> q\n\n```\nc\n```\n',
        '  # indented heading',
        '> ',
        '> \n',
        '>>>',
        '>>> ',
        '> > ',
        'a\r\rb',
        '\r',
        'a\r',
    ];
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        for (const input of inputs) {
            editor.setValue(input);
            const normalizedInput = input.replaceAll('\r\n', '\n').replaceAll('\r', '\n');
            const expected = normalizedInput === '---' ? '---\n\n' : normalizedInput;
            assertEqual(control.value, normalizedInput,
                `setValue must keep raw source ${JSON.stringify(input)}`);
            assertEqual(editor.serialize(), expected,
                `serialize must round-trip unchanged source ${JSON.stringify(input)}`);
            assertFalse(editor.surface.innerHTML.includes('\u200b'),
                `render must not add U+200B for ${JSON.stringify(input)}`);
            assertFalse(editor.surface.innerHTML.includes('data-md-marker'));
            editor.setValue(control.value);
            assertEqual(editor.serialize(), expected, 'parse/serialize must be idempotent');
        }

        editor.setValue('*italic* and **bold** and __under__ and a_b_c');
        setModelSelection(editor, [0], editor.surface.textContent.length);
        typeCharacters(editor, 'X');
        assertEqual(control.value, '*italic* and **bold** and __under__ and a_b_cX',
            'editing the end must not rewrite untouched escape lexemes');
        assertEqual(editor.serialize(), control.value);

        const source = '* two\n\n2. two\n\n-   spaced\n\n+ three\n\n-> arrow\n';
        editor.setValue(source);
        setModelSelection(editor, [0, 'items', 0], 3);
        typeCharacters(editor, 'X');
        assertEqual(control.value, '* twoX\n\n2. two\n\n-   spaced\n\n+ three\n\n-> arrow\n',
            'editing one list item must preserve untouched markers, gap lexemes, and arrow syntax');
        editor.setValue(source);
        setModelSelection(editor, [4], 7);
        typeCharacters(editor, 'X');
        assertEqual(control.value, '* two\n\n2. two\n\n-   spaced\n\n+ three\n\n-> arrowX\n');
        assertEqual(editor.serialize(), control.value);
    } finally {
        editor.destroy();
    }
}

export function testLiveFormattedCopyAndBlankParagraphHaveNoSentinel(fixture) {
    const live = createAttachedEditor(fixture, 'textarea', '');
    const loaded = createAttachedEditor(fixture, 'textarea', '**bold**');
    const target = createAttachedEditor(fixture, 'textarea', '');
    try {
        placeCaretInBlock(live.editor.surface.querySelector('p'));
        typeCharacters(live.editor, '**bold**');
        assertEqual(live.control.value, '**bold**');
        assertEqual(live.editor.surface.querySelector('strong')?.textContent, 'bold');
        assertFalse(live.editor.surface.innerHTML.includes('\u200b'));

        setModelSelection(live.editor, [0], 0, [0], 4);
        const liveCopy = copyWithEvent(live.editor);
        setModelSelection(loaded.editor, [0], 0, [0], 4);
        const loadedCopy = copyWithEvent(loaded.editor);
        assertEqual(liveCopy['text/plain'], '**bold**');
        assertEqual(liveCopy['text/markdown'], '**bold**');
        assertEqual(liveCopy['text/plain'], loadedCopy['text/plain'],
            'live-typed and loaded formatting must copy identically');
        assertFalse(liveCopy['text/plain'].includes('\u200b'));

        setModelSelection(live.editor, [0], 4);
        pressKey(live.editor.surface, 'Enter');
        assertEqual(live.control.value, '**bold**\n\n');
        assertEqual(live.editor.surface.querySelectorAll('p').length, 2);
        assertTrue(live.editor.surface.querySelectorAll('p')[1]
            .querySelector('br[data-wysiwyg-placeholder]') !== null);
        assertFalse(live.editor.surface.innerHTML.includes('\u200b'));

        setModelSelection(live.editor, [0], 0, [1], 0);
        const allCopy = copyWithEvent(live.editor);
        assertEqual(allCopy['text/plain'], '**bold**\n\n');
        assertFalse(allCopy['text/plain'].includes('\u200b'));
        assertFalse(allCopy['text/markdown'].includes('\u200b'));
        assertEqual(allCopy['text/x-wysiwyg-plain'].includes('\u200b'), false);

        setModelSelection(target.editor, [0], 0);
        pasteWithData(target.editor, {'text/plain': allCopy['text/plain']});
        assertEqual(target.control.value, '**bold**\n\n');
        assertEqual(target.editor.surface.querySelectorAll('p').length, 2);
        assertFalse(target.editor.surface.innerHTML.includes('\u200b'));
    } finally {
        live.editor.destroy();
        loaded.editor.destroy();
        target.editor.destroy();
    }
}

export function testTrailingNewlinePasteAndSanitizedClipboardPolicy(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        pasteIntoEditor(editor, 'bold\n');
        assertEqual(control.value, 'bold\n');
        assertEqual(editor.surface.querySelectorAll('p').length, 1);
        assertEqual(editor.surface.querySelector('p')?.textContent, 'bold');
        assertFalse(editor.surface.innerHTML.includes('\u200b'));

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        pasteIntoEditor(editor, 'bold\r\n');
        assertEqual(control.value, 'bold\n');

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        pasteIntoEditor(editor, 'bold\n\n');
        assertEqual(control.value, 'bold\n\n');
        assertEqual(editor.surface.querySelectorAll('p').length, 2);
        assertTrue(editor.surface.querySelectorAll('p')[1]
            .querySelector('br[data-wysiwyg-placeholder]') !== null);

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        const htmlOnly = pasteWithData(editor, {
            'text/html': '<img src=x onerror="window.__wysiwygPasteHostile = 1">',
        });
        assertTrue(htmlOnly.defaultPrevented);
        assertEqual(control.value, '');
        assertNoMarkup(editor.surface);
        assertEqual(window.__wysiwygPasteHostile, undefined);

        const plainHostile = '<img src=x onerror="window.__wysiwygPasteHostile = 1"> pasted';
        pasteWithData(editor, {
            'text/plain': plainHostile,
            'text/html': '<img src=x onerror="window.__wysiwygPasteHostile = 1">',
        });
        assertEqual(control.value, plainHostile);
        assertNoMarkup(editor.surface, 'pasted HTML must stay literal text');
        assertEqual(window.__wysiwygPasteHostile, undefined);

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        pasteWithData(editor, {'text/markdown': '**md**', 'text/plain': 'plain'});
        assertEqual(control.value, '**md**', 'text/markdown takes precedence over text/plain');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'md');
    } finally {
        editor.destroy();
    }
}

export function testTypedMarkdownLinesConvertOnEnterWithoutRewritingSource(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        const cases = [
            ['- first item', '\\- first item', '- first item\n- ', 's', '- first item\n- s', 'ul.wysiwyg-list'],
            ['* first item', '\\* first item', '- first item\n- ', 's', '- first item\n- s', 'ul.wysiwyg-list'],
            ['1. first item', '1\\. first item', '1. first item\n2. ', 's', '1. first item\n2. s', 'ol.wysiwyg-list'],
            ['# Headline 1', '\\# Headline 1', '# Headline 1\n\n', 's', '# Headline 1\n\ns', '.wysiwyg-heading--1'],
            ['## Headline 2', '\\## Headline 2', '## Headline 2\n\n', 's', '## Headline 2\n\ns', '.wysiwyg-heading--2'],
            ['### Headline 3', '\\### Headline 3', '### Headline 3\n\n', 's', '### Headline 3\n\ns', '.wysiwyg-heading--3'],
        ];
        for (const [typed, before, after, next, completed, selector] of cases) {
            editor.setValue('');
            placeCaretInBlock(editor.surface.querySelector('p'));
            typeCharacters(editor, typed);
            assertEqual(control.value, before,
                `typing ${JSON.stringify(typed)} must stay escaped until Enter`);
            pressKey(editor.surface, 'Enter');
            assertEqual(control.value, after,
                `Enter after ${JSON.stringify(typed)} must convert the block`);
            assertTrue(editor.surface.querySelector(selector) !== null,
                `Enter after ${JSON.stringify(typed)} must render ${selector}`);
            typeCharacters(editor, next);
            assertEqual(control.value, completed);
            assertEqual(editor.serialize(), control.value);
        }
    } finally {
        editor.destroy();
    }
}

export function testUndoRedoAfterLiveMarkdownAndToolbarCommands(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '**bold**');
        assertEqual(control.value, '**bold**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

        pressKey(editor.surface, 'z', {ctrlKey: true});
        assertEqual(control.value, '**bold*');
        pressKey(editor.surface, 'z', {ctrlKey: true, shiftKey: true});
        assertEqual(control.value, '**bold**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');
        pressKey(editor.surface, 'z', {ctrlKey: true});
        pressKey(editor.surface, 'y', {ctrlKey: true});
        assertEqual(control.value, '**bold**');

        editor.setValue('hello world');
        setModelSelection(editor, [0], 0, [0], 11);
        clickCommand(editor, 'bold');
        assertEqual(control.value, '**hello world**');
        pressKey(editor.surface, 'z', {ctrlKey: true});
        assertEqual(control.value, 'hello world');
        pressKey(editor.surface, 'y', {ctrlKey: true});
        assertEqual(control.value, '**hello world**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'hello world');
    } finally {
        editor.destroy();
    }
}

export function testImeCompositionCommitsInPlainBoldAndList(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello world');
    try {
        setModelSelection(editor, [0], 5);
        editor.surface.dispatchEvent(new CompositionEvent('compositionstart', {bubbles: true, data: ''}));
        editor.surface.dispatchEvent(new CompositionEvent('compositionupdate', {bubbles: true, data: 'にほ'}));
        editor.surface.dispatchEvent(new CompositionEvent('compositionend', {bubbles: true, data: '日本'}));
        assertEqual(control.value, 'hello日本 world');

        editor.setValue('**bold** tail');
        setModelSelection(editor, [0], 4);
        editor.surface.dispatchEvent(new CompositionEvent('compositionstart', {bubbles: true, data: ''}));
        editor.surface.dispatchEvent(new CompositionEvent('compositionupdate', {bubbles: true, data: 'にほ'}));
        editor.surface.dispatchEvent(new CompositionEvent('compositionend', {bubbles: true, data: '日本'}));
        assertEqual(control.value, '**bold日本** tail');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold日本');

        editor.setValue('- one\n- two');
        setModelSelection(editor, [0, 'items', 0], 3);
        editor.surface.dispatchEvent(new CompositionEvent('compositionstart', {bubbles: true, data: ''}));
        editor.surface.dispatchEvent(new CompositionEvent('compositionupdate', {bubbles: true, data: 'にほ'}));
        editor.surface.dispatchEvent(new CompositionEvent('compositionend', {bubbles: true, data: '日本'}));
        assertEqual(control.value, '- one日本\n- two');
        assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'one日本');
        assertFalse(editor.surface.innerHTML.includes('\u200b'));
    } finally {
        editor.destroy();
    }
}

export function testNestedListQuoteCodeAndMultiBlockToolbarCommands(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        const source = '- one\n  - nested a\n  - nested b\n- two';
        editor.setValue(source);
        setModelSelection(
            editor,
            [0, 'items', 0, 'lists', 0, 'items', 0], 0,
            [0, 'items', 0, 'lists', 0, 'items', 1], 8,
        );
        clickCommand(editor, 'blockquote');
        assertEqual(control.value, '- one\n\n> nested a\n>\n> nested b\n\n- two');
        pressKey(editor.surface, 'z', {ctrlKey: true});
        assertEqual(control.value, source);

        setModelSelection(
            editor,
            [0, 'items', 0, 'lists', 0, 'items', 0], 0,
            [0, 'items', 0, 'lists', 0, 'items', 1], 8,
        );
        clickCommand(editor, 'code-block');
        assertEqual(control.value, '- one\n\n```\nnested a\nnested b\n```\n\n- two');

        editor.setValue('> one\n>\n> two\n\n- alpha\n  - beta\n- gamma');
        setModelSelection(
            editor,
            [0, 'children', 0], 0,
            [1, 'items', 0, 'lists', 0, 'items', 0], 4,
        );
        clickCommand(editor, 'bold');
        const raw = control.value;
        assertTrue(raw.startsWith('> **one**'));
        assertTrue(raw.includes('> **two**'));
        assertTrue(raw.includes('- **alpha**'));
        assertTrue(raw.includes('  - **beta**'));
        assertTrue(raw.endsWith('- gamma'));

        editor.setValue('Title');
        setModelSelection(editor, [0], 5);
        clickCommand(editor, 'heading');
        assertEqual(control.value, '# Title');
        editor.setValue('quoted text');
        setModelSelection(editor, [0], 0, [0], 11);
        clickCommand(editor, 'blockquote');
        assertEqual(control.value, '> quoted text\n\n');
        assertTrue(editor.surface.querySelector('blockquote.wysiwyg-blockquote') !== null);
    } finally {
        editor.destroy();
    }
}

export function testEscapeAndMaxlengthTransactionsStayAtomic(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello **bold**');
    const maxControl = document.createElement('textarea');
    maxControl.setAttribute('maxlength', '5');
    maxControl.value = '';
    fixture.append(maxControl);
    const maxEditor = attachWysiwygEditor(maxControl);
    try {
        const boldButton = editor.toolbar.querySelector('[data-wysiwyg-command="bold"]');
        setModelSelection(editor, [0], 6, [0], 10);
        assertEqual(boldButton.getAttribute('aria-pressed'), 'true');
        pressKey(editor.surface, 'Escape');
        assertEqual(control.value, 'hello **bold**');
        assertEqual(boldButton.getAttribute('aria-pressed'), 'false');
        typeCharacters(editor, 'X');
        assertEqual(control.value, 'hello X');
        assertEqual(editor.surface.querySelector('strong'), null);

        editor.setValue('# Title');
        setModelSelection(editor, [0], 7);
        pressKey(editor.surface, 'Escape');
        assertEqual(editor.toolbar.querySelector('[data-wysiwyg-command="heading"]').getAttribute('aria-pressed'), 'false');
        typeCharacters(editor, 'plain');
        assertEqual(control.value, '# Title\n\nplain');

        placeCaretInBlock(maxEditor.surface.querySelector('p'));
        typeCharacters(maxEditor, '123456');
        assertEqual(maxControl.value, '12345');
        assertEqual(maxEditor.surface.textContent, '12345');
        assertEqual(maxEditor.serialize(), '12345');

        const boundedControl = document.createElement('textarea');
        boundedControl.setAttribute('maxlength', '17');
        boundedControl.value = '# Title\n\naf';
        fixture.append(boundedControl);
        const boundedEditor = attachWysiwygEditor(boundedControl);
        try {
            setModelSelection(boundedEditor, [0], 7);
            pressKey(boundedEditor.surface, 'Escape');
            pasteIntoEditor(boundedEditor, '1234567890');
            assertEqual(boundedControl.value, '# Title\n\naf');
            assertEqual(boundedEditor.toolbar.querySelector('[data-wysiwyg-command="heading"]')
                .getAttribute('aria-pressed'), 'false');
            typeCharacters(boundedEditor, 'Z');
            assertEqual(boundedControl.value, '# Title\n\nZ\n\naf');
        } finally {
            boundedEditor.destroy();
        }
    } finally {
        editor.destroy();
        maxEditor.destroy();
    }
}

export async function testPreservedTaskPanelRefreshRestoresCanonicalSelection(fixture) {
    const {panel, restore} = await mountPreservedDescriptionPanel(fixture, 'hello **bold** tail');
    try {
        const oldSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
        assertTrue(oldSurface !== null);
        assertFalse(oldSurface.innerHTML.includes('\u200b'));
        const description = panel.element.querySelector('textarea[name="description"]');
        const oldEditor = getWysiwygEditor(description);
        assertTrue(oldEditor !== null);
        const addProject = panel.element.querySelector('.project-task-project-add');
        if (addProject.getAttribute('aria-expanded') !== 'true') {
            addProject.click();
        }
        const projectForm = panel.element.querySelector('.project-task-project-form');
        assertTrue(projectForm !== null && !projectForm.hidden);
        setModelSelection(oldEditor, [0], 11, [0], 15);
        assertEqual(window.getSelection().toString(), 'tail', 'pre-refresh DOM selection');
        projectForm.querySelector('input[name="projectId"]').value = '2';
        projectForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        const newSurface = panel.element.querySelector('.project-task-description-field .wysiwyg-surface');
        assertTrue(newSurface !== null && newSurface !== oldSurface);
        assertEqual(document.activeElement, newSurface, 'refresh focus');
        assertFalse(newSurface.innerHTML.includes('\u200b'), 'refresh sentinel');
        const newEditor = getWysiwygEditor(panel.element.querySelector('textarea[name="description"]'));
        assertTrue(newEditor !== null, 'new editor');
        const restored = newEditor.getSelection();
        assertEqual(restored.anchor.path.join(','), '0', 'restored anchor path');
        assertEqual(restored.anchor.offset, 11, 'restored anchor offset');
        assertEqual(restored.focus.offset, 15, 'restored focus offset');
        assertEqual(window.getSelection().toString(), 'tail', 'restored DOM selection');
        typeCharacters(newEditor, 'X');
        assertEqual(panel.element.querySelector('textarea[name="description"]').value,
            'hello **bold** X');
    } finally {
        restore();
    }
}
