/**
 * Small dependency-free modal and confirmation dialog helpers.
 * Importing this module has no side effects.
 */
import {el} from './dom.js';

let nextConfirmDialogId = 1;
const activeModals = [];
const modalClosers = new WeakMap();

/**
 * Closes every open modal, newest first, running the same cleanup as close().
 * Intended for page teardown and tests.
 */
export function closeAllModals() {
    while (activeModals.length > 0) {
        const element = activeModals[activeModals.length - 1];
        const close = modalClosers.get(element);
        if (typeof close === 'function') {
            close();
            continue;
        }
        activeModals.pop();
        element.remove();
    }
}

/**
 * @param {{content?: Node|string|number|Array<*>|null, labelledBy?: string}} [options]
 * @returns {{element: HTMLDivElement, close: () => void}}
 */
export function createModal({content = null, labelledBy} = {}) {
    const previouslyFocused = document.activeElement instanceof HTMLElement
        ? document.activeElement
        : null;
    const attributes = {
        role: 'dialog',
        'aria-modal': 'true',
        tabindex: '-1',
    };
    if (typeof labelledBy === 'string' && labelledBy !== '') {
        attributes['aria-labelledby'] = labelledBy;
    }

    const element = el('div', {
        className: 'modal-backdrop',
        attributes,
        children: el('div', {className: 'modal-panel', children: content}),
    });
    let isOpen = true;

    function close() {
        if (!isOpen) {
            return;
        }
        isOpen = false;
        document.removeEventListener('keydown', handleKeyDown);
        element.removeEventListener('click', handleBackdropClick);
        const index = activeModals.indexOf(element);
        if (index >= 0) {
            activeModals.splice(index, 1);
        }
        modalClosers.delete(element);
        element.dispatchEvent(new Event('modalclose'));
        element.remove();
        if (previouslyFocused?.isConnected) {
            previouslyFocused.focus();
        }
    }

    function handleBackdropClick(event) {
        if (event.target === element) {
            close();
        }
    }

    function handleKeyDown(event) {
        if (event.key === 'Escape' && activeModals[activeModals.length - 1] === element) {
            event.preventDefault();
            close();
        }
    }

    element.addEventListener('click', handleBackdropClick);
    document.addEventListener('keydown', handleKeyDown);
    activeModals.push(element);
    modalClosers.set(element, close);
    document.body.append(element);
    element.focus();

    return {element, close};
}

/**
 * @param {{message: string|Node, confirmLabel?: string, cancelLabel?: string}} [options]
 * @returns {{element: HTMLDivElement, close: () => void, result: Promise<boolean>}}
 */
export function createConfirmDialog({message = '', confirmLabel = 'Confirm', cancelLabel = 'Cancel'} = {}) {
    const titleId = `confirm-dialog-title-${nextConfirmDialogId++}`;
    let settleResult;
    let settled = false;
    const result = new Promise((resolve) => {
        settleResult = resolve;
    });
    const cancelButton = el('button', {
        className: 'button modal-cancel',
        attributes: {type: 'button'},
        children: cancelLabel,
    });
    const confirmButton = el('button', {
        className: 'button button--primary',
        attributes: {type: 'button'},
        children: confirmLabel,
    });
    const content = el('div', {
        className: 'confirm-dialog',
        children: [
            el('h2', {
                className: 'modal-title',
                attributes: {id: titleId},
                children: 'Confirm action',
            }),
            el('p', {className: 'modal-message', children: message}),
            el('div', {className: 'modal-actions', children: [cancelButton, confirmButton]}),
        ],
    });
    const modal = createModal({content, labelledBy: titleId});

    function finish(confirmed) {
        if (settled) {
            return;
        }
        settled = true;
        settleResult(confirmed);
        modal.close();
    }

    function handleKeyDown(event) {
        if (event.key !== 'Enter' || event.repeat || event.defaultPrevented
            || activeModals[activeModals.length - 1] !== modal.element) {
            return;
        }
        const target = event.target;
        if (target instanceof Element
            && target.closest('button, a, input, textarea, select, [contenteditable="true"]') !== null) {
            return;
        }
        event.preventDefault();
        finish(true);
    }

    modal.element.addEventListener('modalclose', () => {
        document.removeEventListener('keydown', handleKeyDown);
        if (!settled) {
            settled = true;
            settleResult(false);
        }
    }, {once: true});
    document.addEventListener('keydown', handleKeyDown);
    cancelButton.addEventListener('click', () => finish(false));
    confirmButton.addEventListener('click', () => finish(true));

    return {element: modal.element, close: modal.close, result};
}
