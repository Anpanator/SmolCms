import {assertEqual, assertFalse, assertTrue} from './assert.js';
import {
    createHotkeyHandler,
    HOTKEY_KEYS,
    registerViewHotkeys,
    shouldIgnoreHotkeyEvent,
} from '../../public/js/hotkeys.js';

function pressKey(target, type, key, options = {}) {
    const event = new KeyboardEvent(type, {
        key,
        bubbles: true,
        cancelable: true,
        ...options,
    });
    target.dispatchEvent(event);
    return event;
}

function isIgnored(target, key, options = {}) {
    let ignored = null;
    const listener = (event) => {
        ignored = shouldIgnoreHotkeyEvent(event);
    };
    target.addEventListener('keydown', listener);
    try {
        pressKey(target, 'keydown', key, options);
    } finally {
        target.removeEventListener('keydown', listener);
    }
    return ignored;
}

export function testHotkeyHandlerDispatchesFromOutsideTheActiveView() {
    const appRoot = document.createElement('div');
    const header = document.createElement('header');
    const outsideControl = document.createElement('button');
    const main = document.createElement('main');
    const activeView = document.createElement('section');
    const otherView = document.createElement('section');
    header.append(outsideControl);
    main.append(activeView);
    appRoot.append(header, main);

    const dispatched = [];
    const unregisterActive = registerViewHotkeys(activeView, {
        ArrowLeft(event) {
            dispatched.push(`active:${event.key}`);
            event.preventDefault();
        },
    });
    const unregisterOther = registerViewHotkeys(otherView, {
        ArrowRight(event) {
            dispatched.push(`other:${event.key}`);
            event.preventDefault();
        },
    });
    let currentView = activeView;
    const hotkeyHandler = createHotkeyHandler(appRoot, () => currentView);

    try {
        const activeEvent = pressKey(outsideControl, 'keydown', 'ArrowLeft');
        assertTrue(activeEvent.defaultPrevented, 'a shortcut from the header should reach the active view');
        assertEqual(dispatched.join('|'), 'active:ArrowLeft');

        currentView = otherView;
        const unsupportedEvent = pressKey(outsideControl, 'keydown', 'ArrowLeft');
        assertFalse(unsupportedEvent.defaultPrevented, 'the inactive view must not receive shortcuts');
        const otherEvent = pressKey(outsideControl, 'keydown', 'ArrowRight');
        assertTrue(otherEvent.defaultPrevented, 'the new active view should receive its own registered shortcut');
        assertEqual(dispatched.join('|'), 'active:ArrowLeft|other:ArrowRight');
    } finally {
        hotkeyHandler.destroy();
        unregisterActive();
        unregisterOther();
    }
}

export function testHotkeyHandlerWorksWhenAppContainerIsActive(fixture) {
    const appRoot = document.createElement('div');
    appRoot.tabIndex = -1;
    const activeView = document.createElement('section');
    appRoot.append(activeView);
    fixture.append(appRoot);

    let handled = 0;
    const unregister = registerViewHotkeys(activeView, {
        ArrowRight(event) {
            handled++;
            event.preventDefault();
        },
    });
    const hotkeyHandler = createHotkeyHandler(appRoot, () => activeView);

    try {
        appRoot.focus();
        assertEqual(document.activeElement, appRoot, 'the app container should be focusable');
        const event = pressKey(document.activeElement, 'keydown', 'ArrowRight');
        assertTrue(event.defaultPrevented, 'hotkeys should work with focus on the app container');
        assertEqual(handled, 1);
    } finally {
        hotkeyHandler.destroy();
        unregister();
        appRoot.remove();
    }
}

export function testHotkeyHandlerWorksWhenFocusFallsOutsideTheApp(fixture) {
    const appRoot = document.createElement('div');
    const activeView = document.createElement('section');
    const outsideControl = document.createElement('button');
    appRoot.append(activeView);
    fixture.append(appRoot, outsideControl);

    let handled = 0;
    const unregister = registerViewHotkeys(activeView, {
        ArrowLeft(event) {
            handled++;
            event.preventDefault();
        },
    });
    const hotkeyHandler = createHotkeyHandler(appRoot, () => activeView);

    try {
        const event = pressKey(outsideControl, 'keydown', 'ArrowLeft');
        assertTrue(event.defaultPrevented, 'the active view shortcut should still work outside the app root');
        assertEqual(handled, 1);
    } finally {
        hotkeyHandler.destroy();
        unregister();
        appRoot.remove();
        outsideControl.remove();
    }
}

export function testEditableKeyboardEventsRunLocallyButDoNotBubbleUp() {
    const outer = document.createElement('div');
    const appRoot = document.createElement('div');
    const activeView = document.createElement('section');
    const input = document.createElement('input');
    activeView.append(input);
    appRoot.append(activeView);
    outer.append(appRoot);

    let hotkeyCalls = 0;
    let viewBubbleCalls = 0;
    let outerBubbleCalls = 0;
    let inputCalls = 0;
    registerViewHotkeys(activeView, {
        ArrowLeft() {
            hotkeyCalls++;
        },
    });
    const hotkeyHandler = createHotkeyHandler(appRoot, () => activeView);
    for (const type of ['keydown', 'keypress', 'keyup']) {
        activeView.addEventListener(type, () => viewBubbleCalls++);
        input.addEventListener(type, () => inputCalls++);
        outer.addEventListener(type, () => outerBubbleCalls++);
    }

    try {
        for (const type of ['keydown', 'keypress', 'keyup']) {
            const event = pressKey(input, type, 'ArrowLeft');
            assertFalse(event.defaultPrevented, `${type} should preserve normal input behavior`);
        }

        assertEqual(inputCalls, 3, 'input-local listeners should still run');
        assertEqual(hotkeyCalls, 0, 'typing should not invoke page shortcuts');
        assertEqual(viewBubbleCalls, 3, 'input key events may reach view ancestors');
        assertEqual(outerBubbleCalls, 0, 'input key events should not bubble outside the app');
    } finally {
        hotkeyHandler.destroy();
        outer.remove();
    }
}

export function testHotkeyHandlerDoesNotInjectListenersOnTheEventTarget() {
    const appRoot = document.createElement('div');
    const activeView = document.createElement('section');
    const input = document.createElement('input');
    activeView.append(input);
    appRoot.append(activeView);

    registerViewHotkeys(activeView, {
        ArrowLeft() {
        },
    });
    const hotkeyHandler = createHotkeyHandler(appRoot, () => activeView);

    const addedListeners = [];
    const originalAddEventListener = input.addEventListener.bind(input);
    input.addEventListener = (type, listener, options) => {
        addedListeners.push({type, options});
        originalAddEventListener(type, listener, options);
    };

    try {
        for (let press = 0; press < 5; press++) {
            for (const type of ['keydown', 'keypress', 'keyup']) {
                pressKey(input, type, 'ArrowLeft');
            }
        }

        assertEqual(addedListeners.length, 0, 'keyboard handling must not accumulate listeners on the target');
    } finally {
        hotkeyHandler.destroy();
    }
}

export function testCentralHotkeyListIncludesAllPageShortcuts() {
    assertEqual(
        HOTKEY_KEYS.join('|'),
        'ArrowLeft|ArrowRight|ArrowUp|ArrowDown|Enter|Delete|Backspace',
    );
}

export function testShouldIgnoreHotkeyEventFiltersEditableTargets() {
    const host = document.createElement('div');
    const input = document.createElement('input');
    const textarea = document.createElement('textarea');
    const select = document.createElement('select');
    const editable = document.createElement('div');
    editable.setAttribute('contenteditable', 'true');
    const nestedEditable = document.createElement('span');
    editable.append(nestedEditable);
    const button = document.createElement('button');
    host.append(input, textarea, select, editable, button);
    document.body.append(host);
    try {
        for (const [label, target] of [
            ['input', input],
            ['textarea', textarea],
            ['select', select],
            ['contenteditable', editable],
            ['nested contenteditable', nestedEditable],
        ]) {
            assertTrue(isIgnored(target, 'ArrowLeft'), `${label} should ignore page shortcuts`);
        }
        assertFalse(isIgnored(button, 'ArrowLeft'), 'regular controls should receive page shortcuts');
    } finally {
        host.remove();
    }
}

export function testShouldIgnoreHotkeyEventFiltersModifierKeys() {
    const host = document.createElement('div');
    const target = document.createElement('button');
    host.append(target);
    document.body.append(host);
    try {
        assertFalse(isIgnored(target, 'ArrowLeft'), 'plain keys should receive page shortcuts');
        for (const modifier of ['altKey', 'ctrlKey', 'metaKey', 'shiftKey']) {
            assertTrue(
                isIgnored(target, 'ArrowLeft', {[modifier]: true}),
                `${modifier} should ignore page shortcuts`,
            );
        }
    } finally {
        host.remove();
    }
}

export function testShouldIgnoreHotkeyEventFiltersModalAndDialogBlockers() {
    const host = document.createElement('div');
    const target = document.createElement('button');
    host.append(target);
    document.body.append(host);
    try {
        assertFalse(isIgnored(target, 'ArrowLeft'), 'plain targets should receive page shortcuts');
        for (const [label, createBlocker] of [
            ['modal backdrop', () => {
                const element = document.createElement('div');
                element.className = 'modal-backdrop';
                return element;
            }],
            ['open dialog', () => {
                const element = document.createElement('dialog');
                element.setAttribute('open', '');
                return element;
            }],
            ['aria-modal dialog', () => {
                const element = document.createElement('div');
                element.setAttribute('role', 'dialog');
                element.setAttribute('aria-modal', 'true');
                return element;
            }],
        ]) {
            const blocker = createBlocker();
            document.body.append(blocker);
            try {
                assertTrue(isIgnored(target, 'ArrowLeft'), `${label} should block page shortcuts`);
            } finally {
                blocker.remove();
            }
        }
        for (const [label, createNonBlocker] of [
            ['closed dialog', () => document.createElement('dialog')],
            ['non-modal dialog', () => {
                const element = document.createElement('div');
                element.setAttribute('role', 'dialog');
                element.setAttribute('aria-modal', 'false');
                return element;
            }],
        ]) {
            const element = createNonBlocker();
            document.body.append(element);
            try {
                assertFalse(
                    isIgnored(target, 'ArrowLeft'),
                    `${label} should not block page shortcuts`,
                );
            } finally {
                element.remove();
            }
        }
    } finally {
        host.remove();
    }
}

export function testShouldIgnoreHotkeyEventFiltersDefaultPreventedEvents() {
    const host = document.createElement('div');
    const target = document.createElement('button');
    host.append(target);
    document.body.append(host);
    try {
        let ignored = null;
        const listener = (event) => {
            ignored = shouldIgnoreHotkeyEvent(event);
        };
        target.addEventListener('keydown', listener);
        try {
            const event = new KeyboardEvent('keydown', {
                key: 'ArrowLeft',
                bubbles: true,
                cancelable: true,
            });
            event.preventDefault();
            target.dispatchEvent(event);
            assertTrue(event.defaultPrevented, 'the test event should be default-prevented');
            assertTrue(ignored, 'default-prevented events should ignore page shortcuts');
        } finally {
            target.removeEventListener('keydown', listener);
        }
    } finally {
        host.remove();
    }
}

export function testHotkeyHandlerDoesNotDispatchPreventedOrDialogBlockedEvents() {
    const appRoot = document.createElement('div');
    const activeView = document.createElement('section');
    const target = document.createElement('button');
    activeView.append(target);
    appRoot.append(activeView);
    document.body.append(appRoot);

    let handled = 0;
    const unregister = registerViewHotkeys(activeView, {
        ArrowLeft(event) {
            handled++;
            event.preventDefault();
        },
    });
    const hotkeyHandler = createHotkeyHandler(appRoot, () => activeView);
    const preventDefault = (event) => event.preventDefault();
    target.addEventListener('keydown', preventDefault);
    const dialog = document.createElement('dialog');
    dialog.setAttribute('open', '');

    try {
        const prevented = pressKey(target, 'keydown', 'ArrowLeft');
        assertTrue(prevented.defaultPrevented, 'the target listener should handle the event');
        assertEqual(handled, 0, 'prevented events must not reach view hotkeys');

        target.removeEventListener('keydown', preventDefault);
        document.body.append(dialog);
        const blocked = pressKey(target, 'keydown', 'ArrowLeft');
        assertFalse(blocked.defaultPrevented, 'open dialogs should block view hotkeys');
        assertEqual(handled, 0, 'open dialogs must not reach view hotkeys');

        dialog.remove();
        const allowed = pressKey(target, 'keydown', 'ArrowLeft');
        assertTrue(allowed.defaultPrevented, 'shortcuts should resume once the dialog closes');
        assertEqual(handled, 1);
    } finally {
        hotkeyHandler.destroy();
        unregister();
        dialog.remove();
        appRoot.remove();
    }
}
