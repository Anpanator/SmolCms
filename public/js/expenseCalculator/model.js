/**
 * Expense calculator response normalization helpers. Importing this module
 * has no side effects.
 */

/**
 * Parse a positive safe-integer identifier from a number or decimal string.
 *
 * @param {*} value
 * @returns {number|null}
 */
export function positiveId(value) {
    if (typeof value === 'number') {
        return Number.isSafeInteger(value) && value > 0 ? value : null;
    }
    if (typeof value !== 'string') {
        return null;
    }
    const trimmed = value.trim();
    if (!/^[0-9]+$/.test(trimmed)) {
        return null;
    }
    const parsed = Number(trimmed);
    return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
}

/**
 * Normalize a calculation record.
 *
 * @param {*} value
 * @returns {{id: number, title: string, currency: string, created: string}|null}
 */
export function normalizeCalculation(value) {
    if (value === null || typeof value !== 'object') {
        return null;
    }
    const id = positiveId(value.id);
    if (id === null) {
        return null;
    }
    return {
        id,
        title: typeof value.title === 'string' ? value.title : '',
        currency: typeof value.currency === 'string' ? value.currency : 'EUR',
        created: typeof value.created === 'string' ? value.created : '',
    };
}

/**
 * Normalize a calculation detail payload with its transaction list.
 *
 * @param {*} data
 * @returns {{calculation: {id: number, title: string, currency: string, created: string}, transactions: object[]}|null}
 */
export function normalizeDetail(data) {
    const calculation = normalizeCalculation(data?.calculation);
    if (calculation === null) {
        return null;
    }
    return {
        calculation,
        transactions: Array.isArray(data?.transactions)
            ? data.transactions.map(normalizeTransaction).filter((transaction) => transaction !== null)
            : [],
    };
}

function normalizeTransaction(value) {
    if (value === null || typeof value !== 'object') {
        return null;
    }
    const id = positiveId(value.id);
    if (id === null) {
        return null;
    }
    return {
        id,
        calculationId: positiveId(value.calculationId),
        type: value.type === 'income' ? 'income' : 'expense',
        amountCents: safeCents(value.amountCents),
        interval: ['once', 'weekly', 'monthly', 'annually'].includes(value.interval)
            ? value.interval
            : 'once',
        frequency: positiveIntegerOr(value.frequency, 1),
        dayOfWeek: optionalPositiveInteger(value.dayOfWeek, 7),
        dayOfMonth: optionalPositiveInteger(value.dayOfMonth, 31),
        month: optionalPositiveInteger(value.month, 12),
        startDate: typeof value.startDate === 'string' ? value.startDate : '',
        endDate: typeof value.endDate === 'string' ? value.endDate : '',
    };
}

function positiveIntegerOr(value, fallback) {
    return Number.isSafeInteger(value) && value >= 1 ? value : fallback;
}

function optionalPositiveInteger(value, maximum) {
    return Number.isSafeInteger(value) && value >= 1 && value <= maximum ? value : null;
}

/**
 * Normalize a summary payload into periods, occurrences, and totals.
 *
 * @param {*} data
 * @returns {{view: string, periods: object[], total: {incomeCents: number, expenseCents: number, netCents: number}}|null}
 */
export function normalizeSummary(data) {
    if (data === null || typeof data !== 'object' || !Array.isArray(data.periods)) {
        return null;
    }
    return {
        view: typeof data.view === 'string' ? data.view : '',
        periods: data.periods.map((period) => ({
            isoYear: Number.isSafeInteger(period?.isoYear) ? period.isoYear : null,
            weekNumber: Number.isSafeInteger(period?.weekNumber) ? period.weekNumber : null,
            year: Number.isSafeInteger(period?.year) ? period.year : null,
            month: Number.isSafeInteger(period?.month) ? period.month : null,
            startDate: typeof period?.startDate === 'string' ? period.startDate : '',
            endDate: typeof period?.endDate === 'string' ? period.endDate : '',
            occurrences: Array.isArray(period?.occurrences)
                ? period.occurrences.map(normalizeOccurrence)
                : [],
            totals: normalizeTotals(period?.totals),
        })),
        total: normalizeTotals(data.total),
    };
}

function normalizeOccurrence(value) {
    return {
        transactionId: positiveId(value?.transactionId),
        date: typeof value?.date === 'string' ? value.date : '',
        type: value?.type === 'income' ? 'income' : 'expense',
        amountCents: safeCents(value?.amountCents),
    };
}

function normalizeTotals(value) {
    return {
        incomeCents: safeCents(value?.incomeCents),
        expenseCents: safeCents(value?.expenseCents),
        netCents: safeCents(value?.netCents),
    };
}

function safeCents(value) {
    return Number.isSafeInteger(value) ? value : 0;
}
