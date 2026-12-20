import { assertEqual, assertTrue } from './assert.js';
import { mockFetch, sessionResponse, submitForm, testUser, useFetch } from './mocks.js';
import { createSession } from '../../public/js/session.js';
import { createLoginView } from '../../public/js/views/login.js';
import { HttpHeader } from '../../public/js/httpConstants.js';

function fieldValues(view) {
    return {
        loginName: view.querySelector('input[name="loginName"]'),
        password: view.querySelector('input[name="password"]'),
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
