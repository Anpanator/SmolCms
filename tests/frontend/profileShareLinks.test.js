import {
    assertDeepEqual,
    assertEqual,
    assertFalse,
    assertNotEqual,
    assertTrue,
    settle,
} from './assert.js';
import {
    assertInertAttributes,
    assertNoMarkup,
    deferred,
    mockFetch,
    sessionResponse,
    shareLinksResponse,
    submitForm,
    testUser,
    useFetch,
} from './mocks.js';
import {createSession} from '../../public/js/session.js';
import {createProfileView} from '../../public/js/views/profile.js';
import {RoutePath} from '../../public/js/routes.js';
import {absoluteShareLinkUrl} from '../../public/js/shareLinks.js';

const TOKEN_ONE = `${'a'.repeat(32)}.${'b'.repeat(64)}`;
const TOKEN_TWO = `${'c'.repeat(32)}.${'d'.repeat(64)}`;
const DEFAULT_PROFILE = {
    approvedTagSuggestions: 3,
    recentUploads: [],
    hasApiKey: false,
};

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

async function mountProfile({
    user = testUser(),
    profile = {status: 200, body: DEFAULT_PROFILE},
    profileHandler = null,
    shareLinks = shareLinksResponse(),
    shareLinksHandler = null,
    deleteHandler = null,
    apiKeyHandler = null,
    settingsHandler = null,
    signal = null,
} = {}) {
    const fetchMock = mockFetch((url, options = {}) => {
        const method = options.method ?? 'GET';
        if (url === RoutePath.API_SESSION) {
            return sessionResponse(user);
        }
        if (url === RoutePath.API_PROFILE && method === 'GET') {
            return profileHandler !== null ? profileHandler(options) : profile;
        }
        if (url === RoutePath.API_SHARE_LINKS && method === 'GET') {
            return shareLinksHandler !== null ? shareLinksHandler(options) : shareLinks;
        }
        if (url === RoutePath.API_PROFILE_WEBAUTHN && method === 'GET') {
            return {status: 200, body: {credentials: []}};
        }
        if (url.startsWith(`${RoutePath.API_SHARE_LINKS}/`) && method === 'DELETE') {
            const id = Number(url.slice(`${RoutePath.API_SHARE_LINKS}/`.length));
            return deleteHandler !== null ? deleteHandler(id, options) : {status: 204, body: null};
        }
        if (url === RoutePath.API_PROFILE_API_KEY_POST && method === 'POST') {
            return apiKeyHandler !== null
                ? apiKeyHandler(options)
                : {status: 201, body: {apiKey: 'generated-secret-key'}};
        }
        if (url === RoutePath.API_PROFILE_API_KEY_DELETE && method === 'DELETE') {
            return {status: 204, body: null};
        }
        if (url === RoutePath.SETTINGS_POST && method === 'POST') {
            return settingsHandler !== null ? settingsHandler(options) : {status: 200, body: {user}};
        }
        throw new Error(`unexpected fetch of ${method} ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    const view = createProfileView({session, signal, navigate: () => {}});
    return {
        view,
        session,
        fetchMock,
        restore() {
            session.dispose();
            restoreFetch();
        },
    };
}

function shareSection(view) {
    const section = view.querySelector('.profile-share-links');
    assertTrue(section !== null, 'expected the share links section');
    return section;
}

function shareStatus(section) {
    return section.querySelector('.profile-share-links-status');
}

function shareEmpty(section) {
    return section.querySelector('.profile-share-links-empty');
}

function shareError(section) {
    return section.querySelector('.profile-share-links-load-error');
}

function shareErrorText(section) {
    return section.querySelector('.profile-share-links-load-error-text');
}

function shareRetryButton(section) {
    return section.querySelector('.profile-share-links-retry');
}

function shareTableWrap(section) {
    return section.querySelector('.profile-share-links-table-wrap');
}

function shareMessage(section) {
    return section.querySelector('[data-share-links-feedback="action"]');
}

function shareRows(section) {
    return [...section.querySelectorAll('tbody tr[data-share-link-id]')];
}

function shareRow(section, id) {
    return section.querySelector(`tbody tr[data-share-link-id="${id}"]`);
}

function cellText(row, field) {
    return row.querySelector(`td[data-field="${field}"]`)?.textContent;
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

function shareLinkDeletePath(id) {
    return RoutePath.API_SHARE_LINK_DELETE.replace('{shareLinkId}', String(id));
}

function methodCalls(fetchMock, method) {
    return fetchMock.calls.filter((call) => (call.options.method ?? 'GET') === method);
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

export async function testAnonymousSettingsHasNoShareLinksSectionOrRequest() {
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.API_SESSION) {
            return sessionResponse(null);
        }
        throw new Error(`unexpected fetch of ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const view = createProfileView({session, navigate: () => {}});
        assertTrue(view.querySelector('.notice--warning') !== null, 'anonymous visitors keep the login notice');
        assertEqual(view.querySelector('.profile-share-links'), null, 'anonymous visitors must not see share links');
        assertEqual(
            view.querySelector('.profile-column--share-links'),
            null,
            'anonymous visitors must not get a Share links column',
        );
        await settle();
        assertEqual(fetchMock.calls.length, 1, 'anonymous settings must not request share links');
        assertEqual(fetchMock.calls[0].url, RoutePath.API_SESSION);
    } finally {
        session.dispose();
        restoreFetch();
    }
}

export async function testShareLinksSectionSitsInThirdSettingsColumn(fixture) {
    const mounted = await mountProfile();
    const {view, restore} = mounted;
    try {
        fixture.append(view);
        await settle();
        const layout = view.querySelector('.profile-layout');
        assertTrue(layout !== null, 'signed-in settings should use the profile layout');
        const columns = [...layout.children];
        assertEqual(columns.length, 3, 'settings should have three columns');
        const shareLinksColumn = columns[2];
        assertTrue(
            shareLinksColumn.classList.contains('profile-column--share-links'),
            'the third column should be the Share links column',
        );
        assertEqual(
            shareLinksColumn.querySelector('.profile-share-links'),
            shareSection(view),
            'the Share links section should live in the third column',
        );
        assertTrue(
            shareLinksColumn.getBoundingClientRect().left > columns[1].getBoundingClientRect().left,
            'the Share links column should render to the right of the Authentication column',
        );
        assertTrue(
            columns[1].classList.contains('profile-column--authentication'),
            'the second column should be Authentication',
        );
        assertTrue(columns[1].querySelector('.profile-webauthn') !== null);
    } finally {
        fixture.replaceChildren();
        restore();
    }
}

export async function testShareLinksLoadingTransitionsToEmptyState() {
    const pending = deferred();
    const mounted = await mountProfile({
        shareLinksHandler: () => pending.promise,
    });
    const {view, restore} = mounted;
    try {
        const section = shareSection(view);
        const status = shareStatus(section);
        assertEqual(section.querySelector('h2')?.textContent, 'Share links');
        assertTrue(section.querySelector('.profile-share-links-note')?.textContent.includes('delete it'));
        assertEqual(status.textContent, 'Loading share links…');
        assertFalse(status.hidden);
        assertTrue(shareEmpty(section).hidden);
        assertTrue(shareError(section).hidden);
        assertTrue(shareTableWrap(section).hidden);
        assertTrue(shareMessage(section).hidden);
        assertEqual(shareRows(section).length, 0);

        pending.resolve(shareLinksResponse([]));
        await settle();
        assertTrue(status.hidden);
        assertFalse(shareEmpty(section).hidden);
        assertEqual(shareEmpty(section).textContent, 'No active share links.');
        assertTrue(shareError(section).hidden);
        assertTrue(shareTableWrap(section).hidden);
        assertEqual(shareRows(section).length, 0);
        assertEqual(
            mounted.fetchMock.calls.filter((call) => call.url === RoutePath.API_SHARE_LINKS).length,
            1,
        );
    } finally {
        restore();
    }
}

export async function testShareLinksLoadErrorShowsRetryAndReloads() {
    let attempts = 0;
    const retryDeferred = deferred();
    const mounted = await mountProfile({
        shareLinksHandler: () => {
            attempts++;
            if (attempts === 1) {
                return {status: 500, body: null};
            }
            return retryDeferred.promise;
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = shareSection(view);
        const status = shareStatus(section);
        const error = shareError(section);
        const retry = shareRetryButton(section);
        assertEqual(attempts, 1);
        assertTrue(status.hidden);
        assertFalse(error.hidden);
        assertEqual(
            shareErrorText(section).textContent,
            'Something went wrong on the server. Please try again later.',
        );
        assertEqual(retry.textContent, 'Retry');
        assertFalse(retry.disabled);
        assertTrue(shareEmpty(section).hidden);
        assertTrue(shareTableWrap(section).hidden);

        retry.click();
        await settle(2);
        assertEqual(attempts, 2);
        assertTrue(error.hidden);
        assertFalse(status.hidden);
        assertEqual(status.textContent, 'Loading share links…');
        assertTrue(retry.disabled);
        retry.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await settle(2);
        assertEqual(attempts, 2, 'duplicate Retry clicks while loading must not send another request');

        retryDeferred.resolve(shareLinksResponse([makeShareLink({id: 21})]));
        await settle();
        assertTrue(status.hidden);
        assertTrue(error.hidden);
        assertFalse(shareTableWrap(section).hidden);
        assertDeepEqual(
            shareRows(section).map((row) => row.getAttribute('data-share-link-id')),
            ['21'],
        );
        assertEqual(
            methodCalls(fetchMock, 'GET').filter((call) => call.url === RoutePath.API_SHARE_LINKS).length,
            2,
        );
    } finally {
        restore();
    }
}

export async function testMalformedShareLinksResponseShowsErrorAndRetryRecovers() {
    let malformed = true;
    const mounted = await mountProfile({
        shareLinksHandler: () => malformed
            ? {status: 200, body: {shareLinks: 'invalid'}}
            : shareLinksResponse([makeShareLink({id: 31, name: 'Recovered'})]),
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = shareSection(view);
        assertTrue(shareStatus(section).hidden);
        assertFalse(shareError(section).hidden);
        assertEqual(shareErrorText(section).textContent, 'Something went wrong. Please try again.');
        assertEqual(shareRows(section).length, 0);
        assertTrue(shareEmpty(section).hidden);
        assertTrue(shareTableWrap(section).hidden);

        malformed = false;
        shareRetryButton(section).click();
        await settle();
        assertTrue(shareError(section).hidden);
        assertTrue(shareStatus(section).hidden);
        assertEqual(shareRows(section).length, 1);
        assertEqual(cellText(shareRow(section, 31), 'name'), 'Recovered');
    } finally {
        restore();
    }
}

export async function testShareLinksTableRendersAccessibleColumnsRowsAndTargets() {
    const secretSentinel = 'secret-signing-value-must-not-render';
    const ownerSentinel = 'owner-999-must-not-render';
    const links = [
        makeShareLink({
            id: 12,
            name: 'Family budget',
            parameters: {calculation: '1'},
            createdAt: '2026-12-29 10:00:00',
            expiresAt: '2026-12-30 10:00:00',
            permanent: false,
            lastUsedAt: null,
            useCount: 0,
            url: `/expense-calculator?calculation=1&share=${TOKEN_ONE}`,
            ownerId: ownerSentinel,
            secret: secretSentinel,
        }),
        makeShareLink({
            id: 11,
            name: null,
            parameters: {calculation: '2'},
            createdAt: '2026-12-28 09:15:00',
            expiresAt: null,
            permanent: true,
            lastUsedAt: '2026-12-29 08:30:00',
            useCount: 7,
            url: `/expense-calculator?calculation=2&share=${TOKEN_TWO}`,
        }),
        makeShareLink({
            id: 13,
            name: 'Other page',
            page: 'other_page',
            parameters: {b: '2', a: '1'},
            createdAt: '2026-12-27 12:00:00',
            expiresAt: '2027-01-01 00:00:00',
            permanent: false,
            lastUsedAt: '2026-12-29 11:00:00',
            useCount: 3,
            url: '/other-page?b=2&a=1&share=x',
        }),
        {id: 0},
        makeShareLink({id: 14, url: 'https://evil.example/share'}),
    ];
    const mounted = await mountProfile({
        shareLinks: shareLinksResponse(links),
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = shareSection(view);
        assertTrue(shareStatus(section).hidden);
        assertTrue(shareEmpty(section).hidden);
        assertTrue(shareError(section).hidden);
        assertFalse(shareTableWrap(section).hidden);

        const table = section.querySelector('table.profile-share-links-table');
        assertTrue(table !== null, 'expected the share links table');
        assertEqual(table.tagName, 'TABLE');
        assertEqual(table.getAttribute('aria-label'), 'Active share links');
        const headers = [...table.querySelectorAll('thead th')];
        assertDeepEqual(
            headers.map((header) => header.textContent),
            ['Name', 'Target', 'Created', 'Validity', 'Last used', 'Use count', 'Actions'],
        );
        for (const header of headers) {
            assertEqual(header.getAttribute('scope'), 'col', 'share-link column headers must be scoped');
        }

        const rows = shareRows(section);
        assertDeepEqual(
            rows.map((row) => row.getAttribute('data-share-link-id')),
            ['12', '11', '13'],
            'rows must preserve the server order and ignore invalid entries',
        );
        const first = shareRow(section, 12);
        assertEqual(cellText(first, 'name'), 'Family budget');
        assertEqual(cellText(first, 'target'), 'Expense Calculator / Calculation #1');
        assertEqual(cellText(first, 'created'), '2026-12-29 10:00:00');
        assertEqual(cellText(first, 'validity'), '2026-12-30 10:00:00');
        assertEqual(cellText(first, 'lastUsed'), 'Never');
        assertEqual(cellText(first, 'useCount'), '0');

        const second = shareRow(section, 11);
        assertEqual(cellText(second, 'name'), 'Unnamed');
        assertEqual(cellText(second, 'target'), 'Expense Calculator / Calculation #2');
        assertEqual(cellText(second, 'validity'), 'Permanent');
        assertEqual(cellText(second, 'lastUsed'), '2026-12-29 08:30:00');
        assertEqual(cellText(second, 'useCount'), '7');

        const third = shareRow(section, 13);
        assertEqual(cellText(third, 'name'), 'Other page');
        assertEqual(cellText(third, 'target'), 'other_page (a=1, b=2)');
        assertEqual(cellText(third, 'validity'), '2027-01-01 00:00:00');
        assertEqual(cellText(third, 'lastUsed'), '2026-12-29 11:00:00');
        assertEqual(cellText(third, 'useCount'), '3');

        for (const [row, link, displayName] of [
            [first, links[0], 'Family budget'],
            [second, links[1], 'Unnamed'],
            [third, links[2], 'Other page'],
        ]) {
            const urlInput = row.querySelector('.profile-share-links-url');
            assertEqual(urlInput?.tagName, 'INPUT');
            assertEqual(urlInput.type, 'text');
            assertTrue(urlInput.readOnly, 'share-link URLs must be selectable but read-only');
            assertEqual(urlInput.value, absoluteShareLinkUrl(link.url));
            assertEqual(urlInput.getAttribute('aria-label'), `Share link URL for ${displayName}`);
            const copy = row.querySelector('.profile-share-links-copy');
            const deleteButton = row.querySelector('.profile-share-links-delete');
            assertEqual(copy?.textContent, 'Copy');
            assertEqual(copy?.getAttribute('type'), 'button');
            assertEqual(deleteButton?.textContent, 'Delete');
            assertEqual(deleteButton?.getAttribute('type'), 'button');
            assertTrue(deleteButton?.classList.contains('button--danger'), 'Delete should use the danger style');
        }

        assertFalse(section.textContent.includes(secretSentinel), 'signing data must not render');
        assertFalse(section.textContent.includes(ownerSentinel), 'owner data must not render');
        assertFalse(section.innerHTML.includes(secretSentinel));
        assertFalse(section.innerHTML.includes(ownerSentinel));
        assertNoMarkup(section);
        assertInertAttributes(view);
    } finally {
        restore();
    }
}

export async function testHostileShareLinkValuesRenderAsText() {
    const hostileName = '<script>window.__shareLinksHostile = 1</script>'
        + '<img src=x onerror="window.__shareLinksHostile = 1">';
    const hostileCalculation = '"><svg/onload="window.__shareLinksHostile = 1">';
    const mounted = await mountProfile({
        shareLinks: shareLinksResponse([makeShareLink({
            id: 41,
            name: hostileName,
            parameters: {calculation: hostileCalculation},
        })]),
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = shareSection(view);
        const row = shareRow(section, 41);
        assertEqual(cellText(row, 'name'), hostileName);
        assertEqual(
            cellText(row, 'target'),
            `Expense Calculator / Calculation #${hostileCalculation}`,
        );
        assertNoMarkup(section);
        assertInertAttributes(view);
        assertEqual(window.__shareLinksHostile, undefined, 'hostile share-link values must not execute');
    } finally {
        delete window.__shareLinksHostile;
        restore();
    }
}

export async function testShareLinksSectionUsesThemeStylesAndHiddenRules(fixture) {
    const pending = deferred();
    const mounted = await mountProfile({
        shareLinksHandler: () => pending.promise,
    });
    const {view, restore} = mounted;
    try {
        fixture.append(view);
        const section = shareSection(view);
        const status = shareStatus(section);
        const tableWrap = shareTableWrap(section);
        const style = getComputedStyle(section);
        assertEqual(style.display, 'flex', 'the share links section should use the profile card layout');
        assertEqual(style.flexDirection, 'column');
        assertNotEqual(style.borderTopColor, 'rgba(0, 0, 0, 0)', 'the section should have a visible border');
        assertNotEqual(getComputedStyle(status).display, 'none');
        assertEqual(getComputedStyle(tableWrap).display, 'none', 'hidden table state must not take space');
        assertEqual(getComputedStyle(shareEmpty(section)).display, 'none');
        assertEqual(getComputedStyle(shareError(section)).display, 'none');

        pending.resolve(shareLinksResponse([makeShareLink({id: 51})]));
        await settle();
        assertEqual(getComputedStyle(status).display, 'none');
        assertEqual(getComputedStyle(shareEmpty(section)).display, 'none');
        assertEqual(getComputedStyle(shareError(section)).display, 'none');
        assertEqual(getComputedStyle(tableWrap).overflowX, 'auto');
        assertNotEqual(getComputedStyle(tableWrap).display, 'none');
        const table = section.querySelector('.profile-share-links-table');
        assertNotEqual(getComputedStyle(table).display, 'none');
        view.remove();
    } finally {
        restore();
    }
}

export async function testDeleteConfirmationPending204NotFoundAndEmptyTransition(fixture) {
    const pendingDelete = deferred();
    const deleteRequests = [];
    const mounted = await mountProfile({
        shareLinks: shareLinksResponse([
            makeShareLink({id: 11, name: 'First'}),
            makeShareLink({id: 12, name: 'Second'}),
        ]),
        deleteHandler: (id, options) => {
            deleteRequests.push({id, options});
            if (id === 11) {
                return pendingDelete.promise;
            }
            return {status: 404, body: null};
        },
    });
    const {view, restore} = mounted;
    try {
        fixture.append(view);
        await settle();
        const section = shareSection(view);
        assertEqual(shareRows(section).length, 2);

        shareRow(section, 11).querySelector('.profile-share-links-delete').click();
        let confirm = confirmDialog();
        assertEqual(
            confirm.dialog.querySelector('.modal-message').textContent,
            'Delete this share link? Anyone using it will lose access immediately.',
        );
        assertEqual(confirm.confirmButton.textContent, 'Delete');
        assertEqual(confirm.cancelButton.textContent, 'Keep link');
        assertTrue(shareRow(section, 11).querySelector('.profile-share-links-delete').disabled);
        assertTrue(shareRow(section, 12).querySelector('.profile-share-links-delete').disabled);
        assertEqual(deleteRequests.length, 0, 'confirmation must precede DELETE');

        confirm.cancelButton.click();
        await settle();
        assertEqual(document.querySelector('.confirm-dialog'), null);
        assertEqual(deleteRequests.length, 0, 'cancelling must not delete');
        assertFalse(shareRow(section, 11).querySelector('.profile-share-links-delete').disabled);
        assertFalse(shareRow(section, 12).querySelector('.profile-share-links-delete').disabled);

        shareRow(section, 11).querySelector('.profile-share-links-delete').click();
        confirmDialog().confirmButton.click();
        await settle(2);
        assertEqual(deleteRequests.length, 1);
        assertEqual(deleteRequests[0].id, 11);
        const pendingRow = shareRow(section, 11);
        assertTrue(pendingRow.querySelector('.profile-share-links-delete').disabled);
        assertTrue(pendingRow.querySelector('.profile-share-links-copy').disabled);
        assertEqual(pendingRow.getAttribute('aria-busy'), 'true');
        assertTrue(shareRow(section, 12).querySelector('.profile-share-links-delete').disabled);
        pendingRow.querySelector('.profile-share-links-delete')
            .dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await settle(2);
        assertEqual(document.querySelector('.confirm-dialog'), null, 'double delete must not open another confirm');
        assertEqual(deleteRequests.length, 1, 'double delete must not send another request');
        assertTrue(pendingRow.isConnected, 'row stays until delete completes');

        pendingDelete.resolve({status: 204, body: null});
        await settle(30);
        assertEqual(shareRow(section, 11), null, '204 must remove the deleted row');
        assertEqual(shareRows(section).length, 1);
        assertEqual(shareMessage(section).textContent, 'Share link deleted.');
        assertFalse(shareMessage(section).hidden);
        assertTrue(shareMessage(section).classList.contains('form-message--success'));
        assertFalse(shareRow(section, 12).querySelector('.profile-share-links-delete').disabled);
        assertFalse(shareRow(section, 12).querySelector('.profile-share-links-copy').disabled);
        const deleteCall = methodCalls(mounted.fetchMock, 'DELETE')[0];
        assertEqual(new URL(deleteCall.url, 'http://localhost').pathname, shareLinkDeletePath(11));
        assertEqual(deleteCall.options.signal, undefined);

        shareRow(section, 12).querySelector('.profile-share-links-delete').click();
        confirmDialog().confirmButton.click();
        await settle(30);
        assertEqual(deleteRequests.length, 2);
        assertEqual(deleteRequests[1].id, 12);
        assertEqual(shareRow(section, 12), null, '404 must also remove the row');
        assertEqual(shareRows(section).length, 0);
        assertTrue(shareTableWrap(section).hidden);
        assertFalse(shareEmpty(section).hidden);
        assertEqual(shareEmpty(section).textContent, 'No active share links.');
        assertEqual(shareMessage(section).textContent, 'Share link deleted.');
    } finally {
        restore();
    }
}

export async function testDeleteErrorsKeepRowAndReenableActions() {
    const attempts = [];
    let behavior = '403';
    const mounted = await mountProfile({
        shareLinks: shareLinksResponse([makeShareLink({id: 11})]),
        deleteHandler: (id) => {
            attempts.push(id);
            if (behavior === 'network') {
                throw new Error('offline');
            }
            return {status: Number(behavior), body: null};
        },
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = shareSection(view);
        for (const [mode, expectedMessage] of [
            ['403', 'You do not have permission to do that.'],
            ['500', 'Something went wrong on the server. Please try again later.'],
            ['network', 'Something went wrong. Please try again.'],
        ]) {
            behavior = mode;
            const deleteButton = shareRow(section, 11).querySelector('.profile-share-links-delete');
            assertFalse(deleteButton.disabled);
            deleteButton.click();
            confirmDialog().confirmButton.click();
            await settle(30);
            assertEqual(attempts.length, {
                403: 1,
                500: 2,
                network: 3,
            }[mode]);
            assertTrue(shareRow(section, 11) !== null, `${mode} must keep the row`);
            assertTrue(shareMessage(section).classList.contains('form-message--error'));
            assertEqual(shareMessage(section).textContent, expectedMessage);
            assertTrue(shareError(section).hidden, 'delete errors must not replace the load state with a load error');
            assertFalse(shareTableWrap(section).hidden);
            assertFalse(shareRow(section, 11).querySelector('.profile-share-links-delete').disabled);
            assertFalse(shareRow(section, 11).querySelector('.profile-share-links-copy').disabled);
            assertEqual(shareRow(section, 11).getAttribute('aria-busy'), null);
        }

        behavior = '204';
        shareRow(section, 11).querySelector('.profile-share-links-delete').click();
        confirmDialog().confirmButton.click();
        await settle(30);
        assertEqual(attempts.length, 4);
        assertEqual(shareRow(section, 11), null);
        assertFalse(shareEmpty(section).hidden);
        assertEqual(shareMessage(section).textContent, 'Share link deleted.');
        assertTrue(shareMessage(section).classList.contains('form-message--success'));
    } finally {
        restore();
    }
}

export async function testCopyFeedbackSuccessFailureAndVisibleUrl(fixture) {
    const link = makeShareLink({id: 11});
    const mounted = await mountProfile({
        shareLinks: shareLinksResponse([link]),
    });
    const {view, restore} = mounted;
    try {
        fixture.append(view);
        await settle();
        const section = shareSection(view);
        const row = shareRow(section, 11);
        const urlInput = row.querySelector('.profile-share-links-url');
        const copyButton = row.querySelector('.profile-share-links-copy');
        const expectedUrl = absoluteShareLinkUrl(link.url);

        let copiedText = null;
        await withClipboard({
            async writeText(text) {
                copiedText = text;
            },
        }, async () => {
            copyButton.click();
            await settle();
            assertEqual(copiedText, expectedUrl);
            assertEqual(shareMessage(section).textContent, 'Link copied.');
            assertTrue(shareMessage(section).classList.contains('form-message--success'));
            assertFalse(shareMessage(section).hidden);
            assertEqual(urlInput.value, expectedUrl);
            assertTrue(urlInput.isConnected, 'URL must remain visible after copying');
        });

        await withClipboard({
            async writeText() {
                throw new Error('permission denied');
            },
        }, async () => {
            copyButton.click();
            await settle();
            assertEqual(shareMessage(section).textContent, 'Could not copy link.');
            assertTrue(shareMessage(section).classList.contains('form-message--error'));
            assertFalse(shareMessage(section).hidden);
            assertEqual(urlInput.value, expectedUrl);
            assertTrue(urlInput.isConnected, 'URL must remain selectable after copy failure');
            assertTrue(urlInput.readOnly);
        });

        await withClipboard(undefined, async () => {
            copyButton.click();
            await settle();
            assertEqual(shareMessage(section).textContent, 'Could not copy link.');
            assertTrue(urlInput.isConnected);
            assertEqual(urlInput.value, expectedUrl);
        });
    } finally {
        restore();
    }
}

export async function testShareLinksFailureDoesNotBlockProfileSaveOrApiKeyActions() {
    let profileGets = 0;
    const mounted = await mountProfile({
        user: testUser({accessLevel: 400, displayName: 'Amy Pond'}),
        profileHandler: () => {
            profileGets++;
            return {
                status: 200,
                body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: false},
            };
        },
        shareLinks: {status: 500, body: null},
        settingsHandler: (options) => {
            const payload = JSON.parse(options.body);
            return {
                status: 200,
                body: {user: testUser({accessLevel: 400, displayName: payload.displayName})},
            };
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = shareSection(view);
        assertFalse(shareError(section).hidden);
        assertEqual(
            shareErrorText(section).textContent,
            'Something went wrong on the server. Please try again later.',
        );
        assertFalse(shareRetryButton(section).disabled);
        assertEqual(view.querySelector('input[name="displayName"]').value, 'Amy Pond');
        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]').value, '3');
        assertEqual(profileGets, 1);

        const generateButton = view.querySelector('.profile-api-key-generate-button');
        assertEqual(generateButton.textContent, 'Generate API key');
        assertFalse(generateButton.disabled, 'share-link failure must not disable API key controls');
        generateButton.click();
        await settle();
        assertEqual(view.querySelector('.profile-api-key-value').textContent, 'generated-secret-key');
        assertFalse(view.querySelector('.profile-api-key-output').hidden);
        assertEqual(
            view.querySelector('.profile-api-key .form-message').textContent,
            'API key generated. Copy it now; it will only be shown once.',
        );
        assertFalse(view.querySelector('.profile-api-key .form-message').hidden);

        view.querySelector('input[name="displayName"]').value = 'Rory Williams';
        await submitForm(view.querySelector('form'));
        assertEqual(profileGets, 1, 'share-link failure must not trigger a profile reload on save');
        assertEqual(
            view.querySelector('form .form-message:not([hidden])').textContent,
            'Display name updated.',
        );
        assertEqual(mounted.session.getUser()?.displayName, 'Rory Williams');
        assertTrue(view.querySelector('form .form-message').classList.contains('form-message--success'));
        assertFalse(shareError(section).hidden, 'share-link error remains independent of profile actions');
        assertEqual(
            methodCalls(fetchMock, 'POST').filter((call) => call.url === RoutePath.SETTINGS_POST).length,
            1,
        );
        assertEqual(
            methodCalls(fetchMock, 'POST').filter((call) => call.url === RoutePath.API_PROFILE_API_KEY_POST).length,
            1,
        );
    } finally {
        restore();
    }
}

export async function testAbortWhileShareLinksLoadPendingIgnoresStaleResponse() {
    const controller = new AbortController();
    const loadDeferred = deferred();
    let seenSignal = null;
    const mounted = await mountProfile({
        signal: controller.signal,
        shareLinksHandler: (options) => {
            seenSignal = options.signal;
            return new Promise((resolve, reject) => {
                options.signal?.addEventListener('abort', () => {
                    reject(new DOMException('The operation was aborted.', 'AbortError'));
                });
                void loadDeferred.promise.then(resolve, reject);
            });
        },
    });
    const {view, restore} = mounted;
    try {
        assertEqual(seenSignal, controller.signal, 'share-link reads must forward the view signal');
        const section = shareSection(view);
        assertFalse(shareStatus(section).hidden);

        controller.abort();
        await settle();
        loadDeferred.resolve(shareLinksResponse([makeShareLink({id: 61})]));
        await settle();
        assertEqual(shareRows(section).length, 0, 'stale response after abort must not render rows');
        assertTrue(shareError(section).hidden);
        assertTrue(shareEmpty(section).hidden);
        assertTrue(shareTableWrap(section).hidden);
        assertTrue(shareMessage(section).hidden);
    } finally {
        restore();
    }
}

export async function testAbortClosesDeleteConfirmationAndIgnoresPendingDelete() {
    const confirmController = new AbortController();
    const confirmDeletes = [];
    const confirmationMount = await mountProfile({
        signal: confirmController.signal,
        shareLinks: shareLinksResponse([makeShareLink({id: 11})]),
        deleteHandler: (id, options) => {
            confirmDeletes.push({id, options});
            return {status: 204, body: null};
        },
    });
    try {
        await settle();
        const section = shareSection(confirmationMount.view);
        shareRow(section, 11).querySelector('.profile-share-links-delete').click();
        confirmDialog();
        assertTrue(document.querySelector('.modal-backdrop') !== null);
        confirmController.abort();
        await settle();
        assertEqual(document.querySelector('.confirm-dialog'), null, 'abort must close the confirmation dialog');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertEqual(confirmDeletes.length, 0, 'aborted confirmation must not send DELETE');
    } finally {
        confirmationMount.restore();
    }

    const deleteController = new AbortController();
    const pendingDelete = deferred();
    const deleteRequests = [];
    const deleteMount = await mountProfile({
        signal: deleteController.signal,
        shareLinks: shareLinksResponse([makeShareLink({id: 11})]),
        deleteHandler: (id, options) => {
            deleteRequests.push({id, options});
            return pendingDelete.promise;
        },
    });
    try {
        await settle();
        const section = shareSection(deleteMount.view);
        shareRow(section, 11).querySelector('.profile-share-links-delete').click();
        confirmDialog().confirmButton.click();
        await settle(2);
        assertEqual(deleteRequests.length, 1);
        assertEqual(deleteRequests[0].id, 11);
        assertEqual(deleteRequests[0].options.signal, deleteController.signal);
        assertTrue(shareRow(section, 11).querySelector('.profile-share-links-delete').disabled);

        deleteController.abort();
        await settle();
        pendingDelete.resolve({status: 204, body: null});
        await settle(30);
        assertTrue(shareRow(section, 11) !== null, 'stale delete response must not remove the row');
        assertTrue(shareMessage(section).hidden, 'stale delete response must not show feedback');
        assertTrue(shareEmpty(section).hidden, 'stale delete response must not show the empty state');
    } finally {
        deleteMount.restore();
    }
}
