import {assertEqual} from './assert.js';
import {
    parsePositiveId,
    parsePositiveIdNumber,
    parsePositiveIdString,
    parsePositiveInteger,
} from '../../public/js/ids.js';

export function testParsePositiveIdAcceptsNumbersAndTrimmedDigitStrings() {
    const valid = new Map([
        [1, 1],
        [42, 42],
        [Number.MAX_SAFE_INTEGER, Number.MAX_SAFE_INTEGER],
        ['1', 1],
        [' 0001 ', 1],
        ['07', 7],
        ['0009007199254740991', Number.MAX_SAFE_INTEGER],
        ['9007199254740991', Number.MAX_SAFE_INTEGER],
    ]);
    for (const [raw, expected] of valid) {
        assertEqual(parsePositiveId(raw), expected, String(raw));
    }

    for (const raw of [
        '', ' ', '0', '00', '000', '-1', '+1', '1.0', '.5', '1e3', '1E3',
        'abc', 'SMC-1', 'Project name', '12x', '9007199254740992',
        '999999999999999999999999', 0, -1, 1.5, Number.NaN, Number.POSITIVE_INFINITY,
        null, undefined, true, false, {}, [],
    ]) {
        assertEqual(parsePositiveId(raw), null, String(raw));
    }
}

export function testParsePositiveIdNumberRejectsStringsAndNonIntegers() {
    assertEqual(parsePositiveIdNumber(1), 1);
    assertEqual(parsePositiveIdNumber(Number.MAX_SAFE_INTEGER), Number.MAX_SAFE_INTEGER);

    for (const value of [
        0, -1, 1.5, Number.NaN, Number.POSITIVE_INFINITY, Number.MAX_SAFE_INTEGER + 1,
        '1', ' 1 ', '01', null, undefined, true, {}, [],
    ]) {
        assertEqual(parsePositiveIdNumber(value), null, String(value));
    }
}

export function testParsePositiveIdStringRequiresCanonicalDecimalDigits() {
    assertEqual(parsePositiveIdString('1'), 1);
    assertEqual(parsePositiveIdString('42'), 42);
    assertEqual(parsePositiveIdString(String(Number.MAX_SAFE_INTEGER)), Number.MAX_SAFE_INTEGER);

    for (const value of [
        '', '0', '00', '01', '007', ' 1', '1 ', '-1', '+1', '1.0', '.5', '1e3', 'abc',
        '9007199254740992', '999999999999999999999999', 1, 42, null, undefined, {}, [],
    ]) {
        assertEqual(parsePositiveIdString(value), null, String(value));
    }
}

export function testParsePositiveIntegerUsesSafeFallbacks() {
    assertEqual(parsePositiveInteger('3', 1), 3);
    assertEqual(parsePositiveInteger(4, 1), 4);
    assertEqual(parsePositiveInteger('0', 1), 1);
    assertEqual(parsePositiveInteger('00', 1), 1);
    assertEqual(parsePositiveInteger('9007199254740992', 1), 1);
    assertEqual(parsePositiveInteger('-1', 1), 1);
    assertEqual(parsePositiveInteger('1.5', 1), 1);
    assertEqual(parsePositiveInteger('1e3', 1), 1);
    assertEqual(parsePositiveInteger(' 1', 7), 7);
    assertEqual(parsePositiveInteger('', 1), 1);
    assertEqual(parsePositiveInteger(null, 1), 1);
    assertEqual(parsePositiveInteger(true, 5), 5);
}

export function testParsePositiveIntegerAcceptsLeadingZerosLikeTheBackend() {
    assertEqual(parsePositiveInteger('01', 1), 1);
    assertEqual(parsePositiveInteger('007', 1), 7);
}
