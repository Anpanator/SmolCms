import {assertDeepEqual, assertEqual, assertFalse, assertNotEqual, assertTrue, settle} from './assert.js';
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
import {RoutePath} from '../../public/js/routes.js';
import {LIMITS} from '../../public/js/validation.js';
import {bytesToBase64Url} from '../../public/js/webauthn.js';

async function createLoggedInSession(
    user = testUser(),
    profileResponse = {status: 200, body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: false}},
    apiKeyResponses = {},
    shareLinksResponseData = shareLinksResponse(),
    webauthnResponse = {status: 200, body: {credentials: []}},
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
        if (url === RoutePath.API_PROFILE_WEBAUTHN) {
            return webauthnResponse;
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

export async function testProfileSettingsOmitsHeadingAccessLevelAndApprovedTagSuggestions() {
    const {session, restore} = await createLoggedInSession(testUser({accessLevel: 300}));
    try {
        const view = createProfileView({
            session, navigate: () => {
            }
        });
        assertEqual(view.querySelector('h1.page-title'), null, 'Settings should not render a Profile heading');
        assertEqual(view.querySelector('input[name="accessLevel"]'), null, 'Settings should not show the access level');
        assertEqual(
            view.querySelector('input[name="approvedTagSuggestions"]'),
            null,
            'Settings should not show approved tag suggestions',
        );
        assertTrue(view.querySelector('input[name="displayName"]') !== null, 'Settings keeps the display name field');
    } finally {
        restore();
    }
}

export async function testProfileSettingsUsesThreeColumns(fixture) {
    const {session, restore} = await createLoggedInSession(
        testUser({accessLevel: 400}),
        {status: 200, body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: false}},
        {},
        {
            status: 200,
            body: {
                shareLinks: [{
                    id: 11,
                    publicId: 'a'.repeat(32),
                    page: 'expense_calculator',
                    parameters: {calculation: '1'},
                    name: 'Family budget',
                    createdAt: '2026-12-29 10:00:00',
                    expiresAt: '2026-12-30 10:00:00',
                    permanent: false,
                    lastUsedAt: null,
                    useCount: 0,
                    url: `/expense-calculator?calculation=1&share=${'a'.repeat(32)}.${'b'.repeat(64)}`,
                }],
            },
        },
        {
            status: 200,
            body: {
                credentials: [{
                    id: 'key-1',
                    name: 'Laptop key',
                    createdAt: '2026-12-29 10:00:00',
                    lastUsedAt: null,
                }],
            },
        },
    );
    try {
        const view = createProfileView({session, navigate: () => {}});
        fixture.append(view);
        await settle();

        const layout = view.querySelector('.profile-layout');
        assertTrue(layout !== null, 'signed-in settings should use the profile layout');
        assertTrue(!layout.classList.contains('profile-layout--single'), 'signed-in settings should show all columns');
        const columns = [...layout.children];
        assertEqual(columns.length, 3, 'settings should lay out three columns');
        const [profileColumn, authenticationColumn, shareLinksColumn] = columns;
        assertTrue(profileColumn.classList.contains('profile-column--profile'));
        assertTrue(authenticationColumn.classList.contains('profile-column--authentication'));
        assertTrue(shareLinksColumn.classList.contains('profile-column--share-links'));

        assertTrue(profileColumn.querySelector('form.form') !== null, 'the Profile column should hold the form');
        assertTrue(profileColumn.querySelector('input[name="displayName"]') !== null);
        assertEqual(profileColumn.querySelector('input[name="accessLevel"]'), null);
        assertEqual(profileColumn.querySelector('input[name="approvedTagSuggestions"]'), null);
        assertTrue(
            profileColumn.querySelector('form.form button[type="submit"]') !== null,
            'the Profile column should keep the Save action',
        );
        const passwordSection = profileColumn.querySelector('.profile-password');
        assertTrue(passwordSection !== null, 'the Profile column should hold the Change password section');
        assertEqual(passwordSection?.parentElement, profileColumn);
        assertEqual(passwordSection?.previousElementSibling, profileColumn.querySelector('form.form'));
        assertTrue(profileColumn.querySelector('input[name="newPassword"]') !== null);
        assertTrue(profileColumn.querySelector('input[name="newPasswordRepeat"]') !== null);
        assertTrue(
            authenticationColumn.querySelector('.profile-api-key') !== null,
            'the Authentication column should hold the API key section',
        );
        assertTrue(
            authenticationColumn.querySelector('.profile-webauthn') !== null,
            'the Authentication column should hold two-factor authentication',
        );
        assertEqual(
            shareLinksColumn.querySelector('.profile-share-links'),
            view.querySelector('.profile-share-links'),
            'the Share links column should hold the share links section',
        );
        assertEqual(view.querySelector('.profile-recent-uploads'), null, 'settings must not show Recent Uploads');

        const style = getComputedStyle(layout);
        assertEqual(style.display, 'grid');
        assertEqual(style.gridTemplateColumns.split(' ').length, 3, 'the three columns should render side by side');
        const rects = columns.map((column) => column.getBoundingClientRect());
        assertTrue(rects[0].left < rects[1].left && rects[1].left < rects[2].left,
            'the columns should run from Profile to Authentication to Share links');
        assertEqual(rects[0].top, rects[1].top);
        assertEqual(rects[1].top, rects[2].top);
        assertTrue(
            document.documentElement.scrollWidth <= window.innerWidth + 1,
            'the three-column settings layout must not overflow the page horizontally',
        );
    } finally {
        fixture.replaceChildren();
        restore();
    }
}

export async function testNonWizardSettingsKeepAuthenticationColumnWithoutApiKey() {
    const {session, restore} = await createLoggedInSession(testUser({accessLevel: 300}));
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();
        const authenticationColumn = view.querySelector('.profile-column--authentication');
        assertTrue(authenticationColumn !== null, 'two-factor authentication should keep the Authentication column');
        assertEqual(authenticationColumn.querySelector('.profile-api-key'), null);
        assertTrue(authenticationColumn.querySelector('.profile-webauthn') !== null);
        assertEqual(view.querySelectorAll('.profile-layout > .profile-column').length, 3);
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

export async function testProfileApiKeyGenerationWithoutEnrolledSecondFactorUsesPasswordOnlyReauth() {
    const fake = createFakeCredentialProvider();
    let postRequests = 0;
    const mounted = await mountWebAuthnProfile({
        user: testUser({accessLevel: 400}),
        credentialProvider: fake.provider,
        apiKeyHandler: () => {
            postRequests++;
            return postRequests === 1
                ? {status: 428, body: null}
                : {status: 201, body: {apiKey: 'generated-secret-key'}};
        },
        reauthOptions: {status: 200, body: {secondFactorRequired: false}},
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        view.querySelector('.profile-api-key-generate-button').click();
        const modal = await waitForReauthModal();
        await submitReauthPassword(modal);

        assertEqual(postRequests, 2, 'the API key mutation should retry after password-only re-authentication');
        assertEqual(fake.getCalls.length, 0, 'no WebAuthn assertion should be requested without an enrolled method');
        assertEqual(view.querySelector('.profile-api-key-value')?.textContent, 'generated-secret-key');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        const reauthCall = fetchMock.calls.find((call) => call.url === RoutePath.API_REAUTH);
        assertTrue(reauthCall !== undefined, 'the password-only re-authentication endpoint should be called');
        const payload = JSON.parse(reauthCall.options.body);
        assertEqual(payload.password, 'correct-password-123');
        assertEqual(payload.credential, undefined);
    } finally {
        restore();
    }
}

export async function testProfileApiKeyGenerationRetriesAfterWebAuthnReauth() {
    const fake = createFakeCredentialProvider({onGet: () => assertionCredential('credential-1')});
    let postRequests = 0;
    const mounted = await mountWebAuthnProfile({
        user: testUser({accessLevel: 400}),
        credentialProvider: fake.provider,
        apiKeyHandler: () => {
            postRequests++;
            return postRequests === 1
                ? {status: 428, body: null}
                : {status: 201, body: {apiKey: 'generated-secret-key'}};
        },
        reauthOptions: webAuthnReauthOptions(),
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        view.querySelector('.profile-api-key-generate-button').click();
        const modal = await waitForReauthModal();
        await submitReauthPassword(modal);

        assertEqual(postRequests, 2, 'the API key mutation should retry once after re-authentication');
        assertEqual(fake.getCalls.length, 1, 'the enrolled second factor should request a WebAuthn assertion');
        assertEqual(view.querySelector('.profile-api-key-value')?.textContent, 'generated-secret-key');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        const reauthCall = fetchMock.calls.find((call) => call.url === RoutePath.API_REAUTH);
        assertTrue(reauthCall !== undefined, 'the shared re-authentication endpoint should be called');
        const payload = JSON.parse(reauthCall.options.body);
        assertEqual(payload.password, 'correct-password-123');
        assertEqual(payload.credential.id, 'credential-1');
    } finally {
        restore();
    }
}

export async function testProfileApiKeyDeletionRetriesAfterWebAuthnReauth() {
    const fake = createFakeCredentialProvider({onGet: () => assertionCredential('credential-1')});
    let deleteRequests = 0;
    const mounted = await mountWebAuthnProfile({
        user: testUser({accessLevel: 400}),
        profile: {
            status: 200,
            body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: true},
        },
        credentialProvider: fake.provider,
        apiKeyHandler: () => {
            deleteRequests++;
            return deleteRequests === 1 ? {status: 428, body: null} : {status: 204, body: null};
        },
        reauthOptions: webAuthnReauthOptions(),
    });
    const {view, restore} = mounted;
    try {
        await settle();
        view.querySelector('.profile-api-key-delete-button').click();
        const confirmDialog = document.querySelector('.modal-backdrop');
        assertTrue(confirmDialog !== null, 'deletion should retain its destructive confirmation');
        confirmDialog.querySelector('.modal-actions .button--primary').click();
        await settle(5);
        const modal = await waitForReauthModal();
        assertTrue(modal.querySelector('form.reauth-form') !== null, 'the re-authentication prompt should open');
        await submitReauthPassword(modal);

        assertEqual(deleteRequests, 2, 'deletion should retry once after re-authentication');
        assertEqual(fake.getCalls.length, 1);
        assertEqual(view.querySelector('.profile-api-key-generate-button')?.textContent, 'Generate API key');
        assertTrue(view.querySelector('.profile-api-key-delete-button')?.hidden);
        assertEqual(document.querySelector('.modal-backdrop'), null);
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
        if (url === RoutePath.API_PROFILE_WEBAUTHN) {
            return {status: 200, body: {credentials: []}};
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
        if (url === RoutePath.API_PROFILE_WEBAUTHN) {
            return {status: 200, body: {credentials: []}};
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
        if (url === RoutePath.API_PROFILE_WEBAUTHN) {
            return {status: 200, body: {credentials: []}};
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
        if (url === RoutePath.API_PROFILE_WEBAUTHN) {
            return {status: 200, body: {credentials: []}};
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
        if (url === RoutePath.API_PROFILE_WEBAUTHN) {
            return {status: 200, body: {credentials: []}};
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
        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]'), null);
        assertEqual(view.querySelector('.profile-recent-uploads'), null, 'settings must not render recent uploads');

        await submitForm(view.querySelector('form'));
        assertEqual(profileAttempts, 2, 'Save should retry failed profile data without an API key section');
        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]'), null);
        assertEqual(view.querySelector('.profile-recent-uploads'), null, 'settings keep recent uploads hidden after Save');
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

export async function testProfileSettingsHidesApprovedTagSuggestionsAndStillLoadsProfileData() {
    const {session, fetchMock, restore} = await createLoggedInSession();
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]'), null);
        assertEqual(
            view.querySelector('label[for="field-approvedTagSuggestions"]'),
            null,
            'Settings should not render the approved tag suggestion field label',
        );
        assertTrue(
            fetchMock.calls.some((call) => call.url === '/api/profile'),
            'Settings still loads profile data for API key status',
        );
    } finally {
        restore();
    }
}

export async function testProfileSettingsDoesNotRenderRecentUploads() {
    const recentUploads = Array.from({length: 18}, (_, index) => ({
        id: 100 + index,
        status: index === 4 ? 'pending_review' : 'accepted',
        thumbSrc: `/public/img/thumb/ab/${100 + index}.avif`,
        uploadDate: `2026-10-01 00:${String(index).padStart(2, '0')}:00`,
    }));
    const {session, restore} = await createLoggedInSession(testUser(), {
        status: 200,
        body: {approvedTagSuggestions: 2, recentUploads, hasApiKey: false},
    });
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        assertEqual(view.querySelector('.profile-recent-uploads'), null, 'settings must not render Recent Uploads');
        assertEqual(view.querySelector('.profile-recent-uploads-grid'), null);
        assertTrue(
            ![...view.querySelectorAll('h2')].some((heading) => heading.textContent === 'Recent Uploads'),
            'settings must not include a Recent Uploads heading',
        );
        assertEqual(view.querySelectorAll('.tile').length, 0, 'settings must not render upload tiles');
        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]'), null);
    } finally {
        restore();
    }
}

export async function testProfileRendersWhenProfileDataFetchFails() {
    const {session, restore} = await createLoggedInSession(testUser(), {status: 500, body: null});
    try {
        const view = createProfileView({session, navigate: () => {}});
        await settle();

        assertTrue(view.querySelector('input[name="displayName"]') !== null, 'profile form should render on fetch failure');
        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]'), null);
        assertEqual(view.querySelector('.profile-recent-uploads'), null, 'failed profile data adds no recent uploads');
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
            4,
            'only the session, profile data, share links, and security keys should have been fetched',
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
        assertEqual(view.querySelector('h1.page-title'), null, 'anonymous Settings should not render a Profile heading');
        assertTrue(view.querySelector('.notice--warning') !== null, 'anonymous users should see a login hint');
        assertTrue(view.querySelector('input[name="displayName"]') !== null, 'form should still render');
        assertEqual(view.querySelector('input[name="accessLevel"]'), null, 'anonymous users have no access level to display');
        assertEqual(view.querySelector('input[name="approvedTagSuggestions"]'), null, 'anonymous users have no count to display');
        assertEqual(view.querySelector('.profile-password'), null, 'anonymous users must not see Change password');
        assertEqual(view.querySelector('input[name="newPassword"]'), null);
        assertEqual(view.querySelector('.profile-recent-uploads'), null, 'anonymous users have no recent uploads section');
        assertEqual(view.querySelector('.profile-share-links'), null, 'anonymous users have no share links section');
        assertEqual(view.querySelector('.profile-webauthn'), null, 'anonymous users have no security keys section');
        const layout = view.querySelector('.profile-layout');
        assertTrue(layout?.classList.contains('profile-layout--single'), 'anonymous settings use a single column');
        assertEqual(layout?.querySelectorAll('.profile-column').length, 1, 'anonymous settings show only the Profile column');
        assertEqual(fetchMock.calls.length, 1, 'anonymous profiles should not fetch profile data or sections');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testHostileProfileValuesAndApiKeyRenderAsText() {
    const hostileDisplayName = '<script>window.__hostileProfile = 1</script><img src=x onerror="window.__hostileProfile = 1">Profile';
    const hostileKey = '"><svg/onload="window.__hostileProfile = 1"><script>window.__hostileProfile = 1</script>';
    const profileResponse = {
        status: 200,
        body: {
            approvedTagSuggestions: 3,
            recentUploads: [
                {id: 7, status: 'pending_review', thumbSrc: '/public/img/thumb/ab/7.avif'},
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
        assertEqual(view.querySelector('.profile-recent-uploads'), null, 'settings must not render recent uploads');

        view.querySelector('.profile-api-key-generate-button').click();
        await settle();
        assertEqual(view.querySelector('.profile-api-key-value')?.textContent, hostileKey);
        assertEqual(view.querySelector('.profile-api-key-output')?.hidden, false);

        assertNoMarkup(view.querySelector('.profile-api-key'));
        assertNoMarkup(view, 'profile view must not inject hostile markup');
        assertInertAttributes(view);
        assertEqual(window.__hostileProfile, undefined, 'hostile profile values must not execute');
    } finally {
        restore();
    }
}

function makeCredential(overrides = {}) {
    return {
        id: 'credential-1',
        name: 'Laptop key',
        createdAt: '2026-12-29 10:00:00',
        lastUsedAt: null,
        transports: ['usb'],
        ...overrides,
    };
}

function registrationCredential(id = 'new-credential') {
    return {
        id,
        rawId: Uint8Array.from([1, 2, 3]).buffer,
        type: 'public-key',
        response: {
            clientDataJSON: Uint8Array.from([4, 5, 6]).buffer,
            attestationObject: Uint8Array.from([7, 8, 9]).buffer,
            getTransports: () => ['usb'],
        },
    };
}

function assertionCredential(id = 'credential-1') {
    return {
        id,
        rawId: Uint8Array.from([10, 11, 12]).buffer,
        type: 'public-key',
        response: {
            clientDataJSON: Uint8Array.from([1, 2]).buffer,
            authenticatorData: Uint8Array.from([3, 4]).buffer,
            signature: Uint8Array.from([5, 6]).buffer,
            userHandle: null,
        },
    };
}

function webAuthnReauthOptions() {
    return {
        status: 200,
        body: {
            secondFactorRequired: true,
            publicKey: {
                challenge: 'CgsM',
                rpId: 'localhost',
                timeout: 60000,
                userVerification: 'preferred',
                allowCredentials: [{id: 'AQID', type: 'public-key', transports: ['usb']}],
            },
        },
    };
}

function webauthnRegistrationOptions(challenge = 'AQIDBA') {
    return {
        challenge,
        rp: {name: 'SmolCms', id: 'localhost'},
        user: {id: 'BwgJ', name: 'test', displayName: 'Test User'},
        pubKeyCredParams: [
            {type: 'public-key', alg: -7},
            {type: 'public-key', alg: -257},
        ],
        timeout: 60000,
        attestation: 'none',
        authenticatorSelection: {
            residentKey: 'discouraged',
            requireResidentKey: false,
            userVerification: 'preferred',
        },
        excludeCredentials: [],
    };
}

function createFakeCredentialProvider({onCreate = null, onGet = null} = {}) {
    const createCalls = [];
    const getCalls = [];
    const provider = {
        create(options) {
            createCalls.push(options);
            if (onCreate === null) {
                return registrationCredential();
            }
            return onCreate(options, createCalls.length);
        },
        get(options) {
            getCalls.push(options);
            if (onGet === null) {
                throw new Error('unexpected credentials.get call');
            }
            return onGet(options, getCalls.length);
        },
    };
    return {createCalls, getCalls, provider};
}

async function mountWebAuthnProfile({
    user = testUser(),
    profile = {status: 200, body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: false}},
    shareLinks = shareLinksResponse(),
    webauthn = {status: 200, body: {credentials: []}},
    webauthnHandler = null,
    optionsHandler = null,
    registerHandler = null,
    deleteHandler = null,
    apiKeyHandler = null,
    reauthOptions = {status: 200, body: {secondFactorRequired: false}},
    reauthHandler = null,
    passwordHandler = null,
    credentialProvider = null,
    signal = null,
    blacklistedTagsHandler = null,
    tagSuggestHandler = null,
} = {}) {
    const fetchMock = mockFetch((url, options = {}) => {
        const method = options.method ?? 'GET';
        if (url === RoutePath.API_SESSION) {
            return sessionResponse(user);
        }
        if (url === RoutePath.API_PROFILE && method === 'GET') {
            return profile;
        }
        if (url === RoutePath.API_SHARE_LINKS && method === 'GET') {
            return shareLinks;
        }
        if (url === RoutePath.API_PROFILE_WEBAUTHN && method === 'GET') {
            return webauthnHandler !== null ? webauthnHandler(options) : webauthn;
        }
        if (url === RoutePath.API_PROFILE_WEBAUTHN_OPTIONS && method === 'POST') {
            return optionsHandler !== null
                ? optionsHandler(options)
                : {status: 200, body: webauthnRegistrationOptions()};
        }
        if (url === RoutePath.API_PROFILE_WEBAUTHN_POST && method === 'POST') {
            if (registerHandler !== null) {
                return registerHandler(options);
            }
            const payload = JSON.parse(options.body);
            return {
                status: 201,
                body: {credential: makeCredential({id: payload.credential.id, name: payload.name})},
            };
        }
        if (url.startsWith(`${RoutePath.API_PROFILE_WEBAUTHN}/`) && method === 'DELETE') {
            const id = decodeURIComponent(url.slice(`${RoutePath.API_PROFILE_WEBAUTHN}/`.length));
            return deleteHandler !== null ? deleteHandler(id, options) : {status: 204, body: null};
        }
        if (url === RoutePath.API_PROFILE_API_KEY_POST && method === 'POST') {
            return apiKeyHandler !== null
                ? apiKeyHandler(options)
                : {status: 201, body: {apiKey: 'generated-secret-key'}};
        }
        if (url === RoutePath.API_PROFILE_API_KEY_DELETE && method === 'DELETE') {
            return apiKeyHandler !== null ? apiKeyHandler(options) : {status: 204, body: null};
        }
        if (url === RoutePath.API_REAUTH_OPTIONS && method === 'POST') {
            return typeof reauthOptions === 'function' ? reauthOptions(options) : reauthOptions;
        }
        if (url === RoutePath.API_REAUTH && method === 'POST') {
            return reauthHandler !== null ? reauthHandler(options) : {status: 204, body: null};
        }
        if (url === RoutePath.API_PROFILE_PASSWORD && method === 'POST') {
            return passwordHandler !== null ? passwordHandler(options) : {status: 204, body: null};
        }
        if (url === RoutePath.API_PROFILE_BLACKLISTED_TAGS && method === 'POST') {
            return blacklistedTagsHandler !== null
                ? blacklistedTagsHandler(options)
                : {status: 200, body: {blacklistedTags: []}};
        }
        if (url.startsWith(`${RoutePath.API_TAG_SUGGEST}?`)) {
            return tagSuggestHandler !== null
                ? tagSuggestHandler(url, options)
                : {status: 200, body: {tags: [], metaTags: []}};
        }
        throw new Error(`unexpected fetch of ${method} ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    const view = createProfileView({
        session,
        signal,
        navigate: () => {},
        ...(credentialProvider === null ? {} : {credentialProvider}),
    });
    return {
        view,
        session,
        fetchMock,
        restore() {
            session.dispose();
            restoreFetch();
        },
    };
}

function webAuthnSection(view) {
    const section = view.querySelector('.profile-webauthn');
    assertTrue(section !== null, 'expected the two-factor authentication section');
    return section;
}

function webAuthnRows(section) {
    return [...section.querySelectorAll('tbody tr[data-credential-id]')];
}

function webAuthnRow(section, id) {
    return webAuthnRows(section).find((row) => row.getAttribute('data-credential-id') === id) ?? null;
}

function webAuthnMessage(section) {
    return section.querySelector('[data-webauthn-feedback="action"]');
}

function webAuthnCellText(row, field) {
    return row.querySelector(`td[data-field="${field}"]`)?.textContent;
}

function deletePath(credentialId) {
    return RoutePath.API_PROFILE_WEBAUTHN_DELETE.replace('{credentialId}', encodeURIComponent(credentialId));
}

async function deleteConfirmDialog() {
    await settle(2);
    const dialog = document.querySelector('.confirm-dialog');
    assertTrue(dialog !== null, 'expected the delete confirmation dialog');
    return {
        dialog,
        message: dialog.querySelector('.modal-message')?.textContent ?? '',
        cancelButton: dialog.querySelector('.modal-cancel'),
        confirmButton: dialog.querySelector('.modal-actions .button--primary'),
    };
}

async function waitForReauthModal() {
    for (let attempt = 0; attempt < 50; attempt++) {
        const modal = document.querySelector('.modal-backdrop');
        if (modal !== null) {
            return modal;
        }
        await settle(1);
    }
    throw new Error('re-authentication modal was not opened');
}

async function submitReauthPassword(modal, password = 'correct-password-123') {
    const input = modal.querySelector('input[name="password"]');
    assertTrue(input !== null, 'expected the re-authentication password field');
    input.value = password;
    await submitForm(modal.querySelector('form.reauth-form'));
    await settle(30);
}

export async function testProfileWebAuthnSectionLoadsAndListsCredentials() {
    const pending = deferred();
    const mounted = await mountWebAuthnProfile({
        webauthnHandler: () => pending.promise,
    });
    const {view, fetchMock, restore} = mounted;
    try {
        const section = webAuthnSection(view);
        assertEqual(section.querySelector('h2')?.textContent, 'Two-factor authentication');
        assertTrue(
            section.querySelector('.profile-webauthn-note')?.textContent
                .includes('Removing your last key disables two-factor authentication for future logins.'),
            'the section should warn about removing the last key',
        );
        const status = section.querySelector('.profile-webauthn-status');
        const tableWrap = section.querySelector('.profile-webauthn-table-wrap');
        const empty = section.querySelector('.profile-webauthn-empty');
        const loadError = section.querySelector('.profile-webauthn-load-error');
        const addButton = section.querySelector('.profile-webauthn-add');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        assertTrue(input !== null, 'the add form should have a security key name field');
        assertEqual(addButton?.textContent, 'Add security key');
        assertEqual(status?.textContent, 'Loading security keys…');
        assertFalse(status?.hidden);
        assertTrue(empty?.hidden);
        assertTrue(loadError?.hidden);
        assertTrue(tableWrap?.hidden);
        assertTrue(webAuthnMessage(section)?.hidden);
        assertTrue(addButton?.disabled, 'adding a key should wait for the list load');
        assertTrue(input?.disabled, 'the name field should be disabled while loading');
        assertEqual(webAuthnRows(section).length, 0);

        pending.resolve({
            status: 200,
            body: {
                credentials: [
                    makeCredential({
                        id: 'key-2',
                        name: 'Backup key',
                        createdAt: '2026-12-30 08:00:00',
                        lastUsedAt: '2026-12-30 09:15:00',
                    }),
                    makeCredential({
                        id: 'key-1',
                        name: 'Laptop key',
                        createdAt: '2026-12-29 10:00:00',
                        lastUsedAt: null,
                    }),
                    {id: '', name: 'Invalid key', createdAt: '2026-12-30 08:00:00', lastUsedAt: null},
                ],
            },
        });
        await settle();

        assertTrue(status?.hidden);
        assertTrue(empty?.hidden);
        assertTrue(loadError?.hidden);
        assertFalse(tableWrap?.hidden);
        assertFalse(addButton?.disabled);
        assertFalse(input?.disabled);
        const table = section.querySelector('table.profile-webauthn-table');
        assertEqual(table?.getAttribute('aria-label'), 'Registered security keys');
        const headers = [...section.querySelectorAll('thead th')];
        assertDeepEqual(
            headers.map((header) => header.textContent),
            ['Name', 'Created', 'Last used', 'Actions'],
        );
        for (const header of headers) {
            assertEqual(header.getAttribute('scope'), 'col');
        }
        const rows = webAuthnRows(section);
        assertDeepEqual(
            rows.map((row) => row.getAttribute('data-credential-id')),
            ['key-2', 'key-1'],
            'credentials should render in server order and skip invalid entries',
        );
        const first = webAuthnRow(section, 'key-2');
        assertEqual(webAuthnCellText(first, 'name'), 'Backup key');
        assertEqual(webAuthnCellText(first, 'created'), '2026-12-30 08:00:00');
        assertEqual(webAuthnCellText(first, 'lastUsed'), '2026-12-30 09:15:00');
        const second = webAuthnRow(section, 'key-1');
        assertEqual(webAuthnCellText(second, 'name'), 'Laptop key');
        assertEqual(webAuthnCellText(second, 'lastUsed'), 'Never');
        for (const row of rows) {
            const deleteButton = row.querySelector('.profile-webauthn-delete');
            assertEqual(deleteButton?.textContent, 'Delete');
            assertEqual(deleteButton?.getAttribute('type'), 'button');
            assertTrue(deleteButton?.classList.contains('button--danger'));
        }
        assertEqual(
            fetchMock.calls.filter(
                (call) => call.url === RoutePath.API_PROFILE_WEBAUTHN
                    && (call.options.method ?? 'GET') === 'GET',
            ).length,
            1,
        );
    } finally {
        restore();
    }
}

export async function testProfileWebAuthnSectionShowsEmptyState() {
    const mounted = await mountWebAuthnProfile();
    const {view, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        assertTrue(section.querySelector('.profile-webauthn-status')?.hidden);
        assertTrue(section.querySelector('.profile-webauthn-load-error')?.hidden);
        assertTrue(section.querySelector('.profile-webauthn-table-wrap')?.hidden);
        const empty = section.querySelector('.profile-webauthn-empty');
        assertFalse(empty?.hidden);
        assertEqual(empty?.textContent, 'No security keys registered.');
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);
        assertEqual(webAuthnRows(section).length, 0);
    } finally {
        restore();
    }
}

export async function testProfileWebAuthnLoadErrorShowsRetryAndRecovers() {
    let attempts = 0;
    const retryDeferred = deferred();
    const mounted = await mountWebAuthnProfile({
        webauthnHandler: () => {
            attempts++;
            if (attempts === 1) {
                return {status: 500, body: null};
            }
            return retryDeferred.promise;
        },
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const status = section.querySelector('.profile-webauthn-status');
        const error = section.querySelector('.profile-webauthn-load-error');
        const errorText = section.querySelector('.profile-webauthn-load-error-text');
        const retry = section.querySelector('.profile-webauthn-retry');
        assertTrue(status?.hidden);
        assertFalse(error?.hidden);
        assertEqual(errorText?.textContent, 'Something went wrong on the server. Please try again later.');
        assertEqual(retry?.textContent, 'Retry');
        assertFalse(retry?.disabled);
        assertTrue(section.querySelector('.profile-webauthn-empty')?.hidden);
        assertTrue(section.querySelector('.profile-webauthn-table-wrap')?.hidden);
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);

        retry.click();
        await settle(2);
        assertEqual(attempts, 2);
        assertTrue(error?.hidden);
        assertFalse(status?.hidden);
        assertEqual(status?.textContent, 'Loading security keys…');
        assertTrue(retry?.disabled);
        retry.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await settle(2);
        assertEqual(attempts, 2, 'duplicate Retry clicks while loading must not send another request');

        retryDeferred.resolve({
            status: 200,
            body: {credentials: [makeCredential({id: 'key-1', name: 'Recovered key'})]},
        });
        await settle();
        assertTrue(status?.hidden);
        assertTrue(error?.hidden);
        assertFalse(section.querySelector('.profile-webauthn-table-wrap')?.hidden);
        assertEqual(webAuthnRows(section).length, 1);
        assertEqual(webAuthnCellText(webAuthnRow(section, 'key-1'), 'name'), 'Recovered key');
    } finally {
        restore();
    }
}

export async function testMalformedWebAuthnResponseShowsErrorAndRetryRecovers() {
    let malformed = true;
    const mounted = await mountWebAuthnProfile({
        webauthnHandler: () => malformed
            ? {status: 200, body: {credentials: 'invalid'}}
            : {status: 200, body: {credentials: [makeCredential({id: 'key-31', name: 'Recovered'})]}},
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        assertTrue(section.querySelector('.profile-webauthn-status')?.hidden);
        assertFalse(section.querySelector('.profile-webauthn-load-error')?.hidden);
        assertEqual(
            section.querySelector('.profile-webauthn-load-error-text')?.textContent,
            'Something went wrong. Please try again.',
        );
        assertTrue(section.querySelector('.profile-webauthn-empty')?.hidden);
        assertTrue(section.querySelector('.profile-webauthn-table-wrap')?.hidden);

        malformed = false;
        section.querySelector('.profile-webauthn-retry').click();
        await settle();
        assertTrue(section.querySelector('.profile-webauthn-load-error')?.hidden);
        assertTrue(section.querySelector('.profile-webauthn-status')?.hidden);
        assertEqual(webAuthnRows(section).length, 1);
        assertEqual(webAuthnCellText(webAuthnRow(section, 'key-31'), 'name'), 'Recovered');
    } finally {
        restore();
    }
}

export async function testAddingSecurityKeyRequiresValidNameWithinLimit() {
    const fake = createFakeCredentialProvider();
    let optionsRequests = 0;
    let registerRequests = 0;
    const mounted = await mountWebAuthnProfile({
        credentialProvider: fake.provider,
        optionsHandler: () => {
            optionsRequests++;
            return {status: 200, body: webauthnRegistrationOptions()};
        },
        registerHandler: () => {
            registerRequests++;
            return {status: 201, body: {credential: makeCredential({id: 'new-key'})}};
        },
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const form = section.querySelector('.profile-webauthn-add-form');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        const error = section.querySelector('.field-error');

        input.value = '   ';
        await submitForm(form);
        assertFalse(error?.hidden);
        assertEqual(error?.textContent, 'Security key name is required.');
        assertEqual(input?.getAttribute('aria-invalid'), 'true');
        assertEqual(optionsRequests, 0, 'blank names must not request registration options');
        assertEqual(fake.createCalls.length, 0);
        assertEqual(registerRequests, 0);

        input.value = 'a'.repeat(LIMITS.webauthnCredentialNameMax + 1);
        await submitForm(form);
        assertFalse(error?.hidden);
        assertEqual(
            error?.textContent,
            `Security key name must be at most ${LIMITS.webauthnCredentialNameMax} characters.`,
        );
        assertEqual(optionsRequests, 0, 'overlong names must not request registration options');
        assertEqual(fake.createCalls.length, 0);
        assertEqual(registerRequests, 0);
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);
        assertFalse(input?.disabled);
    } finally {
        restore();
    }
}

export async function testAddingMultipleSecurityKeysRunsCeremonyAndUpdatesList() {
    const fake = createFakeCredentialProvider({
        onCreate: (options, callNumber) => registrationCredential(`new-key-${callNumber}`),
    });
    const pendingFirstRegister = deferred();
    let optionsRequests = 0;
    let registerRequests = 0;
    const mounted = await mountWebAuthnProfile({
        webauthn: {status: 200, body: {credentials: [makeCredential({id: 'key-existing', name: 'Existing key'})]}},
        credentialProvider: fake.provider,
        optionsHandler: () => {
            optionsRequests++;
            return {
                status: 200,
                body: webauthnRegistrationOptions(optionsRequests === 1 ? 'AQIDBA' : 'BQYHCA'),
            };
        },
        registerHandler: (options) => {
            registerRequests++;
            const payload = JSON.parse(options.body);
            if (registerRequests === 1) {
                return pendingFirstRegister.promise;
            }
            return {
                status: 201,
                body: {
                    credential: makeCredential({
                        id: payload.credential.id,
                        name: payload.name,
                        createdAt: '2026-12-30 11:00:00',
                    }),
                },
            };
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const form = section.querySelector('.profile-webauthn-add-form');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        const addButton = section.querySelector('.profile-webauthn-add');
        const existingDelete = webAuthnRow(section, 'key-existing').querySelector('.profile-webauthn-delete');

        input.value = '  Office key  ';
        await submitForm(form);
        await settle(2);
        assertEqual(optionsRequests, 1);
        assertEqual(registerRequests, 1);
        assertEqual(fake.createCalls.length, 1);
        assertTrue(addButton.disabled, 'the add button should be disabled while registering');
        assertTrue(input.disabled, 'the name field should be disabled while registering');
        assertTrue(existingDelete.disabled, 'row actions should be disabled while registering');
        const optionsCall = fetchMock.calls.find(
            (call) => call.url === RoutePath.API_PROFILE_WEBAUTHN_OPTIONS && call.options.method === 'POST',
        );
        assertDeepEqual(JSON.parse(optionsCall.options.body), {});
        const publicKey = fake.createCalls[0].publicKey;
        assertTrue(publicKey.challenge instanceof ArrayBuffer);
        assertDeepEqual([...new Uint8Array(publicKey.challenge)], [1, 2, 3, 4]);
        const firstRegister = fetchMock.calls.find(
            (call) => call.url === RoutePath.API_PROFILE_WEBAUTHN_POST && call.options.method === 'POST',
        );
        assertDeepEqual(JSON.parse(firstRegister.options.body), {
            name: 'Office key',
            credential: {
                id: 'new-key-1',
                rawId: bytesToBase64Url(Uint8Array.from([1, 2, 3])),
                type: 'public-key',
                response: {
                    clientDataJSON: bytesToBase64Url(Uint8Array.from([4, 5, 6])),
                    attestationObject: bytesToBase64Url(Uint8Array.from([7, 8, 9])),
                    transports: ['usb'],
                },
            },
        });

        pendingFirstRegister.resolve({
            status: 201,
            body: {
                credential: makeCredential({
                    id: 'new-key-1',
                    name: 'Office key',
                    createdAt: '2026-12-30 10:30:00',
                }),
            },
        });
        await settle(30);
        assertEqual(input.value, '', 'successful add should clear the name field');
        assertTrue(section.querySelector('.field-error')?.hidden);
        assertEqual(webAuthnMessage(section)?.textContent, 'Security key added.');
        assertTrue(webAuthnMessage(section)?.classList.contains('form-message--success'));
        assertFalse(webAuthnMessage(section)?.hidden);
        assertDeepEqual(
            webAuthnRows(section).map((row) => row.getAttribute('data-credential-id')),
            ['new-key-1', 'key-existing'],
        );
        assertFalse(addButton.disabled);
        assertFalse(input.disabled);
        assertFalse(webAuthnRow(section, 'key-existing').querySelector('.profile-webauthn-delete').disabled);

        input.value = 'Backup key';
        await submitForm(form);
        await settle(30);
        assertEqual(optionsRequests, 2);
        assertEqual(fake.createCalls.length, 2);
        assertDeepEqual([...new Uint8Array(fake.createCalls[1].publicKey.challenge)], [5, 6, 7, 8]);
        assertEqual(registerRequests, 2);
        const registerCalls = fetchMock.calls.filter(
            (call) => call.url === RoutePath.API_PROFILE_WEBAUTHN_POST && call.options.method === 'POST',
        );
        const secondPayload = JSON.parse(registerCalls[1].options.body);
        assertEqual(secondPayload.name, 'Backup key');
        assertEqual(secondPayload.credential.id, 'new-key-2');
        assertDeepEqual(
            webAuthnRows(section).map((row) => row.getAttribute('data-credential-id')),
            ['new-key-2', 'new-key-1', 'key-existing'],
            'adding multiple named keys should keep every key in the list',
        );
        assertEqual(input.value, '');
        assertEqual(webAuthnMessage(section)?.textContent, 'Security key added.');
        assertEqual(
            fetchMock.calls.filter((call) => call.url === RoutePath.API_REAUTH_OPTIONS).length,
            0,
            'a fresh session should not need re-authentication',
        );
    } finally {
        restore();
    }
}

export async function testAddingSecurityKeyWithoutSecondFactorRetriesSameCredentialWithPasswordOnly() {
    const fake = createFakeCredentialProvider({
        onCreate: () => registrationCredential('new-key-1'),
    });
    let registerRequests = 0;
    const mounted = await mountWebAuthnProfile({
        credentialProvider: fake.provider,
        registerHandler: (options) => {
            registerRequests++;
            if (registerRequests === 1) {
                return {status: 428, body: null};
            }
            const payload = JSON.parse(options.body);
            return {
                status: 201,
                body: {
                    credential: makeCredential({
                        id: payload.credential.id,
                        name: payload.name,
                        createdAt: '2026-12-30 12:00:00',
                    }),
                },
            };
        },
        reauthOptions: {status: 200, body: {secondFactorRequired: false}},
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const form = section.querySelector('.profile-webauthn-add-form');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        input.value = 'Work key';
        await submitForm(form);
        await settle(5);
        assertEqual(registerRequests, 1);
        assertEqual(fake.createCalls.length, 1);

        const modal = await waitForReauthModal();
        assertEqual(modal.querySelector('.reauth-submit')?.textContent, 'Verify password');
        await submitReauthPassword(modal);

        assertEqual(registerRequests, 2, 'password-only re-authentication should retry registration once');
        assertEqual(fake.createCalls.length, 1, 'the browser registration response must be reused');
        assertEqual(fake.getCalls.length, 0, 'no WebAuthn assertion should be requested without an enrolled method');
        const optionsCalls = fetchMock.calls.filter(
            (call) => call.url === RoutePath.API_REAUTH_OPTIONS && call.options.method === 'POST',
        );
        assertEqual(optionsCalls.length, 1);
        assertDeepEqual(JSON.parse(optionsCalls[0].options.body), {});
        const reauthCalls = fetchMock.calls.filter(
            (call) => call.url === RoutePath.API_REAUTH && call.options.method === 'POST',
        );
        assertEqual(reauthCalls.length, 1);
        assertDeepEqual(JSON.parse(reauthCalls[0].options.body), {password: 'correct-password-123'});
        const registerCalls = fetchMock.calls.filter(
            (call) => call.url === RoutePath.API_PROFILE_WEBAUTHN_POST && call.options.method === 'POST',
        );
        assertEqual(registerCalls.length, 2);
        assertEqual(
            registerCalls[0].options.body,
            registerCalls[1].options.body,
            'the retry should reuse the identical registration credential and body',
        );
        assertEqual(input.value, '');
        const message = webAuthnMessage(section);
        assertEqual(message?.textContent, 'Security key added.');
        assertTrue(message?.classList.contains('form-message--success'));
        assertFalse(message?.hidden);
        assertDeepEqual(
            webAuthnRows(section).map((row) => row.getAttribute('data-credential-id')),
            ['new-key-1'],
        );
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);
        assertEqual(document.querySelector('.modal-backdrop'), null);
    } finally {
        restore();
    }
}

export async function testAddingSecurityKeyRetriesAfter428WithSameCredential() {
    const fake = createFakeCredentialProvider({
        onCreate: () => registrationCredential('new-key-1'),
        onGet: () => assertionCredential('credential-1'),
    });
    let registerRequests = 0;
    const mounted = await mountWebAuthnProfile({
        credentialProvider: fake.provider,
        registerHandler: (options) => {
            registerRequests++;
            if (registerRequests === 1) {
                return {status: 428, body: null};
            }
            const payload = JSON.parse(options.body);
            return {
                status: 201,
                body: {
                    credential: makeCredential({
                        id: payload.credential.id,
                        name: payload.name,
                        createdAt: '2026-12-30 12:00:00',
                    }),
                },
            };
        },
        reauthOptions: {
            status: 200,
            body: {
                secondFactorRequired: true,
                publicKey: {
                    challenge: 'CgsM',
                    rpId: 'localhost',
                    timeout: 60000,
                    userVerification: 'preferred',
                    allowCredentials: [{id: 'AQID', type: 'public-key', transports: ['usb']}],
                },
            },
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const form = section.querySelector('.profile-webauthn-add-form');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        input.value = 'Work key';
        await submitForm(form);
        await settle(5);
        assertEqual(registerRequests, 1);
        assertEqual(fake.createCalls.length, 1);
        assertTrue(webAuthnRow(section, 'new-key-1') === null);
        assertTrue(section.querySelector('.profile-webauthn-add')?.disabled);

        const modal = await waitForReauthModal();
        await submitReauthPassword(modal);

        assertEqual(registerRequests, 2, 're-authentication should retry the registration once');
        assertEqual(fake.createCalls.length, 1, 'the browser registration response must be reused');
        assertEqual(fake.getCalls.length, 1, 'second-factor re-authentication should request an assertion');
        assertTrue(fake.getCalls[0].publicKey.challenge instanceof ArrayBuffer);
        const reauthCall = fetchMock.calls.find(
            (call) => call.url === RoutePath.API_REAUTH && call.options.method === 'POST',
        );
        assertTrue(reauthCall !== undefined);
        const reauthPayload = JSON.parse(reauthCall.options.body);
        assertEqual(reauthPayload.password, 'correct-password-123');
        assertDeepEqual(reauthPayload.credential, {
            id: 'credential-1',
            rawId: bytesToBase64Url(Uint8Array.from([10, 11, 12])),
            type: 'public-key',
            response: {
                clientDataJSON: bytesToBase64Url(Uint8Array.from([1, 2])),
                authenticatorData: bytesToBase64Url(Uint8Array.from([3, 4])),
                signature: bytesToBase64Url(Uint8Array.from([5, 6])),
            },
        });
        const registerCalls = fetchMock.calls.filter(
            (call) => call.url === RoutePath.API_PROFILE_WEBAUTHN_POST && call.options.method === 'POST',
        );
        assertEqual(registerCalls.length, 2);
        assertEqual(registerCalls[0].options.body, registerCalls[1].options.body);
        assertEqual(input.value, '');
        assertEqual(webAuthnMessage(section)?.textContent, 'Security key added.');
        assertDeepEqual(
            webAuthnRows(section).map((row) => row.getAttribute('data-credential-id')),
            ['new-key-1'],
        );
        assertEqual(document.querySelector('.modal-backdrop'), null);
    } finally {
        restore();
    }
}

export async function testAddingSecurityKeyRestartsFlowAfterExpiredChallenge() {
    const fake = createFakeCredentialProvider({
        onCreate: (options, callNumber) => registrationCredential(`new-key-${callNumber}`),
    });
    let optionsRequests = 0;
    let registerRequests = 0;
    const mounted = await mountWebAuthnProfile({
        credentialProvider: fake.provider,
        optionsHandler: () => {
            optionsRequests++;
            return {status: 200, body: webauthnRegistrationOptions()};
        },
        registerHandler: (options) => {
            registerRequests++;
            if (registerRequests === 1) {
                return {status: 428, body: null};
            }
            if (registerRequests === 2) {
                return {status: 400, body: null};
            }
            const payload = JSON.parse(options.body);
            return {
                status: 201,
                body: {credential: makeCredential({id: payload.credential.id, name: payload.name})},
            };
        },
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const form = section.querySelector('.profile-webauthn-add-form');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        const message = webAuthnMessage(section);
        input.value = 'Travel key';
        await submitForm(form);
        await settle(5);

        const modal = await waitForReauthModal();
        await submitReauthPassword(modal);

        assertEqual(optionsRequests, 1);
        assertEqual(fake.createCalls.length, 1);
        assertEqual(registerRequests, 2);
        assertEqual(webAuthnRows(section).length, 0);
        assertFalse(message.hidden);
        assertTrue(message.classList.contains('form-message--error'));
        assertEqual(
            message.textContent,
            'The security key registration expired or was invalid. Please try again.',
        );
        assertEqual(input.value, 'Travel key');
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);

        await submitForm(form);
        await settle(30);
        assertEqual(optionsRequests, 2, 'retrying after an expired challenge must request fresh options');
        assertEqual(fake.createCalls.length, 2, 'retrying should create a new credential response');
        assertEqual(registerRequests, 3);
        assertEqual(input.value, '');
        assertTrue(message.classList.contains('form-message--success'));
        assertEqual(message.textContent, 'Security key added.');
        assertDeepEqual(
            webAuthnRows(section).map((row) => row.getAttribute('data-credential-id')),
            ['new-key-2'],
        );
    } finally {
        restore();
    }
}

export async function testAddingSecurityKeyShowsDuplicateCredentialError() {
    const fake = createFakeCredentialProvider();
    let conflict = true;
    const mounted = await mountWebAuthnProfile({
        credentialProvider: fake.provider,
        registerHandler: (options) => {
            if (conflict) {
                return {status: 409, body: null};
            }
            const payload = JSON.parse(options.body);
            return {
                status: 201,
                body: {credential: makeCredential({id: payload.credential.id, name: payload.name})},
            };
        },
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const form = section.querySelector('.profile-webauthn-add-form');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        const message = webAuthnMessage(section);
        input.value = 'Duplicate key';
        await submitForm(form);
        await settle(30);

        assertEqual(webAuthnRows(section).length, 0);
        assertFalse(message.hidden);
        assertTrue(message.classList.contains('form-message--error'));
        assertEqual(message.textContent, 'This security key is already registered.');
        assertEqual(input.value, 'Duplicate key');
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);
        assertEqual(fake.createCalls.length, 1);

        conflict = false;
        await submitForm(form);
        await settle(30);
        assertEqual(fake.createCalls.length, 2);
        assertEqual(input.value, '');
        assertTrue(message.classList.contains('form-message--success'));
        assertEqual(webAuthnRows(section).length, 1);
    } finally {
        restore();
    }
}

export async function testAddingSecurityKeyShowsCancelledAndUnsupportedErrors() {
    const cancelledFake = createFakeCredentialProvider({
        onCreate: () => Promise.reject(new DOMException('cancelled', 'NotAllowedError')),
    });
    const cancelled = await mountWebAuthnProfile({credentialProvider: cancelledFake.provider});
    try {
        await settle();
        const section = webAuthnSection(cancelled.view);
        const form = section.querySelector('.profile-webauthn-add-form');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        const message = webAuthnMessage(section);
        input.value = 'Cancelled key';
        await submitForm(form);
        await settle(30);
        assertEqual(cancelledFake.createCalls.length, 1);
        assertEqual(
            cancelled.fetchMock.calls.filter(
                (call) => call.url === RoutePath.API_PROFILE_WEBAUTHN_POST && call.options.method === 'POST',
            ).length,
            0,
            'cancelled registration must not post a credential',
        );
        assertFalse(message.hidden);
        assertTrue(message.classList.contains('form-message--error'));
        assertEqual(message.textContent, 'Security key registration was cancelled.');
        assertEqual(input.value, 'Cancelled key');
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);
        assertFalse(input.disabled);
    } finally {
        cancelled.restore();
    }

    const descriptor = Object.getOwnPropertyDescriptor(globalThis, 'PublicKeyCredential');
    const unsupported = await mountWebAuthnProfile();
    try {
        await settle();
        Object.defineProperty(globalThis, 'PublicKeyCredential', {
            value: undefined,
            configurable: true,
            writable: true,
        });
        const section = webAuthnSection(unsupported.view);
        const form = section.querySelector('.profile-webauthn-add-form');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        const message = webAuthnMessage(section);
        input.value = 'Unsupported key';
        await submitForm(form);
        await settle(30);
        assertEqual(
            unsupported.fetchMock.calls.filter(
                (call) => call.url === RoutePath.API_PROFILE_WEBAUTHN_POST && call.options.method === 'POST',
            ).length,
            0,
            'unsupported browsers must not post a credential',
        );
        assertFalse(message.hidden);
        assertTrue(message.classList.contains('form-message--error'));
        assertEqual(message.textContent, 'Security keys are not supported in this browser.');
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);
    } finally {
        if (descriptor === undefined) {
            delete globalThis.PublicKeyCredential;
        } else {
            Object.defineProperty(globalThis, 'PublicKeyCredential', descriptor);
        }
        unsupported.restore();
    }
}

export async function testDeletingSecurityKeysConfirmsHandlesPendingAnd404() {
    const pendingDelete = deferred();
    const deleteRequests = [];
    const mounted = await mountWebAuthnProfile({
        webauthn: {
            status: 200,
            body: {
                credentials: [
                    makeCredential({id: 'key-1', name: 'First key'}),
                    makeCredential({id: 'key-2', name: 'Second key'}),
                ],
            },
        },
        deleteHandler: (id, options) => {
            deleteRequests.push({id, options});
            if (id === 'key-1') {
                return pendingDelete.promise;
            }
            return {status: 404, body: null};
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        assertEqual(webAuthnRows(section).length, 2);

        webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').click();
        let confirm = await deleteConfirmDialog();
        assertTrue(confirm.message.includes('First key'), 'the confirmation should identify the key');
        assertTrue(confirm.message.includes('can no longer be used to sign in'));
        assertFalse(confirm.message.includes('last security key'));
        assertEqual(confirm.confirmButton.textContent, 'Delete security key');
        assertEqual(confirm.cancelButton.textContent, 'Keep security key');
        assertTrue(webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').disabled);
        assertTrue(webAuthnRow(section, 'key-2').querySelector('.profile-webauthn-delete').disabled);
        assertTrue(section.querySelector('.profile-webauthn-add').disabled);
        assertEqual(deleteRequests.length, 0, 'confirmation must precede DELETE');
        confirm.cancelButton.click();
        await settle();
        assertEqual(document.querySelector('.confirm-dialog'), null);
        assertEqual(deleteRequests.length, 0, 'cancelling must not delete');
        assertFalse(webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').disabled);
        assertFalse(webAuthnRow(section, 'key-2').querySelector('.profile-webauthn-delete').disabled);
        assertFalse(section.querySelector('.profile-webauthn-add').disabled);

        webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').click();
        confirm = await deleteConfirmDialog();
        confirm.confirmButton.click();
        await settle(2);
        assertEqual(deleteRequests.length, 1);
        assertEqual(deleteRequests[0].id, 'key-1');
        const pendingRow = webAuthnRow(section, 'key-1');
        assertTrue(pendingRow.querySelector('.profile-webauthn-delete').disabled);
        assertEqual(pendingRow.getAttribute('aria-busy'), 'true');
        assertTrue(webAuthnRow(section, 'key-2').querySelector('.profile-webauthn-delete').disabled);
        assertTrue(section.querySelector('.profile-webauthn-add').disabled);
        pendingRow.querySelector('.profile-webauthn-delete')
            .dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await settle(2);
        assertEqual(document.querySelector('.confirm-dialog'), null, 'double delete must not open another confirm');
        assertEqual(deleteRequests.length, 1, 'double delete must not send another request');
        assertEqual(webAuthnRow(section, 'key-1'), pendingRow, 'the row stays until delete completes');

        pendingDelete.resolve({status: 204, body: null});
        await settle(30);
        assertEqual(webAuthnRow(section, 'key-1'), null, '204 must remove the deleted row');
        assertEqual(webAuthnRows(section).length, 1);
        assertEqual(webAuthnMessage(section)?.textContent, 'Security key deleted.');
        assertTrue(webAuthnMessage(section)?.classList.contains('form-message--success'));
        assertFalse(webAuthnRow(section, 'key-2').querySelector('.profile-webauthn-delete').disabled);
        assertFalse(section.querySelector('.profile-webauthn-add').disabled);
        const deleteCall = fetchMock.calls.find(
            (call) => call.url === deletePath('key-1') && call.options.method === 'DELETE',
        );
        assertTrue(deleteCall !== undefined);
        assertEqual(new URL(deleteCall.url, 'http://localhost').pathname, deletePath('key-1'));

        webAuthnRow(section, 'key-2').querySelector('.profile-webauthn-delete').click();
        confirm = await deleteConfirmDialog();
        assertTrue(
            confirm.message.includes('last security key')
                && confirm.message.includes('disables two-factor authentication for future logins'),
            'deleting the last key must warn that 2FA will be disabled for future logins',
        );
        confirm.confirmButton.click();
        await settle(30);
        assertEqual(deleteRequests.length, 2);
        assertEqual(deleteRequests[1].id, 'key-2');
        assertEqual(webAuthnRow(section, 'key-2'), null, '404 must also remove the row');
        assertEqual(webAuthnRows(section).length, 0);
        assertTrue(section.querySelector('.profile-webauthn-table-wrap')?.hidden);
        assertFalse(section.querySelector('.profile-webauthn-empty')?.hidden);
        assertEqual(section.querySelector('.profile-webauthn-empty')?.textContent, 'No security keys registered.');
        assertEqual(webAuthnMessage(section)?.textContent, 'Security key deleted.');
        assertTrue(webAuthnMessage(section)?.classList.contains('form-message--success'));
    } finally {
        restore();
    }
}

export async function testDeletingSecurityKeyErrorsKeepRowAndReenableActions() {
    let behavior = '500';
    const deleteRequests = [];
    const mounted = await mountWebAuthnProfile({
        webauthn: {status: 200, body: {credentials: [makeCredential({id: 'key-1'})]}},
        deleteHandler: (id) => {
            deleteRequests.push(id);
            if (behavior === 'network') {
                throw new Error('offline');
            }
            return {status: Number(behavior), body: null};
        },
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const message = webAuthnMessage(section);
        for (const [mode, expectedMessage] of [
            ['500', 'Something went wrong on the server. Please try again later.'],
            ['403', 'You do not have permission to do that.'],
            ['network', 'Something went wrong. Please try again.'],
        ]) {
            behavior = mode;
            const deleteButton = webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete');
            assertFalse(deleteButton.disabled);
            deleteButton.click();
            const confirm = await deleteConfirmDialog();
            confirm.confirmButton.click();
            await settle(30);
            assertTrue(webAuthnRow(section, 'key-1') !== null, `${mode} must keep the row`);
            assertFalse(message.hidden);
            assertTrue(message.classList.contains('form-message--error'));
            assertEqual(message.textContent, expectedMessage);
            assertTrue(section.querySelector('.profile-webauthn-load-error')?.hidden);
            assertFalse(section.querySelector('.profile-webauthn-table-wrap')?.hidden);
            assertFalse(webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').disabled);
            assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);
            assertEqual(webAuthnRow(section, 'key-1').getAttribute('aria-busy'), null);
        }
        assertEqual(deleteRequests.length, 3);

        behavior = '204';
        webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').click();
        const confirm = await deleteConfirmDialog();
        confirm.confirmButton.click();
        await settle(30);
        assertEqual(deleteRequests.length, 4);
        assertEqual(webAuthnRow(section, 'key-1'), null);
        assertFalse(section.querySelector('.profile-webauthn-empty')?.hidden);
        assertEqual(message.textContent, 'Security key deleted.');
        assertTrue(message.classList.contains('form-message--success'));
    } finally {
        restore();
    }
}

export async function testDeletingSecurityKeyHandles428CancelAndReauthRetry() {
    let deleteRequests = 0;
    const mounted = await mountWebAuthnProfile({
        webauthn: {status: 200, body: {credentials: [makeCredential({id: 'key-1', name: 'Remove me'})]}},
        deleteHandler: () => {
            deleteRequests++;
            if (deleteRequests <= 2) {
                return {status: 428, body: null};
            }
            return {status: 204, body: null};
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const message = webAuthnMessage(section);
        webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').click();
        let confirm = await deleteConfirmDialog();
        confirm.confirmButton.click();
        await settle(5);
        assertEqual(deleteRequests, 1);
        let modal = await waitForReauthModal();
        modal.querySelector('.modal-cancel').click();
        await settle(30);
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertEqual(deleteRequests, 1, 'cancelled re-authentication must not retry DELETE');
        assertTrue(webAuthnRow(section, 'key-1') !== null);
        assertFalse(message.hidden);
        assertEqual(message.textContent, 'Re-authentication was cancelled.');
        assertFalse(webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').disabled);
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);

        webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').click();
        confirm = await deleteConfirmDialog();
        confirm.confirmButton.click();
        await settle(5);
        assertEqual(deleteRequests, 2);
        modal = await waitForReauthModal();
        await submitReauthPassword(modal);

        assertEqual(deleteRequests, 3, 're-authentication should retry DELETE once');
        const reauthCall = fetchMock.calls.find(
            (call) => call.url === RoutePath.API_REAUTH && call.options.method === 'POST',
        );
        assertDeepEqual(JSON.parse(reauthCall.options.body), {password: 'correct-password-123'});
        assertEqual(webAuthnRow(section, 'key-1'), null);
        assertFalse(section.querySelector('.profile-webauthn-empty')?.hidden);
        assertEqual(message.textContent, 'Security key deleted.');
        assertTrue(message.classList.contains('form-message--success'));
        assertFalse(section.querySelector('.profile-webauthn-add')?.disabled);
        assertEqual(document.querySelector('.modal-backdrop'), null);
    } finally {
        restore();
    }
}

export async function testAbortingWebAuthnLoadIgnoresStaleResponse() {
    const controller = new AbortController();
    const loadDeferred = deferred();
    let seenSignal = null;
    const mounted = await mountWebAuthnProfile({
        signal: controller.signal,
        webauthnHandler: (options) => {
            seenSignal = options.signal;
            return new Promise((resolve, reject) => {
                options.signal?.addEventListener('abort', () => {
                    reject(new DOMException('The operation was aborted.', 'AbortError'));
                });
                void loadDeferred.promise.then(resolve, reject);
            });
        },
    });
    const {view, restore} = mounted;
    try {
        assertEqual(seenSignal, controller.signal, 'security key reads must forward the view signal');
        const section = webAuthnSection(view);
        assertFalse(section.querySelector('.profile-webauthn-status')?.hidden);

        controller.abort();
        await settle();
        loadDeferred.resolve({
            status: 200,
            body: {credentials: [makeCredential({id: 'key-1', name: 'Stale key'})]},
        });
        await settle();
        assertEqual(webAuthnRows(section).length, 0, 'stale response after abort must not render rows');
        assertTrue(section.querySelector('.profile-webauthn-load-error')?.hidden);
        assertTrue(section.querySelector('.profile-webauthn-empty')?.hidden);
        assertTrue(section.querySelector('.profile-webauthn-table-wrap')?.hidden);
        assertTrue(webAuthnMessage(section)?.hidden);
    } finally {
        restore();
    }
}

export async function testAbortingWebAuthnConfirmAndDeleteIgnoresStaleResponses() {
    const confirmController = new AbortController();
    const confirmDeletes = [];
    const confirmation = await mountWebAuthnProfile({
        signal: confirmController.signal,
        webauthn: {status: 200, body: {credentials: [makeCredential({id: 'key-1'})]}},
        deleteHandler: (id) => {
            confirmDeletes.push(id);
            return {status: 204, body: null};
        },
    });
    try {
        await settle();
        const section = webAuthnSection(confirmation.view);
        webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').click();
        await deleteConfirmDialog();
        assertTrue(document.querySelector('.modal-backdrop') !== null);
        confirmController.abort();
        await settle();
        assertEqual(document.querySelector('.confirm-dialog'), null, 'abort must close the confirmation dialog');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertEqual(confirmDeletes.length, 0, 'aborted confirmation must not send DELETE');
    } finally {
        confirmation.restore();
    }

    const deleteController = new AbortController();
    const pendingDelete = deferred();
    const deleteRequests = [];
    const pendingMount = await mountWebAuthnProfile({
        signal: deleteController.signal,
        webauthn: {status: 200, body: {credentials: [makeCredential({id: 'key-1'})]}},
        deleteHandler: (id) => {
            deleteRequests.push(id);
            return pendingDelete.promise;
        },
    });
    try {
        await settle();
        const section = webAuthnSection(pendingMount.view);
        webAuthnRow(section, 'key-1').querySelector('.profile-webauthn-delete').click();
        const confirm = await deleteConfirmDialog();
        confirm.confirmButton.click();
        await settle(2);
        assertEqual(deleteRequests.length, 1);
        deleteController.abort();
        await settle();
        pendingDelete.resolve({status: 204, body: null});
        await settle(30);
        assertTrue(webAuthnRow(section, 'key-1') !== null, 'stale delete response must not remove the row');
        assertTrue(webAuthnMessage(section)?.hidden, 'stale delete response must not show feedback');
        assertTrue(section.querySelector('.profile-webauthn-empty')?.hidden);
    } finally {
        pendingMount.restore();
    }
}

export async function testAbortingWebAuthnAddIgnoresStaleResponse() {
    const controller = new AbortController();
    const registerDeferred = deferred();
    const fake = createFakeCredentialProvider();
    const mounted = await mountWebAuthnProfile({
        signal: controller.signal,
        credentialProvider: fake.provider,
        registerHandler: () => registerDeferred.promise,
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        const form = section.querySelector('.profile-webauthn-add-form');
        const input = section.querySelector('input[name="webauthnKeyName"]');
        input.value = 'Aborted key';
        await submitForm(form);
        await settle(2);
        assertEqual(fake.createCalls.length, 1);
        assertTrue(section.querySelector('.profile-webauthn-add')?.disabled);

        controller.abort();
        await settle();
        registerDeferred.resolve({
            status: 201,
            body: {credential: makeCredential({id: 'new-key-1', name: 'Aborted key'})},
        });
        await settle(30);
        assertEqual(webAuthnRows(section).length, 0, 'stale register response must not update the list');
        assertEqual(input.value, 'Aborted key', 'stale register response must not clear the form');
        assertTrue(webAuthnMessage(section)?.hidden);
    } finally {
        restore();
    }
}

export async function testHostileWebAuthnValuesRenderAsText() {
    const hostileName = '<script>window.__hostileWebAuthn = 1</script>'
        + '<img src=x onerror="window.__hostileWebAuthn = 1">Key';
    const mounted = await mountWebAuthnProfile({
        webauthn: {
            status: 200,
            body: {
                credentials: [
                    makeCredential({id: 'key-1', name: hostileName}),
                    {id: 'key-invalid', name: '', createdAt: '2026-12-29 10:00:00', lastUsedAt: null},
                ],
            },
        },
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = webAuthnSection(view);
        assertEqual(webAuthnRows(section).length, 1);
        const row = webAuthnRow(section, 'key-1');
        assertEqual(webAuthnCellText(row, 'name'), hostileName);
        assertEqual(webAuthnCellText(row, 'lastUsed'), 'Never');
        assertEqual(row.querySelector('.profile-webauthn-delete')?.textContent, 'Delete');
        assertNoMarkup(section);
        assertInertAttributes(view);
        assertEqual(window.__hostileWebAuthn, undefined, 'hostile security key names must not execute');
    } finally {
        delete window.__hostileWebAuthn;
        restore();
    }
}

export async function testWebAuthnSectionUsesThemeStylesAndHiddenRules(fixture) {
    const pending = deferred();
    const mounted = await mountWebAuthnProfile({
        webauthnHandler: () => pending.promise,
    });
    const {view, restore} = mounted;
    try {
        fixture.append(view);
        const section = webAuthnSection(view);
        const status = section.querySelector('.profile-webauthn-status');
        const tableWrap = section.querySelector('.profile-webauthn-table-wrap');
        const style = getComputedStyle(section);
        assertEqual(style.display, 'flex', 'the security keys section should use the profile card layout');
        assertEqual(style.flexDirection, 'column');
        assertNotEqual(style.borderTopColor, 'rgba(0, 0, 0, 0)', 'the section should have a visible border');
        assertNotEqual(getComputedStyle(status).display, 'none');
        assertEqual(getComputedStyle(tableWrap).display, 'none', 'hidden table state must not take space');
        assertEqual(getComputedStyle(section.querySelector('.profile-webauthn-empty')).display, 'none');
        assertEqual(getComputedStyle(section.querySelector('.profile-webauthn-load-error')).display, 'none');
        assertEqual(getComputedStyle(section.querySelector('.profile-webauthn-add-form')).display, 'flex');

        pending.resolve({
            status: 200,
            body: {credentials: [makeCredential({id: 'key-1'})]},
        });
        await settle();
        assertEqual(getComputedStyle(status).display, 'none');
        assertEqual(getComputedStyle(section.querySelector('.profile-webauthn-empty')).display, 'none');
        assertEqual(getComputedStyle(section.querySelector('.profile-webauthn-load-error')).display, 'none');
        assertEqual(getComputedStyle(tableWrap).overflowX, 'auto');
        assertNotEqual(getComputedStyle(tableWrap).display, 'none');
        const table = section.querySelector('.profile-webauthn-table');
        assertNotEqual(getComputedStyle(table).display, 'none');
        view.remove();
    } finally {
        restore();
    }
}

function passwordSection(view) {
    const section = view.querySelector('.profile-password');
    assertTrue(section !== null, 'expected the Change password section');
    return section;
}

function passwordMessage(section) {
    return section.querySelector('[data-password-feedback="action"]');
}

function passwordRequests(fetchMock) {
    return fetchMock.calls.filter(
        (call) => call.url === RoutePath.API_PROFILE_PASSWORD && call.options.method === 'POST',
    );
}

async function fillPasswordForm(section, newPassword, newPasswordRepeat = newPassword) {
    section.querySelector('input[name="newPassword"]').value = newPassword;
    section.querySelector('input[name="newPasswordRepeat"]').value = newPasswordRepeat;
    await submitForm(section.querySelector('.profile-password-form'));
}

export async function testPasswordSectionSitsInLeftColumnBelowProfileForm() {
    const mounted = await mountWebAuthnProfile();
    const {view, restore} = mounted;
    try {
        const section = passwordSection(view);
        const profileColumn = view.querySelector('.profile-column--profile');
        assertEqual(section.parentElement, profileColumn);
        assertEqual(profileColumn?.children[0], view.querySelector('form.form'));
        assertEqual(profileColumn?.children[1], section, 'Change password should sit below the profile form');
        assertEqual(section.querySelector('h2')?.textContent, 'Change password');
        const newPassword = section.querySelector('input[name="newPassword"]');
        const repeat = section.querySelector('input[name="newPasswordRepeat"]');
        assertEqual(newPassword?.getAttribute('type'), 'password');
        assertEqual(newPassword?.getAttribute('autocomplete'), 'new-password');
        assertEqual(repeat?.getAttribute('type'), 'password');
        assertEqual(repeat?.getAttribute('autocomplete'), 'new-password');
        assertEqual(section.querySelector('.profile-password-submit')?.textContent, 'Change password');
        assertTrue(passwordMessage(section)?.hidden);
    } finally {
        restore();
    }
}

export async function testPasswordValidationShowsFieldErrorsWithoutRequest() {
    const mounted = await mountWebAuthnProfile();
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = passwordSection(view);
        const newPasswordInput = section.querySelector('input[name="newPassword"]');
        const repeatInput = section.querySelector('input[name="newPasswordRepeat"]');
        await fillPasswordForm(section, 'short');
        assertEqual(passwordRequests(fetchMock).length, 0, 'invalid passwords must not send a request');
        const newPasswordError = newPasswordInput.closest('.field').querySelector('.field-error');
        assertFalse(newPasswordError.hidden);
        assertTrue(newPasswordError.textContent.includes('10'));
        assertEqual(document.querySelector('.modal-backdrop'), null);

        await fillPasswordForm(section, 'secure-password-123', 'secure-password-124');
        assertEqual(passwordRequests(fetchMock).length, 0, 'mismatched passwords must not send a request');
        const repeatError = repeatInput.closest('.field').querySelector('.field-error');
        assertFalse(repeatError.hidden);
        assertEqual(repeatError.textContent, 'Passwords do not match.');
        assertTrue(passwordMessage(section).hidden);
    } finally {
        restore();
    }
}

export async function testPasswordChangeSuccessClearsFieldsAndShowsMessage() {
    const requests = [];
    const mounted = await mountWebAuthnProfile({
        passwordHandler: (options) => {
            requests.push(JSON.parse(options.body));
            return {status: 204, body: null};
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = passwordSection(view);
        await fillPasswordForm(section, 'new-secure-password-456');
        await settle(30);

        assertEqual(requests.length, 1);
        assertDeepEqual(requests[0], {
            newPassword: 'new-secure-password-456',
            newPasswordRepeat: 'new-secure-password-456',
        });
        assertEqual(section.querySelector('input[name="newPassword"]').value, '');
        assertEqual(section.querySelector('input[name="newPasswordRepeat"]').value, '');
        const message = passwordMessage(section);
        assertEqual(message.textContent, 'Password changed.');
        assertTrue(message.classList.contains('form-message--success'));
        assertFalse(message.hidden);
        assertFalse(section.querySelector('.profile-password-submit').disabled);
        assertFalse(section.querySelector('input[name="newPassword"]').disabled);
        assertFalse(section.querySelector('input[name="newPasswordRepeat"]').disabled);
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertEqual(passwordRequests(fetchMock).length, 1);
    } finally {
        restore();
    }
}

export async function testPasswordChangeShowsServerErrorAndKeepsInputs() {
    const mounted = await mountWebAuthnProfile({
        passwordHandler: () => ({status: 500, body: null}),
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = passwordSection(view);
        await fillPasswordForm(section, 'new-secure-password-456');
        await settle(30);

        const message = passwordMessage(section);
        assertEqual(message.textContent, 'Something went wrong on the server. Please try again later.');
        assertTrue(message.classList.contains('form-message--error'));
        assertFalse(message.textContent.includes('new-secure-password-456'));
        assertEqual(section.querySelector('input[name="newPassword"]').value, 'new-secure-password-456');
        assertEqual(section.querySelector('input[name="newPasswordRepeat"]').value, 'new-secure-password-456');
        assertFalse(section.querySelector('.profile-password-submit').disabled);
    } finally {
        restore();
    }
}

export async function testPasswordChangePendingDisablesControlsAndIgnoresDuplicateSubmits() {
    const pending = deferred();
    const mounted = await mountWebAuthnProfile({
        passwordHandler: () => pending.promise,
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = passwordSection(view);
        const form = section.querySelector('.profile-password-form');
        const newPasswordInput = section.querySelector('input[name="newPassword"]');
        const repeatInput = section.querySelector('input[name="newPasswordRepeat"]');
        const submit = section.querySelector('.profile-password-submit');
        newPasswordInput.value = 'new-secure-password-456';
        repeatInput.value = 'new-secure-password-456';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(passwordRequests(fetchMock).length, 1);
        assertTrue(submit.disabled, 'the Change password button should be disabled while pending');
        assertTrue(newPasswordInput.disabled);
        assertTrue(repeatInput.disabled);
        assertEqual(form.getAttribute('aria-busy'), 'true');

        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(passwordRequests(fetchMock).length, 1, 'a duplicate submit must not send another request');

        pending.resolve({status: 204, body: null});
        await settle(30);
        assertEqual(passwordMessage(section).textContent, 'Password changed.');
        assertFalse(submit.disabled);
        assertFalse(newPasswordInput.disabled);
        assertFalse(repeatInput.disabled);
        assertEqual(form.getAttribute('aria-busy'), 'false');
    } finally {
        restore();
    }
}

export async function testPasswordChange428OpensReauthAndRetriesOnce() {
    let passwordAttempts = 0;
    const mounted = await mountWebAuthnProfile({
        passwordHandler: () => {
            passwordAttempts++;
            return passwordAttempts === 1
                ? {status: 428, body: null}
                : {status: 204, body: null};
        },
        reauthOptions: {status: 200, body: {secondFactorRequired: false}},
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = passwordSection(view);
        await fillPasswordForm(section, 'new-secure-password-456');
        await settle(5);
        assertEqual(passwordAttempts, 1);
        const modal = await waitForReauthModal();
        await submitReauthPassword(modal);

        assertEqual(passwordAttempts, 2, 're-authentication should retry the password change once');
        const reauthPayloads = fetchMock.calls
            .filter((call) => call.url === RoutePath.API_REAUTH && call.options.method === 'POST')
            .map((call) => JSON.parse(call.options.body));
        assertEqual(reauthPayloads.length, 1);
        assertEqual(reauthPayloads[0].password, 'correct-password-123');
        assertEqual(
            fetchMock.calls.filter(
                (call) => call.url === RoutePath.API_REAUTH_OPTIONS && call.options.method === 'POST',
            ).length,
            1,
        );
        assertEqual(section.querySelector('input[name="newPassword"]').value, '');
        assertEqual(passwordMessage(section).textContent, 'Password changed.');
        assertEqual(document.querySelector('.modal-backdrop'), null);
    } finally {
        restore();
    }
}

export async function testPasswordChange428CancelShowsMessageAndDoesNotRetry() {
    let passwordAttempts = 0;
    const mounted = await mountWebAuthnProfile({
        passwordHandler: () => {
            passwordAttempts++;
            return {status: 428, body: null};
        },
        reauthOptions: {status: 200, body: {secondFactorRequired: false}},
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = passwordSection(view);
        await fillPasswordForm(section, 'new-secure-password-456');
        await settle(5);
        const modal = await waitForReauthModal();
        modal.querySelector('.modal-cancel').click();
        await settle(30);

        assertEqual(passwordAttempts, 1, 'cancelled re-authentication must not retry the password change');
        const message = passwordMessage(section);
        assertFalse(message.hidden);
        assertEqual(message.textContent, 'Re-authentication was cancelled.');
        assertTrue(message.classList.contains('form-message--error'));
        assertEqual(section.querySelector('input[name="newPassword"]').value, 'new-secure-password-456');
        assertFalse(section.querySelector('.profile-password-submit').disabled);
        assertFalse(section.querySelector('input[name="newPassword"]').disabled);
        assertFalse(section.querySelector('input[name="newPasswordRepeat"]').disabled);
        assertEqual(document.querySelector('.modal-backdrop'), null);
    } finally {
        restore();
    }
}

export async function testPasswordChange428WithSecondFactorUsesWebAuthnAssertion() {
    const fake = createFakeCredentialProvider({
        onGet: () => assertionCredential('credential-1'),
    });
    let passwordAttempts = 0;
    const mounted = await mountWebAuthnProfile({
        credentialProvider: fake.provider,
        passwordHandler: () => {
            passwordAttempts++;
            return passwordAttempts === 1
                ? {status: 428, body: null}
                : {status: 204, body: null};
        },
        reauthOptions: {
            status: 200,
            body: {
                secondFactorRequired: true,
                publicKey: {
                    challenge: 'CgsM',
                    rpId: 'localhost',
                    timeout: 60000,
                    userVerification: 'preferred',
                    allowCredentials: [{id: 'AQID', type: 'public-key', transports: ['usb']}],
                },
            },
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = passwordSection(view);
        await fillPasswordForm(section, 'new-secure-password-456');
        await settle(5);
        const modal = await waitForReauthModal();
        await submitReauthPassword(modal);

        assertEqual(passwordAttempts, 2);
        assertEqual(fake.getCalls.length, 1, 'second-factor re-authentication should request an assertion');
        const reauthCall = fetchMock.calls.find(
            (call) => call.url === RoutePath.API_REAUTH && call.options.method === 'POST',
        );
        assertTrue(reauthCall !== undefined);
        const payload = JSON.parse(reauthCall.options.body);
        assertEqual(payload.password, 'correct-password-123');
        assertDeepEqual(payload.credential, {
            id: 'credential-1',
            rawId: bytesToBase64Url(Uint8Array.from([10, 11, 12])),
            type: 'public-key',
            response: {
                clientDataJSON: bytesToBase64Url(Uint8Array.from([1, 2])),
                authenticatorData: bytesToBase64Url(Uint8Array.from([3, 4])),
                signature: bytesToBase64Url(Uint8Array.from([5, 6])),
            },
        });
        assertEqual(passwordMessage(section).textContent, 'Password changed.');
        assertEqual(section.querySelector('input[name="newPassword"]').value, '');
        assertEqual(document.querySelector('.modal-backdrop'), null);
    } finally {
        restore();
    }
}

export async function testAbortingPasswordChangeIgnoresStaleResponse() {
    const controller = new AbortController();
    const pending = deferred();
    const mounted = await mountWebAuthnProfile({
        signal: controller.signal,
        passwordHandler: () => pending.promise,
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = passwordSection(view);
        const form = section.querySelector('.profile-password-form');
        const newPasswordInput = section.querySelector('input[name="newPassword"]');
        const repeatInput = section.querySelector('input[name="newPasswordRepeat"]');
        newPasswordInput.value = 'new-secure-password-456';
        repeatInput.value = 'new-secure-password-456';
        await submitForm(form);
        assertTrue(section.querySelector('.profile-password-submit').disabled);

        controller.abort();
        await settle();
        pending.resolve({status: 204, body: null});
        await settle(30);
        assertEqual(newPasswordInput.value, 'new-secure-password-456', 'stale success must not clear the form');
        assertEqual(repeatInput.value, 'new-secure-password-456');
        assertTrue(passwordMessage(section).hidden, 'stale success must not show a message');
        assertEqual(document.querySelector('.modal-backdrop'), null);
    } finally {
        restore();
    }
}

export async function testAbortingPasswordReauthClosesModalWithoutRetry() {
    const controller = new AbortController();
    let passwordAttempts = 0;
    const mounted = await mountWebAuthnProfile({
        signal: controller.signal,
        passwordHandler: () => {
            passwordAttempts++;
            return {status: 428, body: null};
        },
        reauthOptions: () => new Promise(() => {}),
    });
    const {view, restore} = mounted;
    try {
        await settle();
        const section = passwordSection(view);
        await fillPasswordForm(section, 'new-secure-password-456');
        await settle(5);
        await waitForReauthModal();

        controller.abort();
        await settle(30);
        assertEqual(passwordAttempts, 1, 'aborted re-authentication must not retry the password change');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertTrue(passwordMessage(section).hidden);
    } finally {
        restore();
    }
}

function blacklistedTagsSection(view) {
    const section = view.querySelector('.profile-blacklisted-tags');
    assertTrue(section !== null, 'expected the Blacklisted Tags card');
    return section;
}

function blacklistedTagsInput(view) {
    return blacklistedTagsSection(view).querySelector('input[name="blacklistedTags"]');
}

function blacklistedTagsRequests(fetchMock) {
    return fetchMock.calls.filter(
        (call) => call.url === RoutePath.API_PROFILE_BLACKLISTED_TAGS && call.options.method === 'POST',
    );
}

function waitForProfileSuggestions() {
    return new Promise((resolve) => setTimeout(resolve, 280))
        .then(() => settle());
}

export async function testBlacklistedTagsCardLoadsPrefilledValuesAndInfoText(fixture) {
    const mounted = await mountWebAuthnProfile({
        profile: {
            status: 200,
            body: {
                approvedTagSuggestions: 3,
                recentUploads: [],
                hasApiKey: false,
                blacklistedTags: ['rating: hardcore', 'ai generated'],
            },
        },
    });
    const {view, restore} = mounted;
    try {
        fixture.append(view);
        await settle();
        const section = blacklistedTagsSection(view);
        assertEqual(section.querySelector('h2')?.textContent, 'Blacklisted Tags');
        const note = section.querySelector('.profile-blacklisted-tags-note')?.textContent ?? '';
        assertTrue(note.includes('6'), 'the card should state the maximum number of blacklisted tags');
        assertTrue(note.toLowerCase().includes('meta'), 'the card should mention that meta tags are allowed');
        const input = blacklistedTagsInput(view);
        assertEqual(input.value, 'rating: hardcore, ai generated');
        assertEqual(input.getAttribute('role'), 'combobox');
        assertTrue(input.getAttribute('aria-controls') !== null, 'the input should control its suggestion listbox');
        assertEqual(
            view.querySelector('.profile-column--profile')?.children[2],
            section,
            'the card should sit in the Profile column below the password section',
        );
        const style = getComputedStyle(section);
        assertEqual(style.display, 'flex');
        assertEqual(style.flexDirection, 'column');
        assertTrue(parseFloat(getComputedStyle(section.querySelector('.profile-blacklisted-tags-note')).fontSize) < 16,
            'the info text should be small');
    } finally {
        fixture.replaceChildren();
        restore();
    }
}

export async function testBlacklistedTagsFieldShowsRegularAndMetaTagSuggestions(fixture) {
    const mounted = await mountWebAuthnProfile({
        profile: {
            status: 200,
            body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: false, blacklistedTags: []},
        },
        tagSuggestHandler: (url) => {
            const query = new URL(url, 'http://localhost').searchParams.get('q');
            if (query === 'rat') {
                return {status: 200, body: {tags: [], metaTags: ['rating']}};
            }
            if (query === 'ai') {
                return {status: 200, body: {tags: ['ai generated'], metaTags: []}};
            }
            return {status: 200, body: {tags: [], metaTags: []}};
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        fixture.append(view);
        await settle();
        const section = blacklistedTagsSection(view);
        const input = blacklistedTagsInput(view);
        const suggestions = section.querySelector('.profile-blacklisted-tags-suggestions');

        input.value = 'rat';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        await waitForProfileSuggestions();
        assertEqual(
            fetchMock.calls.filter((call) => call.url.startsWith(`${RoutePath.API_TAG_SUGGEST}?`))[0]?.url,
            '/api/tags/suggest?q=rat',
        );
        const metaOption = suggestions.querySelector('[data-meta-tag="rating"]');
        assertTrue(metaOption !== null, 'meta tag suggestions should appear on the blacklist field');
        metaOption.click();
        assertEqual(input.value, 'rating: ');

        input.value = 'ai';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        await waitForProfileSuggestions();
        const tagOption = suggestions.querySelector('[data-tag="ai generated"]');
        assertTrue(tagOption !== null, 'regular tag suggestions should appear on the blacklist field');
        tagOption.click();
        assertEqual(input.value, 'ai generated, ');
    } finally {
        fixture.replaceChildren();
        restore();
    }
}

export async function testBlacklistedTagsValidationRejectsMoreThanSixWithoutRequest() {
    const mounted = await mountWebAuthnProfile({
        profile: {
            status: 200,
            body: {approvedTagSuggestions: 3, recentUploads: [], hasApiKey: false, blacklistedTags: []},
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = blacklistedTagsSection(view);
        const input = blacklistedTagsInput(view);
        input.value = 'one, two, three, four, five, six, seven';
        await submitForm(section.querySelector('.profile-blacklisted-tags-form'));

        assertEqual(blacklistedTagsRequests(fetchMock).length, 0, 'too many tags must not be sent');
        const error = section.querySelector('.field-error');
        assertFalse(error.hidden);
        assertEqual(error.textContent, 'At most 6 blacklisted tags are allowed.');
        assertTrue(section.querySelector('[data-blacklisted-tags-feedback="action"]').hidden);
    } finally {
        restore();
    }
}

export async function testBlacklistedTagsSaveNormalizesAllowsMetaTagsAndClears() {
    const payloads = [];
    const mounted = await mountWebAuthnProfile({
        profile: {
            status: 200,
            body: {
                approvedTagSuggestions: 3,
                recentUploads: [],
                hasApiKey: false,
                blacklistedTags: ['rating: hardcore', 'ai generated'],
            },
        },
        blacklistedTagsHandler: (options) => {
            const payload = JSON.parse(options.body);
            payloads.push(payload);
            return {
                status: 200,
                body: {
                    blacklistedTags: payload.blacklistedTags === ''
                        ? []
                        : payload.blacklistedTags.split(',').map((tag) => tag.trim()),
                },
            };
        },
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = blacklistedTagsSection(view);
        const input = blacklistedTagsInput(view);
        const message = section.querySelector('[data-blacklisted-tags-feedback="action"]');

        input.value = '  ai   generated , rating:  hardcore, ai generated ';
        await submitForm(section.querySelector('.profile-blacklisted-tags-form'));
        assertDeepEqual(payloads, [{blacklistedTags: 'ai generated, rating: hardcore'}]);
        assertEqual(input.value, 'ai generated, rating: hardcore');
        assertFalse(message.hidden);
        assertEqual(message.textContent, 'Blacklisted tags updated.');
        assertTrue(message.classList.contains('form-message--success'));

        input.value = '';
        await submitForm(section.querySelector('.profile-blacklisted-tags-form'));
        assertDeepEqual(payloads[1], {blacklistedTags: ''});
        assertEqual(input.value, '');
        assertEqual(blacklistedTagsRequests(fetchMock).length, 2);
        assertEqual(section.querySelector('.field-error').hidden, true);
    } finally {
        restore();
    }
}

export async function testBlacklistedTagsSaveLocksControlsAndShowsServerErrors() {
    const pending = deferred();
    const mounted = await mountWebAuthnProfile({
        profile: {
            status: 200,
            body: {
                approvedTagSuggestions: 3,
                recentUploads: [],
                hasApiKey: false,
                blacklistedTags: ['rating: hardcore'],
            },
        },
        blacklistedTagsHandler: () => pending.promise,
    });
    const {view, fetchMock, restore} = mounted;
    try {
        await settle();
        const section = blacklistedTagsSection(view);
        const input = blacklistedTagsInput(view);
        const submit = section.querySelector('.profile-blacklisted-tags-submit');
        const message = section.querySelector('[data-blacklisted-tags-feedback="action"]');

        input.value = 'ai generated';
        await submitForm(section.querySelector('.profile-blacklisted-tags-form'));
        assertEqual(blacklistedTagsRequests(fetchMock).length, 1);
        assertTrue(input.disabled, 'the field should be disabled while saving');
        assertTrue(submit.disabled, 'the save button should be disabled while saving');
        assertEqual(section.querySelector('form').getAttribute('aria-busy'), 'true');

        pending.resolve({status: 500, body: null});
        await settle();
        assertFalse(input.disabled);
        assertFalse(submit.disabled);
        assertEqual(input.value, 'ai generated');
        assertFalse(message.hidden);
        assertEqual(message.textContent, 'Something went wrong on the server. Please try again later.');
        assertTrue(message.classList.contains('form-message--error'));
    } finally {
        restore();
    }
}

export async function testAnonymousSettingsDoNotRenderBlacklistedTagsCard() {
    const fetchMock = mockFetch((url) => {
        if (url === '/api/session') {
            return sessionResponse(null);
        }
        throw new Error(`unexpected fetch of ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    try {
        const view = createProfileView({session, navigate: () => {}});
        assertEqual(view.querySelector('.profile-blacklisted-tags'), null);
    } finally {
        session.dispose();
        restoreFetch();
    }
}
