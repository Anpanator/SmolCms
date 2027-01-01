import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {attachHotkeyHandler, mockFetch, useFetch} from './mocks.js';
import {createReviewQueueDeniedView, createReviewQueueLayout} from '../../public/js/reviewQueueLayout.js';

function createLayout(overrides = {}) {
    return createReviewQueueLayout({
        title: 'Mod Queue',
        imagePanelLabel: 'Full-size image for review',
        selectLabel: 'Select image',
        queueUrl: '/api/review/queue',
        imageDetailUrl: (imageId) => `/api/image/detail?id=${imageId}`,
        actionUrl: (action, image) => `/api/review/${action}?id=${image.id}`,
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
        ...overrides,
    });
}

function pressKey(target, key) {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
    });
    target.dispatchEvent(event);
    return event;
}

export function testLayoutRendersSharedPageShellAndHotkeyLegend() {
    let cleanup = null;
    const layout = createLayout({
        onCleanup: (callback) => {
            cleanup = callback;
        },
    });
    assertTrue(typeof cleanup === 'function', 'the layout should register viewer teardown');
    cleanup();
    const {element} = layout;
    assertEqual(element.tagName, 'SECTION');
    assertTrue(element.classList.contains('review-page'));
    assertEqual(element.getAttribute('tabindex'), '0');
    assertEqual(element.getAttribute('aria-label'), 'Mod Queue');

    const workspace = element.querySelector('.review-workspace');
    assertTrue(workspace !== null, 'the layout should render the shared workspace');
    const imagePanel = workspace.querySelector('.review-image-panel');
    assertTrue(imagePanel !== null);
    assertEqual(imagePanel.getAttribute('aria-label'), 'Full-size image for review');
    assertTrue(imagePanel.firstElementChild === layout.imageViewer.element);
    assertTrue(
        imagePanel.querySelector('.image-processing')?.textContent.includes('Loading moderation queue…'),
        'the viewer should show the configured loading status',
    );

    const sidebar = workspace.querySelector('.review-sidebar');
    assertTrue(sidebar !== null);
    const sidebarChildren = [...sidebar.children];
    assertEqual(sidebarChildren.length, 6);
    assertEqual(sidebarChildren[0].className, 'review-title');
    assertEqual(sidebarChildren[0].textContent, 'Mod Queue');
    assertTrue(sidebarChildren[1] === layout.status);
    assertEqual(sidebarChildren[2].className, 'review-metadata-panel');
    assertEqual(sidebarChildren[2].querySelector('.review-panel-title')?.textContent, 'Image details');
    assertTrue(sidebarChildren[2].contains(layout.imageViewer.metadata));
    assertEqual(sidebarChildren[3].className, 'review-actions');
    assertEqual(
        [...sidebarChildren[3].children].map((button) => button.getAttribute('data-action')).join('|'),
        'approve|reject',
    );
    assertEqual(layout.actionButtons.approve.className, 'button button--primary');
    assertEqual(layout.actionButtons.reject.className, 'button button--danger');
    assertTrue(layout.actionButtons.approve.disabled);
    assertTrue(layout.actionButtons.reject.disabled);
    assertTrue(sidebarChildren[4].classList.contains('review-hotkeys'));
    assertEqual(sidebarChildren[4].getAttribute('aria-label'), 'Keyboard shortcuts');
    assertEqual(
        sidebarChildren[4].textContent,
        'Keyboard shortcuts: ← / ↑ previous · → / ↓ next · Enter approve · Delete / Backspace reject',
    );
    assertEqual(sidebarChildren[5].className, 'review-queue-panel');
    assertEqual(sidebarChildren[5].querySelector('.review-panel-title')?.textContent, 'Queue');
    assertTrue(sidebarChildren[5].contains(layout.queueList));
    assertEqual(layout.queueList.className, 'review-list');
    assertEqual(layout.queueList.textContent, 'Loading queue…');
}

export function testLayoutExposesQueueItemRenderer() {
    const layout = createLayout({selectLabel: 'Select deleted image'});
    const selectedCalls = [];
    const renderItem = (image, selectedImage) => layout.buildQueueItem(
        image,
        selectedImage,
        (imageId) => selectedCalls.push(imageId),
    );

    const item = renderItem({
        id: 7,
        thumbSrc: '/public/img/thumb/ab/ab89c0.avif',
        uploadDate: '2026-10-19 10:30:00',
        uploader: 'Upload User',
        uploaderId: 8,
    }, {id: 7});
    assertEqual(item.tagName, 'LI');
    assertEqual(item.className, 'review-item');
    assertEqual(item.getAttribute('data-image-id'), '7');
    const selectButton = item.querySelector('.review-select');
    assertTrue(selectButton !== null);
    assertEqual(selectButton.getAttribute('aria-pressed'), 'true');
    assertEqual(
        selectButton.getAttribute('aria-label'),
        'Select deleted image 7, uploaded by Upload User on 2026-10-19 10:30:00',
    );
    assertEqual(item.querySelector('img.review-thumb')?.getAttribute('src'), '/public/img/thumb/ab/ab89c0.avif');
    assertEqual(item.querySelector('.review-date')?.textContent, '2026-10-19 10:30:00');
    assertEqual(item.querySelector('.review-uploader')?.getAttribute('href'), '/user?id=8');
    assertTrue(item.querySelector('.review-uploader').classList.contains('user-profile-link'));
    assertTrue(selectButton.querySelector('a') === null, 'profile links must stay outside the selection button');
    selectButton.dispatchEvent(new MouseEvent('click', {bubbles: true}));
    assertEqual(JSON.stringify(selectedCalls), JSON.stringify([7]));

    const fallbackItem = renderItem({
        id: 3,
        thumbSrc: null,
        uploaderId: 'javascript:alert(1)',
    }, null);
    const fallbackButton = fallbackItem.querySelector('.review-select');
    assertEqual(fallbackButton.getAttribute('aria-pressed'), 'false');
    assertEqual(
        fallbackButton.getAttribute('aria-label'),
        'Select deleted image 3, uploaded by Unknown uploader',
    );
    const emptyThumb = fallbackItem.querySelector('.review-thumb--empty');
    assertTrue(emptyThumb !== null);
    assertEqual(emptyThumb.getAttribute('aria-hidden'), 'true');
    assertEqual(emptyThumb.textContent, 'No preview');
    assertTrue(fallbackItem.querySelector('.review-uploader').tagName === 'SPAN');
    assertEqual(fallbackItem.querySelector('.review-uploader').textContent, 'Unknown uploader');
    assertEqual(fallbackItem.querySelector('.review-date').textContent, '');
}

export async function testLayoutLoadsAndPostsThroughUrlBuilders() {
    const images = [
        {
            id: 7,
            thumbSrc: '/public/img/thumb/ab/ab89c0.avif',
            uploadDate: '2026-10-19 10:30:00',
            uploader: 'Upload User',
            uploaderId: 8,
        },
        {id: 3, thumbSrc: null, uploadDate: '2026-10-18 09:00:00', uploader: 'Other User', uploaderId: 9},
    ];
    const fetchMock = mockFetch((url, options = {}) => {
        if (url === '/api/review/queue') {
            return {status: 200, body: {images}};
        }
        if (url === '/api/image/detail?id=7') {
            return {
                status: 200,
                body: {
                    image: {
                        id: 7,
                        uploadDate: '2026-10-19 10:30:00',
                        uploader: 'Upload User',
                        uploaderId: 8,
                        width: 1920,
                        height: 1080,
                        format: 'WEBP',
                        fileSize: 1234567,
                        downloadSrc: '/api/image/download?name=ab89c0d0ef.webp',
                    },
                },
            };
        }
        if (url === '/api/review/approve?id=7' && options.method === 'POST') {
            return {status: 204, body: null};
        }
        return {status: 200, body: null};
    });
    const restoreFetch = useFetch(fetchMock);
    try {
        const layout = createLayout();
        await layout.load();
        await settle();
        assertEqual(fetchMock.calls[0].url, '/api/review/queue');
        assertEqual(fetchMock.calls[0].options.method, 'GET');
        assertTrue(fetchMock.calls.some((call) => call.url === '/api/image/detail?id=7'));
        assertEqual(layout.queueList.querySelectorAll('.review-item').length, 2);
        assertEqual(layout.queueList.querySelector('.review-select[aria-pressed="true"]')?.getAttribute('data-image-id'), '7');
        assertEqual(layout.imageViewer.element.querySelector('.review-image')?.getAttribute('src'),
            '/api/image/download?name=ab89c0d0ef.webp');
        assertFalse(layout.actionButtons.approve.disabled);
        assertFalse(layout.actionButtons.reject.disabled);

        layout.actionButtons.approve.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await settle();
        const actionCall = fetchMock.calls.find((call) => call.url.startsWith('/api/review/approve'));
        assertEqual(actionCall?.url, '/api/review/approve?id=7');
        assertEqual(actionCall?.options.method, 'POST');
        assertEqual(layout.queueList.querySelectorAll('.review-item').length, 1);
        const message = layout.element.querySelector('.form-message');
        assertTrue(message !== null && !message.hidden);
        assertEqual(message.textContent, 'Image #7 approved.');
        assertTrue(message.classList.contains('form-message--success'));
    } finally {
        restoreFetch();
    }
}

export async function testLayoutSupportsExtraActionsBlockingAndConfirmation() {
    let blocked = false;
    let forcedDisabled = false;
    const extraClicks = [];
    const confirmed = [];
    const fetchMock = mockFetch((url) => {
        if (url === '/api/review/queue') {
            return {
                status: 200,
                body: {
                    images: [
                        {id: 7, thumbSrc: null, uploadDate: '2026-10-19 10:30:00', uploader: 'Upload User', uploaderId: 8},
                        {id: 3, thumbSrc: null, uploadDate: '2026-10-18 09:00:00', uploader: 'Other User', uploaderId: 9},
                    ],
                },
            };
        }
        if (url === '/api/image/detail?id=7') {
            return {
                status: 200,
                body: {
                    image: {
                        id: 7,
                        uploadDate: '2026-10-19 10:30:00',
                        uploader: 'Upload User',
                        uploaderId: 8,
                        downloadSrc: '/download/7',
                    },
                },
            };
        }
        if (url === '/api/review/approve?id=7') {
            return {status: 204, body: null};
        }
        return {status: 200, body: null};
    });
    const restoreFetch = useFetch(fetchMock);
    let layout = null;
    layout = createLayout({
        extraActions: [{
            name: 'delete-all',
            label: 'Delete All',
            onClick: (context) => extraClicks.push(context),
        }],
        isActionBlocked: () => blocked,
        isActionsForcedDisabled: () => forcedDisabled,
        confirmAction: async (action) => {
            confirmed.push(action);
            return action !== 'reject';
        },
    });
    const hotkeys = attachHotkeyHandler(layout.element);
    try {
        await layout.load();
        await settle();
        assertTrue(layout.actionButtons['delete-all'] !== undefined);
        assertEqual(layout.actionButtons['delete-all'].className, 'button button--danger');
        assertFalse(layout.actionButtons['delete-all'].disabled);

        blocked = true;
        layout.actionButtons.approve.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await settle();
        assertFalse(
            fetchMock.calls.some((call) => call.url.startsWith('/api/review/approve')),
            'a blocked action must not submit',
        );
        const blockedEnter = pressKey(layout.element, 'Enter');
        assertFalse(blockedEnter.defaultPrevented, 'blocked hotkeys must not be handled');
        layout.actionButtons['delete-all'].dispatchEvent(new MouseEvent('click', {bubbles: true}));
        assertEqual(extraClicks.length, 1);
        assertTrue(extraClicks[0] === layout, 'extra action handlers should receive the layout');

        forcedDisabled = true;
        layout.setActionsDisabled(false);
        assertTrue(layout.actionButtons.approve.disabled);
        assertTrue(layout.actionButtons.reject.disabled);
        assertTrue(layout.actionButtons['delete-all'].disabled);
        forcedDisabled = false;
        layout.setActionsDisabled(false);
        assertFalse(layout.actionButtons.approve.disabled);
        assertFalse(layout.actionButtons['delete-all'].disabled);

        blocked = false;
        layout.actionButtons.reject.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(JSON.stringify(confirmed), JSON.stringify(['reject']));
        assertEqual(layout.queueList.querySelectorAll('.review-item').length, 2, 'a canceled action keeps the queue');

        layout.actionButtons.approve.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(JSON.stringify(confirmed), JSON.stringify(['reject', 'approve']));
        assertTrue(fetchMock.calls.some((call) => call.url === '/api/review/approve?id=7'));
        assertEqual(layout.queueList.querySelectorAll('.review-item').length, 1);
    } finally {
        hotkeys.destroy();
        restoreFetch();
    }
}

export function testDeniedViewRequiresModAccess() {
    for (const user of [null, {accessLevel: 100}, {accessLevel: 400}]) {
        const deniedView = createReviewQueueDeniedView({
            session: {getUser: () => user},
            title: 'Mod Queue',
            message: 'You do not have permission to moderate images.',
        });
        assertTrue(deniedView !== null, 'non-moderators should receive the denied view');
        assertTrue(deniedView.classList.contains('review-denied-page'));
        assertEqual(deniedView.getAttribute('tabindex'), '-1');
        assertEqual(deniedView.querySelector('.page-title')?.textContent, 'Mod Queue');
        const denied = deniedView.querySelector('.review-denied');
        assertTrue(denied !== null);
        assertTrue(denied.textContent.includes('You do not have permission to moderate images.'));
    }
    for (const accessLevel of [500, 600]) {
        assertEqual(createReviewQueueDeniedView({
            session: {getUser: () => ({accessLevel})},
            title: 'Mod Queue',
            message: 'You do not have permission to moderate images.',
        }), null);
    }
}
