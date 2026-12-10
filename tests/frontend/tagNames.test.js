import {assertDeepEqual} from './assert.js';
import {sortedUniqueTags, uniqueTagNames} from '../../public/js/tagNames.js';

export function testUniqueTagNamesKeepsOrderAndDropsEmptyOrInvalidValues() {
    assertDeepEqual(
        uniqueTagNames(['nature', '', '   ', null, 42, 'sky', 'nature', 'sky']),
        ['nature', 'sky'],
    );
    assertDeepEqual(uniqueTagNames([]), []);
    assertDeepEqual(uniqueTagNames('nature'), []);
    assertDeepEqual(uniqueTagNames(null), []);
}

export function testSortedUniqueTagsSortsAndDeduplicates() {
    assertDeepEqual(sortedUniqueTags(['zebra', 'ant', 'zebra', '', 'bee']), ['ant', 'bee', 'zebra']);
    assertDeepEqual(sortedUniqueTags(null), []);
}

export function testUniqueTagNamesDoesNotTrimRetainedNames() {
    assertDeepEqual(uniqueTagNames([' nature ', 'nature']), [' nature ', 'nature']);
}
