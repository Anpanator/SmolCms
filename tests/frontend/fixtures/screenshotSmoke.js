/**
 * Test-only fixture page for CDP screenshot smoke checks. It mounts real
 * application views against deterministic mocked API responses without
 * loading the app router or touching a backend. Importing this module boots
 * one view selected by the `view` query parameter and publishes readiness on
 * `window.__screenshotSmokeState`.
 */
import {AccessLevel} from '../../../public/js/accessLevel.js';
import {el} from '../../../public/js/dom.js';
import {createHeaderNav} from '../../../public/js/nav.js';
import {RoutePath} from '../../../public/js/routes.js';
import {createHomeView} from '../../../public/js/views/home.js';
import {createProjectBoardView} from '../../../public/js/views/projectBoard.js';
import {
    optionsDecision,
    taskBoardColumn,
    taskBoardResponse,
    taskBoardTask,
    taskComment,
    taskDetail,
    taskProject,
    taskRelatedTask,
} from './taskFixtures.js';

const state = window.__screenshotSmokeState;
const READY_TIMEOUT_MS = 5000;
const TASK_ID = 101;
const PROJECT_ID = 1;

const BOARD_STATES = Object.freeze([
    Object.freeze({id: 11, name: 'Refinement', kind: 'custom', position: 1}),
    Object.freeze({id: 12, name: 'TODO', kind: 'todo', position: 2}),
    Object.freeze({id: 13, name: 'WIP', kind: 'wip', position: 3}),
    Object.freeze({id: 15, name: 'Done', kind: 'done', position: 5}),
]);

const TASK_DESCRIPTION = [
    '## Release checklist',
    '',
    'Make **screenshots** reliable without *pixel matching*.',
    '',
    '- Board cards',
    '- Task panel',
    '- Editor toolbar',
    '',
    '> Keep the smoke checks fast.',
    '',
    '```',
    'const ready = true;',
    '```',
].join('\n');

function cloneStates(states = BOARD_STATES) {
    return states.map((entry) => ({...entry}));
}

function projectListResponse() {
    return {
        owned: [
            {id: 1, name: 'Alpha', slug: 'alpha', taskShort: 'ALP', ownerId: 7, isOwner: true, fields: []},
            {id: 2, name: 'Beta', slug: 'beta', taskShort: 'BET', ownerId: 7, isOwner: true, fields: []},
        ],
        assigned: [
            {id: 3, name: 'Gamma', slug: 'gamma', taskShort: 'GAM', ownerId: 4, isOwner: false, fields: []},
        ],
    };
}

function boardResponse() {
    const states = cloneStates();
    return taskBoardResponse({
        project: {
            id: PROJECT_ID,
            name: 'Alpha',
            slug: 'alpha',
            taskShort: 'ALP',
            ownerId: 7,
            isOwner: true,
            fields: [],
        },
        states,
        columns: [
            taskBoardColumn({
                state: states[0],
                tasks: [
                    taskBoardTask({
                        id: TASK_ID,
                        title: 'Polish task panel screenshots',
                        projectIdValue: 'ALP-101',
                        stateId: 11,
                        priority: 3,
                    }),
                ],
            }),
            taskBoardColumn({
                state: states[1],
                tasks: [
                    taskBoardTask({
                        id: 102,
                        title: 'Write screenshot assertions',
                        projectIdValue: 'ALP-102',
                        stateId: 12,
                        priority: 5,
                        hasUnresolvedDecision: true,
                    }),
                    taskBoardTask({
                        id: 103,
                        title: 'Check responsive layout metrics',
                        projectIdValue: 'ALP-103',
                        stateId: 12,
                        priority: 6,
                    }),
                ],
            }),
            taskBoardColumn({
                state: states[2],
                tasks: [
                    taskBoardTask({
                        id: 104,
                        title: 'Capture board and panel views',
                        projectIdValue: 'ALP-104',
                        stateId: 13,
                        priority: 4,
                    }),
                    taskBoardTask({
                        id: 105,
                        title: 'Verify editor toolbar rendering',
                        projectIdValue: 'ALP-105',
                        stateId: 13,
                        priority: 7,
                    }),
                ],
            }),
            taskBoardColumn({
                state: states[3],
                tasks: [
                    taskBoardTask({
                        id: 106,
                        title: 'Share deterministic fixtures',
                        projectIdValue: 'ALP-106',
                        stateId: 15,
                        priority: 2,
                    }),
                    taskBoardTask({
                        id: 107,
                        title: 'Document the smoke checks',
                        projectIdValue: 'ALP-107',
                        stateId: 15,
                        priority: 8,
                    }),
                ],
                total: 14,
                hasMore: true,
            }),
        ],
    });
}

function taskDetailResponse() {
    const states = cloneStates();
    const projectSummary = {
        projectId: PROJECT_ID,
        projectName: 'Alpha',
        slug: 'alpha',
        projectIdValue: 'ALP-101',
        stateId: 12,
        stateName: 'TODO',
        stateKind: 'todo',
        position: 2,
        states,
    };
    return taskDetail({
        id: TASK_ID,
        title: 'Polish task panel screenshots',
        description: TASK_DESCRIPTION,
        priority: 3,
        revision: 4,
        created: '2026-12-01 10:00:00',
        updated: '2026-12-02 14:30:00',
        projects: [taskProject(projectSummary)],
        dependencies: [
            taskRelatedTask({
                id: 102,
                title: 'Write screenshot assertions',
                projects: [
                    taskProject({
                        ...projectSummary,
                        projectIdValue: 'ALP-102',
                    }),
                ],
            }),
        ],
        dependents: [],
        hiddenDependencyCount: 0,
    });
}

function taskCommentsResponse() {
    return {
        comments: [
            taskComment({
                id: 201,
                taskId: TASK_ID,
                authorId: 7,
                authorDisplayName: 'Alice Reviewer',
                body: 'Verified **layout** and `editor` rendering.',
                created: '2026-12-02 14:35:00',
                updated: '2026-12-02 14:35:00',
                edited: false,
                canEdit: true,
                canDelete: true,
                decision: null,
            }),
            taskComment({
                id: 202,
                taskId: TASK_ID,
                authorId: 8,
                authorDisplayName: 'Bob Maintainer',
                body: 'Decision recorded for **review**.',
                created: '2026-12-02 15:00:00',
                updated: '2026-12-02 15:00:00',
                edited: false,
                canEdit: false,
                canDelete: false,
                decision: optionsDecision(),
            }),
        ],
    };
}

function thumbnailSvg(index) {
    const palettes = [
        ['#2f6690', '#3a7ca5', '#d9dcd6'],
        ['#8a5a00', '#e68a00', '#f4f1ea'],
        ['#1e6b3a', '#8fd6a4', '#272b31'],
        ['#4a6da7', '#9dbcf9', '#f4f1ea'],
        ['#b3261e', '#ff9b93', '#2b2b26'],
        ['#6f6a5e', '#d8d2c4', '#ffffff'],
        ['#35578c', '#4a6da7', '#efe9dd'],
        ['#2b6f72', '#68c3c7', '#20201d'],
    ];
    const [dark, mid, light] = palettes[index % palettes.length];
    const shift = index * 31;
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="320" height="240" viewBox="0 0 320 240">
        <rect width="320" height="240" fill="${light}"/>
        <rect x="${24 + (shift % 40)}" y="28" width="272" height="184" rx="18" fill="${dark}"/>
        <circle cx="${110 + shift}" cy="118" r="52" fill="${mid}"/>
        <path d="M36 196 L128 ${92 + (shift % 50)} L210 176 L284 116" fill="none" stroke="${light}" stroke-width="12" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>`;
    return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`;
}

function homeResponse() {
    return {
        images: Array.from({length: 8}, (_, index) => ({
            id: index + 1,
            thumbSrc: thumbnailSvg(index),
            status: index === 2 ? 'pending_review' : 'accepted',
        })),
        page: 1,
        perPage: 20,
        total: 38,
        tags: [
            {name: 'nature', imageCount: 4},
            {name: 'landscape', imageCount: 3},
            {name: 'architecture', imageCount: 2},
            {name: 'abstract', imageCount: 2},
            {name: 'night', imageCount: 1},
        ],
    };
}

function createSessionStub() {
    const user = {id: 7, displayName: 'Alice Reviewer', accessLevel: AccessLevel.MOD};
    return {
        getUser: () => user,
        getQuickTagsEnabled: () => false,
        getTheme: () => 'light',
        subscribe: () => () => {},
        refresh: async () => {},
        setUser: () => {},
        setTheme: () => {},
    };
}

function syncHeaderHeight(header) {
    const update = () => {
        document.documentElement.style.setProperty(
            '--site-header-height',
            `${header.getBoundingClientRect().height}px`,
        );
    };
    update();
    const observer = new ResizeObserver(update);
    observer.observe(header);
}

function mountShell(activePath) {
    const root = document.getElementById('smoke-root');
    const session = createSessionStub();
    const headerNav = createHeaderNav({
        session,
        navigate: () => {},
        root: document.documentElement,
    });
    headerNav.setActive(activePath);
    const header = el('header', {className: 'site-header', children: headerNav.element});
    const main = el('main', {className: 'view-container'});
    root.replaceChildren(header, main);
    syncHeaderHeight(header);
    return {header, main, headerNav};
}

async function renderHome() {
    const {main} = mountShell(RoutePath.START_PAGE);
    const view = createHomeView({
        navigate: () => {},
        query: new URLSearchParams(),
    });
    main.append(view);
    document.title = 'Home - SmolCms';
    await waitFor(() => {
        const tiles = [...view.querySelectorAll('.grid a.tile')];
        return tiles.length === 8
            && tiles.every((tile) => {
                const image = tile.querySelector('img.tile-image');
                return image !== null && image.complete && image.naturalWidth > 0;
            })
            && view.querySelectorAll('.sidebar .tags-link').length === 5;
    }, 'home tiles and thumbnails');
}

async function renderBoard(openTask) {
    const {main} = mountShell(RoutePath.PROJECT_BOARD);
    const query = new URLSearchParams(openTask
        ? `project=${PROJECT_ID}&task=${TASK_ID}`
        : `project=${PROJECT_ID}`);
    const view = createProjectBoardView({
        navigate: () => {},
        syncUrl: () => {},
        query,
        autoRefreshIntervalMs: 60_000,
    });
    main.append(view);
    document.title = openTask ? 'Task ALP-101 - SmolCms' : 'Project board - SmolCms';
    await waitFor(() => {
        if (document.querySelectorAll('.projects-sidebar-link').length !== 3) {
            return false;
        }
        if (document.querySelectorAll('.project-board-column').length !== 4) {
            return false;
        }
        if (document.querySelectorAll('.project-board-card').length !== 7) {
            return false;
        }
        if (!openTask) {
            return true;
        }
        const panel = document.querySelector('.project-task-panel');
        if (panel === null) {
            return false;
        }
        return panel.querySelectorAll('.project-task-comment').length === 2
            && panel.querySelector('.wysiwyg-surface') !== null
            && panel.querySelector('.project-task-edit-form') !== null;
    }, openTask ? 'project board with task panel' : 'project board');
    return view;
}

async function renderTask() {
    await renderBoard(true);
    await settle();
}

async function renderEditor() {
    await renderBoard(true);
    const panel = document.querySelector('.project-task-panel');
    const section = document.querySelector('.project-task-description-section');
    if (panel === null || section === null) {
        throw new Error('The editor view requires a rendered description section.');
    }
    const panelRect = panel.getBoundingClientRect();
    const sectionRect = section.getBoundingClientRect();
    panel.scrollTop += sectionRect.top - panelRect.top - 96;
    await settle();
    await waitFor(() => {
        const toolbar = document.querySelector('.project-task-description-section .wysiwyg-toolbar');
        const surface = document.querySelector('.project-task-description-section .wysiwyg-surface');
        if (toolbar === null || surface === null) {
            return false;
        }
        const panelBox = panel.getBoundingClientRect();
        const surfaceBox = surface.getBoundingClientRect();
        const toolbarBox = toolbar.getBoundingClientRect();
        return surfaceBox.height > 80
            && toolbarBox.height > 0
            && toolbarBox.top >= panelBox.top
            && surfaceBox.top >= panelBox.top;
    }, 'description editor scrolled into view');
    await settle();
}

function jsonResponse(status, body) {
    return new Response(JSON.stringify(body), {
        status,
        headers: {'Content-Type': 'application/json'},
    });
}

function installFetchMock() {
    window.fetch = async (input, options = {}) => {
        const rawUrl = typeof input === 'string' ? input : input.url;
        const url = new URL(rawUrl, 'http://screenshot-smoke.invalid');
        const method = String(options.method ?? 'GET').toUpperCase();
        const label = `${method} ${url.pathname}${url.search}`;
        state.requests.push(label);
        if (method !== 'GET') {
            state.unexpectedRequests.push(label);
            return jsonResponse(405, {error: 'Unexpected mutation in screenshot fixture.'});
        }
        if (url.pathname === '/api/images' && url.search === '?page=1') {
            return jsonResponse(200, homeResponse());
        }
        if (url.pathname === '/api/projects' && url.search === '') {
            return jsonResponse(200, projectListResponse());
        }
        if (url.pathname === `/api/projects/${PROJECT_ID}/board`) {
            return jsonResponse(200, boardResponse());
        }
        if (url.pathname === `/api/projects/tasks/${TASK_ID}`) {
            return jsonResponse(200, taskDetailResponse());
        }
        if (url.pathname === `/api/projects/tasks/${TASK_ID}/comments`) {
            return jsonResponse(200, taskCommentsResponse());
        }
        state.unexpectedRequests.push(label);
        throw new Error(`Unexpected screenshot fixture request: ${label}`);
    };
}

function nextFrame() {
    return new Promise((resolve) => requestAnimationFrame(resolve));
}

async function settle() {
    await document.fonts.ready;
    await nextFrame();
    await nextFrame();
}

async function waitFor(predicate, label) {
    const deadline = performance.now() + READY_TIMEOUT_MS;
    while (!predicate()) {
        if (performance.now() > deadline) {
            throw new Error(`Timed out waiting for ${label}.`);
        }
        await nextFrame();
    }
}

async function boot() {
    installFetchMock();
    const view = new URLSearchParams(window.location.search).get('view') ?? 'home';
    switch (view) {
        case 'home':
            await renderHome();
            break;
        case 'board':
            await renderBoard(false);
            break;
        case 'task':
            await renderTask();
            break;
        case 'editor':
            await renderEditor();
            break;
        default:
            throw new Error(`Unknown screenshot smoke view: ${view}`);
    }
    await settle();
    if (state.unexpectedRequests.length > 0) {
        throw new Error(`Unexpected requests: ${state.unexpectedRequests.join(', ')}`);
    }
    if (state.errors.length > 0) {
        throw new Error(`Fixture errors: ${state.errors.join('; ')}`);
    }
    state.view = view;
    state.status = 'ready';
}

boot().catch((error) => {
    state.status = 'error';
    state.error = error?.stack ?? String(error);
});
