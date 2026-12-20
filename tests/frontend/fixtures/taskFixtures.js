/**
 * Canonical task API fixtures matching the backend response shapes returned by
 * TaskService, ProjectService and TaskCommentService. Importing this module
 * has no side effects.
 */

export const TASK_STATES = Object.freeze([
    Object.freeze({id: 11, name: 'TODO', kind: 'todo', position: 2}),
    Object.freeze({id: 12, name: 'WIP', kind: 'wip', position: 3}),
    Object.freeze({id: 15, name: 'Done', kind: 'done', position: 5}),
    Object.freeze({id: 16, name: 'Rejected', kind: 'rejected', position: 6}),
]);

/** One entry of a task's `projects[]` summary list. */
export function taskProject({
    projectId = 1,
    projectName = 'Alpha',
    slug = undefined,
    projectIdValue = 'ALP-101',
    stateId = 11,
    stateName = 'TODO',
    stateKind = 'todo',
    position = 2,
    ...overrides
} = {}) {
    return {
        projectId,
        projectName,
        slug: slug ?? projectName.toLowerCase(),
        projectIdValue,
        stateId,
        stateName,
        stateKind,
        position,
        ...overrides,
    };
}

/** Related-task entry from `dependencies` or `dependents`. */
export function taskRelatedTask(overrides = {}) {
    const {
        projects = [taskProject({
            projectId: 2,
            projectName: 'Beta',
            slug: 'beta',
            projectIdValue: 'ALP-2',
            stateId: 21,
            stateName: 'WIP',
            stateKind: 'wip',
            position: 3,
        })],
        ...fields
    } = overrides;
    return {
        id: 102,
        title: 'Blocker',
        ...fields,
        projects,
    };
}

function defaultProjectStates() {
    return TASK_STATES.map((state) => ({...state}));
}

function defaultAvailableFields() {
    return [
        {
            id: 21,
            projectId: 1,
            name: 'Notes',
            fieldType: 'text',
            options: [],
            required: false,
            position: 0,
        },
        {
            id: 22,
            projectId: 1,
            name: 'Estimate',
            fieldType: 'number',
            options: [],
            required: false,
            position: 1,
        },
        {
            id: 23,
            projectId: 1,
            name: 'Due',
            fieldType: 'date',
            options: [],
            required: false,
            position: 2,
        },
        {
            id: 24,
            projectId: 1,
            name: 'Kind',
            fieldType: 'select',
            options: ['bug', 'feature'],
            required: false,
            position: 3,
        },
        {
            id: 25,
            projectId: 1,
            name: 'Blocked',
            fieldType: 'checkbox',
            options: [],
            required: false,
            position: 4,
        },
    ];
}

function defaultFieldValues() {
    return {
        21: 'note value',
        22: '5',
        23: '2026-12-31',
        24: 'bug',
        25: '1',
    };
}

/** Flat task-detail response shape. */
export function taskDetail(overrides = {}) {
    const {
        projects = [taskProject({states: defaultProjectStates()})],
        availableFields = defaultAvailableFields(),
        fieldValues = defaultFieldValues(),
        dependencies = [taskRelatedTask()],
        dependents = [],
        hiddenDependencyCount = 0,
        ...fields
    } = overrides;
    return {
        id: 101,
        title: 'Ship the board',
        description: 'Build the board and panel.',
        priority: 7,
        revision: 1,
        created: '2026-12-01 10:00:00',
        updated: '2026-12-01 10:00:00',
        ...fields,
        projects: projects.map((project) => (
            project.states === undefined
                ? {...project, states: defaultProjectStates()}
                : project
        )),
        fieldValues,
        dependencies,
        dependents,
        hiddenDependencyCount,
        availableFields,
    };
}

/** Task summary entry from `GET /api/projects/tasks/search`. */
export function taskSearchTask(overrides = {}) {
    const {
        projects = [taskProject()],
        fieldValues = {},
        ...fields
    } = overrides;
    return {
        id: 101,
        title: 'Ship the board',
        description: 'Build the board and panel.',
        priority: 7,
        revision: 1,
        created: '2026-12-01 10:00:00',
        updated: '2026-12-01 10:00:00',
        ...fields,
        projects,
        fieldValues,
    };
}

/** Board column task entry from `GET /api/projects/{id}/board`. */
export function taskBoardTask(overrides = {}) {
    return {
        id: 101,
        title: 'Refine the board',
        priority: 5,
        projectIdValue: 'ALP-101',
        stateId: 11,
        created: '2026-12-01 10:00:00',
        hiddenDependencyCount: 0,
        hasUnresolvedDecision: false,
        ...overrides,
    };
}

/** Project summary embedded in a board response. */
export function taskBoardProject(overrides = {}) {
    return {
        id: 1,
        name: 'Alpha',
        slug: 'alpha',
        taskShort: 'ALP',
        ownerId: 1,
        isOwner: true,
        fields: [],
        ...overrides,
    };
}

/** State column embedded in a board response. */
export function taskBoardColumn({
    state,
    tasks = [],
    total = tasks.length,
    hasMore = false,
} = {}) {
    return {state, tasks, total, hasMore: hasMore === true};
}

/** Full response from `GET /api/projects/{id}/board`. */
export function taskBoardResponse({
    project = {},
    states = null,
    columns = [],
} = {}) {
    const boardColumns = columns.map((column) => taskBoardColumn(column));
    return {
        project: taskBoardProject(project),
        states: states ?? boardColumns.map((column) => column.state),
        columns: boardColumns,
    };
}

/** Comment entry from the task comment endpoints. */
export function taskComment(overrides = {}) {
    return {
        id: 201,
        taskId: 101,
        authorId: 7,
        authorDisplayName: 'Alice',
        body: 'First comment',
        created: '2026-12-06 10:00:00',
        updated: '2026-12-06 10:00:00',
        edited: false,
        canEdit: true,
        canDelete: true,
        decision: null,
        ...overrides,
    };
}

/** Decision payload attached to a comment. */
export function taskDecision(overrides = {}) {
    return {
        type: 'options',
        status: 'undecided',
        canDecide: true,
        options: [
            {id: 301, label: 'Approve', text: 'First plan', position: 0},
            {id: 302, label: 'Reject', text: 'Second plan', position: 1},
        ],
        chosenOptionId: null,
        decidedById: null,
        decidedByDisplayName: null,
        decidedAt: null,
        ...overrides,
    };
}

export function simpleDecision(overrides = {}) {
    return taskDecision({
        type: 'simple',
        options: [
            {id: 301, label: 'Approve', text: null, position: 0},
            {id: 302, label: 'Reject', text: null, position: 1},
        ],
        ...overrides,
    });
}

export function optionsDecision(overrides = {}) {
    return taskDecision({
        options: [
            {id: 311, label: 'Alpha', text: 'First plan', position: 0},
            {id: 312, label: 'Beta', text: 'Second plan', position: 1},
        ],
        ...overrides,
    });
}
