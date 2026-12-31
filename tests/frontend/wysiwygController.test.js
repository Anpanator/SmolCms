import {assertEqual, assertFalse, assertTrue} from './assert.js';
import {
    applyCommand,
    applyEscape,
    attachCanonicalWysiwygEditor,
    createEditorState,
    insertLineBreak,
    insertText,
    pressEnter,
    deleteBackward,
    deleteForward,
    deleteWordBackward,
    deleteWordForward,
    undo,
    redo,
    pasteMarkdown,
    copySelection,
    cutSelection,
    selectionToMarkdown,
    selectionToPlainText,
    updateSelection,
    activeFormatting,
    indentList,
    outdentList,
} from '../../public/js/wysiwygController.js';
import {
    createAnchor,
    createSelection,
    domPointToModel,
    modelPointToDom,
} from '../../public/js/wysiwygSelection.js';
import {inlineVisibleText, parseDocument, render, serializeDocument} from '../../public/js/wysiwygModel.js';

function stateAt(source, path, offset, focusPath = path, focusOffset = offset) {
    const state = createEditorState(source);
    return {
        ...state,
        selection: createSelection(createAnchor(path, offset), createAnchor(focusPath, focusOffset)),
    };
}

function assertRenderRoundTrip(state) {
    const raw = serializeDocument(state.document);
    const fromState = document.createElement('div');
    fromState.append(render(state.document));
    const fromRaw = document.createElement('div');
    fromRaw.append(render(parseDocument(raw)));
    assertEqual(fromState.innerHTML, fromRaw.innerHTML, `render must match parse for ${raw}`);
    return raw;
}

function selectionToPlainTextForWholeDocument(doc) {
    const leaves = [];
    const visitList = (list, path) => {
        (list.items ?? []).forEach((item, itemIndex) => {
            const itemPath = [...path, 'items', itemIndex];
            leaves.push({
                path: itemPath,
                length: inlineVisibleText(item.inline ?? []).length,
            });
            (item.children ?? []).forEach((child, childIndex) => {
                visitList(child, [...itemPath, 'lists', childIndex]);
            });
        });
    };
    const visitBlock = (block, path) => {
        if (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext') {
            leaves.push({path, length: inlineVisibleText(block.inline ?? []).length});
        } else if (block.type === 'codeBlock') {
            leaves.push({path, length: String(block.content ?? '').length});
        } else if (block.type === 'blockquote') {
            (block.contentDoc?.blocks ?? []).forEach((child, childIndex) => {
                visitBlock(child, [...path, 'children', childIndex]);
            });
        } else if (block.type === 'list') {
            visitList(block, path);
        }
    };
    (doc.blocks ?? []).forEach((block, blockIndex) => {
        visitBlock(block, [blockIndex]);
    });
    if (leaves.length === 0) {
        return '';
    }
    return selectionToPlainText(doc, createSelection(
        createAnchor(leaves[0].path, 0),
        createAnchor(leaves[leaves.length - 1].path, leaves[leaves.length - 1].length),
    ));
}

export function testCreateStateParsesAndRoundTrips() {
    const state = createEditorState('*italic* and **bold**\n\n- one\n- two\n');
    assertEqual(serializeDocument(state.document), '*italic* and **bold**\n\n- one\n- two\n');
    assertEqual(state.maxLength, null);
    assertEqual(state.selection.anchor.path.length, 1);
}

export function testLiveMarkdownTypingAndUndoRedo() {
    let state = createEditorState('');
    for (const character of '**bold**') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), '**bold**');
    assertEqual(state.document.blocks[0].inline[0].type, 'strong');
    assertEqual(state.document.blocks[0].inline[0].children[0].text, 'bold');
    assertEqual(state.selection.anchor.offset, 4);
    const typedState = state;
    state = undo(state);
    assertEqual(serializeDocument(state.document), '**bold*');
    state = redo(state);
    assertEqual(serializeDocument(state.document), '**bold**');
    assertEqual(state.selection.anchor.offset, 4);
    assertTrue(typedState.undoStack.length >= 1);
}

export function testEnterOnEmptyBlocksSelectsNewLine() {
    let state = stateAt('', [0], 0);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '\n\n');
    assertEqual(state.document.blocks.length, 2);
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 0);
    state = insertText(state, 'next');
    assertEqual(serializeDocument(state.document), '\n\nnext');

    state = pressEnter(pressEnter(stateAt('a', [0], 1)));
    assertEqual(serializeDocument(state.document), 'a\n\n\n\n');
    assertEqual(state.document.blocks.length, 3);
    assertEqual(state.selection.anchor.path.join(','), '2');
    assertEqual(state.selection.anchor.offset, 0);
    state = insertText(state, 'b');
    assertEqual(serializeDocument(state.document), 'a\n\n\n\nb');

    state = stateAt('> quote', [0, 'children', 0], 6);
    state = pressEnter(state);
    state = pressEnter(state);
    assertEqual(state.selection.anchor.path.join(','), '0,children,2');
    assertEqual(state.selection.anchor.offset, 0);
    state = insertText(state, 'next');
    assertEqual(serializeDocument(state.document), '> quote\n>\n>\n>\n> next');

    state = stateAt('- one', [0, 'items', 0], 3);
    state = pressEnter(state);
    assertEqual(state.selection.anchor.path.join(','), '0,items,1');
    state = insertText(state, 'two');
    assertEqual(serializeDocument(state.document), '- one\n- two');
}

export function testLiveInlineCodeContinuesUntilExit() {
    let state = createEditorState('');
    for (const character of '`test`') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), '`test`');
    assertEqual(state.document.blocks[0].inline.length, 1);
    assertEqual(state.document.blocks[0].inline[0].type, 'code');
    assertEqual(state.document.blocks[0].inline[0].text, 'test');
    assertEqual(state.selection.anchor.offset, 4);

    for (const character of 'more') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), '`testmore`');
    assertEqual(state.document.blocks[0].inline.length, 1);
    assertEqual(state.document.blocks[0].inline[0].type, 'code');
    assertEqual(state.document.blocks[0].inline[0].text, 'testmore');
    assertEqual(state.selection.anchor.offset, 8);
    assertEqual(activeFormatting(state).inline['inline-code'], true);

    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '`testmor`');
    state = insertText(state, 'eX');
    assertEqual(serializeDocument(state.document), '`testmoreX`');

    const beforeEnter = state;
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '`testmoreX`\n\n');
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 0);
    state = insertText(state, 'next');
    assertEqual(serializeDocument(state.document), '`testmoreX`\n\nnext');
    assertEqual(beforeEnter.document.blocks[0].inline[0].type, 'code');

    let lineBreak = createEditorState('');
    for (const character of '`test`') {
        lineBreak = insertText(lineBreak, character);
    }
    lineBreak = insertLineBreak(lineBreak);
    assertEqual(lineBreak.pendingBreak.side, 'trailing');
    lineBreak = insertText(lineBreak, 'next');
    assertEqual(serializeDocument(lineBreak.document), '`test`\nnext');
    assertEqual(lineBreak.document.blocks[0].inline[0].type, 'code');
    assertEqual(lineBreak.document.blocks[0].inline[0].text, 'test');

    let pasted = createEditorState('');
    for (const character of '`test`') {
        pasted = insertText(pasted, character);
    }
    pasted = pasteMarkdown(pasted, 'more');
    assertEqual(serializeDocument(pasted.document), '`testmore`');
    pasted = insertText(pasted, 'X');
    assertEqual(serializeDocument(pasted.document), '`testmoreX`');

    assertEqual(
        serializeDocument(insertText(stateAt('hello `world` tail', [0], 11), 'X').document),
        'hello `world`X tail',
        'typing at an outside inline-code boundary must stay plain outside',
    );
    assertEqual(
        serializeDocument(insertText(stateAt('`code`', [0], 4), ' text').document),
        '`code` text',
        'a model selection with no inside-code affinity keeps the existing outside boundary behavior',
    );
}

function liveCodeState(text) {
    let state = createEditorState('');
    for (const character of `\`${text}\``) {
        state = insertText(state, character);
    }
    return state;
}

function stateWithSelection(state, path, offset, affinity = null) {
    const anchor = createAnchor(path, offset, affinity);
    return {
        ...state,
        selection: createSelection(anchor, anchor),
    };
}

export function testInlineCodeDeletionPreservesContinuationAffinity() {
    let state = liveCodeState('ab');
    assertEqual(serializeDocument(state.document), '`ab`');
    state = stateWithSelection(state, [0], 1);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '`b`');
    assertEqual(state.selection.anchor.offset, 0);
    assertEqual(state.selection.anchor.affinity, 'inside-code');
    assertEqual(activeFormatting(state).inline['inline-code'], true);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`Xb`');

    state = stateWithSelection(liveCodeState('ab'), [0], 1);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), '`a`');
    assertEqual(state.selection.anchor.offset, 1);
    assertEqual(state.selection.anchor.affinity, 'inside-code');
    assertEqual(activeFormatting(state).inline['inline-code'], true);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`aX`');

    state = stateAt('x `ab` y', [0], 3);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), 'x `b` y');
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'x `Xb` y');

    state = stateAt('x `ab` y', [0], 3);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), 'x `a` y');
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'x `aX` y');

    state = liveCodeState('test more');
    state = deleteWordBackward(state);
    assertEqual(serializeDocument(state.document), '` test  `');
    assertEqual(state.selection.anchor.offset, 5);
    assertEqual(state.selection.anchor.affinity, 'inside-code');
    assertEqual(activeFormatting(state).inline['inline-code'], true);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`test X`');

    state = stateWithSelection(liveCodeState('test more'), [0], 5);
    state = deleteWordForward(state);
    assertEqual(serializeDocument(state.document), '` test  `');
    assertEqual(state.selection.anchor.offset, 5);
    assertEqual(state.selection.anchor.affinity, 'inside-code');
    assertEqual(activeFormatting(state).inline['inline-code'], true);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`test X`');

    state = stateWithSelection(
        stateAt('`test`\n\nworld', [0], 4),
        [0],
        4,
        'inside-code',
    );
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), '`test`world');
    assertEqual(state.selection.anchor.offset, 4);
    assertEqual(state.selection.anchor.affinity, 'inside-code');
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`testX`world');

    state = stateWithSelection(
        stateAt('world\n\n`test`', [1], 0),
        [1],
        0,
        'inside-code',
    );
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), 'world`test`');
    assertEqual(state.selection.anchor.offset, 5);
    assertEqual(state.selection.anchor.affinity, 'inside-code');
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'world`Xtest`');
}

export function testInlineCodeStartInsideLinkStaysInsideContainers() {
    const cases = [
        ['[`ab`](https://e.com)', 0, '[`Xab`](https://e.com)', 'Xab', 'Xab'],
        ['x [`ab`](https://e.com)', 2, 'x [`Xab`](https://e.com)', 'Xab', 'Xab'],
        ['[x `ab`](https://e.com)', 2, '[x `Xab`](https://e.com)', 'Xab', 'x Xab'],
    ];
    for (const [source, offset, expected, codeText, linkText] of cases) {
        for (const usePaste of [false, true]) {
            let state = stateWithSelection(
                stateAt(source, [0], offset),
                [0],
                offset,
                'inside-code',
            );
            state = usePaste ? pasteMarkdown(state, 'X') : insertText(state, 'X');
            assertEqual(
                serializeDocument(state.document),
                expected,
                `${usePaste ? 'paste' : 'typing'} at inline-code start in link`,
            );
            const rendered = document.createElement('div');
            rendered.append(render(state.document));
            assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
            assertEqual(rendered.querySelector('a')?.textContent, linkText);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), 'https://e.com');
            state = insertText(state, 'Y');
            assertEqual(
                serializeDocument(state.document),
                expected.replace('`Xab`', '`XYab`'),
                'following typing must continue inside the link code span',
            );
        }
    }
    for (const usePaste of [false, true]) {
        let state = stateWithSelection(
            stateAt('[link](https://e.com)`ab`', [0], 4),
            [0],
            4,
            'inside-code',
        );
        state = usePaste ? pasteMarkdown(state, 'X') : insertText(state, 'X');
        assertEqual(
            serializeDocument(state.document),
            '[link](https://e.com)`Xab`',
            `${usePaste ? 'paste' : 'typing'} at inline-code start after a link must prefer the code boundary`,
        );
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('a')?.textContent, 'link');
        assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, 'Xab');
    }
    let nested = stateWithSelection(
        stateAt('**[`ab`](https://e.com)**', [0], 0),
        [0],
        0,
        'inside-code',
    );
    nested = insertText(nested, 'X');
    assertEqual(
        serializeDocument(nested.document),
        '**[`Xab`](https://e.com)**',
        'inline-code start inside a link nested in a wrapper must stay in code and link',
    );
}

export function testInlineCodeBoundaryFormattingAndEscapeAffinity() {
    let state = stateAt('world', [0], 0);
    for (const character of '`test`') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), '`test`world');
    assertEqual(state.selection.anchor.offset, 4);
    assertEqual(state.selection.anchor.affinity, 'inside-code');
    assertEqual(activeFormatting(state).inline['inline-code'], true);
    state = applyEscape(state);
    assertTrue(state.suppressedInline.includes('inline-code'));
    assertEqual(activeFormatting(state).inline['inline-code'], false);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`test`Xworld');
    assertEqual(activeFormatting(state).inline['inline-code'], false);

    state = liveCodeState('test');
    assertEqual(activeFormatting(state).inline['inline-code'], true);
    state = stateWithSelection(state, [0], 4);
    assertEqual(activeFormatting(state).inline['inline-code'], false,
        'exit from code affinity at the leaf end must clear inline-code formatting');
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`test`X');

    state = liveCodeState('test');
    state = applyEscape(state);
    assertTrue(state.suppressedInline.includes('inline-code'));
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`test`X');

    state = stateWithSelection(
        stateAt('world `test`', [0], 6),
        [0],
        6,
        'inside-code',
    );
    assertEqual(activeFormatting(state).inline['inline-code'], true,
        'mid-leaf inline-code start affinity must activate formatting');
    state = applyEscape(state);
    assertTrue(state.suppressedInline.includes('inline-code'));
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'world X`test`');

    state = stateWithSelection(
        stateAt('world `test`tail', [0], 10),
        [0],
        10,
        'inside-code',
    );
    assertEqual(activeFormatting(state).inline['inline-code'], true,
        'mid-leaf code-end affinity must activate formatting');
    state = stateWithSelection(stateAt('world `test`tail', [0], 10), [0], 10);
    assertEqual(activeFormatting(state).inline['inline-code'], false,
        'mid-leaf code end without affinity must be inactive');
    state = stateWithSelection(stateAt('world `test`', [0], 6), [0], 6);
    assertEqual(activeFormatting(state).inline['inline-code'], false,
        'mid-leaf code start without affinity must be inactive');

    state = stateWithSelection(
        stateAt('`test`world', [0], 0),
        [0],
        0,
        'inside-code',
    );
    assertEqual(activeFormatting(state).inline['inline-code'], true,
        'leaf-start inline-code boundary affinity must activate formatting');
    state = applyEscape(state);
    assertTrue(state.suppressedInline.includes('inline-code'));
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'X`test`world');

    assertEqual(activeFormatting(stateAt('**bold**', [0], 4)).inline.bold, true,
        'existing leaf-end formatting activation must be preserved');
}

export function testInlineCodeDeletionInsideLinksAndWrappersPreservesContainers() {
    const assertSingleLink = (state, href, linkText, codeText) => {
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelectorAll('a').length, 1);
        assertEqual(rendered.querySelector('a')?.getAttribute('href'), href);
        assertEqual(rendered.querySelector('a')?.textContent, linkText);
        assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
    };

    let state = stateAt('[x `ab` y](https://e.com)', [0], 3);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '[x `b` y](https://e.com)');
    assertSingleLink(state, 'https://e.com', 'x b y', 'b');
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '[x `Xb` y](https://e.com)');

    state = stateAt('[x `ab` y](https://e.com)', [0], 3);
    state = deleteForward(state);
    assertEqual(assertRenderRoundTrip(state), '[x `a` y](https://e.com)');
    assertSingleLink(state, 'https://e.com', 'x a y', 'a');
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '[x `aX` y](https://e.com)');

    let linkCode = stateAt('[`test more`](https://e.com)', [0], 5);
    linkCode = deleteWordBackward(linkCode);
    assertEqual(assertRenderRoundTrip(linkCode), '[`more`](https://e.com)');
    assertSingleLink(linkCode, 'https://e.com', 'more', 'more');
    linkCode = insertText(linkCode, 'X');
    assertEqual(assertRenderRoundTrip(linkCode), '[`Xmore`](https://e.com)');

    linkCode = stateAt('[`test more`](https://e.com)', [0], 4);
    linkCode = deleteWordForward(linkCode);
    assertEqual(assertRenderRoundTrip(linkCode), '[`test`](https://e.com)');
    assertSingleLink(linkCode, 'https://e.com', 'test', 'test');

    let wrapped = stateAt('**`ab`**', [0], 1);
    wrapped = deleteBackward(wrapped);
    assertEqual(assertRenderRoundTrip(wrapped), '**`b`**');
    let rendered = document.createElement('div');
    rendered.append(render(wrapped.document));
    assertEqual(rendered.querySelectorAll('strong').length, 1);
    assertEqual(rendered.querySelector('strong')?.textContent, 'b');
    assertEqual(rendered.querySelector('code')?.textContent, 'b');

    wrapped = stateAt('**`ab`**', [0], 1);
    wrapped = deleteForward(wrapped);
    assertEqual(assertRenderRoundTrip(wrapped), '**`a`**');
    rendered = document.createElement('div');
    rendered.append(render(wrapped.document));
    assertEqual(rendered.querySelectorAll('strong').length, 1);
    assertEqual(rendered.querySelector('strong')?.textContent, 'a');

    wrapped = stateAt('**`test more`**', [0], 5);
    wrapped = deleteWordBackward(wrapped);
    assertEqual(assertRenderRoundTrip(wrapped), '**`more`**');

    state = stateAt('**[x `ab` y](https://e.com)**', [0], 3);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '**[x `b` y](https://e.com)**');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelectorAll('strong').length, 1);
    assertEqual(rendered.querySelectorAll('a').length, 1);
    assertEqual(rendered.querySelector('a')?.getAttribute('href'), 'https://e.com');
    assertEqual(rendered.querySelector('code')?.textContent, 'b');
    assertEqual(rendered.querySelector('strong')?.textContent, 'x b y');
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '**[x `Xb` y](https://e.com)**');
}

export function testInlineCodeWrapperNestedPasteMatchesTyping() {
    const cases = [
        ['**`ab`**', 0, 'inside-code', '**`Xab`**', null, 'Xab'],
        ['**`ab`**', 1, null, '**`aXb`**', null, 'aXb'],
        ['**`ab`**', 2, 'inside-code', '**`abX`**', null, 'abX'],
        ['**[`ab`](https://e.com)**', 0, 'inside-code', '**[`Xab`](https://e.com)**', 'Xab', 'Xab'],
        ['**[`ab`](https://e.com)**', 1, null, '**[`aXb`](https://e.com)**', 'aXb', 'aXb'],
        ['**[`ab`](https://e.com)**', 2, 'inside-code', '**[`abX`](https://e.com)**', 'abX', 'abX'],
    ];
    for (const [source, offset, affinity, expected, linkText, codeText] of cases) {
        for (const usePaste of [false, true]) {
            let state = stateWithSelection(stateAt(source, [0], offset), [0], offset, affinity);
            state = usePaste ? pasteMarkdown(state, 'X') : insertText(state, 'X');
            assertEqual(
                assertRenderRoundTrip(state),
                expected,
                `${usePaste ? 'paste' : 'typing'} at ${source} offset ${offset}`,
            );
            const rendered = document.createElement('div');
            rendered.append(render(state.document));
            assertEqual(rendered.querySelectorAll('strong').length, 1);
            assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
            if (linkText !== null) {
                assertEqual(rendered.querySelectorAll('a').length, 1);
                assertEqual(rendered.querySelector('a')?.getAttribute('href'), 'https://e.com');
                assertEqual(rendered.querySelector('a')?.textContent, linkText);
            } else {
                assertEqual(rendered.querySelectorAll('a').length, 0);
            }
        }
    }
}

export function testEscapeSuppressionAtCodeStartInsideLinkPreservesLink() {
    let state = stateWithSelection(
        stateAt('[x `ab` y](https://e.com)', [0], 2),
        [0],
        2,
        'inside-code',
    );
    assertEqual(activeFormatting(state).inline['inline-code'], true);
    state = applyEscape(state);
    assertEqual(activeFormatting(state).inline['inline-code'], false);
    assertTrue(state.suppressedInline.includes('inline-code'));
    assertTrue(state.suppressedInline.includes('link'));
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '[x X`ab` y](https://e.com)');
    const rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelectorAll('a').length, 1);
    assertEqual(rendered.querySelector('a')?.getAttribute('href'), 'https://e.com');
    assertEqual(rendered.querySelector('a')?.textContent, 'x Xab y');
    assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, 'ab');
}

export function testInlineCodeSelectionDeletionCutAndPasteAffinity() {
    const deletionCases = [
        ['`ab` start', '`ab`', 0, 1, '`b`', 0, '`Xb`'],
        ['`ab` end', '`ab`', 1, 2, '`a`', 1, '`aX`'],
        ['[x `ab` y] start', '[x `ab` y](https://e.com)', 2, 3,
            '[x `b` y](https://e.com)', 2, '[x `Xb` y](https://e.com)'],
        ['[x `ab` y] end', '[x `ab` y](https://e.com)', 3, 4,
            '[x `a` y](https://e.com)', 3, '[x `aX` y](https://e.com)'],
        ['**`ab`** start', '**`ab`**', 0, 1, '**`b`**', 0, '**`Xb`**'],
        ['**[x `ab` y] end', '**[x `ab` y](https://e.com)**', 3, 4,
            '**[x `a` y](https://e.com)**', 3, '**[x `aX` y](https://e.com)**'],
    ];
    for (const [label, source, start, end, remaining, remainingOffset, typed] of deletionCases) {
        for (const [operationName, operation] of [
            ['deleteBackward', deleteBackward],
            ['deleteForward', deleteForward],
            ['deleteWordBackward', deleteWordBackward],
            ['deleteWordForward', deleteWordForward],
        ]) {
            let state = stateAt(source, [0], start, [0], end);
            state = operation(state);
            assertEqual(
                assertRenderRoundTrip(state),
                remaining,
                `${operationName} ${label}`,
            );
            assertEqual(state.selection.anchor.offset, remainingOffset, `${operationName} ${label} caret`);
            assertEqual(state.selection.anchor.affinity, 'inside-code', `${operationName} ${label} affinity`);
            assertEqual(activeFormatting(state).inline['inline-code'], true);
            state = insertText(state, 'X');
            assertEqual(
                assertRenderRoundTrip(state),
                typed,
                `${operationName} ${label} typing`,
            );
        }
    }

    for (const [label, source, start, end, remaining, remainingOffset, typed, plain] of [
        ['`ab` start', '`ab`', 0, 1, '`b`', 0, '`Xb`', 'a'],
        ['`ab` end', '`ab`', 1, 2, '`a`', 1, '`aX`', 'b'],
        ['[x `ab` y] start', '[x `ab` y](https://e.com)', 2, 3,
            '[x `b` y](https://e.com)', 2, '[x `Xb` y](https://e.com)', 'a'],
        ['**`ab`** end', '**`ab`**', 1, 2, '**`a`**', 1, '**`aX`**', 'b'],
        ['**[x `ab` y] start', '**[x `ab` y](https://e.com)**', 2, 3,
            '**[x `b` y](https://e.com)**', 2, '**[x `Xb` y](https://e.com)**', 'a'],
    ]) {
        const cut = cutSelection(stateAt(source, [0], start, [0], end));
        assertEqual(cut.plain, plain, `cut ${label} plain`);
        assertEqual(assertRenderRoundTrip(cut.state), remaining, `cut ${label}`);
        assertEqual(cut.state.selection.anchor.offset, remainingOffset);
        assertEqual(cut.state.selection.anchor.affinity, 'inside-code');
        assertEqual(activeFormatting(cut.state).inline['inline-code'], true);
        assertEqual(
            assertRenderRoundTrip(insertText(cut.state, 'X')),
            typed,
            `cut ${label} typing`,
        );
    }

    for (const [label, source, start, end, pasted, typed] of [
        ['`abc` start', '`abc`', 0, 1, '`Xbc`', '`XYbc`'],
        ['`abc` end', '`abc`', 2, 3, '`abX`', '`abXY`'],
        ['[x `abc` y] start', '[x `abc` y](https://e.com)', 2, 3,
            '[x `Xbc` y](https://e.com)', '[x `XYbc` y](https://e.com)'],
        ['[x `abc` y] end', '[x `abc` y](https://e.com)', 4, 5,
            '[x `abX` y](https://e.com)', '[x `abXY` y](https://e.com)'],
        ['**`abc`** start', '**`abc`**', 0, 1, '**`Xbc`**', '**`XYbc`**'],
        ['**[x `abc` y] start', '**[x `abc` y](https://e.com)**', 2, 3,
            '**[x `Xbc` y](https://e.com)**', '**[x `XYbc` y](https://e.com)**'],
    ]) {
        let state = stateAt(source, [0], start, [0], end);
        state = pasteMarkdown(state, 'X');
        assertEqual(assertRenderRoundTrip(state), pasted, `paste replacement ${label}`);
        assertEqual(activeFormatting(state).inline['inline-code'], true);
        state = insertText(state, 'Y');
        assertEqual(assertRenderRoundTrip(state), typed, `paste replacement ${label} typing`);
    }

    let outside = stateAt('`ab` x', [0], 2, [0], 3);
    outside = pasteMarkdown(outside, 'X');
    assertEqual(assertRenderRoundTrip(outside), '`ab`Xx');
    outside = insertText(outside, 'Y');
    assertEqual(assertRenderRoundTrip(outside), '`ab`XYx');

    outside = stateAt('`ab` x', [0], 2, [0], 3);
    outside = deleteBackward(outside);
    assertEqual(assertRenderRoundTrip(outside), '`ab`x');
    assertEqual(outside.selection.anchor.affinity ?? null, null);
    outside = insertText(outside, 'X');
    assertEqual(assertRenderRoundTrip(outside), '`ab`Xx');
}

export function testInlineCodeNonPlainPastePreservesContainersAndAffinity() {
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const cases = [
        ['code start **Z**', '`abc`', 0, null, '**Z**', '`Zabc`', 'Zabc',
            null, null, null, '`ZXabc`'],
        ['code mid **Z**', '`abc`', 1, null, '**Z**', '`aZbc`', 'aZbc',
            null, null, null, '`aZXbc`'],
        ['code start PnQ', '`abc`', 0, null, 'P\n\nQ', '`P Qabc`', 'P Qabc',
            null, null, null, '`P QXabc`'],
        ['code mid PnQ', '`abc`', 1, null, 'P\n\nQ', '`aP Qbc`', 'aP Qbc',
            null, null, null, '`aP QXbc`'],
        ['code selection a*b*', '`abc`', 0, 1, 'a*b*', '`abbc`', 'abbc',
            null, null, null, '`abXbc`'],
        ['code selection **Z**', '`abc`', 0, 1, '**Z**', '`Zbc`', 'Zbc',
            null, null, null, '`ZXbc`'],
        ['code selection PnQ', '`abc`', 0, 1, 'P\n\nQ', '`P Qbc`', 'P Qbc',
            null, null, null, '`P QXbc`'],
        ['link code start **Z**', link, 2, null, '**Z**', '[x `Zabc` y](https://e.com)',
            'Zabc', 'x Zabc y', 'https://e.com', null, '[x `ZXabc` y](https://e.com)'],
        ['link code mid **Z**', link, 3, null, '**Z**', '[x `aZbc` y](https://e.com)',
            'aZbc', 'x aZbc y', 'https://e.com', null, '[x `aZXbc` y](https://e.com)'],
        ['link code mid a*b*', link, 3, null, 'a*b*', '[x `aabbc` y](https://e.com)',
            'aabbc', 'x aabbc y', 'https://e.com', null, '[x `aabXbc` y](https://e.com)'],
        ['link code start PnQ', link, 2, null, 'P\n\nQ', '[x `P Qabc` y](https://e.com)',
            'P Qabc', 'x P Qabc y', 'https://e.com', null, '[x `P QXabc` y](https://e.com)'],
        ['link code mid PnQ', link, 3, null, 'P\n\nQ', '[x `aP Qbc` y](https://e.com)',
            'aP Qbc', 'x aP Qbc y', 'https://e.com', null, '[x `aP QXbc` y](https://e.com)'],
        ['link selection a*b*', link, 2, 3, 'a*b*', '[x `abbc` y](https://e.com)',
            'abbc', 'x abbc y', 'https://e.com', null, '[x `abXbc` y](https://e.com)'],
        ['link selection **Z**', link, 2, 3, '**Z**', '[x `Zbc` y](https://e.com)',
            'Zbc', 'x Zbc y', 'https://e.com', null, '[x `ZXbc` y](https://e.com)'],
        ['link selection PnQ', link, 2, 3, 'P\n\nQ', '[x `P Qbc` y](https://e.com)',
            'P Qbc', 'x P Qbc y', 'https://e.com', null, '[x `P QXbc` y](https://e.com)'],
        ['nested link code start **Z**', nestedLink, 2, null, '**Z**',
            '**[x `Zabc` y](https://e.com)**', 'Zabc', 'x Zabc y', 'https://e.com',
            'x Zabc y', '**[x `ZXabc` y](https://e.com)**'],
        ['nested link code mid **Z**', nestedLink, 3, null, '**Z**',
            '**[x `aZbc` y](https://e.com)**', 'aZbc', 'x aZbc y', 'https://e.com',
            'x aZbc y', '**[x `aZXbc` y](https://e.com)**'],
        ['nested link code start PnQ', nestedLink, 2, null, 'P\n\nQ',
            '**[x `P Qabc` y](https://e.com)**', 'P Qabc', 'x P Qabc y', 'https://e.com',
            'x P Qabc y', '**[x `P QXabc` y](https://e.com)**'],
        ['nested link selection a*b*', nestedLink, 2, 3, 'a*b*',
            '**[x `abbc` y](https://e.com)**', 'abbc', 'x abbc y', 'https://e.com',
            'x abbc y', '**[x `abXbc` y](https://e.com)**'],
        ['nested link selection **Z**', nestedLink, 2, 3, '**Z**',
            '**[x `Zbc` y](https://e.com)**', 'Zbc', 'x Zbc y', 'https://e.com',
            'x Zbc y', '**[x `ZXbc` y](https://e.com)**'],
        ['nested link selection PnQ', nestedLink, 2, 3, 'P\n\nQ',
            '**[x `P Qbc` y](https://e.com)**', 'P Qbc', 'x P Qbc y', 'https://e.com',
            'x P Qbc y', '**[x `P QXbc` y](https://e.com)**'],
        ['strong code start **Z**', '**`abc`**', 0, null, '**Z**', '**`Zabc`**',
            'Zabc', null, null, 'Zabc', '**`ZXabc`**'],
        ['strong code mid **Z**', '**`abc`**', 1, null, '**Z**', '**`aZbc`**',
            'aZbc', null, null, 'aZbc', '**`aZXbc`**'],
        ['strong code start PnQ', '**`abc`**', 0, null, 'P\n\nQ', '**`P Qabc`**',
            'P Qabc', null, null, 'P Qabc', '**`P QXabc`**'],
        ['strong code mid PnQ', '**`abc`**', 1, null, 'P\n\nQ', '**`aP Qbc`**',
            'aP Qbc', null, null, 'aP Qbc', '**`aP QXbc`**'],
        ['strong code selection a*b*', '**`abc`**', 0, 1, 'a*b*', '**`abbc`**',
            'abbc', null, null, 'abbc', '**`abXbc`**'],
        ['strong code selection **Z**', '**`abc`**', 0, 1, '**Z**', '**`Zbc`**',
            'Zbc', null, null, 'Zbc', '**`ZXbc`**'],
        ['strong code selection PnQ', '**`abc`**', 0, 1, 'P\n\nQ', '**`P Qbc`**',
            'P Qbc', null, null, 'P Qbc', '**`P QXbc`**'],
    ];
    for (const [
        label,
        source,
        start,
        end,
        payload,
        expected,
        codeText,
        linkText,
        linkHref,
        strongText,
        typed,
    ] of cases) {
        let state = end === null
            ? stateWithSelection(stateAt(source, [0], start), [0], start, 'inside-code')
            : stateAt(source, [0], start, [0], end);
        state = pasteMarkdown(state, payload);
        assertEqual(assertRenderRoundTrip(state), expected, `paste ${label}`);
        assertEqual(activeFormatting(state).inline['inline-code'], true, `paste ${label} active`);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, 1, `paste ${label} code`);
        assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
        if (linkText !== null) {
            assertEqual(rendered.querySelectorAll('a').length, 1, `paste ${label} link`);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), linkHref);
            assertEqual(rendered.querySelector('a')?.textContent, linkText);
        } else {
            assertEqual(rendered.querySelectorAll('a').length, 0);
        }
        if (strongText !== null) {
            assertEqual(rendered.querySelectorAll('strong').length, 1, `paste ${label} strong`);
            assertEqual(rendered.querySelector('strong')?.textContent, strongText);
        } else {
            assertEqual(rendered.querySelectorAll('strong').length, 0);
        }
        state = insertText(state, 'X');
        assertEqual(assertRenderRoundTrip(state), typed, `paste ${label} typing`);
    }
}

export function testInlineCodePasteBoundaryContainersAndTrailingNewlines() {
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const assertContainerSnapshot = (
        label,
        state,
        {codeText, linkText = null, strongText = null, active, extraStrong = 0},
    ) => {
        assertEqual(
            activeFormatting(state).inline['inline-code'],
            active,
            `${label} active`,
        );
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, 1, `${label} code`);
        assertEqual(
            rendered.querySelector('code.wysiwyg-inline-code')?.textContent,
            codeText,
            `${label} code text`,
        );
        if (linkText !== null) {
            assertEqual(rendered.querySelectorAll('a').length, 1, `${label} link`);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), 'https://e.com');
            assertEqual(rendered.querySelector('a')?.textContent, linkText, `${label} link text`);
        } else {
            assertEqual(rendered.querySelectorAll('a').length, 0, `${label} no link`);
        }
        if (strongText !== null) {
            assertEqual(
                rendered.querySelectorAll('strong').length,
                1 + extraStrong,
                `${label} strong`,
            );
            assertEqual(
                rendered.querySelector('strong')?.textContent,
                strongText,
                `${label} strong text`,
            );
        } else {
            assertEqual(rendered.querySelectorAll('strong').length, 0, `${label} no strong`);
        }
    };

    for (const [
        label,
        source,
        offset,
        payload,
        expected,
        codeText,
        linkText,
        strongText,
        typed,
    ] of [
        ['top code start **Z** trailing newline', '`abc`', 0, '**Z**\n',
            '`Zabc`', 'Zabc', null, null, '`ZXabc`'],
        ['top code start CRLF trailing newline', '`abc`', 0, '**Z**\r\n',
            '`Zabc`', 'Zabc', null, null, '`ZXabc`'],
        ['top code mid PnQ trailing newline', '`abc`', 1, 'P\n\nQ\n',
            '`aP Qbc`', 'aP Qbc', null, null, '`aP QXbc`'],
        ['link code start **Z** trailing newline', link, 2, '**Z**\n',
            '[x `Zabc` y](https://e.com)', 'Zabc', 'x Zabc y', null,
            '[x `ZXabc` y](https://e.com)'],
        ['link code start plain Z trailing newline', link, 2, 'Z\n',
            '[x `Zabc` y](https://e.com)', 'Zabc', 'x Zabc y', null,
            '[x `ZXabc` y](https://e.com)'],
        ['link code mid PnQ trailing newline', link, 3, 'P\n\nQ\n',
            '[x `aP Qbc` y](https://e.com)', 'aP Qbc', 'x aP Qbc y', null,
            '[x `aP QXbc` y](https://e.com)'],
        ['nested link code start **Z** trailing newline', nestedLink, 2, '**Z**\n',
            '**[x `Zabc` y](https://e.com)**', 'Zabc', 'x Zabc y', 'x Zabc y',
            '**[x `ZXabc` y](https://e.com)**'],
        ['strong code start **Z** trailing newline', '**`abc`**', 0, '**Z**\n',
            '**`Zabc`**', 'Zabc', null, 'Zabc', '**`ZXabc`**'],
        ['strong code mid PnQ trailing newline', '**`abc`**', 1, 'P\n\nQ\n',
            '**`aP Qbc`**', 'aP Qbc', null, 'aP Qbc', '**`aP QXbc`**'],
    ]) {
        let state = stateWithSelection(stateAt(source, [0], offset), [0], offset, 'inside-code');
        state = pasteMarkdown(state, payload);
        assertEqual(assertRenderRoundTrip(state), expected, `paste ${label}`);
        assertContainerSnapshot(`paste ${label}`, state, {
            codeText,
            linkText,
            strongText,
            active: true,
        });
        state = insertText(state, 'X');
        assertEqual(assertRenderRoundTrip(state), typed, `paste ${label} typing`);
    }

    for (const payload of ['\n', '\n\n', '   ']) {
        for (const [offset, typed] of [
            [2, '[x `Xabc` y](https://e.com)'],
            [5, '[x `abcX` y](https://e.com)'],
        ]) {
            let state = stateWithSelection(stateAt(link, [0], offset), [0], offset, 'inside-code');
            state = pasteMarkdown(state, payload);
            assertEqual(
                assertRenderRoundTrip(state),
                link,
                `blank paste ${JSON.stringify(payload)} at offset ${offset}`,
            );
            assertEqual(state.selection.anchor.offset, offset);
            assertEqual(state.selection.anchor.affinity, 'inside-code');
            assertContainerSnapshot(`blank paste ${JSON.stringify(payload)}`, state, {
                codeText: 'abc',
                linkText: 'x abc y',
                active: true,
            });
            state = insertText(state, 'X');
            assertEqual(assertRenderRoundTrip(state), typed);
        }
        let topState = stateWithSelection(stateAt('`abc`', [0], 3), [0], 3, 'inside-code');
        topState = pasteMarkdown(topState, payload);
        assertEqual(
            assertRenderRoundTrip(topState),
            '`abc`',
            `blank paste ${JSON.stringify(payload)} at top-level code end`,
        );
        assertEqual(topState.selection.anchor.offset, 3);
        assertEqual(topState.selection.anchor.affinity, 'inside-code');
        assertEqual(activeFormatting(topState).inline['inline-code'], true);
    }

    for (const [
        label,
        source,
        start,
        end,
        payload,
        expected,
        codeText,
        linkText,
        strongText,
        typed,
    ] of [
        ['link whole **Z**', link, 2, 5, '**Z**', '[x `Z` y](https://e.com)',
            'Z', 'x Z y', null, '[x `ZX` y](https://e.com)'],
        ['link whole **Z** trailing newline', link, 2, 5, '**Z**\n',
            '[x `Z` y](https://e.com)', 'Z', 'x Z y', null, '[x `ZX` y](https://e.com)'],
        ['link whole PnQ', link, 2, 5, 'P\n\nQ', '[x `P Q` y](https://e.com)',
            'P Q', 'x P Q y', null, '[x `P QX` y](https://e.com)'],
        ['nested link whole **Z**', nestedLink, 2, 5, '**Z**',
            '**[x `Z` y](https://e.com)**', 'Z', 'x Z y', 'x Z y',
            '**[x `ZX` y](https://e.com)**'],
        ['nested link whole PnQ', nestedLink, 2, 5, 'P\n\nQ',
            '**[x `P Q` y](https://e.com)**', 'P Q', 'x P Q y', 'x P Q y',
            '**[x `P QX` y](https://e.com)**'],
        ['top whole a*b*', '`abc`', 0, 3, 'a*b*', '`ab`', 'ab', null, null, '`abX`'],
        ['top whole **Z**', '`abc`', 0, 3, '**Z**', '`Z`', 'Z', null, null, '`ZX`'],
        ['strong whole PnQ', '**`abc`**', 0, 3, 'P\n\nQ', '**`P Q`**', 'P Q', null,
            'P Q', '**`P QX`**'],
    ]) {
        let state = stateAt(source, [0], start, [0], end);
        state = {
            ...state,
            selection: createSelection(
                createAnchor([0], start, 'inside-code'),
                createAnchor([0], end),
            ),
        };
        state = pasteMarkdown(state, payload);
        assertEqual(assertRenderRoundTrip(state), expected, `paste ${label}`);
        assertEqual(state.selection.anchor.affinity, 'inside-code', `${label} affinity`);
        assertContainerSnapshot(`paste ${label}`, state, {
            codeText,
            linkText,
            strongText,
            active: true,
        });
        state = insertText(state, 'X');
        assertEqual(assertRenderRoundTrip(state), typed, `paste ${label} typing`);
    }

    for (const [
        label,
        source,
        offset,
        payload,
        expected,
        codeText,
        linkText,
        strongText,
        typed,
        extraStrong = 0,
    ] of [
        ['link end outside **Z**', link, 5, '**Z**', '[x `abc`**Z** y](https://e.com)',
            'abc', 'x abcZ y', 'Z', '[x `abc`**Z**X y](https://e.com)'],
        ['link end outside **Z** trailing newline', link, 5, '**Z**\n',
            '[x `abc`**Z** y](https://e.com)', 'abc', 'x abcZ y', 'Z',
            '[x `abc`**Z**X y](https://e.com)'],
        ['link end outside PnQ', link, 5, 'P\n\nQ',
            '[x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', null,
            '[x `abc`P QX y](https://e.com)'],
        ['link end outside PnQ trailing newline', link, 5, 'P\n\nQ\n',
            '[x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', null,
            '[x `abc`P QX y](https://e.com)'],
        ['link start outside **Z**', link, 2, '**Z**', '[x **Z**`abc` y](https://e.com)',
            'abc', 'x Zabc y', 'Z', '[x **Z**X`abc` y](https://e.com)'],
        ['link start outside PnQ', link, 2, 'P\n\nQ', '[x P Q`abc` y](https://e.com)',
            'abc', 'x P Qabc y', null, '[x P QX`abc` y](https://e.com)'],
        ['nested link end outside **Z**', nestedLink, 5, '**Z**',
            '**[x `abc`**Z** y](https://e.com)**', 'abc', 'x abcZ y', 'x abcZ y',
            '**[x `abc`**Z**X y](https://e.com)**', 1],
        ['nested link end outside PnQ', nestedLink, 5, 'P\n\nQ',
            '**[x `abc`P Q y](https://e.com)**', 'abc', 'x abcP Q y', 'x abcP Q y',
            '**[x `abc`P QX y](https://e.com)**'],
        ['nested link start outside PnQ', nestedLink, 2, 'P\n\nQ',
            '**[x P Q`abc` y](https://e.com)**', 'abc', 'x P Qabc y', 'x P Qabc y',
            '**[x P QX`abc` y](https://e.com)**'],
        ['strong end outside **Z**', '**`abc`**', 3, '**Z**', '**`abc`Z**',
            'abc', null, 'abcZ', '**`abc`Z**X'],
    ]) {
        let state = stateAt(source, [0], offset);
        state = pasteMarkdown(state, payload);
        assertEqual(assertRenderRoundTrip(state), expected, `paste ${label}`);
        assertEqual(state.selection.anchor.affinity ?? null, null, `${label} affinity`);
        assertContainerSnapshot(`paste ${label}`, state, {
            codeText,
            linkText,
            strongText,
            active: false,
            extraStrong,
        });
        state = insertText(state, 'X');
        assertEqual(assertRenderRoundTrip(state), typed, `paste ${label} typing`);
    }
}

export function testInlineCodePasteBoundaryMultilineAndNestedLinkContainers() {
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const listLink = '- [x `abc` y](https://e.com)';
    const nestedListLink = '- one\n  - [x `abc` y](https://e.com)';
    const quoteLink = '> [x `abc` y](https://e.com)';
    const hardBreak = 'P' + String.fromCharCode(92) + '\nQ';

    for (const [
        label,
        source,
        path,
        offset,
        payload,
        expected,
        codeText,
        linkText,
        linkHref,
        strongText,
        typed,
    ] of [
        ['link end soft break', link, [0], 5, 'P\nQ',
            '[x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
            '[x `abc`P QX y](https://e.com)'],
        ['link start soft break', link, [0], 2, 'P\nQ',
            '[x P Q`abc` y](https://e.com)', 'abc', 'x P Qabc y', 'https://e.com', null,
            '[x P QX`abc` y](https://e.com)'],
        ['link end hard break', link, [0], 5, hardBreak,
            '[x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
            '[x `abc`P QX y](https://e.com)'],
        ['link end formatted multiline', link, [0], 5, '**P**\nQ',
            '[x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
            '[x `abc`P QX y](https://e.com)'],
        ['nested link end soft break', nestedLink, [0], 5, 'P\nQ',
            '**[x `abc`P Q y](https://e.com)**', 'abc', 'x abcP Q y', 'https://e.com',
            'x abcP Q y', '**[x `abc`P QX y](https://e.com)**'],
        ['nested link start formatted multiline', nestedLink, [0], 2, '**P**\nQ',
            '**[x P Q`abc` y](https://e.com)**', 'abc', 'x P Qabc y', 'https://e.com',
            'x P Qabc y', '**[x P QX`abc` y](https://e.com)**'],
        ['wrapper end soft break', '**x `abc` y**', [0], 5, 'P\nQ',
            '**x `abc`P Q y**', 'abc', null, null, 'x abcP Q y',
            '**x `abc`P QX y**'],
        ['wrapper start hard break', '**x `abc` y**', [0], 2, hardBreak,
            '**x P Q`abc` y**', 'abc', null, null, 'x P Qabc y',
            '**x P QX`abc` y**'],
        ['list link end soft break', listLink, [0, 'items', 0], 5, 'P\nQ',
            '- [x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
            '- [x `abc`P QX y](https://e.com)'],
        ['quote link end hard break', quoteLink, [0, 'children', 0], 5, hardBreak,
            '> [x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y', 'https://e.com', null,
            '> [x `abc`P QX y](https://e.com)'],
        ['nested list link end formatted multiline', nestedListLink,
            [0, 'items', 0, 'lists', 0, 'items', 0], 5, '**P**\nQ',
            '- one\n  - [x `abc`P Q y](https://e.com)', 'abc', 'x abcP Q y',
            'https://e.com', null,
            '- one\n  - [x `abc`P QX y](https://e.com)'],
        ['list wrapper end formatted multiline', '- **x `abc` y**', [0, 'items', 0], 5,
            '**P**\nQ', '- **x `abc`P Q y**', 'abc', null, null, 'x abcP Q y',
            '- **x `abc`P QX y**'],
        ['quote wrapper start hard break', '> **x `abc` y**', [0, 'children', 0], 2,
            hardBreak, '> **x P Q`abc` y**', 'abc', null, null, 'x P Qabc y',
            '> **x P QX`abc` y**'],
        ['link end pasted link', link, [0], 5, '[Z](https://x.com)',
            '[x `abc`Z y](https://e.com)', 'abc', 'x abcZ y', 'https://e.com', null,
            '[x `abc`ZX y](https://e.com)'],
        ['link start pasted link', link, [0], 2, '[Z](https://x.com)',
            '[x Z`abc` y](https://e.com)', 'abc', 'x Zabc y', 'https://e.com', null,
            '[x ZX`abc` y](https://e.com)'],
        ['nested link end pasted link', nestedLink, [0], 5, '[Z](https://x.com)',
            '**[x `abc`Z y](https://e.com)**', 'abc', 'x abcZ y', 'https://e.com',
            'x abcZ y', '**[x `abc`ZX y](https://e.com)**'],
        ['nested link start pasted link', nestedLink, [0], 2, '[Z](https://x.com)',
            '**[x Z`abc` y](https://e.com)**', 'abc', 'x Zabc y', 'https://e.com',
            'x Zabc y', '**[x ZX`abc` y](https://e.com)**'],
        ['list link end pasted link', listLink, [0, 'items', 0], 5, '[Z](https://x.com)',
            '- [x `abc`Z y](https://e.com)', 'abc', 'x abcZ y', 'https://e.com', null,
            '- [x `abc`ZX y](https://e.com)'],
        ['quote link start pasted link', quoteLink, [0, 'children', 0], 2,
            '[Z](https://x.com)', '> [x Z`abc` y](https://e.com)', 'abc', 'x Zabc y',
            'https://e.com', null, '> [x ZX`abc` y](https://e.com)'],
        ['nested list link end pasted link', nestedListLink,
            [0, 'items', 0, 'lists', 0, 'items', 0], 5, '[Z](https://x.com)',
            '- one\n  - [x `abc`Z y](https://e.com)', 'abc', 'x abcZ y',
            'https://e.com', null, '- one\n  - [x `abc`ZX y](https://e.com)'],
    ]) {
        let state = stateAt(source, path, offset);
        state = pasteMarkdown(state, payload);
        assertEqual(assertRenderRoundTrip(state), expected, `paste ${label}`);
        assertEqual(activeFormatting(state).inline['inline-code'], false, `${label} active`);
        assertEqual(state.selection.anchor.affinity ?? null, null, `${label} affinity`);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, 1, `${label} code`);
        assertEqual(
            rendered.querySelector('code.wysiwyg-inline-code')?.textContent,
            codeText,
            `${label} code text`,
        );
        if (linkText !== null) {
            assertEqual(rendered.querySelectorAll('a').length, 1, `${label} link`);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), linkHref);
            assertEqual(rendered.querySelector('a')?.textContent, linkText, `${label} link text`);
            assertEqual(rendered.querySelector('a a'), null, `${label} nested anchors`);
        } else {
            assertEqual(rendered.querySelectorAll('a').length, 0, `${label} no link`);
        }
        if (strongText !== null) {
            assertEqual(rendered.querySelectorAll('strong').length, 1, `${label} strong`);
            assertEqual(
                rendered.querySelector('strong')?.textContent,
                strongText,
                `${label} strong text`,
            );
        } else {
            assertEqual(rendered.querySelectorAll('strong').length, 0, `${label} no strong`);
        }
        state = insertText(state, 'X');
        assertEqual(assertRenderRoundTrip(state), typed, `paste ${label} typing`);
    }
}

export function testInlineCodePasteBoundaryLiteralMarkdownContainers() {
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const splitLink = '[Z\nQ](https://x.com)';
    const splitLinkHard = '[Z' + String.fromCharCode(92) + '\nQ](https://x.com)';
    const codeLink = '[`P\nQ`](https://x.com)';
    const splitStrongLink = '[**Z**\nQ](https://x.com)';

    for (const [
        label,
        source,
        path,
        offset,
        payload,
        expected,
        codeText,
        linkText,
        linkHref,
        strongText,
        typed,
    ] of [
        ['link end split-label link', link, [0], 5, splitLink,
            '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com', null,
            '[x `abc`\\[Z Q\\](https://x.com)X y](https://e.com)'],
        ['link start split-label link', link, [0], 2, splitLink,
            '[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
            'abc', 'x [Z Q](https://x.com)abc y', 'https://e.com', null,
            '[x \\[Z Q\\](https://x.com)X`abc` y](https://e.com)'],
        ['link end hard-break split link', link, [0], 5, splitLinkHard,
            '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com', null, null],
        ['link end split code-link', link, [0], 5, codeLink,
            '[x `abc`\\[\\`P Q\\`\\](https://x.com) y](https://e.com)',
            'abc', 'x abc[`P Q`](https://x.com) y', 'https://e.com', null,
            '[x `abc`\\[\\`P Q\\`\\](https://x.com)X y](https://e.com)'],
        ['link end split strong', link, [0], 5, '**P\nQ**',
            '[x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
            'abc', 'x abc**P Q** y', 'https://e.com', null,
            '[x `abc`\\*\\*P Q\\*\\*X y](https://e.com)'],
        ['link end split emphasis', link, [0], 5, '*P\nQ*',
            '[x `abc`\\*P Q\\* y](https://e.com)',
            'abc', 'x abc*P Q* y', 'https://e.com', null, null],
        ['link end split image', link, [0], 5, '![P\nQ](https://x.com/p.png)',
            '[x `abc`!\\[P Q\\](https://x.com/p.png) y](https://e.com)',
            'abc', 'x abc![P Q](https://x.com/p.png) y', 'https://e.com', null, null],
        ['link end split formatted label', link, [0], 5, splitStrongLink,
            '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com', null, null],
        ['nested link end split-label link', nestedLink, [0], 5, splitLink,
            '**[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)**',
            'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com',
            'x abc[Z Q](https://x.com) y',
            '**[x `abc`\\[Z Q\\](https://x.com)X y](https://e.com)**'],
        ['nested link start split code-link', nestedLink, [0], 2, codeLink,
            '**[x \\[\\`P Q\\`\\](https://x.com)`abc` y](https://e.com)**',
            'abc', 'x [`P Q`](https://x.com)abc y', 'https://e.com',
            'x [`P Q`](https://x.com)abc y', null],
        ['nested link start split strong', nestedLink, [0], 2, '**P\nQ**',
            '**[x \\*\\*P Q\\*\\*`abc` y](https://e.com)**',
            'abc', 'x **P Q**abc y', 'https://e.com', 'x **P Q**abc y', null],
        ['wrapper end split strong', '**x `abc` y**', [0], 5, '**P\nQ**',
            '**x `abc`\\*\\*P Q\\*\\* y**',
            'abc', null, null, 'x abc**P Q** y',
            '**x `abc`\\*\\*P Q\\*\\*X y**'],
        ['wrapper start split emphasis', '**x `abc` y**', [0], 2, '*P\nQ*',
            '**x \\*P Q\\*`abc` y**',
            'abc', null, null, 'x *P Q*abc y',
            '**x \\*P Q\\*X`abc` y**'],
        ['list link end split-label link', '- [x `abc` y](https://e.com)',
            [0, 'items', 0], 5, splitLink,
            '- [x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com', null,
            '- [x `abc`\\[Z Q\\](https://x.com)X y](https://e.com)'],
    ]) {
        let state = stateAt(source, path, offset);
        state = pasteMarkdown(state, payload);
        assertEqual(assertRenderRoundTrip(state), expected, `paste ${label}`);
        assertEqual(activeFormatting(state).inline['inline-code'], false, `${label} active`);
        assertEqual(state.selection.anchor.affinity ?? null, null, `${label} affinity`);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, 1, `${label} code`);
        assertEqual(
            rendered.querySelector('code.wysiwyg-inline-code')?.textContent,
            codeText,
            `${label} code text`,
        );
        assertEqual(rendered.querySelectorAll('em').length, 0, `${label} no emphasis`);
        if (linkText !== null) {
            assertEqual(rendered.querySelectorAll('a').length, 1, `${label} link`);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), linkHref);
            assertEqual(rendered.querySelector('a')?.textContent, linkText, `${label} link text`);
            assertEqual(rendered.querySelector('a a'), null, `${label} nested anchors`);
        } else {
            assertEqual(rendered.querySelectorAll('a').length, 0, `${label} no link`);
        }
        if (strongText !== null) {
            assertEqual(rendered.querySelectorAll('strong').length, 1, `${label} strong`);
            assertEqual(
                rendered.querySelector('strong')?.textContent,
                strongText,
                `${label} strong text`,
            );
        } else {
            assertEqual(rendered.querySelectorAll('strong').length, 0, `${label} no strong`);
        }
        if (typed !== null) {
            state = insertText(state, 'X');
            assertEqual(assertRenderRoundTrip(state), typed, `paste ${label} typing`);
        }
    }
}

export function testEscapeSuppressedPasteAndSelectionContainers() {
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const listLink = '- [x `abc` y](https://e.com)';
    const quoteLink = '> [x `abc` y](https://e.com)';
    const wrapper = '**x `abc` y**';
    const splitLink = '[Z\nQ](https://x.com)';
    const assertSnapshot = (label, state, expected, {
        codeCount,
        codeText = null,
        linkText = null,
        linkHref = null,
        strongText = null,
        listCount = 0,
        quoteCount = 0,
    }) => {
        assertEqual(assertRenderRoundTrip(state), expected, `${label} value`);
        assertEqual(state.suppressedInline.length, 0, `${label} suppression cleared`);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(
            rendered.querySelectorAll('code.wysiwyg-inline-code').length,
            codeCount,
            `${label} code count`,
        );
        if (codeText !== null) {
            assertEqual(
                rendered.querySelector('code.wysiwyg-inline-code')?.textContent,
                codeText,
                `${label} code text`,
            );
        }
        assertEqual(rendered.querySelectorAll('em').length, 0, `${label} no emphasis`);
        if (linkText !== null) {
            assertEqual(rendered.querySelectorAll('a').length, 1, `${label} link`);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), linkHref);
            assertEqual(rendered.querySelector('a')?.textContent, linkText, `${label} link text`);
            assertEqual(rendered.querySelector('a a'), null, `${label} nested anchors`);
        } else {
            assertEqual(rendered.querySelectorAll('a').length, 0, `${label} no link`);
        }
        if (strongText !== null) {
            assertEqual(rendered.querySelectorAll('strong').length, 1, `${label} strong`);
            assertEqual(
                rendered.querySelector('strong')?.textContent,
                strongText,
                `${label} strong text`,
            );
        } else {
            assertEqual(rendered.querySelectorAll('strong').length, 0, `${label} no strong`);
        }
        assertEqual(rendered.querySelectorAll('ul, ol').length, listCount, `${label} lists`);
        assertEqual(rendered.querySelectorAll('blockquote').length, quoteCount, `${label} quotes`);
    };

    for (const [
        label,
        source,
        path,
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
        ['link start Escape paste split link', link, [0], 2, 'paste', splitLink,
            '[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
            'abc', 'x [Z Q](https://x.com)abc y', 'https://e.com', null, 0, 0],
        ['link end Escape paste split link', link, [0], 5, 'paste', splitLink,
            '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            'abc', 'x abc[Z Q](https://x.com) y', 'https://e.com', null, 0, 0],
        ['link start Escape paste split strong', link, [0], 2, 'paste', '**P\nQ**',
            '[x \\*\\*P Q\\*\\*`abc` y](https://e.com)',
            'abc', 'x **P Q**abc y', 'https://e.com', null, 0, 0],
        ['link end Escape paste split strong', link, [0], 5, 'paste', '**P\nQ**',
            '[x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
            'abc', 'x abc**P Q** y', 'https://e.com', null, 0, 0],
        ['link start Escape type split strong', link, [0], 2, 'type', '**P\nQ**',
            '[x \\*\\*P Q\\*\\*`abc` y](https://e.com)',
            'abc', 'x **P Q**abc y', 'https://e.com', null, 0, 0],
        ['link start Escape type formatted', link, [0], 2, 'type', '**P**',
            '[x \\*\\*P\\*\\*`abc` y](https://e.com)',
            'abc', 'x **P**abc y', 'https://e.com', null, 0, 0],
        ['nested link start Escape paste split link', nestedLink, [0], 2, 'paste', splitLink,
            '**[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)**',
            'abc', 'x [Z Q](https://x.com)abc y', 'https://e.com',
            'x [Z Q](https://x.com)abc y', 0, 0],
        ['nested link end Escape paste split strong', nestedLink, [0], 5, 'paste', '**P\nQ**',
            '**[x `abc`\\*\\*P Q\\*\\* y](https://e.com)**',
            'abc', 'x abc**P Q** y', 'https://e.com', 'x abc**P Q** y', 0, 0],
        ['wrapper start Escape paste split link', wrapper, [0], 2, 'paste', splitLink,
            '**x \\[Z Q\\](https://x.com)`abc` y**',
            'abc', null, null, 'x [Z Q](https://x.com)abc y', 0, 0],
        ['wrapper start Escape paste split strong', wrapper, [0], 2, 'paste', '**P\nQ**',
            '**x \\*\\*P Q\\*\\*`abc` y**',
            'abc', null, null, 'x **P Q**abc y', 0, 0],
        ['wrapper end Escape type emphasis', wrapper, [0], 5, 'type', '*P*',
            '**x `abc`\\*P\\* y**',
            'abc', null, null, 'x abc*P* y', 0, 0],
        ['list link start Escape paste split link', listLink, [0, 'items', 0], 2,
            'paste', splitLink,
            '- [x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
            'abc', 'x [Z Q](https://x.com)abc y', 'https://e.com', null, 1, 0],
        ['quote link end Escape paste split strong', quoteLink, [0, 'children', 0], 5,
            'paste', '**P\nQ**',
            '> [x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
            'abc', 'x abc**P Q** y', 'https://e.com', null, 0, 1],
    ]) {
        let state = stateAt(source, path, offset);
        state = {...state, selection: createSelection(
            createAnchor(path, offset, 'inside-code'),
            createAnchor(path, offset, 'inside-code'),
        )};
        state = applyEscape(state);
        assertTrue(state.suppressedInline.includes('inline-code'));
        state = operation === 'paste'
            ? pasteMarkdown(state, payload)
            : insertText(state, payload);
        assertSnapshot(label, state, expected, {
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
        path,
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
        ['link selection Escape paste plain', link, [0], 2, 3, 'paste', 'X',
            '[x X`bc` y](https://e.com)', 1, 'bc', 'x Xbc y', 'https://e.com', null, 0, 0],
        ['link selection Escape type plain', link, [0], 2, 3, 'type', 'X',
            '[x X`bc` y](https://e.com)', 1, 'bc', 'x Xbc y', 'https://e.com', null, 0, 0],
        ['link selection Escape paste PnQ', link, [0], 2, 3, 'paste', 'P\nQ',
            '[x P Q`bc` y](https://e.com)', 1, 'bc', 'x P Qbc y', 'https://e.com', null, 0, 0],
        ['link selection Escape paste formatted', link, [0], 2, 3, 'paste', '**Z**',
            '[x Z`bc` y](https://e.com)', 1, 'bc', 'x Zbc y', 'https://e.com', null, 0, 0],
        ['link selection Escape type formatted', link, [0], 2, 3, 'type', '**Z**',
            '[x \\*\\*Z\\*\\*`bc` y](https://e.com)', 1, 'bc', 'x **Z**bc y',
            'https://e.com', null, 0, 0],
        ['link whole Escape paste plain', link, [0], 2, 5, 'paste', 'X',
            '[x X y](https://e.com)', 0, null, 'x X y', 'https://e.com', null, 0, 0],
        ['link whole Escape type plain', link, [0], 2, 5, 'type', 'X',
            '[x X y](https://e.com)', 0, null, 'x X y', 'https://e.com', null, 0, 0],
        ['link whole Escape paste PnQ', link, [0], 2, 5, 'paste', 'P\nQ',
            '[x P Q y](https://e.com)', 0, null, 'x P Q y', 'https://e.com', null, 0, 0],
        ['link whole Escape paste formatted', link, [0], 2, 5, 'paste', '**Z**',
            '[x Z y](https://e.com)', 0, null, 'x Z y', 'https://e.com', null, 0, 0],
        ['nested selection Escape paste PnQ', nestedLink, [0], 2, 3, 'paste', 'P\nQ',
            '**[x P Q`bc` y](https://e.com)**', 1, 'bc', 'x P Qbc y',
            'https://e.com', 'x P Qbc y', 0, 0],
        ['nested selection Escape type formatted', nestedLink, [0], 2, 3, 'type', '**Z**',
            '**[x \\*\\*Z\\*\\*`bc` y](https://e.com)**', 1, 'bc', 'x **Z**bc y',
            'https://e.com', 'x **Z**bc y', 0, 0],
        ['nested whole Escape paste plain', nestedLink, [0], 2, 5, 'paste', 'X',
            '**[x X y](https://e.com)**', 0, null, 'x X y', 'https://e.com',
            'x X y', 0, 0],
        ['wrapper selection Escape paste plain', wrapper, [0], 2, 3, 'paste', 'X',
            '**x X`bc` y**', 1, 'bc', null, null, 'x Xbc y', 0, 0],
        ['wrapper selection Escape type formatted', wrapper, [0], 2, 3, 'type', '**Z**',
            '**x \\*\\*Z\\*\\*`bc` y**', 1, 'bc', null, null, 'x **Z**bc y', 0, 0],
        ['wrapper whole Escape paste plain', wrapper, [0], 2, 5, 'paste', 'X',
            '**x X y**', 0, null, null, null, 'x X y', 0, 0],
        ['list selection Escape paste plain', listLink, [0, 'items', 0], 2, 3,
            'paste', 'X',
            '- [x X`bc` y](https://e.com)', 1, 'bc', 'x Xbc y', 'https://e.com', null, 1, 0],
        ['quote selection Escape type plain', quoteLink, [0, 'children', 0], 2, 3,
            'type', 'X',
            '> [x X`bc` y](https://e.com)', 1, 'bc', 'x Xbc y', 'https://e.com', null, 0, 1],
        ['list whole Escape paste PnQ', listLink, [0, 'items', 0], 2, 5,
            'paste', 'P\nQ',
            '- [x P Q y](https://e.com)', 0, null, 'x P Q y', 'https://e.com', null, 1, 0],
    ]) {
        let state = stateAt(source, path, start, path, end);
        state = {...state, selection: createSelection(
            createAnchor(path, start, 'inside-code'),
            createAnchor(path, end),
        )};
        state = applyEscape(state);
        assertTrue(state.suppressedInline.includes('link') || source === wrapper);
        state = operation === 'paste'
            ? pasteMarkdown(state, payload)
            : insertText(state, payload);
        assertSnapshot(label, state, expected, {
            codeCount,
            codeText,
            linkText,
            linkHref,
            strongText,
            listCount,
            quoteCount,
        });
    }
}

export function testEscapeLiteralTypingRunMatchesBulkInsertionAndClearsOnBoundary() {
    const link = '[x `abc` y](https://e.com)';
    const nestedLink = '**[x `abc` y](https://e.com)**';
    const listLink = '- [x `abc` y](https://e.com)';
    const quoteLink = '> [x `abc` y](https://e.com)';
    const wrapper = '**x `abc` y**';
    const typePayload = (state, payload) => {
        let next = state;
        for (const character of payload) {
            next = character === '\n'
                ? pressEnter(next)
                : insertText(next, character);
        }
        return next;
    };
    const assertTypedState = (label, state, expected, {
        codeCount,
        codeText = null,
        linkText = null,
        linkHref = null,
        strongText = null,
        listCount = 0,
        quoteCount = 0,
    }) => {
        assertEqual(assertRenderRoundTrip(state), expected, `${label} value`);
        assertEqual(state.suppressedInline.length, 0, `${label} suppression cleared`);
        assertTrue(state.literalInlineRun !== null, `${label} literal run active`);
        assertEqual(state.selection.anchor.affinity ?? null, null, `${label} affinity`);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(
            rendered.querySelectorAll('code.wysiwyg-inline-code').length,
            codeCount,
            `${label} code count`,
        );
        if (codeText !== null) {
            assertEqual(
                rendered.querySelector('code.wysiwyg-inline-code')?.textContent,
                codeText,
                `${label} code text`,
            );
        }
        assertEqual(
            rendered.querySelectorAll('em, s, u, .wysiwyg-spoiler').length,
            0,
            `${label} no extra inline formatting`,
        );
        if (linkText !== null) {
            assertEqual(rendered.querySelectorAll('a').length, 1, `${label} link`);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), linkHref);
            assertEqual(rendered.querySelector('a')?.textContent, linkText, `${label} link text`);
            assertEqual(rendered.querySelector('a a'), null, `${label} nested anchors`);
        } else {
            assertEqual(rendered.querySelectorAll('a').length, 0, `${label} no link`);
        }
        if (strongText !== null) {
            assertEqual(rendered.querySelectorAll('strong').length, 1, `${label} strong`);
            assertEqual(
                rendered.querySelector('strong')?.textContent,
                strongText,
                `${label} strong text`,
            );
        } else {
            assertEqual(rendered.querySelectorAll('strong').length, 0, `${label} no strong`);
        }
        assertEqual(rendered.querySelectorAll('ul, ol').length, listCount, `${label} lists`);
        assertEqual(rendered.querySelectorAll('blockquote').length, quoteCount, `${label} quotes`);
    };

    for (const [
        label,
        source,
        path,
        start,
        end,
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
        ['link start keys strong', link, [0], 2, 2, '**P**',
            '[x \\*\\*P\\*\\*`abc` y](https://e.com)',
            1, 'abc', 'x **P**abc y', 'https://e.com', null, 0, 0],
        ['link end keys strike', link, [0], 5, 5, '~~Z~~',
            '[x `abc`\\~\\~Z\\~\\~ y](https://e.com)',
            1, 'abc', 'x abc~~Z~~ y', 'https://e.com', null, 0, 0],
        ['link start keys spoiler', link, [0], 2, 2, '||Z||',
            '[x \\|\\|Z\\|\\|`abc` y](https://e.com)',
            1, 'abc', 'x ||Z||abc y', 'https://e.com', null, 0, 0],
        ['link start keys underline', link, [0], 2, 2, '__Z__',
            '[x \\_\\_Z\\_\\_`abc` y](https://e.com)',
            1, 'abc', 'x __Z__abc y', 'https://e.com', null, 0, 0],
        ['link start keys link', link, [0], 2, 2, '[Z](https://x.com)',
            '[x \\[Z\\](https://x.com)`abc` y](https://e.com)',
            1, 'abc', 'x [Z](https://x.com)abc y', 'https://e.com', null, 0, 0],
        ['link start keys enter', link, [0], 2, 2, '**P\nQ**',
            '[x \\*\\*P Q\\*\\*`abc` y](https://e.com)',
            1, 'abc', 'x **P Q**abc y', 'https://e.com', null, 0, 0],
        ['link end keys enter', link, [0], 5, 5, '~~P\nQ~~',
            '[x `abc`\\~\\~P Q\\~\\~ y](https://e.com)',
            1, 'abc', 'x abc~~P Q~~ y', 'https://e.com', null, 0, 0],
        ['nested link start keys underline', nestedLink, [0], 2, 2, '__Z__',
            '**[x \\_\\_Z\\_\\_`abc` y](https://e.com)**',
            1, 'abc', 'x __Z__abc y', 'https://e.com', 'x __Z__abc y', 0, 0],
        ['wrapper start keys strong', wrapper, [0], 2, 2, '**P**',
            '**x \\*\\*P\\*\\*`abc` y**',
            1, 'abc', null, null, 'x **P**abc y', 0, 0],
        ['wrapper start keys enter', wrapper, [0], 2, 2, '**P\nQ**',
            '**x \\*\\*P Q\\*\\*`abc` y**',
            1, 'abc', null, null, 'x **P Q**abc y', 0, 0],
        ['wrapper end keys spoiler', wrapper, [0], 5, 5, '||Z||',
            '**x `abc`\\|\\|Z\\|\\| y**',
            1, 'abc', null, null, 'x abc||Z|| y', 0, 0],
        ['list link start keys strike', listLink, [0, 'items', 0], 2, 2, '~~Z~~',
            '- [x \\~\\~Z\\~\\~`abc` y](https://e.com)',
            1, 'abc', 'x ~~Z~~abc y', 'https://e.com', null, 1, 0],
        ['quote link start keys underline', quoteLink, [0, 'children', 0], 2, 2, '__Z__',
            '> [x \\_\\_Z\\_\\_`abc` y](https://e.com)',
            1, 'abc', 'x __Z__abc y', 'https://e.com', null, 0, 1],
        ['link partial selection keys strike', link, [0], 2, 3, '~~Z~~',
            '[x \\~\\~Z\\~\\~`bc` y](https://e.com)',
            1, 'bc', 'x ~~Z~~bc y', 'https://e.com', null, 0, 0],
        ['link whole selection keys strong', link, [0], 2, 5, '**P**',
            '[x \\*\\*P\\*\\* y](https://e.com)',
            0, null, 'x **P** y', 'https://e.com', null, 0, 0],
        ['link whole selection keys link', link, [0], 2, 5, '[Z](https://x.com)',
            '[x \\[Z\\](https://x.com) y](https://e.com)',
            0, null, 'x [Z](https://x.com) y', 'https://e.com', null, 0, 0],
        ['nested partial selection keys underline', nestedLink, [0], 2, 3, '__Z__',
            '**[x \\_\\_Z\\_\\_`bc` y](https://e.com)**',
            1, 'bc', 'x __Z__bc y', 'https://e.com', 'x __Z__bc y', 0, 0],
        ['wrapper partial selection keys underline', wrapper, [0], 2, 3, '__Z__',
            '**x \\_\\_Z\\_\\_`bc` y**',
            1, 'bc', null, null, 'x __Z__bc y', 0, 0],
        ['wrapper whole selection keys enter', wrapper, [0], 2, 5, '**P\nQ**',
            '**x \\*\\*P Q\\*\\* y**',
            0, null, null, null, 'x **P Q** y', 0, 0],
        ['list partial selection keys enter', listLink, [0, 'items', 0], 2, 3, '**P\nQ**',
            '- [x \\*\\*P Q\\*\\*`bc` y](https://e.com)',
            1, 'bc', 'x **P Q**bc y', 'https://e.com', null, 1, 0],
        ['quote whole selection keys spoiler', quoteLink, [0, 'children', 0], 2, 5, '||Z||',
            '> [x \\|\\|Z\\|\\| y](https://e.com)',
            0, null, 'x ||Z|| y', 'https://e.com', null, 0, 1],
    ]) {
        let state = stateAt(source, path, start, path, end);
        state = {...state, selection: createSelection(
            createAnchor(path, start, 'inside-code'),
            createAnchor(path, end, start === end ? 'inside-code' : null),
        )};
        state = applyEscape(state);
        assertTrue(state.suppressedInline.includes('inline-code'), `${label} Escape`);
        const keyed = typePayload(state, payload);
        const bulk = insertText(state, payload);
        assertEqual(
            serializeDocument(keyed.document),
            serializeDocument(bulk.document),
            `${label} matches bulk insertion`,
        );
        assertEqual(
            keyed.selection.anchor.offset,
            bulk.selection.anchor.offset,
            `${label} caret matches bulk insertion`,
        );
        assertTypedState(label, keyed, expected, {
            codeCount,
            codeText,
            linkText,
            linkHref,
            strongText,
            listCount,
            quoteCount,
        });
    }

    let escaped = stateAt(link, [0], 2);
    escaped = {...escaped, selection: createSelection(
        createAnchor([0], 2, 'inside-code'),
        createAnchor([0], 2, 'inside-code'),
    )};
    escaped = applyEscape(escaped);
    let changed = insertText(escaped, '*');
    assertTrue(changed.literalInlineRun !== null);
    changed = updateSelection(changed, createAnchor([0], 5), createAnchor([0], 5));
    assertEqual(changed.literalInlineRun, null, 'caret change must clear the literal run');
    assertEqual(changed.suppressedInline.length, 0);

    let exited = insertText(escaped, '*');
    assertTrue(exited.literalInlineRun !== null);
    exited = applyEscape(exited);
    assertEqual(exited.literalInlineRun, null, 'Escape must exit the literal run');

    let shifted = insertText(escaped, '**P');
    shifted = insertLineBreak(shifted);
    shifted = insertText(shifted, 'Q**');
    assertEqual(
        assertRenderRoundTrip(shifted),
        '[x \\*\\*P Q\\*\\*`abc` y](https://e.com)',
        'Shift+Enter must flatten inside the literal run',
    );
}

export function testEscapeLiteralTypingRunWhitespaceBoundariesMatchBulkInsertion() {
    const typePayload = (state, payload) => {
        let next = state;
        for (const character of payload) {
            next = character === '\n'
                ? pressEnter(next)
                : insertText(next, character);
        }
        return next;
    };
    const assertBoundaryState = (label, state, expected, {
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
        assertEqual(assertRenderRoundTrip(state), expected, `${label} value`);
        assertEqual(state.suppressedInline.length, 0, `${label} suppression cleared`);
        assertTrue(state.literalInlineRun !== null, `${label} literal run active`);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.textContent, text, `${label} text`);
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, 1);
        assertEqual(
            rendered.querySelector('code.wysiwyg-inline-code')?.textContent,
            codeText,
            `${label} code text`,
        );
        assertEqual(rendered.querySelectorAll('a').length, linkText === null ? 0 : 1);
        assertEqual(rendered.querySelector('a a'), null, `${label} nested anchors`);
        if (linkText !== null) {
            assertEqual(rendered.querySelector('a')?.textContent, linkText, `${label} link text`);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), 'https://e.com');
        }
        assertEqual(rendered.querySelectorAll('strong').length, strongText === null ? 0 : 1);
        if (strongText !== null) {
            assertEqual(rendered.querySelector('strong')?.textContent, strongText);
        }
        assertEqual(rendered.querySelectorAll('em').length, emText === null ? 0 : 1);
        if (emText !== null) {
            assertEqual(rendered.querySelector('em')?.textContent, emText);
        }
        assertEqual(rendered.querySelectorAll('u').length, underlineText === null ? 0 : 1);
        if (underlineText !== null) {
            assertEqual(rendered.querySelector('u')?.textContent, underlineText);
        }
        assertEqual(rendered.querySelectorAll('s').length, strikeText === null ? 0 : 1);
        if (strikeText !== null) {
            assertEqual(rendered.querySelector('s')?.textContent, strikeText);
        }
        assertEqual(
            rendered.querySelectorAll('.wysiwyg-spoiler').length,
            spoilerText === null ? 0 : 1,
        );
        if (spoilerText !== null) {
            assertEqual(rendered.querySelector('.wysiwyg-spoiler')?.textContent, spoilerText);
        }
        assertEqual(rendered.querySelectorAll('ul, ol').length, listCount, `${label} lists`);
    };

    for (const [
        label,
        source,
        path,
        start,
        end,
        payload,
        expected,
        spec,
    ] of [
        ['heading Space P', '# `abc`', [0], 0, 0, ' P', '# P`abc`',
            {text: 'Pabc', codeText: 'abc'}],
        ['heading Enter P', '# `abc`', [0], 0, 0, '\nP', '# P`abc`',
            {text: 'Pabc', codeText: 'abc'}],
        ['subtext Space P', '-# `abc`', [0], 0, 0, ' P', '-# P`abc`',
            {text: 'Pabc', codeText: 'abc'}],
        ['list Space P', '- `abc`', [0, 'items', 0], 0, 0, ' P', '- P`abc`',
            {text: 'Pabc', codeText: 'abc', listCount: 1}],
        ['ordered Enter P', '1. `abc`', [0, 'items', 0], 0, 0, '\nP', '1. P`abc`',
            {text: 'Pabc', codeText: 'abc', listCount: 1}],
        ['nested list Space P', '- parent\n  - `abc`',
            [0, 'items', 0, 'lists', 0, 'items', 0], 0, 0, ' P',
            '- parent\n  - P`abc`',
            {text: 'parentPabc', codeText: 'abc', listCount: 2}],
        ['nested list Enter P', '- parent\n  - `abc`',
            [0, 'items', 0, 'lists', 0, 'items', 0], 0, 0, '\nP',
            '- parent\n  - P`abc`',
            {text: 'parentPabc', codeText: 'abc', listCount: 2}],
        ['heading bold start Space P', '# **`abc`**', [0], 0, 0, ' P',
            '# **P`abc`**',
            {text: 'Pabc', codeText: 'abc', strongText: 'Pabc'}],
        ['heading link bold start Space P', '# [**`abc`**](https://e.com)', [0], 0, 0, ' P',
            '# [ **P`abc`**](https://e.com)',
            {text: ' Pabc', codeText: 'abc', linkText: ' Pabc', strongText: 'Pabc'}],
        ['wrapper strong start Space P', '**`abc`**', [0], 0, 0, ' P',
            ' **P`abc`**',
            {text: ' Pabc', codeText: 'abc', strongText: 'Pabc'}],
        ['wrapper strong end P Space Q', '**`abc`**', [0], 3, 3, 'P Q',
            '**`abc`P Q**',
            {text: 'abcP Q', codeText: 'abc', strongText: 'abcP Q'}],
        ['wrapper strong end P Enter Q', '**`abc`**', [0], 3, 3, 'P\nQ',
            '**`abc`P Q**',
            {text: 'abcP Q', codeText: 'abc', strongText: 'abcP Q'}],
        ['wrapper underline end P Space Q', '__`abc`__', [0], 3, 3, 'P Q',
            '__`abc`P Q__',
            {text: 'abcP Q', codeText: 'abc', underlineText: 'abcP Q'}],
        ['wrapper strike start Space P', '~~`abc`~~', [0], 0, 0, ' P',
            ' ~~P`abc`~~',
            {text: ' Pabc', codeText: 'abc', strikeText: 'Pabc'}],
        ['wrapper spoiler end P Enter Q', '||`abc`||', [0], 3, 3, 'P\nQ',
            '||`abc`P Q||',
            {text: 'abcP Q', codeText: 'abc', spoilerText: 'abcP Q'}],
        ['link strong end P Space Q', '[**`abc`**](https://e.com)', [0], 3, 3, 'P Q',
            '[**`abc`P Q**](https://e.com)',
            {text: 'abcP Q', codeText: 'abc', linkText: 'abcP Q', strongText: 'abcP Q'}],
        ['link label end P Space Q', '[x `abc`](https://e.com)', [0], 5, 5, 'P Q',
            '[x `abc`P Q](https://e.com)',
            {text: 'x abcP Q', codeText: 'abc', linkText: 'x abcP Q'}],
        ['emphasis selection Space P', '*x `abc`*', [0], 4, 5, ' P',
            '*x `ab` P*',
            {text: 'x ab P', codeText: 'ab', emText: 'x ab P'}],
        ['strong selection Enter P', '**x `abc`**', [0], 4, 5, '\nP',
            '**x `ab` P**',
            {text: 'x ab P', codeText: 'ab', strongText: 'x ab P'}],
        ['link selection Space P', '[x `abc` y](https://e.com)', [0], 2, 3, ' P',
            '[x  P`bc` y](https://e.com)',
            {text: 'x  Pbc y', codeText: 'bc', linkText: 'x  Pbc y'}],
    ]) {
        let state = stateAt(source, path, start, path, end);
        state = {...state, selection: createSelection(
            createAnchor(path, start, 'inside-code'),
            createAnchor(path, end, start === end ? 'inside-code' : null),
        )};
        state = applyEscape(state);
        const keyed = typePayload(state, payload);
        const bulk = insertText(state, payload);
        assertEqual(
            serializeDocument(keyed.document),
            serializeDocument(bulk.document),
            `${label} matches bulk insertion`,
        );
        assertEqual(
            keyed.selection.anchor.offset,
            bulk.selection.anchor.offset,
            `${label} caret matches bulk insertion`,
        );
        assertBoundaryState(label, keyed, expected, spec);
    }
}

export function testEscapeLiteralTypingRunRemapsCaretAfterLeadingTrim() {
    const typePayload = (state, payload) => {
        let next = state;
        for (const character of payload) {
            next = character === '\n'
                ? pressEnter(next)
                : insertText(next, character);
        }
        return next;
    };
    const escapedState = (source, path, start = 0, end = start) => {
        let state = stateAt(source, path, start, path, end);
        state = {...state, selection: createSelection(
            createAnchor(path, start, 'inside-code'),
            createAnchor(path, end, start === end ? 'inside-code' : null),
        )};
        state = applyEscape(state);
        assertTrue(state.suppressedInline.includes('inline-code'));
        return state;
    };
    const assertCaretOutsideCode = (label, state, path, offset) => {
        assertEqual(state.selection.anchor.path.join(','), path.join(','), `${label} path`);
        assertEqual(state.selection.anchor.offset, offset, `${label} offset`);
        assertEqual(state.selection.anchor.affinity ?? null, null, `${label} affinity`);
        assertEqual(activeFormatting(state).inline['inline-code'], false, `${label} toolbar`);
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
    for (const [label, source, path] of blockStarts) {
        for (const [kind, payload] of [['Space', ' '], ['Enter', '\n']]) {
            const textLabel = `${label} Escape ${kind} alone`;
            let state = typePayload(escapedState(source, path), payload);
            assertEqual(assertRenderRoundTrip(state), source, `${textLabel} value`);
            assertCaretOutsideCode(textLabel, state, path, 0);
            const back = deleteBackward(state);
            assertEqual(assertRenderRoundTrip(back), source, `${textLabel} Backspace`);
            assertEqual(back.literalInlineRun, null, `${textLabel} Backspace run ended`);
            assertCaretOutsideCode(`${textLabel} Backspace`, back, path, 0);
            const forward = deleteForward(state);
            assertEqual(assertRenderRoundTrip(forward), source, `${textLabel} Delete`);
            assertEqual(forward.literalInlineRun, null, `${textLabel} Delete run ended`);
            assertCaretOutsideCode(`${textLabel} Delete`, forward, path, 0);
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
        const state = typePayload(escapedState(source, path), payload);
        assertEqual(assertRenderRoundTrip(state), expected, `${label} value`);
        assertCaretOutsideCode(label, state, path, 1);
        assertTrue(state.literalInlineRun !== null, `${label} literal run active`);
        const back = deleteBackward(state);
        assertEqual(assertRenderRoundTrip(back), afterBackspace, `${label} Backspace`);
        assertEqual(back.literalInlineRun, null, `${label} Backspace run ended`);
        assertCaretOutsideCode(`${label} Backspace`, back, path, 0);
        const forward = deleteForward(state);
        assertEqual(assertRenderRoundTrip(forward), expected, `${label} Delete`);
        assertEqual(forward.literalInlineRun, null, `${label} Delete run ended`);
        assertCaretOutsideCode(`${label} Delete`, forward, path, 1);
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
        const state = typePayload(escapedState(source, path, 0, 1), payload);
        assertEqual(assertRenderRoundTrip(state), expected, `${label} value`);
        assertCaretOutsideCode(label, state, path, 1);
        const back = deleteBackward(state);
        assertEqual(assertRenderRoundTrip(back), afterBackspace, `${label} Backspace`);
        assertEqual(back.literalInlineRun, null, `${label} Backspace run ended`);
        assertCaretOutsideCode(`${label} Backspace`, back, path, 0);
        const forward = deleteForward(state);
        assertEqual(assertRenderRoundTrip(forward), expected, `${label} Delete`);
        assertEqual(forward.literalInlineRun, null, `${label} Delete run ended`);
        assertCaretOutsideCode(`${label} Delete`, forward, path, 1);
    }

    for (const [label, source, path] of [
        ['heading selection Space alone', '# `abc`', [0]],
        ['list selection Space alone', '- `abc`', [0, 'items', 0]],
    ]) {
        const state = typePayload(escapedState(source, path, 0, 1), ' ');
        const expected = source.replace('abc', 'bc');
        assertEqual(assertRenderRoundTrip(state), expected, `${label} value`);
        assertCaretOutsideCode(label, state, path, 0);
        const back = deleteBackward(state);
        assertEqual(assertRenderRoundTrip(back), expected, `${label} Backspace`);
        assertEqual(back.literalInlineRun, null, `${label} Backspace run ended`);
        const forward = deleteForward(state);
        assertEqual(assertRenderRoundTrip(forward), expected, `${label} Delete`);
        assertEqual(forward.literalInlineRun, null, `${label} Delete run ended`);
        assertCaretOutsideCode(`${label} Delete`, forward, path, 0);
    }
}

export function testLiteralTypingRunEndsOnDeleteAndClearsWhitespaceOnlyRuns() {
    const typePayload = (state, payload) => {
        let next = state;
        for (const character of payload) {
            next = character === '\n'
                ? pressEnter(next)
                : insertText(next, character);
        }
        return next;
    };
    const escapedAt = (source, path, start = 0, end = start) => {
        let state = createEditorState(source);
        state = {...state, selection: createSelection(
            createAnchor(path, start, 'inside-code'),
            createAnchor(path, end, start === end ? 'inside-code' : null),
        )};
        state = applyEscape(state);
        assertTrue(state.suppressedInline.includes('inline-code'), 'Escape suppresses inline code');
        return state;
    };
    const assertOutsideCode = (label, state, path, offset) => {
        assertEqual(state.selection.anchor.path.join(','), path.join(','), `${label} path`);
        assertEqual(state.selection.anchor.offset, offset, `${label} offset`);
        assertEqual(state.selection.anchor.affinity ?? null, null, `${label} affinity`);
        assertEqual(activeFormatting(state).inline['inline-code'], false, `${label} toolbar`);
    };
    const assertRunEnded = (label, state) => {
        assertEqual(state.literalInlineRun, null, `${label} literal run ended`);
        assertEqual(state.suppressedInline.length, 0, `${label} suppression cleared`);
        assertEqual(state.pendingInline.length, 0, `${label} pending inline cleared`);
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

    for (const block of blocks) {
        for (const [kind, payload] of [['Space', ' '], ['Enter', '\n']]) {
            for (const [key, clear] of [['Backspace', deleteBackward], ['Delete', deleteForward]]) {
                const label = `${block.label} Escape ${kind} ${key}`;
                const state = typePayload(escapedAt(block.source, block.path), payload);
                assertEqual(assertRenderRoundTrip(state), block.source, `${label} whitespace value`);
                assertTrue(state.literalInlineRun !== null, `${label} run active`);
                assertEqual(state.literalInlineRun.visible, false, `${label} whitespace trimmed`);
                assertOutsideCode(label, state, block.path, 0);
                const cleared = clear(state);
                assertRunEnded(label, cleared);
                assertEqual(assertRenderRoundTrip(cleared), block.source, `${label} raw unchanged`);
                assertOutsideCode(`${label} cleared`, cleared, block.path, 0);
                const typed = typePayload(cleared, '**P**');
                assertEqual(assertRenderRoundTrip(typed), block.expectedP, `${label} markdown value`);
                assertRunEnded(`${label} markdown`, typed);
                assertOutsideCode(`${label} markdown`, typed, block.path, 1);
            }
        }
    }

    for (const block of blocks) {
        for (const [key, clear] of [['Backspace', deleteBackward], ['Delete', deleteForward]]) {
            const label = `${block.label} selection Space ${key}`;
            const state = typePayload(escapedAt(block.source, block.path, 0, 1), ' ');
            const rest = block.source.replace('`abc`', '`bc`');
            assertEqual(assertRenderRoundTrip(state), rest, `${label} value`);
            assertTrue(state.literalInlineRun !== null, `${label} run active`);
            assertEqual(state.literalInlineRun.visible, false, `${label} whitespace trimmed`);
            assertOutsideCode(label, state, block.path, 0);
            const cleared = clear(state);
            assertRunEnded(label, cleared);
            assertEqual(assertRenderRoundTrip(cleared), rest, `${label} raw unchanged`);
            assertOutsideCode(`${label} cleared`, cleared, block.path, 0);
            const expected = block.label === 'wrapper heading'
                ? '# **P****`bc`**'
                : block.source.replace('`abc`', '**P**`bc`');
            const typed = typePayload(cleared, '**P**');
            assertEqual(assertRenderRoundTrip(typed), expected, `${label} markdown value`);
            assertRunEnded(`${label} markdown`, typed);
            assertOutsideCode(`${label} markdown`, typed, block.path, 1);
        }
    }

    let linkState = escapedAt('[x `abc` y](https://e.com)', [0], 5, 5);
    assertEqual(linkState.selection.anchor.offset, 5, 'link code end offset');
    assertEqual(linkState.selection.anchor.affinity, 'inside-code', 'link code end affinity');
    linkState = insertText(linkState, 'Z');
    assertEqual(
        assertRenderRoundTrip(linkState),
        '[x `abc`Z y](https://e.com)',
        'link visible literal value',
    );
    assertTrue(linkState.literalInlineRun !== null, 'link literal run active');
    assertOutsideCode('link visible literal', linkState, [0], 6);
    const linkDeleted = deleteForward(linkState);
    assertRunEnded('link Delete', linkDeleted);
    assertEqual(
        assertRenderRoundTrip(linkDeleted),
        '[x `abc`Zy](https://e.com)',
        'link Delete value',
    );
    assertOutsideCode('link Delete', linkDeleted, [0], 6);
    const linkDeletedRender = document.createElement('div');
    linkDeletedRender.append(render(linkDeleted.document));
    assertEqual(linkDeletedRender.querySelectorAll('a').length, 1, 'link preserved after Delete');
    assertEqual(linkDeletedRender.querySelector('a')?.getAttribute('href'), 'https://e.com');
    assertEqual(linkDeletedRender.querySelector('a')?.textContent, 'x abcZy');
    assertEqual(linkDeletedRender.querySelector('code.wysiwyg-inline-code')?.textContent, 'abc');
    const linkTyped = typePayload(linkDeleted, '**B**');
    assertEqual(
        assertRenderRoundTrip(linkTyped),
        '[x `abc`Z**B**y](https://e.com)',
        'link markdown after Delete',
    );
    assertRunEnded('link markdown after Delete', linkTyped);

    const linkBackState = insertText(
        escapedAt('[x `abc` y](https://e.com)', [0], 5, 5),
        'Z',
    );
    const linkBack = deleteBackward(linkBackState);
    assertRunEnded('link Backspace', linkBack);
    assertEqual(assertRenderRoundTrip(linkBack), '[x `abc` y](https://e.com)', 'link Backspace value');
    assertOutsideCode('link Backspace', linkBack, [0], 5);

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
        let state = escapedAt(source, path, 3, 3);
        state = insertText(state, 'Z');
        assertTrue(state.literalInlineRun !== null, `${label} run active`);
        const deleted = deleteForward(state);
        assertRunEnded(label, deleted);
        assertEqual(assertRenderRoundTrip(deleted), expected, `${label} Delete value`);
        assertOutsideCode(label, deleted, path, 4);
    }
}

export function testWordDeletionEndsLiteralRunAndClearsWhitespaceOnlyRuns() {
    const typePayload = (state, payload) => {
        let next = state;
        for (const character of payload) {
            next = character === '\n'
                ? pressEnter(next)
                : insertText(next, character);
        }
        return next;
    };
    const escapedAt = (source, path, start = 0, end = start) => {
        let state = createEditorState(source);
        state = {...state, selection: createSelection(
            createAnchor(path, start, 'inside-code'),
            createAnchor(path, end, start === end ? 'inside-code' : null),
        )};
        state = applyEscape(state);
        assertTrue(state.suppressedInline.includes('inline-code'), 'Escape suppresses inline code');
        return state;
    };
    const assertOutsideCode = (label, state, path, offset) => {
        assertEqual(state.selection.anchor.path.join(','), path.join(','), `${label} path`);
        assertEqual(state.selection.anchor.offset, offset, `${label} offset`);
        assertEqual(state.selection.anchor.affinity ?? null, null, `${label} affinity`);
        assertEqual(activeFormatting(state).inline['inline-code'], false, `${label} toolbar`);
    };
    const assertRunEnded = (label, state) => {
        assertEqual(state.literalInlineRun, null, `${label} literal run ended`);
        assertEqual(state.suppressedInline.length, 0, `${label} suppression cleared`);
        assertEqual(state.pendingInline.length, 0, `${label} pending inline cleared`);
    };
    const assertCodeText = (label, state, codeText) => {
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(
            rendered.querySelector('code.wysiwyg-inline-code')?.textContent ?? null,
            codeText,
            `${label} code text`,
        );
    };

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

    for (const block of blocks) {
        for (const [kind, payload] of [['Space', ' '], ['Enter', '\n']]) {
            for (const [keyLabel, clear] of [
                ['Backspace', deleteWordBackward],
                ['Delete', deleteWordForward],
            ]) {
                const label = `${block.label} Escape ${kind} word ${keyLabel}`;
                const state = typePayload(escapedAt(block.source, block.path), payload);
                assertEqual(assertRenderRoundTrip(state), block.source, `${label} whitespace value`);
                assertTrue(state.literalInlineRun !== null, `${label} run active`);
                assertEqual(state.literalInlineRun.visible, false, `${label} whitespace trimmed`);
                assertOutsideCode(label, state, block.path, 0);
                const cleared = clear(state);
                assertRunEnded(label, cleared);
                assertEqual(assertRenderRoundTrip(cleared), block.source, `${label} raw unchanged`);
                assertOutsideCode(`${label} cleared`, cleared, block.path, 0);
                const typed = typePayload(cleared, '**P**');
                assertEqual(assertRenderRoundTrip(typed), block.expectedP, `${label} markdown value`);
                assertRunEnded(`${label} markdown`, typed);
                assertOutsideCode(`${label} markdown`, typed, block.path, 1);
                assertCodeText(`${label} markdown`, typed, 'abc');
            }
        }
    }

    for (const block of blocks) {
        for (const [keyLabel, clear] of [
            ['Backspace', deleteWordBackward],
            ['Delete', deleteWordForward],
        ]) {
            const label = `${block.label} selection Space word ${keyLabel}`;
            const state = typePayload(escapedAt(block.source, block.path, 0, 1), ' ');
            const rest = block.source.replace('`abc`', '`bc`');
            assertEqual(assertRenderRoundTrip(state), rest, `${label} value`);
            assertTrue(state.literalInlineRun !== null, `${label} run active`);
            assertEqual(state.literalInlineRun.visible, false, `${label} whitespace trimmed`);
            assertOutsideCode(label, state, block.path, 0);
            const cleared = clear(state);
            assertRunEnded(label, cleared);
            assertEqual(assertRenderRoundTrip(cleared), rest, `${label} raw unchanged`);
            assertOutsideCode(`${label} cleared`, cleared, block.path, 0);
            const expected = block.label === 'wrapper heading'
                ? '# **P****`bc`**'
                : block.source.replace('`abc`', '**P**`bc`');
            const typed = typePayload(cleared, '**P**');
            assertEqual(assertRenderRoundTrip(typed), expected, `${label} markdown value`);
            assertRunEnded(`${label} markdown`, typed);
            assertOutsideCode(`${label} markdown`, typed, block.path, 1);
            assertCodeText(`${label} markdown`, typed, 'bc');
        }
    }

    for (const block of blocks) {
        const mid = block.source.replace('`abc`', 'P`abc`');
        const state = typePayload(escapedAt(block.source, block.path), 'P');
        assertEqual(assertRenderRoundTrip(state), mid, `${block.label} leading P value`);
        assertTrue(state.literalInlineRun !== null, `${block.label} leading P run active`);
        assertEqual(state.literalInlineRun.visible, true, `${block.label} leading P visible`);
        assertOutsideCode(`${block.label} leading P`, state, block.path, 1);

        const backward = deleteWordBackward(state);
        assertRunEnded(`${block.label} leading P Backspace`, backward);
        assertEqual(assertRenderRoundTrip(backward), block.source, `${block.label} leading P Backspace value`);
        assertOutsideCode(`${block.label} leading P Backspace`, backward, block.path, 0);
        const typedBackward = typePayload(backward, '**B**');
        assertEqual(
            assertRenderRoundTrip(typedBackward),
            block.expectedP.replace('P', 'B'),
            `${block.label} leading P Backspace markdown`,
        );
        assertRunEnded(`${block.label} leading P Backspace markdown`, typedBackward);
        assertCodeText(`${block.label} leading P Backspace markdown`, typedBackward, 'abc');

        const forward = deleteWordForward(state);
        assertRunEnded(`${block.label} leading P Delete`, forward);
        assertEqual(
            assertRenderRoundTrip(forward),
            block.leadingForward,
            `${block.label} leading P Delete value`,
        );
        assertOutsideCode(`${block.label} leading P Delete`, forward, block.path, 1);
        const typedForward = typePayload(forward, '**B**');
        assertEqual(
            assertRenderRoundTrip(typedForward),
            block.leadingForwardTyped,
            `${block.label} leading P Delete markdown`,
        );
        assertRunEnded(`${block.label} leading P Delete markdown`, typedForward);
    }

    for (const block of blocks) {
        const mid = block.source.replace('`abc`', '`abc`Z');
        const state = typePayload(escapedAt(block.source, block.path, 3, 3), 'Z');
        assertEqual(assertRenderRoundTrip(state), mid, `${block.label} trailing Z value`);
        assertTrue(state.literalInlineRun !== null, `${block.label} trailing Z run active`);
        assertEqual(state.literalInlineRun.visible, true, `${block.label} trailing Z visible`);
        assertOutsideCode(`${block.label} trailing Z`, state, block.path, 4);

        const forward = deleteWordForward(state);
        assertRunEnded(`${block.label} trailing Z Delete`, forward);
        assertEqual(assertRenderRoundTrip(forward), mid, `${block.label} trailing Z Delete value`);
        assertOutsideCode(`${block.label} trailing Z Delete`, forward, block.path, 4);
        assertCodeText(`${block.label} trailing Z Delete`, forward, 'abc');
        if (block.label !== 'wrapper heading') {
            const typedForward = typePayload(forward, '**B**');
            assertEqual(
                assertRenderRoundTrip(typedForward),
                `${mid}**B**`,
                `${block.label} trailing Z Delete markdown`,
            );
            assertRunEnded(`${block.label} trailing Z Delete markdown`, typedForward);
        }

        const backward = deleteWordBackward(state);
        assertRunEnded(`${block.label} trailing Z Backspace`, backward);
        assertEqual(
            assertRenderRoundTrip(backward),
            block.emptyMarker,
            `${block.label} trailing Z Backspace value`,
        );
        assertOutsideCode(`${block.label} trailing Z Backspace`, backward, block.path, 0);
    }

    {
        const state = typePayload(escapedAt('`abc`', [0], 3, 3), 'Z');
        assertEqual(assertRenderRoundTrip(state), '`abc`Z', 'paragraph trailing Z value');
        assertOutsideCode('paragraph trailing Z', state, [0], 4);
        const forward = deleteWordForward(state);
        assertRunEnded('paragraph trailing Z Delete', forward);
        assertEqual(assertRenderRoundTrip(forward), '`abc`Z', 'paragraph trailing Z Delete value');
        assertOutsideCode('paragraph trailing Z Delete', forward, [0], 4);
        assertCodeText('paragraph trailing Z Delete', forward, 'abc');
        const typed = typePayload(forward, '**B**');
        assertEqual(assertRenderRoundTrip(typed), '`abc`Z**B**', 'paragraph trailing Z markdown');
        assertRunEnded('paragraph trailing Z markdown', typed);
        const rendered = document.createElement('div');
        rendered.append(render(typed.document));
        assertEqual(rendered.querySelector('strong')?.textContent, 'B');
    }

    {
        const source = '[x y `abc`](https://e.com)';
        const state = typePayload(escapedAt(source, [0], 7, 7), 'Z');
        assertEqual(
            assertRenderRoundTrip(state),
            '[x y `abc`Z](https://e.com)',
            'link container trailing Z value',
        );
        assertOutsideCode('link container trailing Z', state, [0], 8);
        const forward = deleteWordForward(state);
        assertRunEnded('link container trailing Z Delete', forward);
        assertEqual(
            assertRenderRoundTrip(forward),
            '[x y `abc`Z](https://e.com)',
            'link container trailing Z Delete value',
        );
        assertOutsideCode('link container trailing Z Delete', forward, [0], 8);
        assertCodeText('link container trailing Z Delete', forward, 'abc');
        const typedForward = typePayload(forward, '**B**');
        assertEqual(
            assertRenderRoundTrip(typedForward),
            '[x y `abc`Z**B**](https://e.com)',
            'link container trailing Z Delete markdown',
        );
        assertRunEnded('link container trailing Z Delete markdown', typedForward);
        const renderedForward = document.createElement('div');
        renderedForward.append(render(typedForward.document));
        assertEqual(renderedForward.querySelectorAll('a').length, 1);
        assertEqual(renderedForward.querySelector('a')?.getAttribute('href'), 'https://e.com');
        assertEqual(renderedForward.querySelector('a')?.textContent, 'x y abcZB');
        assertEqual(renderedForward.querySelector('strong')?.textContent, 'B');

        const backward = deleteWordBackward(state);
        assertRunEnded('link container trailing Z Backspace', backward);
        assertEqual(
            assertRenderRoundTrip(backward),
            '[x y ](https://e.com)',
            'link container trailing Z Backspace value',
        );
        assertOutsideCode('link container trailing Z Backspace', backward, [0], 4);
        const typedBackward = typePayload(backward, '**B**');
        assertEqual(
            assertRenderRoundTrip(typedBackward),
            '[x y **B**](https://e.com)',
            'link container trailing Z Backspace markdown',
        );
        const renderedBackward = document.createElement('div');
        renderedBackward.append(render(typedBackward.document));
        assertEqual(renderedBackward.querySelectorAll('a').length, 1);
        assertEqual(renderedBackward.querySelector('a')?.getAttribute('href'), 'https://e.com');
        assertEqual(renderedBackward.querySelector('a')?.textContent, 'x y B');
    }
}

export function testTypingAtEndPreservesUntouchedEscapesAndIntrawordUnderscores() {
    let state = stateAt('*italic* and __under__ and a_b_c', [0], 31);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '*italic* and __under__ and a_b_cX');
}

export function testArrowsStaySourcePrefixPreservedAndRenderArrows() {
    let state = createEditorState('-> arrow');
    assertEqual(serializeDocument(state.document), '-> arrow');
    const container = document.createElement('div');
    container.append(render(state.document));
    assertEqual(container.textContent, '→ arrow');
    state = insertText({...state, selection: createSelection(createAnchor([0], 8), createAnchor([0], 8))}, '!');
    assertEqual(serializeDocument(state.document), '-> arrow!');
}

export function testEnterSplitsAndConvertsMarkdownLines() {
    let state = stateAt('hello', [0], 5);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), 'hello\n\n');
    assertEqual(state.document.blocks.length, 2);
    state = insertText(state, 'world');
    assertEqual(serializeDocument(state.document), 'hello\n\nworld');

    state = stateAt('mid', [0], 1);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), 'm\n\nid');
    assertEqual(state.selection.anchor.path[0], 1);

    state = stateAt('a', [0], 0);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '\n\na');
    assertEqual(state.selection.anchor.path[0], 0);

    state = stateAt('- first item', [0, 'items', 0], 10);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '- first item\n- ');
    assertEqual(state.document.blocks[0].items.length, 2);
    state = insertText(state, 'second');
    assertEqual(serializeDocument(state.document), '- first item\n- second');

    state = stateAt('1. first', [0, 'items', 0], 5);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '1. first\n2. ');
    state = insertText(state, 'second');
    assertEqual(serializeDocument(state.document), '1. first\n2. second');

    state = stateAt('# Headline', [0], 10);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '# Headline\n\n');
    assertEqual(state.document.blocks[0].type, 'heading');
}

export function testShiftEnterInsertSoftBreak() {
    let state = stateAt('hello world', [0], 5);
    state = insertLineBreak(state);
    assertEqual(serializeDocument(state.document), 'hello\n world');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].inline[1].type, 'break');
    state = insertText(state, 'big');
    assertEqual(serializeDocument(state.document), 'hello\nbig world');

    state = stateAt('- one', [0, 'items', 0], 3);
    state = insertLineBreak(state);
    state = insertText(state, 'line');
    assertEqual(serializeDocument(state.document), '- one\n  line');
}

export function testBackspaceAndDeleteBoundaries() {
    let state = stateAt('abc', [0], 2);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), 'ac');
    assertEqual(state.selection.anchor.offset, 1);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), 'a');

    state = stateAt('one\n\ntwo', [1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), 'onetwo');
    assertEqual(state.selection.anchor.path[0], 0);
    assertEqual(state.selection.anchor.offset, 3);

    state = stateAt('one\n\ntwo', [0], 3);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), 'onetwo');
    assertEqual(state.selection.anchor.offset, 3);

    state = stateAt('- item\n\nafter', [1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- itemafter');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');

    state = stateAt('- one\n- ', [0, 'items', 1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- one');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');
    assertEqual(state.selection.anchor.offset, 3);

    state = stateAt('- one\n  two', [0, 'items', 0], 4);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- onetwo');
}

export function testInlineToolbarFormattingToggleAndSelection() {
    let state = stateAt('hello world', [0], 6, [0], 11);
    state = applyCommand(state, 'bold');
    assertEqual(serializeDocument(state.document), 'hello **world**');
    assertEqual(activeFormatting(state).inline.bold, true);
    state = applyCommand(state, 'bold');
    assertEqual(serializeDocument(state.document), 'hello world');

    state = stateAt('hello world', [0], 0, [0], 5);
    state = applyCommand(state, 'italic');
    assertEqual(serializeDocument(state.document), '*hello* world');
    state = applyCommand(state, 'underline');
    assertEqual(serializeDocument(state.document), '__*hello*__ world');
    state = applyCommand(state, 'strikethrough');
    assertEqual(serializeDocument(state.document), '~~__*hello*__~~ world');
    state = applyCommand(state, 'spoiler');
    assertEqual(serializeDocument(state.document), '||~~__*hello*__~~|| world');
    state = applyCommand(state, 'inline-code');
    assertEqual(serializeDocument(state.document), '`hello` world');

    state = stateAt('a b c', [0], 4, [0], 5);
    state = applyCommand(state, 'bold');
    assertEqual(serializeDocument(state.document), 'a b **c**');

    state = stateAt('**bold** rest', [0], 0, [0], 4);
    state = applyCommand(state, 'bold');
    assertEqual(serializeDocument(state.document), 'bold rest');
}

export function testMultiBlockInlineFormatting() {
    let state = stateAt('one\n\ntwo', [0], 0, [1], 3);
    state = applyCommand(state, 'bold');
    assertEqual(serializeDocument(state.document), '**one**\n\n**two**');
    state = applyCommand(state, 'bold');
    assertEqual(serializeDocument(state.document), 'one\n\ntwo');
}

export function testBlockCommandsAndNestedListConversion() {
    let state = stateAt('Title', [0], 5);
    state = applyCommand(state, 'heading');
    assertEqual(serializeDocument(state.document), '# Title');
    assertEqual(activeFormatting(state).block.heading, true);
    state = applyCommand(state, 'heading');
    assertEqual(serializeDocument(state.document), 'Title');

    state = stateAt('- one\n- two', [0, 'items', 0], 3, [0, 'items', 1], 3);
    state = applyCommand(state, 'ordered-list');
    assertEqual(serializeDocument(state.document), '1. one\n2. two');
    state = applyCommand(state, 'bullet-list');
    assertEqual(serializeDocument(state.document), '- one\n- two');

    state = stateAt('- one\n  - nested\n- two', [0, 'items', 0, 'lists', 0, 'items', 0], 3);
    state = applyCommand(state, 'ordered-list');
    assertEqual(serializeDocument(state.document), '- one\n  1. nested\n- two');

    state = stateAt('quoted', [0], 6);
    state = applyCommand(state, 'blockquote');
    assertEqual(serializeDocument(state.document), '> quoted\n\n');
    assertTrue(activeFormatting(state).block.blockquote === true);

    state = stateAt('const x = 1;', [0], 12);
    state = applyCommand(state, 'code-block');
    assertEqual(serializeDocument(state.document), '```\nconst x = 1;\n```\n\n');
    assertEqual(serializeDocument(state.document), '```\nconst x = 1;\n```\n\n');
    assertTrue(activeFormatting(state).block['code-block'] === true);

    state = stateAt('above', [0], 5);
    state = applyCommand(state, 'horizontal-rule');
    assertEqual(serializeDocument(state.document), 'above\n\n---\n\n');
}

export function testEscapeSuppressesInlineAndBlockFormatting() {
    let state = stateAt('hello **bold**', [0], 6, [0], 10);
    assertEqual(activeFormatting(state).inline.bold, true);
    state = applyEscape(state);
    assertEqual(serializeDocument(state.document), 'hello **bold**');
    assertEqual(activeFormatting(state).inline.bold, false);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'hello X');

    state = stateAt('# Title', [0], 7);
    assertEqual(activeFormatting(state).block.heading, true);
    state = applyEscape(state);
    assertEqual(serializeDocument(state.document), '# Title');
    assertEqual(activeFormatting(state).block.heading, false);
    state = insertText(state, 'plain');
    assertEqual(serializeDocument(state.document), '# Title\n\nplain');

    state = stateAt('quoted', [0], 6);
    state = applyCommand(state, 'blockquote');
    state = applyEscape(state);
    state = insertText(state, 'after');
    assertEqual(serializeDocument(state.document), '> quoted\n\nafter');
}

export function testMaxLengthIsAtomicForTypingPasteAndCommands() {
    let state = createEditorState('', {maxLength: 5});
    state = insertText(state, '12345');
    assertEqual(serializeDocument(state.document), '12345');
    state = insertText(state, '6');
    assertEqual(serializeDocument(state.document), '12345');
    state = pasteMarkdown(state, 'abcdef');
    assertEqual(serializeDocument(state.document), '12345');

    state = createEditorState('abc', {maxLength: 5});
    state = {...state, selection: createSelection(createAnchor([0], 0), createAnchor([0], 3))};
    const before = state;
    const rejected = applyCommand(state, 'bold');
    assertTrue(rejected === before, 'rejected toolbar commands must leave the state unchanged');
    assertEqual(serializeDocument(rejected.document), 'abc');
    assertEqual(state.selection.anchor.offset, 0);
    assertEqual(state.selection.focus.offset, 3);

    let exact = createEditorState('abc', {maxLength: 9});
    exact = {...exact, selection: createSelection(createAnchor([0], 1), createAnchor([0], 2))};
    exact = applyCommand(exact, 'bold');
    assertEqual(serializeDocument(exact.document), 'a**b**c');
}

export function testCopyCutPasteAndTrailingNewline() {
    let state = stateAt('**bold** text', [0], 0, [0], 4);
    const copied = copySelection(state);
    assertEqual(copied.markdown, '**bold**');
    assertEqual(copied.plain, 'bold');
    assertFalse(copied.markdown.includes('\u200b'));
    assertFalse(copied.plain.includes('\u200b'));

    const pasted = pasteMarkdown(createEditorState(''), '**bold** text');
    assertEqual(serializeDocument(pasted.document), '**bold** text');
    assertEqual(pasted.document.blocks[0].inline[0].type, 'strong');

    const trailing = pasteMarkdown(createEditorState(''), 'bold\n');
    assertEqual(serializeDocument(trailing.document), 'bold\n');
    assertEqual(trailing.document.blocks.length, 1);

    const multiBlock = pasteMarkdown(createEditorState(''), '# H\n\n- a\n- b\n');
    assertEqual(serializeDocument(multiBlock.document), '# H\n\n- a\n- b\n');
    assertEqual(multiBlock.document.blocks.length, 2);

    const cutState = stateAt('hello **world**', [0], 6, [0], 13);
    const cut = cutSelection(cutState);
    assertEqual(serializeDocument(cut.state.document), 'hello ');
    assertEqual(cut.markdown, '**world**');

    const outside = stateAt('**bold**', [0], 0, [0], 4);
    assertEqual(selectionToMarkdown(outside.document, outside.selection), '**bold**');
    assertEqual(selectionToPlainText(outside.document, outside.selection), 'bold');

    let inlinePasteState = stateAt('hello world', [0], 5);
    inlinePasteState = pasteMarkdown(inlinePasteState, ' **bold**');
    assertEqual(inlinePasteState.document.blocks[0].inline.some((node) => node.type === 'strong'), true);
}

export function testPasteAtCaretAndSelectionReplacement() {
    let state = stateAt('one two', [0], 4);
    state = pasteMarkdown(state, '**three**');
    assertEqual(serializeDocument(state.document), 'one **three**two');
    assertTrue(state.document.blocks[0].inline.some((node) => node.type === 'strong'));

    state = stateAt('hello world', [0], 0, [0], 5);
    state = pasteMarkdown(state, 'hi');
    assertEqual(serializeDocument(state.document), 'hi world');
}

export function testUndoRedoAfterLiveMarkdownAndCommands() {
    let state = createEditorState('');
    for (const character of '**bold**') {
        state = insertText(state, character);
    }
    state = {...state, selection: createSelection(createAnchor([0], 0), createAnchor([0], 4))};
    state = applyCommand(state, 'italic');
    assertEqual(serializeDocument(state.document), '_**bold**_');
    state = undo(state);
    assertEqual(serializeDocument(state.document), '**bold**');
    state = undo(state);
    assertEqual(serializeDocument(state.document), '**bold*');
    state = redo(state);
    assertEqual(serializeDocument(state.document), '**bold**');
    state = redo(state);
    assertEqual(serializeDocument(state.document), '_**bold**_');
}

export function testAttachCanonicalEditorIntegratesControlAccessibilityAndEvents() {
    const field = document.createElement('div');
    field.className = 'field';
    const label = document.createElement('label');
    label.textContent = 'Description';
    const control = document.createElement('textarea');
    control.id = 'canonical-test-control';
    control.name = 'description';
    control.value = '';
    control.setAttribute('maxlength', '40');
    control.setAttribute('placeholder', 'Write something');
    const error = document.createElement('p');
    error.className = 'field-error';
    error.hidden = true;
    error.textContent = 'Too long.';
    label.setAttribute('for', control.id);
    field.append(label, control, error);
    document.body.append(field);
    const editor = attachCanonicalWysiwygEditor(control);
    try {
        assertTrue(editor.surface.getAttribute('contenteditable') === 'true');
        assertEqual(editor.surface.getAttribute('role'), 'textbox');
        assertEqual(editor.surface.getAttribute('aria-label'), 'Description');
        assertEqual(label.getAttribute('for'), editor.surface.id);
        assertTrue(control.classList.contains('wysiwyg-source'));
        assertEqual(control.getAttribute('aria-hidden'), 'true');
        assertEqual(editor.surface.getAttribute('maxlength'), '40');
        assertEqual(editor.surface.getAttribute('data-placeholder'), 'Write something');
        assertEqual(editor.surface.getAttribute('data-empty'), 'true');
        assertEqual(editor.toolbar.querySelector('[data-wysiwyg-command="bold"]') !== null, true);
        assertEqual(control.value, '');
        let inputEvents = 0;
        control.addEventListener('input', () => { inputEvents++; });

        editor.surface.focus();
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        const before = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertText',
            data: 'X',
        });
        editor.surface.dispatchEvent(before);
        assertTrue(before.defaultPrevented);
        assertEqual(control.value, 'X');
        assertEqual(inputEvents, 1);
        assertFalse(editor.surface.hasAttribute('data-empty'));
        editor.surface.dispatchEvent(new InputEvent('beforeinput', {
            bubbles: true, cancelable: true, inputType: 'insertText', data: '**bold**',
        }));
        assertEqual(control.value, 'X**bold**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

        control.setAttribute('aria-invalid', 'true');
        error.id = 'canonical-test-error';
        editor.syncValidation();
        assertEqual(editor.surface.getAttribute('aria-invalid'), 'true');
        assertTrue((editor.surface.getAttribute('aria-describedby') ?? '').includes('canonical-test-error'));

        editor.setValue('- ');
        assertEqual(control.value, '- ');
        assertEqual(editor.surface.querySelector('ul.wysiwyg-list li')?.textContent ?? '', '');
        editor.setValue('**bold** baseline');
        assertEqual(control.value, '**bold** baseline');
        editor.destroy();
        assertEqual(control.parentNode, field);
        assertFalse(control.classList.contains('wysiwyg-source'));
        assertEqual(label.getAttribute('for'), control.id);
        assertEqual(control.getAttribute('tabindex'), null);
    } finally {
        editor.destroy();
        field.remove();
    }
}

export function testDomBeforeInputTypingPasteAndClipboardEvents() {
    const control = document.createElement('textarea');
    control.value = '';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        for (const character of '**bold**') {
            const event = new InputEvent('beforeinput', {
                bubbles: true,
                cancelable: true,
                inputType: 'insertText',
                data: character,
            });
            editor.surface.dispatchEvent(event);
            assertTrue(event.defaultPrevented);
        }
        assertEqual(control.value, '**bold**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

        editor.setSelection(createAnchor([0], 0), createAnchor([0], 4));
        const copyClipboard = {
            data: {},
            setData(type, value) {
                this.data[type] = value;
            },
            getData(type) {
                return this.data[type] ?? '';
            },
        };
        const copyEvent = new Event('copy', {bubbles: true, cancelable: true});
        Object.defineProperty(copyEvent, 'clipboardData', {value: copyClipboard});
        editor.surface.dispatchEvent(copyEvent);
        assertTrue(copyEvent.defaultPrevented);
        assertEqual(copyClipboard.data['text/plain'], '**bold**');
        assertFalse(copyClipboard.data['text/plain'].includes('\u200b'));
        assertFalse(copyClipboard.data['text/markdown'].includes('\u200b'));

        const pasteEvent = new Event('paste', {bubbles: true, cancelable: true});
        Object.defineProperty(pasteEvent, 'clipboardData', {
            value: {
                getData(type) {
                    return type === 'text/plain' ? 'tail\n' : '';
                },
            },
        });
        editor.setSelection(createAnchor([0], 4), createAnchor([0], 4));
        editor.surface.dispatchEvent(pasteEvent);
        assertTrue(pasteEvent.defaultPrevented);
        assertEqual(control.value, '**bold**tail\n');

        const undoEvent = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'historyUndo',
        });
        editor.surface.dispatchEvent(undoEvent);
        assertTrue(undoEvent.defaultPrevented);
        assertEqual(control.value, '**bold**');
    } finally {
        editor.destroy();
        control.remove();
    }
}

export function testDomClipboardBeforeInputAndInputFallbackPaths() {
    const control = document.createElement('textarea');
    control.value = 'alpha beta';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    const transferWith = (entries) => {
        const transfer = new DataTransfer();
        for (const [type, value] of Object.entries(entries)) {
            transfer.setData(type, value);
        }
        return transfer;
    };
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 6), createAnchor([0], 10));
        const replacement = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertReplacementText',
            dataTransfer: transferWith({'text/plain': '**bold**'}),
        });
        editor.surface.dispatchEvent(replacement);
        assertTrue(replacement.defaultPrevented);
        assertEqual(control.value, 'alpha **bold**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

        editor.setSelection(createAnchor([0], 5), createAnchor([0], 5));
        const pasteInput = new InputEvent('input', {
            bubbles: true,
            inputType: 'insertFromPaste',
            dataTransfer: transferWith({'text/plain': ' and'}),
        });
        editor.surface.dispatchEvent(pasteInput);
        assertEqual(control.value, 'alpha and **bold**');

        const ctrlV = new KeyboardEvent('keydown', {
            key: 'v',
            ctrlKey: true,
            bubbles: true,
            cancelable: true,
        });
        editor.surface.dispatchEvent(ctrlV);
        assertFalse(ctrlV.defaultPrevented, 'Ctrl+V must remain available for native paste');
    } finally {
        editor.destroy();
        control.remove();
    }
}

export function testDomPasteFallsBackToPlainClipboardAndEventData() {
    const control = document.createElement('textarea');
    control.value = 'alpha';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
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
                    return type === 'text/plain' ? ' beta' : '';
                },
            },
        });
        editor.surface.dispatchEvent(pasteEvent);
        assertTrue(pasteEvent.defaultPrevented);
        assertEqual(control.value, 'alpha beta');

        const end = () => editor.serialize().length;
        editor.setSelection(createAnchor([0], end()), createAnchor([0], end()));
        const beforeInputPaste = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertFromPaste',
            data: ' **bold**',
        });
        editor.surface.dispatchEvent(beforeInputPaste);
        assertTrue(beforeInputPaste.defaultPrevented);
        assertEqual(control.value, 'alpha beta **bold**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

        editor.setSelection(createAnchor([0], end()), createAnchor([0], end()));
        const inputPaste = new InputEvent('input', {
            bubbles: true,
            inputType: 'insertFromPaste',
            data: '!',
        });
        editor.surface.dispatchEvent(inputPaste);
        assertEqual(control.value, 'alpha beta **bold**!');

        editor.setSelection(createAnchor([0], end()), createAnchor([0], end()));
        const dropInput = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertFromDrop',
            data: '?',
        });
        editor.surface.dispatchEvent(dropInput);
        assertTrue(dropInput.defaultPrevented);
        assertEqual(control.value, 'alpha beta **bold**!?');
    } finally {
        editor.destroy();
        control.remove();
    }
}


export function testDomNativePasteFallbackWithoutReadableClipboard() {
    const control = document.createElement('textarea');
    control.value = 'hello world';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    const unreadableTransfer = {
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
            Object.defineProperty(event, 'clipboardData', {value: unreadableTransfer});
        } else {
            Object.defineProperty(event, 'dataTransfer', {value: unreadableTransfer});
        }
        editor.surface.dispatchEvent(event);
        return event;
    };
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 11), createAnchor([0], 11));
        const pasteEvent = dispatch('paste');
        assertFalse(pasteEvent.defaultPrevented, 'unreadable clipboard must allow native paste');
        const beforeInput = dispatch('beforeinput', 'insertFromPaste');
        assertFalse(beforeInput.defaultPrevented, 'unreadable clipboard must allow native beforeinput');

        const paragraph = editor.surface.querySelector('p');
        const nativeStrong = document.createElement('strong');
        nativeStrong.textContent = ' Rich';
        paragraph.append(nativeStrong, document.createElement('br'), document.createTextNode('text'));
        const inputEvent = dispatch('input', 'insertFromPaste');
        assertFalse(inputEvent.defaultPrevented);
        assertEqual(control.value, 'hello world Rich\ntext');
        assertEqual(editor.surface.querySelector('strong'), null, 'native HTML marks must not survive as markup');
        assertTrue(editor.surface.innerHTML.includes('Rich<br data-wysiwyg-break="soft">text'));

        editor.setValue('hello world');
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 5));
        const replaceBefore = dispatch('beforeinput', 'insertFromPaste');
        assertFalse(replaceBefore.defaultPrevented);
        editor.surface.querySelector('p').textContent = '**bye** world';
        dispatch('input', 'insertFromPaste');
        assertEqual(control.value, '**bye** world');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bye');

        editor.setValue('plain');
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 5), createAnchor([0], 5));
        const beforeNoTransfer = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'insertFromPaste',
        });
        editor.surface.dispatchEvent(beforeNoTransfer);
        assertFalse(beforeNoTransfer.defaultPrevented);
        editor.surface.querySelector('p').append(document.createTextNode(' pasted'));
        const inputNoTransfer = new InputEvent('input', {
            bubbles: true,
            inputType: 'insertFromPaste',
        });
        editor.surface.dispatchEvent(inputNoTransfer);
        assertEqual(control.value, 'plain pasted');
    } finally {
        editor.destroy();
        control.remove();
    }
}


export function testDomNativePasteFallbackAcceptsBlockedAndEmptyTransferTypes() {
    const control = document.createElement('textarea');
    control.value = 'hello';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    const variants = [
        ['throwing types', () => ({
            get types() {
                throw new Error('Clipboard metadata blocked');
            },
            getData() {
                throw new Error('Clipboard access disabled');
            },
        })],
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
    try {
        for (const [label, makeTransfer] of variants) {
            for (const path of paths) {
                editor.setValue('hello');
                editor.surface.focus();
                editor.setSelection(createAnchor([0], 5), createAnchor([0], 5));
                const transfer = makeTransfer();
                if (path === 'paste') {
                    const pasteEvent = dispatch('paste', null, transfer);
                    assertFalse(pasteEvent.defaultPrevented, `${label} paste`);
                } else if (path === 'beforeinput') {
                    const beforeEvent = dispatch('beforeinput', 'insertFromPaste', transfer);
                    assertFalse(beforeEvent.defaultPrevented, `${label} beforeinput`);
                }
                editor.surface.querySelector('p').append(document.createTextNode(' pasted'));
                dispatch('input', 'insertFromPaste', transfer);
                assertEqual(control.value, 'hello pasted', `${label} ${path} input`);
            }
        }
        for (const types of [['text/html'], ['Files']]) {
            editor.setValue('hello');
            editor.surface.focus();
            editor.setSelection(createAnchor([0], 5), createAnchor([0], 5));
            const transfer = {
                types,
                getData(type) {
                    return type === 'text/html' ? '<img src=x>' : '';
                },
            };
            const pasteEvent = dispatch('paste', null, transfer);
            assertTrue(pasteEvent.defaultPrevented, `${types.join(',')} paste must stay blocked`);
            const beforeEvent = dispatch('beforeinput', 'insertFromPaste', transfer);
            assertTrue(beforeEvent.defaultPrevented, `${types.join(',')} beforeinput must stay blocked`);
            assertEqual(control.value, 'hello');
        }
    } finally {
        editor.destroy();
        control.remove();
    }
}


export function testNestedListBlockCommandsExtractSelectedItems() {
    const source = '- one\n  - nested a\n  - nested b\n- two';
    const nestedFirst = [0, 'items', 0, 'lists', 0, 'items', 0];
    const nestedSecond = [0, 'items', 0, 'lists', 0, 'items', 1];
    let state = stateAt(source, nestedFirst, 0, nestedSecond, 8);
    state = applyCommand(state, 'blockquote');
    assertEqual(serializeDocument(state.document), '- one\n\n> nested a\n>\n> nested b\n\n- two');
    assertEqual(parseDocument(serializeDocument(state.document)).blocks.length, 3);

    state = stateAt(source, nestedFirst, 0, nestedSecond, 8);
    state = applyCommand(state, 'code-block');
    assertEqual(serializeDocument(state.document), '- one\n\n```\nnested a\nnested b\n```\n\n- two');

    let caret = stateAt(source, nestedFirst, 3);
    caret = applyCommand(caret, 'ordered-list');
    assertEqual(serializeDocument(caret.document), '- one\n  1. nested a\n  2. nested b\n- two');
    caret = applyCommand(caret, 'bullet-list');
    assertEqual(serializeDocument(caret.document), '- one\n  - nested a\n  - nested b\n- two');
}

export function testMultiBlockAndNestedSelectionFormatting() {
    let state = stateAt(
        '> one\n>\n> two\n\n- alpha\n  - beta\n- gamma',
        [0, 'children', 0], 0,
        [1, 'items', 0, 'lists', 0, 'items', 0], 4,
    );
    state = applyCommand(state, 'bold');
    const raw = serializeDocument(state.document);
    assertTrue(raw.startsWith('> **one**'));
    assertTrue(raw.includes('> **two**'));
    assertTrue(raw.includes('- **alpha**'));
    assertTrue(raw.includes('  - **beta**'));
    assertTrue(raw.endsWith('- gamma'));
}

export function testBlockEscapePreservesFollowingTextAndReusesTrailingParagraph() {
    let state = stateAt('# Title\n\nafter', [0], 7);
    state = applyEscape(state);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '# Title\n\nX\n\nafter');

    state = stateAt('# Title\n\n', [0], 7);
    state = applyEscape(state);
    state = insertText(state, 'new');
    assertEqual(serializeDocument(state.document), '# Title\n\nnew');

    state = stateAt('> quoted', [0, 'children', 0], 6);
    state = applyEscape(state);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '> quoted\n\nX');

    state = stateAt('```\ncode\n```', [0], 4);
    state = applyEscape(state);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '```\ncode\n```\n\nX');

    state = stateAt('- item', [0, 'items', 0], 4);
    state = applyEscape(state);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '- item\n\nX');
}

export function testMaxLengthRejectedEditingAfterEscapePreservesPendingState() {
    let state = stateAt('# Title\n\naf', [0], 7);
    state = {...state, maxLength: 20};
    state = applyEscape(state);
    state = insertText(state, '1234567890');
    assertEqual(serializeDocument(state.document), '# Title\n\naf');
    assertEqual(activeFormatting(state).block.heading, false);
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 7);
    state = insertText(state, 'Z');
    assertEqual(serializeDocument(state.document), '# Title\n\nZ\n\naf');
}

export function testMultiBlockPasteAtCaretSplitsAndInsertsBlocks() {
    let state = stateAt('one two', [0], 4);
    state = pasteMarkdown(state, 'a\n\nb');
    const raw = serializeDocument(state.document);
    assertEqual(raw, 'one \n\na\n\nb\n\ntwo');
    assertEqual(state.selection.anchor.path[0], 2);
    assertEqual(state.selection.anchor.offset, 1);

    state = stateAt('hello', [0], 5);
    state = pasteMarkdown(state, '# Heading\n\n- item');
    assertEqual(serializeDocument(state.document), 'hello\n\n# Heading\n\n- item');
    assertEqual(state.document.blocks[1].type, 'heading');
    assertEqual(state.document.blocks[2].type, 'list');
}

export function testCopyMarkdownForListsQuotesAndMultiBlockSelections() {
    let state = stateAt('> quote\n\n- one\n- two', [0, 'children', 0], 0, [1, 'items', 1], 3);
    const copied = copySelection(state);
    assertEqual(copied.markdown, '> quote\n\n- one\n- two');
    assertFalse(copied.markdown.includes('\u200b'));

    const pasteState = pasteMarkdown(createEditorState(''), copied.markdown);
    assertEqual(serializeDocument(pasteState.document), '> quote\n\n- one\n- two');
    assertEqual(pasteState.document.blocks[0].type, 'blockquote');
    assertEqual(pasteState.document.blocks[1].type, 'list');
}

export function testCrossBlockSelectionDeletionAndReplacement() {
    let state = stateAt('one\n\ntwo', [0], 1, [1], 2);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'oXo');
    assertEqual(state.document.blocks.length, 1);

    state = stateAt('one\n\ntwo', [0], 1, [1], 2);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), 'oo');

    state = stateAt('one\n\ntwo', [0], 1, [1], 2);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), 'o\n\no');
}

export function testDomToolbarSelectionEscapeAndMaxlength() {
    const control = document.createElement('textarea');
    control.value = 'hello **bold**';
    control.setAttribute('maxlength', '30');
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 6), createAnchor([0], 10));
        assertEqual(editor.toolbar.querySelector('[data-wysiwyg-command="bold"]').getAttribute('aria-pressed'), 'true');
        const boldButton = editor.toolbar.querySelector('[data-wysiwyg-command="bold"]');
        const down = new MouseEvent('mousedown', {bubbles: true, cancelable: true});
        boldButton.dispatchEvent(down);
        assertTrue(down.defaultPrevented);
        boldButton.click();
        assertEqual(control.value, 'hello bold');
        assertEqual(editor.surface.querySelector('strong'), null);

        editor.setValue('# Title');
        editor.setSelection(createAnchor([0], 7), createAnchor([0], 7));
        assertEqual(editor.toolbar.querySelector('[data-wysiwyg-command="heading"]').getAttribute('aria-pressed'), 'true');
        editor.surface.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        assertEqual(editor.toolbar.querySelector('[data-wysiwyg-command="heading"]').getAttribute('aria-pressed'), 'false');
        assertEqual(control.value, '# Title');
        const before = new InputEvent('beforeinput', {
            bubbles: true, cancelable: true, inputType: 'insertText', data: 'plain',
        });
        editor.surface.dispatchEvent(before);
        assertEqual(control.value, '# Title\n\nplain');

        editor.setValue('abc');
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 3));
        assertEqual(control.value, 'abc');
        const bold = editor.toolbar.querySelector('[data-wysiwyg-command="bold"]');
        bold.click();
        assertEqual(control.value, '**abc**');
        editor.surface.dispatchEvent(new KeyboardEvent('keydown', {key: 'z', ctrlKey: true, bubbles: true, cancelable: true}));
        assertEqual(control.value, 'abc');
        editor.surface.dispatchEvent(new KeyboardEvent('keydown', {key: 'z', ctrlKey: true, shiftKey: true, bubbles: true, cancelable: true}));
        assertEqual(control.value, '**abc**');
    } finally {
        editor.destroy();
        control.remove();
    }
}

export function testDomCompositionCommitsThroughModel() {
    const control = document.createElement('textarea');
    control.value = '**bold** tail';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 4), createAnchor([0], 4));
        editor.surface.dispatchEvent(new CompositionEvent('compositionstart', {bubbles: true, data: ''}));
        editor.surface.dispatchEvent(new CompositionEvent('compositionupdate', {bubbles: true, data: 'にほ'}));
        editor.surface.dispatchEvent(new CompositionEvent('compositionend', {bubbles: true, data: '日本'}));
        assertEqual(control.value, '**bold日本** tail');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold日本');

        editor.setValue('- one');
        editor.setSelection(createAnchor([0, 'items', 0], 3), createAnchor([0, 'items', 0], 3));
        editor.surface.dispatchEvent(new CompositionEvent('compositionstart', {bubbles: true, data: ''}));
        editor.surface.dispatchEvent(new CompositionEvent('compositionend', {bubbles: true, data: '日本'}));
        assertEqual(control.value, '- one日本');
        assertEqual(editor.surface.querySelector('ul > li')?.textContent, 'one日本');
    } finally {
        editor.destroy();
        control.remove();
    }
}

export function testDomCutPasteAndDropSerialization() {
    const control = document.createElement('textarea');
    control.value = 'alpha **bold** omega';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 6), createAnchor([0], 10));
        const cutClipboard = {
            data: {},
            setData(type, value) { this.data[type] = value; },
            getData(type) { return this.data[type] ?? ''; },
        };
        const cutEvent = new Event('cut', {bubbles: true, cancelable: true});
        Object.defineProperty(cutEvent, 'clipboardData', {value: cutClipboard});
        editor.surface.dispatchEvent(cutEvent);
        assertTrue(cutEvent.defaultPrevented);
        assertEqual(control.value, 'alpha  omega');
        assertEqual(cutClipboard.data['text/plain'], '**bold**');
        assertFalse(cutClipboard.data['text/plain'].includes('\u200b'));

        editor.setSelection(createAnchor([0], 0), createAnchor([0], 6));
        const pasteEvent = new Event('paste', {bubbles: true, cancelable: true});
        Object.defineProperty(pasteEvent, 'clipboardData', {
            value: {
                getData(type) {
                    if (type === 'text/markdown') return cutClipboard.data['text/markdown'];
                    if (type === 'text/plain') return 'wrong plain';
                    return '';
                },
            },
        });
        editor.surface.dispatchEvent(pasteEvent);
        assertEqual(control.value, '**bold** omega');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'bold');

        editor.setValue('');
        const dropEvent = new Event('drop', {bubbles: true, cancelable: true});
        Object.defineProperty(dropEvent, 'dataTransfer', {
            value: {
                getData(type) {
                    return type === 'text/plain' ? 'dropped **text**' : '';
                },
            },
            'clientX': {value: 10},
            'clientY': {value: 10},
        });
        editor.surface.dispatchEvent(dropEvent);
        assertTrue(dropEvent.defaultPrevented);
        assertEqual(control.value, 'dropped **text**');
        assertEqual(editor.surface.querySelector('strong')?.textContent, 'text');

        const htmlOnlyDrop = new Event('drop', {bubbles: true, cancelable: true});
        Object.defineProperty(htmlOnlyDrop, 'dataTransfer', {
            value: {
                getData(type) {
                    return type === 'text/html' ? '<img src=x onerror=window.__dropXss=1>' : '';
                },
            },
        });
        editor.setValue('');
        editor.surface.dispatchEvent(htmlOnlyDrop);
        assertEqual(control.value, '');
        assertEqual(window.__dropXss, undefined);
    } finally {
        editor.destroy();
        control.remove();
    }
}


export function testMultiBlockHeadingAndSoftBreakBoundaries() {
    let state = stateAt('one\n\ntwo', [0], 0, [1], 3);
    state = applyCommand(state, 'heading');
    assertEqual(serializeDocument(state.document), '# one\n\n# two');
    state = applyCommand(state, 'heading');
    assertEqual(serializeDocument(state.document), 'one\n\ntwo');

    state = stateAt('hello **bold**', [0], 6);
    state = insertLineBreak(state);
    assertEqual(serializeDocument(state.document), 'hello \n**bold**');
    const reparsed = parseDocument(serializeDocument(state.document));
    assertEqual(serializeDocument(reparsed), serializeDocument(state.document));

    state = stateAt('a\nb', [0], 2);
    assertEqual(state.document.blocks[0].inline[1].type, 'break');
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), 'ab');
    assertEqual(state.selection.anchor.offset, 1);
}

export function testCrossSelectionInsideQuoteAndList() {
    let state = stateAt('> one\n>\n> two', [0, 'children', 0], 1, [0, 'children', 1], 2);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '> oXo');
    assertEqual(state.document.blocks.length, 1);

    state = stateAt('> one\n>\n> two', [0, 'children', 0], 1, [0, 'children', 1], 2);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '> oo');

    state = stateAt('- one\n- two', [0, 'items', 0], 1, [0, 'items', 1], 2);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '- oXo');

    // Backspace at the start of a paragraph after a quote must not cross the
    // blockquote boundary.
    state = stateAt('> quote\n\nafter', [1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '> quote\n\nafter');
}

export function testEnterInHeadingQuoteCodeAndListItems() {
    let state = stateAt('Heading', [0], 0);
    state = applyCommand(state, 'heading');
    state = stateAt('# Heading', [0], 2);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '# He\n\nading');
    assertEqual(state.document.blocks[0].type, 'heading');
    assertEqual(state.document.blocks[1].type, 'paragraph');

    state = stateAt('> quote', [0, 'children', 0], 5);
    state = pressEnter(state);
    state = insertText(state, 'next');
    assertEqual(serializeDocument(state.document), '> quote\n>\n> next');

    state = stateAt('```\ncode\n```', [0], 4);
    state = pressEnter(state);
    state = insertText(state, 'more');
    assertEqual(serializeDocument(state.document), '```\ncode\nmore\n```');

    state = stateAt('- ', [0, 'items', 0], 0);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '');
    assertEqual(state.document.blocks[0].type, 'paragraph');

    state = stateAt('- one\n- two', [0, 'items', 1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- onetwo');
    assertEqual(state.selection.anchor.offset, 3);

    state = stateAt('- one\n- two', [0, 'items', 0], 3);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), '- onetwo');
    assertEqual(state.selection.anchor.offset, 3);
}

export function testSingleBlockFullCopyPreservesSyntax() {
    let state = stateAt('> quote\n\nparagraph', [0, 'children', 0], 0, [0, 'children', 0], 5);
    let copied = copySelection(state);
    assertEqual(copied.markdown, '> quote');
    let pasted = pasteMarkdown(createEditorState(''), copied.markdown);
    assertEqual(serializeDocument(pasted.document), '> quote');

    state = stateAt('```js\ncode\n```\n\nparagraph', [0], 0, [0], 4);
    copied = copySelection(state);
    assertEqual(copied.markdown, '```js\ncode\n```');

    state = stateAt('- one\n- two\n\nparagraph', [0, 'items', 0], 0, [0, 'items', 1], 3);
    copied = copySelection(state);
    assertEqual(copied.markdown, '- one\n- two');
}

export function testPasteHostileTextRemainsSafeText() {
    const hostile = '<img src=x onerror="window.__controllerPasteXss=1"> **bold**';
    let state = stateAt('start ', [0], 6);
    state = pasteMarkdown(state, hostile);
    assertEqual(serializeDocument(state.document), `start ${hostile}`);
    assertEqual(window.__controllerPasteXss, undefined);
    const container = document.createElement('div');
    container.append(render(state.document));
    assertEqual(container.querySelector('img'), null);
    assertTrue(container.textContent.includes('<img src=x'));
    assertEqual(container.querySelector('strong')?.textContent, 'bold');
}

export function testShiftEnterAndBackspaceAfterFormattedSpansRoundTrip() {
    let state = stateAt('**bold** tail', [0], 4);
    state = insertLineBreak(state);
    assertEqual(serializeDocument(state.document), '**bold**\n**tail**'.replace('**tail**', ' tail'));
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '**bold** tail');

    state = stateAt('hello **bold**', [0], 6, [0], 10);
    const copied = copySelection(state);
    assertEqual(copied.markdown, '**bold**');
    state = pasteMarkdown(stateAt('x ', [0], 2), copied.markdown);
    assertEqual(serializeDocument(state.document), 'x **bold**');
}


export function testMultiBlockPasteInsideTopLevelListItem() {
    let state = stateAt('- one two', [0, 'items', 0], 3);
    state = pasteMarkdown(state, 'a\n\nb');
    assertEqual(serializeDocument(state.document), '- one\n\na\n\nb\n\n- two');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'list,paragraph,paragraph,list');

    state = stateAt('- one two', [0, 'items', 0], 7);
    state = pasteMarkdown(state, '**bold**');
    assertEqual(serializeDocument(state.document), '- one two**bold**');
}


export function testTypedMarkdownConversionFromParagraphUsesRemainingInline() {
    let state = stateAt('\\- first item', [0], 12);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '- first item\n- ');
    assertEqual(state.document.blocks[0].items[0].inline.some((node) => node.type === 'text' && node.text === 'first item'), true);

    state = stateAt('\\# Heading', [0], 9);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '# Heading\n\n');
    assertEqual(state.document.blocks[0].inline.some((node) => node.type === 'text' && node.text === 'Heading'), true);

    state = stateAt('1\\. first', [0], 8);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '1. first\n2. ');
}

export function testCrossTopLevelDeletionAcrossQuoteAndListContainers() {
    let state = stateAt('> one\n\ntwo', [0, 'children', 0], 1, [1], 2);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '> oX\n\no');
    assertEqual(parseDocument(serializeDocument(state.document)).blocks.length, 2);

    state = stateAt('- one\n\ntwo', [0, 'items', 0], 1, [1], 2);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- o\n\no');

    state = stateAt('- one\n- two\n\n> quote', [0, 'items', 0], 1, [1, 'children', 0], 4);
    state = insertText(state, 'X');
    assertTrue(serializeDocument(state.document).startsWith('- oX'));
    assertEqual(parseDocument(serializeDocument(state.document)).blocks.length, 2);
}

export function testNestedListToolbarToggleEnterAndBackspacePreserveNestedContent() {
    let state = stateAt('- one\n  - nested\n- two', [0, 'items', 0], 1);
    state = applyCommand(state, 'bullet-list');
    assertEqual(serializeDocument(state.document), 'one\n\n  - nested\n\ntwo');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 1);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'oXne\n\n  - nested\n\ntwo');

    state = stateAt('- one\n  - ', [0, 'items', 0, 'lists', 0, 'items', 0], 0);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '- one\n\n');
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 0);
    state = insertText(state, 'plain');
    assertEqual(serializeDocument(state.document), '- one\n\nplain');

    state = stateAt('- \n  - ', [0, 'items', 0, 'lists', 0, 'items', 0], 0);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '');
    assertEqual(state.document.blocks[0].type, 'paragraph');
    state = insertText(state, 'plain');
    assertEqual(serializeDocument(state.document), 'plain');

    state = stateAt('- one\n  - nested', [0, 'items', 0, 'lists', 0, 'items', 0], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- one\n- nested');
    assertEqual(state.selection.anchor.path.join(','), '0,items,1');
    assertEqual(state.selection.anchor.offset, 0);

    state = stateAt('- one\n  - ', [0, 'items', 0, 'lists', 0, 'items', 0], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- one');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');
    assertEqual(state.selection.anchor.offset, 3);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '- oneX');

    state = stateAt('- one\n  - a\n  - b', [0, 'items', 0, 'lists', 0, 'items', 1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- one\n  - ab');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0,lists,0,items,0');
    assertEqual(state.selection.anchor.offset, 1);

    state = stateAt('- one\n  - a\n  - b', [0, 'items', 0, 'lists', 0, 'items', 0], 1);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), '- one\n  - ab');
}

export function testEmptyNestedListItemBackspaceAndListExitCaretPlacement() {
    const nestedTwo = '0,items,0,lists,0,items,0';
    const nestedThree = '0,items,0,lists,0,items,0,lists,0,items,0';

    let state = stateAt('- one\n  - two\n  - ', [0, 'items', 0, 'lists', 0, 'items', 1], 0);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '- one\n  - two', 'direct Backspace document');
    assertEqual(state.selection.anchor.path.join(','), nestedTwo, 'direct Backspace caret path');
    assertEqual(state.selection.anchor.offset, 3, 'direct Backspace caret offset');

    state = stateAt('- one\n  - two\n  - ', [0, 'items', 0, 'lists', 0, 'items', 1], 0);
    state = pressEnter(state);
    assertEqual(assertRenderRoundTrip(state), '- one\n  - two\n\n', 'Enter leaves nested list');
    assertEqual(state.selection.anchor.path.join(','), '1', 'Enter caret path');
    assertEqual(state.selection.anchor.offset, 0, 'Enter caret offset');
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '- one\n  - two', 'Backspace after Enter document');
    assertEqual(state.selection.anchor.path.join(','), nestedTwo, 'Backspace after Enter caret path');
    assertEqual(state.selection.anchor.offset, 3, 'Backspace after Enter caret offset');

    state = stateAt(
        '- one\n  - two\n    - three\n    - ',
        [0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 1],
        0,
    );
    state = deleteBackward(state);
    assertEqual(
        assertRenderRoundTrip(state),
        '- one\n  - two\n    - three',
        'direct Backspace at level 3 document',
    );
    assertEqual(state.selection.anchor.path.join(','), nestedThree, 'direct Backspace at level 3 caret path');
    assertEqual(state.selection.anchor.offset, 5, 'direct Backspace at level 3 caret offset');

    state = stateAt(
        '- one\n  - two\n    - three\n    - ',
        [0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 1],
        0,
    );
    state = pressEnter(state);
    assertEqual(
        assertRenderRoundTrip(state),
        '- one\n  - two\n    - three\n\n',
        'Enter leaves level-3 list',
    );
    assertEqual(state.selection.anchor.path.join(','), '1', 'level-3 Enter caret path');
    state = deleteBackward(state);
    assertEqual(
        assertRenderRoundTrip(state),
        '- one\n  - two\n    - three',
        'Backspace after level-3 Enter document',
    );
    assertEqual(
        state.selection.anchor.path.join(','),
        nestedThree,
        'Backspace after level-3 Enter caret path',
    );
    assertEqual(state.selection.anchor.offset, 5, 'Backspace after level-3 Enter caret offset');

    state = stateAt(
        '- one\n  - two\n    - three\n  - ',
        [0, 'items', 0, 'lists', 0, 'items', 1],
        0,
    );
    state = deleteBackward(state);
    assertEqual(
        assertRenderRoundTrip(state),
        '- one\n  - two\n    - three',
        'Backspace after nested subtree document',
    );
    assertEqual(
        state.selection.anchor.path.join(','),
        nestedThree,
        'Backspace after nested subtree caret path',
    );
    assertEqual(state.selection.anchor.offset, 5, 'Backspace after nested subtree caret offset');

    state = stateAt('- one\n  - two\n\nafter', [1], 0);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '- one\n  - twoafter', 'merge paragraph into nested list');
    assertEqual(state.selection.anchor.path.join(','), nestedTwo, 'merge paragraph caret path');
    assertEqual(state.selection.anchor.offset, 3, 'merge paragraph caret offset');

    state = stateAt('- one\n  - two\n    - three\n\nafter', [1], 0);
    state = deleteBackward(state);
    assertEqual(
        assertRenderRoundTrip(state),
        '- one\n  - two\n    - threeafter',
        'merge paragraph into level-3 list',
    );
    assertEqual(state.selection.anchor.path.join(','), nestedThree, 'level-3 merge caret path');
    assertEqual(state.selection.anchor.offset, 5, 'level-3 merge caret offset');
}

export function testListIndentAndOutdentTransitions() {
    let state = stateAt('- one\n- two', [0, 'items', 1], 2);
    state = indentList(state);
    assertEqual(assertRenderRoundTrip(state), '- one\n  - two');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0,lists,0,items,0');
    assertEqual(state.selection.anchor.offset, 2);
    state = outdentList(state);
    assertEqual(assertRenderRoundTrip(state), '- one\n- two');
    assertEqual(state.selection.anchor.path.join(','), '0,items,1');
    assertEqual(state.selection.anchor.offset, 2);

    const topFirst = stateAt('- one\n- two', [0, 'items', 0], 1);
    assertTrue(indentList(topFirst) === topFirst, 'first list items have no previous sibling to nest under');
    const topLevel = stateAt('- one\n- two', [0, 'items', 1], 1);
    assertTrue(outdentList(topLevel) === topLevel, 'top-level list items have no parent list');

    let group = stateAt('- one\n- two\n- three', [0, 'items', 1], 1, [0, 'items', 2], 2);
    group = indentList(group);
    assertEqual(assertRenderRoundTrip(group), '- one\n  - two\n  - three');
    assertEqual(group.selection.anchor.path.join(','), '0,items,0,lists,0,items,0');
    assertEqual(group.selection.anchor.offset, 1);
    assertEqual(group.selection.focus.path.join(','), '0,items,0,lists,0,items,1');
    assertEqual(group.selection.focus.offset, 2);
    group = outdentList(group);
    assertEqual(assertRenderRoundTrip(group), '- one\n- two\n- three');
    assertEqual(group.selection.anchor.path.join(','), '0,items,1');
    assertEqual(group.selection.focus.path.join(','), '0,items,2');

    let mergedChildren = stateAt('- parent\n  - a\n- b', [0, 'items', 1], 1);
    mergedChildren = indentList(mergedChildren);
    assertEqual(assertRenderRoundTrip(mergedChildren), '- parent\n  - a\n  - b');

    let nested = stateAt(
        '- parent\n  - a\n    - a1\n  - b\n- next',
        [0, 'items', 0, 'lists', 0, 'items', 0],
        1,
    );
    nested = outdentList(nested);
    assertEqual(assertRenderRoundTrip(nested), '- parent\n- a\n  - a1\n  - b\n- next');
    assertEqual(nested.selection.anchor.path.join(','), '0,items,1');
    assertEqual(nested.selection.anchor.offset, 1);

    let middle = stateAt('- parent\n  - a\n  - b\n  - c', [0, 'items', 0, 'lists', 0, 'items', 1], 1);
    middle = outdentList(middle);
    assertEqual(assertRenderRoundTrip(middle), '- parent\n  - a\n- b\n  - c');

    let ordered = stateAt('1. one\n2. two', [0, 'items', 1], 1);
    ordered = indentList(ordered);
    assertEqual(assertRenderRoundTrip(ordered), '1. one\n  1. two');
    ordered = outdentList(ordered);
    assertEqual(assertRenderRoundTrip(ordered), '1. one\n2. two');

    let orderedMerge = stateAt('1. one\n  1. child\n2. two', [0, 'items', 1], 1);
    orderedMerge = indentList(orderedMerge);
    assertEqual(assertRenderRoundTrip(orderedMerge), '1. one\n  1. child\n  2. two');

    let orderedIndent = stateAt('1. one\n2. two\n3. three', [0, 'items', 1], 1);
    orderedIndent = indentList(orderedIndent);
    assertEqual(assertRenderRoundTrip(orderedIndent), '1. one\n  1. two\n2. three');

    let orderedGroup = stateAt(
        '1. one\n2. two\n3. three\n4. four',
        [0, 'items', 1],
        1,
        [0, 'items', 2],
        1,
    );
    orderedGroup = indentList(orderedGroup);
    assertEqual(
        assertRenderRoundTrip(orderedGroup),
        '1. one\n  1. two\n  2. three\n2. four',
    );

    let orderedOutdent = stateAt('1. one\n  1. child\n2. two', [0, 'items', 0, 'lists', 0, 'items', 0], 1);
    orderedOutdent = outdentList(orderedOutdent);
    assertEqual(assertRenderRoundTrip(orderedOutdent), '1. one\n2. child\n3. two');

    let orderedMiddle = stateAt(
        '1. one\n  1. a\n  2. b\n  3. c\n2. two',
        [0, 'items', 0, 'lists', 0, 'items', 1],
        1,
    );
    orderedMiddle = outdentList(orderedMiddle);
    assertEqual(
        assertRenderRoundTrip(orderedMiddle),
        '1. one\n  1. a\n2. b\n  1. c\n3. two',
    );

    let orderedChildren = stateAt(
        '1. one\n  1. a\n  2. b\n    1. bchild\n  3. c\n2. two',
        [0, 'items', 0, 'lists', 0, 'items', 1],
        1,
    );
    orderedChildren = outdentList(orderedChildren);
    assertEqual(
        assertRenderRoundTrip(orderedChildren),
        '1. one\n  1. a\n2. b\n  1. bchild\n  2. c\n3. two',
    );

    let mixedChildLists = stateAt('- parent\n  - a\n  1. b', [0, 'items', 0, 'lists', 0, 'items', 0], 1);
    mixedChildLists = outdentList(mixedChildLists);
    assertEqual(assertRenderRoundTrip(mixedChildLists), '- parent\n- a\n  1. b');

    let groupLater = stateAt(
        '- p\n  - a\n  - b\n  - c',
        [0, 'items', 0, 'lists', 0, 'items', 0],
        1,
        [0, 'items', 0, 'lists', 0, 'items', 1],
        1,
    );
    groupLater = outdentList(groupLater);
    assertEqual(assertRenderRoundTrip(groupLater), '- p\n- a\n- b\n  - c');

    let orderedChild = stateAt('1. one\n   - child', [0, 'items', 0, 'lists', 0, 'items', 0], 2);
    orderedChild = outdentList(orderedChild);
    assertEqual(assertRenderRoundTrip(orderedChild), '1. one\n2. child');

    let unorderedChild = stateAt('- one\n  1. child', [0, 'items', 0, 'lists', 0, 'items', 0], 2);
    unorderedChild = outdentList(unorderedChild);
    assertEqual(assertRenderRoundTrip(unorderedChild), '- one\n- child');

    let empty = stateAt('- one\n- ', [0, 'items', 1], 0);
    empty = indentList(empty);
    assertEqual(assertRenderRoundTrip(empty), '- one\n  - ');
    empty = outdentList(empty);
    assertEqual(assertRenderRoundTrip(empty), '- one\n- ');

    let quoted = stateAt('> - one\n> - two', [0, 'children', 0, 'items', 1], 1);
    quoted = indentList(quoted);
    assertEqual(assertRenderRoundTrip(quoted), '> - one\n>   - two');
    quoted = outdentList(quoted);
    assertEqual(assertRenderRoundTrip(quoted), '> - one\n> - two');
}

export function testListIndentRespectsMaxDepthAndUndoHistory() {
    let depthTwo = stateAt('- one\n  - two\n  - three', [0, 'items', 0, 'lists', 0, 'items', 1], 1);
    depthTwo = indentList(depthTwo);
    assertEqual(assertRenderRoundTrip(depthTwo), '- one\n  - two\n    - three');

    let depthThree = stateAt(
        '- one\n  - two\n    - three\n    - four',
        [0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 1],
        1,
    );
    assertTrue(indentList(depthThree) === depthThree, 'list nesting must stop at depth 3');

    let subtree = stateAt(
        '- one\n- two\n  - c\n    - d',
        [0, 'items', 1],
        0,
    );
    assertTrue(indentList(subtree) === subtree, 'moving a subtree past max depth must be rejected');

    let allowedSubtree = stateAt('- one\n- two\n  - c', [0, 'items', 1], 0);
    allowedSubtree = indentList(allowedSubtree);
    assertEqual(assertRenderRoundTrip(allowedSubtree), '- one\n  - two\n    - c');

    let state = stateAt('- one\n- two', [0, 'items', 1], 1);
    const moved = indentList(state);
    assertTrue(moved !== state);
    state = undo(moved);
    assertEqual(assertRenderRoundTrip(state), '- one\n- two');
    assertEqual(state.selection.anchor.path.join(','), '0,items,1');
    assertEqual(state.selection.anchor.offset, 1);
    state = redo(state);
    assertEqual(assertRenderRoundTrip(state), '- one\n  - two');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0,lists,0,items,0');
}

export function testCrossSelectionEditingThroughNestedListContainers() {
    const source = '- one\n  - nested\n- two';
    const nestedPath = [0, 'items', 0, 'lists', 0, 'items', 0];
    let state = stateAt(source, [0, 'items', 0], 1, nestedPath, 2);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '- oXsted\n- two');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');
    assertEqual(state.selection.anchor.offset, 2);

    state = stateAt(source, [0, 'items', 0], 1, nestedPath, 2);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- osted\n- two');

    state = stateAt(
        '- one\n  - nested\n    - deep\n- two',
        [0, 'items', 0],
        1,
        [0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 0],
        2,
    );
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '- oXep\n- two');
    assertEqual(parseDocument(serializeDocument(state.document)).blocks.length, 1);

    state = stateAt(source, nestedPath, 2, [0, 'items', 1], 1);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '- one\n  - neXwo');

    state = stateAt(source, [0, 'items', 0], 1, [0, 'items', 1], 1);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '- oXwo');
}

export function testMultiBlockPasteInsideNestedContainersAndTrailingNewline() {
    let state = stateAt('> quote', [0, 'children', 0], 5);
    state = pasteMarkdown(state, 'a\n\nb');
    assertEqual(serializeDocument(state.document), '> quote\n>\n> a\n>\n> b');
    assertEqual(state.selection.anchor.path.join(','), '0,children,2');
    assertEqual(state.selection.anchor.offset, 1);

    state = stateAt('- one\n  - nested\n- two', [0, 'items', 0, 'lists', 0, 'items', 0], 3);
    state = pasteMarkdown(state, 'a\n\nb');
    assertEqual(
        serializeDocument(state.document),
        '- one\n  - nes\n\na\n\nb\n\n- \n  - ted\n- two',
    );
    assertEqual(parseDocument(serializeDocument(state.document)).blocks.length, 4);

    state = stateAt('- one\n  - nested\n- two', [0, 'items', 0, 'lists', 0, 'items', 0], 6);
    state = pasteMarkdown(state, 'a\n\nb');
    assertEqual(serializeDocument(state.document), '- one\n  - nested\n\na\n\nb\n\n- two');
    assertEqual(parseDocument(serializeDocument(state.document)).blocks.length, 4);

    state = stateAt('x', [0], 1);
    state = pasteMarkdown(state, 'a\n\nb\n');
    assertEqual(serializeDocument(state.document), 'x\n\na\n\nb\n');
    assertEqual(state.selection.anchor.path[0], 2);
    assertEqual(state.selection.anchor.offset, 1);
}

export function testInlineCodeAndLinkTypingPreservesContainers() {
    let state = stateAt('`code`', [0], 2);
    assertEqual(activeFormatting(state).inline['inline-code'], true);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`coXde`');
    assertEqual(state.selection.anchor.offset, 3);

    state = stateAt('`code`', [0], 2);
    state = applyCommand(state, 'inline-code');
    assertEqual(activeFormatting(state).inline['inline-code'], false);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`co`X`de`');
    assertEqual(state.selection.anchor.offset, 3);

    state = stateAt('`code`', [0], 2);
    state = applyEscape(state);
    assertEqual(activeFormatting(state).inline['inline-code'], false);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '`co`X`de`');

    state = stateAt('ab', [0], 1);
    state = applyCommand(state, 'inline-code');
    assertEqual(activeFormatting(state).inline['inline-code'], true);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'a`X`b');
    assertEqual(state.selection.anchor.offset, 2);

    state = stateAt('ab', [0], 1);
    state = applyCommand(state, 'inline-code');
    state = insertText(state, '`');
    assertEqual(serializeDocument(state.document), 'a`` ` ``b');

    state = stateAt('\\`', [0], 0, [0], 1);
    state = applyCommand(state, 'inline-code');
    assertEqual(serializeDocument(state.document), '`` ` ``');
    assertEqual(parseDocument(serializeDocument(state.document)).blocks[0].inline[0].text, '`');

    state = stateAt('[link](https://e.test)', [0], 2);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '[liXnk](https://e.test)');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 3);

    state = stateAt('[**bo**ld](https://e.test)', [0], 1);
    assertEqual(activeFormatting(state).inline.bold, true);
}

export function testListEditingPreservesNestedItemChildren() {
    let state = stateAt('- a\n- b\n  - nested', [0, 'items', 1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- ab\n  - nested');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');

    state = stateAt('- a\n- b\n  - nested', [0, 'items', 0], 1);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), '- ab\n  - nested');

    state = stateAt('- a\n- \n  - nested\n- c', [0, 'items', 1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- a\n  - nested\n- c');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');
    assertEqual(state.selection.anchor.offset, 1);

    state = stateAt('- one\n  - child\n- two', [0, 'items', 0], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), 'one\n\n  - child\n\n- two');

    state = stateAt('- one\n  - child', [0, 'items', 0], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), 'one\n\n  - child');

    state = stateAt('- \n  - child', [0, 'items', 0], 0);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '  - child\n\n');
    assertEqual(state.selection.anchor.path.join(','), '1');
    state = insertText(state, 'plain');
    assertEqual(serializeDocument(state.document), '  - child\n\nplain');

    state = stateAt('- \n  - child', [0, 'items', 0], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '  - child');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');
    assertEqual(state.selection.anchor.offset, 0);
}

export function testBackwardBlockCommandsAndMultiListConversion() {
    const cases = [
        ['bullet-list', '- one\n- two'],
        ['ordered-list', '1. one\n2. two'],
        ['blockquote', '> one\n>\n> two\n\n'],
        ['code-block', '```\none\ntwo\n```\n\n'],
    ];
    for (const [command, expected] of cases) {
        let forward = stateAt('one\n\ntwo', [0], 1, [1], 2);
        forward = applyCommand(forward, command);
        assertEqual(
            serializeDocument(forward.document),
            expected,
            `${command} forward selection`,
        );
        let backward = stateAt('one\n\ntwo', [1], 2, [0], 1);
        backward = applyCommand(backward, command);
        assertEqual(
            serializeDocument(backward.document),
            expected,
            `${command} backward selection must match forward`,
        );
    }

    const source = '- one\n  - nested\n- two';
    const nestedPath = [0, 'items', 0, 'lists', 0, 'items', 0];
    let state = stateAt(source, nestedPath, 0, [0, 'items', 1], 3);
    state = applyCommand(state, 'ordered-list');
    assertEqual(serializeDocument(state.document), '1. one\n  1. nested\n2. two');

    state = stateAt(source, [0, 'items', 1], 3, nestedPath, 0);
    state = applyCommand(state, 'ordered-list');
    assertEqual(serializeDocument(state.document), '1. one\n  1. nested\n2. two');
}

export function testCrossSelectionEditingAcrossDeeperQuoteContainers() {
    let state = stateAt(
        '> - one\n>\n> two',
        [0, 'children', 0, 'items', 0],
        1,
        [0, 'children', 1],
        2,
    );
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '> - oX\n>\n> o');

    state = stateAt(
        '> - one\n>\n> two',
        [0, 'children', 0, 'items', 0],
        1,
        [0, 'children', 1],
        2,
    );
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '> - o\n>\n> o');

    state = stateAt(
        '> outer\n> > inner',
        [0, 'children', 0],
        2,
        [0, 'children', 1, 'children', 0],
        2,
    );
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), '> ouX\n>\n> > ner');

    state = stateAt(
        '> outer\n> > inner',
        [0, 'children', 0],
        2,
        [0, 'children', 1, 'children', 0],
        2,
    );
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '> ou\n>\n> > ner');
}

export function testBlockPasteTrailingQuoteAndCodeBlockDeleteForward() {
    let state = stateAt('> quote', [0, 'children', 0], 5);
    state = pasteMarkdown(state, 'a\n\nb\n');
    assertEqual(serializeDocument(state.document), '> quote\n>\n> a\n>\n> b\n');
    assertEqual(state.selection.anchor.path.join(','), '0,children,2');
    assertEqual(state.selection.anchor.offset, 1);

    const source = 'before\n\n```\ncode\n```';
    state = stateAt(source, [0], 6);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), 'beforecode');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 6);

    state = stateAt(source, [1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), 'beforecode');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 6);

    state = stateAt('- one', [0, 'items', 0], 3);
    state = insertLineBreak(state);
    state = insertText(state, '- two');
    assertEqual(serializeDocument(state.document), '- one\n  \\- two');
    assertEqual(parseDocument(serializeDocument(state.document)).blocks[0].items.length, 1);
}

export function testEditedSingleLineCodeBlocksRemainRoundTrippable() {
    let state = stateAt('```const x = 1;```', [0], 4);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '```\ncons\nt x = 1;\n```');
    let reparsed = parseDocument(serializeDocument(state.document));
    assertEqual(reparsed.blocks.length, 1);
    assertEqual(reparsed.blocks[0].type, 'codeBlock');
    assertEqual(reparsed.blocks[0].language, '');
    assertEqual(reparsed.blocks[0].content, 'cons\nt x = 1;');

    state = stateAt('```a```', [0], 1);
    state = pressEnter(state);
    assertEqual(serializeDocument(state.document), '```\na\n\n```');
    reparsed = parseDocument(serializeDocument(state.document));
    assertEqual(reparsed.blocks.length, 1);
    assertEqual(reparsed.blocks[0].type, 'codeBlock');
    assertEqual(reparsed.blocks[0].language, '');
    assertEqual(reparsed.blocks[0].content, 'a\n');
}

export function testDirtyLineStartsEscapeBulletsIndentationAndFences() {
    let state = stateAt('- one', [0, 'items', 0], 3);
    state = insertLineBreak(state);
    state = insertText(state, '* two');
    assertEqual(serializeDocument(state.document), '- one\n  \\* two');
    let reparsed = parseDocument(serializeDocument(state.document));
    assertEqual(reparsed.blocks.length, 1);
    assertEqual(reparsed.blocks[0].items.length, 1);
    assertEqual(reparsed.blocks[0].items[0].children.length, 0);

    state = stateAt('one', [0], 3);
    state = insertLineBreak(state);
    state = insertText(state, '    - two');
    assertEqual(serializeDocument(state.document), 'one\n    \\- two');
    reparsed = parseDocument(serializeDocument(state.document));
    assertEqual(reparsed.blocks.length, 1);
    assertEqual(reparsed.blocks[0].type, 'paragraph');

    state = stateAt('', [0], 0);
    state = insertText(state, '*');
    state = insertText(state, ' ');
    assertEqual(serializeDocument(state.document), '\\* ');
    assertEqual(state.document.blocks[0].type, 'paragraph');
    assertEqual(parseDocument(serializeDocument(state.document)).blocks[0].type, 'paragraph');

    state = stateAt('one', [0], 3);
    state = insertLineBreak(state);
    state = insertText(state, '```');
    state = insertLineBreak(state);
    state = insertText(state, 'b');
    state = insertLineBreak(state);
    state = insertText(state, '```');
    assertEqual(serializeDocument(state.document), 'one\n\\`\\`\\`\nb\n\\`\\`\\`');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].type, 'paragraph');
    reparsed = parseDocument(serializeDocument(state.document));
    assertEqual(reparsed.blocks.length, 1);
    assertEqual(reparsed.blocks[0].type, 'paragraph');
}

export function testLiveTypingConversionsForRuleAndFences() {
    let state = stateAt('', [0], 0);
    for (const character of '---') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), '---\n\n');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'hr,paragraph');
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 0);
    state = insertText(state, 'after');
    assertEqual(serializeDocument(state.document), '---\n\nafter');

    state = stateAt('abcd', [0], 2);
    for (const character of '---') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), 'ab\n\n---\n\ncd');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'paragraph,hr,paragraph');
    assertEqual(state.selection.anchor.path.join(','), '2');
    assertEqual(state.selection.anchor.offset, 0);

    state = stateAt('', [0], 0);
    for (const character of '```') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), '\\`\\`\\`');
    assertEqual(state.document.blocks[0].type, 'paragraph');
    state = insertLineBreak(state);
    for (const character of 'code') {
        state = insertText(state, character);
    }
    state = insertLineBreak(state);
    for (const character of '```') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), '```\ncode\n```\n\n');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'codeBlock,paragraph');
    assertEqual(state.document.blocks[0].content, 'code');
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 0);

    state = stateAt('', [0], 0);
    for (const character of '```code```') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), '```\ncode\n```\n\n');
    assertEqual(state.document.blocks[0].type, 'codeBlock');
    assertEqual(state.document.blocks[0].content, 'code');
    assertEqual(state.document.blocks[1].type, 'paragraph');

    state = stateAt('`code`', [0], 2);
    for (const character of '---') {
        state = insertText(state, character);
    }
    assertEqual(serializeDocument(state.document), '`co---de`');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].type, 'paragraph');
}

export function testTypingPreservesLoadedSoftAndHardBreakNodes() {
    const hardSource = 'line one' + '\\' + '\n' + 'line two';
    let state = stateAt(hardSource, [0], 3);
    assertEqual(state.document.blocks[0].inline[1].type, 'break');
    assertEqual(state.document.blocks[0].inline[1].kind, 'hard');
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'linXe one' + '\\' + '\n' + 'line two');
    let breaks = state.document.blocks[0].inline.filter((node) => node.type === 'break');
    assertEqual(breaks.length, 1);
    assertEqual(breaks[0].kind, 'hard');
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('br[data-wysiwyg-break="hard"]') !== null, true);
    assertFalse(rendered.textContent.includes('\\'));

    const hardList = '- line one' + '\\' + '\n  line two';
    let listState = stateAt(hardList, [0, 'items', 0], 3);
    assertEqual(listState.document.blocks[0].items[0].inline[1].type, 'break');
    assertEqual(listState.document.blocks[0].items[0].inline[1].kind, 'hard');
    listState = insertText(listState, 'X');
    assertEqual(
        serializeDocument(listState.document),
        '- linXe one' + '\\' + '\n  line two',
    );
    breaks = listState.document.blocks[0].items[0].inline
        .filter((node) => node.type === 'break');
    assertEqual(breaks.length, 1);
    assertEqual(breaks[0].kind, 'hard');
    rendered = document.createElement('div');
    rendered.append(render(listState.document));
    assertEqual(rendered.querySelector('li br[data-wysiwyg-break="hard"]') !== null, true);

    let softState = stateAt('a\nb', [0], 0);
    assertEqual(softState.document.blocks[0].inline[1].type, 'break');
    assertEqual(softState.document.blocks[0].inline[1].kind, 'soft');
    softState = insertText(softState, 'X');
    assertEqual(serializeDocument(softState.document), 'Xa\nb');
    const softBreaks = softState.document.blocks[0].inline
        .filter((node) => node.type === 'break');
    assertEqual(softBreaks.length, 1);
    assertEqual(softBreaks[0].kind, 'soft');
    rendered = document.createElement('div');
    rendered.append(render(softState.document));
    assertEqual(rendered.querySelector('br[data-wysiwyg-break="soft"]') !== null, true);

    let shifted = stateAt('hello', [0], 5);
    shifted = insertLineBreak(shifted);
    shifted = insertText(shifted, ' world');
    shifted = insertText(shifted, 'X');
    assertEqual(serializeDocument(shifted.document), 'hello\n worldX');
    assertEqual(
        shifted.document.blocks[0].inline.some((node) => node.type === 'break' && node.kind === 'soft'),
        true,
    );
}

export function testInlineFormattingAcrossLineBreaksRoundTrips() {
    let state = stateAt('ab', [0], 1);
    state = insertLineBreak(state);
    state = {
        ...state,
        selection: createSelection(createAnchor([0], 0), createAnchor([0], 3)),
    };
    state = applyCommand(state, 'bold');
    assertEqual(serializeDocument(state.document), '**a**\n**b**');
    let reparsed = parseDocument(serializeDocument(state.document));
    assertEqual(reparsed.blocks.length, 1);
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(
        [...rendered.querySelectorAll('strong')].map((node) => node.textContent).join('|'),
        'a|b',
    );
    assertFalse(rendered.textContent.includes('**'));
    assertEqual(rendered.querySelector('br[data-wysiwyg-break="soft"]') !== null, true);
    state = applyCommand(state, 'bold');
    assertEqual(serializeDocument(state.document), 'a\nb');

    const hardSource = 'a' + '\\' + '\n' + 'b';
    let hard = stateAt(hardSource, [0], 0, [0], 3);
    hard = applyCommand(hard, 'bold');
    assertEqual(serializeDocument(hard.document), '**a**' + '\\' + '\n' + '**b**');
    reparsed = parseDocument(serializeDocument(hard.document));
    assertEqual(reparsed.blocks.length, 1);
    assertEqual(reparsed.blocks[0].inline.some((node) => node.type === 'break' && node.kind === 'hard'), true);
    rendered = document.createElement('div');
    rendered.append(render(hard.document));
    assertEqual(
        [...rendered.querySelectorAll('strong')].map((node) => node.textContent).join('|'),
        'a|b',
    );
    assertFalse(rendered.textContent.includes('**'));
    assertEqual(rendered.querySelector('br[data-wysiwyg-break="hard"]') !== null, true);

    state = stateAt('ab', [0], 1);
    state = insertLineBreak(state);
    state = {
        ...state,
        selection: createSelection(createAnchor([0], 0), createAnchor([0], 3)),
    };
    state = applyCommand(state, 'inline-code');
    assertEqual(serializeDocument(state.document), '`a`\n`b`');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(
        [...rendered.querySelectorAll('code.wysiwyg-inline-code')]
            .map((node) => node.textContent).join('|'),
        'a|b',
    );
    assertFalse(rendered.textContent.includes('`'));

    hard = stateAt(hardSource, [0], 0, [0], 3);
    hard = applyCommand(hard, 'inline-code');
    assertEqual(serializeDocument(hard.document), '`a`' + '\\' + '\n' + '`b`');
    rendered = document.createElement('div');
    rendered.append(render(hard.document));
    assertEqual(
        [...rendered.querySelectorAll('code.wysiwyg-inline-code')]
            .map((node) => node.textContent).join('|'),
        'a|b',
    );
    assertFalse(rendered.textContent.includes('`'));
}

export function testMixedInlineFormattingMergesAndRoundTrips() {
    let state = stateAt('**ab**cd', [0], 1, [0], 4);
    state = applyCommand(state, 'bold');
    assertEqual(assertRenderRoundTrip(state), '**abcd**');
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelectorAll('strong').length, 1);
    assertEqual(rendered.querySelector('strong')?.textContent, 'abcd');

    state = stateAt('**ab**cd', [0], 0, [0], 4);
    state = applyCommand(state, 'italic');
    assertEqual(assertRenderRoundTrip(state), '_**ab**cd_');
    rendered = document.createElement('div');
    rendered.append(render(parseDocument(serializeDocument(state.document))));
    assertEqual(rendered.querySelector('em strong')?.textContent, 'ab');
    assertEqual(rendered.querySelector('em')?.textContent, 'abcd');

    state = stateAt('**a**\nb', [0], 0, [0], 3);
    state = applyCommand(state, 'bold');
    assertEqual(assertRenderRoundTrip(state), '**a**\n**b**');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(
        [...rendered.querySelectorAll('strong')].map((node) => node.textContent).join('|'),
        'a|b',
    );
    assertFalse(serializeDocument(state.document).includes('****'));

    state = stateAt('**ab**cd', [0], 0, [0], 3);
    state = applyCommand(state, 'bold');
    assertEqual(assertRenderRoundTrip(state), '**abc**d');

    state = stateAt('*ab*', [0], 0, [0], 2);
    state = applyCommand(state, 'bold');
    assertEqual(assertRenderRoundTrip(state), '***ab***');

    state = stateAt('**a**\nb', [0], 0, [0], 3);
    state = applyCommand(state, 'italic');
    assertEqual(assertRenderRoundTrip(state), '_**a**_\n*b*');

    state = stateAt('__ab__cd', [0], 0, [0], 4);
    state = applyCommand(state, 'italic');
    assertEqual(assertRenderRoundTrip(state), '*__ab__cd*');
}

export function testCodeBlockBoundaryDeleteForwardAndBackwardMergeContent() {
    let state = stateAt('```\ncode\n```\n\nnext', [0], 4);
    state = deleteForward(state);
    assertEqual(assertRenderRoundTrip(state), '```\ncodenext\n```');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].content, 'codenext');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 4);

    state = stateAt('```\ncode\n```\n\n# Head', [0], 4);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), '```\ncodeHead\n```');

    state = stateAt('```\ncode\n```\n\n-# Note', [0], 4);
    state = deleteForward(state);
    assertEqual(serializeDocument(state.document), '```\ncodeNote\n```');

    state = stateAt('```\na\n```\n\n```\nb\n```', [0], 1);
    state = deleteForward(state);
    assertEqual(assertRenderRoundTrip(state), '```\nab\n```');

    state = stateAt('```\ncode\n```\n\nnext', [1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '```\ncodenext\n```');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 4);

    state = stateAt('```\na\n```\n\n```\nb\n```', [1], 0);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '```\nab\n```');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 1);
}

export function testCodeBlockCommandPreservesUnselectedBlocksAndQuoteSelection() {
    let state = stateAt('hello world', [0], 0, [0], 5);
    state = applyCommand(state, 'code-block');
    assertEqual(assertRenderRoundTrip(state), '```\nhello world\n```\n\n');
    assertEqual(state.document.blocks[0].content, 'hello world');

    state = stateAt('one\n\ntwo', [0], 1, [1], 2);
    state = applyCommand(state, 'code-block');
    assertEqual(assertRenderRoundTrip(state), '```\none\ntwo\n```\n\n');
    assertEqual(state.document.blocks[0].content, 'one\ntwo');

    state = stateAt('> before\n>\n> ```\n> code\n> ```', [0, 'children', 1], 2);
    state = applyCommand(state, 'code-block');
    assertEqual(assertRenderRoundTrip(state), '> before\n>\n> code');
    assertEqual(state.selection.anchor.path.join(','), '0,children,1');
    assertEqual(state.selection.anchor.offset, 0);

    state = stateAt('> outer\n>\n> > ```\n> > code\n> > ```', [0, 'children', 1, 'children', 0], 2);
    state = applyCommand(state, 'code-block');
    assertEqual(assertRenderRoundTrip(state), '> outer\n>\n> > code');
    assertEqual(state.selection.anchor.path.join(','), '0,children,1,children,0');
    assertEqual(state.selection.anchor.offset, 0);
}

export function testOrphanedBreakNodesAreTrimmedAtBlockBoundaries() {
    let state = stateAt('a', [0], 1);
    state = insertLineBreak(state);
    for (const character of '---') {
        state = insertText(state, character);
    }
    assertEqual(assertRenderRoundTrip(state), 'a\n\n---\n\n');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'paragraph,hr,paragraph');

    state = stateAt('a' + '\\' + '\n' + 'b', [0], 2);
    for (const character of '---') {
        state = insertText(state, character);
    }
    assertEqual(assertRenderRoundTrip(state), 'a\n\n---\n\nb');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'paragraph,hr,paragraph');

    state = stateAt('a\nb', [0], 1);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), 'b');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 0);

    state = stateAt('a\nb', [0], 2);
    state = deleteForward(state);
    assertEqual(assertRenderRoundTrip(state), 'a');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 1);

    state = stateAt('a\nb\n\nc', [0], 2, [1], 1);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), 'a');
}

export function testPasteNormalizesCrLfCrTrailingNewlines() {
    for (const suffix of ['\n', '\r\n', '\r']) {
        let state = stateAt('a', [0], 1);
        state = pasteMarkdown(state, `b${suffix}`);
        assertEqual(serializeDocument(state.document), 'ab\n');
        assertEqual(state.document.suffix, '\n');
    }

    let state = stateAt('x', [0], 1);
    state = pasteMarkdown(state, 'a\r\n\r\nb\r\n');
    assertEqual(assertRenderRoundTrip(state), 'x\n\na\n\nb\n');
    assertEqual(state.document.suffix, '\n');

    state = createEditorState('');
    state = pasteMarkdown(state, 'b\r\n');
    assertEqual(serializeDocument(state.document), 'b\n');
    assertEqual(state.document.suffix, '\n');
}

export function testBoundarySafeInlineTypingPasteAndDeletion() {
    let state = stateAt('*italic* and **bold**', [0], 0);
    state = insertText(state, '*');
    assertEqual(assertRenderRoundTrip(state), '\\**italic* and **bold**');
    assertEqual(state.selection.anchor.offset, 1);
    let parsed = parseDocument(serializeDocument(state.document));
    assertEqual(parsed.blocks[0].inline.some((node) => node.type === 'emphasis'), true);

    state = stateAt('**bold**', [0], 0);
    state = insertText(state, '\\');
    assertEqual(assertRenderRoundTrip(state), '\\\\**bold**');
    assertEqual(state.selection.anchor.offset, 1);
    parsed = parseDocument(serializeDocument(state.document));
    assertEqual(parsed.blocks[0].inline[0].type, 'text');
    assertEqual(parsed.blocks[0].inline[0].text, '\\');
    assertEqual(parsed.blocks[0].inline[1].type, 'strong');
    assertEqual(parsed.blocks[0].inline[1].children[0].text, 'bold');

    state = stateAt('*italic* and **bold**', [0], 0);
    state = pasteMarkdown(state, '*');
    assertEqual(assertRenderRoundTrip(state), '\\**italic* and **bold**');
    parsed = parseDocument(serializeDocument(state.document));
    assertEqual(parsed.blocks[0].inline[0].text, '*');
    assertEqual(parsed.blocks[0].inline.some((node) => node.type === 'emphasis'), true);

    state = stateAt('a_b_c', [0], 0);
    state = deleteForward(state);
    assertEqual(assertRenderRoundTrip(state), '\\_b_c');
    parsed = parseDocument(serializeDocument(state.document));
    assertEqual(parsed.blocks[0].inline.every((node) => node.type === 'text'), true);
    assertEqual(inlineVisibleText(parsed.blocks[0].inline), '_b_c');

    state = stateAt('a_b_c', [0], 1);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '\\_b_c');

    const baseVisible = 'italic and bold';
    for (const character of ['*', '\\', '_']) {
        for (let offset = 0; offset <= baseVisible.length; offset++) {
            const expectedVisible = baseVisible.slice(0, offset)
                + character
                + baseVisible.slice(offset);
            state = stateAt('*italic* and **bold**', [0], offset);
            state = insertText(state, character);
            assertRenderRoundTrip(state);
            assertEqual(state.selection.anchor.offset, offset + character.length);
            let rendered = document.createElement('div');
            rendered.append(render(state.document));
            assertEqual(rendered.textContent, expectedVisible);

            state = stateAt('*italic* and **bold**', [0], offset);
            state = pasteMarkdown(state, character);
            assertRenderRoundTrip(state);
            assertEqual(state.selection.anchor.offset, offset + character.length);
            rendered = document.createElement('div');
            rendered.append(render(state.document));
            assertEqual(rendered.textContent, expectedVisible);
        }
    }
    for (const source of ['*italic*', '**bold**', '__under__']) {
        for (const payload of ['*x*', '**x**', '_x_']) {
            const sourceText = inlineVisibleText(parseDocument(source).blocks[0].inline);
            const payloadText = inlineVisibleText(parseDocument(payload).blocks[0].inline);
            for (const offset of [0, sourceText.length]) {
                state = stateAt(source, [0], offset);
                state = pasteMarkdown(state, payload);
                assertRenderRoundTrip(state);
                const rendered = document.createElement('div');
                rendered.append(render(state.document));
                const expectedText = offset === 0 ? `${payloadText}${sourceText}` : `${sourceText}${payloadText}`;
                assertEqual(rendered.textContent, expectedText);
                assertFalse(rendered.textContent.includes('*'));
                assertFalse(rendered.textContent.includes('_'));
            }
        }
    }
    for (let offset = 0; offset <= 5; offset++) {
        state = stateAt('a_b_c', [0], offset);
        assertRenderRoundTrip(deleteForward(state));
        if (offset > 0) {
            assertRenderRoundTrip(deleteBackward(state));
        }
    }
}

export function testMixedWrapperMarkersWhitespaceAndCanonicalRoundTrip() {
    let state = stateAt('a**b**', [0], 1, [0], 2);
    state = applyCommand(state, 'italic');
    assertEqual(assertRenderRoundTrip(state), 'a***b***');
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('strong em')?.textContent, 'b');

    state = stateAt('**a *b* c**', [0], 0, [0], 1);
    state = applyCommand(state, 'bold');
    assertEqual(assertRenderRoundTrip(state), 'a ***b* c**');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a b c');
    assertEqual(rendered.querySelector('strong')?.textContent, 'b c');

    for (const [source, command] of [
        ['a**b**', 'italic'],
        ['**a *b* c**', 'bold'],
        ['**ab**cd', 'italic'],
        ['**ab**cd', 'bold'],
    ]) {
        const total = inlineVisibleText(parseDocument(source).blocks[0].inline).length;
        for (let start = 0; start < total; start++) {
            for (let end = start + 1; end <= total; end++) {
                let candidate = stateAt(source, [0], start, [0], end);
                candidate = applyCommand(candidate, command);
                assertRenderRoundTrip(candidate);
            }
        }
    }
}

export function testAdjacentCodeSpansAndTrailingBackslashCodeSpans() {
    let state = stateAt('`a`x`b`', [0], 2);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '`ab`');
    assertEqual(state.document.blocks[0].inline.length, 1);
    assertEqual(state.document.blocks[0].inline[0].type, 'code');

    state = stateAt('`a`x`b`', [0], 1);
    state = deleteForward(state);
    assertEqual(assertRenderRoundTrip(state), '`ab`');

    state = stateAt('a\\\\', [0], 0, [0], 2);
    state = applyCommand(state, 'inline-code');
    assertEqual(assertRenderRoundTrip(state), '`a\\`');
    assertEqual(state.document.blocks[0].inline[0].type, 'code');
    assertEqual(state.document.blocks[0].inline[0].text, 'a\\');

    state = stateAt('a\\', [0], 0, [0], 2);
    state = applyCommand(state, 'inline-code');
    assertEqual(assertRenderRoundTrip(state), '`a\\`');
    assertEqual(state.document.blocks[0].inline[0].text, 'a\\');
}

export function testBoundaryBreaksEmptyQuoteChildHeadingPasteAndArrows() {
    let state = stateAt('one', [0], 0);
    state = insertLineBreak(state);
    assertEqual(assertRenderRoundTrip(state), 'one');
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '\\\nXone');

    state = stateAt('one', [0], 3);
    state = insertLineBreak(state);
    assertEqual(assertRenderRoundTrip(state), 'one');
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), 'one\nX');

    state = stateAt('one', [0], 3);
    state = insertLineBreak(state);
    state = pasteMarkdown(state, 'X');
    assertEqual(assertRenderRoundTrip(state), 'one\nX');

    state = stateAt('one', [0], 0);
    state = insertLineBreak(state);
    state = pasteMarkdown(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '\\\nXone');

    state = stateAt('> a\n> > b', [0, 'children', 0], 0);
    state = deleteForward(state);
    assertEqual(assertRenderRoundTrip(state), '>\n>\n> > b');
    const quoteChildren = state.document.blocks[0].contentDoc.blocks;
    assertEqual(quoteChildren.length, 2);
    assertEqual(quoteChildren[0].type, 'paragraph');
    assertEqual(inlineVisibleText(quoteChildren[0].inline ?? []), '');
    assertEqual(quoteChildren[1].type, 'blockquote');

    state = stateAt('# h', [0], 0);
    state = pasteMarkdown(state, 'a\n');
    assertEqual(assertRenderRoundTrip(state), '# a\n\nh');
    assertEqual(state.document.blocks[0].type, 'heading');
    assertEqual(state.document.blocks[1].type, 'paragraph');
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 0);

    state = stateAt('-# h', [0], 0);
    state = pasteMarkdown(state, 'a\n');
    assertEqual(assertRenderRoundTrip(state), '-# a\n\nh');

    state = stateAt('# ab', [0], 1);
    state = pasteMarkdown(state, 'x\n');
    assertEqual(assertRenderRoundTrip(state), '# ax\n\nb');

    state = stateAt('# h', [0], 0);
    state = pasteMarkdown(state, 'a\nb');
    assertEqual(assertRenderRoundTrip(state), '# a\n\nbh');
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 1);

    state = stateAt('# h', [0], 0);
    state = pasteMarkdown(state, 'a\nb\n');
    assertEqual(assertRenderRoundTrip(state), '# a\n\nb\n\nh');
    assertEqual(state.selection.anchor.path.join(','), '2');
    assertEqual(state.selection.anchor.offset, 0);

    state = stateAt('-# h', [0], 0);
    state = pasteMarkdown(state, 'a\nb');
    assertEqual(assertRenderRoundTrip(state), '-# a\n\nbh');

    state = stateAt('# h', [0], 1);
    state = pasteMarkdown(state, 'a\n');
    assertEqual(assertRenderRoundTrip(state), '# ha\n');

    for (const arrow of ['->', '<-', '<->']) {
        state = stateAt(`\`\`\`\n${arrow}\n\`\`\``, [0], 2);
        state = applyCommand(state, 'code-block');
        assertRenderRoundTrip(state);
        const renderedArrow = document.createElement('div');
        renderedArrow.append(render(state.document));
        assertEqual(renderedArrow.textContent, arrow);

        state = stateAt(`\`${arrow}\``, [0], 0, [0], arrow.length);
        state = applyCommand(state, 'inline-code');
        assertRenderRoundTrip(state);
        const renderedInline = document.createElement('div');
        renderedInline.append(render(state.document));
        assertEqual(renderedInline.textContent, arrow);
    }

    state = stateAt('```\n->\n```', [0], 2);
    state = applyCommand(state, 'code-block');
    assertEqual(assertRenderRoundTrip(state), '\\->');
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, '->');

    state = stateAt('`->`', [0], 0, [0], 2);
    state = applyCommand(state, 'inline-code');
    assertEqual(assertRenderRoundTrip(state), '\\->');
}

export function testDragAndDropCancelsUnsupportedHtmlAndFilePayloads() {
    const control = document.createElement('textarea');
    control.value = 'safe';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 4));
        const makeDragEvent = (type, types, data = {}) => {
            const event = new Event(type, {bubbles: true, cancelable: true});
            Object.defineProperty(event, 'dataTransfer', {
                value: {
                    types,
                    dropEffect: 'none',
                    getData(mime) {
                        return data[mime] ?? '';
                    },
                },
            });
            return event;
        };

        const supportedOver = makeDragEvent('dragover', ['text/plain']);
        editor.surface.dispatchEvent(supportedOver);
        assertTrue(supportedOver.defaultPrevented);
        assertEqual(supportedOver.dataTransfer.dropEffect, 'copy');

        const htmlOver = makeDragEvent('dragover', ['text/html']);
        editor.surface.dispatchEvent(htmlOver);
        assertTrue(htmlOver.defaultPrevented);

        const fileOver = makeDragEvent('dragover', ['Files']);
        editor.surface.dispatchEvent(fileOver);
        assertTrue(fileOver.defaultPrevented);

        const htmlDrop = makeDragEvent('drop', ['text/html'], {
            'text/html': '<img src=x onerror=window.__dropXss=1>',
        });
        editor.surface.dispatchEvent(htmlDrop);
        assertTrue(htmlDrop.defaultPrevented);
        assertEqual(control.value, 'safe');
        assertEqual(window.__dropXss, undefined);

        const fileDrop = makeDragEvent('drop', ['Files']);
        editor.surface.dispatchEvent(fileDrop);
        assertTrue(fileDrop.defaultPrevented);
        assertEqual(control.value, 'safe');
    } finally {
        editor.destroy();
        control.remove();
    }
}


export function testSplitAndDeletePathsCanonicalizeContextSensitiveLeaves() {
    let state = stateAt('a_b_c', [0], 1);
    state = pressEnter(state);
    assertEqual(assertRenderRoundTrip(state), 'a\n\n\\_b_c');
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a_b_c');
    assertEqual(rendered.querySelector('em'), null);

    for (const operation of [
        (candidate) => deleteForward(candidate),
        (candidate) => deleteBackward(candidate),
        (candidate) => insertText(candidate, 'X'),
        (candidate) => pressEnter(candidate),
    ]) {
        state = stateAt('a\n\nb_c_d', [0], 0, [1], 1);
        state = operation(state);
        assertRenderRoundTrip(state);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertFalse(rendered.textContent.includes('cd'));
        assertEqual(rendered.querySelector('em'), null);
    }
    state = stateAt('a\n\nb_c_d', [0], 0, [1], 1);
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), 'X\\_c_d');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'X_c_d');

    state = stateAt('**a *b* c**', [0], 1);
    state = pressEnter(state);
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    const paragraphs = rendered.querySelectorAll('p');
    assertEqual(paragraphs.length, 2);
    assertEqual(paragraphs[0].textContent, 'a');
    assertEqual(paragraphs[1].textContent, ' b c');
    assertEqual(paragraphs[1].querySelector('strong')?.textContent, 'b c');

    state = stateAt('- line one\\\n  line two', [0, 'items', 0], 4);
    state = pressEnter(state);
    assertEqual(assertRenderRoundTrip(state), '- line\n- one\\\n  line two');
    assertEqual(state.document.blocks[0].items.length, 2);
    assertEqual(
        inlineVisibleText(state.document.blocks[0].items[1].inline),
        'one\nline two',
    );

    state = stateAt('a_b_c', [0], 0, [0], 1);
    state = applyCommand(state, 'horizontal-rule');
    assertEqual(assertRenderRoundTrip(state), '---\n\n\\_b_c');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('hr') !== null, true);
    assertEqual(rendered.querySelector('em'), null);
    assertTrue(rendered.textContent.includes('_b_c'));
}

export function testLineBreakAndHeadingRuleBoundaryRoundTrips() {
    for (const offset of [1, 2]) {
        let state = stateAt('a\nb', [0], offset);
        state = insertLineBreak(state);
        assertEqual(assertRenderRoundTrip(state), 'a\n\nb');
        assertEqual(state.document.blocks.length, 2);
    }

    let state = stateAt('a\\\nb', [0], 2);
    state = insertLineBreak(state);
    assertEqual(assertRenderRoundTrip(state), 'a\n\nb');
    assertEqual(state.document.blocks.length, 2);

    state = stateAt('a\nb', [0], 1);
    state = pasteMarkdown(state, 'a\n');
    assertEqual(assertRenderRoundTrip(state), 'aa\n\nb');
    assertEqual(state.document.blocks.length, 2);

    state = stateAt('before\n\n```\ncode\n```', [0], 6);
    state = pasteMarkdown(state, 'a\n');
    assertEqual(assertRenderRoundTrip(state), 'beforea\n\n```\ncode\n```');
    assertEqual(state.document.blocks[0].inline.some((node) => node.type === 'break'), false);

    for (const source of ['a\nb', 'a\\\nb']) {
        state = stateAt(source, [0], 1);
        state = applyCommand(state, 'heading');
        assertEqual(assertRenderRoundTrip(state), '# a\n\nb');
        assertEqual(state.document.blocks[0].type, 'heading');
        assertEqual(state.document.blocks[1].type, 'paragraph');
    }

    state = stateAt('a\nb', [0], 0, [0], 1);
    state = applyCommand(state, 'horizontal-rule');
    assertEqual(assertRenderRoundTrip(state), '---\n\nb');
    assertEqual(state.document.blocks[0].type, 'hr');
    assertEqual(state.document.blocks[1].type, 'paragraph');
}

export function testHorizontalRuleHonorsOrderedMultiBlockSelections() {
    for (const [anchorPath, anchorOffset, focusPath, focusOffset] of [
        [[0], 1, [1], 2],
        [[1], 2, [0], 1],
    ]) {
        let state = stateAt('one\n\ntwo', anchorPath, anchorOffset, focusPath, focusOffset);
        state = applyCommand(state, 'horizontal-rule');
        assertEqual(assertRenderRoundTrip(state), 'o\n\n---\n\no');
        assertEqual(state.document.blocks.map((block) => block.type).join(','), 'paragraph,hr,paragraph');
        assertEqual(state.selection.anchor.path.join(','), '2');
        assertEqual(state.selection.anchor.offset, 0);
    }
}

export function testListConversionsCanonicalizeAmbiguousGaps() {
    let state = stateAt('a\n- b', [1, 'items', 0], 1);
    state = applyCommand(state, 'bullet-list');
    assertEqual(assertRenderRoundTrip(state), 'a\n\nb');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'paragraph,paragraph');

    state = stateAt('a\n- b', [0], 0);
    state = applyCommand(state, 'bullet-list');
    assertEqual(assertRenderRoundTrip(state), '- a\n\n- b');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'list,list');
    assertEqual(state.document.blocks[0].items.length, 1);
    assertEqual(state.document.blocks[1].items.length, 1);

    const quoted = '> a\n> - x\n> - y\n>\n> tail';
    state = stateAt(quoted, [0, 'children', 0], 0);
    state = applyCommand(state, 'bullet-list');
    assertEqual(assertRenderRoundTrip(state), '> - a\n>\n> - x\n> - y\n>\n> tail');
    const children = state.document.blocks[0].contentDoc.blocks;
    assertEqual(children.map((block) => block.type).join(','), 'list,list,paragraph');
    assertEqual(children[0].items.length, 1);
    assertEqual(children[1].items.length, 2);

    state = stateAt(quoted, [0, 'children', 1, 'items', 0], 0);
    state = applyCommand(state, 'bullet-list');
    assertEqual(assertRenderRoundTrip(state), '> a\n>\n> x\n>\n> y\n>\n> tail');
    assertEqual(
        state.document.blocks[0].contentDoc.blocks.map((block) => block.type).join(','),
        'paragraph,paragraph,paragraph,paragraph',
    );
}

export function testCodeSpanAtLineStartLeafLessDocumentAndWhitespaceOnlyBlock() {
    let state = stateAt('``', [0], 0, [0], 2);
    state = applyCommand(state, 'inline-code');
    assertEqual(assertRenderRoundTrip(state), '` `` `');
    assertEqual(state.document.blocks[0].inline.length, 1);
    assertEqual(state.document.blocks[0].inline[0].type, 'code');
    assertEqual(state.document.blocks[0].inline[0].text, '``');
    const reparsed = parseDocument(serializeDocument(state.document));
    assertEqual(reparsed.blocks[0].type, 'paragraph');
    assertEqual(reparsed.blocks[0].inline[0].text, '``');

    state = createEditorState('---');
    assertEqual(state.document.blocks.length, 2);
    assertEqual(state.document.blocks[1].type, 'paragraph');
    const root = document.createElement('div');
    root.append(render(state.document));
    assertTrue(root.querySelector('hr') !== null);
    assertTrue(root.querySelector('p') !== null);
    const point = modelPointToDom(root, state.document, createAnchor([1], 0));
    const modelPoint = domPointToModel(root, state.document, point.node, point.offset);
    assertEqual(modelPoint.path.join(','), '1');
    assertEqual(modelPoint.offset, 0);
    assertEqual(serializeDocument(insertText(state, 'X').document), '---\n\nX');
    assertEqual(serializeDocument(applyCommand(state, 'heading').document), '---\n\n# ');
    assertEqual(serializeDocument(deleteBackward(state).document), '');
    assertEqual(deleteBackward(state).document.blocks.length, 1);
    let entered = pressEnter(state);
    assertRenderRoundTrip(entered);
    assertEqual(entered.document.blocks.length, 3);

    state = createEditorState('');
    state = insertText(state, ' ');
    assertEqual(assertRenderRoundTrip(state), '');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(inlineVisibleText(state.document.blocks[0].inline), '');
    assertEqual(state.selection.anchor.offset, 0);
    state = pressEnter(state);
    assertEqual(assertRenderRoundTrip(state), '\n\n');
    assertEqual(state.document.blocks.length, 2);
    assertEqual(inlineVisibleText(state.document.blocks[0].inline), '');
    assertEqual(inlineVisibleText(state.document.blocks[1].inline), '');
}


export function testEditedMarkerBlocksCanonicalizeLeadingSpaces() {
    let state = stateAt(' a', [0], 0);
    state = applyCommand(state, 'heading');
    assertEqual(assertRenderRoundTrip(state), '# a');
    assertEqual(inlineVisibleText(state.document.blocks[0].inline), 'a');

    state = stateAt('# a', [0], 0);
    state = insertText(state, ' ');
    assertEqual(assertRenderRoundTrip(state), '# a');
    assertEqual(inlineVisibleText(state.document.blocks[0].inline), 'a');

    state = stateAt('-# a', [0], 0);
    state = insertText(state, ' ');
    assertEqual(assertRenderRoundTrip(state), '-# a');
    assertEqual(inlineVisibleText(state.document.blocks[0].inline), 'a');

    state = stateAt('- a', [0, 'items', 0], 0);
    state = insertText(state, ' ');
    assertEqual(assertRenderRoundTrip(state), '- a');
    assertEqual(inlineVisibleText(state.document.blocks[0].items[0].inline), 'a');

    state = stateAt('1. a', [0, 'items', 0], 0);
    state = insertText(state, ' ');
    assertEqual(assertRenderRoundTrip(state), '1. a');
    assertEqual(inlineVisibleText(state.document.blocks[0].items[0].inline), 'a');
}

export function testLeafLessHrAfterPasteAndCrossDeletionStaysEditable() {
    let state = createEditorState('');
    state = pasteMarkdown(state, '---');
    assertEqual(serializeDocument(state.document), '---\n\n');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'hr,paragraph');
    assertEqual(state.document.blocks[1].type, 'paragraph');
    assertEqual(serializeDocument(insertText(state, 'X').document), '---\n\nX');
    assertEqual(serializeDocument(deleteBackward(state).document), '');
    const entered = pressEnter(state);
    assertRenderRoundTrip(entered);
    assertEqual(entered.document.blocks.length, 3);

    const source = '---\n\n```\ncode\n```\n\n```\nmore\n```\n\n---';
    state = stateAt(source, [1], 0, [2], 4);
    state = deleteBackward(state);
    assertEqual(
        state.document.blocks.map((block) => block.type).join(','),
        'hr,hr,paragraph',
    );
    assertEqual(assertRenderRoundTrip(state), '---\n\n---\n\n');
    assertEqual(serializeDocument(insertText(state, 'X').document), '---\n\n---\n\nX');
}

export function testWhitespaceOnlyEditedLinesAndSuffixCanonicalize() {
    let state = stateAt('a', [0], 1);
    state = insertLineBreak(state);
    state = insertText(state, ' ');
    assertEqual(assertRenderRoundTrip(state), 'a');
    assertEqual(state.document.blocks[0].inline.some((node) => node.type === 'break'), false);

    state = stateAt('a', [0], 0);
    state = insertLineBreak(state);
    state = insertText(state, ' ');
    assertEqual(assertRenderRoundTrip(state), '\\\n a');
    assertEqual(state.document.blocks[0].inline.some((node) => node.type === 'break'), true);
    assertEqual(state.pendingBreak, null);

    state = stateAt('a\nb', [0], 2);
    state = insertText(state, ' ');
    assertEqual(assertRenderRoundTrip(state), 'a\n b');
    assertEqual(inlineVisibleText(state.document.blocks[0].inline), 'a\n b');

    state = createEditorState('');
    state = pasteMarkdown(state, ' ');
    assertEqual(serializeDocument(state.document), '');
    assertEqual(state.document.suffix ?? '', '');
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), 'X');
    const rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'X');
}

export function testCrossBlockHeadingMergeSplitsMultilineHeading() {
    let state = stateAt('# h\n\nx\ny', [0], 1, [1], 1);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '# h\n\ny');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'heading,paragraph');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 1);
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('.wysiwyg-heading')?.textContent, 'h');
    assertEqual(rendered.querySelectorAll('.wysiwyg-heading br').length, 0);
    assertEqual(rendered.querySelector('.wysiwyg-paragraph')?.textContent, 'y');

    state = stateAt('# h\n\nx\ny', [0], 1, [1], 1);
    state = insertText(state, 'Z');
    assertEqual(assertRenderRoundTrip(state), '# hZ\n\ny');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'heading,paragraph');
    assertEqual(state.selection.anchor.path.join(','), '0');
    assertEqual(state.selection.anchor.offset, 2);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('.wysiwyg-heading')?.textContent, 'hZ');
    assertEqual(rendered.querySelector('.wysiwyg-paragraph')?.textContent, 'y');
}

export function testDirtyMultilineQuoteEditsPreserveTrailingEmptyChildren() {
    let state = createEditorState('>>>');
    state = pressEnter(state);
    assertEqual(assertRenderRoundTrip(state), '>>> \n\n\n');
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 2);
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelectorAll('blockquote p').length, 2);

    state = stateAt('>>>', [0, 'children', 0], 0);
    state = insertText(state, 'a');
    state = pressEnter(state);
    assertEqual(assertRenderRoundTrip(state), '>>> a\n\n\n');
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 2);

    state = createEditorState('>>>');
    for (const character of '---') {
        state = insertText(state, character);
    }
    assertRenderRoundTrip(state);
    const children = state.document.blocks[0].contentDoc.blocks;
    assertEqual(children.map((block) => block.type).join(','), 'hr,paragraph');
}

export function testInlineCodeWithThreeBacktickDelimiterAtLineStartRoundTrips() {
    let state = stateAt('`a``', [0], 0, [0], 4);
    state = applyCommand(state, 'inline-code');
    assertEqual(assertRenderRoundTrip(state), '``` `a`` ```');
    assertEqual(state.document.blocks[0].inline.length, 1);
    assertEqual(state.document.blocks[0].inline[0].type, 'code');
    assertEqual(state.document.blocks[0].inline[0].text, '`a``');
    const reparsed = parseDocument(serializeDocument(state.document));
    assertEqual(reparsed.blocks.length, 1);
    assertEqual(reparsed.blocks[0].type, 'paragraph');
    assertEqual(reparsed.blocks[0].inline[0].text, '`a``');
    const rendered = document.createElement('div');
    rendered.append(render(reparsed));
    assertEqual(rendered.textContent, '`a``');
}


export function testCrossBlockQuoteChildDeletionInvalidatesQuoteSource() {
    const source = '> a\n> - x\n> - y\n>\n> tail';
    let state = stateAt(source, [0, 'children', 2], 4, [0, 'children', 1, 'items', 0], 0);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '> a');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks[0].type, 'paragraph');

    state = stateAt(source, [0, 'children', 0], 0, [0, 'children', 1, 'items', 1], 1);
    state = deleteForward(state);
    assertEqual(assertRenderRoundTrip(state), '> tail');
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks[0].type, 'paragraph');

    state = stateAt(source, [0, 'children', 0], 0, [0, 'children', 1, 'items', 1], 1);
    const cut = cutSelection(state);
    assertEqual(assertRenderRoundTrip(cut.state), '> tail');
}

export function testListBlockCommandsAcrossMultipleRootListsCanonicalize() {
    const source = '1. a\n2. b\n\n- c\n- d';
    for (const [command, expected, expectedTypes] of [
        ['blockquote', '1. a\n2. b\n\n> c\n\n- d', 'list,blockquote,list'],
        ['code-block', '1. a\n2. b\n\n```\nc\n```\n\n- d', 'list,codeBlock,list'],
    ]) {
        let state = stateAt(source, [0, 'items', 1], 1, [1, 'items', 0], 1);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected);
        assertEqual(state.document.blocks.map((block) => block.type).join(','), expectedTypes);
    }

    let state = stateAt('1. firsts\n\n- x\n\n2. nd', [0, 'items', 0], 6, [1, 'items', 0], 1);
    state = applyCommand(state, 'code-block');
    assertEqual(assertRenderRoundTrip(state), '1. firsts\n\n```\nx\n```\n\n2. nd');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'list,codeBlock,list');
    assertEqual(state.document.blocks[1].content, 'x');
}

export function testLeafLessMultilineQuoteSynthesizesEditableLeafInsideQuote() {
    let state = createEditorState('>>> ---');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].type, 'blockquote');
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 2);
    assertEqual(state.document.blocks[0].contentDoc.blocks[0].type, 'hr');
    assertEqual(state.document.blocks[0].contentDoc.blocks[1].type, 'paragraph');
    assertEqual(assertRenderRoundTrip(state), '>>> ---\n\n\n');
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '>>> ---\n\nX');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks[1].type, 'paragraph');
    assertEqual(inlineVisibleText(state.document.blocks[0].contentDoc.blocks[1].inline), 'X');

    state = createEditorState('>>>');
    state = pasteMarkdown(state, '---');
    assertEqual(assertRenderRoundTrip(state), '>>> ---\n\n\n');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 2);
    assertEqual(state.document.blocks[0].contentDoc.blocks[1].type, 'paragraph');
}

export function testDeletionAndInsertedLinesSplitConsecutiveBreaks() {
    for (const operation of [
        (candidate) => deleteBackward(candidate),
        (candidate) => deleteForward(candidate),
    ]) {
        let state = stateAt('a\nb\nc', [0], 2, [0], 3);
        state = operation(state);
        assertEqual(assertRenderRoundTrip(state), 'a\n\nc');
        assertEqual(state.document.blocks.map((block) => block.type).join(','), 'paragraph,paragraph');
        assertEqual(
            state.document.blocks.map((block) => inlineVisibleText(block.inline)).join('|'),
            'a|c',
        );
    }

    let state = stateAt('x', [0], 1);
    state = insertText(state, 'a\n\nb');
    assertEqual(assertRenderRoundTrip(state), 'xa\n\nb');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'paragraph,paragraph');
    assertEqual(
        state.document.blocks.map((block) => inlineVisibleText(block.inline)).join('|'),
        'xa|b',
    );
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 1);
}

export function testDirtyParagraphFenceEscapingPreservesInlineTokens() {
    let state = createEditorState('``a``');
    state = insertText(state, '**b**');
    assertEqual(assertRenderRoundTrip(state), '**b**``a``');
    state = {...state, selection: createSelection(createAnchor([0], 0), createAnchor([0], 0))};
    state = insertText(state, '```');
    assertEqual(assertRenderRoundTrip(state), '\\`\\`\\`**b**``a``');
    const rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('strong')?.textContent, 'b');
    assertEqual(rendered.querySelector('code')?.textContent, 'a');
    assertEqual(rendered.textContent, '```ba');
}

export function testTrailingBackslashBeforeBlockMarkerStaysParagraphText() {
    for (const [source, path, expected] of [
        ['a\n- b', [0], 'a\\\\\n- b'],
        ['a\n# h', [0], 'a\\\\\n# h'],
        ['> a\n> - x', [0, 'children', 0], '> a\\\\\n> - x'],
    ]) {
        let state = stateAt(source, path, 1);
        state = insertText(state, '\\');
        assertEqual(assertRenderRoundTrip(state), expected);
    }
}

export function testCodeBlockPastePreservesTrailingNewlines() {
    let state = stateAt('```\ncode\n```', [0], 2);
    state = pasteMarkdown(state, 'a\n');
    assertEqual(assertRenderRoundTrip(state), '```\ncoa\nde\n```');
    assertEqual(state.document.blocks[0].content, 'coa\nde');

    state = stateAt('```\ncode\n```', [0], 2);
    state = pasteMarkdown(state, 'a\n\nb\n');
    assertEqual(assertRenderRoundTrip(state), '```\ncoa\n\nb\nde\n```');
    assertEqual(state.document.blocks[0].content, 'coa\n\nb\nde');

    state = stateAt('```\ncode\n```', [0], 4);
    state = pasteMarkdown(state, 'a\n');
    assertEqual(assertRenderRoundTrip(state), '```\ncodea\n\n```');
    assertEqual(state.document.blocks[0].content, 'codea\n');
}

export function testCodeBlockPastePreservesBlankLinesAndEmptyBlocks() {
    let state = stateAt('```\ncode\n```', [0], 2);
    state = pasteMarkdown(state, '\n\n');
    assertEqual(assertRenderRoundTrip(state), '```\nco\n\nde\n```');
    assertEqual(state.document.blocks[0].content, 'co\n\nde');

    state = stateAt('```\ncode\n```', [0], 2);
    state = pasteMarkdown(state, 'a\n\n');
    assertEqual(assertRenderRoundTrip(state), '```\ncoa\n\nde\n```');
    assertEqual(state.document.blocks[0].content, 'coa\n\nde');

    state = stateAt('```\ncode\n```', [0], 2);
    state = pasteMarkdown(state, '\n\na');
    assertEqual(assertRenderRoundTrip(state), '```\nco\n\nade\n```');
    assertEqual(state.document.blocks[0].content, 'co\n\nade');

    state = stateAt('```\ncode\n```', [0], 2);
    state = pasteMarkdown(state, 'a\n\n\nb');
    assertEqual(assertRenderRoundTrip(state), '```\ncoa\n\n\nbde\n```');
    assertEqual(state.document.blocks[0].content, 'coa\n\n\nbde');
}

export function testTrailingMultilineQuoteEscapeAndTrailingNewlinePasteStayInsideQuote() {
    let state = createEditorState('>>> multi');
    state = applyEscape(state);
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '>>> multi\n\nX');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 2);
    assertEqual(
        state.document.blocks[0].contentDoc.blocks
            .map((block) => inlineVisibleText(block.inline ?? []))
            .join('|'),
        'multi|X',
    );

    state = createEditorState('>>> multi');
    state = applyEscape(state);
    state = pasteMarkdown(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '>>> multi\n\nX');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 2);

    for (const source of ['>>>', '>>> ---']) {
        state = createEditorState(source);
        state = applyEscape(state);
        state = insertText(state, 'X');
        assertRenderRoundTrip(state);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].type, 'blockquote');
        assertEqual(state.document.blocks[0].kind, 'multiline');
    }

    state = stateAt('>>> multi\n', [0, 'children', 0], 5);
    state = pasteMarkdown(state, 'a\n');
    assertEqual(assertRenderRoundTrip(state), '>>> multia\n\n\n');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 2);
    assertEqual(
        inlineVisibleText(state.document.blocks[0].contentDoc.blocks[0].inline),
        'multia',
    );
    assertEqual(
        inlineVisibleText(state.document.blocks[0].contentDoc.blocks[1].inline),
        '',
    );

    state = stateAt('>>> multi\n', [0, 'children', 0], 5);
    state = pasteMarkdown(state, 'a\n\nb\n');
    assertEqual(assertRenderRoundTrip(state), '>>> multi\n\na\n\nb\n\n\n');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 4);
    assertEqual(
        state.document.blocks[0].contentDoc.blocks
            .map((block) => inlineVisibleText(block.inline ?? []))
            .join('|'),
        'multi|a|b|',
    );

    state = stateAt('>>> \n', [0, 'children', 0], 0);
    state = pasteMarkdown(state, 'a\n');
    assertEqual(assertRenderRoundTrip(state), '>>> a\n\n\n');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 2);
}

export function testQuoteChildCopySelectionUsesBlockSeparators() {
    const source = '> one\n>\n> two';
    let state = stateAt(source, [0, 'children', 0], 1, [0, 'children', 1], 2);
    let copied = copySelection(state);
    assertEqual(copied.plain, 'ne\n\ntw');
    assertEqual(copied.markdown, 'ne\n\ntw');
    let pasted = pasteMarkdown(createEditorState(''), copied.markdown);
    assertEqual(assertRenderRoundTrip(pasted), 'ne\n\ntw');
    assertEqual(pasted.document.blocks.length, 2);

    state = stateAt(source, [0, 'children', 0], 0, [0, 'children', 1], 3);
    copied = copySelection(state);
    assertEqual(copied.plain, 'one\n\ntwo');
    assertEqual(copied.markdown, '> one\n>\n> two');

    state = stateAt('- one\n- two', [0, 'items', 0], 1, [0, 'items', 1], 2);
    copied = copySelection(state);
    assertEqual(copied.plain, 'ne\ntw');
    assertEqual(copied.markdown, 'ne\ntw');
}


export function testMultilineQuotesRemainLastAtAllNestingDepths() {
    let state = stateAt('a', [0], 0);
    state = pasteMarkdown(state, '>>> q');
    assertEqual(assertRenderRoundTrip(state), '>>> q\n\na');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].kind, 'multiline');
    assertEqual(
        state.document.blocks[0].contentDoc.blocks
            .map((block) => inlineVisibleText(block.inline ?? []))
            .join('|'),
        'q|a',
    );

    state = stateAt('> one\n>\n> two', [0, 'children', 0], 0);
    state = pasteMarkdown(state, '>>> q');
    assertEqual(assertRenderRoundTrip(state), '> >>> q\n>\n> one\n>\n> two');
    const outer = state.document.blocks[0];
    assertEqual(outer.contentDoc.blocks.length, 1);
    assertEqual(outer.contentDoc.blocks[0].kind, 'multiline');
    assertEqual(
        outer.contentDoc.blocks[0].contentDoc.blocks
            .map((block) => inlineVisibleText(block.inline ?? []))
            .join('|'),
        'q|one|two',
    );

    for (const usePaste of [false, true]) {
        state = stateAt('>>> a\n>>> b', [0, 'children', 1, 'children', 0], 1);
        state = applyEscape(state);
        state = usePaste ? pasteMarkdown(state, 'X') : insertText(state, 'X');
        assertEqual(assertRenderRoundTrip(state), '>>> a\n>>> b\n\nX');
        assertEqual(state.document.blocks.length, 1);
        const children = state.document.blocks[0].contentDoc.blocks;
        assertEqual(children.length, 2);
        assertEqual(children[1].kind, 'multiline');
        assertEqual(
            children[1].contentDoc.blocks
                .map((block) => inlineVisibleText(block.inline ?? []))
                .join('|'),
            'b|X',
        );
    }
}

export function testAmbiguousSingleNewlineBlockBoundariesAreCanonicalized() {
    let state = stateAt('- a\n> q', [0, 'items', 0], 0);
    state = applyCommand(state, 'blockquote');
    assertEqual(assertRenderRoundTrip(state), '> a\n\n> q');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'blockquote,blockquote');

    state = stateAt('a\n> q', [0], 0);
    state = applyCommand(state, 'bullet-list');
    state = applyCommand(state, 'blockquote');
    assertEqual(assertRenderRoundTrip(state), '> a\n\n> q');

    state = stateAt('- b\na', [1], 0);
    state = insertText(state, '  ');
    assertEqual(assertRenderRoundTrip(state), '- b\n\n  a');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'list,paragraph');

    for (const [source, expected] of [
        ['- b\n\n  # h', '- b\n\n  # Xh'],
        ['- b\n\n  -# h', '- b\n\n  -# Xh'],
    ]) {
        state = stateAt(source, [1], 0);
        state.document.blocks[1].gapBefore = '\n';
        state = insertText(state, 'X');
        assertEqual(assertRenderRoundTrip(state), expected);
    }

    state = createEditorState('- b\na');
    assertEqual(serializeDocument(state.document), '- b\na');
    state = createEditorState('  - b\n a');
    assertEqual(serializeDocument(state.document), '  - b\n a');
}

export function testCrossContainerListCommandsPruneEmptyNestedLists() {
    let state = stateAt(
        '- a\n\n> - q',
        [0, 'items', 0],
        1,
        [1, 'children', 0, 'items', 0],
        1,
    );
    state = applyCommand(state, 'code-block');
    assertEqual(assertRenderRoundTrip(state), '- a\n\n```\nq\n```\n\n>');
    let quote = state.document.blocks[2];
    assertEqual(quote.type, 'blockquote');
    assertEqual(quote.contentDoc.blocks.length, 1);
    assertEqual(quote.contentDoc.blocks[0].type, 'paragraph');
    assertEqual(quote.contentDoc.blocks[0].inline.length, 0);
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('blockquote ul'), null);

    state = stateAt(
        '- a\n\n> - q',
        [0, 'items', 0],
        1,
        [1, 'children', 0, 'items', 0],
        1,
    );
    state = applyCommand(state, 'blockquote');
    assertEqual(assertRenderRoundTrip(state), '- a\n\n> q\n\n>');
    quote = state.document.blocks[2];
    assertEqual(quote.type, 'blockquote');
    assertEqual(quote.contentDoc.blocks.length, 1);
    assertEqual(quote.contentDoc.blocks[0].type, 'paragraph');
}

export function testCodeBlockCommandConvertsQuoteContainedList() {
    let state = stateAt('> - a\n> - b', [0, 'children', 0, 'items', 0], 1);
    state = applyCommand(state, 'code-block');
    assertEqual(assertRenderRoundTrip(state), '> ```\n> a\n> ```\n>\n> - b');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].type, 'blockquote');
    const children = state.document.blocks[0].contentDoc.blocks;
    assertEqual(children.map((block) => block.type).join(','), 'codeBlock,list');
    assertEqual(children[0].content, 'a');
    assertEqual(inlineVisibleText(children[1].items[0].inline), 'b');
}


export function testEditedMultilineQuoteTrailingDocumentSuffixDoesNotDuplicateNewline() {
    let state = createEditorState('>>> multi\n\n');
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '>>> Xmulti\n\n');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.suffix, '\n');
    assertEqual(state.document.suffix, '\n');

    state = createEditorState('>>> \n\n');
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), '>>> X\n\n');
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 1);

    state = createEditorState('>>> multi\n\n');
    state = insertText(state, 'X');
    state = insertLineBreak(state);
    assertEqual(assertRenderRoundTrip(state), '>>> X\nmulti\n\n');
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 1);
    const rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelectorAll('blockquote p').length, 1);
}

export function testDeletingToEmptyDocumentCanonicalizesBoundaryNewlines() {
    let state = stateAt('\na\n', [0], 0, [0], 1);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '\n');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.prefix, '');
    assertEqual(state.document.suffix, '\n');

    state = stateAt('\n1. \n', [0, 'items', 0], 0);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '\n');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].type, 'paragraph');
    assertEqual(state.document.prefix, '');
    assertEqual(state.document.suffix, '\n');

    state = stateAt('\n1. y\n', [0, 'items', 0], 0);
    state = deleteForward(state);
    assertRenderRoundTrip(state);
    state = deleteBackward(state);
    assertEqual(assertRenderRoundTrip(state), '\n');
    assertEqual(state.document.blocks.length, 1);
    assertEqual(state.document.blocks[0].type, 'paragraph');
}

export function testDomDropCommitsAtResolvedPointWithoutStaleDomSelection() {
    const control = document.createElement('textarea');
    control.value = 'hello world';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    const previousCaretRangeFromPoint = document.caretRangeFromPoint;
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        const textNode = [...editor.surface.querySelector('p').childNodes]
            .find((node) => node.nodeType === Node.TEXT_NODE);
        const range = document.createRange();
        range.setStart(textNode, 8);
        range.collapse(true);
        document.caretRangeFromPoint = () => range;
        const dropEvent = new Event('drop', {bubbles: true, cancelable: true});
        Object.defineProperty(dropEvent, 'dataTransfer', {
            value: {
                types: ['text/plain'],
                getData(type) {
                    return type === 'text/plain' ? 'X' : '';
                },
            },
        });
        Object.defineProperty(dropEvent, 'clientX', {value: 10});
        Object.defineProperty(dropEvent, 'clientY', {value: 10});
        editor.surface.dispatchEvent(dropEvent);
        assertTrue(dropEvent.defaultPrevented);
        assertEqual(control.value, 'hello woXrld');
        assertEqual(editor.getState().selection.anchor.path.join(','), '0');
        assertEqual(editor.getState().selection.anchor.offset, 9);
    } finally {
        document.caretRangeFromPoint = previousCaretRangeFromPoint;
        editor.destroy();
        control.remove();
    }
}

export function testInsertTextNormalizesNewlinesAndMapsHeadingSplitSelection() {
    let state = stateAt('abc', [0], 1);
    state = insertText(state, 'a\rb');
    assertEqual(assertRenderRoundTrip(state), 'aa\nbbc');

    state = stateAt('abc', [0], 1);
    state = insertText(state, 'a\r\nb');
    assertEqual(assertRenderRoundTrip(state), 'aa\nbbc');

    state = stateAt('# head', [0], 2);
    state = insertText(state, 'a\nb');
    assertEqual(assertRenderRoundTrip(state), '# hea\n\nbad');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'heading,paragraph');
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 1);

    state = stateAt('-# head', [0], 2);
    state = insertText(state, 'a\nb');
    assertEqual(assertRenderRoundTrip(state), '-# hea\n\nbad');
    assertEqual(state.document.blocks.map((block) => block.type).join(','), 'subtext,paragraph');
    assertEqual(state.selection.anchor.path.join(','), '1');
    assertEqual(state.selection.anchor.offset, 1);
}

export function testInlineEditSeamsPreserveLiteralNeighborsAndWrappers() {
    let state = stateAt('a_b_c', [0], 1);
    state = insertText(state, '*');
    assertRenderRoundTrip(state);
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a*_b_c');
    assertEqual(rendered.querySelector('em'), null);

    state = stateAt('a_b_c', [0], 0);
    state = insertText(state, '_');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, '_a_b_c');
    assertEqual(rendered.querySelector('em'), null);

    state = stateAt('a_b_c', [0], 1);
    state = insertLineBreak(state);
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(inlineVisibleText(state.document.blocks[0].inline), 'a\n_b_c');
    assertEqual(rendered.querySelector('em'), null);

    for (const usePaste of [false, true]) {
        state = stateAt('_u_', [0], 0);
        state = usePaste ? pasteMarkdown(state, 'X') : insertText(state, 'X');
        assertRenderRoundTrip(state);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.textContent, 'Xu');
        assertEqual(rendered.querySelector('em')?.textContent, 'u');
    }

    state = stateAt('[label](https://e.test)', [0], 1);
    state = insertText(state, ']');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('a')?.textContent, 'l]abel');
    assertEqual(rendered.querySelector('a')?.getAttribute('href'), 'https://e.test');

    state = stateAt('[label](https://e.test)', [0], 1);
    state = insertText(state, '[');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('a')?.textContent, 'l[abel');
    assertEqual(rendered.textContent, 'l[abel');

    state = stateAt('a->b', [0], 1);
    state = insertText(state, '<');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a<→b');
    assertFalse(rendered.textContent.includes('↔'));

    state = stateAt('a_b_c', [0], 0, [0], 1);
    state = applyCommand(state, 'bold');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a_b_c');
    assertEqual(rendered.querySelector('strong')?.textContent, 'a');
    assertEqual(rendered.querySelector('em'), null);

    state = stateAt('a_b_c', [0], 1, [0], 4);
    state = applyCommand(state, 'bold');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a_b_c');
    assertEqual(rendered.querySelector('strong')?.textContent, '_b_');
    assertEqual(rendered.querySelector('em'), null);

    for (const literal of ['||', '~~', '__']) {
        state = stateAt(literal, [0], 0, [0], 2);
        state = applyCommand(state, 'bold');
        assertRenderRoundTrip(state);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.textContent, literal);
        assertEqual(rendered.querySelector('strong')?.textContent, literal);
    }
}

export function testListBlockConversionsPreserveNestedChildrenAndConsumeMixedContainers() {
    let state = stateAt('- one\n  - nested\n- two', [0, 'items', 0], 0);
    state = applyCommand(state, 'blockquote');
    assertEqual(assertRenderRoundTrip(state), '> one\n\n  - nested\n\n- two');
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent.includes('nested'), true);

    state = stateAt('- one\n  - nested\n- two', [0, 'items', 0], 0);
    state = applyCommand(state, 'code-block');
    assertEqual(assertRenderRoundTrip(state), '```\none\n```\n\n  - nested\n\n- two');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent.includes('nested'), true);

    state = stateAt(
        '- one\n  - nested\n    - deeper\n- two',
        [0, 'items', 0, 'lists', 0, 'items', 0],
        0,
    );
    state = applyCommand(state, 'blockquote');
    assertEqual(assertRenderRoundTrip(state), '- one\n\n> nested\n\n    - deeper\n\n- two');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent.includes('deeper'), true);

    for (const [command, expected] of [
        ['blockquote', '> one\n>\n> q\n\n- two'],
        ['code-block', '```\none\nq\n```\n\n- two'],
    ]) {
        state = stateAt(
            '- one\n\n> q\n\n- two',
            [0, 'items', 0],
            0,
            [1, 'children', 0],
            1,
        );
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `${command} mixed selection`);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual((rendered.textContent.match(/q/g) ?? []).length, 1);
    }
}

export function testEnterAtZeroOffsetInParentListItemKeepsChildrenWithText() {
    let state = stateAt('- one\n  - nested\n- two', [0, 'items', 0], 0);
    state = pressEnter(state);
    assertEqual(assertRenderRoundTrip(state), '- \n- one\n  - nested\n- two');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');
    assertEqual(state.selection.anchor.offset, 0);
    state = insertText(state, 'before');
    assertEqual(assertRenderRoundTrip(state), '- before\n- one\n  - nested\n- two');

    state = stateAt('- a\n  - b\n    - c', [0, 'items', 0, 'lists', 0, 'items', 0], 0);
    state = pressEnter(state);
    assertEqual(assertRenderRoundTrip(state), '- a\n  - \n  - b\n    - c');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0,lists,0,items,0');
    assertEqual(state.selection.anchor.offset, 0);
    state = insertText(state, 'x');
    assertEqual(assertRenderRoundTrip(state), '- a\n  - x\n  - b\n    - c');
}

export function testPartialCopyEndingAtHardBreakDoesNotEmitLiteralBackslash() {
    let state = stateAt('a\\\nb', [0], 0, [0], 2);
    const copied = copySelection(state);
    assertEqual(copied.plain, 'a\n');
    assertEqual(copied.markdown, 'a\n');
    assertFalse(copied.markdown.includes('\\'));
    const pasted = pasteMarkdown(createEditorState(''), copied.markdown);
    assertRenderRoundTrip(pasted);
    assertEqual(serializeDocument(pasted.document).includes('\\'), false);
    const rendered = document.createElement('div');
    rendered.append(render(pasted.document));
    assertEqual(rendered.textContent, 'a');
}


export function testNestedSameTypeWrapperEditsDoNotCrash() {
    const operations = [
        (state) => insertText(state, 'a'),
        (state) => insertLineBreak(state),
        (state) => deleteForward(state),
        (state) => applyCommand(state, 'bold'),
        (state) => applyCommand(state, 'underline'),
        (state) => pasteMarkdown(state, 'a'),
    ];
    for (const source of ['*_x_*', '_*x*_', 'a*_b_*c', '*_a *b* c_*']) {
        for (let offset = 0; offset <= inlineVisibleText(parseDocument(source).blocks[0].inline).length; offset++) {
            for (const operation of operations) {
                let state = stateAt(source, [0], offset);
                if (operation === operations[3] || operation === operations[4]) {
                    state = {...state, selection: createSelection(
                        createAnchor([0], 0),
                        createAnchor([0], inlineVisibleText(parseDocument(source).blocks[0].inline).length),
                    )};
                }
                state = operation(state);
                assertRenderRoundTrip(state);
            }
        }
    }
    let state = stateAt('a*_b_*c', [0], 2);
    state = pressEnter(state);
    assertRenderRoundTrip(state);
}

export function testInlineToolbarSeamsAndWrapperBoundariesStayLiteralAndValid() {
    let state = stateAt('a|', [0], 0, [0], 1);
    state = applyCommand(state, 'spoiler');
    assertRenderRoundTrip(state);
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a|');
    assertEqual(rendered.querySelector('.wysiwyg-spoiler')?.textContent, 'a');

    state = stateAt('a~', [0], 0, [0], 1);
    state = applyCommand(state, 'strikethrough');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a~');
    assertEqual(rendered.querySelector('s')?.textContent, 'a');

    state = stateAt('a|b', [0], 0, [0], 1);
    state = applyCommand(state, 'spoiler');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a|b');
    assertEqual(rendered.querySelector('.wysiwyg-spoiler')?.textContent, 'a');

    state = stateAt('|a', [0], 1, [0], 2);
    state = applyCommand(state, 'spoiler');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, '|a');
    assertEqual(rendered.querySelector('.wysiwyg-spoiler')?.textContent, 'a');

    state = stateAt('a*a-b', [0], 3, [0], 4);
    state = applyCommand(state, 'italic');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'a*a-b');
    assertEqual(rendered.querySelector('em')?.textContent, '-');

    state = stateAt('`b]', [0], 2, [0], 3);
    state = applyCommand(state, 'inline-code');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, '`b]');
    assertEqual(rendered.querySelector('code')?.textContent, ']');

    state = stateAt('- *[<\n- z', [0, 'items', 0], 2, [0, 'items', 1], 1);
    state = applyCommand(state, 'italic');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    const items = rendered.querySelectorAll('li');
    assertEqual(items[0].textContent, '*[<');
    assertEqual(items[0].querySelector('em')?.textContent, '<');
    assertEqual(items[1].textContent, 'z');
    assertEqual(items[1].querySelector('em')?.textContent, 'z');
}

export function testEmptyWhitespaceAndTrailingNewlineBlockEditsMatchReparse() {
    let state = stateAt('\na\n', [0], 0, [0], 1);
    state = pressEnter(state);
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks.length, parseDocument(serializeDocument(state.document)).blocks.length);
    state = stateAt('\na\n', [0], 1, [0], 0);
    state = pressEnter(state);
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks.length, parseDocument(serializeDocument(state.document)).blocks.length);

    state = stateAt('\n*a*\n', [0], 0, [0], 1);
    state = pressEnter(state);
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks.length, parseDocument(serializeDocument(state.document)).blocks.length);

    state = stateAt('\t\n\na', [0], 0);
    state = applyCommand(state, 'ordered-list');
    assertRenderRoundTrip(state);
    let raw = serializeDocument(state.document);
    assertFalse(raw.includes('\t'));
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertFalse(rendered.textContent.includes('\t'));

    state = stateAt('\t\n\na', [0], 0);
    state = applyCommand(state, 'heading');
    assertRenderRoundTrip(state);
    raw = serializeDocument(state.document);
    assertFalse(raw.includes('\t'));
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertFalse(rendered.textContent.includes('\t'));

    state = stateAt('> \n1. one', [0, 'children', 0], 0, [1, 'items', 0], 3);
    state = applyCommand(state, 'blockquote');
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks.length, parseDocument(serializeDocument(state.document)).blocks.length);

    state = createEditorState('---\n> ');
    state = {...state, selection: createSelection(
        createAnchor([1, 'children', 0], 0),
        createAnchor([1, 'children', 0], 0),
    )};
    state = applyCommand(state, 'blockquote');
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks.length, parseDocument(serializeDocument(state.document)).blocks.length);

    state = stateAt('> <>a\n>  ', [0, 'children', 0], 2);
    state = applyCommand(state, 'bullet-list');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('li')?.textContent, '<>a');
    assertEqual(rendered.querySelector('li br'), null);

    for (const command of ['ordered-list', 'bullet-list']) {
        state = stateAt('>>> multi\n ', [0, 'children', 0], 0);
        state = applyCommand(state, command);
        assertRenderRoundTrip(state);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('li')?.textContent, 'multi');
        assertEqual(rendered.querySelector('li br'), null);
    }
}

export function testCodeBlockAfterLiteralFenceParagraphKeepsReparseEquivalent() {
    let state = createEditorState('```\n-# s');
    state = {...state, selection: createSelection(createAnchor([1], 0), createAnchor([1], 1))};
    state = applyCommand(state, 'code-block');
    assertRenderRoundTrip(state);
    const raw = serializeDocument(state.document);
    assertEqual(raw, '\\`\\`\\`\n```\ns\n```\n\n');
    const rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelectorAll('pre').length, 1);
    assertEqual(rendered.querySelector('pre code')?.textContent, 's');
    assertEqual(rendered.querySelector('p')?.textContent, '```');
}


export function testFenceContextScanningCoversInterveningBlocksQuotesAndPastes() {
    let state = stateAt('```\n\nx\n\ny', [2], 0, [2], 1);
    state = applyCommand(state, 'code-block');
    assertRenderRoundTrip(state);
    assertEqual(
        state.document.blocks.map((block) => block.type).join(','),
        'paragraph,paragraph,codeBlock,paragraph',
    );
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('p')?.textContent, '```');
    assertEqual(rendered.querySelector('pre code')?.textContent, 'y');
    assertTrue(serializeDocument(state.document).startsWith('\\`\\`\\`'));

    state = stateAt('> ```\n>\n> x\n>\n> y', [0, 'children', 2], 0, [0, 'children', 2], 1);
    state = applyCommand(state, 'code-block');
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 4);
    assertEqual(
        state.document.blocks[0].contentDoc.blocks.map((block) => block.type).join(','),
        'paragraph,paragraph,codeBlock,paragraph',
    );

    state = stateAt('```\n\nx', [1], 1);
    state = pasteMarkdown(state, '\n\n```\nc\n```');
    assertRenderRoundTrip(state);
    assertEqual(
        state.document.blocks.map((block) => block.type).join(','),
        'paragraph,paragraph,paragraph,codeBlock',
    );
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('p')?.textContent, '```');
    assertEqual(rendered.querySelector('pre code')?.textContent, 'c');
    assertTrue(serializeDocument(state.document).startsWith('\\`\\`\\`'));

    state = createEditorState('```\n\nx\n\n>>> y');
    const multilinePath = [2, 'children', 0];
    state = {...state, selection: createSelection(
        createAnchor(multilinePath, 0),
        createAnchor(multilinePath, 1),
    )};
    state = applyCommand(state, 'code-block');
    assertRenderRoundTrip(state);
    assertTrue(serializeDocument(state.document).startsWith('\\`\\`\\`'));
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('p')?.textContent, '```');
    assertEqual(rendered.querySelector('blockquote pre code')?.textContent, 'y');
}

export function testLeadingInlineCodeSpansSurviveDirtyLineEscaping() {
    let state = stateAt('```a```x', [0], 2);
    state = insertText(state, 'b');
    assertRenderRoundTrip(state);
    assertEqual(serializeDocument(state.document), '```a```xb');
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'axb');
    assertEqual(rendered.querySelector('code')?.textContent, 'a');

    state = stateAt('```a```x', [0], 1, [0], 2);
    state = applyCommand(state, 'bold');
    assertRenderRoundTrip(state);
    assertEqual(serializeDocument(state.document), '```a```**x**');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, 'ax');
    assertEqual(rendered.querySelector('code')?.textContent, 'a');
    assertEqual(rendered.querySelector('strong')?.textContent, 'x');

    state = stateAt('`c``c``c`', [0], 5, [0], 6);
    const originalVisible = inlineVisibleText(state.document.blocks[0].inline);
    state = applyCommand(state, 'bold');
    assertRenderRoundTrip(state);
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, originalVisible);

    for (const source of [
        '```a```x',
        '```a``` x',
        '```a```**b**',
        '```a```||sp||',
        '- ```a```x',
        '> ```a```x',
    ]) {
        const parsed = parseDocument(source);
        const initialVisible = inlineVisibleText(parsed.blocks[0].inline
            ?? parsed.blocks[0].contentDoc?.blocks[0]?.inline
            ?? parsed.blocks[0].items?.[0]?.inline
            ?? []);
        for (const offset of new Set([0, 1, initialVisible.length])) {
            let candidate = source.startsWith('> ')
                ? stateAt(source, [0, 'children', 0], offset)
                : source.startsWith('- ')
                    ? stateAt(source, [0, 'items', 0], offset)
                    : stateAt(source, [0], offset);
            candidate = insertText(candidate, 'Z');
            assertRenderRoundTrip(candidate);
            rendered = document.createElement('div');
            rendered.append(render(candidate.document));
            assertEqual(
                rendered.textContent,
                `${initialVisible.slice(0, offset)}Z${initialVisible.slice(offset)}`,
                `${source} insert at ${offset}`,
            );
        }
    }

    state = stateAt('- one\n  ```a```x', [0, 'items', 0], 6);
    state = insertText(state, 'Z');
    assertRenderRoundTrip(state);
    assertEqual(serializeDocument(state.document), '- one\n  ```a```xZ');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('code')?.textContent, 'a');
}

export function testMixedInlineToolbarSelectionsChooseParseSafeMarkers() {
    const cases = [
        ['x**b**y', 1, 3, 'by'],
        ['x**b**x', 1, 3, 'bx'],
        ['x**b**`c`', 1, 3, 'bc'],
        ['x**b**||sp||', 1, 3, 'bs'],
        ['__u__**b**y', 1, 3, 'by'],
    ];
    for (const [source, start, end, expectedEm] of cases) {
        const expectedText = inlineVisibleText(parseDocument(source).blocks[0].inline);
        let state = stateAt(source, [0], start, [0], end);
        state = applyCommand(state, 'italic');
        assertRenderRoundTrip(state);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.textContent, expectedText, `${source} visible text`);
        assertEqual(rendered.querySelector('em')?.textContent, expectedEm, `${source} italic range`);
        assertFalse(rendered.textContent.includes('*'), `${source} literal star`);
    }

    for (const source of [
        'x**b**y',
        'x**b**`c`',
        'x**b**||sp||',
        '__u__**b**y',
        'a*_b_*c',
        '**a *b* c**',
    ]) {
        const original = parseDocument(source).blocks[0].inline;
        const expectedText = inlineVisibleText(original);
        const total = expectedText.length;
        for (const command of ['bold', 'italic', 'underline', 'strikethrough', 'spoiler', 'inline-code']) {
            for (let start = 0; start < total; start++) {
                for (let end = start + 1; end <= total; end++) {
                    let state = stateAt(source, [0], start, [0], end);
                    state = applyCommand(state, command);
                    assertRenderRoundTrip(state);
                    const rendered = document.createElement('div');
                    rendered.append(render(state.document));
                    assertEqual(
                        rendered.textContent,
                        expectedText,
                        `${source} ${command} ${start}..${end}`,
                    );
                }
            }
        }
    }
}

export function testDirectCodeAndLinkInsertionsPreserveSeamsAndContainer() {
    for (const usePaste of [false, true]) {
        let state = stateAt('[link](https://e.test)', [0], 4);
        state = usePaste ? pasteMarkdown(state, '\\') : insertText(state, '\\');
        assertRenderRoundTrip(state);
        let rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('a')?.textContent, 'link\\');
        assertEqual(rendered.querySelector('a')?.getAttribute('href'), 'https://e.test');

        state = stateAt('[a](https://e.test) b', [0], 1);
        state = usePaste ? pasteMarkdown(state, '\\') : insertText(state, '\\');
        assertRenderRoundTrip(state);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('a')?.textContent, 'a\\');
        assertEqual(rendered.textContent, 'a\\ b');
    }

    for (const source of ['[label](https://e.test)', '[a](https://e.test) b']) {
        const parsed = parseDocument(source);
        const visible = inlineVisibleText(parsed.blocks[0].inline);
        const linkText = parsed.blocks[0].inline[0].children
            .map((node) => inlineVisibleText([node])).join('');
        for (const character of ['\\', ']', '[', '*', '_', '`']) {
            for (let offset = 0; offset <= linkText.length; offset++) {
                let state = stateAt(source, [0], offset);
                state = insertText(state, character);
                assertRenderRoundTrip(state);
                const rendered = document.createElement('div');
                rendered.append(render(state.document));
                const insertedInLink = offset > 0;
                const expectedLinkText = insertedInLink
                    ? `${linkText.slice(0, offset)}${character}${linkText.slice(offset)}`
                    : linkText;
                const expectedVisible = insertedInLink
                    ? expectedLinkText
                    : `${character}${linkText}`;
                assertEqual(rendered.querySelector('a')?.textContent, expectedLinkText);
                assertEqual(rendered.textContent, source.endsWith(' b')
                    ? `${expectedVisible} b`
                    : expectedVisible);
            }
        }
    }

    for (const source of ['`x``a``', '`a`x`b`', '`c``c``c`']) {
        const parsed = parseDocument(source);
        const visible = inlineVisibleText(parsed.blocks[0].inline);
        for (const character of ['X', '\\', '`']) {
            for (let offset = 0; offset <= visible.length; offset++) {
                let state = stateAt(source, [0], offset);
                state = insertText(state, character);
                assertRenderRoundTrip(state);
                const rendered = document.createElement('div');
                rendered.append(render(state.document));
                assertEqual(
                    rendered.textContent,
                    `${visible.slice(0, offset)}${character}${visible.slice(offset)}`,
                    `${source} ${JSON.stringify(character)} at ${offset}`,
                );
            }
        }
    }

    let state = stateAt('`x``a``', [0], 3);
    state = insertText(state, 'X');
    assertRenderRoundTrip(state);
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.textContent, '`xaX');
}

export function testPasteTrailingNewlineNormalizesCrLfAndWhitespaceSuffixes() {
    for (const source of ['a', 'a\n', 'a\r\n', 'a\r', ' \n', ' \r\n']) {
        const parsed = parseDocument(source);
        const visible = inlineVisibleText(parsed.blocks[0]?.inline ?? []);
        const offset = source.trim() === '' ? 0 : visible.length;
        for (const payload of ['X\n', '\n', 'X\n\nY\n', 'a\n\nb\n']) {
            let state = stateAt(source, [0], offset);
            state = pasteMarkdown(state, payload);
            assertRenderRoundTrip(state);
            const raw = serializeDocument(state.document);
            assertEqual(
                state.document.blocks.length,
                parseDocument(raw).blocks.length,
                `${JSON.stringify(source)} + ${JSON.stringify(payload)} => ${JSON.stringify(raw)}`,
            );
            assertFalse(raw.includes('\r\n\n'));
        }
    }

    let state = stateAt('a\r\n', [0], 1);
    state = pasteMarkdown(state, 'X\n');
    assertRenderRoundTrip(state);
    assertEqual(serializeDocument(state.document), 'aX\n\n');
    assertEqual(state.document.blocks.length, 2);

    state = stateAt(' \n', [0], 0);
    state = pasteMarkdown(state, 'X\n');
    assertRenderRoundTrip(state);
    assertEqual(serializeDocument(state.document), 'X\n\n');
    assertEqual(state.document.blocks.length, 2);
}

export function testLeadingMultiBacktickSpansStayParagraphsAfterTrailingContentRemoval() {
    for (const [source, padded] of [
        ['```a```x', '``` a ```'],
        ['````a````x', '```` a ````'],
        ['```a`b```x', '``` a`b ```'],
    ]) {
        const parsed = parseDocument(source);
        const firstCode = parsed.blocks[0].inline.find((node) => node.type === 'code');
        const codeText = firstCode.text;
        const visibleOffset = inlineVisibleText([firstCode]).length;
        const totalVisible = inlineVisibleText(parsed.blocks[0].inline).length;

        let state = stateAt(source, [0], visibleOffset);
        state = deleteForward(state);
        assertRenderRoundTrip(state);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].type, 'paragraph');
        assertEqual(serializeDocument(state.document), padded, `${source} deleteForward`);
        let rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('code')?.textContent, codeText);
        assertEqual(rendered.querySelector('pre'), null);

        state = stateAt(source, [0], totalVisible);
        state = deleteBackward(state);
        assertRenderRoundTrip(state);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].type, 'paragraph');
        assertEqual(serializeDocument(state.document), padded, `${source} deleteBackward`);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('code')?.textContent, codeText);

        state = stateAt(source, [0], visibleOffset);
        state = insertLineBreak(state);
        assertRenderRoundTrip(state);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].type, 'paragraph');
        assertEqual(serializeDocument(state.document), `${padded}\nx`, `${source} linebreak`);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('code')?.textContent, codeText);
        assertEqual(rendered.querySelectorAll('br').length, 1);

        state = stateAt(source, [0], visibleOffset);
        state = pressEnter(state);
        assertRenderRoundTrip(state);
        assertEqual(
            state.document.blocks.map((block) => block.type).join(','),
            'paragraph,paragraph',
        );
        assertEqual(serializeDocument(state.document), `${padded}\n\nx`);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('code')?.textContent, codeText);
        assertEqual(rendered.querySelector('pre'), null);
    }

    let state = stateAt('```a``` x', [0], 3);
    state = deleteBackward(state);
    assertRenderRoundTrip(state);
    assertEqual(serializeDocument(state.document), '``` a ``` ');
    let rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('code')?.textContent, 'a');
    assertEqual(rendered.textContent, 'a ');

    state = stateAt('````a```` x', [0], 3);
    state = deleteBackward(state);
    assertRenderRoundTrip(state);
    assertEqual(serializeDocument(state.document), '```` a ```` ');

    state = stateAt('  ```a```x', [0], 3);
    state = deleteForward(state);
    assertRenderRoundTrip(state);
    assertEqual(serializeDocument(state.document), '  ``` a ```');

    state = stateAt('```a```**b**', [0], 1);
    state = insertLineBreak(state);
    assertRenderRoundTrip(state);
    assertEqual(serializeDocument(state.document), '``` a ```\n**b**');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('code')?.textContent, 'a');
    assertEqual(rendered.querySelector('strong')?.textContent, 'b');

    state = stateAt('> ```a```x', [0, 'children', 0], 1);
    state = deleteForward(state);
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks[0].contentDoc.blocks[0].type, 'paragraph');
    assertEqual(serializeDocument(state.document), '> ``` a ```');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('blockquote code')?.textContent, 'a');
    assertEqual(rendered.querySelector('blockquote pre'), null);

    state = stateAt('> ```a```x', [0, 'children', 0], 1);
    state = insertLineBreak(state);
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks[0].type, 'paragraph');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('blockquote code')?.textContent, 'a');
    assertEqual(rendered.querySelector('blockquote pre'), null);

    state = stateAt('> ````a````x', [0, 'children', 0], 1);
    state = pressEnter(state);
    assertRenderRoundTrip(state);
    assertEqual(
        state.document.blocks[0].contentDoc.blocks.map((block) => block.type).join(','),
        'paragraph,paragraph',
    );

    state = stateAt('>>> ```a```x', [0, 'children', 0], 1);
    state = deleteForward(state);
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks[0].contentDoc.blocks[0].type, 'paragraph');
    assertEqual(serializeDocument(state.document), '>>> ``` a ```');

    state = stateAt('>>> ```a```x', [0, 'children', 0], 1);
    state = insertLineBreak(state);
    assertRenderRoundTrip(state);
    assertEqual(state.document.blocks[0].contentDoc.blocks.length, 1);
    assertEqual(state.document.blocks[0].contentDoc.blocks[0].type, 'paragraph');
    rendered = document.createElement('div');
    rendered.append(render(state.document));
    assertEqual(rendered.querySelector('blockquote code')?.textContent, 'a');
    assertEqual(rendered.querySelectorAll('br').length, 1);

    state = stateAt('>>> ```a```x', [0, 'children', 0], 1);
    state = pressEnter(state);
    assertRenderRoundTrip(state);
    assertEqual(
        state.document.blocks[0].contentDoc.blocks.map((block) => block.type).join(','),
        'paragraph,paragraph',
    );

    for (const source of [
        '- one\n  ```a```x',
        '- one\n  ````a````x',
    ]) {
        const ticks = source.includes('````') ? 4 : 3;
        const padded = `${'`'.repeat(ticks)} a ${'`'.repeat(ticks)}`;
        const boundary = 5;
        state = stateAt(source, [0, 'items', 0], boundary);
        state = deleteForward(state);
        assertRenderRoundTrip(state);
        assertEqual(serializeDocument(state.document), `- one\n  ${padded}`);
        rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('code')?.textContent, 'a');

        state = stateAt(source, [0, 'items', 0], boundary);
        state = insertLineBreak(state);
        assertRenderRoundTrip(state);
        assertEqual(serializeDocument(state.document), `- one\n  ${padded}\n  x`);
        assertEqual(state.document.blocks[0].items[0].inline.filter((node) => node.type === 'code').length, 1);

        state = stateAt(source, [0, 'items', 0], boundary);
        state = pressEnter(state);
        assertRenderRoundTrip(state);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].items.length, 2);
    }
}


export function testPartialCopyCutMarkdownIsSelfContained() {
    const cases = [
        ['a --- b', 2, 5, '---', '\\---'],
        ['a > b', 2, 5, '> b', '\\> b'],
        ['a # b', 2, 5, '# b', '\\# b'],
        ['a ## b', 2, 6, '## b', '\\## b'],
        ['a -# b', 2, 6, '-# b', '\\-# b'],
        ['a - b', 2, 5, '- b', '\\- b'],
        ['a + b', 2, 5, '+ b', '\\+ b'],
        ['a 1. b', 2, 6, '1. b', '1\\. b'],
        ['a_b_c', 1, 4, '_b_', '\\_b\\_'],
        ['foo_bar_baz', 3, 8, '_bar_', '\\_bar\\_'],
        ['a_b_c', 0, 5, 'a_b_c', 'a_b_c'],
    ];
    for (const [source, start, end, expectedPlain, expectedMarkdown] of cases) {
        const state = stateAt(source, [0], start, [0], end);
        const copied = copySelection(state);
        assertEqual(copied.plain, expectedPlain, `${source} copy plain`);
        assertEqual(copied.markdown, expectedMarkdown, `${source} copy markdown`);
        assertFalse(copied.markdown.includes('\u200b'));

        const pasted = pasteMarkdown(createEditorState(''), copied.markdown);
        assertRenderRoundTrip(pasted);
        assertEqual(pasted.document.blocks.length, 1, `${source} paste block count`);
        assertEqual(pasted.document.blocks[0].type, 'paragraph');
        const rendered = document.createElement('div');
        rendered.append(render(pasted.document));
        assertEqual(rendered.textContent, expectedPlain, `${source} pasted text`);
        assertEqual(rendered.querySelector('em'), null, `${source} no emphasis`);
        assertEqual(rendered.querySelector('hr'), null, `${source} no rule`);

        const cut = cutSelection(state);
        assertEqual(cut.plain, copied.plain);
        assertEqual(cut.markdown, copied.markdown);
        const cutPasted = pasteMarkdown(createEditorState(''), cut.markdown);
        assertRenderRoundTrip(cutPasted);
        const cutRendered = document.createElement('div');
        cutRendered.append(render(cutPasted.document));
        assertEqual(cutRendered.textContent, expectedPlain, `${source} cut pasted text`);
        assertEqual(cutRendered.querySelector('em'), null);
        assertEqual(cutRendered.querySelector('hr'), null);
    }

    let state = stateAt('a --- b', [0], 2, [0], 5);
    state = cutSelection(state).state;
    assertEqual(assertRenderRoundTrip(state), 'a  b');
    state = stateAt('a_b_c', [0], 1, [0], 4);
    state = cutSelection(state).state;
    assertEqual(assertRenderRoundTrip(state), 'ac');
}

export function testDomCopyCutPastePreservesLiteralBlockAndUnderscoreFragments() {
    const control = document.createElement('textarea');
    control.value = 'a --- b';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    try {
        const makeClipboard = () => ({
            data: {},
            setData(type, value) { this.data[type] = value; },
            getData(type) { return this.data[type] ?? ''; },
        });
        const dispatchClipboard = (type, clipboardData) => {
            const event = new Event(type, {bubbles: true, cancelable: true});
            Object.defineProperty(event, 'clipboardData', {value: clipboardData});
            editor.surface.dispatchEvent(event);
            assertTrue(event.defaultPrevented);
        };

        editor.surface.focus();
        editor.setSelection(createAnchor([0], 2), createAnchor([0], 5));
        const copyClipboard = makeClipboard();
        dispatchClipboard('copy', copyClipboard);
        assertEqual(copyClipboard.data['text/plain'], '\\---');
        assertEqual(copyClipboard.data['text/markdown'], '\\---');
        assertEqual(copyClipboard.data['text/x-wysiwyg-plain'], '---');

        editor.setValue('');
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        dispatchClipboard('paste', copyClipboard);
        let rendered = document.createElement('div');
        rendered.append(render(parseDocument(control.value)));
        assertEqual(rendered.textContent, '---');
        assertEqual(rendered.querySelector('hr'), null);

        editor.setValue('a --- b');
        editor.setSelection(createAnchor([0], 2), createAnchor([0], 5));
        const cutClipboard = makeClipboard();
        dispatchClipboard('cut', cutClipboard);
        assertEqual(cutClipboard.data['text/plain'], '\\---');
        assertEqual(cutClipboard.data['text/markdown'], '\\---');
        assertEqual(cutClipboard.data['text/x-wysiwyg-plain'], '---');

        editor.setValue('');
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        dispatchClipboard('paste', cutClipboard);
        rendered = document.createElement('div');
        rendered.append(render(parseDocument(control.value)));
        assertEqual(rendered.textContent, '---');
        assertEqual(rendered.querySelector('hr'), null);

        editor.setValue('a_b_c');
        editor.setSelection(createAnchor([0], 1), createAnchor([0], 4));
        const underscoreClipboard = makeClipboard();
        dispatchClipboard('copy', underscoreClipboard);
        assertEqual(underscoreClipboard.data['text/plain'], '\\_b\\_');
        assertEqual(underscoreClipboard.data['text/markdown'], '\\_b\\_');
        assertEqual(underscoreClipboard.data['text/x-wysiwyg-plain'], '_b_');

        editor.setValue('');
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        dispatchClipboard('paste', underscoreClipboard);
        rendered = document.createElement('div');
        rendered.append(render(parseDocument(control.value)));
        assertEqual(rendered.textContent, '_b_');
        assertEqual(rendered.querySelector('em'), null);
    } finally {
        editor.destroy();
        control.remove();
    }
}

export function testPartialListBlockConversionsPreserveTextOrderAndContent() {
    for (const command of ['blockquote', 'code-block']) {
        const selectedNodeText = (container, quoted) => {
            if (command === 'code-block') {
                return container.querySelector('pre code')?.textContent;
            }
            return container.querySelector(
                quoted ? 'blockquote blockquote' : 'blockquote',
            )?.textContent;
        };
        for (const [start, end, selectedText] of [
            [0, 1, 'o'],
            [1, 2, 'n'],
            [2, 3, 'e'],
        ]) {
            let state = stateAt('- one', [0, 'items', 0], start, [0, 'items', 0], end);
            state = applyCommand(state, command);
            assertRenderRoundTrip(state);
            let rendered = document.createElement('div');
            rendered.append(render(state.document));
            assertEqual(rendered.textContent, 'one', `${command} ${start}..${end} order`);
            assertEqual(
                selectedNodeText(rendered, false),
                selectedText,
                `${command} ${start}..${end} selected content`,
            );

            const nestedSource = '- one\n  - nested\n- two';
            state = stateAt(
                nestedSource,
                [0, 'items', 0],
                start,
                [0, 'items', 0],
                end,
            );
            state = applyCommand(state, command);
            assertRenderRoundTrip(state);
            rendered = document.createElement('div');
            rendered.append(render(state.document));
            assertEqual(
                rendered.textContent,
                'onenestedtwo',
                `${command} nested ${start}..${end} order`,
            );
            assertEqual(
                selectedNodeText(rendered, false),
                selectedText,
                `${command} nested ${start}..${end} selected content`,
            );

            if (command === 'code-block') {
                const quoteSource = '> - one\n>   - nested\n> - two';
                state = stateAt(
                    quoteSource,
                    [0, 'children', 0, 'items', 0],
                    start,
                    [0, 'children', 0, 'items', 0],
                    end,
                );
                state = applyCommand(state, command);
                assertRenderRoundTrip(state);
                rendered = document.createElement('div');
                rendered.append(render(state.document));
                assertEqual(
                    rendered.textContent,
                    'onenestedtwo',
                    `${command} quoted ${start}..${end} order`,
                );
                assertEqual(
                    rendered.querySelector('blockquote pre code')?.textContent,
                    selectedText,
                    `${command} quoted ${start}..${end} selected content`,
                );
            }
        }
    }
}


export function testPartialNestedListBlockConversionsPreserveOrder() {
    for (const command of ['blockquote', 'code-block']) {
        const blockText = (root) => (command === 'code-block'
            ? root.querySelector('pre code')?.textContent
            : root.querySelector('blockquote')?.textContent);
        for (const selection of [
            [0, 1, 'n'],
            [2, 3, 's'],
            [5, 6, 'd'],
        ]) {
            const [start, end, selectedText] = selection;
            for (const [source, path, expectedText] of [
                [
                    '- outer\n  - nested\n- after',
                    [0, 'items', 0, 'lists', 0, 'items', 0],
                    'outernestedafter',
                ],
                [
                    '- outer\n  - nested\n  - second\n- after',
                    [0, 'items', 0, 'lists', 0, 'items', 0],
                    'outernestedsecondafter',
                ],
                [
                    '- outer\n  - nested\n    - deep\n- after',
                    [0, 'items', 0, 'lists', 0, 'items', 0],
                    'outernesteddeepafter',
                ],
            ]) {
                let state = stateAt(source, path, start, path, end);
                state = applyCommand(state, command);
                assertRenderRoundTrip(state);
                const rendered = document.createElement('div');
                rendered.append(render(state.document));
                assertEqual(
                    rendered.textContent,
                    expectedText,
                    `${command} ${source} ${start}..${end} order`,
                );
                assertEqual(
                    blockText(rendered),
                    selectedText,
                    `${command} ${source} ${start}..${end} selected content`,
                );
            }
        }
    }
}

export function testMultiItemPartialListBlockConversionsPreserveOrder() {
    for (const command of ['blockquote', 'code-block']) {
        for (const [start, end, selectedText] of [
            [1, 2, 'ne\ntw'],
            [0, 2, 'one\ntw'],
            [1, 3, 'ne\ntwo'],
        ]) {
            let state = stateAt('- one\n- two', [0, 'items', 0], start, [0, 'items', 1], end);
            state = applyCommand(state, command);
            assertRenderRoundTrip(state);
            const rendered = document.createElement('div');
            rendered.append(render(state.document));
            assertEqual(
                rendered.textContent.replace(/\n/g, ''),
                'onetwo',
                `${command} multi-item ${start}..${end} order`,
            );
            if (command === 'code-block') {
                assertEqual(
                    rendered.querySelector('pre code')?.textContent,
                    selectedText,
                    `${command} multi-item ${start}..${end} selected`,
                );
            } else {
                assertEqual(
                    rendered.querySelector('blockquote')?.textContent.replace(/\n/g, ''),
                    selectedText.replace(/\n/g, ''),
                );
            }
        }
    }
}


export function testMultiItemPartialNestedListBlockConversionsPreserveOrder() {
    for (const command of ['blockquote', 'code-block']) {
        const source = '- outer\n  - first\n  - second\n- after';
        const firstPath = [0, 'items', 0, 'lists', 0, 'items', 0];
        const secondPath = [0, 'items', 0, 'lists', 0, 'items', 1];
        let state = stateAt(source, firstPath, 1, secondPath, 2);
        state = applyCommand(state, command);
        assertRenderRoundTrip(state);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(
            rendered.textContent.replace(/\n/g, ''),
            'outerfirstsecondafter',
            `${command} nested multi-item order`,
        );
        if (command === 'code-block') {
            assertEqual(
                rendered.querySelector('pre code')?.textContent,
                'irst\nse',
                `${command} nested multi-item selected`,
            );
        }
    }
}


export function testFullNestedListItemBlockConversionsPreserveLaterSiblings() {
    for (const command of ['blockquote', 'code-block']) {
        for (const [source, path, selectedText, expectedText] of [
            [
                '- outer\n  - nested\n  - second\n- after',
                [0, 'items', 0, 'lists', 0, 'items', 0],
                'nested',
                'outernestedsecondafter',
            ],
            [
                '- outer\n  - parent\n    - deep\n  - sibling\n- after',
                [0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 0],
                'deep',
                'outerparentdeepsiblingafter',
            ],
        ]) {
            let state = stateAt(source, path, 0, path, selectedText.length);
            state = applyCommand(state, command);
            assertRenderRoundTrip(state);
            const rendered = document.createElement('div');
            rendered.append(render(state.document));
            assertEqual(
                rendered.textContent.replace(/\n/g, ''),
                expectedText,
                `${command} full nested order`,
            );
            const block = command === 'code-block'
                ? rendered.querySelector('pre code')
                : rendered.querySelector('blockquote');
            assertEqual(block?.textContent, selectedText);
        }
    }
}


export function testPartialCodeBlockCopyCutMarkdownIsSelfContained() {
    const cases = [
        ['x **bold** y', 2, 10, '**bold**'],
        ['a --- b', 2, 5, '---'],
        ['# heading', 0, 2, '# '],
        ['> quote', 0, 1, '>'],
        ['a_b_c', 1, 4, '_b_'],
        ['a ``` b', 2, 5, '```'],
    ];
    for (const [content, start, end, expectedPlain] of cases) {
        const source = `\`\`\`\n${content}\n\`\`\``;
        const state = stateAt(source, [0], start, [0], end);
        const copied = copySelection(state);
        assertEqual(copied.plain, expectedPlain, `${content} code copy plain`);
        assertTrue(copied.markdown.includes('```'), `${content} code copy fenced`);
        assertFalse(copied.markdown.includes('\u200b'));

        const pasted = pasteMarkdown(createEditorState(''), copied.markdown);
        assertRenderRoundTrip(pasted);
        assertEqual(pasted.document.blocks.length, 1, `${content} code paste blocks`);
        assertEqual(pasted.document.blocks[0].type, 'codeBlock');
        assertEqual(pasted.document.blocks[0].content, expectedPlain);
        const rendered = document.createElement('div');
        rendered.append(render(pasted.document));
        assertEqual(rendered.textContent, expectedPlain, `${content} code pasted text`);
        assertEqual(rendered.querySelector('strong'), null);
        assertEqual(rendered.querySelector('em'), null);
        assertEqual(rendered.querySelector('hr'), null);

        const cut = cutSelection(state);
        assertEqual(cut.plain, copied.plain);
        assertEqual(cut.markdown, copied.markdown);
        assertRenderRoundTrip(cut.state);
        assertEqual(cut.state.document.blocks[0].content, content.slice(0, start) + content.slice(end));
        const cutPasted = pasteMarkdown(createEditorState(''), cut.markdown);
        assertRenderRoundTrip(cutPasted);
        const cutRendered = document.createElement('div');
        cutRendered.append(render(cutPasted.document));
        assertEqual(cutRendered.textContent, expectedPlain);
        assertEqual(cutRendered.querySelector('strong'), null);
        assertEqual(cutRendered.querySelector('hr'), null);
    }

    const multilineContent = 'xx **b** yy\n---\nzz';
    const multilineSource = `\`\`\`\n${multilineContent}\n\`\`\``;
    const multilineState = stateAt(
        multilineSource,
        [0],
        0,
        [0],
        multilineContent.length - 1,
    );
    const multilineCopied = copySelection(multilineState);
    assertEqual(multilineCopied.plain, 'xx **b** yy\n---\nz');
    const multilinePasted = pasteMarkdown(createEditorState(''), multilineCopied.markdown);
    assertRenderRoundTrip(multilinePasted);
    assertEqual(multilinePasted.document.blocks.length, 1);
    assertEqual(multilinePasted.document.blocks[0].type, 'codeBlock');
    assertEqual(multilinePasted.document.blocks[0].content, 'xx **b** yy\n---\nz');
}

export function testDomCopyCutPastePartialCodeBlockIsSafe() {
    const control = document.createElement('textarea');
    control.value = '```\na --- b\n```';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    try {
        const makeClipboard = () => ({
            data: {},
            setData(type, value) { this.data[type] = value; },
            getData(type) { return this.data[type] ?? ''; },
        });
        const dispatchClipboard = (type, clipboardData) => {
            const event = new Event(type, {bubbles: true, cancelable: true});
            Object.defineProperty(event, 'clipboardData', {value: clipboardData});
            editor.surface.dispatchEvent(event);
            assertTrue(event.defaultPrevented);
        };

        editor.surface.focus();
        editor.setSelection(createAnchor([0], 2), createAnchor([0], 5));
        const copyClipboard = makeClipboard();
        dispatchClipboard('copy', copyClipboard);
        assertTrue(copyClipboard.data['text/markdown'].includes('---'));
        assertTrue(copyClipboard.data['text/markdown'].includes('```'));

        editor.setValue('');
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        dispatchClipboard('paste', copyClipboard);
        let rendered = document.createElement('div');
        rendered.append(render(parseDocument(control.value)));
        assertEqual(rendered.textContent, '---');
        assertEqual(rendered.querySelector('hr'), null);
        assertTrue(rendered.querySelector('pre code') !== null);

        editor.setValue('```\na_b_c\n```');
        editor.setSelection(createAnchor([0], 1), createAnchor([0], 4));
        const cutClipboard = makeClipboard();
        dispatchClipboard('cut', cutClipboard);
        assertTrue(cutClipboard.data['text/markdown'].includes('_b_'));
        assertEqual(editor.control.value, '```\nac\n```');

        editor.setValue('');
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        dispatchClipboard('paste', cutClipboard);
        rendered = document.createElement('div');
        rendered.append(render(parseDocument(control.value)));
        assertEqual(rendered.textContent, '_b_');
        assertEqual(rendered.querySelector('em'), null);
        assertTrue(rendered.querySelector('pre code') !== null);
    } finally {
        editor.destroy();
        control.remove();
    }
}

export function testContainedNestedListBlockConversionsPreserveSuffixAndSiblingOrder() {
    const cases = [
        [
            'blockquote',
            '- one\n  - two\n    - three\n  - four\n- five',
            [0, 'items', 0],
            0,
            [0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 0],
            4,
            'one\ntwo\nthre',
            'onetwothreefourfive',
        ],
        [
            'code-block',
            '- one\n  - two\n    - three\n  - four\n- five',
            [0, 'items', 0],
            0,
            [0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 0],
            4,
            'one\ntwo\nthre',
            'onetwothreefourfive',
        ],
        [
            'code-block',
            '> - one\n>   - two\n>     - three\n>   - four\n> - five',
            [0, 'children', 0, 'items', 0],
            0,
            [0, 'children', 0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 0],
            4,
            'one\ntwo\nthre',
            'onetwothreefourfive',
        ],
        [
            'blockquote',
            '- aa\n  - bb\n    - cdef\n  - dd\n- ee',
            [0, 'items', 0, 'lists', 0, 'items', 0],
            0,
            [0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 0],
            1,
            'bb\nc',
            'aabbcdefddee',
        ],
        [
            'code-block',
            '- aa\n  - bb\n    - cdef\n  - dd\n- ee',
            [0, 'items', 0, 'lists', 0, 'items', 0],
            0,
            [0, 'items', 0, 'lists', 0, 'items', 0, 'lists', 0, 'items', 0],
            1,
            'bb\nc',
            'aabbcdefddee',
        ],
        [
            'blockquote',
            '- one\n  - two\n- three\n  - four',
            [0, 'items', 0],
            1,
            [0, 'items', 1, 'lists', 0, 'items', 0],
            2,
            'ne\ntwo\nthree\nfo',
            'onetwothreefour',
        ],
        [
            'code-block',
            '- one\n  - two\n- three\n  - four',
            [0, 'items', 0],
            1,
            [0, 'items', 1, 'lists', 0, 'items', 0],
            2,
            'ne\ntwo\nthree\nfo',
            'onetwothreefour',
        ],
    ];
    for (const [
        command,
        source,
        startPath,
        startOffset,
        endPath,
        endOffset,
        selectedText,
        expectedText,
    ] of cases) {
        let state = stateAt(source, startPath, startOffset, endPath, endOffset);
        state = applyCommand(state, command);
        assertRenderRoundTrip(state);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(
            rendered.textContent.replace(/\n/g, ''),
            expectedText,
            `${command} contained nested order`,
        );
        let blockText;
        if (command === 'code-block') {
            blockText = rendered.querySelector('pre code')?.textContent;
        } else {
            const quotes = [...rendered.querySelectorAll('blockquote')];
            blockText = quotes[quotes.length - 1]?.textContent;
        }
        assertEqual(
            blockText?.replace(/\n/g, ''),
            selectedText.replace(/\n/g, ''),
            `${command} contained nested selected text`,
        );
    }
}


export function testHorizontalRuleBoundariesDeleteSymmetrically() {
    for (const [source, path, offset, operation, expected, expectedPath] of [
        [
            'above\n\n---\n\nbelow',
            [0],
            5,
            'forward',
            'above\n\nbelow',
            [0],
        ],
        [
            'above\n\n---\n\nbelow',
            [2],
            0,
            'backward',
            'above\n\nbelow',
            [1],
        ],
        [
            'above\n\n---',
            [0],
            5,
            'forward',
            'above',
            [0],
        ],
        [
            '---\n\n```\ncode\n```',
            [1],
            0,
            'backward',
            '```\ncode\n```',
            [0],
        ],
        [
            '```\ncode\n```\n\n---',
            [0],
            4,
            'forward',
            '```\ncode\n```',
            [0],
        ],
        [
            '> above\n>\n> ---\n>\n> below',
            [0, 'children', 0],
            5,
            'forward',
            '> above\n>\n> below',
            [0, 'children', 0],
        ],
        [
            '> above\n>\n> ---\n>\n> below',
            [0, 'children', 2],
            0,
            'backward',
            '> above\n>\n> below',
            [0, 'children', 1],
        ],
        [
            '> ---\n>\n> ```\n> code\n> ```',
            [0, 'children', 1],
            0,
            'backward',
            '> ```\n> code\n> ```',
            [0, 'children', 0],
        ],
        [
            '---\n\n> quote',
            [1, 'children', 0],
            0,
            'backward',
            '> quote',
            [0, 'children', 0],
        ],
        [
            '> quote\n\n---',
            [0, 'children', 0],
            5,
            'forward',
            '> quote',
            [0, 'children', 0],
        ],
        [
            '---\n\n- item',
            [1, 'items', 0],
            0,
            'backward',
            '- item',
            [0, 'items', 0],
        ],
        [
            '- item\n\n---',
            [0, 'items', 0],
            4,
            'forward',
            '- item',
            [0, 'items', 0],
        ],
        [
            '> ---\n>\n> - item',
            [0, 'children', 1, 'items', 0],
            0,
            'backward',
            '> - item',
            [0, 'children', 0, 'items', 0],
        ],
        [
            '---\n\n> - item',
            [1, 'children', 0, 'items', 0],
            0,
            'backward',
            '> - item',
            [0, 'children', 0, 'items', 0],
        ],
        [
            '- item\n\n---',
            [0, 'items', 0],
            4,
            'forward',
            '- item',
            [0, 'items', 0],
        ],
        [
            '- outer\n  - child\n\n---\n\nbelow',
            [0, 'items', 0, 'lists', 0, 'items', 0],
            5,
            'forward',
            '- outer\n  - child\n\nbelow',
            [0, 'items', 0, 'lists', 0, 'items', 0],
        ],
        [
            '> - outer\n>   - child\n>\n> ---',
            [0, 'children', 0, 'items', 0, 'lists', 0, 'items', 0],
            5,
            'forward',
            '> - outer\n>   - child',
            [0, 'children', 0, 'items', 0, 'lists', 0, 'items', 0],
        ],
        [
            '# head\n\n---',
            [0],
            4,
            'forward',
            '# head',
            [0],
        ],
        [
            '---\n\n## head',
            [1],
            0,
            'backward',
            '## head',
            [0],
        ],
        [
            '-# sub\n\n---',
            [0],
            3,
            'forward',
            '-# sub',
            [0],
        ],
        [
            '---\n\n-# sub',
            [1],
            0,
            'backward',
            '-# sub',
            [0],
        ],
    ]) {
        let state = stateAt(source, path, offset);
        state = operation === 'forward' ? deleteForward(state) : deleteBackward(state);
        assertEqual(
            assertRenderRoundTrip(state),
            expected,
            `${operation} ${JSON.stringify(source)} at ${path.join(',')} ${offset}`,
        );
        assertEqual(
            state.selection.anchor.path.join(','),
            expectedPath.join(','),
            `${operation} ${JSON.stringify(source)} caret path`,
        );
        assertEqual(state.selection.anchor.offset, operation === 'forward' ? offset : 0);
    }
}


export function testHorizontalRuleDeletionPreservesUntouchedSourceLexemes() {
    for (const [source, path, offset, operation, expected] of [
        [
            '>quote\n\n---',
            [0, 'children', 0],
            5,
            'forward',
            '>quote',
        ],
        [
            '---\n\n>quote',
            [1, 'children', 0],
            0,
            'backward',
            '>quote',
        ],
        [
            '```\n\n---',
            [0],
            3,
            'forward',
            '```',
        ],
        [
            '---\n\n```',
            [1],
            0,
            'backward',
            '```',
        ],
        [
            '> ```\n>\n> ---',
            [0, 'children', 0],
            3,
            'forward',
            '> ```',
        ],
        [
            '> >quote\n>\n> ---',
            [0, 'children', 0, 'children', 0],
            5,
            'forward',
            '> >quote',
        ],
        [
            '---\n\n```js\r\ncode\r\n```',
            [1],
            0,
            'backward',
            '```js\r\ncode\r\n```',
        ],
        [
            '```js\r\ncode\r\n```\r\n\r\n---',
            [0],
            4,
            'forward',
            '```js\r\ncode\r\n```',
        ],
    ]) {
        let state = stateAt(source, path, offset);
        state = operation === 'forward' ? deleteForward(state) : deleteBackward(state);
        assertEqual(
            assertRenderRoundTrip(state),
            expected,
            `${operation} HR deletion preserves source for ${JSON.stringify(source)}`,
        );
    }
}


export function testQuotedHorizontalRuleDeletionPreservesCRLFChildSources() {
    const codeQuote = '> ```js\r\n> code\r\n> ```';
    for (const [source, path, offset, operation, expected] of [
        [
            `${codeQuote}\r\n>\r\n> ---`,
            [0, 'children', 0],
            4,
            'forward',
            codeQuote,
        ],
        [
            `> ---\r\n>\r\n${codeQuote}`,
            [0, 'children', 1],
            0,
            'backward',
            codeQuote,
        ],
        [
            `> > \`\`\`js\r\n> > code\r\n> > \`\`\`\r\n> >\r\n> > ---`,
            [0, 'children', 0, 'children', 0],
            4,
            'forward',
            `> > \`\`\`js\r\n> > code\r\n> > \`\`\``,
        ],
        [
            `> > ---\r\n> >\r\n> > \`\`\`js\r\n> > code\r\n> > \`\`\``,
            [0, 'children', 0, 'children', 1],
            0,
            'backward',
            `> > \`\`\`js\r\n> > code\r\n> > \`\`\``,
        ],
        [
            '> first\r\n> second\r\n>\r\n> ---',
            [0, 'children', 0],
            12,
            'forward',
            '> first\r\n> second',
        ],
        [
            '> > ---\r\n> >\r\n> > first\r\n> > second',
            [0, 'children', 0, 'children', 1],
            0,
            'backward',
            '> > first\r\n> > second',
        ],
        [
            '> ```js\r> code\r> ```\r>\r> ---',
            [0, 'children', 0],
            4,
            'forward',
            '> ```js\r> code\r> ```',
        ],
    ]) {
        let state = stateAt(source, path, offset);
        state = operation === 'forward' ? deleteForward(state) : deleteBackward(state);
        assertEqual(
            assertRenderRoundTrip(state),
            expected,
            `${operation} quote HR deletion preserves line endings for ${JSON.stringify(source)}`,
        );
    }
}


export function testEmptyParagraphGapsSurviveHorizontalRuleDeletion() {
    for (const nextBlock of [
        '> q',
        '# h',
        '-# s',
        '```\ncode\n```',
        '- item',
        '1. item',
        '> > nested',
    ]) {
        const source = `a\n\n\n\n---\n${nextBlock}`;
        let state = stateAt(source, [1], 0);
        state = deleteForward(state);
        const raw = assertRenderRoundTrip(state);
        assertEqual(raw, `a\n\n\n\n${nextBlock}`, `forward HR ${nextBlock}`);
        assertEqual(
            state.document.blocks.map((block) => block.type).join(','),
            `paragraph,paragraph,${nextBlock.startsWith('>')
                ? 'blockquote'
                : nextBlock.startsWith('#')
                    ? 'heading'
                    : nextBlock.startsWith('-#')
                        ? 'subtext'
                        : nextBlock.startsWith('```')
                            ? 'codeBlock'
                            : 'list'}`,
        );
        assertEqual(parseDocument(raw).blocks.length, state.document.blocks.length);
    }

    let state = stateAt('> q\n---\n\n\n\nx', [2], 0);
    state = deleteBackward(state);
    const raw = assertRenderRoundTrip(state);
    assertEqual(raw, '> q\n\n\n\nx');
    assertEqual(
        state.document.blocks.map((block) => block.type).join(','),
        'blockquote,paragraph,paragraph',
    );
    assertEqual(parseDocument(raw).blocks.length, state.document.blocks.length);
}

export function testDeletingEmptyParagraphDropsWhitespaceGapLines() {
    for (const [source, expected, expectedTypes] of [
        ['a\n\n   \n\nb', 'a\n\nb', 'paragraph,paragraph'],
        ['# h\n\n   \n\n\nb', '# h\n\nb', 'heading,paragraph'],
        ['- item\n\n\n   \n> q', '- item\n\n> q', 'list,blockquote'],
    ]) {
        let state = stateAt(source, [1], 0);
        state = deleteBackward(state);
        const raw = assertRenderRoundTrip(state);
        assertEqual(raw, expected, `whitespace gap deletion for ${JSON.stringify(source)}`);
        assertEqual(state.document.blocks.map((block) => block.type).join(','), expectedTypes);
        assertEqual(parseDocument(raw).blocks.length, state.document.blocks.length);
    }
}

export function testMixedCrLfGapWhitespacePreservesNewlineCount() {
    for (const [source, path, offset, expected, expectedTypes] of [
        [
            '> q\r   \n\n\nx',
            [0, 'children', 0],
            1,
            '> qX\n\n\n\nx',
            'blockquote,paragraph,paragraph',
        ],
        [
            '# h\r   \n\n\nx',
            [0],
            1,
            '# hX\n\n\n\nx',
            'heading,paragraph,paragraph',
        ],
    ]) {
        let state = stateAt(source, path, offset);
        state = insertText(state, 'X');
        const raw = assertRenderRoundTrip(state);
        assertEqual(raw, expected, `mixed CR/LF gap ${JSON.stringify(source)}`);
        assertEqual(state.document.blocks.map((block) => block.type).join(','), expectedTypes);
        assertEqual(parseDocument(raw).blocks.length, state.document.blocks.length);
    }
}


export function testMixedCrLfGapWhitespacePreservesEmptyParagraphs() {
    for (const [source, expected] of [
        ['a\r\r \n\nb', 'a\n\n\n\nbX'],
        ['a\r\r\t\n\nb', 'a\n\n\n\nbX'],
    ]) {
        let state = stateAt(source, [2], 1);
        state = insertText(state, 'X');
        const raw = assertRenderRoundTrip(state);
        assertEqual(raw, expected, `mixed CR/LF insert ${JSON.stringify(source)}`);
        assertEqual(state.document.blocks.length, 3, `state blocks ${JSON.stringify(source)}`);
        assertEqual(parseDocument(raw).blocks.length, 3, `reparsed blocks ${JSON.stringify(source)}`);
        assertEqual(
            state.document.blocks.map((block) => block.type).join(','),
            'paragraph,paragraph,paragraph',
            `state block types ${JSON.stringify(source)}`,
        );
    }

    let state = stateAt('a\r\r \n\n\r\r \nb', [3], 0);
    state = deleteBackward(state);
    const raw = assertRenderRoundTrip(state);
    assertEqual(raw, 'a\n\n\n\nb', 'mixed CR/LF backward deletion');
    assertEqual(state.document.blocks.length, 3);
    assertEqual(parseDocument(raw).blocks.length, 3);
    assertEqual(raw.includes('\r\n'), false);
}


export function testHorizontalRuleDeletionKeepsAdjacentCleanEmptyParagraphs() {
    const kinds = [
        {name: 'paragraph', source: 'a', type: 'paragraph', path: [], offset: 1},
        {name: 'heading', source: '# h', type: 'heading', path: [], offset: 1},
        {name: 'subtext', source: '-# s', type: 'subtext', path: [], offset: 1},
        {name: 'list', source: '- item', type: 'list', path: ['items', 0], offset: 4},
        {name: 'ordered list', source: '1. item', type: 'list', path: ['items', 0], offset: 4},
        {name: 'quote', source: '> q', type: 'blockquote', path: ['children', 0], offset: 1},
        {
            name: 'nested quote',
            source: '> > q',
            type: 'blockquote',
            path: ['children', 0, 'children', 0],
            offset: 1,
        },
        {name: 'code', source: '```\ncode\n```', type: 'codeBlock', path: [], offset: 4},
    ];
    const quoteSource = (inner, depth) => {
        if (depth === 0) {
            return inner;
        }
        const marker = `${'> '.repeat(depth - 1)}>`;
        return inner.split('\n').map((line) => (
            line === '' ? marker : `${marker} ${line}`
        )).join('\n');
    };
    const containerPrefix = (depth, blockIndex) => {
        const path = [];
        for (let level = 0; level < depth; level++) {
            path.push(0, 'children');
        }
        path.push(blockIndex);
        return path;
    };
    const containerBlocks = (doc, depth) => {
        let blocks = doc.blocks;
        for (let level = 0; level < depth; level++) {
            blocks = blocks[0].contentDoc.blocks;
        }
        return blocks;
    };

    for (const depth of [0, 1, 2]) {
        for (const kind of kinds) {
            const label = `${kind.name} depth ${depth}`;
            const forwardSource = quoteSource(`${kind.source}\n---\n\n\n\ny`, depth);
            const forwardPath = [...containerPrefix(depth, 0), ...kind.path];
            let state = stateAt(forwardSource, forwardPath, kind.offset);
            state = deleteForward(state);
            const forwardRaw = assertRenderRoundTrip(state);
            assertEqual(
                forwardRaw,
                quoteSource(`${kind.source}\n\n\n\ny`, depth),
                `forward HR keeps empty paragraph after rule (${label})`,
            );
            const forwardBlocks = containerBlocks(state.document, depth);
            assertEqual(forwardBlocks.length, 3, `forward block count (${label})`);
            assertEqual(
                forwardBlocks.map((block) => block.type).join(','),
                `${kind.type},paragraph,paragraph`,
                `forward block types (${label})`,
            );
            assertEqual(forwardBlocks[1].inline.length, 0, `forward empty block (${label})`);

            const backwardSource = quoteSource(`a\n\n\n\n---\n${kind.source}`, depth);
            const backwardPath = [...containerPrefix(depth, 3), ...kind.path];
            state = stateAt(backwardSource, backwardPath, 0);
            state = deleteBackward(state);
            const backwardRaw = assertRenderRoundTrip(state);
            assertEqual(
                backwardRaw,
                quoteSource(`a\n\n\n\n${kind.source}`, depth),
                `backward HR keeps empty paragraph before rule (${label})`,
            );
            const backwardBlocks = containerBlocks(state.document, depth);
            assertEqual(backwardBlocks.length, 3, `backward block count (${label})`);
            assertEqual(
                backwardBlocks.map((block) => block.type).join(','),
                `paragraph,paragraph,${kind.type}`,
                `backward block types (${label})`,
            );
            assertEqual(backwardBlocks[1].inline.length, 0, `backward empty block (${label})`);
        }
    }
}


export function testMixedFullAndPartialListCopyMarkdownIsSelfContained() {
    for (const [source, anchorPath, anchorOffset, focusPath, focusOffset, expectedPlain, expectedMarkdown, itemTexts] of [
        [
            '- one\n- two',
            [0, 'items', 0],
            0,
            [0, 'items', 1],
            1,
            'one\nt',
            '- one\n- t',
            ['one', 't'],
        ],
        [
            '- one\n- two',
            [0, 'items', 1],
            3,
            [0, 'items', 0],
            1,
            'ne\ntwo',
            '- ne\n- two',
            ['ne', 'two'],
        ],
        [
            '- one\n- two',
            [0, 'items', 0],
            1,
            [0, 'items', 1],
            3,
            'ne\ntwo',
            '- ne\n- two',
            ['ne', 'two'],
        ],
        [
            '1. first\n2. second',
            [0, 'items', 0],
            0,
            [0, 'items', 1],
            2,
            'first\nse',
            '1. first\n2. se',
            ['first', 'se'],
        ],
        [
            '- outer\n  - one\n  - two\n- last',
            [0, 'items', 0, 'lists', 0, 'items', 0],
            0,
            [0, 'items', 0, 'lists', 0, 'items', 1],
            1,
            'one\nt',
            '  - one\n  - t',
            ['one', 't'],
        ],
        [
            '- outer\n  - one\n  - two\n- last',
            [0, 'items', 0, 'lists', 0, 'items', 1],
            3,
            [0, 'items', 0, 'lists', 0, 'items', 0],
            1,
            'ne\ntwo',
            '  - ne\n  - two',
            ['ne', 'two'],
        ],
        [
            '- one\n  - nested\n- two',
            [0, 'items', 0],
            0,
            [0, 'items', 1],
            1,
            'one\n\nnested\n\nt',
            '- one\n\n  - nested\n\n- t',
            null,
        ],
    ]) {
        const state = stateAt(source, anchorPath, anchorOffset, focusPath, focusOffset);
        const copied = copySelection(state);
        const label = `${JSON.stringify(source)} ${anchorPath.join(',')}..${focusPath.join(',')}`;
        assertEqual(copied.plain, expectedPlain, `copy plain ${label}`);
        assertEqual(copied.markdown, expectedMarkdown, `copy markdown ${label}`);
        assertFalse(copied.markdown.includes('\u200b'), `copy sentinel ${label}`);

        const pasted = pasteMarkdown(createEditorState(''), copied.markdown);
        assertRenderRoundTrip(pasted);
        assertEqual(
            serializeDocument(pasted.document),
            copied.markdown,
            `pasted markdown round-trip ${label}`,
        );
        assertEqual(
            selectionToPlainTextForWholeDocument(pasted.document),
            copied.plain,
            `pasted whole plain ${label}`,
        );
        if (itemTexts !== null) {
            assertEqual(pasted.document.blocks.length, 1, `pasted blocks ${label}`);
            assertEqual(pasted.document.blocks[0].type, 'list', `pasted list ${label}`);
            assertEqual(pasted.document.blocks[0].items.length, 2, `pasted items ${label}`);
            assertEqual(
                pasted.document.blocks[0].items.map((item) => inlineVisibleText(item.inline ?? [])).join('|'),
                itemTexts.join('|'),
                `pasted item text ${label}`,
            );
        }

        const cut = cutSelection(state);
        assertEqual(cut.plain, copied.plain, `cut plain ${label}`);
        assertEqual(cut.markdown, copied.markdown, `cut markdown ${label}`);
        assertRenderRoundTrip(cut.state);
        const cutPasted = pasteMarkdown(createEditorState(''), cut.markdown);
        assertRenderRoundTrip(cutPasted);
        assertEqual(
            selectionToPlainTextForWholeDocument(cutPasted.document),
            copied.plain,
            `cut pasted whole plain ${label}`,
        );
    }
}


export function testListCopyMarkdownPreservesContinuationIndentation() {
    const cases = [
        [
            'root soft break full item',
            '- line1\n  line2\n- two',
            [0, 'items', 0],
            0,
            [0, 'items', 0],
            11,
            'line1\nline2',
            '- line1\n  line2',
        ],
        [
            'root hard break full item',
            '- line1\\\n  line2\n- two',
            [0, 'items', 0],
            0,
            [0, 'items', 0],
            11,
            'line1\nline2',
            '- line1\\\n  line2',
        ],
        [
            'nested soft break full item',
            '- outer\n  - line1\n    line2\n  - two',
            [0, 'items', 0, 'lists', 0, 'items', 0],
            0,
            [0, 'items', 0, 'lists', 0, 'items', 0],
            11,
            'line1\nline2',
            '  - line1\n    line2',
        ],
        [
            'nested hard break full item',
            '- outer\n  - line1\\\n    line2\n  - two',
            [0, 'items', 0, 'lists', 0, 'items', 0],
            0,
            [0, 'items', 0, 'lists', 0, 'items', 0],
            11,
            'line1\nline2',
            '  - line1\\\n    line2',
        ],
        [
            'partial first item with full sibling',
            '- line1\n  line2\n- two',
            [0, 'items', 0],
            2,
            [0, 'items', 1],
            3,
            'ne1\nline2\ntwo',
            '- ne1\n  line2\n- two',
        ],
        [
            'partial first item with full sibling reversed',
            '- line1\n  line2\n- two',
            [0, 'items', 1],
            3,
            [0, 'items', 0],
            2,
            'ne1\nline2\ntwo',
            '- ne1\n  line2\n- two',
        ],
    ];
    for (const [
        label,
        source,
        anchorPath,
        anchorOffset,
        focusPath,
        focusOffset,
        expectedPlain,
        expectedMarkdown,
    ] of cases) {
        const state = stateAt(source, anchorPath, anchorOffset, focusPath, focusOffset);
        const copied = copySelection(state);
        assertEqual(copied.plain, expectedPlain, `${label} copy plain`);
        assertEqual(copied.markdown, expectedMarkdown, `${label} copy markdown`);
        assertFalse(copied.markdown.includes('\u200b'), `${label} copy sentinel`);

        const pasted = pasteMarkdown(createEditorState(''), copied.markdown);
        assertRenderRoundTrip(pasted);
        assertEqual(serializeDocument(pasted.document), expectedMarkdown, `${label} paste raw`);
        assertEqual(
            selectionToPlainTextForWholeDocument(pasted.document),
            expectedPlain,
            `${label} paste plain`,
        );

        const cut = cutSelection(state);
        assertEqual(cut.plain, copied.plain, `${label} cut plain`);
        assertEqual(cut.markdown, copied.markdown, `${label} cut markdown`);
        assertRenderRoundTrip(cut.state);
        const cutPasted = pasteMarkdown(createEditorState(''), cut.markdown);
        assertRenderRoundTrip(cutPasted);
        assertEqual(serializeDocument(cutPasted.document), expectedMarkdown, `${label} cut paste raw`);
        assertEqual(
            selectionToPlainTextForWholeDocument(cutPasted.document),
            expectedPlain,
            `${label} cut paste plain`,
        );
    }
}


export function testListMergesReconcileChildListsAcrossContainers() {
    const quoteSource = (inner, depth) => {
        if (depth === 0) {
            return inner;
        }
        const marker = `${'> '.repeat(depth - 1)}>`;
        return inner.split('\n').map((line) => (
            line === '' ? marker : `${marker} ${line}`
        )).join('\n');
    };
    const containerPrefix = (depth, blockIndex) => {
        const path = [];
        for (let level = 0; level < depth; level++) {
            path.push(0, 'children');
        }
        path.push(blockIndex);
        return path;
    };
    const containerBlocks = (doc, depth) => {
        let blocks = doc.blocks;
        for (let level = 0; level < depth; level++) {
            blocks = blocks[0].contentDoc.blocks;
        }
        return blocks;
    };
    const assertMergedChildState = (state, depth, rootText) => {
        const blocks = containerBlocks(state.document, depth);
        assertEqual(blocks.length, 1);
        assertEqual(blocks[0].type, 'list');
        assertEqual(blocks[0].items.length, 1);
        const item = blocks[0].items[0];
        assertEqual(inlineVisibleText(item.inline ?? []), rootText);
        assertEqual(item.children.length, 1);
        assertEqual(
            item.children[0].items.map((child) => inlineVisibleText(child.inline ?? [])).join('|'),
            'child|child2',
        );
        const reparsedBlocks = containerBlocks(parseDocument(serializeDocument(state.document)), depth);
        assertEqual(reparsedBlocks[0].items[0].children.length, 1);
        assertEqual(
            reparsedBlocks[0].items[0].children[0].items
                .map((child) => inlineVisibleText(child.inline ?? [])).join('|'),
            'child|child2',
        );
    };

    const sourceInner = '- one\n  - child\n- a\n  - child2';
    const mergedInner = '- onea\n  - child\n  - child2';
    for (const depth of [0, 1, 2]) {
        const source = quoteSource(sourceInner, depth);
        const expected = quoteSource(mergedInner, depth);
        for (const [operation, itemIndex, offset] of [
            ['forward', 0, 3],
            ['backward', 1, 0],
        ]) {
            const path = [...containerPrefix(depth, 0), 'items', itemIndex];
            let state = stateAt(source, path, offset);
            state = operation === 'forward' ? deleteForward(state) : deleteBackward(state);
            const raw = assertRenderRoundTrip(state);
            assertEqual(raw, expected, `${operation} list merge child lists depth ${depth}`);
            assertMergedChildState(state, depth, 'onea');
        }
    }

    const mixedInner = '- one\n  - child\n- a\n  1. child2';
    const mixedExpected = '- onea\n  - child\n  1. child2';
    for (const depth of [0, 1]) {
        const path = [...containerPrefix(depth, 0), 'items', 0];
        let state = stateAt(quoteSource(mixedInner, depth), path, 3);
        state = deleteForward(state);
        assertEqual(
            assertRenderRoundTrip(state),
            quoteSource(mixedExpected, depth),
            `incompatible child lists stay distinct depth ${depth}`,
        );
        const item = containerBlocks(state.document, depth)[0].items[0];
        assertEqual(item.children.length, 2);
        assertEqual(
            item.children.map((child) => child.items
                .map((entry) => inlineVisibleText(entry.inline ?? [])).join('|')).join(','),
            'child,child2',
        );
    }

    for (const [label, sourceInner, expectedInner] of [
        [
            'deeper appended child list normalizes to sibling indent',
            '- one\n  - child\n- a\n    - child2',
            '- onea\n  - child\n  - child2',
        ],
        [
            'shallower appended child list stays a distinct nested list',
            '- one\n    - child\n- a\n  - child2',
            '- onea\n    - child\n  - child2',
        ],
    ]) {
        let state = stateAt(sourceInner, [0, 'items', 0], 3);
        state = deleteForward(state);
        assertEqual(
            assertRenderRoundTrip(state),
            expectedInner,
            `${label} forward`,
        );
        state = stateAt(sourceInner, [0, 'items', 1], 0);
        state = deleteBackward(state);
        assertEqual(
            assertRenderRoundTrip(state),
            expectedInner,
            `${label} backward`,
        );
    }
}


export function testCrossLeafNestedListDeletionReconcilesChildLists() {
    const quoteSource = (inner, depth) => {
        if (depth === 0) {
            return inner;
        }
        const marker = `${'> '.repeat(depth - 1)}>`;
        return inner.split('\n').map((line) => (
            line === '' ? marker : `${marker} ${line}`
        )).join('\n');
    };
    const containerPrefix = (depth, blockIndex) => {
        const path = [];
        for (let level = 0; level < depth; level++) {
            path.push(0, 'children');
        }
        path.push(blockIndex);
        return path;
    };
    const containerBlocks = (doc, depth) => {
        let blocks = doc.blocks;
        for (let level = 0; level < depth; level++) {
            blocks = blocks[0].contentDoc.blocks;
        }
        return blocks;
    };

    const sourceInner = '- one\n  - child\n- a\n  - child2';
    for (const depth of [0, 1, 2]) {
        const prefix = containerPrefix(depth, 0);
        const nestedPath = [...prefix, 'items', 0, 'lists', 0, 'items', 0];
        const siblingPath = [...prefix, 'items', 1];
        for (const [anchorPath, focusPath] of [
            [nestedPath, siblingPath],
            [siblingPath, nestedPath],
        ]) {
            for (const [operation, expectedChildTexts, expectedInner] of [
                ['insert', ['Xa', 'child2'], '- one\n  - Xa\n  - child2'],
                ['backward', ['a', 'child2'], '- one\n  - a\n  - child2'],
                ['forward', ['a', 'child2'], '- one\n  - a\n  - child2'],
            ]) {
                let state = stateAt(
                    quoteSource(sourceInner, depth),
                    anchorPath,
                    0,
                    focusPath,
                    0,
                );
                state = operation === 'insert'
                    ? insertText(state, 'X')
                    : operation === 'backward'
                        ? deleteBackward(state)
                        : deleteForward(state);
                const raw = assertRenderRoundTrip(state);
                assertEqual(
                    raw,
                    quoteSource(expectedInner, depth),
                    `${operation} cross-leaf nested list depth ${depth}`,
                );
                const blocks = containerBlocks(state.document, depth);
                assertEqual(blocks.length, 1);
                assertEqual(blocks[0].type, 'list');
                assertEqual(blocks[0].items.length, 1);
                const item = blocks[0].items[0];
                assertEqual(inlineVisibleText(item.inline ?? []), 'one');
                assertEqual(item.children.length, 1);
                assertEqual(
                    item.children[0].items
                        .map((child) => inlineVisibleText(child.inline ?? [])).join('|'),
                    expectedChildTexts.join('|'),
                );
            }
        }
    }
}


export function testListOrderingConversionsReconcileSiblingChildLists() {
    const quoteSource = (inner, depth) => {
        if (depth === 0) {
            return inner;
        }
        const marker = `${'> '.repeat(depth - 1)}>`;
        return inner.split('\n').map((line) => (
            line === '' ? marker : `${marker} ${line}`
        )).join('\n');
    };
    const listBlockPath = (depth) => {
        const path = [];
        for (let level = 0; level < depth; level++) {
            path.push(0, 'children');
        }
        path.push(0);
        return path;
    };
    const containerBlocks = (doc, depth) => {
        let blocks = doc.blocks;
        for (let level = 0; level < depth; level++) {
            blocks = blocks[0].contentDoc.blocks;
        }
        return blocks;
    };
    const childItemSuffix = ['items', 0, 'lists', 0, 'items', 0];
    const cases = [
        {
            name: 'ordered child to bullet',
            source: '- x\n  1. x\n  - one',
            command: 'bullet-list',
            anchor: childItemSuffix,
            anchorOffset: 0,
            focus: childItemSuffix,
            focusOffset: 0,
            expectedInner: '- x\n  - x\n  - one',
            expectedAnchor: childItemSuffix,
            expectedFocus: childItemSuffix,
            ordered: false,
        },
        {
            name: 'bullet child to ordered',
            source: '- x\n  - x\n  1. one',
            command: 'ordered-list',
            anchor: childItemSuffix,
            anchorOffset: 0,
            focus: childItemSuffix,
            focusOffset: 0,
            expectedInner: '- x\n  1. x\n  1. one',
            expectedAnchor: childItemSuffix,
            expectedFocus: childItemSuffix,
            ordered: true,
        },
        {
            name: 'second ordered child to bullet remaps caret',
            source: '- x\n  - x\n  1. one',
            command: 'bullet-list',
            anchor: ['items', 0, 'lists', 1, 'items', 0],
            anchorOffset: 0,
            focus: ['items', 0, 'lists', 1, 'items', 0],
            focusOffset: 0,
            expectedInner: '- x\n  - x\n  - one',
            expectedAnchor: ['items', 0, 'lists', 0, 'items', 1],
            expectedFocus: ['items', 0, 'lists', 0, 'items', 1],
            ordered: false,
        },
        {
            name: 'second bullet child to ordered remaps caret',
            source: '- x\n  1. x\n  - one',
            command: 'ordered-list',
            anchor: ['items', 0, 'lists', 1, 'items', 0],
            anchorOffset: 0,
            focus: ['items', 0, 'lists', 1, 'items', 0],
            focusOffset: 0,
            expectedInner: '- x\n  1. x\n  1. one',
            expectedAnchor: ['items', 0, 'lists', 0, 'items', 1],
            expectedFocus: ['items', 0, 'lists', 0, 'items', 1],
            ordered: true,
        },
        {
            name: 'multi-list span to bullet at zero endpoint',
            source: '- x\n  1. x\n  - one',
            command: 'bullet-list',
            anchor: childItemSuffix,
            anchorOffset: 0,
            focus: ['items', 0, 'lists', 1, 'items', 0],
            focusOffset: 0,
            expectedInner: '- x\n  - x\n  - one',
            expectedAnchor: childItemSuffix,
            expectedFocus: ['items', 0, 'lists', 0, 'items', 1],
            ordered: false,
        },
        {
            name: 'multi-list full span to bullet',
            source: '- x\n  1. x\n  - one',
            command: 'bullet-list',
            anchor: childItemSuffix,
            anchorOffset: 0,
            focus: ['items', 0, 'lists', 1, 'items', 0],
            focusOffset: 1,
            expectedInner: '- x\n  - x\n  - one',
            expectedAnchor: childItemSuffix,
            expectedFocus: ['items', 0, 'lists', 0, 'items', 1],
            ordered: false,
        },
        {
            name: 'reverse multi-list span to ordered',
            source: '- x\n  - x\n  1. one',
            command: 'ordered-list',
            anchor: ['items', 0, 'lists', 1, 'items', 0],
            anchorOffset: 0,
            focus: childItemSuffix,
            focusOffset: 1,
            expectedInner: '- x\n  1. x\n  1. one',
            expectedAnchor: ['items', 0, 'lists', 0, 'items', 1],
            expectedFocus: childItemSuffix,
            ordered: true,
        },
    ];
    for (const depth of [0, 1, 2]) {
        const prefix = listBlockPath(depth);
        for (const entry of cases) {
            const label = `${entry.name} depth ${depth}`;
            let state = stateAt(
                quoteSource(entry.source, depth),
                [...prefix, ...entry.anchor],
                entry.anchorOffset,
                [...prefix, ...entry.focus],
                entry.focusOffset,
            );
            state = applyCommand(state, entry.command);
            const raw = assertRenderRoundTrip(state);
            assertEqual(raw, quoteSource(entry.expectedInner, depth), `${label} raw`);

            const blocks = containerBlocks(state.document, depth);
            assertEqual(blocks.length, 1, `${label} blocks`);
            assertEqual(blocks[0].type, 'list', `${label} list type`);
            const rootItem = blocks[0].items[0];
            assertEqual(rootItem.children.length, 1, `${label} child list count`);
            assertEqual(rootItem.children[0].ordered, entry.ordered, `${label} child ordered`);
            assertEqual(
                rootItem.children[0].items
                    .map((child) => inlineVisibleText(child.inline ?? [])).join('|'),
                'x|one',
                `${label} child text`,
            );
            const reparsed = parseDocument(raw);
            const reparsedBlocks = containerBlocks(reparsed, depth);
            assertEqual(
                reparsedBlocks[0].items[0].children.length,
                1,
                `${label} reparsed child list count`,
            );

            assertEqual(
                state.selection.anchor.path.join(','),
                [...prefix, ...entry.expectedAnchor].join(','),
                `${label} anchor path`,
            );
            assertEqual(state.selection.anchor.offset, entry.anchorOffset, `${label} anchor offset`);
            assertEqual(
                state.selection.focus.path.join(','),
                [...prefix, ...entry.expectedFocus].join(','),
                `${label} focus path`,
            );
            assertEqual(state.selection.focus.offset, entry.focusOffset, `${label} focus offset`);
        }
    }
}


export function testDomRejectedMaxlengthDropPreservesSelectionAndPendingEscape() {
    const previousCaretRangeFromPoint = document.caretRangeFromPoint;
    const editors = [];
    const controls = [];
    const makeDropEvent = (text) => {
        const event = new Event('drop', {bubbles: true, cancelable: true});
        Object.defineProperty(event, 'dataTransfer', {
            value: {
                types: ['text/plain'],
                getData(type) {
                    return type === 'text/plain' ? text : '';
                },
            },
        });
        Object.defineProperty(event, 'clientX', {value: 10});
        Object.defineProperty(event, 'clientY', {value: 10});
        return event;
    };
    try {
        const control = document.createElement('textarea');
        control.value = 'a';
        control.setAttribute('maxlength', '1');
        document.body.append(control);
        controls.push(control);
        const editor = attachCanonicalWysiwygEditor(control);
        editors.push(editor);
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 0), createAnchor([0], 0));
        const textNode = [...editor.surface.querySelector('p').childNodes]
            .find((node) => node.nodeType === Node.TEXT_NODE);
        const range = document.createRange();
        range.setStart(textNode, 1);
        range.collapse(true);
        document.caretRangeFromPoint = () => range;

        const beforeDomSelection = window.getSelection();
        assertEqual(beforeDomSelection.anchorNode, textNode);
        assertEqual(beforeDomSelection.anchorOffset, 0);
        const dropEvent = makeDropEvent('X');
        editor.surface.dispatchEvent(dropEvent);
        assertTrue(dropEvent.defaultPrevented);
        assertEqual(control.value, 'a');
        const selection = editor.getSelection();
        assertEqual(selection.anchor.path.join(','), '0');
        assertEqual(selection.anchor.offset, 0);
        assertEqual(selection.focus.path.join(','), '0');
        assertEqual(selection.focus.offset, 0);
        const afterDomSelection = window.getSelection();
        assertEqual(afterDomSelection.anchorNode, textNode);
        assertEqual(afterDomSelection.anchorOffset, 0);
        assertEqual(afterDomSelection.focusOffset, 0);
    } finally {
        document.caretRangeFromPoint = previousCaretRangeFromPoint;
        for (const editor of editors) {
            editor.destroy();
        }
        for (const control of controls) {
            control.remove();
        }
    }

    try {
        const control = document.createElement('textarea');
        control.value = '# Title';
        control.setAttribute('maxlength', '7');
        document.body.append(control);
        controls.push(control);
        const editor = attachCanonicalWysiwygEditor(control);
        editors.push(editor);
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 5), createAnchor([0], 5));
        const heading = editor.surface.querySelector('[role="heading"]');
        const textNode = [...heading.childNodes]
            .find((node) => node.nodeType === Node.TEXT_NODE);
        const beforeDomSelection = window.getSelection();
        assertEqual(beforeDomSelection.anchorNode, textNode);
        assertEqual(beforeDomSelection.anchorOffset, 5);

        const headingButton = editor.toolbar.querySelector('[data-wysiwyg-command="heading"]');
        const escapeEvent = new KeyboardEvent('keydown', {
            key: 'Escape',
            bubbles: true,
            cancelable: true,
        });
        editor.surface.dispatchEvent(escapeEvent);
        assertEqual(headingButton.getAttribute('aria-pressed'), 'false');
        assertTrue(editor.getState().pendingBlockEscape !== null);
        assertEqual(activeFormatting(editor.getState()).block.heading, false);

        const range = document.createRange();
        range.setStart(textNode, 1);
        range.collapse(true);
        document.caretRangeFromPoint = () => range;
        const dropEvent = makeDropEvent('Z');
        editor.surface.dispatchEvent(dropEvent);
        assertTrue(dropEvent.defaultPrevented);
        assertEqual(control.value, '# Title');
        assertEqual(headingButton.getAttribute('aria-pressed'), 'false');
        assertEqual(activeFormatting(editor.getState()).block.heading, false);
        assertTrue(editor.getState().pendingBlockEscape !== null);
        assertEqual(editor.getState().pendingBlockEscape.selection.anchor.path.join(','), '0');
        assertEqual(editor.getState().pendingBlockEscape.selection.anchor.offset, 5);
        const selection = editor.getSelection();
        assertEqual(selection.anchor.path.join(','), '0');
        assertEqual(selection.anchor.offset, 5);
        assertEqual(selection.focus.path.join(','), '0');
        assertEqual(selection.focus.offset, 5);
        const afterDomSelection = window.getSelection();
        assertEqual(afterDomSelection.anchorNode, textNode);
        assertEqual(afterDomSelection.anchorOffset, 5);
        assertEqual(afterDomSelection.focusOffset, 5);
    } finally {
        document.caretRangeFromPoint = previousCaretRangeFromPoint;
        for (const editor of editors) {
            editor.destroy();
        }
        for (const control of controls) {
            control.remove();
        }
    }
}


export function testPendingBlockEscapeAndPendingBreakReviewParity() {
    for (const [source, path, offset] of [
        ['# Title\n\nafter', [0], 7],
        ['- one\n- two', [0, 'items', 1], 3],
        ['> quoted\n\nafter', [0, 'children', 0], 6],
        ['```\ncode\n```\n\nafter', [0], 4],
    ]) {
        let state = stateAt(source, path, offset);
        state = applyEscape(state);
        assertTrue(state.pendingBlockEscape !== null);
        assertTrue(deleteBackward(state) === state, `Backspace preserves pending escape for ${source}`);
        assertTrue(deleteForward(state) === state, `Delete preserves pending escape for ${source}`);
        const entered = pressEnter(state);
        assertEqual(serializeDocument(entered.document).includes(source.split('\n')[0]), true);
        assertEqual(entered.pendingBlockEscape, null);
        assertEqual(entered.selection.anchor.path.join(','), '1');
        const shifted = insertLineBreak(state);
        assertEqual(serializeDocument(shifted.document), serializeDocument(entered.document));
    }

    let bounded = {...stateAt('# Title\n\naf', [0], 7), maxLength: 17};
    bounded = applyEscape(bounded);
    const rejected = insertText(bounded, '1234567890');
    assertEqual(serializeDocument(rejected.document), '# Title\n\naf');
    assertTrue(rejected.pendingBlockEscape !== null);
    assertTrue(deleteBackward(rejected) === rejected);

    let pending = stateAt('hi', [0], 2);
    pending = insertLineBreak(pending);
    assertEqual(serializeDocument(pending.document), 'hi');
    assertEqual(pending.pendingBreak.count, 1);
    pending = insertLineBreak(pending);
    assertEqual(pending.pendingBreak.count, 2);
    assertEqual(serializeDocument(insertText(pending, 'X').document), 'hi\n\nX');
    const removed = deleteBackward(pending);
    assertEqual(removed.pendingBreak.count, 1);
    assertEqual(serializeDocument(removed.document), 'hi');
    assertEqual(serializeDocument(insertText(deleteBackward(removed), 'X').document), 'hiX');

    let emptyPending = stateAt('', [0], 0);
    emptyPending = insertLineBreak(emptyPending);
    emptyPending = insertLineBreak(emptyPending);
    assertEqual(emptyPending.pendingBreak.count, 2);
    assertEqual(serializeDocument(insertText(emptyPending, 'X').document), '\\\n\\\nX');
}

export function testWordDeletionInlineCodeBoundaryAndListMergeReviewParity() {
    assertEqual(
        serializeDocument(deleteWordBackward(stateAt('hello world', [0], 5)).document),
        ' world',
    );
    assertEqual(
        serializeDocument(deleteWordForward(stateAt('hello world', [0], 6)).document),
        'hello ',
    );
    assertEqual(
        serializeDocument(deleteWordBackward(stateAt('- item\n- two', [0, 'items', 1], 0)).document),
        '- two',
    );
    assertEqual(
        serializeDocument(deleteWordForward(stateAt('before\n\nafter', [0], 6)).document),
        'before',
    );
    assertEqual(
        serializeDocument(deleteWordBackward(stateAt('before\n\nafter', [1], 0)).document),
        'after',
    );
    let soft = deleteWordBackward(stateAt('alpha\nbeta', [0], 10));
    assertEqual(serializeDocument(soft.document), 'alpha');
    assertEqual(soft.pendingBreak.side, 'trailing');
    assertEqual(serializeDocument(insertText(soft, 'x').document), 'alpha\nx');
    let strong = deleteWordBackward(stateAt('**alpha**\n**beta**', [0], 11));
    assertEqual(serializeDocument(strong.document), '**alpha**');
    assertEqual(serializeDocument(insertText(strong, 'x').document), '**alpha**\nx');
    let quoted = deleteWordBackward(stateAt('> alpha\n> beta', [0, 'children', 0], 10));
    assertEqual(serializeDocument(quoted.document), '> alpha');
    assertEqual(serializeDocument(insertText(quoted, 'x').document), '> alpha\n> x');
    let listed = deleteWordBackward(stateAt('- alpha\n  beta', [0, 'items', 0], 10));
    assertEqual(serializeDocument(listed.document), '- alpha');
    assertEqual(serializeDocument(insertText(listed, 'x').document), '- alpha\n  x');

    let merged = stateAt('- item\n\nafter', [1], 0);
    merged = deleteBackward(merged);
    assertEqual(serializeDocument(merged.document), '- itemafter');
    assertEqual(merged.selection.anchor.path.join(','), '0,items,0');
    assertEqual(merged.selection.anchor.offset, 4);
    assertEqual(serializeDocument(insertText(merged, 'X').document), '- itemXafter');

    assertEqual(
        serializeDocument(applyCommand(stateAt('`ab`', [0], 1, [0], 2), 'bold').document),
        '`ab`',
    );
    assertEqual(
        serializeDocument(applyCommand(stateAt('`ab`', [0], 0, [0], 2), 'italic').document),
        '`ab`',
    );
    assertEqual(
        serializeDocument(applyCommand(stateAt('a `b` cd', [0], 1, [0], 4), 'bold').document),
        'a `b` cd',
    );
    assertEqual(
        serializeDocument(applyCommand(stateAt('a `b` cd', [0], 1, [0], 4), 'inline-code').document),
        'a `b` cd',
    );

    assertEqual(
        serializeDocument(insertText(stateAt('hello **world** tail', [0], 11), 'X').document),
        'hello **world**X tail',
    );
    assertEqual(
        serializeDocument(insertText(stateAt('hello `world` tail', [0], 11), 'X').document),
        'hello `world`X tail',
    );
    assertEqual(
        serializeDocument(insertText(stateAt('**bold**', [0], 4), 'X').document),
        '**bold**X',
    );
    assertEqual(
        serializeDocument(insertText(stateAt('`code`', [0], 4), ' text').document),
        '`code` text',
    );
    assertEqual(activeFormatting(stateAt('**bold**', [0], 4)).inline.bold, true);
    assertEqual(activeFormatting(stateAt('hello **world** tail', [0], 11)).inline.bold, false);
}

export function testNestedListSelectionDeletionReviewParity() {
    let state = stateAt(
        '- one\n  - a\n  - b\n- two',
        [0, 'items', 0, 'lists', 0, 'items', 0],
        0,
        [0, 'items', 0, 'lists', 0, 'items', 1],
        1,
    );
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- one\n- two');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');
    assertEqual(state.selection.anchor.offset, 3);
    assertEqual(serializeDocument(insertText(state, 'X').document), '- oneX\n- two');

    state = stateAt(
        '- one\n  - a\n  - b\n- two',
        [0, 'items', 0],
        0,
        [0, 'items', 0, 'lists', 0, 'items', 1],
        1,
    );
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- two');
    assertEqual(state.selection.anchor.path.join(','), '0,items,0');
    assertEqual(state.selection.anchor.offset, 0);

    state = stateAt('- one\n- two', [0, 'items', 0], 0, [0, 'items', 1], 3);
    state = deleteBackward(state);
    assertEqual(serializeDocument(state.document), '- ');
    assertEqual(serializeDocument(insertText(state, 'X').document), '- X');
}

export function testPendingShiftEnterBoundaryMaterializationRoundTrips() {
    let state = stateAt('hi', [0], 2);
    state = insertLineBreak(state);
    assertEqual(assertRenderRoundTrip(state), 'hi');
    assertEqual(state.pendingBreak.side, 'trailing');
    assertEqual(state.pendingBreak.count, 1);
    state = insertText(state, 'X');
    assertEqual(assertRenderRoundTrip(state), 'hi\nX');
    assertEqual(state.selection.anchor.offset, 4);
    assertEqual(state.pendingBreak, null);

    let leading = stateAt('hi', [0], 0);
    leading = insertLineBreak(leading);
    assertEqual(assertRenderRoundTrip(leading), 'hi');
    assertEqual(leading.pendingBreak.side, 'leading');
    assertEqual(leading.pendingBreak.path.join(','), '0');
    leading = insertText(leading, 'X');
    assertEqual(assertRenderRoundTrip(leading), '\\\nXhi');
    assertEqual(leading.selection.anchor.offset, 2);
    assertEqual(leading.selection.anchor.path.join(','), '0');

    let leadingPaste = stateAt('hi', [0], 0);
    leadingPaste = insertLineBreak(leadingPaste);
    leadingPaste = pasteMarkdown(leadingPaste, 'X');
    assertEqual(assertRenderRoundTrip(leadingPaste), '\\\nXhi');
    assertEqual(leadingPaste.selection.anchor.offset, 2);

    let empty = stateAt('', [0], 0);
    empty = insertLineBreak(empty);
    assertEqual(assertRenderRoundTrip(empty), '');
    assertEqual(empty.pendingBreak.side, 'trailing');
    empty = insertText(empty, 'X');
    assertEqual(assertRenderRoundTrip(empty), '\\\nX');
    assertEqual(empty.selection.anchor.offset, 2);

    let repeated = stateAt('', [0], 0);
    repeated = insertLineBreak(repeated);
    repeated = insertLineBreak(repeated);
    assertEqual(repeated.pendingBreak.count, 2);
    repeated = insertText(repeated, 'X');
    assertEqual(assertRenderRoundTrip(repeated), '\\\n\\\nX');
    assertEqual(repeated.selection.anchor.offset, 3);

    let leadingRepeated = stateAt('hi', [0], 0);
    leadingRepeated = insertLineBreak(leadingRepeated);
    leadingRepeated = insertLineBreak(leadingRepeated);
    assertEqual(leadingRepeated.pendingBreak.count, 2);
    leadingRepeated = insertText(leadingRepeated, 'X');
    assertEqual(assertRenderRoundTrip(leadingRepeated), '\\\n\\\nXhi');
    assertEqual(leadingRepeated.selection.anchor.offset, 3);
}

export function testModifiedWordDeletionAcrossBlockBoundariesPreservesBlocks() {
    let rootBack = stateAt('hello world\n\nafter', [1], 0);
    rootBack = deleteWordBackward(rootBack);
    assertEqual(assertRenderRoundTrip(rootBack), 'hello \n\nafter');
    assertEqual(rootBack.document.blocks.length, 2);
    assertEqual(rootBack.selection.anchor.path.join(','), '1');
    assertEqual(rootBack.selection.anchor.offset, 0);
    rootBack = deleteWordBackward(rootBack);
    assertEqual(assertRenderRoundTrip(rootBack), 'after');
    assertEqual(rootBack.selection.anchor.path.join(','), '0');
    assertEqual(rootBack.selection.anchor.offset, 0);

    let rootForward = stateAt('before words\n\nafter more', [0], 12);
    rootForward = deleteWordForward(rootForward);
    assertEqual(assertRenderRoundTrip(rootForward), 'before words\n\n more');
    assertEqual(rootForward.document.blocks.length, 2);
    assertEqual(rootForward.selection.anchor.path.join(','), '0');
    assertEqual(rootForward.selection.anchor.offset, 12);
    rootForward = deleteWordForward(rootForward);
    assertEqual(assertRenderRoundTrip(rootForward), 'before words');
    assertEqual(rootForward.document.blocks.length, 1);

    let listBack = stateAt('- hello world\n- two', [0, 'items', 1], 0);
    listBack = deleteWordBackward(listBack);
    assertEqual(assertRenderRoundTrip(listBack), '- hello \n- two');
    assertEqual(listBack.document.blocks[0].items.length, 2);
    assertEqual(listBack.selection.anchor.path.join(','), '0,items,1');
    listBack = deleteWordBackward(listBack);
    assertEqual(assertRenderRoundTrip(listBack), '- two');
    assertEqual(listBack.document.blocks[0].items.length, 1);
    assertEqual(listBack.selection.anchor.path.join(','), '0,items,0');

    let listForward = stateAt('- hello\n- world wide', [0, 'items', 0], 5);
    listForward = deleteWordForward(listForward);
    assertEqual(assertRenderRoundTrip(listForward), '- hello\n- wide');
    assertEqual(listForward.document.blocks[0].items.length, 2);
    assertEqual(listForward.selection.anchor.path.join(','), '0,items,0');
    assertEqual(listForward.selection.anchor.offset, 5);
    listForward = deleteWordForward(listForward);
    assertEqual(assertRenderRoundTrip(listForward), '- hello');
    assertEqual(listForward.document.blocks[0].items.length, 1);

    let quoteBack = stateAt('> hello world\n>\n> after', [0, 'children', 1], 0);
    quoteBack = deleteWordBackward(quoteBack);
    assertEqual(assertRenderRoundTrip(quoteBack), '> hello \n>\n> after');
    assertEqual(quoteBack.document.blocks[0].contentDoc.blocks.length, 2);
    assertEqual(quoteBack.selection.anchor.path.join(','), '0,children,1');
    quoteBack = deleteWordBackward(quoteBack);
    assertEqual(assertRenderRoundTrip(quoteBack), '> after');
    assertEqual(quoteBack.document.blocks[0].contentDoc.blocks.length, 1);
    assertEqual(quoteBack.selection.anchor.path.join(','), '0,children,0');

    let quoteForward = stateAt('> before words\n>\n> after more', [0, 'children', 0], 12);
    quoteForward = deleteWordForward(quoteForward);
    assertEqual(assertRenderRoundTrip(quoteForward), '> before words\n>\n>  more');
    assertEqual(quoteForward.document.blocks[0].contentDoc.blocks.length, 2);
    assertEqual(quoteForward.selection.anchor.path.join(','), '0,children,0');
    quoteForward = deleteWordForward(quoteForward);
    assertEqual(assertRenderRoundTrip(quoteForward), '> before words');
    assertEqual(quoteForward.document.blocks[0].contentDoc.blocks.length, 1);

    let nested = stateAt(
        '- one\n  - alpha beta\n  - gamma',
        [0, 'items', 0, 'lists', 0, 'items', 1],
        0,
    );
    nested = deleteWordBackward(nested);
    assertEqual(assertRenderRoundTrip(nested), '- one\n  - alpha \n  - gamma');
    assertEqual(nested.document.blocks[0].items[0].children[0].items.length, 2);
    assertEqual(nested.selection.anchor.path.join(','), '0,items,0,lists,0,items,1');
}

export function testModifiedWordDeletionConsumesPendingBoundaryBreaks() {
    let trailing = stateAt('hi', [0], 2);
    trailing = insertLineBreak(trailing);
    assertEqual(trailing.pendingBreak.side, 'trailing');
    let consumed = deleteWordBackward(trailing);
    assertEqual(serializeDocument(consumed.document), 'hi');
    assertEqual(consumed.pendingBreak, null);
    assertEqual(consumed.selection.anchor.path.join(','), '0');
    assertEqual(consumed.selection.anchor.offset, 2);

    let trailingForward = stateAt('hi', [0], 2);
    trailingForward = insertLineBreak(trailingForward);
    consumed = deleteWordForward(trailingForward);
    assertEqual(serializeDocument(consumed.document), 'hi');
    assertEqual(consumed.pendingBreak, null);
    assertEqual(consumed.selection.anchor.offset, 2);

    let repeated = stateAt('hi', [0], 2);
    repeated = insertLineBreak(repeated);
    repeated = insertLineBreak(repeated);
    assertEqual(repeated.pendingBreak.count, 2);
    consumed = deleteWordForward(repeated);
    assertEqual(serializeDocument(consumed.document), 'hi');
    assertEqual(consumed.pendingBreak.count, 1);
    consumed = deleteWordForward(consumed);
    assertEqual(serializeDocument(consumed.document), 'hi');
    assertEqual(consumed.pendingBreak, null);
    consumed = deleteWordBackward(consumed);
    assertEqual(serializeDocument(consumed.document), '');

    let leadingForward = stateAt('hi', [0], 0);
    leadingForward = insertLineBreak(leadingForward);
    assertEqual(leadingForward.pendingBreak.side, 'leading');
    consumed = deleteWordForward(leadingForward);
    assertEqual(serializeDocument(consumed.document), 'hi');
    assertEqual(consumed.pendingBreak, null);
    assertEqual(consumed.selection.anchor.offset, 0);

    let leadingBackward = stateAt('hi', [0], 0);
    leadingBackward = insertLineBreak(leadingBackward);
    consumed = deleteWordBackward(leadingBackward);
    assertEqual(serializeDocument(consumed.document), 'hi');
    assertEqual(consumed.pendingBreak, null);
    assertEqual(consumed.selection.anchor.offset, 0);
}

export function testMultiBlockPasteMaterializesPendingBoundaryBreaksRoundTrip() {
    let empty = createEditorState('');
    empty = insertLineBreak(empty);
    empty = insertLineBreak(empty);
    let pasted = pasteMarkdown(empty, 'a\n\nb');
    assertEqual(assertRenderRoundTrip(pasted), '\\\n\\\na\n\nb');
    assertEqual(pasted.pendingBreak, null);
    assertEqual(pasted.document.blocks.length, 2);
    assertEqual(pasted.document.blocks[0].type, 'paragraph');
    assertEqual(pasted.document.blocks[0].inline[0].type, 'break');
    assertEqual(pasted.document.blocks[0].inline[0].kind, 'hard');
    assertEqual(pasted.document.blocks[0].inline[1].kind, 'hard');

    let emptySimple = createEditorState('');
    emptySimple = insertLineBreak(emptySimple);
    const simplePasted = pasteMarkdown(emptySimple, 'X');
    assertEqual(assertRenderRoundTrip(simplePasted), '\\\nX');
    assertEqual(simplePasted.pendingBreak, null);

    let leading = stateAt('hi', [0], 0);
    leading = insertLineBreak(leading);
    pasted = pasteMarkdown(leading, 'a\n\nb');
    assertEqual(assertRenderRoundTrip(pasted), '\\\na\n\nb\n\nhi');
    assertEqual(pasted.pendingBreak, null);
    assertEqual(pasted.document.blocks.length, 3);

    let leadingRepeated = stateAt('hi', [0], 0);
    leadingRepeated = insertLineBreak(leadingRepeated);
    leadingRepeated = insertLineBreak(leadingRepeated);
    pasted = pasteMarkdown(leadingRepeated, 'a\n\nb');
    assertEqual(assertRenderRoundTrip(pasted), '\\\n\\\na\n\nb\n\nhi');
    assertEqual(pasted.pendingBreak, null);

    for (const [count, expected] of [
        [1, 'hi\na\n\nb'],
        [2, 'hi\n\na\n\nb'],
        [3, 'hi\n\n\na\n\nb'],
    ]) {
        let trailing = stateAt('hi', [0], 2);
        for (let index = 0; index < count; index++) {
            trailing = insertLineBreak(trailing);
        }
        assertEqual(trailing.pendingBreak.count, count);
        pasted = pasteMarkdown(trailing, 'a\n\nb');
        assertEqual(assertRenderRoundTrip(pasted), expected);
        assertEqual(pasted.pendingBreak, null);
    }
    for (const [count, expected] of [
        [1, 'hi\nX'],
        [2, 'hi\n\nX'],
        [3, 'hi\n\n\nX'],
    ]) {
        let trailing = stateAt('hi', [0], 2);
        for (let index = 0; index < count; index++) {
            trailing = insertLineBreak(trailing);
        }
        const single = pasteMarkdown(trailing, 'X');
        assertEqual(assertRenderRoundTrip(single), expected);
        assertEqual(single.pendingBreak, null);
    }

    let blank = createEditorState('');
    blank = insertLineBreak(blank);
    let blankPasted = pasteMarkdown(blank, '\n\na');
    assertEqual(assertRenderRoundTrip(blankPasted), '\n\n\\\na');
    assertEqual(blankPasted.pendingBreak, null);

    let leadingBlank = stateAt('hi', [0], 0);
    leadingBlank = insertLineBreak(leadingBlank);
    blankPasted = pasteMarkdown(leadingBlank, '\n\na');
    assertEqual(assertRenderRoundTrip(blankPasted), '\n\n\\\na\n\nhi');
    assertEqual(blankPasted.pendingBreak, null);

    let blankRepeated = createEditorState('');
    blankRepeated = insertLineBreak(blankRepeated);
    blankRepeated = insertLineBreak(blankRepeated);
    blankPasted = pasteMarkdown(blankRepeated, '\n\na');
    assertEqual(assertRenderRoundTrip(blankPasted), '\n\n\\\n\\\na');
    assertEqual(blankPasted.pendingBreak, null);
}

export function testLeadingPendingWhitespaceMaterializesHardBreakReviewParity() {
    for (const whitespace of [' ', '\t', '\u3000']) {
        let state = stateAt('hi', [0], 0);
        state = insertLineBreak(state);
        assertEqual(state.pendingBreak.side, 'leading');
        state = insertText(state, whitespace);
        assertEqual(
            assertRenderRoundTrip(state),
            `\\\n${whitespace}hi`,
            `leading pending whitespace ${JSON.stringify(whitespace)} must materialize`,
        );
        assertEqual(state.pendingBreak, null);
        assertEqual(state.selection.anchor.offset, 2);
    }
}

export function testEscapeSuppressesLinkAtCaretAndSelectionReviewParity() {
    let state = stateAt('hello [link](https://example.com) tail', [0], 10);
    state = applyEscape(state);
    assertEqual(state.suppressedInline.includes('link'), true);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'hello [link](https://example.com)X tail');
    assertEqual(state.suppressedInline.includes('link'), false);

    state = stateAt('hello [link](https://example.com) tail', [0], 6, [0], 10);
    state = applyEscape(state);
    assertEqual(state.suppressedInline.includes('link'), true);
    state = insertText(state, 'X');
    assertEqual(serializeDocument(state.document), 'hello X tail');
    assertEqual(assertRenderRoundTrip(state), 'hello X tail');
}

export function testBlockToolbarMixedContainerSelectionParityReview() {
    for (const [command, expected] of [
        ['bullet-list', 'before\n\n- selected\n\nafter'],
        ['ordered-list', 'before\n\n1. selected\n\nafter'],
    ]) {
        let state = stateAt('before selected after', [0], 7, [0], 15);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `partial paragraph ${command}`);
    }

    for (const [command, expected] of [
        ['blockquote', '> one\n>\n> two\n\n- \n  - nested'],
        ['code-block', '```\none\ntwo\n```\n\n- \n  - nested'],
        ['ordered-list', '1. one\n2. two\n\n- \n  - nested'],
        ['bullet-list', '- one\n- two\n\n- \n  - nested'],
    ]) {
        let state = stateAt('one\n\n- two\n  - nested', [0], 0, [1, 'items', 0], 3);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `mixed paragraph-list ${command}`);
    }

    for (const [command, expected] of [
        ['blockquote', '- o\n\n> ne\n>\n> tw\n\n- o'],
        ['code-block', '- o\n\n```\nne\ntw\n```\n\n- o'],
    ]) {
        let state = stateAt('- one\n\n- two', [0, 'items', 0], 1, [1, 'items', 0], 2);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `separate lists ${command}`);
    }
}

export function testMixedSelectionWithNestedListEndingInQuotePrunesQuoteSourceReviewParity() {
    const rootSource = 'one\n\n- two\n  - nested\n\n> quote';
    for (const [command, expected, blockTypes] of [
        ['bullet-list', '- one\n- two\n- nested\n- quote', 'list'],
        ['ordered-list', '1. one\n2. two\n3. nested\n4. quote', 'list'],
        ['code-block', '```\none\ntwo\nnested\nquote\n```\n\n', 'codeBlock,paragraph'],
        ['blockquote', '> one\n>\n> two\n>\n> nested\n>\n> quote\n\n', 'blockquote,paragraph'],
    ]) {
        let state = stateAt(rootSource, [0], 0, [2, 'children', 0], 5);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `root mixed selection ${command}`);
        assertEqual(state.document.blocks.map((block) => block.type).join(','), blockTypes);
        assertEqual(
            serializeDocument(parseDocument(expected)),
            expected,
            `root mixed selection ${command} raw reparse canonicalization`,
        );
        assertEqual(
            state.document.blocks.some((block) => (
                block.type === 'blockquote' && block.contentDoc.blocks.length === 0
            )),
            false,
            `root mixed selection ${command} must prune emptied quote containers`,
        );
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(
            (rendered.textContent.match(/quote/g) ?? []).length,
            1,
            `root mixed selection ${command} must not duplicate selected quote text`,
        );
    }

    const quoteSource = '> one\n>\n> - two\n>   - nested\n>\n> quote';
    for (const [command, expected, childTypes] of [
        ['bullet-list', '> - one\n> - two\n> - nested\n> - quote', 'list'],
        ['ordered-list', '> 1. one\n> 2. two\n> 3. nested\n> 4. quote', 'list'],
        ['code-block', '> ```\n> one\n> two\n> nested\n> quote\n> ```\n>\n>', 'codeBlock,paragraph'],
    ]) {
        let state = stateAt(quoteSource, [0, 'children', 0], 0, [0, 'children', 2], 5);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `quote mixed selection ${command}`);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].type, 'blockquote');
        assertEqual(state.document.blocks[0].source, undefined);
        assertEqual(
            state.document.blocks[0].contentDoc.blocks.map((block) => block.type).join(','),
            childTypes,
        );
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual((rendered.textContent.match(/quote/g) ?? []).length, 1);
    }

    const nestedQuoteSource = '> > one\n> >\n> > - two\n> >   - nested\n> >\n> > quote';
    for (const [command, expected] of [
        ['bullet-list', '> > - one\n> > - two\n> > - nested\n> > - quote'],
        ['ordered-list', '> > 1. one\n> > 2. two\n> > 3. nested\n> > 4. quote'],
        ['code-block', '> > ```\n> > one\n> > two\n> > nested\n> > quote\n> > ```\n> >\n> >'],
    ]) {
        let state = stateAt(
            nestedQuoteSource,
            [0, 'children', 0, 'children', 0],
            0,
            [0, 'children', 0, 'children', 2],
            5,
        );
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `nested quote mixed selection ${command}`);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].type, 'blockquote');
        assertEqual(state.document.blocks[0].contentDoc.blocks.length, 1);
        assertEqual(state.document.blocks[0].contentDoc.blocks[0].type, 'blockquote');
    }
}

export function testMixedParagraphAndListSelectionsInsideQuoteConvertReviewParity() {
    for (const [command, expected, blockTypes] of [
        ['ordered-list', '1. one\n2. two', 'list'],
        ['bullet-list', '- one\n- two', 'list'],
        ['code-block', '```\none\ntwo\n```\n\n', 'codeBlock,paragraph'],
    ]) {
        let state = stateAt('one\n\n- two', [0], 0, [1, 'items', 0], 3);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `root paragraph-list ${command}`);
        assertEqual(state.document.blocks.map((block) => block.type).join(','), blockTypes);
    }

    const quoteSource = '> one\n>\n> - two';
    for (const [command, expected, childTypes] of [
        ['ordered-list', '> 1. one\n> 2. two', 'list'],
        ['bullet-list', '> - one\n> - two', 'list'],
        ['code-block', '> ```\n> one\n> two\n> ```\n>\n>', 'codeBlock,paragraph'],
    ]) {
        let state = stateAt(quoteSource, [0, 'children', 0], 0, [0, 'children', 1, 'items', 0], 3);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `quote paragraph-list ${command}`);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].type, 'blockquote');
        assertEqual(state.document.blocks[0].source, undefined);
        assertEqual(
            state.document.blocks[0].contentDoc.blocks.map((block) => block.type).join(','),
            childTypes,
        );
    }

    const nestedSource = '> one\n>\n> - two\n>   - nested';
    for (const [command, expected] of [
        ['ordered-list', '> 1. one\n> 2. two\n>\n> - \n>   - nested'],
        ['bullet-list', '> - one\n> - two\n>\n> - \n>   - nested'],
        ['code-block', '> ```\n> one\n> two\n> ```\n>\n> - \n>   - nested'],
    ]) {
        let state = stateAt(nestedSource, [0, 'children', 0], 0, [0, 'children', 1, 'items', 0], 3);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `nested quote paragraph-list ${command}`);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].source, undefined);
        const rendered = document.createElement('div');
        rendered.append(render(state.document));
        assertEqual(rendered.querySelector('blockquote ul ul li')?.textContent, 'nested');
        assertEqual((rendered.textContent.match(/two/g) ?? []).length, 1);
    }

    for (const [command, expected] of [
        ['ordered-list', '> 1. one\n> 2. two\n> 3. nested'],
        ['bullet-list', '> - one\n> - two\n> - nested'],
        ['code-block', '> ```\n> one\n> two\n> nested\n> ```\n>\n>'],
    ]) {
        let state = stateAt(
            nestedSource,
            [0, 'children', 0],
            0,
            [0, 'children', 1, 'items', 0, 'lists', 0, 'items', 0],
            6,
        );
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `full nested quote paragraph-list ${command}`);
        assertEqual(state.document.blocks[0].contentDoc.blocks[0].type === 'list', command !== 'code-block');
    }

    const nestedQuoteSource = '> > one\n> >\n> > - two';
    for (const [command, expected] of [
        ['ordered-list', '> > 1. one\n> > 2. two'],
        ['bullet-list', '> > - one\n> > - two'],
        ['code-block', '> > ```\n> > one\n> > two\n> > ```\n> >\n> >'],
    ]) {
        let state = stateAt(
            nestedQuoteSource,
            [0, 'children', 0, 'children', 0],
            0,
            [0, 'children', 0, 'children', 1, 'items', 0],
            3,
        );
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `nested quote paragraph-list ${command}`);
        assertEqual(state.document.blocks.length, 1);
        assertEqual(state.document.blocks[0].type, 'blockquote');
        assertEqual(state.document.blocks[0].contentDoc.blocks[0].type, 'blockquote');
    }
}

export function testTouchedQuoteCleanupPreservesUnselectedQuoteChildrenReviewParity() {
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
    for (const variant of variants) {
        const contexts = [
            {
                name: 'root',
                source: `one\n\n${variant.quote}`,
                startPath: [0],
                startOffset: 0,
                endPath: [1, 'children', 1, 'items', 0],
                endOffset: 4,
            },
            {
                name: 'quote',
                source: variant.quote,
                startPath: [0, 'children', 0],
                startOffset: 0,
                endPath: [0, 'children', 1, 'items', 0],
                endOffset: 4,
            },
            {
                name: 'nested',
                source: quoteLines(variant.quote),
                startPath: [0, 'children', 0, 'children', 0],
                startOffset: 0,
                endPath: [0, 'children', 0, 'children', 1, 'items', 0],
                endOffset: 4,
            },
        ];
        for (const context of contexts) {
            for (const command of ['bullet-list', 'ordered-list', 'code-block', 'blockquote']) {
                let expected;
                if (command === 'bullet-list') {
                    expected = context.name === 'root'
                        ? `- one\n- quote\n- item\n\n${variant.preserved}`
                        : context.name === 'quote'
                            ? `> - quote\n> - item\n>\n${variant.preserved}`
                            : `> > - quote\n> > - item\n> >\n${quoteLines(variant.preserved)}`;
                } else if (command === 'ordered-list') {
                    expected = context.name === 'root'
                        ? `1. one\n2. quote\n3. item\n\n${variant.preserved}`
                        : context.name === 'quote'
                            ? `> 1. quote\n> 2. item\n>\n${variant.preserved}`
                            : `> > 1. quote\n> > 2. item\n> >\n${quoteLines(variant.preserved)}`;
                } else if (command === 'code-block') {
                    expected = context.name === 'root'
                        ? `\`\`\`\none\nquote\nitem\n\`\`\`\n\n${variant.preserved}`
                        : context.name === 'quote'
                            ? `> \`\`\`\n> quote\n> item\n> \`\`\`\n>\n${variant.preserved}`
                            : `> > \`\`\`\n> > quote\n> > item\n> > \`\`\`\n> >\n${quoteLines(variant.preserved)}`;
                } else {
                    expected = context.name === 'root'
                        ? `> one\n>\n> quote\n>\n> item\n\n${variant.preserved}`
                        : context.name === 'quote'
                            ? variant.unwrapped
                            : variant.unwrappedQuote;
                }
                const label = `${variant.name} ${context.name} ${command}`;
                let state = stateAt(
                    context.source,
                    context.startPath,
                    context.startOffset,
                    context.endPath,
                    context.endOffset,
                );
                state = applyCommand(state, command);
                assertEqual(assertRenderRoundTrip(state), expected, label);
                assertEqual(serializeDocument(parseDocument(expected)), expected, `${label} canonical reparse`);
                const rendered = document.createElement('div');
                rendered.append(render(state.document));
                if (variant.name === 'hr') {
                    assertTrue(rendered.querySelector('hr') !== null, `${label} must keep HR`);
                } else if (variant.name === 'empty code block') {
                    assertTrue(
                        [...rendered.querySelectorAll('pre')].some((pre) => (
                            (pre.querySelector('code')?.textContent ?? pre.textContent) === ''
                        )),
                        `${label} must keep empty code block`,
                    );
                } else if (variant.name === 'empty list item') {
                    assertTrue(
                        [...rendered.querySelectorAll('li')].some((item) => item.textContent === ''),
                        `${label} must keep empty list item`,
                    );
                } else if (variant.name === 'nested quote') {
                    assertTrue(
                        [...rendered.querySelectorAll('blockquote')].some((quote) => (
                            quote.textContent.includes('nested')
                        )),
                        `${label} must keep nested quote`,
                    );
                } else {
                    assertTrue(
                        [...rendered.querySelectorAll('p')].some((paragraph) => (
                            paragraph.textContent === ''
                        )),
                        `${label} must keep empty paragraph`,
                    );
                }
            }
        }
    }

    for (const [command, expected] of [
        ['bullet-list', '- one\n- item'],
        ['ordered-list', '1. one\n2. item'],
        ['code-block', '```\none\nitem\n```\n\n'],
        ['blockquote', '> one\n>\n> item\n\n'],
    ]) {
        let state = stateAt('one\n\n> - item', [0], 0, [1, 'children', 0, 'items', 0], 4);
        state = applyCommand(state, command);
        assertEqual(assertRenderRoundTrip(state), expected, `emptied quote ${command}`);
        assertEqual(
            state.document.blocks.filter((block) => block.type === 'blockquote').length,
            command === 'blockquote' ? 1 : 0,
            `emptied quote ${command} must be pruned`,
        );
        for (const block of state.document.blocks.filter((entry) => entry.type === 'blockquote')) {
            assertEqual(
                block.contentDoc.blocks.every((child) => child.type !== 'paragraph'
                    || inlineVisibleText(child.inline ?? []).length > 0),
                true,
                `emptied quote ${command} must not leave an empty quote paragraph`,
            );
        }
    }
}

export function testCrossListSelectionVariantsUseGeneralizedContainerPath() {
    const variants = [
        {
            label: 'top-level list siblings',
            source: '- one\n- two',
            startPath: [0, 'items', 0],
            endPath: [0, 'items', 1],
            deleted: '- oo',
            inserted: '- oXo',
        },
        {
            label: 'nested list siblings inside a root item',
            source: '- root\n  - one\n  - two\n- end',
            startPath: [0, 'items', 0, 'lists', 0, 'items', 0],
            endPath: [0, 'items', 0, 'lists', 0, 'items', 1],
            deleted: '- root\n  - oo\n- end',
            inserted: '- root\n  - oXo\n- end',
        },
        {
            label: 'quote-contained list siblings',
            source: '> - one\n> - two',
            startPath: [0, 'children', 0, 'items', 0],
            endPath: [0, 'children', 0, 'items', 1],
            deleted: '> - oo',
            inserted: '> - oXo',
        },
    ];
    for (const variant of variants) {
        for (const [operation, deleteSelection] of [
            ['deleteBackward', deleteBackward],
            ['deleteForward', deleteForward],
        ]) {
            let state = stateAt(
                variant.source,
                variant.startPath,
                1,
                variant.endPath,
                2,
            );
            state = deleteSelection(state);
            assertEqual(
                serializeDocument(state.document),
                variant.deleted,
                `${variant.label} ${operation} deletion`,
            );
            assertEqual(
                state.selection.anchor.path.join(','),
                variant.startPath.join(','),
                `${variant.label} ${operation} selection path`,
            );
            assertEqual(state.selection.anchor.offset, 1, `${variant.label} ${operation} caret`);
        }
        let state = stateAt(variant.source, variant.startPath, 1, variant.endPath, 2);
        state = insertText(state, 'X');
        assertEqual(
            assertRenderRoundTrip(state),
            variant.inserted,
            `${variant.label} replacement`,
        );
        assertEqual(
            state.selection.anchor.path.join(','),
            variant.startPath.join(','),
            `${variant.label} replacement selection path`,
        );
        assertEqual(state.selection.anchor.offset, 2, `${variant.label} replacement caret`);
    }
}

export function testDomDropFallsBackToSyncedDomSelectionWithoutCaretPoint() {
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
            const control = document.createElement('textarea');
            control.value = 'hello world';
            document.body.append(control);
            const editor = attachCanonicalWysiwygEditor(control);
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
                const dropEvent = new Event('drop', {bubbles: true, cancelable: true});
                Object.defineProperty(dropEvent, 'dataTransfer', {
                    value: {
                        types: ['text/plain'],
                        getData(type) {
                            return type === 'text/plain' ? 'X' : '';
                        },
                    },
                });
                editor.surface.dispatchEvent(dropEvent);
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

export function testSyntheticInputIgnoresHistoryUndoAndRedoParity() {
    const control = document.createElement('textarea');
    control.value = 'abc';
    document.body.append(control);
    const editor = attachCanonicalWysiwygEditor(control);
    try {
        editor.surface.focus();
        editor.setSelection(createAnchor([0], 1), createAnchor([0], 1));
        const sendInput = (inputType, data = null) => {
            editor.surface.dispatchEvent(new InputEvent('input', {
                bubbles: true,
                inputType,
                data,
            }));
        };
        sendInput('insertText', 'X');
        sendInput('deleteContentBackward');
        sendInput('insertLineBreak');
        assertEqual(control.value, 'a\nbc');
        assertEqual(editor.getState().undoStack.length, 3);

        sendInput('historyUndo');
        assertEqual(control.value, 'a\nbc', 'synthetic input historyUndo must be ignored');
        assertEqual(editor.getState().undoStack.length, 3);
        assertEqual(editor.getState().redoStack.length, 0);
        sendInput('historyRedo');
        assertEqual(control.value, 'a\nbc', 'synthetic input historyRedo must be ignored');
        assertEqual(editor.getState().undoStack.length, 3);
        assertEqual(editor.getState().redoStack.length, 0);

        const undoEvent = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'historyUndo',
        });
        editor.surface.dispatchEvent(undoEvent);
        assertTrue(undoEvent.defaultPrevented);
        assertEqual(control.value, 'abc');
        assertEqual(editor.getState().undoStack.length, 2);
        assertEqual(editor.getState().redoStack.length, 1);

        sendInput('historyRedo');
        assertEqual(control.value, 'abc', 'synthetic input historyRedo after undo must be ignored');
        assertEqual(editor.getState().redoStack.length, 1);
        const redoEvent = new InputEvent('beforeinput', {
            bubbles: true,
            cancelable: true,
            inputType: 'historyRedo',
        });
        editor.surface.dispatchEvent(redoEvent);
        assertTrue(redoEvent.defaultPrevented);
        assertEqual(control.value, 'a\nbc');
        assertEqual(editor.getState().undoStack.length, 3);
    } finally {
        editor.destroy();
        control.remove();
    }
}

export function testInlineCommandConflictMatrixAcrossCodeAndText() {
    const source = 'a `code` b';
    for (const [start, end, command, expected] of [
        [2, 6, 'bold', source],
        [3, 5, 'inline-code', source],
        [2, 6, 'inline-code', 'a code b'],
        [7, 8, 'bold', 'a `code` **b**'],
    ]) {
        const state = stateAt(source, [0], start, [0], end);
        const next = applyCommand(state, command);
        assertEqual(
            serializeDocument(next.document),
            expected,
            `applyCommand ${command} [${start},${end}]`,
        );
    }
}

export function testCollapsedDeletionDirectionMatrixForPlainAndCodeLeaves() {
    for (const [source, offset, action, expected] of [
        ['abcd', 2, deleteBackward, 'acd'],
        ['abcd', 2, deleteForward, 'abd'],
        ['`abcd`', 2, deleteBackward, '`acd`'],
        ['`abcd`', 2, deleteForward, '`abd`'],
    ]) {
        const state = stateAt(source, [0], offset);
        const next = action(state);
        assertEqual(
            serializeDocument(next.document),
            expected,
            `${action.name} ${source}@${offset}`,
        );
    }
}

export function testPasteBranchMatrixCoversEmptyInlineAndContainerTargets() {
    for (const [source, start, end, markdown, expected] of [
        ['', 0, 0, '# Title', '# Title'],
        ['ac', 1, 1, 'b', 'abc'],
        ['**ac**', 1, 1, 'X', '**aXc**'],
        ['`abcd`', 1, 1, 'X', '`aXbcd`'],
        ['`abcd`', 1, 3, 'XY', '`aXYd`'],
    ]) {
        const state = stateAt(source, [0], start, [0], end);
        const next = pasteMarkdown(state, markdown);
        assertEqual(
            serializeDocument(next.document),
            expected,
            `paste ${JSON.stringify(markdown)} into ${JSON.stringify(source)}`,
        );
    }
}
