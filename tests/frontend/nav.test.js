import {assertEqual, assertTrue, settle} from './assert.js';
import {mockFetch, sessionResponse, testUser, useFetch} from './mocks.js';
import {createSession} from '../../public/js/session.js';
import {createHeaderNav} from '../../public/js/nav.js';

/**
 * Creates a session loaded once through a mocked fetch. `handler` receives
 * (url) and returns a response descriptor; it sees every subsequent request
 * (e.g. POST /logout, re-fetches of /api/session) as well.
 */
async function createLoadedSession(handler) {
    const fetchMock = mockFetch(handler);
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    return {
        session,
        fetchMock,
        restore() {
            session.dispose();
            restoreFetch();
        },
    };
}

export async function testAnonymousNavRendersLoginAndRegister() {
    const { session, restore } = await createLoadedSession(() => sessionResponse(null));
    try {
        const nav = createHeaderNav({ session, navigate: () => {} });
        const links = [...nav.element.querySelectorAll('a.nav-link')].map((link) => link.getAttribute('href'));
        assertEqual(JSON.stringify(links), JSON.stringify(['/', '/login', '/register']));
        assertEqual(nav.element.querySelector('.nav-logout'), null, 'anonymous nav must not have a logout button');
        assertTrue(!nav.element.textContent.includes('Profile'), 'anonymous nav must not link to the profile');
    } finally {
        restore();
    }
}

export async function testLoggedInNavRendersUserAndLogout() {
    const { session, restore } = await createLoadedSession(() => sessionResponse(testUser({ displayName: 'Amy' })));
    try {
        const nav = createHeaderNav({ session, navigate: () => {} });
        const links = [...nav.element.querySelectorAll('a.nav-link')].map((link) => link.getAttribute('href'));
        assertEqual(JSON.stringify(links), JSON.stringify(['/', '/upload-image', '/tagme', '/projects', '/expense-calculator', '/user?id=1', '/settings']));
        const topLevelLabels = [...nav.element.querySelectorAll('.nav-list > .nav-item')]
            .map((item) => item.querySelector(':scope > a, :scope > button')?.textContent);
        assertEqual(
            JSON.stringify(topLevelLabels),
            JSON.stringify(['Home', 'Upload Image', 'Tagme', 'Tools', 'Amy']),
            'logged-in top-level items should place Tools after Tagme and omit Projects',
        );
        assertEqual(nav.element.querySelector('.nav-list > .nav-item > a[href="/projects"]'), null, 'Projects must not be top-level');
        assertEqual(nav.element.querySelector('.account-menu > .nav-submenu-trigger')?.textContent, 'Amy', 'display name should title the account dropdown');
        assertEqual(nav.element.querySelector('.has-submenu .submenu a[href="/user?id=1"]')?.textContent, 'Profile');
        assertEqual(nav.element.querySelector('.has-submenu .submenu a[href="/settings"]')?.textContent, 'Settings');
        assertEqual(nav.element.querySelector('.nav-list > .nav-item > a[href="/user?id=1"]'), null, 'profile link should be in the account dropdown');
        assertTrue(nav.element.textContent.includes('Access level: Novice'), 'access level should use its name, not the numeric value');
        assertTrue(!nav.element.textContent.includes('100'), 'access level number should not be shown');
        assertTrue(nav.element.querySelector('.nav-logout') !== null, 'logout button should exist');
        assertTrue(nav.element.querySelector('.has-submenu .submenu') !== null, 'account dropdown should exist');
        assertTrue(nav.element.querySelector('.has-submenu .submenu .nav-logout') !== null, 'logout should live in the dropdown');
    } finally {
        restore();
    }
}

export async function testAccountMenuContainsAccessibleThemeChoices() {
    const { session, restore } = await createLoadedSession(() => sessionResponse(testUser()));
    try {
        const nav = createHeaderNav({ session, navigate: () => {} });
        const accountMenu = nav.element.querySelector('.account-menu');
        const themeMenu = accountMenu?.querySelector('.account-theme-menu');
        assertTrue(themeMenu !== null && themeMenu !== undefined, 'Theme must be nested in the account menu');
        assertEqual(themeMenu.querySelector('.theme-menu-trigger')?.textContent, 'Theme');
        const choices = [...themeMenu.querySelectorAll('.theme-choice')];
        assertEqual(choices.length, 2);
        assertTrue(choices.every((button) => button.tagName === 'BUTTON' && button.type === 'button'));
        assertEqual(choices[0].textContent, 'Light');
        assertEqual(choices[1].textContent, 'Dark');
        assertEqual(choices[0].getAttribute('aria-pressed'), 'true');
        assertEqual(choices[1].getAttribute('aria-pressed'), 'false');
        assertEqual(themeMenu.querySelectorAll('a.theme-choice').length, 0, 'choices must not be navigation links');

        session.setTheme('dark');
        nav.setActive('/');
        assertEqual(nav.element.querySelector('.theme-option--dark')?.getAttribute('aria-pressed'), 'true');
        assertEqual(nav.element.querySelector('.theme-option--light')?.getAttribute('aria-pressed'), 'false');
    } finally {
        restore();
    }
}

export async function testLogoutPostsRefreshesAndNavigatesHome() {
    let sessionCalls = 0;
    const { session, fetchMock, restore } = await createLoadedSession((url) => {
        if (url === '/logout') {
            return { status: 204, body: null };
        }
        sessionCalls++;
        return sessionResponse(sessionCalls === 1 ? testUser() : null);
    });
    try {
        const navigateCalls = [];
        const nav = createHeaderNav({ session, navigate: (path) => navigateCalls.push(path) });
        nav.element.querySelector('.nav-logout').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        await settle();

        assertEqual(fetchMock.calls.length, 3, 'logout + refresh should fetch twice more');
        assertEqual(fetchMock.calls[1].url, '/logout');
        assertEqual(fetchMock.calls[1].options.method, 'POST');
        assertEqual(fetchMock.calls[2].url, '/api/session');
        assertEqual(JSON.stringify(navigateCalls), JSON.stringify(['/']), 'should navigate home after logout');
        assertTrue(nav.element.textContent.includes('Login'), 'nav should re-render anonymous after logout');
    } finally {
        restore();
    }
}

export async function testLogoutClearsTheLocalUserWhenRefreshFails() {
    let sessionCalls = 0;
    const { session, restore } = await createLoadedSession((url) => {
        if (url === '/logout') {
            return { status: 403, body: null };
        }
        sessionCalls++;
        return sessionCalls === 1 ? sessionResponse(testUser()) : { status: 403, body: null };
    });
    try {
        const navigateCalls = [];
        const nav = createHeaderNav({ session, navigate: (path) => navigateCalls.push(path) });
        nav.element.querySelector('.nav-logout').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        await settle();

        assertEqual(session.getUser(), null, 'a failed refresh must not leave a stale user cached');
        assertEqual(JSON.stringify(navigateCalls), JSON.stringify(['/']), 'should still navigate home');
        assertTrue(nav.element.textContent.includes('Login'), 'nav should become anonymous');
    } finally {
        restore();
    }
}

export async function testSessionChangeReRendersNav() {
    const { session, restore } = await createLoadedSession(() => sessionResponse(null));
    try {
        const nav = createHeaderNav({ session, navigate: () => {} });
        assertTrue(nav.element.textContent.includes('Register'), 'should start anonymous');
        session.setUser(testUser({ displayName: 'Bob' }));
        assertTrue(nav.element.textContent.includes('Bob'), 'nav should re-render on session change');
        assertTrue(!nav.element.textContent.includes('Register'), 'anonymous links should disappear');
    } finally {
        restore();
    }
}

export async function testSetActiveMarksActiveLink() {
    const { session, restore } = await createLoadedSession(() => sessionResponse(null));
    try {
        const nav = createHeaderNav({ session, navigate: () => {} });
        nav.setActive('/login');
        assertEqual(nav.element.querySelector('a.nav-link.active')?.getAttribute('href'), '/login');
        assertEqual(nav.element.querySelectorAll('a.nav-link.active').length, 1);

        nav.setActive('/');
        assertEqual(nav.element.querySelector('a.nav-link.active')?.getAttribute('href'), '/');
    } finally {
        restore();
    }
}

export async function testProfileAndSettingsLinksAreActiveInsideAccountDropdown() {
    const {session, restore} = await createLoadedSession(() => sessionResponse(testUser()));
    try {
        const nav = createHeaderNav({
            session, navigate: () => {
            }
        });
        for (const [activePath, expectedHref] of [['/user', '/user?id=1'], ['/settings', '/settings']]) {
            nav.setActive(activePath);
            assertEqual(
                nav.element.querySelector('.has-submenu .submenu a.nav-link.active')?.getAttribute('href'),
                expectedHref,
            );
        }
    } finally {
        restore();
    }
}

export async function testModQueueLinkVisibleForModerators() {
    for (const accessLevel of [500, 600]) {
        const { session, restore } = await createLoadedSession(() => sessionResponse(testUser({ accessLevel })));
        try {
            const nav = createHeaderNav({ session, navigate: () => {} });
            const reviewLink = nav.element.querySelector('a.nav-link[href="/review"]');
            assertTrue(reviewLink !== null, `access level ${accessLevel} should see the Mod Queue link`);
            assertEqual(reviewLink.textContent, 'Mod Queue');

            const links = [...nav.element.querySelectorAll('a.nav-link')].map((link) => link.getAttribute('href'));
            assertEqual(
                JSON.stringify(links),
                JSON.stringify([
                    '/', '/upload-image', '/tagme', '/review', '/tag-queue', '/delete-queue', '/tags',
                    '/projects', '/expense-calculator', '/users', '/internal/settings', '/audit-log',
                    '/user?id=1', '/settings',
                ]),
                'moderation and internal links should precede both account links',
            );
        } finally {
            restore();
        }
    }
}

export async function testDeleteQueueLinkVisibleForModerators() {
    for (const accessLevel of [500, 600]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel})));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            const link = nav.element.querySelector('a.nav-link[href="/delete-queue"]');
            assertTrue(link !== null, `access level ${accessLevel} should see the Delete Queue link`);
            assertEqual(link.textContent, 'Delete Queue');
        } finally {
            restore();
        }
    }
}

export async function testDeleteQueueLinkHiddenBelowModerators() {
    for (const accessLevel of [null, 100, 400]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(
            accessLevel === null ? null : testUser({accessLevel}),
        ));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            assertEqual(
                nav.element.querySelector('a.nav-link[href="/delete-queue"]'),
                null,
                `access level ${accessLevel ?? 'anonymous'} must not see the Delete Queue link`,
            );
        } finally {
            restore();
        }
    }
}

export async function testTagsLinkVisibleForModerators() {
    for (const accessLevel of [500, 600]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel})));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            const tagsLink = nav.element.querySelector('a.nav-link[href="/tags"]');
            assertTrue(tagsLink !== null, `access level ${accessLevel} should see the Tags link`);
            assertEqual(tagsLink.textContent, 'Tags');
        } finally {
            restore();
        }
    }
}

export async function testTagsLinkHiddenBelowModerators() {
    for (const accessLevel of [100, 400]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel})));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            assertEqual(nav.element.querySelector('a.nav-link[href="/tags"]'), null);
        } finally {
            restore();
        }
    }
}

export async function testTagQueueLinkVisibleForModerators() {
    for (const accessLevel of [500, 600]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel})));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            const tagQueueLink = nav.element.querySelector('a.nav-link[href="/tag-queue"]');
            assertTrue(tagQueueLink !== null, `access level ${accessLevel} should see the Tag Queue link`);
            assertEqual(tagQueueLink.textContent, 'Tag Queue');
            assertEqual(
                tagQueueLink.parentElement?.previousElementSibling?.querySelector('a')?.getAttribute('href'),
                '/review',
                'Tag Queue should sit next to Mod Queue',
            );
        } finally {
            restore();
        }
    }
}

export async function testInternalDropdownIsVisibleOnlyForModerators() {
    for (const accessLevel of [null, 100, 400]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(
            accessLevel === null ? null : testUser({accessLevel}),
        ));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            assertEqual(nav.element.querySelector('.internal-nav-item'), null);
            assertEqual(nav.element.querySelector('a.nav-link[href="/users"]'), null);
            assertEqual(nav.element.querySelector('a.nav-link[href="/internal/settings"]'), null);
            assertEqual(nav.element.querySelector('a.nav-link[href="/audit-log"]'), null);
        } finally {
            restore();
        }
    }

    for (const accessLevel of [500, 600]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel})));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            const internalItem = nav.element.querySelector('.internal-nav-item');
            assertTrue(internalItem !== null, `access level ${accessLevel} should see the Internal menu`);
            assertEqual(internalItem.querySelector('.internal-nav-trigger')?.textContent, 'Internal');
            assertTrue(internalItem.querySelector('ul.submenu') !== null, 'Internal should use the dropdown submenu');
            assertEqual(internalItem.querySelector('a[href="/users"]')?.textContent, 'User Management');
            assertEqual(internalItem.querySelector('a[href="/internal/settings"]')?.textContent, 'Global Settings');
            assertEqual(internalItem.querySelector('a[href="/audit-log"]')?.textContent, 'Audit Log');
        } finally {
            restore();
        }
    }
}

export async function testTagQueueLinkHiddenBelowModerators() {
    for (const accessLevel of [100, 400]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel})));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            assertEqual(nav.element.querySelector('a.nav-link[href="/tag-queue"]'), null);
        } finally {
            restore();
        }
    }
}

export async function testInternalDropdownHighlightsTheActiveSubmenuRoute() {
    const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel: 500})));
    try {
        const nav = createHeaderNav({session, navigate: () => {}});
        for (const path of ['/users', '/internal/settings', '/audit-log']) {
            nav.setActive(path);
            const internalItem = nav.element.querySelector('.internal-nav-item');
            assertTrue(internalItem.querySelector('.internal-nav-trigger').classList.contains('active'));
            assertEqual(internalItem.querySelector('.submenu a.nav-link.active')?.getAttribute('href'), path);
        }
    } finally {
        restore();
    }
}

export async function testModQueueLinkHiddenBelowModerators() {
    const { session, restore } = await createLoadedSession(() => sessionResponse(testUser({ accessLevel: 100 })));
    try {
        const nav = createHeaderNav({ session, navigate: () => {} });
        assertEqual(nav.element.querySelector('a.nav-link[href="/review"]'), null, 'novices must not see the Mod Queue link');
    } finally {
        restore();
    }
}

export async function testTagmeLinkIsVisibleForEveryLoggedInAccessLevel() {
    for (const accessLevel of [100, 200, 300, 400, 500, 600]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel})));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            const tagmeLink = nav.element.querySelector('a.nav-link[href="/tagme"]');
            assertTrue(tagmeLink !== null, `access level ${accessLevel} should see Tagme`);
            assertEqual(tagmeLink.textContent, 'Tagme');
        } finally {
            restore();
        }
    }
}

export async function testToolsDropdownIsVisibleForNoviceAndHigher() {
    for (const accessLevel of [100, 200, 300, 400, 500, 600]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel})));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            const toolsItem = nav.element.querySelector('.tools-nav-item');
            assertTrue(toolsItem !== null, `access level ${accessLevel} should see the Tools menu`);
            const trigger = toolsItem.querySelector('.tools-nav-trigger');
            assertTrue(trigger !== null, 'Tools should have a dropdown trigger');
            assertEqual(trigger.tagName, 'BUTTON');
            assertEqual(trigger.getAttribute('type'), 'button');
            assertEqual(trigger.getAttribute('aria-haspopup'), 'true');
            assertEqual(trigger.textContent, 'Tools');
            assertTrue(trigger.classList.contains('nav-submenu-trigger'), 'Tools should reuse the nav submenu trigger style');
            const submenu = toolsItem.querySelector('ul.submenu');
            assertTrue(submenu !== null, 'Tools should use the shared submenu list');
            const submenuLinks = [...submenu.querySelectorAll('a.nav-link')];
            assertEqual(
                JSON.stringify(submenuLinks.map((link) => [link.getAttribute('href'), link.textContent])),
                JSON.stringify([['/projects', 'Projects'], ['/expense-calculator', 'Expense Calculator']]),
                'Projects should be the first Tools item, before Expense Calculator',
            );
            assertEqual(nav.element.querySelector('.nav-list > .nav-item > a[href="/projects"]'), null,
                'Projects must not be a top-level nav item');
        } finally {
            restore();
        }
    }
}

export async function testToolsDropdownIsHiddenForAnonymousAndBelowNovice() {
    for (const accessLevel of [null, 0, 99]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(
            accessLevel === null ? null : testUser({accessLevel}),
        ));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            assertEqual(
                nav.element.querySelector('.tools-nav-item'),
                null,
                `access level ${accessLevel ?? 'anonymous'} must not see the Tools menu`,
            );
            assertEqual(nav.element.querySelector('a.nav-link[href="/projects"]'), null,
                `access level ${accessLevel ?? 'anonymous'} must not see Projects`);
            assertEqual(nav.element.querySelector('a.nav-link[href="/expense-calculator"]'), null);
        } finally {
            restore();
        }
    }
}

export async function testToolsDropdownHighlightsTheActiveToolRoutes() {
    const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel: 100})));
    try {
        const nav = createHeaderNav({session, navigate: () => {}});
        for (const [activePath, activeHref] of [['/projects', '/projects'], ['/expense-calculator', '/expense-calculator']]) {
            nav.setActive(activePath);
            const toolsItem = nav.element.querySelector('.tools-nav-item');
            assertTrue(toolsItem.querySelector('.tools-nav-trigger').classList.contains('active'),
                `the Tools trigger should be active on ${activePath}`);
            assertTrue(toolsItem.querySelector(`a[href="${activeHref}"]`).classList.contains('active'),
                `the ${activeHref} link should be active on its route`);
            assertEqual(toolsItem.querySelectorAll('.submenu a.nav-link.active').length, 1,
                `only the active tool link should be highlighted on ${activePath}`);
            for (const other of ['/projects', '/expense-calculator'].filter((href) => href !== activeHref)) {
                assertTrue(!toolsItem.querySelector(`a[href="${other}"]`).classList.contains('active'),
                    `${other} must not be active on ${activePath}`);
            }
        }
    } finally {
        restore();
    }
}

export async function testToolsTopLevelItemSitsBetweenTagsAndInternal() {
    for (const accessLevel of [500, 600]) {
        const {session, restore} = await createLoadedSession(() => sessionResponse(testUser({accessLevel})));
        try {
            const nav = createHeaderNav({session, navigate: () => {}});
            const topLevelLabels = [...nav.element.querySelectorAll('.nav-list > .nav-item')]
                .map((item) => item.querySelector(':scope > a, :scope > button')?.textContent);
            assertEqual(
                JSON.stringify(topLevelLabels),
                JSON.stringify([
                    'Home', 'Upload Image', 'Tagme', 'Mod Queue', 'Tag Queue',
                    'Delete Queue', 'Tags', 'Tools', 'Internal', 'Test User',
                ]),
                `access level ${accessLevel} should omit top-level Projects and show Tools between Tags and Internal`,
            );
        } finally {
            restore();
        }
    }
}
