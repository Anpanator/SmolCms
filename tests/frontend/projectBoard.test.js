import {assertDeepEqual, assertEqual, assertFalse, assertTrue, settle} from './assert.js';
import {assertInertAttributes, assertNoMarkup, deferred, mockFetch, submitForm, testUser, useFetch, withHistoryStub} from './mocks.js';
import {createApiClient} from '../../public/js/api.js';
import {
    AUTO_REFRESH_STORAGE_KEY,
    createProjectBoardView,
} from '../../public/js/views/projectBoard.js';
import {normalizeBoardData, normalizeColumnPage} from '../../public/js/projects/board.js';
import {
    taskBoardColumn,
    taskBoardResponse,
    taskBoardTask,
    taskComment as boardComment,
    taskDecision as boardDecision,
    taskDetail as canonicalTaskDetail,
    taskProject,
    taskRelatedTask,
} from './fixtures/taskFixtures.js';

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

function openTaskActions(panel) {
    const trigger = panel.querySelector('.project-task-actions-trigger');
    assertTrue(trigger !== null, 'the task panel should have a Task actions trigger');
    if (trigger.getAttribute('aria-expanded') !== 'true') {
        trigger.click();
    }
    assertTrue(!panel.querySelector('.project-task-actions-menu').hidden,
        'the delete driver should open Task actions first');
}

function openProjectForm(panel) {
    const trigger = panel.querySelector('.project-task-project-add');
    assertTrue(trigger !== null, 'the Projects section should have an add trigger');
    if (trigger.getAttribute('aria-expanded') !== 'true') {
        trigger.click();
    }
    const form = panel.querySelector('.project-task-project-form');
    assertTrue(form !== null && !form.hidden, 'the project form should be revealed');
    return form;
}

function inputValue(control, value) {
    control.value = value;
    control.dispatchEvent(new Event('input', {bubbles: true}));
}

function keyDown(control, key) {
    control.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
}

function changeValue(control, value) {
    if (control.type === 'checkbox' || control.type === 'radio') {
        control.checked = value;
    } else {
        control.value = value;
    }
    control.dispatchEvent(new Event('change', {bubbles: true}));
}

function textLineCount(element) {
    const range = element.ownerDocument.createRange();
    range.selectNodeContents(element);
    return new Set([...range.getClientRects()].map((rect) => rect.top.toFixed(2))).size;
}

function assertNoBreak(element, label) {
    const style = element.ownerDocument.defaultView.getComputedStyle(element);
    assertEqual(style.whiteSpace, 'nowrap', `${label}: white-space`);
    assertEqual(style.overflowWrap, 'normal', `${label}: overflow-wrap`);
    assertEqual(style.wordBreak, 'normal', `${label}: word-break`);
}

function assertStateWrap(element, label) {
    const style = element.ownerDocument.defaultView.getComputedStyle(element);
    assertEqual(style.whiteSpace, 'normal', `${label}: white-space`);
    assertEqual(style.overflowWrap, 'anywhere', `${label}: overflow-wrap`);
    assertEqual(style.wordBreak, 'normal', `${label}: word-break`);
}

function assertSoleStateDisplay(row, stateId, stateName) {
    assertTrue(row !== null, 'the membership row should exist');
    const select = row.querySelector('.project-task-state-select');
    assertTrue(select !== null, 'the editable state select should exist');
    assertEqual(row.querySelectorAll('.project-task-state-select').length, 1);
    assertEqual(row.querySelector('.project-task-state-name'), null,
        'the duplicate read-only state badge must not be rendered');
    assertEqual(row.querySelector('.project-task-state-controls').children.length, 1);
    assertEqual(select.value, String(stateId));
    assertEqual(select.selectedOptions[0]?.textContent, stateName);
}

function card(id, title, projectIdValue, stateId) {
    return taskBoardTask({
        id,
        title,
        projectIdValue,
        stateId,
        priority: 5,
        created: '2026-12-01 10:00:00',
    });
}

function doneTasks(start, count) {
    return Array.from({length: count}, (_, index) => {
        const id = start + index;
        return card(id, `Done task ${id}`, `ALP-${id}`, 15);
    });
}

function rejectedTasks(start, count) {
    return Array.from({length: count}, (_, index) => {
        const id = start + index;
        return card(id, `Rejected task ${id}`, `ALP-${id}`, 16);
    });
}

const BOARD_STATES = [
    {id: 11, name: 'Refinement', kind: 'custom', position: 1},
    {id: 12, name: 'TODO', kind: 'todo', position: 2},
    {id: 15, name: 'Done', kind: 'done', position: 5},
    {id: 16, name: 'Rejected', kind: 'rejected', position: 6},
];

function boardResponse({
    done = doneTasks(201, 10),
    doneHasMore = true,
    rejected = rejectedTasks(301, 10),
    rejectedHasMore = true,
} = {}) {
    return taskBoardResponse({
        states: BOARD_STATES.map((state) => ({...state})),
        columns: [
            taskBoardColumn({
                state: {...BOARD_STATES[0]},
                tasks: [card(101, 'Refine the board', 'ALP-101', 11)],
            }),
            taskBoardColumn({
                state: {...BOARD_STATES[1]},
                tasks: [card(102, 'Write the tests', 'ALP-102', 12)],
            }),
            taskBoardColumn({
                state: {...BOARD_STATES[2]},
                tasks: done,
                total: done.length + (doneHasMore ? 1 : 0),
                hasMore: doneHasMore,
            }),
            taskBoardColumn({
                state: {...BOARD_STATES[3]},
                tasks: rejected,
                total: rejected.length + (rejectedHasMore ? 1 : 0),
                hasMore: rejectedHasMore,
            }),
        ],
    });
}

function boardTaskDetail(overrides = {}) {
    return canonicalTaskDetail({
        title: 'Refine the board',
        description: 'Make it usable.',
        priority: 6,
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-101',
            stateId: 11,
            stateName: 'Refinement',
            stateKind: 'custom',
            position: 1,
            states: [
                {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                {id: 15, name: 'Done', kind: 'done', position: 5},
            ],
        })],
        availableFields: [],
        fieldValues: {},
        dependencies: [],
        dependents: [],
        ...overrides,
    });
}

function successfulBoardPatch(taskId, body) {
    const detail = boardTaskDetail({
        id: taskId,
        title: body.title,
        description: body.description,
        priority: body.priority,
        revision: body.revision + 1,
    });
    detail.fieldValues = body.fieldValues;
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

async function mountBoard(handler, query = {project: '1'}, options = {}, settleTurns = 12) {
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
    await settle(settleTurns);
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

function mountMenuBoard(handler) {
    return mountBoard(handler, {project: '1'}, {}, 2);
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

function controllableAutoSaveClock() {
    const originalSetTimeout = window.setTimeout;
    const originalClearTimeout = window.clearTimeout;
    const nativeSetTimeout = originalSetTimeout.bind(window);
    const nativeClearTimeout = originalClearTimeout.bind(window);
    const originalNow = Date.now;
    let now = originalNow();
    let nextId = -1;
    const timers = new Map();
    window.setTimeout = (callback, delay = 0, ...args) => {
        const milliseconds = Number(delay) || 0;
        if (milliseconds < 250) {
            return nativeSetTimeout(callback, milliseconds, ...args);
        }
        const id = nextId--;
        timers.set(id, {callback, args, at: now + milliseconds});
        return id;
    };
    window.clearTimeout = (id) => {
        if (timers.has(id)) {
            timers.delete(id);
            return;
        }
        nativeClearTimeout(id);
    };
    Date.now = () => now;
    return {
        advance(milliseconds) {
            const target = now + milliseconds;
            while (true) {
                const due = [...timers.entries()]
                    .filter(([, timer]) => timer.at <= target)
                    .sort((left, right) => left[1].at - right[1].at || right[0] - left[0])[0];
                if (due === undefined) {
                    break;
                }
                const [id, timer] = due;
                now = timer.at;
                timers.delete(id);
                timer.callback(...timer.args);
            }
            now = target;
        },
        restore() {
            window.setTimeout = originalSetTimeout;
            window.clearTimeout = originalClearTimeout;
            Date.now = originalNow;
        },
    };
}

function afterNextPaint() {
    // Chromium's virtual-time --dump-dom mode does not service rAF reliably.
    // Two native rendering-task opportunities provide the equivalent layout
    // sampling point while MutationObserver records the intervening DOM work.
    return new Promise((resolve) => {
        setTimeout(() => setTimeout(resolve, 16), 16);
    });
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

function clearAutoRefreshStorage() {
    window.sessionStorage.removeItem(AUTO_REFRESH_STORAGE_KEY);
    window.localStorage.removeItem(AUTO_REFRESH_STORAGE_KEY);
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
            body.columns[1].tasks[0].hasUnresolvedDecision = true;
            body.columns[2].tasks[0].hasUnresolvedDecision = true;
            body.columns[2].tasks[1].hasUnresolvedDecision = false;
            return {status: 200, body};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: boardTaskDetail()};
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

        const secondColumnMarked = view.querySelector('.project-board-card[data-task-id="102"]');
        assertTrue(
            secondColumnMarked.querySelector('.project-board-card-decision') !== null,
            'cards in other columns with an unresolved decision should also be marked',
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
    clearAutoRefreshStorage();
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
        clearAutoRefreshStorage();
    }
}

export async function testAutoRefreshDoesNotReloadTheOpenTaskPanel() {
    clearAutoRefreshStorage();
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
            return {status: 200, body: boardTaskDetail()};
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
        clearAutoRefreshStorage();
    }
}

export async function testAutoRefreshRestoresScrollAndTheActiveCardWithoutReopeningThePanel() {
    clearAutoRefreshStorage();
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
            return {status: 200, body: boardTaskDetail()};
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
        clearAutoRefreshStorage();
    }
}

export async function testBoardRefreshesPreservePerColumnVerticalScroll() {
    clearAutoRefreshStorage();
    const intervals = manualIntervals();
    const columnStyle = document.createElement('style');
    columnStyle.textContent = '#test-fixture .project-board-column { max-height: 12rem; }';
    document.head.append(columnStyle);
    let boardTitle = 'Refine the board';
    const {view, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            const body = boardResponse({doneHasMore: false, rejectedHasMore: false});
            body.columns[0].tasks[0].title = boardTitle;
            return {status: 200, body};
        }
        if (path === '/api/projects/1/tasks/102/state' && options.method === 'POST') {
            return {status: 200, body: {}};
        }
        return {status: 204};
    }, {project: '1'}, {
        setIntervalFn: intervals.setIntervalFn,
        clearIntervalFn: intervals.clearIntervalFn,
    });
    try {
        const doneTaskList = view.querySelector(
            '.project-board-column[data-state-id="15"] .project-board-column-tasks',
        );
        const rejectedTaskList = view.querySelector(
            '.project-board-column[data-state-id="16"] .project-board-column-tasks',
        );
        const doneMax = doneTaskList.scrollHeight - doneTaskList.clientHeight;
        const rejectedMax = rejectedTaskList.scrollHeight - rejectedTaskList.clientHeight;
        assertTrue(doneMax > 48 && rejectedMax > 24,
            'the test columns should overflow vertically enough to scroll');
        doneTaskList.scrollTop = 48;
        rejectedTaskList.scrollTop = 24;
        assertEqual(doneTaskList.scrollTop, 48);
        assertEqual(rejectedTaskList.scrollTop, 24);

        toggleAutoRefresh(view, true);
        boardTitle = 'Refined elsewhere';
        intervals.tick();
        await settle();

        const refreshedDone = view.querySelector(
            '.project-board-column[data-state-id="15"] .project-board-column-tasks',
        );
        const refreshedRejected = view.querySelector(
            '.project-board-column[data-state-id="16"] .project-board-column-tasks',
        );
        assertTrue(refreshedDone !== doneTaskList, 'auto-refresh should rebuild the Done column');
        assertEqual(refreshedDone.scrollTop, 48,
            'auto-refresh should restore the Done column vertical scroll');
        assertEqual(refreshedRejected.scrollTop, 24,
            'auto-refresh should restore the Rejected column vertical scroll');
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Refined elsewhere',
            'auto-refresh should still apply refreshed board content',
        );

        dragCardToColumn(
            view.querySelector('.project-board-card[data-task-id="102"]'),
            view.querySelector('.project-board-column[data-state-id="15"]'),
        );
        await settle();
        const reloadedDone = view.querySelector(
            '.project-board-column[data-state-id="15"] .project-board-column-tasks',
        );
        const reloadedRejected = view.querySelector(
            '.project-board-column[data-state-id="16"] .project-board-column-tasks',
        );
        assertTrue(reloadedDone !== refreshedDone, 'a manual board reload should rebuild the Done column');
        assertEqual(reloadedDone.scrollTop, 48,
            'a manual board reload should restore the Done column vertical scroll');
        assertEqual(reloadedRejected.scrollTop, 24,
            'a manual board reload should restore the Rejected column vertical scroll');

        const search = view.querySelector('.projects-sidebar-search-input');
        search.value = 'ALP';
        await submitForm(view.querySelector('.projects-sidebar-search'));
        assertEqual(
            view.querySelector('.project-board-column[data-state-id="15"] .project-board-column-tasks').scrollTop,
            0,
            'changing the search should reset per-column vertical scroll',
        );
        assertEqual(
            view.querySelector('.project-board-column[data-state-id="16"] .project-board-column-tasks').scrollTop,
            0,
            'changing the search should reset every column vertical scroll',
        );
    } finally {
        restore();
        columnStyle.remove();
        clearAutoRefreshStorage();
    }
}

export async function testAutoRefreshPersistsAcrossUpgradeRequiredReload() {
    clearAutoRefreshStorage();
    const intervals = manualIntervals();
    let reloads = 0;
    let boardLoads = 0;
    let upgradeRequired = false;
    const handler = (url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            if (upgradeRequired) {
                return {status: 426, body: null};
            }
            boardLoads++;
            const body = boardResponse();
            body.columns[0].tasks[0].title = `Board load ${boardLoads}`;
            return {status: 200, body};
        }
        return {status: 204};
    };
    let first = null;
    let second = null;
    try {
        first = await mountBoard(handler, {project: '1'}, {
            api: createApiClient({reload: () => { reloads++; }}),
            setIntervalFn: intervals.setIntervalFn,
            clearIntervalFn: intervals.clearIntervalFn,
        });
        const toggle = first.view.querySelector('.projects-sidebar-auto-refresh-toggle');
        assertEqual(toggle.checked, false, 'a fresh browser session starts with auto-refresh off');
        toggleAutoRefresh(first.view, true);
        assertEqual(
            window.sessionStorage.getItem(AUTO_REFRESH_STORAGE_KEY),
            '1',
            'enabling auto-refresh should persist in sessionStorage',
        );
        assertEqual(
            window.localStorage.getItem(AUTO_REFRESH_STORAGE_KEY),
            null,
            'auto-refresh must not persist in localStorage',
        );

        upgradeRequired = true;
        intervals.tick();
        await settle();

        assertEqual(reloads, 1, 'the deployment upgrade response should request a reload');
        assertEqual(
            window.sessionStorage.getItem(AUTO_REFRESH_STORAGE_KEY),
            '1',
            'the upgrade reload should keep the auto-refresh preference active',
        );

        first.restore();
        first = null;
        upgradeRequired = false;
        const nextIntervals = manualIntervals();
        second = await mountBoard(handler, {project: '1'}, {
            api: createApiClient({reload: () => { reloads++; }}),
            setIntervalFn: nextIntervals.setIntervalFn,
            clearIntervalFn: nextIntervals.clearIntervalFn,
        });

        const restoredToggle = second.view.querySelector('.projects-sidebar-auto-refresh-toggle');
        assertEqual(restoredToggle.checked, true, 'the reloaded board should restore auto-refresh');
        assertEqual(nextIntervals.entries.size, 1, 'the reloaded board should restart its auto-refresh timer');
        const loadsBeforeTick = boardCalls(second.fetchMock).length;
        nextIntervals.tick();
        await settle();
        assertEqual(
            boardCalls(second.fetchMock).length,
            loadsBeforeTick + 1,
            'restored auto-refresh should keep reloading the board',
        );
        assertEqual(
            second.view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            `Board load ${boardLoads}`,
            'the restored timer should apply the refreshed board content',
        );
    } finally {
        first?.restore();
        second?.restore();
        clearAutoRefreshStorage();
    }
}

export async function testAutoRefreshPreferenceIsSessionScopedAndClearsWhenDisabled() {
    clearAutoRefreshStorage();
    const handler = (url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        return {status: 204};
    };
    let mounted = null;
    const mount = async () => {
        const intervals = manualIntervals();
        mounted = {
            intervals,
            ...await mountBoard(handler, {project: '1'}, {
                setIntervalFn: intervals.setIntervalFn,
                clearIntervalFn: intervals.clearIntervalFn,
            }),
        };
        return mounted;
    };
    try {
        let board = await mount();
        assertEqual(
            board.view.querySelector('.projects-sidebar-auto-refresh-toggle').checked,
            false,
            'auto-refresh should be inactive by default',
        );
        assertEqual(board.intervals.entries.size, 0, 'no auto-refresh timer should start by default');
        assertEqual(window.sessionStorage.getItem(AUTO_REFRESH_STORAGE_KEY), null);
        assertEqual(window.localStorage.getItem(AUTO_REFRESH_STORAGE_KEY), null);

        toggleAutoRefresh(board.view, true);
        assertEqual(window.sessionStorage.getItem(AUTO_REFRESH_STORAGE_KEY), '1');
        assertEqual(window.localStorage.getItem(AUTO_REFRESH_STORAGE_KEY), null);
        assertEqual(board.intervals.entries.size, 1);
        const loadsBeforeTick = boardCalls(board.fetchMock).length;

        toggleAutoRefresh(board.view, false);
        assertEqual(
            window.sessionStorage.getItem(AUTO_REFRESH_STORAGE_KEY),
            null,
            'turning auto-refresh off should clear the session preference',
        );
        assertEqual(board.intervals.entries.size, 0);
        board.intervals.tick();
        await settle();
        assertEqual(boardCalls(board.fetchMock).length, loadsBeforeTick, 'disabled auto-refresh stays idle');

        board.restore();
        board = await mount();
        assertEqual(
            board.view.querySelector('.projects-sidebar-auto-refresh-toggle').checked,
            false,
            'a disabled preference should not restore once turned off',
        );
        assertEqual(board.intervals.entries.size, 0);

        toggleAutoRefresh(board.view, true);
        assertEqual(window.sessionStorage.getItem(AUTO_REFRESH_STORAGE_KEY), '1');
        board.restore();
        board = await mount();
        assertEqual(
            board.view.querySelector('.projects-sidebar-auto-refresh-toggle').checked,
            true,
            'an enabled preference should restore when the board mounts again in the same window session',
        );
        assertEqual(board.intervals.entries.size, 1);

        board.restore();
        window.sessionStorage.clear();
        board = await mount();
        assertEqual(
            board.view.querySelector('.projects-sidebar-auto-refresh-toggle').checked,
            false,
            'auto-refresh should reset when the browser window session ends',
        );
        assertEqual(board.intervals.entries.size, 0);
    } finally {
        mounted?.restore();
        clearAutoRefreshStorage();
    }
}

export async function testAutoRefreshHandlesUnavailableAndCorruptStorage() {
    clearAutoRefreshStorage();
    const handler = (url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        return {status: 204};
    };
    let first = null;
    let second = null;
    try {
        window.sessionStorage.setItem(AUTO_REFRESH_STORAGE_KEY, '{corrupt');
        const firstIntervals = manualIntervals();
        first = await mountBoard(handler, {project: '1'}, {
            setIntervalFn: firstIntervals.setIntervalFn,
            clearIntervalFn: firstIntervals.clearIntervalFn,
        });
        assertEqual(
            first.view.querySelector('.projects-sidebar-auto-refresh-toggle').checked,
            false,
            'corrupt storage should fall back to inactive',
        );
        assertEqual(firstIntervals.entries.size, 0, 'corrupt storage should not start a timer');
        toggleAutoRefresh(first.view, true);
        assertEqual(
            window.sessionStorage.getItem(AUTO_REFRESH_STORAGE_KEY),
            '1',
            'enabling auto-refresh should replace corrupt storage',
        );
        assertEqual(firstIntervals.entries.size, 1);
        first.restore();
        first = null;

        const unavailableStorage = {
            getItem() {
                throw new Error('storage unavailable');
            },
            setItem() {
                throw new Error('storage unavailable');
            },
            removeItem() {
                throw new Error('storage unavailable');
            },
        };
        const secondIntervals = manualIntervals();
        second = await mountBoard(handler, {project: '1'}, {
            storage: unavailableStorage,
            setIntervalFn: secondIntervals.setIntervalFn,
            clearIntervalFn: secondIntervals.clearIntervalFn,
        });
        assertEqual(
            second.view.querySelector('.projects-sidebar-auto-refresh-toggle').checked,
            false,
            'unavailable storage should fall back to inactive without failing',
        );
        assertEqual(secondIntervals.entries.size, 0);
        toggleAutoRefresh(second.view, true);
        assertEqual(
            secondIntervals.entries.size,
            1,
            'auto-refresh should still enable when storage throws',
        );
        toggleAutoRefresh(second.view, false);
        assertEqual(
            secondIntervals.entries.size,
            0,
            'auto-refresh should still disable when storage throws',
        );
    } finally {
        first?.restore();
        second?.restore();
        clearAutoRefreshStorage();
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
            return {status: 200, body: boardTaskDetail()};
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
            return {status: 200, body: boardTaskDetail()};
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
            return {status: 200, body: boardTaskDetail()};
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

export async function testContentAutoSaveKeepsLastGoodBoardMountedDuringAuthoritativeRefresh() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const boardRefreshResponse = deferred();
    const previousPageX = window.scrollX;
    const previousPageY = window.scrollY;
    const urlCalls = [];
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    let observer = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets <= 2
                    ? {status: 200, body: boardResponse()}
                    : boardRefreshResponse.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {
                    status: 200,
                    body: boardTaskDetail({
                        dependencies: [taskRelatedTask({
                            id: 102,
                            title: 'Existing blocker',
                            projects: [taskProject({
                                projectId: 1,
                                projectName: 'Alpha',
                                slug: 'alpha',
                                projectIdValue: 'ALP-102',
                                stateId: 12,
                                stateName: 'WIP',
                                stateKind: 'wip',
                                position: 2,
                            })],
                        })],
                    }),
                };
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        }, {project: '1'}, {
            syncUrl: (path, options) => urlCalls.push({path, ...options}),
        });
        const {view, fetchMock} = mounted;
        const search = view.querySelector('.projects-sidebar-search-input');
        search.value = 'ALP';
        await submitForm(view.querySelector('.projects-sidebar-search'));
        const panel = await openBoardPanel(view, 101);
        const dependencyBadge = panel.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-state',
        );
        assertEqual(dependencyBadge.textContent, 'WIP');
        assertEqual(dependencyBadge.getAttribute('aria-label'), 'Dependency state for ALP-102: WIP');
        const dependencyRow = dependencyBadge.closest('tr');
        const dependencyLink = dependencyRow.querySelector('.project-task-dependency-link');
        assertEqual(textLineCount(dependencyLink), 1,
            'the dependency Project ID must stay on one line during board refreshes');
        assertNoBreak(dependencyLink, 'board-refreshed dependency link');
        assertNoBreak(dependencyLink.closest('td'), 'board-refreshed Project ID cell');
        assertStateWrap(dependencyBadge, 'board-refreshed state badge');
        assertEqual(textLineCount(dependencyBadge), 1,
            'the board-refreshed state badge must stay on one line');
        const dependencyAction = dependencyRow.querySelector('.project-task-dependency-actions .button');
        assertNoBreak(dependencyAction, 'board-refreshed dependency action');
        assertEqual(textLineCount(dependencyAction), 1,
            'the board-refreshed action must stay on one line');
        const linkStyle = getComputedStyle(dependencyLink);
        assertTrue(Math.abs(dependencyLink.getBoundingClientRect().height
            - Number.parseFloat(linkStyle.lineHeight)) <= 2.5,
        'the board-refreshed Project ID height must equal one line');
        assertEqual(dependencyRow.children.length, 5);
        assertTrue(dependencyBadge.parentElement === dependencyRow.children[3],
            'the existing badge must occupy the fourth state cell');
        assertEqual(dependencyRow.children[2].querySelector('.project-task-dependency-state'), null,
            'the existing badge must not remain above the title');
        const columns = view.querySelector('.project-board-columns');
        const originalCard = view.querySelector('.project-board-card[data-task-id="101"]');
        const originalColumn = originalCard.closest('.project-board-column');
        const initialCardCount = columns.querySelectorAll('.project-board-card').length;
        const initialLayout = {
            width: columns.getBoundingClientRect().width,
            height: columns.getBoundingClientRect().height,
        };
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        const sectionSelectors = [
            '.project-task-edit-form',
            '.project-task-projects',
            '.project-task-dependency-section',
            '.project-task-title-section',
            '.project-task-description-section',
            '.project-task-comment-section',
        ];
        const sectionIdentities = sectionSelectors.map((selector) => panel.querySelector(selector));
        const commentInput = panel.querySelector('.project-task-comment-form textarea[name="body"]');
        commentInput.value = 'Unsent comment during board refresh';
        panel.querySelector('.project-task-dependency-add').click();
        const dependencyForm = panel.querySelector('.project-task-dependency-form');
        const draftStateBadge = dependencyForm.closest('tr').querySelector('.project-task-dependency-state');
        assertEqual(draftStateBadge.textContent, '—');
        assertEqual(draftStateBadge.getAttribute('aria-label'), 'Dependency state unavailable until saved');
        const draftRow = dependencyForm.closest('tr');
        const draftProject = draftRow.querySelector('.project-task-dependency-draft-project span');
        const draftRelation = draftRow.querySelector('.project-task-dependency-relation-select');
        const draftCancel = draftRow.querySelector('.project-task-dependency-cancel');
        assertTrue(draftRow.children[2].contains(draftCancel),
            'draft cancel must be inside the title cell');
        assertEqual(draftRow.children[4].querySelector('.project-task-dependency-cancel'), null,
            'draft cancel must not remain in the action cell');
        assertNoBreak(draftCancel, 'board-refreshed draft cancel');
        assertEqual(textLineCount(draftCancel), 1,
            'draft cancel must stay on one line');
        assertStateWrap(draftStateBadge, 'board-refreshed draft placeholder');
        assertNoBreak(draftProject, 'board-refreshed draft Project ID');
        assertNoBreak(draftRelation, 'board-refreshed draft relation');
        assertEqual(textLineCount(draftStateBadge), 1,
            'the draft placeholder must stay on one line');
        assertEqual(textLineCount(draftProject), 1,
            'the draft Project ID placeholder must stay on one line');
        assertEqual(draftRow.children.length, 5);
        assertTrue(draftStateBadge.parentElement === draftRow.children[3],
            'the draft placeholder must occupy the fourth state cell');
        assertTrue(draftRow.children[2].contains(dependencyForm),
            'the draft autocomplete must remain in the third title cell');
        const dependencyInput = dependencyForm.querySelector('input[name="taskId"]');
        dependencyInput.value = '103';
        const relation = dependencyForm.closest('tr').querySelector('.project-task-dependency-relation-select');
        relation.value = 'blocks';
        const projectInput = openProjectForm(panel).querySelector('input[name="projectId"]');
        projectInput.value = 'Unsaved project query';
        const urlCallCount = urlCalls.length;

        title.value = 'Saved automatic title';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        title.focus({preventScroll: true});
        title.setSelectionRange(1, 5);
        clock.advance(5000);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1,
            'the controlled five-second boundary should start one real automatic PATCH');
        assertEqual(boardGets, 2, 'the board refresh must wait for the deferred PATCH');
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');

        const mutations = [];
        const describeNode = (node) => {
            if (!(node instanceof Element)) {
                return node.nodeName;
            }
            const className = typeof node.className === 'string' ? node.className : '';
            return `${node.tagName.toLowerCase()}${className === '' ? '' : `.${className.trim().replace(/\s+/g, '.')}`}`;
        };
        observer = new MutationObserver((records) => {
            for (const record of records) {
                mutations.push({
                    type: record.type,
                    target: describeNode(record.target),
                    added: [...record.addedNodes].map(describeNode),
                    removed: [...record.removedNodes].map(describeNode),
                });
            }
        });
        observer.observe(columns, {
            subtree: true,
            childList: true,
            attributes: true,
            attributeFilter: ['class', 'aria-current'],
        });
        const patchCall = boardContentPatches(fetchMock, 101)[0];
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(patchCall.options.body)));
        await settle();

        const patchIndex = fetchMock.calls.indexOf(patchCall);
        const refreshCalls = fetchMock.calls.slice(patchIndex + 1);
        const requestOrder = refreshCalls.map((call) => `${call.options.method ?? 'GET'} ${call.url}`);
        assertEqual(JSON.stringify(requestOrder), JSON.stringify([
            'GET /api/projects/1/board?doneLimit=10&doneOffset=0&q=ALP',
        ]), 'content success should start exactly the full filtered board refresh in final-path order');
        assertFalse(refreshCalls.some((call) => {
            const path = new URL(call.url, 'http://localhost').pathname;
            return path === '/api/projects/tasks/101' || path === '/api/projects/tasks/101/comments';
        }), 'content success must not issue a task-detail or comments GET');

        await afterNextPaint();
        const visibleCards = [...columns.querySelectorAll('.project-board-card')]
            .filter((card) => card.isConnected && card.getClientRects().length > 0);
        const paint = {
            status: columns.querySelector('.project-board-status')?.textContent ?? null,
            cardCount: columns.querySelectorAll('.project-board-card').length,
            visibleCardCount: visibleCards.length,
            originalCardConnected: originalCard.isConnected,
            originalColumnConnected: originalColumn.isConnected,
            width: columns.getBoundingClientRect().width,
            height: columns.getBoundingClientRect().height,
        };
        const evidence = {requestOrder, initialLayout, paint, mutations: mutations.slice(0, 16)};
        assertTrue(
            paint.status === null
                && paint.cardCount === initialCardCount
                && paint.visibleCardCount === initialCardCount
                && paint.originalCardConnected
                && paint.originalColumnConnected,
            `the held content refresh must not paint a placeholder/blank or disconnect last-good cards: ${JSON.stringify(evidence)}`,
        );

        title.value = 'Newer draft while authoritative refresh is pending';
        title.dispatchEvent(new Event('input', {bubbles: true}));
        title.focus({preventScroll: true});
        title.setSelectionRange(3, 8);
        const refreshed = boardResponse({
            done: doneTasks(401, 3),
            doneHasMore: false,
            rejected: [],
            rejectedHasMore: true,
        });
        refreshed.columns[0].tasks = [];
        refreshed.columns[0].total = 0;
        refreshed.columns[1].tasks = [
            {...card(101, 'Saved automatic title', 'ALP-101', 12), priority: 1, hasUnresolvedDecision: true},
            {...card(103, 'Added by authoritative refresh', 'ALP-103', 12), priority: 10},
        ];
        refreshed.columns[1].total = 2;
        boardRefreshResponse.resolve({status: 200, body: refreshed});
        await settle();

        const refinement = view.querySelector('.project-board-column[data-state-id="11"]');
        const todo = view.querySelector('.project-board-column[data-state-id="12"]');
        const done = view.querySelector('.project-board-column[data-state-id="15"]');
        const rejected = view.querySelector('.project-board-column[data-state-id="16"]');
        assertEqual(refinement.querySelector('.project-board-empty')?.textContent, 'No tasks.',
            'the authoritative response must remove a card from its old column and render the empty state');
        assertEqual(
            [...todo.querySelectorAll('.project-board-card')].map((card) => card.getAttribute('data-task-id')).join(','),
            '101,103',
            'the response must apply the state move, priority order, and addition rather than only patching old properties',
        );
        assertEqual(view.querySelector('.project-board-card[data-task-id="102"]'), null,
            'a card omitted by the filtered authoritative response must be removed');
        const active = todo.querySelector('.project-board-card[data-task-id="101"]');
        assertEqual(active.querySelector('.project-board-card-title').textContent, 'Saved automatic title');
        assertTrue(active.classList.contains('project-board-card--active'));
        assertEqual(active.getAttribute('aria-current'), 'true');
        assertTrue(active.querySelector('.project-board-card-decision') !== null,
            'changed card metadata must come from the authoritative response');
        assertEqual(done.querySelector('.project-board-column-count').textContent, '3');
        assertEqual(done.querySelector('.project-board-show-more'), null,
            'Done pagination metadata must be refreshed');
        assertEqual(rejected.querySelector('.project-board-column-count').textContent, '0');
        assertTrue(rejected.querySelector('.project-board-empty') !== null);
        assertTrue(rejected.querySelector('.project-board-show-more') !== null,
            'Rejected pagination metadata must be refreshed independently');
        assertEqual(
            [...view.querySelectorAll('.projects-sidebar-link')].map((link) => link.textContent).join(','),
            'Alpha,Beta,Gamma',
            'content refreshes must leave the sidebar project list untouched',
        );

        assertEqual(boardGets, 3, 'exactly one content board refresh should occur');
        assertEqual(projectGets, 1, 'content refreshes must not reload the sidebar projects');
        assertEqual(boardContentPatches(fetchMock, 101).length, 1,
            'the newer draft must remain queued rather than becoming another request during this test');
        assertEqual(boardTaskGets(fetchMock, 101).length, 1,
            'the whole content refresh must not reload task detail');
        assertEqual(fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/comments'
            && (call.options.method ?? 'GET') === 'GET'
        )).length, 1, 'the whole content refresh must not reload comments');
        sectionSelectors.forEach((selector, index) => {
            assertTrue(panel.querySelector(selector) === sectionIdentities[index],
                `${selector} must retain its identity throughout content refresh`);
        });
        assertEqual(title.value, 'Newer draft while authoritative refresh is pending');
        assertEqual(document.activeElement, title, 'late board renders must not restore stale panel focus');
        assertEqual(title.selectionStart, 3);
        assertEqual(title.selectionEnd, 8);
        assertEqual(commentInput.value, 'Unsent comment during board refresh');
        assertTrue(panel.querySelector('.project-task-dependency-form') === dependencyForm);
        assertTrue(panel.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-state',
        ) === dependencyBadge, 'board refreshes must not rerender the existing state badge');
        assertEqual(dependencyBadge.textContent, 'WIP');
        assertEqual(textLineCount(dependencyLink), 1,
            'authoritative refreshes must preserve the one-line Project ID');
        assertNoBreak(dependencyLink, 'authoritatively refreshed dependency link');
        assertStateWrap(dependencyBadge, 'authoritatively refreshed state badge');
        assertTrue(dependencyForm.closest('tr').querySelector('.project-task-dependency-state') === draftStateBadge,
            'board refreshes must not rerender the draft placeholder');
        assertEqual(draftStateBadge.textContent, '—');
        assertStateWrap(draftStateBadge, 'authoritatively refreshed draft placeholder');
        assertEqual(textLineCount(draftStateBadge), 1,
            'authoritative refreshes must preserve the one-line draft placeholder');
        assertTrue(dependencyForm.querySelector('.project-task-dependency-cancel') === draftCancel,
            'authoritative refreshes must preserve draft cancel identity and title placement');
        assertTrue(dependencyForm.contains(draftCancel),
            'authoritative refreshes must keep draft cancel inside the title form');
        assertEqual(dependencyInput.value, '103');
        assertEqual(relation.value, 'blocks');
        assertEqual(projectInput.value, 'Unsaved project query');
        assertEqual(urlCalls.length, urlCallCount, 'content refresh must not change the task URL');
        assertEqual(urlCalls.at(-1)?.path, '/projects/board?project=1&task=101');
    } finally {
        observer?.disconnect();
        patchResponse.resolve({status: 500});
        boardRefreshResponse.resolve({status: 200, body: boardResponse()});
        await settle();
        mounted?.restore();
        clock.restore();
        window.scrollTo(previousPageX, previousPageY);
    }
}

export async function testContentRefreshKeepsTaskActionsMenuOpenAndFocused() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const boardRefresh = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountMenuBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets === 1 ? {status: 200, body: boardResponse()} : boardRefresh.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101, 2);
        const header = panel.querySelector('.project-task-panel-header');
        const trigger = panel.querySelector('.project-task-actions-trigger');
        const menu = panel.querySelector('.project-task-actions-menu');
        const item = panel.querySelector('.project-task-delete');
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        const commentInput = panel.querySelector('.project-task-comment-input');
        const originalCard = view.querySelector('.project-board-card[data-task-id="101"]');
        commentInput.value = 'Unsent comment with menu open';
        inputValue(title, 'Saved with menu open');
        trigger.focus({preventScroll: true});
        keyDown(trigger, 'ArrowDown');
        assertEqual(document.activeElement, item);
        assertEqual(boardContentPatches(fetchMock, 101).length, 0,
            'opening the menu must not flush content');

        clock.advance(5000);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle(2);
        assertEqual(boardGets, 2);
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');
        assertTrue(originalCard.isConnected,
            'SMC-133 last-good board content must remain mounted during the delayed refresh');
        assertTrue(!menu.hidden, 'PATCH success must not close the header menu');
        assertEqual(document.activeElement, item, 'PATCH success must not move menu focus');
        assertTrue(panel.querySelector('.project-task-panel-header') === header);
        assertTrue(panel.querySelector('.project-task-actions-trigger') === trigger);
        assertTrue(panel.querySelector('.project-task-actions-menu') === menu);
        assertTrue(panel.querySelector('.project-task-delete') === item);
        assertTrue(panel.querySelector('.project-task-edit-form') === form);

        inputValue(title, 'Newer draft during delayed board refresh');
        item.focus({preventScroll: true});
        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Authoritative title with menu open';
        boardRefresh.resolve({status: 200, body: refreshed});
        await settle(2);

        assertEqual(view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Authoritative title with menu open',
            'the delayed authoritative board response must still be applied');
        assertTrue(!menu.hidden, 'the authoritative board refresh must not close the menu');
        assertEqual(trigger.getAttribute('aria-expanded'), 'true');
        assertEqual(document.activeElement, item, 'the authoritative refresh must not move menu focus');
        assertTrue(panel.querySelector('.project-task-panel-header') === header,
            'the refresh must not rebuild the header');
        assertTrue(panel.querySelector('.project-task-actions-menu') === menu,
            'the refresh must not rebuild the popup');
        assertTrue(panel.querySelector('.project-task-edit-form') === form,
            'the refresh must not rerender the content form');
        assertEqual(title.value, 'Newer draft during delayed board refresh');
        assertEqual(commentInput.value, 'Unsent comment with menu open');
        assertEqual(boardContentPatches(fetchMock, 101).length, 1,
            'the newer draft must remain queued without a menu-induced flush');
        assertEqual(boardTaskGets(fetchMock, 101).length, 1,
            'the refresh must not reload task detail');
        assertEqual(fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/comments'
            && (call.options.method ?? 'GET') === 'GET'
        )).length, 1, 'the refresh must not reload comments');
    } finally {
        patchResponse.resolve({status: 500});
        boardRefresh.resolve({status: 200, body: boardResponse()});
        await settle(2);
        mounted?.restore();
        clock.restore();
    }
}

export async function testContentRefreshPreservesNewestScrollFocusAndEveryComposerDraft() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const boardRefresh = deferred();
    const previousPageX = window.scrollX;
    const previousPageY = window.scrollY;
    const urlCalls = [];
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    let tall = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const parsed = new URL(url, 'http://localhost');
            const path = parsed.pathname;
            if (path === '/api/projects' && parsed.searchParams.has('q')) {
                return {status: 200, body: {owned: [], assigned: []}};
            }
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : boardRefresh.promise;
            }
            if (path === '/api/projects/tasks/suggest') {
                return {status: 200, body: {tasks: []}};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {
                    status: 200,
                    body: {comments: [
                        boardComment(),
                        boardComment({
                            id: 202,
                            canEdit: false,
                            canDelete: false,
                            decision: boardDecision(),
                        }),
                    ]},
                };
            }
            return {status: 204};
        }, {project: '1'}, {
            syncUrl: (path, options) => urlCalls.push({path, ...options}),
        });
        const {view, fetchMock} = mounted;
        tall = document.createElement('div');
        tall.style.height = '2000px';
        document.getElementById('test-fixture').prepend(tall);
        const columns = scrollBoard(view, 160);
        const panel = await openBoardPanel(view, 101);
        columns.scrollLeft = 160;
        panel.style.maxHeight = '160px';
        panel.style.overflowY = 'auto';

        const sectionSelectors = [
            '.project-task-edit-form',
            '.project-task-projects',
            '.project-task-dependency-section',
            '.project-task-title-section',
            '.project-task-description-section',
            '.project-task-comment-section',
        ];
        const sectionIdentities = sectionSelectors.map((selector) => panel.querySelector(selector));
        const commentSection = panel.querySelector('.project-task-comment-section');
        const commentInput = commentSection.querySelector('.project-task-comment-form textarea[name="body"]');
        commentInput.value = 'Unsent comment body';
        const decisionToggle = commentSection.querySelector('.project-task-decision-toggle');
        changeValue(decisionToggle, true);
        const optionsType = commentSection.querySelector('#project-task-comment-decision-options');
        changeValue(optionsType, true);
        commentSection.querySelector('.project-task-decision-option-add').click();
        const optionRows = [...commentSection.querySelectorAll('.project-task-decision-option-row')];
        optionRows[0].querySelector('.project-task-decision-option-label').value = 'Draft label one';
        optionRows[0].querySelector('.project-task-decision-option-text').value = 'Draft text one';
        optionRows[1].querySelector('.project-task-decision-option-label').value = 'Draft label two';
        optionRows[1].querySelector('.project-task-decision-option-text').value = 'Draft text two';

        panel.querySelector('.project-task-comment[data-comment-id="201"] .project-task-comment-edit').click();
        const editInput = panel.querySelector('.project-task-comment-edit-body');
        editInput.value = 'Unsent comment edit';
        const customReveal = panel.querySelector(
            '.project-task-comment[data-comment-id="202"] .project-task-decision-custom-choose',
        );
        customReveal.click();
        const customInput = panel.querySelector(
            '.project-task-comment[data-comment-id="202"] .project-task-decision-custom-input',
        );
        customInput.value = 'Unsent custom decision';

        panel.querySelector('.project-task-dependency-add').click();
        const dependencyForm = panel.querySelector('.project-task-dependency-form');
        const dependencyInput = dependencyForm.querySelector('input[name="taskId"]');
        const relation = dependencyForm.closest('tr').querySelector('.project-task-dependency-relation-select');
        changeValue(relation, 'blocks');
        inputValue(dependencyInput, 'draft query');
        clock.advance(250);
        await settle();
        const projectInput = openProjectForm(panel).querySelector('input[name="projectId"]');
        inputValue(projectInput, 'project draft');
        clock.advance(250);
        await settle();

        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        const description = contentQuery(form, 'textarea[name="description"]');
        inputValue(title, 'Saved core title');
        title.focus({preventScroll: true});
        title.setSelectionRange(1, 5);
        panel.scrollTop = 90;
        columns.scrollLeft = 160;
        window.scrollTo(0, 120);
        const initialScroll = {panel: panel.scrollTop, board: columns.scrollLeft, page: window.scrollY};
        assertTrue(initialScroll.panel > 0 && initialScroll.board > 0 && initialScroll.page > 0,
            'the integration test must use real panel, board, and page scroll positions');
        const urlCallCount = urlCalls.length;
        clock.advance(5000);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);
        const originalCard = view.querySelector('.project-board-card[data-task-id="101"]');
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(boardGets, 2);
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');
        assertTrue(originalCard.isConnected,
            'the last-good board must remain mounted while the authoritative response is pending');
        assertEqual(document.activeElement, title, 'PATCH success must preserve core focus');
        assertEqual(title.selectionStart, 1);
        assertEqual(title.selectionEnd, 5);
        assertEqual(panel.scrollTop, initialScroll.panel);
        assertEqual(columns.scrollLeft, initialScroll.board);
        assertEqual(window.scrollY, initialScroll.page);

        inputValue(description, 'Newer description while the board is pending');
        editInput.focus({preventScroll: true});
        editInput.setSelectionRange(2, 7);
        panel.scrollTop = 60;
        columns.scrollLeft = 120;
        window.scrollTo(0, 140);
        const newestScroll = {panel: panel.scrollTop, board: columns.scrollLeft, page: window.scrollY};
        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Authoritative board title';
        boardRefresh.resolve({status: 200, body: refreshed});
        await settle();

        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Authoritative board title',
        );
        assertTrue(view.querySelector('.project-board-card[data-task-id="101"]')
            .classList.contains('project-board-card--active'));
        assertEqual(document.activeElement, editInput,
            'a late render must not restore the older core-title focus');
        assertEqual(editInput.selectionStart, 2);
        assertEqual(editInput.selectionEnd, 7);
        assertEqual(panel.scrollTop, newestScroll.panel,
            'a late render must not restore the older panel scroll');
        assertEqual(columns.scrollLeft, newestScroll.board,
            'a late render must not restore the older board scroll');
        assertEqual(window.scrollY, newestScroll.page,
            'a late render must not restore the older page scroll');
        assertEqual(title.value, 'Saved core title');
        assertEqual(description.value, 'Newer description while the board is pending');
        sectionSelectors.forEach((selector, index) => {
            assertTrue(panel.querySelector(selector) === sectionIdentities[index],
                `${selector} must not be rerendered by board refresh activity`);
        });
        assertTrue(panel.querySelector('.project-task-comment-section') === commentSection);
        assertEqual(commentInput.value, 'Unsent comment body');
        assertEqual(editInput.value, 'Unsent comment edit');
        assertEqual(customInput.value, 'Unsent custom decision');
        assertEqual(decisionToggle.checked, true);
        assertEqual(optionsType.checked, true);
        const preservedOptions = [...commentSection.querySelectorAll('.project-task-decision-option-row')];
        assertEqual(preservedOptions.length, 2);
        assertEqual(preservedOptions[0].querySelector('.project-task-decision-option-label').value, 'Draft label one');
        assertEqual(preservedOptions[0].querySelector('.project-task-decision-option-text').value, 'Draft text one');
        assertEqual(preservedOptions[1].querySelector('.project-task-decision-option-label').value, 'Draft label two');
        assertEqual(preservedOptions[1].querySelector('.project-task-decision-option-text').value, 'Draft text two');
        assertTrue(panel.querySelector('.project-task-dependency-form') === dependencyForm);
        assertEqual(dependencyInput.value, 'draft query');
        assertEqual(relation.value, 'blocks');
        assertEqual(projectInput.value, 'project draft');
        assertEqual(boardTaskGets(fetchMock, 101).length, 1,
            'content and board refreshes must not issue a detail GET');
        assertEqual(fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/comments'
            && (call.options.method ?? 'GET') === 'GET'
        )).length, 1, 'content and board refreshes must not issue a comments GET');
        assertEqual(urlCalls.length, urlCallCount, 'the task URL must remain untouched');
    } finally {
        patchResponse.resolve({status: 500});
        boardRefresh.resolve({status: 200, body: boardResponse()});
        await settle();
        mounted?.restore();
        tall?.remove();
        clock.restore();
        window.scrollTo(previousPageX, previousPageY);
    }
}

export async function testTaskSwitchDropsProjectDraftAndAbortsSuggestionWork() {
    const clock = controllableAutoSaveClock();
    const suggestionResponse = deferred();
    let suggestionGets = 0;
    let suggestionSignal = null;
    const detailGets = [];
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const parsed = new URL(url, 'http://localhost');
            const path = parsed.pathname;
            if (path === '/api/projects' && parsed.searchParams.has('q')) {
                suggestionGets++;
                suggestionSignal = options.signal;
                return suggestionResponse.promise;
            }
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                return {status: 200, body: boardResponse()};
            }
            const detailMatch = path.match(/^\/api\/projects\/tasks\/(\d+)$/);
            if (detailMatch !== null && (options.method ?? 'GET') === 'GET') {
                const id = Number(detailMatch[1]);
                detailGets.push(id);
                const detail = boardTaskDetail({id, title: `Task ${id}`});
                detail.projects[0].projectIdValue = `ALP-${id}`;
                return {status: 200, body: detail};
            }
            if (/^\/api\/projects\/tasks\/\d+\/comments$/.test(path)) {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view} = mounted;
        const firstPanel = await openBoardPanel(view, 101);
        const firstForm = openProjectForm(firstPanel);
        inputValue(firstForm.querySelector('input[name="projectId"]'), 'bet');
        clock.advance(250);
        await settle();
        assertEqual(suggestionGets, 1);

        const secondPanel = await openBoardPanel(view, 102);
        assertTrue(secondPanel !== firstPanel && !firstPanel.isConnected,
            'switching tasks should tear down the old panel');
        assertTrue(suggestionSignal?.aborted === true,
            'task switch must abort the old panel suggestion lookup');
        assertEqual(detailGets.join(','), '101,102');
        const secondForm = secondPanel.querySelector('.project-task-project-form');
        const secondInput = secondForm.querySelector('input[name="projectId"]');
        const secondAdd = secondPanel.querySelector('.project-task-project-add');
        assertTrue(secondForm.hidden, 'the next task must start with Projects collapsed');
        assertEqual(secondInput.value, '', 'the next task must not inherit the old project query');
        assertTrue(!secondAdd.disabled);
        assertEqual(secondAdd.getAttribute('aria-expanded'), 'false');

        suggestionResponse.resolve({
            status: 200,
            body: {owned: [{id: 2, name: 'Beta', taskShort: 'BET'}], assigned: []},
        });
        clock.advance(250);
        await settle();
        assertEqual(suggestionGets, 1, 'stale responses and timers must not query for the new task');
        assertEqual(view.querySelectorAll('.project-task-panel').length, 1);
        assertTrue(secondPanel.querySelector('.project-task-project-form').hidden);
        assertEqual(secondPanel.querySelector('input[name="projectId"]').value, '');
    } finally {
        suggestionResponse.resolve({status: 200, body: {owned: [], assigned: []}});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testContentRefreshPreservesPendingProjectSuggestionId() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const boardRefresh = deferred();
    const mutationResponse = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let suggestionGets = 0;
    let mutationPosts = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const parsed = new URL(url, 'http://localhost');
            const path = parsed.pathname;
            if (path === '/api/projects' && parsed.searchParams.has('q')) {
                suggestionGets++;
                return {
                    status: 200,
                    body: {owned: [{id: 2, name: 'Beta', taskShort: 'BET'}], assigned: []},
                };
            }
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : boardRefresh.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
                mutationPosts++;
                return mutationPosts === 1 ? mutationResponse.promise : {status: 500};
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        const originalCard = view.querySelector('.project-board-card[data-task-id="101"]');
        const projectsSection = panel.querySelector('.project-task-projects');
        const projectForm = openProjectForm(panel);
        const projectInput = projectForm.querySelector('input[name="projectId"]');
        inputValue(panel.querySelector('input[name="title"]'), 'Save with project suggestion');
        clock.advance(5000);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);

        inputValue(projectInput, 'bet');
        clock.advance(250);
        await settle();
        assertEqual(suggestionGets, 1);
        keyDown(projectInput, 'ArrowDown');
        keyDown(projectInput, 'Enter');
        await settle();
        assertEqual(mutationPosts, 0, 'the project POST must wait for the in-flight content PATCH');
        assertEqual(projectInput.value, 'Beta (BET)');

        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(mutationPosts, 1);
        assertEqual(boardGets, 2);
        assertEqual(projectGets, 1, 'content and action refreshes must not reload the sidebar projects');
        assertTrue(originalCard.isConnected,
            'the board must stay mounted while the selected project mutation and board GET are pending');
        const patchIndex = fetchMock.calls.indexOf(boardContentPatches(fetchMock, 101)[0]);
        const postIndex = fetchMock.calls.findIndex((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/projects'
            && call.options.method === 'POST'
        ));
        assertTrue(patchIndex < postIndex, 'the content PATCH must precede the structural project POST');

        boardRefresh.resolve({status: 200, body: boardResponse()});
        await settle();
        assertTrue(panel.querySelector('.project-task-projects') === projectsSection,
            'the board response must not rerender the action-owned Projects section');
        assertTrue(panel.querySelector('.project-task-project-form') === projectForm);
        assertEqual(projectInput.value, 'Beta (BET)');

        mutationResponse.resolve({status: 500});
        await settle();
        assertEqual(projectInput.value, 'Beta (BET)',
            'the failed structural action must retain its suggestion for retry');
        await submitForm(projectForm);
        assertEqual(mutationPosts, 2);
        const posts = fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/projects'
            && call.options.method === 'POST'
        ));
        assertEqual(JSON.parse(posts[1].options.body).projectId, 2,
            'retry must use the preserved numeric internal ID');
        assertEqual(suggestionGets, 1, 'retry must not need to query suggestions again');
        assertEqual(boardTaskGets(fetchMock, 101).length, 1);
    } finally {
        patchResponse.resolve({status: 500});
        boardRefresh.resolve({status: 200, body: boardResponse()});
        mutationResponse.resolve({status: 500});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testContentRefreshPreservesPendingDependencySuggestionAndRelation() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const boardRefresh = deferred();
    const mutationResponse = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let suggestionGets = 0;
    let mutationPosts = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : boardRefresh.promise;
            }
            if (path === '/api/projects/tasks/suggest') {
                suggestionGets++;
                return {
                    status: 200,
                    body: {tasks: [{
                        id: 103,
                        title: 'New blocker',
                        projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-103'}],
                    }]},
                };
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/103/dependencies' && options.method === 'POST') {
                mutationPosts++;
                return mutationPosts === 1 ? mutationResponse.promise : {status: 500};
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        const originalCard = view.querySelector('.project-board-card[data-task-id="101"]');
        const dependenciesSection = panel.querySelector('.project-task-dependency-section');
        panel.querySelector('.project-task-dependency-add').click();
        const dependencyForm = panel.querySelector('.project-task-dependency-form');
        const dependencyRow = dependencyForm.closest('tr');
        const dependencyInput = dependencyForm.querySelector('input[name="taskId"]');
        const relation = dependencyRow.querySelector('.project-task-dependency-relation-select');
        changeValue(relation, 'blocks');
        inputValue(panel.querySelector('input[name="title"]'), 'Save with dependency suggestion');
        clock.advance(5000);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);

        inputValue(dependencyInput, 'block');
        clock.advance(250);
        await settle();
        assertEqual(suggestionGets, 1);
        keyDown(dependencyInput, 'ArrowDown');
        keyDown(dependencyInput, 'Enter');
        await settle();
        assertEqual(mutationPosts, 0, 'the dependency POST must wait for the in-flight content PATCH');
        assertEqual(dependencyInput.value, 'ALP-103 / New blocker');
        assertTrue(dependencyRow.querySelector('.project-task-dependency-draft-project').textContent.includes('ALP-103'));

        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(mutationPosts, 1);
        assertEqual(boardGets, 2);
        assertEqual(projectGets, 1, 'content and action refreshes must not reload the sidebar projects');
        assertTrue(originalCard.isConnected,
            'the board must stay mounted while the selected dependency mutation and board GET are pending');
        const firstPost = fetchMock.calls.find((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/103/dependencies'
            && call.options.method === 'POST'
        ));
        assertEqual(JSON.parse(firstPost.options.body).dependsOnTaskId, 101,
            'the Blocks relation must retain its inverted payload');

        boardRefresh.resolve({status: 200, body: boardResponse()});
        await settle();
        assertTrue(panel.querySelector('.project-task-dependency-section') === dependenciesSection,
            'the board response must not rerender the action-owned Dependencies section');
        assertTrue(panel.querySelector('.project-task-dependency-form') === dependencyForm);
        assertEqual(dependencyInput.value, 'ALP-103 / New blocker');
        assertEqual(relation.value, 'blocks');
        assertTrue(dependencyRow.querySelector('.project-task-dependency-draft-project').textContent.includes('ALP-103'));

        mutationResponse.resolve({status: 500});
        await settle();
        assertEqual(dependencyInput.value, 'ALP-103 / New blocker');
        assertEqual(relation.value, 'blocks');
        await submitForm(dependencyForm);
        assertEqual(mutationPosts, 2);
        const posts = fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/103/dependencies'
            && call.options.method === 'POST'
        ));
        assertEqual(JSON.parse(posts[1].options.body).dependsOnTaskId, 101,
            'retry must preserve both the numeric internal ID and Blocks direction');
        assertEqual(suggestionGets, 1, 'dependency retry must not query suggestions again');
        assertEqual(boardTaskGets(fetchMock, 101).length, 1);
    } finally {
        patchResponse.resolve({status: 500});
        boardRefresh.resolve({status: 200, body: boardResponse()});
        mutationResponse.resolve({status: 500});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testContentRefreshRestoresEquivalentSurvivingFocusTargets() {
    const scenarios = [
        ['card', '.project-board-card[data-task-id="102"] .project-board-card-button'],
        ['add', '.project-board-column[data-state-id="12"] .project-board-add-task'],
        ['load-more', '.project-board-column[data-state-id="15"] .project-board-show-more'],
        ['sidebar', '.projects-sidebar-item[data-project-id="2"] .projects-sidebar-link'],
    ];
    for (const [label, selector] of scenarios) {
        const patchResponse = deferred();
        const boardRefresh = deferred();
        let boardGets = 0;
        let projectGets = 0;
        let mounted = null;
        try {
            mounted = await mountBoard((url, options = {}) => {
                const path = new URL(url, 'http://localhost').pathname;
                if (path === '/api/projects') {
                    projectGets++;
                    return projectListResponse();
                }
                if (path === '/api/projects/1/board') {
                    boardGets++;
                    return boardGets === 1
                        ? {status: 200, body: boardResponse()}
                        : boardRefresh.promise;
                }
                if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                    return patchResponse.promise;
                }
                if (path === '/api/projects/tasks/101') {
                    return {status: 200, body: boardTaskDetail()};
                }
                if (path === '/api/projects/tasks/101/comments') {
                    return {status: 200, body: {comments: []}};
                }
                return {status: 204};
            });
            const {view, fetchMock} = mounted;
            const panel = await openBoardPanel(view, 101);
            const originalCard = view.querySelector('.project-board-card[data-task-id="101"]');
            const form = panel.querySelector('.project-task-edit-form');
            inputValue(contentQuery(form, 'input[name="title"]'), `Save with ${label} focus`);
            await submitForm(form);
            patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
                boardContentPatches(fetchMock, 101)[0].options.body,
            )));
            await settle();
            assertTrue(originalCard.isConnected,
                `${label}: the last-good board must remain mounted while the response is pending`);
            const oldTarget = view.querySelector(selector);
            assertTrue(oldTarget !== null, `${label}: the surviving focus target should exist`);
            oldTarget.focus({preventScroll: true});

            boardRefresh.resolve({status: 200, body: boardResponse()});
            await settle();
            const newTarget = view.querySelector(selector);
            assertTrue(newTarget !== null, `${label}: the surviving focus target should exist`);
            if (label === 'sidebar') {
                assertTrue(newTarget === oldTarget,
                    'sidebar: the board refresh must not replace the sidebar project link');
            } else {
                assertTrue(newTarget !== oldTarget,
                    `${label}: the authoritative render should replace the old target`);
            }
            assertEqual(document.activeElement, newTarget,
                `${label}: focus should move only to the equivalent surviving target`);
            assertEqual(projectGets, 1, `${label}: board refresh must not reload the sidebar projects`);
        } finally {
            patchResponse.resolve({status: 500});
            boardRefresh.resolve({status: 200, body: boardResponse()});
            await settle();
            mounted?.restore();
        }
    }
}

export async function testRejectedContentRefreshKeepsLastGoodBoardAndShowsError() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const boardResponseDeferred = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : boardResponseDeferred.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        const columns = view.querySelector('.project-board-columns');
        const originalCard = view.querySelector('.project-board-card[data-task-id="101"]');
        const originalColumn = originalCard.closest('.project-board-column');
        const initialCardCount = columns.querySelectorAll('.project-board-card').length;
        const title = panel.querySelector('input[name="title"]');
        inputValue(title, 'Saved but board refresh fails');
        clock.advance(5000);
        const patchCall = boardContentPatches(fetchMock, 101)[0];
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(patchCall.options.body)));
        await settle();
        assertEqual(boardGets, 2);
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');

        boardResponseDeferred.resolve({status: 500});
        await settle();

        assertTrue(originalCard.isConnected,
            'a rejected content refresh must not disconnect the last-good card');
        assertTrue(originalColumn.isConnected,
            'a rejected content refresh must not disconnect the last-good column');
        assertEqual(columns.querySelector('.project-board-status'), null,
            'a rejected content refresh must not leave a loading/blank placeholder');
        assertEqual(columns.querySelectorAll('.project-board-card').length, initialCardCount);
        const error = view.querySelector('.project-board-content > .form-message');
        assertEqual(error.hidden, false, 'the existing board error feedback must remain visible');
        assertEqual(error.textContent, 'Something went wrong on the server. Please try again later.');
        assertTrue(view.querySelector('.project-task-panel') === panel);
        assertEqual(title.value, 'Saved but board refresh fails');
        assertEqual(boardTaskGets(fetchMock, 101).length, 1);
        assertEqual(fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/comments'
        )).length, 1);
    } finally {
        patchResponse.resolve({status: 500});
        boardResponseDeferred.resolve({status: 500});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testOutOfOrderContentRefreshesKeepNewestBoard() {
    const clock = controllableAutoSaveClock();
    const patchResponses = [deferred(), deferred()];
    const boardResponses = [deferred(), deferred()];
    let patchGets = 0;
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : boardResponses[boardGets - 2]?.promise ?? {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                const response = patchResponses[patchGets] ?? null;
                patchGets++;
                return response?.promise ?? {status: 500};
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        const title = panel.querySelector('input[name="title"]');
        inputValue(title, 'First saved value');
        clock.advance(5000);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);
        patchResponses[0].resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(boardGets, 2, 'the first content success must start its board refresh');
        assertEqual(projectGets, 1, 'the first content success must not reload the sidebar projects');

        inputValue(title, 'Second saved value');
        clock.advance(5000);
        assertEqual(boardContentPatches(fetchMock, 101).length, 2,
            'a pending board refresh must not block the serialized content queue');
        assertEqual(JSON.parse(boardContentPatches(fetchMock, 101)[1].options.body).revision, 2);
        patchResponses[1].resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[1].options.body,
        )));
        await settle();
        assertEqual(boardGets, 3, 'the second content success must not be dropped');
        assertEqual(projectGets, 1, 'the second content success must not reload the sidebar projects');

        const newestBoard = boardResponse();
        newestBoard.columns[0].tasks[0].title = 'Newest authoritative board';
        const olderBoard = boardResponse();
        olderBoard.columns[0].tasks[0].title = 'Older authoritative board';
        boardResponses[1].resolve({status: 200, body: newestBoard});
        await settle();
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Newest authoritative board',
        );

        boardResponses[0].resolve({status: 200, body: olderBoard});
        await settle();
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Newest authoritative board',
            'an older full board response must remain stale');
        assertEqual(
            [...view.querySelectorAll('.projects-sidebar-link')].map((link) => link.textContent).join(','),
            'Alpha,Beta,Gamma',
            'content refreshes must leave the sidebar project list untouched',
        );
        assertEqual(projectGets, 1, 'content refreshes must not reload the sidebar projects');
        assertEqual(boardTaskGets(fetchMock, 101).length, 1);
    } finally {
        for (const response of [...patchResponses, ...boardResponses]) {
            response.resolve({status: 500});
        }
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testContentRefreshWaitsForDragWithoutDroppingAuthoritativeResponse() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const boardRefresh = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : boardRefresh.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        inputValue(panel.querySelector('input[name="title"]'), 'Save during a drag');
        clock.advance(5000);
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(boardGets, 2);
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');

        const draggedCard = view.querySelector('.project-board-card[data-task-id="102"]');
        const dataTransfer = new DataTransfer();
        draggedCard.dispatchEvent(new DragEvent('dragstart', {
            bubbles: true,
            cancelable: true,
            dataTransfer,
        }));
        assertTrue(draggedCard.classList.contains('project-board-card--dragging'),
            'the last-good card must remain connected and draggable while the content GET is held');

        const refreshed = boardResponse();
        refreshed.columns[1].tasks[0].title = 'Fresh data after drag';
        boardRefresh.resolve({status: 200, body: refreshed});
        await settle();
        assertTrue(draggedCard.isConnected,
            'a content response must not disconnect a card during an active drag');
        assertTrue(draggedCard.classList.contains('project-board-card--dragging'),
            'a busy content response must be deferred rather than cancelling the drag');
        assertEqual(draggedCard.querySelector('.project-board-card-title').textContent, 'Write the tests');

        draggedCard.dispatchEvent(new DragEvent('dragend', {
            bubbles: true,
            cancelable: true,
            dataTransfer,
        }));
        await settle();
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="102"] .project-board-card-title').textContent,
            'Fresh data after drag',
            'the deferred authoritative response must be applied when the drag ends');
        assertEqual(view.querySelectorAll('.project-board-card--dragging').length, 0);
        assertEqual(boardGets, 2, 'exactly one content board request should be needed');
        assertEqual(projectGets, 1, 'content refreshes must not reload the sidebar projects');
    } finally {
        patchResponse.resolve({status: 500});
        boardRefresh.resolve({status: 200, body: boardResponse()});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testContentRefreshWaitsForLoadMoreAndRejectsStalePageData() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const contentBoardResponse = deferred();
    const pageResponse = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const parsed = new URL(url, 'http://localhost');
            const path = parsed.pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                if (parsed.searchParams.get('doneOffset') === '10') {
                    return pageResponse.promise;
                }
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : contentBoardResponse.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        inputValue(panel.querySelector('input[name="title"]'), 'Save during Load more');
        clock.advance(5000);
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');

        const done = view.querySelector('.project-board-column[data-state-id="15"]');
        const loadMore = done.querySelector('.project-board-show-more');
        const originalCard = view.querySelector('.project-board-card[data-task-id="101"]');
        loadMore.click();
        await settle();
        assertEqual(new URL(boardCalls(fetchMock).at(-1).url, 'http://localhost').searchParams.get('doneOffset'), '10');
        assertEqual(loadMore.disabled, true);

        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Fresh full board after Load more';
        contentBoardResponse.resolve({status: 200, body: refreshed});
        await settle();
        assertTrue(originalCard.isConnected,
            'a full content response must not replace the board while a column page is pending');
        assertTrue(loadMore.isConnected && loadMore.disabled,
            'the pending Load more control must remain intact until its request settles');

        pageResponse.resolve({
            status: 200,
            body: boardResponse({done: doneTasks(211, 10), doneHasMore: false}),
        });
        await settle();
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Fresh full board after Load more',
            'the required full content response must be applied when Load more finishes');
        assertEqual(view.querySelector('.project-board-card[data-task-id="211"]'), null,
            'the older column page must not survive the newer full render');
        assertEqual(view.querySelector('.project-board-column[data-state-id="15"] .project-board-column-count').textContent, '10');
    } finally {
        patchResponse.resolve({status: 500});
        contentBoardResponse.resolve({status: 200, body: boardResponse()});
        pageResponse.resolve({status: 200, body: boardResponse()});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testNewerContentRenderIgnoresOlderLoadingViewSnapshot() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const structuralBoardResponse = deferred();
    const contentBoardResponse = deferred();
    const previousPageX = window.scrollX;
    const previousPageY = window.scrollY;
    let boardGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                if (boardGets === 2) {
                    return structuralBoardResponse.promise;
                }
                if (boardGets === 3) {
                    return contentBoardResponse.promise;
                }
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/1/tasks/102/state' && options.method === 'POST') {
                return {status: 200, body: {}};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const columns = scrollBoard(view, 100);
        const panel = await openBoardPanel(view, 101);
        columns.scrollLeft = 100;
        const addButton = view.querySelector('.project-board-column[data-state-id="12"] .project-board-add-task');
        addButton.focus({preventScroll: true});
        inputValue(panel.querySelector('input[name="title"]'), 'Newest content save');
        clock.advance(5000);
        assertEqual(boardContentPatches(fetchMock, 101).length, 1);

        const dragged = view.querySelector('.project-board-card[data-task-id="102"]');
        const done = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(dragged, done);
        await settle();
        assertEqual(boardGets, 2, 'the older structural mutation should start its normal loading refresh');
        assertTrue(columns.querySelector('.project-board-status') !== null,
            'structural-mutation loading feedback must remain unchanged');

        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(boardGets, 3, 'the newer content save should start its own authoritative refresh');
        const newestBoard = boardResponse();
        newestBoard.columns[0].tasks[0].title = 'Newest content board';
        contentBoardResponse.resolve({status: 200, body: newestBoard});
        await settle();
        assertTrue(columns.querySelector('.project-board-status') !== null,
            'the content response should remain queued while the structural drag is moving');

        const scrollProbe = document.createElement('div');
        scrollProbe.style.width = '2000px';
        scrollProbe.style.flex = '0 0 2000px';
        scrollProbe.style.height = '1px';
        columns.append(scrollProbe);
        columns.scrollLeft = 180;
        assertEqual(columns.scrollLeft, 180, 'the newer real board scroll position should be measurable');
        const title = panel.querySelector('input[name="title"]');
        title.focus({preventScroll: true});
        title.blur();
        assertEqual(document.activeElement, document.body,
            'the newest user action intentionally leaves board focus unrestored');

        const olderBoard = boardResponse();
        olderBoard.columns[0].tasks[0].title = 'Older structural board';
        structuralBoardResponse.resolve({status: 200, body: olderBoard});
        await settle();
        await settle();
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Newest content board',
            'the stale structural response must not win');
        assertEqual(columns.scrollLeft, 180,
            'the content render must use apply-time scroll, not the older setLoading snapshot');
        assertEqual(document.activeElement, document.body,
            'the content render must not restore focus captured by an older loading request');
    } finally {
        patchResponse.resolve({status: 500});
        structuralBoardResponse.resolve({status: 200, body: boardResponse()});
        contentBoardResponse.resolve({status: 200, body: boardResponse()});
        await settle();
        mounted?.restore();
        clock.restore();
        window.scrollTo(previousPageX, previousPageY);
    }
}

export async function testLateColumnPageCannotAppendToANewerFullRender() {
    const pageResponse = deferred();
    const fullResponse = deferred();
    let mounted = null;
    try {
        mounted = await mountBoard((url) => {
            const parsed = new URL(url, 'http://localhost');
            if (parsed.pathname === '/api/projects') {
                return projectListResponse();
            }
            if (parsed.pathname === '/api/projects/1/board') {
                if (parsed.searchParams.get('doneOffset') === '10') {
                    return pageResponse.promise;
                }
                if (parsed.searchParams.get('q') === 'ALP') {
                    return fullResponse.promise;
                }
                return {status: 200, body: boardResponse()};
            }
            return {status: 204};
        });
        const {view} = mounted;
        view.querySelector('.project-board-column[data-state-id="15"] .project-board-show-more').click();
        await settle();
        const search = view.querySelector('.projects-sidebar-search-input');
        search.value = 'ALP';
        await submitForm(view.querySelector('.projects-sidebar-search'));

        const refreshed = boardResponse({done: doneTasks(401, 2), doneHasMore: false});
        fullResponse.resolve({status: 200, body: refreshed});
        await settle();
        const done = view.querySelector('.project-board-column[data-state-id="15"]');
        assertEqual(
            [...done.querySelectorAll('.project-board-card')].map((card) => card.getAttribute('data-task-id')).join(','),
            '401,402',
        );

        pageResponse.resolve({
            status: 200,
            body: boardResponse({done: doneTasks(211, 10), doneHasMore: false}),
        });
        await settle();
        assertEqual(
            [...done.querySelectorAll('.project-board-card')].map((card) => card.getAttribute('data-task-id')).join(','),
            '401,402',
            'a late page from the replaced render must not append stale cards to the new column');
        assertEqual(done.querySelector('.project-board-column-count').textContent, '2');
    } finally {
        pageResponse.resolve({status: 200, body: boardResponse()});
        fullResponse.resolve({status: 200, body: boardResponse()});
        await settle();
        mounted?.restore();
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
            return {status: 200, body: boardTaskDetail()};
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
    clearAutoRefreshStorage();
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
        clearAutoRefreshStorage();
    }
}

export async function testViewCleanupClearsAutoRefreshTimerImmediately() {
    clearAutoRefreshStorage();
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
        clearAutoRefreshStorage();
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
            return {status: 200, body: boardTaskDetail({title: 'Latest task title'})};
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
            return {status: 200, body: boardTaskDetail()};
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
        assertEqual(projectListCalls(fetchMock).length, 1,
            'moving a task must not reload the sidebar project list');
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
            return {status: 200, body: boardTaskDetail()};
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
    let detail = boardTaskDetail({
        availableFields: [{
            id: 21,
            projectId: 1,
            name: 'Notes',
            fieldType: 'text',
            options: [],
            required: false,
            position: 0,
        }],
        fieldValues: {21: 'Original note'},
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
            return {
                status: 200,
                body: boardTaskDetail({
                    projects: [taskProject({
                        projectId: 1,
                        projectName: 'Alpha',
                        slug: 'alpha',
                        projectIdValue: 'ALP-101',
                        stateId: 15,
                        stateName: 'Done',
                        stateKind: 'done',
                        position: 5,
                        states: [
                            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                            {id: 15, name: 'Done', kind: 'done', position: 5},
                        ],
                    })],
                }),
            };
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
        assertSoleStateDisplay(membership, 15, 'Done');
    } finally {
        restore();
    }
}

export async function testBoardDragSyncRestartsOlderPanelReconciliation() {
    const removeResponse = deferred();
    const addResponse = deferred();
    const olderRead = deferred();
    const freshRead = deferred();
    const blocker = taskRelatedTask({
        id: 102,
        title: 'Blocker',
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-102',
            stateId: 11,
            stateName: 'Refinement',
            stateKind: 'custom',
            position: 1,
            states: [
                {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                {id: 15, name: 'Done', kind: 'done', position: 5},
            ],
        })],
    });
    const added = taskRelatedTask({
        id: 103,
        title: 'Added blocker',
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-103',
            stateId: 11,
            stateName: 'Refinement',
            stateKind: 'custom',
            position: 1,
            states: [
                {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                {id: 15, name: 'Done', kind: 'done', position: 5},
            ],
        })],
    });
    const initial = boardTaskDetail({dependencies: [blocker]});
    const olderSnapshot = boardTaskDetail({dependencies: [blocker, added]});
    const removed = boardTaskDetail({dependencies: [added]});
    const doneDetail = boardTaskDetail({
        dependencies: [added],
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-101',
            stateId: 15,
            stateName: 'Done',
            stateKind: 'done',
            position: 5,
            states: [
                {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                {id: 15, name: 'Done', kind: 'done', position: 5},
            ],
        })],
    });
    const boardAfterDrag = boardResponse();
    boardAfterDrag.columns[0].tasks = [];
    boardAfterDrag.columns[2].tasks = [card(101, 'Refine the board', 'ALP-101', 15), ...boardAfterDrag.columns[2].tasks];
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
        assertSoleStateDisplay(panel.querySelector('.project-task-membership[data-project-id="1"]'), 15, 'Done');

        olderRead.resolve({status: 200, body: removed});
        await settle();
        assertEqual(gets, 3,
            'the external board sync must invalidate and restart the older panel read');
        freshRead.resolve({status: 200, body: doneDetail});
        await settle();
        assertSoleStateDisplay(
            panel.querySelector('.project-task-membership[data-project-id="1"]'),
            15,
            'Done',
        );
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
    const added = taskRelatedTask({
        id: 103,
        title: 'Added blocker',
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-103',
            stateId: 11,
            stateName: 'Refinement',
            stateKind: 'custom',
            position: 1,
            states: [
                {id: 11, name: 'Refinement', kind: 'custom', position: 1},
                {id: 15, name: 'Done', kind: 'done', position: 5},
            ],
        })],
    });
    const doneDetail = boardTaskDetail({projects: [taskProject({
        projectId: 1,
        projectName: 'Alpha',
        slug: 'alpha',
        projectIdValue: 'ALP-101',
        stateId: 15,
        stateName: 'Done',
        stateKind: 'done',
        position: 5,
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 15, name: 'Done', kind: 'done', position: 5},
        ],
    })]});
    const boardAfterDrag = boardResponse();
    boardAfterDrag.columns[0].tasks = [];
    boardAfterDrag.columns[2].tasks = [card(101, 'Refine the board', 'ALP-101', 15), ...boardAfterDrag.columns[2].tasks];
    let detail = boardTaskDetail();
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
            detail = {...detail, dependencies: [added]};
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
        detail = boardTaskDetail({
            title: patchBody.title,
            description: patchBody.description,
            priority: patchBody.priority,
            revision: patchBody.revision + 1,
            projects: doneDetail.projects,
        });
        detail.fieldValues = patchBody.fieldValues;
        contentResponse.resolve({status: 200, body: detail});
        await settle();
        assertEqual(dependencyPosts, 1,
            'a panel action started after the drag commit must not be cancelled by the later sync registration');
        assertTrue(panel.querySelector('.project-task-dependency[data-task-id="103"]') !== null,
            'the newer dependency response should render after the older drag sync');
        assertSoleStateDisplay(panel.querySelector('.project-task-membership[data-project-id="1"]'), 15, 'Done');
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
    const membership = (stateId, stateName) => taskProject({
        projectId: 1,
        projectName: 'Alpha',
        slug: 'alpha',
        projectIdValue: 'ALP-101',
        stateId,
        stateName,
        stateKind: stateId === 11 ? 'custom' : stateId === 12 ? 'wip' : 'done',
        position: stateId === 11 ? 1 : stateId === 12 ? 2 : 5,
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 12, name: 'WIP', kind: 'wip', position: 2},
            {id: 15, name: 'Done', kind: 'done', position: 5},
        ],
    });
    const initial = boardTaskDetail({projects: [membership(11, 'Refinement')]});
    const doneDetail = boardTaskDetail({projects: [membership(15, 'Done')]});
    const newerDetail = boardTaskDetail({projects: [membership(12, 'WIP')]});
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
        assertSoleStateDisplay(
            panel.querySelector('.project-task-membership[data-project-id="1"]'),
            12,
            'WIP',
        );
        assertEqual(boardTaskGets(fetchMock, 101).length, 1);

        boardAfterDragResponse.resolve({status: 200, body: boardResponse()});
        await settle();
        await settle();
        assertEqual(boardTaskGets(fetchMock, 101).length, 2,
            'the superseded external sync should reconcile complete detail');
        assertSoleStateDisplay(
            panel.querySelector('.project-task-membership[data-project-id="1"]'),
            12,
            'WIP',
        );
    } finally {
        boardAfterDragResponse.resolve({status: 500});
        restore();
    }
}

export async function testDragDuringInitialPanelLoadReconcilesInvalidatedRead() {
    const initialRead = deferred();
    const doneDetail = boardTaskDetail({projects: [taskProject({
        projectId: 1,
        projectName: 'Alpha',
        slug: 'alpha',
        projectIdValue: 'ALP-101',
        stateId: 15,
        stateName: 'Done',
        stateKind: 'done',
        position: 5,
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 15, name: 'Done', kind: 'done', position: 5},
        ],
    })]});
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
        assertSoleStateDisplay(panel.querySelector('.project-task-membership[data-project-id="1"]'), 15, 'Done');
    } finally {
        initialRead.resolve({status: 500});
        restore();
    }
}

export async function testFailedReplacementInitialReadShowsTerminalError() {
    const initialRead = deferred();
    const replacementRead = deferred();
    const doneDetail = boardTaskDetail({projects: [taskProject({
        projectId: 1,
        projectName: 'Alpha',
        slug: 'alpha',
        projectIdValue: 'ALP-101',
        stateId: 15,
        stateName: 'Done',
        stateKind: 'done',
        position: 5,
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 15, name: 'Done', kind: 'done', position: 5},
        ],
    })]});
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
            return {status: 200, body: boardTaskDetail()};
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
            return {status: 200, body: boardTaskDetail()};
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
                return {status: 200, body: boardTaskDetail()};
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
    const dependency = taskRelatedTask({
        id: 102,
        title: 'Blocker',
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-102',
            stateId: 12,
            stateName: 'TODO',
            stateKind: 'todo',
            position: 2,
        })],
    });
    const dependent = taskRelatedTask({
        id: 103,
        title: 'Blocked task',
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-103',
            stateId: 12,
            stateName: 'TODO',
            stateKind: 'todo',
            position: 2,
        })],
    });
    const membership = (id, projectIdValue, stateName) => [taskProject({
        projectId: 1,
        projectName: 'Alpha',
        slug: 'alpha',
        projectIdValue,
        stateId: stateName === 'Refinement' ? 11 : 12,
        stateName,
        stateKind: stateName === 'Refinement' ? 'custom' : 'todo',
        position: stateName === 'Refinement' ? 1 : 2,
        states: [
            {id: 11, name: 'Refinement', kind: 'custom', position: 1},
            {id: 12, name: 'TODO', kind: 'todo', position: 2},
        ],
    })];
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
                return {status: 200, body: boardTaskDetail({dependencies: [dependency], dependents: [dependent]})};
            }
            if (path === '/api/projects/tasks/102') {
                return {
                    status: 200,
                    body: boardTaskDetail({
                        id: 102,
                        title: 'Blocker',
                        projects: membership(1, 'ALP-102', 'TODO'),
                    }),
                };
            }
            if (path === '/api/projects/tasks/103') {
                return {
                    status: 200,
                    body: boardTaskDetail({
                        id: 103,
                        title: 'Blocked task',
                        projects: membership(1, 'ALP-103', 'TODO'),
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
    const dependency = taskRelatedTask({
        id: 104,
        title: 'Other project blocker',
        projects: [taskProject({
            projectId: 2,
            projectName: 'Beta',
            slug: 'beta',
            projectIdValue: 'BET-104',
            stateId: 31,
            stateName: 'QA',
            stateKind: 'custom',
            position: 4,
        })],
    });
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
                return {status: 200, body: boardTaskDetail({dependencies: [dependency]})};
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
            return {status: 200, body: boardTaskDetail()};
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

export async function testPanelMutationsRefreshTheBoardWithoutReloadingSidebar() {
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
            return {status: 200, body: boardTaskDetail()};
        }
        if (parsed.pathname === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 204};
        }
        return {status: 204};
    });
    try {
        const initialProjectCalls = projectListCalls(fetchMock).length;
        const initialSidebarLinks = [...view.querySelectorAll('.projects-sidebar-link')];
        assertEqual(initialProjectCalls, 1, 'the board should load the sidebar project list once initially');
        assertEqual(
            initialSidebarLinks.map((link) => link.textContent).join(','),
            'Alpha,Beta,Gamma',
            'the sidebar should render owned and assigned projects',
        );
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
        assertEqual(
            projectListCalls(fetchMock).length,
            listCallsBefore,
            'a task mutation must not reload the sidebar project list',
        );
        assertEqual(projectListCalls(fetchMock).length, 1,
            'the sidebar project request count must stay at its initial load');
        assertTrue(
            [...view.querySelectorAll('.projects-sidebar-link')]
                .every((link, index) => link === initialSidebarLinks[index]),
            'a task mutation must not rebuild the sidebar project links',
        );
        assertTrue(view.querySelector('.projects-sidebar-search') !== null,
            'the sidebar search and filter controls must stay available');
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
                body: boardTaskDetail({
                    id: 150,
                    title: '',
                    description: '',
                    priority: 10,
                    projects: [taskProject({
                        projectId: 1,
                        projectName: 'Alpha',
                        slug: 'alpha',
                        projectIdValue: 'ALP-150',
                        stateId: 12,
                        stateName: 'TODO',
                        stateKind: 'todo',
                        position: 2,
                        states: [
                            {id: 12, name: 'TODO', kind: 'todo', position: 2},
                            {id: 13, name: 'WIP', kind: 'wip', position: 3},
                        ],
                    })],
                    fieldValues: {},
                    dependencies: [],
                }),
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
        assertEqual(projectListCalls(fetchMock).length, 1,
            'creating a task must not reload the sidebar project list');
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

export async function testBoardColumnScrollbarsAreHiddenWhileVerticalScrollingWorks() {
    const rules = collectRules(findMainStylesheet());
    const tasksRule = findRule(rules, '.project-board-column-tasks', 'overflow-y:auto');
    assertTrue(tasksRule !== undefined, 'board column task lists should scroll vertically');
    assertTrue(
        tasksRule.text.includes('scrollbar-width:none'),
        'board column task lists should hide scrollbars in Firefox and Chromium',
    );
    const webkitRule = findRule(rules, '.project-board-column-tasks::-webkit-scrollbar', 'display:none');
    assertTrue(webkitRule !== undefined, 'board column task lists should hide WebKit scrollbars');

    const {view, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse({doneHasMore: false, rejectedHasMore: false})};
        }
        return {status: 204};
    });
    try {
        const doneColumn = view.querySelector('.project-board-column[data-state-id="15"]');
        doneColumn.style.maxHeight = '12rem';
        const tasks = doneColumn.querySelector('.project-board-column-tasks');
        assertEqual(
            getComputedStyle(tasks).scrollbarWidth,
            'none',
            'board column task lists should compute a hidden scrollbar',
        );
        assertEqual(
            tasks.offsetWidth,
            tasks.clientWidth,
            'the hidden scrollbar should not reserve horizontal space',
        );
        assertTrue(tasks.scrollHeight > tasks.clientHeight, 'the constrained column should overflow vertically');

        const maxScroll = tasks.scrollHeight - tasks.clientHeight;
        tasks.scrollTop = Math.min(48, maxScroll);
        assertTrue(tasks.scrollTop > 0, 'board column task lists should still scroll vertically');
        tasks.scrollTop = 0;
        tasks.querySelector('.project-board-card:last-child').scrollIntoView({block: 'nearest'});
        assertTrue(tasks.scrollTop > 0, 'scrollIntoView should still scroll the column task list');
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

async function openBoardPanel(view, taskId, settleTurns = 12) {
    const button = view.querySelector(`.project-board-card[data-task-id="${taskId}"] .project-board-card-button`);
    assertTrue(button !== null, `board card ${taskId} should be rendered`);
    button.click();
    await settle(settleTurns);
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
            return {status: 200, body: boardTaskDetail()};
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
                body: boardTaskDetail({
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
            return {status: 200, body: boardTaskDetail()};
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
            return {status: 200, body: boardTaskDetail()};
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
    clearAutoRefreshStorage();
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
        clearAutoRefreshStorage();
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
            return {status: 200, body: boardTaskDetail()};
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
    let projectGets = 0;
    const {view, fetchMock, restore} = await mountBoard((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            projectGets++;
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: boardResponse()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: boardTaskDetail()};
        }
        return {status: 204};
    });
    try {
        const panel = await openBoardPanel(view, 101);
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        title.value = 'Refresh board';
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
        assertEqual(projectGets, 1, 'content success must not reload the sidebar projects');

        const newLink = [...view.querySelectorAll('.projects-sidebar-link')]
            .find((link) => link.textContent === 'Beta');
        assertTrue(newLink === oldLink && newLink.isConnected,
            'the board refresh must leave the existing sidebar project link in place');
        assertEqual(document.activeElement, newLink,
            'content-save refresh should keep focus on the untouched project link');
    } finally {
        patchResponse.resolve({status: 500});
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
                return {status: 200, body: boardTaskDetail({id: taskId})};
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
                return {status: 200, body: boardTaskDetail({id: taskId})};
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
                return {status: 200, body: boardTaskDetail({id: taskId})};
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
                    body: boardTaskDetail({
                        id: taskId,
                        title: taskId === 101 ? 'Refine the board' : 'Write the tests',
                    }),
                };
            }
            return {status: 204};
        });
        try {
            const firstPanel = await openBoardPanel(view, 101);
            openTaskActions(firstPanel);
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
                    body: boardTaskDetail({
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

            openTaskActions(firstPanel);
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
            return {status: 200, body: boardTaskDetail()};
        }
        return {status: 204};
    }, {project: '1'}, {syncUrl: () => {}});
    try {
        const panel = await openBoardPanel(view, 101);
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
            return {status: 200, body: boardTaskDetail()};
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
        openTaskActions(panel);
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
            return {status: 200, body: boardTaskDetail()};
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

        openTaskActions(panel);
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

export async function testDeferredContentDoesNotClearNewerPageError() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const contentBoardResponse = deferred();
    const pageResponse = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const parsed = new URL(url, 'http://localhost');
            const path = parsed.pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                if (parsed.searchParams.get('doneOffset') === '10') {
                    return pageResponse.promise;
                }
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : contentBoardResponse.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        inputValue(panel.querySelector('input[name="title"]'), 'Saved during page failure');
        clock.advance(5000);
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');
        view.querySelector('.project-board-column[data-state-id="15"] .project-board-show-more').click();
        await settle();
        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Fresh content after page failure';
        contentBoardResponse.resolve({status: 200, body: refreshed});
        await settle();
        pageResponse.resolve({status: 500});
        await settle();
        await settle();
        const message = view.querySelector('.project-board-content > .form-message');
        assertEqual(message.hidden, false, 'the newer Load more error must remain visible');
        assertEqual(message.textContent, 'Something went wrong on the server. Please try again later.');
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Fresh content after page failure',
            'preserving the newer error must not drop the authoritative content render',
        );
    } finally {
        patchResponse.resolve({status: 500});
        contentBoardResponse.resolve({status: 500});
        pageResponse.resolve({status: 500});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testDeferredContentDoesNotClearNewerMoveError() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const contentBoardResponse = deferred();
    const moveResponse = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : contentBoardResponse.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            if (path === '/api/projects/1/tasks/102/state' && options.method === 'POST') {
                return moveResponse.promise;
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        inputValue(panel.querySelector('input[name="title"]'), 'Saved during move failure');
        clock.advance(5000);
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');
        const card = view.querySelector('.project-board-card[data-task-id="102"]');
        const done = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(card, done);
        await settle();
        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Fresh content after move failure';
        contentBoardResponse.resolve({status: 200, body: refreshed});
        await settle();
        moveResponse.resolve({status: 409});
        await settle();
        await settle();
        const message = view.querySelector('.project-board-content > .form-message');
        assertEqual(message.hidden, false, 'the newer blocked-move error must remain visible');
        assertEqual(message.textContent, 'This transition is blocked by unfinished dependencies.');
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Fresh content after move failure',
            'preserving the move error must not drop the authoritative content render',
        );
    } finally {
        patchResponse.resolve({status: 500});
        contentBoardResponse.resolve({status: 500});
        moveResponse.resolve({status: 500});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testPageErrorSurvivesContentResponseOrdering() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const contentBoardResponse = deferred();
    const pageResponse = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const parsed = new URL(url, 'http://localhost');
            const path = parsed.pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                if (parsed.searchParams.get('doneOffset') === '10') {
                    return pageResponse.promise;
                }
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : contentBoardResponse.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        inputValue(panel.querySelector('input[name="title"]'), 'Save while page is pending');
        clock.advance(5000);
        view.querySelector('.project-board-column[data-state-id="15"] .project-board-show-more').click();
        await settle();
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');
        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Fresh content after ordered page failure';
        contentBoardResponse.resolve({status: 200, body: refreshed});
        await settle();
        pageResponse.resolve({status: 500});
        await settle();
        await settle();
        const message = view.querySelector('.project-board-content > .form-message');
        assertEqual(message.hidden, false, 'the page error must survive the content response ordering');
        assertEqual(message.textContent, 'Something went wrong on the server. Please try again later.');
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Fresh content after ordered page failure',
        );
    } finally {
        patchResponse.resolve({status: 500});
        contentBoardResponse.resolve({status: 500});
        pageResponse.resolve({status: 500});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testMoveErrorSurvivesContentResponseOrdering() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const contentBoardResponse = deferred();
    const moveResponse = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                projectGets++;
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : contentBoardResponse.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            if (path === '/api/projects/1/tasks/102/state' && options.method === 'POST') {
                return moveResponse.promise;
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        inputValue(panel.querySelector('input[name="title"]'), 'Save while move is pending');
        clock.advance(5000);
        const card = view.querySelector('.project-board-card[data-task-id="102"]');
        const done = view.querySelector('.project-board-column[data-state-id="15"]');
        dragCardToColumn(card, done);
        await settle();
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        assertEqual(projectGets, 1, 'a content save must not reload the sidebar projects');
        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Fresh content after ordered move failure';
        contentBoardResponse.resolve({status: 200, body: refreshed});
        await settle();
        moveResponse.resolve({status: 409});
        await settle();
        await settle();
        const message = view.querySelector('.project-board-content > .form-message');
        assertEqual(message.hidden, false,
            'the operation-specific move error must survive the content response ordering');
        assertEqual(message.textContent, 'This transition is blocked by unfinished dependencies.');
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Fresh content after ordered move failure',
        );
    } finally {
        patchResponse.resolve({status: 500});
        contentBoardResponse.resolve({status: 500});
        moveResponse.resolve({status: 500});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testSuccessfulContentRetryClearsOlderBoardError() {
    const firstBoardResponse = deferred();
    const secondBoardResponse = deferred();
    let boardGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                boardGets++;
                if (boardGets === 2) {
                    return firstBoardResponse.promise;
                }
                if (boardGets === 3) {
                    return secondBoardResponse.promise;
                }
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return successfulBoardPatch(101, JSON.parse(options.body));
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view} = mounted;
        const panel = await openBoardPanel(view, 101);
        const form = panel.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        inputValue(title, 'First save with failed refresh');
        await submitForm(form);
        firstBoardResponse.resolve({status: 500});
        await settle();
        const message = view.querySelector('.project-board-content > .form-message');
        assertEqual(message.hidden, false);
        assertEqual(message.textContent, 'Something went wrong on the server. Please try again later.');

        inputValue(title, 'Successful retry with fresh board');
        await submitForm(form);
        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Fresh board after retry';
        secondBoardResponse.resolve({status: 200, body: refreshed});
        await settle();
        assertEqual(message.hidden, true,
            'a later successful content request should clear an error older than that request');
        assertEqual(message.textContent, '');
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Fresh board after retry',
        );
    } finally {
        firstBoardResponse.resolve({status: 500});
        secondBoardResponse.resolve({status: 500});
        await settle();
        mounted?.restore();
    }
}

export async function testInitialSidebarErrorSurvivesDeferredContentRender() {
    const clock = controllableAutoSaveClock();
    const patchResponse = deferred();
    const contentBoardResponse = deferred();
    const pageResponse = deferred();
    const sidebarResponse = deferred();
    let boardGets = 0;
    let projectGets = 0;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const parsed = new URL(url, 'http://localhost');
            const path = parsed.pathname;
            if (path === '/api/projects') {
                projectGets++;
                return sidebarResponse.promise;
            }
            if (path === '/api/projects/1/board') {
                if (parsed.searchParams.get('doneOffset') === '10') {
                    return pageResponse.promise;
                }
                boardGets++;
                return boardGets === 1
                    ? {status: 200, body: boardResponse()}
                    : contentBoardResponse.promise;
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        const panel = await openBoardPanel(view, 101);
        inputValue(panel.querySelector('input[name="title"]'), 'Save with sidebar failure');
        clock.advance(5000);
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        view.querySelector('.project-board-column[data-state-id="15"] .project-board-show-more').click();
        await settle();
        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Fresh render with sidebar error';
        contentBoardResponse.resolve({status: 200, body: refreshed});
        sidebarResponse.resolve({status: 500});
        await settle();
        pageResponse.resolve({
            status: 200,
            body: boardResponse({done: doneTasks(211, 2), doneHasMore: false}),
        });
        await settle();
        await settle();
        assertEqual(projectGets, 1, 'task mutations must not issue another sidebar request');
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Fresh render with sidebar error',
            'the authoritative render must still occur',
        );
        const message = view.querySelector('.project-board-content > .form-message');
        assertEqual(message.hidden, false, 'the newer sidebar error must remain visible');
        assertEqual(message.textContent, 'Something went wrong on the server. Please try again later.');
    } finally {
        patchResponse.resolve({status: 500});
        contentBoardResponse.resolve({status: 500});
        pageResponse.resolve({status: 500});
        sidebarResponse.resolve({status: 500});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testStalePageErrorDoesNotSurviveNewerRender() {
    const clock = controllableAutoSaveClock();
    const oldPageResponse = deferred();
    const patchResponse = deferred();
    const contentBoardResponse = deferred();
    let contentBoardStarted = false;
    let mounted = null;
    try {
        mounted = await mountBoard((url, options = {}) => {
            const parsed = new URL(url, 'http://localhost');
            const path = parsed.pathname;
            if (path === '/api/projects') {
                return projectListResponse();
            }
            if (path === '/api/projects/1/board') {
                if (parsed.searchParams.get('doneOffset') === '10') {
                    return oldPageResponse.promise;
                }
                if (parsed.searchParams.get('q') === 'ALP' && contentBoardStarted) {
                    return contentBoardResponse.promise;
                }
                return {status: 200, body: boardResponse()};
            }
            if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
                contentBoardStarted = true;
                return patchResponse.promise;
            }
            if (path === '/api/projects/tasks/101') {
                return {status: 200, body: boardTaskDetail()};
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 204};
        });
        const {view, fetchMock} = mounted;
        view.querySelector('.project-board-column[data-state-id="15"] .project-board-show-more').click();
        await settle();
        const search = view.querySelector('.projects-sidebar-search-input');
        search.value = 'ALP';
        await submitForm(view.querySelector('.projects-sidebar-search'));
        const panel = await openBoardPanel(view, 101);
        inputValue(panel.querySelector('input[name="title"]'), 'Save after replacement render');
        clock.advance(5000);
        patchResponse.resolve(successfulBoardPatch(101, JSON.parse(
            boardContentPatches(fetchMock, 101)[0].options.body,
        )));
        await settle();
        const refreshed = boardResponse();
        refreshed.columns[0].tasks[0].title = 'Fresh render after stale page';
        contentBoardResponse.resolve({status: 200, body: refreshed});
        await settle();
        oldPageResponse.resolve({status: 500});
        await settle();
        await settle();
        assertEqual(
            view.querySelector('.project-board-card[data-task-id="101"] .project-board-card-title').textContent,
            'Fresh render after stale page',
            'the fresh authoritative render must still occur',
        );
        const message = view.querySelector('.project-board-content > .form-message');
        assertEqual(message.hidden, true, 'a page error from the replaced render must not win');
        assertEqual(message.textContent, '');
    } finally {
        oldPageResponse.resolve({status: 500});
        patchResponse.resolve({status: 500});
        contentBoardResponse.resolve({status: 500});
        await settle();
        mounted?.restore();
        clock.restore();
    }
}

export async function testNormalizeBoardDataUsesCanonicalResponseContract() {
    const payload = taskBoardResponse({
        project: {id: 7, name: 'Gamma', slug: 'gamma', taskShort: 'GAM', ownerId: 2, isOwner: false, fields: []},
        columns: [
            {
                state: {id: 11, name: 'TODO', kind: 'todo', position: 2},
                tasks: [
                    taskBoardTask({
                        id: 101,
                        title: 'Canonical task',
                        priority: 3,
                        projectIdValue: 'GAM-101',
                        stateId: 11,
                        created: '2026-12-01 10:00:00',
                        hiddenDependencyCount: 2,
                        hasUnresolvedDecision: true,
                    }),
                ],
            },
            {
                state: {id: 15, name: 'Done', kind: 'done', position: 5},
                tasks: [],
                total: 12,
                hasMore: true,
            },
        ],
    });

    assertDeepEqual(normalizeBoardData(payload), {
        project: {id: 7, name: 'Gamma'},
        columns: [
            {
                state: {id: 11, name: 'TODO', kind: 'todo', position: 2},
                tasks: [{
                    id: 101,
                    title: 'Canonical task',
                    priority: 3,
                    projectIdValue: 'GAM-101',
                    stateId: 11,
                    created: '2026-12-01 10:00:00',
                    hiddenDependencyCount: 2,
                    hasUnresolvedDecision: true,
                }],
                hasMore: false,
            },
            {
                state: {id: 15, name: 'Done', kind: 'done', position: 5},
                tasks: [],
                hasMore: true,
            },
        ],
    }, 'the canonical board response should normalize into ordered columns');

    const invalid = normalizeBoardData({
        project: {id: 7, name: 'Gamma'},
        columns: [
            {
                state: {id: 11, name: 'TODO', kind: 'todo', position: 2},
                tasks: [{
                    id: 101,
                    title: 'Legacy task',
                    project_id_value: 'OLD-101',
                    state_id: 15,
                    hidden_dependency_count: 4,
                    has_unresolved_decision: true,
                }],
                has_more: true,
            },
            {state: {id: 12, name: 'WIP', kind: 'wip', position: 3}, tasks: {items: [taskBoardTask()]}},
        ],
    });
    assertEqual(invalid.columns[0].tasks[0].projectIdValue, '',
        'snake_case task aliases must not populate canonical fields');
    assertEqual(invalid.columns[0].tasks[0].stateId, undefined,
        'the column state id must not fill a missing task stateId');
    assertEqual(invalid.columns[0].tasks[0].hiddenDependencyCount, 0);
    assertFalse(invalid.columns[0].tasks[0].hasUnresolvedDecision);
    assertFalse(invalid.columns[0].hasMore, 'snake_case has_more must not populate hasMore');
    assertEqual(invalid.columns[1].tasks.length, 0, 'an items task wrapper must not be accepted');

    const wrapped = normalizeBoardData({
        board: {
            project: {id: 1, name: 'Wrapped'},
            columns: [{state: {id: 11, name: 'TODO', kind: 'todo', position: 2}, tasks: []}],
        },
        states: [{id: 11, name: 'TODO', kind: 'todo', position: 2}],
        tasks: {11: [taskBoardTask()]},
    });
    assertEqual(wrapped.project.name, '', 'a response.board wrapper must not be accepted');
    assertEqual(wrapped.columns.length, 0, 'legacy states/tasks fallback payloads must not be accepted');
}

export async function testNormalizeColumnPageExtractsCanonicalStateColumn() {
    const pageTasks = doneTasks(211, 2);
    const rejectedTasksPage = rejectedTasks(311, 1);
    const payload = taskBoardResponse({
        columns: [
            {
                state: BOARD_STATES[0],
                tasks: [card(101, 'Refine the board', 'ALP-101', 11)],
            },
            {
                state: BOARD_STATES[2],
                tasks: pageTasks,
                total: 22,
                hasMore: true,
            },
            {
                state: BOARD_STATES[3],
                tasks: rejectedTasksPage,
                total: 21,
                hasMore: false,
            },
        ],
    });

    assertDeepEqual(normalizeColumnPage(payload, 15), {
        tasks: pageTasks.map((task) => ({
            id: task.id,
            title: task.title,
            priority: task.priority,
            projectIdValue: task.projectIdValue,
            stateId: task.stateId,
            created: task.created,
            hiddenDependencyCount: 0,
            hasUnresolvedDecision: false,
        })),
        hasMore: true,
    }, 'the next page should come from the matching canonical column state id');
    assertEqual(normalizeColumnPage(payload, 16).tasks.length, 1);
    assertFalse(normalizeColumnPage(payload, 16).hasMore);
    assertDeepEqual(normalizeColumnPage(payload, 99), {tasks: [], hasMore: false},
        'an unknown state id should yield an empty page');
    assertDeepEqual(normalizeColumnPage({tasks: pageTasks, hasMore: true}, 15), {tasks: [], hasMore: false},
        'a bare legacy page payload must not be accepted');
    assertDeepEqual(normalizeColumnPage(payload), {tasks: [], hasMore: false},
        'a missing state id must not fall back to the Done column');
}

export async function testBoardAndPanelReadsUseViewSignalAndAbortOnCleanup() {
    const controller = new AbortController();
    const boardDeferred = deferred();
    const detailDeferred = deferred();
    const commentsDeferred = deferred();
    const cleanups = [];
    const fetchMock = mockFetch((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return projectListResponse();
        }
        if (path === '/api/projects/1/board') {
            return boardDeferred.promise;
        }
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            return detailDeferred.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return commentsDeferred.promise;
        }
        return {status: 204};
    });
    const restore = useFetch(fetchMock);
    const view = createProjectBoardView({
        session: {getUser: () => testUser()},
        navigate: () => {},
        query: new URLSearchParams({project: '1', task: '101'}),
        signal: controller.signal,
        onCleanup: (cleanup) => cleanups.push(cleanup),
    });
    document.getElementById('test-fixture').append(view);
    try {
        await settle(2);
        const sidebarCall = fetchMock.calls.find((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects'
        ));
        const boardCall = fetchMock.calls.find((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/1/board'
        ));
        const detailCall = fetchMock.calls.find((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
        ));
        assertTrue(sidebarCall !== undefined, 'the sidebar should load projects');
        assertEqual(sidebarCall.options.signal, controller.signal,
            'sidebar project reads should use the view signal');
        assertTrue(boardCall !== undefined, 'the board should load its columns');
        assertEqual(boardCall.options.signal, controller.signal,
            'board reads should use the view signal');
        assertTrue(detailCall !== undefined, 'opening a task should load its detail');
        assertTrue(detailCall.options.signal instanceof AbortSignal,
            'the task panel detail read should receive a signal');
        assertEqual(detailCall.options.signal.aborted, false);

        detailDeferred.resolve({status: 200, body: boardTaskDetail()});
        await settle();
        const commentsCall = fetchMock.calls.find((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/comments'
        ));
        assertTrue(commentsCall !== undefined, 'the task panel should load comments');
        assertTrue(commentsCall.options.signal instanceof AbortSignal,
            'the task panel comments read should receive a signal');

        for (const cleanup of cleanups.splice(0).reverse()) {
            cleanup();
        }
        controller.abort();
        assertEqual(detailCall.options.signal.aborted, true,
            'cleanup should abort the panel read signal');
        boardDeferred.resolve({status: 500, body: null});
        commentsDeferred.resolve({status: 500, body: null});
        await settle();

        const boardMessage = view.querySelector('.project-board-content .form-message');
        assertEqual(boardMessage?.hidden, true,
            'a stale board error after cleanup must not show an error banner');
        assertEqual(view.querySelector('.project-task-panel'), null,
            'cleanup should remove the task panel');
    } finally {
        boardDeferred.resolve({status: 200, body: boardResponse()});
        detailDeferred.resolve({status: 200, body: boardTaskDetail()});
        commentsDeferred.resolve({status: 200, body: {comments: []}});
        for (const cleanup of cleanups.splice(0).reverse()) {
            cleanup();
        }
        view.remove();
        restore();
    }
}

export async function testHostileBoardValuesRenderAsText() {
    const hostileProjectName = '<script>window.__hostileBoard = 1</script><img src=x onerror="window.__hostileBoard = 1">';
    const hostileState = '"><svg/onload="window.__hostileBoard = 1">state';
    const hostileTaskTitle = '<script>window.__hostileBoard = 1</script><img src=x onerror="window.__hostileBoard = 1">Task';
    const hostileProjectIdValue = '"><b>ALP-101</b>';
    const response = taskBoardResponse({
        project: {id: 1, name: hostileProjectName},
        columns: [
            taskBoardColumn({
                state: {id: 11, name: hostileState, kind: 'custom', position: 1},
                tasks: [card(101, hostileTaskTitle, hostileProjectIdValue, 11)],
            }),
        ],
        states: [{id: 11, name: hostileState, kind: 'custom', position: 1}],
    });
    const {view, restore} = await mountBoard((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects') {
            return {status: 200, body: {owned: [{id: 1, name: hostileProjectName}], assigned: []}};
        }
        if (path === '/api/projects/1/board') {
            return {status: 200, body: response};
        }
        return {status: 204};
    });
    try {
        assertEqual(view.querySelector('.project-board-column-title')?.textContent, hostileState);
        assertEqual(view.querySelector('.project-board-column')?.getAttribute('aria-label'), hostileState);
        assertEqual(view.querySelector('.project-board-card-title')?.textContent, hostileTaskTitle);
        assertEqual(view.querySelector('.project-board-card-id')?.textContent, hostileProjectIdValue);
        const addButton = view.querySelector('.project-board-add-task');
        assertEqual(addButton?.getAttribute('title'), `Add task to ${hostileState}`);
        assertEqual(addButton?.getAttribute('aria-label'), `Add task to ${hostileState}`);
        const sidebarLink = view.querySelector('.projects-sidebar-link');
        assertEqual(sidebarLink?.textContent, hostileProjectName);
        assertEqual(sidebarLink?.getAttribute('href'), '/projects/board?project=1');
        assertNoMarkup(view);
        assertInertAttributes(view);
        assertEqual(window.__hostileBoard, undefined, 'hostile board values must not execute');
    } finally {
        restore();
    }
}
