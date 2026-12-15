/**
 * Project board page: the shared Projects sidebar plus the state board. A card
 * opens the task panel in a third grid column; closing the panel releases the
 * space again. Importing this module has no side effects.
 */
import {get, postJson} from '../api.js';
import {el} from '../dom.js';
import {messageForStatus} from '../forms.js';
import {projectApiPath, projectBoardHref, projectTaskHref, RoutePath} from '../routes.js';
import {createProjectBoard, DONE_PAGE_SIZE} from '../projects/board.js';
import {createProjectsSidebar} from '../projects/sidebar.js';
import {createTaskPanel} from '../projects/taskPanel.js';

export const AUTO_REFRESH_INTERVAL_MS = 10_000;

function parseProjectId(value) {
    const projectId = Number(value);
    return Number.isSafeInteger(projectId) && projectId > 0 ? projectId : null;
}

function boardUrl(projectId, doneOffset = 0, filters = {q: ''}) {
    const path = projectApiPath(RoutePath.API_PROJECT_BOARD, {projectId});
    const params = new URLSearchParams({
        doneLimit: String(DONE_PAGE_SIZE),
        doneOffset: String(doneOffset),
    });
    if (filters.q !== '') {
        params.set('q', filters.q);
    }
    return `${path}?${params}`;
}

/**
 * @param {{
 *   session?: *,
 *   navigate?: (path: string) => void,
 *   query?: URLSearchParams|string,
 *   autoRefreshIntervalMs?: number,
 *   setIntervalFn?: (callback: () => void, delay: number) => *,
 *   clearIntervalFn?: (timerId: *) => void,
 *   signal?: AbortSignal|null,
 *   onCleanup?: (cleanup: () => void) => void,
 * }} [context]
 * @returns {HTMLElement}
 */
export function createProjectBoardView({
    navigate = () => {},
    query = new URLSearchParams(window.location.search),
    autoRefreshIntervalMs = AUTO_REFRESH_INTERVAL_MS,
    setIntervalFn = (callback, delay) => window.setInterval(callback, delay),
    clearIntervalFn = (timerId) => window.clearInterval(timerId),
    signal = null,
    onCleanup = () => {},
} = {}) {
    const params = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const projectId = parseProjectId(params.get('project'));
    const initialTaskId = parseProjectId(params.get('task'));
    let panel = null;
    let activeTaskId = null;
    let filters = {q: ''};
    let resetScrollOnLoad = false;
    let autoRefreshEnabled = false;
    let autoRefreshTimer = null;
    let boardLoading = 0;
    let boardRequestId = 0;
    const sidebar = createProjectsSidebar({
        activeProjectId: projectId,
        search: projectId === null ? null : {
            onSubmit: (query) => {
                filters = {q: query};
                resetScrollOnLoad = true;
                void loadBoard();
            },
        },
        autoRefresh: projectId === null ? null : {
            onChange: (enabled) => setAutoRefresh(enabled),
        },
    });

    const board = createProjectBoard({
        activeTaskId: initialTaskId,
        onOpenTask: (taskId) => openTask(taskId),
        loadColumnPage: (stateId, offset) => loadColumnPage(offset),
        onCreateTask: (stateId) => createEmptyTask(stateId),
        onMoveTask: (taskId, stateId) => moveTask(taskId, stateId),
    });
    const layout = el('div', {
        className: 'layout project-board-layout',
        attributes: {tabindex: '-1', 'aria-label': 'Project board'},
        children: [sidebar.element, board.element],
    });
    const page = el('section', {
        className: 'page project-board-page',
        children: layout,
    });

    onCleanup(stopAutoRefreshTimer);
    void loadSidebar();
    if (projectId === null) {
        board.setMessage('Choose a project to view its board.');
    } else {
        void loadBoard();
        if (initialTaskId !== null) {
            openTask(initialTaskId, {pushHistory: false});
        }
    }

    return page;

    async function createEmptyTask(stateId) {
        if (projectId === null) {
            return;
        }
        try {
            const task = await postJson(RoutePath.API_PROJECT_TASKS, {
                title: '',
                description: '',
                priority: 10,
                projectIds: [projectId],
                initialStates: {[projectId]: stateId},
            });
            if (signal?.aborted) {
                return;
            }
            await loadBoard();
            await loadSidebar();
            if (signal?.aborted) {
                return;
            }
            openTask(task?.id);
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showError(error);
        }
    }

    function showError(error, conflictMessage = undefined) {
        board.setMessage(messageForStatus(error?.status ?? 0, conflictMessage));
    }

    async function loadSidebar() {
        try {
            const data = await get(RoutePath.API_PROJECTS);
            if (signal?.aborted) {
                return;
            }
            sidebar.setProjects(data?.owned, data?.assigned);
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showError(error);
        }
    }

    function setAutoRefresh(enabled) {
        autoRefreshEnabled = enabled === true;
        if (autoRefreshEnabled) {
            startAutoRefreshTimer();
        } else {
            stopAutoRefreshTimer();
        }
    }

    function startAutoRefreshTimer() {
        if (autoRefreshTimer !== null || !autoRefreshEnabled || projectId === null) {
            return;
        }
        autoRefreshTimer = setIntervalFn(() => void autoRefreshTick(), autoRefreshIntervalMs);
    }

    function stopAutoRefreshTimer() {
        if (autoRefreshTimer === null) {
            return;
        }
        clearIntervalFn(autoRefreshTimer);
        autoRefreshTimer = null;
    }

    async function autoRefreshTick() {
        if (signal?.aborted || !autoRefreshEnabled) {
            stopAutoRefreshTimer();
            return;
        }
        if (!page.isConnected) {
            autoRefreshEnabled = false;
            stopAutoRefreshTimer();
            return;
        }
        if (boardLoading > 0 || board.isBusy()) {
            return;
        }
        await loadBoard({silent: true});
    }

    async function loadBoard({silent = false} = {}) {
        if (projectId === null) {
            return;
        }
        const currentRequest = ++boardRequestId;
        const shouldResetScroll = resetScrollOnLoad;
        resetScrollOnLoad = false;
        boardLoading++;
        try {
            if (shouldResetScroll) {
                board.resetScroll();
            }
            if (!silent) {
                board.setLoading();
            }
            const data = await get(boardUrl(projectId, 0, filters));
            if (signal?.aborted || currentRequest !== boardRequestId || (silent && board.isBusy())) {
                return;
            }
            board.render(data, {activeTaskId});
        } catch (error) {
            if (signal?.aborted || currentRequest !== boardRequestId) {
                return;
            }
            showError(error);
        } finally {
            boardLoading--;
        }
    }

    async function loadColumnPage(offset) {
        try {
            const data = await get(boardUrl(projectId, offset, filters));
            return signal?.aborted ? null : data;
        } catch (error) {
            if (signal?.aborted) {
                return null;
            }
            showError(error);
            return null;
        }
    }

    async function moveTask(taskId, stateId) {
        if (projectId === null) {
            return false;
        }
        try {
            const data = await postJson(projectApiPath(RoutePath.API_PROJECT_TASK_STATE, {
                projectId,
                taskId,
            }), {stateId: Number(stateId)});
            if (signal?.aborted) {
                return false;
            }
            await loadBoard();
            await loadSidebar();
            if (panel !== null && String(activeTaskId) === String(taskId)) {
                panel.syncState(taskId, projectId, stateId, data);
            }
            return true;
        } catch (error) {
            if (signal?.aborted) {
                return false;
            }
            const hiddenDependencyCount = board.findTask(taskId)?.hiddenDependencyCount ?? 0;
            board.setMessage(messageForStatus(
                error?.status ?? 0,
                hiddenDependencyCount > 0
                    ? 'This transition is blocked by dependencies you cannot see.'
                    : 'This transition is blocked by unfinished dependencies.',
            ));
            return false;
        }
    }

    function openTask(taskId, {pushHistory = true} = {}) {
        const parsedTaskId = parseProjectId(taskId);
        if (parsedTaskId === null) {
            return;
        }
        if (panel !== null && String(activeTaskId) === String(parsedTaskId)) {
            panel.element.focus({preventScroll: true});
            return;
        }
        if (panel !== null) {
            const previousPanel = panel;
            panel = null;
            previousPanel.close();
        }
        const newPanel = createTaskPanel({
            taskId: parsedTaskId,
            projectId,
            onOpenTask: openRelatedTask,
            onClose: () => {
                if (panel !== newPanel) {
                    return;
                }
                panel = null;
                activeTaskId = null;
                board.setActiveTask(null);
                layout.classList.remove('project-board-layout--panel-open');
                updateTaskUrl(projectId === null ? null : projectBoardHref(projectId), true);
            },
            onChanged: () => {
                void loadBoard();
                void loadSidebar();
            },
        });
        panel = newPanel;
        activeTaskId = parsedTaskId;
        board.setActiveTask(parsedTaskId);
        layout.append(panel.element);
        layout.classList.add('project-board-layout--panel-open');
        if (pushHistory) {
            updateTaskUrl(projectTaskHref(projectId, parsedTaskId), false);
        }
        panel.element.focus({preventScroll: true});
    }

    function openRelatedTask(taskReference) {
        const targetProjectId = parseProjectId(taskReference?.projectId);
        const targetTaskId = parseProjectId(taskReference?.taskId);
        const href = projectTaskHref(targetProjectId, targetTaskId);
        if (href === null) {
            return;
        }
        if (projectId !== null && String(targetProjectId) === String(projectId)) {
            if (String(activeTaskId) !== String(targetTaskId)) {
                openTask(targetTaskId);
            }
            return;
        }
        navigate(href);
    }

    function updateTaskUrl(href, replace) {
        if (href === null) {
            return;
        }
        try {
            history[replace ? 'replaceState' : 'pushState']({}, '', href);
        } catch {
            // The History API is unavailable on some origins, such as file://.
        }
    }
}
