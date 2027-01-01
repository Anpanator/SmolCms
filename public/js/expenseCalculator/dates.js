/**
 * Local calendar helpers shared by the expense calculator workspace and
 * transaction modal. Importing this module has no side effects.
 */

/**
 * Days in one calendar month.
 *
 * @param {number} year
 * @param {number} month 1-12
 * @returns {number}
 */
export function daysInMonth(year, month) {
    if (month === 2) {
        const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
        return leap ? 29 : 28;
    }
    return [4, 6, 9, 11].includes(month) ? 30 : 31;
}

/**
 * Create a local noon date without the two-digit-year mapping of `new Date`.
 *
 * @param {number} year
 * @param {number} monthIndex 0-11
 * @param {number} day
 * @returns {Date}
 */
export function createLocalDate(year, monthIndex, day) {
    const date = new Date(2000, 0, 1, 12, 0, 0, 0);
    date.setFullYear(year, monthIndex, day);
    return date;
}

/**
 * Normalize a clock value into the local noon of its calendar day.
 *
 * @param {(() => Date)|Date} now
 * @returns {Date}
 */
export function localDateFromNow(now) {
    const value = typeof now === 'function' ? now() : now;
    const date = value instanceof Date && !Number.isNaN(value.getTime()) ? value : new Date();
    return new Date(date.getFullYear(), date.getMonth(), date.getDate(), 12, 0, 0, 0);
}

/**
 * Calendar week in the ISO 8601 week-numbering year.
 *
 * @param {Date} date
 * @returns {{year: number, week: number}}
 */
export function isoWeekOf(date) {
    const utc = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()));
    const day = utc.getUTCDay() || 7;
    utc.setUTCDate(utc.getUTCDate() + 4 - day);
    const isoYear = utc.getUTCFullYear();
    const yearStart = new Date(Date.UTC(isoYear, 0, 1));
    const week = Math.ceil((((utc.getTime() - yearStart.getTime()) / 86400000) + 1) / 7);
    return {year: isoYear, week};
}

/**
 * Move a normalized local date by one annual, monthly, or weekly step.
 *
 * @param {Date} date
 * @param {'annual'|'monthly'|'weekly'} view
 * @param {number} step
 * @returns {Date}
 */
export function shiftCursor(date, view, step) {
    if (view === 'annual') {
        return createLocalDate(date.getFullYear() + step, date.getMonth(), date.getDate());
    }
    if (view === 'monthly') {
        const targetMonthIndex = date.getMonth() + step;
        const targetYear = date.getFullYear() + Math.floor(targetMonthIndex / 12);
        const normalizedMonth = ((targetMonthIndex % 12) + 12) % 12;
        const day = Math.min(date.getDate(), daysInMonth(targetYear, normalizedMonth + 1));
        return createLocalDate(targetYear, normalizedMonth, day);
    }
    const next = createLocalDate(date.getFullYear(), date.getMonth(), date.getDate());
    next.setDate(next.getDate() + step * 7);
    return createLocalDate(next.getFullYear(), next.getMonth(), next.getDate());
}
