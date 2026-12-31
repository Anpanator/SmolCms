/**
 * Home view: paginated image grid with page-specific tags, tag search,
 * skeleton tiles, an empty state and a non-blocking error message.
 * Importing this module has no side effects.
 */
import {get} from '../api.js';
import {el} from '../dom.js';
import {createImageRatingFilterControl, IMAGE_RATING_OPTIONS} from '../imageRating.js';
import {createPagination} from '../pagination.js';
import {createSearchView, normalizeTags} from '../search.js';
import {messageForStatus} from '../forms.js';
import {RoutePath} from '../routes.js';
import {createTagLinkList, normalizeActiveTags} from '../tagLinks.js';
import {registerViewHotkeys} from '../hotkeys.js';

const IMAGES_URL = RoutePath.API_IMAGES;
const DEFAULT_PER_PAGE = 20;
const LOADING_TILE_COUNT = 6;
const RATING_VALUES = new Set(IMAGE_RATING_OPTIONS.map((option) => option.value));

/** Build the shared list of tag links used by the home and image sidebars. */
export function createTagList(tags = [], activeTags = []) {
    return createTagLinkList({
        tags,
        activeTags,
        hrefForTag(tagName, {active: isActive, activeTags: active}) {
            const nextActive = new Set(active);
            if (isActive) {
                nextActive.delete(tagName);
            } else {
                nextActive.add(tagName);
            }
            return buildHomePath(1, [...nextActive].join(','));
        },
    });
}

/** Render the tag list and an affordance to clear any active filters. */
export function createTagView(tags = [], activeTags = []) {
    const active = normalizeActiveTags(activeTags);
    return el('div', {
        className: 'tag-view',
        children: [
            active.size > 0 ? el('a', {
                className: 'tags-clear',
                attributes: { href: RoutePath.START_PAGE },
                children: 'Clear filters',
            }) : null,
            createTagList(tags, active),
        ],
    });
}

/**
 * @param {{
 *   navigate?: (path: string, options?: object) => void,
 *   query?: URLSearchParams|string,
 *   signal?: AbortSignal|null,
 *   onCleanup?: (cleanup: () => void) => void,
 * }} [context]
 */
export function createHomeView({
    navigate = () => {},
    query = new URLSearchParams(window.location.search),
    signal = null,
    onCleanup = () => {},
} = {}) {
    const params = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const requestedPage = parsePositiveInteger(params.get('page'), 1);
    const tags = normalizeTags(params.get('tags') ?? '');
    const activeTags = tags === '' ? [] : tags.split(',');

    const search = createSearchView({
        initialTags: tags,
        onSearch: (searchTags) => navigate(buildHomePath(1, searchTags)),
        signal,
    });
    onCleanup(() => search.close());
    const toolbar = el('div', {
        className: 'home-toolbar',
        children: search.element,
    });
    const tagView = createTagView([], activeTags);
    const ratingFilter = createImageRatingFilterControl({
        activeRating: activeRatingFilter(tags),
        onSelect: (rating) => navigate(buildHomePath(1, withRatingFilter(tags, rating))),
    });
    const pagination = createPagination(requestedPage, (page) => {
        navigate(buildHomePath(page, tags));
    }, {
        previousLabel: '←',
        nextLabel: '→',
    });
    pagination.element.classList.add('home-pagination');
    pagination.element.setAttribute('aria-label', 'Image pages');
    const previousButton = pagination.element.querySelector('.pagination-button--previous');
    const nextButton = pagination.element.querySelector('.pagination-button--next');

    const sidebar = el('aside', {
        className: 'sidebar',
        children: [
            pagination.element,
            el('h2', { className: 'sidebar-title', children: 'Tags' }),
            tagView,
            ratingFilter.element,
        ],
    });

    const grid = el('div', { className: 'grid' });
    showLoadingTiles(grid);

    const content = el('section', {
        className: 'content',
        children: [grid],
    });

    const sidebarColumn = el('div', {
        className: 'home-sidebar-column',
        children: [toolbar, sidebar],
    });
    const view = el('div', {
        className: 'layout home-layout',
        attributes: {tabindex: '-1', 'aria-label': 'Home page'},
        children: [sidebarColumn, content],
    });
    registerViewHotkeys(view, {
        ArrowLeft: handleKeyboard,
        ArrowRight: handleKeyboard,
    });
    queueMicrotask(() => {
        if (view.isConnected) {
            view.focus({preventScroll: true});
        }
    });

    loadImages({ grid, tagView, pagination, page: requestedPage, tags, navigate, signal });
    return view;

    function handleKeyboard(event) {
        const target = event.target;
        if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
            || (target instanceof Element && target.closest('input, textarea, select') !== null)
            || (target instanceof HTMLElement && target.isContentEditable)
            || document.querySelector('.modal-backdrop') !== null) {
            return;
        }

        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
            return;
        }

        event.preventDefault();
        if (!event.repeat) {
            (event.key === 'ArrowLeft' ? previousButton : nextButton).click();
        }
    }
}

function showLoadingTiles(grid) {
    grid.replaceChildren(...Array.from({ length: LOADING_TILE_COUNT }, () => el('div', {
        className: 'tile tile--skeleton',
        attributes: { 'aria-hidden': 'true' },
    })));
}

async function loadImages({grid, tagView, pagination, page, tags, navigate, signal}) {
    try {
        const data = await get(buildImagesUrl(page, tags), {signal});
        if (signal?.aborted) {
            return;
        }
        const images = Array.isArray(data?.images) ? data.images : [];
        const total = Number.isSafeInteger(data?.total) && data.total >= 0 ? data.total : images.length;
        const perPage = parsePositiveInteger(data?.perPage, DEFAULT_PER_PAGE);
        const responsePage = parsePositiveInteger(data?.page, page);
        const totalPages = Math.max(1, Math.ceil(total / perPage));

        if (responsePage > totalPages) {
            navigate(buildHomePath(totalPages, tags), { replace: true });
            return;
        }

        if (responsePage !== page) {
            navigate(buildHomePath(responsePage, tags), { replace: true });
        }

        tagView.replaceWith(createTagView(Array.isArray(data?.tags) ? data.tags : [], tags.split(',').filter(Boolean)));
        pagination.update({ page: responsePage, total, perPage });

        if (images.length === 0) {
            grid.replaceChildren(createGridStatus('No images uploaded yet.', 'empty'));
            return;
        }
        grid.replaceChildren(...images.map(createTile));
    } catch (error) {
        if (signal?.aborted) {
            return;
        }
        pagination.update({ page, total: 0, perPage: DEFAULT_PER_PAGE });
        grid.replaceChildren(createGridStatus(messageForStatus(error?.status ?? 0), 'error'));
    }
}

function buildImagesUrl(page, tags) {
    const params = new URLSearchParams();
    params.set('page', String(page));
    if (tags !== '') {
        params.set('tags', tags);
    }
    return `${IMAGES_URL}?${params}`;
}

function buildHomePath(page, tags) {
    const params = new URLSearchParams();
    if (page > 1) {
        params.set('page', String(page));
    }
    const normalizedTags = normalizeTags(tags);
    if (normalizedTags !== '') {
        params.set('tags', normalizedTags);
    }
    const query = params.toString();
    return query === '' ? RoutePath.START_PAGE : `${RoutePath.START_PAGE}?${query}`;
}

function splitTagFilters(tags) {
    return String(tags ?? '')
        .split(',')
        .map((segment) => segment.trim())
        .filter(Boolean);
}

function parsePositiveRatingFilter(segment) {
    if (segment.startsWith('-')) {
        return null;
    }
    const colonIndex = segment.indexOf(':');
    if (colonIndex < 0 || segment.slice(0, colonIndex).trim().toLowerCase() !== 'rating') {
        return null;
    }
    return segment.slice(colonIndex + 1).trim().toLowerCase();
}

function activeRatingFilter(tags) {
    const values = [];
    for (const segment of splitTagFilters(tags)) {
        const value = parsePositiveRatingFilter(segment);
        if (value !== null) {
            values.push(value);
        }
    }
    return values.length === 1 && RATING_VALUES.has(values[0]) ? values[0] : null;
}

function withRatingFilter(tags, rating) {
    const next = [];
    let replaced = false;
    for (const segment of splitTagFilters(tags)) {
        if (parsePositiveRatingFilter(segment) !== null) {
            if (!replaced) {
                next.push(`rating: ${rating}`);
                replaced = true;
            }
            continue;
        }
        next.push(segment);
    }
    if (!replaced) {
        next.push(`rating: ${rating}`);
    }
    return next.join(',');
}

function parsePositiveInteger(value, fallback) {
    if (typeof value === 'number') {
        return Number.isSafeInteger(value) && value > 0 ? value : fallback;
    }
    if (!/^[0-9]+$/.test(value ?? '')) {
        return fallback;
    }
    const parsed = Number(value);
    return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : fallback;
}

function createGridStatus(text, kind) {
    return el('p', { className: `grid-status grid-status--${kind}`, children: text });
}

function createTile(image) {
    const child = image.thumbSrc
        ? el('img', { className: 'tile-image', attributes: { src: image.thumbSrc, alt: '', loading: 'lazy' } })
        : el('span', { className: 'tile-placeholder', children: 'No preview' });
    return el('a', {
        className: `tile tile--link${image.status === 'pending_review' ? ' tile-unapproved' : ''}`,
        attributes: {
            href: `${RoutePath.IMAGE_DISPLAY}?id=${encodeURIComponent(String(image.id))}`,
            'data-image-id': image.id,
        },
        children: child,
    });
}
