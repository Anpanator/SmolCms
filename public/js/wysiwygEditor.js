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

function makeElement(tag, className = '') {
    const node = document.createElement(tag);
    if (className !== '') {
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
    if (url === '' || /[\u0000-\u001f\u007f]/.test(url)) {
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
    let index = 0;

    const flushBuffer = () => {
        if (buffer !== '') {
            tokens.push({type: 'text', value: buffer});
            buffer = '';
        }
    };

    while (index < text.length) {
        const character = text[index];

        if (character === '\\') {
            const next = text[index + 1];
            if (next !== undefined && INLINE_ESCAPABLE.has(next)) {
                buffer += next;
                index += 2;
            } else {
                buffer += '\\';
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
                buffer += '`'.repeat(run);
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
                buffer += character.repeat(run);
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
        if (char === '_' && isAlphaNumeric(nextChar)) {
            break;
        }
        if (top.nodes.length === 0) {
            break;
        }
        if (need === 1 && remaining > 1) {
            const deeperFits = canConsumeDeeper(stack, remaining - 1, char);
            const leftoverCanOpen = nextChar !== undefined && !isWhitespace(nextChar);
            if (!deeperFits && leftoverCanOpen) {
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
    const underscoreBlocked = char === '_' && isAlphaNumeric(prevChar);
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

function parseInlineToNodes(text, depth = 0) {
    const tokens = tokenizeInline(text, depth);
    const root = {char: null, marker: null, nodes: []};
    const stack = [root];

    for (const token of tokens) {
        if (token.type === 'text') {
            appendText(stack, substituteArrows(token.value));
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

function createParagraph(lines) {
    const paragraph = makeElement('p', 'wysiwyg-paragraph');
    appendInlineNodes(paragraph, lines.join('\n'));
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
            if (next.trim() === '' || LIST_ITEM_PATTERN.test(next)) {
                break;
            }
            const nextIndent = (/^ */.exec(next)?.[0].length ?? 0);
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
        appendInlineNodes(item, contentLines.join('\n'));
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

function parseBlocks(text, depth = 0) {
    const lines = text.split('\n');
    const nodes = [];
    let index = 0;

    while (index < lines.length) {
        const line = lines[index];
        if (line.trim() === '') {
            index++;
            continue;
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
        while (index < lines.length) {
            if (lines[index].trim() === '') {
                break;
            }
            if (paragraphLines.length > 0 && isBlockStart(lines, index, depth)) {
                break;
            }
            paragraphLines.push(lines[index]);
            index++;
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

function escapeInlineText(text) {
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
            } else if ((character === '~' || character === '|') && (previous === character || next === character)) {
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

function serializeInlineNode(node) {
    if (node.nodeType === Node.TEXT_NODE) {
        return escapeInlineText(substituteArrows(node.nodeValue ?? ''));
    }
    if (node.nodeType !== Node.ELEMENT_NODE) {
        return '';
    }
    const tag = node.tagName.toLowerCase();
    if (tag === 'br') {
        return node.hasAttribute(PLACEHOLDER_ATTRIBUTE) ? '' : '\n';
    }
    if (node.classList.contains('wysiwyg-spoiler')) {
        const inner = serializeInlineChildren(node);
        return inner === '' ? '' : `||${inner}||`;
    }
    if (node.classList.contains('wysiwyg-inline-code') || tag === 'code') {
        return serializeCodeSpan(node.textContent ?? '');
    }
    if (tag === 'strong' || tag === 'b') {
        const inner = serializeInlineChildren(node);
        return inner === '' ? '' : `**${inner}**`;
    }
    if (tag === 'em' || tag === 'i') {
        const inner = serializeInlineChildren(node);
        if (inner === '') {
            return '';
        }
        const marker = node.getAttribute('data-md-marker') === '_' ? '_' : '*';
        return `${marker}${inner}${marker}`;
    }
    if (tag === 'u') {
        const inner = serializeInlineChildren(node);
        return inner === '' ? '' : `__${inner}__`;
    }
    if (tag === 's' || tag === 'del' || tag === 'strike') {
        const inner = serializeInlineChildren(node);
        return inner === '' ? '' : `~~${inner}~~`;
    }
    if (tag === 'a') {
        const label = serializeInlineChildren(node);
        const href = node.getAttribute('href') ?? '';
        if (label === '' || href === '') {
            return label;
        }
        return `[${label}](${href})`;
    }
    return serializeInlineChildren(node);
}

function serializeInlineChildren(parent) {
    let output = '';
    for (const child of parent.childNodes) {
        output += serializeInlineNode(child);
    }
    return output;
}

function serializeInlineContainer(container) {
    const output = serializeInlineChildren(container);
    if (output === '\n' && container.textContent.replaceAll(ZERO_WIDTH_SPACE, '') === '') {
        let breaks = 0;
        for (const child of container.childNodes) {
            if (child.nodeType === Node.ELEMENT_NODE && child.tagName.toLowerCase() === 'br'
                && !child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                breaks++;
            }
        }
        if (breaks === 1) {
            return '';
        }
    }
    return output;
}

function serializeCodeBlockElement(pre) {
    const code = pre.querySelector('code') ?? pre;
    const content = (code.textContent ?? '').replace(/\r\n?/g, '\n');
    const language = pre.getAttribute('data-language') ?? '';
    let longestRun = 0;
    for (const match of content.matchAll(/`+/g)) {
        longestRun = Math.max(longestRun, match[0].length);
    }
    const fence = '`'.repeat(Math.max(3, longestRun + 1));
    return `${fence}${language}\n${content}\n${fence}`;
}

function serializeBlockquoteElement(blockquote) {
    const parts = [];
    for (const child of blockquote.childNodes) {
        if (child.nodeType === Node.ELEMENT_NODE && isBlockElementNode(child)) {
            parts.push(serializeBlockElement(child));
        } else {
            parts.push(serializeInlineNode(child));
        }
    }
    const combined = parts.join('\n');
    const lines = combined.split('\n');
    return lines.map((line) => (line === '' ? '>' : `> ${line}`)).join('\n');
}

function serializeListElement(list, baseIndent = '') {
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
                inline += serializeInlineNode(node);
            }
        }
        if (inline === '\n' && child.textContent.replaceAll(ZERO_WIDTH_SPACE, '') === '') {
            let breaks = 0;
            for (const node of child.childNodes) {
                if (node.nodeType === Node.ELEMENT_NODE && node.tagName.toLowerCase() === 'br'
                    && !node.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
                    breaks++;
                }
            }
            if (breaks === 1) {
                inline = '';
            }
        }
        const contentLines = inline.split('\n');
        lines.push(`${baseIndent}${marker}${contentLines[0] ?? ''}`);
        const continuationIndent = `${baseIndent}  `;
        for (let index = 1; index < contentLines.length; index++) {
            lines.push(`${continuationIndent}${contentLines[index]}`);
        }
        for (const nested of nestedLists) {
            const nestedSerialized = serializeListElement(nested, continuationIndent);
            if (nestedSerialized !== '') {
                lines.push(...nestedSerialized.split('\n'));
            }
        }
    }
    return lines.join('\n');
}

function serializeBlockElement(block) {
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
        return serializeBlockquoteElement(block);
    }
    if (block.matches('ul, ol') || block.classList.contains('wysiwyg-list')) {
        return serializeListElement(block);
    }
    const content = serializeInlineContainer(block);
    if (block.classList.contains('wysiwyg-heading')) {
        const level = Number.parseInt(block.getAttribute('aria-level') ?? '1', 10);
        const safeLevel = Math.min(3, Math.max(1, Number.isFinite(level) ? level : 1));
        return `${'#'.repeat(safeLevel)} ${content.replace(/\n/g, ' ')}`;
    }
    if (block.classList.contains('wysiwyg-subtext')) {
        return `-# ${content.replace(/\n/g, ' ')}`;
    }
    return content;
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

function serializeSurface(surface) {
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
            blocks.push(serializeBlockElement(child));
        } else {
            inlineRun += serializeInlineNode(child);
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
    if (last instanceof Element && last.tagName === 'BR') {
        if (!last.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            block.append(createPlaceholderBreak());
        }
        return;
    }
    if (last instanceof Element && (last.matches('ul, ol') || last.classList.contains('wysiwyg-list'))) {
        return;
    }
    if (block.textContent.replaceAll(ZERO_WIDTH_SPACE, '') === ''
        && !block.querySelector('br, code, img, a')) {
        block.replaceChildren(createPlaceholderBreak());
    }
}

function convertNewlinesToBreaks(root) {
    const walk = (parent) => {
        for (const child of [...parent.childNodes]) {
            if (child.nodeType === Node.TEXT_NODE) {
                if (!child.nodeValue.includes('\n')) {
                    continue;
                }
                const lines = child.nodeValue.split('\n');
                const fragment = document.createDocumentFragment();
                lines.forEach((line, index) => {
                    if (index > 0) {
                        fragment.append(document.createElement('br'));
                    }
                    if (line !== '') {
                        fragment.append(document.createTextNode(line));
                    }
                });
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
}

function prepareEditorSurface(surface) {
    convertNewlinesToBreaks(surface);
    for (const block of surface.querySelectorAll('p, li')) {
        if (block.childNodes.length === 0) {
            ensurePlaceholder(block);
        }
    }
    if (surface.children.length === 0) {
        surface.append(createEditableParagraph());
    } else {
        const last = surface.lastElementChild;
        if (last !== null && (last.matches('blockquote, pre, hr')
            || last.classList.contains('wysiwyg-blockquote')
            || last.classList.contains('wysiwyg-code-block')
            || last.classList.contains('wysiwyg-hr'))) {
            surface.append(createEditableParagraph());
        }
    }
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
        placeCaret(code, 0);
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
        const range = document.createRange();
        range.selectNodeContents(code);
        range.collapse(false);
        const selection = window.getSelection();
        if (selection !== null) {
            selection.removeAllRanges();
            selection.addRange(range);
        }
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
        if (child instanceof Element && (child.matches('ul, ol') || child.classList.contains('wysiwyg-list'))) {
            continue;
        }
        if (child instanceof Element && child.tagName === 'BR' && child.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            continue;
        }
        fragment.append(child.cloneNode(true));
    }
    return fragment;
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

function isListItemEmpty(item) {
    return item.textContent.replaceAll(ZERO_WIDTH_SPACE, '').trim() === ''
        && item.querySelector('ul, ol') === null;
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
        button.setAttribute('data-wysiwyg-command', command.name);
        toolbarButtons.set(command.name, button);
        toolbar.append(button);
    }

    const surface = makeElement('div', 'wysiwyg-surface field-input');
    surface.setAttribute('contenteditable', 'true');
    surface.setAttribute('role', 'textbox');
    surface.setAttribute('aria-multiline', 'true');
    surface.setAttribute('data-wysiwyg-surface', '');
    surface.setAttribute('spellcheck', 'true');
    const resolvedLabel = ariaLabel ?? label
        ?? control.getAttribute('aria-label')
        ?? control.labels?.[0]?.textContent?.trim()
        ?? control.getAttribute('name')
        ?? 'Rich text editor';
    surface.setAttribute('aria-label', resolvedLabel);
    const placeholder = control.getAttribute('placeholder');
    if (placeholder !== null && placeholder !== '') {
        surface.setAttribute('data-placeholder', placeholder);
    }

    const originalParent = control.parentNode;
    const originalNextSibling = control.nextSibling;
    const originalTabIndex = control.getAttribute('tabindex');
    const originalAriaHidden = control.getAttribute('aria-hidden');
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

    function saveSelection() {
        const range = readRangeInSurface();
        if (range !== null) {
            savedRange = range.cloneRange();
        }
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

    function renderFromControl() {
        if (destroyed) {
            return;
        }
        const value = String(control.value ?? '');
        surface.replaceChildren(renderMarkdown(value));
        prepareEditorSurface(surface);
        lastSyncedValue = value;
        updateLayout();
    }

    function syncFromSurface() {
        if (destroyed) {
            return;
        }
        const raw = serializeSurface(surface);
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
        saveSelection();
    }

    function handleControlInput() {
        if (destroyed) {
            return;
        }
        if (internalControlUpdate) {
            updateLayout();
            return;
        }
        if (control.value !== lastSyncedValue) {
            renderFromControl();
        } else {
            updateLayout();
        }
    }

    function handleSurfaceInput(event) {
        if (destroyed) {
            return;
        }
        applyInputSubstitutions(event);
        syncFromSurface();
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
        if (block === null || block.tagName !== 'P'
            || block.classList.contains('wysiwyg-heading')
            || block.classList.contains('wysiwyg-subtext')) {
            return;
        }
        const remainingBefore = beforeHr.slice(0, -3);
        hrNode.nodeValue = `${remainingBefore}${hrNode.nodeValue.slice(hrOffset)}`;
        const trailing = createEditableParagraph();
        if (remainingBefore === '' && !hasMeaningfulSiblings(block, hrNode)) {
            const hr = createHorizontalRule();
            block.replaceWith(hr, trailing);
        } else {
            const afterRange = document.createRange();
            afterRange.setStart(hrNode, remainingBefore.length);
            afterRange.setEnd(block, block.childNodes.length);
            const afterFragment = afterRange.extractContents();
            trailing.replaceChildren(afterFragment);
            if (!elementHasMeaningfulContent(trailing)) {
                trailing.replaceChildren(createPlaceholderBreak());
            }
            const hr = createHorizontalRule();
            block.after(hr, trailing);
            ensurePlaceholder(block);
        }
        placeCaretAtStart(trailing);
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

    function handleKeyDown(event) {
        if (destroyed || event.isComposing) {
            return;
        }
        const key = event.key;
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
        const range = getOrRestoreRange();
        if (!range.collapsed) {
            range.deleteContents();
            range.collapse(true);
        }
        if (event.shiftKey) {
            handleShiftEnter(range);
        } else {
            handleEnter(range);
        }
        syncFromSurface();
    }

    function handleShiftEnter(range) {
        const block = closestEditableBlock(range.startContainer, surface);
        if (block !== null && block.tagName === 'PRE') {
            insertTextAtRange(range, '\n');
            return;
        }
        const br = document.createElement('br');
        range.insertNode(br);
        const ownerBlock = closestEditableBlock(br, surface);
        if (ownerBlock !== null) {
            const next = br.nextSibling;
            const nextIsEmptyText = next !== null && next.nodeType === Node.TEXT_NODE && next.nodeValue === '';
            if (next === null || nextIsEmptyText || (next instanceof Element && isBlockElementNode(next)
                && !next.classList.contains('wysiwyg-hr'))) {
                br.after(createPlaceholderBreak());
            }
        }
        setCaretAfter(br);
    }

    function insertTextAtRange(range, text) {
        const node = document.createTextNode(text);
        range.insertNode(node);
        const newRange = document.createRange();
        newRange.setStart(node, text.length);
        newRange.collapse(true);
        const selection = window.getSelection();
        if (selection !== null) {
            selection.removeAllRanges();
            selection.addRange(newRange);
        }
    }

    function handleEnter(range) {
        const block = closestEditableBlock(range.startContainer, surface);
        if (block === null) {
            const paragraph = createEditableParagraph();
            surface.append(paragraph);
            placeCaretAtStart(paragraph);
            return;
        }
        if (block.tagName === 'PRE') {
            insertTextAtRange(range, '\n');
            return;
        }
        if (block.tagName === 'LI') {
            handleListEnter(block, range);
            return;
        }
        splitParagraphAtRange(block, range);
    }

    function handleListEnter(item, range) {
        const list = closestList(item, surface);
        if (list === null) {
            splitParagraphAtRange(item, range);
            return;
        }
        if (isListItemEmpty(item)) {
            item.remove();
            const paragraph = createEditableParagraph();
            if (list.querySelector('li') === null) {
                list.replaceWith(paragraph);
            } else {
                list.after(paragraph);
            }
            placeCaretAtStart(paragraph);
            return;
        }
        const newItem = document.createElement('li');
        const afterRange = document.createRange();
        afterRange.setStart(range.endContainer, range.endOffset);
        afterRange.setEnd(item, item.childNodes.length);
        const afterFragment = afterRange.extractContents();
        newItem.append(afterFragment);
        if (newItem.childNodes.length === 0) {
            ensurePlaceholder(newItem);
        }
        item.after(newItem);
        ensurePlaceholder(item);
        placeCaretAtStart(newItem);
    }

    function splitParagraphAtRange(block, range) {
        const newBlock = makeElement('p', 'wysiwyg-paragraph');
        if (block.classList.contains('wysiwyg-heading') || block.classList.contains('wysiwyg-subtext')) {
            newBlock.className = 'wysiwyg-paragraph';
        } else if (block.classList.contains('wysiwyg-paragraph')) {
            newBlock.className = 'wysiwyg-paragraph';
        }
        const afterRange = document.createRange();
        afterRange.setStart(range.endContainer, range.endOffset);
        afterRange.setEnd(block, block.childNodes.length);
        const afterFragment = afterRange.extractContents();
        newBlock.append(afterFragment);
        if (newBlock.childNodes.length === 0) {
            ensurePlaceholder(newBlock);
        }
        block.after(newBlock);
        ensurePlaceholder(block);
        placeCaretAtStart(newBlock);
    }

    function wrapRangeWithFormat(range, tag, className, marker, plainTextOnly = false) {
        if (range.collapsed) {
            return;
        }
        const fragment = range.extractContents();
        if (plainTextOnly) {
            const text = fragment.textContent ?? '';
            const code = createFormatElement('code', 'wysiwyg-inline-code', '`');
            code.textContent = text;
            range.insertNode(code);
            const selection = window.getSelection();
            if (selection !== null) {
                const selected = document.createRange();
                selected.selectNodeContents(code);
                selection.removeAllRanges();
                selection.addRange(selected);
            }
            return;
        }
        const wrapper = createFormatElement(tag, className, marker);
        wrapper.append(fragment);
        range.insertNode(wrapper);
        const selection = window.getSelection();
        if (selection !== null) {
            const selected = document.createRange();
            selected.selectNodeContents(wrapper);
            selection.removeAllRanges();
            selection.addRange(selected);
        }
    }

    function toggleInlineFormat(tag, className, marker, plainTextOnly = false) {
        const range = focusWithRange();
        const existingStart = findFormatAncestor(range.startContainer, surface, tag, className);
        const existingEnd = findFormatAncestor(range.endContainer, surface, tag, className);
        if (range.collapsed) {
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
        if (existingStart !== null && existingStart === existingEnd) {
            unwrapElement(existingStart);
            syncFromSurface();
            return;
        }
        if (existingStart !== null && existingEnd !== null && existingStart !== existingEnd) {
            unwrapElement(existingStart);
            unwrapElement(existingEnd);
            syncFromSurface();
            return;
        }
        const blocks = [...surface.querySelectorAll('p, li')].filter(
            (block) => range.intersectsNode(block) && !isInsideCode(block, surface),
        );
        if (blocks.length <= 1) {
            wrapRangeWithFormat(range, tag, className, marker, plainTextOnly);
        } else {
            for (const block of blocks) {
                if (isInsideCode(block, surface)) {
                    continue;
                }
                const subRange = document.createRange();
                subRange.selectNodeContents(block);
                if (block.contains(range.startContainer)) {
                    subRange.setStart(range.startContainer, range.startOffset);
                }
                if (block.contains(range.endContainer)) {
                    subRange.setEnd(range.endContainer, range.endOffset);
                }
                if (!subRange.collapsed) {
                    wrapRangeWithFormat(subRange, tag, className, marker, plainTextOnly);
                }
            }
        }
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
        if (!block.contains(range.startContainer) || !block.contains(range.endContainer)) {
            const selected = document.createDocumentFragment();
            const text = range.toString();
            if (text !== '') {
                selected.append(document.createTextNode(text));
            }
            return {
                before: document.createDocumentFragment(),
                selected,
                after: document.createDocumentFragment(),
                collapsed: false,
            };
        }
        const beforeRange = document.createRange();
        beforeRange.setStart(block, 0);
        beforeRange.setEnd(range.startContainer, range.startOffset);
        const before = trimFragmentEdges(beforeRange.cloneContents());
        const selected = range.cloneContents();
        const afterRange = document.createRange();
        afterRange.setStart(range.endContainer, range.endOffset);
        afterRange.setEnd(block, block.childNodes.length);
        const after = trimFragmentEdges(afterRange.cloneContents());
        return {before, selected, after, collapsed: false};
    }

    function appendFragmentContent(parent, fragment) {
        parent.append(fragment);
        if (parent.textContent.replaceAll(ZERO_WIDTH_SPACE, '') === '' && parent.querySelector('br') === null) {
            ensurePlaceholder(parent);
        }
    }

    function createGeneratedBlock(command, fragment) {
        if (command === 'blockquote') {
            const quote = makeElement('blockquote', 'wysiwyg-blockquote');
            const paragraph = makeElement('p', 'wysiwyg-paragraph');
            appendFragmentContent(paragraph, fragment);
            quote.append(paragraph);
            return quote;
        }
        if (command === 'code-block') {
            const pre = makeElement('pre', 'wysiwyg-code-block');
            const code = makeElement('code');
            const container = document.createElement('div');
            container.append(fragment);
            code.textContent = container.textContent.replaceAll(ZERO_WIDTH_SPACE, '');
            pre.append(code);
            return pre;
        }
        const listTag = command === 'ordered-list' ? 'ol' : 'ul';
        const list = makeElement(listTag, 'wysiwyg-list');
        const item = document.createElement('li');
        appendFragmentContent(item, fragment);
        list.append(item);
        return list;
    }

    function insertGeneratedBlock(command) {
        const range = focusWithRange();
        let block = closestEditableBlock(range.startContainer, surface);
        const isListCommand = command === 'bullet-list' || command === 'ordered-list';
        if (block !== null && block.tagName === 'LI') {
            if (isListCommand) {
                const list = closestList(block, surface);
                if (list !== null) {
                    const targetTag = command === 'ordered-list' ? 'ol' : 'ul';
                    if (list.tagName.toLowerCase() !== targetTag) {
                        const replacement = makeElement(targetTag, 'wysiwyg-list');
                        while (list.firstChild !== null) {
                            replacement.append(list.firstChild);
                        }
                        list.replaceWith(replacement);
                        placeCaretAtEnd(block);
                    }
                }
                saveSelection();
                syncFromSurface();
                return;
            }
            const list = closestList(block, surface);
            const generated = createGeneratedBlock(command, copyBlockContent(block));
            const trailing = createEditableParagraph();
            if (list !== null) {
                list.after(generated, trailing);
            } else {
                block.after(generated, trailing);
            }
            placeCaretAtEnd(generated.tagName === 'PRE' ? generated : generated.querySelector('p') ?? generated);
            saveSelection();
            syncFromSurface();
            return;
        }
        if (block === null || block.tagName === 'PRE' || block.closest('blockquote') !== null) {
            const paragraph = createEditableParagraph();
            if (block !== null) {
                block.after(paragraph);
            } else {
                surface.append(paragraph);
            }
            placeCaretAtStart(paragraph);
            block = paragraph;
        }
        const activeRange = readRangeInSurface();
        if (activeRange === null || !block.contains(activeRange.startContainer)) {
            placeCaretAtEnd(block);
        }
        insertGeneratedBlockInto(block, readRangeInSurface() ?? activeRange ?? range, command, isListCommand ? 'list' : 'block');
    }

    function insertGeneratedBlockInto(block, range, command, mode) {
        const {before, selected, after, collapsed} = selectedContentParts(block, range);
        const generated = createGeneratedBlock(command, selected);
        const nodes = [];
        if (hasMeaningfulFragment(before)) {
            const beforeParagraph = makeElement('p', 'wysiwyg-paragraph');
            appendFragmentContent(beforeParagraph, before);
            nodes.push(beforeParagraph);
        }
        nodes.push(generated);
        const hasAfter = hasMeaningfulFragment(after);
        if (hasAfter) {
            const afterParagraph = makeElement('p', 'wysiwyg-paragraph');
            appendFragmentContent(afterParagraph, after);
            nodes.push(afterParagraph);
        }
        const isList = mode === 'list';
        if (!isList && !hasAfter) {
            nodes.push(createEditableParagraph());
        }
        block.replaceWith(...nodes);
        if (isList) {
            const item = generated.querySelector('li');
            if (item !== null) {
                placeCaretAtEnd(item);
            }
        } else if (generated.tagName === 'PRE') {
            placeCaretAtEnd(generated);
        } else {
            const paragraph = generated.querySelector('p');
            placeCaretAtEnd(paragraph ?? generated);
        }
        if (collapsed && !hasMeaningfulFragment(selected) && isList) {
            const item = generated.querySelector('li');
            if (item !== null) {
                placeCaretAtEnd(item);
            }
        }
    }

    function insertHorizontalRule() {
        const range = focusWithRange();
        const block = closestEditableBlock(range.startContainer, surface);
        const hr = createHorizontalRule();
        const trailing = createEditableParagraph();
        if (block !== null && block.tagName === 'P' && !hasMeaningfulSiblings(block, null)
            && block.textContent.replaceAll(ZERO_WIDTH_SPACE, '').trim() === '') {
            block.replaceWith(hr, trailing);
        } else if (block !== null) {
            block.after(hr, trailing);
        } else {
            surface.append(hr, trailing);
        }
        placeCaretAtStart(trailing);
    }

    function toggleHeading() {
        const range = focusWithRange();
        const block = closestEditableBlock(range.startContainer, surface);
        if (block === null || block.tagName !== 'P') {
            return;
        }
        if (block.classList.contains('wysiwyg-heading')) {
            block.classList.remove('wysiwyg-heading', 'wysiwyg-heading--1', 'wysiwyg-heading--2', 'wysiwyg-heading--3');
            block.removeAttribute('role');
            block.removeAttribute('aria-level');
        } else {
            block.classList.add('wysiwyg-heading', 'wysiwyg-heading--1');
            block.setAttribute('role', 'heading');
            block.setAttribute('aria-level', '1');
        }
        saveSelection();
        syncFromSurface();
    }

    function runCommand(command) {
        if (destroyed) {
            return;
        }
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
    surface.addEventListener('input', handleSurfaceInput);
    surface.addEventListener('paste', (event) => {
        event.preventDefault();
        const text = event.clipboardData?.getData('text/plain') ?? '';
        if (text === '') {
            return;
        }
        const range = focusWithRange();
        range.deleteContents();
        insertTextAtRange(range, text.replace(/\r\n?/g, '\n'));
        syncFromSurface();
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
    } catch (error) {
        destroyed = true;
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
