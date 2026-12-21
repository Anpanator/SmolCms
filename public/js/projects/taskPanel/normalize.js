/**
 * Pure response normalizers, suggestion builders, formatters, and form-value
 * helpers for the task panel. Importing this module has no side effects.
 */

export function asArray(value) {
    return Array.isArray(value) ? value : [];
}

export function asObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value) ? value : {};
}

export function asText(value, fallback = '') {
    return typeof value === 'string' ? value : fallback;
}

export function positiveInteger(value) {
    const number = Number(value);
    return Number.isSafeInteger(number) && number > 0 ? number : null;
}

function nonNegativeInteger(value) {
    const number = Number(value);
    return Number.isSafeInteger(number) && number >= 0 ? number : 0;
}

function suggestionId(value) {
    if ((typeof value !== 'number' && typeof value !== 'string')
        || (typeof value === 'string' && !/^[0-9]+$/.test(value.trim()))) {
        return null;
    }
    const id = Number(value);
    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

function compareSuggestionNames(left, right) {
    const leftName = left.name.toLowerCase();
    const rightName = right.name.toLowerCase();
    if (leftName < rightName) {
        return -1;
    }
    if (leftName > rightName) {
        return 1;
    }
    return left.id - right.id;
}

export const SUGGESTION_LIMIT = 5;

/**
 * Builds sorted, exclusion-filtered project suggestions from a
 * `GET /api/projects` response.
 */
export function buildProjectSuggestions(payload, excludedProjectIds) {
    const data = asObject(payload);
    const suggestions = [...asArray(data.owned), ...asArray(data.assigned)]
        .map((project) => {
            const source = asObject(project);
            const id = suggestionId(source.id);
            const name = asText(source.name, '');
            const taskShort = asText(source.taskShort, '');
            return id === null || excludedProjectIds.has(String(id))
                ? null
                : {id, name, label: `${name} (${taskShort})`};
        })
        .filter((suggestion) => suggestion !== null);
    suggestions.sort(compareSuggestionNames);
    return suggestions.slice(0, SUGGESTION_LIMIT);
}

export function taskSuggestionDetails(task, activeProjectId) {
    const source = asObject(task);
    const id = suggestionId(source.id);
    const projects = asArray(source.projects)
        .map((project) => {
            const membership = asObject(project);
            const projectId = suggestionId(membership.projectId);
            return projectId === null ? null : {
                projectId,
                name: asText(membership.projectName, ''),
                projectIdValue: asText(membership.projectIdValue, ''),
            };
        })
        .filter((membership) => membership !== null);
    projects.sort((left, right) => compareSuggestionNames(
        {id: left.projectId, name: left.name},
        {id: right.projectId, name: right.name},
    ));
    const activeProject = activeProjectId === null || activeProjectId === undefined
        ? null
        : String(activeProjectId);
    const membership = projects.find((project) => String(project.projectId) === activeProject)
        ?? projects[0]
        ?? null;
    return {
        id,
        title: asText(source.title, ''),
        projectId: membership?.projectId ?? null,
        projectIdValue: membership?.projectIdValue ?? '',
    };
}

export function taskSuggestionLabel(task, activeProjectId) {
    const details = taskSuggestionDetails(task, activeProjectId);
    const reference = details.projectIdValue || `Task #${details.id ?? '?'}`;
    return `${reference} / ${details.title}`;
}

/**
 * Builds ordered, exclusion-filtered task suggestions from a
 * `GET /api/projects/tasks/suggest` response.
 */
export function buildTaskSuggestions(payload, activeProjectId, excludedTaskIds) {
    const data = asObject(payload);
    return asArray(data.tasks)
        .map((task) => {
            const source = asObject(task);
            const details = taskSuggestionDetails(source, activeProjectId);
            return details.id === null || excludedTaskIds.has(String(details.id))
                ? null
                : {
                    ...details,
                    label: taskSuggestionLabel(source, activeProjectId),
                };
        })
        .filter((suggestion) => suggestion !== null)
        .slice(0, SUGGESTION_LIMIT);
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

function normalizeStates(value) {
    return asArray(value)
        .map((state, index) => normalizeState(state, index))
        .filter((state) => state.id !== undefined || state.name !== '');
}

function normalizeMemberships(task) {
    return asArray(task.projects).map((entry) => {
        const source = asObject(entry);
        return {
            projectId: source.projectId,
            projectName: asText(source.projectName),
            projectIdValue: asText(source.projectIdValue),
            stateId: source.stateId,
            stateName: asText(source.stateName),
            states: normalizeStates(source.states),
        };
    });
}

function normalizeOptions(options) {
    return asArray(options)
        .map((option) => asText(option))
        .filter((option) => option !== '');
}

function normalizeFields(task) {
    return asArray(task.availableFields).map((entry, index) => {
        const field = asObject(entry);
        return {
            id: field.id,
            projectId: field.projectId,
            name: asText(field.name, `Field ${index + 1}`),
            type: asText(field.fieldType, 'text').toLowerCase(),
            options: normalizeOptions(field.options),
            required: field.required === true,
            position: Number.isFinite(field.position) ? field.position : index,
        };
    }).sort((left, right) => left.position - right.position);
}

function normalizeFieldValues(value) {
    return new Map(
        Object.entries(asObject(value))
            .map(([fieldId, fieldValue]) => [String(fieldId), fieldValue]),
    );
}

function normalizeRelatedTasks(entries, activeProjectId) {
    return entries.map((entry) => {
        const source = asObject(entry);
        const projects = asArray(source.projects)
            .map((entry) => {
                const project = asObject(entry);
                return {
                    projectId: project.projectId,
                    projectIdValue: asText(project.projectIdValue),
                    stateId: project.stateId,
                    stateName: asText(project.stateName),
                    stateKind: asText(project.stateKind).toLowerCase(),
                };
            })
            .filter((project) => project.projectId !== undefined);
        const targetProject = projects.find(
            (project) => String(project.projectId) === String(activeProjectId),
        ) ?? projects[0];
        return {
            taskId: source.id,
            title: asText(source.title),
            projectId: targetProject?.projectId,
            projectIdValue: targetProject === undefined ? '' : targetProject.projectIdValue,
            stateId: targetProject?.stateId,
            stateName: targetProject?.stateName ?? '',
            stateKind: targetProject?.stateKind ?? '',
        };
    }).filter((dependency) => dependency.taskId !== undefined);
}

function normalizeDependencies(task, activeProjectId) {
    return normalizeRelatedTasks(asArray(task.dependencies), activeProjectId);
}

function normalizeDependents(task, activeProjectId) {
    return normalizeRelatedTasks(asArray(task.dependents), activeProjectId);
}

function normalizeDecision(value) {
    if (value === null || value === undefined || typeof value !== 'object' || Array.isArray(value)) {
        return null;
    }
    const decision = value;
    const options = asArray(decision.options).map((entry, index) => {
        const option = asObject(entry);
        return {
            id: option.id,
            label: asText(option.label),
            text: option.text === null || option.text === undefined ? null : asText(option.text),
            position: Number.isFinite(option.position) ? option.position : index,
        };
    }).sort((left, right) => left.position - right.position);
    const status = decision.status === 'decided' ? 'decided' : 'undecided';
    return {
        type: decision.type === 'options' ? 'options' : 'simple',
        status,
        canDecide: decision.canDecide === true && status === 'undecided',
        options,
        chosenOptionId: decision.chosenOptionId ?? null,
        decidedById: decision.decidedById ?? null,
        decidedByDisplayName: asText(decision.decidedByDisplayName),
        decidedAt: asText(decision.decidedAt),
    };
}

function normalizeComment(entry) {
    const comment = asObject(entry);
    return {
        id: comment.id,
        authorId: comment.authorId,
        authorDisplayName: asText(comment.authorDisplayName, 'Unknown'),
        body: asText(comment.body),
        created: asText(comment.created),
        updated: asText(comment.updated),
        edited: comment.edited === true,
        canEdit: comment.canEdit === true,
        canDelete: comment.canDelete === true,
        decision: normalizeDecision(comment.decision),
    };
}

export function normalizeComments(payload) {
    return asArray(asObject(payload).comments)
        .map((entry) => normalizeComment(entry))
        .filter((comment) => comment.id !== undefined);
}

export function normalizeTaskDetail(payload, activeProjectId) {
    const task = asObject(payload);
    return {
        id: task.id,
        title: asText(task.title),
        description: asText(task.description),
        priority: Number.isFinite(task.priority) ? task.priority : 10,
        revision: positiveInteger(task.revision) ?? 1,
        created: asText(task.created),
        memberships: normalizeMemberships(task),
        fields: normalizeFields(task),
        fieldValues: normalizeFieldValues(task.fieldValues),
        dependencies: normalizeDependencies(task, activeProjectId),
        dependents: normalizeDependents(task, activeProjectId),
        hiddenDependencyCount: nonNegativeInteger(task.hiddenDependencyCount),
    };
}

export function isTaskDetailResponse(data) {
    return data !== null && typeof data === 'object' && !Array.isArray(data)
        && data.id !== undefined && data.id !== null;
}

export function displayDate(value) {
    if (value === undefined || value === null || value === '') {
        return 'Unknown';
    }
    return String(value);
}

export function dependencyTitle(dependency) {
    return dependency.title || `Task #${dependency.taskId}`;
}

export function membershipForProject(task, projectId) {
    const target = projectId === null || projectId === undefined ? null : String(projectId);
    return task.memberships.find((membership) => String(membership.projectId) === target)
        ?? task.memberships[0]
        ?? null;
}

export function readDynamicValue(field, control) {
    if (field.type === 'checkbox') {
        return control.checked ? '1' : '0';
    }
    return control.value;
}

export function isChecked(value) {
    return value === true || value === 1 || value === '1' || value === 'true' || value === 'on';
}

export function supportsTextSelection(control) {
    if (control instanceof HTMLTextAreaElement) {
        return true;
    }
    if (control instanceof HTMLElement && control.isContentEditable) {
        return true;
    }
    if (!(control instanceof HTMLInputElement)) {
        return false;
    }
    return ['text', 'search', 'tel', 'url', 'password'].includes(control.type.toLowerCase());
}

export function isValidDateValue(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return false;
    }
    const date = new Date(`${value}T00:00:00Z`);
    return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value;
}

export function captureDependencyDraft(draft) {
    if (draft === null) {
        return null;
    }
    return {
        relation: draft.relation,
        value: draft.input?.value ?? draft.value ?? '',
        selected: draft.selected ?? null,
    };
}

export function captureProjectDraft(draft) {
    if (draft === null) {
        return null;
    }
    return {
        value: draft.input?.value ?? draft.value ?? '',
        selected: draft.selected ?? null,
    };
}
