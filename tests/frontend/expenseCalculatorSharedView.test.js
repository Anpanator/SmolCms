import {assertDeepEqual, assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {
    assertInertAttributes,
    assertNoMarkup,
    attachHotkeyHandler,
    deferred,
    mockFetch,
    testUser,
    useFetch,
    withHistoryStub,
} from './mocks.js';
import {createExpenseCalculatorView} from '../../public/js/views/expenseCalculator.js';
import {messageForStatus} from '../../public/js/forms.js';
import {RoutePath} from '../../public/js/routes.js';
import {createSession} from '../../public/js/session.js';

const DETAIL_PATH = RoutePath.API_SHARED_EXPENSE_CALCULATION;
const SUMMARY_PATH = RoutePath.API_SHARED_EXPENSE_CALCULATION_SUMMARY;
const TOKEN = `${'a'.repeat(32)}.${'b'.repeat(64)}`;
const NOW_DEC_2026 = () => new Date(2026, 11, 28, 12, 0, 0, 0);
const CALCULATION = {
    id: 7,
    title: 'Shared Budget',
    currency: 'EUR',
    created: '2026-12-01 00:00:00',
};
const DETAIL = {calculation: CALCULATION, transactions: []};
const ZERO_TOTALS = Object.freeze({incomeCents: 0, expenseCents: 0, netCents: 0});
const MONTHLY_SUMMARY = {
    view: 'monthly',
    periods: [{
        year: 2026,
        month: 12,
        startDate: '2026-12-01',
        endDate: '2026-12-31',
        occurrences: [
            {transactionId: 10, date: '2026-12-01', type: 'expense', amountCents: 123456},
            {transactionId: 11, date: '2026-12-15', type: 'income', amountCents: 250000},
        ],
        totals: {incomeCents: 250000, expenseCents: 123456, netCents: 126544},
    }],
    total: {incomeCents: 250000, expenseCents: 123456, netCents: 126544},
};
const ALL_ARROWS = ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'];

function shareQuery(overrides = {}) {
    return new URLSearchParams({
        calculation: String(CALCULATION.id),
        share: TOKEN,
        ...overrides,
    });
}

function monthlySummary(year, month) {
    const padded = String(month).padStart(2, '0');
    const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
    return {
        view: 'monthly',
        periods: [{
            year,
            month,
            startDate: `${year}-${padded}-01`,
            endDate: `${year}-${padded}-${String(lastDay).padStart(2, '0')}`,
            occurrences: [{
                transactionId: 101,
                date: `${year}-${padded}-15`,
                type: 'expense',
                amountCents: 1234,
            }],
            totals: {incomeCents: 0, expenseCents: 1234, netCents: -1234},
        }],
        total: {incomeCents: 0, expenseCents: 1234, netCents: -1234},
    };
}

function weeklySummary(year, week) {
    return {
        view: 'weekly',
        periods: [{
            isoYear: year,
            weekNumber: week,
            startDate: `${year}-01-01`,
            endDate: `${year}-01-07`,
            occurrences: [{
                transactionId: 102,
                date: `${year}-01-03`,
                type: 'income',
                amountCents: 5000,
            }],
            totals: {incomeCents: 5000, expenseCents: 0, netCents: 5000},
        }],
        total: {incomeCents: 5000, expenseCents: 0, netCents: 5000},
    };
}

function annualSummary(year) {
    return {
        view: 'annual',
        periods: [
            {
                isoYear: year,
                weekNumber: 1,
                startDate: `${year}-01-01`,
                endDate: `${year}-01-07`,
                occurrences: [{
                    transactionId: 103,
                    date: `${year}-01-03`,
                    type: 'expense',
                    amountCents: 1234,
                }],
                totals: {...ZERO_TOTALS},
            },
            {
                isoYear: year,
                weekNumber: 2,
                startDate: `${year}-01-08`,
                endDate: `${year}-01-14`,
                occurrences: [],
                totals: {...ZERO_TOTALS},
            },
        ],
        total: {incomeCents: 0, expenseCents: 1234, netCents: -1234},
    };
}

function summaryFor(params) {
    const view = params.get('view');
    if (view === 'annual') {
        return annualSummary(Number(params.get('year')));
    }
    if (view === 'weekly') {
        return weeklySummary(Number(params.get('year')), Number(params.get('week')));
    }
    return monthlySummary(Number(params.get('year')), Number(params.get('month')));
}

function baseHandler(overrides = {}) {
    return (url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        const method = options.method ?? 'GET';
        if (parsed.pathname === DETAIL_PATH && method === 'GET') {
            if (overrides.detail !== undefined) {
                const result = overrides.detail(parsed.searchParams, parsed, options);
                if (result !== undefined) {
                    return result;
                }
            }
            return {status: 200, body: DETAIL};
        }
        if (parsed.pathname === SUMMARY_PATH && method === 'GET') {
            if (overrides.summary !== undefined) {
                const result = overrides.summary(parsed.searchParams, parsed, options);
                if (result !== undefined) {
                    return result;
                }
            }
            return {status: 200, body: summaryFor(parsed.searchParams)};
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

function mountSharedView(handler, {
    session = null,
    query = shareQuery(),
    signal = null,
    onCleanup = () => {},
    now = NOW_DEC_2026,
    syncUrl = null,
    fixture = null,
} = {}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const view = createExpenseCalculatorView({
        session,
        query,
        syncUrl,
        signal,
        onCleanup,
        now,
    });
    let hotkeys = null;
    if (fixture !== null) {
        hotkeys = attachHotkeyHandler(view);
        fixture.append(hotkeys.container);
    }
    return {
        view,
        fetchMock,
        restore() {
            hotkeys?.destroy();
            restoreFetch();
        },
    };
}

async function loadSharedView(handler, options = {}) {
    const mounted = mountSharedView(handler, options);
    await settle(40);
    return mounted;
}

function callsTo(fetchMock, path) {
    return fetchMock.calls.filter((call) => new URL(call.url, 'http://localhost').pathname === path);
}

function detailCalls(fetchMock) {
    return callsTo(fetchMock, DETAIL_PATH);
}

function summaryCalls(fetchMock) {
    return callsTo(fetchMock, SUMMARY_PATH);
}

function searchParamsOf(call) {
    return new URL(call.url, 'http://localhost').searchParams;
}

function assertOnlySharedRequests(fetchMock) {
    for (const call of fetchMock.calls) {
        const parsed = new URL(call.url, 'http://localhost');
        assertTrue(
            parsed.pathname === DETAIL_PATH || parsed.pathname === SUMMARY_PATH,
            `unexpected shared view request: ${parsed.pathname}`,
        );
        assertEqual(call.options.method ?? 'GET', 'GET', 'shared view reads must be GET requests');
        assertTrue(call.url.startsWith('/api/shared/expense-calculator/'), 'shared URLs must stay root-relative');
    }
}

function assertReadOnlyControlsAbsent(view) {
    for (const selector of [
        '.expense-calculator-sidebar',
        '.expense-calculator-add-button',
        '.expense-calculator-list-item',
        '.expense-calculator-list',
        '.expense-calculator-add-transaction',
        '.expense-calculator-share-link-button',
        '.expense-calculator-occurrence-edit',
    ]) {
        assertEqual(view.querySelector(selector), null, `${selector} must not render in shared mode`);
    }
    assertEqual(document.querySelector('.modal-backdrop'), null, 'shared mode must not open modals');
}

function assertInvalidLinkState(view) {
    const notice = view.querySelector('.expense-calculator-invalid-link');
    assertTrue(notice !== null, 'invalid share link should render a notice');
    assertEqual(notice.textContent, 'This share link is invalid or has expired.');
    assertEqual(view.querySelector('.expense-calculator-title'), null);
    assertEqual(view.querySelector('.expense-calculator-view-selector'), null);
    assertEqual(view.querySelector('.expense-calculator-period-card'), null);
    assertEqual(view.querySelector('.expense-calculator-week-grid'), null);
    assertEqual(view.querySelector('.expense-calculator-annual-summary-title'), null);
    assertTrue(view.querySelector('.expense-calculator-right-sidebar')?.hidden ?? true);
    assertReadOnlyControlsAbsent(view);
}

function pressKey(target, key, options = {}) {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
        ...options,
    });
    target.dispatchEvent(event);
    return event;
}

function syncRecorder() {
    const calls = [];
    return {
        calls,
        syncUrl(path, options = {}) {
            calls.push({path, replace: options.replace});
        },
    };
}

export async function testAnonymousSharedViewRendersDetailSummaryAndReadOnlyWorkspace() {
    const mounted = await loadSharedView(baseHandler({
        summary: () => ({status: 200, body: MONTHLY_SUMMARY}),
    }), {session: null});
    const {view, fetchMock, restore} = mounted;
    try {
        assertOnlySharedRequests(fetchMock);
        const details = detailCalls(fetchMock);
        assertEqual(details.length, 1, 'detail should load exactly once');
        assertEqual(searchParamsOf(details[0]).get('calculation'), '7');
        assertEqual(searchParamsOf(details[0]).get('share'), TOKEN);
        const summaries = summaryCalls(fetchMock);
        assertEqual(summaries.length, 1, 'summary should load once after detail');
        const summaryParams = searchParamsOf(summaries[0]);
        assertEqual(summaryParams.get('calculation'), '7');
        assertEqual(summaryParams.get('share'), TOKEN);
        assertEqual(summaryParams.get('view'), 'monthly');
        assertEqual(summaryParams.get('year'), '2026');
        assertEqual(summaryParams.get('month'), '12');
        assertEqual(summaryParams.get('week'), null);

        assertTrue(view.classList.contains('layout'));
        assertTrue(view.classList.contains('expense-calculator-page'));
        assertTrue(view.classList.contains('expense-calculator-layout'));
        assertTrue(view.classList.contains('expense-calculator-layout--shared'));
        assertEqual(view.getAttribute('aria-label'), 'Expense Calculator');
        const title = view.querySelector('.expense-calculator-title');
        assertEqual(title?.textContent, 'Shared Budget');
        assertEqual(title?.getAttribute('data-calculation-id'), '7');
        assertEqual(
            title?.closest('.expense-calculator-calculation')?.getAttribute('data-calculation-id'),
            '7',
        );
        const notice = view.querySelector('.expense-calculator-shared-notice');
        assertTrue(notice?.textContent.toLowerCase().includes('shared'));
        assertTrue(notice?.textContent.toLowerCase().includes('read-only'));
        assertReadOnlyControlsAbsent(view);

        const viewButtons = [...view.querySelectorAll('.expense-calculator-view-button')];
        assertDeepEqual(
            viewButtons.map((button) => button.textContent),
            ['Annual', 'Monthly', 'Weekly'],
        );
        assertEqual(
            viewButtons.find((button) => button.getAttribute('aria-pressed') === 'true')?.textContent,
            'Monthly',
        );
        assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'December 2026');
        assertDeepEqual(
            [...view.querySelectorAll('.expense-calculator-period-button')].map((button) => button.textContent),
            ['Previous', 'Next', 'Today'],
        );

        const rows = [...view.querySelectorAll('.expense-calculator-occurrence')];
        assertEqual(rows.length, 2);
        assertEqual(rows[0].querySelector('.expense-calculator-occurrence-date')?.textContent, '2026-12-01');
        assertEqual(rows[0].querySelector('.expense-calculator-occurrence-type')?.textContent, 'Expense');
        assertEqual(rows[0].querySelector('.expense-calculator-occurrence-amount')?.textContent, '€1,234.56');
        assertEqual(rows[1].querySelector('.expense-calculator-occurrence-type')?.textContent, 'Income');
        assertEqual(rows[1].querySelector('.expense-calculator-occurrence-amount')?.textContent, '€2,500.00');
        assertEqual(
            view.querySelector('.expense-calculator-total[data-total="income"] dd')?.textContent,
            '€2,500.00',
        );
        assertEqual(
            view.querySelector('.expense-calculator-total[data-total="expense"] dd')?.textContent,
            '€1,234.56',
        );
        assertEqual(
            view.querySelector('.expense-calculator-total[data-total="net"] dd')?.textContent,
            '€1,265.44',
        );

        const rightSidebar = view.querySelector('.expense-calculator-right-sidebar');
        assertTrue(rightSidebar !== null);
        assertTrue(rightSidebar.hidden, 'right sidebar should stay hidden outside Annual view');
        assertTrue(rightSidebar.querySelector('.expense-calculator-annual-summary')?.hidden ?? false);
    } finally {
        restore();
    }
}

export async function testSharedViewShowsSharedLoadingBeforeDetailThenSummaryLoading() {
    const detailResponse = deferred();
    const summaryResponse = deferred();
    const controller = new AbortController();
    const mounted = mountSharedView(baseHandler({
        detail: () => detailResponse.promise,
        summary: () => summaryResponse.promise,
    }), {
        session: null,
        signal: controller.signal,
    });
    const {view, fetchMock, restore} = mounted;
    try {
        assertEqual(fetchMock.calls.length, 1);
        assertEqual(new URL(fetchMock.calls[0].url, 'http://localhost').pathname, DETAIL_PATH);
        assertEqual(fetchMock.calls[0].options.signal, controller.signal);
        assertEqual(
            view.querySelector('.expense-calculator-status')?.textContent,
            'Loading shared calculation…',
        );
        assertReadOnlyControlsAbsent(view);
        assertEqual(view.querySelector('.expense-calculator-title'), null);

        detailResponse.resolve({status: 200, body: DETAIL});
        await settle(30);
        assertEqual(detailCalls(fetchMock).length, 1);
        assertEqual(summaryCalls(fetchMock).length, 1);
        assertEqual(summaryCalls(fetchMock)[0].options.signal, controller.signal);
        assertEqual(view.querySelector('.expense-calculator-title')?.textContent, 'Shared Budget');
        assertEqual(view.querySelector('.expense-calculator-summary-status')?.textContent, 'Loading summary…');
        assertFalse(view.querySelector('.expense-calculator-summary-status')?.hidden ?? true);
        assertReadOnlyControlsAbsent(view);

        summaryResponse.resolve({status: 200, body: MONTHLY_SUMMARY});
        await settle();
        assertTrue(view.querySelector('.expense-calculator-summary-status')?.hidden ?? false);
        assertEqual(view.querySelectorAll('.expense-calculator-period-card').length, 1);
        assertReadOnlyControlsAbsent(view);
        assertOnlySharedRequests(fetchMock);
    } finally {
        restore();
    }
}

export async function testSharedRequestsEncodeCalculationAndShareParameters() {
    const token = 'token+with&symbols=and/slash ü%';
    const mounted = await loadSharedView(baseHandler(), {
        query: new URLSearchParams({
            calculation: String(CALCULATION.id),
            share: token,
        }),
    });
    const {fetchMock, restore} = mounted;
    try {
        assertOnlySharedRequests(fetchMock);
        const details = detailCalls(fetchMock);
        assertEqual(details.length, 1);
        const detailUrl = new URL(details[0].url, 'http://localhost');
        assertEqual(detailUrl.searchParams.get('calculation'), '7');
        assertEqual(detailUrl.searchParams.get('share'), token);
        assertDeepEqual([...detailUrl.searchParams.keys()], ['calculation', 'share']);

        const summaries = summaryCalls(fetchMock);
        assertEqual(summaries.length, 1);
        const summaryUrl = new URL(summaries[0].url, 'http://localhost');
        assertEqual(summaryUrl.searchParams.get('calculation'), '7');
        assertEqual(summaryUrl.searchParams.get('share'), token);
        assertEqual(summaryUrl.searchParams.get('view'), 'monthly');
        assertEqual(summaryUrl.searchParams.get('year'), '2026');
        assertEqual(summaryUrl.searchParams.get('month'), '12');
        assertDeepEqual(
            [...summaryUrl.searchParams.keys()],
            ['calculation', 'share', 'view', 'year', 'month'],
        );
    } finally {
        restore();
    }
}

export async function testSharedNavigationAndKeyboardShortcutsUseSummaryOnlyWithoutUrlWrites(fixture) {
    await withHistoryStub(async (history) => {
        const sync = syncRecorder();
        const mounted = await loadSharedView(baseHandler(), {
            fixture,
            syncUrl: sync.syncUrl,
        });
        const {view, fetchMock, restore} = mounted;
        try {
            assertEqual(detailCalls(fetchMock).length, 1);
            assertEqual(summaryCalls(fetchMock).length, 1);
            assertEqual(sync.calls.length, 0);
            assertEqual(history.push.length, 0);
            assertEqual(history.replace.length, 0);

            const viewButton = (name) => view.querySelector(`.expense-calculator-view-button[data-view="${name}"]`);
            const clickAndSettle = async (selector) => {
                const button = view.querySelector(selector);
                assertTrue(button !== null, `expected ${selector}`);
                button.click();
                await settle();
            };

            await clickAndSettle('.expense-calculator-view-button[data-view="annual"]');
            assertEqual(detailCalls(fetchMock).length, 1, 'changing view must not repeat the detail request');
            assertEqual(summaryCalls(fetchMock).length, 2);
            let params = searchParamsOf(summaryCalls(fetchMock).at(-1));
            assertEqual(params.get('calculation'), '7');
            assertEqual(params.get('share'), TOKEN);
            assertEqual(params.get('view'), 'annual');
            assertEqual(params.get('year'), '2026');
            assertEqual(params.get('month'), null);
            assertEqual(params.get('week'), null);
            assertTrue(view.querySelector('.expense-calculator-week-grid') !== null);
            assertEqual(view.querySelectorAll('.expense-calculator-week-cell').length, 2);
            const rightSidebar = view.querySelector('.expense-calculator-right-sidebar');
            assertFalse(rightSidebar.hidden, 'annual view should show the right sidebar with annual totals');
            const annualSummary = rightSidebar.querySelector('.expense-calculator-annual-summary');
            assertFalse(annualSummary.hidden);
            assertEqual(
                annualSummary.querySelector('.sidebar-title')?.textContent,
                'Annual totals',
            );
            assertTrue(view.classList.contains('expense-calculator-layout--with-annual'));
            assertEqual(annualSummary.querySelectorAll('.button').length, 0);
            assertTrue(annualSummary.querySelector('.expense-calculator-total[data-total="expense"] dd')
                ?.textContent.includes('€12.34'));
            assertReadOnlyControlsAbsent(view);

            await clickAndSettle('.expense-calculator-previous');
            assertEqual(searchParamsOf(summaryCalls(fetchMock).at(-1)).get('year'), '2025');
            await clickAndSettle('.expense-calculator-next');
            assertEqual(searchParamsOf(summaryCalls(fetchMock).at(-1)).get('year'), '2026');
            await clickAndSettle('.expense-calculator-today');
            assertEqual(searchParamsOf(summaryCalls(fetchMock).at(-1)).get('year'), '2026');

            await clickAndSettle('.expense-calculator-view-button[data-view="weekly"]');
            params = searchParamsOf(summaryCalls(fetchMock).at(-1));
            assertEqual(params.get('view'), 'weekly');
            assertEqual(params.get('year'), '2026');
            assertEqual(params.get('week'), '53');
            assertEqual(params.get('month'), null);
            assertTrue(rightSidebar.hidden, 'leaving annual view should hide the right sidebar');
            assertEqual(annualSummary.children.length, 0);
            assertTrue(view.querySelector('.expense-calculator-period-card--weekly') !== null);
            assertReadOnlyControlsAbsent(view);

            await clickAndSettle('.expense-calculator-view-button[data-view="monthly"]');
            assertEqual(searchParamsOf(summaryCalls(fetchMock).at(-1)).get('month'), '12');
            assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'December 2026');

            let summaryCount = summaryCalls(fetchMock).length;
            const rightArrow = pressKey(view, 'ArrowRight');
            assertTrue(rightArrow.defaultPrevented, 'ArrowRight should navigate periods read-only');
            await settle();
            assertEqual(summaryCalls(fetchMock).length, summaryCount + 1);
            params = searchParamsOf(summaryCalls(fetchMock).at(-1));
            assertEqual(params.get('view'), 'monthly');
            assertEqual(params.get('year'), '2027');
            assertEqual(params.get('month'), '1');
            assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'January 2027');

            summaryCount = summaryCalls(fetchMock).length;
            const up = pressKey(view, 'ArrowUp');
            assertTrue(up.defaultPrevented, 'ArrowUp should switch views read-only');
            await settle();
            assertEqual(summaryCalls(fetchMock).length, summaryCount + 1);
            params = searchParamsOf(summaryCalls(fetchMock).at(-1));
            assertEqual(params.get('view'), 'annual');
            assertEqual(params.get('year'), '2027');
            assertEqual(viewButton('annual')?.getAttribute('aria-pressed'), 'true');
            assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, '2027');

            summaryCount = summaryCalls(fetchMock).length;
            const down = pressKey(view, 'ArrowDown');
            assertTrue(down.defaultPrevented, 'ArrowDown should switch views read-only');
            await settle();
            assertEqual(summaryCalls(fetchMock).length, summaryCount + 1);
            assertEqual(searchParamsOf(summaryCalls(fetchMock).at(-1)).get('view'), 'monthly');

            summaryCount = summaryCalls(fetchMock).length;
            const left = pressKey(view, 'ArrowLeft');
            assertTrue(left.defaultPrevented, 'ArrowLeft should navigate periods read-only');
            await settle();
            assertEqual(summaryCalls(fetchMock).length, summaryCount + 1);
            params = searchParamsOf(summaryCalls(fetchMock).at(-1));
            assertEqual(params.get('year'), '2026');
            assertEqual(params.get('month'), '12');

            assertEqual(detailCalls(fetchMock).length, 1, 'navigation must keep detail at one call');
            assertOnlySharedRequests(fetchMock);
            for (const call of summaryCalls(fetchMock)) {
                const callParams = searchParamsOf(call);
                assertEqual(callParams.get('calculation'), '7');
                assertEqual(callParams.get('share'), TOKEN);
            }
            assertEqual(sync.calls.length, 0, 'shared navigation must never call syncUrl');
            assertEqual(history.push.length, 0, 'shared navigation must never push history');
            assertEqual(history.replace.length, 0, 'shared navigation must never replace history');
            assertReadOnlyControlsAbsent(view);
        } finally {
            restore();
        }
    });
}

export async function testDetail404AndInvalidDetailResponseShowInvalidLinkState() {
    const cases = [
        {name: '404', detail: () => ({status: 404, body: null})},
        {name: '200 null body', detail: () => ({status: 200, body: null})},
        {name: '200 malformed calculation', detail: () => ({status: 200, body: {calculation: null, transactions: []}})},
    ];
    for (const entry of cases) {
        const sync = syncRecorder();
        const mounted = await loadSharedView(baseHandler({detail: entry.detail}), {
            session: null,
            syncUrl: sync.syncUrl,
        });
        const {view, fetchMock, restore} = mounted;
        try {
            assertOnlySharedRequests(fetchMock);
            assertEqual(detailCalls(fetchMock).length, 1, `${entry.name}: detail should be attempted`);
            assertEqual(summaryCalls(fetchMock).length, 0, `${entry.name}: invalid detail must not load summary`);
            assertEqual(searchParamsOf(detailCalls(fetchMock)[0]).get('share'), TOKEN);
            assertInvalidLinkState(view);
            assertEqual(sync.calls.length, 0);
            assertEqual(fetchMock.calls.some((call) => call.url.startsWith(RoutePath.LOGIN)), false);
        } finally {
            restore();
        }
    }
}

export async function testMissingOrMalformedCalculationShowsInvalidWithoutFetching() {
    const queries = [
        ['missing', new URLSearchParams({share: TOKEN})],
        ['empty', new URLSearchParams({share: TOKEN, calculation: ''})],
        ['zero', new URLSearchParams({share: TOKEN, calculation: '0'})],
        ['negative', new URLSearchParams({share: TOKEN, calculation: '-1'})],
        ['non-numeric', new URLSearchParams({share: TOKEN, calculation: 'abc'})],
        ['leading zero', new URLSearchParams({share: TOKEN, calculation: '01'})],
        ['decimal', new URLSearchParams({share: TOKEN, calculation: '1.5'})],
        ['overflow', new URLSearchParams({share: TOKEN, calculation: '9007199254740992'})],
    ];
    for (const [label, query] of queries) {
        const sync = syncRecorder();
        const fetchMock = mockFetch(() => {
            throw new Error(`${label}: malformed calculation must not fetch`);
        });
        const restore = useFetch(fetchMock);
        try {
            const view = createExpenseCalculatorView({
                session: null,
                query,
                syncUrl: sync.syncUrl,
                now: NOW_DEC_2026,
            });
            await settle();
            assertEqual(fetchMock.calls.length, 0, `${label}: no request should be made`);
            assertInvalidLinkState(view);
            assertEqual(sync.calls.length, 0);
        } finally {
            restore();
        }
    }

    const malformed = await loadSharedView(baseHandler({
        detail: () => ({status: 404, body: null}),
    }), {
        query: new URLSearchParams({
            calculation: String(CALCULATION.id),
            share: 'not-a-valid-token',
        }),
    });
    try {
        assertOnlySharedRequests(malformed.fetchMock);
        assertEqual(detailCalls(malformed.fetchMock).length, 1);
        assertEqual(searchParamsOf(detailCalls(malformed.fetchMock)[0]).get('share'), 'not-a-valid-token');
        assertEqual(summaryCalls(malformed.fetchMock).length, 0);
        assertInvalidLinkState(malformed.view);
    } finally {
        malformed.restore();
    }
}

export async function testEmptyShareParameterKeepsOwnerBehavior() {
    const fetchMock = mockFetch(() => {
        throw new Error('anonymous empty share must stay denied without fetching');
    });
    const restore = useFetch(fetchMock);
    try {
        const view = createExpenseCalculatorView({
            session: null,
            query: new URLSearchParams({calculation: '7', share: ''}),
            now: NOW_DEC_2026,
        });
        await settle();
        assertTrue(view.classList.contains('expense-calculator-denied-page'));
        assertEqual(view.querySelector('.expense-calculator-invalid-link'), null);
        assertEqual(fetchMock.calls.length, 0);
    } finally {
        restore();
    }
}

export async function testSummary404TransitionsToInvalidStateAndClearsData() {
    const direct = await loadSharedView(baseHandler({
        summary: () => ({status: 404, body: null}),
    }), {session: null});
    try {
        assertOnlySharedRequests(direct.fetchMock);
        assertEqual(detailCalls(direct.fetchMock).length, 1);
        assertEqual(summaryCalls(direct.fetchMock).length, 1);
        assertInvalidLinkState(direct.view);
    } finally {
        direct.restore();
    }

    let summaryRequests = 0;
    const afterOpen = await loadSharedView(baseHandler({
        summary: () => {
            summaryRequests++;
            if (summaryRequests === 1) {
                return {status: 200, body: MONTHLY_SUMMARY};
            }
            return {status: 404, body: null};
        },
    }), {session: null});
    const {view, fetchMock, restore} = afterOpen;
    try {
        assertEqual(view.querySelector('.expense-calculator-title')?.textContent, 'Shared Budget');
        assertEqual(view.querySelectorAll('.expense-calculator-occurrence').length, 2);
        view.querySelector('.expense-calculator-next').click();
        await settle();
        assertEqual(detailCalls(fetchMock).length, 1, 'summary failure must not reload detail');
        assertEqual(summaryCalls(fetchMock).length, 2);
        assertInvalidLinkState(view);
        assertOnlySharedRequests(fetchMock);
    } finally {
        restore();
    }
}

export async function testLoggedInVisitorsGetSameReadOnlySharedView() {
    const sessions = [
        ['anonymous', null],
        ['below novice', {getUser: () => testUser({id: 2, accessLevel: 1})}],
        ['novice non-owner', {getUser: () => testUser({id: 3, accessLevel: 100})}],
        ['owner admin', {getUser: () => testUser({id: 1, accessLevel: 600})}],
    ];
    for (const [label, session] of sessions) {
        const mounted = await loadSharedView(baseHandler(), {session});
        const {view, fetchMock, restore} = mounted;
        try {
            assertOnlySharedRequests(fetchMock);
            assertEqual(detailCalls(fetchMock).length, 1, `${label}: shared detail should load`);
            assertEqual(summaryCalls(fetchMock).length, 1, `${label}: shared summary should load`);
            assertTrue(view.classList.contains('expense-calculator-layout--shared'), `${label}: shared layout class`);
            assertEqual(view.querySelector('.expense-calculator-title')?.textContent, 'Shared Budget');
            assertEqual(view.querySelectorAll('.expense-calculator-period-card').length, 1);
            assertReadOnlyControlsAbsent(view);
            assertEqual(document.querySelector('.modal-backdrop'), null);
        } finally {
            restore();
        }
    }
}

export async function testSharedDetailErrorsShowMainErrorMessageWithoutRedirect() {
    const cases = [
        ['500', () => ({status: 500, body: null}), messageForStatus(500)],
        ['401', () => ({status: 401, body: null}), messageForStatus(401)],
        ['network', () => {
            throw new Error('offline');
        }, messageForStatus(0)],
    ];
    for (const [label, detail, expectedMessage] of cases) {
        await withHistoryStub(async (history) => {
            const sync = syncRecorder();
            const redirects = [];
            const session = createSession({
                onUnauthorized: (url) => redirects.push(url),
            });
            session.setUser(testUser({id: 1, accessLevel: 600}));
            const mounted = await loadSharedView(baseHandler({detail}), {
                session,
                syncUrl: sync.syncUrl,
            });
            const {view, fetchMock, restore} = mounted;
            try {
                assertOnlySharedRequests(fetchMock);
                assertEqual(detailCalls(fetchMock).length, 1, `${label}: detail requested once`);
                assertEqual(summaryCalls(fetchMock).length, 0, `${label}: no summary after detail error`);
                const message = view.querySelector('.expense-calculator-calculation .form-message');
                assertTrue(message !== null, `${label}: main error message should render`);
                assertFalse(message.hidden);
                assertEqual(message.textContent, expectedMessage);
                assertEqual(view.querySelector('.expense-calculator-title'), null);
                assertEqual(view.querySelector('.expense-calculator-invalid-link'), null);
                assertReadOnlyControlsAbsent(view);
                assertEqual(sync.calls.length, 0, `${label}: no URL sync`);
                assertEqual(history.push.length, 0, `${label}: no history push`);
                assertEqual(history.replace.length, 0, `${label}: no history replace`);
                assertEqual(redirects.length, 0, `${label}: shared errors must not call the 401 redirect`);
                assertTrue(session.getUser() !== null, `${label}: owner session must stay untouched`);
                assertEqual(
                    fetchMock.calls.some((call) => new URL(call.url, 'http://localhost').pathname === RoutePath.LOGIN),
                    false,
                    `${label}: shared detail errors must not redirect to login`,
                );
            } finally {
                session.dispose();
                restore();
            }
        });
    }
}

export async function testSharedSummaryErrorsUseSummaryErrorAreaAndRecover() {
    let summaryRequests = 0;
    const mounted = await loadSharedView(baseHandler({
        summary: () => {
            summaryRequests++;
            if (summaryRequests === 1) {
                return {status: 500, body: null};
            }
            return undefined;
        },
    }), {session: null});
    const {view, fetchMock, restore} = mounted;
    try {
        assertEqual(view.querySelector('.expense-calculator-title')?.textContent, 'Shared Budget');
        const message = view.querySelector('.expense-calculator-calculation .form-message');
        assertFalse(message.hidden);
        assertEqual(message.textContent, messageForStatus(500));
        assertEqual(view.querySelector('.expense-calculator-period-card'), null);
        assertTrue(view.querySelector('.expense-calculator-right-sidebar').hidden);
        assertReadOnlyControlsAbsent(view);

        view.querySelector('.expense-calculator-next').click();
        await settle();
        assertEqual(summaryRequests, 2);
        assertTrue(view.querySelector('.expense-calculator-calculation .form-message').hidden);
        assertEqual(view.querySelectorAll('.expense-calculator-period-card').length, 1);
        assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'January 2027');
        assertEqual(detailCalls(fetchMock).length, 1);
        assertOnlySharedRequests(fetchMock);
    } finally {
        restore();
    }

    const invalidResponse = await loadSharedView(baseHandler({
        summary: () => ({status: 200, body: {view: 'monthly'}}),
    }), {session: null});
    try {
        assertEqual(invalidResponse.view.querySelector('.expense-calculator-title')?.textContent, 'Shared Budget');
        const message = invalidResponse.view.querySelector('.expense-calculator-calculation .form-message');
        assertFalse(message.hidden);
        assertEqual(message.textContent, 'The server returned an invalid summary response.');
        assertEqual(invalidResponse.view.querySelector('.expense-calculator-invalid-link'), null);
        assertEqual(invalidResponse.view.querySelector('.expense-calculator-period-card'), null);
        assertReadOnlyControlsAbsent(invalidResponse.view);
    } finally {
        invalidResponse.restore();
    }

    const unauthorized = await loadSharedView(baseHandler({
        summary: () => ({status: 401, body: null}),
    }), {session: null});
    try {
        const message = unauthorized.view.querySelector('.expense-calculator-calculation .form-message');
        assertFalse(message.hidden);
        assertEqual(message.textContent, messageForStatus(401));
        assertEqual(unauthorized.view.querySelector('.expense-calculator-title')?.textContent, 'Shared Budget');
        assertEqual(unauthorized.view.querySelector('.expense-calculator-invalid-link'), null);
        assertOnlySharedRequests(unauthorized.fetchMock);
        assertReadOnlyControlsAbsent(unauthorized.view);
    } finally {
        unauthorized.restore();
    }
}

export async function testSharedStaleResponsesAbortAndTeardownDoNotUpdateDom() {
    const summaryRequests = [];
    const staleMounted = await loadSharedView(baseHandler({
        summary: () => {
            const request = {params: null, deferred: deferred()};
            summaryRequests.push(request);
            return request.deferred.promise;
        },
    }), {session: null});
    const {view, fetchMock, restore} = staleMounted;
    try {
        assertEqual(summaryRequests.length, 1);
        assertTrue(view.querySelector('.expense-calculator-summary-status')?.hidden === false);
        view.querySelector('.expense-calculator-next').click();
        await settle();
        assertEqual(summaryRequests.length, 2);
        summaryRequests[1].deferred.resolve({status: 200, body: monthlySummary(2027, 1)});
        await settle(30);
        assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'January 2027');
        assertEqual(
            view.querySelector('.expense-calculator-occurrence-date')?.textContent,
            '2027-01-15',
        );

        summaryRequests[0].deferred.resolve({status: 200, body: monthlySummary(2026, 12)});
        await settle(30);
        assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'January 2027');
        assertEqual(
            view.querySelector('.expense-calculator-occurrence-date')?.textContent,
            '2027-01-15',
            'a stale summary response must not overwrite the current period',
        );

        view.querySelector('.expense-calculator-next').click();
        await settle();
        assertEqual(summaryRequests.length, 3);
        view.querySelector('.expense-calculator-next').click();
        await settle();
        assertEqual(summaryRequests.length, 4);
        summaryRequests[3].deferred.resolve({status: 200, body: monthlySummary(2027, 3)});
        await settle(30);
        assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'March 2027');
        summaryRequests[2].deferred.resolve({status: 404, body: null});
        await settle(30);
        assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'March 2027');
        assertEqual(
            view.querySelector('.expense-calculator-occurrence-date')?.textContent,
            '2027-03-15',
        );
        assertEqual(view.querySelector('.expense-calculator-invalid-link'), null);
        assertEqual(detailCalls(fetchMock).length, 1);
        assertOnlySharedRequests(fetchMock);
    } finally {
        restore();
    }

    const detailResponse = deferred();
    const detailController = new AbortController();
    const abortedDetail = mountSharedView(baseHandler({
        detail: () => detailResponse.promise,
    }), {
        session: null,
        signal: detailController.signal,
    });
    try {
        assertEqual(abortedDetail.fetchMock.calls.length, 1);
        assertEqual(abortedDetail.fetchMock.calls[0].options.signal, detailController.signal);
        const before = abortedDetail.view.innerHTML;
        detailController.abort();
        detailResponse.resolve({status: 200, body: DETAIL});
        await settle(30);
        assertEqual(abortedDetail.view.innerHTML, before, 'aborted detail must not update the DOM');
        assertEqual(summaryCalls(abortedDetail.fetchMock).length, 0);
        assertReadOnlyControlsAbsent(abortedDetail.view);
    } finally {
        abortedDetail.restore();
    }

    const summaryResponse = deferred();
    const summaryController = new AbortController();
    const abortedSummary = await loadSharedView(baseHandler({
        summary: () => summaryResponse.promise,
    }), {
        session: null,
        signal: summaryController.signal,
        onCleanup: () => {},
    });
    try {
        assertEqual(summaryCalls(abortedSummary.fetchMock).length, 1);
        assertEqual(summaryCalls(abortedSummary.fetchMock)[0].options.signal, summaryController.signal);
        const before = abortedSummary.view.innerHTML;
        summaryController.abort();
        summaryResponse.resolve({status: 200, body: MONTHLY_SUMMARY});
        await settle(30);
        assertEqual(abortedSummary.view.innerHTML, before, 'aborted summary must not update the DOM');
        assertEqual(abortedSummary.view.querySelectorAll('.expense-calculator-occurrence').length, 0);
        assertFalse(abortedSummary.view.querySelector('.expense-calculator-summary-status')?.hidden ?? true);
    } finally {
        abortedSummary.restore();
    }

    let cleanup = null;
    const cleanupDetailResponse = deferred();
    const cleanedDetail = mountSharedView(baseHandler({
        detail: () => cleanupDetailResponse.promise,
    }), {
        session: null,
        onCleanup: (callback) => {
            cleanup = callback;
        },
    });
    try {
        assertTrue(typeof cleanup === 'function');
        const before = cleanedDetail.view.innerHTML;
        cleanup();
        cleanupDetailResponse.resolve({status: 200, body: DETAIL});
        await settle(30);
        assertEqual(cleanedDetail.view.innerHTML, before, 'cleaned-up detail must not update the DOM');
        assertEqual(summaryCalls(cleanedDetail.fetchMock).length, 0);
        for (const key of ALL_ARROWS) {
            const event = pressKey(cleanedDetail.view, key);
            assertFalse(event.defaultPrevented, `${key} must be ignored after cleanup`);
        }
    } finally {
        cleanedDetail.restore();
    }

    let summaryCleanup = null;
    const cleanupSummaryResponse = deferred();
    const cleanedSummary = mountSharedView(baseHandler({
        summary: () => cleanupSummaryResponse.promise,
    }), {
        session: null,
        onCleanup: (callback) => {
            summaryCleanup = callback;
        },
    });
    try {
        await settle(40);
        assertTrue(typeof summaryCleanup === 'function');
        assertEqual(summaryCalls(cleanedSummary.fetchMock).length, 1);
        const before = cleanedSummary.view.innerHTML;
        summaryCleanup();
        cleanupSummaryResponse.resolve({status: 200, body: MONTHLY_SUMMARY});
        await settle(30);
        assertEqual(cleanedSummary.view.innerHTML, before, 'cleaned-up summary must not update the DOM');
        assertEqual(cleanedSummary.view.querySelectorAll('.expense-calculator-occurrence').length, 0);
    } finally {
        cleanedSummary.restore();
    }
}

export async function testSharedHotkeysDoNothingWhileLoadingAndInvalid() {
    const detailResponse = deferred();
    const loading = mountSharedView(baseHandler({
        detail: () => detailResponse.promise,
    }), {session: null});
    try {
        const callsBefore = loading.fetchMock.calls.length;
        for (const key of ALL_ARROWS) {
            const event = pressKey(loading.view, key);
            assertFalse(event.defaultPrevented, `${key} must not navigate while detail loads`);
        }
        await settle();
        assertEqual(loading.fetchMock.calls.length, callsBefore);
        assertEqual(loading.view.querySelector('.expense-calculator-status')?.textContent, 'Loading shared calculation…');
    } finally {
        loading.restore();
    }

    const invalid = await loadSharedView(baseHandler({
        detail: () => ({status: 404, body: null}),
    }), {session: null});
    try {
        const callsBefore = invalid.fetchMock.calls.length;
        for (const key of ALL_ARROWS) {
            const event = pressKey(invalid.view, key);
            assertFalse(event.defaultPrevented, `${key} must not navigate in invalid state`);
        }
        await settle();
        assertEqual(invalid.fetchMock.calls.length, callsBefore);
        assertInvalidLinkState(invalid.view);
    } finally {
        invalid.restore();
    }
}

export async function testSharedHostileTextRendersAsText() {
    delete window.__hostileSharedExpense;
    const hostileTitle = '<img src=x onerror="window.__hostileSharedExpense = 1">Shared <script>window.__hostileSharedExpense = 1</script>';
    const mounted = await loadSharedView(baseHandler({
        detail: () => ({
            status: 200,
            body: {
                calculation: {...CALCULATION, title: hostileTitle},
                transactions: [],
            },
        }),
        summary: () => ({status: 200, body: MONTHLY_SUMMARY}),
    }), {session: null});
    const {view, restore} = mounted;
    try {
        assertEqual(view.querySelector('.expense-calculator-title')?.textContent, hostileTitle);
        assertNoMarkup(view);
        assertInertAttributes(view);
        assertEqual(window.__hostileSharedExpense, undefined, 'hostile shared calculation text must not execute');
        assertReadOnlyControlsAbsent(view);
    } finally {
        delete window.__hostileSharedExpense;
        restore();
    }
}
