import {assertDeepEqual, assertEqual, assertTrue, settle} from './assert.js';
import {assertInertAttributes, assertNoMarkup, deferred, mockFetch, useFetch} from './mocks.js';
import {createSearchView, normalizeTags} from '../../public/js/search.js';

function dispatchInput(input) {
    input.dispatchEvent(new Event('input', { bubbles: true }));
}

function dispatchKey(input, key) {
    input.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
}

function wait(milliseconds) {
    return new Promise((resolve) => setTimeout(resolve, milliseconds));
}

function mountSearch(fixture, handler, onSearch = () => {}) {
    const fetchMock = mockFetch(handler);
    const restore = useFetch(fetchMock);
    const search = createSearchView({ onSearch });
    fixture.append(search.element);
    search.input.focus();
    return { ...search, fetchMock, restore };
}

export async function testSuggestionsUseCurrentCommaSegmentAndWaitForTwoCharacters(fixture) {
    const { input, fetchMock, restore } = mountSearch(fixture, () => ({ status: 200, body: { tags: ['bear'] } }));
    try {
        input.value = 'cats,b';
        dispatchInput(input);
        await wait(280);
        assertEqual(fetchMock.calls.length, 0, 'a one-character tag segment should not make a request');

        input.value = 'cats,be';
        dispatchInput(input);
        await wait(280);
        await settle();
        assertEqual(fetchMock.calls.length, 1, 'a two-character segment should request suggestions');
        assertEqual(fetchMock.calls[0].url, '/api/tags/suggest?q=be');
    } finally {
        restore();
    }
}

export async function testSuggestionTriggerCountsWhitespaceInCurrentSegment() {
    const {input, fetchMock, restore} = mountSearch(
        document.getElementById('test-fixture'),
        () => ({status: 200, body: {tags: []}}),
    );
    try {
        input.value = 'a';
        dispatchInput(input);
        await wait(280);
        assertEqual(fetchMock.calls.length, 0, 'one character should not request suggestions');

        input.value = 'a ';
        dispatchInput(input);
        await wait(280);
        await settle();
        assertEqual(fetchMock.calls.length, 1, 'the trailing space should count as the second character');
        assertEqual(fetchMock.calls[0].url, '/api/tags/suggest?q=a%20');
    } finally {
        restore();
    }
}

export async function testSuggestionRequestsAreDebounced(fixture) {
    const { input, fetchMock, restore } = mountSearch(fixture, () => ({ status: 200, body: { tags: [] } }));
    try {
        input.value = 'ca';
        dispatchInput(input);
        await wait(120);
        input.value = 'cat';
        dispatchInput(input);
        await wait(160);
        assertEqual(fetchMock.calls.length, 0, 'the request should wait for a quiet debounce period');
        await wait(120);
        await settle();
        assertEqual(fetchMock.calls.length, 1, 'only the latest segment should be requested');
        assertEqual(fetchMock.calls[0].url, '/api/tags/suggest?q=cat');
    } finally {
        restore();
    }
}

export async function testSuggestionListIsLimitedToFifteen(fixture) {
    const tags = Array.from({ length: 20 }, (_, index) => `tag-${index}`);
    const { input, fetchMock, suggestions, restore } = mountSearch(
        fixture,
        () => ({ status: 200, body: { tags } }),
    );
    try {
        input.value = 'ta';
        dispatchInput(input);
        await wait(280);
        await settle();
        assertEqual(fetchMock.calls.length, 1);
        assertEqual(suggestions.querySelectorAll('[role="option"]').length, 15);
        assertEqual(suggestions.querySelector('[data-tag="tag-0"]')?.textContent, 'tag-0', 'API order should be preserved');
        assertEqual(suggestions.querySelector('[data-tag="tag-14"]')?.textContent, 'tag-14');
    } finally {
        restore();
    }
}

export async function testArrowNavigationAndEnterInsertSelectedTag(fixture) {
    const { input, suggestions, restore } = mountSearch(
        fixture,
        () => ({ status: 200, body: { tags: ['cat', 'caterpillar'] } }),
    );
    try {
        input.value = 'cats, ca';
        dispatchInput(input);
        await wait(280);
        await settle();
        assertEqual(suggestions.querySelectorAll('[role="option"]').length, 2);

        const catOption = suggestions.querySelector('[data-tag="cat"]');
        const caterpillarOption = suggestions.querySelector('[data-tag="caterpillar"]');
        dispatchKey(input, 'ArrowDown');
        assertTrue(catOption.classList.contains('search-suggestion--active'));
        dispatchKey(input, 'ArrowDown');
        assertTrue(caterpillarOption.classList.contains('search-suggestion--active'));
        dispatchKey(input, 'ArrowUp');
        assertTrue(catOption.classList.contains('search-suggestion--active'));
        assertEqual(input.getAttribute('aria-activedescendant'), catOption.id);

        dispatchKey(input, 'ArrowDown');
        dispatchKey(input, 'Enter');
        assertEqual(input.value, 'cats, caterpillar, ');
        assertTrue(suggestions.hidden, 'selecting a suggestion should close the list');
        assertEqual(document.activeElement, input, 'selecting a suggestion should keep focus in the input');
        assertEqual(input.selectionStart, input.value.length, 'caret should remain after the inserted comma');
    } finally {
        restore();
    }
}

export function testClickingSuggestionInsertsItAndKeepsFocus(fixture) {
    const { input, suggestions, restore } = mountSearch(
        fixture,
        () => ({ status: 200, body: { tags: ['bird'] } }),
    );
    try {
        input.value = 'bi';
        dispatchInput(input);
        return wait(280).then(settle).then(() => {
            suggestions.querySelector('[data-tag="bird"]').click();
            assertEqual(input.value, 'bird, ');
            assertTrue(suggestions.hidden);
            assertEqual(document.activeElement, input);
        }).finally(restore);
    } catch (error) {
        restore();
        throw error;
    }
}

export function testMagnifierButtonSubmitsNormalizedTagFilters(fixture) {
    const searches = [];
    const { input, element, restore } = mountSearch(fixture, () => ({ status: 200, body: { tags: [] } }), (tags) => {
        searches.push(tags);
    });
    try {
        const button = element.querySelector('.search-submit');
        assertEqual(button.getAttribute('aria-label'), 'Search tags');
        assertTrue(button.querySelector('.search-icon') !== null, 'the compact submit control should contain a magnifier');
        input.value = ' red, green ';
        button.click();
        assertEqual(searches[0], 'red,green');

        input.value = '';
        button.click();
        assertEqual(searches[1], '', 'an empty search should submit no tag filter');
    } finally {
        restore();
    }
}

export async function testCloseClearsVisibleSuggestions(fixture) {
    const { input, suggestions, close, restore } = mountSearch(
        fixture,
        () => ({ status: 200, body: { tags: ['cat'] } }),
    );
    try {
        assertTrue(typeof close === 'function', 'createSearchView should expose the autocomplete close function');
        input.value = 'ca';
        dispatchInput(input);
        await wait(280);
        await settle();
        assertEqual(suggestions.querySelectorAll('[role="option"]').length, 1, 'suggestions should be visible');
        assertEqual(suggestions.hidden, false);

        close();

        assertTrue(suggestions.hidden, 'close should hide the suggestion list');
        assertEqual(suggestions.querySelectorAll('[role="option"]').length, 0, 'close should clear the suggestion list');
        assertEqual(input.getAttribute('aria-expanded'), 'false', 'close should update the combobox state');
    } finally {
        restore();
    }
}

export async function testCloseCancelsThePendingSuggestionRequest(fixture) {
    const { input, fetchMock, close, restore } = mountSearch(
        fixture,
        () => ({ status: 200, body: { tags: ['cat'] } }),
    );
    try {
        input.value = 'ca';
        dispatchInput(input);
        close();
        await wait(280);
        await settle();

        assertEqual(fetchMock.calls.length, 0, 'close should cancel the debounced suggestion request');
    } finally {
        restore();
    }
}

export function testSearchInputHasNoVisibleOverflow(fixture) {
    const { input, restore } = mountSearch(fixture, () => ({ status: 200, body: { tags: [] } }));
    try {
        const style = getComputedStyle(input);
        assertTrue(['hidden', 'clip'].includes(style.overflowX), 'the search field should hide horizontal overflow');
        assertEqual(style.whiteSpace, 'nowrap');
    } finally {
        restore();
    }
}

export async function testLeadingDashIsIgnoredForSuggestionsAndPreservedOnSelection(fixture) {
    const {input, suggestions, fetchMock, restore} = mountSearch(
        fixture,
        () => ({status: 200, body: {tags: ['cat'], metaTags: []}}),
    );
    try {
        input.value = '-c';
        dispatchInput(input);
        await wait(280);
        assertEqual(fetchMock.calls.length, 0, 'a one-character segment after the dash should not request suggestions');

        input.value = 'cats, -ca';
        dispatchInput(input);
        await wait(280);
        await settle();
        assertEqual(fetchMock.calls.length, 1);
        assertEqual(fetchMock.calls[0].url, '/api/tags/suggest?q=ca', 'the leading dash should be stripped for matching');
        assertEqual(suggestions.querySelector('[data-tag="cat"]')?.textContent, 'cat');
        dispatchKey(input, 'ArrowDown');
        dispatchKey(input, 'Enter');
        assertEqual(input.value, 'cats, -cat, ', 'regular selection should preserve negation and append a comma');
        assertTrue(suggestions.hidden);
        assertEqual(document.activeElement, input);
        assertEqual(input.selectionStart, input.value.length);
    } finally {
        restore();
    }
}

export async function testPartialMatchesAreHighlightedInBoldWithSafeDom(fixture) {
    const hostileTag = 'alpha <img src=x onerror="window.__suggestHostile = 1"> HIGH <script>window.__suggestHostile = 2</script>';
    const {input, suggestions, restore} = mountSearch(
        fixture,
        () => ({status: 200, body: {tags: [hostileTag, 'thighhighs'], metaTags: []}}),
    );
    try {
        input.value = 'high';
        dispatchInput(input);
        await wait(280);
        await settle();

        const options = suggestions.querySelectorAll('[role="option"]');
        assertEqual(options.length, 2);
        const hostileOption = options[0];
        assertEqual(hostileOption.textContent, hostileTag, 'suggestion text should preserve the exact tag name');
        const hostileHighlight = hostileOption.querySelector('strong');
        assertTrue(hostileHighlight !== null, 'the matched substring should be rendered in bold');
        assertEqual(hostileHighlight.textContent, 'HIGH', 'highlighting should keep the suggestion casing');
        assertEqual(options[1].textContent, 'thighhighs');
        assertEqual(options[1].querySelector('strong')?.textContent, 'high', 'matching should be case-insensitive and partial');
        assertEqual(options[1].firstChild?.textContent, 't', 'partial matches should not only highlight prefixes');
        assertNoMarkup(hostileOption, 'suggestion highlighting must render hostile text safely');
        assertInertAttributes(suggestions);
        assertEqual(window.__suggestHostile, undefined);
    } finally {
        restore();
    }
}

export async function testMetaTagsAreSuggestedHighlightedAndInsertedWithColonSpaceAndNegation(fixture) {
    const {input, suggestions, fetchMock, restore} = mountSearch(
        fixture,
        () => ({status: 200, body: {tags: ['prorate'], metaTags: ['rating']}}),
    );
    try {
        input.value = 'tagme, -RAT';
        dispatchInput(input);
        await wait(280);
        await settle();
        assertEqual(fetchMock.calls[0].url, '/api/tags/suggest?q=RAT');

        const options = suggestions.querySelectorAll('[role="option"]');
        assertEqual(options.length, 2, 'regular tags and meta tags should both be offered');
        const regularOption = suggestions.querySelector('[data-tag="prorate"]');
        const metaOption = suggestions.querySelector('[data-meta-tag="rating"]');
        assertTrue(regularOption !== null);
        assertTrue(metaOption !== null);
        assertEqual(regularOption.querySelector('strong')?.textContent, 'rat');
        assertEqual(metaOption.textContent, 'rating');
        assertEqual(metaOption.querySelector('strong')?.textContent, 'rat');
        assertTrue(metaOption.classList.contains('search-suggestion--meta'));
        assertEqual(input.getAttribute('aria-expanded'), 'true');

        metaOption.click();
        assertEqual(
            input.value,
            'tagme, -rating: ',
            'meta selection should preserve negation, add a colon and space, and not append a comma',
        );
        assertTrue(suggestions.hidden);
        assertEqual(input.getAttribute('aria-expanded'), 'false');
        assertEqual(document.activeElement, input);
        assertEqual(input.selectionStart, input.value.length);

        input.value = 'ra';
        dispatchInput(input);
        await wait(280);
        await settle();
        assertEqual(fetchMock.calls.length, 2);
        dispatchKey(input, 'ArrowDown');
        const activeMeta = suggestions.querySelector('[data-meta-tag="rating"]');
        assertTrue(activeMeta.classList.contains('search-suggestion--active'));
        assertEqual(input.getAttribute('aria-activedescendant'), activeMeta.id);
        dispatchKey(input, 'Enter');
        assertEqual(input.value, 'rating: ', 'selecting an unnegated meta tag should insert colon and space only');
        assertTrue(suggestions.hidden);
    } finally {
        restore();
    }
}

export async function testMetaTagsAreAlwaysListedBeforeRegularTags(fixture) {
    const {input, suggestions, restore} = mountSearch(
        fixture,
        () => ({status: 200, body: {tags: ['cat', 'caterpillar'], metaTags: ['date', 'rating']}}),
    );
    try {
        input.value = 'at';
        dispatchInput(input);
        await wait(280);
        await settle();

        const options = [...suggestions.querySelectorAll('[role="option"]')];
        assertDeepEqual(
            options.map((option) => option.textContent),
            ['date', 'rating', 'cat', 'caterpillar'],
            'meta tags should stay at the top in API order, followed by regular tags in API order',
        );
        assertEqual(options[0].getAttribute('data-meta-tag'), 'date');
        assertEqual(options[1].getAttribute('data-meta-tag'), 'rating');
        assertEqual(options[2].getAttribute('data-tag'), 'cat');
        assertEqual(options[3].getAttribute('data-tag'), 'caterpillar');

        dispatchKey(input, 'ArrowDown');
        assertTrue(options[0].classList.contains('search-suggestion--active'), 'keyboard navigation should start at the first meta tag');
    } finally {
        restore();
    }
}

export async function testNewInputAbortsAndStaleSuggestionResponsesAreIgnored(fixture) {
    const requests = [];
    const fetchMock = mockFetch((url, options) => {
        const response = deferred();
        requests.push({url, signal: options.signal, response});
        return response.promise;
    });
    const restore = useFetch(fetchMock);
    const search = createSearchView();
    fixture.append(search.element);
    try {
        search.input.value = 'ca';
        dispatchInput(search.input);
        await wait(280);
        assertEqual(requests.length, 1);
        assertEqual(requests[0].url, '/api/tags/suggest?q=ca');
        assertTrue(requests[0].signal instanceof AbortSignal);

        search.input.value = 'cat';
        dispatchInput(search.input);
        assertEqual(requests[0].signal.aborted, true, 'typing a new segment should abort the in-flight request');
        await wait(280);
        assertEqual(requests.length, 2);
        assertEqual(requests[1].url, '/api/tags/suggest?q=cat');

        requests[1].response.resolve({status: 200, body: {tags: ['caterpillar'], metaTags: ['rating']}});
        await settle();
        assertEqual(search.suggestions.querySelector('[data-tag="caterpillar"]')?.textContent, 'caterpillar');
        assertTrue(search.suggestions.querySelector('[data-meta-tag="rating"]') !== null);

        requests[0].response.resolve({status: 200, body: {tags: ['cat'], metaTags: ['date']}});
        await settle();
        assertEqual(search.suggestions.querySelectorAll('[role="option"]').length, 2, 'a stale response must not replace newer suggestions');
        assertEqual(search.suggestions.querySelector('[data-tag="cat"]'), null);
        assertEqual(search.suggestions.querySelector('[data-meta-tag="date"]'), null);
    } finally {
        search.close();
        restore();
    }
}

export async function testViewSignalAbortDoesNotRenderSuggestions(fixture) {
    const controller = new AbortController();
    const requests = [];
    const fetchMock = mockFetch((url, options) => {
        const response = deferred();
        requests.push({signal: options.signal, response});
        options.signal?.addEventListener('abort', () => {
            response.reject(new DOMException('The operation was aborted.', 'AbortError'));
        });
        return response.promise;
    });
    const restore = useFetch(fetchMock);
    const search = createSearchView({signal: controller.signal});
    fixture.append(search.element);
    try {
        search.input.value = 'ca';
        dispatchInput(search.input);
        await wait(280);
        assertEqual(requests.length, 1);
        controller.abort();
        await settle();
        assertEqual(requests[0].signal.aborted, true);
        assertTrue(search.suggestions.hidden);
        assertEqual(search.suggestions.querySelectorAll('[role="option"]').length, 0);
    } finally {
        restore();
    }
}

export async function testOutsidePointerDownClosesSuggestions(fixture) {
    const {input, suggestions, restore} = mountSearch(
        fixture,
        () => ({status: 200, body: {tags: ['cat']}}),
    );
    try {
        input.value = 'ca';
        dispatchInput(input);
        await wait(280);
        await settle();
        assertEqual(suggestions.hidden, false);

        input.dispatchEvent(new Event('pointerdown', {bubbles: true}));
        assertEqual(suggestions.hidden, false, 'pointerdown inside the search should keep suggestions open');
        document.body.dispatchEvent(new Event('pointerdown', {bubbles: true}));
        assertTrue(suggestions.hidden, 'pointerdown outside the search should close suggestions');
        assertEqual(suggestions.querySelectorAll('[role="option"]').length, 0);
    } finally {
        restore();
    }
}

export function testSearchNormalizationPreservesNegationMetaSpacingAndSegments(fixture) {
    const searches = [];
    const {input, element, restore} = mountSearch(
        fixture,
        () => ({status: 200, body: {tags: [], metaTags: []}}),
        (tags) => searches.push(tags),
    );
    try {
        const button = element.querySelector('.search-submit');
        input.value = ' tagme, -rating: hardcore ';
        button.click();
        assertEqual(searches[0], 'tagme,-rating: hardcore');

        input.value = ' -date:   > 2026-01-01 , -orientation: landscape , cat ';
        button.click();
        assertEqual(searches[1], '-date:   > 2026-01-01,-orientation: landscape,cat');

        assertEqual(normalizeTags('tagme, -rating: hardcore'), 'tagme,-rating: hardcore');
    } finally {
        restore();
    }
}
