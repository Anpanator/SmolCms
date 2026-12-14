import {assertEqual, assertTrue, settle} from './assert.js';
import {mockFetch, sessionResponse, testUser, useFetch} from './mocks.js';
import {createSession} from '../../public/js/session.js';
import {createProjectSearchView} from '../../public/js/views/projectSearch.js';

const flush = () => settle(4);

async function submit(form) {
    form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
    await flush();
}

const PROJECTS = {
    owned: [{id: 7, name: 'Alpha', slug: 'alpha', taskShort: 'ALP'}],
    assigned: [{id: 9, name: 'Beta', slug: 'beta', taskShort: 'BET'}],
};
const TASKS = [
    {
        id: 42,
        title: 'Fix board',
        description: 'Drag and drop tasks',
        priority: 8,
        created: '2026-12-01 10:00:00',
        projects: [{projectId: 7, projectIdValue: 'ALP-2', state: {name: 'WIP'}}],
    },
    {
        id: 43,
        title: 'Write docs',
        description: 'Document the API',
        priority: 3,
        created: '2026-11-30 09:00:00',
        projectIds: ['ALP-3', 'BET-1'],
        states: ['TODO', 'Done'],
    },
];

async function createView(handler = () => undefined, query = '') {
    const fetchMock = mockFetch(async (url, options) => {
        if (url === '/api/session') {
            return sessionResponse(testUser({id: 1}));
        }
        const custom = await handler(url, options);
        return custom === undefined ? defaultResponse(url, options) : custom;
    });
    const restore = useFetch(fetchMock);
    const navigateCalls = [];
    const session = createSession({onUnauthorized: () => navigateCalls.push('/login')});
    await session.load();
    const view = createProjectSearchView({
        session,
        query: new URLSearchParams(query),
    });
    await flush();
    return {view, fetchMock, navigateCalls, session, restore};
}

function defaultResponse(url, options = {}) {
    const parsed = new URL(url, 'http://localhost');
    if (parsed.pathname === '/api/projects' && (options.method ?? 'GET') === 'GET') {
        return {status: 200, body: PROJECTS};
    }
    if (parsed.pathname === '/api/projects/tasks/search') {
        const page = Number(parsed.searchParams.get('page') ?? 1);
        const tasks = page === 2 ? [TASKS[1]] : TASKS;
        return {status: 200, body: {tasks, page, perPage: 25, total: 51}};
    }
    const detailMatch = parsed.pathname.match(/^\/api\/projects\/tasks\/(\d+)$/);
    if (detailMatch && (options.method ?? 'GET') === 'GET') {
        const task = TASKS.find((entry) => String(entry.id) === detailMatch[1]);
        if (task !== undefined) {
            return {
                status: 200,
                body: {
                    task: {
                        ...task,
                        fieldValues: {},
                        availableFields: [],
                        dependencies: [],
                    },
                },
            };
        }
    }
    return {status: 200, body: null};
}

function searchCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/search'
    ));
}

function searchParams(call) {
    return new URL(call.url, 'http://localhost').searchParams;
}

export async function testSearchPageRendersSidebarFiltersAndEmptyState() {
    const {view, fetchMock, restore} = await createView();
    try {
        assertEqual(view.querySelector('.project-search-title').textContent, 'Search tasks');
        assertTrue(view.querySelector('.projects-sidebar') !== null);
        assertEqual(
            [...view.querySelectorAll('select[name="projectId"] option')]
                .map((option) => option.textContent).join('|'),
            'Any project|Alpha|Beta',
        );
        assertEqual(view.querySelector('.project-search-status').textContent, 'Set filters and choose Search.');
        assertEqual(
            view.querySelector('input[name="priorityMin"]').title,
            '1 is the highest priority, 10 the lowest.',
        );
        assertEqual(
            view.querySelector('input[name="priorityMax"]').title,
            '1 is the highest priority, 10 the lowest.',
        );
        assertEqual(searchCalls(fetchMock).length, 0, 'no search should run before the form is submitted');
        assertTrue(view.querySelector('.pagination').hidden, 'pagination is hidden before the first search');
        assertTrue(view.querySelector('.projects-search-panel-slot').hidden);
    } finally {
        restore();
    }
}

export async function testSearchBuildsQueryRendersRowsAndPaginates() {
    const {view, fetchMock, restore} = await createView();
    try {
        const form = view.querySelector('.project-search-filters');
        form.querySelector('select[name="projectId"]').value = '7';
        form.querySelector('input[name="projectIdValue"]').value = ' ALP-2 ';
        form.querySelector('input[name="title"]').value = ' fix ';
        form.querySelector('input[name="state"]').value = ' WIP ';
        form.querySelector('input[name="priorityMin"]').value = '3';
        form.querySelector('input[name="priorityMax"]').value = '9';
        form.querySelector('input[name="createdFrom"]').value = '2026-01-01';
        form.querySelector('input[name="createdTo"]').value = '2026-12-31';
        await submit(form);

        assertEqual(searchCalls(fetchMock).length, 1);
        const firstParams = searchParams(searchCalls(fetchMock)[0]);
        assertEqual(firstParams.get('projectId'), '7');
        assertEqual(firstParams.get('projectIdValue'), 'ALP-2');
        assertEqual(firstParams.get('q'), 'fix');
        assertEqual(firstParams.get('state'), 'WIP');
        assertEqual(firstParams.get('priorityMin'), '3');
        assertEqual(firstParams.get('priorityMax'), '9');
        assertEqual(firstParams.get('createdFrom'), '2026-01-01');
        assertEqual(firstParams.get('createdTo'), '2026-12-31');
        assertEqual(firstParams.get('page'), '1');
        assertEqual(firstParams.get('perPage'), '25');

        const rows = view.querySelectorAll('.project-search-row');
        assertEqual(rows.length, 2);
        const firstRow = view.querySelector('.project-search-row[data-task-id="42"]');
        assertEqual(firstRow.querySelector('.project-search-title-cell').textContent, 'Fix board');
        assertEqual(firstRow.querySelector('.project-search-description-cell').textContent, 'Drag and drop tasks');
        assertEqual(firstRow.querySelector('.project-search-priority-cell').textContent, '8');
        assertEqual(firstRow.querySelector('.project-search-created-cell').textContent, '2026-12-01 10:00:00');
        assertEqual(firstRow.querySelector('.project-search-project-ids-cell').textContent, 'ALP-2');
        assertEqual(firstRow.querySelector('.project-search-states-cell').textContent, 'WIP');
        const secondRow = view.querySelector('.project-search-row[data-task-id="43"]');
        assertEqual(secondRow.querySelector('.project-search-project-ids-cell').textContent, 'ALP-3, BET-1');
        assertEqual(secondRow.querySelector('.project-search-states-cell').textContent, 'TODO, Done');

        assertEqual(view.querySelector('.pagination-label').textContent, 'Page 1 of 3');
        assertTrue(!view.querySelector('.pagination-button--next').disabled);
        view.querySelector('.pagination-button--next').click();
        await flush();

        const pageTwoParams = searchParams(searchCalls(fetchMock).at(-1));
        assertEqual(pageTwoParams.get('page'), '2');
        assertEqual(pageTwoParams.get('projectId'), '7');
        assertEqual(pageTwoParams.get('q'), 'fix');
        assertEqual(view.querySelector('.pagination-label').textContent, 'Page 2 of 3');
        assertEqual(view.querySelectorAll('.project-search-row').length, 1);
        assertEqual(
            view.querySelector('.project-search-row .project-search-title-cell').textContent,
            'Write docs',
        );
    } finally {
        restore();
    }
}

export async function testSearchRowOpensTaskPanelAndClosingKeepsResults() {
    const {view, fetchMock, restore} = await createView();
    try {
        const form = view.querySelector('.project-search-filters');
        form.querySelector('select[name="projectId"]').value = '7';
        await submit(form);
        const row = view.querySelector('.project-search-row[data-task-id="42"]');
        assertTrue(row !== null);
        row.click();
        await flush();

        const slot = view.querySelector('.projects-search-panel-slot');
        assertEqual(slot.hidden, false);
        assertTrue(view.querySelector('.projects-search-workspace').classList.contains(
            'projects-search-workspace--with-panel',
        ));
        const panel = slot.querySelector('.project-task-panel');
        assertTrue(panel !== null, 'the task panel should be inserted on the right');
        const panelTitle = panel.querySelector('input[name="title"]');
        assertTrue(panelTitle !== null && panelTitle.value === 'Fix board', 'the panel should load the clicked task');
        assertTrue(
            fetchMock.calls.some((call) => new URL(call.url, 'http://localhost').pathname
                === '/api/projects/tasks/42'),
            'the panel should fetch the clicked task ID',
        );
        assertTrue(
            view.querySelector('.project-search-row[data-task-id="42"]') !== null,
            'search results stay visible while the panel is open',
        );

        const close = panel.querySelector('.project-task-close, [aria-label="Close task"]');
        assertTrue(close !== null, 'the task panel should expose a close control');
        close.click();
        await flush();
        assertEqual(slot.hidden, true);
        assertEqual(slot.childElementCount, 0);
        assertTrue(!view.querySelector('.projects-search-workspace').classList.contains(
            'projects-search-workspace--with-panel',
        ));
        assertTrue(view.querySelector('.project-search-row[data-task-id="42"]') !== null);
    } finally {
        restore();
    }
}

export async function testSearchInitialFiltersFromUrlAutoSearch() {
    const {view, fetchMock, restore} = await createView(
        () => undefined,
        'project=9&q=deploy&page=2',
    );
    try {
        assertEqual(searchCalls(fetchMock).length, 1);
        const params = searchParams(searchCalls(fetchMock)[0]);
        assertEqual(params.get('projectId'), '9');
        assertEqual(params.get('q'), 'deploy');
        assertEqual(params.get('page'), '2');
        assertEqual(view.querySelector('input[name="title"]').value, 'deploy');
    } finally {
        restore();
    }
}

export async function testSearchEmptyAndErrorStates() {
    const empty = await createView((url, options) => {
        if (new URL(url, 'http://localhost').pathname === '/api/projects/tasks/search') {
            return {status: 200, body: {tasks: [], page: 1, perPage: 25, total: 0}};
        }
        return undefined;
    });
    try {
        await submit(empty.view.querySelector('.project-search-filters'));
        assertEqual(empty.view.querySelector('.project-search-status').textContent, 'No tasks match these filters.');
        assertEqual(empty.view.querySelector('.pagination-label').textContent, 'Page 1 of 1');
    } finally {
        empty.restore();
    }

    const failure = await createView((url) => {
        if (new URL(url, 'http://localhost').pathname === '/api/projects/tasks/search') {
            return {status: 500, body: null};
        }
        return undefined;
    });
    try {
        await submit(failure.view.querySelector('.project-search-filters'));
        assertEqual(failure.view.querySelector('.project-search-status').textContent, 'Could not search tasks.');
        const message = failure.view.querySelector('.projects-search-results-panel .form-message');
        assertTrue(!message.hidden);
        assertTrue(failure.view.querySelector('.pagination').hidden);
    } finally {
        failure.restore();
    }
}

export async function testOutOfRangeSearchPageRefetchesTheLastValidPage() {
    const requestedPages = [];
    const {view, restore} = await createView((url) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname !== '/api/projects/tasks/search') {
            return undefined;
        }
        const page = Number(parsed.searchParams.get('page') ?? 1);
        requestedPages.push(page);
        if (page === 99) {
            return {status: 200, body: {tasks: [], page: 99, perPage: 25, total: 3}};
        }
        return {status: 200, body: {tasks: TASKS, page, perPage: 25, total: 3}};
    }, 'q=fix&page=99');
    try {
        assertEqual(requestedPages.join(','), '99,1', 'an out-of-range page should refetch the valid page');
        assertEqual(view.querySelectorAll('.project-search-row').length, 2);
        assertEqual(view.querySelector('.project-search-status'), null, 'no false empty state should be rendered');
        assertEqual(view.querySelector('.pagination-label').textContent, 'Page 1 of 1');
        assertEqual(view.querySelector('.pagination-button--next').disabled, true);
    } finally {
        restore();
    }
}

export async function testSearchRejectsAnInvertedPriorityRangeAndResets() {
    const {view, fetchMock, restore} = await createView();
    try {
        const form = view.querySelector('.project-search-filters');
        form.querySelector('input[name="priorityMin"]').value = '9';
        form.querySelector('input[name="priorityMax"]').value = '2';
        await submit(form);
        assertEqual(searchCalls(fetchMock).length, 0);
        const message = view.querySelector('.form-message');
        assertTrue(!message.hidden);
        assertTrue(message.textContent.includes('Minimum priority'));

        form.querySelector('input[name="priorityMin"]').value = '';
        form.querySelector('input[name="priorityMax"]').value = '';
        form.querySelector('input[name="title"]').value = 'fix';
        await submit(form);
        assertEqual(searchCalls(fetchMock).length, 1);

        view.querySelector('.project-search-reset').click();
        await flush();
        assertEqual(view.querySelector('input[name="title"]').value, '');
        assertEqual(view.querySelector('.project-search-status').textContent, 'Set filters and choose Search.');
        assertTrue(view.querySelector('.pagination').hidden);
    } finally {
        restore();
    }
}

export async function testSearchCustomFieldFiltersFollowSelectedProject() {
    let detailCalls = 0;
    const {view, fetchMock, restore} = await createView((url) => {
        if (new URL(url, 'http://localhost').pathname === '/api/projects/7') {
            detailCalls++;
            return {
                status: 200,
                body: {
                    project: {id: 7, name: 'Alpha'},
                    fields: [
                        {id: 31, name: 'Summary', fieldType: 'text', options: [], position: 1},
                        {
                            id: 32,
                            name: 'Severity',
                            fieldType: 'select',
                            options: ['High', 'Low'],
                            position: 2,
                        },
                        {id: 33, name: 'Approved', fieldType: 'checkbox', options: [], position: 3},
                        {id: 34, name: 'Estimate', fieldType: 'number', options: [], position: 4},
                    ],
                },
            };
        }
        return undefined;
    });
    try {
        const form = view.querySelector('.project-search-filters');
        const customFields = view.querySelector('.project-search-custom-fields');
        assertTrue(customFields.hidden, 'custom fields are hidden before a project is selected');

        const projectSelect = form.querySelector('select[name="projectId"]');
        projectSelect.value = '7';
        projectSelect.dispatchEvent(new Event('change', {bubbles: true}));
        await flush();

        assertEqual(detailCalls, 1, 'selecting a project should fetch its custom fields');
        assertEqual(customFields.hidden, false);
        assertTrue(form.querySelector('[data-field-id="31"] input') !== null);
        assertEqual(
            [...form.querySelectorAll('[data-field-id="32"] select option')]
                .map((option) => option.textContent)
                .join('|'),
            'Any|High|Low',
        );
        assertEqual(
            [...form.querySelectorAll('[data-field-id="33"] select option')]
                .map((option) => option.textContent)
                .join('|'),
            'Any|Checked|Unchecked',
        );

        form.querySelector('[data-field-id="31"] input').value = 'docs';
        form.querySelector('[data-field-id="32"] select').value = 'High';
        form.querySelector('[data-field-id="33"] select').value = '1';
        form.querySelector('[data-field-id="34"] input').value = '5';
        await submit(form);

        let params = searchParams(searchCalls(fetchMock).at(-1));
        assertEqual(params.get('projectId'), '7');
        assertEqual(params.get('fieldValues[31]'), 'docs');
        assertEqual(params.get('fieldValues[32]'), 'High');
        assertEqual(params.get('fieldValues[33]'), '1');
        assertEqual(params.get('fieldValues[34]'), '5');

        projectSelect.value = '';
        projectSelect.dispatchEvent(new Event('change', {bubbles: true}));
        await flush();

        assertTrue(customFields.hidden, 'Any project should remove the custom field filters');
        assertEqual(form.querySelectorAll('[data-field-id]').length, 0);

        await submit(form);
        params = searchParams(searchCalls(fetchMock).at(-1));
        assertTrue(
            [...params.keys()].every((key) => !key.startsWith('fieldValues')),
            'any-project searches must not send custom field filters',
        );
    } finally {
        restore();
    }
}

export async function testSearchRestoresCustomFieldFiltersFromUrl() {
    const {view, fetchMock, restore} = await createView((url) => {
        if (new URL(url, 'http://localhost').pathname === '/api/projects/7') {
            return {
                status: 200,
                body: {
                    project: {id: 7, name: 'Alpha'},
                    fields: [
                        {id: 31, name: 'Summary', fieldType: 'text', options: [], position: 1},
                    ],
                },
            };
        }
        return undefined;
    }, 'project=7&fieldValues[31]=docs');
    try {
        await flush();
        const params = searchParams(searchCalls(fetchMock).at(-1));
        assertEqual(params.get('projectId'), '7');
        assertEqual(params.get('fieldValues[31]'), 'docs');
        assertEqual(view.querySelector('[data-field-id="31"] input').value, 'docs');
    } finally {
        restore();
    }
}

export async function testSearchRedirectsToLoginWhenUnauthorized() {
    const {navigateCalls, restore} = await createView((url) => {
        if (url === '/api/projects') {
            return {status: 401, body: null};
        }
        return undefined;
    });
    try {
        assertEqual(navigateCalls.join(','), '/login');
    } finally {
        restore();
    }
}
