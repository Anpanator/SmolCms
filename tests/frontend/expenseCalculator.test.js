import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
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
import {messageForStatus} from '../../public/js/forms.js';
import {RoutePath} from '../../public/js/routes.js';
import {LIMITS} from '../../public/js/validation.js';

const CALCULATIONS_PATH = RoutePath.API_EXPENSE_CALCULATIONS;
const CALCULATIONS = [
    {id: 1, title: 'Household', currency: 'EUR', created: '2026-01-01 00:00:00'},
    {id: 2, title: 'Travel', currency: 'EUR', created: '2026-01-02 00:00:00'},
];
const NOW_DEC_2026 = () => new Date(2026, 11, 28, 12, 0, 0, 0);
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
            {transactionId: 12, date: '2026-12-20', type: 'expense', amountCents: 500},
        ],
        totals: {incomeCents: 250000, expenseCents: 123956, netCents: 126044},
    }],
    total: {incomeCents: 250000, expenseCents: 123956, netCents: 126044},
};
const WEEKLY_SUMMARY = {
    view: 'weekly',
    periods: [{
        isoYear: 2026,
        weekNumber: 53,
        startDate: '2026-12-28',
        endDate: '2027-01-03',
        occurrences: [
            {transactionId: 21, date: '2026-12-29', type: 'expense', amountCents: 5000},
            {transactionId: 22, date: '2027-01-02', type: 'income', amountCents: 10000},
        ],
        totals: {incomeCents: 10000, expenseCents: 5000, netCents: 5000},
    }],
    total: {incomeCents: 10000, expenseCents: 5000, netCents: 5000},
};
const ANNUAL_TOTAL = {incomeCents: 10000000, expenseCents: 250000, netCents: 9750000};

function calculationPath(id) {
    return RoutePath.API_EXPENSE_CALCULATION.replace('{calculationId}', String(id));
}

function summaryPath(id) {
    return RoutePath.API_EXPENSE_CALCULATION_SUMMARY.replace('{calculationId}', String(id));
}

function detailsFor(calculation) {
    return {calculation, transactions: []};
}

function monthBounds(year, month) {
    const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
    return {
        startDate: `${year}-${String(month).padStart(2, '0')}-01`,
        endDate: `${year}-${String(month).padStart(2, '0')}-${String(lastDay).padStart(2, '0')}`,
    };
}

function isoWeekBounds(year, week) {
    const januaryFourth = new Date(Date.UTC(year, 0, 4));
    const day = januaryFourth.getUTCDay() || 7;
    const monday = new Date(januaryFourth);
    monday.setUTCDate(januaryFourth.getUTCDate() - (day - 1) + (week - 1) * 7);
    const sunday = new Date(monday);
    sunday.setUTCDate(monday.getUTCDate() + 6);
    return {
        startDate: monday.toISOString().slice(0, 10),
        endDate: sunday.toISOString().slice(0, 10),
    };
}

function isoWeeksInYear(year) {
    const december28 = new Date(Date.UTC(year, 11, 28));
    const day = december28.getUTCDay() || 7;
    const thursday = new Date(december28);
    thursday.setUTCDate(december28.getUTCDate() + 4 - day);
    const yearStart = new Date(Date.UTC(year, 0, 1));
    return Math.ceil((((thursday.getTime() - yearStart.getTime()) / 86400000) + 1) / 7);
}

function emptySummaryFor(params) {
    const view = params.get('view');
    if (view === 'annual') {
        const year = Number(params.get('year'));
        const periods = Array.from({length: isoWeeksInYear(year)}, (_, index) => ({
            isoYear: year,
            weekNumber: index + 1,
            ...isoWeekBounds(year, index + 1),
            occurrences: [],
            totals: {...ZERO_TOTALS},
        }));
        return {view: 'annual', periods, total: {...ZERO_TOTALS}};
    }
    if (view === 'weekly') {
        const year = Number(params.get('year'));
        const week = Number(params.get('week'));
        return {
            view: 'weekly',
            periods: [{
                isoYear: year,
                weekNumber: week,
                ...isoWeekBounds(year, week),
                occurrences: [],
                totals: {...ZERO_TOTALS},
            }],
            total: {...ZERO_TOTALS},
        };
    }
    const year = Number(params.get('year'));
    const month = Number(params.get('month'));
    return {
        view: 'monthly',
        periods: [{
            year,
            month,
            ...monthBounds(year, month),
            occurrences: [],
            totals: {...ZERO_TOTALS},
        }],
        total: {...ZERO_TOTALS},
    };
}

function monthlySummary(year, month, occurrences = []) {
    const totals = sumOccurrences(occurrences);
    return {
        view: 'monthly',
        periods: [{
            year,
            month,
            ...monthBounds(year, month),
            occurrences,
            totals,
        }],
        total: totals,
    };
}

function sumOccurrences(occurrences) {
    const incomeCents = occurrences
        .filter((occurrence) => occurrence.type === 'income')
        .reduce((total, occurrence) => total + occurrence.amountCents, 0);
    const expenseCents = occurrences
        .filter((occurrence) => occurrence.type !== 'income')
        .reduce((total, occurrence) => total + occurrence.amountCents, 0);
    return {incomeCents, expenseCents, netCents: incomeCents - expenseCents};
}

function annualSummary(year, occurrencesByWeek = {}, total = ANNUAL_TOTAL) {
    const periods = Array.from({length: isoWeeksInYear(year)}, (_, index) => {
        const weekNumber = index + 1;
        return {
            isoYear: year,
            weekNumber,
            ...isoWeekBounds(year, weekNumber),
            occurrences: occurrencesByWeek[weekNumber] ?? [],
        };
    });
    return {view: 'annual', periods, total};
}

function baseHandler(overrides = {}) {
    return (url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        const method = options.method ?? 'GET';
        if (parsed.pathname === CALCULATIONS_PATH && method === 'GET') {
            if (overrides.list !== undefined) {
                return overrides.list(parsed, options);
            }
            return {status: 200, body: {calculations: overrides.calculations ?? CALCULATIONS}};
        }
        if (parsed.pathname === CALCULATIONS_PATH && method === 'POST') {
            if (overrides.post !== undefined) {
                return overrides.post(parsed, options);
            }
            return {status: 500, body: null};
        }
        const detailMatch = /^\/api\/expense-calculator\/calculations\/([0-9]+)$/.exec(parsed.pathname);
        if (detailMatch !== null && method === 'GET') {
            if (overrides.detail !== undefined) {
                const result = overrides.detail(Number(detailMatch[1]), parsed, options);
                if (result !== undefined) {
                    return result;
                }
            }
            const id = Number(detailMatch[1]);
            const calculation = (overrides.calculations ?? CALCULATIONS).find((entry) => entry.id === id)
                ?? {id, title: `Calculation ${id}`, currency: 'EUR', created: ''};
            return {status: 200, body: detailsFor(calculation)};
        }
        const summaryMatch = /^\/api\/expense-calculator\/calculations\/([0-9]+)\/summary$/.exec(parsed.pathname);
        if (summaryMatch !== null && method === 'GET') {
            if (overrides.summary !== undefined) {
                const result = overrides.summary(Number(summaryMatch[1]), parsed.searchParams, options);
                if (result !== undefined) {
                    return result;
                }
            }
            return {status: 200, body: overrides.emptySummary ?? emptySummaryFor(parsed.searchParams)};
        }
        if (overrides.other !== undefined) {
            const result = overrides.other(parsed, options);
            if (result !== undefined) {
                return result;
            }
        }
        return {status: 200, body: null};
    };
}

function mountView(handler, {
    accessLevel = 100,
    signal = null,
    onCleanup = () => {},
    now = NOW_DEC_2026,
    session = undefined,
    query = new URLSearchParams(),
    syncUrl = () => {},
} = {}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const view = createExpenseCalculatorView({
        session: session ?? {getUser: () => testUser({accessLevel})},
        signal,
        onCleanup,
        now,
        query,
        syncUrl,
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

function summaryCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        /\/summary$/.test(new URL(call.url, 'http://localhost').pathname)
    ));
}

function lastSummaryParams(fetchMock) {
    const calls = summaryCalls(fetchMock);
    assertTrue(calls.length > 0, 'expected a summary request');
    return new URL(calls.at(-1).url, 'http://localhost').searchParams;
}

function totalText(root, key) {
    return {
        label: root.querySelector(`.expense-calculator-total[data-total="${key}"] dt`)?.textContent,
        value: root.querySelector(`.expense-calculator-total[data-total="${key}"] dd`)?.textContent,
    };
}

function occurrenceRows(root) {
    return [...root.querySelectorAll('.expense-calculator-occurrence')].map((row) => [
        row.querySelector('.expense-calculator-occurrence-date')?.textContent,
        row.querySelector('.expense-calculator-occurrence-type')?.textContent,
        row.querySelector('.expense-calculator-occurrence-amount')?.textContent,
    ]);
}

async function openFirstCalculation(mounted) {
    const first = mounted.view.querySelector('.expense-calculator-list-item');
    assertTrue(first !== null, 'expected a calculation in the sidebar');
    first.click();
    await settle(30);
}

export async function testDeniedViewShowsPermissionNoticeWithoutRequests() {
    const sessions = [
        ['anonymous', {getUser: () => null}],
        ['below novice', {getUser: () => testUser({accessLevel: 99})}],
    ];
    for (const [label, session] of sessions) {
        const fetchMock = mockFetch(() => {
            throw new Error('denied expense calculator must not call APIs');
        });
        const restore = useFetch(fetchMock);
        try {
            const view = createExpenseCalculatorView({session, now: NOW_DEC_2026});
            assertTrue(view.classList.contains('expense-calculator-denied-page'), `${label} should see the denied page`);
            assertEqual(view.querySelector('h1.page-title')?.textContent, 'Expense Calculator');
            const notice = view.querySelector('.expense-calculator-denied');
            assertTrue(notice !== null, `${label} should see a permission notice`);
            assertTrue(notice.textContent.toLowerCase().includes('permission'));
            assertEqual(view.querySelector('.expense-calculator-add-button'), null);
            assertEqual(fetchMock.calls.length, 0, `${label} must not make API requests`);
        } finally {
            restore();
        }
    }
}

export async function testLayoutUsesSharedSidebarColumnsAndStructure() {
    const mounted = await loadView(baseHandler());
    const {view, restore} = mounted;
    try {
        assertTrue(view.classList.contains('layout'), 'the page should use the shared layout grid');
        assertTrue(view.classList.contains('expense-calculator-layout'));
        assertTrue(view.classList.contains('expense-calculator-page'));

        const sidebar = view.querySelector(':scope > .expense-calculator-sidebar');
        assertTrue(sidebar !== null, 'the calculations sidebar should be a direct layout child');
        assertEqual(sidebar.tagName, 'ASIDE');
        assertTrue(sidebar.classList.contains('sidebar'), 'the calculations sidebar should use shared sidebar styling');
        assertEqual(sidebar.getAttribute('aria-label'), 'Calculations');
        assertEqual(sidebar.querySelector('.sidebar-title')?.textContent, 'Calculations');

        const main = view.querySelector(':scope > .expense-calculator-main');
        assertTrue(main !== null, 'the main workspace should occupy the content column');
        assertTrue(main.classList.contains('content'));
        assertEqual(view.querySelector('.expense-calculator-page-title'), null,
            'the page should not render an Expense Calculator header in the main area');
        assertEqual(view.querySelector('.expense-calculator-page-header'), null,
            'the removed page header markup should not be rendered');

        const rightSidebar = view.querySelector(':scope > .expense-calculator-right-sidebar');
        assertTrue(rightSidebar !== null, 'the actions sidebar should be a direct layout child');
        assertEqual(rightSidebar.tagName, 'ASIDE');
        assertTrue(rightSidebar.classList.contains('sidebar'), 'the right sidebar should use shared sidebar styling');
        assertEqual(rightSidebar.getAttribute('aria-label'), 'Actions');
        assertFalse(rightSidebar.hidden, 'the right sidebar should always be visible');
        const addTransaction = rightSidebar.querySelector('.expense-calculator-add-transaction');
        assertTrue(addTransaction !== null, 'Add Transaction should live in the right sidebar');
        assertEqual(addTransaction.textContent, 'Add Transaction');
        assertEqual(addTransaction.getAttribute('type'), 'button');
        assertTrue(addTransaction.disabled, 'Add Transaction should be disabled until a calculation is open');
        const annualSummary = rightSidebar.querySelector('.expense-calculator-annual-summary');
        assertTrue(annualSummary !== null, 'annual totals should render inside the right sidebar');
        assertEqual(annualSummary.parentElement, rightSidebar);
        assertTrue(annualSummary.hidden, 'annual totals should stay hidden outside the annual view');
    } finally {
        restore();
    }
}

export async function testSidebarLoadsCalculationsAndOpensSelectedWithSummary() {
    const listResponse = deferred();
    const detailResponse = deferred();
    const summaryResponse = deferred();
    const controller = new AbortController();
    const {view, fetchMock, restore} = mountView((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === CALCULATIONS_PATH && (options.method ?? 'GET') === 'GET') {
            return listResponse.promise;
        }
        if (parsed.pathname === calculationPath(2)) {
            return detailResponse.promise;
        }
        if (parsed.pathname === summaryPath(2)) {
            return summaryResponse.promise;
        }
        return {status: 404, body: null};
    }, {signal: controller.signal});
    try {
        assertEqual(fetchMock.calls.length, 1);
        assertEqual(fetchMock.calls[0].url, CALCULATIONS_PATH);
        assertEqual(fetchMock.calls[0].options.method ?? 'GET', 'GET');
        assertEqual(fetchMock.calls[0].options.signal, controller.signal,
            'the list read should forward the view signal');
        const listStatus = view.querySelector('.expense-calculator-list-status');
        assertEqual(listStatus.textContent, 'Loading calculations…');
        assertFalse(listStatus.hidden);
        assertTrue(view.querySelector('.expense-calculator-list').hidden);
        assertTrue(view.querySelector('.expense-calculator-empty') !== null,
            'the main area should start with an empty state');
        assertFalse(view.querySelector('.expense-calculator-right-sidebar').hidden,
            'the right sidebar should stay visible while calculations load');
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled,
            'Add Transaction should be disabled while no calculation is open');

        listResponse.resolve({status: 200, body: {calculations: CALCULATIONS}});
        await settle();
        assertTrue(listStatus.hidden);
        const buttons = [...view.querySelectorAll('.expense-calculator-list-item')];
        assertEqual(buttons.map((button) => button.textContent).join('|'), 'Household|Travel');
        assertTrue(buttons.every((button) => button.tagName === 'BUTTON' && button.type === 'button'));
        assertEqual(
            buttons.filter((button) => button.classList.contains('expense-calculator-list-item--active')).length,
            0,
            'no calculation should start selected',
        );

        buttons[1].click();
        await settle();
        assertEqual(fetchMock.calls.length, 2);
        assertEqual(
            new URL(fetchMock.calls[1].url, 'http://localhost').pathname,
            calculationPath(2),
        );
        assertEqual(fetchMock.calls[1].options.signal, controller.signal,
            'the detail read should forward the view signal');
        assertTrue(buttons[1].classList.contains('expense-calculator-list-item--active'),
            'the selected calculation should be highlighted');
        assertEqual(buttons[1].getAttribute('aria-current'), 'true');
        assertEqual(buttons[0].getAttribute('aria-current'), null);
        assertEqual(view.querySelector('.expense-calculator-title'), null,
            'the calculation title should not render as a main header');
        assertEqual(view.querySelector('.expense-calculator-calculation-header'), null);
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled,
            'Add Transaction should stay disabled while the calculation loads');
        assertTrue(view.querySelector('.expense-calculator-status')?.textContent.includes('Loading calculation'));

        detailResponse.resolve({status: 200, body: detailsFor(CALCULATIONS[1])});
        await settle(30);
        const summaryCall = fetchMock.calls.find((call) => (
            new URL(call.url, 'http://localhost').pathname === summaryPath(2)
        ));
        assertTrue(summaryCall !== undefined, 'opening a calculation should request its summary');
        assertEqual(summaryCall.options.signal, controller.signal,
            'the summary read should forward the view signal');
        const params = new URL(summaryCall.url, 'http://localhost').searchParams;
        assertEqual(params.get('view'), 'monthly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('month'), '12');
        assertEqual(params.get('week'), null);
        assertEqual(view.querySelector('.expense-calculator-title'), null);
        assertEqual(view.querySelector('.expense-calculator-calculation-header'), null);
        assertEqual(view.querySelector('.expense-calculator-add-transaction')?.textContent, 'Add Transaction');
        assertEqual(view.querySelector('.expense-calculator-add-transaction')?.getAttribute('type'), 'button');
        assertFalse(view.querySelector('.expense-calculator-add-transaction').disabled,
            'Add Transaction should enable when the calculation is open');
        assertFalse(view.querySelector('.expense-calculator-right-sidebar').hidden);
        assertTrue(view.querySelector('.expense-calculator-annual-summary').hidden,
            'annual totals should stay hidden in the monthly view');
        const viewButtons = [...view.querySelectorAll('.expense-calculator-view-button')];
        assertEqual(viewButtons.map((button) => button.textContent).join('|'), 'Annual|Monthly|Weekly');
        assertEqual(
            viewButtons.find((button) => button.getAttribute('aria-pressed') === 'true')?.textContent,
            'Monthly',
        );
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'December 2026');
        assertEqual(
            [...view.querySelectorAll('.expense-calculator-period-button')].map((button) => button.textContent).join('|'),
            'Previous|Next|Today',
        );
        assertTrue(view.querySelector('.expense-calculator-summary-status')?.textContent.includes('Loading summary'));

        summaryResponse.resolve({status: 200, body: MONTHLY_SUMMARY});
        await settle();
        assertTrue(view.querySelector('.expense-calculator-summary-status').hidden);
        assertEqual(view.querySelectorAll('.expense-calculator-period-card').length, 1);
    } finally {
        restore();
    }
}

export async function testSidebarShowsEmptyAndErrorStates() {
    const empty = await loadView(baseHandler({calculations: []}));
    try {
        const status = empty.view.querySelector('.expense-calculator-list-status');
        assertTrue(status.hidden);
        assertTrue(empty.view.querySelector('.expense-calculator-list').hidden);
        const emptyState = empty.view.querySelector('.expense-calculator-list-empty');
        assertFalse(emptyState.hidden);
        assertEqual(emptyState.textContent, 'No calculations yet.');
        assertEqual(empty.view.querySelectorAll('.expense-calculator-list-item').length, 0);
        assertFalse(empty.view.querySelector('.expense-calculator-right-sidebar').hidden);
        assertTrue(empty.view.querySelector('.expense-calculator-add-transaction').disabled);
    } finally {
        empty.restore();
    }

    const failure = await loadView(baseHandler({
        list: () => ({status: 500, body: null}),
    }));
    try {
        const status = failure.view.querySelector('.expense-calculator-list-status');
        assertTrue(status.hidden);
        assertTrue(failure.view.querySelector('.expense-calculator-list').hidden);
        assertTrue(failure.view.querySelector('.expense-calculator-list-empty').hidden);
        const message = failure.view.querySelector('.expense-calculator-sidebar .form-message');
        assertFalse(message.hidden);
        assertEqual(message.textContent, 'Something went wrong on the server. Please try again later.');
        assertFalse(failure.view.querySelector('.expense-calculator-right-sidebar').hidden);
        assertTrue(failure.view.querySelector('.expense-calculator-add-transaction').disabled);
    } finally {
        failure.restore();
    }
}

export async function testAddCalculationValidatesAndPreservesInputOnServerError() {
    let postAttempts = 0;
    const mounted = await loadView(baseHandler({
        post: () => {
            postAttempts++;
            return {status: postAttempts === 1 ? 400 : 500, body: null};
        },
    }));
    const {view, fetchMock, restore} = mounted;
    try {
        view.querySelector('.expense-calculator-add-button').click();
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled,
            'Add Transaction should be disabled while adding a calculation');
        assertEqual(view.querySelector('.expense-calculator-empty'), null,
            'Add calculation should replace the main content instead of opening a modal');
        assertEqual(document.querySelector('.modal-backdrop'), null, 'Add calculation must not open a modal');
        const form = view.querySelector('.expense-calculator-add-form');
        assertTrue(form !== null);
        assertEqual(view.querySelector('.expense-calculator-add-title')?.textContent, 'Add calculation');
        const titleInput = form.querySelector('input[name="title"]');
        assertTrue(titleInput !== null);
        assertTrue(titleInput.required);
        assertEqual(titleInput.getAttribute('maxlength'), String(LIMITS.calculationTitleMax));
        assertEqual(titleInput.id, 'field-title');
        assertEqual(form.querySelector('label[for="field-title"]')?.textContent, 'Title');
        assertTrue(form.querySelector('.expense-calculator-currency')?.textContent.includes('EUR (€)'),
            'the fixed currency display should read EUR (€)');
        assertEqual(form.querySelector('.expense-calculator-save')?.textContent, 'Save');
        assertEqual(form.querySelector('.expense-calculator-save')?.getAttribute('type'), 'submit');
        assertEqual(form.querySelector('.expense-calculator-cancel')?.textContent, 'Cancel');
        assertEqual(form.querySelector('.expense-calculator-cancel')?.getAttribute('type'), 'button');

        await submitForm(form);
        assertEqual(postAttempts, 0, 'empty titles must be rejected client-side');
        assertEqual(
            form.querySelector('.field-error:not([hidden])')?.textContent,
            'Title is required.',
        );
        assertEqual(titleInput.getAttribute('aria-invalid'), 'true');
        assertTrue(form.querySelector('.form-message:not([hidden])')?.textContent.includes('Title is required.'));

        titleInput.value = 'a'.repeat(LIMITS.calculationTitleMax + 1);
        await submitForm(form);
        assertEqual(postAttempts, 0, 'overlong titles must be rejected client-side');
        assertEqual(
            form.querySelector('.field-error:not([hidden])')?.textContent,
            `Title must be at most ${LIMITS.calculationTitleMax} characters.`,
        );

        titleInput.value = '  Draft Budget  ';
        await submitForm(form);
        assertEqual(postAttempts, 1);
        const postCall = fetchMock.calls.find((call) => call.options.method === 'POST');
        assertTrue(postCall !== undefined);
        assertEqual(postCall.url, RoutePath.API_EXPENSE_CALCULATIONS_POST);
        assertEqual(
            JSON.stringify(JSON.parse(postCall.options.body)),
            JSON.stringify({title: 'Draft Budget', currency: 'EUR'}),
        );
        assertEqual(postCall.options.signal, undefined, 'mutations must not pass the view signal');
        assertEqual(
            form.querySelector('.form-message:not([hidden])')?.textContent,
            'Please check your input.',
        );
        assertEqual(titleInput.value, '  Draft Budget  ', 'server failure must preserve the input');
        assertFalse(form.querySelector('.expense-calculator-save').disabled);

        await submitForm(form);
        assertEqual(postAttempts, 2);
        assertEqual(
            form.querySelector('.form-message:not([hidden])')?.textContent,
            'Something went wrong on the server. Please try again later.',
        );
        assertEqual(titleInput.value, '  Draft Budget  ', 'repeated failure must preserve the input');
        assertFalse(form.querySelector('.expense-calculator-save').disabled);
    } finally {
        restore();
    }
}

export async function testAddCalculationCancelReturnsToEmptyView() {
    const mounted = await loadView(baseHandler({calculations: []}));
    const {view, fetchMock, restore} = mounted;
    try {
        const callsBefore = fetchMock.calls.length;
        assertTrue(view.querySelector('.expense-calculator-empty') !== null);
        view.querySelector('.expense-calculator-add-button').click();
        assertTrue(view.querySelector('.expense-calculator-add-form') !== null);
        view.querySelector('.expense-calculator-cancel').click();
        assertTrue(view.querySelector('.expense-calculator-empty') !== null,
            'cancelling from an empty workspace should return to the empty view');
        assertEqual(view.querySelector('.expense-calculator-add-form'), null);
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled,
            'Add Transaction should remain disabled without an open calculation');
        assertEqual(fetchMock.calls.length, callsBefore, 'cancelling must not send requests');
    } finally {
        restore();
    }
}

export async function testAddCalculationCancelReturnsToOpenCalculation() {
    const mounted = await loadView(baseHandler({
        summary: (_id, params) => ({status: 200, body: emptySummaryFor(params)}),
    }));
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const addTransaction = view.querySelector('.expense-calculator-add-transaction');
        assertEqual(view.querySelector('.expense-calculator-title'), null);
        assertEqual(view.querySelector('.expense-calculator-calculation-header'), null);
        assertFalse(addTransaction.disabled);
        const callsBefore = fetchMock.calls.length;
        view.querySelector('.expense-calculator-add-button').click();
        assertTrue(view.querySelector('.expense-calculator-add-form') !== null);
        assertEqual(view.querySelector('.expense-calculator-view-button'), null,
            'the addition view should replace the calculation content');
        assertTrue(addTransaction.disabled,
            'Add Transaction should be disabled while adding a calculation');
        view.querySelector('.expense-calculator-cancel').click();
        assertEqual(view.querySelector('.expense-calculator-title'), null);
        assertTrue(view.querySelector('.expense-calculator-add-form') === null);
        assertFalse(addTransaction.disabled,
            'Add Transaction should be available again after returning to the calculation');
        assertEqual(fetchMock.calls.length, callsBefore, 'cancelling should restore the cached calculation view');
        assertEqual(view.querySelectorAll('.expense-calculator-period-card').length, 1);
    } finally {
        restore();
    }
}

export async function testCreatingCalculationRefreshesSidebarAndOpensCreatedCalculation() {
    const createdCalculation = {
        id: 3,
        title: 'New Budget',
        currency: 'EUR',
        created: '2026-12-28 12:00:00',
    };
    let created = false;
    const mounted = mountView(baseHandler({
        list: () => ({
            status: 200,
            body: {
                calculations: created
                    ? [...CALCULATIONS, createdCalculation]
                    : CALCULATIONS,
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
            return {status: 200, body: detailsFor(createdCalculation)};
        },
        summary: (_id, params) => ({status: 200, body: emptySummaryFor(params)}),
    }));
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        view.querySelector('.expense-calculator-add-button').click();
        const form = view.querySelector('.expense-calculator-add-form');
        form.querySelector('input[name="title"]').value = '  New Budget  ';
        await submitForm(form);
        await settle(40);

        const postCall = fetchMock.calls.find((call) => call.options.method === 'POST');
        assertTrue(postCall !== undefined);
        assertEqual(postCall.url, RoutePath.API_EXPENSE_CALCULATIONS_POST);
        assertEqual(
            JSON.stringify(JSON.parse(postCall.options.body)),
            JSON.stringify({title: 'New Budget', currency: 'EUR'}),
        );
        assertEqual(postCall.options.signal, undefined);
        const listCalls = fetchMock.calls.filter((call) => (
            call.url === CALCULATIONS_PATH && (call.options.method ?? 'GET') === 'GET'
        ));
        assertEqual(listCalls.length, 2, 'creating a calculation should refresh the sidebar list');

        const items = [...view.querySelectorAll('.expense-calculator-list-item')];
        assertEqual(items.map((button) => button.textContent).join('|'), 'Household|Travel|New Budget');
        const active = view.querySelector('.expense-calculator-list-item--active');
        assertEqual(active?.textContent, 'New Budget');
        assertEqual(active?.getAttribute('data-calculation-id'), '3');
        assertEqual(active?.getAttribute('aria-current'), 'true');
        assertEqual(view.querySelector('.expense-calculator-add-form'), null);
        assertEqual(view.querySelector('.expense-calculator-title'), null);
        assertEqual(view.querySelector('.expense-calculator-calculation-header'), null);
        assertFalse(view.querySelector('.expense-calculator-add-transaction').disabled,
            'Add Transaction should enable after the created calculation opens');

        const detailCall = fetchMock.calls.find((call) => (
            new URL(call.url, 'http://localhost').pathname === calculationPath(3)
        ));
        assertTrue(detailCall !== undefined, 'the created calculation should be opened');
        const summaryCall = summaryCalls(fetchMock).at(-1);
        assertTrue(summaryCall !== undefined);
        assertEqual(
            new URL(summaryCall.url, 'http://localhost').pathname,
            summaryPath(3),
        );
        assertEqual(new URL(summaryCall.url, 'http://localhost').searchParams.get('view'), 'monthly');
    } finally {
        restore();
    }
}

export async function testDefaultViewIsMonthlyAndVariantChangesRequestMatchingSummaries() {
    const controller = new AbortController();
    const mounted = await loadView(baseHandler({
        summary: (_id, params) => ({status: 200, body: emptySummaryFor(params)}),
    }), {signal: controller.signal});
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        let params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'monthly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('month'), '12');
        assertEqual(params.get('week'), null);
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'December 2026');
        assertEqual(
            view.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.textContent,
            'Monthly',
        );

        view.querySelector('.expense-calculator-view-button[data-view="annual"]').click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'annual');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('month'), null);
        assertEqual(params.get('week'), null);
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2026');
        assertEqual(
            view.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.textContent,
            'Annual',
        );

        view.querySelector('.expense-calculator-view-button[data-view="weekly"]').click();
        await settle(30);
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'weekly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('week'), '53');
        assertEqual(params.get('month'), null);
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2026 CW 53');
        assertEqual(
            view.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.textContent,
            'Weekly',
        );
        assertTrue(summaryCalls(fetchMock).every((call) => call.options.signal === controller.signal),
            'every summary read should forward the view signal');

        const callsBefore = summaryCalls(fetchMock).length;
        view.querySelector('.expense-calculator-view-button[data-view="weekly"]').click();
        await settle();
        assertEqual(summaryCalls(fetchMock).length, callsBefore,
            're-selecting the active view should not refetch');
    } finally {
        restore();
    }
}

export async function testPeriodNavigationPreviousNextTodayForAllViews() {
    const mounted = await loadView(baseHandler({
        summary: (_id, params) => ({status: 200, body: emptySummaryFor(params)}),
    }));
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const previous = view.querySelector('.expense-calculator-previous');
        const next = view.querySelector('.expense-calculator-next');
        const today = view.querySelector('.expense-calculator-today');

        previous.click();
        await settle();
        let params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'monthly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('month'), '11');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'November 2026');

        next.click();
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('month'), '12');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'December 2026');

        next.click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('year'), '2027');
        assertEqual(params.get('month'), '1');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'January 2027');

        today.click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('month'), '12');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'December 2026');

        view.querySelector('.expense-calculator-view-button[data-view="annual"]').click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'annual');
        assertEqual(params.get('year'), '2026');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2026');
        previous.click();
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('year'), '2025');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2025');
        next.click();
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('year'), '2026');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2026');
        today.click();
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('year'), '2026');

        view.querySelector('.expense-calculator-view-button[data-view="weekly"]').click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'weekly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('week'), '53');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2026 CW 53');
        previous.click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('week'), '52');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2026 CW 52');
        next.click();
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('week'), '53');
        next.click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('year'), '2027');
        assertEqual(params.get('week'), '1');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2027 CW 1');
        today.click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('week'), '53');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2026 CW 53');
    } finally {
        restore();
    }
}

export async function testWeeklyInitialPeriodConvertsLocalDateToIsoYearAndWeek() {
    const mounted = await loadView(baseHandler({
        summary: (_id, params) => ({status: 200, body: emptySummaryFor(params)}),
    }), {now: () => new Date(2021, 0, 1, 12, 0, 0, 0)});
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        let params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'monthly');
        assertEqual(params.get('year'), '2021');
        assertEqual(params.get('month'), '1');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'January 2021');

        view.querySelector('.expense-calculator-view-button[data-view="weekly"]').click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'weekly');
        assertEqual(params.get('year'), '2020');
        assertEqual(params.get('week'), '53');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2020 CW 53');

        view.querySelector('.expense-calculator-next').click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('year'), '2021');
        assertEqual(params.get('week'), '1');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2021 CW 1');

        view.querySelector('.expense-calculator-previous').click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('year'), '2020');
        assertEqual(params.get('week'), '53');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2020 CW 53');
    } finally {
        restore();
    }
}

export async function testMonthlyAndWeeklyCardsRenderOccurrencesAndTotals() {
    const mounted = await loadView(baseHandler({
        summary: (_id, params) => ({
            status: 200,
            body: params.get('view') === 'weekly' ? WEEKLY_SUMMARY : MONTHLY_SUMMARY,
        }),
    }));
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const monthlyCard = view.querySelector('.expense-calculator-period-card');
        assertTrue(monthlyCard !== null, 'monthly view should render a period card');
        assertTrue(monthlyCard.classList.contains('expense-calculator-period-card--monthly'));
        assertEqual(monthlyCard.querySelector('.expense-calculator-period-title')?.textContent, 'December 2026');
        assertEqual(
            monthlyCard.querySelector('.expense-calculator-period-range')?.textContent,
            '2026-12-01 – 2026-12-31',
        );
        assertEqual(JSON.stringify(occurrenceRows(monthlyCard)), JSON.stringify([
            ['2026-12-01', 'Expense', '€1,234.56'],
            ['2026-12-15', 'Income', '€2,500.00'],
            ['2026-12-20', 'Expense', '€5.00'],
        ]));
        const monthlyRows = [...monthlyCard.querySelectorAll('.expense-calculator-occurrence')];
        assertTrue(monthlyRows[0].classList.contains('expense-calculator-occurrence--expense'));
        assertTrue(monthlyRows[1].classList.contains('expense-calculator-occurrence--income'));
        assertEqual(monthlyRows[0].querySelector('time')?.getAttribute('datetime'), '2026-12-01');
        assertEqual(totalText(monthlyCard, 'income').label, 'Total income');
        assertEqual(totalText(monthlyCard, 'income').value, '€2,500.00');
        assertEqual(totalText(monthlyCard, 'expense').label, 'Total expenses');
        assertEqual(totalText(monthlyCard, 'expense').value, '€1,239.56');
        assertEqual(totalText(monthlyCard, 'net').label, 'Net sum');
        assertEqual(totalText(monthlyCard, 'net').value, '€1,260.44');

        view.querySelector('.expense-calculator-view-button[data-view="weekly"]').click();
        await settle(30);
        const weeklyCard = view.querySelector('.expense-calculator-period-card');
        assertTrue(weeklyCard !== null, 'weekly view should render a period card');
        assertTrue(weeklyCard.classList.contains('expense-calculator-period-card--weekly'));
        assertTrue(weeklyCard.querySelector('.expense-calculator-period-title')?.textContent.includes('CW 53'));
        assertTrue(weeklyCard.querySelector('.expense-calculator-period-title')?.textContent.includes('2026'));
        assertEqual(
            weeklyCard.querySelector('.expense-calculator-period-range')?.textContent,
            '2026-12-28 – 2027-01-03',
        );
        assertEqual(JSON.stringify(occurrenceRows(weeklyCard)), JSON.stringify([
            ['2026-12-29', 'Expense', '€50.00'],
            ['2027-01-02', 'Income', '€100.00'],
        ]));
        assertEqual(totalText(weeklyCard, 'income').value, '€100.00');
        assertEqual(totalText(weeklyCard, 'expense').value, '€50.00');
        assertEqual(totalText(weeklyCard, 'net').value, '€50.00');
        const params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'weekly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('week'), '53');
    } finally {
        restore();
    }
}

export async function testEmptyWeeklyAndMonthlyCardsShowZeroTotals() {
    const mounted = await loadView(baseHandler({
        summary: (_id, params) => ({status: 200, body: emptySummaryFor(params)}),
    }));
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        for (const viewName of ['monthly', 'weekly']) {
            if (viewName === 'weekly') {
                view.querySelector('.expense-calculator-view-button[data-view="weekly"]').click();
                await settle();
            }
            const card = view.querySelector('.expense-calculator-period-card');
            assertTrue(card !== null, `${viewName} empty summary should still render its period card`);
            assertEqual(card.querySelectorAll('.expense-calculator-occurrence').length, 0);
            assertTrue(card.querySelector('.expense-calculator-period-empty')?.textContent.includes('No occurrences'));
            assertEqual(totalText(card, 'income').value, '€0.00');
            assertEqual(totalText(card, 'expense').value, '€0.00');
            assertEqual(totalText(card, 'net').value, '€0.00');
        }
    } finally {
        restore();
    }
}

export async function testAnnualRendersEveryIsoWeekWithoutPerWeekSumsAndRightTotals() {
    const week53Occurrences = [
        {transactionId: 31, date: isoWeekBounds(2020, 53).startDate, type: 'expense', amountCents: 999},
        {transactionId: 32, date: isoWeekBounds(2020, 53).startDate, type: 'income', amountCents: 2222},
    ];
    const mounted = await loadView(baseHandler({
        summary: (_id, params) => {
            if (params.get('view') === 'annual') {
                const year = Number(params.get('year'));
                if (year === 2020) {
                    return {
                        status: 200,
                        body: annualSummary(2020, {
                            1: [{transactionId: 30, date: isoWeekBounds(2020, 1).startDate, type: 'expense', amountCents: 1234}],
                            27: [{transactionId: 33, date: isoWeekBounds(2020, 27).startDate, type: 'income', amountCents: 50000}],
                            53: week53Occurrences,
                        }),
                    };
                }
                return {status: 200, body: annualSummary(2021)};
            }
            return {status: 200, body: emptySummaryFor(params)};
        },
    }), {now: () => new Date(2020, 5, 15, 12, 0, 0, 0)});
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        view.querySelector('.expense-calculator-view-button[data-view="annual"]').click();
        await settle(30);

        let params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'annual');
        assertEqual(params.get('year'), '2020');
        assertEqual(params.get('month'), null);
        assertEqual(params.get('week'), null);
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2020');

        const layout = view;
        assertTrue(layout.classList.contains('layout') && layout.classList.contains('expense-calculator-layout'),
            'annual view should render inside the shared layout grid');
        const main = layout.querySelector('.expense-calculator-main');
        const rightSidebar = layout.querySelector(':scope > .expense-calculator-right-sidebar');
        assertTrue(rightSidebar !== null && rightSidebar.classList.contains('sidebar'));
        assertFalse(rightSidebar.hidden, 'the right sidebar should stay visible in the annual view');
        const grid = main.querySelector('.expense-calculator-week-grid');
        const panel = rightSidebar.querySelector('.expense-calculator-annual-summary');
        assertTrue(grid !== null && panel !== null);
        assertEqual(grid.parentElement, main.querySelector('.expense-calculator-summary-body'));
        assertEqual(panel.parentElement, rightSidebar, 'annual totals should render inside the right sidebar');
        assertFalse(main.contains(panel), 'annual totals must not be nested in the content area');
        assertEqual(panel.querySelector('.sidebar-title')?.textContent, 'Annual totals');
        assertEqual(panel.tagName, 'SECTION');
        assertEqual(panel.getAttribute('aria-label'), 'Annual totals');
        assertFalse(panel.hidden);
        const addTransaction = rightSidebar.querySelector('.expense-calculator-add-transaction');
        assertTrue(addTransaction !== null);
        assertFalse(addTransaction.hidden);
        assertFalse(addTransaction.disabled, 'Add Transaction should remain available in the annual view');
        assertEqual(
            grid.compareDocumentPosition(rightSidebar) & Node.DOCUMENT_POSITION_FOLLOWING,
            Node.DOCUMENT_POSITION_FOLLOWING,
            'the right sidebar should follow the week grid on the right',
        );

        let cells = [...grid.querySelectorAll('.expense-calculator-week-cell')];
        assertEqual(cells.length, 53, 'a 53-week ISO year must render all 53 weeks');
        for (let weekNumber = 1; weekNumber <= 53; weekNumber++) {
            const cell = cells[weekNumber - 1];
            const bounds = isoWeekBounds(2020, weekNumber);
            assertEqual(cell.getAttribute('data-week-number'), String(weekNumber));
            assertEqual(cell.querySelector('.expense-calculator-week-title')?.textContent, `CW ${weekNumber}`);
            assertEqual(
                cell.querySelector('.expense-calculator-week-range')?.textContent,
                `${bounds.startDate} – ${bounds.endDate}`,
            );
            assertEqual(cell.querySelector('.expense-calculator-totals'), null,
                `week ${weekNumber} must not render a per-week sum`);
            assertEqual(cell.querySelector('dl'), null);
        }

        const weekOneText = cells[0].querySelector('.expense-calculator-occurrence')?.textContent ?? '';
        assertTrue(weekOneText.includes('Expense') && weekOneText.includes('€12.34'));
        const weekTwentySevenRows = occurrenceRows(cells[26]);
        assertEqual(JSON.stringify(weekTwentySevenRows), JSON.stringify([
            [isoWeekBounds(2020, 27).startDate, 'Income', '€500.00'],
        ]));
        const weekFiftyThreeRows = occurrenceRows(cells[52]);
        assertEqual(weekFiftyThreeRows.length, 2, 'every occurrence in the last week must render');
        assertEqual(weekFiftyThreeRows[0][1], 'Expense');
        assertEqual(weekFiftyThreeRows[0][2], '€9.99');
        assertEqual(weekFiftyThreeRows[1][1], 'Income');
        assertEqual(weekFiftyThreeRows[1][2], '€22.22');
        assertEqual(grid.querySelectorAll('.expense-calculator-occurrence').length, 4,
            'every occurrence must be rendered without omission');
        assertTrue(!grid.textContent.includes('Total income'), 'the week grid must not show totals');
        assertTrue(!grid.textContent.includes('Total expenses'), 'the week grid must not show totals');
        assertTrue(!grid.textContent.includes('Net sum'), 'the week grid must not show totals');

        assertEqual(totalText(panel, 'income').label, 'Total income');
        assertEqual(totalText(panel, 'income').value, '€100,000.00');
        assertEqual(totalText(panel, 'expense').label, 'Total expenses');
        assertEqual(totalText(panel, 'expense').value, '€2,500.00');
        assertEqual(totalText(panel, 'net').label, 'Net sum');
        assertEqual(totalText(panel, 'net').value, '€97,500.00');

        view.querySelector('.expense-calculator-next').click();
        await settle(30);
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'annual');
        assertEqual(params.get('year'), '2021');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, '2021');
        cells = [...view.querySelectorAll('.expense-calculator-week-cell')];
        assertEqual(cells.length, 52, 'a 52-week ISO year must render all 52 weeks');
        for (let index = 0; index < cells.length; index++) {
            assertEqual(cells[index].getAttribute('data-week-number'), String(index + 1));
            assertEqual(cells[index].querySelector('.expense-calculator-totals'), null);
        }

        view.querySelector('.expense-calculator-view-button[data-view="monthly"]').click();
        await settle();
        assertTrue(panel.hidden, 'leaving the annual view should hide the annual totals section');
        assertEqual(panel.children.length, 0);
        assertFalse(rightSidebar.hidden, 'the right sidebar should stay visible outside the annual view');
        assertFalse(addTransaction.hidden);
        assertFalse(addTransaction.disabled,
            'Add Transaction should remain available after leaving the annual view');
    } finally {
        restore();
    }
}

export async function testAbortDuringInitialListLoadKeepsLoadingStateWithoutError() {
    const controller = new AbortController();
    const {view, fetchMock, restore} = mountView((url, options = {}) => {
        assertEqual(url, CALCULATIONS_PATH);
        return new Promise((_resolve, reject) => {
            options.signal?.addEventListener('abort', () => {
                reject(new DOMException('The operation was aborted.', 'AbortError'));
            });
        });
    }, {signal: controller.signal});
    try {
        assertTrue(fetchMock.calls.length === 1);
        assertEqual(fetchMock.calls[0].options.signal, controller.signal);
        controller.abort();
        await settle();
        const status = view.querySelector('.expense-calculator-list-status');
        assertFalse(status.hidden, 'an aborted list load should keep its loading status');
        assertEqual(status.textContent, 'Loading calculations…');
        const message = view.querySelector('.expense-calculator-sidebar .form-message');
        assertTrue(message.hidden, 'an aborted read must not show an error message');
    } finally {
        restore();
    }
}

export async function testAbortDuringSummaryLoadKeepsControlsAndLoadingState() {
    const controller = new AbortController();
    let summaryStarted = false;
    const mounted = mountView(baseHandler({
        list: () => ({status: 200, body: {calculations: CALCULATIONS}}),
        detail: (id) => ({status: 200, body: detailsFor(CALCULATIONS.find((entry) => entry.id === id))}),
        summary: (_id, _params, options) => {
            summaryStarted = true;
            return new Promise((_resolve, reject) => {
                options.signal?.addEventListener('abort', () => {
                    reject(new DOMException('The operation was aborted.', 'AbortError'));
                });
            });
        },
    }), {signal: controller.signal});
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        view.querySelector('.expense-calculator-list-item').click();
        await settle(30);
        assertTrue(summaryStarted, 'the summary request should start after the detail loads');
        assertTrue(summaryCalls(fetchMock).every((call) => call.options.signal === controller.signal));
        controller.abort();
        await settle();
        const status = view.querySelector('.expense-calculator-summary-status');
        assertFalse(status.hidden, 'an aborted summary load should keep its loading status');
        assertEqual(status.textContent, 'Loading summary…');
        assertTrue(view.querySelector('.expense-calculator-calculation .form-message').hidden,
            'an aborted summary read must not show an error message');
        assertEqual(view.querySelector('.expense-calculator-title'), null);
        assertEqual(view.querySelector('.expense-calculator-calculation-header'), null);
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled,
            'Add Transaction should be disabled while the view is stale after abort');
        assertTrue(view.querySelector('.expense-calculator-share-link-button').disabled,
            'Share link should be disabled while the view is stale after abort');
        assertTrue(view.querySelector('.expense-calculator-view-button[aria-pressed="true"]') !== null,
            'the selected view must remain rendered');
    } finally {
        restore();
    }
}

export async function testStaleSummaryResponsesAndErrorsAreIgnored() {
    const summaryRequests = [];
    const mounted = await loadView(baseHandler({
        summary: (_id, params) => {
            const request = {params: new URLSearchParams(params), deferred: deferred()};
            summaryRequests.push(request);
            return request.deferred.promise;
        },
    }));
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        assertEqual(summaryRequests.length, 1, 'the first monthly summary should be pending');
        assertEqual(summaryRequests[0].params.get('month'), '12');

        view.querySelector('.expense-calculator-previous').click();
        await settle();
        assertEqual(summaryRequests.length, 2);
        assertEqual(summaryRequests[1].params.get('month'), '11');
        const november = monthlySummary(2026, 11, [
            {transactionId: 41, date: '2026-11-05', type: 'expense', amountCents: 4200},
        ]);
        summaryRequests[1].deferred.resolve({status: 200, body: november});
        await settle(30);
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'November 2026');
        assertTrue(occurrenceRows(view).some((row) => row[0] === '2026-11-05'));

        const december = monthlySummary(2026, 12, [
            {transactionId: 42, date: '2026-12-01', type: 'expense', amountCents: 9900},
        ]);
        summaryRequests[0].deferred.resolve({status: 200, body: december});
        await settle(30);
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'November 2026');
        assertTrue(occurrenceRows(view).some((row) => row[0] === '2026-11-05'),
            'a stale response must not overwrite the current period');
        assertTrue(!occurrenceRows(view).some((row) => row[0] === '2026-12-01'),
            'a stale response must not render its occurrences');

        view.querySelector('.expense-calculator-next').click();
        await settle();
        assertEqual(summaryRequests.length, 3);
        assertEqual(summaryRequests[2].params.get('month'), '12');
        view.querySelector('.expense-calculator-next').click();
        await settle();
        assertEqual(summaryRequests.length, 4);
        assertEqual(summaryRequests[3].params.get('year'), '2027');
        assertEqual(summaryRequests[3].params.get('month'), '1');
        const january = monthlySummary(2027, 1, [
            {transactionId: 43, date: '2027-01-09', type: 'income', amountCents: 7000},
        ]);
        summaryRequests[3].deferred.resolve({status: 200, body: january});
        await settle(30);
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'January 2027');
        assertTrue(occurrenceRows(view).some((row) => row[0] === '2027-01-09'));

        summaryRequests[2].deferred.resolve({status: 500, body: null});
        await settle(30);
        assertTrue(view.querySelector('.expense-calculator-calculation .form-message').hidden,
            'a stale error must not show an error message');
        assertEqual(view.querySelector('.expense-calculator-period-heading').textContent, 'January 2027');
        assertTrue(occurrenceRows(view).some((row) => row[0] === '2027-01-09'));
        assertEqual(summaryCalls(fetchMock).length, 4);
    } finally {
        restore();
    }
}

export async function testOwnerDetail404ShowsStatusErrorWithoutClearingSidebar() {
    const mounted = await loadView(baseHandler({
        detail: () => ({status: 404, body: null}),
    }));
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        assertEqual(summaryCalls(fetchMock).length, 0, 'an invalid detail must not request a summary');
        const status = view.querySelector('.expense-calculator-calculation-status');
        assertTrue(status !== null, 'detail errors should render in the main status view');
        const message = status.querySelector('.form-message');
        assertFalse(message.hidden);
        assertEqual(message.textContent, messageForStatus(404));
        assertEqual(view.querySelector('.expense-calculator-view-selector'), null);
        assertEqual(view.querySelector('.expense-calculator-invalid-link'), null);
        assertEqual(
            view.querySelector('.expense-calculator-list-item--active')?.getAttribute('data-calculation-id'),
            '1',
            'a failed detail load keeps the selected sidebar item',
        );
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled);
        assertTrue(view.querySelector('.expense-calculator-share-link-button').disabled);
    } finally {
        restore();
    }
}

export async function testOwnerSummary404ShowsErrorAndRecoversOnNavigation() {
    let summaryRequests = 0;
    const mounted = await loadView(baseHandler({
        summary: (_id, params) => {
            summaryRequests++;
            if (summaryRequests === 1) {
                return {status: 404, body: null};
            }
            return {status: 200, body: emptySummaryFor(params)};
        },
    }));
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        assertEqual(summaryRequests, 1);
        const message = view.querySelector('.expense-calculator-calculation .form-message');
        assertTrue(message !== null);
        assertFalse(message.hidden);
        assertEqual(message.textContent, messageForStatus(404));
        assertEqual(view.querySelector('.expense-calculator-period-card'), null);
        assertEqual(view.querySelector('.expense-calculator-invalid-link'), null);
        assertFalse(view.querySelector('.expense-calculator-add-transaction').disabled);

        view.querySelector('.expense-calculator-next').click();
        await settle();
        assertEqual(summaryRequests, 2);
        assertTrue(view.querySelector('.expense-calculator-calculation .form-message').hidden);
        assertEqual(view.querySelectorAll('.expense-calculator-period-card').length, 1);
        assertEqual(view.querySelector('.expense-calculator-period-heading')?.textContent, 'January 2027');
    } finally {
        restore();
    }
}

export async function testMutationCompletesWithoutSignalAndIgnoresAbortedResult() {
    const postResponse = deferred();
    let cleanup = null;
    const controller = new AbortController();
    const mounted = mountView(baseHandler({
        post: () => postResponse.promise,
    }), {
        signal: controller.signal,
        onCleanup: (callback) => {
            cleanup = callback;
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        view.querySelector('.expense-calculator-add-button').click();
        const form = view.querySelector('.expense-calculator-add-form');
        form.querySelector('input[name="title"]').value = 'Completed Budget';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        const postCall = fetchMock.calls.find((call) => call.options.method === 'POST');
        assertTrue(postCall !== undefined, 'the mutation should be sent');
        assertEqual(postCall.options.signal, undefined, 'mutations must omit the view signal');
        assertTrue(form.querySelector('.expense-calculator-save').disabled);

        assertTrue(typeof cleanup === 'function', 'the view should register cleanup');
        cleanup();
        controller.abort();
        postResponse.resolve({
            status: 201,
            body: {id: 9, title: 'Completed Budget', currency: 'EUR', created: ''},
        });
        await settle(30);
        const listCalls = fetchMock.calls.filter((call) => (
            call.url === CALCULATIONS_PATH && (call.options.method ?? 'GET') === 'GET'
        ));
        assertEqual(listCalls.length, 1, 'an aborted view must not refresh or open the created calculation');
        assertEqual(fetchMock.calls.length, 2, 'only the initial list and the mutation should be requested');
        assertEqual(view.querySelector('.expense-calculator-add-form'), form);
        assertTrue(form.querySelector('.form-message').hidden,
            'an aborted mutation result must not update the view');
    } finally {
        restore();
    }
}

export async function testHostileTextRendersAsText() {
    delete window.__hostileExpense;
    const hostileListTitle = '<img src=x onerror="window.__hostileExpense = 1"><script>window.__hostileExpense = 1</script>Plan';
    const hostileDetailTitle = '"><svg onload="window.__hostileExpense = 1">Budget';
    const calculations = [{id: 1, title: hostileListTitle, currency: 'EUR', created: ''}];
    const mounted = await loadView(baseHandler({
        calculations,
        list: () => ({status: 200, body: {calculations}}),
        detail: (id) => ({
            status: 200,
            body: detailsFor({id, title: hostileDetailTitle, currency: 'EUR', created: ''}),
        }),
        summary: (_id, params) => ({status: 200, body: emptySummaryFor(params)}),
    }));
    const {view, restore} = mounted;
    try {
        await settle();
        const listButton = view.querySelector('.expense-calculator-list-item');
        assertTrue(listButton !== null);
        assertEqual(listButton.textContent, hostileListTitle);
        listButton.click();
        await settle(30);
        assertEqual(view.querySelector('.expense-calculator-title'), null,
            'the calculation title should not render as a main header');
        assertEqual(view.querySelector('.expense-calculator-list-item')?.textContent, hostileListTitle);
        const addTransaction = view.querySelector('.expense-calculator-add-transaction');
        assertFalse(addTransaction.disabled);
        addTransaction.click();
        const modal = document.querySelector('.expense-calculator-transaction-panel')?.closest('.modal-backdrop');
        assertTrue(modal !== null, 'expected the transaction modal to open');
        assertEqual(
            modal.querySelector('.expense-calculator-transaction-title')?.textContent,
            `Add transaction – ${hostileDetailTitle}`,
        );
        assertNoMarkup(modal);
        assertInertAttributes(modal);
        modal.querySelector('.expense-calculator-transaction-cancel')?.click();
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertNoMarkup(view);
        assertInertAttributes(view);
        assertEqual(window.__hostileExpense, undefined, 'hostile calculation text must not execute');
    } finally {
        delete window.__hostileExpense;
        restore();
    }
}
