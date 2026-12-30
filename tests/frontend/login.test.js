import {
    assertDeepEqual,
    assertEqual,
    assertFalse,
    assertTrue,
    settle,
} from './assert.js';
import { deferred, mockFetch, sessionResponse, submitForm, testUser, useFetch } from './mocks.js';
import { createSession } from '../../public/js/session.js';
import { createLoginView } from '../../public/js/views/login.js';
import { HttpContentType, HttpHeader } from '../../public/js/httpConstants.js';
import { messageForStatus } from '../../public/js/forms.js';
import { RoutePath } from '../../public/js/routes.js';

function fieldValues(view) {
    return {
        loginName: view.querySelector('input[name="loginName"]'),
        password: view.querySelector('input[name="password"]'),
    };
}

function fillCredentials(view, loginName = 'amy', password = 'long-enough-pass') {
    const inputs = fieldValues(view);
    inputs.loginName.value = loginName;
    inputs.password.value = password;
}

function hexToRgbString(hex) {
    const value = hex.replace('#', '');
    const red = parseInt(value.slice(0, 2), 16);
    const green = parseInt(value.slice(2, 4), 16);
    const blue = parseInt(value.slice(4, 6), 16);
    return `rgb(${red}, ${green}, ${blue})`;
}

function buffer(...values) {
    return Uint8Array.from(values).buffer;
}

function publicKeyOptions(challenge = 'AQIDBA') {
    return {
        challenge,
        rpId: 'localhost',
        timeout: 60000,
        userVerification: 'preferred',
        allowCredentials: [
            { id: 'CgsM', type: 'public-key', transports: ['usb'] },
            { id: 'DQ4P', type: 'public-key' },
        ],
    };
}

function assertionCredential() {
    return {
        id: 'credential-id',
        rawId: buffer(1, 2, 3),
        type: 'public-key',
        response: {
            clientDataJSON: buffer(4, 5, 6),
            authenticatorData: buffer(7, 8),
            signature: buffer(9, 10),
            userHandle: null,
        },
    };
}

function expectedSerializedCredential() {
    return {
        id: 'credential-id',
        rawId: 'AQID',
        type: 'public-key',
        response: {
            clientDataJSON: 'BAUG',
            authenticatorData: 'Bwg',
            signature: 'CQo',
        },
    };
}

function createFakeProvider(onGet) {
    const calls = [];
    const provider = {
        get(options) {
            calls.push(options);
            return onGet(options, calls.length);
        },
        create() {
            throw new Error('unexpected create call');
        },
    };
    return { calls, provider };
}

async function clickAndSettle(element) {
    element.click();
    await settle(20);
}

function useTwoFactorSessionFetch(handler) {
    let sessionCalls = 0;
    const fetchMock = mockFetch((url, options) => {
        if (url === RoutePath.API_SESSION) {
            sessionCalls++;
            return sessionCalls === 1
                ? sessionResponse(null, false, 'pre-session-token')
                : sessionResponse(testUser(), false, 'authenticated-token', 'dark');
        }
        return handler(url, options);
    });
    return {
        fetchMock,
        restore: useFetch(fetchMock),
        getSessionCalls: () => sessionCalls,
    };
}

export function testLoginViewRendersFields() {
    const session = createSession();
    try {
        const view = createLoginView({ session, navigate: () => {} });
        assertTrue(view.querySelector('input[name="loginName"]') !== null, 'loginName input should exist');
        assertTrue(view.querySelector('input[name="password"]') !== null, 'password input should exist');
        assertTrue(view.querySelector('input[type="password"]') !== null, 'password should be masked');
        assertTrue(view.querySelector('button[type="submit"]') !== null, 'submit button should exist');
    } finally {
        session.dispose();
    }
}

export async function testInvalidInputShowsErrorsWithoutFetching() {
    const fetchMock = mockFetch(() => {
        throw new Error('fetch must not be called for invalid input');
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        const view = createLoginView({ session, navigate: () => {} });
        const inputs = fieldValues(view);
        inputs.loginName.value = '';
        inputs.password.value = 'short';
        await submitForm(view.querySelector('form'));

        const errors = [...view.querySelectorAll('.field-error')].filter((node) => !node.hidden);
        assertEqual(errors.length, 2, 'both fields should show validation errors');
        assertEqual(fetchMock.calls.length, 0, 'fetch must not be called');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testValidSubmitPostsLoginAndNavigatesHome() {
    let loginCalls = 0;
    let sessionCalls = 0;
    const fetchMock = mockFetch((url, options) => {
        if (url === '/login') {
            loginCalls++;
            return { status: 200, body: { user: testUser(), theme: 'dark' } };
        }
        if (url === '/api/session') {
            sessionCalls++;
            return sessionResponse(
                sessionCalls === 1 ? null : testUser(),
                false,
                sessionCalls === 1 ? 'pre-session-token' : 'authenticated-token',
                sessionCalls === 1 ? 'light' : 'dark',
            );
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const navigateCalls = [];
        const view = createLoginView({ session, navigate: (path) => navigateCalls.push(path) });
        const inputs = fieldValues(view);
        inputs.loginName.value = '  amy  ';
        inputs.password.value = 'long-enough-pass';
        await submitForm(view.querySelector('form'));

        assertEqual(loginCalls, 1, 'POST /login should be called once');
        const { url, options } = fetchMock.calls.find((call) => call.url === '/login');
        assertEqual(url, '/login');
        assertEqual(options.method, 'POST');
        assertEqual(options.headers[HttpHeader.X_CSRF_TOKEN], 'pre-session-token',
            'login must send the anonymous pre-session token');
        assertEqual(JSON.parse(options.body).loginName, 'amy', 'login name should be trimmed');
        assertTrue(session.getUser()?.displayName === testUser().displayName, 'session should be refreshed after login');
        assertEqual(session.getTheme(), 'dark', 'the refreshed login session must restore the saved theme');
        assertEqual(JSON.stringify(navigateCalls), JSON.stringify(['/']), 'should navigate home after login');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testFailedLoginShowsErrorMessage() {
    const fetchMock = mockFetch((url) => {
        if (url === '/login') {
            return { status: 401, body: null };
        }
        return sessionResponse(null);
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        const navigateCalls = [];
        const view = createLoginView({ session, navigate: (path) => navigateCalls.push(path) });
        const inputs = fieldValues(view);
        inputs.loginName.value = 'amy';
        inputs.password.value = 'long-enough-pass';
        await submitForm(view.querySelector('form'));

        const message = view.querySelector('.form-message');
        assertTrue(!message.hidden, 'an error message should be visible');
        assertEqual(message.textContent, 'Incorrect login name or password.',
            'a rejected login should name the credential failure');
        assertEqual(navigateCalls.length, 0, 'failed login must not navigate');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testRegisteredNoticeIsShownAfterRedirect() {
    const restore = useFetch(() => sessionResponse(null));
    const session = createSession();
    try {
        const view = createLoginView({
            session,
            navigate: () => {},
            query: new URLSearchParams('registered=1'),
        });
        const notice = view.querySelector('.notice--success');
        assertTrue(notice !== null, 'success notice should render');
        assertTrue(notice.textContent.includes('Registration successful'), 'notice should mention registration');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testTwoFactorResponseShowsSecondFactorStepWithoutRefreshingSession() {
    let sessionCalls = 0;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            return {
                status: 200,
                body: {
                    twoFactorRequired: true,
                    publicKey: publicKeyOptions(),
                    user: testUser(),
                    theme: 'dark',
                },
            };
        }
        if (url === RoutePath.API_SESSION) {
            sessionCalls++;
            return sessionResponse(null);
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const navigateCalls = [];
        const fake = createFakeProvider(() => assertionCredential());
        const view = createLoginView({
            session,
            navigate: (path) => navigateCalls.push(path),
            credentialProvider: fake.provider,
        });
        fillCredentials(view);
        await submitForm(view.querySelector('.login-password-form'));

        const passwordForm = view.querySelector('.login-password-form');
        const secondFactor = view.querySelector('.login-second-factor');
        assertTrue(passwordForm.hidden, 'password form should be hidden during second factor');
        assertFalse(secondFactor.hidden, 'second factor step should be shown');
        const useButton = secondFactor.querySelector('.login-use-security-key');
        assertEqual(useButton.textContent, 'Use security key', 'the security key action should be clearly labelled');
        assertEqual(useButton.type, 'button', 'the security key action must not submit the password form');
        assertEqual(secondFactor.querySelector('.login-back-to-password').textContent, 'Back to password');
        assertEqual(sessionCalls, 1, '2FA response must not refresh the session');
        assertEqual(session.getUser(), null, 'password response alone must not expose a user');
        assertDeepEqual(navigateCalls, [], '2FA response must not navigate');
        assertEqual(fake.calls.length, 0, 'credentials.get must wait for the security key button');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testSecondFactorSuccessPostsAssertionRefreshesSessionAndNavigates() {
    let sessionCalls = 0;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            return {status: 200, body: {twoFactorRequired: true, publicKey: publicKeyOptions('AQIDBA')}};
        }
        if (url === RoutePath.API_LOGIN_WEBAUTHN) {
            return {status: 200, body: {user: testUser(), theme: 'dark'}};
        }
        if (url === RoutePath.API_LOGIN_WEBAUTHN_OPTIONS) {
            throw new Error('fresh password options should not be refreshed before an attempt');
        }
        if (url === RoutePath.API_SESSION) {
            sessionCalls++;
            return sessionCalls === 1
                ? sessionResponse(null, false, 'pre-session-token')
                : sessionResponse(testUser(), false, 'authenticated-token', 'dark');
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const controller = new AbortController();
        const navigateCalls = [];
        const fake = createFakeProvider(() => assertionCredential());
        const view = createLoginView({
            session,
            navigate: (path) => navigateCalls.push(path),
            signal: controller.signal,
            credentialProvider: fake.provider,
        });
        fillCredentials(view);
        await submitForm(view.querySelector('.login-password-form'));
        assertEqual(sessionCalls, 1, 'password 2FA response must not refresh the session');

        await clickAndSettle(view.querySelector('.login-use-security-key'));

        assertEqual(fake.calls.length, 1, 'credentials.get should run once');
        const publicKey = fake.calls[0].publicKey;
        assertTrue(publicKey.challenge instanceof ArrayBuffer, 'challenge should be converted to an ArrayBuffer');
        assertDeepEqual([...new Uint8Array(publicKey.challenge)], [1, 2, 3, 4]);
        assertDeepEqual([...new Uint8Array(publicKey.allowCredentials[0].id)], [10, 11, 12]);
        assertEqual(fake.calls[0].signal, controller.signal, 'credentials.get should receive the view abort signal');
        const assertionCall = fetchMock.calls.find((call) => call.url === RoutePath.API_LOGIN_WEBAUTHN);
        assertEqual(assertionCall.options.method, 'POST');
        assertEqual(assertionCall.options.headers[HttpHeader.CONTENT_TYPE], HttpContentType.JSON);
        assertEqual(assertionCall.options.headers[HttpHeader.X_CSRF_TOKEN], 'pre-session-token',
            'assertion must send the anonymous pre-session token');
        assertDeepEqual(JSON.parse(assertionCall.options.body), expectedSerializedCredential());
        assertEqual(sessionCalls, 2, 'successful assertion should refresh the session once');
        assertTrue(session.getUser()?.displayName === testUser().displayName, 'session user should be updated');
        assertEqual(session.getTheme(), 'dark', 'refreshed theme should be applied');
        assertEqual(session.getCsrfToken(), 'authenticated-token', 'refreshed session token should update the api client');
        assertDeepEqual(navigateCalls, ['/'], 'successful second factor should navigate home');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testAssertionFailureShowsGenericMessageAndRetryFetchesFreshOptions() {
    let assertionCalls = 0;
    const sessionTracker = useTwoFactorSessionFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            return {status: 200, body: {twoFactorRequired: true, publicKey: publicKeyOptions('AQIDBA')}};
        }
        if (url === RoutePath.API_LOGIN_WEBAUTHN_OPTIONS) {
            return {status: 200, body: {twoFactorRequired: true, publicKey: publicKeyOptions('BQYHCA')}};
        }
        if (url === RoutePath.API_LOGIN_WEBAUTHN) {
            assertionCalls++;
            return assertionCalls === 1
                ? {status: 401, body: null}
                : {status: 200, body: {user: testUser(), theme: 'dark'}};
        }
        throw new Error(`unexpected url ${url}`);
    });
    const fetchMock = sessionTracker.fetchMock;
    const restore = sessionTracker.restore;
    const session = createSession();
    try {
        await session.load();
        const navigateCalls = [];
        const challenges = [];
        const fake = createFakeProvider((options) => {
            challenges.push([...new Uint8Array(options.publicKey.challenge)]);
            return assertionCredential();
        });
        const view = createLoginView({
            session,
            navigate: (path) => navigateCalls.push(path),
            credentialProvider: fake.provider,
        });
        fillCredentials(view);
        await submitForm(view.querySelector('.login-password-form'));
        const secondFactor = view.querySelector('.login-second-factor');
        const useButton = secondFactor.querySelector('.login-use-security-key');
        const backButton = secondFactor.querySelector('.login-back-to-password');
        const message = secondFactor.querySelector('.form-message');

        await clickAndSettle(useButton);

        assertEqual(assertionCalls, 1, 'the first assertion should be posted');
        assertEqual(
            fetchMock.calls.filter((call) => call.url === RoutePath.API_LOGIN_WEBAUTHN_OPTIONS).length,
            0,
            'the initial challenge from the password response should be used first',
        );
        assertFalse(message.hidden, 'a rejected assertion should show a message');
        assertEqual(message.textContent, 'Security key verification failed. Please try again.',
            'assertion failures should show a generic security key message');
        assertFalse(message.textContent.includes('Incorrect login name or password'),
            'assertion failures must not claim the password was wrong');
        assertFalse(useButton.disabled, 'a rejected assertion should allow retrying');
        assertFalse(backButton.disabled, 'the user should be able to return to the password form');
        assertDeepEqual(navigateCalls, [], 'a rejected assertion must not navigate');
        assertEqual(sessionTracker.getSessionCalls(), 1, 'a rejected assertion must not refresh the session');
        assertEqual(session.getUser(), null, 'a rejected assertion must not expose a user');

        await clickAndSettle(useButton);

        assertDeepEqual(challenges, [[1, 2, 3, 4], [5, 6, 7, 8]],
            'the retry should request the fresh challenge from the options endpoint');
        const optionsCalls = fetchMock.calls.filter((call) => call.url === RoutePath.API_LOGIN_WEBAUTHN_OPTIONS);
        assertEqual(optionsCalls.length, 1, 'retry should refresh the challenge once');
        assertEqual(optionsCalls[0].options.method, 'POST');
        assertEqual(optionsCalls[0].options.headers[HttpHeader.X_CSRF_TOKEN], 'pre-session-token',
            'options refresh must keep sending the session CSRF token');
        assertDeepEqual(JSON.parse(optionsCalls[0].options.body), {});
        assertEqual(assertionCalls, 2, 'the refreshed assertion should be posted');
        assertEqual(sessionTracker.getSessionCalls(), 2, 'successful retry should refresh the session');
        assertEqual(session.getUser()?.displayName, testUser().displayName);
        assertDeepEqual(navigateCalls, ['/']);
        assertTrue(message.hidden, 'retrying should clear the old failure message');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testSecondFactorCancellationShowsMessageAndAllowsRetry() {
    let assertionCalls = 0;
    const sessionTracker = useTwoFactorSessionFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            return {status: 200, body: {twoFactorRequired: true, publicKey: publicKeyOptions()}};
        }
        if (url === RoutePath.API_LOGIN_WEBAUTHN_OPTIONS) {
            throw new Error('cancellation must not refresh options before an assertion is posted');
        }
        if (url === RoutePath.API_LOGIN_WEBAUTHN) {
            assertionCalls++;
            return {status: 200, body: {user: testUser(), theme: 'dark'}};
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restore = sessionTracker.restore;
    const session = createSession();
    try {
        await session.load();
        const navigateCalls = [];
        const challenges = [];
        const fake = createFakeProvider((options, callNumber) => {
            challenges.push([...new Uint8Array(options.publicKey.challenge)]);
            if (callNumber === 1) {
                return Promise.reject(new DOMException('cancelled', 'NotAllowedError'));
            }
            return assertionCredential();
        });
        const view = createLoginView({
            session,
            navigate: (path) => navigateCalls.push(path),
            credentialProvider: fake.provider,
        });
        fillCredentials(view);
        await submitForm(view.querySelector('.login-password-form'));
        const secondFactor = view.querySelector('.login-second-factor');
        const useButton = secondFactor.querySelector('.login-use-security-key');
        const backButton = secondFactor.querySelector('.login-back-to-password');
        const message = secondFactor.querySelector('.form-message');

        await clickAndSettle(useButton);

        assertEqual(fake.calls.length, 1);
        assertFalse(message.hidden, 'cancelling the security key should show a message');
        assertTrue(message.textContent.includes('cancelled'), 'the message should explain the cancellation');
        assertFalse(useButton.disabled, 'cancelled assertions should allow retrying');
        assertFalse(backButton.disabled, 'cancelled assertions should allow going back');
        assertEqual(assertionCalls, 0, 'cancelled assertions must not post to the server');
        assertDeepEqual(navigateCalls, []);
        assertEqual(sessionTracker.getSessionCalls(), 1);

        await clickAndSettle(useButton);

        assertDeepEqual(challenges, [[1, 2, 3, 4], [1, 2, 3, 4]],
            'retrying after cancellation can reuse the unused challenge');
        assertEqual(fake.calls.length, 2);
        assertEqual(assertionCalls, 1);
        assertEqual(sessionTracker.getSessionCalls(), 2);
        assertDeepEqual(navigateCalls, ['/']);
    } finally {
        session.dispose();
        restore();
    }
}

export async function testUnsupportedBrowserShowsMessageAndAllowsPasswordFallback() {
    const descriptor = Object.getOwnPropertyDescriptor(globalThis, 'PublicKeyCredential');
    let sessionCalls = 0;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            return {status: 200, body: {twoFactorRequired: true, publicKey: publicKeyOptions()}};
        }
        if (url === RoutePath.API_SESSION) {
            sessionCalls++;
            return sessionResponse(null, false, 'pre-session-token');
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    try {
        Object.defineProperty(globalThis, 'PublicKeyCredential', {
            value: undefined,
            configurable: true,
            writable: true,
        });
        await session.load();
        const navigateCalls = [];
        const view = createLoginView({session, navigate: (path) => navigateCalls.push(path)});
        fillCredentials(view);
        await submitForm(view.querySelector('.login-password-form'));

        const passwordForm = view.querySelector('.login-password-form');
        const secondFactor = view.querySelector('.login-second-factor');
        const useButton = secondFactor.querySelector('.login-use-security-key');
        const backButton = secondFactor.querySelector('.login-back-to-password');
        const message = secondFactor.querySelector('.form-message');
        assertFalse(secondFactor.hidden, 'the second-factor step should still explain the browser limitation');
        assertFalse(message.hidden, 'missing PublicKeyCredential should show a message');
        assertTrue(message.textContent.includes('not supported'), 'the message should state the browser is unsupported');
        assertTrue(useButton.disabled, 'unsupported browsers cannot start credentials.get');
        assertFalse(backButton.disabled, 'the password fallback must stay available');
        assertDeepEqual(navigateCalls, []);
        assertEqual(sessionCalls, 1);

        backButton.click();
        assertTrue(secondFactor.hidden, 'back should hide the second-factor step');
        assertFalse(passwordForm.hidden, 'back should show the password form again');
        assertFalse(view.querySelector('button[type="submit"]').disabled);
    } finally {
        if (descriptor === undefined) {
            delete globalThis.PublicKeyCredential;
        } else {
            Object.defineProperty(globalThis, 'PublicKeyCredential', descriptor);
        }
        session.dispose();
        restoreFetch();
    }
}

export async function testAssertionRateLimitedShowsRateLimitMessage() {
    let sessionCalls = 0;
    let assertionCalls = 0;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            return {status: 200, body: {twoFactorRequired: true, publicKey: publicKeyOptions()}};
        }
        if (url === RoutePath.API_LOGIN_WEBAUTHN) {
            assertionCalls++;
            return {status: 429, body: null};
        }
        if (url === RoutePath.API_SESSION) {
            sessionCalls++;
            return sessionResponse(null, false, 'pre-session-token');
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const navigateCalls = [];
        const fake = createFakeProvider(() => assertionCredential());
        const view = createLoginView({
            session,
            navigate: (path) => navigateCalls.push(path),
            credentialProvider: fake.provider,
        });
        fillCredentials(view);
        await submitForm(view.querySelector('.login-password-form'));
        const secondFactor = view.querySelector('.login-second-factor');
        const useButton = secondFactor.querySelector('.login-use-security-key');
        const message = secondFactor.querySelector('.form-message');

        await clickAndSettle(useButton);

        assertEqual(assertionCalls, 1);
        assertFalse(message.hidden, 'rate limiting should show a message');
        assertEqual(message.textContent, messageForStatus(429), '429 should show the rate-limit message');
        assertFalse(message.textContent.includes('Something went wrong'), '429 must not fall back to the generic error');
        assertFalse(useButton.disabled, 'rate limiting should keep retry/back available');
        assertDeepEqual(navigateCalls, []);
        assertEqual(sessionCalls, 1);
        assertEqual(session.getUser(), null);
    } finally {
        session.dispose();
        restore();
    }
}

export async function testPasswordLoginRateLimitedShowsRateLimitMessage() {
    let sessionCalls = 0;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            return {status: 429, body: null};
        }
        if (url === RoutePath.API_SESSION) {
            sessionCalls++;
            return sessionResponse(null, false, 'pre-session-token');
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const navigateCalls = [];
        const view = createLoginView({session, navigate: (path) => navigateCalls.push(path)});
        fillCredentials(view);
        await submitForm(view.querySelector('.login-password-form'));

        const message = view.querySelector('.form-message');
        assertFalse(message.hidden, 'rate limiting should show a message');
        assertEqual(message.textContent, messageForStatus(429), 'password 429 should show the rate-limit message');
        assertDeepEqual(navigateCalls, []);
        assertEqual(sessionCalls, 1);
    } finally {
        session.dispose();
        restore();
    }
}

export async function testBackToPasswordResetsLoginView() {
    let loginCalls = 0;
    let sessionCalls = 0;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            loginCalls++;
            return loginCalls === 1
                ? {status: 200, body: {twoFactorRequired: true, publicKey: publicKeyOptions()}}
                : {status: 200, body: {user: testUser(), theme: 'dark'}};
        }
        if (url === RoutePath.API_SESSION) {
            sessionCalls++;
            return sessionCalls === 1
                ? sessionResponse(null, false, 'pre-session-token')
                : sessionResponse(testUser(), false, 'authenticated-token', 'dark');
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const navigateCalls = [];
        const fake = createFakeProvider(() => Promise.reject(new DOMException('cancelled', 'NotAllowedError')));
        const view = createLoginView({
            session,
            navigate: (path) => navigateCalls.push(path),
            credentialProvider: fake.provider,
        });
        fillCredentials(view);
        await submitForm(view.querySelector('.login-password-form'));
        const passwordForm = view.querySelector('.login-password-form');
        const secondFactor = view.querySelector('.login-second-factor');
        await clickAndSettle(secondFactor.querySelector('.login-use-security-key'));

        const failureMessage = secondFactor.querySelector('.form-message');
        assertFalse(failureMessage.hidden, 'a failure message should be visible before going back');
        secondFactor.querySelector('.login-back-to-password').click();

        assertTrue(secondFactor.hidden, 'back should hide the second-factor step');
        assertFalse(passwordForm.hidden, 'back should show the password form');
        assertTrue(failureMessage.hidden, 'back should clear the second-factor message');
        assertEqual(fieldValues(view).loginName.value, 'amy', 'back should keep the login name');
        assertEqual(fieldValues(view).password.value, '', 'back should clear the password');
        assertFalse(view.querySelector('button[type="submit"]').disabled, 'back should re-enable submit');
        assertFalse(fieldValues(view).loginName.disabled);
        assertFalse(fieldValues(view).password.disabled);
        assertEqual(passwordForm.getAttribute('aria-busy'), 'false');

        fieldValues(view).password.value = 'long-enough-pass';
        await submitForm(passwordForm);

        assertEqual(loginCalls, 2, 'the password form should submit again after going back');
        assertEqual(sessionCalls, 2, 'password-only login after going back should refresh the session');
        assertEqual(session.getUser()?.displayName, testUser().displayName);
        assertDeepEqual(navigateCalls, ['/']);
    } finally {
        session.dispose();
        restore();
    }
}

export async function testAbortDuringPasswordLoginDelayIgnoresStaleResponse() {
    const loginResponse = deferred();
    let sessionCalls = 0;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            return loginResponse.promise;
        }
        if (url === RoutePath.API_SESSION) {
            sessionCalls++;
            return sessionResponse(null, false, 'pre-session-token');
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const controller = new AbortController();
        const navigateCalls = [];
        const fake = createFakeProvider(() => assertionCredential());
        const view = createLoginView({
            session,
            navigate: (path) => navigateCalls.push(path),
            signal: controller.signal,
            credentialProvider: fake.provider,
        });
        fillCredentials(view);
        const form = view.querySelector('.login-password-form');
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle(2);

        const submit = view.querySelector('button[type="submit"]');
        assertTrue(submit.disabled, 'submit should be disabled while the password request is pending');
        assertEqual(form.getAttribute('aria-busy'), 'true');
        assertEqual(fetchMock.calls.filter((call) => call.url === RoutePath.LOGIN_POST).length, 1);

        controller.abort();
        loginResponse.resolve({status: 200, body: {twoFactorRequired: true, publicKey: publicKeyOptions()}});
        await settle();

        assertTrue(view.querySelector('.login-second-factor').hidden,
            'an aborted password response must not show the second-factor step');
        assertFalse(form.hidden, 'an aborted password response must leave the password form visible');
        assertTrue(view.querySelector('.form-message').hidden, 'an aborted response must not update messages');
        assertEqual(sessionCalls, 1, 'an aborted password response must not refresh the session');
        assertDeepEqual(navigateCalls, []);
        assertEqual(fake.calls.length, 0);
    } finally {
        session.dispose();
        restore();
    }
}

export async function testAbortDuringSecondFactorDelayIgnoresStaleAssertion() {
    const providerResponse = deferred();
    let sessionCalls = 0;
    let assertionCalls = 0;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.LOGIN_POST) {
            return {status: 200, body: {twoFactorRequired: true, publicKey: publicKeyOptions()}};
        }
        if (url === RoutePath.API_LOGIN_WEBAUTHN) {
            assertionCalls++;
            return {status: 200, body: {user: testUser(), theme: 'dark'}};
        }
        if (url === RoutePath.API_SESSION) {
            sessionCalls++;
            return sessionResponse(null, false, 'pre-session-token');
        }
        throw new Error(`unexpected url ${url}`);
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        const controller = new AbortController();
        const navigateCalls = [];
        const fake = createFakeProvider(() => providerResponse.promise);
        const view = createLoginView({
            session,
            navigate: (path) => navigateCalls.push(path),
            signal: controller.signal,
            credentialProvider: fake.provider,
        });
        fillCredentials(view);
        await submitForm(view.querySelector('.login-password-form'));
        const secondFactor = view.querySelector('.login-second-factor');
        const useButton = secondFactor.querySelector('.login-use-security-key');
        const backButton = secondFactor.querySelector('.login-back-to-password');

        useButton.click();
        await settle(2);
        assertTrue(useButton.disabled, 'the security key action should be disabled while pending');
        assertTrue(backButton.disabled, 'back should be disabled while the security key is pending');
        assertEqual(secondFactor.getAttribute('aria-busy'), 'true');
        assertEqual(fake.calls.length, 1);

        controller.abort();
        providerResponse.resolve(assertionCredential());
        await settle();

        assertEqual(assertionCalls, 0, 'an aborted assertion must not be posted');
        assertEqual(sessionCalls, 1, 'an aborted assertion must not refresh the session');
        assertDeepEqual(navigateCalls, [], 'an aborted assertion must not navigate');
        const message = secondFactor.querySelector('.form-message');
        assertTrue(message.hidden, 'an aborted assertion must not show a message');
        assertFalse(secondFactor.hidden, 'an aborted assertion must not change the visible step');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testLoginSecondFactorStylesUseThemeAndRespectHidden(fixture) {
    const rules = [];
    for (const sheet of document.styleSheets) {
        if (!(sheet.href ?? '').endsWith('/public/css/main.css')) {
            continue;
        }
        for (const rule of sheet.cssRules) {
            if (rule instanceof CSSStyleRule) {
                rules.push({
                    selector: rule.selectorText.replace(/\s+/g, ' '),
                    text: rule.cssText.replace(/\s+/g, '').toLowerCase(),
                });
            }
        }
    }
    const findRule = (selectorPart, textPart = '') => rules.find(
        (rule) => rule.selector.includes(selectorPart) && rule.text.includes(textPart),
    );
    const panelRule = findRule('.login-second-factor', 'display:flex');
    assertTrue(panelRule !== undefined, 'the second-factor panel should stack its contents');
    assertTrue(panelRule.text.includes('gap:var(--space-3)'));
    assertTrue(panelRule.text.includes('background:var(--color-surface)'), 'the panel should use the theme surface');
    assertTrue(panelRule.text.includes('border:1pxsolidvar(--color-border)'));
    assertTrue(findRule('.login-password-form[hidden]', 'display:none') !== undefined,
        'hidden password forms must not stay visible');
    assertTrue(findRule('.login-second-factor[hidden]', 'display:none') !== undefined,
        'hidden second-factor panels must not stay visible');
    assertTrue(findRule('.login-second-factor-text', 'color:var(--color-muted)') !== undefined,
        'helper text should use the theme muted color');
    const actionsRule = findRule('.login-second-factor-actions', 'display:flex');
    assertTrue(actionsRule !== undefined, 'second-factor actions should share a flex row');
    assertTrue(actionsRule.text.includes('flex-wrap:wrap'));
    assertTrue(actionsRule.text.includes('gap:var(--space-2)'));
    assertTrue(findRule('.login-back-to-password', 'background:var(--color-surface-alt)') !== undefined,
        'the back button should use the shared surface styling');

    const panel = document.createElement('section');
    panel.className = 'login-second-factor';
    panel.hidden = true;
    const form = document.createElement('form');
    form.className = 'form login-password-form';
    form.hidden = true;
    const backButton = document.createElement('button');
    backButton.type = 'button';
    backButton.className = 'button login-back-to-password';
    backButton.textContent = 'Back to password';
    fixture.append(panel, form, backButton);
    try {
        assertEqual(getComputedStyle(panel).display, 'none');
        assertEqual(getComputedStyle(form).display, 'none');
        panel.hidden = false;
        assertEqual(getComputedStyle(panel).display, 'flex');
        const borderColor = getComputedStyle(document.documentElement).getPropertyValue('--color-border').trim();
        assertEqual(getComputedStyle(backButton).borderTopColor, hexToRgbString(borderColor),
            'the back button should render with the theme border color');
    } finally {
        panel.remove();
        form.remove();
        backButton.remove();
    }
}
