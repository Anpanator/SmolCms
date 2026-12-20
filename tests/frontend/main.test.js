import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {setUnauthorizedHandler} from '../../public/js/api.js';
import {
    bootstrap,
    createErrorBoundary,
    createErrorPanel,
    createRouteMap,
    installGlobalErrorHandlers,
    isModerationRoute,
    ROUTE_TITLES,
    syncHeaderHeight,
} from '../../public/js/main.js';
import {closeAllModals, createConfirmDialog} from '../../public/js/modal.js';
import {RoutePath} from '../../public/js/routes.js';
import {deferred, mockFetch, sessionResponse, submitForm, testUser, useFetch, withHistoryStub} from './mocks.js';

export function testMainRouteRegistryCoversEveryClientPage() {
    const routes = createRouteMap({session: {}});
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
    const routes = createRouteMap({session: {}});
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

export async function testBootstrapGlobal401ClosesUserEditModalAndNavigatesOnce(fixture) {
    const users = [{
        id: 2,
        loginName: 'amy',
        displayName: 'Amy Adams',
        accessLevel: 400,
        registerDate: '2026-10-12 09:30:00',
    }];
    let updateCalls = 0;
    const fetchMock = mockFetch((url, options = {}) => {
        if (url === RoutePath.API_SESSION) {
            return sessionResponse(testUser({accessLevel: 500}));
        }
        if (url === `${RoutePath.API_USERS_UPDATE}?id=2` && options.method === 'POST') {
            updateCalls++;
            return {status: 401, body: null};
        }
        if (url.startsWith(`${RoutePath.API_USERS}?`)) {
            return {status: 200, body: {users, page: 1, perPage: 30, total: users.length}};
        }
        return {status: 200, body: null};
    });
    const restoreFetch = useFetch(fetchMock);
    const appRoot = document.createElement('div');
    appRoot.id = 'app';
    fixture.append(appRoot);

    try {
        await withHistoryStub(async (history) => {
            const app = await bootstrap({appRoot, installErrorHandlers: false});
            try {
                assertTrue(app.session.getUser() !== null, 'bootstrap should load the authenticated session');

                app.router.navigate(RoutePath.USER_MANAGEMENT);
                await settle();
                const editButton = appRoot.querySelector('.users-edit-button');
                assertTrue(editButton !== null, 'the user list should render an edit action');
                editButton.click();
                await settle();
                assertTrue(document.querySelector('.modal-backdrop') !== null,
                    'editing a user should open a modal');

                await submitForm(document.querySelector('.user-edit-form'));

                assertEqual(updateCalls, 1, 'the save should reach the update endpoint once');
                assertEqual(document.querySelector('.modal-backdrop'), null,
                    'the global 401 handler must close the abandoned user-edit modal');
                assertEqual(app.session.getUser(), null, 'the global 401 handler must clear the cached user');
                assertEqual(app.router.getPath(), RoutePath.LOGIN,
                    'the global 401 handler must render the login page');
                assertEqual(
                    history.push.filter((call) => call.url === RoutePath.LOGIN).length,
                    1,
                    'exactly one login navigation should be recorded',
                );
            } finally {
                app.destroy();
            }
        });
    } finally {
        setUnauthorizedHandler(null);
        closeAllModals();
        restoreFetch();
        appRoot.remove();
    }
}

export async function testBootstrapAppliesThemeBeforeFirstRouteAndResetsOnDestroy(fixture) {
    const root = document.documentElement;
    const previousTheme = root.getAttribute('data-theme');
    const previousColorScheme = root.style.colorScheme;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.API_SESSION) {
            return sessionResponse(testUser(), false, null, 'dark');
        }
        assertEqual(root.dataset.theme, 'dark', 'the loaded theme must precede route requests');
        return {status: 200, body: null};
    });
    const restoreFetch = useFetch(fetchMock);
    const appRoot = document.createElement('div');
    appRoot.id = 'app';
    fixture.append(appRoot);
    let app = null;

    try {
        await withHistoryStub(async () => {
            app = await bootstrap({appRoot, installErrorHandlers: false, root});
            assertEqual(root.dataset.theme, 'dark');
            assertEqual(root.style.colorScheme, 'dark');
            app.session.setTheme('light');
            assertEqual(root.dataset.theme, 'light', 'session changes must update the root immediately');
            assertEqual(root.style.colorScheme, 'light');
            app.session.setTheme('dark');
            assertEqual(root.dataset.theme, 'dark');
            app.destroy();
            app = null;
            assertEqual(root.dataset.theme, 'light', 'destroy must reset the root theme');
            assertEqual(root.style.colorScheme, 'light');
        });
    } finally {
        if (app !== null) {
            app.destroy();
        }
        setUnauthorizedHandler(null);
        closeAllModals();
        restoreFetch();
        appRoot.remove();
        if (previousTheme === null) {
            root.removeAttribute('data-theme');
        } else {
            root.setAttribute('data-theme', previousTheme);
        }
        root.style.colorScheme = previousColorScheme;
    }
}

export async function testBootstrapClosesModalsOnNavigationPopstateAndDestroy(fixture) {
    const fetchMock = mockFetch((url) => (url === RoutePath.API_SESSION
        ? sessionResponse(testUser())
        : {status: 200, body: null}));
    const restoreFetch = useFetch(fetchMock);
    const appRoot = document.createElement('div');
    appRoot.id = 'app';
    fixture.append(appRoot);

    let app = null;
    try {
        await withHistoryStub(async () => {
            app = await bootstrap({appRoot, installErrorHandlers: false});

            const navigationDialog = createConfirmDialog({message: 'Navigate away?'});
            assertTrue(document.body.contains(navigationDialog.element), 'the dialog should be open');
            app.router.navigate(RoutePath.LOGIN);
            assertEqual(document.querySelector('.modal-backdrop'), null,
                'normal navigation must close page-scoped modals before rendering the new view');
            assertFalse(await navigationDialog.result,
                'normal navigation must cancel an open confirmation dialog');

            const popstateDialog = createConfirmDialog({message: 'Navigate with popstate?'});
            window.dispatchEvent(new PopStateEvent('popstate'));
            assertEqual(document.querySelector('.modal-backdrop'), null,
                'popstate navigation must close page-scoped modals');
            assertFalse(await popstateDialog.result,
                'popstate navigation must cancel an open confirmation dialog');

            const destroyDialog = createConfirmDialog({message: 'Destroy the app?'});
            app.destroy();
            app = null;
            assertEqual(document.querySelector('.modal-backdrop'), null,
                'bootstrap.destroy must close page-scoped modals');
            assertFalse(await destroyDialog.result,
                'bootstrap.destroy must cancel an open confirmation dialog');
            assertEqual(appRoot.querySelector('.view-container'), null,
                'bootstrap.destroy should remove the view container');
        });
    } finally {
        if (app !== null) {
            app.destroy();
        }
        setUnauthorizedHandler(null);
        closeAllModals();
        restoreFetch();
        appRoot.remove();
    }
}

export async function testDetachedView401StillNavigatesToLoginOnce(fixture) {
    const imagesResponse = deferred();
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.API_SESSION) {
            return sessionResponse(testUser());
        }
        if (url.startsWith(`${RoutePath.API_IMAGES}?`)) {
            return imagesResponse.promise;
        }
        return {status: 200, body: null};
    });
    const restoreFetch = useFetch(fetchMock);
    const appRoot = document.createElement('div');
    appRoot.id = 'app';
    fixture.append(appRoot);

    let app = null;
    try {
        await withHistoryStub(async (history) => {
            app = await bootstrap({appRoot, installErrorHandlers: false});
            try {
                app.router.navigate(RoutePath.START_PAGE);
                await settle();
                assertTrue(fetchMock.calls.some((call) => call.url.startsWith(`${RoutePath.API_IMAGES}?`)),
                    'home should start loading images');

                app.router.navigate(RoutePath.REGISTER);
                imagesResponse.resolve({status: 401, body: null});
                await settle();

                assertEqual(app.session.getUser(), null,
                    'a 401 from an abandoned view must still clear the stale session');
                assertEqual(app.router.getPath(), RoutePath.LOGIN,
                    'a 401 from an abandoned view must still reach the login page');
                assertEqual(
                    history.push.filter((call) => call.url === RoutePath.LOGIN).length,
                    1,
                    'the detached 401 must record exactly one login navigation',
                );
                assertEqual(document.querySelector('.modal-backdrop'), null,
                    'the global 401 path must not leave a modal behind');
            } finally {
                app.destroy();
                app = null;
            }
        });
    } finally {
        if (app !== null) {
            app.destroy();
        }
        setUnauthorizedHandler(null);
        closeAllModals();
        restoreFetch();
        appRoot.remove();
    }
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
