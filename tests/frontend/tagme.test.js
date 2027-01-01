import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {attachHotkeyHandler, deferred, mockFetch, testUser, useFetch} from './mocks.js';
import {createTagmeView} from '../../public/js/views/tagme.js';

const IMAGE = {
    id: 7,
    uploadDate: '2026-10-19 10:30:00',
    uploader: 'Upload User',
    width: 100,
    height: 50,
    format: 'jpeg',
    fileSize: 1234,
    sampleSrc: '/api/image/sample?name=ab89c0d0ef.webp',
    downloadSrc: '/api/image/download?name=ab89c0d0ef.jpeg',
    tags: ['nature', 'tagme'],
};

const MOD_SESSION = {getUser: () => testUser({accessLevel: 500})};
const QUICK_TAGS = {
    global: [
        {name: 'nature', category: 'General'},
        {name: 'sky', category: 'General'},
    ],
    userMostUsed: [],
    userRecent: [],
};

function quickTagsResponse() {
    return {status: 200, body: QUICK_TAGS};
}

async function createView(handler, session = {getUser: () => testUser()}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const navigateCalls = [];
    const view = createTagmeView({
        session,
        navigate: (path) => navigateCalls.push(path),
        query: new URLSearchParams(),
    });
    const hotkeyHandler = attachHotkeyHandler(view);
    await settle();
    return {
        view,
        fetchMock,
        navigateCalls,
        restore() {
            hotkeyHandler.destroy();
            restoreFetch();
        },
    };
}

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

export async function testTagmeRendersOneRandomImageAndSharedTagControls() {
    const {view, fetchMock, restore} = await createView((url) => url === '/api/tagme/random'
        ? {status: 200, body: {image: IMAGE}}
        : {status: 200, body: {global: [], userMostUsed: [], userRecent: []}}, {
        getUser: () => testUser(),
        getQuickTagsEnabled: () => false,
    });
    try {
        assertTrue(view.matches('.layout.tagme-layout'));
        assertEqual(view.querySelector('.tagme-toolbar .content-title')?.textContent, 'Tagme queue');
        assertEqual(view.querySelectorAll('.content img.image-view-image').length, 1);
        assertEqual(view.querySelector('.image-view-image')?.getAttribute('src'), IMAGE.sampleSrc);
        assertEqual(view.querySelectorAll('.tags-item').length, 2);
        assertTrue(view.querySelector('.tag-add-input') !== null, 'tagme should use the shared tag editor');
        assertTrue(view.querySelector('.tag-remove-button[data-tag-name="tagme"]') !== null);
        assertFalse(view.querySelector('.quick-tags-sidebar').hidden, 'quick tags should start visible in the tagme queue');
        assertEqual(view.querySelector('.quick-tags-toggle')?.textContent, 'Hide quick tags');
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tagme/random').length, 1);
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tags/quick').length, 1);
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/session/quick-tags').length, 0,
            'showing quick tags by default should not change the session preference');
        const imageRequest = fetchMock.calls.find((call) => call.url === '/api/tagme/random');
        assertEqual(imageRequest.options.method, 'GET');
    } finally {
        restore();
    }
}

export async function testTagmeQuickTagButtonsFollowEachNewImageWithoutReloadingLists() {
    let imageNumber = 0;
    let quickTagsEnabled = false;
    const session = {
        getUser: () => testUser(),
        getQuickTagsEnabled: () => quickTagsEnabled,
        setQuickTagsEnabled: (enabled) => { quickTagsEnabled = enabled; },
    };
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            imageNumber++;
            return {status: 200, body: {image: {
                ...IMAGE,
                id: imageNumber,
                sampleSrc: `/sample-${imageNumber}.webp`,
                tags: imageNumber === 1 ? ['nature', 'tagme'] : ['sky', 'tagme'],
            }}};
        }
        if (url === '/api/session/quick-tags' && options.method === 'POST') {
            return {status: 200, body: {quickTagsEnabled: JSON.parse(options.body).enabled}};
        }
        if (url === '/api/tags/quick') {
            return {status: 200, body: {
                global: [
                    {name: 'nature', category: 'General'},
                    {name: 'sky', category: 'General'},
                ],
                userMostUsed: [],
                userRecent: [],
            }};
        }
        return {status: 200, body: null};
    }, session);
    try {
        const quickTags = view.querySelector('.quick-tags-sidebar');
        assertFalse(quickTags.hidden);
        assertEqual(view.querySelector('.quick-tags-toggle')?.textContent, 'Hide quick tags');
        assertEqual(quickTags.querySelector('.quick-tag-button[data-tag-name="nature"]')?.getAttribute('aria-pressed'), 'true');
        assertEqual(quickTags.querySelector('.quick-tag-button[data-tag-name="sky"]')?.getAttribute('aria-pressed'), 'false');

        view.querySelector('.tagme-next-button').click();
        await settle();

        assertEqual(view.querySelector('.image-view-image')?.getAttribute('src'), '/sample-2.webp');
        assertEqual(quickTags.querySelector('.quick-tag-button[data-tag-name="nature"]')?.getAttribute('aria-pressed'), 'false');
        assertEqual(quickTags.querySelector('.quick-tag-button[data-tag-name="sky"]')?.getAttribute('aria-pressed'), 'true');
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tags/quick').length, 1,
            'switching images should update active tags without refetching the lists');
    } finally {
        restore();
    }
}

export async function testTagmeNextButtonRefetchesAndRendersTheNewImage() {
    let requestNumber = 0;
    const {view, fetchMock, restore} = await createView((url) => {
        if (url === '/api/tags/quick') {
            return {status: 200, body: {global: [], userMostUsed: [], userRecent: []}};
        }
        requestNumber++;
        const image = {...IMAGE, id: requestNumber, sampleSrc: `/sample-${requestNumber}.webp`, uploader: `User ${requestNumber}`};
        return {status: 200, body: {image}};
    });
    try {
        const nextButton = view.querySelector('.tagme-next-button');
        assertTrue(!nextButton.disabled, 'the next-image button should be usable after the initial request');
        nextButton.click();
        await settle();

        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tagme/random').length, 2);
        assertEqual(view.querySelector('.image-view-image')?.getAttribute('src'), '/sample-2.webp');
        assertTrue(view.querySelector('.image-meta').textContent.includes('User 2'));
        assertEqual(view.querySelector('.tags-item')?.getAttribute('data-tag-name'), 'nature');
    } finally {
        restore();
    }
}

export async function testTagmeRefetchHandlesAnEmptyQueueWithFriendlyNotice() {
    let requestNumber = 0;
    const {view, fetchMock, restore} = await createView(() => {
        requestNumber++;
        return requestNumber === 1
            ? {status: 200, body: {image: IMAGE}}
            : {status: 404, body: null};
    });
    try {
        view.querySelector('.tagme-next-button').click();
        await settle();

        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tagme/random').length, 2);
        assertEqual(view.querySelector('.image-view-image'), null, 'the previous image should clear when the queue is empty');
        const message = view.querySelector('.form-message:not([hidden])');
        assertTrue(message.textContent.includes('No images are waiting for tags right now'));
        assertTrue(message.classList.contains('form-message--info'));
        assertTrue(!view.querySelector('.tagme-next-button').disabled, 'the queue can be retried after a 404');
    } finally {
        restore();
    }
}

export async function testTagmeInitial404ShowsFriendlyNotice() {
    const {view, restore} = await createView(() => ({status: 404, body: null}));
    try {
        assertTrue(view.querySelector('.form-message:not([hidden])').textContent.includes('Try again later'));
        assertEqual(view.querySelector('.image-view-image'), null);
        assertEqual(view.querySelectorAll('.tags-item').length, 0);
    } finally {
        restore();
    }
}

export async function testTagmeModActionsOnlyVisibleFromModLevel() {
    for (const [label, session] of [
        ['anonymous', {getUser: () => null}],
        ['novice', {getUser: () => testUser()}],
        ['fellow', {getUser: () => testUser({accessLevel: 200})}],
        ['wizard', {getUser: () => testUser({accessLevel: 400})}],
    ]) {
        const {view, restore} = await createView((url) => (
            url === '/api/tagme/random' ? {status: 200, body: {image: IMAGE}} : quickTagsResponse()
        ), session);
        try {
            assertEqual(view.querySelector('.mod-actions'), null, `${label} users should not see the mod actions section`);
        } finally {
            restore();
        }
    }
}

export async function testTagmeShowsModActionsSectionWithDeleteForMods() {
    const {view, fetchMock, restore} = await createView((url) => (
        url === '/api/tagme/random' ? {status: 200, body: {image: IMAGE}} : quickTagsResponse()
    ), MOD_SESSION);
    try {
        const sidebar = view.querySelector('.sidebar');
        const section = sidebar.querySelector('.mod-actions');
        assertTrue(section !== null, 'mods should see the mod actions section');
        assertEqual(section.querySelector('.sidebar-title')?.textContent, 'Mod Actions');
        assertTrue(
            (view.querySelector('.image-meta-section').compareDocumentPosition(section) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
            'the mod actions section should follow the metadata section',
        );

        const deleteButton = section.querySelector('.mod-action-delete');
        assertTrue(deleteButton !== null, 'the mod actions section should contain a delete button');
        assertEqual(deleteButton.textContent, 'Delete image');
        assertFalse(deleteButton.disabled, 'a loaded image should enable the delete button');
        assertTrue(deleteButton.matches('.button--danger'), 'the delete button should use the danger style');
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tagme/random').length, 1);
    } finally {
        restore();
    }
}

export async function testTagmeDeleteSendsRequestImmediatelyAndLoadsNextImage() {
    let requestNumber = 0;
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            requestNumber++;
            return {status: 200, body: {image: {
                ...IMAGE,
                id: requestNumber === 1 ? 7 : 8,
                sampleSrc: `/sample-${requestNumber}.webp`,
                uploader: `User ${requestNumber}`,
                tags: requestNumber === 1 ? ['nature', 'tagme'] : ['sky', 'tagme'],
                rating: requestNumber === 1 ? 'safe' : 'questionable',
            }}};
        }
        if (url === '/api/image/delete?id=7' && options.method === 'POST') {
            return {status: 204, body: null};
        }
        return quickTagsResponse();
    }, MOD_SESSION);
    try {
        const quickTags = view.querySelector('.quick-tags-sidebar');
        assertEqual(quickTags.querySelector('.quick-tag-button[data-tag-name="nature"]')?.getAttribute('aria-pressed'), 'true');
        assertEqual(quickTags.querySelector('.quick-tag-button[data-tag-name="sky"]')?.getAttribute('aria-pressed'), 'false');

        view.querySelector('.mod-action-delete').click();
        await settle();

        assertEqual(document.querySelector('.modal-backdrop'), null,
            'deleting an image must not ask for confirmation anymore');
        const deleteCall = fetchMock.calls.find((call) => call.url === '/api/image/delete?id=7');
        assertTrue(deleteCall !== undefined, 'deleting should send the delete request immediately');
        assertEqual(deleteCall.options.method, 'POST');
        const deleteIndex = fetchMock.calls.indexOf(deleteCall);
        const randomCalls = fetchMock.calls.filter((call) => call.url === '/api/tagme/random');
        assertEqual(randomCalls.length, 2, 'a successful delete should load the next random image');
        assertTrue(fetchMock.calls.indexOf(randomCalls[1]) > deleteIndex,
            'the next random image request should follow the delete request');
        assertEqual(view.querySelector('.image-view-image')?.getAttribute('src'), '/sample-2.webp');
        assertTrue(view.querySelector('.image-meta').textContent.includes('User 2'));
        assertEqual(view.querySelector('.tags-item')?.getAttribute('data-tag-name'), 'sky');
        assertEqual(quickTags.querySelector('.quick-tag-button[data-tag-name="nature"]')?.getAttribute('aria-pressed'), 'false');
        assertEqual(quickTags.querySelector('.quick-tag-button[data-tag-name="sky"]')?.getAttribute('aria-pressed'), 'true');
        assertFalse(view.querySelector('.mod-action-delete').disabled, 'the next image should allow deletion again');
    } finally {
        restore();
    }
}

export async function testTagmeDeleteShowsEmptyQueueNoticeWhenNoImagesRemain() {
    let requestNumber = 0;
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            requestNumber++;
            return requestNumber === 1
                ? {status: 200, body: {image: IMAGE}}
                : {status: 404, body: null};
        }
        if (url === '/api/image/delete?id=7' && options.method === 'POST') {
            return {status: 204, body: null};
        }
        return quickTagsResponse();
    }, MOD_SESSION);
    try {
        view.querySelector('.mod-action-delete').click();
        await settle();

        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tagme/random').length, 2);
        assertEqual(view.querySelector('.image-view-image'), null, 'the deleted image should clear when the queue is empty');
        assertEqual(view.querySelectorAll('.tags-item').length, 0);
        const message = view.querySelector('.form-message:not([hidden])');
        assertTrue(message.textContent.includes('No images are waiting for tags right now'));
        assertTrue(message.classList.contains('form-message--info'));
        assertTrue(view.querySelector('.quick-tag-button[data-tag-name="nature"]')?.disabled === true,
            'quick tags should disable when the queue empties');
        const deleteButton = view.querySelector('.mod-action-delete');
        assertTrue(deleteButton.disabled, 'deletion needs a loaded image');
        assertEqual(deleteButton.getAttribute('aria-disabled'), 'true');
        assertFalse(view.querySelector('.tagme-next-button').disabled, 'the queue can be retried after a 404');
    } finally {
        restore();
    }
}

export async function testTagmeDeleteFailureShowsStatusMessageAndKeepsCurrentImage() {
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            return {status: 200, body: {image: IMAGE}};
        }
        if (url === '/api/image/delete?id=7' && options.method === 'POST') {
            return {status: 500, body: null};
        }
        return quickTagsResponse();
    }, MOD_SESSION);
    try {
        view.querySelector('.mod-action-delete').click();
        await settle();

        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tagme/random').length, 1,
            'a failed deletion must not load another image');
        const message = view.querySelector('.form-message:not([hidden])');
        assertTrue(message !== null, 'a failed deletion should show the shared status message');
        assertTrue(message.textContent.includes('went wrong'));
        assertEqual(view.querySelector('.image-view-image')?.getAttribute('src'), IMAGE.sampleSrc);
        assertEqual(view.querySelectorAll('.tags-item').length, 2);
        const deleteButton = view.querySelector('.mod-action-delete');
        assertFalse(deleteButton.disabled, 'a failed deletion should re-enable the button');
        assertEqual(deleteButton.getAttribute('aria-disabled'), 'false');
    } finally {
        restore();
    }
}

export async function testTagmeDeleteDisablesRepeatedActionsWhilePending() {
    const pendingDelete = deferred();
    let randomRequests = 0;
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            randomRequests++;
            return randomRequests === 1
                ? {status: 200, body: {image: IMAGE}}
                : {status: 404, body: null};
        }
        if (url === '/api/image/delete?id=7' && options.method === 'POST') {
            return pendingDelete.promise;
        }
        return quickTagsResponse();
    }, MOD_SESSION);
    try {
        const deleteButton = view.querySelector('.mod-action-delete');
        deleteButton.click();
        await settle();
        assertTrue(deleteButton.disabled, 'repeated deletion should be disabled while pending');
        assertEqual(deleteButton.getAttribute('aria-disabled'), 'true');
        assertTrue(view.querySelector('.tagme-next-button').disabled, 'the next image should wait for deletion');

        deleteButton.click();
        pressKey(view, 'Delete');
        await settle();
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/image/delete?id=7').length, 1,
            'pending deletion must ignore repeated clicks and hotkeys');

        pendingDelete.resolve({status: 204, body: null});
        await settle();

        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tagme/random').length, 2);
        assertTrue(view.querySelector('.form-message:not([hidden])').textContent.includes('No images are waiting'));
        assertFalse(view.querySelector('.tagme-next-button').disabled);
    } finally {
        pendingDelete.resolve({status: 204, body: null});
        restore();
    }
}

export async function testTagmeDeleteHotkeySendsRequestWithoutConfirmation() {
    let randomRequests = 0;
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            randomRequests++;
            return {status: 200, body: {image: {
                ...IMAGE,
                id: 7,
                sampleSrc: `/sample-${randomRequests}.webp`,
            }}};
        }
        if (url === '/api/image/delete?id=7' && options.method === 'POST') {
            return {status: 204, body: null};
        }
        return quickTagsResponse();
    }, MOD_SESSION);
    try {
        assertTrue(pressKey(view, 'Delete').defaultPrevented, 'Delete should trigger the delete action');
        await settle();

        assertEqual(document.querySelector('.modal-backdrop'), null,
            'the Delete hotkey must not open a confirmation dialog');
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/image/delete?id=7').length, 1);
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/tagme/random').length, 2);
        assertEqual(view.querySelector('.image-view-image')?.getAttribute('src'), '/sample-2.webp');
    } finally {
        restore();
    }
}

export async function testTagmeDeleteHotkeyIgnoresRepeatsInputsModalsAndModifiers() {
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            return {status: 200, body: {image: IMAGE}};
        }
        if (url === '/api/image/delete?id=7' && options.method === 'POST') {
            return {status: 204, body: null};
        }
        return quickTagsResponse();
    }, MOD_SESSION);
    try {
        assertTrue(pressKey(view, 'Delete', {repeat: true}).defaultPrevented,
            'repeated Delete should still suppress native handling');
        assertEqual(fetchMock.calls.filter((call) => call.url.startsWith('/api/image/delete')).length, 0,
            'a repeated Delete event must not start a deletion');

        const inputEvent = pressKey(view.querySelector('.tag-add-input'), 'Delete');
        assertFalse(inputEvent.defaultPrevented, 'Delete in the tag input should keep normal input behavior');
        const editable = document.createElement('div');
        editable.contentEditable = 'true';
        view.append(editable);
        const editableEvent = pressKey(editable, 'Delete');
        assertFalse(editableEvent.defaultPrevented, 'Delete in contenteditable should keep normal behavior');
        editable.remove();

        pressKey(view, 'Delete', {ctrlKey: true});
        pressKey(view, 'Delete', {shiftKey: true});
        assertEqual(fetchMock.calls.filter((call) => call.url.startsWith('/api/image/delete')).length, 0,
            'typing targets and modified keys should not delete');

        const modal = document.createElement('div');
        modal.className = 'modal-backdrop';
        document.body.append(modal);
        try {
            const modalEvent = pressKey(view, 'Delete');
            assertFalse(modalEvent.defaultPrevented, 'Delete must not act while a modal is open');
        } finally {
            modal.remove();
        }
        assertEqual(fetchMock.calls.filter((call) => call.url.startsWith('/api/image/delete')).length, 0,
            'modals should block Delete');
    } finally {
        restore();
    }
}

export async function testTagmeDeleteHotkeyRequiresModeratorAndLoadedImage() {
    for (const [label, session, response] of [
        ['anonymous', {getUser: () => null}, {status: 200, body: {image: IMAGE}}],
        ['novice', {getUser: () => testUser()}, {status: 200, body: {image: IMAGE}}],
        ['moderator without a loaded image', MOD_SESSION, {status: 404, body: null}],
    ]) {
        const {view, fetchMock, restore} = await createView((url) => (
            url === '/api/tagme/random' ? response : quickTagsResponse()
        ), session);
        try {
            const event = pressKey(view, 'Delete');
            await settle();
            assertFalse(event.defaultPrevented, `${label} must not handle Delete`);
            assertEqual(fetchMock.calls.filter((call) => call.url.startsWith('/api/image/delete')).length, 0,
                `${label} must not trigger a deletion`);
        } finally {
            restore();
        }
    }
}

export async function testTagmeHidesRatingControlsForAnonymousUser() {
    const {view, restore} = await createView(() => ({status: 200, body: {image: {...IMAGE, rating: 'safe'}}}), {
        getUser: () => null,
    });
    try {
        assertEqual(view.querySelector('.image-rating'), null);
        assertEqual(view.querySelector('.image-rating-button'), null);
    } finally {
        restore();
    }
}

export async function testTagmeShowsRatingBelowTagsAndUpdatesCurrentImageRating() {
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            return {status: 200, body: {image: {...IMAGE, rating: 'safe'}}};
        }
        if (url === '/api/image/rating' && options.method === 'POST') {
            return {status: 200, body: {rating: 'questionable'}};
        }
        return quickTagsResponse();
    });
    try {
        const sidebar = view.querySelector('.sidebar');
        const rating = sidebar.querySelector('.image-rating');
        const tagEditor = sidebar.querySelector('.tag-editor');
        const toggle = sidebar.querySelector('.quick-tags-toggle');
        const metaSection = sidebar.querySelector('.image-meta-section');
        assertTrue(rating !== null, 'signed-in Tagme users should see the rating control');
        assertTrue(
            (tagEditor.compareDocumentPosition(rating) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
            'the rating control should sit directly below the tag list',
        );
        assertTrue(
            (rating.compareDocumentPosition(toggle) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
            'the rating control should precede the quick-tags toggle',
        );
        assertTrue(
            (rating.compareDocumentPosition(metaSection) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
            'the rating control should precede image metadata',
        );
        const safe = rating.querySelector('.image-rating-button[data-rating="safe"]');
        const questionable = rating.querySelector('.image-rating-button[data-rating="questionable"]');
        assertEqual(safe.getAttribute('aria-pressed'), 'true');

        questionable.click();
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/image/rating').length, 0);
        assertEqual(questionable.textContent, 'Confirm?');
        questionable.click();
        await settle();

        const post = fetchMock.calls.find((call) => call.url === '/api/image/rating');
        assertTrue(post !== undefined);
        assertEqual(post.options.method, 'POST');
        assertEqual(
            JSON.stringify(JSON.parse(post.options.body)),
            JSON.stringify({imageId: 7, rating: 'questionable'}),
        );
        assertEqual(questionable.getAttribute('aria-pressed'), 'true');
        assertEqual(safe.getAttribute('aria-pressed'), 'false');
        assertEqual(questionable.textContent, 'Questionable');
    } finally {
        restore();
    }
}

export async function testTagmeNextImageResetsArmedRatingAndTargetsNewImage() {
    let randomRequests = 0;
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            randomRequests++;
            return {
                status: 200,
                body: {image: {
                    ...IMAGE,
                    id: randomRequests === 1 ? 7 : 8,
                    sampleSrc: `/sample-${randomRequests}.webp`,
                    rating: randomRequests === 1 ? 'safe' : 'questionable',
                }},
            };
        }
        if (url === '/api/image/rating' && options.method === 'POST') {
            return {status: 200, body: {rating: JSON.parse(options.body).rating}};
        }
        return quickTagsResponse();
    });
    try {
        const ratings = () => [...view.querySelectorAll('.image-rating-button')];
        const button = (rating) => view.querySelector(`.image-rating-button[data-rating="${rating}"]`);
        const activeRatings = () => ratings()
            .filter((candidate) => candidate.getAttribute('aria-pressed') === 'true')
            .map((candidate) => candidate.dataset.rating);

        assertEqual(activeRatings().join('|'), 'safe');
        button('nudity').click();
        assertEqual(button('nudity').textContent, 'Confirm?');

        view.querySelector('.tagme-next-button').click();
        await settle();

        assertEqual(activeRatings().join('|'), 'questionable', 'the next image rating should be active');
        assertEqual(button('nudity').textContent, 'Nudity');
        assertFalse(button('nudity').classList.contains('image-rating-button--armed'));
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/image/rating').length, 0,
            'switching images must not submit the previous armed rating');

        button('hardcore').click();
        button('hardcore').click();
        await settle();

        const post = fetchMock.calls.find((call) => call.url === '/api/image/rating');
        assertTrue(post !== undefined);
        assertEqual(
            JSON.stringify(JSON.parse(post.options.body)),
            JSON.stringify({imageId: 8, rating: 'hardcore'}),
            'the confirmed rating should target the newly loaded image',
        );
        assertEqual(activeRatings().join('|'), 'hardcore');
        assertEqual(button('hardcore').textContent, 'Hardcore');
    } finally {
        restore();
    }
}

export async function testTagmeTagEditorIgnoresMetaTagSuggestions() {
    const {view, fetchMock, restore} = await createView((url) => {
        if (url === '/api/tagme/random') {
            return {status: 200, body: {image: IMAGE}};
        }
        if (url.startsWith('/api/tags/suggest')) {
            return {status: 200, body: {tags: ['rabbit'], metaTags: ['rating']}};
        }
        return quickTagsResponse();
    });
    try {
        const input = view.querySelector('.tag-add-input');
        input.value = 'ra';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        await new Promise((resolve) => setTimeout(resolve, 280));
        await settle();

        assertTrue(fetchMock.calls.some((call) => call.url === '/api/tags/suggest?q=ra'));
        const suggestions = view.querySelector('.tag-add-suggestions');
        const options = suggestions.querySelectorAll('[role="option"]');
        assertEqual(options.length, 1, 'the Tagme add-tags editor should only suggest regular tags');
        assertEqual(options[0].textContent, 'rabbit');
        assertEqual(suggestions.querySelector('[data-meta-tag]'), null);
    } finally {
        restore();
    }
}

export async function testTagmeFocusesItsPageForImmediateHotkeys() {
    const fetchMock = mockFetch((url) => (
        url === '/api/tagme/random' ? {status: 200, body: {image: IMAGE}} : quickTagsResponse()
    ));
    const restore = useFetch(fetchMock);
    const view = createTagmeView({session: {getUser: () => null}, query: new URLSearchParams()});
    const fixture = document.getElementById('test-fixture');
    fixture.append(view);
    try {
        await settle();
        assertEqual(document.activeElement, view, 'the tagme view should receive focus on navigation');
        assertEqual(view.getAttribute('tabindex'), '-1', 'the page should be programmatically focusable');
    } finally {
        view.remove();
        restore();
    }
}

export async function testTagmeStaleRatingResponseDoesNotOverrideNextImage() {
    const staleResponse = deferred();
    let randomRequests = 0;
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/tagme/random') {
            randomRequests++;
            return {
                status: 200,
                body: {image: {
                    ...IMAGE,
                    id: randomRequests === 1 ? 7 : 8,
                    sampleSrc: `/sample-${randomRequests}.webp`,
                    rating: randomRequests === 1 ? 'safe' : 'nudity',
                }},
            };
        }
        if (url === '/api/image/rating' && options.method === 'POST') {
            return staleResponse.promise;
        }
        return quickTagsResponse();
    });
    try {
        const hardcore = view.querySelector('.image-rating-button[data-rating="hardcore"]');
        hardcore.click();
        hardcore.click();
        await settle();
        assertEqual(fetchMock.calls.filter((call) => call.url === '/api/image/rating').length, 1);
        assertTrue(hardcore.classList.contains('image-rating-button--pending'));

        view.querySelector('.tagme-next-button').click();
        await settle();

        assertEqual(view.querySelector('.image-view-image')?.getAttribute('src'), '/sample-2.webp');
        assertEqual(view.querySelector('.image-rating-button[data-rating="nudity"]')?.getAttribute('aria-pressed'), 'true');
        assertEqual(hardcore.textContent, 'Hardcore');
        assertFalse(hardcore.classList.contains('image-rating-button--pending'));
        assertFalse(view.querySelector('.image-rating').classList.contains('image-rating--pending'));

        staleResponse.resolve({status: 200, body: {rating: 'hardcore'}});
        await settle();

        assertEqual(view.querySelector('.image-rating-button[data-rating="nudity"]')?.getAttribute('aria-pressed'), 'true',
            'a stale response must not replace the next image rating');
        assertEqual(hardcore.getAttribute('aria-pressed'), 'false');
        assertEqual(hardcore.textContent, 'Hardcore');
        assertTrue(view.querySelector('.form-message').hidden);
    } finally {
        staleResponse.resolve({status: 200, body: {rating: 'hardcore'}});
        restore();
    }
}
