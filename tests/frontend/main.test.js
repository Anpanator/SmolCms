import {assertEqual, assertFalse, assertRejects, assertTrue, settle} from './assert.js';
import {get, postJson} from '../../public/js/api.js';
import {HttpHeader} from '../../public/js/httpConstants.js';
import {
    bootstrap,
    createUnauthorizedRedirect,
    createErrorBoundary,
    createErrorPanel,
    createRouteMap,
    installGlobalErrorHandlers,
    isModerationRoute,
    ROUTE_TITLES,
    syncHeaderHeight,
} from '../../public/js/main.js';
import {closeAllModals, createConfirmDialog} from '../../public/js/modal.js';
import {createRouter} from '../../public/js/router.js';
import {createSession} from '../../public/js/session.js';
import {createProjectBoardView} from '../../public/js/views/projectBoard.js';
import {RoutePath} from '../../public/js/routes.js';
import {deferred, mockFetch, sessionResponse, submitForm, testUser, useFetch, withHistoryStub} from './mocks.js';
import {
    TASK_STATES,
    taskBoardColumn,
    taskBoardResponse,
    taskBoardTask,
    taskDetail,
    taskProject,
} from './fixtures/taskFixtures.js';

function contentQuery(form, selector) {
    const panel = form.closest?.('.project-task-panel');
    return (panel ?? form).querySelector(selector);
}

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
        RoutePath.GLOBAL_SETTINGS,
        RoutePath.PROJECTS,
        RoutePath.PROJECT_BOARD,
        RoutePath.PROJECT_EDIT,
        RoutePath.PROJECT_SEARCH,
        RoutePath.EXPENSE_CALCULATOR,
    ];

    assertEqual(Object.keys(routes).join('|'), expected.join('|'));
    assertTrue(Object.values(routes).every((factory) => typeof factory === 'function'));
}

export function testExpenseCalculatorRouteUsesTheDedicatedViewAndTitle(fixture) {
    const routes = createRouteMap({session: {getUser: () => null}});
    assertEqual(ROUTE_TITLES[RoutePath.EXPENSE_CALCULATOR], 'Expense Calculator');
    const view = routes[RoutePath.EXPENSE_CALCULATOR]({
        navigate: () => {},
        syncUrl: () => {},
        path: RoutePath.EXPENSE_CALCULATOR,
        signal: new AbortController().signal,
        onCleanup: () => {},
        onBeforeNavigate: () => {},
    });
    assertTrue(view.classList.contains('expense-calculator-page'), 'the route should render the expense calculator page');
    assertEqual(view.querySelector('.expense-calculator-page-title')?.textContent, 'Expense Calculator');
    assertTrue(view.querySelector('.expense-calculator-denied') !== null,
        'an anonymous session should see the permission notice');
    fixture.append(view);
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
        closeAllModals();
        restoreFetch();
        appRoot.remove();
    }
}

export async function testBootstrapDestroyClearsTransportAndReplacementIsolatesStaleSession(fixture) {
    let sessionLoads = 0;
    const fetchMock = mockFetch((url) => {
        if (url === RoutePath.API_SESSION) {
            sessionLoads++;
            return sessionResponse(
                testUser({id: sessionLoads}),
                false,
                sessionLoads === 1 ? 'first-session-token' : 'second-session-token',
            );
        }
        if (url === '/api/unauthorized') {
            return {status: 401, body: null};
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
            const firstSession = app.session;
            await postJson('/api/probe', {});
            assertEqual(
                fetchMock.calls.at(-1).options.headers[HttpHeader.X_CSRF_TOKEN],
                'first-session-token',
                'the first app should attach its session token',
            );

            app.destroy();
            app = null;
            await postJson('/api/probe', {});
            assertEqual(
                HttpHeader.X_CSRF_TOKEN in fetchMock.calls.at(-1).options.headers,
                false,
                'bootstrap.destroy must remove its session CSRF token',
            );
            await assertRejects(() => get('/api/unauthorized'));
            assertEqual(history.push.filter((call) => call.url === RoutePath.LOGIN).length, 0,
                'bootstrap.destroy must remove its unauthorized handler');

            app = await bootstrap({appRoot, installErrorHandlers: false});
            app.router.navigate(RoutePath.REGISTER);
            await settle();
            await postJson('/api/probe', {});
            assertEqual(
                fetchMock.calls.at(-1).options.headers[HttpHeader.X_CSRF_TOKEN],
                'second-session-token',
                'the replacement app should attach only its own session token',
            );

            firstSession.dispose();
            await postJson('/api/probe', {});
            assertEqual(
                fetchMock.calls.at(-1).options.headers[HttpHeader.X_CSRF_TOKEN],
                'second-session-token',
                'disposing the stale first session must not clear the replacement token',
            );

            await assertRejects(() => get('/api/unauthorized'));
            assertEqual(firstSession.getUser()?.id, 1, 'the stale session must not handle the replacement 401');
            assertEqual(app.session.getUser(), null, 'the replacement session must clear its own user on 401');
            assertEqual(app.router.getPath(), RoutePath.LOGIN,
                'the replacement app must navigate to login for its own 401');
            assertEqual(history.push.filter((call) => call.url === RoutePath.LOGIN).length, 1,
                'only the replacement app unauthorized handler should redirect once');
        });
    } finally {
        if (app !== null) {
            app.destroy();
        }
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

export async function testGlobal401DuringDirtyPanelFlushForcesLoginAndClosesModal(fixture) {
    const patchResponse = deferred();
    const state = {...TASK_STATES[0]};
    const project = taskProject({
        projectId: 1,
        projectName: 'Alpha',
        slug: 'alpha',
        projectIdValue: 'ALP-101',
        stateId: state.id,
        stateName: state.name,
        stateKind: state.kind,
        position: state.position,
        states: [state],
    });
    const board = taskBoardResponse({
        states: [state],
        columns: [taskBoardColumn({
            state,
            tasks: [taskBoardTask({
                id: 101,
                title: 'Task',
                projectIdValue: 'ALP-101',
                stateId: state.id,
            })],
        })],
    });
    const detail = taskDetail({
        id: 101,
        title: 'Task',
        description: '',
        priority: 5,
        revision: 1,
        projects: [project],
        availableFields: [],
        fieldValues: {},
        dependencies: [],
        dependents: [],
        hiddenDependencyCount: 0,
    });
    const fetchMock = mockFetch((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === RoutePath.API_SESSION) {
            return sessionResponse(testUser({accessLevel: 500}));
        }
        if (path === '/api/projects') {
            return {status: 200, body: {owned: [{id: 1, name: 'Alpha'}], assigned: []}};
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: board};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 200, body: null};
    });
    const restoreFetch = useFetch(fetchMock);
    const appRoot = document.createElement('div');
    appRoot.id = 'app';
    fixture.append(appRoot);
    let app = null;
    let session = null;
    try {
        await withHistoryStub(async (history) => {
            const router = createRouter({
                container: appRoot,
                routes: {
                    [RoutePath.PROJECT_BOARD]: (context) => createProjectBoardView({
                        ...context,
                        query: new URLSearchParams('project=1'),
                        session,
                    }),
                    [RoutePath.LOGIN]: () => {
                        const node = document.createElement('div');
                        node.dataset.view = 'login';
                        return node;
                    },
                },
                notFound: () => document.createElement('div'),
                onTeardown: closeAllModals,
            });
            session = createSession({
                onUnauthorized: createUnauthorizedRedirect({
                    navigate: (path, options) => router.navigate(path, options),
                    getPath: () => router.getPath(),
                }),
            });
            await session.load();
            app = {router, destroy: () => {
                session.dispose();
                router.stop();
            }};
            router.render(`${RoutePath.PROJECT_BOARD}?project=1`);
            await settle();
            const cardButton = appRoot.querySelector(
                '.project-board-card[data-task-id="101"] .project-board-card-button',
            );
            assertTrue(cardButton !== null, 'the board card should render');
            cardButton.click();
            await settle();
            const form = appRoot.querySelector('.project-task-edit-form');
            assertTrue(form !== null, 'the task edit form should render');
            const title = contentQuery(form, 'input[name="title"]');
            title.value = 'Unauthorized draft';
            title.dispatchEvent(new Event('input', {bubbles: true}));
            form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
            await settle();
            const deleteButton = appRoot.querySelector('.project-task-delete');
            assertTrue(deleteButton !== null, 'the delete control should render');
            appRoot.querySelector('.project-task-actions-trigger').click();
            deleteButton.click();
            await settle();
            assertTrue(document.querySelector('.modal-backdrop') !== null,
                'the delete confirmation should be open while the PATCH is pending');

            patchResponse.resolve({status: 401, body: null});
            await settle();

            assertEqual(session.getUser(), null, 'the global 401 handler must clear the cached session user');
            assertEqual(app.router.getPath(), RoutePath.LOGIN,
                'global 401 must bypass the failed unsaved-change guard');
            assertEqual(appRoot.querySelector('.project-board-page'), null,
                'the protected board must be torn down');
            assertEqual(document.querySelector('.modal-backdrop'), null,
                'the abandoned delete modal must be closed');
            assertEqual(history.push.filter((call) => call.url === RoutePath.LOGIN).length, 1,
                'exactly one forced login navigation should be recorded');
        });
    } finally {
        if (app !== null) {
            app.destroy();
        } else {
            session?.dispose();
        }
        patchResponse.resolve({status: 401, body: null});
        closeAllModals();
        restoreFetch();
        appRoot.remove();
    }
}
