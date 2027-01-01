import {assertDeepEqual, assertEqual, assertFalse, assertNotEqual, assertTrue, settle} from './assert.js';
import {
    assertNoMarkup,
    deferred,
    mockFetch,
    sessionResponse,
    submitForm,
    testUser,
    useFetch,
} from './mocks.js';
import {closeAllModals} from '../../public/js/modal.js';
import {createSession} from '../../public/js/session.js';
import {RoutePath} from '../../public/js/routes.js';
import {createUsersView} from '../../public/js/views/users.js';
import {bytesToBase64Url} from '../../public/js/webauthn.js';

const USERS = [
    {
        id: 2,
        loginName: 'amy',
        displayName: 'Amy Adams',
        accessLevel: 400,
        registerDate: '2026-10-12 09:30:00',
    },
    {
        id: 3,
        loginName: 'admin',
        displayName: 'Site Administrator',
        accessLevel: 600,
        registerDate: '2026-10-11 08:20:00',
    },
    {
        id: 4,
        loginName: 'mod',
        displayName: 'Morgan Moderator',
        accessLevel: 500,
        registerDate: '2026-10-10 07:10:00',
    },
];

async function createLoadedView(
    handler = () => undefined,
    {accessLevel = 500, query = '', credentialProvider = null, signal = null} = {},
) {
    const fetchMock = mockFetch(async (url, options) => {
        if (url === '/api/session') {
            return sessionResponse(accessLevel === null ? null : testUser({accessLevel}));
        }
        const response = await handler(url, options);
        return response === undefined ? defaultResponse(url, options) : response;
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    const navigateCalls = [];
    const view = createUsersView({
        session,
        navigate: (path) => navigateCalls.push(path),
        query: new URLSearchParams(query),
        ...(signal === null ? {} : {signal}),
        ...(credentialProvider === null ? {} : {credentialProvider}),
    });
    await settle();
    return {
        view,
        fetchMock,
        navigateCalls,
        restore() {
            session.dispose();
            restoreFetch();
        },
    };
}

function defaultResponse(url, options = {}) {
    const parsed = new URL(url, 'http://localhost');
    if (parsed.pathname === '/api/users' && (options.method ?? 'GET') === 'GET') {
        return {
            status: 200,
            body: {
                users: USERS,
                page: Number(parsed.searchParams.get('page') ?? 1),
                perPage: 30,
                total: 61,
            },
        };
    }
    return {status: 200, body: null};
}

function userListCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/users'
        && (call.options.method ?? 'GET') === 'GET'
    ));
}

function queryParams(call) {
    return new URL(call.url, 'http://localhost').searchParams;
}

function openEditModal(view, id) {
    const button = view.querySelector(`.users-table-row[data-user-id="${id}"] .users-edit-button`);
    assertTrue(button !== null, `expected an edit action for user #${id}`);
    button.click();
    const modal = document.querySelector('.user-edit-form')?.closest('.modal-backdrop') ?? null;
    assertTrue(modal !== null, 'expected the edit-user modal');
    return modal;
}

function editModalMessage(modal) {
    return modal.querySelector('.user-edit-form > .form-message');
}

function resetCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === RoutePath.API_USERS_WEBAUTHN_RESET
    ));
}

function reauthCalls(fetchMock) {
    return fetchMock.calls.filter((call) => {
        const pathname = new URL(call.url, 'http://localhost').pathname;
        return pathname === RoutePath.API_REAUTH_OPTIONS || pathname === RoutePath.API_REAUTH;
    });
}

async function resetConfirmDialog() {
    await settle(2);
    const dialog = document.querySelector('.confirm-dialog');
    assertTrue(dialog !== null, 'expected a reset confirmation dialog');
    return {
        dialog,
        message: dialog.querySelector('.modal-message')?.textContent ?? '',
        cancelButton: dialog.querySelector('.modal-cancel'),
        confirmButton: dialog.querySelector('.modal-actions .button--primary'),
    };
}

async function waitForReauthModal() {
    for (let attempt = 0; attempt < 50; attempt++) {
        const form = document.querySelector('form.reauth-form');
        if (form !== null) {
            return form.closest('.modal-backdrop');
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

function reauthSecondFactorOptions() {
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

function expectedSerializedCredential(id = 'credential-1') {
    return {
        id,
        rawId: bytesToBase64Url(Uint8Array.from([10, 11, 12])),
        type: 'public-key',
        response: {
            clientDataJSON: bytesToBase64Url(Uint8Array.from([1, 2])),
            authenticatorData: bytesToBase64Url(Uint8Array.from([3, 4])),
            signature: bytesToBase64Url(Uint8Array.from([5, 6])),
        },
    };
}

function createFakeCredentialProvider({onGet = () => assertionCredential()} = {}) {
    const getCalls = [];
    return {
        getCalls,
        provider: {
            create() {
                throw new Error('unexpected credentials.create call');
            },
            get(options) {
                getCalls.push(options);
                return onGet(options, getCalls.length);
            },
        },
    };
}

export async function testUsersPageIsDeniedBelowModeratorAccess() {
    for (const accessLevel of [null, 100, 400]) {
        const {view, fetchMock, navigateCalls, restore} = await createLoadedView((url) => {
            if (url.startsWith('/api/users')) {
                throw new Error('the users endpoint must not be fetched without moderator access');
            }
            return undefined;
        }, {accessLevel});
        try {
            const denied = view.querySelector('.users-denied-page .internal-admin-denied');
            assertTrue(denied !== null, 'lower access should show a denied notice');
            assertTrue(denied.textContent.includes('permission'));
            assertEqual(view.querySelector('.page-title'), null, 'the internal page should have no page title');
            assertEqual(userListCalls(fetchMock).length, 0, 'denied users pages must not call the API');
            assertEqual(JSON.stringify(navigateCalls), JSON.stringify([]));
        } finally {
            restore();
        }
    }
}

export async function testUserTableRendersAccessNamesAndProtectsHigherLevelRows() {
    const {view, fetchMock, restore} = await createLoadedView();
    try {
        assertEqual(view.querySelector('.page-title'), null, 'the user management page has no title');
        assertTrue(view.querySelector('.users-table')?.classList.contains('data-table'), 'admin tables should use the shared table component');
        assertTrue(view.querySelector('.internal-admin-table-wrap')?.classList.contains('data-table-wrap'));
        assertEqual(
            [...view.querySelectorAll('.users-table thead th')].map((cell) => cell.textContent).join('|'),
            'ID|Login name|Display name|Access level|Register date|Actions',
        );
        assertEqual(view.querySelectorAll('.users-table-row').length, 3);

        const row = view.querySelector('.users-table-row[data-user-id="2"]');
        assertEqual(row.querySelector('.users-id-cell').textContent, '2');
        assertEqual(row.querySelector('.users-login-cell').textContent, 'amy');
        assertEqual(row.querySelector('.users-display-name-cell').textContent, 'Amy Adams');
        assertEqual(row.querySelector('.users-display-name-cell a')?.getAttribute('href'), '/user?id=2');
        assertEqual(row.querySelector('.users-access-level-cell').textContent, 'Wizard');
        assertEqual(row.querySelector('.users-register-date-cell').textContent, '2026-10-12 09:30:00');
        assertTrue(row.querySelector('.users-edit-button') !== null, 'users below the current level can be edited');

        const adminRow = view.querySelector('.users-table-row[data-user-id="3"]');
        assertEqual(adminRow.querySelector('.users-access-level-cell').textContent, 'Admin');
        assertEqual(adminRow.querySelector('.users-edit-button'), null, 'a MOD must not be able to edit ADMIN rows');

        const modRow = view.querySelector('.users-table-row[data-user-id="4"]');
        assertEqual(modRow.querySelector('.users-edit-button'), null, 'a MOD must not be able to edit another MOD');
        assertEqual(userListCalls(fetchMock).length, 1);
    } finally {
        restore();
    }
}

export async function testEditControlsMatchIdentityAndStrictlyLowerAccessLevels() {
    const users = [
        {id: 1, loginName: 'self', displayName: 'Current User', accessLevel: 500, registerDate: '2026-10-14 00:00:00'},
        {id: 2, loginName: 'wizard', displayName: 'Wizard User', accessLevel: 400, registerDate: '2026-10-13 00:00:00'},
        {id: 3, loginName: 'other-mod', displayName: 'Other Mod', accessLevel: 500, registerDate: '2026-10-12 00:00:00'},
        {id: 4, loginName: 'admin', displayName: 'Admin User', accessLevel: 600, registerDate: '2026-10-11 00:00:00'},
    ];
    const listHandler = (url) => {
        if (url.startsWith('/api/users')) {
            return {status: 200, body: {users, page: 1, perPage: 30, total: users.length}};
        }
        return undefined;
    };

    const moderator = await createLoadedView(listHandler, {accessLevel: 500});
    try {
        assertEqual(
            moderator.view.querySelector('.users-table-row[data-user-id="1"] .users-edit-button'),
            null,
            'a moderator must not see Edit on their own row',
        );
        assertTrue(
            moderator.view.querySelector('.users-table-row[data-user-id="2"] .users-edit-button') !== null,
            'a moderator should see Edit on a lower-level row',
        );
        assertEqual(
            moderator.view.querySelector('.users-table-row[data-user-id="3"] .users-edit-button'),
            null,
            'a moderator must not see Edit on another moderator row',
        );
        assertEqual(
            moderator.view.querySelector('.users-table-row[data-user-id="4"] .users-edit-button'),
            null,
            'a moderator must not see Edit on an administrator row',
        );
        moderator.view.querySelector('.users-table-row[data-user-id="2"] .users-edit-button').click();
        const modal = document.querySelector('.modal-backdrop');
        assertEqual(
            [...modal.querySelectorAll('select[name="accessLevel"] option')].map((option) => option.value).join('|'),
            '100|200|300|400',
        );
        modal.querySelector('.modal-cancel').click();
    } finally {
        moderator.restore();
    }

    const admin = await createLoadedView(listHandler, {accessLevel: 600});
    try {
        assertEqual(
            admin.view.querySelector('.users-table-row[data-user-id="1"] .users-edit-button'),
            null,
            'an administrator must not see Edit on their own row',
        );
        assertTrue(
            admin.view.querySelector('.users-table-row[data-user-id="2"] .users-edit-button') !== null,
        );
        assertTrue(
            admin.view.querySelector('.users-table-row[data-user-id="3"] .users-edit-button') !== null,
        );
        assertEqual(
            admin.view.querySelector('.users-table-row[data-user-id="4"] .users-edit-button'),
            null,
            'an administrator must not see Edit on another administrator row',
        );
        admin.view.querySelector('.users-table-row[data-user-id="3"] .users-edit-button').click();
        const modal = document.querySelector('.modal-backdrop');
        assertEqual(
            [...modal.querySelectorAll('select[name="accessLevel"] option')].map((option) => option.value).join('|'),
            '100|200|300|400|500',
            'an administrator should not be offered the ADMIN level',
        );
        assertEqual(
            modal.querySelector('select[name="accessLevel"]').value,
            '500',
            'the edit form should still display the target user current level',
        );
        modal.querySelector('.modal-cancel').click();
    } finally {
        admin.restore();
    }
}

export async function testHostileUserNamesRenderAsText() {
    const loginName = '"<script>window.__hostileUser = 1</script>"';
    const displayName = '<img src=x onerror="window.__hostileUser = 1">';
    const registerDate = '"2026-01-01" <script>window.__hostileUser = 1</script>';
    const hostileUser = {
        id: 9,
        loginName,
        displayName,
        accessLevel: 300,
        registerDate,
    };
    const {view, restore} = await createLoadedView((url) => (
        url.startsWith('/api/users')
            ? {status: 200, body: {users: [hostileUser], page: 1, perPage: 30, total: 1}}
            : undefined
    ));
    try {
        const row = view.querySelector('.users-table-row[data-user-id="9"]');
        assertTrue(row !== null, 'the hostile user row should render');
        assertEqual(row.querySelector('.users-login-cell').textContent, loginName);
        assertEqual(row.querySelector('.users-display-name-cell').textContent, displayName);
        assertEqual(row.querySelector('.users-register-date-cell').textContent, registerDate);
        assertNoMarkup(view);
        assertEqual(window.__hostileUser, undefined, 'hostile user values must not execute scripts or handlers');
    } finally {
        restore();
    }
}

export async function testEditUserModalPostsAndUpdatesTheTableRow() {
    const {view, fetchMock, restore} = await createLoadedView((url, options) => {
        if (url === '/api/users/update?id=2' && options.method === 'POST') {
            return {
                status: 200,
                body: {user: {id: 2, loginName: 'amy-updated', displayName: 'Updated Amy', accessLevel: 300}},
            };
        }
        return undefined;
    });
    try {
        view.querySelector('.users-table-row[data-user-id="2"] .users-edit-button').click();
        const modal = document.querySelector('.modal-backdrop');
        assertTrue(modal !== null, 'editing should open a modal');
        assertEqual(modal.getAttribute('role'), 'dialog');
        assertTrue(modal.querySelector('input[name="id"]').readOnly, 'the user ID is read-only');
        assertEqual(modal.querySelector('input[name="loginName"]').value, 'amy', 'the login name should be prefilled');
        assertTrue(!modal.querySelector('input[name="loginName"]').readOnly, 'the login name should be editable');
        assertTrue(modal.querySelector('input[name="registerDate"]').readOnly, 'the register date is read-only');
        assertEqual(
            [...modal.querySelectorAll('select[name="accessLevel"] option')].map((option) => option.value).join('|'),
            '100|200|300|400',
            'the access-level select should offer only levels strictly below a MOD',
        );

        modal.querySelector('input[name="loginName"]').value = 'amy-updated';
        modal.querySelector('input[name="displayName"]').value = 'Updated Amy';
        modal.querySelector('select[name="accessLevel"]').value = '300';
        await submitForm(modal.querySelector('.user-edit-form'));

        const updateCall = fetchMock.calls.find((call) => call.url === '/api/users/update?id=2');
        assertTrue(updateCall !== undefined, 'saving should call the user update endpoint');
        assertEqual(updateCall.options.method, 'POST');
        assertEqual(reauthCalls(fetchMock).length, 0, 'an unblocked login-name save needs no re-authentication');
        assertEqual(
            JSON.stringify(JSON.parse(updateCall.options.body)),
            JSON.stringify({loginName: 'amy-updated', displayName: 'Updated Amy', accessLevel: 300}),
        );
        const updatedRow = view.querySelector('.users-table-row[data-user-id="2"]');
        assertEqual(updatedRow.querySelector('.users-login-cell').textContent, 'amy-updated');
        assertEqual(updatedRow.querySelector('.users-display-name-cell').textContent, 'Updated Amy');
        assertEqual(updatedRow.querySelector('.users-access-level-cell').textContent, 'Master');
        assertEqual(updatedRow.querySelector('.users-register-date-cell').textContent, USERS[0].registerDate);
        assertEqual(document.querySelector('.modal-backdrop'), null, 'successful save should close the modal');
        assertTrue(view.querySelector('.form-message--success')?.textContent.includes('updated'));
    } finally {
        document.querySelector('.modal-backdrop .modal-cancel')?.click();
        restore();
    }
}

export async function testEditUserValidatesDisplayNameAndShowsForbiddenInModal() {
    const {view, fetchMock, restore} = await createLoadedView((url, options) => (
        url === '/api/users/update?id=2' && options.method === 'POST'
            ? {status: 403, body: null}
            : undefined
    ));
    try {
        view.querySelector('.users-table-row[data-user-id="2"] .users-edit-button').click();
        const modal = document.querySelector('.modal-backdrop');
        const form = modal.querySelector('.user-edit-form');
        const loginName = modal.querySelector('input[name="loginName"]');
        const displayName = modal.querySelector('input[name="displayName"]');
        displayName.value = '   ';
        await submitForm(form);
        assertEqual(fetchMock.calls.filter((call) => call.options.method === 'POST').length, 0);
        assertEqual(modal.querySelector('.field-error:not([hidden])')?.textContent, 'Display name is required.');
        assertEqual(modal.querySelector('.form-message:not([hidden])')?.textContent, 'Display name is required.');

        displayName.value = 'Valid Name';
        loginName.value = '   ';
        await submitForm(form);
        assertEqual(fetchMock.calls.filter((call) => call.options.method === 'POST').length, 0);
        assertEqual(loginName.parentElement.querySelector('.field-error:not([hidden])')?.textContent, 'Login name is required.');
        assertEqual(modal.querySelector('.form-message:not([hidden])')?.textContent, 'Login name is required.');

        loginName.value = 'valid-login';
        await submitForm(form);
        assertEqual(fetchMock.calls.filter((call) => call.options.method === 'POST').length, 1);
        assertTrue(modal.querySelector('.form-message:not([hidden])')?.textContent.includes('permission'));
        assertTrue(document.querySelector('.modal-backdrop') !== null, 'a forbidden save should leave the modal open');
    } finally {
        document.querySelector('.modal-backdrop .modal-cancel')?.click();
        restore();
    }
}

export async function testDuplicateLoginNameShowsConflictInEditModal() {
    const {view, fetchMock, restore} = await createLoadedView((url, options) => (
        url === '/api/users/update?id=2' && options.method === 'POST'
            ? {status: 409, body: null}
            : undefined
    ));
    try {
        view.querySelector('.users-table-row[data-user-id="2"] .users-edit-button').click();
        const modal = document.querySelector('.modal-backdrop');
        modal.querySelector('input[name="loginName"]').value = 'already-taken';
        await submitForm(modal.querySelector('.user-edit-form'));

        assertEqual(fetchMock.calls.filter((call) => call.options.method === 'POST').length, 1);
        assertEqual(reauthCalls(fetchMock).length, 0, 'a login-name conflict must not trigger re-authentication');
        assertTrue(
            modal.querySelector('.form-message:not([hidden])')?.textContent.toLowerCase().includes('login name')
            && modal.querySelector('.form-message:not([hidden])')?.textContent.toLowerCase().includes('taken'),
            'a duplicate login name should show a clear conflict message',
        );
        assertTrue(document.querySelector('.modal-backdrop') !== null, 'a conflict should leave the modal open');
        assertEqual(
            view.querySelector('.users-table-row[data-user-id="2"] .users-login-cell').textContent,
            'amy',
            'a conflict should not update the table row',
        );
    } finally {
        document.querySelector('.modal-backdrop .modal-cancel')?.click();
        restore();
    }
}

export async function testUserSearchResetAndPaginationKeepTheExpectedQuery() {
    const {view, fetchMock, restore} = await createLoadedView();
    try {
        assertTrue(view.querySelector('.users-list-panel > .pagination') !== null, 'users pagination should stay below the user table');
        assertEqual(view.querySelector('.users-sidebar .pagination'), null, 'users pagination should not move into the sidebar');
        const searchForm = view.querySelector('.search-box');
        const searchInput = view.querySelector('.search-box-input');
        searchInput.value = 'amy';
        await submitForm(searchForm);

        const filteredCall = userListCalls(fetchMock).at(-1);
        assertEqual(queryParams(filteredCall).get('q'), 'amy');
        assertEqual(queryParams(filteredCall).get('page'), '1');

        view.querySelector('.pagination-button--next').click();
        await settle();
        const paginatedCall = userListCalls(fetchMock).at(-1);
        assertEqual(queryParams(paginatedCall).get('page'), '2');
        assertEqual(queryParams(paginatedCall).get('q'), 'amy', 'pagination should preserve the current search');

        view.querySelector('.search-box-reset').click();
        await settle();
        const resetCall = userListCalls(fetchMock).at(-1);
        assertEqual(queryParams(resetCall).get('page'), '1');
        assertEqual(queryParams(resetCall).get('q'), null, 'reset should reload without a q filter');
        assertEqual(searchInput.value, '', 'reset should clear the search field');
    } finally {
        restore();
    }
}

export async function testResetSecurityKeysActionIsOnlyAvailableForEditableUsers() {
    const users = [
        {id: 1, loginName: 'self', displayName: 'Current Mod', accessLevel: 500, registerDate: '2026-10-14 00:00:00'},
        {id: 2, loginName: 'wizard', displayName: 'Wizard User', accessLevel: 400, registerDate: '2026-10-13 00:00:00'},
        {id: 3, loginName: 'other-mod', displayName: 'Other Mod', accessLevel: 500, registerDate: '2026-10-12 00:00:00'},
        {id: 4, loginName: 'admin', displayName: 'Admin User', accessLevel: 600, registerDate: '2026-10-11 00:00:00'},
    ];
    const {view, fetchMock, restore} = await createLoadedView((url) => (
        url.startsWith('/api/users')
            ? {status: 200, body: {users, page: 1, perPage: 30, total: users.length}}
            : undefined
    ), {accessLevel: 500});
    try {
        for (const [id, label] of [[1, 'self'], [3, 'equal'], [4, 'higher']]) {
            const row = view.querySelector(`.users-table-row[data-user-id="${id}"]`);
            assertEqual(row.querySelector('.users-edit-button'), null, `a moderator must not edit the ${label} row`);
            assertEqual(
                row.querySelector('.user-edit-reset-keys-button'),
                null,
                `non-editable ${label} rows must not expose a key reset action`,
            );
        }
        const editableRow = view.querySelector('.users-table-row[data-user-id="2"]');
        assertTrue(editableRow.querySelector('.users-edit-button') !== null);
        assertEqual(editableRow.querySelector('.user-edit-reset-keys-button'), null, 'reset belongs in the edit modal');

        const modal = openEditModal(view, 2);
        const section = modal.querySelector('.user-edit-security');
        assertTrue(section !== null, 'editable users should have a security keys section');
        assertEqual(section.querySelector('.user-edit-security-title')?.textContent, 'Security keys');
        assertTrue(section.textContent.includes('all registered security keys'));
        const resetButton = section.querySelector('.user-edit-reset-keys-button');
        assertTrue(resetButton !== null, 'editable users should expose Reset security keys');
        assertEqual(resetButton.textContent, 'Reset security keys');
        assertEqual(resetButton.getAttribute('type'), 'button');
        assertTrue(resetButton.classList.contains('button--danger'));
        assertEqual(reauthCalls(fetchMock).length, 0, 'opening the edit modal must not start re-authentication');
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testResetSecurityKeysConfirmsCancelPendingAndReportsSuccess() {
    const pendingReset = deferred();
    let resetRequests = 0;
    const {view, fetchMock, restore} = await createLoadedView((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === RoutePath.API_USERS_WEBAUTHN_RESET && options.method === 'POST') {
            resetRequests++;
            return pendingReset.promise;
        }
        return undefined;
    });
    try {
        const modal = openEditModal(view, 2);
        const resetButton = modal.querySelector('.user-edit-reset-keys-button');
        const saveButton = modal.querySelector('button[type="submit"]');

        resetButton.click();
        let confirm = await resetConfirmDialog();
        assertTrue(confirm.message.includes('all registered security keys'), 'the confirm must warn that all keys are removed');
        assertTrue(confirm.message.includes('amy'), 'the confirm should identify the target user');
        assertTrue(confirm.message.includes('This cannot be undone.'), 'the confirm should warn that reset is permanent');
        assertEqual(confirm.confirmButton.textContent, 'Reset security keys');
        assertEqual(confirm.cancelButton.textContent, 'Cancel');
        assertTrue(resetButton.disabled, 'reset should be disabled while confirmation is open');
        assertTrue(saveButton.disabled, 'saving should be disabled while confirmation is open');
        assertEqual(resetRequests, 0, 'confirmation must precede the reset request');

        confirm.cancelButton.click();
        await settle(2);
        assertEqual(document.querySelector('.confirm-dialog'), null);
        assertEqual(resetRequests, 0, 'cancelling must not reset keys');
        assertFalse(resetButton.disabled, 'cancelling should re-enable reset');
        assertFalse(saveButton.disabled, 'cancelling should re-enable save');
        assertTrue(document.querySelector('.user-edit-form') !== null, 'cancelling should keep the edit modal open');

        resetButton.click();
        confirm = await resetConfirmDialog();
        confirm.confirmButton.click();
        await settle(2);
        assertEqual(resetRequests, 1);
        const resetCall = resetCalls(fetchMock)[0];
        assertEqual(resetCall.options.method, 'POST');
        const resetUrl = new URL(resetCall.url, 'http://localhost');
        assertEqual(resetUrl.pathname, RoutePath.API_USERS_WEBAUTHN_RESET);
        assertEqual(resetUrl.searchParams.get('id'), '2');
        assertTrue(resetButton.disabled, 'reset should stay disabled while request is pending');
        assertTrue(saveButton.disabled, 'save should stay disabled while reset is pending');
        assertEqual(document.querySelector('.confirm-dialog'), null, 'the confirmation should close once confirmed');

        pendingReset.resolve({status: 204, body: null});
        await settle(30);
        assertEqual(resetCalls(fetchMock).length, 1);
        assertEqual(document.querySelector('.modal-backdrop'), null, '204 should close the edit modal');
        const success = view.querySelector('.form-message--success');
        assertTrue(success?.textContent.includes('Security keys reset'), '204 should show reset success feedback');
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testResetSecurityKeysWithoutSecondFactorRetriesWithPasswordOnly() {
    const fake = createFakeCredentialProvider();
    let resetRequests = 0;
    const {view, fetchMock, restore} = await createLoadedView((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === RoutePath.API_USERS_WEBAUTHN_RESET && options.method === 'POST') {
            resetRequests++;
            return resetRequests === 1
                ? {status: 428, body: null}
                : {status: 204, body: null};
        }
        if (parsed.pathname === RoutePath.API_REAUTH_OPTIONS && options.method === 'POST') {
            return {status: 200, body: {secondFactorRequired: false}};
        }
        if (parsed.pathname === RoutePath.API_REAUTH && options.method === 'POST') {
            return {status: 204, body: null};
        }
        return undefined;
    }, {credentialProvider: fake.provider});
    try {
        const modal = openEditModal(view, 2);
        const resetButton = modal.querySelector('.user-edit-reset-keys-button');
        resetButton.click();
        const confirm = await resetConfirmDialog();
        confirm.confirmButton.click();
        await settle(5);
        assertEqual(resetRequests, 1);

        const reauthModal = await waitForReauthModal();
        assertEqual(reauthModal.querySelector('.reauth-submit')?.textContent, 'Verify password');
        await submitReauthPassword(reauthModal);

        assertEqual(resetRequests, 2, 'password-only re-authentication should retry reset once');
        assertEqual(fake.getCalls.length, 0, 'no WebAuthn assertion should be requested without an enrolled method');
        const optionsCalls = reauthCalls(fetchMock).filter((call) => (
            new URL(call.url, 'http://localhost').pathname === RoutePath.API_REAUTH_OPTIONS
        ));
        assertEqual(optionsCalls.length, 1);
        assertDeepEqual(JSON.parse(optionsCalls[0].options.body), {});
        const verificationCalls = reauthCalls(fetchMock).filter((call) => (
            new URL(call.url, 'http://localhost').pathname === RoutePath.API_REAUTH
        ));
        assertEqual(verificationCalls.length, 1);
        assertDeepEqual(JSON.parse(verificationCalls[0].options.body), {password: 'correct-password-123'});
        const resetCallsMade = resetCalls(fetchMock);
        assertEqual(resetCallsMade.length, 2);
        assertEqual(resetCallsMade[0].url, resetCallsMade[1].url, 'the retry should target the same user');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        const success = view.querySelector('.form-message--success');
        assertTrue(success?.textContent.includes('Security keys reset'));
        assertFalse(success?.hidden);
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testResetSecurityKeysHandles428ReauthCancelAndRetry() {
    const fake = createFakeCredentialProvider();
    let resetRequests = 0;
    const {view, fetchMock, restore} = await createLoadedView((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === RoutePath.API_USERS_WEBAUTHN_RESET && options.method === 'POST') {
            resetRequests++;
            if (resetRequests <= 2) {
                return {status: 428, body: null};
            }
            return {status: 204, body: null};
        }
        if (parsed.pathname === RoutePath.API_REAUTH_OPTIONS && options.method === 'POST') {
            return reauthSecondFactorOptions();
        }
        if (parsed.pathname === RoutePath.API_REAUTH && options.method === 'POST') {
            return {status: 204, body: null};
        }
        return undefined;
    }, {credentialProvider: fake.provider});
    try {
        const modal = openEditModal(view, 2);
        const resetButton = modal.querySelector('.user-edit-reset-keys-button');
        resetButton.click();
        let confirm = await resetConfirmDialog();
        confirm.confirmButton.click();
        await settle(5);
        assertEqual(resetRequests, 1);
        let reauthModal = await waitForReauthModal();
        assertTrue(resetButton.disabled, 'reset should stay disabled during re-authentication');
        reauthModal.querySelector('.modal-cancel').click();
        await settle(30);
        assertEqual(resetRequests, 1, 'cancelled re-authentication must not retry the reset');
        assertEqual(document.querySelectorAll('.modal-backdrop').length, 1, 'cancel should leave only the edit modal');
        const message = editModalMessage(modal);
        assertTrue(message !== null && !message.hidden);
        assertTrue(message.classList.contains('form-message--error'));
        assertEqual(message.textContent, 'Re-authentication was cancelled.');
        assertFalse(resetButton.disabled, 'cancelled re-authentication should re-enable reset');

        resetButton.click();
        confirm = await resetConfirmDialog();
        confirm.confirmButton.click();
        await settle(5);
        assertEqual(resetRequests, 2);
        reauthModal = await waitForReauthModal();
        await submitReauthPassword(reauthModal);

        assertEqual(resetRequests, 3, 're-authentication should retry the reset once');
        assertEqual(fake.getCalls.length, 1, 'second-factor re-authentication should request an assertion');
        assertTrue(fake.getCalls[0].publicKey.challenge instanceof ArrayBuffer);
        const reauthCall = fetchMock.calls.find((call) => (
            new URL(call.url, 'http://localhost').pathname === RoutePath.API_REAUTH
            && call.options.method === 'POST'
        ));
        assertTrue(reauthCall !== undefined);
        const reauthPayload = JSON.parse(reauthCall.options.body);
        assertEqual(reauthPayload.password, 'correct-password-123');
        assertDeepEqual(reauthPayload.credential, expectedSerializedCredential());
        assertEqual(document.querySelector('.modal-backdrop'), null);
        const success = view.querySelector('.form-message--success');
        assertTrue(success?.textContent.includes('Security keys reset'));
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testResetSecurityKeysShowsErrorsAndKeepsEditModalOpen() {
    let behavior = '403';
    const {view, fetchMock, restore} = await createLoadedView((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === RoutePath.API_USERS_WEBAUTHN_RESET && options.method === 'POST') {
            if (behavior === 'network') {
                throw new Error('offline');
            }
            return {status: Number(behavior), body: null};
        }
        return undefined;
    });
    try {
        const modal = openEditModal(view, 2);
        const resetButton = modal.querySelector('.user-edit-reset-keys-button');
        const saveButton = modal.querySelector('button[type="submit"]');
        const message = editModalMessage(modal);
        const cases = [
            ['403', 'You do not have permission to do that.'],
            ['404', 'This item no longer exists.'],
            ['429', 'Too many attempts. Please wait and try again.'],
            ['500', 'Something went wrong on the server. Please try again later.'],
            ['network', 'Something went wrong. Please try again.'],
        ];
        let expectedRequests = 0;
        for (const [mode, expected] of cases) {
            behavior = mode;
            expectedRequests++;
            resetButton.click();
            const confirm = await resetConfirmDialog();
            confirm.confirmButton.click();
            await settle(30);
            assertEqual(resetCalls(fetchMock).length, expectedRequests);
            assertTrue(message !== null && !message.hidden, `${mode} should show an error`);
            assertTrue(message.classList.contains('form-message--error'));
            assertEqual(message.textContent, expected, `${mode} error message`);
            assertTrue(document.querySelector('.user-edit-form') !== null, `${mode} should keep the edit modal open`);
            assertEqual(document.querySelector('.confirm-dialog'), null, `${mode} should close the confirmation`);
            assertFalse(resetButton.disabled, `${mode} should re-enable reset`);
            assertFalse(saveButton.disabled, `${mode} should re-enable save`);
        }
        assertEqual(resetCalls(fetchMock).length, cases.length);
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testChangingLoginNameTriggersReauth428AndRetriesUpdate() {
    let updateRequests = 0;
    const updateBodies = [];
    const {view, fetchMock, restore} = await createLoadedView((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === RoutePath.API_USERS_UPDATE && options.method === 'POST') {
            updateRequests++;
            updateBodies.push(JSON.parse(options.body));
            if (updateRequests === 1) {
                return {status: 428, body: null};
            }
            return {
                status: 200,
                body: {user: {id: 2, loginName: 'amy-new', displayName: 'Amy New', accessLevel: 300}},
            };
        }
        if (parsed.pathname === RoutePath.API_REAUTH_OPTIONS && options.method === 'POST') {
            return {status: 200, body: {secondFactorRequired: false}};
        }
        if (parsed.pathname === RoutePath.API_REAUTH && options.method === 'POST') {
            return {status: 204, body: null};
        }
        return undefined;
    });
    try {
        const modal = openEditModal(view, 2);
        modal.querySelector('input[name="loginName"]').value = 'amy-new';
        modal.querySelector('input[name="displayName"]').value = 'Amy New';
        modal.querySelector('select[name="accessLevel"]').value = '300';
        await submitForm(modal.querySelector('.user-edit-form'));
        await settle(5);
        assertEqual(updateRequests, 1);
        const reauthModal = await waitForReauthModal();
        await submitReauthPassword(reauthModal);

        assertEqual(updateRequests, 2, '428 should prompt and retry the update once');
        assertDeepEqual(updateBodies[0], {loginName: 'amy-new', displayName: 'Amy New', accessLevel: 300});
        assertDeepEqual(updateBodies[1], updateBodies[0], 'the retry should submit the same edit');
        const reauthCall = fetchMock.calls.find((call) => (
            new URL(call.url, 'http://localhost').pathname === RoutePath.API_REAUTH
            && call.options.method === 'POST'
        ));
        assertTrue(reauthCall !== undefined);
        assertEqual(JSON.parse(reauthCall.options.body).password, 'correct-password-123');
        assertEqual(document.querySelector('.modal-backdrop'), null, 'successful retry should close the edit modal');
        const row = view.querySelector('.users-table-row[data-user-id="2"]');
        assertEqual(row.querySelector('.users-login-cell').textContent, 'amy-new');
        assertEqual(row.querySelector('.users-display-name-cell').textContent, 'Amy New');
        assertEqual(row.querySelector('.users-access-level-cell').textContent, 'Master');
        assertTrue(view.querySelector('.form-message--success')?.textContent.includes('updated'));
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testSavingWithoutLoginNameChangeSkipsReauth() {
    let force428 = false;
    let updateRequests = 0;
    const updateBodies = [];
    const {view, fetchMock, restore} = await createLoadedView((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === RoutePath.API_USERS_UPDATE && options.method === 'POST') {
            updateRequests++;
            updateBodies.push(JSON.parse(options.body));
            if (force428) {
                return {status: 428, body: null};
            }
            return {
                status: 200,
                body: {user: {id: 2, loginName: 'amy', displayName: 'Amy Renamed', accessLevel: 300}},
            };
        }
        if (parsed.pathname === RoutePath.API_REAUTH_OPTIONS || parsed.pathname === RoutePath.API_REAUTH) {
            throw new Error('unchanged login name must not start re-authentication');
        }
        return undefined;
    });
    try {
        let modal = openEditModal(view, 2);
        modal.querySelector('input[name="loginName"]').value = '  amy  ';
        modal.querySelector('input[name="displayName"]').value = 'Amy Renamed';
        modal.querySelector('select[name="accessLevel"]').value = '300';
        await submitForm(modal.querySelector('.user-edit-form'));
        await settle();
        assertEqual(updateRequests, 1);
        assertEqual(updateBodies[0].loginName, 'amy');
        assertEqual(reauthCalls(fetchMock).length, 0, 'display/access-level save must not re-authenticate');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        const row = view.querySelector('.users-table-row[data-user-id="2"]');
        assertEqual(row.querySelector('.users-login-cell').textContent, 'amy');
        assertEqual(row.querySelector('.users-display-name-cell').textContent, 'Amy Renamed');
        assertEqual(row.querySelector('.users-access-level-cell').textContent, 'Master');
        assertTrue(view.querySelector('.form-message--success')?.textContent.includes('updated'));

        force428 = true;
        modal = openEditModal(view, 2);
        modal.querySelector('input[name="displayName"]').value = 'Another Name';
        await submitForm(modal.querySelector('.user-edit-form'));
        await settle();
        assertEqual(updateRequests, 2);
        assertEqual(reauthCalls(fetchMock).length, 0, 'unchanged login name must not open the reauth prompt');
        assertEqual(document.querySelector('form.reauth-form'), null);
        assertTrue(document.querySelector('.user-edit-form') !== null, 'the error should keep the edit modal open');
        const message = editModalMessage(modal);
        assertTrue(message !== null && !message.hidden && message.classList.contains('form-message--error'));
        assertTrue(message.textContent.includes('Something went wrong'));
        assertFalse(modal.querySelector('.user-edit-reset-keys-button').disabled);
    } finally {
        closeAllModals();
        restore();
    }
}

export async function testUserEditSecuritySectionUsesThemeVariables() {
    const {view, restore} = await createLoadedView();
    const root = document.documentElement;
    const previousTheme = root.getAttribute('data-theme');
    try {
        const modal = openEditModal(view, 2);
        const section = modal.querySelector('.user-edit-security');
        const note = section.querySelector('.user-edit-security-note');
        assertEqual(getComputedStyle(section).display, 'flex');
        assertEqual(getComputedStyle(section).flexDirection, 'column');

        root.removeAttribute('data-theme');
        const lightBackground = getComputedStyle(section).backgroundColor;
        const lightBorder = getComputedStyle(section).borderTopColor;
        const lightNote = getComputedStyle(note).color;
        root.setAttribute('data-theme', 'dark');
        const darkBackground = getComputedStyle(section).backgroundColor;
        const darkBorder = getComputedStyle(section).borderTopColor;
        const darkNote = getComputedStyle(note).color;
        assertNotEqual(lightBackground, darkBackground, 'the security section background should follow the theme');
        assertNotEqual(lightBorder, darkBorder, 'the security section border should follow the theme');
        assertNotEqual(lightNote, darkNote, 'the security note should follow the theme');
    } finally {
        if (previousTheme === null) {
            root.removeAttribute('data-theme');
        } else {
            root.setAttribute('data-theme', previousTheme);
        }
        closeAllModals();
        restore();
    }
}
