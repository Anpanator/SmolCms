/** Central keyboard shortcuts for the active page view. */

export const HOTKEY_KEYS = Object.freeze([
    'ArrowLeft',
    'ArrowRight',
    'ArrowUp',
    'ArrowDown',
    'Enter',
    'Delete',
    'Backspace',
]);

const registeredHotkeys = new Set(HOTKEY_KEYS);
const viewHandlers = new WeakMap();
const editableEventTypes = ['keypress', 'keyup'];
const modalBlockerSelector = '.modal-backdrop, dialog[open], [role="dialog"][aria-modal="true"]';

/**
 * Associate this view's supported page shortcuts with their handlers.
 *
 * @param {HTMLElement} view
 * @param {Record<string, (event: KeyboardEvent) => void>} handlers
 * @returns {() => void} unregister function
 */
export function registerViewHotkeys(view, handlers) {
    const hotkeys = new Map();
    for (const [key, handler] of Object.entries(handlers)) {
        if (!registeredHotkeys.has(key)) {
            throw new TypeError(`Unsupported page hotkey: ${key}`);
        }
        if (typeof handler !== 'function') {
            throw new TypeError(`The handler for ${key} must be a function`);
        }
        hotkeys.set(key, handler);
    }

    viewHandlers.set(view, hotkeys);
    return () => {
        if (viewHandlers.get(view) === hotkeys) {
            viewHandlers.delete(view);
        }
    };
}

/**
 * Delegate page shortcuts from a shell container to its active view. The
 * container can include elements outside the view (such as the site header),
 * while only the active view's registered shortcuts are invoked. A document
 * fallback also handles keys when focus has fallen outside the app container.
 *
 * @param {HTMLElement} container
 * @param {() => HTMLElement|null} getActiveView
 * @returns {{destroy: () => void}}
 */
export function createHotkeyHandler(container, getActiveView = () => container.firstElementChild) {
    function stopEditableKeyEvent(event) {
        if (isEditableTarget(event.target)) {
            event.stopPropagation();
        }
    }

    function handleKeyDown(event) {
        if (isEditableTarget(event.target)) {
            event.stopPropagation();
            return;
        }
        if (shouldIgnoreHotkeyEvent(event) || !registeredHotkeys.has(event.key)) {
            return;
        }

        const activeView = getActiveView();
        const handler = activeView instanceof HTMLElement
            ? viewHandlers.get(activeView)?.get(event.key)
            : null;
        handler?.(event);
    }

    function handleOutsideKeyDown(event) {
        if (event.target instanceof Node && container.contains(event.target)) {
            return;
        }
        handleKeyDown(event);
    }

    for (const eventType of editableEventTypes) {
        container.addEventListener(eventType, stopEditableKeyEvent);
    }
    container.addEventListener('keydown', handleKeyDown);
    document.addEventListener('keydown', handleOutsideKeyDown);

    return {
        destroy() {
            for (const eventType of editableEventTypes) {
                container.removeEventListener(eventType, stopEditableKeyEvent);
            }
            container.removeEventListener('keydown', handleKeyDown);
            document.removeEventListener('keydown', handleOutsideKeyDown);
        },
    };
}

/**
 * Whether a keyboard event must not trigger a page shortcut.
 *
 * @param {KeyboardEvent} event
 * @returns {boolean}
 */
export function shouldIgnoreHotkeyEvent(event) {
    return event.defaultPrevented
        || event.altKey
        || event.ctrlKey
        || event.metaKey
        || event.shiftKey
        || isEditableTarget(event.target)
        || document.querySelector(modalBlockerSelector) !== null;
}

function isEditableTarget(target) {
    return target instanceof Element && (
        target.closest('input, textarea, select, [contenteditable="true"]') !== null
        || (target instanceof HTMLElement && target.isContentEditable)
    );
}
