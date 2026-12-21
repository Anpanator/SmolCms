import {assertEqual, assertTrue, settle} from './assert.js';
import {assertInertAttributes, assertNoMarkup, deferred, mockFetch, sessionResponse, testUser, useFetch} from './mocks.js';
import {createSession} from '../../public/js/session.js';
import {createProjectSearchView} from '../../public/js/views/projectSearch.js';
import {
    TASK_STATES,
    taskDetail as canonicalTaskDetail,
    taskProject,
    taskSearchTask,
} from './fixtures/taskFixtures.js';

const flush = () => settle(4);

function contentQuery(form, selector) {
    const panel = form.closest?.('.project-task-panel');
    return (panel ?? form).querySelector(selector);
}

function openTaskActions(panel) {
    const trigger = panel.querySelector('.project-task-actions-trigger');
    assertTrue(trigger !== null, 'the task panel should have a Task actions trigger');
    if (trigger.getAttribute('aria-expanded') !== 'true') {
        trigger.click();
    }
    assertTrue(!panel.querySelector('.project-task-actions-menu').hidden,
        'the delete driver should open Task actions first');
}

async function submit(form) {
    form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
    await flush();
}

const PROJECTS = {
    owned: [{id: 7, name: 'Alpha', slug: 'alpha', taskShort: 'ALP'}],
    assigned: [{id: 9, name: 'Beta', slug: 'beta', taskShort: 'BET'}],
};
const TASKS = [
    taskSearchTask({
        id: 42,
        title: 'Fix board',
        description: 'Drag and drop tasks',
        priority: 8,
        created: '2026-12-01 10:00:00',
        updated: '2026-12-01 10:00:00',
        projects: [taskProject({
            projectId: 7,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-2',
            stateId: 12,
            stateName: 'WIP',
            stateKind: 'wip',
            position: 3,
        })],
    }),
    taskSearchTask({
        id: 43,
        title: 'Write docs',
        description: 'Document the API',
        priority: 3,
        created: '2026-11-30 09:00:00',
        updated: '2026-11-30 09:00:00',
        projects: [
            taskProject({
                projectId: 7,
                projectName: 'Alpha',
                slug: 'alpha',
                projectIdValue: 'ALP-3',
                stateId: 11,
                stateName: 'TODO',
                stateKind: 'todo',
                position: 2,
            }),
            taskProject({
                projectId: 9,
                projectName: 'Beta',
                slug: 'beta',
                projectIdValue: 'BET-1',
                stateId: 15,
                stateName: 'Done',
                stateKind: 'done',
                position: 5,
            }),
        ],
    }),
];

async function createView(handler = () => undefined, query = '', options = {}) {
    const fetchMock = mockFetch(async (url, options) => {
        if (url === '/api/session') {
            return sessionResponse(testUser({id: 1}));
        }
        const custom = await handler(url, options);
        return custom === undefined ? defaultResponse(url, options) : custom;
    });
    const restore = useFetch(fetchMock);
    const navigateCalls = [];
    const cleanups = [];
    const navigationGuards = [];
    const session = createSession({onUnauthorized: () => navigateCalls.push('/login')});
    await session.load();
    const view = createProjectSearchView({
        session,
        query: new URLSearchParams(query),
        ...options,
        navigate: options.navigate ?? ((path) => navigateCalls.push(path)),
        onCleanup: (cleanup) => {
            cleanups.push(cleanup);
            options.onCleanup?.(cleanup);
        },
        onBeforeNavigate: (guard) => {
            navigationGuards.push(guard);
            options.onBeforeNavigate?.(guard);
        },
    });
    document.getElementById('test-fixture').append(view);
    await flush();
    return {
        view,
        fetchMock,
        navigateCalls,
        navigationGuards,
        session,
        restore() {
            for (const cleanup of cleanups.splice(0).reverse()) {
                cleanup();
            }
            session.dispose();
            view.remove();
            restore();
        },
    };
}

function taskDetailResponse(taskId, revision = 1, overrides = {}) {
    const task = TASKS.find((entry) => String(entry.id) === String(taskId)) ?? TASKS[0];
    const projects = task.projects.map((project) => ({
        ...project,
        states: TASK_STATES.map((state) => ({...state})),
    }));
    return canonicalTaskDetail({
        ...task,
        id: taskId,
        revision,
        projects,
        availableFields: [],
        dependencies: [],
        dependents: [],
        ...overrides,
    });
}

function successfulTaskPatch(taskId, body) {
    return {
        status: 200,
        body: taskDetailResponse(taskId, body.revision + 1, {
            title: body.title,
            description: body.description,
            priority: body.priority,
            fieldValues: body.fieldValues,
        }),
    };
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
        return {status: 200, body: taskDetailResponse(Number(detailMatch[1]))};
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

async function openSearchPanel(view, taskId) {
    const row = view.querySelector(`.project-search-row[data-task-id="${taskId}"]`);
    assertTrue(row !== null, `search row ${taskId} should be rendered`);
    row.click();
    await settle();
    const panel = view.querySelector('.project-task-panel');
    assertTrue(panel !== null, 'the task panel should open');
    return {row, panel};
}

function contentPatches(fetchMock, taskId) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === `/api/projects/tasks/${taskId}`
        && call.options.method === 'PATCH'
    ));
}

function taskGets(fetchMock, taskId) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === `/api/projects/tasks/${taskId}`
        && (call.options.method ?? 'GET') === 'GET'
    ));
}

async function confirmCloseDiscard(panel) {
    panel.querySelector('.project-task-close-discard').click();
    const dialog = document.querySelector('.modal-backdrop');
    assertTrue(dialog !== null, 'discard should require confirmation');
    dialog.querySelector('.modal-actions .button--primary').click();
    await settle();
}

export async function testNewSearchWaitsForPanelFlushBeforeLoadingResults() {
    const patchResponse = deferred();
    const {view, fetchMock, restore} = await createView((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/42' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        return undefined;
    });
    try {
        const form = view.querySelector('.project-search-filters');
        await submit(form);
        assertEqual(searchCalls(fetchMock).length, 1);
        const {panel} = await openSearchPanel(view, 42);
        const title = panel.querySelector('input[name="title"]');
        title.value = 'Draft before new search';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        const filterTitle = form.querySelector('input[name="title"]');
        filterTitle.value = 'new query';
        filterTitle.focus({preventScroll: true});
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();

        assertEqual(contentPatches(fetchMock, 42).length, 1);
        assertEqual(searchCalls(fetchMock).length, 1,
            'the new search must wait until the content flush succeeds');
        assertTrue(panel.isConnected);
        const patch = contentPatches(fetchMock, 42)[0];
        patchResponse.resolve(successfulTaskPatch(42, JSON.parse(patch.options.body)));
        await settle();

        assertEqual(searchCalls(fetchMock).length, 2);
        assertEqual(searchParams(searchCalls(fetchMock)[1]).get('q'), 'new query');
        assertEqual(panel.isConnected, false);
        assertEqual(document.activeElement, filterTitle,
            'a successful search flush should retain the initiating filter focus');
        assertTrue(view.querySelector('.projects-search-panel-slot').hidden);
        const patchIndex = fetchMock.calls.indexOf(patch);
        const searchIndex = fetchMock.calls.indexOf(searchCalls(fetchMock)[1]);
        assertTrue(patchIndex < searchIndex, 'the PATCH should precede the new search GET');
    } finally {
        patchResponse.resolve({status: 500});
        restore();
    }
}

export async function testResetFailureKeepsPanelAndConfirmedDiscardResets() {
    const {view, fetchMock, restore} = await createView((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/42' && options.method === 'PATCH') {
            return {status: 500};
        }
        return undefined;
    });
    try {
        const form = view.querySelector('.project-search-filters');
        form.querySelector('input[name="title"]').value = 'fix';
        await submit(form);
        const {panel} = await openSearchPanel(view, 42);
        const title = panel.querySelector('input[name="title"]');
        title.value = 'Draft before reset';
        title.dispatchEvent(new Event('input', {bubbles: true}));

        view.querySelector('.project-search-reset').click();
        await settle();
        assertEqual(contentPatches(fetchMock, 42).length, 1);
        assertTrue(panel.isConnected, 'a failed flush should cancel reset teardown');
        assertEqual(form.querySelector('input[name="title"]').value, 'fix');
        assertEqual(searchCalls(fetchMock).length, 1);
        assertEqual(panel.querySelector('.project-task-close-failure').hidden, false);

        await confirmCloseDiscard(panel);
        assertEqual(panel.isConnected, false);
        assertEqual(form.querySelector('input[name="title"]').value, '');
        assertEqual(view.querySelector('.project-search-status').textContent, 'Set filters and choose Search.');
        assertEqual(contentPatches(fetchMock, 42).length, 1,
            'confirmed discard should not retry the failed content PATCH');
    } finally {
        restore();
    }
}

export async function testTaskSwitchWaitsForFlushAndFailureKeepsTheCurrentDraft() {
    const firstPatch = deferred();
    let firstPatchUsed = false;
    const {view, fetchMock, restore} = await createView((url, options = {}) => {
        const match = new URL(url, 'http://localhost').pathname.match(/^\/api\/projects\/tasks\/(\d+)$/);
        if (match !== null && options.method === 'PATCH') {
            const taskId = Number(match[1]);
            if (taskId === 42 && !firstPatchUsed) {
                firstPatchUsed = true;
                return firstPatch.promise;
            }
            if (taskId === 43) {
                return {status: 500};
            }
            return successfulTaskPatch(taskId, JSON.parse(options.body));
        }
        return undefined;
    });
    try {
        await submit(view.querySelector('.project-search-filters'));
        const first = await openSearchPanel(view, 42);
        const firstTitle = first.panel.querySelector('input[name="title"]');
        firstTitle.value = 'Draft 42';
        firstTitle.dispatchEvent(new Event('input', {bubbles: true}));
        const secondRow = view.querySelector('.project-search-row[data-task-id="43"]');
        secondRow.click();
        await settle();

        assertTrue(first.panel.isConnected, 'task switch should wait for the pending flush');
        assertEqual(contentPatches(fetchMock, 42).length, 1);
        assertEqual(fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/43'
            && (call.options.method ?? 'GET') === 'GET'
        )).length, 0, 'the next task should not load before the old draft is saved');
        const patch = contentPatches(fetchMock, 42)[0];
        firstPatch.resolve(successfulTaskPatch(42, JSON.parse(patch.options.body)));
        await settle();

        assertEqual(first.panel.isConnected, false);
        const secondPanel = view.querySelector('.project-task-panel');
        assertTrue(secondPanel !== null && secondPanel !== first.panel);
        assertEqual(secondPanel.querySelector('input[name="title"]').value, 'Write docs');
        const secondTitle = secondPanel.querySelector('input[name="title"]');
        secondTitle.value = 'Draft 43';
        secondTitle.dispatchEvent(new Event('input', {bubbles: true}));
        const firstRow = view.querySelector('.project-search-row[data-task-id="42"]');
        firstRow.click();
        await settle();

        assertTrue(secondPanel.isConnected, 'a failed switch should keep the current panel open');
        assertEqual(secondTitle.value, 'Draft 43');
        assertEqual(secondPanel.querySelector('.project-task-close-failure').hidden, false);
        assertEqual(contentPatches(fetchMock, 43).length, 1);
        assertEqual(fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/42'
            && (call.options.method ?? 'GET') === 'GET'
        )).length, 1, 'the failed switch should not load the target task');

        await confirmCloseDiscard(secondPanel);
        const revertedPanel = view.querySelector('.project-task-panel');
        assertTrue(revertedPanel !== null && revertedPanel !== secondPanel,
            'confirmed discard should continue the pending task switch');
        assertEqual(revertedPanel.querySelector('input[name="title"]').value, 'Fix board');
        assertEqual(contentPatches(fetchMock, 42).length, 1);
        assertEqual(contentPatches(fetchMock, 43).length, 1);
    } finally {
        firstPatch.resolve({status: 500});
        restore();
    }
}

export async function testSearchNavigationGuardFlushesAndConfirmedDiscardNavigates() {
    const firstPatch = deferred();
    let attempts = 0;
    const {view, fetchMock, navigateCalls, navigationGuards, restore} = await createView((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/42' && options.method === 'PATCH') {
            attempts++;
            return attempts === 1 ? firstPatch.promise : {status: 500};
        }
        return undefined;
    });
    try {
        assertEqual(navigationGuards.length, 1);
        assertEqual(navigationGuards[0]('/projects', {source: 'programmatic'}), true,
            'navigation without a panel should remain synchronous');
        await submit(view.querySelector('.project-search-filters'));
        const {panel} = await openSearchPanel(view, 42);
        const guard = navigationGuards[0];
        const title = panel.querySelector('input[name="title"]');
        title.value = 'First navigation draft';
        title.dispatchEvent(new Event('input', {bubbles: true}));

        const firstNavigation = guard('/projects', {source: 'programmatic'});
        await settle();
        assertTrue(panel.isConnected);
        assertEqual(navigateCalls.length, 0);
        const firstCall = contentPatches(fetchMock, 42)[0];
        firstPatch.resolve(successfulTaskPatch(42, JSON.parse(firstCall.options.body)));
        assertEqual(await firstNavigation, true, 'the SPA guard should approve a successful flush');
        assertEqual(navigateCalls.length, 0, 'the router, not the guard, performs approved navigation');

        title.value = 'Failed navigation draft';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        const secondNavigation = guard('/projects', {source: 'programmatic'});
        assertEqual(await secondNavigation, false, 'a failed flush should cancel SPA navigation');
        assertTrue(panel.isConnected);
        assertEqual(panel.querySelector('.project-task-close-failure').hidden, false);
        assertEqual(navigateCalls.length, 0);
        assertEqual(contentPatches(fetchMock, 42).length, 2);

        await confirmCloseDiscard(panel);
        assertEqual(navigateCalls.join(','), '/projects',
            'confirmed discard should continue the cancelled navigation');
        assertEqual(panel.isConnected, false);
        assertEqual(contentPatches(fetchMock, 42).length, 2);
    } finally {
        firstPatch.resolve({status: 500});
        restore();
    }
}

export async function testDirectCloseIsNewerThanPendingSearchTaskSelection() {
    const patchResponse = deferred();
    const {view, fetchMock, restore} = await createView((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/42' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        return undefined;
    });
    try {
        await submit(view.querySelector('.project-search-filters'));
        const {panel, row} = await openSearchPanel(view, 42);
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        title.value = 'Close wins in search';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        view.querySelector('.project-search-row[data-task-id="43"]').click();
        await settle();
        panel.querySelector('.project-task-close').click();

        patchResponse.resolve(successfulTaskPatch(42, JSON.parse(
            contentPatches(fetchMock, 42)[0].options.body,
        )));
        await settle();
        await settle();

        assertEqual(view.querySelector('.project-task-panel'), null,
            'the latest Close should cancel the older search task selection');
        assertEqual(contentPatches(fetchMock, 43).length, 0);
        assertTrue(view.querySelector('.projects-search-panel-slot').hidden);
        assertEqual(document.activeElement, row,
            'the latest Close notification should retain its row-focus behavior');
    } finally {
        patchResponse.resolve({status: 500});
        restore();
    }
}

export async function testSameRowSelectionCancelsPendingSearchPanelClose() {
    const patchResponse = deferred();
    const {view, fetchMock, restore} = await createView((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/42' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        return undefined;
    });
    try {
        await submit(view.querySelector('.project-search-filters'));
        const {panel} = await openSearchPanel(view, 42);
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        title.value = 'Keep this row open';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        view.querySelector('.project-search-row[data-task-id="43"]').click();
        await settle();

        view.querySelector('.project-search-row[data-task-id="42"]').click();
        patchResponse.resolve(successfulTaskPatch(42, JSON.parse(
            contentPatches(fetchMock, 42)[0].options.body,
        )));
        await settle();
        await settle();

        assertTrue(panel.isConnected,
            'a newer selection of the same row should cancel its pending close');
        assertEqual(panel.querySelector('input[name="title"]').value, 'Keep this row open');
        assertEqual(contentPatches(fetchMock, 43).length, 0);
        assertEqual(view.querySelector('.projects-search-panel-slot').hidden, false);
        assertEqual(document.activeElement, panel);
    } finally {
        patchResponse.resolve({status: 500});
        restore();
    }
}

export async function testNewerDeleteInvalidatesOlderPendingSearchRowSelection() {
    const patchResponse = deferred();
    const deleteResponse = deferred();
    const {view, fetchMock, restore} = await createView((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/42' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        if (path === '/api/projects/tasks/42' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return undefined;
    });
    try {
        await submit(view.querySelector('.project-search-filters'));
        const {panel} = await openSearchPanel(view, 42);
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        title.value = 'Delete wins over the older row selection';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(contentPatches(fetchMock, 42).length, 1);

        view.querySelector('.project-search-row[data-task-id="43"]').click();
        await settle();
        assertEqual(taskGets(fetchMock, 43).length, 0);

        openTaskActions(panel);
        panel.querySelector('.project-task-delete').click();
        const dialog = document.querySelector('.confirm-dialog');
        assertTrue(dialog !== null);
        dialog.querySelector('.button--primary').click();
        await settle();
        deleteResponse.resolve({status: 204});
        await settle();
        await settle();

        assertEqual(taskGets(fetchMock, 43).length, 0,
            'the newer DELETE must invalidate the older row selection');
        assertEqual(view.querySelector('.project-task-panel'), null);
        assertTrue(view.querySelector('.projects-search-panel-slot').hidden);

        patchResponse.resolve(successfulTaskPatch(42, JSON.parse(
            contentPatches(fetchMock, 42)[0].options.body,
        )));
        await settle();
        assertEqual(taskGets(fetchMock, 43).length, 0,
            'the late PATCH must not revive the invalidated row selection');
        assertEqual(view.querySelector('.project-task-panel'), null);
    } finally {
        patchResponse.resolve({status: 500});
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testNewerSearchRowSelectionSurvivesOlderSuccessfulDelete() {
    const deleteResponse = deferred();
    const {view, fetchMock, restore} = await createView((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/42' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return undefined;
    });
    try {
        await submit(view.querySelector('.project-search-filters'));
        const {panel: firstPanel} = await openSearchPanel(view, 42);
        openTaskActions(firstPanel);
        firstPanel.querySelector('.project-task-delete').click();
        const dialog = document.querySelector('.confirm-dialog');
        assertTrue(dialog !== null);
        dialog.querySelector('.button--primary').click();
        await settle();

        view.querySelector('.project-search-row[data-task-id="43"]').click();
        await settle();
        assertEqual(taskGets(fetchMock, 43).length, 0,
            'the newer row selection should wait for the older DELETE');
        assertTrue(firstPanel.isConnected);

        deleteResponse.resolve({status: 204});
        await settle();
        await settle();
        const secondPanel = view.querySelector('.project-task-panel');
        assertTrue(secondPanel !== null && secondPanel !== firstPanel,
            'the newer row selection must proceed after the older DELETE succeeds');
        assertEqual(secondPanel.querySelector('input[name="title"]').value, 'Write docs');
        assertEqual(taskGets(fetchMock, 43).length, 1);
        assertTrue(!view.querySelector('.projects-search-panel-slot').hidden);
    } finally {
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testSearchNavigationStartedDuringDeleteSucceedsAfterTeardown() {
    const deleteResponse = deferred();
    const {view, navigationGuards, navigateCalls, restore} = await createView((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/42' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return undefined;
    });
    try {
        await submit(view.querySelector('.project-search-filters'));
        const {panel} = await openSearchPanel(view, 42);
        openTaskActions(panel);
        panel.querySelector('.project-task-delete').click();
        const dialog = document.querySelector('.confirm-dialog');
        assertTrue(dialog !== null);
        dialog.querySelector('.button--primary').click();
        await settle();

        let settled = false;
        const navigation = Promise.resolve(
            navigationGuards[0]('/projects', {source: 'programmatic'}),
        ).then((result) => {
            settled = true;
            return result;
        });
        await settle();
        assertEqual(settled, false, 'navigation should wait for the pending DELETE');

        deleteResponse.resolve({status: 204});
        assertEqual(await navigation, true,
            'search navigation started after DELETE begins must proceed after teardown');
        assertEqual(panel.isConnected, false);
        assertTrue(view.querySelector('.projects-search-panel-slot').hidden);
        assertEqual(navigateCalls.length, 0);
    } finally {
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testSearchOlderNavigationStaysCancelledByNewerDelete() {
    const patchResponse = deferred();
    const deleteResponse = deferred();
    const {view, fetchMock, navigationGuards, navigateCalls, restore} = await createView((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/42' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        if (path === '/api/projects/tasks/42' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return undefined;
    });
    try {
        await submit(view.querySelector('.project-search-filters'));
        const {panel} = await openSearchPanel(view, 42);
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        title.value = 'Older search navigation must not beat DELETE';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(contentPatches(fetchMock, 42).length, 1);

        const navigation = navigationGuards[0]('/projects', {source: 'programmatic'});
        await settle();
        openTaskActions(panel);
        panel.querySelector('.project-task-delete').click();
        const dialog = document.querySelector('.confirm-dialog');
        assertTrue(dialog !== null);
        dialog.querySelector('.button--primary').click();
        await settle();

        deleteResponse.resolve({status: 204});
        patchResponse.resolve(successfulTaskPatch(42, JSON.parse(
            contentPatches(fetchMock, 42)[0].options.body,
        )));
        assertEqual(await navigation, false,
            'a newer DELETE must invalidate an older pending search navigation');
        await settle();
        assertEqual(panel.isConnected, false);
        assertTrue(view.querySelector('.projects-search-panel-slot').hidden);
        assertEqual(navigateCalls.length, 0);
    } finally {
        patchResponse.resolve({status: 500});
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testHostileProjectSearchValuesRenderAsText() {
    const hostileProjectName = '<script>window.__hostileProjectSearch = 1</script><img src=x onerror="window.__hostileProjectSearch = 1">Project';
    const hostileProjectIdValue = '"><svg/onload="window.__hostileProjectSearch = 1">FLT-1';
    const hostileState = '<script>window.__hostileProjectSearch = 1</script>WIP';
    const hostileTaskTitle = '<img src=x onerror="window.__hostileProjectSearch = 1">Task';
    const hostileDescription = '"><b>Description</b>';
    const hostileFieldName = '<script>window.__hostileProjectSearch = 1</script>Field';
    const hostileOption = '<svg/onload="window.__hostileProjectSearch = 1">Option';
    const hostileTask = taskSearchTask({
        id: 42,
        title: hostileTaskTitle,
        description: hostileDescription,
        priority: 5,
        created: '2026-12-01 10:00:00',
        updated: '2026-12-01 10:00:00',
        projects: [taskProject({
            projectId: 7,
            projectName: hostileProjectName,
            slug: 'hostile',
            projectIdValue: hostileProjectIdValue,
            stateId: 12,
            stateName: hostileState,
            stateKind: 'wip',
            position: 3,
        })],
    });
    const {view, fetchMock, restore} = await createView((url) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects') {
            return {
                status: 200,
                body: {owned: [{id: 7, name: hostileProjectName, slug: 'hostile', taskShort: 'HOS'}], assigned: []},
            };
        }
        if (parsed.pathname === '/api/projects/7') {
            return {
                status: 200,
                body: {
                    project: {id: 7, name: hostileProjectName},
                    isOwner: true,
                    members: [],
                    states: [],
                    fields: [{
                        id: 30,
                        name: hostileFieldName,
                        fieldType: 'select',
                        options: [hostileOption],
                        required: false,
                        position: 1,
                    }],
                },
            };
        }
        if (parsed.pathname === '/api/projects/tasks/search') {
            return {
                status: 200,
                body: {tasks: [hostileTask], page: 1, perPage: 25, total: 1},
            };
        }
        return undefined;
    });
    try {
        const projectSelect = view.querySelector('select[name="projectId"]');
        const projectOption = [...projectSelect.options].find((option) => option.value === '7');
        assertEqual(projectOption?.textContent, hostileProjectName);
        projectSelect.value = '7';
        projectSelect.dispatchEvent(new Event('change', {bubbles: true}));
        await flush();

        const customField = view.querySelector('.project-search-custom-field[data-field-id="30"]');
        assertEqual(customField?.querySelector('.field-label')?.textContent, hostileFieldName);
        const customSelect = customField?.querySelector('select');
        const customOption = [...(customSelect?.options ?? [])].find((option) => option.value === hostileOption);
        assertEqual(customOption?.textContent, hostileOption);

        const form = view.querySelector('.project-search-filters');
        form.querySelector('input[name="title"]').value = hostileTaskTitle;
        form.querySelector('input[name="state"]').value = hostileState;
        form.querySelector('input[name="projectIdValue"]').value = hostileProjectIdValue;
        await submit(form);

        const lastCall = searchCalls(fetchMock).at(-1);
        assertTrue(lastCall !== undefined, 'submitting should trigger a task search');
        const params = searchParams(lastCall);
        assertEqual(params.get('q'), hostileTaskTitle);
        assertEqual(params.get('state'), hostileState);
        assertEqual(params.get('projectIdValue'), hostileProjectIdValue);
        assertTrue(!lastCall.url.includes('<'), 'search query parameters must encode hostile text');

        const row = view.querySelector('.project-search-row[data-task-id="42"]');
        assertTrue(row !== null, 'the hostile task row should render');
        assertEqual(row.querySelector('.project-search-title-cell')?.textContent, hostileTaskTitle);
        assertEqual(row.querySelector('.project-search-description-cell')?.textContent, hostileDescription);
        assertEqual(row.querySelector('.project-search-priority-cell')?.textContent, '5');
        assertEqual(row.querySelector('.project-search-created-cell')?.textContent, '2026-12-01 10:00:00');
        assertEqual(row.querySelector('.project-search-project-ids-cell')?.textContent, hostileProjectIdValue);
        assertEqual(row.querySelector('.project-search-states-cell')?.textContent, hostileState);
        const sidebarLink = view.querySelector('.projects-sidebar-link');
        assertEqual(sidebarLink?.textContent, hostileProjectName);
        assertEqual(sidebarLink?.getAttribute('href'), '/projects/board?project=7');

        assertNoMarkup(view);
        assertInertAttributes(view);
        assertEqual(window.__hostileProjectSearch, undefined, 'hostile search values must not execute');
    } finally {
        restore();
    }
}
