import { assertDeepEqual, assertEqual, assertRejects, assertTrue } from './assert.js';
import { mockFetch, sessionResponse, testUser, useFetch } from './mocks.js';
import { get, postJson } from '../../public/js/api.js';
import { HttpHeader } from '../../public/js/httpConstants.js';
import { createSession } from '../../public/js/session.js';

export async function testInitialLoadFetchesAndCachesUser() {
    const fetchMock = mockFetch((url) => {
        assertEqual(url, '/api/session', 'session should load from /api/session');
        return sessionResponse(testUser({ displayName: 'Amy' }));
    });
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        assertTrue(!session.isLoaded(), 'session should not be loaded before load()');
        const user = await session.load();
        assertEqual(user.displayName, 'Amy');
        assertEqual(session.getUser()?.displayName, 'Amy', 'user should be cached');
        assertEqual(session.getQuickTagsEnabled(), false, 'the toggle defaults off when not enabled');
        assertEqual(session.getTheme(), 'light', 'missing/legacy theme values default to light');
        assertTrue(session.isLoaded());
        assertEqual(fetchMock.calls.length, 1);
    } finally {
        session.dispose();
        restore();
    }
}

export async function testLoadIsCachedWithoutForce() {
    const fetchMock = mockFetch(() => sessionResponse(testUser()));
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        await session.load();
        await session.load();
        assertEqual(fetchMock.calls.length, 1, 'cached load must not refetch');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testRefreshRefetches() {
    const fetchMock = mockFetch(() => sessionResponse(testUser()));
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        await session.refresh();
        await session.refresh();
        assertEqual(fetchMock.calls.length, 3, 'refresh() must refetch every time');
    } finally {
        session.dispose();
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
    const session = createSession();
    try {
        const unsubscribe = session.subscribe((user) => seen.push(user?.displayName ?? null));
        await session.load();
        await session.refresh();
        assertEqual(JSON.stringify(seen), JSON.stringify(['First', 'Second']), 'subscribers should see each change');

        unsubscribe();
        await session.refresh();
        assertEqual(JSON.stringify(seen), JSON.stringify(['First', 'Second']), 'unsubscribed listeners must not be called');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testAnonymousSessionLoadsUserNull() {
    const fetchMock = mockFetch(() => sessionResponse(null));
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        const user = await session.load();
        assertEqual(user, null, '{"user":null} should yield a null user');
        assertEqual(session.getUser(), null);
        assertEqual(session.getTheme(), 'light', 'anonymous sessions use the light fallback');
        assertTrue(session.isLoaded());
    } finally {
        session.dispose();
        restore();
    }
}

export async function testAnonymousSessionStoresPreSessionCsrfToken() {
    const fetchMock = mockFetch(() => sessionResponse(null, false, 'pre-session-token'));
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        assertEqual(session.getUser(), null);
        assertEqual(session.getCsrfToken(), 'pre-session-token',
            'anonymous login and registration must receive a pre-session token');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testSetUserUpdatesAndNotifies() {
    const fetchMock = mockFetch(() => sessionResponse(null));
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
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
        session.dispose();
        restore();
    }
}

export async function testQuickTagsSettingLoadsUpdatesAndResetsForANewSessionUser() {
    const fetchMock = mockFetch(() => sessionResponse(testUser({id: 1}), true));
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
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
        session.dispose();
        restore();
    }
}

export async function testAnonymousSessionCannotLoadQuickTagsAsEnabled() {
    const fetchMock = mockFetch(() => sessionResponse(null, true));
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        assertEqual(session.getQuickTagsEnabled(), false, 'anonymous sessions must never enable quick tags');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testSessionStoresAndClearsTheCsrfToken() {
    const fetchMock = mockFetch(() => sessionResponse(testUser(), false, 'session-csrf-token'));
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        assertEqual(session.getCsrfToken(), 'session-csrf-token');

        session.setUser(null);
        assertEqual(session.getCsrfToken(), null, 'logging out must clear the in-memory CSRF token');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testAnonymousSessionLoadClearsAPreviousCsrfToken() {
    let response = sessionResponse(testUser(), false, 'session-csrf-token');
    const fetchMock = mockFetch(() => response);
    const restore = useFetch(fetchMock);
    const session = createSession();
    try {
        await session.load();
        assertEqual(session.getCsrfToken(), 'session-csrf-token');

        response = sessionResponse(null);
        await session.refresh();
        assertEqual(session.getCsrfToken(), null, 'an anonymous response must not retain an old token');
    } finally {
        session.dispose();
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
    const session = createSession({onUnauthorized: (url) => navigations.push(url)});
    try {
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
        session.dispose();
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
    const session = createSession({onUnauthorized: (url) => navigations.push(url)});
    try {
        await session.load();

        authenticated = false;
        await assertRejects(() => get('/api/images'));
        await assertRejects(() => get('/api/projects'));
        await assertRejects(() => get('/api/tags'));

        assertEqual(navigations.length, 1, 'later 401s must not compete with the first redirect');
        assertEqual(JSON.stringify(navigations), JSON.stringify(['/api/images']));
    } finally {
        session.dispose();
        restore();
    }
}

export async function testAnonymousUnauthorizedResponsesDoNotRedirect() {
    const navigations = [];
    const fetchMock = mockFetch((url) => url === '/api/session'
        ? sessionResponse(null)
        : {status: 401, body: null});
    const restore = useFetch(fetchMock);
    const session = createSession({onUnauthorized: (url) => navigations.push(url)});
    try {
        await session.load();
        await assertRejects(() => get('/api/images'));

        assertEqual(session.getUser(), null);
        assertEqual(navigations.length, 0, 'anonymous requests have no stale session to invalidate');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testRejectedLoginDoesNotClearTheCachedSession() {
    const navigations = [];
    const fetchMock = mockFetch((url) => url === '/login'
        ? {status: 401, body: null}
        : sessionResponse(testUser(), false, 'session-csrf-token'));
    const restore = useFetch(fetchMock);
    const session = createSession({onUnauthorized: (url) => navigations.push(url)});
    try {
        await session.load();
        assertTrue(session.getUser() !== null, 'session should start authenticated');

        await assertRejects(() => postJson('/login', {loginName: 'amy', password: 'wrong-password'}));

        assertTrue(session.getUser() !== null, 'a failed login attempt must not log the current user out');
        assertEqual(session.getCsrfToken(), 'session-csrf-token');
        assertEqual(navigations.length, 0, 'a rejected login must not trigger the global redirect');
    } finally {
        session.dispose();
        restore();
    }
}

export async function testNewSessionOwnsTransportAndStaleSessionCannotAffectIt() {
    let sessionCalls = 0;
    const tokens = ['first-token', 'second-token', 'stale-refresh-token'];
    const fetchMock = mockFetch((url) => {
        if (url === '/api/session') {
            sessionCalls++;
            return sessionResponse(testUser({ id: sessionCalls }), false, tokens[sessionCalls - 1] ?? 'extra-token');
        }
        if (url === '/api/stale') {
            return { status: 401, body: null };
        }
        return { status: 200, body: { ok: true } };
    });
    const restore = useFetch(fetchMock);
    const firstNavigations = [];
    const secondNavigations = [];
    const first = createSession({ onUnauthorized: (url) => firstNavigations.push(url) });
    let second = null;
    try {
        await first.load();
        await postJson('/api/first', {});
        assertEqual(fetchMock.calls.at(-1).options.headers[HttpHeader.X_CSRF_TOKEN], 'first-token');

        second = createSession({ onUnauthorized: (url) => secondNavigations.push(url) });
        await second.load();
        await postJson('/api/second', {});
        assertEqual(fetchMock.calls.at(-1).options.headers[HttpHeader.X_CSRF_TOKEN], 'second-token');

        first.dispose();
        first.setUser(null);
        await first.refresh();
        await postJson('/api/after-stale-dispose', {});
        assertEqual(
            fetchMock.calls.at(-1).options.headers[HttpHeader.X_CSRF_TOKEN],
            'second-token',
            'a disposed or superseded session must not clear or replace the current token',
        );

        await assertRejects(() => get('/api/stale'));
        assertDeepEqual(firstNavigations, [], 'the stale session handler must not run');
        assertDeepEqual(secondNavigations, ['/api/stale'], 'the current session handler must own 401 handling');
        assertEqual(second.getUser(), null, 'the current session should clear its user on 401');
        assertEqual(second.getCsrfToken(), null, 'the current session should clear its token on 401');
    } finally {
        first.dispose();
        second?.dispose();
        restore();
    }
}

export async function testDisposedSessionClearsSharedTransportState() {
    const fetchMock = mockFetch((url) => {
        if (url === '/api/session') {
            return sessionResponse(testUser(), false, 'session-token');
        }
        if (url === '/api/unauthorized') {
            return { status: 401, body: null };
        }
        return { status: 200, body: { ok: true } };
    });
    const restore = useFetch(fetchMock);
    const navigations = [];
    const session = createSession({ onUnauthorized: (url) => navigations.push(url) });
    try {
        await session.load();
        await postJson('/api/probe', {});
        assertEqual(fetchMock.calls.at(-1).options.headers[HttpHeader.X_CSRF_TOKEN], 'session-token');

        session.dispose();
        await postJson('/api/after-dispose', {});
        assertEqual(
            HttpHeader.X_CSRF_TOKEN in fetchMock.calls.at(-1).options.headers,
            false,
            'dispose must remove the session CSRF token',
        );

        await assertRejects(() => get('/api/unauthorized'));
        assertDeepEqual(navigations, [], 'dispose must remove the session unauthorized handler');
    } finally {
        restore();
    }
}
