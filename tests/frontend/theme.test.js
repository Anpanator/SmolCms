import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {setCsrfToken, setUnauthorizedHandler} from '../../public/js/api.js';
import {createHeaderNav} from '../../public/js/nav.js';
import {RoutePath} from '../../public/js/routes.js';
import {createSession} from '../../public/js/session.js';
import {applyTheme, normalizeTheme, resetTheme} from '../../public/js/theme.js';
import {deferred, mockFetch, sessionResponse, testUser, useFetch} from './mocks.js';

function rootSnapshot(root) {
    return {theme: root.getAttribute('data-theme'), colorScheme: root.style.colorScheme};
}

function restoreRoot(root, snapshot) {
    if (snapshot.theme === null) {
        root.removeAttribute('data-theme');
    } else {
        root.setAttribute('data-theme', snapshot.theme);
    }
    root.style.colorScheme = snapshot.colorScheme;
}

async function createThemeNav(fixture, patchHandler, initialTheme = 'light', user = testUser()) {
    const fetchMock = mockFetch((url, options = {}) => {
        if (url === RoutePath.API_SESSION) {
            return sessionResponse(user, false, 'session-token', initialTheme);
        }
        return patchHandler(url, options);
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    const nav = createHeaderNav({session, navigate: () => {}});
    fixture.append(nav.element);
    return {
        fetchMock,
        nav,
        session,
        restoreFetch: () => {
            setCsrfToken(null);
            restoreFetch();
        },
    };
}

function choice(nav, theme) {
    return nav.element.querySelector(`.theme-option--${theme}`);
}

function focusChoice(nav, theme) {
    nav.element.querySelector('.account-menu > .nav-submenu-trigger').focus();
    nav.element.querySelector('.theme-menu-trigger').focus();
    const button = choice(nav, theme);
    button.focus();
    return button;
}

export function testRootThemeApplicationDefaultsNormalizesAndResets() {
    const root = document.documentElement;
    const snapshot = rootSnapshot(root);
    try {
        resetTheme(root);
        assertEqual(root.dataset.theme, 'light');
        assertEqual(root.style.colorScheme, 'light');
        const lightBackground = getComputedStyle(root).getPropertyValue('--color-bg').trim();

        applyTheme('dark', root);
        assertEqual(root.dataset.theme, 'dark');
        assertEqual(root.style.colorScheme, 'dark');
        assertTrue(getComputedStyle(root).getPropertyValue('--color-bg').trim() !== lightBackground,
            'the SMC-129 dark palette should be exposed by the root attribute');

        applyTheme('not-a-theme', root);
        assertEqual(root.dataset.theme, 'light', 'unknown values must use the light fallback');
        assertEqual(root.style.colorScheme, 'light');
        assertEqual(getComputedStyle(root).getPropertyValue('--color-bg').trim(), lightBackground,
            'light must retain the original root palette');
        assertEqual(normalizeTheme(null), 'light');
        assertEqual(normalizeTheme('dark'), 'dark');
        resetTheme(root);
        assertEqual(root.dataset.theme, 'light');
    } finally {
        restoreRoot(root, snapshot);
    }
}

export async function testSessionRestoresThemeAndResetsForAnotherUserOrLogout() {
    let responseUser = testUser({id: 1});
    let responseTheme = 'dark';
    const fetchMock = mockFetch(() => sessionResponse(responseUser, false, 'token', responseTheme));
    const restoreFetch = useFetch(fetchMock);
    try {
        const session = createSession();
        await session.load();
        assertEqual(session.getTheme(), 'dark', 'login/session restoration must use the top-level value');

        session.setTheme('invalid');
        assertEqual(session.getTheme(), 'light', 'the setter must validate values');
        session.setTheme('dark');
        session.setUser(testUser({id: 2}));
        assertEqual(session.getTheme(), 'light', 'a different user must not inherit the old theme');

        responseUser = null;
        responseTheme = 'dark';
        await session.refresh();
        assertEqual(session.getTheme(), 'light', 'anonymous responses must fall back to light');
        session.setTheme('dark');
        assertEqual(session.getTheme(), 'light', 'anonymous sessions cannot retain a dark preference');
    } finally {
        setCsrfToken(null);
        setUnauthorizedHandler(null);
        restoreFetch();
    }
}

export async function testThemeSelectorSuccessPendingAndDuplicateProtection(fixture) {
    const pending = deferred();
    const {fetchMock, nav, session, restoreFetch} = await createThemeNav(fixture, () => pending.promise);
    const root = document.documentElement;
    const snapshot = rootSnapshot(root);
    try {
        const light = choice(nav, 'light');
        const dark = choice(nav, 'dark');
        assertEqual(light.getAttribute('aria-pressed'), 'true');
        assertEqual(dark.getAttribute('aria-pressed'), 'false');
        assertEqual(light.tagName, 'BUTTON');
        assertEqual(dark.tagName, 'BUTTON');

        focusChoice(nav, 'dark');
        dark.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        await settle();
        assertEqual(document.activeElement, dark, 'pending must not blur the focused choice');
        assertEqual(light.getAttribute('aria-disabled'), 'true');
        assertEqual(dark.getAttribute('aria-disabled'), 'true');
        assertFalse(light.disabled || dark.disabled, 'pending choices must remain focusable');
        assertEqual(getComputedStyle(nav.element.querySelector('.theme-submenu')).visibility, 'visible',
            'the pending submenu must remain visible for keyboard users');
        light.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        dark.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        assertEqual(fetchMock.calls.length, 2, 'only the session load and one PATCH are allowed');
        const patch = fetchMock.calls[1];
        assertEqual(patch.url, RoutePath.API_PROFILE_THEME);
        assertEqual(patch.options.method, 'PATCH');
        assertEqual(JSON.parse(patch.options.body).theme, 'dark');

        pending.resolve({status: 200, body: {theme: 'dark'}});
        await settle();
        assertEqual(session.getTheme(), 'dark');
        assertEqual(root.dataset.theme, 'dark');
        assertEqual(root.style.colorScheme, 'dark');
        assertEqual(light.getAttribute('aria-pressed'), 'false');
        assertEqual(dark.getAttribute('aria-pressed'), 'true');
        assertEqual(document.activeElement, dark, 'success must preserve the focused choice');
        assertEqual(light.getAttribute('aria-disabled'), 'false');
        assertEqual(dark.getAttribute('aria-disabled'), 'false');
        assertEqual(getComputedStyle(nav.element.querySelector('.theme-submenu')).visibility, 'visible');
        assertEqual(nav.element.querySelector('.theme-error').hidden, true);
    } finally {
        nav.destroy();
        setUnauthorizedHandler(null);
        restoreFetch();
        restoreRoot(root, snapshot);
    }
}

export async function testThemeSelectorFailureRetainsSelectionAndShowsInlineError(fixture) {
    const pending = deferred();
    const {nav, session, restoreFetch} = await createThemeNav(fixture, () => pending.promise);
    const root = document.documentElement;
    const snapshot = rootSnapshot(root);
    try {
        applyTheme('light', root);
        const dark = choice(nav, 'dark');
        focusChoice(nav, 'dark');
        dark.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        await settle();
        assertEqual(document.activeElement, dark, 'the choice must retain focus while the request is pending');
        assertFalse(dark.disabled, 'the error-path choice must remain focusable while pending');
        assertEqual(getComputedStyle(nav.element.querySelector('.theme-submenu')).visibility, 'visible');

        pending.resolve({status: 500, body: null});
        await settle();

        assertEqual(session.getTheme(), 'light');
        assertEqual(root.dataset.theme, 'light');
        assertEqual(choice(nav, 'light').getAttribute('aria-pressed'), 'true');
        assertEqual(choice(nav, 'dark').getAttribute('aria-pressed'), 'false');
        const error = nav.element.querySelector('.theme-error');
        assertFalse(error.hidden, 'a failed change must show an inline account-menu error');
        assertTrue(error.textContent.includes('Could not save the theme'));
        assertEqual(document.activeElement, dark, 'the error must not discard keyboard focus');
        assertEqual(getComputedStyle(nav.element.querySelector('.theme-submenu')).visibility, 'visible',
            'the inline error must remain visible inside the open submenu');
        assertEqual(choice(nav, 'light').getAttribute('aria-disabled'), 'false');
        assertEqual(choice(nav, 'dark').getAttribute('aria-disabled'), 'false');
    } finally {
        nav.destroy();
        setUnauthorizedHandler(null);
        restoreFetch();
        restoreRoot(root, snapshot);
    }
}

export async function testThemeFocusSurvivesRenderBeforeDelayedError(fixture) {
    const pending = deferred();
    const {nav, session, restoreFetch} = await createThemeNav(fixture, () => pending.promise);
    const root = document.documentElement;
    const snapshot = rootSnapshot(root);
    try {
        applyTheme('light', root);
        const dark = focusChoice(nav, 'dark');
        dark.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true}));
        await settle();

        session.setQuickTagsEnabled(true);
        await settle();
        let currentDark = choice(nav, 'dark');
        assertEqual(document.activeElement, currentDark,
            'a same-user render must restore focus through the visible menu path');
        assertEqual(getComputedStyle(nav.element.querySelector('.theme-submenu')).visibility, 'visible');

        nav.setActive('/');
        await settle();
        currentDark = choice(nav, 'dark');
        assertEqual(document.activeElement, currentDark, 'setActive must preserve the focused choice');
        assertEqual(getComputedStyle(nav.element.querySelector('.theme-submenu')).visibility, 'visible');

        pending.resolve({status: 500, body: null});
        await settle();
        currentDark = choice(nav, 'dark');
        assertEqual(document.activeElement, currentDark, 'the delayed error must retain restored focus');
        assertFalse(nav.element.querySelector('.theme-error').hidden);
        assertEqual(getComputedStyle(nav.element.querySelector('.theme-submenu')).visibility, 'visible',
            'the delayed error must be visible after both renders');
    } finally {
        nav.destroy();
        setUnauthorizedHandler(null);
        restoreFetch();
        restoreRoot(root, snapshot);
    }
}

export async function testThemeSubmenuStaysWithinViewport(fixture) {
    const {nav, restoreFetch} = await createThemeNav(
        fixture,
        () => ({status: 200, body: {theme: 'light'}}),
        'light',
        testUser({accessLevel: 600, displayName: 'Administrator'}),
    );
    const previousScroll = {x: window.scrollX, y: window.scrollY};
    let scrollSpacer = null;
    try {
        for (const item of [...nav.element.querySelectorAll('.nav-list > .nav-item')]) {
            if (!item.classList.contains('account-menu')) {
                item.remove();
            }
        }
        nav.element.querySelector('.nav-list').style.justifyContent = 'flex-end';
        const trigger = nav.element.querySelector('.theme-menu-trigger');
        nav.element.querySelector('.account-menu > .nav-submenu-trigger').focus();
        trigger.focus();
        await settle();
        const submenu = nav.element.querySelector('.theme-submenu');
        const viewportWidth = window.innerWidth;
        const rect = submenu.getBoundingClientRect();
        assertEqual(getComputedStyle(submenu).visibility, 'visible');
        assertTrue(rect.left >= 0 && rect.right <= viewportWidth,
            `theme submenu must fit the viewport: ${JSON.stringify({left: rect.left, right: rect.right, viewportWidth})}`);
        for (const button of submenu.querySelectorAll('.theme-choice')) {
            const buttonRect = button.getBoundingClientRect();
            assertTrue(buttonRect.left >= 0 && buttonRect.right <= viewportWidth,
                `theme choice must fit the viewport: ${JSON.stringify({left: buttonRect.left, right: buttonRect.right, viewportWidth})}`);
        }

        nav.element.querySelector('.nav-list').style.justifyContent = 'flex-start';
        window.dispatchEvent(new Event('resize'));
        await settle();
        const resizedRect = submenu.getBoundingClientRect();
        assertTrue(resizedRect.left >= 0 && resizedRect.right <= viewportWidth,
            `theme submenu must be repositioned after resize: ${JSON.stringify({left: resizedRect.left, right: resizedRect.right, viewportWidth})}`);

        scrollSpacer = document.createElement('div');
        scrollSpacer.style.height = `${window.innerHeight * 3}px`;
        fixture.append(scrollSpacer);
        window.scrollTo(0, 200);
        // Virtual-time Chromium can update scrollY without delivering the
        // native event before dump-dom; exercise the same handler explicitly.
        document.dispatchEvent(new Event('scroll'));
        await settle();
        assertTrue(window.scrollY > 0, 'the scroll regression requires a scrollable page');
        const scrolledRect = submenu.getBoundingClientRect();
        assertTrue(scrolledRect.left >= 0 && scrolledRect.right <= viewportWidth
            && scrolledRect.top >= 0 && scrolledRect.bottom <= window.innerHeight,
            `theme submenu must be repositioned after scroll: ${JSON.stringify({left: scrolledRect.left, right: scrolledRect.right, top: scrolledRect.top, bottom: scrolledRect.bottom})}`);
    } finally {
        nav.destroy();
        setUnauthorizedHandler(null);
        restoreFetch();
        window.scrollTo(previousScroll.x, previousScroll.y);
        scrollSpacer?.remove();
    }
}

export async function testThemeCssFallbackFitsNarrowShortViewport(fixture) {
    const frame = document.createElement('iframe');
    frame.style.width = '375px';
    frame.style.height = '180px';
    frame.style.border = '0';
    const longError = 'Could not save the theme. Please try again. '.repeat(12);
    frame.srcdoc = `<!DOCTYPE html>
        <html><head><link rel="stylesheet" href="../../public/css/main.css"></head>
        <body>
        <ul class="nav-list" style="justify-content:flex-end">
        <li class="nav-item has-submenu account-menu">
        <button class="nav-link nav-submenu-trigger" type="button">Administrator</button>
        <ul class="submenu account-submenu">
        <li class="nav-item has-submenu account-theme-menu">
        <button class="nav-link nav-submenu-trigger theme-menu-trigger" type="button">Theme</button>
        <ul class="submenu theme-submenu">
        <li class="submenu-item"><button class="nav-link theme-choice theme-option--light" type="button">Light</button></li>
        <li class="submenu-item"><button class="nav-link theme-choice theme-option--dark" type="button">Dark</button></li>
        <li class="submenu-item theme-error" role="alert">${longError}</li>
        </ul>
        </li>
        </ul>
        </li>
        </ul>
        </body></html>`;
    const loaded = new Promise((resolve) => frame.addEventListener('load', resolve, {once: true}));
    fixture.append(frame);
    try {
        await loaded;
        const doc = frame.contentDocument;
        const view = frame.contentWindow;
        assertTrue(doc !== null && view !== null);
        doc.querySelector('.account-menu > .nav-submenu-trigger').focus();
        doc.querySelector('.theme-menu-trigger').focus();
        await settle();
        const submenu = doc.querySelector('.theme-submenu');
        const rect = submenu.getBoundingClientRect();
        assertEqual(view.innerWidth, 375);
        assertEqual(view.innerHeight, 180);
        assertTrue(rect.left >= 0 && rect.right <= view.innerWidth,
            `fallback must fit narrow width: ${JSON.stringify({left: rect.left, right: rect.right})}`);
        assertTrue(rect.top >= 0 && rect.bottom <= view.innerHeight,
            `fallback must fit short height: ${JSON.stringify({top: rect.top, bottom: rect.bottom})}`);
        assertEqual(view.getComputedStyle(submenu).overflowY, 'auto',
            'fallback must scroll long inline errors');
        assertTrue(submenu.scrollHeight > submenu.clientHeight,
            'the long error must exercise the fallback scroll area');
        submenu.scrollTop = submenu.scrollHeight;
        assertTrue(submenu.scrollTop > 0, 'the fallback error must be scrollable');
        for (const button of submenu.querySelectorAll('.theme-choice')) {
            const buttonRect = button.getBoundingClientRect();
            assertTrue(buttonRect.left >= 0 && buttonRect.right <= view.innerWidth,
                `fallback choice must fit narrow width: ${JSON.stringify({left: buttonRect.left, right: buttonRect.right})}`);
        }

        frame.style.width = '320px';
        frame.style.height = '140px';
        view.dispatchEvent(new Event('resize'));
        await settle();
        const resizedRect = submenu.getBoundingClientRect();
        assertEqual(view.innerWidth, 320);
        assertEqual(view.innerHeight, 140);
        assertTrue(resizedRect.left >= 0 && resizedRect.right <= view.innerWidth
            && resizedRect.top >= 0 && resizedRect.bottom <= view.innerHeight,
            `fallback must adapt after resize: ${JSON.stringify({left: resizedRect.left, right: resizedRect.right, top: resizedRect.top, bottom: resizedRect.bottom})}`);
    } finally {
        frame.remove();
    }
}

export async function testThemeSelectorKeyboardAndLateResponseCannotLeakAcrossUsers(fixture) {
    const pending = deferred();
    const {fetchMock, nav, session, restoreFetch} = await createThemeNav(fixture, () => pending.promise);
    const root = document.documentElement;
    const snapshot = rootSnapshot(root);
    try {
        applyTheme('light', root);
        const dark = choice(nav, 'dark');
        focusChoice(nav, 'dark');
        dark.dispatchEvent(new KeyboardEvent('keydown', {key: ' ', bubbles: true, cancelable: true}));
        assertEqual(fetchMock.calls.length, 2, 'Space must activate the focused theme button');

        session.setUser(testUser({id: 2, displayName: 'Second User'}));
        assertEqual(session.getTheme(), 'light');
        pending.resolve({status: 200, body: {theme: 'dark'}});
        await settle();
        assertEqual(session.getUser().id, 2);
        assertEqual(session.getTheme(), 'light', 'a late response must not alter the new user');
        assertEqual(root.dataset.theme, 'light');
        assertEqual(choice(nav, 'dark').getAttribute('aria-pressed'), 'false');
        assertFalse(choice(nav, 'light').disabled || choice(nav, 'dark').disabled);
    } finally {
        nav.destroy();
        setUnauthorizedHandler(null);
        restoreFetch();
        restoreRoot(root, snapshot);
    }
}
