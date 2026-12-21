import {assertEqual, assertTrue, settle} from './assert.js';
import {assertInertAttributes, assertNoMarkup, mockFetch, sessionResponse, testUser, useFetch} from './mocks.js';
import {createSession} from '../../public/js/session.js';
import {createProjectsView} from '../../public/js/views/projects.js';

const flush = () => settle(4);

async function submit(form) {
    form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
    await flush();
}

const OWNED = [
    {id: 7, name: 'Alpha', slug: 'alpha', taskShort: 'ALP', ownerId: 1},
];
const ASSIGNED = [
    {id: 9, name: 'Beta', slug: 'beta', taskShort: 'BET', ownerId: 2},
];

async function createView(handler = () => undefined) {
    const fetchMock = mockFetch(async (url, options) => {
        if (url === '/api/session') {
            return sessionResponse(testUser());
        }
        const response = await handler(url, options);
        return response === undefined ? defaultResponse(url, options) : response;
    });
    const restoreFetch = useFetch(fetchMock);
    const navigateCalls = [];
    const session = createSession({onUnauthorized: () => navigateCalls.push('/login')});
    await session.load();
    const view = createProjectsView({
        session,
        navigate: (path) => navigateCalls.push(path),
    });
    await flush();
    return {
        view,
        fetchMock,
        navigateCalls,
        session,
        restore() {
            session.dispose();
            restoreFetch();
        },
    };
}

function defaultResponse(url, options = {}) {
    if (url === '/api/projects' && (options.method ?? 'GET') === 'GET') {
        return {status: 200, body: {owned: OWNED, assigned: ASSIGNED}};
    }
    return {status: 200, body: null};
}

function projectCalls(fetchMock, method = 'GET') {
    return fetchMock.calls.filter((call) => (
        call.url === '/api/projects' && (call.options.method ?? 'GET') === method
    ));
}

export async function testLandingRendersSidebarSectionsCardsAndLinks() {
    const {view, fetchMock, restore} = await createView();
    try {
        assertEqual(projectCalls(fetchMock).length, 1, 'the visible project list should be loaded once');
        assertTrue(view.querySelector('.projects-sidebar') !== null, 'every project page shows the shared sidebar');
        assertEqual(
            [...view.querySelectorAll('.projects-sidebar-section--owned .projects-sidebar-link')]
                .map((link) => link.textContent).join(','),
            'Alpha',
        );
        assertEqual(
            [...view.querySelectorAll('.projects-sidebar-section--assigned .projects-sidebar-link')]
                .map((link) => link.textContent).join(','),
            'Beta',
        );

        const groupTitles = [...view.querySelectorAll('.projects-group .projects-section-title')]
            .map((title) => title.textContent);
        assertEqual(groupTitles.join('|'), 'Owned by you|Shared with you');
        assertEqual(view.querySelectorAll('.projects-card').length, 2);

        const ownedCard = view.querySelector('.projects-card[data-project-id="7"]');
        assertEqual(ownedCard.querySelector('.projects-card-name').textContent, 'Alpha');
        assertEqual(ownedCard.querySelector('.projects-card-name').getAttribute('href'), '/projects/board?project=7');
        const cardLinks = [...ownedCard.querySelectorAll('.projects-card-link')];
        assertEqual(cardLinks[0].getAttribute('href'), '/projects/board?project=7');
        assertEqual(cardLinks[1].getAttribute('href'), '/projects/edit?project=7');
        assertTrue(ownedCard.querySelector('.projects-card-meta').textContent.includes('alpha'));
        assertTrue(ownedCard.querySelector('.projects-card-meta').textContent.includes('ALP'));

        assertEqual(view.querySelector('.projects-area-link[href="/projects/search"]')?.textContent, 'Search tasks');
        assertEqual(
            view.querySelector('.projects-area-link[href="/public/openapi/projects.json"]')?.textContent,
            'Project API (OpenAPI)',
        );

        const form = view.querySelector('.projects-create-form');
        assertTrue(form.querySelector('input[name="projectName"]') !== null);
        assertTrue(form.querySelector('input[name="projectSlug"]') !== null);
        assertTrue(form.querySelector('input[name="projectTaskShort"]') !== null);
        assertTrue(form.querySelector('input[name="projectName"]').required);
        assertEqual(form.querySelector('.projects-create-submit').textContent, 'Create project');
    } finally {
        restore();
    }
}

export async function testCreateProjectPostsPayloadAndNavigatesToBoard() {
    const {view, fetchMock, navigateCalls, restore} = await createView((url, options) => {
        if (url === '/api/projects' && options.method === 'POST') {
            return {
                status: 201,
                body: {project: {id: 12, name: 'Gamma', slug: 'gamma', taskShort: 'GAM'}},
            };
        }
        return undefined;
    });
    try {
        const form = view.querySelector('.projects-create-form');
        form.querySelector('input[name="projectName"]').value = '  Gamma  ';
        form.querySelector('input[name="projectSlug"]').value = '  gamma  ';
        form.querySelector('input[name="projectTaskShort"]').value = '  GAM  ';
        await submit(form);

        const calls = projectCalls(fetchMock, 'POST');
        assertEqual(calls.length, 1);
        assertEqual(
            JSON.stringify(JSON.parse(calls[0].options.body)),
            JSON.stringify({name: 'Gamma', slug: 'gamma', taskShort: 'GAM'}),
        );
        assertEqual(navigateCalls.join(','), '/projects/board?project=12');
        assertEqual(form.querySelector('.projects-create-submit').disabled, false);
    } finally {
        restore();
    }
}

export async function testCreateProjectReportsDuplicateSlug() {
    const {view, fetchMock, navigateCalls, restore} = await createView((url, options) => {
        if (url === '/api/projects' && options.method === 'POST') {
            return {status: 409, body: null};
        }
        return undefined;
    });
    try {
        const form = view.querySelector('.projects-create-form');
        form.querySelector('input[name="projectName"]').value = 'Gamma';
        form.querySelector('input[name="projectSlug"]').value = 'alpha';
        form.querySelector('input[name="projectTaskShort"]').value = 'GAM';
        await submit(form);

        const message = form.querySelector('.form-message');
        assertTrue(!message.hidden);
        assertTrue(message.textContent.includes('slug'), 'the conflict message should mention the slug');
        assertTrue(message.textContent.includes('already'), 'the conflict message should explain the duplicate');
        assertEqual(navigateCalls.length, 0);
        assertEqual(form.querySelector('input[name="projectSlug"]').value, 'alpha');
    } finally {
        restore();
    }
}

export async function testCreateProjectRequiresAllFields() {
    const {view, fetchMock, restore} = await createView();
    try {
        const form = view.querySelector('.projects-create-form');
        await submit(form);

        assertEqual(projectCalls(fetchMock, 'POST').length, 0);
        const visibleErrors = [...form.querySelectorAll('.field-error')].filter((error) => !error.hidden);
        assertEqual(visibleErrors.length, 3);
        assertTrue(!form.querySelector('.form-message').hidden);
    } finally {
        restore();
    }
}

export async function testLandingRedirectsToLoginWhenProjectListIsUnauthorized() {
    const {view, navigateCalls, restore} = await createView((url) => {
        if (url === '/api/projects') {
            return {status: 401, body: null};
        }
        return undefined;
    });
    try {
        assertEqual(navigateCalls.join(','), '/login');
        assertTrue(view.querySelector('.projects-status').hidden, 'the loading status should be hidden after failure');
    } finally {
        restore();
    }
}

export async function testHostileProjectValuesRenderAsText() {
    const hostileName = '<script>window.__hostileProjects = 1</script><svg/onload="window.__hostileProjects = 1">';
    const hostileSlug = '<img src=x onerror="window.__hostileProjects = 1">slug';
    const hostileTaskShort = '"><b>short</b>';
    const hostileProject = {
        id: 7,
        name: hostileName,
        slug: hostileSlug,
        taskShort: hostileTaskShort,
    };
    const {view, restore} = await createView((url) => (
        url === '/api/projects'
            ? {status: 200, body: {owned: [hostileProject], assigned: []}}
            : undefined
    ));
    try {
        const card = view.querySelector('.projects-card[data-project-id="7"]');
        assertTrue(card !== null, 'the hostile project card should render');
        assertEqual(card.querySelector('.projects-card-name').textContent, hostileName);
        assertEqual(card.querySelector('.projects-card-name').getAttribute('href'), '/projects/board?project=7');
        const meta = card.querySelector('.projects-card-meta').textContent;
        assertTrue(meta.includes(`Slug ${hostileSlug}`), 'hostile slugs must render as literal text');
        assertTrue(meta.includes(`Task short ${hostileTaskShort}`), 'hostile task shorts must render as literal text');
        const sidebarLink = view.querySelector('.projects-sidebar-link');
        assertEqual(sidebarLink.textContent, hostileName);
        assertEqual(sidebarLink.getAttribute('href'), '/projects/board?project=7');
        assertEqual(
            view.querySelector('.projects-sidebar-edit').getAttribute('aria-label'),
            `Edit project ${hostileName}`,
        );
        assertNoMarkup(view);
        assertInertAttributes(view);
        assertEqual(window.__hostileProjects, undefined, 'hostile project values must not execute');
    } finally {
        restore();
    }
}
