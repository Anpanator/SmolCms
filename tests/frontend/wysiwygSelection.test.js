import {assertDeepEqual, assertEqual, assertThrows, assertTrue} from './assert.js';
import {
    anchorsEqual,
    applySelectionToDom,
    normalizeAnchor,
    collectDomLeaves,
    collectModelLeaves,
    compareAnchors,
    createAnchor,
    createSelection,
    domPointToModel,
    domSelectionToModel,
    findModelLeaf,
    modelPointToDom,
    orderedSelection,
    selectionIsCollapsed,
    selectionToDomRange,
} from '../../public/js/wysiwygSelection.js';
import {parseDocument, render, serialize} from '../../public/js/wysiwygModel.js';

function renderFixture(markdown) {
    const documentModel = parseDocument(markdown);
    const surface = document.createElement('div');
    surface.setAttribute('contenteditable', 'true');
    surface.append(render(documentModel));
    document.body.append(surface);
    return {documentModel, surface};
}

function removeSurface(surface) {
    surface.remove();
    window.getSelection()?.removeAllRanges();
}

const COMPLEX_MARKDOWN = [
    '# Heading **bold**',
    '',
    'plain *italic* line\\',
    'soft next',
    '',
    '- one',
    '  - nested **two**',
    '    1. deep',
    '- three',
    '',
    '> quoted [link](https://example.com)',
    '>',
    '> second',
    '',
    '```js',
    'const x = 1;',
    '```',
    '',
    '---',
    '',
    'a\n\n',
].join('\n');

export function testModelLeavesCoverEmptyInlineNestedAndCodeNodes() {
    const documentModel = parseDocument(COMPLEX_MARKDOWN);
    const leaves = collectModelLeaves(documentModel);
    assertTrue(leaves.some((leaf) => leaf.kind === 'code' && leaf.path.length === 1));
    assertTrue(leaves.some((leaf) => leaf.path.includes('items')));
    assertTrue(leaves.some((leaf) => leaf.path.includes('lists')));
    assertTrue(leaves.some((leaf) => leaf.path.includes('children')));
    assertTrue(leaves.some((leaf) => leaf.length === 0));

    const empty = parseDocument('\n\n');
    const emptyLeaves = collectModelLeaves(empty);
    assertEqual(emptyLeaves.length, 2);
    assertEqual(emptyLeaves[0].length, 0);
    assertEqual(emptyLeaves[1].length, 0);
    assertEqual(findModelLeaf(empty, [1])?.length, 0);
}

export function testEveryModelAnchorRoundTripsThroughRenderedDom() {
    const {documentModel, surface} = renderFixture(COMPLEX_MARKDOWN);
    try {
        const leaves = collectModelLeaves(documentModel);
        const domLeaves = collectDomLeaves(surface);
        assertEqual(domLeaves.length, leaves.length);
        for (const leaf of leaves) {
            for (let offset = 0; offset <= leaf.length; offset++) {
                const anchor = createAnchor(leaf.path, offset);
                const point = modelPointToDom(surface, documentModel, anchor);
                assertTrue(
                    point.node === surface || surface.contains(point.node),
                    `anchor ${JSON.stringify(anchor)} must map inside the surface`,
                );
                const roundTrip = domPointToModel(surface, documentModel, point.node, point.offset);
                assertTrue(
                    anchorsEqual(roundTrip, anchor),
                    `anchor ${JSON.stringify(anchor)} mapped through DOM as ${JSON.stringify(roundTrip)}`,
                );
            }
        }
    } finally {
        removeSurface(surface);
    }
}

export function testEmptyBlocksAndTrailingNewlinesMapDeterministically() {
    const {documentModel, surface} = renderFixture('a\n\n\n\nb\n');
    try {
        assertEqual(documentModel.blocks.length, 3);
        assertEqual(serialize(documentModel), 'a\n\n\n\nb\n');
        assertEqual(collectModelLeaves(documentModel).length, 3);
        for (const leaf of collectModelLeaves(documentModel)) {
            const point = modelPointToDom(surface, documentModel, createAnchor(leaf.path, 0));
            const anchor = domPointToModel(surface, documentModel, point.node, point.offset);
            assertTrue(anchorsEqual(anchor, createAnchor(leaf.path, 0)));
        }
        const emptyBlock = documentModel.blocks[1];
        assertEqual(emptyBlock.type, 'paragraph');
        assertTrue(surface.querySelectorAll('p.wysiwyg-paragraph')[1].querySelector('br[data-wysiwyg-placeholder]') !== null);
        assertTrue(!surface.innerHTML.includes('\u200b'));
    } finally {
        removeSurface(surface);
    }
}

export function testSoftBreakAndInlineWrapperOffsetsMap() {
    const {documentModel, surface} = renderFixture('a **bold**\nb');
    try {
        const leaf = collectModelLeaves(documentModel)[0];
        assertEqual(leaf.length, 8); // a space b o l d newline b
        const offsets = [];
        for (let offset = 0; offset <= leaf.length; offset++) {
            const point = modelPointToDom(surface, documentModel, createAnchor(leaf.path, offset));
            const back = domPointToModel(surface, documentModel, point.node, point.offset);
            assertEqual(back.offset, offset);
            offsets.push([point.node.nodeName, point.offset]);
        }
        assertEqual(offsets.length, 9);
        const br = surface.querySelector('br[data-wysiwyg-break]');
        assertTrue(br !== null, 'soft break must render as a real break node, not a sentinel');
        assertEqual(br.getAttribute('data-wysiwyg-break'), 'soft');
        assertEqual(surface.querySelector('strong')?.textContent, 'bold');
    } finally {
        removeSurface(surface);
    }
}

export function testCodeBlockOffsetsIncludeTrailingNewlines() {
    const {documentModel, surface} = renderFixture('```\ncode\n\n```');
    try {
        const leaves = collectModelLeaves(documentModel);
        assertEqual(leaves.length, 1);
        assertEqual(leaves[0].kind, 'code');
        assertEqual(leaves[0].length, 5); // "code\n"
        assertEqual(surface.querySelector('pre code')?.textContent, 'code\n');
        for (let offset = 0; offset <= 5; offset++) {
            const point = modelPointToDom(surface, documentModel, createAnchor(leaves[0].path, offset));
            const back = domPointToModel(surface, documentModel, point.node, point.offset);
            assertEqual(back.offset, offset);
        }
        for (let offset = 4; offset <= 5; offset++) {
            const point = modelPointToDom(surface, documentModel, createAnchor(leaves[0].path, offset));
            assertEqual(point.node.nodeType, Node.TEXT_NODE);
            assertEqual(point.offset, offset);
        }
    } finally {
        removeSurface(surface);
    }
}

export function testSelectionRangeOrderingAndDirectionRoundTrip() {
    const {documentModel, surface} = renderFixture('alpha\n\nbeta **gamma**');
    try {
        const leaves = collectModelLeaves(documentModel);
        const start = createAnchor(leaves[0].path, 2);
        const end = createAnchor(leaves[1].path, 6);
        const forward = createSelection(start, end);
        assertEqual(selectionIsCollapsed(forward), false);
        assertEqual(compareAnchors(documentModel, start, end), -1);
        assertEqual(compareAnchors(documentModel, end, start), 1);
        const ordered = orderedSelection(documentModel, forward);
        assertTrue(anchorsEqual(ordered.start, start));
        assertTrue(anchorsEqual(ordered.end, end));
        const backward = createSelection(end, start);
        const backwardOrdered = orderedSelection(documentModel, backward);
        assertTrue(anchorsEqual(backwardOrdered.start, start));
        assertTrue(anchorsEqual(backwardOrdered.end, end));

        const range = selectionToDomRange(surface, documentModel, forward);
        const mappedRange = {startContainer: range.startContainer, startOffset: range.startOffset,
            endContainer: range.endContainer, endOffset: range.endOffset};
        assertEqual(mappedRange.startContainer.nodeValue, 'alpha');
        assertEqual(mappedRange.startOffset, 2);
        assertEqual(range.toString(), 'phabeta g');
        assertEqual(range.startContainer, surface.querySelectorAll('p')[0].firstChild);
        assertEqual(range.endContainer.nodeValue, 'gamma');
        assertEqual(range.endOffset, 1);

        applySelectionToDom(surface, documentModel, backward);
        const fromDom = domSelectionToModel(surface, documentModel, window.getSelection());
        assertTrue(anchorsEqual(fromDom.anchor, end));
        assertTrue(anchorsEqual(fromDom.focus, start));
        assertEqual(window.getSelection().toString(), 'pha\n\nbeta g');
    } finally {
        removeSurface(surface);
    }
}

export function testNestedListAndQuotePathsMapToRenderedNodes() {
    const {documentModel, surface} = renderFixture('- one\n  - nested\n\n> quote\n>\n> second');
    try {
        const leaves = collectModelLeaves(documentModel);
        const listLeaves = leaves.filter((leaf) => leaf.path.includes('items'));
        assertEqual(listLeaves.length, 2);
        assertDeepEqual(listLeaves[1].path.slice(0, 3), [0, 'items', 0]);
        assertTrue(listLeaves[1].path.includes('lists'));
        const secondListLeaf = listLeaves[1];
        const point = modelPointToDom(surface, documentModel, createAnchor(secondListLeaf.path, 3));
        const nestedLi = surface.querySelector('ul ul li');
        assertTrue(nestedLi.contains(point.node));
        const back = domPointToModel(surface, documentModel, point.node, point.offset);
        assertTrue(anchorsEqual(back, createAnchor(secondListLeaf.path, 3)));

        const quoteLeaves = leaves.filter((leaf) => leaf.path.includes('children'));
        assertEqual(quoteLeaves.length, 2);
        assertTrue(quoteLeaves[0].path.includes('children'));
        const quoteText = createAnchor(quoteLeaves[1].path, 6);
        const quotePoint = modelPointToDom(surface, documentModel, quoteText);
        assertTrue(surface.querySelector('blockquote').contains(quotePoint.node));
        const quoteBack = domPointToModel(surface, documentModel, quotePoint.node, quotePoint.offset);
        assertTrue(anchorsEqual(quoteBack, quoteText));
    } finally {
        removeSurface(surface);
    }
}

export function testInlineCodeBoundaryAffinityRoundTripsThroughDom() {
    const {documentModel, surface} = renderFixture('a `code` b');
    try {
        const insideInterior = createAnchor([0], 3);
        const insidePoint = modelPointToDom(surface, documentModel, insideInterior);
        assertEqual(insidePoint.node.nodeType, Node.TEXT_NODE);
        assertEqual(insidePoint.node.nodeValue, 'code');
        assertEqual(insidePoint.offset, 1);
        assertTrue(anchorsEqual(
            domPointToModel(surface, documentModel, insidePoint.node, insidePoint.offset),
            insideInterior,
        ));

        const insideEnd = createAnchor([0], 6, 'inside-code');
        const insideEndPoint = modelPointToDom(surface, documentModel, insideEnd);
        assertEqual(insideEndPoint.node.nodeValue, 'code');
        assertEqual(insideEndPoint.offset, 4);
        const insideEndRoundTrip = domPointToModel(
            surface,
            documentModel,
            insideEndPoint.node,
            insideEndPoint.offset,
        );
        assertTrue(anchorsEqual(insideEndRoundTrip, insideEnd));
        assertEqual(insideEndRoundTrip.affinity, 'inside-code');

        const insideStart = createAnchor([0], 2, 'inside-code');
        const insideStartPoint = modelPointToDom(surface, documentModel, insideStart);
        assertEqual(insideStartPoint.node.nodeValue, 'code');
        assertEqual(insideStartPoint.offset, 0);
        assertTrue(anchorsEqual(
            domPointToModel(surface, documentModel, insideStartPoint.node, insideStartPoint.offset),
            insideStart,
        ));

        const outsideEnd = createAnchor([0], 6);
        const outsideEndPoint = modelPointToDom(surface, documentModel, outsideEnd);
        assertEqual(outsideEndPoint.node, surface.querySelector('p'));
        assertEqual(outsideEndPoint.offset, 2);
        const outsideEndRoundTrip = domPointToModel(
            surface,
            documentModel,
            outsideEndPoint.node,
            outsideEndPoint.offset,
        );
        assertTrue(anchorsEqual(outsideEndRoundTrip, outsideEnd));
        assertEqual(outsideEndRoundTrip.affinity ?? null, null);

        const outsideStart = createAnchor([0], 2);
        const outsideStartPoint = modelPointToDom(surface, documentModel, outsideStart);
        assertEqual(outsideStartPoint.node.nodeValue, 'a ');
        assertEqual(outsideStartPoint.offset, 2);
        assertTrue(anchorsEqual(
            domPointToModel(surface, documentModel, outsideStartPoint.node, outsideStartPoint.offset),
            outsideStart,
        ));

        const interior = createAnchor([0], 4);
        const interiorPoint = modelPointToDom(surface, documentModel, interior);
        const interiorRoundTrip = domPointToModel(
            surface,
            documentModel,
            interiorPoint.node,
            interiorPoint.offset,
        );
        assertTrue(anchorsEqual(interiorRoundTrip, interior));
        assertEqual(interiorRoundTrip.affinity ?? null, null);

        assertEqual(normalizeAnchor(documentModel, createAnchor([0], 1, 'inside-code')).affinity ?? null, null,
            'affinity outside an inline code boundary must be dropped');
    } finally {
        removeSurface(surface);
    }
}

export function testInlineCodeStartAffinityInsideLinkRoundTripsThroughDom() {
    const {documentModel, surface} = renderFixture('[`ab`](https://e.com)');
    try {
        const inside = createAnchor([0], 0, 'inside-code');
        const insidePoint = modelPointToDom(surface, documentModel, inside);
        assertEqual(insidePoint.node.nodeValue, 'ab');
        assertEqual(insidePoint.offset, 0);
        assertTrue(surface.querySelector('a.wysiwyg-link code.wysiwyg-inline-code')?.contains(insidePoint.node));
        const roundTrip = domPointToModel(
            surface,
            documentModel,
            insidePoint.node,
            insidePoint.offset,
        );
        assertTrue(anchorsEqual(roundTrip, inside));
        assertEqual(roundTrip.affinity, 'inside-code');

        const outside = createAnchor([0], 0);
        const outsidePoint = modelPointToDom(surface, documentModel, outside);
        assertEqual(outsidePoint.node, surface.querySelector('a.wysiwyg-link'));
        assertEqual(outsidePoint.offset, 0);
        const outsideRoundTrip = domPointToModel(
            surface,
            documentModel,
            outsidePoint.node,
            outsidePoint.offset,
        );
        assertTrue(anchorsEqual(outsideRoundTrip, outside));
        assertEqual(outsideRoundTrip.affinity ?? null, null);
    } finally {
        removeSurface(surface);
    }
}

export function testInlineCodeBoundaryInsideWrapperLinkRoundTripsThroughDom() {
    const {documentModel, surface} = renderFixture('**[x `ab` y](https://e.com)**');
    try {
        const inside = createAnchor([0], 2, 'inside-code');
        const point = modelPointToDom(surface, documentModel, inside);
        assertEqual(point.node.nodeValue, 'ab');
        assertEqual(point.offset, 0);
        assertTrue(
            surface.querySelector('strong a.wysiwyg-link code.wysiwyg-inline-code')
                ?.contains(point.node),
        );
        const roundTrip = domPointToModel(surface, documentModel, point.node, point.offset);
        assertTrue(anchorsEqual(roundTrip, inside));
        assertEqual(roundTrip.affinity, 'inside-code');
    } finally {
        removeSurface(surface);
    }
}

export function testInlineCodeRangeSelectionInsideWrapperLinkMapsStartAffinity() {
    const {documentModel, surface} = renderFixture('**[x `ab` y](https://e.com)**');
    try {
        const selection = createSelection(
            createAnchor([0], 2, 'inside-code'),
            createAnchor([0], 3),
        );
        const range = selectionToDomRange(surface, documentModel, selection);
        assertEqual(range.toString(), 'a');
        const domSelection = window.getSelection();
        domSelection.removeAllRanges();
        domSelection.addRange(range);
        const mapped = domSelectionToModel(surface, documentModel, domSelection);
        assertTrue(mapped !== null);
        assertTrue(anchorsEqual(mapped.anchor, createAnchor([0], 2, 'inside-code')));
        assertTrue(anchorsEqual(mapped.focus, createAnchor([0], 3)));
    } finally {
        removeSurface(surface);
    }
}

export function testClampAndInvalidPoints() {
    const {documentModel, surface} = renderFixture('abc');
    try {
        assertTrue(anchorsEqual(normalizeAnchor(documentModel, createAnchor([0], 99)), createAnchor([0], 3)));
        assertTrue(anchorsEqual(normalizeAnchor(documentModel, createAnchor([0], -4)), createAnchor([0], 0)));
        assertTrue(anchorsEqual(normalizeAnchor(documentModel, createAnchor([99], 4)), createAnchor([0], 0)));
        const outside = document.createElement('div');
        document.body.append(outside);
        try {
            assertThrows(() => domPointToModel(surface, documentModel, outside.firstChild ?? outside, 0));
        } finally {
            outside.remove();
        }
    } finally {
        removeSurface(surface);
    }
}

export function testSurfaceBoundaryPointsMapToFirstAndLastLeaves() {
    const {documentModel, surface} = renderFixture('alpha\n\nbeta');
    try {
        const start = domPointToModel(surface, documentModel, surface, 0);
        assertTrue(anchorsEqual(start, createAnchor([0], 0)));
        const end = domPointToModel(surface, documentModel, surface, surface.childNodes.length);
        assertTrue(anchorsEqual(end, createAnchor([1], 4)));
        const second = domPointToModel(surface, documentModel, surface, 1);
        assertTrue(anchorsEqual(second, createAnchor([1], 0)));
    } finally {
        removeSurface(surface);
    }
}

export function testRenderedDomHasNoSourceMetadataWeakMapsOrSentinels() {
    const {documentModel, surface} = renderFixture('**bold** and *italic*');
    try {
        assertEqual(surface.textContent.includes('\u200b'), false);
        assertEqual(surface.querySelector('[data-md-marker]'), null);
        const anchors = collectModelLeaves(documentModel).map((leaf) => leaf.path);
        assertEqual(anchors.length, 1);
        const before = serialize(documentModel);
        modelPointToDom(surface, documentModel, createAnchor([0], 4));
        assertEqual(serialize(documentModel), before, 'mapping must not mutate the model');
    } finally {
        removeSurface(surface);
    }
}

export function testContainerBoundaryPointsMapToNearestQuoteAndListLeaves() {
    const {documentModel, surface} = renderFixture(
        '- one\n  - nested\n- two\n\n> quote\n>\n> second',
    );
    try {
        const list = surface.querySelector('ul');
        const nestedList = surface.querySelector('ul ul');
        const quote = surface.querySelector('blockquote');
        const listStart = domPointToModel(surface, documentModel, list, 0);
        assertTrue(anchorsEqual(listStart, createAnchor([0, 'items', 0], 0)));
        const secondItemStart = domPointToModel(surface, documentModel, list, 1);
        assertTrue(anchorsEqual(secondItemStart, createAnchor([0, 'items', 1], 0)));
        const listEnd = domPointToModel(surface, documentModel, list, list.childNodes.length);
        assertTrue(anchorsEqual(listEnd, createAnchor([0, 'items', 1], 3)));

        const nestedStart = domPointToModel(surface, documentModel, nestedList, 0);
        assertTrue(anchorsEqual(
            nestedStart,
            createAnchor([0, 'items', 0, 'lists', 0, 'items', 0], 0),
        ));
        const nestedEnd = domPointToModel(
            surface,
            documentModel,
            nestedList,
            nestedList.childNodes.length,
        );
        assertTrue(anchorsEqual(
            nestedEnd,
            createAnchor([0, 'items', 0, 'lists', 0, 'items', 0], 6),
        ));

        const quoteStart = domPointToModel(surface, documentModel, quote, 0);
        assertTrue(anchorsEqual(quoteStart, createAnchor([1, 'children', 0], 0)));
        const quoteSecond = domPointToModel(surface, documentModel, quote, 1);
        assertTrue(anchorsEqual(quoteSecond, createAnchor([1, 'children', 1], 0)));
        const quoteEnd = domPointToModel(surface, documentModel, quote, quote.childNodes.length);
        assertTrue(anchorsEqual(quoteEnd, createAnchor([1, 'children', 1], 6)));
    } finally {
        removeSurface(surface);
    }
}


export function testLeafLessDocumentSelectionMappingStaysSafe() {
    const documentModel = parseDocument('---');
    const surface = document.createElement('div');
    surface.setAttribute('contenteditable', 'true');
    surface.append(render(documentModel));
    document.body.append(surface);
    try {
        assertEqual(collectModelLeaves(documentModel).length, 0);
        const point = modelPointToDom(surface, documentModel, createAnchor([0], 0));
        assertEqual(point.node, surface);
        assertEqual(point.offset, 0);
        const anchor = domPointToModel(surface, documentModel, surface, 0);
        assertEqual(anchor.path.join(','), '0');
        assertEqual(anchor.offset, 0);
    } finally {
        removeSurface(surface);
    }
}

export function testPrecollectedLeavesAndBatchSelectionMappingStayEquivalent() {
    const source = '`code` **bold**\n\nplain';
    const documentModel = parseDocument(source);
    const leaves = collectModelLeaves(documentModel);
    const anchors = [
        createAnchor([0], 0),
        createAnchor([0], 2),
        createAnchor([0], 2, 'inside-code'),
        createAnchor([0], 4, 'inside-code'),
        createAnchor([0], 5),
        createAnchor([1], 3),
    ];
    for (const anchor of anchors) {
        assertTrue(
            anchorsEqual(
                normalizeAnchor(documentModel, anchor, leaves),
                normalizeAnchor(documentModel, anchor),
            ),
            `normalizeAnchor parity for ${JSON.stringify(anchor)}`,
        );
    }
    assertTrue(
        anchorsEqual(
            normalizeAnchor(documentModel, createAnchor([0], 1, 'inside-code'), leaves),
            createAnchor([0], 1),
        ),
    );
    const codeDocument = parseDocument('```\nabc\n```');
    assertTrue(
        anchorsEqual(
            normalizeAnchor(codeDocument, createAnchor([0], 1, 'inside-code')),
            createAnchor([0], 1),
        ),
    );
    for (const [first, second] of [
        [anchors[0], anchors[3]],
        [anchors[3], anchors[0]],
        [anchors[1], anchors[5]],
        [anchors[4], anchors[4]],
    ]) {
        assertEqual(
            compareAnchors(documentModel, first, second, leaves),
            compareAnchors(documentModel, first, second),
        );
        const selection = createSelection(first, second);
        const withLeaves = orderedSelection(documentModel, selection, leaves);
        const withoutLeaves = orderedSelection(documentModel, selection);
        assertTrue(anchorsEqual(withLeaves.start, withoutLeaves.start));
        assertTrue(anchorsEqual(withLeaves.end, withoutLeaves.end));
    }

    const {surface} = renderFixture(source);
    try {
        for (const [first, second] of [
            [anchors[0], anchors[3]],
            [anchors[3], anchors[0]],
            [anchors[1], anchors[5]],
            [anchors[5], anchors[1]],
        ]) {
            const selection = createSelection(first, second);
            const ordered = orderedSelection(documentModel, selection);
            const range = selectionToDomRange(surface, documentModel, selection);
            const startPoint = modelPointToDom(surface, documentModel, ordered.start);
            const endPoint = modelPointToDom(surface, documentModel, ordered.end);
            assertEqual(range.startContainer, startPoint.node);
            assertEqual(range.startOffset, startPoint.offset);
            assertEqual(range.endContainer, endPoint.node);
            assertEqual(range.endOffset, endPoint.offset);

            applySelectionToDom(surface, documentModel, selection, window.getSelection());
            const mapped = domSelectionToModel(surface, documentModel, window.getSelection());
            assertTrue(anchorsEqual(mapped.anchor, normalizeAnchor(documentModel, first)));
            assertTrue(anchorsEqual(mapped.focus, normalizeAnchor(documentModel, second)));
        }
    } finally {
        removeSurface(surface);
    }
}
