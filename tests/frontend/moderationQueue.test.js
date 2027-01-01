import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {ApiError} from '../../public/js/api.js';
import {createModerationQueue} from '../../public/js/moderationQueue.js';

function createQueue({fetchQueue, fetchDetails, submitAction, callbacks = {}, options = {}}) {
    const selected = [];
    const rendered = [];
    const details = [];
    const actions = [];
    const queue = createModerationQueue({
        fetchQueue,
        fetchDetails,
        submitAction: async (action, item) => {
            actions.push([action, item.id]);
            return submitAction?.(action, item);
        },
        renderQueue: (state) => rendered.push(state.items.map((item) => item.id)),
        onSelect: (item) => selected.push(item.id),
        onDetailsLoaded: (item, detail) => details.push([item.id, detail]),
        onDetailsLoading: (item) => callbacks.onDetailsLoading?.(item),
        onDetailsUnavailable: callbacks.onDetailsUnavailable,
        onDetailsError: callbacks.onDetailsError,
        onActionSuccess: callbacks.onActionSuccess,
        onActionError: callbacks.onActionError,
        onEmpty: callbacks.onEmpty,
        setActionsDisabled: callbacks.setActionsDisabled,
        shouldEvictDetails: options.shouldEvictDetails,
        ...options,
    });
    return {queue, selected, rendered, details, actions};
}

export async function testModerationQueueIgnoresStaleDetailsAndCachesCurrentDetails() {
    const requests = [];
    const {queue, details} = createQueue({
        fetchQueue: async () => [{id: 7}, {id: 3}],
        fetchDetails: (item) => new Promise((resolve) => requests.push({id: item.id, resolve})),
        submitAction: async () => {},
    });
    await queue.load();
    queue.select(1);
    requests[1].resolve({downloadSrc: '/3'});
    await settle();
    requests[0].resolve({downloadSrc: '/7'});
    await settle();

    assertEqual(details.length, 1);
    assertEqual(details[0][0], 3);
    assertEqual(queue.getCachedDetails(3)?.downloadSrc, '/3');
    assertEqual(queue.getCachedDetails(7), undefined);
}

export async function testModerationQueueKeyboardSelectionAndActionsShareState() {
    const disabledStates = [];
    const {queue, selected, rendered, actions} = createQueue({
        fetchQueue: async () => [{id: 7}, {id: 3}],
        fetchDetails: async (item) => ({downloadSrc: `/${item.id}`}),
        submitAction: async () => {},
        callbacks: {setActionsDisabled: (disabled) => disabledStates.push(disabled)},
    });
    await queue.load();
    const target = document.createElement('section');
    target.addEventListener('keydown', queue.handleKeyboard);
    const next = new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true, cancelable: true});
    target.dispatchEvent(next);
    await settle();
    assertTrue(next.defaultPrevented);
    assertEqual(selected.join('|'), '7|3');
    assertEqual(queue.getActiveIndex(), 1);

    const approve = new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
    target.dispatchEvent(approve);
    await settle();
    assertTrue(approve.defaultPrevented);
    assertEqual(actions.at(-1).join('|'), 'approve|3');
    assertEqual(queue.getItems().map((item) => item.id).join('|'), '7');
    assertEqual(rendered.at(-1).join('|'), '7');
    assertTrue(disabledStates.includes(true));
}

export async function testModerationQueueKeyboardUsesSharedHotkeyFiltering() {
    const {queue, selected, actions} = createQueue({
        fetchQueue: async () => [{id: 7}, {id: 3}],
        fetchDetails: async (item) => ({downloadSrc: `/${item.id}`}),
        submitAction: async () => {},
    });
    await queue.load();
    assertEqual(selected.join('|'), '7');

    const target = document.createElement('section');
    const input = document.createElement('input');
    target.append(input);
    document.body.append(target);
    target.addEventListener('keydown', queue.handleKeyboard);
    const press = (dispatchTarget, key, options = {}) => {
        const event = new KeyboardEvent('keydown', {
            key,
            bubbles: true,
            cancelable: true,
            ...options,
        });
        dispatchTarget.dispatchEvent(event);
        return event;
    };
    const blockers = [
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
    ];
    try {
        assertFalse(press(input, 'ArrowDown').defaultPrevented, 'editable targets should keep native behavior');
        assertFalse(
            press(target, 'ArrowDown', {altKey: true}).defaultPrevented,
            'modified keys should not navigate',
        );
        const prevented = new KeyboardEvent('keydown', {
            key: 'ArrowDown',
            bubbles: true,
            cancelable: true,
        });
        prevented.preventDefault();
        target.dispatchEvent(prevented);
        for (const [label, createBlocker] of blockers) {
            const blocker = createBlocker();
            document.body.append(blocker);
            try {
                assertFalse(
                    press(target, 'ArrowDown').defaultPrevented,
                    `${label} should suppress queue shortcuts`,
                );
            } finally {
                blocker.remove();
            }
        }
        assertEqual(selected.join('|'), '7', 'blocked keys must not change the selection');
        assertEqual(actions.length, 0, 'blocked keys must not submit actions');

        const resumed = press(target, 'ArrowDown');
        assertTrue(resumed.defaultPrevented, 'queue shortcuts should resume after blockers close');
        assertEqual(selected.join('|'), '7|3');
    } finally {
        target.remove();
    }
}

export async function testModerationQueueActionErrorsRefreshUnlessForbiddenOrUnauthenticated() {
    for (const status of [401, 403]) {
        let queueLoads = 0;
        const errorMessages = [];
        const {queue} = createQueue({
            fetchQueue: async () => {
                queueLoads++;
                return [{id: 7}];
            },
            fetchDetails: async () => null,
            submitAction: async () => {
                throw new ApiError(status, null);
            },
            callbacks: {onActionError: (error) => errorMessages.push(error.status)},
        });
        await queue.load();
        await queue.act('approve');
        assertEqual(queueLoads, 1, `${status} should not reload the queue`);
        assertEqual(errorMessages[0], status);
    }
}

export async function testModerationQueuePassesSignalAndSuppressesAbortedQueueErrors() {
    const controller = new AbortController();
    let receivedSignal = null;
    const queueErrors = [];
    const {queue, rendered} = createQueue({
        fetchQueue: (options = {}) => {
            receivedSignal = options.signal;
            return new Promise((_resolve, reject) => {
                options.signal?.addEventListener('abort', () => {
                    reject(new DOMException('The operation was aborted.', 'AbortError'));
                });
            });
        },
        fetchDetails: async () => null,
        submitAction: async () => {},
        options: {
            signal: controller.signal,
            onQueueError: (error) => queueErrors.push(error),
        },
    });

    const pending = queue.load();
    assertEqual(receivedSignal, controller.signal, 'fetchQueue should receive the component signal');
    controller.abort();
    await pending;

    assertEqual(rendered.length, 0, 'an aborted queue load must not render');
    assertEqual(queueErrors.length, 0, 'an aborted queue load must not report an error');
}

export async function testModerationQueuePassesSignalAndSuppressesAbortedDetailErrors() {
    const controller = new AbortController();
    let detailsSignal = null;
    const detailsErrors = [];
    const {queue, details} = createQueue({
        fetchQueue: async () => [{id: 7}],
        fetchDetails: (_item, _imageId, options = {}) => {
            detailsSignal = options.signal;
            return new Promise((_resolve, reject) => {
                options.signal?.addEventListener('abort', () => {
                    reject(new DOMException('The operation was aborted.', 'AbortError'));
                });
            });
        },
        submitAction: async () => {},
        callbacks: {onDetailsError: (error) => detailsErrors.push(error)},
        options: {signal: controller.signal},
    });

    await queue.load();
    assertEqual(detailsSignal, controller.signal, 'fetchDetails should receive the component signal');
    controller.abort();
    await settle();

    assertEqual(details.length, 0, 'an aborted detail load must not apply stale details');
    assertEqual(detailsErrors.length, 0, 'an aborted detail load must not report an error');
}
