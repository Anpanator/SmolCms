/**
 * Project board rendering and response normalization. The board is a
 * horizontally scrollable set of state columns; the done column is paginated
 * through the `loadDonePage` callback supplied by the page.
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

function firstValue(...values) {
    return values.find((value) => value !== undefined && value !== null);
}

function asBoolean(value, fallback = false) {
    if (value === true || value === 1 || value === '1' || value === 'true') {
        return true;
    }
    if (value === false || value === 0 || value === '0' || value === 'false') {
        return false;
    }
    return fallback;
}

function asText(value, fallback = '') {
    return typeof value === 'string' || typeof value === 'number' ? String(value) : fallback;
}

function normalizeState(source, index) {
    const state = asObject(source);
    return {
        id: firstValue(state.id, state.stateId, state.state_id),
        name: asText(firstValue(state.name, state.stateName, state.state_name), ''),
        kind: asText(firstValue(state.kind, state.stateKind, state.state_kind), '').toLowerCase(),
        position: Number.isFinite(Number(firstValue(state.position, state.statePosition, state.state_position)))
            ? Number(firstValue(state.position, state.statePosition, state.state_position))
            : index,
    };
}

function normalizeTask(item, columnState) {
    const wrapper = asObject(item);
    const task = asObject(wrapper.task);
    const membership = asObject(firstValue(wrapper.membership, wrapper.projectTask, wrapper.project_task));
    return {
        id: firstValue(task.id, task.taskId, wrapper.taskId, wrapper.id),
        title: asText(firstValue(task.title, wrapper.title), ''),
        projectIdValue: asText(firstValue(
            wrapper.projectIdValue,
            wrapper.project_id_value,
            membership.projectIdValue,
            membership.project_id_value,
            task.projectIdValue,
            task.project_id_value,
        ), ''),
        priority: firstValue(task.priority, wrapper.priority),
        created: firstValue(task.created, wrapper.created),
        stateId: firstValue(
            wrapper.stateId,
            wrapper.state_id,
            membership.stateId,
            membership.state_id,
            task.stateId,
            columnState?.id,
        ),
    };
}

function tasksFrom(value) {
    if (Array.isArray(value)) {
        return value;
    }
    const source = asObject(value);
    return asArray(source.items ?? source.tasks);
}

function tasksForState(flatTasks, state) {
    return asArray(flatTasks).filter((item) => {
        const wrapper = asObject(item);
        const membership = asObject(firstValue(wrapper.membership, wrapper.projectTask, wrapper.project_task));
        const task = asObject(wrapper.task);
        const stateId = firstValue(
            wrapper.stateId,
            wrapper.state_id,
            membership.stateId,
            membership.state_id,
            task.stateId,
            task.state_id,
        );
        return state.id !== undefined
            && stateId !== undefined
            && String(stateId) === String(state.id);
    });
}

function stateTasksFromMap(taskMap, state) {
    if (taskMap === null || typeof taskMap !== 'object' || Array.isArray(taskMap)) {
        return [];
    }
    const candidates = [state.id, state.name].filter((key) => key !== undefined && key !== null);
    for (const key of candidates) {
        if (Object.prototype.hasOwnProperty.call(taskMap, key)) {
            return tasksFrom(taskMap[key]);
        }
    }
    return [];
}

function boardRoot(payload) {
    const response = asObject(payload);
    return asObject(response.board ?? response);
}

/**
 * Normalizes the supported board response shapes into ordered columns:
 * `{project, columns: [{state, tasks, hasMore}]}`. A column may be either
 * `{state, tasks}` or a state object with an embedded `tasks` array. The
 * response may also use `states` plus a flat or state-keyed `tasks` collection.
 *
 * @param {*} payload
 * @returns {{
 *   project: {id: *, name: string},
 *   columns: Array<{state: *, tasks: Array<*>, hasMore: boolean}>
 * }}
 */
export function normalizeBoardData(payload) {
    const root = boardRoot(payload);
    const project = asObject(firstValue(root.project, payload?.project));
    const projectName = asText(firstValue(project.name, root.projectName), '');
    const projectId = firstValue(project.id, root.projectId);
    const donePage = asObject(root.done);
    let columns = asArray(root.columns).map((column, index) => {
        const source = asObject(column);
        const stateSource = firstValue(source.state, source.projectState, source.project_state);
        const state = stateSource !== undefined && stateSource !== null
            ? normalizeState(stateSource, index)
            : normalizeState(source, index);
        const taskPage = tasksFrom(source.tasks);
        return {
            state,
            tasks: taskPage.map((task) => normalizeTask(task, state)),
            hasMore: asBoolean(firstValue(
                source.hasMore,
                source.has_more,
                source.doneHasMore,
                source.done_has_more,
                asObject(source.tasks).hasMore,
                asObject(source.tasks).has_more,
            )),
        };
    });

    if (columns.length === 0 && asArray(root.states).length > 0) {
        const flatTasks = root.tasks;
        columns = asArray(root.states).map((stateSource, index) => {
            const state = normalizeState(stateSource, index);
            const embedded = tasksFrom(asObject(stateSource).tasks);
            const tasks = embedded.length > 0
                ? embedded
                : Array.isArray(flatTasks) || flatTasks === undefined || flatTasks === null
                    ? tasksForState(flatTasks, state)
                    : stateTasksFromMap(flatTasks, state);
            return {
                state,
                tasks: tasks.map((task) => normalizeTask(task, state)),
                hasMore: asBoolean(firstValue(
                    stateSource.hasMore,
                    stateSource.has_more,
                    stateSource.doneHasMore,
                    stateSource.done_has_more,
                    asObject(stateSource.tasks).hasMore,
                )),
            };
        });
    }

    if (columns.length === 0 && donePage.tasks !== undefined) {
        const state = normalizeState(firstValue(donePage.state, {kind: 'done', name: 'Done'}), 0);
        columns = [{
            state,
            tasks: tasksFrom(donePage.tasks).map((task) => normalizeTask(task, state)),
            hasMore: asBoolean(firstValue(donePage.hasMore, donePage.has_more)),
        }];
    }

    if (columns.length === 0 && root.tasks !== undefined) {
        const state = {id: undefined, name: 'Done', kind: 'done', position: 0};
        const taskPage = asObject(root.tasks);
        columns = [{
            state,
            tasks: tasksFrom(root.tasks).map((task) => normalizeTask(task, state)),
            hasMore: asBoolean(firstValue(
                root.hasMore,
                root.has_more,
                root.doneHasMore,
                root.done_has_more,
                taskPage.hasMore,
                taskPage.has_more,
            )),
        }];
    }

    const rootHasMore = firstValue(root.hasMore, root.has_more, root.doneHasMore, root.done_has_more);
    for (const column of columns) {
        if (column.state.kind === 'done' && rootHasMore !== undefined && column.hasMore === false) {
            column.hasMore = asBoolean(rootHasMore);
        }
    }

    return {
        project: {id: projectId, name: projectName},
        columns,
    };
}

/**
 * Extracts the next done page from a board response. This accepts the same
 * shapes as normalizeBoardData plus a bare `{tasks, hasMore}` page.
 *
 * @param {*} payload
 * @returns {{tasks: Array<*>, hasMore: boolean}}
 */
export function normalizeDonePage(payload) {
    const normalized = normalizeBoardData(payload);
    const done = normalized.columns.find((column) => column.state.kind === 'done')
        ?? normalized.columns.find((column) => column.state.name.toLowerCase() === 'done')
        ?? normalized.columns[0];
    const root = boardRoot(payload);
    const donePage = asObject(firstValue(root.done, payload?.done));
    return {
        tasks: done?.tasks ?? [],
        hasMore: done !== undefined
            ? done.hasMore
            : asBoolean(firstValue(donePage.hasMore, donePage.has_more, root.hasMore, root.doneHasMore)),
    };
}

function createCard(task) {
    const taskId = task.id ?? '';
    const card = el('article', {
        className: 'project-board-card',
        attributes: {'data-task-id': taskId},
        children: el('button', {
            className: 'project-board-card-button',
            attributes: {type: 'button'},
            children: [
                el('span', {className: 'project-board-card-title', children: task.title || `Task #${taskId}`}),
                el('span', {className: 'project-board-card-id', children: task.projectIdValue}),
            ],
        }),
    });
    return card;
}

function createColumn(column, onCreateTask) {
    const tasksElement = el('div', {
        className: 'project-board-column-tasks',
        children: column.tasks.length > 0
            ? column.tasks.map(createCard)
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
    const showMore = column.state.kind === 'done' && column.hasMore
        ? el('button', {
            className: 'button project-board-show-more',
            attributes: {type: 'button'},
            children: 'Show more',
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
 * Builds the board content area. `loadDonePage(offset)` must return the next
 * board response (or null when the request failed); `onOpenTask(taskId)` is
 * called for card clicks. Filtering lives in the Projects sidebar.
 *
 * @param {{
 *   onOpenTask?: (taskId: *, card: HTMLElement) => void,
 *   loadDonePage?: (offset: number) => Promise<*>,
 *   onCreateTask?: (stateId: *) => Promise<*>|*,
 * }} [options]
 */
export function createProjectBoard({
    onOpenTask = () => {},
    loadDonePage = async () => null,
    onCreateTask = async () => {},
} = {}) {
    const title = el('h1', {className: 'page-title project-board-title', children: 'Project board'});
    const projectName = el('p', {
        className: 'project-board-project-name',
        attributes: {hidden: 'hidden'},
    });
    const message = createMessageBox();
    const columnsElement = el('div', {className: 'project-board-columns'});
    const element = el('section', {
        className: 'content project-board-content',
        children: [
            el('div', {className: 'project-board-header', children: [title, projectName]}),
            message,
            columnsElement,
        ],
    });
    let doneColumn = null;
    let loadingDone = false;

    columnsElement.addEventListener('click', (event) => {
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

    function setLoading(text = 'Loading board…') {
        clearMessage(message);
        columnsElement.replaceChildren(el('p', {className: 'project-board-status', children: text}));
    }

    function setMessage(text, kind = 'error') {
        showMessage(message, text, kind);
    }

    function render(payload) {
        const data = normalizeBoardData(payload);
        const name = data.project.name;
        projectName.textContent = name;
        projectName.hidden = name === '';
        clearMessage(message);
        doneColumn = null;
        columnsElement.replaceChildren();
        if (data.columns.length === 0) {
            columnsElement.append(el('p', {className: 'project-board-status', children: 'No board columns.'}));
            return;
        }

        for (const [index, column] of data.columns.entries()) {
            const rendered = createColumn(column, onCreateTask);
            columnsElement.append(rendered.element);
            if (column.state.kind === 'done' || (column.state.kind === '' && index === data.columns.length - 1)) {
                doneColumn = rendered;
            }
            if (rendered.showMore !== null) {
                rendered.showMore.addEventListener('click', () => void loadMore(rendered));
            }
        }
    }

    function appendDonePage(payload) {
        if (doneColumn === null || payload === null || payload === undefined) {
            return;
        }
        const page = normalizeDonePage(payload);
        if (page.tasks.length > 0) {
            doneColumn.tasksElement.querySelector('.project-board-empty')?.remove();
            for (const task of page.tasks) {
                doneColumn.tasksElement.append(createCard(task));
            }
        }
        doneColumn.column.tasks.push(...page.tasks);
        doneColumn.count.textContent = String(doneColumn.column.tasks.length);
        doneColumn.count.setAttribute('aria-label', `${doneColumn.column.tasks.length} tasks`);
        doneColumn.column.hasMore = page.hasMore;
        if (!page.hasMore && doneColumn.showMore !== null) {
            doneColumn.showMore.remove();
            doneColumn.showMore = null;
        }
    }

    async function loadMore(rendered) {
        if (loadingDone || rendered.showMore === null) {
            return;
        }
        loadingDone = true;
        const button = rendered.showMore;
        button.disabled = true;
        button.textContent = 'Loading…';
        try {
            const payload = await loadDonePage(rendered.column.tasks.length);
            appendDonePage(payload);
        } finally {
            loadingDone = false;
            if (button.isConnected) {
                button.disabled = false;
                button.textContent = 'Show more';
            }
        }
    }

    return {element, render, setLoading, setMessage, appendDonePage};
}

export {DONE_PAGE_SIZE};
