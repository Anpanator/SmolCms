/**
 * Project board page: the shared Projects sidebar plus the state board. A card
 * opens the task panel in a third grid column; closing the panel releases the
 * space again. Importing this module has no side effects.
 */
import {defaultApi} from '../api.js';
import {el} from '../dom.js';
import {messageForStatus} from '../forms.js';
import {projectApiPath, projectBoardHref, projectTaskHref, RoutePath} from '../routes.js';
import {createProjectBoard, DONE_PAGE_SIZE} from '../projects/board.js';
import {createProjectsSidebar} from '../projects/sidebar.js';
import {createTaskPanel} from '../projects/taskPanel.js';

export const AUTO_REFRESH_INTERVAL_MS = 10_000;
export const AUTO_REFRESH_STORAGE_KEY = 'smolcms.project-board.auto-refresh';
const AUTO_REFRESH_STORAGE_VALUE = '1';

function resolveSessionStorage() {
    try {
        return globalThis.sessionStorage ?? null;
    } catch {
        return null;
    }
}

function readAutoRefreshPreference(storage) {
    if (typeof storage?.getItem !== 'function') {
        return false;
    }
    try {
        return storage.getItem(AUTO_REFRESH_STORAGE_KEY) === AUTO_REFRESH_STORAGE_VALUE;
    } catch {
        return false;
    }
}

function writeAutoRefreshPreference(storage, enabled) {
    try {
        if (enabled) {
            storage?.setItem?.(AUTO_REFRESH_STORAGE_KEY, AUTO_REFRESH_STORAGE_VALUE);
        } else {
            storage?.removeItem?.(AUTO_REFRESH_STORAGE_KEY);
        }
    } catch {
        // Browser storage can be unavailable or full; the in-memory toggle still works.
    }
}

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
 *   syncUrl?: ((path: string, options?: {replace?: boolean}) => *)|null,
 *   query?: URLSearchParams|string,
 *   autoRefreshIntervalMs?: number,
 *   setIntervalFn?: (callback: () => void, delay: number) => *,
 *   clearIntervalFn?: (timerId: *) => void,
 *   api?: {get: Function, postJson: Function},
 *   storage?: Storage|null,
 *   signal?: AbortSignal|null,
 *   onCleanup?: (cleanup: () => void) => void,
 *   onBeforeNavigate?: (guard: Function) => void,
 * }} [context]
 * @returns {HTMLElement}
 */
export function createProjectBoardView({
    navigate = () => {},
    syncUrl = null,
    query = new URLSearchParams(window.location.search),
    autoRefreshIntervalMs = AUTO_REFRESH_INTERVAL_MS,
    setIntervalFn = (callback, delay) => window.setInterval(callback, delay),
    clearIntervalFn = (timerId) => window.clearInterval(timerId),
    api = defaultApi,
    storage = resolveSessionStorage(),
    signal = null,
    onCleanup = () => {},
    onBeforeNavigate = () => {},
} = {}) {
    const {get, postJson} = api;
    const params = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const projectId = parseProjectId(params.get('project'));
    const initialTaskId = parseProjectId(params.get('task'));
    let panel = null;
    let activeTaskId = null;
    let filters = {q: ''};
    let resetScrollOnLoad = false;
    const initialAutoRefresh = projectId !== null && readAutoRefreshPreference(storage);
    let autoRefreshEnabled = initialAutoRefresh;
    let autoRefreshTimer = null;
    let boardLoading = 0;
    let boardRequestId = 0;
    let sidebarRequestId = 0;
    let boardMessageGeneration = 0;
    let panelActionId = 0;
    const sidebar = createProjectsSidebar({
        activeProjectId: projectId,
        search: projectId === null ? null : {
            onSubmit: (query) => void changeBoardSearch(query),
        },
        autoRefresh: projectId === null ? null : {
            enabled: initialAutoRefresh,
            onChange: (enabled) => setAutoRefresh(enabled),
        },
    });

    const board = createProjectBoard({
        activeTaskId: initialTaskId,
        onOpenTask: (taskId) => openTask(taskId),
        loadColumnPage: (stateId, offset, isCurrentRender) => loadColumnPage(offset, isCurrentRender),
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
    layout.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('.project-task-close') !== null) {
            panelActionId++;
        }
    });

    onCleanup(cleanupView);
    onBeforeNavigate(guardNavigation);
    void loadSidebar();
    if (projectId === null) {
        board.setMessage('Choose a project to view its board.');
    } else {
        void loadBoard();
        if (initialTaskId !== null) {
            void openTask(initialTaskId, {pushHistory: false});
        }
        startAutoRefreshTimer();
    }

    return page;

    function cleanupView() {
        panelActionId++;
        stopAutoRefreshTimer();
        panel?.cancel();
        panel = null;
    }

    function guardNavigation(target) {
        const currentPanel = panel;
        if (currentPanel === null) {
            return true;
        }
        const operation = panelActionId;
        return currentPanel.flush({discardAction: () => navigate(target)}).then((saved) => {
            // DELETE and other panel actions invalidate navigations that were
            // already pending when they started, just as they invalidate selections.
            return saved && operation === panelActionId;
        });
    }

    async function changeBoardSearch(query) {
        const focusTarget = document.activeElement;
        const operation = ++panelActionId;
        const currentPanel = panel;
        const clearTaskUrl = () => {
            if (currentPanel !== null) {
                updateTaskUrl(projectId === null ? null : projectBoardHref(projectId), true);
            }
        };
        if (currentPanel !== null) {
            const closed = await currentPanel.close({
                notify: false,
                discardAction: () => {
                    clearTaskUrl();
                    return changeBoardSearch(query);
                },
            });
            if (!closed || operation !== panelActionId || signal?.aborted) {
                return;
            }
        }
        if (operation !== panelActionId || signal?.aborted) {
            return;
        }
        clearTaskUrl();
        filters = {q: query};
        resetScrollOnLoad = true;
        await loadBoard();
        if (operation === panelActionId && !signal?.aborted
            && focusTarget instanceof HTMLElement
            && focusTarget !== document.body && focusTarget !== document.documentElement) {
            const fallback = sidebar.element.querySelector('.projects-sidebar-search-input');
            const target = focusTarget.isConnected ? focusTarget : fallback;
            target?.focus({preventScroll: true});
        }
    }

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
            if (signal?.aborted) {
                return;
            }
            await openTask(task?.id);
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showError(error);
        }
    }

    function showError(error, conflictMessage = undefined) {
        boardMessageGeneration++;
        board.setMessage(messageForStatus(error?.status ?? 0, conflictMessage));
    }

    async function loadSidebar() {
        const currentRequest = ++sidebarRequestId;
        try {
            const data = await get(RoutePath.API_PROJECTS, {signal});
            if (signal?.aborted || currentRequest !== sidebarRequestId) {
                return;
            }
            sidebar.setProjects(data?.owned, data?.assigned);
        } catch (error) {
            if (signal?.aborted || currentRequest !== sidebarRequestId) {
                return;
            }
            showError(error);
        }
    }

    function setAutoRefresh(enabled) {
        autoRefreshEnabled = enabled === true;
        writeAutoRefreshPreference(storage, autoRefreshEnabled);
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

    async function loadBoard({silent = false, contentRefresh = false} = {}) {
        if (projectId === null) {
            return;
        }
        const currentRequest = ++boardRequestId;
        const messageGeneration = boardMessageGeneration;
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
            const data = await get(boardUrl(projectId, 0, filters), {signal});
            if (signal?.aborted || currentRequest !== boardRequestId
                || (silent && !contentRefresh && board.isBusy())) {
                return;
            }
            const applyData = () => {
                if (signal?.aborted || currentRequest !== boardRequestId) {
                    return;
                }
                // Read selection, view state, and error ordering at application
                // time. Fresh content must not erase a newer operation error.
                board.render(data, {
                    activeTaskId,
                    contentRefresh,
                    preserveMessage: contentRefresh && messageGeneration !== boardMessageGeneration,
                });
            };
            if (contentRefresh && board.isBusy()) {
                board.whenIdle(() => {
                    try {
                        applyData();
                    } catch (error) {
                        if (!signal?.aborted && currentRequest === boardRequestId) {
                            showError(error);
                        }
                    }
                });
                return;
            }
            applyData();
        } catch (error) {
            if (signal?.aborted || currentRequest !== boardRequestId) {
                return;
            }
            showError(error);
        } finally {
            boardLoading--;
        }
    }

    async function loadColumnPage(offset, isCurrentRender = () => true) {
        try {
            const data = await get(boardUrl(projectId, offset, filters), {signal});
            return signal?.aborted || !isCurrentRender() ? null : data;
        } catch (error) {
            if (signal?.aborted || !isCurrentRender()) {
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
        const currentPanel = panel;
        const externalMutation = currentPanel !== null && String(activeTaskId) === String(taskId)
            ? currentPanel.beginExternalMutation()
            : null;
        try {
            if (externalMutation !== null) {
                const operation = panelActionId;
                const flushed = await currentPanel.flushForMutation();
                if (!flushed || signal?.aborted || panel !== currentPanel
                    || operation !== panelActionId || externalMutation.isSuperseded()) {
                    return false;
                }
            }
            const data = await postJson(projectApiPath(RoutePath.API_PROJECT_TASK_STATE, {
                projectId,
                taskId,
            }), {stateId: Number(stateId)}).finally(() => {
                // Board refreshes are response processing, not a sent
                // mutation, and must not hold the reconciliation barrier.
                externalMutation?.settle();
            });
            if (signal?.aborted) {
                return false;
            }
            await loadBoard();
            if (panel !== null && String(activeTaskId) === String(taskId)) {
                panel.syncState(
                    taskId,
                    projectId,
                    stateId,
                    data,
                    panel === currentPanel ? externalMutation : null,
                );
            }
            return true;
        } catch (error) {
            if (signal?.aborted) {
                return false;
            }
            const hiddenDependencyCount = board.findTask(taskId)?.hiddenDependencyCount ?? 0;
            showError(
                error,
                hiddenDependencyCount > 0
                    ? 'This transition is blocked by dependencies you cannot see.'
                    : 'This transition is blocked by unfinished dependencies.',
            );
            return false;
        } finally {
            externalMutation?.settle();
        }
    }

    async function openTask(taskId, {pushHistory = true} = {}) {
        const operation = ++panelActionId;
        const parsedTaskId = parseProjectId(taskId);
        if (parsedTaskId === null) {
            return false;
        }
        if (panel !== null && panel.element.isConnected
            && String(activeTaskId) === String(parsedTaskId)) {
            panel.keepOpen();
            panel.element.focus({preventScroll: true});
            return true;
        }
        const previousPanel = panel;
        if (previousPanel !== null) {
            const closed = await previousPanel.close({
                notify: false,
                discardAction: () => {
                    if (panel === previousPanel) {
                        panel = null;
                    }
                    return openTask(parsedTaskId, {pushHistory});
                },
            });
            if (!closed || operation !== panelActionId || signal?.aborted) {
                return false;
            }
            if (panel === previousPanel) {
                panel = null;
            }
        }
        if (operation !== panelActionId || signal?.aborted) {
            return false;
        }
        const newPanel = createTaskPanel({
            taskId: parsedTaskId,
            projectId,
            signal,
            onOpenTask: openRelatedTask,
            onDeleteStart: () => {
                if (panel === newPanel) {
                    panelActionId++;
                }
            },
            onClose: () => {
                if (panel === newPanel) {
                    updateTaskUrl(projectId === null ? null : projectBoardHref(projectId), true);
                }
            },
            onTeardown: () => {
                if (panel !== newPanel) {
                    return;
                }
                panel = null;
                activeTaskId = null;
                board.setActiveTask(null);
                layout.classList.remove('project-board-layout--panel-open');
            },
            onChanged: (details = {}) => {
                const contentSave = details.contentSave === true;
                return loadBoard({silent: contentSave, contentRefresh: contentSave});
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
        return true;
    }

    function openRelatedTask(taskReference) {
        const targetProjectId = parseProjectId(taskReference?.projectId);
        const targetTaskId = parseProjectId(taskReference?.taskId);
        const href = projectTaskHref(targetProjectId, targetTaskId);
        if (href === null) {
            return undefined;
        }
        if (projectId !== null && String(targetProjectId) === String(projectId)) {
            if (String(activeTaskId) !== String(targetTaskId)) {
                return openTask(targetTaskId);
            }
            return undefined;
        }
        return navigate(href);
    }

    function updateTaskUrl(href, replace) {
        if (href === null) {
            return;
        }
        if (syncUrl !== null) {
            syncUrl(href, {replace});
            return;
        }
        try {
            history[replace ? 'replaceState' : 'pushState']({}, '', href);
        } catch {
            // The History API is unavailable on some origins, such as file://.
        }
    }
}
