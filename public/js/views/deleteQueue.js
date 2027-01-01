/**
 * Delete Queue: moderation queue for images that moderators removed from the
 * regular collection. Deleted images stay in the database (and hidden) until a
 * moderator deletes them for real here; "Restore" makes an image visible again.
 *
 * The page reuses the Mod Queue layout and interactions. Importing this module
 * has no side effects.
 */
import {postJson} from '../api.js';
import {clearMessage, messageForStatus, showMessage} from '../forms.js';
import {createConfirmDialog} from '../modal.js';
import {createReviewQueueDeniedView, createReviewQueueLayout} from '../reviewQueueLayout.js';
import {RoutePath} from '../routes.js';

const TITLE = 'Delete Queue';
const QUEUE_URL = RoutePath.API_DELETE_QUEUE;
const IMAGE_DETAIL_URL = RoutePath.API_IMAGE_DETAIL;
const RESTORE_URL = RoutePath.API_DELETE_QUEUE_RESTORE;
const DELETE_URL = RoutePath.API_DELETE_QUEUE_DELETE;
const DELETE_ALL_URL = RoutePath.API_DELETE_QUEUE_DELETE_ALL;

export function createDeleteQueueView({session, signal = null, onCleanup = () => {}} = {}) {
    const deniedView = createReviewQueueDeniedView({
        session,
        title: TITLE,
        message: 'You do not have permission to manage deleted images.',
    });
    if (deniedView !== null) {
        return deniedView;
    }

    let deleteAllPending = false;
    let singleDeletePending = false;
    let layout = null;

    async function deleteAllQueued() {
        const queuedCount = layout.moderationQueue.getItems().length;
        if (deleteAllPending || queuedCount === 0) {
            return;
        }

        deleteAllPending = true;
        try {
            const dialog = createConfirmDialog({
                message: `Permanently delete ${queuedCount} queued image${queuedCount === 1 ? '' : 's'}? This cannot be undone.`,
                confirmLabel: 'Delete all permanently',
                cancelLabel: 'Cancel',
            });
            if (!(await dialog.result) || signal?.aborted) {
                return;
            }

            clearMessage(layout.status);
            layout.setActionsDisabled(true);
            const result = await postJson(DELETE_ALL_URL);
            await layout.moderationQueue.load();
            if (signal?.aborted) {
                return;
            }
            const deletedCount = Number.isSafeInteger(result?.deletedCount)
                ? result.deletedCount
                : queuedCount;
            showMessage(layout.status, deletedCount === 0
                ? 'No images were waiting for deletion.'
                : `${deletedCount} image${deletedCount === 1 ? '' : 's'} deleted permanently.`, 'success');
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showMessage(layout.status, messageForStatus(error?.status ?? 0));
            if ((error?.status ?? 0) !== 403) {
                await layout.moderationQueue.load();
            }
        } finally {
            deleteAllPending = false;
            if (!signal?.aborted) {
                layout.setActionsDisabled(layout.moderationQueue.getItems().length === 0);
            }
        }
    }

    layout = createReviewQueueLayout({
        title: TITLE,
        imagePanelLabel: 'Full-size deleted image',
        selectLabel: 'Select deleted image',
        queueUrl: QUEUE_URL,
        imageDetailUrl: (imageId) => `${IMAGE_DETAIL_URL}?id=${imageId}`,
        actionUrl: (action, image) => `${action === 'restore' ? RESTORE_URL : DELETE_URL}?id=${image.id}`,
        primaryAction: {name: 'restore', label: 'Restore', successLabel: 'restored'},
        secondaryAction: {name: 'delete', label: 'Delete permanently', successLabel: 'deleted permanently'},
        hotkeyLegend: [
            {keys: '← / ↑', text: 'previous'},
            {keys: '→ / ↓', text: 'next'},
            {keys: 'Enter', text: 'restore'},
            {keys: 'Delete / Backspace', text: 'delete permanently'},
        ],
        messages: {
            loading: 'Loading delete queue…',
            queueLoadError: 'Could not load the delete queue.',
            viewerLoadError: 'The delete queue could not be loaded.',
            empty: 'No images are waiting for deletion.',
        },
        extraActions: [{
            name: 'delete-all',
            label: 'Delete All',
            className: 'button button--danger',
            onClick: () => void deleteAllQueued(),
        }],
        confirmAction: async (action, image) => {
            if (action !== 'delete') {
                return true;
            }
            if (singleDeletePending) {
                return false;
            }
            singleDeletePending = true;
            try {
                const dialog = createConfirmDialog({
                    message: `Permanently delete image #${image.id}? This cannot be undone.`,
                    confirmLabel: 'Delete permanently',
                    cancelLabel: 'Cancel',
                });
                return await dialog.result;
            } finally {
                singleDeletePending = false;
            }
        },
        isActionBlocked: () => deleteAllPending || singleDeletePending,
        isActionsForcedDisabled: () => deleteAllPending,
        signal,
        onCleanup,
    });
    layout.load();
    return layout.element;
}
