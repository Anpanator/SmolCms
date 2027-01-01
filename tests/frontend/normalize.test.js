import {assertDeepEqual, assertEqual} from './assert.js';
import {
    asArray,
    asObject,
    asString,
    asText,
    normalizeState,
} from '../../public/js/normalize.js';

export function testShapeHelpersNormalizeOnlyCanonicalValues() {
    assertDeepEqual(asArray([1, 2]), [1, 2]);
    assertDeepEqual(asArray({0: 1}), []);
    assertDeepEqual(asArray(null), []);
    assertDeepEqual(asObject({id: 1}), {id: 1});
    assertDeepEqual(asObject([1]), {});
    assertDeepEqual(asObject(null), {});
    assertDeepEqual(asObject('text'), {});
    assertEqual(asText('value'), 'value');
    assertEqual(asText(5, 'fallback'), 'fallback');
    assertEqual(asText(null, ''), '');
    assertEqual(asString(null), '');
    assertEqual(asString(undefined), '');
    assertEqual(asString(5), '5');
    assertEqual(asString(0), '0');
    assertEqual(asString(false), 'false');
    assertEqual(asString('value'), 'value');
}

export function testNormalizeStateDefaultsNameKindAndPosition() {
    assertDeepEqual(normalizeState({
        id: 7,
        name: 'WIP',
        kind: 'WIP',
        position: 2,
    }, 5), {
        id: 7,
        name: 'WIP',
        kind: 'wip',
        position: 2,
    });

    assertDeepEqual(normalizeState({name: 'TODO'}, 3), {
        id: undefined,
        name: 'TODO',
        kind: '',
        position: 3,
    });
    assertDeepEqual(normalizeState(null, 4), {
        id: undefined,
        name: '',
        kind: '',
        position: 4,
    });
    assertDeepEqual(normalizeState([1, 2], 0), {
        id: undefined,
        name: '',
        kind: '',
        position: 0,
    });
}
