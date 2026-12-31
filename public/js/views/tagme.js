/**
 * Tagme queue view: one random image awaiting tags with the shared image
 * details and tag-editing controls. Moderators can queue the current image for
 * deletion and move on to the next random image. Importing this module has no
 * side effects.
 */
import {get, postJson} from '../api.js';
import {AccessLevel, hasAccessLevel} from '../accessLevel.js';
import {el} from '../dom.js';
import {clearMessage, createMessageBox, messageForStatus, showMessage} from '../forms.js';
import {registerViewHotkeys} from '../hotkeys.js';
import {createImageDetails} from '../imageDetails.js';
import {createImageRatingControl} from '../imageRating.js';
import {createQuickTagsToggle, createQuickTagsView} from '../quickTags.js';
import {RoutePath} from '../routes.js';
import {createTagList} from '../tagList.js';

const RANDOM_IMAGE_URL = RoutePath.API_TAGME_RANDOM;
const DELETE_URL = RoutePath.API_IMAGE_DELETE;
const EMPTY_QUEUE_MESSAGE = 'No images are waiting for tags right now. Try again later.';

/**
 * @param {{
 *   session?: *,
 *   query?: URLSearchParams,
 *   signal?: AbortSignal|null,
 *   onCleanup?: (cleanup: () => void) => void,
 * }} [context]
 */
export function createTagmeView({session, query: _query, signal = null} = {}) {
    const status = createMessageBox();
    const imageDetails = createImageDetails();
    const nextButton = el('button', {
        className: 'button button--primary tagme-next-button',
        attributes: {type: 'button', disabled: ''},
        children: 'Next random image',
    });
    let currentImage = null;
    let isLoading = false;
    let deletePending = false;
    let quickTags = null;
    const tagList = createTagList({
        session,
        status,
        signal,
        onRefresh: loadRandomImage,
        onChange: (imageId, tags) => quickTags?.updateImage(imageId, tags),
    });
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
    quickTags = createQuickTagsView({
        status,
        signal,
        onTagAdded: (tagName) => tagList.addTag(tagName),
        onTagRemoved: (tagName) => tagList.removeTag(tagName),
    });
    const deleteButton = hasAccessLevel(session?.getUser?.(), AccessLevel.MOD) ? createDeleteButton() : null;
    const modActions = deleteButton === null ? null : el('section', {
        className: 'mod-actions',
        children: [
            el('h2', {className: 'sidebar-title', children: 'Mod Actions'}),
            deleteButton,
        ],
    });
    const view = el('div', {
        className: 'layout tagme-layout',
        attributes: {tabindex: '-1', 'aria-label': 'Tagme queue'},
    });
    const quickTagsToggle = createQuickTagsToggle({
        session,
        quickTags,
        layout: view,
        status,
        signal,
        defaultEnabled: true,
    });
    const sidebar = el('aside', {
        className: 'sidebar',
        children: [
            el('h2', {className: 'sidebar-title', children: 'Tags'}),
            tagList.element,
            ...(ratingControl !== null ? [ratingControl.element] : []),
            quickTagsToggle,
            imageDetails.metaSection,
            ...(modActions !== null ? [modActions] : []),
        ],
    });
    const content = el('section', {
        className: 'content tagme-content',
        children: [
            el('div', {
                className: 'tagme-toolbar',
                children: [
                    el('h1', {className: 'content-title', children: 'Tagme queue'}),
                    nextButton,
                ],
            }),
            status,
            imageDetails.imageHolder,
        ],
    });
    view.append(sidebar, content, quickTags.element);

    nextButton.addEventListener('click', loadRandomImage);
    if (deleteButton !== null) {
        registerViewHotkeys(view, {Delete: handleKeyboard});
    }
    queueMicrotask(() => {
        if (view.isConnected) {
            view.focus({preventScroll: true});
        }
    });
    refreshControls();
    loadRandomImage();

    return view;

    function createDeleteButton() {
        const button = el('button', {
            className: 'button button--danger mod-action-delete',
            attributes: {type: 'button'},
            children: 'Delete image',
        });
        button.addEventListener('click', () => void deleteCurrentImage());
        return button;
    }

    function applyImage(image) {
        currentImage = image;
        imageDetails.update(image);
        tagList.update(image);
        ratingControl?.update(image);
        refreshControls();
    }

    function refreshControls() {
        const deleteUnavailable = currentImage === null || deletePending || isLoading;
        if (deleteButton !== null) {
            deleteButton.disabled = deleteUnavailable;
            deleteButton.setAttribute('aria-disabled', String(deleteUnavailable));
        }
        nextButton.disabled = isLoading || deletePending;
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

        if (event.key === 'Delete' && deleteButton !== null && currentImage !== null) {
            event.preventDefault();
            if (!event.repeat && !isLoading && !deletePending) {
                void deleteCurrentImage();
            }
        }
    }

    async function loadRandomImage() {
        if (isLoading || deletePending) {
            return;
        }
        isLoading = true;
        refreshControls();
        clearMessage(status);
        try {
            const data = await get(RANDOM_IMAGE_URL, {signal});
            if (signal?.aborted) {
                return;
            }
            const image = data?.image ?? null;
            if (!image) {
                applyImage(null);
                showMessage(status, EMPTY_QUEUE_MESSAGE, 'info');
                return;
            }
            applyImage(image);
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            if (error?.status === 404) {
                applyImage(null);
                showMessage(status, EMPTY_QUEUE_MESSAGE, 'info');
                return;
            }
            showMessage(status, messageForStatus(error?.status ?? 0));
        } finally {
            isLoading = false;
            if (!signal?.aborted) {
                refreshControls();
            }
        }
    }

    async function deleteCurrentImage() {
        const image = currentImage;
        if (image === null || isLoading || deletePending) {
            return;
        }
        deletePending = true;
        clearMessage(status);
        refreshControls();
        try {
            await postJson(`${DELETE_URL}?id=${image.id}`);
            if (signal?.aborted) {
                return;
            }
            deletePending = false;
            applyImage(null);
            await loadRandomImage();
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
}
