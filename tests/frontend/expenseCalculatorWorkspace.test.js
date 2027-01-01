import {assertDeepEqual, assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {attachHotkeyHandler, deferred} from './mocks.js';
import {createExpenseWorkspace} from '../../public/js/expenseCalculator/workspace.js';
import {messageForStatus} from '../../public/js/forms.js';

const NOW_DEC_2026 = () => new Date(2026, 11, 28, 12, 0, 0, 0);
const ZERO_TOTALS = Object.freeze({incomeCents: 0, expenseCents: 0, netCents: 0});
const DETAIL_BODY = {
    calculation: {id: 7, title: 'Shared Budget', currency: 'EUR', created: '2026-12-01 00:00:00'},
    transactions: [],
};

function monthlyPayload(year, month, occurrences = []) {
    const expenseCents = occurrences
        .filter((occurrence) => occurrence.type !== 'income')
        .reduce((total, occurrence) => total + occurrence.amountCents, 0);
    const incomeCents = occurrences
        .filter((occurrence) => occurrence.type === 'income')
        .reduce((total, occurrence) => total + occurrence.amountCents, 0);
    const totals = {incomeCents, expenseCents, netCents: incomeCents - expenseCents};
    const padded = String(month).padStart(2, '0');
    const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
    return {
        view: 'monthly',
        periods: [{
            year,
            month,
            startDate: `${year}-${padded}-01`,
            endDate: `${year}-${padded}-${String(lastDay).padStart(2, '0')}`,
            occurrences,
            totals,
        }],
        total: totals,
    };
}

function annualPayload(year) {
    return {
        view: 'annual',
        periods: [{
            isoYear: year,
            weekNumber: 1,
            startDate: `${year}-01-01`,
            endDate: `${year}-01-07`,
            occurrences: [],
            totals: {...ZERO_TOTALS},
        }],
        total: {...ZERO_TOTALS},
    };
}

function createHarness({
    read,
    states = [],
    buildHeader = null,
    sectionClassName,
    sectionAttributes,
    onEditOccurrence = null,
    onSummaryNotFound = null,
    onAnnualVisibilityChange = null,
    isStale = () => false,
    now = NOW_DEC_2026,
    signal = null,
} = {}) {
    const page = document.createElement('section');
    const mainBody = document.createElement('div');
    const annualSummary = document.createElement('section');
    annualSummary.hidden = true;
    page.append(mainBody, annualSummary);
    const calls = [];
    const workspace = createExpenseWorkspace({
        page,
        mainBody,
        annualSummary,
        signal,
        now,
        isStale,
        read: (url, options) => {
            calls.push({url, options});
            return read(url, options);
        },
        detailUrl: (id) => `/detail/${id}`,
        summaryUrl: (id, params) => `/summary/${id}?${params.toString()}`,
        buildHeader,
        sectionClassName,
        sectionAttributes,
        onEditOccurrence,
        onDetailStateChange: (state) => {
            states.push(state);
            if (state.status === 'ready') {
                workspace.renderCalculation();
            }
        },
        onSummaryNotFound,
        onAnnualVisibilityChange,
    });
    return {page, mainBody, annualSummary, workspace, calls, states};
}

export async function testWorkspaceLoadsDetailAndSummaryThroughInjectedTransport() {
    const detailResponse = deferred();
    const summaryResponse = deferred();
    const states = [];
    const annualVisibility = [];
    const editCalls = [];
    const controller = new AbortController();
    const harness = createHarness({
        states,
        signal: controller.signal,
        buildHeader: (calculation) => {
            const header = document.createElement('header');
            header.className = 'custom-workspace-header';
            header.textContent = calculation.title;
            return header;
        },
        sectionClassName: 'custom-workspace',
        sectionAttributes: (calculation) => ({'data-calculation-id': String(calculation.id)}),
        onEditOccurrence: (transactionId) => editCalls.push(transactionId),
        onAnnualVisibilityChange: (visible) => annualVisibility.push(visible),
        read: (url) => (url.startsWith('/detail/') ? detailResponse.promise : summaryResponse.promise),
    });
    const {mainBody, annualSummary, workspace, calls} = harness;
    const pending = workspace.loadDetail(7, {clear: true});
    assertEqual(states.map((state) => state.status).join('|'), 'loading');
    assertEqual(calls.length, 1);
    assertEqual(calls[0].url, '/detail/7');
    assertEqual(calls[0].options.signal, controller.signal);
    assertFalse(workspace.hasDetail());

    detailResponse.resolve(DETAIL_BODY);
    await settle();
    assertEqual(states.map((state) => state.status).join('|'), 'loading|ready');
    assertTrue(workspace.hasDetail());
    assertEqual(calls.length, 2);
    assertEqual(calls[1].url, '/summary/7?view=monthly&year=2026&month=12');
    assertEqual(calls[1].options.signal, controller.signal);

    const section = mainBody.querySelector('section.custom-workspace');
    assertTrue(section !== null, 'workspace should render the calculation view into mainBody');
    assertEqual(section.getAttribute('aria-label'), 'Calculation');
    assertEqual(section.getAttribute('data-calculation-id'), '7');
    assertEqual(section.querySelector('.custom-workspace-header')?.textContent, 'Shared Budget');
    assertEqual(section.querySelector('.expense-calculator-period-heading')?.textContent, 'December 2026');
    assertEqual(
        section.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.textContent,
        'Monthly',
    );
    assertFalse(section.querySelector('.expense-calculator-summary-status').hidden);
    assertTrue(annualSummary.hidden);
    assertTrue(annualVisibility.length > 0 && annualVisibility.every((visible) => visible === false));

    summaryResponse.resolve(monthlyPayload(2026, 12, [
        {transactionId: 42, date: '2026-12-01', type: 'expense', amountCents: 1234},
    ]));
    await pending;
    await settle();
    const editButton = section.querySelector('.expense-calculator-occurrence-edit');
    assertTrue(editButton !== null, 'provided edit callback should render an Edit button');
    editButton.click();
    assertDeepEqual(editCalls, [42]);
    assertEqual(section.querySelector('.expense-calculator-total[data-total="net"] dd')?.textContent, '-€12.34');
}

export async function testWorkspaceNavigationRequestsInjectedSummaryEndpointAndIgnoresStaleResponses(fixture) {
    const summaryRequests = [];
    const states = [];
    const harness = createHarness({
        states,
        read: (url) => {
            if (url.startsWith('/detail/')) {
                return Promise.resolve({calculation: {...DETAIL_BODY.calculation, id: 5}, transactions: []});
            }
            const request = {url, response: deferred()};
            summaryRequests.push(request);
            return request.response.promise;
        },
    });
    const {page, mainBody, annualSummary, workspace} = harness;
    const hotkeys = attachHotkeyHandler(page);
    fixture.append(hotkeys.container);
    try {
        const pending = workspace.loadDetail(5, {clear: true});
        await settle(30);
        assertEqual(summaryRequests.length, 1);
        assertEqual(summaryRequests[0].url, '/summary/5?view=monthly&year=2026&month=12');
        const section = () => mainBody.querySelector('.expense-calculator-calculation');
        assertTrue(section() !== null);

        section().querySelector('.expense-calculator-view-button[data-view="annual"]').click();
        await settle();
        assertEqual(summaryRequests.length, 2);
        assertEqual(summaryRequests[1].url, '/summary/5?view=annual&year=2026');
        assertEqual(section().querySelector('.expense-calculator-period-heading')?.textContent, '2026');
        assertEqual(
            section().querySelector('.expense-calculator-view-button[data-view="annual"]')?.getAttribute('aria-pressed'),
            'true',
        );
        summaryRequests[1].response.resolve(annualPayload(2026));
        await settle(30);
        assertTrue(section().querySelector('.expense-calculator-week-grid') !== null);
        assertFalse(annualSummary.hidden);
        assertEqual(annualSummary.querySelector('.sidebar-title')?.textContent, 'Annual totals');

        summaryRequests[0].response.resolve(monthlyPayload(2026, 12));
        await settle(30);
        assertEqual(section().querySelector('.expense-calculator-period-heading')?.textContent, '2026');
        assertTrue(
            section().querySelector('.expense-calculator-week-grid') !== null,
            'a stale monthly response must not replace the current annual view',
        );

        const boundary = new KeyboardEvent('keydown', {key: 'ArrowUp', bubbles: true, cancelable: true});
        page.dispatchEvent(boundary);
        assertFalse(boundary.defaultPrevented, 'ArrowUp at the Annual boundary must not be intercepted');

        const previous = new KeyboardEvent('keydown', {key: 'ArrowLeft', bubbles: true, cancelable: true});
        page.dispatchEvent(previous);
        assertTrue(previous.defaultPrevented, 'ArrowLeft should navigate the shared workspace');
        await settle();
        assertEqual(summaryRequests.length, 3);
        assertEqual(summaryRequests[2].url, '/summary/5?view=annual&year=2025');
        assertEqual(section().querySelector('.expense-calculator-period-heading')?.textContent, '2025');

        section().querySelector('.expense-calculator-today').click();
        await settle();
        assertEqual(summaryRequests.length, 4);
        assertEqual(summaryRequests[3].url, '/summary/5?view=annual&year=2026');

        summaryRequests[2].response.resolve(annualPayload(2025));
        summaryRequests[3].response.resolve(annualPayload(2026));
        await pending;
        await settle(30);
        assertEqual(section().querySelector('.expense-calculator-period-heading')?.textContent, '2026');
    } finally {
        hotkeys.destroy();
    }
}

export async function testWorkspaceDetailErrorsAndSummaryTransitionsUseHooks() {
    const invalidStates = [];
    const invalid = createHarness({
        states: invalidStates,
        read: () => Promise.resolve({calculation: null, transactions: []}),
    });
    await invalid.workspace.loadDetail(3, {clear: true});
    assertEqual(invalidStates.map((state) => state.status).join('|'), 'loading|invalid');
    assertEqual(invalid.calls.length, 1);
    assertFalse(invalid.workspace.hasDetail());
    assertEqual(invalid.workspace.getDetailError(), 'The server returned an invalid calculation response.');

    const errorStates = [];
    const failedDetail = createHarness({
        states: errorStates,
        read: () => Promise.reject(Object.assign(new Error('missing'), {status: 404})),
    });
    await failedDetail.workspace.loadDetail(4, {clear: true});
    assertEqual(errorStates.map((state) => state.status).join('|'), 'loading|error');
    assertEqual(errorStates[1].error?.status, 404);
    assertEqual(failedDetail.workspace.getDetailError(), messageForStatus(404));
    assertEqual(failedDetail.calls.length, 1);

    let summaryNotFoundCalls = 0;
    const notFound = createHarness({
        onSummaryNotFound: () => {
            summaryNotFoundCalls++;
        },
        read: (url) => (url.startsWith('/detail/')
            ? Promise.resolve(DETAIL_BODY)
            : Promise.reject(Object.assign(new Error('gone'), {status: 404}))),
    });
    await notFound.workspace.loadDetail(7, {clear: true});
    await settle(30);
    assertEqual(summaryNotFoundCalls, 1, 'summary 404 should invoke the transition hook');
    assertTrue(notFound.workspace.hasDetail(), 'the hook owns any state transition after summary 404');
    assertEqual(notFound.mainBody.querySelector('.form-message:not([hidden])'), null);

    let summaryAttempts = 0;
    const recovering = createHarness({
        read: (url) => {
            if (url.startsWith('/detail/')) {
                return Promise.resolve(DETAIL_BODY);
            }
            summaryAttempts++;
            if (summaryAttempts === 1) {
                return Promise.reject(Object.assign(new Error('failed'), {status: 500}));
            }
            return Promise.resolve(monthlyPayload(2026, 12, [
                {transactionId: 88, date: '2026-12-05', type: 'income', amountCents: 500},
            ]));
        },
    });
    const pending = recovering.workspace.loadDetail(7, {clear: true});
    await pending;
    await settle(30);
    const section = recovering.mainBody.querySelector('.expense-calculator-calculation');
    const message = section.querySelector('.form-message');
    assertFalse(message.hidden);
    assertEqual(message.textContent, messageForStatus(500));
    assertTrue(section.querySelector('.expense-calculator-summary-status').hidden);

    section.querySelector('.expense-calculator-next').click();
    await settle(30);
    assertEqual(summaryAttempts, 2);
    assertTrue(section.querySelector('.form-message').hidden);
    assertEqual(section.querySelectorAll('.expense-calculator-occurrence').length, 1);
    assertEqual(section.querySelector('.expense-calculator-period-heading')?.textContent, 'January 2027');
}

export async function testWorkspaceAbortAndDisposeLeaveRenderedDomUnchanged(fixture) {
    const summaryResponse = deferred();
    const summaryController = new AbortController();
    const summaryStates = [];
    const abortedSummary = createHarness({
        states: summaryStates,
        signal: summaryController.signal,
        isStale: () => summaryController.signal.aborted,
        read: (url) => (url.startsWith('/detail/') ? Promise.resolve(DETAIL_BODY) : summaryResponse.promise),
    });
    const summaryPending = abortedSummary.workspace.loadDetail(7, {clear: true});
    await settle(30);
    const beforeSummary = abortedSummary.mainBody.innerHTML;
    summaryController.abort();
    summaryResponse.resolve(monthlyPayload(2026, 12, [
        {transactionId: 50, date: '2026-12-01', type: 'expense', amountCents: 1000},
    ]));
    await summaryPending;
    await settle(30);
    assertEqual(abortedSummary.mainBody.innerHTML, beforeSummary, 'aborted summary must not update the DOM');
    assertFalse(abortedSummary.mainBody.querySelector('.expense-calculator-summary-status').hidden);
    assertEqual(abortedSummary.mainBody.querySelectorAll('.expense-calculator-occurrence').length, 0);

    const detailResponse = deferred();
    const detailController = new AbortController();
    const detailStates = [];
    const abortedDetail = createHarness({
        states: detailStates,
        signal: detailController.signal,
        isStale: () => detailController.signal.aborted,
        read: () => detailResponse.promise,
    });
    const detailPending = abortedDetail.workspace.loadDetail(7, {clear: true});
    detailController.abort();
    detailResponse.resolve(DETAIL_BODY);
    await detailPending;
    await settle(30);
    assertEqual(detailStates.map((state) => state.status).join('|'), 'loading');
    assertEqual(abortedDetail.calls.length, 1);
    assertFalse(abortedDetail.workspace.hasDetail());

    const cleanupSummary = deferred();
    const cleaned = createHarness({
        read: (url) => (url.startsWith('/detail/') ? Promise.resolve(DETAIL_BODY) : cleanupSummary.promise),
    });
    const hotkeys = attachHotkeyHandler(cleaned.page);
    fixture.append(hotkeys.container);
    try {
        const cleanupPending = cleaned.workspace.loadDetail(7, {clear: true});
        await settle(30);
        const beforeCleanup = cleaned.mainBody.innerHTML;
        cleaned.workspace.dispose();
        cleanupSummary.resolve(monthlyPayload(2026, 12));
        await cleanupPending;
        await settle(30);
        assertEqual(cleaned.mainBody.innerHTML, beforeCleanup, 'disposed workspace must not update the DOM');
        const event = new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true, cancelable: true});
        cleaned.page.dispatchEvent(event);
        assertFalse(event.defaultPrevented, 'disposed workspace must unregister hotkeys');
        cleaned.workspace.reset();
        assertFalse(cleaned.workspace.hasDetail());
        assertEqual(cleaned.workspace.getDetailError(), null);
    } finally {
        hotkeys.destroy();
    }
}
