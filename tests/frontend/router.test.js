import { assertEqual, assertTrue, settle } from './assert.js';
import { deferred, muteNavigation, mockFetch, testUser, useFetch, withHistoryStub } from './mocks.js';
import { createHomeView } from '../../public/js/views/home.js';
import { createImageView } from '../../public/js/views/image.js';
import { createTagsView } from '../../public/js/views/tags.js';
import { createProjectBoardView } from '../../public/js/views/projectBoard.js';
import { createRouter } from '../../public/js/router.js';

function textView(tag, label) {
    return ({ path }) => {
        const node = document.createElement(tag);
        node.dataset.view = label;
        node.dataset.path = path;
        node.textContent = label;
        return node;
    };
}

function assertDeepEqualLocal(actual, expected) {
    assertEqual(JSON.stringify(actual), JSON.stringify(expected), 'expected equal sequences');
}

export async function testKnownRouteRendersIntoContainer() {
    const container = document.createElement('div');
    const visited = [];
    const router = createRouter({
        container,
        routes: { '/': textView('section', 'home') },
        notFound: textView('section', 'not-found'),
        onNavigate: (path) => visited.push(path),
    });
    try {
        router.render('/');
        assertEqual(container.querySelector('[data-view]')?.textContent, 'home');
        assertEqual(router.getPath(), '/');
        assertDeepEqualLocal(visited, ['/']);
    } finally {
        router.stop();
    }
}

export async function testRenderUpdatesTitleAndMovesFocusToTheViewContainer(fixture) {
    const previousTitle = document.title;
    const container = document.createElement('div');
    fixture.append(container);
    const router = createRouter({
        container,
        routes: {
            '/': textView('section', 'home'),
            '/login': textView('section', 'login'),
        },
        notFound: textView('section', 'not-found'),
        titles: {
            '/': 'Home',
            '/login': 'Log in',
        },
        notFoundTitle: 'Page not found',
    });
    try {
        router.render('/login');

        assertEqual(document.title, 'Log in · SmolCms');
        assertEqual(container.getAttribute('tabindex'), '-1', 'the view container must be a focus target');
        assertEqual(document.activeElement, container, 'navigation should move focus to the new view container');

        router.render('/definitely/not/here');
        assertEqual(document.title, 'Page not found · SmolCms');
        assertEqual(document.activeElement, container, 'unknown routes should focus the container too');
    } finally {
        router.stop();
        container.remove();
        document.title = previousTitle;
    }
}

export async function testRenderLeavesTitleAloneWithoutATitleMap(fixture) {
    const previousTitle = document.title;
    const container = document.createElement('div');
    fixture.append(container);
    const router = createRouter({
        container,
        routes: {'/': textView('section', 'home')},
        notFound: textView('section', 'not-found'),
    });
    try {
        document.title = 'Existing title';
        router.render('/');
        assertEqual(document.title, 'Existing title');
    } finally {
        router.stop();
        container.remove();
        document.title = previousTitle;
    }
}

export async function testUnknownPathRenders404() {
    const container = document.createElement('div');
    const router = createRouter({
        container,
        routes: { '/': textView('section', 'home') },
        notFound: textView('section', 'not-found'),
    });
    try {
        router.render('/definitely/not/here');
        assertEqual(container.querySelector('[data-view]')?.textContent, 'not-found');
        assertEqual(router.getPath(), '/definitely/not/here');
    } finally {
        router.stop();
    }
}

export async function testNavigateUpdatesHistoryAndRenders() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const router = createRouter({
            container,
            routes: {
                '/': textView('section', 'home'),
                '/login': textView('section', 'login'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.navigate('/login');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'login');
            assertEqual(history.push.length, 1, 'pushState should be called once');
            assertEqual(history.push[0].url, '/login');
            assertEqual(router.getPath(), '/login');
        } finally {
            router.stop();
        }
    });
}

export async function testRouteFactoryReceivesNavigatePathSignalAndCleanup() {
    const container = document.createElement('div');
    let factoryContext = null;
    const router = createRouter({
        container,
        routes: {
            '/settings': (context) => {
                factoryContext = context;
                const node = document.createElement('div');
                node.dataset.view = 'settings';
                return node;
            },
        },
        notFound: textView('section', 'not-found'),
    });
    try {
        router.render('/settings');
        assertTrue(typeof factoryContext.navigate === 'function', 'factory should receive navigate');
        assertEqual(factoryContext.path, '/settings');
        assertTrue(factoryContext.signal instanceof AbortSignal, 'factory should receive an AbortSignal');
        assertEqual(factoryContext.signal.aborted, false, 'the current view signal should be live');
        assertTrue(typeof factoryContext.onCleanup === 'function', 'factory should receive onCleanup');
    } finally {
        router.stop();
    }
}

export async function testNextRenderRunsCleanupOnceAbortsTheSignalAndScopesNavigate() {
    const container = document.createElement('div');
    const navigations = [];
    let cleanupCount = 0;
    let firstContext = null;
    const router = createRouter({
        container,
        routes: {
            '/first': (context) => {
                firstContext = context;
                context.onCleanup(() => {
                    cleanupCount++;
                });
                const node = document.createElement('div');
                node.dataset.view = 'first';
                return node;
            },
            '/second': textView('section', 'second'),
            '/third': textView('section', 'third'),
        },
        notFound: textView('section', 'not-found'),
        onNavigate: (path) => navigations.push(path),
    });
    try {
        router.render('/first');
        const firstNavigate = firstContext.navigate;
        const firstSignal = firstContext.signal;

        router.render('/second');

        assertEqual(cleanupCount, 1, 'the previous view cleanup should run exactly once');
        assertTrue(firstSignal.aborted, 'the previous view signal should be aborted');
        assertEqual(firstNavigate('/third'), undefined, 'a stale scoped navigate must be a no-op');
        assertEqual(router.getPath(), '/second', 'a stale navigate must not change the route');
        assertEqual(navigations.join('|'), '/first|/second', 'stale navigation must not render or notify');

        router.render('/third');
        assertEqual(cleanupCount, 1, 'the first view cleanup must not run again');
    } finally {
        router.stop();
    }
}

export async function testStopRunsCleanupAndAbortsTheCurrentSignal() {
    const container = document.createElement('div');
    const order = [];
    let context = null;
    const router = createRouter({
        container,
        routes: {
            '/first': (viewContext) => {
                context = viewContext;
                viewContext.onCleanup(() => order.push('first'));
                viewContext.onCleanup(() => order.push('second'));
                const node = document.createElement('div');
                node.dataset.view = 'first';
                return node;
            },
        },
        notFound: textView('section', 'not-found'),
    });

    router.render('/first');
    const navigate = context.navigate;
    router.stop();

    assertEqual(order.join('|'), 'second|first', 'cleanups should run once in reverse registration order');
    assertTrue(context.signal.aborted, 'stop should abort the current view signal');
    assertEqual(container.childElementCount, 0, 'stop should remove the current view');
    assertEqual(navigate('/first'), undefined, 'navigation after stop must be a no-op');

    router.stop();
    assertEqual(order.join('|'), 'second|first', 'repeated stop calls must not rerun cleanup');
}

export async function testCleanupErrorsAreReportedAndNavigationContinues() {
    const container = document.createElement('div');
    const errors = [];
    let survivingCleanup = 0;
    const router = createRouter({
        container,
        routes: {
            '/first': (context) => {
                context.onCleanup(() => {
                    throw new Error('cleanup exploded');
                });
                context.onCleanup(() => {
                    survivingCleanup++;
                });
                return textView('section', 'first')(context);
            },
            '/second': textView('section', 'second'),
        },
        notFound: textView('section', 'not-found'),
        reportError: (error) => errors.push(error),
    });
    try {
        router.render('/first');
        router.render('/second');

        assertEqual(container.querySelector('[data-view]')?.textContent, 'second',
            'a failing cleanup must not stop navigation');
        assertEqual(errors.length, 1, 'cleanup failures should be reported');
        assertEqual(errors[0].message, 'cleanup exploded');
        assertEqual(survivingCleanup, 1, 'remaining cleanup callbacks should still run');
    } finally {
        router.stop();
    }
}

export async function testTeardownHookRunsBeforeTheNextFactoryAndOnStop() {
    const container = document.createElement('div');
    const events = [];
    const router = createRouter({
        container,
        routes: {
            '/first': (context) => {
                events.push('first');
                return textView('section', 'first')(context);
            },
            '/second': (context) => {
                events.push('second');
                return textView('section', 'second')(context);
            },
        },
        notFound: textView('section', 'not-found'),
        onTeardown: () => events.push('teardown'),
    });
    router.render('/first');
    router.render('/second');

    assertEqual(events.join('|'), 'first|teardown|second',
        'the teardown hook should run before the next factory (but not before the first)');

    router.stop();
    assertEqual(events.join('|'), 'first|teardown|second|teardown',
        'stop should run the teardown hook once for the active view');
}

export async function testInternalLinkClickIsIntercepted() {
    await withHistoryStub(async () => {
        const container = document.createElement('div');
        const router = createRouter({
            container,
            routes: {
                '/': textView('section', 'home'),
                '/login': textView('section', 'login'),
            },
            notFound: textView('section', 'not-found'),
        });
        const fixture = document.getElementById('test-fixture');
        const link = document.createElement('a');
        link.href = '/login';
        link.textContent = 'Login';
        fixture.append(link);
        try {
            router.start();
            // start() renders the runner page's own path, which is not a client route.
            assertEqual(container.querySelector('[data-view]')?.dataset.view, 'not-found');

            const event = new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 });
            link.dispatchEvent(event);
            await settle();

            assertTrue(event.defaultPrevented, 'internal navigation should preventDefault');
            assertEqual(container.querySelector('[data-view]')?.dataset.view, 'login');
            assertEqual(router.getPath(), '/login');
        } finally {
            router.stop();
            link.remove();
        }
    });
}

export async function testExternalLinkClickIsNotIntercepted() {
    const container = document.createElement('div');
    const router = createRouter({
        container,
        routes: { '/': textView('section', 'home') },
        notFound: textView('section', 'not-found'),
    });
    const fixture = document.getElementById('test-fixture');
    const link = document.createElement('a');
    link.href = 'https://example.com/external';
    link.textContent = 'External';
    fixture.append(link);
    try {
        router.start();
        const before = container.querySelector('[data-view]')?.dataset.view;

        // The runner's navigation guard prevents the real cross-document
        // navigation (untrusted clicks still trigger it in Chromium); mute it
        // because this default action is intentional here.
        muteNavigation(true);
        const event = new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 });
        link.dispatchEvent(event);
        muteNavigation(false);

        assertTrue(!event.defaultPrevented, 'external links should keep default behaviour');
        assertEqual(container.querySelector('[data-view]')?.dataset.view, before, 'external click must not re-render');
    } finally {
        muteNavigation(false);
        router.stop();
        link.remove();
    }
}

export async function testPopstateRendersCurrentLocationAndTearsDownTheOldView() {
    const container = document.createElement('div');
    let renders = 0;
    let cleanups = 0;
    let previousSignal = null;
    const selfView = (context) => {
        renders++;
        previousSignal = context.signal;
        context.onCleanup(() => {
            cleanups++;
        });
        const node = document.createElement('div');
        node.dataset.view = 'self';
        return node;
    };
    const router = createRouter({
        container,
        routes: {
            '/': textView('section', 'home'),
            // The runner page's own path so the popstate handler's
            // render(location.pathname) resolves deterministically on file://.
            [location.pathname]: selfView,
        },
        notFound: textView('section', 'not-found'),
    });
    try {
        router.start();
        assertEqual(container.querySelector('[data-view]')?.dataset.view, 'self');
        const rendersBefore = renders;
        const firstSignal = previousSignal;

        window.dispatchEvent(new PopStateEvent('popstate'));
        assertEqual(renders, rendersBefore + 1, 'popstate should re-render the current location');
        assertEqual(cleanups, 1, 'popstate should run the previous view cleanup once');
        assertTrue(firstSignal.aborted, 'popstate should abort the previous view signal');
        assertEqual(container.querySelector('[data-view]')?.dataset.view, 'self');
    } finally {
        router.stop();
    }
}

export async function testDeferredHomeResponseAfterNavigationCannotChangeTheRouteOrPage() {
    const response = deferred();
    const fetchMock = mockFetch(() => response.promise);
    const restoreFetch = useFetch(fetchMock);
    const container = document.createElement('div');
    const cleanupErrors = [];
    const router = createRouter({
        container,
        routes: {
            '/': (context) => createHomeView(context),
            '/login': textView('section', 'login'),
        },
        notFound: textView('section', 'not-found'),
        reportError: (error) => cleanupErrors.push(error),
    });
    try {
        router.render('/');
        router.render('/login');

        response.resolve({
            status: 200,
            body: {images: [{id: 7}], page: 2, total: 21, perPage: 20, tags: []},
        });
        await settle();

        assertEqual(router.getPath(), '/login', 'a stale home response must not change the route');
        assertEqual(container.querySelector('[data-view]')?.textContent, 'login',
            'a stale home response must not replace the current view');
        assertEqual(fetchMock.calls.length, 1, 'home should only have started one request');
        assertEqual(cleanupErrors.length, 0, 'leaving home must not report cleanup errors');
    } finally {
        router.stop();
        restoreFetch();
    }

    assertEqual(cleanupErrors.length, 0, 'stopping after home teardown must not report cleanup errors');
}

export async function testNavigatingAwayFromImageAndTagsDoesNotReportCleanupErrors() {
    const fetchMock = mockFetch(() => ({status: 200, body: null}));
    const restoreFetch = useFetch(fetchMock);
    const container = document.createElement('div');
    const cleanupErrors = [];
    const session = {getUser: () => testUser({accessLevel: 600})};
    const router = createRouter({
        container,
        routes: {
            '/image': (context) => createImageView({
                session,
                ...context,
                query: new URLSearchParams('id=7'),
            }),
            '/tags': (context) => createTagsView({session, ...context}),
            '/login': textView('section', 'login'),
        },
        notFound: textView('section', 'not-found'),
        reportError: (error) => cleanupErrors.push(error),
    });
    try {
        router.render('/image');
        router.render('/tags');
        router.render('/login');

        assertEqual(cleanupErrors.length, 0, 'leaving image and tags must not report cleanup errors');
    } finally {
        router.stop();
        restoreFetch();
    }

    assertEqual(cleanupErrors.length, 0, 'stopping after the search views must not report cleanup errors');
}

export async function testStopRemovesListeners() {
    const container = document.createElement('div');
    const router = createRouter({
        container,
        routes: { '/': textView('section', 'home') },
        notFound: textView('section', 'not-found'),
    });
    try {
        router.start();
        router.stop();

        // A click after stop() must neither render nor intercept the event.
        // (A plain div avoids triggering a real link navigation.)
        const fixture = document.getElementById('test-fixture');
        const target = document.createElement('div');
        fixture.append(target);
        container.replaceChildren();
        const event = new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 });
        target.dispatchEvent(event);
        assertEqual(container.childElementCount, 0, 'stopped router should not render');
        assertTrue(!event.defaultPrevented, 'stopped router should not intercept clicks');
        target.remove();
    } finally {
        router.stop();
    }
}

export async function testAsyncNavigationGuardDelaysTeardownUntilApproved() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let cleanups = 0;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    context.onCleanup(() => {
                        cleanups++;
                    });
                    context.onBeforeNavigate(() => guard.promise);
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.render('/first');
            const navigation = router.navigate('/second');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'first');
            assertEqual(cleanups, 0, 'a pending guard must not tear down the current view');
            assertEqual(history.push.length, 0, 'history should wait for guard approval');

            guard.resolve(true);
            assertEqual(await navigation, '/second');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'second');
            assertEqual(cleanups, 1);
            assertEqual(history.push.length, 1);
            assertEqual(history.push[0].url, '/second');
        } finally {
            router.stop();
        }
    });
}

export async function testAsyncNavigationGuardFailureKeepsTheCurrentViewMounted() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let cleanups = 0;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    context.onCleanup(() => {
                        cleanups++;
                    });
                    context.onBeforeNavigate(() => guard.promise);
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.render('/first');
            const navigation = router.navigate('/second');
            guard.resolve(false);
            assertEqual(await navigation, undefined);
            assertEqual(container.querySelector('[data-view]')?.textContent, 'first');
            assertEqual(router.getPath(), '/first');
            assertEqual(cleanups, 0, 'a cancelled navigation must not clean up the current view');
            assertEqual(history.push.length, 0);
        } finally {
            router.stop();
        }
    });
}

export async function testCancelledPopstateRestoresThePreviousUrlAfterAnAsyncGuard() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let firstRenders = 0;
        let syncUrl = null;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    firstRenders++;
                    syncUrl = context.syncUrl;
                    context.onBeforeNavigate(() => guard.promise);
                    return textView('section', 'first')(context);
                },
                [location.pathname]: textView('section', 'current-location'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.render('/first');
            assertEqual(firstRenders, 1);
            assertEqual(syncUrl('/first?task=101#draft', {replace: true}), '/first');
            const replacementsBeforePopstate = history.replace.length;
            window.dispatchEvent(new PopStateEvent('popstate'));
            assertEqual(container.querySelector('[data-view]')?.textContent, 'first',
                'popstate should wait for the asynchronous guard');
            assertEqual(history.replace.length, replacementsBeforePopstate);

            guard.resolve(false);
            await settle();
            assertEqual(container.querySelector('[data-view]')?.textContent, 'first');
            assertEqual(router.getPath(), '/first');
            assertEqual(firstRenders, 1, 'a cancelled popstate must not render the target');
            assertEqual(history.replace.length, replacementsBeforePopstate + 1);
            assertEqual(history.replace.at(-1).url, '/first?task=101#draft',
                'cancellation should restore the router-synced URL, including query and hash');
        } finally {
            router.stop();
        }
    });
}

export async function testCancelledBackNavigationTraversesForwardWithoutRewritingEntries() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let guardCalls = 0;
        let firstRenders = 0;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    firstRenders++;
                    context.onBeforeNavigate(() => {
                        guardCalls++;
                        return guard.promise;
                    });
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
                [location.pathname]: textView('section', 'current-location'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.render('/second');
            router.navigate('/first?task=101#draft');
            assertEqual(history.push.at(-1).data.__smolcmsRouterIndex, 1);
            const replacements = history.replace.length;
            const pushes = history.push.length;

            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 0},
            }));
            guard.resolve(false);
            await settle();
            assertEqual(history.forward, 1,
                'cancelling a back navigation should traverse forward to the original entry');
            assertEqual(history.back, 0);
            assertEqual(history.replace.length, replacements,
                'the destination entry must not be rewritten');
            assertEqual(history.push.length, pushes);
            assertEqual(container.querySelector('[data-view]')?.textContent, 'first');
            assertEqual(router.getPath(), '/first');

            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 1},
            }));
            await settle();
            assertEqual(guardCalls, 1, 'the corrective popstate should be suppressed');
            assertEqual(firstRenders, 1);
        } finally {
            router.stop();
        }
    });
}

export async function testCancelledForwardNavigationTraversesBackWithoutRewritingEntries() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let guardCalls = 0;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    context.onBeforeNavigate(() => {
                        guardCalls++;
                        return guard.promise;
                    });
                    return textView('section', 'first')(context);
                },
                [location.pathname]: textView('section', 'current-location'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.render('/first');
            const replacements = history.replace.length;
            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 1},
            }));
            guard.resolve(false);
            await settle();
            assertEqual(history.back, 1,
                'cancelling a forward navigation should traverse back to the original entry');
            assertEqual(history.forward, 0);
            assertEqual(history.replace.length, replacements);

            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 0},
            }));
            await settle();
            assertEqual(guardCalls, 1, 'the corrective popstate should not run guards again');
        } finally {
            router.stop();
        }
    });
}

export async function testNewerNavigationWinsWhenAnOlderAsyncGuardFinishesLate() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guards = [deferred(), deferred()];
        let guardCalls = 0;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    context.onBeforeNavigate(() => guards[guardCalls++].promise);
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
                '/third': textView('section', 'third'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.render('/first');
            const firstNavigation = router.navigate('/second');
            const secondNavigation = router.navigate('/third');
            guards[1].resolve(true);
            assertEqual(await secondNavigation, '/third');
            guards[0].resolve(true);
            assertEqual(await firstNavigation, undefined,
                'the stale navigation should not render after a newer navigation');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'third');
            assertEqual(router.getPath(), '/third');
            assertDeepEqualLocal(history.push.map((entry) => entry.url), ['/third']);
        } finally {
            router.stop();
        }
    });
}

export async function testMixedPopstateAndProgrammaticFailureRestoresVisibleUrl() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guards = [deferred(), deferred()];
        let guardCalls = 0;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    context.onBeforeNavigate(() => guards[guardCalls++].promise);
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
                [location.pathname]: textView('section', 'current-location'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.render('/first');
            const replacements = history.replace.length;
            window.dispatchEvent(new PopStateEvent('popstate'));
            const programmatic = router.navigate('/second');
            assertEqual(guardCalls, 2, 'both navigation guards should be pending');

            guards[1].resolve(false);
            assertEqual(await programmatic, undefined);
            assertEqual(container.querySelector('[data-view]')?.textContent, 'first');
            assertEqual(router.getPath(), '/first');
            assertEqual(history.replace.length, replacements + 1,
                'the newer programmatic failure should restore the popstate destination URL');
            assertEqual(history.replace.at(-1).url, '/first');

            guards[0].resolve(false);
            await settle();
            assertEqual(history.replace.length, replacements + 1,
                'the stale popstate completion must not restore a second time');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'first');
        } finally {
            router.stop();
        }
    });
}

export async function testLateSyncUrlDoesNotCancelNewerNavigation() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let syncUrl = null;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    syncUrl = context.syncUrl;
                    context.onBeforeNavigate(() => guard.promise);
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.render('/first');
            const navigation = router.navigate('/second');
            syncUrl('/first?panel=closed', {replace: true});
            guard.resolve(true);

            assertEqual(await navigation, '/second',
                'an older close notification must not invalidate the newer route request');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'second');
            assertEqual(router.getPath(), '/second');
            assertEqual(history.push.at(-1).url, '/second');
        } finally {
            router.stop();
        }
    });
}

export async function testForcedNavigationBypassesAndInvalidatesPendingGuards() {
    await withHistoryStub(async () => {
        const container = document.createElement('div');
        const guard = deferred();
        let guardCalls = 0;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    context.onBeforeNavigate(() => {
                        guardCalls++;
                        return guard.promise;
                    });
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
                '/login': textView('section', 'login'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.render('/first');
            const pending = router.navigate('/second');
            assertEqual(router.navigate('/login', {force: true}), '/login');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'login');
            assertEqual(guardCalls, 1, 'forced navigation should not invoke another guard');

            guard.resolve(false);
            assertEqual(await pending, undefined, 'the older guarded navigation should be stale');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'login');
            assertEqual(router.getPath(), '/login');
        } finally {
            router.stop();
        }
    });
}

export async function testLateSyncDuringPopstateCannotRewriteDestinationEntry() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        const boardUrl = '/projects/board?project=1&task=101';
        let syncUrl = null;
        const router = createRouter({
            container,
            routes: {
                [location.pathname]: textView('section', 'destination'),
                '/projects/board': (context) => {
                    syncUrl = context.syncUrl;
                    context.onBeforeNavigate(() => guard.promise);
                    return textView('section', 'board')(context);
                },
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.navigate(boardUrl);
            assertEqual(history.push.at(-1).data.__smolcmsRouterIndex, 1);
            const replacements = history.replace.length;
            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 0},
            }));
            syncUrl('/projects/board?project=1', {replace: true});
            assertEqual(history.replace.length, replacements,
                'close synchronization should wait for the pending popstate');

            guard.resolve(true);
            await settle();
            assertEqual(container.querySelector('[data-view]')?.textContent, 'destination');
            assertEqual(router.getPath(), location.pathname);
            assertEqual(history.replace.length, replacements,
                'an approved popstate must not inherit the old panel close URL');
            assertTrue(history.replace.at(-1)?.url !== '/projects/board?project=1');
        } finally {
            router.stop();
        }
    });
}

export async function testDeferredPushSyncCannotDuplicateProgrammaticHistoryIndex() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let syncUrl = null;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    syncUrl = context.syncUrl;
                    context.onBeforeNavigate(() => guard.promise);
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.render('/first');
            const navigation = router.navigate('/second');
            syncUrl('/first?task=1', {replace: false});
            assertEqual(history.push.length, 0,
                'push synchronization should wait for the programmatic guard');
            guard.resolve(true);

            assertEqual(await navigation, '/second');
            assertEqual(history.push.length, 1,
                'the superseded view sync should be discarded on teardown');
            assertEqual(history.push[0].url, '/second');
            assertEqual(history.push[0].data.__smolcmsRouterIndex, 1,
                'the approved navigation should receive the only new index');
        } finally {
            router.stop();
        }
    });
}

export async function testTaggedMixedFailureTraversesInsteadOfRewritingDestination() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guards = [deferred(), deferred()];
        let guardCalls = 0;
        const router = createRouter({
            container,
            routes: {
                '/start': textView('section', 'start'),
                '/second': (context) => {
                    context.onBeforeNavigate(() => guards[guardCalls++].promise);
                    return textView('section', 'second')(context);
                },
                '/third': textView('section', 'third'),
                [location.pathname]: textView('section', 'destination'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.render('/start');
            router.navigate('/second');
            const replacements = history.replace.length;
            assertEqual(history.push.at(-1).data.__smolcmsRouterIndex, 1);
            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 0},
            }));
            const programmatic = router.navigate('/third');
            assertEqual(guardCalls, 2);

            guards[1].resolve(false);
            assertEqual(await programmatic, undefined);
            assertEqual(history.forward, 1,
                'the tagged cancellation should traverse forward to the visible entry');
            assertEqual(history.back, 0);
            assertEqual(history.replace.length, replacements,
                'the cancelled destination entry must not be rewritten');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'second');
            assertEqual(router.getPath(), '/second');

            guards[0].resolve(false);
            await settle();
            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 1},
            }));
            await settle();
            assertEqual(history.forward, 1);
            assertEqual(history.replace.length, replacements);
            assertEqual(guardCalls, 2, 'the corrective popstate should not run another guard');
        } finally {
            router.stop();
        }
    });
}

export async function testDeferredSyncFlushedAfterProgrammaticFailureUsesFreshIndex() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let syncUrl = null;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    syncUrl = context.syncUrl;
                    context.onBeforeNavigate(() => guard.promise);
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.render('/first');
            const navigation = router.navigate('/second');
            syncUrl('/first?task=1', {replace: false});
            assertEqual(history.push.length, 0);
            guard.resolve(false);

            assertEqual(await navigation, undefined);
            assertEqual(history.push.length, 1,
                'the retained view sync should flush after navigation failure');
            assertEqual(history.push[0].url, '/first?task=1');
            assertEqual(history.push[0].data.__smolcmsRouterIndex, 1);
            assertEqual(container.querySelector('[data-view]')?.textContent, 'first');
            assertEqual(router.getPath(), '/first');
        } finally {
            router.stop();
        }
    });
}

export async function testDeferredCloseSyncFlushedOnlyAfterCorrectiveTraversal() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        const boardUrl = '/projects/board?project=1&task=101';
        let syncUrl = null;
        const router = createRouter({
            container,
            routes: {
                [location.pathname]: textView('section', 'destination'),
                '/projects/board': (context) => {
                    syncUrl = context.syncUrl;
                    context.onBeforeNavigate(() => guard.promise);
                    return textView('section', 'board')(context);
                },
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.navigate(boardUrl);
            const replacements = history.replace.length;
            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 0},
            }));
            syncUrl('/projects/board?project=1', {replace: true});
            guard.resolve(false);
            await settle();

            assertEqual(history.forward, 1,
                'cancellation should first traverse back to the visible board entry');
            assertEqual(history.replace.length, replacements,
                'close sync must wait for the corrective popstate');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'board');

            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 1},
            }));
            await settle();
            assertEqual(history.replace.length, replacements + 1);
            assertEqual(history.replace.at(-1).url, '/projects/board?project=1');
            assertEqual(history.replace.at(-1).data.__smolcmsRouterIndex, 1);
            assertEqual(router.getPath(), '/projects/board');
        } finally {
            router.stop();
        }
    });
}

export async function testForcedNavigationDuringPendingPopstateUsesBrowserHistoryIndex() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let guardCalls = 0;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    context.onBeforeNavigate(() => {
                        guardCalls++;
                        return guard.promise;
                    });
                    return textView('section', 'first')(context);
                },
                '/third': textView('section', 'third'),
                [location.pathname]: textView('section', 'second'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.render('/first');
            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 1},
            }));
            assertEqual(guardCalls, 1);

            assertEqual(router.navigate('/third', {force: true}), '/third');
            assertEqual(history.push.length, 1);
            assertEqual(history.push[0].url, '/third');
            assertEqual(history.push[0].data.__smolcmsRouterIndex, 2,
                'the forced push must start after the browser destination index');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'third');

            const pushes = history.push.length;
            const replacements = history.replace.length;
            guard.resolve(false);
            await settle();
            assertEqual(history.push.length, pushes,
                'the stale popstate completion must not add history');
            assertEqual(history.replace.length, replacements,
                'the stale popstate completion must not restore an obsolete URL');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'third');
        } finally {
            guard.resolve(false);
            router.stop();
        }
    });
}

export async function testStalePendingPopstateDoesNotBlockNewViewSyncOrRestart() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guard = deferred();
        let syncUrl = null;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    context.onBeforeNavigate(() => guard.promise);
                    return textView('section', 'first')(context);
                },
                '/third': (context) => {
                    syncUrl = context.syncUrl;
                    return textView('section', 'third')(context);
                },
                [location.pathname]: (context) => {
                    syncUrl = context.syncUrl;
                    return textView('section', 'second')(context);
                },
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.render('/first');
            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 1},
            }));
            assertEqual(router.navigate('/third', {force: true}), '/third');

            const pushes = history.push.length;
            assertEqual(syncUrl('/third?task=1'), '/third',
                'an obsolete pending popstate must not defer the new view sync');
            assertEqual(history.push.length, pushes + 1);
            assertEqual(history.push.at(-1).url, '/third?task=1');

            router.stop();
            router.start();
            const restartPushes = history.push.length;
            const restartReplacements = history.replace.length;
            assertEqual(syncUrl('/restarted?task=1', {replace: true}), '/restarted',
                'stop/restart must reset obsolete pending navigation state');
            assertEqual(history.push.length, restartPushes);
            assertEqual(history.replace.length, restartReplacements + 1);
            assertEqual(history.replace.at(-1).url, '/restarted?task=1');

            guard.resolve(false);
            await settle();
            assertEqual(history.push.length, restartPushes,
                'the pre-restart guard must not write history after restart');
            assertEqual(history.replace.length, restartReplacements + 1,
                'the pre-restart guard must not restore a URL after restart');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'second');
            assertEqual(router.getPath(), '/restarted');
        } finally {
            guard.resolve(false);
            router.stop();
        }
    });
}

export async function testStaleGuardCompletionCannotClearNewerPendingNavigation() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guards = [deferred(), deferred()];
        let guardCalls = 0;
        let syncUrl = null;
        const router = createRouter({
            container,
            routes: {
                '/first': (context) => {
                    syncUrl = context.syncUrl;
                    context.onBeforeNavigate(() => guards[guardCalls++].promise);
                    return textView('section', 'first')(context);
                },
                '/second': textView('section', 'second'),
                '/third': textView('section', 'third'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.render('/first');
            const older = router.navigate('/second');
            const newer = router.navigate('/third');
            assertEqual(guardCalls, 2);

            guards[0].resolve(true);
            assertEqual(await older, undefined);
            const replacements = history.replace.length;
            assertEqual(syncUrl('/first?task=1', {replace: true}), undefined,
                'a stale completion must not clear the newer pending marker');
            assertEqual(history.replace.length, replacements,
                'URL synchronization must remain deferred for the newer guard');

            guards[1].resolve(false);
            assertEqual(await newer, undefined);
            assertEqual(history.replace.length, replacements + 1,
                'the retained sync should flush when the newer guard finishes');
            assertEqual(history.replace.at(-1).url, '/first?task=1');
        } finally {
            guards[0].resolve(false);
            guards[1].resolve(false);
            router.stop();
        }
    });
}

export async function testMixedCancellationWithSameUrlUsesHistoryIndex() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guards = [deferred(), deferred()];
        const sameUrl = location.pathname + location.search + location.hash;
        let guardCalls = 0;
        const router = createRouter({
            container,
            routes: {
                [location.pathname]: (context) => {
                    context.onBeforeNavigate(() => {
                        const guard = guards[guardCalls++];
                        return guard?.promise ?? true;
                    });
                    return textView('section', 'same')(context);
                },
                '/other': textView('section', 'other'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.navigate(sameUrl, {force: true});
            assertEqual(history.push.at(-1).data.__smolcmsRouterIndex, 1);
            const replacements = history.replace.length;
            const pushes = history.push.length;

            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 0},
            }));
            const programmatic = router.navigate('/other');
            assertEqual(guardCalls, 2);
            guards[1].resolve(false);
            assertEqual(await programmatic, undefined);

            assertEqual(history.forward, 1,
                'equal URLs with different indices still require corrective traversal');
            assertEqual(history.back, 0);
            assertEqual(history.replace.length, replacements,
                'the shared destination URL must not be rewritten');
            assertEqual(history.push.length, pushes);
            assertEqual(container.querySelector('[data-view]')?.textContent, 'same');
            assertEqual(router.getPath(), location.pathname);

            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 1},
            }));
            await settle();
            assertEqual(guardCalls, 2, 'the corrective popstate should not run another guard');
            guards[0].resolve(false);
            await settle();
            assertEqual(history.forward, 1,
                'the stale popstate completion must not traverse again');
            assertEqual(history.replace.length, replacements);
        } finally {
            guards[0].resolve(false);
            guards[1].resolve(false);
            router.stop();
        }
    });
}

export async function testApprovedNavigationClearsSupersededCorrectiveTraversal() {
    await withHistoryStub(async (history) => {
        const container = document.createElement('div');
        const guards = [deferred(), deferred()];
        let guardCalls = 0;
        let syncUrl = null;
        const router = createRouter({
            container,
            routes: {
                '/second': (context) => {
                    context.onBeforeNavigate(() => guards[guardCalls++].promise);
                    return textView('section', 'second')(context);
                },
                '/third': (context) => {
                    syncUrl = context.syncUrl;
                    return textView('section', 'third')(context);
                },
                [location.pathname]: textView('section', 'start'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.start();
            router.navigate('/second', {force: true});
            window.dispatchEvent(new PopStateEvent('popstate', {
                state: {__smolcmsRouterIndex: 0},
            }));
            guards[0].resolve(false);
            await settle();
            assertEqual(history.forward, 1,
                'cancelling Back should start a corrective forward traversal');

            // The history stub deliberately delivers no corrective popstate:
            // pushState below supersedes and cancels that pending traversal.
            const navigation = router.navigate('/third');
            assertEqual(guardCalls, 2);
            guards[1].resolve(true);
            assertEqual(await navigation, '/third');

            const replacements = history.replace.length;
            assertEqual(syncUrl('/third?step=new&task=1', {replace: true}), '/third',
                'the new view must not wait for a corrective event that will never arrive');
            assertEqual(history.replace.length, replacements + 1);
            assertEqual(history.replace.at(-1).url, '/third?step=new&task=1');
            assertEqual(history.replace.at(-1).data.__smolcmsRouterIndex, 1);
            await settle();
            assertEqual(history.replace.length, replacements + 1,
                'the committed sync must not remain deferred');
        } finally {
            guards[0].resolve(false);
            guards[1].resolve(false);
            router.stop();
        }
    });
}

export async function testNavigationDuringDeleteRendersDestinationAndDiscardsCloseSync() {
    await withHistoryStub(async (history) => {
        const deleteResponse = deferred();
        const state = {id: 11, name: 'TODO', kind: 'todo', position: 2};
        const fetchMock = mockFetch((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return {
                    status: 200,
                    body: {owned: [{id: 1, name: 'Alpha'}], assigned: []},
                };
            }
            if (path === '/api/projects/1/board') {
                return {
                    status: 200,
                    body: {
                        project: {id: 1, name: 'Alpha'},
                        columns: [{
                            state,
                            tasks: [{
                                id: 101,
                                title: 'Task',
                                projectIdValue: 'ALP-101',
                                priority: 5,
                                created: '2026-12-01T10:00:00Z',
                            }],
                            hasMore: false,
                        }],
                    },
                };
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
                return deleteResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {
                    status: 200,
                    body: {
                        task: {
                            id: 101,
                            title: 'Task',
                            description: '',
                            priority: 5,
                            revision: 1,
                            created: '2026-12-01T10:00:00Z',
                            memberships: [{
                                projectId: 1,
                                projectName: 'Alpha',
                                projectIdValue: 'ALP-101',
                                stateId: 11,
                                stateName: 'TODO',
                                states: [state],
                            }],
                            availableFields: [],
                            fieldValues: [],
                            dependencies: [],
                            dependents: [],
                            hiddenDependencyCount: 0,
                        },
                    },
                };
            }
            return {status: 204};
        });
        const restoreFetch = useFetch(fetchMock);
        const container = document.createElement('div');
        document.getElementById('test-fixture').append(container);
        const router = createRouter({
            container,
            routes: {
                '/projects/board': (context) => createProjectBoardView({
                    ...context,
                    query: new URLSearchParams('project=1'),
                    session: {getUser: () => testUser()},
                }),
                '/projects': textView('section', 'projects'),
            },
            notFound: textView('section', 'not-found'),
        });
        try {
            router.render('/projects/board?project=1');
            await settle();
            const cardButton = container.querySelector(
                '.project-board-card[data-task-id="101"] .project-board-card-button',
            );
            assertTrue(cardButton !== null, 'the board card should render');
            cardButton.click();
            await settle();
            const panel = container.querySelector('.project-task-panel');
            assertTrue(panel !== null, 'the task panel should open');

            panel.querySelector('.project-task-actions-trigger').click();
            panel.querySelector('.project-task-delete').click();
            const dialog = document.querySelector('.confirm-dialog');
            assertTrue(dialog !== null, 'deleting should ask for confirmation');
            dialog.querySelector('.button--primary').click();
            await settle();
            const replacements = history.replace.length;
            let settled = false;
            const navigation = Promise.resolve(router.navigate('/projects')).then((result) => {
                settled = true;
                return result;
            });
            await settle();
            assertEqual(settled, false, 'the router guard should wait for DELETE');

            deleteResponse.resolve({status: 204});
            assertEqual(await navigation, '/projects',
                'navigation started during DELETE must proceed after successful teardown');
            assertEqual(container.querySelector('[data-view]')?.textContent, 'projects');
            assertEqual(container.querySelector('.project-board-page'), null);
            assertEqual(router.getPath(), '/projects');
            assertEqual(history.push.at(-1).url, '/projects');
            assertEqual(history.replace.length, replacements,
                'the approved navigation must discard the old panel close synchronization');
        } finally {
            deleteResponse.resolve({status: 500});
            router.stop();
            restoreFetch();
            container.remove();
            document.querySelectorAll('.modal-backdrop').forEach((modal) => modal.remove());
        }
    });
}
