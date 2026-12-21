/**
 * Representative production board + open task panel fixture used by the
 * CDP performance/coverage budget checks. It mounts the real header, sidebar,
 * board, task panel, comments, and stylesheet with deterministic API fixtures.
 */
import {createHeaderNav} from '../../../public/js/nav.js';
import {createSession} from '../../../public/js/session.js';
import {createProjectBoardView} from '../../../public/js/views/projectBoard.js';
import {mockFetch, sessionResponse, testUser, useFetch} from '../mocks.js';
import {
    taskBoardColumn,
    taskBoardResponse,
    taskBoardTask,
    taskComment,
    taskDetail,
    taskProject,
    taskRelatedTask,
} from './taskFixtures.js';

const STATES = [
    {id: 11, name: 'Refinement', kind: 'custom', position: 1},
    {id: 12, name: 'TODO', kind: 'todo', position: 2},
    {id: 15, name: 'Done', kind: 'done', position: 5},
    {id: 16, name: 'Rejected', kind: 'rejected', position: 6},
];

function boardTask(id, title, stateId, priority = 5) {
    return taskBoardTask({
        id,
        title,
        projectIdValue: `ALP-${id}`,
        stateId,
        priority,
    });
}

function tasks(start, count, stateId) {
    return Array.from({length: count}, (_, index) => {
        const id = start + index;
        return boardTask(id, `Board task ${id}`, stateId, (index % 9) + 1);
    });
}

function boardResponse() {
    return taskBoardResponse({
        states: STATES.map((state) => ({...state})),
        columns: [
            taskBoardColumn({state: {...STATES[0]}, tasks: tasks(101, 4, 11)}),
            taskBoardColumn({state: {...STATES[1]}, tasks: tasks(201, 6, 12)}),
            taskBoardColumn({
                state: {...STATES[2]},
                tasks: tasks(301, 10, 15),
                total: 11,
                hasMore: true,
            }),
            taskBoardColumn({
                state: {...STATES[3]},
                tasks: tasks(401, 10, 16),
                total: 11,
                hasMore: true,
            }),
        ],
    });
}

function comments() {
    return Array.from({length: 5}, (_, index) => taskComment({
        id: 501 + index,
        body: `Review note ${index + 1} with enough text to wrap inside the task panel.`,
    }));
}

function taskDetailResponse() {
    return taskDetail({
        title: 'Refine the board',
        description: 'Check the representative board and open task panel layout budget.',
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-101',
            stateId: 11,
            stateName: 'Refinement',
            stateKind: 'custom',
            position: 1,
            states: STATES,
        })],
        dependencies: [taskRelatedTask({
            id: 102,
            title: 'Board dependency',
            projects: [taskProject({
                projectId: 1,
                projectName: 'Alpha',
                slug: 'alpha',
                projectIdValue: 'ALP-102',
                stateId: 12,
                stateName: 'TODO',
                stateKind: 'todo',
                position: 2,
                states: STATES,
            })],
        })],
    });
}

function responseFor(url) {
    const path = new URL(url, 'http://localhost').pathname;
    if (path === '/api/session') {
        return sessionResponse(testUser({displayName: 'Performance Tester'}));
    }
    if (path === '/api/projects') {
        return {status: 200, body: {owned: [{id: 1, name: 'Alpha'}], assigned: []}};
    }
    if (path === '/api/projects/1/board') {
        return {status: 200, body: boardResponse()};
    }
    if (path === '/api/projects/tasks/101') {
        return {status: 200, body: taskDetailResponse()};
    }
    if (path === '/api/projects/tasks/101/comments') {
        return {status: 200, body: {comments: comments()}};
    }
    return {status: 204};
}

async function waitFor(predicate, message, timeoutMs = 5000) {
    const deadline = performance.now() + timeoutMs;
    while (!predicate()) {
        if (performance.now() >= deadline) {
            throw new Error(`Performance fixture timed out: ${message}`);
        }
        await new Promise((resolve) => setTimeout(resolve, 10));
    }
}

async function nextFrames() {
    await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
}

window.__performanceHarnessReady = (async () => {
    const fetchMock = mockFetch(responseFor);
    useFetch(fetchMock);
    const session = createSession();
    await session.load();

    const app = document.getElementById('app');
    const nav = createHeaderNav({session, navigate: () => {}});
    const header = document.createElement('header');
    header.className = 'site-header';
    header.append(nav.element);
    const viewContainer = document.createElement('main');
    viewContainer.className = 'view-container';
    const view = createProjectBoardView({
        session,
        navigate: () => {},
        query: new URLSearchParams('project=1&task=101'),
        autoRefreshIntervalMs: 600000,
    });
    viewContainer.append(view);
    app.append(header, viewContainer);
    document.documentElement.style.setProperty(
        '--site-header-height',
        `${header.getBoundingClientRect().height}px`,
    );

    await waitFor(
        () => document.querySelectorAll('.project-board-card').length === 30
            && document.querySelector('.project-task-panel') !== null
            && document.querySelectorAll('.project-task-comments > li').length === 5,
        'board cards, task panel, and comments should render',
    );
    await nextFrames();
    await new Promise((resolve) => setTimeout(resolve, 0));

    return {
        cards: document.querySelectorAll('.project-board-card').length,
        comments: document.querySelectorAll('.project-task-comments > li').length,
    };
})();
