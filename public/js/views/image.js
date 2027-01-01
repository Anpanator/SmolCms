/**
 * Image display view: shows the viewing image for a single image together
 * with its metadata and editable tags. Deep-linkable via /image?id=<id>.
 * Navigation between adjacent images and the Mod Actions (delete) section
 * are enforced by the server; inaccessible images are skipped. Deleting an
 * image moves it to the delete queue without a confirmation dialog.
 * Importing this module has no side effects.
 */
import {get} from '../api.js';
import {el} from '../dom.js';
import {messageForStatus, showMessage} from '../forms.js';
import {formatFileSize} from '../imageDetails.js';
import {createImageTaggingWorkspace} from '../imageTaggingWorkspace.js';
import {shouldIgnoreHotkeyEvent} from '../hotkeys.js';
import {createSearchView, normalizeTags} from '../search.js';
import {RoutePath} from '../routes.js';

export {formatFileSize};

const DETAIL_URL = RoutePath.API_IMAGE_DETAIL;
const NEIGHBOR_URL = RoutePath.API_IMAGE_NEIGHBOR;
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

    let navigationPending = false;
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
    const workspace = createImageTaggingWorkspace({
        session,
        signal,
        layoutClassName: 'layout image-layout',
        layoutLabel: 'Image view',
        sidebarClassName: 'sidebar image-sidebar',
        contentClassName: 'content image-content',
        canDownload: Boolean(session?.getUser?.()),
        sidebarLeading: imageNav,
        extraHotkeys: {
            ArrowLeft: handleKeyboard,
            ArrowRight: handleKeyboard,
        },
        isHotkeyBlocked: () => navigationPending,
        onControlsChanged: ({image}) => {
            setNavigationDisabled(image === null || navigationPending);
        },
        loadImage: (workspace) => loadImage(imageId, workspace, workspace.applyImage),
        beforeDelete: (image) => findPreviousImageId(image.id),
        afterDelete: (image, previousId) => navigate(
            previousId === null ? RoutePath.START_PAGE : `${RoutePath.IMAGE_DISPLAY}?id=${previousId}`,
            {replace: true},
        ),
    });
    const sidebarColumn = el('div', {
        className: 'image-sidebar-column',
        children: [toolbar, workspace.sidebar],
    });
    workspace.element.prepend(sidebarColumn);
    void workspace.reload();

    return workspace.element;

    function createNavButton(className, label, direction) {
        const button = el('button', {
            className: `button ${className}`,
            attributes: {type: 'button'},
            children: label,
        });
        button.addEventListener('click', () => void goToNeighbor(direction));
        return button;
    }

    function setNavigationDisabled(disabled) {
        previousButton.disabled = disabled;
        nextButton.disabled = disabled;
    }

    function handleKeyboard(event) {
        if (shouldIgnoreHotkeyEvent(event)) {
            return;
        }
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
            return;
        }

        // Horizontal arrows change images; leave vertical arrows available for page scrolling.
        event.preventDefault();
        if (event.repeat || navigationPending || workspace.getImage() === null) {
            return;
        }
        void goToNeighbor(event.key === 'ArrowLeft' ? 'next' : 'previous');
    }

    async function goToNeighbor(direction) {
        const fromId = workspace.getImage()?.id ?? null;
        if (fromId === null || navigationPending) {
            return;
        }
        navigationPending = true;
        workspace.refreshControls();
        try {
            const data = await get(`${NEIGHBOR_URL}?id=${fromId}&direction=${direction}`, {signal});
            if (signal?.aborted) {
                return;
            }
            const neighborId = parseNeighborId(data);
            if (neighborId === null) {
                showMessage(workspace.status, direction === 'next' ? NO_NEXT_MESSAGE : NO_PREVIOUS_MESSAGE, 'info');
                return;
            }
            navigate(`${RoutePath.IMAGE_DISPLAY}?id=${neighborId}`);
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showMessage(workspace.status, messageForStatus(error?.status ?? 0));
        } finally {
            navigationPending = false;
            if (!signal?.aborted) {
                workspace.refreshControls();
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
