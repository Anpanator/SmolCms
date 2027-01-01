import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {attachHotkeyHandler, deferred, mockFetch, testUser, useFetch} from './mocks.js';
import {createImageTaggingWorkspace} from '../../public/js/imageTaggingWorkspace.js';

const IMAGE = {
    id: 7,
    status: 'accepted',
    uploadDate: '2026-10-19 10:30:00',
    uploader: 'Upload User',
    width: 100,
    height: 50,
    format: 'jpeg',
    fileSize: 1234,
    sampleSrc: '/api/image/sample?name=ab89c0d0ef.webp',
    downloadSrc: '/api/image/download?name=ab89c0d0ef.jpeg',
    tags: ['nature', 'sky'],
    rating: 'safe',
};

const MOD_SESSION = {getUser: () => testUser({accessLevel: 500})};

function pressKey(target, key, options = {}) {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
        ...options,
    });
    target.dispatchEvent(event);
    return event;
}

export function testWorkspaceRendersSharedSidebarOrderForModerators() {
    const workspace = createImageTaggingWorkspace({session: MOD_SESSION});
    workspace.applyImage(IMAGE);
    try {
        assertTrue(workspace.element.matches('.layout'));
        assertEqual(workspace.element.getAttribute('tabindex'), '-1');
        assertEqual(workspace.element.getAttribute('aria-label'), 'Image view');
        const sidebarChildren = [...workspace.sidebar.children];
        assertEqual(sidebarChildren[0].className, 'sidebar-title');
        assertEqual(sidebarChildren[0].textContent, 'Tags');
        assertTrue(sidebarChildren[1].classList.contains('tag-editor'));
        assertTrue(sidebarChildren[2].classList.contains('image-rating'));
        assertTrue(sidebarChildren[3].classList.contains('quick-tags-toggle'));
        assertTrue(sidebarChildren[4].classList.contains('image-meta-section'));
        assertTrue(sidebarChildren[5].classList.contains('mod-actions'));
        assertTrue(workspace.content.firstElementChild === workspace.status);
        assertTrue(workspace.content.lastElementChild === workspace.imageDetails.imageHolder);
        assertTrue(workspace.element.lastElementChild === workspace.quickTags.element);
    } finally {
        workspace.applyImage(null);
    }
}

export function testWorkspaceOmitsModerationAndRatingControlsForAnonymousVisitors() {
    const workspace = createImageTaggingWorkspace({session: {getUser: () => null}});
    try {
        assertEqual(workspace.modActions, null);
        assertEqual(workspace.deleteButton, null);
        assertEqual(workspace.ratingControl, null);
        assertEqual(workspace.quickTagsToggle, null);
        assertEqual(workspace.sidebar.querySelector('.mod-actions'), null);
        assertEqual(workspace.sidebar.querySelector('.image-rating'), null);
        assertEqual(workspace.sidebar.querySelector('.tag-add-row'), null);
    } finally {
        workspace.applyImage(null);
    }
}

export async function testWorkspaceReloadInvokesTheImageSourceCallback() {
    const calls = [];
    const workspace = createImageTaggingWorkspace({
        session: MOD_SESSION,
        loadImage: (sourceWorkspace) => {
            calls.push(sourceWorkspace);
        },
    });
    try {
        assertEqual(calls.length, 0, 'creating the workspace must not eagerly load an image');
        await workspace.reload();
        assertEqual(calls.length, 1);
        assertTrue(calls[0] === workspace, 'the load callback should receive the workspace');
    } finally {
        workspace.applyImage(null);
    }
}

export async function testWorkspaceDeleteLifecycleRunsCallbacksAndDeleteRequestInOrder() {
    const events = [];
    let afterDeleteArgs = null;
    const fetchMock = mockFetch((url, options) => {
        events.push(`fetch:${options.method}:${url}`);
        return {status: 204, body: null};
    });
    const restoreFetch = useFetch(fetchMock);
    let workspace = null;
    workspace = createImageTaggingWorkspace({
        session: MOD_SESSION,
        beforeDelete: (image) => {
            events.push(`before:${image.id}`);
            return 3;
        },
        afterDelete: (image, context, sourceWorkspace) => {
            afterDeleteArgs = {image, context, sourceWorkspace};
            events.push(`after:${image.id}:${context}`);
        },
    });
    try {
        workspace.applyImage(IMAGE);
        await workspace.deleteCurrentImage();
        assertEqual(JSON.stringify(events), JSON.stringify([
            'before:7',
            'fetch:POST:/api/image/delete?id=7',
            'after:7:3',
        ]));
        assertTrue(afterDeleteArgs.sourceWorkspace === workspace);
        assertTrue(afterDeleteArgs.image === IMAGE);
        assertEqual(workspace.getImage(), IMAGE, 'post-delete behavior owns clearing or replacing the image');
    } finally {
        restoreFetch();
        workspace.applyImage(null);
    }
}

export async function testWorkspaceDeleteFailureShowsMessageAndReenablesControls() {
    const fetchMock = mockFetch(() => ({status: 500, body: null}));
    const restoreFetch = useFetch(fetchMock);
    let afterDeleteCalled = false;
    const workspace = createImageTaggingWorkspace({
        session: MOD_SESSION,
        afterDelete: () => {
            afterDeleteCalled = true;
        },
    });
    try {
        workspace.applyImage(IMAGE);
        await workspace.deleteCurrentImage();
        assertFalse(afterDeleteCalled, 'a failed delete must not invoke post-delete behavior');
        assertTrue(workspace.status.textContent.includes('went wrong'));
        assertFalse(workspace.deleteButton.disabled, 'a failed delete should re-enable the delete button');
        assertEqual(workspace.deleteButton.getAttribute('aria-disabled'), 'false');
        assertEqual(workspace.getImage(), IMAGE);
    } finally {
        restoreFetch();
        workspace.applyImage(null);
    }
}

export async function testWorkspaceDeleteDisablesRepeatedActionsWhilePending() {
    const pendingDelete = deferred();
    const fetchMock = mockFetch(() => pendingDelete.promise);
    const restoreFetch = useFetch(fetchMock);
    const workspace = createImageTaggingWorkspace({
        session: MOD_SESSION,
        clearStatusOnDelete: true,
    });
    const hotkeys = attachHotkeyHandler(workspace.element);
    try {
        workspace.applyImage(IMAGE);
        workspace.status.textContent = 'old message';
        workspace.status.hidden = false;
        workspace.deleteButton.click();
        await settle();
        assertTrue(workspace.status.hidden, 'clearing status on delete should hide the previous message');
        assertTrue(workspace.deleteButton.disabled, 'repeated deletion should be disabled while pending');
        assertEqual(workspace.deleteButton.getAttribute('aria-disabled'), 'true');

        workspace.deleteButton.click();
        await workspace.deleteCurrentImage();
        pressKey(workspace.element, 'Delete');
        await settle();
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/image/delete?id=7').length, 1,
            'pending deletion must ignore repeated actions');

        pendingDelete.resolve({status: 204, body: null});
        await settle();
        assertFalse(workspace.deleteButton.disabled, 'the delete button should re-enable after the request settles');
        assertEqual(workspace.deleteButton.getAttribute('aria-disabled'), 'false');
    } finally {
        pendingDelete.resolve({status: 204, body: null});
        hotkeys.destroy();
        restoreFetch();
        workspace.applyImage(null);
    }
}

export async function testWorkspaceDeleteHotkeyIsBlockedByViewStateAndRepeatGuard() {
    const fetchMock = mockFetch(() => ({status: 204, body: null}));
    const restoreFetch = useFetch(fetchMock);
    let blocked = true;
    const workspace = createImageTaggingWorkspace({
        session: MOD_SESSION,
        isHotkeyBlocked: () => blocked,
    });
    const hotkeys = attachHotkeyHandler(workspace.element);
    try {
        workspace.applyImage(IMAGE);
        assertTrue(pressKey(workspace.element, 'Delete').defaultPrevented,
            'Delete should still suppress native handling while blocked');
        assertEqual(fetchMock.calls.length, 0, 'a blocked Delete hotkey must not delete');
        assertTrue(pressKey(workspace.element, 'Delete', {repeat: true}).defaultPrevented);
        blocked = false;
        assertTrue(pressKey(workspace.element, 'Delete', {repeat: true}).defaultPrevented);
        assertEqual(fetchMock.calls.length, 0, 'a repeated Delete hotkey must not delete');
        pressKey(workspace.element, 'Delete');
        await settle();
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/image/delete?id=7').length, 1);
    } finally {
        hotkeys.destroy();
        restoreFetch();
        workspace.applyImage(null);
    }
}

export async function testWorkspaceDeleteHotkeyRequiresModeratorAndLoadedImage() {
    const fetchMock = mockFetch(() => ({status: 204, body: null}));
    const restoreFetch = useFetch(fetchMock);
    try {
        for (const [label, session, image] of [
            ['anonymous', {getUser: () => null}, IMAGE],
            ['moderator without image', MOD_SESSION, null],
        ]) {
            const workspace = createImageTaggingWorkspace({session});
            const hotkeys = attachHotkeyHandler(workspace.element);
            try {
                workspace.applyImage(image);
                const event = pressKey(workspace.element, 'Delete');
                await settle();
                assertFalse(event.defaultPrevented, `${label} must not handle Delete`);
                assertEqual(fetchMock.calls.length, 0, `${label} must not trigger deletion`);
            } finally {
                hotkeys.destroy();
                workspace.applyImage(null);
            }
        }
    } finally {
        restoreFetch();
    }
}

export async function testWorkspaceTagRefreshUsesTheImageSourceCallback() {
    const fetchMock = mockFetch((url, options) => (
        url === '/api/image/tags/remove' && options.method === 'POST'
            ? {status: 404, body: null}
            : {status: 200, body: null}
    ));
    const restoreFetch = useFetch(fetchMock);
    let reloads = 0;
    const workspace = createImageTaggingWorkspace({
        session: {getUser: () => testUser()},
        loadImage: (sourceWorkspace) => {
            assertTrue(sourceWorkspace === workspace);
            reloads++;
        },
    });
    try {
        workspace.applyImage(IMAGE);
        workspace.tagList.element.querySelector('.tag-remove-button[data-tag-name="nature"]').click();
        document.querySelector('.modal-backdrop .button--primary').click();
        await settle();
        assertEqual(reloads, 1, 'a missing tag attachment should refresh through the image source callback');
        assertTrue(workspace.status.textContent.includes('attachment was not found'));
    } finally {
        document.querySelector('.modal-backdrop .modal-cancel')?.click();
        restoreFetch();
        workspace.applyImage(null);
    }
}

export async function testWorkspaceFocusesItsPageForImmediateHotkeys() {
    const workspace = createImageTaggingWorkspace({session: MOD_SESSION});
    const fixture = document.getElementById('test-fixture');
    fixture.append(workspace.element);
    try {
        await settle();
        assertEqual(document.activeElement, workspace.element, 'the workspace should receive focus on navigation');
        assertEqual(workspace.element.getAttribute('tabindex'), '-1');
    } finally {
        workspace.element.remove();
        workspace.applyImage(null);
    }
}

export async function testWorkspaceControlsCallbackReportsImageAndDeleteState() {
    const states = [];
    const workspace = createImageTaggingWorkspace({
        session: MOD_SESSION,
        onControlsChanged: (state) => states.push(state),
    });
    try {
        assertEqual(states.at(-1).image, null);
        assertEqual(states.at(-1).deleting, false);
        workspace.applyImage(IMAGE);
        assertTrue(states.at(-1).image === IMAGE);
        assertEqual(states.at(-1).deleting, false);
    } finally {
        workspace.applyImage(null);
    }
}

export async function testImageAndTagmeViewsShareTheTaggingWorkspace() {
    const sharedSymbols = [
        'createTagList',
        'createQuickTagsView',
        'createImageRatingControl',
        'createImageDetails',
        'mod-action-delete',
    ];
    for (const relativePath of ['views/image.js', 'views/tagme.js']) {
        const source = await (await fetch(new URL(`../../public/js/${relativePath}`, import.meta.url))).text();
        assertTrue(
            source.includes("from '../imageTaggingWorkspace.js'"),
            `${relativePath} must use the shared image tagging workspace`,
        );
        for (const symbol of sharedSymbols) {
            assertFalse(
                source.includes(symbol),
                `${relativePath} must not duplicate shared workspace wiring (${symbol})`,
            );
        }
    }
}
