/**
 * Shared review-queue page layout and queue item renderer for the Mod Queue
 * and Delete Queue views, built on createModerationQueue and imageViewer.
 * Importing this module has no side effects.
 */
import {get, postJson} from './api.js';
import {AccessLevel, hasAccessLevel} from './accessLevel.js';
import {el} from './dom.js';
import {clearMessage, createMessageBox, messageForStatus, showMessage} from './forms.js';
import {registerViewHotkeys} from './hotkeys.js';
import {createImageViewer} from './imageViewer.js';
import {createModerationQueue} from './moderationQueue.js';
import {userProfileHref} from './routes.js';

/**
 * Renders the denied page for non-moderators, or returns null when the
 * session has moderation access.
 *
 * @param {{session: *, title: string, message: string}} options
 * @returns {HTMLElement|null}
 */
export function createReviewQueueDeniedView({session, title, message}) {
    if (hasAccessLevel(session.getUser(), AccessLevel.MOD)) {
        return null;
    }
    return el('section', {
        className: 'page review-page review-denied-page',
        attributes: {tabindex: '-1'},
        children: [
            el('h1', {className: 'page-title', children: title}),
            el('p', {
                className: 'notice notice--warning review-denied',
                children: message,
            }),
        ],
    });
}

/**
 * @param {{
 *   title: string,
 *   imagePanelLabel: string,
 *   selectLabel?: string,
 *   queueUrl: string,
 *   imageDetailUrl: (imageId: *) => string,
 *   actionUrl: (action: string, image: object) => string,
 *   primaryAction: {name: string, label: string, successLabel?: string, className?: string},
 *   secondaryAction: {name: string, label: string, successLabel?: string, className?: string},
 *   hotkeyLegend: Array<{keys: string, text: string}>,
 *   messages?: {
 *     loading?: string,
 *     queueLoading?: string,
 *     queueLoadError?: string,
 *     viewerLoadError?: string,
 *     empty?: string,
 *   },
 *   extraActions?: Array<{name: string, label: string, className?: string, onClick?: (layout: object) => void}>,
 *   confirmAction?: (action: string, image: object) => Promise<boolean>|boolean,
 *   isActionBlocked?: () => boolean,
 *   isActionsForcedDisabled?: () => boolean,
 *   fetchQueue?: (options?: {signal?: AbortSignal|null}) => Promise<Array<*>>,
 *   fetchDetails?: (image: *, imageId: *, options?: {signal?: AbortSignal|null}) => Promise<object|null>,
 *   submitAction?: (action: string, image: *) => Promise<*>,
 *   shouldCacheDetails?: (details: object, image: *) => boolean,
 *   shouldUseCachedDetails?: (image: *, details: object) => boolean,
 *   shouldEvictDetails?: (image: *, remainingImages: Array<*>) => boolean,
 *   onCleanup?: (cleanup: () => void) => void,
 *   signal?: AbortSignal|null,
 * }} options
 * @returns {{
 *   element: HTMLElement,
 *   status: HTMLElement,
 *   imageViewer: *,
 *   queueList: HTMLUListElement,
 *   actionButtons: Record<string, HTMLButtonElement>,
 *   moderationQueue: *,
 *   buildQueueItem: (image: object, selectedImage: object|null, selectById: (id: *) => void) => HTMLLIElement,
 *   load: () => Promise<void>,
 *   setActionsDisabled: (disabled: boolean) => void,
 * }}
 */
export function createReviewQueueLayout({
    title,
    imagePanelLabel,
    selectLabel = 'Select image',
    queueUrl,
    imageDetailUrl,
    actionUrl,
    primaryAction,
    secondaryAction,
    hotkeyLegend = [],
    messages = {},
    extraActions = [],
    confirmAction = async () => true,
    isActionBlocked = () => false,
    isActionsForcedDisabled = () => false,
    fetchQueue = null,
    fetchDetails = null,
    submitAction = null,
    shouldCacheDetails = (details) => Boolean(details?.downloadSrc),
    shouldUseCachedDetails = () => true,
    shouldEvictDetails = () => true,
    onCleanup = () => {},
    signal = null,
} = {}) {
    const {
        loading: loadingMessage = 'Loading queue…',
        queueLoading: queueLoadingMessage = 'Loading queue…',
        queueLoadError = 'Could not load the queue.',
        viewerLoadError = 'The queue could not be loaded.',
        empty = 'No items are waiting.',
    } = messages;
    const status = createMessageBox();
    const imageViewer = createImageViewer();
    onCleanup(() => imageViewer.destroy());
    imageViewer.showStatus(loadingMessage);
    const queueList = el('ul', {
        className: 'review-list',
        children: el('li', {className: 'review-empty', children: queueLoadingMessage}),
    });
    const actionButtons = {};
    const primaryButton = createActionButton(primaryAction, 'button button--primary');
    const secondaryButton = createActionButton(secondaryAction, 'button button--danger');
    const extraButtons = extraActions.map((action) => createActionButton(
        action,
        action.className ?? 'button button--danger',
    ));

    const page = el('section', {
        className: 'review-page',
        attributes: {tabindex: '0', 'aria-label': title},
        children: el('div', {
            className: 'review-workspace',
            children: [
                el('section', {
                    className: 'review-image-panel',
                    attributes: {'aria-label': imagePanelLabel},
                    children: imageViewer.element,
                }),
                el('aside', {
                    className: 'review-sidebar',
                    children: [
                        el('h1', {className: 'review-title', children: title}),
                        status,
                        el('section', {
                            className: 'review-metadata-panel',
                            children: [
                                el('h2', {className: 'review-panel-title', children: 'Image details'}),
                                imageViewer.metadata,
                            ],
                        }),
                        el('div', {
                            className: 'review-actions',
                            children: [primaryButton, secondaryButton, ...extraButtons],
                        }),
                        createHotkeyLegend(hotkeyLegend),
                        el('section', {
                            className: 'review-queue-panel',
                            children: [
                                el('h2', {className: 'review-panel-title', children: 'Queue'}),
                                queueList,
                            ],
                        }),
                    ],
                }),
            ],
        }),
    });

    const moderationQueue = createModerationQueue({
        fetchQueue: fetchQueue ?? (async ({signal: requestSignal} = {}) => {
            const data = await get(queueUrl, {signal: requestSignal ?? signal});
            return Array.isArray(data?.images) ? data.images : [];
        }),
        fetchDetails: fetchDetails ?? (async (_image, imageId, {signal: requestSignal} = {}) => {
            const data = await get(imageDetailUrl(imageId), {signal: requestSignal ?? signal});
            return data?.image ?? null;
        }),
        submitAction: submitAction ?? ((action, image) => postJson(actionUrl(action, image))),
        primaryAction: primaryAction.name,
        secondaryAction: secondaryAction.name,
        getImageId: (image) => image?.id,
        renderQueue({items, selected, selectById}) {
            queueList.replaceChildren(...items.map((image) => buildQueueItem(image, selected, selectById)));
        },
        onQueueError(error) {
            showMessage(status, messageForStatus(error?.status ?? 0));
            queueList.replaceChildren(el('li', {
                className: 'review-empty',
                children: queueLoadError,
            }));
            imageViewer.showStatus(viewerLoadError);
        },
        onEmpty() {
            queueList.replaceChildren(el('li', {
                className: 'review-empty',
                children: empty,
            }));
            imageViewer.clear(empty);
        },
        onSelect(image) {
            for (const button of queueList.querySelectorAll('.review-select')) {
                const selected = button.getAttribute('data-image-id') === String(image.id);
                button.setAttribute('aria-pressed', selected ? 'true' : 'false');
            }
        },
        onDetailsLoading(image) {
            imageViewer.update(image, {status: 'Loading full-size image…'});
        },
        onDetailsLoaded(image, details) {
            imageViewer.update({...image, ...details});
        },
        onDetailsUnavailable(image) {
            imageViewer.update(image, {status: 'Full-size image details are unavailable.'});
        },
        onDetailsError(error) {
            imageViewer.showStatus('Full-size image could not be loaded.');
            showMessage(status, messageForStatus(error?.status ?? 0));
        },
        confirmAction,
        onClearStatus: () => clearMessage(status),
        onActionSuccess(action, image) {
            const actionConfig = action === primaryAction.name
                ? primaryAction
                : action === secondaryAction.name ? secondaryAction : null;
            const label = actionConfig?.successLabel ?? actionConfig?.label?.toLowerCase() ?? action;
            showMessage(status, `Image #${image.id} ${label}.`, 'success');
        },
        onActionError(error) {
            showMessage(status, messageForStatus(error?.status ?? 0));
        },
        setActionsDisabled: applyActionsDisabled,
        shouldCacheDetails,
        shouldUseCachedDetails,
        shouldEvictDetails,
        signal,
    });

    const layout = {
        element: page,
        status,
        imageViewer,
        queueList,
        actionButtons,
        moderationQueue,
        buildQueueItem,
        load: () => moderationQueue.load(),
        setActionsDisabled: applyActionsDisabled,
    };

    primaryButton.addEventListener('click', () => {
        if (!isActionBlocked()) {
            void moderationQueue.act(primaryAction.name);
        }
    });
    secondaryButton.addEventListener('click', () => {
        if (!isActionBlocked()) {
            void moderationQueue.act(secondaryAction.name);
        }
    });
    for (const [index, action] of extraActions.entries()) {
        extraButtons[index].addEventListener('click', () => action.onClick?.(layout));
    }
    registerViewHotkeys(page, {
        ArrowLeft: handleKeyboard,
        ArrowUp: handleKeyboard,
        ArrowRight: handleKeyboard,
        ArrowDown: handleKeyboard,
        Enter: handleKeyboard,
        Delete: handleKeyboard,
        Backspace: handleKeyboard,
    });
    return layout;

    function createActionButton(action, className) {
        const button = el('button', {
            className,
            attributes: {type: 'button', 'data-action': action.name, disabled: 'disabled'},
            children: action.label,
        });
        actionButtons[action.name] = button;
        return button;
    }

    function applyActionsDisabled(disabled) {
        const actionsDisabled = disabled || isActionsForcedDisabled();
        for (const button of Object.values(actionButtons)) {
            button.disabled = actionsDisabled;
        }
    }

    function handleKeyboard(event) {
        if (!isActionBlocked()) {
            moderationQueue.handleKeyboard(event);
        }
    }

    function buildQueueItem(image, selectedImage, selectById) {
        const uploader = image.uploader ?? 'Unknown uploader';
        const uploadDate = image.uploadDate ?? '';
        const uploaderHref = userProfileHref(image.uploaderId);
        const uploaderValue = uploaderHref === null
            ? el('span', {className: 'review-uploader', children: uploader})
            : el('a', {
                className: 'review-uploader user-profile-link',
                attributes: {href: uploaderHref},
                children: uploader,
            });
        const thumb = image.thumbSrc
            ? el('img', { className: 'review-thumb', attributes: { src: image.thumbSrc, alt: '' } })
            : el('span', {
                className: 'review-thumb review-thumb--empty',
                attributes: { 'aria-hidden': 'true' },
                children: 'No preview',
            });
        const selectButton = el('button', {
            className: 'review-select',
            attributes: {
                type: 'button',
                'data-image-id': image.id,
                'aria-pressed': image.id === selectedImage?.id ? 'true' : 'false',
                'aria-label': `${selectLabel} ${image.id}, uploaded by ${uploader}${uploadDate ? ` on ${uploadDate}` : ''}`,
            },
            children: [
                thumb,
                el('span', {
                    className: 'review-info',
                    children: el('span', {className: 'review-date', children: uploadDate}),
                }),
            ],
        });
        const item = el('li', {
            className: 'review-item',
            attributes: {'data-image-id': image.id},
            children: [selectButton, el('span', {className: 'review-info', children: uploaderValue})],
        });
        selectButton.addEventListener('click', () => selectById(image.id));
        return item;
    }
}

function createHotkeyLegend(entries) {
    return el('p', {
        className: 'review-hotkeys',
        attributes: {'aria-label': 'Keyboard shortcuts'},
        children: [
            'Keyboard shortcuts: ',
            ...entries.flatMap((entry, index) => [
                index === 0 ? null : ' · ',
                el('kbd', {children: entry.keys}),
                ` ${entry.text}`,
            ]),
        ],
    });
}
