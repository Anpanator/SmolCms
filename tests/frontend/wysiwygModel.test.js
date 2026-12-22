import {assertDeepEqual, assertEqual, assertFalse, assertTrue} from './assert.js';
import {
    INLINE_COMMAND_TYPES,
    INLINE_COMMANDS,
    INLINE_FORMAT_MARKERS,
    INLINE_TYPE_COMMANDS,
    backtickFenceLength,
    cloneDocument,
    defaultMarkerForNode,
    flattenSameTypeWrappers,
    inlineCodeAtOffset,
    inlineCodeRanges,
    inlineNodeVisibleLength,
    inlineVisibleLength,
    inlineVisibleText,
    isInlineBlock,
    isInlineWrapperNode,
    parseDocument,
    parseInline,
    rebuildInlineNode,
    render,
    serialize,
    serializeCodeSpan,
    serializeDocument,
    serializeInline,
    sourceOffsetToVisibleOffset,
    splitInlineAt,
    stripGapHorizontalWhitespace,
} from '../../public/js/wysiwygModel.js';

const ROUND_TRIP_INPUTS = [
    '',
    '\n',
    '\n\n',
    '\n\n\n',
    '\n\n\n\n',
    '\n\na',
    'a\n',
    'a\n\n',
    'a\n\n\n',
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
    '- a\n  - b\n c',
    '- a\n  - b\n # h',
    '- a\n    - b\n    c',
    '- one\n  two\n- three',
    '1. first\n2. second',
    '- bullet\n1. ordered\n2. item',
    '\\*not italic\\* \\`not code\\` \\\\ \\~\\~x\\~\\~ \\|\\|y\\|\\|',
    'a \\|b\\| c',
    '~~strike~~ ||spoiler|| `code`',
    '***bold italic*** __*underline italic*__ __**underline bold**__',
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
    'a\rb',
    '\r',
    'a\r',
    '\r\ra',
];

export function testRoundTripMatrixPreservesSourceExactly() {
    for (const input of ROUND_TRIP_INPUTS) {
        const documentModel = parseDocument(input);
        assertEqual(
            serialize(documentModel),
            input,
            `unchanged markdown must round-trip exactly: ${JSON.stringify(input)}`,
        );
        assertEqual(
            serialize(cloneDocument(documentModel)),
            input,
            `cloned markdown must round-trip exactly: ${JSON.stringify(input)}`,
        );
    }
}

export function testEditingOneBlockDoesNotRewriteUnrelatedBlocks() {
    const documentModel = parseDocument('*italic* and a_b_c\n\n2.   two\n\n-> arrow\n\n```js\ncode\n```');
    const blocks = documentModel.blocks;
    assertEqual(blocks.length, 4);
    blocks[0].inline = [...blocks[0].inline, {type: 'text', text: 'X'}];
    delete blocks[0].source;
    const serialized = serialize(documentModel);
    assertEqual(serialized, '*italic* and a_b_cX\n\n2.   two\n\n-> arrow\n\n```js\ncode\n```');
    assertEqual(serialize(parseDocument(serialized)), serialized);
}

export function testListMarkerNumberAndSpacingSurviveTextEdit() {
    const documentModel = parseDocument('-   first\n\n2.   second');
    const listBlocks = documentModel.blocks.filter((block) => block.type === 'list');
    assertEqual(listBlocks.length, 2);
    const first = listBlocks[0];
    assertEqual(first.source, '-   first');
    first.items[0].inline = [...first.items[0].inline, {type: 'text', text: '!'}];
    delete first.source;
    const second = listBlocks[1];
    second.items[0].inline = [{type: 'text', text: 'changed'}];
    delete second.source;
    const serialized = serialize(documentModel);
    assertEqual(serialized, '-   first!\n\n2.   changed');
}

export function testUnmatchedInlineTokensStayLiteralAndRoundTrip() {
    const source = '**bold *italic __under ~~strike ||spoiler `code';
    const nodes = parseInline(source);
    assertEqual(serializeInline(nodes), source);
    assertEqual(inlineVisibleText(nodes), source);
}

export function testCanonicalSerializationForNewNodes() {
    const documentModel = parseDocument('');
    documentModel.blocks = [{
        type: 'paragraph',
        inline: [
            {type: 'text', text: 'plain '},
            {type: 'strong', marker: '**', children: [{type: 'text', text: 'bold'}]},
            {type: 'text', text: ' and '},
            {type: 'emphasis', marker: '*', children: [{type: 'text', text: 'italic'}]},
            {type: 'text', text: ' '},
            {type: 'underline', marker: '__', children: [{type: 'text', text: 'under'}]},
            {type: 'text', text: ' '},
            {type: 'strike', marker: '~~', children: [{type: 'text', text: 'strike'}]},
            {type: 'text', text: ' '},
            {type: 'spoiler', marker: '||', children: [{type: 'text', text: 'spoiler'}]},
            {type: 'text', text: ' '},
            {type: 'code', text: 'code'},
            {type: 'text', text: ' '},
            {type: 'link', url: 'https://example.com', children: [{type: 'text', text: 'link'}]},
        ],
    }];
    const serialized = serialize(documentModel);
    assertEqual(
        serialized,
        'plain **bold** and *italic* __under__ ~~strike~~ ||spoiler|| `code` [link](https://example.com)',
    );
    assertEqual(serialize(parseDocument(serialized)), serialized);
}

export function testCanonicalTextEscapingRoundTrips() {
    const documentModel = parseDocument('');
    documentModel.blocks = [{
        type: 'paragraph',
        inline: [{type: 'text', text: '*literal* _under_ `tick` [x] \\ a_b_c'}],
    }];
    const serialized = serialize(documentModel);
    assertEqual(serialized, '\\*literal\\* \\_under\\_ \\`tick\\` \\[x\\] \\\\ a_b_c');
    assertEqual(inlineVisibleText(parseInline(serialized)), '*literal* _under_ `tick` [x] \\ a_b_c');
}

export function testCodeSpanSerializationPicksSafeFence() {
    assertEqual(serializeCodeSpan('code'), '`code`');
    assertEqual(serializeCodeSpan('a ` b'), '``a ` b``');
    assertEqual(serializeCodeSpan(' leading'), '`  leading `');
    assertEqual(serializeCodeSpan(''), '');
    for (const content of ['`', '`a`', '`a', 'a`', '``', ' a ', '  ', '` `']) {
        const serialized = serializeCodeSpan(content);
        const parsed = parseInline(serialized);
        assertEqual(parsed.length, 1, `code span ${JSON.stringify(content)} must stay one node`);
        assertEqual(parsed[0].type, 'code', `code span ${JSON.stringify(content)} must parse as code`);
        assertEqual(
            parsed[0].text,
            content,
            `serialized code span ${JSON.stringify(serialized)} must preserve content`,
        );
    }
    assertEqual(serializeCodeSpan('``'), '` `` `');
    const doubleBacktick = parseDocument(serializeCodeSpan('``'));
    assertEqual(doubleBacktick.blocks.length, 1);
    assertEqual(doubleBacktick.blocks[0].type, 'paragraph');
    assertEqual(doubleBacktick.blocks[0].inline.length, 1);
    assertEqual(doubleBacktick.blocks[0].inline[0].type, 'code');
    assertEqual(doubleBacktick.blocks[0].inline[0].text, '``');
}

export function testInlineCodeRangesTrackVisibleBoundariesAndNesting() {
    assertDeepEqual(inlineCodeRanges(parseInline('a `code` b')), [{start: 2, end: 6}]);
    assertDeepEqual(
        inlineCodeRanges(parseInline('a `one` **b `two` c**')),
        [{start: 2, end: 5}, {start: 8, end: 11}],
    );
    assertDeepEqual(
        inlineCodeRanges(parseInline('[a `b`](https://e.com)')),
        [{start: 2, end: 3}],
    );
    assertDeepEqual(
        inlineCodeRanges(parseInline('[x `ab` y](https://e.com)')),
        [{start: 2, end: 4}],
    );
    assertDeepEqual(inlineCodeRanges(parseInline('**`ab`**')), [{start: 0, end: 2}]);
    assertDeepEqual(
        inlineCodeRanges(parseInline('**[x `ab` y](https://e.com)**')),
        [{start: 2, end: 4}],
    );
    assertDeepEqual(inlineCodeRanges(parseInline('plain **bold**')), []);
}

export function testFlattenedInlineCodePasteSourcesRoundTripNestedContainers() {
    for (const source of [
        '`P Qabc`',
        '`aP Qbc`',
        '`abbc`',
        '`Zabc`',
        '`Z`',
        '`P Q`',
        '`ab`',
        '**`Zabc`**',
        '**`P Qbc`**',
        '**`Z`**',
        '**`P Q`**',
        '**`abc`Z**',
        '[x `Zabc` y](https://e.com)',
        '[x `P Qbc` y](https://e.com)',
        '[x `Z` y](https://e.com)',
        '[x `P Q` y](https://e.com)',
        '[x `abc`**Z** y](https://e.com)',
        '[x `abc`P Q y](https://e.com)',
        '[x **Z**`abc` y](https://e.com)',
        '[x P Q`abc` y](https://e.com)',
        '**[x `P Qbc` y](https://e.com)**',
        '**[x `Z` y](https://e.com)**',
        '**[x `P Q` y](https://e.com)**',
        '**[x `abc`P Q y](https://e.com)**',
        '**[x P Q`abc` y](https://e.com)**',
    ]) {
        const parsed = parseDocument(source);
        assertEqual(serializeDocument(parsed), source);
        assertEqual(inlineCodeRanges(parsed.blocks[0].inline).length, 1);
    }
}

function documentInlineCodeCount(documentModel) {
    let count = 0;
    const visitInline = (inline) => {
        count += inlineCodeRanges(inline ?? []).length;
    };
    const visitBlock = (block) => {
        if (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext') {
            visitInline(block.inline);
        } else if (block.type === 'blockquote') {
            for (const child of block.contentDoc?.blocks ?? []) {
                visitBlock(child);
            }
        } else if (block.type === 'list') {
            for (const item of block.items ?? []) {
                visitInline(item.inline);
                for (const child of item.children ?? []) {
                    visitBlock(child);
                }
            }
        }
    };
    for (const block of documentModel.blocks ?? []) {
        visitBlock(block);
    }
    return count;
}

export function testFlattenedPasteBoundarySourcesRoundTripListsQuotesAndLinks() {
    const linkSources = [
        '**x `abc`P Q y**',
        '**x P Q`abc` y**',
        '[x `abc`P Q y](https://e.com)',
        '[x P Q`abc` y](https://e.com)',
        '[x `abc`Z y](https://e.com)',
        '**[x `abc`P Q y](https://e.com)**',
        '**[x P Q`abc` y](https://e.com)**',
        '**[x `abc`Z y](https://e.com)**',
        '**[x Z`abc` y](https://e.com)**',
        '- [x `abc`P Q y](https://e.com)',
        '- [x Z`abc` y](https://e.com)',
        '- one\n  - [x `abc`P Q y](https://e.com)',
        '- one\n  - [x `abc`Z y](https://e.com)',
        '> [x `abc`P Q y](https://e.com)',
        '> [x Z`abc` y](https://e.com)',
    ];
    for (const source of linkSources) {
        const parsed = parseDocument(source);
        assertEqual(serializeDocument(parsed), source);
        assertEqual(documentInlineCodeCount(parsed), 1);
        const rendered = document.createElement('div');
        rendered.append(render(parsed));
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, 1);
        if (source.includes('](')) {
            assertEqual(rendered.querySelectorAll('a').length, 1);
            assertEqual(rendered.querySelector('a a'), null, 'pasted links must not nest anchors');
        }
        if (source.startsWith('**')) {
            assertEqual(rendered.querySelectorAll('strong').length, 1);
        }
    }
    for (const source of [
        '- **x `abc`P Q y**',
        '> **x `abc`P Q y**',
    ]) {
        const parsed = parseDocument(source);
        assertEqual(serializeDocument(parsed), source);
        assertEqual(documentInlineCodeCount(parsed), 1);
        const rendered = document.createElement('div');
        rendered.append(render(parsed));
        assertEqual(rendered.querySelectorAll('strong').length, 1);
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, 1);
    }
}

export function testLiteralFlattenedPasteSourcesKeepContainersAndRenderLiteral() {
    for (const {
        source,
        text,
        linkCount,
        strongCount,
        linkHref = null,
        linkText = null,
        strongText = null,
    } of [
        {
            source: '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            text: 'x abc[Z Q](https://x.com) y',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x abc[Z Q](https://x.com) y',
        },
        {
            source: '[x `abc`\\[\\`P Q\\`\\](https://x.com) y](https://e.com)',
            text: 'x abc[`P Q`](https://x.com) y',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x abc[`P Q`](https://x.com) y',
        },
        {
            source: '[x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
            text: 'x abc**P Q** y',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x abc**P Q** y',
        },
        {
            source: '[x `abc`\\*P Q\\* y](https://e.com)',
            text: 'x abc*P Q* y',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x abc*P Q* y',
        },
        {
            source: '[x `abc`!\\[P Q\\](https://x.com/p.png) y](https://e.com)',
            text: 'x abc![P Q](https://x.com/p.png) y',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x abc![P Q](https://x.com/p.png) y',
        },
        {
            source: '**[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)**',
            text: 'x abc[Z Q](https://x.com) y',
            linkCount: 1,
            strongCount: 1,
            linkHref: 'https://e.com',
            linkText: 'x abc[Z Q](https://x.com) y',
            strongText: 'x abc[Z Q](https://x.com) y',
        },
        {
            source: '**x `abc`\\*\\*P Q\\*\\* y**',
            text: 'x abc**P Q** y',
            linkCount: 0,
            strongCount: 1,
            strongText: 'x abc**P Q** y',
        },
        {
            source: '**x \\*P Q\\*`abc` y**',
            text: 'x *P Q*abc y',
            linkCount: 0,
            strongCount: 1,
            strongText: 'x *P Q*abc y',
        },
    ]) {
        const parsed = parseDocument(source);
        assertEqual(serializeDocument(parsed), source);
        assertEqual(documentInlineCodeCount(parsed), 1);
        const rendered = document.createElement('div');
        rendered.append(render(parsed));
        assertEqual(rendered.textContent, text);
        assertEqual(rendered.querySelectorAll('a').length, linkCount);
        assertEqual(rendered.querySelector('a a'), null);
        assertEqual(rendered.querySelectorAll('strong').length, strongCount);
        assertEqual(rendered.querySelectorAll('em').length, 0);
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, 1);
        assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, 'abc');
        if (linkText !== null) {
            assertEqual(rendered.querySelector('a')?.textContent, linkText);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), linkHref);
        }
        if (strongText !== null) {
            assertEqual(rendered.querySelector('strong')?.textContent, strongText);
        }
    }
}

export function testSuppressedPasteAndSelectionSourcesKeepContainersLiteral() {
    for (const {
        source,
        text,
        codeCount,
        codeText = null,
        linkCount,
        strongCount,
        linkHref = null,
        linkText = null,
        strongText = null,
    } of [
        {
            source: '[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
            text: 'x [Z Q](https://x.com)abc y',
            codeCount: 1,
            codeText: 'abc',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x [Z Q](https://x.com)abc y',
        },
        {
            source: '[x `abc`\\[Z Q\\](https://x.com) y](https://e.com)',
            text: 'x abc[Z Q](https://x.com) y',
            codeCount: 1,
            codeText: 'abc',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x abc[Z Q](https://x.com) y',
        },
        {
            source: '[x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
            text: 'x abc**P Q** y',
            codeCount: 1,
            codeText: 'abc',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x abc**P Q** y',
        },
        {
            source: '**[x \\[Z Q\\](https://x.com)`abc` y](https://e.com)**',
            text: 'x [Z Q](https://x.com)abc y',
            codeCount: 1,
            codeText: 'abc',
            linkCount: 1,
            strongCount: 1,
            linkHref: 'https://e.com',
            linkText: 'x [Z Q](https://x.com)abc y',
            strongText: 'x [Z Q](https://x.com)abc y',
        },
        {
            source: '**x \\*\\*P Q\\*\\*`abc` y**',
            text: 'x **P Q**abc y',
            codeCount: 1,
            codeText: 'abc',
            linkCount: 0,
            strongCount: 1,
            strongText: 'x **P Q**abc y',
        },
        {
            source: '**x \\[Z Q\\](https://x.com)`abc` y**',
            text: 'x [Z Q](https://x.com)abc y',
            codeCount: 1,
            codeText: 'abc',
            linkCount: 0,
            strongCount: 1,
            strongText: 'x [Z Q](https://x.com)abc y',
        },
        {
            source: '- [x \\[Z Q\\](https://x.com)`abc` y](https://e.com)',
            text: 'x [Z Q](https://x.com)abc y',
            codeCount: 1,
            codeText: 'abc',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x [Z Q](https://x.com)abc y',
        },
        {
            source: '> [x `abc`\\*\\*P Q\\*\\* y](https://e.com)',
            text: 'x abc**P Q** y',
            codeCount: 1,
            codeText: 'abc',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x abc**P Q** y',
        },
        {
            source: '[x X`bc` y](https://e.com)',
            text: 'x Xbc y',
            codeCount: 1,
            codeText: 'bc',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x Xbc y',
        },
        {
            source: '[x X y](https://e.com)',
            text: 'x X y',
            codeCount: 0,
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x X y',
        },
        {
            source: '**x X`bc` y**',
            text: 'x Xbc y',
            codeCount: 1,
            codeText: 'bc',
            linkCount: 0,
            strongCount: 1,
            strongText: 'x Xbc y',
        },
        {
            source: '**[x X`bc` y](https://e.com)**',
            text: 'x Xbc y',
            codeCount: 1,
            codeText: 'bc',
            linkCount: 1,
            strongCount: 1,
            linkHref: 'https://e.com',
            linkText: 'x Xbc y',
            strongText: 'x Xbc y',
        },
        {
            source: '- [x X`bc` y](https://e.com)',
            text: 'x Xbc y',
            codeCount: 1,
            codeText: 'bc',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x Xbc y',
        },
        {
            source: '> [x X`bc` y](https://e.com)',
            text: 'x Xbc y',
            codeCount: 1,
            codeText: 'bc',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x Xbc y',
        },
        {
            source: '[x \\*\\*Z\\*\\*`bc` y](https://e.com)',
            text: 'x **Z**bc y',
            codeCount: 1,
            codeText: 'bc',
            linkCount: 1,
            strongCount: 0,
            linkHref: 'https://e.com',
            linkText: 'x **Z**bc y',
        },
    ]) {
        const parsed = parseDocument(source);
        assertEqual(serializeDocument(parsed), source);
        assertEqual(documentInlineCodeCount(parsed), codeCount);
        const rendered = document.createElement('div');
        rendered.append(render(parsed));
        assertEqual(rendered.textContent, text);
        assertEqual(rendered.querySelectorAll('a').length, linkCount);
        assertEqual(rendered.querySelector('a a'), null);
        assertEqual(rendered.querySelectorAll('strong').length, strongCount);
        assertEqual(rendered.querySelectorAll('em').length, 0);
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, codeCount);
        if (codeText !== null) {
            assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
        }
        if (linkText !== null) {
            assertEqual(rendered.querySelector('a')?.textContent, linkText);
            assertEqual(rendered.querySelector('a')?.getAttribute('href'), linkHref);
        }
        if (strongText !== null) {
            assertEqual(rendered.querySelector('strong')?.textContent, strongText);
        }
    }
}

export function testSuppressedPerKeyTypingSourcesKeepContainersLiteral() {
    for (const {
        source,
        text,
        codeText,
        linkCount,
        linkText = null,
        strongCount,
        strongText = null,
        listCount = 0,
        quoteCount = 0,
    } of [
        {
            source: '[x \\*\\*P\\*\\*`abc` y](https://e.com)',
            text: 'x **P**abc y',
            codeText: 'abc',
            linkCount: 1,
            linkText: 'x **P**abc y',
            strongCount: 0,
        },
        {
            source: '[x \\~\\~Z\\~\\~`abc` y](https://e.com)',
            text: 'x ~~Z~~abc y',
            codeText: 'abc',
            linkCount: 1,
            linkText: 'x ~~Z~~abc y',
            strongCount: 0,
        },
        {
            source: '[x \\|\\|Z\\|\\|`abc` y](https://e.com)',
            text: 'x ||Z||abc y',
            codeText: 'abc',
            linkCount: 1,
            linkText: 'x ||Z||abc y',
            strongCount: 0,
        },
        {
            source: '[x \\_\\_Z\\_\\_`abc` y](https://e.com)',
            text: 'x __Z__abc y',
            codeText: 'abc',
            linkCount: 1,
            linkText: 'x __Z__abc y',
            strongCount: 0,
        },
        {
            source: '[x \\[Z\\](https://x.com)`abc` y](https://e.com)',
            text: 'x [Z](https://x.com)abc y',
            codeText: 'abc',
            linkCount: 1,
            linkText: 'x [Z](https://x.com)abc y',
            strongCount: 0,
        },
        {
            source: '[x \\*\\*P Q\\*\\*`abc` y](https://e.com)',
            text: 'x **P Q**abc y',
            codeText: 'abc',
            linkCount: 1,
            linkText: 'x **P Q**abc y',
            strongCount: 0,
        },
        {
            source: '[x `abc`\\~\\~Z\\~\\~ y](https://e.com)',
            text: 'x abc~~Z~~ y',
            codeText: 'abc',
            linkCount: 1,
            linkText: 'x abc~~Z~~ y',
            strongCount: 0,
        },
        {
            source: '**[x \\_\\_Z\\_\\_`abc` y](https://e.com)**',
            text: 'x __Z__abc y',
            codeText: 'abc',
            linkCount: 1,
            linkText: 'x __Z__abc y',
            strongCount: 1,
            strongText: 'x __Z__abc y',
        },
        {
            source: '**x \\*\\*P Q\\*\\*`abc` y**',
            text: 'x **P Q**abc y',
            codeText: 'abc',
            linkCount: 0,
            strongCount: 1,
            strongText: 'x **P Q**abc y',
        },
        {
            source: '> [x \\|\\|Z\\|\\| y](https://e.com)',
            text: 'x ||Z|| y',
            codeText: null,
            linkCount: 1,
            linkText: 'x ||Z|| y',
            strongCount: 0,
            quoteCount: 1,
        },
        {
            source: '- [x \\~\\~Z\\~\\~`abc` y](https://e.com)',
            text: 'x ~~Z~~abc y',
            codeText: 'abc',
            linkCount: 1,
            linkText: 'x ~~Z~~abc y',
            strongCount: 0,
            listCount: 1,
        },
    ]) {
        const parsed = parseDocument(source);
        assertEqual(serializeDocument(parsed), source);
        const rendered = document.createElement('div');
        rendered.append(render(parsed));
        assertEqual(rendered.textContent, text);
        assertEqual(rendered.querySelectorAll('a').length, linkCount);
        assertEqual(rendered.querySelector('a a'), null);
        assertEqual(rendered.querySelectorAll('strong').length, strongCount);
        assertEqual(rendered.querySelectorAll('em, s, u, .wysiwyg-spoiler').length, 0);
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, codeText === null ? 0 : 1);
        if (codeText !== null) {
            assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
        }
        if (linkText !== null) {
            assertEqual(rendered.querySelector('a')?.textContent, linkText);
        }
        if (strongText !== null) {
            assertEqual(rendered.querySelector('strong')?.textContent, strongText);
        }
        assertEqual(rendered.querySelectorAll('ul, ol').length, listCount);
        assertEqual(rendered.querySelectorAll('blockquote').length, quoteCount);
    }
}

export function testSuppressedWhitespaceBoundarySourcesKeepContainers() {
    for (const {
        source,
        text,
        codeText = null,
        codeCount = codeText === null ? 0 : 1,
        linkText = null,
        linkCount = linkText === null ? 0 : 1,
        strongText = null,
        strongCount = strongText === null ? 0 : 1,
        emText = null,
        emCount = emText === null ? 0 : 1,
        underlineText = null,
        underlineCount = underlineText === null ? 0 : 1,
        strikeText = null,
        strikeCount = strikeText === null ? 0 : 1,
        spoilerText = null,
        spoilerCount = spoilerText === null ? 0 : 1,
        listCount = 0,
        quoteCount = 0,
    } of [
        {
            source: '# P`abc`',
            text: 'Pabc',
            codeText: 'abc',
        },
        {
            source: '-# P`abc`',
            text: 'Pabc',
            codeText: 'abc',
        },
        {
            source: '- P`abc`',
            text: 'Pabc',
            codeText: 'abc',
            listCount: 1,
        },
        {
            source: '1. P`abc`',
            text: 'Pabc',
            codeText: 'abc',
            listCount: 1,
        },
        {
            source: '- parent\n  - P`abc`',
            text: 'parentPabc',
            codeText: 'abc',
            listCount: 2,
        },
        {
            source: ' **P`abc`**',
            text: ' Pabc',
            codeText: 'abc',
            strongText: 'Pabc',
        },
        {
            source: '**`abc`P Q**',
            text: 'abcP Q',
            codeText: 'abc',
            strongText: 'abcP Q',
        },
        {
            source: '__`abc`P Q__',
            text: 'abcP Q',
            codeText: 'abc',
            underlineText: 'abcP Q',
        },
        {
            source: ' ~~P`abc`~~',
            text: ' Pabc',
            codeText: 'abc',
            strikeText: 'Pabc',
        },
        {
            source: '||`abc`P Q||',
            text: 'abcP Q',
            codeText: 'abc',
            spoilerText: 'abcP Q',
        },
        {
            source: '[**`abc`P Q**](https://e.com)',
            text: 'abcP Q',
            codeText: 'abc',
            linkText: 'abcP Q',
            strongText: 'abcP Q',
        },
        {
            source: '[x `abc`P Q](https://e.com)',
            text: 'x abcP Q',
            codeText: 'abc',
            linkText: 'x abcP Q',
        },
        {
            source: '*x `ab` P*',
            text: 'x ab P',
            codeText: 'ab',
            emText: 'x ab P',
        },
        {
            source: '**x `ab` P**',
            text: 'x ab P',
            codeText: 'ab',
            strongText: 'x ab P',
        },
        {
            source: '[x  P`bc` y](https://e.com)',
            text: 'x  Pbc y',
            codeText: 'bc',
            linkText: 'x  Pbc y',
        },
        {
            source: '# **P`abc`**',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'Pabc',
        },
        {
            source: '# P`bc`',
            text: 'Pbc',
            codeText: 'bc',
        },
        {
            source: '# `bc`',
            text: 'bc',
            codeText: 'bc',
        },
        {
            source: '-# P`bc`',
            text: 'Pbc',
            codeText: 'bc',
        },
        {
            source: '- P`bc`',
            text: 'Pbc',
            codeText: 'bc',
            listCount: 1,
        },
        {
            source: '1. P`bc`',
            text: 'Pbc',
            codeText: 'bc',
            listCount: 1,
        },
        {
            source: '- parent\n  - P`bc`',
            text: 'parentPbc',
            codeText: 'bc',
            listCount: 2,
        },
        {
            source: '> - P`abc`',
            text: 'Pabc',
            codeText: 'abc',
            listCount: 1,
            quoteCount: 1,
        },
        {
            source: '# **P`bc`**',
            text: 'Pbc',
            codeText: 'bc',
            strongText: 'Pbc',
        },
        {
            source: '# [ **P`abc`**](https://e.com)',
            text: ' Pabc',
            codeText: 'abc',
            linkText: ' Pabc',
            strongText: 'Pabc',
        },
        {
            source: '[x `abc`Zy](https://e.com)',
            text: 'x abcZy',
            codeText: 'abc',
            linkText: 'x abcZy',
        },
        {
            source: '# **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
        },
        {
            source: '-# **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
        },
        {
            source: '- **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
            listCount: 1,
        },
        {
            source: '1. **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
            listCount: 1,
        },
        {
            source: '- parent\n  - **P**`abc`',
            text: 'parentPabc',
            codeText: 'abc',
            strongText: 'P',
            listCount: 2,
        },
        {
            source: '> - **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
            listCount: 1,
            quoteCount: 1,
        },
        {
            source: '# **P****`abc`**',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
            strongCount: 2,
        },
        {
            source: '# `abc`Ztail',
            text: 'abcZtail',
            codeText: 'abc',
        },
        {
            source: '- `abc`Z**P**tail',
            text: 'abcZPtail',
            codeText: 'abc',
            strongText: 'P',
            listCount: 1,
        },
    ]) {
        const parsed = parseDocument(source);
        assertEqual(serializeDocument(parsed), source);
        const rendered = document.createElement('div');
        rendered.append(render(parsed));
        assertEqual(rendered.textContent, text);
        assertEqual(rendered.querySelectorAll('a').length, linkCount);
        assertEqual(rendered.querySelector('a a'), null);
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, codeCount);
        if (codeText !== null) {
            assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
        }
        assertEqual(rendered.querySelectorAll('strong').length, strongCount);
        if (strongText !== null) {
            assertEqual(rendered.querySelector('strong')?.textContent, strongText);
        }
        assertEqual(rendered.querySelectorAll('em').length, emCount);
        if (emText !== null) {
            assertEqual(rendered.querySelector('em')?.textContent, emText);
        }
        assertEqual(rendered.querySelectorAll('u').length, underlineCount);
        if (underlineText !== null) {
            assertEqual(rendered.querySelector('u')?.textContent, underlineText);
        }
        assertEqual(rendered.querySelectorAll('s').length, strikeCount);
        if (strikeText !== null) {
            assertEqual(rendered.querySelector('s')?.textContent, strikeText);
        }
        assertEqual(rendered.querySelectorAll('.wysiwyg-spoiler').length, spoilerCount);
        if (spoilerText !== null) {
            assertEqual(
                rendered.querySelector('.wysiwyg-spoiler')?.textContent,
                spoilerText,
            );
        }
        if (linkText !== null) {
            assertEqual(rendered.querySelector('a')?.textContent, linkText);
        }
        assertEqual(rendered.querySelectorAll('ul, ol').length, listCount);
        assertEqual(rendered.querySelectorAll('blockquote').length, quoteCount);
    }
}

export function testWordDeletionLiteralRunSourcesRoundTripAndRender() {
    for (const {
        source,
        text,
        codeText,
        codeCount = 1,
        linkText = null,
        linkCount = linkText === null ? 0 : 1,
        strongText = null,
        strongCount = strongText === null ? 0 : 1,
        listCount = 0,
        quoteCount = 0,
    } of [
        {
            source: '`abc`Z**B**',
            text: 'abcZB',
            codeText: 'abc',
            strongText: 'B',
        },
        {
            source: '# `abc`Z**B**',
            text: 'abcZB',
            codeText: 'abc',
            strongText: 'B',
        },
        {
            source: '-# `abc`Z**B**',
            text: 'abcZB',
            codeText: 'abc',
            strongText: 'B',
        },
        {
            source: '- `abc`Z**B**',
            text: 'abcZB',
            codeText: 'abc',
            strongText: 'B',
            listCount: 1,
        },
        {
            source: '1. `abc`Z**B**',
            text: 'abcZB',
            codeText: 'abc',
            strongText: 'B',
            listCount: 1,
        },
        {
            source: '- parent\n  - `abc`Z**B**',
            text: 'parentabcZB',
            codeText: 'abc',
            strongText: 'B',
            listCount: 2,
        },
        {
            source: '> - `abc`Z**B**',
            text: 'abcZB',
            codeText: 'abc',
            strongText: 'B',
            listCount: 1,
            quoteCount: 1,
        },
        {
            source: '# `abc`Z',
            text: 'abcZ',
            codeText: 'abc',
        },
        {
            source: '# **`abc`Z**',
            text: 'abcZ',
            codeText: 'abc',
            strongText: 'abcZ',
        },
        {
            source: '# **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
        },
        {
            source: '-# **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
        },
        {
            source: '- **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
            listCount: 1,
        },
        {
            source: '1. **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
            listCount: 1,
        },
        {
            source: '- parent\n  - **P**`abc`',
            text: 'parentPabc',
            codeText: 'abc',
            strongText: 'P',
            listCount: 2,
        },
        {
            source: '> - **P**`abc`',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
            listCount: 1,
            quoteCount: 1,
        },
        {
            source: '# **P****`abc`**',
            text: 'Pabc',
            codeText: 'abc',
            strongText: 'P',
            strongCount: 2,
        },
        {
            source: '[x y `abc`Z**B**](https://e.com)',
            text: 'x y abcZB',
            codeText: 'abc',
            linkText: 'x y abcZB',
            strongText: 'B',
        },
        {
            source: '[x y `abc`Z](https://e.com)',
            text: 'x y abcZ',
            codeText: 'abc',
            linkText: 'x y abcZ',
        },
    ]) {
        const parsed = parseDocument(source);
        assertEqual(serializeDocument(parsed), source);
        const rendered = document.createElement('div');
        rendered.append(render(parsed));
        assertEqual(rendered.textContent, text);
        assertEqual(rendered.querySelectorAll('code.wysiwyg-inline-code').length, codeCount);
        assertEqual(rendered.querySelector('code.wysiwyg-inline-code')?.textContent, codeText);
        assertEqual(rendered.querySelectorAll('a').length, linkCount);
        assertEqual(rendered.querySelector('a a'), null);
        if (linkText !== null) {
            assertEqual(rendered.querySelector('a')?.textContent, linkText);
        }
        assertEqual(rendered.querySelectorAll('strong').length, strongCount);
        if (strongText !== null) {
            assertEqual(rendered.querySelector('strong')?.textContent, strongText);
        }
        assertEqual(rendered.querySelectorAll('ul, ol').length, listCount);
        assertEqual(rendered.querySelectorAll('blockquote').length, quoteCount);
    }
}

export function testSourceOffsetMappingHandlesEscapesArrowsAndWrappers() {
    const nodes = parseInline('a\\*b->c **bold**');
    const source = serializeInline(nodes);
    assertEqual(source, 'a\\*b->c **bold**');
    assertEqual(sourceOffsetToVisibleOffset(nodes, 0), 0);
    assertEqual(sourceOffsetToVisibleOffset(nodes, source.length), inlineVisibleText(nodes).length);
    assertEqual(inlineVisibleText(nodes), 'a*b→c bold');
    const afterArrow = source.indexOf('c') + 1;
    assertEqual(sourceOffsetToVisibleOffset(nodes, afterArrow), 5);
}

export function testSplitInlineAtPreservesCleanSource() {
    const nodes = parseInline('plain **bold** tail');
    const split = splitInlineAt(nodes, 8);
    assertEqual(serializeInline(split.before), 'plain **bo**');
    assertEqual(serializeInline(split.after), '**ld** tail');
    assertEqual(inlineVisibleText([...split.before, ...split.after]), 'plain bold tail');
    const inside = splitInlineAt(parseInline('hello'), 2);
    assertEqual(serializeInline(inside.before), 'he');
    assertEqual(serializeInline(inside.after), 'llo');
}

export function testDocumentBlockStructures() {
    const paragraph = parseDocument('hello');
    assertEqual(paragraph.blocks[0].type, 'paragraph');

    const heading = parseDocument('## Heading');
    assertEqual(heading.blocks[0].type, 'heading');
    assertEqual(heading.blocks[0].level, 2);

    const subtext = parseDocument('-# Subtle');
    assertEqual(subtext.blocks[0].type, 'subtext');

    const hr = parseDocument('---');
    assertEqual(hr.blocks[0].type, 'hr');

    const list = parseDocument('- one\n  1. nested\n- two');
    assertEqual(list.blocks.length, 1);
    assertEqual(list.blocks[0].type, 'list');
    assertEqual(list.blocks[0].ordered, false);
    assertEqual(list.blocks[0].items.length, 2);
    assertEqual(list.blocks[0].items[0].children.length, 1);
    assertEqual(list.blocks[0].items[0].children[0].ordered, true);

    const quote = parseDocument('> first\n> > inner');
    assertEqual(quote.blocks[0].type, 'blockquote');
    assertEqual(quote.blocks[0].contentDoc.blocks[0].type, 'paragraph');
    assertEqual(quote.blocks[0].contentDoc.blocks[1].type, 'blockquote');

    const code = parseDocument('```js\nconst x = 1;\n```');
    assertEqual(code.blocks[0].type, 'codeBlock');
    assertEqual(code.blocks[0].language, 'js');
    assertEqual(code.blocks[0].content, 'const x = 1;');
}

export function testRenderUsesSafeDiscordMarkdownDomSubset() {
    const fragment = render(parseDocument(
        '# Heading\n\n**bold** *italic* _also_ __under__ ~~strike~~ ||spoiler|| '
        + '`code` [link](https://example.com) [bad](javascript:alert(1))\n\n'
        + '- one\n  - nested\n\n> quote\n\n```js\nconst x = 1;\n```\n\n---',
    ));
    const container = document.createElement('div');
    container.append(fragment);

    const heading = container.querySelector('.wysiwyg-heading--1');
    assertEqual(heading?.tagName, 'P');
    assertEqual(heading?.getAttribute('role'), 'heading');
    assertEqual(heading?.getAttribute('aria-level'), '1');
    assertEqual(container.querySelector('strong')?.textContent, 'bold');
    assertEqual(container.querySelectorAll('em').length, 2);
    assertEqual(container.querySelector('u')?.textContent, 'under');
    assertEqual(container.querySelector('s')?.textContent, 'strike');
    const spoiler = container.querySelector('.wysiwyg-spoiler');
    assertEqual(spoiler?.textContent, 'spoiler');
    assertEqual(spoiler?.getAttribute('tabindex'), '0');
    assertEqual(container.querySelector('code.wysiwyg-inline-code')?.textContent, 'code');
    const links = [...container.querySelectorAll('a.wysiwyg-link')];
    assertEqual(links.length, 1);
    assertEqual(links[0].getAttribute('href'), 'https://example.com');
    assertEqual(links[0].getAttribute('target'), '_blank');
    assertEqual(links[0].getAttribute('rel'), 'noopener noreferrer');
    assertEqual(container.querySelector('ul.wysiwyg-list > li > ul.wysiwyg-list > li')?.textContent, 'nested');
    assertEqual(container.querySelector('blockquote.wysiwyg-blockquote')?.textContent, 'quote');
    const pre = container.querySelector('pre.wysiwyg-code-block');
    assertEqual(pre?.getAttribute('data-language'), 'js');
    assertEqual(pre?.querySelector('code')?.textContent, 'const x = 1;');
    assertEqual(container.querySelector('hr.wysiwyg-hr') !== null, true);
    assertTrue(container.textContent.includes('[bad](javascript:alert(1))'));
}

export function testRenderNeverInjectsRawHtmlOrSentinels() {
    const source = '<img src=x onerror="window.__modelXss = 1"> <script>window.__modelXss = 1</script> '
        + '[tab](java\tscript:alert(1)) [c1](javascript:\u0080alert(1))';
    const container = document.createElement('div');
    container.append(render(parseDocument(source)));
    assertEqual(window.__modelXss, undefined);
    assertEqual(container.querySelectorAll('img, script, a').length, 0);
    assertTrue(container.textContent.includes('<img src=x onerror='));
    const html = container.innerHTML;
    assertFalse(html.includes('\u200b'), 'render must not emit zero-width space sentinels');
    assertFalse(html.includes('data-md-marker'), 'render must not emit DOM source marker metadata');
}

export function testRenderEmptyBlocksUsePlaceholderBreaks() {
    const container = document.createElement('div');
    container.append(render(parseDocument('a\n\n')));
    const paragraphs = [...container.querySelectorAll('p.wysiwyg-paragraph')];
    assertEqual(paragraphs.length, 2);
    assertEqual(paragraphs[0].textContent, 'a');
    assertTrue(paragraphs[1].querySelector('br[data-wysiwyg-placeholder]') !== null);
    assertFalse(container.textContent.includes('\u200b'));
}

export function testRenderPreservesSafeLinkSchemesAndNestedQuotes() {
    for (const url of [
        'https://example.com/a?b=1',
        'http://example.com',
        'mailto:test@example.com',
    ]) {
        const container = document.createElement('div');
        container.append(render(parseDocument(`[x](${url})`)));
        assertEqual(container.querySelector('a')?.getAttribute('href'), url);
    }
    for (const url of [
        'javascript:alert(1)',
        'data:text/html,alert(1)',
        'vbscript:msgbox(1)',
        'java\u0001script:alert(1)',
    ]) {
        const container = document.createElement('div');
        container.append(render(parseDocument(`[x](${url})`)));
        assertEqual(container.querySelector('a'), null, `unsafe scheme ${url} must stay text`);
    }

    const deep = '> '.repeat(20) + 'x';
    const container = document.createElement('div');
    container.append(render(parseDocument(deep)));
    assertTrue(container.querySelectorAll('blockquote').length <= 8);
    assertTrue(container.textContent.includes('x'));
}

export function testEditedBlockDirtySerializationIsDeterministic() {
    const documentModel = parseDocument('> quoted **bold**');
    const paragraph = documentModel.blocks[0].contentDoc.blocks[0];
    paragraph.inline = [...paragraph.inline, {type: 'text', text: '!'}];
    delete paragraph.source;
    const quote = documentModel.blocks[0];
    // The blockquote still has source, but its child is no longer clean.
    assertEqual(serialize(documentModel), '> quoted **bold**!');
    assertEqual(serializeDocument(parseDocument(serialize(documentModel))), '> quoted **bold**!');
}

export function testDeepQuoteAndLargeInputDoNotThrow() {
    const source = '> '.repeat(2600) + 'x';
    const documentModel = parseDocument(source);
    assertEqual(serialize(documentModel), source);
    const container = document.createElement('div');
    container.append(render(documentModel));
    assertTrue(container.textContent.includes('x'));
}

export function testParseInlineProducesExpectedNodeTypes() {
    const nodes = parseInline('**bold** *em* _em2_ __under__ ~~s~~ ||sp|| `c` [l](https://e.test)');
    assertDeepEqual(
        nodes.map((node) => node.type),
        ['strong', 'text', 'emphasis', 'text', 'emphasis', 'text', 'underline', 'text', 'strike', 'text', 'spoiler', 'text', 'code', 'text', 'link'],
    );
    assertEqual(serializeInline(nodes), '**bold** *em* _em2_ __under__ ~~s~~ ||sp|| `c` [l](https://e.test)');
}


export function testEditedMultilineCodeBlockChoosesFenceLongerThanContentRuns() {
    const documentModel = parseDocument('```js\ncode\n```');
    const block = documentModel.blocks[0];
    block.content = 'a\n```\nb';
    block.contentLineCount = 3;
    delete block.source;
    const serialized = serialize(documentModel);
    assertEqual(serialized, '````js\na\n```\nb\n````');
    const reparsed = parseDocument(serialized);
    assertEqual(reparsed.blocks.length, 1);
    assertEqual(reparsed.blocks[0].type, 'codeBlock');
    assertEqual(reparsed.blocks[0].content, 'a\n```\nb');
    assertEqual(reparsed.blocks[0].language, 'js');
    assertEqual(serialize(reparsed), serialized);

    const created = parseDocument('');
    created.blocks = [{
        type: 'codeBlock',
        singleLine: false,
        fence: '```',
        fenceLength: 3,
        language: '',
        content: 'x\n````\ny',
        contentLineCount: 3,
    }];
    const createdSerialized = serialize(created);
    assertEqual(createdSerialized, '`````\nx\n````\ny\n`````');
    assertEqual(parseDocument(createdSerialized).blocks[0].content, 'x\n````\ny');
}

export function testEditedSingleLineCodeBlocksAndListContinuationsSerializeSafely() {
    for (const [content, expected] of [
        ['a\nb', '```\na\nb\n```'],
        ['`x', '```\n`x\n```'],
        ['x`', '```\nx`\n```'],
        ['', '```\n```'],
    ]) {
        const documentModel = parseDocument('```a```');
        const block = documentModel.blocks[0];
        assertEqual(block.singleLine, true);
        block.content = content;
        block.contentLineCount = content === '' ? 0 : content.split('\n').length;
        delete block.source;
        const serialized = serialize(documentModel);
        assertEqual(serialized, expected);
        const reparsed = parseDocument(serialized);
        assertEqual(reparsed.blocks.length, 1);
        assertEqual(reparsed.blocks[0].type, 'codeBlock');
        assertEqual(reparsed.blocks[0].content, content);
    }

    const listDocument = parseDocument('- one');
    listDocument.blocks[0].items[0].inline = [
        {type: 'text', text: 'one'},
        {type: 'break', kind: 'soft', source: '\n'},
        {type: 'text', text: '- two'},
    ];
    delete listDocument.blocks[0].source;
    const listSerialized = serialize(listDocument);
    assertEqual(listSerialized, '- one\n  \\- two');
    const reparsedList = parseDocument(listSerialized);
    assertEqual(reparsedList.blocks.length, 1);
    assertEqual(reparsedList.blocks[0].items.length, 1);
    assertEqual(reparsedList.blocks[0].items[0].children.length, 0);
    assertEqual(inlineVisibleText(reparsedList.blocks[0].items[0].inline), 'one\n- two');

    const dottedListDocument = parseDocument('- one');
    dottedListDocument.blocks[0].items[0].inline = [
        {type: 'text', text: 'one'},
        {type: 'break', kind: 'soft', source: '\n'},
        {type: 'text', text: '* two'},
    ];
    delete dottedListDocument.blocks[0].source;
    const dottedSerialized = serialize(dottedListDocument);
    assertEqual(dottedSerialized, '- one\n  \\* two');
    assertEqual(
        inlineVisibleText(parseDocument(dottedSerialized).blocks[0].items[0].inline),
        'one\n* two',
    );

    const paragraphDocument = parseDocument('one');
    paragraphDocument.blocks[0].inline = [
        {type: 'text', text: 'one'},
        {type: 'break', kind: 'soft', source: '\n'},
        {type: 'text', text: '    - two'},
    ];
    delete paragraphDocument.blocks[0].source;
    const paragraphSerialized = serialize(paragraphDocument);
    assertEqual(paragraphSerialized, 'one\n    \\- two');
    const reparsedParagraph = parseDocument(paragraphSerialized);
    assertEqual(reparsedParagraph.blocks.length, 1);
    assertEqual(reparsedParagraph.blocks[0].type, 'paragraph');
    assertEqual(inlineVisibleText(reparsedParagraph.blocks[0].inline), 'one\n    - two');

    const fenceDocument = parseDocument('one');
    fenceDocument.blocks[0].inline = [
        {type: 'text', text: 'one'},
        {type: 'break', kind: 'soft', source: '\n'},
        {type: 'text', text: '```'},
        {type: 'break', kind: 'soft', source: '\n'},
        {type: 'text', text: 'b'},
        {type: 'break', kind: 'soft', source: '\n'},
        {type: 'text', text: '```'},
    ];
    delete fenceDocument.blocks[0].source;
    const fenceSerialized = serialize(fenceDocument);
    assertEqual(fenceSerialized, 'one\n\\`\\`\\`\nb\n\\`\\`\\`');
    const reparsedFence = parseDocument(fenceSerialized);
    assertEqual(reparsedFence.blocks.length, 1);
    assertEqual(reparsedFence.blocks[0].type, 'paragraph');
    assertEqual(inlineVisibleText(reparsedFence.blocks[0].inline), 'one\n```\nb\n```');

    const starParagraph = parseDocument('');
    starParagraph.blocks[0].inline = [{type: 'text', text: '* '}];
    delete starParagraph.blocks[0].source;
    assertEqual(serialize(starParagraph), '\\* ');
    assertEqual(parseDocument(serialize(starParagraph)).blocks[0].type, 'paragraph');
}

export function testDirtyMarkersInListContinuationsAndWrappedBackslashBreaks() {
    for (const marker of ['* two', '+ two', '1. two', '  2. two', '    - two',
        '# head', '> quote', '-# note', '---', '```']) {
        const documentModel = parseDocument('- one');
        documentModel.blocks[0].items[0].inline = [
            {type: 'text', text: 'one'},
            {type: 'break', kind: 'soft', source: '\n'},
            {type: 'text', text: marker},
        ];
        delete documentModel.blocks[0].source;
        const serialized = serialize(documentModel);
        const reparsed = parseDocument(serialized);
        assertEqual(reparsed.blocks.length, 1);
        assertEqual(reparsed.blocks[0].type, 'list');
        assertEqual(reparsed.blocks[0].items.length, 1);
        assertEqual(reparsed.blocks[0].items[0].children.length, 0);
        assertEqual(inlineVisibleText(reparsed.blocks[0].items[0].inline), `one\n${marker}`);
    }

    const softSlash = [{
        type: 'strong',
        marker: '**',
        children: [
            {type: 'text', text: 'a\\'},
            {type: 'break', kind: 'soft', source: '\n'},
            {type: 'text', text: 'b'},
        ],
    }];
    assertEqual(serializeInline(softSlash), '**a\\\\**\n**b**');
    const reparsedSoft = parseDocument(serializeInline(softSlash));
    assertEqual(inlineVisibleText(reparsedSoft.blocks[0].inline), 'a\\\nb');

    const hardSlash = [{
        type: 'strong',
        marker: '**',
        children: [
            {type: 'text', text: 'a\\'},
            {type: 'break', kind: 'hard', source: '\\\n'},
            {type: 'text', text: 'b'},
        ],
    }];
    assertEqual(serializeInline(hardSlash), '**a\\\\**\\\n**b**');
    const reparsedHard = parseDocument(serializeInline(hardSlash));
    assertEqual(reparsedHard.blocks[0].inline[1].kind, 'hard');
    assertEqual(inlineVisibleText(reparsedHard.blocks[0].inline), 'a\\\nb');
}

export function testDirtyInlineWrappersAndCodeSplitAcrossLineBreaks() {
    const wrapped = [{
        type: 'strong',
        marker: '**',
        children: [
            {type: 'text', text: 'a'},
            {type: 'break', kind: 'soft', source: '\n'},
            {type: 'text', text: 'b'},
        ],
    }];
    assertEqual(serializeInline(wrapped), '**a**\n**b**');
    const reparsedWrapped = parseDocument(serializeInline(wrapped));
    assertEqual(reparsedWrapped.blocks.length, 1);
    assertEqual(inlineVisibleText(reparsedWrapped.blocks[0].inline), 'a\nb');

    const hardWrapped = [{
        type: 'strong',
        marker: '**',
        children: [
            {type: 'text', text: 'a'},
            {type: 'break', kind: 'hard', source: '\\\n'},
            {type: 'text', text: 'b'},
        ],
    }];
    const hardSerialized = serializeInline(hardWrapped);
    assertEqual(hardSerialized, '**a**\\\n**b**');
    const reparsedHard = parseDocument(hardSerialized);
    assertEqual(reparsedHard.blocks.length, 1);
    assertEqual(reparsedHard.blocks[0].inline[1].kind, 'hard');

    assertEqual(serializeInline([{type: 'code', text: 'a\nb'}]), '`a`\n`b`');
}

export function testDirtyNestedWrappersSerializeValidRoundTrippingMarkdown() {
    const emphasisAroundStrong = [{
        type: 'emphasis',
        marker: '*',
        children: [
            {type: 'strong', children: [{type: 'text', text: 'ab'}]},
            {type: 'text', text: 'cd'},
        ],
    }];
    const emphasisRaw = serializeInline(emphasisAroundStrong);
    assertEqual(emphasisRaw, '_**ab**cd_');
    const reparsedEmphasis = parseDocument(emphasisRaw);
    assertEqual(inlineVisibleText(reparsedEmphasis.blocks[0].inline), 'abcd');
    const renderedEmphasis = document.createElement('div');
    renderedEmphasis.append(render(parseDocument(emphasisRaw)));
    assertEqual(renderedEmphasis.querySelector('em strong')?.textContent, 'ab');
    assertEqual(renderedEmphasis.querySelector('em')?.textContent, 'abcd');
    assertFalse(renderedEmphasis.textContent.includes('*'));

    const strongAroundEmphasis = [{
        type: 'strong',
        marker: '**',
        children: [
            {type: 'emphasis', children: [{type: 'text', text: 'a'}]},
            {type: 'text', text: 'b'},
        ],
    }];
    const strongRaw = serializeInline(strongAroundEmphasis);
    assertEqual(strongRaw, '***a*b**');
    const renderedStrong = document.createElement('div');
    renderedStrong.append(render(parseDocument(strongRaw)));
    assertEqual(renderedStrong.querySelector('strong em')?.textContent, 'a');
    assertEqual(renderedStrong.querySelector('strong')?.textContent, 'ab');
    assertFalse(renderedStrong.textContent.includes('*'));

    const underscoreNested = [{
        type: 'underline',
        marker: '__',
        children: [{
            type: 'emphasis',
            marker: '_',
            children: [{type: 'text', text: 'a'}],
        }],
    }];
    const underscoreRaw = serializeInline(underscoreNested);
    assertEqual(underscoreRaw, '___a___');
    const renderedUnderscore = document.createElement('div');
    renderedUnderscore.append(render(parseDocument(underscoreRaw)));
    assertEqual(renderedUnderscore.querySelector('u em')?.textContent, 'a');
    assertFalse(renderedUnderscore.textContent.includes('_'));

    const duplicatedStrong = [{
        type: 'strong',
        marker: '**',
        children: [
            {type: 'strong', marker: '**', children: [{type: 'text', text: 'a'}]},
            {type: 'text', text: 'b'},
        ],
    }];
    assertEqual(serializeInline(duplicatedStrong), '**ab**');

    for (const [type, marker, text, query] of [
        ['strike', '~~', '~a~', 's'],
        ['spoiler', '||', '|a|', 'span.wysiwyg-spoiler'],
    ]) {
        const node = [{type, marker, children: [{type: 'text', text}]}];
        const expected = `${marker}\\${marker[0]}a\\${marker[0]}${marker}`;
        const raw = serializeInline(node);
        assertEqual(raw, expected);
        const reparsed = parseDocument(raw);
        assertEqual(inlineVisibleText(reparsed.blocks[0].inline), text);
        const rendered = document.createElement('div');
        rendered.append(render(reparsed));
        assertEqual(rendered.querySelector(query)?.textContent, text);
        assertFalse(rendered.textContent.includes(marker));
    }
}

export function testBoundaryEscapingAdjacentCodeSpansAndArrowText() {
    assertEqual(
        serializeInline([{type: 'code', text: 'a'}, {type: 'code', text: 'b'}]),
        '`ab`',
    );
    const emphasis = {type: 'emphasis', marker: '*', children: [{type: 'text', text: 'x'}]};
    assertEqual(
        serializeInline([{type: 'text', text: '*', source: '*'}, emphasis]),
        '\\**x*',
    );
    const strong = {type: 'strong', marker: '**', children: [{type: 'text', text: 'x'}]};
    assertEqual(
        serializeInline([{type: 'text', text: '\\', source: '\\'}, strong]),
        '\\\\**x**',
    );
    assertEqual(serializeInline([{type: 'text', text: '->'}]), '\\->');
    assertEqual(serializeInline([{type: 'text', text: '<-'}]), '<\\-');
    assertEqual(serializeInline([{type: 'text', text: '<->'}]), '<\\->');
    for (const arrow of ['->', '<-', '<->']) {
        const raw = serializeInline([{type: 'text', text: arrow}]);
        const rendered = document.createElement('div');
        rendered.append(render(parseDocument(raw)));
        assertEqual(rendered.textContent, arrow);
    }

    const trailingSlash = serializeCodeSpan('a\\');
    assertEqual(trailingSlash, '`a\\`');
    const reparsedSlash = parseDocument(trailingSlash);
    assertEqual(reparsedSlash.blocks[0].inline[0].type, 'code');
    assertEqual(reparsedSlash.blocks[0].inline[0].text, 'a\\');

    for (const content of ['`\\', 'a`\\', '`a\\']) {
        const raw = serializeCodeSpan(content);
        const reparsed = parseDocument(raw);
        assertEqual(reparsed.blocks.length, 1);
        assertEqual(reparsed.blocks[0].inline.length, 1);
        assertEqual(reparsed.blocks[0].inline[0].type, 'code');
        assertEqual(reparsed.blocks[0].inline[0].text, content);
    }
}


export function testIndentedListTransitionsAndMultilineCodeRoundTripUntouched() {
    for (const source of [
        ' 1. item\n2. item',
        ' - item\n- item',
        '  - item\r\n- item',
    ]) {
        assertEqual(serialize(parseDocument(source)), source);
        assertEqual(serialize(parseDocument(serialize(parseDocument(source)))), source);
    }

    for (const content of ['`a``', '``a`', 'a`b``c']) {
        const raw = serializeCodeSpan(content);
        const documentModel = parseDocument(raw);
        assertEqual(documentModel.blocks.length, 1);
        assertEqual(documentModel.blocks[0].type, 'paragraph');
        assertEqual(documentModel.blocks[0].inline.length, 1);
        assertEqual(documentModel.blocks[0].inline[0].type, 'code');
        assertEqual(documentModel.blocks[0].inline[0].text, content);
    }

    const multilineParagraph = serializeDocument({
        type: 'document',
        blocks: [{
            type: 'paragraph',
            inline: [
                {type: 'text', text: 'line'},
                {type: 'break', kind: 'soft', source: '\n'},
                {type: 'code', text: '`a``'},
            ],
        }],
        prefix: '',
        suffix: '',
    });
    const reparsed = parseDocument(multilineParagraph);
    assertEqual(reparsed.blocks.length, 1);
    assertEqual(reparsed.blocks[0].type, 'paragraph');
    assertEqual(inlineVisibleText(reparsed.blocks[0].inline), 'line\n`a``');

    const indentedCode = serializeDocument({
        type: 'document',
        blocks: [{
            type: 'paragraph',
            inline: [
                {type: 'text', text: '  '},
                {type: 'code', text: '`a``'},
            ],
        }],
        prefix: '',
        suffix: '',
    });
    const indentedReparsed = parseDocument(indentedCode);
    assertEqual(indentedReparsed.blocks.length, 1);
    assertEqual(indentedReparsed.blocks[0].type, 'paragraph');
    assertEqual(inlineVisibleText(indentedReparsed.blocks[0].inline), '  `a``');
}

export function testDirtyMultilineQuoteTrailingEmptyChildrenRoundTrip() {
    for (const oneLine of ['a', '---', '```\ncode\n```']) {
        const children = oneLine === '---'
            ? [{type: 'hr'}, {type: 'paragraph', inline: [], gapBefore: '\n\n'}]
            : oneLine.startsWith('```')
                ? [
                    {
                        type: 'codeBlock',
                        singleLine: false,
                        fence: '```',
                        fenceLength: 3,
                        language: '',
                        content: 'code',
                        contentLineCount: 1,
                    },
                    {type: 'paragraph', inline: [], gapBefore: '\n\n'},
                ]
                : [
                    {type: 'paragraph', inline: [{type: 'text', text: oneLine}]},
                    {type: 'paragraph', inline: [], gapBefore: '\n\n'},
                ];
        const documentModel = {
            type: 'document',
            blocks: [{
                type: 'blockquote',
                kind: 'multiline',
                leading: '',
                markerPrefix: '>>> ',
                contentDoc: {
                    type: 'document',
                    blocks: children,
                    prefix: '',
                    suffix: '',
                },
            }],
            prefix: '',
            suffix: '',
        };
        const serialized = serializeDocument(documentModel);
        const reparsed = parseDocument(serialized);
        assertEqual(reparsed.blocks.length, 1);
        assertEqual(reparsed.blocks[0].type, 'blockquote');
        assertEqual(reparsed.blocks[0].contentDoc.blocks.length, 2);
        assertEqual(serializeDocument(reparsed), serialized);
    }
}

export function testEditedLeadingMultiBacktickCodeLinesStayParagraphs() {
    for (const [source, expected] of [
        ['```a```x', '``` a ```'],
        ['````a````x', '```` a ````'],
        ['```a`b```x', '``` a`b ```'],
        ['```a``` x', '``` a ```'],
    ]) {
        const documentModel = parseDocument(source);
        assertEqual(serialize(documentModel), source);
        const block = documentModel.blocks[0];
        const code = block.inline[0];
        delete block.source;
        block.inline = [code];

        const serialized = serializeDocument(documentModel);
        assertEqual(serialized, expected, `${source} edited serialization`);
        const reparsed = parseDocument(serialized);
        assertEqual(reparsed.blocks.length, 1);
        assertEqual(reparsed.blocks[0].type, 'paragraph');
        assertEqual(reparsed.blocks[0].inline[0].type, 'code');
        assertEqual(reparsed.blocks[0].inline[0].text, code.text);

        const fromModel = document.createElement('div');
        fromModel.append(render(documentModel));
        const fromRaw = document.createElement('div');
        fromRaw.append(render(reparsed));
        assertEqual(fromModel.innerHTML, fromRaw.innerHTML, `${source} render equality`);
    }
}


export function testStripGapHorizontalWhitespacePreservesMixedNewlineCount() {
    assertEqual(stripGapHorizontalWhitespace('\r\r \n'), '\n\n\n');
    assertEqual(stripGapHorizontalWhitespace('\r\r\t\n'), '\n\n\n');
    assertEqual(stripGapHorizontalWhitespace('\r  \r  \n'), '\n\n\n');
    assertEqual(stripGapHorizontalWhitespace('\r\n  \n'), '\r\n\n');
    assertEqual(stripGapHorizontalWhitespace('\r\r'), '\r\r');

    for (const gap of ['\r\r \n', '\r\r\t\n']) {
        const documentModel = {
            type: 'document',
            blocks: [
                {
                    type: 'paragraph',
                    inline: [{type: 'text', text: 'a'}],
                },
                {
                    type: 'paragraph',
                    inline: [{type: 'text', text: 'b'}],
                    gapBefore: gap,
                },
            ],
            prefix: '',
            suffix: '',
        };
        assertEqual(serializeDocument(documentModel), 'a\n\n\nb');
    }
}

export function testSharedInlineMetadataTablesStayConsistent() {
    const commands = [...INLINE_COMMANDS].sort();
    assertDeepEqual(commands, [
        'bold', 'inline-code', 'italic', 'spoiler', 'strikethrough', 'underline',
    ]);
    for (const command of commands) {
        const type = INLINE_COMMAND_TYPES[command];
        assertEqual(INLINE_TYPE_COMMANDS[type], command, `${command} reverse command`);
        assertTrue(INLINE_FORMAT_MARKERS[command].length > 0, `${command} marker`);
        assertEqual(defaultMarkerForNode({type}), INLINE_FORMAT_MARKERS[command]);
    }
    assertEqual(defaultMarkerForNode({type: 'strong', marker: '__'}), '__');
    for (const [block, expected] of [
        [{type: 'paragraph'}, true],
        [{type: 'heading'}, true],
        [{type: 'subtext'}, true],
        [{type: 'codeBlock'}, false],
        [{type: 'list'}, false],
        [null, false],
        [undefined, false],
    ]) {
        assertEqual(isInlineBlock(block), expected, `isInlineBlock ${JSON.stringify(block)}`);
    }
    for (const [type, expected] of [
        ['strong', true], ['emphasis', true], ['underline', true],
        ['strike', true], ['spoiler', true], ['link', false],
        ['code', false], ['text', false],
    ]) {
        assertEqual(isInlineWrapperNode({type}), expected, `isInlineWrapperNode ${type}`);
    }
    assertEqual(isInlineWrapperNode(null), false);
    assertDeepEqual(
        rebuildInlineNode({type: 'link', url: 'https://example.com'}, [{type: 'text', text: 'x'}]),
        {type: 'link', url: 'https://example.com', children: [{type: 'text', text: 'x'}]},
    );
    assertDeepEqual(
        rebuildInlineNode({type: 'strong'}, [], true),
        {type: 'strong', children: [], marker: '**'},
    );
    assertDeepEqual(
        rebuildInlineNode({type: 'strong', marker: '__'}, [], false),
        {type: 'strong', children: [], marker: '__'},
    );
    const nested = [
        {type: 'strong', children: [{type: 'strong', children: [{type: 'text', text: 'a'}]}]},
        {type: 'text', text: 'b'},
    ];
    assertDeepEqual(
        flattenSameTypeWrappers(nested, 'strong'),
        [{type: 'text', text: 'a'}, {type: 'text', text: 'b'}],
    );
}

export function testBacktickFenceAndInlineVisibleLengthHelpersMatchMatrix() {
    for (const [text, minimum, expected] of [
        ['', undefined, 3],
        ['abc', undefined, 3],
        ['a`b', undefined, 3],
        ['``', undefined, 3],
        ['```', undefined, 4],
        ['````', undefined, 5],
        ['``', 5, 5],
        ['`````', 2, 6],
    ]) {
        const actual = minimum === undefined
            ? backtickFenceLength(text)
            : backtickFenceLength(text, minimum);
        assertEqual(actual, expected, `backtickFenceLength ${JSON.stringify(text)}/${minimum}`);
    }
    const nodes = [
        {type: 'text', text: 'a'},
        {
            type: 'strong',
            children: [
                {type: 'code', text: 'bc'},
                {type: 'break', kind: 'soft'},
                {type: 'text', text: 'de'},
            ],
        },
        {type: 'code', text: 'f'},
    ];
    assertEqual(inlineVisibleText(nodes), 'abc\ndef');
    assertEqual(inlineVisibleLength(nodes), 7);
    assertEqual(inlineNodeVisibleLength(nodes[1]), 5);
    assertDeepEqual(inlineCodeRanges(nodes), [{start: 1, end: 3}, {start: 6, end: 7}]);
    for (const [offset, expected] of [
        [0, {atStart: false, atEnd: false, inside: false}],
        [1, {atStart: true, atEnd: false, inside: false}],
        [2, {atStart: false, atEnd: false, inside: true}],
        [3, {atStart: false, atEnd: true, inside: false}],
        [4, {atStart: false, atEnd: false, inside: false}],
        [6, {atStart: true, atEnd: false, inside: false}],
        [7, {atStart: false, atEnd: true, inside: false}],
    ]) {
        assertDeepEqual(inlineCodeAtOffset(nodes, offset), expected, `inlineCodeAtOffset ${offset}`);
    }
}
