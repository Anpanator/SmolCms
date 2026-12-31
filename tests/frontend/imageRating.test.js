import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {deferred, mockFetch, testUser, useFetch} from './mocks.js';
import {createMessageBox, messageForStatus} from '../../public/js/forms.js';
import {
    createImageRatingControl,
    createImageRatingFilterControl,
} from '../../public/js/imageRating.js';

const LOGGED_IN = {getUser: () => testUser()};
const LABELS = ['Safe', 'Questionable', 'Nudity', 'Hardcore'];

function setupControl({
    handler = () => ({status: 500, body: null}),
    session = LOGGED_IN,
    signal = null,
    onChange = () => {},
} = {}) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const status = createMessageBox();
    const control = createImageRatingControl({session, status, signal, onChange});
    return {
        control,
        status,
        fetchMock,
        restore() {
            restoreFetch();
        },
    };
}

function ratingButton(control, rating) {
    return control.element.querySelector(`.image-rating-button[data-rating="${rating}"]`);
}

function activeRatings(control) {
    return [...control.element.querySelectorAll('.image-rating-button[aria-pressed="true"]')]
        .map((button) => button.dataset.rating);
}

export function testImageRatingRendersButtonsAndHighlightsActiveOrNullRating(fixture) {
    const {control, fetchMock, restore} = setupControl();
    fixture.append(control.element);
    try {
        assertTrue(control.element.matches('.image-rating'));
        assertEqual(control.element.querySelector('.sidebar-title')?.textContent, 'Rating');
        const buttons = [...control.element.querySelectorAll('.image-rating-button')];
        assertEqual(buttons.map((button) => button.textContent).join('|'), LABELS.join('|'));
        assertTrue(buttons.every((button) => button.type === 'button'));
        assertTrue(buttons.every((button) => button.disabled), 'buttons should start disabled without an image');
        assertEqual(buttons.map((button) => button.getAttribute('aria-pressed')).join('|'), 'false|false|false|false');

        control.update({id: 7, rating: 'safe'});
        assertTrue(buttons.every((button) => !button.disabled));
        assertEqual(activeRatings(control).join('|'), 'safe');
        assertEqual(ratingButton(control, 'safe').getAttribute('aria-pressed'), 'true');
        assertTrue(ratingButton(control, 'safe').classList.contains('image-rating-button--active'));

        control.update({id: 8, rating: null});
        assertEqual(activeRatings(control).length, 0, 'null rating should have no active button');
        assertEqual(control.element.querySelectorAll('.image-rating-button--active').length, 0);

        control.update({id: 9, rating: 'nudity'});
        assertEqual(activeRatings(control).join('|'), 'nudity');

        control.update(null);
        assertTrue(buttons.every((button) => button.disabled), 'buttons should disable when the image clears');
        assertEqual(activeRatings(control).length, 0);
        assertEqual(fetchMock.calls.length, 0);
    } finally {
        restore();
    }
}

export async function testImageRatingFirstClickArmsAndSecondClickSubmits(fixture) {
    const changes = [];
    const {control, status, fetchMock, restore} = setupControl({
        handler: (url, options) => (
            url === '/api/image/rating' && options.method === 'POST'
                ? {status: 200, body: {rating: 'questionable'}}
                : {status: 500, body: null}
        ),
        onChange: (rating, imageId) => changes.push({rating, imageId}),
    });
    fixture.append(control.element);
    try {
        control.update({id: 7, rating: 'safe'});
        const questionable = ratingButton(control, 'questionable');
        const safe = ratingButton(control, 'safe');

        questionable.click();
        assertEqual(fetchMock.calls.length, 0, 'the first click must only arm the button');
        assertEqual(questionable.textContent, 'Confirm?');
        assertTrue(questionable.classList.contains('image-rating-button--armed'));
        assertEqual(questionable.getAttribute('aria-pressed'), 'false');
        assertEqual(activeRatings(control).join('|'), 'safe', 'the current active rating stays highlighted');
        assertEqual(safe.textContent, 'Safe');

        questionable.click();
        await settle();

        assertEqual(fetchMock.calls.length, 1);
        assertEqual(fetchMock.calls[0].url, '/api/image/rating');
        assertEqual(fetchMock.calls[0].options.method, 'POST');
        assertEqual(
            JSON.stringify(JSON.parse(fetchMock.calls[0].options.body)),
            JSON.stringify({imageId: 7, rating: 'questionable'}),
        );
        assertEqual(activeRatings(control).join('|'), 'questionable');
        assertEqual(questionable.textContent, 'Questionable');
        assertFalse(questionable.classList.contains('image-rating-button--armed'));
        assertFalse(questionable.classList.contains('image-rating-button--pending'));
        assertEqual(questionable.getAttribute('aria-pressed'), 'true');
        assertEqual(safe.getAttribute('aria-pressed'), 'false');
        assertEqual(control.element.getAttribute('aria-busy'), 'false');
        assertTrue(status.hidden);
        assertEqual(JSON.stringify(changes), JSON.stringify([{rating: 'questionable', imageId: 7}]));
    } finally {
        restore();
    }
}

export function testImageRatingReArmsCancelsAndResetsArmedState(fixture) {
    const {control, fetchMock, restore} = setupControl();
    fixture.append(control.element);
    try {
        control.update({id: 7, rating: 'safe'});
        const safe = ratingButton(control, 'safe');
        const questionable = ratingButton(control, 'questionable');
        const nudity = ratingButton(control, 'nudity');
        const hardcore = ratingButton(control, 'hardcore');

        questionable.click();
        assertEqual(questionable.textContent, 'Confirm?');
        nudity.click();
        assertEqual(questionable.textContent, 'Questionable');
        assertFalse(questionable.classList.contains('image-rating-button--armed'));
        assertEqual(nudity.textContent, 'Confirm?');
        assertTrue(nudity.classList.contains('image-rating-button--armed'));
        assertEqual(activeRatings(control).join('|'), 'safe');

        safe.click();
        assertEqual(nudity.textContent, 'Nudity');
        assertFalse(nudity.classList.contains('image-rating-button--armed'));
        assertEqual(safe.textContent, 'Safe');
        assertEqual(activeRatings(control).join('|'), 'safe');
        assertEqual(fetchMock.calls.length, 0, 'clicking the active rating must not prompt or call the API');

        hardcore.click();
        assertEqual(hardcore.textContent, 'Confirm?');
        hardcore.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        assertEqual(hardcore.textContent, 'Hardcore');
        assertFalse(hardcore.classList.contains('image-rating-button--armed'));

        hardcore.click();
        control.cancel();
        assertEqual(hardcore.textContent, 'Hardcore');
        assertFalse(hardcore.classList.contains('image-rating-button--armed'));

        hardcore.click();
        control.update({id: 7, rating: 'safe'});
        assertEqual(hardcore.textContent, 'Hardcore');
        assertFalse(hardcore.classList.contains('image-rating-button--armed'));
        assertEqual(activeRatings(control).join('|'), 'safe');
        assertEqual(fetchMock.calls.length, 0);
    } finally {
        restore();
    }
}

export async function testImageRatingFailureRestoresPriorStateAndShowsStatusError(fixture) {
    const {control, status, fetchMock, restore} = setupControl();
    fixture.append(control.element);
    try {
        control.update({id: 7, rating: 'safe'});
        const questionable = ratingButton(control, 'questionable');
        questionable.click();
        questionable.click();
        await settle();

        assertEqual(fetchMock.calls.length, 1);
        assertEqual(activeRatings(control).join('|'), 'safe', 'a failed change should keep the prior rating');
        assertEqual(questionable.textContent, 'Questionable');
        assertFalse(questionable.classList.contains('image-rating-button--armed'));
        assertFalse(questionable.classList.contains('image-rating-button--pending'));
        assertFalse(questionable.disabled);
        assertEqual(questionable.getAttribute('aria-disabled'), 'false');
        assertFalse(status.hidden);
        assertEqual(status.textContent, messageForStatus(500));
        assertTrue(status.classList.contains('form-message--error'));
    } finally {
        restore();
    }
}

export async function testImageRatingPreventsDuplicateActionsWhilePending(fixture) {
    const pendingResponse = deferred();
    const {control, fetchMock, restore} = setupControl({
        handler: (url, options) => (
            url === '/api/image/rating' && options.method === 'POST'
                ? pendingResponse.promise
                : {status: 500, body: null}
        ),
    });
    fixture.append(control.element);
    try {
        control.update({id: 7, rating: null});
        const safe = ratingButton(control, 'safe');
        const hardcore = ratingButton(control, 'hardcore');

        safe.click();
        safe.click();
        await settle();

        assertEqual(fetchMock.calls.length, 1);
        assertEqual(safe.textContent, 'Confirm?');
        assertTrue(safe.classList.contains('image-rating-button--pending'));
        assertTrue(control.element.classList.contains('image-rating--pending'));
        assertEqual(control.element.getAttribute('aria-busy'), 'true');
        for (const button of control.element.querySelectorAll('.image-rating-button')) {
            assertEqual(button.getAttribute('aria-disabled'), 'true');
        }

        safe.click();
        hardcore.click();
        safe.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        await settle();
        assertEqual(fetchMock.calls.length, 1, 'pending submissions must ignore clicks and Escape');
        assertEqual(hardcore.textContent, 'Hardcore');
        assertEqual(safe.textContent, 'Confirm?');

        pendingResponse.resolve({status: 200, body: {rating: 'safe'}});
        await settle();

        assertEqual(activeRatings(control).join('|'), 'safe');
        assertEqual(safe.textContent, 'Safe');
        assertFalse(safe.classList.contains('image-rating-button--pending'));
        assertEqual(control.element.getAttribute('aria-busy'), 'false');
        for (const button of control.element.querySelectorAll('.image-rating-button')) {
            assertEqual(button.getAttribute('aria-disabled'), 'false');
        }
    } finally {
        pendingResponse.resolve({status: 200, body: {rating: 'safe'}});
        restore();
    }
}

export async function testImageRatingIgnoresStaleResponsesAfterImageSwitch(fixture) {
    const oldResponse = deferred();
    const newResponse = deferred();
    let postCount = 0;
    const {control, status, fetchMock, restore} = setupControl({
        handler: (url, options) => {
            if (url !== '/api/image/rating' || options.method !== 'POST') {
                return {status: 500, body: null};
            }
            postCount++;
            return postCount === 1 ? oldResponse.promise : newResponse.promise;
        },
    });
    fixture.append(control.element);
    try {
        control.update({id: 7, rating: 'safe'});
        const hardcore = ratingButton(control, 'hardcore');
        hardcore.click();
        hardcore.click();
        await settle();
        assertEqual(fetchMock.calls.length, 1);
        assertTrue(hardcore.classList.contains('image-rating-button--pending'));

        control.update({id: 8, rating: 'questionable'});
        assertEqual(activeRatings(control).join('|'), 'questionable');
        assertEqual(hardcore.textContent, 'Hardcore');
        assertFalse(control.element.classList.contains('image-rating--pending'));
        assertEqual(control.element.getAttribute('aria-busy'), 'false');
        assertEqual(control.element.querySelectorAll('.image-rating-button--armed').length, 0);

        const nudity = ratingButton(control, 'nudity');
        nudity.click();
        nudity.click();
        await settle();
        assertEqual(fetchMock.calls.length, 2);
        assertEqual(
            JSON.stringify(JSON.parse(fetchMock.calls[1].options.body)),
            JSON.stringify({imageId: 8, rating: 'nudity'}),
        );
        assertTrue(nudity.classList.contains('image-rating-button--pending'));

        oldResponse.resolve({status: 200, body: {rating: 'hardcore'}});
        await settle();

        assertEqual(activeRatings(control).join('|'), 'questionable', 'a stale success must not change the new image rating');
        assertEqual(nudity.textContent, 'Confirm?', 'a stale response must not clear the new pending state');
        assertTrue(nudity.classList.contains('image-rating-button--pending'));
        assertTrue(status.hidden);

        newResponse.resolve({status: 200, body: {rating: 'nudity'}});
        await settle();

        assertEqual(activeRatings(control).join('|'), 'nudity');
        assertEqual(nudity.textContent, 'Nudity');
        assertFalse(nudity.classList.contains('image-rating-button--pending'));
    } finally {
        oldResponse.resolve({status: 200, body: {rating: 'hardcore'}});
        newResponse.resolve({status: 200, body: {rating: 'nudity'}});
        restore();
    }
}

export async function testImageRatingIgnoresStaleFailureAfterImageSwitch(fixture) {
    const staleResponse = deferred();
    const {control, status, fetchMock, restore} = setupControl({
        handler: (url, options) => (
            url === '/api/image/rating' && options.method === 'POST'
                ? staleResponse.promise
                : {status: 500, body: null}
        ),
    });
    fixture.append(control.element);
    try {
        control.update({id: 7, rating: 'safe'});
        const questionable = ratingButton(control, 'questionable');
        questionable.click();
        questionable.click();
        await settle();
        assertEqual(fetchMock.calls.length, 1);

        control.update({id: 8, rating: 'nudity'});
        staleResponse.resolve({status: 500, body: null});
        await settle();

        assertEqual(activeRatings(control).join('|'), 'nudity');
        assertEqual(questionable.textContent, 'Questionable');
        assertTrue(status.hidden, 'a stale failure must not show a status error');
        assertFalse(control.element.classList.contains('image-rating--pending'));
    } finally {
        staleResponse.resolve({status: 200, body: {rating: 'questionable'}});
        restore();
    }
}

export async function testImageRatingIgnoresResponseAfterViewAbort() {
    const pendingResponse = deferred();
    const controller = new AbortController();
    const {control, status, fetchMock, restore} = setupControl({
        signal: controller.signal,
        handler: (url, options) => (
            url === '/api/image/rating' && options.method === 'POST'
                ? pendingResponse.promise
                : {status: 500, body: null}
        ),
    });
    try {
        control.update({id: 7, rating: 'safe'});
        const questionable = ratingButton(control, 'questionable');
        questionable.click();
        questionable.click();
        await settle();
        assertEqual(fetchMock.calls.length, 1);

        controller.abort();
        pendingResponse.resolve({status: 200, body: {rating: 'questionable'}});
        await settle();

        assertEqual(activeRatings(control).join('|'), 'safe', 'an aborted view must not apply late responses');
        assertTrue(status.hidden);
    } finally {
        pendingResponse.resolve({status: 200, body: {rating: 'questionable'}});
        restore();
    }
}

export function testImageRatingFilterSharesControlMarkupAndHighlightsActiveValue(fixture) {
    const fetchMock = mockFetch(() => ({status: 500, body: null}));
    const restore = useFetch(fetchMock);
    const selected = [];
    const filter = createImageRatingFilterControl({
        activeRating: 'safe',
        onSelect: (rating) => selected.push(rating),
    });
    fixture.append(filter.element);
    try {
        assertTrue(filter.element.matches('.image-rating'));
        const heading = filter.element.querySelector('.sidebar-title');
        assertEqual(heading?.textContent, 'Rating');
        const group = filter.element.querySelector('.image-rating-buttons');
        assertEqual(group?.getAttribute('role'), 'group');
        assertEqual(group?.getAttribute('aria-labelledby'), heading?.id);
        const buttons = [...filter.element.querySelectorAll('.image-rating-button')];
        assertEqual(buttons.map((button) => button.dataset.rating).join('|'), 'safe|questionable|nudity|hardcore');
        assertEqual(buttons.map((button) => button.textContent).join('|'), LABELS.join('|'));
        assertTrue(buttons.every((button) => button.type === 'button'));
        assertTrue(buttons.every((button) => !button.disabled), 'filter buttons stay enabled without an image');
        assertEqual(activeRatings(filter).join('|'), 'safe');
        assertTrue(ratingButton(filter, 'safe').classList.contains('image-rating-button--active'));

        const imageControl = createImageRatingControl({session: LOGGED_IN});
        fixture.append(imageControl.element);
        imageControl.update({id: 7, rating: 'safe'});
        const imageGroup = imageControl.element.querySelector('.image-rating-buttons');
        const filterGroup = filter.element.querySelector('.image-rating-buttons');
        assertEqual(filterGroup.className, imageGroup.className);
        assertEqual(
            [...filterGroup.children].map((button) => button.className).join('|'),
            [...imageGroup.children].map((button) => button.className).join('|'),
            'quick filters should share the image rating button group classes',
        );

        filter.update('nudity');
        assertEqual(activeRatings(filter).join('|'), 'nudity');
        filter.update(null);
        assertEqual(activeRatings(filter).length, 0);
        filter.update('invalid');
        assertEqual(activeRatings(filter).length, 0);

        ratingButton(filter, 'hardcore').click();
        ratingButton(filter, 'questionable').click();
        assertEqual(JSON.stringify(selected), JSON.stringify(['hardcore', 'questionable']));
        assertEqual(fetchMock.calls.length, 0, 'quick filters must not submit ratings');
        assertEqual(ratingButton(filter, 'hardcore').textContent, 'Hardcore', 'filters never arm a confirmation label');
    } finally {
        restore();
    }
}

export function testImageRatingIsHiddenForAnonymousUsers() {
    for (const [label, session] of [
        ['missing session', undefined],
        ['empty session', {}],
        ['anonymous user', {getUser: () => null}],
    ]) {
        const control = createImageRatingControl({session});
        assertEqual(control, null, `${label} should not receive rating mutation controls`);
    }
    assertEqual(createImageRatingControl(), null);
}
