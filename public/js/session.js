/**
 * Session state store.
 *
 * Loads GET /api/session once, caches the user and theme, and notifies
 * subscribers on every change. Factories only: importing this module has no
 * side effects. The server response, never localStorage, is the source of truth.
 */
import {defaultApi} from './api.js';
import {RoutePath} from './routes.js';
import {normalizeTheme} from './theme.js';

const SESSION_URL = RoutePath.API_SESSION;

/**
 * @param {{onUnauthorized?: ((url: string) => void)|null, api?: *}} [options]
 *   `onUnauthorized` owns application-wide navigation after a 401 invalidates
 *   an authenticated session. It is invoked once per stale session. `api`
 *   defaults to the shared application client; injected clients are isolated.
 * @returns {{
 *   load: (options?: { force?: boolean }) => Promise<*>,
 *   refresh: () => Promise<*>,
 *   getUser: () => *,
 *   setUser: (user: *) => void,
 *   getTheme: () => string,
 *   setTheme: (theme: *) => void,
 *   getQuickTagsEnabled: () => boolean,
 *   setQuickTagsEnabled: (enabled: boolean) => void,
 *   getCsrfToken: () => string|null,
 *   isLoaded: () => boolean,
 *   subscribe: (listener: (user: *, quickTagsEnabled: boolean, theme: string) => void) => () => void,
 *   dispose: () => void,
 * }}
 */
export function createSession({ onUnauthorized = null, api = defaultApi } = {}) {
    let user = null;
    let theme = 'light';
    let quickTagsEnabled = false;
    let csrfToken = null;
    let loaded = false;
    /** @type {Set<(user: *, quickTagsEnabled: boolean, theme: string) => void>} */
    const subscribers = new Set();
    const auth = api.acquireAuthOwnership();

    function setToken(nextToken) {
        csrfToken = typeof nextToken === 'string' && nextToken !== '' ? nextToken : null;
        auth.setCsrfToken(csrfToken);
    }

    function notify() {
        for (const listener of subscribers) {
            listener(user, quickTagsEnabled, theme);
        }
    }

    function sameUser(left, right) {
        return (left?.id ?? null) === (right?.id ?? null);
    }

    function resetUserScopedState() {
        quickTagsEnabled = false;
        theme = 'light';
        setToken(null);
    }

    async function load({ force = false } = {}) {
        if (loaded && !force) {
            return user;
        }
        const data = await api.get(SESSION_URL);
        const nextUser = data?.user ?? null;
        if (nextUser === null || !sameUser(user, nextUser)) {
            // Clear the old user's state before exposing the new identity. A
            // valid theme in this response is then applied below for that user.
            resetUserScopedState();
        }
        user = nextUser;
        quickTagsEnabled = user !== null && data?.quickTagsEnabled === true;
        theme = user === null ? 'light' : normalizeTheme(data?.theme);
        // Anonymous sessions also carry a pre-authentication synchronizer
        // token for login and registration.
        setToken(data?.csrfToken ?? null);
        loaded = true;
        notify();
        return user;
    }

    // A 401 means the request had no valid identity. Drop the cached user so
    // the navigation and views stop acting on a session the server no longer
    // knows about, then let the application perform the single login redirect.
    // A rejected login attempt is not a stale session, and once the user is
    // cleared later concurrent 401s must not redirect again.
    auth.setUnauthorizedHandler((url) => {
        if (user === null || String(url).startsWith(RoutePath.LOGIN)) {
            return;
        }
        user = null;
        resetUserScopedState();
        loaded = true;
        notify();
        onUnauthorized?.(url);
    });

    return {
        load,
        refresh: () => load({ force: true }),
        getUser: () => user,
        setUser(nextUser) {
            const normalizedUser = nextUser ?? null;
            if (normalizedUser === null || !sameUser(user, normalizedUser)) {
                resetUserScopedState();
            }
            user = normalizedUser;
            loaded = true;
            notify();
        },
        getTheme: () => theme,
        setTheme(nextTheme) {
            // Anonymous sessions always use the light fallback. Invalid values
            // are normalized rather than becoming a second source of truth.
            theme = user === null ? 'light' : normalizeTheme(nextTheme);
            notify();
        },
        getQuickTagsEnabled: () => quickTagsEnabled,
        setQuickTagsEnabled(enabled) {
            quickTagsEnabled = user !== null && enabled === true;
            notify();
        },
        getCsrfToken: () => csrfToken,
        isLoaded: () => loaded,
        subscribe(listener) {
            subscribers.add(listener);
            return () => subscribers.delete(listener);
        },
        dispose() {
            subscribers.clear();
            auth.dispose();
        },
    };
}
