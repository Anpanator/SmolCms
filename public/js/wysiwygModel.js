/**
 * Canonical WYSIWYG markdown document model, serializer, and safe DOM renderer.
 *
 * The model is the single source of truth: markdown is parsed into block and
 * inline nodes that retain their exact source lexemes. `serialize()` returns
 * the retained source for untouched nodes and deterministic canonical markdown
 * for edited or newly created nodes. `render()` builds DOM nodes directly
 * without `innerHTML` and without zero-width-space sentinels. Importing this
 * module has no side effects.
 */

const INLINE_ESCAPABLE = new Set([
    '\\', '`', '*', '_', '~', '|', '>', '#', '-', '+', '.', '!', '[', ']', '(', ')', '{', '}',
]);

const LIST_ITEM_PATTERN = /^( *)([-*]|\d+\.)( +)(.*)$/;
const HEADING_PATTERN = /^( {0,3})(#{1,3})( +)(.*)$/;
const SUBTEXT_PATTERN = /^( {0,3})(-#)( +)(.*)$/;
const QUOTE_PATTERN = /^ {0,3}>/;
const MULTILINE_QUOTE_PATTERN = /^( {0,3})>>> ?(.*)$/;
const FENCE_PATTERN = /^( {0,3})(`{3,})(.*)$/;
const CLOSING_FENCE_PATTERN = /^ {0,3}(`{3,})[ \t]*$/;
const HR_PATTERN = /^( {0,3})---([ \t]*)$/;
const MAX_BLOCKQUOTE_DEPTH = 8;
const MAX_LINK_DEPTH = 4;
const PLACEHOLDER_ATTRIBUTE = 'data-wysiwyg-placeholder';

const INLINE_FORMATS = Object.freeze({
    bold: Object.freeze({
        type: 'strong',
        marker: '**',
        element: Object.freeze({tag: 'strong'}),
        danger: Object.freeze(['*']),
    }),
    italic: Object.freeze({
        type: 'emphasis',
        marker: '*',
        element: Object.freeze({tag: 'em'}),
        leading: Object.freeze(['*', '_']),
        danger: Object.freeze(['*', '_']),
    }),
    underline: Object.freeze({
        type: 'underline',
        marker: '__',
        element: Object.freeze({tag: 'u'}),
        danger: Object.freeze(['_']),
    }),
    strikethrough: Object.freeze({
        type: 'strike',
        marker: '~~',
        element: Object.freeze({tag: 's'}),
        danger: Object.freeze(['~']),
    }),
    spoiler: Object.freeze({
        type: 'spoiler',
        marker: '||',
        element: Object.freeze({tag: 'span', className: 'wysiwyg-spoiler', tabindex: '0'}),
        danger: Object.freeze(['|']),
    }),
    'inline-code': Object.freeze({type: 'code', marker: '`'}),
});
const INLINE_FORMAT_ENTRIES = Object.entries(INLINE_FORMATS);
const WRAPPER_FORMAT_ENTRIES = INLINE_FORMAT_ENTRIES.filter(
    ([, format]) => format.element !== undefined,
);

export const INLINE_FORMAT_MARKERS = Object.freeze(Object.fromEntries(
    INLINE_FORMAT_ENTRIES.map(([command, format]) => [command, format.marker]),
));

export const INLINE_COMMAND_TYPES = Object.freeze(Object.fromEntries(
    INLINE_FORMAT_ENTRIES.map(([command, format]) => [command, format.type]),
));

export const INLINE_TYPE_COMMANDS = Object.freeze(Object.fromEntries(
    INLINE_FORMAT_ENTRIES.map(([command, format]) => [format.type, command]),
));

export const INLINE_COMMANDS = new Set(Object.keys(INLINE_FORMATS));

const WRAPPER_ELEMENTS = Object.freeze(Object.fromEntries(
    WRAPPER_FORMAT_ENTRIES.map(([, format]) => [format.type, format.element]),
));

const LEADING_MARKER_CHARACTERS = Object.freeze(Object.fromEntries([
    ...WRAPPER_FORMAT_ENTRIES.map(([, format]) => [
        format.type,
        new Set(format.leading ?? [format.marker[0]]),
    ]),
    ['code', new Set(['`'])],
    ['link', new Set(['['])],
]));

const WRAPPER_DANGER_CHARACTERS = Object.freeze(Object.fromEntries(
    WRAPPER_FORMAT_ENTRIES.map(([, format]) => [format.type, format.danger ?? []]),
));

const FIRST_SERIALIZED_CHARACTERS = Object.freeze(Object.fromEntries([
    ...INLINE_FORMAT_ENTRIES.map(([, format]) => [format.type, format.marker[0]]),
    ['link', '['],
]));

export function makeElement(tag, className = '') {
    const element = document.createElement(tag);
    if (className !== '') {
        element.className = className;
    }
    return element;
}

export function isInlineBlock(block) {
    return block !== null && block !== undefined
        && (block.type === 'paragraph' || block.type === 'heading' || block.type === 'subtext');
}

function isWhitespace(character) {
    return character === undefined || /\s/.test(character);
}

function isAlphaNumeric(character) {
    return character !== undefined && /[\p{L}\p{N}]/u.test(character);
}

function isSafeLinkUrl(url) {
    if (typeof url !== 'string' || url === '' || /[\u0000-\u001f\u007f-\u009f]/.test(url)) {
        return false;
    }
    return /^(?:https?:\/\/|mailto:)/i.test(url);
}

/* ------------------------------------------------------------------ */
/* Inline parsing                                                      */
/* ------------------------------------------------------------------ */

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

function parseLinkToken(text, start, depth) {
    if (depth >= MAX_LINK_DEPTH) {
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
            children: parseInline(label, depth + 1),
            raw: text.slice(start, closeParen + 1),
            start,
            end: closeParen + 1,
        },
        next: closeParen + 1,
    };
}

const ARROW_SUBSTITUTIONS = [
    ['<->', '↔'],
    ['->', '→'],
    ['<-', '←'],
];

function arrowAt(text, index) {
    for (const [source, value] of ARROW_SUBSTITUTIONS) {
        if (text.startsWith(source, index)) {
            return {source, value};
        }
    }
    return null;
}

function isInlineSpecial(text, index) {
    const character = text[index];
    if (character === '\\' || character === '`' || character === '*'
        || character === '_' || character === '~' || character === '|' || character === '[') {
        return true;
    }
    return arrowAt(text, index) !== null;
}

function inlineTextToken(value, raw, start, end) {
    return {type: 'text', value, raw, start, end};
}

function inlineDelimiterToken(char, length, text, start) {
    return {
        type: 'delim',
        char,
        length,
        raw: text.slice(start, start + length),
        start,
        end: start + length,
        prevChar: start > 0 ? text[start - 1] : undefined,
        nextChar: text[start + length],
    };
}

function tokenizeInline(text, depth = 0) {
    const tokens = [];
    let index = 0;
    while (index < text.length) {
        const character = text[index];
        if (character === '\\') {
            const next = text[index + 1];
            if (next !== undefined && INLINE_ESCAPABLE.has(next)) {
                tokens.push({
                    type: 'escape',
                    value: next,
                    raw: text.slice(index, index + 2),
                    start: index,
                    end: index + 2,
                });
                index += 2;
            } else {
                tokens.push(inlineTextToken('\\', '\\', index, index + 1));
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
                tokens.push(inlineTextToken(literal, literal, index, index + run));
                index += run;
                continue;
            }
            let content = text.slice(index + run, close);
            if (content.startsWith(' ') && content.endsWith(' ') && content.trim() !== '') {
                content = content.slice(1, -1);
            }
            tokens.push({
                type: 'code',
                text: content,
                markerLength: run,
                raw: text.slice(index, close + run),
                start: index,
                end: close + run,
            });
            index = close + run;
            continue;
        }
        if (character === '*' || character === '_') {
            let run = 1;
            while (text[index + run] === character) {
                run++;
            }
            tokens.push(inlineDelimiterToken(character, run, text, index));
            index += run;
            continue;
        }
        if (character === '~' || character === '|') {
            let run = 1;
            while (text[index + run] === character) {
                run++;
            }
            if (run === 2) {
                tokens.push(inlineDelimiterToken(character, 2, text, index));
            } else {
                const literal = character.repeat(run);
                tokens.push(inlineTextToken(literal, literal, index, index + run));
            }
            index += run;
            continue;
        }
        if (character === '[') {
            const link = parseLinkToken(text, index, depth);
            if (link !== null) {
                tokens.push(link.token);
                index = link.next;
                continue;
            }
        }
        const arrow = arrowAt(text, index);
        if (arrow !== null) {
            tokens.push(inlineTextToken(
                arrow.value,
                arrow.source,
                index,
                index + arrow.source.length,
            ));
            index += arrow.source.length;
            continue;
        }
        let end = index + 1;
        while (end < text.length && !isInlineSpecial(text, end)) {
            end++;
        }
        const raw = text.slice(index, end);
        tokens.push(inlineTextToken(raw, raw, index, end));
        index = end;
    }
    return tokens;
}

function makeTextNode(value, source) {
    const node = {type: 'text', text: value};
    if (typeof source === 'string') {
        node.source = source;
    }
    return node;
}

function appendLiteral(stack, value, source) {
    if (value === '') {
        return;
    }
    stack[stack.length - 1].nodes.push(makeTextNode(value, source));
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

function wrapperTypeFor(frame) {
    if (frame.char === '*') {
        return frame.marker === '**' ? 'strong' : 'emphasis';
    }
    if (frame.char === '_') {
        return frame.marker === '__' ? 'underline' : 'emphasis';
    }
    if (frame.char === '~') {
        return 'strike';
    }
    return 'spoiler';
}

function wrapInlineFrame(frame, closeRaw) {
    const children = frame.nodes;
    const node = {
        type: wrapperTypeFor(frame),
        marker: frame.marker,
        children,
    };
    if (children.every(isCleanInline)) {
        node.source = frame.openRaw + children.map((child) => child.source).join('') + closeRaw;
    }
    return node;
}

function processDelimiter(token, stack) {
    if (token.type !== 'delim') {
        return;
    }
    const {char} = token;
    let remaining = token.length;
    let cursor = 0;

    while (remaining > 0 && stack.length > 1) {
        const top = stack[stack.length - 1];
        if (top.char !== char) {
            break;
        }
        const need = top.marker.length;
        if (remaining < need) {
            break;
        }
        if (token.prevChar === undefined || isWhitespace(token.prevChar)) {
            break;
        }
        if (top.nodes.length === 0) {
            break;
        }
        if (need === 1 && remaining > 1) {
            const deeperFits = canConsumeDeeper(stack, remaining - 1, char);
            const leftoverCanOpen = token.nextChar !== undefined && !isWhitespace(token.nextChar);
            if (!deeperFits && leftoverCanOpen && remaining < 3) {
                break;
            }
        }
        remaining -= need;
        const closeRaw = token.raw.slice(cursor, cursor + need);
        cursor += need;
        stack.pop();
        stack[stack.length - 1].nodes.push(wrapInlineFrame(top, closeRaw));
    }

    if (remaining === 0) {
        return;
    }

    const canOpen = token.nextChar !== undefined && !isWhitespace(token.nextChar);
    const underscoreBlocked = char === '_' && remaining < 2
        && isAlphaNumeric(token.prevChar) && token.nextChar !== '*';
    if (canOpen && !underscoreBlocked) {
        let left = remaining;
        if (char === '*' || char === '_') {
            while (left >= 2) {
                const openRaw = token.raw.slice(cursor, cursor + 2);
                stack.push({char, marker: char + char, openRaw, nodes: []});
                cursor += 2;
                left -= 2;
            }
            if (left === 1) {
                const openRaw = token.raw.slice(cursor, cursor + 1);
                stack.push({char, marker: char, openRaw, nodes: []});
                cursor += 1;
                left = 0;
            }
        } else if (left === 2) {
            const openRaw = token.raw.slice(cursor, cursor + 2);
            stack.push({char, marker: char + char, openRaw, nodes: []});
            cursor += 2;
            left = 0;
        }
        if (left > 0) {
            appendLiteral(stack, char.repeat(left), token.raw.slice(cursor, cursor + left));
        }
        return;
    }

    appendLiteral(stack, char.repeat(remaining), token.raw.slice(cursor, cursor + remaining));
}

export function parseInline(source, depth = 0) {
    const text = String(source ?? '');
    const tokens = tokenizeInline(text, depth);
    const root = {char: null, marker: null, nodes: []};
    const stack = [root];

    for (const token of tokens) {
        if (token.type === 'text') {
            stack[stack.length - 1].nodes.push(makeTextNode(token.value, token.raw));
            continue;
        }
        if (token.type === 'escape') {
            stack[stack.length - 1].nodes.push(makeTextNode(token.value, token.raw));
            continue;
        }
        if (token.type === 'code') {
            stack[stack.length - 1].nodes.push({
                type: 'code',
                text: token.text,
                markerLength: token.markerLength,
                source: token.raw,
            });
            continue;
        }
        if (token.type === 'link') {
            stack[stack.length - 1].nodes.push({
                type: 'link',
                url: token.url,
                children: token.children,
                source: token.raw,
            });
            continue;
        }
        processDelimiter(token, stack);
    }

    while (stack.length > 1) {
        const frame = stack.pop();
        const parent = stack[stack.length - 1];
        parent.nodes.push(makeTextNode(frame.openRaw, frame.openRaw));
        for (const node of frame.nodes) {
            parent.nodes.push(node);
        }
    }

    return root.nodes;
}

export function isCleanInline(node) {
    if (node === null || typeof node !== 'object') {
        return false;
    }
    if (typeof node.source !== 'string') {
        return false;
    }
    if (Array.isArray(node.children) && !node.children.every(isCleanInline)) {
        return false;
    }
    return true;
}

export function inlineNodeVisibleLength(node) {
    if (node.type === 'text' || node.type === 'code') {
        return String(node.text ?? '').length;
    }
    if (node.type === 'break') {
        return 1;
    }
    if (node.type === 'link' || Array.isArray(node.children)) {
        return inlineVisibleLength(node.children ?? []);
    }
    return 0;
}

export function inlineVisibleLength(nodes) {
    let length = 0;
    for (const node of nodes) {
        length += inlineNodeVisibleLength(node);
    }
    return length;
}

export function inlineVisibleText(nodes) {
    let text = '';
    for (const node of nodes) {
        if (node.type === 'text' || node.type === 'code') {
            text += node.text;
        } else if (node.type === 'break') {
            text += '\n';
        } else if (node.type === 'link' || Array.isArray(node.children)) {
            text += inlineVisibleText(node.children ?? []);
        }
    }
    return text;
}

export function inlineCodeRanges(nodes) {
    const ranges = [];
    const walk = (list, base) => {
        let cursor = base;
        for (const node of list ?? []) {
            const length = inlineNodeVisibleLength(node);
            const start = cursor;
            const end = start + length;
            cursor = end;
            if (node?.type === 'code') {
                if (length > 0) {
                    ranges.push({start, end});
                }
            } else if (Array.isArray(node?.children)) {
                walk(node.children, start);
            }
        }
    };
    walk(nodes, 0);
    return ranges;
}

export function inlineCodeAtOffset(nodes, offset) {
    let atStart = false;
    let atEnd = false;
    let inside = false;
    const walk = (list, base) => {
        let cursor = base;
        for (const node of list ?? []) {
            const length = inlineNodeVisibleLength(node);
            const start = cursor;
            const end = start + length;
            cursor = end;
            if (node?.type === 'code') {
                if (length > 0) {
                    if (start === offset) {
                        atStart = true;
                    }
                    if (end === offset) {
                        atEnd = true;
                    }
                    if (start < offset && offset < end) {
                        inside = true;
                    }
                }
            } else if (Array.isArray(node?.children)) {
                walk(node.children, start);
            }
        }
    };
    walk(nodes, 0);
    return {atStart, atEnd, inside};
}

function escapeInlineText(text, previousContext = undefined, nextContext = undefined) {
    const lines = text.split('\n');
    return lines.map((line, lineIndex) => {
        let escaped = '';
        for (let index = 0; index < line.length; index++) {
            const character = line[index];
            const previous = index > 0
                ? line[index - 1]
                : (lineIndex === 0 ? previousContext : '\n');
            const next = index + 1 < line.length
                ? line[index + 1]
                : (lineIndex === lines.length - 1 ? nextContext : '\n');
            if (character === '\\') {
                escaped += '\\\\';
            } else if (character === '*' || character === '`' || character === '[' || character === ']') {
                escaped += `\\${character}`;
            } else if (character === '_') {
                const intraword = isAlphaNumeric(previous) && isAlphaNumeric(next);
                escaped += intraword ? '_' : '\\_';
            } else if ((character === '~' || character === '|')
                && (previous === character || next === character)) {
                escaped += `\\${character}`;
            } else if (character === '-' && (next === '>' || previous === '<')) {
                escaped += '\\-';
            } else {
                escaped += character;
            }
        }
        return escaped;
    }).join('\n');
}

export function backtickFenceLength(text, minimum = 3) {
    let longestRun = 0;
    for (const match of String(text ?? '').matchAll(/`+/g)) {
        longestRun = Math.max(longestRun, match[0].length);
    }
    return Math.max(minimum, longestRun + 1);
}

export function serializeCodeSpan(content) {
    const clean = String(content ?? '');
    if (clean === '') {
        return '';
    }
    const runs = new Set();
    for (const match of clean.matchAll(/`+/g)) {
        runs.add(match[0].length);
    }
    let fenceLength = 1;
    while (runs.has(fenceLength)) {
        fenceLength++;
    }
    const fence = '`'.repeat(fenceLength);
    const needsPadding = fenceLength >= 3 || (clean.trim() !== '' && (
        clean.startsWith(' ') || clean.endsWith(' ')
        || clean.startsWith('`') || clean.endsWith('`')
    ));
    const body = needsPadding ? ` ${clean} ` : clean;
    return `${fence}${body}${fence}`;
}

export function flattenSameTypeWrappers(nodes, type) {
    const flattened = [];
    for (const node of nodes ?? []) {
        if (node !== null && typeof node === 'object' && node.type === type
            && Array.isArray(node.children)) {
            flattened.push(...flattenSameTypeWrappers(node.children, type));
        } else {
            flattened.push(node);
        }
    }
    return flattened;
}

function hasUnescapedTrailingCharacter(content, character) {
    if (!content.endsWith(character)) {
        return false;
    }
    let slashes = 0;
    for (let index = content.length - 2; index >= 0 && content[index] === '\\'; index--) {
        slashes++;
    }
    return slashes % 2 === 0;
}

function escapeRunBoundaryInfo(content, marker) {
    if (marker.length !== 2 || (marker[0] !== '~' && marker[0] !== '|')) {
        return {text: content, startEscaped: false, endEscaped: false};
    }
    const character = marker[0];
    let escaped = content;
    let startEscaped = false;
    let endEscaped = false;
    if (escaped.startsWith(character)) {
        escaped = `\\${escaped}`;
        startEscaped = true;
    }
    if (hasUnescapedTrailingCharacter(escaped, character)) {
        escaped = `${escaped.slice(0, -1)}\\${character}`;
        endEscaped = true;
    }
    return {text: escaped, startEscaped, endEscaped};
}

function wrapperMarkerForLine(node, content, prevChar = undefined) {
    const fallback = defaultMarkerForNode({type: node.type});
    let marker = typeof node.marker === 'string' && node.marker !== ''
        ? node.marker
        : fallback;
    if (node.type === 'emphasis') {
        if (marker !== '*' && marker !== '_') {
            marker = '*';
        }
        const underscoreAllowed = prevChar === undefined
            || (!isAlphaNumeric(prevChar) && prevChar !== '_');
        if (content.startsWith('*')) {
            const ambiguousRun = !hasUnescapedTrailingCharacter(content, '*');
            marker = ambiguousRun || underscoreAllowed ? '_' : '*';
        } else if (content.startsWith('_')) {
            marker = '*';
        } else if (marker === '_' && !underscoreAllowed) {
            marker = '*';
        }
    }
    return marker;
}

function firstSerializedCharacter(node) {
    if (node === null || node === undefined) {
        return undefined;
    }
    if (node.type === 'text') {
        const serialized = isCleanInline(node) ? node.source : escapeInlineText(node.text);
        return serialized[0];
    }
    if (node.type === 'break') {
        return node.kind === 'hard' ? '\\' : '\n';
    }
    return FIRST_SERIALIZED_CHARACTERS[node.type];
}

function protectTextHead(piece, previousPiece, previousNode) {
    if (piece === '' || previousPiece === '') {
        return piece;
    }
    if (previousNode === null || previousNode === undefined) {
        return piece;
    }
    if (!isInlineWrapperNode(previousNode) && previousNode.type !== 'code') {
        return piece;
    }
    const last = previousPiece[previousPiece.length - 1];
    if ((last === '*' || last === '_' || last === '~' || last === '|' || last === '`')
        && piece[0] === last) {
        return `\\${piece}`;
    }
    return piece;
}

function protectTextTail(piece, nextNode) {
    if (piece === '') {
        return piece;
    }
    if (nextNode === null || nextNode === undefined) {
        return piece;
    }
    const nextFirst = firstSerializedCharacter(nextNode);
    if (trailingBackslashCount(piece) % 2 === 1
        && (nextNode.type === 'break' || nextFirst === '\n'
            || (nextFirst !== undefined && INLINE_ESCAPABLE.has(nextFirst)))) {
        piece += '\\';
    }
    const markerCharacters = LEADING_MARKER_CHARACTERS[nextNode.type] ?? null;
    if (markerCharacters !== null) {
        const last = piece[piece.length - 1];
        let slashes = 0;
        for (let cursor = piece.length - 2; cursor >= 0 && piece[cursor] === '\\'; cursor--) {
            slashes++;
        }
        if (markerCharacters.has(last) && slashes % 2 === 0) {
            piece = `${piece.slice(0, -1)}\\${last}`;
        }
    }
    return piece;
}

function nodeContainsInlineTarget(node, target) {
    if (target === null || target === undefined) {
        return false;
    }
    if (node === target) {
        return true;
    }
    if (!Array.isArray(node?.children)) {
        return false;
    }
    return node.children.some((child) => nodeContainsInlineTarget(child, target));
}

function normalizeInlineCodeSequence(nodes) {
    const normalized = [];
    for (const node of nodes ?? []) {
        if (node === null || node === undefined) {
            continue;
        }
        const previous = normalized[normalized.length - 1];
        if (node.type === 'code' && previous?.type === 'code') {
            normalized[normalized.length - 1] = {
                type: 'code',
                text: String(previous.text ?? '') + String(node.text ?? ''),
            };
            continue;
        }
        normalized.push(node);
    }
    return normalized;
}

export function isInlineWrapperNode(node) {
    return node !== null && typeof node === 'object'
        && WRAPPER_ELEMENTS[node.type] !== undefined;
}

function escapeDangerCharacters(piece, dangerChars) {
    if (piece === '' || dangerChars === null || dangerChars === undefined
        || dangerChars.size === 0) {
        return piece;
    }
    let escaped = '';
    for (let index = 0; index < piece.length; index++) {
        const character = piece[index];
        if (dangerChars.has(character) && INLINE_ESCAPABLE.has(character)) {
            let slashes = 0;
            for (let cursor = index - 1; cursor >= 0 && piece[cursor] === '\\'; cursor--) {
                slashes++;
            }
            if (slashes % 2 === 0) {
                escaped += `\\${character}`;
                continue;
            }
        }
        escaped += character;
    }
    return escaped;
}

function unionDangerCharacters(dangerChars, characters) {
    const union = new Set(dangerChars ?? []);
    for (const character of characters) {
        union.add(character);
    }
    return union;
}

function serializeWrapperNode(node, prevChar, target, dangerChars = null) {
    const children = flattenSameTypeWrappers(node.children ?? [], node.type);
    const childDangerChars = unionDangerCharacters(dangerChars, WRAPPER_DANGER_CHARACTERS[node.type] ?? []);
    const innerResult = serializeInlineSequence(children, undefined, target, childDangerChars);
    const inner = innerResult.text;
    const innerTarget = innerResult.targetEnd;
    if (inner === '') {
        return {
            text: '',
            targetEnd: node === target ? 0 : innerTarget,
        };
    }
    const lines = inner.split('\n');
    let output = '';
    let targetEnd = null;
    let inputCursor = 0;
    for (let index = 0; index < lines.length; index++) {
        const line = lines[index];
        const isLast = index === lines.length - 1;
        let content = line;
        let trailingHard = false;
        if (!isLast && trailingBackslashCount(content) % 2 === 1) {
            content = content.slice(0, -1);
            trailingHard = true;
        }
        let closingEscape = false;
        if (!trailingHard && trailingBackslashCount(content) % 2 === 1) {
            content += '\\';
            closingEscape = true;
        }
        let leadLen = 0;
        while (leadLen < content.length && /\s/.test(content[leadLen])) {
            leadLen++;
        }
        let trailStart = content.length;
        while (trailStart > leadLen && /\s/.test(content[trailStart - 1])) {
            trailStart--;
        }
        const leading = content.slice(0, leadLen);
        const middle = content.slice(leadLen, trailStart);
        const trailing = content.slice(trailStart);
        let lineOut;
        let marker = '';
        let escapedMiddle = '';
        let startEscaped = false;
        let endEscaped = false;
        const midLen = middle.length;
        if (middle === '') {
            lineOut = leading;
        } else {
            const contextChar = leading !== ''
                ? leading[leading.length - 1]
                : (index === 0 ? prevChar : undefined);
            marker = wrapperMarkerForLine(node, middle, contextChar);
            const escaped = escapeRunBoundaryInfo(middle, marker);
            escapedMiddle = escaped.text;
            startEscaped = escaped.startEscaped;
            endEscaped = escaped.endEscaped;
            lineOut = `${leading}${marker}${escapedMiddle}${marker}${trailing}`;
        }
        if (trailingHard) {
            lineOut += '\\';
        }
        if (innerTarget !== null && targetEnd === null
            && innerTarget >= inputCursor && innerTarget <= inputCursor + line.length) {
            const local = innerTarget - inputCursor;
            if (local > content.length) {
                targetEnd = output.length + lineOut.length;
            } else if (middle === '') {
                targetEnd = output.length + Math.min(local, leading.length);
            } else if (local <= leadLen) {
                targetEnd = output.length + local;
            } else if (local <= leadLen + midLen) {
                const midOffset = local - leadLen;
                let escapedOffset = midOffset;
                if (startEscaped && midOffset > 0) {
                    escapedOffset++;
                }
                if (endEscaped && midOffset >= midLen) {
                    escapedOffset++;
                }
                targetEnd = output.length + leadLen + marker.length + escapedOffset;
            } else {
                targetEnd = output.length + leadLen + marker.length + escapedMiddle.length
                    + marker.length + (local - leadLen - midLen);
            }
            if (closingEscape && local >= line.length) {
                targetEnd++;
            }
        }
        output += lineOut;
        inputCursor += line.length + 1;
        if (!isLast) {
            output += '\n';
        }
    }
    if (targetEnd === null && innerTarget !== null) {
        targetEnd = output.length;
    }
    if (targetEnd === null && node === target) {
        targetEnd = output.length;
    }
    return {text: output, targetEnd};
}

function serializeInlineNodeInternal(
    node,
    prevChar = undefined,
    target = null,
    forceCanonical = false,
    dangerChars = null,
) {
    if (isCleanInline(node) && !forceCanonical && !nodeContainsInlineTarget(node, target)) {
        return {
            text: node.source,
            targetEnd: node === target ? node.source.length : null,
        };
    }
    switch (node.type) {
        case 'text': {
            const text = isCleanInline(node) ? node.source : escapeInlineText(node.text);
            return {text, targetEnd: node === target ? text.length : null};
        }
        case 'break': {
            const text = node.kind === 'hard' ? '\\\n' : '\n';
            return {text, targetEnd: node === target ? text.length : null};
        }
        case 'code': {
            const content = String(node.text ?? '');
            const text = !content.includes('\n')
                ? serializeCodeSpan(content)
                : content.split('\n')
                    .map((line) => (line === '' ? '' : serializeCodeSpan(line)))
                    .join('\n');
            return {text, targetEnd: node === target ? text.length : null};
        }
        case 'link': {
            const label = serializeInlineSequence(
                node.children ?? [],
                undefined,
                target,
                unionDangerCharacters(dangerChars, ['[', ']']),
            );
            const text = `[${label.text}](${node.url})`;
            const targetEnd = label.targetEnd !== null
                ? 1 + label.targetEnd
                : (node === target ? text.length : null);
            return {text, targetEnd};
        }
        default:
            if (WRAPPER_ELEMENTS[node.type] !== undefined) {
                return serializeWrapperNode(node, prevChar, target, dangerChars);
            }
            return {text: '', targetEnd: null};
    }
}

function serializeInlineSequence(
    nodes,
    initialPrevChar = undefined,
    target = null,
    dangerChars = null,
) {
    const list = normalizeInlineCodeSequence(nodes);
    let output = '';
    let targetEnd = null;
    let prevChar = initialPrevChar;
    let previousNode = null;
    let previousPiece = '';
    for (let index = 0; index < list.length; index++) {
        const node = list[index];
        const nextNode = list[index + 1] ?? null;
        let piece;
        let pieceTargetEnd = null;
        if (node.type === 'text') {
            const previousNodeEntry = list[index - 1];
            const previousText = previousNodeEntry?.type === 'text'
                && !isCleanInline(previousNodeEntry)
                ? inlineVisibleText([previousNodeEntry]).slice(-1)
                : undefined;
            const nextText = nextNode?.type === 'text'
                && !isCleanInline(nextNode)
                ? inlineVisibleText([nextNode])[0]
                : undefined;
            piece = isCleanInline(node)
                ? node.source
                : escapeInlineText(node.text, previousText, nextText);
            piece = escapeDangerCharacters(piece, dangerChars);
            piece = protectTextHead(piece, previousPiece, previousNode);
            piece = protectTextTail(piece, nextNode);
            if (node === target) {
                pieceTargetEnd = piece.length;
            }
        } else {
            let forceCanonical = false;
            if (node.type === 'emphasis' && isCleanInline(node)
                && typeof node.source === 'string' && node.source !== '') {
                const firstCharacter = node.source[0];
                const lastCharacter = node.source[node.source.length - 1];
                const previousCharacter = output.length > 0
                    ? output[output.length - 1]
                    : initialPrevChar;
                const nextCharacter = firstSerializedCharacter(nextNode);
                if ((firstCharacter === '*' || firstCharacter === '_')
                    && previousCharacter === firstCharacter) {
                    forceCanonical = true;
                }
                if ((lastCharacter === '*' || lastCharacter === '_')
                    && nextCharacter === lastCharacter) {
                    forceCanonical = true;
                }
            }
            const result = serializeInlineNodeInternal(
                node,
                prevChar,
                target,
                forceCanonical,
                dangerChars,
            );
            piece = result.text;
            pieceTargetEnd = result.targetEnd;
        }
        if (pieceTargetEnd !== null && targetEnd === null) {
            targetEnd = output.length + pieceTargetEnd;
        }
        output += piece;
        if (piece.length > 0) {
            prevChar = piece[piece.length - 1];
        }
        previousNode = node;
        previousPiece = piece;
    }
    return {text: output, targetEnd};
}

export function defaultMarkerForNode(node) {
    if (node.marker !== undefined) {
        return node.marker;
    }
    return INLINE_FORMAT_MARKERS[INLINE_TYPE_COMMANDS[node.type]] ?? '';
}

export function serializeInlineWithTargetEnd(nodes, targetNode) {
    return serializeInlineSequence(nodes, undefined, targetNode);
}

export function serializeInline(nodes) {
    return serializeInlineSequence(nodes).text;
}

function isStandaloneInlineCodeSpanLine(line) {
    const opening = /^( *)(`{3,}) /.exec(line);
    if (opening === null) {
        return false;
    }
    const fence = opening[2];
    return line.length > opening[1].length + fence.length * 2 + 1
        && line.endsWith(` ${fence}`);
}

function inlineCodeLineInfo(line) {
    const leading = /^( *)/.exec(line);
    const leadingText = leading === null ? '' : leading[1];
    const content = line.slice(leadingText.length);
    const parsed = parseInline(content);
    const first = parsed[0];
    if (first?.type !== 'code' || !content.startsWith(first.source)) {
        return null;
    }
    return {
        leading: leadingText,
        first,
        rest: content.slice(first.source.length),
    };
}

function lineWouldParseAsFence(line) {
    return parseFenceAt([{
        text: line,
        start: 0,
        contentEnd: line.length,
        end: line.length,
    }], 0) !== null;
}

function paddedInlineCodeSource(node) {
    const source = node.source;
    const markerLength = node.markerLength;
    if (typeof source !== 'string' || !Number.isInteger(markerLength) || markerLength < 3) {
        return null;
    }
    const fence = '`'.repeat(markerLength);
    if (source.length < markerLength * 2
        || !source.startsWith(fence) || !source.endsWith(fence)) {
        return null;
    }
    const inner = source.slice(markerLength, source.length - markerLength);
    return `${fence} ${inner} ${fence}`;
}

function escapeLineStart(line) {
    if (isStandaloneInlineCodeSpanLine(line)) {
        return line;
    }
    const inlineCode = inlineCodeLineInfo(line);
    if (inlineCode !== null) {
        if (lineWouldParseAsFence(line)) {
            const padded = paddedInlineCodeSource(inlineCode.first);
            if (padded !== null) {
                return `${inlineCode.leading}${padded}${inlineCode.rest}`;
            }
        }
        return line;
    }
    const fence = /^( *)(`{3,})/.exec(line);
    if (fence !== null) {
        const escapedTicks = fence[2].split('').map((character) => `\\${character}`).join('');
        return `${fence[1]}${escapedTicks}${line.slice(fence[0].length)}`;
    }
    const ordered = /^( *)(\d+)\.( +)/.exec(line);
    if (ordered !== null) {
        return `${ordered[1]}${ordered[2]}\\.${ordered[3]}${line.slice(ordered[0].length)}`;
    }
    const bullet = /^( *)([-+*])( +)/.exec(line);
    if (bullet !== null) {
        return `${bullet[1]}\\${line.slice(bullet[1].length)}`;
    }
    const rule = /^( *)(---)([ \t]*)$/.exec(line);
    if (rule !== null) {
        return `${rule[1]}\\${line.slice(rule[1].length)}`;
    }
    const block = /^( *)(#{1,3} +|-# +|>)/.exec(line);
    if (block !== null) {
        return `${block[1]}\\${line.slice(block[1].length)}`;
    }
    return line;
}

/* ------------------------------------------------------------------ */
/* Inline node inspection helpers                                      */
/* ------------------------------------------------------------------ */

function sourceLengthInline(node) {
    if (isCleanInline(node)) {
        return node.source.length;
    }
    return serializeInlineNodeInternal(node).text.length;
}

/**
 * Maps a source offset within a leaf's serialized inline markdown to the
 * visible text offset in its parsed inline tree.
 */
export function sourceOffsetToVisibleOffset(nodes, sourceOffset) {
    let sourceCursor = 0;
    let visibleCursor = 0;

    const walkWithSourcePrefix = (children, sourceAdvance, fallbackVisible) => {
        const savedCursor = sourceCursor;
        const savedVisible = visibleCursor;
        sourceCursor += sourceAdvance;
        const inner = walk(children);
        sourceCursor = savedCursor;
        visibleCursor = savedVisible;
        return inner ?? fallbackVisible;
    };

    const walk = (list) => {
        for (const node of list) {
            const nodeSourceLength = sourceLengthInline(node);
            const nodeVisibleLength = inlineNodeVisibleLength(node);
            if (sourceOffset <= sourceCursor + nodeSourceLength) {
                const localSource = Math.max(0, sourceOffset - sourceCursor);
                if (node.type === 'text') {
                    const sourceText = isCleanInline(node) ? node.source : escapeInlineText(node.text);
                    if (localSource <= 0) {
                        return visibleCursor;
                    }
                    if (localSource >= sourceText.length) {
                        return visibleCursor + node.text.length;
                    }
                    return sourceText === node.text
                        ? visibleCursor + localSource
                        : visibleCursor;
                }
                if (node.type === 'code') {
                    if (node.markerLength !== undefined && isCleanInline(node)) {
                        const markerLength = node.markerLength;
                        if (localSource <= markerLength) {
                            return visibleCursor;
                        }
                        if (localSource >= nodeSourceLength - markerLength) {
                            return visibleCursor + node.text.length;
                        }
                        return visibleCursor + (localSource - markerLength);
                    }
                    return visibleCursor + Math.min(node.text.length, localSource);
                }
                if (node.type === 'break') {
                    return visibleCursor + (localSource > 0 ? 1 : 0);
                }
                if (node.type === 'link') {
                    if (isCleanInline(node)) {
                        const labelEnd = node.source.lastIndexOf('](');
                        const openLength = 1;
                        if (localSource <= openLength) {
                            return visibleCursor;
                        }
                        if (labelEnd === -1 || localSource >= labelEnd) {
                            return visibleCursor + nodeVisibleLength;
                        }
                        return walkWithSourcePrefix(
                            node.children ?? [],
                            openLength,
                            visibleCursor + nodeVisibleLength,
                        );
                    }
                    const inner = walk(node.children ?? []);
                    if (inner !== null) {
                        return inner;
                    }
                    return localSource > 0 ? visibleCursor + nodeVisibleLength : visibleCursor;
                }
                if (Array.isArray(node.children)) {
                    if (isCleanInline(node)) {
                        const marker = node.marker ?? defaultMarkerForNode({type: node.type});
                        const openLength = marker.length;
                        if (localSource <= openLength) {
                            return visibleCursor;
                        }
                        if (localSource >= nodeSourceLength - openLength) {
                            return visibleCursor + nodeVisibleLength;
                        }
                        return walkWithSourcePrefix(
                            node.children,
                            openLength,
                            visibleCursor + nodeVisibleLength,
                        );
                    }
                    const inner = walk(node.children);
                    if (inner !== null) {
                        return inner;
                    }
                    return visibleCursor + nodeVisibleLength;
                }
                return visibleCursor + nodeVisibleLength;
            }
            sourceCursor += nodeSourceLength;
            visibleCursor += nodeVisibleLength;
        }
        return null;
    };

    const result = walk(nodes);
    return result === null ? inlineVisibleLength(nodes) : result;
}

/**
 * Splits inline nodes at a visible offset. Clean text and wrapper source
 * lexemes are preserved where possible.
 */
export function splitInlineAt(nodes, offset) {
    const before = [];
    const after = [];
    let remaining = Math.max(0, offset);

    const splitNode = (node) => {
        if (remaining <= 0) {
            after.push(node);
            return;
        }
        const nodeLength = inlineNodeVisibleLength(node);
        if (remaining >= nodeLength) {
            remaining -= nodeLength;
            before.push(node);
            return;
        }
        if (node.type === 'text') {
            const local = remaining;
            before.push(makeTextNode(node.text.slice(0, local)));
            after.push(makeTextNode(node.text.slice(local)));
            remaining = 0;
            return;
        }
        if (node.type === 'break') {
            before.push(node);
            remaining -= 1;
            return;
        }
        if (node.type === 'code') {
            before.push({type: 'code', text: node.text.slice(0, remaining)});
            after.push({type: 'code', text: node.text.slice(remaining)});
            remaining = 0;
            return;
        }
        if (Array.isArray(node.children)) {
            const inner = splitInlineAt(node.children, remaining);
            remaining = 0;
            if (inner.before.length > 0) {
                before.push(rebuildInlineNode(node, inner.before));
            }
            if (inner.after.length > 0) {
                after.push(rebuildInlineNode(node, inner.after));
            }
            return;
        }
        before.push(node);
        remaining -= nodeLength;
    };

    for (const node of nodes ?? []) {
        splitNode(node);
    }

    return {before, after};
}

export function rebuildInlineNode(node, children, forceMarker = false) {
    if (node.type === 'link') {
        return {type: 'link', url: node.url, children};
    }
    const copy = {type: node.type, children};
    if (forceMarker) {
        copy.marker = defaultMarkerForNode(node);
    } else if (node.marker !== undefined) {
        copy.marker = node.marker;
    }
    return copy;
}

function sliceInline(nodes, start, end) {
    const first = splitInlineAt(nodes, start);
    const selectedLength = Math.max(0, end - start);
    const second = splitInlineAt(first.after, selectedLength);
    return {before: first.before, selected: second.before, after: second.after};
}

export {sliceInline};

/* ------------------------------------------------------------------ */
/* Block parsing                                                       */
/* ------------------------------------------------------------------ */

function splitSourceLines(source) {
    const lines = [];
    let index = 0;
    while (index < source.length) {
        const start = index;
        while (index < source.length && source[index] !== '\n' && source[index] !== '\r') {
            index++;
        }
        const contentEnd = index;
        if (source[index] === '\r' && source[index + 1] === '\n') {
            index += 2;
        } else if (source[index] === '\r' || source[index] === '\n') {
            index += 1;
        }
        lines.push({
            text: source.slice(start, contentEnd),
            start,
            contentEnd,
            end: index,
            lineEnding: source.slice(contentEnd, index),
        });
    }
    return lines;
}

function trailingBackslashCount(line) {
    let count = 0;
    for (let index = line.length - 1; index >= 0 && line[index] === '\\'; index--) {
        count++;
    }
    return count;
}

function lineEndsWithHardBreak(line) {
    return trailingBackslashCount(line) % 2 === 1;
}

function parseInlineLines(lines) {
    const nodes = [];
    for (let index = 0; index < lines.length; index++) {
        const line = lines[index];
        const isLast = index === lines.length - 1;
        if (!isLast && lineEndsWithHardBreak(line)) {
            nodes.push(...parseInline(line.slice(0, -1)));
            nodes.push({type: 'break', kind: 'hard', source: '\\\n'});
        } else {
            nodes.push(...parseInline(line));
            if (!isLast) {
                nodes.push({type: 'break', kind: 'soft', source: '\n'});
            }
        }
    }
    return nodes;
}

export function parseInlineSource(source) {
    return parseInlineLines(String(source ?? '').split('\n'));
}

function parseFenceAt(lines, start) {
    const opening = FENCE_PATTERN.exec(lines[start].text);
    if (opening === null) {
        return null;
    }
    const leading = opening[1];
    const fence = opening[2];
    const rest = opening[3];
    const fenceLength = fence.length;

    let searchPosition = 0;
    while (searchPosition < rest.length) {
        const close = rest.indexOf('`', searchPosition);
        if (close === -1) {
            break;
        }
        let run = 1;
        while (rest[close + run] === '`') {
            run++;
        }
        if (run >= fenceLength && rest.slice(close + run).trim() === '') {
            if (rest.startsWith(' ')) {
                return null;
            }
            const content = rest.slice(0, close);
            return {
                block: {
                    type: 'codeBlock',
                    leading,
                    fence,
                    fenceLength,
                    singleLine: true,
                    language: '',
                    content,
                    rawOpening: lines[start].text,
                    rawClosing: '',
                },
                endLine: start,
            };
        }
        searchPosition = close + run;
    }
    if (rest.includes('`')) {
        return null;
    }

    const language = rest.trim();
    for (let index = start + 1; index < lines.length; index++) {
        const closing = CLOSING_FENCE_PATTERN.exec(lines[index].text);
        if (closing !== null && closing[1].length >= fenceLength) {
            const contentLines = lines.slice(start + 1, index).map((line) => line.text);
            return {
                block: {
                    type: 'codeBlock',
                    leading,
                    fence,
                    fenceLength,
                    singleLine: false,
                    language,
                    content: contentLines.join('\n'),
                    contentLineCount: contentLines.length,
                    rawOpening: lines[start].text,
                    rawClosing: lines[index].text,
                },
                endLine: index,
            };
        }
    }
    return null;
}

function parseQuoteAt(lines, start, depth) {
    if (depth >= MAX_BLOCKQUOTE_DEPTH) {
        return null;
    }
    const firstLine = lines[start].text;
    if (!QUOTE_PATTERN.test(firstLine)) {
        return null;
    }
    const multiline = MULTILINE_QUOTE_PATTERN.exec(firstLine);
    if (multiline !== null) {
        let quotedContent = multiline[2];
        for (let index = start + 1; index < lines.length; index++) {
            quotedContent += (lines[index - 1].lineEnding || '\n')
                + lines[index].text;
        }
        return {
            block: {
                type: 'blockquote',
                kind: 'multiline',
                leading: multiline[1],
                markerPrefix: '>>> ',
                contentDoc: parseDocumentInternal(quotedContent, depth + 1),
            },
            endLine: lines.length - 1,
        };
    }

    const quoteLines = [];
    let index = start;
    while (index < lines.length && QUOTE_PATTERN.test(lines[index].text)) {
        quoteLines.push(lines[index]);
        index++;
    }
    let quotedContent = '';
    for (let lineIndex = 0; lineIndex < quoteLines.length; lineIndex++) {
        const line = quoteLines[lineIndex];
        quotedContent += line.text.replace(/^ {0,3}> ?/, '');
        if (lineIndex < quoteLines.length - 1) {
            quotedContent += line.lineEnding || '\n';
        }
    }
    return {
        block: {
            type: 'blockquote',
            kind: 'single',
            leading: '',
            markerPrefix: '> ',
            contentDoc: parseDocumentInternal(quotedContent, depth + 1),
        },
        endLine: index - 1,
    };
}

function parseListAt(lines, start) {
    const rootLists = [];
    const stack = [];
    const flat = [];
    let index = start;

    while (index < lines.length) {
        const match = LIST_ITEM_PATTERN.exec(lines[index].text);
        if (match === null) {
            break;
        }
        const indent = match[1];
        const marker = match[2];
        const markerSpacing = match[3];
        const ordered = marker.endsWith('.');
        const contentLines = [match[4]];
        const startLine = index;
        index++;
        while (index < lines.length) {
            const next = lines[index].text;
            if (LIST_ITEM_PATTERN.test(next)) {
                break;
            }
            const nextIndentMatch = /^ */.exec(next);
            const nextIndent = nextIndentMatch === null ? 0 : nextIndentMatch[0].length;
            if (next.trim() === '') {
                if (nextIndent > indent.length) {
                    contentLines.push('');
                    index++;
                    continue;
                }
                break;
            }
            if (nextIndent <= indent.length) {
                break;
            }
            contentLines.push(next.slice(Math.min(nextIndent, indent.length + 2)));
            index++;
        }
        flat.push({
            indent,
            marker,
            markerSpacing,
            ordered,
            contentLines,
            startLine,
            endLine: index - 1,
        });
    }

    for (const itemData of flat) {
        const indentLength = itemData.indent.length;
        while (stack.length > 0 && indentLength < stack[stack.length - 1].indentLength) {
            stack.pop();
        }
        let frame = stack.length > 0 ? stack[stack.length - 1] : null;
        const addFrame = (parent) => {
            const listBlock = {type: 'list', ordered: itemData.ordered, items: []};
            if (parent !== null && parent.lastItem !== null) {
                parent.lastItem.children.push(listBlock);
            } else {
                rootLists.push(listBlock);
            }
            return {
                indentLength,
                ordered: itemData.ordered,
                list: listBlock,
                lastItem: null,
            };
        };
        let list;
        if (frame === null || indentLength > frame.indentLength) {
            frame = addFrame(frame);
            stack.push(frame);
            list = frame.list;
        } else if (frame.ordered !== itemData.ordered) {
            frame = addFrame(stack.length > 1 ? stack[stack.length - 2] : null);
            stack[stack.length - 1] = frame;
            list = frame.list;
        } else {
            list = frame.list;
        }
        const item = {
            type: 'listItem',
            indent: itemData.indent,
            marker: itemData.marker,
            markerSpacing: itemData.markerSpacing,
            ordered: itemData.ordered,
            inline: parseInlineLines(itemData.contentLines),
            children: [],
            startLine: itemData.startLine,
            endLine: itemData.endLine,
        };
        list.items.push(item);
        frame.lastItem = item;
    }

    const listBlocks = rootLists.map((list) => {
        let firstLine = Infinity;
        let lastLine = -1;
        const visit = (current) => {
            for (const item of current.items) {
                firstLine = Math.min(firstLine, item.startLine);
                lastLine = Math.max(lastLine, item.endLine);
                for (const child of item.children) {
                    visit(child);
                }
            }
        };
        visit(list);
        return {
            block: list,
            startLine: firstLine,
            endLine: lastLine,
        };
    });
    return {blocks: listBlocks, nextLine: index};
}

function isBlockStart(lines, index, depth) {
    const line = lines[index].text;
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
    return parseFenceAt(lines, index) !== null;
}

function singleParsedBlock(block, startLine, endLine = startLine) {
    return {
        blocks: [{block, startLine, endLine}],
        nextLine: endLine + 1,
    };
}

function parseBlockAt(lines, start, depth) {
    const line = lines[start].text;

    const fence = parseFenceAt(lines, start);
    if (fence !== null) {
        return singleParsedBlock(fence.block, start, fence.endLine);
    }
    const quote = parseQuoteAt(lines, start, depth);
    if (quote !== null) {
        return singleParsedBlock(quote.block, start, quote.endLine);
    }
    const heading = HEADING_PATTERN.exec(line);
    if (heading !== null) {
        return singleParsedBlock({
            type: 'heading', level: heading[2].length, leading: heading[1],
            marker: heading[2], spacing: heading[3], inline: parseInline(heading[4]),
        }, start);
    }
    const subtext = SUBTEXT_PATTERN.exec(line);
    if (subtext !== null) {
        return singleParsedBlock({
            type: 'subtext', leading: subtext[1], marker: subtext[2],
            spacing: subtext[3], inline: parseInline(subtext[4]),
        }, start);
    }
    const hr = HR_PATTERN.exec(line);
    if (hr !== null) {
        return singleParsedBlock({type: 'hr', leading: hr[1], trailing: hr[2]}, start);
    }

    if (LIST_ITEM_PATTERN.test(line)) {
        const parsed = parseListAt(lines, start);
        return {blocks: parsed.blocks, nextLine: parsed.nextLine};
    }

    let index = start;
    const paragraphLines = [];
    let previousHardBreak = false;
    while (index < lines.length) {
        const current = lines[index].text;
        if (current.trim() === '') {
            break;
        }
        if (paragraphLines.length > 0 && !previousHardBreak && isBlockStart(lines, index, depth)) {
            break;
        }
        paragraphLines.push(current);
        previousHardBreak = lineEndsWithHardBreak(current);
        index++;
    }
    return {
        blocks: [{
            block: {
                type: 'paragraph',
                inline: parseInlineLines(paragraphLines),
            },
            startLine: start,
            endLine: index - 1,
        }],
        nextLine: index,
    };
}

function inlineNodesClean(nodes) {
    return (nodes ?? []).every(isCleanInline);
}

function listItemsClean(list) {
    for (const item of list.items ?? []) {
        if (!inlineNodesClean(item.inline)) {
            return false;
        }
        for (const child of item.children ?? []) {
            if (!listItemsClean(child)) {
                return false;
            }
        }
    }
    return true;
}

export function isCleanBlock(block) {
    if (block === null || typeof block !== 'object' || typeof block.source !== 'string') {
        return false;
    }
    if (isInlineBlock(block)) {
        return inlineNodesClean(block.inline);
    }
    if (block.type === 'list') {
        return listItemsClean(block);
    }
    if (block.type === 'blockquote') {
        return isCleanDocument(block.contentDoc);
    }
    return true;
}

export function isCleanDocument(doc) {
    return doc !== null && typeof doc === 'object'
        && (doc.blocks ?? []).every(isCleanBlock);
}

/* ------------------------------------------------------------------ */
/* Document assembly and gap preservation                              */
/* ------------------------------------------------------------------ */

function countNewlines(raw) {
    return (raw.match(/\r\n|\r|\n/g) ?? []).length;
}

function splitByNewlineCounts(raw, counts) {
    const chunks = [];
    let cursor = 0;
    const consumeNewline = () => {
        if (raw[cursor] === '\r') {
            cursor++;
            if (raw[cursor] === '\n') {
                cursor++;
            }
            return true;
        }
        if (raw[cursor] === '\n') {
            cursor++;
            return true;
        }
        return false;
    };
    for (const wanted of counts) {
        const start = cursor;
        let seen = 0;
        while (cursor < raw.length && seen < wanted) {
            if (consumeNewline()) {
                seen++;
            } else {
                cursor++;
            }
        }
        chunks.push(raw.slice(start, cursor));
    }
    return {chunks, remainder: raw.slice(cursor)};
}

function newEmptyParagraphBlock() {
    return {
        type: 'paragraph',
        inline: [],
    };
}

function newParsedEmptyParagraphBlock() {
    return {
        type: 'paragraph',
        inline: [],
        source: '',
    };
}

function setBlockGap(block, gap) {
    if (gap !== '') {
        block.gapBefore = gap;
    }
    return block;
}

function splitGapChunks(raw, pairCount, trailingSingle, singleFirst = false) {
    const counts = [];
    if (singleFirst && trailingSingle) {
        counts.push(1);
    }
    for (let index = 0; index < pairCount; index++) {
        counts.push(2);
    }
    if (!singleFirst && trailingSingle) {
        counts.push(1);
    }
    return splitByNewlineCounts(raw, counts);
}

function appendGapEmptyBlocks(target, count, chunks, chunkOffset = 0, skipFirstGap = false) {
    for (let index = 0; index < count; index++) {
        const block = newParsedEmptyParagraphBlock();
        if (!skipFirstGap || index > 0) {
            const gapIndex = chunkOffset + index - (skipFirstGap ? 1 : 0);
            setBlockGap(block, chunks[gapIndex]);
        }
        target.push(block);
    }
}

function splitInterBlockGap(rawGap, newlineCount) {
    const chunkCount = Math.max(1, Math.floor(newlineCount / 2));
    const counts = Array.from({length: chunkCount - 1}, () => 2);
    counts.push(Math.max(0, newlineCount - 2 * (chunkCount - 1)));
    return splitByNewlineCounts(rawGap, counts);
}

function parseDocumentInternal(source, depth = 0) {
    const text = String(source ?? '');
    const lines = splitSourceLines(text);
    const contentBlocks = [];
    let index = 0;

    while (index < lines.length) {
        if (lines[index].text.trim() === '') {
            index++;
            continue;
        }
        const parsed = parseBlockAt(lines, index, depth);
        for (const entry of parsed.blocks) {
            const startLine = lines[entry.startLine];
            const endLine = lines[entry.endLine];
            const block = entry.block;
            block.source = text.slice(startLine.start, endLine.contentEnd);
            block._startPos = startLine.start;
            block._endPos = endLine.contentEnd;
            contentBlocks.push(block);
        }
        index = parsed.nextLine;
    }

    const doc = {
        type: 'document',
        blocks: [],
        prefix: '',
        suffix: '',
    };

    if (contentBlocks.length === 0) {
        const raw = text;
        const newlineCount = countNewlines(raw);
        if (newlineCount === 0) {
            doc.blocks.push(newParsedEmptyParagraphBlock());
            doc.suffix = raw;
            return doc;
        }
        const blockCount = Math.floor(newlineCount / 2) + 1;
        const trailingSingle = newlineCount % 2 === 1;
        const split = splitGapChunks(raw, blockCount - 1, trailingSingle);
        appendGapEmptyBlocks(doc.blocks, blockCount, split.chunks, 0, true);
        doc.suffix = (trailingSingle ? split.chunks[split.chunks.length - 1] : '')
            + split.remainder;
        return doc;
    }

    const finalBlocks = [];
    const leadingRaw = text.slice(0, contentBlocks[0]._startPos);
    const leadingNewlines = countNewlines(leadingRaw);
    if (leadingNewlines === 0) {
        doc.prefix = leadingRaw;
    } else {
        const pairCount = Math.floor(leadingNewlines / 2);
        const leadingSingle = leadingNewlines % 2 === 1;
        const split = splitGapChunks(leadingRaw, pairCount, leadingSingle, true);
        let chunkIndex = 0;
        if (leadingSingle) {
            doc.prefix = split.chunks[chunkIndex++];
        }
        appendGapEmptyBlocks(finalBlocks, pairCount, split.chunks, chunkIndex, true);
        if (pairCount > 0) {
            chunkIndex += pairCount - 1;
        }
        contentBlocks[0]._gapBefore = pairCount > 0 ? split.chunks[chunkIndex++] : '';
    }

    for (let blockIndex = 0; blockIndex < contentBlocks.length; blockIndex++) {
        const block = contentBlocks[blockIndex];
        if (finalBlocks.length === 0 || blockIndex === 0) {
            setBlockGap(block, block._gapBefore ?? '');
        } else {
            const previous = contentBlocks[blockIndex - 1];
            const rawGap = text.slice(previous._endPos, block._startPos);
            const newlineCount = countNewlines(rawGap);
            const chunkCount = Math.max(1, Math.floor(newlineCount / 2));
            const {chunks} = splitInterBlockGap(rawGap, newlineCount);
            appendGapEmptyBlocks(finalBlocks, chunkCount - 1, chunks);
            setBlockGap(block, chunks[chunkCount - 1]);
        }
        finalBlocks.push(block);
    }

    const lastContent = contentBlocks[contentBlocks.length - 1];
    const trailingRaw = text.slice(lastContent._endPos);
    const trailingNewlines = countNewlines(trailingRaw);
    const trailingEmptyCount = Math.floor(trailingNewlines / 2);
    const trailingSingle = trailingNewlines % 2 === 1;
    const trailingSplit = splitGapChunks(trailingRaw, trailingEmptyCount, trailingSingle);
    appendGapEmptyBlocks(finalBlocks, trailingEmptyCount, trailingSplit.chunks);
    doc.suffix = (trailingSingle
        ? trailingSplit.chunks[trailingSplit.chunks.length - 1]
        : '') + trailingSplit.remainder;
    doc.blocks = finalBlocks;

    for (const block of contentBlocks) {
        delete block._startPos;
        delete block._endPos;
        delete block._gapBefore;
    }
    return doc;
}

export function parseDocument(source) {
    return parseDocumentInternal(source, 0);
}

export const parseMarkdown = parseDocument;

export function emptyDocument() {
    return {
        type: 'document',
        blocks: [newEmptyParagraphBlock()],
        prefix: '',
        suffix: '',
    };
}

export function createEmptyParagraph() {
    return newEmptyParagraphBlock();
}

export function cloneDocument(value) {
    if (Array.isArray(value)) {
        return value.map(cloneDocument);
    }
    if (value === null || typeof value !== 'object') {
        return value;
    }
    const copy = {};
    for (const [key, child] of Object.entries(value)) {
        copy[key] = cloneDocument(child);
    }
    return copy;
}

/* ------------------------------------------------------------------ */
/* Serialization                                                       */
/* ------------------------------------------------------------------ */

function serializeListBlock(list, fallbackIndent = '') {
    return (list.items ?? []).map((item, itemIndex) => (
        serializeListItem(item, fallbackIndent, list.ordered, itemIndex)
    )).join('\n');
}

function serializeListItem(item, fallbackIndent, orderedHint, itemIndex) {
    const indent = item.indent ?? fallbackIndent;
    const ordered = item.ordered ?? orderedHint ?? false;
    const marker = item.marker ?? (ordered ? `${itemIndex + 1}.` : '-');
    const spacing = item.markerSpacing ?? ' ';
    const inline = serializeInline(item.inline ?? []);
    const inlineLines = inline.split('\n');
    const continuationIndent = `${indent}  `;
    return [
        `${indent}${marker}${spacing}${inlineLines[0]}`,
        ...inlineLines.slice(1).map((line) => `\n${continuationIndent}${escapeLineStart(line)}`),
        ...(item.children ?? []).map((child) => {
            const childText = serializeListBlock(child, continuationIndent);
            return childText === '' ? '' : `\n${childText}`;
        }),
    ].join('');
}

function serializeBlock(block, options = {}) {
    if (isCleanBlock(block)) {
        return block.source;
    }
    switch (block.type) {
        case 'paragraph': {
            let raw = serializeInline(block.inline ?? []);
            if (trailingBackslashCount(raw) % 2 === 1) {
                raw += '\\';
            }
            return raw.split('\n').map(escapeLineStart).join('\n');
        }
        case 'heading':
            return `${block.leading ?? ''}${block.marker ?? '#'}${block.spacing ?? ' '}`
                + serializeInline(block.inline ?? []);
        case 'subtext':
            return `${block.leading ?? ''}-#${block.spacing ?? ' '}`
                + serializeInline(block.inline ?? []);
        case 'hr':
            return `${block.leading ?? ''}---${block.trailing ?? ''}`;
        case 'codeBlock':
            return serializeCodeBlock(block);
        case 'blockquote':
            return serializeBlockquote(block, options);
        case 'list':
            return serializeListBlock(block);
        default:
            return '';
    }
}

function serializeCodeBlock(block) {
    const content = String(block.content ?? '');
    const originalFenceLength = block.fenceLength ?? block.fence?.length ?? 3;
    const fenceLength = Math.max(originalFenceLength, backtickFenceLength(content));
    const fence = '`'.repeat(fenceLength);
    const leading = block.leading ?? '';
    if (block.singleLine && content !== '' && !content.includes('\n')
        && (block.language ?? '') === ''
        && !content.startsWith('`') && !content.endsWith('`')
        && !content.startsWith(' ')) {
        return `${leading}${fence}${content}${fence}`;
    }
    const language = block.language ?? '';
    const opening = `${leading}${fence}${language}`;
    const closing = `${leading}${fence}`;
    const lines = [opening];
    if (content !== '') {
        lines.push(...content.split('\n'));
    } else if ((block.contentLineCount ?? 0) > 0) {
        lines.push('');
    }
    lines.push(closing);
    return lines.join('\n');
}
function serializeBlockquote(block, options = {}) {
    const inner = serializeDocument(block.contentDoc);
    if (block.kind === 'multiline') {
        const needsTrailingNewline = inner.endsWith('\n')
            && options.documentSuffixEndsWithNewline !== true;
        const quotedInner = needsTrailingNewline ? `${inner}\n` : inner;
        return `${block.leading ?? ''}>>> ${quotedInner}`;
    }
    const segments = inner.split(/(\r\n|\r|\n)/);
    let quoted = '';
    for (let index = 0; index < segments.length; index += 2) {
        const line = segments[index];
        const lineEnding = segments[index + 1] ?? '';
        quoted += `${line === '' ? '>' : `> ${line}`}${lineEnding}`;
    }
    return `${block.leading ?? ''}${quoted}`;
}

function isDirtyEmptyParagraphBlock(block) {
    return block !== null && typeof block === 'object'
        && block.type === 'paragraph'
        && inlineVisibleLength(block.inline ?? []) === 0
        && !isCleanBlock(block);
}

function rootListIndentLength(list) {
    const indent = list.items?.[0]?.indent;
    return typeof indent === 'string' ? indent.length : 0;
}

function blockLeadingSpaceCount(block) {
    switch (block.type) {
        case 'paragraph': {
            const match = /^( *)/.exec(serializeInline(block.inline ?? []));
            return match === null ? 0 : match[1].length;
        }
        case 'heading':
        case 'subtext':
        case 'blockquote':
        case 'codeBlock':
        case 'hr':
            return /^( *)/.exec(block.leading ?? '')[1].length;
        default:
            return 0;
    }
}

function trailingListIndentLength(list) {
    let items = list.items ?? [];
    let item = items[items.length - 1];
    let indentLength = typeof item?.indent === 'string' ? item.indent.length : 0;
    while (item !== undefined) {
        const childLists = item.children ?? [];
        const lastChildList = childLists[childLists.length - 1];
        const childItems = lastChildList?.items ?? [];
        const lastChildItem = childItems[childItems.length - 1];
        if (lastChildItem === undefined) {
            break;
        }
        item = lastChildItem;
        indentLength = typeof item.indent === 'string' ? item.indent.length : indentLength;
    }
    return indentLength;
}

function singleNewlineSeparatesBlocks(previous, block) {
    if (previous.type === 'paragraph' && block.type === 'paragraph') {
        return false;
    }
    if (previous.type === 'blockquote' && block.type === 'blockquote') {
        return false;
    }
    if (previous.type === 'list' && block.type === 'list') {
        const previousIndent = rootListIndentLength(previous);
        const nextIndent = rootListIndentLength(block);
        if (nextIndent < previousIndent) {
            return true;
        }
        return nextIndent === previousIndent
            && Boolean(previous.ordered) !== Boolean(block.ordered);
    }
    if (previous.type === 'list') {
        return blockLeadingSpaceCount(block) <= trailingListIndentLength(previous);
    }
    return true;
}

export function stripGapHorizontalWhitespace(gap) {
    const tokens = String(gap ?? '').match(/\r\n|\r|\n/g) ?? [];
    const emitted = [];
    for (const token of tokens) {
        if (token === '\n') {
            for (let index = emitted.length - 1; index >= 0; index--) {
                if (emitted[index] !== '\r') {
                    break;
                }
                emitted[index] = '\n';
            }
        }
        emitted.push(token);
    }
    return emitted.join('');
}

function serializedBlockGap(previous, block) {
    if (isDirtyEmptyParagraphBlock(previous) || isDirtyEmptyParagraphBlock(block)) {
        return '\n\n';
    }
    let gap = typeof block.gapBefore === 'string' ? block.gapBefore : '\n\n';
    if (!isCleanBlock(previous) || !isCleanBlock(block)) {
        gap = stripGapHorizontalWhitespace(gap);
    }
    const newlineCount = countNewlines(gap);
    if (newlineCount >= 2) {
        return gap;
    }
    if (newlineCount === 1 && singleNewlineSeparatesBlocks(previous, block)) {
        return gap;
    }
    return '\n\n';
}

function fenceOpenerLengths(source) {
    const lengths = [];
    for (const line of String(source ?? '').split('\n')) {
        const match = /^( {0,3})(`{3,})(.*)$/.exec(line);
        if (match === null || match[3].includes('`')) {
            continue;
        }
        lengths.push(match[2].length);
    }
    return lengths;
}

function laterBlocksHaveClosingFence(renderedBlocks, startIndex, minLength) {
    for (let index = startIndex; index < renderedBlocks.length; index++) {
        for (const line of String(renderedBlocks[index] ?? '').split('\n')) {
            const closing = /^ {0,3}(`{3,})[ \t]*$/.exec(line);
            if (closing !== null && closing[1].length >= minLength) {
                return true;
            }
        }
    }
    return false;
}

function appendSerializedWithNewlineBoundary(output, part) {
    if (!output.endsWith('\r') || !part.startsWith('\n')) {
        return output + part;
    }
    let trailingStart = output.length;
    while (trailingStart > 0 && output[trailingStart - 1] === '\r') {
        trailingStart--;
    }
    return output.slice(0, trailingStart)
        + '\n'.repeat(output.length - trailingStart)
        + part;
}

export function serializeDocument(doc) {
    if (doc === null || typeof doc !== 'object') {
        return '';
    }
    const blocks = doc.blocks ?? [];
    const suffix = typeof doc.suffix === 'string' ? doc.suffix : '';
    const suffixEndsWithNewline = /[\r\n]$/.test(suffix);
    const renderedBlocks = new Array(blocks.length);
    for (let index = blocks.length - 1; index >= 0; index--) {
        const block = blocks[index];
        let targetBlock = block;
        if (isCleanBlock(block) && block.type === 'paragraph') {
            const openers = fenceOpenerLengths(block.source);
            if (openers.some((length) => laterBlocksHaveClosingFence(
                renderedBlocks,
                index + 1,
                length,
            ))) {
                targetBlock = {...block};
                delete targetBlock.source;
            }
        }
        renderedBlocks[index] = serializeBlock(targetBlock, {
            documentSuffixEndsWithNewline: index === blocks.length - 1 && suffixEndsWithNewline,
        });
    }
    let output = doc.prefix ?? '';
    for (let index = 0; index < blocks.length; index++) {
        if (index > 0) {
            output = appendSerializedWithNewlineBoundary(
                output,
                serializedBlockGap(blocks[index - 1], blocks[index]),
            );
        }
        output += renderedBlocks[index];
    }
    return appendSerializedWithNewlineBoundary(output, suffix);
}

export function serialize(model) {
    if (model !== null && typeof model === 'object' && model.type === 'document') {
        return serializeDocument(model);
    }
    return '';
}

/* ------------------------------------------------------------------ */
/* Safe DOM rendering                                                  */
/* ------------------------------------------------------------------ */

function appendPlaceholder(parent) {
    const br = makeElement('br');
    br.setAttribute(PLACEHOLDER_ATTRIBUTE, '');
    parent.append(br);
}

function renderInlineNodes(parent, nodes) {
    for (const node of nodes ?? []) {
        if (node.type === 'text') {
            parent.append(document.createTextNode(node.text));
        } else if (node.type === 'break') {
            const br = makeElement('br');
            br.setAttribute('data-wysiwyg-break', node.kind ?? 'soft');
            parent.append(br);
        } else if (node.type === 'code') {
            const code = makeElement(
                'code',
                node.markerLength >= 3 ? 'wysiwyg-code-block' : 'wysiwyg-inline-code',
            );
            code.textContent = node.text;
            parent.append(code);
        } else if (node.type === 'link') {
            if (isSafeLinkUrl(node.url)) {
                const anchor = makeElement('a', 'wysiwyg-link');
                anchor.setAttribute('href', node.url);
                anchor.setAttribute('target', '_blank');
                anchor.setAttribute('rel', 'noopener noreferrer');
                renderInlineNodes(anchor, node.children ?? []);
                parent.append(anchor);
            } else {
                renderInlineNodes(parent, node.children ?? []);
            }
        } else if (WRAPPER_ELEMENTS[node.type] !== undefined) {
            const spec = WRAPPER_ELEMENTS[node.type];
            const element = makeElement(spec.tag, spec.className ?? '');
            if (spec.tabindex !== undefined) {
                element.setAttribute('tabindex', spec.tabindex);
            }
            renderInlineNodes(element, node.children ?? []);
            parent.append(element);
        }
    }
}

function renderListBlock(list) {
    const listElement = makeElement(list.ordered ? 'ol' : 'ul', 'wysiwyg-list');
    for (const item of list.items ?? []) {
        const itemElement = makeElement('li');
        renderInlineNodes(itemElement, item.inline ?? []);
        if (inlineVisibleLength(item.inline ?? []) === 0 && (item.children ?? []).length === 0) {
            appendPlaceholder(itemElement);
        }
        for (const child of item.children ?? []) {
            itemElement.append(renderListBlock(child));
        }
        listElement.append(itemElement);
    }
    return listElement;
}

function renderTextBlock(tag, className, inline, attributes = null) {
    const element = makeElement(tag, className);
    for (const [name, value] of Object.entries(attributes ?? {})) {
        element.setAttribute(name, value);
    }
    renderInlineNodes(element, inline);
    if (inlineVisibleLength(inline) === 0) {
        appendPlaceholder(element);
    }
    return element;
}

export function renderBlock(block) {
    switch (block.type) {
        case 'paragraph':
            return renderTextBlock('p', 'wysiwyg-paragraph', block.inline ?? []);
        case 'heading': {
            const level = block.level ?? (block.marker?.length ?? 1);
            return renderTextBlock(
                'p',
                `wysiwyg-heading wysiwyg-heading--${level}`,
                block.inline ?? [],
                {role: 'heading', 'aria-level': String(level)},
            );
        }
        case 'subtext':
            return renderTextBlock('p', 'wysiwyg-subtext', block.inline ?? []);
        case 'hr':
            return makeElement('hr', 'wysiwyg-hr');
        case 'codeBlock': {
            const pre = makeElement('pre', 'wysiwyg-code-block');
            if ((block.language ?? '') !== '') {
                pre.setAttribute('data-language', block.language);
            }
            const code = makeElement('code');
            const content = String(block.content ?? '');
            if (content !== '') {
                code.textContent = content;
            } else {
                appendPlaceholder(code);
            }
            pre.append(code);
            return pre;
        }
        case 'blockquote': {
            const quote = makeElement('blockquote', 'wysiwyg-blockquote');
            const fragment = renderDocumentFragment(block.contentDoc);
            quote.append(fragment);
            return quote;
        }
        case 'list':
            return renderListBlock(block);
        default:
            return makeElement('p', 'wysiwyg-paragraph');
    }
}

export function renderDocumentFragment(doc) {
    const fragment = document.createDocumentFragment();
    for (const block of doc?.blocks ?? []) {
        fragment.append(renderBlock(block));
    }
    return fragment;
}

/**
 * Renders a canonical document model into a safe DocumentFragment.
 */
export function render(model) {
    if (model !== null && typeof model === 'object' && model.type === 'document') {
        return renderDocumentFragment(model);
    }
    return document.createDocumentFragment();
}

export const renderDocument = render;

export {MAX_BLOCKQUOTE_DEPTH, isSafeLinkUrl, PLACEHOLDER_ATTRIBUTE};
