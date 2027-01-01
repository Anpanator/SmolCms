/**
 * Project board rendering and response normalization. The board is a
 * horizontally scrollable set of state columns; Done and Rejected are
 * paginated through the `loadColumnPage` callback supplied by the page.
 * Importing this module has no side effects.
 */
import {el} from '../dom.js';
import {
    clearMessage,
    createMessageBox,
    showMessage,
} from '../forms.js';

const DONE_PAGE_SIZE = 10;

function asArray(value) {
    return Array.isArray(value) ? value : [];
}

function asObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value) ? value : {};
}

function asText(value, fallback = '') {
    return typeof value === 'string' ? value : fallback;
}

function asCount(value) {
    return Number.isSafeInteger(value) && value > 0 ? value : 0;
}

function normalizeActiveTaskId(value) {
    return value === undefined || value === null || value === '' ? null : String(value);
}

function normalizeState(source, index) {
    const state = asObject(source);
    return {
        id: state.id,
        name: asText(state.name),
        kind: asText(state.kind).toLowerCase(),
        position: Number.isFinite(state.position) ? state.position : index,
    };
}

function normalizeTask(task) {
    const source = asObject(task);
    return {
        id: source.id,
        title: asText(source.title),
        priority: source.priority,
        projectIdValue: asText(source.projectIdValue),
        stateId: source.stateId,
        created: source.created,
        hiddenDependencyCount: asCount(source.hiddenDependencyCount),
        hasUnresolvedDecision: source.hasUnresolvedDecision === true,
    };
}

/**
 * Normalizes the canonical `GET /api/projects/{id}/board` response
 * `{project, states, columns: [{state, tasks, total, hasMore}]}` into ordered
 * columns.
 *
 * @param {*} payload
 * @returns {{
 *   project: {id: *, name: string},
 *   columns: Array<{state: *, tasks: Array<*>, hasMore: boolean}>
 * }}
 */
export function normalizeBoardData(payload) {
    const board = asObject(payload);
    const project = asObject(board.project);
    return {
        project: {id: project.id, name: asText(project.name)},
        columns: asArray(board.columns).map((column, index) => {
            const source = asObject(column);
            const state = normalizeState(source.state, index);
            return {
                state,
                tasks: asArray(source.tasks).map(normalizeTask),
                hasMore: source.hasMore === true,
            };
        }),
    };
}

/**
 * Extracts the next page for one paginated column from the canonical board
 * response.
 *
 * @param {*} payload
 * @param {*} [stateId]
 * @returns {{tasks: Array<*>, hasMore: boolean}}
 */
export function normalizeColumnPage(payload, stateId) {
    if (stateId === undefined || stateId === null || stateId === '') {
        return {tasks: [], hasMore: false};
    }
    const normalized = normalizeBoardData(payload);
    const matched = normalized.columns.find((entry) => String(entry.state.id) === String(stateId));
    return {tasks: matched?.tasks ?? [], hasMore: matched?.hasMore ?? false};
}

function createCard(task, activeTaskId = null) {
    const taskId = task.id ?? '';
    const isActive = activeTaskId !== null && String(taskId) === String(activeTaskId);
    const metaChildren = [
        el('span', {className: 'project-board-card-id', children: task.projectIdValue}),
    ];
    if (task.hasUnresolvedDecision) {
        metaChildren.push(el('span', {
            className: 'project-board-card-decision',
            attributes: {
                title: 'This task has an unresolved decision',
                'aria-label': 'Unresolved decision',
            },
            children: 'Decision needed',
        }));
    }
    const card = el('article', {
        className: isActive
            ? 'project-board-card project-board-card--active'
            : 'project-board-card',
        attributes: {
            'data-task-id': taskId,
            draggable: 'true',
            title: 'Drag to another column',
            ...(isActive ? {'aria-current': 'true'} : {}),
        },
        children: el('button', {
            className: 'project-board-card-button',
            attributes: {type: 'button'},
            children: [
                el('span', {className: 'project-board-card-title', children: task.title || `Task #${taskId}`}),
                el('span', {className: 'project-board-card-meta', children: metaChildren}),
            ],
        }),
    });
    return card;
}

function createColumn(column, onCreateTask, activeTaskId) {
    const tasksElement = el('div', {
        className: 'project-board-column-tasks',
        children: column.tasks.length > 0
            ? column.tasks.map((task) => createCard(task, activeTaskId))
            : el('p', {className: 'project-board-empty', children: 'No tasks.'}),
    });
    const count = el('span', {
        className: 'project-board-column-count',
        attributes: {'aria-label': `${column.tasks.length} tasks`},
        children: String(column.tasks.length),
    });
    const addButton = el('button', {
        className: 'project-board-add-task',
        attributes: {
            type: 'button',
            'data-state-id': column.state.id ?? '',
            title: `Add task to ${column.state.name || 'state'}`,
            'aria-label': `Add task to ${column.state.name || 'state'}`,
        },
        children: '+',
    });
    addButton.addEventListener('click', () => {
        if (addButton.disabled) {
            return;
        }
        addButton.disabled = true;
        void Promise.resolve(onCreateTask(column.state.id)).finally(() => {
            if (addButton.isConnected) {
                addButton.disabled = false;
            }
        });
    });
    const showMore = column.hasMore
        ? el('button', {
            className: 'button project-board-show-more',
            attributes: {type: 'button'},
            children: 'Load more',
        })
        : null;
    const element = el('section', {
        className: `project-board-column project-board-column--${column.state.kind || 'custom'}`,
        attributes: {
            'data-state-id': column.state.id ?? '',
            'data-state-kind': column.state.kind,
            'aria-label': column.state.name,
        },
        children: [
            el('div', {
                className: 'project-board-column-header',
                children: [
                    el('h2', {className: 'project-board-column-title', children: column.state.name || 'State'}),
                    el('div', {
                        className: 'project-board-column-actions',
                        children: [count, addButton],
                    }),
                ],
            }),
            tasksElement,
            ...(showMore === null ? [] : [showMore]),
        ],
    });
    return {
        column,
        element,
        tasksElement,
        count,
        showMore,
    };
}

/**
 * Builds the board content area. `loadColumnPage(stateId, offset, isCurrentRender)`
 * must return the next board response (or null when the request failed or its
 * originating render was replaced);
 * `onOpenTask(taskId)` is called for card clicks. Filtering lives in the
 * Projects sidebar.
 *
 * @param {{
 *   onOpenTask?: (taskId: *, card: HTMLElement) => void,
 *   loadColumnPage?: (stateId: *, offset: number, isCurrentRender?: () => boolean) => Promise<*>,
 *   onCreateTask?: (stateId: *) => Promise<*>|*,
 *   onMoveTask?: (taskId: *, stateId: *) => Promise<boolean>|boolean,
 *   activeTaskId?: *,
 * }} [options]
 */
export function createProjectBoard({
    onOpenTask = () => {},
    loadColumnPage = async () => null,
    onCreateTask = async () => {},
    onMoveTask = async () => false,
    activeTaskId = null,
} = {}) {
    const message = createMessageBox();
    const columnsElement = el('div', {className: 'project-board-columns'});
    const element = el('section', {
        className: 'content project-board-content',
        children: [message, columnsElement],
    });
    let renderedColumns = [];
    let dragged = null;
    let moving = false;
    let loadingPages = 0;
    let renderGeneration = 0;
    let suppressClickUntil = 0;
    const idleCallbacks = new Set();
    // A rebuilt board keeps the columns' horizontal and per-column vertical
    // positions unless the page explicitly resets them for a new project or
    // search.
    let pendingScrollLeft = null;
    let pendingColumnScrollTops = null;
    let pendingFocus = null;
    let pendingFocusCaptured = false;
    let currentActiveTaskId = normalizeActiveTaskId(activeTaskId);

    function columnScrollKey(state, index) {
        const id = state?.id;
        return id === undefined || id === null || id === ''
            ? `index:${index}`
            : `id:${String(id)}`;
    }

    function captureColumnScrollTops() {
        const scrollTops = new Map();
        renderedColumns.forEach((rendered, index) => {
            if (columnsElement.contains(rendered.element)) {
                scrollTops.set(
                    columnScrollKey(rendered.column.state, index),
                    rendered.tasksElement.scrollTop,
                );
            }
        });
        return scrollTops;
    }

    function captureBoardFocus() {
        const active = document.activeElement;
        if (!(active instanceof HTMLElement) || !columnsElement.contains(active)) {
            return null;
        }
        const card = active.closest('.project-board-card');
        if (card !== null && active.classList.contains('project-board-card-button')) {
            return {
                taskId: card.getAttribute('data-task-id'),
                stateId: null,
                selector: '.project-board-card-button',
            };
        }
        const column = active.closest('.project-board-column');
        if (column === null) {
            return null;
        }
        const selector = ['.project-board-add-task', '.project-board-show-more']
            .find((candidate) => active.classList.contains(candidate.slice(1)));
        return selector === undefined ? null : {
            taskId: null,
            stateId: column.getAttribute('data-state-id'),
            selector,
        };
    }

    function restoreBoardViewState(state, scrollLeft, columnScrollTops) {
        columnsElement.scrollLeft = scrollLeft;
        renderedColumns.forEach((rendered, index) => {
            const key = columnScrollKey(rendered.column.state, index);
            if (columnScrollTops.has(key)) {
                rendered.tasksElement.scrollTop = columnScrollTops.get(key);
            }
        });
        if (state.focus !== null) {
            const collection = state.focus.taskId !== null
                ? columnsElement.querySelectorAll('.project-board-card')
                : columnsElement.querySelectorAll('.project-board-column');
            const key = state.focus.taskId !== null ? 'taskId' : 'stateId';
            const attribute = state.focus.taskId !== null ? 'data-task-id' : 'data-state-id';
            const container = [...collection].find((entry) => (
                entry.getAttribute(attribute) === String(state.focus[key])
            ));
            container?.querySelector(state.focus.selector)?.focus({preventScroll: true});
        }
        window.scrollTo(state.pageX, state.pageY);
    }

    columnsElement.addEventListener('click', (event) => {
        if (Date.now() < suppressClickUntil) {
            return;
        }
        const target = event.target;
        if (!(target instanceof Element)) {
            return;
        }
        const card = target.closest('.project-board-card');
        if (card === null || !columnsElement.contains(card)) {
            return;
        }
        onOpenTask(card.getAttribute('data-task-id'), card);
    });

    columnsElement.addEventListener('dragstart', (event) => {
        const card = targetCard(event.target);
        const column = card?.closest('.project-board-column');
        if (card === null || column === null) {
            return;
        }
        dragged = {
            taskId: card.getAttribute('data-task-id'),
            fromStateId: column.getAttribute('data-state-id'),
        };
        card.classList.add('project-board-card--dragging');
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', dragged.taskId ?? '');
        }
    });

    columnsElement.addEventListener('dragend', (event) => {
        targetCard(event.target)?.classList.remove('project-board-card--dragging');
        clearDragOver();
        dragged = null;
        suppressClickUntil = Date.now() + 250;
        flushIdleCallbacks();
    });

    columnsElement.addEventListener('dragover', (event) => {
        const column = targetColumn(event.target);
        if (dragged === null || column === null) {
            return;
        }
        if (column.getAttribute('data-state-id') === dragged.fromStateId) {
            clearDragOver();
            return;
        }
        event.preventDefault();
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'move';
        }
        setDragOver(column);
    });

    columnsElement.addEventListener('dragleave', (event) => {
        const column = targetColumn(event.target);
        if (column === null
            || (event.relatedTarget instanceof Node && column.contains(event.relatedTarget))
        ) {
            return;
        }
        column.classList.remove('project-board-column--drag-over');
    });

    columnsElement.addEventListener('drop', (event) => {
        const column = targetColumn(event.target);
        if (dragged === null || column === null) {
            return;
        }
        event.preventDefault();
        const taskId = dragged.taskId;
        const fromStateId = dragged.fromStateId;
        const targetStateId = column.getAttribute('data-state-id');
        clearDragOver();
        dragged = null;
        suppressClickUntil = Date.now() + 250;
        if (moving
            || taskId === null
            || taskId === ''
            || targetStateId === null
            || targetStateId === ''
            || targetStateId === fromStateId
        ) {
            flushIdleCallbacks();
            return;
        }
        moving = true;
        void Promise.resolve(onMoveTask(taskId, targetStateId)).finally(() => {
            moving = false;
            flushIdleCallbacks();
        });
    });

    function targetCard(target) {
        if (!(target instanceof Element)) {
            return null;
        }
        const card = target.closest('.project-board-card');
        return card !== null && columnsElement.contains(card) ? card : null;
    }

    function targetColumn(target) {
        if (!(target instanceof Element)) {
            return null;
        }
        const column = target.closest('.project-board-column');
        return column !== null && columnsElement.contains(column) ? column : null;
    }

    function setDragOver(column) {
        for (const entry of columnsElement.querySelectorAll('.project-board-column--drag-over')) {
            if (entry !== column) {
                entry.classList.remove('project-board-column--drag-over');
            }
        }
        column.classList.add('project-board-column--drag-over');
    }

    function clearDragOver() {
        for (const entry of columnsElement.querySelectorAll('.project-board-column--drag-over')) {
            entry.classList.remove('project-board-column--drag-over');
        }
    }

    function whenIdle(callback) {
        if (!isBusy()) {
            callback();
            return;
        }
        idleCallbacks.add(callback);
    }

    function flushIdleCallbacks() {
        if (isBusy() || idleCallbacks.size === 0) {
            return;
        }
        const callbacks = [...idleCallbacks];
        idleCallbacks.clear();
        for (const callback of callbacks) {
            callback();
        }
    }

    function setLoading(text = 'Loading board…') {
        if (pendingScrollLeft === null) {
            pendingScrollLeft = columnsElement.scrollLeft;
        }
        if (pendingColumnScrollTops === null) {
            pendingColumnScrollTops = captureColumnScrollTops();
        }
        if (!pendingFocusCaptured) {
            pendingFocus = captureBoardFocus();
            pendingFocusCaptured = true;
        }
        clearMessage(message);
        columnsElement.replaceChildren(el('p', {className: 'project-board-status', children: text}));
    }

    function resetScroll() {
        pendingScrollLeft = 0;
        pendingColumnScrollTops = new Map();
        columnsElement.scrollLeft = 0;
        for (const rendered of renderedColumns) {
            rendered.tasksElement.scrollTop = 0;
        }
    }

    function setMessage(text, kind = 'error') {
        showMessage(message, text, kind);
    }

    function setActiveTask(taskId) {
        currentActiveTaskId = normalizeActiveTaskId(taskId);
        for (const card of columnsElement.querySelectorAll('.project-board-card')) {
            const isActive = currentActiveTaskId !== null
                && card.getAttribute('data-task-id') === currentActiveTaskId;
            card.classList.toggle('project-board-card--active', isActive);
            if (isActive) {
                card.setAttribute('aria-current', 'true');
            } else {
                card.removeAttribute('aria-current');
            }
        }
    }

    function render(
        payload,
        {
            activeTaskId: selectedTaskId = currentActiveTaskId,
            contentRefresh = false,
            preserveMessage = false,
        } = {},
    ) {
        const data = normalizeBoardData(payload);
        renderGeneration++;
        currentActiveTaskId = normalizeActiveTaskId(selectedTaskId);
        const scrollLeft = contentRefresh
            ? columnsElement.scrollLeft
            : pendingScrollLeft ?? columnsElement.scrollLeft;
        pendingScrollLeft = null;
        const applyTimeColumnScrollTops = captureColumnScrollTops();
        const columnScrollTops = contentRefresh && applyTimeColumnScrollTops.size > 0
            ? applyTimeColumnScrollTops
            : pendingColumnScrollTops ?? applyTimeColumnScrollTops;
        pendingColumnScrollTops = null;
        const active = document.activeElement;
        const focus = !contentRefresh && pendingFocusCaptured
            && (active === null || active === document.body || active === document.documentElement)
            ? pendingFocus
            : captureBoardFocus();
        const viewState = {pageX: window.scrollX, pageY: window.scrollY, focus};
        pendingFocus = null;
        pendingFocusCaptured = false;
        if (!preserveMessage) {
            clearMessage(message);
        }
        renderedColumns = [];
        columnsElement.replaceChildren();
        if (data.columns.length === 0) {
            columnsElement.append(el('p', {className: 'project-board-status', children: 'No board columns.'}));
            restoreBoardViewState(viewState, scrollLeft, columnScrollTops);
            return;
        }

        for (const column of data.columns) {
            const rendered = createColumn(column, onCreateTask, currentActiveTaskId);
            renderedColumns.push(rendered);
            columnsElement.append(rendered.element);
            if (rendered.showMore !== null) {
                rendered.showMore.addEventListener('click', () => void loadMore(rendered));
            }
        }
        restoreBoardViewState(viewState, scrollLeft, columnScrollTops);
    }

    function findRenderedColumn(stateId) {
        const hasStateId = stateId !== undefined && stateId !== null && stateId !== '';
        return (hasStateId
                ? renderedColumns.find((entry) => String(entry.column.state.id) === String(stateId))
                : undefined)
            ?? renderedColumns.find((entry) => entry.column.state.kind === 'done')
            ?? null;
    }

    function appendColumnPage(payload, stateId) {
        const rendered = findRenderedColumn(stateId);
        if (rendered === null || payload === null || payload === undefined) {
            return;
        }
        const page = normalizeColumnPage(payload, rendered.column.state.id);
        if (page.tasks.length > 0) {
            rendered.tasksElement.querySelector('.project-board-empty')?.remove();
            for (const task of page.tasks) {
                rendered.tasksElement.append(createCard(task, currentActiveTaskId));
            }
        }
        rendered.column.tasks.push(...page.tasks);
        rendered.count.textContent = String(rendered.column.tasks.length);
        rendered.count.setAttribute('aria-label', `${rendered.column.tasks.length} tasks`);
        rendered.column.hasMore = page.hasMore;
        if (!page.hasMore && rendered.showMore !== null) {
            rendered.showMore.remove();
            rendered.showMore = null;
        }
    }

    async function loadMore(rendered) {
        if (rendered.loading === true || rendered.showMore === null) {
            return;
        }
        const generation = renderGeneration;
        const isCurrentRender = () => generation === renderGeneration
            && rendered.element.isConnected
            && renderedColumns.includes(rendered);
        rendered.loading = true;
        loadingPages++;
        const button = rendered.showMore;
        button.disabled = true;
        button.textContent = 'Loading…';
        try {
            const payload = await loadColumnPage(
                rendered.column.state.id,
                rendered.column.tasks.length,
                isCurrentRender,
            );
            if (isCurrentRender()) {
                appendColumnPage(payload, rendered.column.state.id);
            }
        } finally {
            rendered.loading = false;
            loadingPages--;
            if (button.isConnected) {
                button.disabled = false;
                button.textContent = 'Load more';
            }
            flushIdleCallbacks();
        }
    }

    function isBusy() {
        return dragged !== null || moving || loadingPages > 0;
    }

    function findTask(taskId) {
        const key = normalizeActiveTaskId(taskId);
        if (key === null) {
            return null;
        }
        for (const rendered of renderedColumns) {
            const match = rendered.column.tasks.find(
                (task) => normalizeActiveTaskId(task.id) === key,
            );
            if (match !== undefined) {
                return match;
            }
        }
        return null;
    }

    return {
        element,
        render,
        setLoading,
        setMessage,
        setActiveTask,
        appendColumnPage,
        resetScroll,
        isBusy,
        whenIdle,
        findTask,
    };
}

export {DONE_PAGE_SIZE};
