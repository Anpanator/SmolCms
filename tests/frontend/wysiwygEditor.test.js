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
            types: Object.keys(payload),
            getData(type) {
                return payload[type] ?? '';
            },
        },
    });
    editor.surface.dispatchEvent(event);
    assertTrue(event.defaultPrevented);
    return event;
}

function cutWithEvent(editor) {
    const data = {};
    const event = new Event('cut', {bubbles: true, cancelable: true});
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

export function testWysiwygListTabIndentAndOutdent(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '- one\n- two');
    try {
        placeCaretInText(editor.surface, 'two', 'end');
        const indent = pressKey(editor.surface, 'Tab');
        assertTrue(indent.defaultPrevented, 'Tab in a list item must be handled by the editor');
        assertEqual(control.value, '- one\n  - two');
        assertEqual(editor.getState().selection.anchor.path.join(','), '0,items,0,lists,0,items,0');
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && editor.surface.contains(range.startContainer));

        const outdent = pressKey(editor.surface, 'Tab', {shiftKey: true});
        assertTrue(outdent.defaultPrevented, 'Shift+Tab in a list item must be handled by the editor');
        assertEqual(control.value, '- one\n- two');
        assertEqual(editor.getState().selection.anchor.path.join(','), '0,items,1');

        pressKey(editor.surface, 'z', {ctrlKey: true});
        assertEqual(control.value, '- one\n  - two', 'undo must restore the indented list');
        pressKey(editor.surface, 'z', {ctrlKey: true, shiftKey: true});
        assertEqual(control.value, '- one\n- two', 'redo must restore the outdented list');
    } finally {
        editor.destroy();
    }

    const topLevel = createAttachedEditor(fixture, 'textarea', '- one\n- two');
    try {
        placeCaretInText(topLevel.editor.surface, 'one', 'end');
        const shiftTab = pressKey(topLevel.editor.surface, 'Tab', {shiftKey: true});
        assertTrue(shiftTab.defaultPrevented, 'Shift+Tab in a top-level list stays in the editor');
        assertEqual(topLevel.control.value, '- one\n- two');
    } finally {
        topLevel.editor.destroy();
    }

    const deep = createAttachedEditor(fixture, 'textarea', '- one\n  - two\n    - three\n    - four');
    try {
        placeCaretInText(deep.editor.surface, 'four', 'end');
        const tab = pressKey(deep.editor.surface, 'Tab');
        assertTrue(tab.defaultPrevented, 'Tab at max list depth is handled as a no-op');
        assertEqual(deep.control.value, '- one\n  - two\n    - three\n    - four');
    } finally {
        deep.editor.destroy();
    }

    const plain = createAttachedEditor(fixture, 'textarea', 'plain text');
    try {
        placeCaretInText(plain.editor.surface, 'plain', 'start');
        const tab = pressKey(plain.editor.surface, 'Tab');
        assertFalse(tab.defaultPrevented, 'Tab outside lists must keep its native behavior');
        assertEqual(plain.control.value, 'plain text');
    } finally {
        plain.editor.destroy();
    }

    const code = createAttachedEditor(fixture, 'textarea', '```\ncode\n```');
    try {
        placeCaretInText(code.editor.surface, 'code', 'end');
        const tab = pressKey(code.editor.surface, 'Tab');
        assertFalse(tab.defaultPrevented, 'Tab inside a code block must keep its native behavior');
        assertEqual(code.control.value, '```\ncode\n```');
    } finally {
        code.editor.destroy();
    }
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



export function testWysiwygDropFallsBackToSyncedDomSelectionWithoutCaretPoint(fixture) {
    const hadOwnCaret = Object.prototype.hasOwnProperty.call(document, 'caretRangeFromPoint');
    const previousCaret = document.caretRangeFromPoint;
    const restoreCaret = () => {
        if (hadOwnCaret) {
            document.caretRangeFromPoint = previousCaret;
        } else {
            delete document.caretRangeFromPoint;
        }
    };
    try {
        for (const mode of ['unavailable', 'null', 'outside']) {
            const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello world');
            try {
                editor.surface.focus();
                editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
                const textNode = [...editor.surface.querySelector('p').childNodes]
                    .find((node) => node.nodeType === Node.TEXT_NODE);
                const domRange = document.createRange();
                domRange.setStart(textNode, 8);
                domRange.collapse(true);
                const domSelection = window.getSelection();
                domSelection.removeAllRanges();
                domSelection.addRange(domRange);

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
                const dropEvent = dispatchDrop(editor, {plain: 'X'});
                assertTrue(dropEvent.defaultPrevented, `${mode} drop must be handled`);
                assertEqual(
                    control.value,
                    'hello woXrld',
                    `${mode} drop must use the synced DOM selection`,
                );
                const selection = editor.getSelection();
                assertEqual(selection.anchor.path.join(','), '0', `${mode} drop path`);
                assertEqual(selection.anchor.offset, 9, `${mode} drop caret`);
            } finally {
                restoreCaret();
                editor.destroy();
                control.remove();
            }
        }
    } finally {
        restoreCaret();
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

export function testClipboardHotkeyContextMenuAndReplacementPastePaths(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello world');
    const transferWith = (entries) => {
        const transfer = new DataTransfer();
        for (const [type, value] of Object.entries(entries)) {
            transfer.setData(type, value);
        }
        return transfer;
    };
    try {
        const ctrlV = pressKey(editor.surface, 'v', {ctrlKey: true});
        assertFalse(ctrlV.defaultPrevented, 'Ctrl+V must stay a native paste hotkey');
        const metaV = pressKey(editor.surface, 'v', {metaKey: true});
        assertFalse(metaV.defaultPrevented, 'Cmd+V must stay a native paste hotkey');

        placeCaretInText(editor.surface, 'world', 'end');
        const hotkeyPaste = pasteWithData(editor, {
            'text/plain': ' hotkey',
            'text/html': '<img src=x onerror="window.__wysiwygPasteHotkey = 1">',
        });
        assertTrue(hotkeyPaste.defaultPrevented);
        assertEqual(control.value, 'hello world hotkey');
        assertNoMarkup(editor.surface, 'paste must ignore rich HTML');
        assertEqual(window.__wysiwygPasteHotkey, undefined);

        editor.setValue('hello world');
        placeCaretInText(editor.surface, 'world', 'end');
        const contextPaste = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertFromPaste',
            dataTransfer: transferWith({'text/markdown': ' **context**'}),
        });
        editor.surface.dispatchEvent(contextPaste);
        assertTrue(contextPaste.defaultPrevented);
        assertEqual(control.value, 'hello world **context**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'context');

        editor.setValue('hello world');
        selectTextOffsets(editor.surface, 'hello world', 6, 11);
        const replacementPaste = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertReplacementText',
            dataTransfer: transferWith({'text/plain': '**replacement**'}),
        });
        editor.surface.dispatchEvent(replacementPaste);
        assertTrue(replacementPaste.defaultPrevented);
        assertEqual(control.value, 'hello **replacement**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'replacement');

        editor.setValue('hello world');
        selectTextOffsets(editor.surface, 'hello world', 6, 11);
        const replacementData = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertReplacementText',
            data: 'there',
        });
        editor.surface.dispatchEvent(replacementData);
        assertTrue(replacementData.defaultPrevented);
        assertEqual(control.value, 'hello there');

        editor.setValue('safe');
        placeCaretInText(editor.surface, 'safe', 'end');
        const hostileReplacement = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertReplacementText',
            dataTransfer: transferWith({
                'text/html': '<img src=x onerror="window.__wysiwygReplaceXss = 1">',
            }),
        });
        editor.surface.dispatchEvent(hostileReplacement);
        assertTrue(hostileReplacement.defaultPrevented);
        assertEqual(control.value, 'safe');
        assertNoMarkup(editor.surface, 'replacement paste must ignore HTML-only data');
        assertEqual(window.__wysiwygReplaceXss, undefined);

        editor.setValue('start');
        placeCaretInText(editor.surface, 'start', 'end');
        const inputFallback = new InputEvent('input', {
            bubbles: true,
            inputType: 'insertReplacementText',
            dataTransfer: transferWith({'text/plain': ' end'}),
        });
        editor.surface.dispatchEvent(inputFallback);
        assertEqual(control.value, 'start end');
    } finally {
        editor.destroy();
        control.remove();
    }
}

export function testClipboardPasteReadsPlainTextAndEventDataFallbacks(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello');
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 5), createAnchor([0], 5));
        const pasteEvent = new Event('paste', {bubbles: true, cancelable: true});
        Object.defineProperty(pasteEvent, 'clipboardData', {
            value: {
                getData(type) {
                    if (type === 'text/markdown') {
                        throw new Error('Unsupported clipboard type');
                    }
                    return type === 'text/plain' ? ' world' : '';
                },
            },
        });
        editor.surface.dispatchEvent(pasteEvent);
        assertTrue(pasteEvent.defaultPrevented);
        assertEqual(control.value, 'hello world');

        editor.setSelection(createAnchor([0], 11), createAnchor([0], 11));
        const beforeInputPaste = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertFromPaste',
            data: ' **bold**',
        });
        editor.surface.dispatchEvent(beforeInputPaste);
        assertTrue(beforeInputPaste.defaultPrevented);
        assertEqual(control.value, 'hello world **bold**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

        const end = editor.serialize().length;
        editor.setSelection(createAnchor([0], end), createAnchor([0], end));
        editor.surface.dispatchEvent(new InputEvent('input', {
            bubbles: true,
            inputType: 'insertFromPaste',
            data: '!',
        }));
        assertEqual(control.value, 'hello world **bold**!');
    } finally {
        editor.destroy();
        control.remove();
    }
}

export function testNativePasteFallbackWithoutReadableClipboard(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'hello');
    const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard');
    Object.defineProperty(navigator, 'clipboard', {value: undefined, configurable: true});
    const transfer = {
        types: ['text/plain'],
        getData() {
            throw new Error('Clipboard access disabled');
        },
    };
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 5), createAnchor([0], 5));
        const pasteEvent = new Event('paste', {bubbles: true, cancelable: true});
        Object.defineProperty(pasteEvent, 'clipboardData', {value: transfer});
        editor.surface.dispatchEvent(pasteEvent);
        assertFalse(pasteEvent.defaultPrevented);

        const beforeInput = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertFromPaste',
        });
        Object.defineProperty(beforeInput, 'dataTransfer', {value: transfer});
        editor.surface.dispatchEvent(beforeInput);
        assertFalse(beforeInput.defaultPrevented);

        const paragraph = editor.surface.querySelector('p');
        const nativeStrong = document.createElement('strong');
        nativeStrong.textContent = ' Rich';
        paragraph.append(nativeStrong, document.createElement('br'), document.createTextNode('text'));
        const inputEvent = new InputEvent('input', {
            bubbles: true,
            inputType: 'insertFromPaste',
        });
        Object.defineProperty(inputEvent, 'dataTransfer', {value: transfer});
        editor.surface.dispatchEvent(inputEvent);

        assertEqual(control.value, 'hello Rich\ntext');
        assertEqual(editor.surface.querySelector('strong'), null);
        assertEqual(editor.surface.querySelector('em'), null);
    } finally {
        editor.destroy();
        control.remove();
        if (originalClipboard === undefined) {
            delete navigator.clipboard;
        } else {
            Object.defineProperty(navigator, 'clipboard', originalClipboard);
        }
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


export function testShiftEnterBoundaryLineBreaksRoundTrip(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertHeightParity = (label) => {
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(control.value);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} must match the rendered raw height`);
    };
    const assertPendingBreak = (label, {side = 'trailing', count = 1, path = [0]} = {}) => {
        const pending = editor.getState().pendingBreak;
        assertTrue(pending !== null, `${label} must record a pending break`);
        assertEqual(pending.side, side, `${label} pending break side`);
        assertEqual(pending.count, count, `${label} pending break count`);
        assertEqual(pending.path.join(','), path.join(','), `${label} pending break path`);
        assertEqual(control.value, editor.serialize(), `${label} raw and serialized stay synchronized`);
        assertTrue(editor.surface.querySelectorAll('br[data-wysiwyg-pending-break]').length === count,
            `${label} must render the pending line break`);
        assertTrue(editor.surface.querySelector('br[data-wysiwyg-placeholder]') !== null,
            `${label} must render the trailing line placeholder`);
    };

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    const beforeEndHeight = editor.surface.getBoundingClientRect().height;
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, 'a',
        'canonical pending Shift+Enter keeps raw unchanged until text is inserted');
    assertPendingBreak('Shift+Enter at the end of a paragraph');
    assertTrue(editor.surface.getBoundingClientRect().height > beforeEndHeight + 10,
        'the pending Shift+Enter line must render with real line height');
    typeCharacters(editor, 'b');
    assertEqual(control.value, 'a\nb');
    assertEqual(editor.serialize(), 'a\nb');
    assertHeightParity('typing on the line after Shift+Enter');

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'b');
    const beforeSecondShiftHeight = editor.surface.getBoundingClientRect().height;
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, 'a\nb');
    assertPendingBreak('repeated Shift+Enter at the end of a paragraph');
    assertTrue(editor.surface.getBoundingClientRect().height > beforeSecondShiftHeight + 10,
        'the pending line after a soft break must render');
    typeCharacters(editor, 'c');
    assertEqual(control.value, 'a\nb\nc');
    assertHeightParity('typing after repeated Shift+Enter at the end of a paragraph');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertPendingBreak('Shift+Enter in an empty paragraph');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '\\\nX',
        'a leading Shift+Enter in an empty paragraph creates a round-trippable hard break before X');
    assertTrue(editor.surface.querySelector('p')?.querySelector('br') !== null,
        'a leading Shift+Enter line break must render a break element');
    assertHeightParity('Shift+Enter at the start of a paragraph');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertPendingBreak('repeated leading Shift+Enter', {count: 2});
    typeCharacters(editor, 'X');
    assertEqual(control.value, '\\\n\\\nX',
        'repeated leading Shift+Enter preserves both blank lines as hard breaks');
    assertHeightParity('repeated leading Shift+Enter');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertPendingBreak('Shift+Enter at the end of a quote paragraph', {
        path: [0, 'children', 0],
    });
    assertTrue(editor.surface.querySelector('blockquote p br[data-wysiwyg-pending-break]') !== null,
        'the quote paragraph must render the pending break');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '> quote\n> X');
    assertHeightParity('typing after Shift+Enter at the end of a quote paragraph');

    for (const [raw, needle, expected, path] of [
        ['- one', 'one', '- one\n  X', [0, 'items', 0]],
        ['- parent\n  - child', 'child', '- parent\n  - child\n    X', [0, 'items', 0, 'lists', 0, 'items', 0]],
    ]) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertPendingBreak(`Shift+Enter at the end of ${JSON.stringify(raw)}`, {path});
        typeCharacters(editor, 'X');
        assertEqual(control.value, expected);
        assertHeightParity(`typing after Shift+Enter at the end of ${JSON.stringify(raw)}`);
    }
}

export function testRepeatedShiftEnterKeepsSinglePlaceholderAndMatchingHeight(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'b');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, 'a\nb');
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 1,
        'a pending Shift+Enter must leave a single trailing placeholder break');
    assertEqual(editor.getState().pendingBreak?.count, 1);
    const afterSecondShiftEnterHeight = editor.surface.getBoundingClientRect().height;
    typeCharacters(editor, 'c');
    assertEqual(control.value, 'a\nb\nc');
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 0,
        'materialized soft breaks render as real break elements');
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-break="soft"]').length, 2);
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
    assertEqual(control.value, 'a\nb\nc');
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 1,
        'each pending Shift+Enter must keep a single placeholder break');
    assertTrue(editor.surface.getBoundingClientRect().height > reloadedHeight + 10,
        'each Shift+Enter must add only one visual line');

    editor.setValue('> quote');
    placeCaretInText(editor.surface, 'quote', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'L1');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(editor.surface.querySelectorAll('blockquote p br[data-wysiwyg-placeholder]').length, 1,
        'a pending Shift+Enter inside a blockquote must keep one placeholder break');
    typeCharacters(editor, 'L2');
    assertEqual(control.value, '> quote\n> L1\n> L2');
    assertEqual(editor.surface.querySelector('blockquote p')?.textContent, 'quoteL1L2');

    editor.setValue('- one');
    placeCaretInText(editor.surface, 'one', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'L1');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(editor.surface.querySelectorAll('ul > li br[data-wysiwyg-placeholder]').length, 1,
        'a pending Shift+Enter inside a list item must keep one placeholder break');
    typeCharacters(editor, 'L2');
    assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'oneL1L2');
    assertTrue(control.value.includes('- one\n  L1\n  L2'));
}

export function testBackspaceAfterShiftEnterRemovesLineBreak(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const cases = [
        ['hi', 'hi', 'hi', 'hiX'],
        ['> quote', 'quote', '> quote', '> quoteX'],
        ['- one', 'one', '- one', '- oneX'],
        ['- parent\n  - child', 'child', '- parent\n  - child', '- parent\n  - childX'],
    ];
    for (const [raw, needle, expectedAfterBackspace, expectedAfterTyping] of cases) {
        editor.setValue(raw);
        placeCaretInText(editor.surface, needle, 'end');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertTrue(editor.surface.querySelector('br[data-wysiwyg-placeholder]') !== null);
        assertTrue(editor.getState().pendingBreak !== null);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, expectedAfterBackspace,
            `Backspace after Shift+Enter in ${JSON.stringify(raw)} must remove the line break, not text`);
        assertEqual(editor.getState().pendingBreak, null,
            'Backspace must consume the pending line break');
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
    assertEqual(editor.getState().pendingBreak?.count, 2);
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, 'hi');
    assertEqual(editor.getState().pendingBreak?.count, 1,
        'Backspace after repeated Shift+Enter must remove only the last line break');
    assertTrue(editor.surface.querySelector('br[data-wysiwyg-placeholder]') !== null);
    let repeatedRange = window.getSelection().getRangeAt(0);
    assertTrue(repeatedRange.collapsed && repeatedRange.getClientRects().length > 0,
        'caret must remain visible on the second line after removing one line break');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, 'hi');
    assertEqual(editor.getState().pendingBreak, null,
        'a second Backspace must remove the remaining line break without deleting text');
    repeatedRange = window.getSelection().getRangeAt(0);
    assertTrue(repeatedRange.collapsed && repeatedRange.getClientRects().length > 0,
        'caret must return to the previous line after removing the final line break');
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'hiX',
        'typing after removing repeated line breaks must continue on the previous line');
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
    assertEqual(control.value, 'a');
    assertEqual(editor.getState().pendingBreak?.count, 2);
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-pending-break]').length, 2);
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 1);

    editor.setValue('a');
    placeCaretInText(editor.surface, 'a', 'end');
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'a\n\nX',
        'two consecutive Shift+Enter breaks before text preserve both newlines');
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
    assertEqual(control.value, '> quote\n>\n> x');
    assertHeightParity('trailing Shift+Enter break in a quote paragraph');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '');
    assertEqual(editor.getState().pendingBreak?.count, 2);
    assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-pending-break]').length, 2);
    const twoEmptyHeight = editor.surface.getBoundingClientRect().height;
    editor.setValue('');
    assertTrue(twoEmptyHeight > editor.surface.getBoundingClientRect().height + 10,
        'two pending breaks in an empty paragraph must expand the rendered height');

    editor.setValue('');
    placeCaretInBlock(editor.surface.querySelector('p'));
    pressKey(editor.surface, 'Enter', {shiftKey: true});
    assertEqual(control.value, '');
    assertEqual(editor.getState().pendingBreak?.count, 1);
    assertTrue(editor.surface.querySelector('br[data-wysiwyg-placeholder]') !== null);
    const oneEmptyHeight = editor.surface.getBoundingClientRect().height;
    editor.setValue('');
    assertTrue(oneEmptyHeight > editor.surface.getBoundingClientRect().height + 10,
        'one pending break in an empty paragraph must expand the rendered height');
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
            assertTrue(editor.getState().pendingBlockEscape !== null);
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
            assertTrue(range.collapsed && editor.surface.contains(range.startContainer),
                `${label} must leave the caret in the plain paragraph`);
            const modelSelection = editor.getState().selection;
            assertEqual(modelSelection.anchor.path.join(','), '1',
                `${label} caret path`);
            assertEqual(modelSelection.anchor.offset, 0,
                `${label} caret offset`);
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
        assertTrue(headingEditor.getState().pendingBlockEscape !== null);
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
            assertTrue(editor.getState().pendingBlockEscape !== null,
                `${label} rejected paste must preserve pending block Escape`);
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
        assertEqual(partialControl.value, '# Title\n\naf',
            'an over-limit paste after block Escape must reject atomically');
        assertTrue(partialEditor.getState().pendingBlockEscape !== null,
            'an atomic over-limit paste must keep pending block Escape');
        typeCharacters(partialEditor, '12');
        assertEqual(partialControl.value, '# Title\n\n12\n\naf',
            'typing within the remaining maxlength budget continues in the pending plain paragraph');
        assertEqual(partialEditor.serialize(), '# Title\n\n12\n\naf');
        assertHeightParity(partialControl, partialEditor, 'typing after atomic paste after block Escape');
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

    for (const modifier of [{metaKey: true}, {altKey: true}]) {
        editor.setValue('hello world');
        placeCaretInText(editor.surface, 'world', 'start');
        pressKey(editor.surface, 'Backspace', modifier);
        assertEqual(control.value, 'world',
            'modified Backspace must delete the word before the caret');
    }
    editor.setValue('hello world');
    placeCaretInText(editor.surface, 'hello', 'end');
    pressKey(editor.surface, 'Delete', {altKey: true});
    assertEqual(control.value, 'hello',
        'modified Delete must delete the word after the caret');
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
        ['alpha\nbeta', 'alpha', 'alpha\nx'],
        ['> alpha\n> beta', '> alpha', '> alpha\n> x'],
        ['**alpha**\n**beta**', '**alpha**', '**alpha**\nx'],
        ['- alpha\n  beta', '- alpha', '- alpha\n  x'],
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
                'word deletion across a soft break must preserve the line placeholder');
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
        .map((li) => li.textContent).join('|');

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
    const onlyEmptyRange = window.getSelection().getRangeAt(0);
    assertTrue(onlyEmptyRange.collapsed
        && editor.surface.contains(onlyEmptyRange.startContainer),
        'deleting the only empty list item must leave the caret in the empty paragraph');
    assertEqual(editor.getState().selection.anchor.path.join(','), '0');
    assertEqual(editor.getState().selection.anchor.offset, 0);
    typeCharacters(editor, 'X');
    assertEqual(control.value, 'X');
    assertHeightParity('deleting the only empty list item');

    editor.setValue('- parent\n  - ');
    placeCaretInBlock(editor.surface.querySelector('ul > li ul > li'));
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '- parent',
        'deleting the only empty nested list item must leave the nested list');
    assertEqual(editor.surface.querySelector('ul > li ul'), null);
    assertVisibleCaret('deleting an empty nested list item');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- parentX');
    assertHeightParity('deleting an empty nested list item');
}

export function testNestedEmptyListItemBackspaceAndEnterCaretJumpsToDeepestLastItem(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const resetEditor = () => {
        editor.setValue('- one');
        placeCaretInText(editor.surface, 'one', 'end');
        pressKey(editor.surface, 'Enter');
        pressKey(editor.surface, 'Tab');
        typeCharacters(editor, 'two');
        pressKey(editor.surface, 'Enter');
    };
    const assertCaretEndsNested = (label) => {
        const range = window.getSelection().getRangeAt(0);
        assertTrue(range.collapsed && range.getClientRects().length > 0,
            `${label} must leave a visible caret`);
        assertEqual(editor.getState().selection.anchor.path.join(','),
            '0,items,0,lists,0,items,0', `${label} caret path`);
        assertEqual(editor.getState().selection.anchor.offset, 3, `${label} caret offset`);
    };

    resetEditor();
    assertEqual(control.value, '- one\n  - two\n  - ');
    let event = pressKey(editor.surface, 'Backspace');
    assertTrue(event.defaultPrevented, 'Backspace in an empty level-2 item must be handled');
    assertEqual(control.value, '- one\n  - two');
    assertCaretEndsNested('Backspace in an empty level-2 item');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- one\n  - twoX');

    resetEditor();
    event = pressKey(editor.surface, 'Enter');
    assertTrue(event.defaultPrevented, 'Enter in an empty level-2 item must be handled');
    assertEqual(control.value, '- one\n  - two\n\n',
        'Enter in an empty level-2 item must leave list mode');
    assertEqual(editor.getState().selection.anchor.path.join(','), '1');
    event = pressKey(editor.surface, 'Backspace');
    assertTrue(event.defaultPrevented, 'Backspace after leaving a nested list must be handled');
    assertEqual(control.value, '- one\n  - two');
    assertCaretEndsNested('Backspace after leaving a nested list');
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- one\n  - twoX');

    editor.setValue('- one\n  - two\n    - three\n    - ');
    placeCaretInBlock([...editor.surface.querySelectorAll('ul ul ul li')].at(-1));
    pressKey(editor.surface, 'Enter');
    assertEqual(control.value, '- one\n  - two\n    - three\n\n');
    pressKey(editor.surface, 'Backspace');
    assertEqual(control.value, '- one\n  - two\n    - three');
    assertEqual(editor.getState().selection.anchor.path.join(','),
        '0,items,0,lists,0,items,0,lists,0,items,0');
    assertEqual(editor.getState().selection.anchor.offset, 5);
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- one\n  - two\n    - threeX');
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

    editor.setValue('`ab`');
    const ab = findTextNode(editor.surface, 'ab');
    const wholeRange = document.createRange();
    wholeRange.setStart(ab.node, ab.index);
    wholeRange.setEnd(ab.node, ab.index + 2);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(wholeRange);
    document.dispatchEvent(new Event('selectionchange'));
    clickCommand(editor, 'italic');
    assertEqual(control.value, '`ab`',
        'formatting the whole inline code span must be ignored');
    assertEqual(editor.surface.querySelector('em'), null);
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

export function testLiveInlineCodeContinuationAndArrowExit(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertSelectionInCode = (label, text) => {
        const range = window.getSelection().getRangeAt(0);
        const container = range.startContainer;
        const element = container.nodeType === Node.TEXT_NODE ? container.parentElement : container;
        assertTrue(range.collapsed, `${label} selection must stay collapsed`);
        assertEqual(element?.closest('code.wysiwyg-inline-code')?.textContent, text,
            `${label} caret must stay inside the inline code element`);
    };
    const assertSelectionOutsideCode = (label) => {
        const range = window.getSelection().getRangeAt(0);
        const container = range.startContainer;
        const element = container.nodeType === Node.TEXT_NODE ? container.parentElement : container;
        assertEqual(element?.closest('code.wysiwyg-inline-code'), null,
            `${label} caret must exit the inline code element`);
    };
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '`test`');
        assertEqual(control.value, '`test`');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'test');
        assertEqual(editor.element.querySelector('[data-wysiwyg-command="inline-code"]')
            .getAttribute('aria-pressed'), 'true');
        assertSelectionInCode('after live inline code', 'test');

        typeCharacters(editor, 'more');
        assertEqual(control.value, '`testmore`',
            'typing after live inline code must extend the code span');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'testmore');
        assertEqual(editor.surface.querySelectorAll('code.wysiwyg-inline-code').length, 1);
        assertSelectionInCode('after extending live inline code', 'testmore');

        pressKey(editor.surface, 'ArrowRight');
        assertEqual(control.value, '`testmore`');
        assertSelectionOutsideCode('after ArrowRight at inline code end');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`testmore`X',
            'typing after ArrowRight at the inline code boundary must stay outside');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'testmore');
        assertEqual(editor.surface.textContent, 'testmoreX');

        editor.setValue('world');
        placeCaretInText(editor.surface, 'world', 'start');
        typeCharacters(editor, '`test`more');
        assertEqual(control.value, '`testmore`world',
            'live inline code before existing text must keep extending until exit');
        assertSelectionInCode('live inline code before existing text', 'testmore');
        pressKey(editor.surface, 'ArrowRight');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`testmore`Xworld',
            'ArrowRight must exit inline code before following text');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'testmore');

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '`test`');
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '`tes`');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`tesX`',
            'deleting at the inline code end must keep subsequent typing inside the code span');
    } finally {
        editor.destroy();
    }
}

export function testLiveInlineCodeExitsOnEnterAndLineBreak(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '`test`');
        pressKey(editor.surface, 'Enter');
        assertEqual(control.value, '`test`\n\n');
        assertEqual(editor.getState().selection.anchor.path.join(','), '1');
        assertEqual(editor.getState().selection.anchor.offset, 0);
        typeCharacters(editor, 'next');
        assertEqual(control.value, '`test`\n\nnext',
            'Enter must exit inline code and put subsequent text in the new paragraph');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'test');

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '`test`');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertEqual(control.value, '`test`');
        assertEqual(editor.getState().pendingBreak.count, 1);
        const pendingRange = window.getSelection().getRangeAt(0);
        const pendingContainer = pendingRange.startContainer;
        const pendingElement = pendingContainer.nodeType === Node.TEXT_NODE
            ? pendingContainer.parentElement
            : pendingContainer;
        assertEqual(pendingElement?.closest('code.wysiwyg-inline-code'), null,
            'Shift+Enter at inline code end must place the caret on the new line outside the code');
        typeCharacters(editor, 'next');
        assertEqual(control.value, '`test`\nnext',
            'typing after Shift+Enter must stay outside inline code');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'test');
        assertTrue(editor.surface.querySelector('br[data-wysiwyg-break="soft"]') !== null);
        assertEqual(editor.surface.textContent, 'testnext');
    } finally {
        editor.destroy();
    }
}

export function testInlineCodeDeletionAffinityAndWordDeletion(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '`ab`');
        placeCaretAtOffset(editor.surface, 'ab', 1);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '`b`');
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`Xb`',
            'Backspace from inside code to the code start must keep typing inside code');

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '`ab`');
        placeCaretAtOffset(editor.surface, 'ab', 1);
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, '`a`');
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`aX`',
            'Delete from inside code to the code end must keep typing inside code');

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '`test more`');
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertEqual(control.value, '` test  `');
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`test X`',
            'Ctrl+Backspace inside code must preserve continuation at the code end');

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '`test more`');
        setModelSelection(editor, [0], 5);
        pressKey(editor.surface, 'Delete', {ctrlKey: true});
        assertEqual(control.value, '` test  `');
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`test X`',
            'Ctrl+Delete inside code must preserve continuation at the code end');

        editor.setValue('`test`\n\nworld');
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 4, 'inside-code'), createAnchor([0], 4, 'inside-code'));
        document.dispatchEvent(new Event('selectionchange'));
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, '`test`world');
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`testX`world',
            'Delete at a code boundary merging the next block must keep continuation affinity');
    } finally {
        editor.destroy();
    }
}

export function testInlineCodeStartInsideLinkStaysInsideCodeAndLink(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '[`ab`](https://e.com)');
    try {
        placeCaretInText(editor.surface, 'ab', 'start');
        assertEqual(editor.getState().selection.anchor.offset, 0);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '[`Xab`](https://e.com)');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'Xab');
        assertEqual(editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href'), 'https://e.com');

        editor.setValue('[`ab`](https://e.com)');
        placeCaretInText(editor.surface, 'ab', 'start');
        pasteIntoEditor(editor, 'X');
        assertEqual(control.value, '[`Xab`](https://e.com)',
            'plain-text paste at inline-code start inside a link must stay in code and link');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'Xab');
        assertEqual(editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href'), 'https://e.com');

        editor.setValue('[`ab`](https://e.com)');
        placeCaretInText(editor.surface, 'ab', 'start');
        pressKey(editor.surface, 'ArrowLeft');
        assertEqual(editor.getState().selection.anchor.affinity ?? null, null);
        typeCharacters(editor, 'X');
        assertEqual(control.value, 'X[`ab`](https://e.com)',
            'ArrowLeft at the link-start code boundary must exit the code boundary');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'ab');

        editor.setValue('[x `ab`](https://e.com)');
        placeCaretInText(editor.surface, 'ab', 'start');
        pressKey(editor.surface, 'ArrowLeft');
        assertEqual(editor.getState().selection.anchor.affinity ?? null, null);
        typeCharacters(editor, 'X');
        assertEqual(control.value, '[x X`ab`](https://e.com)',
            'ArrowLeft inside a link label must move before code but stay inside the link');
        assertEqual(editor.surface.querySelector('a.wysiwyg-link')?.textContent, 'x Xab');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'ab');

        editor.setValue('[link](https://e.com)`ab`');
        placeCaretInText(editor.surface, 'ab', 'start');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '[link](https://e.com)`Xab`',
            'typing at inline-code start after a link must stay in code');
        assertEqual(editor.surface.querySelector('a.wysiwyg-link')?.textContent, 'link');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'Xab');

        editor.setValue('**[`ab`](https://e.com)**');
        placeCaretInText(editor.surface, 'ab', 'start');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '**[`Xab`](https://e.com)**',
            'typing at inline-code start in a link nested in a wrapper must stay in code');
        assertEqual(editor.surface.querySelector('strong a.wysiwyg-link')?.textContent, 'Xab');
        assertEqual(editor.surface.querySelector('strong code.wysiwyg-inline-code')?.textContent, 'Xab');
    } finally {
        editor.destroy();
    }
}

export function testInlineCodeBoundaryToolbarAndEscapeAffinity(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', 'world');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const setInsideCodeSelection = (path, offset) => {
        editor.surface.focus();
        const anchor = createAnchor(path, offset, 'inside-code');
        editor.setSelection(anchor, anchor);
        document.dispatchEvent(new Event('selectionchange'));
    };
    try {
        placeCaretInText(editor.surface, 'world', 'start');
        typeCharacters(editor, '`test`');
        assertEqual(control.value, '`test`world');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true',
            'mid-leaf code-end affinity must highlight the inline-code button');
        pressKey(editor.surface, 'Escape');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
        assertTrue(editor.getState().suppressedInline.includes('inline-code'));
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`test`Xworld',
            'Escape at mid-leaf code end must suppress code and keep typing outside');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'test');

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, '`test`');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        pressKey(editor.surface, 'ArrowRight');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false',
            'ArrowRight exit must deactivate inline-code formatting');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`test`X');

        editor.setValue('`test`world');
        setInsideCodeSelection([0], 0);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true',
            'leading code-start affinity must highlight the inline-code button');
        pressKey(editor.surface, 'Escape');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
        assertTrue(editor.getState().suppressedInline.includes('inline-code'));
        typeCharacters(editor, 'X');
        assertEqual(control.value, 'X`test`world');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'test');

        editor.setValue('world `test`');
        setInsideCodeSelection([0], 6);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true',
            'mid-leaf leading code start must highlight the inline-code button');
        pressKey(editor.surface, 'Escape');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
        typeCharacters(editor, 'X');
        assertEqual(control.value, 'world X`test`');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'test');

        editor.setValue('`test`world');
        setInsideCodeSelection([0], 0);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        pressKey(editor.surface, 'ArrowLeft');
        assertEqual(editor.getState().selection.anchor.affinity ?? null, null);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false',
            'ArrowLeft exit at the leading code boundary must deactivate formatting');
        typeCharacters(editor, 'X');
        assertEqual(control.value, 'X`test`world');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'test');
    } finally {
        editor.destroy();
    }
}

export function testInlineCodeDeletionInsideLinkAndWrapperPreservesStructure(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '[x `ab` y](https://e.com)');
    try {
        placeCaretAtOffset(editor.surface, 'ab', 1);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '[x `b` y](https://e.com)');
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
        assertEqual(editor.surface.querySelector('a')?.textContent, 'x b y');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'b');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '[x `Xb` y](https://e.com)');

        editor.setValue('[x `ab` y](https://e.com)');
        placeCaretAtOffset(editor.surface, 'ab', 1);
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, '[x `a` y](https://e.com)');
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'a');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '[x `aX` y](https://e.com)');

        editor.setValue('[`test more`](https://e.com)');
        placeCaretAtOffset(editor.surface, 'test more', 5);
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertEqual(control.value, '[`more`](https://e.com)');
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(editor.surface.querySelector('a')?.textContent, 'more');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'more');

        editor.setValue('[`test more`](https://e.com)');
        placeCaretAtOffset(editor.surface, 'test more', 4);
        pressKey(editor.surface, 'Delete', {ctrlKey: true});
        assertEqual(control.value, '[`test`](https://e.com)');
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(editor.surface.querySelector('a')?.textContent, 'test');

        editor.setValue('**`ab`**');
        placeCaretAtOffset(editor.surface, 'ab', 1);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '**`b`**');
        assertEqual(editor.surface.querySelectorAll('strong').length, 1);
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'b');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'b');

        editor.setValue('**`ab`**');
        placeCaretAtOffset(editor.surface, 'ab', 1);
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, '**`a`**');
        assertEqual(editor.surface.querySelectorAll('strong').length, 1);
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'a');

        editor.setValue('**[x `ab` y](https://e.com)**');
        placeCaretAtOffset(editor.surface, 'ab', 1);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '**[x `b` y](https://e.com)**');
        assertEqual(editor.surface.querySelectorAll('strong').length, 1);
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'x b y');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'b');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '**[x `Xb` y](https://e.com)**');
    } finally {
        editor.destroy();
    }
}

export function testPasteAtWrapperNestedInlineCodePreservesContainers(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        for (const [source, needle, offset, expected, linkText, codeText] of [
            ['**[`ab`](https://e.com)**', 'ab', 0, '**[`Yab`](https://e.com)**', 'Yab', 'Yab'],
            ['**[`ab`](https://e.com)**', 'ab', 1, '**[`aYb`](https://e.com)**', 'aYb', 'aYb'],
            ['**[`ab`](https://e.com)**', 'ab', 2, '**[`abY`](https://e.com)**', 'abY', 'abY'],
            ['**`ab`**', 'ab', 0, '**`Yab`**', null, 'Yab'],
            ['**`ab`**', 'ab', 1, '**`aYb`**', null, 'aYb'],
            ['**`ab`**', 'ab', 2, '**`abY`**', null, 'abY'],
        ]) {
            editor.setValue(source);
            placeCaretAtOffset(editor.surface, needle, offset);
            pasteIntoEditor(editor, 'Y');
            assertEqual(
                control.value,
                expected,
                `plain-text paste at ${source} offset ${offset}`,
            );
            assertEqual(editor.surface.querySelectorAll('strong').length, 1);
            assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
            if (linkText !== null) {
                assertEqual(editor.surface.querySelectorAll('a').length, 1);
                assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
                assertEqual(editor.surface.querySelector('a')?.textContent, linkText);
            } else {
                assertEqual(editor.surface.querySelectorAll('a').length, 0);
            }
        }
    } finally {
        editor.destroy();
    }
}

export function testNonPlainPasteInsideInlineCodePreservesContainers(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const assertCaretInCode = (label, text) => {
        const range = window.getSelection().getRangeAt(0);
        const container = range.startContainer;
        const element = container.nodeType === Node.TEXT_NODE ? container.parentElement : container;
        assertTrue(range.collapsed, `${label} selection must be collapsed`);
        assertEqual(
            element?.closest('code.wysiwyg-inline-code')?.textContent,
            text,
            `${label} DOM caret must stay inside inline code`,
        );
    };
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const caretAt = (offset) => (surface) => {
        placeCaretAtOffset(surface, 'abc', offset);
    };
    const selectFirstChar = (surface) => {
        selectTextOffsets(surface, 'abc', 0, 1);
    };
    try {
        for (const [
            label,
            source,
            setup,
            payload,
            expected,
            codeText,
            linkText,
            strongText,
            typed,
        ] of [
            ['top code start **Z**', '`abc`', caretAt(0), '**Z**', '`Zabc`',
                'Zabc', null, null, '`ZXabc`'],
            ['top code mid PnQ', '`abc`', caretAt(1), 'P\n\nQ', '`aP Qbc`',
                'aP Qbc', null, null, '`aP QXbc`'],
            ['top code selection a*b*', '`abc`', selectFirstChar, 'a*b*', '`abbc`',
                'abbc', null, null, '`abXbc`'],
            ['top code selection PnQ', '`abc`', selectFirstChar, 'P\n\nQ', '`P Qbc`',
                'P Qbc', null, null, '`P QXbc`'],
            ['link code start **Z**', link, caretAt(0), '**Z**',
                '[x `Zabc` y](https://e.com)', 'Zabc', 'x Zabc y', null,
                '[x `ZXabc` y](https://e.com)'],
            ['link code mid PnQ', link, caretAt(1), 'P\n\nQ',
                '[x `aP Qbc` y](https://e.com)', 'aP Qbc', 'x aP Qbc y', null,
                '[x `aP QXbc` y](https://e.com)'],
            ['link selection **Z**', link, selectFirstChar, '**Z**',
                '[x `Zbc` y](https://e.com)', 'Zbc', 'x Zbc y', null,
                '[x `ZXbc` y](https://e.com)'],
            ['link selection PnQ', link, selectFirstChar, 'P\n\nQ',
                '[x `P Qbc` y](https://e.com)', 'P Qbc', 'x P Qbc y', null,
                '[x `P QXbc` y](https://e.com)'],
            ['nested link code start **Z**', nestedLink, caretAt(0), '**Z**',
                '**[x `Zabc` y](https://e.com)**', 'Zabc', 'x Zabc y', 'x Zabc y',
                '**[x `ZXabc` y](https://e.com)**'],
            ['nested link selection PnQ', nestedLink, selectFirstChar, 'P\n\nQ',
                '**[x `P Qbc` y](https://e.com)**', 'P Qbc', 'x P Qbc y',
                'x P Qbc y', '**[x `P QXbc` y](https://e.com)**'],
            ['strong code start **Z**', '**`abc`**', caretAt(0), '**Z**', '**`Zabc`**',
                'Zabc', null, 'Zabc', '**`ZXabc`**'],
            ['strong code mid PnQ', '**`abc`**', caretAt(1), 'P\n\nQ', '**`aP Qbc`**',
                'aP Qbc', null, 'aP Qbc', '**`aP QXbc`**'],
            ['strong code selection a*b*', '**`abc`**', selectFirstChar, 'a*b*',
                '**`abbc`**', 'abbc', null, 'abbc', '**`abXbc`**'],
        ]) {
            editor.setValue(source);
            setup(editor.surface);
            pasteIntoEditor(editor, payload);
            assertEqual(control.value, expected, `${label} paste`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true', `${label} toolbar`);
            assertCaretInCode(label, codeText);
            assertEqual(editor.surface.querySelectorAll('code.wysiwyg-inline-code').length, 1);
            assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
            if (linkText !== null) {
                assertEqual(editor.surface.querySelectorAll('a').length, 1, `${label} link`);
                assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
                assertEqual(editor.surface.querySelector('a')?.textContent, linkText);
            } else {
                assertEqual(editor.surface.querySelectorAll('a').length, 0);
            }
            if (strongText !== null) {
                assertEqual(editor.surface.querySelectorAll('strong').length, 1, `${label} strong`);
                assertEqual(editor.surface.querySelector('strong')?.textContent, strongText);
            } else {
                assertEqual(editor.surface.querySelectorAll('strong').length, 0);
            }
            typeCharacters(editor, 'X');
            assertEqual(control.value, typed, `${label} typing`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
            assertEqual(editor.surface.querySelectorAll('code.wysiwyg-inline-code').length, 1);
        }
    } finally {
        editor.destroy();
    }
}

export function testNonPlainPasteAtInlineCodeBoundariesPreservesContainers(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const selectionElement = () => {
        const range = window.getSelection().getRangeAt(0);
        const node = range.startContainer;
        return node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    };
    const assertCaretInCode = (label, text) => {
        assertTrue(window.getSelection().getRangeAt(0).collapsed, `${label} caret collapsed`);
        assertEqual(
            selectionElement()?.closest('code.wysiwyg-inline-code')?.textContent,
            text,
            `${label} caret must stay inside inline code`,
        );
    };
    const assertCaretOutsideCode = (label) => {
        assertTrue(window.getSelection().getRangeAt(0).collapsed, `${label} caret collapsed`);
        assertEqual(
            selectionElement()?.closest('code.wysiwyg-inline-code'),
            null,
            `${label} caret must be outside inline code`,
        );
    };
    const assertContainers = (label, {
        codeText,
        linkText = null,
        strongText = null,
        strongCount = strongText === null ? 0 : 1,
    }) => {
        assertEqual(editor.surface.querySelectorAll('code.wysiwyg-inline-code').length, 1, `${label} code`);
        assertEqual(
            editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent,
            codeText,
            `${label} code text`,
        );
        if (linkText !== null) {
            assertEqual(editor.surface.querySelectorAll('a').length, 1, `${label} link`);
            assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
            assertEqual(editor.surface.querySelector('a')?.textContent, linkText, `${label} link text`);
        } else {
            assertEqual(editor.surface.querySelectorAll('a').length, 0, `${label} no link`);
        }
        assertEqual(editor.surface.querySelectorAll('strong').length, strongCount, `${label} strong`);
        if (strongText !== null) {
            assertEqual(
                editor.surface.querySelector('strong')?.textContent,
                strongText,
                `${label} strong text`,
            );
        }
    };
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const caretAt = (offset) => (surface) => placeCaretAtOffset(surface, 'abc', offset);
    const selectCode = (start, end) => (surface) => selectTextOffsets(surface, 'abc', start, end);
    try {
        for (const [
            label,
            source,
            setup,
            payload,
            expected,
            codeText,
            linkText,
            strongText,
            typed,
        ] of [
            ['top code start **Z** trailing newline', '`abc`', caretAt(0), '**Z**\n',
                '`Zabc`', 'Zabc', null, null, '`ZXabc`'],
            ['link code start **Z** trailing newline', link, caretAt(0), '**Z**\n',
                '[x `Zabc` y](https://e.com)', 'Zabc', 'x Zabc y', null,
                '[x `ZXabc` y](https://e.com)'],
            ['link code start plain Z trailing newline', link, caretAt(0), 'Z\n',
                '[x `Zabc` y](https://e.com)', 'Zabc', 'x Zabc y', null,
                '[x `ZXabc` y](https://e.com)'],
            ['link code mid PnQ trailing newline', link, caretAt(1), 'P\n\nQ\n',
                '[x `aP Qbc` y](https://e.com)', 'aP Qbc', 'x aP Qbc y', null,
                '[x `aP QXbc` y](https://e.com)'],
            ['nested link code start **Z** trailing newline', nestedLink, caretAt(0), '**Z**\n',
                '**[x `Zabc` y](https://e.com)**', 'Zabc', 'x Zabc y', 'x Zabc y',
                '**[x `ZXabc` y](https://e.com)**'],
            ['strong code start **Z** trailing newline', '**`abc`**', caretAt(0), '**Z**\n',
                '**`Zabc`**', 'Zabc', null, 'Zabc', '**`ZXabc`**'],
        ]) {
            editor.setValue(source);
            setup(editor.surface);
            pasteIntoEditor(editor, payload);
            assertEqual(control.value, expected, `${label} paste`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true', `${label} toolbar`);
            assertCaretInCode(label, codeText);
            assertContainers(label, {codeText, linkText, strongText});
            typeCharacters(editor, 'X');
            assertEqual(control.value, typed, `${label} typing`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
            assertEqual(editor.surface.querySelectorAll('code.wysiwyg-inline-code').length, 1);
        }

        for (const payload of ['\n', '\n\n', '   ']) {
            for (const [offset, typed] of [
                [0, '[x `Xabc` y](https://e.com)'],
                [3, '[x `abcX` y](https://e.com)'],
            ]) {
                editor.setValue(link);
                caretAt(offset)(editor.surface);
                pasteIntoEditor(editor, payload);
                assertEqual(
                    control.value,
                    link,
                    `blank paste ${JSON.stringify(payload)} at offset ${offset}`,
                );
                assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
                assertCaretInCode('blank paste', 'abc');
                assertContainers('blank paste', {codeText: 'abc', linkText: 'x abc y'});
                typeCharacters(editor, 'X');
                assertEqual(control.value, typed);
                assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
            }
        }

        for (const [
            label,
            source,
            setup,
            payload,
            expected,
            codeText,
            linkText,
            strongText,
            typed,
        ] of [
            ['link whole **Z**', link, selectCode(0, 3), '**Z**',
                '[x `Z` y](https://e.com)', 'Z', 'x Z y', null, '[x `ZX` y](https://e.com)'],
            ['link whole **Z** trailing newline', link, selectCode(0, 3), '**Z**\n',
                '[x `Z` y](https://e.com)', 'Z', 'x Z y', null, '[x `ZX` y](https://e.com)'],
            ['link whole PnQ', link, selectCode(0, 3), 'P\n\nQ',
                '[x `P Q` y](https://e.com)', 'P Q', 'x P Q y', null,
                '[x `P QX` y](https://e.com)'],
            ['nested link whole **Z**', nestedLink, selectCode(0, 3), '**Z**',
                '**[x `Z` y](https://e.com)**', 'Z', 'x Z y', 'x Z y',
                '**[x `ZX` y](https://e.com)**'],
            ['nested link whole PnQ', nestedLink, selectCode(0, 3), 'P\n\nQ',
                '**[x `P Q` y](https://e.com)**', 'P Q', 'x P Q y', 'x P Q y',
                '**[x `P QX` y](https://e.com)**'],
            ['strong whole PnQ', '**`abc`**', selectCode(0, 3), 'P\n\nQ',
                '**`P Q`**', 'P Q', null, 'P Q', '**`P QX`**'],
            ['top whole a*b*', '`abc`', selectCode(0, 3), 'a*b*',
                '`ab`', 'ab', null, null, '`abX`'],
        ]) {
            editor.setValue(source);
            setup(editor.surface);
            pasteIntoEditor(editor, payload);
            assertEqual(control.value, expected, `${label} paste`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true', `${label} toolbar`);
            assertCaretInCode(label, codeText);
            assertContainers(label, {codeText, linkText, strongText});
            typeCharacters(editor, 'X');
            assertEqual(control.value, typed, `${label} typing`);
        }

        for (const [
            label,
            source,
            setup,
            payload,
            expected,
            codeText,
            linkText,
            strongText,
            typed,
            strongCount,
        ] of [
            ['link end outside **Z**', link,
                (surface) => {
                    placeCaretAtOffset(surface, 'abc', 3);
                    pressKey(surface, 'ArrowRight');
                },
                '**Z**', '[x `abc`**Z** y](https://e.com)', 'abc', 'x abcZ y', 'Z',
                '[x `abc`**Z**X y](https://e.com)'],
            ['link end outside **Z** trailing newline', link,
                (surface) => {
                    placeCaretAtOffset(surface, 'abc', 3);
                    pressKey(surface, 'ArrowRight');
                },
                '**Z**\n', '[x `abc`**Z** y](https://e.com)', 'abc', 'x abcZ y', 'Z',
                '[x `abc`**Z**X y](https://e.com)'],
            ['link end outside PnQ', link,
                (surface) => {
                    placeCaretAtOffset(surface, 'abc', 3);
                    pressKey(surface, 'ArrowRight');
                },
                'P\n\nQ', '[x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', null,
                '[x `abc`P QX y](https://e.com)'],
            ['link start outside **Z**', link,
                (surface) => {
                    placeCaretAtOffset(surface, 'abc', 0);
                    pressKey(surface, 'ArrowLeft');
                },
                '**Z**', '[x **Z**`abc` y](https://e.com)', 'abc', 'x Zabc y', 'Z',
                '[x **Z**X`abc` y](https://e.com)'],
            ['link start outside PnQ', link,
                (surface) => {
                    placeCaretAtOffset(surface, 'abc', 0);
                    pressKey(surface, 'ArrowLeft');
                },
                'P\n\nQ', '[x P Q`abc` y](https://e.com)', 'abc', 'x P Qabc y', null,
                '[x P QX`abc` y](https://e.com)'],
            ['nested link end outside **Z**', nestedLink,
                (surface) => {
                    placeCaretAtOffset(surface, 'abc', 3);
                    pressKey(surface, 'ArrowRight');
                },
                '**Z**', '**[x `abc`**Z** y](https://e.com)**', 'abc', 'x abcZ y',
                'x abcZ y', '**[x `abc`**Z**X y](https://e.com)**', 2],
            ['nested link end outside PnQ', nestedLink,
                (surface) => {
                    placeCaretAtOffset(surface, 'abc', 3);
                    pressKey(surface, 'ArrowRight');
                },
                'P\n\nQ', '**[x `abc`P Q y](https://e.com)**', 'abc', 'x abcP Q y',
                'x abcP Q y', '**[x `abc`P QX y](https://e.com)**'],
            ['strong end outside **Z**', '**`abc`**',
                (surface) => {
                    placeCaretAtOffset(surface, 'abc', 3);
                    pressKey(surface, 'ArrowRight');
                },
                '**Z**', '**`abc`Z**', 'abc', null, 'abcZ', '**`abc`Z**X'],
        ]) {
            editor.setValue(source);
            setup(editor.surface);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} exit`);
            pasteIntoEditor(editor, payload);
            assertEqual(control.value, expected, `${label} paste`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} toolbar`);
            assertCaretOutsideCode(label);
            assertContainers(label, {codeText, linkText, strongText, strongCount});
            typeCharacters(editor, 'X');
            assertEqual(control.value, typed, `${label} typing`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
        }
    } finally {
        editor.destroy();
    }
}

export function testInlineCodePasteBoundaryMultilineAndLinkContainers(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const selectionElement = () => {
        const range = window.getSelection().getRangeAt(0);
        const node = range.startContainer;
        return node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    };
    const exitCodeBoundary = (side) => (surface) => {
        placeCaretAtOffset(surface, 'abc', side === 'end' ? 3 : 0);
        pressKey(surface, side === 'end' ? 'ArrowRight' : 'ArrowLeft');
    };
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const listLink = '- [x `abc` y](https://e.com)';
    const nestedListLink = '- one\n  - [x `abc` y](https://e.com)';
    const quoteLink = '> [x `abc` y](https://e.com)';
    const hardBreak = 'P' + String.fromCharCode(92) + '\nQ';
    try {
        for (const [
            label,
            source,
            setup,
            payload,
            expected,
            codeText,
            linkText,
            linkHref,
            strongText,
            typed,
        ] of [
            ['link end soft break', link, exitCodeBoundary('end'), 'P\nQ',
                '[x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
                '[x `abc`P QX y](https://e.com)'],
            ['link start soft break', link, exitCodeBoundary('start'), 'P\nQ',
                '[x P Q`abc` y](https://e.com)', 'abc', 'x P Qabc y', 'https://e.com', null,
                '[x P QX`abc` y](https://e.com)'],
            ['link end hard break', link, exitCodeBoundary('end'), hardBreak,
                '[x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
                '[x `abc`P QX y](https://e.com)'],
            ['link end formatted multiline', link, exitCodeBoundary('end'), '**P**\nQ',
                '[x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
                '[x `abc`P QX y](https://e.com)'],
            ['nested link end soft break', nestedLink, exitCodeBoundary('end'), 'P\nQ',
                '**[x `abc`P Q y](https://e.com)**', 'abc', 'x abcP Q y', 'https://e.com',
                'x abcP Q y', '**[x `abc`P QX y](https://e.com)**'],
            ['nested link start formatted multiline', nestedLink, exitCodeBoundary('start'),
                '**P**\nQ', '**[x P Q`abc` y](https://e.com)**', 'abc', 'x P Qabc y',
                'https://e.com', 'x P Qabc y', '**[x P QX`abc` y](https://e.com)**'],
            ['wrapper end soft break', '**x `abc` y**', exitCodeBoundary('end'), 'P\nQ',
                '**x `abc`P Q y**', 'abc', null, null, 'x abcP Q y',
                '**x `abc`P QX y**'],
            ['wrapper start hard break', '**x `abc` y**', exitCodeBoundary('start'),
                hardBreak, '**x P Q`abc` y**', 'abc', null, null, 'x P Qabc y',
                '**x P QX`abc` y**'],
            ['list link end soft break', listLink, exitCodeBoundary('end'), 'P\nQ',
                '- [x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
                '- [x `abc`P QX y](https://e.com)'],
            ['quote link end hard break', quoteLink, exitCodeBoundary('end'), hardBreak,
                '> [x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
                '> [x `abc`P QX y](https://e.com)'],
            ['nested list link end formatted multiline', nestedListLink,
                exitCodeBoundary('end'), '**P**\nQ',
                '- one\n  - [x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y',
                'https://e.com', null,
                '- one\n  - [x `abc`P QX y](https://e.com)'],
            ['list wrapper end formatted multiline', '- **x `abc` y**',
                exitCodeBoundary('end'), '**P**\nQ', '- **x `abc`P Q y**', 'abc', null, null,
                'x abcP Q y', '- **x `abc`P QX y**'],
            ['quote wrapper start hard break', '> **x `abc` y**',
                exitCodeBoundary('start'), hardBreak, '> **x P Q`abc` y**', 'abc', null, null,
                'x P Qabc y', '> **x P QX`abc` y**'],
            ['link end pasted link', link, exitCodeBoundary('end'), '[Z](https://x.com)',
                '[x `abc`Z y](https://e.com)', 'abc', 'x abcZ y', 'https://e.com', null,
                '[x `abc`ZX y](https://e.com)'],
            ['link start pasted link', link, exitCodeBoundary('start'), '[Z](https://x.com)',
                '[x Z`abc` y](https://e.com)', 'abc', 'x Zabc y', 'https://e.com', null,
                '[x ZX`abc` y](https://e.com)'],
            ['nested link end pasted link', nestedLink, exitCodeBoundary('end'),
                '[Z](https://x.com)', '**[x `abc`Z y](https://e.com)**', 'abc', 'x abcZ y',
                'https://e.com', 'x abcZ y', '**[x `abc`ZX y](https://e.com)**'],
            ['nested link start pasted link', nestedLink, exitCodeBoundary('start'),
                '[Z](https://x.com)', '**[x Z`abc` y](https://e.com)**', 'abc', 'x Zabc y',
                'https://e.com', 'x Zabc y', '**[x ZX`abc` y](https://e.com)**'],
            ['list link end pasted link', listLink, exitCodeBoundary('end'),
                '[Z](https://x.com)', '- [x `abc`Z y](https://e.com)', 'abc', 'x abcZ y',
                'https://e.com', null, '- [x `abc`ZX y](https://e.com)'],
            ['quote link start pasted link', quoteLink, exitCodeBoundary('start'),
                '[Z](https://x.com)', '> [x Z`abc` y](https://e.com)', 'abc', 'x Zabc y',
                'https://e.com', null, '> [x ZX`abc` y](https://e.com)'],
            ['nested list link end pasted link', nestedListLink, exitCodeBoundary('end'),
                '[Z](https://x.com)', '- one\n  - [x `abc`Z y](https://e.com)', 'abc',
                'x abcZ y', 'https://e.com', null,
                '- one\n  - [x `abc`ZX y](https://e.com)'],
        ]) {
            editor.setValue(source);
            setup(editor.surface);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} exit`);
            pasteIntoEditor(editor, payload);
            assertEqual(control.value, expected, `${label} paste`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} toolbar`);
            assertEqual(
                selectionElement()?.closest('code.wysiwyg-inline-code'),
                null,
                `${label} caret outside code`,
            );
            assertEqual(editor.surface.querySelectorAll('code.wysiwyg-inline-code').length, 1);
            assertEqual(
                editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent,
                codeText,
                `${label} code text`,
            );
            if (linkText !== null) {
                assertEqual(editor.surface.querySelectorAll('a').length, 1, `${label} link`);
                assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), linkHref);
                assertEqual(editor.surface.querySelector('a')?.textContent, linkText);
                assertEqual(editor.surface.querySelector('a a'), null, `${label} nested anchors`);
            } else {
                assertEqual(editor.surface.querySelectorAll('a').length, 0, `${label} no link`);
            }
            if (strongText !== null) {
                assertEqual(editor.surface.querySelectorAll('strong').length, 1, `${label} strong`);
                assertEqual(editor.surface.querySelector('strong')?.textContent, strongText);
            } else {
                assertEqual(editor.surface.querySelectorAll('strong').length, 0, `${label} no strong`);
            }
            if (source.startsWith('- ')) {
                assertTrue(editor.surface.querySelector('ul, ol') !== null, `${label} list container`);
            }
            if (source.startsWith('> ')) {
                assertTrue(editor.surface.querySelector('blockquote') !== null, `${label} quote container`);
            }
            typeCharacters(editor, 'X');
            assertEqual(control.value, typed, `${label} typing`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
        }
    } finally {
        editor.destroy();
    }
}

export function testInlineCodePasteBoundaryLiteralMarkdownContainers(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const selectionElement = () => {
        const range = window.getSelection().getRangeAt(0);
        const node = range.startContainer;
        return node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    };
    const exitCodeBoundary = (side) => (surface) => {
        placeCaretAtOffset(surface, 'abc', side === 'end' ? 3 : 0);
        pressKey(surface, side === 'end' ? 'ArrowRight' : 'ArrowLeft');
    };
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const splitLink = '[Z\nQ](https://x.com)';
    const splitLinkHard = '[Z' + String.fromCharCode(92) + '\nQ](https://x.com)';
    const codeLink = '[`P\nQ`](https://x.com)';
    const splitStrongLink = '[**Z**\nQ](https://x.com)';
    try {
        for (const [
            label,
            source,
            setup,
            payload,
            expected,
            codeText,
            linkText,
            linkHref,
            strongText,
            typed,
        ] of [
            ['link end split-label link', link, exitCodeBoundary('end'), splitLink,
                '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
                'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com', null,
                '[x `abc`\\[Z Q\\](https://x.com)X y](https://e.com)'],
            ['link start split-label link', link, exitCodeBoundary('start'), splitLink,
                '[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
                'abc', 'x [Z Q](https://x.com)abc y', 'https://e.com', null,
                '[x \\[Z Q\\](https://x.com)X`abc` y](https://e.com)'],
            ['link end hard-break split link', link, exitCodeBoundary('end'), splitLinkHard,
                '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
                'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com', null, null],
            ['link end split code-link', link, exitCodeBoundary('end'), codeLink,
                '[x `abc`\\[\\`P Q\\`\\](https://x.com) y](https://e.com)',
                'abc', 'x abc[`P Q`](https://x.com) y', 'https://e.com', null,
                '[x `abc`\\[\\`P Q\\`\\](https://x.com)X y](https://e.com)'],
            ['link end split strong', link, exitCodeBoundary('end'), '**P\nQ**',
                '[x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
                'abc', 'x abc**P Q** y', 'https://e.com', null,
                '[x `abc`\\*\\*P Q\\*\\*X y](https://e.com)'],
            ['link end split emphasis', link, exitCodeBoundary('end'), '*P\nQ*',
                '[x `abc`\\*P Q\\* y](https://e.com)',
                'abc', 'x abc*P Q* y', 'https://e.com', null, null],
            ['link end split image', link, exitCodeBoundary('end'), '![P\nQ](https://x.com/p.png)',
                '[x `abc`!\\[P Q\\](https://x.com/p.png) y](https://e.com)',
                'abc', 'x abc![P Q](https://x.com/p.png) y', 'https://e.com', null, null],
            ['link end split formatted label', link, exitCodeBoundary('end'), splitStrongLink,
                '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
                'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com', null, null],
            ['nested link end split-label link', nestedLink, exitCodeBoundary('end'), splitLink,
                '**[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)**',
                'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com',
                'x abc[Z Q](https://x.com) y',
                '**[x `abc`\\[Z Q\\](https://x.com)X y](https://e.com)**'],
            ['nested link start split code-link', nestedLink, exitCodeBoundary('start'), codeLink,
                '**[x \\[\\`P Q\\`\\](https://x.com)`abc` y](https://e.com)**',
                'abc', 'x [`P Q`](https://x.com)abc y', 'https://e.com',
                'x [`P Q`](https://x.com)abc y', null],
            ['nested link start split strong', nestedLink, exitCodeBoundary('start'), '**P\nQ**',
                '**[x \\*\\*P Q\\*\\*`abc` y](https://e.com)**',
                'abc', 'x **P Q**abc y', 'https://e.com', 'x **P Q**abc y', null],
            ['wrapper end split strong', '**x `abc` y**', exitCodeBoundary('end'), '**P\nQ**',
                '**x `abc`\\*\\*P Q\\*\\* y**',
                'abc', null, null, 'x abc**P Q** y',
                '**x `abc`\\*\\*P Q\\*\\*X y**'],
            ['wrapper start split emphasis', '**x `abc` y**', exitCodeBoundary('start'), '*P\nQ*',
                '**x \\*P Q\\*`abc` y**',
                'abc', null, null, 'x *P Q*abc y',
                '**x \\*P Q\\*X`abc` y**'],
            ['list link end split-label link', '- [x `abc` y](https://e.com)',
                exitCodeBoundary('end'), splitLink,
                '- [x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
                'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com', null,
                '- [x `abc`\\[Z Q\\](https://x.com)X y](https://e.com)'],
        ]) {
            editor.setValue(source);
            setup(editor.surface);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} exit`);
            pasteIntoEditor(editor, payload);
            assertEqual(control.value, expected, `${label} paste`);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} toolbar`);
            assertTrue(window.getSelection().getRangeAt(0).collapsed, `${label} caret collapsed`);
            assertEqual(
                selectionElement()?.closest('code.wysiwyg-inline-code'),
                null,
                `${label} caret outside code`,
            );
            assertEqual(editor.surface.querySelectorAll('code.wysiwyg-inline-code').length, 1);
            assertEqual(
                editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent,
                codeText,
                `${label} code text`,
            );
            assertEqual(editor.surface.querySelectorAll('em').length, 0, `${label} no emphasis`);
            if (linkText !== null) {
                assertEqual(editor.surface.querySelectorAll('a').length, 1, `${label} link`);
                assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), linkHref);
                assertEqual(editor.surface.querySelector('a')?.textContent, linkText);
                assertEqual(editor.surface.querySelector('a a'), null, `${label} nested anchors`);
            } else {
                assertEqual(editor.surface.querySelectorAll('a').length, 0, `${label} no link`);
            }
            if (strongText !== null) {
                assertEqual(editor.surface.querySelectorAll('strong').length, 1, `${label} strong`);
                assertEqual(editor.surface.querySelector('strong')?.textContent, strongText);
            } else {
                assertEqual(editor.surface.querySelectorAll('strong').length, 0, `${label} no strong`);
            }
            if (source.startsWith('- ')) {
                assertTrue(editor.surface.querySelector('ul, ol') !== null, `${label} list container`);
            }
            if (typed !== null) {
                typeCharacters(editor, 'X');
                assertEqual(control.value, typed, `${label} typing`);
                assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
            }
        }
    } finally {
        editor.destroy();
    }
}

export function testEscapeSuppressedPasteAndSelectionContainers(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const selectionElement = () => {
        const range = window.getSelection().getRangeAt(0);
        const node = range.startContainer;
        return node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    };
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const listLink = '- [x `abc` y](https://e.com)';
    const quoteLink = '> [x `abc` y](https://e.com)';
    const wrapper = '**x `abc` y**';
    const splitLink = '[Z\nQ](https://x.com)';
    const assertEditorSnapshot = (label, expected, {
        codeCount,
        codeText = null,
        linkText = null,
        linkHref = null,
        strongText = null,
        listCount = 0,
        quoteCount = 0,
    }) => {
        assertEqual(control.value, expected, `${label} value`);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} toolbar`);
        assertEqual(
            selectionElement()?.closest('code.wysiwyg-inline-code'),
            null,
            `${label} caret outside code`,
        );
        assertEqual(
            editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
            codeCount,
            `${label} code count`,
        );
        if (codeText !== null) {
            assertEqual(
                editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent,
                codeText,
                `${label} code text`,
            );
        }
        assertEqual(editor.surface.querySelectorAll('em').length, 0, `${label} no emphasis`);
        if (linkText !== null) {
            assertEqual(editor.surface.querySelectorAll('a').length, 1, `${label} link`);
            assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), linkHref);
            assertEqual(editor.surface.querySelector('a')?.textContent, linkText);
            assertEqual(editor.surface.querySelector('a a'), null, `${label} nested anchors`);
        } else {
            assertEqual(editor.surface.querySelectorAll('a').length, 0, `${label} no link`);
        }
        if (strongText !== null) {
            assertEqual(editor.surface.querySelectorAll('strong').length, 1, `${label} strong`);
            assertEqual(editor.surface.querySelector('strong')?.textContent, strongText);
        } else {
            assertEqual(editor.surface.querySelectorAll('strong').length, 0, `${label} no strong`);
        }
        assertEqual(editor.surface.querySelectorAll('ul, ol').length, listCount);
        assertEqual(editor.surface.querySelectorAll('blockquote').length, quoteCount);
    };
    try {
        for (const [
            label,
            source,
            offset,
            operation,
            payload,
            expected,
            codeText,
            linkText,
            linkHref,
            strongText,
            listCount,
            quoteCount,
        ] of [
            ['link start Escape paste split link', link, 0, 'paste', splitLink,
                '[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
                'abc', 'x [Z Q](https://x.com)abc y', 'https://e.com', null, 0, 0],
            ['link end Escape paste split strong', link, 3, 'paste', '**P\nQ**',
                '[x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
                'abc', 'x abc**P Q** y', 'https://e.com', null, 0, 0],
            ['nested link end Escape paste split strong', nestedLink, 3, 'paste', '**P\nQ**',
                '**[x `abc`\\*\\*P Q\\*\\* y](https://e.com)**',
                'abc', 'x abc**P Q** y', 'https://e.com', 'x abc**P Q** y', 0, 0],
            ['wrapper start Escape paste split link', wrapper, 0, 'paste', splitLink,
                '**x \\[Z Q\\](https://x.com)`abc` y**',
                'abc', null, null, 'x [Z Q](https://x.com)abc y', 0, 0],
            ['wrapper start Escape paste split strong', wrapper, 0, 'paste', '**P\nQ**',
                '**x \\*\\*P Q\\*\\*`abc` y**',
                'abc', null, null, 'x **P Q**abc y', 0, 0],
            ['list link start Escape paste split link', listLink, 0, 'paste', splitLink,
                '- [x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
                'abc', 'x [Z Q](https://x.com)abc y', 'https://e.com', null, 1, 0],
            ['quote link end Escape paste split strong', quoteLink, 3, 'paste', '**P\nQ**',
                '> [x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
                'abc', 'x abc**P Q** y', 'https://e.com', null, 0, 1],
            ['list link start Escape type plain', listLink, 0, 'type', 'X',
                '- [x X`abc` y](https://e.com)',
                'abc', 'x Xabc y', 'https://e.com', null, 1, 0],
            ['quote link end Escape type plain', quoteLink, 3, 'type', 'X',
                '> [x `abc`X y](https://e.com)',
                'abc', 'x abcX y', 'https://e.com', null, 0, 1],
        ]) {
            editor.setValue(source);
            placeCaretAtOffset(editor.surface, 'abc', offset);
            pressKey(editor.surface, 'Escape');
            assertEscapeSuppressedInlineCode(editor);
            assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} Escape`);
            if (operation === 'paste') {
                pasteIntoEditor(editor, payload);
            } else {
                typeCharacters(editor, payload);
            }
            assertEditorSnapshot(label, expected, {
                codeCount: 1,
                codeText,
                linkText,
                linkHref,
                strongText,
                listCount,
                quoteCount,
            });
        }

        for (const [
            label,
            source,
            start,
            end,
            operation,
            payload,
            expected,
            codeCount,
            codeText,
            linkText,
            linkHref,
            strongText,
            listCount,
            quoteCount,
        ] of [
            ['link selection Escape paste plain', link, 0, 1, 'paste', 'X',
                '[x X`bc` y](https://e.com)', 1, 'bc', 'x Xbc y', 'https://e.com', null, 0, 0],
            ['link selection Escape type plain', link, 0, 1, 'type', 'X',
                '[x X`bc` y](https://e.com)', 1, 'bc', 'x Xbc y', 'https://e.com', null, 0, 0],
            ['link selection Escape paste PnQ', link, 0, 1, 'paste', 'P\nQ',
                '[x P Q`bc` y](https://e.com)', 1, 'bc', 'x P Qbc y',
                'https://e.com', null, 0, 0],
            ['link selection Escape paste formatted', link, 0, 1, 'paste', '**Z**',
                '[x Z`bc` y](https://e.com)', 1, 'bc', 'x Zbc y', 'https://e.com', null, 0, 0],
            ['link whole Escape paste plain', link, 0, 3, 'paste', 'X',
                '[x X y](https://e.com)', 0, null, 'x X y', 'https://e.com', null, 0, 0],
            ['link whole Escape type plain', link, 0, 3, 'type', 'X',
                '[x X y](https://e.com)', 0, null, 'x X y', 'https://e.com', null, 0, 0],
            ['link whole Escape paste PnQ', link, 0, 3, 'paste', 'P\nQ',
                '[x P Q y](https://e.com)', 0, null, 'x P Q y', 'https://e.com', null, 0, 0],
            ['link whole Escape paste formatted', link, 0, 3, 'paste', '**Z**',
                '[x Z y](https://e.com)', 0, null, 'x Z y', 'https://e.com', null, 0, 0],
            ['nested selection Escape paste PnQ', nestedLink, 0, 1, 'paste', 'P\nQ',
                '**[x P Q`bc` y](https://e.com)**', 1, 'bc', 'x P Qbc y',
                'https://e.com', 'x P Qbc y', 0, 0],
            ['nested whole Escape paste plain', nestedLink, 0, 3, 'paste', 'X',
                '**[x X y](https://e.com)**', 0, null, 'x X y', 'https://e.com',
                'x X y', 0, 0],
            ['wrapper selection Escape paste plain', wrapper, 0, 1, 'paste', 'X',
                '**x X`bc` y**', 1, 'bc', null, null, 'x Xbc y', 0, 0],
            ['wrapper whole Escape paste plain', wrapper, 0, 3, 'paste', 'X',
                '**x X y**', 0, null, null, null, 'x X y', 0, 0],
            ['list selection Escape paste plain', listLink, 0, 1, 'paste', 'X',
                '- [x X`bc` y](https://e.com)', 1, 'bc', 'x Xbc y',
                'https://e.com', null, 1, 0],
            ['quote selection Escape type plain', quoteLink, 0, 1, 'type', 'X',
                '> [x X`bc` y](https://e.com)', 1, 'bc', 'x Xbc y',
                'https://e.com', null, 0, 1],
            ['list whole Escape paste PnQ', listLink, 0, 3, 'paste', 'P\nQ',
                '- [x P Q y](https://e.com)', 0, null, 'x P Q y',
                'https://e.com', null, 1, 0],
        ]) {
            editor.setValue(source);
            selectTextOffsets(editor.surface, 'abc', start, end);
            pressKey(editor.surface, 'Escape');
            assertEscapeSuppressedInlineCode(editor);
            if (operation === 'paste') {
                pasteIntoEditor(editor, payload);
            } else {
                typeCharacters(editor, payload);
            }
            assertEditorSnapshot(label, expected, {
                codeCount,
                codeText,
                linkText,
                linkHref,
                strongText,
                listCount,
                quoteCount,
            });
        }
    } finally {
        editor.destroy();
    }
}

export function testEscapeSuppressedPerKeyTypingMatchesBulkInsertion(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const selectionElement = () => {
        const range = window.getSelection().getRangeAt(0);
        const node = range.startContainer;
        return node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    };
    const typePayload = (payload) => {
        for (const character of payload) {
            if (character === '\n') {
                pressKey(editor.surface, 'Enter');
            } else {
                insertSurfaceText(editor, character);
            }
        }
    };
    const assertEditorSnapshot = (label, expected, {
        codeCount,
        codeText = null,
        linkText = null,
        linkHref = null,
        strongText = null,
        listCount = 0,
        quoteCount = 0,
    }) => {
        assertEqual(control.value, expected, `${label} value`);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} toolbar`);
        assertEqual(
            selectionElement()?.closest('code.wysiwyg-inline-code'),
            null,
            `${label} caret outside code`,
        );
        assertEqual(editor.getState().suppressedInline.length, 0, `${label} suppression cleared`);
        assertTrue(editor.getState().literalInlineRun !== null, `${label} literal run active`);
        assertEqual(editor.getState().selection.anchor.affinity ?? null, null, `${label} affinity`);
        assertEqual(
            editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
            codeCount,
            `${label} code count`,
        );
        if (codeText !== null) {
            assertEqual(
                editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent,
                codeText,
                `${label} code text`,
            );
        }
        assertEqual(
            editor.surface.querySelectorAll('em, s, u, .wysiwyg-spoiler').length,
            0,
            `${label} no extra inline formatting`,
        );
        if (linkText !== null) {
            assertEqual(editor.surface.querySelectorAll('a').length, 1, `${label} link`);
            assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), linkHref);
            assertEqual(editor.surface.querySelector('a')?.textContent, linkText, `${label} link text`);
            assertEqual(editor.surface.querySelector('a a'), null, `${label} nested anchors`);
        } else {
            assertEqual(editor.surface.querySelectorAll('a').length, 0, `${label} no link`);
        }
        if (strongText !== null) {
            assertEqual(editor.surface.querySelectorAll('strong').length, 1, `${label} strong`);
            assertEqual(editor.surface.querySelector('strong')?.textContent, strongText);
        } else {
            assertEqual(editor.surface.querySelectorAll('strong').length, 0, `${label} no strong`);
        }
        assertEqual(editor.surface.querySelectorAll('ul, ol').length, listCount, `${label} lists`);
        assertEqual(editor.surface.querySelectorAll('blockquote').length, quoteCount, `${label} quotes`);
    };

    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const listLink = '- [x `abc` y](https://e.com)';
    const quoteLink = '> [x `abc` y](https://e.com)';
    const wrapper = '**x `abc` y**';
    try {
        for (const [
            label,
            source,
            selection,
            payload,
            expected,
            codeCount,
            codeText,
            linkText,
            linkHref,
            strongText,
            listCount,
            quoteCount,
        ] of [
            ['link start keys strong', link, [0, 0], '**P**',
                '[x \\*\\*P\\*\\*`abc` y](https://e.com)',
                1, 'abc', 'x **P**abc y', 'https://e.com', null, 0, 0],
            ['link end keys strike', link, [3, 3], '~~Z~~',
                '[x `abc`\\~\\~Z\\~\\~ y](https://e.com)',
                1, 'abc', 'x abc~~Z~~ y', 'https://e.com', null, 0, 0],
            ['link start keys spoiler', link, [0, 0], '||Z||',
                '[x \\|\\|Z\\|\\|`abc` y](https://e.com)',
                1, 'abc', 'x ||Z||abc y', 'https://e.com', null, 0, 0],
            ['link start keys underline', link, [0, 0], '__Z__',
                '[x \\_\\_Z\\_\\_`abc` y](https://e.com)',
                1, 'abc', 'x __Z__abc y', 'https://e.com', null, 0, 0],
            ['link start keys link', link, [0, 0], '[Z](https://x.com)',
                '[x \\[Z\\](https://x.com)`abc` y](https://e.com)',
                1, 'abc', 'x [Z](https://x.com)abc y', 'https://e.com', null, 0, 0],
            ['link start keys enter', link, [0, 0], '**P\nQ**',
                '[x \\*\\*P Q\\*\\*`abc` y](https://e.com)',
                1, 'abc', 'x **P Q**abc y', 'https://e.com', null, 0, 0],
            ['nested link start keys underline', nestedLink, [0, 0], '__Z__',
                '**[x \\_\\_Z\\_\\_`abc` y](https://e.com)**',
                1, 'abc', 'x __Z__abc y', 'https://e.com', 'x __Z__abc y', 0, 0],
            ['wrapper start keys strong', wrapper, [0, 0], '**P**',
                '**x \\*\\*P\\*\\*`abc` y**',
                1, 'abc', null, null, 'x **P**abc y', 0, 0],
            ['wrapper start keys enter', wrapper, [0, 0], '**P\nQ**',
                '**x \\*\\*P Q\\*\\*`abc` y**',
                1, 'abc', null, null, 'x **P Q**abc y', 0, 0],
            ['wrapper end keys spoiler', wrapper, [3, 3], '||Z||',
                '**x `abc`\\|\\|Z\\|\\| y**',
                1, 'abc', null, null, 'x abc||Z|| y', 0, 0],
            ['list link start keys strike', listLink, [0, 0], '~~Z~~',
                '- [x \\~\\~Z\\~\\~`abc` y](https://e.com)',
                1, 'abc', 'x ~~Z~~abc y', 'https://e.com', null, 1, 0],
            ['quote link start keys underline', quoteLink, [0, 0], '__Z__',
                '> [x \\_\\_Z\\_\\_`abc` y](https://e.com)',
                1, 'abc', 'x __Z__abc y', 'https://e.com', null, 0, 1],
            ['link partial selection keys strike', link, [0, 1], '~~Z~~',
                '[x \\~\\~Z\\~\\~`bc` y](https://e.com)',
                1, 'bc', 'x ~~Z~~bc y', 'https://e.com', null, 0, 0],
            ['link whole selection keys strong', link, [0, 3], '**P**',
                '[x \\*\\*P\\*\\* y](https://e.com)',
                0, null, 'x **P** y', 'https://e.com', null, 0, 0],
            ['nested partial selection keys underline', nestedLink, [0, 1], '__Z__',
                '**[x \\_\\_Z\\_\\_`bc` y](https://e.com)**',
                1, 'bc', 'x __Z__bc y', 'https://e.com', 'x __Z__bc y', 0, 0],
            ['wrapper partial selection keys underline', wrapper, [0, 1], '__Z__',
                '**x \\_\\_Z\\_\\_`bc` y**',
                1, 'bc', null, null, 'x __Z__bc y', 0, 0],
            ['list partial selection keys enter', listLink, [0, 1], '**P\nQ**',
                '- [x \\*\\*P Q\\*\\*`bc` y](https://e.com)',
                1, 'bc', 'x **P Q**bc y', 'https://e.com', null, 1, 0],
            ['quote whole selection keys spoiler', quoteLink, [0, 3], '||Z||',
                '> [x \\|\\|Z\\|\\| y](https://e.com)',
                0, null, 'x ||Z|| y', 'https://e.com', null, 0, 1],
        ]) {
            editor.setValue(source);
            if (selection[0] === selection[1]) {
                placeCaretAtOffset(editor.surface, 'abc', selection[0]);
            } else {
                selectTextOffsets(editor.surface, 'abc', selection[0], selection[1]);
            }
            pressKey(editor.surface, 'Escape');
            assertEscapeSuppressedInlineCode(editor);
            typePayload(payload);
            assertEditorSnapshot(label, expected, {
                codeCount,
                codeText,
                linkText,
                linkHref,
                strongText,
                listCount,
                quoteCount,
            });
        }

        editor.setValue(link);
        placeCaretAtOffset(editor.surface, 'abc', 0);
        pressKey(editor.surface, 'Escape');
        typeCharacters(editor, '**');
        assertTrue(editor.getState().literalInlineRun !== null);
        setModelSelection(editor, [0], 0, [0], 0);
        assertEqual(editor.getState().literalInlineRun, null, 'caret change must clear the literal run');
        assertEqual(editor.getState().suppressedInline.length, 0);

        editor.setValue(link);
        placeCaretAtOffset(editor.surface, 'abc', 0);
        pressKey(editor.surface, 'Escape');
        typeCharacters(editor, '*');
        assertTrue(editor.getState().literalInlineRun !== null);
        pressKey(editor.surface, 'Escape');
        assertEqual(editor.getState().literalInlineRun, null, 'Escape must exit the literal run');
    } finally {
        editor.destroy();
    }
}

export function testEscapeSuppressedPerKeyTypingWhitespaceBoundaries(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const typePayload = (payload) => {
        for (const character of payload) {
            if (character === '\n') {
                pressKey(editor.surface, 'Enter');
            } else {
                insertSurfaceText(editor, character);
            }
        }
    };
    const assertSnapshot = (label, expected, {
        text,
        codeText,
        linkText = null,
        strongText = null,
        emText = null,
        underlineText = null,
        strikeText = null,
        spoilerText = null,
        listCount = 0,
    }) => {
        assertEqual(control.value, expected, `${label} value`);
        assertTrue(editor.getState().literalInlineRun !== null, `${label} literal run active`);
        assertEqual(
            editor.surface.querySelectorAll('code.wysiwyg-inline-code').length,
            1,
            `${label} code count`,
        );
        assertEqual(
            editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent,
            codeText,
            `${label} code text`,
        );
        assertEqual(editor.surface.textContent, text, `${label} text`);
        assertEqual(editor.surface.querySelectorAll('a').length, linkText === null ? 0 : 1);
        assertEqual(editor.surface.querySelector('a a'), null);
        if (linkText !== null) {
            assertEqual(editor.surface.querySelector('a')?.textContent, linkText);
            assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
        }
        assertEqual(editor.surface.querySelectorAll('strong').length, strongText === null ? 0 : 1);
        if (strongText !== null) {
            assertEqual(editor.surface.querySelector('strong')?.textContent, strongText);
        }
        assertEqual(editor.surface.querySelectorAll('em').length, emText === null ? 0 : 1);
        if (emText !== null) {
            assertEqual(editor.surface.querySelector('em')?.textContent, emText);
        }
        assertEqual(editor.surface.querySelectorAll('u').length, underlineText === null ? 0 : 1);
        if (underlineText !== null) {
            assertEqual(editor.surface.querySelector('u')?.textContent, underlineText);
        }
        assertEqual(editor.surface.querySelectorAll('s').length, strikeText === null ? 0 : 1);
        if (strikeText !== null) {
            assertEqual(editor.surface.querySelector('s')?.textContent, strikeText);
        }
        assertEqual(
            editor.surface.querySelectorAll('.wysiwyg-spoiler').length,
            spoilerText === null ? 0 : 1,
        );
        if (spoilerText !== null) {
            assertEqual(
                editor.surface.querySelector('.wysiwyg-spoiler')?.textContent,
                spoilerText,
            );
        }
        assertEqual(editor.surface.querySelectorAll('ul, ol').length, listCount);
    };
    try {
        for (const [
            label,
            source,
            selection,
            payload,
            expected,
            spec,
        ] of [
            ['heading Space P', '# `abc`', [0, 0], ' P', '# P`abc`',
                {text: 'Pabc', codeText: 'abc'}],
            ['heading Enter P', '# `abc`', [0, 0], '\nP', '# P`abc`',
                {text: 'Pabc', codeText: 'abc'}],
            ['subtext Space P', '-# `abc`', [0, 0], ' P', '-# P`abc`',
                {text: 'Pabc', codeText: 'abc'}],
            ['list Space P', '- `abc`', [0, 0], ' P', '- P`abc`',
                {text: 'Pabc', codeText: 'abc', listCount: 1}],
            ['ordered Enter P', '1. `abc`', [0, 0], '\nP', '1. P`abc`',
                {text: 'Pabc', codeText: 'abc', listCount: 1}],
            ['nested list Space P', '- parent\n  - `abc`', [0, 0], ' P',
                '- parent\n  - P`abc`',
                {text: 'parentPabc', codeText: 'abc', listCount: 2}],
            ['nested list Enter P', '- parent\n  - `abc`', [0, 0], '\nP',
                '- parent\n  - P`abc`',
                {text: 'parentPabc', codeText: 'abc', listCount: 2}],
            ['heading bold start Space P', '# **`abc`**', [0, 0], ' P',
                '# **P`abc`**',
                {text: 'Pabc', codeText: 'abc', strongText: 'Pabc'}],
            ['heading link bold start Space P', '# [**`abc`**](https://e.com)', [0, 0], ' P',
                '# [ **P`abc`**](https://e.com)',
                {text: ' Pabc', codeText: 'abc', linkText: ' Pabc', strongText: 'Pabc'}],
            ['wrapper strong start Space P', '**`abc`**', [0, 0], ' P',
                ' **P`abc`**',
                {text: ' Pabc', codeText: 'abc', strongText: 'Pabc'}],
            ['wrapper strong end P Space Q', '**`abc`**', [3, 3], 'P Q',
                '**`abc`P Q**',
                {text: 'abcP Q', codeText: 'abc', strongText: 'abcP Q'}],
            ['wrapper strong end P Enter Q', '**`abc`**', [3, 3], 'P\nQ',
                '**`abc`P Q**',
                {text: 'abcP Q', codeText: 'abc', strongText: 'abcP Q'}],
            ['wrapper underline end P Space Q', '__`abc`__', [3, 3], 'P Q',
                '__`abc`P Q__',
                {text: 'abcP Q', codeText: 'abc', underlineText: 'abcP Q'}],
            ['wrapper strike start Space P', '~~`abc`~~', [0, 0], ' P',
                ' ~~P`abc`~~',
                {text: ' Pabc', codeText: 'abc', strikeText: 'Pabc'}],
            ['wrapper spoiler end P Enter Q', '||`abc`||', [3, 3], 'P\nQ',
                '||`abc`P Q||',
                {text: 'abcP Q', codeText: 'abc', spoilerText: 'abcP Q'}],
            ['link strong end P Space Q', '[**`abc`**](https://e.com)', [3, 3], 'P Q',
                '[**`abc`P Q**](https://e.com)',
                {text: 'abcP Q', codeText: 'abc', linkText: 'abcP Q', strongText: 'abcP Q'}],
            ['link label end P Space Q', '[x `abc`](https://e.com)', [3, 3], 'P Q',
                '[x `abc`P Q](https://e.com)',
                {text: 'x abcP Q', codeText: 'abc', linkText: 'x abcP Q'}],
            ['emphasis selection Space P', '*x `abc`*', [2, 3], ' P',
                '*x `ab` P*',
                {text: 'x ab P', codeText: 'ab', emText: 'x ab P'}],
            ['strong selection Enter P', '**x `abc`**', [2, 3], '\nP',
                '**x `ab` P**',
                {text: 'x ab P', codeText: 'ab', strongText: 'x ab P'}],
            ['link selection Space P', '[x `abc` y](https://e.com)', [0, 1], ' P',
                '[x  P`bc` y](https://e.com)',
                {text: 'x  Pbc y', codeText: 'bc', linkText: 'x  Pbc y'}],
        ]) {
            editor.setValue(source);
            if (selection[0] === selection[1]) {
                placeCaretAtOffset(editor.surface, 'abc', selection[0]);
            } else {
                selectTextOffsets(editor.surface, 'abc', selection[0], selection[1]);
            }
            pressKey(editor.surface, 'Escape');
            assertEscapeSuppressedInlineCode(editor);
            typePayload(payload);
            assertSnapshot(label, expected, spec);
        }
    } finally {
        editor.destroy();
    }
}

export function testEscapeSuppressedPerKeyTypingRemapsCaretAfterLeadingTrim(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const selectionElement = () => {
        const range = window.getSelection().getRangeAt(0);
        const node = range.startContainer;
        return node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    };
    const typePayload = (payload) => {
        for (const character of payload) {
            if (character === '\n') {
                pressKey(editor.surface, 'Enter');
            } else {
                insertSurfaceText(editor, character);
            }
        }
    };
    const mountEscaped = (source, start = 0, end = start) => {
        editor.setValue(source);
        if (start === end) {
            placeCaretAtOffset(editor.surface, 'abc', start);
        } else {
            selectTextOffsets(editor.surface, 'abc', start, end);
        }
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        pressKey(editor.surface, 'Escape');
        assertEscapeSuppressedInlineCode(editor);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
    };
    const assertOutsideCode = (label, path, offset) => {
        const selection = editor.getState().selection;
        assertEqual(selection.anchor.path.join(','), path.join(','), `${label} path`);
        assertEqual(selection.anchor.offset, offset, `${label} offset`);
        assertEqual(selection.anchor.affinity ?? null, null, `${label} affinity`);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} toolbar`);
        assertEqual(
            selectionElement()?.closest('code.wysiwyg-inline-code'),
            null,
            `${label} DOM caret outside code`,
        );
    };
    const assertCodeText = (label, codeText) => {
        assertEqual(
            editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent,
            codeText,
            `${label} code text`,
        );
    };

    const blockStarts = [
        ['heading', '# `abc`', [0]],
        ['subtext', '-# `abc`', [0]],
        ['list', '- `abc`', [0, 'items', 0]],
        ['ordered', '1. `abc`', [0, 'items', 0]],
        ['nested', '- parent\n  - `abc`', [0, 'items', 0, 'lists', 0, 'items', 0]],
        ['quote-list', '> - `abc`', [0, 'children', 0, 'items', 0]],
        ['wrapper heading', '# **`abc`**', [0]],
    ];
    try {
        for (const [label, source, path] of blockStarts) {
            for (const [kind, payload] of [['Space', ' '], ['Enter', '\n']]) {
                const textLabel = `${label} Escape ${kind} alone`;
                mountEscaped(source);
                typePayload(payload);
                assertEqual(control.value, source, `${textLabel} value`);
                assertOutsideCode(textLabel, path, 0);
                assertCodeText(textLabel, 'abc');
                pressKey(editor.surface, 'Backspace');
                assertEqual(control.value, source, `${textLabel} Backspace`);
                assertEqual(editor.getState().literalInlineRun, null, `${textLabel} Backspace run ended`);
                assertOutsideCode(`${textLabel} Backspace`, path, 0);
                assertCodeText(`${textLabel} Backspace`, 'abc');

                mountEscaped(source);
                typePayload(payload);
                pressKey(editor.surface, 'Delete');
                assertEqual(control.value, source, `${textLabel} Delete`);
                assertEqual(editor.getState().literalInlineRun, null, `${textLabel} Delete run ended`);
                assertOutsideCode(`${textLabel} Delete`, path, 0);
                assertCodeText(`${textLabel} Delete`, 'abc');
            }
        }

        for (const [
            label,
            source,
            path,
            payload,
            expected,
            afterBackspace,
        ] of [
            ['heading Space P', '# `abc`', [0], ' P', '# P`abc`', '# `abc`'],
            ['heading Enter P', '# `abc`', [0], '\nP', '# P`abc`', '# `abc`'],
            ['subtext Space P', '-# `abc`', [0], ' P', '-# P`abc`', '-# `abc`'],
            ['list Enter P', '- `abc`', [0, 'items', 0], '\nP', '- P`abc`', '- `abc`'],
            ['ordered Space P', '1. `abc`', [0, 'items', 0], ' P', '1. P`abc`', '1. `abc`'],
            ['nested Enter P', '- parent\n  - `abc`',
                [0, 'items', 0, 'lists', 0, 'items', 0], '\nP',
                '- parent\n  - P`abc`', '- parent\n  - `abc`'],
            ['quote-list Space P', '> - `abc`', [0, 'children', 0, 'items', 0], ' P',
                '> - P`abc`', '> - `abc`'],
            ['wrapper heading Space P', '# **`abc`**', [0], ' P',
                '# **P`abc`**', '# **`abc`**'],
        ]) {
            mountEscaped(source);
            typePayload(payload);
            assertEqual(control.value, expected, `${label} value`);
            assertOutsideCode(label, path, 1);
            assertCodeText(label, 'abc');
            pressKey(editor.surface, 'Backspace');
            assertEqual(control.value, afterBackspace, `${label} Backspace`);
            assertEqual(editor.getState().literalInlineRun, null, `${label} Backspace run ended`);
            assertOutsideCode(`${label} Backspace`, path, 0);
            assertCodeText(`${label} Backspace`, 'abc');

            mountEscaped(source);
            typePayload(payload);
            pressKey(editor.surface, 'Delete');
            assertEqual(control.value, expected, `${label} Delete`);
            assertEqual(editor.getState().literalInlineRun, null, `${label} Delete run ended`);
            assertOutsideCode(`${label} Delete`, path, 1);
            assertCodeText(`${label} Delete`, 'abc');
        }

        for (const [
            label,
            source,
            path,
            payload,
            expected,
            afterBackspace,
        ] of [
            ['heading selection Space P', '# `abc`', [0], ' P', '# P`bc`', '# `bc`'],
            ['subtext selection Enter P', '-# `abc`', [0], '\nP', '-# P`bc`', '-# `bc`'],
            ['list selection Space P', '- `abc`', [0, 'items', 0], ' P', '- P`bc`', '- `bc`'],
            ['nested selection Enter P', '- parent\n  - `abc`',
                [0, 'items', 0, 'lists', 0, 'items', 0], '\nP',
                '- parent\n  - P`bc`', '- parent\n  - `bc`'],
            ['quote-list selection Space P', '> - `abc`', [0, 'children', 0, 'items', 0], ' P',
                '> - P`bc`', '> - `bc`'],
            ['wrapper heading selection Space P', '# **`abc`**', [0], ' P',
                '# **P`bc`**', '# **`bc`**'],
        ]) {
            mountEscaped(source, 0, 1);
            typePayload(payload);
            assertEqual(control.value, expected, `${label} value`);
            assertOutsideCode(label, path, 1);
            assertCodeText(label, 'bc');
            pressKey(editor.surface, 'Backspace');
            assertEqual(control.value, afterBackspace, `${label} Backspace`);
            assertEqual(editor.getState().literalInlineRun, null, `${label} Backspace run ended`);
            assertOutsideCode(`${label} Backspace`, path, 0);
            assertCodeText(`${label} Backspace`, 'bc');

            mountEscaped(source, 0, 1);
            typePayload(payload);
            pressKey(editor.surface, 'Delete');
            assertEqual(control.value, expected, `${label} Delete`);
            assertEqual(editor.getState().literalInlineRun, null, `${label} Delete run ended`);
            assertOutsideCode(`${label} Delete`, path, 1);
            assertCodeText(`${label} Delete`, 'bc');
        }

        for (const [label, source, path] of [
            ['heading selection Space alone', '# `abc`', [0]],
            ['list selection Space alone', '- `abc`', [0, 'items', 0]],
        ]) {
            const expected = source.replace('abc', 'bc');
            mountEscaped(source, 0, 1);
            typePayload(' ');
            assertEqual(control.value, expected, `${label} value`);
            assertOutsideCode(label, path, 0);
            assertCodeText(label, 'bc');
            pressKey(editor.surface, 'Backspace');
            assertEqual(control.value, expected, `${label} Backspace`);
            assertEqual(editor.getState().literalInlineRun, null, `${label} Backspace run ended`);
            assertOutsideCode(`${label} Backspace`, path, 0);
            assertCodeText(`${label} Backspace`, 'bc');

            mountEscaped(source, 0, 1);
            typePayload(' ');
            pressKey(editor.surface, 'Delete');
            assertEqual(control.value, expected, `${label} Delete`);
            assertEqual(editor.getState().literalInlineRun, null, `${label} Delete run ended`);
            assertOutsideCode(`${label} Delete`, path, 0);
            assertCodeText(`${label} Delete`, 'bc');
        }
    } finally {
        editor.destroy();
    }
}

export function testEscapeLiteralRunEndsOnDeleteAndClearsWhitespaceOnlyRuns(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const selectionElement = () => {
        const range = window.getSelection().getRangeAt(0);
        const node = range.startContainer;
        return node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    };
    const typePayload = (payload) => {
        for (const character of payload) {
            if (character === '\n') {
                pressKey(editor.surface, 'Enter');
            } else {
                insertSurfaceText(editor, character);
            }
        }
    };
    const escapeAt = (source, place) => {
        editor.setValue(source);
        place();
        pressKey(editor.surface, 'Escape');
        assertTrue(
            editor.getState().suppressedInline.includes('inline-code'),
            'Escape must suppress inline code',
        );
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
    };
    const assertOutsideCode = (label, path, offset) => {
        const selection = editor.getState().selection;
        assertEqual(selection.anchor.path.join(','), path.join(','), `${label} path`);
        assertEqual(selection.anchor.offset, offset, `${label} offset`);
        assertEqual(selection.anchor.affinity ?? null, null, `${label} affinity`);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} toolbar`);
        assertEqual(
            selectionElement()?.closest('code.wysiwyg-inline-code'),
            null,
            `${label} DOM caret outside code`,
        );
    };
    const assertRunEnded = (label) => {
        const state = editor.getState();
        assertEqual(state.literalInlineRun, null, `${label} literal run ended`);
        assertEqual(state.suppressedInline.length, 0, `${label} suppression cleared`);
        assertEqual(state.pendingInline.length, 0, `${label} pending inline cleared`);
    };
    const assertCodeText = (label, codeText) => {
        assertEqual(
            editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent,
            codeText,
            `${label} code text`,
        );
    };

    const blocks = [
        {label: 'heading', source: '# `abc`', path: [0], expectedP: '# **P**`abc`'},
        {label: 'subtext', source: '-# `abc`', path: [0], expectedP: '-# **P**`abc`'},
        {label: 'list', source: '- `abc`', path: [0, 'items', 0], expectedP: '- **P**`abc`'},
        {label: 'ordered', source: '1. `abc`', path: [0, 'items', 0], expectedP: '1. **P**`abc`'},
        {label: 'nested', source: '- parent\n  - `abc`',
            path: [0, 'items', 0, 'lists', 0, 'items', 0],
            expectedP: '- parent\n  - **P**`abc`'},
        {label: 'quote-list', source: '> - `abc`', path: [0, 'children', 0, 'items', 0],
            expectedP: '> - **P**`abc`'},
        {label: 'wrapper heading', source: '# **`abc`**', path: [0],
            expectedP: '# **P****`abc`**'},
    ];

    try {
        escapeAt('[x `abc` y](https://e.com)', () => {
            placeCaretAtOffset(editor.surface, 'abc', 3);
        });
        assertEqual(editor.getState().selection.anchor.offset, 5);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        typeCharacters(editor, 'Z');
        assertEqual(control.value, '[x `abc`Z y](https://e.com)');
        assertTrue(editor.getState().literalInlineRun !== null);
        assertOutsideCode('link visible literal', [0], 6);
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, '[x `abc`Zy](https://e.com)');
        assertRunEnded('link Delete');
        assertOutsideCode('link Delete', [0], 6);
        assertCodeText('link Delete', 'abc');
        assertEqual(
            editor.surface.querySelector('a.wysiwyg-link')?.getAttribute('href'),
            'https://e.com',
        );
        assertEqual(editor.surface.querySelector('a.wysiwyg-link')?.textContent, 'x abcZy');
        typeCharacters(editor, '**B**');
        assertEqual(control.value, '[x `abc`Z**B**y](https://e.com)');
        assertRunEnded('link markdown after Delete');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'B');

        escapeAt('[x `abc` y](https://e.com)', () => {
            placeCaretAtOffset(editor.surface, 'abc', 3);
        });
        typeCharacters(editor, 'Z');
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '[x `abc` y](https://e.com)');
        assertRunEnded('link Backspace');
        assertOutsideCode('link Backspace', [0], 5);
        assertCodeText('link Backspace', 'abc');

        for (const block of blocks) {
            for (const [kind, payload] of [['Space', ' '], ['Enter', '\n']]) {
                for (const key of ['Backspace', 'Delete']) {
                    const label = `${block.label} Escape ${kind} ${key}`;
                    escapeAt(block.source, () => {
                        placeCaretAtOffset(editor.surface, 'abc', 0);
                    });
                    assertEqual(
                        editor.getState().selection.anchor.affinity,
                        'inside-code',
                        `${label} initial affinity`,
                    );
                    typePayload(payload);
                    assertEqual(control.value, block.source, `${label} whitespace value`);
                    assertTrue(editor.getState().literalInlineRun !== null, `${label} run active`);
                    assertEqual(
                        editor.getState().literalInlineRun.visible,
                        false,
                        `${label} whitespace trimmed`,
                    );
                    assertOutsideCode(label, block.path, 0);
                    pressKey(editor.surface, key);
                    assertEqual(control.value, block.source, `${label} raw unchanged`);
                    assertRunEnded(label);
                    assertOutsideCode(`${label} cleared`, block.path, 0);
                    typeCharacters(editor, '**P**');
                    assertEqual(control.value, block.expectedP, `${label} markdown value`);
                    assertRunEnded(`${label} markdown`);
                    assertOutsideCode(`${label} markdown`, block.path, 1);
                    assertCodeText(`${label} markdown`, 'abc');
                }
            }
        }

        for (const block of blocks) {
            for (const key of ['Backspace', 'Delete']) {
                const label = `${block.label} selection Space ${key}`;
                escapeAt(block.source, () => {
                    selectTextOffsets(editor.surface, 'abc', 0, 1);
                });
                typePayload(' ');
                const rest = block.source.replace('`abc`', '`bc`');
                assertEqual(control.value, rest, `${label} value`);
                assertTrue(editor.getState().literalInlineRun !== null, `${label} run active`);
                assertEqual(
                    editor.getState().literalInlineRun.visible,
                    false,
                    `${label} whitespace trimmed`,
                );
                assertOutsideCode(label, block.path, 0);
                pressKey(editor.surface, key);
                assertEqual(control.value, rest, `${label} raw unchanged`);
                assertRunEnded(label);
                assertOutsideCode(`${label} cleared`, block.path, 0);
                typeCharacters(editor, '**P**');
                const expected = block.label === 'wrapper heading'
                    ? '# **P****`bc`**'
                    : block.source.replace('`abc`', '**P**`bc`');
                assertEqual(control.value, expected, `${label} markdown value`);
                assertRunEnded(`${label} markdown`);
                assertOutsideCode(`${label} markdown`, block.path, 1);
                assertCodeText(`${label} markdown`, 'bc');
            }
        }

        for (const {
            label,
            source,
            path,
            expected,
        } of [
            {label: 'heading tail', source: '# `abc` tail', path: [0], expected: '# `abc`Ztail'},
            {label: 'subtext tail', source: '-# `abc` tail', path: [0], expected: '-# `abc`Ztail'},
            {label: 'list tail', source: '- `abc` tail', path: [0, 'items', 0],
                expected: '- `abc`Ztail'},
            {label: 'ordered tail', source: '1. `abc` tail', path: [0, 'items', 0],
                expected: '1. `abc`Ztail'},
            {label: 'nested tail', source: '- parent\n  - `abc` tail',
                path: [0, 'items', 0, 'lists', 0, 'items', 0],
                expected: '- parent\n  - `abc`Ztail'},
            {label: 'quote-list tail', source: '> - `abc` tail',
                path: [0, 'children', 0, 'items', 0],
                expected: '> - `abc`Ztail'},
            {label: 'wrapper heading tail', source: '# **`abc`** tail', path: [0],
                expected: '# **`abc`Z**tail'},
        ]) {
            escapeAt(source, () => {
                placeCaretAtOffset(editor.surface, 'abc', 3);
            });
            typeCharacters(editor, 'Z');
            assertTrue(editor.getState().literalInlineRun !== null, `${label} run active`);
            pressKey(editor.surface, 'Delete');
            assertEqual(control.value, expected, `${label} Delete value`);
            assertRunEnded(label);
            assertOutsideCode(label, path, 4);
            assertCodeText(label, 'abc');
        }
    } finally {
        editor.destroy();
    }
}

export function testModifiedWordDeletionEndsEscapeLiteralRun(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const selectionElement = () => {
        const range = window.getSelection().getRangeAt(0);
        const node = range.startContainer;
        return node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
    };
    const typePayload = (payload) => {
        for (const character of payload) {
            if (character === '\n') {
                pressKey(editor.surface, 'Enter');
            } else {
                insertSurfaceText(editor, character);
            }
        }
    };
    const escapeAt = (source, place) => {
        editor.setValue(source);
        place();
        pressKey(editor.surface, 'Escape');
        assertTrue(
            editor.getState().suppressedInline.includes('inline-code'),
            'Escape must suppress inline code',
        );
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
    };
    const assertOutsideCode = (label, path, offset) => {
        const selection = editor.getState().selection;
        assertEqual(selection.anchor.path.join(','), path.join(','), `${label} path`);
        assertEqual(selection.anchor.offset, offset, `${label} offset`);
        assertEqual(selection.anchor.affinity ?? null, null, `${label} affinity`);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false', `${label} toolbar`);
        assertEqual(
            selectionElement()?.closest('code.wysiwyg-inline-code'),
            null,
            `${label} DOM caret outside code`,
        );
    };
    const assertRunEnded = (label) => {
        const state = editor.getState();
        assertEqual(state.literalInlineRun, null, `${label} literal run ended`);
        assertEqual(state.suppressedInline.length, 0, `${label} suppression cleared`);
        assertEqual(state.pendingInline.length, 0, `${label} pending inline cleared`);
    };
    const assertCodeText = (label, codeText) => {
        assertEqual(
            editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
            codeText,
            `${label} code text`,
        );
    };
    const modifiers = [
        ['Ctrl', {ctrlKey: true}],
        ['Meta', {metaKey: true}],
        ['Alt', {altKey: true}],
    ];
    const blocks = [
        {
            label: 'heading',
            source: '# `abc`',
            path: [0],
            expectedP: '# **P**`abc`',
            leadingForward: '# P',
            leadingForwardTyped: '# P**B**',
            emptyMarker: '# ',
        },
        {
            label: 'subtext',
            source: '-# `abc`',
            path: [0],
            expectedP: '-# **P**`abc`',
            leadingForward: '-# P',
            leadingForwardTyped: '-# P**B**',
            emptyMarker: '-# ',
        },
        {
            label: 'list',
            source: '- `abc`',
            path: [0, 'items', 0],
            expectedP: '- **P**`abc`',
            leadingForward: '- P',
            leadingForwardTyped: '- P**B**',
            emptyMarker: '- ',
        },
        {
            label: 'ordered',
            source: '1. `abc`',
            path: [0, 'items', 0],
            expectedP: '1. **P**`abc`',
            leadingForward: '1. P',
            leadingForwardTyped: '1. P**B**',
            emptyMarker: '1. ',
        },
        {
            label: 'nested',
            source: '- parent\n  - `abc`',
            path: [0, 'items', 0, 'lists', 0, 'items', 0],
            expectedP: '- parent\n  - **P**`abc`',
            leadingForward: '- parent\n  - P',
            leadingForwardTyped: '- parent\n  - P**B**',
            emptyMarker: '- parent\n  - ',
        },
        {
            label: 'quote-list',
            source: '> - `abc`',
            path: [0, 'children', 0, 'items', 0],
            expectedP: '> - **P**`abc`',
            leadingForward: '> - P',
            leadingForwardTyped: '> - P**B**',
            emptyMarker: '> - ',
        },
        {
            label: 'wrapper heading',
            source: '# **`abc`**',
            path: [0],
            expectedP: '# **P****`abc`**',
            leadingForward: '# **P**',
            leadingForwardTyped: '# **P**\\**B*\\*',
            emptyMarker: '# ',
        },
    ];

    try {
        for (const [modifierLabel, modifier] of modifiers) {
            escapeAt('`abc`', () => {
                placeCaretAtOffset(editor.surface, 'abc', 3);
            });
            assertEqual(editor.getState().selection.anchor.offset, 3);
            assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
            typePayload('Z');
            assertEqual(control.value, '`abc`Z');
            assertTrue(editor.getState().literalInlineRun !== null);
            assertEqual(editor.getState().literalInlineRun.visible, true);
            assertOutsideCode(`paragraph trailing Z ${modifierLabel}`, [0], 4);
            pressKey(editor.surface, 'Delete', modifier);
            assertEqual(control.value, '`abc`Z');
            assertRunEnded(`paragraph trailing Z ${modifierLabel} Delete`);
            assertOutsideCode(`paragraph trailing Z ${modifierLabel} Delete`, [0], 4);
            assertCodeText(`paragraph trailing Z ${modifierLabel} Delete`, 'abc');
            typeCharacters(editor, '**B**');
            assertEqual(control.value, '`abc`Z**B**');
            assertRunEnded(`paragraph trailing Z ${modifierLabel} markdown`);
            assertEqual(editor.surface.querySelector('strong')?.textContent, 'B');
        }

        for (const [modifierLabel, modifier] of modifiers) {
            for (const key of ['Backspace', 'Delete']) {
                const label = `heading trimmed Space ${modifierLabel} ${key}`;
                escapeAt('# `abc`', () => {
                    placeCaretAtOffset(editor.surface, 'abc', 0);
                });
                typePayload(' ');
                assertEqual(control.value, '# `abc`');
                assertTrue(editor.getState().literalInlineRun !== null);
                assertEqual(editor.getState().literalInlineRun.visible, false);
                assertOutsideCode(label, [0], 0);
                pressKey(editor.surface, key, modifier);
                assertEqual(control.value, '# `abc`');
                assertRunEnded(label);
                assertOutsideCode(`${label} cleared`, [0], 0);
                assertCodeText(`${label} cleared`, 'abc');
                typeCharacters(editor, '**P**');
                assertEqual(control.value, '# **P**`abc`');
                assertRunEnded(`${label} markdown`);
                assertOutsideCode(`${label} markdown`, [0], 1);
                assertEqual(editor.surface.querySelector('strong')?.textContent, 'P');
                assertCodeText(`${label} markdown`, 'abc');
            }
        }

        for (const block of blocks) {
            for (const [kind, payload] of [['Space', ' '], ['Enter', '\n']]) {
                for (const key of ['Backspace', 'Delete']) {
                    const label = `${block.label} trimmed ${kind} Ctrl ${key}`;
                    escapeAt(block.source, () => {
                        placeCaretAtOffset(editor.surface, 'abc', 0);
                    });
                    typePayload(payload);
                    assertEqual(control.value, block.source);
                    assertTrue(editor.getState().literalInlineRun !== null);
                    assertEqual(editor.getState().literalInlineRun.visible, false);
                    assertOutsideCode(label, block.path, 0);
                    pressKey(editor.surface, key, {ctrlKey: true});
                    assertEqual(control.value, block.source);
                    assertRunEnded(label);
                    assertOutsideCode(`${label} cleared`, block.path, 0);
                    assertCodeText(`${label} cleared`, 'abc');
                    typeCharacters(editor, '**P**');
                    assertEqual(control.value, block.expectedP);
                    assertRunEnded(`${label} markdown`);
                    assertOutsideCode(`${label} markdown`, block.path, 1);
                    assertEqual(editor.surface.querySelector('strong')?.textContent, 'P');
                    assertCodeText(`${label} markdown`, 'abc');
                }
            }
        }

        for (const [modifierLabel, modifier] of modifiers.slice(1)) {
            for (const label of ['heading', 'list', 'quote-list', 'wrapper heading']) {
                const block = blocks.find((entry) => entry.label === label);
                for (const key of ['Backspace', 'Delete']) {
                    const textLabel = `${block.label} trimmed Space ${modifierLabel} ${key}`;
                    escapeAt(block.source, () => {
                        placeCaretAtOffset(editor.surface, 'abc', 0);
                    });
                    typePayload(' ');
                    assertEqual(control.value, block.source);
                    assertTrue(editor.getState().literalInlineRun !== null);
                    assertEqual(editor.getState().literalInlineRun.visible, false);
                    assertOutsideCode(textLabel, block.path, 0);
                    pressKey(editor.surface, key, modifier);
                    assertEqual(control.value, block.source);
                    assertRunEnded(textLabel);
                    assertOutsideCode(`${textLabel} cleared`, block.path, 0);
                    typeCharacters(editor, '**P**');
                    assertEqual(control.value, block.expectedP);
                    assertRunEnded(`${textLabel} markdown`);
                    assertOutsideCode(`${textLabel} markdown`, block.path, 1);
                    assertCodeText(`${textLabel} markdown`, 'abc');
                }
            }
        }

        for (const label of ['heading', 'list', 'quote-list', 'wrapper heading']) {
            const block = blocks.find((entry) => entry.label === label);
            for (const key of ['Backspace', 'Delete']) {
                const textLabel = `${block.label} selection Space Ctrl ${key}`;
                escapeAt(block.source, () => {
                    selectTextOffsets(editor.surface, 'abc', 0, 1);
                });
                typePayload(' ');
                const rest = block.source.replace('`abc`', '`bc`');
                assertEqual(control.value, rest);
                assertTrue(editor.getState().literalInlineRun !== null);
                assertEqual(editor.getState().literalInlineRun.visible, false);
                assertOutsideCode(textLabel, block.path, 0);
                pressKey(editor.surface, key, {ctrlKey: true});
                assertEqual(control.value, rest);
                assertRunEnded(textLabel);
                assertOutsideCode(`${textLabel} cleared`, block.path, 0);
                typeCharacters(editor, '**P**');
                const expected = block.label === 'wrapper heading'
                    ? '# **P****`bc`**'
                    : block.source.replace('`abc`', '**P**`bc`');
                assertEqual(control.value, expected);
                assertRunEnded(`${textLabel} markdown`);
                assertOutsideCode(`${textLabel} markdown`, block.path, 1);
                assertCodeText(`${textLabel} markdown`, 'bc');
            }
        }

        for (const block of blocks) {
            const mid = block.source.replace('`abc`', 'P`abc`');
            escapeAt(block.source, () => {
                placeCaretAtOffset(editor.surface, 'abc', 0);
            });
            typePayload('P');
            assertEqual(control.value, mid);
            assertTrue(editor.getState().literalInlineRun !== null);
            assertEqual(editor.getState().literalInlineRun.visible, true);
            assertOutsideCode(`${block.label} leading P`, block.path, 1);
            pressKey(editor.surface, 'Backspace', {ctrlKey: true});
            assertEqual(control.value, block.source);
            assertRunEnded(`${block.label} leading P Backspace`);
            assertOutsideCode(`${block.label} leading P Backspace`, block.path, 0);
            assertCodeText(`${block.label} leading P Backspace`, 'abc');
            typeCharacters(editor, '**B**');
            assertEqual(control.value, block.expectedP.replace('P', 'B'));
            assertRunEnded(`${block.label} leading P Backspace markdown`);
            assertOutsideCode(`${block.label} leading P Backspace markdown`, block.path, 1);
            assertEqual(editor.surface.querySelector('strong')?.textContent, 'B');
            assertCodeText(`${block.label} leading P Backspace markdown`, 'abc');

            escapeAt(block.source, () => {
                placeCaretAtOffset(editor.surface, 'abc', 0);
            });
            typePayload('P');
            pressKey(editor.surface, 'Delete', {ctrlKey: true});
            assertEqual(control.value, block.leadingForward);
            assertRunEnded(`${block.label} leading P Delete`);
            assertOutsideCode(`${block.label} leading P Delete`, block.path, 1);
            assertCodeText(`${block.label} leading P Delete`, null);
            typeCharacters(editor, '**B**');
            assertEqual(control.value, block.leadingForwardTyped);
            assertRunEnded(`${block.label} leading P Delete markdown`);
        }

        for (const block of blocks) {
            const mid = block.source.replace('`abc`', '`abc`Z');
            escapeAt(block.source, () => {
                placeCaretAtOffset(editor.surface, 'abc', 3);
            });
            typePayload('Z');
            assertEqual(control.value, mid);
            assertTrue(editor.getState().literalInlineRun !== null);
            assertEqual(editor.getState().literalInlineRun.visible, true);
            assertOutsideCode(`${block.label} trailing Z`, block.path, 4);
            pressKey(editor.surface, 'Delete', {ctrlKey: true});
            assertEqual(control.value, mid);
            assertRunEnded(`${block.label} trailing Z Delete`);
            assertOutsideCode(`${block.label} trailing Z Delete`, block.path, 4);
            assertCodeText(`${block.label} trailing Z Delete`, 'abc');
            if (block.label !== 'wrapper heading') {
                typeCharacters(editor, '**B**');
                assertEqual(control.value, `${mid}**B**`);
                assertRunEnded(`${block.label} trailing Z Delete markdown`);
                assertEqual(editor.surface.querySelector('strong')?.textContent, 'B');
            }

            escapeAt(block.source, () => {
                placeCaretAtOffset(editor.surface, 'abc', 3);
            });
            typePayload('Z');
            pressKey(editor.surface, 'Backspace', {ctrlKey: true});
            assertEqual(control.value, block.emptyMarker);
            assertRunEnded(`${block.label} trailing Z Backspace`);
            assertOutsideCode(`${block.label} trailing Z Backspace`, block.path, 0);
            assertCodeText(`${block.label} trailing Z Backspace`, null);
        }

        {
            const link = '[x y `abc`](https://e.com)';
            escapeAt(link, () => {
                placeCaretAtOffset(editor.surface, 'abc', 3);
            });
            typePayload('Z');
            assertEqual(control.value, '[x y `abc`Z](https://e.com)');
            assertOutsideCode('link container trailing Z', [0], 8);
            pressKey(editor.surface, 'Delete', {ctrlKey: true});
            assertEqual(control.value, '[x y `abc`Z](https://e.com)');
            assertRunEnded('link container trailing Z Delete');
            assertOutsideCode('link container trailing Z Delete', [0], 8);
            assertCodeText('link container trailing Z Delete', 'abc');
            typeCharacters(editor, '**B**');
            assertEqual(control.value, '[x y `abc`Z**B**](https://e.com)');
            assertRunEnded('link container trailing Z Delete markdown');
            assertEqual(editor.surface.querySelector('strong')?.textContent, 'B');
            assertEqual(editor.surface.querySelector('a.wysiwyg-link')?.textContent, 'x y abcZB');

            escapeAt(link, () => {
                placeCaretAtOffset(editor.surface, 'abc', 3);
            });
            typePayload('Z');
            pressKey(editor.surface, 'Backspace', {ctrlKey: true});
            assertEqual(control.value, '[x y ](https://e.com)');
            assertRunEnded('link container trailing Z Backspace');
            assertOutsideCode('link container trailing Z Backspace', [0], 4);
            assertCodeText('link container trailing Z Backspace', null);
            typeCharacters(editor, '**B**');
            assertEqual(control.value, '[x y **B**](https://e.com)');
            assertRunEnded('link container trailing Z Backspace markdown');
            assertEqual(editor.surface.querySelector('strong')?.textContent, 'B');
            assertEqual(editor.surface.querySelector('a.wysiwyg-link')?.textContent, 'x y B');
        }
    } finally {
        editor.destroy();
    }
}

function assertEscapeSuppressedInlineCode(editor) {
    assertTrue(editor.getState().suppressedInline.includes('inline-code'));
}

export function testEscapeSuppressedTypingAtCodeBoundaryInsideLinkPreservesLink(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '[x `ab` y](https://e.com)');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    try {
        placeCaretAtOffset(editor.surface, 'ab', 0);
        assertEqual(editor.getState().selection.anchor.offset, 2);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        pressKey(editor.surface, 'Escape');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'false');
        assertTrue(editor.getState().suppressedInline.includes('inline-code'));
        assertTrue(editor.getState().suppressedInline.includes('link'));
        typeCharacters(editor, 'X');
        assertEqual(control.value, '[x X`ab` y](https://e.com)');
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
        assertEqual(editor.surface.querySelector('a')?.textContent, 'x Xab y');
        assertEqual(editor.surface.querySelector('code.wysiwyg-inline-code')?.textContent, 'ab');
    } finally {
        editor.destroy();
    }
}

export function testInlineCodeSelectionDeletionCutAndPasteAffinity(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '`ab`');
    const inlineCodeButton = editor.element.querySelector('[data-wysiwyg-command="inline-code"]');
    const assertCaretInCode = (label, text) => {
        const range = window.getSelection().getRangeAt(0);
        const container = range.startContainer;
        const element = container.nodeType === Node.TEXT_NODE ? container.parentElement : container;
        assertTrue(range.collapsed, `${label} selection must be collapsed`);
        assertEqual(
            element?.closest('code.wysiwyg-inline-code')?.textContent,
            text,
            `${label} DOM caret must stay inside inline code`,
        );
    };
    try {
        selectTextOffsets(editor.surface, 'ab', 0, 1);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '`b`');
        assertEqual(editor.getState().selection.anchor.offset, 0);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        assertCaretInCode('backspace selection at code start', 'b');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`Xb`');

        editor.setValue('`ab`');
        selectTextOffsets(editor.surface, 'ab', 0, 1);
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, '`b`');
        assertEqual(editor.getState().selection.anchor.offset, 0);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        assertCaretInCode('delete selection at code start', 'b');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`Xb`');

        editor.setValue('`ab`');
        selectTextOffsets(editor.surface, 'ab', 1, 2);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '`a`');
        assertEqual(editor.getState().selection.anchor.offset, 1);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        assertCaretInCode('backspace selection at code end', 'a');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`aX`');

        editor.setValue('`ab`');
        selectTextOffsets(editor.surface, 'ab', 1, 2);
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, '`a`');
        assertEqual(editor.getState().selection.anchor.offset, 1);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        assertCaretInCode('delete selection at code end', 'a');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`aX`');

        for (const modifier of ['ctrlKey', 'metaKey', 'altKey']) {
            for (const key of ['Backspace', 'Delete']) {
                editor.setValue('`ab`');
                selectTextOffsets(editor.surface, 'ab', 0, 1);
                pressKey(editor.surface, key, {[modifier]: true});
                assertEqual(control.value, '`b`', `${modifier} ${key} selection`);
                assertEqual(editor.getState().selection.anchor.offset, 0);
                assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
                assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
                assertCaretInCode(`${modifier} ${key} selection`, 'b');
                typeCharacters(editor, 'X');
                assertEqual(control.value, '`Xb`');
            }
        }

        editor.setValue('[x `ab` y](https://e.com)');
        selectTextOffsets(editor.surface, 'ab', 0, 1);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '[x `b` y](https://e.com)');
        assertEqual(editor.getState().selection.anchor.offset, 2);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        assertCaretInCode('nested link code selection', 'b');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '[x `Xb` y](https://e.com)');
        assertEqual(editor.surface.querySelectorAll('a').length, 1);

        editor.setValue('[x `ab` y](https://e.com)');
        selectTextOffsets(editor.surface, 'ab', 1, 2);
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, '[x `a` y](https://e.com)');
        assertEqual(editor.getState().selection.anchor.offset, 3);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        typeCharacters(editor, 'X');
        assertEqual(control.value, '[x `aX` y](https://e.com)');

        editor.setValue('**[x `ab` y](https://e.com)**');
        selectTextOffsets(editor.surface, 'ab', 0, 1);
        pressKey(editor.surface, 'Backspace');
        assertEqual(control.value, '**[x `b` y](https://e.com)**');
        assertEqual(editor.getState().selection.anchor.offset, 2);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(editor.surface.querySelectorAll('strong').length, 1);
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
        assertCaretInCode('wrapper nested link code selection', 'b');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '**[x `Xb` y](https://e.com)**');

        editor.setValue('**`ab`**');
        selectTextOffsets(editor.surface, 'ab', 1, 2);
        pressKey(editor.surface, 'Delete');
        assertEqual(control.value, '**`a`**');
        assertEqual(editor.getState().selection.anchor.offset, 1);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(editor.surface.querySelectorAll('strong').length, 1);
        assertCaretInCode('wrapper code end selection', 'a');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '**`aX`**');

        editor.setValue('`ab`');
        selectTextOffsets(editor.surface, 'ab', 0, 1);
        const cutData = cutWithEvent(editor);
        assertEqual(cutData['text/plain'], '`a`');
        assertEqual(control.value, '`b`');
        assertEqual(editor.getState().selection.anchor.offset, 0);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        assertCaretInCode('cut selection at code start', 'b');
        typeCharacters(editor, 'X');
        assertEqual(control.value, '`Xb`');

        editor.setValue('`abc`');
        selectTextOffsets(editor.surface, 'abc', 0, 1);
        pasteIntoEditor(editor, 'X');
        assertEqual(control.value, '`Xbc`');
        assertEqual(editor.getState().selection.anchor.offset, 1);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        assertCaretInCode('paste replacement at code start', 'Xbc');
        typeCharacters(editor, 'Y');
        assertEqual(control.value, '`XYbc`');

        editor.setValue('`abc`');
        selectTextOffsets(editor.surface, 'abc', 2, 3);
        pasteIntoEditor(editor, 'X');
        assertEqual(control.value, '`abX`');
        assertEqual(editor.getState().selection.anchor.offset, 3);
        assertEqual(editor.getState().selection.anchor.affinity, 'inside-code');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        assertCaretInCode('paste replacement at code end', 'abX');
        typeCharacters(editor, 'Y');
        assertEqual(control.value, '`abXY`');

        editor.setValue('[x `abc` y](https://e.com)');
        selectTextOffsets(editor.surface, 'abc', 0, 1);
        pasteIntoEditor(editor, 'X');
        assertEqual(control.value, '[x `Xbc` y](https://e.com)');
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(editor.surface.querySelector('a')?.getAttribute('href'), 'https://e.com');
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        typeCharacters(editor, 'Y');
        assertEqual(control.value, '[x `XYbc` y](https://e.com)');

        editor.setValue('**[x `abc` y](https://e.com)**');
        selectTextOffsets(editor.surface, 'abc', 0, 1);
        pasteIntoEditor(editor, 'X');
        assertEqual(control.value, '**[x `Xbc` y](https://e.com)**');
        assertEqual(editor.surface.querySelectorAll('strong').length, 1);
        assertEqual(editor.surface.querySelectorAll('a').length, 1);
        assertEqual(inlineCodeButton.getAttribute('aria-pressed'), 'true');
        typeCharacters(editor, 'Y');
        assertEqual(control.value, '**[x `XYbc` y](https://e.com)**');
    } finally {
        editor.destroy();
    }
}

export function testEnterMovesCaretToNewEmptyParagraph(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const selectionInfo = () => {
        const state = editor.getState().selection;
        const range = window.getSelection().getRangeAt(0);
        return {
            path: state.anchor.path,
            offset: state.anchor.offset,
            range,
            collapsed: range.collapsed,
        };
    };
    try {
        placeCaretInBlock(editor.surface.querySelector('p'));
        pressKey(editor.surface, 'Enter');
        assertEqual(control.value, '\n\n');
        assertEqual(editor.surface.querySelectorAll('p').length, 2);
        let info = selectionInfo();
        assertEqual(info.path.join(','), '1', 'Enter in an empty paragraph must select the new block');
        assertEqual(info.offset, 0);
        assertTrue(info.range.startContainer === editor.surface.querySelectorAll('p')[1]
            || editor.surface.querySelectorAll('p')[1].contains(info.range.startContainer),
            'DOM caret must move to the newly created empty paragraph');
        assertTrue(info.collapsed);
        typeCharacters(editor, 'next');
        assertEqual(control.value, '\n\nnext',
            'typing immediately after Enter must land on the new line');
        assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'),
            '|next');

        editor.setValue('');
        placeCaretInBlock(editor.surface.querySelector('p'));
        typeCharacters(editor, 'first');
        pressKey(editor.surface, 'Enter');
        typeCharacters(editor, 'second');
        assertEqual(control.value, 'first\n\nsecond');
        pressKey(editor.surface, 'Enter');
        pressKey(editor.surface, 'Enter');
        assertEqual(control.value, 'first\n\nsecond\n\n\n\n');
        assertEqual(editor.surface.querySelectorAll('p').length, 4);
        info = selectionInfo();
        assertEqual(info.path.join(','), '3',
            'repeated Enter on empty paragraphs must move the caret to the newest block');
        typeCharacters(editor, 'third');
        assertEqual(control.value, 'first\n\nsecond\n\n\n\nthird',
            'typing after repeated Enter must land on the last created line');
        assertEqual([...editor.surface.querySelectorAll('p')].map((p) => p.textContent).join('|'),
            'first|second||third');

        editor.setValue('> quote');
        placeCaretInText(editor.surface, 'quote', 'end');
        pressKey(editor.surface, 'Enter');
        typeCharacters(editor, 'next');
        assertEqual(control.value, '> quote\n>\n> next');
        assertEqual([...editor.surface.querySelectorAll('blockquote p')].map((p) => p.textContent)
            .join('|'), 'quote|next');

        editor.setValue('> quote');
        placeCaretInText(editor.surface, 'quote', 'end');
        pressKey(editor.surface, 'Enter');
        pressKey(editor.surface, 'Enter');
        typeCharacters(editor, 'next');
        assertEqual(control.value, '> quote\n>\n>\n>\n> next',
            'repeated Enter inside a quote must move the caret to the newest quote paragraph');
        assertEqual([...editor.surface.querySelectorAll('blockquote p')].map((p) => p.textContent)
            .join('|'), 'quote||next');

        editor.setValue('- one');
        placeCaretInText(editor.surface, 'one', 'end');
        pressKey(editor.surface, 'Enter');
        typeCharacters(editor, 'two');
        assertEqual(control.value, '- one\n- two');
        assertEqual([...editor.surface.querySelectorAll('li')].map((li) => li.textContent).join('|'),
            'one|two');
        assertEqual(editor.getState().selection.anchor.path.join(','), '0,items,1');
    } finally {
        editor.destroy();
    }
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
        assertEqual(editor.surface.textContent, `${visible} text`);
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
    assertEqual(editor.surface.textContent, 'bold text');

    editor.setValue('hello world');
    placeCaretInText(editor.surface, 'world', 'start');
    typeCharacters(editor, '**big**');
    const boundaryRange = window.getSelection().getRangeAt(0);
    assertTrue(boundaryRange.collapsed && boundaryRange.getClientRects().length > 0,
        'closing live markdown before existing text must leave a visible caret');
    assertEqual(control.value, 'hello **big**world');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'big');
    typeCharacters(editor, 'tail');
    assertEqual(control.value, 'hello **big**tailworld',
        'typing after closing live markdown before existing text must stay outside the format');
    assertEqual(editor.surface.querySelector('strong')?.textContent, 'big');
    assertEqual(editor.surface.textContent, 'hello bigtailworld');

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
        assertTrue(existingBoundary.collapsed && existingBoundary.getClientRects().length > 0,
            `closing live markdown before existing ${remainingSelector} must leave a visible caret`);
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
    assertTrue(emptyRange.collapsed && editor.surface.contains(emptyRange.startContainer),
        'deleting full list items must leave the caret in the empty list item');
    assertEqual(editor.getState().selection.anchor.path.join(','), '0,items,0');
    assertEqual(editor.getState().selection.anchor.offset, 0);
    typeCharacters(editor, 'X');
    assertEqual(control.value, '- X');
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

export function testPendingBreakLayoutCaretAndHardBreakRoundTripReviewParity(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const lineHeight = () => {
        const block = editor.surface.querySelector('p, li') ?? editor.surface;
        return Number.parseFloat(getComputedStyle(block).lineHeight);
    };
    const caretInfo = () => {
        const range = window.getSelection().getRangeAt(0);
        const rects = range.getClientRects();
        return {collapsed: range.collapsed, count: rects.length, top: rects[0]?.top ?? null};
    };
    const assertRenderedParity = (label) => {
        const raw = control.value;
        const liveHtml = editor.surface.innerHTML;
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(raw);
        assertEqual(editor.surface.innerHTML, liveHtml,
            `${label} live DOM must match reparsed state DOM`);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} live height must match reparsed state height`);
    };

    try {
        editor.setValue('');
        const emptyParagraph = editor.surface.querySelector('p');
        const baselineHeight = editor.surface.getBoundingClientRect().height;
        placeCaretInBlock(emptyParagraph);
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertEqual(control.value, '');
        assertEqual(editor.getState().pendingBreak.count, 1);
        assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 1,
            'empty paragraph pending Shift+Enter must render exactly one placeholder');
        assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-pending-break]').length, 1);
        const pendingParagraph = editor.surface.querySelector('p');
        const pendingParagraphHeight = pendingParagraph.getBoundingClientRect().height;
        assertTrue(Math.abs(pendingParagraphHeight - lineHeight() * 2) <= 2,
            'empty paragraph pending Shift+Enter must render exactly two lines');
        assertTrue(editor.surface.getBoundingClientRect().height > baselineHeight + 10);
        const emptyCaret = caretInfo();
        assertTrue(emptyCaret.collapsed && emptyCaret.count > 0,
            'empty paragraph pending Shift+Enter must leave a visible caret');
        assertTrue(emptyCaret.top > pendingParagraph.getBoundingClientRect().top + lineHeight() * 0.5,
            'empty paragraph pending Shift+Enter caret must sit on the pending line');
        const pendingEmptyHeight = editor.surface.getBoundingClientRect().height;
        typeCharacters(editor, 'X');
        assertEqual(control.value, '\\\nX');
        assertEqual(editor.serialize(), '\\\nX');
        assertTrue(Math.abs(editor.surface.getBoundingClientRect().height - pendingEmptyHeight) <= 1,
            'empty pending line must keep height parity after typing');
        assertRenderedParity('empty pending hard break');

        for (const [raw, needle, expected, label] of [
            ['a', 'a', 'a\nX', 'paragraph'],
            ['> quote', 'quote', '> quote\n> X', 'quote'],
            ['- one', 'one', '- one\n  X', 'list item'],
        ]) {
            editor.setValue(raw);
            placeCaretInText(editor.surface, needle, 'end');
            const lineOneTop = caretInfo().top;
            pressKey(editor.surface, 'Enter', {shiftKey: true});
            assertEqual(control.value, raw, `${label} pending Shift+Enter must keep raw text`);
            assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 1,
                `${label} pending Shift+Enter must render one placeholder`);
            assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-pending-break]').length, 1);
            const pendingCaret = caretInfo();
            assertTrue(pendingCaret.collapsed && pendingCaret.count > 0,
                `${label} pending Shift+Enter must keep a visible caret`);
            assertTrue(pendingCaret.top > lineOneTop + lineHeight() * 0.5,
                `${label} pending Shift+Enter caret must move to the new line immediately`);
            const pendingHeight = editor.surface.getBoundingClientRect().height;
            typeCharacters(editor, 'X');
            assertEqual(control.value, expected);
            assertTrue(Math.abs(editor.surface.getBoundingClientRect().height - pendingHeight) <= 1,
                `${label} pending line must keep height parity after typing`);
            assertRenderedParity(`${label} trailing pending break`);
        }

        editor.setValue('- parent\n  - child');
        placeCaretInText(editor.surface, 'parent', 'end');
        const parentLineTop = caretInfo().top;
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertEqual(control.value, '- parent\n  - child');
        assertEqual(editor.getState().pendingBreak.path.join(','), '0,items,0');
        const parentItem = editor.surface.querySelector('ul > li');
        const childElements = [...parentItem.children];
        const pendingIndex = childElements.findIndex((child) => (
            child.matches('br[data-wysiwyg-pending-break]')
        ));
        const placeholderIndex = childElements.findIndex((child) => (
            child.matches('br[data-wysiwyg-placeholder]')
        ));
        const nestedListIndex = childElements.findIndex((child) => (
            child.matches('ul, ol')
        ));
        assertTrue(pendingIndex >= 0 && placeholderIndex >= 0 && nestedListIndex >= 0,
            'nested list pending artifacts must be rendered');
        assertTrue(pendingIndex < nestedListIndex && placeholderIndex < nestedListIndex,
            'nested list pending break and placeholder must render before the child list');
        assertEqual(parentItem.querySelectorAll('br[data-wysiwyg-placeholder]').length, 1);
        const nestedCaret = caretInfo();
        assertTrue(nestedCaret.collapsed && nestedCaret.count > 0,
            'nested list pending Shift+Enter must leave a visible caret');
        assertTrue(nestedCaret.top > parentLineTop + lineHeight() * 0.5,
            'nested list pending Shift+Enter caret must move below the parent line');
        const nestedPendingHeight = editor.surface.getBoundingClientRect().height;
        typeCharacters(editor, 'X');
        assertEqual(control.value, '- parent\n  X\n  - child');
        assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-pending-break], br[data-wysiwyg-placeholder]').length, 0);
        assertEqual(editor.surface.querySelector('li > ul li')?.textContent, 'child');
        assertTrue(Math.abs(editor.surface.getBoundingClientRect().height - nestedPendingHeight) <= 1,
            'nested list pending line must keep height parity after typing');
        assertRenderedParity('nested list trailing pending break');

        for (const mode of ['type', 'paste']) {
            editor.setValue('hi');
            placeCaretInText(editor.surface, 'hi', 'start');
            const firstLineTop = caretInfo().top;
            pressKey(editor.surface, 'Enter', {shiftKey: true});
            assertEqual(control.value, 'hi');
            assertEqual(editor.getState().pendingBreak.side, 'leading');
            const leadingCaret = caretInfo();
            assertTrue(leadingCaret.collapsed && leadingCaret.count > 0,
                `leading pending ${mode} must leave a visible caret`);
            assertTrue(leadingCaret.top > firstLineTop + lineHeight() * 0.5,
                `leading pending ${mode} caret must move to the new line`);
            const leadingPendingHeight = editor.surface.getBoundingClientRect().height;
            if (mode === 'type') {
                typeCharacters(editor, 'X');
            } else {
                pasteIntoEditor(editor, 'X');
            }
            assertEqual(control.value, '\\\nXhi');
            assertEqual(editor.serialize(), '\\\nXhi');
            const typedCaret = caretInfo();
            assertTrue(typedCaret.collapsed && typedCaret.count > 0);
            assertTrue(typedCaret.top > firstLineTop + lineHeight() * 0.5,
                `leading pending ${mode} must insert on the second line before existing text`);
            assertTrue(Math.abs(editor.surface.getBoundingClientRect().height - leadingPendingHeight) <= 1,
                `leading pending ${mode} must keep height parity after insertion`);
            assertTrue(editor.surface.innerHTML.includes('<br data-wysiwyg-break="hard">Xhi'));
            assertRenderedParity(`leading pending ${mode}`);
        }
    } finally {
        editor.destroy();
    }
}

export function testModifiedWordDeletionAcrossRootListQuoteBlocks(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    try {
        editor.setValue('hello world\n\nafter');
        placeCaretInText(editor.surface, 'after', 'start');
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertEqual(control.value, 'hello \n\nafter');
        assertEqual(editor.surface.querySelectorAll('p').length, 2);
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertEqual(control.value, 'after');
        assertEqual(editor.surface.querySelectorAll('p').length, 1);

        editor.setValue('before words\n\nafter more');
        placeCaretInText(editor.surface, 'before words', 'end');
        pressKey(editor.surface, 'Delete', {ctrlKey: true});
        assertEqual(control.value, 'before words\n\n more');
        assertEqual(editor.surface.querySelectorAll('p').length, 2);
        pressKey(editor.surface, 'Delete', {ctrlKey: true});
        assertEqual(control.value, 'before words');
        assertEqual(editor.surface.querySelectorAll('p').length, 1);

        editor.setValue('- hello world\n- two');
        placeCaretInText(editor.surface, 'two', 'start');
        pressKey(editor.surface, 'Backspace', {metaKey: true});
        assertEqual(control.value, '- hello \n- two');
        assertEqual(editor.surface.querySelectorAll('li').length, 2);
        pressKey(editor.surface, 'Backspace', {metaKey: true});
        assertEqual(control.value, '- two');
        assertEqual(editor.surface.querySelectorAll('li').length, 1);

        editor.setValue('- hello\n- world wide');
        placeCaretInText(editor.surface, 'hello', 'end');
        pressKey(editor.surface, 'Delete', {altKey: true});
        assertEqual(control.value, '- hello\n- wide');
        assertEqual(editor.surface.querySelectorAll('li').length, 2);
        pressKey(editor.surface, 'Delete', {altKey: true});
        assertEqual(control.value, '- hello');
        assertEqual(editor.surface.querySelectorAll('li').length, 1);

        editor.setValue('> hello world\n>\n> after');
        placeCaretInText(editor.surface, 'after', 'start');
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertEqual(control.value, '> hello \n>\n> after');
        assertEqual(editor.surface.querySelectorAll('blockquote p').length, 2);
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertEqual(control.value, '> after');
        assertEqual(editor.surface.querySelectorAll('blockquote p').length, 1);

        editor.setValue('> before words\n>\n> after more');
        placeCaretInText(editor.surface, 'before words', 'end');
        pressKey(editor.surface, 'Delete', {ctrlKey: true});
        assertEqual(control.value, '> before words\n>\n>  more');
        assertEqual(editor.surface.querySelectorAll('blockquote p').length, 2);
        pressKey(editor.surface, 'Delete', {ctrlKey: true});
        assertEqual(control.value, '> before words');
        assertEqual(editor.surface.querySelectorAll('blockquote p').length, 1);
    } finally {
        editor.destroy();
    }
}

export function testPendingShiftEnterCancellationAndModifiedDeleteParity(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertClean = (label, expected = 'hi') => {
        assertEqual(editor.getState().pendingBreak, null, `${label} must clear pending break state`);
        assertEqual(editor.surface.querySelectorAll('[data-wysiwyg-pending-break], [data-wysiwyg-caret-anchor], [data-wysiwyg-placeholder]').length, 0,
            `${label} must remove pending DOM artifacts`);
        assertEqual(editor.surface.innerHTML, `<p class="wysiwyg-paragraph">${expected}</p>`,
            `${label} must reconcile the DOM to the model projection`);
        assertEqual(control.value, expected, `${label} must keep the raw value`);
    };
    const freshPending = (position = 'end') => {
        editor.setValue('hi');
        placeCaretInText(editor.surface, 'hi', position);
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertTrue(editor.getState().pendingBreak !== null);
        assertTrue(editor.surface.querySelector('br[data-wysiwyg-pending-break]') !== null);
    };
    const trailingArtifacts = () => ({
        pending: editor.surface.querySelectorAll('br[data-wysiwyg-pending-break]').length,
        anchors: editor.surface.querySelectorAll('[data-wysiwyg-caret-anchor]').length,
        placeholders: editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length,
    });

    try {
        freshPending();
        pressKey(editor.surface, 'Escape');
        assertClean('Escape after pending Shift+Enter');

        freshPending();
        placeCaretInText(editor.surface, 'hi', 'start');
        assertClean('selectionchange after pending Shift+Enter');
        assertEqual(editor.getSelection().anchor.offset, 0);
        assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);

        freshPending();
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        document.dispatchEvent(new Event('selectionchange'));
        assertClean('setSelection after pending Shift+Enter');
        assertEqual(editor.getSelection().anchor.offset, 0);
        assertTrue(window.getSelection().getRangeAt(0).getClientRects().length > 0);

        freshPending();
        pressKey(editor.surface, 'b', {ctrlKey: true});
        assertClean('Ctrl+B after pending Shift+Enter');
        assertEqual(editor.getState().pendingInline.includes('bold'), true);

        freshPending();
        clickCommand(editor, 'bold');
        assertClean('toolbar toggle after pending Shift+Enter');
        assertEqual(editor.getState().pendingInline.includes('bold'), true);

        freshPending();
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertClean('Ctrl+Backspace consuming trailing pending break');
        assertEqual(editor.getSelection().anchor.offset, 2);

        freshPending();
        pressKey(editor.surface, 'Delete', {ctrlKey: true});
        assertClean('Ctrl+Delete consuming trailing pending break');
        assertEqual(editor.getSelection().anchor.offset, 2);

        freshPending();
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertEqual(editor.getState().pendingBreak.count, 2);
        assertEqual(trailingArtifacts().pending, 2);
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertEqual(control.value, 'hi');
        assertEqual(editor.getState().pendingBreak.count, 1);
        assertEqual(trailingArtifacts().pending, 1);
        assertEqual(trailingArtifacts().anchors, 1);
        assertEqual(trailingArtifacts().placeholders, 1);
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertClean('second Ctrl+Backspace consuming repeated pending breaks');
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertEqual(control.value, '', 'word deletion after pending breaks are exhausted must delete text');
        assertEqual(editor.getState().pendingBreak, null);

        freshPending('start');
        assertEqual(editor.surface.querySelectorAll('br[data-wysiwyg-placeholder]').length, 0);
        assertEqual(editor.surface.querySelectorAll('[data-wysiwyg-caret-anchor]').length, 0);
        pressKey(editor.surface, 'Delete', {ctrlKey: true});
        assertClean('Ctrl+Delete consuming leading pending break');
        assertEqual(editor.getSelection().anchor.offset, 0);

        freshPending('start');
        pressKey(editor.surface, 'Backspace', {ctrlKey: true});
        assertClean('Ctrl+Backspace consuming leading pending break');
        assertEqual(editor.getSelection().anchor.offset, 0);
    } finally {
        editor.destroy();
    }
}

export function testMultiBlockPasteMaterializesPendingBoundaryBreaks(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertRenderedParity = (label) => {
        const raw = control.value;
        const liveHtml = editor.surface.innerHTML;
        const liveHeight = editor.surface.getBoundingClientRect().height;
        editor.setValue(raw);
        assertEqual(editor.surface.innerHTML, liveHtml,
            `${label} live DOM must match reparsed state DOM`);
        assertTrue(Math.abs(liveHeight - editor.surface.getBoundingClientRect().height) <= 1,
            `${label} live height must match reparsed state height`);
    };

    try {
        editor.setValue('');
        editor.surface.focus();
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        assertEqual(editor.getState().pendingBreak.count, 2);
        pasteIntoEditor(editor, 'a\n\nb');
        assertEqual(control.value, '\\\n\\\na\n\nb');
        assertEqual(editor.serialize(), '\\\n\\\na\n\nb');
        assertEqual(editor.getState().pendingBreak, null);
        assertEqual(editor.surface.querySelectorAll('[data-wysiwyg-pending-break], [data-wysiwyg-caret-anchor], [data-wysiwyg-placeholder]').length, 0);
        const emptyParagraphs = [...editor.surface.querySelectorAll('p')];
        assertEqual(emptyParagraphs.length, 2);
        assertEqual(emptyParagraphs[0].querySelectorAll('br[data-wysiwyg-break="hard"]').length, 2);
        assertEqual(emptyParagraphs[0].textContent, 'a');
        assertEqual(emptyParagraphs[1].textContent, 'b');
        assertRenderedParity('empty-field multi-block paste with pending breaks');

        editor.setValue('');
        editor.surface.focus();
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        pasteIntoEditor(editor, 'X');
        assertEqual(control.value, '\\\nX');
        assertEqual(editor.getState().pendingBreak, null);
        assertEqual(editor.surface.querySelectorAll('[data-wysiwyg-pending-break], [data-wysiwyg-caret-anchor], [data-wysiwyg-placeholder]').length, 0);
        assertRenderedParity('empty-field simple paste with pending break');

        editor.setValue('hi');
        placeCaretInText(editor.surface, 'hi', 'start');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        pasteIntoEditor(editor, 'a\n\nb');
        assertEqual(control.value, '\\\na\n\nb\n\nhi');
        assertEqual(editor.serialize(), '\\\na\n\nb\n\nhi');
        assertEqual(editor.getState().pendingBreak, null);
        assertEqual(editor.surface.querySelectorAll('[data-wysiwyg-pending-break], [data-wysiwyg-caret-anchor], [data-wysiwyg-placeholder]').length, 0);
        const leadingParagraphs = [...editor.surface.querySelectorAll('p')];
        assertEqual(leadingParagraphs.length, 3);
        assertEqual(leadingParagraphs[0].querySelectorAll('br[data-wysiwyg-break="hard"]').length, 1);
        assertEqual(leadingParagraphs[0].textContent, 'a');
        assertEqual(leadingParagraphs[1].textContent, 'b');
        assertEqual(leadingParagraphs[2].textContent, 'hi');
        assertRenderedParity('leading-boundary multi-block paste with pending break');

        editor.setValue('hi');
        placeCaretInText(editor.surface, 'hi', 'start');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        pasteIntoEditor(editor, 'a\n\nb');
        assertEqual(control.value, '\\\n\\\na\n\nb\n\nhi');
        assertEqual(editor.getState().pendingBreak, null);
        assertEqual(editor.surface.querySelectorAll('[data-wysiwyg-pending-break], [data-wysiwyg-caret-anchor], [data-wysiwyg-placeholder]').length, 0);
        assertRenderedParity('repeated leading-boundary multi-block paste');

        for (const [count, expected] of [
            [1, 'hi\na\n\nb'],
            [2, 'hi\n\na\n\nb'],
            [3, 'hi\n\n\na\n\nb'],
        ]) {
            editor.setValue('hi');
            placeCaretInText(editor.surface, 'hi', 'end');
            for (let index = 0; index < count; index++) {
                pressKey(editor.surface, 'Enter', {shiftKey: true});
            }
            assertEqual(editor.getState().pendingBreak.count, count);
            pasteIntoEditor(editor, 'a\n\nb');
            assertEqual(control.value, expected, `trailing pending count ${count}`);
            assertEqual(editor.serialize(), expected);
            assertEqual(editor.getState().pendingBreak, null);
            assertEqual(editor.surface.querySelectorAll('[data-wysiwyg-pending-break], [data-wysiwyg-caret-anchor], [data-wysiwyg-placeholder]').length, 0);
            assertRenderedParity(`trailing-boundary multi-block paste count ${count}`);
        }

        editor.setValue('');
        editor.surface.focus();
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        pasteIntoEditor(editor, '\n\na');
        assertEqual(control.value, '\n\n\\\na');
        assertEqual(editor.serialize(), '\n\n\\\na');
        assertEqual(editor.getState().pendingBreak, null);
        assertRenderedParity('empty-field blank-line paste preserves pending break');

        editor.setValue('hi');
        placeCaretInText(editor.surface, 'hi', 'start');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        pasteIntoEditor(editor, '\n\na');
        assertEqual(control.value, '\n\n\\\na\n\nhi');
        assertEqual(editor.serialize(), '\n\n\\\na\n\nhi');
        assertEqual(editor.getState().pendingBreak, null);
        assertRenderedParity('leading-boundary blank-line paste preserves pending break');
    } finally {
        editor.destroy();
    }
}

export function testLeadingPendingWhitespaceAndImeReviewParity(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertRoundTrip = (label) => {
        const raw = control.value;
        assertEqual(editor.serialize(), raw, `${label} serialize matches raw`);
        const html = editor.surface.innerHTML;
        editor.setValue(raw);
        assertEqual(editor.surface.innerHTML, html, `${label} live DOM matches reparsed DOM`);
    };
    try {
        editor.setValue('hi');
        placeCaretInText(editor.surface, 'hi', 'start');
        pressKey(editor.surface, 'Enter', {shiftKey: true});
        typeCharacters(editor, ' ');
        assertEqual(control.value, '\\\n hi');
        assertEqual(editor.getState().pendingBreak, null);
        assertRoundTrip('typed space after leading pending Shift+Enter');

        for (const [label, data, expected] of [
            ['tab', '\t', '\\\n\thi'],
            ['full-width', '\u3000', '\\\n\u3000hi'],
            ['ime-space', ' ', '\\\n hi'],
        ]) {
            editor.setValue('hi');
            placeCaretInText(editor.surface, 'hi', 'start');
            pressKey(editor.surface, 'Enter', {shiftKey: true});
            if (label === 'ime-space') {
                editor.surface.dispatchEvent(new CompositionEvent('compositionstart', {bubbles: true, data: ''}));
                editor.surface.dispatchEvent(new CompositionEvent('compositionupdate', {bubbles: true, data}));
                editor.surface.dispatchEvent(new CompositionEvent('compositionend', {bubbles: true, data}));
            } else {
                insertSurfaceText(editor, data);
            }
            assertEqual(control.value, expected, `${label} must preserve pending break and whitespace`);
            assertEqual(editor.getState().pendingBreak, null);
            assertRoundTrip(`${label} leading pending whitespace`);
        }
    } finally {
        editor.destroy();
    }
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

export function testMixedContainerSelectionCleanupAndQuoteConversionReviewParity(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const assertReparseParity = (label) => {
        const raw = control.value;
        assertEqual(editor.serialize(), raw, `${label} serialize matches raw`);
        const liveHtml = editor.surface.innerHTML;
        editor.setValue(raw);
        assertEqual(editor.surface.innerHTML, liveHtml, `${label} live DOM matches reparsed DOM`);
    };
    try {
        const rootQuoteSource = 'one\n\n- two\n  - nested\n\n> quote';
        for (const [command, expected] of [
            ['bullet-list', '- one\n- two\n- nested\n- quote'],
            ['ordered-list', '1. one\n2. two\n3. nested\n4. quote'],
            ['code-block', '```\none\ntwo\nnested\nquote\n```\n\n'],
            ['blockquote', '> one\n>\n> two\n>\n> nested\n>\n> quote\n\n'],
        ]) {
            editor.setValue(rootQuoteSource);
            setModelSelection(editor, [0], 0, [2, 'children', 0], 5);
            clickCommand(editor, command);
            assertEqual(control.value, expected, `root mixed selection ${command}`);
            assertEqual((editor.surface.textContent.match(/quote/g) ?? []).length, 1);
            assertEqual(editor.surface.querySelectorAll('blockquote').length, command === 'blockquote' ? 1 : 0);
            assertReparseParity(`root mixed selection ${command}`);
        }

        editor.setValue('one\n\n- two\n  - nested\n\n> - quote');
        setModelSelection(editor, [0], 0, [2, 'children', 0, 'items', 0], 5);
        clickCommand(editor, 'bullet-list');
        assertEqual(control.value, '- one\n- two\n- nested\n- quote');
        assertEqual(editor.surface.querySelectorAll('blockquote').length, 0);
        assertReparseParity('root mixed selection ending in quote list');

        const quoteSource = '> one\n>\n> - two\n>   - nested\n>\n> quote';
        for (const [command, expected] of [
            ['bullet-list', '> - one\n> - two\n> - nested\n> - quote'],
            ['ordered-list', '> 1. one\n> 2. two\n> 3. nested\n> 4. quote'],
            ['code-block', '> ```\n> one\n> two\n> nested\n> quote\n> ```\n>\n>'],
        ]) {
            editor.setValue(quoteSource);
            setModelSelection(editor, [0, 'children', 0], 0, [0, 'children', 2], 5);
            clickCommand(editor, command);
            assertEqual(control.value, expected, `quote mixed selection ${command}`);
            assertEqual(editor.surface.querySelectorAll('blockquote').length, 1);
            assertEqual((editor.surface.textContent.match(/quote/g) ?? []).length, 1);
            assertReparseParity(`quote mixed selection ${command}`);
        }

        editor.setValue('one\n\n- two');
        setModelSelection(editor, [0], 0, [1, 'items', 0], 3);
        clickCommand(editor, 'ordered-list');
        assertEqual(control.value, '1. one\n2. two');
        assertEqual([...editor.surface.querySelectorAll('ol.wysiwyg-list > li')].map((li) => li.textContent).join('|'), 'one|two');
        assertReparseParity('root paragraph-list ordered conversion');

        for (const [command, expected, selector, content] of [
            ['ordered-list', '> 1. one\n> 2. two', 'blockquote ol.wysiwyg-list > li', 'one|two'],
            ['bullet-list', '> - one\n> - two', 'blockquote ul.wysiwyg-list > li', 'one|two'],
            ['code-block', '> ```\n> one\n> two\n> ```\n>\n>', 'blockquote pre code', 'one\ntwo'],
        ]) {
            editor.setValue('> one\n>\n> - two');
            setModelSelection(editor, [0, 'children', 0], 0, [0, 'children', 1, 'items', 0], 3);
            clickCommand(editor, command);
            assertEqual(control.value, expected, `quote paragraph-list ${command}`);
            const elements = [...editor.surface.querySelectorAll(selector)];
            const renderedContent = command === 'code-block'
                ? elements[0]?.textContent
                : elements.map((element) => element.textContent).join('|');
            assertEqual(renderedContent, content);
            assertReparseParity(`quote paragraph-list ${command}`);
        }

        for (const [command, expected, selector, content] of [
            ['ordered-list', '> 1. one\n> 2. two\n>\n> - \n>   - nested', 'blockquote ol.wysiwyg-list > li', 'one|two'],
            ['bullet-list', '> - one\n> - two\n>\n> - \n>   - nested', 'blockquote > ul.wysiwyg-list > li', 'one|two|nested'],
            ['code-block', '> ```\n> one\n> two\n> ```\n>\n> - \n>   - nested', 'blockquote pre code', 'one\ntwo'],
        ]) {
            editor.setValue('> one\n>\n> - two\n>   - nested');
            setModelSelection(editor, [0, 'children', 0], 0, [0, 'children', 1, 'items', 0], 3);
            clickCommand(editor, command);
            assertEqual(control.value, expected, `nested quote paragraph-list ${command}`);
            const elements = [...editor.surface.querySelectorAll(selector)];
            const renderedContent = command === 'code-block'
                ? elements[0]?.textContent
                : elements.map((element) => element.textContent).join('|');
            assertEqual(renderedContent, content);
            assertEqual(editor.surface.querySelector('blockquote ul ul li')?.textContent, 'nested');
            assertReparseParity(`nested quote paragraph-list ${command}`);
        }

        editor.setValue('> > one\n> >\n> > - two');
        setModelSelection(
            editor,
            [0, 'children', 0, 'children', 0],
            0,
            [0, 'children', 0, 'children', 1, 'items', 0],
            3,
        );
        clickCommand(editor, 'ordered-list');
        assertEqual(control.value, '> > 1. one\n> > 2. two');
        assertEqual([...editor.surface.querySelectorAll('blockquote blockquote ol.wysiwyg-list > li')].map((li) => li.textContent).join('|'), 'one|two');
        assertReparseParity('nested quote paragraph-list ordered conversion');
    } finally {
        editor.destroy();
    }
}

export function testTouchedQuoteCleanupPreservesUnselectedQuoteChildrenReviewParity(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    const variants = [
        {
            name: 'hr',
            quote: '> quote\n>\n> - item\n>\n> ---',
            preserved: '> ---',
            unwrapped: 'quote\n\n- item\n\n---',
            unwrappedQuote: '> quote\n>\n> - item\n>\n> ---',
        },
        {
            name: 'empty code block',
            quote: '> quote\n>\n> - item\n>\n> ```\n> ```',
            preserved: '> ```\n> ```',
            unwrapped: 'quote\n\n- item\n\n```\n```',
            unwrappedQuote: '> quote\n>\n> - item\n>\n> ```\n> ```',
        },
        {
            name: 'empty list item',
            quote: '> quote\n>\n> - item\n>\n> - ',
            preserved: '> - ',
            unwrapped: 'quote\n\n- item\n\n- ',
            unwrappedQuote: '> quote\n>\n> - item\n>\n> - ',
        },
        {
            name: 'nested quote',
            quote: '> quote\n>\n> - item\n>\n> > nested',
            preserved: '> > nested',
            unwrapped: 'quote\n\n- item\n\n> nested',
            unwrappedQuote: '> quote\n>\n> - item\n>\n> > nested',
        },
        {
            name: 'empty paragraph',
            quote: '> quote\n>\n> - item\n>\n> ',
            preserved: '>',
            unwrapped: 'quote\n\n- item\n\n',
            unwrappedQuote: '> quote\n>\n> - item\n>\n>',
        },
    ];
    const quoteLines = (text) => text.split('\n').map((line) => `> ${line}`).join('\n');
    const expectedFor = (variant, context, command) => {
        if (command === 'bullet-list') {
            return context === 'root'
                ? `- one\n- quote\n- item\n\n${variant.preserved}`
                : context === 'quote'
                    ? `> - quote\n> - item\n>\n${variant.preserved}`
                    : `> > - quote\n> > - item\n> >\n${quoteLines(variant.preserved)}`;
        }
        if (command === 'ordered-list') {
            return context === 'root'
                ? `1. one\n2. quote\n3. item\n\n${variant.preserved}`
                : context === 'quote'
                    ? `> 1. quote\n> 2. item\n>\n${variant.preserved}`
                    : `> > 1. quote\n> > 2. item\n> >\n${quoteLines(variant.preserved)}`;
        }
        if (command === 'code-block') {
            return context === 'root'
                ? `\`\`\`\none\nquote\nitem\n\`\`\`\n\n${variant.preserved}`
                : context === 'quote'
                    ? `> \`\`\`\n> quote\n> item\n> \`\`\`\n>\n${variant.preserved}`
                    : `> > \`\`\`\n> > quote\n> > item\n> > \`\`\`\n> >\n${quoteLines(variant.preserved)}`;
        }
        return context === 'root'
            ? `> one\n>\n> quote\n>\n> item\n\n${variant.preserved}`
            : context === 'quote'
                ? variant.unwrapped
                : variant.unwrappedQuote;
    };
    const assertPreserved = (variant, label) => {
        if (variant.name === 'hr') {
            assertTrue(editor.surface.querySelector('hr') !== null, `${label} must keep HR`);
        } else if (variant.name === 'empty code block') {
            assertTrue(
                [...editor.surface.querySelectorAll('pre')].some((pre) => (
                    (pre.querySelector('code')?.textContent ?? pre.textContent) === ''
                )),
                `${label} must keep empty code block`,
            );
        } else if (variant.name === 'empty list item') {
            assertTrue(
                [...editor.surface.querySelectorAll('li')].some((item) => item.textContent === ''),
                `${label} must keep empty list item`,
            );
        } else if (variant.name === 'nested quote') {
            assertTrue(
                [...editor.surface.querySelectorAll('blockquote')].some((quote) => (
                    quote.textContent.includes('nested')
                )),
                `${label} must keep nested quote`,
            );
        } else {
            assertTrue(
                [...editor.surface.querySelectorAll('p')].some((paragraph) => (
                    paragraph.textContent === ''
                )),
                `${label} must keep empty paragraph`,
            );
        }
    };
    try {
        const contexts = {
            root: {
                source: (variant) => `one\n\n${variant.quote}`,
                startPath: [0],
                startOffset: 0,
                endPath: [1, 'children', 1, 'items', 0],
                endOffset: 4,
            },
            quote: {
                source: (variant) => variant.quote,
                startPath: [0, 'children', 0],
                startOffset: 0,
                endPath: [0, 'children', 1, 'items', 0],
                endOffset: 4,
            },
            nested: {
                source: (variant) => quoteLines(variant.quote),
                startPath: [0, 'children', 0, 'children', 0],
                startOffset: 0,
                endPath: [0, 'children', 0, 'children', 1, 'items', 0],
                endOffset: 4,
            },
        };
        for (const variant of variants) {
            for (const [contextName, context] of Object.entries(contexts)) {
                for (const command of ['bullet-list', 'ordered-list', 'code-block', 'blockquote']) {
                    const label = `${variant.name} ${contextName} ${command}`;
                    editor.setValue(context.source(variant));
                    setModelSelection(
                        editor,
                        context.startPath,
                        context.startOffset,
                        context.endPath,
                        context.endOffset,
                    );
                    clickCommand(editor, command);
                    const expected = expectedFor(variant, contextName, command);
                    assertEqual(control.value, expected, label);
                    assertEqual(editor.serialize(), expected, `${label} serialize`);
                    assertPreserved(variant, label);
                    const liveHtml = editor.surface.innerHTML;
                    editor.setValue(expected);
                    assertEqual(editor.surface.innerHTML, liveHtml, `${label} live DOM matches reparsed DOM`);
                }
            }
        }
    } finally {
        editor.destroy();
    }
}
