import {assertDeepEqual, assertTrue} from './assert.js';
import {sortedUniqueTags, uniqueTagNames} from '../../public/js/tagNames.js';

async function readSource(relativeUrl) {
    const response = await fetch(new URL(relativeUrl, import.meta.url));
    if (!response.ok) {
        throw new Error(`Could not read ${relativeUrl}: ${response.status}`);
    }
    return response.text();
}

export async function testQuickTagsAndTagListShareTheUniqueTagNamesHelper() {
    for (const sourcePath of ['../../public/js/quickTags.js', '../../public/js/tagList.js']) {
        const source = await readSource(sourcePath);
        assertTrue(source.includes("from './tagNames.js'"), `${sourcePath} should import the shared tag helper`);
        assertTrue(!source.includes('function uniqueTagNames('), `${sourcePath} must not duplicate uniqueTagNames()`);
    }
}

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
