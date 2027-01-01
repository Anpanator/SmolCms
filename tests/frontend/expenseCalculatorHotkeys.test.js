import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {
    attachHotkeyHandler,
    deferred,
    mockFetch,
    testUser,
    useFetch,
} from './mocks.js';
import {createExpenseCalculatorView} from '../../public/js/views/expenseCalculator.js';
import {closeAllModals, createModal} from '../../public/js/modal.js';
import {RoutePath} from '../../public/js/routes.js';

const LIST_PATH = RoutePath.API_EXPENSE_CALCULATIONS;
const CALCULATIONS = [
    {id: 1, title: 'Household', currency: 'EUR', created: '2026-01-01 00:00:00'},
];
const NOW_DEC_2026 = () => new Date(2026, 11, 28, 12, 0, 0, 0);
const ZERO_TOTALS = Object.freeze({incomeCents: 0, expenseCents: 0, netCents: 0});
const ALL_ARROWS = ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'];

function detailsFor(calculation) {
    return {calculation, transactions: []};
}

function summaryBody(params) {
    return {
        view: params.get('view') ?? '',
        periods: [],
        total: {...ZERO_TOTALS},
    };
}

function monthlySummary(year, month, date) {
    const paddedMonth = String(month).padStart(2, '0');
    const periods = [{
        year,
        month,
        startDate: `${year}-${paddedMonth}-01`,
        endDate: `${year}-${paddedMonth}-28`,
        occurrences: [{transactionId: 1, date, type: 'expense', amountCents: 1000}],
        totals: {incomeCents: 0, expenseCents: 1000, netCents: -1000},
    }];
    return {
        view: 'monthly',
        periods,
        total: {incomeCents: 0, expenseCents: 1000, netCents: -1000},
    };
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
        const detailMatch = /^\/api\/expense-calculator\/calculations\/([0-9]+)$/.exec(parsed.pathname);
        if (detailMatch !== null && method === 'GET') {
            if (overrides.detail !== undefined) {
                const result = overrides.detail(Number(detailMatch[1]), parsed, options);
                if (result !== undefined) {
                    return result;
                }
            }
            return {status: 200, body: detailsFor(CALCULATIONS[0])};
        }
        const summaryMatch = /^\/api\/expense-calculator\/calculations\/([0-9]+)\/summary$/.exec(parsed.pathname);
        if (summaryMatch !== null && method === 'GET') {
            if (overrides.summary !== undefined) {
                const result = overrides.summary(Number(summaryMatch[1]), parsed.searchParams, options);
                if (result !== undefined) {
                    return result;
                }
            }
            return {status: 200, body: summaryBody(parsed.searchParams)};
        }
        return {status: 404, body: null};
    };
}

function mountView(handler, fixture, {
    query = new URLSearchParams(),
    signal = null,
    onCleanup = () => {},
    now = NOW_DEC_2026,
} = {}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const view = createExpenseCalculatorView({
        session: {getUser: () => testUser({accessLevel: 100})},
        query,
        syncUrl: () => {},
        now,
        signal,
        onCleanup,
    });
    const hotkeys = attachHotkeyHandler(view);
    fixture.append(hotkeys.container);
    return {
        view,
        fetchMock,
        restore() {
            hotkeys.destroy();
            restoreFetch();
        },
    };
}

async function loadOpenView(handler, fixture, options = {}) {
    const mounted = mountView(handler, fixture, options);
    await settle(30);
    mounted.view.querySelector('.expense-calculator-list-item').click();
    await settle(30);
    return mounted;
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

function summaryCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname.endsWith('/summary')
    ));
}

function lastSummaryParams(fetchMock) {
    const calls = summaryCalls(fetchMock);
    assertTrue(calls.length > 0, 'expected a summary request');
    return new URL(calls.at(-1).url, 'http://localhost').searchParams;
}

function periodHeading(view) {
    return view.querySelector('.expense-calculator-period-heading')?.textContent;
}

function pressedView(view) {
    return view.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.getAttribute('data-view');
}

export async function testArrowLeftAndRightNavigatePeriodsInEveryView(fixture) {
    const mounted = await loadOpenView(baseHandler(), fixture);
    const {view, fetchMock, restore} = mounted;
    try {
        let params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'monthly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('month'), '12');

        let count = summaryCalls(fetchMock).length;
        let event = pressKey(view, 'ArrowRight');
        assertTrue(event.defaultPrevented, 'ArrowRight should perform period navigation');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count + 1);
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'monthly');
        assertEqual(params.get('year'), '2027');
        assertEqual(params.get('month'), '1');
        assertEqual(params.get('week'), null);
        assertEqual(periodHeading(view), 'January 2027');

        count = summaryCalls(fetchMock).length;
        event = pressKey(view, 'ArrowLeft');
        assertTrue(event.defaultPrevented, 'ArrowLeft should perform period navigation');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count + 1);
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'monthly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('month'), '12');
        assertEqual(periodHeading(view), 'December 2026');

        view.querySelector('.expense-calculator-view-button[data-view="annual"]').click();
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('view'), 'annual');
        count = summaryCalls(fetchMock).length;
        event = pressKey(view, 'ArrowRight');
        assertTrue(event.defaultPrevented, 'ArrowRight should move to the next annual period');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count + 1);
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'annual');
        assertEqual(params.get('year'), '2027');
        assertEqual(params.get('month'), null);
        assertEqual(params.get('week'), null);
        assertEqual(periodHeading(view), '2027');

        event = pressKey(view, 'ArrowLeft');
        assertTrue(event.defaultPrevented, 'ArrowLeft should move to the previous annual period');
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'annual');
        assertEqual(params.get('year'), '2026');
        assertEqual(periodHeading(view), '2026');

        view.querySelector('.expense-calculator-view-button[data-view="weekly"]').click();
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'weekly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('week'), '53');
        assertEqual(params.get('month'), null);
        assertEqual(periodHeading(view), '2026 CW 53');

        count = summaryCalls(fetchMock).length;
        event = pressKey(view, 'ArrowRight');
        assertTrue(event.defaultPrevented, 'ArrowRight should move to the next ISO week');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count + 1);
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'weekly');
        assertEqual(params.get('year'), '2027');
        assertEqual(params.get('week'), '1');
        assertEqual(params.get('month'), null);
        assertEqual(periodHeading(view), '2027 CW 1');

        event = pressKey(view, 'ArrowLeft');
        assertTrue(event.defaultPrevented, 'ArrowLeft should move to the previous ISO week');
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'weekly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('week'), '53');
        assertEqual(periodHeading(view), '2026 CW 53');
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testArrowUpAndDownSwitchViewsAndRespectBoundaries(fixture) {
    const mounted = await loadOpenView(baseHandler(), fixture);
    const {view, fetchMock, restore} = mounted;
    try {
        assertEqual(pressedView(view), 'monthly');
        assertEqual(periodHeading(view), 'December 2026');

        let count = summaryCalls(fetchMock).length;
        let event = pressKey(view, 'ArrowUp');
        assertTrue(event.defaultPrevented, 'ArrowUp should switch to the broader view');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count + 1);
        let params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'annual');
        assertEqual(params.get('year'), '2026');
        assertEqual(pressedView(view), 'annual');
        assertEqual(periodHeading(view), '2026');

        count = summaryCalls(fetchMock).length;
        event = pressKey(view, 'ArrowUp');
        assertFalse(event.defaultPrevented, 'ArrowUp at Annual must not be intercepted');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count, 'ArrowUp at Annual must not request a summary');
        assertEqual(pressedView(view), 'annual');
        assertEqual(periodHeading(view), '2026');

        event = pressKey(view, 'ArrowDown');
        assertTrue(event.defaultPrevented, 'ArrowDown should switch to the narrower view');
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'monthly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('month'), '12');
        assertEqual(pressedView(view), 'monthly');
        assertEqual(periodHeading(view), 'December 2026');

        event = pressKey(view, 'ArrowDown');
        assertTrue(event.defaultPrevented, 'ArrowDown should reach the Weekly view');
        await settle();
        params = lastSummaryParams(fetchMock);
        assertEqual(params.get('view'), 'weekly');
        assertEqual(params.get('year'), '2026');
        assertEqual(params.get('week'), '53');
        assertEqual(pressedView(view), 'weekly');
        assertEqual(periodHeading(view), '2026 CW 53');

        count = summaryCalls(fetchMock).length;
        event = pressKey(view, 'ArrowDown');
        assertFalse(event.defaultPrevented, 'ArrowDown at Weekly must not be intercepted');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count, 'ArrowDown at Weekly must not request a summary');
        assertEqual(pressedView(view), 'weekly');
        assertEqual(periodHeading(view), '2026 CW 53');

        event = pressKey(view, 'ArrowUp');
        assertTrue(event.defaultPrevented, 'ArrowUp should return to Monthly');
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('view'), 'monthly');
        assertEqual(pressedView(view), 'monthly');
        assertEqual(periodHeading(view), 'December 2026');

        event = pressKey(view, 'ArrowUp');
        assertTrue(event.defaultPrevented, 'ArrowUp should return to Annual');
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('view'), 'annual');
        assertEqual(pressedView(view), 'annual');
        assertEqual(periodHeading(view), '2026');
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testArrowHotkeysDoNothingInEmptyAndAddViews(fixture) {
    const mounted = mountView(baseHandler({calculations: []}), fixture);
    const {view, fetchMock, restore} = mounted;
    try {
        await settle(30);
        assertTrue(view.querySelector('.expense-calculator-empty') !== null);
        const callsBefore = fetchMock.calls.length;
        for (const key of ALL_ARROWS) {
            const event = pressKey(view, key);
            assertFalse(event.defaultPrevented, `${key} must not be intercepted in the empty view`);
        }
        await settle();
        assertEqual(fetchMock.calls.length, callsBefore, 'empty view arrows must not make requests');

        view.querySelector('.expense-calculator-add-button').click();
        const form = view.querySelector('.expense-calculator-add-form');
        assertTrue(form !== null);
        const addCallsBefore = fetchMock.calls.length;
        for (const key of ALL_ARROWS) {
            const event = pressKey(view, key);
            assertFalse(event.defaultPrevented, `${key} must not be intercepted in the add view`);
        }
        assertFalse(pressKey(form.querySelector('input[name="title"]'), 'ArrowRight').defaultPrevented,
            'the title input must keep native arrow behavior');
        await settle();
        assertEqual(fetchMock.calls.length, addCallsBefore, 'add view arrows must not make requests');
        assertTrue(view.querySelector('.expense-calculator-add-form') === form);
        assertTrue(view.querySelector('.expense-calculator-add-transaction').disabled);
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testArrowHotkeysDoNothingInAddViewOpenedFromCalculation(fixture) {
    const mounted = await loadOpenView(baseHandler(), fixture);
    const {view, fetchMock, restore} = mounted;
    try {
        view.querySelector('.expense-calculator-add-button').click();
        const form = view.querySelector('.expense-calculator-add-form');
        assertTrue(form !== null);
        const callsBefore = fetchMock.calls.length;
        for (const key of ALL_ARROWS) {
            const event = pressKey(view, key);
            assertFalse(event.defaultPrevented, `${key} must not change a calculation while adding`);
        }
        await settle();
        assertEqual(fetchMock.calls.length, callsBefore, 'add view arrows must not change the period or view');
        view.querySelector('.expense-calculator-cancel').click();
        assertEqual(view.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.getAttribute('data-view'),
            'monthly');
        assertEqual(periodHeading(view), 'December 2026');
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testArrowHotkeysDoNothingWhileLoadingAndAfterDetailError(fixture) {
    const detailResponse = deferred();
    const loading = mountView(baseHandler({
        detail: () => detailResponse.promise,
    }), fixture);
    try {
        await settle(30);
        loading.view.querySelector('.expense-calculator-list-item').click();
        await settle();
        assertTrue(loading.view.querySelector('.expense-calculator-status')?.textContent.includes('Loading calculation'));
        for (const key of ALL_ARROWS) {
            const event = pressKey(loading.view, key);
            assertFalse(event.defaultPrevented, `${key} must not be intercepted while detail loads`);
        }
        assertEqual(summaryCalls(loading.fetchMock).length, 0,
            'arrows must not request a summary while the detail is loading');
        detailResponse.resolve({status: 200, body: detailsFor(CALCULATIONS[0])});
        await settle(30);
    } finally {
        closeAllModals();
        loading.restore();
    }

    const failed = mountView(baseHandler({
        detail: () => ({status: 500, body: null}),
    }), fixture);
    try {
        await settle(30);
        failed.view.querySelector('.expense-calculator-list-item').click();
        await settle(30);
        assertTrue(failed.view.querySelector('.expense-calculator-view-selector') === null,
            'a detail error must not render the calculation workspace');
        const callsBefore = failed.fetchMock.calls.length;
        for (const key of ALL_ARROWS) {
            const event = pressKey(failed.view, key);
            assertFalse(event.defaultPrevented, `${key} must not be intercepted in the error view`);
        }
        await settle();
        assertEqual(summaryCalls(failed.fetchMock).length, 0,
            'arrows must not request a summary in the error view');
        assertEqual(failed.fetchMock.calls.length, callsBefore);
    } finally {
        closeAllModals();
        failed.restore();
    }
}

export async function testArrowHotkeysIgnoreEditableTargetsModifiersAndPreventedEvents(fixture) {
    const mounted = await loadOpenView(baseHandler(), fixture);
    const {view, fetchMock, restore} = mounted;
    try {
        const count = summaryCalls(fetchMock).length;
        const input = document.createElement('input');
        const textarea = document.createElement('textarea');
        const select = document.createElement('select');
        const editable = document.createElement('div');
        editable.setAttribute('contenteditable', 'true');
        editable.textContent = 'editable';
        view.append(input, textarea, select, editable);
        for (const target of [input, textarea, select, editable]) {
            for (const key of ALL_ARROWS) {
                const event = pressKey(target, key);
                assertFalse(event.defaultPrevented,
                    `${target.tagName.toLowerCase()} ${key} must retain native behavior`);
            }
        }
        input.remove();
        textarea.remove();
        select.remove();
        editable.remove();
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count, 'editable targets must not navigate periods or views');

        for (const modifier of ['altKey', 'ctrlKey', 'metaKey', 'shiftKey']) {
            const event = pressKey(view, 'ArrowRight', {[modifier]: true});
            assertFalse(event.defaultPrevented, `${modifier} arrows must not be intercepted`);
        }
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count, 'modified arrows must not navigate');

        const prevented = new KeyboardEvent('keydown', {
            key: 'ArrowRight',
            bubbles: true,
            cancelable: true,
        });
        prevented.preventDefault();
        view.dispatchEvent(prevented);
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count, 'prevented arrows must not navigate');
        assertEqual(pressedView(view), 'monthly');
        assertEqual(periodHeading(view), 'December 2026');
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testArrowHotkeysAreSuppressedByModalsAndResumeAfterClose(fixture) {
    const mounted = await loadOpenView(baseHandler(), fixture);
    const {view, fetchMock, restore} = mounted;
    try {
        view.querySelector('.expense-calculator-add-transaction').click();
        assertTrue(document.querySelector('.modal-backdrop') !== null, 'expected the transaction modal');
        let count = summaryCalls(fetchMock).length;
        for (const key of ALL_ARROWS) {
            const event = pressKey(view, key);
            assertFalse(event.defaultPrevented, `${key} must be ignored while a modal is open`);
        }
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count, 'modal-open arrows must not navigate');
        assertEqual(pressedView(view), 'monthly');
        assertEqual(periodHeading(view), 'December 2026');

        document.querySelector('.expense-calculator-transaction-cancel').click();
        assertEqual(document.querySelector('.modal-backdrop'), null);
        const resumed = pressKey(view, 'ArrowRight');
        assertTrue(resumed.defaultPrevented, 'shortcuts should work again after closing the modal');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count + 1);
        assertEqual(lastSummaryParams(fetchMock).get('month'), '1');
        assertEqual(periodHeading(view), 'January 2027');

        const genericModal = createModal({content: document.createElement('p')});
        count = summaryCalls(fetchMock).length;
        const blocked = pressKey(view, 'ArrowLeft');
        assertFalse(blocked.defaultPrevented, 'any modal backdrop must suppress shortcuts');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count);
        genericModal.close();
        const afterModal = pressKey(view, 'ArrowLeft');
        assertTrue(afterModal.defaultPrevented, 'shortcuts should resume after any modal closes');
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('month'), '12');
        assertEqual(periodHeading(view), 'December 2026');
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testArrowHotkeysAreSuppressedByNativeAndAriaDialogs(fixture) {
    const mounted = await loadOpenView(baseHandler(), fixture);
    const {view, fetchMock, restore} = mounted;
    const nativeDialog = document.createElement('dialog');
    nativeDialog.setAttribute('open', '');
    const ariaDialog = document.createElement('div');
    ariaDialog.setAttribute('role', 'dialog');
    ariaDialog.setAttribute('aria-modal', 'true');
    try {
        const count = summaryCalls(fetchMock).length;
        document.body.append(nativeDialog);
        try {
            const event = pressKey(view, 'ArrowRight');
            assertFalse(event.defaultPrevented, 'an open native dialog must suppress shortcuts');
        } finally {
            nativeDialog.remove();
        }
        document.body.append(ariaDialog);
        try {
            const event = pressKey(view, 'ArrowUp');
            assertFalse(event.defaultPrevented, 'an aria-modal dialog must suppress shortcuts');
        } finally {
            ariaDialog.remove();
        }
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count, 'blocked shortcuts must not request summaries');
        assertEqual(pressedView(view), 'monthly');
        assertEqual(periodHeading(view), 'December 2026');

        const resumed = pressKey(view, 'ArrowRight');
        assertTrue(resumed.defaultPrevented, 'shortcuts should resume after dialogs close');
        await settle();
        assertEqual(lastSummaryParams(fetchMock).get('month'), '1');
    } finally {
        nativeDialog.remove();
        ariaDialog.remove();
        closeAllModals();
        restore();
    }
}

export async function testArrowRepeatNavigatesEachPeriod(fixture) {
    const mounted = await loadOpenView(baseHandler(), fixture);
    const {view, fetchMock, restore} = mounted;
    try {
        const count = summaryCalls(fetchMock).length;
        const first = pressKey(view, 'ArrowRight', {repeat: true});
        assertTrue(first.defaultPrevented, 'repeated ArrowRight should navigate');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count + 1);
        assertEqual(lastSummaryParams(fetchMock).get('year'), '2027');
        assertEqual(lastSummaryParams(fetchMock).get('month'), '1');

        const second = pressKey(view, 'ArrowRight', {repeat: true});
        assertTrue(second.defaultPrevented, 'a held ArrowRight should navigate again');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count + 2);
        assertEqual(lastSummaryParams(fetchMock).get('year'), '2027');
        assertEqual(lastSummaryParams(fetchMock).get('month'), '2');
        assertEqual(periodHeading(view), 'February 2027');

        const back = pressKey(view, 'ArrowLeft', {repeat: true});
        assertTrue(back.defaultPrevented, 'a held ArrowLeft should navigate again');
        await settle();
        assertEqual(summaryCalls(fetchMock).length, count + 3);
        assertEqual(lastSummaryParams(fetchMock).get('month'), '1');
        assertEqual(periodHeading(view), 'January 2027');
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testArrowHotkeysAreNoOpsAfterAbortAndCleanup(fixture) {
    const controller = new AbortController();
    const aborted = await loadOpenView(baseHandler(), fixture, {
        signal: controller.signal,
    });
    try {
        const count = summaryCalls(aborted.fetchMock).length;
        controller.abort();
        for (const key of ALL_ARROWS) {
            const event = pressKey(aborted.view, key);
            assertFalse(event.defaultPrevented, `${key} must be ignored after the view aborts`);
        }
        await settle();
        assertEqual(summaryCalls(aborted.fetchMock).length, count, 'aborted views must not navigate');
        assertEqual(periodHeading(aborted.view), 'December 2026');
    } finally {
        closeAllModals();
        aborted.restore();
    }

    let cleanup = null;
    const cleaned = await loadOpenView(baseHandler(), fixture, {
        onCleanup: (callback) => {
            cleanup = callback;
        },
    });
    try {
        const count = summaryCalls(cleaned.fetchMock).length;
        assertTrue(typeof cleanup === 'function', 'the view should register cleanup');
        cleanup();
        for (const key of ALL_ARROWS) {
            const event = pressKey(cleaned.view, key);
            assertFalse(event.defaultPrevented, `${key} must be ignored after cleanup`);
        }
        await settle();
        assertEqual(summaryCalls(cleaned.fetchMock).length, count, 'cleaned-up views must not navigate');
        assertEqual(periodHeading(cleaned.view), 'December 2026');
    } finally {
        closeAllModals();
        cleaned.restore();
    }
}

export async function testArrowShortcutsKeepStaleSummaryGuards(fixture) {
    const requests = [];
    const mounted = mountView(baseHandler({
        summary: (_id, params) => {
            const request = {params: new URLSearchParams(params), deferred: deferred()};
            requests.push(request);
            return request.deferred.promise;
        },
    }), fixture);
    const {view, restore} = mounted;
    try {
        await settle(30);
        view.querySelector('.expense-calculator-list-item').click();
        await settle(30);
        assertEqual(requests.length, 1, 'the initial monthly summary should be pending');

        assertTrue(pressKey(view, 'ArrowRight').defaultPrevented);
        assertTrue(pressKey(view, 'ArrowRight').defaultPrevented);
        await settle();
        assertEqual(requests.length, 3, 'each shortcut should request its own summary');
        assertEqual(requests[1].params.get('month'), '1');
        assertEqual(requests[2].params.get('month'), '2');
        assertEqual(periodHeading(view), 'February 2027');

        requests[2].deferred.resolve({status: 200, body: monthlySummary(2027, 2, '2027-02-10')});
        await settle(30);
        assertEqual(
            [...view.querySelectorAll('.expense-calculator-occurrence-date')].map((node) => node.textContent).join('|'),
            '2027-02-10',
        );

        requests[1].deferred.resolve({status: 200, body: monthlySummary(2027, 1, '2027-01-10')});
        requests[0].deferred.resolve({status: 200, body: monthlySummary(2026, 12, '2026-12-10')});
        await settle(30);
        assertEqual(
            [...view.querySelectorAll('.expense-calculator-occurrence-date')].map((node) => node.textContent).join('|'),
            '2027-02-10',
            'stale summary responses from earlier shortcuts must be ignored',
        );
        assertEqual(periodHeading(view), 'February 2027');
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testArrowHotkeysExposeAccessibilityAndPreserveFocus(fixture) {
    const mounted = await loadOpenView(baseHandler(), fixture);
    const {view, fetchMock, restore} = mounted;
    try {
        const viewSelector = view.querySelector('.expense-calculator-view-selector');
        assertEqual(viewSelector?.getAttribute('role'), 'group');
        assertEqual(viewSelector?.getAttribute('aria-label'), 'View');
        assertEqual(viewSelector?.getAttribute('aria-keyshortcuts'), 'ArrowUp ArrowDown');
        const periodNav = view.querySelector('.expense-calculator-period-nav');
        assertEqual(periodNav?.getAttribute('role'), 'group');
        assertEqual(periodNav?.getAttribute('aria-label'), 'Period navigation');
        assertEqual(periodNav?.getAttribute('aria-keyshortcuts'), 'ArrowLeft ArrowRight');

        const buttons = [
            ...view.querySelectorAll('.expense-calculator-view-button'),
            ...view.querySelectorAll('.expense-calculator-period-button'),
        ];
        assertEqual(buttons.length, 6);
        for (const button of buttons) {
            assertEqual(button.tagName, 'BUTTON');
            assertEqual(button.getAttribute('type'), 'button');
            assertFalse(button.disabled, `${button.textContent} button must stay keyboard accessible`);
            assertTrue(button.tabIndex >= 0, `${button.textContent} button must remain in the tab order`);
        }

        assertEqual(view.querySelector('.expense-calculator-view-button[aria-pressed="true"]')?.textContent, 'Monthly');
        assertEqual(view.querySelector('.expense-calculator-view-button[data-view="annual"]')?.getAttribute('aria-pressed'),
            'false');
        assertEqual(periodHeading(view), 'December 2026');

        const previousButton = view.querySelector('.expense-calculator-previous');
        previousButton.focus();
        assertEqual(document.activeElement, previousButton);

        const up = pressKey(previousButton, 'ArrowUp');
        assertTrue(up.defaultPrevented);
        await settle();
        assertEqual(document.activeElement, previousButton, 'view shortcuts must not steal focus');
        assertEqual(pressedView(view), 'annual');
        assertEqual(view.querySelector('.expense-calculator-view-button[data-view="monthly"]')?.getAttribute('aria-pressed'),
            'false');
        assertEqual(periodHeading(view), '2026');

        const left = pressKey(previousButton, 'ArrowLeft');
        assertTrue(left.defaultPrevented);
        await settle();
        assertEqual(document.activeElement, previousButton, 'period shortcuts must not steal focus');
        assertEqual(periodHeading(view), '2025');

        const down = pressKey(previousButton, 'ArrowDown');
        assertTrue(down.defaultPrevented);
        await settle();
        assertEqual(pressedView(view), 'monthly');
        assertEqual(periodHeading(view), 'December 2025');
        assertEqual(summaryCalls(fetchMock).length, 4);
    } finally {
        closeAllModals();
        restore();
    }
}
