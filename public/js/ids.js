/**
 * Shared positive safe-integer parsing helpers for URLs, form values, and
 * response payloads. Importing this module has no side effects.
 */

function safePositiveInteger(value) {
    return Number.isSafeInteger(value) && value > 0 ? value : null;
}

function parseDecimalDigits(value) {
    return /^[0-9]+$/.test(value) ? safePositiveInteger(Number(value)) : null;
}

/**
 * Parse a positive safe-integer ID from a number or a decimal string. Strings
 * are trimmed and may have leading zeros; other types are rejected.
 *
 * @param {*} value
 * @returns {number|null}
 */
export function parsePositiveId(value) {
    if (typeof value === 'number') {
        return safePositiveInteger(value);
    }
    if (typeof value !== 'string') {
        return null;
    }
    return parseDecimalDigits(value.trim());
}

/**
 * Parse a positive safe-integer ID from a JSON response value. Only numbers
 * are accepted; digit strings and other coercible values are rejected.
 *
 * @param {*} value
 * @returns {number|null}
 */
export function parsePositiveIdNumber(value) {
    return typeof value === 'number' ? safePositiveInteger(value) : null;
}

/**
 * Parse a canonical positive safe-integer ID string from a URL parameter.
 * Leading zeros, whitespace, and non-decimal formats are rejected.
 *
 * @param {*} value
 * @returns {number|null}
 */
export function parsePositiveIdString(value) {
    if (typeof value !== 'string' || !/^[1-9][0-9]*$/.test(value)) {
        return null;
    }
    return safePositiveInteger(Number(value));
}

/**
 * Parse a positive safe integer or return the supplied fallback. Digit-only
 * strings are accepted without trimming, and leading zeros are allowed to
 * match the backend's page validation.
 *
 * @param {*} value
 * @param {*} fallback
 * @returns {*}
 */
export function parsePositiveInteger(value, fallback) {
    if (typeof value === 'number') {
        return safePositiveInteger(value) ?? fallback;
    }
    if (typeof value !== 'string') {
        return fallback;
    }
    return parseDecimalDigits(value) ?? fallback;
}
