/**
 * Canonical WYSIWYG controller contract and contenteditable prototype.
 *
 * The controller owns one canonical document model plus an explicit model
 * selection, applies all typing, key, toolbar, clipboard, IME, maxlength, and
 * undo/redo operations as model transactions, and reconciles the deterministic
 * rendered DOM afterwards. Importing this module has no side effects.
 */
import {
    INLINE_COMMAND_TYPES,
    INLINE_COMMANDS,
    INLINE_FORMAT_MARKERS,
    INLINE_TYPE_COMMANDS,
    backtickFenceLength,
    cloneDocument,
    createEmptyParagraph,
    defaultMarkerForNode,
    flattenSameTypeWrappers,
    inlineCodeAtOffset,
    inlineCodeRanges,
    inlineNodeVisibleLength,
    inlineVisibleLength,
    inlineVisibleText,
    isCleanBlock,
    isCleanInline,
    isInlineBlock,
    isInlineWrapperNode,
    makeElement,
    parseDocument,
    parseInlineSource,
    rebuildInlineNode,
    renderDocumentFragment,
    serializeDocument,
    serializeInline,
    serializeInlineWithTargetEnd,
    sourceOffsetToVisibleOffset,
    sliceInline,
    stripGapHorizontalWhitespace,
} from './wysiwygModel.js';
import {
    applySelectionToDom,
    anchorsEqual,
    cloneAnchor,
    collectDomLeaves,
    createAnchor,
    createSelection,
    modelPointToDom,
    domPointToModel,
    domSelectionToModel,
    normalizeAnchor,
    orderedSelection,
    pathKey,
    selectionIsCollapsed,
    collectModelLeaves,
} from './wysiwygSelection.js';

const BLOCK_COMMANDS = new Set([
    'blockquote', 'code-block', 'bullet-list', 'ordered-list', 'heading', 'horizontal-rule',
]);
const MAX_LIST_DEPTH = 3;

const BLOCK_COMMAND_HANDLERS = Object.freeze({
    heading: applyHeadingCommand,
    'bullet-list': (doc, selection) => applyListCommand(doc, selection, false),
    'ordered-list': (doc, selection) => applyListCommand(doc, selection, true),
    blockquote: applyBlockquoteCommand,
    'code-block': applyCodeBlockCommand,
});

export const TOOLBAR_COMMANDS = Object.freeze([
    {name: 'bold', label: 'Bold', text: 'B', title: 'Bold'},
    {name: 'italic', label: 'Italic', text: 'I', title: 'Italic'},
    {name: 'underline', label: 'Underline', text: 'U', title: 'Underline'},
    {name: 'strikethrough', label: 'Strikethrough', text: 'S', title: 'Strikethrough'},
    {name: 'spoiler', label: 'Spoiler', text: '||', title: 'Spoiler'},
    {name: 'inline-code', label: 'Inline code', text: '`', title: 'Inline code'},
    {name: 'code-block', label: 'Code block', text: '</>', title: 'Code block'},
    {name: 'blockquote', label: 'Block quote', text: '❝', title: 'Block quote'},
    {name: 'bullet-list', label: 'Bulleted list', text: '•', title: 'Bulleted list'},
    {name: 'ordered-list', label: 'Numbered list', text: '1.', title: 'Numbered list'},
    {name: 'heading', label: 'Heading', text: 'H', title: 'Heading'},
    {name: 'horizontal-rule', label: 'Horizontal line', text: '―', title: 'Horizontal line'},
]);

/* ------------------------------------------------------------------ */
/* Shared model helpers                                                */
/* ------------------------------------------------------------------ */

function rebuildInlineContainer(node, children) {
    return rebuildInlineNode(node, children, true);
}

function isInlineLeaf(leaf) {
    return leaf !== null && leaf !== undefined && leaf.kind === 'inline';
}

function makeParagraph(inline = [], gapBefore = undefined) {
    const paragraph = createEmptyParagraph();
    paragraph.inline = inline;
    if (gapBefore !== undefined) {
        paragraph.gapBefore = gapBefore;
    }
    return paragraph;
}

function makeListItem(ordered, marker, inline = [], children = [], indent = '', markerSpacing = ' ') {
    return {type: 'listItem', indent, marker, markerSpacing, ordered, inline, children};
}

function makeListBlock(ordered, items, gapBefore = undefined) {
    const block = {type: 'list', ordered, items};
    if (gapBefore !== undefined) {
        block.gapBefore = gapBefore;
    }
    return block;
}

function makeCodeBlock(content, options = {}) {
    const fenceLength = options.fenceLength ?? 3;
    const fence = options.fence ?? '`'.repeat(fenceLength);
    const block = {
        type: 'codeBlock',
        singleLine: options.singleLine ?? false,
        fence,
        fenceLength,
        language: options.language ?? '',
        content,
        contentLineCount: content === '' ? 0 : content.split('\n').length,
        rawOpening: fence,
        rawClosing: fence,
    };
    if (options.gapBefore !== undefined) {
        block.gapBefore = options.gapBefore;
    }
    return block;
}

function isListKind(kind) {
    return kind === 'ordered-list' || kind === 'bullet-list';
}

function leafContentLength(leaf) {
    return leaf?.kind === 'code'
        ? String(leaf.node.content ?? '').length
        : inlineVisibleLength(leaf?.node.inline ?? []);
}

function leafTextSlice(leaf, start, end) {
    return leaf.kind === 'code'
        ? String(leaf.node.content ?? '').slice(start, end)
        : inlineVisibleText(leaf.node.inline ?? []).slice(start, end);
}

function transientStateDefaults() {
    return {
        suppressedInline: [],
        pendingInline: [],
        literalInlineRun: null,
        pendingBlockEscape: null,
        pendingBreak: null,
    };
}

function clearTransientState(state, overrides = {}) {
    return {
        ...state,
        ...transientStateDefaults(),
        ...overrides,
    };
}


function deleteSourcesAlongPath(doc, path) {
    const chain = pathFrameChain(doc, path);
    if (chain === null) {
        return;
    }
    for (const frame of chain.frames) {
        delete frame.block.source;
    }
}

function locateLeaf(doc, path) {
    const chain = pathFrameChain(doc, path);
    if (chain === null) {
        return null;
    }
    const frame = chain.frames[chain.frames.length - 1];
    if (chain.leafItem !== null) {
        return {
            kind: 'inline',
            node: chain.leafItem.item,
            item: chain.leafItem.item,
            list: frame.block,
            itemIndex: chain.leafItem.itemIndex,
            block: frame.block,
            blocks: frame.blocks,
            blockIndex: frame.blockIndex,
            path: [...path],
        };
    }
    const block = frame.block;
    if (block.type === 'codeBlock') {
        return {
            kind: 'code',
            node: block,
            block,
            blocks: frame.blocks,
            blockIndex: frame.blockIndex,
            path: [...path],
        };
    }
    if (isInlineBlock(block)) {
        return {
            kind: 'inline',
            node: block,
            block,
            blocks: frame.blocks,
            blockIndex: frame.blockIndex,
            path: [...path],
        };
    }
    return null;
}

function resolveWritableBlockContainer(doc, path) {
    if (!Array.isArray(path) || path.length === 0) {
        return null;
    }
    let blocks = doc.blocks;
    let prefix = [];
    let rest = [...path];
    while (true) {
        const childrenPosition = rest.indexOf('children');
        if (childrenPosition === -1) {
            return {blocks, prefix, relativePath: rest};
        }
        if (childrenPosition !== 1) {
            return null;
        }
        const blockIndex = rest[0];
        const block = blocks[blockIndex];
        if (block === undefined || block.type !== 'blockquote' || block.contentDoc === undefined) {
            return null;
        }
        blocks = block.contentDoc.blocks;
        prefix = [...prefix, blockIndex, 'children'];
        rest = rest.slice(2);
        if (rest.length === 0) {
            return null;
        }
    }
}

function canonicalizeListItemInline(item, inline) {
    const candidate = makeListItem(
        item.ordered ?? false,
        item.marker ?? (item.ordered ? '1.' : '-'),
        inline,
        [],
        item.indent ?? '',
        item.markerSpacing ?? ' ',
    );
    const raw = serializeSingleBlock({
        type: 'list',
        ordered: candidate.ordered,
        items: [candidate],
    });
    const parsed = parseDocument(raw);
    if (parsed.blocks.length === 1 && parsed.blocks[0].type === 'list'
        && parsed.blocks[0].items?.length === 1) {
        return parsed.blocks[0].items[0].inline ?? [];
    }
    return parseInlineSource(serializeInline(inline));
}

function canonicalizeHeadingLikeInline(block, inline) {
    const candidate = {...block, inline};
    delete candidate.source;
    const raw = serializeSingleBlock(candidate);
    const parsed = parseDocument(raw);
    if (parsed.blocks.length >= 1 && parsed.blocks[0].type === block.type) {
        return parsed.blocks[0].inline ?? [];
    }
    return parseInlineSource(serializeInline(inline));
}

function isWhitespaceOnlyInlineLine(line) {
    const text = inlineVisibleText(line);
    return text !== '' && text.trim() === '';
}

function normalizeWhitespaceOnlyInlineLines(inline) {
    if (!inline.some((node) => node.type === 'break')) {
        return inline;
    }
    const lines = [[]];
    const breaks = [];
    for (const node of inline) {
        if (node.type === 'break') {
            breaks.push(node);
            lines.push([]);
        } else {
            lines[lines.length - 1].push(node);
        }
    }
    const kept = lines
        .map((line, index) => ({index, line}))
        .filter(({line}) => !isWhitespaceOnlyInlineLine(line));
    if (kept.length === lines.length) {
        return inline;
    }
    if (kept.length === 0) {
        return [];
    }
    const result = [];
    for (let index = 0; index < kept.length; index++) {
        if (index > 0) {
            const breakNode = breaks[kept[index - 1].index]
                ?? breaks[kept[index].index - 1];
            if (breakNode !== undefined) {
                result.push(breakNode);
            }
        }
        result.push(...kept[index].line);
    }
    return result;
}

function setLeafInline(doc, path, inline) {
    const leaf = locateLeaf(doc, path);
    if (!isInlineLeaf(leaf)) {
        return false;
    }
    let normalized = trimLeafBoundaryBreaks(Array.isArray(inline) ? [...inline] : []);
    normalized = normalizeWhitespaceOnlyInlineLines(normalized);
    normalized = trimLeafBoundaryBreaks(normalized);
    const visible = inlineVisibleText(normalized);
    if (visible !== '' && visible.trim() === '') {
        normalized = [];
    }
    if (leaf.item !== undefined) {
        leaf.node.inline = canonicalizeListItemInline(leaf.item, normalized);
    } else if (leaf.node.type === 'heading' || leaf.node.type === 'subtext') {
        if (normalized.some((node) => node.type === 'break')) {
            leaf.node.inline = parseInlineSource(serializeInline(normalized));
        } else {
            leaf.node.inline = canonicalizeHeadingLikeInline(leaf.node, normalized);
        }
    } else {
        leaf.node.inline = parseInlineSource(serializeInline(normalized));
    }
    deleteSourcesAlongPath(doc, path);
    return true;
}

function canonicalizeDirtyInlineLeaves(doc) {
    const visitBlocks = (blocks, prefix) => {
        for (let index = 0; index < blocks.length; index++) {
            const block = blocks[index];
            if (isCleanBlock(block)) {
                continue;
            }
            const path = [...prefix, index];
            if (block.type === 'heading' || block.type === 'subtext') {
                const trimmed = trimBlockBoundaryBreaks(block.inline ?? []);
                if (trimmed.some((node) => node.type === 'break')) {
                    const lines = splitInlineIntoLines(trimmed);
                    if (lines.length > 1) {
                        const first = {...block, inline: lines[0]};
                        delete first.source;
                        const additions = [];
                        for (let lineIndex = 1; lineIndex < lines.length; lineIndex++) {
                            const paragraph = makeParagraph(lines[lineIndex], '\n\n');
                            additions.push(paragraph);
                        }
                        deleteSourcesAlongPath(doc, path);
                        blocks.splice(index, 1, first, ...additions);
                        setLeafInline(doc, [...prefix, index], first.inline ?? []);
                        for (let addition = 0; addition < additions.length; addition++) {
                            setLeafInline(
                                doc,
                                [...prefix, index + 1 + addition],
                                additions[addition].inline ?? [],
                            );
                        }
                        index += additions.length;
                        continue;
                    }
                }
                setLeafInline(doc, path, trimmed);
            } else if (block.type === 'paragraph') {
                const inline = trimLeafBoundaryBreaks(
                    normalizeWhitespaceOnlyInlineLines(block.inline ?? []),
                );
                const segments = decomposeInlineBreakRuns(inline);
                if (segments.length > 1) {
                    const originalGap = block.gapBefore;
                    const replacement = segments.map((segment, segmentIndex) => {
                        const paragraph = makeParagraph(segment.inline);
                        if (segmentIndex === 0) {
                            if (originalGap !== undefined) {
                                paragraph.gapBefore = originalGap;
                            }
                        } else {
                            paragraph.gapBefore = segment.gapBefore ?? '\n\n';
                        }
                        return paragraph;
                    });
                    deleteSourcesAlongPath(doc, path);
                    blocks.splice(index, 1, ...replacement);
                    for (let offset = 0; offset < replacement.length; offset++) {
                        setLeafInline(
                            doc,
                            [...prefix, index + offset],
                            replacement[offset].inline ?? [],
                        );
                    }
                    index += replacement.length - 1;
                    continue;
                }
                setLeafInline(doc, path, inline);
            } else if (block.type === 'list') {
                visitList(block, path);
            } else if (block.type === 'blockquote' && block.contentDoc !== undefined) {
                visitBlocks(block.contentDoc.blocks ?? [], [...path, 'children']);
            }
        }
    };
    const visitList = (list, path) => {
        const items = list.items ?? [];
        for (let index = 0; index < items.length; index++) {
            const item = items[index];
            const itemPath = [...path, 'items', index];
            setLeafInline(doc, itemPath, item.inline ?? []);
            const children = item.children ?? [];
            for (let childIndex = 0; childIndex < children.length; childIndex++) {
                if (!isCleanBlock(children[childIndex])) {
                    visitList(children[childIndex], [...itemPath, 'lists', childIndex]);
                }
            }
        }
    };
    visitBlocks(doc.blocks ?? [], []);
}

function canonicalizeDocumentWhitespaceSuffix(doc) {
    if (typeof doc.suffix === 'string' && doc.suffix !== '') {
        doc.suffix = doc.suffix.replace(/[^\S\r\n]+/g, '');
    }
    for (const block of doc.blocks ?? []) {
        if (block?.type === 'blockquote' && block.contentDoc !== undefined
            && !isCleanBlock(block)) {
            canonicalizeDocumentWhitespaceSuffix(block.contentDoc);
        }
    }
}

function canonicalizeTrailingMultilineQuoteSuffix(doc) {
    if (typeof doc.suffix === 'string' && doc.suffix !== '') {
        return;
    }
    const blocks = doc.blocks ?? [];
    const last = blocks[blocks.length - 1];
    if (last?.type === 'blockquote' && last.kind === 'multiline'
        && last.contentDoc !== undefined
        && typeof last.contentDoc.suffix === 'string'
        && last.contentDoc.suffix.endsWith('\n')) {
        doc.suffix = '\n';
    }
}

function canonicalizeEmptyDocumentBoundaries(doc) {
    const blocks = doc.blocks ?? [];
    if (blocks.length === 0) {
        return;
    }
    if (!blocks.every((block) => (
        block?.type === 'paragraph' && inlineVisibleLength(block.inline ?? []) === 0
    ))) {
        return;
    }
    const prefix = typeof doc.prefix === 'string' ? doc.prefix : '';
    const suffix = typeof doc.suffix === 'string' ? doc.suffix : '';
    if (!/[\r\n]/.test(prefix) && !/[\r\n]/.test(suffix)) {
        return;
    }
    doc.prefix = '';
    doc.suffix = '\n';
    for (let index = 1; index < blocks.length; index++) {
        blocks[index].gapBefore = '\n\n';
    }
}

function setCodeContent(doc, path, content) {
    const leaf = locateLeaf(doc, path);
    if (leaf === null || leaf.kind !== 'code') {
        return false;
    }
    leaf.node.content = content;
    if (content === '') {
        leaf.node.contentLineCount = 0;
    } else {
        leaf.node.contentLineCount = content.split('\n').length;
    }
    delete leaf.node.source;
    return true;
}

function serializeSingleBlock(block) {
    return serializeDocument({
        type: 'document',
        blocks: [block],
        prefix: '',
        suffix: '',
    });
}

function cloneSelection(selection) {
    return {
        anchor: cloneAnchor(selection.anchor),
        focus: cloneAnchor(selection.focus),
    };
}

function cloneSelectionOrNull(selection) {
    return selection === null || selection === undefined ? null : cloneSelection(selection);
}

function defaultSelection(doc) {
    const leaves = collectModelLeaves(doc);
    if (leaves.length === 0) {
        return createSelection(createAnchor([0], 0), createAnchor([0], 0));
    }
    return createSelection(createAnchor(leaves[0].path, 0), createAnchor(leaves[0].path, 0));
}

function normalizeSelection(doc, selection) {
    const anchor = normalizeAnchor(doc, selection.anchor);
    const focus = normalizeAnchor(doc, selection.focus);
    return createSelection(anchor, focus);
}

function maxLengthAllows(previousRaw, nextRaw, maxLength) {
    if (maxLength === null || maxLength === undefined) {
        return true;
    }
    if (nextRaw.length <= maxLength) {
        return true;
    }
    return nextRaw.length < previousRaw.length;
}

function cloneLiteralInlineRun(run, selection = undefined) {
    if (run === null || run === undefined) {
        return null;
    }
    return {
        baseDocument: cloneDocument(run.baseDocument),
        baseSelection: cloneSelectionOrNull(run.baseSelection),
        suppressedInline: [...(run.suppressedInline ?? [])],
        text: String(run.text ?? ''),
        visible: run.visible !== false,
        selection: cloneSelectionOrNull(selection === undefined ? run.selection : selection),
    };
}

function snapshotOf(state) {
    return {
        document: cloneDocument(state.document),
        selection: cloneSelection(state.selection),
        suppressedInline: [...(state.suppressedInline ?? [])],
        pendingInline: [...(state.pendingInline ?? [])],
        literalInlineRun: cloneLiteralInlineRun(state.literalInlineRun),
        pendingBlockEscape: state.pendingBlockEscape === null || state.pendingBlockEscape === undefined
            ? null
            : {selection: cloneSelection(state.pendingBlockEscape.selection)},
    };
}

function commitState(state, nextDocument, nextSelection, extras = {}) {
    normalizeMultilineQuoteBlocks(nextDocument.blocks ?? []);
    ensureEditableLeaf(nextDocument);
    canonicalizeDocumentWhitespaceSuffix(nextDocument);
    canonicalizeTrailingMultilineQuoteSuffix(nextDocument);
    canonicalizeDirtyInlineLeaves(nextDocument);
    canonicalizeEmptyDocumentBoundaries(nextDocument);
    const previousRaw = serializeDocument(state.document);
    const nextRaw = serializeDocument(nextDocument);
    if (!maxLengthAllows(previousRaw, nextRaw, state.maxLength)) {
        return state;
    }
    if (nextRaw === previousRaw && nextSelection === undefined) {
        return state;
    }
    const undoStack = [...(state.undoStack ?? [])];
    if (nextRaw !== previousRaw) {
        undoStack.push(snapshotOf(state));
        if (undoStack.length > 200) {
            undoStack.shift();
        }
    }
    const normalizedSelection = normalizeSelection(nextDocument, nextSelection ?? state.selection);
    return {
        ...state,
        document: nextDocument,
        selection: normalizedSelection,
        undoStack,
        redoStack: nextRaw !== previousRaw ? [] : [...(state.redoStack ?? [])],
        suppressedInline: extras.suppressedInline ?? [],
        pendingInline: extras.pendingInline ?? [],
        literalInlineRun: cloneLiteralInlineRun(
            extras.literalInlineRun ?? null,
            normalizedSelection,
        ),
        pendingBlockEscape: extras.pendingBlockEscape ?? null,
        pendingBreak: extras.pendingBreak ?? null,
    };
}

function ensureEditableLeaf(documentModel) {
    if (collectModelLeaves(documentModel).length > 0) {
        return;
    }
    const lastBlock = documentModel.blocks[documentModel.blocks.length - 1];
    if (lastBlock?.type === 'blockquote' && lastBlock.contentDoc?.blocks !== undefined) {
        ensureEditableLeaf(lastBlock.contentDoc);
        if (collectModelLeaves(lastBlock.contentDoc).length > 0) {
            return;
        }
    }
    const paragraph = makeParagraph([], '\n\n');
    documentModel.blocks.push(paragraph);
}

export function createEditorState(source = '', options = {}) {
    const documentModel = parseDocument(source);
    ensureEditableLeaf(documentModel);
    const selection = options.selection === undefined
        ? defaultSelection(documentModel)
        : normalizeSelection(documentModel, options.selection);
    return {
        document: documentModel,
        selection,
        undoStack: [],
        redoStack: [],
        ...transientStateDefaults(),
        maxLength: options.maxLength ?? null,
    };
}

export function updateSelection(state, anchor, focus = anchor) {
    const nextSelection = normalizeSelection(state.document, createSelection(anchor, focus));
    const changed = !anchorsEqual(state.selection.anchor, nextSelection.anchor)
        || !anchorsEqual(state.selection.focus, nextSelection.focus);
    if (!changed) {
        return state;
    }
    return clearTransientState(state, {selection: nextSelection});
}

function restoreHistorySnapshot(state, snapshot, undoStack, redoStack) {
    return {
        ...state,
        document: snapshot.document,
        selection: normalizeSelection(snapshot.document, snapshot.selection),
        undoStack,
        redoStack,
        suppressedInline: [...snapshot.suppressedInline],
        pendingInline: [...snapshot.pendingInline],
        literalInlineRun: cloneLiteralInlineRun(snapshot.literalInlineRun),
        pendingBlockEscape: snapshot.pendingBlockEscape,
        pendingBreak: null,
    };
}

export function undo(state) {
    const undoStack = state.undoStack ?? [];
    if (undoStack.length === 0) {
        return state;
    }
    return restoreHistorySnapshot(
        state,
        undoStack[undoStack.length - 1],
        undoStack.slice(0, -1),
        [...(state.redoStack ?? []), snapshotOf(state)],
    );
}

export function redo(state) {
    const redoStack = state.redoStack ?? [];
    if (redoStack.length === 0) {
        return state;
    }
    return restoreHistorySnapshot(
        state,
        redoStack[redoStack.length - 1],
        [...(state.undoStack ?? []), snapshotOf(state)],
        redoStack.slice(0, -1),
    );
}

/* ------------------------------------------------------------------ */
/* Inline editing                                                      */
/* ------------------------------------------------------------------ */

function flattenSameTypeInlineChildren(children, type) {
    const flattened = flattenSameTypeWrappers(children, type);
    const changed = flattened.length !== (children ?? []).length
        || flattened.some((child, index) => child !== (children ?? [])[index]);
    return {children: flattened, changed};
}

function mergeAdjacentInline(nodes) {
    const result = [];
    const append = (normalized) => {
        const previous = result[result.length - 1];
        if (previous !== undefined && previous.type === 'code' && normalized.type === 'code') {
            result[result.length - 1] = {
                type: 'code',
                text: String(previous.text ?? '') + String(normalized.text ?? ''),
            };
            return;
        }
        if (previous !== undefined && isInlineWrapperNode(previous) && isInlineWrapperNode(normalized)
            && previous.type === normalized.type
            && (previous.type === 'emphasis'
                || defaultMarkerForNode(previous) === defaultMarkerForNode(normalized))) {
            const marker = defaultMarkerForNode(previous) || defaultMarkerForNode(normalized);
            let children = mergeAdjacentInline([
                ...(previous.children ?? []),
                ...(normalized.children ?? []),
            ]);
            const flattened = flattenSameTypeInlineChildren(children, previous.type);
            if (flattened.changed) {
                children = mergeAdjacentInline(flattened.children);
            }
            result[result.length - 1] = {
                type: previous.type,
                marker,
                children,
            };
            return;
        }
        result.push(normalized);
    };
    for (const node of nodes ?? []) {
        if (node === null || node === undefined) {
            continue;
        }
        if (node.type === 'code' && node.text === '') {
            continue;
        }
        if (isInlineWrapperNode(node) && Array.isArray(node.children)) {
            let children = mergeAdjacentInline(node.children);
            let childrenChanged = children.length !== node.children.length
                || children.some((child, index) => child !== node.children[index]);
            const flattened = flattenSameTypeInlineChildren(children, node.type);
            if (flattened.changed) {
                children = mergeAdjacentInline(flattened.children);
                childrenChanged = true;
            }
            const normalized = {...node, children};
            if (childrenChanged) {
                delete normalized.source;
            }
            if (children.length === 0) {
                continue;
            }
            append(normalized);
            continue;
        }
        append(node);
    }
    return result;
}

function parseInsertedInline(candidate, original, start, end, text) {
    const parsed = parseInlineSource(serializeInline(candidate));
    if (insertionPreservedVisibleText(
        inlineVisibleText(parsed),
        inlineVisibleText(original),
        start,
        end,
        text,
    )) {
        return parsed;
    }
    return parseInlineSource(serializeInline(dirtyInlineNodes(candidate)));
}

function createInlineRangeContext(start, end, options = {}) {
    const collapsed = start === end;
    const includeTrailingBoundary = options.includeTrailingBoundary === true;
    const includeCodeBoundary = options.includeCodeBoundary === true;
    const context = {
        start, end, collapsed, includeTrailingBoundary, includeCodeBoundary,
        atTrailingBoundary(nodeStart, nodeEnd) {
            return collapsed && nodeStart < start && start === nodeEnd;
        },
        coversNode(nodeStart, nodeEnd, {strict = false} = {}) {
            if (nodeEnd <= nodeStart) return false;
            if (collapsed) return nodeStart < start && start < nodeEnd;
            const covers = start >= nodeStart && end <= nodeEnd && end > start;
            return strict ? covers && (start > nodeStart || end < nodeEnd) : covers;
        },
        coversNodeWithBoundary(nodeStart, nodeEnd) {
            return context.coversNode(nodeStart, nodeEnd)
                || (includeTrailingBoundary && context.atTrailingBoundary(nodeStart, nodeEnd));
        },
        coversSpecialNode(node, nodeStart, nodeEnd) {
            if (context.coversNodeWithBoundary(nodeStart, nodeEnd)) return true;
            if (!includeCodeBoundary || !collapsed || nodeStart === nodeEnd) return false;
            if (node.type === 'code'
                || (Array.isArray(node.children)
                    && (isInlineWrapperNode(node) || node.type === 'link'))) {
                return context.atTrailingBoundary(nodeStart, nodeEnd)
                    || (nodeStart === start && start < nodeEnd);
            }
            return false;
        },
        relative(offset) {
            return createInlineRangeContext(start - offset, end - offset, {
                includeTrailingBoundary, includeCodeBoundary,
            });
        },
    };
    return context;
}

function parseSerializedInsertion(combined, contentNode) {
    const {text, targetEnd} = serializeInlineWithTargetEnd(combined, contentNode);
    const sourceOffsetEnd = targetEnd ?? nodeEndSourceOffset(combined, contentNode);
    const parsed = parseInlineSource(text);
    return {parsed, caretOffset: sourceOffsetToVisibleOffset(parsed, sourceOffsetEnd)};
}

function inlineNodeEntries(nodes, base = 0) {
    const entries = [];
    let position = base;
    for (let index = 0; index < (nodes ?? []).length; index++) {
        const node = nodes[index];
        const length = inlineNodeVisibleLength(node);
        entries.push({index, node, nodeStart: position, nodeEnd: position + length, length});
        position += length;
    }
    return entries;
}

function activeWrappersAtSelection(nodes, range, options = {}) {
    const wrappers = [];
    const {start, end, collapsed} = range;
    const totalLength = inlineVisibleLength(nodes);
    const includeLeafEndBoundary = options.includeLeafEndBoundary === true
        && collapsed && start === totalLength;
    const insideCodeAffinity = options.insideCodeAffinity === true && collapsed;
    const walk = (list, base) => {
        for (const {node, nodeStart, nodeEnd, length} of inlineNodeEntries(list, base)) {
            if (length <= 0) continue;
            const atBoundary = (includeLeafEndBoundary
                    && nodeEnd === totalLength && nodeStart < nodeEnd)
                || (range.includeTrailingBoundary
                    && range.atTrailingBoundary(nodeStart, nodeEnd));
            const coversAtBoundary = atBoundary && (node.type !== 'code' || insideCodeAffinity);
            const codeBoundaryCovers = insideCodeAffinity && node.type === 'code'
                && nodeStart < nodeEnd && (nodeStart === start || nodeEnd === start);
            const covers = range.coversNode(nodeStart, nodeEnd)
                || coversAtBoundary || codeBoundaryCovers;
            if (node.type === 'code') {
                if (covers) wrappers.push({type: 'code', marker: '`'});
                continue;
            }
            if (node.type === 'link') {
                if (start <= nodeEnd && end >= nodeStart) walk(node.children ?? [], nodeStart);
                continue;
            }
            if (!isInlineWrapperNode(node)) continue;
            if (covers) wrappers.push({type: node.type, marker: defaultMarkerForNode(node)});
            if (start <= nodeEnd && end >= nodeStart) walk(node.children, nodeStart);
        }
    };
    walk(nodes, 0);
    return wrappers;
}

function nodeSourceLength(node) {
    if (isCleanInline(node)) return node.source.length;
    if (isInlineWrapperNode(node)) {
        const marker = defaultMarkerForNode(node);
        return marker.length * 2
            + (node.children ?? []).reduce((sum, child) => sum + nodeSourceLength(child), 0);
    }
    return serializeInline([node]).length;
}

function nodeEndSourceOffset(nodes, target) {
    let cursor = 0;
    let found = null;
    const visit = (list) => {
        for (const node of list ?? []) {
            if (found !== null) return;
            if (node === target) {
                found = cursor + nodeSourceLength(node);
                return;
            }
            if (isInlineWrapperNode(node)) {
                const markerLength = defaultMarkerForNode(node).length;
                cursor += markerLength;
                visit(node.children);
                if (found !== null) return;
                cursor += markerLength;
            } else {
                cursor += nodeSourceLength(node);
            }
        }
    };
    visit(nodes);
    return found ?? cursor;
}

function wrapInlineNodesWithStack(nodes, wrappers) {
    let wrapped = nodes;
    for (let index = wrappers.length - 1; index >= 0; index--) {
        const wrapper = wrappers[index];
        wrapped = [{type: wrapper.type, marker: wrapper.marker, children: wrapped}];
    }
    return wrapped;
}

function findDirectInlineNode(nodes, range, predicate) {
    const {start, collapsed} = range;
    const entries = inlineNodeEntries(nodes);
    if (range.includeCodeBoundary && collapsed) {
        for (const entry of entries) {
            const {node, nodeStart, nodeEnd} = entry;
            const boundary = nodeStart < nodeEnd
                && ((node.type === 'code'
                        && ((nodeStart < start && start === nodeEnd)
                            || (nodeStart === start && start < nodeEnd)))
                    || (node.type === 'link' && nodeStart === start && start < nodeEnd));
            if (boundary && predicate(node)) return entry;
        }
    }
    for (const entry of entries) {
        const {node, nodeStart, nodeEnd} = entry;
        const covers = range.coversNode(nodeStart, nodeEnd)
            || ((node.type === 'link' || range.includeTrailingBoundary)
                && range.atTrailingBoundary(nodeStart, nodeEnd));
        if (covers && predicate(node)) return entry;
    }
    return null;
}

function containsSpecialInlineTarget(nodes, range, allowLinkDirect = true) {
    for (const {node, nodeStart, nodeEnd} of inlineNodeEntries(nodes)) {
        if (!range.coversSpecialNode(node, nodeStart, nodeEnd)) continue;
        if (node.type === 'code') return true;
        if (node.type === 'link' && allowLinkDirect && !range.includeCodeBoundary) return true;
        if (Array.isArray(node.children)
            && containsSpecialInlineTarget(
                node.children,
                range.relative(nodeStart),
                allowLinkDirect && node.type !== 'link',
            )) {
            return true;
        }
    }
    return false;
}

function insertInlineTextIntoContainer(inline, entry, start, end, text, options, replace) {
    const inner = insertInlineTextIntoLeaf(
        entry.node.children ?? [], start - entry.nodeStart, end - entry.nodeStart, text, options,
    );
    return {
        updated: replace(inline, entry, inner.inline),
        caretOffset: entry.nodeStart + inner.caretOffset,
        insideCode: inner.insideCode === true,
    };
}

function parseWrappedInlineInsertion(
    inline, start, end, contentNode, wrappers, protectedNeighbors, dirtyAll = false,
) {
    const slice = sliceInline(dirtyAll ? dirtyInlineNodes(inline) : inline, start, end);
    const before = protectedNeighbors && !dirtyAll ? dirtyInlineEnd(slice.before) : slice.before;
    const after = protectedNeighbors && !dirtyAll ? dirtyInlineStart(slice.after) : slice.after;
    const combined = mergeAdjacentInline([
        ...before, ...wrapInlineNodesWithStack([contentNode], wrappers), ...after,
    ]);
    return parseSerializedInsertion(combined, contentNode);
}

function insertInlineTextIntoLeaf(inline, start, end, text, options = {}) {
    const range = createInlineRangeContext(start, end, {
        includeTrailingBoundary: options.includeTrailingBoundary === true,
        includeCodeBoundary: options.includeCodeBoundary === true,
    });
    const suppressed = options.suppressedInline ?? [];
    const pending = options.pendingInline ?? [];
    const literalText = options.literalText === true;
    const direct = findDirectInlineNode(
        inline, range, (node) => node.type === 'link' || node.type === 'code',
    );
    if (direct !== null) {
        if (direct.node.type === 'link') {
            const suppressedInterior = suppressed.includes('link')
                && (range.collapsed
                    ? range.coversNode(direct.nodeStart, direct.nodeEnd)
                        || (range.includeCodeBoundary && containsSpecialInlineTarget(
                            direct.node.children ?? [], range.relative(direct.nodeStart),
                        ))
                    : range.coversNode(direct.nodeStart, direct.nodeEnd, {strict: true}));
            if (!suppressed.includes('link') || suppressedInterior) {
                const inserted = insertInlineTextIntoContainer(
                    inline, direct, start, end, text, options,
                    (list, target, children) => dirtyInlineNodePair(
                        list, target.index, {type: 'link', url: target.node.url, children},
                    ),
                );
                return {
                    inline: parseInsertedInline(inserted.updated, inline, start, end, text),
                    caretOffset: inserted.caretOffset,
                    insideCode: inserted.insideCode,
                };
            }
        } else if (!suppressed.includes('inline-code')) {
            const relativeStart = start - direct.nodeStart;
            const relativeEnd = end - direct.nodeStart;
            const nextText = direct.node.text.slice(0, relativeStart)
                + text + direct.node.text.slice(relativeEnd);
            const updated = dirtyInlineNodePair(
                inline, direct.index, {type: 'code', text: nextText},
            );
            return {
                inline: parseInsertedInline(updated, inline, start, end, text),
                caretOffset: direct.nodeStart + relativeStart + text.length,
                insideCode: true,
            };
        }
    }
    let wrapperTarget = null;
    for (const {index, node, nodeStart, nodeEnd} of inlineNodeEntries(inline)) {
        if (!isInlineWrapperNode(node)) continue;
        const covers = range.coversNodeWithBoundary(nodeStart, nodeEnd);
        const boundaryTarget = range.includeCodeBoundary && range.collapsed
            && (range.start === nodeStart || range.start === nodeEnd);
        if (!covers && !boundaryTarget) continue;
        if (!containsSpecialInlineTarget(node.children ?? [], range.relative(nodeStart))) continue;
        wrapperTarget = {index, node, nodeStart};
        break;
    }
    if (wrapperTarget !== null) {
        const inserted = insertInlineTextIntoContainer(
            inline, wrapperTarget, start, end, text, options,
            (list, target, children) => {
                const updated = [...list];
                const replacement = {...target.node, children};
                delete replacement.source;
                updated[target.index] = replacement;
                return updated;
            },
        );
        return {
            inline: parseInlineSource(serializeInline(inserted.updated)),
            caretOffset: inserted.caretOffset,
            insideCode: inserted.insideCode,
        };
    }
    const active = activeWrappersAtSelection(inline, range)
        .filter((wrapper) => wrapper.type !== 'code'
            && !suppressed.includes(INLINE_TYPE_COMMANDS[wrapper.type]));
    const pendingWrappers = pending
        .filter((command) => command !== 'inline-code'
            && INLINE_COMMAND_TYPES[command] !== undefined)
        .map((command) => ({
            type: INLINE_COMMAND_TYPES[command],
            marker: INLINE_FORMAT_MARKERS[command],
        }));
    const rawNode = literalText ? {type: 'text', text} : {type: 'text', text, source: text};
    const contentNode = pending.includes('inline-code') ? {type: 'code', text} : rawNode;
    const wrappers = [...active, ...pendingWrappers];
    const protectedNeighbors = options.protectNeighbors === true;
    const parsedResult = parseWrappedInlineInsertion(
        inline, start, end, contentNode, wrappers, protectedNeighbors,
    );
    if (!protectedNeighbors || insertionPreservedVisibleText(
        inlineVisibleText(parsedResult.parsed), inlineVisibleText(inline),
        start, end, text,
    )) {
        return {inline: parsedResult.parsed, caretOffset: parsedResult.caretOffset};
    }
    const safeContentNode = pending.includes('inline-code')
        ? {type: 'code', text}
        : {type: 'text', text};
    const safeResult = parseWrappedInlineInsertion(
        inline, start, end, safeContentNode, wrappers, protectedNeighbors, true,
    );
    return {inline: safeResult.parsed, caretOffset: safeResult.caretOffset};
}

function insertInlineTextResult(state, leaf, targetInline, start, end, text, options = {}) {
    const inserted = insertInlineTextIntoLeaf(
        targetInline,
        start,
        end,
        text,
        {
            suppressedInline: state.suppressedInline ?? [],
            pendingInline: state.pendingInline ?? [],
            protectNeighbors: isCleanBlock(leaf.block),
            includeCodeBoundary: options.includeCodeBoundary === true,
            literalText: options.literalText === true,
        },
    );
    return {
        inline: inserted.inline,
        caretOffset: inserted.caretOffset,
        insideCode: inserted.insideCode === true,
    };
}

function insertFlatInlineText(state, doc, leaf, start, end, text, options = {}) {
    const inserted = insertInlineTextResult(
        state,
        leaf,
        leaf.node.inline ?? [],
        start,
        end,
        text,
        options,
    );
    setLeafInline(doc, leaf.path, inserted.inline);
    const affinity = inserted.insideCode === true
        ? inlineCodeBoundaryAffinity(inserted.inline, inserted.caretOffset)
        : null;
    return {
        inserted,
        selection: selectionAtLeaf(leaf.path, inserted.caretOffset, affinity),
    };
}

function replaceInlineRangeWithNodes(inline, start, end, newNodes, options = {}) {
    const slice = sliceInline(inline, start, end);
    const before = options.protectBefore === false
        ? slice.before
        : dirtyInlineEnd(slice.before);
    const after = options.protectAfter === false
        ? slice.after
        : dirtyInlineStart(slice.after);
    return {
        inline: mergeAdjacentInline([...before, ...newNodes, ...after]),
        caretOffset: start + inlineVisibleLength(newNodes),
    };
}

function insertInlineNodesPreservingContainers(nodes, start, end, newNodes) {
    const range = createInlineRangeContext(start, end);
    for (const {index, node, nodeStart, nodeEnd, length} of inlineNodeEntries(nodes)) {
        if (length <= 0 || (node.type !== 'link' && !isInlineWrapperNode(node))) {
            continue;
        }
        if (!range.coversNode(nodeStart, nodeEnd, {strict: true})) {
            continue;
        }
        const inner = insertInlineNodesPreservingContainers(
            node.children ?? [],
            start - nodeStart,
            end - nodeStart,
            newNodes,
        );
        const replacement = rebuildInlineContainer(node, inner.inline);
        const updated = dirtyInlineNodePair(nodes, index, replacement);
        const parsed = parseInlineSource(serializeInline(updated));
        return {
            inline: parsed,
            caretOffset: nodeStart + inner.caretOffset,
            insideCode: inner.insideCode === true,
        };
    }
    const replaced = replaceInlineRangeWithNodes(nodes, start, end, newNodes);
    return {
        inline: replaced.inline,
        caretOffset: replaced.caretOffset,
        insideCode: false,
    };
}

function trimInlineBoundaryBreaks(nodes, preserveLeadingHard) {
    let start = 0;
    let end = nodes.length;
    while (start < end && nodes[start]?.type === 'break') {
        if (preserveLeadingHard && nodes[start].kind === 'hard') {
            break;
        }
        start++;
    }
    while (end > start && nodes[end - 1]?.type === 'break') {
        end--;
    }
    if (start === 0 && end === nodes.length) {
        return nodes;
    }
    return nodes.slice(start, end);
}

function trimBlockBoundaryBreaks(nodes) {
    return trimInlineBoundaryBreaks(nodes, false);
}

function trimLeafBoundaryBreaks(nodes) {
    return trimInlineBoundaryBreaks(nodes, true);
}

function dirtyBoundaryTextNode(node) {
    if (node !== null && typeof node === 'object'
        && node.type === 'text' && typeof node.source === 'string') {
        return {type: 'text', text: node.text};
    }
    return node;
}

function dirtyInlineEdgeNodes(nodes, side) {
    if (!Array.isArray(nodes) || nodes.length === 0) {
        return nodes ?? [];
    }
    const copy = [...nodes];
    const step = side === 'start' ? 1 : -1;
    let index = side === 'start' ? 0 : copy.length - 1;
    let sawText = false;
    while (index >= 0 && index < copy.length && copy[index]?.type === 'text') {
        if (typeof copy[index].source === 'string' && copy[index].source !== copy[index].text) {
            break;
        }
        copy[index] = dirtyBoundaryTextNode(copy[index]);
        sawText = true;
        index += step;
    }
    if (!sawText && index >= 0 && index < copy.length) {
        copy[index] = dirtyInlineEdgeNode(copy[index], side);
    }
    return copy;
}

function dirtyInlineEdgeNode(node, side) {
    if (node === null || typeof node !== 'object') {
        return node;
    }
    if (node.type === 'text') {
        return dirtyBoundaryTextNode(node);
    }
    if ((isInlineWrapperNode(node) || node.type === 'link')
        && Array.isArray(node.children) && node.children.length > 0) {
        const copy = {
            ...node,
            children: dirtyInlineEdgeNodes(node.children, side),
        };
        delete copy.source;
        return copy;
    }
    return node;
}

function dirtyInlineStart(nodes) {
    return dirtyInlineEdgeNodes(nodes, 'start');
}

function dirtyInlineEnd(nodes) {
    return dirtyInlineEdgeNodes(nodes, 'end');
}

function dirtyInlineNode(node) {
    if (node === null || typeof node !== 'object') {
        return node;
    }
    if (node.type === 'text') {
        return typeof node.source === 'string' ? {type: 'text', text: node.text} : node;
    }
    if (node.type === 'break') {
        return {...node};
    }
    if (node.type === 'code') {
        return typeof node.source === 'string' ? {type: 'code', text: node.text} : node;
    }
    if (node.type === 'link' || isInlineWrapperNode(node)) {
        return rebuildInlineNode(node, dirtyInlineNodes(node.children ?? []));
    }
    return node;
}

function dirtyInlineNodes(nodes) {
    return (nodes ?? []).map(dirtyInlineNode);
}

function dirtyInlineNodePair(nodes, index, replacement) {
    const updated = [...(nodes ?? [])];
    if (index > 0) {
        updated[index - 1] = dirtyInlineNode(updated[index - 1]);
    }
    updated[index] = replacement;
    if (index + 1 < updated.length) {
        updated[index + 1] = dirtyInlineNode(updated[index + 1]);
    }
    return updated;
}

function isSubsequence(candidate, source) {
    let cursor = 0;
    for (const character of source) {
        if (candidate[cursor] === character) {
            cursor++;
        }
    }
    return cursor === candidate.length;
}

function insertionPreservedVisibleText(candidate, original, start, end, inserted) {
    const prefix = original.slice(0, start);
    const suffix = original.slice(end);
    if (!candidate.startsWith(prefix) || !candidate.endsWith(suffix)
        || candidate.length < prefix.length + suffix.length) {
        return false;
    }
    const middle = candidate.slice(prefix.length, candidate.length - suffix.length);
    return isSubsequence(middle, inserted);
}

function mergeInlineAcrossBoundary(first, second) {
    return mergeAdjacentInline([
        ...dirtyInlineEnd(first ?? []),
        ...dirtyInlineStart(second ?? []),
    ]);
}

function decomposeInlineBreakRuns(inline) {
    const records = [];
    let current = [];
    let currentStart = 0;
    let nextGap = null;
    let cursor = 0;
    let index = 0;
    const pushCurrent = (endOffset) => {
        records.push({
            inline: trimLeafBoundaryBreaks(current),
            gapBefore: nextGap,
            start: currentStart,
            end: endOffset,
        });
        nextGap = null;
    };
    while (index < inline.length) {
        const node = inline[index];
        if (node?.type === 'break') {
            const runStartIndex = index;
            let run = 0;
            while (index < inline.length && inline[index]?.type === 'break') {
                run++;
                index++;
            }
            if (run === 1) {
                current.push(node);
                cursor += 1;
                continue;
            }
            const runNodes = inline.slice(runStartIndex, index);
            if (cursor === 0 && current.length === 0
                && runNodes.every((entry) => entry.kind === 'hard')
                && inline.slice(index).some((entry) => entry?.type !== 'break')) {
                current.push(...runNodes);
                cursor += run;
                continue;
            }
            const runStart = cursor;
            cursor += run;
            pushCurrent(runStart);
            const emptyCount = Math.max(0, Math.floor(run / 2) - 1);
            for (let emptyIndex = 0; emptyIndex < emptyCount; emptyIndex++) {
                records.push({
                    inline: [],
                    gapBefore: '\n\n',
                    start: runStart,
                    end: runStart,
                });
            }
            nextGap = run % 2 === 0 ? '\n\n' : '\n\n\n';
            current = [];
            currentStart = cursor;
            continue;
        }
        current.push(node);
        cursor += inlineNodeVisibleLength(node);
        index++;
    }
    pushCurrent(cursor);
    return records;
}

function segmentIndexForCaret(segments, caretOffset) {
    let index = segments.findIndex((segment) => (
        caretOffset >= segment.start && caretOffset <= segment.end
    ));
    if (index === -1) {
        index = segments.findIndex((segment) => segment.start >= caretOffset);
    }
    if (index === -1) {
        index = segments.length - 1;
    }
    const segment = segments[Math.max(0, index)];
    return {
        index: Math.max(0, index),
        offset: Math.max(0, Math.min(
            caretOffset - segment.start,
            inlineVisibleLength(segment.inline),
        )),
    };
}

function replaceInlineLeafWithSegments(doc, path, segments) {
    const leaf = locateLeaf(doc, path);
    if (!isInlineLeaf(leaf) || leaf.item !== undefined) {
        return null;
    }
    const block = leaf.block;
    const originalGap = block.gapBefore;
    const basePath = path.slice(0, -1);
    const blockIndex = leaf.blockIndex;
    const blocks = leaf.blocks;
    const replacement = segments.map((segment, index) => {
        const paragraph = makeParagraph(segment.inline);
        if (index === 0) {
            if (originalGap !== undefined) {
                paragraph.gapBefore = originalGap;
            }
        } else {
            paragraph.gapBefore = segment.gapBefore ?? '\n\n';
        }
        return paragraph;
    });
    deleteSourcesAlongPath(doc, path);
    blocks.splice(blockIndex, 1, ...replacement);
    return {basePath, blockIndex};
}

function splitInlineParagraphAtBreaks(doc, leaf, path, inline, caretOffset) {
    if (leaf.item !== undefined || leaf.block.type !== 'paragraph') {
        return null;
    }
    const segments = decomposeInlineBreakRuns(inline);
    if (segments.length <= 1) {
        return null;
    }
    const replacement = replaceInlineLeafWithSegments(doc, path, segments);
    if (replacement === null) {
        return null;
    }
    const mapped = segmentIndexForCaret(segments, caretOffset);
    return selectionAtLeaf(
        [...replacement.basePath, replacement.blockIndex + mapped.index],
        mapped.offset,
    );
}

function splitInlineHeadingAtLines(doc, leaf, path, inline, caretOffset) {
    if (leaf.item !== undefined
        || (leaf.block.type !== 'heading' && leaf.block.type !== 'subtext')) {
        return null;
    }
    const lines = splitInlineIntoLines(inline);
    if (lines.length <= 1) {
        return null;
    }
    const caretLocation = locateInlineCaretAcrossLines(inline, caretOffset);
    setLeafInline(doc, path, lines[0]);
    const newBlocks = lines.slice(1).map((line) => makeParagraph(
        parseInlineSource(serializeInline(line)),
        '\n\n',
    ));
    leaf.blocks.splice(leaf.blockIndex + 1, 0, ...newBlocks);
    return selectionAtLeaf(
        [...path.slice(0, -1), leaf.blockIndex + caretLocation.lineIndex],
        caretLocation.offset,
    );
}

function finalizeInlineInsertion(doc, leaf, path, inline, caretOffset, options = {}) {
    if (options.skipSplits !== true) {
        const headingSelection = splitInlineHeadingAtLines(
            doc,
            leaf,
            path,
            inline,
            caretOffset,
        );
        if (headingSelection !== null) {
            return {selection: headingSelection};
        }
        const paragraphSelection = splitInlineParagraphAtBreaks(
            doc,
            leaf,
            path,
            inline,
            caretOffset,
        );
        if (paragraphSelection !== null) {
            return {selection: paragraphSelection};
        }
    }
    setLeafInline(doc, path, inline);
    if (options.liveValue !== undefined) {
        const liveSelection = applyLiveTypingBlockConversion(
            doc,
            path,
            caretOffset,
            options.liveValue,
            options.insideCode === true,
        );
        if (liveSelection !== null) {
            return {selection: liveSelection};
        }
    }
    const affinity = options.insideCode === true
        ? inlineCodeBoundaryAffinity(inline, caretOffset)
        : null;
    return {selection: selectionAtLeaf(path, caretOffset, affinity)};
}

function deleteInlineNodesRange(nodes, start, end) {
    if (!(end > start)) {
        return nodes ?? [];
    }
    const before = [];
    const middle = [];
    const after = [];
    for (const {node, nodeStart, nodeEnd, length} of inlineNodeEntries(nodes)) {
        if (nodeEnd <= start) {
            before.push(node);
            continue;
        }
        if (nodeStart >= end) {
            after.push(node);
            continue;
        }
        const localStart = Math.max(0, start - nodeStart);
        const localEnd = Math.min(length, end - nodeStart);
        if (localStart <= 0 && localEnd >= length) {
            continue;
        }
        if (node.type === 'text') {
            const text = node.text.slice(0, localStart) + node.text.slice(localEnd);
            if (text !== '') {
                middle.push({type: 'text', text});
            }
            continue;
        }
        if (node.type === 'code') {
            const content = String(node.text ?? '');
            const text = content.slice(0, localStart) + content.slice(localEnd);
            if (text !== '') {
                middle.push({type: 'code', text});
            }
            continue;
        }
        if ((isInlineWrapperNode(node) || node.type === 'link') && Array.isArray(node.children)) {
            const children = deleteInlineNodesRange(node.children, localStart, localEnd);
            if (children.length > 0) {
                middle.push(rebuildInlineContainer(node, children));
            }
            continue;
        }
        if (Array.isArray(node.children)) {
            const children = deleteInlineNodesRange(node.children, localStart, localEnd);
            if (children.length > 0) {
                const copy = {...node, children};
                delete copy.source;
                middle.push(copy);
            }
            continue;
        }
        middle.push(node);
    }
    return [
        ...dirtyInlineEnd(before),
        ...middle,
        ...dirtyInlineStart(after),
    ];
}

function deleteInlineRange(inline, start, end) {
    const nextInline = trimBlockBoundaryBreaks(
        mergeAdjacentInline(deleteInlineNodesRange(inline, start, end)),
    );
    return {
        inline: nextInline,
        caretOffset: Math.min(start, inlineVisibleLength(nextInline)),
    };
}

function inlineNodesCoveredByCommand(nodes, command) {
    if (!Array.isArray(nodes) || nodes.length === 0) {
        return false;
    }
    const targetType = INLINE_COMMAND_TYPES[command];
    let hasContent = false;
    const stack = [...nodes];
    while (stack.length > 0) {
        const node = stack.pop();
        if (node.type === 'break') {
            continue;
        }
        hasContent = true;
        if (node.type === targetType) {
            continue;
        }
        if (Array.isArray(node.children) && node.children.length > 0 && node.type !== 'code') {
            stack.push(...node.children);
            continue;
        }
        return false;
    }
    return hasContent;
}

function nodeContainsInlineCommand(node, targetType) {
    if (node === null || typeof node !== 'object') {
        return false;
    }
    if (node.type === targetType) {
        return true;
    }
    return Array.isArray(node.children)
        && node.children.some((child) => nodeContainsInlineCommand(child, targetType));
}

function removeCommandFromNodes(nodes, command) {
    const targetType = INLINE_COMMAND_TYPES[command];
    const result = [];
    for (const node of nodes ?? []) {
        if (node.type === targetType) {
            if (node.type === 'code') {
                if (node.text !== '') {
                    result.push({type: 'text', text: node.text});
                }
            } else {
                result.push(...removeCommandFromNodes(node.children ?? [], command));
            }
            continue;
        }
        if (isInlineWrapperNode(node) || node.type === 'link') {
            if (!nodeContainsInlineCommand(node, targetType)) {
                result.push(node);
                continue;
            }
            const children = removeCommandFromNodes(node.children ?? [], command);
            if (children.length === 0) {
                continue;
            }
            result.push(rebuildInlineContainer(node, children));
            continue;
        }
        result.push(node);
    }
    return result;
}

function trimInlineSelection(inline, start, end) {
    const text = inlineVisibleText(inline);
    let trimmedStart = start;
    let trimmedEnd = end;
    while (trimmedStart < trimmedEnd && /\s/.test(text[trimmedStart] ?? '')) {
        trimmedStart++;
    }
    while (trimmedEnd > trimmedStart && /\s/.test(text[trimmedEnd - 1] ?? '')) {
        trimmedEnd--;
    }
    return {start: trimmedStart, end: trimmedEnd};
}

function trimInlineWhitespaceEdges(nodes) {
    const text = inlineVisibleText(nodes ?? []);
    let start = 0;
    let end = text.length;
    while (start < end && /\s/.test(text[start])) {
        start++;
    }
    while (end > start && /\s/.test(text[end - 1])) {
        end--;
    }
    if (start >= end) {
        return [];
    }
    const selected = sliceInline(nodes ?? [], start, end).selected;
    return dirtyInlineEnd(dirtyInlineStart(selected));
}

function inlineCodeRelationAtRange(inline, start, end) {
    let intersects = false;
    let exactWholeCode = false;
    const walk = (list, base) => {
        for (const {node, nodeStart, nodeEnd, length} of inlineNodeEntries(list, base)) {
            if (node === null || node === undefined || length <= 0) {
                continue;
            }
            if (node.type === 'code') {
                if (start < nodeEnd && end > nodeStart) {
                    intersects = true;
                    if (start === nodeStart && end === nodeEnd) {
                        exactWholeCode = true;
                    }
                }
                continue;
            }
            if ((isInlineWrapperNode(node) || node.type === 'link')
                && Array.isArray(node.children)) {
                walk(node.children, nodeStart);
            }
        }
    };
    walk(inline, 0);
    return {intersects, exactWholeCode};
}

function inlineNodesAreCodeOnly(nodes) {
    let sawCode = false;
    for (const node of nodes ?? []) {
        if (node === null || node === undefined || node.type === 'break') {
            continue;
        }
        if (node.type === 'code') {
            sawCode = true;
            continue;
        }
        if ((isInlineWrapperNode(node) || node.type === 'link') && Array.isArray(node.children)) {
            if (node.children.length === 0) {
                return false;
            }
            if (!inlineNodesAreCodeOnly(node.children)) {
                return false;
            }
            sawCode = true;
            continue;
        }
        return false;
    }
    return sawCode;
}

function inlineCommandConflict(inline, start, end, command, trimmed, slice = null) {
    if (trimmed.start >= trimmed.end) {
        return false;
    }
    const relation = inlineCodeRelationAtRange(inline, trimmed.start, trimmed.end);
    if (!relation.intersects) {
        return false;
    }
    const trimmedSelection = trimmed.start !== start || trimmed.end !== end;
    if (command === 'inline-code') {
        return !relation.exactWholeCode || trimmedSelection;
    }
    const selected = slice === null
        ? sliceInline(inline, trimmed.start, trimmed.end).selected
        : slice.selected;
    return inlineNodesAreCodeOnly(selected);
}

function applyInlineCommandToInline(inline, start, end, command) {
    const trimmed = trimInlineSelection(inline, start, end);
    if (trimmed.start >= trimmed.end) {
        return {inline, changed: false};
    }
    const slice = sliceInline(inline, trimmed.start, trimmed.end);
    if (slice.selected.length === 0) {
        return {inline, changed: false};
    }
    if (inlineCommandConflict(inline, start, end, command, trimmed, slice)) {
        return {inline, changed: false};
    }
    const active = inlineNodesCoveredByCommand(slice.selected, command);
    const segments = [];
    let current = [];
    const flush = () => {
        if (current.length > 0) {
            segments.push({type: 'content', nodes: current});
            current = [];
        }
    };
    for (const node of slice.selected) {
        if (node.type === 'break') {
            flush();
            segments.push({type: 'break', node});
        } else {
            current.push(node);
        }
    }
    flush();
    let replacement;
    if (command === 'inline-code') {
        if (active) {
            replacement = dirtyInlineNodes(removeCommandFromNodes(slice.selected, command));
        } else {
            replacement = [];
            for (const segment of segments) {
                if (segment.type === 'break') {
                    replacement.push(segment.node);
                    continue;
                }
                const text = inlineVisibleText(segment.nodes);
                if (text !== '') {
                    replacement.push({type: 'code', text});
                }
            }
        }
    } else if (active) {
        replacement = dirtyInlineNodes(removeCommandFromNodes(slice.selected, command));
    } else {
        const wrapperType = INLINE_COMMAND_TYPES[command];
        const marker = INLINE_FORMAT_MARKERS[command];
        replacement = [];
        for (const segment of segments) {
            if (segment.type === 'break') {
                replacement.push(segment.node);
                continue;
            }
            const content = dirtyInlineNodes(removeCommandFromNodes(segment.nodes, command));
            if (content.length === 0) {
                continue;
            }
            replacement.push({
                type: wrapperType,
                marker,
                children: content,
            });
        }
    }
    const nextInline = mergeAdjacentInline([
        ...dirtyInlineEnd(slice.before),
        ...replacement,
        ...dirtyInlineStart(slice.after),
    ]);
    const expectedVisible = inlineVisibleText(inline);
    let serialized = serializeInline(nextInline);
    let reparsed = parseInlineSource(serialized);
    if (inlineVisibleText(reparsed) !== expectedVisible) {
        const safeInline = dirtyInlineNodes(nextInline);
        serialized = serializeInline(safeInline);
        reparsed = parseInlineSource(serialized);
    }
    return {
        inline: reparsed,
        changed: true,
    };
}

/* ------------------------------------------------------------------ */
/* Pending block escape and selection helpers                          */
/* ------------------------------------------------------------------ */

function materializeBlockEscape(documentModel, selection) {
    const topIndex = selection.anchor.path[0] ?? 0;
    const topBlock = documentModel.blocks[topIndex];
    if (topBlock?.type === 'blockquote' && topBlock.kind === 'multiline'
        && topBlock.contentDoc?.blocks !== undefined) {
        const quotes = [topBlock];
        let children = topBlock.contentDoc.blocks;
        const path = [topIndex, 'children'];
        while (true) {
            const lastIndex = children.length - 1;
            const last = children[lastIndex];
            if (last?.type === 'blockquote' && last.kind === 'multiline'
                && last.contentDoc?.blocks !== undefined) {
                quotes.push(last);
                path.push(lastIndex, 'children');
                children = last.contentDoc.blocks;
            } else {
                break;
            }
        }
        const paragraph = makeParagraph([], '\n\n');
        children.push(paragraph);
        for (const quote of quotes) {
            delete quote.source;
        }
        const newPath = [...path, children.length - 1];
        return createSelection(createAnchor(newPath, 0), createAnchor(newPath, 0));
    }
    const existingNext = documentModel.blocks[topIndex + 1];
    if (existingNext !== undefined && existingNext.type === 'paragraph'
        && inlineVisibleLength(existingNext.inline ?? []) === 0) {
        return createSelection(
            createAnchor([topIndex + 1], 0),
            createAnchor([topIndex + 1], 0),
        );
    }
    const paragraph = makeParagraph([], '\n\n');
    const insertIndex = Math.min(topIndex + 1, documentModel.blocks.length);
    documentModel.blocks.splice(insertIndex, 0, paragraph);
    if (insertIndex + 1 < documentModel.blocks.length) {
        // Keep the following block's raw gap but canonicalize adjacency for
        // deterministic serialization around the fresh paragraph.
        documentModel.blocks[insertIndex + 1].gapBefore = '\n\n';
    }
    const newPath = [insertIndex];
    return createSelection(createAnchor(newPath, 0), createAnchor(newPath, 0));
}

function appendTrailingEmptyParagraph(documentModel) {
    const paragraph = makeParagraph([], '\n\n');
    const quotes = [];
    let blocks = documentModel.blocks;
    let lastBlock = blocks[blocks.length - 1];
    while (lastBlock?.type === 'blockquote' && lastBlock.kind === 'multiline'
        && lastBlock.contentDoc?.blocks !== undefined) {
        quotes.push(lastBlock);
        blocks = lastBlock.contentDoc.blocks;
        lastBlock = blocks[blocks.length - 1];
    }
    blocks.push(paragraph);
    for (const quote of quotes) {
        delete quote.source;
    }
}

function normalizeMultilineQuoteBlocks(blocks) {
    for (let index = 0; index < blocks.length; index++) {
        const block = blocks[index];
        if (block?.type !== 'blockquote' || block.contentDoc?.blocks === undefined) {
            continue;
        }
        normalizeMultilineQuoteBlocks(block.contentDoc.blocks);
        if (block.kind !== 'multiline' || index >= blocks.length - 1) {
            continue;
        }
        const following = blocks.splice(index + 1);
        const contentDoc = block.contentDoc;
        const oldContent = serializeDocument(contentDoc);
        const extraNewline = oldContent.endsWith('\n') ? '\n' : '';
        const oldSuffix = typeof contentDoc.suffix === 'string' ? contentDoc.suffix : '';
        contentDoc.suffix = '';
        if (following.length > 0) {
            const first = following[0];
            const firstGap = typeof first.gapBefore === 'string' ? first.gapBefore : '\n\n';
            first.gapBefore = `${oldSuffix}${extraNewline}${firstGap}`;
            contentDoc.blocks.push(...following);
        }
        delete block.source;
        normalizeMultilineQuoteBlocks(contentDoc.blocks);
    }
}

function selectionLeavesInRange(doc, selection) {
    const leaves = collectModelLeaves(doc);
    const ordered = orderedSelection(doc, selection, leaves);
    const startKey = pathKey(ordered.start.path);
    const endKey = pathKey(ordered.end.path);
    let startIndex = -1;
    let endIndex = -1;
    for (let index = 0; index < leaves.length; index++) {
        const key = pathKey(leaves[index].path);
        if (key === startKey) startIndex = index;
        if (key === endKey) endIndex = index;
        if (startIndex !== -1 && endIndex !== -1) break;
    }
    if (startIndex === -1 || endIndex === -1) {
        return {ordered, leaves, startIndex: -1, endIndex: -1, selected: []};
    }
    const selected = [];
    for (let index = startIndex; index <= endIndex; index++) {
        const leaf = leaves[index];
        let startOffset = 0;
        let endOffset = leaf.length;
        if (index === startIndex) {
            startOffset = ordered.start.offset;
        }
        if (index === endIndex) {
            endOffset = ordered.end.offset;
        }
        selected.push({leaf, index, startOffset, endOffset});
    }
    return {ordered, leaves, startIndex, endIndex, selected};
}

function activeSelectedSegments(doc, selection) {
    const {selected} = selectionLeavesInRange(doc, selection);
    return selected.filter((segment) => segment.startOffset < segment.endOffset);
}

function detectParagraphMarkdownConversion(state) {
    const selection = state.selection;
    if (!selectionIsCollapsed(selection)) {
        return null;
    }
    const leaf = locateLeaf(state.document, selection.anchor.path);
    if (!isInlineLeaf(leaf) || leaf.block.type !== 'paragraph'
        || leaf.item !== undefined) {
        return null;
    }
    const length = inlineVisibleLength(leaf.node.inline ?? []);
    if (selection.anchor.offset !== length) {
        return null;
    }
    const text = inlineVisibleText(leaf.node.inline ?? []);
    if (text.includes('\n')) {
        return null;
    }
    const heading = /^(#{1,3}) +(.*)$/.exec(text);
    if (heading !== null) {
        return {
            type: 'heading',
            prefixLength: heading[1].length + 1,
            level: heading[1].length,
        };
    }
    const bullet = /^([-*]) +(.*)$/.exec(text);
    if (bullet !== null) {
        return {type: 'list', ordered: false, prefixLength: 2};
    }
    const ordered = /^(\d+)\. +(.*)$/.exec(text);
    if (ordered !== null) {
        return {
            type: 'list',
            ordered: true,
            startNumber: Number.parseInt(ordered[1], 10),
            prefixLength: ordered[1].length + 2,
        };
    }
    return null;
}

function inlineCodeEndsAt(inline, offset) {
    return inlineCodeAtOffset(inline, offset).atEnd;
}

function inlineCodeBoundaryAffinity(inline, offset) {
    const {atStart, atEnd} = inlineCodeAtOffset(inline, offset);
    return atStart || atEnd ? 'inside-code' : null;
}

function inlineCodeContextAtAnchor(inline, anchor) {
    const {atStart, atEnd, inside} = inlineCodeAtOffset(inline, anchor.offset);
    if (inside) {
        return true;
    }
    return anchor.affinity === 'inside-code' && (atStart || atEnd);
}

function inlineCodePasteTarget(doc, selection) {
    let leaf;
    let start;
    let end;
    if (!selectionIsCollapsed(selection)) {
        const ordered = orderedSelection(doc, selection);
        if (!sameLeafPath(ordered.start.path, ordered.end.path)) {
            return null;
        }
        leaf = locateLeaf(doc, ordered.start.path);
        if (!isInlineLeaf(leaf)) {
            return null;
        }
        if (ordered.start.offset === ordered.end.offset
            && !inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.anchor)
            && !inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.focus)) {
            return null;
        }
        const ranges = inlineCodeRanges(leaf.node.inline ?? []);
        if (!ranges.some((range) => (
            ordered.start.offset >= range.start && ordered.end.offset <= range.end
        ))) {
            return null;
        }
        start = ordered.start.offset;
        end = ordered.end.offset;
    } else {
        leaf = locateLeaf(doc, selection.anchor.path);
        if (!isInlineLeaf(leaf)
            || !inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.anchor)) {
            return null;
        }
        start = selection.anchor.offset;
        end = start;
    }
    return {path: leaf.path, leaf, start, end};
}

function selectionWithInlineCodeAffinity(doc, selection, preserve) {
    if (!preserve || !selectionIsCollapsed(selection)) {
        return selection;
    }
    const leaf = locateLeaf(doc, selection.anchor.path);
    if (!isInlineLeaf(leaf)) {
        return selection;
    }
    const affinity = inlineCodeBoundaryAffinity(
        leaf.node.inline ?? [],
        selection.anchor.offset,
    );
    if (affinity === null) {
        return selection;
    }
    return selectionAtLeaf(selection.anchor.path, selection.anchor.offset, affinity);
}

function inlineSelectionAtLeaf(doc, path, offset, preserve) {
    return selectionWithInlineCodeAffinity(
        doc,
        selectionAtLeaf(path, offset),
        preserve,
    );
}

function commitPreservingInlineCode(state, nextDoc, selection, preserve, extras = {}) {
    return commitState(
        state,
        nextDoc,
        selectionWithInlineCodeAffinity(nextDoc, selection, preserve),
        extras,
    );
}

function selectionIntersectsInlineCode(doc, selection) {
    for (const segment of activeSelectedSegments(doc, selection)) {
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (!isInlineLeaf(leaf)) {
            continue;
        }
        const ranges = inlineCodeRanges(leaf.node.inline ?? []);
        if (ranges.some((range) => (
            range.start < segment.endOffset && segment.startOffset < range.end
        ))) {
            return true;
        }
    }
    return false;
}

function selectionAtLeaf(path, offset, affinity = null) {
    const anchor = createAnchor(path, offset, affinity);
    return createSelection(anchor, anchor);
}

function selectionWithoutCodeAffinity(selection) {
    return createSelection(
        createAnchor(selection.anchor.path, selection.anchor.offset),
        createAnchor(selection.focus.path, selection.focus.offset),
    );
}

function ensureTrailingParagraphAfter(documentModel, topIndex, targetBlocks = documentModel.blocks) {
    const blocks = targetBlocks;
    if (topIndex === blocks.length - 1) {
        const paragraph = makeParagraph([], '\n\n');
        blocks.push(paragraph);
        return topIndex + 1;
    }
    return null;
}


function applyLiveTypingBlockConversion(doc, path, caretOffset, value, insideCodeAffinity = false) {
    const leaf = locateLeaf(doc, path);
    if (!isInlineLeaf(leaf) || leaf.item !== undefined
        || leaf.block.type !== 'paragraph') {
        return null;
    }
    const inline = leaf.node.inline ?? [];
    if (value.endsWith('-') && caretOffset >= 3) {
        const text = inlineVisibleText(inline);
        if (text.slice(caretOffset - 3, caretOffset) === '---') {
            const wrappers = activeWrappersAtSelection(
                inline,
                createInlineRangeContext(caretOffset, caretOffset),
                {insideCodeAffinity},
            );
            if (wrappers.some((wrapper) => wrapper.type === 'code')) {
                return null;
            }
            const slice = sliceInline(inline, caretOffset - 3, caretOffset);
            const before = dirtyInlineEnd(trimBlockBoundaryBreaks(slice.before));
            const after = dirtyInlineStart(trimBlockBoundaryBreaks(slice.after));
            const original = leaf.block;
            const basePath = path.slice(0, -1);
            const replacement = [];
            if (inlineVisibleLength(before) > 0) {
                const beforeParagraph = makeParagraph(before);
                if (original.gapBefore !== undefined) {
                    beforeParagraph.gapBefore = original.gapBefore;
                }
                replacement.push(beforeParagraph);
            }
            const hr = {type: 'hr', leading: '', trailing: ''};
            hr.gapBefore = replacement.length === 0
                ? (original.gapBefore ?? '\n\n')
                : '\n\n';
            replacement.push(hr);
            const afterParagraph = makeParagraph(after, '\n\n');
            replacement.push(afterParagraph);
            deleteSourcesAlongPath(doc, path);
            leaf.blocks.splice(leaf.blockIndex, 1, ...replacement);
            const afterIndex = leaf.blockIndex + replacement.length - 1;
            return selectionAtLeaf([...basePath, afterIndex], 0);
        }
    }
    if (value.endsWith('`')) {
        const raw = serializeInline(inline);
        const parsed = parseDocument(raw);
        if (parsed.blocks.length === 1 && parsed.blocks[0].type === 'codeBlock') {
            const codeBlock = parsed.blocks[0];
            const original = leaf.block;
            const basePath = path.slice(0, -1);
            codeBlock.singleLine = false;
            codeBlock.fence = codeBlock.fence ?? '```';
            codeBlock.fenceLength = codeBlock.fenceLength ?? 3;
            codeBlock.gapBefore = original.gapBefore ?? '\n\n';
            delete codeBlock.source;
            const trailing = makeParagraph([], '\n\n');
            deleteSourcesAlongPath(doc, path);
            leaf.blocks.splice(leaf.blockIndex, 1, codeBlock, trailing);
            return selectionAtLeaf([...basePath, leaf.blockIndex + 1], 0);
        }
    }
    return null;
}


/* ------------------------------------------------------------------ */
/* Core typing/enter/delete transitions                                */
/* ------------------------------------------------------------------ */

function suppressedInlineLiteralInsertion(state) {
    return (state.suppressedInline ?? []).includes('inline-code');
}

function literalInlineRunContinuation(state) {
    const run = state.literalInlineRun;
    if (run === null || run === undefined
        || run.baseDocument === null || run.baseDocument === undefined
        || run.baseSelection === null || run.baseSelection === undefined
        || run.selection === null || run.selection === undefined) {
        return null;
    }
    if (!selectionIsCollapsed(state.selection)
        || !anchorsEqual(state.selection.anchor, run.selection.anchor)
        || !anchorsEqual(state.selection.focus, run.selection.focus)) {
        return null;
    }
    return run;
}

function literalInlineSuppressionActive(state) {
    return suppressedInlineLiteralInsertion(state)
        || literalInlineRunContinuation(state) !== null;
}

function literalInlineRunHasVisibleText(beforeInline, afterInline, text) {
    const value = String(text ?? '');
    if (value.trim() !== '') {
        return true;
    }
    const beforeLength = inlineVisibleText(beforeInline).length;
    const afterLength = inlineVisibleText(afterInline).length;
    return beforeLength - afterLength < value.length;
}

function literalRunDeleteForwardTargetsCode(state) {
    const selection = state.selection;
    if (!anchorsEqual(selection.anchor, selection.focus)) {
        return false;
    }
    const leaf = locateLeaf(state.document, selection.anchor.path);
    if (!isInlineLeaf(leaf)) {
        return false;
    }
    const offset = selection.anchor.offset;
    const inline = leaf.node.inline ?? [];
    if (offset >= inlineVisibleLength(inline)) {
        return false;
    }
    return inlineCodeRanges(inline).some((range) => (
        range.start <= offset && offset < range.end
    ));
}

function remapInlineCaretAfterCanonicalization(beforeInline, caretOffset, afterInline) {
    const beforeText = inlineVisibleText(beforeInline);
    const afterText = inlineVisibleText(afterInline);
    const beforeCaret = Math.max(0, Math.min(caretOffset, beforeText.length));
    if (beforeText === afterText) {
        return Math.min(beforeCaret, afterText.length);
    }
    let beforeIndex = 0;
    let mapped = 0;
    for (let afterIndex = 0; afterIndex < afterText.length; afterIndex++) {
        const character = afterText[afterIndex];
        let found = -1;
        for (let index = beforeIndex; index < beforeText.length; index++) {
            if (beforeText[index] === character) {
                found = index;
                break;
            }
        }
        if (found === -1) {
            return Math.min(beforeCaret, afterText.length);
        }
        if (found < beforeCaret) {
            mapped++;
        }
        beforeIndex = found + 1;
    }
    return mapped;
}

function applyPendingBreakToInline(inline, offset, pendingBreak) {
    const count = Math.max(1, pendingBreak.count ?? 1);
    const hardBreaks = pendingHardBreakNodes(count);
    const inlineLength = inlineVisibleLength(inline);
    if (pendingBreak.side === 'leading' && offset === 0) {
        return {
            inline: [...hardBreaks, ...inline],
            offset: count,
            skipLiveMarkdown: true,
        };
    }
    if (pendingBreak.side === 'trailing' && offset === inlineLength) {
        if (inlineLength === 0) {
            return {inline: [...hardBreaks, ...inline], offset: count, skipLiveMarkdown: false};
        }
        if (count === 1) {
            return {
                inline: replaceInlineRangeWithNodes(
                    inline,
                    offset,
                    offset,
                    [{type: 'break', kind: 'soft', source: '\n'}],
                    {protectBefore: false},
                ).inline,
                offset: offset + 1,
                skipLiveMarkdown: false,
            };
        }
        return {
            inline: replaceInlineRangeWithNodes(
                inline,
                offset,
                offset,
                hardBreaks,
                {protectBefore: false},
            ).inline,
            offset: offset + count,
            skipLiveMarkdown: false,
        };
    }
    return {inline, offset, skipLiveMarkdown: false, unchanged: true};
}

export function insertText(state, text, options = {}) {
    let value = String(text ?? '').replace(/\r\n?/g, '\n');
    if (value === '') {
        return state;
    }
    const activeLiteralRun = literalInlineRunContinuation(state);
    const literalSuppression = activeLiteralRun !== null
        || suppressedInlineLiteralInsertion(state);
    if (literalSuppression) {
        value = value.replace(/[ \t]*\n+[ \t]*/g, ' ');
        if (value === '') {
            return state;
        }
    }
    if (activeLiteralRun !== null) {
        const combined = activeLiteralRun.text + value;
        const baseState = {
            document: cloneDocument(activeLiteralRun.baseDocument),
            selection: cloneSelection(activeLiteralRun.baseSelection),
            undoStack: [],
            redoStack: [],
            ...transientStateDefaults(),
            suppressedInline: [...(activeLiteralRun.suppressedInline ?? [])],
            maxLength: null,
        };
        const recomputed = insertText(baseState, combined);
        return commitState(state, recomputed.document, recomputed.selection, {
            literalInlineRun: {
                baseDocument: cloneDocument(activeLiteralRun.baseDocument),
                baseSelection: cloneSelection(activeLiteralRun.baseSelection),
                suppressedInline: [...(activeLiteralRun.suppressedInline ?? [])],
                text: combined,
                visible: recomputed.literalInlineRun?.visible !== false,
                selection: cloneSelection(recomputed.selection),
            },
        });
    }
    const nextDoc = cloneDocument(state.document);
    let selection = cloneSelection(state.selection);
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        selection = materializeBlockEscape(nextDoc, selection);
    }
    let ordered = orderedSelection(nextDoc, selection);
    let leaf = locateLeaf(nextDoc, ordered.start.path);
    if (leaf === null) {
        return state;
    }
    if (!anchorsEqual(ordered.start, ordered.end) && !sameLeafPath(ordered.start.path, ordered.end.path)) {
        const deleted = deleteSelectionPreservingInlineCode(
            nextDoc,
            createSelection(ordered.start, ordered.end),
        );
        if (deleted === null) {
            return state;
        }
        selection = deleted.selection;
        ordered = orderedSelection(nextDoc, selection);
        leaf = locateLeaf(nextDoc, ordered.start.path);
        if (leaf === null) {
            return state;
        }
    }
    const insideCodeBoundary = selectionIsCollapsed(selection)
        && selection.anchor.affinity === 'inside-code';
    const pendingBreak = state.pendingBreak ?? null;
    let workingInline = leaf.node.inline ?? [];
    let startOffset = ordered.start.offset;
    let endOffset = ordered.end.offset;
    let skipLiveMarkdown = literalSuppression;
    if (pendingBreak !== null
        && anchorsEqual(ordered.start, ordered.end)
        && isInlineLeaf(leaf)
        && sameLeafPath(ordered.start.path, pendingBreak.path)) {
        const applied = applyPendingBreakToInline(workingInline, startOffset, pendingBreak);
        if (applied.unchanged !== true) {
            workingInline = applied.inline;
            startOffset = applied.offset;
            endOffset = applied.offset;
            skipLiveMarkdown = skipLiveMarkdown || applied.skipLiveMarkdown;
        }
    }
    if (leaf.kind === 'code') {
        const content = String(leaf.node.content ?? '');
        const nextContent = content.slice(0, startOffset) + value + content.slice(endOffset);
        setCodeContent(nextDoc, ordered.start.path, nextContent);
        const nextSelection = selectionAtLeaf(ordered.start.path, startOffset + value.length);
        return commitState(state, nextDoc, nextSelection);
    }
    const result = insertInlineTextIntoLeaf(workingInline, startOffset, endOffset, value, {
        suppressedInline: state.suppressedInline ?? [],
        pendingInline: state.pendingInline ?? [],
        protectNeighbors: isCleanBlock(leaf.block),
        includeTrailingBoundary: options.includeTrailingBoundary === true,
        includeCodeBoundary: insideCodeBoundary,
        literalText: literalSuppression,
    });
    let insideCode = result.insideCode === true
        || inlineCodeEndsAt(result.inline, result.caretOffset);
    if (!skipLiveMarkdown) {
        const liveToken = convertTypedMarkdownTokenAtCaret(
            result.inline,
            result.caretOffset,
            value,
        );
        if (liveToken !== null) {
            result.inline = liveToken.inline;
            result.caretOffset = liveToken.caretOffset;
            insideCode = insideCode || liveToken.affinity === 'inside-code'
                || inlineCodeEndsAt(result.inline, result.caretOffset);
        }
    }
    if (!literalSuppression) {
        const finalized = finalizeInlineInsertion(
            nextDoc,
            leaf,
            ordered.start.path,
            result.inline,
            result.caretOffset,
            {insideCode, liveValue: value},
        );
        return commitState(state, nextDoc, finalized.selection);
    }
    setLeafInline(nextDoc, ordered.start.path, result.inline);
    let nextCaretOffset = result.caretOffset;
    let finalizedInline = result.inline;
    const finalizedLeaf = locateLeaf(nextDoc, ordered.start.path);
    if (isInlineLeaf(finalizedLeaf)) {
        finalizedInline = finalizedLeaf.node.inline ?? [];
        nextCaretOffset = remapInlineCaretAfterCanonicalization(
            result.inline,
            result.caretOffset,
            finalizedInline,
        );
    }
    const literalRunVisible = literalInlineRunHasVisibleText(
        result.inline,
        finalizedInline,
        value,
    );
    const nextSelection = selectionAtLeaf(ordered.start.path, nextCaretOffset);
    return commitState(state, nextDoc, nextSelection, {
        literalInlineRun: {
            baseDocument: cloneDocument(state.document),
            baseSelection: cloneSelection(state.selection),
            suppressedInline: [...(state.suppressedInline ?? [])],
            text: value,
            visible: literalRunVisible,
            selection: cloneSelection(nextSelection),
        },
    });
}

function sameLeafPath(first, second) {
    return first.length === second.length && first.every((part, index) => part === second[index]);
}

function pendingBreakEqual(first, second) {
    if (first === second) {
        return true;
    }
    if (first === null || first === undefined || second === null || second === undefined) {
        return false;
    }
    return first.side === second.side
        && Math.max(1, first.count ?? 1) === Math.max(1, second.count ?? 1)
        && Array.isArray(first.path)
        && Array.isArray(second.path)
        && sameLeafPath(first.path, second.path);
}

function splitParagraphOrHeadingAt(doc, path, offset, endOffset = offset) {
    const leaf = locateLeaf(doc, path);
    if (!isInlineLeaf(leaf)) {
        return null;
    }
    const block = leaf.block;
    if (leaf.item !== undefined || (!isInlineBlock(block))) {
        return null;
    }
    const inline = leaf.node.inline ?? [];
    const slice = sliceInline(inline, offset, endOffset);
    const before = trimBlockBoundaryBreaks(dirtyInlineEnd(slice.before));
    const after = trimBlockBoundaryBreaks(dirtyInlineStart(slice.after));
    if (offset === 0 && endOffset === 0 && inlineVisibleLength(inline) === 0) {
        // Enter on an empty block adds the new blank block after the current
        // one and moves the caret with it so typing lands on the new line.
        const newBlock = makeParagraph([], '\n\n');
        deleteSourcesAlongPath(doc, path);
        const insertIndex = leaf.blockIndex + 1;
        leaf.blocks.splice(insertIndex, 0, newBlock);
        return {
            selection: selectionAtLeaf([...path.slice(0, -1), insertIndex], 0),
        };
    }
    if (offset === 0 && endOffset === 0) {
        // Enter at start of a non-empty block inserts an empty block before it.
        const newBlock = makeParagraph([], block.gapBefore ?? '\n\n');
        block.gapBefore = '\n\n';
        deleteSourcesAlongPath(doc, path);
        leaf.blocks.splice(leaf.blockIndex, 0, newBlock);
        return {
            selection: selectionAtLeaf([...path.slice(0, -1), leaf.blockIndex], 0),
        };
    }
    leaf.node.inline = before;
    deleteSourcesAlongPath(doc, path);
    const newParagraph = makeParagraph(after, '\n\n');
    const insertIndex = leaf.blockIndex + 1;
    leaf.blocks.splice(insertIndex, 0, newParagraph);
    const newPath = [...path.slice(0, -1), insertIndex];
    return {
        selection: selectionAtLeaf(newPath, 0),
    };
}

function serializedListItemIndent(item, parentItem) {
    return String(item.indent ?? `${parentItem?.indent ?? ''}  `);
}

function listItemDepthForPath(doc, path) {
    const chain = pathFrameChain(doc, path);
    if (chain === null) {
        return 0;
    }
    return chain.frames.filter((frame) => frame.block?.type === 'list').length;
}

function effectiveListItemIndent(doc, itemPath) {
    const leaf = locateLeaf(doc, itemPath);
    if (leaf === null || leaf.item === undefined) {
        return '';
    }
    if (typeof leaf.item.indent === 'string') {
        return leaf.item.indent;
    }
    if (itemPath.includes('lists')) {
        return `${effectiveListItemIndent(doc, itemPath.slice(0, -4))}  `;
    }
    return '';
}

function listItemSubtreeHeight(item) {
    let height = 0;
    for (const childList of item.children ?? []) {
        for (const childItem of childList.items ?? []) {
            height = Math.max(height, 1 + listItemSubtreeHeight(childItem));
        }
    }
    return height;
}

function shiftListItemSubtreeIndent(item, oldIndent, newIndent) {
    const delta = newIndent.length - oldIndent.length;
    const visit = (entry, isRoot, parentOldIndent, parentNewIndent) => {
        const entryOldIndent = typeof entry.indent === 'string'
            ? entry.indent
            : (isRoot ? oldIndent : `${parentOldIndent}  `);
        const entryNewIndent = isRoot
            ? newIndent
            : ' '.repeat(Math.max(
                parentNewIndent.length + 1,
                entryOldIndent.length + delta,
            ));
        if (typeof entry.indent === 'string' || isRoot) {
            entry.indent = entryNewIndent;
        }
        for (const childList of entry.children ?? []) {
            delete childList.source;
            for (const childItem of childList.items ?? []) {
                visit(childItem, false, entryOldIndent, entryNewIndent);
            }
        }
    };
    visit(item, true, oldIndent, newIndent);
}

function reindentListItemRoot(item, targetIndent, fallbackOldIndent) {
    const oldIndent = typeof item.indent === 'string' ? item.indent : fallbackOldIndent;
    if (oldIndent !== targetIndent || typeof item.indent !== 'string') {
        shiftListItemSubtreeIndent(item, oldIndent, targetIndent);
    }
}

function selectionListGroup(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    const startLeaf = locateLeaf(doc, ordered.start.path);
    const endLeaf = locateLeaf(doc, ordered.end.path);
    if (!isInlineListItemLeaf(startLeaf) || !isInlineListItemLeaf(endLeaf)
        || startLeaf.list !== endLeaf.list) {
        return null;
    }
    const startIndex = Math.min(startLeaf.itemIndex, endLeaf.itemIndex);
    const endIndex = Math.max(startLeaf.itemIndex, endLeaf.itemIndex);
    const items = startLeaf.list.items.slice(startIndex, endIndex + 1);
    if (items.length === 0) {
        return null;
    }
    return {
        list: startLeaf.list,
        startIndex,
        endIndex,
        items,
        ordered,
        startLeaf,
        endLeaf,
    };
}

function selectionWithinListItems(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    if (anchorsEqual(ordered.start, ordered.end)) {
        return isInlineListItemLeaf(locateLeaf(doc, ordered.start.path));
    }
    const {selected} = selectionLeavesInRange(doc, selection);
    if (selected.length === 0) {
        return false;
    }
    return selected.every((segment) => (
        isInlineListItemLeaf(locateLeaf(doc, segment.leaf.path))
    ));
}

function captureSelectionItems(doc, selection) {
    return {
        anchor: locateLeaf(doc, selection.anchor.path)?.item ?? null,
        focus: locateLeaf(doc, selection.focus.path)?.item ?? null,
    };
}

function mapSelectionAfterItemMove(doc, selection, items) {
    const mapAnchor = (anchor, item) => {
        if (item === null || item === undefined) {
            return cloneAnchor(anchor);
        }
        const path = findListItemLeafPath(doc, item);
        if (path === null) {
            return cloneAnchor(anchor);
        }
        return createAnchor(path, anchor.offset, anchor.affinity ?? null);
    };
    return createSelection(
        mapAnchor(selection.anchor, items.anchor),
        mapAnchor(selection.focus, items.focus),
    );
}

function serializedListChildKey(list, parentItem) {
    const firstItem = list?.items?.[0];
    if (firstItem === undefined) {
        return null;
    }
    const indent = serializedListItemIndent(firstItem, parentItem);
    const ordered = firstItem.ordered ?? list.ordered ?? false;
    const marker = firstItem.marker ?? (ordered ? '1.' : '-');
    return `${indent.length}:${marker.endsWith('.') ? 'ordered' : 'unordered'}`;
}

function renumberOrderedList(list) {
    if (list === null || list === undefined || !list.ordered) {
        return;
    }
    (list.items ?? []).forEach((item, index) => {
        item.ordered = true;
        item.marker = `${index + 1}.`;
        item.markerSpacing = ' ';
    });
    delete list.source;
}

function mergeCompatibleChildLists(parentItem, childLists) {
    const merged = [];
    let previousIndent = null;
    for (const childList of childLists ?? []) {
        if (childList === null || childList === undefined
            || (childList.items ?? []).length === 0) {
            continue;
        }
        const currentIndent = serializedListItemIndent(childList.items[0], parentItem);
        const loweredIndent = previousIndent !== null
            && currentIndent.length > previousIndent.length;
        if (loweredIndent) {
            for (const childItem of childList.items ?? []) {
                childItem.indent = previousIndent;
            }
            delete childList.source;
        }
        const previous = merged[merged.length - 1];
        if (previous !== undefined
            && serializedListChildKey(previous, parentItem)
                === serializedListChildKey(childList, parentItem)) {
            previous.items = [...(previous.items ?? []), ...(childList.items ?? [])];
            delete previous.source;
            continue;
        }
        merged.push(childList);
        previousIndent = loweredIndent ? previousIndent : currentIndent;
    }
    return merged;
}

function appendChildListsToItem(item, childLists) {
    item.children = mergeCompatibleChildLists(
        item,
        [...(item.children ?? []), ...(childLists ?? [])],
    );
}

function mergeListItemInto(target, source, list) {
    target.inline = mergeInlineAcrossBoundary(
        target.inline ?? [],
        source.inline ?? [],
    );
    const childLists = nonEmptyChildLists(source);
    if (childLists.length > 0) {
        appendChildListsToItem(target, childLists);
    }
    delete list.source;
}

function nonEmptyChildLists(item) {
    return (item.children ?? []).filter((child) => (
        (child.items ?? []).length > 0
    ));
}

function nonEmptyListSlice(lists, start = 0, end = undefined) {
    return (lists ?? []).slice(start, end).filter((list) => (
        (list.items ?? []).length > 0
    ));
}

function detachChildLists(item, target, deleteItemSource = false) {
    const children = nonEmptyChildLists(item);
    if (children.length === 0) {
        return;
    }
    if (deleteItemSource) {
        delete item.source;
    }
    item.children = [];
    for (const child of children) {
        delete child.source;
        target.push(child);
    }
}

function resetChildListGaps(childLists, firstGap = '\n\n') {
    childLists.forEach((child, index) => {
        delete child.source;
        child.gapBefore = index === 0 ? firstGap : '\n\n';
    });
    return childLists;
}

function resetChildListsPreservingFirstGap(childLists, firstGap) {
    childLists.forEach((child, index) => {
        delete child.source;
        if (index > 0) {
            child.gapBefore = '\n\n';
        } else if (firstGap !== undefined) {
            child.gapBefore = firstGap;
        }
    });
    return childLists;
}

function leaveListModeAtEmptyListItem(doc, leaf, path) {
    const container = resolveWritableBlockContainer(doc, path);
    if (container === null) {
        return null;
    }
    let topListIndex = container.relativePath[0];
    const topList = container.blocks[topListIndex];
    if (topList === undefined || topList.type !== 'list') {
        return null;
    }
    const list = leaf.list;
    const item = leaf.item;
    const listIsTopList = list === topList;
    const childLists = nonEmptyChildLists(item);
    deleteSourcesAlongPath(doc, path);
    delete list.source;
    if (leaf.itemIndex >= 0 && list.items[leaf.itemIndex] === item) {
        list.items.splice(leaf.itemIndex, 1);
    }

    if (childLists.length > 0) {
        if (list.items.length > 0 && leaf.itemIndex > 0) {
            const previous = list.items[leaf.itemIndex - 1];
            appendChildListsToItem(previous, childLists);
        } else if (list.items.length > 0) {
            resetChildListGaps(childLists, list.gapBefore ?? '\n\n');
            leaf.blocks.splice(leaf.blockIndex, 0, ...childLists);
            list.gapBefore = '\n\n';
            if (leaf.blocks === container.blocks && topListIndex >= leaf.blockIndex) {
                topListIndex += childLists.length;
            }
        } else if (listIsTopList) {
            resetChildListGaps(childLists, list.gapBefore ?? '\n\n');
            const paragraph = makeParagraph([], '\n\n');
            container.blocks.splice(topListIndex, 1, ...childLists, paragraph);
            return selectionAtLeaf(
                [...container.prefix, topListIndex + childLists.length],
                0,
            );
        } else {
            resetChildListGaps(childLists, list.gapBefore ?? '\n\n');
            leaf.blocks.splice(leaf.blockIndex, 1, ...childLists);
        }
    }

    let currentList = list;
    let currentBlocks = leaf.blocks;
    let currentBlockIndex = leaf.blockIndex;
    let currentListPath = path.slice(0, -2);
    if (childLists.length === 0) {
        while (currentList !== topList && currentList.items.length === 0) {
            if (currentBlocks === undefined || currentBlockIndex < 0) {
                break;
            }
            currentBlocks.splice(currentBlockIndex, 1);
            const parentItemPath = currentListPath.slice(0, -2);
            const parentLeaf = locateLeaf(doc, parentItemPath);
            if (parentLeaf === null || parentLeaf.item === undefined) {
                break;
            }
            delete parentLeaf.list.source;
            const parentItem = parentLeaf.item;
            if (inlineVisibleLength(parentItem.inline ?? []) === 0
                && (parentItem.children ?? []).length === 0) {
                parentLeaf.list.items.splice(parentLeaf.itemIndex, 1);
                delete parentLeaf.list.source;
                currentList = parentLeaf.list;
                currentBlocks = parentLeaf.blocks;
                currentBlockIndex = parentLeaf.blockIndex;
                currentListPath = parentItemPath.slice(0, -2);
            } else {
                break;
            }
        }
    }
    delete topList.source;
    if (topList.items.length > 0) {
        const paragraph = makeParagraph([], '\n\n');
        container.blocks.splice(topListIndex + 1, 0, paragraph);
        return selectionAtLeaf([...container.prefix, topListIndex + 1], 0);
    }
    const paragraph = createEmptyParagraph();
    if (topList.gapBefore !== undefined) {
        paragraph.gapBefore = topList.gapBefore;
    }
    container.blocks.splice(topListIndex, 1, paragraph);
    return selectionAtLeaf([...container.prefix, topListIndex], 0);
}

function splitListAtSelection(doc, path, offset, endOffset = offset) {
    const leaf = locateLeaf(doc, path);
    if (!isInlineLeaf(leaf) || leaf.item === undefined) {
        return null;
    }
    const item = leaf.item;
    const list = leaf.list;
    const itemIndex = leaf.itemIndex;
    const inline = item.inline ?? [];
    const slice = sliceInline(inline, offset, endOffset);
    const before = trimBlockBoundaryBreaks(dirtyInlineEnd(slice.before));
    const after = trimBlockBoundaryBreaks(dirtyInlineStart(slice.after));
    if (inlineVisibleLength(before) === 0 && inlineVisibleLength(after) === 0) {
        const selection = leaveListModeAtEmptyListItem(doc, leaf, path);
        return selection === null ? null : {selection};
    }
    if (inlineVisibleLength(before) === 0) {
        const emptyItem = makeListItem(
            item.ordered,
            item.marker ?? (item.ordered ? `${itemIndex + 1}.` : '-'),
            [],
            [],
            item.indent ?? '',
            item.markerSpacing ?? ' ',
        );
        const remainingInline = canonicalizeListItemInline(item, after);
        deleteSourcesAlongPath(doc, path);
        delete list.source;
        item.inline = remainingInline;
        list.items.splice(itemIndex, 0, emptyItem);
        return {
            selection: selectionAtLeaf([...path.slice(0, -1), itemIndex], 0),
        };
    }
    item.inline = canonicalizeListItemInline(item, before);
    const markerNumber = item.ordered ? Number.parseInt(item.marker, 10) || (itemIndex + 1) : null;
    const nextMarker = item.ordered ? `${markerNumber + 1}.` : (item.marker === '*' ? '*' : '-');
    const nextItem = makeListItem(
        item.ordered,
        nextMarker,
        canonicalizeListItemInline({
            indent: item.indent ?? '',
            marker: nextMarker,
            markerSpacing: item.markerSpacing ?? ' ',
            ordered: item.ordered,
        }, after),
        [],
        item.indent ?? '',
        item.markerSpacing ?? ' ',
    );
    deleteSourcesAlongPath(doc, path);
    delete list.source;
    list.items.splice(itemIndex + 1, 0, nextItem);
    return {
        selection: selectionAtLeaf([...path.slice(0, -1), itemIndex + 1], 0),
    };
}

export function indentList(state) {
    const nextDoc = cloneDocument(state.document);
    const selection = normalizeSelection(nextDoc, state.selection);
    const group = selectionListGroup(nextDoc, selection);
    if (group === null) {
        return state;
    }
    const {list, startIndex, items, ordered} = group;
    const firstPath = ordered.start.path;
    const depth = listItemDepthForPath(nextDoc, firstPath);
    if (depth >= MAX_LIST_DEPTH || startIndex <= 0) {
        return state;
    }
    if (items.some((item) => depth + 1 + listItemSubtreeHeight(item) > MAX_LIST_DEPTH)) {
        return state;
    }
    const listPath = firstPath.slice(0, -2);
    const previousPath = [...listPath, 'items', startIndex - 1];
    const previousItem = list.items[startIndex - 1];
    const previousIndent = effectiveListItemIndent(nextDoc, previousPath);
    const oldItemIndents = items.map((item, offset) => (
        effectiveListItemIndent(nextDoc, [...listPath, 'items', startIndex + offset])
    ));
    const targetIndent = `${previousIndent}  `;
    const captured = captureSelectionItems(nextDoc, selection);
    deleteSourcesAlongPath(nextDoc, firstPath);
    list.items.splice(startIndex, items.length);
    delete list.source;
    renumberOrderedList(list);
    items.forEach((item, offset) => {
        shiftListItemSubtreeIndent(item, oldItemIndents[offset], targetIndent);
        const wasOrdered = Boolean(item.ordered);
        item.ordered = list.ordered;
        if (!list.ordered && wasOrdered) {
            item.marker = item.marker === '*' ? '*' : '-';
            item.markerSpacing = ' ';
        }
    });
    appendChildListsToItem(previousItem, [{
        type: 'list',
        ordered: list.ordered,
        items,
    }]);
    delete previousItem.source;
    const movedPath = findListItemLeafPath(nextDoc, items[0]);
    if (movedPath !== null) {
        const movedLeaf = locateLeaf(nextDoc, movedPath);
        renumberOrderedList(movedLeaf?.list);
    }
    const mappedSelection = mapSelectionAfterItemMove(nextDoc, selection, captured);
    return commitState(state, nextDoc, mappedSelection);
}

export function outdentList(state) {
    const nextDoc = cloneDocument(state.document);
    const selection = normalizeSelection(nextDoc, state.selection);
    const group = selectionListGroup(nextDoc, selection);
    if (group === null) {
        return state;
    }
    const {list, startIndex, items, ordered} = group;
    const firstPath = ordered.start.path;
    if (!firstPath.includes('lists')) {
        return state;
    }
    const parentItemPath = firstPath.slice(0, -4);
    const parentLeaf = locateLeaf(nextDoc, parentItemPath);
    if (parentLeaf === null || parentLeaf.item === undefined || parentLeaf.list === undefined) {
        return state;
    }
    const parentItem = parentLeaf.item;
    const parentList = parentLeaf.list;
    const parentItemIndex = parentLeaf.itemIndex;
    const childListIndex = (parentItem.children ?? []).indexOf(list);
    if (childListIndex === -1) {
        return state;
    }
    const listPath = firstPath.slice(0, -2);
    const parentIndent = effectiveListItemIndent(nextDoc, parentItemPath);
    const childIndent = `${parentIndent}  `;
    const oldItemIndents = items.map((item, offset) => (
        effectiveListItemIndent(nextDoc, [...listPath, 'items', startIndex + offset])
    ));
    const laterStart = startIndex + items.length;
    const laterOldIndents = [];
    for (let index = laterStart; index < list.items.length; index++) {
        laterOldIndents.push(effectiveListItemIndent(nextDoc, [...listPath, 'items', index]));
    }
    const followingChildLists = nonEmptyListSlice(
        parentItem.children ?? [],
        childListIndex + 1,
    );
    const captured = captureSelectionItems(nextDoc, selection);
    deleteSourcesAlongPath(nextDoc, firstPath);
    list.items.splice(startIndex, items.length);
    const laterSiblings = list.items.splice(startIndex);
    delete list.source;
    const remainingChildren = (parentItem.children ?? []).slice(0, childListIndex);
    if (list.items.length > 0) {
        remainingChildren.push(list);
        renumberOrderedList(list);
    }
    parentItem.children = remainingChildren;
    delete parentItem.source;
    const insertionIndex = parentItemIndex + 1;
    const targetOrdered = Boolean(parentList.ordered);
    items.forEach((item, offset) => {
        shiftListItemSubtreeIndent(item, oldItemIndents[offset], parentIndent);
        const wasOrdered = Boolean(item.ordered);
        item.ordered = targetOrdered;
        if (!targetOrdered && wasOrdered) {
            item.marker = item.marker === '*' ? '*' : '-';
            item.markerSpacing = ' ';
        }
    });
    const lastSelected = items[items.length - 1];
    const adoptedChildLists = [];
    const adoptedRootItems = [];
    if (laterSiblings.length > 0) {
        laterSiblings.forEach((sibling, offset) => {
            reindentListItemRoot(sibling, childIndent, laterOldIndents[offset] ?? childIndent);
        });
        adoptedRootItems.push(laterSiblings[0]);
        adoptedChildLists.push({
            type: 'list',
            ordered: list.ordered,
            items: laterSiblings,
        });
    }
    for (const childList of followingChildLists) {
        delete childList.source;
        for (const childItem of childList.items ?? []) {
            reindentListItemRoot(childItem, childIndent, childIndent);
        }
        if ((childList.items ?? []).length > 0) {
            adoptedRootItems.push(childList.items[0]);
        }
        adoptedChildLists.push(childList);
    }
    if (adoptedChildLists.length > 0) {
        appendChildListsToItem(lastSelected, adoptedChildLists);
    }
    parentList.items.splice(insertionIndex, 0, ...items);
    delete parentList.source;
    renumberOrderedList(parentList);
    const renumberedChildLists = new Set();
    for (const rootItem of adoptedRootItems) {
        const rootPath = findListItemLeafPath(nextDoc, rootItem);
        if (rootPath === null) {
            continue;
        }
        const rootLeaf = locateLeaf(nextDoc, rootPath);
        if (rootLeaf?.list === undefined || renumberedChildLists.has(rootLeaf.list)) {
            continue;
        }
        renumberOrderedList(rootLeaf.list);
        renumberedChildLists.add(rootLeaf.list);
    }
    const mappedSelection = mapSelectionAfterItemMove(nextDoc, selection, captured);
    return commitState(state, nextDoc, mappedSelection);
}

function commitPendingBlockEscape(state) {
    const nextDoc = cloneDocument(state.document);
    const selection = materializeBlockEscape(nextDoc, cloneSelection(state.selection));
    return commitState(state, nextDoc, selection);
}

export function insertLineBreak(state) {
    if (literalInlineSuppressionActive(state)) {
        return insertText(state, ' ');
    }
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        return commitPendingBlockEscape(state);
    }
    const nextDoc = cloneDocument(state.document);
    let selection = normalizeSelection(nextDoc, state.selection);
    if (!selectionIsCollapsed(selection)) {
        const deleted = deleteSelectionDocument(nextDoc, selection);
        if (deleted === null) {
            return state;
        }
        selection = selectionWithoutCodeAffinity(deleted.selection);
    }
    const leaf = locateLeaf(nextDoc, selection.anchor.path);
    if (leaf === null) {
        return state;
    }
    if (leaf.kind === 'code') {
        const content = String(leaf.node.content ?? '');
        const offset = selection.anchor.offset;
        const nextContent = content.slice(0, offset) + '\n' + content.slice(offset);
        setCodeContent(nextDoc, selection.anchor.path, nextContent);
        return commitState(state, nextDoc, selectionAtLeaf(selection.anchor.path, offset + 1));
    }
    if (isInlineLeaf(leaf) && leaf.item === undefined
        && (leaf.block.type === 'heading' || leaf.block.type === 'subtext')) {
        const split = splitParagraphOrHeadingAt(nextDoc, selection.anchor.path,
            selection.anchor.offset, selection.anchor.offset);
        if (split === null) {
            return state;
        }
        return commitState(state, nextDoc, split.selection);
    }
    const inline = leaf.node.inline ?? [];
    const offset = selection.anchor.offset;
    const length = inlineVisibleLength(inline);
    if (offset === 0 || offset === length) {
        const side = length === 0
            ? 'trailing'
            : (offset === 0 ? 'leading' : 'trailing');
        const existing = state.pendingBreak ?? null;
        const count = existing !== null
            && sameLeafPath(existing.path, selection.anchor.path)
            && existing.side === side
            ? Math.max(1, existing.count ?? 1) + 1
            : 1;
        return commitState(state, nextDoc, selectionWithoutCodeAffinity(selection), {
            pendingBreak: {
                path: [...selection.anchor.path],
                side,
                count,
            },
        });
    }
    const breakNode = {type: 'break', kind: 'soft', source: '\n'};
    const result = replaceInlineRangeWithNodes(inline, offset, offset, [breakNode], {
        protectBefore: false,
    });
    const segmentSelection = splitInlineParagraphAtBreaks(
        nextDoc,
        leaf,
        selection.anchor.path,
        result.inline,
        offset + 1,
    );
    if (segmentSelection !== null) {
        return commitState(state, nextDoc, segmentSelection);
    }
    setLeafInline(nextDoc, selection.anchor.path, result.inline);
    return commitState(state, nextDoc, selectionAtLeaf(selection.anchor.path, offset + 1));
}

export function pressEnter(state) {
    if (literalInlineSuppressionActive(state)) {
        return insertText(state, ' ');
    }
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        return commitPendingBlockEscape(state);
    }
    const conversion = detectParagraphMarkdownConversion(state);
    const nextDoc = cloneDocument(state.document);
    let selection = normalizeSelection(nextDoc, state.selection);
    if (conversion !== null) {
        const path = selection.anchor.path;
        const leaf = locateLeaf(nextDoc, path);
        const blocks = leaf.blocks;
        const blockIndex = leaf.blockIndex;
        const convertedInline = sliceInline(leaf.node.inline ?? [], 0, conversion.prefixLength).after;
        if (conversion.type === 'heading') {
            const heading = {
                type: 'heading',
                level: conversion.level,
                marker: '#'.repeat(conversion.level),
                spacing: ' ',
                leading: '',
                inline: convertedInline,
            };
            blocks.splice(blockIndex, 1, heading);
            const paragraph = makeParagraph([], '\n\n');
            blocks.splice(blockIndex + 1, 0, paragraph);
            return commitState(state, nextDoc, selectionAtLeaf([...path.slice(0, -1), blockIndex + 1], 0));
        }
        const firstMarker = conversion.ordered ? `${conversion.startNumber}.` : '-';
        const secondMarker = conversion.ordered ? `${conversion.startNumber + 1}.` : '-';
        const list = makeListBlock(conversion.ordered, [
            makeListItem(
                conversion.ordered,
                firstMarker,
                convertedInline,
                [],
                '',
            ),
            makeListItem(
                conversion.ordered,
                secondMarker,
                [],
                [],
                '',
            ),
        ]);
        blocks.splice(blockIndex, 1, list);
        return commitState(state, nextDoc, selectionAtLeaf([
            ...path.slice(0, -1), blockIndex, 'items', 1,
        ], 0));
    }

    if (!selectionIsCollapsed(selection)) {
        const deleted = deleteSelectionDocument(nextDoc, selection);
        if (deleted === null) {
            return state;
        }
        selection = selectionWithoutCodeAffinity(deleted.selection);
    }
    const path = selection.anchor.path;
    const offset = selection.anchor.offset;
    const leaf = locateLeaf(nextDoc, path);
    if (leaf === null) {
        return state;
    }
    if (leaf.kind === 'code') {
        const content = String(leaf.node.content ?? '');
        const nextContent = content.slice(0, offset) + '\n' + content.slice(offset);
        setCodeContent(nextDoc, path, nextContent);
        return commitState(state, nextDoc, selectionAtLeaf(path, offset + 1));
    }
    if (leaf.item !== undefined) {
        const listResult = splitListAtSelection(nextDoc, path, offset, offset);
        if (listResult === null) {
            return state;
        }
        return commitState(state, nextDoc, listResult.selection);
    }
    if (path.includes('children')) {
        // Quote child paragraphs split inside the quote document.
        if (isInlineBlock(leaf.block)) {
            const split = splitParagraphOrHeadingAt(nextDoc, path, offset, offset);
            if (split !== null) {
                return commitState(state, nextDoc, split.selection);
            }
        }
    }
    if (isInlineBlock(leaf.block)) {
        const split = splitParagraphOrHeadingAt(nextDoc, path, offset, offset);
        if (split === null) {
            return state;
        }
        return commitState(state, nextDoc, split.selection);
    }
    return state;
}

function mergeCodeBlockWithAdjacent(doc, leaf, path, offset, direction) {
    const backward = direction === 'backward';
    const adjacentIndex = leaf.blockIndex + (backward ? -1 : 1);
    const adjacent = leaf.blocks[adjacentIndex];
    if (adjacent === undefined) {
        return null;
    }
    const content = String(leaf.node.content ?? '');
    if (backward) {
        if (isInlineBlock(adjacent)) {
            const end = inlineVisibleLength(adjacent.inline ?? []);
            adjacent.inline = mergeInlineAcrossBoundary(
                adjacent.inline ?? [],
                inlineNodesFromPlainText(content),
            );
            deleteSourcesAlongPath(doc, path);
            delete adjacent.source;
            leaf.blocks.splice(leaf.blockIndex, 1);
            return selectionAtLeaf(
                [...path.slice(0, -1), adjacentIndex],
                end,
            );
        }
        if (adjacent.type === 'codeBlock') {
            const previousPath = [...path.slice(0, -1), adjacentIndex];
            const end = String(adjacent.content ?? '').length;
            deleteSourcesAlongPath(doc, path);
            setCodeContent(
                doc,
                previousPath,
                String(adjacent.content ?? '') + content,
            );
            leaf.blocks.splice(leaf.blockIndex, 1);
            return selectionAtLeaf(previousPath, end);
        }
        return null;
    }
    if (isInlineBlock(adjacent)) {
        deleteSourcesAlongPath(doc, path);
        setCodeContent(
            doc,
            path,
            content + inlineVisibleText(adjacent.inline ?? []),
        );
        leaf.blocks.splice(leaf.blockIndex + 1, 1);
        return selectionAtLeaf(path, offset);
    }
    if (adjacent.type === 'codeBlock') {
        deleteSourcesAlongPath(doc, path);
        setCodeContent(doc, path, content + String(adjacent.content ?? ''));
        leaf.blocks.splice(leaf.blockIndex + 1, 1);
        return selectionAtLeaf(path, offset);
    }
    return null;
}

function prepareCollapsedDeletion(state) {
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        return {result: state};
    }
    const nextDoc = cloneDocument(state.document);
    const selection = normalizeSelection(nextDoc, state.selection);
    if (!selectionIsCollapsed(selection)) {
        const deleted = deleteSelectionPreservingInlineCode(nextDoc, selection);
        if (deleted === null) {
            return {result: state};
        }
        return {result: commitState(state, nextDoc, deleted.selection)};
    }
    const ordered = orderedSelection(nextDoc, selection);
    const leaf = locateLeaf(nextDoc, ordered.start.path);
    if (leaf === null) {
        return {result: state};
    }
    return {
        nextDoc,
        ordered,
        path: ordered.start.path,
        offset: ordered.start.offset,
        leaf,
        insideInlineCode: isInlineLeaf(leaf)
            && inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.anchor),
    };
}

function consumePendingBreakDeletion(state, nextDoc, path, offset, length) {
    const pending = state.pendingBreak ?? null;
    if (pending === null || !sameLeafPath(pending.path, path)) {
        return null;
    }
    const atBoundary = length === 0
        || (pending.side === 'trailing' && offset === length)
        || (pending.side === 'leading' && offset === 0);
    if (!atBoundary) {
        return null;
    }
    const count = Math.max(1, pending.count ?? 1) - 1;
    return {
        ...state,
        document: nextDoc,
        pendingBreak: count > 0 ? {...pending, count} : null,
    };
}

function prepareDeletionState(state, forwardCodeCheck = false) {
    const activeLiteralRun = literalInlineRunContinuation(state);
    if (activeLiteralRun !== null) {
        if (activeLiteralRun.visible === false
            || (forwardCodeCheck && literalRunDeleteForwardTargetsCode(state))) {
            return {result: clearTransientState(state)};
        }
        state = clearTransientState(state);
    }
    const prepared = prepareCollapsedDeletion(state);
    if (prepared.result !== undefined) {
        return {result: prepared.result};
    }
    const {nextDoc, path, offset, leaf, insideInlineCode} = prepared;
    const consumed = consumePendingBreakDeletion(
        state,
        nextDoc,
        path,
        offset,
        leafContentLength(leaf),
    );
    if (consumed !== null) {
        return {result: consumed};
    }
    return {state, nextDoc, path, offset, leaf, insideInlineCode};
}

function deleteSingleUnit(state, prepared, direction) {
    const {nextDoc, path, offset, leaf, insideInlineCode} = prepared;
    const backward = direction === 'backward';
    const length = leafContentLength(leaf);
    if (backward ? offset <= 0 : offset >= length) {
        return null;
    }
    if (leaf.kind === 'code') {
        const content = String(leaf.node.content ?? '');
        const nextContent = backward
            ? content.slice(0, offset - 1) + content.slice(offset)
            : content.slice(0, offset) + content.slice(offset + 1);
        setCodeContent(nextDoc, path, nextContent);
        return commitState(state, nextDoc, selectionAtLeaf(path, backward ? offset - 1 : offset));
    }
    const start = backward ? offset - 1 : offset;
    const result = deleteInlineRange(leaf.node.inline ?? [], start, start + 1);
    setLeafInline(nextDoc, path, result.inline);
    return commitState(
        state,
        nextDoc,
        inlineSelectionAtLeaf(nextDoc, path, backward ? offset - 1 : offset, insideInlineCode),
    );
}

function deleteAdjacentHr(state, prepared, direction) {
    const {nextDoc, path, offset, leaf, insideInlineCode} = prepared;
    const backward = direction === 'backward';
    const boundary = backward
        ? precedingHrBoundary(nextDoc, path, offset, leaf)
        : followingHrBoundary(nextDoc, path, offset, leaf, leafContentLength(leaf));
    if (boundary === null) {
        return null;
    }
    return commitPreservingInlineCode(
        state,
        nextDoc,
        removeAdjacentHrBoundary(nextDoc, boundary, path, offset, direction),
        insideInlineCode,
    );
}

export function deleteBackward(state) {
    const prepared = prepareDeletionState(state);
    if (prepared.result !== undefined) {
        return prepared.result;
    }
    state = prepared.state;
    const {nextDoc, path, offset, leaf, insideInlineCode} = prepared;
    const single = deleteSingleUnit(state, prepared, 'backward');
    if (single !== null) {
        return single;
    }
    const hr = deleteAdjacentHr(state, prepared, 'backward');
    if (hr !== null) {
        return hr;
    }
    if (leaf.item !== undefined) {
        const resolved = deleteBackwardInListItem(nextDoc, leaf, path);
        if (resolved === null) {
            return state;
        }
        return commitPreservingInlineCode(state, nextDoc, resolved, insideInlineCode);
    }
    if (leaf.kind === 'code') {
        const merged = mergeCodeBlockWithAdjacent(
            nextDoc,
            leaf,
            path,
            offset,
            'backward',
        );
        return merged === null ? state : commitState(state, nextDoc, merged);
    }
    // At start of an inline block.
    if (leaf.blockIndex > 0) {
        const previous = leaf.blocks[leaf.blockIndex - 1];
        const currentEmpty = inlineVisibleLength(leaf.node.inline ?? []) === 0;
        if (previous.type === 'list' && leaf.block.type === 'paragraph') {
            const targetPath = leafPathInBlock(
                previous,
                [...path.slice(0, -1), leaf.blockIndex - 1],
                'last',
            );
            const targetLeaf = targetPath === null ? null : locateLeaf(nextDoc, targetPath.path);
            if (targetLeaf !== null && targetLeaf.item !== undefined) {
                if (currentEmpty) {
                    const nextBlock = leaf.blocks[leaf.blockIndex + 1];
                    if (nextBlock !== undefined) {
                        nextBlock.gapBefore = '\n\n';
                    }
                    deleteSourcesAlongPath(nextDoc, path);
                    leaf.blocks.splice(leaf.blockIndex, 1);
                    return commitState(state, nextDoc, selectionAtLeaf(
                        targetPath.path,
                        inlineVisibleLength(targetLeaf.node.inline ?? []),
                    ));
                }
                const previousEnd = inlineVisibleLength(targetLeaf.node.inline ?? []);
                targetLeaf.node.inline = mergeInlineAcrossBoundary(
                    targetLeaf.node.inline ?? [],
                    leaf.node.inline ?? [],
                );
                deleteSourcesAlongPath(nextDoc, path);
                deleteSourcesAlongPath(nextDoc, targetPath.path);
                delete previous.source;
                leaf.blocks.splice(leaf.blockIndex, 1);
                return commitState(
                    state,
                    nextDoc,
                    inlineSelectionAtLeaf(nextDoc, targetPath.path, previousEnd, insideInlineCode),
                );
            }
        }
        if (currentEmpty) {
            const targetPath = leafPathInBlock(previous, [...path.slice(0, -1), leaf.blockIndex - 1], 'last');
            if (targetPath !== null) {
                const nextBlock = leaf.blocks[leaf.blockIndex + 1];
                if (nextBlock !== undefined) {
                    nextBlock.gapBefore = '\n\n';
                }
                deleteSourcesAlongPath(nextDoc, path);
                leaf.blocks.splice(leaf.blockIndex, 1);
                const lastLeaf = locateLeaf(nextDoc, targetPath.path);
                const endOffset = leafContentLength(lastLeaf);
                return commitState(state, nextDoc, selectionAtLeaf(targetPath.path, endOffset));
            }
        }
        if (previous.type === 'codeBlock' && isInlineBlock(leaf.block)) {
            const previousPath = [...path.slice(0, -1), leaf.blockIndex - 1];
            const previousEnd = String(previous.content ?? '').length;
            const nextContent = String(previous.content ?? '')
                + inlineVisibleText(leaf.node.inline ?? []);
            deleteSourcesAlongPath(nextDoc, path);
            setCodeContent(nextDoc, previousPath, nextContent);
            leaf.blocks.splice(leaf.blockIndex, 1);
            return commitState(state, nextDoc, selectionAtLeaf(previousPath, previousEnd));
        }
        if (isInlineBlock(previous) && isInlineBlock(leaf.block)) {
            const previousEnd = inlineVisibleLength(previous.inline ?? []);
            previous.inline = mergeInlineAcrossBoundary(
                previous.inline ?? [],
                leaf.node.inline ?? [],
            );
            deleteSourcesAlongPath(nextDoc, path);
            delete previous.source;
            leaf.blocks.splice(leaf.blockIndex, 1);
            return commitState(
                state,
                nextDoc,
                inlineSelectionAtLeaf(
                    nextDoc,
                    [...path.slice(0, -1), leaf.blockIndex - 1],
                    previousEnd,
                    insideInlineCode,
                ),
            );
        }
    }
    return state;
}

function lastListItemLeafPath(list, itemIndex, listPath) {
    const item = list.items?.[itemIndex];
    if (item === undefined) {
        return null;
    }
    const itemPath = [...listPath, 'items', itemIndex];
    const childLists = item.children ?? [];
    for (let index = childLists.length - 1; index >= 0; index--) {
        const childList = childLists[index];
        if ((childList.items ?? []).length === 0) {
            continue;
        }
        const nested = leafPathInBlock(
            childList,
            [...itemPath, 'lists', index],
            'last',
        );
        if (nested !== null) {
            return nested.path;
        }
    }
    return itemPath;
}

function leafPathInBlock(block, blockPath, side) {
    if (block === null || block === undefined) {
        return null;
    }
    if (isInlineBlock(block) || block.type === 'codeBlock') {
        return {path: blockPath};
    }
    if (block.type === 'blockquote') {
        const children = block.contentDoc?.blocks ?? [];
        if (children.length === 0) {
            return null;
        }
        const index = side === 'last' ? children.length - 1 : 0;
        return leafPathInBlock(
            children[index],
            [...blockPath, 'children', index],
            side,
        );
    }
    if (block.type === 'list') {
        const items = block.items ?? [];
        if (items.length === 0) {
            return null;
        }
        const index = side === 'last' ? items.length - 1 : 0;
        if (side === 'last') {
            const item = items[index];
            const childLists = item.children ?? [];
            if (childLists.length > 0) {
                const childIndex = childLists.length - 1;
                const nested = leafPathInBlock(
                    childLists[childIndex],
                    [...blockPath, 'items', index, 'lists', childIndex],
                    side,
                );
                if (nested !== null) {
                    return nested;
                }
            }
        }
        return {path: [...blockPath, 'items', index]};
    }
    return null;
}

function deleteBackwardInListItem(doc, leaf, path) {
    const item = leaf.item;
    const list = leaf.list;
    const itemIndex = leaf.itemIndex;
    const empty = inlineVisibleLength(item.inline ?? []) === 0;
    const container = resolveWritableBlockContainer(doc, path);
    const listIndex = container === null ? -1 : container.relativePath[0];
    const isOutermostList = container !== null && listIndex >= 0
        && container.blocks[listIndex] === list;
    const parentItemPath = path.includes('lists') ? path.slice(0, -4) : null;
    const parentLeaf = parentItemPath === null ? null : locateLeaf(doc, parentItemPath);
    const parentItem = parentLeaf?.item;
    if (empty) {
        const childLists = nonEmptyChildLists(item);
        if (list.items.length === 1) {
            if (isOutermostList) {
                deleteSourcesAlongPath(doc, path);
                if (childLists.length > 0) {
                    resetChildListsPreservingFirstGap(childLists, list.gapBefore);
                    container.blocks.splice(listIndex, 1, ...childLists);
                    const first = leafPathInBlock(
                        childLists[0],
                        [...container.prefix, listIndex],
                        'first',
                    );
                    return selectionAtLeaf(first.path, 0);
                }
                const paragraph = makeParagraph([]);
                if (list.gapBefore !== undefined) {
                    paragraph.gapBefore = list.gapBefore;
                }
                container.blocks.splice(listIndex, 1, paragraph);
                return selectionAtLeaf([...container.prefix, listIndex], 0);
            }
            if (parentItem !== undefined && parentLeaf !== null) {
                const parentEnd = inlineVisibleLength(parentItem.inline ?? []);
                deleteSourcesAlongPath(doc, path);
                delete parentLeaf.list.source;
                if (childLists.length > 0) {
                    resetChildListGaps(childLists);
                    leaf.blocks.splice(leaf.blockIndex, 1, ...childLists);
                } else {
                    leaf.blocks.splice(leaf.blockIndex, 1);
                }
                return selectionAtLeaf(parentItemPath, parentEnd);
            }
            return null;
        }
        deleteSourcesAlongPath(doc, path);
        delete list.source;
        if (childLists.length > 0) {
            if (itemIndex > 0) {
                const previous = list.items[itemIndex - 1];
                appendChildListsToItem(previous, childLists);
                list.items.splice(itemIndex, 1);
                return selectionAtLeaf(
                    [...path.slice(0, -1), itemIndex - 1],
                    inlineVisibleLength(previous.inline ?? []),
                );
            }
            resetChildListGaps(childLists, list.gapBefore ?? '\n\n');
            leaf.blocks.splice(leaf.blockIndex, 0, ...childLists);
            list.items.splice(itemIndex, 1);
            list.gapBefore = '\n\n';
            const promotedBasePath = isOutermostList
                ? [...container.prefix, leaf.blockIndex]
                : [...path.slice(0, -4), 'lists', leaf.blockIndex];
            const first = leafPathInBlock(childLists[0], promotedBasePath, 'first');
            return selectionAtLeaf(first.path, 0);
        }
        list.items.splice(itemIndex, 1);
        if (itemIndex > 0) {
            const listPath = path.slice(0, -2);
            const targetPath = lastListItemLeafPath(list, itemIndex - 1, listPath);
            const targetLeaf = locateLeaf(doc, targetPath);
            return selectionAtLeaf(
                targetPath,
                inlineVisibleLength(targetLeaf?.node.inline ?? []),
            );
        }
        return selectionAtLeaf([...path.slice(0, -1), 0], 0);
    }
    if (itemIndex > 0) {
        deleteSourcesAlongPath(doc, path);
        const previous = list.items[itemIndex - 1];
        const previousEnd = inlineVisibleLength(previous.inline ?? []);
        mergeListItemInto(previous, item, list);
        list.items.splice(itemIndex, 1);
        return selectionAtLeaf(
            [...path.slice(0, -1), itemIndex - 1],
            previousEnd,
        );
    }
    // First non-empty item of a list: outdent/convert into paragraph.
    if (isOutermostList) {
        deleteSourcesAlongPath(doc, path);
        const childLists = nonEmptyChildLists(item);
        if (list.items.length === 1) {
            const paragraph = makeParagraph(item.inline);
            if (list.gapBefore !== undefined) {
                paragraph.gapBefore = list.gapBefore;
            }
            resetChildListGaps(childLists, list.gapBefore ?? '\n\n');
            container.blocks.splice(listIndex, 1, paragraph, ...childLists);
            return selectionAtLeaf([...container.prefix, listIndex], 0);
        }
        const paragraph = makeParagraph(item.inline, list.gapBefore ?? '\n\n');
        list.gapBefore = '\n\n';
        resetChildListGaps(childLists);
        delete list.source;
        container.blocks.splice(listIndex, 0, paragraph, ...childLists);
        list.items.splice(itemIndex, 1);
        return selectionAtLeaf(
            [...container.prefix, listIndex],
            inlineVisibleLength(paragraph.inline),
        );
    }
    if (parentLeaf !== null && parentItem !== undefined) {
        const parentList = parentLeaf.list;
        const parentItemIndex = parentLeaf.itemIndex;
        deleteSourcesAlongPath(doc, path);
        delete parentList.source;
        leaf.blocks.splice(leaf.blockIndex, 1);
        const movedItems = list.items.splice(0);
        const targetOrdered = parentList.ordered;
        const parentIndent = parentItem.indent ?? '';
        movedItems.forEach((movedItem, index) => {
            movedItem.indent = parentIndent;
            const orderedChanged = movedItem.ordered !== targetOrdered;
            movedItem.ordered = targetOrdered;
            if (targetOrdered) {
                movedItem.marker = `${parentItemIndex + 2 + index}.`;
                movedItem.markerSpacing = ' ';
            } else if (orderedChanged) {
                movedItem.marker = movedItem.marker === '*' ? '*' : '-';
                movedItem.markerSpacing = ' ';
            }
        });
        parentList.items.splice(parentItemIndex + 1, 0, ...movedItems);
        return selectionAtLeaf(
            [...parentItemPath.slice(0, -1), parentItemIndex + 1],
            0,
        );
    }
    return null;
}

function pathFrameChain(doc, path) {
    if (!Array.isArray(path) || path.length === 0) {
        return null;
    }
    let blocks = doc.blocks;
    let blockIndex = path[0];
    let block = blocks?.[blockIndex];
    if (block === undefined) {
        return null;
    }
    const frames = [{blocks, blockIndex, block, pathIndex: 0, via: 'root'}];
    let position = 1;
    let leafItem = null;
    while (position < path.length) {
        const key = path[position];
        if (key === 'children') {
            if (typeof path[position + 1] !== 'number'
                || block.type !== 'blockquote' || block.contentDoc === undefined) {
                return null;
            }
            blocks = block.contentDoc.blocks;
            blockIndex = path[position + 1];
            block = blocks[blockIndex];
            if (block === undefined) {
                return null;
            }
            frames.push({
                blocks,
                blockIndex,
                block,
                pathIndex: position + 1,
                via: 'children',
            });
            position += 2;
            continue;
        }
        if (key === 'items') {
            if (typeof path[position + 1] !== 'number' || block.type !== 'list') {
                return null;
            }
            const itemIndex = path[position + 1];
            const item = block.items?.[itemIndex];
            if (item === undefined) {
                return null;
            }
            if (position + 2 >= path.length) {
                leafItem = {item, itemIndex};
                break;
            }
            if (path[position + 2] !== 'lists'
                || typeof path[position + 3] !== 'number') {
                return null;
            }
            const childListIndex = path[position + 3];
            blocks = item.children ?? [];
            blockIndex = childListIndex;
            block = blocks[blockIndex];
            if (block === undefined) {
                return null;
            }
            frames.push({
                blocks,
                blockIndex,
                block,
                pathIndex: position + 3,
                via: 'lists',
                parentItemIndex: itemIndex,
            });
            position += 4;
            continue;
        }
        return null;
    }
    return {frames, leafItem};
}

function precedingHrBoundary(doc, path, offset, leaf) {
    if (offset !== 0) {
        return null;
    }
    const chain = pathFrameChain(doc, path);
    if (chain === null) {
        return null;
    }
    if (chain.leafItem !== null && chain.leafItem.itemIndex !== 0) {
        return null;
    }
    let frameIndex = chain.frames.length - 1;
    while (frameIndex >= 0) {
        const frame = chain.frames[frameIndex];
        if (frame.blockIndex > 0) {
            const hrIndex = frame.blockIndex - 1;
            const previous = frame.blocks[hrIndex];
            return previous?.type === 'hr'
                ? {
                    frame,
                    hrIndex,
                    ancestors: chain.frames
                        .slice(0, frameIndex)
                        .map((entry) => entry.block),
                }
                : null;
        }
        if (frameIndex === 0 || frame.via !== 'children') {
            return null;
        }
        frameIndex -= 1;
    }
    return null;
}

function followingHrBoundary(doc, path, offset, leaf, length) {
    if (offset !== length) {
        return null;
    }
    const chain = pathFrameChain(doc, path);
    if (chain === null) {
        return null;
    }
    if (chain.leafItem !== null) {
        const listFrame = chain.frames[chain.frames.length - 1];
        const list = listFrame.block;
        if (chain.leafItem.itemIndex !== (list.items?.length ?? 0) - 1) {
            return null;
        }
        const childLists = nonEmptyChildLists(chain.leafItem.item);
        if (childLists.length > 0) {
            return null;
        }
    }
    let frameIndex = chain.frames.length - 1;
    while (frameIndex >= 0) {
        const frame = chain.frames[frameIndex];
        if (frame.blockIndex < frame.blocks.length - 1) {
            const hrIndex = frame.blockIndex + 1;
            const next = frame.blocks[hrIndex];
            return next?.type === 'hr'
                ? {
                    frame,
                    hrIndex,
                    ancestors: chain.frames
                        .slice(0, frameIndex)
                        .map((entry) => entry.block),
                }
                : null;
        }
        if (frameIndex === 0) {
            return null;
        }
        if (frame.via === 'children') {
            frameIndex -= 1;
            continue;
        }
        if (frame.via === 'lists') {
            const parentFrame = chain.frames[frameIndex - 1];
            let hasLaterChildList = false;
            for (let index = frame.blockIndex + 1; index < frame.blocks.length; index++) {
                if ((frame.blocks[index].items ?? []).length > 0) {
                    hasLaterChildList = true;
                    break;
                }
            }
            if (hasLaterChildList) {
                return null;
            }
            const parentItems = parentFrame.block.items ?? [];
            if (frame.parentItemIndex !== parentItems.length - 1) {
                return null;
            }
            frameIndex -= 1;
            continue;
        }
        return null;
    }
    return null;
}

function removeAdjacentHrBoundary(doc, boundary, path, offset, direction) {
    const {frame, hrIndex, ancestors} = boundary;
    const hrGap = frame.blocks[hrIndex]?.gapBefore;
    const previousBlock = hrIndex > 0 ? frame.blocks[hrIndex - 1] : undefined;
    const nextBlock = frame.blocks[hrIndex + 1];
    const preserveEmptyGap = (previousBlock?.type === 'paragraph'
            && inlineVisibleLength(previousBlock.inline ?? []) === 0)
        || (nextBlock?.type === 'paragraph'
            && inlineVisibleLength(nextBlock.inline ?? []) === 0);
    for (const ancestor of ancestors ?? []) {
        delete ancestor.source;
    }
    frame.blocks.splice(hrIndex, 1);
    if (nextBlock !== undefined) {
        if (preserveEmptyGap) {
            nextBlock.gapBefore = '\n\n';
        } else if (direction !== 'backward') {
            if (hrGap !== undefined) {
                nextBlock.gapBefore = stripGapHorizontalWhitespace(hrGap);
            } else {
                delete nextBlock.gapBefore;
            }
        } else if (hrIndex === 0) {
            delete nextBlock.gapBefore;
        } else if (typeof nextBlock.gapBefore === 'string') {
            nextBlock.gapBefore = stripGapHorizontalWhitespace(nextBlock.gapBefore);
        }
    }
    if (direction !== 'backward') {
        return selectionAtLeaf(path, offset);
    }
    const nextPath = [...path];
    nextPath[frame.pathIndex] = frame.blockIndex - 1;
    return selectionAtLeaf(nextPath, 0);
}

export function deleteForward(state) {
    const prepared = prepareDeletionState(state, true);
    if (prepared.result !== undefined) {
        return prepared.result;
    }
    state = prepared.state;
    const {nextDoc, path, offset, leaf, insideInlineCode} = prepared;
    const single = deleteSingleUnit(state, prepared, 'forward');
    if (single !== null) {
        return single;
    }
    const hr = deleteAdjacentHr(state, prepared, 'forward');
    if (hr !== null) {
        return hr;
    }
    if (leaf.item !== undefined) {
        if (leaf.itemIndex < leaf.list.items.length - 1) {
            deleteSourcesAlongPath(nextDoc, path);
            const nextItem = leaf.list.items[leaf.itemIndex + 1];
            mergeListItemInto(leaf.item, nextItem, leaf.list);
            leaf.list.items.splice(leaf.itemIndex + 1, 1);
            return commitState(
                state,
                nextDoc,
                inlineSelectionAtLeaf(nextDoc, path, offset, insideInlineCode),
            );
        }
        return state;
    }
    if (leaf.kind === 'code') {
        const merged = mergeCodeBlockWithAdjacent(
            nextDoc,
            leaf,
            path,
            offset,
            'forward',
        );
        return merged === null ? state : commitState(state, nextDoc, merged);
    }
    if (leaf.blocks.length > leaf.blockIndex + 1) {
        const next = leaf.blocks[leaf.blockIndex + 1];
        if (isInlineBlock(next)) {
            leaf.node.inline = mergeInlineAcrossBoundary(
                leaf.node.inline ?? [],
                next.inline ?? [],
            );
            deleteSourcesAlongPath(nextDoc, path);
            delete leaf.node.source;
            leaf.blocks.splice(leaf.blockIndex + 1, 1);
            return commitState(
                state,
                nextDoc,
                inlineSelectionAtLeaf(nextDoc, path, offset, insideInlineCode),
            );
        }
        if (next.type === 'codeBlock') {
            const codeInline = inlineNodesFromPlainText(String(next.content ?? ''));
            leaf.node.inline = mergeInlineAcrossBoundary(
                leaf.node.inline ?? [],
                codeInline,
            );
            deleteSourcesAlongPath(nextDoc, path);
            delete leaf.node.source;
            leaf.blocks.splice(leaf.blockIndex + 1, 1);
            return commitState(
                state,
                nextDoc,
                inlineSelectionAtLeaf(nextDoc, path, offset, insideInlineCode),
            );
        }
    }
    return state;
}

function leafWordText(leaf) {
    if (leaf === null || leaf === undefined) {
        return '';
    }
    if (leaf.kind === 'code') {
        return String(leaf.node.content ?? '');
    }
    return inlineVisibleText(leaf.node.inline ?? []);
}

function wordDeleteForwardTarget(text, start) {
    const match = /^\s*\S+/u.exec(text.slice(start));
    if (match === null) {
        return null;
    }
    return start + match[0].length;
}

function wordDeleteBackwardTarget(text, end) {
    const match = /\S+\s*$/u.exec(text.slice(0, end));
    if (match === null) {
        return null;
    }
    return end - match[0].length;
}

function stripBoundaryBreaks(nodes, side) {
    const list = [...(nodes ?? [])];
    let count = 0;
    while (list.length > 0) {
        const index = side === 'leading' ? 0 : list.length - 1;
        const edge = list[index];
        if (edge?.type === 'break') {
            list.splice(index, 1);
            count++;
            continue;
        }
        if ((isInlineWrapperNode(edge) || edge?.type === 'link') && Array.isArray(edge.children)) {
            const inner = stripBoundaryBreaks(edge.children, side);
            if (inner.count > 0) {
                count += inner.count;
                if (inner.nodes.length === 0) {
                    list.splice(index, 1);
                    continue;
                }
                list[index] = rebuildInlineNode(edge, inner.nodes);
                continue;
            }
        }
        break;
    }
    return {nodes: list, count};
}

function deleteInlineWordRange(doc, path, start, end) {
    const leaf = locateLeaf(doc, path);
    if (leaf === null) {
        return null;
    }
    if (leaf.kind === 'code') {
        const content = String(leaf.node.content ?? '');
        setCodeContent(doc, path, content.slice(0, start) + content.slice(end));
        return {selection: selectionAtLeaf(path, start), pendingBreak: null};
    }
    const inline = leaf.node.inline ?? [];
    const originalLength = inlineVisibleLength(inline);
    let merged = mergeAdjacentInline(
        deleteInlineNodesRange(inline, start, end),
    );
    let pendingBreak = null;
    let stripped;
    if (end === originalLength) {
        stripped = stripBoundaryBreaks(merged, 'trailing');
        merged = stripped.nodes;
        if (stripped.count > 0) {
            pendingBreak = {
                path: [...path],
                side: 'trailing',
                count: stripped.count,
            };
        }
    }
    if (start === 0 && pendingBreak === null) {
        stripped = stripBoundaryBreaks(merged, 'leading');
        merged = stripped.nodes;
        if (stripped.count > 0) {
            pendingBreak = {
                path: [...path],
                side: 'leading',
                count: stripped.count,
            };
        }
    }
    setLeafInline(doc, path, merged);
    return {
        selection: selectionAtLeaf(path, Math.min(start, inlineVisibleLength(merged))),
        pendingBreak,
    };
}

function adjustPathForSplice(path, key, removedIndex, removedCount = 1) {
    if (path.length <= key.length) {
        return path;
    }
    for (let index = 0; index < key.length; index++) {
        if (path[index] !== key[index]) {
            return path;
        }
    }
    const currentIndex = path[key.length];
    if (typeof currentIndex !== 'number' || currentIndex <= removedIndex) {
        return path;
    }
    const adjusted = [...path];
    adjusted[key.length] = currentIndex - removedCount;
    return adjusted;
}

function resolveArrayForPrefix(doc, key) {
    if (key.length === 0) {
        return doc.blocks ?? null;
    }
    const marker = key[key.length - 1];
    if (marker === 'children') {
        const blockPath = key.slice(0, -1);
        const frame = pathFrameChain(doc, blockPath)?.frames?.at(-1);
        const block = frame?.block;
        return block?.type === 'blockquote'
            ? (block.contentDoc?.blocks ?? null)
            : null;
    }
    if (marker === 'items') {
        const blockPath = key.slice(0, -1);
        const frame = pathFrameChain(doc, blockPath)?.frames?.at(-1);
        const block = frame?.block;
        return block?.type === 'list' ? (block.items ?? null) : null;
    }
    if (marker === 'lists') {
        const itemPath = key.slice(0, -1);
        const leaf = locateLeaf(doc, itemPath);
        return leaf?.item !== undefined ? (leaf.item.children ?? null) : null;
    }
    return null;
}

function removeEmptiedBlockPreservingCurrent(doc, blockPath, currentPath) {
    const key = blockPath.slice(0, -1);
    const array = resolveArrayForPrefix(doc, key);
    const index = blockPath[blockPath.length - 1];
    if (!Array.isArray(array) || typeof index !== 'number'
        || index < 0 || index >= array.length) {
        return {removed: false, currentPath};
    }
    deleteSourcesAlongPath(doc, blockPath);
    const nextCurrent = adjustPathForSplice(currentPath, key, index);
    array.splice(index, 1);
    const marker = key[key.length - 1];
    if (array.length === 0 && (marker === 'children' || marker === 'items')) {
        const parentBlockPath = blockPath.slice(0, -2);
        if (parentBlockPath.length > 0) {
            return removeEmptiedBlockPreservingCurrent(doc, parentBlockPath, nextCurrent);
        }
    }
    return {removed: true, currentPath: nextCurrent};
}

function deleteWord(state, direction) {
    const prepared = prepareDeletionState(state);
    if (prepared.result !== undefined) {
        return prepared.result;
    }
    state = prepared.state;
    const {nextDoc, path, offset, leaf, insideInlineCode} = prepared;
    const backward = direction === 'backward';
    const leaves = collectModelLeaves(nextDoc);
    const currentIndex = leaves.findIndex((entry) => sameLeafPath(entry.path, path));
    const text = leafWordText(leaf);
    const targetIn = (value, start) => (backward
        ? wordDeleteBackwardTarget(value, start)
        : wordDeleteForwardTarget(value, start));
    const rangeIn = (value, start) => {
        const target = targetIn(value, start);
        if (target === null) {
            return null;
        }
        return backward
            ? {start: target, end: start, valid: target < start}
            : {start, end: target, valid: target > start};
    };
    const sameRange = rangeIn(text, backward ? offset : offset);
    if (sameRange !== null && sameRange.valid) {
        const result = deleteInlineWordRange(
            nextDoc,
            path,
            sameRange.start,
            sameRange.end,
        );
        if (result !== null) {
            return commitPreservingInlineCode(
                state,
                nextDoc,
                result.selection,
                insideInlineCode,
                {pendingBreak: result.pendingBreak},
            );
        }
    }
    const step = backward ? -1 : 1;
    for (
        let index = currentIndex + step;
        index >= 0 && index < leaves.length;
        index += step
    ) {
        const adjacentEntry = leaves[index];
        const adjacentLeaf = locateLeaf(nextDoc, adjacentEntry.path);
        if (adjacentLeaf === null) {
            continue;
        }
        const adjacentText = leafWordText(adjacentLeaf);
        if (adjacentText === '') {
            continue;
        }
        const edge = backward ? adjacentText.length : 0;
        const range = rangeIn(adjacentText, edge);
        if (range === null || !range.valid) {
            continue;
        }
        const deleted = deleteInlineWordRange(
            nextDoc,
            adjacentEntry.path,
            range.start,
            range.end,
        );
        if (deleted === null) {
            return state;
        }
        const updated = locateLeaf(nextDoc, adjacentEntry.path);
        const updatedHasChildren = updated?.item !== undefined
            && nonEmptyChildLists(updated.item).length > 0;
        if (updated !== null && leafWordText(updated) === '' && !updatedHasChildren) {
            const prune = removeEmptiedBlockPreservingCurrent(
                nextDoc,
                adjacentEntry.path,
                path,
            );
            if (!prune.removed) {
                return state;
            }
            return commitState(
                state,
                nextDoc,
                inlineSelectionAtLeaf(
                    nextDoc,
                    prune.currentPath,
                    offset,
                    insideInlineCode,
                ),
            );
        }
        return commitState(
            state,
            nextDoc,
            inlineSelectionAtLeaf(nextDoc, path, offset, insideInlineCode),
        );
    }
    return state;
}

export function deleteWordBackward(state) {
    return deleteWord(state, 'backward');
}

export function deleteWordForward(state) {
    return deleteWord(state, 'forward');
}

function convertTypedMarkdownTokenAtCaret(inline, caretOffset, insertedValue) {
    if (!/[`*_~|]$/.test(insertedValue)) {
        return null;
    }
    const text = inlineVisibleText(inline);
    let start = Math.max(0, Math.min(caretOffset, text.length));
    while (start > 0 && !/\s/.test(text[start - 1] ?? '')) {
        start--;
    }
    const candidate = text.slice(start, caretOffset);
    if (candidate.length < 2) {
        return null;
    }
    const parsed = parseInlineSource(candidate);
    if (parsed.length === 0) {
        return null;
    }
    const parsedVisible = inlineVisibleText(parsed);
    if (parsedVisible === candidate || parsedVisible === '') {
        return null;
    }
    if (parsed.every((node) => node.type === 'text' || node.type === 'break')) {
        return null;
    }
    const slice = sliceInline(inline, start, caretOffset);
    if (!slice.selected.every((node) => node.type === 'text')) {
        return null;
    }
    if (!slice.selected.some((node) => typeof node.source === 'string'
        && node.source.includes('\\'))) {
        return null;
    }
    if (!isInlineWrapperNode(slice.after[0])) {
        return null;
    }
    const nextInline = [...slice.before, ...parsed, ...slice.after];
    const nextCaretOffset = start + parsedVisible.length;
    const insideCode = inlineCodeEndsAt(parsed, parsedVisible.length);
    return {
        inline: nextInline,
        caretOffset: nextCaretOffset,
        affinity: insideCode ? 'inside-code' : null,
    };
}

function deleteSelectionDocument(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    if (anchorsEqual(ordered.start, ordered.end)) {
        return {selection: createSelection(ordered.start, ordered.start)};
    }
    if (sameLeafPath(ordered.start.path, ordered.end.path)) {
        const leaf = locateLeaf(doc, ordered.start.path);
        if (leaf === null) {
            return null;
        }
        if (leaf.kind === 'code') {
            const content = String(leaf.node.content ?? '');
            const nextContent = content.slice(0, ordered.start.offset) + content.slice(ordered.end.offset);
            setCodeContent(doc, ordered.start.path, nextContent);
            return {selection: selectionAtLeaf(ordered.start.path, ordered.start.offset)};
        }
        const result = deleteInlineRange(
            leaf.node.inline ?? [],
            ordered.start.offset,
            ordered.end.offset,
        );
        setLeafInline(doc, ordered.start.path, result.inline);
        return {selection: selectionAtLeaf(ordered.start.path, result.caretOffset)};
    }
    // Cross-leaf deletion.
    const startLeaf = locateLeaf(doc, ordered.start.path);
    const endLeaf = locateLeaf(doc, ordered.end.path);
    if (startLeaf === null || endLeaf === null) {
        return null;
    }
    if (ordered.start.path[0] === ordered.end.path[0]) {
        return deleteCrossLeavesSameTopBlock(doc, ordered, startLeaf, endLeaf);
    }
    return deleteCrossTopLevelBlocks(doc, ordered, startLeaf, endLeaf);
}

function deleteSelectionPreservingInlineCode(doc, selection) {
    const preserveInsideCode = selectionIntersectsInlineCode(doc, selection);
    const deleted = deleteSelectionDocument(doc, selection);
    if (deleted === null) {
        return null;
    }
    return {
        ...deleted,
        selection: selectionWithInlineCodeAffinity(doc, deleted.selection, preserveInsideCode),
    };
}

function spliceRangeAcrossBlocks(
    doc,
    blocks,
    containerPrefix,
    startRel,
    endRel,
    startOffset,
    endOffset,
) {
    const startIndex = startRel[0];
    const endIndex = endRel[0];
    const prefixBlocks = takeBlocksSide(blocks, startRel, startOffset, 'before');
    const suffixBlocks = takeBlocksSide(blocks, endRel, endOffset, 'after');
    const originalGap = blocks[startIndex]?.gapBefore ?? '\n\n';
    const earlier = blocks.slice(0, startIndex);
    const later = blocks.slice(endIndex + 1);
    const prefixPart = prefixBlocks.slice(startIndex);
    const suffixPart = suffixBlocks.slice(
        0,
        Math.max(0, suffixBlocks.length - later.length),
    );
    const boundaryIndex = startIndex + prefixPart.length;
    const nextBlocks = [...earlier, ...prefixPart, ...suffixPart, ...later];
    if (nextBlocks.length === 0) {
        blocks.splice(0, blocks.length, makeParagraph([], originalGap));
        return {path: [...containerPrefix, 0], offset: 0};
    }
    if (boundaryIndex < nextBlocks.length) {
        nextBlocks[boundaryIndex].gapBefore = prefixPart.length > 0 ? '\n\n' : originalGap;
    }
    blocks.splice(0, blocks.length, ...nextBlocks);
    const lastPrefixIndex = prefixPart.length > 0
        ? startIndex + prefixPart.length - 1
        : startIndex - 1;
    if (lastPrefixIndex >= 0 && lastPrefixIndex < blocks.length) {
        const lastRel = leafPathInBlock(blocks[lastPrefixIndex], [lastPrefixIndex], 'last');
        if (lastRel !== null) {
            const absolutePath = [...containerPrefix, ...lastRel.path];
            const leaf = locateLeaf(doc, absolutePath);
            const end = leafContentLength(leaf);
            return {path: absolutePath, offset: end};
        }
    }
    for (let index = boundaryIndex; index < blocks.length; index++) {
        const firstRel = leafPathInBlock(blocks[index], [index], 'first');
        if (firstRel !== null) {
            return {path: [...containerPrefix, ...firstRel.path], offset: 0};
        }
    }
    return {
        path: [...containerPrefix, Math.min(boundaryIndex, Math.max(0, blocks.length - 1))],
        offset: 0,
    };
}

function deleteCrossTopLevelBlocks(doc, ordered, startLeaf, endLeaf) {
    const startBlockIndex = ordered.start.path[0];
    const endBlockIndex = ordered.end.path[0];
    const blocks = doc.blocks;
    const startBlock = blocks[startBlockIndex];
    const endBlock = blocks[endBlockIndex];
    if (startBlock === undefined || endBlock === undefined) {
        return null;
    }
    if (isInlineBlock(startBlock) && isInlineBlock(endBlock)) {
        const startSlice = sliceInline(
            startBlock.inline ?? [],
            ordered.start.offset,
            inlineVisibleLength(startBlock.inline ?? []),
        );
        const endSlice = sliceInline(endBlock.inline ?? [], 0, ordered.end.offset);
        startBlock.inline = trimBlockBoundaryBreaks(
            mergeInlineAcrossBoundary(startSlice.before, endSlice.after),
        );
        delete startBlock.source;
        blocks.splice(startBlockIndex + 1, endBlockIndex - startBlockIndex);
        return {
            selection: selectionAtLeaf(
                [startBlockIndex],
                Math.min(ordered.start.offset, inlineVisibleLength(startBlock.inline)),
            ),
        };
    }
    const result = spliceRangeAcrossBlocks(
        doc,
        blocks,
        [],
        ordered.start.path,
        ordered.end.path,
        ordered.start.offset,
        ordered.end.offset,
    );
    return {selection: selectionAtLeaf(result.path, result.offset)};
}

function takeBlocksSide(blocks, path, offset, side) {
    const blockIndex = path[0];
    const block = blocks[blockIndex];
    if (block === undefined) {
        return [];
    }
    const outside = side === 'before'
        ? blocks.slice(0, blockIndex)
        : blocks.slice(blockIndex + 1);
    const combine = (partial) => {
        if (partial === null) {
            return [...outside];
        }
        return side === 'before'
            ? [...outside, partial]
            : [partial, ...outside];
    };
    const rest = path.slice(1);
    if (rest.length === 0) {
        if (isInlineBlock(block)) {
            const slice = sliceInline(block.inline ?? [], 0, offset);
            const inline = side === 'before'
                ? trimBlockBoundaryBreaks(dirtyInlineEnd(slice.selected))
                : trimBlockBoundaryBreaks(dirtyInlineStart(slice.after));
            if (inlineVisibleLength(inline) === 0) {
                return combine(null);
            }
            const clone = {...block, inline};
            delete clone.source;
            return combine(clone);
        }
        if (block.type === 'codeBlock') {
            const content = side === 'before'
                ? String(block.content ?? '').slice(0, offset)
                : String(block.content ?? '').slice(offset);
            if (content === '' && (side === 'after' || offset === 0)) {
                return combine(null);
            }
            const clone = {
                ...block,
                content,
                contentLineCount: content === '' ? 0 : content.split('\n').length,
            };
            delete clone.source;
            return combine(clone);
        }
        return combine(block);
    }
    if (rest[0] === 'children' && block.type === 'blockquote') {
        const childPath = [rest[1], ...rest.slice(2)];
        const inner = takeBlocksSide(block.contentDoc.blocks, childPath, offset, side);
        if (inner.length === 0) {
            return combine(null);
        }
        const clone = {
            ...block,
            contentDoc: {...block.contentDoc, blocks: inner},
        };
        delete clone.source;
        return combine(clone);
    }
    if (rest[0] === 'items' && block.type === 'list') {
        const itemIndex = rest[1];
        const item = block.items[itemIndex];
        if (item === undefined) {
            return combine(null);
        }
        const itemRest = rest.slice(2);
        let partialItem = null;
        if (itemRest.length === 0) {
            const slice = sliceInline(item.inline ?? [], 0, offset);
            if (side === 'before') {
                const before = trimBlockBoundaryBreaks(dirtyInlineEnd(slice.selected));
                if (inlineVisibleLength(before) > 0) {
                    partialItem = {...item, inline: before, children: []};
                }
            } else {
                const after = trimBlockBoundaryBreaks(dirtyInlineStart(slice.after));
                if (inlineVisibleLength(after) > 0) {
                    partialItem = {...item, inline: after};
                } else if ((item.children ?? []).length > 0) {
                    partialItem = {...item, inline: [], children: item.children};
                }
            }
        } else if (itemRest[0] === 'lists') {
            const childPath = [itemRest[1], ...itemRest.slice(2)];
            const childPart = takeBlocksSide(item.children, childPath, offset, side);
            if (side === 'before') {
                if (inlineVisibleLength(item.inline ?? []) > 0 || childPart.length > 0) {
                    partialItem = {...item, children: childPart};
                }
            } else if (childPart.length > 0) {
                partialItem = {...item, inline: [], children: childPart};
            }
        }
        const items = side === 'before'
            ? [...block.items.slice(0, itemIndex)]
            : [...block.items.slice(itemIndex + 1)];
        if (partialItem !== null) {
            if (side === 'before') {
                items.push(partialItem);
            } else {
                items.unshift(partialItem);
            }
        }
        if (items.length === 0) {
            return combine(null);
        }
        const clone = {...block, items};
        delete clone.source;
        return combine(clone);
    }
    return combine(block);
}

function trimListSide(list, relPath, side) {
    const itemIndex = relPath[1];
    if (!Number.isInteger(itemIndex) || list.items[itemIndex] === undefined) {
        return;
    }
    const rest = relPath.slice(2);
    if (side === 'after') {
        list.items.splice(itemIndex + 1);
        const item = list.items[itemIndex];
        if (rest.length === 0) {
            item.children = [];
        } else if (rest[0] === 'lists') {
            const childIndex = rest[1];
            item.children.splice(childIndex + 1);
            const childList = item.children[childIndex];
            if (childList !== undefined) {
                trimListSide(childList, rest.slice(2), side);
            }
        }
    } else {
        list.items.splice(0, itemIndex);
        const item = list.items[0];
        if (rest.length === 0) {
            item.inline = [];
        } else if (rest[0] === 'lists') {
            item.inline = [];
            const childIndex = rest[1];
            item.children.splice(0, childIndex);
            const childList = item.children[0];
            if (childList !== undefined) {
                trimListSide(childList, rest.slice(2), side);
            }
        }
    }
    delete list.source;
}

function cleanupTrimmedEndList(list, relPath) {
    if (list.items.length === 0) {
        return;
    }
    const item = list.items[0];
    if (item === undefined) {
        return;
    }
    const rest = relPath.slice(2);
    if (rest.length === 0) {
        const hasChildren = nonEmptyChildLists(item).length > 0;
        if (inlineVisibleLength(item.inline ?? []) === 0 && !hasChildren) {
            list.items.shift();
        }
        return;
    }
    if (rest[0] === 'lists') {
        const childList = item.children[0];
        if (childList !== undefined) {
            cleanupTrimmedEndList(childList, rest.slice(2));
            if ((childList.items ?? []).length === 0) {
                item.children.shift();
            }
        }
        const hasChildren = nonEmptyChildLists(item).length > 0;
        if (inlineVisibleLength(item.inline ?? []) === 0 && !hasChildren) {
            list.items.shift();
        }
    }
}

function deleteInListRange(list, startRel, endRel) {
    const startIndex = startRel[1];
    const endIndex = endRel[1];
    if (!Number.isInteger(startIndex) || !Number.isInteger(endIndex)
        || list.items[startIndex] === undefined || list.items[endIndex] === undefined) {
        return;
    }
    const startRest = startRel.slice(2);
    const endRest = endRel.slice(2);
    if (startIndex < endIndex) {
        const startItem = list.items[startIndex];
        const endItem = list.items[endIndex];
        if (startRest.length === 0) {
            startItem.children = [];
        } else if (startRest[0] === 'lists') {
            const childIndex = startRest[1];
            startItem.children.splice(childIndex + 1);
            const childList = startItem.children[childIndex];
            if (childList !== undefined) {
                trimListSide(childList, startRest.slice(2), 'after');
            }
        }
        endItem.inline = [];
        if (endRest[0] === 'lists') {
            const childIndex = endRest[1];
            endItem.children.splice(0, childIndex);
            const childList = endItem.children[0];
            if (childList !== undefined) {
                trimListSide(childList, endRest.slice(2), 'before');
                cleanupTrimmedEndList(childList, endRest.slice(2));
                if ((childList.items ?? []).length === 0) {
                    endItem.children.shift();
                }
            }
        }
        list.items.splice(startIndex + 1, endIndex - startIndex - 1);
        const remainingChildren = nonEmptyChildLists(endItem);
        if (remainingChildren.length > 0) {
            appendChildListsToItem(startItem, remainingChildren);
        }
        list.items.splice(startIndex + 1, 1);
        delete list.source;
        return;
    }
    if (startIndex === endIndex) {
        const item = list.items[startIndex];
        if (startRest.length === 0) {
            if (endRest[0] !== 'lists') {
                return;
            }
            const childIndex = endRest[1];
            const targetList = item.children[childIndex];
            const laterLists = item.children.slice(childIndex + 1);
            if (targetList !== undefined) {
                trimListSide(targetList, endRest.slice(2), 'before');
                cleanupTrimmedEndList(targetList, endRest.slice(2));
            }
            const keptLists = [];
            if (targetList !== undefined && (targetList.items ?? []).length > 0) {
                keptLists.push(targetList);
            }
            item.children = mergeCompatibleChildLists(item, [...keptLists, ...laterLists]);
            delete list.source;
            return;
        }
        if (startRest[0] === 'lists' && endRest[0] === 'lists') {
            const startChild = startRest[1];
            const endChild = endRest[1];
            if (startChild === endChild) {
                const childList = item.children[startChild];
                if (childList !== undefined) {
                    deleteInListRange(childList, startRest.slice(2), endRest.slice(2));
                }
                delete list.source;
                return;
            }
            if (startChild < endChild) {
                const beforeLists = item.children.slice(0, startChild);
                const laterLists = item.children.slice(endChild + 1);
                const startList = item.children[startChild];
                const endList = item.children[endChild];
                if (startList !== undefined) {
                    trimListSide(startList, startRest.slice(2), 'after');
                }
                if (endList !== undefined) {
                    trimListSide(endList, endRest.slice(2), 'before');
                    cleanupTrimmedEndList(endList, endRest.slice(2));
                }
                const middleLists = [];
                if (startList !== undefined && (startList.items ?? []).length > 0) {
                    middleLists.push(startList);
                }
                if (endList !== undefined && (endList.items ?? []).length > 0) {
                    middleLists.push(endList);
                }
                item.children = mergeCompatibleChildLists(
                    item,
                    [...beforeLists, ...middleLists, ...laterLists],
                );
                delete list.source;
            }
        }
    }
}

function deleteCrossInBlocksRecursive(
    doc,
    blocks,
    containerPrefix,
    startRel,
    endRel,
    startOffset,
    endOffset,
) {
    if (!Array.isArray(startRel) || !Array.isArray(endRel)
        || startRel.length === 0 || endRel.length === 0) {
        return null;
    }
    const startIndex = startRel[0];
    const endIndex = endRel[0];
    if (blocks[startIndex] === undefined || blocks[endIndex] === undefined) {
        return null;
    }
    if (startIndex === endIndex) {
        const block = blocks[startIndex];
        if (block.type === 'blockquote' && block.contentDoc?.blocks !== undefined
            && startRel[1] === 'children' && endRel[1] === 'children') {
            const inner = deleteCrossInBlocksRecursive(
                doc,
                block.contentDoc.blocks,
                [...containerPrefix, startIndex, 'children'],
                startRel.slice(2),
                endRel.slice(2),
                startOffset,
                endOffset,
            );
            if (inner === null) {
                return null;
            }
            delete block.source;
            return inner;
        }
        return null;
    }
    if (startIndex > endIndex) {
        return null;
    }
    return spliceRangeAcrossBlocks(
        doc,
        blocks,
        containerPrefix,
        startRel,
        endRel,
        startOffset,
        endOffset,
    );
}

function selectionAfterEmptiedListStart(doc, startPath, startLeaf) {
    const startItem = startLeaf.item;
    if (startItem === undefined || inlineVisibleLength(startItem.inline ?? []) !== 0) {
        return null;
    }
    const hasChildren = nonEmptyChildLists(startItem).length > 0;
    if (hasChildren) {
        return null;
    }
    const list = startLeaf.list;
    if (list === undefined) {
        return null;
    }
    const index = list.items.indexOf(startItem);
    if (index === -1) {
        return null;
    }
    if (startPath.includes('lists')) {
        list.items.splice(index, 1);
        delete list.source;
        if (list.items.length > 0) {
            const nextIndex = Math.min(index, list.items.length - 1);
            return selectionAtLeaf([...startPath.slice(0, -1), nextIndex], 0);
        }
        const parentItemPath = startPath.slice(0, -4);
        const parentLeaf = locateLeaf(doc, parentItemPath);
        if (parentLeaf === null || parentLeaf.item === undefined) {
            return null;
        }
        parentLeaf.item.children = (parentLeaf.item.children ?? []).filter((child) => (
            child !== list && (child.items ?? []).length > 0
        ));
        delete parentLeaf.list.source;
        return selectionAtLeaf(
            parentItemPath,
            inlineVisibleLength(parentLeaf.item.inline ?? []),
        );
    }
    const emptyItem = {...startItem, inline: [], children: []};
    delete emptyItem.source;
    list.items.splice(index, 1);
    delete list.source;
    if (list.items.length > 0) {
        const nextIndex = Math.min(index, list.items.length - 1);
        return selectionAtLeaf([...startPath.slice(0, -1), nextIndex], 0);
    }
    list.items.push(emptyItem);
    return selectionAtLeaf([...startPath.slice(0, -1), 0], 0);
}

function deleteCrossLeavesSameTopBlock(doc, ordered, startLeaf, endLeaf) {
    const startPath = ordered.start.path;
    const endPath = ordered.end.path;
    const startOffset = ordered.start.offset;
    const endOffset = ordered.end.offset;
    const mergedInline = (startInline, endInline) => trimBlockBoundaryBreaks(
        mergeInlineAcrossBoundary(
            sliceInline(
                startInline,
                startOffset,
                inlineVisibleLength(startInline),
            ).before,
            sliceInline(endInline, 0, endOffset).after,
        ),
    );

    const startContainer = resolveWritableBlockContainer(doc, startPath);
    const endContainer = resolveWritableBlockContainer(doc, endPath);
    if (startLeaf.item !== undefined && endLeaf.item !== undefined
        && startContainer !== null && endContainer !== null
        && startContainer.blocks === endContainer.blocks
        && sameLeafPath(startContainer.prefix, endContainer.prefix)
        && startContainer.relativePath[0] === endContainer.relativePath[0]) {
        const rootIndex = startContainer.relativePath[0];
        const rootList = startContainer.blocks[rootIndex];
        if (rootList !== undefined && rootList.type === 'list') {
            startLeaf.item.inline = mergedInline(
                startLeaf.item.inline ?? [],
                endLeaf.item.inline ?? [],
            );
            endLeaf.item.inline = [];
            deleteSourcesAlongPath(doc, startPath);
            deleteSourcesAlongPath(doc, endPath);
            deleteInListRange(
                rootList,
                startContainer.relativePath.slice(1),
                endContainer.relativePath.slice(1),
            );
            delete rootList.source;
            const prunedSelection = selectionAfterEmptiedListStart(doc, startPath, startLeaf);
            if (prunedSelection !== null) {
                return {selection: prunedSelection};
            }
            return {
                selection: selectionAtLeaf(
                    startPath,
                    Math.min(startOffset, inlineVisibleLength(startLeaf.item.inline)),
                ),
            };
        }
    }

    if (startPath.length === 3 && endPath.length === 3
        && startPath[1] === 'children' && endPath[1] === 'children'
        && startPath[0] === endPath[0]) {
        const quote = doc.blocks[startPath[0]];
        if (quote?.type === 'blockquote' && quote.contentDoc?.blocks !== undefined) {
            const children = quote.contentDoc.blocks;
            const startChild = startPath[2];
            const endChild = endPath[2];
            if (startChild !== endChild) {
                const first = children[startChild];
                const last = children[endChild];
                if (isInlineBlock(first) && isInlineBlock(last)) {
                    first.inline = mergedInline(first.inline ?? [], last.inline ?? []);
                    delete first.source;
                    children.splice(startChild + 1, endChild - startChild);
                    delete quote.source;
                    return {
                        selection: selectionAtLeaf(
                            startPath,
                            Math.min(startOffset, inlineVisibleLength(first.inline)),
                        ),
                    };
                }
            }
        }
    }

    if (startPath[0] === endPath[0]
        && startPath[1] === 'children' && endPath[1] === 'children') {
        const topBlock = doc.blocks[startPath[0]];
        if (topBlock?.type === 'blockquote' && topBlock.contentDoc?.blocks !== undefined) {
            const result = deleteCrossInBlocksRecursive(
                doc,
                topBlock.contentDoc.blocks,
                [startPath[0], 'children'],
                startPath.slice(2),
                endPath.slice(2),
                startOffset,
                endOffset,
            );
            if (result !== null) {
                delete topBlock.source;
                return {selection: selectionAtLeaf(result.path, result.offset)};
            }
        }
    }
    return null;
}

/* ------------------------------------------------------------------ */
/* Block and inline commands                                           */
/* ------------------------------------------------------------------ */


function blockCommandActive(doc, selection, command) {
    let leaf = locateLeaf(doc, selection.anchor.path) ?? locateLeaf(doc, selection.focus.path);
    if (leaf === null) {
        return false;
    }
    switch (command) {
        case 'heading':
            return leaf.block.type === 'heading';
        case 'code-block':
            return leaf.kind === 'code';
        case 'blockquote':
            return pathContainsQuote(leaf.path);
        case 'bullet-list':
        case 'ordered-list': {
            if (leaf.item === undefined) {
                return false;
            }
            const ordered = leaf.list.ordered;
            return command === 'ordered-list' ? ordered : !ordered;
        }
        default:
            return false;
    }
}

function pathContainsQuote(path) {
    return path.includes('children');
}

export function activeFormatting(state) {
    const blockedInline = new Set(state.suppressedInline ?? []);
    const pendingInline = new Set(state.pendingInline ?? []);
    const inline = {};
    for (const command of Object.keys(INLINE_COMMAND_TYPES)) {
        inline[command] = blockedInline.has(command)
            ? false
            : (pendingInline.has(command)
                || selectionHasInlineFormat(state.document, state.selection, command));
    }
    const block = {};
    const blockEscapeActive = state.pendingBlockEscape !== null
        && state.pendingBlockEscape !== undefined;
    for (const command of BLOCK_COMMANDS) {
        block[command] = command === 'horizontal-rule' || blockEscapeActive
            ? false
            : blockCommandActive(state.document, state.selection, command);
    }
    return {inline, block};
}

function selectionHasInlineFormat(doc, selection, command) {
    const ordered = orderedSelection(doc, selection);
    if (anchorsEqual(ordered.start, ordered.end)) {
        const leaf = locateLeaf(doc, ordered.start.path);
        if (!isInlineLeaf(leaf)) {
            return false;
        }
        const wrappers = activeWrappersAtSelection(
            leaf.node.inline ?? [],
            createInlineRangeContext(ordered.start.offset, ordered.end.offset),
            {
                includeLeafEndBoundary: true,
                insideCodeAffinity: ordered.start.affinity === 'inside-code',
            },
        );
        return wrappers.some((wrapper) => INLINE_TYPE_COMMANDS[wrapper.type] === command);
    }
    for (const segment of activeSelectedSegments(doc, selection)) {
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (!isInlineLeaf(leaf)) {
            return false;
        }
        const slice = sliceInline(
            leaf.node.inline ?? [],
            segment.startOffset,
            segment.endOffset,
        );
        if (!inlineNodesCoveredByCommand(slice.selected, command)) {
            return false;
        }
    }
    return true;
}

export function applyCommand(state, command) {
    if (!INLINE_COMMANDS.has(command) && !BLOCK_COMMANDS.has(command)) {
        return state;
    }
    if (INLINE_COMMANDS.has(command)) {
        const collapsed = selectionIsCollapsed(state.selection);
        if (collapsed) {
            const active = selectionHasInlineFormat(state.document, state.selection, command);
            const suppressed = new Set(state.suppressedInline ?? []);
            const pending = new Set(state.pendingInline ?? []);
            if (pending.has(command)) {
                pending.delete(command);
            } else if (active && !suppressed.has(command)) {
                suppressed.add(command);
                pending.delete(command);
            } else {
                suppressed.delete(command);
                pending.add(command);
            }
            return clearTransientState(state, {
                suppressedInline: [...suppressed],
                pendingInline: [...pending],
            });
        }
        return applyInlineCommandAcrossLeaves(state, command);
    }
    return applyBlockCommand(state, command);
}

function applyInlineCommandAcrossLeaves(state, command) {
    const nextDoc = cloneDocument(state.document);
    const segments = activeSelectedSegments(nextDoc, state.selection);
    const cleared = () => clearTransientState(state);
    let blockedByCode = false;
    for (const segment of segments) {
        const leaf = locateLeaf(nextDoc, segment.leaf.path);
        if (leaf === null) {
            continue;
        }
        if (leaf.kind === 'code') {
            if (command !== 'inline-code') {
                blockedByCode = true;
                break;
            }
            continue;
        }
        const inline = leaf.node.inline ?? [];
        const trimmed = trimInlineSelection(inline, segment.startOffset, segment.endOffset);
        if (trimmed.start < trimmed.end
            && inlineCommandConflict(
                inline,
                segment.startOffset,
                segment.endOffset,
                command,
                trimmed,
            )) {
            blockedByCode = true;
            break;
        }
    }
    if (blockedByCode) {
        return cleared();
    }
    let changed = false;
    for (const segment of segments) {
        const leaf = locateLeaf(nextDoc, segment.leaf.path);
        if (!isInlineLeaf(leaf)) {
            continue;
        }
        const result = applyInlineCommandToInline(
            leaf.node.inline ?? [],
            segment.startOffset,
            segment.endOffset,
            command,
        );
        if (!result.changed) {
            continue;
        }
        setLeafInline(nextDoc, segment.leaf.path, result.inline);
        changed = true;
    }
    if (!changed) {
        return cleared();
    }
    return commitState(state, nextDoc, state.selection);
}

function applyBlockCommand(state, command) {
    if (command === 'horizontal-rule') {
        return applyHorizontalRuleCommand(state);
    }
    if (command === 'h1' || command === 'h2' || command === 'h3') {
        command = 'heading';
    }
    const handler = BLOCK_COMMAND_HANDLERS[command];
    if (handler === undefined) {
        return state;
    }
    const nextDoc = cloneDocument(state.document);
    const selection = normalizeSelection(nextDoc, state.selection);
    const result = handler(nextDoc, selection);
    if (result === null) {
        return state;
    }
    return commitState(state, nextDoc, result.selection);
}

function mapOffsetAcrossInlineLines(inline, offset) {
    const lengths = [0];
    for (const node of inline ?? []) {
        if (node.type === 'break') {
            lengths.push(0);
        } else {
            lengths[lengths.length - 1] += inlineNodeVisibleLength(node);
        }
    }
    let remaining = Math.max(0, offset);
    for (let lineIndex = 0; lineIndex < lengths.length; lineIndex++) {
        const lineLength = lengths[lineIndex];
        if (remaining <= lineLength) {
            return {lineIndex, offset: remaining};
        }
        remaining -= lineLength;
        if (lineIndex < lengths.length - 1) {
            if (remaining <= 1) {
                return {lineIndex: lineIndex + 1, offset: 0};
            }
            remaining -= 1;
        }
    }
    const lastIndex = lengths.length - 1;
    return {lineIndex: lastIndex, offset: lengths[lastIndex]};
}

function selectedInlineBlockRange(doc, selection, requireInlineTargets = true) {
    const ordered = orderedSelection(doc, selection);
    const startLeaf = locateLeaf(doc, ordered.start.path);
    const endLeaf = locateLeaf(doc, ordered.end.path);
    if (!isInlineLeaf(startLeaf) || !isInlineLeaf(endLeaf)
        || startLeaf.item !== undefined || endLeaf.item !== undefined
        || !isInlineBlock(startLeaf.block) || !isInlineBlock(endLeaf.block)
        || startLeaf.blocks !== endLeaf.blocks) {
        return null;
    }
    const blocks = startLeaf.blocks;
    const startIndex = startLeaf.blockIndex;
    const endIndex = endLeaf.blockIndex;
    if (startIndex > endIndex) {
        return null;
    }
    const targets = blocks.slice(startIndex, endIndex + 1);
    if (requireInlineTargets && !targets.every(isInlineBlock)) {
        return null;
    }
    return {ordered, startLeaf, endLeaf, blocks, startIndex, endIndex, targets};
}

function extractInlineListSelection(doc, selection, kind) {
    const simpleSelection = tryExtractSimpleBlockSelection(doc, selection, kind);
    if (simpleSelection !== null) {
        return simpleSelection;
    }
    return extractMixedSelectionStartingInline(doc, selection, kind);
}

function setListOrderedness(list, ordered) {
    list.ordered = ordered;
    list.items.forEach((item, index) => {
        item.ordered = ordered;
        item.marker = ordered ? `${index + 1}.` : '-';
        item.markerSpacing = ' ';
    });
    delete list.source;
    return list;
}

function applyHeadingCommand(doc, selection) {
    const range = selectedInlineBlockRange(doc, selection);
    if (range === null) {
        return null;
    }
    const {ordered, blocks, startIndex, endIndex, targets} = range;
    const allHeadings = targets.every((block) => block.type === 'heading');
    const entries = [];
    const replacement = [];
    for (let oldIndex = startIndex; oldIndex <= endIndex; oldIndex++) {
        const block = blocks[oldIndex];
        let newBlocks;
        let lineInfo = null;
        if (allHeadings) {
            block.type = 'paragraph';
            block.inline = block.inline ?? [];
            delete block.marker;
            delete block.level;
            delete block.spacing;
            delete block.leading;
            delete block.source;
            newBlocks = [block];
        } else if (block.type !== 'heading') {
            const inline = block.inline ?? [];
            const lines = splitInlineIntoLines(inline);
            const heading = {
                type: 'heading',
                level: 1,
                marker: '#',
                spacing: ' ',
                leading: '',
                inline: lines[0],
            };
            if (block.gapBefore !== undefined) {
                heading.gapBefore = block.gapBefore;
            }
            newBlocks = [heading];
            for (let lineIndex = 1; lineIndex < lines.length; lineIndex++) {
                const paragraph = makeParagraph(lines[lineIndex], '\n\n');
                newBlocks.push(paragraph);
            }
            if (lines.length > 1) {
                lineInfo = {inline, lineCount: lines.length};
            }
        } else {
            newBlocks = [block];
        }
        entries.push({
            oldIndex,
            newStartRelative: replacement.length,
            newBlocks,
            lineInfo,
        });
        replacement.push(...newBlocks);
    }
    const originalCount = endIndex - startIndex + 1;
    const delta = replacement.length - originalCount;
    const basePath = ordered.start.path.slice(0, -1);
    deleteSourcesAlongPath(doc, ordered.start.path);
    if (endIndex !== startIndex) {
        deleteSourcesAlongPath(doc, ordered.end.path);
    }
    blocks.splice(startIndex, originalCount, ...replacement);
    const mapAnchor = (anchor) => {
        if (!Array.isArray(anchor.path) || anchor.path.length === 0) {
            return createAnchor(anchor.path, anchor.offset);
        }
        const blockIndex = anchor.path[anchor.path.length - 1];
        if (!sameLeafPath(anchor.path.slice(0, -1), basePath)) {
            return createAnchor(anchor.path, anchor.offset);
        }
        const entry = entries.find((candidate) => candidate.oldIndex === blockIndex);
        if (entry !== undefined) {
            let relativeBlock = 0;
            let offset = anchor.offset;
            if (entry.lineInfo !== null) {
                const mapped = mapOffsetAcrossInlineLines(entry.lineInfo.inline, anchor.offset);
                relativeBlock = Math.min(mapped.lineIndex, entry.newBlocks.length - 1);
                offset = mapped.offset;
            }
            return createAnchor(
                [...basePath, startIndex + entry.newStartRelative + relativeBlock],
                offset,
            );
        }
        if (blockIndex > endIndex) {
            return createAnchor(
                [...basePath, blockIndex + delta],
                anchor.offset,
            );
        }
        return createAnchor(anchor.path, anchor.offset);
    };
    return {
        selection: createSelection(
            mapAnchor(selection.anchor),
            mapAnchor(selection.focus),
        ),
    };
}

function findListItemLeafPath(doc, targetItem) {
    const visitList = (list, listPath) => {
        const items = list?.items ?? [];
        for (let itemIndex = 0; itemIndex < items.length; itemIndex++) {
            const item = items[itemIndex];
            const itemPath = [...listPath, 'items', itemIndex];
            if (item === targetItem) {
                return itemPath;
            }
            const children = item.children ?? [];
            for (let childIndex = 0; childIndex < children.length; childIndex++) {
                const found = visitList(
                    children[childIndex],
                    [...itemPath, 'lists', childIndex],
                );
                if (found !== null) {
                    return found;
                }
            }
        }
        return null;
    };
    const visitBlocks = (blocks, basePath) => {
        for (let blockIndex = 0; blockIndex < (blocks ?? []).length; blockIndex++) {
            const block = blocks[blockIndex];
            const blockPath = [...basePath, blockIndex];
            if (block?.type === 'list') {
                const found = visitList(block, blockPath);
                if (found !== null) {
                    return found;
                }
            } else if (block?.type === 'blockquote' && block.contentDoc?.blocks !== undefined) {
                const found = visitBlocks(block.contentDoc.blocks, [...blockPath, 'children']);
                if (found !== null) {
                    return found;
                }
            }
        }
        return null;
    };
    return visitBlocks(doc?.blocks ?? [], []);
}

function parentListItemForLeafPath(doc, leafPath) {
    if (!Array.isArray(leafPath) || leafPath.length < 4
        || leafPath[leafPath.length - 4] !== 'lists') {
        return null;
    }
    const parentLeaf = locateLeaf(doc, leafPath.slice(0, -4));
    return parentLeaf?.item ?? null;
}

function reconcileOrderedListConversions(doc, changedLists, listLeafPaths) {
    const affectedParentItems = [];
    const invalidationPaths = [];
    for (const list of changedLists) {
        const leafPath = listLeafPaths.get(list);
        if (leafPath === undefined) {
            continue;
        }
        invalidationPaths.push(leafPath);
        const parentItem = parentListItemForLeafPath(doc, leafPath);
        if (parentItem !== null && !affectedParentItems.includes(parentItem)) {
            affectedParentItems.push(parentItem);
        }
    }
    for (const leafPath of invalidationPaths) {
        deleteSourcesAlongPath(doc, leafPath);
    }
    for (const parentItem of affectedParentItems) {
        const previous = parentItem.children ?? [];
        const merged = mergeCompatibleChildLists(parentItem, previous);
        if (merged.length !== previous.length
            || merged.some((child, index) => child !== previous[index])) {
            parentItem.children = merged;
        }
    }
}

function mapSelectionAfterListChildMerge(doc, selection, anchorItem, focusItem) {
    const mapAnchor = (anchor, item) => {
        if (item === null || item === undefined) {
            return createAnchor(anchor.path, anchor.offset);
        }
        const path = findListItemLeafPath(doc, item);
        return path === null
            ? createAnchor(anchor.path, anchor.offset)
            : createAnchor(path, anchor.offset);
    };
    return createSelection(
        mapAnchor(selection.anchor, anchorItem),
        mapAnchor(selection.focus, focusItem),
    );
}

function applyListCommand(doc, selection, ordered) {
    const orderedRange = orderedSelection(doc, selection);
    const startLeaf = locateLeaf(doc, orderedRange.start.path);
    if (startLeaf === null) {
        return null;
    }
    if (startLeaf.item !== undefined && selectionOnlyListItems(doc, selection)) {
        const anchorItem = locateLeaf(doc, selection.anchor.path)?.item ?? null;
        const focusItem = locateLeaf(doc, selection.focus.path)?.item ?? null;
        const {selected} = selectionLeavesInRange(doc, selection);
        const lists = [];
        const listLeafPaths = new Map();
        for (const segment of selected) {
            const segmentLeaf = locateLeaf(doc, segment.leaf.path);
            if (segmentLeaf?.item !== undefined && !lists.includes(segmentLeaf.list)) {
                lists.push(segmentLeaf.list);
                listLeafPaths.set(segmentLeaf.list, segmentLeaf.path);
            }
        }
        if (lists.length === 0) {
            lists.push(startLeaf.list);
            listLeafPaths.set(startLeaf.list, startLeaf.path);
        }
        if (lists.length > 1) {
            const changedLists = lists
                .filter((list) => list.ordered !== ordered)
                .map((list) => setListOrderedness(list, ordered));
            if (changedLists.length === 0) {
                return {selection};
            }
            reconcileOrderedListConversions(doc, changedLists, listLeafPaths);
            return {
                selection: mapSelectionAfterListChildMerge(doc, selection, anchorItem, focusItem),
            };
        }
        const list = lists[0];
        if (list.ordered === ordered) {
            // Toggle off when the targeted list block is not nested inside an item.
            if (startLeaf.path.includes('lists')) {
                return {selection};
            }
            const replacement = [];
            let selectedParagraphIndex = -1;
            let selectedOffset = 0;
            list.items.forEach((item, itemIndex) => {
                const paragraph = makeParagraph(item.inline ?? []);
                paragraph.gapBefore = replacement.length === 0
                    ? (list.gapBefore ?? '\n\n')
                    : '\n\n';
                if (itemIndex === startLeaf.itemIndex) {
                    selectedParagraphIndex = replacement.length;
                    selectedOffset = Math.min(
                        orderedRange.start.offset,
                        inlineVisibleLength(paragraph.inline ?? []),
                    );
                }
                replacement.push(paragraph);
                for (const childList of nonEmptyChildLists(item)) {
                    delete childList.source;
                    childList.gapBefore = '\n\n';
                    replacement.push(childList);
                }
            });
            if (replacement.length > 0) {
                deleteSourcesAlongPath(doc, startLeaf.path);
                startLeaf.blocks.splice(startLeaf.blockIndex, 1, ...replacement);
            }
            const selectedIndex = selectedParagraphIndex >= 0
                ? selectedParagraphIndex
                : startLeaf.blockIndex;
            return {
                selection: selectionAtLeaf(
                    [...startLeaf.path.slice(0, -3), startLeaf.blockIndex + selectedIndex],
                    selectedOffset,
                ),
            };
        }
        setListOrderedness(list, ordered);
        reconcileOrderedListConversions(doc, [list], listLeafPaths);
        return {
            selection: mapSelectionAfterListChildMerge(doc, selection, anchorItem, focusItem),
        };
    }
    if (!isInlineLeaf(startLeaf)) {
        return null;
    }
    const listKind = ordered ? 'ordered-list' : 'bullet-list';
    if (startLeaf.item !== undefined) {
        return extractListSelectionToBlock(doc, selection, startLeaf, listKind);
    }
    if (selectionIncludesInlineListItem(doc, selection)) {
        return extractInlineListSelection(doc, selection, listKind);
    }
    const partialSelection = applyPartialParagraphListConversion(doc, selection, ordered);
    if (partialSelection !== null) {
        return partialSelection;
    }
    const range = selectedInlineBlockRange(doc, selection);
    if (range === null) {
        return null;
    }
    const {blocks, startIndex, targets: targetBlocks} = range;
    const list = makeListBlock(
        ordered,
        targetBlocks.map((block, index) => makeListItem(
            ordered,
            ordered ? `${index + 1}.` : '-',
            block.inline ?? [],
        )),
        targetBlocks[0].gapBefore ?? '\n\n',
    );
    blocks.splice(startIndex, targetBlocks.length, list);
    const firstOffset = orderedRange.start.offset;
    return {
        selection: selectionAtLeaf(
            [...orderedRange.start.path.slice(0, -1), startIndex, 'items', 0],
            firstOffset,
        ),
    };
}

function applyBlockquoteCommand(doc, selection) {
    const orderedRange = orderedSelection(doc, selection);
    const leaf = locateLeaf(doc, orderedRange.start.path);
    if (leaf === null) {
        return null;
    }
    if (pathContainsQuote(leaf.path)) {
        // Unwrap top-level blockquote children.
        const quoteIndex = leaf.path[0];
        const quote = doc.blocks[quoteIndex];
        if (quote?.type !== 'blockquote') {
            return null;
        }
        const children = quote.contentDoc.blocks;
        if (children.length === 0) {
            return null;
        }
        children.forEach((child, index) => {
            child.gapBefore = index === 0 ? (quote.gapBefore ?? '\n\n') : '\n\n';
            delete child.source;
        });
        doc.blocks.splice(quoteIndex, 1, ...children);
        const childIndex = leaf.path[1] === 'children' ? leaf.path[2] : 0;
        const oldRest = leaf.path.slice(3);
        const newPath = [quoteIndex + childIndex, ...oldRest];
        return {selection: selectionAtLeaf(newPath, orderedRange.start.offset)};
    }
    if (leaf.item !== undefined) {
        return extractListSelectionToBlock(doc, selection, leaf, 'blockquote');
    }
    if (!isInlineLeaf(leaf) || (leaf.block.type !== 'paragraph' && leaf.block.type !== 'heading'
        && leaf.block.type !== 'subtext')) {
        return null;
    }
    if (selectionIncludesInlineListItem(doc, selection)) {
        return extractInlineListSelection(doc, selection, 'blockquote');
    }
    const range = selectedInlineBlockRange(doc, selection, false);
    if (range === null) {
        return null;
    }
    const {blocks, startIndex, endIndex} = range;
    const firstGap = blocks[startIndex]?.gapBefore ?? '\n\n';
    const moved = blocks.splice(startIndex, endIndex - startIndex + 1);
    moved.forEach((block, index) => {
        block.gapBefore = index === 0 ? '' : '\n\n';
    });
    const quote = {
        type: 'blockquote',
        kind: 'single',
        leading: '',
        markerPrefix: '> ',
        contentDoc: {
            type: 'document',
            blocks: moved,
            prefix: '',
            suffix: '',
        },
        gapBefore: firstGap,
    };
    blocks.splice(startIndex, 0, quote);
    ensureTrailingParagraphAfter(doc, startIndex);
    const newPath = [
        ...orderedRange.start.path.slice(0, -1),
        startIndex,
        'children',
        0,
    ];
    return {selection: selectionAtLeaf(newPath, orderedRange.start.offset)};
}

function inlineNodesFromPlainText(text) {
    return String(text).split('\n').flatMap((line, index) => [
        ...(index > 0 ? [{type: 'break', kind: 'soft', source: '\n'}] : []),
        ...(line !== '' ? [{type: 'text', text: line}] : []),
    ]);
}

function trimVisibleTextEdges(text) {
    const value = String(text ?? '');
    let start = 0;
    let end = value.length;
    while (start < end && /\s/.test(value[start])) {
        start++;
    }
    while (end > start && /\s/.test(value[end - 1])) {
        end--;
    }
    return value.slice(start, end);
}

function extractSelectedInlineParts(doc, selection) {
    const rawParts = [];
    for (const segment of activeSelectedSegments(doc, selection)) {
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (leaf === null) {
            continue;
        }
        if (leaf.kind === 'code') {
            rawParts.push(leafTextSlice(leaf, segment.startOffset, segment.endOffset));
        } else {
            const slice = sliceInline(leaf.node.inline ?? [], segment.startOffset, segment.endOffset);
            rawParts.push(inlineVisibleText(slice.selected));
        }
    }
    return rawParts.length > 1 ? rawParts.map(trimVisibleTextEdges) : rawParts;
}

function createGeneratedSelectionBlock(kind, parts) {
    const text = parts.join('\n');
    if (kind === 'blockquote') {
        const childBlocks = text.split('\n').map((line, lineIndex) => makeParagraph(
            line === '' ? [] : [{type: 'text', text: line}],
            lineIndex === 0 ? '' : '\n\n',
        ));
        return {
            type: 'blockquote',
            kind: 'single',
            leading: '',
            markerPrefix: '> ',
            contentDoc: {
                type: 'document',
                blocks: childBlocks,
                prefix: '',
                suffix: '',
            },
        };
    }
    if (isListKind(kind)) {
        const ordered = kind === 'ordered-list';
        const items = (parts.length > 0 ? parts : ['']).map((part, index) => (
            makeListItem(
                ordered,
                ordered ? `${index + 1}.` : '-',
                part === '' ? [] : inlineNodesFromPlainText(part),
            )
        ));
        return makeListBlock(ordered, items);
    }
    return makeCodeBlock(text);
}

function selectionResultForGeneratedBlock(doc, block, kind) {
    const path = findBlockPathInDocument(doc, block);
    if (path === null) {
        return selectionAtLeaf([0], 0);
    }
    if (kind === 'blockquote') {
        return selectionAtLeaf([...path, 'children', 0], 0);
    }
    if (isListKind(kind)) {
        const item = (block.items ?? [])[0];
        const offset = inlineVisibleLength(item?.inline ?? []);
        return selectionAtLeaf([...path, 'items', 0], offset);
    }
    return selectionAtLeaf(path, String(block.content ?? '').length);
}

function findBlockPathInDocument(doc, target, blocks = doc.blocks, prefix = []) {
    for (let index = 0; index < (blocks ?? []).length; index++) {
        const block = blocks[index];
        if (block === target) {
            return [...prefix, index];
        }
        if (block?.type === 'blockquote' && block.contentDoc?.blocks !== undefined) {
            const found = findBlockPathInDocument(
                doc,
                target,
                block.contentDoc.blocks,
                [...prefix, index, 'children'],
            );
            if (found !== null) {
                return found;
            }
        }
    }
    return null;
}

function applyCodeBlockCommand(doc, selection) {
    const orderedRange = orderedSelection(doc, selection);
    const leaf = locateLeaf(doc, orderedRange.start.path);
    if (leaf === null) {
        return null;
    }
    if (leaf.kind === 'code') {
        deleteSourcesAlongPath(doc, orderedRange.start.path);
        const paragraphs = String(leaf.node.content ?? '').split('\n').map(
            (line) => makeParagraph(line === '' ? [] : [{type: 'text', text: line}]),
        );
        leaf.blocks.splice(leaf.blockIndex, 1, ...paragraphs);
        return {
            selection: selectionAtLeaf(
                [...orderedRange.start.path.slice(0, -1), leaf.blockIndex],
                0,
            ),
        };
    }
    if (leaf.item !== undefined) {
        return extractListSelectionToBlock(doc, selection, leaf, 'code-block');
    }
    if (!isInlineLeaf(leaf)) {
        return null;
    }
    if (selectionIncludesInlineListItem(doc, selection)) {
        return extractInlineListSelection(doc, selection, 'code-block');
    }
    const range = selectedInlineBlockRange(doc, selection);
    if (range === null) {
        return null;
    }
    const {blocks, startIndex, endIndex, targets} = range;
    const content = targets
        .map((block) => inlineVisibleText(block.inline ?? []))
        .join('\n');
    const codeBlock = makeCodeBlock(content, {
        gapBefore: blocks[startIndex].gapBefore ?? '\n\n',
    });
    deleteSourcesAlongPath(doc, orderedRange.start.path);
    blocks.splice(startIndex, endIndex - startIndex + 1, codeBlock);
    ensureTrailingParagraphAfter(doc, startIndex, blocks);
    return {
        selection: selectionAtLeaf(
            [...orderedRange.start.path.slice(0, -1), startIndex],
            content.length,
        ),
    };
}

function pruneEmptyChildLists(list) {
    let changed = false;
    for (const item of list.items ?? []) {
        const previousChildren = item.children ?? [];
        const remaining = previousChildren.filter((child) => {
            const childChanged = pruneEmptyChildLists(child);
            const empty = (child.items ?? []).length === 0;
            if (childChanged || empty) {
                changed = true;
                delete child.source;
            }
            return !empty;
        });
        if (remaining.length !== previousChildren.length) {
            item.children = remaining;
            changed = true;
        }
    }
    if (changed) delete list.source;
    return changed;
}

function pruneEmptyListBlocks(blocks) {
    let changed = false;
    for (let index = blocks.length - 1; index >= 0; index--) {
        const block = blocks[index];
        if (block?.type === 'list') {
            const nestedChanged = pruneEmptyChildLists(block);
            if ((block.items ?? []).length === 0) {
                blocks.splice(index, 1);
                changed = true;
            } else if (nestedChanged) {
                changed = true;
            }
        } else if (block?.type === 'blockquote' && block.contentDoc?.blocks !== undefined) {
            const innerChanged = pruneEmptyListBlocks(block.contentDoc.blocks);
            if (innerChanged) {
                delete block.source;
                if (block.contentDoc.blocks.length === 0) {
                    block.contentDoc.blocks.push(createEmptyParagraph());
                }
                changed = true;
            }
        }
    }
    return changed;
}

function removeBlockByPath(doc, path) {
    if (!Array.isArray(path) || path.length === 0 || path.length % 2 === 0) {
        return false;
    }
    const indices = [path[0]];
    for (let pos = 1; pos < path.length; pos += 2) {
        if (path[pos] !== 'children' || !Number.isInteger(path[pos + 1])) {
            return false;
        }
        indices.push(path[pos + 1]);
    }
    const stack = [];
    let blocks = doc.blocks;
    for (let depth = 0; depth < indices.length; depth++) {
        const index = indices[depth];
        const block = blocks[index];
        if (block === undefined) {
            return false;
        }
        if (depth === indices.length - 1) {
            blocks.splice(index, 1);
            while (blocks.length === 0 && stack.length > 0) {
                const parent = stack.pop();
                parent.blocks.splice(parent.index, 1);
                blocks = parent.blocks;
            }
            for (const ancestor of stack) {
                delete ancestor.block.source;
            }
            return true;
        }
        if (block.type !== 'blockquote' || block.contentDoc?.blocks === undefined) {
            return false;
        }
        stack.push({blocks, index, block});
        blocks = block.contentDoc.blocks;
    }
    return false;
}

function listItemChainForPath(container, path) {
    if (!Array.isArray(path) || path.length < 3) {
        return null;
    }
    const relative = path.slice(container.prefix.length);
    if (relative.length < 3 || relative[1] !== 'items'
        || typeof relative[0] !== 'number' || typeof relative[2] !== 'number') {
        return null;
    }
    let list = container.blocks[relative[0]];
    if (list === undefined || list.type !== 'list') {
        return null;
    }
    const chain = [];
    let position = 1;
    while (position < relative.length) {
        if (relative[position] !== 'items'
            || typeof relative[position + 1] !== 'number') {
            return null;
        }
        const itemIndex = relative[position + 1];
        const item = list.items?.[itemIndex];
        if (item === undefined) {
            return null;
        }
        const entry = {
            list,
            item,
            itemIndex,
            itemsSnapshot: [...(list.items ?? [])],
        };
        chain.push(entry);
        position += 2;
        if (position >= relative.length) {
            break;
        }
        if (relative[position] !== 'lists'
            || typeof relative[position + 1] !== 'number') {
            return null;
        }
        const childListIndex = relative[position + 1];
        const childList = item.children?.[childListIndex];
        if (childList === undefined || childList.type !== 'list') {
            return null;
        }
        entry.childListIndex = childListIndex;
        list = childList;
        position += 2;
    }
    return chain;
}

function extractedListItemPiece(item, inline, children) {
    const piece = {...item, inline, children};
    delete piece.source;
    return piece;
}

function extractedListBlock(list, items) {
    const block = {
        type: 'list',
        ordered: list.ordered,
        items,
    };
    delete block.source;
    return block;
}

function detachItemsAfter(list, snapshot, itemIndex, excluded = null) {
    const current = new Set(list.items ?? []);
    const later = (snapshot ?? []).slice(itemIndex + 1)
        .filter((item) => item !== excluded && current.has(item));
    if (later.length > 0) {
        const moved = new Set(later);
        list.items = list.items.filter((item) => !moved.has(item));
    }
    return later;
}

function buildListSelectionPrefix(chain, level, startOffset) {
    const entry = chain[level];
    if (level === chain.length - 1) {
        const inline = entry.item.inline ?? [];
        const beforeInline = startOffset > 0
            ? trimInlineWhitespaceEdges(sliceInline(inline, 0, startOffset).selected)
            : [];
        if (inlineVisibleLength(beforeInline) === 0) {
            return null;
        }
        return extractedListItemPiece(entry.item, beforeInline, []);
    }
    const childEntry = chain[level + 1];
    const childList = childEntry.list;
    const prefixItems = childList.items.slice(0, childEntry.itemIndex);
    const childPrefix = buildListSelectionPrefix(chain, level + 1, startOffset);
    if (childPrefix !== null) {
        prefixItems.push(childPrefix);
    }
    const childLists = entry.item.children ?? [];
    const childListIndex = entry.childListIndex;
    const children = nonEmptyListSlice(childLists, 0, childListIndex);
    if (prefixItems.length > 0) {
        children.push(extractedListBlock(childList, prefixItems));
    }
    const inline = entry.item.inline ?? [];
    if (inlineVisibleLength(inline) === 0 && children.length === 0) {
        return null;
    }
    return extractedListItemPiece(entry.item, inline, children);
}

function listItemSuffixBlocks(entry, endOffset, includeSiblings) {
    const inline = entry.item.inline ?? [];
    const inlineLength = inlineVisibleLength(inline);
    const items = [];
    if (endOffset < inlineLength) {
        const afterInline = trimInlineWhitespaceEdges(
            sliceInline(inline, endOffset, inlineLength).selected,
        );
        if (inlineVisibleLength(afterInline) > 0) {
            items.push(extractedListItemPiece(
                entry.item,
                afterInline,
                entry.item.children ?? [],
            ));
        }
    }
    if (includeSiblings) {
        items.push(...entry.list.items.slice(entry.itemIndex + 1));
    }
    return items.length > 0
        ? [extractedListBlock(entry.list, items)]
        : nonEmptyChildLists(entry.item);
}

function buildListSelectionSuffixBlocks(chain, level, endOffset) {
    const entry = chain[level];
    if (level === chain.length - 1) {
        return listItemSuffixBlocks(entry, endOffset, false);
    }
    const blocks = buildListSelectionSuffixBlocks(chain, level + 1, endOffset);
    const childEntry = chain[level + 1];
    const childList = childEntry.list;
    const laterSiblings = childList.items.slice(childEntry.itemIndex + 1);
    if (laterSiblings.length > 0) {
        blocks.push(extractedListBlock(childList, laterSiblings));
    }
    const childLists = entry.item.children ?? [];
    blocks.push(...nonEmptyListSlice(childLists, entry.childListIndex + 1));
    return blocks;
}

function buildNestedChainResidual(chain, afterChildBlocks, mutate) {
    let residualRootItem = null;
    for (let level = chain.length - 2; level >= 0; level--) {
        const entry = chain[level];
        const parentItem = entry.item;
        const parentList = entry.list;
        const childLists = parentItem.children ?? [];
        const childListIndex = entry.childListIndex;
        const hasChildListIndex = typeof childListIndex === 'number' && childListIndex >= 0;
        const laterChildLists = hasChildListIndex
            ? nonEmptyListSlice(childLists, childListIndex + 1)
            : [];
        if (mutate && hasChildListIndex) {
            parentItem.children = childLists.slice(0, childListIndex + 1);
        }
        const residualChildren = [...afterChildBlocks, ...laterChildLists];
        const residualItem = residualChildren.length > 0
            ? extractedListItemPiece(parentItem, [], residualChildren)
            : null;
        if (level === 0) {
            residualRootItem = residualItem;
            break;
        }
        let laterSiblings = [];
        const parentIndex = parentList.items.indexOf(parentItem);
        if (parentIndex !== -1) {
            laterSiblings = parentList.items.slice(parentIndex + 1);
            if (mutate && laterSiblings.length > 0) {
                parentList.items.splice(parentIndex + 1);
            }
        }
        const afterListItems = [];
        if (residualItem !== null) {
            afterListItems.push(residualItem);
        }
        afterListItems.push(...laterSiblings);
        afterChildBlocks = afterListItems.length > 0
            ? [extractedListBlock(parentList, afterListItems)]
            : [];
    }
    return residualRootItem;
}

function isSimpleTopLevelListItemLeaf(leaf) {
    if (leaf === null || leaf === undefined || leaf.item === undefined) {
        return false;
    }
    const path = leaf.path;
    if (!Array.isArray(path) || path.length !== 3
        || path[1] !== 'items' || typeof path[2] !== 'number') {
        return false;
    }
    return nonEmptyChildLists(leaf.item).length === 0;
}

function isInlineListItemLeaf(leaf) {
    return leaf?.item !== undefined && isInlineLeaf(leaf);
}

function selectionOnlyListItems(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    if (anchorsEqual(ordered.start, ordered.end)) {
        return isInlineListItemLeaf(locateLeaf(doc, ordered.start.path));
    }
    const {selected} = selectionLeavesInRange(doc, selection);
    const active = selected.filter((segment) => segment.startOffset < segment.endOffset);
    const considered = active.length > 0 ? active : selected;
    return considered.length > 0
        && considered.every((segment) => (
            isInlineListItemLeaf(locateLeaf(doc, segment.leaf.path))
        ));
}

function selectionIncludesInlineListItem(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    if (anchorsEqual(ordered.start, ordered.end)) {
        const leaf = locateLeaf(doc, ordered.start.path);
        return leaf?.item !== undefined && isInlineLeaf(leaf);
    }
    return activeSelectedSegments(doc, selection).some((segment) => (
        isInlineListItemLeaf(locateLeaf(doc, segment.leaf.path))
    ));
}

function blockquoteAncestorsForPath(doc, path) {
    const chain = pathFrameChain(doc, path);
    if (chain === null) {
        return [];
    }
    return chain.frames
        .map((frame) => frame.block)
        .filter((block) => block?.type === 'blockquote');
}

function compareBlockPaths(first, second) {
    const length = Math.max(first.length, second.length);
    for (let index = 0; index < length; index++) {
        const left = first[index];
        const right = second[index];
        if (left === right) {
            continue;
        }
        if (left === undefined) {
            return -1;
        }
        if (right === undefined) {
            return 1;
        }
        if (typeof left === 'number' && typeof right === 'number') {
            return left < right ? -1 : 1;
        }
        const leftText = String(left);
        const rightText = String(right);
        if (leftText === rightText) {
            continue;
        }
        return leftText < rightText ? -1 : 1;
    }
    return first.length - second.length;
}

function collectInlineSelectionRecords(doc, selection) {
    if (selectionIsCollapsed(selection)) {
        return null;
    }
    const segments = activeSelectedSegments(doc, selection);
    if (segments.length === 0) {
        return null;
    }
    const records = [];
    for (const segment of segments) {
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (!isInlineLeaf(leaf)) {
            return null;
        }
        const slice = sliceInline(
            leaf.node.inline ?? [],
            segment.startOffset,
            segment.endOffset,
        );
        records.push({
            leaf,
            segment,
            before: trimInlineWhitespaceEdges(slice.before),
            after: trimInlineWhitespaceEdges(slice.after),
            selectedRaw: inlineVisibleText(slice.selected),
            itemIndex: leaf.itemIndex,
        });
    }
    const multi = records.length > 1;
    for (const record of records) {
        record.selectedText = multi
            ? trimVisibleTextEdges(record.selectedRaw)
            : record.selectedRaw;
    }
    return records;
}

function appendTrailingParagraphAfterGenerated(blocks, generated) {
    const index = blocks.indexOf(generated);
    if (index === -1) return;
    const following = blocks.slice(index + 1)
        .filter((block) => !(block?.type === 'list' && (block.items ?? []).length === 0));
    if (following.length === 0) {
        blocks.splice(index + 1, 0, makeParagraph([], '\n\n'));
    }
}

function tryExtractSimpleBlockSelection(doc, selection, kind) {
    const records = collectInlineSelectionRecords(doc, selection);
    if (records === null) {
        return null;
    }
    const listRecords = records.filter((record) => record.leaf.item !== undefined);
    if (listRecords.length === 0
        || !listRecords.every((record) => isSimpleTopLevelListItemLeaf(record.leaf))) {
        return null;
    }
    const first = records[0];
    const last = records[records.length - 1];
    for (const record of records) {
        record.container = record.leaf.item !== undefined
            ? {
                blocks: record.leaf.blocks,
                block: record.leaf.list,
                path: record.leaf.path.slice(0, record.leaf.path.indexOf('items')),
            }
            : {
                blocks: record.leaf.blocks,
                block: record.leaf.block,
                path: [...record.leaf.path],
            };
    }
    const anchor = first.container;
    const originalGap = anchor.block.gapBefore ?? '\n\n';
    const beforeNodes = [];
    if (first.leaf.item !== undefined) {
        const list = first.leaf.list;
        const beforeItems = list.items.slice(0, first.itemIndex);
        if (inlineVisibleLength(first.before) > 0) {
            beforeItems.push(extractedListItemPiece(first.leaf.item, first.before, []));
        }
        if (beforeItems.length > 0) {
            beforeNodes.push(makeListBlock(list.ordered, beforeItems, originalGap));
        }
    } else if (inlineVisibleLength(first.before) > 0) {
        const paragraph = makeParagraph(first.before, originalGap);
        beforeNodes.push(paragraph);
    }
    const afterNodes = [];
    if (last.leaf.item !== undefined) {
        const list = last.leaf.list;
        const afterItems = [];
        if (inlineVisibleLength(last.after) > 0) {
            afterItems.push(extractedListItemPiece(last.leaf.item, last.after, []));
        }
        afterItems.push(...list.items.slice(last.itemIndex + 1));
        if (afterItems.length > 0) {
            afterNodes.push(makeListBlock(list.ordered, afterItems, '\n\n'));
        }
    } else if (inlineVisibleLength(last.after) > 0) {
        const paragraph = makeParagraph(last.after, '\n\n');
        afterNodes.push(paragraph);
    }
    const parts = records.map((record) => record.selectedText);
    const generated = createGeneratedSelectionBlock(kind, parts);
    generated.gapBefore = beforeNodes.length > 0 ? '\n\n' : originalGap;
    const removalContainers = records
        .map((record) => record.container)
        .filter((container, index, list) => (
            container.block !== anchor.block
            && list.findIndex((candidate) => candidate.block === container.block) === index
        ));
    removalContainers.sort(
        (firstContainer, secondContainer) => compareBlockPaths(
            secondContainer.path,
            firstContainer.path,
        ),
    );
    for (const container of removalContainers) {
        removeBlockByPath(doc, container.path);
    }
    const anchorIndex = anchor.blocks.indexOf(anchor.block);
    if (anchorIndex === -1) {
        return null;
    }
    const finalNodes = [...beforeNodes, generated, ...afterNodes];
    anchor.blocks.splice(anchorIndex, 1, ...finalNodes);
    pruneEmptyListBlocks(doc.blocks ?? []);
    if (!isListKind(kind) && afterNodes.length === 0) {
        appendTrailingParagraphAfterGenerated(anchor.blocks, generated);
    }
    return {
        selection: selectionResultForGeneratedBlock(doc, generated, kind),
    };
}

function partialItemEdges(item, startOffset, endOffset, sliceBefore, sliceAfter) {
    const inlineLength = inlineVisibleLength(item.inline ?? []);
    const beforeInline = startOffset > 0
        ? trimInlineWhitespaceEdges(sliceBefore)
        : [];
    const afterInline = endOffset < inlineLength
        ? trimInlineWhitespaceEdges(sliceAfter)
        : [];
    return {
        beforeItem: inlineVisibleLength(beforeInline) > 0
            ? extractedListItemPiece(item, beforeInline, [])
            : null,
        afterItem: inlineVisibleLength(afterInline) > 0
            ? extractedListItemPiece(item, afterInline, item.children ?? [])
            : null,
    };
}

function removeInlineRangeFromNode(node, startOffset, endOffset) {
    const inline = node.inline ?? [];
    const slice = sliceInline(inline, startOffset, endOffset);
    node.inline = mergeAdjacentInline([
        ...trimInlineWhitespaceEdges(slice.before),
        ...trimInlineWhitespaceEdges(slice.after),
    ]);
    delete node.source;
}

function applyResidualInlinePartToLeaf(doc, leaf, before, after) {
    const hasBefore = inlineVisibleLength(before) > 0;
    const hasAfter = inlineVisibleLength(after) > 0;
    if (leaf.item === undefined) {
        if (!hasBefore && !hasAfter) {
            removeBlockByPath(doc, leaf.path);
            return;
        }
        deleteSourcesAlongPath(doc, leaf.path);
        const replacement = [];
        const originalGap = leaf.block.gapBefore ?? '\n\n';
        if (hasBefore) {
            const paragraph = makeParagraph(before, originalGap);
            replacement.push(paragraph);
        }
        if (hasAfter) {
            const paragraph = makeParagraph(after, replacement.length > 0 ? '\n\n' : originalGap);
            replacement.push(paragraph);
        }
        const index = leaf.blocks.indexOf(leaf.block);
        if (index !== -1) {
            leaf.blocks.splice(index, 1, ...replacement);
        }
        return;
    }
    deleteSourcesAlongPath(doc, leaf.path);
    const list = leaf.list;
    const item = leaf.item;
    const index = list.items.indexOf(item);
    if (index === -1) {
        return;
    }
    const remainingChildren = (item.children ?? []).filter(
        (child) => (child.items ?? []).length > 0,
    );
    if (hasBefore || hasAfter) {
        const replacement = [];
        if (hasBefore) {
            replacement.push(extractedListItemPiece(
                item,
                before,
                hasAfter ? [] : remainingChildren,
            ));
        }
        if (hasAfter) {
            replacement.push(extractedListItemPiece(item, after, remainingChildren));
        }
        list.items.splice(index, 1, ...replacement);
        delete list.source;
        return;
    }
    if (remainingChildren.length > 0) {
        item.inline = [];
        item.children = remainingChildren;
        delete item.source;
        delete list.source;
        return;
    }
    list.items.splice(index, 1);
    delete list.source;
}

function extractMixedSelectionStartingInline(doc, selection, kind) {
    const records = collectInlineSelectionRecords(doc, selection);
    if (records === null) {
        return null;
    }
    if (records[0].leaf.item !== undefined
        || !records.some((record) => record.leaf.item !== undefined)) {
        return null;
    }
    const parts = records.map((record) => record.selectedText);
    const generated = createGeneratedSelectionBlock(kind, parts);
    const touchedQuotes = [];
    for (const record of records) {
        for (const quote of blockquoteAncestorsForPath(doc, record.leaf.path)) {
            if (!touchedQuotes.includes(quote)) {
                touchedQuotes.push(quote);
            }
        }
    }
    for (let index = records.length - 1; index >= 1; index--) {
        const record = records[index];
        applyResidualInlinePartToLeaf(doc, record.leaf, record.before, record.after);
    }
    touchedQuotes.sort((firstQuote, secondQuote) => {
        const firstPath = findBlockPathInDocument(doc, firstQuote);
        const secondPath = findBlockPathInDocument(doc, secondQuote);
        return (secondPath?.length ?? 0) - (firstPath?.length ?? 0);
    });
    for (const quote of touchedQuotes) {
        const quotePath = findBlockPathInDocument(doc, quote);
        if (quotePath === null) {
            continue;
        }
        const children = quote.contentDoc?.blocks ?? [];
        for (let index = children.length - 1; index >= 0; index--) {
            const child = children[index];
            if (child?.type === 'list' && (child.items ?? []).length === 0) {
                children.splice(index, 1);
                delete quote.source;
            }
        }
        if (children.length === 0) {
            removeBlockByPath(doc, quotePath);
        }
    }
    const first = records[0];
    const blocks = first.leaf.blocks;
    const firstIndex = blocks.indexOf(first.leaf.block);
    if (firstIndex === -1) {
        return null;
    }
    deleteSourcesAlongPath(doc, first.leaf.path);
    const originalGap = first.leaf.block.gapBefore ?? '\n\n';
    const finalNodes = [];
    if (inlineVisibleLength(first.before) > 0) {
        const paragraph = makeParagraph(first.before, originalGap);
        finalNodes.push(paragraph);
    }
    generated.gapBefore = finalNodes.length > 0 ? '\n\n' : originalGap;
    finalNodes.push(generated);
    let hasAfterParagraph = false;
    if (inlineVisibleLength(first.after) > 0) {
        const paragraph = makeParagraph(first.after, '\n\n');
        finalNodes.push(paragraph);
        hasAfterParagraph = true;
    }
    blocks.splice(firstIndex, 1, ...finalNodes);
    pruneEmptyListBlocks(doc.blocks ?? []);
    if (!isListKind(kind) && !hasAfterParagraph) {
        appendTrailingParagraphAfterGenerated(blocks, generated);
    }
    return {
        selection: selectionResultForGeneratedBlock(doc, generated, kind),
    };
}

function applyPartialParagraphListConversion(doc, selection, ordered) {
    const orderedRange = orderedSelection(doc, selection);
    if (anchorsEqual(orderedRange.start, orderedRange.end)
        || !sameLeafPath(orderedRange.start.path, orderedRange.end.path)) {
        return null;
    }
    const leaf = locateLeaf(doc, orderedRange.start.path);
    if (!isInlineLeaf(leaf) || leaf.item !== undefined) {
        return null;
    }
    const inline = leaf.block.inline ?? [];
    const slice = sliceInline(inline, orderedRange.start.offset, orderedRange.end.offset);
    const before = trimInlineWhitespaceEdges(slice.before);
    const after = trimInlineWhitespaceEdges(slice.after);
    if (inlineVisibleLength(before) === 0 && inlineVisibleLength(after) === 0) {
        return null;
    }
    const selected = cloneDocument(slice.selected);
    const list = makeListBlock(ordered, [
        makeListItem(ordered, ordered ? '1.' : '-', selected),
    ]);
    const replacement = [];
    const originalGap = leaf.block.gapBefore ?? '\n\n';
    if (inlineVisibleLength(before) > 0) {
        const paragraph = makeParagraph(before, originalGap);
        replacement.push(paragraph);
    }
    list.gapBefore = replacement.length > 0 ? '\n\n' : originalGap;
    replacement.push(list);
    if (inlineVisibleLength(after) > 0) {
        const paragraph = makeParagraph(after, '\n\n');
        replacement.push(paragraph);
    }
    const index = leaf.blocks.indexOf(leaf.block);
    if (index === -1) {
        return null;
    }
    leaf.blocks.splice(index, 1, ...replacement);
    return {
        selection: selectionResultForGeneratedBlock(
            doc,
            list,
            ordered ? 'ordered-list' : 'bullet-list',
        ),
    };
}

function replaceRootListWithSelection(
    doc,
    container,
    rootList,
    beforeItems,
    newBlock,
    promotedLists,
    afterItems,
    kind,
) {
    const topIndex = container.relativePath[0];
    const topGap = rootList.gapBefore ?? '\n\n';
    const replacement = [];
    if (beforeItems.length > 0) {
        replacement.push(makeListBlock(rootList.ordered, beforeItems, topGap));
    }
    newBlock.gapBefore = replacement.length === 0 ? topGap : '\n\n';
    replacement.push(newBlock);
    for (const promoted of promotedLists) {
        if ((promoted.items ?? []).length === 0) {
            continue;
        }
        promoted.gapBefore = '\n\n';
        delete promoted.source;
        replacement.push(promoted);
    }
    const hasAfter = afterItems.length > 0;
    if (hasAfter) {
        replacement.push(makeListBlock(rootList.ordered, afterItems, '\n\n'));
    }
    container.blocks.splice(topIndex, 1, ...replacement);
    pruneEmptyListBlocks(doc.blocks ?? []);
    if (!isListKind(kind) && !hasAfter) {
        appendTrailingParagraphAfterGenerated(container.blocks, newBlock);
    }
    return {
        selection: selectionResultForGeneratedBlock(doc, newBlock, kind),
    };
}

function removeNonListSegment(doc, leaf, segment) {
    if (leaf.kind === 'code') {
        const content = String(leaf.node.content ?? '');
        if (segment.startOffset === 0 && segment.endOffset === content.length) {
            removeBlockByPath(doc, leaf.path);
            return;
        }
        deleteSourcesAlongPath(doc, leaf.path);
        setCodeContent(
            doc,
            leaf.path,
            content.slice(0, segment.startOffset) + content.slice(segment.endOffset),
        );
        return;
    }
    const inline = leaf.node.inline ?? [];
    if (segment.startOffset === 0
        && segment.endOffset === inlineVisibleLength(inline)) {
        removeBlockByPath(doc, leaf.path);
        return;
    }
    deleteSourcesAlongPath(doc, leaf.path);
    removeInlineRangeFromNode(leaf.node, segment.startOffset, segment.endOffset);
}

function recordRemovedListItem(plan, container, leaf, splitItemIndex) {
    plan.itemsToRemove.push({list: leaf.list, item: leaf.item});
    const chain = listItemChainForPath(container, leaf.path);
    if (Array.isArray(chain) && chain.length > 1 && chain[0].itemIndex === splitItemIndex) {
        plan.removedNestedChain = {chain};
    }
}

function partialSegmentInfo(segmentLeaf, segment, chain) {
    const slice = sliceInline(
        segmentLeaf.item.inline ?? [],
        segment.startOffset,
        segment.endOffset,
    );
    const info = {segmentLeaf, segment, sliceBefore: slice.before, sliceAfter: slice.after};
    if (chain !== undefined) info.chain = chain;
    return info;
}

function collectListSelectionPlan(doc, container, rootList, leaf, selection, collapsed, splitItemIndex) {
    const plan = {
        itemsToRemove: [],
        removedNestedChain: null,
        partialRootSegments: new Map(),
        partialNestedSegments: [],
    };
    if (collapsed) {
        recordRemovedListItem(plan, container, leaf, splitItemIndex);
        deleteSourcesAlongPath(doc, leaf.path);
        return plan;
    }
    const nonListSegments = [];
    for (const segment of activeSelectedSegments(doc, selection)) {
        const segmentLeaf = locateLeaf(doc, segment.leaf.path);
        if (segmentLeaf === null) continue;
        if (segmentLeaf.item === undefined) {
            nonListSegments.push({segmentLeaf, segment});
            continue;
        }
        deleteSourcesAlongPath(doc, segment.leaf.path);
        if (segment.startOffset === 0
            && segment.endOffset === inlineVisibleLength(segmentLeaf.item.inline ?? [])) {
            recordRemovedListItem(plan, container, segmentLeaf, splitItemIndex);
        } else if (rootList.items.includes(segmentLeaf.item)) {
            plan.partialRootSegments.set(
                segmentLeaf.item,
                partialSegmentInfo(segmentLeaf, segment),
            );
        } else {
            plan.partialNestedSegments.push(partialSegmentInfo(
                segmentLeaf,
                segment,
                listItemChainForPath(container, segmentLeaf.path),
            ));
        }
    }
    for (let index = nonListSegments.length - 1; index >= 0; index--) {
        const {segmentLeaf, segment} = nonListSegments[index];
        removeNonListSegment(doc, segmentLeaf, segment);
    }
    return plan;
}

function finalizeStructuralNestedSegment(segment) {
    const chain = segment.chain;
    const deepest = chain[chain.length - 1];
    const {item, list} = deepest;
    const {beforeItem, afterItem} = partialItemEdges(
        item,
        segment.segment.startOffset,
        segment.segment.endOffset,
        segment.sliceBefore,
        segment.sliceAfter,
    );
    let afterChildBlocks = [];
    const itemIndex = list.items.indexOf(item);
    if (itemIndex !== -1) {
        const beforeItems = list.items.slice(0, itemIndex);
        if (beforeItem !== null) beforeItems.push(beforeItem);
        const afterDeepestItems = [];
        if (afterItem !== null) {
            afterDeepestItems.push(afterItem);
        } else {
            const remainingChildren = nonEmptyChildLists(item);
            if (remainingChildren.length > 0) {
                afterDeepestItems.push(extractedListItemPiece(item, [], remainingChildren));
            }
        }
        afterDeepestItems.push(...list.items.slice(itemIndex + 1));
        list.items = beforeItems;
        if (afterDeepestItems.length > 0) {
            afterChildBlocks = [extractedListBlock(list, afterDeepestItems)];
        }
    }
    return buildNestedChainResidual(chain, afterChildBlocks, true);
}

function collectRemovedNestedTail(removedNestedChain, promotedLists) {
    const chain = removedNestedChain.chain;
    const tailBlocks = [];
    for (let level = chain.length - 1; level >= 0; level--) {
        const entry = chain[level];
        if (level === chain.length - 1) {
            const tailItems = detachItemsAfter(
                entry.list,
                entry.itemsSnapshot,
                entry.itemIndex,
                entry.item,
            );
            if (tailItems.length > 0) {
                tailBlocks.push(extractedListBlock(entry.list, tailItems));
            }
        }
        if (level === 0) continue;
        const parentEntry = chain[level - 1];
        const parentItem = parentEntry.item;
        const childLists = parentItem.children ?? [];
        const childListIndex = parentEntry.childListIndex;
        if (typeof childListIndex === 'number' && childListIndex >= 0
            && childLists.length > childListIndex + 1) {
            for (const childList of nonEmptyListSlice(childLists, childListIndex + 1)) {
                delete childList.source;
                tailBlocks.push(childList);
            }
            parentItem.children = childLists.slice(0, childListIndex + 1);
        }
        if (level > 1) {
            const laterSiblings = detachItemsAfter(
                parentEntry.list,
                parentEntry.itemsSnapshot,
                parentEntry.itemIndex,
            );
            if (laterSiblings.length > 0) {
                tailBlocks.push(extractedListBlock(parentEntry.list, laterSiblings));
            }
        }
    }
    promotedLists.push(...tailBlocks);
}

function buildRootSelectionItems(
    rootList,
    originalIndex,
    splitItemIndex,
    partialRootSegments,
    structuralAfterRootItem,
) {
    const beforeItems = [];
    const afterItems = [];
    if (structuralAfterRootItem !== null) afterItems.push(structuralAfterRootItem);
    for (const item of rootList.items) {
        const index = originalIndex.get(item);
        if (index === undefined) {
            beforeItems.push(item);
        } else if (partialRootSegments.has(item)) {
            const partial = partialRootSegments.get(item);
            if (partial.beforeItem !== null && index <= splitItemIndex) {
                beforeItems.push(partial.beforeItem);
            }
            if (partial.afterItem !== null) afterItems.push(partial.afterItem);
        } else if (index <= splitItemIndex) {
            beforeItems.push(item);
        } else {
            afterItems.push(item);
        }
    }
    return {beforeItems, afterItems};
}

function extractListSelectionToBlock(doc, selection, leaf, kind) {
    if (leaf.item === undefined) {
        return null;
    }
    const container = resolveWritableBlockContainer(doc, leaf.path);
    if (container === null) {
        return null;
    }
    const relativePath = container.relativePath;
    if (relativePath.length < 3 || relativePath[1] !== 'items'
        || typeof relativePath[2] !== 'number') {
        return null;
    }
    const topIndex = relativePath[0];
    const rootList = container.blocks[topIndex];
    if (rootList === undefined || rootList.type !== 'list') {
        return null;
    }
    const ordered = orderedSelection(doc, selection);
    const collapsed = anchorsEqual(ordered.start, ordered.end);
    if (!collapsed) {
        const simpleSelection = tryExtractSimpleBlockSelection(doc, selection, kind);
        if (simpleSelection !== null) {
            return simpleSelection;
        }
    }
    const originalItems = [...rootList.items];
    const originalIndex = new Map(originalItems.map((item, index) => [item, index]));
    const splitItemIndex = relativePath[2];
    const selectedParts = collapsed
        ? [inlineVisibleText(leaf.item.inline ?? [])]
        : extractSelectedInlineParts(doc, selection);

    if (!collapsed && ordered.end.path.length >= container.prefix.length
        && container.prefix.every((part, index) => ordered.end.path[index] === part)) {
        const endRelative = ordered.end.path.slice(container.prefix.length);
        const endLeaf = locateLeaf(doc, ordered.end.path);
        if (endLeaf !== null && endLeaf.kind === 'inline' && endLeaf.item !== undefined
            && endRelative.length >= 3 && endRelative[0] === relativePath[0]
            && endRelative[1] === 'items' && typeof endRelative[2] === 'number') {
            const startChain = listItemChainForPath(container, ordered.start.path);
            const endChain = listItemChainForPath(container, ordered.end.path);
            if (startChain !== null && endChain !== null
                && startChain[0]?.list === rootList
                && endChain[0]?.list === rootList
                && startChain[0].itemIndex <= endChain[0].itemIndex) {
                const startRootIndex = startChain[0].itemIndex;
                const endRootIndex = endChain[0].itemIndex;
                const prefixItem = buildListSelectionPrefix(
                    startChain,
                    0,
                    ordered.start.offset,
                );
                let promotedLists = [];
                let residualEndRootItem = null;
                if (endChain.length > 1) {
                    const afterChildBlocks = listItemSuffixBlocks(
                        endChain[endChain.length - 1],
                        ordered.end.offset,
                        true,
                    );
                    residualEndRootItem = buildNestedChainResidual(
                        endChain,
                        afterChildBlocks,
                        false,
                    );
                } else {
                    promotedLists = buildListSelectionSuffixBlocks(
                        endChain,
                        0,
                        ordered.end.offset,
                    );
                }
                const beforeItems = rootList.items.slice(0, startRootIndex);
                if (prefixItem !== null) {
                    beforeItems.push(prefixItem);
                }
                const afterItems = [];
                if (residualEndRootItem !== null) {
                    afterItems.push(residualEndRootItem);
                }
                afterItems.push(...rootList.items.slice(endRootIndex + 1));
                return replaceRootListWithSelection(
                    doc,
                    container,
                    rootList,
                    beforeItems,
                    createGeneratedSelectionBlock(kind, selectedParts),
                    promotedLists,
                    afterItems,
                    kind,
                );
            }
        }
    }

    const {
        itemsToRemove,
        removedNestedChain,
        partialRootSegments,
        partialNestedSegments,
    } = collectListSelectionPlan(doc, container, rootList, leaf, selection, collapsed, splitItemIndex);
    const nestedCandidate = partialRootSegments.size === 0
        ? (partialNestedSegments.at(-1) ?? null)
        : null;
    const structuralNestedSegment = nestedCandidate !== null
        && Array.isArray(nestedCandidate.chain)
        && nestedCandidate.chain.length > 1
        && nestedCandidate.chain[0].itemIndex === splitItemIndex
        ? nestedCandidate
        : null;
    for (const partial of partialNestedSegments) {
        if (partial === structuralNestedSegment) continue;
        removeInlineRangeFromNode(
            partial.segmentLeaf.item,
            partial.segment.startOffset,
            partial.segment.endOffset,
        );
    }
    for (const partial of partialRootSegments.values()) {
        Object.assign(
            partial,
            partialItemEdges(
                partial.segmentLeaf.item,
                partial.segment.startOffset,
                partial.segment.endOffset,
                partial.sliceBefore,
                partial.sliceAfter,
            ),
        );
    }
    for (const {list, item} of itemsToRemove) {
        const index = list.items.indexOf(item);
        if (index !== -1) list.items.splice(index, 1);
    }
    const promotedLists = [];
    for (const {item} of itemsToRemove) {
        detachChildLists(item, promotedLists, true);
    }
    const structuralAfterRootItem = structuralNestedSegment === null
        ? null
        : finalizeStructuralNestedSegment(structuralNestedSegment);
    if (structuralNestedSegment === null
        && partialRootSegments.size === 0
        && removedNestedChain !== null) {
        collectRemovedNestedTail(removedNestedChain, promotedLists);
    }
    for (const partial of partialRootSegments.values()) {
        if (partial.afterItem === null) {
            detachChildLists(partial.segmentLeaf.item, promotedLists);
        }
    }
    const newBlock = createGeneratedSelectionBlock(kind, selectedParts);
    const {beforeItems, afterItems} = buildRootSelectionItems(
        rootList,
        originalIndex,
        splitItemIndex,
        partialRootSegments,
        structuralAfterRootItem,
    );
    return replaceRootListWithSelection(
        doc,
        container,
        rootList,
        beforeItems,
        newBlock,
        promotedLists,
        afterItems,
        kind,
    );
}

function applyHorizontalRuleCommand(state) {
    const nextDoc = cloneDocument(state.document);
    const selection = normalizeSelection(nextDoc, state.selection);
    const range = selectedInlineBlockRange(nextDoc, selection);
    if (range === null) {
        return state;
    }
    const {ordered, startLeaf, endLeaf, blocks, startIndex, endIndex} = range;
    const startInline = startLeaf.block.inline ?? [];
    const startSlice = sliceInline(
        startInline,
        ordered.start.offset,
        startIndex === endIndex ? ordered.end.offset : inlineVisibleLength(startInline),
    );
    const endSlice = startIndex === endIndex
        ? startSlice
        : sliceInline(endLeaf.block.inline ?? [], 0, ordered.end.offset);
    const before = dirtyInlineEnd(trimBlockBoundaryBreaks(startSlice.before));
    const after = dirtyInlineStart(trimBlockBoundaryBreaks(endSlice.after));
    const originalGap = startLeaf.block.gapBefore;
    const replacement = [];
    if (inlineVisibleLength(before) > 0) {
        const beforeParagraph = makeParagraph(before, originalGap ?? '\n\n');
        replacement.push(beforeParagraph);
    }
    const hr = {
        type: 'hr',
        gapBefore: replacement.length === 0 ? (originalGap ?? '\n\n') : '\n\n',
    };
    replacement.push(hr);
    if (inlineVisibleLength(after) > 0) {
        const afterParagraph = makeParagraph(after, '\n\n');
        replacement.push(afterParagraph);
    } else {
        const trailing = makeParagraph([], '\n\n');
        replacement.push(trailing);
    }
    deleteSourcesAlongPath(nextDoc, ordered.start.path);
    if (endIndex !== startIndex) {
        deleteSourcesAlongPath(nextDoc, ordered.end.path);
    }
    blocks.splice(startIndex, endIndex - startIndex + 1, ...replacement);
    const hrOffset = replacement.findIndex((entry) => entry.type === 'hr');
    const caretBlockIndex = startIndex + hrOffset + 1;
    return commitState(state, nextDoc, selectionAtLeaf(
        [...ordered.start.path.slice(0, -1), caretBlockIndex],
        0,
    ));
}

/* ------------------------------------------------------------------ */
/* Escape, clipboard, paste, undo/redo                                 */
/* ------------------------------------------------------------------ */

function selectionHasLinkAtSelection(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    if (!sameLeafPath(ordered.start.path, ordered.end.path)) {
        return false;
    }
    const leaf = locateLeaf(doc, ordered.start.path);
    if (!isInlineLeaf(leaf)) {
        return false;
    }
    const collapsed = anchorsEqual(ordered.start, ordered.end);
    const start = ordered.start.offset;
    const end = ordered.end.offset;
    let active = false;
    const walk = (nodes, base) => {
        if (active) {
            return;
        }
        for (const {node, nodeStart, nodeEnd} of inlineNodeEntries(nodes, base)) {
            if (node.type === 'link') {
                if (collapsed) {
                    if (nodeStart < start && start <= nodeEnd) {
                        active = true;
                        return;
                    }
                } else if (start >= nodeStart && end <= nodeEnd && start < end) {
                    active = true;
                    return;
                }
                continue;
            }
            if (Array.isArray(node.children)) {
                walk(node.children, nodeStart);
            }
        }
    };
    walk(leaf.node.inline ?? [], 0);
    return active;
}

export function applyEscape(state) {
    if (state.literalInlineRun !== null && state.literalInlineRun !== undefined) {
        return clearTransientState(state);
    }
    const activeInlineWrappers = Object.keys(INLINE_COMMAND_TYPES)
        .filter((command) => selectionHasInlineFormat(state.document, state.selection, command));
    const linkActive = selectionHasLinkAtSelection(state.document, state.selection);
    if (activeInlineWrappers.length > 0 || linkActive) {
        return clearTransientState(state, {
            suppressedInline: [
                ...activeInlineWrappers,
                ...(linkActive ? ['link'] : []),
            ],
        });
    }
    const leaf = locateLeaf(state.document, state.selection.anchor.path);
    const isBlockFormatted = leaf !== null && (
        leaf.kind === 'code'
        || leaf.item !== undefined
        || leaf.block.type === 'heading'
        || leaf.block.type === 'subtext'
        || pathContainsQuote(leaf.path)
    );
    if (isBlockFormatted) {
        return clearTransientState(state, {
            pendingBlockEscape: {selection: cloneSelection(state.selection)},
        });
    }
    if ((state.suppressedInline ?? []).length > 0 || (state.pendingInline ?? []).length > 0
        || state.pendingBlockEscape !== null || state.pendingBreak !== null) {
        return clearTransientState(state);
    }
    return state;
}


function leavesAreSameListItems(previousLeaf, currentLeaf) {
    if (previousLeaf === null || previousLeaf === undefined
        || currentLeaf === null || currentLeaf === undefined) {
        return false;
    }
    const previousPath = previousLeaf.path;
    const currentPath = currentLeaf.path;
    return previousPath.length >= 2 && previousPath.length === currentPath.length
        && previousPath[previousPath.length - 2] === 'items'
        && currentPath[currentPath.length - 2] === 'items'
        && sameLeafPath(previousPath.slice(0, -1), currentPath.slice(0, -1));
}

export function selectionToPlainText(doc, selection) {
    const parts = [];
    let previousLeaf = null;
    for (const segment of activeSelectedSegments(doc, selection)) {
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (leaf === null) {
            continue;
        }
        const text = leafTextSlice(leaf, segment.startOffset, segment.endOffset);
        if (parts.length > 0) {
            const sameContainer = leavesAreSameListItems(previousLeaf, segment.leaf);
            parts.push(sameContainer ? '\n' : '\n\n');
        }
        parts.push(text);
        previousLeaf = segment.leaf;
    }
    return parts.join('');
}

function leafFullSelectionSegment(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    const leaves = collectModelLeaves(doc);
    if (leaves.length === 0) {
        return false;
    }
    const first = createAnchor(leaves[0].path, 0);
    const last = createAnchor(leaves[leaves.length - 1].path, leaves[leaves.length - 1].length);
    return anchorsEqual(ordered.start, first) && anchorsEqual(ordered.end, last);
}

function clipboardInlineVisibleText(raw) {
    const parsed = parseDocument(raw);
    if (parsed.blocks.length !== 1) {
        return null;
    }
    const block = parsed.blocks[0];
    if (isInlineBlock(block)) {
        return inlineVisibleText(block.inline ?? []);
    }
    if (block.type === 'codeBlock') {
        return String(block.content ?? '');
    }
    return null;
}

function lastClipboardInlineNode(nodes) {
    let last = nodes[nodes.length - 1];
    while (last !== undefined && Array.isArray(last.children)
        && last.children.length > 0) {
        last = last.children[last.children.length - 1];
    }
    return last;
}

function clipboardInlineCandidate(nodes, dirty) {
    const candidateNodes = dirty ? dirtyInlineStart(dirtyInlineEnd(nodes)) : nodes;
    const paragraph = makeParagraph(candidateNodes);
    let part = serializeSingleBlock(paragraph);
    const lastSelected = lastClipboardInlineNode(candidateNodes);
    if (lastSelected?.type === 'break' && lastSelected.kind === 'hard'
        && part.endsWith('\\\n')) {
        part = `${part.slice(0, -2)}\n`;
    }
    return part;
}

function serializeClipboardInline(nodes) {
    const expected = inlineVisibleText(nodes);
    const clean = clipboardInlineCandidate(nodes, false);
    const actual = clipboardInlineVisibleText(clean);
    if (actual !== null
        && (actual === expected || actual === expected.replace(/\n+$/, ''))) {
        return clean;
    }
    return clipboardInlineCandidate(nodes, true);
}

function serializeClipboardCode(content) {
    const text = String(content ?? '');
    const fenceLength = backtickFenceLength(text);
    const block = makeCodeBlock(text, {fenceLength});
    const raw = serializeSingleBlock(block);
    const parsed = parseDocument(raw);
    if (parsed.blocks.length === 1 && parsed.blocks[0].type === 'codeBlock'
        && String(parsed.blocks[0].content ?? '') === text) {
        return raw;
    }
    return serializeClipboardInline(inlineNodesFromPlainText(text));
}

export function selectionToMarkdown(doc, selection) {
    if (selectionIsCollapsed(selection)) {
        return '';
    }
    if (leafFullSelectionSegment(doc, selection)) {
        return serializeDocument(doc);
    }
    const ordered = orderedSelection(doc, selection);
    const {startIndex, endIndex, leaves} = selectionLeavesInRange(doc, selection);
    const serializeTrimmedBlock = (block) => serializeSingleBlock(block)
        .replace(/^\n+|\n+$/g, '');
    // Whole top-level block selections preserve block syntax.
    if (startIndex >= 0 && endIndex >= startIndex) {
        const startLeaf = leaves[startIndex];
        const endLeaf = leaves[endIndex];
        const startTop = startLeaf.path[0];
        const endTop = endLeaf.path[0];
        const firstLeafOfTop = leaves.find((leaf) => leaf.path[0] === startTop);
        const lastLeafOfTop = [...leaves].reverse().find((leaf) => leaf.path[0] === endTop);
        const coversTopBlock = (topIndex, firstLeaf, lastLeaf) => (
            ordered.start.path[0] === topIndex
            && ordered.end.path[0] === topIndex
            && anchorsEqual(ordered.start, createAnchor(firstLeaf.path, 0))
            && anchorsEqual(ordered.end, createAnchor(lastLeaf.path, lastLeaf.length))
        );
        if (coversTopBlock(startTop, firstLeafOfTop, lastLeafOfTop) && startTop === endTop) {
            const block = doc.blocks[startTop];
            if (block !== undefined && block.type !== 'paragraph') {
                return serializeTrimmedBlock(block);
            }
        }
        if (startTop !== endTop
            && ordered.end.offset === endLeaf.length
            && anchorsEqual(ordered.start, createAnchor(firstLeafOfTop.path, 0))
            && anchorsEqual(ordered.end, createAnchor(lastLeafOfTop.path, lastLeafOfTop.length))
            && startTop < endTop) {
            const blocks = doc.blocks.slice(startTop, endTop + 1);
            return blocks.map(serializeTrimmedBlock).join('\n\n');
        }
    }
    const entries = [];
    for (const segment of activeSelectedSegments(doc, selection)) {
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (leaf === null) {
            continue;
        }
        let part;
        let listPrefix = null;
        let listContinuationIndent = null;
        let fullLeaf = false;
        if (leaf.kind === 'code') {
            part = serializeClipboardCode(leafTextSlice(leaf, segment.startOffset, segment.endOffset));
        } else {
            const slice = sliceInline(leaf.node.inline ?? [], segment.startOffset, segment.endOffset);
            part = serializeClipboardInline(slice.selected);
            fullLeaf = segment.startOffset === 0
                && segment.endOffset === inlineVisibleLength(leaf.node.inline ?? []);
            if (fullLeaf && leaf.item === undefined && leaf.block.type === 'heading') {
                part = `${'#'.repeat(leaf.block.level ?? (leaf.block.marker?.length ?? 1))} ${part}`;
            } else if (fullLeaf && leaf.item === undefined && leaf.block.type === 'subtext') {
                part = `-# ${part}`;
            } else if (leaf.item !== undefined) {
                const itemIndent = leaf.item.indent ?? '';
                listPrefix = `${itemIndent}${leaf.item.marker ?? '-'}${leaf.item.markerSpacing ?? ' '}`;
                listContinuationIndent = `${itemIndent}  `;
            }
        }
        entries.push({
            part,
            segmentLeaf: segment.leaf,
            leafItem: leaf.item !== undefined,
            fullLeaf,
            listPrefix,
            listContinuationIndent,
        });
    }
    const listGroups = new Map();
    for (let index = 0; index < entries.length; index++) {
        const entry = entries[index];
        if (!entry.leafItem) {
            continue;
        }
        const leafPath = entry.segmentLeaf.path;
        if (leafPath.length < 2 || leafPath[leafPath.length - 2] !== 'items') {
            continue;
        }
        const key = pathKey(leafPath.slice(0, -2));
        let group = listGroups.get(key);
        if (group === undefined) {
            group = [];
            listGroups.set(key, group);
        }
        group.push(index);
    }
    const useListMarkers = entries.map(() => false);
    for (const group of listGroups.values()) {
        if (!group.some((index) => entries[index].fullLeaf)) {
            continue;
        }
        for (const index of group) {
            useListMarkers[index] = true;
        }
    }
    let output = '';
    for (let index = 0; index < entries.length; index++) {
        const entry = entries[index];
        if (index > 0) {
            const sameContainer = leavesAreSameListItems(
                entries[index - 1].segmentLeaf,
                entry.segmentLeaf,
            );
            output += sameContainer ? '\n' : '\n\n';
        }
        if (useListMarkers[index] && entry.listPrefix !== null) {
            const indentedPart = entry.part.split('\n').map((line, lineIndex) => (
                lineIndex === 0 ? line : `${entry.listContinuationIndent}${line}`
            )).join('\n');
            output += `${entry.listPrefix}${indentedPart}`;
        } else {
            output += entry.part;
        }
    }
    return output;
}

export function copySelection(state) {
    const documentModel = state.document;
    const selection = state.selection;
    return {
        plain: selectionToPlainText(documentModel, selection),
        markdown: selectionToMarkdown(documentModel, selection),
    };
}

export function cutSelection(state) {
    if (selectionIsCollapsed(state.selection)) {
        return {state, plain: '', markdown: ''};
    }
    const clipboard = copySelection(state);
    const nextDoc = cloneDocument(state.document);
    const selection = normalizeSelection(nextDoc, state.selection);
    const deleted = deleteSelectionPreservingInlineCode(nextDoc, selection);
    if (deleted === null) {
        return {state, ...clipboard};
    }
    const nextState = commitState(state, nextDoc, deleted.selection);
    return {state: nextState, ...clipboard};
}

function isLastModelLeaf(doc, path) {
    const leaves = collectModelLeaves(doc);
    return leaves.length > 0 && sameLeafPath(leaves[leaves.length - 1].path, path);
}

function isLeafInsidePrefix(leaf, prefix) {
    return leaf.path.length > prefix.length
        && sameLeafPath(leaf.path.slice(0, prefix.length), prefix);
}

function isInsertionAtDocumentEnd(doc, container, suffixBlocks) {
    if (suffixBlocks.length !== 0) {
        return false;
    }
    let blocks = doc.blocks;
    const prefix = container.prefix;
    for (let index = 0; index < prefix.length; index += 2) {
        const blockIndex = prefix[index];
        if (prefix[index + 1] !== 'children' || blockIndex !== blocks.length - 1) {
            return false;
        }
        const block = blocks[blockIndex];
        if (block?.type !== 'blockquote' || block.contentDoc?.blocks === undefined) {
            return false;
        }
        blocks = block.contentDoc.blocks;
    }
    return true;
}

function splitInlineIntoLines(nodes) {
    const lines = [[]];
    for (const node of nodes ?? []) {
        if (node.type === 'break') {
            lines.push([]);
        } else {
            lines[lines.length - 1].push(node);
        }
    }
    return lines.map((line) => trimBlockBoundaryBreaks(line));
}

function locateInlineCaretAcrossLines(nodes, caretOffset) {
    let lineIndex = 0;
    let lineStart = 0;
    let cursor = 0;
    for (const node of nodes ?? []) {
        if (node.type === 'break') {
            if (caretOffset <= cursor) {
                return {lineIndex, offset: Math.max(0, caretOffset - lineStart)};
            }
            cursor += 1;
            lineIndex += 1;
            lineStart = cursor;
            continue;
        }
        cursor += inlineNodeVisibleLength(node);
    }
    return {
        lineIndex,
        offset: Math.max(0, Math.min(caretOffset - lineStart, cursor - lineStart)),
    };
}

function parsedBlockPlainText(block) {
    switch (block.type) {
        case 'paragraph':
        case 'heading':
        case 'subtext':
            return inlineVisibleText(block.inline ?? []);
        case 'codeBlock':
            return String(block.content ?? '');
        case 'hr':
            return '';
        case 'blockquote':
            return block.contentDoc === undefined
                ? ''
                : parsedDocumentPlainText(block.contentDoc);
        case 'list':
            return (block.items ?? []).map((item) => [
                inlineVisibleText(item.inline ?? []),
                ...(item.children ?? []).map(parsedBlockPlainText),
            ].join('\n')).join('\n');
        default:
            return '';
    }
}

function parsedDocumentPlainText(documentModel) {
    let output = documentModel.prefix ?? '';
    const blocks = documentModel.blocks ?? [];
    for (let index = 0; index < blocks.length; index++) {
        if (index > 0) {
            output += typeof blocks[index].gapBefore === 'string'
                ? blocks[index].gapBefore
                : '\n\n';
        }
        output += parsedBlockPlainText(blocks[index]);
    }
    output += documentModel.suffix ?? '';
    return output;
}

function flattenedInlinePasteText(pastedDoc, sourceText) {
    const blockTexts = (pastedDoc.blocks ?? [])
        .map(parsedBlockPlainText)
        .filter((text) => text !== '');
    const plain = blockTexts.join('\n').replace(/[ \t]*\n+[ \t]*/g, ' ');
    if (plain.trim() !== '') {
        return plain;
    }
    const source = String(sourceText ?? '').replace(/\r\n?/g, '\n');
    if (source.trim() === '') {
        return '';
    }
    return source.replace(/[ \t]*\n+[ \t]*/g, ' ');
}

function inlinePasteTargetContext(nodes, start, end) {
    const range = createInlineRangeContext(start, end);
    for (const {node, nodeStart, nodeEnd, length} of inlineNodeEntries(nodes)) {
        if (length <= 0 || (node.type !== 'link' && !isInlineWrapperNode(node))) {
            continue;
        }
        if (range.coversNode(nodeStart, nodeEnd, {strict: true})) {
            const inner = inlinePasteTargetContext(
                node.children ?? [],
                start - nodeStart,
                end - nodeStart,
            );
            return {
                insideContainer: true,
                insideLink: node.type === 'link' || inner.insideLink,
            };
        }
    }
    return {insideContainer: false, insideLink: false};
}

function inlineNodesContainType(nodes, type) {
    for (const node of nodes ?? []) {
        if (node?.type === type) {
            return true;
        }
        if (Array.isArray(node?.children) && inlineNodesContainType(node.children, type)) {
            return true;
        }
    }
    return false;
}

function applyPastedTrailingNewline(nextDoc) {
    const suffix = String(nextDoc.suffix ?? '');
    const newlines = suffix.replace(/[^\r\n]/g, '').replace(/\r\n|\r/g, '\n');
    if (newlines === '') {
        nextDoc.suffix = '\n';
    } else if (newlines === '\n') {
        appendTrailingEmptyParagraph(nextDoc);
        nextDoc.suffix = '';
    } else {
        nextDoc.suffix = `${newlines}\n`;
    }
}

function pendingHardBreakNodes(count) {
    return Array.from({length: Math.max(1, count)}, () => ({
        type: 'break',
        kind: 'hard',
        source: '\\\n',
    }));
}

function prependHardBreaksToFirstInlineTarget(blocks, count) {
    if (!Array.isArray(blocks) || blocks.length === 0) {
        return false;
    }
    const visitList = (list) => {
        for (const item of list?.items ?? []) {
            if (item === null || typeof item !== 'object') {
                continue;
            }
            if (inlineVisibleLength(item.inline ?? []) > 0) {
                item.inline = [
                    ...pendingHardBreakNodes(count),
                    ...(item.inline ?? []),
                ];
                delete item.source;
                return true;
            }
            for (const childList of item.children ?? []) {
                if (visitList(childList)) {
                    return true;
                }
            }
        }
        return false;
    };
    for (const block of blocks) {
        if (block === null || typeof block !== 'object') {
            continue;
        }
        if (isInlineBlock(block)) {
            if (inlineVisibleLength(block.inline ?? []) === 0) {
                continue;
            }
            block.inline = [
                ...pendingHardBreakNodes(count),
                ...(block.inline ?? []),
            ];
            delete block.source;
            return true;
        }
        if (block.type === 'list') {
            if (visitList(block)) {
                delete block.source;
                return true;
            }
            continue;
        }
        if (block.type === 'blockquote'
            && prependHardBreaksToFirstInlineTarget(
                block.contentDoc?.blocks ?? [],
                count,
            )) {
            delete block.source;
            return true;
        }
    }
    return false;
}

function pendingBreakAtSelection(state, ordered) {
    const pending = state.pendingBreak ?? null;
    return pending !== null && anchorsEqual(ordered.start, ordered.end)
        && sameLeafPath(ordered.start.path, pending.path) ? pending : null;
}

function pasteIntoEmptyDocument(state, text) {
    const pastedDoc = parseDocument(text);
    const pendingBreak = state.pendingBreak ?? null;
    if (pendingBreak !== null) {
        prependHardBreaksToFirstInlineTarget(pastedDoc.blocks, Math.max(1, pendingBreak.count ?? 1));
    }
    // Preserve exact trailing newline policy when pasting into an empty field.
    const last = collectModelLeaves(pastedDoc).at(-1);
    const nextSelection = last !== undefined
        ? selectionAtLeaf(last.path, last.length)
        : selectionAtLeaf([0], 0);
    return commitState(state, pastedDoc, nextSelection);
}

function pasteIntoInlineCodeSelection(state, nextDoc, selection, pastedDoc, text, target) {
    const flattened = flattenedInlinePasteText(pastedDoc, text);
    if (flattened === '') return commitState(state, nextDoc, selection);
    const leaf = target.leaf;
    const originalLeafLength = inlineVisibleLength(leaf.node.inline ?? []);
    const result = insertFlatInlineText(state, nextDoc, leaf, target.start, target.end, flattened, {
        includeCodeBoundary: target.start === target.end,
        literalText: true,
    });
    if (pastedDoc.suffix === '\n'
        && target.end === originalLeafLength
        && isLastModelLeaf(nextDoc, target.path)) {
        applyPastedTrailingNewline(nextDoc);
    }
    return commitState(state, nextDoc, result.selection);
}

function pasteIntoSingleInlineLeaf(
    state, nextDoc, ordered, selection, leaf, pastedDoc, pastedInline,
    pasteContext, inlineCodeTarget, inlineCodePastedPlainText, initialPastedPlainText,
) {
    let inline = leaf.node.inline ?? [];
    let pos = ordered.start.offset;
    const insideCodeBoundary = selectionIsCollapsed(selection)
        && selection.anchor.affinity === 'inside-code';
    const pastedPlainText = inlineCodePastedPlainText ?? initialPastedPlainText;
    const insertInlineNodes = (targetInline, start, end, nodes) => {
        if (pastedPlainText !== null && start === pos && end === pos) {
            return insertInlineTextResult(state, leaf, targetInline, start, end, pastedPlainText, {
                includeCodeBoundary: insideCodeBoundary,
                literalText: inlineCodePastedPlainText !== null
                    || suppressedInlineLiteralInsertion(state),
            });
        }
        return insertInlineNodesPreservingContainers(targetInline, start, end, nodes);
    };
    const pendingBreak = pendingBreakAtSelection(state, ordered);
    if (pendingBreak !== null) {
        const applied = applyPendingBreakToInline(inline, pos, pendingBreak);
        if (applied.unchanged !== true) {
            inline = applied.inline;
            pos = applied.offset;
        }
    }
    let result = insertInlineNodes(inline, pos, pos, pastedInline);
    const preserveInlineContainer = inlineCodeTarget || pasteContext.insideContainer;
    const blankInlineCodePaste = inlineCodeTarget && inlineCodePastedPlainText === '';
    if (pastedDoc.suffix === '\n') {
        const atDocumentEnd = isLastModelLeaf(nextDoc, ordered.start.path)
            && pos === inlineVisibleLength(inline);
        if (atDocumentEnd) {
            if (!preserveInlineContainer || !blankInlineCodePaste) {
                applyPastedTrailingNewline(nextDoc);
            }
        } else if (!preserveInlineContainer) {
            result = replaceInlineRangeWithNodes(
                result.inline, result.caretOffset, result.caretOffset,
                [{type: 'break', kind: 'soft', source: '\n'}],
            );
        }
    }
    const finalized = finalizeInlineInsertion(
        nextDoc, leaf, ordered.start.path, result.inline, result.caretOffset,
        {insideCode: result.insideCode === true},
    );
    return commitState(state, nextDoc, finalized.selection);
}

function pasteIntoInlineBlocks(state, nextDoc, ordered, leaf, pastedDoc, pastedBlocks) {
    const container = resolveWritableBlockContainer(nextDoc, ordered.start.path);
    if (container === null) return state;
    const startBlock = container.blocks[container.relativePath[0]];
    if (startBlock === undefined) return state;
    const pendingBreak = pendingBreakAtSelection(state, ordered);
    let materializePendingCount = 0;
    let trailingPendingCount = 0;
    if (pendingBreak !== null) {
        const inlineLength = inlineVisibleLength(leaf.node.inline ?? []);
        const leadingBoundary = pendingBreak.side === 'leading' && ordered.start.offset === 0;
        const emptyBoundary = inlineLength === 0 && ordered.start.offset === 0;
        if (leadingBoundary || emptyBoundary) {
            materializePendingCount = Math.max(1, pendingBreak.count ?? 1);
        } else if (pendingBreak.side === 'trailing'
            && ordered.start.offset === inlineLength && inlineLength > 0) {
            trailingPendingCount = Math.max(1, pendingBreak.count ?? 1);
        }
    }
    const originalGap = startBlock.gapBefore;
    const prefixBlocks = takeBlocksSide(
        container.blocks, container.relativePath, ordered.start.offset, 'before',
    );
    const suffixBlocks = takeBlocksSide(
        container.blocks, container.relativePath, ordered.start.offset, 'after',
    );
    const atDocumentEnd = isInsertionAtDocumentEnd(nextDoc, container, suffixBlocks);
    deleteSourcesAlongPath(nextDoc, ordered.start.path);
    const insertedBlocks = cloneDocument(pastedBlocks);
    if (materializePendingCount > 0) {
        prependHardBreaksToFirstInlineTarget(insertedBlocks, materializePendingCount);
    }
    let trailingGapOverride = null;
    if (trailingPendingCount > 0 && insertedBlocks.length > 0) {
        const firstInserted = insertedBlocks[0];
        const prefixTail = prefixBlocks.at(-1) ?? null;
        if (trailingPendingCount === 1
            && suffixBlocks.length === 0
            && firstInserted.type === 'paragraph'
            && inlineVisibleLength(firstInserted.inline ?? []) > 0
            && prefixTail?.type === 'paragraph') {
            prefixTail.inline = [
                ...(prefixTail.inline ?? []),
                {type: 'break', kind: 'soft', source: '\n'},
                ...(firstInserted.inline ?? []),
            ];
            delete prefixTail.source;
            insertedBlocks.shift();
        } else if (trailingPendingCount >= 2) {
            trailingGapOverride = '\n'.repeat(trailingPendingCount);
        } else {
            prependHardBreaksToFirstInlineTarget(insertedBlocks, 1);
        }
    }
    const insertedStart = prefixBlocks.length;
    insertedBlocks.forEach((block, index) => {
        block.gapBefore = index === 0
            ? (trailingGapOverride ?? (prefixBlocks.length > 0 ? '\n\n' : (originalGap ?? '\n\n')))
            : '\n\n';
    });
    if (suffixBlocks.length > 0) suffixBlocks[0].gapBefore = '\n\n';
    container.blocks.splice(0, container.blocks.length, ...prefixBlocks, ...insertedBlocks, ...suffixBlocks);
    if (pastedDoc.suffix === '\n' && atDocumentEnd) applyPastedTrailingNewline(nextDoc);
    const insertedEnd = insertedStart + insertedBlocks.length - 1;
    const newLeaves = collectModelLeaves(nextDoc);
    const insertedLeaves = newLeaves.filter((entry) => (
        isLeafInsidePrefix(entry, container.prefix)
        && entry.path[container.prefix.length] >= insertedStart
        && entry.path[container.prefix.length] <= insertedEnd
    ));
    const lastInserted = insertedLeaves.at(-1);
    let caretPath = [0];
    let caretLength = 0;
    if (lastInserted !== undefined) {
        caretPath = lastInserted.path;
        caretLength = lastInserted.length;
    } else {
        const nextLeaf = newLeaves.find((entry) => (
            isLeafInsidePrefix(entry, container.prefix)
            && entry.path[container.prefix.length] > insertedEnd
        ));
        if (nextLeaf !== undefined) {
            caretPath = nextLeaf.path;
        } else if (newLeaves.length > 0) {
            caretPath = newLeaves[Math.min(insertedStart, newLeaves.length - 1)].path;
        }
    }
    return commitState(state, nextDoc, selectionAtLeaf(caretPath, caretLength));
}

export function pasteMarkdown(state, markdown) {
    const text = String(markdown ?? '').replace(/\r\n?/g, '\n');
    if (text === '') return state;
    const nextDoc = cloneDocument(state.document);
    let selection = normalizeSelection(nextDoc, state.selection);
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        selection = materializeBlockEscape(nextDoc, selection);
    }
    if (serializeDocument(nextDoc) === '') return pasteIntoEmptyDocument(state, text);
    const pastedDoc = parseDocument(text);
    const pastedLeaves = collectModelLeaves(pastedDoc);
    const inlineCodeTargetInfo = inlineCodePasteTarget(nextDoc, selection);
    if (inlineCodeTargetInfo !== null && !selectionIsCollapsed(selection)) {
        return pasteIntoInlineCodeSelection(
            state, nextDoc, selection, pastedDoc, text, inlineCodeTargetInfo,
        );
    }
    let ordered = orderedSelection(nextDoc, selection);
    if (!anchorsEqual(ordered.start, ordered.end)) {
        const deleted = deleteSelectionPreservingInlineCode(
            nextDoc, createSelection(ordered.start, ordered.end),
        );
        if (deleted === null) return state;
        selection = deleted.selection;
        ordered = orderedSelection(nextDoc, selection);
    }
    const leaf = locateLeaf(nextDoc, ordered.start.path);
    if (leaf === null) return state;
    if (leaf.kind === 'code') {
        const content = String(leaf.node.content ?? '');
        const plain = pastedLeaves.length > 0 ? parsedDocumentPlainText(pastedDoc) : text;
        const startOffset = ordered.start.offset;
        setCodeContent(nextDoc, ordered.start.path, content.slice(0, startOffset) + plain + content.slice(startOffset));
        return commitState(
            state, nextDoc, selectionAtLeaf(ordered.start.path, startOffset + plain.length),
        );
    }
    const pastedBlocks = pastedDoc.blocks;
    let simpleInlinePaste = pastedBlocks.length === 1
        && pastedBlocks[0].type === 'paragraph'
        && pastedDoc.prefix === ''
        && pastedLeaves.length <= 1
        && (pastedDoc.suffix === '' || pastedDoc.suffix === '\n');
    const pastedInline = pastedBlocks[0]?.type === 'paragraph' ? (pastedBlocks[0].inline ?? []) : [];
    const initialPastedPlainText = pastedInline.length > 0
        && pastedInline.every((node) => node.type === 'text')
        ? inlineVisibleText(pastedInline)
        : null;
    const inlineCodeTarget = inlineCodeTargetInfo !== null
        || (isInlineLeaf(leaf)
            && selectionIsCollapsed(selection)
            && inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.anchor));
    let inlineCodePastedPlainText = null;
    if (inlineCodeTarget) {
        inlineCodePastedPlainText = flattenedInlinePasteText(pastedDoc, text);
        simpleInlinePaste = true;
    }
    const pasteContext = isInlineLeaf(leaf)
        ? inlinePasteTargetContext(leaf.node.inline ?? [], ordered.start.offset, ordered.start.offset)
        : {insideContainer: false, insideLink: false};
    if (!inlineCodeTarget
        && simpleInlinePaste
        && pasteContext.insideContainer
        && (inlineNodesContainType(pastedInline, 'break')
            || (pasteContext.insideLink && inlineNodesContainType(pastedInline, 'link')))) {
        simpleInlinePaste = false;
    }
    if (simpleInlinePaste && isInlineLeaf(leaf)) {
        return pasteIntoSingleInlineLeaf(
            state, nextDoc, ordered, selection, leaf, pastedDoc, pastedInline,
            pasteContext, inlineCodeTarget, inlineCodePastedPlainText, initialPastedPlainText,
        );
    }
    if (!isInlineLeaf(leaf)) return state;
    if (pasteContext.insideContainer) {
        const flattened = flattenedInlinePasteText(pastedDoc, text);
        if (flattened === '') return commitState(state, nextDoc, selection);
        const result = insertFlatInlineText(
            state, nextDoc, leaf, ordered.start.offset, ordered.start.offset, flattened,
            {literalText: true},
        );
        return commitState(state, nextDoc, result.selection);
    }
    return pasteIntoInlineBlocks(state, nextDoc, ordered, leaf, pastedDoc, pastedBlocks);
}


/* ------------------------------------------------------------------ */
/* DOM controller prototype                                            */
/* ------------------------------------------------------------------ */

let surfaceCounter = 0;
const editorInstances = new WeakMap();
const surfaceEditorInstances = new WeakMap();

function setElementAttributes(element, attributes) {
    for (const [name, value] of Object.entries(attributes)) {
        setOrRemoveAttribute(element, name, value);
    }
    return element;
}

function setOrRemoveAttribute(element, name, value) {
    if (value === null || value === undefined) {
        element.removeAttribute(name);
    } else {
        element.setAttribute(name, String(value));
    }
}

const SURFACE_TEXT_BLOCK_TAGS = new Set([
    'BLOCKQUOTE', 'DIV', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'HR', 'LI', 'OL', 'P', 'PRE', 'UL',
]);

function readTransferTypes(transfer) {
    if (transfer === null || transfer === undefined) {
        return null;
    }
    try {
        const types = transfer.types;
        if (types === null || types === undefined) {
            return null;
        }
        return Array.from(types, (type) => String(type).toLowerCase());
    } catch {
        return null;
    }
}

function readTransferData(transfer, type) {
    if (transfer === null || transfer === undefined
        || typeof transfer.getData !== 'function') {
        return '';
    }
    try {
        const value = transfer.getData(type);
        return typeof value === 'string' ? value : '';
    } catch {
        return '';
    }
}

function transferMarkdown(transfer) {
    return readTransferData(transfer, 'text/markdown')
        || readTransferData(transfer, 'text/plain');
}

function eventTransfer(event) {
    return event.clipboardData ?? event.dataTransfer ?? null;
}

function eventPastedText(event) {
    const markdown = transferMarkdown(eventTransfer(event));
    if (markdown !== '') return markdown;
    return typeof event.data === 'string' ? event.data : '';
}

function isUnreadableTextTransfer(transfer) {
    if (transfer === null || transfer === undefined) {
        return true;
    }
    const types = readTransferTypes(transfer);
    if (types === null || types.length === 0) {
        return true;
    }
    if (!types.includes('text/plain') && !types.includes('text/markdown')) {
        return false;
    }
    return transferMarkdown(transfer) === '';
}

function surfaceLinearText(root, point = null) {
    const parts = [];
    let length = 0;
    let lastCharacter = '';
    let pointOffset = null;
    const append = (text) => {
        if (text === '') return;
        parts.push(text);
        length += text.length;
        lastCharacter = text[text.length - 1];
    };
    const blockBreak = () => {
        if (length > 0 && lastCharacter !== '\n') append('\n');
    };
    const recordPoint = () => {
        if (point !== null && pointOffset === null) {
            pointOffset = length;
        }
    };
    const walk = (node) => {
        if (node.nodeType === Node.TEXT_NODE) {
            const value = String(node.nodeValue ?? '');
            if (point !== null && node === point.node) {
                const offset = Math.max(0, Math.min(Number(point.offset) || 0, value.length));
                append(value.slice(0, offset));
                recordPoint();
                append(value.slice(offset));
                return;
            }
            append(value);
            return;
        }
        if (node.nodeType !== Node.ELEMENT_NODE && node.nodeType !== Node.DOCUMENT_FRAGMENT_NODE) {
            return;
        }
        const element = node.nodeType === Node.ELEMENT_NODE ? node : null;
        if (element !== null && element !== root) {
            if (element.hasAttribute('data-wysiwyg-caret-anchor')
                || element.hasAttribute('data-wysiwyg-placeholder')
                || element.hasAttribute('data-wysiwyg-pending-break')) {
                if (point !== null && node === point.node) recordPoint();
                return;
            }
            if (element.tagName === 'BR') {
                if (point !== null && node === point.node) recordPoint();
                append('\n');
                return;
            }
        }
        const isBlock = element !== null && element !== root
            && SURFACE_TEXT_BLOCK_TAGS.has(element.tagName);
        if (isBlock) blockBreak();
        const children = node.childNodes ?? [];
        if (point !== null && node === point.node && node.nodeType === Node.ELEMENT_NODE) {
            const limit = Math.max(0, Math.min(Number(point.offset) || 0, children.length));
            for (let index = 0; index < limit; index++) {
                walk(children[index]);
            }
            recordPoint();
            for (let index = limit; index < children.length; index++) {
                walk(children[index]);
            }
        } else {
            for (const child of children) {
                walk(child);
            }
        }
        if (isBlock && lastCharacter !== '\n') {
            append('\n');
        }
    };
    walk(root);
    return {
        text: parts.join(''),
        pointOffset: point === null ? null : pointOffset,
    };
}

function setCustomClipboardData(data, clipboard, atomic) {
    const customTypes = [
        ['text/markdown', clipboard.markdown],
        ['text/x-wysiwyg-plain', clipboard.plain],
    ];
    if (atomic) {
        try {
            for (const [type, value] of customTypes) {
                data.setData(type, value);
            }
        } catch {
            // Optional custom types.
        }
        return;
    }
    for (const [type, value] of customTypes) {
        try {
            data.setData(type, value);
        } catch {
            // Optional custom types.
        }
    }
}

export function attachCanonicalWysiwygEditor(control, options = {}) {
    if (!(control instanceof HTMLTextAreaElement) && !(control instanceof HTMLInputElement)) {
        throw new TypeError('Canonical WYSIWYG editor requires an input or textarea control.');
    }
    const existing = editorInstances.get(control);
    if (existing !== undefined) {
        return existing;
    }

    const {
        ariaLabel = null,
        label = null,
        className = '',
    } = options;

    const wrapper = setElementAttributes(
        makeElement('div', ['wysiwyg-editor', className].filter(Boolean).join(' ')),
        {'data-wysiwyg-editor': ''},
    );
    const toolbar = setElementAttributes(
        makeElement('div', 'wysiwyg-toolbar'),
        {role: 'toolbar', 'aria-label': 'Formatting'},
    );
    const toolbarButtons = new Map(TOOLBAR_COMMANDS.map((command) => {
        const button = makeElement('button', 'wysiwyg-toolbar-button');
        button.type = 'button';
        button.textContent = command.text;
        setElementAttributes(button, {
            'aria-label': command.label,
            title: command.title,
            'aria-pressed': 'false',
            'data-wysiwyg-command': command.name,
            tabindex: '-1',
        });
        toolbar.append(button);
        return [command.name, button];
    }));

    const surface = makeElement('div', 'wysiwyg-surface field-input');
    surface.id = control.id !== '' ? `${control.id}-wysiwyg` : `wysiwyg-surface-${++surfaceCounter}`;
    setElementAttributes(surface, {
        contenteditable: 'true',
        role: 'textbox',
        'aria-multiline': 'true',
        'data-wysiwyg-surface': '',
        spellcheck: 'true',
    });

    const associatedLabels = control.labels !== undefined
        ? [...new Set(control.labels)]
        : [];
    const labelRoot = control.getRootNode();
    if (labelRoot !== null && typeof labelRoot.querySelectorAll === 'function') {
        for (const labelElement of labelRoot.querySelectorAll('label')) {
            if (!associatedLabels.includes(labelElement)
                && ((control.id !== '' && labelElement.getAttribute('for') === control.id)
                    || labelElement.contains(control))) {
                associatedLabels.push(labelElement);
            }
        }
    }
    const resolvedLabel = ariaLabel ?? label
        ?? control.getAttribute('aria-label')
        ?? associatedLabels[0]?.textContent?.trim()
        ?? control.getAttribute('name')
        ?? 'Rich text editor';
    surface.setAttribute('aria-label', resolvedLabel);
    const placeholder = control.getAttribute('placeholder');
    if (placeholder !== null && placeholder !== '') {
        surface.setAttribute('data-placeholder', placeholder);
    }
    const maxLengthAttribute = control.getAttribute('maxlength');
    const maxLength = maxLengthAttribute !== null && /^\d+$/.test(maxLengthAttribute)
        ? Number.parseInt(maxLengthAttribute, 10)
        : null;
    setOrRemoveAttribute(surface, 'maxlength', maxLengthAttribute);
    const errorElement = control.closest('.field')?.querySelector('.field-error') ?? null;
    const originalErrorId = errorElement?.getAttribute('id') ?? null;
    let assignedErrorId = false;

    const originalParent = control.parentNode;
    const originalNextSibling = control.nextSibling;
    const originalTabIndex = control.getAttribute('tabindex');
    const originalAriaHidden = control.getAttribute('aria-hidden');
    const labelBindings = associatedLabels.map((labelElement) => ({
        labelElement,
        originalFor: labelElement.getAttribute('for'),
    }));
    const eventBindings = [];

    function bindEvent(target, type, handler) {
        target.addEventListener(type, handler);
        eventBindings.push({target, type, handler});
    }

    function bindActiveEvent(target, type, handler) {
        bindEvent(target, type, (event) => {
            if (!destroyed) {
                handler(event);
            }
        });
    }

    function unbindEvents() {
        for (const {target, type, handler} of eventBindings) {
            target.removeEventListener(type, handler);
        }
        eventBindings.length = 0;
    }

    function restoreControlAttributes() {
        control.classList.remove('wysiwyg-source');
        setOrRemoveAttribute(control, 'tabindex', originalTabIndex);
        setOrRemoveAttribute(control, 'aria-hidden', originalAriaHidden);
        unbindEvents();
        for (const {labelElement, originalFor} of labelBindings) {
            setOrRemoveAttribute(labelElement, 'for', originalFor);
        }
        if (errorElement !== null && assignedErrorId) {
            setOrRemoveAttribute(errorElement, 'id', originalErrorId);
        }
    }

    function handleLabelClick(event) {
        event.preventDefault();
        surface.focus({preventScroll: true});
        applySelectionToDom(surface, state.document, state.selection);
    }
    for (const {labelElement} of labelBindings) {
        labelElement.setAttribute('for', surface.id);
        bindActiveEvent(labelElement, 'click', handleLabelClick);
    }
    control.classList.add('wysiwyg-source');
    control.setAttribute('tabindex', '-1');
    control.setAttribute('aria-hidden', 'true');
    if (originalParent !== null) {
        originalParent.insertBefore(wrapper, control);
        wrapper.append(toolbar, control, surface);
    } else {
        wrapper.append(toolbar, control, surface);
    }

    let state = null;
    let destroyed = false;
    let internalControlUpdate = false;
    let composing = false;
    let compositionSelection = null;
    let syncingSelection = false;
    let syncingDom = false;
    let validationObserver = null;
    let lastSyncedValue = null;
    let nativePaste = null;
    let nativePasteTimer = null;

    try {
        state = createEditorState(String(control.value ?? ''), {maxLength});
        lastSyncedValue = String(control.value ?? '');
    } catch (error) {
        restoreControlAttributes();
        if (originalParent !== null) {
            originalParent.insertBefore(control, originalNextSibling);
        } else if (control.parentNode === wrapper) {
            wrapper.removeChild(control);
        }
        wrapper.remove();
        throw error;
    }

    function syncControlValue() {
        const raw = serializeDocument(state.document);
        const changed = raw !== String(control.value ?? '');
        lastSyncedValue = raw;
        if (!changed) return false;
        internalControlUpdate = true;
        try {
            control.value = raw;
            control.dispatchEvent(new Event('input', {bubbles: true}));
        } finally {
            internalControlUpdate = false;
        }
        return true;
    }

    function updateToolbar() {
        if (destroyed) return;
        const formatting = activeFormatting(state);
        for (const [name, button] of toolbarButtons) {
            const active = INLINE_COMMANDS.has(name)
                ? formatting.inline[name] === true
                : formatting.block[name] === true;
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
            button.classList.toggle('wysiwyg-toolbar-button--active', active);
        }
    }

    function updateLayout() {
        if (destroyed) return;
        const raw = serializeDocument(state.document);
        setOrRemoveAttribute(
            surface,
            'data-empty',
            raw === '' && placeholder !== null && placeholder !== '' ? 'true' : null,
        );
        if (control instanceof HTMLTextAreaElement) {
            control.style.height = `${surface.scrollHeight}px`;
        }
    }

    function syncValidation() {
        if (destroyed) return;
        setOrRemoveAttribute(
            surface,
            'aria-invalid',
            control.getAttribute('aria-invalid') === 'true' ? 'true' : null,
        );
        const describedBy = new Set(
            (control.getAttribute('aria-describedby') ?? '').split(/\s+/).filter(Boolean),
        );
        if (errorElement !== null) {
            if (errorElement.id === '') {
                errorElement.id = `${surface.id}-error`;
                assignedErrorId = true;
            }
            describedBy.add(errorElement.id);
        }
        setOrRemoveAttribute(
            surface,
            'aria-describedby',
            describedBy.size > 0 ? [...describedBy].join(' ') : null,
        );
    }

    function renderPendingBreakArtifacts() {
        const pending = state.pendingBreak;
        if (pending === null || pending === undefined) return;
        const modelLeaves = collectModelLeaves(state.document);
        const leafIndex = modelLeaves.findIndex((leaf) => sameLeafPath(leaf.path, pending.path));
        if (leafIndex === -1) return;
        const domLeaf = collectDomLeaves(surface)[leafIndex];
        if (domLeaf === undefined || domLeaf.kind !== 'inline') return;
        const container = domLeaf.domNode;
        const count = Math.max(1, pending.count ?? 1);
        const pendingBreaks = Array.from({length: count}, () => setElementAttributes(
            makeElement('br'),
            {'data-wysiwyg-pending-break': '', 'data-wysiwyg-break': 'soft'},
        ));
        if (pending.side === 'leading') {
            const first = container.firstChild;
            for (const br of pendingBreaks) container.insertBefore(br, first);
            return;
        }
        if ((modelLeaves[leafIndex].length ?? 0) === 0) {
            for (const child of [...container.children].filter((node) => (
                node.tagName === 'BR' && node.hasAttribute('data-wysiwyg-placeholder')
            ))) {
                child.remove();
            }
        }
        const anchor = setElementAttributes(makeElement('span'), {
            'data-wysiwyg-caret-anchor': '',
            'aria-hidden': 'true',
        });
        anchor.append(document.createTextNode(' '));
        const guard = setElementAttributes(makeElement('br'), {'data-wysiwyg-placeholder': ''});
        const nestedList = [...container.children].find((child) => (
            child.tagName === 'UL' || child.tagName === 'OL'
        )) ?? null;
        for (const node of [...pendingBreaks, anchor, guard]) {
            if (nestedList === null) container.append(node);
            else container.insertBefore(node, nestedList);
        }
    }

    function renderSurface() {
        syncingDom = true;
        try {
            const fragment = renderDocumentFragment(state.document);
            surface.replaceChildren();
            surface.append(fragment);
            renderPendingBreakArtifacts();
        } finally {
            syncingDom = false;
        }
        updateToolbar();
        updateLayout();
        syncValidation();
    }

    function applyModelSelection() {
        syncingSelection = true;
        try {
            applySelectionToDom(surface, state.document, state.selection, window.getSelection());
        } catch {
            // Empty or detached surfaces fall back to their first leaf.
        } finally {
            syncingSelection = false;
        }
    }

    function applyStateToDom() {
        renderSurface();
        applyModelSelection();
        syncControlValue();
    }

    function loadControlValue(raw) {
        state = createEditorState(raw, {maxLength});
        lastSyncedValue = raw;
        renderSurface();
        applyModelSelection();
    }

    function renderFromControl() {
        if (destroyed) return;
        const raw = String(control.value ?? '');
        if (state === null || raw !== serializeDocument(state.document)) {
            state = createEditorState(raw, {maxLength});
        }
        lastSyncedValue = raw;
        renderSurface();
        applyModelSelection();
    }

    function handleControlInput() {
        if (!internalControlUpdate) {
            const raw = String(control.value ?? '');
            if (raw !== lastSyncedValue) {
                loadControlValue(raw);
                return;
            }
        }
        updateLayout();
        syncValidation();
    }

    function handleSurfaceClick(event) {
        const link = event.target instanceof Element ? event.target.closest('a') : null;
        if (link !== null && surface.contains(link)) {
            event.preventDefault();
        }
    }

    function domSelectionInside(domSelection) {
        return domSelection !== null && domSelection.rangeCount > 0
            && domSelection.anchorNode !== null && domSelection.focusNode !== null
            && (surface.contains(domSelection.anchorNode) || domSelection.anchorNode === surface)
            && (surface.contains(domSelection.focusNode) || domSelection.focusNode === surface);
    }

    function mappedDomSelection(domSelection) {
        try {
            return domSelectionToModel(surface, state.document, domSelection);
        } catch {
            return null;
        }
    }

    function syncSelectionFromDom() {
        if (composing || syncingSelection || destroyed || nativePaste !== null) return;
        const domSelection = window.getSelection();
        if (!domSelectionInside(domSelection)) return;
        const mapped = mappedDomSelection(domSelection);
        if (mapped === null) return;
        const previous = state;
        const next = updateSelection(previous, mapped.anchor, mapped.focus);
        if (next !== previous) {
            const pendingChanged = !pendingBreakEqual(previous.pendingBreak, next.pendingBreak);
            state = next;
            if (pendingChanged) applyStateToDom();
            else updateToolbar();
        }
    }

    function clearNativePaste() {
        if (nativePasteTimer !== null) {
            window.clearTimeout(nativePasteTimer);
            nativePasteTimer = null;
        }
        nativePaste = null;
    }

    function buildLinearPasteSnapshot(anchor, focus) {
        const anchorOffset = anchor.pointOffset ?? 0;
        const focusOffset = focus.pointOffset ?? 0;
        return {
            state,
            preText: anchor.text,
            startOffset: Math.min(anchorOffset, focusOffset),
            endOffset: Math.max(anchorOffset, focusOffset),
        };
    }

    function beginNativePaste() {
        if (nativePaste !== null) {
            return true;
        }
        let domSelection = window.getSelection();
        if (!domSelectionInside(domSelection)) {
            applyModelSelection();
            domSelection = window.getSelection();
        }
        if (!domSelectionInside(domSelection)) {
            return false;
        }
        const anchor = surfaceLinearText(surface, {
            node: domSelection.anchorNode,
            offset: domSelection.anchorOffset,
        });
        const focus = surfaceLinearText(surface, {
            node: domSelection.focusNode,
            offset: domSelection.focusOffset,
        });
        const pending = buildLinearPasteSnapshot(anchor, focus);
        nativePaste = pending;
        nativePasteTimer = window.setTimeout(() => {
            if (nativePaste === pending) {
                nativePaste = null;
                nativePasteTimer = null;
            }
        }, 0);
        return true;
    }

    function canonicalNativePasteSnapshot() {
        if (state === null) {
            return null;
        }
        const root = document.createElement('div');
        root.append(renderDocumentFragment(state.document));
        try {
            const anchorPoint = modelPointToDom(root, state.document, state.selection.anchor);
            const focusPoint = modelPointToDom(root, state.document, state.selection.focus);
            const anchor = surfaceLinearText(root, {
                node: anchorPoint.node,
                offset: anchorPoint.offset,
            });
            const focus = surfaceLinearText(root, {
                node: focusPoint.node,
                offset: focusPoint.offset,
            });
            return buildLinearPasteSnapshot(anchor, focus);
        } catch {
            return null;
        }
    }

    function finishNativePaste(event) {
        const pending = nativePaste;
        clearNativePaste();
        let text = eventPastedText(event);
        if (text === '') {
            const post = surfaceLinearText(surface).text;
            const prefix = pending.preText.slice(0, pending.startOffset);
            const suffix = pending.preText.slice(pending.endOffset);
            if (post.length >= prefix.length + suffix.length
                && post.startsWith(prefix)
                && post.endsWith(suffix)) {
                text = post.slice(prefix.length, post.length - suffix.length);
            }
        }
        state = text === '' ? pending.state : pasteMarkdown(pending.state, text);
        applyStateToDom();
    }

    function runTransition(transition, syncFromDom = true) {
        if (syncFromDom) syncSelectionFromDom();
        const previous = state;
        const next = transition(previous);
        if (next === previous) {
            updateToolbar();
            return false;
        }
        const documentChanged = next.document !== previous.document;
        const pendingChanged = !pendingBreakEqual(previous.pendingBreak, next.pendingBreak);
        state = next;
        if (documentChanged || pendingChanged) applyStateToDom();
        else updateToolbar();
        return true;
    }

    function setModelSelection(anchor, focus = anchor) {
        const previous = state;
        state = updateSelection(previous, anchor, focus);
        if (!pendingBreakEqual(previous.pendingBreak, state.pendingBreak)) renderSurface();
        applySelectionToDom(surface, state.document, state.selection, window.getSelection());
        updateToolbar();
    }

    function handleSelectionChange() {
        if (composing || syncingSelection || syncingDom || nativePaste !== null) return;
        const domSelection = window.getSelection();
        if (!domSelectionInside(domSelection)) return;
        const previous = state;
        syncSelectionFromDom();
        if (state !== previous) {
            applySelectionToDom(surface, state.document, state.selection, domSelection);
        }
    }

    const inputTransitions = new Map([
        ['insertLineBreak', insertLineBreak], ['insertParagraph', pressEnter],
        ['deleteWordBackward', deleteWordBackward], ['deleteWordForward', deleteWordForward],
        ['deleteContentBackward', deleteBackward], ['deleteSoftLineBackward', deleteBackward],
        ['deleteHardLineBackward', deleteBackward], ['deleteContentForward', deleteForward],
        ['deleteSoftLineForward', deleteForward], ['deleteHardLineForward', deleteForward],
        ['historyUndo', undo], ['historyRedo', redo],
    ]);
    const formatInputCommands = new Map([
        ['formatBold', 'bold'], ['formatItalic', 'italic'], ['formatUnderline', 'underline'],
    ]);

    function handleBeforeInput(event) {
        if (composing || event.isComposing) {
            return;
        }
        const inputType = event.inputType;
        if (inputType === 'insertCompositionText') {
            return;
        }
        syncSelectionFromDom();
        if (inputType === 'insertText' || inputType === 'insertReplacementText') {
            const data = typeof event.data === 'string' ? event.data : '';
            if (data !== '') {
                event.preventDefault();
                runTransition((current) => insertText(current, data));
                return;
            }
            const markdown = transferMarkdown(eventTransfer(event));
            if (markdown !== '') {
                event.preventDefault();
                runTransition((current) => pasteMarkdown(current, markdown));
                return;
            }
            if (isUnreadableTextTransfer(eventTransfer(event)) && beginNativePaste()) {
                return;
            }
            event.preventDefault();
            return;
        }
        if (inputType === 'insertFromPaste' || inputType === 'insertFromPasteAsQuotation') {
            const markdown = eventPastedText(event);
            if (markdown !== '') {
                clearNativePaste();
                event.preventDefault();
                runTransition((current) => pasteMarkdown(current, markdown));
                return;
            }
            if (nativePaste !== null) {
                return;
            }
            if (isUnreadableTextTransfer(eventTransfer(event)) && beginNativePaste()) {
                return;
            }
            event.preventDefault();
            return;
        }
        if (inputType === 'insertFromDrop') {
            event.preventDefault();
            const markdown = eventPastedText(event);
            if (markdown !== '') {
                runTransition((current) => pasteMarkdown(current, markdown));
            }
            return;
        }
        const transition = inputTransitions.get(inputType);
        if (transition !== undefined) {
            event.preventDefault();
            runTransition(transition);
            return;
        }
        const command = formatInputCommands.get(inputType);
        if (command !== undefined) {
            event.preventDefault();
            runTransition((current) => applyCommand(current, command));
            return;
        }
        // Any unhandled non-composition input must not mutate the DOM outside
        // the canonical model.
        event.preventDefault();
    }

    function exitInlineCodeBoundaryOnArrow(event) {
        if (event.shiftKey || event.ctrlKey || event.metaKey || event.altKey) return false;
        if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return false;
        syncSelectionFromDom();
        const selection = state.selection;
        if (!selectionIsCollapsed(selection)
            || selection.anchor.affinity !== 'inside-code') {
            return false;
        }
        const anchor = selection.anchor;
        const leaf = locateLeaf(state.document, anchor.path);
        if (!isInlineLeaf(leaf)) return false;
        const inline = leaf.node.inline ?? [];
        const {atStart, atEnd} = inlineCodeAtOffset(inline, anchor.offset);
        const atBoundary = event.key === 'ArrowRight' ? atEnd : atStart;
        if (!atBoundary) return false;
        event.preventDefault();
        const outside = createAnchor(anchor.path, anchor.offset);
        state = updateSelection(state, outside, outside);
        applyModelSelection();
        updateToolbar();
        return true;
    }

    function handleKeydown(event) {
        if (composing || event.isComposing) return;
        if (exitInlineCodeBoundaryOnArrow(event)) return;
        const hasDeleteModifier = event.ctrlKey || event.metaKey || event.altKey;
        if (hasDeleteModifier && (event.key === 'Backspace' || event.key === 'Delete')) {
            event.preventDefault();
            runTransition(event.key === 'Delete' ? deleteWordForward : deleteWordBackward);
            return;
        }
        const modifier = event.ctrlKey || event.metaKey;
        if (modifier && !event.altKey) {
            const key = event.key.toLowerCase();
            if (key === 'z' && !event.shiftKey) {
                event.preventDefault();
                runTransition(undo);
                return;
            }
            if ((key === 'z' && event.shiftKey) || (key === 'y' && !event.shiftKey)) {
                event.preventDefault();
                runTransition(redo);
                return;
            }
            if (key === 'a') {
                event.preventDefault();
                syncSelectionFromDom();
                const leaves = collectModelLeaves(state.document);
                if (leaves.length > 0) {
                    const first = createAnchor(leaves[0].path, 0);
                    const lastPath = leaves.at(-1);
                    setModelSelection(first, createAnchor(lastPath.path, lastPath.length));
                }
                return;
            }
            const command = {'b': 'bold', 'i': 'italic', 'u': 'underline'}[key];
            if (command !== undefined) {
                event.preventDefault();
                runTransition((current) => applyCommand(current, command));
                return;
            }
            return;
        }
        if (event.key === 'Tab' && !event.altKey) {
            syncSelectionFromDom();
            if (!selectionWithinListItems(state.document, state.selection)) {
                return;
            }
            event.preventDefault();
            runTransition(event.shiftKey ? outdentList : indentList, false);
            return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            runTransition((current) => (
                event.shiftKey ? insertLineBreak(current) : pressEnter(current)
            ));
            return;
        }
        const keyTransition = {
            Backspace: deleteBackward,
            Delete: deleteForward,
            Escape: applyEscape,
        }[event.key];
        if (keyTransition !== undefined) {
            event.preventDefault();
            runTransition(keyTransition);
            return;
        }
        // Native caret movement is reflected through selectionchange.
    }


    function writeClipboard(event, clipboard, combined) {
        const data = event.clipboardData ?? event.dataTransfer;
        if (data === null || data === undefined) {
            return false;
        }
        event.preventDefault();
        data.setData('text/plain', clipboard.markdown);
        setCustomClipboardData(data, clipboard, combined);
        return true;
    }

    function handleCopy(event) {
        syncSelectionFromDom();
        writeClipboard(event, copySelection(state), false);
    }

    function handleCut(event) {
        syncSelectionFromDom();
        const clipboard = copySelection(state);
        if (!writeClipboard(event, clipboard, true)) {
            return;
        }
        const result = cutSelection(state);
        if (result.state !== state) {
            state = result.state;
            applyStateToDom();
        }
    }

    function handlePaste(event) {
        syncSelectionFromDom();
        const markdown = eventPastedText(event);
        if (markdown !== '') {
            event.preventDefault();
            runTransition((current) => pasteMarkdown(current, markdown));
            return;
        }
        if (isUnreadableTextTransfer(eventTransfer(event)) && beginNativePaste()) {
            return;
        }
        event.preventDefault();
    }

    function handleDragOver(event) {
        event.preventDefault();
        const types = event.dataTransfer?.types ?? [];
        if ((types.includes('text/plain') || types.includes('text/markdown'))
            && event.dataTransfer !== null && event.dataTransfer !== undefined) {
            event.dataTransfer.dropEffect = 'copy';
        }
    }

    function handleDrop(event) {
        event.preventDefault();
        const data = event.dataTransfer;
        if (data === null || data === undefined) return;
        if ((data.types ?? []).includes('Files')) return;
        const markdown = transferMarkdown(data);
        if (markdown === '') return;
        const range = typeof document.caretRangeFromPoint === 'function'
            ? document.caretRangeFromPoint(event.clientX, event.clientY)
            : null;
        const previousState = state;
        let targetState = state;
        if (range !== null && surface.contains(range.startContainer)) {
            try {
                const anchor = domPointToModel(
                    surface, state.document, range.startContainer, range.startOffset,
                );
                targetState = updateSelection(state, anchor, anchor);
            } catch {
                syncSelectionFromDom();
                targetState = state;
            }
        } else {
            syncSelectionFromDom();
            targetState = state;
        }
        const nextState = pasteMarkdown(targetState, markdown);
        if (nextState === targetState) {
            state = previousState;
            updateToolbar();
            return;
        }
        state = nextState;
        applyStateToDom();
    }

    function handleCompositionStart() {
        syncSelectionFromDom();
        composing = true;
        compositionSelection = cloneSelection(state.selection);
    }

    function handleCompositionEnd(event) {
        composing = false;
        const data = typeof event.data === 'string' ? event.data : '';
        const savedSelection = compositionSelection ?? cloneSelection(state.selection);
        compositionSelection = null;
        state = {...state, selection: normalizeSelection(state.document, savedSelection)};
        if (data !== '') {
            state = insertText(state, data, {includeTrailingBoundary: true});
        }
        applyStateToDom();
    }

    function handleInput(event) {
        if (composing || event.isComposing) {
            return;
        }
        // Trusted typing goes through beforeinput (which is prevented), while
        // execCommand, autofill, and synthetic test input can mutate the DOM
        // and fire input without beforeinput. Reconcile those from the event
        // data against the model selection instead of trusting DOM state.
        const inputType = event.inputType;
        if (syncingDom) {
            return;
        }
        if (nativePaste !== null) {
            finishNativePaste(event);
            return;
        }
        const runInputTransition = (transition) => {
            if (!runTransition(transition, false)) {
                // Native input already mutated the surface; restore the
                // deterministic model projection when the transaction was
                // rejected (for example by maxlength).
                applyStateToDom();
            }
        };
        if (inputType === 'insertText' || inputType === 'insertReplacementText') {
            if (typeof event.data === 'string' && event.data !== '') {
                runInputTransition((current) => insertText(current, event.data));
                return;
            }
            const markdown = transferMarkdown(eventTransfer(event));
            if (markdown !== '') {
                runInputTransition((current) => pasteMarkdown(current, markdown));
                return;
            }
        }
        if (inputType === 'insertFromPaste'
            || inputType === 'insertFromPasteAsQuotation') {
            const markdown = eventPastedText(event);
            if (markdown !== '') {
                runInputTransition((current) => pasteMarkdown(current, markdown));
                return;
            }
            if (isUnreadableTextTransfer(eventTransfer(event))) {
                const pending = canonicalNativePasteSnapshot();
                if (pending !== null) {
                    nativePaste = pending;
                    finishNativePaste(event);
                }
            }
            return;
        }
        if (inputType === 'insertFromDrop') {
            const markdown = eventPastedText(event);
            if (markdown !== '') {
                runInputTransition((current) => pasteMarkdown(current, markdown));
            }
            return;
        }
        // Synthetic input events intentionally do not reconcile history commands.
        const transition = inputType === 'historyUndo' || inputType === 'historyRedo'
            ? undefined
            : inputTransitions.get(inputType);
        if (transition !== undefined) {
            runInputTransition(transition);
        }
    }

    function handleToolbarMouseDown(event) {
        event.preventDefault();
    }

    function handleToolbarClick(event) {
        const button = event.currentTarget;
        const command = button.getAttribute('data-wysiwyg-command');
        if (command === null) {
            return;
        }
        syncSelectionFromDom();
        surface.focus({preventScroll: true});
        runTransition((current) => applyCommand(current, command));
    }

    const selectionListener = handleSelectionChange;
    bindActiveEvent(document, 'selectionchange', selectionListener);
    bindActiveEvent(control, 'input', handleControlInput);
    for (const [type, handler] of Object.entries({
        beforeinput: handleBeforeInput,
        keydown: handleKeydown,
        keyup: handleSelectionChange,
        mouseup: handleSelectionChange,
        click: handleSurfaceClick,
        copy: handleCopy,
        cut: handleCut,
        paste: handlePaste,
        dragover: handleDragOver,
        drop: handleDrop,
        compositionstart: handleCompositionStart,
        compositionend: handleCompositionEnd,
        input: handleInput,
    })) {
        bindActiveEvent(surface, type, handler);
    }
    for (const button of toolbarButtons.values()) {
        bindEvent(button, 'mousedown', handleToolbarMouseDown);
        bindActiveEvent(button, 'click', handleToolbarClick);
    }
    if (typeof MutationObserver === 'function') {
        validationObserver = new MutationObserver(() => syncValidation());
        validationObserver.observe(control, {
            attributes: true,
            attributeFilter: ['aria-invalid', 'aria-describedby', 'disabled', 'required'],
        });
        if (errorElement !== null) {
            validationObserver.observe(errorElement, {
                attributes: true,
                attributeFilter: ['id', 'hidden'],
                childList: true,
                characterData: true,
                subtree: true,
            });
        }
    }

    renderSurface();
    syncValidation();
    updateLayout();

    const editor = {
        element: wrapper,
        control,
        surface,
        toolbar,
        render: renderFromControl,
        syncValidation,
        refresh() {
            if (!destroyed) renderFromControl();
        },
        resize() {
            if (destroyed) return;
            if (String(control.value ?? '') !== lastSyncedValue) renderFromControl();
            else updateLayout();
        },
        getState() {
            return state;
        },
        getSelection() {
            return cloneSelection(state.selection);
        },
        captureSelection() {
            const domSelection = destroyed ? null : window.getSelection();
            const mapped = domSelection !== null && domSelectionInside(domSelection)
                ? mappedDomSelection(domSelection)
                : null;
            return cloneSelection(mapped ?? state.selection);
        },
        setSelection(anchor, focus = anchor) {
            setModelSelection(anchor, focus);
        },
        getValue() {
            return String(control.value ?? '');
        },
        serialize() {
            return serializeDocument(state.document);
        },
        setValue(value) {
            if (destroyed) return;
            control.value = String(value ?? '');
            loadControlValue(control.value);
        },
        executeCommand(command) {
            if (destroyed) return;
            syncSelectionFromDom();
            runTransition((current) => applyCommand(current, command));
        },
        focus() {
            surface.focus({preventScroll: true});
        },
        destroy() {
            if (destroyed) return;
            destroyed = true;
            clearNativePaste();
            validationObserver?.disconnect();
            restoreControlAttributes();
            editorInstances.delete(control);
            surfaceEditorInstances.delete(surface);
            if (control.parentNode === wrapper) {
                if (wrapper.parentNode !== null) {
                    wrapper.parentNode.replaceChild(control, wrapper);
                } else {
                    wrapper.removeChild(control);
                    wrapper.remove();
                }
            } else {
                wrapper.remove();
            }
        },
    };
    editorInstances.set(control, editor);
    surfaceEditorInstances.set(surface, editor);
    return editor;
}

export function getCanonicalWysiwygEditor(control) {
    return editorInstances.get(control) ?? null;
}

export function getCanonicalWysiwygEditorBySurface(surface) {
    return surfaceEditorInstances.get(surface) ?? null;
}

export const createCanonicalWysiwygEditor = attachCanonicalWysiwygEditor;
