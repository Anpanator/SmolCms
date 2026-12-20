import {assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {deferred, mockFetch, submitForm, testUser, useFetch, withHistoryStub} from './mocks.js';
import {createProjectBoardView} from '../../public/js/views/projectBoard.js';

const OWNED = [
    {id: 1, name: 'Alpha'},
    {id: 2, name: 'Beta'},
];
const ASSIGNED = [
    {id: 3, name: 'Gamma'},
];

function contentQuery(form, selector) {
    const panel = form.closest?.('.project-task-panel');
    return (panel ?? form).querySelector(selector);
}

function card(id, title, projectIdValue) {
    return {id, title, projectIdValue, priority: 5, created: '2026-12-01T10:00:00Z'};
}

function doneTasks(start, count) {
    return Array.from({length: count}, (_, index) => {
        const id = start + index;
        return card(id, `Done task ${id}`, `ALP-${id}`);
    });
}

function rejectedTasks(start, count) {
    return Array.from({length: count}, (_, index) => {
        const id = start + index;
        return card(id, `Rejected task ${id}`, `ALP-${id}`);
    });
}

function boardResponse({
    done = doneTasks(201, 10),
    doneHasMore = true,
    rejected = rejectedTasks(301, 10),
    rejectedHasMore = true,
} = {}) {
    return {
        project: {id: 1, name: 'Alpha'},
        columns: [
            {
                state: {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                tasks: [card(101, 'Refine the board', 'ALP-101')],
                hasMore: false,
            },
            {
                state: {id: 12, name: 'TODO', kind: 'todo', position: 2},
                tasks: [card(102, 'Write the tests', 'ALP-102')],
                hasMore: false,
            },
            {
                state: {id: 15, name: 'Done', kind: 'done', position: 5},
                tasks: done,
                hasMore: doneHasMore,
            },
            {
                state: {id: 16, name: 'Rejected', kind: 'rejected', position: 6},
                tasks: rejected,
                hasMore: rejectedHasMore,
            },
        ],
    };
}

function taskDetail(overrides = {}) {
    return {
        task: {
            id: 101,
            title: 'Refine the board',
            description: 'Make it usable.',
            priority: 6,
            created: '2026-12-01T10:00:00Z',
            memberships: [{
                projectId: 1,
                projectName: 'Alpha',
                projectIdValue: 'ALP-101',
                stateId: 11,
                stateName: 'Refinement',
                states: [
                    {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                    {id: 15, name: 'Done', kind: 'done', position: 5},
                ],
            }],
            availableFields: [],
            fieldValues: [],
            dependencies: [],
            dependents: [],
            ...overrides,
        },
    };
}

function successfulBoardPatch(taskId, body) {
    const detail = taskDetail({
        id: taskId,
        title: body.title,
        description: body.description,
        priority: body.priority,
        revision: body.revision + 1,
    });
    detail.task.fieldValues = body.fieldValues;
    return {status: 200, body: detail};
}

function projectListResponse() {
    return {status: 200, body: {owned: OWNED, assigned: ASSIGNED}};
}

function gridColumns(element) {
    return getComputedStyle(element).gridTemplateColumns.split(' ').filter(Boolean);
}

function boardCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/projects/1/board'
    ));
}

function projectListCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/projects'
    ));
}

function dragCardToColumn(card, column) {
    const dataTransfer = new DataTransfer();
    const options = {bubbles: true, cancelable: true, dataTransfer};
    card.dispatchEvent(new DragEvent('dragstart', options));
    column.dispatchEvent(new DragEvent('dragover', options));
    column.dispatchEvent(new DragEvent('drop', options));
    card.dispatchEvent(new DragEvent('dragend', options));
    return dataTransfer;
}

async function mountBoard(handler, query = {project: '1'}, options = {}) {
    const fetchMock = mockFetch(handler);
    const restore = useFetch(fetchMock);
    const navigateCalls = [];
    const cleanups = [];
    const navigationGuards = [];
    const view = createProjectBoardView({
        session: {getUser: () => testUser()},
        navigate: (path) => navigateCalls.push(path),
        query: new URLSearchParams(query),
        ...options,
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
    await settle();
    return {
        view,
        fetchMock,
        navigateCalls,
        navigationGuards,
        restore() {
            for (const cleanup of cleanups.splice(0).reverse()) {
                cleanup();
            }
            view.remove();
            restore();
        },
    };
}

function manualIntervals() {
    const entries = new Map();
    let nextId = 1;
    return {
        entries,
        setIntervalFn(callback, delay) {
            const id = nextId++;
            entries.set(id, {callback, delay});
            return id;
        },
        clearIntervalFn(id) {
            entries.delete(id);
        },
        tick() {
            for (const {callback} of [...entries.values()]) {
                callback();
            }
        },
    };
}

function toggleAutoRefresh(view, enabled) {
    const toggle = view.querySelector('.projects-sidebar-auto-refresh-toggle');
    if (toggle === null) {
        throw new Error('auto-refresh toggle not found');
    }
    toggle.checked = enabled;
    toggle.dispatchEvent(new Event('change', {bubbles: true}));
    return toggle;
}

function scrollBoard(view, offset = 160) {
    const columns = view.querySelector('.project-board-columns');
    columns.style.width = '16rem';
    columns.style.maxWidth = '16rem';
    assertTrue(
        columns.scrollWidth - columns.clientWidth >= offset,
        'the test board should overflow horizontally enough to scroll',
    );
    columns.scrollLeft = offset;
    assertEqual(columns.scrollLeft, offset, 'the board columns should keep the requested scroll offset');
    return columns;
}

export async function testBoardLoadsSidebarAndColumnsWithProjectIds() {
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        return {status: 204};
    });
    try {
        assertTrue(view.querySelector('.projects-sidebar') !== null, 'the shared Projects sidebar should be rendered');
        assertEqual(
            view.querySelector('.projects-sidebar-section--owned .projects-sidebar-title').textContent,
            'Owned by you',
        );
        assertEqual(
            view.querySelector('.projects-sidebar-section--assigned .projects-sidebar-title').textContent,
            'Shared with you',
        );
        assertEqual(
            view.querySelector('.projects-sidebar-item--active')?.getAttribute('data-project-id'),
            '1',
            'the board project should be active in the sidebar',
        );

        assertEqual(projectListCalls(fetchMock).length, 1, 'the sidebar should load GET /api/projects');
        assertEqual(boardCalls(fetchMock).length, 1, 'the board should load once');
        assertEqual(
            boardCalls(fetchMock)[0].url,
            '/api/projects/1/board?doneLimit=10&doneOffset=0',
            'the initial board request should ask for the first done page',
        );

        const columns = [...view.querySelectorAll('.project-board-column')];
        assertEqual(
            columns.map((column) => column.querySelector('.project-board-column-title').textContent).join('|'),
            'Refinement|TODO|Done|Rejected',
            'columns should follow API order',
        );
        assertEqual(columns[0].getAttribute('data-state-kind'), 'custom');
        const firstCard = columns[0].querySelector('.project-board-card');
        assertEqual(firstCard.querySelector('.project-board-card-title').textContent, 'Refine the board');
        assertEqual(
            firstCard.querySelector('.project-board-card-id').textContent,
            'ALP-101',
            'cards should show the project ID value',
        );
        assertEqual(columns[2].querySelectorAll('.project-board-card').length, 10, 'Done should start with ten tasks');
        assertTrue(columns[2].querySelector('.project-board-show-more') !== null);
        assertEqual(columns[3].querySelectorAll('.project-board-card').length, 10, 'Rejected should start with ten tasks');
        assertTrue(columns[3].querySelector('.project-board-show-more') !== null);
        assertEqual(
            view.querySelector('.project-board-content .page-title'),
            null,
            'the board content should not render a page title',
        );
        assertEqual(
            view.querySelector('.project-board-project-name'),
            null,
            'the board content should not render the project name',
        );
    } finally {
        restore();
    }
}

export async function testBoardMarksCardsWithUnresolvedDecisions() {
    const {view, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            const body = boardResponse();
            body.columns[0].tasks[0].hasUnresolvedDecision = true;
            body.columns[1].tasks[0].has_unresolved_decision = true;
            body.columns[2].tasks[0].hasUnresolvedDecision = true;
            body.columns[2].tasks[1].hasUnresolvedDecision = false;
            return {status: 200, body};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const marked = view.querySelector('.project-board-card[data-task-id="101"]');
        const badge = marked.querySelector('.project-board-card-decision');
        assertTrue(badge !== null, 'a task with an unresolved decision should show a marker');
        assertEqual(badge.textContent, 'Decision needed');
        assertEqual(badge.getAttribute('aria-label'), 'Unresolved decision');
        assertEqual(badge.getAttribute('title'), 'This task has an unresolved decision');
        assertTrue(
            marked.querySelector('.project-board-card-button').contains(badge),
            'the marker should stay inside the card button so clicks still open the task',
        );
        assertEqual(marked.getAttribute('draggable'), 'true', 'marked cards should remain draggable');

        const snakeCaseMarked = view.querySelector('.project-board-card[data-task-id="102"]');
        assertTrue(
            snakeCaseMarked.querySelector('.project-board-card-decision') !== null,
            'the snake_case response field should also mark the card',
        );

        assertTrue(
            view.querySelector('.project-board-card[data-task-id="201"] .project-board-card-decision') !== null,
            'done cards should show the marker on paginated pages',
        );
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="202"] .project-board-card-decision'),
            null,
            'cards without an unresolved decision should not show the marker',
        );

        marked.querySelector('.project-board-card-button').click();
        await settle();
        assertTrue(view.querySelector('.project-task-panel') !== null, 'marked cards should still open the task panel');
    } finally {
        restore();
    }
}

export async function testAutoRefreshReloadsTheBoardEveryTenSeconds() {
    const intervals = manualIntervals();
    let boardLoads = 0;
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            boardLoads++;
            const body = boardResponse();
            body.columns[0].tasks[0].title = boardLoads === 1
                ? 'Refine the board'
                : 'Refine the board (updated)';
            return {status: 200, body};
        }
        return {status: 204};
    }, {project: '1'}, {
        setIntervalFn: intervals.setIntervalFn,
        clearIntervalFn: intervals.clearIntervalFn,
    });
    try {
        const toggle = view.querySelector('.projects-sidebar-auto-refresh-toggle');
        assertTrue(toggle !== null, 'the board sidebar should render the auto-refresh toggle');
        assertEqual(toggle.checked, false, 'auto-refresh should start disabled');
        assertEqual(intervals.entries.size, 0, 'no timer should run before the toggle is enabled');

        toggleAutoRefresh(view, true);
        assertEqual(intervals.entries.size, 1, 'enabling auto-refresh should start one timer');
        assertEqual(
            [...intervals.entries.values()][0].delay,
            10_000,
            'the board should refresh every 10 seconds',
        );

        intervals.tick();
        await settle();

        assertEqual(boardCalls(fetchMock).length, 2, 'one timer tick should reload the board once');
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Refine the board (updated)',
            'the refreshed board should show changed task content',
        );

        toggleAutoRefresh(view, false);
        assertEqual(intervals.entries.size, 0, 'disabling auto-refresh should clear the timer');
        intervals.tick();
        await settle();
        assertEqual(boardCalls(fetchMock).length, 2, 'a disabled auto-refresh should not reload the board');
    } finally {
        restore();
    }
}

export async function testAutoRefreshDoesNotReloadTheOpenTaskPanel() {
    const intervals = manualIntervals();
    let boardTitle = 'Refine the board';
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            const body = boardResponse();
            body.columns[0].tasks[0].title = boardTitle;
            return {status: 200, body};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    }, {project: '1'}, {
        setIntervalFn: intervals.setIntervalFn,
        clearIntervalFn: intervals.clearIntervalFn,
    });
    try {
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();

        const panel = view.querySelector('.project-task-panel');
        const titleInput = panel.querySelector('input[name="title"]');
        assertEqual(titleInput.value, 'Refine the board');
        titleInput.value = 'Unsaved draft';

        toggleAutoRefresh(view, true);
        boardTitle = 'Changed elsewhere';
        intervals.tick();
        await settle();

        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Changed elsewhere',
            'auto-refresh should still update the board behind the panel',
        );
        assertEqual(view.querySelector('.project-task-panel'), panel, 'the open panel should not be replaced');
        assertEqual(
            panel.querySelector('input[name="title"]').value,
            'Unsaved draft',
            'auto-refresh must not overwrite an in-progress edit',
        );
        assertEqual(
            fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
            )).length,
            1,
            'auto-refresh must not reload the open task detail',
        );
    } finally {
        restore();
    }
}

export async function testAutoRefreshRestoresScrollAndTheActiveCardWithoutReopeningThePanel() {
    const intervals = manualIntervals();
    let boardTitle = 'Refine the board';
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            const body = boardResponse();
            body.columns[0].tasks[0].title = boardTitle;
            return {status: 200, body};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    }, {project: '1'}, {
        setIntervalFn: intervals.setIntervalFn,
        clearIntervalFn: intervals.clearIntervalFn,
    });
    try {
        const columns = scrollBoard(view, 160);
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();

        const panel = view.querySelector('.project-task-panel');
        assertTrue(panel !== null, 'the task should open before the refresh');
        const detailCalls = () => fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
        )).length;
        assertEqual(detailCalls(), 1, 'opening the task should load it once');

        toggleAutoRefresh(view, true);
        boardTitle = 'Refined elsewhere';
        intervals.tick();
        await settle();

        assertEqual(columns.scrollLeft, 160, 'auto-refresh should restore the horizontal board scroll offset');
        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        assertTrue(
            card.classList.contains('project-board-card--active'),
            'auto-refresh should keep the open task card highlighted',
        );
        assertEqual(card.getAttribute('aria-current'), 'true');
        assertEqual(
            card.querySelector('.project-board-card-title').textContent,
            'Refined elsewhere',
            'auto-refresh should still rebuild the board with new data',
        );
        assertEqual(view.querySelector('.project-task-panel'), panel, 'auto-refresh must not replace the open panel');
        assertEqual(detailCalls(), 1, 'auto-refresh must not reload or reopen the task panel');
    } finally {
        restore();
    }
}

export async function testTaskHighlightSurvivesLinkAndHistoryRebuilds() {
    const fetchMock = mockFetch((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    const restoreFetch = useFetch(fetchMock);
    const fixture = document.getElementById('test-fixture');
    const views = [];
    const mount = (query) => {
        const view = createProjectBoardView({
            session: {getUser: () => testUser()},
            navigate: () => {},
            query: new URLSearchParams(query),
        });
        fixture.append(view);
        views.push(view);
        return view;
    };
    const activeCard = (view) => view.querySelector('.project-board-card--active');
    try {
        const linked = mount({project: '1', task: '101'});
        await settle();
        assertEqual(
            activeCard(linked)?.getAttribute('data-task-id'),
            '101',
            'a task opened from a link should be highlighted',
        );
        assertTrue(linked.querySelector('.project-task-panel') !== null, 'a linked task should open its panel');

        linked.remove();
        const back = mount({project: '1'});
        await settle();
        assertEqual(activeCard(back), null, 'going back to the board without a task should clear the highlight');
        assertEqual(back.querySelector('.project-task-panel'), null, 'going back should not keep the task panel open');

        back.remove();
        const forward = mount({project: '1', task: '101'});
        await settle();
        assertEqual(
            activeCard(forward)?.getAttribute('data-task-id'),
            '101',
            'going forward to the task URL should restore the highlight',
        );
        assertTrue(forward.querySelector('.project-task-panel') !== null, 'going forward should open the task again');
    } finally {
        for (const view of views) {
            view.remove();
        }
        restoreFetch();
    }
}

export async function testChangingTheBoardSearchResetsScrollAndStaleHighlight() {
    let filtered = false;
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            const body = boardResponse();
            if (filtered) {
                for (const column of body.columns) {
                    column.tasks = [];
                    column.hasMore = false;
                }
            }
            return {status: 200, body};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const columns = scrollBoard(view, 140);
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();
        assertTrue(
            view.querySelector('.project-board-card[data-task-id="101"]')
                .classList.contains('project-board-card--active'),
            'the open task should start highlighted',
        );

        filtered = true;
        view.querySelector('.projects-sidebar-search-input').value = 'ALP';
        await submitForm(view.querySelector('.projects-sidebar-search'));

        assertEqual(boardCalls(fetchMock).length, 2, 'changing the search should reload the board');
        assertEqual(columns.scrollLeft, 0, 'changing the search should not restore the old scroll offset');
        assertEqual(
            view.querySelectorAll('.project-board-card--active').length,
            0,
            'a removed task must not leave a stale highlight behind',
        );
    } finally {
        restore();
    }
}

export async function testManualBoardReloadPreservesScroll() {
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 204};
        }
        return {status: 204};
    });
    try {
        const columns = scrollBoard(view, 130);
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();

        const titleInput = view.querySelector('.project-task-panel input[name="title"]');
        titleInput.value = 'Updated without scrolling away';
        await submitForm(view.querySelector('.project-task-edit-form'));
        await settle();

        assertTrue(boardCalls(fetchMock).length >= 2, 'saving the panel should reload the board');
        assertEqual(columns.scrollLeft, 130, 'a manual board reload should keep the horizontal scroll offset');
        assertTrue(
            view.querySelector('.project-board-card[data-task-id="101"]')
                .classList.contains('project-board-card--active'),
            'a manual board reload should keep the open task highlighted',
        );
    } finally {
        restore();
    }
}

export async function testFreshBoardDoesNotRestoreAnotherViewsScrollOrHighlight() {
    const fetchMock = mockFetch((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board' || path === '/api/projects/2/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    const restoreFetch = useFetch(fetchMock);
    const fixture = document.getElementById('test-fixture');
    const views = [];
    const mount = (query) => {
        const view = createProjectBoardView({
            session: {getUser: () => testUser()},
            navigate: () => {},
            query: new URLSearchParams(query),
        });
        fixture.append(view);
        views.push(view);
        return view;
    };
    try {
        const first = mount({project: '1'});
        await settle();
        const firstColumns = scrollBoard(first, 150);
        first.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();
        assertEqual(firstColumns.scrollLeft, 150, 'the first board should keep its scroll offset while open');
        assertTrue(first.querySelector('.project-board-card--active') !== null);
        first.remove();

        const next = mount({project: '2'});
        await settle();
        const nextColumns = next.querySelector('.project-board-columns');
        assertEqual(nextColumns.scrollLeft, 0, 'a fresh project board should not inherit a stale scroll offset');
        assertEqual(next.querySelector('.project-task-panel'), null, 'a fresh project board should not inherit the panel');
        assertEqual(
            next.querySelector('.project-board-card--active'),
            null,
            'a fresh project board should not inherit the old highlight',
        );
    } finally {
        for (const view of views) {
            view.remove();
        }
        restoreFetch();
    }
}

export async function testAutoRefreshStopsWhenTheViewIsRemoved() {
    const intervals = manualIntervals();
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        return {status: 204};
    }, {project: '1'}, {
        setIntervalFn: intervals.setIntervalFn,
        clearIntervalFn: intervals.clearIntervalFn,
    });
    try {
        toggleAutoRefresh(view, true);
        assertEqual(intervals.entries.size, 1);

        view.remove();
        intervals.tick();
        await settle();

        assertEqual(intervals.entries.size, 0, 'removing the board should clear its auto-refresh timer');
        assertEqual(boardCalls(fetchMock).length, 1, 'a removed board should not reload again');
    } finally {
        restore();
    }
}

export async function testViewCleanupClearsAutoRefreshTimerImmediately() {
    const intervals = manualIntervals();
    const cleanups = [];
    const {view, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        return {status: 204};
    }, {project: '1'}, {
        setIntervalFn: intervals.setIntervalFn,
        clearIntervalFn: intervals.clearIntervalFn,
        onCleanup: (cleanup) => cleanups.push(cleanup),
    });
    try {
        toggleAutoRefresh(view, true);
        assertEqual(intervals.entries.size, 1, 'enabling auto-refresh should start one timer');
        assertEqual(cleanups.length, 1, 'the board should register its timer teardown');

        cleanups[0]();
        assertEqual(intervals.entries.size, 0, 'lifecycle cleanup should clear the timer before the DOM is replaced');

        cleanups[0]();
        assertEqual(intervals.entries.size, 0, 'repeated cleanup should stay safe');
    } finally {
        restore();
    }
}

export async function testOpeningTaskShowsTheLatestApiDetailNotTheBoardCard() {
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            const body = boardResponse();
            body.columns[0].tasks[0].title = 'Stale board title';
            return {status: 200, body};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail({title: 'Latest task title'})};
        }
        return {status: 204};
    });
    try {
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Stale board title',
        );
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();

        assertEqual(
            view.querySelector('.project-task-panel input[name="title"]').value,
            'Latest task title',
            'opening a task should render its fresh API detail rather than stale board data',
        );
        assertEqual(
            fetchMock.calls.filter((call) => call.url === '/api/projects/tasks/101').length,
            1,
            'opening a task should fetch its current detail',
        );
    } finally {
        restore();
    }
}

export async function testBoardSearchLivesInSidebar() {
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        return {status: 204};
    });
    try {
        assertEqual(
            view.querySelector('.project-board-filters'),
            null,
            'the board content should not render its own filter form',
        );
        const filterForm = view.querySelector('.projects-sidebar-search');
        assertTrue(filterForm !== null, 'the sidebar should render the board task search');
        const search = filterForm.querySelector('.projects-sidebar-search-input');
        assertEqual(search.getAttribute('placeholder'), 'Title or Project ID');

        search.value = 'ALP';
        await submitForm(filterForm);

        let calls = boardCalls(fetchMock);
        assertEqual(calls.length, 2, 'submitting the sidebar search should reload the board once');
        let parsed = new URL(calls[1].url, 'http://localhost');
        assertEqual(parsed.searchParams.get('doneOffset'), '0', 'searching should restart done pagination');
        assertEqual(parsed.searchParams.get('q'), 'ALP');

        view.querySelector('.project-board-show-more').click();
        await settle();

        calls = boardCalls(fetchMock);
        assertEqual(calls.length, 3, 'showing more should request another done page');
        parsed = new URL(calls[2].url, 'http://localhost');
        assertEqual(parsed.searchParams.get('doneOffset'), '10');
        assertEqual(parsed.searchParams.get('q'), 'ALP', 'done pages should keep the sidebar search');

        view.querySelector('.projects-sidebar-search-clear').click();
        await settle();

        calls = boardCalls(fetchMock);
        assertEqual(calls.length, 4, 'clearing the sidebar search should reload the board');
        parsed = new URL(calls[3].url, 'http://localhost');
        assertEqual(parsed.searchParams.get('doneOffset'), '0');
        assertEqual(parsed.searchParams.get('q'), null);
        assertEqual(filterForm.querySelector('.projects-sidebar-search-input').value, '');
    } finally {
        restore();
    }
}

export async function testDoneShowMoreAppendsTheNextPageAndHidesAtTheEnd() {
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects') {
            return projectListResponse();
        }
        if (parsed.pathname === '/api/projects/1/board') {
            const offset = Number(parsed.searchParams.get('doneOffset'));
            const nextPage = doneTasks(211, 10);
            nextPage[0].hasUnresolvedDecision = true;
            return {
                status: 200,
                body: boardResponse({
                    done: offset === 0 ? doneTasks(201, 10) : nextPage,
                    doneHasMore: offset === 0,
                }),
            };
        }
        return {status: 204};
    });
    try {
        const doneColumn = view.querySelector('[data-state-kind="done"]');
        const showMore = doneColumn.querySelector('.project-board-show-more');
        assertEqual(doneColumn.querySelectorAll('.project-board-card').length, 10);

        showMore.click();
        await settle();

        const calls = boardCalls(fetchMock);
        assertEqual(calls.length, 2, 'Load more should request one more page');
        assertEqual(calls[1].url, '/api/projects/1/board?doneLimit=10&doneOffset=10');
        assertEqual(
            doneColumn.querySelectorAll('.project-board-card').length,
            20,
            'the next done page should be appended',
        );
        assertEqual(
            doneColumn.querySelector('.project-board-card:last-child .project-board-card-id').textContent,
            'ALP-220',
        );
        assertTrue(
            doneColumn.querySelector('.project-board-card[data-task-id="211"] .project-board-card-decision') !== null,
            'the marker should survive a Load more page append',
        );
        assertEqual(
            doneColumn.querySelector('.project-board-show-more'),
            null,
            'Load more should disappear when the API reports no more tasks',
        );
        assertEqual(doneColumn.querySelector('.project-board-column-count').textContent, '20');
    } finally {
        restore();
    }
}

export async function testRejectedLoadMoreAppendsOnlyThatColumn() {
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects') {
            return projectListResponse();
        }
        if (parsed.pathname === '/api/projects/1/board') {
            const offset = Number(parsed.searchParams.get('doneOffset'));
            return {
                status: 200,
                body: boardResponse({
                    rejected: offset === 0 ? rejectedTasks(301, 10) : rejectedTasks(311, 10),
                    rejectedHasMore: offset === 0,
                }),
            };
        }
        return {status: 204};
    });
    try {
        const doneColumn = view.querySelector('[data-state-kind="done"]');
        const rejectedColumn = view.querySelector('[data-state-kind="rejected"]');
        const loadMore = rejectedColumn.querySelector('.project-board-show-more');
        assertTrue(loadMore !== null, 'Rejected should offer Load more');
        assertEqual(loadMore.textContent, 'Load more');

        loadMore.click();
        await settle();

        const calls = boardCalls(fetchMock);
        assertEqual(calls.length, 2, 'Rejected should request one more page');
        assertEqual(calls[1].url, '/api/projects/1/board?doneLimit=10&doneOffset=10');
        assertEqual(
            rejectedColumn.querySelectorAll('.project-board-card').length,
            20,
            'the next Rejected page should be appended',
        );
        assertEqual(
            rejectedColumn.querySelector('.project-board-card:last-child .project-board-card-id').textContent,
            'ALP-320',
        );
        assertEqual(rejectedColumn.querySelector('.project-board-show-more'), null);
        assertEqual(rejectedColumn.querySelector('.project-board-column-count').textContent, '20');
        assertEqual(
            doneColumn.querySelectorAll('.project-board-card').length,
            10,
            'loading more Rejected tasks must not duplicate Done tasks',
        );
    } finally {
        restore();
    }
}

export async function testDraggingCardToAnotherColumnUpdatesStateAndDoesNotOpenPanel() {
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {
                status: 200,
                body: boardResponse({rejected: [], rejectedHasMore: false}),
            };
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 200, body: {}};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const rejectedColumn = view.querySelector('[data-state-kind="rejected"]');
        assertTrue(card.getAttribute('draggable') === 'true', 'cards should be draggable');

        const dataTransfer = new DataTransfer();
        const options = {bubbles: true, cancelable: true, dataTransfer};
        card.dispatchEvent(new DragEvent('dragstart', options));
        assertTrue(card.classList.contains('project-board-card--dragging'));
        rejectedColumn.dispatchEvent(new DragEvent('dragover', options));
        assertTrue(rejectedColumn.classList.contains('project-board-column--drag-over'));
        rejectedColumn.dispatchEvent(new DragEvent('drop', options));
        card.dispatchEvent(new DragEvent('dragend', options));
        await settle();
        await settle();

        const stateCalls = fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/1/tasks/101/state'
        ));
        assertEqual(stateCalls.length, 1, 'the drop should move the task once');
        assertEqual(stateCalls[0].options.method, 'POST');
        assertEqual(JSON.parse(stateCalls[0].options.body).stateId, 16);
        assertTrue(boardCalls(fetchMock).length >= 2, 'the board should reload after the move');
        assertFalse(
            fetchMock.calls.some((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
            )),
            'a drag must not open the task panel',
        );
        assertFalse(rejectedColumn.classList.contains('project-board-column--drag-over'));

        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();
        assertFalse(
            fetchMock.calls.some((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
            )),
            'the click that follows a drag must not open the task panel',
        );
    } finally {
        restore();
    }
}

export async function testDraggingUnrelatedCardDoesNotReloadTheOpenTaskPanel() {
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/1/tasks/102/state' && options.method === 'POST') {
            return {status: 200, body: {}};
        }
        return {status: 204};
    });
    try {
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();
        const panel = view.querySelector('.project-task-panel');
        const titleInput = panel.querySelector('input[name="title"]');
        titleInput.value = 'Unsaved panel draft';

        const card = view.querySelector('.project-board-card[data-task-id="102"]');
        const rejectedColumn = view.querySelector('.project-board-column[data-state-id="16"]');
        dragCardToColumn(card, rejectedColumn);
        await settle();
        await settle();

        assertEqual(
            fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
            )).length,
            1,
            'dragging an unrelated task must not reload the open task detail',
        );
        assertEqual(view.querySelector('.project-task-panel'), panel, 'the open panel should stay in place');
        assertEqual(
            panel.querySelector('input[name="title"]').value,
            'Unsaved panel draft',
            'dragging an unrelated task must not discard the open draft',
        );
        assertTrue(
            fetchMock.calls.some((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/1/tasks/102/state'
            )),
            'the dragged card should still update its state',
        );
    } finally {
        restore();
    }
}

export async function testDraggingTheOpenTaskUpdatesOnlyItsStateAndPreservesTheDraft() {
    let detail = taskDetail({
        availableFields: [{
            id: 21,
            projectId: 1,
            name: 'Notes',
            fieldType: 'text',
            options: null,
            required: 0,
            position: 0,
        }],
        fieldValues: [{fieldId: 21, value: 'Original note'}],
    });
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            detail = successfulBoardPatch(101, JSON.parse(options.body)).body;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 200, body: taskDetail({memberships: [{
                projectId: 1,
                projectName: 'Alpha',
                projectIdValue: 'ALP-101',
                stateId: 15,
                stateName: 'Done',
                states: [
                    {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                    {id: 15, name: 'Done', kind: 'done', position: 5},
                ],
            }]})};
        }
        return {status: 204};
    });
    try {
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();
        const panel = view.querySelector('.project-task-panel');
        const form = panel.querySelector('.project-task-edit-form');
        for (const [selector, value] of [
            ['input[name="title"]', 'Draft title'],
            ['textarea[name="description"]', 'Draft description'],
            ['input[name="priority"]', '3'],
            ['[data-field-id="21"] input', 'Draft note'],
        ]) {
            const control = contentQuery(form, selector);
            control.value = value;
            control.dispatchEvent(new Event('input', {bubbles: true}));
        }

        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(card, doneColumn);
        await settle();
        await settle();

        assertEqual(view.querySelector('.project-task-panel'), panel, 'the open panel should not be replaced');
        const taskCalls = fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
        ));
        assertEqual(taskCalls.filter((call) => (call.options.method ?? 'GET') === 'GET').length, 1,
            'moving the open task must not refetch and rerender the task detail');
        const patches = taskCalls.filter((call) => call.options.method === 'PATCH');
        assertEqual(patches.length, 1, 'dragging the open task should flush its content first');
        const stateIndex = fetchMock.calls.findIndex((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/1/tasks/101/state'
            && call.options.method === 'POST'
        ));
        assertTrue(fetchMock.calls.indexOf(patches[0]) < stateIndex,
            'the content PATCH should precede the drag state POST');
        assertEqual(contentQuery(form, 'input[name="title"]').value, 'Draft title');
        assertEqual(contentQuery(form, 'textarea[name="description"]').value, 'Draft description');
        assertEqual(form.querySelector('input[name="priority"]').value, '3');
        assertEqual(form.querySelector('[data-field-id="21"] input').value, 'Draft note');
        const membership = panel.querySelector('.project-task-membership[data-project-id="1"]');
        assertEqual(membership.querySelector('.project-task-state-name').textContent, 'Done');
        assertEqual(membership.querySelector('.project-task-state-select').value, '15');
    } finally {
        restore();
    }
}

export async function testBoardDragSyncRestartsOlderPanelReconciliation() {
    const removeResponse = deferred();
    const addResponse = deferred();
    const olderRead = deferred();
    const freshRead = deferred();
    const blocker = {
        taskId: 102,
        title: 'Blocker',
        projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-102'}],
    };
    const added = {
        taskId: 103,
        title: 'Added blocker',
        projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-103'}],
    };
    const initial = taskDetail({dependencies: [blocker]});
    const olderSnapshot = taskDetail({dependencies: [blocker, added]});
    const removed = taskDetail({dependencies: [added]});
    const doneDetail = taskDetail({
        dependencies: [added],
        memberships: [{
            projectId: 1,
            projectName: 'Alpha',
            projectIdValue: 'ALP-101',
            stateId: 15,
            stateName: 'Done',
            states: [
                {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                {id: 15, name: 'Done', kind: 'done', position: 5},
            ],
        }],
    });
    const boardAfterDrag = boardResponse();
    boardAfterDrag.columns[0].tasks = [];
    boardAfterDrag.columns[2].tasks = [card(101, 'Refine the board', 'ALP-101'), ...boardAfterDrag.columns[2].tasks];
    let dragCommitted = false;
    let gets = 0;
    const {view, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: dragCommitted ? boardAfterDrag : boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            if (gets === 1) {
                return {status: 200, body: initial};
            }
            return gets === 2 ? olderRead.promise : freshRead.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/dependencies/remove' && options.method === 'POST') {
            return removeResponse.promise;
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            return addResponse.promise;
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            dragCommitted = true;
            return {status: 200, body: doneDetail};
        }
        return {status: 204};
    });
    try {
        const panel = await openBoardPanel(view, 101);
        const remove = panel.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-remove',
        );
        remove.click();
        const dialog = document.querySelector('.modal-backdrop');
        assertTrue(dialog !== null);
        dialog.querySelector('.modal-actions .button--primary').click();
        await settle();

        panel.querySelector('.project-task-dependency-add').click();
        const form = panel.querySelector('.project-task-dependency-form');
        form.querySelector('input[name="taskId"]').value = '103';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        removeResponse.resolve({status: 200, body: removed});
        await settle();
        addResponse.resolve({status: 200, body: olderSnapshot});
        await settle();
        assertEqual(gets, 2, 'the shared reconciliation read should be pending before the drag');

        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(card, doneColumn);
        await settle();
        await settle();
        assertTrue(dragCommitted, 'the real board drag should complete its state POST');
        assertEqual(panel.querySelector('.project-task-state-name').textContent, 'Done',
            'the real board sync should apply Done before the older read is released');

        olderRead.resolve({status: 200, body: removed});
        await settle();
        assertEqual(gets, 3,
            'the external board sync must invalidate and restart the older panel read');
        freshRead.resolve({status: 200, body: doneDetail});
        await settle();
        assertEqual(panel.querySelector('.project-task-state-name').textContent, 'Done',
            'the older pre-drag read must not overwrite the board drag state');
        assertEqual(panel.querySelector('.project-task-state-select').value, '15');
        assertTrue(panel.querySelector('.project-task-dependency[data-task-id="103"]') !== null);
        assertEqual(panel.querySelector('.project-task-dependency-draft'), null);
    } finally {
        removeResponse.resolve({status: 500});
        addResponse.resolve({status: 500});
        olderRead.resolve({status: 500});
        freshRead.resolve({status: 500});
        restore();
    }
}

export async function testPanelActionStartedAfterDragCommitIsNotCancelledByLateSync() {
    const contentResponse = deferred();
    const boardAfterDragResponse = deferred();
    const added = {
        taskId: 103,
        title: 'Added blocker',
        projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-103'}],
    };
    const doneDetail = taskDetail({memberships: [{
        projectId: 1,
        projectName: 'Alpha',
        projectIdValue: 'ALP-101',
        stateId: 15,
        stateName: 'Done',
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 15, name: 'Done', kind: 'done', position: 5},
        ],
    }]});
    const boardAfterDrag = boardResponse();
    boardAfterDrag.columns[0].tasks = [];
    boardAfterDrag.columns[2].tasks = [card(101, 'Refine the board', 'ALP-101'), ...boardAfterDrag.columns[2].tasks];
    let detail = taskDetail();
    let boardGets = 0;
    let dependencyPosts = 0;
    let statePosts = 0;
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            boardGets++;
            return boardGets === 2
                ? boardAfterDragResponse.promise
                : {status: 200, body: boardGets === 1 ? boardResponse() : boardAfterDrag};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return contentResponse.promise;
        }
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            statePosts++;
            detail = doneDetail;
            return {status: 200, body: doneDetail};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            dependencyPosts++;
            detail = {task: {...detail.task, dependencies: [added]}};
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const panel = await openBoardPanel(view, 101);
        const cardElement = view.querySelector('.project-board-card[data-task-id="101"]');
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(cardElement, doneColumn);
        await settle();
        assertEqual(statePosts, 1, 'the drag state POST should commit before the panel action starts');
        assertEqual(boardGets, 2, 'the post-drag board GET should be held');

        const editForm = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(editForm, 'input[name="title"]');
        title.value = 'Title saved before the dependency';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        panel.querySelector('.project-task-dependency-add').click();
        const dependencyForm = panel.querySelector('.project-task-dependency-form');
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        dependencyForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(boardContentPatches(fetchMock, 101).length, 1,
            'the newer panel action should be waiting for its content PATCH');
        assertEqual(dependencyPosts, 0, 'the dependency POST should still be waiting for content');

        boardAfterDragResponse.resolve({status: 200, body: boardAfterDrag});
        await settle();
        await settle();
        assertEqual(boardTaskGets(fetchMock, 101).length, 1,
            'the older drag sync should wait for the newer panel action before reading');
        assertEqual(dependencyPosts, 0, 'the newer panel action should still be flushing content');

        const patch = boardContentPatches(fetchMock, 101)[0];
        const patchBody = JSON.parse(patch.options.body);
        detail = taskDetail({
            title: patchBody.title,
            description: patchBody.description,
            priority: patchBody.priority,
            revision: patchBody.revision + 1,
            memberships: doneDetail.task.memberships,
        });
        detail.task.fieldValues = patchBody.fieldValues;
        contentResponse.resolve({status: 200, body: detail});
        await settle();
        assertEqual(dependencyPosts, 1,
            'a panel action started after the drag commit must not be cancelled by the later sync registration');
        assertTrue(panel.querySelector('.project-task-dependency[data-task-id="103"]') !== null,
            'the newer dependency response should render after the older drag sync');
        assertEqual(panel.querySelector('.project-task-state-name').textContent, 'Done');
        assertEqual(panel.querySelector('.project-task-dependency-draft'), null);
        assertEqual(panel.querySelector('input[name="title"]').value, patchBody.title);
    } finally {
        contentResponse.resolve({status: 500});
        boardAfterDragResponse.resolve({status: 500});
        restore();
    }
}

export async function testOlderDragSyncCannotOverwriteNewerPanelStateResponse() {
    const boardAfterDragResponse = deferred();
    const membership = (stateId, stateName) => ({
        projectId: 1,
        projectName: 'Alpha',
        projectIdValue: 'ALP-101',
        stateId,
        stateName,
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 12, name: 'WIP', kind: 'wip', position: 2},
            {id: 15, name: 'Done', kind: 'done', position: 5},
        ],
    });
    const initial = taskDetail({memberships: [membership(11, 'Refinement')]});
    const doneDetail = taskDetail({memberships: [membership(15, 'Done')]});
    const newerDetail = taskDetail({memberships: [membership(12, 'WIP')]});
    let detail = initial;
    let boardGets = 0;
    let statePosts = 0;
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            boardGets++;
            return boardGets === 2
                ? boardAfterDragResponse.promise
                : {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            statePosts++;
            detail = statePosts === 1 ? doneDetail : newerDetail;
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const panel = await openBoardPanel(view, 101);
        const cardElement = view.querySelector('.project-board-card[data-task-id="101"]');
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(cardElement, doneColumn);
        await settle();
        assertEqual(statePosts, 1);
        assertEqual(boardGets, 2, 'the older drag should still be waiting for its board GET');

        const select = panel.querySelector('.project-task-state-select');
        select.value = '12';
        select.dispatchEvent(new Event('change', {bubbles: true}));
        await settle();
        await settle();
        assertEqual(statePosts, 2, 'the newer panel state POST should complete before the drag sync');
        assertEqual(panel.querySelector('.project-task-state-name').textContent, 'WIP',
            'the newer complete panel response should be applied first');
        assertEqual(boardTaskGets(fetchMock, 101).length, 1);

        boardAfterDragResponse.resolve({status: 200, body: boardResponse()});
        await settle();
        await settle();
        assertEqual(boardTaskGets(fetchMock, 101).length, 2,
            'the superseded external sync should reconcile complete detail');
        assertEqual(panel.querySelector('.project-task-state-name').textContent, 'WIP',
            'the older drag sync must not overwrite the newer panel state response');
        assertEqual(panel.querySelector('.project-task-state-select').value, '12');
    } finally {
        boardAfterDragResponse.resolve({status: 500});
        restore();
    }
}

export async function testDragDuringInitialPanelLoadReconcilesInvalidatedRead() {
    const initialRead = deferred();
    const doneDetail = taskDetail({memberships: [{
        projectId: 1,
        projectName: 'Alpha',
        projectIdValue: 'ALP-101',
        stateId: 15,
        stateName: 'Done',
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 15, name: 'Done', kind: 'done', position: 5},
        ],
    }]});
    let gets = 0;
    let statePosts = 0;
    const {view, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            return gets === 1 ? initialRead.promise : {status: 200, body: doneDetail};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            statePosts++;
            return {status: 200, body: doneDetail};
        }
        return {status: 204};
    });
    try {
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();
        const panel = view.querySelector('.project-task-panel');
        assertTrue(panel !== null, 'the panel should open while its initial detail is pending');
        assertEqual(gets, 1, 'the initial detail GET should be held');

        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(card, doneColumn);
        await settle();
        await settle();
        assertEqual(statePosts, 1, 'the drag should finish while currentTask is still null');

        initialRead.resolve({status: 200, body: doneDetail});
        await settle();
        await settle();
        assertTrue(panel.querySelector('.project-task-edit-form') !== null,
            'an invalidated initial read must be reconciled instead of leaving the panel stuck at Loading');
        assertEqual(gets, 2, 'the invalidated initial read should be replaced by a fresh detail read');
        assertEqual(panel.querySelector('.project-task-state-name').textContent, 'Done');
        assertEqual(panel.querySelector('.project-task-state-select').value, '15');
    } finally {
        initialRead.resolve({status: 500});
        restore();
    }
}

export async function testFailedReplacementInitialReadShowsTerminalError() {
    const initialRead = deferred();
    const replacementRead = deferred();
    const doneDetail = taskDetail({memberships: [{
        projectId: 1,
        projectName: 'Alpha',
        projectIdValue: 'ALP-101',
        stateId: 15,
        stateName: 'Done',
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 15, name: 'Done', kind: 'done', position: 5},
        ],
    }]});
    let gets = 0;
    let statePosts = 0;
    const {view, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            if (gets === 1) {
                return initialRead.promise;
            }
            return replacementRead.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            statePosts++;
            return {status: 200, body: doneDetail};
        }
        return {status: 204};
    });
    try {
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();
        const panel = view.querySelector('.project-task-panel');
        assertTrue(panel !== null);
        assertEqual(gets, 1, 'the initial detail GET should be held');

        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(card, doneColumn);
        await settle();
        await settle();
        assertEqual(statePosts, 1, 'the drag should finish while currentTask is still null');

        initialRead.resolve({status: 200, body: doneDetail});
        await settle();
        assertEqual(gets, 2, 'the invalidated initial read should request replacement detail');
        replacementRead.resolve({status: 500});
        await settle();
        await settle();
        assertEqual(panel.querySelector('.project-task-status')?.textContent, 'Could not load this task.',
            'a failed replacement read must not leave a permanent Loading status');
        assertEqual(panel.querySelector('.project-task-edit-form'), null);
        assertEqual(gets, 2, 'a terminal replacement failure should not retry indefinitely');
    } finally {
        initialRead.resolve({status: 500});
        replacementRead.resolve({status: 500});
        restore();
    }
}

export async function testDraggingOpenTaskPreservesAConflictBanner() {
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 200, body: {}};
        }
        return {status: 204};
    });
    try {
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();
        const panel = view.querySelector('.project-task-panel');
        const form = panel.querySelector('.project-task-edit-form');
        contentQuery(form, 'input[name="title"]').value = 'Draft after conflict';
        await submitForm(form);
        const banner = panel.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'the stale save should show the conflict banner');

        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(card, doneColumn);
        await settle();
        await settle();

        assertEqual(view.querySelector('.project-task-panel'), panel, 'the conflict panel should not be replaced');
        assertEqual(banner.hidden, false, 'dragging the open task must keep the conflict banner visible');
        assertEqual(
            contentQuery(form, 'input[name="title"]').value,
            'Draft after conflict',
            'the draft should remain after dragging the open task',
        );
        assertEqual(
            fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
                && (call.options.method ?? 'GET') === 'GET'
            )).length,
            1,
            'dragging the open task must not reload the task detail',
        );
    } finally {
        restore();
    }
}

export async function testDraggingCardWithinItsOwnColumnIsANoOp() {
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        return {status: 204};
    });
    try {
        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const refinementColumn = view.querySelector('.project-board-column[data-state-id="11"]');
        dragCardToColumn(card, refinementColumn);
        await settle();

        assertEqual(
            fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/1/tasks/101/state'
            )).length,
            0,
            'dropping a card into its own column should send no request',
        );
        assertEqual(boardCalls(fetchMock).length, 1, 'dropping a card into its own column should not reload');
    } finally {
        restore();
    }
}

export async function testBlockedDropShowsTheDependencyMessage() {
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 409};
        }
        return {status: 204};
    });
    try {
        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const todoColumn = view.querySelector('.project-board-column[data-state-id="12"]');
        dragCardToColumn(card, todoColumn);
        await settle();
        await settle();

        assertEqual(
            view.querySelector('.project-board-content .form-message').textContent,
            'This transition is blocked by unfinished dependencies.',
        );
        assertEqual(boardCalls(fetchMock).length, 1, 'a blocked move should not reload the board');
    } finally {
        restore();
    }
}

export async function testBlockedDropExplainsHiddenDependencies() {
    const response = boardResponse();
    response.columns[0].tasks[0].hiddenDependencyCount = 1;
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: response};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 409};
        }
        return {status: 204};
    });
    try {
        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const todoColumn = view.querySelector('.project-board-column[data-state-id="12"]');
        dragCardToColumn(card, todoColumn);
        await settle();
        await settle();

        assertEqual(
            view.querySelector('.project-board-content .form-message').textContent,
            'This transition is blocked by dependencies you cannot see.',
        );
        assertEqual(boardCalls(fetchMock).length, 1, 'a blocked move should not reload the board');
    } finally {
        restore();
    }
}

export async function testCardClickOpensThePanelAndCloseRestoresTheBoardWidth() {
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const layout = view.querySelector('.project-board-layout');
        assertEqual(layout.classList.contains('project-board-layout--panel-open'), false);

        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();

        assertTrue(layout.classList.contains('project-board-layout--panel-open'),
            'opening the task should apply the panel layout class');
        const panel = layout.querySelector('.project-task-panel');
        assertTrue(panel !== null, 'the task panel should be appended to the board layout');
        assertTrue(panel.classList.contains('project-task-panel'));
        assertTrue(panel.textContent.includes('Task ALP-101'), 'the panel should load the clicked task');
        assertTrue(
            fetchMock.calls.some((call) => call.url === '/api/projects/tasks/101'),
            'the panel should fetch the task detail endpoint',
        );

        const boardContent = layout.querySelector('.project-board-content');
        const sidebar = layout.querySelector('.projects-sidebar');
        assertEqual(gridColumns(layout).length, 3, 'the open panel should add a third grid column');
        assertTrue(
            sidebar.getBoundingClientRect().right <= boardContent.getBoundingClientRect().left,
            'the board should sit to the right of the sidebar',
        );
        assertTrue(
            boardContent.getBoundingClientRect().right <= panel.getBoundingClientRect().left,
            'the panel should sit beside the board, not wrap below it',
        );

        panel.querySelector('.project-task-close').click();
        await settle();
        assertEqual(layout.classList.contains('project-board-layout--panel-open'), false,
            'closing the panel should release its grid column');
        assertEqual(layout.querySelector('.project-task-panel'), null, 'the panel should be removed');
        assertEqual(gridColumns(layout).length, 2, 'closing the panel should return the board to two columns');
    } finally {
        restore();
    }
}

export async function testOpenTaskHighlightsTheCardAndUpdatesTheUrl() {
    await withHistoryStub(async (history) => {
        const {view, restore} = await mountBoard((url) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: taskDetail()};
            }
            return {status: 204};
        });
        try {
            const card = view.querySelector('.project-board-card[data-task-id="101"]');
            assertFalse(card.classList.contains('project-board-card--active'));

            card.querySelector('.project-board-card-button').click();
            await settle();

            assertTrue(
                card.classList.contains('project-board-card--active'),
                'the open task should be highlighted on the board',
            );
            assertEqual(card.getAttribute('aria-current'), 'true');
            assertEqual(
                history.push.at(-1)?.url,
                '/projects/board?project=1&task=101',
                'opening a task should add a history entry',
            );

            view.querySelector('.project-task-close').click();
            await settle();

            assertFalse(
                card.classList.contains('project-board-card--active'),
                'closing the panel should clear the highlight',
            );
            assertEqual(
                history.replace.at(-1)?.url,
                '/projects/board?project=1',
                'closing the panel should remove the task from the current history entry',
            );
        } finally {
            restore();
        }
    });
}

export async function testSameProjectTaskLinksUpdateThePanelWithoutReloadingTheBoard() {
    const dependency = {
        taskId: 102,
        title: 'Blocker',
        projectIdValue: 'ALP-102',
        projects: [{
            projectId: 1,
            projectName: 'Alpha',
            projectIdValue: 'ALP-102',
            stateId: 12,
            stateName: 'TODO',
            stateKind: 'todo',
        }],
    };
    const dependent = {
        taskId: 103,
        title: 'Blocked task',
        projectIdValue: 'ALP-103',
        projects: [{
            projectId: 1,
            projectName: 'Alpha',
            projectIdValue: 'ALP-103',
            stateId: 12,
            stateName: 'TODO',
            stateKind: 'todo',
        }],
    };
    const membership = (id, projectIdValue, stateName) => [{
        projectId: 1,
        projectName: 'Alpha',
        projectIdValue,
        stateId: 11,
        stateName,
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 12, name: 'TODO', kind: 'todo', position: 2},
        ],
    }];
    await withHistoryStub(async (history) => {
        const {view, fetchMock, navigateCalls, restore} = await mountBoard((url) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: taskDetail({dependencies: [dependency], dependents: [dependent]})};
            }
            if (path === '/api/projects/tasks/102') {
                return {
                    status: 200,
                    body: taskDetail({
                        id: 102,
                        title: 'Blocker',
                        memberships: membership(1, 'ALP-102', 'TODO'),
                    }),
                };
            }
            if (path === '/api/projects/tasks/103') {
                return {
                    status: 200,
                    body: taskDetail({
                        id: 103,
                        title: 'Blocked task',
                        memberships: membership(1, 'ALP-103', 'TODO'),
                        dependencies: [dependency],
                    }),
                };
            }
            return {status: 204};
        }, {project: '1', task: '101'});
        try {
            assertEqual(boardCalls(fetchMock).length, 1);

            view.querySelector('.project-task-dependent[data-task-id="103"] .project-task-dependency-link').click();
            await settle();

            assertEqual(
                fetchMock.calls.filter((call) => call.url === '/api/projects/tasks/103').length,
                1,
                'the same-project blocked-task link should load the linked task',
            );
            assertEqual(view.querySelector('.project-task-panel-title').textContent, 'Task ALP-103');
            assertEqual(boardCalls(fetchMock).length, 1, 'a same-project task link must not reload the board');
            assertEqual(navigateCalls.join('|'), '', 'a same-project task link must not navigate the page');
            assertEqual(history.push.at(-1)?.url, '/projects/board?project=1&task=103');
            assertEqual(history.replace.length, 0, 'replacing a panel must not rewrite history');

            const dependencyLink = view.querySelector(
                '.project-task-dependency[data-task-id="102"] .project-task-dependency-link',
            );
            assertEqual(dependencyLink.textContent, '🏷️ ALP-102', 'the Project ID should be the dependency link');
            assertEqual(
                view.querySelector('.project-task-dependency[data-task-id="102"] .project-task-dependency-title')
                    .querySelector('a'),
                null,
                'the dependency title should stay plain text',
            );
            dependencyLink.click();
            await settle();

            assertEqual(
                fetchMock.calls.filter((call) => call.url === '/api/projects/tasks/102').length,
                1,
                'the same-project dependency link should load the linked task',
            );
            assertEqual(view.querySelector('.project-task-panel-title').textContent, 'Task ALP-102');
            assertEqual(boardCalls(fetchMock).length, 1, 'a same-project dependency link must not reload the board');
            assertEqual(navigateCalls.join('|'), '', 'a same-project dependency link must not navigate the page');
            assertEqual(history.push.at(-1)?.url, '/projects/board?project=1&task=102');
            assertEqual(history.replace.length, 0);
        } finally {
            restore();
        }
    });
}

export async function testCrossProjectTaskLinksNavigateToTheProjectBoard() {
    const dependency = {
        taskId: 104,
        title: 'Other project blocker',
        projectIdValue: 'BET-104',
        projects: [{
            projectId: 2,
            projectName: 'Beta',
            projectIdValue: 'BET-104',
            stateId: 31,
            stateName: 'QA',
            stateKind: 'custom',
        }],
    };
    await withHistoryStub(async (history) => {
        const {view, fetchMock, navigateCalls, restore} = await mountBoard((url) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: taskDetail({dependencies: [dependency]})};
            }
            return {status: 204};
        }, {project: '1', task: '101'});
        try {
            const dependencyLink = view.querySelector(
                '.project-task-dependency[data-task-id="104"] .project-task-dependency-link',
            );
            assertEqual(dependencyLink.textContent, '🏷️ BET-104', 'the linked project ID should be shown');
            dependencyLink.click();
            await settle();

            assertEqual(
                navigateCalls.join('|'),
                '/projects/board?project=2&task=104',
                'a project change should navigate to the other board',
            );
            assertEqual(boardCalls(fetchMock).length, 1, 'a project change must not reload the current board first');
            assertEqual(
                fetchMock.calls.filter((call) => call.url === '/api/projects/tasks/104').length,
                0,
                'the current panel should not fetch a task from another project',
            );
            assertEqual(history.push.length, 0, 'navigation is left to the router');
        } finally {
            restore();
        }
    });
}

export async function testTaskQueryOpensTheTaskPanelDirectly() {
    const {view, fetchMock, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    }, {project: '1', task: '101'});
    try {
        const layout = view.querySelector('.project-board-layout');
        assertTrue(
            layout.classList.contains('project-board-layout--panel-open'),
            'a task query should open the panel layout',
        );
        const panel = layout.querySelector('.project-task-panel');
        assertTrue(panel !== null, 'a task query should append the task panel');
        assertTrue(panel.textContent.includes('Task ALP-101'), 'the panel should load the linked task');
        assertTrue(
            layout.querySelector('.project-board-card[data-task-id="101"]')
                .classList.contains('project-board-card--active'),
            'the linked task card should be highlighted on the board',
        );
        assertTrue(
            fetchMock.calls.some((call) => call.url === '/api/projects/tasks/101'),
            'the panel should fetch the linked task',
        );
    } finally {
        restore();
    }
}

export async function testPanelMutationsRefreshTheBoardAndSidebar() {
    let boardLoads = 0;
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects') {
            return projectListResponse();
        }
        if (parsed.pathname === '/api/projects/1/board') {
            boardLoads++;
            return {status: 200, body: boardResponse()};
        }
        if (parsed.pathname === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            return {status: 200, body: taskDetail()};
        }
        if (parsed.pathname === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 204};
        }
        return {status: 204};
    });
    try {
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();

        const titleInput = view.querySelector('.project-task-panel input[name="title"]');
        titleInput.value = 'Updated board task';
        const listCallsBefore = projectListCalls(fetchMock).length;
        await submitForm(view.querySelector('.project-task-edit-form'));

        assertTrue(
            fetchMock.calls.some((call) => call.url === '/api/projects/tasks/101' && call.options.method === 'PATCH'),
            'saving the edit form should PATCH the task',
        );
        assertTrue(boardLoads >= 2, 'a task mutation should refresh the board');
        assertTrue(
            projectListCalls(fetchMock).length > listCallsBefore,
            'a task mutation should refresh the sidebar project list',
        );
        assertTrue(view.querySelector('.project-task-panel') !== null, 'refreshing the board should keep the panel open');
    } finally {
        restore();
    }
}

export async function testBoardErrorsUseUserFacingMessages() {
    const {view, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 404};
        }
        return {status: 204};
    });
    try {
        const message = view.querySelector('.project-board-content > .form-message');
        assertEqual(message.hidden, false, 'a board load error should be visible');
        assertEqual(message.textContent, 'This item no longer exists.');
    } finally {
        restore();
    }
}

export async function testUnauthorizedBoardLeavesRedirectToTheSessionLayer() {
    const {view, navigateCalls, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 401};
        }
        return {status: 204};
    });
    try {
        assertEqual(navigateCalls.join('|'), '', 'the board must not compete with the global 401 redirect');
        assertTrue(
            view.querySelector('.form-message')?.textContent.includes('log in'),
            'the board should keep a context-specific authentication message',
        );
    } finally {
        restore();
    }
}

export async function testColumnAddButtonCreatesEmptyTaskInStateAndOpensPanel() {
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks' && options.method === 'POST') {
            return {status: 201, body: {id: 150}};
        }
        if (path === '/api/projects/tasks/150') {
            return {
                status: 200,
                body: {
                    task: {
                        id: 150,
                        title: '',
                        description: '',
                        priority: 10,
                        created: '2026-12-06T10:00:00Z',
                        memberships: [{
                            projectId: 1,
                            projectName: 'Alpha',
                            projectIdValue: 'ALP-150',
                            stateId: 12,
                            stateName: 'TODO',
                            states: [
                                {id: 12, name: 'TODO', kind: 'todo', position: 2},
                                {id: 13, name: 'WIP', kind: 'wip', position: 3},
                            ],
                        }],
                        availableFields: [],
                        fieldValues: {},
                        dependencies: [],
                    },
                },
            };
        }
        return {status: 204};
    });
    try {
        assertEqual(view.querySelector('.project-board-create-form'), null, 'the New task form should be removed');
        assertEqual(
            view.querySelectorAll('.project-board-add-task').length,
            4,
            'every column should provide an add button',
        );

        const addButton = view.querySelector('.project-board-column[data-state-id="12"] .project-board-add-task');
        assertTrue(addButton !== null, 'the TODO column should provide an add button');
        addButton.click();
        await settle();
        await settle();

        const call = fetchMock.calls.find((item) => (
            new URL(item.url, 'http://localhost').pathname === '/api/projects/tasks'
            && item.options.method === 'POST'
        ));
        assertTrue(call !== undefined, 'the add button should POST a new task');
        const body = JSON.parse(call.options.body);
        assertEqual(body.title, '');
        assertEqual(body.description, '');
        assertEqual(body.priority, 10, 'a blank task should start at the lowest priority');
        assertEqual(body.projectIds.join(','), '1');
        assertEqual(JSON.stringify(body.initialStates), JSON.stringify({'1': 12}));
        assertTrue(boardCalls(fetchMock).length >= 2, 'the board should reload after creating the task');
        const panel = view.querySelector('.project-task-panel');
        assertTrue(panel !== null, 'the new task should open in the panel');
        assertEqual(panel.querySelector('input[name="title"]').value, '');
        assertTrue(
            fetchMock.calls.some((item) => item.url === '/api/projects/tasks/150'),
            'the panel should load the newly created task',
        );
    } finally {
        restore();
    }
}

export async function testBoardStylesProvideScrollableColumnsAndPanelLayout() {
    const rules = collectRules(findMainStylesheet());
    const columnsRule = findRule(rules, '.project-board-columns', 'overflow-x:auto');
    assertTrue(columnsRule !== undefined, 'board columns should scroll horizontally');
    const columnRule = findRule(rules, '.project-board-column', 'min-width:');
    assertTrue(columnRule !== undefined, 'board columns should declare a minimum width');
    assertTrue(
        columnRule.text.includes('flex-shrink:0') || columnRule.text.includes('flex:0017rem'),
        'board columns should not shrink below their width',
    );
    const panelRule = findRule(rules, '.project-board-layout--panel-open', 'grid-template-columns');
    assertTrue(panelRule !== undefined, 'the open panel should change the board grid');
    assertTrue(
        panelRule.text.includes('2fr') && panelRule.text.includes('1fr'),
        'the task panel should occupy about one third of the board width',
    );
    assertTrue(findRule(rules, '.projects-sidebar-item--active') !== undefined, 'the active sidebar item should be styled');
    assertTrue(findRule(rules, '.project-task-panel') !== undefined, 'the task panel should be styled');
    assertTrue(
        findRule(rules, '.projects-sidebar-search') !== undefined,
        'the board task search should be laid out in the sidebar',
    );
    assertTrue(
        findRule(rules, '.projects-sidebar-auto-refresh') !== undefined,
        'the auto-refresh toggle should be laid out in the sidebar',
    );
    assertTrue(
        findRule(rules, '.project-task-fields-table') !== undefined,
        'task fields should be laid out as a compact table',
    );
    assertTrue(
        findRule(rules, '.project-task-description', 'resize:none') !== undefined,
        'the task description should not be resizable',
    );
    assertTrue(
        findRule(rules, '.project-task-description', 'overflow-y:hidden') !== undefined,
        'the task description should hide its scrollbar while it grows with content',
    );
    assertTrue(
        findRule(rules, '.project-search-custom-fields[hidden]', 'display:none') !== undefined,
        'custom field filters should disappear when any project is selected',
    );
    assertTrue(
        findRule(rules, '.project-board-card[draggable', 'cursor:grab') !== undefined,
        'draggable cards should show a grab cursor',
    );
    assertTrue(
        findRule(rules, '.project-board-card--dragging', 'opacity:0.55') !== undefined,
        'the dragged card should be visually marked',
    );
    assertTrue(
        findRule(rules, '.project-board-card--active') !== undefined,
        'the currently open task card should be highlighted',
    );
    assertTrue(
        findRule(rules, '.project-board-card-decision') !== undefined,
        'cards with unresolved decisions should show a badge style',
    );
    assertTrue(
        findRule(rules, '.project-board-column--drag-over') !== undefined,
        'the drop target column should be highlighted',
    );
}

function findMainStylesheet() {
    for (const sheet of document.styleSheets) {
        if ((sheet.href ?? '').endsWith('/public/css/main.css')) {
            return sheet;
        }
    }
    throw new Error('main.css stylesheet not found on the runner page');
}

function collectRules(sheet) {
    const rules = [];
    const visit = (cssRules) => {
        for (const rule of cssRules) {
            if (rule instanceof CSSStyleRule) {
                rules.push({
                    selector: rule.selectorText.replace(/\s+/g, ' '),
                    text: rule.cssText.replace(/\s+/g, '').toLowerCase(),
                });
                continue;
            }
            if (rule.styleSheet !== undefined && rule.styleSheet !== null) {
                visit(rule.styleSheet.cssRules);
            } else if (rule.cssRules !== undefined) {
                visit(rule.cssRules);
            }
        }
    };
    visit(sheet.cssRules);
    return rules;
}

function findRule(rules, selectorPart, textPart = '') {
    return rules.find((rule) => rule.selector.includes(selectorPart) && rule.text.includes(textPart));
}

function boardContentPatches(fetchMock, taskId) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === `/api/projects/tasks/${taskId}`
        && call.options.method === 'PATCH'
    ));
}

function boardTaskGets(fetchMock, taskId) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === `/api/projects/tasks/${taskId}`
        && (call.options.method ?? 'GET') === 'GET'
    ));
}

async function openBoardPanel(view, taskId) {
    const button = view.querySelector(`.project-board-card[data-task-id="${taskId}"] .project-board-card-button`);
    assertTrue(button !== null, `board card ${taskId} should be rendered`);
    button.click();
    await settle();
    const panel = view.querySelector('.project-task-panel');
    assertTrue(panel !== null, 'the board task panel should open');
    return panel;
}

async function confirmBoardDiscard(panel) {
    panel.querySelector('.project-task-close-discard').click();
    const dialog = document.querySelector('.modal-backdrop');
    assertTrue(dialog !== null, 'board discard should require confirmation');
    dialog.querySelector('.modal-actions .button--primary').click();
    await settle();
}

export async function testBoardSearchWaitsForFlushAndFailurePreservesTheDraft() {
    const firstPatch = deferred();
    let attempts = 0;
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            attempts++;
            return attempts === 1 ? firstPatch.promise : {status: 500};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const firstPanel = await openBoardPanel(view, 101);
        const firstTitle = firstPanel.querySelector('input[name="title"]');
        firstTitle.value = 'Draft before board search';
        firstTitle.dispatchEvent(new Event('input', {bubbles: true}));
        const searchForm = view.querySelector('.projects-sidebar-search');
        const searchInput = searchForm.querySelector('.projects-sidebar-search-input');
        searchInput.value = 'ALP';
        searchInput.focus({preventScroll: true});
        searchForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();

        assertEqual(boardContentPatches(fetchMock, 101).length, 1);
        assertEqual(boardCalls(fetchMock).length, 1,
            'board search should wait for the content flush and its refresh');
        assertTrue(firstPanel.isConnected);
        const firstCall = boardContentPatches(fetchMock, 101)[0];
        firstPatch.resolve(successfulBoardPatch(101, JSON.parse(firstCall.options.body)));
        await settle();
        const callsAfterFirstSearch = boardCalls(fetchMock).length;
        assertTrue(callsAfterFirstSearch >= 3,
            'content success and the approved search should each refresh the board');
        assertEqual(new URL(boardCalls(fetchMock).at(-1).url, 'http://localhost').searchParams.get('q'), 'ALP');
        assertEqual(firstPanel.isConnected, false);
        assertEqual(document.activeElement, searchInput,
            'a successful board search should retain its initiating input focus');

        const secondPanel = await openBoardPanel(view, 101);
        const secondTitle = secondPanel.querySelector('input[name="title"]');
        secondTitle.value = 'Draft before failed search';
        secondTitle.dispatchEvent(new Event('input', {bubbles: true}));
        searchInput.value = 'Beta';
        searchForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();

        assertEqual(boardContentPatches(fetchMock, 101).length, 2);
        assertEqual(boardCalls(fetchMock).length, callsAfterFirstSearch,
            'a failed flush should cancel the board search reload');
        assertTrue(secondPanel.isConnected);
        assertEqual(secondTitle.value, 'Draft before failed search');
        assertEqual(secondPanel.querySelector('.project-task-close-failure').hidden, false);

        await confirmBoardDiscard(secondPanel);
        assertEqual(secondPanel.isConnected, false);
        assertEqual(boardCalls(fetchMock).length, callsAfterFirstSearch + 1,
            'confirmed discard should continue exactly one pending board search');
        assertEqual(new URL(boardCalls(fetchMock).at(-1).url, 'http://localhost').searchParams.get('q'), 'Beta');
        assertEqual(boardContentPatches(fetchMock, 101).length, 2);
    } finally {
        firstPatch.resolve({status: 500});
        restore();
    }
}

export async function testBoardTaskSwitchWaitsForFlushAndFailureKeepsCurrentPanel() {
    const firstPatch = deferred();
    let firstPatchUsed = false;
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        const match = path.match(/^\/api\/projects\/tasks\/(\d+)$/);
        if (match !== null && options.method === 'PATCH') {
            const taskId = Number(match[1]);
            if (taskId === 101 && !firstPatchUsed) {
                firstPatchUsed = true;
                return firstPatch.promise;
            }
            return taskId === 102 ? {status: 500} : successfulBoardPatch(taskId, JSON.parse(options.body));
        }
        if (match !== null) {
            const taskId = Number(match[1]);
            return {
                status: 200,
                body: taskDetail({
                    id: taskId,
                    title: taskId === 101 ? 'Refine the board' : 'Write the tests',
                }),
            };
        }
        return {status: 204};
    });
    try {
        const firstPanel = await openBoardPanel(view, 101);
        const firstTitle = firstPanel.querySelector('input[name="title"]');
        firstTitle.value = 'Board draft 101';
        firstTitle.dispatchEvent(new Event('input', {bubbles: true}));
        view.querySelector('.project-board-card[data-task-id="102"] .project-board-card-button').click();
        await settle();

        assertTrue(firstPanel.isConnected);
        assertEqual(boardTaskGets(fetchMock, 102).length, 0,
            'the target task should not load before the current draft is saved');
        const firstCall = boardContentPatches(fetchMock, 101)[0];
        firstPatch.resolve(successfulBoardPatch(101, JSON.parse(firstCall.options.body)));
        await settle();

        assertEqual(firstPanel.isConnected, false);
        const secondPanel = view.querySelector('.project-task-panel');
        assertTrue(secondPanel !== null && secondPanel !== firstPanel);
        assertEqual(secondPanel.querySelector('input[name="title"]').value, 'Write the tests');
        const secondTitle = secondPanel.querySelector('input[name="title"]');
        secondTitle.value = 'Board draft 102';
        secondTitle.dispatchEvent(new Event('input', {bubbles: true}));
        view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
        await settle();

        assertTrue(secondPanel.isConnected, 'a failed task switch should preserve the current panel');
        assertEqual(secondTitle.value, 'Board draft 102');
        assertEqual(secondPanel.querySelector('.project-task-close-failure').hidden, false);
        assertEqual(boardTaskGets(fetchMock, 101).length, 1);
        assertEqual(boardContentPatches(fetchMock, 102).length, 1);

        await confirmBoardDiscard(secondPanel);
        const revertedPanel = view.querySelector('.project-task-panel');
        assertTrue(revertedPanel !== null && revertedPanel !== secondPanel);
        assertEqual(revertedPanel.querySelector('input[name="title"]').value, 'Refine the board');
        assertEqual(boardTaskGets(fetchMock, 101).length, 2);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);
        assertEqual(boardContentPatches(fetchMock, 102).length, 1);
    } finally {
        firstPatch.resolve({status: 500});
        restore();
    }
}

export async function testFailedContentFlushCancelsDraggingTheOpenTask() {
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 500};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const panel = await openBoardPanel(view, 101);
        const title = panel.querySelector('input[name="title"]');
        title.value = 'Do not move before this saves';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(card, doneColumn);
        await settle();
        await settle();

        assertEqual(boardContentPatches(fetchMock, 101).length, 1);
        assertEqual(fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/1/tasks/101/state'
            && call.options.method === 'POST'
        )).length, 0, 'a failed content flush must cancel the state mutation');
        assertTrue(panel.isConnected);
        assertEqual(title.value, 'Do not move before this saves');
    } finally {
        restore();
    }
}

export async function testBoardNavigationGuardFlushesAndConfirmedDiscardNavigates() {
    const firstPatch = deferred();
    let attempts = 0;
    const {view, fetchMock, navigateCalls, navigationGuards, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            attempts++;
            return attempts === 1 ? firstPatch.promise : {status: 500};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        assertEqual(navigationGuards.length, 1);
        assertEqual(navigationGuards[0]('/projects', {source: 'programmatic'}), true,
            'navigation without a panel should remain synchronous');
        const panel = await openBoardPanel(view, 101);
        const guard = navigationGuards[0];
        const title = panel.querySelector('input[name="title"]');
        title.value = 'First board navigation draft';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        const firstNavigation = guard('/projects', {source: 'programmatic'});
        await settle();
        assertTrue(panel.isConnected);
        assertEqual(navigateCalls.length, 0);
        const firstCall = boardContentPatches(fetchMock, 101)[0];
        firstPatch.resolve(successfulBoardPatch(101, JSON.parse(firstCall.options.body)));
        assertEqual(await firstNavigation, true);
        assertEqual(navigateCalls.length, 0);

        title.value = 'Failed board navigation draft';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        const secondNavigation = guard('/projects', {source: 'programmatic'});
        assertEqual(await secondNavigation, false);
        assertTrue(panel.isConnected);
        assertEqual(panel.querySelector('.project-task-close-failure').hidden, false);
        assertEqual(navigateCalls.length, 0);

        await confirmBoardDiscard(panel);
        assertEqual(navigateCalls.join(','), '/projects');
        assertEqual(panel.isConnected, false);
        assertEqual(boardContentPatches(fetchMock, 101).length, 2);
    } finally {
        firstPatch.resolve({status: 500});
        restore();
    }
}

export async function testBoardRefreshesPreservePageScrollAndFocusedCard() {
    const intervals = manualIntervals();
    const previousPageX = window.scrollX;
    const previousPageY = window.scrollY;
    const {view, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        return {status: 204};
    }, {project: '1'}, {
        setIntervalFn: intervals.setIntervalFn,
        clearIntervalFn: intervals.clearIntervalFn,
    });
    try {
        const tall = document.createElement('div');
        tall.style.height = '2000px';
        document.getElementById('test-fixture').prepend(tall);
        scrollBoard(view, 160);
        window.scrollTo(0, 120);
        const firstButton = view.querySelector(
            '.project-board-card[data-task-id="102"] .project-board-card-button',
        );
        firstButton.focus({preventScroll: true});
        const searchForm = view.querySelector('.projects-sidebar-search');
        const searchInput = searchForm.querySelector('.projects-sidebar-search-input');
        searchInput.value = 'ALP';
        searchInput.focus();
        const expectedPageY = window.scrollY;
        assertTrue(expectedPageY > 0);
        searchForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();

        const secondButton = view.querySelector(
            '.project-board-card[data-task-id="102"] .project-board-card-button',
        );
        assertTrue(secondButton !== firstButton, 'the refresh should rebuild the card');
        assertEqual(document.activeElement, searchInput,
            'a search should retain focus on its initiating control');
        assertEqual(window.scrollY, expectedPageY,
            'the loading-state DOM replacement should not move page scroll');
        assertEqual(view.querySelector('.project-board-columns').scrollLeft, 0,
            'a new search should still reset horizontal scroll');

        scrollBoard(view, 160);
        secondButton.focus({preventScroll: true});
        window.scrollTo(0, expectedPageY);
        toggleAutoRefresh(view, true);
        intervals.tick();
        await settle();
        const thirdButton = view.querySelector(
            '.project-board-card[data-task-id="102"] .project-board-card-button',
        );
        assertTrue(thirdButton !== secondButton);
        assertEqual(document.activeElement, thirdButton,
            'a silent auto-refresh should preserve the currently focused card');
        assertEqual(window.scrollY, expectedPageY);
        assertEqual(view.querySelector('.project-board-columns').scrollLeft, 160);
    } finally {
        restore();
        window.scrollTo(previousPageX, previousPageY);
    }
}

export async function testBoardTaskUrlsUseRouterSyncWhenProvided() {
    const syncCalls = [];
    const {view, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    }, {project: '1'}, {
        syncUrl: (path, options) => syncCalls.push({path, ...options}),
    });
    try {
        const panel = await openBoardPanel(view, 101);
        panel.querySelector('.project-task-close').click();
        await settle();
        assertEqual(JSON.stringify(syncCalls), JSON.stringify([
            {path: '/projects/board?project=1&task=101', replace: false},
            {path: '/projects/board?project=1', replace: true},
        ]), 'task open and close should update router-owned history state');
    } finally {
        restore();
    }
}

export async function testContentRefreshPreservesFocusedSidebarProjectLink() {
    const patchResponse = deferred();
    const sidebarResponse = deferred();
    let projectGets = 0;
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            projectGets++;
            return projectGets === 1 ? projectListResponse() : sidebarResponse.promise;
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const panel = await openBoardPanel(view, 101);
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        title.value = 'Refresh sidebar';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        await submitForm(form);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);

        const oldLink = [...view.querySelectorAll('.projects-sidebar-link')]
            .find((link) => link.textContent === 'Beta');
        assertTrue(oldLink !== undefined);
        oldLink.focus({preventScroll: true});
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(projectGets, 2, 'content success should refresh the sidebar');
        sidebarResponse.resolve(projectListResponse());
        await settle();

        const newLink = [...view.querySelectorAll('.projects-sidebar-link')]
            .find((link) => link.textContent === 'Beta');
        assertTrue(newLink !== undefined && newLink !== oldLink,
            'the sidebar refresh should replace the project link');
        assertEqual(document.activeElement, newLink,
            'content-save refresh should restore focus to the equivalent project link');
    } finally {
        patchResponse.resolve({status: 500});
        sidebarResponse.resolve(projectListResponse());
        restore();
    }
}

export async function testDirectCloseIsNewerThanPendingTaskSelection() {
    await withHistoryStub(async (history) => {
        const patchResponse = deferred();
        const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            const match = path.match(/^\/api\/projects\/tasks\/(\d+)$/);
            if (match !== null) {
                const taskId = Number(match[1]);
                return {status: 200, body: taskDetail({id: taskId})};
            }
            return {status: 204};
        });
        try {
            const panel = await openBoardPanel(view, 101);
            const form = panel.querySelector('.project-task-edit-form');
            const title = contentQuery(form, 'input[name="title"]');
            title.value = 'Close wins';
            title.dispatchEvent(new Event('input', {bubbles: true}));
            await submitForm(form);
            view.querySelector('.project-board-card[data-task-id="102"] .project-board-card-button').click();
            await settle();
            panel.querySelector('.project-task-close').click();

            patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
                boardContentPatches(fetchMock, 101)[0].options.body,
            )));
            await settle();
            await settle();

            assertEqual(view.querySelector('.project-task-panel'), null,
                'the latest direct Close should prevent the older task selection');
            assertEqual(boardTaskGets(fetchMock, 102).length, 0);
            assertEqual(view.querySelector('.project-board-layout').classList
                .contains('project-board-layout--panel-open'), false);
            assertEqual(history.replace.at(-1).url, '/projects/board?project=1',
                'the latest Close notification should still clear the task URL');
        } finally {
            patchResponse.resolve({status: 500});
            restore();
        }
    });
}

export async function testSearchAfterPendingTaskSwitchClearsAllPanelState() {
    await withHistoryStub(async (history) => {
        const patchResponse = deferred();
        const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            const match = path.match(/^\/api\/projects\/tasks\/(\d+)$/);
            if (match !== null) {
                const taskId = Number(match[1]);
                return {status: 200, body: taskDetail({id: taskId})};
            }
            return {status: 204};
        });
        try {
            const panel = await openBoardPanel(view, 101);
            const form = panel.querySelector('.project-task-edit-form');
            const title = contentQuery(form, 'input[name="title"]');
            title.value = 'Search wins';
            title.dispatchEvent(new Event('input', {bubbles: true}));
            await submitForm(form);
            view.querySelector('.project-board-card[data-task-id="102"] .project-board-card-button').click();
            await settle();
            const searchForm = view.querySelector('.projects-sidebar-search');
            searchForm.querySelector('.projects-sidebar-search-input').value = 'Beta';
            searchForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));

            patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
                boardContentPatches(fetchMock, 101)[0].options.body,
            )));
            await settle();
            await settle();

            assertEqual(view.querySelector('.project-task-panel'), null);
            assertEqual(boardTaskGets(fetchMock, 102).length, 0,
                'the newer search should cancel the older task switch');
            assertEqual(view.querySelector('.project-board-layout').classList
                .contains('project-board-layout--panel-open'), false,
                'search must clear the panel-open layout left by a suppressed notification');
            assertEqual(view.querySelectorAll('.project-board-card--active').length, 0,
                'search must clear the old active card');
            assertEqual(history.replace.at(-1).url, '/projects/board?project=1',
                'search must clear the old task URL');
        } finally {
            patchResponse.resolve({status: 500});
            restore();
        }
    });
}

export async function testSameTaskSelectionCancelsPendingClose() {
    await withHistoryStub(async (history) => {
        const patchResponse = deferred();
        const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            const match = path.match(/^\/api\/projects\/tasks\/(\d+)$/);
            if (match !== null) {
                const taskId = Number(match[1]);
                return {status: 200, body: taskDetail({id: taskId})};
            }
            return {status: 204};
        });
        try {
            const panel = await openBoardPanel(view, 101);
            const form = panel.querySelector('.project-task-edit-form');
            const title = contentQuery(form, 'input[name="title"]');
            title.value = 'Keep this task open';
            title.dispatchEvent(new Event('input', {bubbles: true}));
            await submitForm(form);
            view.querySelector('.project-board-card[data-task-id="102"] .project-board-card-button').click();
            await settle();
            const replacements = history.replace.length;

            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-button').click();
            patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
                boardContentPatches(fetchMock, 101)[0].options.body,
            )));
            await settle();
            await settle();

            assertTrue(panel.isConnected,
                'a newer selection of the same task should cancel its pending close');
            assertEqual(panel.querySelector('input[name="title"]').value, 'Keep this task open');
            assertEqual(boardTaskGets(fetchMock, 102).length, 0);
            assertTrue(view.querySelector('.project-board-layout').classList
                .contains('project-board-layout--panel-open'));
            assertTrue(view.querySelector(
                '.project-board-card[data-task-id="101"].project-board-card--active',
            ) !== null);
            assertEqual(history.replace.length, replacements,
                'the cancelled close must not clear or replace the task URL');
            assertEqual(history.push.at(-1).url, '/projects/board?project=1&task=101');
        } finally {
            patchResponse.resolve({status: 500});
            restore();
        }
    });
}

export async function testSuccessfulDeleteAllowsNewerTaskSelectionToFinish() {
    await withHistoryStub(async (history) => {
        const deleteResponse = deferred();
        const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
                return deleteResponse.promise;
            }
            const match = path.match(/^\/api\/projects\/tasks\/(\d+)$/);
            if (match !== null) {
                const taskId = Number(match[1]);
                return {
                    status: 200,
                    body: taskDetail({
                        id: taskId,
                        title: taskId === 101 ? 'Refine the board' : 'Write the tests',
                    }),
                };
            }
            return {status: 204};
        });
        try {
            const firstPanel = await openBoardPanel(view, 101);
            firstPanel.querySelector('.project-task-delete').click();
            const dialog = document.querySelector('.confirm-dialog');
            assertTrue(dialog !== null, 'deleting should ask for confirmation');
            dialog.querySelector('.button--primary').click();
            await settle();
            const deletes = fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
                && call.options.method === 'DELETE'
            ));
            assertEqual(deletes.length, 1);

            view.querySelector('.project-board-card[data-task-id="102"] .project-board-card-button').click();
            await settle();
            assertEqual(boardTaskGets(fetchMock, 102).length, 0,
                'the newer selection should wait for the pending DELETE');
            assertTrue(firstPanel.isConnected);

            deleteResponse.resolve({status: 204});
            await settle();
            await settle();

            const secondPanel = view.querySelector('.project-task-panel');
            assertTrue(secondPanel !== null && secondPanel !== firstPanel,
                'successful deletion must not cancel the newer task selection');
            assertEqual(secondPanel.querySelector('input[name="title"]').value, 'Write the tests');
            assertEqual(boardTaskGets(fetchMock, 102).length, 1);
            assertTrue(view.querySelector('.project-board-layout').classList
                .contains('project-board-layout--panel-open'));
            assertTrue(view.querySelector(
                '.project-board-card[data-task-id="102"].project-board-card--active',
            ) !== null);
            assertEqual(history.push.at(-1).url, '/projects/board?project=1&task=102');
        } finally {
            deleteResponse.resolve({status: 500});
            restore();
        }
    });
}

export async function testNewerDeleteInvalidatesOlderPendingTaskSelection() {
    await withHistoryStub(async (history) => {
        const patchResponse = deferred();
        const deleteResponse = deferred();
        const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
                return deleteResponse.promise;
            }
            const match = path.match(/^\/api\/projects\/tasks\/(\d+)$/);
            if (match !== null) {
                const taskId = Number(match[1]);
                return {
                    status: 200,
                    body: taskDetail({
                        id: taskId,
                        title: taskId === 101 ? 'Refine the board' : 'Write the tests',
                    }),
                };
            }
            return {status: 204};
        });
        try {
            const firstPanel = await openBoardPanel(view, 101);
            const form = firstPanel.querySelector('.project-task-edit-form');
            const title = contentQuery(form, 'input[name="title"]');
            title.value = 'Delete wins over the older selection';
            title.dispatchEvent(new Event('input', {bubbles: true}));
            await submitForm(form);
            assertEqual(boardContentPatches(fetchMock, 101).length, 1);

            view.querySelector('.project-board-card[data-task-id="102"] .project-board-card-button').click();
            await settle();
            assertEqual(boardTaskGets(fetchMock, 102).length, 0);

            firstPanel.querySelector('.project-task-delete').click();
            const dialog = document.querySelector('.confirm-dialog');
            assertTrue(dialog !== null);
            dialog.querySelector('.button--primary').click();
            await settle();
            assertEqual(fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
                && call.options.method === 'DELETE'
            )).length, 1);

            deleteResponse.resolve({status: 204});
            await settle();
            await settle();
            assertEqual(boardTaskGets(fetchMock, 102).length, 0,
                'the newer DELETE must invalidate the older task selection');
            assertEqual(view.querySelector('.project-task-panel'), null);
            assertTrue(!view.querySelector('.project-board-layout').classList
                .contains('project-board-layout--panel-open'));
            assertTrue(!history.push.some((entry) => entry.url.endsWith('task=102')));

            patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
                boardContentPatches(fetchMock, 101)[0].options.body,
            )));
            await settle();
            assertEqual(boardTaskGets(fetchMock, 102).length, 0,
                'the late PATCH must not revive the invalidated selection');
            assertEqual(view.querySelector('.project-task-panel'), null);
        } finally {
            patchResponse.resolve({status: 500});
            deleteResponse.resolve({status: 500});
            restore();
        }
    });
}

export async function testBoardNavigationStartedDuringDeleteSucceedsAfterTeardown() {
    const deleteResponse = deferred();
    const {view, navigationGuards, navigateCalls, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    }, {project: '1'}, {syncUrl: () => {}});
    try {
        const panel = await openBoardPanel(view, 101);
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
            'navigation started after DELETE begins must proceed after successful teardown');
        assertEqual(panel.isConnected, false);
        assertEqual(navigateCalls.length, 0, 'the router retains responsibility for approved navigation');
    } finally {
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testBoardOlderNavigationStaysCancelledByNewerDelete() {
    const patchResponse = deferred();
    const deleteResponse = deferred();
    const {view, fetchMock, navigationGuards, navigateCalls, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    }, {project: '1'}, {syncUrl: () => {}});
    try {
        const panel = await openBoardPanel(view, 101);
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        title.value = 'Older navigation must not beat DELETE';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        await submitForm(form);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);

        const navigation = navigationGuards[0]('/projects', {source: 'programmatic'});
        await settle();
        panel.querySelector('.project-task-delete').click();
        const dialog = document.querySelector('.confirm-dialog');
        assertTrue(dialog !== null);
        dialog.querySelector('.button--primary').click();
        await settle();

        deleteResponse.resolve({status: 204});
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        assertEqual(await navigation, false,
            'a newer DELETE must invalidate an older pending navigation');
        await settle();
        assertEqual(panel.isConnected, false);
        assertEqual(navigateCalls.length, 0);
    } finally {
        patchResponse.resolve({status: 500});
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testNewerDeleteCancelsOlderPendingDragMutation() {
    const patchResponse = deferred();
    const deleteResponse = deferred();
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    }, {project: '1'}, {syncUrl: () => {}});
    const statePosts = () => fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/projects/1/tasks/101/state'
        && call.options.method === 'POST'
    ));
    try {
        const panel = await openBoardPanel(view, 101);
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        title.value = 'DELETE wins over the older drag';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        await submitForm(form);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);

        const card = view.querySelector('.project-board-card[data-task-id="101"]');
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(card, doneColumn);
        await settle();
        assertEqual(statePosts().length, 0,
            'the older drag should wait for its content flush');

        panel.querySelector('.project-task-delete').click();
        const dialog = document.querySelector('.confirm-dialog');
        assertTrue(dialog !== null);
        dialog.querySelector('.button--primary').click();
        await settle();
        deleteResponse.resolve({status: 204});
        await settle();
        await settle();

        assertEqual(statePosts().length, 0,
            'successful DELETE must not release an older drag into a state POST');
        assertEqual(panel.isConnected, false);

        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(statePosts().length, 0,
            'the late content response must not revive the cancelled drag');
    } finally {
        patchResponse.resolve({status: 500});
        deleteResponse.resolve({status: 500});
        restore();
    }
}
