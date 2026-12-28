import {assertEqual, assertTrue, settle} from './assert.js';
import {
    assertInertAttributes,
    assertNoMarkup,
    deferred,
    mockFetch,
    sessionResponse,
    shareLinksResponse,
    submitForm,
    testUser,
    useFetch,
} from './mocks.js';
import {createSession} from '../../public/js/session.js';
import {createProfileView} from '../../public/js/views/profile.js';

async function createLoggedInSession(
    user = testUser(),
    profileResponse = {status: 200, body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: false}},
    apiKeyResponses = {},
    shareLinksResponseData = shareLinksResponse(),
) {
    const fetchMock = mockFetch((url, options) => {
        if (url === '/api/session') {
            return sessionResponse(user);
        }
        if (url === '/api/profile') {
            return profileResponse;
        }
        if (url === '/api/share-links') {
            return shareLinksResponseData;
        }
        if (url === '/api/profile/api-key') {
            return apiKeyResponses[options.method]
                ?? (options.method === 'DELETE'
                    ? {status: 204, body: null}
                    : {status: 201, body: {apiKey: 'generated-secret-key'}});
        }
        throw new Error(`unexpected fetch of ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    return {
        session,
        fetchMock,
        restore() {
            session.dispose();
            restoreFetch();
        },
    };
}

export async function testProfilePrefillsDisplayName() {
    const {session, restore} = await createLoggedInSession(testUser({displayName: 'Amy Pond'}));
    try {
        const view = createProfileView({
            session, navigate: () => {
            }
        });
        const input = view.querySelector('input[name="displayName"]');
        assertEqual(input?.value, 'Amy Pond', 'display name should be prefilled from session');
    } finally {
        restore();
    }
}

export async function testProfileDisplaysAccessLevelReadOnly() {
    const {session, restore} = await createLoggedInSession(testUser({accessLevel: 300}));
    try {
        const view = createProfileView({
            session, navigate: () => {
            }
        });
        const accessLevel = view.querySelector('input[name="accessLevel"]');
        assertEqual(accessLevel?.value, 'Master', 'profile should display the named access level');
        assertTrue(accessLevel?.readOnly, 'access level should be read-only');
    } finally {
        restore();
    }
}

export async function testProfileApiKeySectionIsLimitedToWizardAndAbove() {
    const {session, restore} = await createLoggedInSession(testUser({accessLevel: 400}));
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        const section = view.querySelector('.profile-api-key');
        assertTrue(section !== null, 'WIZARD users should see the API key section');
        assertEqual(section.querySelector('h2')?.textContent, 'API key');
        assertTrue(
            section.textContent.includes('shown only once')
                && section.textContent.includes('endpoints enabled for API keys'),
            'the section should explain one-time display and API access',
        );
        assertTrue(
            section.querySelector('.profile-api-key-generate-button') !== null,
            'WIZARD users should be able to generate a key',
        );
    } finally {
        restore();
    }

    const nonWizard = await createLoggedInSession(testUser({accessLevel: 300}));
    try {
        const view = createProfileView({session: nonWizard.session, navigate: () => {}});
        assertEqual(view.querySelector('.profile-api-key'), null, 'MASTER users should not see the API key section');
    } finally {
        nonWizard.restore();
    }
}

export async function testProfileApiKeyControlsShowRotateAndDeleteWhenKeyExists() {
    const profileResponse = {
        status: 200,
        body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
    };
    const {session, restore} = await createLoggedInSession(testUser({accessLevel: 400}), profileResponse);
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        const generateButton = view.querySelector('.profile-api-key-generate-button');
        const deleteButton = view.querySelector('.profile-api-key-delete-button');
        assertEqual(generateButton?.textContent, 'Rotate API key');
        assertTrue(deleteButton !== null && !deleteButton.hidden, 'users with a key should see its delete button');
        assertTrue(deleteButton?.classList.contains('button--danger'), 'the delete button should use the danger style');
    } finally {
        restore();
    }
}

export async function testProfileApiKeyControlsShowGenerateWithoutDeleteWhenNoKeyExists() {
    const {session, restore} = await createLoggedInSession(testUser({accessLevel: 400}));
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        assertEqual(view.querySelector('.profile-api-key-generate-button')?.textContent, 'Generate API key');
        assertTrue(
            view.querySelector('.profile-api-key-delete-button')?.hidden,
            'users without a key should not see the delete button',
        );
    } finally {
        restore();
    }
}

export async function testProfileApiKeyButtonsShareOneActionRow(fixture) {
    const {session, restore} = await createLoggedInSession(testUser({accessLevel: 400}));
    try {
        const view = createProfileView({session, navigate: () => {}});
        fixture.append(view);
        await settle();

        const actions = view.querySelector('.profile-api-key-actions');
        const generateButton = view.querySelector('.profile-api-key-generate-button');
        const deleteButton = view.querySelector('.profile-api-key-delete-button');
        assertEqual(
            view.querySelector('.profile-api-key-retry-button'),
            null,
            'the separate API key retry button should be removed',
        );
        assertTrue(actions !== null, 'API key controls should be grouped in an action row');
        assertEqual(generateButton?.parentElement, actions, 'the generate button should live in the action row');
        assertEqual(deleteButton?.parentElement, actions, 'the delete button should live in the action row');
        assertEqual(actions?.children.length, 2, 'the action row should contain only the key actions');
        assertEqual(actions?.children[0], generateButton, 'generate/rotate should be the first action');
        assertEqual(actions?.children[1], deleteButton, 'delete should follow generate/rotate');
        assertEqual(getComputedStyle(actions).display, 'flex', 'the action row should use a flex layout');
    } finally {
        restore();
    }
}

export async function testProfileApiKeyDeleteButtonDisplayFollowsKeyState(fixture) {
    const withoutKey = await createLoggedInSession(testUser({accessLevel: 400}));
    try {
        const view = createProfileView({session: withoutKey.session, navigate: () => {}});
        fixture.append(view);
        await settle();

        const deleteButton = view.querySelector('.profile-api-key-delete-button');
        assertTrue(deleteButton?.hidden, 'users without a key should not see the delete button');
        assertEqual(
            getComputedStyle(deleteButton).display,
            'none',
            'the delete button should not be displayed without a key',
        );
        view.remove();
    } finally {
        withoutKey.restore();
    }

    const withKey = await createLoggedInSession(testUser({accessLevel: 400}), {
        status: 200,
        body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
    });
    try {
        const view = createProfileView({session: withKey.session, navigate: () => {}});
        fixture.append(view);
        await settle();

        const deleteButton = view.querySelector('.profile-api-key-delete-button');
        assertTrue(deleteButton !== null && !deleteButton.hidden, 'users with a key should see its delete button');
        assertTrue(
            getComputedStyle(deleteButton).display !== 'none',
            'the delete button should be displayed when a key exists',
        );
    } finally {
        withKey.restore();
    }
}

export async function testProfileGeneratesAndShowsApiKeyOnce() {
    const {session, fetchMock, restore} = await createLoggedInSession(testUser({accessLevel: 400}));
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        const button = view.querySelector('.profile-api-key-generate-button');
        button.click();
        assertEqual(
            document.querySelector('.modal-backdrop'),
            null,
            'generating the first key should not ask for confirmation',
        );
        await settle();

        const call = fetchMock.calls.find((request) => request.url === '/api/profile/api-key');
        assertTrue(call !== undefined, 'the API key button should call its endpoint');
        assertEqual(call.options.method, 'POST');
        assertEqual(call.options.body, '{}');
        assertEqual(
            view.querySelector('.profile-api-key-value')?.textContent,
            'generated-secret-key',
            'the generated key should be shown after success',
        );
        assertEqual(view.querySelector('.profile-api-key-output')?.hidden, false);
        assertEqual(button.textContent, 'Rotate API key', 'generating a key should switch to the rotate label');
        assertTrue(
            !view.querySelector('.profile-api-key-delete-button')?.hidden,
            'generating a key should reveal the delete button',
        );
        assertEqual(
            view.querySelector('.profile-api-key .form-message')?.textContent,
            'API key generated. Copy it now; it will only be shown once.',
            'the first key should use the generated wording',
        );
    } finally {
        restore();
    }
}

function apiKeyPostCalls(fetchMock) {
    return fetchMock.calls.filter(
        (call) => call.url === '/api/profile/api-key' && call.options.method === 'POST',
    );
}

function apiKeyClick(button) {
    button.click();
    button.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
}

export async function testProfileApiKeyActionIsLockedUntilProfileStateIsKnown() {
    let releaseProfile;
    const profileResponse = new Promise((resolve) => {
        releaseProfile = resolve;
    });
    const fetchMock = mockFetch((url, options) => {
        if (url === '/api/session') {
            return sessionResponse(testUser({accessLevel: 400}));
        }
        if (url === '/api/profile') {
            return profileResponse;
        }
        if (url === '/api/share-links') {
            return shareLinksResponse();
        }
        if (url === '/api/profile/api-key') {
            return {status: 201, body: {apiKey: 'generated-secret-key'}};
        }
        throw new Error(`unexpected fetch of ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    try {
        const view = createProfileView({session, navigate: () => {}});
        const button = view.querySelector('.profile-api-key-generate-button');
        assertEqual(button.textContent, 'Checking API key…', 'unknown key state should not claim there is no key');
        assertTrue(button.disabled, 'the key action should be disabled until the key state is known');

        apiKeyClick(button);
        await settle();
        assertEqual(apiKeyPostCalls(fetchMock).length, 0, 'no key request may run before the key state is known');

        releaseProfile({
            status: 200,
            body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
        });
        await settle();

        assertEqual(button.textContent, 'Rotate API key');
        assertEqual(button.disabled, false, 'the key action should unlock once the key state is known');
        button.click();
        assertTrue(document.querySelector('.modal-backdrop') !== null, 'known existing keys still require confirmation');
        assertEqual(
            apiKeyPostCalls(fetchMock).length,
            0,
            'the rotation request should wait for confirmation once the key state is known',
        );
        document.querySelector('.modal-backdrop .modal-cancel').click();
        await settle();
    } finally {
        session.dispose();
        restoreFetch();
    }
}

export async function testProfileApiKeyActionStaysLockedWhenProfileStateFails() {
    let profileAttempts = 0;
    const fetchMock = mockFetch((url, options) => {
        if (url === '/api/session') {
            return sessionResponse(testUser({accessLevel: 400}));
        }
        if (url === '/api/profile') {
            profileAttempts++;
            return profileAttempts === 1
                ? {status: 500, body: null}
                : {status: 200, body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true}};
        }
        if (url === '/api/share-links') {
            return shareLinksResponse();
        }
        if (url === '/settings') {
            return {status: 200, body: {user: testUser({accessLevel: 400})}};
        }
        if (url === '/api/profile/api-key') {
            return {status: 201, body: {apiKey: 'generated-secret-key'}};
        }
        throw new Error(`unexpected fetch of ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        const button = view.querySelector('.profile-api-key-generate-button');
        assertEqual(button.textContent, 'API key status unavailable');
        assertTrue(button.disabled, 'a failed profile lookup must keep the key action disabled');
        assertEqual(
            view.querySelector('.profile-api-key-retry-button'),
            null,
            'a failed lookup must not add a separate retry button',
        );
        assertEqual(
            view.querySelector('.profile-api-key .form-message')?.textContent,
            'Could not check whether an API key exists. Save to try again before changing the key.',
        );

        apiKeyClick(button);
        await settle();
        assertEqual(apiKeyPostCalls(fetchMock).length, 0, 'a failed lookup must not allow a key request');

        await submitForm(view.querySelector('form'));
        assertEqual(profileAttempts, 2, 'Save should reload the profile state');
        assertEqual(button.textContent, 'Rotate API key');
        assertEqual(button.disabled, false);
        assertEqual(view.querySelector('.profile-api-key .form-message')?.hidden, true);
        assertEqual(
            fetchMock.calls.filter((call) => call.url === '/settings' && call.options.method === 'POST').length,
            1,
            'Save should still update the display name',
        );

        button.click();
        assertTrue(document.querySelector('.modal-backdrop') !== null, 'the recovered key state still requires confirmation');
        assertEqual(apiKeyPostCalls(fetchMock).length, 0, 'the retried state must not bypass confirmation');
        document.querySelector('.modal-backdrop .modal-cancel').click();
        await settle();
        assertEqual(apiKeyPostCalls(fetchMock).length, 0, 'cancelling after retry must not send a key request');
    } finally {
        session.dispose();
        restoreFetch();
    }
}

export async function testProfileSaveRetryKeepsApiKeyLockedUntilProfileReloadSucceeds() {
    let profileAttempts = 0;
    let settingsAttempts = 0;
    const fetchMock = mockFetch((url, options) => {
        if (url === '/api/session') {
            return sessionResponse(testUser({accessLevel: 400}));
        }
        if (url === '/api/profile') {
            profileAttempts++;
            return profileAttempts <= 2
                ? {status: 500, body: null}
                : {status: 200, body: {approvedTagSuggestions: 4, recentUploads: [], hasApiKey: true}};
        }
        if (url === '/api/share-links') {
            return shareLinksResponse();
        }
        if (url === '/settings') {
            settingsAttempts++;
            return settingsAttempts === 1
                ? {status: 500, body: null}
                : {status: 200, body: {user: testUser({accessLevel: 400})}};
        }
        if (url === '/api/profile/api-key') {
            return {status: 201, body: {apiKey: 'generated-secret-key'}};
        }
        throw new Error(`unexpected fetch of ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        const button = view.querySelector('.profile-api-key-generate-button');
        const form = view.querySelector('form');

        await submitForm(form);
        assertEqual(profileAttempts, 2);
        assertEqual(settingsAttempts, 1);
        assertEqual(button.textContent, 'API key status unavailable');
        assertTrue(button.disabled, 'a failed reload must keep the key action locked');
        assertTrue(view.querySelector('.profile-api-key-delete-button')?.hidden);
        assertTrue(
            view.querySelector('.profile-api-key .form-message')?.textContent.includes('Save to try again'),
            'failed retries should keep clear Save guidance',
        );
        assertEqual(
            view.querySelector('form .form-message:not([hidden])')?.textContent,
            'Something went wrong on the server. Please try again later.',
        );
        apiKeyClick(button);
        await settle();
        assertEqual(apiKeyPostCalls(fetchMock).length, 0, 'a failed reload must not allow a key request');

        await submitForm(form);
        assertEqual(profileAttempts, 3);
        assertEqual(settingsAttempts, 2);
        assertEqual(button.textContent, 'Rotate API key');
        assertEqual(button.disabled, false);
        assertTrue(view.querySelector('.profile-api-key .form-message')?.hidden);
        assertEqual(
            view.querySelector('form .form-message:not([hidden])')?.textContent,
            'Display name updated.',
        );
        assertEqual(apiKeyPostCalls(fetchMock).length, 0, 'Save recovery must not generate a key');
    } finally {
        session.dispose();
        restoreFetch();
    }
}

export async function testProfileSaveRetryIgnoresDuplicateSubmits() {
    let profileAttempts = 0;
    let settingsAttempts = 0;
    const retryProfile = deferred();
    const fetchMock = mockFetch((url) => {
        if (url === '/api/session') {
            return sessionResponse(testUser({accessLevel: 400}));
        }
        if (url === '/api/profile') {
            profileAttempts++;
            if (profileAttempts === 1) {
                return {status: 500, body: null};
            }
            if (profileAttempts === 2) {
                return retryProfile.promise;
            }
        }
        if (url === '/api/share-links') {
            return shareLinksResponse();
        }
        if (url === '/settings') {
            settingsAttempts++;
            return {status: 200, body: {user: testUser({accessLevel: 400})}};
        }
        throw new Error(`unexpected fetch of ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        const form = view.querySelector('form');
        const saveButton = form.querySelector('button[type="submit"]');

        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(profileAttempts, 2);
        assertEqual(settingsAttempts, 1);
        assertTrue(saveButton.disabled, 'Save should stay disabled while the retry is pending');

        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(profileAttempts, 2, 'a pending profile retry must not issue duplicate requests');
        assertEqual(settingsAttempts, 1, 'a duplicate submit must not save twice');

        retryProfile.resolve({
            status: 200,
            body: {approvedTagSuggestions: 5, recentUploads: [], hasApiKey: true},
        });
        await settle();
        assertEqual(view.querySelector('.profile-api-key-generate-button')?.textContent, 'Rotate API key');
        assertEqual(saveButton.disabled, false);
    } finally {
        session.dispose();
        restoreFetch();
    }
}

export async function testProfileSaveRetriesFailedProfileDataWithoutApiKeySection() {
    let profileAttempts = 0;
    const fetchMock = mockFetch((url) => {
        if (url === '/api/session') {
            return sessionResponse(testUser());
        }
        if (url === '/api/profile') {
            profileAttempts++;
            return profileAttempts === 1
                ? {status: 500, body: null}
                : {status: 200, body: {approvedTagSuggestions: 4, recentUploads: []}};
        }
        if (url === '/api/share-links') {
            return shareLinksResponse();
        }
        if (url === '/settings') {
            return {status: 200, body: {user: testUser()}};
        }
        throw new Error(`unexpected fetch of ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        assertEqual(view.querySelector('.profile-api-key'), null);
        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]')?.value, 'Unavailable');
        assertEqual(view.querySelector('.profile-recent-uploads-status')?.textContent, 'Recent uploads are unavailable.');

        await submitForm(view.querySelector('form'));
        assertEqual(profileAttempts, 2, 'Save should retry failed profile data without an API key section');
        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]')?.value, '4');
        assertEqual(view.querySelector('.profile-recent-uploads-status')?.textContent, 'No uploads yet.');
    } finally {
        session.dispose();
        restoreFetch();
    }
}

export async function testProfileRotateApiKeyRequiresConfirmation() {
    const profileResponse = {
        status: 200,
        body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
    };
    const {session, fetchMock, restore} = await createLoggedInSession(
        testUser({accessLevel: 400}),
        profileResponse,
    );
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        const button = view.querySelector('.profile-api-key-generate-button');
        assertEqual(button.textContent, 'Rotate API key');
        button.click();

        const dialog = document.querySelector('.modal-backdrop');
        assertTrue(dialog !== null, 'rotating an existing key should ask for confirmation');
        const dialogMessage = dialog.querySelector('.modal-message')?.textContent ?? '';
        assertTrue(
            dialogMessage.includes('stops working immediately'),
            'the confirmation should explain that the old key stops working immediately',
        );
        assertTrue(
            dialogMessage.includes('cannot be recovered'),
            'the confirmation should explain that the old key cannot be recovered',
        );
        assertEqual(dialog.querySelector('.modal-actions .button--primary')?.textContent, 'Rotate API key');
        assertEqual(
            apiKeyPostCalls(fetchMock).length,
            0,
            'the rotation request should wait for confirmation',
        );

        dialog.querySelector('.modal-actions .button--primary').click();
        await settle();

        assertEqual(document.querySelector('.modal-backdrop'), null, 'confirming should close the rotation dialog');
        assertEqual(apiKeyPostCalls(fetchMock).length, 1, 'confirmation should send exactly one rotation request');
        assertEqual(view.querySelector('.profile-api-key-value')?.textContent, 'generated-secret-key');
        assertEqual(view.querySelector('.profile-api-key-output')?.hidden, false);
        assertEqual(button.textContent, 'Rotate API key', 'rotating should keep the rotate label');
        assertEqual(
            view.querySelector('.profile-api-key .form-message')?.textContent,
            'API key rotated. Copy the new key now; it will only be shown once.',
            'replacing an existing key should use the rotated wording',
        );
        assertTrue(
            !view.querySelector('.profile-api-key-delete-button')?.hidden,
            'rotating should keep the delete button visible',
        );
    } finally {
        restore();
    }
}

export async function testProfileRotateApiKeyCancelSendsNoRequest() {
    const profileResponse = {
        status: 200,
        body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
    };
    const {session, fetchMock, restore} = await createLoggedInSession(
        testUser({accessLevel: 400}),
        profileResponse,
    );
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        const button = view.querySelector('.profile-api-key-generate-button');
        button.click();
        assertTrue(document.querySelector('.modal-backdrop') !== null, 'rotating should open the confirmation dialog');

        document.querySelector('.modal-backdrop .modal-cancel').click();
        await settle();

        assertEqual(apiKeyPostCalls(fetchMock).length, 0, 'cancelling should not send a rotation request');
        assertEqual(document.querySelector('.modal-backdrop'), null, 'cancelling should close the dialog');
        assertEqual(view.querySelector('.profile-api-key-output')?.hidden, true);
        assertEqual(button.textContent, 'Rotate API key');
        assertEqual(button.disabled, false, 'cancelling should re-enable the rotate button');
        assertTrue(
            !view.querySelector('.profile-api-key-delete-button')?.hidden,
            'cancelling should keep the delete button visible',
        );
    } finally {
        restore();
    }
}

export async function testProfileRotateApiKeyShowsApiErrorAfterConfirmation() {
    const profileResponse = {
        status: 200,
        body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
    };
    const {session, fetchMock, restore} = await createLoggedInSession(
        testUser({accessLevel: 400}),
        profileResponse,
        {POST: {status: 500, body: null}},
    );
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        const button = view.querySelector('.profile-api-key-generate-button');
        button.click();
        document.querySelector('.modal-backdrop .modal-actions .button--primary').click();
        await settle();

        assertEqual(apiKeyPostCalls(fetchMock).length, 1, 'confirmation should attempt the rotation once');
        assertEqual(
            view.querySelector('.profile-api-key .form-message')?.textContent,
            'Something went wrong on the server. Please try again later.',
            'the rotation API error should use the shared status wording',
        );
        assertEqual(view.querySelector('.profile-api-key-output')?.hidden, true);
        assertEqual(view.querySelector('.profile-api-key-value')?.textContent, '');
        assertEqual(button.textContent, 'Rotate API key');
        assertEqual(button.disabled, false, 'a failed rotation should re-enable the rotate button');
        assertTrue(
            !view.querySelector('.profile-api-key-delete-button')?.hidden,
            'a failed rotation should keep the delete button visible',
        );
    } finally {
        restore();
    }
}

export async function testProfileDeleteApiKeyConfirmsAndResetsTheKeyControls() {
    const profileResponse = {
        status: 200,
        body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
    };
    const {session, fetchMock, restore} = await createLoggedInSession(
        testUser({accessLevel: 400}),
        profileResponse,
    );
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        const generateButton = view.querySelector('.profile-api-key-generate-button');
        generateButton.click();
        const rotateDialog = document.querySelector('.modal-backdrop');
        assertTrue(rotateDialog !== null, 'generating another key should ask for confirmation');
        rotateDialog.querySelector('.modal-actions .button--primary').click();
        await settle();
        assertEqual(document.querySelector('.modal-backdrop'), null, 'confirming rotation should close the dialog');
        assertEqual(view.querySelector('.profile-api-key-value')?.textContent, 'generated-secret-key');
        assertEqual(view.querySelector('.profile-api-key-output')?.hidden, false);
        assertEqual(generateButton.textContent, 'Rotate API key', 'generating another key should keep the rotate label');

        const deleteButton = view.querySelector('.profile-api-key-delete-button');
        deleteButton.click();
        const dialog = document.querySelector('.modal-backdrop');
        assertTrue(dialog !== null, 'deleting a key should ask for confirmation');
        assertTrue(
            dialog.querySelector('.modal-message')?.textContent.includes('no longer be able to authenticate'),
            'the confirmation should warn that deletion revokes API access',
        );
        assertTrue(
            !fetchMock.calls.some((call) => call.url === '/api/profile/api-key' && call.options.method === 'DELETE'),
            'the delete request should wait for confirmation',
        );

        dialog.querySelector('.modal-actions .button--primary').click();
        await settle();

        assertEqual(document.querySelector('.modal-backdrop'), null, 'confirming deletion should close the dialog');
        const deleteRequest = fetchMock.calls.find(
            (call) => call.url === '/api/profile/api-key' && call.options.method === 'DELETE',
        );
        assertTrue(deleteRequest !== undefined, 'confirmation should send a DELETE request');
        assertEqual(view.querySelector('.profile-api-key-generate-button')?.textContent, 'Generate API key');
        assertTrue(view.querySelector('.profile-api-key-delete-button')?.hidden);
        assertEqual(view.querySelector('.profile-api-key-output')?.hidden, true);
        assertEqual(view.querySelector('.profile-api-key-value')?.textContent, '');
        assertEqual(view.querySelector('.profile-api-key .form-message')?.textContent, 'API key deleted.');
    } finally {
        restore();
    }
}

export async function testProfileDeleteApiKeyTreatsNotFoundAsNoKey() {
    const profileResponse = {
        status: 200,
        body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
    };
    const {session, restore} = await createLoggedInSession(
        testUser({accessLevel: 400}),
        profileResponse,
        {DELETE: {status: 404, body: null}},
    );
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        view.querySelector('.profile-api-key-delete-button').click();
        document.querySelector('.modal-backdrop .modal-actions .button--primary').click();
        await settle();

        assertEqual(view.querySelector('.profile-api-key-generate-button')?.textContent, 'Generate API key');
        assertTrue(view.querySelector('.profile-api-key-delete-button')?.hidden);
        assertEqual(view.querySelector('.profile-api-key-output')?.hidden, true);
    } finally {
        restore();
    }
}

export async function testUnauthorizedApiKeyDeletionClearsTheSessionWithoutViewNavigation() {
    const profileResponse = {
        status: 200,
        body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
    };
    const {session, restore} = await createLoggedInSession(
        testUser({accessLevel: 400}),
        profileResponse,
        {DELETE: {status: 401, body: null}},
    );
    try {
        const navigateCalls = [];
        const view = createProfileView({session, navigate: (path) => navigateCalls.push(path)});
        await settle();

        view.querySelector('.profile-api-key-delete-button').click();
        document.querySelector('.modal-backdrop .modal-actions .button--primary').click();
        await settle();

        assertEqual(navigateCalls.length, 0, 'the view must not perform its own login navigation');
        assertEqual(session.getUser(), null, 'the global session handler clears the stale user');
        assertEqual(view.querySelector('.profile-api-key-generate-button')?.textContent, 'Rotate API key');
        assertTrue(!view.querySelector('.profile-api-key-delete-button')?.hidden);
    } finally {
        restore();
    }
}

export async function testProfileDisplaysApprovedTagSuggestionCount() {
    const {session, fetchMock, restore} = await createLoggedInSession();
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        const count = view.querySelector('input[name="approvedTagSuggestions"]');
        assertEqual(
            view.querySelector('label[for="field-approvedTagSuggestions"]')?.textContent,
            'Approved tag suggestions',
        );
        assertEqual(count?.value, '3', 'profile should display the approved tag suggestion count');
        assertTrue(count?.readOnly, 'approved tag suggestion count should be read-only');
        assertTrue(fetchMock.calls.some((call) => call.url === '/api/profile'), 'profile should fetch its approved count');
    } finally {
        restore();
    }
}

export async function testProfileRendersAtMostFifteenRecentUploadsInFiveColumnGrid() {
    const recentUploads = Array.from({length: 18}, (_, index) => ({
        id: 100 + index,
        status: index === 4 ? 'pending_review' : 'accepted',
        thumbSrc: `/public/img/thumb/ab/${100 + index}.avif`,
        uploadDate: `2026-10-01 00:${String(index).padStart(2, '0')}:00`,
    }));
    const {session, restore} = await createLoggedInSession(testUser(), {
        status: 200,
        body: {approvedTagSuggestions: 0, recentUploads},
    });
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        const section = view.querySelector('.profile-recent-uploads');
        const grid = section?.querySelector('.profile-recent-uploads-grid');
        const tiles = Array.from(grid?.querySelectorAll('a') ?? []);
        assertEqual(section?.querySelector('h2')?.textContent, 'Recent Uploads');
        assertTrue(grid?.classList.contains('profile-recent-uploads-grid'), 'recent uploads should use the five-column grid class');
        assertEqual(tiles.length, 15, 'the profile should render no more than fifteen uploads');
        assertEqual(tiles[0]?.getAttribute('href'), '/image?id=100');
        assertEqual(tiles[14]?.getAttribute('href'), '/image?id=114');
        assertTrue(tiles[4]?.classList.contains('tile-unapproved'), 'pending-review uploads should use the orange-border class');
        assertTrue(!tiles[0]?.classList.contains('tile-unapproved'), 'accepted uploads should keep the normal tile style');
    } finally {
        restore();
    }
}

export async function testProfileShowsEmptyRecentUploadsState() {
    const {session, restore} = await createLoggedInSession(testUser(), {
        status: 200,
        body: {approvedTagSuggestions: 0, recentUploads: []},
    });
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        assertEqual(
            view.querySelector('.profile-recent-uploads-status')?.textContent,
            'No uploads yet.',
            'profiles without uploads should show an empty state',
        );
        assertEqual(view.querySelectorAll('.profile-recent-uploads-grid > a').length, 0);
    } finally {
        restore();
    }
}

export async function testProfileRendersWhenApprovedTagSuggestionFetchFails() {
    const {session, restore} = await createLoggedInSession(testUser(), {status: 500, body: null});
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        assertTrue(view.querySelector('input[name="displayName"]') !== null, 'profile form should render on fetch failure');
        assertEqual(
            view.querySelector('input[name="approvedTagSuggestions"]')?.value,
            'Unavailable',
            'failed count requests should display an unavailable state',
        );
        assertEqual(
            view.querySelector('.profile-recent-uploads-status')?.textContent,
            'Recent uploads are unavailable.',
        );
    } finally {
        restore();
    }
}

export async function testInvalidDisplayNameShowsErrorWithoutFetching() {
    const {session, fetchMock, restore} = await createLoggedInSession();
    try {
        const view = createProfileView({
            session, navigate: () => {
            }
        });
        view.querySelector('input[name="displayName"]').value = '   ';
        await submitForm(view.querySelector('form'));

        const error = view.querySelector('.field-error');
        assertTrue(!error.hidden, 'empty display name should show an error');
        assertEqual(
            fetchMock.calls.length,
            3,
            'only the session, profile data, and share links should have been fetched',
        );
    } finally {
        restore();
    }
}

export async function testValidProfileSubmitUpdatesSession() {
    const {session, restore} = await createLoggedInSession();
    try {
        const navigateCalls = [];
        const view = createProfileView({session, navigate: (path) => navigateCalls.push(path)});
        view.querySelector('input[name="displayName"]').value = 'New Name';

        const fetchMock = mockFetch((url) => {
            if (url === '/settings') {
                return {status: 200, body: {user: testUser({displayName: 'New Name'})}};
            }
            throw new Error(`unexpected fetch of ${url}`);
        });
        const restoreProfilePost = useFetch(fetchMock);
        try {
            await submitForm(view.querySelector('form'));

            assertEqual(fetchMock.calls.length, 1, 'only the profile update should be sent');
            const {options} = fetchMock.calls[0];
            assertEqual(options.method, 'POST');
            assertEqual(JSON.parse(options.body).displayName, 'New Name');

            assertEqual(session.getUser()?.displayName, 'New Name', 'session should be updated from the response');
            const message = view.querySelector('.form-message');
            assertTrue(!message.hidden, 'success message should be visible');
            assertTrue(message.className.includes('form-message--success'));
            assertEqual(navigateCalls.length, 0, 'successful save should stay on the page');
        } finally {
            restoreProfilePost();
        }
    } finally {
        restore();
    }
}

export async function testUnauthorizedProfileUpdateClearsTheSessionWithoutViewNavigation() {
    const {session, restore} = await createLoggedInSession();
    try {
        const navigateCalls = [];
        const fetchMock = mockFetch((url) => {
            if (url === '/settings') {
                return {status: 401, body: null};
            }
            throw new Error(`unexpected fetch of ${url}`);
        });
        const restoreProfilePost = useFetch(fetchMock);
        try {
            const view = createProfileView({session, navigate: (path) => navigateCalls.push(path)});
            view.querySelector('input[name="displayName"]').value = 'New Name';
            await submitForm(view.querySelector('form'));
            assertEqual(navigateCalls.length, 0, 'the view must not perform its own login navigation');
            assertEqual(session.getUser(), null, 'the global session handler clears the stale user');
        } finally {
            restoreProfilePost();
        }
    } finally {
        restore();
    }
}

export async function testAnonymousProfileShowsLoginNotice() {
    const fetchMock = mockFetch(() => sessionResponse(null));
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const view = createProfileView({
            session, navigate: () => {
            }
        });
        assertTrue(view.querySelector('.notice--warning') !== null, 'anonymous users should see a login hint');
        assertTrue(view.querySelector('input[name="displayName"]') !== null, 'form should still render');
        assertEqual(view.querySelector('input[name="accessLevel"]'), null, 'anonymous users have no access level to display');
        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]'), null, 'anonymous users have no count to display');
        assertEqual(view.querySelector('.profile-recent-uploads'), null, 'anonymous users have no recent uploads section');
        assertEqual(view.querySelector('.profile-share-links'), null, 'anonymous users have no share links section');
        assertEqual(fetchMock.calls.length, 1, 'anonymous profiles should not fetch the approved count or share links');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testHostileProfileValuesAndApiKeyRenderAsText() {
    const hostileDisplayName = '<script>window.__hostileProfile = 1</script><img src=x onerror="window.__hostileProfile = 1">Profile';
    const hostileKey = '"><svg/onload="window.__hostileProfile = 1"><script>window.__hostileProfile = 1</script>';
    const hostileInvalidUploadId = '7"><svg/onload="window.__hostileProfile = 1">';
    const profileResponse = {
        status: 200,
        body: {
            approvedTagSuggestions: 3,
            recentUploads: [
                {id: 7, status: 'pending_review', thumbSrc: '/public/img/thumb/ab/7.avif'},
                {id: hostileInvalidUploadId, status: 'accepted', thumbSrc: '/public/img/thumb/ab/x.avif'},
            ],
            hasApiKey: false,
        },
    };
    const apiKeyResponses = {POST: {status: 201, body: {apiKey: hostileKey}}};
    const {session, restore} = await createLoggedInSession(
        testUser({accessLevel: 400, displayName: hostileDisplayName}),
        profileResponse,
        apiKeyResponses,
    );
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        assertEqual(view.querySelector('input[name="displayName"]')?.value, hostileDisplayName);
        const tiles = [...view.querySelectorAll('.profile-recent-uploads-grid > a')];
        assertEqual(tiles.length, 1, 'invalid hostile upload IDs should be skipped');
        assertEqual(tiles[0]?.getAttribute('href'), '/image?id=7');
        assertEqual(tiles[0]?.querySelector('img')?.getAttribute('src'), '/public/img/thumb/ab/7.avif');

        view.querySelector('.profile-api-key-generate-button').click();
        await settle();
        assertEqual(view.querySelector('.profile-api-key-value')?.textContent, hostileKey);
        assertEqual(view.querySelector('.profile-api-key-output')?.hidden, false);

        assertNoMarkup(view.querySelector('.profile-api-key'));
        assertNoMarkup(view, 'profile view must not inject hostile markup', ['.tile-image']);
        assertInertAttributes(view);
        assertEqual(window.__hostileProfile, undefined, 'hostile profile values must not execute');
    } finally {
        restore();
    }
}
