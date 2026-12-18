/**
 * Session state store.
 *
 * Loads GET /api/session once, caches the user and notifies subscribers on
 * every change. Factories only: importing this module has no side effects.
 */
import { get, setCsrfToken, setUnauthorizedHandler } from './api.js';
import { RoutePath } from './routes.js';

const SESSION_URL = RoutePath.API_SESSION;

/**
 * @param {{onUnauthorized?: ((url: string) => void)|null}} [options]
 *   `onUnauthorized` owns application-wide navigation after a 401 invalidates
 *   an authenticated session. It is invoked once per stale session.
 * @returns {{
 *   load: (options?: { force?: boolean }) => Promise<*>,
 *   refresh: () => Promise<*>,
 *   getUser: () => *,
 *   setUser: (user: *) => void,
 *   getQuickTagsEnabled: () => boolean,
 *   setQuickTagsEnabled: (enabled: boolean) => void,
 *   getCsrfToken: () => string|null,
 *   isLoaded: () => boolean,
 *   subscribe: (listener: (user: *) => void) => () => void,
 * }}
 */
export function createSession({ onUnauthorized = null } = {}) {
    let user = null;
    let quickTagsEnabled = false;
    let csrfToken = null;
    let loaded = false;
    /** @type {Set<(user: *) => void>} */
    const subscribers = new Set();

    function setToken(nextToken) {
        csrfToken = typeof nextToken === 'string' && nextToken !== '' ? nextToken : null;
        setCsrfToken(csrfToken);
    }

    function notify() {
        for (const listener of subscribers) {
            listener(user, quickTagsEnabled);
        }
    }

    async function load({ force = false } = {}) {
        if (loaded && !force) {
            return user;
        }
        const data = await get(SESSION_URL);
        user = data?.user ?? null;
        quickTagsEnabled = user !== null && data?.quickTagsEnabled === true;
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
    setUnauthorizedHandler((url) => {
        if (user === null || String(url).startsWith(RoutePath.LOGIN)) {
            return;
        }
        user = null;
        quickTagsEnabled = false;
        setToken(null);
        loaded = true;
        notify();
        onUnauthorized?.(url);
    });

    return {
        load,
        refresh: () => load({ force: true }),
        getUser: () => user,
        setUser(nextUser) {
            if (!nextUser || nextUser?.id !== user?.id) {
                quickTagsEnabled = false;
                setToken(null);
            }
            user = nextUser;
            loaded = true;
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
    };
}
