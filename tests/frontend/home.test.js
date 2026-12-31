import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {assertInertAttributes, assertNoMarkup, attachHotkeyHandler, deferred, mockFetch, useFetch} from './mocks.js';
import {createHomeView} from '../../public/js/views/home.js';

const IMAGES = {
    images: [
        { id: 7, thumbSrc: '/public/img/thumb/ab/ab89c0.avif', status: 'accepted' },
        { id: 3, thumbSrc: '/public/img/thumb/cd/cd1234.avif', status: 'accepted' },
    ],
    page: 1,
    perPage: 20,
    total: 27,
    tags: [
        { name: 'nature', imageCount: 2 },
        { name: 'sky', imageCount: 1 },
    ],
};

async function createLoadedView(handler, query = '', navigate = () => {}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const view = createHomeView({ navigate, query: new URLSearchParams(query) });
    const hotkeyHandler = attachHotkeyHandler(view);
    await settle();
    return {
        view,
        fetchMock,
        restore() {
            hotkeyHandler.destroy();
            restoreFetch();
        },
    };
}

export async function testHomeViewRendersPageTagsAndImageGrid() {
    const { view, fetchMock, restore } = await createLoadedView(() => ({ status: 200, body: IMAGES }));
    try {
        assertTrue(view.matches('.layout.home-layout'), 'home should use the .layout grid');
        assertTrue(view.querySelector('.home-toolbar .search-view') !== null, 'home should have a tag search above the layout content');
        const sidebarColumn = view.querySelector('.home-sidebar-column');
        assertTrue(sidebarColumn !== null, 'search and sidebar should share a column');
        assertTrue(sidebarColumn.querySelector(':scope > .home-toolbar .search-view') !== null,
            'the tag search should stay above the sidebar');
        const sidebar = sidebarColumn.querySelector(':scope > .sidebar');
        assertTrue(sidebar !== null,
            'the sidebar should sit below the tag search');
        const pagination = sidebar.querySelector(':scope > .home-pagination');
        assertTrue(pagination !== null, 'home pagination should be in the sidebar');
        assertTrue(pagination.nextElementSibling.matches('.sidebar-title'), 'pagination should appear above the tags heading');
        assertEqual(view.querySelector('.content .pagination'), null, 'home pagination should not stay below the image grid');
        assertEqual(sidebarColumn.querySelector('.sidebar .search-view'), null,
            'home sidebar should not contain tag search');
        assertTrue(sidebarColumn.querySelector('.sidebar .tags') !== null, 'sidebar tag list should exist');
        assertTrue(view.querySelector(':scope > .content .grid') !== null,
            'the grid should be a direct layout column so it can start at the top');
        assertEqual(view.querySelector('.quick-tags-sidebar'), null, 'home does not have a quick-tag sidebar');
        assertFalse(view.classList.contains('layout--with-quick-tags'));
        assertEqual(view.querySelectorAll('.tags .tags-item').length, 2, 'the page tags should replace static tags');
        assertEqual(view.querySelector('.tags-link[data-tag-name="nature"]')?.textContent, 'nature');
        assertEqual(view.querySelector('.tags-link[data-tag-name="sky"]')?.textContent, 'sky');
        assertTrue(view.querySelector('.content .grid') !== null, 'content tile grid should exist');
        assertTrue(view.querySelector('.content-title') === null, 'home should not have a Latest uploads header');

        assertEqual(fetchMock.calls.length, 1, 'home should fetch the image list once');
        assertEqual(fetchMock.calls[0].url, '/api/images?page=1');
        assertEqual(fetchMock.calls[0].options.method, 'GET');

        const tiles = view.querySelectorAll('.grid a.tile');
        assertEqual(tiles.length, 2, 'each image should become a tile');
        const image = view.querySelector('.grid a.tile[data-image-id="7"] img.tile-image');
        assertTrue(image !== null, 'tiles should contain images');
        assertEqual(image.getAttribute('src'), '/public/img/thumb/ab/ab89c0.avif');
        assertEqual(image.getAttribute('alt'), '');
        assertEqual(
            view.querySelector('.grid a.tile[data-image-id="7"]')?.getAttribute('href'),
            '/image?id=7',
            'tiles should link to the image display view',
        );
        assertEqual(view.querySelector('.grid a.tile[data-image-id="3"]')?.getAttribute('href'), '/image?id=3');
    } finally {
        restore();
    }
}

export async function testHomeTagLinksAreDynamicAndClearable() {
    const { view, restore } = await createLoadedView(
        () => ({ status: 200, body: IMAGES }),
        'tags=nature',
    );
    try {
        const links = view.querySelectorAll('.tags .tags-link');
        assertEqual(links.length, 2);
        const natureLink = view.querySelector('.tags .tags-link[data-tag-name="nature"]');
        const skyLink = view.querySelector('.tags .tags-link[data-tag-name="sky"]');
        assertEqual(natureLink.getAttribute('href'), '/', 'clicking an active tag should remove that filter');
        assertTrue(natureLink.classList.contains('tags-link--active'), 'the selected tag should be marked active');
        assertEqual(natureLink.getAttribute('aria-current'), 'page');
        assertTrue(!skyLink.classList.contains('tags-link--active'), 'other tags should not be marked active');
        assertEqual(skyLink.getAttribute('href'), '/?tags=nature%2Csky', 'adding a tag should preserve active filters');
        assertEqual(view.querySelector('.tags-clear')?.getAttribute('href'), '/', 'active filters should be clearable');
        assertEqual(view.querySelector('.search-input')?.value, 'nature');
    } finally {
        restore();
    }
}

export async function testHomeTagLinksToggleIndividualFilters() {
    const {view, restore} = await createLoadedView(
        () => ({
            status: 200,
            body: {...IMAGES, tags: [...IMAGES.tags, {name: 'clouds', imageCount: 1}]},
        }),
        'tags=nature%2Csky',
    );
    try {
        assertEqual(
            view.querySelector('.tags-link[data-tag-name="nature"]')?.getAttribute('href'),
            '/?tags=sky',
            'clicking an active tag should remove only that tag',
        );
        assertEqual(
            view.querySelector('.tags-link[data-tag-name="sky"]')?.getAttribute('href'),
            '/?tags=nature',
            'the other active filter should remain selected',
        );
        assertEqual(
            view.querySelector('.tags-link[data-tag-name="clouds"]')?.getAttribute('href'),
            '/?tags=nature%2Csky%2Cclouds',
            'clicking an inactive tag should add it to the active filters',
        );
    } finally {
        restore();
    }
}

export async function testHomeRatingQuickFiltersSitBelowTagsAndAddRatingToCurrentFilters() {
    const navigation = [];
    const {view, fetchMock, restore} = await createLoadedView(
        () => ({status: 200, body: IMAGES}),
        'tags=nature%2C-rating%3A%20hardcore',
        (path) => navigation.push(path),
    );
    try {
        const sidebar = view.querySelector('.sidebar');
        const tags = sidebar.querySelector('.tags');
        const rating = sidebar.querySelector('.image-rating');
        assertTrue(rating !== null, 'home sidebar should show rating quick filters');
        assertTrue(
            (tags.compareDocumentPosition(rating) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
            'rating quick filters should sit below the tag list',
        );
        assertEqual(rating.querySelector('.sidebar-title')?.textContent, 'Rating');
        const buttons = [...rating.querySelectorAll('.image-rating-button')];
        assertEqual(buttons.map((button) => button.textContent).join('|'), 'Safe|Questionable|Nudity|Hardcore');
        assertEqual(
            buttons.map((button) => button.dataset.rating).join('|'),
            'safe|questionable|nudity|hardcore',
        );
        assertTrue(buttons.every((button) => button.type === 'button'));
        assertTrue(buttons.every((button) => !button.disabled));
        assertEqual(
            rating.querySelectorAll('.image-rating-button[aria-pressed="true"]').length,
            0,
            'a negated rating filter should not highlight a rating button',
        );

        rating.querySelector('.image-rating-button[data-rating="safe"]').click();
        assertEqual(
            navigation[0],
            `/?${new URLSearchParams({tags: 'nature,-rating: hardcore,rating: safe'})}`,
            'clicking a rating should keep current filters and add the rating meta tag',
        );
        assertEqual(fetchMock.calls.length, 1, 'clicking a rating filter should navigate without an image mutation');
    } finally {
        restore();
    }
}

export async function testHomeRatingQuickFilterHighlightsReplacesAndResetsToFirstPage() {
    const navigation = [];
    const initialTags = 'nature,rating: Safe,date: > 2026-01-01';
    const {view, restore} = await createLoadedView(
        () => ({status: 200, body: {...IMAGES, page: 2, perPage: 20, total: 45}}),
        new URLSearchParams({page: '2', tags: initialTags}).toString(),
        (path) => navigation.push(path),
    );
    try {
        const safe = view.querySelector('.image-rating-button[data-rating="safe"]');
        const hardcore = view.querySelector('.image-rating-button[data-rating="hardcore"]');
        assertEqual(safe.getAttribute('aria-pressed'), 'true', 'the active rating filter should be highlighted');
        assertTrue(safe.classList.contains('image-rating-button--active'));
        assertEqual(hardcore.getAttribute('aria-pressed'), 'false');

        safe.click();
        assertEqual(
            navigation[0],
            `/?${new URLSearchParams({tags: 'nature,rating: safe,date: > 2026-01-01'})}`,
            'clicking the active rating should search with the same single rating filter',
        );

        hardcore.click();
        assertEqual(
            navigation[1],
            `/?${new URLSearchParams({tags: 'nature,rating: hardcore,date: > 2026-01-01'})}`,
            'clicking another rating should replace the rating filter and preserve other filters',
        );
        assertTrue(!navigation[1].includes('page='), 'rating filters should reset pagination to page one');
    } finally {
        restore();
    }
}

export async function testHomePaginationUsesUrlStateAndKeepsTagFilter() {
    const navigation = [];
    const { view, fetchMock, restore } = await createLoadedView(
        () => ({ status: 200, body: { ...IMAGES, page: 2, total: 45 } }),
        'page=2&tags=nature',
        (path) => navigation.push(path),
    );
    try {
        assertEqual(fetchMock.calls[0].url, '/api/images?page=2&tags=nature');
        assertEqual(view.querySelector('.pagination-label')?.textContent, 'Page 2 of 3');

        const previous = view.querySelector('.pagination-button--previous');
        const next = view.querySelector('.pagination-button--next');
        assertEqual(previous.textContent, '←');
        assertEqual(previous.getAttribute('aria-label'), 'Previous page');
        assertEqual(next.textContent, '→');
        assertEqual(next.getAttribute('aria-label'), 'Next page');
        assertTrue(!previous.disabled, 'Previous should be enabled after page one');
        assertTrue(!next.disabled, 'Next should be enabled before the last page');
        next.click();
        previous.click();
        assertEqual(navigation[0], '/?page=3&tags=nature');
        assertEqual(navigation[1], '/?tags=nature');
    } finally {
        restore();
    }
}

export async function testHomePaginationHotkeysNavigateAndRespectEditableTargets() {
    const navigation = [];
    const {view, restore} = await createLoadedView(
        () => ({status: 200, body: {...IMAGES, page: 2, total: 45}}),
        'page=2&tags=nature',
        (path) => navigation.push(path),
    );
    try {
        const nextEvent = new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true, cancelable: true});
        view.dispatchEvent(nextEvent);
        const previousEvent = new KeyboardEvent('keydown', {key: 'ArrowLeft', bubbles: true, cancelable: true});
        view.dispatchEvent(previousEvent);

        assertTrue(nextEvent.defaultPrevented, 'right arrow should be handled as a pagination shortcut');
        assertTrue(previousEvent.defaultPrevented, 'left arrow should be handled as a pagination shortcut');
        assertEqual(navigation[0], '/?page=3&tags=nature');
        assertEqual(navigation[1], '/?tags=nature');

        const searchInput = view.querySelector('.search-input');
        const inputEvent = new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true, cancelable: true});
        searchInput.dispatchEvent(inputEvent);
        assertFalse(inputEvent.defaultPrevented, 'arrow keys should keep their normal behavior in the tag search');
        assertEqual(navigation.length, 2, 'typing in the search should not change pages');
    } finally {
        restore();
    }
}

export async function testHomeUsesTwentyImageFallbackWhenPageSizeIsMissing() {
    const navigation = [];
    const {view, restore} = await createLoadedView(
        () => ({status: 200, body: {images: [], page: 3, total: 31, tags: []}}),
        'page=3',
        (path, options) => navigation.push({path, options}),
    );
    try {
        assertEqual(navigation[0]?.path, '/?page=2', 'the fallback page size should be 20 images');
        assertTrue(navigation[0]?.options?.replace, 'an out-of-range page should replace the current URL');
    } finally {
        restore();
    }
}

export function testHomeGridShowsLoadingStateFirst() {
    const fetchMock = mockFetch(() => ({ status: 200, body: IMAGES }));
    const restore = useFetch(fetchMock);
    try {
        const view = createHomeView({ query: new URLSearchParams() });
        assertTrue(
            view.querySelector('.grid .tile--skeleton') !== null,
            'grid should show a loading state before the fetch resolves',
        );
        return settle().then(() => {
            assertEqual(view.querySelectorAll('.grid a.tile').length, 2, 'tiles should replace the loading state');
            assertEqual(view.querySelectorAll('.grid .tile--skeleton').length, 0);
        });
    } finally {
        restore();
    }
}

export async function testHomeGridShowsEmptyStateAndNoTags() {
    const { view, restore } = await createLoadedView(
        () => ({ status: 200, body: { images: [], page: 1, perPage: 20, total: 0, tags: [] } }),
        'tags=missing',
    );
    try {
        const status = view.querySelector('.grid .grid-status');
        assertTrue(status !== null, 'an empty grid should show a status message');
        assertTrue(status.classList.contains('grid-status--empty'), 'empty state should be marked as such');
        assertTrue(status.textContent.includes('No images uploaded yet'), 'empty state should explain the empty grid');
        assertEqual(view.querySelectorAll('.grid .tile').length, 0, 'an empty grid has no tiles');
        assertEqual(view.querySelectorAll('.sidebar .tags-item').length, 0, 'an empty page has no tags');
        assertTrue(view.querySelector('.tags-clear') !== null, 'the active filter remains clearable');
        assertEqual(view.querySelector('.pagination-label')?.textContent, 'Page 1 of 1');
        assertTrue(view.querySelector('.pagination-button--previous').disabled);
        assertTrue(view.querySelector('.pagination-button--next').disabled);
    } finally {
        restore();
    }
}

export async function testHomeGridShowsErrorMessageOnFailure() {
    const { view, restore } = await createLoadedView(() => ({ status: 500, body: null }));
    try {
        const status = view.querySelector('.grid .grid-status');
        assertTrue(status !== null, 'a fetch failure should show a message');
        assertTrue(status.classList.contains('grid-status--error'), 'failure message should be marked as an error');
        assertTrue(view.querySelector('.sidebar .tags') !== null, 'sidebar should stay usable on grid failure');
        assertTrue(view.querySelector('.home-toolbar .search-view') !== null, 'search should stay usable on grid failure');
    } finally {
        restore();
    }
}

export async function testHomeTileWithoutThumbShowsPlaceholder() {
    const { view, restore } = await createLoadedView(
        () => ({ status: 200, body: {
            images: [{ id: 9, thumbSrc: null }],
            page: 1,
            perPage: 20,
            total: 1,
            tags: [],
        } }),
    );
    try {
        const tile = view.querySelector('.grid a.tile');
        assertTrue(tile !== null, 'the image should still become a tile');
        assertEqual(tile.getAttribute('href'), '/image?id=9');
        assertTrue(tile.querySelector('img') === null, 'a tile without a thumb renders no image');
        assertTrue(tile.querySelector('.tile-placeholder') !== null, 'a tile without a thumb shows placeholder text');
    } finally {
        restore();
    }
}

export async function testPendingReviewTilesGetUnapprovedClass() {
    const {view, restore} = await createLoadedView(
        () => ({status: 200, body: {
            images: [
                {id: 9, thumbSrc: '/public/img/thumb/ab/ab89c0.avif', status: 'pending_review'},
                {id: 10, thumbSrc: '/public/img/thumb/cd/cd1234.avif', status: 'accepted'},
            ],
            page: 1,
            perPage: 20,
            total: 2,
            tags: [],
        }}),
    );
    try {
        const pendingTile = view.querySelector('.grid a.tile[data-image-id="9"]');
        const acceptedTile = view.querySelector('.grid a.tile[data-image-id="10"]');
        assertTrue(pendingTile.classList.contains('tile-unapproved'), 'pending-review tiles should be marked unapproved');
        assertTrue(!acceptedTile.classList.contains('tile-unapproved'), 'accepted tiles should keep the normal style');
    } finally {
        restore();
    }
}

export async function testDeferredHomeResponseAfterAbortCannotNavigateOrRender() {
    const response = deferred();
    const fetchMock = mockFetch(() => response.promise);
    const restoreFetch = useFetch(fetchMock);
    const controller = new AbortController();
    const navigation = [];
    const view = createHomeView({
        navigate: (path) => navigation.push(path),
        query: new URLSearchParams(),
        signal: controller.signal,
    });
    try {
        controller.abort();
        response.resolve({
            status: 200,
            body: {...IMAGES, page: 2, total: 5, perPage: 20},
        });
        await settle();

        assertEqual(navigation.length, 0, 'a response that arrives after teardown must not navigate');
        assertEqual(view.querySelectorAll('.tile--skeleton').length, 6,
            'a stale response must not replace the detached loading state');
        assertEqual(view.querySelectorAll('.grid a.tile').length, 0);
    } finally {
        restoreFetch();
    }
}

export async function testHomeInitialLoadReceivesViewSignalAndAbortsWithoutErrorUI() {
    const controller = new AbortController();
    const fetchMock = mockFetch((_url, options = {}) => new Promise((_resolve, reject) => {
        options.signal?.addEventListener('abort', () => {
            reject(new DOMException('The operation was aborted.', 'AbortError'));
        });
    }));
    const restore = useFetch(fetchMock);
    const view = createHomeView({
        query: new URLSearchParams(),
        signal: controller.signal,
    });
    try {
        assertEqual(fetchMock.calls.length, 1);
        assertEqual(fetchMock.calls[0].options.signal, controller.signal,
            'the initial image load should forward the view signal');
        controller.abort();
        await settle();

        assertEqual(view.querySelector('.grid-status--error'), null,
            'an aborted initial load must not show an error state');
        assertEqual(view.querySelectorAll('.tile--skeleton').length, 6,
            'an aborted initial load should leave the loading tiles untouched');
    } finally {
        restore();
    }
}

export async function testHomeSearchSubmitsEncodedFiltersAndClears() {
    const navigation = [];
    const { view, restore } = await createLoadedView(
        () => ({ status: 200, body: IMAGES }),
        '',
        (path) => navigation.push(path),
    );
    try {
        const form = view.querySelector('.search-view');
        const input = view.querySelector('.search-input');
        input.value = 'nature, sky';
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        assertEqual(navigation[0], '/?tags=nature%2Csky');

        input.value = '  ';
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        assertEqual(navigation[1], '/', 'submitting an empty search should clear the filter');
    } finally {
        restore();
    }
}

export async function testHomeSearchPreservesNegatedMetaFiltersInUrlAndApi() {
    const navigation = [];
    const initialTags = 'tagme,-rating: hardcore';
    const initialQuery = new URLSearchParams({tags: initialTags}).toString();
    const {view, fetchMock, restore} = await createLoadedView(
        () => ({
            status: 200,
            body: {
                ...IMAGES,
                tags: [
                    {name: 'tagme', imageCount: 1},
                    {name: 'nature', imageCount: 2},
                ],
            },
        }),
        initialQuery,
        (path) => navigation.push(path),
    );
    try {
        assertEqual(fetchMock.calls[0].url, `/api/images?page=1&${initialQuery}`);
        const input = view.querySelector('.search-input');
        assertEqual(input.value, initialTags);
        assertTrue(view.querySelector('.tags-clear') !== null, 'active meta filters should be clearable');

        const tagmeLink = view.querySelector('.tags-link[data-tag-name="tagme"]');
        assertTrue(tagmeLink.classList.contains('tags-link--active'));
        assertEqual(
            tagmeLink.getAttribute('href'),
            `/?${new URLSearchParams({tags: '-rating: hardcore'})}`,
            'removing a regular active tag should keep meta filters',
        );
        assertEqual(
            view.querySelector('.tags-link[data-tag-name="nature"]')?.getAttribute('href'),
            `/?${new URLSearchParams({tags: 'tagme,-rating: hardcore,nature'})}`,
            'adding a tag should preserve negated and meta filters',
        );

        const form = view.querySelector('.search-view');
        input.value = 'tagme, -rating: hardcore';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        assertEqual(navigation[0], `/?${initialQuery}`);

        input.value = ' tagme, -rating: hardcore, date: > 2026-01-01 ';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        assertEqual(
            navigation[1],
            `/?${new URLSearchParams({tags: 'tagme,-rating: hardcore,date: > 2026-01-01'})}`,
        );
    } finally {
        restore();
    }
}

export async function testHostileHomeTagsAndImageIdsRenderAsText() {
    const hostileTag = '<script>window.__hostileHome = 1</script><img src=x onerror="window.__hostileHome = 1"> tag';
    const secondTag = '"><svg/onload="window.__hostileHome = 1">';
    const hostileImageId = '7"><svg/onload="window.__hostileHome = 1">';
    const body = {
        images: [{id: hostileImageId, thumbSrc: '/public/img/thumb/ab/ab89c0.avif', status: 'accepted'}],
        page: 1,
        perPage: 20,
        total: 1,
        tags: [
            {name: hostileTag, imageCount: 1},
            {name: secondTag, imageCount: 1},
        ],
    };
    const {view, restore} = await createLoadedView(
        () => ({status: 200, body}),
        `tags=${encodeURIComponent(hostileTag)}`,
    );
    try {
        const links = [...view.querySelectorAll('.sidebar .tags-link')];
        assertEqual(links.length, 2);
        const activeLink = links.find((link) => link.textContent === hostileTag);
        const otherLink = links.find((link) => link.textContent === secondTag);
        assertTrue(activeLink !== undefined, 'the hostile active tag link should render');
        assertTrue(otherLink !== undefined, 'the second hostile tag link should render');
        assertEqual(activeLink.getAttribute('data-tag-name'), hostileTag);
        assertEqual(otherLink.getAttribute('data-tag-name'), secondTag);
        assertEqual(activeLink.getAttribute('href'), '/', 'removing the only active tag should clear filters');
        assertEqual(
            otherLink.getAttribute('href'),
            `/?${new URLSearchParams({tags: `${hostileTag},${secondTag}`})}`,
        );
        assertTrue(!otherLink.getAttribute('href').includes('<'), 'tag links must URL-encode hostile names');
        assertTrue(activeLink.classList.contains('tags-link--active'));

        const tile = view.querySelector('.grid a.tile');
        assertTrue(tile !== null, 'the hostile image tile should render');
        assertEqual(tile.getAttribute('href'), `/image?id=${encodeURIComponent(hostileImageId)}`);
        assertEqual(tile.getAttribute('data-image-id'), hostileImageId);
        assertTrue(!tile.getAttribute('href').includes('<'), 'image links must encode hostile IDs');
        const image = tile.querySelector('img.tile-image');
        assertEqual(image?.getAttribute('src'), '/public/img/thumb/ab/ab89c0.avif');
        assertEqual(image?.getAttribute('alt'), '');

        assertNoMarkup(view.querySelector('.sidebar'));
        assertNoMarkup(view, 'home must not inject hostile markup', ['.tile-image']);
        assertInertAttributes(view);
        assertEqual(window.__hostileHome, undefined, 'hostile home values must not execute');
    } finally {
        restore();
    }
}
