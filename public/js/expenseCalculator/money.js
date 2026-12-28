/**
 * Deterministic EUR parsing and formatting for integer cent amounts.
 * Importing this module has no side effects.
 */
import {VALIDATION_CONTRACT} from '../validationContract.js';

const EURO_INPUT_PATTERN = /^\d+(?:\.\d{1,2})?$/;
const MAX_AMOUNT_CENTS = VALIDATION_CONTRACT.limits.expenseAmountMaxCents;

/**
 * Formats an integer number of cents as a euro amount, for example
 * `123456` as `€1,234.56` and `-1234` as `-€12.34`.
 *
 * @param {number} cents
 * @returns {string}
 */
export function formatEuroCents(cents) {
    requireSafeInteger(cents);
    const sign = cents < 0 ? '-' : '';
    const absolute = Math.abs(cents);
    const euros = Math.floor(absolute / 100);
    const fraction = String(absolute % 100).padStart(2, '0');
    const groupedEuros = String(euros).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return `${sign}€${groupedEuros}.${fraction}`;
}

/**
 * Formats integer cents for a decimal EUR input without separators or symbol,
 * for example `1205` as `12.05`.
 *
 * @param {number} cents
 * @returns {string}
 */
export function formatEuroCentsForInput(cents) {
    requireSafeInteger(cents);
    const sign = cents < 0 ? '-' : '';
    const absolute = Math.abs(cents);
    const euros = Math.floor(absolute / 100);
    const fraction = String(absolute % 100).padStart(2, '0');
    return `${sign}${euros}.${fraction}`;
}

/**
 * Parses a decimal EUR input such as `12`, `12.5`, or `12.50` into positive
 * integer cents within the generated expense calculator limit.
 *
 * @param {string} value
 * @returns {number|null}
 */
export function parseEuroToCents(value) {
    if (typeof value !== 'string') {
        return null;
    }
    const text = value.trim();
    if (!EURO_INPUT_PATTERN.test(text)) {
        return null;
    }
    const [euroPart, fractionPart = ''] = text.split('.');
    const euros = Number(euroPart);
    if (!Number.isSafeInteger(euros)) {
        return null;
    }
    const cents = euros * 100 + Number(fractionPart.padEnd(2, '0'));
    if (!Number.isSafeInteger(cents) || cents < 1 || cents > MAX_AMOUNT_CENTS) {
        return null;
    }
    return cents;
}

function requireSafeInteger(cents) {
    if (!Number.isSafeInteger(cents)) {
        throw new TypeError('Amount must be a safe integer number of cents.');
    }
}
