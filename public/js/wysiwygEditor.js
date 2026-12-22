/**
 * Public WYSIWYG markdown editor facade.
 *
 * Attaches the canonical model-based editor from `wysiwygController.js` to an
 * existing textarea/input control and exposes the safe Discord-style markdown
 * renderer backed by the canonical document model. The original control stays
 * in the DOM as the source of truth for raw markdown, validation, drafts,
 * auto-save, and form submission. Importing this module has no side effects.
 */
import {parseDocument, render} from './wysiwygModel.js';
import {
    attachCanonicalWysiwygEditor,
    getCanonicalWysiwygEditor,
    getCanonicalWysiwygEditorBySurface,
} from './wysiwygController.js';

/**
 * Renders a Discord-style markdown subset into a safe DocumentFragment using
 * the canonical model renderer. Raw HTML always stays text.
 *
 * @param {*} source
 * @returns {DocumentFragment}
 */
export function renderMarkdown(source) {
    const text = String(source ?? '').replace(/\r\n?/g, '\n');
    if (text.trim() === '') {
        return document.createDocumentFragment();
    }
    return render(parseDocument(text));
}

/**
 * Attaches a unified WYSIWYG edit field to a textarea or input. Returns the
 * same editor when called again for the same control.
 *
 * @param {HTMLInputElement|HTMLTextAreaElement} control
 * @param {{ariaLabel?: string, label?: string, className?: string}} [options]
 */
export function attachWysiwygEditor(control, options = {}) {
    return attachCanonicalWysiwygEditor(control, options);
}

export const createWysiwygEditor = attachWysiwygEditor;

export function getWysiwygEditor(control) {
    return getCanonicalWysiwygEditor(control);
}

export function getWysiwygEditorBySurface(surface) {
    return getCanonicalWysiwygEditorBySurface(surface);
}
