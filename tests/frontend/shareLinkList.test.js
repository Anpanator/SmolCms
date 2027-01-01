import {
    assertDeepEqual,
    assertEqual,
    assertFalse,
    assertTrue,
    settle,
} from './assert.js';
import {
    deferred,
    mockFetch,
    shareLinksResponse,
    useFetch,
} from './mocks.js';
import {RoutePath} from '../../public/js/routes.js';
import {
    absoluteShareLinkUrl,
} from '../../public/js/shareLinks.js';
import {
    createShareLinkActionButtons,
    createShareLinkListManager,
    createShareLinkUrlInput,
    SHARE_LINK_LOADING_MESSAGE,
} from '../../public/js/shareLinkList.js';

const TOKEN_ONE = `${'a'.repeat(32)}.${'b'.repeat(64)}`;
const TOKEN_TWO = `${'c'.repeat(32)}.${'d'.repeat(64)}`;

function makeShareLink(overrides = {}) {
    return {
        id: 11,
        publicId: 'a'.repeat(32),
        page: 'expense_calculator',
        parameters: {calculation: '1'},
        name: 'Family budget',
        createdAt: '2026-12-29 10:00:00',
        expiresAt: '2026-12-30 10:00:00',
        permanent: false,
        lastUsedAt: null,
        useCount: 0,
        url: `/expense-calculator?calculation=1&share=${TOKEN_ONE}`,
        ...overrides,
    };
}

function requestPath(call) {
    return new URL(call.url, 'http://localhost').pathname;
}

function shareLinkDeletePath(id) {
    return RoutePath.API_SHARE_LINK_DELETE.replace('{shareLinkId}', String(id));
}

function confirmDialog() {
    const dialog = document.querySelector('.confirm-dialog');
    assertTrue(dialog !== null, 'expected the delete confirmation dialog');
    const buttons = [...dialog.querySelectorAll('.modal-actions button')];
    const cancelButton = buttons.find((button) => button.classList.contains('modal-cancel'));
    const confirmButton = buttons.find((button) => button.classList.contains('button--primary'));
    assertTrue(cancelButton !== undefined && confirmButton !== undefined, 'expected confirm actions');
    return {dialog, cancelButton, confirmButton};
}

function mountManager(handler, options = {}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const events = {
        loading: [],
        links: [],
        empty: 0,
        errors: [],
        feedback: [],
        clearFeedback: 0,
        busy: [],
    };
    const manager = createShareLinkListManager({
        onLoading: (text) => events.loading.push(text),
        onLinks: (links) => events.links.push(links),
        onEmpty: () => {
            events.empty++;
        },
        onLoadError: (message) => events.errors.push(message),
        onFeedback: (message, kind) => events.feedback.push({message, kind}),
        onClearFeedback: () => {
            events.clearFeedback++;
        },
        onBusyChange: (state) => events.busy.push(state),
        ...options,
    });
    return {
        manager,
        events,
        fetchMock,
        restore() {
            manager.dispose();
            restoreFetch();
        },
    };
}

async function withClipboard(value, callback) {
    const descriptor = Object.getOwnPropertyDescriptor(navigator, 'clipboard');
    try {
        Object.defineProperty(navigator, 'clipboard', {configurable: true, value});
        return await callback();
    } finally {
        if (descriptor === undefined) {
            delete navigator.clipboard;
        } else {
            Object.defineProperty(navigator, 'clipboard', descriptor);
        }
    }
}

export async function testManagerLoadsFiltersAndRendersCurrentList() {
    const links = [
        makeShareLink({id: 11, name: 'Match'}),
        makeShareLink({id: 12, parameters: {calculation: '2'}}),
        makeShareLink({id: 13, page: 'other_page', parameters: {key: 'value'}}),
    ];
    const controller = new AbortController();
    const mounted = mountManager(
        () => shareLinksResponse(links),
        {
            signal: controller.signal,
            filter: (link) => link.page === 'expense_calculator'
                && link.parameters.calculation === '1',
        },
    );
    try {
        await mounted.manager.load();
        assertEqual(mounted.fetchMock.calls.length, 1);
        assertEqual(requestPath(mounted.fetchMock.calls[0]), RoutePath.API_SHARE_LINKS);
        assertEqual(mounted.fetchMock.calls[0].options.signal, controller.signal);
        assertDeepEqual(mounted.events.loading, [SHARE_LINK_LOADING_MESSAGE]);
        assertEqual(mounted.events.empty, 0);
        assertDeepEqual(mounted.events.errors, []);
        assertDeepEqual(mounted.events.links.at(-1).map((link) => link.id), [11]);
        assertDeepEqual(mounted.events.busy.at(-1), {
            busy: false,
            confirmingDelete: false,
            deletingId: null,
        });
    } finally {
        mounted.restore();
    }

    const emptyMounted = mountManager(
        () => shareLinksResponse(links),
        {filter: () => false},
    );
    try {
        await emptyMounted.manager.load();
        assertEqual(emptyMounted.events.links.length, 0);
        assertEqual(emptyMounted.events.empty, 1);
    } finally {
        emptyMounted.restore();
    }
}

export async function testManagerBlocksDuplicateLoadsUnlessForced() {
    const first = deferred();
    const second = deferred();
    let calls = 0;
    const mounted = mountManager(() => {
        calls++;
        return calls === 1 ? first.promise : second.promise;
    });
    try {
        const firstLoad = mounted.manager.load();
        await mounted.manager.load();
        assertEqual(calls, 1, 'a duplicate load while pending must not send another request');
        assertEqual(mounted.events.loading.length, 1);

        const forcedLoad = mounted.manager.load({force: true});
        assertEqual(calls, 2);
        assertEqual(mounted.events.loading.length, 2);
        second.resolve(shareLinksResponse([makeShareLink({id: 2, name: 'Fresh'})]));
        await forcedLoad;
        assertDeepEqual(mounted.events.links.at(-1).map((link) => link.id), [2]);

        first.resolve(shareLinksResponse([makeShareLink({id: 1, name: 'Stale'})]));
        await firstLoad;
        await settle();
        assertDeepEqual(
            mounted.events.links.at(-1).map((link) => link.id),
            [2],
            'a superseded load must not render its stale response',
        );
        assertEqual(mounted.events.errors.length, 0);
    } finally {
        mounted.restore();
    }
}

export async function testManagerAddLinkFiltersPrependsDedupesAndSupersedesPendingLoad() {
    const listDeferred = deferred();
    const mounted = mountManager(
        () => listDeferred.promise,
        {
            filter: (link) => link.page === 'expense_calculator'
                && link.parameters.calculation === '1',
        },
    );
    try {
        const pendingLoad = mounted.manager.load();
        assertTrue(mounted.manager.addLink(makeShareLink({id: 99, name: 'Created first'})));
        assertDeepEqual(mounted.events.links.at(-1).map((link) => link.id), [99]);

        assertFalse(
            mounted.manager.addLink(makeShareLink({id: 100, parameters: {calculation: '2'}})),
            'links outside the surface filter must not be added',
        );
        assertTrue(mounted.manager.addLink(makeShareLink({id: 99, name: 'Renamed'})));
        assertDeepEqual(
            mounted.events.links.at(-1).map((link) => [link.id, link.name]),
            [[99, 'Renamed']],
            'adding an existing id must replace it instead of duplicating the row',
        );

        listDeferred.resolve(shareLinksResponse([makeShareLink({id: 11, name: 'Stale'})]));
        await pendingLoad;
        await settle();
        assertDeepEqual(
            mounted.events.links.at(-1).map((link) => link.id),
            [99],
            'the pending response superseded by addLink must be ignored',
        );
        assertEqual(mounted.events.empty, 0);
        assertEqual(mounted.events.errors.length, 0);
    } finally {
        mounted.restore();
    }
}

export async function testManagerMapsLoadErrors() {
    let mode = 'server';
    const mounted = mountManager(() => {
        if (mode === 'server') {
            return {status: 500, body: null};
        }
        return {status: 200, body: {shareLinks: 'invalid'}};
    });
    try {
        await mounted.manager.load();
        assertDeepEqual(mounted.events.errors, [
            'Something went wrong on the server. Please try again later.',
        ]);

        mode = 'malformed';
        await mounted.manager.load();
        assertDeepEqual(mounted.events.errors, [
            'Something went wrong on the server. Please try again later.',
            'Something went wrong. Please try again.',
        ]);
        assertEqual(mounted.events.links.length, 0);
    } finally {
        mounted.restore();
    }
}

export async function testManagerCopyFeedbackAndDisposedCopiesAreIgnored() {
    const link = makeShareLink({id: 11});
    const mounted = mountManager(() => shareLinksResponse([link]));
    try {
        await mounted.manager.load();
        let copiedText = null;
        await withClipboard({
            async writeText(text) {
                copiedText = text;
            },
        }, async () => {
            await mounted.manager.copyLink(link);
        });
        assertEqual(copiedText, absoluteShareLinkUrl(link.url));
        assertDeepEqual(mounted.events.feedback.at(-1), {message: 'Link copied.', kind: 'success'});

        await withClipboard({
            async writeText() {
                throw new Error('permission denied');
            },
        }, async () => {
            await mounted.manager.copyLink(link);
        });
        assertDeepEqual(mounted.events.feedback.at(-1), {message: 'Could not copy link.', kind: 'error'});

        const feedbackCount = mounted.events.feedback.length;
        mounted.manager.dispose();
        await mounted.manager.copyLink(link);
        assertEqual(mounted.events.feedback.length, feedbackCount, 'disposed controllers must ignore copies');
    } finally {
        mounted.restore();
    }
}

export async function testManagerDeleteConfirmationCancelPendingAndNotFoundRemoval() {
    const pendingDelete = deferred();
    const deletes = [];
    const mounted = mountManager((url, options = {}) => {
        if ((options.method ?? 'GET') === 'DELETE') {
            const id = Number(url.slice(url.lastIndexOf('/') + 1));
            deletes.push({id, options});
            if (id === 11) {
                return pendingDelete.promise;
            }
            return {status: 404, body: null};
        }
        return shareLinksResponse([
            makeShareLink({id: 11, name: 'First'}),
            makeShareLink({id: 12, name: 'Second'}),
        ]);
    });
    try {
        await mounted.manager.load();

        const cancelledDelete = mounted.manager.confirmAndDelete(makeShareLink({id: 11}));
        await settle();
        const confirm = confirmDialog();
        assertEqual(
            confirm.dialog.querySelector('.modal-message').textContent,
            'Delete this share link? Anyone using it will lose access immediately.',
        );
        assertEqual(confirm.confirmButton.textContent, 'Delete');
        assertEqual(confirm.cancelButton.textContent, 'Keep link');
        assertDeepEqual(mounted.events.busy.at(-1), {
            busy: true,
            confirmingDelete: true,
            deletingId: null,
        });
        assertEqual(deletes.length, 0, 'confirmation must precede DELETE');
        confirm.cancelButton.click();
        await cancelledDelete;
        assertEqual(document.querySelector('.confirm-dialog'), null);
        assertEqual(deletes.length, 0, 'cancelling must not delete');
        assertFalse(mounted.events.busy.at(-1).busy);
        assertDeepEqual(mounted.events.links.at(-1).map((link) => link.id), [11, 12]);

        const firstDelete = mounted.manager.confirmAndDelete(makeShareLink({id: 11}));
        await settle();
        confirmDialog().confirmButton.click();
        await settle();
        assertEqual(deletes.length, 1);
        assertEqual(deletes[0].id, 11);
        assertDeepEqual(mounted.events.busy.at(-1), {
            busy: true,
            confirmingDelete: false,
            deletingId: 11,
        });
        const feedbackCount = mounted.events.feedback.length;
        await mounted.manager.copyLink(makeShareLink({id: 11}));
        assertEqual(mounted.events.feedback.length, feedbackCount, 'copy must be ignored for a pending delete');
        assertTrue(mounted.events.clearFeedback >= 1);

        pendingDelete.resolve({status: 204, body: null});
        await firstDelete;
        assertDeepEqual(mounted.events.links.at(-1).map((link) => link.id), [12]);
        assertDeepEqual(mounted.events.feedback.at(-1), {message: 'Share link deleted.', kind: 'success'});
        assertFalse(mounted.events.busy.at(-1).busy);

        const notFoundDelete = mounted.manager.confirmAndDelete(makeShareLink({id: 12}));
        await settle();
        confirmDialog().confirmButton.click();
        await notFoundDelete;
        assertEqual(deletes.length, 2);
        assertEqual(deletes[1].id, 12);
        assertEqual(mounted.events.empty, 1, 'removing the last link must show the empty state');
        assertDeepEqual(mounted.events.feedback.at(-1), {message: 'Share link deleted.', kind: 'success'});

        const deletePaths = mounted.fetchMock.calls
            .filter((call) => (call.options.method ?? 'GET') === 'DELETE')
            .map((call) => new URL(call.url, 'http://localhost').pathname);
        assertDeepEqual(deletePaths, [shareLinkDeletePath(11), shareLinkDeletePath(12)]);
    } finally {
        mounted.restore();
    }
}

export async function testManagerDeleteErrorsKeepLinksAndExternalBusyBlocksConfirmation() {
    let externalBusy = false;
    const deletes = [];
    const mounted = mountManager((url, options = {}) => {
        if ((options.method ?? 'GET') === 'DELETE') {
            deletes.push(url);
            return {status: 403, body: null};
        }
        return shareLinksResponse([makeShareLink({id: 11})]);
    }, {
        isExternallyBusy: () => externalBusy,
    });
    try {
        await mounted.manager.load();
        externalBusy = true;
        mounted.manager.refreshBusyState();
        assertDeepEqual(mounted.events.busy.at(-1), {
            busy: true,
            confirmingDelete: false,
            deletingId: null,
        });
        await mounted.manager.confirmAndDelete(makeShareLink({id: 11}));
        assertEqual(document.querySelector('.confirm-dialog'), null, 'external busy must block confirmation');
        assertEqual(deletes.length, 0);

        externalBusy = false;
        mounted.manager.refreshBusyState();
        assertFalse(mounted.events.busy.at(-1).busy);
        const failingDelete = mounted.manager.confirmAndDelete(makeShareLink({id: 11}));
        await settle();
        confirmDialog().confirmButton.click();
        await failingDelete;
        assertEqual(deletes.length, 1);
        assertDeepEqual(mounted.events.feedback.at(-1), {
            message: 'You do not have permission to do that.',
            kind: 'error',
        });
        assertDeepEqual(mounted.events.links.at(-1).map((link) => link.id), [11]);
        assertFalse(mounted.events.busy.at(-1).busy);
    } finally {
        mounted.restore();
    }
}

export async function testManagerAbortAndDisposeCloseConfirmationAndIgnorePendingDelete() {
    const controller = new AbortController();
    const pendingDelete = deferred();
    const deletes = [];
    const mounted = mountManager((url, options = {}) => {
        if ((options.method ?? 'GET') === 'DELETE') {
            deletes.push(options);
            return pendingDelete.promise;
        }
        return shareLinksResponse([makeShareLink({id: 11})]);
    }, {signal: controller.signal});
    try {
        await mounted.manager.load();
        const deletePromise = mounted.manager.confirmAndDelete(makeShareLink({id: 11}));
        await settle();
        confirmDialog().confirmButton.click();
        await settle();
        assertEqual(deletes.length, 1);
        assertEqual(deletes[0].signal, controller.signal, 'deletes must forward the list signal');

        controller.abort();
        await settle();
        assertTrue(mounted.manager.isInactive());
        pendingDelete.resolve({status: 204, body: null});
        await deletePromise;
        assertDeepEqual(
            mounted.events.links.at(-1).map((link) => link.id),
            [11],
            'an aborted delete must not remove the row',
        );
        assertEqual(mounted.events.feedback.length, 0, 'an aborted delete must not show feedback');
        assertEqual(mounted.events.empty, 0);
    } finally {
        mounted.restore();
    }

    const disposeMounted = mountManager(() => shareLinksResponse([makeShareLink({id: 11})]));
    try {
        await disposeMounted.manager.load();
        const pendingConfirm = disposeMounted.manager.confirmAndDelete(makeShareLink({id: 11}));
        await settle();
        assertTrue(document.querySelector('.confirm-dialog') !== null);
        disposeMounted.manager.dispose();
        await pendingConfirm;
        await settle();
        assertEqual(document.querySelector('.confirm-dialog'), null, 'dispose must close the confirmation dialog');
        assertTrue(disposeMounted.manager.isInactive());
        assertEqual(disposeMounted.events.clearFeedback, 0, 'disposing during confirmation must not start a delete');
    } finally {
        disposeMounted.restore();
    }
}

export function testShareLinkUrlInputAndActionButtonsHelpers() {
    const link = makeShareLink({id: 7, name: null});
    const urlInput = createShareLinkUrlInput(link, 'field-input share-link-url');
    assertEqual(urlInput.tagName, 'INPUT');
    assertEqual(urlInput.className, 'field-input share-link-url');
    assertEqual(urlInput.type, 'text');
    assertTrue(urlInput.readOnly);
    assertEqual(urlInput.value, absoluteShareLinkUrl(link.url));
    assertEqual(urlInput.getAttribute('aria-label'), 'Share link URL for Unnamed');
    assertEqual(urlInput.getAttribute('data-share-link-id'), '7');

    const calls = [];
    const stubManager = {
        async copyLink(entry) {
            calls.push(['copy', entry.id]);
        },
        async confirmAndDelete(entry) {
            calls.push(['delete', entry.id]);
        },
    };
    const {copyButton, deleteButton} = createShareLinkActionButtons(link, stubManager, {
        copyClassName: 'button copy-class',
        deleteClassName: 'button button--danger delete-class',
    });
    assertEqual(copyButton.textContent, 'Copy');
    assertEqual(copyButton.className, 'button copy-class');
    assertEqual(copyButton.getAttribute('data-share-link-id'), '7');
    assertEqual(deleteButton.textContent, 'Delete');
    assertEqual(deleteButton.className, 'button button--danger delete-class');
    assertEqual(deleteButton.getAttribute('data-share-link-id'), '7');
    copyButton.click();
    deleteButton.click();
    assertDeepEqual(calls, [['copy', 7], ['delete', 7]]);
}
