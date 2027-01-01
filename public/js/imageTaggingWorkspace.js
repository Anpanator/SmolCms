/**
 * Shared image-detail workspace for the image and Tagme views: sidebar,
 * tag list, quick tags, rating control, Mod Actions and the delete
 * interaction. Importing this module has no side effects.
 */
import {postJson} from './api.js';
import {AccessLevel, hasAccessLevel} from './accessLevel.js';
import {el} from './dom.js';
import {clearMessage, createMessageBox, messageForStatus, showMessage} from './forms.js';
import {registerViewHotkeys, shouldIgnoreHotkeyEvent} from './hotkeys.js';
import {createImageDetails} from './imageDetails.js';
import {createImageRatingControl} from './imageRating.js';
import {createQuickTagsToggle, createQuickTagsView} from './quickTags.js';
import {RoutePath} from './routes.js';
import {createTagList} from './tagList.js';

const DELETE_URL = RoutePath.API_IMAGE_DELETE;

/**
 * @param {{
 *   session?: *,
 *   signal?: AbortSignal|null,
 *   layoutClassName?: string,
 *   layoutLabel?: string,
 *   sidebarClassName?: string,
 *   contentClassName?: string,
 *   canDownload?: boolean,
 *   defaultQuickTagsEnabled?: boolean,
 *   clearStatusOnDelete?: boolean,
 *   sidebarLeading?: Node|Node[]|null,
 *   extraHotkeys?: Record<string, (event: KeyboardEvent) => void>,
 *   isDeleteUnavailable?: () => boolean,
 *   isHotkeyBlocked?: () => boolean,
 *   onControlsChanged?: (state: {image: object|null, deleting: boolean}) => void,
 *   loadImage?: (workspace: object) => (void|Promise<void>),
 *   beforeDelete?: (image: object) => *,
 *   afterDelete?: (image: object, context: *, workspace: object) => (void|Promise<void>),
 * }} [options]
 * @returns {{
 *   element: HTMLDivElement,
 *   sidebar: HTMLElement,
 *   content: HTMLElement,
 *   status: HTMLParagraphElement,
 *   signal: AbortSignal|null,
 *   imageDetails: *,
 *   tagList: *,
 *   quickTags: *,
 *   quickTagsToggle: HTMLButtonElement|null,
 *   ratingControl: *,
 *   deleteButton: HTMLButtonElement|null,
 *   modActions: HTMLElement|null,
 *   getImage: () => object|null,
 *   isDeleting: () => boolean,
 *   applyImage: (image: object|null) => void,
 *   reload: () => (void|Promise<void>),
 *   deleteCurrentImage: () => Promise<void>,
 *   refreshControls: () => void,
 * }}
 */
export function createImageTaggingWorkspace({
    session,
    signal = null,
    layoutClassName = 'layout',
    layoutLabel = 'Image view',
    sidebarClassName = 'sidebar',
    contentClassName = 'content',
    canDownload = true,
    defaultQuickTagsEnabled = false,
    clearStatusOnDelete = false,
    sidebarLeading = null,
    extraHotkeys = {},
    isDeleteUnavailable = () => false,
    isHotkeyBlocked = () => false,
    onControlsChanged = () => {},
    loadImage = () => {},
    beforeDelete = () => null,
    afterDelete = () => {},
} = {}) {
    const status = createMessageBox();
    const imageDetails = createImageDetails({canDownload});
    const element = el('div', {
        className: layoutClassName,
        attributes: {tabindex: '-1', 'aria-label': layoutLabel},
    });
    let currentImage = null;
    let deletePending = false;
    let quickTags = null;

    const tagList = createTagList({
        session,
        status,
        signal,
        onRefresh: () => reload(),
        onChange: (currentId, tags) => quickTags?.updateImage(currentId, tags),
    });
    quickTags = createQuickTagsView({
        status,
        signal,
        onTagAdded: (tagName) => tagList.addTag(tagName),
        onTagRemoved: (tagName) => tagList.removeTag(tagName),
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
    const deleteButton = hasAccessLevel(session?.getUser?.(), AccessLevel.MOD) ? createDeleteButton() : null;
    const modActions = deleteButton === null ? null : el('section', {
        className: 'mod-actions',
        children: [
            el('h2', {className: 'sidebar-title', children: 'Mod Actions'}),
            deleteButton,
        ],
    });
    const quickTagsToggle = createQuickTagsToggle({
        session,
        quickTags,
        layout: element,
        status,
        signal,
        defaultEnabled: defaultQuickTagsEnabled,
    });
    const sidebar = el('aside', {
        className: sidebarClassName,
        children: [
            sidebarLeading,
            el('h2', {className: 'sidebar-title', children: 'Tags'}),
            tagList.element,
            ...(ratingControl !== null ? [ratingControl.element] : []),
            quickTagsToggle,
            imageDetails.metaSection,
            ...(modActions !== null ? [modActions] : []),
        ],
    });
    const content = el('section', {
        className: contentClassName,
        children: [status, imageDetails.imageHolder],
    });
    element.append(sidebar, content, quickTags.element);

    const hotkeys = {...extraHotkeys};
    if (deleteButton !== null) {
        hotkeys.Delete = handleDeleteHotkey;
    }
    if (Object.keys(hotkeys).length > 0) {
        registerViewHotkeys(element, hotkeys);
    }
    queueMicrotask(() => {
        if (element.isConnected) {
            element.focus({preventScroll: true});
        }
    });
    refreshControls();

    const workspace = {
        element,
        sidebar,
        content,
        status,
        signal,
        imageDetails,
        tagList,
        quickTags,
        quickTagsToggle,
        ratingControl,
        deleteButton,
        modActions,
        getImage: () => currentImage,
        isDeleting: () => deletePending,
        applyImage,
        reload,
        deleteCurrentImage,
        refreshControls,
    };
    return workspace;

    function createDeleteButton() {
        const button = el('button', {
            className: 'button button--danger mod-action-delete',
            attributes: {type: 'button'},
            children: 'Delete image',
        });
        button.addEventListener('click', () => void deleteCurrentImage());
        return button;
    }

    /** Applies a freshly loaded image and enables/disables the workspace controls. */
    function applyImage(image) {
        currentImage = image;
        imageDetails.update(image);
        tagList.update(image);
        ratingControl?.update(image);
        refreshControls();
    }

    function refreshControls() {
        const deleteUnavailable = currentImage === null || deletePending || isDeleteUnavailable();
        if (deleteButton !== null) {
            deleteButton.disabled = deleteUnavailable;
            deleteButton.setAttribute('aria-disabled', String(deleteUnavailable));
        }
        onControlsChanged({image: currentImage, deleting: deletePending});
    }

    function reload() {
        return loadImage(workspace);
    }

    function handleDeleteHotkey(event) {
        if (shouldIgnoreHotkeyEvent(event)) {
            return;
        }
        if (event.key !== 'Delete' || deleteButton === null || currentImage === null) {
            return;
        }
        event.preventDefault();
        if (!event.repeat && !isHotkeyBlocked() && !deletePending) {
            void deleteCurrentImage();
        }
    }

    async function deleteCurrentImage() {
        const image = currentImage;
        if (image === null || deletePending || isDeleteUnavailable()) {
            return;
        }
        deletePending = true;
        if (clearStatusOnDelete) {
            clearMessage(status);
        }
        refreshControls();
        try {
            const context = await beforeDelete(image);
            await postJson(`${DELETE_URL}?id=${image.id}`);
            if (signal?.aborted) {
                return;
            }
            deletePending = false;
            await afterDelete(image, context, workspace);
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
