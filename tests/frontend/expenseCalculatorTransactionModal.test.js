import {assertDeepEqual, assertEqual, assertFalse, assertTrue, settle} from './assert.js';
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
import {RoutePath} from '../../public/js/routes.js';
import {LIMITS} from '../../public/js/validation.js';

const HOUSEHOLD = {id: 1, title: 'Household', currency: 'EUR', created: '2026-01-01 00:00:00'};
const CALCULATIONS = [HOUSEHOLD];
const NOW_DEC_2026 = () => new Date(2026, 11, 28, 12, 0, 0, 0);
const ZERO_TOTALS = Object.freeze({incomeCents: 0, expenseCents: 0, netCents: 0});

function calculationPath(id) {
    return RoutePath.API_EXPENSE_CALCULATION.replace('{calculationId}', String(id));
}

function transactionsPath(id) {
    return RoutePath.API_EXPENSE_CALCULATION_TRANSACTIONS_POST.replace('{calculationId}', String(id));
}

function transactionPath(calculationId, transactionId) {
    return RoutePath.API_EXPENSE_CALCULATION_TRANSACTION_UPDATE
        .replace('{calculationId}', String(calculationId))
        .replace('{transactionId}', String(transactionId));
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

function weeklySummary(year, week, occurrences = []) {
    const totals = sumOccurrences(occurrences);
    return {
        view: 'weekly',
        periods: [{
            isoYear: year,
            weekNumber: week,
            ...isoWeekBounds(year, week),
            occurrences,
            totals,
        }],
        total: totals,
    };
}

function annualSummary(year, occurrencesByWeek = {}, total = ZERO_TOTALS) {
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

function sumOccurrences(occurrences) {
    const incomeCents = occurrences
        .filter((occurrence) => occurrence.type === 'income')
        .reduce((total, occurrence) => total + occurrence.amountCents, 0);
    const expenseCents = occurrences
        .filter((occurrence) => occurrence.type !== 'income')
        .reduce((total, occurrence) => total + occurrence.amountCents, 0);
    return {incomeCents, expenseCents, netCents: incomeCents - expenseCents};
}

function makeTransaction(overrides = {}) {
    return {
        id: 41,
        calculationId: 1,
        type: 'expense',
        amountCents: 1234,
        interval: 'once',
        frequency: 1,
        dayOfWeek: null,
        dayOfMonth: null,
        month: null,
        startDate: '2026-12-01',
        endDate: '2026-12-01',
        created: '2026-12-01 00:00:00',
        updated: '2026-12-01 00:00:00',
        ...overrides,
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
            return {status: 200, body: {calculations: overrides.calculations ?? CALCULATIONS}};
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
            return {status: 200, body: {calculation, transactions: overrides.transactions ?? []}};
        }
        const summaryMatch = /^\/api\/expense-calculator\/calculations\/([0-9]+)\/summary$/.exec(parsed.pathname);
        if (summaryMatch !== null && method === 'GET') {
            if (overrides.summary !== undefined) {
                const result = overrides.summary(Number(summaryMatch[1]), parsed.searchParams, options);
                if (result !== undefined) {
                    return result;
                }
            }
            return {status: 200, body: emptySummaryFor(parsed.searchParams)};
        }
        const collectionMatch = /^\/api\/expense-calculator\/calculations\/([0-9]+)\/transactions$/.exec(parsed.pathname);
        if (collectionMatch !== null && method === 'POST') {
            if (overrides.post !== undefined) {
                return overrides.post(Number(collectionMatch[1]), parsed, options);
            }
            return {status: 500, body: null};
        }
        const transactionMatch = /^\/api\/expense-calculator\/calculations\/([0-9]+)\/transactions\/([0-9]+)$/.exec(parsed.pathname);
        if (transactionMatch !== null && method === 'PATCH') {
            if (overrides.patch !== undefined) {
                return overrides.patch(
                    Number(transactionMatch[1]),
                    Number(transactionMatch[2]),
                    parsed,
                    options,
                );
            }
            return {status: 500, body: null};
        }
        if (transactionMatch !== null && method === 'DELETE') {
            if (overrides.delete !== undefined) {
                return overrides.delete(
                    Number(transactionMatch[1]),
                    Number(transactionMatch[2]),
                    parsed,
                    options,
                );
            }
            return {status: 500, body: null};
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

function mountView(handler, {cleanups = []} = {}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const view = createExpenseCalculatorView({
        session: {getUser: () => testUser({accessLevel: 100})},
        query: new URLSearchParams(),
        syncUrl: () => {},
        onCleanup: (callback) => {
            cleanups.push(callback);
        },
        now: NOW_DEC_2026,
    });
    return {
        view,
        fetchMock,
        cleanups,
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

function transactionModal() {
    const panel = document.querySelector('.expense-calculator-transaction-panel');
    return panel?.closest('.modal-backdrop') ?? null;
}

function openAddModal(view) {
    const add = view.querySelector('.expense-calculator-add-transaction');
    assertTrue(add !== null, 'expected Add Transaction button');
    add.click();
    const modal = transactionModal();
    assertTrue(modal !== null, 'expected the transaction modal to open');
    return {modal, form: modal.querySelector('.expense-calculator-transaction-form')};
}

function openEditModal(view, selector = '.expense-calculator-occurrence-edit') {
    const edit = view.querySelector(selector);
    assertTrue(edit !== null, 'expected an occurrence Edit button');
    edit.click();
    const modal = transactionModal();
    assertTrue(modal !== null, 'expected the edit transaction modal to open');
    return {edit, modal, form: modal.querySelector('.expense-calculator-transaction-form')};
}

function field(form, name) {
    const input = form.querySelector(`[name="${name}"]`);
    assertTrue(input !== null, `expected field ${name}`);
    return input;
}

function fieldWrapper(form, name) {
    const wrapper = field(form, name).closest('.field');
    assertTrue(wrapper !== null, `expected field wrapper ${name}`);
    return wrapper;
}

function fieldError(form, name) {
    const error = fieldWrapper(form, name).querySelector('.field-error');
    assertTrue(error !== null, `expected field error ${name}`);
    return error;
}

function fieldIsVisible(form, name) {
    const input = field(form, name);
    return !input.disabled && !input.hidden && !fieldWrapper(form, name).hidden;
}

function setSelect(form, name, value) {
    const input = field(form, name);
    input.value = value;
    input.dispatchEvent(new Event('change', {bubbles: true}));
}

function fillRequired(form, {amount = '12.50', startDate = '2026-12-01', endDate = '2026-12-31'} = {}) {
    field(form, 'amount').value = amount;
    field(form, 'startDate').value = startDate;
    field(form, 'endDate').value = endDate;
}

function formMessage(form) {
    const message = form.querySelector('.form-message');
    assertTrue(message !== null, 'expected form message');
    return message;
}

function requestPath(call) {
    return new URL(call.url, 'http://localhost').pathname;
}

function methodCalls(fetchMock, method) {
    return fetchMock.calls.filter((call) => (call.options.method ?? 'GET') === method);
}

function pathCallCount(fetchMock, path, method = 'GET') {
    return fetchMock.calls.filter((call) => (
        requestPath(call) === path && (call.options.method ?? 'GET') === method
    )).length;
}

function totalValue(root, key) {
    return root.querySelector(`.expense-calculator-total[data-total="${key}"] dd`)?.textContent;
}

function occurrenceValues(root) {
    return [...root.querySelectorAll('.expense-calculator-occurrence')].map((row) => [
        row.querySelector('.expense-calculator-occurrence-date')?.textContent,
        row.querySelector('.expense-calculator-occurrence-type')?.textContent,
        row.querySelector('.expense-calculator-occurrence-amount')?.textContent,
    ]);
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

export async function testModalOpensWithCalculationTitleDefaultsAndClosesWithoutRequests() {
    const mounted = await loadView(baseHandler());
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const callsBefore = fetchMock.calls.length;
        const {modal, form} = openAddModal(view);

        assertEqual(modal.getAttribute('role'), 'dialog');
        assertEqual(modal.getAttribute('aria-modal'), 'true');
        const title = modal.querySelector('.expense-calculator-transaction-title');
        assertTrue(title !== null);
        assertEqual(title.textContent, 'Add transaction – Household');
        assertEqual(modal.getAttribute('aria-labelledby'), title.id);
        assertEqual(modal.querySelector('.expense-calculator-transaction-delete'), null,
            'create mode must not show Delete transaction');

        const type = field(form, 'type');
        assertEqual(type.tagName, 'SELECT');
        assertEqual(type.value, 'expense');
        assertEqual(
            [...type.options].map((option) => `${option.value}:${option.textContent}`).join('|'),
            'expense:Expense|income:Income',
        );
        assertEqual(field(form, 'amount').type, 'text');
        assertEqual(field(form, 'amount').getAttribute('inputmode'), 'decimal');
        assertTrue(form.textContent.includes('EUR (€)'), 'the modal should show EUR currency context');

        const interval = field(form, 'interval');
        assertEqual(interval.tagName, 'SELECT');
        assertEqual(interval.value, 'once');
        assertEqual(
            [...interval.options].map((option) => `${option.value}:${option.textContent}`).join('|'),
            'once:Once|weekly:Weekly|monthly:Monthly|annually:Annually',
        );

        const frequency = field(form, 'frequency');
        assertEqual(frequency.value, '1');
        assertTrue(frequency.disabled);
        assertTrue(frequency.hidden);
        assertTrue(fieldWrapper(form, 'frequency').hidden);
        for (const hiddenField of ['dayOfWeek', 'dayOfMonth', 'month']) {
            assertFalse(fieldIsVisible(form, hiddenField), `${hiddenField} should be hidden for Once`);
        }
        for (const dateField of ['startDate', 'endDate']) {
            const input = field(form, dateField);
            assertEqual(input.tagName, 'INPUT');
            assertEqual(input.type, 'date');
            assertTrue(input.required);
        }
        assertEqual(field(form, 'startDate').value, '');
        assertEqual(field(form, 'endDate').value, '');
        assertEqual(form.querySelector('.expense-calculator-transaction-save').textContent, 'Save');
        assertEqual(form.querySelector('.expense-calculator-transaction-cancel').textContent, 'Cancel');

        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        assertEqual(transactionModal(), null, 'Escape should close the modal');
        assertEqual(fetchMock.calls.length, callsBefore, 'Escape must not send a request');

        const reopenedForBackdrop = openAddModal(view).modal;
        reopenedForBackdrop.click();
        assertEqual(transactionModal(), null, 'backdrop click should close the modal');
        assertEqual(fetchMock.calls.length, callsBefore, 'backdrop close must not send a request');

        const reopenedForCancel = openAddModal(view).form;
        reopenedForCancel.querySelector('.expense-calculator-transaction-cancel').click();
        assertEqual(transactionModal(), null, 'Cancel should close the modal');
        assertEqual(fetchMock.calls.length, callsBefore, 'Cancel must not send a request');
    } finally {
        restore();
    }
}

export async function testConditionalScheduleFieldsFollowTheSelectedInterval() {
    const mounted = await loadView(baseHandler());
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const {form} = openAddModal(view);

        assertFalse(fieldIsVisible(form, 'frequency'));
        assertFalse(fieldIsVisible(form, 'dayOfWeek'));
        assertFalse(fieldIsVisible(form, 'dayOfMonth'));
        assertFalse(fieldIsVisible(form, 'month'));

        setSelect(form, 'interval', 'weekly');
        assertTrue(fieldIsVisible(form, 'frequency'));
        assertTrue(fieldIsVisible(form, 'dayOfWeek'));
        assertFalse(fieldIsVisible(form, 'dayOfMonth'));
        assertFalse(fieldIsVisible(form, 'month'));
        assertEqual(form.querySelector('label[for="field-frequency"]').textContent, 'Every N weeks');
        assertEqual(
            [...field(form, 'dayOfWeek').options].map((option) => `${option.value}:${option.textContent}`).join('|'),
            '1:Monday|2:Tuesday|3:Wednesday|4:Thursday|5:Friday|6:Saturday|7:Sunday',
        );

        setSelect(form, 'interval', 'monthly');
        assertTrue(fieldIsVisible(form, 'frequency'));
        assertTrue(fieldIsVisible(form, 'dayOfMonth'));
        assertFalse(fieldIsVisible(form, 'dayOfWeek'));
        assertFalse(fieldIsVisible(form, 'month'));
        assertEqual(form.querySelector('label[for="field-frequency"]').textContent, 'Every N months');
        assertEqual(field(form, 'dayOfMonth').type, 'number');
        assertEqual(field(form, 'dayOfMonth').min, '1');
        assertEqual(field(form, 'dayOfMonth').max, '31');

        setSelect(form, 'interval', 'annually');
        assertTrue(fieldIsVisible(form, 'frequency'));
        assertTrue(fieldIsVisible(form, 'dayOfMonth'));
        assertTrue(fieldIsVisible(form, 'month'));
        assertFalse(fieldIsVisible(form, 'dayOfWeek'));
        assertEqual(form.querySelector('label[for="field-frequency"]').textContent, 'Every N years');
        assertEqual(
            [...field(form, 'month').options].map((option) => `${option.value}:${option.textContent}`).join('|'),
            '1:January|2:February|3:March|4:April|5:May|6:June|7:July|8:August|9:September|10:October|11:November|12:December',
        );

        setSelect(form, 'interval', 'once');
        assertFalse(fieldIsVisible(form, 'frequency'));
        assertFalse(fieldIsVisible(form, 'dayOfWeek'));
        assertFalse(fieldIsVisible(form, 'dayOfMonth'));
        assertFalse(fieldIsVisible(form, 'month'));
    } finally {
        restore();
    }
}

export async function testCreatePayloadsForAllIntervalsIncludingTwentiethOfEveryOtherMonth() {
    const posts = [];
    const handler = baseHandler({
        post: (calculationId, _parsed, options) => {
            const payload = JSON.parse(options.body);
            posts.push({calculationId, payload});
            return {status: 201, body: makeTransaction({id: posts.length, ...payload})};
        },
    });
    const mounted = await loadView(handler);
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const cases = [
            {
                fill(form) {
                    fillRequired(form, {
                        amount: '12',
                        startDate: '2026-12-01',
                        endDate: '2026-12-31',
                    });
                },
                expected: {
                    type: 'expense',
                    amountCents: 1200,
                    interval: 'once',
                    frequency: 1,
                    dayOfWeek: null,
                    dayOfMonth: null,
                    month: null,
                    startDate: '2026-12-01',
                    endDate: '2026-12-31',
                },
            },
            {
                fill(form) {
                    setSelect(form, 'type', 'income');
                    fillRequired(form, {
                        amount: '12.5',
                        startDate: '2026-12-01',
                        endDate: '2026-12-01',
                    });
                    setSelect(form, 'interval', 'weekly');
                    field(form, 'frequency').value = '2';
                    setSelect(form, 'dayOfWeek', '3');
                },
                expected: {
                    type: 'income',
                    amountCents: 1250,
                    interval: 'weekly',
                    frequency: 2,
                    dayOfWeek: 3,
                    dayOfMonth: null,
                    month: null,
                    startDate: '2026-12-01',
                    endDate: '2026-12-01',
                },
            },
            {
                fill(form) {
                    fillRequired(form, {
                        amount: '12.50',
                        startDate: '2026-01-20',
                        endDate: '2026-12-20',
                    });
                    setSelect(form, 'interval', 'monthly');
                    field(form, 'frequency').value = '2';
                    field(form, 'dayOfMonth').value = '20';
                },
                expected: {
                    type: 'expense',
                    amountCents: 1250,
                    interval: 'monthly',
                    frequency: 2,
                    dayOfWeek: null,
                    dayOfMonth: 20,
                    month: null,
                    startDate: '2026-01-20',
                    endDate: '2026-12-20',
                },
            },
            {
                fill(form) {
                    fillRequired(form, {
                        amount: '99.99',
                        startDate: '2026-01-01',
                        endDate: '2026-12-31',
                    });
                    setSelect(form, 'interval', 'annually');
                    setSelect(form, 'month', '2');
                    field(form, 'dayOfMonth').value = '29';
                },
                expected: {
                    type: 'expense',
                    amountCents: 9999,
                    interval: 'annually',
                    frequency: 1,
                    dayOfWeek: null,
                    dayOfMonth: 29,
                    month: 2,
                    startDate: '2026-01-01',
                    endDate: '2026-12-31',
                },
            },
        ];

        for (const testCase of cases) {
            const {form} = openAddModal(view);
            testCase.fill(form);
            await submitForm(form);
            await settle(40);
            assertEqual(transactionModal(), null, `${testCase.expected.interval} save should close the modal`);
            const call = posts.at(-1);
            assertTrue(call !== undefined, 'expected a create request');
            assertEqual(call.calculationId, 1);
            assertDeepEqual(call.payload, testCase.expected);
        }

        const postCalls = methodCalls(fetchMock, 'POST');
        assertEqual(postCalls.length, cases.length);
        assertTrue(postCalls.every((call) => requestPath(call) === transactionsPath(1)));
        assertTrue(postCalls.every((call) => call.options.signal === undefined));
    } finally {
        restore();
    }
}

export async function testFrequencyRulesValidateRangeAndForceOneForOnce() {
    const posts = [];
    const handler = baseHandler({
        post: (_calculationId, _parsed, options) => {
            const payload = JSON.parse(options.body);
            posts.push(payload);
            return {status: 201, body: makeTransaction({id: posts.length, ...payload})};
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        let opened = openAddModal(view);
        fillRequired(opened.form);
        setSelect(opened.form, 'interval', 'weekly');
        assertTrue(fieldIsVisible(opened.form, 'frequency'));
        assertEqual(opened.form.querySelector('label[for="field-frequency"]').textContent, 'Every N weeks');
        field(opened.form, 'frequency').value = '4';
        setSelect(opened.form, 'interval', 'once');
        assertFalse(fieldIsVisible(opened.form, 'frequency'));
        assertEqual(field(opened.form, 'frequency').value, '1');
        assertTrue(field(opened.form, 'frequency').disabled);
        await submitForm(opened.form);
        await settle(40);
        assertEqual(transactionModal(), null);
        assertEqual(posts.length, 1);
        assertEqual(posts[0].frequency, 1);
        assertEqual(posts[0].dayOfWeek, null);

        opened = openAddModal(view);
        fillRequired(opened.form);
        setSelect(opened.form, 'interval', 'monthly');
        assertEqual(opened.form.querySelector('label[for="field-frequency"]').textContent, 'Every N months');
        for (const invalid of ['', '0', '-1', '1.5', String(LIMITS.expenseFrequencyMax + 1)]) {
            field(opened.form, 'frequency').value = invalid;
            await submitForm(opened.form);
            assertEqual(posts.length, 1, `frequency ${invalid} must not send a request`);
            const error = fieldError(opened.form, 'frequency');
            assertFalse(error.hidden, 'invalid frequency should show a field error');
            assertTrue(error.textContent.length > 0);
            assertEqual(field(opened.form, 'frequency').getAttribute('aria-invalid'), 'true');
            assertTrue(transactionModal() !== null, 'invalid frequency must keep the modal open');
        }
        field(opened.form, 'frequency').value = String(LIMITS.expenseFrequencyMax);
        await submitForm(opened.form);
        await settle(40);
        assertEqual(posts.length, 2);
        assertEqual(posts[1].frequency, LIMITS.expenseFrequencyMax);
    } finally {
        restore();
    }
}

export async function testAmountValidationBlocksInvalidInputAndAcceptsMaximum() {
    const posts = [];
    const handler = baseHandler({
        post: (_calculationId, _parsed, options) => {
            const payload = JSON.parse(options.body);
            posts.push(payload);
            return {status: 201, body: makeTransaction({id: 1, ...payload})};
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const {form} = openAddModal(view);
        field(form, 'startDate').value = '2026-12-01';
        field(form, 'endDate').value = '2026-12-31';
        for (const invalid of ['', '0', '0.00', '-12', '12.345', '12,50', 'abc', '10000000']) {
            field(form, 'amount').value = invalid;
            await submitForm(form);
            assertEqual(posts.length, 0, `amount ${JSON.stringify(invalid)} must not send a request`);
            const error = fieldError(form, 'amount');
            assertFalse(error.hidden, `amount ${JSON.stringify(invalid)} should show a field error`);
            assertTrue(error.textContent.length > 0);
            assertEqual(field(form, 'amount').getAttribute('aria-invalid'), 'true');
            assertTrue(transactionModal() !== null, 'invalid amount must keep the modal open');
            assertFalse(formMessage(form).hidden);
        }
        field(form, 'amount').value = '9999999.99';
        await submitForm(form);
        await settle(40);
        assertEqual(posts.length, 1);
        assertEqual(posts[0].amountCents, LIMITS.expenseAmountMaxCents);
        assertEqual(transactionModal(), null);
    } finally {
        restore();
    }
}

export async function testDateValidationDefaultsEndDateAndRejectsOrdering() {
    const posts = [];
    const handler = baseHandler({
        post: (_calculationId, _parsed, options) => {
            const payload = JSON.parse(options.body);
            posts.push(payload);
            return {status: 201, body: makeTransaction({id: posts.length, ...payload})};
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        let opened = openAddModal(view);
        field(opened.form, 'amount').value = '12';

        await submitForm(opened.form);
        assertEqual(posts.length, 0, 'missing dates must not send a request');
        assertEqual(fieldError(opened.form, 'startDate').textContent, 'Start date is required.');
        assertEqual(fieldError(opened.form, 'endDate').textContent, 'End date is required.');
        assertFalse(fieldError(opened.form, 'startDate').hidden);
        assertFalse(fieldError(opened.form, 'endDate').hidden);

        field(opened.form, 'startDate').value = '2026-12-05';
        field(opened.form, 'startDate').dispatchEvent(new Event('change', {bubbles: true}));
        assertEqual(field(opened.form, 'endDate').value, '2026-12-05',
            'setting a start date should default an empty end date');

        field(opened.form, 'endDate').value = '';
        field(opened.form, 'startDate').value = '2026-12-01';
        await submitForm(opened.form);
        await settle(40);
        assertEqual(posts.length, 1);
        assertEqual(posts[0].startDate, '2026-12-01');
        assertEqual(posts[0].endDate, '2026-12-01');
        assertEqual(transactionModal(), null);

        opened = openAddModal(view);
        fillRequired(opened.form, {
            amount: '12',
            startDate: '2026-12-31',
            endDate: '2026-12-01',
        });
        await submitForm(opened.form);
        assertEqual(posts.length, 1);
        assertEqual(fieldError(opened.form, 'endDate').textContent, 'End date must not be before the start date.');
        assertFalse(fieldError(opened.form, 'endDate').hidden);
        assertTrue(transactionModal() !== null);
        assertEqual(field(opened.form, 'endDate').value, '2026-12-01');

        field(opened.form, 'endDate').value = '2026-12-31';
        await submitForm(opened.form);
        await settle(40);
        assertEqual(posts.length, 2);
        assertEqual(posts[1].startDate, '2026-12-31');
        assertEqual(posts[1].endDate, '2026-12-31');
        assertEqual(transactionModal(), null, 'equal start and end dates should be allowed');

        opened = openAddModal(view);
        field(opened.form, 'amount').value = '12';
        field(opened.form, 'startDate').value = '2026-02-30';
        field(opened.form, 'endDate').value = '2026-12-31';
        await submitForm(opened.form);
        assertEqual(posts.length, 2, 'impossible calendar dates must be rejected client-side');
        assertFalse(fieldError(opened.form, 'startDate').hidden);
        assertTrue(transactionModal() !== null);
    } finally {
        restore();
    }
}

export async function testCreateSuccessRefreshesDetailSummaryOccurrencesAndTotals() {
    let transactions = [];
    const handler = baseHandler({
        detail: () => ({status: 200, body: {calculation: HOUSEHOLD, transactions}}),
        summary: (_id, params) => {
            if (params.get('view') !== 'monthly') {
                return {status: 200, body: emptySummaryFor(params)};
            }
            const occurrences = transactions.map((transaction) => ({
                transactionId: transaction.id,
                date: transaction.startDate,
                type: transaction.type,
                amountCents: transaction.amountCents,
            }));
            return {status: 200, body: monthlySummary(2026, 12, occurrences)};
        },
        post: (_calculationId, _parsed, options) => {
            const payload = JSON.parse(options.body);
            const transaction = makeTransaction({
                id: 77,
                ...payload,
                created: '2026-12-28 12:00:00',
                updated: '2026-12-28 12:00:00',
            });
            transactions = [transaction];
            return {status: 201, body: transaction};
        },
    });
    const mounted = await loadView(handler);
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        assertEqual(pathCallCount(fetchMock, calculationPath(1)), 1);
        assertEqual(pathCallCount(fetchMock, `${calculationPath(1)}/summary`), 1);
        assertEqual(occurrenceValues(view).length, 0);

        const {form} = openAddModal(view);
        fillRequired(form, {
            amount: '12.50',
            startDate: '2026-12-05',
            endDate: '',
        });
        await submitForm(form);
        await settle(40);

        assertEqual(transactionModal(), null, 'successful create should close the modal');
        assertEqual(pathCallCount(fetchMock, calculationPath(1)), 2,
            'successful create should refresh the open calculation detail');
        assertEqual(pathCallCount(fetchMock, `${calculationPath(1)}/summary`), 2,
            'successful create should refresh the current summary');
        const monthCard = view.querySelector('.expense-calculator-period-card');
        assertTrue(monthCard !== null);
        assertDeepEqual(occurrenceValues(monthCard), [
            ['2026-12-05', 'Expense', '€12.50'],
        ]);
        assertEqual(totalValue(monthCard, 'income'), '€0.00');
        assertEqual(totalValue(monthCard, 'expense'), '€12.50');
        assertEqual(totalValue(monthCard, 'net'), '-€12.50');
        const postCall = methodCalls(fetchMock, 'POST')[0];
        assertEqual(requestPath(postCall), transactionsPath(1));
        assertEqual(postCall.options.signal, undefined);
    } finally {
        restore();
    }
}

export async function testCreateFailurePreservesDraftAndMapsStatusMessages() {
    const statuses = [400, 401, 404, 500];
    const attempts = [];
    const handler = baseHandler({
        post: (_calculationId, _parsed, options) => {
            attempts.push(JSON.parse(options.body));
            const status = statuses.shift() ?? 201;
            return {status, body: status === 201 ? makeTransaction({id: 9}) : null};
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const {form} = openAddModal(view);
        setSelect(form, 'type', 'income');
        fillRequired(form, {
            amount: '42.50',
            startDate: '2026-01-15',
            endDate: '2026-03-15',
        });
        setSelect(form, 'interval', 'monthly');
        field(form, 'frequency').value = '3';
        field(form, 'dayOfMonth').value = '15';

        const expectedMessages = [
            'Please check your input.',
            'Please log in to continue.',
            'This item no longer exists.',
            'Something went wrong on the server. Please try again later.',
        ];
        for (const expectedMessage of expectedMessages) {
            await submitForm(form);
            assertTrue(transactionModal() !== null, 'failure must keep the modal open');
            assertEqual(formMessage(form).textContent, expectedMessage);
            assertFalse(formMessage(form).hidden);
            assertEqual(field(form, 'type').value, 'income');
            assertEqual(field(form, 'amount').value, '42.50');
            assertEqual(field(form, 'interval').value, 'monthly');
            assertEqual(field(form, 'frequency').value, '3');
            assertEqual(field(form, 'dayOfMonth').value, '15');
            assertEqual(field(form, 'startDate').value, '2026-01-15');
            assertEqual(field(form, 'endDate').value, '2026-03-15');
            assertFalse(form.querySelector('.expense-calculator-transaction-save').disabled);
        }
        assertEqual(attempts.length, 4);

        await submitForm(form);
        await settle(40);
        assertEqual(attempts.length, 5);
        assertEqual(transactionModal(), null, 'a retry can succeed after failures');
    } finally {
        restore();
    }
}

export async function testEditPrefillsOccurrenceAndPatchesFullReplacement() {
    let transaction = makeTransaction({
        id: 41,
        calculationId: 1,
        type: 'income',
        amountCents: 123450,
        interval: 'monthly',
        frequency: 2,
        dayOfWeek: null,
        dayOfMonth: 20,
        month: null,
        startDate: '2026-01-20',
        endDate: '2026-12-20',
    });
    const patches = [];
    const handler = baseHandler({
        detail: () => ({status: 200, body: {calculation: HOUSEHOLD, transactions: [transaction]}}),
        summary: (_id, params) => {
            if (params.get('view') !== 'monthly') {
                return {status: 200, body: emptySummaryFor(params)};
            }
            return {
                status: 200,
                body: monthlySummary(2026, 12, [{
                    transactionId: transaction.id,
                    date: '2026-12-20',
                    type: transaction.type,
                    amountCents: transaction.amountCents,
                }]),
            };
        },
        patch: (calculationId, transactionId, _parsed, options) => {
            const payload = JSON.parse(options.body);
            patches.push({calculationId, transactionId, payload});
            transaction = makeTransaction({...transaction, ...payload, id: transactionId});
            return {status: 200, body: transaction};
        },
    });
    const mounted = await loadView(handler);
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const monthlyCard = view.querySelector('.expense-calculator-period-card');
        assertDeepEqual(occurrenceValues(monthlyCard), [
            ['2026-12-20', 'Income', '€1,234.50'],
        ]);
        const edit = monthlyCard.querySelector('.expense-calculator-occurrence-edit');
        assertTrue(edit !== null, 'monthly occurrences should expose an Edit action');
        assertEqual(edit.tagName, 'BUTTON');
        assertEqual(edit.getAttribute('type'), 'button');
        assertTrue(edit.getAttribute('aria-label').startsWith('Edit'));
        assertTrue(edit.getAttribute('aria-label').includes('2026-12-20'));
        assertTrue(edit.getAttribute('aria-label').includes('€1,234.50'));
        assertEqual(edit.closest('a'), null, 'occurrence actions must not be links');

        const hrefBefore = window.location.href;
        const {modal, form} = openEditModal(view);
        assertEqual(window.location.href, hrefBefore, 'opening edit must not navigate');
        const title = modal.querySelector('.expense-calculator-transaction-title');
        assertEqual(title.textContent, 'Edit transaction – Household');
        assertEqual(modal.getAttribute('aria-labelledby'), title.id);
        assertEqual(field(form, 'type').value, 'income');
        assertEqual(field(form, 'amount').value, '1234.50');
        assertEqual(field(form, 'interval').value, 'monthly');
        assertEqual(field(form, 'frequency').value, '2');
        assertTrue(fieldIsVisible(form, 'frequency'));
        assertEqual(form.querySelector('label[for="field-frequency"]').textContent, 'Every N months');
        assertTrue(fieldIsVisible(form, 'dayOfMonth'));
        assertEqual(field(form, 'dayOfMonth').value, '20');
        assertFalse(fieldIsVisible(form, 'dayOfWeek'));
        assertFalse(fieldIsVisible(form, 'month'));
        assertEqual(field(form, 'startDate').value, '2026-01-20');
        assertEqual(field(form, 'endDate').value, '2026-12-20');
        const deleteButton = form.querySelector('.expense-calculator-transaction-delete');
        assertTrue(deleteButton !== null, 'edit mode should show Delete transaction');
        assertEqual(deleteButton.textContent, 'Delete transaction');

        setSelect(form, 'type', 'expense');
        field(form, 'amount').value = '500';
        field(form, 'frequency').value = '3';
        field(form, 'dayOfMonth').value = '25';
        await submitForm(form);
        await settle(40);

        assertEqual(transactionModal(), null, 'successful PATCH should close the modal');
        assertEqual(patches.length, 1);
        assertEqual(patches[0].calculationId, 1);
        assertEqual(patches[0].transactionId, 41);
        assertDeepEqual(patches[0].payload, {
            type: 'expense',
            amountCents: 50000,
            interval: 'monthly',
            frequency: 3,
            dayOfWeek: null,
            dayOfMonth: 25,
            month: null,
            startDate: '2026-01-20',
            endDate: '2026-12-20',
        });
        const patchCall = methodCalls(fetchMock, 'PATCH')[0];
        assertEqual(requestPath(patchCall), transactionPath(1, 41));
        assertEqual(patchCall.options.signal, undefined);
        assertEqual(pathCallCount(fetchMock, calculationPath(1)), 2);
        assertEqual(pathCallCount(fetchMock, `${calculationPath(1)}/summary`), 2);
        const updatedCard = view.querySelector('.expense-calculator-period-card');
        assertDeepEqual(occurrenceValues(updatedCard), [
            ['2026-12-20', 'Expense', '€500.00'],
        ]);
        assertEqual(totalValue(updatedCard, 'income'), '€0.00');
        assertEqual(totalValue(updatedCard, 'expense'), '€500.00');
        assertEqual(totalValue(updatedCard, 'net'), '-€500.00');
    } finally {
        restore();
    }
}

export async function testOccurrenceEditActionsWorkInWeeklyAndAnnualViewsWithoutNavigation() {
    const transaction = makeTransaction({
        id: 50,
        calculationId: 1,
        type: 'expense',
        amountCents: 5000,
        interval: 'weekly',
        frequency: 1,
        dayOfWeek: 3,
        dayOfMonth: null,
        month: null,
        startDate: '2026-12-01',
        endDate: '2027-01-31',
    });
    const handler = baseHandler({
        detail: () => ({status: 200, body: {calculation: HOUSEHOLD, transactions: [transaction]}}),
        summary: (_id, params) => {
            const view = params.get('view');
            if (view === 'weekly') {
                return {
                    status: 200,
                    body: weeklySummary(2026, 53, [{
                        transactionId: 50,
                        date: '2026-12-30',
                        type: 'expense',
                        amountCents: 5000,
                    }]),
                };
            }
            if (view === 'annual') {
                return {
                    status: 200,
                    body: annualSummary(2026, {
                        1: [{
                            transactionId: 50,
                            date: isoWeekBounds(2026, 1).startDate,
                            type: 'expense',
                            amountCents: 5000,
                        }],
                    }, {incomeCents: 0, expenseCents: 5000, netCents: -5000}),
                };
            }
            return {status: 200, body: emptySummaryFor(params)};
        },
    });
    const mounted = await loadView(handler);
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const callsBefore = fetchMock.calls.length;
        const hrefBefore = window.location.href;

        view.querySelector('.expense-calculator-view-button[data-view="weekly"]').click();
        await settle(30);
        const weeklyCard = view.querySelector('.expense-calculator-period-card--weekly');
        assertTrue(weeklyCard !== null);
        const weeklyEdit = weeklyCard.querySelector('.expense-calculator-occurrence-edit');
        assertTrue(weeklyEdit !== null, 'weekly cards should expose an Edit action');
        assertEqual(weeklyEdit.tagName, 'BUTTON');
        assertEqual(weeklyEdit.getAttribute('type'), 'button');
        const weeklyModal = openEditModal(view, '.expense-calculator-period-card--weekly .expense-calculator-occurrence-edit').form;
        assertEqual(field(weeklyModal, 'interval').value, 'weekly');
        assertTrue(fieldIsVisible(weeklyModal, 'dayOfWeek'));
        assertEqual(field(weeklyModal, 'dayOfWeek').value, '3');
        assertFalse(fieldIsVisible(weeklyModal, 'dayOfMonth'));
        assertEqual(weeklyModal.querySelector('label[for="field-frequency"]').textContent, 'Every N weeks');
        weeklyModal.querySelector('.expense-calculator-transaction-cancel').click();
        assertEqual(transactionModal(), null);

        view.querySelector('.expense-calculator-view-button[data-view="annual"]').click();
        await settle(30);
        const annualEdit = view.querySelector('.expense-calculator-week-cell .expense-calculator-occurrence-edit');
        assertTrue(annualEdit !== null, 'annual grid cells should expose an Edit action');
        const annualModal = openEditModal(
            view,
            '.expense-calculator-week-cell .expense-calculator-occurrence-edit',
        ).form;
        assertEqual(field(annualModal, 'interval').value, 'weekly');
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        assertEqual(transactionModal(), null);
        assertEqual(window.location.href, hrefBefore, 'occurrence actions must not navigate');
        assertEqual(methodCalls(fetchMock, 'POST').length, 0);
        assertEqual(methodCalls(fetchMock, 'PATCH').length, 0);
        assertEqual(methodCalls(fetchMock, 'DELETE').length, 0);
        assertTrue(fetchMock.calls.slice(callsBefore).every((call) => (
            (call.options.method ?? 'GET') === 'GET'
        )), 'editing and cancelling must only issue summary reads');
    } finally {
        restore();
    }
}

export async function testDeleteCancelSendsNothingAndConfirmRefreshesViews() {
    let transaction = makeTransaction({
        id: 41,
        calculationId: 1,
        type: 'expense',
        amountCents: 123456,
        interval: 'monthly',
        frequency: 1,
        dayOfMonth: 20,
        startDate: '2026-01-20',
        endDate: '2026-12-20',
    });
    const deletes = [];
    const handler = baseHandler({
        detail: () => ({
            status: 200,
            body: {calculation: HOUSEHOLD, transactions: transaction === null ? [] : [transaction]},
        }),
        summary: (_id, params) => {
            if (params.get('view') !== 'monthly') {
                return {status: 200, body: emptySummaryFor(params)};
            }
            const occurrences = transaction === null ? [] : [{
                transactionId: transaction.id,
                date: '2026-12-20',
                type: transaction.type,
                amountCents: transaction.amountCents,
            }];
            return {status: 200, body: monthlySummary(2026, 12, occurrences)};
        },
        delete: (calculationId, transactionId, _parsed, options) => {
            deletes.push({calculationId, transactionId, options});
            transaction = null;
            return {status: 204, body: null};
        },
    });
    const mounted = await loadView(handler);
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const {form} = openEditModal(view);
        form.querySelector('.expense-calculator-transaction-delete').click();
        let confirm = confirmDialog();
        assertEqual(confirm.dialog.querySelector('.modal-message').textContent, 'Delete this transaction?');
        confirm.cancelButton.click();
        await settle();
        assertEqual(document.querySelector('.confirm-dialog'), null);
        assertEqual(deletes.length, 0, 'cancel must not send DELETE');
        assertTrue(transactionModal() !== null, 'cancel must keep the edit modal open');
        assertEqual(field(form, 'amount').value, '1234.56');

        form.querySelector('.expense-calculator-transaction-delete').click();
        confirm = confirmDialog();
        confirm.confirmButton.click();
        await settle(40);
        assertEqual(deletes.length, 1);
        assertEqual(deletes[0].calculationId, 1);
        assertEqual(deletes[0].transactionId, 41);
        assertEqual(deletes[0].options.signal, undefined);
        const deleteCall = methodCalls(fetchMock, 'DELETE')[0];
        assertEqual(requestPath(deleteCall), transactionPath(1, 41));
        assertEqual(transactionModal(), null, 'successful delete should close the modal');
        assertEqual(pathCallCount(fetchMock, calculationPath(1)), 2);
        assertEqual(pathCallCount(fetchMock, `${calculationPath(1)}/summary`), 2);
        const card = view.querySelector('.expense-calculator-period-card');
        assertEqual(occurrenceValues(card).length, 0);
        assertTrue(card.querySelector('.expense-calculator-period-empty')?.textContent.includes('No occurrences'));
        assertEqual(totalValue(card, 'income'), '€0.00');
        assertEqual(totalValue(card, 'expense'), '€0.00');
        assertEqual(totalValue(card, 'net'), '€0.00');
    } finally {
        restore();
    }
}

export async function testDeleteFailureKeepsModalUsableAndShowsMessage() {
    let transaction = makeTransaction({
        id: 41,
        calculationId: 1,
        type: 'expense',
        amountCents: 123456,
        interval: 'monthly',
        frequency: 1,
        dayOfMonth: 20,
        startDate: '2026-01-20',
        endDate: '2026-12-20',
    });
    const patches = [];
    const handler = baseHandler({
        detail: () => ({status: 200, body: {calculation: HOUSEHOLD, transactions: [transaction]}}),
        summary: (_id, params) => {
            if (params.get('view') !== 'monthly') {
                return {status: 200, body: emptySummaryFor(params)};
            }
            return {
                status: 200,
                body: monthlySummary(2026, 12, [{
                    transactionId: transaction.id,
                    date: '2026-12-20',
                    type: transaction.type,
                    amountCents: transaction.amountCents,
                }]),
            };
        },
        delete: () => ({status: 404, body: null}),
        patch: (_calculationId, transactionId, _parsed, options) => {
            const payload = JSON.parse(options.body);
            patches.push(payload);
            transaction = makeTransaction({...transaction, ...payload, id: transactionId});
            return {status: 200, body: transaction};
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const {form} = openEditModal(view);
        const deleteButton = form.querySelector('.expense-calculator-transaction-delete');
        const saveButton = form.querySelector('.expense-calculator-transaction-save');
        deleteButton.click();
        confirmDialog().confirmButton.click();
        await settle(40);
        assertTrue(transactionModal() !== null, 'delete failure must keep the edit modal open');
        assertEqual(formMessage(form).textContent, 'This item no longer exists.');
        assertFalse(formMessage(form).hidden);
        assertFalse(deleteButton.disabled);
        assertFalse(saveButton.disabled);
        assertEqual(field(form, 'amount').value, '1234.56');

        field(form, 'amount').value = '77.00';
        await submitForm(form);
        await settle(40);
        assertEqual(patches.length, 1);
        assertEqual(patches[0].amountCents, 7700);
        assertEqual(transactionModal(), null, 'the modal should remain usable after a failed delete');
    } finally {
        restore();
    }
}

export async function testDoubleSubmitGuardDisablesAndSendsOneRequest() {
    const pending = deferred();
    const handler = baseHandler({
        post: () => pending.promise,
    });
    const mounted = await loadView(handler);
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        const {form} = openAddModal(view);
        fillRequired(form);
        const saveButton = form.querySelector('.expense-calculator-transaction-save');
        assertFalse(saveButton.disabled);

        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle(2);
        assertTrue(saveButton.disabled, 'submit should be disabled during the request');
        assertEqual(methodCalls(fetchMock, 'POST').length, 1);

        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        saveButton.click();
        await settle(2);
        assertEqual(methodCalls(fetchMock, 'POST').length, 1, 'a second submit must not send another request');

        pending.resolve({status: 201, body: makeTransaction({id: 1})});
        await settle(40);
        assertEqual(transactionModal(), null);
        assertEqual(pathCallCount(fetchMock, calculationPath(1)), 2);
        assertEqual(pathCallCount(fetchMock, `${calculationPath(1)}/summary`), 2);
    } finally {
        restore();
    }
}

export async function testModalClosesOnViewCleanupViaOnCleanup() {
    const cleanups = [];
    const mounted = await loadView(baseHandler(), {cleanups});
    const {view, fetchMock, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        openAddModal(view);
        assertTrue(transactionModal() !== null);
        assertTrue(cleanups.length > 0, 'the view should register cleanup');
        const callsBefore = fetchMock.calls.length;
        for (const cleanup of cleanups.reverse()) {
            cleanup();
        }
        assertEqual(transactionModal(), null, 'view cleanup should close the page-scoped modal');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertEqual(fetchMock.calls.length, callsBefore, 'cleanup must not send a request');
    } finally {
        restore();
    }
}

export async function testHostileCalculationTitleRendersAsTextInModal() {
    delete window.__hostileTransaction;
    const hostile = '<img src=x onerror="window.__hostileTransaction = 1"><script>window.__hostileTransaction = 1</script>Plan';
    const calculation = {id: 1, title: hostile, currency: 'EUR', created: ''};
    const transaction = makeTransaction({id: 41, amountCents: 100});
    const handler = baseHandler({
        calculations: [calculation],
        detail: () => ({status: 200, body: {calculation, transactions: [transaction]}}),
        summary: (_id, params) => {
            if (params.get('view') !== 'monthly') {
                return {status: 200, body: emptySummaryFor(params)};
            }
            return {
                status: 200,
                body: monthlySummary(2026, 12, [{
                    transactionId: 41,
                    date: '2026-12-01',
                    type: 'expense',
                    amountCents: 100,
                }]),
            };
        },
    });
    const mounted = await loadView(handler);
    const {view, restore} = mounted;
    try {
        await openFirstCalculation(mounted);
        let opened = openAddModal(view);
        const addTitle = opened.modal.querySelector('.expense-calculator-transaction-title');
        assertEqual(addTitle.textContent, `Add transaction – ${hostile}`);
        assertNoMarkup(opened.modal);
        assertInertAttributes(opened.modal);
        assertEqual(window.__hostileTransaction, undefined);
        opened.form.querySelector('.expense-calculator-transaction-cancel').click();

        opened = openEditModal(view);
        const editTitle = opened.modal.querySelector('.expense-calculator-transaction-title');
        assertEqual(editTitle.textContent, `Edit transaction – ${hostile}`);
        assertNoMarkup(opened.modal);
        assertInertAttributes(opened.modal);
        assertEqual(window.__hostileTransaction, undefined);
    } finally {
        delete window.__hostileTransaction;
        restore();
    }
}
