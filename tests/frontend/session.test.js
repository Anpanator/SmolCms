import { assertEqual, assertRejects, assertTrue } from './assert.js';
import { mockFetch, sessionResponse, testUser, useFetch } from './mocks.js';
import { get, postJson } from '../../public/js/api.js';
import { createSession } from '../../public/js/session.js';

export async function testInitialLoadFetchesAndCachesUser() {
    const fetchMock = mockFetch((url) => {
        assertEqual(url, '/api/session', 'session should load from /api/session');
        return sessionResponse(testUser({ displayName: 'Amy' }));
    });
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        assertTrue(!session.isLoaded(), 'session should not be loaded before load()');
        const user = await session.load();
        assertEqual(user.displayName, 'Amy');
        assertEqual(session.getUser()?.displayName, 'Amy', 'user should be cached');
        assertEqual(session.getQuickTagsEnabled(), false, 'the toggle defaults off when not enabled');
        assertEqual(session.getTheme(), 'light', 'missing/legacy theme values default to light');
        assertTrue(session.isLoaded());
        assertEqual(fetchMock.calls.length, 1);
    } finally {
        restore();
    }
}

export async function testLoadIsCachedWithoutForce() {
    const fetchMock = mockFetch(() => sessionResponse(testUser()));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        await session.load();
        await session.load();
        await session.load();
        assertEqual(fetchMock.calls.length, 1, 'cached load must not refetch');
    } finally {
        restore();
    }
}

export async function testRefreshRefetches() {
    const fetchMock = mockFetch(() => sessionResponse(testUser()));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        await session.load();
        await session.refresh();
        await session.refresh();
        assertEqual(fetchMock.calls.length, 3, 'refresh() must refetch every time');
    } finally {
        restore();
    }
}

export async function testSubscribersAreNotifiedOnLoadAndRefresh() {
    const seen = [];
    const users = [
        testUser({ id: 1, displayName: 'First' }),
        testUser({ id: 1, displayName: 'Second' }),
    ];
    let call = 0;
    const fetchMock = mockFetch(() => sessionResponse(users[call++]));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        const unsubscribe = session.subscribe((user) => seen.push(user?.displayName ?? null));
        await session.load();
        await session.refresh();
        assertEqual(JSON.stringify(seen), JSON.stringify(['First', 'Second']), 'subscribers should see each change');

        unsubscribe();
        await session.refresh();
        assertEqual(JSON.stringify(seen), JSON.stringify(['First', 'Second']), 'unsubscribed listeners must not be called');
    } finally {
        restore();
    }
}

export async function testAnonymousSessionLoadsUserNull() {
    const fetchMock = mockFetch(() => sessionResponse(null));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        const user = await session.load();
        assertEqual(user, null, '{"user":null} should yield a null user');
        assertEqual(session.getUser(), null);
        assertEqual(session.getTheme(), 'light', 'anonymous sessions use the light fallback');
        assertTrue(session.isLoaded());
    } finally {
        restore();
    }
}

export async function testAnonymousSessionStoresPreSessionCsrfToken() {
    const fetchMock = mockFetch(() => sessionResponse(null, false, 'pre-session-token'));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        await session.load();
        assertEqual(session.getUser(), null);
        assertEqual(session.getCsrfToken(), 'pre-session-token',
            'anonymous login and registration must receive a pre-session token');
    } finally {
        restore();
    }
}

export async function testSetUserUpdatesAndNotifies() {
    const fetchMock = mockFetch(() => sessionResponse(null));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        await session.load();
        const seen = [];
        const unsubscribe = session.subscribe((user) => seen.push(user));
        const updated = testUser({ displayName: 'Updated' });
        session.setUser(updated);
        assertEqual(session.getUser()?.displayName, 'Updated');
        assertEqual(seen.length, 1, 'setUser should notify subscribers');
        assertEqual(seen[0]?.displayName, 'Updated');
        unsubscribe();
    } finally {
        restore();
    }
}

export async function testQuickTagsSettingLoadsUpdatesAndResetsForANewSessionUser() {
    const fetchMock = mockFetch(() => sessionResponse(testUser({id: 1}), true));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        await session.load();
        assertEqual(session.getQuickTagsEnabled(), true);

        session.setQuickTagsEnabled(false);
        assertEqual(session.getQuickTagsEnabled(), false);
        session.setQuickTagsEnabled(true);
        assertEqual(session.getQuickTagsEnabled(), true);
        session.setTheme('dark');

        session.setUser(testUser({id: 2}));
        assertEqual(session.getQuickTagsEnabled(), false, 'another login must start with quick tags off');
        assertEqual(session.getTheme(), 'light', 'another login must not inherit the previous theme');
        session.setQuickTagsEnabled(true);
        session.setUser(null);
        assertEqual(session.getQuickTagsEnabled(), false, 'logging out must clear the in-memory setting');
    } finally {
        restore();
    }
}

export async function testAnonymousSessionCannotLoadQuickTagsAsEnabled() {
    const fetchMock = mockFetch(() => sessionResponse(null, true));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        await session.load();
        assertEqual(session.getQuickTagsEnabled(), false, 'anonymous sessions must never enable quick tags');
    } finally {
        restore();
    }
}

export async function testSessionStoresAndClearsTheCsrfToken() {
    const fetchMock = mockFetch(() => sessionResponse(testUser(), false, 'session-csrf-token'));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        await session.load();
        assertEqual(session.getCsrfToken(), 'session-csrf-token');

        session.setUser(null);
        assertEqual(session.getCsrfToken(), null, 'logging out must clear the in-memory CSRF token');
    } finally {
        restore();
    }
}

export async function testAnonymousSessionLoadClearsAPreviousCsrfToken() {
    let response = sessionResponse(testUser(), false, 'session-csrf-token');
    const fetchMock = mockFetch(() => response);
    const restore = useFetch(fetchMock);
    try {
        const session = createSession();
        await session.load();
        assertEqual(session.getCsrfToken(), 'session-csrf-token');

        response = sessionResponse(null);
        await session.refresh();
        assertEqual(session.getCsrfToken(), null, 'an anonymous response must not retain an old token');
    } finally {
        restore();
    }
}

export async function testUnauthorizedResponseClearsTheCachedSession() {
    let authenticated = true;
    const navigations = [];
    const fetchMock = mockFetch(() => authenticated
        ? sessionResponse(testUser(), true, 'session-csrf-token', 'dark')
        : {status: 401, body: null});
    const restore = useFetch(fetchMock);
    try {
        const session = createSession({onUnauthorized: (url) => navigations.push(url)});
        await session.load();
        assertTrue(session.getUser() !== null, 'session should start authenticated');
        assertEqual(session.getTheme(), 'dark');

        authenticated = false;
        await assertRejects(() => get('/api/images'));

        assertEqual(session.getUser(), null, 'a 401 must drop the cached user');
        assertEqual(session.getCsrfToken(), null, 'a 401 must drop the cached CSRF token');
        assertEqual(session.getQuickTagsEnabled(), false, 'a 401 must clear session-scoped settings');
        assertEqual(session.getTheme(), 'light', 'a 401 must reset the root theme state');
        assertEqual(JSON.stringify(navigations), JSON.stringify(['/api/images']),
            'the global handler should navigate once for the request that invalidated the session');
    } finally {
        restore();
    }
}

export async function testConcurrentUnauthorizedResponsesOnlyRedirectOnce() {
    let authenticated = true;
    const navigations = [];
    const fetchMock = mockFetch(() => authenticated
        ? sessionResponse(testUser())
        : {status: 401, body: null});
    const restore = useFetch(fetchMock);
    try {
        const session = createSession({onUnauthorized: (url) => navigations.push(url)});
        await session.load();

        authenticated = false;
        await assertRejects(() => get('/api/images'));
        await assertRejects(() => get('/api/projects'));
        await assertRejects(() => get('/api/tags'));

        assertEqual(navigations.length, 1, 'later 401s must not compete with the first redirect');
        assertEqual(JSON.stringify(navigations), JSON.stringify(['/api/images']));
    } finally {
        restore();
    }
}

export async function testAnonymousUnauthorizedResponsesDoNotRedirect() {
    const navigations = [];
    const fetchMock = mockFetch((url) => url === '/api/session'
        ? sessionResponse(null)
        : {status: 401, body: null});
    const restore = useFetch(fetchMock);
    try {
        const session = createSession({onUnauthorized: (url) => navigations.push(url)});
        await session.load();
        await assertRejects(() => get('/api/images'));

        assertEqual(session.getUser(), null);
        assertEqual(navigations.length, 0, 'anonymous requests have no stale session to invalidate');
    } finally {
        restore();
    }
}

export async function testRejectedLoginDoesNotClearTheCachedSession() {
    const navigations = [];
    const fetchMock = mockFetch((url) => url === '/login'
        ? {status: 401, body: null}
        : sessionResponse(testUser(), false, 'session-csrf-token'));
    const restore = useFetch(fetchMock);
    try {
        const session = createSession({onUnauthorized: (url) => navigations.push(url)});
        await session.load();
        assertTrue(session.getUser() !== null, 'session should start authenticated');

        await assertRejects(() => postJson('/login', {loginName: 'amy', password: 'wrong-password'}));

        assertTrue(session.getUser() !== null, 'a failed login attempt must not log the current user out');
        assertEqual(session.getCsrfToken(), 'session-csrf-token');
        assertEqual(navigations.length, 0, 'a rejected login must not trigger the global redirect');
    } finally {
        restore();
    }
}
