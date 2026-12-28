import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {
    deferred,
    mockFetch,
    submitForm,
    testUser,
    useFetch,
    withHistoryStub,
} from './mocks.js';
import {createExpenseCalculatorView} from '../../public/js/views/expenseCalculator.js';
import {RoutePath} from '../../public/js/routes.js';

const LIST_PATH = RoutePath.API_EXPENSE_CALCULATIONS;
const CALCULATIONS = [
    {id: 1, title: 'Household', currency: 'EUR', created: '2026-01-01 00:00:00'},
    {id: 2, title: 'Travel', currency: 'EUR', created: '2026-01-02 00:00:00'},
];
const NOW_DEC_2026 = () => new Date(2026, 11, 28, 12, 0, 0, 0);
const ZERO_TOTALS = Object.freeze({incomeCents: 0, expenseCents: 0, netCents: 0});

function calculationPath(id) {
    return RoutePath.API_EXPENSE_CALCULATION.replace('{calculationId}', String(id));
}

function summaryPath(id) {
    return RoutePath.API_EXPENSE_CALCULATION_SUMMARY.replace('{calculationId}', String(id));
}

function detailCalls(fetchMock) {
    return fetchMock.calls.filter((call) => {
        const path = new URL(call.url, 'http://localhost').pathname;
        return /^\/api\/expense-calculator\/calculations\/[0-9]+$/.test(path);
    });
}

function summaryCalls(fetchMock) {
    return fetchMock.calls.filter((call) => {
        const path = new URL(call.url, 'http://localhost').pathname;
        return /\/summary$/.test(path);
    });
}

function baseHandler(overrides = {}) {
    return (url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        const method = options.method ?? 'GET';
        if (parsed.pathname === LIST_PATH && method === 'GET') {
            if (overrides.list !== undefined) {
                return overrides.list(parsed, options);
            }
            return {status: 200, body: {calculations: overrides.calculations ?? CALCULATIONS}};
        }
        if (parsed.pathname === LIST_PATH && method === 'POST') {
            if (overrides.post !== undefined) {
                return overrides.post(parsed, options);
            }
            return {status: 500, body: null};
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
            const calculation = (overrides.calculations ?? CALCULATIONS).find((entry) => entry.id === id)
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
            return {
                status: 200,
                body: {
                    view: parsed.searchParams.get('view') ?? '',
                    periods: [],
                    total: {...ZERO_TOTALS},
                },
            };
        }
        return {status: 404, body: null};
    };
}

function createSyncRecorder() {
    const calls = [];
    return {
        calls,
        syncUrl(path, options = {}) {
            calls.push({path, replace: options.replace});
        },
    };
}

function mountView(handler, {
    query = new URLSearchParams(),
    syncUrl = null,
    now = NOW_DEC_2026,
    signal = null,
    onCleanup = () => {},
    session = {getUser: () => testUser({accessLevel: 100})},
} = {}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const view = createExpenseCalculatorView({
        session,
        query,
        syncUrl,
        now,
        signal,
        onCleanup,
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
    await settle(40);
    return mounted;
}

export async function testInitialCalculationQueryRestoresSelectionWithoutHistoryWrite() {
    const sync = createSyncRecorder();
    const mounted = await loadView(baseHandler(), {
        query: '?filter=keep&calculation=2',
        syncUrl: sync.syncUrl,
    });
    const {view, fetchMock, restore} = mounted;
    try {
        assertEqual(sync.calls.length, 0, 'restoring a query selection must not write the URL');
        assertEqual(detailCalls(fetchMock).length, 1, 'the selected calculation detail should load');
        assertEqual(
            new URL(detailCalls(fetchMock)[0].url, 'http://localhost').pathname,
            calculationPath(2),
        );
        assertEqual(summaryCalls(fetchMock).length, 1, 'the selected calculation summary should load');
        const summaryUrl = new URL(summaryCalls(fetchMock)[0].url, 'http://localhost');
        assertEqual(summaryUrl.pathname, summaryPath(2));
        assertEqual(summaryUrl.searchParams.get('view'), 'monthly');
        assertEqual(summaryUrl.searchParams.get('year'), '2026');
        assertEqual(summaryUrl.searchParams.get('month'), '12');
        const active = view.querySelector('.expense-calculator-list-item--active');
        assertEqual(active?.getAttribute('data-calculation-id'), '2');
        assertEqual(active?.getAttribute('aria-current'), 'true');
        assertEqual(
            view.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.textContent,
            'Monthly',
        );
        assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'December 2026');
    } finally {
        restore();
    }
}

export async function testInvalidOrUnavailableCalculationQueryClearsAndReplacesUrl() {
    const cases = [
        {name: 'empty', calculation: '', expected: '/expense-calculator?filter=keep'},
        {name: 'zero', calculation: '0', expected: '/expense-calculator?filter=keep'},
        {name: 'negative', calculation: '-1', expected: '/expense-calculator?filter=keep'},
        {name: 'non-numeric', calculation: 'abc', expected: '/expense-calculator?filter=keep'},
        {name: 'leading zero', calculation: '01', expected: '/expense-calculator?filter=keep'},
        {name: 'decimal', calculation: '1.5', expected: '/expense-calculator?filter=keep'},
        {name: 'whitespace', calculation: ' 1', expected: '/expense-calculator?filter=keep'},
        {name: 'overflow', calculation: '9007199254740992', expected: '/expense-calculator?filter=keep'},
        {name: 'huge overflow', calculation: '9999999999999999999999999999', expected: '/expense-calculator?filter=keep'},
        {name: 'unknown', calculation: '999', expected: '/expense-calculator?filter=keep'},
        {name: 'foreign', calculation: '3', expected: '/expense-calculator?filter=keep'},
    ];
    for (const entry of cases) {
        const sync = createSyncRecorder();
        const mounted = await loadView(baseHandler(), {
            query: new URLSearchParams({filter: 'keep', calculation: entry.calculation}),
            syncUrl: sync.syncUrl,
        });
        try {
            assertEqual(mounted.fetchMock.calls.length, 1, `${entry.name}: only the list should be requested`);
            assertEqual(detailCalls(mounted.fetchMock).length, 0, `${entry.name}: no detail request`);
            assertEqual(summaryCalls(mounted.fetchMock).length, 0, `${entry.name}: no summary request`);
            assertEqual(
                JSON.stringify(sync.calls),
                JSON.stringify([{path: entry.expected, replace: true}]),
                `${entry.name}: the invalid calculation parameter should be removed with replace`,
            );
            assertTrue(
                mounted.view.querySelector('.expense-calculator-empty') !== null,
                `${entry.name}: the empty state should render`,
            );
            assertEqual(
                mounted.view.querySelector('.expense-calculator-list-item--active'),
                null,
                `${entry.name}: no calculation should be selected`,
            );
            assertEqual(
                mounted.view.querySelectorAll('.expense-calculator-view-button').length,
                0,
                `${entry.name}: no calculation workspace should render`,
            );
        } finally {
            mounted.restore();
        }
    }

    const sync = createSyncRecorder();
    const bare = await loadView(baseHandler(), {
        query: new URLSearchParams({calculation: '999'}),
        syncUrl: sync.syncUrl,
    });
    try {
        assertEqual(
            JSON.stringify(sync.calls),
            JSON.stringify([{path: '/expense-calculator', replace: true}]),
            'removing the only query parameter should produce the plain page URL',
        );
    } finally {
        bare.restore();
    }
}

export async function testSidebarSelectionPushesUrlPreservingParamsAndAvoidsDuplicates() {
    await withHistoryStub(async (history) => {
        const sync = createSyncRecorder();
        const mounted = await loadView(baseHandler(), {
            query: new URLSearchParams({filter: 'keep', calculation: '1'}),
            syncUrl: sync.syncUrl,
        });
        const {view, fetchMock, restore} = mounted;
        try {
            assertEqual(sync.calls.length, 0, 'initial restore must not push history');
            const buttons = [...view.querySelectorAll('.expense-calculator-list-item')];
            assertEqual(buttons.length, 2);

            buttons[1].click();
            await settle(40);
            assertEqual(
                JSON.stringify(sync.calls),
                JSON.stringify([{path: '/expense-calculator?filter=keep&calculation=2', replace: false}]),
                'sidebar selection should push the calculation URL and preserve other parameters',
            );
            assertEqual(history.push.length, 0, 'router syncUrl must not be bypassed with direct history writes');
            assertEqual(history.replace.length, 0);
            assertEqual(
                new URL(detailCalls(fetchMock).at(-1).url, 'http://localhost').pathname,
                calculationPath(2),
            );
            assertEqual(
                new URL(summaryCalls(fetchMock).at(-1).url, 'http://localhost').pathname,
                summaryPath(2),
            );

            buttons[1].click();
            await settle(30);
            assertEqual(sync.calls.length, 1, 'selecting the active calculation must not add another history entry');

            buttons[0].click();
            await settle(40);
            assertEqual(sync.calls.length, 2);
            assertEqual(
                JSON.stringify(sync.calls[1]),
                JSON.stringify({path: '/expense-calculator?filter=keep&calculation=1', replace: false}),
            );
        } finally {
            restore();
        }
    });
}

export async function testUnrelatedQueryParamsAreIgnoredAndPreserved() {
    const sync = createSyncRecorder();
    const mounted = await loadView(baseHandler(), {
        query: new URLSearchParams({filter: 'abc'}),
        syncUrl: sync.syncUrl,
    });
    const {view, fetchMock, restore} = mounted;
    try {
        assertEqual(sync.calls.length, 0, 'a missing calculation parameter must not rewrite the URL');
        assertEqual(detailCalls(fetchMock).length, 0);
        assertEqual(summaryCalls(fetchMock).length, 0);
        assertTrue(view.querySelector('.expense-calculator-empty') !== null);
        assertEqual(view.querySelector('.expense-calculator-list-item--active'), null);

        view.querySelector('.expense-calculator-list-item').click();
        await settle(40);
        assertEqual(
            JSON.stringify(sync.calls),
            JSON.stringify([{path: '/expense-calculator?filter=abc&calculation=1', replace: false}]),
            'unrelated query parameters should be preserved when adding the calculation parameter',
        );
    } finally {
        restore();
    }
}

export async function testCreatingCalculationPushesSelectionUrl() {
    const createdCalculation = {
        id: 3,
        title: 'New Budget',
        currency: 'EUR',
        created: '2026-12-28 12:00:00',
    };
    let created = false;
    const sync = createSyncRecorder();
    const mounted = await loadView(baseHandler({
        list: () => ({
            status: 200,
            body: {
                calculations: created ? [...CALCULATIONS, createdCalculation] : CALCULATIONS,
            },
        }),
        post: () => {
            created = true;
            return {status: 201, body: createdCalculation};
        },
        detail: (id) => {
            if (id !== createdCalculation.id) {
                return undefined;
            }
            return {status: 200, body: {calculation: createdCalculation, transactions: []}};
        },
    }), {
        query: new URLSearchParams({filter: 'keep', calculation: '1'}),
        syncUrl: sync.syncUrl,
    });
    const {view, fetchMock, restore} = mounted;
    try {
        assertEqual(sync.calls.length, 0);
        view.querySelector('.expense-calculator-add-button').click();
        const form = view.querySelector('.expense-calculator-add-form');
        form.querySelector('input[name="title"]').value = 'New Budget';
        await submitForm(form);
        await settle(60);

        assertEqual(
            JSON.stringify(sync.calls),
            JSON.stringify([{path: '/expense-calculator?filter=keep&calculation=3', replace: false}]),
            'creating a calculation should push its URL while preserving other parameters',
        );
        assertEqual(
            view.querySelector('.expense-calculator-list-item--active')?.getAttribute('data-calculation-id'),
            '3',
        );
        assertTrue(
            detailCalls(fetchMock).some((call) => (
                new URL(call.url, 'http://localhost').pathname === calculationPath(3)
            )),
            'the created calculation detail should load',
        );
        assertTrue(
            summaryCalls(fetchMock).some((call) => (
                new URL(call.url, 'http://localhost').pathname === summaryPath(3)
            )),
            'the created calculation summary should load',
        );
    } finally {
        restore();
    }
}

export async function testAddViewOpenAndCancelLeaveSelectedCalculationUrlUnchanged() {
    const sync = createSyncRecorder();
    const mounted = await loadView(baseHandler(), {
        query: new URLSearchParams({calculation: '2', filter: 'keep'}),
        syncUrl: sync.syncUrl,
    });
    const {view, fetchMock, restore} = mounted;
    try {
        assertEqual(sync.calls.length, 0);
        const detailCount = detailCalls(fetchMock).length;
        const summaryCount = summaryCalls(fetchMock).length;
        assertEqual(
            view.querySelector('.expense-calculator-list-item--active')?.getAttribute('data-calculation-id'),
            '2',
        );

        view.querySelector('.expense-calculator-add-button').click();
        assertTrue(view.querySelector('.expense-calculator-add-form') !== null);
        assertEqual(sync.calls.length, 0, 'opening the add view must not change the URL');

        view.querySelector('.expense-calculator-cancel').click();
        assertTrue(view.querySelector('.expense-calculator-calculation') !== null);
        assertEqual(
            view.querySelector('.expense-calculator-list-item--active')?.getAttribute('data-calculation-id'),
            '2',
        );
        assertEqual(sync.calls.length, 0, 'cancelling the add view must not change the URL');
        assertEqual(detailCalls(fetchMock).length, detailCount);
        assertEqual(summaryCalls(fetchMock).length, summaryCount);
    } finally {
        restore();
    }
}

export async function testViewPeriodAndTodayActionsDoNotWriteUrl() {
    await withHistoryStub(async (history) => {
        const sync = createSyncRecorder();
        const mounted = await loadView(baseHandler(), {
            query: new URLSearchParams({calculation: '1'}),
            syncUrl: sync.syncUrl,
        });
        const {view, fetchMock, restore} = mounted;
        try {
            assertEqual(sync.calls.length, 0);
            const summaryBefore = summaryCalls(fetchMock).length;
            const clickAndSettle = async (selector) => {
                const button = view.querySelector(selector);
                assertTrue(button !== null, `expected ${selector}`);
                button.click();
                await settle(20);
            };
            await clickAndSettle('.expense-calculator-view-button[data-view="annual"]');
            await clickAndSettle('.expense-calculator-previous');
            await clickAndSettle('.expense-calculator-next');
            await clickAndSettle('.expense-calculator-today');
            await clickAndSettle('.expense-calculator-view-button[data-view="weekly"]');
            await clickAndSettle('.expense-calculator-previous');
            await clickAndSettle('.expense-calculator-next');
            await clickAndSettle('.expense-calculator-today');
            await clickAndSettle('.expense-calculator-view-button[data-view="monthly"]');
            await clickAndSettle('.expense-calculator-previous');
            await clickAndSettle('.expense-calculator-next');
            await clickAndSettle('.expense-calculator-today');

            assertTrue(summaryCalls(fetchMock).length > summaryBefore, 'view and period changes should load summaries');
            assertEqual(sync.calls.length, 0, 'view and period actions must never call syncUrl');
            assertEqual(history.push.length, 0, 'view and period actions must never push history');
            assertEqual(history.replace.length, 0, 'view and period actions must never replace history');
        } finally {
            restore();
        }
    });
}

export async function testRefreshRestoresCalculationAndResetsPeriod() {
    const sync = createSyncRecorder();
    let cleanup = null;
    const first = mountView(baseHandler(), {
        query: new URLSearchParams({calculation: '1'}),
        syncUrl: sync.syncUrl,
        onCleanup: (callback) => {
            cleanup = callback;
        },
    });
    await settle(40);
    try {
        assertEqual(
            first.view.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.textContent,
            'Monthly',
        );
        assertEqual(first.view.querySelector('.expense-calculator-period-heading')?.textContent, 'December 2026');
        first.view.querySelector('.expense-calculator-view-button[data-view="weekly"]').click();
        await settle(20);
        first.view.querySelector('.expense-calculator-next').click();
        await settle(20);
        assertEqual(first.view.querySelector('.expense-calculator-period-heading')?.textContent, '2027 CW 1');
        assertTrue(typeof cleanup === 'function');
        cleanup();
    } finally {
        first.restore();
    }

    const second = mountView(baseHandler(), {
        query: new URLSearchParams({calculation: '1'}),
        syncUrl: sync.syncUrl,
    });
    await settle(40);
    try {
        assertEqual(sync.calls.length, 0, 'refresh restore must not write the URL');
        assertEqual(
            second.view.querySelector('.expense-calculator-list-item--active')?.getAttribute('data-calculation-id'),
            '1',
        );
        assertEqual(
            second.view.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.textContent,
            'Monthly',
        );
        assertEqual(second.view.querySelector('.expense-calculator-period-heading')?.textContent, 'December 2026');
        const summaries = summaryCalls(second.fetchMock);
        assertEqual(summaries.length, 1);
        const params = new URL(summaries[0].url, 'http://localhost').searchParams;
        assertEqual(params.get('view'), 'monthly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('month'), '12');
    } finally {
        second.restore();
    }

    const third = await loadView(baseHandler(), {
        query: new URLSearchParams(),
        syncUrl: sync.syncUrl,
    });
    try {
        assertTrue(third.view.querySelector('.expense-calculator-empty') !== null);
        assertEqual(third.view.querySelector('.expense-calculator-list-item--active'), null);
        assertEqual(detailCalls(third.fetchMock).length, 0);
        assertEqual(sync.calls.length, 0);
    } finally {
        third.restore();
    }
}

export async function testListFailureKeepsCalculationUrlAndShowsListError() {
    const sync = createSyncRecorder();
    const mounted = await loadView(baseHandler({
        list: () => ({status: 500, body: null}),
    }), {
        query: new URLSearchParams({filter: 'keep', calculation: '1'}),
        syncUrl: sync.syncUrl,
    });
    const {view, fetchMock, restore} = mounted;
    try {
        assertEqual(sync.calls.length, 0, 'a failed list request must keep the calculation URL');
        assertEqual(detailCalls(fetchMock).length, 0);
        assertEqual(summaryCalls(fetchMock).length, 0);
        const message = view.querySelector('.expense-calculator-sidebar .form-message');
        assertFalse(message.hidden);
        assertEqual(message.textContent, 'Something went wrong on the server. Please try again later.');
        assertTrue(view.querySelector('.expense-calculator-empty') !== null);
        assertEqual(view.querySelector('.expense-calculator-list-item'), null);
    } finally {
        restore();
    }
}

export async function testDefaultHistoryFallbackAndHistoryFailuresAreHandled() {
    await withHistoryStub(async (history) => {
        const mounted = await loadView(baseHandler(), {
            query: new URLSearchParams({filter: 'keep', calculation: '999'}),
        });
        try {
            assertEqual(history.replace.length, 1);
            assertEqual(history.replace[0].url, '/expense-calculator?filter=keep');
            assertEqual(history.push.length, 0);
            mounted.view.querySelector('.expense-calculator-list-item').click();
            await settle(40);
            assertEqual(history.push.length, 1);
            assertEqual(history.push[0].url, '/expense-calculator?filter=keep&calculation=1');
        } finally {
            mounted.restore();
        }
    });

    const originalPush = History.prototype.pushState;
    const originalReplace = History.prototype.replaceState;
    History.prototype.pushState = function () {
        throw new Error('history unavailable');
    };
    History.prototype.replaceState = function () {
        throw new Error('history unavailable');
    };
    try {
        const mounted = await loadView(baseHandler(), {
            query: new URLSearchParams({calculation: '999'}),
        });
        try {
            assertTrue(mounted.view.querySelector('.expense-calculator-empty') !== null);
            mounted.view.querySelector('.expense-calculator-list-item').click();
            await settle(40);
            assertEqual(
                mounted.view.querySelector('.expense-calculator-list-item--active')?.getAttribute('data-calculation-id'),
                '1',
            );
            assertEqual(detailCalls(mounted.fetchMock).length, 1);
        } finally {
            mounted.restore();
        }
    } finally {
        History.prototype.pushState = originalPush;
        History.prototype.replaceState = originalReplace;
    }

    const syncCalls = [];
    const mounted = await loadView(baseHandler(), {
        query: new URLSearchParams({calculation: '999'}),
        syncUrl: (path, options) => {
            syncCalls.push({path, options});
            throw new Error('sync unavailable');
        },
    });
    try {
        assertEqual(syncCalls.length, 1);
        assertEqual(syncCalls[0].path, '/expense-calculator');
        assertEqual(syncCalls[0].options.replace, true);
        assertTrue(mounted.view.querySelector('.expense-calculator-empty') !== null);
        mounted.view.querySelector('.expense-calculator-list-item').click();
        await settle(40);
        assertEqual(syncCalls.length, 2);
        assertEqual(syncCalls[1].path, '/expense-calculator?calculation=1');
        assertEqual(syncCalls[1].options.replace, false);
        assertEqual(
            mounted.view.querySelector('.expense-calculator-list-item--active')?.getAttribute('data-calculation-id'),
            '1',
        );
        assertEqual(detailCalls(mounted.fetchMock).length, 1);
    } finally {
        mounted.restore();
    }
}

export async function testStaleInitialListResponseDoesNotSyncUrl() {
    const listResponse = deferred();
    const controller = new AbortController();
    const sync = createSyncRecorder();
    const mounted = mountView((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === LIST_PATH) {
            return listResponse.promise;
        }
        return {status: 404, body: null};
    }, {
        query: new URLSearchParams({filter: 'keep', calculation: '999'}),
        syncUrl: sync.syncUrl,
        signal: controller.signal,
    });
    try {
        assertEqual(mounted.fetchMock.calls.length, 1);
        controller.abort();
        listResponse.resolve({status: 200, body: {calculations: CALCULATIONS}});
        await settle(30);
        assertEqual(sync.calls.length, 0, 'a stale list response must not rewrite the URL');
        assertEqual(detailCalls(mounted.fetchMock).length, 0);
        assertEqual(summaryCalls(mounted.fetchMock).length, 0);
        assertTrue(mounted.view.querySelector('.expense-calculator-empty') !== null);
    } finally {
        mounted.restore();
    }
}
