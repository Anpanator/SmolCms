import { assertEqual, assertTrue, settle } from './assert.js';
import { deferred, muteNavigation, mockFetch, testUser, useFetch, withHistoryStub } from './mocks.js';
import { createHomeView } from '../../public/js/views/home.js';
import { createImageView } from '../../public/js/views/image.js';
import { createTagsView } from '../../public/js/views/tags.js';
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
