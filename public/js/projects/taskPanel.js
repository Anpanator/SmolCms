/**
 * Task detail side panel: core task fields, per-project state transitions,
 * dynamic project fields, dependencies, project memberships, and deletion.
 * Importing this module has no side effects.
 */
import {get, postJson, request} from '../api.js';
import {attachAutoSuggest} from '../autoSuggest.js';
import {el} from '../dom.js';
import {
    clearMessage,
    createControlField,
    createField,
    createMessageBox,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {createConfirmDialog} from '../modal.js';
import {projectApiPath, projectTaskHref, RoutePath} from '../routes.js';
import {VALIDATION_CONTRACT} from '../validationContract.js';

const MAX_COMMENT_BODY_LENGTH = 10000;
export const TASK_AUTO_SAVE_DELAY_MS = 5000;
const TASK_TITLE_MAX_LENGTH = 255;
const TASK_DESCRIPTION_MAX_LENGTH = 10000;
const TASK_TEXT_FIELD_MAX_LENGTH = 1000;
const DECISION_OPTION_MAX = VALIDATION_CONTRACT.limits.decisionOptionMax;
const DECISION_LABEL_MAX = VALIDATION_CONTRACT.limits.decisionLabelMax;
const DECISION_TEXT_MAX = VALIDATION_CONTRACT.limits.decisionTextMax;
const DECISION_CUSTOM_TEXT_MAX = VALIDATION_CONTRACT.limits.decisionCustomTextMax;

let nextTaskPanelActionsId = 1;

function asArray(value) {
    return Array.isArray(value) ? value : [];
}

function asObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value) ? value : {};
}

function firstValue(...values) {
    return values.find((value) => value !== undefined && value !== null);
}

function asText(value, fallback = '') {
    return typeof value === 'string' || typeof value === 'number' ? String(value) : fallback;
}

function positiveInteger(value) {
    const number = Number(value);
    return Number.isSafeInteger(number) && number > 0 ? number : null;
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

async function loadProjectSuggestions(query, {signal}, excludedProjectIds) {
    const data = asObject(await get(
        `${RoutePath.API_PROJECTS}?q=${encodeURIComponent(query)}`,
        {signal},
    ));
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
    return suggestions.slice(0, 5);
}

function taskSuggestionDetails(task, activeProjectId) {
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

function taskSuggestionLabel(task, activeProjectId) {
    const details = taskSuggestionDetails(task, activeProjectId);
    const reference = details.projectIdValue || `Task #${details.id ?? '?'}`;
    return `${reference} / ${details.title}`;
}

async function loadTaskSuggestions(query, {signal}, activeProjectId, excludedTaskIds) {
    const data = asObject(await get(
        `${RoutePath.API_PROJECT_TASK_SUGGEST}?q=${encodeURIComponent(query)}`,
        {signal},
    ));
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
        .slice(0, 5);
}

function nonNegativeInteger(value) {
    const number = Number(value);
    return Number.isSafeInteger(number) && number >= 0 ? number : 0;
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

function normalizeStates(value) {
    return asArray(value)
        .map((state, index) => normalizeState(state, index))
        .filter((state) => state.id !== undefined || state.name !== '');
}

function statesByProject(task, response) {
    const map = new Map();
    for (const collection of [
        task.statesByProject,
        task.projectStates,
        response.statesByProject,
        response.projectStates,
    ]) {
        if (Array.isArray(collection)) {
            for (const entry of collection) {
                const projectId = firstValue(entry?.projectId, entry?.project_id);
                if (projectId !== undefined) {
                    map.set(String(projectId), normalizeStates(firstValue(entry.states, entry.availableStates, [])));
                }
            }
            continue;
        }
        if (collection !== null && typeof collection === 'object') {
            for (const [projectId, states] of Object.entries(collection)) {
                map.set(String(projectId), normalizeStates(firstValue(states?.states, states, [])));
            }
        }
    }
    return map;
}

function normalizeMemberships(task, response, activeProjectId) {
    const projectStates = statesByProject(task, response);
    const globalStates = normalizeStates(firstValue(task.states, response.states, task.availableStates));
    const entries = asArray(firstValue(
        task.memberships,
        task.projects,
        response.memberships,
        response.projects,
    ));
    return entries.map((entry) => {
        const source = asObject(entry);
        const project = asObject(source.project);
        const membership = asObject(firstValue(source.membership, source.projectTask, source.project_task));
        const state = asObject(firstValue(source.state, membership.state, project.state));
        const projectId = firstValue(
            source.projectId,
            source.project_id,
            membership.projectId,
            membership.project_id,
            project.id,
            source.id,
        );
        let states = normalizeStates(firstValue(
            source.states,
            source.availableStates,
            source.available_states,
            membership.states,
            membership.availableStates,
            membership.available_states,
            project.states,
            project.availableStates,
            project.available_states,
            projectStates.get(String(projectId)),
        ));
        if (states.length === 0
            && (String(projectId) === String(activeProjectId) || entries.length === 1)) {
            states = globalStates;
        }
        const stateId = firstValue(
            source.stateId,
            source.state_id,
            membership.stateId,
            membership.state_id,
            state.id,
        );
        if (states.length === 0 && stateId !== undefined) {
            states = [normalizeState({id: stateId, name: source.stateName, kind: source.stateKind}, 0)];
        }
        return {
            projectId,
            projectName: asText(firstValue(source.projectName, project.name, source.name), ''),
            projectIdValue: asText(firstValue(
                source.projectIdValue,
                source.project_id_value,
                membership.projectIdValue,
                membership.project_id_value,
            ), ''),
            stateId,
            stateName: asText(firstValue(
                source.stateName,
                source.state_name,
                membership.stateName,
                membership.state_name,
                state.name,
            ), ''),
            states,
        };
    });
}

function normalizeOptions(options) {
    if (Array.isArray(options)) {
        return options.map((option) => asText(firstValue(option?.value, option), '')).filter((option) => option !== '');
    }
    if (typeof options !== 'string' || options.trim() === '') {
        return [];
    }
    try {
        const parsed = JSON.parse(options);
        if (Array.isArray(parsed)) {
            return parsed.map((option) => asText(firstValue(option?.value, option), '')).filter((option) => option !== '');
        }
    } catch {
        // Fall through to the comma-separated format.
    }
    return options.split(/[,\n]/).map((option) => option.trim()).filter((option) => option !== '');
}

function normalizeFields(task, response) {
    const fields = asArray(firstValue(
        task.availableFields,
        task.available_fields,
        task.fields,
        response.availableFields,
        response.available_fields,
        response.fields,
    ));
    return fields.map((entry, index) => {
        const field = asObject(entry);
        return {
            id: firstValue(field.id, field.fieldId, field.field_id),
            projectId: firstValue(field.projectId, field.project_id),
            name: asText(firstValue(field.name, field.fieldName, field.field_name), `Field ${index + 1}`),
            type: asText(firstValue(field.fieldType, field.field_type, field.type), 'text').toLowerCase(),
            options: normalizeOptions(firstValue(field.options, field.optionValues)),
            required: field.required === true || field.required === 1 || field.required === '1',
            position: Number.isFinite(Number(field.position)) ? Number(field.position) : index,
        };
    }).sort((left, right) => left.position - right.position);
}

function normalizeFieldValues(value) {
    const map = new Map();
    if (Array.isArray(value)) {
        for (const entry of value) {
            const source = asObject(entry);
            const fieldId = firstValue(
                source.fieldId,
                source.field_id,
                source.field?.id,
                source.projectFieldId,
                source.id,
            );
            if (fieldId !== undefined) {
                map.set(String(fieldId), firstValue(source.value, source.fieldValue, source.field_value, ''));
            }
        }
        return map;
    }
    for (const [fieldId, fieldValue] of Object.entries(asObject(value))) {
        map.set(String(fieldId), fieldValue);
    }
    return map;
}

function normalizeRelatedTasks(entries, activeProjectId) {
    return entries.map((entry) => {
        const source = asObject(entry);
        const dependencyTask = asObject(firstValue(source.task, source.dependsOn, source.depends_on));
        const projects = asArray(firstValue(source.projects, dependencyTask.projects))
            .map((entry) => {
                const project = asObject(entry);
                return {
                    projectId: firstValue(project.projectId, project.project_id, project.id),
                    projectIdValue: asText(firstValue(project.projectIdValue, project.project_id_value), ''),
                    stateId: firstValue(project.stateId, project.state_id),
                    stateName: asText(firstValue(project.stateName, project.state_name), ''),
                    stateKind: asText(firstValue(project.stateKind, project.state_kind), '').toLowerCase(),
                };
            })
            .filter((project) => project.projectId !== undefined);
        const targetProject = projects.find(
            (project) => String(project.projectId) === String(activeProjectId),
        ) ?? projects[0];
        return {
            taskId: firstValue(
                source.dependsOnTaskId,
                source.depends_on_task_id,
                source.taskId,
                source.task_id,
                dependencyTask.id,
                source.id,
            ),
            title: asText(firstValue(source.title, dependencyTask.title), ''),
            projectId: targetProject?.projectId,
            projectIdValue: targetProject === undefined
                ? asText(firstValue(
                    source.projectIdValue,
                    source.project_id_value,
                    dependencyTask.projectIdValue,
                    dependencyTask.project_id_value,
                ), '')
                : targetProject.projectIdValue,
            stateId: targetProject?.stateId,
            stateName: targetProject?.stateName ?? '',
            stateKind: targetProject?.stateKind ?? '',
        };
    }).filter((dependency) => dependency.taskId !== undefined);
}

function normalizeDependencies(task, response, activeProjectId) {
    return normalizeRelatedTasks(asArray(firstValue(
        task.dependencies,
        task.dependsOn,
        response.dependencies,
        response.dependsOn,
    )), activeProjectId);
}

function normalizeDependents(task, response, activeProjectId) {
    return normalizeRelatedTasks(asArray(firstValue(
        task.dependents,
        task.dependentTasks,
        task.dependent_tasks,
        response.dependents,
        response.dependentTasks,
        response.dependent_tasks,
    )), activeProjectId);
}

function normalizeDecision(value) {
    if (value === null || value === undefined || typeof value !== 'object' || Array.isArray(value)) {
        return null;
    }
    const decision = value;
    const options = asArray(decision.options).map((entry, index) => {
        const option = asObject(entry);
        const text = firstValue(option.text, option.optionText, option.option_text);
        return {
            id: firstValue(option.id, option.optionId, option.option_id),
            label: asText(firstValue(option.label, option.name), ''),
            text: text === null || text === undefined ? null : asText(text),
            position: Number.isFinite(Number(firstValue(option.position, index)))
                ? Number(firstValue(option.position, index))
                : index,
        };
    }).sort((left, right) => left.position - right.position);
    const status = decision.status === 'decided' ? 'decided' : 'undecided';
    return {
        type: decision.type === 'options' ? 'options' : 'simple',
        status,
        canDecide: decision.canDecide === true && status === 'undecided',
        options,
        chosenOptionId: firstValue(decision.chosenOptionId, decision.chosen_option_id) ?? null,
        decidedById: firstValue(decision.decidedById, decision.decided_by_id) ?? null,
        decidedByDisplayName: asText(
            firstValue(decision.decidedByDisplayName, decision.decided_by_display_name),
            '',
        ),
        decidedAt: asText(firstValue(decision.decidedAt, decision.decided_at), ''),
    };
}

function normalizeComment(entry) {
    const comment = asObject(entry);
    const author = asObject(comment.author);
    return {
        id: firstValue(comment.id, comment.commentId, comment.comment_id),
        authorId: firstValue(comment.authorId, comment.author_id, author.id),
        authorDisplayName: asText(firstValue(
            comment.authorDisplayName,
            comment.author_display_name,
            author.displayName,
            author.display_name,
        ), 'Unknown'),
        body: asText(firstValue(comment.body, comment.text), ''),
        created: asText(firstValue(comment.created, comment.createdAt, comment.created_at), ''),
        updated: asText(firstValue(comment.updated, comment.updatedAt, comment.updated_at), ''),
        edited: comment.edited === true,
        canEdit: comment.canEdit === true,
        canDelete: comment.canDelete === true,
        decision: normalizeDecision(firstValue(comment.decision)),
    };
}

function normalizeComments(payload) {
    const entries = Array.isArray(payload)
        ? payload
        : asArray(asObject(payload).comments);
    return entries
        .map((entry) => normalizeComment(entry))
        .filter((comment) => comment.id !== undefined);
}

function normalizeTaskDetail(payload, activeProjectId) {
    const response = asObject(payload);
    const task = asObject(firstValue(response.task, response));
    return {
        id: firstValue(task.id, task.taskId, response.taskId),
        title: asText(task.title, ''),
        description: asText(task.description, ''),
        priority: Number(firstValue(task.priority, 10)),
        revision: positiveInteger(firstValue(task.revision, response.revision, 1)) ?? 1,
        created: asText(firstValue(task.created, task.createdAt, task.created_at), ''),
        memberships: normalizeMemberships(task, response, activeProjectId),
        fields: normalizeFields(task, response),
        fieldValues: normalizeFieldValues(firstValue(
            task.fieldValues,
            task.field_values,
            response.fieldValues,
            response.field_values,
            task.values,
        )),
        dependencies: normalizeDependencies(task, response, activeProjectId),
        dependents: normalizeDependents(task, response, activeProjectId),
        hiddenDependencyCount: nonNegativeInteger(firstValue(
            task.hiddenDependencyCount,
            task.hidden_dependency_count,
            response.hiddenDependencyCount,
            response.hidden_dependency_count,
        )),
    };
}

function isTaskDetailResponse(data) {
    if (data === null || typeof data !== 'object' || Array.isArray(data)) {
        return false;
    }
    const task = asObject(firstValue(data.task, data));
    return firstValue(task.id, task.taskId, data.taskId) !== undefined;
}

function displayDate(value) {
    if (value === undefined || value === null || value === '') {
        return 'Unknown';
    }
    return String(value);
}

function dependencyTitle(dependency) {
    return dependency.title || `Task #${dependency.taskId}`;
}

function createDependencyStateBadge(dependency, direction = 'dependsOn', draft = false) {
    if (draft) {
        return el('span', {
            className: 'project-task-dependency-state project-task-dependency-state--unavailable',
            attributes: {role: 'note', 'aria-label': 'Dependency state unavailable until saved'},
            children: 'State: —',
        });
    }
    const reference = dependency.projectIdValue === ''
        ? `Task #${dependency.taskId}`
        : dependency.projectIdValue;
    const hasProject = dependency.projectId !== undefined
        && dependency.projectId !== null
        && dependency.projectIdValue !== '';
    const stateName = hasProject && dependency.stateName.trim() !== '' ? dependency.stateName : '';
    const accessibleState = stateName === '' ? 'state unavailable' : stateName;
    const unavailableProject = dependency.projectIdValue === '' ? ' (Project ID unavailable)' : '';
    const directionLabel = direction === 'blocks' ? 'Blocked task' : 'Dependency';
    return el('span', {
        className: `project-task-dependency-state${stateName === '' ? ' project-task-dependency-state--unavailable' : ''}`,
        attributes: {
            role: 'note',
            'aria-label': `${directionLabel} state for ${reference}${unavailableProject}: ${accessibleState}`,
        },
        children: `State: ${stateName === '' ? '—' : stateName}`,
    });
}

function membershipForProject(task, projectId) {
    const target = projectId === null || projectId === undefined ? null : String(projectId);
    return task.memberships.find((membership) => String(membership.projectId) === target)
        ?? task.memberships[0]
        ?? null;
}

function readDynamicValue(field, control) {
    if (field.type === 'checkbox') {
        return control.checked ? '1' : '0';
    }
    return control.value;
}

function isChecked(value) {
    return value === true || value === 1 || value === '1' || value === 'true' || value === 'on';
}

function supportsTextSelection(control) {
    if (control instanceof HTMLTextAreaElement) {
        return true;
    }
    if (!(control instanceof HTMLInputElement)) {
        return false;
    }
    return ['text', 'search', 'tel', 'url', 'password'].includes(control.type.toLowerCase());
}

function resizeDescription(control) {
    control.style.height = 'auto';
    control.style.height = `${control.scrollHeight}px`;
}

function createReadonlyFieldRow(label, value) {
    return el('tr', {
        className: 'project-task-field-row',
        children: [
            el('th', {
                className: 'project-task-field-label',
                attributes: {scope: 'row'},
                children: label,
            }),
            el('td', {className: 'project-task-field-value', children: value}),
        ],
    });
}

function createControlFieldRow(label, control, errorElement = null, fieldId = null) {
    const row = el('tr', {
        className: 'project-task-field-row',
        children: [
            el('th', {
                className: 'project-task-field-label',
                attributes: {scope: 'row'},
                children: el('label', {attributes: {for: control.id}, children: label}),
            }),
            el('td', {className: 'project-task-field-value', children: [control, errorElement]}),
        ],
    });
    if (fieldId !== null) {
        row.setAttribute('data-field-id', fieldId ?? '');
    }
    return row;
}

function createFieldsTable(task, priorityControl, priorityError, dynamicEntries, membership) {
    return el('table', {
        className: 'project-task-fields-table',
        attributes: {'aria-label': 'Task fields'},
        children: el('tbody', {
            children: [
                createReadonlyFieldRow('Task ID', task.id ?? ''),
                createReadonlyFieldRow('Project ID', membership?.projectIdValue ?? ''),
                createReadonlyFieldRow('Created', displayDate(task.created)),
                createControlFieldRow('Priority (1 = highest)', priorityControl, priorityError),
                ...dynamicEntries.map((entry) => entry.row),
            ],
        }),
    });
}

/**
 * @param {{
 *   taskId?: number|string|null,
 *   projectId?: number|string|null,
 *   onOpenTask?: ((task: {taskId: *, projectId: *}) => void|Promise<void>)|null,
 *   onClose?: () => void,
 *   onTeardown?: () => void,
 *   onChanged?: (details?: {contentSave?: boolean}) => void|Promise<void>,
 *   onDeleteStart?: () => void,
 *   autoSaveDelayMs?: number,
 *   setTimeoutFn?: (callback: () => void, delay: number) => *,
 *   clearTimeoutFn?: (timerId: *) => void,
 *   nowFn?: () => number,
 *   eventTarget?: EventTarget,
 * }} [options]
 * @returns {{element: HTMLElement, close: (options?: *) => Promise<boolean>,
 *   keepOpen: () => boolean, cancel: () => void, flush: (options?: *) => Promise<boolean>,
 *   reload: () => Promise<void>, syncState: Function, beginExternalMutation: Function}}
 */
export function createTaskPanel({
    taskId = null,
    projectId = null,
    onOpenTask = null,
    onClose = () => {},
    onTeardown = () => {},
    onChanged = () => {},
    onDeleteStart = () => {},
    autoSaveDelayMs = TASK_AUTO_SAVE_DELAY_MS,
    setTimeoutFn = (callback, delay) => window.setTimeout(callback, delay),
    clearTimeoutFn = (timerId) => window.clearTimeout(timerId),
    nowFn = () => Date.now(),
    eventTarget = window,
} = {}) {
    const closeButton = el('button', {
        className: 'button project-task-close',
        attributes: {type: 'button', 'aria-label': 'Close task'},
        children: 'Close',
    });
    const title = el('h2', {className: 'project-task-panel-title', children: 'Task'});
    const actionsId = nextTaskPanelActionsId++;
    const actionsTriggerId = `project-task-actions-trigger-${actionsId}`;
    const actionsMenuId = `project-task-actions-menu-${actionsId}`;
    const projectAddButtonId = `project-task-project-add-${actionsId}`;
    const projectFormId = `project-task-project-form-${actionsId}`;
    const projectInputId = `project-task-add-project-${actionsId}`;
    const actionsTrigger = el('button', {
        className: 'button project-task-actions-trigger',
        attributes: {
            type: 'button',
            id: actionsTriggerId,
            'aria-label': 'Task actions',
            'aria-haspopup': 'menu',
            'aria-expanded': 'false',
            'aria-controls': actionsMenuId,
        },
        children: el('span', {attributes: {'aria-hidden': 'true'}, children: '☰'}),
    });
    const deleteButton = el('button', {
        className: 'button button--danger project-task-delete',
        attributes: {type: 'button', role: 'menuitem', tabindex: '-1'},
        children: 'Delete task',
    });
    const actionsMenu = el('div', {
        className: 'project-task-actions-menu',
        attributes: {
            id: actionsMenuId,
            role: 'menu',
            'aria-labelledby': actionsTriggerId,
            hidden: 'hidden',
        },
        children: deleteButton,
    });
    const panelActions = el('div', {
        className: 'project-task-panel-actions',
        children: [closeButton, actionsTrigger, actionsMenu],
    });
    const message = createMessageBox();
    const conflictMessage = el('p', {className: 'project-task-conflict-message'});
    const loadLatestButton = el('button', {
        className: 'button project-task-conflict-load',
        attributes: {type: 'button'},
        children: 'Load latest',
    });
    const overwriteButton = el('button', {
        className: 'button button--primary project-task-conflict-overwrite',
        attributes: {type: 'button'},
        children: 'Overwrite with my draft',
    });
    const conflictActions = el('div', {
        className: 'project-task-conflict-actions',
        children: [loadLatestButton, overwriteButton],
    });
    const discardButton = el('button', {
        className: 'button button--danger project-task-conflict-discard',
        attributes: {type: 'button'},
        children: 'Discard and load',
    });
    const keepEditingButton = el('button', {
        className: 'button project-task-conflict-cancel',
        attributes: {type: 'button'},
        children: 'Keep editing',
    });
    const conflictConfirm = el('div', {
        className: 'project-task-conflict-confirm',
        attributes: {hidden: 'hidden'},
        children: [
            el('p', {
                className: 'project-task-conflict-message',
                children: 'Discard your draft and load the latest task?',
            }),
            el('div', {
                className: 'project-task-conflict-actions',
                children: [discardButton, keepEditingButton],
            }),
        ],
    });
    const conflictBanner = el('section', {
        className: 'project-task-conflict',
        attributes: {role: 'alert', hidden: 'hidden'},
        children: [conflictMessage, conflictActions, conflictConfirm],
    });
    const closeDiscardButton = el('button', {
        className: 'button button--danger project-task-close-discard',
        attributes: {type: 'button'},
        children: 'Discard changes…',
    });
    const keepPanelButton = el('button', {
        className: 'button project-task-close-keep',
        attributes: {type: 'button'},
        children: 'Keep editing',
    });
    const closeFailureBanner = el('section', {
        className: 'project-task-conflict project-task-close-failure',
        attributes: {role: 'alert', hidden: 'hidden'},
        children: [
            el('p', {
                className: 'project-task-conflict-message',
                children: 'Your changes could not be saved. Keep this panel open, or explicitly discard them.',
            }),
            el('div', {
                className: 'project-task-conflict-actions',
                children: [closeDiscardButton, keepPanelButton],
            }),
        ],
    });
    const body = el('div', {className: 'project-task-panel-body'});
    const element = el('aside', {
        className: 'project-task-panel',
        attributes: {tabindex: '-1', 'aria-label': 'Task details'},
        children: [
            el('div', {
                className: 'project-task-panel-header',
                children: [title, panelActions],
            }),
            message,
            conflictBanner,
            closeFailureBanner,
            body,
        ],
    });
    // Action-owned sections are rebuilt without changing the reader's place.
    // Explicit scroll restoration must win over browser scroll anchoring.
    element.style.overflowAnchor = 'none';
    let currentTask = null;
    let currentEditForm = null;
    let dependencyDraft = null;
    let projectDraft = null;
    let actionsMenuOpen = false;
    let deleteActivationPending = false;
    let deleteRequestStarted = false;
    let renderDeferred = false;
    let deferredRenderState = null;
    let deferredContentAdvance = false;
    let deferredContentGeneration = 0;
    const autoSuggestInstances = new Set();
    let comments = [];
    let commentsElements = null;
    let commentsRequestId = 0;
    let closed = false;
    let conflictBusy = false;
    let requestId = 0;
    let appliedDetailRequestId = 0;
    let mutationId = 0;
    let reconciliationGeneration = 0;
    let reconciliationPromise = null;
    const reconciliationDiscards = new Set();
    const pendingMutations = new Set();
    const mutationWaiters = [];

    // Content saves have one queue per panel. A generation identifies the
    // newest edit, while the revision is the server's optimistic-lock token.
    let editGeneration = 0;
    let currentRevision = 1;
    let dirty = false;
    let saveFailure = false;
    let conflictBlocked = false;
    let deleteInProgress = false;
    let deleteSucceeded = false;
    let deleteWaiters = [];
    let saveTimer = null;
    let automaticDueAt = null;
    let lastAutomaticStart = null;
    let pendingSave = null;
    let inFlightSave = null;
    let flushPromise = null;
    let idleWaiters = [];
    let saveRequestId = 0;
    let lifecycleId = 0;
    const attemptedRevisions = new Set();
    let pendingDiscardAction = null;
    let pendingDiscardNotify = true;
    let closeDiscardBusy = false;
    let closeGeneration = 0;

    actionsTrigger.addEventListener('click', () => {
        if (closed || deleteActivationPending || deleteRequestStarted) {
            return;
        }
        if (actionsMenuOpen) {
            closeActionsMenu();
        } else {
            openActionsMenu();
        }
    });
    actionsTrigger.addEventListener('keydown', handleActionsTriggerKeydown);
    deleteButton.addEventListener('click', () => void deleteTask(currentTask, deleteButton));
    closeButton.addEventListener('click', () => void close());
    loadLatestButton.addEventListener('click', () => {
        if (conflictBusy) {
            return;
        }
        conflictActions.hidden = true;
        conflictConfirm.hidden = false;
        discardButton.focus();
    });
    keepEditingButton.addEventListener('click', () => {
        if (conflictBusy) {
            return;
        }
        conflictConfirm.hidden = true;
        conflictActions.hidden = false;
        loadLatestButton.focus();
    });
    overwriteButton.addEventListener('click', () => void overwriteWithDraft());
    discardButton.addEventListener('click', () => void loadLatestAfterDiscard());
    keepPanelButton.addEventListener('click', () => {
        pendingDiscardAction = null;
        closeFailureBanner.hidden = true;
    });
    closeDiscardButton.addEventListener('click', () => void confirmDiscardChanges());
    eventTarget.addEventListener('beforeunload', handleBeforeUnload);
    eventTarget.addEventListener('pagehide', handlePageHide);
    void loadTask();

    return {
        element,
        close,
        keepOpen,
        cancel,
        flush,
        flushForMutation,
        reload: loadTask,
        syncState,
        beginExternalMutation,
    };

    async function close({notify = true, discardAction = null} = {}) {
        if (closed) {
            return true;
        }
        closeActionsMenu();
        const generation = ++closeGeneration;
        const saved = await flush();
        if (closed) {
            // Successful deletion can finalize the panel while this flush is
            // waiting. Teardown already completed; view operation IDs still
            // prevent an older caller from continuing after a newer action.
            return true;
        }
        if (generation !== closeGeneration) {
            return false;
        }
        if (!saved) {
            offerDiscard(discardAction, notify);
            return false;
        }
        finalizeClose(notify);
        return true;
    }

    function keepOpen() {
        if (closed) {
            return false;
        }
        closeActionsMenu();
        // A newer selection of the same task/row cancels only teardown. The
        // shared flush may finish and clean the form, but must not close it.
        closeGeneration++;
        pendingDiscardAction = null;
        closeFailureBanner.hidden = true;
        return true;
    }

    function cancel() {
        finalizeClose(false);
    }

    function registerAutoSuggest(autoSuggest) {
        autoSuggestInstances.add(autoSuggest);
        return autoSuggest;
    }

    function destroyAutoSuggests() {
        for (const autoSuggest of autoSuggestInstances) {
            autoSuggest.destroy();
        }
        autoSuggestInstances.clear();
    }

    function finalizeClose(notify) {
        if (closed) {
            return;
        }
        closeGeneration++;
        closed = true;
        closeActionsMenu();
        notifyDeleteFinished();
        lifecycleId++;
        saveRequestId++;
        requestId++;
        pendingMutations.clear();
        mutationWaiters.splice(0).forEach((resolve) => resolve());
        reconciliationDiscards.clear();
        commentsRequestId++;
        clearSaveTimer();
        pendingSave = null;
        automaticDueAt = null;
        idleWaiters.splice(0).forEach((resolve) => resolve());
        eventTarget.removeEventListener('beforeunload', handleBeforeUnload);
        eventTarget.removeEventListener('pagehide', handlePageHide);
        dependencyDraft = null;
        projectDraft = null;
        renderDeferred = false;
        deferredRenderState = null;
        deferredContentAdvance = false;
        deferredContentGeneration = 0;
        destroyAutoSuggests();
        element.remove();
        try {
            if (notify) {
                onClose();
            }
        } finally {
            onTeardown();
        }
    }

    async function confirmDiscardChanges() {
        if (closed || closeDiscardBusy) {
            return;
        }
        closeDiscardBusy = true;
        closeDiscardButton.disabled = true;
        try {
            const dialog = createConfirmDialog({
                message: 'Discard the unsaved task changes? This cannot be undone.',
                confirmLabel: 'Discard changes',
                cancelLabel: 'Keep editing',
            });
            if (!(await dialog.result) || closed) {
                return;
            }
            const action = pendingDiscardAction;
            const notify = pendingDiscardNotify;
            pendingDiscardAction = null;
            closeFailureBanner.hidden = true;
            finalizeClose(notify);
            if (typeof action === 'function') {
                await action();
            }
        } finally {
            closeDiscardBusy = false;
            if (closeDiscardButton.isConnected) {
                closeDiscardButton.disabled = false;
            }
        }
    }

    function offerDiscard(action = null, notify = false) {
        if (closed) {
            return;
        }
        pendingDiscardAction = action;
        pendingDiscardNotify = notify;
        closeFailureBanner.hidden = false;
    }

    function handleError(error, conflictMessage = 'This change conflicts with the task\u2019s current state.') {
        showMessage(message, messageForStatus(error?.status ?? 0, conflictMessage));
        return true;
    }

    function showStatus(text) {
        body.replaceChildren(el('p', {className: 'project-task-status', children: text}));
    }

    function handleDetailReadError(error) {
        const handled = handleError(error);
        // Reconciliation can take over after loadTask() displayed a loading
        // read. Terminal rendering belongs to that visible read state, not to
        // whichever function happened to start the request.
        if (handled && body.querySelector('.project-task-status') !== null) {
            showStatus('Could not load this task.');
        }
        return handled;
    }

    function setConflictBusy(busy) {
        for (const button of [loadLatestButton, overwriteButton, discardButton, keepEditingButton]) {
            button.disabled = busy;
        }
    }

    function showConflict() {
        conflictBlocked = true;
        conflictMessage.textContent = 'This task changed while you were editing. Your draft is still here. '
            + 'Load the latest version or overwrite it with your draft.';
        conflictBanner.hidden = false;
        conflictActions.hidden = false;
        conflictConfirm.hidden = true;
    }

    function hideConflict() {
        conflictBlocked = false;
        conflictBanner.hidden = true;
        conflictActions.hidden = false;
        conflictConfirm.hidden = true;
        conflictBusy = false;
        setConflictBusy(false);
    }

    function syncState(taskIdToSync, projectIdToSync, stateId, responseData = null, externalMutation = null) {
        if (closed || currentTask === null || String(currentTask.id) !== String(taskIdToSync)) {
            return;
        }
        const operation = externalMutation?.operation ?? null;
        // Response processing invalidates reads that began while the external
        // POST and board refreshes were pending, without assigning a new action
        // ID. A panel opened during the drag has no token; its complete read is
        // reconciled without cancelling any action that started in that panel.
        requestId++;
        if (operation === null || isSupersededMutation(operation)) {
            void reconcileTask();
            return;
        }
        const reconcile = needsReconciliation(operation);
        applyStateSync(taskIdToSync, projectIdToSync, stateId, responseData);
        if (reconcile && reconciliationPromise === null) {
            void reconcileTask();
        }
    }

    function applyStateSync(taskIdToSync, projectIdToSync, stateId, responseData = null) {
        if (closed || currentTask === null || String(currentTask.id) !== String(taskIdToSync)) {
            return;
        }
        const membership = currentTask.memberships.find(
            (entry) => String(entry.projectId) === String(projectIdToSync),
        );
        if (membership === undefined) {
            return;
        }

        let state = membership.states.find((entry) => String(entry.id) === String(stateId));
        let stateName = state?.name ?? '';
        if (responseData !== null && typeof responseData === 'object') {
            const updatedTask = normalizeTaskDetail(responseData, projectId);
            const updatedMembership = updatedTask.memberships.find(
                (entry) => String(entry.projectId) === String(projectIdToSync),
            );
            if (updatedMembership !== undefined) {
                const updatedState = updatedMembership.states.find(
                    (entry) => String(entry.id) === String(stateId),
                ) ?? updatedMembership.states.find(
                    (entry) => String(entry.id) === String(updatedMembership.stateId),
                );
                if (updatedState !== undefined && state === undefined) {
                    state = updatedState;
                }
                if (updatedMembership.stateName !== '') {
                    stateName = updatedMembership.stateName;
                }
            }
        }
        membership.stateId = state?.id ?? stateId;
        if (stateName !== '') {
            membership.stateName = stateName;
        }

        for (const row of element.querySelectorAll('.project-task-membership')) {
            if (row.getAttribute('data-project-id') !== String(projectIdToSync)) {
                continue;
            }
            const stateSelect = row.querySelector('.project-task-state-select');
            if (stateSelect !== null) {
                stateSelect.value = String(membership.stateId);
            }
            break;
        }
    }

    function captureEditState() {
        return {
            draft: currentEditForm?.captureDraft() ?? null,
            conflictVisible: !conflictBanner.hidden,
            dependencyDraft: captureDependencyDraft(),
            projectDraft: captureProjectDraft(),
        };
    }

    function captureDependencyDraft() {
        if (dependencyDraft === null) {
            return null;
        }
        return {
            relation: dependencyDraft.relation,
            value: dependencyDraft.input?.value ?? dependencyDraft.value ?? '',
            selected: dependencyDraft.selected ?? null,
        };
    }

    function captureProjectDraft() {
        if (projectDraft === null) {
            return null;
        }
        return {
            value: projectDraft.input?.value ?? projectDraft.value ?? '',
            selected: projectDraft.selected ?? null,
        };
    }

    function hasPendingActionDraft() {
        return dependencyDraft?.pending === true || projectDraft?.pending === true;
    }

    function beginMutation() {
        const operation = {id: ++mutationId, reconciliationGeneration};
        pendingMutations.add(operation);
        // A newer mutation invalidates detail reads that started before it,
        // even while its own POST is still pending.
        requestId++;
        return operation;
    }

    function beginExternalMutation() {
        const operation = beginMutation();
        return {
            operation,
            isSuperseded: () => closed || isSupersededMutation(operation),
            settle: () => settleMutation(operation),
        };
    }

    function settleMutation(operation) {
        if (!pendingMutations.delete(operation)) {
            return;
        }
        if (pendingMutations.size === 0) {
            mutationWaiters.splice(0).forEach((resolve) => resolve());
        }
    }

    function waitForMutations() {
        if (pendingMutations.size === 0) {
            return Promise.resolve();
        }
        return new Promise((resolve) => mutationWaiters.push(resolve));
    }

    async function postMutation(operation, url, body) {
        try {
            return await postJson(url, body);
        } finally {
            // Response processing may join a reconciliation barrier, but the
            // POST itself is no longer pending and must not block that barrier.
            settleMutation(operation);
        }
    }

    function isSupersededMutation(operation) {
        return operation !== null && operation.id < mutationId;
    }

    function needsReconciliation(operation, generationAtStart = null) {
        const mutationGeneration = generationAtStart
            ?? operation?.reconciliationGeneration
            ?? reconciliationGeneration;
        return reconciliationPromise !== null
            || reconciliationGeneration !== mutationGeneration
            || isSupersededMutation(operation);
    }

    function reconcileTask(discardDraft = null, discardProject = null) {
        if (discardDraft !== null) {
            reconciliationDiscards.add(discardDraft);
        }
        if (discardProject !== null) {
            reconciliationDiscards.add(discardProject);
        }
        if (reconciliationPromise === null) {
            reconciliationGeneration++;
            const promise = performReconciliation();
            reconciliationPromise = promise;
            const cleanup = () => {
                if (reconciliationPromise === promise) {
                    reconciliationPromise = null;
                    reconciliationDiscards.clear();
                }
            };
            void promise.then(cleanup, cleanup);
        }
        return reconciliationPromise;
    }

    async function performReconciliation() {
        while (!closed) {
            // Start the read only after every already-sent mutation has
            // settled. A response snapshot cannot establish commit freshness.
            await waitForMutations();
            if (closed) {
                return false;
            }
            const mutationAtStart = mutationId;
            const currentRequest = ++requestId;
            let data;
            try {
                data = await get(projectApiPath(RoutePath.API_PROJECT_TASK, {taskId}));
            } catch (error) {
                if (closed) {
                    return false;
                }
                if (currentRequest !== requestId || mutationAtStart !== mutationId
                    || pendingMutations.size > 0) {
                    continue;
                }
                handleDetailReadError(error);
                return false;
            }
            if (closed) {
                return false;
            }
            if (currentRequest !== requestId || mutationAtStart !== mutationId
                || pendingMutations.size > 0) {
                // A new mutation or read started during the GET. Wait for the
                // mutation and read again rather than applying a stale snapshot.
                continue;
            }
            if (!(await flushForMutation()) || closed) {
                return false;
            }
            if (currentRequest !== requestId || mutationAtStart !== mutationId
                || pendingMutations.size > 0) {
                continue;
            }
            const preserved = captureEditState();
            if (dependencyDraft !== null && reconciliationDiscards.has(dependencyDraft)) {
                preserved.dependencyDraft = null;
                preserved.discardDependencyDraft = true;
            }
            if (projectDraft !== null && reconciliationDiscards.has(projectDraft)) {
                preserved.projectDraft = null;
                preserved.discardProjectDraft = true;
            }
            return applyTask(data, preserved, currentRequest);
        }
        return false;
    }

    async function applyActionTaskResponse(data, {
        discardDependencyDraft = null,
        discardProjectDraft = null,
        operation = null,
    } = {}) {
        const generationAtStart = operation?.reconciliationGeneration ?? reconciliationGeneration;
        if (reconciliationPromise !== null) {
            return await reconcileTask(discardDependencyDraft, discardProjectDraft);
        }
        // A content edit may have started while the action was in flight. Drain
        // it before replacing any action-owned sections, then preserve the
        // newest draft rather than the draft from the action's start.
        if (!(await flushForMutation()) || closed) {
            return false;
        }
        if (needsReconciliation(operation, generationAtStart)) {
            // Already-sent responses join the same fresh-read barrier instead
            // of cancelling it with an older direct snapshot.
            return await reconcileTask(discardDependencyDraft, discardProjectDraft);
        }
        const preserved = captureEditState();
        if (discardDependencyDraft !== null && dependencyDraft === discardDependencyDraft) {
            preserved.dependencyDraft = null;
            preserved.discardDependencyDraft = true;
        }
        if (discardProjectDraft !== null && projectDraft === discardProjectDraft) {
            preserved.projectDraft = null;
            preserved.discardProjectDraft = true;
        }
        if (isTaskDetailResponse(data)) {
            // With no reconciliation needed, a direct action response advances
            // the generation so an older detail GET cannot replace it.
            const currentRequest = ++requestId;
            return applyTask(data, preserved, currentRequest);
        }
        return await loadTask(preserved, {
            operation,
            discardDraft: discardDependencyDraft,
            discardProject: discardProjectDraft,
        });
    }

    async function loadTask(preserved = null, {operation = null, discardDraft = null, discardProject = null} = {}) {
        if (closed) {
            return false;
        }
        const currentRequest = ++requestId;
        const keepState = preserved !== null && typeof preserved === 'object';
        const discardDependencyDraft = keepState && preserved.discardDependencyDraft === true;
        const discardProjectDraft = keepState && preserved.discardProjectDraft === true;
        const supersededReadResult = () => appliedDetailRequestId > currentRequest
            && (operation !== null || (keepState && (discardDependencyDraft || discardProjectDraft)));
        const finishSupersededRead = async (failed = false) => {
            if (currentTask === null && !keepState) {
                // An entry-time mutation can invalidate the initial read before
                // any form exists. Returning false here would leave the panel
                // permanently at Loading, so always replace that first read.
                return await reconcileTask(discardDraft, discardProject);
            }
            if (needsReconciliation(operation) && appliedDetailRequestId <= currentRequest) {
                // Failed mutations and partial syncs do not replace a successful
                // action's refresh with a complete, fresh detail read.
                return await reconcileTask(discardDraft, discardProject);
            }
            return failed ? false : supersededReadResult();
        };
        if (!keepState) {
            hideConflict();
            showStatus('Loading task…');
        }
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT_TASK, {taskId}));
            if (closed || !element.isConnected) {
                return false;
            }
            if (currentRequest !== requestId) {
                return await finishSupersededRead();
            }
            if (keepState) {
                // The action fallback started with an older snapshot. Drain and
                // recapture edits made while its GET was pending before rendering.
                if (!(await flushForMutation()) || closed || !element.isConnected) {
                    return false;
                }
                if (currentRequest !== requestId) {
                    return await finishSupersededRead();
                }
                preserved = captureEditState();
                if (discardDependencyDraft) {
                    // A submitted dependency row is intentionally omitted from
                    // the refresh; unrelated unsaved rows are otherwise kept.
                    preserved.dependencyDraft = null;
                }
                if (discardProjectDraft) {
                    preserved.projectDraft = null;
                }
            }
            if (needsReconciliation(operation)) {
                return await finishSupersededRead();
            }
            return applyTask(data, keepState ? preserved : null, currentRequest);
        } catch (error) {
            if (closed || !element.isConnected) {
                return false;
            }
            if (currentRequest !== requestId) {
                return await finishSupersededRead(true);
            }
            handleDetailReadError(error);
            return false;
        }
    }

    function applyTask(data, preserved = null, operationId = requestId) {
        if (closed || operationId !== requestId) {
            return false;
        }
        const keepState = preserved !== null && typeof preserved === 'object';
        const previousTask = currentTask;
        const normalized = normalizeTaskDetail(data, projectId);
        let conflictWithNewerRevision = false;
        if (!keepState) {
            resetContentState(normalized.revision);
        } else if (normalized.revision > currentRevision) {
            if (!dirty && !conflictBlocked) {
                // A clean form can advance only together with its content.
                // Keep action-owned sections and view state, but render the new
                // core values instead of pairing an old draft with a new token.
                currentRevision = normalized.revision;
                preserved = {...preserved, draft: null};
                if (hasPendingActionDraft()) {
                    // The old controls remain visible until the pending draft is
                    // finished. Any edit to those stale controls must conflict
                    // rather than write them under the advanced revision.
                    deferredContentAdvance = true;
                    deferredContentGeneration = editGeneration;
                }
            } else {
                conflictWithNewerRevision = true;
            }
        } else if (!dirty && !conflictBlocked) {
            currentRevision = Math.max(currentRevision, normalized.revision);
        }
        if (keepState && previousTask !== null
            && (normalized.revision < currentRevision || conflictWithNewerRevision)) {
            // Membership/dependency responses do not bump revisions. If a
            // content save finished while one was in flight, retain the newer
            // content metadata but still apply the action's section changes.
            normalized.revision = currentRevision;
            normalized.title = previousTask.title;
            normalized.description = previousTask.description;
            normalized.priority = previousTask.priority;
            normalized.fieldValues = previousTask.fieldValues;
        }
        currentTask = normalized;
        appliedDetailRequestId = operationId;
        const membership = membershipForProject(currentTask, projectId);
        title.textContent = membership?.projectIdValue
            ? `Task ${membership.projectIdValue}`
            : 'Task';
        renderTask(preserved, operationId);
        if (conflictWithNewerRevision) {
            showConflict();
        }
        return true;
    }

    function resetContentState(revision) {
        deferredContentAdvance = false;
        deferredContentGeneration = 0;
        lifecycleId++;
        saveRequestId++;
        clearSaveTimer();
        pendingSave = null;
        automaticDueAt = null;
        lastAutomaticStart = null;
        editGeneration++;
        currentRevision = positiveInteger(revision) ?? 1;
        dirty = false;
        saveFailure = false;
        closeFailureBanner.hidden = true;
        pendingDiscardAction = null;
        attemptedRevisions.clear();
        idleWaiters.splice(0).forEach((resolve) => resolve());
    }

    function renderTask(preserved = null, operationId = requestId) {
        const task = currentTask;
        if (task === null || operationId !== requestId) {
            return;
        }
        if (hasPendingActionDraft()) {
            // Do not replace a disabled draft out from under its own mutation.
            // The submission callback renders the newest captured state once
            // every overlapping request/refresh has finished. An older operation
            // must never replace a newer deferred snapshot.
            renderDeferred = true;
            if (deferredRenderState === null || operationId >= deferredRenderState.operationId) {
                deferredRenderState = {
                    operationId,
                    preserved,
                    generation: editGeneration,
                    revision: currentRevision,
                    dirty,
                    conflictBlocked,
                };
            }
            return;
        }
        const keepState = preserved !== null && typeof preserved === 'object';
        const viewState = keepState ? captureViewState() : null;
        const draft = keepState ? preserved.draft : null;
        const restoredDependencyDraft = keepState
            ? (Object.prototype.hasOwnProperty.call(preserved, 'dependencyDraft')
                ? preserved.dependencyDraft
                : captureDependencyDraft())
            : null;
        const restoredProjectDraft = keepState
            ? (Object.prototype.hasOwnProperty.call(preserved, 'projectDraft')
                ? preserved.projectDraft
                : captureProjectDraft())
            : null;
        // The old controls and their comboboxes are replaced together. The
        // serialized draft data is restored by the section factories.
        dependencyDraft = null;
        projectDraft = null;
        destroyAutoSuggests();
        const editForm = createEditForm(task, draft);
        currentEditForm = editForm;
        if (!keepState || !preserved.conflictVisible) {
            hideConflict();
        } else {
            conflictBanner.hidden = false;
        }
        const commentsSection = keepState
            ? body.querySelector('.project-task-comment-section') ?? createCommentsSection()
            : createCommentsSection();
        const commentsWereRendered = commentsSection.isConnected;
        body.replaceChildren(
            editForm.element,
            createMembershipsSection(task, restoredProjectDraft),
            createDependenciesSection(task, restoredDependencyDraft),
            editForm.titleElement,
            editForm.descriptionElement,
            commentsSection,
        );
        resizeDescription(editForm.descriptionControl);
        if (!commentsWereRendered) {
            void loadComments();
        }
        if (viewState !== null) {
            restoreViewState(viewState);
        }
    }

    function flushDeferredActionRender() {
        if (!renderDeferred || closed || hasPendingActionDraft()) {
            return false;
        }
        renderDeferred = false;
        const deferred = deferredRenderState;
        deferredRenderState = null;
        const latestEditState = captureEditState();
        const hadDeferredContentAdvance = deferredContentAdvance;
        const contentAdvancedWithoutEdits = hadDeferredContentAdvance
            && deferredContentGeneration === editGeneration;
        deferredContentAdvance = false;
        if (hadDeferredContentAdvance && !contentAdvancedWithoutEdits && !conflictBlocked) {
            showConflict();
        }
        const useDeferred = deferred !== null
            && deferred.operationId === requestId
            && deferred.preserved !== null
            && typeof deferred.preserved === 'object'
            && deferred.generation === editGeneration
            && deferred.conflictBlocked === conflictBlocked
            && (deferred.preserved.draft === null
                || (deferred.revision === currentRevision && deferred.dirty === dirty));
        // Relationship drafts are always recaptured: opening, cancelling, or
        // editing one while another mutation finishes must win over an older
        // deferred snapshot. Content drafts retain the revision safeguards above.
        const preserved = useDeferred
            ? {
                ...deferred.preserved,
                dependencyDraft: latestEditState.dependencyDraft,
                projectDraft: latestEditState.projectDraft,
            }
            : latestEditState;
        if (dependencyDraft?.completed === true && dependencyDraft.succeeded === true) {
            preserved.dependencyDraft = null;
        }
        if (projectDraft?.completed === true && projectDraft.succeeded === true) {
            preserved.projectDraft = null;
        }
        renderTask(preserved);
        return true;
    }

    function captureViewState() {
        const documentedActive = document.activeElement;
        const active = documentedActive instanceof HTMLElement && element.contains(documentedActive)
            ? documentedActive
            : null;
        const selection = active !== null && supportsTextSelection(active)
            ? {
                start: active.selectionStart,
                end: active.selectionEnd,
                direction: active.selectionDirection,
            }
            : null;
        const restoreProjectAdd = projectDraft?.focusAddAfterRefresh === true
            && (active === null || (projectDraft.form?.contains(active) ?? false));
        const restoreDependencyAdd = !restoreProjectAdd && dependencyDraft?.focusAddAfterRefresh === true
            && (active === null || (dependencyDraft.row?.contains(active) ?? false));
        return {
            panelScroll: element.scrollTop,
            pageX: window.scrollX,
            pageY: window.scrollY,
            boardScroll: element.closest('.project-board-layout')
                ?.querySelector('.project-board-columns')?.scrollLeft ?? null,
            active,
            activeSelector: restoreProjectAdd
                ? '.project-task-project-add'
                : (restoreDependencyAdd
                    ? '.project-task-dependency-add'
                    : (active === null ? null : focusSelector(active))),
            selection,
        };
    }

    function focusSelector(active) {
        if (active.id !== '') {
            return `#${CSS.escape(active.id)}`;
        }
        const name = active.getAttribute('name');
        const form = active.closest('form');
        if (name !== null && form !== null) {
            const formClass = [...form.classList].find((entry) => entry.startsWith('project-task-'));
            const formSelector = formClass === undefined ? 'form' : `form.${CSS.escape(formClass)}`;
            return `${formSelector} [name="${CSS.escape(name)}"]`;
        }
        const controlClass = [...active.classList].find((entry) => entry.startsWith('project-task-'));
        if (controlClass === undefined) {
            return null;
        }
        const row = active.closest('[data-project-id], [data-task-id], [data-field-id]');
        if (row !== null) {
            const attribute = ['data-project-id', 'data-task-id', 'data-field-id']
                .find((entry) => row.hasAttribute(entry));
            if (attribute !== undefined) {
                const rowSelector = `${row.tagName.toLowerCase()}[${attribute}="${CSS.escape(row.getAttribute(attribute))}"]`;
                return row === active
                    ? `${rowSelector}.${CSS.escape(controlClass)}`
                    : `${rowSelector} .${CSS.escape(controlClass)}`;
            }
        }
        return `.${CSS.escape(controlClass)}`;
    }

    function restoreViewState(state) {
        element.scrollTop = state.panelScroll;
        const boardColumns = element.closest('.project-board-layout')
            ?.querySelector('.project-board-columns');
        if (boardColumns !== null && boardColumns !== undefined && state.boardScroll !== null) {
            boardColumns.scrollLeft = state.boardScroll;
        }
        window.scrollTo(state.pageX, state.pageY);
        const target = state.active?.isConnected
            ? state.active
            : state.activeSelector === null
                ? null
                : element.querySelector(state.activeSelector);
        if (target instanceof HTMLElement) {
            target.focus({preventScroll: true});
            if (state.selection !== null && supportsTextSelection(target)) {
                target.setSelectionRange(
                    state.selection.start,
                    state.selection.end,
                    state.selection.direction,
                );
            }
        }
        element.scrollTop = state.panelScroll;
    }

    function notifyChanged(details = null) {
        const viewState = captureViewState();
        const generation = editGeneration;
        const lifecycle = lifecycleId;
        const restore = () => {
            if (!closed && generation === editGeneration && lifecycle === lifecycleId) {
                restoreViewState(viewState);
            }
        };
        let result;
        try {
            result = details === null ? onChanged() : onChanged(details);
        } finally {
            restore();
        }
        if (result !== null && typeof result?.then === 'function') {
            // The board preserves its own state at the actual render. Never
            // reapply this older snapshot after a delayed refresh: the user may
            // have typed, moved focus, scrolled, or closed the panel meanwhile.
            void Promise.resolve(result).then(() => {}, () => {});
        }
    }

    function createEditForm(task, draft = null) {
        const draftValues = draft !== null && typeof draft === 'object' ? draft : null;
        const titleField = createField({
            label: 'Title',
            name: 'title',
            value: draftValues === null ? task.title : (draftValues.title ?? task.title),
        });
        titleField.input.setAttribute('maxlength', String(TASK_TITLE_MAX_LENGTH));
        titleField.input.addEventListener('input', () => markEdited(false));
        const descriptionControl = el('textarea', {
            className: 'field-input project-task-description',
            attributes: {
                name: 'description',
                rows: '1',
                maxlength: String(TASK_DESCRIPTION_MAX_LENGTH),
            },
        });
        descriptionControl.value = draftValues === null
            ? task.description
            : (draftValues.description ?? task.description);
        descriptionControl.addEventListener('input', () => {
            resizeDescription(descriptionControl);
            markEdited(false);
        });
        const descriptionError = el('p', {
            className: 'field-error',
            attributes: {hidden: 'hidden'},
        });
        const descriptionField = createControlField({
            label: 'Description',
            name: 'description',
            control: descriptionControl,
            errorElement: descriptionError,
        });
        const priorityControl = el('input', {
            className: 'field-input project-task-field-control',
            attributes: {name: 'priority', id: 'field-priority', type: 'number', min: '1', max: '10', step: '1'},
        });
        priorityControl.value = draftValues === null
            ? String(task.priority)
            : String(draftValues.priority ?? task.priority);
        priorityControl.addEventListener('input', () => markEdited(false));
        priorityControl.addEventListener('change', () => markEdited(true));
        const priorityError = el('p', {
            className: 'field-error',
            attributes: {hidden: 'hidden'},
        });
        const draftFieldValues = draftValues !== null
            && draftValues.fieldValues !== null
            && typeof draftValues.fieldValues === 'object'
            && !Array.isArray(draftValues.fieldValues)
            ? draftValues.fieldValues
            : null;
        const dynamicEntries = task.fields.map((field) => createDynamicField(
            field,
            task.fieldValues,
            draftFieldValues,
        ));
        for (const entry of dynamicEntries) {
            if (['select', 'checkbox', 'date'].includes(entry.field.type)) {
                entry.control.addEventListener('change', () => markEdited(true));
            } else {
                entry.control.addEventListener('input', () => markEdited(false));
                if (entry.field.type === 'number') {
                    entry.control.addEventListener('change', () => markEdited(true));
                }
            }
        }
        const fieldsTable = createFieldsTable(
            task,
            priorityControl,
            priorityError,
            dynamicEntries,
            membershipForProject(task, projectId),
        );
        // Content controls are split into sibling forms so the action sections
        // can sit between the core table and Title/Description without ever
        // nesting the project, dependency, or comment forms.
        const form = el('form', {
            className: 'form project-task-edit-form project-task-core-form',
            attributes: {novalidate: 'novalidate', 'data-task-section': 'core'},
            children: [fieldsTable],
        });
        titleField.wrapper.classList.add('project-task-title-field');
        descriptionField.wrapper.classList.add('project-task-description-field');
        const titleForm = el('form', {
            className: 'project-task-content-form project-task-title-form',
            attributes: {novalidate: 'novalidate'},
            children: [titleField.wrapper],
        });
        const descriptionForm = el('form', {
            className: 'project-task-content-form project-task-description-form',
            attributes: {novalidate: 'novalidate'},
            children: [descriptionField.wrapper],
        });
        const titleElement = el('section', {
            className: 'project-task-section project-task-title-section',
            attributes: {'data-task-section': 'title', 'aria-label': 'Title'},
            children: [titleForm],
        });
        const descriptionElement = el('section', {
            className: 'project-task-section project-task-description-section',
            attributes: {'data-task-section': 'description', 'aria-label': 'Description'},
            children: [descriptionForm],
        });
        const fields = {
            title: titleField,
            description: descriptionField,
            priority: {input: priorityControl, errorElement: priorityError},
            ...Object.fromEntries(dynamicEntries.map((entry) => [
                `dynamic-${entry.field.id}`,
                {input: entry.control, errorElement: entry.errorElement},
            ])),
        };

        function captureDraft() {
            return {
                title: titleField.input.value,
                description: descriptionControl.value,
                priority: priorityControl.value,
                fieldValues: Object.fromEntries(dynamicEntries.map((entry) => [
                    String(entry.field.id),
                    readDynamicValue(entry.field, entry.control),
                ])),
                revision: currentRevision,
            };
        }

        function readDraft() {
            const titleValue = titleField.input.value.trim();
            const priority = Number(priorityControl.value);
            const errors = {
                title: titleValue === ''
                    ? 'Enter a title.'
                    : [...titleValue].length > TASK_TITLE_MAX_LENGTH
                        ? `Title must be at most ${TASK_TITLE_MAX_LENGTH} characters.`
                        : null,
                description: [...descriptionControl.value].length > TASK_DESCRIPTION_MAX_LENGTH
                    ? `Description must be at most ${TASK_DESCRIPTION_MAX_LENGTH} characters.`
                    : null,
                priority: !priorityControl.validity.badInput
                    && Number.isInteger(priority) && priority >= 1 && priority <= 10
                    ? null
                    : 'Priority must be between 1 (highest) and 10 (lowest).',
            };
            for (const entry of dynamicEntries) {
                const {field, control} = entry;
                const value = readDynamicValue(field, control);
                let error = null;
                if (control.validity.badInput) {
                    error = `Enter a valid ${field.type} value.`;
                } else if (field.type === 'text' && [...value].length > TASK_TEXT_FIELD_MAX_LENGTH) {
                    error = `Text must be at most ${TASK_TEXT_FIELD_MAX_LENGTH} characters.`;
                } else if (field.type === 'number' && value !== '' && !Number.isFinite(Number(value))) {
                    error = 'Enter a numeric value.';
                } else if (field.type === 'date' && value !== '' && !isValidDateValue(value)) {
                    error = 'Enter a date in Y-m-d format.';
                } else if (field.type === 'select' && value !== '' && !field.options.includes(value)) {
                    error = 'Choose one of the available options.';
                }
                errors[`dynamic-${field.id}`] = error;
            }
            setFieldErrors(fields, errors);
            if (Object.values(errors).some(Boolean)) {
                return null;
            }
            return {
                title: titleValue,
                description: descriptionControl.value,
                priority,
                fieldValues: Object.fromEntries(dynamicEntries.map((entry) => [
                    String(entry.field.id),
                    readDynamicValue(entry.field, entry.control),
                ])),
            };
        }

        const submitContent = (event) => {
            event.preventDefault();
            markEdited(true);
        };
        for (const contentForm of [form, titleForm, descriptionForm]) {
            contentForm.addEventListener('submit', submitContent);
        }

        return {
            element: form,
            titleElement,
            descriptionElement,
            descriptionControl,
            readDraft,
            captureDraft,
        };
    }

    function isValidDateValue(value) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
            return false;
        }
        const date = new Date(`${value}T00:00:00Z`);
        return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value;
    }

    function createDynamicField(field, values, draftValues = null) {
        const key = String(field.id);
        const value = draftValues !== null && Object.prototype.hasOwnProperty.call(draftValues, key)
            ? draftValues[key]
            : values.get(key);
        let control;
        if (field.type === 'select') {
            control = el('select', {
                className: 'field-input',
                children: [
                    el('option', {attributes: {value: ''}, children: '—'}),
                    ...field.options.map((option) => el('option', {
                        attributes: {value: option},
                        children: option,
                    })),
                ],
            });
            control.value = value === undefined || value === null ? '' : String(value);
        } else if (field.type === 'checkbox') {
            control = el('input', {
                className: 'field-input project-task-checkbox',
                attributes: {type: 'checkbox'},
            });
            control.checked = isChecked(value);
        } else {
            const type = field.type === 'number' || field.type === 'date' ? field.type : 'text';
            control = el('input', {
                className: 'field-input',
                attributes: {type},
            });
            control.value = value === undefined || value === null ? '' : String(value);
        }
        const name = `projectField-${field.id}`;
        control.id = `field-${name}`;
        control.setAttribute('name', name);
        if (field.type === 'text') {
            control.setAttribute('maxlength', String(TASK_TEXT_FIELD_MAX_LENGTH));
        }
        const errorElement = el('p', {
            className: 'field-error',
            attributes: {hidden: 'hidden'},
        });
        return {
            field,
            row: createControlFieldRow(field.name, control, errorElement, field.id),
            control,
            errorElement,
        };
    }

    function markEdited(immediate) {
        if (closed || currentEditForm === null || !element.isConnected) {
            return;
        }
        if (deleteInProgress) {
            // The DELETE invalidates older work, not edits made while it is
            // pending. Track them now so a failed DELETE can still flush them.
            editGeneration++;
            dirty = true;
            return;
        }
        editGeneration++;
        dirty = true;
        saveFailure = false;
        closeFailureBanner.hidden = true;
        pendingDiscardAction = null;
        if (deferredContentAdvance && deferredContentGeneration !== editGeneration) {
            deferredContentAdvance = false;
            showConflict();
        }
        if (conflictBlocked) {
            return;
        }
        if (immediate) {
            automaticDueAt = null;
            requestImmediateSave();
            return;
        }
        // This timestamp is deliberately not moved by subsequent keystrokes.
        if (automaticDueAt === null) {
            automaticDueAt = nowFn() + autoSaveDelayMs;
        }
        scheduleAutomaticSave();
    }

    function clearSaveTimer() {
        if (saveTimer !== null) {
            clearTimeoutFn(saveTimer);
            saveTimer = null;
        }
    }

    function canSaveAutomatically() {
        return !closed && !deleteInProgress && !conflictBlocked && !saveFailure
            && dirty && currentEditForm !== null && element.isConnected;
    }

    function scheduleAutomaticSave() {
        if (saveTimer !== null || !canSaveAutomatically() || pendingSave?.explicit === true) {
            return;
        }
        if (automaticDueAt === null) {
            automaticDueAt = nowFn() + autoSaveDelayMs;
        }
        const intervalDue = lastAutomaticStart === null ? 0 : lastAutomaticStart + autoSaveDelayMs;
        const due = Math.max(automaticDueAt, intervalDue);
        automaticDueAt = due;
        saveTimer = setTimeoutFn(() => {
            saveTimer = null;
            if (!canSaveAutomatically()) {
                return;
            }
            pendingSave = coalescePendingSave(false, automaticDueAt);
            pumpSaveQueue();
        }, Math.max(0, due - nowFn()));
    }

    function coalescePendingSave(explicit, due = 0) {
        const previous = pendingSave;
        const keepExplicit = explicit || previous?.explicit === true;
        pendingSave = {
            explicit: keepExplicit,
            due: keepExplicit
                ? 0
                : Math.min(previous?.due ?? Number.POSITIVE_INFINITY, due),
        };
        return pendingSave;
    }

    function requestImmediateSave() {
        if (closed || deleteInProgress || conflictBlocked) {
            return;
        }
        saveFailure = false;
        clearSaveTimer();
        automaticDueAt = null;
        // An explicit close during an already-current request only waits for
        // that request; it must not create a duplicate trailing PATCH.
        if (inFlightSave !== null && inFlightSave.generation === editGeneration && pendingSave === null) {
            return;
        }
        if (dirty || inFlightSave !== null || pendingSave !== null) {
            coalescePendingSave(true);
        }
        pumpSaveQueue();
    }

    function pumpSaveQueue() {
        if (closed || deleteInProgress || !element.isConnected) {
            notifySaveQueueIdle();
            return;
        }
        if (inFlightSave !== null) {
            return;
        }
        if (conflictBlocked || saveFailure) {
            pendingSave = null;
            clearSaveTimer();
            automaticDueAt = null;
            notifySaveQueueIdle();
            return;
        }
        if (pendingSave === null) {
            if (canSaveAutomatically() && automaticDueAt !== null) {
                scheduleAutomaticSave();
            }
            notifySaveQueueIdle();
            return;
        }
        if (!pendingSave.explicit) {
            const intervalDue = lastAutomaticStart === null ? 0 : lastAutomaticStart + autoSaveDelayMs;
            const due = Math.max(pendingSave.due, automaticDueAt ?? 0, intervalDue, nowFn());
            if (due > nowFn()) {
                automaticDueAt = due;
                pendingSave = null;
                scheduleAutomaticSave();
                notifySaveQueueIdle();
                return;
            }
        }
        startContentSave(pendingSave.explicit);
        notifySaveQueueIdle();
    }

    function startContentSave(explicit, keepalive = false) {
        const form = currentEditForm;
        const values = form?.readDraft() ?? null;
        if (form === null || form === undefined || values === null) {
            pendingSave = null;
            automaticDueAt = null;
            clearSaveTimer();
            saveFailure = true;
            notifySaveQueueIdle();
            return;
        }
        const entry = {
            id: ++saveRequestId,
            lifecycle: lifecycleId,
            form,
            values,
            generation: editGeneration,
            revision: currentRevision,
            explicit,
            keepalive,
            promise: null,
        };
        pendingSave = null;
        automaticDueAt = null;
        clearSaveTimer();
        if (!explicit) {
            // Record the actual request start, not the timer's scheduled time.
            lastAutomaticStart = nowFn();
        }
        attemptedRevisions.add(entry.revision);
        inFlightSave = entry;
        entry.promise = (async () => {
            let data;
            try {
                data = await request(projectApiPath(RoutePath.API_PROJECT_TASK_UPDATE, {taskId}), {
                    method: 'PATCH',
                    body: {...values, revision: entry.revision},
                    ...(entry.keepalive ? {keepalive: true} : {}),
                });
            } catch (error) {
                handleContentSaveError(entry, error);
                return;
            }
            // Callback failures are not PATCH failures: the server may already
            // have committed this revision and must not be retried blindly.
            handleContentSaveSuccess(entry, data);
        })();
        void entry.promise.then(
            () => finishContentSave(entry),
            () => finishContentSave(entry),
        );
    }

    function isCurrentContentSave(entry) {
        return !closed && element.isConnected
            && entry.id === saveRequestId
            && entry.lifecycle === lifecycleId
            && currentEditForm === entry.form;
    }

    function handleContentSaveSuccess(entry, data) {
        if (!isCurrentContentSave(entry) || entry.revision !== currentRevision) {
            return;
        }
        const returned = isTaskDetailResponse(data) ? normalizeTaskDetail(data, projectId) : null;
        const returnedRevision = returned?.revision ?? entry.revision + 1;
        if (returnedRevision < entry.revision) {
            return;
        }
        currentRevision = returnedRevision;
        if (returned !== null) {
            currentTask = {...currentTask, ...returned};
            const membership = membershipForProject(currentTask, projectId);
            title.textContent = membership?.projectIdValue
                ? `Task ${membership.projectIdValue}`
                : 'Task';
        } else if (currentTask !== null) {
            currentTask = {
                ...currentTask,
                title: entry.values.title,
                description: entry.values.description,
                priority: entry.values.priority,
                revision: currentRevision,
            };
        }
        dirty = entry.generation !== editGeneration;
        saveFailure = false;
        if (!dirty) {
            automaticDueAt = null;
            clearSaveTimer();
        }
        hideConflict();
        closeFailureBanner.hidden = true;
        pendingDiscardAction = null;
        // No renderTask(), comment reload, success message, or follow-up GET:
        // the current controls, selection, scroll and composers stay untouched.
        notifyChanged({contentSave: true});
    }

    function handleContentSaveError(entry, error) {
        if (!isCurrentContentSave(entry)) {
            return;
        }
        dirty = true;
        pendingSave = null;
        automaticDueAt = null;
        clearSaveTimer();
        if (error?.status === 409) {
            saveFailure = false;
            clearMessage(message);
            showConflict();
        } else {
            // Failed automatic saves stay idle until another edit or an
            // explicit flush; there is no tight retry loop.
            saveFailure = true;
            handleError(error);
        }
    }

    function finishContentSave(entry) {
        if (inFlightSave === entry) {
            inFlightSave = null;
        }
        pumpSaveQueue();
        notifySaveQueueIdle();
    }

    function notifySaveQueueIdle() {
        if (inFlightSave !== null || pendingSave !== null || idleWaiters.length === 0) {
            return;
        }
        idleWaiters.splice(0).forEach((resolve) => resolve());
    }

    function waitForSaveQueueIdle() {
        if (inFlightSave === null && pendingSave === null) {
            return Promise.resolve();
        }
        return new Promise((resolve) => idleWaiters.push(resolve));
    }

    function waitForDelete() {
        if (!deleteInProgress) {
            return Promise.resolve();
        }
        return new Promise((resolve) => deleteWaiters.push(resolve));
    }

    function notifyDeleteFinished() {
        deleteInProgress = false;
        deleteWaiters.splice(0).forEach((resolve) => resolve());
    }

    function flush({discardAction = null} = {}) {
        if (closed) {
            // Teardown invalidates all queued content work, so there is nothing
            // left that could block a confirmed discard or a newer navigation.
            return Promise.resolve(true);
        }
        if (flushPromise === null) {
            flushPromise = performFlush().finally(() => {
                flushPromise = null;
            });
        }
        if (typeof discardAction !== 'function') {
            return flushPromise;
        }
        return flushPromise.then((saved) => {
            if (!saved) {
                offerDiscard(discardAction);
            }
            return saved;
        });
    }

    async function performFlush() {
        // An explicit flush is the retry path after a network/validation error.
        saveFailure = false;
        while (!closed) {
            if (deleteInProgress) {
                await waitForDelete();
                continue;
            }
            if (conflictBlocked) {
                return false;
            }
            if (!dirty && inFlightSave === null && pendingSave === null) {
                return true;
            }
            requestImmediateSave();
            await waitForSaveQueueIdle();
            if (closed) {
                return deleteSucceeded;
            }
            if (deleteInProgress) {
                continue;
            }
            if (conflictBlocked || saveFailure) {
                return false;
            }
            if (!dirty && inFlightSave === null && pendingSave === null) {
                return true;
            }
        }
        // Only successful DELETE makes teardown a successful flush. Other
        // closure during a pending flush must not hide a content failure.
        return deleteSucceeded;
    }

    async function flushForMutation() {
        // SMC-95 permits state/membership/dependency actions while an existing
        // conflict draft is suspended. New content work is still drained first,
        // but successful DELETE teardown must not release an older mutation.
        if (closed) {
            return false;
        }
        if (!deleteInProgress && conflictBlocked && inFlightSave === null && pendingSave === null) {
            return true;
        }
        const saved = await flush();
        if (closed) {
            return false;
        }
        return saved || conflictBlocked;
    }

    function invalidateContentWork({preserveInFlight = false} = {}) {
        // DELETE can overlap a PATCH that already consumed its revision. Keep
        // that entry current so its response can advance the revision if the
        // DELETE fails; final teardown still invalidates it unconditionally.
        if (!preserveInFlight || inFlightSave === null) {
            lifecycleId++;
            saveRequestId++;
        }
        clearSaveTimer();
        pendingSave = null;
        automaticDueAt = null;
        notifySaveQueueIdle();
    }

    function handleBeforeUnload(event) {
        if (closed || (!dirty && !conflictBlocked && inFlightSave === null && pendingSave === null)) {
            return;
        }
        event.preventDefault();
        event.returnValue = '';
    }

    function handlePageHide() {
        if (closed || deleteInProgress || !dirty || conflictBlocked || saveFailure
            || inFlightSave !== null || pendingSave !== null
            || attemptedRevisions.has(currentRevision) || currentEditForm === null) {
            return;
        }
        // Capture synchronously and represent the keepalive as the panel's one
        // in-flight save. A flush during page dismissal therefore waits instead
        // of issuing a duplicate PATCH with the same revision. Browser
        // termination can still prevent the best-effort request from finishing.
        startContentSave(true, true);
    }

    async function overwriteWithDraft() {
        const editForm = currentEditForm;
        if (closed || conflictBusy || editForm === null) {
            return;
        }
        const currentRequest = ++requestId;
        conflictBusy = true;
        setConflictBusy(true);
        clearMessage(message);
        let succeeded = false;
        let latestFetched = false;
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT_TASK, {taskId}));
            if (closed || currentRequest !== requestId || currentEditForm !== editForm) {
                return;
            }
            const latest = normalizeTaskDetail(data, projectId);
            currentRevision = latest.revision;
            currentTask = {...currentTask, ...latest};
            latestFetched = true;
            // Only this explicit action lifts the conflict suspension. The
            // draft still goes through the same serialized queue as every
            // other content save, including edits made during the GET.
            conflictBlocked = false;
            conflictBanner.hidden = true;
            dirty = true;
            saveFailure = false;
            succeeded = await flush();
            if (!succeeded && !saveFailure) {
                showConflict();
            }
        } catch (error) {
            if (closed || currentRequest !== requestId) {
                return;
            }
            if (error?.status === 409) {
                clearMessage(message);
            } else {
                handleError(error);
            }
            showConflict();
        } finally {
            conflictBusy = false;
            if (conflictBanner.isConnected) {
                setConflictBusy(false);
            }
            if (!succeeded && !closed && currentRequest === requestId && (!latestFetched || !saveFailure)) {
                conflictBlocked = true;
                conflictBanner.hidden = false;
            }
        }
    }

    async function loadLatestAfterDiscard() {
        if (closed || conflictBusy) {
            return;
        }
        const currentRequest = ++requestId;
        const generation = editGeneration;
        conflictBusy = true;
        setConflictBusy(true);
        invalidateContentWork();
        clearMessage(message);
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT_TASK, {taskId}));
            if (closed || currentRequest !== requestId) {
                return;
            }
            if (generation !== editGeneration) {
                // The user confirmed discarding the old draft, not edits made
                // while the GET was pending. Keep those edits and require a new
                // explicit Load latest confirmation.
                showConflict();
                return;
            }
            applyTask(data);
        } catch (error) {
            if (closed || currentRequest !== requestId) {
                return;
            }
            handleError(error);
            showConflict();
        } finally {
            conflictBusy = false;
            if (conflictBanner.isConnected) {
                setConflictBusy(false);
            }
        }
    }

    function createMembershipsSection(task, restoredDraft = null) {
        const showRemove = task.memberships.length > 1;
        const rows = task.memberships.map((membership) => createMembership(task, membership, showRemove));
        if (rows.length === 0) {
            rows.push(el('tr', {
                className: 'project-task-empty-row',
                children: el('td', {
                    attributes: {colspan: showRemove ? '4' : '3'},
                    className: 'project-task-empty',
                    children: 'No project memberships.',
                }),
            }));
        }
        const table = el('table', {
            className: 'project-task-memberships project-task-projects-table',
            attributes: {'aria-label': 'Projects'},
            children: el('tbody', {children: rows}),
        });
        const addButton = el('button', {
            className: 'button button--link project-task-project-add project-task-add-icon',
            attributes: {
                type: 'button',
                id: projectAddButtonId,
                'aria-label': 'Add to project',
                'aria-expanded': 'false',
                'aria-controls': projectFormId,
            },
            children: '+',
        });
        const header = el('div', {
            className: 'project-task-section-header',
            children: [
                el('h3', {className: 'project-task-section-title', children: 'Projects'}),
                addButton,
            ],
        });
        const projectInput = el('input', {
            className: 'field-input',
            attributes: {
                type: 'text',
                id: projectInputId,
                name: 'projectId',
                placeholder: 'Search projects or enter numeric ID',
                'aria-label': 'Add to project',
            },
        });
        const projectSubmit = el('button', {
            className: 'button project-task-project-submit',
            attributes: {type: 'submit'},
            children: 'Add project',
        });
        const projectCancel = el('button', {
            className: 'button button--link project-task-project-cancel project-task-remove-icon',
            attributes: {type: 'button', 'aria-label': 'Cancel unsaved project'},
            children: '−',
        });
        const projectSuggestContainer = el('div', {
            className: 'auto-suggest project-task-project-suggest',
            children: projectInput,
        });
        const addProjectForm = el('form', {
            className: 'project-task-inline-form project-task-project-form',
            attributes: {
                id: projectFormId,
                novalidate: 'novalidate',
                hidden: 'hidden',
                'aria-busy': 'false',
            },
            children: [projectSuggestContainer, projectSubmit, projectCancel],
        });
        const excludedProjectIds = new Set(
            task.memberships.map((membership) => String(membership.projectId)),
        );
        const draft = {
            value: restoredDraft?.value ?? '',
            selected: restoredDraft?.selected ?? null,
            pending: false,
            completed: false,
            succeeded: false,
            input: projectInput,
            form: addProjectForm,
            submitButton: projectSubmit,
            cancelButton: projectCancel,
            autoSuggest: null,
            focusControl: null,
            focusSelection: null,
            focusAddAfterRefresh: false,
        };
        projectInput.value = draft.value;

        function updateAddState() {
            const open = projectDraft === draft;
            const deferredSuccess = open && renderDeferred
                && draft.completed === true && draft.succeeded === true;
            const disableControls = open && (draft.pending || deferredSuccess);
            addButton.disabled = open;
            addButton.setAttribute('aria-expanded', String(open));
            addProjectForm.hidden = !open;
            addProjectForm.setAttribute('aria-busy', String(open && draft.pending));
            for (const control of [projectInput, projectSubmit, projectCancel]) {
                control.disabled = disableControls;
            }
        }

        function setDraftPending(pending) {
            if (projectDraft !== draft) {
                return;
            }
            draft.pending = pending;
            updateAddState();
        }

        function restoreDraftFocus() {
            if (draft.focusControl?.isConnected !== true) {
                return;
            }
            draft.focusControl.focus({preventScroll: true});
            if (draft.focusSelection !== null && supportsTextSelection(draft.focusControl)) {
                draft.focusControl.setSelectionRange(
                    draft.focusSelection.start,
                    draft.focusSelection.end,
                    draft.focusSelection.direction,
                );
            }
        }

        function openProjectDraft() {
            if (closed) {
                return;
            }
            if (projectDraft !== null) {
                projectDraft.input?.focus({preventScroll: true});
                return;
            }
            projectSuggest.clear();
            reconciliationDiscards.delete(draft);
            draft.value = '';
            draft.selected = null;
            draft.pending = false;
            draft.completed = false;
            draft.succeeded = false;
            draft.focusControl = null;
            draft.focusSelection = null;
            draft.focusAddAfterRefresh = false;
            projectDraft = draft;
            updateAddState();
            projectInput.focus({preventScroll: true});
        }

        function cancelProjectDraft() {
            if (projectDraft !== draft || draft.pending) {
                return;
            }
            projectSuggest.clear();
            reconciliationDiscards.delete(draft);
            draft.value = '';
            draft.selected = null;
            draft.completed = false;
            draft.succeeded = false;
            draft.focusControl = null;
            draft.focusSelection = null;
            draft.focusAddAfterRefresh = false;
            projectDraft = null;
            updateAddState();
            if (!closed && addButton.isConnected) {
                addButton.focus({preventScroll: true});
            }
        }

        const projectSuggest = registerAutoSuggest(attachAutoSuggest({
            input: projectInput,
            container: projectSuggestContainer,
            submitButton: projectSubmit,
            setTimeoutFn,
            clearTimeoutFn,
            loadSuggestions: (query, options) => loadProjectSuggestions(
                query,
                options,
                excludedProjectIds,
            ),
            onInvalid: () => showMessage(message, 'Enter a valid project ID.'),
            onSubmit: async (targetProjectId, rawSuggestion) => {
                if (projectDraft !== draft || draft.pending || (draft.completed && draft.succeeded)) {
                    return false;
                }
                reconciliationDiscards.delete(draft);
                draft.selected = rawSuggestion ?? null;
                draft.value = projectInput.value;
                draft.focusControl = addProjectForm.contains(document.activeElement)
                    ? document.activeElement
                    : null;
                draft.focusSelection = draft.focusControl !== null && supportsTextSelection(draft.focusControl)
                    ? {
                        start: draft.focusControl.selectionStart,
                        end: draft.focusControl.selectionEnd,
                        direction: draft.focusControl.selectionDirection,
                    }
                    : null;
                draft.completed = false;
                draft.succeeded = false;
                setDraftPending(true);
                const succeeded = await changeProject(
                    projectApiPath(RoutePath.API_PROJECT_TASK_ADD_PROJECT, {taskId: task.id ?? taskId}),
                    {projectId: targetProjectId},
                    'Task added to project.',
                    'The task is already in that project.',
                    {draft},
                );
                if (projectDraft === draft && addProjectForm.isConnected) {
                    draft.completed = true;
                    draft.succeeded = succeeded;
                    if (!succeeded) {
                        draft.focusAddAfterRefresh = false;
                    }
                    setDraftPending(false);
                    if (!succeeded) {
                        restoreDraftFocus();
                    }
                }
                flushDeferredActionRender();
                if (succeeded && !renderDeferred && projectDraft === draft && addProjectForm.isConnected) {
                    projectSuggest.clear();
                    reconciliationDiscards.delete(draft);
                    projectDraft = null;
                    draft.value = '';
                    draft.selected = null;
                    updateAddState();
                    if (draft.focusAddAfterRefresh && addButton.isConnected) {
                        addButton.focus({preventScroll: true});
                    }
                }
                // A completed request must not be cleared or submitted again
                // while another relationship mutation still owns the deferred render.
                return succeeded && !renderDeferred;
            },
            onSubmitError: (error) => handleError(error, 'The task could not be added to that project.'),
        }));
        draft.autoSuggest = projectSuggest;
        if (draft.selected !== null) {
            projectSuggest.restoreSelection?.(draft.selected, draft.value);
        }
        projectInput.addEventListener('input', () => {
            if (draft.pending || (renderDeferred && draft.completed && draft.succeeded)) {
                return;
            }
            reconciliationDiscards.delete(draft);
            draft.selected = null;
            draft.value = projectInput.value;
            draft.completed = false;
            draft.succeeded = false;
        });
        projectCancel.addEventListener('click', cancelProjectDraft);
        addProjectForm.addEventListener('submit', (event) => {
            event.preventDefault();
            if (projectDraft === draft && !draft.pending && !(draft.completed && draft.succeeded)) {
                void projectSuggest.submit();
            }
        });
        addButton.addEventListener('click', openProjectDraft);
        addButton.addEventListener('keydown', (event) => {
            if (event.defaultPrevented || event.isComposing || (event.key !== 'Enter' && event.key !== ' ')) {
                return;
            }
            // Prevent the native click as well, so keyboard activation opens once.
            event.preventDefault();
            if (!event.repeat) {
                openProjectDraft();
            }
        });
        if (restoredDraft !== null && typeof restoredDraft === 'object') {
            projectDraft = draft;
        }
        updateAddState();
        return el('section', {
            className: 'project-task-section project-task-projects',
            attributes: {'data-task-section': 'projects'},
            children: [header, table, addProjectForm],
        });
    }

    function createMembership(task, membership, showRemove) {
        const projectName = membership.projectName || `Project #${membership.projectId}`;
        const stateSelect = el('select', {
            className: 'field-input project-task-state-select',
            attributes: {'aria-label': `State in ${projectName}`},
            children: membership.states.map((state) => el('option', {
                attributes: {value: state.id ?? ''},
                children: state.name || `State ${state.id}`,
            })),
        });
        if (membership.stateId !== undefined) {
            stateSelect.value = String(membership.stateId);
        }
        stateSelect.addEventListener('change', () => {
            const stateId = positiveInteger(stateSelect.value);
            if (stateId === null) {
                showMessage(message, 'Choose a state.');
                return;
            }
            void changeState(membership, stateId, stateSelect);
        });
        const cells = [
            el('th', {
                className: 'project-task-membership-header',
                attributes: {scope: 'row'},
                children: el('span', {
                    className: 'project-task-project-name',
                    children: projectName,
                }),
            }),
            el('td', {
                className: 'project-task-project-id-cell',
                children: el('span', {
                    className: 'project-task-project-id',
                    children: membership.projectIdValue,
                }),
            }),
            el('td', {
                className: 'project-task-state-controls',
                children: stateSelect,
            }),
        ];
        if (showRemove) {
            const removeProject = el('button', {
                className: 'button button--link project-task-project-remove project-task-remove-icon',
                attributes: {
                    type: 'button',
                    'data-project-id': membership.projectId ?? '',
                    'aria-label': `Remove from project ${projectName}`,
                },
                children: '−',
            });
            removeProject.addEventListener('click', () => {
                void removeMembership(task, membership, removeProject);
            });
            cells.push(el('td', {
                className: 'project-task-membership-actions project-task-remove-column',
                children: removeProject,
            }));
        }
        return el('tr', {
            className: 'project-task-membership',
            attributes: {'data-project-id': membership.projectId ?? ''},
            children: cells,
        });
    }

    async function removeMembership(task, membership, button) {
        if (closed || button.disabled) {
            return;
        }
        button.disabled = true;
        const projectName = membership.projectName || `Project #${membership.projectId}`;
        const taskName = task.title || `Task #${task.id ?? taskId}`;
        try {
            const dialog = createConfirmDialog({
                message: `Remove task "${taskName}" from project "${projectName}"? `
                    + `This removes the task's membership and state in ${projectName}; the task itself is not deleted.`,
                confirmLabel: 'Remove from project',
                cancelLabel: 'Keep in project',
            });
            if (!(await dialog.result) || closed) {
                return;
            }
            clearMessage(message);
            await changeProject(
                projectApiPath(RoutePath.API_PROJECT_TASK_REMOVE_PROJECT, {taskId: task.id ?? taskId}),
                {projectId: membership.projectId},
                'Task removed from project.',
                'A task must belong to at least one project.',
            );
        } catch (error) {
            if (!closed) {
                handleError(error, 'A task must belong to at least one project.');
            }
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function changeState(membership, stateId, button) {
        if (closed || button.disabled) {
            return;
        }
        const operation = beginMutation();
        let succeeded = false;
        button.disabled = true;
        try {
            if (!(await flushForMutation()) || closed || isSupersededMutation(operation)) {
                return;
            }
            const currentId = currentTask?.id ?? taskId;
            const data = await postMutation(operation, projectApiPath(RoutePath.API_PROJECT_TASK_STATE, {
                projectId: membership.projectId,
                taskId: currentId,
            }), {stateId});
            if (closed) {
                return;
            }
            if (needsReconciliation(operation)) {
                await reconcileTask();
                return;
            }
            const response = asObject(data);
            const responseTask = asObject(firstValue(response.task, response));
            const responseId = firstValue(responseTask.id, responseTask.taskId, response.taskId);
            const completeDetail = isTaskDetailResponse(data)
                && responseId !== undefined && responseId !== null
                && String(responseId) === String(currentId);
            if (completeDetail && pendingMutations.size > 0) {
                // An overlapping full response must update every action-owned
                // section, not just the membership named by this POST.
                succeeded = await applyActionTaskResponse(data, {operation});
                return;
            }
            const currentRequest = ++requestId;
            showMessage(message, 'Task state updated.', 'success');
            notifyChanged();
            if (needsReconciliation(operation)) {
                await reconcileTask();
                return;
            }
            if (currentRequest !== requestId) {
                return;
            }
            // The ordinary isolated transition keeps its no-GET, same-form
            // behavior; only overlapping responses need complete reconciliation.
            applyStateSync(currentId, membership.projectId, stateId, data);
            if (hasPendingActionDraft()) {
                renderTask(captureEditState(), currentRequest);
            }
            succeeded = true;
        } catch (error) {
            if (!closed && !isSupersededMutation(operation)) {
                handleError(
                    error,
                    (currentTask?.hiddenDependencyCount ?? 0) > 0
                        ? 'This transition is blocked by dependencies you cannot see.'
                        : 'This transition is blocked by unfinished dependencies.',
                );
            }
        } finally {
            settleMutation(operation);
            if (button.isConnected) {
                if (!succeeded) {
                    // Restore the newest persisted value so selecting the same
                    // state again emits a change and retries the transition.
                    const appliedMembership = currentTask?.memberships.find(
                        (entry) => String(entry.projectId) === String(membership.projectId),
                    ) ?? membership;
                    button.value = String(appliedMembership.stateId ?? '');
                }
                button.disabled = false;
            }
        }
    }

    async function changeProject(url, body, successMessage, conflictMessage, {draft = null} = {}) {
        if (closed) {
            return false;
        }
        const operation = beginMutation();
        try {
            if (!(await flushForMutation()) || closed || isSupersededMutation(operation)) {
                return false;
            }
            const data = await postMutation(operation, url, body);
            if (closed) {
                return false;
            }
            if (!isSupersededMutation(operation)) {
                showMessage(message, successMessage, 'success');
                notifyChanged();
            }
            if (draft !== null && projectDraft === draft) {
                draft.focusAddAfterRefresh = draft.focusControl !== null;
            }
            return await applyActionTaskResponse(data, {
                discardProjectDraft: draft,
                operation,
            }) !== false;
        } catch (error) {
            if (!closed && !isSupersededMutation(operation)) {
                handleError(error, conflictMessage);
            }
            return false;
        } finally {
            settleMutation(operation);
        }
    }

    function createDependenciesSection(task, restoredDraft = null) {
        const tbody = el('tbody');
        const table = el('table', {
            className: 'project-task-dependencies-table',
            attributes: {'aria-label': 'Dependencies'},
            children: [tbody],
        });
        const empty = el('p', {
            className: 'project-task-empty',
            children: task.hiddenDependencyCount > 0
                ? 'No dependencies are visible to you.'
                : 'No dependencies.',
        });
        const addButton = el('button', {
            className: 'button button--link project-task-dependency-add project-task-add-icon',
            attributes: {
                type: 'button',
                'aria-label': 'Add dependency',
                'aria-expanded': 'false',
            },
            children: '+',
        });
        const header = el('div', {
            className: 'project-task-section-header',
            children: [
                el('h3', {className: 'project-task-section-title', children: 'Dependencies'}),
                addButton,
            ],
        });
        const hiddenDependencies = task.hiddenDependencyCount === 0
            ? null
            : el('p', {
                className: 'project-task-hidden-dependencies',
                children: task.hiddenDependencyCount === 1
                    ? '1 dependency is not visible to you and blocks transitions into WIP or later states.'
                    : `${task.hiddenDependencyCount} dependencies are not visible to you and block transitions into WIP or later states.`,
            });
        const section = el('section', {
            className: 'project-task-section project-task-dependency-section',
            attributes: {'data-task-section': 'dependencies'},
            children: [header, table, empty, hiddenDependencies],
        });
        const excludedTaskIds = new Set([
            String(task.id ?? taskId),
            ...task.dependencies.map((dependency) => String(dependency.taskId)),
            ...task.dependents.map((dependency) => String(dependency.taskId)),
        ]);

        function updateEmptyState() {
            empty.hidden = tbody.children.length > 0;
        }

        function updateAddState() {
            const open = dependencyDraft !== null;
            addButton.disabled = open;
            addButton.setAttribute('aria-expanded', String(open));
        }

        function updateDraftProject(draft) {
            const reference = draft.selected?.projectIdValue ?? '';
            draft.projectCell.replaceChildren(el('span', {
                className: 'project-task-dependency-draft-project',
                children: reference === '' ? '—' : `🏷️ ${reference}`,
            }));
            draft.projectCell.setAttribute(
                'aria-label',
                reference === '' ? 'Selected Project ID: none' : `Selected Project ID: ${reference}`,
            );
        }

        function setDraftPending(draft, pending) {
            const deferredSuccess = dependencyDraft === draft && renderDeferred
                && draft.completed === true && draft.succeeded === true;
            const disabled = pending || deferredSuccess;
            draft.pending = pending;
            draft.row?.setAttribute('aria-busy', String(pending));
            for (const control of [draft.relationSelect, draft.input, draft.cancelButton, draft.submitButton]) {
                if (control !== null && control !== undefined) {
                    control.disabled = disabled;
                }
            }
            updateAddState();
        }

        function removeDraftRow(draft, {focusAdd = true} = {}) {
            if (draft.autoSuggest !== null && draft.autoSuggest !== undefined) {
                draft.autoSuggest.destroy();
                autoSuggestInstances.delete(draft.autoSuggest);
            }
            draft.row?.remove();
            if (dependencyDraft === draft) {
                dependencyDraft = null;
            }
            updateAddState();
            updateEmptyState();
            if (focusAdd && !closed && addButton.isConnected) {
                addButton.focus({preventScroll: true});
            }
        }

        function createDraftRow(draft) {
            const relationSelect = el('select', {
                className: 'field-input project-task-dependency-relation-select',
                attributes: {'aria-label': 'Dependency relation'},
                children: [
                    el('option', {attributes: {value: 'dependsOn'}, children: 'Depends On'}),
                    el('option', {attributes: {value: 'blocks'}, children: 'Blocks'}),
                ],
            });
            relationSelect.value = draft.relation;
            const dependencyInput = el('input', {
                className: 'field-input',
                attributes: {
                    type: 'text',
                    name: 'taskId',
                    placeholder: 'Search tasks or enter numeric ID',
                    'aria-label': draft.relation === 'blocks' ? 'Task to block' : 'Task to depend on',
                },
            });
            dependencyInput.id = 'project-task-add-dependency';
            dependencyInput.value = draft.value ?? draft.selected?.label ?? '';
            const dependencySuggestContainer = el('div', {
                className: 'auto-suggest project-task-dependency-suggest',
                children: dependencyInput,
            });
            const dependencySubmit = el('button', {
                className: 'button project-task-dependency-submit',
                attributes: {type: 'submit', 'aria-label': 'Add dependency'},
                children: 'Add dependency',
            });
            const dependencyForm = el('form', {
                className: 'project-task-dependency-form',
                attributes: {novalidate: 'novalidate'},
                children: [dependencySuggestContainer, dependencySubmit],
            });
            const projectCell = el('td', {
                className: 'project-task-dependency-project project-task-dependency-draft-project',
                attributes: {'aria-label': 'Selected Project ID: none'},
            });
            const cancelButton = el('button', {
                className: 'button button--link project-task-dependency-cancel project-task-remove-icon',
                attributes: {type: 'button', 'aria-label': 'Cancel unsaved dependency'},
                children: '−',
            });
            const row = el('tr', {
                className: 'project-task-dependency project-task-dependency-draft',
                attributes: {
                    'data-draft-row': 'true',
                    'data-relation': draft.relation,
                    'aria-busy': 'false',
                },
                children: [
                    el('td', {
                        className: 'project-task-dependency-relation',
                        children: relationSelect,
                    }),
                    projectCell,
                    el('td', {
                        className: 'project-task-dependency-title',
                        children: [
                            el('label', {
                                className: 'project-task-sr-only',
                                attributes: {for: dependencyInput.id},
                                children: 'Dependency task',
                            }),
                            dependencyForm,
                        ],
                    }),
                    el('td', {
                        className: 'project-task-dependency-state-cell',
                        children: createDependencyStateBadge(null, draft.relation, true),
                    }),
                    el('td', {
                        className: 'project-task-dependency-actions project-task-remove-column',
                        children: cancelButton,
                    }),
                ],
            });
            Object.assign(draft, {
                row,
                relationSelect,
                input: dependencyInput,
                form: dependencyForm,
                projectCell,
                cancelButton,
                submitButton: dependencySubmit,
                autoSuggest: null,
                value: dependencyInput.value,
            });
            relationSelect.addEventListener('change', () => {
                if (draft.pending) {
                    return;
                }
                draft.relation = relationSelect.value === 'blocks' ? 'blocks' : 'dependsOn';
                row.setAttribute('data-relation', draft.relation);
                dependencyInput.setAttribute(
                    'aria-label',
                    draft.relation === 'blocks' ? 'Task to block' : 'Task to depend on',
                );
            });
            cancelButton.addEventListener('click', () => {
                if (!draft.pending) {
                    removeDraftRow(draft);
                }
            });
            const autoSuggest = registerAutoSuggest(attachAutoSuggest({
                input: dependencyInput,
                container: dependencySuggestContainer,
                submitButton: dependencySubmit,
                setTimeoutFn,
                clearTimeoutFn,
                loadSuggestions: (query, options) => loadTaskSuggestions(
                    query,
                    options,
                    projectId,
                    excludedTaskIds,
                ),
                onInvalid: () => showMessage(message, 'Enter a valid task ID.'),
                onSubmit: async (selectedId, rawSuggestion) => {
                    if (dependencyDraft !== draft || draft.pending || (draft.completed && draft.succeeded)) {
                        return false;
                    }
                    draft.selected = rawSuggestion ?? null;
                    draft.value = dependencyInput.value;
                    updateDraftProject(draft);
                    draft.focusControl = draft.row.contains(document.activeElement)
                        ? document.activeElement
                        : null;
                    draft.focusSelection = draft.focusControl !== null && supportsTextSelection(draft.focusControl)
                        ? {
                            start: draft.focusControl.selectionStart,
                            end: draft.focusControl.selectionEnd,
                            direction: draft.focusControl.selectionDirection,
                        }
                        : null;
                    draft.completed = false;
                    draft.succeeded = false;
                    setDraftPending(draft, true);
                    const currentId = task.id ?? taskId;
                    const endpointId = draft.relation === 'blocks' ? selectedId : currentId;
                    const dependsOnId = draft.relation === 'blocks' ? currentId : selectedId;
                    const succeeded = await changeDependency(
                        projectApiPath(RoutePath.API_PROJECT_TASK_ADD_DEPENDENCY, {taskId: endpointId}),
                        dependsOnId,
                        'Dependency added.',
                        'That dependency already exists.',
                        {refreshCurrent: true, draft},
                    );
                    if (dependencyDraft === draft && draft.row?.isConnected) {
                        draft.completed = true;
                        draft.succeeded = succeeded;
                        if (!succeeded) {
                            draft.focusAddAfterRefresh = false;
                        }
                        setDraftPending(draft, false);
                        if (!succeeded && draft.focusControl?.isConnected) {
                            draft.focusControl.focus({preventScroll: true});
                            if (draft.focusSelection !== null && supportsTextSelection(draft.focusControl)) {
                                draft.focusControl.setSelectionRange(
                                    draft.focusSelection.start,
                                    draft.focusSelection.end,
                                    draft.focusSelection.direction,
                                );
                            }
                        }
                    }
                    flushDeferredActionRender();
                    // Do not let the combobox clear a consumed submission while
                    // another pending draft still owns the deferred render.
                    return succeeded && !renderDeferred;
                },
                onSubmitError: (error) => handleError(error, 'The dependency could not be added.'),
            }));
            draft.autoSuggest = autoSuggest;
            dependencyInput.addEventListener('input', () => {
                if (draft.pending || (renderDeferred && draft.completed && draft.succeeded)) {
                    return;
                }
                // Editing a retained suggestion clears both the combobox's
                // internal ID and the draft's visible Project-ID metadata.
                draft.selected = null;
                draft.value = dependencyInput.value;
                draft.completed = false;
                draft.succeeded = false;
                updateDraftProject(draft);
            });
            dependencyForm.addEventListener('submit', (event) => {
                event.preventDefault();
                if (!draft.pending && !(draft.completed && draft.succeeded)) {
                    void autoSuggest.submit();
                }
            });
            if (draft.selected !== null && draft.selected !== undefined) {
                autoSuggest.restoreSelection?.(draft.selected, draft.value);
            }
            tbody.append(row);
            dependencyDraft = draft;
            updateDraftProject(draft);
            updateAddState();
            updateEmptyState();
            return row;
        }

        addButton.addEventListener('click', () => {
            if (closed) {
                return;
            }
            if (dependencyDraft !== null) {
                dependencyDraft.input?.focus({preventScroll: true});
                return;
            }
            createDraftRow({relation: 'dependsOn', value: '', selected: null, pending: false});
            dependencyDraft.input.focus({preventScroll: true});
        });

        for (const dependency of task.dependencies) {
            tbody.append(createDependency(task, dependency, 'dependsOn'));
        }
        for (const dependent of task.dependents) {
            tbody.append(createDependency(task, dependent, 'blocks'));
        }
        updateEmptyState();
        if (restoredDraft !== null && typeof restoredDraft === 'object') {
            createDraftRow({
                relation: restoredDraft.relation === 'blocks' ? 'blocks' : 'dependsOn',
                value: restoredDraft.value ?? '',
                selected: restoredDraft.selected ?? null,
                pending: false,
            });
        }
        return section;
    }

    function createDependency(task, dependency, direction = 'dependsOn') {
        const blocked = direction === 'blocks';
        const reference = dependency.projectIdValue === ''
            ? `Task #${dependency.taskId}`
            : dependency.projectIdValue;
        const relationLabel = blocked
            ? 'Blocks — row task is blocked by the current task'
            : 'Depends On — current task depends on this task';
        const remove = el('button', {
            className: `button button--link project-task-dependency-remove project-task-remove-icon${blocked ? ' project-task-dependent-remove' : ''}`,
            attributes: {
                type: 'button',
                'data-task-id': dependency.taskId ?? '',
                'data-relation': direction,
                'aria-label': `${blocked ? 'Remove blocked task' : 'Remove dependency'} ${reference}`,
            },
            children: '−',
        });
        remove.addEventListener('click', () => {
            void removeDependency(task, dependency, remove, direction);
        });
        const projectIdLink = dependency.projectIdValue === ''
            ? null
            : relatedTaskLink(dependency, `🏷️ ${dependency.projectIdValue}`, 'project-task-dependency-link');
        const titleContent = el('span', {
            className: 'project-task-dependency-title-text',
            children: dependencyTitle(dependency),
        });
        return el('tr', {
            className: `project-task-dependency${blocked ? ' project-task-dependent' : ''}`,
            attributes: {
                'data-task-id': dependency.taskId ?? '',
                'data-relation': direction,
            },
            children: [
                el('td', {
                    className: 'project-task-dependency-relation',
                    children: [
                        el('span', {
                            className: 'project-task-dependency-relation-icon',
                            attributes: {'aria-hidden': 'true'},
                            children: blocked ? '⛔' : '⏳',
                        }),
                        el('span', {
                            className: 'project-task-sr-only project-task-dependency-relation-text',
                            children: relationLabel,
                        }),
                    ],
                }),
                el('td', {
                    className: 'project-task-dependency-project',
                    children: projectIdLink ?? (dependency.projectIdValue === '' ? '—' : `🏷️ ${reference}`),
                }),
                el('td', {
                    className: 'project-task-dependency-title',
                    children: titleContent,
                }),
                el('td', {
                    className: 'project-task-dependency-state-cell',
                    children: createDependencyStateBadge(dependency, direction),
                }),
                el('td', {
                    className: 'project-task-dependency-actions project-task-remove-column',
                    children: remove,
                }),
            ],
        });
    }

    function relatedTaskLink(taskReference, label, linkClassName) {
        const href = projectTaskHref(taskReference.projectId, taskReference.taskId);
        if (href === null) {
            return null;
        }
        const link = el('a', {
            className: linkClassName,
            attributes: {href},
            children: label,
        });
        if (typeof onOpenTask === 'function') {
            link.addEventListener('click', (event) => {
                if (event.defaultPrevented || event.button !== 0
                    || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                event.preventDefault();
                onOpenTask(taskReference);
            });
        }
        return link;
    }

    async function removeDependency(task, dependency, button, direction = 'dependsOn') {
        if (closed || button.disabled) {
            return;
        }
        button.disabled = true;
        const blocked = direction === 'blocks';
        const reference = dependency.projectIdValue === ''
            ? `Task #${dependency.taskId}`
            : dependency.projectIdValue;
        const dependencyName = dependency.title === ''
            ? reference
            : `${dependencyTitle(dependency)} (${reference})`;
        const taskName = task.title || `Task #${task.id ?? taskId}`;
        try {
            const dialog = createConfirmDialog({
                message: blocked
                    ? `Remove blocked task "${dependencyName}" from task "${taskName}"? `
                        + 'This deletes the dependency and removes its block on the blocked task\'s state transitions.'
                    : `Remove dependency "${dependencyName}" from task "${taskName}"? `
                        + 'This deletes the dependency and removes its block on this task\'s state transitions.',
                confirmLabel: blocked ? 'Remove blocked task' : 'Remove dependency',
                cancelLabel: blocked ? 'Keep blocked task' : 'Keep dependency',
            });
            if (!(await dialog.result) || closed) {
                return;
            }
            clearMessage(message);
            const currentId = task.id ?? taskId;
            const endpointId = blocked ? dependency.taskId : currentId;
            const dependsOnId = blocked ? currentId : dependency.taskId;
            await changeDependency(
                projectApiPath(RoutePath.API_PROJECT_TASK_REMOVE_DEPENDENCY, {taskId: endpointId}),
                dependsOnId,
                'Dependency removed.',
                'The dependency could not be removed.',
                {refreshCurrent: true},
            );
        } catch (error) {
            if (!closed) {
                handleError(error, 'The dependency could not be removed.');
            }
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function changeDependency(
        url,
        dependencyTaskId,
        successMessage,
        conflictMessage,
        {refreshCurrent = false, draft = null} = {},
    ) {
        if (closed) {
            return false;
        }
        const operation = beginMutation();
        try {
            if (!(await flushForMutation()) || closed || isSupersededMutation(operation)) {
                return false;
            }
            const data = await postMutation(operation, url, {dependsOnTaskId: dependencyTaskId});
            if (closed) {
                return false;
            }
            if (!isSupersededMutation(operation)) {
                showMessage(message, successMessage, 'success');
                notifyChanged();
            }
            if (refreshCurrent) {
                if (draft !== null && dependencyDraft === draft) {
                    draft.focusAddAfterRefresh = draft.focusControl !== null;
                }
                const response = asObject(data);
                const responseTask = asObject(firstValue(response.task, response));
                const responseId = firstValue(responseTask.id, responseTask.taskId, response.taskId);
                const currentId = currentTask?.id ?? taskId;
                if (isTaskDetailResponse(data)
                    && responseId !== undefined && responseId !== null
                    && String(responseId) === String(currentId)) {
                    // Depends On (and its removal) returns the current detail,
                    // so the established no-extra-GET refresh remains valid.
                    return await applyActionTaskResponse(data, {
                        discardDependencyDraft: draft,
                        operation,
                    }) !== false;
                }
                // A Blocks mutation returns the selected task, not the task in
                // this panel. Re-read the current task instead of applying that
                // response to the wrong detail view.
                if (needsReconciliation(operation)) {
                    return await reconcileTask(draft) !== false;
                }
                const preserved = captureEditState();
                if (draft !== null && dependencyDraft === draft) {
                    preserved.dependencyDraft = null;
                    preserved.discardDependencyDraft = true;
                }
                return await loadTask(preserved, {operation, discardDraft: draft}) !== false;
            }
            return await applyActionTaskResponse(data, {operation}) !== false;
        } catch (error) {
            if (!closed && !isSupersededMutation(operation)) {
                handleError(error, conflictMessage);
            }
            return false;
        } finally {
            settleMutation(operation);
        }
    }

    function createCommentsSection() {
        const status = el('p', {
            className: 'project-task-empty project-task-comments-status',
            children: 'Loading comments…',
        });
        const list = el('ul', {
            className: 'project-task-comments',
            attributes: {hidden: 'hidden'},
        });
        const bodyInput = el('textarea', {
            className: 'field-input project-task-comment-input',
            attributes: {
                name: 'body',
                rows: '3',
                placeholder: 'Write a comment…',
                maxlength: String(MAX_COMMENT_BODY_LENGTH),
            },
        });
        bodyInput.id = 'project-task-comment-body';

        const decisionToggle = el('input', {
            className: 'project-task-decision-toggle',
            attributes: {type: 'checkbox', id: 'project-task-comment-decision'},
        });
        const simpleType = el('input', {
            attributes: {
                type: 'radio',
                name: 'commentDecisionType',
                id: 'project-task-comment-decision-simple',
                value: 'simple',
            },
        });
        const optionsType = el('input', {
            attributes: {
                type: 'radio',
                name: 'commentDecisionType',
                id: 'project-task-comment-decision-options',
                value: 'options',
            },
        });
        simpleType.checked = true;
        const optionsContainer = el('div', {className: 'project-task-decision-option-list'});
        const addOptionButton = el('button', {
            className: 'button project-task-decision-option-add',
            attributes: {type: 'button'},
            children: 'Add option',
        });
        const optionsArea = el('div', {
            className: 'project-task-decision-options',
            attributes: {hidden: 'hidden'},
            children: [optionsContainer, addOptionButton],
        });
        const decisionFields = el('div', {
            className: 'project-task-decision-fields',
            attributes: {hidden: 'hidden'},
            children: [
                el('div', {
                    className: 'project-task-decision-types',
                    children: [
                        el('label', {
                            className: 'project-task-decision-type',
                            attributes: {for: simpleType.id},
                            children: [simpleType, ' Simple (Approve/Reject)'],
                        }),
                        el('label', {
                            className: 'project-task-decision-type',
                            attributes: {for: optionsType.id},
                            children: [optionsType, ' Options'],
                        }),
                    ],
                }),
                optionsArea,
            ],
        });

        function addOptionRow(values = {}) {
            const labelInput = el('input', {
                className: 'field-input project-task-decision-option-label',
                attributes: {
                    type: 'text',
                    placeholder: 'Option label',
                    maxlength: String(DECISION_LABEL_MAX),
                    'aria-label': 'Decision option label',
                },
            });
            const textInput = el('input', {
                className: 'field-input project-task-decision-option-text',
                attributes: {
                    type: 'text',
                    placeholder: 'Option text',
                    maxlength: String(DECISION_TEXT_MAX),
                    'aria-label': 'Decision option text',
                },
            });
            labelInput.value = values.label ?? '';
            textInput.value = values.text ?? '';
            const remove = el('button', {
                className: 'button button--link project-task-decision-option-remove',
                attributes: {type: 'button'},
                children: 'Remove',
            });
            const row = el('div', {
                className: 'project-task-decision-option-row',
                children: [labelInput, textInput, remove],
            });
            remove.addEventListener('click', () => {
                row.remove();
                refreshOptionControls();
            });
            optionsContainer.append(row);
            refreshOptionControls();
            return row;
        }

        function refreshOptionControls() {
            const rows = optionsContainer.querySelectorAll('.project-task-decision-option-row');
            rows.forEach((row) => {
                const remove = row.querySelector('.project-task-decision-option-remove');
                if (remove !== null) {
                    remove.disabled = rows.length <= 1;
                }
            });
            addOptionButton.disabled = rows.length >= DECISION_OPTION_MAX;
        }

        function syncDecisionControls() {
            decisionFields.hidden = !decisionToggle.checked;
            optionsArea.hidden = !optionsType.checked;
        }

        function resetDecisionComposer() {
            decisionToggle.checked = false;
            simpleType.checked = true;
            optionsContainer.replaceChildren();
            addOptionRow();
            syncDecisionControls();
        }

        function readDecisionPayload() {
            if (!decisionToggle.checked) {
                return {decision: null, error: null};
            }
            if (!optionsType.checked) {
                return {decision: {type: 'simple'}, error: null};
            }
            const rows = [...optionsContainer.querySelectorAll('.project-task-decision-option-row')];
            if (rows.length < 1) {
                return {decision: null, error: 'Add at least one decision option.'};
            }
            if (rows.length > DECISION_OPTION_MAX) {
                return {
                    decision: null,
                    error: `A decision accepts at most ${DECISION_OPTION_MAX} options.`,
                };
            }
            const options = [];
            const labels = new Set();
            for (const row of rows) {
                const label = row.querySelector('.project-task-decision-option-label').value.trim();
                const text = row.querySelector('.project-task-decision-option-text').value.trim();
                if (label.length === 0 || [...label].length > DECISION_LABEL_MAX) {
                    return {
                        decision: null,
                        error: `Every option needs a label of at most ${DECISION_LABEL_MAX} characters.`,
                    };
                }
                if (text.length === 0 || [...text].length > DECISION_TEXT_MAX) {
                    return {
                        decision: null,
                        error: `Every option needs text of at most ${DECISION_TEXT_MAX} characters.`,
                    };
                }
                const normalizedLabel = label.toLowerCase();
                if (labels.has(normalizedLabel)) {
                    return {decision: null, error: 'Decision option labels must be unique.'};
                }
                labels.add(normalizedLabel);
                options.push({label, text});
            }
            return {decision: {type: 'options', options}, error: null};
        }

        decisionToggle.addEventListener('change', syncDecisionControls);
        simpleType.addEventListener('change', syncDecisionControls);
        optionsType.addEventListener('change', syncDecisionControls);
        addOptionButton.addEventListener('click', () => {
            if (optionsContainer.querySelectorAll('.project-task-decision-option-row').length < DECISION_OPTION_MAX) {
                addOptionRow();
            }
        });
        addOptionRow();

        const submit = el('button', {
            className: 'button project-task-comment-submit',
            attributes: {type: 'submit'},
            children: 'Add comment',
        });
        const form = el('form', {
            className: 'project-task-inline-form project-task-comment-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                el('label', {
                    className: 'field-label',
                    attributes: {for: bodyInput.id},
                    children: 'Add a comment',
                }),
                bodyInput,
                el('label', {
                    className: 'field-label project-task-decision-toggle-label',
                    attributes: {for: decisionToggle.id},
                    children: [decisionToggle, ' Decision'],
                }),
                decisionFields,
                submit,
            ],
        });
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            void addComment(bodyInput.value, submit);
        });
        commentsElements = {
            status,
            list,
            form,
            bodyInput,
            submit,
            decisionToggle,
            resetDecisionComposer,
            readDecisionPayload,
        };

        return el('section', {
            className: 'project-task-section project-task-comment-section',
            attributes: {'data-task-section': 'comments'},
            children: [
                el('h3', {className: 'project-task-section-title', children: 'Comments'}),
                status,
                list,
                form,
            ],
        });
    }

    async function loadComments() {
        const elements = commentsElements;
        if (closed || elements === null) {
            return;
        }
        const currentRequest = ++commentsRequestId;
        elements.status.hidden = false;
        elements.status.textContent = 'Loading comments…';
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT_TASK_COMMENTS, {taskId}));
            if (closed || currentRequest !== commentsRequestId || commentsElements !== elements) {
                return;
            }
            comments = normalizeComments(data);
            renderComments(elements);
        } catch (error) {
            if (closed || currentRequest !== commentsRequestId || commentsElements !== elements) {
                return;
            }
            elements.list.hidden = true;
            elements.status.hidden = false;
            elements.status.textContent = 'Could not load comments.';
        }
    }

    function renderComments(elements) {
        if (comments.length === 0) {
            elements.list.replaceChildren();
            elements.list.hidden = true;
            elements.status.hidden = false;
            elements.status.textContent = 'No comments yet.';
            return;
        }
        elements.status.hidden = true;
        elements.list.hidden = false;
        elements.list.replaceChildren(...comments.map((comment) => createCommentItem(comment)));
    }

    function createCommentItem(comment) {
        const item = el('li', {
            className: 'project-task-comment',
            attributes: {'data-comment-id': comment.id ?? ''},
        });
        const actions = [];
        if (comment.canEdit) {
            const edit = el('button', {
                className: 'button button--link project-task-comment-edit',
                attributes: {type: 'button'},
                children: 'Edit',
            });
            edit.addEventListener('click', () => startEditingComment(item, comment));
            actions.push(edit);
        }
        if (comment.canDelete) {
            const remove = el('button', {
                className: 'button button--link project-task-comment-delete',
                attributes: {type: 'button'},
                children: 'Delete',
            });
            remove.addEventListener('click', () => void deleteComment(comment, remove));
            actions.push(remove);
        }

        item.replaceChildren(
            el('div', {
                className: 'project-task-comment-header',
                children: [
                    el('span', {
                        className: 'project-task-comment-heading',
                        children: [
                            el('span', {
                                className: 'project-task-comment-author',
                                children: comment.authorDisplayName,
                            }),
                            ...(comment.decision === null ? [] : [el('span', {
                                className: 'project-task-decision-badge',
                                children: 'Decision',
                            })]),
                        ],
                    }),
                    el('span', {
                        className: 'project-task-comment-date',
                        children: comment.edited && comment.updated !== ''
                            ? `${displayDate(comment.created)} · edited ${displayDate(comment.updated)}`
                            : displayDate(comment.created),
                    }),
                ],
            }),
            el('p', {className: 'project-task-comment-body', children: comment.body}),
            ...(comment.decision === null ? [] : [createDecisionSection(comment, comment.decision)]),
            ...(actions.length === 0 ? [] : [el('div', {
                className: 'project-task-comment-actions',
                children: actions,
            })]),
        );
        return item;
    }

    function createDecisionSection(comment, decision) {
        const decided = decision.status === 'decided';
        const table = el('table', {
            className: 'project-task-fields-table project-task-decision-table',
            attributes: {'aria-label': 'Decision options'},
        });
        const tbody = el('tbody');
        const chosenOption = decision.options.find(
            (option) => decided && String(option.id) === String(decision.chosenOptionId),
        );

        for (const option of decision.options) {
            const isChosen = chosenOption !== undefined && String(option.id) === String(chosenOption.id);
            const isLoser = decided && !isChosen;
            const action = el('td', {className: 'project-task-decision-action'});
            if (!decided && decision.canDecide) {
                const choose = el('button', {
                    className: 'button project-task-decision-choose',
                    attributes: {type: 'button', 'data-option-id': option.id ?? ''},
                    children: 'Choose',
                });
                choose.addEventListener('click', () => void resolveDecision(comment, {optionId: option.id}, choose, table));
                action.append(choose);
            }
            tbody.append(el('tr', {
                className: [
                    'project-task-decision-choice',
                    isChosen ? 'project-task-decision-choice--chosen' : '',
                    isLoser ? 'project-task-decision-choice--loser' : '',
                ].filter(Boolean).join(' '),
                attributes: {'data-option-id': option.id ?? ''},
                children: [
                    el('th', {
                        className: 'project-task-decision-option-label',
                        attributes: {scope: 'row'},
                        children: [
                            ...(isChosen ? [el('span', {
                                className: 'project-task-decision-check',
                                attributes: {'aria-label': 'Chosen option'},
                                children: '✓',
                            })] : []),
                            option.label,
                        ],
                    }),
                    el('td', {
                        className: 'project-task-decision-option-text',
                        children: option.text ?? '',
                    }),
                    action,
                ],
            }));
        }

        if (!decided && decision.canDecide) {
            tbody.append(createCustomDecisionRow(comment, table));
        }
        table.append(tbody);

        const summary = decided
            ? el('p', {
                className: 'project-task-decision-summary',
                children: `Decided: ${chosenOption?.label ?? 'Unknown'} by `
                    + `${decision.decidedByDisplayName || 'Unknown'} on ${displayDate(decision.decidedAt)}`,
            })
            : null;

        return el('div', {
            className: 'project-task-decision',
            children: [table, ...(summary === null ? [] : [summary])],
        });
    }

    function createCustomDecisionRow(comment, table) {
        const input = el('input', {
            className: 'field-input project-task-decision-custom-input',
            attributes: {
                type: 'text',
                maxlength: String(DECISION_CUSTOM_TEXT_MAX),
                placeholder: 'Explanation (1-128 characters)',
                'aria-label': 'Custom decision explanation',
            },
        });
        const reveal = el('button', {
            className: 'button project-task-decision-custom-choose',
            attributes: {type: 'button'},
            children: 'Choose custom',
        });
        const confirm = el('button', {
            className: 'button button--primary project-task-decision-custom-confirm',
            attributes: {type: 'button', hidden: 'hidden'},
            children: 'Choose',
        });
        const cancel = el('button', {
            className: 'button project-task-decision-custom-cancel',
            attributes: {type: 'button', hidden: 'hidden'},
            children: 'Cancel',
        });
        input.hidden = true;

        reveal.addEventListener('click', () => {
            reveal.hidden = true;
            input.hidden = false;
            confirm.hidden = false;
            cancel.hidden = false;
            input.focus();
        });
        cancel.addEventListener('click', () => {
            reveal.hidden = false;
            input.hidden = true;
            input.value = '';
            confirm.hidden = true;
            cancel.hidden = true;
        });
        confirm.addEventListener('click', () => {
            const customText = input.value.trim();
            if (customText === '' || [...customText].length > DECISION_CUSTOM_TEXT_MAX) {
                showMessage(
                    message,
                    `Enter a custom explanation of at most ${DECISION_CUSTOM_TEXT_MAX} characters.`,
                );
                return;
            }
            void resolveDecision(comment, {customText}, confirm, table);
        });

        return el('tr', {
            className: 'project-task-decision-custom',
            children: [
                el('th', {
                    className: 'project-task-decision-option-label',
                    attributes: {scope: 'row'},
                    children: 'Custom decision',
                }),
                el('td', {className: 'project-task-decision-option-text', children: input}),
                el('td', {
                    className: 'project-task-decision-action',
                    children: [reveal, confirm, cancel],
                }),
            ],
        });
    }

    async function resolveDecision(comment, body, button, table) {
        if (button.disabled) {
            return;
        }
        setDecisionControlsDisabled(table, true);
        clearMessage(message);
        try {
            await postJson(projectApiPath(RoutePath.API_PROJECT_TASK_COMMENT_DECISION, {
                taskId,
                commentId: comment.id,
            }), body);
            showMessage(message, 'Decision saved.', 'success');
            await loadComments();
        } catch (error) {
            handleError(error, 'This decision has already been resolved.');
        } finally {
            if (table.isConnected) {
                setDecisionControlsDisabled(table, false);
            }
        }
    }

    function setDecisionControlsDisabled(table, disabled) {
        for (const control of table.querySelectorAll('button, input')) {
            control.disabled = disabled;
        }
    }

    function startEditingComment(item, comment) {
        const input = el('textarea', {
            className: 'field-input project-task-comment-edit-body',
            attributes: {
                name: 'body',
                rows: '3',
                maxlength: String(MAX_COMMENT_BODY_LENGTH),
                'aria-label': 'Edit comment',
            },
        });
        input.value = comment.body;
        const save = el('button', {
            className: 'button button--primary project-task-comment-save',
            attributes: {type: 'submit'},
            children: 'Save',
        });
        const cancel = el('button', {
            className: 'button project-task-comment-cancel',
            attributes: {type: 'button'},
            children: 'Cancel',
        });
        const form = el('form', {
            className: 'project-task-comment-edit-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                input,
                el('div', {
                    className: 'project-task-comment-actions',
                    children: [save, cancel],
                }),
            ],
        });
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            void saveComment(comment, input.value, save);
        });
        cancel.addEventListener('click', () => void loadComments());
        item.replaceChildren(form);
        input.focus();
    }

    async function addComment(value, button) {
        if (button.disabled) {
            return;
        }
        const body = value.trim();
        const {decision, error} = commentsElements?.readDecisionPayload?.()
            ?? {decision: null, error: null};
        if (error !== null) {
            showMessage(message, error);
            return;
        }
        if (body === '') {
            showMessage(message, 'Enter a comment.');
            return;
        }
        clearMessage(message);
        button.disabled = true;
        try {
            const payload = decision === null ? {body} : {body, decision};
            await postJson(projectApiPath(RoutePath.API_PROJECT_TASK_COMMENTS, {taskId}), payload);
            if (commentsElements?.bodyInput?.isConnected) {
                commentsElements.bodyInput.value = '';
            }
            commentsElements?.resetDecisionComposer?.();
            showMessage(message, decision === null ? 'Comment added.' : 'Decision comment added.', 'success');
            await loadComments();
        } catch (error) {
            handleError(error);
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function saveComment(comment, value, button) {
        if (button.disabled) {
            return;
        }
        const body = value.trim();
        if (body === '') {
            showMessage(message, 'Enter a comment.');
            return;
        }
        clearMessage(message);
        button.disabled = true;
        try {
            await request(projectApiPath(RoutePath.API_PROJECT_TASK_COMMENT_UPDATE, {
                taskId,
                commentId: comment.id,
            }), {method: 'PATCH', body: {body}});
            showMessage(message, 'Comment updated.', 'success');
            await loadComments();
        } catch (error) {
            handleError(error);
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function deleteComment(comment, button) {
        if (button.disabled) {
            return;
        }
        button.disabled = true;
        try {
            const dialog = createConfirmDialog({
                message: 'Delete this comment? This cannot be undone.',
                confirmLabel: 'Delete comment',
                cancelLabel: 'Keep comment',
            });
            if (!(await dialog.result)) {
                return;
            }
            clearMessage(message);
            await request(projectApiPath(RoutePath.API_PROJECT_TASK_COMMENT_DELETE, {
                taskId,
                commentId: comment.id,
            }), {method: 'DELETE'});
            showMessage(message, 'Comment deleted.', 'success');
            await loadComments();
        } catch (error) {
            handleError(error);
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    function isActionsActivationKey(key) {
        return key === 'Enter' || key === ' ' || key === 'Space' || key === 'Spacebar';
    }

    function actionsMenuItems() {
        return [...actionsMenu.querySelectorAll('[role="menuitem"]')]
            .filter((item) => !item.disabled);
    }

    function focusActionsMenuItem(index) {
        const items = actionsMenuItems();
        if (items.length === 0) {
            return;
        }
        items[(index + items.length) % items.length].focus({preventScroll: true});
    }

    function openActionsMenu({focusItem = false} = {}) {
        if (closed || deleteActivationPending || deleteRequestStarted) {
            return;
        }
        if (!actionsMenuOpen) {
            actionsMenuOpen = true;
            actionsMenu.hidden = false;
            actionsTrigger.setAttribute('aria-expanded', 'true');
            const ownerDocument = element.ownerDocument;
            ownerDocument.addEventListener('pointerdown', handleOutsideActionsActivation, true);
            ownerDocument.addEventListener('click', handleOutsideActionsActivation);
            ownerDocument.addEventListener('keydown', handleOpenActionsKeydown);
        }
        if (focusItem) {
            focusActionsMenuItem(0);
        }
    }

    function closeActionsMenu({restoreFocus = false} = {}) {
        const wasOpen = actionsMenuOpen;
        actionsMenuOpen = false;
        actionsMenu.hidden = true;
        actionsTrigger.setAttribute('aria-expanded', 'false');
        const ownerDocument = element.ownerDocument;
        ownerDocument.removeEventListener('pointerdown', handleOutsideActionsActivation, true);
        ownerDocument.removeEventListener('click', handleOutsideActionsActivation);
        ownerDocument.removeEventListener('keydown', handleOpenActionsKeydown);
        if (restoreFocus && wasOpen && !closed && actionsTrigger.isConnected) {
            actionsTrigger.focus({preventScroll: true});
        }
    }

    function handleActionsTriggerKeydown(event) {
        if (event.defaultPrevented || event.isComposing || actionsMenuOpen) {
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            openActionsMenu({focusItem: true});
            return;
        }
        if (isActionsActivationKey(event.key)) {
            // Prevent the native click as well: the keyboard path toggles once,
            // while pointer activation continues to use the native click below.
            event.preventDefault();
            if (!event.repeat) {
                openActionsMenu();
            }
        }
    }

    function handleOpenActionsKeydown(event) {
        if (!actionsMenuOpen || event.defaultPrevented || event.isComposing) {
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            closeActionsMenu({restoreFocus: true});
            return;
        }
        if (event.key === 'Tab') {
            // Do not cancel Tab: the browser continues through the panel's
            // ordinary sequential focus order after the popup is hidden.
            closeActionsMenu();
            return;
        }
        const target = event.target;
        if (!(target instanceof Node)
            || (target !== actionsTrigger && !actionsMenu.contains(target))) {
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const items = actionsMenuItems();
            if (items.length === 0) {
                return;
            }
            const currentIndex = items.indexOf(element.ownerDocument.activeElement);
            const direction = event.key === 'ArrowDown' ? 1 : -1;
            const nextIndex = currentIndex < 0
                ? (direction > 0 ? 0 : items.length - 1)
                : (currentIndex + direction + items.length) % items.length;
            items[nextIndex].focus({preventScroll: true});
            return;
        }
        if (event.key === 'Home' || event.key === 'End') {
            event.preventDefault();
            focusActionsMenuItem(event.key === 'Home' ? 0 : -1);
            return;
        }
        if (!isActionsActivationKey(event.key)) {
            return;
        }
        const item = target === actionsTrigger || !(target instanceof Element)
            ? null
            : target.closest('[role="menuitem"]');
        if (target !== actionsTrigger && item === null) {
            return;
        }
        event.preventDefault();
        if (event.repeat) {
            return;
        }
        if (target === actionsTrigger) {
            closeActionsMenu();
            return;
        }
        if (item !== null && actionsMenu.contains(item) && !item.disabled) {
            // Activate the native button once; preventDefault suppresses its
            // additional native keyboard click.
            item.click();
        }
    }

    function handleOutsideActionsActivation(event) {
        if (!actionsMenuOpen) {
            return;
        }
        const target = event.target;
        if (target instanceof Node && panelActions.contains(target)) {
            return;
        }
        // Outside dismissal is deliberately focus-neutral. In particular, do
        // not focus the trigger before the outside target receives its event.
        closeActionsMenu();
    }

    async function deleteTask(task, button) {
        if (closed || task === null || task === undefined || button.disabled
            || deleteActivationPending || deleteRequestStarted || deleteInProgress) {
            return;
        }
        deleteActivationPending = true;
        button.disabled = true;
        try {
            closeActionsMenu();
            // The modal remembers this connected trigger, so every dismissal
            // path can restore focus without focusing removed content.
            if (actionsTrigger.isConnected) {
                actionsTrigger.focus({preventScroll: true});
            }
            const dialog = createConfirmDialog({
                message: `Delete the task "${task.title || `#${task.id}`}"? This cannot be undone.`,
                confirmLabel: 'Delete task',
                cancelLabel: 'Keep task',
            });
            const confirmed = await dialog.result;
            if (!confirmed || closed) {
                if (!closed && actionsTrigger.isConnected) {
                    actionsTrigger.focus({preventScroll: true});
                }
                return;
            }
            if (deleteRequestStarted || deleteInProgress) {
                return;
            }
            deleteRequestStarted = true;
            onDeleteStart();
            clearMessage(message);
            deleteInProgress = true;
            invalidateContentWork({preserveInFlight: true});
            saveFailure = true;
            await request(projectApiPath(RoutePath.API_PROJECT_TASK_DELETE, {taskId}), {method: 'DELETE'});
            notifyChanged();
            deleteSucceeded = true;
            finalizeClose(true);
        } catch (error) {
            if (!closed) {
                saveFailure = true;
                handleError(error);
            }
        } finally {
            notifyDeleteFinished();
            deleteActivationPending = false;
            deleteRequestStarted = false;
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }
}
