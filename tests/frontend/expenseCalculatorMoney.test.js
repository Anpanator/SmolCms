import {assertEqual, assertThrows, assertTrue} from './assert.js';
import {formatEuroCents} from '../../public/js/expenseCalculator/money.js';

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
