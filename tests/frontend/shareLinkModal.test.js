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
    submitForm,
    testUser,
    useFetch,
} from './mocks.js';
import {createExpenseCalculatorView} from '../../public/js/views/expenseCalculator.js';
import {openShareLinkModal} from '../../public/js/expenseCalculator/shareLinkModal.js';
import {RoutePath} from '../../public/js/routes.js';
import {LIMITS} from '../../public/js/validation.js';
import {absoluteShareLinkUrl} from '../../public/js/shareLinks.js';

const HOUSEHOLD = {id: 1, title: 'Household', currency: 'EUR', created: '2026-01-01 00:00:00'};
const TRAVEL = {id: 2, title: 'Travel', currency: 'EUR', created: '2026-01-02 00:00:00'};
const CALCULATIONS = [HOUSEHOLD, TRAVEL];
const ZERO_TOTALS = Object.freeze({incomeCents: 0, expenseCents: 0, netCents: 0});
const NOW_DEC_2026 = () => new Date(2026, 11, 29, 12, 0, 0, 0);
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

function detailPath(id) {
    return RoutePath.API_EXPENSE_CALCULATION.replace('{calculationId}', String(id));
}

function summaryPath(id) {
    return RoutePath.API_EXPENSE_CALCULATION_SUMMARY.replace('{calculationId}', String(id));
}

function shareLinkPath(id) {
    return RoutePath.API_SHARE_LINK_DELETE.replace('{shareLinkId}', String(id));
}

function emptySummary(params) {
    const year = Number(params.get('year') ?? 2026);
    const month = Number(params.get('month') ?? 12);
    const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
    return {
        view: 'monthly',
        periods: [{
            year,
            month,
            startDate: `${year}-${String(month).padStart(2, '0')}-01`,
            endDate: `${year}-${String(month).padStart(2, '0')}-${String(lastDay).padStart(2, '0')}`,
            occurrences: [],
            totals: {...ZERO_TOTALS},
        }],
        total: {...ZERO_TOTALS},
    };
}

function baseHandler(overrides = {}) {
    return (url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        const method = options.method ?? 'GET';
        if (parsed.pathname === RoutePath.API_EXPENSE_CALCULATIONS && method === 'GET') {
            if (overrides.list !== undefined) {
                return overrides.list(parsed, options);
            }
            return {status: 200, body: {calculations: CALCULATIONS}};
        }
        if (parsed.pathname === RoutePath.API_SHARE_LINKS && method === 'GET') {
            if (overrides.shareLinks !== undefined) {
                return overrides.shareLinks(parsed, options);
            }
            return {status: 200, body: {shareLinks: []}};
        }
        if (parsed.pathname === RoutePath.API_SHARE_LINKS_POST && method === 'POST') {
            if (overrides.create !== undefined) {
                return overrides.create(parsed, options);
            }
            return {status: 500, body: null};
        }
        if (parsed.pathname.startsWith(`${RoutePath.API_SHARE_LINKS}/`) && method === 'DELETE') {
            const id = Number(parsed.pathname.slice(`${RoutePath.API_SHARE_LINKS}/`.length));
            if (overrides.delete !== undefined) {
                return overrides.delete(id, parsed, options);
            }
            return {status: 204, body: null};
        }
        const detailMatch = /^\/api\/expense-calculator\/calculations\/([0-9]+)$/.exec(parsed.pathname);
        if (detailMatch !== null && method === 'GET') {
            const id = Number(detailMatch[1]);
            if (overrides.detail !== undefined) {
                const result = overrides.detail(id, parsed, options);
                if (result !== undefined) {
                    return result;
                }
            }
            const calculation = CALCULATIONS.find((entry) => entry.id === id)
                ?? {id, title: `Calculation ${id}`, currency: 'EUR', created: ''};
            return {status: 200, body: {calculation, transactions: []}};
        }
        const summaryMatch = /^\/api\/expense-calculator\/calculations\/([0-9]+)\/summary$/.exec(parsed.pathname);
        if (summaryMatch !== null && method === 'GET') {
            if (overrides.summary !== undefined) {
                const result = overrides.summary(Number(summaryMatch[1]), parsed.searchParams, options);
                if (result !== undefined) {
                    return result;
                }
            }
            return {status: 200, body: emptySummary(parsed.searchParams)};
        }
        if (overrides.other !== undefined) {
            const result = overrides.other(parsed, options);
            if (result !== undefined) {
                return result;
            }
        }
        return {status: 404, body: null};
    };
}

function mountView(handler, {signal = null, cleanups = null} = {}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const view = createExpenseCalculatorView({
        session: {getUser: () => testUser({accessLevel: 100})},
        query: new URLSearchParams(),
        syncUrl: () => {},
        signal,
        onCleanup: (callback) => {
            cleanups?.push(callback);
        },
        now: NOW_DEC_2026,
    });
    return {
        view,
        fetchMock,
        restore() {
            restoreFetch();
        },
    };
}

async function loadView(handler, options = {}) {
    const mounted = mountView(handler, options);
    await settle();
    return mounted;
}

async function openFirstCalculation(mounted) {
    const first = mounted.view.querySelector('.expense-calculator-list-item');
    assertTrue(first !== null, 'expected a calculation in the sidebar');
    first.click();
    await settle(30);
}

function shareModal() {
    const panel = document.querySelector('.expense-calculator-share-link-panel');
    return panel?.closest('.modal-backdrop') ?? null;
}

function openModalFromView(view) {
    const button = view.querySelector('.expense-calculator-share-link-button');
    assertTrue(button !== null, 'expected a Share link button');
    assertFalse(button.disabled, 'Share link should be enabled after the calculation loads');
    button.click();
    const modal = shareModal();
    assertTrue(modal !== null, 'expected the share-link modal to open');
    return modal;
}

function panelOf(modal) {
    const panel = modal.querySelector('.expense-calculator-share-link-panel');
    assertTrue(panel !== null, 'expected share-link panel');
    return panel;
}

function actionFeedback(modal) {
    const message = modal.querySelector('[data-share-link-feedback="action"]');
    assertTrue(message !== null, 'expected share-link action feedback');
    return message;
}

function listFeedback(modal) {
    const message = modal.querySelector('[data-share-link-feedback="list"]');
    assertTrue(message !== null, 'expected share-link list feedback');
    return message;
}

function linkItems(modal) {
    return [...modal.querySelectorAll('.expense-calculator-share-link-item')];
}

function linkItem(modal, id) {
    return modal.querySelector(`.expense-calculator-share-link-item[data-share-link-id="${id}"]`);
}

function itemField(item, field) {
    return item.querySelector(`[data-field="${field}"] dd`)?.textContent;
}

function shareForm(modal) {
    const form = modal.querySelector('.expense-calculator-share-link-form');
    assertTrue(form !== null, 'expected generate share link form');
    return form;
}

function formField(form, name) {
    const input = form.querySelector(`[name="${name}"]`);
    assertTrue(input !== null, `expected field ${name}`);
    return input;
}

function fieldError(form, name) {
    const error = formField(form, name).closest('.field')?.querySelector('.field-error');
    assertTrue(error !== null, `expected field error ${name}`);
    return error;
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

function requestPath(call) {
    return new URL(call.url, 'http://localhost').pathname;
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

export async function testShareButtonStatesAndModalAccessibility() {
    const detail = deferred();
    const mounted = await loadView(baseHandler({
        detail: () => detail.promise,
    }));
    const {view, fetchMock, restore} = mounted;
    try {
        const rightSidebar = view.querySelector(':scope > .expense-calculator-right-sidebar');
        const shareButton = rightSidebar.querySelector('.expense-calculator-share-link-button');
        assertTrue(shareButton !== null, 'Share link should live in the right sidebar');
        assertEqual(shareButton.textContent, 'Share link');
        assertEqual(shareButton.getAttribute('type'), 'button');
        assertTrue(shareButton.disabled, 'Share link should be disabled until a calculation is open');

        const first = view.querySelector('.expense-calculator-list-item');
        first.click();
        await settle(5);
        assertTrue(shareButton.disabled, 'Share link should stay disabled while the detail loads');
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled);

        detail.resolve({status: 200, body: {calculation: HOUSEHOLD, transactions: []}});
        await settle(30);
        assertFalse(shareButton.disabled, 'Share link should enable when the detail is loaded');

        let modal = openModalFromView(view);
        await settle();
        assertEqual(modal.getAttribute('role'), 'dialog');
        assertEqual(modal.getAttribute('aria-modal'), 'true');
        const title = modal.querySelector('.expense-calculator-share-link-title');
        assertTrue(title !== null);
        assertEqual(title.textContent, 'Share calculation – Household');
        assertEqual(modal.getAttribute('aria-labelledby'), title.id);
        assertTrue(title.id.length > 0);
        assertEqual(modal.querySelector('.expense-calculator-share-link-cancel')?.textContent, 'Cancel');
        modal.querySelector('.expense-calculator-share-link-cancel').click();
        assertEqual(shareModal(), null, 'Cancel should close the modal');

        modal = openModalFromView(view);
        await settle();
        const secondTitleId = modal.querySelector('.expense-calculator-share-link-title').id;
        assertNotEqual(secondTitleId, title.id, 'each modal should get a unique title id');
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        assertEqual(shareModal(), null, 'Escape should close the modal');

        modal = openModalFromView(view);
        await settle();
        modal.click();
        assertEqual(shareModal(), null, 'backdrop click should close the modal');

        view.querySelector('.expense-calculator-add-button').click();
        assertTrue(shareButton.disabled, 'Share link should be disabled in the add view');
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled);
        assertEqual(methodCalls(fetchMock, 'POST').length, 0);
    } finally {
        restore();
    }
}

export async function testListFiltersCalculationAndRendersLinkMetadataWithoutSecrets() {
    const secretSentinel = 'secret-signing-value-must-not-render';
    const ownerSentinel = 'owner-999-must-not-render';
    const links = [
        makeShareLink({
            id: 11,
            name: 'Family budget',
            createdAt: '2026-12-29 10:00:00',
            expiresAt: '2026-12-30 10:00:00',
            permanent: false,
            lastUsedAt: null,
            useCount: 0,
            ownerId: ownerSentinel,
            secret: secretSentinel,
        }),
        makeShareLink({
            id: 12,
            name: null,
            createdAt: '2026-12-28 09:15:00',
            expiresAt: null,
            permanent: true,
            lastUsedAt: '2026-12-29 08:30:00',
            useCount: 7,
            url: `/expense-calculator?calculation=1&share=${TOKEN_TWO}`,
        }),
        makeShareLink({
            id: 13,
            name: 'Other calculation',
            parameters: {calculation: '2'},
            url: `/expense-calculator?calculation=2&share=${TOKEN_TWO}`,
        }),
        makeShareLink({
            id: 14,
            name: 'Other page',
            page: 'other_page',
            parameters: {key: 'value'},
            url: '/other-page?share=x',
        }),
    ];
    const mounted = await loadView(baseHandler({
        shareLinks: () => ({status: 200, body: {shareLinks: links}}),
    }));
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        await settle();
        const panel = panelOf(modal);

        const items = linkItems(modal);
        assertDeepEqual(
            items.map((item) => item.getAttribute('data-share-link-id')),
            ['11', '12'],
            'only active links for the current calculation should be listed',
        );
        const first = linkItem(modal, 11);
        const second = linkItem(modal, 12);
        assertEqual(first.querySelector('.expense-calculator-share-link-name').textContent, 'Family budget');
        assertEqual(second.querySelector('.expense-calculator-share-link-name').textContent, 'Unnamed');
        assertEqual(itemField(first, 'created'), '2026-12-29 10:00:00');
        assertEqual(itemField(first, 'validity'), '2026-12-30 10:00:00');
        assertEqual(itemField(first, 'lastUsed'), 'Never');
        assertEqual(itemField(first, 'useCount'), '0');
        assertEqual(itemField(second, 'validity'), 'Permanent');
        assertEqual(itemField(second, 'lastUsed'), '2026-12-29 08:30:00');
        assertEqual(itemField(second, 'useCount'), '7');

        for (const [item, link] of [[first, links[0]], [second, links[1]]]) {
            const urlInput = item.querySelector('.expense-calculator-share-link-url');
            assertTrue(urlInput !== null, 'link URL should be visible');
            assertEqual(urlInput.tagName, 'INPUT');
            assertEqual(urlInput.type, 'text');
            assertTrue(urlInput.readOnly, 'link URL should be read-only');
            assertEqual(urlInput.value, absoluteShareLinkUrl(link.url));
            assertEqual(item.querySelector('.expense-calculator-share-link-copy')?.textContent, 'Copy');
            assertEqual(item.querySelector('.expense-calculator-share-link-delete')?.textContent, 'Delete');
        }
        assertEqual(linkItem(modal, 13), null, 'links for other calculations must be filtered out');
        assertEqual(linkItem(modal, 14), null, 'links for other pages must be filtered out');
        assertFalse(panel.textContent.includes('Other calculation'));
        assertFalse(panel.textContent.includes('Other page'));
        assertFalse(panel.textContent.includes(secretSentinel), 'signing secret must not render');
        assertFalse(panel.textContent.includes(ownerSentinel), 'owner fields must not render');
        assertFalse(panel.innerHTML.includes(secretSentinel));
        assertFalse(panel.innerHTML.includes(ownerSentinel));
        assertNoMarkup(modal);
        assertInertAttributes(modal);
    } finally {
        restore();
    }
}

export async function testLoadingEmptyAndErrorStates() {
    let mode = 'deferred';
    const listDeferred = deferred();
    const mounted = await loadView(baseHandler({
        shareLinks: () => {
            if (mode === 'deferred') {
                return listDeferred.promise;
            }
            if (mode === 'error') {
                return {status: 500, body: null};
            }
            if (mode === 'malformed') {
                return {status: 200, body: {shareLinks: 'invalid'}};
            }
            return {status: 200, body: {shareLinks: []}};
        },
    }));
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        let modal = openModalFromView(view);
        let status = modal.querySelector('.expense-calculator-share-link-status');
        let empty = modal.querySelector('.expense-calculator-share-link-empty');
        let list = modal.querySelector('.expense-calculator-share-link-list');
        assertEqual(status.textContent, 'Loading share links…');
        assertFalse(status.hidden);
        assertTrue(empty.hidden);
        assertTrue(list.hidden);
        assertTrue(actionFeedback(modal).hidden);
        assertTrue(listFeedback(modal).hidden);

        listDeferred.resolve({status: 200, body: {shareLinks: []}});
        await settle();
        assertTrue(status.hidden);
        assertFalse(empty.hidden);
        assertEqual(empty.textContent, 'No active share links for this calculation.');
        assertTrue(list.hidden);
        assertEqual(linkItems(modal).length, 0);

        modal.querySelector('.expense-calculator-share-link-cancel').click();
        assertEqual(shareModal(), null);

        mode = 'error';
        modal = openModalFromView(view);
        await settle();
        status = modal.querySelector('.expense-calculator-share-link-status');
        empty = modal.querySelector('.expense-calculator-share-link-empty');
        list = modal.querySelector('.expense-calculator-share-link-list');
        assertTrue(status.hidden);
        assertTrue(empty.hidden);
        assertTrue(list.hidden);
        assertEqual(
            listFeedback(modal).textContent,
            'Something went wrong on the server. Please try again later.',
        );
        assertFalse(listFeedback(modal).hidden);
        modal.querySelector('.expense-calculator-share-link-cancel').click();

        mode = 'malformed';
        modal = openModalFromView(view);
        await settle();
        assertFalse(listFeedback(modal).hidden);
        assertEqual(listFeedback(modal).textContent, 'Something went wrong. Please try again.');
        assertEqual(linkItems(modal).length, 0);
        modal.querySelector('.expense-calculator-share-link-cancel').click();
    } finally {
        restore();
    }
}

export async function testGenerateDefaultsTrimsOmitsBlankAndAllowsMultipleLinks() {
    const posts = [];
    let nextId = 100;
    const handler = baseHandler({
        shareLinks: () => ({status: 200, body: {shareLinks: []}}),
        create: (_parsed, options) => {
            const payload = JSON.parse(options.body);
            posts.push({payload, options});
            const id = nextId++;
            return {
                status: 201,
                body: {
                    shareLink: makeShareLink({
                        id,
                        name: payload.name ?? null,
                        permanent: payload.permanent,
                        expiresAt: payload.permanent ? null : '2026-12-30 10:00:00',
                        parameters: payload.parameters,
                        url: `/expense-calculator?calculation=1&share=${TOKEN_ONE}`,
                        useCount: 0,
                        lastUsedAt: null,
                    }),
                },
            };
        },
    });
    const mounted = await loadView(handler);
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        await settle();
        const form = shareForm(modal);
        const nameInput = formField(form, 'shareLinkName');
        const validity = formField(form, 'validity');
        const generate = modal.querySelector('.expense-calculator-share-link-generate');
        assertEqual(nameInput.maxLength, LIMITS.shareLinkNameMax);
        assertEqual(
            [...validity.options].map((option) => `${option.value}:${option.textContent}`).join('|'),
            'day:1 day|permanent:Permanent',
        );
        assertEqual(validity.value, 'day', '1 day should be the default validity');
        assertEqual(generate.textContent, 'Generate share link');

        nameInput.value = '   ';
        await submitForm(form);
        await settle(40);
        assertEqual(posts.length, 1);
        assertDeepEqual(posts[0].payload, {
            page: 'expense_calculator',
            parameters: {calculation: '1'},
            permanent: false,
        });
        assertEqual('name' in posts[0].payload, false, 'blank names must be omitted from the payload');
        assertEqual(posts[0].options.signal, undefined);
        assertEqual(requestPath({url: fetchMock.calls.at(-1).url}), RoutePath.API_SHARE_LINKS_POST);
        assertEqual(actionFeedback(modal).textContent, 'Share link created.');
        assertFalse(actionFeedback(modal).hidden);
        assertTrue(shareModal() !== null, 'creating a link must keep the modal open');
        assertEqual(nameInput.value, '', 'creating a link should clear the name input');
        assertEqual(validity.value, 'day', 'creating a link should reset validity to 1 day');
        assertEqual(linkItems(modal).length, 1);
        assertEqual(linkItem(modal, 100).querySelector('.expense-calculator-share-link-name').textContent, 'Unnamed');

        nameInput.value = '  Trip  ';
        validity.value = 'permanent';
        await submitForm(form);
        await settle(40);
        assertEqual(posts.length, 2);
        assertDeepEqual(posts[1].payload, {
            page: 'expense_calculator',
            parameters: {calculation: '1'},
            permanent: true,
            name: 'Trip',
        });
        assertEqual(actionFeedback(modal).textContent, 'Share link created.');
        assertTrue(shareModal() !== null);
        assertEqual(nameInput.value, '');
        assertEqual(validity.value, 'day');
        assertEqual(linkItems(modal).length, 2, 'multiple links should be listed');
        assertEqual(linkItem(modal, 101).querySelector('.expense-calculator-share-link-name').textContent, 'Trip');
        assertEqual(itemField(linkItem(modal, 101), 'validity'), 'Permanent');
        assertEqual(
            linkItem(modal, 101).querySelector('.expense-calculator-share-link-url').value,
            absoluteShareLinkUrl(`/expense-calculator?calculation=1&share=${TOKEN_ONE}`),
        );
        assertEqual(methodCalls(fetchMock, 'POST').length, 2);
    } finally {
        restore();
    }
}

export async function testOverlongNameShowsInlineErrorAndRetrySucceeds() {
    const posts = [];
    const handler = baseHandler({
        create: (_parsed, options) => {
            const payload = JSON.parse(options.body);
            posts.push(payload);
            return {
                status: 201,
                body: {shareLink: makeShareLink({id: 200, name: payload.name, parameters: payload.parameters})},
            };
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        await settle();
        const form = shareForm(modal);
        const nameInput = formField(form, 'shareLinkName');
        nameInput.value = 'x'.repeat(LIMITS.shareLinkNameMax + 1);
        await submitForm(form);
        await settle();
        assertEqual(posts.length, 0, 'overlong names must not send a request');
        const error = fieldError(form, 'shareLinkName');
        assertFalse(error.hidden);
        assertEqual(error.textContent, `Name must be at most ${LIMITS.shareLinkNameMax} characters.`);
        assertEqual(nameInput.getAttribute('aria-invalid'), 'true');
        assertTrue(shareModal() !== null);

        nameInput.value = 'x'.repeat(LIMITS.shareLinkNameMax);
        await submitForm(form);
        await settle(40);
        assertEqual(posts.length, 1);
        assertEqual(posts[0].name, 'x'.repeat(LIMITS.shareLinkNameMax));
        assertTrue(error.hidden, 'a successful retry should clear the field error');
        assertEqual(nameInput.getAttribute('aria-invalid'), null);
        assertEqual(actionFeedback(modal).textContent, 'Share link created.');
    } finally {
        restore();
    }
}

export async function testGenerateWhileInitialListPendingKeepsCreatedLink() {
    const listDeferred = deferred();
    const handler = baseHandler({
        shareLinks: () => listDeferred.promise,
        create: (_parsed, options) => {
            const payload = JSON.parse(options.body);
            return {
                status: 201,
                body: {
                    shareLink: makeShareLink({
                        id: 100,
                        name: payload.name ?? null,
                        parameters: payload.parameters,
                        permanent: payload.permanent,
                        expiresAt: payload.permanent ? null : '2026-12-30 10:00:00',
                    }),
                },
            };
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        const status = modal.querySelector('.expense-calculator-share-link-status');
        assertFalse(status.hidden, 'the initial list request should be pending');

        const form = shareForm(modal);
        formField(form, 'shareLinkName').value = 'Created first';
        await submitForm(form);
        await settle(40);
        assertEqual(actionFeedback(modal).textContent, 'Share link created.');
        assertTrue(status.hidden, 'creation should clear the loading status');
        assertTrue(modal.querySelector('.expense-calculator-share-link-empty').hidden);
        const created = linkItem(modal, 100);
        assertTrue(created !== null, 'the created link should render immediately');
        assertEqual(
            created.querySelector('.expense-calculator-share-link-name').textContent,
            'Created first',
        );

        listDeferred.resolve({
            status: 200,
            body: {shareLinks: [makeShareLink({id: 11, name: 'Older link'})]},
        });
        await settle();
        assertTrue(linkItem(modal, 100) !== null, 'a stale list response must not discard the created link');
        assertEqual(linkItems(modal).length, 1, 'the stale list response should be superseded');
        assertTrue(modal.querySelector('.expense-calculator-share-link-empty').hidden);
        assertTrue(status.hidden, 'loading status must stay hidden after the stale response');
        assertEqual(actionFeedback(modal).textContent, 'Share link created.');
    } finally {
        restore();
    }
}

export async function testGeneratePendingDisablesActionsAndMapsErrors() {
    let responseBehavior = 'pending';
    const pendingCreate = deferred();
    const statuses = [400, 404, 500];
    const attempts = [];
    const handler = baseHandler({
        shareLinks: () => ({status: 200, body: {shareLinks: [makeShareLink({id: 11})]}}),
        create: (_parsed, options) => {
            attempts.push(JSON.parse(options.body));
            if (responseBehavior === 'pending') {
                return pendingCreate.promise;
            }
            if (responseBehavior === 'network') {
                throw new Error('offline');
            }
            if (responseBehavior === 'invalid') {
                return {status: 201, body: {shareLink: {id: 0}}};
            }
            return {status: statuses.shift() ?? 201, body: null};
        },
    });
    const mounted = await loadView(handler);
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        await settle();
        const form = shareForm(modal);
        const nameInput = formField(form, 'shareLinkName');
        const validity = formField(form, 'validity');
        const generate = modal.querySelector('.expense-calculator-share-link-generate');
        const deleteButton = modal.querySelector('.expense-calculator-share-link-delete');

        nameInput.value = 'Pending';
        await submitForm(form);
        await settle(2);
        assertTrue(generate.disabled, 'submit should disable while pending');
        assertTrue(deleteButton.disabled, 'deleting should be disabled while creating');
        assertEqual(attempts.length, 1);
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        generate.click();
        await settle(2);
        assertEqual(attempts.length, 1, 'rapid submits must not send another request');

        pendingCreate.resolve({
            status: 201,
            body: {shareLink: makeShareLink({id: 12, name: 'Pending'})},
        });
        await settle(40);
        assertFalse(generate.disabled);
        assertFalse(modal.querySelector('.expense-calculator-share-link-delete').disabled);
        assertEqual(actionFeedback(modal).textContent, 'Share link created.');

        nameInput.value = 'Keep';
        validity.value = 'permanent';
        for (const [expectedMessage, status] of [
            ['Please check your input.', 400],
            ['This item no longer exists.', 404],
            ['Something went wrong on the server. Please try again later.', 500],
        ]) {
            responseBehavior = 'error';
            assertEqual(statuses[0], status);
            await submitForm(form);
            await settle(40);
            assertEqual(actionFeedback(modal).textContent, expectedMessage);
            assertFalse(actionFeedback(modal).hidden);
            assertFalse(generate.disabled, 'submit should re-enable after an error');
            assertTrue(shareModal() !== null, 'errors must keep the modal open');
            assertEqual(nameInput.value, 'Keep');
            assertEqual(validity.value, 'permanent');
        }

        responseBehavior = 'network';
        await submitForm(form);
        await settle(40);
        assertEqual(actionFeedback(modal).textContent, 'Something went wrong. Please try again.');
        assertFalse(generate.disabled);
        assertTrue(shareModal() !== null);

        responseBehavior = 'invalid';
        const rowCount = linkItems(modal).length;
        await submitForm(form);
        await settle(40);
        assertEqual(actionFeedback(modal).textContent, 'Something went wrong. Please try again.');
        assertEqual(linkItems(modal).length, rowCount, 'an invalid response must not add a row');
        assertFalse(generate.disabled);
        assertTrue(shareModal() !== null);
        assertEqual(methodCalls(fetchMock, 'POST').length, attempts.length);
    } finally {
        restore();
    }
}

export async function testDeleteConfirmCancelPendingAndEmptyTransition() {
    const deleteDeferred = deferred();
    const deletes = [];
    const handler = baseHandler({
        shareLinks: () => ({
            status: 200,
            body: {shareLinks: [makeShareLink({id: 11}), makeShareLink({id: 12, name: 'Second'})]},
        }),
        delete: (id, _parsed, options) => {
            deletes.push({id, options});
            if (id === 11) {
                return deleteDeferred.promise;
            }
            return {status: 404, body: null};
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        await settle();
        assertEqual(linkItems(modal).length, 2);

        let deleteButton = linkItem(modal, 11).querySelector('.expense-calculator-share-link-delete');
        deleteButton.click();
        let confirm = confirmDialog();
        assertEqual(
            confirm.dialog.querySelector('.modal-message').textContent,
            'Delete this share link? Anyone using it will lose access immediately.',
        );
        assertEqual(confirm.confirmButton.textContent, 'Delete');
        assertEqual(confirm.cancelButton.textContent, 'Keep link');
        confirm.cancelButton.click();
        await settle();
        assertEqual(document.querySelector('.confirm-dialog'), null);
        assertEqual(deletes.length, 0, 'cancelling must not send DELETE');
        assertEqual(linkItems(modal).length, 2);
        assertTrue(shareModal() !== null, 'cancelling must keep the share modal open');

        deleteButton = linkItem(modal, 11).querySelector('.expense-calculator-share-link-delete');
        deleteButton.click();
        confirm = confirmDialog();
        confirm.confirmButton.click();
        await settle(5);
        assertEqual(deletes.length, 1);
        assertEqual(deletes[0].id, 11);
        assertEqual(deletes[0].options.signal, undefined);
        const generate = modal.querySelector('.expense-calculator-share-link-generate');
        assertTrue(generate.disabled, 'generation should be disabled while deleting');
        assertTrue(modal.querySelector('[data-share-link-id="12"] .expense-calculator-share-link-delete').disabled);
        const callsBeforeRapid = deletes.length;
        modal.querySelector('[data-share-link-id="11"] .expense-calculator-share-link-delete').click();
        await settle(2);
        assertEqual(document.querySelector('.confirm-dialog'), null, 'a second delete must not open a confirm');
        assertEqual(deletes.length, callsBeforeRapid);

        deleteDeferred.resolve({status: 204, body: null});
        await settle(40);
        assertEqual(linkItem(modal, 11), null, '204 should remove the deleted row');
        assertEqual(linkItems(modal).length, 1);
        assertEqual(actionFeedback(modal).textContent, 'Share link deleted.');
        assertFalse(generate.disabled);
        assertTrue(shareModal() !== null);
        const deleteCall = methodCalls(mounted.fetchMock, 'DELETE')[0];
        assertEqual(requestPath(deleteCall), shareLinkPath(11));

        deleteButton = linkItem(modal, 12).querySelector('.expense-calculator-share-link-delete');
        deleteButton.click();
        confirmDialog().confirmButton.click();
        await settle(40);
        assertEqual(deletes.length, 2);
        assertEqual(deletes[1].id, 12);
        assertEqual(linkItem(modal, 12), null, '404 should also remove the row');
        assertEqual(linkItems(modal).length, 0);
        assertEqual(actionFeedback(modal).textContent, 'Share link deleted.');
        const empty = modal.querySelector('.expense-calculator-share-link-empty');
        assertFalse(empty.hidden, 'removing the last link should show the empty state');
        assertEqual(empty.textContent, 'No active share links for this calculation.');
    } finally {
        restore();
    }
}

export async function testDeleteErrorsKeepRowsAndReenableActions() {
    const deleteAttempts = [];
    let response = 500;
    const handler = baseHandler({
        shareLinks: () => ({status: 200, body: {shareLinks: [makeShareLink({id: 11})]}}),
        delete: (id, _parsed) => {
            deleteAttempts.push(id);
            return {status: response, body: null};
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        await settle();
        const deleteButton = linkItem(modal, 11).querySelector('.expense-calculator-share-link-delete');
        const generate = modal.querySelector('.expense-calculator-share-link-generate');

        deleteButton.click();
        confirmDialog().confirmButton.click();
        await settle(40);
        assertEqual(deleteAttempts.length, 1);
        assertEqual(actionFeedback(modal).textContent, 'Something went wrong on the server. Please try again later.');
        assertFalse(actionFeedback(modal).hidden);
        assertTrue(linkItem(modal, 11) !== null, 'failed delete must keep the row');
        assertFalse(generate.disabled);
        assertFalse(modal.querySelector('.expense-calculator-share-link-delete').disabled);

        response = 204;
        modal.querySelector('.expense-calculator-share-link-delete').click();
        confirmDialog().confirmButton.click();
        await settle(40);
        assertEqual(deleteAttempts.length, 2);
        assertEqual(linkItem(modal, 11), null);
        assertEqual(actionFeedback(modal).textContent, 'Share link deleted.');
    } finally {
        restore();
    }
}

export async function testCopySuccessAndFailureFeedbackWithoutUnhandledRejections() {
    const link = makeShareLink({id: 11});
    const handler = baseHandler({
        shareLinks: () => ({status: 200, body: {shareLinks: [link]}}),
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        await settle();
        const urlInput = linkItem(modal, 11).querySelector('.expense-calculator-share-link-url');
        const copyButton = linkItem(modal, 11).querySelector('.expense-calculator-share-link-copy');

        await withClipboard({
            async writeText() {},
        }, async () => {
            copyButton.click();
            await settle();
            assertEqual(actionFeedback(modal).textContent, 'Link copied.');
            assertTrue(actionFeedback(modal).classList.contains('form-message--success'));
            assertFalse(actionFeedback(modal).hidden);
            assertEqual(urlInput.value, absoluteShareLinkUrl(link.url));
            assertTrue(urlInput.isConnected, 'URL should remain visible after copying');
        });

        let copiedText = null;
        await withClipboard({
            async writeText(text) {
                copiedText = text;
                throw new Error('permission denied');
            },
        }, async () => {
            copyButton.click();
            await settle();
            assertEqual(actionFeedback(modal).textContent, 'Could not copy link.');
            assertTrue(actionFeedback(modal).classList.contains('form-message--error'));
            assertEqual(urlInput.value, absoluteShareLinkUrl(link.url));
            assertTrue(urlInput.isConnected);
        });
        assertEqual(copiedText, absoluteShareLinkUrl(link.url));

        await withClipboard(undefined, async () => {
            copyButton.click();
            await settle();
            assertEqual(actionFeedback(modal).textContent, 'Could not copy link.');
            assertTrue(urlInput.isConnected);
        });
    } finally {
        restore();
    }
}

export async function testCloseMethodsCallOnCloseAndCleanup() {
    const restore = useFetch(mockFetch(() => ({status: 200, body: {shareLinks: []}})));
    try {
        let closeCalls = 0;
        const onClose = () => {
            closeCalls++;
        };
        let opened = openShareLinkModal({calculation: HOUSEHOLD, onClose});
        await settle();
        assertEqual(shareModal(), opened.element);
        opened.close();
        assertEqual(shareModal(), null);
        assertEqual(closeCalls, 1);
        opened.close();
        assertEqual(closeCalls, 1, 'close() should be idempotent');

        opened = openShareLinkModal({calculation: HOUSEHOLD, onClose});
        await settle();
        opened.element.querySelector('.expense-calculator-share-link-cancel').click();
        assertEqual(shareModal(), null);
        assertEqual(closeCalls, 2);

        opened = openShareLinkModal({calculation: HOUSEHOLD, onClose});
        await settle();
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        assertEqual(shareModal(), null);
        assertEqual(closeCalls, 3);

        opened = openShareLinkModal({calculation: HOUSEHOLD, onClose});
        await settle();
        opened.element.click();
        assertEqual(shareModal(), null);
        assertEqual(closeCalls, 4);
    } finally {
        restore();
    }
}

export async function testStaleResponseIsIgnored() {
    const listDeferred = deferred();
    const restore = useFetch(mockFetch(() => listDeferred.promise));
    try {
        let stale = false;
        const opened = openShareLinkModal({
            calculation: HOUSEHOLD,
            isStale: () => stale,
        });
        const status = opened.element.querySelector('.expense-calculator-share-link-status');
        assertFalse(status.hidden);
        stale = true;
        listDeferred.resolve({
            status: 200,
            body: {shareLinks: [makeShareLink({id: 11})]},
        });
        await settle();
        assertEqual(opened.element.querySelectorAll('.expense-calculator-share-link-item').length, 0);
        assertFalse(status.hidden, 'a stale response must not update the modal');
        opened.close();
    } finally {
        restore();
    }
}

export async function testCloseDuringDeleteConfirmationClosesBothModals() {
    const deletes = [];
    const restore = useFetch(mockFetch(baseHandler({
        shareLinks: () => ({status: 200, body: {shareLinks: [makeShareLink({id: 11})]}}),
        delete: (id) => {
            deletes.push(id);
            return {status: 204, body: null};
        },
    })));
    try {
        let closeCalls = 0;
        const opened = openShareLinkModal({
            calculation: HOUSEHOLD,
            onClose: () => {
                closeCalls++;
            },
        });
        await settle();
        const deleteButton = opened.element.querySelector('.expense-calculator-share-link-delete');
        assertTrue(deleteButton !== null);
        deleteButton.click();
        assertTrue(document.querySelector('.confirm-dialog') !== null, 'expected the confirmation dialog');
        opened.close();
        assertEqual(shareModal(), null, 'closing the share modal should remove it');
        assertEqual(document.querySelector('.confirm-dialog'), null,
            'closing the share modal should close its confirmation dialog');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        await settle();
        assertEqual(deletes.length, 0, 'closing during confirmation must not delete');
        assertEqual(closeCalls, 1);
    } finally {
        restore();
    }
}

export async function testCalculationSwitchDuringDeleteConfirmationClosesConfirmDialog() {
    const deletes = [];
    const mounted = await loadView(baseHandler({
        shareLinks: () => ({status: 200, body: {shareLinks: [makeShareLink({id: 11})]}}),
        delete: (id) => {
            deletes.push(id);
            return {status: 204, body: null};
        },
    }));
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        let modal = openModalFromView(view);
        await settle();
        modal.querySelector('.expense-calculator-share-link-delete').click();
        assertTrue(document.querySelector('.confirm-dialog') !== null, 'expected the confirmation dialog');

        view.querySelectorAll('.expense-calculator-list-item')[1].click();
        await settle(30);
        assertEqual(shareModal(), null, 'calculation switch should close the share modal');
        assertEqual(document.querySelector('.confirm-dialog'), null,
            'calculation switch should close the stale confirmation dialog');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        await settle();
        assertEqual(deletes.length, 0, 'switching calculations during confirmation must not delete');

        modal = openModalFromView(view);
        await settle();
        assertEqual(document.querySelector('.confirm-dialog'), null,
            'a new share modal must not open beneath a stale confirmation');
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        assertEqual(shareModal(), null, 'Escape should close only the current share modal');
    } finally {
        restore();
    }
}

export async function testAbortDuringDeleteConfirmationClosesConfirmAndDisablesButtons() {
    const controller = new AbortController();
    const deletes = [];
    const mounted = await loadView(baseHandler({
        shareLinks: () => ({status: 200, body: {shareLinks: [makeShareLink({id: 11})]}}),
        delete: (id) => {
            deletes.push(id);
            return {status: 204, body: null};
        },
    }), {signal: controller.signal});
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        await settle();
        modal.querySelector('.expense-calculator-share-link-delete').click();
        assertTrue(document.querySelector('.confirm-dialog') !== null, 'expected the confirmation dialog');

        controller.abort();
        await settle();
        assertEqual(shareModal(), null, 'abort should close the share modal');
        assertEqual(document.querySelector('.confirm-dialog'), null,
            'abort should close the stale confirmation dialog');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled,
            'abort should disable Add Transaction');
        assertTrue(view.querySelector('.expense-calculator-share-link-button').disabled,
            'abort should disable Share link');
        await settle();
        assertEqual(deletes.length, 0, 'aborting during confirmation must not delete');
    } finally {
        restore();
    }
}

export async function testCalculationSwitchAndViewCleanupCloseModalAndIgnoreResponses() {
    const shareLinksDeferred = deferred();
    const mounted = await loadView(baseHandler({
        shareLinks: () => shareLinksDeferred.promise,
    }));
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        openModalFromView(view);
        assertTrue(shareModal() !== null);
        const calc2 = view.querySelectorAll('.expense-calculator-list-item')[1];
        calc2.click();
        await settle(30);
        assertEqual(shareModal(), null, 'switching calculations should close the share modal');
        assertEqual(document.querySelector('.modal-backdrop'), null);

        shareLinksDeferred.resolve({
            status: 200,
            body: {shareLinks: [makeShareLink({id: 11})]},
        });
        await settle();
        assertEqual(document.querySelector('.expense-calculator-share-link-panel'), null,
            'a response after calculation switch must not reopen or update the modal');
        const shareButton = view.querySelector('.expense-calculator-share-link-button');
        assertFalse(shareButton.disabled, 'Share link should be enabled for the newly opened calculation');

        const cleanupDeferred = deferred();
        const cleanups = [];
        const cleanupMounted = await loadView(baseHandler({
            shareLinks: () => cleanupDeferred.promise,
        }), {cleanups});
        try {
            await openFirstCalculation(cleanupMounted);
            openModalFromView(cleanupMounted.view);
            assertTrue(shareModal() !== null);
            const callsBeforeCleanup = cleanupMounted.fetchMock.calls.length;
            for (const cleanup of [...cleanups].reverse()) {
                cleanup();
            }
            assertEqual(shareModal(), null, 'view cleanup should close the share modal');
            assertTrue(
                cleanupMounted.view.querySelector('.expense-calculator-share-link-button').disabled,
                'cleanup should disable the stale Share link button',
            );
            assertEqual(cleanupMounted.fetchMock.calls.length, callsBeforeCleanup,
                'cleanup must not send a request');
            cleanupDeferred.resolve({
                status: 200,
                body: {shareLinks: [makeShareLink({id: 12})]},
            });
            await settle();
            assertEqual(document.querySelector('.expense-calculator-share-link-panel'), null);
        } finally {
            cleanupMounted.restore();
        }
    } finally {
        restore();
    }
}

export async function testAbortSignalClosesModalAndPreventsUpdates() {
    const controller = new AbortController();
    const listDeferred = deferred();
    const handler = baseHandler({
        shareLinks: (_parsed, options) => {
            assertEqual(options.signal, controller.signal, 'share-link reads should forward the view signal');
            return new Promise((resolve, reject) => {
                options.signal?.addEventListener('abort', () => {
                    reject(new DOMException('The operation was aborted.', 'AbortError'));
                });
                void listDeferred.promise.then(resolve, reject);
            });
        },
    });
    const mounted = await loadView(handler, {signal: controller.signal});
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        openModalFromView(view);
        assertTrue(shareModal() !== null);
        controller.abort();
        await settle();
        assertEqual(shareModal(), null, 'aborting the view signal should close the share modal');
        assertTrue(
            view.querySelector('.expense-calculator-add-transaction').disabled,
            'an aborted view should disable the stale Add Transaction button',
        );
        assertTrue(
            view.querySelector('.expense-calculator-share-link-button').disabled,
            'an aborted view should disable the stale Share link button',
        );
        assertTrue(document.querySelector('.form-message--error') === null,
            'an abort must not show an error message');
        listDeferred.resolve({status: 200, body: {shareLinks: [makeShareLink({id: 11})]}});
        await settle();
        assertEqual(document.querySelector('.expense-calculator-share-link-panel'), null);
    } finally {
        restore();
    }
}

export async function testAbortDuringPendingDeleteKeepsRowAndIgnoresResponse() {
    const controller = new AbortController();
    const pendingDelete = deferred();
    const deletes = [];
    const mounted = await loadView(baseHandler({
        shareLinks: () => ({status: 200, body: {shareLinks: [makeShareLink({id: 11})]}}),
        delete: (id, _parsed, options) => {
            deletes.push({id, options});
            return pendingDelete.promise;
        },
    }), {signal: controller.signal});
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const modal = openModalFromView(view);
        await settle();
        linkItem(modal, 11).querySelector('.expense-calculator-share-link-delete').click();
        confirmDialog().confirmButton.click();
        await settle(5);
        assertEqual(deletes.length, 1);
        assertEqual(deletes[0].id, 11);
        assertEqual(deletes[0].options.signal, controller.signal, 'deletes should forward the view signal');

        controller.abort();
        await settle();
        assertEqual(shareModal(), null, 'abort should close the share modal');
        pendingDelete.resolve({status: 204, body: null});
        await settle(40);
        assertTrue(linkItem(modal, 11) !== null, 'an aborted delete must not remove the row');
        assertTrue(actionFeedback(modal).hidden, 'an aborted delete must not show feedback');
    } finally {
        restore();
    }
}
