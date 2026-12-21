/**
 * Reusable WYSIWYG markdown editor component and safe renderer.
 *
 * The editor attaches to an existing textarea/input and keeps it as the
 * authoritative form control while rendering a live formatted preview beside
 * it. Rendering covers the Discord-style markdown subset (bold, italic,
 * underline, strikethrough, spoilers, inline/block code, block quotes,
 * headers, subtext, lists, and masked links) using DOM nodes only; raw HTML is
 * never interpreted. Importing this module has no side effects.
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
const MAX_BLOCKQUOTE_DEPTH = 8;

const editorInstances = new WeakMap();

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
    if (frame.char === '*') {
        tag = frame.marker === '**' ? 'strong' : 'em';
    } else if (frame.char === '_') {
        if (frame.marker === '__') {
            tag = 'u';
        } else {
            tag = 'em';
        }
    } else if (frame.char === '~') {
        tag = 's';
    } else if (frame.char === '|') {
        className = 'wysiwyg-spoiler';
    }
    const element = makeElement(tag, className);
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
            appendText(stack, token.value);
            continue;
        }
        if (token.type === 'code') {
            const className = token.markerLength >= 3 ? 'wysiwyg-code-block' : 'wysiwyg-inline-code';
            const code = makeElement('code', className);
            code.textContent = token.content;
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
        const content = match[3];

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
        appendInlineNodes(item, content);
        frame.list.append(item);
        frame.lastItem = item;
        index++;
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
        || SUBTEXT_PATTERN.test(line)) {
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

/**
 * Attaches a live formatted preview to a textarea or input. The control stays
 * in the DOM and remains the source of truth for forms, validation, and
 * auto-save. Returns the same editor when called again for the same control.
 *
 * @param {HTMLInputElement|HTMLTextAreaElement} control
 * @param {{previewLabel?: string, label?: string, className?: string}} [options]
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
        previewLabel = 'Formatted preview',
        label = 'Preview',
        className = '',
    } = options;

    const wrapper = makeElement('div', ['wysiwyg-editor', className].filter(Boolean).join(' '));
    wrapper.setAttribute('data-wysiwyg-editor', '');

    const preview = makeElement('div', 'wysiwyg-preview');
    preview.setAttribute('data-wysiwyg-preview', '');
    preview.setAttribute('role', 'region');
    preview.setAttribute('aria-label', previewLabel);

    const previewLabelElement = makeElement('div', 'wysiwyg-preview-label');
    previewLabelElement.setAttribute('aria-hidden', 'true');
    previewLabelElement.textContent = label;

    const content = makeElement('div', 'wysiwyg-content');
    preview.append(previewLabelElement, content);

    const originalParent = control.parentNode;
    const originalNextSibling = control.nextSibling;
    if (originalParent !== null) {
        originalParent.insertBefore(wrapper, control);
        wrapper.append(control, preview);
    } else {
        wrapper.append(control, preview);
    }

    let destroyed = false;
    function render() {
        if (destroyed) {
            return;
        }
        const value = control.value;
        const hasContent = value.trim() !== '';
        preview.hidden = !hasContent;
        if (hasContent) {
            content.replaceChildren(renderMarkdown(value));
        } else {
            content.replaceChildren();
        }
    }

    control.addEventListener('input', render);
    try {
        render();
    } catch (error) {
        destroyed = true;
        control.removeEventListener('input', render);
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
        preview,
        content,
        render,
        refresh: render,
        getValue() {
            return control.value;
        },
        setValue(value) {
            control.value = String(value);
            render();
        },
        destroy() {
            if (destroyed) {
                return;
            }
            destroyed = true;
            control.removeEventListener('input', render);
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
