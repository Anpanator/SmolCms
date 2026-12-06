import {assertEqual, assertTrue} from './assert.js';
import {
    createErrorBoundary,
    createErrorPanel,
    createRouteMap,
    installGlobalErrorHandlers,
    isModerationRoute,
    ROUTE_TITLES,
    syncHeaderHeight,
} from '../../public/js/main.js';
import {RoutePath} from '../../public/js/routes.js';

export function testMainRouteRegistryCoversEveryClientPage() {
    const routes = createRouteMap({session: {}, navigate: () => {}});
    const expected = [
        RoutePath.START_PAGE,
        RoutePath.LOGIN,
        RoutePath.REGISTER,
        RoutePath.SETTINGS,
        RoutePath.USER_PROFILE,
        RoutePath.UPLOAD_IMAGE,
        RoutePath.IMAGE_DISPLAY,
        RoutePath.TAGME_QUEUE,
        RoutePath.IMAGE_REVIEW,
        RoutePath.TAG_QUEUE,
        RoutePath.DELETE_QUEUE,
        RoutePath.TAGS_PAGE,
        RoutePath.USER_MANAGEMENT,
        RoutePath.AUDIT_LOG,
        RoutePath.PROJECTS,
        RoutePath.PROJECT_BOARD,
        RoutePath.PROJECT_EDIT,
        RoutePath.PROJECT_SEARCH,
    ];

    assertEqual(Object.keys(routes).join('|'), expected.join('|'));
    assertTrue(Object.values(routes).every((factory) => typeof factory === 'function'));
}

export function testMainProvidesATitleForEveryClientPage() {
    const routes = createRouteMap({session: {}, navigate: () => {}});
    assertEqual(
        Object.keys(ROUTE_TITLES).sort().join('|'),
        Object.keys(routes).sort().join('|'),
        'every client page needs a document title',
    );
    assertTrue(Object.values(ROUTE_TITLES).every((title) => typeof title === 'string' && title !== ''));
}

export function testMainIdentifiesOnlyModerationRoutes() {
    assertTrue(isModerationRoute(RoutePath.IMAGE_REVIEW));
    assertTrue(isModerationRoute(RoutePath.TAG_QUEUE));
    assertTrue(isModerationRoute(RoutePath.DELETE_QUEUE));
    assertTrue(!isModerationRoute(RoutePath.START_PAGE));
    assertTrue(!isModerationRoute(RoutePath.TAGS_PAGE));
}

export function testErrorBoundaryShowsAGenericPanelAndReloads() {
    const reported = [];
    let reloads = 0;
    const boundary = createErrorBoundary({
        onReload: () => reloads++,
        reportError: (error) => reported.push(error),
    });
    const routes = boundary.guardRoutes({
        [RoutePath.START_PAGE]: () => {
            throw new Error('secret implementation detail');
        },
    });

    const panel = routes[RoutePath.START_PAGE]({navigate: () => {}, path: RoutePath.START_PAGE});

    assertTrue(panel.classList.contains('error-boundary'));
    assertEqual(panel.getAttribute('role'), 'alert');
    assertEqual(reported.length, 1, 'the thrown error should be reported');
    assertEqual(reported[0].message, 'secret implementation detail');
    assertTrue(!panel.textContent.includes('secret implementation detail'), 'internals must not be rendered');
    assertTrue(panel.textContent.includes('Something went wrong'));

    panel.querySelector('.error-boundary-reload').click();
    assertEqual(reloads, 1, 'the reload action should be wired');
}

export function testErrorBoundaryGuardsUnknownPathsToo() {
    const boundary = createErrorBoundary({reportError: () => {}});
    const factory = boundary.guard(() => {
        throw new Error('not found crashed');
    });
    const panel = factory({navigate: () => {}, path: '/missing'});
    assertTrue(panel.classList.contains('error-boundary'));
}

export function testErrorPanelRendersWithoutAnError() {
    const panel = createErrorPanel({onReload: () => {}});
    assertTrue(panel.classList.contains('page'));
    assertEqual(panel.querySelector('button')?.textContent, 'Reload');
}

export function testGlobalErrorHandlersLogAndCanBeRemoved() {
    const listeners = new Map();
    const target = {
        addEventListener(type, listener) {
            listeners.set(type, listener);
        },
        removeEventListener(type) {
            listeners.delete(type);
        },
    };
    const logs = [];
    const consoleObject = {
        error(...args) {
            logs.push(args);
        },
    };

    const uninstall = installGlobalErrorHandlers(target, consoleObject);
    assertTrue(listeners.has('error'));
    assertTrue(listeners.has('unhandledrejection'));

    listeners.get('error')({error: new Error('boom')});
    listeners.get('unhandledrejection')({reason: new Error('rejected')});

    assertEqual(logs.length, 2);
    assertEqual(logs[0][0], 'Unhandled application error.');
    assertEqual(logs[1][0], 'Unhandled application error.');
    assertEqual(document.querySelector('.error-boundary'), null, 'global handlers must not render internals');

    uninstall();
    assertEqual(listeners.size, 0, 'uninstall should remove both handlers');
}

export function testGlobalErrorHandlersAreIdempotent() {
    const listeners = new Map();
    const target = {
        addEventListener(type, listener) {
            listeners.set(type, listener);
        },
        removeEventListener(type) {
            listeners.delete(type);
        },
    };
    const uninstall = installGlobalErrorHandlers(target, {error: () => {}});
    const secondUninstall = installGlobalErrorHandlers(target, {error: () => {}});
    try {
        assertEqual(listeners.size, 2, 'repeated installation must not stack handlers');
    } finally {
        secondUninstall();
        uninstall();
    }
    assertEqual(listeners.size, 0);
}

export function testMainTracksWrappedHeaderHeight(fixture) {
    const header = document.createElement('header');
    header.className = 'site-header';
    header.style.height = '57px';
    fixture.append(header);

    const root = document.documentElement;
    const previousHeight = root.style.getPropertyValue('--site-header-height');
    const tracking = syncHeaderHeight(header, root);
    try {
        assertEqual(root.style.getPropertyValue('--site-header-height'), '57px',
            'the header height should be published immediately for viewport-sized views');

        header.style.height = '105px';
        tracking.update();
        assertEqual(root.style.getPropertyValue('--site-header-height'), '105px',
            'updates should reflect a wrapped header');
    } finally {
        tracking.disconnect();
        if (previousHeight === '') {
            root.style.removeProperty('--site-header-height');
        } else {
            root.style.setProperty('--site-header-height', previousHeight);
        }
        header.remove();
    }
}
