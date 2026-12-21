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

function createAttachedEditor(fixture, tag = 'textarea', value = '') {
    const control = document.createElement(tag);
    control.className = 'field-input test-wysiwyg-control';
    control.id = `test-wysiwyg-${tag}`;
    control.name = 'body';
    if (tag === 'textarea') {
        control.rows = 3;
    } else {
        control.type = 'text';
    }
    control.value = value;
    fixture.append(control);
    const editor = attachWysiwygEditor(control);
    return {control, editor};
}

function inputValue(control, value) {
    control.value = value;
    control.dispatchEvent(new Event('input', {bubbles: true}));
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

export function testEditorAttachesToInputsAndRendersLiveWhileTyping(fixture) {
    const {control, editor} = createAttachedEditor(fixture, 'textarea', '');
    assertTrue(editor.element.classList.contains('wysiwyg-editor'));
    assertTrue(editor.element.hasAttribute('data-wysiwyg-editor'));
    assertEqual(control.parentElement, editor.element);
    assertEqual(editor.element.querySelector('textarea'), control);
    assertEqual(editor.preview.hidden, true, 'an empty control hides the preview');
    assertEqual(getWysiwygEditor(control), editor);
    assertEqual(createWysiwygEditor(control), editor, 'attaching twice reuses the same editor');

    inputValue(control, '**bold**');
    assertEqual(editor.preview.hidden, false);
    assertEqual(editor.content.querySelector('strong')?.textContent, 'bold');
    assertEqual(control.value, '**bold**', 'the input keeps the raw markdown');

    inputValue(control, '**bo');
    assertEqual(editor.content.querySelector('strong'), null, 'unclosed bold does not format');
    assertEqual(editor.content.textContent, '**bo');

    inputValue(control, '> quote');
    assertEqual(editor.content.querySelector('blockquote.wysiwyg-blockquote')?.textContent, 'quote');

    editor.setValue('');
    assertEqual(control.value, '');
    assertEqual(editor.preview.hidden, true);
    assertEqual(editor.content.childNodes.length, 0);

    const input = document.createElement('input');
    input.type = 'text';
    input.value = '~~gone~~';
    fixture.append(input);
    const inputEditor = attachWysiwygEditor(input, {label: 'Result'});
    assertEqual(inputEditor.element.querySelector('input'), input);
    assertEqual(inputEditor.preview.querySelector('.wysiwyg-preview-label').textContent, 'Result');
    assertEqual(inputEditor.content.querySelector('s')?.textContent, 'gone');
    input.value = '||hidden||';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    assertEqual(inputEditor.content.querySelector('.wysiwyg-spoiler')?.textContent, 'hidden');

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

export function testTypingAppliesCodeBlockWhenClosingFenceAppears(fixture) {
    const {control, editor} = createAttachedEditor(fixture);
    inputValue(control, '```');
    assertEqual(editor.content.querySelector('pre.wysiwyg-code-block'), null,
        'the first triple-backtick does nothing');
    assertEqual(editor.content.textContent, '```');

    inputValue(control, '```code');
    assertEqual(editor.content.querySelector('pre.wysiwyg-code-block'), null,
        'an unmatched opening fence still stays literal');

    inputValue(control, '```code```');
    const pre = editor.content.querySelector('pre.wysiwyg-code-block');
    assertEqual(pre?.querySelector('code')?.textContent, 'code');
    assertEqual(editor.content.textContent, 'code');
    const fontFamily = getComputedStyle(pre).fontFamily.toLowerCase();
    assertTrue(fontFamily.includes('monospace'), 'code blocks should render in a monospace font');

    inputValue(control, '```js\nconst x = 1;');
    assertEqual(editor.content.querySelector('pre.wysiwyg-code-block'), null,
        'a multiline fence stays literal until its closing fence arrives');
    inputValue(control, '```js\nconst x = 1;\n```');
    const multiline = editor.content.querySelector('pre.wysiwyg-code-block');
    assertEqual(multiline?.querySelector('code')?.textContent, 'const x = 1;');
    assertEqual(multiline?.getAttribute('data-language'), 'js');

    inputValue(control, '`inline` and **bold**');
    assertEqual(editor.content.querySelector('code.wysiwyg-inline-code')?.textContent, 'inline');
    assertEqual(editor.content.querySelector('strong')?.textContent, 'bold');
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
        assertTrue(editor !== null, 'the description should use the reusable editor');
        assertEqual(description.parentElement, editor);
        assertEqual(description.value, initialDescription);
        assertEqual(editor.querySelector('.wysiwyg-preview strong')?.textContent, 'Ship');
        assertEqual(editor.querySelector('.wysiwyg-preview pre code')?.textContent, 'const x = 1;');

        const updated = '> **Quoted** note\n\n- one\n- two';
        inputValue(description, updated);
        const preview = editor.querySelector('.wysiwyg-preview');
        assertEqual(preview.hidden, false);
        assertEqual(preview.querySelector('blockquote strong')?.textContent, 'Quoted');
        assertEqual(preview.querySelectorAll('ul > li').length, 2);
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
        assertTrue(composerEditor !== null, 'the comment composer should use the reusable editor');
        assertEqual(composer.parentElement, composerEditor);
        assertEqual(composerEditor.querySelector('.wysiwyg-preview').hidden, true);

        inputValue(composer, '**New** comment');
        assertEqual(composerEditor.querySelector('.wysiwyg-preview strong')?.textContent, 'New');
        await submitForm(form);
        await settle();
        assertEqual(posted.length, 1);
        assertEqual(posted[0], '**New** comment');
        assertEqual(composer.value, '', 'the composer clears after adding');
        assertEqual(composerEditor.querySelector('.wysiwyg-preview').hidden, true,
            'the preview hides again after the composer clears');
        const items = panel.element.querySelectorAll('.project-task-comment');
        assertEqual(items.length, 2);
        assertEqual(items[1].querySelector('.project-task-comment-body strong')?.textContent, 'New');

        items[0].querySelector('.project-task-comment-edit').click();
        const editForm = panel.element.querySelector('.project-task-comment-edit-form');
        assertTrue(editForm !== null);
        const editEditor = editForm.querySelector('.wysiwyg-editor');
        const editInput = editForm.querySelector('textarea');
        assertTrue(editEditor !== null, 'comment editing should use the reusable editor');
        assertEqual(editInput.value, markdownBody);
        assertEqual(editEditor.querySelector('.wysiwyg-preview strong')?.textContent, 'Bold');
        assertEqual(editEditor.querySelector('.wysiwyg-preview blockquote')?.textContent, 'quoted');

        inputValue(editInput, '> edited comment');
        assertEqual(editEditor.querySelector('.wysiwyg-preview blockquote')?.textContent, 'edited comment');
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
        assertTrue(editor.querySelector('.wysiwyg-preview').textContent.includes('deep comment'));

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
        assertTrue(editor.querySelector('.wysiwyg-preview').textContent.includes('typed'));
    } finally {
        restore();
    }
}

export function testWysiwygStylesDefinePreviewEditorAndMonospaceCode() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.wysiwyg-editor', 'display:flex') !== undefined,
        'the editor wrapper should lay out the control and preview');
    assertTrue(findRule(rules, '.wysiwyg-preview[hidden]', 'display:none') !== undefined,
        'the hidden preview must not take space');
    const codeRule = findRule(rules, '.wysiwyg-code-block', 'font-family:');
    assertTrue(codeRule !== undefined && codeRule.text.includes('monospace'),
        'code blocks should use a monospace font');
    assertTrue(findRule(rules, '.wysiwyg-spoiler', 'background:') !== undefined,
        'spoilers should be visually masked until revealed');
}
