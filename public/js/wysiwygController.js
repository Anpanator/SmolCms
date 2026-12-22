/**
 * Canonical WYSIWYG controller contract and contenteditable prototype.
 *
 * The controller owns one canonical document model plus an explicit model
 * selection, applies all typing, key, toolbar, clipboard, IME, maxlength, and
 * undo/redo operations as model transactions, and reconciles the deterministic
 * rendered DOM afterwards. Importing this module has no side effects.
 */
import {
    INLINE_FORMAT_MARKERS,
    cloneDocument,
    createEmptyParagraph,
    inlineCodeRanges,
    inlineVisibleLength,
    inlineVisibleText,
    isCleanBlock,
    isCleanInline,
    parseDocument,
    parseInlineSource,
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
    compareAnchors,
    createAnchor,
    createSelection,
    domPointToModel,
    domSelectionToModel,
    normalizeAnchor,
    orderedSelection,
    selectionIsCollapsed,
} from './wysiwygSelection.js';

const INLINE_COMMANDS = new Set([
    'bold', 'italic', 'underline', 'strikethrough', 'spoiler', 'inline-code',
]);

const BLOCK_COMMANDS = new Set([
    'blockquote', 'code-block', 'bullet-list', 'ordered-list', 'heading', 'horizontal-rule',
]);

const INLINE_COMMAND_TYPES = Object.freeze({
    bold: 'strong',
    italic: 'emphasis',
    underline: 'underline',
    strikethrough: 'strike',
    spoiler: 'spoiler',
    'inline-code': 'code',
});

const INLINE_TYPE_COMMANDS = Object.freeze({
    strong: 'bold',
    emphasis: 'italic',
    underline: 'underline',
    strike: 'strikethrough',
    spoiler: 'spoiler',
    code: 'inline-code',
});

const WRAPPER_TYPES = new Set(['strong', 'emphasis', 'underline', 'strike', 'spoiler']);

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

function isWrapperNode(node) {
    return node !== null && typeof node === 'object' && WRAPPER_TYPES.has(node.type);
}

function defaultMarkerForNode(node) {
    if (node.marker !== undefined) {
        return node.marker;
    }
    return INLINE_FORMAT_MARKERS[INLINE_TYPE_COMMANDS[node.type]] ?? '';
}


function deleteSourcesAlongPath(doc, path) {
    if (!Array.isArray(path) || path.length === 0) {
        return;
    }
    let blocks = doc.blocks;
    let blockIndex = path[0];
    let block = blocks[blockIndex];
    if (block !== undefined && block !== null) {
        delete block.source;
    }
    let pos = 1;
    let item = null;
    while (pos < path.length) {
        const key = path[pos];
        if (key === 'children') {
            if (block?.type !== 'blockquote') {
                break;
            }
            blocks = block.contentDoc.blocks;
            blockIndex = path[pos + 1];
            block = blocks[blockIndex];
            if (block !== undefined && block !== null) {
                delete block.source;
            }
            pos += 2;
        } else if (key === 'items') {
            if (block?.type !== 'list') {
                break;
            }
            item = block.items[path[pos + 1]];
            pos += 2;
        } else if (key === 'lists') {
            if (item === null || item === undefined) {
                break;
            }
            blocks = item.children;
            blockIndex = path[pos + 1];
            block = blocks[blockIndex];
            if (block !== undefined && block !== null) {
                delete block.source;
            }
            pos += 2;
        } else {
            break;
        }
    }
}

function locateLeaf(doc, path) {
    if (!Array.isArray(path) || path.length === 0) {
        return null;
    }
    let blocks = doc.blocks;
    let blockIndex = path[0];
    let block = blocks[blockIndex];
    if (block === undefined) {
        return null;
    }
    let pos = 1;
    let item = null;
    let list = null;
    let itemIndex = -1;
    while (pos < path.length) {
        const key = path[pos];
        if (key === 'children') {
            if (block.type !== 'blockquote' || block.contentDoc === undefined) {
                return null;
            }
            blocks = block.contentDoc.blocks;
            blockIndex = path[pos + 1];
            block = blocks[blockIndex];
            if (block === undefined) {
                return null;
            }
            pos += 2;
        } else if (key === 'items') {
            if (block.type !== 'list') {
                return null;
            }
            list = block;
            itemIndex = path[pos + 1];
            item = block.items[itemIndex];
            if (item === undefined) {
                return null;
            }
            pos += 2;
            if (pos === path.length) {
                return {
                    kind: 'inline',
                    node: item,
                    item,
                    list,
                    itemIndex,
                    block: list,
                    blocks,
                    blockIndex,
                    path: [...path],
                };
            }
        } else if (key === 'lists') {
            if (item === null) {
                return null;
            }
            blocks = item.children;
            blockIndex = path[pos + 1];
            block = blocks[blockIndex];
            if (block === undefined) {
                return null;
            }
            pos += 2;
        } else {
            return null;
        }
    }
    if (block.type === 'codeBlock') {
        return {
            kind: 'code',
            node: block,
            block,
            blocks,
            blockIndex,
            path: [...path],
        };
    }
    if (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext') {
        return {
            kind: 'inline',
            node: block,
            block,
            blocks,
            blockIndex,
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
    const candidate = {
        type: 'listItem',
        indent: item.indent ?? '',
        marker: item.marker ?? (item.ordered ? '1.' : '-'),
        markerSpacing: item.markerSpacing ?? ' ',
        ordered: item.ordered ?? false,
        inline,
        children: [],
    };
    const raw = serializeDocument({
        type: 'document',
        blocks: [{
            type: 'list',
            ordered: candidate.ordered,
            items: [candidate],
        }],
        prefix: '',
        suffix: '',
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
    const raw = serializeDocument({
        type: 'document',
        blocks: [candidate],
        prefix: '',
        suffix: '',
    });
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
    const kept = [];
    for (let index = 0; index < lines.length; index++) {
        if (!isWhitespaceOnlyInlineLine(lines[index])) {
            kept.push({index, line: lines[index]});
        }
    }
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
    if (leaf === null || leaf.kind !== 'inline') {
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
                            const paragraph = createEmptyParagraph();
                            paragraph.inline = lines[lineIndex];
                            paragraph.gapBefore = '\n\n';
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
                        const paragraph = createEmptyParagraph();
                        paragraph.inline = segment.inline;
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

function cloneSelection(selection) {
    return {
        anchor: cloneAnchor(selection.anchor),
        focus: cloneAnchor(selection.focus),
    };
}

function defaultSelection(doc) {
    const leaves = collectLeavesForSelection(doc);
    if (leaves.length === 0) {
        return createSelection(createAnchor([0], 0), createAnchor([0], 0));
    }
    return createSelection(createAnchor(leaves[0].path, 0), createAnchor(leaves[0].path, 0));
}

function collectLeavesForSelection(doc) {
    const leaves = [];
    const collectBlock = (block, path) => {
        if (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext') {
            leaves.push({path, kind: 'inline', length: inlineVisibleLength(block.inline ?? [])});
        } else if (block.type === 'codeBlock') {
            leaves.push({path, kind: 'code', length: String(block.content ?? '').length});
        } else if (block.type === 'blockquote') {
            const children = block.contentDoc?.blocks ?? [];
            for (let index = 0; index < children.length; index++) {
                collectBlock(children[index], [...path, 'children', index]);
            }
        } else if (block.type === 'list') {
            collectList(block, path);
        }
    };
    const collectItem = (item, path) => {
        leaves.push({path, kind: 'inline', length: inlineVisibleLength(item.inline ?? [])});
        const children = item.children ?? [];
        for (let index = 0; index < children.length; index++) {
            collectList(children[index], [...path, 'lists', index]);
        }
    };
    const collectList = (list, path) => {
        const items = list.items ?? [];
        for (let index = 0; index < items.length; index++) {
            collectItem(items[index], [...path, 'items', index]);
        }
    };
    const blocks = doc?.blocks ?? [];
    for (let index = 0; index < blocks.length; index++) {
        collectBlock(blocks[index], [index]);
    }
    return leaves;
}

function normalizeSelection(doc, selection) {
    const anchor = normalizeAnchor(doc, selection.anchor);
    const focus = normalizeAnchor(doc, selection.focus);
    return createSelection(anchor, focus);
}

function serializeStateDocument(state) {
    return serializeDocument(state.document);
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
        baseSelection: run.baseSelection === null || run.baseSelection === undefined
            ? null
            : cloneSelection(run.baseSelection),
        suppressedInline: [...(run.suppressedInline ?? [])],
        text: String(run.text ?? ''),
        visible: run.visible !== false,
        selection: selection === undefined
            ? (run.selection === null || run.selection === undefined
                ? null
                : cloneSelection(run.selection))
            : cloneSelection(selection),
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
    normalizeMultilineQuotes(nextDocument);
    ensureEditableLeaf(nextDocument);
    canonicalizeDocumentWhitespaceSuffix(nextDocument);
    canonicalizeTrailingMultilineQuoteSuffix(nextDocument);
    canonicalizeDirtyInlineLeaves(nextDocument);
    canonicalizeEmptyDocumentBoundaries(nextDocument);
    const previousRaw = serializeStateDocument(state);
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
    if (collectLeavesForSelection(documentModel).length > 0) {
        return;
    }
    const lastBlock = documentModel.blocks[documentModel.blocks.length - 1];
    if (lastBlock?.type === 'blockquote' && lastBlock.contentDoc?.blocks !== undefined) {
        ensureEditableLeaf(lastBlock.contentDoc);
        if (collectLeavesForSelection(lastBlock.contentDoc).length > 0) {
            return;
        }
    }
    const paragraph = createEmptyParagraph();
    paragraph.gapBefore = '\n\n';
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
        suppressedInline: [],
        pendingInline: [],
        literalInlineRun: null,
        pendingBlockEscape: null,
        pendingBreak: null,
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
    return {
        ...state,
        selection: nextSelection,
        suppressedInline: [],
        pendingInline: [],
        literalInlineRun: null,
        pendingBlockEscape: null,
        pendingBreak: null,
    };
}

export function undo(state) {
    const undoStack = state.undoStack ?? [];
    if (undoStack.length === 0) {
        return state;
    }
    const snapshot = undoStack[undoStack.length - 1];
    const current = snapshotOf(state);
    return {
        ...state,
        document: snapshot.document,
        selection: normalizeSelection(snapshot.document, snapshot.selection),
        undoStack: undoStack.slice(0, -1),
        redoStack: [...(state.redoStack ?? []), current],
        suppressedInline: [...snapshot.suppressedInline],
        pendingInline: [...snapshot.pendingInline],
        literalInlineRun: cloneLiteralInlineRun(snapshot.literalInlineRun),
        pendingBlockEscape: snapshot.pendingBlockEscape,
        pendingBreak: null,
    };
}

export function redo(state) {
    const redoStack = state.redoStack ?? [];
    if (redoStack.length === 0) {
        return state;
    }
    const snapshot = redoStack[redoStack.length - 1];
    const current = snapshotOf(state);
    return {
        ...state,
        document: snapshot.document,
        selection: normalizeSelection(snapshot.document, snapshot.selection),
        undoStack: [...(state.undoStack ?? []), current],
        redoStack: redoStack.slice(0, -1),
        suppressedInline: [...snapshot.suppressedInline],
        pendingInline: [...snapshot.pendingInline],
        literalInlineRun: cloneLiteralInlineRun(snapshot.literalInlineRun),
        pendingBlockEscape: snapshot.pendingBlockEscape,
        pendingBreak: null,
    };
}

/* ------------------------------------------------------------------ */
/* Inline editing                                                      */
/* ------------------------------------------------------------------ */

function flattenSameTypeInlineChildren(children, type) {
    const flattened = [];
    let changed = false;
    for (const child of children ?? []) {
        if (isWrapperNode(child) && child.type === type && Array.isArray(child.children)) {
            const nested = flattenSameTypeInlineChildren(child.children, type);
            flattened.push(...nested.children);
            changed = true;
        } else {
            flattened.push(child);
        }
    }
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
        if (previous !== undefined && isWrapperNode(previous) && isWrapperNode(normalized)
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
        if (isWrapperNode(node) && Array.isArray(node.children)) {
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

function inlineRangeCoversNode(nodeStart, nodeEnd, start, end, collapsed) {
    if (nodeEnd <= nodeStart) {
        return false;
    }
    return collapsed
        ? nodeStart < start && start < nodeEnd
        : start >= nodeStart && end <= nodeEnd && end > start;
}

function activeWrappersAtSelection(nodes, start, end, collapsed, options = {}) {
    const wrappers = [];
    const totalLength = inlineVisibleLength(nodes);
    const includeLeafEndBoundary = options.includeLeafEndBoundary === true
        && collapsed
        && start === totalLength;
    const insideCodeAffinity = options.insideCodeAffinity === true && collapsed;
    const walk = (list, base) => {
        let position = base;
        for (const node of list ?? []) {
            const length = inlineVisibleLength([node]);
            const nodeStart = position;
            const nodeEnd = nodeStart + length;
            position = nodeEnd;
            if (length <= 0) {
                continue;
            }
            const atBoundary = (includeLeafEndBoundary
                    && nodeEnd === totalLength
                    && nodeStart < nodeEnd)
                || (options.includeNodeEndBoundary === true
                    && collapsed
                    && nodeStart < start
                    && start === nodeEnd);
            const coversAtBoundary = atBoundary
                && (node.type !== 'code' || insideCodeAffinity);
            const codeBoundaryCovers = insideCodeAffinity
                && node.type === 'code'
                && nodeStart < nodeEnd
                && (nodeStart === start || nodeEnd === start);
            const covers = inlineRangeCoversNode(nodeStart, nodeEnd, start, end, collapsed)
                || coversAtBoundary
                || codeBoundaryCovers;
            if (node.type === 'code') {
                if (covers) {
                    wrappers.push({type: 'code', marker: '`'});
                }
                continue;
            }
            if (node.type === 'link') {
                if (start <= nodeEnd && end >= nodeStart) {
                    walk(node.children ?? [], nodeStart);
                }
                continue;
            }
            if (!isWrapperNode(node)) {
                continue;
            }
            if (covers) {
                wrappers.push({type: node.type, marker: defaultMarkerForNode(node)});
            }
            if (start <= nodeEnd && end >= nodeStart) {
                walk(node.children, nodeStart);
            }
        }
    };
    walk(nodes, 0);
    return wrappers;
}

function nodeSourceLength(node) {
    if (isCleanInline(node)) {
        return node.source.length;
    }
    if (isWrapperNode(node)) {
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
            if (found !== null) {
                return;
            }
            if (node === target) {
                found = cursor + nodeSourceLength(node);
                return;
            }
            if (isWrapperNode(node)) {
                const markerLength = defaultMarkerForNode(node).length;
                cursor += markerLength;
                visit(node.children);
                if (found !== null) {
                    return;
                }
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
        wrapped = [{
            type: wrapper.type,
            marker: wrapper.marker,
            children: wrapped,
        }];
    }
    return wrapped;
}

function findDirectInlineNode(
    nodes,
    start,
    end,
    collapsed,
    predicate,
    includeTrailingBoundary = false,
    includeCodeBoundary = false,
) {
    const entries = [];
    let position = 0;
    for (let index = 0; index < (nodes ?? []).length; index++) {
        const node = nodes[index];
        const nodeStart = position;
        const nodeEnd = nodeStart + inlineVisibleLength([node]);
        position = nodeEnd;
        entries.push({index, node, nodeStart, nodeEnd});
    }
    if (includeCodeBoundary && collapsed) {
        for (const entry of entries) {
            const {node, nodeStart, nodeEnd} = entry;
            const boundary = nodeStart < nodeEnd
                && ((node.type === 'code'
                        && ((nodeStart < start && start === nodeEnd)
                            || (nodeStart === start && start < nodeEnd)))
                    || (node.type === 'link'
                        && nodeStart === start && start < nodeEnd));
            if (boundary && predicate(node)) {
                return entry;
            }
        }
    }
    for (const entry of entries) {
        const {node, nodeStart, nodeEnd} = entry;
        const covers = inlineRangeCoversNode(nodeStart, nodeEnd, start, end, collapsed)
            || (collapsed && (node.type === 'link' || includeTrailingBoundary)
                && nodeStart < start && start === nodeEnd);
        if (covers && predicate(node)) {
            return entry;
        }
    }
    return null;
}

function inlineNodeRangeCovers(
    nodeStart,
    nodeEnd,
    start,
    end,
    collapsed,
    includeTrailingBoundary,
) {
    if (inlineRangeCoversNode(nodeStart, nodeEnd, start, end, collapsed)) {
        return true;
    }
    return includeTrailingBoundary === true
        && collapsed
        && nodeStart < start
        && start === nodeEnd;
}

function specialNodeRangeCovers(
    node,
    nodeStart,
    nodeEnd,
    start,
    end,
    collapsed,
    includeTrailingBoundary,
    includeCodeBoundary,
) {
    if (inlineNodeRangeCovers(
        nodeStart,
        nodeEnd,
        start,
        end,
        collapsed,
        includeTrailingBoundary,
    )) {
        return true;
    }
    if (!includeCodeBoundary || !collapsed || nodeStart === nodeEnd) {
        return false;
    }
    if (node.type === 'code') {
        return (nodeStart < start && start === nodeEnd)
            || (nodeStart === start && start < nodeEnd);
    }
    if (Array.isArray(node.children)
        && (isWrapperNode(node) || node.type === 'link')) {
        return (nodeStart < start && start === nodeEnd)
            || (nodeStart === start && start < nodeEnd);
    }
    return false;
}

function containsSpecialInlineTarget(
    nodes,
    start,
    end,
    collapsed,
    includeTrailingBoundary = false,
    includeCodeBoundary = false,
) {
    return containsSpecialInlineTargetInternal(
        nodes,
        start,
        end,
        collapsed,
        includeTrailingBoundary,
        includeCodeBoundary,
        true,
    );
}

function containsSpecialInlineTargetInternal(
    nodes,
    start,
    end,
    collapsed,
    includeTrailingBoundary,
    includeCodeBoundary,
    allowLinkDirect,
) {
    let position = 0;
    for (const node of nodes ?? []) {
        const length = inlineVisibleLength([node]);
        const nodeStart = position;
        const nodeEnd = nodeStart + length;
        position = nodeEnd;
        if (!specialNodeRangeCovers(
            node,
            nodeStart,
            nodeEnd,
            start,
            end,
            collapsed,
            includeTrailingBoundary,
            includeCodeBoundary,
        )) {
            continue;
        }
        if (node.type === 'code') {
            return true;
        }
        if (node.type === 'link') {
            if (allowLinkDirect && !includeCodeBoundary) {
                return true;
            }
            if (Array.isArray(node.children)
                && containsSpecialInlineTargetInternal(
                    node.children,
                    start - nodeStart,
                    end - nodeStart,
                    collapsed,
                    includeTrailingBoundary,
                    includeCodeBoundary,
                    false,
                )) {
                return true;
            }
            continue;
        }
        if (Array.isArray(node.children)
            && containsSpecialInlineTargetInternal(
                node.children,
                start - nodeStart,
                end - nodeStart,
                collapsed,
                includeTrailingBoundary,
                includeCodeBoundary,
                allowLinkDirect,
            )) {
            return true;
        }
    }
    return false;
}

function insertInlineTextIntoLeaf(inline, start, end, text, options = {}) {
    const collapsed = start === end;
    const suppressed = options.suppressedInline ?? [];
    const pending = options.pendingInline ?? [];
    const includeTrailingBoundary = options.includeTrailingBoundary === true;
    const includeCodeBoundary = options.includeCodeBoundary === true;
    const literalText = options.literalText === true;
    const direct = findDirectInlineNode(
        inline,
        start,
        end,
        collapsed,
        (node) => node.type === 'link' || node.type === 'code',
        includeTrailingBoundary,
        includeCodeBoundary,
    );
    if (direct !== null) {
        if (direct.node.type === 'link') {
            const suppressedInterior = suppressed.includes('link')
                && (collapsed
                    ? (direct.nodeStart < start && start < direct.nodeEnd)
                        || (includeCodeBoundary && containsSpecialInlineTarget(
                            direct.node.children ?? [],
                            start - direct.nodeStart,
                            end - direct.nodeStart,
                            true,
                            includeTrailingBoundary,
                            includeCodeBoundary,
                        ))
                    : start >= direct.nodeStart && end <= direct.nodeEnd
                        && end > start
                        && (start > direct.nodeStart || end < direct.nodeEnd));
            if (!suppressed.includes('link') || suppressedInterior) {
                const inner = insertInlineTextIntoLeaf(
                    direct.node.children ?? [],
                    start - direct.nodeStart,
                    end - direct.nodeStart,
                    text,
                    options,
                );
                const updated = dirtyInlineNodePair(
                    inline,
                    direct.index,
                    {
                        type: 'link',
                        url: direct.node.url,
                        children: inner.inline,
                    },
                );
                const caretOffset = direct.nodeStart + inner.caretOffset;
                let parsed = parseInlineSource(serializeInline(updated));
                if (!insertionPreservedVisibleText(
                    inlineVisibleText(parsed),
                    inlineVisibleText(inline),
                    start,
                    end,
                    text,
                )) {
                    parsed = parseInlineSource(serializeInline(dirtyInlineNodes(updated)));
                }
                return {
                    inline: parsed,
                    caretOffset,
                    insideCode: inner.insideCode === true,
                };
            }
        } else if (!suppressed.includes('inline-code')) {
            const relativeStart = start - direct.nodeStart;
            const relativeEnd = end - direct.nodeStart;
            const nextText = direct.node.text.slice(0, relativeStart)
                + text
                + direct.node.text.slice(relativeEnd);
            const updated = dirtyInlineNodePair(
                inline,
                direct.index,
                {type: 'code', text: nextText},
            );
            const caretOffset = direct.nodeStart + relativeStart + text.length;
            let parsed = parseInlineSource(serializeInline(updated));
            if (!insertionPreservedVisibleText(
                inlineVisibleText(parsed),
                inlineVisibleText(inline),
                start,
                end,
                text,
            )) {
                parsed = parseInlineSource(serializeInline(dirtyInlineNodes(updated)));
            }
            return {inline: parsed, caretOffset, insideCode: true};
        }
    }
    let wrapperTarget = null;
    let position = 0;
    for (let index = 0; index < inline.length; index++) {
        const node = inline[index];
        const length = inlineVisibleLength([node]);
        const nodeStart = position;
        const nodeEnd = nodeStart + length;
        position = nodeEnd;
        const covers = inlineNodeRangeCovers(
            nodeStart,
            nodeEnd,
            start,
            end,
            collapsed,
            includeTrailingBoundary,
        );
        const specialTarget = isWrapperNode(node)
            && containsSpecialInlineTarget(
                node.children ?? [],
                start - nodeStart,
                end - nodeStart,
                collapsed,
                includeTrailingBoundary,
                includeCodeBoundary,
            );
        const boundaryTarget = includeCodeBoundary
            && collapsed
            && isWrapperNode(node)
            && (start === nodeStart || start === nodeEnd)
            && specialTarget;
        if (!covers && !boundaryTarget) {
            continue;
        }
        if (specialTarget) {
            wrapperTarget = {index, node, nodeStart};
            break;
        }
    }
    if (wrapperTarget !== null) {
        const inner = insertInlineTextIntoLeaf(
            wrapperTarget.node.children ?? [],
            start - wrapperTarget.nodeStart,
            end - wrapperTarget.nodeStart,
            text,
            options,
        );
        const updated = [...inline];
        const replacement = {...wrapperTarget.node, children: inner.inline};
        delete replacement.source;
        updated[wrapperTarget.index] = replacement;
        const parsed = parseInlineSource(serializeInline(updated));
        return {
            inline: parsed,
            caretOffset: wrapperTarget.nodeStart + inner.caretOffset,
            insideCode: inner.insideCode === true,
        };
    }
    const active = activeWrappersAtSelection(inline, start, end, collapsed, {
        includeNodeEndBoundary: includeTrailingBoundary,
    })
        .filter((wrapper) => wrapper.type !== 'code'
            && !suppressed.includes(INLINE_TYPE_COMMANDS[wrapper.type]));
    const pendingWrappers = pending
        .filter((command) => command !== 'inline-code')
        .map((command) => ({
            type: INLINE_COMMAND_TYPES[command],
            marker: INLINE_FORMAT_MARKERS[command],
        }))
        .filter((pendingWrapper) => pendingWrapper.type !== undefined);
    const rawNode = literalText
        ? {type: 'text', text}
        : {type: 'text', text, source: text};
    const contentNode = pending.includes('inline-code')
        ? {type: 'code', text}
        : rawNode;
    const wrappers = [...active, ...pendingWrappers];
    const inserted = wrapInlineNodesWithStack([contentNode], wrappers);
    const protectedNeighbors = options.protectNeighbors === true;
    const slice = sliceInline(inline, start, end);
    const before = protectedNeighbors ? dirtyInlineEnd(slice.before) : slice.before;
    const after = protectedNeighbors ? dirtyInlineStart(slice.after) : slice.after;
    const combined = mergeAdjacentInline([...before, ...inserted, ...after]);
    const {text: source, targetEnd} = serializeInlineWithTargetEnd(combined, contentNode);
    const sourceOffsetEnd = targetEnd ?? nodeEndSourceOffset(combined, contentNode);
    const parsed = parseInlineSource(source);
    const caretOffset = sourceOffsetToVisibleOffset(parsed, sourceOffsetEnd);
    if (!protectedNeighbors || insertionPreservedVisibleText(
        inlineVisibleText(parsed),
        inlineVisibleText(inline),
        start,
        end,
        text,
    )) {
        return {inline: parsed, caretOffset};
    }
    const safeContentNode = pending.includes('inline-code')
        ? {type: 'code', text}
        : {type: 'text', text};
    const safeInserted = wrapInlineNodesWithStack([safeContentNode], wrappers);
    const safeSlice = sliceInline(dirtyInlineNodes(inline), start, end);
    const safeCombined = mergeAdjacentInline([
        ...safeSlice.before,
        ...safeInserted,
        ...safeSlice.after,
    ]);
    const {text: safeSource, targetEnd: safeTargetEnd} = serializeInlineWithTargetEnd(
        safeCombined,
        safeContentNode,
    );
    const safeSourceOffsetEnd = safeTargetEnd
        ?? nodeEndSourceOffset(safeCombined, safeContentNode);
    const safeParsed = parseInlineSource(safeSource);
    return {
        inline: safeParsed,
        caretOffset: sourceOffsetToVisibleOffset(safeParsed, safeSourceOffsetEnd),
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
    const collapsed = start === end;
    let position = 0;
    for (let index = 0; index < (nodes ?? []).length; index++) {
        const node = nodes[index];
        const length = inlineVisibleLength([node]);
        const nodeStart = position;
        const nodeEnd = nodeStart + length;
        position = nodeEnd;
        if (length <= 0 || (node.type !== 'link' && !isWrapperNode(node))) {
            continue;
        }
        const contains = collapsed
            ? nodeStart < start && start < nodeEnd
            : start >= nodeStart && end <= nodeEnd && end > start
                && (start > nodeStart || end < nodeEnd);
        if (!contains) {
            continue;
        }
        const inner = insertInlineNodesPreservingContainers(
            node.children ?? [],
            start - nodeStart,
            end - nodeStart,
            newNodes,
        );
        const replacement = node.type === 'link'
            ? {type: 'link', url: node.url, children: inner.inline}
            : {
                type: node.type,
                marker: defaultMarkerForNode(node),
                children: inner.inline,
            };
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
    if (side === 'start') {
        let index = 0;
        let sawText = false;
        while (index < copy.length && copy[index]?.type === 'text') {
            if (typeof copy[index].source === 'string' && copy[index].source !== copy[index].text) {
                break;
            }
            copy[index] = dirtyBoundaryTextNode(copy[index]);
            sawText = true;
            index++;
        }
        if (!sawText && index < copy.length) {
            copy[index] = dirtyInlineEdgeNode(copy[index], side);
        }
        return copy;
    }
    let index = copy.length - 1;
    let sawText = false;
    while (index >= 0 && copy[index]?.type === 'text') {
        if (typeof copy[index].source === 'string' && copy[index].source !== copy[index].text) {
            break;
        }
        copy[index] = dirtyBoundaryTextNode(copy[index]);
        sawText = true;
        index--;
    }
    if (!sawText && index >= 0) {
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
    if ((isWrapperNode(node) || node.type === 'link')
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
    if (node.type === 'link') {
        return {
            type: 'link',
            url: node.url,
            children: dirtyInlineNodes(node.children ?? []),
        };
    }
    if (isWrapperNode(node)) {
        const copy = {
            type: node.type,
            children: dirtyInlineNodes(node.children ?? []),
        };
        if (node.marker !== undefined) {
            copy.marker = node.marker;
        }
        return copy;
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
        cursor += inlineVisibleLength([node]);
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
    if (leaf === null || leaf.kind !== 'inline' || leaf.item !== undefined) {
        return null;
    }
    const block = leaf.block;
    const originalGap = block.gapBefore;
    const basePath = path.slice(0, -1);
    const blockIndex = leaf.blockIndex;
    const blocks = leaf.blocks;
    const replacement = segments.map((segment, index) => {
        const paragraph = createEmptyParagraph();
        paragraph.inline = segment.inline;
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

function deleteInlineNodesRange(nodes, start, end) {
    if (!(end > start)) {
        return nodes ?? [];
    }
    const before = [];
    const middle = [];
    const after = [];
    let position = 0;
    for (const node of nodes ?? []) {
        const length = inlineVisibleLength([node]);
        const nodeStart = position;
        const nodeEnd = position + length;
        position = nodeEnd;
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
        if ((isWrapperNode(node) || node.type === 'link') && Array.isArray(node.children)) {
            const children = deleteInlineNodesRange(node.children, localStart, localEnd);
            if (children.length > 0) {
                if (node.type === 'link') {
                    middle.push({type: 'link', url: node.url, children});
                } else {
                    middle.push({
                        type: node.type,
                        marker: defaultMarkerForNode(node),
                        children,
                    });
                }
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
        if (isWrapperNode(node) || node.type === 'link') {
            if (!nodeContainsInlineCommand(node, targetType)) {
                result.push(node);
                continue;
            }
            const children = removeCommandFromNodes(node.children ?? [], command);
            if (children.length === 0) {
                continue;
            }
            if (node.type === 'link') {
                result.push({type: 'link', url: node.url, children});
            } else {
                result.push({type: node.type, marker: defaultMarkerForNode(node), children});
            }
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

function cloneInlineNodesDeep(nodes) {
    return (nodes ?? []).map((node) => {
        if (node === null || typeof node !== 'object') {
            return node;
        }
        if (node.type === 'text') {
            const copy = {type: 'text', text: node.text};
            if (typeof node.source === 'string') {
                copy.source = node.source;
            }
            return copy;
        }
        if (node.type === 'break') {
            return {...node};
        }
        if (node.type === 'code') {
            const copy = {type: 'code', text: node.text};
            for (const key of ['markerLength', 'source']) {
                if (node[key] !== undefined) {
                    copy[key] = node[key];
                }
            }
            return copy;
        }
        if (node.type === 'link') {
            const copy = {
                type: 'link',
                url: node.url,
                children: cloneInlineNodesDeep(node.children ?? []),
            };
            if (typeof node.source === 'string') {
                copy.source = node.source;
            }
            return copy;
        }
        if (Array.isArray(node.children)) {
            const copy = {
                type: node.type,
                children: cloneInlineNodesDeep(node.children),
            };
            if (node.marker !== undefined) {
                copy.marker = node.marker;
            }
            if (typeof node.source === 'string') {
                copy.source = node.source;
            }
            return copy;
        }
        return {...node};
    });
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
        let position = base;
        for (const node of list ?? []) {
            if (node === null || node === undefined) {
                continue;
            }
            const length = inlineVisibleLength([node]);
            const nodeStart = position;
            const nodeEnd = nodeStart + length;
            position = nodeEnd;
            if (length <= 0) {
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
            if ((isWrapperNode(node) || node.type === 'link')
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
        if ((isWrapperNode(node) || node.type === 'link') && Array.isArray(node.children)) {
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

function applyInlineCommandToInline(inline, start, end, command) {
    const trimmed = trimInlineSelection(inline, start, end);
    if (trimmed.start >= trimmed.end) {
        return {inline, changed: false, selectionStart: start, selectionEnd: end};
    }
    const slice = sliceInline(inline, trimmed.start, trimmed.end);
    if (slice.selected.length === 0) {
        return {inline, changed: false, selectionStart: start, selectionEnd: end};
    }
    const codeRelation = inlineCodeRelationAtRange(inline, trimmed.start, trimmed.end);
    if (codeRelation.intersects) {
        const trimmedSelection = trimmed.start !== start || trimmed.end !== end;
        if (command === 'inline-code') {
            if (!codeRelation.exactWholeCode || trimmedSelection) {
                return {inline, changed: false, selectionStart: start, selectionEnd: end};
            }
        } else if (inlineNodesAreCodeOnly(slice.selected)) {
            return {inline, changed: false, selectionStart: start, selectionEnd: end};
        }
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
        selectionStart: start,
        selectionEnd: end,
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
        const paragraph = createEmptyParagraph();
        paragraph.gapBefore = '\n\n';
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
    const paragraph = createEmptyParagraph();
    paragraph.gapBefore = '\n\n';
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
    const paragraph = createEmptyParagraph();
    paragraph.gapBefore = '\n\n';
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

function normalizeMultilineQuotes(documentModel) {
    normalizeMultilineQuoteBlocks(documentModel.blocks ?? []);
}

function selectionLeavesInRange(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    const leaves = collectLeavesForSelection(doc);
    const startKey = JSON.stringify(ordered.start.path);
    const endKey = JSON.stringify(ordered.end.path);
    const startIndex = leaves.findIndex((leaf) => JSON.stringify(leaf.path) === startKey);
    const endIndex = leaves.findIndex((leaf) => JSON.stringify(leaf.path) === endKey);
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
        if (index === startIndex && index === endIndex) {
            startOffset = ordered.start.offset;
            endOffset = ordered.end.offset;
        }
        selected.push({leaf, index, startOffset, endOffset});
    }
    return {ordered, leaves, startIndex, endIndex, selected};
}

function leafPathOf(leaf) {
    return leaf.path;
}

function detectParagraphMarkdownConversion(state) {
    const selection = state.selection;
    if (!selectionIsCollapsed(selection)) {
        return null;
    }
    const leaf = locateLeaf(state.document, selection.anchor.path);
    if (leaf === null || leaf.kind !== 'inline' || leaf.block.type !== 'paragraph'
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

function trimSelectionPrefixInline(inline, prefixLength) {
    return sliceInline(inline, 0, prefixLength).after;
}

function inlineCodeBoundaryAffinity(inline, offset) {
    return inlineCodeRanges(inline).some((range) => (
        range.start === offset || range.end === offset
    ))
        ? 'inside-code'
        : null;
}

function inlineCodeContextAtAnchor(inline, anchor) {
    const ranges = inlineCodeRanges(inline);
    if (ranges.some((range) => (
        range.start < anchor.offset && anchor.offset < range.end
    ))) {
        return true;
    }
    return anchor.affinity === 'inside-code'
        && ranges.some((range) => (
            range.start === anchor.offset || range.end === anchor.offset
        ));
}

function inlineCodePasteTarget(doc, selection) {
    if (!selectionIsCollapsed(selection)) {
        const ordered = orderedSelection(doc, selection);
        if (!sameLeafPath(ordered.start.path, ordered.end.path)) {
            return null;
        }
        const leaf = locateLeaf(doc, ordered.start.path);
        if (leaf === null || leaf.kind !== 'inline') {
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
        return {
            path: leaf.path,
            leaf,
            start: ordered.start.offset,
            end: ordered.end.offset,
        };
    }
    const leaf = locateLeaf(doc, selection.anchor.path);
    if (leaf === null || leaf.kind !== 'inline'
        || !inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.anchor)) {
        return null;
    }
    return {
        path: leaf.path,
        leaf,
        start: selection.anchor.offset,
        end: selection.anchor.offset,
    };
}

function selectionWithInlineCodeAffinity(doc, selection, preserve) {
    if (!preserve || !selectionIsCollapsed(selection)) {
        return selection;
    }
    const leaf = locateLeaf(doc, selection.anchor.path);
    if (leaf === null || leaf.kind !== 'inline') {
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

function selectionIntersectsInlineCode(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    const leaves = collectLeavesForSelection(doc);
    const startKey = JSON.stringify(ordered.start.path);
    const endKey = JSON.stringify(ordered.end.path);
    const startIndex = leaves.findIndex((leaf) => JSON.stringify(leaf.path) === startKey);
    const endIndex = leaves.findIndex((leaf) => JSON.stringify(leaf.path) === endKey);
    if (startIndex === -1 || endIndex === -1) {
        return false;
    }
    for (let index = startIndex; index <= endIndex; index++) {
        const leafInfo = leaves[index];
        const leaf = locateLeaf(doc, leafInfo.path);
        if (leaf === null || leaf.kind !== 'inline') {
            continue;
        }
        const ranges = inlineCodeRanges(leaf.node.inline ?? []);
        if (ranges.length === 0) {
            continue;
        }
        const start = index === startIndex ? ordered.start.offset : 0;
        const end = index === endIndex ? ordered.end.offset : leafInfo.length;
        if (start < end && ranges.some((range) => (
            range.start < end && start < range.end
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
        const paragraph = createEmptyParagraph();
        paragraph.gapBefore = '\n\n';
        blocks.push(paragraph);
        return topIndex + 1;
    }
    return null;
}


function applyLiveTypingBlockConversion(doc, path, caretOffset, value, insideCodeAffinity = false) {
    const leaf = locateLeaf(doc, path);
    if (leaf === null || leaf.kind !== 'inline' || leaf.item !== undefined
        || leaf.block.type !== 'paragraph') {
        return null;
    }
    const inline = leaf.node.inline ?? [];
    if (value.endsWith('-') && caretOffset >= 3) {
        const text = inlineVisibleText(inline);
        if (text.slice(caretOffset - 3, caretOffset) === '---') {
            const wrappers = activeWrappersAtSelection(
                inline,
                caretOffset,
                caretOffset,
                true,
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
                const beforeParagraph = createEmptyParagraph();
                beforeParagraph.inline = before;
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
            const afterParagraph = createEmptyParagraph();
            afterParagraph.inline = after;
            afterParagraph.gapBefore = '\n\n';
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
            const trailing = createEmptyParagraph();
            trailing.gapBefore = '\n\n';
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
    if (run === null || run === undefined) {
        return null;
    }
    if (run.baseDocument === null || run.baseDocument === undefined
        || run.baseSelection === null || run.baseSelection === undefined
        || run.selection === null || run.selection === undefined) {
        return null;
    }
    if (!anchorsEqual(state.selection.anchor, state.selection.focus)) {
        return null;
    }
    if (!anchorsEqual(state.selection.anchor, run.selection.anchor)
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

function clearLiteralInlineRunState(state) {
    return {
        ...state,
        suppressedInline: [],
        pendingInline: [],
        literalInlineRun: null,
        pendingBlockEscape: null,
        pendingBreak: null,
    };
}

function literalRunDeleteForwardTargetsCode(state) {
    const selection = state.selection;
    if (!anchorsEqual(selection.anchor, selection.focus)) {
        return false;
    }
    const leaf = locateLeaf(state.document, selection.anchor.path);
    if (leaf === null || leaf.kind !== 'inline') {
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
            suppressedInline: [...(activeLiteralRun.suppressedInline ?? [])],
            pendingInline: [],
            literalInlineRun: null,
            pendingBlockEscape: null,
            pendingBreak: null,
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
    let pendingBlockEscape = state.pendingBlockEscape;
    if (pendingBlockEscape !== null) {
        selection = materializeBlockEscape(nextDoc, selection);
        pendingBlockEscape = null;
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
    } else if (!anchorsEqual(ordered.start, ordered.end)) {
        ordered = {start: ordered.start, end: ordered.end};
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
        && leaf.kind === 'inline'
        && sameLeafPath(ordered.start.path, pendingBreak.path)) {
        const count = Math.max(1, pendingBreak.count ?? 1);
        const inlineLength = inlineVisibleLength(workingInline);
        const hardBreaks = () => Array.from({length: count}, () => ({
            type: 'break',
            kind: 'hard',
            source: '\\\n',
        }));
        if (pendingBreak.side === 'leading' && startOffset === 0) {
            workingInline = [...hardBreaks(), ...workingInline];
            startOffset = count;
            endOffset = count;
            skipLiveMarkdown = true;
        } else if (pendingBreak.side === 'trailing' && startOffset === inlineLength) {
            if (inlineLength === 0) {
                workingInline = [...hardBreaks(), ...workingInline];
                startOffset = count;
                endOffset = count;
            } else if (count === 1) {
                workingInline = replaceInlineRangeWithNodes(
                    workingInline,
                    startOffset,
                    startOffset,
                    [{type: 'break', kind: 'soft', source: '\n'}],
                    {protectBefore: false},
                ).inline;
                startOffset += 1;
                endOffset = startOffset;
            } else {
                workingInline = replaceInlineRangeWithNodes(
                    workingInline,
                    startOffset,
                    startOffset,
                    hardBreaks(),
                    {protectBefore: false},
                ).inline;
                startOffset += count;
                endOffset = startOffset;
            }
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
        || inlineCodeRanges(result.inline).some((range) => (
            range.end === result.caretOffset
        ));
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
                || inlineCodeRanges(result.inline).some((range) => (
                    range.end === result.caretOffset
                ));
        }
    }
    if (!literalSuppression && leaf.item === undefined
        && (leaf.block.type === 'heading' || leaf.block.type === 'subtext')) {
        const lines = splitInlineIntoLines(result.inline);
        if (lines.length > 1) {
            const caretLocation = locateInlineCaretAcrossLines(result.inline, result.caretOffset);
            setLeafInline(nextDoc, ordered.start.path, lines[0]);
            const newBlocks = [];
            for (let lineIndex = 1; lineIndex < lines.length; lineIndex++) {
                const paragraph = createEmptyParagraph();
                paragraph.inline = parseInlineSource(serializeInline(lines[lineIndex]));
                paragraph.gapBefore = '\n\n';
                newBlocks.push(paragraph);
            }
            leaf.blocks.splice(leaf.blockIndex + 1, 0, ...newBlocks);
            return commitState(
                state,
                nextDoc,
                selectionAtLeaf(
                    [...ordered.start.path.slice(0, -1), leaf.blockIndex + caretLocation.lineIndex],
                    caretLocation.offset,
                ),
                {
                    suppressedInline: [],
                    pendingInline: [],
                    pendingBlockEscape: null,
                },
            );
        }
    }
    if (!literalSuppression && leaf.item === undefined && leaf.block.type === 'paragraph') {
        const segments = decomposeInlineBreakRuns(result.inline);
        if (segments.length > 1) {
            const replacement = replaceInlineLeafWithSegments(
                nextDoc,
                ordered.start.path,
                segments,
            );
            if (replacement !== null) {
                const mapped = segmentIndexForCaret(segments, result.caretOffset);
                return commitState(state, nextDoc, selectionAtLeaf(
                    [...replacement.basePath, replacement.blockIndex + mapped.index],
                    mapped.offset,
                ));
            }
        }
    }
    setLeafInline(nextDoc, ordered.start.path, result.inline);
    let nextCaretOffset = result.caretOffset;
    let literalRunVisible = false;
    if (literalSuppression) {
        let finalizedInline = result.inline;
        const finalizedLeaf = locateLeaf(nextDoc, ordered.start.path);
        if (finalizedLeaf !== null && finalizedLeaf.kind === 'inline') {
            finalizedInline = finalizedLeaf.node.inline ?? [];
            nextCaretOffset = remapInlineCaretAfterCanonicalization(
                result.inline,
                result.caretOffset,
                finalizedInline,
            );
        }
        literalRunVisible = literalInlineRunHasVisibleText(
            result.inline,
            finalizedInline,
            value,
        );
    }
    if (!literalSuppression) {
        const liveSelection = applyLiveTypingBlockConversion(
            nextDoc,
            ordered.start.path,
            result.caretOffset,
            value,
            insideCode,
        );
        if (liveSelection !== null) {
            return commitState(state, nextDoc, liveSelection);
        }
    }
    const affinity = !literalSuppression && insideCode
        ? inlineCodeBoundaryAffinity(result.inline, result.caretOffset)
        : null;
    const nextSelection = selectionAtLeaf(
        ordered.start.path,
        nextCaretOffset,
        affinity,
    );
    return commitState(state, nextDoc, nextSelection, literalSuppression ? {
        literalInlineRun: {
            baseDocument: cloneDocument(state.document),
            baseSelection: cloneSelection(state.selection),
            suppressedInline: [...(state.suppressedInline ?? [])],
            text: value,
            visible: literalRunVisible,
            selection: cloneSelection(nextSelection),
        },
    } : {});
}

function sameLeafPath(first, second) {
    return first.length === second.length && first.every((part, index) => part === second[index]);
}

function pendingBreakEqual(first, second) {
    if (first === second) {
        return true;
    }
    const firstMissing = first === null || first === undefined;
    const secondMissing = second === null || second === undefined;
    if (firstMissing || secondMissing) {
        return false;
    }
    if (first.side !== second.side
        || Math.max(1, first.count ?? 1) !== Math.max(1, second.count ?? 1)) {
        return false;
    }
    return Array.isArray(first.path)
        && Array.isArray(second.path)
        && sameLeafPath(first.path, second.path);
}

function splitParagraphOrHeadingAt(doc, path, offset, endOffset = offset) {
    const leaf = locateLeaf(doc, path);
    if (leaf === null || leaf.kind !== 'inline') {
        return null;
    }
    const block = leaf.block;
    if (leaf.item !== undefined || (block.type !== 'paragraph' && block.type !== 'heading'
        && block.type !== 'subtext')) {
        return null;
    }
    const inline = leaf.node.inline ?? [];
    const slice = sliceInline(inline, offset, endOffset);
    const before = trimBlockBoundaryBreaks(dirtyInlineEnd(slice.before));
    const after = trimBlockBoundaryBreaks(dirtyInlineStart(slice.after));
    if (offset === 0 && endOffset === 0 && inlineVisibleLength(inline) === 0) {
        // Enter on an empty block adds the new blank block after the current
        // one and moves the caret with it so typing lands on the new line.
        const newBlock = createEmptyParagraph();
        newBlock.gapBefore = '\n\n';
        deleteSourcesAlongPath(doc, path);
        const insertIndex = leaf.blockIndex + 1;
        leaf.blocks.splice(insertIndex, 0, newBlock);
        return {
            selection: selectionAtLeaf([...path.slice(0, -1), insertIndex], 0),
            insertedPath: [...path.slice(0, -1), insertIndex],
        };
    }
    if (offset === 0 && endOffset === 0) {
        // Enter at start of a non-empty block inserts an empty block before it.
        const newBlock = createEmptyParagraph();
        newBlock.gapBefore = block.gapBefore ?? '\n\n';
        block.gapBefore = '\n\n';
        deleteSourcesAlongPath(doc, path);
        leaf.blocks.splice(leaf.blockIndex, 0, newBlock);
        return {
            selection: selectionAtLeaf([...path.slice(0, -1), leaf.blockIndex], 0),
            insertedPath: [...path.slice(0, -1), leaf.blockIndex],
        };
    }
    leaf.node.inline = before;
    deleteSourcesAlongPath(doc, path);
    const newParagraph = createEmptyParagraph();
    newParagraph.inline = after;
    newParagraph.gapBefore = '\n\n';
    const insertIndex = leaf.blockIndex + 1;
    leaf.blocks.splice(insertIndex, 0, newParagraph);
    const newPath = [...path.slice(0, -1), insertIndex];
    return {
        selection: selectionAtLeaf(newPath, 0),
        insertedPath: newPath,
    };
}

function serializedListItemIndent(item, parentItem) {
    return String(item.indent ?? `${parentItem?.indent ?? ''}  `);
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
    const childLists = (item.children ?? []).filter((child) => (
        (child.items ?? []).length > 0
    ));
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
            childLists.forEach((child, index) => {
                delete child.source;
                child.gapBefore = index === 0 ? (list.gapBefore ?? '\n\n') : '\n\n';
            });
            leaf.blocks.splice(leaf.blockIndex, 0, ...childLists);
            list.gapBefore = '\n\n';
            if (leaf.blocks === container.blocks && topListIndex >= leaf.blockIndex) {
                topListIndex += childLists.length;
            }
        } else if (listIsTopList) {
            childLists.forEach((child, index) => {
                delete child.source;
                child.gapBefore = index === 0
                    ? (list.gapBefore ?? '\n\n')
                    : '\n\n';
            });
            const paragraph = createEmptyParagraph();
            paragraph.gapBefore = '\n\n';
            container.blocks.splice(topListIndex, 1, ...childLists, paragraph);
            return selectionAtLeaf(
                [...container.prefix, topListIndex + childLists.length],
                0,
            );
        } else {
            childLists.forEach((child, index) => {
                delete child.source;
                child.gapBefore = index === 0
                    ? (list.gapBefore ?? '\n\n')
                    : '\n\n';
            });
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
        const paragraph = createEmptyParagraph();
        paragraph.gapBefore = '\n\n';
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
    if (leaf === null || leaf.kind !== 'inline' || leaf.item === undefined) {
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
        return selection === null ? null : {selection, emptyList: true};
    }
    if (inlineVisibleLength(before) === 0) {
        const emptyItem = {
            type: 'listItem',
            indent: item.indent ?? '',
            marker: item.marker ?? (item.ordered ? `${itemIndex + 1}.` : '-'),
            markerSpacing: item.markerSpacing ?? ' ',
            ordered: item.ordered,
            inline: [],
            children: [],
        };
        const remainingInline = canonicalizeListItemInline(item, after);
        deleteSourcesAlongPath(doc, path);
        delete list.source;
        item.inline = remainingInline;
        list.items.splice(itemIndex, 0, emptyItem);
        return {
            selection: selectionAtLeaf([...path.slice(0, -1), itemIndex], 0),
            newItem: true,
        };
    }
    item.inline = canonicalizeListItemInline(item, before);
    const markerNumber = item.ordered ? Number.parseInt(item.marker, 10) || (itemIndex + 1) : null;
    const nextItem = {
        type: 'listItem',
        indent: item.indent ?? '',
        marker: item.ordered ? `${markerNumber + 1}.` : (item.marker === '*' ? '*' : '-'),
        markerSpacing: item.markerSpacing ?? ' ',
        ordered: item.ordered,
        inline: canonicalizeListItemInline({
            indent: item.indent ?? '',
            marker: item.ordered ? `${markerNumber + 1}.` : (item.marker === '*' ? '*' : '-'),
            markerSpacing: item.markerSpacing ?? ' ',
            ordered: item.ordered,
        }, after),
        children: [],
    };
    deleteSourcesAlongPath(doc, path);
    delete list.source;
    list.items.splice(itemIndex + 1, 0, nextItem);
    return {
        selection: selectionAtLeaf([...path.slice(0, -1), itemIndex + 1], 0),
        newItem: true,
    };
}

export function insertLineBreak(state) {
    if (literalInlineSuppressionActive(state)) {
        return insertText(state, ' ');
    }
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        const nextDoc = cloneDocument(state.document);
        const selection = materializeBlockEscape(
            nextDoc,
            cloneSelection(state.selection),
        );
        return commitState(state, nextDoc, selection, {
            suppressedInline: [],
            pendingInline: [],
            pendingBlockEscape: null,
            pendingBreak: null,
        });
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
    if (leaf.kind === 'inline' && leaf.item === undefined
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
    const segments = decomposeInlineBreakRuns(result.inline);
    if (segments.length > 1 && leaf.item === undefined && leaf.block.type === 'paragraph') {
        const replacement = replaceInlineLeafWithSegments(
            nextDoc,
            selection.anchor.path,
            segments,
        );
        if (replacement !== null) {
            const mapped = segmentIndexForCaret(segments, offset + 1);
            return commitState(state, nextDoc, selectionAtLeaf(
                [...replacement.basePath, replacement.blockIndex + mapped.index],
                mapped.offset,
            ));
        }
    }
    setLeafInline(nextDoc, selection.anchor.path, result.inline);
    return commitState(state, nextDoc, selectionAtLeaf(selection.anchor.path, offset + 1));
}

export function pressEnter(state) {
    if (literalInlineSuppressionActive(state)) {
        return insertText(state, ' ');
    }
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        const nextDoc = cloneDocument(state.document);
        const selection = materializeBlockEscape(
            nextDoc,
            cloneSelection(state.selection),
        );
        return commitState(state, nextDoc, selection, {
            suppressedInline: [],
            pendingInline: [],
            pendingBlockEscape: null,
            pendingBreak: null,
        });
    }
    const conversion = detectParagraphMarkdownConversion(state);
    const nextDoc = cloneDocument(state.document);
    let selection = normalizeSelection(nextDoc, state.selection);
    if (conversion !== null) {
        const path = selection.anchor.path;
        const leaf = locateLeaf(nextDoc, path);
        const blocks = leaf.blocks;
        const blockIndex = leaf.blockIndex;
        const convertedInline = trimSelectionPrefixInline(leaf.node.inline ?? [], conversion.prefixLength);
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
            const paragraph = createEmptyParagraph();
            paragraph.gapBefore = '\n\n';
            blocks.splice(blockIndex + 1, 0, paragraph);
            return commitState(state, nextDoc, selectionAtLeaf([...path.slice(0, -1), blockIndex + 1], 0));
        }
        const firstMarker = conversion.ordered ? `${conversion.startNumber}.` : '-';
        const secondMarker = conversion.ordered ? `${conversion.startNumber + 1}.` : '-';
        const list = {
            type: 'list',
            ordered: conversion.ordered,
            items: [
                {
                    type: 'listItem',
                    indent: '',
                    marker: firstMarker,
                    markerSpacing: ' ',
                    ordered: conversion.ordered,
                    inline: convertedInline,
                    children: [],
                },
                {
                    type: 'listItem',
                    indent: '',
                    marker: secondMarker,
                    markerSpacing: ' ',
                    ordered: conversion.ordered,
                    inline: [],
                    children: [],
                },
            ],
        };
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
        if (leaf.block.type === 'paragraph' || leaf.block.type === 'heading'
            || leaf.block.type === 'subtext') {
            const split = splitParagraphOrHeadingAt(nextDoc, path, offset, offset);
            if (split !== null) {
                return commitState(state, nextDoc, split.selection);
            }
        }
    }
    if (leaf.block.type === 'paragraph' || leaf.block.type === 'heading'
        || leaf.block.type === 'subtext') {
        const split = splitParagraphOrHeadingAt(nextDoc, path, offset, offset);
        if (split === null) {
            return state;
        }
        return commitState(state, nextDoc, split.selection);
    }
    return state;
}

export function deleteBackward(state) {
    const activeLiteralRun = literalInlineRunContinuation(state);
    if (activeLiteralRun !== null) {
        if (activeLiteralRun.visible === false) {
            return clearLiteralInlineRunState(state);
        }
        state = clearLiteralInlineRunState(state);
    }
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        return state;
    }
    const nextDoc = cloneDocument(state.document);
    let selection = normalizeSelection(nextDoc, state.selection);
    if (!selectionIsCollapsed(selection)) {
        const deleted = deleteSelectionPreservingInlineCode(nextDoc, selection);
        if (deleted === null) {
            return state;
        }
        return commitState(state, nextDoc, deleted.selection);
    }
    const ordered = orderedSelection(nextDoc, selection);
    const path = ordered.start.path;
    const offset = ordered.start.offset;
    const leaf = locateLeaf(nextDoc, path);
    if (leaf === null) {
        return state;
    }
    const insideInlineCode = leaf.kind === 'inline'
        && inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.anchor);
    const pending = state.pendingBreak ?? null;
    if (pending !== null && sameLeafPath(pending.path, path)) {
        const length = leaf.kind === 'code'
            ? String(leaf.node.content ?? '').length
            : inlineVisibleLength(leaf.node.inline ?? []);
        const atBoundary = length === 0
            || (pending.side === 'trailing' && offset === length)
            || (pending.side === 'leading' && offset === 0);
        if (atBoundary) {
            const count = Math.max(1, pending.count ?? 1) - 1;
            return {
                ...state,
                document: nextDoc,
                pendingBreak: count > 0 ? {...pending, count} : null,
            };
        }
    }
    if (offset > 0) {
        if (leaf.kind === 'code') {
            const content = String(leaf.node.content ?? '');
            const nextContent = content.slice(0, offset - 1) + content.slice(offset);
            setCodeContent(nextDoc, path, nextContent);
            return commitState(state, nextDoc, selectionAtLeaf(path, offset - 1));
        }
        const result = deleteInlineRange(leaf.node.inline ?? [], offset - 1, offset);
        setLeafInline(nextDoc, path, result.inline);
        const nextSelection = selectionWithInlineCodeAffinity(
            nextDoc,
            selectionAtLeaf(path, offset - 1),
            insideInlineCode,
        );
        return commitState(state, nextDoc, nextSelection);
    }
    const precedingHr = precedingHrBoundary(nextDoc, path, offset, leaf);
    if (precedingHr !== null) {
        return commitState(
            state,
            nextDoc,
            selectionWithInlineCodeAffinity(
                nextDoc,
                removeAdjacentHrBoundary(nextDoc, precedingHr, path, offset, 'backward'),
                insideInlineCode,
            ),
        );
    }
    if (leaf.item !== undefined) {
        const resolved = deleteBackwardInListItem(nextDoc, leaf, path);
        if (resolved === null) {
            return state;
        }
        return commitState(
            state,
            nextDoc,
            selectionWithInlineCodeAffinity(nextDoc, resolved, insideInlineCode),
        );
    }
    if (leaf.kind === 'code') {
        // Merge code block back into previous inline or code block when possible.
        if (leaf.blockIndex > 0) {
            const previous = leaf.blocks[leaf.blockIndex - 1];
            if (previous.type === 'paragraph' || previous.type === 'heading' || previous.type === 'subtext') {
                const previousEnd = inlineVisibleLength(previous.inline ?? []);
                previous.inline = mergeInlineAcrossBoundary(
                    previous.inline ?? [],
                    inlineNodesFromPlainText(String(leaf.node.content ?? '')),
                );
                deleteSourcesAlongPath(nextDoc, path);
                delete previous.source;
                leaf.blocks.splice(leaf.blockIndex, 1);
                return commitState(state, nextDoc, selectionAtLeaf(
                    [...path.slice(0, -1), leaf.blockIndex - 1],
                    previousEnd,
                ));
            }
            if (previous.type === 'codeBlock') {
                const previousPath = [...path.slice(0, -1), leaf.blockIndex - 1];
                const previousEnd = String(previous.content ?? '').length;
                const nextContent = String(previous.content ?? '')
                    + String(leaf.node.content ?? '');
                deleteSourcesAlongPath(nextDoc, path);
                setCodeContent(nextDoc, previousPath, nextContent);
                leaf.blocks.splice(leaf.blockIndex, 1);
                return commitState(state, nextDoc, selectionAtLeaf(previousPath, previousEnd));
            }
        }
        return state;
    }
    // At start of an inline block.
    if (leaf.blockIndex > 0) {
        const previous = leaf.blocks[leaf.blockIndex - 1];
        const currentEmpty = inlineVisibleLength(leaf.node.inline ?? []) === 0;
        if (previous.type === 'list' && leaf.block.type === 'paragraph') {
            const lastItem = lastListItem(previous);
            if (lastItem !== null) {
                const targetPath = [...path.slice(0, -1), leaf.blockIndex - 1, 'items', lastItem.index];
                if (currentEmpty) {
                    const nextBlock = leaf.blocks[leaf.blockIndex + 1];
                    if (nextBlock !== undefined) {
                        nextBlock.gapBefore = '\n\n';
                    }
                    deleteSourcesAlongPath(nextDoc, path);
                    leaf.blocks.splice(leaf.blockIndex, 1);
                    return commitState(state, nextDoc, selectionAtLeaf(
                        targetPath,
                        inlineVisibleLength(lastItem.item.inline ?? []),
                    ));
                }
                const previousEnd = inlineVisibleLength(lastItem.item.inline ?? []);
                lastItem.item.inline = mergeInlineAcrossBoundary(
                    lastItem.item.inline ?? [],
                    leaf.node.inline ?? [],
                );
                deleteSourcesAlongPath(nextDoc, path);
                delete previous.source;
                leaf.blocks.splice(leaf.blockIndex, 1);
                return commitState(
                    state,
                    nextDoc,
                    selectionWithInlineCodeAffinity(
                        nextDoc,
                        selectionAtLeaf(targetPath, previousEnd),
                        insideInlineCode,
                    ),
                );
            }
        }
        if (currentEmpty) {
            const targetPath = lastLeafPathInBlock(previous, [...path.slice(0, -1), leaf.blockIndex - 1]);
            if (targetPath !== null) {
                const nextBlock = leaf.blocks[leaf.blockIndex + 1];
                if (nextBlock !== undefined) {
                    nextBlock.gapBefore = '\n\n';
                }
                deleteSourcesAlongPath(nextDoc, path);
                leaf.blocks.splice(leaf.blockIndex, 1);
                const lastLeaf = locateLeaf(nextDoc, targetPath.path);
                const endOffset = lastLeaf?.kind === 'code'
                    ? String(lastLeaf.node.content ?? '').length
                    : inlineVisibleLength(lastLeaf?.node.inline ?? []);
                return commitState(state, nextDoc, selectionAtLeaf(targetPath.path, endOffset));
            }
        }
        if (previous.type === 'codeBlock'
            && (leaf.block.type === 'paragraph' || leaf.block.type === 'heading'
                || leaf.block.type === 'subtext')) {
            const previousPath = [...path.slice(0, -1), leaf.blockIndex - 1];
            const previousEnd = String(previous.content ?? '').length;
            const nextContent = String(previous.content ?? '')
                + inlineVisibleText(leaf.node.inline ?? []);
            deleteSourcesAlongPath(nextDoc, path);
            setCodeContent(nextDoc, previousPath, nextContent);
            leaf.blocks.splice(leaf.blockIndex, 1);
            return commitState(state, nextDoc, selectionAtLeaf(previousPath, previousEnd));
        }
        if ((previous.type === 'paragraph' || previous.type === 'heading' || previous.type === 'subtext')
            && (leaf.block.type === 'paragraph' || leaf.block.type === 'heading'
                || leaf.block.type === 'subtext')) {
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
                selectionWithInlineCodeAffinity(
                    nextDoc,
                    selectionAtLeaf([...path.slice(0, -1), leaf.blockIndex - 1], previousEnd),
                    insideInlineCode,
                ),
            );
        }
    }
    return state;
}

function lastListItem(list) {
    if (list.items.length === 0) {
        return null;
    }
    const index = list.items.length - 1;
    return {item: list.items[index], index};
}

function lastLeafPathInBlock(block, blockPath) {
    if (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext') {
        return {path: blockPath};
    }
    if (block.type === 'codeBlock') {
        return {path: blockPath};
    }
    if (block.type === 'blockquote') {
        const children = block.contentDoc?.blocks ?? [];
        if (children.length === 0) {
            return null;
        }
        return lastLeafPathInBlock(children[children.length - 1], [...blockPath, 'children', children.length - 1]);
    }
    if (block.type === 'list') {
        if (block.items.length === 0) {
            return null;
        }
        const lastIndex = block.items.length - 1;
        const item = block.items[lastIndex];
        if (item.children && item.children.length > 0) {
            const childIndex = item.children.length - 1;
            const nested = lastLeafPathInBlock(
                item.children[childIndex],
                [...blockPath, 'items', lastIndex, 'lists', childIndex],
            );
            if (nested !== null) {
                return nested;
            }
        }
        return {path: [...blockPath, 'items', lastIndex]};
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
    if (empty) {
        const childLists = (item.children ?? []).filter((child) => (
            (child.items ?? []).length > 0
        ));
        if (list.items.length === 1) {
            if (isOutermostList) {
                deleteSourcesAlongPath(doc, path);
                if (childLists.length > 0) {
                    childLists.forEach((child, index) => {
                        delete child.source;
                        if (index === 0) {
                            if (list.gapBefore !== undefined) {
                                child.gapBefore = list.gapBefore;
                            }
                        } else {
                            child.gapBefore = '\n\n';
                        }
                    });
                    container.blocks.splice(listIndex, 1, ...childLists);
                    const first = firstLeafPathInBlock(
                        childLists[0],
                        [...container.prefix, listIndex],
                    );
                    return selectionAtLeaf(
                        first === null ? [...container.prefix, listIndex] : first.path,
                        0,
                    );
                }
                const paragraph = createEmptyParagraph();
                paragraph.inline = [];
                if (list.gapBefore !== undefined) {
                    paragraph.gapBefore = list.gapBefore;
                }
                container.blocks.splice(listIndex, 1, paragraph);
                return selectionAtLeaf([...container.prefix, listIndex], 0);
            }
            if (path.includes('lists')) {
                const parentItemPath = path.slice(0, -4);
                const parentLeaf = locateLeaf(doc, parentItemPath);
                if (parentLeaf !== null && parentLeaf.item !== undefined) {
                    const parentEnd = inlineVisibleLength(parentLeaf.item.inline ?? []);
                    deleteSourcesAlongPath(doc, path);
                    delete parentLeaf.list.source;
                    if (childLists.length > 0) {
                        for (const child of childLists) {
                            delete child.source;
                            child.gapBefore = '\n\n';
                        }
                        leaf.blocks.splice(leaf.blockIndex, 1, ...childLists);
                    } else {
                        leaf.blocks.splice(leaf.blockIndex, 1);
                    }
                    return selectionAtLeaf(parentItemPath, parentEnd);
                }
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
            childLists.forEach((child, index) => {
                delete child.source;
                child.gapBefore = index === 0 ? (list.gapBefore ?? '\n\n') : '\n\n';
            });
            leaf.blocks.splice(leaf.blockIndex, 0, ...childLists);
            list.items.splice(itemIndex, 1);
            list.gapBefore = '\n\n';
            const promotedBasePath = isOutermostList
                ? [...container.prefix, leaf.blockIndex]
                : [...path.slice(0, -4), 'lists', leaf.blockIndex];
            const first = firstLeafPathInBlock(childLists[0], promotedBasePath);
            return selectionAtLeaf(
                first === null ? promotedBasePath : first.path,
                0,
            );
        }
        list.items.splice(itemIndex, 1);
        if (itemIndex > 0) {
            const targetItem = list.items[itemIndex - 1];
            return selectionAtLeaf(
                [...path.slice(0, -1), itemIndex - 1],
                inlineVisibleLength(targetItem.inline ?? []),
            );
        }
        return selectionAtLeaf([...path.slice(0, -1), 0], 0);
    }
    if (itemIndex > 0) {
        deleteSourcesAlongPath(doc, path);
        const previous = list.items[itemIndex - 1];
        const previousEnd = inlineVisibleLength(previous.inline ?? []);
        previous.inline = mergeInlineAcrossBoundary(
            previous.inline ?? [],
            item.inline ?? [],
        );
        const childLists = (item.children ?? []).filter((child) => (
            (child.items ?? []).length > 0
        ));
        if (childLists.length > 0) {
            appendChildListsToItem(previous, childLists);
        }
        delete list.source;
        list.items.splice(itemIndex, 1);
        return selectionAtLeaf(
            [...path.slice(0, -1), itemIndex - 1],
            previousEnd,
        );
    }
    // First non-empty item of a list: outdent/convert into paragraph.
    if (isOutermostList) {
        deleteSourcesAlongPath(doc, path);
        const childLists = (item.children ?? []).filter((child) => (
            (child.items ?? []).length > 0
        ));
        if (list.items.length === 1) {
            const paragraph = createEmptyParagraph();
            paragraph.inline = item.inline;
            if (list.gapBefore !== undefined) {
                paragraph.gapBefore = list.gapBefore;
            }
            for (const child of childLists) {
                delete child.source;
                child.gapBefore = '\n\n';
            }
            if (list.gapBefore !== undefined && childLists[0] !== undefined) {
                childLists[0].gapBefore = list.gapBefore;
            }
            container.blocks.splice(listIndex, 1, paragraph, ...childLists);
            return selectionAtLeaf([...container.prefix, listIndex], 0);
        }
        const paragraph = createEmptyParagraph();
        paragraph.inline = item.inline;
        paragraph.gapBefore = list.gapBefore ?? '\n\n';
        list.gapBefore = '\n\n';
        for (const child of childLists) {
            delete child.source;
            child.gapBefore = '\n\n';
        }
        delete list.source;
        container.blocks.splice(listIndex, 0, paragraph, ...childLists);
        list.items.splice(itemIndex, 1);
        return selectionAtLeaf(
            [...container.prefix, listIndex],
            inlineVisibleLength(paragraph.inline),
        );
    }
    if (path.includes('lists')) {
        const parentItemPath = path.slice(0, -4);
        const parentLeaf = locateLeaf(doc, parentItemPath);
        if (parentLeaf !== null && parentLeaf.item !== undefined) {
            const parentList = parentLeaf.list;
            const parentItemIndex = parentLeaf.itemIndex;
            deleteSourcesAlongPath(doc, path);
            delete parentList.source;
            leaf.blocks.splice(leaf.blockIndex, 1);
            const movedItems = list.items.splice(0);
            const targetOrdered = parentList.ordered;
            const parentIndent = parentLeaf.item.indent ?? '';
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
            if (typeof path[position + 1] !== 'number' || block.contentDoc === undefined) {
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
        const childLists = (chain.leafItem.item.children ?? []).filter((child) => (
            (child.items ?? []).length > 0
        ));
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
    const activeLiteralRun = literalInlineRunContinuation(state);
    if (activeLiteralRun !== null) {
        if (activeLiteralRun.visible === false
            || literalRunDeleteForwardTargetsCode(state)) {
            return clearLiteralInlineRunState(state);
        }
        state = clearLiteralInlineRunState(state);
    }
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        return state;
    }
    const nextDoc = cloneDocument(state.document);
    let selection = normalizeSelection(nextDoc, state.selection);
    if (!selectionIsCollapsed(selection)) {
        const deleted = deleteSelectionPreservingInlineCode(nextDoc, selection);
        if (deleted === null) {
            return state;
        }
        return commitState(state, nextDoc, deleted.selection);
    }
    const ordered = orderedSelection(nextDoc, selection);
    const path = ordered.start.path;
    const offset = ordered.start.offset;
    const leaf = locateLeaf(nextDoc, path);
    if (leaf === null) {
        return state;
    }
    const insideInlineCode = leaf.kind === 'inline'
        && inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.anchor);
    const length = leaf.kind === 'code'
        ? String(leaf.node.content ?? '').length
        : inlineVisibleLength(leaf.node.inline ?? []);
    const pending = state.pendingBreak ?? null;
    if (pending !== null && sameLeafPath(pending.path, path)) {
        const atBoundary = length === 0
            || (pending.side === 'trailing' && offset === length)
            || (pending.side === 'leading' && offset === 0);
        if (atBoundary) {
            const count = Math.max(1, pending.count ?? 1) - 1;
            return {
                ...state,
                document: nextDoc,
                pendingBreak: count > 0 ? {...pending, count} : null,
            };
        }
    }
    if (offset < length) {
        if (leaf.kind === 'code') {
            const content = String(leaf.node.content ?? '');
            setCodeContent(nextDoc, path, content.slice(0, offset) + content.slice(offset + 1));
            return commitState(state, nextDoc, selectionAtLeaf(path, offset));
        }
        const result = deleteInlineRange(leaf.node.inline ?? [], offset, offset + 1);
        setLeafInline(nextDoc, path, result.inline);
        const nextSelection = selectionWithInlineCodeAffinity(
            nextDoc,
            selectionAtLeaf(path, offset),
            insideInlineCode,
        );
        return commitState(state, nextDoc, nextSelection);
    }
    const followingHr = followingHrBoundary(nextDoc, path, offset, leaf, length);
    if (followingHr !== null) {
        return commitState(
            state,
            nextDoc,
            selectionWithInlineCodeAffinity(
                nextDoc,
                removeAdjacentHrBoundary(nextDoc, followingHr, path, offset, 'forward'),
                insideInlineCode,
            ),
        );
    }
    if (leaf.item !== undefined) {
        if (leaf.itemIndex < leaf.list.items.length - 1) {
            deleteSourcesAlongPath(nextDoc, path);
            const nextItem = leaf.list.items[leaf.itemIndex + 1];
            leaf.item.inline = mergeInlineAcrossBoundary(
                leaf.item.inline ?? [],
                nextItem.inline ?? [],
            );
            const childLists = (nextItem.children ?? []).filter((child) => (
                (child.items ?? []).length > 0
            ));
            if (childLists.length > 0) {
                appendChildListsToItem(leaf.item, childLists);
            }
            leaf.list.items.splice(leaf.itemIndex + 1, 1);
            delete leaf.list.source;
            return commitState(
                state,
                nextDoc,
                selectionWithInlineCodeAffinity(
                    nextDoc,
                    selectionAtLeaf(path, offset),
                    insideInlineCode,
                ),
            );
        }
        return state;
    }
    if (leaf.kind === 'code') {
        if (leaf.blocks.length > leaf.blockIndex + 1) {
            const next = leaf.blocks[leaf.blockIndex + 1];
            if (next.type === 'paragraph' || next.type === 'heading' || next.type === 'subtext') {
                const nextContent = String(leaf.node.content ?? '')
                    + inlineVisibleText(next.inline ?? []);
                deleteSourcesAlongPath(nextDoc, path);
                setCodeContent(nextDoc, path, nextContent);
                leaf.blocks.splice(leaf.blockIndex + 1, 1);
                return commitState(state, nextDoc, selectionAtLeaf(path, offset));
            }
            if (next.type === 'codeBlock') {
                const nextContent = String(leaf.node.content ?? '')
                    + String(next.content ?? '');
                deleteSourcesAlongPath(nextDoc, path);
                setCodeContent(nextDoc, path, nextContent);
                leaf.blocks.splice(leaf.blockIndex + 1, 1);
                return commitState(state, nextDoc, selectionAtLeaf(path, offset));
            }
        }
        return state;
    }
    if (leaf.blocks.length > leaf.blockIndex + 1) {
        const next = leaf.blocks[leaf.blockIndex + 1];
        if (next.type === 'paragraph' || next.type === 'heading' || next.type === 'subtext') {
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
                selectionWithInlineCodeAffinity(
                    nextDoc,
                    selectionAtLeaf(path, offset),
                    insideInlineCode,
                ),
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
                selectionWithInlineCodeAffinity(
                    nextDoc,
                    selectionAtLeaf(path, offset),
                    insideInlineCode,
                ),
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

function stripTrailingBoundaryBreaks(nodes) {
    const list = [...(nodes ?? [])];
    let count = 0;
    while (list.length > 0) {
        const last = list[list.length - 1];
        if (last?.type === 'break') {
            list.pop();
            count++;
            continue;
        }
        if ((isWrapperNode(last) || last?.type === 'link') && Array.isArray(last.children)) {
            const inner = stripTrailingBoundaryBreaks(last.children);
            if (inner.count > 0) {
                count += inner.count;
                if (inner.nodes.length === 0) {
                    list.pop();
                    continue;
                }
                const replacement = last.type === 'link'
                    ? {type: 'link', url: last.url, children: inner.nodes}
                    : {type: last.type, children: inner.nodes};
                if (last.marker !== undefined) {
                    replacement.marker = last.marker;
                }
                list[list.length - 1] = replacement;
                continue;
            }
        }
        break;
    }
    return {nodes: list, count};
}

function stripLeadingBoundaryBreaks(nodes) {
    const list = [...(nodes ?? [])];
    let count = 0;
    while (list.length > 0) {
        const first = list[0];
        if (first?.type === 'break') {
            list.shift();
            count++;
            continue;
        }
        if ((isWrapperNode(first) || first?.type === 'link') && Array.isArray(first.children)) {
            const inner = stripLeadingBoundaryBreaks(first.children);
            if (inner.count > 0) {
                count += inner.count;
                if (inner.nodes.length === 0) {
                    list.shift();
                    continue;
                }
                const replacement = first.type === 'link'
                    ? {type: 'link', url: first.url, children: inner.nodes}
                    : {type: first.type, children: inner.nodes};
                if (first.marker !== undefined) {
                    replacement.marker = first.marker;
                }
                list[0] = replacement;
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
        stripped = stripTrailingBoundaryBreaks(merged);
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
        stripped = stripLeadingBoundaryBreaks(merged);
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
    if (key[key.length - 1] === 'children' && array.length === 0) {
        const parentBlockPath = blockPath.slice(0, -2);
        if (parentBlockPath.length > 0) {
            return removeEmptiedBlockPreservingCurrent(doc, parentBlockPath, nextCurrent);
        }
    }
    return {removed: true, currentPath: nextCurrent};
}

function removeEmptiedLeafPreservingCurrent(doc, removedPath, currentPath) {
    if (removedPath.length >= 2 && removedPath[removedPath.length - 2] === 'items') {
        const key = removedPath.slice(0, -1);
        const array = resolveArrayForPrefix(doc, key);
        const index = removedPath[removedPath.length - 1];
        if (!Array.isArray(array) || index < 0 || index >= array.length) {
            return {removed: false, currentPath};
        }
        deleteSourcesAlongPath(doc, removedPath);
        let nextCurrent = adjustPathForSplice(currentPath, key, index);
        array.splice(index, 1);
        if (array.length === 0) {
            const listBlockPath = removedPath.slice(0, -2);
            return removeEmptiedBlockPreservingCurrent(doc, listBlockPath, nextCurrent);
        }
        return {removed: true, currentPath: nextCurrent};
    }
    return removeEmptiedBlockPreservingCurrent(doc, removedPath, currentPath);
}

function adjacentLeafCanPrune(doc, path) {
    const leaf = locateLeaf(doc, path);
    if (leaf === null) {
        return false;
    }
    if (leaf.item !== undefined) {
        const hasChildren = (leaf.item.children ?? []).some((child) => (
            (child.items ?? []).length > 0
        ));
        if (hasChildren) {
            return false;
        }
    }
    return true;
}

function deleteWord(state, direction) {
    const activeLiteralRun = literalInlineRunContinuation(state);
    if (activeLiteralRun !== null) {
        if (activeLiteralRun.visible === false) {
            return clearLiteralInlineRunState(state);
        }
        state = clearLiteralInlineRunState(state);
    }
    if (state.pendingBlockEscape !== null && state.pendingBlockEscape !== undefined) {
        return state;
    }
    const nextDoc = cloneDocument(state.document);
    let selection = normalizeSelection(nextDoc, state.selection);
    if (!selectionIsCollapsed(selection)) {
        const deleted = deleteSelectionPreservingInlineCode(nextDoc, selection);
        if (deleted === null) {
            return state;
        }
        return commitState(state, nextDoc, deleted.selection);
    }
    const ordered = orderedSelection(nextDoc, selection);
    const path = ordered.start.path;
    const offset = ordered.start.offset;
    const leaf = locateLeaf(nextDoc, path);
    if (leaf === null) {
        return state;
    }
    const insideInlineCode = leaf.kind === 'inline'
        && inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.anchor);
    const pending = state.pendingBreak ?? null;
    if (pending !== null && sameLeafPath(pending.path, path)) {
        const length = leafWordText(leaf).length;
        const atBoundary = length === 0
            || (pending.side === 'trailing' && offset === length)
            || (pending.side === 'leading' && offset === 0);
        if (atBoundary) {
            const count = Math.max(1, pending.count ?? 1) - 1;
            return {
                ...state,
                document: nextDoc,
                pendingBreak: count > 0 ? {...pending, count} : null,
            };
        }
    }
    const leaves = collectLeavesForSelection(nextDoc);
    const currentIndex = leaves.findIndex((entry) => sameLeafPath(entry.path, path));
    const text = leafWordText(leaf);
    if (direction === 'backward') {
        if (offset > 0) {
            const target = wordDeleteBackwardTarget(text, offset);
            if (target !== null && target < offset) {
                const result = deleteInlineWordRange(nextDoc, path, target, offset);
                if (result !== null) {
                    return commitState(
                        state,
                        nextDoc,
                        selectionWithInlineCodeAffinity(
                            nextDoc,
                            result.selection,
                            insideInlineCode,
                        ),
                        {pendingBreak: result.pendingBreak},
                    );
                }
            }
        }
        for (let index = currentIndex - 1; index >= 0; index--) {
            const previousEntry = leaves[index];
            const previousLeaf = locateLeaf(nextDoc, previousEntry.path);
            if (previousLeaf === null) {
                continue;
            }
            const previousText = leafWordText(previousLeaf);
            if (previousText === '') {
                continue;
            }
            const target = wordDeleteBackwardTarget(previousText, previousText.length);
            if (target === null) {
                continue;
            }
            const deleted = deleteInlineWordRange(
                nextDoc,
                previousEntry.path,
                target,
                previousText.length,
            );
            if (deleted === null) {
                return state;
            }
            const updatedPrevious = locateLeaf(nextDoc, previousEntry.path);
            if (leafWordText(updatedPrevious) === ''
                && adjacentLeafCanPrune(nextDoc, previousEntry.path)) {
                const prune = removeEmptiedLeafPreservingCurrent(
                    nextDoc,
                    previousEntry.path,
                    path,
                );
                if (!prune.removed) {
                    return state;
                }
                return commitState(
                    state,
                    nextDoc,
                    selectionWithInlineCodeAffinity(
                        nextDoc,
                        selectionAtLeaf(prune.currentPath, offset),
                        insideInlineCode,
                    ),
                );
            }
            return commitState(
                state,
                nextDoc,
                selectionWithInlineCodeAffinity(
                    nextDoc,
                    selectionAtLeaf(path, offset),
                    insideInlineCode,
                ),
            );
        }
        return state;
    }
    if (offset < text.length) {
        const target = wordDeleteForwardTarget(text, offset);
        if (target !== null && target > offset) {
            const result = deleteInlineWordRange(nextDoc, path, offset, target);
            if (result !== null) {
                return commitState(
                    state,
                    nextDoc,
                    selectionWithInlineCodeAffinity(
                        nextDoc,
                        result.selection,
                        insideInlineCode,
                    ),
                    {pendingBreak: result.pendingBreak},
                );
            }
        }
    }
    for (let index = currentIndex + 1; index < leaves.length; index++) {
        const nextEntry = leaves[index];
        const nextLeaf = locateLeaf(nextDoc, nextEntry.path);
        if (nextLeaf === null) {
            continue;
        }
        const nextText = leafWordText(nextLeaf);
        if (nextText === '') {
            continue;
        }
        const target = wordDeleteForwardTarget(nextText, 0);
        if (target === null) {
            continue;
        }
        const deleted = deleteInlineWordRange(nextDoc, nextEntry.path, 0, target);
        if (deleted === null) {
            return state;
        }
        const updatedNext = locateLeaf(nextDoc, nextEntry.path);
        if (leafWordText(updatedNext) === ''
            && adjacentLeafCanPrune(nextDoc, nextEntry.path)) {
            const prune = removeEmptiedLeafPreservingCurrent(
                nextDoc,
                nextEntry.path,
                path,
            );
            if (!prune.removed) {
                return state;
            }
            return commitState(
                state,
                nextDoc,
                selectionWithInlineCodeAffinity(
                    nextDoc,
                    selectionAtLeaf(prune.currentPath, offset),
                    insideInlineCode,
                ),
            );
        }
        return commitState(
            state,
            nextDoc,
            selectionWithInlineCodeAffinity(
                nextDoc,
                selectionAtLeaf(path, offset),
                insideInlineCode,
            ),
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
    if (!isWrapperNode(slice.after[0])) {
        return null;
    }
    const nextInline = [...slice.before, ...parsed, ...slice.after];
    const nextCaretOffset = start + parsedVisible.length;
    const insideCode = inlineCodeRanges(parsed).some((range) => (
        range.end === parsedVisible.length
    ));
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

function deleteCrossTopLevelBlocks(doc, ordered, startLeaf, endLeaf) {
    const startBlockIndex = ordered.start.path[0];
    const endBlockIndex = ordered.end.path[0];
    const blocks = doc.blocks;
    const startBlock = blocks[startBlockIndex];
    const endBlock = blocks[endBlockIndex];
    if (startBlock === undefined || endBlock === undefined) {
        return null;
    }
    const isInlineLeafBlock = (block) => block.type === 'paragraph'
        || block.type === 'heading' || block.type === 'subtext';
    if (isInlineLeafBlock(startBlock) && isInlineLeafBlock(endBlock)) {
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
    const prefixBlocks = takeBlocksBefore(blocks, ordered.start.path, ordered.start.offset);
    const suffixBlocks = takeBlocksAfter(blocks, ordered.end.path, ordered.end.offset);
    const originalGap = blocks[startBlockIndex]?.gapBefore ?? '\n\n';
    const earlier = blocks.slice(0, startBlockIndex);
    const later = blocks.slice(endBlockIndex + 1);
    const prefixPart = prefixBlocks.slice(startBlockIndex);
    const suffixPart = suffixBlocks.slice(
        0,
        Math.max(0, suffixBlocks.length - later.length),
    );
    const boundaryIndex = startBlockIndex + prefixPart.length;
    const nextBlocks = [...earlier, ...prefixPart, ...suffixPart, ...later];
    if (nextBlocks.length === 0) {
        const paragraph = createEmptyParagraph();
        paragraph.gapBefore = originalGap;
        blocks.splice(0, blocks.length, paragraph);
        return {selection: selectionAtLeaf([0], 0)};
    }
    if (boundaryIndex < nextBlocks.length) {
        nextBlocks[boundaryIndex].gapBefore = prefixPart.length > 0 ? '\n\n' : originalGap;
    }
    blocks.splice(0, blocks.length, ...nextBlocks);
    const lastPrefixIndex = prefixPart.length > 0
        ? startBlockIndex + prefixPart.length - 1
        : startBlockIndex - 1;
    if (lastPrefixIndex >= 0 && lastPrefixIndex < blocks.length) {
        const lastPath = lastLeafPathInBlock(blocks[lastPrefixIndex], [lastPrefixIndex]);
        if (lastPath !== null) {
            const lastLeaf = locateLeaf(doc, lastPath.path);
            const endOffset = lastLeaf?.kind === 'code'
                ? String(lastLeaf.node.content ?? '').length
                : inlineVisibleLength(lastLeaf?.node.inline ?? []);
            return {selection: selectionAtLeaf(lastPath.path, endOffset)};
        }
    }
    for (let index = boundaryIndex; index < blocks.length; index++) {
        const firstPath = firstLeafPathInBlock(blocks[index], [index]);
        if (firstPath !== null) {
            return {selection: selectionAtLeaf(firstPath.path, 0)};
        }
    }
    return {
        selection: selectionAtLeaf(
            [Math.min(boundaryIndex, Math.max(0, blocks.length - 1))],
            0,
        ),
    };
}

function firstLeafPathInBlock(block, blockPath) {
    if (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext'
        || block.type === 'codeBlock') {
        return {path: blockPath};
    }
    if (block.type === 'blockquote') {
        const children = block.contentDoc?.blocks ?? [];
        if (children.length > 0) {
            return firstLeafPathInBlock(children[0], [...blockPath, 'children', 0]);
        }
    }
    if (block.type === 'list') {
        const items = block.items ?? [];
        if (items.length > 0) {
            return {path: [...blockPath, 'items', 0]};
        }
    }
    return null;
}

function takeBlocksBefore(blocks, path, offset) {
    const blockIndex = path[0];
    const block = blocks[blockIndex];
    if (block === undefined) {
        return [];
    }
    const rest = path.slice(1);
    const earlier = blocks.slice(0, blockIndex);
    if (rest.length === 0) {
        if (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext') {
            const before = trimBlockBoundaryBreaks(dirtyInlineEnd(
                sliceInline(block.inline ?? [], 0, offset).selected,
            ));
            if (inlineVisibleLength(before) === 0) {
                return [...earlier];
            }
            const clone = {...block, inline: before};
            delete clone.source;
            return [...earlier, clone];
        }
        if (block.type === 'codeBlock') {
            const content = String(block.content ?? '').slice(0, offset);
            if (content === '' && offset === 0) {
                return [...earlier];
            }
            const clone = {...block, content, contentLineCount: content === '' ? 0 : content.split('\n').length};
            delete clone.source;
            return [...earlier, clone];
        }
        return [...earlier, block];
    }
    if (rest[0] === 'children' && block.type === 'blockquote') {
        const childPath = [rest[1], ...rest.slice(2)];
        const innerPrefix = takeBlocksBefore(block.contentDoc.blocks, childPath, offset);
        if (innerPrefix.length === 0) {
            return [...earlier];
        }
        const clone = {
            ...block,
            contentDoc: {...block.contentDoc, blocks: innerPrefix},
        };
        delete clone.source;
        return [...earlier, clone];
    }
    if (rest[0] === 'items' && block.type === 'list') {
        const itemIndex = rest[1];
        const item = block.items[itemIndex];
        if (item === undefined) {
            return [...earlier];
        }
        const itemRest = rest.slice(2);
        let partialItem = null;
        if (itemRest.length === 0) {
            const before = trimBlockBoundaryBreaks(dirtyInlineEnd(
                sliceInline(item.inline ?? [], 0, offset).selected,
            ));
            if (inlineVisibleLength(before) > 0) {
                partialItem = {...item, inline: before, children: []};
            }
        } else if (itemRest[0] === 'lists') {
            const childPath = [itemRest[1], ...itemRest.slice(2)];
            const childPrefix = takeBlocksBefore(item.children, childPath, offset);
            if (inlineVisibleLength(item.inline ?? []) > 0 || childPrefix.length > 0) {
                partialItem = {...item, children: childPrefix};
            }
        }
        const items = [...block.items.slice(0, itemIndex)];
        if (partialItem !== null) {
            items.push(partialItem);
        }
        if (items.length === 0) {
            return [...earlier];
        }
        const clone = {...block, items};
        delete clone.source;
        return [...earlier, clone];
    }
    return [...earlier, block];
}

function takeBlocksAfter(blocks, path, offset) {
    const blockIndex = path[0];
    const block = blocks[blockIndex];
    if (block === undefined) {
        return [];
    }
    const rest = path.slice(1);
    const later = blocks.slice(blockIndex + 1);
    if (rest.length === 0) {
        if (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext') {
            const after = trimBlockBoundaryBreaks(dirtyInlineStart(
                sliceInline(block.inline ?? [], 0, offset).after,
            ));
            if (inlineVisibleLength(after) === 0) {
                return [...later];
            }
            const clone = {...block, inline: after};
            delete clone.source;
            return [clone, ...later];
        }
        if (block.type === 'codeBlock') {
            const content = String(block.content ?? '').slice(offset);
            if (content === '') {
                return [...later];
            }
            const clone = {...block, content, contentLineCount: content.split('\n').length};
            delete clone.source;
            return [clone, ...later];
        }
        return [block, ...later];
    }
    if (rest[0] === 'children' && block.type === 'blockquote') {
        const childPath = [rest[1], ...rest.slice(2)];
        const innerSuffix = takeBlocksAfter(block.contentDoc.blocks, childPath, offset);
        if (innerSuffix.length === 0) {
            return [...later];
        }
        const clone = {
            ...block,
            contentDoc: {...block.contentDoc, blocks: innerSuffix},
        };
        delete clone.source;
        return [clone, ...later];
    }
    if (rest[0] === 'items' && block.type === 'list') {
        const itemIndex = rest[1];
        const item = block.items[itemIndex];
        if (item === undefined) {
            return [...later];
        }
        const itemRest = rest.slice(2);
        let partialItem = null;
        if (itemRest.length === 0) {
            const after = trimBlockBoundaryBreaks(dirtyInlineStart(
                sliceInline(item.inline ?? [], 0, offset).after,
            ));
            if (inlineVisibleLength(after) > 0) {
                partialItem = {...item, inline: after};
            } else if ((item.children ?? []).length > 0) {
                partialItem = {...item, inline: [], children: item.children};
            }
        } else if (itemRest[0] === 'lists') {
            const childPath = [itemRest[1], ...itemRest.slice(2)];
            const childSuffix = takeBlocksAfter(item.children, childPath, offset);
            if (childSuffix.length > 0) {
                partialItem = {...item, inline: [], children: childSuffix};
            }
        }
        const items = [];
        if (partialItem !== null) {
            items.push(partialItem);
        }
        items.push(...block.items.slice(itemIndex + 1));
        if (items.length === 0) {
            return [...later];
        }
        const clone = {...block, items};
        delete clone.source;
        return [clone, ...later];
    }
    return [block, ...later];
}
function truncateListAfterAnchor(list, relPath) {
    const itemIndex = relPath[1];
    if (!Number.isInteger(itemIndex) || list.items[itemIndex] === undefined) {
        return;
    }
    list.items.splice(itemIndex + 1);
    const item = list.items[itemIndex];
    const rest = relPath.slice(2);
    if (rest.length === 0) {
        item.children = [];
    } else if (rest[0] === 'lists') {
        const childIndex = rest[1];
        item.children.splice(childIndex + 1);
        const childList = item.children[childIndex];
        if (childList !== undefined) {
            truncateListAfterAnchor(childList, rest.slice(2));
        }
    }
    delete list.source;
}

function trimListBeforeAnchor(list, relPath) {
    const itemIndex = relPath[1];
    if (!Number.isInteger(itemIndex) || list.items[itemIndex] === undefined) {
        return;
    }
    list.items.splice(0, itemIndex);
    const item = list.items[0];
    const rest = relPath.slice(2);
    if (rest.length === 0) {
        item.inline = [];
    } else if (rest[0] === 'lists') {
        item.inline = [];
        const childIndex = rest[1];
        item.children.splice(0, childIndex);
        const childList = item.children[0];
        if (childList !== undefined) {
            trimListBeforeAnchor(childList, rest.slice(2));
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
        const hasChildren = (item.children ?? []).some((child) => (
            (child.items ?? []).length > 0
        ));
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
        const hasChildren = (item.children ?? []).some((child) => (
            (child.items ?? []).length > 0
        ));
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
                truncateListAfterAnchor(childList, startRest.slice(2));
            }
        }
        endItem.inline = [];
        if (endRest[0] === 'lists') {
            const childIndex = endRest[1];
            endItem.children.splice(0, childIndex);
            const childList = endItem.children[0];
            if (childList !== undefined) {
                trimListBeforeAnchor(childList, endRest.slice(2));
                cleanupTrimmedEndList(childList, endRest.slice(2));
                if ((childList.items ?? []).length === 0) {
                    endItem.children.shift();
                }
            }
        }
        list.items.splice(startIndex + 1, endIndex - startIndex - 1);
        const remainingChildren = (endItem.children ?? []).filter((child) => (
            (child.items ?? []).length > 0
        ));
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
                trimListBeforeAnchor(targetList, endRest.slice(2));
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
                    truncateListAfterAnchor(startList, startRest.slice(2));
                }
                if (endList !== undefined) {
                    trimListBeforeAnchor(endList, endRest.slice(2));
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
    const prefixBlocks = takeBlocksBefore(blocks, startRel, startOffset);
    const suffixBlocks = takeBlocksAfter(blocks, endRel, endOffset);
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
        const paragraph = createEmptyParagraph();
        paragraph.gapBefore = originalGap;
        blocks.splice(0, blocks.length, paragraph);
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
        const lastRel = lastLeafPathInBlock(blocks[lastPrefixIndex], [lastPrefixIndex]);
        if (lastRel !== null) {
            const absolutePath = [...containerPrefix, ...lastRel.path];
            const leaf = locateLeaf(doc, absolutePath);
            const end = leaf?.kind === 'code'
                ? String(leaf.node.content ?? '').length
                : inlineVisibleLength(leaf?.node.inline ?? []);
            return {path: absolutePath, offset: end};
        }
    }
    for (let index = boundaryIndex; index < blocks.length; index++) {
        const firstRel = firstLeafPathInBlock(blocks[index], [index]);
        if (firstRel !== null) {
            return {path: [...containerPrefix, ...firstRel.path], offset: 0};
        }
    }
    return {
        path: [...containerPrefix, Math.min(boundaryIndex, Math.max(0, blocks.length - 1))],
        offset: 0,
    };
}

function selectionAfterEmptiedListStart(doc, startPath, startLeaf) {
    const startItem = startLeaf.item;
    if (startItem === undefined || inlineVisibleLength(startItem.inline ?? []) !== 0) {
        return null;
    }
    const hasChildren = (startItem.children ?? []).some((child) => (
        (child.items ?? []).length > 0
    ));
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
            const startInline = startLeaf.item.inline ?? [];
            const endInline = endLeaf.item.inline ?? [];
            const prefix = sliceInline(
                startInline,
                startOffset,
                inlineVisibleLength(startInline),
            ).before;
            const suffix = sliceInline(endInline, 0, endOffset).after;
            startLeaf.item.inline = trimBlockBoundaryBreaks(
                mergeInlineAcrossBoundary(prefix, suffix),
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

    if (startLeaf.item !== undefined && endLeaf.item !== undefined
        && startLeaf.list === endLeaf.list
        && startLeaf.itemIndex !== endLeaf.itemIndex) {
        const startSlice = sliceInline(
            startLeaf.item.inline ?? [],
            startOffset,
            inlineVisibleLength(startLeaf.item.inline ?? []),
        );
        const endSlice = sliceInline(endLeaf.item.inline ?? [], 0, endOffset);
        startLeaf.item.inline = trimBlockBoundaryBreaks(
            mergeInlineAcrossBoundary(startSlice.before, endSlice.after),
        );
        deleteSourcesAlongPath(doc, startPath);
        startLeaf.list.items.splice(startLeaf.itemIndex + 1, endLeaf.itemIndex - startLeaf.itemIndex);
        return {
            selection: selectionAtLeaf(
                startPath,
                Math.min(startOffset, inlineVisibleLength(startLeaf.item.inline)),
            ),
        };
    }

    if (startPath.length === 3 && endPath.length === 3
        && startPath[1] === 'items' && endPath[1] === 'items'
        && startPath[0] === endPath[0]) {
        const list = doc.blocks[startPath[0]];
        if (list?.type === 'list') {
            const startItem = list.items[startPath[2]];
            const endItem = list.items[endPath[2]];
            if (startItem !== undefined && endItem !== undefined) {
                const startSlice = sliceInline(
                    startItem.inline ?? [],
                    startOffset,
                    inlineVisibleLength(startItem.inline ?? []),
                );
                const endSlice = sliceInline(endItem.inline ?? [], 0, endOffset);
                startItem.inline = trimBlockBoundaryBreaks(
                    mergeInlineAcrossBoundary(startSlice.before, endSlice.after),
                );
                list.items.splice(startPath[2] + 1, endPath[2] - startPath[2]);
                delete list.source;
                return {
                    selection: selectionAtLeaf(
                        startPath,
                        Math.min(startOffset, inlineVisibleLength(startItem.inline)),
                    ),
                };
            }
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
                const isInlineLeaf = (block) => block !== undefined
                    && (block.type === 'paragraph' || block.type === 'heading'
                        || block.type === 'subtext');
                if (isInlineLeaf(first) && isInlineLeaf(last)) {
                    const before = sliceInline(
                        first.inline ?? [],
                        startOffset,
                        inlineVisibleLength(first.inline ?? []),
                    ).before;
                    const after = sliceInline(last.inline ?? [], 0, endOffset).after;
                    first.inline = trimBlockBoundaryBreaks(mergeInlineAcrossBoundary(before, after));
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
            } else if (startChild === endChild) {
                const child = children[startChild];
                if (child?.type === 'list' && startLeaf.item !== undefined && endLeaf !== undefined) {
                    // Cross-item deletion inside a list nested in a quote block.
                    const startItem = startLeaf.item;
                    const endItem = endLeaf.item;
                    if (startLeaf.list === endLeaf.list && startItem !== endItem) {
                        const startSlice = sliceInline(
                            startItem.inline ?? [],
                            startOffset,
                            inlineVisibleLength(startItem.inline ?? []),
                        );
                        const endSlice = sliceInline(endItem.inline ?? [], 0, endOffset);
                        startItem.inline = trimBlockBoundaryBreaks(
                            mergeInlineAcrossBoundary(startSlice.before, endSlice.after),
                        );
                        startLeaf.list.items.splice(
                            startLeaf.itemIndex + 1,
                            endLeaf.itemIndex - startLeaf.itemIndex,
                        );
                        deleteSourcesAlongPath(doc, startPath);
                        return {
                            selection: selectionAtLeaf(
                                startPath,
                                Math.min(startOffset, inlineVisibleLength(startItem.inline)),
                            ),
                        };
                    }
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

function commandTypeFor(type) {
    return INLINE_TYPE_COMMANDS[type];
}

export function activeFormatting(state) {
    const blockedInline = new Set(state.suppressedInline ?? []);
    const pendingInline = new Set(state.pendingInline ?? []);
    const inline = {};
    for (const [command, type] of Object.entries(INLINE_COMMAND_TYPES)) {
        let active = false;
        if (blockedInline.has(command)) {
            active = false;
        } else if (pendingInline.has(command)) {
            active = true;
        } else {
            active = selectionHasInlineFormat(state.document, state.selection, command);
        }
        inline[command] = active;
    }
    const block = {};
    for (const command of BLOCK_COMMANDS) {
        if (command === 'horizontal-rule') {
            block[command] = false;
            continue;
        }
        block[command] = state.pendingBlockEscape === null || state.pendingBlockEscape === undefined
            ? blockCommandActive(state.document, state.selection, command)
            : false;
    }
    return {inline, block};
}

function selectionHasInlineFormat(doc, selection, command) {
    const ordered = orderedSelection(doc, selection);
    const collapsed = anchorsEqual(ordered.start, ordered.end);
    if (collapsed && sameLeafPath(ordered.start.path, ordered.end.path)) {
        const leaf = locateLeaf(doc, ordered.start.path);
        if (leaf === null || leaf.kind !== 'inline') {
            return false;
        }
        const wrappers = activeWrappersAtSelection(
            leaf.node.inline ?? [],
            ordered.start.offset,
            ordered.end.offset,
            true,
            {
                includeLeafEndBoundary: true,
                insideCodeAffinity: ordered.start.affinity === 'inside-code',
            },
        );
        return wrappers.some((wrapper) => commandTypeFor(wrapper.type) === command);
    }
    const leaves = collectLeavesForSelection(doc);
    const startKey = JSON.stringify(ordered.start.path);
    const endKey = JSON.stringify(ordered.end.path);
    const startIndex = leaves.findIndex((leaf) => JSON.stringify(leaf.path) === startKey);
    const endIndex = leaves.findIndex((leaf) => JSON.stringify(leaf.path) === endKey);
    if (startIndex === -1 || endIndex === -1) {
        return false;
    }
    for (let index = startIndex; index <= endIndex; index++) {
        const leafInfo = leaves[index];
        let start = index === startIndex ? ordered.start.offset : 0;
        let end = index === endIndex ? ordered.end.offset : leafInfo.length;
        if (start === end) {
            continue;
        }
        const leaf = locateLeaf(doc, leafInfo.path);
        if (leaf === null || leaf.kind !== 'inline') {
            return false;
        }
        const slice = sliceInline(leaf.node.inline ?? [], start, end);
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
            return {
                ...state,
                suppressedInline: [...suppressed],
                pendingInline: [...pending],
                literalInlineRun: null,
                pendingBlockEscape: null,
                pendingBreak: null,
            };
        }
        return applyInlineCommandAcrossLeaves(state, command);
    }
    return applyBlockCommand(state, command);
}

function applyInlineCommandAcrossLeaves(state, command) {
    const nextDoc = cloneDocument(state.document);
    const {selected} = selectionLeavesInRange(nextDoc, state.selection);
    const cleared = () => ({
        ...state,
        suppressedInline: [],
        pendingInline: [],
        literalInlineRun: null,
        pendingBlockEscape: null,
        pendingBreak: null,
    });
    let blockedByCode = false;
    for (const segment of selected) {
        if (segment.startOffset >= segment.endOffset) {
            continue;
        }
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
        if (trimmed.start < trimmed.end) {
            const relation = inlineCodeRelationAtRange(inline, trimmed.start, trimmed.end);
            if (relation.intersects) {
                const trimmedSelection = trimmed.start !== segment.startOffset
                    || trimmed.end !== segment.endOffset;
                if (command === 'inline-code') {
                    if (!relation.exactWholeCode || trimmedSelection) {
                        blockedByCode = true;
                        break;
                    }
                } else {
                    const slice = sliceInline(inline, trimmed.start, trimmed.end);
                    if (inlineNodesAreCodeOnly(slice.selected)) {
                        blockedByCode = true;
                        break;
                    }
                }
            }
        }
    }
    if (blockedByCode) {
        return cleared();
    }
    let changed = false;
    for (const segment of selected) {
        if (segment.startOffset >= segment.endOffset) {
            continue;
        }
        const leaf = locateLeaf(nextDoc, segment.leaf.path);
        if (leaf === null || leaf.kind !== 'inline') {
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
    return commitState(state, nextDoc, state.selection, {
        suppressedInline: [],
        pendingInline: [],
        pendingBlockEscape: null,
    });
}

function applyBlockCommand(state, command) {
    if (command === 'horizontal-rule') {
        return applyHorizontalRuleCommand(state);
    }
    if (command === 'h1' || command === 'h2' || command === 'h3') {
        command = 'heading';
    }
    const nextDoc = cloneDocument(state.document);
    let selection = normalizeSelection(nextDoc, state.selection);
    let result;
    switch (command) {
        case 'heading':
            result = applyHeadingCommand(nextDoc, selection);
            break;
        case 'bullet-list':
        case 'ordered-list':
            result = applyListCommand(nextDoc, selection, command === 'ordered-list');
            break;
        case 'blockquote':
            result = applyBlockquoteCommand(nextDoc, selection);
            break;
        case 'code-block':
            result = applyCodeBlockCommand(nextDoc, selection);
            break;
        default:
            result = null;
    }
    if (result === null) {
        return state;
    }
    return commitState(state, nextDoc, result.selection, {
        suppressedInline: [],
        pendingInline: [],
        pendingBlockEscape: null,
    });
}

function inlineLineLayout(inline) {
    const lengths = [0];
    for (const node of inline ?? []) {
        if (node.type === 'break') {
            lengths.push(0);
        } else {
            lengths[lengths.length - 1] += inlineVisibleLength([node]);
        }
    }
    return lengths;
}

function mapOffsetAcrossInlineLines(inline, offset) {
    const lengths = inlineLineLayout(inline);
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

function applyHeadingCommand(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    const startLeaf = locateLeaf(doc, ordered.start.path);
    const endLeaf = locateLeaf(doc, ordered.end.path);
    if (startLeaf === null || endLeaf === null
        || startLeaf.kind === 'code' || endLeaf.kind === 'code') {
        return null;
    }
    if (startLeaf.item !== undefined || endLeaf.item !== undefined) {
        return null;
    }
    if (startLeaf.blocks !== endLeaf.blocks) {
        return null;
    }
    const blocks = startLeaf.blocks;
    const startIndex = startLeaf.blockIndex;
    const endIndex = endLeaf.blockIndex;
    if (startIndex > endIndex) {
        return null;
    }
    const targets = blocks.slice(startIndex, endIndex + 1);
    if (!targets.every((block) => block.type === 'paragraph' || block.type === 'heading'
        || block.type === 'subtext')) {
        return null;
    }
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
                const paragraph = createEmptyParagraph();
                paragraph.inline = lines[lineIndex];
                paragraph.gapBefore = '\n\n';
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
            const changedLists = [];
            for (const list of lists) {
                if (list.ordered === ordered) {
                    continue;
                }
                list.ordered = ordered;
                for (let index = 0; index < list.items.length; index++) {
                    const item = list.items[index];
                    item.ordered = ordered;
                    item.marker = ordered ? `${index + 1}.` : '-';
                    item.markerSpacing = ' ';
                }
                delete list.source;
                changedLists.push(list);
            }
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
            if (!startLeaf.path.includes('lists')) {
                const replacement = [];
                let selectedParagraphIndex = -1;
                let selectedOffset = 0;
                list.items.forEach((item, itemIndex) => {
                    const paragraph = createEmptyParagraph();
                    paragraph.inline = item.inline ?? [];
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
                    for (const childList of item.children ?? []) {
                        if ((childList.items ?? []).length === 0) {
                            continue;
                        }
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
            return {selection};
        }
        list.ordered = ordered;
        for (let index = 0; index < list.items.length; index++) {
            const item = list.items[index];
            item.ordered = ordered;
            item.marker = ordered ? `${index + 1}.` : '-';
            item.markerSpacing = ' ';
        }
        delete list.source;
        reconcileOrderedListConversions(doc, [list], listLeafPaths);
        return {
            selection: mapSelectionAfterListChildMerge(doc, selection, anchorItem, focusItem),
        };
    }
    if (startLeaf.kind !== 'inline') {
        return null;
    }
    const listKind = ordered ? 'ordered-list' : 'bullet-list';
    if (startLeaf.item !== undefined) {
        const simpleSelection = tryExtractSimpleBlockSelection(doc, selection, listKind);
        if (simpleSelection !== null) {
            return simpleSelection;
        }
        return extractListSelectionToBlock(doc, selection, startLeaf, listKind);
    }
    if (selectionIncludesInlineListItem(doc, selection)) {
        const simpleSelection = tryExtractSimpleBlockSelection(doc, selection, listKind);
        if (simpleSelection !== null) {
            return simpleSelection;
        }
        const mixedSelection = extractMixedSelectionStartingInline(doc, selection, listKind);
        if (mixedSelection !== null) {
            return mixedSelection;
        }
        return null;
    }
    const partialSelection = applyPartialParagraphListConversion(doc, selection, ordered);
    if (partialSelection !== null) {
        return partialSelection;
    }
    const blocks = startLeaf.blocks;
    const startIndex = startLeaf.blockIndex;
    const endLeaf = locateLeaf(doc, orderedRange.end.path);
    if (endLeaf === null || endLeaf.blocks !== blocks || endLeaf.item !== undefined
        || endLeaf.kind !== 'inline') {
        return null;
    }
    const endIndex = endLeaf.blockIndex;
    const targetBlocks = blocks.slice(startIndex, endIndex + 1);
    if (!targetBlocks.every((block) => block.type === 'paragraph' || block.type === 'heading'
        || block.type === 'subtext')) {
        return null;
    }
    const list = {
        type: 'list',
        ordered,
        items: targetBlocks.map((block, index) => ({
            type: 'listItem',
            indent: '',
            marker: ordered ? `${index + 1}.` : '-',
            markerSpacing: ' ',
            ordered,
            inline: block.inline ?? [],
            children: [],
        })),
    };
    list.gapBefore = targetBlocks[0].gapBefore ?? '\n\n';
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
        return convertListSelectionToQuote(doc, selection, leaf);
    }
    if (leaf.kind !== 'inline' || (leaf.block.type !== 'paragraph' && leaf.block.type !== 'heading'
        && leaf.block.type !== 'subtext')) {
        return null;
    }
    if (selectionIncludesInlineListItem(doc, selection)) {
        const simpleSelection = tryExtractSimpleBlockSelection(doc, selection, 'blockquote');
        if (simpleSelection !== null) {
            return simpleSelection;
        }
        const mixedSelection = extractMixedSelectionStartingInline(doc, selection, 'blockquote');
        if (mixedSelection !== null) {
            return mixedSelection;
        }
        return null;
    }
    const blocks = leaf.blocks;
    const startIndex = leaf.blockIndex;
    const endLeaf = locateLeaf(doc, orderedRange.end.path);
    if (endLeaf === null || endLeaf.blocks !== blocks || endLeaf.item !== undefined
        || endLeaf.kind !== 'inline') {
        return null;
    }
    const endIndex = endLeaf.blockIndex;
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
    const trailingIndex = ensureTrailingParagraphAfter(doc, startIndex);
    const newPath = [
        ...orderedRange.start.path.slice(0, -1),
        startIndex,
        'children',
        0,
    ];
    return {selection: selectionAtLeaf(newPath, orderedRange.start.offset), trailingIndex};
}

function convertListSelectionToQuote(doc, selection, leaf) {
    return extractListSelectionToBlock(doc, selection, leaf, 'blockquote');
}

function inlineNodesFromPlainText(text) {
    const lines = String(text).split('\n');
    const nodes = [];
    lines.forEach((line, index) => {
        if (index > 0) {
            nodes.push({type: 'break', kind: 'soft', source: '\n'});
        }
        if (line !== '') {
            nodes.push({type: 'text', text: line});
        }
    });
    return nodes;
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
    const {selected} = selectionLeavesInRange(doc, selection);
    const rawParts = [];
    for (const segment of selected) {
        if (segment.startOffset >= segment.endOffset) {
            continue;
        }
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (leaf === null) {
            continue;
        }
        if (leaf.kind === 'code') {
            rawParts.push(String(leaf.node.content ?? '').slice(segment.startOffset, segment.endOffset));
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
        const childBlocks = text.split('\n').map((line, lineIndex) => {
            const paragraph = createEmptyParagraph();
            paragraph.inline = line === '' ? [] : [{type: 'text', text: line}];
            paragraph.gapBefore = lineIndex === 0 ? '' : '\n\n';
            return paragraph;
        });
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
    if (kind === 'ordered-list' || kind === 'bullet-list') {
        const ordered = kind === 'ordered-list';
        const items = (parts.length > 0 ? parts : ['']).map((part, index) => ({
            type: 'listItem',
            indent: '',
            marker: ordered ? `${index + 1}.` : '-',
            markerSpacing: ' ',
            ordered,
            inline: part === '' ? [] : inlineNodesFromPlainText(part),
            children: [],
        }));
        return {type: 'list', ordered, items};
    }
    return {
        type: 'codeBlock',
        singleLine: false,
        fence: '```',
        fenceLength: 3,
        language: '',
        content: text,
        contentLineCount: text === '' ? 0 : text.split('\n').length,
        rawOpening: '```',
        rawClosing: '```',
    };
}

function selectionResultForGeneratedBlock(doc, block, kind) {
    const path = findBlockPathInDocument(doc, block);
    if (path === null) {
        return selectionAtLeaf([0], 0);
    }
    if (kind === 'blockquote') {
        return selectionAtLeaf([...path, 'children', 0], 0);
    }
    if (kind === 'ordered-list' || kind === 'bullet-list') {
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
        const lines = String(leaf.node.content ?? '').split('\n');
        const paragraphs = lines.map((line) => {
            const paragraph = createEmptyParagraph();
            paragraph.inline = line === '' ? [] : [{type: 'text', text: line}];
            return paragraph;
        });
        leaf.blocks.splice(leaf.blockIndex, 1, ...paragraphs);
        return {
            selection: selectionAtLeaf(
                [...orderedRange.start.path.slice(0, -1), leaf.blockIndex],
                0,
            ),
        };
    }
    if (leaf.item !== undefined) {
        return convertListSelectionToCodeBlock(doc, selection, leaf);
    }
    if (leaf.kind !== 'inline') {
        return null;
    }
    if (selectionIncludesInlineListItem(doc, selection)) {
        const simpleSelection = tryExtractSimpleBlockSelection(doc, selection, 'code-block');
        if (simpleSelection !== null) {
            return simpleSelection;
        }
        const mixedSelection = extractMixedSelectionStartingInline(doc, selection, 'code-block');
        if (mixedSelection !== null) {
            return mixedSelection;
        }
        return null;
    }
    const blocks = leaf.blocks;
    const startIndex = leaf.blockIndex;
    const endLeaf = locateLeaf(doc, orderedRange.end.path);
    if (endLeaf === null || endLeaf.blocks !== blocks || endLeaf.item !== undefined
        || endLeaf.kind !== 'inline') {
        return null;
    }
    const endIndex = endLeaf.blockIndex;
    const targets = blocks.slice(startIndex, endIndex + 1);
    if (!targets.every((block) => block.type === 'paragraph' || block.type === 'heading'
        || block.type === 'subtext')) {
        return null;
    }
    const content = targets
        .map((block) => inlineVisibleText(block.inline ?? []))
        .join('\n');
    const codeBlock = {
        type: 'codeBlock',
        singleLine: false,
        fence: '```',
        fenceLength: 3,
        language: '',
        content,
        contentLineCount: content === '' ? 0 : content.split('\n').length,
        rawOpening: '```',
        rawClosing: '```',
        gapBefore: blocks[startIndex].gapBefore ?? '\n\n',
    };
    deleteSourcesAlongPath(doc, orderedRange.start.path);
    blocks.splice(startIndex, endIndex - startIndex + 1, codeBlock);
    const trailing = ensureTrailingParagraphAfter(doc, startIndex, blocks);
    return {
        selection: selectionAtLeaf(
            [...orderedRange.start.path.slice(0, -1), startIndex],
            content.length,
        ),
        trailingIndex: trailing,
    };
}

function convertListSelectionToCodeBlock(doc, selection, leaf) {
    return extractListSelectionToBlock(doc, selection, leaf, 'code-block');
}

function pruneEmptyChildLists(list) {
    let changed = false;
    for (const item of list.items ?? []) {
        const previousChildren = item.children ?? [];
        const remaining = [];
        for (const child of previousChildren) {
            const childChanged = pruneEmptyChildLists(child);
            if (childChanged || (child.items ?? []).length === 0) {
                changed = true;
                delete child.source;
            }
            if ((child.items ?? []).length > 0) {
                remaining.push(child);
            } else {
                changed = true;
            }
        }
        if (remaining.length !== previousChildren.length) {
            item.children = remaining;
            changed = true;
        }
    }
    if (changed) {
        delete list.source;
    }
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

function pruneEmptyListsThroughout(documentModel) {
    pruneEmptyListBlocks(documentModel.blocks ?? []);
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

function pathStartsWithPrefix(path, prefix) {
    if (!Array.isArray(path) || path.length < prefix.length) {
        return false;
    }
    for (let index = 0; index < prefix.length; index++) {
        if (path[index] !== prefix[index]) {
            return false;
        }
    }
    return true;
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
    const children = [];
    for (let index = 0; index < childListIndex; index++) {
        const earlierList = childLists[index];
        if ((earlierList?.items ?? []).length > 0) {
            children.push(earlierList);
        }
    }
    if (prefixItems.length > 0) {
        children.push(extractedListBlock(childList, prefixItems));
    }
    const inline = entry.item.inline ?? [];
    if (inlineVisibleLength(inline) === 0 && children.length === 0) {
        return null;
    }
    return extractedListItemPiece(entry.item, inline, children);
}

function buildListSelectionSuffixBlocks(chain, level, endOffset) {
    const entry = chain[level];
    if (level === chain.length - 1) {
        const inline = entry.item.inline ?? [];
        const inlineLength = inlineVisibleLength(inline);
        if (endOffset < inlineLength) {
            const afterInline = trimInlineWhitespaceEdges(
                sliceInline(inline, endOffset, inlineLength).selected,
            );
            if (inlineVisibleLength(afterInline) > 0) {
                return [extractedListBlock(entry.list, [
                    extractedListItemPiece(
                        entry.item,
                        afterInline,
                        entry.item.children ?? [],
                    ),
                ])];
            }
        }
        const blocks = [];
        for (const childList of entry.item.children ?? []) {
            if ((childList.items ?? []).length > 0) {
                blocks.push(childList);
            }
        }
        return blocks;
    }
    const blocks = buildListSelectionSuffixBlocks(chain, level + 1, endOffset);
    const childEntry = chain[level + 1];
    const childList = childEntry.list;
    const laterSiblings = childList.items.slice(childEntry.itemIndex + 1);
    if (laterSiblings.length > 0) {
        blocks.push(extractedListBlock(childList, laterSiblings));
    }
    const childLists = entry.item.children ?? [];
    const childListIndex = entry.childListIndex;
    for (let index = childListIndex + 1; index < childLists.length; index++) {
        const laterList = childLists[index];
        if ((laterList?.items ?? []).length > 0) {
            blocks.push(laterList);
        }
    }
    return blocks;
}

function buildNestedListSelectionSuffix(chain, endOffset) {
    const deepest = chain[chain.length - 1];
    const inline = deepest.item.inline ?? [];
    const inlineLength = inlineVisibleLength(inline);
    const deepestListItems = [];
    if (endOffset < inlineLength) {
        const afterInline = trimInlineWhitespaceEdges(
            sliceInline(inline, endOffset, inlineLength).selected,
        );
        if (inlineVisibleLength(afterInline) > 0) {
            deepestListItems.push(extractedListItemPiece(
                deepest.item,
                afterInline,
                deepest.item.children ?? [],
            ));
        }
    }
    deepestListItems.push(...deepest.list.items.slice(deepest.itemIndex + 1));
    let afterChildBlocks = [];
    if (deepestListItems.length > 0) {
        afterChildBlocks.push(extractedListBlock(deepest.list, deepestListItems));
    } else {
        for (const childList of deepest.item.children ?? []) {
            if ((childList.items ?? []).length > 0) {
                afterChildBlocks.push(childList);
            }
        }
    }
    let residualRootItem = null;
    for (let level = chain.length - 2; level >= 0; level--) {
        const entry = chain[level];
        const parentItem = entry.item;
        const childLists = parentItem.children ?? [];
        const childListIndex = entry.childListIndex;
        const laterChildLists = typeof childListIndex === 'number' && childListIndex >= 0
            ? childLists.slice(childListIndex + 1).filter(
                (childList) => (childList.items ?? []).length > 0,
            )
            : [];
        const residualChildren = [...afterChildBlocks, ...laterChildLists];
        if (level === 0) {
            residualRootItem = residualChildren.length > 0
                ? extractedListItemPiece(parentItem, [], residualChildren)
                : null;
            break;
        }
        const parentList = entry.list;
        const parentIndex = parentList.items.indexOf(parentItem);
        const laterSiblings = parentIndex === -1
            ? []
            : parentList.items.slice(parentIndex + 1);
        const residualItem = residualChildren.length > 0
            ? extractedListItemPiece(parentItem, [], residualChildren)
            : null;
        const afterListItems = [];
        if (residualItem !== null) {
            afterListItems.push(residualItem);
        }
        afterListItems.push(...laterSiblings);
        afterChildBlocks = afterListItems.length > 0
            ? [extractedListBlock(parentList, afterListItems)]
            : [];
    }
    return {residualRootItem};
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
    return (leaf.item.children ?? []).every((child) => (child.items ?? []).length === 0);
}

function selectionOnlyListItems(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    if (anchorsEqual(ordered.start, ordered.end)) {
        const leaf = locateLeaf(doc, ordered.start.path);
        return leaf?.item !== undefined && leaf.kind === 'inline';
    }
    const {selected} = selectionLeavesInRange(doc, selection);
    const active = selected.filter((segment) => segment.startOffset < segment.endOffset);
    const considered = active.length > 0 ? active : selected;
    if (considered.length === 0) {
        return false;
    }
    return considered.every((segment) => {
        const leaf = locateLeaf(doc, segment.leaf.path);
        return leaf?.item !== undefined && leaf.kind === 'inline';
    });
}

function selectionIncludesInlineListItem(doc, selection) {
    const ordered = orderedSelection(doc, selection);
    if (anchorsEqual(ordered.start, ordered.end)) {
        const leaf = locateLeaf(doc, ordered.start.path);
        return leaf?.item !== undefined;
    }
    const {selected} = selectionLeavesInRange(doc, selection);
    for (const segment of selected) {
        if (segment.startOffset >= segment.endOffset) {
            continue;
        }
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (leaf?.item !== undefined && leaf.kind === 'inline') {
            return true;
        }
    }
    return false;
}

function blockquoteAncestorsForPath(doc, path) {
    const quotes = [];
    if (!Array.isArray(path) || path.length === 0) {
        return quotes;
    }
    let blocks = doc.blocks;
    let block = blocks[path[0]];
    if (block === undefined) {
        return quotes;
    }
    if (block.type === 'blockquote') {
        quotes.push(block);
    }
    let item = null;
    let pos = 1;
    while (pos < path.length) {
        const key = path[pos];
        if (key === 'children') {
            blocks = block.contentDoc?.blocks ?? [];
            block = blocks[path[pos + 1]];
            if (block === undefined) {
                break;
            }
            if (block.type === 'blockquote') {
                quotes.push(block);
            }
            pos += 2;
        } else if (key === 'items') {
            item = block?.items?.[path[pos + 1]];
            if (item === undefined) {
                break;
            }
            pos += 2;
        } else if (key === 'lists') {
            blocks = item?.children ?? [];
            block = blocks[path[pos + 1]];
            if (block === undefined) {
                break;
            }
            if (block.type === 'blockquote') {
                quotes.push(block);
            }
            pos += 2;
        } else {
            break;
        }
    }
    return quotes;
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

function tryExtractSimpleBlockSelection(doc, selection, kind) {
    const ordered = orderedSelection(doc, selection);
    if (anchorsEqual(ordered.start, ordered.end)) {
        return null;
    }
    const {selected} = selectionLeavesInRange(doc, selection);
    const segments = selected.filter(
        (segment) => segment.startOffset < segment.endOffset,
    );
    if (segments.length === 0) {
        return null;
    }
    const records = [];
    let hasListItem = false;
    for (const segment of segments) {
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (leaf === null || leaf.kind !== 'inline') {
            return null;
        }
        if (leaf.item !== undefined) {
            if (!isSimpleTopLevelListItemLeaf(leaf)) {
                return null;
            }
            hasListItem = true;
        }
        const slice = sliceInline(
            leaf.node.inline ?? [],
            segment.startOffset,
            segment.endOffset,
        );
        const before = trimInlineWhitespaceEdges(slice.before);
        const after = trimInlineWhitespaceEdges(slice.after);
        records.push({
            leaf,
            segment,
            before,
            after,
            selectedRaw: inlineVisibleText(slice.selected),
            itemIndex: leaf.itemIndex,
        });
    }
    if (!hasListItem) {
        return null;
    }
    const multi = records.length > 1;
    for (const record of records) {
        record.selectedText = multi
            ? trimVisibleTextEdges(record.selectedRaw)
            : record.selectedRaw;
    }
    const first = records[0];
    const last = records[records.length - 1];
    const containerOf = (record) => {
        if (record.leaf.item !== undefined) {
            return {
                type: 'list',
                blocks: record.leaf.blocks,
                block: record.leaf.list,
                path: record.leaf.path.slice(0, record.leaf.path.indexOf('items')),
            };
        }
        return {
            type: 'block',
            blocks: record.leaf.blocks,
            block: record.leaf.block,
            path: [...record.leaf.path],
        };
    };
    for (const record of records) {
        record.container = containerOf(record);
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
            beforeNodes.push({
                type: 'list',
                ordered: list.ordered,
                items: beforeItems,
                gapBefore: originalGap,
            });
        }
    } else if (inlineVisibleLength(first.before) > 0) {
        const paragraph = createEmptyParagraph();
        paragraph.inline = first.before;
        paragraph.gapBefore = originalGap;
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
            afterNodes.push({
                type: 'list',
                ordered: list.ordered,
                items: afterItems,
                gapBefore: '\n\n',
            });
        }
    } else if (inlineVisibleLength(last.after) > 0) {
        const paragraph = createEmptyParagraph();
        paragraph.inline = last.after;
        paragraph.gapBefore = '\n\n';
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
    if (kind !== 'ordered-list' && kind !== 'bullet-list' && afterNodes.length === 0) {
        const following = anchor.blocks.slice(anchorIndex + 1)
            .filter((block) => !(block?.type === 'list' && (block.items ?? []).length === 0));
        if (following.length === 0) {
            const trailing = createEmptyParagraph();
            trailing.gapBefore = '\n\n';
            finalNodes.push(trailing);
        }
    }
    anchor.blocks.splice(anchorIndex, 1, ...finalNodes);
    pruneEmptyListsThroughout(doc);
    return {
        selection: selectionResultForGeneratedBlock(doc, generated, kind),
    };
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
            const paragraph = createEmptyParagraph();
            paragraph.inline = before;
            paragraph.gapBefore = originalGap;
            replacement.push(paragraph);
        }
        if (hasAfter) {
            const paragraph = createEmptyParagraph();
            paragraph.inline = after;
            paragraph.gapBefore = replacement.length > 0 ? '\n\n' : originalGap;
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
    const ordered = orderedSelection(doc, selection);
    if (anchorsEqual(ordered.start, ordered.end)) {
        return null;
    }
    const {selected} = selectionLeavesInRange(doc, selection);
    const segments = selected.filter(
        (segment) => segment.startOffset < segment.endOffset,
    );
    if (segments.length === 0) {
        return null;
    }
    const records = [];
    for (const segment of segments) {
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (leaf === null || leaf.kind !== 'inline') {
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
        });
    }
    if (records.length === 0
        || records[0].leaf.item !== undefined
        || !records.some((record) => record.leaf.item !== undefined)) {
        return null;
    }
    const multi = records.length > 1;
    for (const record of records) {
        record.selectedText = multi
            ? trimVisibleTextEdges(record.selectedRaw)
            : record.selectedRaw;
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
        const paragraph = createEmptyParagraph();
        paragraph.inline = first.before;
        paragraph.gapBefore = originalGap;
        finalNodes.push(paragraph);
    }
    generated.gapBefore = finalNodes.length > 0 ? '\n\n' : originalGap;
    finalNodes.push(generated);
    let hasAfterParagraph = false;
    if (inlineVisibleLength(first.after) > 0) {
        const paragraph = createEmptyParagraph();
        paragraph.inline = first.after;
        paragraph.gapBefore = '\n\n';
        finalNodes.push(paragraph);
        hasAfterParagraph = true;
    }
    blocks.splice(firstIndex, 1, ...finalNodes);
    pruneEmptyListsThroughout(doc);
    if (kind !== 'ordered-list' && kind !== 'bullet-list' && !hasAfterParagraph) {
        const generatedIndex = blocks.indexOf(generated);
        const followingBlocks = blocks.slice(generatedIndex + 1)
            .filter((block) => !(block?.type === 'list' && (block.items ?? []).length === 0));
        if (followingBlocks.length === 0) {
            const trailing = createEmptyParagraph();
            trailing.gapBefore = '\n\n';
            blocks.splice(generatedIndex + 1, 0, trailing);
        }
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
    if (leaf === null || leaf.kind !== 'inline' || leaf.item !== undefined) {
        return null;
    }
    const inline = leaf.block.inline ?? [];
    const slice = sliceInline(inline, orderedRange.start.offset, orderedRange.end.offset);
    const before = trimInlineWhitespaceEdges(slice.before);
    const after = trimInlineWhitespaceEdges(slice.after);
    if (inlineVisibleLength(before) === 0 && inlineVisibleLength(after) === 0) {
        return null;
    }
    const selected = cloneInlineNodesDeep(slice.selected);
    const list = {
        type: 'list',
        ordered,
        items: [{
            type: 'listItem',
            indent: '',
            marker: ordered ? '1.' : '-',
            markerSpacing: ' ',
            ordered,
            inline: selected,
            children: [],
        }],
    };
    const replacement = [];
    const originalGap = leaf.block.gapBefore ?? '\n\n';
    if (inlineVisibleLength(before) > 0) {
        const paragraph = createEmptyParagraph();
        paragraph.inline = before;
        paragraph.gapBefore = originalGap;
        replacement.push(paragraph);
    }
    list.gapBefore = replacement.length > 0 ? '\n\n' : originalGap;
    replacement.push(list);
    if (inlineVisibleLength(after) > 0) {
        const paragraph = createEmptyParagraph();
        paragraph.inline = after;
        paragraph.gapBefore = '\n\n';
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

function extractContainedListSelectionToBlock(
    doc,
    container,
    rootList,
    startChain,
    endChain,
    startOffset,
    endOffset,
    kind,
    text,
    parts = null,
) {
    const startRootIndex = startChain[0].itemIndex;
    const endRootIndex = endChain[0].itemIndex;
    const prefixItem = buildListSelectionPrefix(startChain, 0, startOffset);
    let promotedLists = [];
    let residualEndRootItem = null;
    if (endChain.length > 1) {
        const suffix = buildNestedListSelectionSuffix(endChain, endOffset);
        residualEndRootItem = suffix.residualRootItem;
    } else {
        promotedLists = buildListSelectionSuffixBlocks(endChain, 0, endOffset);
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
    const topGap = rootList.gapBefore ?? '\n\n';
    const generatedParts = parts ?? text.split('\n');
    const newBlock = createGeneratedSelectionBlock(kind, generatedParts);

    const replacement = [];
    if (beforeItems.length > 0) {
        replacement.push({
            type: 'list',
            ordered: rootList.ordered,
            items: beforeItems,
            gapBefore: topGap,
        });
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
        replacement.push({
            type: 'list',
            ordered: rootList.ordered,
            items: afterItems,
            gapBefore: '\n\n',
        });
    }
    const topIndex = container.relativePath[0];
    container.blocks.splice(topIndex, 1, ...replacement);
    pruneEmptyListsThroughout(doc);
    const newBlockIndex = container.blocks.indexOf(newBlock);
    let trailingIndex = null;
    if (kind !== 'ordered-list' && kind !== 'bullet-list'
        && !hasAfter && newBlockIndex === container.blocks.length - 1) {
        trailingIndex = ensureTrailingParagraphAfter(doc, newBlockIndex, container.blocks);
    }
    return {
        selection: selectionResultForGeneratedBlock(doc, newBlock, kind),
        trailingIndex,
    };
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
    const topGap = rootList.gapBefore ?? '\n\n';
    const selectedParts = collapsed
        ? [inlineVisibleText(leaf.item.inline ?? [])]
        : extractSelectedInlineParts(doc, selection);
    const text = selectedParts.join('\n');

    if (!collapsed && pathStartsWithPrefix(ordered.end.path, container.prefix)) {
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
                return extractContainedListSelectionToBlock(
                    doc,
                    container,
                    rootList,
                    startChain,
                    endChain,
                    ordered.start.offset,
                    ordered.end.offset,
                    kind,
                    text,
                    selectedParts,
                );
            }
        }
    }

    const itemsToRemove = [];
    let removedNestedChain = null;
    const partialRootSegments = new Map();
    const partialNestedSegments = [];
    const nonListSegments = [];
    if (collapsed) {
        const chain = listItemChainForPath(container, leaf.path);
        itemsToRemove.push({list: leaf.list, item: leaf.item, chain});
        if (Array.isArray(chain) && chain.length > 1
            && chain[0].itemIndex === splitItemIndex) {
            removedNestedChain = {chain};
        }
        deleteSourcesAlongPath(doc, leaf.path);
    } else {
        const {selected} = selectionLeavesInRange(doc, selection);
        for (const segment of selected) {
            if (segment.startOffset >= segment.endOffset) {
                continue;
            }
            const segmentLeaf = locateLeaf(doc, segment.leaf.path);
            if (segmentLeaf === null) {
                continue;
            }
            if (segmentLeaf.item === undefined) {
                nonListSegments.push({segmentLeaf, segment});
                continue;
            }
            deleteSourcesAlongPath(doc, segment.leaf.path);
            if (segment.startOffset === 0
                && segment.endOffset === inlineVisibleLength(segmentLeaf.item.inline ?? [])) {
                const chain = listItemChainForPath(container, segmentLeaf.path);
                itemsToRemove.push({list: segmentLeaf.list, item: segmentLeaf.item, chain});
                if (Array.isArray(chain) && chain.length > 1
                    && chain[0].itemIndex === splitItemIndex) {
                    removedNestedChain = {chain};
                }
            } else if (rootList.items.includes(segmentLeaf.item)) {
                const slice = sliceInline(
                    segmentLeaf.item.inline ?? [],
                    segment.startOffset,
                    segment.endOffset,
                );
                partialRootSegments.set(segmentLeaf.item, {
                    segmentLeaf,
                    segment,
                    sliceBefore: slice.before,
                    sliceAfter: slice.after,
                });
            } else {
                const slice = sliceInline(
                    segmentLeaf.item.inline ?? [],
                    segment.startOffset,
                    segment.endOffset,
                );
                partialNestedSegments.push({
                    segmentLeaf,
                    segment,
                    sliceBefore: slice.before,
                    sliceAfter: slice.after,
                    chain: listItemChainForPath(container, segmentLeaf.path),
                });
            }
        }
    }
    for (let index = nonListSegments.length - 1; index >= 0; index--) {
        const {segmentLeaf, segment} = nonListSegments[index];
        if (segmentLeaf.kind === 'code') {
            const content = String(segmentLeaf.node.content ?? '');
            if (segment.startOffset === 0 && segment.endOffset === content.length) {
                removeBlockByPath(doc, segmentLeaf.path);
            } else {
                deleteSourcesAlongPath(doc, segmentLeaf.path);
                const remaining = content.slice(0, segment.startOffset)
                    + content.slice(segment.endOffset);
                segmentLeaf.node.content = remaining;
                segmentLeaf.node.contentLineCount = remaining === ''
                    ? 0
                    : remaining.split('\n').length;
                delete segmentLeaf.node.source;
            }
            continue;
        }
        const inline = segmentLeaf.node.inline ?? [];
        if (segment.startOffset === 0
            && segment.endOffset === inlineVisibleLength(inline)) {
            removeBlockByPath(doc, segmentLeaf.path);
            continue;
        }
        deleteSourcesAlongPath(doc, segmentLeaf.path);
        const slice = sliceInline(inline, segment.startOffset, segment.endOffset);
        const before = trimInlineWhitespaceEdges(slice.before);
        const after = trimInlineWhitespaceEdges(slice.after);
        segmentLeaf.node.inline = mergeAdjacentInline([...before, ...after]);
        delete segmentLeaf.node.source;
    }
    const nestedCandidate = partialRootSegments.size === 0
        ? (partialNestedSegments[partialNestedSegments.length - 1] ?? null)
        : null;
    const structuralNestedSegment = nestedCandidate !== null
        && Array.isArray(nestedCandidate.chain)
        && nestedCandidate.chain.length > 1
        && nestedCandidate.chain[0].itemIndex === splitItemIndex
        ? nestedCandidate
        : null;
    for (const partial of partialNestedSegments) {
        if (partial === structuralNestedSegment) {
            continue;
        }
        const inline = partial.segmentLeaf.item.inline ?? [];
        const slice = sliceInline(inline, partial.segment.startOffset, partial.segment.endOffset);
        const before = trimInlineWhitespaceEdges(slice.before);
        const after = trimInlineWhitespaceEdges(slice.after);
        partial.segmentLeaf.item.inline = mergeAdjacentInline([...before, ...after]);
        delete partial.segmentLeaf.item.source;
    }
    for (const partial of partialRootSegments.values()) {
        const inlineLength = inlineVisibleLength(partial.segmentLeaf.item.inline ?? []);
        const beforeInline = partial.segment.startOffset > 0
            ? trimInlineWhitespaceEdges(partial.sliceBefore)
            : [];
        const afterInline = partial.segment.endOffset < inlineLength
            ? trimInlineWhitespaceEdges(partial.sliceAfter)
            : [];
        partial.beforeItem = inlineVisibleLength(beforeInline) > 0
            ? extractedListItemPiece(
                partial.segmentLeaf.item,
                beforeInline,
                [],
            )
            : null;
        partial.afterItem = inlineVisibleLength(afterInline) > 0
            ? extractedListItemPiece(
                partial.segmentLeaf.item,
                afterInline,
                partial.segmentLeaf.item.children ?? [],
            )
            : null;
    }
    for (const {list, item} of itemsToRemove) {
        const index = list.items.indexOf(item);
        if (index !== -1) {
            list.items.splice(index, 1);
        }
    }
    const promotedLists = [];
    for (const {item} of itemsToRemove) {
        const remainingChildren = (item.children ?? []).filter((child) => (
            (child.items ?? []).length > 0
        ));
        if (remainingChildren.length > 0) {
            delete item.source;
            item.children = [];
            for (const child of remainingChildren) {
                delete child.source;
                promotedLists.push(child);
            }
        }
    }
    let structuralAfterRootItem = null;
    if (structuralNestedSegment !== null) {
        const chain = structuralNestedSegment.chain;
        const deepest = chain[chain.length - 1];
        const item = deepest.item;
        const list = deepest.list;
        const inlineLength = inlineVisibleLength(item.inline ?? []);
        const beforeInline = structuralNestedSegment.segment.startOffset > 0
            ? trimInlineWhitespaceEdges(structuralNestedSegment.sliceBefore)
            : [];
        const afterInline = structuralNestedSegment.segment.endOffset < inlineLength
            ? trimInlineWhitespaceEdges(structuralNestedSegment.sliceAfter)
            : [];
        const beforeItem = inlineVisibleLength(beforeInline) > 0
            ? extractedListItemPiece(item, beforeInline, [])
            : null;
        const afterItem = inlineVisibleLength(afterInline) > 0
            ? extractedListItemPiece(item, afterInline, item.children ?? [])
            : null;
        let afterChildBlocks = [];
        const itemIndex = list.items.indexOf(item);
        if (itemIndex !== -1) {
            const beforeItems = list.items.slice(0, itemIndex);
            if (beforeItem !== null) {
                beforeItems.push(beforeItem);
            }
            const afterDeepestItems = [];
            if (afterItem !== null) {
                afterDeepestItems.push(afterItem);
            } else {
                const remainingChildren = (item.children ?? []).filter(
                    (child) => (child.items ?? []).length > 0,
                );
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
        for (let level = chain.length - 2; level >= 0; level--) {
            const entry = chain[level];
            const parentItem = entry.item;
            const parentList = entry.list;
            const parentIndex = parentList.items.indexOf(parentItem);
            const childLists = parentItem.children ?? [];
            const childListIndex = entry.childListIndex;
            const laterChildLists = typeof childListIndex === 'number' && childListIndex >= 0
                ? childLists.slice(childListIndex + 1).filter(
                    (childList) => (childList.items ?? []).length > 0,
                )
                : [];
            if (typeof childListIndex === 'number' && childListIndex >= 0) {
                parentItem.children = childLists.slice(0, childListIndex + 1);
            }
            const residualChildren = [...afterChildBlocks, ...laterChildLists];
            const residualItem = residualChildren.length > 0
                ? extractedListItemPiece(parentItem, [], residualChildren)
                : null;
            if (level === 0) {
                structuralAfterRootItem = residualItem;
                break;
            }
            let laterSiblings = [];
            if (parentIndex !== -1) {
                laterSiblings = parentList.items.slice(parentIndex + 1);
                if (laterSiblings.length > 0) {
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
    }
    if (structuralNestedSegment === null
        && partialRootSegments.size === 0
        && removedNestedChain !== null) {
        const chain = removedNestedChain.chain;
        const tailBlocks = [];
        for (let level = chain.length - 1; level >= 0; level--) {
            const entry = chain[level];
            if (level === chain.length - 1) {
                const tailItems = (entry.itemsSnapshot ?? [])
                    .slice(entry.itemIndex + 1)
                    .filter((candidate) => (
                        candidate !== entry.item
                        && entry.list.items.includes(candidate)
                    ));
                if (tailItems.length > 0) {
                    entry.list.items = entry.list.items.filter((candidate) => (
                        !tailItems.includes(candidate)
                    ));
                    tailBlocks.push(extractedListBlock(entry.list, tailItems));
                }
            }
            if (level > 0) {
                const parentEntry = chain[level - 1];
                const parentItem = parentEntry.item;
                const childLists = parentItem.children ?? [];
                const childListIndex = parentEntry.childListIndex;
                if (typeof childListIndex === 'number' && childListIndex >= 0) {
                    const laterChildLists = childLists.slice(childListIndex + 1);
                    for (const childList of laterChildLists) {
                        if ((childList.items ?? []).length > 0) {
                            delete childList.source;
                            tailBlocks.push(childList);
                        }
                    }
                    if (laterChildLists.length > 0) {
                        parentItem.children = childLists.slice(0, childListIndex + 1);
                    }
                }
                if (level > 1) {
                    const parentList = parentEntry.list;
                    const laterSiblings = (parentEntry.itemsSnapshot ?? [])
                        .slice(parentEntry.itemIndex + 1)
                        .filter((candidate) => parentList.items.includes(candidate));
                    if (laterSiblings.length > 0) {
                        parentList.items = parentList.items.filter((candidate) => (
                            !laterSiblings.includes(candidate)
                        ));
                        tailBlocks.push(extractedListBlock(parentList, laterSiblings));
                    }
                }
            }
        }
        promotedLists.push(...tailBlocks);
    }
    for (const partial of partialRootSegments.values()) {
        if (partial.afterItem !== null) {
            continue;
        }
        const remainingChildren = (partial.segmentLeaf.item.children ?? []).filter((child) => (
            (child.items ?? []).length > 0
        ));
        if (remainingChildren.length > 0) {
            partial.segmentLeaf.item.children = [];
            for (const child of remainingChildren) {
                delete child.source;
                promotedLists.push(child);
            }
        }
    }

    const newBlock = createGeneratedSelectionBlock(kind, selectedParts);

    const beforeItems = [];
    const afterItems = [];
    if (structuralAfterRootItem !== null) {
        afterItems.push(structuralAfterRootItem);
    }
    for (const item of rootList.items) {
        const index = originalIndex.get(item);
        if (index === undefined) {
            beforeItems.push(item);
        } else if (partialRootSegments.has(item)) {
            const partial = partialRootSegments.get(item);
            if (partial.beforeItem !== null && index <= splitItemIndex) {
                beforeItems.push(partial.beforeItem);
            }
            if (partial.afterItem !== null) {
                afterItems.push(partial.afterItem);
            }
        } else if (index <= splitItemIndex) {
            beforeItems.push(item);
        } else {
            afterItems.push(item);
        }
    }
    const replacement = [];
    if (beforeItems.length > 0) {
        replacement.push({
            type: 'list',
            ordered: rootList.ordered,
            items: beforeItems,
            gapBefore: topGap,
        });
    }
    newBlock.gapBefore = replacement.length === 0 ? topGap : '\n\n';
    replacement.push(newBlock);
    for (const promoted of promotedLists) {
        promoted.gapBefore = '\n\n';
        delete promoted.source;
        replacement.push(promoted);
    }
    const hasAfter = afterItems.length > 0;
    if (hasAfter) {
        replacement.push({
            type: 'list',
            ordered: rootList.ordered,
            items: afterItems,
            gapBefore: '\n\n',
        });
    }
    container.blocks.splice(topIndex, 1, ...replacement);
    pruneEmptyListsThroughout(doc);
    const newBlockIndex = container.blocks.indexOf(newBlock);
    let trailingIndex = null;
    if (kind !== 'ordered-list' && kind !== 'bullet-list'
        && !hasAfter && newBlockIndex === container.blocks.length - 1) {
        trailingIndex = ensureTrailingParagraphAfter(doc, newBlockIndex, container.blocks);
    }
    return {
        selection: selectionResultForGeneratedBlock(doc, newBlock, kind),
        trailingIndex,
    };
}

function applyHorizontalRuleCommand(state) {
    const nextDoc = cloneDocument(state.document);
    const selection = normalizeSelection(nextDoc, state.selection);
    const ordered = orderedSelection(nextDoc, selection);
    const startLeaf = locateLeaf(nextDoc, ordered.start.path);
    const endLeaf = locateLeaf(nextDoc, ordered.end.path);
    const isInlineBlock = (leaf) => leaf !== null && leaf.item === undefined
        && leaf.kind === 'inline'
        && (leaf.block.type === 'paragraph' || leaf.block.type === 'heading'
            || leaf.block.type === 'subtext');
    if (!isInlineBlock(startLeaf) || !isInlineBlock(endLeaf)
        || startLeaf.blocks !== endLeaf.blocks) {
        return state;
    }
    const blocks = startLeaf.blocks;
    const startIndex = startLeaf.blockIndex;
    const endIndex = endLeaf.blockIndex;
    if (startIndex > endIndex) {
        return state;
    }
    const targets = blocks.slice(startIndex, endIndex + 1);
    if (!targets.every((block) => block.type === 'paragraph' || block.type === 'heading'
        || block.type === 'subtext')) {
        return state;
    }
    let before;
    let after;
    if (startIndex === endIndex) {
        const inline = startLeaf.block.inline ?? [];
        const slice = sliceInline(inline, ordered.start.offset, ordered.end.offset);
        before = trimBlockBoundaryBreaks(slice.before);
        after = trimBlockBoundaryBreaks(slice.after);
    } else {
        const startInline = startLeaf.block.inline ?? [];
        const startSlice = sliceInline(
            startInline,
            ordered.start.offset,
            inlineVisibleLength(startInline),
        );
        const endInline = endLeaf.block.inline ?? [];
        const endSlice = sliceInline(endInline, 0, ordered.end.offset);
        before = trimBlockBoundaryBreaks(startSlice.before);
        after = trimBlockBoundaryBreaks(endSlice.after);
    }
    before = dirtyInlineEnd(before);
    after = dirtyInlineStart(after);
    const originalGap = startLeaf.block.gapBefore;
    const replacement = [];
    if (inlineVisibleLength(before) > 0) {
        const beforeParagraph = createEmptyParagraph();
        beforeParagraph.inline = before;
        beforeParagraph.gapBefore = originalGap ?? '\n\n';
        replacement.push(beforeParagraph);
    }
    const hr = {
        type: 'hr',
        gapBefore: replacement.length === 0 ? (originalGap ?? '\n\n') : '\n\n',
    };
    replacement.push(hr);
    if (inlineVisibleLength(after) > 0) {
        const afterParagraph = createEmptyParagraph();
        afterParagraph.inline = after;
        afterParagraph.gapBefore = '\n\n';
        replacement.push(afterParagraph);
    } else {
        const trailing = createEmptyParagraph();
        trailing.gapBefore = '\n\n';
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
    ), {
        suppressedInline: [],
        pendingInline: [],
        pendingBlockEscape: null,
    });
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
    if (leaf === null || leaf.kind !== 'inline') {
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
        let position = base;
        for (const node of nodes ?? []) {
            const length = inlineVisibleLength([node]);
            const nodeStart = position;
            const nodeEnd = nodeStart + length;
            position = nodeEnd;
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
        return {
            ...state,
            suppressedInline: [],
            pendingInline: [],
            literalInlineRun: null,
            pendingBlockEscape: null,
            pendingBreak: null,
        };
    }
    const activeInlineWrappers = Object.keys(INLINE_COMMAND_TYPES)
        .filter((command) => selectionHasInlineFormat(state.document, state.selection, command));
    const linkActive = selectionHasLinkAtSelection(state.document, state.selection);
    if (activeInlineWrappers.length > 0 || linkActive) {
        return {
            ...state,
            suppressedInline: [
                ...activeInlineWrappers,
                ...(linkActive ? ['link'] : []),
            ],
            pendingInline: [],
            literalInlineRun: null,
            pendingBlockEscape: null,
            pendingBreak: null,
        };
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
        return {
            ...state,
            suppressedInline: [],
            pendingInline: [],
            literalInlineRun: null,
            pendingBlockEscape: {selection: cloneSelection(state.selection)},
            pendingBreak: null,
        };
    }
    if ((state.suppressedInline ?? []).length > 0 || (state.pendingInline ?? []).length > 0
        || state.pendingBlockEscape !== null || state.pendingBreak !== null) {
        return {
            ...state,
            suppressedInline: [],
            pendingInline: [],
            literalInlineRun: null,
            pendingBlockEscape: null,
            pendingBreak: null,
        };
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
    if (previousPath.length < 2 || currentPath.length < 2
        || previousPath[previousPath.length - 2] !== 'items'
        || currentPath[currentPath.length - 2] !== 'items'
        || previousPath.length !== currentPath.length) {
        return false;
    }
    return sameLeafPath(previousPath.slice(0, -1), currentPath.slice(0, -1));
}

export function selectionToPlainText(doc, selection) {
    const {selected} = selectionLeavesInRange(doc, selection);
    const parts = [];
    let previousLeaf = null;
    for (const segment of selected) {
        if (segment.startOffset >= segment.endOffset) {
            continue;
        }
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (leaf === null) {
            continue;
        }
        let text;
        if (leaf.kind === 'code') {
            text = String(leaf.node.content ?? '').slice(segment.startOffset, segment.endOffset);
        } else {
            text = inlineVisibleText(leaf.node.inline ?? [])
                .slice(segment.startOffset, segment.endOffset);
        }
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
    const leaves = collectLeavesForSelection(doc);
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
    if (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext') {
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
    const paragraph = createEmptyParagraph();
    paragraph.inline = candidateNodes;
    let part = serializeDocument({
        type: 'document',
        blocks: [paragraph],
        prefix: '',
        suffix: '',
    });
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
    let longestRun = 0;
    for (const match of text.matchAll(/`+/g)) {
        longestRun = Math.max(longestRun, match[0].length);
    }
    const fenceLength = Math.max(3, longestRun + 1);
    const block = {
        type: 'codeBlock',
        singleLine: false,
        fence: '`'.repeat(fenceLength),
        fenceLength,
        language: '',
        content: text,
        contentLineCount: text === '' ? 0 : text.split('\n').length,
    };
    const raw = serializeDocument({
        type: 'document',
        blocks: [block],
        prefix: '',
        suffix: '',
    });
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
    const {selected, startIndex, endIndex, leaves} = selectionLeavesInRange(doc, selection);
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
                return serializeDocument({
                    type: 'document',
                    blocks: [block],
                    prefix: '',
                    suffix: '',
                }).replace(/^\n+|\n+$/g, '');
            }
        }
        if (startTop !== endTop
            && ordered.end.offset === endLeaf.length
            && anchorsEqual(ordered.start, createAnchor(firstLeafOfTop.path, 0))
            && anchorsEqual(ordered.end, createAnchor(lastLeafOfTop.path, lastLeafOfTop.length))
            && startTop < endTop) {
            const blocks = doc.blocks.slice(startTop, endTop + 1);
            return blocks.map((block) => serializeDocument({
                type: 'document',
                blocks: [block],
                prefix: '',
                suffix: '',
            }).replace(/^\n+|\n+$/g, '')).join('\n\n');
        }
    }
    const entries = [];
    for (const segment of selected) {
        if (segment.startOffset >= segment.endOffset) {
            continue;
        }
        const leaf = locateLeaf(doc, segment.leaf.path);
        if (leaf === null) {
            continue;
        }
        let part;
        let listPrefix = null;
        let listContinuationIndent = null;
        let fullLeaf = false;
        if (leaf.kind === 'code') {
            part = serializeClipboardCode(
                String(leaf.node.content ?? '').slice(segment.startOffset, segment.endOffset),
            );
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
        const key = JSON.stringify(leafPath.slice(0, -2));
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

function documentIsEmpty(doc) {
    return serializeDocument(doc) === '';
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
        cursor += inlineVisibleLength([node]);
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
        case 'list': {
            const items = block.items ?? [];
            return items.map((item) => {
                const parts = [inlineVisibleText(item.inline ?? [])];
                for (const child of item.children ?? []) {
                    parts.push(parsedBlockPlainText(child));
                }
                return parts.join('\n');
            }).join('\n');
        }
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
    const collapsed = start === end;
    let position = 0;
    for (const node of nodes ?? []) {
        const length = inlineVisibleLength([node]);
        const nodeStart = position;
        const nodeEnd = nodeStart + length;
        position = nodeEnd;
        if (length <= 0 || (node.type !== 'link' && !isWrapperNode(node))) {
            continue;
        }
        if (collapsed
            ? nodeStart < start && start < nodeEnd
            : start >= nodeStart && end <= nodeEnd && end > start
                && (start > nodeStart || end < nodeEnd)) {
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

function inlineNodesContainBreak(nodes) {
    for (const node of nodes ?? []) {
        if (node?.type === 'break') {
            return true;
        }
        if (Array.isArray(node?.children) && inlineNodesContainBreak(node.children)) {
            return true;
        }
    }
    return false;
}

function inlineNodesContainLink(nodes) {
    for (const node of nodes ?? []) {
        if (node?.type === 'link') {
            return true;
        }
        if (Array.isArray(node?.children) && inlineNodesContainLink(node.children)) {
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
        if (block.type === 'paragraph' || block.type === 'heading'
            || block.type === 'subtext') {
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

export function pasteMarkdown(state, markdown) {
    const text = String(markdown ?? '').replace(/\r\n?/g, '\n');
    if (text === '') {
        return state;
    }
    const nextDoc = cloneDocument(state.document);
    let selection = normalizeSelection(nextDoc, state.selection);
    let pendingBlockEscape = state.pendingBlockEscape;
    if (pendingBlockEscape !== null) {
        selection = materializeBlockEscape(nextDoc, selection);
        pendingBlockEscape = null;
    }
    if (documentIsEmpty(nextDoc)) {
        const pastedDoc = parseDocument(text);
        const pendingBreak = state.pendingBreak ?? null;
        if (pendingBreak !== null) {
            prependHardBreaksToFirstInlineTarget(
                pastedDoc.blocks,
                Math.max(1, pendingBreak.count ?? 1),
            );
        }
        // Preserve exact trailing newline policy when pasting into an empty field.
        const leaves = collectLeavesForSelection(pastedDoc);
        const nextSelection = leaves.length > 0
            ? selectionAtLeaf(leaves[leaves.length - 1].path, leaves[leaves.length - 1].length)
            : selectionAtLeaf([0], 0);
        return commitState(state, pastedDoc, nextSelection, {
            suppressedInline: [],
            pendingInline: [],
            pendingBlockEscape: null,
        });
    }
    const pastedDoc = parseDocument(text);
    const pastedLeaves = collectLeavesForSelection(pastedDoc);
    const inlineCodeTargetInfo = inlineCodePasteTarget(nextDoc, selection);
    if (inlineCodeTargetInfo !== null && !selectionIsCollapsed(selection)) {
        const flattened = flattenedInlinePasteText(pastedDoc, text);
        if (flattened === '') {
            return commitState(state, nextDoc, selection, {
                suppressedInline: [],
                pendingInline: [],
                pendingBlockEscape: null,
            });
        }
        const leaf = inlineCodeTargetInfo.leaf;
        const originalLeafLength = inlineVisibleLength(leaf.node.inline ?? []);
        const inserted = insertInlineTextIntoLeaf(
            leaf.node.inline ?? [],
            inlineCodeTargetInfo.start,
            inlineCodeTargetInfo.end,
            flattened,
            {
                suppressedInline: state.suppressedInline ?? [],
                pendingInline: state.pendingInline ?? [],
                protectNeighbors: isCleanBlock(leaf.block),
                includeCodeBoundary: inlineCodeTargetInfo.start === inlineCodeTargetInfo.end,
                literalText: true,
            },
        );
        setLeafInline(nextDoc, inlineCodeTargetInfo.path, inserted.inline);
        if (pastedDoc.suffix === '\n') {
            const leaves = collectLeavesForSelection(nextDoc);
            const currentIndex = leaves.findIndex((entry) => (
                sameLeafPath(entry.path, inlineCodeTargetInfo.path)
            ));
            if (currentIndex === leaves.length - 1
                && inlineCodeTargetInfo.end === originalLeafLength) {
                applyPastedTrailingNewline(nextDoc);
            }
        }
        const affinity = inserted.insideCode === true
            ? inlineCodeBoundaryAffinity(inserted.inline, inserted.caretOffset)
            : null;
        return commitState(state, nextDoc, selectionAtLeaf(
            inlineCodeTargetInfo.path,
            inserted.caretOffset,
            affinity,
        ), {
            suppressedInline: [],
            pendingInline: [],
            pendingBlockEscape: null,
        });
    }
    let ordered = orderedSelection(nextDoc, selection);
    if (!anchorsEqual(ordered.start, ordered.end)) {
        const deleted = deleteSelectionPreservingInlineCode(
            nextDoc,
            createSelection(ordered.start, ordered.end),
        );
        if (deleted === null) {
            return state;
        }
        selection = deleted.selection;
        ordered = orderedSelection(nextDoc, selection);
    }
    const leaf = locateLeaf(nextDoc, ordered.start.path);
    if (leaf === null) {
        return state;
    }
    if (leaf.kind === 'code') {
        const content = String(leaf.node.content ?? '');
        const plain = pastedLeaves.length > 0
            ? parsedDocumentPlainText(pastedDoc)
            : text;
        const startOffset = ordered.start.offset;
        const nextContent = content.slice(0, startOffset) + plain + content.slice(startOffset);
        setCodeContent(nextDoc, ordered.start.path, nextContent);
        return commitState(state, nextDoc, selectionAtLeaf(ordered.start.path, startOffset + plain.length));
    }
    const pastedBlocks = pastedDoc.blocks;
    let simpleInlinePaste = pastedBlocks.length === 1
        && pastedBlocks[0].type === 'paragraph'
        && (pastedDoc.prefix === '')
        && (pastedLeaves.length <= 1)
        && (pastedDoc.suffix === '' || pastedDoc.suffix === '\n');
    const pastedInline = pastedBlocks[0]?.type === 'paragraph'
        ? (pastedBlocks[0].inline ?? [])
        : [];
    const initialPastedPlainText = pastedInline.length > 0
        && pastedInline.every((node) => node.type === 'text')
        ? inlineVisibleText(pastedInline)
        : null;
    const inlineCodeTarget = inlineCodeTargetInfo !== null
        || (leaf.kind === 'inline'
            && selectionIsCollapsed(selection)
            && inlineCodeContextAtAnchor(leaf.node.inline ?? [], selection.anchor));
    let inlineCodePastedPlainText = null;
    if (inlineCodeTarget) {
        inlineCodePastedPlainText = flattenedInlinePasteText(pastedDoc, text);
        simpleInlinePaste = true;
    }
    const pasteContext = leaf.kind === 'inline'
        ? inlinePasteTargetContext(
            leaf.node.inline ?? [],
            ordered.start.offset,
            ordered.start.offset,
        )
        : {insideContainer: false, insideLink: false};
    if (!inlineCodeTarget
        && simpleInlinePaste
        && pasteContext.insideContainer
        && (inlineNodesContainBreak(pastedInline)
            || (pasteContext.insideLink && inlineNodesContainLink(pastedInline)))) {
        simpleInlinePaste = false;
    }
    if (simpleInlinePaste && leaf.kind === 'inline') {
        let inline = leaf.node.inline ?? [];
        let pos = ordered.start.offset;
        const insideCodeBoundary = selectionIsCollapsed(selection)
            && selection.anchor.affinity === 'inside-code';
        const pastedPlainText = inlineCodePastedPlainText ?? initialPastedPlainText;
        const insertInlineNodes = (targetInline, start, end, nodes) => {
            if (pastedPlainText !== null && start === pos && end === pos) {
                const inserted = insertInlineTextIntoLeaf(
                    targetInline,
                    start,
                    end,
                    pastedPlainText,
                    {
                        suppressedInline: state.suppressedInline ?? [],
                        pendingInline: state.pendingInline ?? [],
                        protectNeighbors: isCleanBlock(leaf.block),
                        includeCodeBoundary: insideCodeBoundary,
                        literalText: inlineCodePastedPlainText !== null
                            || suppressedInlineLiteralInsertion(state),
                    },
                );
                return {
                    inline: inserted.inline,
                    caretOffset: inserted.caretOffset,
                    insideCode: inserted.insideCode === true,
                };
            }
            const replaced = insertInlineNodesPreservingContainers(
                targetInline,
                start,
                end,
                nodes,
            );
            return {
                inline: replaced.inline,
                caretOffset: replaced.caretOffset,
                insideCode: replaced.insideCode === true,
            };
        };
        const pendingBreak = state.pendingBreak ?? null;
        if (pendingBreak !== null
            && anchorsEqual(ordered.start, ordered.end)
            && sameLeafPath(ordered.start.path, pendingBreak.path)) {
            const count = Math.max(1, pendingBreak.count ?? 1);
            const hardBreaks = () => Array.from({length: count}, () => ({
                type: 'break',
                kind: 'hard',
                source: '\\\n',
            }));
            const inlineLength = inlineVisibleLength(inline);
            if (pendingBreak.side === 'leading' && pos === 0) {
                inline = [...hardBreaks(), ...inline];
                pos = count;
            } else if (pendingBreak.side === 'trailing' && pos === inlineLength) {
                if (inlineLength === 0) {
                    inline = [...hardBreaks(), ...inline];
                    pos = count;
                } else if (count === 1) {
                    inline = replaceInlineRangeWithNodes(
                        inline,
                        pos,
                        pos,
                        [{type: 'break', kind: 'soft', source: '\n'}],
                        {protectBefore: false},
                    ).inline;
                    pos += 1;
                } else {
                    inline = replaceInlineRangeWithNodes(
                        inline,
                        pos,
                        pos,
                        hardBreaks(),
                        {protectBefore: false},
                    ).inline;
                    pos += count;
                }
            }
        }
        let result = insertInlineNodes(inline, pos, pos, pastedInline);
        const preserveInlineContainer = inlineCodeTarget || pasteContext.insideContainer;
        const blankInlineCodePaste = inlineCodeTarget && inlineCodePastedPlainText === '';
        if (pastedDoc.suffix === '\n') {
            const allLeaves = collectLeavesForSelection(nextDoc);
            const currentIndex = allLeaves.findIndex((entry) => sameLeafPath(entry.path, ordered.start.path));
            const atDocumentEnd = currentIndex === allLeaves.length - 1
                && pos === inlineVisibleLength(inline);
            if (preserveInlineContainer) {
                if (atDocumentEnd && !blankInlineCodePaste) {
                    applyPastedTrailingNewline(nextDoc);
                }
            } else if (atDocumentEnd) {
                applyPastedTrailingNewline(nextDoc);
            } else {
                result = replaceInlineRangeWithNodes(result.inline, result.caretOffset, result.caretOffset, [
                    {type: 'break', kind: 'soft', source: '\n'},
                ]);
            }
        }
        if (leaf.item === undefined && leaf.block.type === 'paragraph') {
            const segments = decomposeInlineBreakRuns(result.inline);
            if (segments.length > 1) {
                const replacement = replaceInlineLeafWithSegments(
                    nextDoc,
                    ordered.start.path,
                    segments,
                );
                if (replacement !== null) {
                    const mapped = segmentIndexForCaret(segments, result.caretOffset);
                    return commitState(
                        state,
                        nextDoc,
                        selectionAtLeaf(
                            [...replacement.basePath, replacement.blockIndex + mapped.index],
                            mapped.offset,
                        ),
                        {
                            suppressedInline: [],
                            pendingInline: [],
                            pendingBlockEscape: null,
                        },
                    );
                }
            }
        }
        if (leaf.item === undefined
            && (leaf.block.type === 'heading' || leaf.block.type === 'subtext')) {
            const lines = splitInlineIntoLines(result.inline);
            if (lines.length > 1) {
                const caretLocation = locateInlineCaretAcrossLines(result.inline, result.caretOffset);
                setLeafInline(nextDoc, ordered.start.path, lines[0]);
                const newBlocks = [];
                for (let lineIndex = 1; lineIndex < lines.length; lineIndex++) {
                    const paragraph = createEmptyParagraph();
                    paragraph.inline = parseInlineSource(serializeInline(lines[lineIndex]));
                    paragraph.gapBefore = '\n\n';
                    newBlocks.push(paragraph);
                }
                leaf.blocks.splice(leaf.blockIndex + 1, 0, ...newBlocks);
                return commitState(
                    state,
                    nextDoc,
                    selectionAtLeaf(
                        [...ordered.start.path.slice(0, -1), leaf.blockIndex + caretLocation.lineIndex],
                        caretLocation.offset,
                    ),
                    {
                        suppressedInline: [],
                        pendingInline: [],
                        pendingBlockEscape: null,
                    },
                );
            }
        }
        setLeafInline(nextDoc, ordered.start.path, result.inline);
        const affinity = result.insideCode === true
            ? inlineCodeBoundaryAffinity(result.inline, result.caretOffset)
            : null;
        return commitState(state, nextDoc, selectionAtLeaf(
            ordered.start.path,
            result.caretOffset,
            affinity,
        ), {
            suppressedInline: [],
            pendingInline: [],
            pendingBlockEscape: null,
        });
    }
    if (leaf.kind === 'inline') {
        const containerTarget = pasteContext.insideContainer;
        if (containerTarget) {
            const flattened = flattenedInlinePasteText(pastedDoc, text);
            if (flattened === '') {
                return commitState(state, nextDoc, selection, {
                    suppressedInline: [],
                    pendingInline: [],
                    pendingBlockEscape: null,
                });
            }
            const inserted = insertInlineTextIntoLeaf(
                leaf.node.inline ?? [],
                ordered.start.offset,
                ordered.start.offset,
                flattened,
                {
                    suppressedInline: state.suppressedInline ?? [],
                    pendingInline: state.pendingInline ?? [],
                    protectNeighbors: isCleanBlock(leaf.block),
                    includeCodeBoundary: false,
                    literalText: true,
                },
            );
            setLeafInline(nextDoc, ordered.start.path, inserted.inline);
            const affinity = inserted.insideCode === true
                ? inlineCodeBoundaryAffinity(inserted.inline, inserted.caretOffset)
                : null;
            return commitState(state, nextDoc, selectionAtLeaf(
                ordered.start.path,
                inserted.caretOffset,
                affinity,
            ), {
                suppressedInline: [],
                pendingInline: [],
                pendingBlockEscape: null,
            });
        }
        const container = resolveWritableBlockContainer(nextDoc, ordered.start.path);
        if (container === null) {
            return state;
        }
        const startBlock = container.blocks[container.relativePath[0]];
        if (startBlock === undefined) {
            return state;
        }
        const pendingBreak = state.pendingBreak ?? null;
        let materializePendingCount = 0;
        let trailingPendingCount = 0;
        if (pendingBreak !== null
            && anchorsEqual(ordered.start, ordered.end)
            && sameLeafPath(ordered.start.path, pendingBreak.path)) {
            const inlineLength = inlineVisibleLength(leaf.node.inline ?? []);
            const leadingBoundary = pendingBreak.side === 'leading'
                && ordered.start.offset === 0;
            const emptyBoundary = inlineLength === 0
                && ordered.start.offset === 0;
            if (leadingBoundary || emptyBoundary) {
                materializePendingCount = Math.max(1, pendingBreak.count ?? 1);
            } else if (pendingBreak.side === 'trailing'
                && ordered.start.offset === inlineLength
                && inlineLength > 0) {
                trailingPendingCount = Math.max(1, pendingBreak.count ?? 1);
            }
        }
        const originalGap = startBlock.gapBefore;
        const prefixBlocks = takeBlocksBefore(
            container.blocks,
            container.relativePath,
            ordered.start.offset,
        );
        const suffixBlocks = takeBlocksAfter(
            container.blocks,
            container.relativePath,
            ordered.start.offset,
        );
        const atDocumentEnd = isInsertionAtDocumentEnd(nextDoc, container, suffixBlocks);
        deleteSourcesAlongPath(nextDoc, ordered.start.path);
        const insertedBlocks = cloneDocument(pastedBlocks);
        if (materializePendingCount > 0) {
            prependHardBreaksToFirstInlineTarget(
                insertedBlocks,
                materializePendingCount,
            );
        }
        let trailingGapOverride = null;
        if (trailingPendingCount > 0 && insertedBlocks.length > 0) {
            const firstInserted = insertedBlocks[0];
            const prefixTail = prefixBlocks[prefixBlocks.length - 1] ?? null;
            if (trailingPendingCount === 1
                && suffixBlocks.length === 0
                && firstInserted.type === 'paragraph'
                && inlineVisibleLength(firstInserted.inline ?? []) > 0
                && prefixTail !== null
                && prefixTail.type === 'paragraph') {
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
                ? (trailingGapOverride
                    ?? (prefixBlocks.length > 0 ? '\n\n' : (originalGap ?? '\n\n')))
                : '\n\n';
        });
        if (suffixBlocks.length > 0) {
            suffixBlocks[0].gapBefore = '\n\n';
        }
        container.blocks.splice(
            0,
            container.blocks.length,
            ...prefixBlocks,
            ...insertedBlocks,
            ...suffixBlocks,
        );
        if (pastedDoc.suffix === '\n' && atDocumentEnd) {
            applyPastedTrailingNewline(nextDoc);
        }
        const insertedEnd = insertedStart + insertedBlocks.length - 1;
        const newLeaves = collectLeavesForSelection(nextDoc);
        const insertedLeaves = newLeaves.filter((entry) => (
            entry.path.length > container.prefix.length
            && sameLeafPath(
                entry.path.slice(0, container.prefix.length),
                container.prefix,
            )
            && entry.path[container.prefix.length] >= insertedStart
            && entry.path[container.prefix.length] <= insertedEnd
        ));
        let caretPath = null;
        let caretLength = 0;
        if (insertedLeaves.length > 0) {
            const lastLeaf = insertedLeaves[insertedLeaves.length - 1];
            caretPath = lastLeaf.path;
            caretLength = lastLeaf.length;
        } else {
            const nextLeaf = newLeaves.find((entry) => (
                entry.path.length > container.prefix.length
                && sameLeafPath(
                    entry.path.slice(0, container.prefix.length),
                    container.prefix,
                )
                && entry.path[container.prefix.length] > insertedEnd
            ));
            if (nextLeaf !== undefined) {
                caretPath = nextLeaf.path;
                caretLength = 0;
            } else if (newLeaves.length > 0) {
                const fallback = newLeaves[Math.min(insertedStart, newLeaves.length - 1)];
                caretPath = fallback.path;
                caretLength = 0;
            } else {
                caretPath = [0];
                caretLength = 0;
            }
        }
        return commitState(state, nextDoc, selectionAtLeaf(caretPath, caretLength), {
            suppressedInline: [],
            pendingInline: [],
            pendingBlockEscape: null,
        });
    }
    return state;
}


/* ------------------------------------------------------------------ */
/* DOM controller prototype                                            */
/* ------------------------------------------------------------------ */

let surfaceCounter = 0;
const editorInstances = new WeakMap();
const surfaceEditorInstances = new WeakMap();

function makeElement(tag, className = '') {
    const element = document.createElement(tag);
    if (className !== '') {
        element.className = className;
    }
    return element;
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

    const wrapper = makeElement('div', ['wysiwyg-editor', className].filter(Boolean).join(' '));
    wrapper.setAttribute('data-wysiwyg-editor', '');
    const toolbar = makeElement('div', 'wysiwyg-toolbar');
    toolbar.setAttribute('role', 'toolbar');
    toolbar.setAttribute('aria-label', 'Formatting');
    const toolbarButtons = new Map();
    for (const command of TOOLBAR_COMMANDS) {
        const button = makeElement('button', 'wysiwyg-toolbar-button');
        button.type = 'button';
        button.textContent = command.text;
        button.setAttribute('aria-label', command.label);
        button.setAttribute('title', command.title);
        button.setAttribute('aria-pressed', 'false');
        button.setAttribute('data-wysiwyg-command', command.name);
        button.setAttribute('tabindex', '-1');
        toolbarButtons.set(command.name, button);
        toolbar.append(button);
    }

    const surface = makeElement('div', 'wysiwyg-surface field-input');
    surface.id = control.id !== '' ? `${control.id}-wysiwyg` : `wysiwyg-surface-${++surfaceCounter}`;
    surface.setAttribute('contenteditable', 'true');
    surface.setAttribute('role', 'textbox');
    surface.setAttribute('aria-multiline', 'true');
    surface.setAttribute('data-wysiwyg-surface', '');
    surface.setAttribute('spellcheck', 'true');

    const associatedLabels = [];
    const seenLabels = new Set();
    if (control.labels !== undefined) {
        for (const labelElement of control.labels) {
            if (!seenLabels.has(labelElement)) {
                seenLabels.add(labelElement);
                associatedLabels.push(labelElement);
            }
        }
    }
    const labelRoot = control.getRootNode();
    if (labelRoot !== null && typeof labelRoot.querySelectorAll === 'function') {
        for (const labelElement of labelRoot.querySelectorAll('label')) {
            if (seenLabels.has(labelElement)) {
                continue;
            }
            if ((control.id !== '' && labelElement.getAttribute('for') === control.id)
                || labelElement.contains(control)) {
                seenLabels.add(labelElement);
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
    if (maxLengthAttribute !== null) {
        surface.setAttribute('maxlength', maxLengthAttribute);
    }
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

    function restoreControlAttributes() {
        control.classList.remove('wysiwyg-source');
        if (originalTabIndex === null) {
            control.removeAttribute('tabindex');
        } else {
            control.setAttribute('tabindex', originalTabIndex);
        }
        if (originalAriaHidden === null) {
            control.removeAttribute('aria-hidden');
        } else {
            control.setAttribute('aria-hidden', originalAriaHidden);
        }
        for (const {labelElement, originalFor} of labelBindings) {
            labelElement.removeEventListener('click', handleLabelClick);
            if (originalFor === null) {
                labelElement.removeAttribute('for');
            } else {
                labelElement.setAttribute('for', originalFor);
            }
        }
        if (errorElement !== null && assignedErrorId) {
            if (originalErrorId === null) {
                errorElement.removeAttribute('id');
            } else {
                errorElement.setAttribute('id', originalErrorId);
            }
        }
    }

    function handleLabelClick(event) {
        event.preventDefault();
        surface.focus({preventScroll: true});
        applySelectionToDom(surface, state.document, state.selection);
    }
    for (const {labelElement} of labelBindings) {
        labelElement.setAttribute('for', surface.id);
        labelElement.addEventListener('click', handleLabelClick);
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
        if (!changed) {
            return false;
        }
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
        if (destroyed) {
            return;
        }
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
        if (destroyed) {
            return;
        }
        const raw = serializeDocument(state.document);
        if (raw === '' && placeholder !== null && placeholder !== '') {
            surface.setAttribute('data-empty', 'true');
        } else {
            surface.removeAttribute('data-empty');
        }
        if (control instanceof HTMLTextAreaElement) {
            control.style.height = `${surface.scrollHeight}px`;
        }
    }

    function syncValidation() {
        if (destroyed) {
            return;
        }
        if (control.getAttribute('aria-invalid') === 'true') {
            surface.setAttribute('aria-invalid', 'true');
        } else {
            surface.removeAttribute('aria-invalid');
        }
        const describedBy = new Set();
        const existingDescribedBy = control.getAttribute('aria-describedby');
        if (existingDescribedBy !== null) {
            for (const id of existingDescribedBy.split(/\s+/).filter(Boolean)) {
                describedBy.add(id);
            }
        }
        if (errorElement !== null) {
            if (errorElement.id === '') {
                errorElement.id = `${surface.id}-error`;
                assignedErrorId = true;
            }
            describedBy.add(errorElement.id);
        }
        if (describedBy.size > 0) {
            surface.setAttribute('aria-describedby', [...describedBy].join(' '));
        } else {
            surface.removeAttribute('aria-describedby');
        }
    }

    function renderPendingBreakArtifacts() {
        const pending = state.pendingBreak;
        if (pending === null || pending === undefined) {
            return;
        }
        const modelLeaves = collectLeavesForSelection(state.document);
        const leafIndex = modelLeaves.findIndex((leaf) => sameLeafPath(leaf.path, pending.path));
        if (leafIndex === -1) {
            return;
        }
        const domLeaves = collectDomLeaves(surface);
        const domLeaf = domLeaves[leafIndex];
        if (domLeaf === undefined || domLeaf.kind !== 'inline') {
            return;
        }
        const container = domLeaf.domNode;
        const count = Math.max(1, pending.count ?? 1);
        const pendingBreaks = [];
        for (let index = 0; index < count; index++) {
            const br = makeElement('br');
            br.setAttribute('data-wysiwyg-pending-break', '');
            br.setAttribute('data-wysiwyg-break', 'soft');
            pendingBreaks.push(br);
        }
        if (pending.side === 'leading') {
            const first = container.firstChild;
            for (const br of pendingBreaks) {
                container.insertBefore(br, first);
            }
            return;
        }
        const visibleLength = modelLeaves[leafIndex].length ?? 0;
        if (visibleLength === 0) {
            for (const child of [...container.children]) {
                if (child.tagName === 'BR' && child.hasAttribute('data-wysiwyg-placeholder')) {
                    child.remove();
                }
            }
        }
        const anchor = makeElement('span');
        anchor.setAttribute('data-wysiwyg-caret-anchor', '');
        anchor.setAttribute('aria-hidden', 'true');
        anchor.append(document.createTextNode(' '));
        const guard = makeElement('br');
        guard.setAttribute('data-wysiwyg-placeholder', '');
        const nestedList = [...container.children].find((child) => (
            child.tagName === 'UL' || child.tagName === 'OL'
        )) ?? null;
        for (const node of [...pendingBreaks, anchor, guard]) {
            if (nestedList === null) {
                container.append(node);
            } else {
                container.insertBefore(node, nestedList);
            }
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

    function applyStateToDom(options = {}) {
        renderSurface();
        if (options.selection !== false) {
            applyModelSelection();
        }
        syncControlValue();
    }

    function renderFromControl() {
        if (destroyed) {
            return;
        }
        const raw = String(control.value ?? '');
        if (state === null || raw !== serializeDocument(state.document)) {
            state = createEditorState(raw, {maxLength});
        }
        lastSyncedValue = raw;
        renderSurface();
        applyModelSelection();
    }

    function handleControlInput() {
        if (destroyed) {
            return;
        }
        if (internalControlUpdate) {
            updateLayout();
            syncValidation();
            return;
        }
        const raw = String(control.value ?? '');
        if (raw !== lastSyncedValue) {
            state = createEditorState(raw, {maxLength});
            lastSyncedValue = raw;
            renderSurface();
            applyModelSelection();
            return;
        }
        updateLayout();
        syncValidation();
    }

    function handleSurfaceClick(event) {
        if (destroyed) {
            return;
        }
        const link = event.target instanceof Element ? event.target.closest('a') : null;
        if (link !== null && surface.contains(link)) {
            event.preventDefault();
        }
    }

    function syncSelectionFromDom() {
        if (composing || syncingSelection || destroyed) {
            return;
        }
        const domSelection = window.getSelection();
        if (domSelection === null || domSelection.rangeCount === 0
            || domSelection.anchorNode === null || domSelection.focusNode === null) {
            return;
        }
        if (!surface.contains(domSelection.anchorNode) && domSelection.anchorNode !== surface) {
            return;
        }
        if (!surface.contains(domSelection.focusNode) && domSelection.focusNode !== surface) {
            return;
        }
        try {
            const mapped = domSelectionToModel(surface, state.document, domSelection);
            if (mapped === null) {
                return;
            }
            const previous = state;
            const next = updateSelection(previous, mapped.anchor, mapped.focus);
            if (next !== previous) {
                const pendingChanged = !pendingBreakEqual(
                    previous.pendingBreak,
                    next.pendingBreak,
                );
                state = next;
                if (pendingChanged) {
                    applyStateToDom();
                } else {
                    updateToolbar();
                }
            }
        } catch {
            // Ignore transient selection positions outside rendered leaves.
        }
    }

    function runTransition(transition, syncFromDom = true) {
        if (syncFromDom) {
            syncSelectionFromDom();
        }
        const previous = state;
        const next = transition(previous);
        if (next === previous) {
            updateToolbar();
            return false;
        }
        const documentChanged = next.document !== previous.document;
        const pendingChanged = !pendingBreakEqual(
            previous.pendingBreak,
            next.pendingBreak,
        );
        state = next;
        if (documentChanged || pendingChanged) {
            applyStateToDom();
        } else {
            updateToolbar();
        }
        return true;
    }

    function handleSelectionChange() {
        if (destroyed || composing || syncingSelection || syncingDom) {
            return;
        }
        const domSelection = window.getSelection();
        if (domSelection === null || domSelection.anchorNode === null) {
            return;
        }
        if (!surface.contains(domSelection.anchorNode) && domSelection.anchorNode !== surface) {
            return;
        }
        if (syncingSelection) {
            return;
        }
        const previous = state;
        syncSelectionFromDom();
        if (state !== previous) {
            applySelectionToDom(surface, state.document, state.selection, domSelection);
        }
    }

    function handleBeforeInput(event) {
        if (destroyed || composing || event.isComposing) {
            return;
        }
        const inputType = event.inputType;
        if (inputType === 'insertCompositionText') {
            return;
        }
        syncSelectionFromDom();
        if (inputType === 'insertText' || inputType === 'insertReplacementText') {
            event.preventDefault();
            const data = event.data ?? '';
            if (data !== '') {
                runTransition((current) => insertText(current, data));
            }
            return;
        }
        if (inputType === 'insertLineBreak') {
            event.preventDefault();
            runTransition((current) => insertLineBreak(current));
            return;
        }
        if (inputType === 'insertParagraph') {
            event.preventDefault();
            runTransition((current) => pressEnter(current));
            return;
        }
        if (inputType === 'deleteWordBackward') {
            event.preventDefault();
            runTransition((current) => deleteWordBackward(current));
            return;
        }
        if (inputType === 'deleteWordForward') {
            event.preventDefault();
            runTransition((current) => deleteWordForward(current));
            return;
        }
        if (inputType === 'deleteContentBackward'
            || inputType === 'deleteSoftLineBackward' || inputType === 'deleteHardLineBackward') {
            event.preventDefault();
            runTransition((current) => deleteBackward(current));
            return;
        }
        if (inputType === 'deleteContentForward'
            || inputType === 'deleteSoftLineForward' || inputType === 'deleteHardLineForward') {
            event.preventDefault();
            runTransition((current) => deleteForward(current));
            return;
        }
        if (inputType === 'historyUndo') {
            event.preventDefault();
            runTransition((current) => undo(current));
            return;
        }
        if (inputType === 'historyRedo') {
            event.preventDefault();
            runTransition((current) => redo(current));
            return;
        }
        if (inputType === 'insertFromPaste' || inputType === 'insertFromPasteAsQuotation') {
            event.preventDefault();
            const transfer = event.dataTransfer ?? event.clipboardData ?? null;
            if (transfer !== null) {
                const markdown = transfer.getData('text/markdown') || transfer.getData('text/plain');
                if (markdown !== '') {
                    runTransition((current) => pasteMarkdown(current, markdown));
                }
            }
            return;
        }
        if (inputType === 'insertFromDrop') {
            event.preventDefault();
            const transfer = event.dataTransfer ?? null;
            if (transfer !== null) {
                const markdown = transfer.getData('text/markdown') || transfer.getData('text/plain');
                if (markdown !== '') {
                    runTransition((current) => pasteMarkdown(current, markdown));
                }
            }
            return;
        }
        if (inputType === 'formatBold') {
            event.preventDefault();
            runTransition((current) => applyCommand(current, 'bold'));
            return;
        }
        if (inputType === 'formatItalic') {
            event.preventDefault();
            runTransition((current) => applyCommand(current, 'italic'));
            return;
        }
        if (inputType === 'formatUnderline') {
            event.preventDefault();
            runTransition((current) => applyCommand(current, 'underline'));
            return;
        }
        // Any unhandled non-composition input must not mutate the DOM outside
        // the canonical model.
        event.preventDefault();
    }

    function exitInlineCodeBoundaryOnArrow(event) {
        if (event.shiftKey || event.ctrlKey || event.metaKey || event.altKey) {
            return false;
        }
        if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') {
            return false;
        }
        syncSelectionFromDom();
        const selection = state.selection;
        if (!selectionIsCollapsed(selection)
            || selection.anchor.affinity !== 'inside-code') {
            return false;
        }
        const anchor = selection.anchor;
        const leaf = locateLeaf(state.document, anchor.path);
        if (leaf === null || leaf.kind !== 'inline') {
            return false;
        }
        const ranges = inlineCodeRanges(leaf.node.inline ?? []);
        const atCodeEnd = event.key === 'ArrowRight'
            && ranges.some((range) => range.end === anchor.offset);
        const atCodeStart = event.key === 'ArrowLeft'
            && ranges.some((range) => range.start === anchor.offset);
        if (!atCodeEnd && !atCodeStart) {
            return false;
        }
        event.preventDefault();
        const outside = createAnchor(anchor.path, anchor.offset);
        state = updateSelection(state, outside, outside);
        applyModelSelection();
        updateToolbar();
        return true;
    }

    function handleKeydown(event) {
        if (destroyed || composing || event.isComposing) {
            return;
        }
        if (exitInlineCodeBoundaryOnArrow(event)) {
            return;
        }
        const hasDeleteModifier = event.ctrlKey || event.metaKey || event.altKey;
        if (hasDeleteModifier && (event.key === 'Backspace' || event.key === 'Delete')) {
            event.preventDefault();
            runTransition((current) => (
                event.key === 'Delete'
                    ? deleteWordForward(current)
                    : deleteWordBackward(current)
            ));
            return;
        }
        const modifier = event.ctrlKey || event.metaKey;
        if (modifier && !event.altKey) {
            const key = event.key.toLowerCase();
            if (key === 'z' && !event.shiftKey) {
                event.preventDefault();
                runTransition((current) => undo(current));
                return;
            }
            if ((key === 'z' && event.shiftKey) || (key === 'y' && !event.shiftKey)) {
                event.preventDefault();
                runTransition((current) => redo(current));
                return;
            }
            if (key === 'a') {
                event.preventDefault();
                syncSelectionFromDom();
                const leaves = collectLeavesForSelection(state.document);
                if (leaves.length > 0) {
                    const first = createAnchor(leaves[0].path, 0);
                    const lastPath = leaves[leaves.length - 1];
                    const last = createAnchor(lastPath.path, lastPath.length);
                    const previous = state;
                    state = updateSelection(previous, first, last);
                    if (!pendingBreakEqual(
                        previous.pendingBreak,
                        state.pendingBreak,
                    )) {
                        renderSurface();
                    }
                    applySelectionToDom(surface, state.document, state.selection, window.getSelection());
                    updateToolbar();
                }
                return;
            }
            if (key === 'b') {
                event.preventDefault();
                runTransition((current) => applyCommand(current, 'bold'));
                return;
            }
            if (key === 'i') {
                event.preventDefault();
                runTransition((current) => applyCommand(current, 'italic'));
                return;
            }
            if (key === 'u') {
                event.preventDefault();
                runTransition((current) => applyCommand(current, 'underline'));
                return;
            }
            return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            if (event.shiftKey) {
                runTransition((current) => insertLineBreak(current));
            } else {
                runTransition((current) => pressEnter(current));
            }
            return;
        }
        if (event.key === 'Backspace') {
            event.preventDefault();
            runTransition((current) => deleteBackward(current));
            return;
        }
        if (event.key === 'Delete') {
            event.preventDefault();
            runTransition((current) => deleteForward(current));
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            runTransition((current) => applyEscape(current));
            return;
        }
        // Native caret movement is reflected through selectionchange.
    }


    function handleCopy(event) {
        if (destroyed) {
            return;
        }
        syncSelectionFromDom();
        const clipboard = copySelection(state);
        if (event.clipboardData === null || event.clipboardData === undefined) {
            return;
        }
        event.preventDefault();
        event.clipboardData.setData('text/plain', clipboard.markdown);
        try {
            event.clipboardData.setData('text/markdown', clipboard.markdown);
        } catch {
            // Some browsers reject custom clipboard MIME types.
        }
        // Store the visible representation under a second custom MIME type.
        try {
            event.clipboardData.setData('text/x-wysiwyg-plain', clipboard.plain);
        } catch {
            // Optional metadata.
        }
    }

    function handleCut(event) {
        if (destroyed) {
            return;
        }
        syncSelectionFromDom();
        const clipboard = copySelection(state);
        if (event.clipboardData === null || event.clipboardData === undefined) {
            return;
        }
        event.preventDefault();
        event.clipboardData.setData('text/plain', clipboard.markdown);
        try {
            event.clipboardData.setData('text/markdown', clipboard.markdown);
            event.clipboardData.setData('text/x-wysiwyg-plain', clipboard.plain);
        } catch {
            // Optional custom types.
        }
        const result = cutSelection(state);
        if (result.state !== state) {
            state = result.state;
            applyStateToDom();
        }
    }

    function handlePaste(event) {
        if (destroyed) {
            return;
        }
        event.preventDefault();
        syncSelectionFromDom();
        const data = event.clipboardData;
        if (data === null || data === undefined) {
            return;
        }
        const markdown = data.getData('text/markdown') || data.getData('text/plain');
        if (markdown !== '') {
            runTransition((current) => pasteMarkdown(current, markdown));
        }
    }

    function handleDragOver(event) {
        if (destroyed) {
            return;
        }
        event.preventDefault();
        const types = event.dataTransfer?.types ?? [];
        if ((types.includes('text/plain') || types.includes('text/markdown'))
            && event.dataTransfer !== null && event.dataTransfer !== undefined) {
            event.dataTransfer.dropEffect = 'copy';
        }
    }

    function handleDrop(event) {
        if (destroyed) {
            return;
        }
        event.preventDefault();
        const data = event.dataTransfer;
        if (data === null || data === undefined) {
            return;
        }
        const types = data.types ?? [];
        if (types.includes('Files')) {
            return;
        }
        const markdown = data.getData('text/markdown') || data.getData('text/plain');
        if (markdown === '') {
            return;
        }
        let point = null;
        if (typeof document.caretRangeFromPoint === 'function') {
            const range = document.caretRangeFromPoint(event.clientX, event.clientY);
            if (range !== null && surface.contains(range.startContainer)) {
                point = {node: range.startContainer, offset: range.startOffset};
            }
        }
        const previousState = state;
        let targetState = state;
        if (point !== null) {
            try {
                const anchor = domPointToModel(surface, state.document, point.node, point.offset);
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
        if (destroyed) {
            return;
        }
        syncSelectionFromDom();
        composing = true;
        compositionSelection = cloneSelection(state.selection);
    }

    function handleCompositionUpdate() {
        // Native DOM shows the in-progress composition until compositionend.
    }

    function handleCompositionEnd(event) {
        if (destroyed) {
            return;
        }
        composing = false;
        const data = typeof event.data === 'string' ? event.data : '';
        const savedSelection = compositionSelection ?? cloneSelection(state.selection);
        compositionSelection = null;
        state = {...state, selection: normalizeSelection(state.document, savedSelection)};
        if (data !== '') {
            const next = insertText(state, data, {includeTrailingBoundary: true});
            if (next !== state) {
                state = next;
                applyStateToDom();
            } else {
                applyStateToDom();
            }
        } else {
            applyStateToDom();
        }
    }

    function handleInput(event) {
        if (destroyed || composing || event.isComposing) {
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
        const runInputTransition = (transition) => {
            if (!runTransition(transition, false)) {
                // Native input already mutated the surface; restore the
                // deterministic model projection when the transaction was
                // rejected (for example by maxlength).
                applyStateToDom();
            }
        };
        if ((inputType === 'insertText' || inputType === 'insertReplacementText')
            && typeof event.data === 'string' && event.data !== '') {
            runInputTransition((current) => insertText(current, event.data));
            return;
        }
        if (inputType === 'insertLineBreak') {
            runInputTransition((current) => insertLineBreak(current));
            return;
        }
        if (inputType === 'insertParagraph') {
            runInputTransition((current) => pressEnter(current));
            return;
        }
        if (inputType === 'deleteWordBackward') {
            runInputTransition((current) => deleteWordBackward(current));
            return;
        }
        if (inputType === 'deleteWordForward') {
            runInputTransition((current) => deleteWordForward(current));
            return;
        }
        if (inputType === 'deleteContentBackward'
            || inputType === 'deleteSoftLineBackward' || inputType === 'deleteHardLineBackward') {
            runInputTransition((current) => deleteBackward(current));
            return;
        }
        if (inputType === 'deleteContentForward'
            || inputType === 'deleteSoftLineForward' || inputType === 'deleteHardLineForward') {
            runInputTransition((current) => deleteForward(current));
            return;
        }
    }

    function handleToolbarMouseDown(event) {
        event.preventDefault();
    }

    function handleToolbarClick(event) {
        if (destroyed) {
            return;
        }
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
    document.addEventListener('selectionchange', selectionListener);
    control.addEventListener('input', handleControlInput);
    surface.addEventListener('beforeinput', handleBeforeInput);
    surface.addEventListener('keydown', handleKeydown);
    surface.addEventListener('keyup', handleSelectionChange);
    surface.addEventListener('mouseup', handleSelectionChange);
    surface.addEventListener('click', handleSurfaceClick);
    surface.addEventListener('copy', handleCopy);
    surface.addEventListener('cut', handleCut);
    surface.addEventListener('paste', handlePaste);
    surface.addEventListener('dragover', handleDragOver);
    surface.addEventListener('drop', handleDrop);
    surface.addEventListener('compositionstart', handleCompositionStart);
    surface.addEventListener('compositionupdate', handleCompositionUpdate);
    surface.addEventListener('compositionend', handleCompositionEnd);
    surface.addEventListener('input', handleInput);
    for (const button of toolbarButtons.values()) {
        button.addEventListener('mousedown', handleToolbarMouseDown);
        button.addEventListener('click', handleToolbarClick);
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
            if (destroyed) {
                return;
            }
            renderFromControl();
        },
        resize() {
            if (destroyed) {
                return;
            }
            if (String(control.value ?? '') !== lastSyncedValue) {
                renderFromControl();
            } else {
                updateLayout();
            }
        },
        getState() {
            return state;
        },
        getSelection() {
            return cloneSelection(state.selection);
        },
        captureSelection() {
            if (destroyed) {
                return cloneSelection(state.selection);
            }
            const domSelection = window.getSelection();
            if (domSelection === null || domSelection.rangeCount === 0
                || domSelection.anchorNode === null || domSelection.focusNode === null
                || (!surface.contains(domSelection.anchorNode) && domSelection.anchorNode !== surface)
                || (!surface.contains(domSelection.focusNode) && domSelection.focusNode !== surface)) {
                return cloneSelection(state.selection);
            }
            try {
                const mapped = domSelectionToModel(surface, state.document, domSelection);
                return mapped === null ? cloneSelection(state.selection) : cloneSelection(mapped);
            } catch {
                return cloneSelection(state.selection);
            }
        },
        setSelection(anchor, focus = anchor) {
            const previous = state;
            state = updateSelection(previous, anchor, focus);
            if (!pendingBreakEqual(previous.pendingBreak, state.pendingBreak)) {
                renderSurface();
            }
            applySelectionToDom(surface, state.document, state.selection, window.getSelection());
            updateToolbar();
        },
        getValue() {
            return String(control.value ?? '');
        },
        serialize() {
            return serializeDocument(state.document);
        },
        setValue(value) {
            if (destroyed) {
                return;
            }
            control.value = String(value ?? '');
            state = createEditorState(control.value, {maxLength});
            lastSyncedValue = control.value;
            renderSurface();
            applyModelSelection();
        },
        executeCommand(command) {
            if (destroyed) {
                return;
            }
            syncSelectionFromDom();
            runTransition((current) => applyCommand(current, command));
        },
        focus() {
            surface.focus({preventScroll: true});
        },
        destroy() {
            if (destroyed) {
                return;
            }
            destroyed = true;
            validationObserver?.disconnect();
            document.removeEventListener('selectionchange', selectionListener);
            control.removeEventListener('input', handleControlInput);
            surface.removeEventListener('beforeinput', handleBeforeInput);
            surface.removeEventListener('keydown', handleKeydown);
            surface.removeEventListener('keyup', handleSelectionChange);
            surface.removeEventListener('mouseup', handleSelectionChange);
            surface.removeEventListener('click', handleSurfaceClick);
            surface.removeEventListener('copy', handleCopy);
            surface.removeEventListener('cut', handleCut);
            surface.removeEventListener('paste', handlePaste);
            surface.removeEventListener('dragover', handleDragOver);
            surface.removeEventListener('drop', handleDrop);
            surface.removeEventListener('compositionstart', handleCompositionStart);
            surface.removeEventListener('compositionupdate', handleCompositionUpdate);
            surface.removeEventListener('compositionend', handleCompositionEnd);
            surface.removeEventListener('input', handleInput);
            for (const button of toolbarButtons.values()) {
                button.removeEventListener('mousedown', handleToolbarMouseDown);
                button.removeEventListener('click', handleToolbarClick);
            }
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
