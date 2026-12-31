import {assertEqual, assertTrue, settle} from './assert.js';
import {assertNoMarkup, mockFetch, testUser, useFetch} from './mocks.js';
import {createTagList} from '../../public/js/tagList.js';

function dispatchKey(input, key) {
    input.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
}

function wait(milliseconds) {
    return new Promise((resolve) => setTimeout(resolve, milliseconds));
}

export function testAnonymousTagListStaysReadOnly() {
    const list = createTagList({session: {getUser: () => null}});
    list.update({id: 7, tags: ['nature', 'sky']});

    assertEqual(list.element.querySelector('.tag-add-row'), null);
    assertEqual(list.element.querySelector('.tag-remove-button'), null);
    assertEqual(list.element.querySelectorAll('.tags-link').length, 2);
    assertEqual(list.element.querySelector('.tags-link[data-tag-name="nature"]')?.getAttribute('href'), '/?tags=nature');
}

export function testLoggedInTagListRendersSortedEditableTags(fixture) {
    const list = createTagList({session: {getUser: () => testUser()}});
    fixture.append(list.element);
    list.update({id: 7, tags: ['zebra', 'ant', 'zebra']});

    const tags = [...list.element.querySelectorAll('.tags-item')];
    assertEqual(tags.length, 2, 'tag names should be deduplicated');
    assertEqual(tags.map((item) => item.querySelector('.tags-link')?.textContent).join('|'), 'ant|zebra');
    assertTrue(tags[0].firstElementChild.matches('.tag-remove-button'), 'the remove icon should come before its tag link');
    assertEqual(list.element.querySelectorAll('.tag-remove-button').length, 2);
    assertTrue(!list.element.querySelector('.tag-add-submit').disabled, 'the Add button should be enabled after an image is set');
}

export function testTagListExposesLocalTagUpdatesForQuickTagControls() {
    const changes = [];
    const list = createTagList({
        session: {getUser: () => testUser()},
        onChange: (imageId, tags) => changes.push({imageId, tags}),
    });
    list.update({id: 7, tags: ['sky', 'nature']});

    assertEqual(list.getTags().join('|'), 'nature|sky');
    list.addTag('clouds');
    assertEqual(list.getTags().join('|'), 'clouds|nature|sky');
    assertEqual(list.element.querySelectorAll('.tags-item').length, 3);

    list.removeTag('nature');
    assertEqual(list.getTags().join('|'), 'clouds|sky');
    assertEqual(list.element.querySelectorAll('.tags-item').length, 2);
    assertEqual(changes.at(-1).imageId, 7);
    assertEqual(changes.at(-1).tags.join('|'), 'clouds|sky');
}

export function testHostileTagNamesRenderAsText(fixture) {
    const hostileTags = [
        '<script>window.__hostileTag = 1</script>',
        '<img src=x onerror="window.__hostileTag = 1">',
        '"><b>quoted</b> & \'single\'',
    ];
    const list = createTagList({session: {getUser: () => null}});
    fixture.append(list.element);
    list.update({id: 7, tags: hostileTags});

    const links = [...list.element.querySelectorAll('.tags-link')];
    assertEqual(links.length, hostileTags.length);
    assertEqual(
        links.map((link) => link.textContent).sort().join('\u0000'),
        [...hostileTags].sort().join('\u0000'),
        'hostile tag names should be rendered as their exact text',
    );
    for (const link of links) {
        const name = link.textContent;
        assertEqual(link.getAttribute('data-tag-name'), name);
        assertEqual(link.getAttribute('href'), `/?${new URLSearchParams({tags: name})}`);
        assertTrue(!link.getAttribute('href').includes('<'), 'tag hrefs should encode hostile characters');
    }
    assertNoMarkup(list.element);
    assertEqual(window.__hostileTag, undefined, 'hostile tag names must not execute scripts or handlers');
}

export async function testRemovingTagUsesTheSharedConfirmationDialog(fixture) {
    const fetchMock = mockFetch((url, options) => {
        if (url === '/api/image/tags/remove' && options.method === 'POST') {
            return {status: 200, body: null};
        }
        throw new Error(`unexpected request to ${url}`);
    });
    const restore = useFetch(fetchMock);
    const list = createTagList({session: {getUser: () => testUser()}});
    fixture.append(list.element);
    list.update({id: 7, tags: ['nature']});
    try {
        list.element.querySelector('.tag-remove-button').click();
        let dialog = document.querySelector('.modal-backdrop');
        assertTrue(dialog !== null, 'removing a tag should open the shared modal dialog');
        assertEqual(dialog.querySelector('.modal-message')?.textContent, 'Remove the tag "nature" from this image?');
        assertEqual(dialog.querySelector('.modal-cancel')?.textContent, 'Keep tag');
        assertEqual(dialog.querySelector('.button--primary')?.textContent, 'Remove tag');
        assertTrue(list.element.querySelector('.tag-remove-button').disabled, 'controls should be locked while confirmation is open');

        dialog.querySelector('.modal-cancel').click();
        await settle();
        assertEqual(fetchMock.calls.length, 0, 'cancel should not call the removal endpoint');
        assertEqual(list.element.querySelectorAll('.tags-item').length, 1);

        list.element.querySelector('.tag-remove-button').click();
        dialog = document.querySelector('.modal-backdrop');
        dialog.querySelector('.button--primary').click();
        await settle();
        assertEqual(fetchMock.calls.length, 1);
        assertEqual(JSON.parse(fetchMock.calls[0].options.body).tag, 'nature');
        assertEqual(list.element.querySelectorAll('.tags-item').length, 0);
    } finally {
        document.querySelector('.modal-backdrop .modal-cancel')?.click();
        restore();
    }
}

export async function testLoggedInTagListUsesSharedTagCompletion(fixture) {
    const fetchMock = mockFetch(() => ({status: 200, body: {tags: ['cat']}}));
    const restore = useFetch(fetchMock);
    const list = createTagList({session: {getUser: () => testUser()}});
    fixture.append(list.element);
    list.update({id: 7, tags: []});
    const input = list.element.querySelector('.tag-add-input');
    try {
        input.value = 'animals, ca';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        await wait(280);
        await settle();

        assertEqual(fetchMock.calls[0].url, '/api/tags/suggest?q=ca');
        assertEqual(list.element.querySelector('.search-suggestions [role="option"]')?.textContent, 'cat');
        dispatchKey(input, 'ArrowDown');
        dispatchKey(input, 'Enter');
        assertEqual(input.value, 'animals, cat, ');
        assertTrue(list.element.querySelector('.search-suggestions').hidden);
        assertEqual(fetchMock.calls.length, 1, 'choosing a completion should not submit the tag input');
    } finally {
        restore();
    }
}

export async function testTagEditorSuggestionsExcludeMetaTags(fixture) {
    const fetchMock = mockFetch((url) => {
        const query = new URL(url, 'http://localhost').searchParams.get('q');
        return query === 'ra'
            ? {status: 200, body: {tags: ['rabbit'], metaTags: ['rating']}}
            : {status: 200, body: {tags: [], metaTags: ['rating']}};
    });
    const restore = useFetch(fetchMock);
    const list = createTagList({session: {getUser: () => testUser()}});
    fixture.append(list.element);
    list.update({id: 7, tags: []});
    const input = list.element.querySelector('.tag-add-input');
    const suggestions = list.element.querySelector('.tag-add-suggestions');
    try {
        input.value = 'animals, ra';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        await wait(280);
        await settle();

        assertEqual(fetchMock.calls[0].url, '/api/tags/suggest?q=ra');
        const options = suggestions.querySelectorAll('[role="option"]');
        assertEqual(options.length, 1, 'the tag editor should ignore metaTags');
        assertEqual(options[0].textContent, 'rabbit');
        assertEqual(options[0].querySelector('strong')?.textContent, 'ra');
        assertEqual(suggestions.querySelector('[data-meta-tag]'), null);
        dispatchKey(input, 'ArrowDown');
        dispatchKey(input, 'Enter');
        assertEqual(input.value, 'animals, rabbit, ');

        input.value = 'rat';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        await wait(280);
        await settle();
        assertEqual(fetchMock.calls.at(-1).url, '/api/tags/suggest?q=rat');
        assertEqual(suggestions.querySelectorAll('[role="option"]').length, 0);
        assertTrue(suggestions.hidden, 'meta-only responses must not open the tag editor list');
    } finally {
        restore();
    }
}
