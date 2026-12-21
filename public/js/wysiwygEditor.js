/**
 * Reusable WYSIWYG markdown editor component and safe renderer.
 *
 * The editor attaches to an existing textarea/input and replaces it visually
 * with a contenteditable surface that shows formatted text while keeping the
 * raw markdown internally and in the original control for forms, validation,
 * drafts, auto-save, and revision handling. Rendering covers the
 * Discord-style markdown subset (bold, italic, underline, strikethrough,
 * spoilers, inline/block code, block quotes, headers, subtext, lists,
 * horizontal rules, and masked links) using DOM nodes only; raw HTML is never
 * interpreted. Importing this module has no side effects.
 */

const INLINE_ESCAPABLE = new Set([
    '\\', '`', '*', '_', '~', '|', '>', '#', '-', '+', '.', '!', '[', ']', '(', ')', '{', '}',
]);

const LIST_ITEM_PATTERN = /^( *)([-*]|\d+\.) +(.*)$/;
const HEADING_PATTERN = /^ {0,3}(#{1,3}) +(.*)$/;
const SUBTEXT_PATTERN = /^ {0,3}-# +(.*)$/;
const QUOTE_PATTERN = /^ {0,3}>/;
const MULTILINE_QUOTE_PATTERN = /^ {0,3}>>> ?/;
const FENCE_PATTERN = /^ {0,3}(`{3,})(.*)$/;
const CLOSING_FENCE_PATTERN = /^ {0,3}(`{3,})[ \t]*$/;
const HR_PATTERN = /^ {0,3}---[ \t]*$/;
const MAX_BLOCKQUOTE_DEPTH = 8;
const PLACEHOLDER_ATTRIBUTE = 'data-wysiwyg-placeholder';
const ZERO_WIDTH_SPACE = '\u200b';

const editorInstances = new WeakMap();
const textNodeSourceMetadata = new WeakMap();
let surfaceIdCounter = 0;

const TOOLBAR_COMMANDS = [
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
];
const INLINE_FORMAT_COMMANDS = new Set([
    'bold', 'italic', 'underline', 'strikethrough', 'spoiler', 'inline-code',
]);
const BLOCK_FORMAT_COMMANDS = new Set([
    'blockquote', 'code-block', 'bullet-list', 'ordered-list', 'heading',
]);

function makeElement(tag, className = '') {
    const node = document.createElement(tag);
    if (className !== null && className !== undefined && className !== '') {
        node.className = className;
    }
    return node;
}

function isWhitespace(character) {
    return character === undefined || /\s/.test(character);
}

function isAlphaNumeric(character) {
    return character !== undefined && /[\p{L}\p{N}]/u.test(character);
}

function appendText(stack, value) {
    if (value === '') {
        return;
    }
    stack[stack.length - 1].nodes.push(document.createTextNode(value));
}

function substituteArrows(text) {
    return text.replace(/<->|->|<-/g, (match) => {
        if (match === '<->') {
            return '↔';
        }
        return match === '->' ? '→' : '←';
    });
}

function findBacktickClose(text, from, runLength) {
    let position = from;
    while (position < text.length) {
        const index = text.indexOf('`', position);
        if (index === -1) {
            return -1;
        }
        let run = 1;
        while (text[index + run] === '`') {
            run++;
        }
        let backslashes = 0;
        for (let cursor = index - 1; cursor >= 0 && text[cursor] === '\\'; cursor--) {
            backslashes++;
        }
        if (backslashes % 2 === 1) {
            position = index + run;
            continue;
        }
        if (run === runLength) {
            return index;
        }
        position = index + run;
    }
    return -1;
}

function findMatchingDelimiter(text, start, open, close) {
    let depth = 0;
    for (let index = start; index < text.length; index++) {
        const character = text[index];
        if (character === '\\' && index + 1 < text.length) {
            index++;
            continue;
        }
        if (character === open) {
            depth++;
        } else if (character === close) {
            depth--;
            if (depth === 0) {
                return index;
            }
        }
    }
    return -1;
}

function isSafeLinkUrl(url) {
    if (url === '' || /[\u0000-\u001f\u007f-\u009f]/.test(url)) {
        return false;
    }
    return /^(?:https?:\/\/|mailto:)/i.test(url);
}

function tryParseLinkAt(text, start, depth) {
    if (depth >= 4) {
        return null;
    }
    const closeBracket = findMatchingDelimiter(text, start, '[', ']');
    if (closeBracket === -1 || text[closeBracket + 1] !== '(') {
        return null;
    }
    const closeParen = findMatchingDelimiter(text, closeBracket + 1, '(', ')');
    if (closeParen === -1) {
        return null;
    }
    const label = text.slice(start + 1, closeBracket);
    const url = text.slice(closeBracket + 2, closeParen).trim();
    if (label.trim() === '' || !isSafeLinkUrl(url)) {
        return null;
    }
    return {
        token: {
            type: 'link',
            url,
            children: parseInlineToNodes(label, depth + 1),
        },
        next: closeParen + 1,
    };
}

function tokenizeInline(text, depth = 0) {
    const tokens = [];
    let buffer = '';
    let bufferSource = '';
    let index = 0;

    const flushBuffer = () => {
        if (buffer !== '') {
            tokens.push({type: 'text', value: buffer, source: bufferSource});
            buffer = '';
            bufferSource = '';
        }
    };

    while (index < text.length) {
        const character = text[index];

        if (character === '\\') {
            const next = text[index + 1];
            if (next !== undefined && INLINE_ESCAPABLE.has(next)) {
                buffer += next;
                bufferSource += `\\${next}`;
                index += 2;
            } else {
                buffer += '\\';
                bufferSource += '\\';
                index += 1;
            }
            continue;
        }

        if (character === '`') {
            let run = 1;
            while (text[index + run] === '`') {
                run++;
            }
            const close = findBacktickClose(text, index + run, run);
            if (close === -1) {
                const literal = '`'.repeat(run);
                buffer += literal;
                bufferSource += literal;
                index += run;
                continue;
            }
            flushBuffer();
            let content = text.slice(index + run, close);
            if (run === 1 && content.startsWith(' ') && content.endsWith(' ') && content.trim() !== '') {
                content = content.slice(1, -1);
            }
            tokens.push({type: 'code', content, markerLength: run});
            index = close + run;
            continue;
        }

        if (character === '*' || character === '_') {
            let run = 1;
            while (text[index + run] === character) {
                run++;
            }
            flushBuffer();
            tokens.push({
                type: 'delim',
                char: character,
                length: run,
                prevChar: index > 0 ? text[index - 1] : undefined,
                nextChar: index + run < text.length ? text[index + run] : undefined,
            });
            index += run;
            continue;
        }

        if (character === '~' || character === '|') {
            let run = 1;
            while (text[index + run] === character) {
                run++;
            }
            if (run === 2) {
                flushBuffer();
                tokens.push({
                    type: 'delim',
                    char: character,
                    length: 2,
                    prevChar: index > 0 ? text[index - 1] : undefined,
                    nextChar: index + 2 < text.length ? text[index + 2] : undefined,
                });
            } else {
                const literal = character.repeat(run);
                buffer += literal;
                bufferSource += literal;
            }
            index += run;
            continue;
        }

        if (character === '[') {
            const link = tryParseLinkAt(text, index, depth);
            if (link !== null) {
                flushBuffer();
                tokens.push(link.token);
                index = link.next;
                continue;
            }
        }

        buffer += character;
        bufferSource += character;
        index += 1;
    }

    flushBuffer();
    return tokens;
}

function canConsumeDeeper(stack, remaining, char) {
    let left = remaining;
    for (let index = stack.length - 2; index >= 1 && left > 0; index--) {
        const frame = stack[index];
        if (frame.char !== char) {
            break;
        }
        const need = frame.marker.length;
        if (left < need) {
            return false;
        }
        left -= need;
    }
    return left === 0;
}

function wrapInlineFrame(frame) {
    let tag = 'span';
    let className = '';
    let marker = frame.marker;
    if (frame.char === '*') {
        tag = frame.marker === '**' ? 'strong' : 'em';
        marker = frame.marker;
    } else if (frame.char === '_') {
        if (frame.marker === '__') {
            tag = 'u';
        } else {
            tag = 'em';
        }
        marker = frame.marker;
    } else if (frame.char === '~') {
        tag = 's';
        marker = '~~';
    } else if (frame.char === '|') {
        className = 'wysiwyg-spoiler';
        marker = '||';
    }
    const element = makeElement(tag, className);
    element.setAttribute('data-md-marker', marker);
    if (className === 'wysiwyg-spoiler') {
        element.setAttribute('tabindex', '0');
    }
    for (const node of frame.nodes) {
        element.append(node);
    }
    return element;
}

function processDelimiter(token, stack) {
    const {char, prevChar, nextChar} = token;
    let remaining = token.length;

    if (char === '*' && remaining === 2
        && prevChar !== undefined && !isWhitespace(prevChar)
        && nextChar !== undefined && !isWhitespace(nextChar)
        && stack.length >= 3) {
        const top = stack[stack.length - 1];
        const below = stack[stack.length - 2];
        if (top.char === '*' && top.marker === '*' && top.nodes.length > 0
            && below.char === '*' && below.marker === '**' && below.nodes.length === 0) {
            stack.pop();
            stack.pop();
            const strongFrame = {char: '*', marker: '**', nodes: top.nodes};
            stack.push({
                char: '*',
                marker: '*',
                nodes: [wrapInlineFrame(strongFrame)],
            });
            return;
        }
    }

    while (remaining > 0 && stack.length > 1) {
        const top = stack[stack.length - 1];
        if (top.char !== char) {
            break;
        }
        const need = top.marker.length;
        if (remaining < need) {
            break;
        }
        if (prevChar === undefined || isWhitespace(prevChar)) {
            break;
        }
        if (top.nodes.length === 0) {
            break;
        }
        if (need === 1 && remaining > 1) {
            const deeperFits = canConsumeDeeper(stack, remaining - 1, char);
            const leftoverCanOpen = nextChar !== undefined && !isWhitespace(nextChar);
            if (!deeperFits && leftoverCanOpen && remaining < 3) {
                break;
            }
        }
        remaining -= need;
        stack.pop();
        stack[stack.length - 1].nodes.push(wrapInlineFrame(top));
    }

    if (remaining === 0) {
        return;
    }

    const canOpen = nextChar !== undefined && !isWhitespace(nextChar);
    const underscoreBlocked = char === '_' && remaining < 2 && isAlphaNumeric(prevChar);
    if (canOpen && !underscoreBlocked) {
        let left = remaining;
        if (char === '*' || char === '_') {
            while (left >= 2) {
                stack.push({char, marker: char + char, nodes: []});
                left -= 2;
            }
            if (left === 1) {
                stack.push({char, marker: char, nodes: []});
                left = 0;
            }
        } else if (left === 2) {
            stack.push({char, marker: char + char, nodes: []});
            left = 0;
        }
        if (left > 0) {
            appendText(stack, char.repeat(left));
        }
        return;
    }
    appendText(stack, char.repeat(remaining));
}

function buildTextSourceMetadata(source) {
    const chars = [];
    const sourcePieces = [];
    let index = 0;
    while (index < source.length) {
        if (source[index] === '\\' && index + 1 < source.length
            && INLINE_ESCAPABLE.has(source[index + 1])) {
            chars.push(source[index + 1]);
            sourcePieces.push(source.slice(index, index + 2));
            index += 2;
        } else {
            chars.push(source[index]);
            sourcePieces.push(source[index]);
            index += 1;
        }
    }
    const raw = chars.join('');
    let rendered = '';
    const pieces = [];
    let cursor = 0;
    for (const match of raw.matchAll(/<->|->|<-/g)) {
        const start = match.index;
        for (let position = cursor; position < start; position++) {
            rendered += raw[position];
            pieces.push(sourcePieces[position]);
        }
        const replacement = match[0] === '<->' ? '↔' : (match[0] === '->' ? '→' : '←');
        rendered += replacement;
        let sourcePiece = '';
        for (let position = start; position < start + match[0].length; position++) {
            sourcePiece += sourcePieces[position];
        }
        pieces.push(sourcePiece);
        cursor = start + match[0].length;
    }
    for (let position = cursor; position < raw.length; position++) {
        rendered += raw[position];
        pieces.push(sourcePieces[position]);
    }
    return {rendered, source, pieces};
}

function selectionOffsetInTextNode(node, strippedLength) {
    const selection = window.getSelection();
    if (selection === null || selection.rangeCount === 0) {
        return null;
    }
    const range = selection.getRangeAt(0);
    if (!range.collapsed || range.startContainer !== node) {
        return null;
    }
    const raw = node.nodeValue ?? '';
    let offset = range.startOffset;
    if (raw.includes(ZERO_WIDTH_SPACE)) {
        offset = raw.slice(0, offset).replaceAll(ZERO_WIDTH_SPACE, '').length;
    }
    return Math.max(0, Math.min(offset, strippedLength));
}

function refreshTextNodeSourceMetadata(root) {
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    const nodes = [];
    while (walker.nextNode()) {
        if (textNodeSourceMetadata.has(walker.currentNode)) {
            nodes.push(walker.currentNode);
        }
    }
    for (const node of nodes) {
        const metadata = textNodeSourceMetadata.get(node);
        const current = (node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
        const oldRendered = metadata.rendered;
        if (current === oldRendered || current.startsWith(oldRendered)
            || current.endsWith(oldRendered) || current.includes(oldRendered)) {
            continue;
        }
        const caretOffset = selectionOffsetInTextNode(node, current.length);
        let prefix = null;
        let suffix = null;
        if (caretOffset !== null && current.length > oldRendered.length) {
            const insertedLength = current.length - oldRendered.length;
            const candidate = caretOffset - insertedLength;
            if (candidate >= 0 && candidate <= oldRendered.length
                && current.slice(0, candidate) === oldRendered.slice(0, candidate)
                && current.slice(caretOffset) === oldRendered.slice(candidate)) {
                prefix = candidate;
                suffix = oldRendered.length - candidate;
            }
        } else if (caretOffset !== null && current.length < oldRendered.length) {
            const removedLength = oldRendered.length - current.length;
            const candidate = caretOffset;
            if (candidate >= 0 && candidate <= current.length
                && current.slice(0, candidate) === oldRendered.slice(0, candidate)
                && current.slice(candidate) === oldRendered.slice(candidate + removedLength)) {
                prefix = candidate;
                suffix = current.length - candidate;
            }
        }
        if (prefix === null) {
            prefix = 0;
            const minimumLength = Math.min(oldRendered.length, current.length);
            while (prefix < minimumLength && oldRendered[prefix] === current[prefix]) {
                prefix++;
            }
            suffix = 0;
            while (suffix < oldRendered.length - prefix && suffix < current.length - prefix
                && oldRendered[oldRendered.length - 1 - suffix] === current[current.length - 1 - suffix]) {
                suffix++;
            }
        }
        const oldPieces = metadata.pieces ?? buildTextSourceMetadata(metadata.source).pieces;
        const prefixPieces = oldPieces.slice(0, prefix);
        const suffixPieces = oldPieces.slice(oldRendered.length - suffix);
        const insertedText = current.slice(prefix, current.length - suffix);
        const insertedPieces = insertedText === ''
            ? []
            : insertedText.split('');
        const newPieces = [...prefixPieces, ...insertedPieces, ...suffixPieces];
        textNodeSourceMetadata.set(node, {
            rendered: current,
            source: newPieces.join(''),
            pieces: newPieces,
        });
    }
}

function sliceTextSourceMetadata(metadata, start, end) {
    const rendered = metadata.rendered;
    const pieces = metadata.pieces ?? buildTextSourceMetadata(metadata.source).pieces;
    if (!Array.isArray(pieces) || pieces.length !== rendered.length
        || start < 0 || end > rendered.length || end < start) {
        return null;
    }
    const slicePieces = pieces.slice(start, end);
    return {
        rendered: rendered.slice(start, end),
        source: slicePieces.join(''),
        pieces: slicePieces,
    };
}

function strippedTextOffset(value, rawOffset) {
    const prefix = value.slice(0, rawOffset);
    return prefix.includes(ZERO_WIDTH_SPACE)
        ? prefix.replaceAll(ZERO_WIDTH_SPACE, '').length
        : rawOffset;
}

function collectRangeTextMetadataEntries(range) {
    const entries = [];
    if (range === null || range.collapsed) {
        return entries;
    }
    let root = range.commonAncestorContainer;
    if (root !== null && root.nodeType === Node.TEXT_NODE) {
        root = root.parentNode;
    }
    if (!(root instanceof Node)) {
        return entries;
    }
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const node = walker.currentNode;
        const rawValue = node.nodeValue ?? '';
        if (rawValue === '') {
            continue;
        }
        const nodeRange = document.createRange();
        nodeRange.setStart(node, 0);
        nodeRange.setEnd(node, rawValue.length);
        const overlap = intersectRanges(range, nodeRange);
        if (overlap === null) {
            continue;
        }
        const start = overlap.startContainer === node ? overlap.startOffset : 0;
        const end = overlap.endContainer === node ? overlap.endOffset : rawValue.length;
        if (end <= start) {
            continue;
        }
        const rawSlice = rawValue.slice(start, end);
        if (rawSlice === '') {
            continue;
        }
        const metadata = textNodeSourceMetadata.get(node) ?? null;
        let metaSlice = null;
        if (metadata !== null) {
            metaSlice = sliceTextSourceMetadata(
                metadata,
                strippedTextOffset(rawValue, start),
                strippedTextOffset(rawValue, end),
            );
        }
        entries.push({node, start, end, rawSlice, metadata, metaSlice});
    }
    return entries;
}

function applyFragmentTextMetadata(fragment, entries) {
    const textNodes = [];
    const walker = document.createTreeWalker(fragment, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        textNodes.push(walker.currentNode);
    }
    let entryIndex = 0;
    for (const target of textNodes) {
        const value = target.nodeValue ?? '';
        if (value === '') {
            continue;
        }
        let matchedIndex = -1;
        for (let index = entryIndex; index < entries.length; index++) {
            if (entries[index].rawSlice === value) {
                matchedIndex = index;
                break;
            }
        }
        if (matchedIndex === -1) {
            continue;
        }
        const entry = entries[matchedIndex];
        entryIndex = matchedIndex + 1;
        if (entry.metaSlice === null) {
            continue;
        }
        const targetStripped = value.replaceAll(ZERO_WIDTH_SPACE, '');
        if (targetStripped !== entry.metaSlice.rendered) {
            continue;
        }
        textNodeSourceMetadata.set(target, {
            rendered: entry.metaSlice.rendered,
            source: entry.metaSlice.source,
            pieces: [...entry.metaSlice.pieces],
        });
    }
}

function cloneRangeContentsPreservingMetadata(range) {
    const entries = collectRangeTextMetadataEntries(range);
    const fragment = range.cloneContents();
    applyFragmentTextMetadata(fragment, entries);
    return fragment;
}

function extractRangeContentsPreservingMetadata(range) {
    const entries = collectRangeTextMetadataEntries(range);
    const fragment = range.extractContents();
    applyFragmentTextMetadata(fragment, entries);
    for (const entry of entries) {
        if (entry.metadata === null || !entry.node.isConnected) {
            continue;
        }
        const currentValue = (entry.node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
        if (currentValue === entry.metadata.rendered) {
            continue;
        }
        let updated = null;
        if (entry.metadata.rendered.startsWith(currentValue)) {
            updated = sliceTextSourceMetadata(entry.metadata, 0, currentValue.length);
        } else if (entry.metadata.rendered.endsWith(currentValue)) {
            updated = sliceTextSourceMetadata(
                entry.metadata,
                entry.metadata.rendered.length - currentValue.length,
                entry.metadata.rendered.length,
            );
        }
        if (updated !== null) {
            textNodeSourceMetadata.set(entry.node, updated);
        }
    }
    return fragment;
}

function copyTextNodeMetadataTree(source, target) {
    if (!(source instanceof Node) || !(target instanceof Node)) {
        return;
    }
    if (source.nodeType === Node.TEXT_NODE && target.nodeType === Node.TEXT_NODE) {
        const metadata = textNodeSourceMetadata.get(source);
        if (metadata !== undefined) {
            textNodeSourceMetadata.set(target, {
                rendered: metadata.rendered,
                source: metadata.source,
                pieces: [...(metadata.pieces ?? buildTextSourceMetadata(metadata.source).pieces)],
            });
        }
        return;
    }
    const sourceNodes = [];
    const targetNodes = [];
    const sourceWalker = document.createTreeWalker(source, NodeFilter.SHOW_TEXT);
    while (sourceWalker.nextNode()) {
        sourceNodes.push(sourceWalker.currentNode);
    }
    const targetWalker = document.createTreeWalker(target, NodeFilter.SHOW_TEXT);
    while (targetWalker.nextNode()) {
        targetNodes.push(targetWalker.currentNode);
    }
    if (sourceNodes.length !== targetNodes.length) {
        return;
    }
    for (let index = 0; index < sourceNodes.length; index++) {
        const metadata = textNodeSourceMetadata.get(sourceNodes[index]);
        if (metadata === undefined) {
            continue;
        }
        textNodeSourceMetadata.set(targetNodes[index], {
            rendered: metadata.rendered,
            source: metadata.source,
            pieces: [...(metadata.pieces ?? buildTextSourceMetadata(metadata.source).pieces)],
        });
    }
}

function parseInlineToNodes(text, depth = 0) {
    const tokens = tokenizeInline(text, depth);
    const root = {char: null, marker: null, nodes: []};
    const stack = [root];

    for (const token of tokens) {
        if (token.type === 'text') {
            let value = substituteArrows(token.value);
            const node = document.createTextNode(value);
            if (token.source !== undefined && token.source.includes('\\')) {
                const metadata = buildTextSourceMetadata(token.source);
                value = metadata.rendered;
                node.nodeValue = value;
                textNodeSourceMetadata.set(node, metadata);
            }
            stack[stack.length - 1].nodes.push(node);
            continue;
        }
        if (token.type === 'code') {
            const className = token.markerLength >= 3 ? 'wysiwyg-code-block' : 'wysiwyg-inline-code';
            const code = makeElement('code', className);
            code.textContent = token.content;
            if (token.markerLength < 3) {
                code.setAttribute('data-md-marker', '`'.repeat(token.markerLength));
            }
            stack[stack.length - 1].nodes.push(code);
            continue;
        }
        if (token.type === 'link') {
            const anchor = makeElement('a', 'wysiwyg-link');
            anchor.setAttribute('href', token.url);
            anchor.setAttribute('target', '_blank');
            anchor.setAttribute('rel', 'noopener noreferrer');
            for (const child of token.children) {
                anchor.append(child);
            }
            stack[stack.length - 1].nodes.push(anchor);
            continue;
        }
        processDelimiter(token, stack);
    }

    while (stack.length > 1) {
        const frame = stack.pop();
        const parent = stack[stack.length - 1];
        parent.nodes.push(document.createTextNode(frame.marker));
        for (const node of frame.nodes) {
            parent.nodes.push(node);
        }
    }

    return root.nodes;
}

function appendInlineNodes(parent, text) {
    for (const node of parseInlineToNodes(text)) {
        parent.append(node);
    }
}

function trailingBackslashCount(line) {
    let count = 0;
    for (let index = line.length - 1; index >= 0 && line[index] === '\\'; index--) {
        count++;
    }
    return count;
}

function lineEndsWithHardBreak(line, hasNewlineAfter = true) {
    return hasNewlineAfter && trailingBackslashCount(line) % 2 === 1;
}

function decodeInlineSourceLine(line, hasNewlineAfter) {
    if (lineEndsWithHardBreak(line, hasNewlineAfter)) {
        return {content: line.slice(0, -1), hardBreak: true};
    }
    return {content: line, hardBreak: false};
}

function joinInlineSourceLines(lines) {
    const contents = [];
    for (let index = 0; index < lines.length; index++) {
        const {content} = decodeInlineSourceLine(lines[index], index < lines.length - 1);
        contents.push(content);
    }
    return contents.join('\n');
}

function createParagraph(lines) {
    const paragraph = makeElement('p', 'wysiwyg-paragraph');
    appendInlineNodes(paragraph, joinInlineSourceLines(lines));
    return paragraph;
}

function createHeading(level, content) {
    const heading = makeElement('p', `wysiwyg-heading wysiwyg-heading--${level}`);
    heading.setAttribute('role', 'heading');
    heading.setAttribute('aria-level', String(level));
    appendInlineNodes(heading, content);
    return heading;
}

function createSubtext(content) {
    const subtext = makeElement('p', 'wysiwyg-subtext');
    appendInlineNodes(subtext, content);
    return subtext;
}

function createHorizontalRule() {
    return makeElement('hr', 'wysiwyg-hr');
}

function createCodeBlock(content, language) {
    const pre = makeElement('pre', 'wysiwyg-code-block');
    if (language !== '') {
        pre.setAttribute('data-language', language);
    }
    const code = makeElement('code');
    code.textContent = content;
    pre.append(code);
    return pre;
}

function createBlockquote(content, depth) {
    const quote = makeElement('blockquote', 'wysiwyg-blockquote');
    for (const node of parseBlocks(content, depth)) {
        quote.append(node);
    }
    return quote;
}

function findClosingBackticks(text, from, minimumLength) {
    let position = from;
    while (position < text.length) {
        const start = text.indexOf('`', position);
        if (start === -1) {
            return null;
        }
        let run = 1;
        while (text[start + run] === '`') {
            run++;
        }
        if (run >= minimumLength) {
            return {start, run};
        }
        position = start + run;
    }
    return null;
}

function tryParseFence(lines, start) {
    const line = lines[start];
    const opening = FENCE_PATTERN.exec(line);
    if (opening === null) {
        return null;
    }
    const fenceLength = opening[1].length;
    const rest = opening[2];

    const sameLine = findClosingBackticks(rest, 0, fenceLength);
    if (sameLine !== null) {
        if (rest.slice(sameLine.start + sameLine.run).trim() !== '') {
            return null;
        }
        const content = rest.slice(0, sameLine.start);
        return {node: createCodeBlock(content, ''), next: start + 1};
    }
    if (rest.includes('`')) {
        return null;
    }

    const language = rest.trim();
    for (let index = start + 1; index < lines.length; index++) {
        const closing = CLOSING_FENCE_PATTERN.exec(lines[index]);
        if (closing !== null && closing[1].length >= fenceLength) {
            const content = lines.slice(start + 1, index).join('\n');
            return {node: createCodeBlock(content, language), next: index + 1};
        }
    }
    return null;
}

function tryParseQuote(lines, start, depth) {
    const line = lines[start];
    if (!QUOTE_PATTERN.test(line)) {
        return null;
    }
    if (/^ {0,3}>>>/.test(line)) {
        const first = line.replace(MULTILINE_QUOTE_PATTERN, '');
        const content = [first, ...lines.slice(start + 1)].join('\n');
        return {node: createBlockquote(content, depth + 1), next: lines.length};
    }
    const contentLines = [];
    let index = start;
    while (index < lines.length && QUOTE_PATTERN.test(lines[index])) {
        contentLines.push(lines[index].replace(/^ {0,3}> ?/, ''));
        index++;
    }
    return {node: createBlockquote(contentLines.join('\n'), depth + 1), next: index};
}

function parseList(lines, start) {
    const resultNodes = [];
    const stack = [];
    let index = start;

    while (index < lines.length) {
        const match = LIST_ITEM_PATTERN.exec(lines[index]);
        if (match === null) {
            break;
        }
        const indent = match[1].length;
        const marker = match[2];
        const type = marker === '-' || marker === '*' ? 'ul' : 'ol';
        const contentLines = [match[3]];
        index++;

        while (index < lines.length) {
            const next = lines[index];
            if (LIST_ITEM_PATTERN.test(next)) {
                break;
            }
            const nextIndent = (/^ */.exec(next)?.[0].length ?? 0);
            if (next.trim() === '') {
                if (nextIndent > indent) {
                    contentLines.push('');
                    index++;
                    continue;
                }
                break;
            }
            if (nextIndent <= indent) {
                break;
            }
            contentLines.push(next.slice(Math.min(nextIndent, indent + 2)));
            index++;
        }

        while (stack.length > 0 && indent < stack[stack.length - 1].indent) {
            stack.pop();
        }
        let frame = stack[stack.length - 1];
        if (frame === undefined || indent > frame.indent) {
            const list = makeElement(type, 'wysiwyg-list');
            if (frame !== undefined && frame.lastItem !== null) {
                frame.lastItem.append(list);
            } else {
                resultNodes.push(list);
            }
            frame = {indent, type, list, lastItem: null};
            stack.push(frame);
        } else if (frame.type !== type) {
            const parentFrame = stack.length > 1 ? stack[stack.length - 2] : null;
            const list = makeElement(type, 'wysiwyg-list');
            if (parentFrame !== null && parentFrame.lastItem !== null) {
                parentFrame.lastItem.append(list);
            } else {
                resultNodes.push(list);
            }
            frame = {indent, type, list, lastItem: null};
            stack[stack.length - 1] = frame;
        }

        const item = makeElement('li');
        appendInlineNodes(item, joinInlineSourceLines(contentLines));
        frame.list.append(item);
        frame.lastItem = item;
    }

    return {nodes: resultNodes, next: index};
}

function isBlockStart(lines, index, depth) {
    const line = lines[index];
    if (line.trim() === '') {
        return true;
    }
    if ((depth < MAX_BLOCKQUOTE_DEPTH && QUOTE_PATTERN.test(line))
        || HEADING_PATTERN.test(line)
        || SUBTEXT_PATTERN.test(line)
        || HR_PATTERN.test(line)) {
        return true;
    }
    if (LIST_ITEM_PATTERN.test(line)) {
        return true;
    }
    return tryParseFence(lines, index) !== null;
}

function normalizeAllBlankRawValue(value) {
    const original = String(value ?? '');
    const normalized = original.replace(/\r\n?/g, '\n');
    const lines = normalized.split('\n');
    if (!lines.every((line) => line.trim() === '')) {
        return original;
    }
    if (!lines.every((line) => line === '')) {
        return '';
    }
    const newlineCount = lines.length - 1;
    if (newlineCount % 2 === 0) {
        return normalized;
    }
    const paragraphCount = Math.floor(newlineCount / 2) + 1;
    return '\n\n'.repeat(paragraphCount - 1);
}

function parseBlocks(text, depth = 0) {
    const lines = text.split('\n');
    const nodes = [];
    if (!lines.some((line) => line.trim() !== '')) {
        const onlyNewlines = lines.every((line) => line === '');
        const newlineCount = lines.length - 1;
        if (onlyNewlines && newlineCount >= 2 && newlineCount % 2 === 0) {
            const emptyCount = newlineCount / 2 + 1;
            for (let count = 0; count < emptyCount; count++) {
                nodes.push(createParagraph(['']));
            }
        }
        return nodes;
    }
    let index = 0;
    let leadingBlankCount = 0;
    while (leadingBlankCount < lines.length && lines[leadingBlankCount].trim() === '') {
        leadingBlankCount++;
    }
    if (leadingBlankCount >= 2 && leadingBlankCount % 2 === 0) {
        const leadingEmptyCount = leadingBlankCount / 2;
        for (let count = 0; count < leadingEmptyCount; count++) {
            nodes.push(createParagraph(['']));
        }
        index = leadingBlankCount;
    }

    while (index < lines.length) {
        const line = lines[index];
        if (line.trim() === '') {
            let nextNonBlank = index;
            while (nextNonBlank < lines.length && lines[nextNonBlank].trim() === '') {
                nextNonBlank++;
            }
            if (nextNonBlank >= lines.length) {
                const trailingEmptyCount = Math.floor((nextNonBlank - index) / 2);
                for (let count = 0; count < trailingEmptyCount; count++) {
                    nodes.push(createParagraph(['']));
                }
                index = nextNonBlank;
                continue;
            }
            if (index > 0 || nodes.length > 0) {
                const emptyCount = Math.floor((nextNonBlank - index - 1) / 2);
                for (let count = 0; count < emptyCount; count++) {
                    nodes.push(createParagraph(['']));
                }
                index = nextNonBlank;
                continue;
            }
            const leadingLineBreak = nextNonBlank < lines.length
                && !isBlockStart(lines, nextNonBlank, depth);
            if (!leadingLineBreak) {
                index++;
                continue;
            }
        }

        const fence = tryParseFence(lines, index);
        if (fence !== null) {
            nodes.push(fence.node);
            index = fence.next;
            continue;
        }

        if (depth < MAX_BLOCKQUOTE_DEPTH) {
            const quote = tryParseQuote(lines, index, depth);
            if (quote !== null) {
                nodes.push(quote.node);
                index = quote.next;
                continue;
            }
        }

        const heading = HEADING_PATTERN.exec(line);
        if (heading !== null) {
            nodes.push(createHeading(heading[1].length, heading[2]));
            index++;
            continue;
        }

        const subtext = SUBTEXT_PATTERN.exec(line);
        if (subtext !== null) {
            nodes.push(createSubtext(subtext[1]));
            index++;
            continue;
        }

        if (HR_PATTERN.test(line)) {
            nodes.push(createHorizontalRule());
            index++;
            continue;
        }

        if (LIST_ITEM_PATTERN.test(line)) {
            const list = parseList(lines, index);
            nodes.push(...list.nodes);
            index = list.next;
            continue;
        }

        const paragraphLines = [];
        let previousHardBreak = false;
        let lastLineHardBreak = false;
        if (index === 0 && line.trim() === '') {
            while (index < lines.length && lines[index].trim() === '') {
                paragraphLines.push('');
                index++;
            }
        }
        while (index < lines.length) {
            if (lines[index].trim() === '') {
                if (index === lines.length - 1 && paragraphLines.length > 0) {
                    paragraphLines.push('');
                    lastLineHardBreak = false;
                    index++;
                }
                break;
            }
            if (paragraphLines.length > 0 && !previousHardBreak
                && isBlockStart(lines, index, depth)) {
                break;
            }
            paragraphLines.push(lines[index]);
            previousHardBreak = lineEndsWithHardBreak(lines[index], index < lines.length - 1);
            lastLineHardBreak = previousHardBreak;
            index++;
        }
        if (lastLineHardBreak) {
            paragraphLines.push('');
        }
        nodes.push(createParagraph(paragraphLines));
    }

    return nodes;
}

/**
 * Renders a Discord-style markdown subset into a safe DocumentFragment.
 *
 * @param {*} source
 * @returns {DocumentFragment}
 */
export function renderMarkdown(source) {
    const text = String(source ?? '').replace(/\r\n?/g, '\n');
    const fragment = document.createDocumentFragment();
    for (const node of parseBlocks(text)) {
        fragment.append(node);
    }
    return fragment;
}

/* ------------------------------------------------------------------ */
/* Markdown serialization from the editable DOM                        */
/* ------------------------------------------------------------------ */

function escapeLineStart(line) {
    const match = /^( {0,3})(#{1,3} +|>|-# +|[-+] +|---\s*$)/.exec(line);
    if (match !== null) {
        const rest = line.slice(match[1].length);
        return `${match[1]}\\${rest}`;
    }
    const ordered = /^( {0,3})(\d+)\.( +)/.exec(line);
    if (ordered !== null) {
        return `${ordered[1]}${ordered[2]}\\.${ordered[3]}${line.slice(ordered[0].length)}`;
    }
    return line;
}

function escapeInlineText(text, forcedChars = null) {
    const withoutZeroWidth = text.replaceAll(ZERO_WIDTH_SPACE, '');
    return withoutZeroWidth.split('\n').map((line) => {
        let escaped = '';
        for (let index = 0; index < line.length; index++) {
            const character = line[index];
            const previous = line[index - 1];
            const next = line[index + 1];
            if (character === '\\') {
                escaped += '\\\\';
            } else if (character === '*' || character === '`' || character === '[' || character === ']') {
                escaped += `\\${character}`;
            } else if (character === '_') {
                const intraword = isAlphaNumeric(previous) && isAlphaNumeric(next);
                escaped += intraword ? '_' : '\\_';
            } else if ((character === '~' || character === '|')
                && ((forcedChars !== null && forcedChars.has(character))
                    || previous === character || next === character)) {
                escaped += `\\${character}`;
            } else {
                escaped += character;
            }
        }
        return escapeLineStart(escaped);
    }).join('\n');
}

function serializeCodeSpan(content) {
    const clean = content.replaceAll(ZERO_WIDTH_SPACE, '');
    if (clean === '') {
        return '';
    }
    let longestRun = 0;
    for (const match of clean.matchAll(/`+/g)) {
        longestRun = Math.max(longestRun, match[0].length);
    }
    let fenceLength = Math.max(1, longestRun + 1);
    if (fenceLength === 1 && (clean.startsWith(' ') || clean.endsWith(' '))) {
        fenceLength = 2;
    }
    const fence = '`'.repeat(fenceLength);
    return `${fence}${clean}${fence}`;
}

function inlineCodeFence(node) {
    const clean = (node.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
    if (clean === '') {
        return '';
    }
    const span = serializeCodeSpan(clean);
    const fenceLength = Math.max(0, (span.length - clean.length) / 2);
    return '`'.repeat(fenceLength);
}

function serializeTextNodeSource(node) {
    const value = (node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
    const metadata = textNodeSourceMetadata.get(node);
    if (metadata === undefined) {
        return value;
    }
    const {rendered, source} = metadata;
    if (value === rendered) {
        return source;
    }
    if (value.startsWith(rendered)) {
        return `${source}${value.slice(rendered.length)}`;
    }
    if (value.endsWith(rendered)) {
        return `${value.slice(0, value.length - rendered.length)}${source}`;
    }
    const index = value.indexOf(rendered);
    if (index !== -1) {
        return `${value.slice(0, index)}${source}${value.slice(index + rendered.length)}`;
    }
    return value;
}

function nextSerializedInlineSibling(node) {
    let sibling = node.nextSibling;
    while (sibling !== null && sibling.nodeType === Node.TEXT_NODE
        && (sibling.nodeValue ?? '') === '') {
        sibling = sibling.nextSibling;
    }
    return sibling;
}

function previousSerializedInlineSibling(node) {
    let sibling = node.previousSibling;
    while (sibling !== null && sibling.nodeType === Node.TEXT_NODE
        && (sibling.nodeValue ?? '') === '') {
        sibling = sibling.previousSibling;
    }
    return sibling;
}

function previousSiblingEndsWithWordCharacter(node) {
    const previous = previousSerializedInlineSibling(node);
    if (previous === null || previous.nodeType !== Node.TEXT_NODE) {
        return false;
    }
    const value = previous.nodeValue ?? '';
    return value !== '' && /[\p{L}\p{N}_]$/u.test(value);
}

function inlineNodeStartsWithStarMarker(node) {
    if (!(node instanceof Element)) {
        return false;
    }
    const tag = node.tagName;
    if (tag === 'STRONG' || tag === 'B') {
        return true;
    }
    return (tag === 'EM' || tag === 'I')
        && node.getAttribute('data-md-marker') !== '_';
}

function wrapSerializedFormat(inner, open, close) {
    if (inner === '') {
        return '';
    }
    const match = /^(\s*)([\s\S]*?)(\s*)$/.exec(inner);
    if (match === null) {
        return `${open}${inner}${close}`;
    }
    const [, leading, core, trailing] = match;
    if (core === '') {
        return inner;
    }
    return `${leading}${open}${core}${close}${trailing}`;
}

function metadataForcedChars(node) {
    const metadata = textNodeSourceMetadata.get(node);
    if (metadata === undefined) {
        return new Set();
    }
    const forced = new Set();
    const source = metadata.source ?? '';
    for (let index = 0; index < source.length; index++) {
        if (source[index] !== '\\') {
            continue;
        }
        const next = source[index + 1];
        if (next === undefined) {
            break;
        }
        if (next === '~' || next === '|') {
            forced.add(next);
        }
        index++;
    }
    return forced;
}

function serializeInlineNode(node, sourceMode = false) {
    if (node.nodeType === Node.TEXT_NODE) {
        if (sourceMode) {
            return serializeTextNodeSource(node);
        }
        return escapeInlineText(
            substituteArrows(node.nodeValue ?? ''),
            metadataForcedChars(node),
        );
    }
    if (node.nodeType !== Node.ELEMENT_NODE) {
        return '';
    }
    const tag = node.tagName.toLowerCase();
    if (tag === 'br') {
        return node.hasAttribute(PLACEHOLDER_ATTRIBUTE) ? '' : '\n';
    }
    if (node.classList.contains('wysiwyg-spoiler')) {
        const inner = serializeInlineChildren(node, sourceMode);
        return inner === '' ? '' : wrapSerializedFormat(inner, '||', '||');
    }
    if (node.classList.contains('wysiwyg-inline-code') || tag === 'code') {
        return serializeCodeSpan(node.textContent ?? '');
    }
    if (tag === 'strong' || tag === 'b') {
        const inner = serializeInlineChildren(node, sourceMode);
        return inner === '' ? '' : wrapSerializedFormat(inner, '**', '**');
    }
    if (tag === 'em' || tag === 'i') {
        const inner = serializeInlineChildren(node, sourceMode);
        if (inner === '') {
            return '';
        }
        const innerCore = inner.replace(/^\s+/, '');
        const innerStartsStar = innerCore.startsWith('*');
        const innerStartsUnderscore = innerCore.startsWith('_');
        const previousWord = previousSiblingEndsWithWordCharacter(node);
        let marker = node.getAttribute('data-md-marker') === '_' ? '_' : '*';
        if (marker === '_') {
            if (innerStartsUnderscore || previousWord) {
                marker = '*';
            }
        } else if (!innerStartsUnderscore && !previousWord
            && (innerStartsStar
                || inlineNodeStartsWithStarMarker(nextSerializedInlineSibling(node)))) {
            marker = '_';
        }
        return wrapSerializedFormat(inner, marker, marker);
    }
    if (tag === 'u') {
        const inner = serializeInlineChildren(node, sourceMode);
        return inner === '' ? '' : wrapSerializedFormat(inner, '__', '__');
    }
    if (tag === 's' || tag === 'del' || tag === 'strike') {
        const inner = serializeInlineChildren(node, sourceMode);
        return inner === '' ? '' : wrapSerializedFormat(inner, '~~', '~~');
    }
    if (tag === 'a') {
        const label = serializeInlineChildren(node, sourceMode);
        const href = node.getAttribute('href') ?? '';
        if (label === '' || href === '') {
            return label;
        }
        return `[${label}](${href})`;
    }
    return serializeInlineChildren(node, sourceMode);
}

function serializeInlineChildren(parent, sourceMode = false) {
    const children = [...parent.childNodes];
    const pieces = children.map((child) => serializeInlineNode(child, sourceMode));
    if (!sourceMode) {
        for (let index = 0; index < children.length; index++) {
            const child = children[index];
            if (child.nodeType !== Node.TEXT_NODE) {
                continue;
            }
            const piece = pieces[index];
            if (piece === '') {
                continue;
            }
            let previousChar = '';
            for (let cursor = index - 1; cursor >= 0; cursor--) {
                if (pieces[cursor] !== '') {
                    previousChar = pieces[cursor].slice(-1);
                    break;
                }
            }
            let nextChar = '';
            for (let cursor = index + 1; cursor < pieces.length; cursor++) {
                if (pieces[cursor] !== '') {
                    nextChar = pieces[cursor][0] ?? '';
                    break;
                }
            }
            const forcedChars = metadataForcedChars(child);
            const first = piece[0];
            const last = piece[piece.length - 1];
            if ((first === '~' || first === '|') && previousChar === first) {
                forcedChars.add(first);
            }
            if ((last === '~' || last === '|') && nextChar === last) {
                forcedChars.add(last);
            }
            if (forcedChars.size > 0) {
                pieces[index] = escapeInlineText(
                    substituteArrows(child.nodeValue ?? ''),
                    forcedChars,
                );
            }
        }
    }
    return pieces.join('');
}

function escapeHardBreaks(content) {
    const lines = content.split('\n');
    if (lines.length <= 1) {
        return content;
    }
    let output = lines[0];
    for (let index = 1; index < lines.length; index++) {
        const previous = lines[index - 1];
        const current = lines[index];
        const safePlainBreak = previous.trim() !== ''
            && current.trim() !== ''
            && trailingBackslashCount(previous) % 2 === 0
            && !isBlockStart([current], 0, 0);
        output += safePlainBreak ? '\n' : '\\\n';
        output += current;
    }
    return output;
}

function isListElement(node) {
    return node instanceof Element && (node.matches('ul, ol') || node.classList.contains('wysiwyg-list'));
}

function blockInlineChildNodes(block) {
    return [...block.childNodes].filter((child) => !isListElement(child));
}

function blockInlineContentRange(block) {
    const nodes = blockInlineChildNodes(block).filter((node) => !(
        node instanceof Element && node.tagName === 'BR' && node.hasAttribute(PLACEHOLDER_ATTRIBUTE)
    ));
    if (nodes.length === 0) {
        return null;
    }
    const range = document.createRange();
    range.setStartBefore(nodes[0]);
    range.setEndAfter(nodes[nodes.length - 1]);
    return range;
}

function inlineSelectionRangeForBlock(block, range) {
    const inlineRange = blockInlineContentRange(block);
    if (inlineRange === null || range.collapsed) {
        return null;
    }
    return intersectRanges(range, inlineRange);
}

function serializeInlineSourceChildren(parent) {
    let output = '';
    for (const child of parent.childNodes) {
        if (isListElement(child)) {
            continue;
        }
        output += serializeInlineNode(child, true);
    }
    return output;
}

function inlineOpenToken(node) {
    if (node.nodeType !== Node.ELEMENT_NODE) {
        return '';
    }
    const tag = node.tagName.toLowerCase();
    if (node.classList.contains('wysiwyg-spoiler')) {
        return '||';
    }
    if (node.classList.contains('wysiwyg-inline-code') || tag === 'code') {
        return inlineCodeFence(node);
    }
    if (tag === 'strong' || tag === 'b') {
        return '**';
    }
    if (tag === 'em' || tag === 'i') {
        return node.getAttribute('data-md-marker') === '_' ? '_' : '*';
    }
    if (tag === 'u') {
        return '__';
    }
    if (tag === 's' || tag === 'del' || tag === 'strike') {
        return '~~';
    }
    if (tag === 'a') {
        return '[';
    }
    return '';
}

function inlineCloseToken(node) {
    if (node.nodeType !== Node.ELEMENT_NODE) {
        return '';
    }
    const tag = node.tagName.toLowerCase();
    if (tag === 'a') {
        return `](${node.getAttribute('href') ?? ''})`;
    }
    if (node.classList.contains('wysiwyg-spoiler')) {
        return '||';
    }
    if (node.classList.contains('wysiwyg-inline-code') || tag === 'code') {
        return inlineCodeFence(node);
    }
    if (tag === 'strong' || tag === 'b') {
        return '**';
    }
    if (tag === 'em' || tag === 'i') {
        return node.getAttribute('data-md-marker') === '_' ? '_' : '*';
    }
    if (tag === 'u') {
        return '__';
    }
    if (tag === 's' || tag === 'del' || tag === 'strike') {
        return '~~';
    }
    return '';
}

function inlineSourceLength(node) {
    if (node.nodeType === Node.TEXT_NODE) {
        return (node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '').length;
    }
    if (node.nodeType !== Node.ELEMENT_NODE) {
        return 0;
    }
    const tag = node.tagName.toLowerCase();
    if (tag === 'br') {
        return node.hasAttribute(PLACEHOLDER_ATTRIBUTE) ? 0 : 1;
    }
    if (node.classList.contains('wysiwyg-inline-code') || tag === 'code') {
        return serializeCodeSpan(node.textContent ?? '').length;
    }
    let inner = 0;
    for (const child of node.childNodes) {
        inner += inlineSourceLength(child);
    }
    return inlineOpenToken(node).length + inner + inlineCloseToken(node).length;
}

function inlineSignatureChildren(parent) {
    let signature = '';
    let text = '';
    const flushText = () => {
        if (text !== '') {
            signature += `T(${JSON.stringify(text)})`;
            text = '';
        }
    };
    for (const child of parent.childNodes) {
        if (isListElement(child)) {
            continue;
        }
        if (child.nodeType === Node.TEXT_NODE) {
            text += (child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
            continue;
        }
        if (child.nodeType !== Node.ELEMENT_NODE) {
            continue;
        }
        if (child.tagName.toLowerCase() === 'br' && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            continue;
        }
        flushText();
        const tag = child.tagName.toLowerCase();
        const classes = [...child.classList].sort().join('.');
        const marker = child.getAttribute('data-md-marker') ?? '';
        const href = tag === 'a' ? (child.getAttribute('href') ?? '') : '';
        signature += `<${tag}.${classes}:${marker}:${href}>`
            + `${inlineSignatureChildren(child)}</${tag}>`;
    }
    flushText();
    return signature;
}

function inlineOffsetForTextPoint(root, targetNode, targetOffset) {
    let offset = 0;
    let found = false;
    const walk = (parent) => {
        for (const child of parent.childNodes) {
            if (found) {
                return;
            }
            if (child === targetNode) {
                offset += Math.min(targetOffset, (child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '').length);
                found = true;
                return;
            }
            if (child.nodeType === Node.TEXT_NODE) {
                offset += inlineSourceLength(child);
                continue;
            }
            if (child.nodeType !== Node.ELEMENT_NODE) {
                continue;
            }
            if (child.contains(targetNode)) {
                offset += inlineOpenToken(child).length;
                walk(child);
                if (found) {
                    return;
                }
                offset += inlineCloseToken(child).length;
            } else {
                offset += inlineSourceLength(child);
            }
        }
    };
    walk(root);
    return offset;
}

function caretPositionAfterInlineChild(container, child, index) {
    if (child.nodeType === Node.TEXT_NODE) {
        return {node: child, offset: (child.nodeValue ?? '').length};
    }
    if (child instanceof Element && child.tagName === 'BR' && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
        return {node: container, offset: index + 1};
    }
    const next = child.nextSibling;
    if (next !== null && next.nodeType === Node.TEXT_NODE
        && (next.nodeValue ?? '') === ZERO_WIDTH_SPACE) {
        return {node: next, offset: 1};
    }
    const sentinel = document.createTextNode(ZERO_WIDTH_SPACE);
    child.after(sentinel);
    return {node: sentinel, offset: 1};
}

function locateInlineOffset(container, target) {
    let remaining = target;
    const children = [...container.childNodes];
    for (let index = 0; index < children.length; index++) {
        const child = children[index];
        if (isListElement(child)) {
            return {node: container, offset: index};
        }
        if (child.nodeType === Node.ELEMENT_NODE && child.tagName.toLowerCase() === 'br'
            && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            continue;
        }
        const length = inlineSourceLength(child);
        if (remaining < length) {
            return locateInlineInside(child, remaining, container, index);
        }
        if (remaining === length) {
            return caretPositionAfterInlineChild(container, child, index);
        }
        remaining -= length;
    }
    if (children.length > 0) {
        return caretPositionAfterInlineChild(container, children[children.length - 1], children.length - 1);
    }
    return {node: container, offset: children.length};
}

function locateInlineInside(node, offset, parent, index) {
    if (node.nodeType === Node.TEXT_NODE) {
        return {node, offset: Math.min(offset, (node.nodeValue ?? '').length)};
    }
    if (node.nodeType !== Node.ELEMENT_NODE) {
        return {node: parent, offset: index};
    }
    const tag = node.tagName.toLowerCase();
    if (tag === 'br') {
        return {node: parent, offset: index + (offset > 0 ? 1 : 0)};
    }
    const openLength = inlineOpenToken(node).length;
    let innerOffset = offset;
    if (openLength > 0) {
        if (innerOffset <= openLength && index > 0) {
            return caretPositionAfterInlineChild(parent, parent.childNodes[index - 1], index - 1);
        }
        if (innerOffset <= openLength) {
            return {node, offset: 0};
        }
        innerOffset -= openLength;
    }
    let innerLength = 0;
    for (const child of node.childNodes) {
        innerLength += inlineSourceLength(child);
    }
    if (innerOffset > innerLength) {
        return caretPositionAfterInlineChild(parent, node, index);
    }
    return locateInlineOffset(node, innerOffset);
}

function serializeInlineContainer(container, sourceMode = false) {
    return serializeInlineChildren(container, sourceMode);
}

function serializeCodeBlockElement(pre) {
    const code = pre.querySelector('code') ?? pre;
    const content = (code.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '').replace(/\r\n?/g, '\n');
    const language = pre.getAttribute('data-language') ?? '';
    let longestRun = 0;
    for (const match of content.matchAll(/`+/g)) {
        longestRun = Math.max(longestRun, match[0].length);
    }
    const fence = '`'.repeat(Math.max(3, longestRun + 1));
    return `${fence}${language}\n${content}\n${fence}`;
}

function serializeBlockquoteElement(blockquote, sourceMode = false) {
    const parts = [];
    let inlinePart = '';
    const flushInline = () => {
        if (inlinePart !== '') {
            parts.push(escapeHardBreaks(inlinePart));
            inlinePart = '';
        }
    };
    for (const child of blockquote.childNodes) {
        if (child.nodeType === Node.ELEMENT_NODE && isBlockElementNode(child)) {
            flushInline();
            parts.push(serializeBlockElement(child, sourceMode));
        } else {
            inlinePart += serializeInlineNode(child, sourceMode);
        }
    }
    flushInline();
    const combined = parts.join('\n\n');
    const lines = combined.split('\n');
    return lines.map((line) => (line === '' ? '>' : `> ${line}`)).join('\n');
}

function serializeListElement(list, baseIndent = '', sourceMode = false) {
    const ordered = list.tagName.toLowerCase() === 'ol';
    const lines = [];
    let itemIndex = 0;
    for (const child of list.children) {
        if (child.tagName.toLowerCase() !== 'li') {
            continue;
        }
        itemIndex++;
        const marker = ordered ? `${itemIndex}. ` : '- ';
        const nestedLists = [];
        let inline = '';
        for (const node of child.childNodes) {
            if (node.nodeType === Node.ELEMENT_NODE && (node.matches('ul, ol') || node.classList.contains('wysiwyg-list'))) {
                nestedLists.push(node);
            } else {
                inline += serializeInlineNode(node, sourceMode);
            }
        }
        const contentLines = escapeHardBreaks(inline).split('\n');
        lines.push(`${baseIndent}${marker}${contentLines[0] ?? ''}`);
        const continuationIndent = `${baseIndent}  `;
        for (let index = 1; index < contentLines.length; index++) {
            lines.push(`${continuationIndent}${contentLines[index]}`);
        }
        for (const nested of nestedLists) {
            const nestedSerialized = serializeListElement(nested, continuationIndent, sourceMode);
            if (nestedSerialized !== '') {
                lines.push(...nestedSerialized.split('\n'));
            }
        }
    }
    return lines.join('\n');
}

function serializeBlockElement(block, sourceMode = false) {
    if (!(block instanceof Element)) {
        return '';
    }
    if (block.matches('hr') || block.classList.contains('wysiwyg-hr')) {
        return '---';
    }
    if (block.matches('pre') || block.classList.contains('wysiwyg-code-block')) {
        return serializeCodeBlockElement(block);
    }
    if (block.matches('blockquote') || block.classList.contains('wysiwyg-blockquote')) {
        return serializeBlockquoteElement(block, sourceMode);
    }
    if (block.matches('ul, ol') || block.classList.contains('wysiwyg-list')) {
        return serializeListElement(block, '', sourceMode);
    }
    const content = serializeInlineContainer(block, sourceMode);
    if (block.classList.contains('wysiwyg-heading')) {
        const level = Number.parseInt(block.getAttribute('aria-level') ?? '1', 10);
        const safeLevel = Math.min(3, Math.max(1, Number.isFinite(level) ? level : 1));
        return `${'#'.repeat(safeLevel)} ${content.replace(/\n/g, ' ')}`;
    }
    if (block.classList.contains('wysiwyg-subtext')) {
        return `-# ${content.replace(/\n/g, ' ')}`;
    }
    return escapeHardBreaks(content);
}

function isBlockElementNode(node) {
    if (!(node instanceof Element)) {
        return false;
    }
    return node.matches('p, div, ul, ol, blockquote, pre, hr')
        || node.classList.contains('wysiwyg-list')
        || node.classList.contains('wysiwyg-blockquote')
        || node.classList.contains('wysiwyg-code-block')
        || node.classList.contains('wysiwyg-hr');
}

function serializeSurface(surface, sourceMode = false) {
    const blocks = [];
    let inlineRun = '';
    const flushInlineRun = () => {
        if (inlineRun !== '') {
            blocks.push(inlineRun);
            inlineRun = '';
        }
    };
    for (const child of surface.childNodes) {
        if (child.nodeType === Node.ELEMENT_NODE && isBlockElementNode(child)) {
            flushInlineRun();
            blocks.push(serializeBlockElement(child, sourceMode));
        } else {
            inlineRun += serializeInlineNode(child, sourceMode);
        }
    }
    flushInlineRun();
    return blocks.join('\n\n');
}

/* ------------------------------------------------------------------ */
/* Editor DOM helpers                                                  */
/* ------------------------------------------------------------------ */

function isEditableBlock(node) {
    return node instanceof Element && (node.matches('p, li, pre, div') || node.tagName === 'H1'
        || node.tagName === 'H2' || node.tagName === 'H3');
}

function closestEditableBlock(node, surface) {
    let current = node instanceof Element ? node : node?.parentElement ?? null;
    while (current !== null && current !== surface) {
        if (isEditableBlock(current)) {
            return current;
        }
        current = current.parentElement;
    }
    return null;
}

function closestList(node, surface) {
    let current = node instanceof Element ? node : node?.parentElement ?? null;
    while (current !== null && current !== surface) {
        if (current.matches('ul, ol') || current.classList.contains('wysiwyg-list')) {
            return current;
        }
        current = current.parentElement;
    }
    return null;
}

function isInsideCode(node, surface) {
    let current = node instanceof Element ? node : node?.parentElement ?? null;
    while (current !== null && current !== surface) {
        if (current.matches('pre, code')) {
            return true;
        }
        current = current.parentElement;
    }
    return false;
}

function createEditableParagraph() {
    const paragraph = makeElement('p', 'wysiwyg-paragraph');
    paragraph.append(createPlaceholderBreak());
    return paragraph;
}

function createPlaceholderBreak() {
    const br = document.createElement('br');
    br.setAttribute(PLACEHOLDER_ATTRIBUTE, 'true');
    return br;
}

function isInlineWrapperElement(element) {
    if (!(element instanceof Element)) {
        return false;
    }
    return isInlineFormatElement(element) || element.tagName === 'A';
}

function inlineWrapperHasContent(element) {
    if (element.querySelector('img, hr, br:not([data-wysiwyg-placeholder])') !== null) {
        return true;
    }
    return (element.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '';
}

function pruneEmptyInlineWrappers(root, preserveNode = null) {
    if (!(root instanceof Node)) {
        return;
    }
    for (const child of [...root.children]) {
        pruneEmptyInlineWrappers(child, preserveNode);
    }
    for (const child of [...root.children]) {
        if (isInlineWrapperElement(child) && !inlineWrapperHasContent(child)) {
            if (preserveNode !== null && child.contains(preserveNode)) {
                child.before(preserveNode);
            }
            child.remove();
        }
    }
}

function blockContainsOnlyEmptyInlineWrappers(block) {
    let foundWrapper = false;
    for (const child of block.childNodes) {
        if (child.nodeType === Node.TEXT_NODE) {
            if ((child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                return false;
            }
            continue;
        }
        if (child.nodeType !== Node.ELEMENT_NODE) {
            return false;
        }
        if (child.tagName === 'BR') {
            if (!child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                return false;
            }
            continue;
        }
        if (!isInlineWrapperElement(child) || inlineWrapperHasContent(child)) {
            return false;
        }
        foundWrapper = true;
    }
    return foundWrapper;
}

function loneBareBreakInEmptyBlock(block) {
    if (!(block instanceof Element) || block.tagName === 'PRE') {
        return null;
    }
    if (block.tagName === 'LI' && block.querySelector('ul, ol') !== null) {
        return null;
    }
    let bareBreak = null;
    for (const child of block.childNodes) {
        if (child.nodeType === Node.TEXT_NODE) {
            if ((child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                return null;
            }
            continue;
        }
        if (child.nodeType !== Node.ELEMENT_NODE) {
            continue;
        }
        if (child.tagName === 'BR') {
            if (child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                return null;
            }
            if (bareBreak !== null) {
                return null;
            }
            bareBreak = child;
            continue;
        }
        if (isInlineWrapperElement(child)) {
            if (inlineWrapperHasContent(child)) {
                return null;
            }
            continue;
        }
        return null;
    }
    return bareBreak;
}

function normalizeLoneBareBreakBlock(block) {
    const bareBreak = loneBareBreakInEmptyBlock(block);
    if (bareBreak === null) {
        return false;
    }
    bareBreak.setAttribute(PLACEHOLDER_ATTRIBUTE, 'true');
    return true;
}

function isIgnorableInlineTextNode(node) {
    return node.nodeType === Node.TEXT_NODE
        && (node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === '';
}

function splitInlineCodeBreaks(root) {
    if (!(root instanceof Node)) {
        return;
    }
    const codeElements = [...root.querySelectorAll('code')]
        .filter((element) => !element.closest('pre')
            && element.querySelector('br:not([data-wysiwyg-placeholder])') !== null);
    for (const code of codeElements) {
        if (!code.isConnected) {
            continue;
        }
        const parent = code.parentNode;
        if (parent === null) {
            continue;
        }
        const fragment = document.createDocumentFragment();
        let segment = [];
        let hasBreak = false;
        const flushSegment = () => {
            const meaningful = segment.some((node) => {
                if (node.nodeType === Node.TEXT_NODE) {
                    return (node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '';
                }
                if (node.nodeType === Node.ELEMENT_NODE) {
                    return node.tagName !== 'BR';
                }
                return false;
            });
            if (meaningful) {
                const clone = code.cloneNode(false);
                for (const node of segment) {
                    clone.append(node);
                }
                fragment.append(clone);
            } else {
                for (const node of segment) {
                    fragment.append(node);
                }
            }
            segment = [];
        };
        for (const child of [...code.childNodes]) {
            if (child instanceof Element && child.tagName === 'BR'
                && !child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                flushSegment();
                fragment.append(child);
                hasBreak = true;
            } else {
                segment.push(child);
            }
        }
        flushSegment();
        if (hasBreak) {
            code.replaceWith(fragment);
        }
    }
}

function normalizeInlineWrapperEdgeBreaks(root) {
    if (!(root instanceof Node)) {
        return;
    }
    splitInlineCodeBreaks(root);
    const wrappers = [...root.querySelectorAll('*')]
        .filter((element) => isInlineWrapperElement(element) && !element.matches('code'));
    for (let index = wrappers.length - 1; index >= 0; index--) {
        const element = wrappers[index];
        if (!element.isConnected) {
            continue;
        }
        const parent = element.parentNode;
        if (parent === null) {
            continue;
        }
        let movedBreak = false;
        while (true) {
            let first = element.firstChild;
            while (first !== null && isIgnorableInlineTextNode(first)) {
                first = first.nextSibling;
            }
            if (!(first instanceof Element) || first.tagName !== 'BR'
                || first.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                break;
            }
            const moving = [];
            let node = element.firstChild;
            while (node !== null) {
                moving.push(node);
                if (node === first) {
                    break;
                }
                node = node.nextSibling;
            }
            for (const item of moving) {
                parent.insertBefore(item, element);
            }
            movedBreak = true;
        }
        while (true) {
            let last = element.lastChild;
            const trailing = [];
            while (last !== null && isIgnorableInlineTextNode(last)) {
                trailing.unshift(last);
                last = last.previousSibling;
            }
            if (!(last instanceof Element) || last.tagName !== 'BR'
                || last.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                break;
            }
            const anchor = element.nextSibling;
            parent.insertBefore(last, anchor);
            for (const item of trailing) {
                parent.insertBefore(item, anchor);
            }
            movedBreak = true;
        }
        if (movedBreak && element.isConnected && !inlineWrapperHasContent(element)) {
            element.remove();
        }
    }
}

function elementEndsWithHardBreak(element) {
    if (!(element instanceof Element)) {
        return false;
    }
    for (let child = element.lastChild; child !== null; child = child.previousSibling) {
        if (child.nodeType === Node.TEXT_NODE) {
            if ((child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === '') {
                continue;
            }
            return false;
        }
        if (child.nodeType !== Node.ELEMENT_NODE) {
            continue;
        }
        if (child.tagName === 'BR') {
            return !child.hasAttribute(PLACEHOLDER_ATTRIBUTE);
        }
        if (isInlineWrapperElement(child)) {
            if (inlineWrapperHasContent(child)) {
                return elementEndsWithHardBreak(child);
            }
            continue;
        }
        return false;
    }
    return false;
}

function removeTrailingIgnorableInlineNodes(parent) {
    while (parent.lastChild !== null && isIgnorableInlineTextNode(parent.lastChild)) {
        parent.lastChild.remove();
    }
}

function removeTrailingHardBreakFromBlock(block) {
    let current = block;
    while (current !== null) {
        removeTrailingIgnorableInlineNodes(current);
        let last = current.lastChild;
        while (last instanceof Element && isInlineWrapperElement(last)
            && !inlineWrapperHasContent(last)) {
            last.remove();
            removeTrailingIgnorableInlineNodes(current);
            last = current.lastChild;
        }
        if (last instanceof Element && last.tagName === 'BR'
            && !last.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            last.remove();
            removeTrailingIgnorableInlineNodes(current);
            pruneEmptyInlineWrappers(block);
            return true;
        }
        if (last instanceof Element && isInlineWrapperElement(last)) {
            current = last;
            continue;
        }
        return false;
    }
    return false;
}

function normalizeNativeDivBlocks(surface) {
    for (const child of [...surface.children]) {
        if (child.tagName !== 'DIV') {
            continue;
        }
        const paragraph = makeElement('p', 'wysiwyg-paragraph');
        while (child.firstChild !== null) {
            paragraph.append(child.firstChild);
        }
        child.replaceWith(paragraph);
    }
}

function ensurePlaceholder(block) {
    if (!(block instanceof Element) || block.tagName === 'PRE') {
        return;
    }
    if (block.tagName === 'LI' && block.querySelector('ul, ol') !== null) {
        return;
    }
    const last = block.lastChild;
    if (last === null) {
        block.append(createPlaceholderBreak());
        return;
    }
    if (last instanceof Element && last.tagName === 'BR' && last.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
        const hasHardBreak = block.querySelector('br:not([data-wysiwyg-placeholder])') !== null;
        if (!hasHardBreak) {
            const hasContent = [...block.childNodes].some((child) => {
                if (child === last) {
                    return false;
                }
                if (child.nodeType === Node.TEXT_NODE) {
                    return (child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '';
                }
                if (child.nodeType === Node.ELEMENT_NODE) {
                    if (child.tagName === 'BR' && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                        return false;
                    }
                    if (isInlineWrapperElement(child)) {
                        return inlineWrapperHasContent(child);
                    }
                    return true;
                }
                return false;
            });
            if (hasContent) {
                for (const child of [...block.children]) {
                    if (child.tagName === 'BR' && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                        child.remove();
                    }
                }
            }
        }
        return;
    }
    if (last instanceof Element && last.tagName === 'BR') {
        if (!last.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            block.append(createPlaceholderBreak());
        }
        return;
    }
    if (last instanceof Element && (last.matches('ul, ol') || last.classList.contains('wysiwyg-list'))) {
        return;
    }
    if (last instanceof Element && isInlineWrapperElement(last)
        && elementEndsWithHardBreak(last)
        && block.querySelector('br[data-wysiwyg-placeholder]') === null) {
        block.append(createPlaceholderBreak());
        return;
    }
    if (block.children.length === 0 && block.textContent.replaceAll(ZERO_WIDTH_SPACE, '') === '') {
        block.replaceChildren(createPlaceholderBreak());
    } else if (blockContainsOnlyEmptyInlineWrappers(block)) {
        block.replaceChildren(createPlaceholderBreak());
    }
}

function ensureCodeBlockEditable(pre) {
    if (!(pre instanceof Element)) {
        return;
    }
    let code = pre.querySelector('code');
    if (code === null) {
        code = makeElement('code');
        while (pre.firstChild !== null) {
            code.append(pre.firstChild);
        }
        pre.append(code);
    }
    for (const br of [...code.querySelectorAll('br')]) {
        br.remove();
    }
    const raw = code.textContent ?? '';
    if (code.children.length === 0 && raw === ZERO_WIDTH_SPACE) {
        return;
    }
    const clean = raw.replaceAll(ZERO_WIDTH_SPACE, '');
    if (clean === '' && code.querySelector('img, hr') === null) {
        const selection = window.getSelection();
        let caretInside = false;
        if (selection !== null && selection.rangeCount > 0) {
            const range = selection.getRangeAt(0);
            caretInside = range.startContainer === pre || pre.contains(range.startContainer);
        }
        const text = document.createTextNode(ZERO_WIDTH_SPACE);
        code.replaceChildren(text);
        if (caretInside) {
            placeCaret(text, 1);
        }
        return;
    }
    if (clean.endsWith('\n') && !raw.endsWith(`\n${ZERO_WIDTH_SPACE}`)) {
        let lastText = null;
        const walker = document.createTreeWalker(code, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            lastText = walker.currentNode;
        }
        if (lastText !== null && (lastText.nodeValue ?? '').endsWith('\n')) {
            const oldValue = lastText.nodeValue ?? '';
            const newValue = `${oldValue}${ZERO_WIDTH_SPACE}`;
            const selection = window.getSelection();
            let savedRange = null;
            if (selection !== null && selection.rangeCount > 0) {
                const range = selection.getRangeAt(0);
                if (range.startContainer === lastText || range.endContainer === lastText) {
                    savedRange = {
                        startContainer: range.startContainer,
                        startOffset: range.startOffset,
                        endContainer: range.endContainer,
                        endOffset: range.endOffset,
                        collapsed: range.collapsed,
                    };
                }
            }
            lastText.nodeValue = newValue;
            if (savedRange !== null && selection !== null) {
                const adjust = (container, offset) => {
                    if (container !== lastText) {
                        return offset;
                    }
                    let next = Math.min(offset, newValue.length);
                    if (savedRange.collapsed && container === lastText
                        && offset === oldValue.length && oldValue.endsWith('\n')) {
                        next = newValue.length;
                    }
                    return next;
                };
                const restored = document.createRange();
                try {
                    restored.setStart(
                        savedRange.startContainer,
                        adjust(savedRange.startContainer, savedRange.startOffset),
                    );
                    restored.setEnd(
                        savedRange.endContainer,
                        adjust(savedRange.endContainer, savedRange.endOffset),
                    );
                    if (savedRange.collapsed) {
                        restored.collapse(true);
                    }
                    selection.removeAllRanges();
                    selection.addRange(restored);
                } catch {
                    // Keep the browser selection if it cannot be restored.
                }
            }
        } else {
            code.append(document.createTextNode(ZERO_WIDTH_SPACE));
        }
    }
}

function codeBlockCaretAtEnd(code, range) {
    if (range.startContainer === code) {
        return range.startOffset >= code.childNodes.length;
    }
    if (range.startContainer.nodeType !== Node.TEXT_NODE) {
        return false;
    }
    const node = range.startContainer;
    if (!code.contains(node) || range.startOffset < (node.nodeValue ?? '').length) {
        return false;
    }
    const walker = document.createTreeWalker(code, NodeFilter.SHOW_TEXT);
    let lastText = null;
    while (walker.nextNode()) {
        lastText = walker.currentNode;
    }
    return lastText === node;
}

function normalizeCodeBlockTrailingNewlineCaret(pre) {
    if (!(pre instanceof Element)) {
        return;
    }
    const code = pre.querySelector('code') ?? pre;
    const selection = window.getSelection();
    if (selection === null || selection.rangeCount === 0) {
        return;
    }
    const range = selection.getRangeAt(0);
    if (!range.collapsed) {
        return;
    }
    if (!(range.startContainer === pre || pre.contains(range.startContainer))) {
        return;
    }
    const content = (code.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
    if (!content.endsWith('\n')) {
        return;
    }
    const atEnd = range.startContainer === pre
        ? range.startOffset >= pre.childNodes.length
        : codeBlockCaretAtEnd(code, range);
    if (!atEnd) {
        return;
    }
    let lastText = null;
    const walker = document.createTreeWalker(code, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        lastText = walker.currentNode;
    }
    if (lastText !== null) {
        const value = lastText.nodeValue ?? '';
        if (value.endsWith(`\n${ZERO_WIDTH_SPACE}`)) {
            placeCaret(lastText, value.length);
            return;
        }
        if (value.endsWith('\n')) {
            lastText.nodeValue = `${value}${ZERO_WIDTH_SPACE}`;
            placeCaret(lastText, lastText.nodeValue.length);
            return;
        }
    }
    const sentinel = document.createTextNode(ZERO_WIDTH_SPACE);
    code.append(sentinel);
    placeCaret(sentinel, 1);
}

function convertNewlinesToBreaks(root) {
    const selection = window.getSelection();
    let saved = null;
    if (selection !== null && selection.rangeCount > 0) {
        const range = selection.getRangeAt(0);
        if (range.commonAncestorContainer === root || root.contains(range.commonAncestorContainer)) {
            saved = {
                startContainer: range.startContainer,
                startOffset: range.startOffset,
                endContainer: range.endContainer,
                endOffset: range.endOffset,
                collapsed: range.collapsed,
                direction: selection.direction,
            };
        }
    }
    const replacements = new Map();
    const walk = (parent) => {
        for (const child of [...parent.childNodes]) {
            if (child.nodeType === Node.TEXT_NODE) {
                if (!child.nodeValue.includes('\n')) {
                    continue;
                }
                const lines = child.nodeValue.split('\n');
                const sourceMetadata = textNodeSourceMetadata.get(child);
                const canTransferMetadata = sourceMetadata !== undefined
                    && sourceMetadata.rendered === child.nodeValue
                    && Array.isArray(sourceMetadata.pieces)
                    && sourceMetadata.pieces.length === child.nodeValue.length;
                const fragment = document.createDocumentFragment();
                const lineStarts = [];
                const lineTextNodes = [];
                let start = 0;
                lines.forEach((line, index) => {
                    lineStarts.push(start);
                    if (index > 0) {
                        fragment.append(document.createElement('br'));
                    }
                    let textNode = null;
                    if (line !== '') {
                        textNode = document.createTextNode(line);
                        if (canTransferMetadata) {
                            const pieces = sourceMetadata.pieces.slice(start, start + line.length);
                            textNodeSourceMetadata.set(textNode, {
                                rendered: line,
                                source: pieces.join(''),
                                pieces,
                            });
                        }
                        fragment.append(textNode);
                    }
                    lineTextNodes.push(textNode);
                    start += line.length + 1;
                });
                replacements.set(child, {lines, lineStarts, lineTextNodes});
                child.replaceWith(fragment);
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                const tag = child.tagName.toLowerCase();
                if (tag === 'pre' || tag === 'code') {
                    continue;
                }
                walk(child);
            }
        }
    };
    walk(root);
    if (saved === null || selection === null || replacements.size === 0) {
        return;
    }
    const resolve = (node, offset) => {
        const info = replacements.get(node);
        if (info === undefined) {
            return {node, offset};
        }
        let lineIndex = 0;
        for (let index = 0; index < info.lines.length; index++) {
            if (offset >= info.lineStarts[index]) {
                lineIndex = index;
            } else {
                break;
            }
        }
        const line = info.lines[lineIndex];
        const column = Math.max(0, Math.min(offset - info.lineStarts[lineIndex], line.length));
        const textNode = info.lineTextNodes[lineIndex];
        if (textNode !== null) {
            return {node: textNode, offset: column};
        }
        for (let index = lineIndex - 1; index >= 0; index--) {
            const previous = info.lineTextNodes[index];
            if (previous !== null) {
                return {node: previous, offset: previous.nodeValue.length};
            }
        }
        for (let index = lineIndex + 1; index < info.lines.length; index++) {
            const next = info.lineTextNodes[index];
            if (next !== null) {
                return {node: next, offset: 0};
            }
        }
        return {node: root, offset: 0};
    };
    const start = resolve(saved.startContainer, saved.startOffset);
    const end = resolve(saved.endContainer, saved.endOffset);
    const restored = document.createRange();
    try {
        restored.setStart(start.node, start.offset);
        restored.setEnd(end.node, end.offset);
        if (saved.collapsed) {
            restored.collapse(true);
        }
        if (saved.direction === 'backward' && !restored.collapsed
            && typeof selection.setBaseAndExtent === 'function') {
            selection.setBaseAndExtent(
                restored.endContainer,
                restored.endOffset,
                restored.startContainer,
                restored.startOffset,
            );
        } else {
            selection.removeAllRanges();
            selection.addRange(restored);
        }
    } catch {
        // Leave the browser selection alone if the mapped boundaries are invalid.
    }
}

function wrapStraySurfaceNodes(surface) {
    const selection = window.getSelection();
    let saved = null;
    if (selection !== null && selection.rangeCount > 0) {
        const range = selection.getRangeAt(0);
        if (range.commonAncestorContainer === surface || surface.contains(range.commonAncestorContainer)) {
            const capture = (node, offset) => (
                node === surface ? {surfaceOffset: offset} : {node, offset}
            );
            saved = {
                start: capture(range.startContainer, range.startOffset),
                end: capture(range.endContainer, range.endOffset),
                collapsed: range.collapsed,
            };
        }
    }
    const originalChildren = [...surface.childNodes];
    const hadBlockChildren = originalChildren.some(
        (child) => child.nodeType === Node.ELEMENT_NODE && isBlockElementNode(child),
    );
    const strayGroups = [];
    let index = 0;
    while (index < originalChildren.length) {
        const child = originalChildren[index];
        if (child.nodeType === Node.ELEMENT_NODE && isBlockElementNode(child)) {
            index++;
            continue;
        }
        const startIndex = index;
        const strayNodes = [];
        while (index < originalChildren.length) {
            const candidate = originalChildren[index];
            if (candidate.nodeType === Node.ELEMENT_NODE && isBlockElementNode(candidate)) {
                break;
            }
            strayNodes.push(candidate);
            index++;
        }
        const endIndex = index;
        const anchor = originalChildren[endIndex] ?? null;
        const paragraph = makeElement('p', 'wysiwyg-paragraph');
        for (const node of strayNodes) {
            paragraph.append(node);
        }
        ensurePlaceholder(paragraph);
        if (anchor !== null && anchor.parentNode === surface) {
            surface.insertBefore(paragraph, anchor);
        } else {
            surface.append(paragraph);
        }
        strayGroups.push({startIndex, endIndex, paragraph, strayNodes});
    }
    if (saved === null || selection === null) {
        return;
    }
    const mapSurfaceBoundary = (offset) => {
        for (const group of strayGroups) {
            const {startIndex, endIndex, paragraph, strayNodes} = group;
            if (offset < startIndex || offset > endIndex) {
                continue;
            }
            if (offset === startIndex) {
                if (saved.collapsed && !hadBlockChildren) {
                    const lastText = [...strayNodes].reverse().find(
                        (node) => node.nodeType === Node.TEXT_NODE && (node.nodeValue ?? '') !== '',
                    );
                    if (lastText !== undefined) {
                        return {node: lastText, offset: lastText.nodeValue.length, group};
                    }
                }
                const first = strayNodes[0];
                if (first !== undefined && first.nodeType === Node.TEXT_NODE) {
                    return {node: first, offset: 0, group};
                }
                return {node: paragraph, offset: 0, group};
            }
            if (offset === endIndex) {
                const last = strayNodes[strayNodes.length - 1];
                if (last !== undefined && last.nodeType === Node.TEXT_NODE) {
                    return {node: last, offset: last.nodeValue.length, group};
                }
                const lastIndex = [...paragraph.childNodes].indexOf(last);
                return {node: paragraph, offset: lastIndex === -1 ? paragraph.childNodes.length : lastIndex + 1, group};
            }
            const strayIndex = offset - startIndex;
            const previous = strayNodes[strayIndex - 1];
            const next = strayNodes[strayIndex];
            if (previous !== undefined && previous.nodeType === Node.TEXT_NODE) {
                return {node: previous, offset: previous.nodeValue.length, group};
            }
            if (next !== undefined && next.nodeType === Node.TEXT_NODE) {
                return {node: next, offset: 0, group};
            }
            const nextIndex = next === undefined ? paragraph.childNodes.length : [...paragraph.childNodes].indexOf(next);
            return {node: paragraph, offset: nextIndex === -1 ? paragraph.childNodes.length : nextIndex, group};
        }
        return null;
    };
    const finishPoint = (point, preferEnd) => {
        if (point === null) {
            return null;
        }
        const {group} = point;
        if (point.node !== null && point.node.isConnected && group.paragraph.contains(point.node)) {
            const offset = point.node.nodeType === Node.TEXT_NODE
                ? Math.min(point.offset, point.node.nodeValue.length)
                : point.offset;
            return {node: point.node, offset};
        }
        const textNodes = [...group.paragraph.childNodes].filter(
            (node) => node.nodeType === Node.TEXT_NODE && (node.nodeValue ?? '') !== '',
        );
        if (textNodes.length > 0) {
            if (preferEnd) {
                const lastText = textNodes[textNodes.length - 1];
                return {node: lastText, offset: lastText.nodeValue.length};
            }
            return {node: textNodes[0], offset: 0};
        }
        return {node: group.paragraph, offset: 0};
    };
    const mapPoint = (point, preferEnd) => {
        if (point.surfaceOffset !== undefined) {
            return finishPoint(mapSurfaceBoundary(point.surfaceOffset), preferEnd);
        }
        if (point.node !== null && point.node.isConnected) {
            return {node: point.node, offset: point.offset};
        }
        const group = strayGroups.find((entry) => entry.strayNodes.includes(point.node));
        return group === undefined ? null : finishPoint({node: null, group}, preferEnd);
    };
    const start = mapPoint(saved.start, false);
    const end = mapPoint(saved.end, true);
    if (start === null || end === null) {
        return;
    }
    const restored = document.createRange();
    try {
        restored.setStart(start.node, start.offset);
        restored.setEnd(end.node, end.offset);
        if (saved.collapsed) {
            restored.collapse(true);
        }
        selection.removeAllRanges();
        selection.addRange(restored);
    } catch {
        // The old selection could not be mapped; leave the browser default.
    }
}

function ensureTrailingEditableBlock(surface) {
    if (surface.children.length === 0) {
        surface.append(createEditableParagraph());
        return;
    }
    const last = surface.lastElementChild;
    if (last !== null && (last.matches('blockquote, pre, hr')
        || last.classList.contains('wysiwyg-blockquote')
        || last.classList.contains('wysiwyg-code-block')
        || last.classList.contains('wysiwyg-hr'))) {
        surface.append(createEditableParagraph());
    }
}

function prepareEditorSurface(surface) {
    convertNewlinesToBreaks(surface);
    normalizeInlineWrapperEdgeBreaks(surface);
    for (const block of surface.querySelectorAll('p, li')) {
        ensurePlaceholder(block);
    }
    for (const pre of surface.querySelectorAll('pre')) {
        ensureCodeBlockEditable(pre);
    }
    ensureTrailingEditableBlock(surface);
}

function placeCaret(node, offset) {
    const selection = window.getSelection();
    if (selection === null) {
        return null;
    }
    const range = document.createRange();
    range.setStart(node, offset);
    range.collapse(true);
    selection.removeAllRanges();
    selection.addRange(range);
    return range;
}

function placeCaretAtStart(block) {
    if (block === null) {
        return;
    }
    if (block.tagName === 'PRE') {
        const code = block.querySelector('code') ?? block;
        const walker = document.createTreeWalker(code, NodeFilter.SHOW_TEXT);
        const first = walker.nextNode();
        if (first !== null) {
            placeCaret(first, 0);
            return;
        }
        const text = document.createTextNode(ZERO_WIDTH_SPACE);
        code.append(text);
        placeCaret(text, 0);
        return;
    }
    placeCaret(block, 0);
}

function lastInlineChild(block) {
    for (let node = block.lastChild; node !== null; node = node.previousSibling) {
        if (node instanceof Element && (node.matches('ul, ol') || node.classList.contains('wysiwyg-list'))) {
            continue;
        }
        return node;
    }
    return null;
}

function placeCaretAtEnd(block) {
    if (block === null) {
        return;
    }
    if (block.tagName === 'PRE') {
        const code = block.querySelector('code') ?? block;
        let lastText = null;
        const walker = document.createTreeWalker(code, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            lastText = walker.currentNode;
        }
        if (lastText !== null) {
            placeCaret(lastText, lastText.nodeValue.length);
            return;
        }
        const text = document.createTextNode(ZERO_WIDTH_SPACE);
        code.append(text);
        placeCaret(text, 1);
        return;
    }
    const last = lastInlineChild(block);
    if (last === null) {
        placeCaret(block, 0);
        return;
    }
    if (last instanceof Element && last.tagName === 'BR' && last.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
        const range = document.createRange();
        range.setStartBefore(last);
        range.collapse(true);
        const selection = window.getSelection();
        if (selection !== null) {
            selection.removeAllRanges();
            selection.addRange(range);
        }
        return;
    }
    const range = document.createRange();
    range.selectNodeContents(last);
    range.collapse(false);
    const selection = window.getSelection();
    if (selection !== null) {
        selection.removeAllRanges();
        selection.addRange(range);
    }
}

function setCaretAfter(node) {
    const range = document.createRange();
    range.setStartAfter(node);
    range.collapse(true);
    const selection = window.getSelection();
    if (selection !== null) {
        selection.removeAllRanges();
        selection.addRange(range);
    }
}

function elementHasMeaningfulContent(element) {
    return element.textContent.replaceAll(ZERO_WIDTH_SPACE, '').trim() !== ''
        || element.querySelector('br, code, a, strong, em, u, s, .wysiwyg-spoiler') !== null;
}

function hasMeaningfulFragment(fragment) {
    const container = document.createElement('div');
    container.append(fragment.cloneNode(true));
    return elementHasMeaningfulContent(container);
}

function fragmentHasInlineContent(fragment) {
    const container = document.createElement('div');
    container.append(fragment.cloneNode(true));
    const walk = (parent) => {
        for (const child of parent.childNodes) {
            if (child.nodeType === Node.TEXT_NODE) {
                if ((child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                    return true;
                }
                continue;
            }
            if (child.nodeType !== Node.ELEMENT_NODE) {
                continue;
            }
            const tag = child.tagName.toLowerCase();
            if (tag === 'br') {
                if (!child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                    return true;
                }
                continue;
            }
            if (tag === 'img' || tag === 'hr') {
                return true;
            }
            if (walk(child)) {
                return true;
            }
        }
        return false;
    };
    return walk(container);
}

function fragmentPlainText(fragment) {
    const container = document.createElement('div');
    container.append(fragment);
    const readText = (node) => {
        if (node.nodeType === Node.TEXT_NODE) {
            return (node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
        }
        if (node.nodeType !== Node.ELEMENT_NODE) {
            return '';
        }
        if (node.tagName.toLowerCase() === 'br') {
            return '\n';
        }
        let text = '';
        for (const child of node.childNodes) {
            text += readText(child);
        }
        return text;
    };
    return readText(container);
}

function trimFragmentEdges(fragment) {
    const container = document.createElement('div');
    container.append(fragment);
    const trimStart = (parent) => {
        for (const child of parent.childNodes) {
            if (child.nodeType === Node.TEXT_NODE) {
                child.nodeValue = child.nodeValue.replace(/^\s+/, '');
                if (child.nodeValue !== '') {
                    return;
                }
                child.remove();
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                trimStart(child);
                if (child.textContent !== '' || child.querySelector('br') !== null) {
                    return;
                }
                child.remove();
            }
        }
    };
    const trimEnd = (parent) => {
        for (let index = parent.childNodes.length - 1; index >= 0; index--) {
            const child = parent.childNodes[index];
            if (child.nodeType === Node.TEXT_NODE) {
                child.nodeValue = child.nodeValue.replace(/\s+$/, '');
                if (child.nodeValue !== '') {
                    return;
                }
                child.remove();
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                trimEnd(child);
                if (child.textContent !== '' || child.querySelector('br') !== null) {
                    return;
                }
                child.remove();
            }
        }
    };
    trimStart(container);
    trimEnd(container);
    const result = document.createDocumentFragment();
    while (container.firstChild !== null) {
        result.append(container.firstChild);
    }
    return result;
}

function copyBlockContent(block) {
    const fragment = document.createDocumentFragment();
    for (const child of block.childNodes) {
        if (isListElement(child)) {
            continue;
        }
        if (child instanceof Element && child.tagName === 'BR' && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            continue;
        }
        const clone = child.cloneNode(true);
        copyTextNodeMetadataTree(child, clone);
        fragment.append(clone);
    }
    return fragment;
}

function compareDomPositions(nodeA, offsetA, nodeB, offsetB) {
    if (nodeA === nodeB) {
        if (offsetA === offsetB) {
            return 0;
        }
        return offsetA < offsetB ? -1 : 1;
    }
    const range = document.createRange();
    range.setStart(nodeA, offsetA);
    range.collapse(true);
    return -range.comparePoint(nodeB, offsetB);
}

function intersectRanges(rangeA, rangeB) {
    const startComparison = compareDomPositions(
        rangeA.startContainer,
        rangeA.startOffset,
        rangeB.startContainer,
        rangeB.startOffset,
    );
    const startNode = startComparison >= 0 ? rangeA.startContainer : rangeB.startContainer;
    const startOffset = startComparison >= 0 ? rangeA.startOffset : rangeB.startOffset;
    const endComparison = compareDomPositions(
        rangeA.endContainer,
        rangeA.endOffset,
        rangeB.endContainer,
        rangeB.endOffset,
    );
    const endNode = endComparison <= 0 ? rangeA.endContainer : rangeB.endContainer;
    const endOffset = endComparison <= 0 ? rangeA.endOffset : rangeB.endOffset;
    if (compareDomPositions(startNode, startOffset, endNode, endOffset) >= 0) {
        return null;
    }
    const intersection = document.createRange();
    intersection.setStart(startNode, startOffset);
    intersection.setEnd(endNode, endOffset);
    return intersection;
}

function stripNestedListsFromFragment(fragment) {
    for (const list of [...fragment.querySelectorAll('ul, ol, .wysiwyg-list')]) {
        list.remove();
    }
    return fragment;
}

function outermostListFor(node, surface) {
    let list = closestList(node, surface);
    while (list !== null) {
        const parentLi = list.parentElement instanceof Element && list.parentElement.tagName === 'LI'
            ? list.parentElement
            : null;
        if (parentLi === null) {
            break;
        }
        const parentList = closestList(parentLi, surface);
        if (parentList === null) {
            break;
        }
        list = parentList;
    }
    return list;
}

function pruneEmptyListsBelowTopLevel(list, topList, surface) {
    let current = list;
    while (current !== null && current !== topList) {
        if (current.querySelector('li') !== null) {
            break;
        }
        const parentLi = current.parentElement instanceof Element && current.parentElement.tagName === 'LI'
            ? current.parentElement
            : null;
        const parentList = parentLi !== null ? closestList(parentLi, surface) : null;
        current.remove();
        if (parentLi !== null && isListItemEmpty(parentLi)) {
            parentLi.remove();
            current = parentList;
            continue;
        }
        break;
    }
}

function createFormatElement(tag, className, marker) {
    const element = makeElement(tag, className);
    if (marker !== null) {
        element.setAttribute('data-md-marker', marker);
    }
    return element;
}

function matchesFormat(node, tag, className) {
    if (!(node instanceof Element)) {
        return false;
    }
    if (className !== null) {
        return node.classList.contains(className);
    }
    return node.tagName.toLowerCase() === tag;
}

function findFormatAncestor(node, surface, tag, className) {
    let current = node instanceof Element ? node : node?.parentElement ?? null;
    while (current !== null && current !== surface) {
        if (matchesFormat(current, tag, className)) {
            return current;
        }
        current = current.parentElement;
    }
    return null;
}

function unwrapElement(element) {
    const parent = element.parentNode;
    if (parent === null) {
        return;
    }
    while (element.firstChild !== null) {
        parent.insertBefore(element.firstChild, element);
    }
    element.remove();
}

function fragmentHasRenderableContent(fragment) {
    if ((fragment.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
        return true;
    }
    return fragment.querySelector('br, img, hr, a, code, strong, em, u, s, .wysiwyg-spoiler') !== null;
}

function unwrapMatchingFormatsInFragment(root, tag, className) {
    for (const child of [...root.children]) {
        unwrapMatchingFormatsInFragment(child, tag, className);
        if (child.parentNode === root && matchesFormat(child, tag, className)) {
            unwrapElement(child);
        }
    }
}

function sameFormatElement(first, second) {
    if (!(first instanceof Element) || !(second instanceof Element)) {
        return false;
    }
    return first.tagName === second.tagName
        && first.className === second.className
        && (first.getAttribute('data-md-marker') ?? '') === (second.getAttribute('data-md-marker') ?? '')
        && (first.getAttribute('href') ?? '') === (second.getAttribute('href') ?? '');
}

function isEmptyTextNode(node) {
    return node !== null && node !== undefined
        && node.nodeType === Node.TEXT_NODE && (node.nodeValue ?? '') === '';
}

function removeEmptyTextSiblings(node) {
    let previous = node.previousSibling;
    while (isEmptyTextNode(previous)) {
        const before = previous.previousSibling;
        previous.remove();
        previous = before;
    }
    let next = node.nextSibling;
    while (isEmptyTextNode(next)) {
        const after = next.nextSibling;
        next.remove();
        next = after;
    }
}

function removeEmptyTextChildren(element) {
    for (const child of [...element.childNodes]) {
        if (isEmptyTextNode(child)) {
            child.remove();
        }
    }
}

function mergeAdjacentFormats(element) {
    let current = element;
    removeEmptyTextSiblings(current);
    removeEmptyTextChildren(current);
    while (current.previousSibling instanceof Element
        && sameFormatElement(current.previousSibling, current)) {
        const previous = current.previousSibling;
        removeEmptyTextChildren(previous);
        while (current.firstChild !== null) {
            const child = current.firstChild;
            if (isEmptyTextNode(child)) {
                child.remove();
                continue;
            }
            previous.append(child);
        }
        current.remove();
        current = previous;
        removeEmptyTextSiblings(current);
    }
    while (current.nextSibling instanceof Element
        && sameFormatElement(current.nextSibling, current)) {
        const next = current.nextSibling;
        removeEmptyTextChildren(next);
        while (next.firstChild !== null) {
            const child = next.firstChild;
            if (isEmptyTextNode(child)) {
                child.remove();
                continue;
            }
            current.append(child);
        }
        next.remove();
        removeEmptyTextSiblings(current);
    }
    return current;
}

function mergeAdjacentInlineFormats(root) {
    if (!(root instanceof Node)) {
        return;
    }
    const walk = (parent) => {
        for (const child of [...parent.childNodes]) {
            if (child instanceof Element) {
                walk(child);
            }
        }
        let child = parent.firstChild;
        while (child !== null) {
            if (child instanceof Element && isInlineFormatElement(child)) {
                let next = child.nextSibling;
                while (isEmptyTextNode(next)) {
                    const after = next.nextSibling;
                    next.remove();
                    next = after;
                }
                while (next instanceof Element && sameFormatElement(child, next)) {
                    while (next.firstChild !== null) {
                        child.append(next.firstChild);
                    }
                    next.remove();
                    let after = child.nextSibling;
                    while (isEmptyTextNode(after)) {
                        const following = after.nextSibling;
                        after.remove();
                        after = following;
                    }
                    next = after;
                }
            }
            child = child.nextSibling;
        }
    };
    walk(root);
}

function shouldTrimInlineFormatWhitespace(element) {
    if (!(element instanceof Element)) {
        return false;
    }
    if (element.closest('pre, code') !== null) {
        return false;
    }
    const tag = element.tagName;
    return tag === 'STRONG' || tag === 'B' || tag === 'EM' || tag === 'I'
        || tag === 'U' || tag === 'S' || tag === 'DEL' || tag === 'STRIKE'
        || element.classList.contains('wysiwyg-spoiler');
}

function firstTextNodeWithin(node) {
    if (!(node instanceof Node)) {
        return null;
    }
    if (node.nodeType === Node.TEXT_NODE) {
        return node;
    }
    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    let fallback = null;
    while (walker.nextNode()) {
        const current = walker.currentNode;
        if (fallback === null) {
            fallback = current;
        }
        if ((current.nodeValue ?? '') !== '') {
            return current;
        }
    }
    return fallback;
}

function lastTextNodeWithin(node) {
    if (!(node instanceof Node)) {
        return null;
    }
    if (node.nodeType === Node.TEXT_NODE) {
        return node;
    }
    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    let fallback = null;
    let lastNonEmpty = null;
    while (walker.nextNode()) {
        const current = walker.currentNode;
        fallback = current;
        if ((current.nodeValue ?? '') !== '') {
            lastNonEmpty = current;
        }
    }
    return lastNonEmpty ?? fallback;
}

function selectionPointInTextNode(node, offset) {
    if (node instanceof Node && node.nodeType === Node.TEXT_NODE) {
        const length = node.nodeValue?.length ?? 0;
        return {node, offset: Math.max(0, Math.min(Number(offset) || 0, length))};
    }
    if (!(node instanceof Element)) {
        return {node, offset: Math.max(0, Number(offset) || 0)};
    }
    const childCount = node.childNodes.length;
    const clamped = Math.max(0, Math.min(Number(offset) || 0, childCount));
    if (childCount === 0) {
        return {node, offset: clamped};
    }
    if (clamped === 0) {
        const first = firstTextNodeWithin(node);
        return first !== null ? {node: first, offset: 0} : {node, offset: 0};
    }
    if (clamped >= childCount) {
        const last = lastTextNodeWithin(node);
        return last !== null
            ? {node: last, offset: (last.nodeValue ?? '').length}
            : {node, offset: clamped};
    }
    const previousChild = node.childNodes[clamped - 1];
    const previousText = previousChild.nodeType === Node.TEXT_NODE
        ? previousChild
        : lastTextNodeWithin(previousChild);
    if (previousText !== null) {
        return {node: previousText, offset: (previousText.nodeValue ?? '').length};
    }
    const nextChild = node.childNodes[clamped];
    const nextText = nextChild.nodeType === Node.TEXT_NODE
        ? nextChild
        : firstTextNodeWithin(nextChild);
    if (nextText !== null) {
        return {node: nextText, offset: 0};
    }
    return {node, offset: clamped};
}

function normalizeInlineFormatWhitespace(root) {
    if (!(root instanceof Node)) {
        return;
    }
    const selection = window.getSelection();
    const originalRange = selection !== null && selection.rangeCount > 0
        ? selection.getRangeAt(0)
        : null;
    const tracked = originalRange !== null
        && (root === originalRange.startContainer || root.contains(originalRange.startContainer))
        ? {
            start: {node: originalRange.startContainer, offset: originalRange.startOffset},
            end: {node: originalRange.endContainer, offset: originalRange.endOffset},
            collapsed: originalRange.collapsed,
        }
        : null;
    const direction = selection?.direction ?? 'none';
    let mutated = false;

    const prepareMutation = (element) => {
        mutated = true;
        if (tracked === null) {
            return;
        }
        const convert = (point) => {
            if (!(point.node instanceof Element)) {
                return;
            }
            const relevant = point.node === element
                || (point.node.contains(element) && isEditableBlock(point.node));
            if (!relevant) {
                return;
            }
            const converted = selectionPointInTextNode(point.node, point.offset);
            point.node = converted.node;
            point.offset = converted.offset;
        };
        convert(tracked.start);
        convert(tracked.end);
    };

    const remapTextSplit = (sourceNode, prefixNode, suffixNode, splitIndex, mode) => {
        if (tracked === null) {
            return;
        }
        const mapPoint = (point) => {
            if (point.node !== sourceNode) {
                return;
            }
            if (mode === 'leading') {
                if (point.offset < splitIndex) {
                    point.node = prefixNode;
                } else {
                    point.node = suffixNode;
                    point.offset -= splitIndex;
                }
                return;
            }
            if (point.offset > splitIndex) {
                point.node = suffixNode;
                point.offset -= splitIndex;
            } else {
                point.node = prefixNode;
            }
        };
        mapPoint(tracked.start);
        mapPoint(tracked.end);
    };

    const elements = [...root.querySelectorAll('*')]
        .filter((element) => shouldTrimInlineFormatWhitespace(element));
    for (let index = elements.length - 1; index >= 0; index--) {
        const element = elements[index];
        if (!element.isConnected) {
            continue;
        }
        const parent = element.parentNode;
        if (parent === null) {
            continue;
        }
        while (true) {
            let first = element.firstChild;
            while (first !== null && first.nodeType === Node.TEXT_NODE && first.nodeValue === '') {
                first = first.nextSibling;
            }
            if (first === null || first.nodeType !== Node.TEXT_NODE) {
                break;
            }
            const value = first.nodeValue ?? '';
            const match = /^\s+/.exec(value);
            if (match === null) {
                break;
            }
            const prefix = match[0];
            if (prefix.length === value.length) {
                prepareMutation(element);
                parent.insertBefore(first, element);
                continue;
            }
            const restNode = document.createTextNode(value.slice(prefix.length));
            prepareMutation(element);
            element.insertBefore(restNode, first.nextSibling);
            remapTextSplit(first, first, restNode, prefix.length, 'leading');
            first.nodeValue = prefix;
            parent.insertBefore(first, element);
            break;
        }
        while (true) {
            let last = element.lastChild;
            while (last !== null && last.nodeType === Node.TEXT_NODE && last.nodeValue === '') {
                last = last.previousSibling;
            }
            if (last === null || last.nodeType !== Node.TEXT_NODE) {
                break;
            }
            const value = last.nodeValue ?? '';
            const match = /\s+$/.exec(value);
            if (match === null) {
                break;
            }
            const suffix = match[0];
            const keepLength = value.length - suffix.length;
            if (keepLength === 0) {
                prepareMutation(element);
                parent.insertBefore(last, element.nextSibling);
                continue;
            }
            const suffixNode = document.createTextNode(suffix);
            prepareMutation(element);
            parent.insertBefore(suffixNode, element.nextSibling);
            remapTextSplit(last, last, suffixNode, keepLength, 'trailing');
            last.nodeValue = value.slice(0, keepLength);
            break;
        }
        const hasMeaningfulContent = (element.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== ''
            || (element.textContent ?? '').includes(ZERO_WIDTH_SPACE)
            || element.querySelector('br:not([data-wysiwyg-placeholder]), img, hr, a, code, strong, em, u, s, .wysiwyg-spoiler') !== null;
        if (!hasMeaningfulContent) {
            prepareMutation(element);
            element.remove();
        }
    }
    if (!mutated || tracked === null || selection === null) {
        return;
    }
    if (tracked !== null && selection !== null) {
        const valid = (node) => node === root || (node instanceof Node && root.contains(node));
        if (valid(tracked.start.node) && valid(tracked.end.node)) {
            const clampOffset = (point) => {
                const node = point.node;
                const max = node.nodeType === Node.TEXT_NODE
                    ? (node.nodeValue?.length ?? 0)
                    : node.childNodes.length;
                return Math.max(0, Math.min(point.offset, max));
            };
            try {
                const restored = document.createRange();
                restored.setStart(tracked.start.node, clampOffset(tracked.start));
                restored.setEnd(tracked.end.node, clampOffset(tracked.end));
                if (tracked.collapsed) {
                    restored.collapse(true);
                }
                if (direction === 'backward' && !restored.collapsed
                    && typeof selection.setBaseAndExtent === 'function') {
                    selection.setBaseAndExtent(
                        restored.endContainer,
                        restored.endOffset,
                        restored.startContainer,
                        restored.startOffset,
                    );
                } else {
                    selection.removeAllRanges();
                    selection.addRange(restored);
                }
            } catch {
                // Leave the browser selection alone if it cannot be restored.
            }
        }
    }
}

function isListItemEmpty(item) {
    return item.textContent.replaceAll(ZERO_WIDTH_SPACE, '').trim() === ''
        && item.querySelector('ul, ol') === null;
}

function isInlineFormatElement(element) {
    if (!(element instanceof Element)) {
        return false;
    }
    const tag = element.tagName;
    return tag === 'STRONG' || tag === 'B' || tag === 'EM' || tag === 'I'
        || tag === 'U' || tag === 'S' || tag === 'DEL' || tag === 'STRIKE'
        || tag === 'A'
        || element.classList.contains('wysiwyg-spoiler')
        || (tag === 'CODE' && element.classList.contains('wysiwyg-inline-code'));
}

function findAncestorMatching(node, surface, predicate) {
    let current = node instanceof Element ? node : node?.parentElement ?? null;
    while (current !== null && current !== surface) {
        if (predicate(current)) {
            return current;
        }
        current = current.parentElement;
    }
    return null;
}

/**
 * Attaches a unified WYSIWYG edit field to a textarea or input. The original
 * control stays in the DOM as the hidden source of truth for forms,
 * validation, drafts, and auto-save. Returns the same editor when called again
 * for the same control.
 *
 * @param {HTMLInputElement|HTMLTextAreaElement} control
 * @param {{ariaLabel?: string, label?: string, className?: string}} [options]
 */
export function attachWysiwygEditor(control, options = {}) {
    if (!(control instanceof HTMLTextAreaElement) && !(control instanceof HTMLInputElement)) {
        throw new TypeError('WYSIWYG editor requires an input or textarea control.');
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
    surface.id = control.id !== '' ? `${control.id}-wysiwyg` : `wysiwyg-surface-${++surfaceIdCounter}`;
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
        focusWithRange();
        saveSelection();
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

    let destroyed = false;
    let lastSyncedValue = null;
    let internalControlUpdate = false;
    let savedRange = null;
    let validationObserver = null;
    let disabledInlineFormat = null;
    let pendingBlockEscape = null;
    let pendingInputSnapshot = null;

    function readRangeInSurface() {
        const selection = window.getSelection();
        if (selection === null || selection.rangeCount === 0) {
            return null;
        }
        const range = selection.getRangeAt(0);
        if (range.commonAncestorContainer === surface || surface.contains(range.commonAncestorContainer)) {
            return range;
        }
        return null;
    }

    function getOrRestoreRange() {
        const current = readRangeInSurface();
        if (current !== null) {
            return current;
        }
        if (savedRange !== null && surface.contains(savedRange.startContainer)
            && surface.contains(savedRange.endContainer)) {
            const selection = window.getSelection();
            if (selection !== null) {
                selection.removeAllRanges();
                selection.addRange(savedRange.cloneRange());
            }
            return savedRange.cloneRange();
        }
        const lastBlock = surface.lastElementChild ?? createEditableParagraph();
        if (lastBlock.parentNode === null) {
            surface.append(lastBlock);
        }
        placeCaretAtEnd(lastBlock);
        const fallback = readRangeInSurface();
        if (fallback !== null) {
            return fallback;
        }
        return document.createRange();
    }

    function focusWithRange() {
        const range = getOrRestoreRange();
        surface.focus({preventScroll: true});
        const selection = window.getSelection();
        if (selection !== null) {
            selection.removeAllRanges();
            selection.addRange(range);
        }
        return range;
    }

    function getStateRange() {
        const current = readRangeInSurface();
        if (current !== null) {
            return current;
        }
        if (savedRange !== null && surface.contains(savedRange.startContainer)
            && surface.contains(savedRange.endContainer)) {
            return savedRange.cloneRange();
        }
        return null;
    }

    function commandIsActive(command, range) {
        const start = range.startContainer;
        const end = range.endContainer;
        const collapsed = range.collapsed;
        const boundaryTarget = collapsed ? boundaryInlineFormatElement(range) : null;
        const within = (predicate) => {
            const startMatch = findAncestorMatching(start, surface, predicate);
            if (startMatch === null) {
                return boundaryTarget !== null && predicate(boundaryTarget);
            }
            if (collapsed) {
                return true;
            }
            return findAncestorMatching(end, surface, predicate) !== null;
        };
        switch (command) {
            case 'bold':
                return within((el) => el.tagName === 'STRONG' || el.tagName === 'B');
            case 'italic':
                return within((el) => el.tagName === 'EM' || el.tagName === 'I');
            case 'underline':
                return within((el) => el.tagName === 'U');
            case 'strikethrough':
                return within((el) => el.tagName === 'S' || el.tagName === 'DEL' || el.tagName === 'STRIKE');
            case 'spoiler':
                return within((el) => el.classList.contains('wysiwyg-spoiler'));
            case 'inline-code':
                return within((el) => el.tagName === 'CODE' && el.classList.contains('wysiwyg-inline-code'));
            case 'code-block':
                return within((el) => el.tagName === 'PRE');
            case 'blockquote':
                return within((el) => el.matches('blockquote.wysiwyg-blockquote'));
            case 'heading': {
                const block = closestEditableBlock(start, surface);
                return block !== null && block.classList.contains('wysiwyg-heading');
            }
            case 'bullet-list': {
                const list = closestList(start, surface);
                return list !== null && list.tagName === 'UL';
            }
            case 'ordered-list': {
                const list = closestList(start, surface);
                return list !== null && list.tagName === 'OL';
            }
            default:
                return false;
        }
    }

    function updateToolbarState() {
        if (destroyed) {
            return;
        }
        const range = getStateRange();
        if (disabledInlineFormat !== null && range !== null
            && !rangesHaveSameBoundaries(range, disabledInlineFormat.range)) {
            disabledInlineFormat = null;
        }
        if (pendingBlockEscape !== null && range !== null
            && !rangesHaveSameBoundaries(range, pendingBlockEscape.range)) {
            pendingBlockEscape = null;
        }
        const suppressInline = disabledInlineFormat !== null && range !== null
            && rangesHaveSameBoundaries(range, disabledInlineFormat.range);
        const suppressBlock = pendingBlockEscape !== null && range !== null
            && rangesHaveSameBoundaries(range, pendingBlockEscape.range);
        for (const [name, button] of toolbarButtons) {
            let active = range !== null && commandIsActive(name, range);
            if (suppressInline && INLINE_FORMAT_COMMANDS.has(name)) {
                active = false;
            }
            if (suppressBlock && BLOCK_FORMAT_COMMANDS.has(name)) {
                active = false;
            }
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
            button.classList.toggle('wysiwyg-toolbar-button--active', active);
        }
    }

    function inlineFormatAncestors(node) {
        const ancestors = [];
        let current = node instanceof Element ? node : node?.parentElement ?? null;
        while (current !== null && current !== surface) {
            if (isInlineFormatElement(current)) {
                ancestors.push(current);
            }
            current = current.parentElement;
        }
        return ancestors;
    }

    function activeInlineFormatTarget(range) {
        const startAncestors = inlineFormatAncestors(range.startContainer);
        if (range.collapsed) {
            return startAncestors[startAncestors.length - 1] ?? boundaryInlineFormatElement(range);
        }
        const endAncestors = inlineFormatAncestors(range.endContainer);
        const common = startAncestors.filter((element) => endAncestors.includes(element));
        if (common.length > 0) {
            return common[common.length - 1];
        }
        if (endAncestors.length > 0) {
            return endAncestors[endAncestors.length - 1];
        }
        return startAncestors[startAncestors.length - 1] ?? null;
    }

    function activeBlockFormattingAt(node) {
        const block = closestEditableBlock(node, surface);
        if (block === null) {
            return null;
        }
        if (block.classList.contains('wysiwyg-heading') || block.tagName === 'PRE') {
            return block;
        }
        if (findAncestorMatching(
            block,
            surface,
            (element) => element.matches('blockquote.wysiwyg-blockquote'),
        ) !== null) {
            return block;
        }
        if (block.tagName === 'LI' && closestList(block, surface) !== null) {
            return block;
        }
        return null;
    }

    function topLevelBlockFor(block) {
        let current = block;
        while (current.parentElement !== null && current.parentElement !== surface) {
            current = current.parentElement;
        }
        return current.parentNode === surface ? current : null;
    }

    function moveCaretToPlainParagraphAfter(block) {
        const top = topLevelBlockFor(block);
        if (top !== null) {
            const next = top.nextElementSibling;
            if (next instanceof Element && next.tagName === 'P'
                && !next.classList.contains('wysiwyg-heading')
                && !next.classList.contains('wysiwyg-subtext')
                && blockIsEmptyForCleanup(next)) {
                ensurePlaceholder(next);
                placeCaretInBlockStartVisible(next);
                return;
            }
        }
        const paragraph = createEditableParagraph();
        if (top === null) {
            surface.append(paragraph);
        } else {
            top.after(paragraph);
        }
        placeCaretAtStart(paragraph);
    }

    function insertPendingBlockEscapeText(data) {
        const pending = pendingBlockEscape;
        if (pending === null) {
            return false;
        }
        const top = pending.topBlock;
        const previousRaw = String(control.value ?? '');
        const paragraph = makeElement('p', 'wysiwyg-paragraph');
        const text = document.createTextNode(data);
        paragraph.append(text);
        const reuse = pending.reuseParagraph;
        if (reuse instanceof Element && reuse.isConnected) {
            reuse.replaceChildren(text);
            paragraph.remove();
        } else if (top !== null && top.isConnected) {
            top.after(paragraph);
        } else {
            surface.append(paragraph);
        }
        if (maxLength !== null && !maxLengthAllowsRaw(serializeSurface(surface), previousRaw)) {
            if (reuse instanceof Element && reuse.isConnected) {
                reuse.replaceChildren(createPlaceholderBreak());
            } else {
                paragraph.remove();
            }
            return false;
        }
        pendingBlockEscape = null;
        placeCaret(text, data.length);
        syncFromSurface();
        return true;
    }

    function capturePendingBlockEscapeState(pending) {
        if (pending === null) {
            return null;
        }
        const topBlockPath = selectionPathForNode(pending.topBlock);
        const blockFormatPath = selectionPathForNode(pending.blockFormat);
        if (topBlockPath === null || blockFormatPath === null) {
            return null;
        }
        return {
            topBlockPath,
            blockFormatPath,
            reuseParagraphPath: pending.reuseParagraph instanceof Node
                ? selectionPathForNode(pending.reuseParagraph)
                : null,
        };
    }

    function restorePendingBlockEscapeState(state) {
        if (state === null) {
            pendingBlockEscape = null;
            return;
        }
        const topBlock = resolveSurfacePath(state.topBlockPath);
        const blockFormat = resolveSurfacePath(state.blockFormatPath);
        const range = readRangeInSurface();
        if (!(topBlock instanceof Element) || !(blockFormat instanceof Element) || range === null) {
            pendingBlockEscape = null;
            return;
        }
        const reuseParagraph = state.reuseParagraphPath !== null
            ? resolveSurfacePath(state.reuseParagraphPath)
            : null;
        pendingBlockEscape = {
            topBlock,
            range: range.cloneRange(),
            blockFormat,
            reuseParagraph: reuseParagraph instanceof Element ? reuseParagraph : null,
        };
    }

    function materializePendingBlockEscapeTarget() {
        const pending = pendingBlockEscape;
        if (pending === null) {
            return null;
        }
        pendingBlockEscape = null;
        const reuse = pending.reuseParagraph;
        if (reuse instanceof Element && reuse.isConnected) {
            reuse.replaceChildren(createPlaceholderBreak());
            ensurePlaceholder(reuse);
            placeCaretInBlockStartVisible(reuse);
            return reuse;
        }
        const paragraph = createEditableParagraph();
        const top = pending.topBlock;
        if (top !== null && top.isConnected) {
            top.after(paragraph);
        } else {
            surface.append(paragraph);
        }
        placeCaretInBlockStartVisible(paragraph);
        return paragraph;
    }

    function rangesHaveSameBoundaries(first, second) {
        return first.startContainer === second.startContainer
            && first.startOffset === second.startOffset
            && first.endContainer === second.endContainer
            && first.endOffset === second.endOffset;
    }

    function boundaryInlineFormatElement(range) {
        if (!range.collapsed) {
            return null;
        }
        const node = range.startContainer;
        if (node.nodeType === Node.TEXT_NODE) {
            const value = (node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
            if (value !== '') {
                return null;
            }
            let previous = node.previousSibling;
            while (previous !== null && previous.nodeType === Node.TEXT_NODE
                && (previous.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === '') {
                previous = previous.previousSibling;
            }
            if (previous instanceof Element && isInlineFormatElement(previous)) {
                return previous;
            }
            return null;
        }
        if (node instanceof Element && node !== surface && range.startOffset > 0) {
            const previous = node.childNodes[range.startOffset - 1];
            if (previous instanceof Element && isInlineFormatElement(previous)) {
                return previous;
            }
        }
        return null;
    }

    function liftPlainTextNodeOutOfInlineFormats(node) {
        let current = node;
        while (current.parentElement !== null && current.parentElement !== surface
            && isInlineFormatElement(current.parentElement)) {
            const ancestor = current.parentElement;
            const parent = ancestor.parentElement;
            if (parent === null) {
                break;
            }
            const beforeClone = ancestor.cloneNode(false);
            const afterClone = ancestor.cloneNode(false);
            while (ancestor.firstChild !== null && ancestor.firstChild !== current) {
                beforeClone.append(ancestor.firstChild);
            }
            if (ancestor.firstChild !== current) {
                break;
            }
            ancestor.removeChild(current);
            while (ancestor.firstChild !== null) {
                afterClone.append(ancestor.firstChild);
            }
            const replacements = [];
            const keepClone = (clone) => (
                clone.textContent.replaceAll(ZERO_WIDTH_SPACE, '') !== ''
                || (clone.textContent ?? '').includes(ZERO_WIDTH_SPACE)
                || clone.querySelector('br, code, a, strong, em, u, s, .wysiwyg-spoiler') !== null
            );
            if (keepClone(beforeClone)) {
                replacements.push(beforeClone);
            }
            replacements.push(current);
            if (keepClone(afterClone)) {
                replacements.push(afterClone);
            }
            ancestor.replaceWith(...replacements);
        }
    }

    function insertPlainTextBreakingFormats(range, text) {
        range.deleteContents();
        const splitMetadata = captureInsertionTextMetadata(range);
        const plainNode = document.createTextNode(text);
        range.insertNode(plainNode);
        restoreInsertionTextMetadata(splitMetadata, plainNode);
        liftPlainTextNodeOutOfInlineFormats(plainNode);
        placeCaret(plainNode, text.length);
        return plainNode;
    }

    function captureInsertionTextMetadata(range) {
        if (range === null || !range.collapsed || range.startContainer.nodeType !== Node.TEXT_NODE) {
            return null;
        }
        const node = range.startContainer;
        const metadata = textNodeSourceMetadata.get(node);
        if (metadata === undefined) {
            return null;
        }
        const raw = node.nodeValue ?? '';
        const offset = raw.includes(ZERO_WIDTH_SPACE)
            ? raw.slice(0, range.startOffset).replaceAll(ZERO_WIDTH_SPACE, '').length
            : range.startOffset;
        const rendered = metadata.rendered;
        const pieces = metadata.pieces ?? buildTextSourceMetadata(metadata.source).pieces;
        if (offset < 0 || offset > rendered.length
            || !Array.isArray(pieces) || pieces.length !== rendered.length) {
            return null;
        }
        return {node, offset, rendered, pieces};
    }

    function restoreInsertionTextMetadata(captured, insertedNode) {
        if (captured === null) {
            return;
        }
        const {node, offset, rendered, pieces} = captured;
        const assign = (target, start, end) => {
            if (!(target instanceof Text)) {
                return;
            }
            const value = (target.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
            const expectedRendered = rendered.slice(start, end);
            if (value !== expectedRendered) {
                return;
            }
            const targetPieces = pieces.slice(start, end);
            textNodeSourceMetadata.set(target, {
                rendered: expectedRendered,
                source: targetPieces.join(''),
                pieces: targetPieces,
            });
        };
        if (node.isConnected) {
            assign(node, 0, offset);
        }
        const rightNode = insertedNode?.nextSibling;
        if (rightNode instanceof Text) {
            assign(rightNode, offset, rendered.length);
        }
    }

    function stripZeroWidthSentinels() {
        const walker = document.createTreeWalker(surface, NodeFilter.SHOW_TEXT);
        const nodes = [];
        while (walker.nextNode()) {
            const node = walker.currentNode;
            const value = node.nodeValue ?? '';
            if (value.includes(ZERO_WIDTH_SPACE) && value.replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                nodes.push(node);
            }
        }
        if (nodes.length === 0) {
            for (const pre of surface.querySelectorAll('pre')) {
                ensureCodeBlockEditable(pre);
            }
            return;
        }
        const selection = window.getSelection();
        const range = selection !== null && selection.rangeCount > 0 ? selection.getRangeAt(0) : null;
        const adjusted = new Map();
        if (range !== null) {
            for (const node of nodes) {
                const value = node.nodeValue ?? '';
                const adjustOffset = (offset) => offset - (value.slice(0, offset).match(/\u200b/g)?.length ?? 0);
                if (range.startContainer === node) {
                    adjusted.set(node, {
                        ...adjusted.get(node),
                        start: adjustOffset(range.startOffset),
                    });
                }
                if (range.endContainer === node) {
                    adjusted.set(node, {
                        ...adjusted.get(node),
                        end: adjustOffset(range.endOffset),
                    });
                }
            }
        }
        for (const node of nodes) {
            node.nodeValue = (node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '');
        }
        if (range !== null && selection !== null) {
            const startNode = range.startContainer;
            const endNode = range.endContainer;
            const startOffset = adjusted.get(startNode)?.start ?? range.startOffset;
            const endOffset = adjusted.get(endNode)?.end ?? range.endOffset;
            const restored = document.createRange();
            try {
                restored.setStart(startNode, Math.min(startOffset, startNode.nodeValue?.length ?? startOffset));
                restored.setEnd(endNode, Math.min(endOffset, endNode.nodeValue?.length ?? endOffset));
                if (range.collapsed) {
                    restored.collapse(true);
                }
                selection.removeAllRanges();
                selection.addRange(restored);
            } catch {
                // Leave the browser selection alone if the boundaries cannot be restored.
            }
        }
        for (const pre of surface.querySelectorAll('pre')) {
            ensureCodeBlockEditable(pre);
        }
    }

    function removeUnusedSentinelTextNodes(root) {
        const selection = window.getSelection();
        const anchor = selection !== null && selection.rangeCount > 0
            ? selection.getRangeAt(0).startContainer
            : null;
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        const nodes = [];
        while (walker.nextNode()) {
            const node = walker.currentNode;
            if (node !== anchor && isSentinelOnlyTextNode(node)) {
                nodes.push(node);
            }
        }
        for (const node of nodes) {
            node.remove();
        }
    }

    function repairDisabledFormatInput(event) {
        const range = readRangeInSurface();
        const data = event?.data;
        if (range !== null && range.collapsed && range.startContainer.nodeType === Node.TEXT_NODE
            && typeof data === 'string' && data.length > 0
            && (event.inputType === undefined || event.inputType === ''
                || event.inputType.startsWith('insert'))) {
            const node = range.startContainer;
            const endOffset = range.startOffset;
            const startOffset = endOffset - data.length;
            if (startOffset >= 0 && node.nodeValue.slice(startOffset, endOffset) === data) {
                const insertedRange = document.createRange();
                insertedRange.setStart(node, startOffset);
                insertedRange.setEnd(node, endOffset);
                let parent = node.parentElement;
                let insideFormat = false;
                while (parent !== null && parent !== surface) {
                    if (isInlineFormatElement(parent)) {
                        insideFormat = true;
                        break;
                    }
                    parent = parent.parentElement;
                }
                if (insideFormat) {
                    const fragment = insertedRange.extractContents();
                    const text = fragmentPlainText(fragment);
                    const plainNode = document.createTextNode(text);
                    insertedRange.insertNode(plainNode);
                    liftPlainTextNodeOutOfInlineFormats(plainNode);
                    placeCaret(plainNode, text.length);
                }
            }
        }
        disabledInlineFormat = null;
    }

    function blockIsEmptyForCleanup(block) {
        if (!(block instanceof Element)) {
            return false;
        }
        if (block.tagName === 'PRE') {
            const code = block.querySelector('code') ?? block;
            return (code.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === ''
                && code.querySelector('img, hr') === null;
        }
        if (!block.matches('p, li')) {
            return false;
        }
        if (block.tagName === 'LI' && block.querySelector('ul, ol') !== null) {
            return false;
        }
        if (block.querySelector('img, hr') !== null) {
            return false;
        }
        return (block.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === '';
    }

    function wrapNodeInEditableBlock(node) {
        const parent = node.parentElement;
        if (parent === null) {
            return null;
        }
        if (parent.matches('ul, ol')) {
            const item = document.createElement('li');
            node.replaceWith(item);
            item.append(node);
            return item;
        }
        if (parent.matches('blockquote.wysiwyg-blockquote, blockquote')) {
            const paragraph = makeElement('p', 'wysiwyg-paragraph');
            node.replaceWith(paragraph);
            paragraph.append(node);
            return paragraph;
        }
        if (parent.tagName === 'PRE') {
            const paragraph = makeElement('p', 'wysiwyg-paragraph');
            node.remove();
            parent.after(paragraph);
            paragraph.append(node);
            return paragraph;
        }
        const paragraph = makeElement('p', 'wysiwyg-paragraph');
        node.replaceWith(paragraph);
        paragraph.append(node);
        return paragraph;
    }

    function collectAffectedBlocks(range) {
        const blocks = [];
        if (range.collapsed) {
            return blocks;
        }
        for (const block of surface.querySelectorAll('p, li, pre')) {
            try {
                if (range.intersectsNode(block)) {
                    blocks.push(block);
                }
            } catch {
                // Ignore blocks whose boundaries cannot be intersected.
            }
        }
        return blocks;
    }

    function normalizePlainTextInsertion(plainNode, affectedBlocks) {
        wrapStraySurfaceNodes(surface);
        let plainBlock = closestEditableBlock(plainNode, surface);
        if (plainBlock === null) {
            plainBlock = wrapNodeInEditableBlock(plainNode);
        }
        if (plainBlock !== null) {
            pruneEmptyInlineWrappers(plainBlock);
            removeUnusedSentinelTextNodes(plainBlock);
            ensurePlaceholder(plainBlock);
            if (plainNode.isConnected && plainNode.nodeType === Node.TEXT_NODE) {
                placeCaret(plainNode, (plainNode.nodeValue ?? '').length);
            }
        }
        for (const block of affectedBlocks) {
            if (!block.isConnected || block === plainBlock) {
                continue;
            }
            pruneEmptyInlineWrappers(block);
            if (blockIsEmptyForCleanup(block)) {
                block.remove();
            }
        }
        cleanupEmptyLists();
        for (const quote of [...surface.querySelectorAll('blockquote.wysiwyg-blockquote')]) {
            if ((quote.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === ''
                && quote.querySelector('p, li, pre, hr, img') === null) {
                quote.remove();
            }
        }
        ensureTrailingEditableBlock(surface);
        refreshTextNodeSourceMetadata(surface);
    }

    function adjacentEditableBlockSibling(node, direction) {
        let sibling = direction > 0 ? node.nextElementSibling : node.previousElementSibling;
        while (sibling !== null) {
            if (isEditableBlock(sibling)) {
                return sibling;
            }
            const nested = [...sibling.querySelectorAll('p, li, pre')];
            if (nested.length > 0) {
                return direction > 0 ? nested[0] : nested[nested.length - 1];
            }
            if (sibling.matches('hr, .wysiwyg-hr')) {
                return null;
            }
            sibling = direction > 0 ? sibling.nextElementSibling : sibling.previousElementSibling;
        }
        return null;
    }

    function placeMarkerAtBlockEdge(marker, block, atEnd) {
        if (block.tagName === 'PRE') {
            const code = block.querySelector('code') ?? block;
            if (atEnd) {
                code.append(marker);
            } else {
                code.insertBefore(marker, code.firstChild);
            }
            return;
        }
        if (block.tagName === 'LI') {
            if (atEnd) {
                const nested = [...block.children].find((child) => isListElement(child)) ?? null;
                if (nested !== null) {
                    block.insertBefore(marker, nested);
                } else {
                    block.append(marker);
                }
            } else {
                block.insertBefore(marker, block.firstChild);
            }
            return;
        }
        if (atEnd) {
            block.append(marker);
        } else {
            block.insertBefore(marker, block.firstChild);
        }
    }

    function visibleInlineTextNodes(block) {
        const nodes = [];
        const walk = (parent) => {
            for (const child of parent.childNodes) {
                if (child.nodeType === Node.TEXT_NODE) {
                    if ((child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                        nodes.push(child);
                    }
                    continue;
                }
                if (!(child instanceof Element)) {
                    continue;
                }
                if (isListElement(child) || child.tagName === 'BR') {
                    continue;
                }
                walk(child);
            }
        };
        walk(block);
        return nodes;
    }

    function normalizeBlockTrailingBreakAfterDeletion(block, ensureVisibleCaret = false) {
        if (!(block instanceof Element) || block.tagName === 'PRE') {
            return false;
        }
        if (block.tagName === 'LI' && block.querySelector('ul, ol') !== null) {
            return false;
        }
        while (block.lastChild !== null && isEmptyTextNode(block.lastChild)) {
            block.lastChild.remove();
        }
        normalizeInlineWrapperEdgeBreaks(block);
        while (block.lastChild !== null && isEmptyTextNode(block.lastChild)) {
            block.lastChild.remove();
        }
        const last = block.lastChild;
        if (!(last instanceof Element && last.tagName === 'BR'
            && !last.hasAttribute(PLACEHOLDER_ATTRIBUTE))) {
            return false;
        }
        ensurePlaceholder(block);
        if (ensureVisibleCaret) {
            const placeholder = [...block.childNodes].find((node) => (
                node instanceof Element && node.tagName === 'BR'
                && node.hasAttribute(PLACEHOLDER_ATTRIBUTE)
            )) ?? null;
            let sentinel = placeholder !== null ? placeholder.previousSibling : last.nextSibling;
            if (!(sentinel !== null && sentinel.nodeType === Node.TEXT_NODE
                && isSentinelOnlyTextNode(sentinel))) {
                sentinel = document.createTextNode(ZERO_WIDTH_SPACE);
                if (placeholder !== null) {
                    block.insertBefore(sentinel, placeholder);
                } else {
                    last.after(sentinel);
                }
            }
            placeCaret(sentinel, (sentinel.nodeValue ?? '').length);
        }
        return true;
    }

    function isEmptyBlockquoteElement(blockquote) {
        if (!(blockquote instanceof Element)
            || !blockquote.matches('blockquote.wysiwyg-blockquote, blockquote')) {
            return false;
        }
        return (blockquote.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === ''
            && blockquote.querySelector(
                'p, li, pre, hr, img, ul, ol, br:not([data-wysiwyg-placeholder])',
            ) === null;
    }

    function isEmptyParagraphForCleanup(block) {
        return block instanceof Element && block.tagName === 'P'
            && !block.classList.contains('wysiwyg-heading')
            && !block.classList.contains('wysiwyg-subtext')
            && blockIsEmptyForCleanup(block);
    }

    function isUnrepresentableEmptyParagraph(block) {
        if (!isEmptyParagraphForCleanup(block)) {
            return false;
        }
        const parent = block.parentElement;
        if (parent === surface) {
            return block !== surface.lastElementChild;
        }
        if (parent instanceof Element
            && parent.matches('blockquote.wysiwyg-blockquote, blockquote')) {
            const hasOtherContent = [...parent.children].some((child) => {
                if (child === block) {
                    return false;
                }
                if (child.tagName === 'P' && blockIsEmptyForCleanup(child)) {
                    return false;
                }
                return (child.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== ''
                    || child.querySelector('img, hr, br:not([data-wysiwyg-placeholder])') !== null;
            });
            if (!hasOtherContent) {
                return true;
            }
            return block.nextElementSibling !== null;
        }
        return false;
    }

    function hasInlineContentExcludingNestedLists(block) {
        for (const child of block.childNodes) {
            if (child.nodeType === Node.TEXT_NODE) {
                if ((child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                    return true;
                }
                continue;
            }
            if (!(child instanceof Element)) {
                continue;
            }
            if (isListElement(child)) {
                continue;
            }
            if (child.tagName === 'BR') {
                if (!child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                    return true;
                }
                continue;
            }
            if (child.tagName === 'IMG' || child.tagName === 'HR') {
                return true;
            }
            if (hasInlineContentExcludingNestedLists(child)) {
                return true;
            }
        }
        return false;
    }

    function normalizeEmptyNestedListItemAfterDeletion(block) {
        if (!(block instanceof Element) || block.tagName !== 'LI') {
            return null;
        }
        const nestedList = [...block.children].find((child) => isListElement(child)) ?? null;
        if (nestedList === null || hasInlineContentExcludingNestedLists(block)) {
            return null;
        }
        for (const child of [...block.childNodes]) {
            if (child === nestedList) {
                continue;
            }
            if (child.nodeType === Node.TEXT_NODE
                && (child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === '') {
                child.remove();
                continue;
            }
            if (child instanceof Element && child.tagName === 'BR'
                && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                child.remove();
                continue;
            }
            if (child instanceof Element && isInlineWrapperElement(child)
                && !inlineWrapperHasContent(child)) {
                child.remove();
            }
        }
        const firstNested = nestedList.querySelector('li');
        if (firstNested === null) {
            return null;
        }
        placeCaretInBlockStartVisible(firstNested);
        return firstNested;
    }

    function normalizeEmptyCaretBlockAfterDeletion() {
        const range = readRangeInSurface();
        if (range === null || !range.collapsed) {
            return null;
        }
        const block = closestEditableBlock(range.startContainer, surface);
        if (block === null) {
            return null;
        }
        if (block.tagName === 'LI') {
            return normalizeEmptyNestedListItemAfterDeletion(block);
        }
        if (!isUnrepresentableEmptyParagraph(block)) {
            return null;
        }
        const nextBlock = adjacentEditableBlockForWord(block, 1);
        const previousBlock = nextBlock === null ? adjacentEditableBlockForWord(block, -1) : null;
        block.remove();
        if (nextBlock !== null && nextBlock.isConnected) {
            placeCaretInBlockStartVisible(nextBlock);
            return nextBlock;
        }
        if (previousBlock !== null && previousBlock.isConnected) {
            placeCaretInBlockEndVisible(previousBlock);
            return previousBlock;
        }
        ensureTrailingEditableBlock(surface);
        const fallback = surface.querySelector('p, li, pre') ?? createEditableParagraph();
        if (fallback.parentNode === null) {
            surface.append(fallback);
        }
        placeCaretInBlockStartVisible(fallback);
        return fallback;
    }

    function ensureVisibleCaretSentinel() {
        let range = readRangeInSurface();
        if (range === null || !range.collapsed || range.getClientRects().length > 0) {
            return false;
        }
        if (range.startContainer.nodeType === Node.TEXT_NODE
            && isInsideCode(range.startContainer, surface)
            && range.startOffset === (range.startContainer.nodeValue ?? '').length
            && (range.startContainer.nodeValue ?? '').endsWith('\n')) {
            const node = range.startContainer;
            const trimmed = (node.nodeValue ?? '').replace(/\n+$/, '');
            node.nodeValue = trimmed;
            placeCaret(node, trimmed.length);
            range = readRangeInSurface();
            if (range !== null && range.getClientRects().length > 0) {
                return true;
            }
        }
        if (range === null || !range.collapsed || range.getClientRects().length > 0) {
            return false;
        }
        const start = range.startContainer;
        if (start.nodeType === Node.TEXT_NODE && isSentinelOnlyTextNode(start)) {
            return false;
        }
        const sentinel = document.createTextNode(ZERO_WIDTH_SPACE);
        const insertionRange = range.cloneRange();
        insertionRange.collapse(true);
        try {
            insertionRange.insertNode(sentinel);
        } catch {
            return false;
        }
        placeCaret(sentinel, 1);
        return true;
    }

    function normalizeTrailingBreakAfterDeletion(event) {
        const inputType = typeof event?.inputType === 'string' ? event.inputType : '';
        if (!inputType.startsWith('delete')) {
            return;
        }
        const range = readRangeInSurface();
        for (const block of surface.querySelectorAll('p, li')) {
            if (block.tagName === 'LI' && block.querySelector('ul, ol') !== null) {
                continue;
            }
            if (range !== null && !block.contains(range.startContainer)) {
                continue;
            }
            while (block.lastChild !== null && isEmptyTextNode(block.lastChild)) {
                block.lastChild.remove();
            }
            const last = block.lastChild;
            if (!(last instanceof Element && last.tagName === 'BR'
                && !last.hasAttribute(PLACEHOLDER_ATTRIBUTE))) {
                continue;
            }
            last.remove();
            const newLast = block.lastChild;
            if (newLast instanceof Element && newLast.tagName === 'BR'
                && !newLast.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                ensurePlaceholder(block);
                const placeholder = [...block.childNodes].find((node) => (
                    node instanceof Element && node.tagName === 'BR'
                    && node.hasAttribute(PLACEHOLDER_ATTRIBUTE)
                )) ?? null;
                const sentinel = document.createTextNode(ZERO_WIDTH_SPACE);
                if (placeholder !== null) {
                    block.insertBefore(sentinel, placeholder);
                } else {
                    newLast.after(sentinel);
                }
                placeCaret(sentinel, 1);
            } else if (newLast !== null && newLast.nodeType === Node.TEXT_NODE
                && (newLast.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                placeCaret(newLast, (newLast.nodeValue ?? '').length);
            }
        }
    }

    function ensureVisibleCaretInEmptyBlock() {
        const range = readRangeInSurface();
        if (range === null || !range.collapsed) {
            return;
        }
        const block = closestEditableBlock(range.startContainer, surface);
        if (block === null || block.tagName === 'PRE') {
            return;
        }
        if (block.tagName === 'LI' && block.querySelector('ul, ol') !== null) {
            return;
        }
        if ((block.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
            return;
        }
        if (block.querySelector('img, hr') !== null) {
            return;
        }
        if (block.querySelector('br[data-wysiwyg-placeholder]') === null) {
            return;
        }
        if (range.getClientRects().length > 0) {
            return;
        }
        const sentinel = ensureEmptyBlockCaretNode(block);
        placeCaret(sentinel, 1);
    }

    function ensureEmptyBlockCaretNode(block) {
        ensurePlaceholder(block);
        let sentinel = [...block.childNodes].find((node) => (
            node.nodeType === Node.TEXT_NODE
            && (node.nodeValue ?? '').includes(ZERO_WIDTH_SPACE)
            && (node.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === ''
        )) ?? null;
        if (sentinel === null) {
            sentinel = document.createTextNode(ZERO_WIDTH_SPACE);
            const placeholder = [...block.childNodes].find((node) => (
                node instanceof Element && node.tagName === 'BR'
                && node.hasAttribute(PLACEHOLDER_ATTRIBUTE)
            )) ?? null;
            const nestedList = [...block.childNodes].find((node) => (
                node instanceof Element && isListElement(node)
            )) ?? null;
            if (placeholder !== null) {
                block.insertBefore(sentinel, placeholder);
            } else if (nestedList !== null) {
                block.insertBefore(sentinel, nestedList);
            } else {
                block.append(sentinel);
            }
        }
        return sentinel;
    }

    function placeCaretInBlockStartVisible(block) {
        if (block === null) {
            return false;
        }
        if (block.tagName === 'PRE') {
            ensureCodeBlockEditable(block);
            placeCaretAtStart(block);
            return true;
        }
        const textNodes = visibleInlineTextNodes(block);
        if (textNodes.length > 0) {
            placeCaret(textNodes[0], 0);
            return true;
        }
        const sentinel = ensureEmptyBlockCaretNode(block);
        placeCaret(sentinel, 1);
        return true;
    }

    function placeCaretInBlockEndVisible(block) {
        if (block === null) {
            return false;
        }
        if (block.tagName === 'PRE') {
            ensureCodeBlockEditable(block);
            placeCaretAtEnd(block);
            return true;
        }
        const textNodes = visibleInlineTextNodes(block);
        if (textNodes.length > 0) {
            const last = textNodes[textNodes.length - 1];
            placeCaret(last, (last.nodeValue ?? '').length);
            return true;
        }
        const sentinel = ensureEmptyBlockCaretNode(block);
        placeCaret(sentinel, 1);
        return true;
    }

    function normalizeSelectionDeletion(range, affectedBlocks, ensureVisibleEmptyCaret = false) {
        range.deleteContents();
        range.collapse(true);
        const marker = document.createComment('wysiwyg-caret');
        range.insertNode(marker);
        let activeBlock = closestEditableBlock(marker, surface);
        if (activeBlock === null) {
            const container = marker.parentNode;
            const previousBlock = container instanceof Element
                ? adjacentEditableBlockSibling(marker, -1)
                : null;
            const nextBlock = container instanceof Element
                ? adjacentEditableBlockSibling(marker, 1)
                : null;
            let targetBlock = null;
            if (previousBlock !== null && !blockIsEmptyForCleanup(previousBlock)) {
                targetBlock = previousBlock;
                marker.remove();
                placeMarkerAtBlockEdge(marker, targetBlock, true);
            } else if (nextBlock !== null) {
                targetBlock = nextBlock;
                marker.remove();
                placeMarkerAtBlockEdge(marker, targetBlock, false);
            } else if (previousBlock !== null) {
                targetBlock = previousBlock;
                marker.remove();
                placeMarkerAtBlockEdge(marker, targetBlock, true);
            }
            activeBlock = targetBlock ?? wrapNodeInEditableBlock(marker);
        }
        const ancestorBlocks = [];
        let ancestor = activeBlock !== null ? activeBlock.parentElement : null;
        while (ancestor !== null && ancestor !== surface) {
            if (isEditableBlock(ancestor)) {
                ancestorBlocks.push(ancestor);
            }
            ancestor = ancestor.parentElement;
        }
        const previousBlockReference = activeBlock?.previousElementSibling ?? null;
        const nextBlockReference = activeBlock?.nextElementSibling ?? null;
        for (const block of affectedBlocks) {
            if (!block.isConnected) {
                continue;
            }
            pruneEmptyInlineWrappers(block, marker);
            if (!block.contains(marker) && blockIsEmptyForCleanup(block)) {
                block.remove();
            }
        }
        if (activeBlock !== null) {
            pruneEmptyInlineWrappers(activeBlock, marker);
        }
        cleanupEmptyLists();
        for (const quote of [...surface.querySelectorAll('blockquote.wysiwyg-blockquote')]) {
            if ((quote.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === ''
                && quote.querySelector('p, li, pre, hr, img') === null) {
                quote.remove();
            }
        }
        const markerParent = marker.parentNode;
        const markerIndex = markerParent === null ? 0 : [...markerParent.childNodes].indexOf(marker);
        const markerConnected = marker.isConnected
            && markerParent !== null && markerParent.isConnected;
        const previousSibling = marker.previousSibling;
        const nextSibling = marker.nextSibling;
        if (markerParent !== null) {
            marker.remove();
        }
        let finalBlock = activeBlock !== null && activeBlock.isConnected ? activeBlock : null;
        let fallbackPosition = null;
        if (finalBlock === null) {
            const ancestorBlock = ancestorBlocks.find((block) => block.isConnected) ?? null;
            if (ancestorBlock !== null) {
                finalBlock = ancestorBlock;
                fallbackPosition = 'end';
            } else {
                const nextBlock = nextBlockReference !== null && nextBlockReference.isConnected
                    ? nextBlockReference
                    : null;
                const previousBlock = previousBlockReference !== null && previousBlockReference.isConnected
                    ? previousBlockReference
                    : null;
                if (nextBlock !== null) {
                    finalBlock = nextBlock;
                    fallbackPosition = 'start';
                } else if (previousBlock !== null) {
                    finalBlock = previousBlock;
                    fallbackPosition = 'end';
                } else {
                    finalBlock = closestEditableBlock(markerParent, surface)
                        ?? surface.querySelector('p, li, pre')
                        ?? null;
                    if (finalBlock === null) {
                        finalBlock = createEditableParagraph();
                        surface.append(finalBlock);
                    }
                    fallbackPosition = 'start';
                }
            }
        }
        let caretRange = null;
        if (finalBlock === activeBlock && markerConnected) {
            let caretNode = null;
            let caretOffset = 0;
            if (previousSibling !== null && previousSibling.isConnected) {
                if (previousSibling.nodeType === Node.TEXT_NODE
                    && (previousSibling.nodeValue ?? '') !== '') {
                    caretNode = previousSibling;
                    caretOffset = (previousSibling.nodeValue ?? '').length;
                } else if (previousSibling instanceof Element && isInlineFormatElement(previousSibling)) {
                    const walker = document.createTreeWalker(previousSibling, NodeFilter.SHOW_TEXT);
                    let lastText = null;
                    while (walker.nextNode()) {
                        lastText = walker.currentNode;
                    }
                    if (lastText !== null) {
                        caretNode = lastText;
                        caretOffset = (lastText.nodeValue ?? '').length;
                    }
                }
            }
            if (caretNode === null && nextSibling !== null && nextSibling.isConnected
                && nextSibling.nodeType === Node.TEXT_NODE
                && (nextSibling.nodeValue ?? '') !== '') {
                caretNode = nextSibling;
                caretOffset = 0;
            }
            const blockEmpty = visibleInlineTextNodes(finalBlock).length === 0
                && finalBlock.tagName !== 'PRE';
            if (caretNode === null && blockEmpty && ensureVisibleEmptyCaret) {
                const sentinel = ensureEmptyBlockCaretNode(finalBlock);
                placeCaret(sentinel, 1);
                caretRange = readRangeInSurface();
            } else {
                if (caretNode === null) {
                    caretNode = markerParent !== null && markerParent.isConnected
                        ? markerParent
                        : finalBlock;
                    caretOffset = caretNode === markerParent ? markerIndex : 0;
                }
                caretRange = document.createRange();
                try {
                    const maxOffset = caretNode.nodeType === Node.TEXT_NODE
                        ? (caretNode.nodeValue ?? '').length
                        : caretNode.childNodes.length;
                    caretRange.setStart(caretNode, Math.min(caretOffset, maxOffset));
                    caretRange.collapse(true);
                    const selection = window.getSelection();
                    if (selection !== null) {
                        selection.removeAllRanges();
                        selection.addRange(caretRange);
                    }
                } catch {
                    placeCaretInBlockStartVisible(finalBlock);
                    caretRange = readRangeInSurface();
                }
            }
        } else if (finalBlock === activeBlock) {
            placeCaretInBlockEndVisible(finalBlock);
            caretRange = readRangeInSurface();
        } else if (fallbackPosition === 'end') {
            placeCaretInBlockEndVisible(finalBlock);
            caretRange = readRangeInSurface();
        } else {
            placeCaretInBlockStartVisible(finalBlock);
            caretRange = readRangeInSurface();
        }
        if (caretRange === null) {
            placeCaretInBlockStartVisible(finalBlock);
            caretRange = readRangeInSurface();
        }
        activeBlock = finalBlock;
        pruneEmptyInlineWrappers(activeBlock);
        normalizeBlockTrailingBreakAfterDeletion(activeBlock, true);
        ensurePlaceholder(activeBlock);
        if (ensureVisibleEmptyCaret) {
            const movedBlock = normalizeEmptyCaretBlockAfterDeletion();
            if (movedBlock !== null) {
                activeBlock = movedBlock;
            }
        }
        refreshTextNodeSourceMetadata(surface);
        let finalRange = readRangeInSurface() ?? caretRange;
        if (ensureVisibleEmptyCaret) {
            ensureVisibleCaretSentinel();
            finalRange = readRangeInSurface() ?? finalRange;
        }
        return {range: finalRange, block: activeBlock};
    }

    function caretAtStartAfterInlineFormat(range) {
        if (!range.collapsed || range.startContainer.nodeType !== Node.TEXT_NODE) {
            return false;
        }
        if (range.startOffset !== 0) {
            return false;
        }
        let previous = range.startContainer.previousSibling;
        while (previous !== null && previous.nodeType === Node.TEXT_NODE
            && (previous.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === '') {
            previous = previous.previousSibling;
        }
        return previous instanceof Element && isInlineFormatElement(previous);
    }

    function handleBeforeInput(event) {
        if (destroyed) {
            return;
        }
        const previousRawBeforeInput = String(control.value ?? '');
        if (maxLength !== null && typeof event.inputType === 'string'
            && event.inputType.startsWith('insert') && !event.defaultPrevented) {
            pendingInputSnapshot = captureSurfaceSnapshot();
        }
        const range = readRangeInSurface();
        if (pendingBlockEscape !== null) {
            const isInsertText = event.inputType === 'insertText'
                || event.inputType === 'insertReplacementText';
            if (!isInsertText || range === null
                || !rangesHaveSameBoundaries(range, pendingBlockEscape.range)) {
                pendingBlockEscape = null;
            } else if (event.data !== null && event.data !== undefined
                && String(event.data) !== '') {
                event.preventDefault();
                const snapshot = pendingInputSnapshot;
                pendingInputSnapshot = null;
                const pendingEscapeState = capturePendingBlockEscapeState(pendingBlockEscape);
                if (!insertPendingBlockEscapeText(String(event.data))) {
                    if (snapshot !== null && restoreSurfaceSnapshot(snapshot)) {
                        restorePendingBlockEscapeState(pendingEscapeState);
                        updateLayout();
                        syncValidation();
                        saveSelection();
                    } else if (pendingEscapeState !== null) {
                        restorePendingBlockEscapeState(pendingEscapeState);
                        saveSelection();
                    }
                }
                return;
            } else {
                return;
            }
        }
        if (disabledInlineFormat !== null) {
            if (event.inputType !== undefined && event.inputType !== ''
                && !event.inputType.startsWith('insert')) {
                disabledInlineFormat = null;
                return;
            }
            if (range === null) {
                disabledInlineFormat = null;
                return;
            }
            if (!rangesHaveSameBoundaries(range, disabledInlineFormat.range)) {
                disabledInlineFormat = null;
                updateToolbarState();
            } else if (event.inputType === 'insertText' || event.inputType === 'insertReplacementText') {
                if (event.data === null || event.data === undefined) {
                    return;
                }
                const previousDisabledFormat = disabledInlineFormat;
                const snapshot = pendingInputSnapshot
                    ?? (maxLength !== null ? captureSurfaceSnapshot(range) : null);
                pendingInputSnapshot = null;
                event.preventDefault();
                disabledInlineFormat = null;
                const affectedBlocks = collectAffectedBlocks(range);
                const plainNode = insertPlainTextBreakingFormats(range, String(event.data));
                normalizePlainTextInsertion(plainNode, affectedBlocks);
                normalizeInlineFormatWhitespace(surface);
                if (maxLength !== null && snapshot !== null
                    && !maxLengthAllowsRaw(serializeSurface(surface), previousRawBeforeInput)) {
                    restoreSurfaceSnapshot(snapshot);
                    restoreDisabledFormatState(previousDisabledFormat);
                    updateLayout();
                    syncValidation();
                    saveSelection();
                    return;
                }
                syncFromSurface();
                return;
            } else {
                disabledInlineFormat = null;
                return;
            }
        }
        if ((event.inputType === 'insertText' || event.inputType === 'insertReplacementText')
            && typeof event.data === 'string' && event.data.length > 0
            && range !== null && caretAtStartAfterInlineFormat(range)) {
            event.preventDefault();
            const insertionNode = document.createTextNode(event.data);
            range.insertNode(insertionNode);
            placeCaret(insertionNode, event.data.length);
            handleSurfaceInput(event);
        }
    }

    function disableActiveFormatting() {
        const range = getStateRange();
        if (range === null) {
            return false;
        }
        const inlineTarget = activeInlineFormatTarget(range);
        const blockFormat = activeBlockFormattingAt(range.startContainer);
        if (inlineTarget === null && blockFormat === null) {
            return false;
        }
        if (inlineTarget !== null) {
            disabledInlineFormat = {
                range: range.cloneRange(),
                target: inlineTarget,
            };
            updateToolbarState();
            saveSelection();
            return true;
        }
        disabledInlineFormat = null;
        const top = topLevelBlockFor(blockFormat);
        const next = top !== null ? top.nextElementSibling : null;
        const hasEmptyNextParagraph = next instanceof Element && next.tagName === 'P'
            && !next.classList.contains('wysiwyg-heading')
            && !next.classList.contains('wysiwyg-subtext')
            && blockIsEmptyForCleanup(next);
        if (top !== null) {
            let escapeRange = range;
            if (blockIsEmptyForCleanup(blockFormat)) {
                ensurePlaceholder(blockFormat);
                placeCaretInBlockStartVisible(blockFormat);
                escapeRange = readRangeInSurface() ?? escapeRange;
            }
            pendingBlockEscape = {
                topBlock: top,
                range: escapeRange.cloneRange(),
                blockFormat,
                reuseParagraph: hasEmptyNextParagraph ? next : null,
            };
            updateToolbarState();
            saveSelection();
            return true;
        }
        pendingBlockEscape = null;
        moveCaretToPlainParagraphAfter(blockFormat);
        updateLayout();
        saveSelection();
        return true;
    }

    function saveSelection() {
        const range = readRangeInSurface();
        if (range !== null) {
            savedRange = range.cloneRange();
        }
        updateToolbarState();
    }

    function updateLayout() {
        if (destroyed) {
            return;
        }
        const isEmpty = serializeSurface(surface) === '';
        if (isEmpty && placeholder !== null) {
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

    function renderFromControl() {
        if (destroyed) {
            return;
        }
        disabledInlineFormat = null;
        const originalValue = String(control.value ?? '');
        const value = normalizeAllBlankRawValue(originalValue);
        if (value !== originalValue) {
            internalControlUpdate = true;
            try {
                control.value = value;
            } finally {
                internalControlUpdate = false;
            }
        }
        surface.replaceChildren(renderMarkdown(value));
        prepareEditorSurface(surface);
        lastSyncedValue = value;
        updateLayout();
        syncValidation();
    }

    function syncFromSurface(rawOverride = null) {
        if (destroyed) {
            return;
        }
        normalizeInlineFormatWhitespace(surface);
        mergeAdjacentInlineFormats(surface);
        removeUnusedSentinelTextNodes(surface);
        for (const pre of surface.querySelectorAll('pre')) {
            ensureCodeBlockEditable(pre);
        }
        const raw = rawOverride ?? serializeSurface(surface);
        if (!maxLengthAllowsRaw(raw, String(control.value ?? ''))) {
            return;
        }
        const changed = raw !== control.value;
        lastSyncedValue = raw;
        if (changed) {
            internalControlUpdate = true;
            try {
                control.value = raw;
                control.dispatchEvent(new Event('input', {bubbles: true}));
            } finally {
                internalControlUpdate = false;
            }
        }
        updateLayout();
        syncValidation();
        saveSelection();
    }

    function selectionPathForNode(node) {
        if (node === surface) {
            return [];
        }
        const path = [];
        let current = node;
        while (current !== null && current !== surface) {
            const parent = current.parentNode;
            if (parent === null) {
                return null;
            }
            path.unshift([...parent.childNodes].indexOf(current));
            current = parent;
        }
        return current === surface ? path : null;
    }

    function resolveSurfacePath(path) {
        if (path === null) {
            return null;
        }
        let current = surface;
        for (const index of path) {
            if (current === null || index < 0 || index >= current.childNodes.length) {
                return null;
            }
            current = current.childNodes[index];
        }
        return current;
    }

    function captureSurfaceSnapshot(rangeOverride = null) {
        const template = surface.cloneNode(true);
        const textMetadata = [];
        const metadataWalker = document.createTreeWalker(surface, NodeFilter.SHOW_TEXT);
        while (metadataWalker.nextNode()) {
            textMetadata.push(textNodeSourceMetadata.get(metadataWalker.currentNode) ?? null);
        }
        const range = rangeOverride ?? readRangeInSurface();
        let selection = null;
        if (range !== null) {
            const startPath = selectionPathForNode(range.startContainer);
            const endPath = selectionPathForNode(range.endContainer);
            if (startPath !== null && endPath !== null) {
                selection = {
                    startPath,
                    startOffset: range.startOffset,
                    endPath,
                    endOffset: range.endOffset,
                    collapsed: range.collapsed,
                };
            }
        }
        return {template, textMetadata, selection, raw: serializeSurface(surface)};
    }

    function restoreSurfaceSnapshot(snapshot) {
        if (snapshot === null || snapshot === undefined) {
            return false;
        }
        const clone = snapshot.template.cloneNode(true);
        surface.replaceChildren(...clone.childNodes);
        if (snapshot.textMetadata.length > 0) {
            const walker = document.createTreeWalker(surface, NodeFilter.SHOW_TEXT);
            let index = 0;
            while (walker.nextNode()) {
                const metadata = snapshot.textMetadata[index] ?? null;
                if (metadata !== null) {
                    textNodeSourceMetadata.set(walker.currentNode, metadata);
                }
                index++;
            }
        }
        if (snapshot.selection !== null) {
            const startNode = resolveSurfacePath(snapshot.selection.startPath);
            const endNode = resolveSurfacePath(snapshot.selection.endPath);
            if (startNode !== null && endNode !== null) {
                const restored = document.createRange();
                try {
                    restored.setStart(startNode, snapshot.selection.startOffset);
                    restored.setEnd(endNode, snapshot.selection.endOffset);
                    if (snapshot.selection.collapsed) {
                        restored.collapse(true);
                    }
                    const selection = window.getSelection();
                    if (selection !== null) {
                        selection.removeAllRanges();
                        selection.addRange(restored);
                    }
                } catch {
                    // Leave the browser selection alone if the saved boundaries are invalid.
                }
            }
        }
        return true;
    }

    function restoreDisabledFormatState(previous) {
        if (previous === null || previous === undefined) {
            disabledInlineFormat = null;
            updateToolbarState();
            return;
        }
        const range = readRangeInSurface();
        disabledInlineFormat = range === null
            ? null
            : {
                range: range.cloneRange(),
                target: activeInlineFormatTarget(range),
            };
        updateToolbarState();
    }

    function maxLengthAllowsRaw(raw, previousRaw = null) {
        if (maxLength === null) {
            return true;
        }
        if (raw.length <= maxLength) {
            return true;
        }
        return previousRaw !== null && previousRaw !== undefined
            && raw.length < previousRaw.length;
    }

    function rawHasBlockStartLine(raw) {
        return raw.split('\n').some((line) => /^( {0,3})(#{1,3} +|>|-{3}\s*$|[-+] +|\d+\. +)/.test(line));
    }

    function runWithMaxLengthGuard(action) {
        if (maxLength === null) {
            action();
            return true;
        }
        const snapshot = captureSurfaceSnapshot();
        const previousRaw = String(control.value ?? '');
        action();
        if (!maxLengthAllowsRaw(serializeSurface(surface), previousRaw)) {
            restoreSurfaceSnapshot(snapshot);
            updateLayout();
            syncValidation();
            saveSelection();
            return false;
        }
        return true;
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
        if (control.value !== lastSyncedValue) {
            renderFromControl();
        } else {
            updateLayout();
            syncValidation();
        }
    }

    function revertMaxLengthInsertion(event) {
        if (event === undefined || event === null) {
            return false;
        }
        if (typeof event.inputType !== 'string' || !event.inputType.startsWith('insert')) {
            return false;
        }
        const data = event.data;
        if (typeof data !== 'string' || data.length === 0) {
            return false;
        }
        const range = readRangeInSurface();
        if (range === null || !range.collapsed || range.startContainer.nodeType !== Node.TEXT_NODE) {
            return false;
        }
        const node = range.startContainer;
        const value = node.nodeValue ?? '';
        const end = range.startOffset;
        const start = end - data.length;
        if (start < 0 || value.slice(start, end) !== data) {
            return false;
        }
        node.nodeValue = value.slice(0, start) + value.slice(end);
        placeCaret(node, start);
        refreshTextNodeSourceMetadata(surface);
        return true;
    }

    function repairBoundaryInsertionFromSavedRange(event) {
        if (event === undefined || event === null
            || (event.inputType !== 'insertText' && event.inputType !== 'insertReplacementText')) {
            return false;
        }
        const data = event.data;
        if (typeof data !== 'string' || data.length === 0) {
            return false;
        }
        if (savedRange === null || !savedRange.collapsed
            || !surface.contains(savedRange.startContainer)
            || !caretAtStartAfterInlineFormat(savedRange)) {
            return false;
        }
        const targetNode = savedRange.startContainer;
        let previous = targetNode.previousSibling;
        while (previous !== null && previous.nodeType === Node.TEXT_NODE
            && (previous.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === '') {
            previous = previous.previousSibling;
        }
        if (!(previous instanceof Element) || !isInlineFormatElement(previous)) {
            return false;
        }
        const walker = document.createTreeWalker(previous, NodeFilter.SHOW_TEXT);
        let lastText = null;
        while (walker.nextNode()) {
            lastText = walker.currentNode;
        }
        if (lastText === null) {
            return false;
        }
        const value = lastText.nodeValue ?? '';
        if (!value.endsWith(data)) {
            return false;
        }
        lastText.nodeValue = value.slice(0, value.length - data.length);
        if (lastText.nodeValue === '') {
            lastText.remove();
        }
        const insertedNode = document.createTextNode(data);
        const insertionRange = document.createRange();
        insertionRange.setStart(targetNode, 0);
        insertionRange.collapse(true);
        insertionRange.insertNode(insertedNode);
        placeCaret(insertedNode, data.length);
        refreshTextNodeSourceMetadata(surface);
        return true;
    }

    function handleSurfaceInput(event) {
        if (destroyed) {
            return;
        }
        const inputSnapshot = pendingInputSnapshot;
        pendingInputSnapshot = null;
        if (pendingBlockEscape !== null) {
            const inputType = typeof event?.inputType === 'string' ? event.inputType : '';
            const data = typeof event?.data === 'string' ? event.data : '';
            const isInsert = inputType === '' || inputType.startsWith('insert');
            if (!isInsert || data === '') {
                pendingBlockEscape = null;
            } else {
                const saved = pendingBlockEscape.range;
                const node = saved !== null ? saved.startContainer : null;
                const offset = saved !== null ? saved.startOffset : -1;
                let relocated = false;
                if (node !== null && node.isConnected && node.nodeType === Node.TEXT_NODE) {
                    const value = node.nodeValue ?? '';
                    if (offset >= 0 && value.slice(offset, offset + data.length) === data) {
                        node.nodeValue = `${value.slice(0, offset)}${value.slice(offset + data.length)}`;
                        relocated = true;
                    }
                }
                if (relocated) {
                    insertPendingBlockEscapeText(data);
                    return;
                }
                pendingBlockEscape = null;
            }
        }
        if (disabledInlineFormat !== null) {
            repairDisabledFormatInput(event);
        }
        repairBoundaryInsertionFromSavedRange(event);
        wrapStraySurfaceNodes(surface);
        convertNewlinesToBreaks(surface);
        normalizeNativeDivBlocks(surface);
        normalizeInlineWrapperEdgeBreaks(surface);
        normalizeTrailingBreakAfterDeletion(event);
        if (surface.children.length === 0) {
            const paragraph = createEditableParagraph();
            surface.append(paragraph);
            placeCaretAtStart(paragraph);
        }
        for (const block of surface.querySelectorAll('p, li')) {
            normalizeLoneBareBreakBlock(block);
            ensurePlaceholder(block);
        }
        for (const pre of surface.querySelectorAll('pre')) {
            ensureCodeBlockEditable(pre);
        }
        refreshTextNodeSourceMetadata(surface);
        applyInputSubstitutions(event);
        normalizeInlineFormatWhitespace(surface);
        if (shouldApplyLiveFormatting(event)) {
            applyLiveFormatting();
        }
        stripZeroWidthSentinels();
        for (const pre of surface.querySelectorAll('pre')) {
            normalizeCodeBlockTrailingNewlineCaret(pre);
        }
        ensureTrailingEditableBlock(surface);
        normalizeInlineFormatWhitespace(surface);
        mergeAdjacentInlineFormats(surface);
        if (maxLength !== null) {
            const raw = serializeSurface(surface);
            const previousRaw = String(control.value ?? '');
            if (!maxLengthAllowsRaw(raw, previousRaw)) {
                const relaxedRaw = serializeSurface(surface, true);
                const canRelax = relaxedRaw.length <= maxLength
                    && !rawHasBlockStartLine(relaxedRaw)
                    && (event === undefined || event === null
                        || event.inputType === undefined || event.inputType === ''
                        || event.inputType.startsWith('insert'));
                if (canRelax) {
                    syncFromSurface(relaxedRaw);
                    return;
                }
                if (inputSnapshot !== null && restoreSurfaceSnapshot(inputSnapshot)) {
                    updateLayout();
                    syncValidation();
                    saveSelection();
                    return;
                }
                if (revertMaxLengthInsertion(event)) {
                    syncFromSurface();
                    return;
                }
                renderFromControl();
                return;
            }
        }
        const inputType = typeof event?.inputType === 'string' ? event.inputType : '';
        if (inputType.startsWith('delete') || inputType === '') {
            normalizeEmptyCaretBlockAfterDeletion();
            ensureVisibleCaretInEmptyBlock();
            ensureVisibleCaretSentinel();
        }
        syncFromSurface();
    }

    function shouldApplyLiveFormatting(event) {
        if (event === undefined) {
            return true;
        }
        if (event.inputType !== undefined && event.inputType !== ''
            && !event.inputType.startsWith('insert')) {
            return false;
        }
        const data = event.data;
        if (data === undefined || data === null) {
            return true;
        }
        return /[*_~|`\[\]()\s]/.test(String(data));
    }

    function applyLiveFormatting() {
        const range = readRangeInSurface();
        if (range !== null && !range.collapsed) {
            return;
        }
        let block = null;
        let caretOffset = null;
        if (range !== null && range.startContainer.nodeType === Node.TEXT_NODE) {
            if (isInsideCode(range.startContainer, surface)) {
                return;
            }
            block = closestEditableBlock(range.startContainer, surface);
            if (block !== null) {
                caretOffset = inlineOffsetForTextPoint(block, range.startContainer, range.startOffset);
            }
        } else if (range !== null) {
            block = closestEditableBlock(range.startContainer, surface);
            if (block === null && range.startContainer instanceof Element && isEditableBlock(range.startContainer)) {
                block = range.startContainer;
            }
        }
        if (block === null) {
            const candidates = [...surface.querySelectorAll('p, li')].filter(
                (entry) => !isInsideCode(entry, surface) && entry.tagName !== 'PRE',
            );
            block = candidates[candidates.length - 1] ?? null;
        }
        if (block === null || block.tagName === 'PRE') {
            return;
        }
        const source = serializeInlineSourceChildren(block);
        if (source === '') {
            return;
        }
        const isTopLevelParagraph = block.tagName === 'P'
            && !block.classList.contains('wysiwyg-heading')
            && !block.classList.contains('wysiwyg-subtext')
            && closestList(block, surface) === null
            && findAncestorMatching(
                block,
                surface,
                (element) => element.matches('blockquote.wysiwyg-blockquote, blockquote'),
            ) === null;
        if (isTopLevelParagraph && /^ {0,3}`{3,}/.test(source)) {
            const rendered = [...renderMarkdown(source).childNodes];
            if (rendered.length === 1 && rendered[0] instanceof Element
                && rendered[0].tagName === 'PRE'
                && rendered[0].classList.contains('wysiwyg-code-block')) {
                const pre = rendered[0];
                const trailing = createEditableParagraph();
                block.replaceWith(pre, trailing);
                ensureCodeBlockEditable(pre);
                ensurePlaceholder(trailing);
                placeCaretAtStart(trailing);
                return;
            }
        }
        const temp = makeElement('p', block.className);
        for (const node of parseInlineToNodes(source)) {
            temp.append(node);
        }
        convertNewlinesToBreaks(temp);
        if (inlineSignatureChildren(block) === inlineSignatureChildren(temp)) {
            return;
        }
        const resolvedCaretOffset = caretOffset ?? source.length;
        const firstNestedList = [...block.childNodes].find((child) => isListElement(child)) ?? null;
        for (const child of [...block.childNodes]) {
            if (!isListElement(child)) {
                child.remove();
            }
        }
        const replacement = document.createDocumentFragment();
        replacement.append(...temp.childNodes);
        if (firstNestedList !== null && firstNestedList.parentNode === block) {
            block.insertBefore(replacement, firstNestedList);
        } else {
            block.append(replacement);
        }
        if (block.childNodes.length === 0) {
            ensurePlaceholder(block);
        }
        const position = locateInlineOffset(block, resolvedCaretOffset);
        placeCaret(position.node, position.offset);
    }

    function applyInputSubstitutions(event) {
        if (event !== undefined && event.inputType !== undefined && event.inputType !== ''
            && !event.inputType.startsWith('insert')) {
            return;
        }
        let range = readRangeInSurface();
        if (range === null || !range.collapsed || range.startContainer.nodeType !== Node.TEXT_NODE) {
            return;
        }
        if (isInsideCode(range.startContainer, surface)) {
            return;
        }
        const textNode = range.startContainer;
        const offset = range.startOffset;
        const original = textNode.nodeValue;
        const before = original.slice(0, offset);
        const newBefore = before.replace(/←>|<->|->|<-/g, (match) => {
            if (match === '<->' || match === '←>') {
                return '↔';
            }
            return match === '->' ? '→' : '←';
        });
        if (newBefore !== before) {
            textNode.nodeValue = `${newBefore}${original.slice(offset)}`;
            placeCaret(textNode, newBefore.length);
            range = readRangeInSurface();
        }
        if (range === null || !range.collapsed || range.startContainer.nodeType !== Node.TEXT_NODE) {
            return;
        }
        const hrNode = range.startContainer;
        const hrOffset = range.startOffset;
        const beforeHr = hrNode.nodeValue.slice(0, hrOffset);
        if (!beforeHr.endsWith('---')) {
            return;
        }
        const block = closestEditableBlock(hrNode, surface);
        const isParagraph = block !== null && block.tagName === 'P'
            && !block.classList.contains('wysiwyg-heading')
            && !block.classList.contains('wysiwyg-subtext');
        const isListItem = block !== null && block.tagName === 'LI';
        if (!isParagraph && !isListItem) {
            return;
        }
        const remainingBefore = beforeHr.slice(0, -3);
        if (isListItem) {
            const inlineRange = blockInlineContentRange(block);
            const beforeRange = document.createRange();
            beforeRange.setStart(inlineRange.startContainer, inlineRange.startOffset);
            beforeRange.setEnd(hrNode, remainingBefore.length);
            const beforeFragment = trimFragmentEdges(
                cloneRangeContentsPreservingMetadata(beforeRange),
            );
            const afterRange = document.createRange();
            afterRange.setStart(hrNode, hrOffset);
            afterRange.setEnd(inlineRange.endContainer, inlineRange.endOffset);
            const afterFragment = trimFragmentEdges(
                cloneRangeContentsPreservingMetadata(afterRange),
            );
            const beforeMeaningful = hasMeaningfulFragment(beforeFragment);
            const afterMeaningful = hasMeaningfulFragment(afterFragment);
            const list = closestList(block, surface);
            const topList = outermostListFor(block, surface);
            const nestedLists = [...block.children].filter((child) => isListElement(child));
            const hr = createHorizontalRule();
            if (list !== null && list === topList) {
                const items = [...list.children].filter((child) => child.tagName === 'LI');
                const currentIndex = items.indexOf(block);
                const beforeItems = currentIndex > 0 ? items.slice(0, currentIndex) : [];
                const afterItems = currentIndex >= 0 ? items.slice(currentIndex + 1) : [];
                const beforeList = makeElement(list.tagName.toLowerCase(), 'wysiwyg-list');
                const afterList = makeElement(list.tagName.toLowerCase(), 'wysiwyg-list');
                for (const item of beforeItems) {
                    beforeList.append(item);
                }
                for (const item of afterItems) {
                    afterList.append(item);
                }
                const trailing = makeElement('p', 'wysiwyg-paragraph');
                if (!beforeMeaningful && nestedLists.length > 0) {
                    const residual = document.createElement('li');
                    if (afterMeaningful) {
                        appendFragmentContent(residual, afterFragment);
                    }
                    for (const nested of nestedLists) {
                        residual.append(nested);
                    }
                    afterList.prepend(residual);
                    const nodes = [];
                    if (beforeList.querySelector('li') !== null) {
                        nodes.push(beforeList);
                    }
                    nodes.push(hr);
                    if (afterList.querySelector('li') !== null) {
                        nodes.push(afterList);
                    }
                    list.replaceWith(...nodes);
                    placeCaretInBlockStartVisible(residual);
                } else {
                    if (beforeMeaningful) {
                        const residual = document.createElement('li');
                        appendFragmentContent(residual, beforeFragment);
                        for (const nested of nestedLists) {
                            residual.append(nested);
                        }
                        beforeList.append(residual);
                    }
                    const hasAfterList = afterList.querySelector('li') !== null;
                    const nextBlockAfterList = adjacentEditableBlockForWord(list, 1);
                    const includeTrailing = afterMeaningful
                        || (!hasAfterList && nextBlockAfterList === null);
                    if (afterMeaningful) {
                        appendFragmentContent(trailing, afterFragment);
                    } else if (includeTrailing) {
                        ensurePlaceholder(trailing);
                    }
                    const nodes = [];
                    if (beforeList.querySelector('li') !== null) {
                        nodes.push(beforeList);
                    }
                    nodes.push(hr);
                    if (includeTrailing) {
                        nodes.push(trailing);
                    }
                    if (hasAfterList) {
                        nodes.push(afterList);
                    }
                    list.replaceWith(...nodes);
                    if (includeTrailing) {
                        placeCaretInBlockStartVisible(trailing);
                    } else if (hasAfterList) {
                        placeCaretInBlockStartVisible(afterList.querySelector('li'));
                    } else if (nextBlockAfterList !== null) {
                        placeCaretInBlockStartVisible(nextBlockAfterList);
                    }
                }
                return;
            }
            const topLevel = topList !== null
                ? (topLevelBlockFor(topList) ?? topList)
                : topLevelBlockFor(block);
            if (beforeMeaningful) {
                for (const child of [...block.childNodes]) {
                    if (!isListElement(child)) {
                        child.remove();
                    }
                }
                block.insertBefore(beforeFragment, block.firstChild);
            } else if (nestedLists.length > 0) {
                for (const child of [...block.childNodes]) {
                    if (!isListElement(child)) {
                        child.remove();
                    }
                }
            } else {
                block.remove();
                if (list !== null && topList !== null) {
                    pruneEmptyListsBelowTopLevel(list, topList, surface);
                }
            }
            const trailing = makeElement('p', 'wysiwyg-paragraph');
            if (afterMeaningful) {
                appendFragmentContent(trailing, afterFragment);
            } else {
                ensurePlaceholder(trailing);
            }
            if (topList !== null && topList.isConnected) {
                if (topList.querySelector('li') === null) {
                    topList.replaceWith(hr, trailing);
                } else {
                    const anchor = topLevel !== null && topLevel.isConnected ? topLevel : topList;
                    anchor.after(hr, trailing);
                }
            } else if (topLevel !== null && topLevel.isConnected) {
                topLevel.after(hr, trailing);
            } else {
                surface.append(hr, trailing);
            }
            placeCaretInBlockStartVisible(trailing);
            return;
        }
        const nextBlock = adjacentEditableBlockForWord(block, 1);
        const beforeRange = document.createRange();
        beforeRange.setStart(block, 0);
        beforeRange.setEnd(hrNode, remainingBefore.length);
        const beforeFragment = trimFragmentEdges(
            cloneRangeContentsPreservingMetadata(beforeRange),
        );
        const afterRange = document.createRange();
        afterRange.setStart(hrNode, hrOffset);
        afterRange.setEnd(block, block.childNodes.length);
        const afterFragment = trimFragmentEdges(
            cloneRangeContentsPreservingMetadata(afterRange),
        );
        const nodes = [];
        if (hasMeaningfulFragment(beforeFragment)) {
            const beforeParagraph = makeElement('p', 'wysiwyg-paragraph');
            appendFragmentContent(beforeParagraph, beforeFragment);
            nodes.push(beforeParagraph);
        }
        nodes.push(createHorizontalRule());
        const hasMeaningfulAfter = hasMeaningfulFragment(afterFragment);
        const followingBlock = !hasMeaningfulAfter && nextBlock !== null
            && (block.parentElement === surface || nextBlock.parentNode === block.parentNode)
            ? nextBlock
            : null;
        if (followingBlock === null) {
            const afterParagraph = makeElement('p', 'wysiwyg-paragraph');
            if (hasMeaningfulAfter) {
                appendFragmentContent(afterParagraph, afterFragment);
            } else {
                ensurePlaceholder(afterParagraph);
            }
            nodes.push(afterParagraph);
            block.replaceWith(...nodes);
            placeCaretInBlockStartVisible(afterParagraph);
        } else {
            block.replaceWith(...nodes);
            placeCaretInBlockStartVisible(followingBlock);
        }
    }

    function hasMeaningfulSiblings(block, node) {
        for (const child of block.childNodes) {
            if (child === node) {
                continue;
            }
            if (child.nodeType === Node.TEXT_NODE && child.nodeValue.replaceAll(ZERO_WIDTH_SPACE, '') === '') {
                continue;
            }
            if (child instanceof Element && child.tagName === 'BR') {
                continue;
            }
            return true;
        }
        return false;
    }

    function isSentinelOnlyTextNode(node) {
        if (node.nodeType !== Node.TEXT_NODE) {
            return false;
        }
        const value = node.nodeValue ?? '';
        return value.includes(ZERO_WIDTH_SPACE) && value.replaceAll(ZERO_WIDTH_SPACE, '') === '';
    }

    function codePointLengthAtEnd(text) {
        if (text.length === 0) {
            return 0;
        }
        const lastCode = text.charCodeAt(text.length - 1);
        if (lastCode >= 0xDC00 && lastCode <= 0xDFFF && text.length >= 2) {
            const high = text.charCodeAt(text.length - 2);
            if (high >= 0xD800 && high <= 0xDBFF) {
                return 2;
            }
        }
        return 1;
    }

    function codePointLengthAtStart(text) {
        if (text.length === 0) {
            return 0;
        }
        const firstCode = text.charCodeAt(0);
        if (firstCode >= 0xD800 && firstCode <= 0xDBFF && text.length >= 2) {
            const low = text.charCodeAt(1);
            if (low >= 0xDC00 && low <= 0xDFFF) {
                return 2;
            }
        }
        return 1;
    }

    function findPreviousVisibleTextNodeBefore(node, block) {
        const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT);
        let last = null;
        while (walker.nextNode()) {
            const text = walker.currentNode;
            if (text === node) {
                break;
            }
            if ((text.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                last = text;
            }
        }
        return last;
    }

    function findNextVisibleTextNodeAfter(node, block) {
        const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT);
        let seen = false;
        while (walker.nextNode()) {
            const text = walker.currentNode;
            if (text === node) {
                seen = true;
                continue;
            }
            if (seen && (text.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                return text;
            }
        }
        return null;
    }

    function deleteBackwardFromTrailingInlineSentinel(range) {
        if (!range.collapsed || range.startContainer.nodeType !== Node.TEXT_NODE) {
            return false;
        }
        const node = range.startContainer;
        if (!isSentinelOnlyTextNode(node) || isInsideCode(node, surface)) {
            return false;
        }
        const block = closestEditableBlock(node, surface);
        if (block === null) {
            return false;
        }
        const previous = node.previousSibling;
        if (previous instanceof Element && previous.tagName === 'BR'
            && !previous.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            const beforeBreak = previous.previousSibling;
            const nextText = findNextVisibleTextNodeAfter(node, block);
            node.remove();
            previous.remove();
            pruneEmptyInlineWrappers(block);
            ensurePlaceholder(block);
            let caretNode = null;
            if (beforeBreak !== null && beforeBreak.isConnected) {
                if (beforeBreak.nodeType === Node.TEXT_NODE) {
                    caretNode = beforeBreak;
                } else if (beforeBreak instanceof Element) {
                    if (beforeBreak.tagName === 'BR'
                        && !beforeBreak.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                        caretNode = document.createTextNode(ZERO_WIDTH_SPACE);
                        beforeBreak.after(caretNode);
                    } else {
                        const walker = document.createTreeWalker(beforeBreak, NodeFilter.SHOW_TEXT);
                        let lastText = null;
                        while (walker.nextNode()) {
                            lastText = walker.currentNode;
                        }
                        caretNode = lastText;
                    }
                }
            }
            if (caretNode !== null && caretNode.isConnected) {
                placeCaret(caretNode, (caretNode.nodeValue ?? '').length);
            } else if (nextText !== null && nextText.isConnected) {
                placeCaret(nextText, 0);
            } else if (block.isConnected) {
                placeCaretInBlockStartVisible(block);
            }
            refreshTextNodeSourceMetadata(surface);
            stripZeroWidthSentinels();
            return true;
        }
        const isFormatBoundary = previous instanceof Element
            && (isInlineFormatElement(previous) || previous.tagName === 'A');
        if (isFormatBoundary) {
            const walker = document.createTreeWalker(previous, NodeFilter.SHOW_TEXT);
            let lastText = null;
            while (walker.nextNode()) {
                lastText = walker.currentNode;
            }
            if (lastText !== null) {
                const value = lastText.nodeValue ?? '';
                if (value !== '') {
                    const removeLength = codePointLengthAtEnd(value);
                    lastText.nodeValue = value.slice(0, value.length - removeLength);
                    if (lastText.nodeValue === '') {
                        lastText.remove();
                    }
                }
            }
            pruneEmptyInlineWrappers(block);
            ensurePlaceholder(block);
            if (previous.isConnected && block.contains(previous)
                && node.isConnected && block.contains(node)) {
                placeCaret(node, node.nodeValue.length);
                refreshTextNodeSourceMetadata(surface);
                stripZeroWidthSentinels();
                return true;
            }
            const previousText = findPreviousVisibleTextNodeBefore(node, block);
            const nextText = findNextVisibleTextNodeAfter(node, block);
            if (node.isConnected) {
                node.remove();
            }
            if (previousText !== null && previousText.isConnected) {
                placeCaret(previousText, (previousText.nodeValue ?? '').length);
            } else if (nextText !== null && nextText.isConnected) {
                placeCaret(nextText, 0);
            } else if (block.isConnected) {
                placeCaretAtStart(block);
            }
            refreshTextNodeSourceMetadata(surface);
            stripZeroWidthSentinels();
            return true;
        }
        const previousText = findPreviousVisibleTextNodeBefore(node, block);
        const nextText = findNextVisibleTextNodeAfter(node, block);
        const blockHasOnlySentinelAndPlaceholders = previousText === null
            && nextText === null
            && (block.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === ''
            && block.querySelector('img, hr, br:not([data-wysiwyg-placeholder])') === null;
        if (blockHasOnlySentinelAndPlaceholders) {
            const previousBlock = adjacentBlockElement(block, -1);
            if (previousBlock !== null && isEmptyBlockquoteElement(previousBlock)
                && block.tagName === 'P' && isSimpleInlineParagraph(block)) {
                previousBlock.remove();
                placeCaretInBlockStartVisible(block);
                refreshTextNodeSourceMetadata(surface);
                stripZeroWidthSentinels();
                return true;
            }
            if (previousBlock !== null
                && isSimpleInlineParagraph(previousBlock) && isSimpleInlineParagraph(block)
                && previousBlock.parentNode === block.parentNode) {
                mergeAdjacentInlineBlocks(previousBlock, block);
                refreshTextNodeSourceMetadata(surface);
                stripZeroWidthSentinels();
                return true;
            }
            return true;
        }
        node.remove();
        if (previousText !== null && previousText.isConnected && (previousText.nodeValue ?? '') !== '') {
            const value = previousText.nodeValue;
            const removeLength = codePointLengthAtEnd(value);
            previousText.nodeValue = value.slice(0, value.length - removeLength);
            if (previousText.nodeValue === '') {
                previousText.remove();
            }
            placeCaret(previousText, previousText.nodeValue.length);
        } else if (nextText !== null && nextText.isConnected) {
            placeCaret(nextText, 0);
        } else if (block.isConnected) {
            placeCaretAtStart(block);
        }
        refreshTextNodeSourceMetadata(surface);
        stripZeroWidthSentinels();
        return true;
    }

    function handleSentinelArrowKey(event, key) {
        if (key !== 'ArrowLeft' && key !== 'ArrowRight') {
            return false;
        }
        const range = readRangeInSurface();
        if (range === null || !range.collapsed || range.startContainer.nodeType !== Node.TEXT_NODE) {
            return false;
        }
        const node = range.startContainer;
        if (!isSentinelOnlyTextNode(node) || isInsideCode(node, surface)) {
            return false;
        }
        const block = closestEditableBlock(node, surface);
        if (block === null) {
            return false;
        }
        const previousText = findPreviousVisibleTextNodeBefore(node, block);
        const nextText = findNextVisibleTextNodeAfter(node, block);
        const selection = window.getSelection();
        if (key === 'ArrowLeft') {
            node.remove();
            if (previousText !== null && previousText.isConnected) {
                if (event.shiftKey) {
                    const value = previousText.nodeValue ?? '';
                    const length = codePointLengthAtEnd(value);
                    const selected = document.createRange();
                    selected.setStart(previousText, Math.max(0, value.length - length));
                    selected.setEnd(previousText, value.length);
                    if (selection !== null) {
                        selection.removeAllRanges();
                        selection.addRange(selected);
                    }
                } else {
                    placeCaret(previousText, (previousText.nodeValue ?? '').length);
                }
            } else if (nextText !== null && nextText.isConnected) {
                placeCaret(nextText, 0);
            } else {
                placeCaretInBlockStartVisible(block);
            }
            return true;
        }
        if (nextText === null || !nextText.isConnected) {
            placeCaret(node, (node.nodeValue ?? '').length);
            return true;
        }
        node.remove();
        if (event.shiftKey) {
            const value = nextText.nodeValue ?? '';
            const length = codePointLengthAtStart(value);
            const selected = document.createRange();
            selected.setStart(nextText, 0);
            selected.setEnd(nextText, Math.min(length, value.length));
            if (selection !== null) {
                selection.removeAllRanges();
                selection.addRange(selected);
            }
        } else {
            placeCaret(nextText, 0);
        }
        return true;
    }

    function handleCodeNewlineBackspace(range) {
        if (!range.collapsed || range.startContainer.nodeType !== Node.TEXT_NODE) {
            return false;
        }
        const node = range.startContainer;
        if (!isInsideCode(node, surface)) {
            return false;
        }
        const value = node.nodeValue ?? '';
        const offset = range.startOffset;
        let newValue = null;
        let newOffset = offset;
        if (offset === value.length && value.endsWith(`\n${ZERO_WIDTH_SPACE}`)) {
            newValue = value.slice(0, offset - 2);
            newOffset = newValue.length;
        } else if (offset === value.length && value.endsWith('\n')) {
            newValue = value.slice(0, offset - 1);
            newOffset = newValue.length;
        } else if (offset > 0 && value[offset - 1] === '\n') {
            const removeEnd = value[offset] === ZERO_WIDTH_SPACE ? offset + 1 : offset;
            newValue = value.slice(0, offset - 1) + value.slice(removeEnd);
            newOffset = offset - 1;
        }
        if (newValue === null) {
            return false;
        }
        node.nodeValue = newValue;
        placeCaret(node, newOffset);
        const block = closestEditableBlock(node, surface);
        if (block !== null && block.tagName === 'PRE') {
            ensureCodeBlockEditable(block);
        }
        refreshTextNodeSourceMetadata(surface);
        return true;
    }

    function blockCaretAtInlineEnd(block, range) {
        if (!range.collapsed) {
            return false;
        }
        const inlineRange = blockInlineContentRange(block);
        if (inlineRange === null) {
            return true;
        }
        const afterRange = document.createRange();
        try {
            afterRange.setStart(range.startContainer, range.startOffset);
            afterRange.setEnd(inlineRange.endContainer, inlineRange.endOffset);
        } catch {
            return false;
        }
        return !fragmentHasInlineContent(afterRange.cloneContents());
    }

    function isSimpleInlineParagraph(block) {
        return block instanceof Element
            && block.tagName === 'P'
            && !block.classList.contains('wysiwyg-heading')
            && !block.classList.contains('wysiwyg-subtext')
            && !isInsideCode(block, surface)
            && closestList(block, surface) === null;
    }

    function adjacentBlockElement(block, direction) {
        let current = block;
        while (current !== null && current !== surface) {
            const sibling = direction > 0
                ? current.nextElementSibling
                : current.previousElementSibling;
            if (sibling !== null) {
                return sibling;
            }
            current = current.parentElement;
        }
        return null;
    }

    function mergeAdjacentInlineBlocks(first, second) {
        normalizeLoneBareBreakBlock(first);
        normalizeLoneBareBreakBlock(second);
        for (const child of [...first.childNodes]) {
            if (child instanceof Element && child.tagName === 'BR'
                && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                child.remove();
            }
        }
        const marker = document.createComment('');
        first.append(marker);
        for (const child of [...second.childNodes]) {
            if (child instanceof Element && child.tagName === 'BR'
                && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                child.remove();
                continue;
            }
            if (isEmptyTextNode(child) || isSentinelOnlyTextNode(child)) {
                child.remove();
                continue;
            }
            first.append(child);
        }
        second.remove();
        const markerIndex = [...first.childNodes].indexOf(marker);
        const previous = marker.previousSibling;
        const next = marker.nextSibling;
        marker.remove();
        ensurePlaceholder(first);
        let placed = false;
        if (previous !== null && previous.isConnected && first.contains(previous)) {
            if (previous.nodeType === Node.TEXT_NODE) {
                placeCaret(previous, (previous.nodeValue ?? '').length);
                placed = true;
            } else if (previous instanceof Element && isInlineFormatElement(previous)) {
                const walker = document.createTreeWalker(previous, NodeFilter.SHOW_TEXT);
                let lastText = null;
                while (walker.nextNode()) {
                    lastText = walker.currentNode;
                }
                if (lastText !== null) {
                    placeCaret(lastText, (lastText.nodeValue ?? '').length);
                    placed = true;
                }
            }
        }
        if (!placed) {
            if (next !== null && next.isConnected && next.nodeType === Node.TEXT_NODE) {
                placeCaret(next, 0);
            } else {
                placeCaret(first, Math.min(markerIndex, first.childNodes.length));
            }
        }
        refreshTextNodeSourceMetadata(surface);
    }

    function selectionSpansMultipleBlocks(range) {
        if (range.collapsed) {
            return false;
        }
        const startBlock = closestEditableBlock(range.startContainer, surface);
        const endBlock = closestEditableBlock(range.endContainer, surface);
        if (startBlock !== null && endBlock !== null && startBlock !== endBlock) {
            return true;
        }
        return collectAffectedBlocks(range).length > 1;
    }

    function deleteSelectionAcrossBlocks(range) {
        const affectedBlocks = collectAffectedBlocks(range);
        normalizeSelectionDeletion(range, affectedBlocks, true);
        for (const pre of surface.querySelectorAll('pre')) {
            ensureCodeBlockEditable(pre);
        }
        ensureTrailingEditableBlock(surface);
        syncFromSurface();
    }

    function editableBlockWithin(node, direction) {
        if (node === null) {
            return null;
        }
        if (isEditableBlock(node)) {
            return node;
        }
        if (!(node instanceof Element)) {
            return null;
        }
        const nested = [...node.querySelectorAll('p, li, pre')];
        if (nested.length === 0) {
            return null;
        }
        return direction > 0 ? nested[0] : nested[nested.length - 1];
    }

    function adjacentEditableBlockForWord(block, direction) {
        let current = block;
        while (current !== null && current !== surface) {
            let sibling = direction > 0
                ? current.nextElementSibling
                : current.previousElementSibling;
            while (sibling !== null) {
                const candidate = editableBlockWithin(sibling, direction);
                if (candidate !== null) {
                    return candidate;
                }
                sibling = direction > 0
                    ? sibling.nextElementSibling
                    : sibling.previousElementSibling;
            }
            current = current.parentElement;
        }
        return null;
    }

    function visibleCharacterMap(block) {
        const textNodes = [];
        const nodeStarts = new Map();
        let text = '';
        const positions = [];
        const walk = (parent) => {
            for (const child of parent.childNodes) {
                if (child.nodeType === Node.TEXT_NODE) {
                    const value = child.nodeValue ?? '';
                    if (value.replaceAll(ZERO_WIDTH_SPACE, '') === '') {
                        continue;
                    }
                    nodeStarts.set(child, text.length);
                    textNodes.push(child);
                    for (let offset = 0; offset < value.length; offset++) {
                        text += value[offset];
                        positions.push({node: child, offset});
                    }
                    continue;
                }
                if (!(child instanceof Element)) {
                    continue;
                }
                if (isListElement(child)) {
                    continue;
                }
                if (child.tagName === 'BR') {
                    if (!child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                        text += '\n';
                        positions.push({node: child, offset: 0, isBreak: true});
                    }
                    continue;
                }
                walk(child);
            }
        };
        walk(block);
        return {text, positions, textNodes, nodeStarts};
    }

    function caretIndexInCharacterMap(map, range) {
        if (map.positions.length === 0) {
            return 0;
        }
        const start = range.startContainer;
        const offset = range.startOffset;
        if (start.nodeType === Node.TEXT_NODE && map.nodeStarts.has(start)) {
            return map.nodeStarts.get(start)
                + Math.min(offset, (start.nodeValue ?? '').length);
        }
        for (let index = 0; index < map.positions.length; index++) {
            const position = map.positions[index];
            if (position.isBreak) {
                continue;
            }
            if (compareDomPositions(
                range.startContainer,
                range.startOffset,
                position.node,
                position.offset,
            ) <= 0) {
                return index;
            }
        }
        return map.positions.length;
    }

    function wordTargetForward(block, range) {
        const map = visibleCharacterMap(block);
        if (map.text === '') {
            return null;
        }
        const startIndex = caretIndexInCharacterMap(map, range);
        const match = map.text.slice(startIndex).match(/^\s*\S+/);
        if (match === null) {
            return null;
        }
        const endIndex = startIndex + match[0].length;
        const last = map.positions[endIndex - 1];
        return {node: last.node, offset: last.offset + 1};
    }

    function wordTargetBackward(block, range) {
        const map = visibleCharacterMap(block);
        if (map.text === '') {
            return null;
        }
        const startIndex = caretIndexInCharacterMap(map, range);
        const before = map.text.slice(0, startIndex);
        const match = before.match(/\S+\s*$/);
        if (match === null) {
            return null;
        }
        const wordStartIndex = startIndex - match[0].length;
        const first = map.positions[wordStartIndex];
        return {node: first.node, offset: first.offset};
    }

    function deleteWordAtRange(range, direction) {
        const startBlock = closestEditableBlock(range.startContainer, surface);
        if (startBlock === null) {
            return false;
        }
        let target = direction === 'forward'
            ? wordTargetForward(startBlock, range)
            : wordTargetBackward(startBlock, range);
        if (target === null) {
            let searchBlock = startBlock;
            for (let count = 0; count < 64; count++) {
                const adjacent = adjacentEditableBlockForWord(searchBlock, direction === 'forward' ? 1 : -1);
                if (adjacent === null || adjacent === searchBlock) {
                    break;
                }
                searchBlock = adjacent;
                const map = visibleCharacterMap(adjacent);
                if (map.text === '') {
                    continue;
                }
                const edgeRange = document.createRange();
                if (direction === 'forward') {
                    edgeRange.setStart(map.textNodes[0], 0);
                } else {
                    const lastNode = map.textNodes[map.textNodes.length - 1];
                    edgeRange.setStart(lastNode, (lastNode.nodeValue ?? '').length);
                }
                edgeRange.collapse(true);
                target = direction === 'forward'
                    ? wordTargetForward(adjacent, edgeRange)
                    : wordTargetBackward(adjacent, edgeRange);
                if (target !== null) {
                    break;
                }
            }
        }
        if (target === null) {
            return false;
        }
        const deleteRange = document.createRange();
        if (direction === 'forward') {
            deleteRange.setStart(range.startContainer, range.startOffset);
            deleteRange.setEnd(target.node, target.offset);
        } else {
            deleteRange.setStart(target.node, target.offset);
            deleteRange.setEnd(range.startContainer, range.startOffset);
        }
        if (deleteRange.collapsed) {
            return false;
        }
        deleteSelectionAcrossBlocks(deleteRange);
        return true;
    }

    function mergeParagraphIntoPreviousList(block, list) {
        const items = [...list.querySelectorAll('li')];
        const target = items.length > 0 ? items[items.length - 1] : null;
        if (target === null) {
            return false;
        }
        const moved = [];
        for (const child of [...block.childNodes]) {
            if (child instanceof Element && child.tagName === 'BR'
                && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                continue;
            }
            if (child.nodeType === Node.TEXT_NODE
                && (child.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') === '') {
                continue;
            }
            moved.push(child);
        }
        if (moved.length === 0) {
            block.remove();
            placeCaretInBlockEndVisible(target);
            refreshTextNodeSourceMetadata(surface);
            stripZeroWidthSentinels();
            return true;
        }
        const nestedList = [...target.childNodes].find((child) => isListElement(child)) ?? null;
        for (const child of [...target.childNodes]) {
            if (child instanceof Element && child.tagName === 'BR'
                && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                child.remove();
            }
        }
        for (const node of moved) {
            if (nestedList !== null) {
                target.insertBefore(node, nestedList);
            } else {
                target.append(node);
            }
        }
        block.remove();
        pruneEmptyInlineWrappers(target);
        const firstMoved = moved.find((node) => node.isConnected) ?? null;
        const firstText = firstMoved !== null ? firstTextNodeWithin(firstMoved) : null;
        if (firstText !== null) {
            placeCaret(firstText, 0);
        } else {
            placeCaretInBlockEndVisible(target);
        }
        refreshTextNodeSourceMetadata(surface);
        stripZeroWidthSentinels();
        return true;
    }

    function deleteEmptyListItem(item) {
        if (!isListItemEmpty(item)) {
            return false;
        }
        const list = item.parentElement;
        if (!(list instanceof Element) || !isListElement(list)) {
            return false;
        }
        const previousItem = item.previousElementSibling;
        const nextItem = item.nextElementSibling;
        if (previousItem instanceof Element && previousItem.tagName === 'LI') {
            item.remove();
            placeCaretInBlockEndVisible(previousItem);
            refreshTextNodeSourceMetadata(surface);
            stripZeroWidthSentinels();
            return true;
        }
        if (nextItem instanceof Element && nextItem.tagName === 'LI') {
            item.remove();
            placeCaretInBlockStartVisible(nextItem);
            refreshTextNodeSourceMetadata(surface);
            stripZeroWidthSentinels();
            return true;
        }
        const parentItem = list.parentElement instanceof Element && list.parentElement.tagName === 'LI'
            ? list.parentElement
            : null;
        if (parentItem !== null) {
            list.remove();
            placeCaretInBlockEndVisible(parentItem);
            refreshTextNodeSourceMetadata(surface);
            stripZeroWidthSentinels();
            return true;
        }
        const paragraph = createEditableParagraph();
        list.replaceWith(paragraph);
        placeCaretInBlockStartVisible(paragraph);
        refreshTextNodeSourceMetadata(surface);
        stripZeroWidthSentinels();
        return true;
    }

    function handleCollapsedDeleteBoundary(block, range) {
        if (!blockCaretAtInlineEnd(block, range)) {
            return null;
        }
        if (block.tagName === 'PRE') {
            return 'block';
        }
        const quote = findAncestorMatching(
            block,
            surface,
            (element) => element.matches('blockquote.wysiwyg-blockquote'),
        );
        if (quote !== null) {
            const blocks = [...quote.querySelectorAll('p, li, pre')];
            if (blocks.length === 0 || blocks[blocks.length - 1] === block) {
                return 'block';
            }
        }
        const next = adjacentBlockElement(block, 1);
        if (next === null) {
            return block.tagName === 'LI' || closestList(block, surface) !== null ? 'block' : null;
        }
        if (isSimpleInlineParagraph(block) && isSimpleInlineParagraph(next)
            && block.parentNode === next.parentNode) {
            mergeAdjacentInlineBlocks(block, next);
            return 'handled';
        }
        return 'block';
    }

    function handleCollapsedBackspaceBoundary(block, range) {
        if (!range.collapsed) {
            return null;
        }
        const atStart = blockInlineContentRange(block) === null
            ? true
            : blockCaretAtInlineStart(block, range);
        if (!atStart) {
            return null;
        }
        if (block.tagName === 'LI' && deleteEmptyListItem(block)) {
            return 'handled';
        }
        const previous = adjacentBlockElement(block, -1);
        if (previous === null) {
            return block.tagName === 'LI' || closestList(block, surface) !== null ? 'block' : null;
        }
        if (isSimpleInlineParagraph(block) && isListElement(previous)
            && block.parentNode === previous.parentNode
            && mergeParagraphIntoPreviousList(block, previous)) {
            return 'handled';
        }
        if (isEmptyBlockquoteElement(previous) && block.tagName === 'P'
            && isSimpleInlineParagraph(block)) {
            previous.remove();
            placeCaretInBlockStartVisible(block);
            return 'handled';
        }
        if (isSimpleInlineParagraph(previous) && isSimpleInlineParagraph(block)
            && previous.parentNode === block.parentNode) {
            mergeAdjacentInlineBlocks(previous, block);
            return 'handled';
        }
        return 'block';
    }

    function handleKeyDown(event) {
        if (destroyed || event.isComposing) {
            return;
        }
        const key = event.key;
        if (key === 'Escape') {
            if (disableActiveFormatting()) {
                event.preventDefault();
                event.stopPropagation();
            }
            return;
        }
        if (pendingBlockEscape !== null && (key === 'Backspace' || key === 'Delete')) {
            event.preventDefault();
            saveSelection();
            return;
        }
        const hasDeleteModifier = event.ctrlKey || event.metaKey || event.altKey;
        if (hasDeleteModifier && (key === 'Backspace' || key === 'Delete')) {
            const range = readRangeInSurface();
            if (range !== null) {
                if (!range.collapsed) {
                    event.preventDefault();
                    deleteSelectionAcrossBlocks(range);
                    return;
                }
                if (deleteWordAtRange(range, key === 'Delete' ? 'forward' : 'backward')) {
                    event.preventDefault();
                    disabledInlineFormat = null;
                    return;
                }
            }
        }
        if (!hasDeleteModifier && key === 'Backspace') {
            const range = readRangeInSurface();
            if (range !== null && !range.collapsed && selectionSpansMultipleBlocks(range)) {
                event.preventDefault();
                deleteSelectionAcrossBlocks(range);
                return;
            }
            if (range !== null && range.collapsed
                && (handleCodeNewlineBackspace(range)
                    || deleteBackwardFromTrailingInlineSentinel(range))) {
                event.preventDefault();
                disabledInlineFormat = null;
                syncFromSurface();
                return;
            }
            if (range !== null && range.collapsed) {
                const block = closestEditableBlock(range.startContainer, surface);
                if (block !== null) {
                    const boundary = handleCollapsedBackspaceBoundary(block, range);
                    if (boundary === 'handled') {
                        event.preventDefault();
                        disabledInlineFormat = null;
                        syncFromSurface();
                        return;
                    }
                    if (boundary === 'block') {
                        event.preventDefault();
                        return;
                    }
                }
            }
        }
        if (!hasDeleteModifier && key === 'Delete') {
            const range = readRangeInSurface();
            if (range !== null && !range.collapsed && selectionSpansMultipleBlocks(range)) {
                event.preventDefault();
                deleteSelectionAcrossBlocks(range);
                return;
            }
            if (range !== null && range.collapsed) {
                const block = closestEditableBlock(range.startContainer, surface);
                if (block !== null) {
                    const boundary = handleCollapsedDeleteBoundary(block, range);
                    if (boundary === 'handled') {
                        event.preventDefault();
                        disabledInlineFormat = null;
                        syncFromSurface();
                        return;
                    }
                    if (boundary === 'block') {
                        event.preventDefault();
                        return;
                    }
                }
            }
        }
        if (key === 'ArrowLeft' || key === 'ArrowRight') {
            if (handleSentinelArrowKey(event, key)) {
                event.preventDefault();
                disabledInlineFormat = null;
                saveSelection();
                return;
            }
        }
        if ((event.ctrlKey || event.metaKey) && !event.altKey) {
            const lower = key.toLowerCase();
            if (lower === 'b' || lower === 'i' || lower === 'u') {
                event.preventDefault();
                const command = lower === 'b' ? 'bold' : (lower === 'i' ? 'italic' : 'underline');
                runCommand(command);
                return;
            }
        }
        if (key !== 'Enter') {
            return;
        }
        event.preventDefault();
        const previousDisabledFormat = disabledInlineFormat;
        const keepDisabledFormat = disabledInlineFormat !== null;
        let range = getOrRestoreRange();
        const previousRawBeforeEnter = String(control.value ?? '');
        const snapshot = maxLength !== null ? captureSurfaceSnapshot(range) : null;
        const pendingEscapeForEnter = pendingBlockEscape !== null
            && range !== null
            && rangesHaveSameBoundaries(range, pendingBlockEscape.range)
            ? pendingBlockEscape
            : null;
        if (pendingBlockEscape !== null && pendingEscapeForEnter === null) {
            pendingBlockEscape = null;
        }
        if (pendingEscapeForEnter !== null) {
            const pendingEscapeState = capturePendingBlockEscapeState(pendingEscapeForEnter);
            materializePendingBlockEscapeTarget();
            ensureTrailingEditableBlock(surface);
            if (snapshot !== null
                && !maxLengthAllowsRaw(serializeSurface(surface), previousRawBeforeEnter)) {
                restoreSurfaceSnapshot(snapshot);
                restorePendingBlockEscapeState(pendingEscapeState);
                restoreDisabledFormatState(previousDisabledFormat);
                updateLayout();
                syncValidation();
                saveSelection();
                return;
            }
            syncFromSurface();
            return;
        }
        const hadSelection = !range.collapsed;
        let activeBlock = null;
        if (hadSelection) {
            const affectedBlocks = collectAffectedBlocks(range);
            const normalized = normalizeSelectionDeletion(range, affectedBlocks);
            range = normalized.range;
            activeBlock = normalized.block;
        }
        if (event.shiftKey) {
            handleShiftEnter(range);
        } else if (hadSelection && activeBlock !== null && blockIsEmptyForCleanup(activeBlock)) {
            ensurePlaceholder(activeBlock);
            placeCaretAtStart(activeBlock);
        } else {
            handleEnter(range, !hadSelection);
        }
        ensureTrailingEditableBlock(surface);
        if (snapshot !== null && !maxLengthAllowsRaw(serializeSurface(surface), previousRawBeforeEnter)) {
            restoreSurfaceSnapshot(snapshot);
            restoreDisabledFormatState(previousDisabledFormat);
            updateLayout();
            syncValidation();
            saveSelection();
            return;
        }
        if (keepDisabledFormat) {
            const nextRange = readRangeInSurface();
            if (nextRange !== null) {
                disabledInlineFormat = {
                    range: nextRange.cloneRange(),
                    target: activeInlineFormatTarget(nextRange),
                };
            }
        }
        syncFromSurface();
    }

    function blockHasMeaningfulContentAfter(node, block) {
        let sibling = node.nextSibling;
        while (sibling !== null) {
            if (sibling.nodeType === Node.TEXT_NODE) {
                if ((sibling.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                    return true;
                }
            } else if (sibling instanceof Element) {
                if (sibling.tagName === 'BR') {
                    if (!sibling.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                        return true;
                    }
                } else if (isListElement(sibling)) {
                    if (sibling.querySelector('li') !== null) {
                        return true;
                    }
                } else if ((sibling.textContent ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== ''
                    || sibling.querySelector('br:not([data-wysiwyg-placeholder]), img, hr') !== null) {
                    return true;
                }
            }
            sibling = sibling.nextSibling;
        }
        return false;
    }

    function handleShiftEnter(range) {
        const block = closestEditableBlock(range.startContainer, surface);
        if (block !== null && block.tagName === 'PRE') {
            insertNewlineInCode(range);
            return;
        }
        if (block !== null && (block.classList.contains('wysiwyg-heading')
            || block.classList.contains('wysiwyg-subtext'))) {
            splitParagraphAtRange(block, range);
            return;
        }
        if (block !== null) {
            for (const child of [...block.children]) {
                if (child.tagName === 'BR' && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                    child.remove();
                }
            }
        }
        const splitMetadata = captureInsertionTextMetadata(range);
        const br = document.createElement('br');
        range.insertNode(br);
        restoreInsertionTextMetadata(splitMetadata, br);
        let sibling = br.nextSibling;
        while (sibling !== null && sibling.nodeType === Node.TEXT_NODE
            && (sibling.nodeValue ?? '') === '') {
            const after = sibling.nextSibling;
            sibling.remove();
            sibling = after;
        }
        sibling = br.previousSibling;
        while (sibling !== null && sibling.nodeType === Node.TEXT_NODE
            && (sibling.nodeValue ?? '') === '') {
            const before = sibling.previousSibling;
            sibling.remove();
            sibling = before;
        }
        const ownerBlock = closestEditableBlock(br, surface) ?? block;
        const hasContentAfter = ownerBlock !== null
            && blockHasMeaningfulContentAfter(br, ownerBlock);
        const next = br.nextSibling;
        if (next !== null && next.nodeType === Node.TEXT_NODE
            && (next.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
            placeCaret(next, 0);
        } else {
            const sentinel = document.createTextNode(ZERO_WIDTH_SPACE);
            br.after(sentinel);
            placeCaret(sentinel, 1);
        }
        if (!hasContentAfter && ownerBlock !== null && ownerBlock.tagName !== 'PRE'
            && !(ownerBlock.tagName === 'LI' && ownerBlock.querySelector('ul, ol') !== null)) {
            ownerBlock.append(createPlaceholderBreak());
        }
        if (ownerBlock !== null) {
            const caretBeforeNormalize = readRangeInSurface();
            const caretNode = caretBeforeNormalize?.startContainer ?? null;
            const caretOffset = caretBeforeNormalize?.startOffset ?? 0;
            normalizeInlineWrapperEdgeBreaks(ownerBlock);
            if (caretNode !== null && caretNode.isConnected) {
                const maxOffset = caretNode.nodeType === Node.TEXT_NODE
                    ? (caretNode.nodeValue ?? '').length
                    : caretNode.childNodes.length;
                placeCaret(caretNode, Math.min(caretOffset, maxOffset));
            }
            ensurePlaceholder(ownerBlock);
        }
    }

    function hasCodeTextAfter(node, code) {
        const walker = document.createTreeWalker(code, NodeFilter.SHOW_TEXT);
        let seen = false;
        while (walker.nextNode()) {
            const current = walker.currentNode;
            if (current === node) {
                seen = true;
                continue;
            }
            if (seen && (current.nodeValue ?? '').replaceAll(ZERO_WIDTH_SPACE, '') !== '') {
                return true;
            }
        }
        return false;
    }

    function insertNewlineInCode(range) {
        if (range.startContainer.nodeType === Node.TEXT_NODE) {
            const node = range.startContainer;
            const offset = range.startOffset;
            const value = node.nodeValue ?? '';
            const before = value.slice(0, offset);
            const after = value.slice(offset);
            const code = node.parentElement?.closest('code, pre') ?? null;
            const atCodeEnd = after === '' && (code === null || !hasCodeTextAfter(node, code));
            if (atCodeEnd) {
                node.nodeValue = `${before}\n${ZERO_WIDTH_SPACE}${after}`;
                placeCaret(node, offset + 2);
            } else {
                node.nodeValue = `${before}\n${after}`;
                placeCaret(node, offset + 1);
            }
            return;
        }
        const newline = document.createTextNode(`\n${ZERO_WIDTH_SPACE}`);
        range.insertNode(newline);
        placeCaret(newline, 2);
    }

    function pasteRequiresBlockRendering(text) {
        if (text.includes('\n')) {
            return true;
        }
        return /^( {0,3})(```|~~~|#{1,3} +|>|-{3}\s*$|[-+] +|\d+\. +)/.test(text);
    }

    function removePlaceholderBreaksFrom(root) {
        if (!(root instanceof Node)) {
            return;
        }
        if (root instanceof Element && root.tagName === 'BR'
            && root.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            root.remove();
            return;
        }
        if (typeof root.querySelectorAll !== 'function') {
            return;
        }
        for (const br of [...root.querySelectorAll('br[data-wysiwyg-placeholder]')]) {
            br.remove();
        }
    }

    function closestCodeBlockForRange(range) {
        const block = closestEditableBlock(range.startContainer, surface);
        if (block !== null && block.tagName === 'PRE') {
            return block;
        }
        return findAncestorMatching(
            range.startContainer,
            surface,
            (element) => element.matches('pre, .wysiwyg-code-block'),
        );
    }

    function insertPastedTextIntoCodeBlock(range, text) {
        const pre = closestCodeBlockForRange(range);
        if (pre === null) {
            return false;
        }
        if (!range.collapsed) {
            range.deleteContents();
            range.collapse(true);
        }
        const node = document.createTextNode(text);
        range.insertNode(node);
        placeCaret(node, text.length);
        ensureCodeBlockEditable(pre);
        normalizeCodeBlockTrailingNewlineCaret(pre);
        refreshTextNodeSourceMetadata(surface);
        return true;
    }

    function insertPastedBlocks(text) {
        let range = focusWithRange();
        if (!range.collapsed) {
            const normalized = normalizeSelectionDeletion(range, collectAffectedBlocks(range));
            range = normalized.range;
        }
        if (range === null) {
            return false;
        }
        const renderedNodes = [...renderMarkdown(text).childNodes];
        if (renderedNodes.length === 0) {
            return false;
        }
        for (const node of renderedNodes) {
            convertNewlinesToBreaks(node);
        }
        const block = closestEditableBlock(range.startContainer, surface);
        const isHeadingBlock = block !== null && block.tagName === 'P'
            && (block.classList.contains('wysiwyg-heading') || block.classList.contains('wysiwyg-subtext'))
            && closestList(block, surface) === null;
        const isSimpleBlock = block !== null && block.tagName === 'P'
            && !block.classList.contains('wysiwyg-heading')
            && !block.classList.contains('wysiwyg-subtext')
            && closestList(block, surface) === null;
        const isListItemBlock = block !== null && block.tagName === 'LI';
        let lastInserted = renderedNodes[renderedNodes.length - 1];
        if (isListItemBlock) {
            const marker = document.createComment('wysiwyg-paste-marker');
            const inlineRange = blockInlineContentRange(block);
            const afterRange = document.createRange();
            let canSplit = true;
            try {
                afterRange.setStart(range.endContainer, range.endOffset);
                if (inlineRange !== null) {
                    afterRange.setEnd(inlineRange.endContainer, inlineRange.endOffset);
                } else {
                    afterRange.setEnd(block, block.childNodes.length);
                }
            } catch {
                canSplit = false;
            }
            if (canSplit) {
                const afterFragment = extractRangeContentsPreservingMetadata(afterRange);
                removePlaceholderBreaksFrom(block);
                removePlaceholderBreaksFrom(afterFragment);
                const nestedLists = [...block.children].filter((child) => isListElement(child));
                for (const nested of nestedLists) {
                    nested.remove();
                }
                const beforeFragment = document.createDocumentFragment();
                while (block.firstChild !== null) {
                    beforeFragment.append(block.firstChild);
                }
                removePlaceholderBreaksFrom(beforeFragment);
                const trimmedBefore = trimFragmentEdges(beforeFragment);
                const trimmedAfter = trimFragmentEdges(afterFragment);
                const beforeHasContent = fragmentHasInlineContent(trimmedBefore);
                const afterHasContent = fragmentHasInlineContent(trimmedAfter)
                    || nestedLists.length > 0;
                const beforeItem = beforeHasContent ? document.createElement('li') : null;
                if (beforeItem !== null) {
                    beforeItem.append(trimmedBefore);
                    removeTrailingHardBreakFromBlock(beforeItem);
                    ensurePlaceholder(beforeItem);
                }
                const afterItem = afterHasContent ? document.createElement('li') : null;
                if (afterItem !== null) {
                    afterItem.append(trimmedAfter);
                    for (const nested of nestedLists) {
                        afterItem.append(nested);
                    }
                    ensurePlaceholder(afterItem);
                }
                const replacement = [];
                if (beforeItem !== null) {
                    replacement.push(beforeItem);
                }
                replacement.push(marker);
                if (afterItem !== null) {
                    replacement.push(afterItem);
                }
                block.replaceWith(...replacement);
                if (marker.parentNode !== surface) {
                    liftMarkerToSurface(marker, surface);
                }
                if (marker.parentNode === surface) {
                    for (const node of renderedNodes) {
                        surface.insertBefore(node, marker);
                    }
                    marker.remove();
                    lastInserted = renderedNodes[renderedNodes.length - 1];
                } else {
                    marker.remove();
                    surface.append(...renderedNodes);
                    lastInserted = renderedNodes[renderedNodes.length - 1];
                }
            } else {
                const top = topLevelBlockFor(block) ?? block;
                if (top.parentNode === surface) {
                    let anchor = top;
                    for (const node of renderedNodes) {
                        anchor.after(node);
                        anchor = node;
                    }
                    lastInserted = anchor;
                } else {
                    surface.append(...renderedNodes);
                    lastInserted = renderedNodes[renderedNodes.length - 1];
                }
            }
        } else if (isSimpleBlock || isHeadingBlock) {
            const afterBlockTemplate = isHeadingBlock ? block.cloneNode(false) : null;
            const afterRange = document.createRange();
            let canSplit = true;
            try {
                afterRange.setStart(range.endContainer, range.endOffset);
                afterRange.setEnd(block, block.childNodes.length);
            } catch {
                canSplit = false;
            }
            if (canSplit) {
                const afterFragment = extractRangeContentsPreservingMetadata(afterRange);
                removePlaceholderBreaksFrom(block);
                removePlaceholderBreaksFrom(afterFragment);
                removeTrailingHardBreakFromBlock(block);
                const beforeHasContent = fragmentHasInlineContent(block);
                const afterHasContent = fragmentHasInlineContent(afterFragment);
                const createAfterBlock = () => {
                    if (afterBlockTemplate !== null) {
                        return afterBlockTemplate.cloneNode(false);
                    }
                    return makeElement('p', 'wysiwyg-paragraph');
                };
                if (!beforeHasContent) {
                    block.replaceWith(...renderedNodes);
                    lastInserted = renderedNodes[renderedNodes.length - 1];
                    if (afterHasContent) {
                        const afterParagraph = createAfterBlock();
                        appendFragmentContent(afterParagraph, afterFragment);
                        ensurePlaceholder(afterParagraph);
                        lastInserted.after(afterParagraph);
                    }
                } else {
                    let anchor = block;
                    for (const node of renderedNodes) {
                        anchor.after(node);
                        anchor = node;
                    }
                    lastInserted = anchor;
                    if (afterHasContent) {
                        const afterParagraph = createAfterBlock();
                        appendFragmentContent(afterParagraph, afterFragment);
                        ensurePlaceholder(afterParagraph);
                        anchor.after(afterParagraph);
                    }
                    ensurePlaceholder(block);
                }
            } else {
                block.after(...renderedNodes);
            }
        } else {
            const top = block !== null ? (topLevelBlockFor(block) ?? block) : null;
            if (top !== null && top.parentNode === surface) {
                let anchor = top;
                for (const node of renderedNodes) {
                    anchor.after(node);
                    anchor = node;
                }
                lastInserted = anchor;
            } else {
                surface.append(...renderedNodes);
                lastInserted = renderedNodes[renderedNodes.length - 1];
            }
        }
        for (const node of renderedNodes) {
            if (!(node instanceof Element)) {
                continue;
            }
            if (node.matches('p, li')) {
                ensurePlaceholder(node);
            }
            for (const nestedBlock of node.querySelectorAll('p, li')) {
                ensurePlaceholder(nestedBlock);
            }
            if (node.matches('pre')) {
                ensureCodeBlockEditable(node);
            }
            for (const pre of node.querySelectorAll('pre')) {
                ensureCodeBlockEditable(pre);
            }
        }
        const previousLastChild = surface.lastElementChild;
        ensureTrailingEditableBlock(surface);
        const addedTrailing = previousLastChild !== surface.lastElementChild
            ? surface.lastElementChild
            : null;
        const lastTop = lastInserted instanceof Element
            ? lastInserted
            : topLevelBlockFor(lastInserted ?? surface);
        if (addedTrailing !== null && lastTop === addedTrailing.previousElementSibling) {
            ensurePlaceholder(addedTrailing);
            placeCaretAtStart(addedTrailing);
        } else if (lastInserted instanceof Element) {
            const lastLeafBlock = lastInserted.matches('p, li, pre')
                ? lastInserted
                : ([...lastInserted.querySelectorAll('li, p, pre')].pop() ?? lastInserted);
            const caretBlock = lastLeafBlock.matches('p, li, pre')
                ? lastLeafBlock
                : (lastLeafBlock.querySelector('li, p, pre') ?? lastLeafBlock);
            if (caretBlock.tagName === 'PRE') {
                ensureCodeBlockEditable(caretBlock);
                placeCaretAtEnd(caretBlock);
            } else if (caretBlock.matches('p, li')) {
                ensurePlaceholder(caretBlock);
                placeCaretAtEnd(caretBlock);
            } else {
                placeCaretAtStart(caretBlock);
            }
        }
        stripZeroWidthSentinels();
        mergeAdjacentInlineFormats(surface);
        refreshTextNodeSourceMetadata(surface);
        return true;
    }

    function insertPastedText(text, breakFormats = false) {
        let range = focusWithRange();
        if (range === null) {
            return false;
        }
        if (closestCodeBlockForRange(range) !== null) {
            return insertPastedTextIntoCodeBlock(range, text);
        }
        if (pasteRequiresBlockRendering(text)) {
            return insertPastedBlocks(text);
        }
        const startBlock = closestEditableBlock(range.startContainer, surface);
        const removeStrayBreaks = startBlock !== null && blockIsEmptyForCleanup(startBlock);
        const affectedBlocks = !range.collapsed ? collectAffectedBlocks(range) : [];
        if (!range.collapsed) {
            const normalized = normalizeSelectionDeletion(range, affectedBlocks);
            range = normalized.range;
        }
        if (range === null) {
            return false;
        }
        if (breakFormats) {
            const plainNode = insertPlainTextBreakingFormats(range, text);
            normalizePlainTextInsertion(plainNode, affectedBlocks);
            if (plainNode.isConnected) {
                placeCaret(plainNode, (plainNode.nodeValue ?? '').length);
            }
            applyInputSubstitutions({inputType: 'insertText'});
            stripZeroWidthSentinels();
            ensureTrailingEditableBlock(surface);
            refreshTextNodeSourceMetadata(surface);
            return true;
        }
        const splitMetadata = captureInsertionTextMetadata(range);
        const plainNode = document.createTextNode(text);
        range.insertNode(plainNode);
        restoreInsertionTextMetadata(splitMetadata, plainNode);
        const after = document.createRange();
        after.setStart(plainNode, text.length);
        after.collapse(true);
        const selection = window.getSelection();
        if (selection !== null) {
            selection.removeAllRanges();
            selection.addRange(after);
        }
        normalizePlainTextInsertion(plainNode, affectedBlocks);
        if (removeStrayBreaks) {
            const ownerBlock = closestEditableBlock(plainNode, surface);
            if (ownerBlock !== null) {
                for (const br of [...ownerBlock.children]) {
                    if (br.tagName === 'BR') {
                        br.remove();
                    }
                }
            }
        }
        if (plainNode.isConnected) {
            placeCaret(plainNode, (plainNode.nodeValue ?? '').length);
        }
        normalizeInlineFormatWhitespace(surface);
        applyLiveFormatting();
        applyInputSubstitutions({inputType: 'insertText'});
        wrapStraySurfaceNodes(surface);
        for (const block of surface.querySelectorAll('p, li')) {
            ensurePlaceholder(block);
        }
        for (const pre of surface.querySelectorAll('pre')) {
            ensureCodeBlockEditable(pre);
        }
        stripZeroWidthSentinels();
        for (const pre of surface.querySelectorAll('pre')) {
            normalizeCodeBlockTrailingNewlineCaret(pre);
        }
        ensureTrailingEditableBlock(surface);
        mergeAdjacentInlineFormats(surface);
        refreshTextNodeSourceMetadata(surface);
        return true;
    }

    function pastePlainText(text) {
        if (text === '') {
            return;
        }
        let preMaterializationSnapshot = null;
        let pendingBlockEscapeState = null;
        if (pendingBlockEscape !== null) {
            if (maxLength !== null) {
                preMaterializationSnapshot = captureSurfaceSnapshot();
                pendingBlockEscapeState = capturePendingBlockEscapeState(pendingBlockEscape);
            }
            materializePendingBlockEscapeTarget();
        }
        const previousDisabledFormat = disabledInlineFormat;
        let breakFormats = false;
        if (disabledInlineFormat !== null) {
            const currentRange = readRangeInSurface();
            if (currentRange !== null
                && rangesHaveSameBoundaries(currentRange, disabledInlineFormat.range)) {
                breakFormats = true;
            } else {
                disabledInlineFormat = null;
            }
        }
        if (maxLength === null) {
            disabledInlineFormat = null;
            insertPastedText(text, breakFormats);
            syncFromSurface();
            return;
        }
        const baseSnapshot = captureSurfaceSnapshot();
        const previousRaw = String(control.value ?? '');
        const attempt = (candidate, restore) => {
            if (restore) {
                restoreSurfaceSnapshot(baseSnapshot);
            }
            disabledInlineFormat = null;
            insertPastedText(candidate, breakFormats);
            return maxLengthAllowsRaw(serializeSurface(surface), previousRaw);
        };
        if (attempt(text, false)) {
            syncFromSurface();
            return;
        }
        if (maxLength > 0) {
            const startLength = Math.min(text.length - 1, maxLength);
            for (let length = startLength; length >= 1; length--) {
                if (attempt(text.slice(0, length), true)) {
                    syncFromSurface();
                    return;
                }
            }
        }
        if (preMaterializationSnapshot !== null) {
            restoreSurfaceSnapshot(preMaterializationSnapshot);
            restorePendingBlockEscapeState(pendingBlockEscapeState);
        } else {
            restoreSurfaceSnapshot(baseSnapshot);
        }
        restoreDisabledFormatState(previousDisabledFormat);
        updateLayout();
        syncValidation();
        saveSelection();
    }

    function handleEnter(range, allowMarkdownBlock = false) {
        const block = closestEditableBlock(range.startContainer, surface);
        if (block === null) {
            const paragraph = createEditableParagraph();
            surface.append(paragraph);
            placeCaretAtStart(paragraph);
            return;
        }
        if (block.tagName === 'PRE') {
            insertNewlineInCode(range);
            return;
        }
        if (block.tagName === 'LI') {
            handleListEnter(block, range);
            return;
        }
        if (allowMarkdownBlock && isSimpleInlineParagraph(block)
            && blockCaretAtInlineEnd(block, range)
            && convertMarkdownBlockOnEnter(block)) {
            return;
        }
        if (isSimpleInlineParagraph(block) && blockIsEmptyForCleanup(block)) {
            ensurePlaceholder(block);
            const paragraph = createEditableParagraph();
            block.after(paragraph);
            placeCaretInBlockStartVisible(paragraph);
            return;
        }
        splitParagraphAtRange(block, range);
    }

    function convertMarkdownBlockOnEnter(block) {
        if (!(block instanceof Element) || block.tagName !== 'P') {
            return false;
        }
        if (block.classList.contains('wysiwyg-heading')
            || block.classList.contains('wysiwyg-subtext')
            || isInsideCode(block, surface)) {
            return false;
        }
        const source = serializeInlineSourceChildren(block);
        if (source === '' || source.includes('\n')) {
            return false;
        }
        const heading = HEADING_PATTERN.exec(source);
        if (heading !== null && heading[2].trim() !== '') {
            const level = heading[1].length;
            const element = makeElement('p', `wysiwyg-heading wysiwyg-heading--${level}`);
            element.setAttribute('role', 'heading');
            element.setAttribute('aria-level', String(level));
            appendInlineNodes(element, heading[2]);
            block.replaceWith(element);
            const paragraph = createEditableParagraph();
            element.after(paragraph);
            placeCaretInBlockStartVisible(paragraph);
            refreshTextNodeSourceMetadata(surface);
            return true;
        }
        const listMatch = /^([-*]|\d+\.) +(.*)$/.exec(source);
        if (listMatch === null || listMatch[2].trim() === '') {
            return false;
        }
        const list = makeElement(/\d+\./.test(listMatch[1]) ? 'ol' : 'ul', 'wysiwyg-list');
        const item = document.createElement('li');
        appendInlineNodes(item, listMatch[2]);
        ensurePlaceholder(item);
        list.append(item);
        block.replaceWith(list);
        placeCaretInBlockEndVisible(item);
        const itemRange = readRangeInSurface();
        if (itemRange !== null) {
            handleListEnter(item, itemRange);
        }
        refreshTextNodeSourceMetadata(surface);
        return true;
    }

    function handleListEnter(item, range) {
        const list = closestList(item, surface);
        if (list === null) {
            splitParagraphAtRange(item, range);
            return;
        }
        if (isListItemEmpty(item)) {
            const topList = outermostListFor(item, surface) ?? list;
            const topLevel = topLevelBlockFor(topList) ?? topList;
            item.remove();
            pruneEmptyListsBelowTopLevel(list, topList, surface);
            const paragraph = createEditableParagraph();
            if (topList.isConnected && topList.querySelector('li') !== null) {
                const anchor = topLevel !== null && topLevel.isConnected ? topLevel : topList;
                anchor.after(paragraph);
            } else if (topList.isConnected) {
                topList.replaceWith(paragraph);
            } else if (topLevel !== null && topLevel.isConnected) {
                topLevel.after(paragraph);
            } else {
                surface.append(paragraph);
            }
            placeCaretInBlockStartVisible(paragraph);
            return;
        }
        const inlineRange = blockInlineContentRange(item);
        const atInlineStart = inlineRange === null ? true : blockCaretAtInlineStart(item, range);
        if (atInlineStart) {
            const newItem = document.createElement('li');
            ensurePlaceholder(newItem);
            item.before(newItem);
            placeCaretInBlockStartVisible(newItem);
            return;
        }
        const newItem = document.createElement('li');
        const afterRange = document.createRange();
        afterRange.setStart(range.endContainer, range.endOffset);
        if (inlineRange !== null) {
            afterRange.setEnd(inlineRange.endContainer, inlineRange.endOffset);
        } else {
            afterRange.setEnd(item, item.childNodes.length);
        }
        const afterFragment = extractRangeContentsPreservingMetadata(afterRange);
        pruneEmptyInlineWrappers(afterFragment);
        const trimmedAfter = trimFragmentEdges(afterFragment);
        newItem.append(trimmedAfter);
        removeTrailingHardBreakFromBlock(item);
        ensurePlaceholder(newItem);
        item.after(newItem);
        ensurePlaceholder(item);
        placeCaretInBlockStartVisible(newItem);
    }

    function blockCaretAtInlineStart(block, range) {
        if (!range.collapsed) {
            return false;
        }
        const inlineRange = blockInlineContentRange(block);
        if (inlineRange === null) {
            return false;
        }
        const beforeRange = document.createRange();
        try {
            beforeRange.setStart(inlineRange.startContainer, inlineRange.startOffset);
            beforeRange.setEnd(range.startContainer, range.startOffset);
        } catch {
            return false;
        }
        return !fragmentHasInlineContent(beforeRange.cloneContents());
    }

    function splitParagraphAtRange(block, range) {
        if (blockCaretAtInlineStart(block, range)) {
            const paragraph = createEditableParagraph();
            block.before(paragraph);
            placeCaretInBlockStartVisible(paragraph);
            return;
        }
        const newBlock = makeElement('p', 'wysiwyg-paragraph');
        if (block.classList.contains('wysiwyg-heading') || block.classList.contains('wysiwyg-subtext')) {
            newBlock.className = 'wysiwyg-paragraph';
        } else if (block.classList.contains('wysiwyg-paragraph')) {
            newBlock.className = 'wysiwyg-paragraph';
        }
        const afterRange = document.createRange();
        afterRange.setStart(range.endContainer, range.endOffset);
        afterRange.setEnd(block, block.childNodes.length);
        const afterFragment = extractRangeContentsPreservingMetadata(afterRange);
        pruneEmptyInlineWrappers(afterFragment);
        pruneEmptyInlineWrappers(block);
        newBlock.append(afterFragment);
        removeTrailingHardBreakFromBlock(block);
        ensurePlaceholder(newBlock);
        block.after(newBlock);
        ensurePlaceholder(block);
        placeCaretInBlockStartVisible(newBlock);
    }

    function setSelectionForNodes(nodes) {
        const selection = window.getSelection();
        if (selection === null || nodes.length === 0) {
            return;
        }
        const first = nodes[0];
        const last = nodes[nodes.length - 1];
        const selected = document.createRange();
        if (first.nodeType === Node.TEXT_NODE) {
            selected.setStart(first, 0);
        } else {
            selected.setStartBefore(first);
        }
        if (last.nodeType === Node.TEXT_NODE) {
            selected.setEnd(last, (last.nodeValue ?? '').length);
        } else {
            selected.setEndAfter(last);
        }
        selection.removeAllRanges();
        selection.addRange(selected);
    }

    function toggleFormatOffRange(range, formatElement, tag, className) {
        const parent = formatElement.parentNode;
        if (parent === null) {
            return [];
        }
        const selectedFragment = extractRangeContentsPreservingMetadata(range);
        unwrapMatchingFormatsInFragment(selectedFragment, tag, className);
        const beforeFragment = document.createDocumentFragment();
        if (formatElement.contains(range.startContainer) || range.startContainer === formatElement) {
            const beforeRange = document.createRange();
            try {
                beforeRange.setStart(formatElement, 0);
                beforeRange.setEnd(range.startContainer, range.startOffset);
                beforeFragment.append(extractRangeContentsPreservingMetadata(beforeRange));
            } catch {
                // Leave the before fragment empty if the range cannot be split.
            }
        }
        const insertedNodes = [...selectedFragment.childNodes];
        if (fragmentHasRenderableContent(beforeFragment)) {
            const beforeClone = formatElement.cloneNode(false);
            beforeClone.append(beforeFragment);
            parent.insertBefore(beforeClone, formatElement);
        }
        parent.insertBefore(selectedFragment, formatElement);
        if (!fragmentHasRenderableContent(formatElement)) {
            formatElement.remove();
        }
        return insertedNodes;
    }

    function toggleFormatOnRange(range, tag, className, marker, plainTextOnly) {
        const fragment = extractRangeContentsPreservingMetadata(range);
        unwrapMatchingFormatsInFragment(fragment, tag, className);
        let wrapper;
        if (plainTextOnly) {
            wrapper = createFormatElement('code', 'wysiwyg-inline-code', '`');
            wrapper.textContent = fragment.textContent ?? '';
        } else {
            wrapper = createFormatElement(tag, className, marker);
            wrapper.append(fragment);
        }
        const insertedNodes = [...wrapper.childNodes];
        range.insertNode(wrapper);
        const merged = mergeAdjacentFormats(wrapper);
        if (insertedNodes.length === 0) {
            return [merged];
        }
        return insertedNodes;
    }

    function trimInlineSelectionRange(range, block) {
        if (range.collapsed) {
            return range;
        }
        const map = visibleCharacterMap(block);
        if (map.positions.length === 0) {
            return null;
        }
        let first = null;
        let last = null;
        for (let index = 0; index < map.positions.length; index++) {
            if (/\s/.test(map.text[index])) {
                continue;
            }
            const position = map.positions[index];
            const afterStart = compareDomPositions(
                range.startContainer,
                range.startOffset,
                position.node,
                position.offset,
            ) <= 0;
            const beforeEnd = compareDomPositions(
                position.node,
                position.offset,
                range.endContainer,
                range.endOffset,
            ) < 0;
            if (afterStart && beforeEnd) {
                if (first === null) {
                    first = position;
                }
                last = position;
            }
        }
        if (first === null || last === null) {
            return null;
        }
        const trimmed = document.createRange();
        trimmed.setStart(first.node, first.offset);
        trimmed.setEnd(last.node, last.offset + 1);
        return trimmed;
    }

    function toggleInlineFormat(tag, className, marker, plainTextOnly = false) {
        const range = focusWithRange();
        if (isInsideCode(range.startContainer, surface) || isInsideCode(range.endContainer, surface)) {
            return;
        }
        if (range.collapsed) {
            const existingStart = findFormatAncestor(range.startContainer, surface, tag, className);
            if (existingStart !== null) {
                unwrapElement(existingStart);
            } else {
                const wrapper = createFormatElement(tag, className, marker);
                wrapper.append(document.createTextNode(ZERO_WIDTH_SPACE));
                range.insertNode(wrapper);
                placeCaret(wrapper.firstChild, 1);
            }
            syncFromSurface();
            return;
        }
        const blocks = selectedEditableBlocks(range);
        const touchedBlocks = new Set(blocks);
        const applyRange = (subRange) => {
            if (subRange === null || subRange.collapsed) {
                return [];
            }
            const block = closestEditableBlock(subRange.startContainer, surface);
            if (block !== null) {
                touchedBlocks.add(block);
            }
            if (block === null || isInsideCode(subRange.startContainer, surface)
                || isInsideCode(subRange.endContainer, surface)) {
                return [];
            }
            const trimmedRange = trimInlineSelectionRange(subRange, block);
            if (trimmedRange === null || trimmedRange.collapsed) {
                return [];
            }
            if (isInsideCode(trimmedRange.startContainer, surface)
                || isInsideCode(trimmedRange.endContainer, surface)) {
                return [];
            }
            const startFormat = findFormatAncestor(trimmedRange.startContainer, surface, tag, className);
            const endFormat = findFormatAncestor(trimmedRange.endContainer, surface, tag, className);
            if (startFormat !== null && startFormat === endFormat) {
                return toggleFormatOffRange(trimmedRange, startFormat, tag, className);
            }
            return toggleFormatOnRange(trimmedRange, tag, className, marker, plainTextOnly);
        };
        const insertedNodes = [];
        if (blocks.length <= 1) {
            const block = blocks[0] ?? null;
            const subRange = block !== null ? inlineSelectionRangeForBlock(block, range) : null;
            if (subRange !== null) {
                insertedNodes.push(...applyRange(subRange));
            } else if (block === null
                && !isInsideCode(range.startContainer, surface)
                && !isInsideCode(range.endContainer, surface)) {
                insertedNodes.push(...applyRange(range));
            }
        } else {
            for (const block of blocks) {
                const subRange = inlineSelectionRangeForBlock(block, range);
                if (subRange !== null) {
                    insertedNodes.push(...applyRange(subRange));
                }
            }
        }
        for (const block of touchedBlocks) {
            if (block.isConnected) {
                pruneEmptyInlineWrappers(block);
                ensurePlaceholder(block);
            }
        }
        setSelectionForNodes(insertedNodes);
        syncFromSurface();
    }

    function selectedContentParts(block, range) {
        if (range.collapsed) {
            const selected = copyBlockContent(block);
            return {
                before: document.createDocumentFragment(),
                selected,
                after: document.createDocumentFragment(),
                collapsed: true,
            };
        }
        const inlineRange = blockInlineContentRange(block);
        if (inlineRange === null) {
            return null;
        }
        const overlap = intersectRanges(range, inlineRange);
        if (overlap === null) {
            return null;
        }
        const beforeRange = document.createRange();
        beforeRange.setStart(inlineRange.startContainer, inlineRange.startOffset);
        beforeRange.setEnd(overlap.startContainer, overlap.startOffset);
        const before = trimFragmentEdges(
            stripNestedListsFromFragment(cloneRangeContentsPreservingMetadata(beforeRange)),
        );
        const selected = stripNestedListsFromFragment(
            cloneRangeContentsPreservingMetadata(overlap),
        );
        const afterRange = document.createRange();
        afterRange.setStart(overlap.endContainer, overlap.endOffset);
        afterRange.setEnd(inlineRange.endContainer, inlineRange.endOffset);
        const after = trimFragmentEdges(
            stripNestedListsFromFragment(cloneRangeContentsPreservingMetadata(afterRange)),
        );
        return {before, selected, after, collapsed: false};
    }

    function appendFragmentContent(parent, fragment) {
        parent.append(fragment);
        if (parent.textContent.replaceAll(ZERO_WIDTH_SPACE, '') === '' && parent.querySelector('br') === null) {
            ensurePlaceholder(parent);
        }
    }

    function createResidualListItem(fragment) {
        const item = document.createElement('li');
        appendFragmentContent(item, fragment);
        return item;
    }

    function cleanupEmptyLists() {
        let changed = true;
        while (changed) {
            changed = false;
            for (const list of [...surface.querySelectorAll('ul, ol')]) {
                if (!list.isConnected || list.querySelector('li') !== null) {
                    continue;
                }
                const parent = list.parentNode;
                const parentLi = parent instanceof Element && parent.tagName === 'LI'
                    ? parent
                    : null;
                if (parent !== null) {
                    for (const child of [...list.childNodes]) {
                        if (child.nodeType === Node.COMMENT_NODE) {
                            parent.insertBefore(child, list);
                        }
                    }
                }
                list.remove();
                changed = true;
                if (parentLi !== null && isListItemEmpty(parentLi)) {
                    const grandParent = parentLi.parentNode;
                    if (grandParent !== null) {
                        for (const child of [...parentLi.childNodes]) {
                            if (child.nodeType === Node.COMMENT_NODE) {
                                grandParent.insertBefore(child, parentLi);
                            }
                        }
                    }
                    parentLi.remove();
                }
            }
        }
    }

    function liftMarkerToSurface(marker, root) {
        let guard = 0;
        while (marker.parentNode !== null && marker.parentNode !== root && guard++ < 256) {
            const parent = marker.parentNode;
            if (!(parent instanceof Element)) {
                break;
            }
            if (parent.tagName === 'LI') {
                const list = parent.parentNode;
                if (!(list instanceof Element)
                    || !(list.matches('ul, ol') || list.classList.contains('wysiwyg-list'))) {
                    break;
                }
                const beforeItem = document.createElement('li');
                const afterItem = document.createElement('li');
                while (parent.firstChild !== null && parent.firstChild !== marker) {
                    beforeItem.append(parent.firstChild);
                }
                marker.remove();
                while (parent.firstChild !== null) {
                    afterItem.append(parent.firstChild);
                }
                const replacement = [];
                if (beforeItem.firstChild !== null) {
                    replacement.push(beforeItem);
                }
                replacement.push(marker);
                if (afterItem.firstChild !== null) {
                    replacement.push(afterItem);
                }
                parent.replaceWith(...replacement);
                continue;
            }
            if (parent.matches('ul, ol') || parent.classList.contains('wysiwyg-list')) {
                const beforeList = parent.cloneNode(false);
                const afterList = parent.cloneNode(false);
                while (parent.firstChild !== null && parent.firstChild !== marker) {
                    beforeList.append(parent.firstChild);
                }
                marker.remove();
                while (parent.firstChild !== null) {
                    afterList.append(parent.firstChild);
                }
                const replacement = [];
                if (beforeList.firstChild !== null) {
                    replacement.push(beforeList);
                }
                replacement.push(marker);
                if (afterList.firstChild !== null) {
                    replacement.push(afterList);
                }
                parent.replaceWith(...replacement);
                continue;
            }
            if (parent.tagName === 'P' || parent.tagName === 'DIV'
                || parent.tagName === 'H1' || parent.tagName === 'H2' || parent.tagName === 'H3'
                || parent.matches('blockquote, pre')) {
                const beforeBlock = parent.cloneNode(false);
                const afterBlock = parent.cloneNode(false);
                while (parent.firstChild !== null && parent.firstChild !== marker) {
                    beforeBlock.append(parent.firstChild);
                }
                marker.remove();
                while (parent.firstChild !== null) {
                    afterBlock.append(parent.firstChild);
                }
                const replacement = [];
                if (beforeBlock.firstChild !== null) {
                    replacement.push(beforeBlock);
                }
                replacement.push(marker);
                if (afterBlock.firstChild !== null) {
                    replacement.push(afterBlock);
                }
                parent.replaceWith(...replacement);
                continue;
            }
            break;
        }
        return marker.parentNode === root;
    }

    function createGeneratedBlock(command, fragmentOrFragments) {
        const fragments = Array.isArray(fragmentOrFragments) ? fragmentOrFragments : [fragmentOrFragments];
        if (command === 'blockquote') {
            const quote = makeElement('blockquote', 'wysiwyg-blockquote');
            if (fragments.length === 0) {
                fragments.push(document.createDocumentFragment());
            }
            if (fragments.some((fragment) => hasMeaningfulFragment(fragment))) {
                for (const fragment of fragments) {
                    const paragraph = makeElement('p', 'wysiwyg-paragraph');
                    appendFragmentContent(paragraph, fragment);
                    quote.append(paragraph);
                }
            }
            return quote;
        }
        if (command === 'code-block') {
            const pre = makeElement('pre', 'wysiwyg-code-block');
            const code = makeElement('code');
            const texts = [];
            for (const fragment of fragments) {
                texts.push(fragmentPlainText(fragment));
            }
            code.textContent = texts.join('\n');
            pre.append(code);
            ensureCodeBlockEditable(pre);
            return pre;
        }
        const listTag = command === 'ordered-list' ? 'ol' : 'ul';
        const list = makeElement(listTag, 'wysiwyg-list');
        if (fragments.length === 0) {
            fragments.push(document.createDocumentFragment());
        }
        for (const fragment of fragments) {
            const item = document.createElement('li');
            appendFragmentContent(item, fragment);
            list.append(item);
        }
        return list;
    }

    function selectedEditableBlocks(range) {
        if (range.collapsed) {
            const block = closestEditableBlock(range.startContainer, surface);
            return block === null || isInsideCode(block, surface) ? [] : [block];
        }
        const candidates = [...surface.querySelectorAll('p, li')].filter(
            (block) => !isInsideCode(block, surface),
        );
        return candidates.filter((block) => {
            const inlineRange = blockInlineContentRange(block);
            return inlineRange !== null && intersectRanges(range, inlineRange) !== null;
        });
    }

    function collectBlockCommandSelection(range) {
        const blocks = selectedEditableBlocks(range);
        if (blocks.length === 0) {
            return null;
        }
        const multi = blocks.length > 1;
        const parts = [];
        for (const block of blocks) {
            const part = selectedContentParts(block, range);
            if (part === null) {
                continue;
            }
            if (multi) {
                part.selected = trimFragmentEdges(part.selected);
            }
            parts.push({block, ...part});
        }
        if (parts.length === 0) {
            return null;
        }
        return {
            blocks: parts.map((part) => part.block),
            parts,
            before: parts[0].before,
            selected: parts.map((part) => part.selected),
            after: parts[parts.length - 1].after,
            collapsed: parts.some((part) => part.collapsed),
        };
    }

    function placeCaretForGeneratedBlock(generated, isListCommand) {
        if (generated === null || !generated.isConnected) {
            return;
        }
        if (isListCommand) {
            const item = generated.querySelector('li');
            if (item !== null) {
                if (blockIsEmptyForCleanup(item)) {
                    placeCaretInBlockStartVisible(item);
                } else {
                    placeCaretAtEnd(item);
                }
            }
            return;
        }
        if (generated.tagName === 'PRE') {
            ensureCodeBlockEditable(generated);
            placeCaretAtEnd(generated);
            return;
        }
        const paragraphs = [...generated.querySelectorAll('p')];
        const lastParagraph = paragraphs[paragraphs.length - 1] ?? null;
        if (lastParagraph !== null) {
            if (blockIsEmptyForCleanup(lastParagraph)) {
                placeCaretInBlockStartVisible(lastParagraph);
            } else {
                placeCaretAtEnd(lastParagraph);
            }
            return;
        }
        const nextBlock = adjacentEditableBlockForWord(generated, 1);
        if (nextBlock !== null) {
            placeCaretInBlockStartVisible(nextBlock);
        } else {
            placeCaretAtStart(generated);
        }
    }

    function insertGeneratedBlock(command) {
        let range = focusWithRange();
        let startBlock = closestEditableBlock(range.startContainer, surface);
        const isListCommand = command === 'bullet-list' || command === 'ordered-list';
        if (startBlock === null) {
            const candidates = [...surface.querySelectorAll('p, li')]
                .filter((block) => !isInsideCode(block, surface));
            startBlock = candidates[candidates.length - 1] ?? null;
        }
        if (startBlock === null || startBlock.tagName === 'PRE' || isInsideCode(startBlock, surface)) {
            const paragraph = createEditableParagraph();
            if (startBlock !== null) {
                startBlock.after(paragraph);
            } else {
                surface.append(paragraph);
            }
            placeCaretAtStart(paragraph);
            range = readRangeInSurface() ?? range;
            startBlock = paragraph;
        }
        let selectionRange = readRangeInSurface() ?? range;
        if (!startBlock.contains(selectionRange.startContainer) && selectionRange.startContainer !== startBlock) {
            placeCaretAtEnd(startBlock);
            selectionRange = readRangeInSurface() ?? range;
        }
        const blocks = selectedEditableBlocks(selectionRange);
        if (blocks.length === 0) {
            return;
        }
        if (isListCommand && blocks.every((entry) => entry.tagName === 'LI')) {
            const targetTag = command === 'ordered-list' ? 'ol' : 'ul';
            const lists = new Set();
            for (const entry of blocks) {
                const list = closestList(entry, surface);
                if (list !== null) {
                    lists.add(list);
                }
            }
            const selection = window.getSelection();
            const currentRange = selection !== null && selection.rangeCount > 0
                ? selection.getRangeAt(0)
                : null;
            const savedSelection = currentRange !== null
                && (currentRange.startContainer === surface || surface.contains(currentRange.startContainer))
                ? {
                    startNode: currentRange.startContainer,
                    startOffset: currentRange.startOffset,
                    endNode: currentRange.endContainer,
                    endOffset: currentRange.endOffset,
                    collapsed: currentRange.collapsed,
                }
                : null;
            const replacements = new Map();
            for (const list of lists) {
                if (list.tagName.toLowerCase() !== targetTag) {
                    const replacement = makeElement(targetTag, 'wysiwyg-list');
                    while (list.firstChild !== null) {
                        replacement.append(list.firstChild);
                    }
                    list.replaceWith(replacement);
                    replacements.set(list, replacement);
                }
            }
            if (savedSelection !== null) {
                const mapNode = (node) => replacements.get(node) ?? node;
                const startNode = mapNode(savedSelection.startNode);
                const endNode = mapNode(savedSelection.endNode);
                if (startNode.isConnected && endNode.isConnected) {
                    const restored = document.createRange();
                    try {
                        restored.setStart(startNode, savedSelection.startOffset);
                        restored.setEnd(endNode, savedSelection.endOffset);
                        if (savedSelection.collapsed) {
                            restored.collapse(true);
                        }
                        surface.focus({preventScroll: true});
                        if (selection !== null) {
                            selection.removeAllRanges();
                            selection.addRange(restored);
                        }
                    } catch {
                        // Keep the browser's fallback selection if boundaries are invalid.
                    }
                }
            }
            saveSelection();
            syncFromSurface();
            return;
        }
        const selection = collectBlockCommandSelection(selectionRange);
        if (selection === null) {
            return;
        }
        const selectedBlocks = selection.blocks;
        const hasNestedListContext = selectedBlocks.some((block) => {
            if (block.tagName !== 'LI') {
                return false;
            }
            const list = closestList(block, surface);
            return (list !== null && list.parentElement !== surface)
                || block.querySelector('ul, ol') !== null;
        });
        if (hasNestedListContext) {
            const blockMarker = document.createComment('wysiwyg-block-marker');
            const lastPart = selection.parts[selection.parts.length - 1];
            const depthOf = (block) => {
                let depth = 0;
                let current = block.parentElement;
                while (current !== null && current !== surface) {
                    if (current.tagName === 'LI') {
                        depth++;
                    }
                    current = current.parentElement;
                }
                return depth;
            };
            const orderedParts = [...selection.parts].sort(
                (first, second) => depthOf(second.block) - depthOf(first.block),
            );
            const firstPart = selection.parts[0];
            for (const part of orderedParts) {
                const block = part.block;
                if (!block.isConnected) {
                    continue;
                }
                const isFirstPart = part === firstPart;
                if (block.tagName === 'P') {
                    let beforeParagraph = null;
                    if (hasMeaningfulFragment(part.before)) {
                        beforeParagraph = makeElement('p', 'wysiwyg-paragraph');
                        appendFragmentContent(beforeParagraph, part.before);
                    }
                    let afterParagraph = null;
                    if (hasMeaningfulFragment(part.after)) {
                        afterParagraph = makeElement('p', 'wysiwyg-paragraph');
                        appendFragmentContent(afterParagraph, part.after);
                    }
                    if (isFirstPart) {
                        const replacement = [];
                        if (beforeParagraph !== null) {
                            replacement.push(beforeParagraph);
                        }
                        replacement.push(blockMarker);
                        if (afterParagraph !== null) {
                            replacement.push(afterParagraph);
                        }
                        block.replaceWith(...replacement);
                    } else if (beforeParagraph !== null || afterParagraph !== null) {
                        block.replaceWith(...[beforeParagraph, afterParagraph].filter((node) => node !== null));
                    } else {
                        block.remove();
                    }
                    continue;
                }
                for (const nested of [...block.children].filter((child) => isListElement(child))) {
                    if (nested.querySelector('li') === null) {
                        nested.remove();
                    }
                }
                const remainingNestedLists = [...block.children].filter((child) => isListElement(child));
                const beforeItem = hasMeaningfulFragment(part.before)
                    ? createResidualListItem(part.before)
                    : null;
                const afterItem = hasMeaningfulFragment(part.after)
                    ? createResidualListItem(part.after)
                    : null;
                if (isFirstPart) {
                    const replacement = [];
                    if (beforeItem !== null) {
                        replacement.push(beforeItem);
                    }
                    replacement.push(blockMarker);
                    let afterHost = afterItem;
                    if (remainingNestedLists.length > 0) {
                        if (afterHost === null) {
                            afterHost = document.createElement('li');
                        }
                        for (const nested of remainingNestedLists) {
                            afterHost.append(nested);
                        }
                    }
                    if (afterHost !== null) {
                        replacement.push(afterHost);
                    }
                    block.replaceWith(...replacement);
                    continue;
                }
                if (beforeItem === null && afterItem === null) {
                    if (remainingNestedLists.length > 0) {
                        for (const child of [...block.childNodes]) {
                            if (!isListElement(child)) {
                                child.remove();
                            }
                        }
                    } else {
                        block.remove();
                    }
                } else {
                    const residualItems = [];
                    if (beforeItem !== null) {
                        residualItems.push(beforeItem);
                    }
                    if (afterItem !== null) {
                        residualItems.push(afterItem);
                    }
                    const host = afterItem ?? beforeItem;
                    for (const nested of remainingNestedLists) {
                        host.append(nested);
                    }
                    block.replaceWith(...residualItems);
                }
            }
            cleanupEmptyLists();
            if (blockMarker.parentNode !== null && blockMarker.parentNode !== surface) {
                liftMarkerToSurface(blockMarker, surface);
            }
            let markerHasFollowingEditable = false;
            if (blockMarker.parentNode === surface) {
                let sibling = blockMarker.nextSibling;
                while (sibling !== null) {
                    if (sibling instanceof Element && editableBlockWithin(sibling, 1) !== null) {
                        markerHasFollowingEditable = true;
                        break;
                    }
                    sibling = sibling.nextSibling;
                }
            }
            const trailingNeeded = !isListCommand
                && !(lastPart.block.tagName === 'P' && hasMeaningfulFragment(lastPart.after))
                && !markerHasFollowingEditable;
            const generated = createGeneratedBlock(command, selection.selected);
            const trailing = trailingNeeded ? createEditableParagraph() : null;
            if (blockMarker.parentNode === surface) {
                surface.insertBefore(generated, blockMarker);
                if (trailing !== null) {
                    surface.insertBefore(trailing, blockMarker);
                }
                blockMarker.remove();
            } else {
                surface.append(generated);
                if (trailing !== null) {
                    surface.append(trailing);
                }
                blockMarker.remove();
            }
            cleanupEmptyLists();
            placeCaretForGeneratedBlock(generated, isListCommand);
            saveSelection();
            syncFromSurface();
            return;
        }
        const generated = createGeneratedBlock(command, selection.selected);
        const containerFor = (block) => (
            block.tagName === 'LI' ? (closestList(block, surface) ?? block) : block
        );
        const containers = [];
        for (const block of selectedBlocks) {
            const container = containerFor(block);
            if (!containers.includes(container)) {
                containers.push(container);
            }
        }
        const firstBlock = selectedBlocks[0];
        const lastBlock = selectedBlocks[selectedBlocks.length - 1];
        const firstContainer = containerFor(firstBlock);
        const lastContainer = containerFor(lastBlock);
        const directItems = (list) => [...list.children].filter((child) => child.tagName === 'LI');
        const beforeNodes = [];
        const afterNodes = [];
        if (firstBlock.tagName === 'LI' && firstContainer.matches('ul, ol')) {
            const items = directItems(firstContainer);
            const firstIndex = items.indexOf(firstBlock);
            const beforeItems = firstIndex > 0 ? items.slice(0, firstIndex) : [];
            const beforeList = makeElement(firstContainer.tagName.toLowerCase(), 'wysiwyg-list');
            for (const item of beforeItems) {
                beforeList.append(item);
            }
            if (hasMeaningfulFragment(selection.before)) {
                const residual = document.createElement('li');
                appendFragmentContent(residual, selection.before);
                beforeList.append(residual);
            }
            if (beforeList.querySelector('li') !== null) {
                beforeNodes.push(beforeList);
            }
        } else if (hasMeaningfulFragment(selection.before)) {
            const beforeParagraph = makeElement('p', 'wysiwyg-paragraph');
            appendFragmentContent(beforeParagraph, selection.before);
            beforeNodes.push(beforeParagraph);
        }
        if (lastBlock.tagName === 'LI' && lastContainer.matches('ul, ol')) {
            const items = directItems(lastContainer);
            const lastIndex = items.indexOf(lastBlock);
            const afterItems = lastIndex >= 0 ? items.slice(lastIndex + 1) : [];
            const afterList = makeElement(lastContainer.tagName.toLowerCase(), 'wysiwyg-list');
            if (hasMeaningfulFragment(selection.after)) {
                const residual = document.createElement('li');
                appendFragmentContent(residual, selection.after);
                afterList.append(residual);
            }
            for (const item of afterItems) {
                afterList.append(item);
            }
            if (afterList.querySelector('li') !== null) {
                afterNodes.push(afterList);
            }
        } else if (hasMeaningfulFragment(selection.after)) {
            const afterParagraph = makeElement('p', 'wysiwyg-paragraph');
            appendFragmentContent(afterParagraph, selection.after);
            afterNodes.push(afterParagraph);
        }
        const finalNodes = [...beforeNodes, generated, ...afterNodes];
        if (!isListCommand && afterNodes.length === 0) {
            finalNodes.push(createEditableParagraph());
        }
        const anchor = containers[0] ?? firstBlock;
        anchor.replaceWith(...finalNodes);
        for (const container of containers.slice(1)) {
            if (container.isConnected) {
                container.remove();
            }
        }
        for (const list of [...surface.querySelectorAll('ul, ol')]) {
            if (list.querySelector('li') === null) {
                list.remove();
            }
        }
        placeCaretForGeneratedBlock(generated, isListCommand);
        saveSelection();
        syncFromSurface();
    }

    function insertHorizontalRule() {
        const range = focusWithRange();
        const block = closestEditableBlock(range.startContainer, surface);
        const hr = createHorizontalRule();
        const insertRuleAfterNode = (anchor, replaceAnchor = false) => {
            const nextBlock = adjacentEditableBlockForWord(anchor, 1);
            if (nextBlock !== null) {
                if (replaceAnchor) {
                    anchor.replaceWith(hr);
                } else {
                    anchor.after(hr);
                }
                placeCaretInBlockStartVisible(nextBlock);
                return;
            }
            const trailing = createEditableParagraph();
            if (replaceAnchor) {
                anchor.replaceWith(hr, trailing);
            } else {
                anchor.after(hr, trailing);
            }
            placeCaretInBlockStartVisible(trailing);
        };
        if (block !== null && closestList(block, surface) !== null) {
            const topList = outermostListFor(block, surface);
            const topLevel = topList !== null ? (topLevelBlockFor(topList) ?? topList) : null;
            if (topList !== null && topList.querySelector('li') === null) {
                insertRuleAfterNode(topList, true);
            } else if (topLevel !== null && topLevel.isConnected) {
                insertRuleAfterNode(topLevel);
            } else {
                const trailing = createEditableParagraph();
                surface.append(hr, trailing);
                placeCaretInBlockStartVisible(trailing);
            }
        } else if (block !== null && block.tagName === 'P' && !hasMeaningfulSiblings(block, null)
            && block.textContent.replaceAll(ZERO_WIDTH_SPACE, '').trim() === '') {
            insertRuleAfterNode(block, true);
        } else if (block !== null) {
            insertRuleAfterNode(block);
        } else {
            const trailing = createEditableParagraph();
            surface.append(hr, trailing);
            placeCaretInBlockStartVisible(trailing);
        }
    }

    function toggleHeading() {
        const range = focusWithRange();
        let block = closestEditableBlock(range.startContainer, surface);
        if (block === null) {
            const candidates = [...surface.querySelectorAll('p')]
                .filter((entry) => !isInsideCode(entry, surface));
            block = candidates[candidates.length - 1] ?? null;
            if (block !== null) {
                if (blockIsEmptyForCleanup(block)) {
                    placeCaretInBlockStartVisible(block);
                } else {
                    placeCaretAtEnd(block);
                }
            }
        }
        if (block === null || block.tagName !== 'P') {
            return;
        }
        if (block.classList.contains('wysiwyg-heading')) {
            block.classList.remove('wysiwyg-heading', 'wysiwyg-heading--1', 'wysiwyg-heading--2', 'wysiwyg-heading--3');
            block.classList.add('wysiwyg-paragraph');
            block.removeAttribute('role');
            block.removeAttribute('aria-level');
        } else {
            block.classList.remove('wysiwyg-paragraph');
            block.classList.add('wysiwyg-heading', 'wysiwyg-heading--1');
            block.setAttribute('role', 'heading');
            block.setAttribute('aria-level', '1');
        }
        if (blockIsEmptyForCleanup(block)) {
            ensurePlaceholder(block);
            ensureVisibleCaretInEmptyBlock();
        }
        saveSelection();
        syncFromSurface();
    }

    function runCommand(command) {
        if (destroyed) {
            return;
        }
        const previousDisabledFormat = disabledInlineFormat;
        const executed = runWithMaxLengthGuard(() => {
            disabledInlineFormat = null;
            pendingBlockEscape = null;
            switch (command) {
                case 'bold':
                    toggleInlineFormat('strong', null, '**');
                    return;
                case 'italic':
                    toggleInlineFormat('em', null, '*');
                    return;
                case 'underline':
                    toggleInlineFormat('u', null, '__');
                    return;
                case 'strikethrough':
                    toggleInlineFormat('s', null, '~~');
                    return;
                case 'spoiler':
                    toggleInlineFormat('span', 'wysiwyg-spoiler', '||');
                    return;
                case 'inline-code':
                    toggleInlineFormat('code', 'wysiwyg-inline-code', '`', true);
                    return;
                case 'blockquote':
                case 'code-block':
                case 'bullet-list':
                case 'ordered-list':
                    insertGeneratedBlock(command);
                    syncFromSurface();
                    return;
                case 'heading':
                    toggleHeading();
                    return;
                case 'horizontal-rule':
                    insertHorizontalRule();
                    syncFromSurface();
                    return;
                default:
                    return;
            }
        });
        if (!executed) {
            restoreDisabledFormatState(previousDisabledFormat);
        }
    }

    for (const [name, button] of toolbarButtons) {
        button.addEventListener('mousedown', (event) => {
            event.preventDefault();
        });
        button.addEventListener('click', (event) => {
            event.preventDefault();
            runCommand(name);
        });
    }

    surface.addEventListener('keydown', handleKeyDown);
    surface.addEventListener('beforeinput', handleBeforeInput);
    surface.addEventListener('input', handleSurfaceInput);
    surface.addEventListener('mousedown', () => {
        disabledInlineFormat = null;
        pendingBlockEscape = null;
    });
    surface.addEventListener('paste', (event) => {
        event.preventDefault();
        const text = (event.clipboardData?.getData('text/plain') ?? '').replace(/\r\n?/g, '\n');
        if (text === '') {
            return;
        }
        pastePlainText(text);
    });
    surface.addEventListener('dragover', (event) => {
        event.preventDefault();
    });
    surface.addEventListener('drop', (event) => {
        event.preventDefault();
        const text = (event.dataTransfer?.getData('text/plain') ?? '').replace(/\r\n?/g, '\n');
        if (text === '') {
            return;
        }
        pastePlainText(text);
    });
    surface.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a') : null;
        if (link !== null && surface.contains(link)) {
            event.preventDefault();
        }
    });
    surface.addEventListener('keyup', saveSelection);
    surface.addEventListener('mouseup', saveSelection);
    surface.addEventListener('focus', () => {
        saveSelection();
        attachSelectionListener();
    });
    surface.addEventListener('blur', () => {
        disabledInlineFormat = null;
        pendingBlockEscape = null;
        saveSelection();
        detachSelectionListener();
    });

    const onSelectionChange = () => {
        if (!destroyed) {
            saveSelection();
        }
    };
    let selectionListenerAttached = false;
    function attachSelectionListener() {
        if (!selectionListenerAttached) {
            document.addEventListener('selectionchange', onSelectionChange);
            selectionListenerAttached = true;
        }
    }
    function detachSelectionListener() {
        if (selectionListenerAttached) {
            document.removeEventListener('selectionchange', onSelectionChange);
            selectionListenerAttached = false;
        }
    }
    control.addEventListener('input', handleControlInput);

    try {
        renderFromControl();
        updateToolbarState();
        if (typeof MutationObserver !== 'undefined') {
            validationObserver = new MutationObserver(() => syncValidation());
            validationObserver.observe(control, {
                attributes: true,
                attributeFilter: ['aria-invalid', 'aria-describedby'],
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
    } catch (error) {
        destroyed = true;
        validationObserver?.disconnect();
        detachSelectionListener();
        control.removeEventListener('input', handleControlInput);
        restoreControlAttributes();
        if (originalParent !== null) {
            originalParent.insertBefore(control, originalNextSibling);
            wrapper.remove();
        } else {
            wrapper.removeChild(control);
            wrapper.remove();
        }
        throw error;
    }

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
            if (control.value !== lastSyncedValue) {
                renderFromControl();
            } else {
                updateLayout();
            }
        },
        serialize() {
            return serializeSurface(surface);
        },
        getValue() {
            return control.value;
        },
        setValue(value) {
            if (destroyed) {
                return;
            }
            control.value = String(value);
            renderFromControl();
        },
        executeCommand(command) {
            runCommand(command);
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
            detachSelectionListener();
            control.removeEventListener('input', handleControlInput);
            restoreControlAttributes();
            editorInstances.delete(control);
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
    return editor;
}

export const createWysiwygEditor = attachWysiwygEditor;

export function getWysiwygEditor(control) {
    return editorInstances.get(control) ?? null;
}
