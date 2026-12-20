/**
 * History-API router.
 *
 * Maps client routes (URL pathnames) to view factory functions, renders the
 * active view into a container element, intercepts clicks on internal links
 * and handles popstate. Unknown paths render the notFound view.
 *
 * Every render owns an AbortController, a cleanup registry, and an optional
 * async navigation-guard registry. Guards may return false or a Promise for
 * false to keep the current view mounted. Routes without guards retain the
 * original synchronous navigate/render behaviour. Cleanup callbacks run once
 * before the old view is removed and before its signal is aborted.
 */

const defaultReportError = (error) => {
    console.error('Router callback failed.', error);
};

const isPromiseLike = (value) => value !== null
    && (typeof value === 'object' || typeof value === 'function')
    && typeof value.then === 'function';

const HISTORY_INDEX = '__smolcmsRouterIndex';

/**
 * @param {{
 *   container: HTMLElement,
 *   routes: Record<string, (ctx: {
 *     navigate: (path: string, options?: {replace?: boolean, force?: boolean}) => string|undefined|Promise<string|undefined>,
 *     syncUrl: (path: string, options?: {replace?: boolean}) => string|undefined,
 *     path: string,
 *     signal: AbortSignal,
 *     onCleanup: (cleanup: () => void) => void,
 *     onBeforeNavigate: (guard: Function) => void,
 *   }) => Node>,
 *   notFound: Function,
 *   onNavigate?: (path: string) => void,
 *   onTeardown?: (() => void)|null,
 *   beforeNavigate?: ((target: string, details: *) => boolean|void|Promise<boolean|void>)|null,
 *   reportError?: (error: *) => void,
 *   titles?: Record<string, string>|null,
 *   titleSuffix?: string,
 *   notFoundTitle?: string,
 * }} config
 */
export function createRouter({
    container,
    routes,
    notFound,
    onNavigate,
    onTeardown = null,
    beforeNavigate = null,
    reportError = defaultReportError,
    titles = null,
    titleSuffix = 'SmolCms',
    notFoundTitle = 'Page not found',
}) {
    let started = false;
    let currentPath = null;
    let currentUrl = null;
    let activeView = null;
    let navigationId = 0;
    let pendingNavigationId = null;
    let currentHistoryIndex = 0;
    let browserHistoryIndex = null;
    let correctiveHistoryIndex = null;
    let browserUrl = null;
    const deferredUrlSyncs = new Map();

    // Programmatic navigation moves focus to this container so keyboard and
    // screen-reader users start at the new page instead of the old content.
    if (!container.hasAttribute('tabindex')) {
        container.setAttribute('tabindex', '-1');
    }

    function resolve(path) {
        return Object.hasOwn(routes, path) ? routes[path] : notFound;
    }

    function normalizeUrl(path) {
        const url = new URL(path, 'http://localhost/');
        return `${url.pathname}${url.search}${url.hash}`;
    }

    function normalizePath(path) {
        return new URL(path, 'http://localhost/').pathname || '/';
    }

    function updateTitle(pathname) {
        if (titles === null) {
            return;
        }
        const pageTitle = Object.hasOwn(titles, pathname) ? titles[pathname] : notFoundTitle;
        document.title = pageTitle === '' ? titleSuffix : `${pageTitle} · ${titleSuffix}`;
    }

    /** Run synchronous cleanup once; guard approval happens before this. */
    function teardown() {
        const view = activeView;
        if (view === null) {
            return;
        }
        deferredUrlSyncs.delete(view);
        activeView = null;
        const cleanups = view.cleanups.splice(0).reverse();
        for (const cleanup of cleanups) {
            try {
                cleanup();
            } catch (error) {
                reportError(error);
            }
        }
        view.controller.abort();
        if (onTeardown !== null) {
            try {
                onTeardown();
            } catch (error) {
                reportError(error);
            }
        }
        container.replaceChildren();
    }

    /** Render immediately. Navigation guards belong to navigate/popstate. */
    function render(path) {
        navigationId++;
        pendingNavigationId = null;
        // A render supersedes corrective traversal. In particular, pushState
        // can cancel it without delivering the popstate that would clear it.
        correctiveHistoryIndex = null;
        const targetUrl = normalizeUrl(path);
        const pathname = normalizePath(targetUrl);
        const factory = resolve(pathname);
        teardown();

        const controller = new AbortController();
        const cleanups = [];
        const navigationGuards = [];
        const view = {
            controller,
            cleanups,
            navigationGuards,
            navigate(target, options) {
                if (controller.signal.aborted || activeView !== view) {
                    return undefined;
                }
                return navigate(target, options);
            },
            syncUrl(target, options) {
                if (controller.signal.aborted || activeView !== view) {
                    return undefined;
                }
                return syncUrl(target, options);
            },
            onCleanup(cleanup) {
                if (typeof cleanup === 'function' && !controller.signal.aborted && activeView === view) {
                    cleanups.push(cleanup);
                }
            },
            onBeforeNavigate(guard) {
                if (typeof guard === 'function' && !controller.signal.aborted && activeView === view) {
                    navigationGuards.push(guard);
                }
            },
        };
        activeView = view;
        currentPath = pathname;
        currentUrl = targetUrl;

        const node = factory({
            navigate: (target, options) => view.navigate(target, options),
            syncUrl: (target, options) => view.syncUrl(target, options),
            path: pathname,
            signal: controller.signal,
            onCleanup: (cleanup) => view.onCleanup(cleanup),
            onBeforeNavigate: (guard) => view.onBeforeNavigate(guard),
        });
        container.append(node);

        updateTitle(pathname);
        container.focus({preventScroll: true});
        if (onNavigate) {
            onNavigate(pathname);
        }
        return pathname;
    }

    function readHistoryIndex(value) {
        return Number.isSafeInteger(value) ? value : null;
    }

    function updateHistory(path, method, index = currentHistoryIndex) {
        try {
            const state = {...(history.state ?? {}), [HISTORY_INDEX]: index};
            history[method](state, '', path);
            browserUrl = path;
            currentHistoryIndex = index;
            browserHistoryIndex = index;
        } catch {
            // history API is unavailable (e.g. file:// origins): keep rendering
        }
    }

    function commitUrl(path, {replace = false} = {}) {
        const targetUrl = normalizeUrl(path);
        const index = replace ? currentHistoryIndex : currentHistoryIndex + 1;
        updateHistory(targetUrl, replace ? 'replaceState' : 'pushState', index);
        currentUrl = targetUrl;
        currentPath = normalizePath(targetUrl);
        return currentPath;
    }

    function syncUrl(path, options) {
        const view = activeView;
        if (view === null) {
            return undefined;
        }
        if (pendingNavigationId !== null || correctiveHistoryIndex !== null) {
            // Never write an in-view URL into a destination entry while a
            // navigation or corrective traversal is using it. Only the latest
            // sync for each view is retained.
            deferredUrlSyncs.set(view, {path, options});
            return undefined;
        }
        return commitUrl(path, options);
    }

    function flushDeferredUrlSyncs() {
        if (pendingNavigationId !== null || correctiveHistoryIndex !== null) {
            return;
        }
        const entries = [...deferredUrlSyncs];
        deferredUrlSyncs.clear();
        for (const [view, request] of entries) {
            if (activeView === view && !view.controller.signal.aborted) {
                commitUrl(request.path, request.options);
            }
        }
    }

    function restoreCancelledPopstate(previousUrl, previousIndex, destinationIndex) {
        if (previousUrl === null) {
            return;
        }
        if (destinationIndex !== null && destinationIndex !== previousIndex) {
            correctiveHistoryIndex = previousIndex;
            try {
                history[destinationIndex < previousIndex ? 'forward' : 'back']();
                return;
            } catch {
                correctiveHistoryIndex = null;
            }
        }
        // Untagged entries cannot be traversed directionally with certainty.
        // This fallback restores the visible URL without touching the view.
        updateHistory(previousUrl, 'replaceState', previousIndex);
    }

    function runGuardSequence(guards, target, details, index = 0) {
        while (index < guards.length) {
            const result = guards[index](target, details);
            if (isPromiseLike(result)) {
                return Promise.resolve(result).then((allowed) => (
                    allowed === false
                        ? false
                        : runGuardSequence(guards, target, details, index + 1)
                ));
            }
            if (result === false) {
                return false;
            }
            index++;
        }
        return true;
    }

    function requestNavigation(
        path,
        {replace = false, source = 'programmatic', destinationIndex = null, force = false} = {},
    ) {
        const targetUrl = normalizeUrl(path);
        const id = ++navigationId;
        pendingNavigationId = id;
        const previousUrl = currentUrl ?? currentPath;
        const guards = force ? [] : [
            ...(activeView?.navigationGuards ?? []),
            ...(typeof beforeNavigate === 'function' ? [beforeNavigate] : []),
        ];
        const details = {from: currentPath, replace, source};

        const finish = (allowed) => {
            if (pendingNavigationId === id) {
                pendingNavigationId = null;
            }
            if (id !== navigationId) {
                return undefined;
            }
            try {
                if (allowed === false) {
                    const visibleUrl = currentUrl ?? previousUrl;
                    const browserDiffers = browserUrl !== null && (
                        browserUrl !== visibleUrl
                        || (browserHistoryIndex !== null && browserHistoryIndex !== currentHistoryIndex)
                    );
                    if (source === 'popstate' || browserDiffers) {
                        restoreCancelledPopstate(
                            visibleUrl,
                            currentHistoryIndex,
                            browserHistoryIndex,
                        );
                    }
                    return undefined;
                }
                if (source === 'popstate') {
                    if (destinationIndex !== null) {
                        currentHistoryIndex = destinationIndex;
                    }
                } else {
                    const browserIndex = browserHistoryIndex ?? currentHistoryIndex;
                    const index = replace ? browserIndex : browserIndex + 1;
                    updateHistory(targetUrl, replace ? 'replaceState' : 'pushState', index);
                }
                return render(targetUrl);
            } finally {
                flushDeferredUrlSyncs();
            }
        };

        let guarded;
        try {
            guarded = runGuardSequence(guards, targetUrl, details);
        } catch (error) {
            reportError(error);
            return finish(false);
        }
        if (isPromiseLike(guarded)) {
            return Promise.resolve(guarded).then(finish, (error) => {
                reportError(error);
                return finish(false);
            });
        }
        return finish(guarded);
    }

    function navigate(path, {replace = false, force = false} = {}) {
        return requestNavigation(path, {replace, source: 'programmatic', force});
    }

    function isInternalLink(link) {
        if (!link || link.hasAttribute('download')) {
            return false;
        }
        if (link.target && link.target !== '_self') {
            return false;
        }
        const href = link.getAttribute('href');
        if (!href || href.startsWith('#')) {
            return false;
        }
        const url = new URL(link.href);
        // location.origin is "null"-like for opaque file:// origins where
        // URL.origin differs, so compare protocol and host directly.
        return url.protocol === location.protocol && url.host === location.host;
    }

    function handleClick(event) {
        if (event.defaultPrevented || event.button !== 0
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        const link = event.target.closest('a');
        if (!isInternalLink(link)) {
            return;
        }
        const url = new URL(link.href);
        if (url.pathname === location.pathname && url.hash && url.hash !== '#') {
            return;
        }
        event.preventDefault();
        void navigate(url.pathname + url.search + url.hash);
    }

    function handlePopState(event) {
        const targetUrl = location.pathname + location.search + location.hash;
        browserUrl = targetUrl;
        const destinationIndex = readHistoryIndex(event?.state?.[HISTORY_INDEX]);
        browserHistoryIndex = destinationIndex;
        if (correctiveHistoryIndex !== null) {
            const expectedIndex = correctiveHistoryIndex;
            correctiveHistoryIndex = null;
            if (destinationIndex === expectedIndex) {
                flushDeferredUrlSyncs();
                return;
            }
        }
        void requestNavigation(targetUrl, {
            source: 'popstate',
            destinationIndex,
        });
    }

    return {
        render,
        navigate,
        syncUrl,
        start() {
            if (started) {
                return;
            }
            browserUrl = location.pathname + location.search + location.hash;
            let initialIndex = currentHistoryIndex;
            let tagged = false;
            try {
                const indexed = readHistoryIndex(history.state?.[HISTORY_INDEX]);
                if (indexed !== null) {
                    initialIndex = indexed;
                    tagged = true;
                }
            } catch {
                // Keep the in-memory index when history state is unavailable.
            }
            currentHistoryIndex = initialIndex;
            browserHistoryIndex = initialIndex;
            if (!tagged) {
                const path = location.pathname + location.search + location.hash;
                updateHistory(path, 'replaceState', initialIndex);
            }
            document.addEventListener('click', handleClick);
            window.addEventListener('popstate', handlePopState);
            started = true;
            render(location.pathname + location.search + location.hash);
        },
        stop() {
            navigationId++;
            pendingNavigationId = null;
            correctiveHistoryIndex = null;
            browserHistoryIndex = null;
            browserUrl = null;
            deferredUrlSyncs.clear();
            if (started) {
                document.removeEventListener('click', handleClick);
                window.removeEventListener('popstate', handlePopState);
                started = false;
            }
            teardown();
        },
        getPath: () => currentPath,
    };
}
