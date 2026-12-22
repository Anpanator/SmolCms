/**
 * Explicit model anchors and ranges with pure model <-> DOM mapping.
 *
 * An anchor is `{path, offset}` where `path` addresses a leaf block or list
 * item in the canonical document model and `offset` is a UTF-16 offset into
 * its visible text (breaks count as one character). Mapping walks the
 * deterministic rendered DOM and model in parallel; no WeakMap metadata keyed
 * by DOM text nodes and no zero-width-space sentinels are used.
 */
import {inlineCodeRanges, inlineVisibleLength} from './wysiwygModel.js';

function pathKey(path) {
    return JSON.stringify(path ?? []);
}

export function createAnchor(path, offset = 0, affinity = null) {
    const anchor = {path: [...path], offset};
    if (affinity) {
        anchor.affinity = affinity;
    }
    return anchor;
}

export function cloneAnchor(anchor) {
    const copy = {path: [...anchor.path], offset: anchor.offset};
    if (anchor.affinity) {
        copy.affinity = anchor.affinity;
    }
    return copy;
}

export function createSelection(anchor, focus = anchor) {
    return {anchor: cloneAnchor(anchor), focus: cloneAnchor(focus)};
}

export function anchorsEqual(first, second) {
    return first.offset === second.offset
        && (first.affinity ?? null) === (second.affinity ?? null)
        && pathKey(first.path) === pathKey(second.path);
}

export function selectionIsCollapsed(selection) {
    return anchorsEqual(selection.anchor, selection.focus);
}

function collectItemLeaves(item, path, out) {
    out.push({
        path,
        kind: 'inline',
        node: item,
        length: inlineVisibleLength(item.inline ?? []),
    });
    const children = item.children ?? [];
    for (let index = 0; index < children.length; index++) {
        collectListLeaves(children[index], [...path, 'lists', index], out);
    }
}

function collectListLeaves(list, path, out) {
    const items = list.items ?? [];
    for (let index = 0; index < items.length; index++) {
        collectItemLeaves(items[index], [...path, 'items', index], out);
    }
}

function collectBlockLeaves(block, path, out) {
    switch (block.type) {
        case 'paragraph':
        case 'heading':
        case 'subtext':
            out.push({
                path,
                kind: 'inline',
                node: block,
                length: inlineVisibleLength(block.inline ?? []),
            });
            break;
        case 'codeBlock':
            out.push({
                path,
                kind: 'code',
                node: block,
                length: String(block.content ?? '').length,
            });
            break;
        case 'blockquote': {
            const children = block.contentDoc?.blocks ?? [];
            for (let index = 0; index < children.length; index++) {
                collectBlockLeaves(children[index], [...path, 'children', index], out);
            }
            break;
        }
        case 'list':
            collectListLeaves(block, path, out);
            break;
        default:
            break;
    }
}

export function collectModelLeaves(doc) {
    const leaves = [];
    const blocks = doc?.blocks ?? [];
    for (let index = 0; index < blocks.length; index++) {
        collectBlockLeaves(blocks[index], [index], leaves);
    }
    return leaves;
}

export function findModelLeaf(doc, path) {
    const key = pathKey(path);
    return collectModelLeaves(doc).find((leaf) => pathKey(leaf.path) === key) ?? null;
}

export function normalizeAnchor(doc, anchor) {
    const leaves = collectModelLeaves(doc);
    if (leaves.length === 0) {
        return {path: [...(anchor?.path ?? [0])], offset: 0};
    }
    const key = pathKey(anchor?.path);
    const leaf = leaves.find((candidate) => pathKey(candidate.path) === key);
    if (leaf === undefined) {
        return createAnchor(leaves[0].path, 0);
    }
    const offset = Math.max(0, Math.min(Number(anchor.offset) || 0, leaf.length));
    let affinity = anchor?.affinity === 'inside-code' ? 'inside-code' : null;
    if (affinity !== null && (leaf.kind !== 'inline'
        || !inlineCodeRanges(leaf.node.inline ?? []).some((range) => (
            range.start === offset || range.end === offset
        )))) {
        affinity = null;
    }
    return createAnchor(leaf.path, offset, affinity);
}

export function compareAnchors(doc, first, second) {
    const leaves = collectModelLeaves(doc);
    const firstKey = pathKey(first.path);
    const secondKey = pathKey(second.path);
    const firstIndex = leaves.findIndex((leaf) => pathKey(leaf.path) === firstKey);
    const secondIndex = leaves.findIndex((leaf) => pathKey(leaf.path) === secondKey);
    if (firstIndex === -1 || secondIndex === -1) {
        if (firstKey === secondKey) {
            return Math.sign(first.offset - second.offset);
        }
        return firstKey < secondKey ? -1 : 1;
    }
    if (firstIndex !== secondIndex) {
        return firstIndex < secondIndex ? -1 : 1;
    }
    return Math.sign(first.offset - second.offset);
}

export function orderedSelection(doc, selection) {
    const comparison = compareAnchors(doc, selection.anchor, selection.focus);
    if (comparison <= 0) {
        return {
            start: cloneAnchor(selection.anchor),
            end: cloneAnchor(selection.focus),
        };
    }
    return {
        start: cloneAnchor(selection.focus),
        end: cloneAnchor(selection.anchor),
    };
}

function isListElement(node) {
    return node instanceof Element && (node.tagName === 'UL' || node.tagName === 'OL');
}

function isPlaceholderBreak(node) {
    return node instanceof Element && node.tagName === 'BR'
        && (node.hasAttribute('data-wysiwyg-placeholder')
            || node.hasAttribute('data-wysiwyg-pending-break'));
}

function isCaretAnchorNode(node) {
    return node instanceof Element && node.hasAttribute('data-wysiwyg-caret-anchor');
}

function directCaretAnchor(container) {
    for (const child of container.children ?? []) {
        if (isCaretAnchorNode(child)) {
            return child;
        }
    }
    return null;
}

function caretAnchorTextPoint(anchor) {
    const walker = document.createTreeWalker(anchor, NodeFilter.SHOW_TEXT);
    let last = null;
    while (walker.nextNode()) {
        last = walker.currentNode;
    }
    if (last !== null) {
        return {node: last, offset: last.nodeValue?.length ?? 0};
    }
    return {node: anchor, offset: 0};
}

function domNodeVisibleLength(node) {
    if (node.nodeType === Node.TEXT_NODE) {
        return node.nodeValue?.length ?? 0;
    }
    if (node.nodeType !== Node.ELEMENT_NODE) {
        return 0;
    }
    if (isCaretAnchorNode(node)) {
        return 0;
    }
    if (node.tagName === 'BR') {
        return isPlaceholderBreak(node) ? 0 : 1;
    }
    let length = 0;
    for (const child of node.childNodes) {
        length += domNodeVisibleLength(child);
    }
    return length;
}

function collectDirectChildLeaves(container, out, isRoot) {
    for (const child of container.children ?? []) {
        if (child.tagName === 'P') {
            out.push({domNode: child, kind: 'inline', excludeLists: false});
        } else if (child.tagName === 'PRE' && child.classList.contains('wysiwyg-code-block')) {
            const code = child.querySelector(':scope > code') ?? child;
            out.push({domNode: code, kind: 'code', excludeLists: false});
        } else if (child.tagName === 'BLOCKQUOTE') {
            collectDirectChildLeaves(child, out, false);
        } else if (isListElement(child)) {
            collectListDomLeaves(child, out);
        }
        // HR and unknown elements have no editable text leaf.
    }
}

function collectListDomLeaves(listElement, out) {
    for (const child of listElement.children) {
        if (child.tagName !== 'LI') {
            continue;
        }
        out.push({domNode: child, kind: 'inline', excludeLists: true});
        for (const nested of child.children) {
            if (isListElement(nested)) {
                collectListDomLeaves(nested, out);
            }
        }
    }
}

export function collectDomLeaves(root) {
    const leaves = [];
    collectDirectChildLeaves(root, leaves, true);
    return leaves;
}

function domDepth(node) {
    let depth = 0;
    let current = node;
    while (current !== null) {
        depth++;
        current = current.parentNode;
    }
    return depth;
}

function inlineCodeElementContaining(domLeaf, node) {
    if (domLeaf.kind === 'code') {
        return null;
    }
    let current = node;
    while (current !== null && current !== domLeaf.domNode) {
        if (current.nodeType === Node.ELEMENT_NODE && current.tagName === 'CODE') {
            return current;
        }
        current = current.parentNode;
    }
    return null;
}

function domLeafAtOffset(domLeaf, offset, affinity = null) {
    const excludeLists = domLeaf.excludeLists;
    const container = domLeaf.domNode;
    const segments = [];

    const collectSegments = (parent, codeElement) => {
        for (const child of parent.childNodes) {
            if (excludeLists && parent === container && isListElement(child)) {
                continue;
            }
            if (child.nodeType === Node.TEXT_NODE) {
                segments.push({
                    kind: 'text',
                    node: child,
                    length: child.nodeValue.length,
                    codeElement,
                });
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                if (isCaretAnchorNode(child)) {
                    continue;
                }
                if (child.tagName === 'BR') {
                    if (!isPlaceholderBreak(child)) {
                        segments.push({
                            kind: 'break',
                            node: child,
                            length: 1,
                            codeElement,
                        });
                    }
                } else if (domLeaf.kind !== 'code' && child.tagName === 'CODE') {
                    collectSegments(child, child);
                } else {
                    collectSegments(child, codeElement);
                }
            }
        }
    };
    collectSegments(container, null);

    let cursor = 0;
    const codeRanges = new Map();
    for (const segment of segments) {
        segment.start = cursor;
        segment.end = cursor + segment.length;
        cursor = segment.end;
        if (segment.codeElement !== null) {
            const existing = codeRanges.get(segment.codeElement);
            if (existing === undefined) {
                codeRanges.set(segment.codeElement, {
                    start: segment.start,
                    end: segment.end,
                    element: segment.codeElement,
                });
            } else {
                existing.end = segment.end;
            }
        }
    }
    const ranges = [...codeRanges.values()];

    const pointInsideCodeRange = (range, targetOffset) => {
        const matching = segments.filter((segment) => segment.codeElement === range.element);
        if (matching.length === 0) {
            return {node: range.element, offset: 0};
        }
        const exact = matching.find((segment) => (
            targetOffset >= segment.start && targetOffset <= segment.end
        ));
        const segment = exact
            ?? (targetOffset >= range.end ? matching[matching.length - 1] : matching[0]);
        if (segment.kind === 'text') {
            const localOffset = Math.max(
                segment.start,
                Math.min(targetOffset, segment.end),
            ) - segment.start;
            return {node: segment.node, offset: localOffset};
        }
        return {node: range.element, offset: 0};
    };

    if (affinity === 'inside-code') {
        const range = ranges.find((candidate) => candidate.end === offset)
            ?? ranges.find((candidate) => candidate.start === offset);
        if (range !== undefined) {
            return pointInsideCodeRange(range, offset);
        }
    }

    const anchor = directCaretAnchor(container);
    if (anchor !== null) {
        const total = segments.reduce((sum, segment) => sum + segment.length, 0);
        if (offset >= total) {
            return caretAnchorTextPoint(anchor);
        }
    }

    const pointForOffset = (targetOffset) => {
        let start = 0;
        for (const segment of segments) {
            const end = start + segment.length;
            if (targetOffset >= start && targetOffset <= end) {
                if (segment.kind === 'text') {
                    if (targetOffset <= end) {
                        return {node: segment.node, offset: targetOffset - start};
                    }
                } else if (segment.kind === 'break') {
                    const parent = segment.node.parentNode;
                    const index = Array.prototype.indexOf.call(parent.childNodes, segment.node);
                    return {node: parent, offset: index + (targetOffset > start ? 1 : 0)};
                }
            }
            start = end;
        }
        if (segments.length === 0) {
            return {node: container, offset: 0};
        }
        const last = segments[segments.length - 1];
        if (last.kind === 'text') {
            return {node: last.node, offset: last.node.nodeValue.length};
        }
        const parent = last.node.parentNode;
        const index = Array.prototype.indexOf.call(parent.childNodes, last.node);
        return {node: parent, offset: index + 1};
    };

    const point = pointForOffset(offset);
    const pointCodeElement = inlineCodeElementContaining(domLeaf, point.node);
    if (pointCodeElement !== null) {
        const endingRange = ranges.find((range) => (
            range.element === pointCodeElement && range.end === offset
        ));
        const startingRange = ranges.find((range) => (
            range.element === pointCodeElement && range.start === offset
        ));
        const range = endingRange ?? startingRange;
        if (range !== undefined) {
            const parent = range.element.parentNode;
            const index = Array.prototype.indexOf.call(parent.childNodes, range.element);
            return {
                node: parent,
                offset: endingRange !== undefined ? index + 1 : index,
            };
        }
    }
    return point;
}

function offsetWithinLeaf(container, targetNode, targetOffset, excludeLists) {
    const offsetInParent = (parent, childOffset, isLeafRoot) => {
        let sum = 0;
        const children = parent.childNodes;
        const limit = Math.min(childOffset, children.length);
        for (let index = 0; index < limit; index++) {
            const child = children[index];
            if (isLeafRoot && isListElement(child)) {
                continue;
            }
            sum += domNodeVisibleLength(child);
        }
        return sum;
    };

    const walk = (parent, isLeafRoot) => {
        if (targetNode === parent) {
            return offsetInParent(parent, targetOffset, isLeafRoot);
        }
        if (targetNode.nodeType === Node.TEXT_NODE) {
            if (parent === targetNode) {
                return targetOffset;
            }
        }
        let prefix = 0;
        for (const child of parent.childNodes) {
            if (isLeafRoot && isListElement(child)) {
                continue;
            }
            if (isCaretAnchorNode(child)) {
                if (child === targetNode || child.contains(targetNode)) {
                    return prefix;
                }
                continue;
            }
            if (child === targetNode) {
                if (child.nodeType === Node.TEXT_NODE) {
                    return prefix + Math.max(0, Math.min(targetOffset, child.nodeValue.length));
                }
                if (child.nodeType === Node.ELEMENT_NODE && child.tagName === 'BR') {
                    if (isPlaceholderBreak(child)) {
                        return prefix;
                    }
                    return prefix + (targetOffset > 0 ? 1 : 0);
                }
                return prefix + offsetInParent(child, targetOffset, false);
            }
            if (child.contains(targetNode)) {
                return prefix + walk(child, false);
            }
            prefix += domNodeVisibleLength(child);
        }
        return prefix;
    };

    return walk(container, excludeLists);
}

function pairLeaves(root, doc) {
    const modelLeaves = collectModelLeaves(doc);
    const domLeaves = collectDomLeaves(root);
    const pairs = [];
    const count = Math.min(modelLeaves.length, domLeaves.length);
    for (let index = 0; index < count; index++) {
        pairs.push({
            index,
            model: modelLeaves[index],
            dom: domLeaves[index],
        });
    }
    return {modelLeaves, domLeaves, pairs};
}

function findPairByPath(root, doc, path) {
    const key = pathKey(path);
    const {pairs} = pairLeaves(root, doc);
    return pairs.find((pair) => pathKey(pair.model.path) === key) ?? null;
}

export function modelPointToDom(root, doc, anchor) {
    const clamped = normalizeAnchor(doc, anchor);
    if (collectModelLeaves(doc).length === 0) {
        return {node: root, offset: 0};
    }
    const pair = findPairByPath(root, doc, clamped.path);
    if (pair === null) {
        throw new RangeError('The model anchor does not have a rendered DOM leaf.');
    }
    if (pair.dom.kind === 'code') {
        const codeElement = pair.dom.domNode;
        if (clamped.offset === 0 && (codeElement.textContent ?? '') === '') {
            return {node: codeElement, offset: 0};
        }
        const point = domLeafAtOffset({...pair.dom, excludeLists: false}, clamped.offset);
        return point;
    }
    return domLeafAtOffset(pair.dom, clamped.offset, clamped.affinity ?? null);
}

export function domPointToModel(root, doc, node, offset) {
    const {pairs} = pairLeaves(root, doc);
    if (node !== root && node instanceof Element && root.contains(node)
        && !pairs.some((pair) => pair.dom.domNode === node)) {
        const containedPairs = pairs.filter((pair) => node.contains(pair.dom.domNode));
        if (containedPairs.length > 0) {
            const firstPair = containedPairs[0];
            if (offset <= 0) {
                return createAnchor(firstPair.model.path, 0);
            }
            const lastPair = containedPairs[containedPairs.length - 1];
            const children = node.childNodes;
            if (offset >= children.length) {
                return createAnchor(lastPair.model.path, lastPair.model.length);
            }
            for (const pair of containedPairs) {
                let current = pair.dom.domNode;
                while (current !== null && current.parentNode !== node) {
                    current = current.parentNode;
                }
                const childIndex = current === null
                    ? -1
                    : Array.prototype.indexOf.call(children, current);
                if (childIndex >= offset) {
                    return createAnchor(pair.model.path, 0);
                }
            }
            return createAnchor(lastPair.model.path, lastPair.model.length);
        }
    }
    let best = null;
    for (const pair of pairs) {
        const container = pair.dom.domNode;
        if (container === node || container.contains(node)) {
            if (best === null || domDepth(container) > domDepth(best.dom.domNode)) {
                best = pair;
            }
        }
    }
    if (best === null && (node === root || root.contains(node))) {
        const {pairs: allPairs} = pairLeaves(root, doc);
        if (allPairs.length > 0) {
            if (node === root) {
                const childCount = root.childNodes.length;
                if (offset >= childCount) {
                    const lastPair = allPairs[allPairs.length - 1];
                    return createAnchor(lastPair.model.path, lastPair.model.length);
                }
                const targetIndex = Math.max(0, offset);
                for (const pair of allPairs) {
                    let current = pair.dom.domNode;
                    while (current !== null && current.parentNode !== root) {
                        current = current.parentNode;
                    }
                    const blockIndex = current === null
                        ? -1
                        : Array.prototype.indexOf.call(root.childNodes, current);
                    if (blockIndex >= targetIndex) {
                        return createAnchor(pair.model.path, 0);
                    }
                }
                const lastPair = allPairs[allPairs.length - 1];
                return createAnchor(lastPair.model.path, lastPair.model.length);
            }
            const lastPair = allPairs[allPairs.length - 1];
            return createAnchor(lastPair.model.path, lastPair.model.length);
        }
        if (collectModelLeaves(doc).length === 0) {
            return createAnchor(normalizeAnchor(doc, createAnchor([0], 0)).path, 0);
        }
        throw new RangeError('The DOM point is not inside a rendered leaf.');
    }
    if (best === null) {
        throw new RangeError('The DOM point is not inside the editor surface.');
    }
    const rawOffset = offsetWithinLeaf(
        best.dom.domNode,
        node,
        offset,
        best.dom.excludeLists,
    );
    const clamped = Math.max(0, Math.min(rawOffset, best.model.length));
    let affinity = null;
    const codeElement = inlineCodeElementContaining(best.dom, node);
    if (codeElement !== null && best.model.kind === 'inline'
        && inlineCodeRanges(best.model.node.inline ?? []).some((range) => (
            range.start === clamped || range.end === clamped
        ))) {
        affinity = 'inside-code';
    }
    return createAnchor(best.model.path, clamped, affinity);
}

export const anchorToDom = modelPointToDom;
export const domToAnchor = domPointToModel;

export function selectionToDomRange(root, doc, selection) {
    const {start, end} = orderedSelection(doc, selection);
    const startPoint = modelPointToDom(root, doc, start);
    const endPoint = modelPointToDom(root, doc, end);
    const range = document.createRange();
    range.setStart(startPoint.node, startPoint.offset);
    range.setEnd(endPoint.node, endPoint.offset);
    return range;
}

export function domRangeToModel(root, doc, range) {
    const start = domPointToModel(root, doc, range.startContainer, range.startOffset);
    const end = domPointToModel(root, doc, range.endContainer, range.endOffset);
    return {anchor: start, focus: end};
}

export function domSelectionToModel(root, doc, domSelection = window.getSelection()) {
    if (domSelection === null || domSelection.rangeCount === 0
        || domSelection.anchorNode === null || domSelection.focusNode === null) {
        return null;
    }
    return {
        anchor: domPointToModel(root, doc, domSelection.anchorNode, domSelection.anchorOffset),
        focus: domPointToModel(root, doc, domSelection.focusNode, domSelection.focusOffset),
    };
}

export function applySelectionToDom(root, doc, selection, domSelection = window.getSelection()) {
    const anchorPoint = modelPointToDom(root, doc, selection.anchor);
    const focusPoint = modelPointToDom(root, doc, selection.focus);
    domSelection.setBaseAndExtent(
        anchorPoint.node,
        anchorPoint.offset,
        focusPoint.node,
        focusPoint.offset,
    );
}

export {pathKey};
