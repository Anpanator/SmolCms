/**
 * Deterministic EUR formatting for integer cent amounts.
 * Importing this module has no side effects.
 */

/**
 * Formats an integer number of cents as a euro amount, for example
 * `123456` as `€1,234.56` and `-1234` as `-€12.34`.
 *
 * @param {number} cents
 * @returns {string}
 */
export function formatEuroCents(cents) {
    if (!Number.isSafeInteger(cents)) {
        throw new TypeError('Amount must be a safe integer number of cents.');
    }
    const sign = cents < 0 ? '-' : '';
    const absolute = Math.abs(cents);
    const euros = Math.floor(absolute / 100);
    const fraction = String(absolute % 100).padStart(2, '0');
    const groupedEuros = String(euros).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return `${sign}€${groupedEuros}.${fraction}`;
}
