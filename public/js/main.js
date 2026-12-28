/**
 * SPA entry point. This is the only module that performs work at import
 * time (it is loaded by the shell as <script type="module">).
 */
import {createHeaderNav} from './nav.js';
import {createRouter} from './router.js';
import {createSession} from './session.js';
import {applyTheme, resetTheme} from './theme.js';
import {el} from './dom.js';
import {createHotkeyHandler} from './hotkeys.js';
import {closeAllModals} from './modal.js';
import {RoutePath} from './routes.js';
import {createHomeView} from './views/home.js';
import {createImageView} from './views/image.js';
import {createLoginView} from './views/login.js';
import {createNotFoundView} from './views/notFound.js';
import {createRegisterView} from './views/register.js';
import {createProfileView} from './views/profile.js';
import {createUserProfileView} from './views/userProfile.js';
import {createDeleteQueueView} from './views/deleteQueue.js';
import {createReviewView} from './views/review.js';
import {createTagQueueView} from './views/tagQueue.js';
import {createUploadView} from './views/upload.js';
import {createTagsView} from './views/tags.js';
import {createTagmeView} from './views/tagme.js';
import {createUsersView} from './views/users.js';
import {createAuditLogView} from './views/auditLog.js';
import {createGlobalSettingsView} from './views/globalSettings.js';
import {createProjectsView} from './views/projects.js';
import {createProjectBoardView} from './views/projectBoard.js';
import {createProjectEditView} from './views/projectEdit.js';
import {createProjectSearchView} from './views/projectSearch.js';
import {createExpenseCalculatorView} from './views/expenseCalculator.js';

export const ROUTE_TITLES = Object.freeze({
    [RoutePath.START_PAGE]: 'Home',
    [RoutePath.LOGIN]: 'Log in',
    [RoutePath.REGISTER]: 'Register',
    [RoutePath.SETTINGS]: 'Settings',
    [RoutePath.USER_PROFILE]: 'Profile',
    [RoutePath.UPLOAD_IMAGE]: 'Upload images',
    [RoutePath.IMAGE_DISPLAY]: 'Image',
    [RoutePath.IMAGE_REVIEW]: 'Mod Queue',
    [RoutePath.TAGS_PAGE]: 'Tags',
    [RoutePath.TAG_QUEUE]: 'Tag Queue',
    [RoutePath.DELETE_QUEUE]: 'Delete Queue',
    [RoutePath.TAGME_QUEUE]: 'Tagme',
    [RoutePath.USER_MANAGEMENT]: 'User Management',
    [RoutePath.AUDIT_LOG]: 'Audit Log',
    [RoutePath.GLOBAL_SETTINGS]: 'Global Settings',
    [RoutePath.PROJECTS]: 'Projects',
    [RoutePath.PROJECT_BOARD]: 'Project board',
    [RoutePath.PROJECT_EDIT]: 'Edit project',
    [RoutePath.PROJECT_SEARCH]: 'Search tasks',
    [RoutePath.EXPENSE_CALCULATOR]: 'Expense Calculator',
});

function logClientError(error, consoleObject = console) {
    consoleObject.error('Unhandled application error.', error);
}

/**
 * Generic, user-facing fallback for render failures. The thrown error is
 * logged by the boundary but never shown, so implementation details cannot
 * leak into the page.
 *
 * @param {{onReload?: () => void}} [options]
 * @returns {HTMLElement}
 */
export function createErrorPanel({onReload = () => window.location.reload()} = {}) {
    const reload = el('button', {
        className: 'button button--primary error-boundary-reload',
        attributes: {type: 'button'},
        children: 'Reload',
    });
    reload.addEventListener('click', () => onReload());

    return el('section', {
        className: 'page not-found-page error-boundary',
        attributes: {role: 'alert', 'aria-live': 'assertive'},
        children: [
            el('h1', {className: 'page-title', children: 'Something went wrong'}),
            el('p', {
                className: 'not-found-text',
                children: 'The page could not be displayed. Reload the page to try again.',
            }),
            reload,
        ],
    });
}

/**
 * Guards view factories so one failing view cannot leave the SPA blank.
 *
 * @param {{onReload?: () => void, reportError?: (error: *) => void}} [options]
 */
export function createErrorBoundary({onReload, reportError = logClientError} = {}) {
    function renderError() {
        return createErrorPanel({onReload});
    }

    function guard(factory) {
        return (context) => {
            try {
                return factory(context);
            } catch (error) {
                reportError(error);
                return renderError();
            }
        };
    }

    function guardRoutes(routeMap) {
        return Object.fromEntries(
            Object.entries(routeMap).map(([path, factory]) => [path, guard(factory)]),
        );
    }

    return {guard, guardRoutes, renderError};
}

const errorHandlerTargets = new WeakSet();

/**
 * Logs uncaught errors and rejected promises without rendering internals.
 *
 * @param {Window|EventTarget} target
 * @param {{error: (...args: *) => void}} consoleObject
 * @returns {() => void} uninstall function
 */
export function installGlobalErrorHandlers(target = window, consoleObject = console) {
    if (errorHandlerTargets.has(target)) {
        return () => {};
    }

    const handleError = (event) => logClientError(event?.error ?? event?.message, consoleObject);
    const handleRejection = (event) => logClientError(event?.reason, consoleObject);

    target.addEventListener('error', handleError);
    target.addEventListener('unhandledrejection', handleRejection);
    errorHandlerTargets.add(target);

    return () => {
        target.removeEventListener('error', handleError);
        target.removeEventListener('unhandledrejection', handleRejection);
        errorHandlerTargets.delete(target);
    };
}

export function createRouteMap({session}) {
    return {
        [RoutePath.START_PAGE]: (context) => createHomeView(context),
        [RoutePath.LOGIN]: (context) => createLoginView({session, ...context}),
        [RoutePath.REGISTER]: (context) => createRegisterView(context),
        [RoutePath.SETTINGS]: (context) => createProfileView({session, ...context}),
        [RoutePath.USER_PROFILE]: (context) => createUserProfileView({session, ...context}),
        [RoutePath.UPLOAD_IMAGE]: (context) => createUploadView(context),
        [RoutePath.IMAGE_DISPLAY]: (context) => createImageView({session, ...context}),
        [RoutePath.TAGME_QUEUE]: (context) => createTagmeView({session, ...context}),
        [RoutePath.IMAGE_REVIEW]: (context) => createReviewView({session, ...context}),
        [RoutePath.TAG_QUEUE]: (context) => createTagQueueView({session, ...context}),
        [RoutePath.DELETE_QUEUE]: (context) => createDeleteQueueView({session, ...context}),
        [RoutePath.TAGS_PAGE]: (context) => createTagsView({session, ...context}),
        [RoutePath.USER_MANAGEMENT]: (context) => createUsersView({session, ...context}),
        [RoutePath.AUDIT_LOG]: (context) => createAuditLogView({session, ...context}),
        [RoutePath.GLOBAL_SETTINGS]: (context) => createGlobalSettingsView({session, ...context}),
        [RoutePath.PROJECTS]: (context) => createProjectsView({session, ...context}),
        [RoutePath.PROJECT_BOARD]: (context) => createProjectBoardView({session, ...context}),
        [RoutePath.PROJECT_EDIT]: (context) => createProjectEditView({session, ...context}),
        [RoutePath.PROJECT_SEARCH]: (context) => createProjectSearchView({session, ...context}),
        [RoutePath.EXPENSE_CALCULATOR]: (context) => createExpenseCalculatorView({session, ...context}),
    };
}

export function isModerationRoute(path) {
    return path === RoutePath.IMAGE_REVIEW || path === RoutePath.TAG_QUEUE
        || path === RoutePath.DELETE_QUEUE;
}

/**
 * Publishes the rendered header height so viewport-sized views can subtract it.
 * The header can wrap when the navigation changes or the window narrows, so a
 * ResizeObserver keeps the custom property current.
 *
 * @param {HTMLElement} header
 * @param {HTMLElement} root
 * @returns {{update: () => void, disconnect: () => void}}
 */
export function syncHeaderHeight(header, root = document.documentElement) {
    const update = () => {
        root.style.setProperty('--site-header-height', `${header.getBoundingClientRect().height}px`);
    };
    update();
    const observer = new ResizeObserver(update);
    observer.observe(header);
    return {
        update,
        disconnect() {
            observer.disconnect();
        },
    };
}

/**
 * Builds the single global 401 handler. Login is forced past unsaved-change
 * guards because the session is no longer authorized. Page teardown closes
 * modals; the explicit callback also covers standalone navigation adapters.
 *
 * @param {{navigate: (path: string, options?: {force?: boolean}) => *,
 *   getPath?: () => string|null, closeModals?: () => void}} options
 * @returns {() => void}
 */
export function createUnauthorizedRedirect({
    navigate,
    getPath = () => null,
    closeModals = closeAllModals,
}) {
    return () => {
        if (getPath() === RoutePath.LOGIN) {
            closeModals();
            return;
        }
        const result = navigate(RoutePath.LOGIN, {force: true});
        if (result !== null && typeof result?.then === 'function') {
            void Promise.resolve(result).then(() => closeModals(), () => closeModals());
        } else {
            closeModals();
        }
    };
}

/**
 * Starts the SPA. Exported with injectable seams so the shell wiring and global
 * 401 path can be exercised directly by the frontend tests.
 *
 * @param {{appRoot?: HTMLElement|null, installErrorHandlers?: boolean, root?: HTMLElement}} [options]
 * @returns {Promise<{session: *, router: *, headerNav: *, destroy: () => void}|null>}
 */
export async function bootstrap({
    appRoot = document.getElementById('app'),
    installErrorHandlers = true,
    root = document.documentElement,
} = {}) {
    if (!appRoot) {
        return null;
    }
    appRoot.tabIndex = -1;
    const uninstallErrorHandlers = installErrorHandlers ? installGlobalErrorHandlers() : () => {};

    let router = null;

    /** Hoisted so nav, route factories and the 401 handler can reference it. */
    function navigate(path, options) {
        return router?.navigate(path, options);
    }

    const session = createSession({
        onUnauthorized: createUnauthorizedRedirect({
            navigate,
            getPath: () => router?.getPath() ?? null,
        }),
    });
    await session.load();
    // Apply the server-loaded value before constructing navigation or starting
    // the first route, then follow every subsequent session theme change.
    applyTheme(session.getTheme(), root);
    const unsubscribeTheme = session.subscribe(() => applyTheme(session.getTheme(), root));

    const headerNav = createHeaderNav({ session, navigate, root });

    const viewContainer = el('main', { className: 'view-container' });
    const errorBoundary = createErrorBoundary();
    const routes = errorBoundary.guardRoutes(createRouteMap({session}));

    router = createRouter({
        container: viewContainer,
        routes,
        notFound: errorBoundary.guard((context) => createNotFoundView(context)),
        // Page-scoped modals must never survive the view that opened them.
        // The router calls this after the old view's cleanup but before the
        // new factory, so overlays opened by the new view stay open.
        onTeardown: closeAllModals,
        titles: ROUTE_TITLES,
        onNavigate: (path) => {
            const isModerationQueue = isModerationRoute(path);
            viewContainer.classList.toggle('view-container--review', isModerationQueue);
            if (isModerationQueue) {
                viewContainer.querySelector('.review-page')?.focus({preventScroll: true});
            }
            headerNav.setActive(path);
        },
    });

    const header = el('header', { className: 'site-header', children: headerNav.element });
    appRoot.append(header, viewContainer);
    const hotkeyHandler = createHotkeyHandler(appRoot, () => viewContainer.firstElementChild);
    const headerHeight = syncHeaderHeight(header);
    router.start();

    return {
        session,
        router,
        headerNav,
        destroy() {
            unsubscribeTheme();
            session.dispose();
            router.stop();
            headerNav.destroy();
            hotkeyHandler.destroy();
            headerHeight.disconnect();
            uninstallErrorHandlers();
            header.remove();
            viewContainer.remove();
            resetTheme(root);
        },
    };
}

bootstrap().catch((error) => {
    logClientError(error);
    const appRoot = document.getElementById('app');
    if (appRoot) {
        appRoot.tabIndex = -1;
        appRoot.replaceChildren(createErrorPanel());
    }
});
