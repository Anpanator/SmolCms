/**
 * Shared form-building and status-mapping helpers for views.
 * Importing this module has no side effects.
 */
import {ApiError} from './api.js';
import {el} from './dom.js';
import {getWysiwygEditor} from './wysiwygEditor.js';

/** Generic fallback for conflicts without a more specific operation message. */
export const DEFAULT_CONFLICT_MESSAGE = 'This change conflicts with existing data.';

/** Registration and user-management conflict for a duplicate login name. */
export const LOGIN_NAME_TAKEN_MESSAGE = 'This login name is already taken.';

/**
 * Maps an API error status code to a user-facing message
 * (error responses have empty bodies, the frontend owns the wording).
 *
 * 409 responses carry no machine-readable conflict type, so callers that know
 * the operation must pass an operation-specific `conflictMessage`.
 */
export function messageForStatus(status, conflictMessage = DEFAULT_CONFLICT_MESSAGE) {
    switch (status) {
        case 400:
            return 'Please check your input.';
        case 401:
            return 'Please log in to continue.';
        case 403:
            return 'You do not have permission to do that.';
        case 404:
            return 'This item no longer exists.';
        case 409:
            return conflictMessage;
        case 413:
            return 'The request is too large. Uploads are limited to 100 MB total per request, and each image is limited to 100 MB.';
        case 429:
            return 'Too many attempts. Please wait and try again.';
        case 500:
            return 'Something went wrong on the server. Please try again later.';
        default:
            return 'Something went wrong. Please try again.';
    }
}

/** @returns {boolean} true when the error means "not authenticated" */
export function isAuthError(error) {
    return error instanceof ApiError && error.status === 401;
}

/**
 * Builds a labelled form field: wrapper div with label, input and a
 * field-level error message placeholder.
 */
export function createField({label, name, type = 'text', value = '', accept = undefined, className = 'field'}) {
    const errorElement = el('p', { className: 'field-error', attributes: { hidden: 'hidden' } });
    const attributes = { name, id: `field-${name}`, type };
    if (accept) {
        attributes.accept = accept;
    }
    const input = el('input', { className: 'field-input', attributes });
    input.value = value;
    return createControlField({label, name, control: input, errorElement, className});
}

/** Builds the common labelled wrapper for input, select, and read-only controls. */
export function createControlField({label, name, control, errorElement = null, className = 'field'}) {
    const id = `field-${name}`;
    control.id = id;
    if (!control.hasAttribute('name')) {
        control.setAttribute('name', name);
    }
    const wrapper = el('div', {
        className,
        children: [
            el('label', {className: 'field-label', attributes: {for: id}, children: label}),
            control,
            errorElement,
        ],
    });
    return {wrapper, input: control, control, errorElement};
}

/** Shows per-field validation error messages (value = error string). */
export function setFieldErrors(fields, errors) {
    for (const [name, message] of Object.entries(errors)) {
        const field = fields[name];
        if (!field) {
            continue;
        }
        if (message) {
            field.errorElement.textContent = message;
            field.errorElement.hidden = false;
            field.input.setAttribute('aria-invalid', 'true');
        } else {
            field.errorElement.textContent = '';
            field.errorElement.hidden = true;
            field.input.removeAttribute('aria-invalid');
        }
        const editor = getWysiwygEditor(field.input);
        if (editor !== null) {
            editor.syncValidation?.();
        }
    }
}

/** Form-level message box (error or success). */
export function createMessageBox() {
    return el('p', {
        className: 'form-message',
        attributes: { role: 'alert', hidden: 'hidden' },
    });
}

export function showMessage(box, text, kind = 'error') {
    box.className = `form-message form-message--${kind}`;
    box.textContent = text;
    box.hidden = false;
}

export function clearMessage(box) {
    box.className = 'form-message';
    box.textContent = '';
    box.hidden = true;
}
