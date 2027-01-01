/**
 * Mod Queue: moderation queue for users with MOD access or higher.
 * The queue endpoint provides thumbnails; image details provide the full-size
 * download variant used for review. The server enforces the real access rules.
 * Importing this module has no side effects.
 */
import {createReviewQueueDeniedView, createReviewQueueLayout} from '../reviewQueueLayout.js';
import {RoutePath} from '../routes.js';

const TITLE = 'Mod Queue';
const QUEUE_URL = RoutePath.API_REVIEW_QUEUE;
const IMAGE_DETAIL_URL = RoutePath.API_IMAGE_DETAIL;
const APPROVE_URL = RoutePath.API_REVIEW_APPROVE;
const REJECT_URL = RoutePath.API_REVIEW_REJECT;

export function createReviewView({session, signal = null, onCleanup = () => {}}) {
    const deniedView = createReviewQueueDeniedView({
        session,
        title: TITLE,
        message: 'You do not have permission to moderate images.',
    });
    if (deniedView !== null) {
        return deniedView;
    }

    const layout = createReviewQueueLayout({
        title: TITLE,
        imagePanelLabel: 'Full-size image for review',
        selectLabel: 'Select image',
        queueUrl: QUEUE_URL,
        imageDetailUrl: (imageId) => `${IMAGE_DETAIL_URL}?id=${imageId}`,
        actionUrl: (action, image) => `${action === 'approve' ? APPROVE_URL : REJECT_URL}?id=${image.id}`,
        primaryAction: {name: 'approve', label: 'Approve', successLabel: 'approved'},
        secondaryAction: {name: 'reject', label: 'Reject', successLabel: 'rejected'},
        hotkeyLegend: [
            {keys: '← / ↑', text: 'previous'},
            {keys: '→ / ↓', text: 'next'},
            {keys: 'Enter', text: 'approve'},
            {keys: 'Delete / Backspace', text: 'reject'},
        ],
        messages: {
            loading: 'Loading moderation queue…',
            queueLoadError: 'Could not load the moderation queue.',
            viewerLoadError: 'The moderation queue could not be loaded.',
            empty: 'No images are waiting for moderation.',
        },
        signal,
        onCleanup,
    });
    layout.load();
    return layout.element;
}
