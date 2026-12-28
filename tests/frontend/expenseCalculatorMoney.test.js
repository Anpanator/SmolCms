import {assertEqual, assertThrows, assertTrue} from './assert.js';
import {
    formatEuroCents,
    formatEuroCentsForInput,
    parseEuroToCents,
} from '../../public/js/expenseCalculator/money.js';
import {LIMITS} from '../../public/js/validation.js';

export function testFormatEuroCentsFormatsPositiveAmountsDeterministically() {
    assertEqual(formatEuroCents(0), '€0.00');
    assertEqual(formatEuroCents(1), '€0.01');
    assertEqual(formatEuroCents(12), '€0.12');
    assertEqual(formatEuroCents(99), '€0.99');
    assertEqual(formatEuroCents(100), '€1.00');
    assertEqual(formatEuroCents(1234), '€12.34');
    assertEqual(formatEuroCents(123456), '€1,234.56');
    assertEqual(formatEuroCents(100000000), '€1,000,000.00');
    assertEqual(formatEuroCents(999999999), '€9,999,999.99');
    assertEqual(formatEuroCents(123456), formatEuroCents(123456), 'formatting must be repeatable');
}

export function testFormatEuroCentsFormatsNegativeAmountsWithTheSignBeforeTheCurrency() {
    assertEqual(formatEuroCents(-1), '-€0.01');
    assertEqual(formatEuroCents(-12), '-€0.12');
    assertEqual(formatEuroCents(-100), '-€1.00');
    assertEqual(formatEuroCents(-1234), '-€12.34');
    assertEqual(formatEuroCents(-123456), '-€1,234.56');
    assertEqual(formatEuroCents(-999999999), '-€9,999,999.99');
    assertEqual(formatEuroCents(-0), '€0.00', 'negative zero must not render a minus sign');
}

export function testFormatEuroCentsRejectsNonIntegerInput() {
    for (const invalid of [1.5, -0.5, Number.NaN, Number.POSITIVE_INFINITY, Number.MAX_SAFE_INTEGER + 1]) {
        const error = assertThrows(() => formatEuroCents(invalid), `expected ${String(invalid)} to be rejected`);
        assertTrue(error instanceof TypeError, 'invalid cents should throw a TypeError');
    }
    for (const invalid of ['100', null, undefined, {value: 100}]) {
        const error = assertThrows(() => formatEuroCents(invalid), `expected ${String(invalid)} to be rejected`);
        assertTrue(error instanceof TypeError, 'invalid cents should throw a TypeError');
    }
}

export function testParseEuroToCentsAcceptsDecimalInputsAndEnforcesBounds() {
    assertEqual(parseEuroToCents('12'), 1200);
    assertEqual(parseEuroToCents('12.5'), 1250);
    assertEqual(parseEuroToCents('12.50'), 1250);
    assertEqual(parseEuroToCents('0.01'), 1);
    assertEqual(parseEuroToCents(' 7.25 '), 725);
    assertEqual(parseEuroToCents('0001.05'), 105);
    assertEqual(parseEuroToCents('9999999.99'), LIMITS.expenseAmountMaxCents);
    for (const invalid of [
        '',
        '   ',
        '0',
        '0.00',
        '-1',
        '12.345',
        '12.',
        '.5',
        '12,50',
        '12.5.0',
        '1e3',
        'abc',
        '10000000',
    ]) {
        assertEqual(parseEuroToCents(invalid), null, `${JSON.stringify(invalid)} should be rejected`);
    }
    for (const invalid of [12, 12.5, null, undefined, {}, []]) {
        assertEqual(parseEuroToCents(invalid), null, `${String(invalid)} should be rejected`);
    }
}

export function testFormatEuroCentsForInputProducesDecimalInputValues() {
    assertEqual(formatEuroCentsForInput(0), '0.00');
    assertEqual(formatEuroCentsForInput(5), '0.05');
    assertEqual(formatEuroCentsForInput(1200), '12.00');
    assertEqual(formatEuroCentsForInput(1234), '12.34');
    assertEqual(formatEuroCentsForInput(123450), '1234.50');
    assertEqual(formatEuroCentsForInput(LIMITS.expenseAmountMaxCents), '9999999.99');
    assertEqual(formatEuroCentsForInput(-1234), '-12.34');
    for (const invalid of [1.5, Number.NaN, Number.POSITIVE_INFINITY, '100', null]) {
        const error = assertThrows(
            () => formatEuroCentsForInput(invalid),
            `expected ${String(invalid)} to be rejected`,
        );
        assertTrue(error instanceof TypeError, 'invalid cents should throw a TypeError');
    }
}
