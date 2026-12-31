/**
 * Image display view: shows the viewing image for a single image together
 * with its metadata and editable tags. Deep-linkable via /image?id=<id>.
 * Navigation between adjacent images and the Mod Actions (delete) section
 * are enforced by the server; inaccessible images are skipped. Deleting an
 * image moves it to the delete queue without a confirmation dialog.
 * Importing this module has no side effects.
 */
import {get, postJson} from '../api.js';
import {AccessLevel, hasAccessLevel} from '../accessLevel.js';
import {el} from '../dom.js';
import {createMessageBox, messageForStatus, showMessage} from '../forms.js';
import {createImageDetails, formatFileSize} from '../imageDetails.js';
import {createImageRatingControl} from '../imageRating.js';
import {createQuickTagsToggle, createQuickTagsView} from '../quickTags.js';
import {createSearchView, normalizeTags} from '../search.js';
import {RoutePath} from '../routes.js';
import {createTagList} from '../tagList.js';
import {registerViewHotkeys} from '../hotkeys.js';

export {formatFileSize};

const DETAIL_URL = RoutePath.API_IMAGE_DETAIL;
const NEIGHBOR_URL = RoutePath.API_IMAGE_NEIGHBOR;
const DELETE_URL = RoutePath.API_IMAGE_DELETE;
const NOT_FOUND_MESSAGE = 'Image not found.';
const FORBIDDEN_MESSAGE = 'You do not have permission to view this image.';
const NO_PREVIOUS_MESSAGE = 'There is no previous image.';
const NO_NEXT_MESSAGE = 'There is no next image.';

export function createImageView({
    session,
    navigate = () => {},
    query = new URLSearchParams(window.location.search),
    signal = null,
    onCleanup = () => {},
} = {}) {
    const imageId = parseImageId(query.get('id'));
    const search = createSearchView({
        onSearch: (tags) => navigate(buildHomePath(tags)),
        signal,
    });
    onCleanup(() => search.close());
    const status = createMessageBox();
    const imageDetails = createImageDetails({canDownload: Boolean(session.getUser())});
    let quickTags = null;
    const tagList = createTagList({
        session,
        status,
        signal,
        onRefresh: () => loadImage(imageId, state, applyImage),
        onChange: (currentId, tags) => quickTags?.updateImage(currentId, tags),
    });
    quickTags = createQuickTagsView({
        status,
        signal,
        onTagAdded: (tagName) => tagList.addTag(tagName),
        onTagRemoved: (tagName) => tagList.removeTag(tagName),
    });

    let currentImage = null;
    let navigationPending = false;
    let deletePending = false;
    const ratingControl = createImageRatingControl({
        session,
        status,
        signal,
        onChange: (rating, changedImageId) => {
            if (currentImage?.id === changedImageId) {
                currentImage = {...currentImage, rating};
            }
        },
    });

    const nextButton = createNavButton('image-nav-next', 'Next', 'next');
    const previousButton = createNavButton('image-nav-previous', 'Prev', 'previous');
    const imageNav = el('nav', {
        className: 'image-nav',
        attributes: {'aria-label': 'Adjacent images'},
        children: [nextButton, previousButton],
    });
    const toolbar = el('div', {
        className: 'image-toolbar',
        children: [search.element],
    });
    const deleteButton = hasAccessLevel(session.getUser(), AccessLevel.MOD) ? createDeleteButton() : null;
    const modActions = deleteButton === null ? null : el('section', {
        className: 'mod-actions',
        children: [
            el('h2', {className: 'sidebar-title', children: 'Mod Actions'}),
            deleteButton,
        ],
    });

    const page = el('div', {
        className: 'layout image-layout',
        attributes: {tabindex: '-1', 'aria-label': 'Image view'},
    });
    const quickTagsToggle = createQuickTagsToggle({session, quickTags, layout: page, status, signal});

    const sidebar = el('aside', {
        className: 'sidebar image-sidebar',
        children: [
            imageNav,
            el('h2', {className: 'sidebar-title', children: 'Tags'}),
            tagList.element,
            ...(ratingControl !== null ? [ratingControl.element] : []),
            quickTagsToggle,
            imageDetails.metaSection,
            ...(modActions !== null ? [modActions] : []),
        ],
    });
    const content = el('section', {
        className: 'content image-content',
        children: [status, imageDetails.imageHolder],
    });
    const sidebarColumn = el('div', {
        className: 'image-sidebar-column',
        children: [toolbar, sidebar],
    });
    const state = {navigate, imageDetails, tagList, status, signal};
    page.append(sidebarColumn, content, quickTags.element);

    const pageHotkeys = {
        ArrowLeft: handleKeyboard,
        ArrowRight: handleKeyboard,
    };
    if (deleteButton !== null) {
        pageHotkeys.Delete = handleKeyboard;
    }
    registerViewHotkeys(page, pageHotkeys);
    queueMicrotask(() => {
        if (page.isConnected) {
            page.focus({preventScroll: true});
        }
    });
    refreshControls();
    loadImage(imageId, state, applyImage);

    return page;

    function createNavButton(className, label, direction) {
        const button = el('button', {
            className: `button ${className}`,
            attributes: {type: 'button'},
            children: label,
        });
        button.addEventListener('click', () => void goToNeighbor(direction));
        return button;
    }

    function createDeleteButton() {
        const button = el('button', {
            className: 'button button--danger mod-action-delete',
            attributes: {type: 'button'},
            children: 'Delete image',
        });
        button.addEventListener('click', () => void deleteCurrentImage());
        return button;
    }

    /** Applies a freshly loaded image and enables/disables the view controls. */
    function applyImage(image) {
        currentImage = image;
        imageDetails.update(image);
        tagList.update(image);
        ratingControl?.update(image);
        refreshControls();
    }

    function refreshControls() {
        setNavigationDisabled(currentImage === null || navigationPending);
        if (deleteButton !== null) {
            deleteButton.disabled = currentImage === null;
            deleteButton.setAttribute('aria-disabled', String(currentImage === null || deletePending));
        }
    }

    function setNavigationDisabled(disabled) {
        previousButton.disabled = disabled;
        nextButton.disabled = disabled;
    }

    function handleKeyboard(event) {
        const target = event.target;
        if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
            || (target instanceof Element && (
                target.closest('input, textarea, select') !== null
                || (target instanceof HTMLElement && target.isContentEditable)
            ))
            || document.querySelector('.modal-backdrop') !== null) {
            return;
        }

        // Horizontal arrows change images; leave vertical arrows available for page scrolling.
        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            if (event.repeat || navigationPending || currentImage === null) {
                return;
            }
            void goToNeighbor(event.key === 'ArrowLeft' ? 'next' : 'previous');
            return;
        }

        if (event.key === 'Delete' && deleteButton !== null && currentImage !== null) {
            event.preventDefault();
            if (!event.repeat && !navigationPending && !deletePending) {
                void deleteCurrentImage();
            }
        }
    }

    async function goToNeighbor(direction) {
        const fromId = currentImage?.id ?? null;
        if (fromId === null || navigationPending) {
            return;
        }
        navigationPending = true;
        setNavigationDisabled(true);
        try {
            const data = await get(`${NEIGHBOR_URL}?id=${fromId}&direction=${direction}`, {signal});
            if (signal?.aborted) {
                return;
            }
            const neighborId = parseNeighborId(data);
            if (neighborId === null) {
                showMessage(status, direction === 'next' ? NO_NEXT_MESSAGE : NO_PREVIOUS_MESSAGE, 'info');
                return;
            }
            navigate(`${RoutePath.IMAGE_DISPLAY}?id=${neighborId}`);
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showMessage(status, messageForStatus(error?.status ?? 0));
        } finally {
            navigationPending = false;
            if (!signal?.aborted) {
                refreshControls();
            }
        }
    }

    async function deleteCurrentImage() {
        const image = currentImage;
        if (image === null || deletePending) {
            return;
        }
        deletePending = true;
        refreshControls();
        try {
            const previousId = await findPreviousImageId(image.id);
            await postJson(`${DELETE_URL}?id=${image.id}`);
            if (signal?.aborted) {
                return;
            }
            navigate(
                previousId === null ? RoutePath.START_PAGE : `${RoutePath.IMAGE_DISPLAY}?id=${previousId}`,
                {replace: true},
            );
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showMessage(status, messageForStatus(error?.status ?? 0));
        } finally {
            deletePending = false;
            if (!signal?.aborted) {
                refreshControls();
            }
        }
    }

    /**
     * The previous neighbor must be resolved before deleting its current image;
     * a failed lookup only falls back to the home page after a successful delete.
     */
    async function findPreviousImageId(id) {
        try {
            const data = await get(`${NEIGHBOR_URL}?id=${id}&direction=previous`, {signal});
            return parseNeighborId(data);
        } catch {
            return null;
        }
    }
}

/** Positive-integer string or null (anything else is rejected server-side with 400). */
function parseImageId(raw) {
    return /^[1-9][0-9]*$/.test(raw ?? '') ? Number(raw) : null;
}

/** Positive-integer neighbor id or null for missing/invalid values. */
function parseNeighborId(data) {
    const id = data?.id ?? null;
    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

function buildHomePath(tags) {
    const normalizedTags = normalizeTags(tags);
    return normalizedTags === ''
        ? RoutePath.START_PAGE
        : `${RoutePath.START_PAGE}?${new URLSearchParams({tags: normalizedTags})}`;
}

async function loadImage(id, {imageDetails, tagList, status, signal}, onImage) {
    if (id === null) {
        onImage(null);
        showMessage(status, NOT_FOUND_MESSAGE);
        return;
    }
    try {
        const data = await get(`${DETAIL_URL}?id=${id}`, {signal});
        if (signal?.aborted) {
            return;
        }
        const image = data?.image ?? null;
        if (!image) {
            onImage(null);
            showMessage(status, NOT_FOUND_MESSAGE);
            return;
        }
        onImage(image);
    } catch (error) {
        if (signal?.aborted) {
            return;
        }
        onImage(null);
        if (error?.status === 401 || error?.status === 403) {
            showMessage(status, FORBIDDEN_MESSAGE);
            return;
        }
        showMessage(status, error?.status === 404 ? NOT_FOUND_MESSAGE : messageForStatus(error?.status ?? 0));
    }
}
