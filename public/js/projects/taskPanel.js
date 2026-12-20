/**
 * Task detail side panel: core task fields, per-project state transitions,
 * dynamic project fields, dependencies, project memberships, and deletion.
 * Importing this module has no side effects.
 */
import {get, postJson, request} from '../api.js';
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
const DECISION_OPTION_MAX = VALIDATION_CONTRACT.limits.decisionOptionMax;
const DECISION_LABEL_MAX = VALIDATION_CONTRACT.limits.decisionLabelMax;
const DECISION_TEXT_MAX = VALIDATION_CONTRACT.limits.decisionTextMax;
const DECISION_CUSTOM_TEXT_MAX = VALIDATION_CONTRACT.limits.decisionCustomTextMax;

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
 *   onOpenTask?: ((task: {taskId: *, projectId: *}) => void)|null,
 *   onClose?: () => void,
 *   onChanged?: () => void,
 * }} [options]
 * @returns {{element: HTMLElement, close: () => void, reload: () => Promise<void>, syncState: Function}}
 */
export function createTaskPanel({
    taskId = null,
    projectId = null,
    onOpenTask = null,
    onClose = () => {},
    onChanged = () => {},
} = {}) {
    const closeButton = el('button', {
        className: 'button project-task-close',
        attributes: {type: 'button', 'aria-label': 'Close task'},
        children: 'Close',
    });
    const title = el('h2', {className: 'project-task-panel-title', children: 'Task'});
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
    const body = el('div', {className: 'project-task-panel-body'});
    const element = el('aside', {
        className: 'project-task-panel',
        attributes: {tabindex: '-1', 'aria-label': 'Task details'},
        children: [
            el('div', {
                className: 'project-task-panel-header',
                children: [title, closeButton],
            }),
            message,
            conflictBanner,
            body,
        ],
    });
    let currentTask = null;
    let currentEditForm = null;
    let comments = [];
    let commentsElements = null;
    let commentsRequestId = 0;
    let closed = false;
    let conflictBusy = false;
    let requestId = 0;

    closeButton.addEventListener('click', () => close());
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
    void loadTask();

    return {element, close, reload: loadTask, syncState};

    function close() {
        if (closed) {
            return;
        }
        closed = true;
        element.remove();
        onClose();
    }

    function handleError(error, conflictMessage = 'This change conflicts with the task\u2019s current state.') {
        showMessage(message, messageForStatus(error?.status ?? 0, conflictMessage));
        return true;
    }

    function showStatus(text) {
        body.replaceChildren(el('p', {className: 'project-task-status', children: text}));
    }

    function setConflictBusy(busy) {
        for (const button of [loadLatestButton, overwriteButton, discardButton, keepEditingButton]) {
            button.disabled = busy;
        }
    }

    function showConflict() {
        conflictMessage.textContent = 'This task changed while you were editing. Your draft is still here. '
            + 'Load the latest version or overwrite it with your draft.';
        conflictBanner.hidden = false;
        conflictActions.hidden = false;
        conflictConfirm.hidden = true;
    }

    function hideConflict() {
        conflictBanner.hidden = true;
        conflictActions.hidden = false;
        conflictConfirm.hidden = true;
        conflictBusy = false;
        setConflictBusy(false);
    }

    function syncState(taskIdToSync, projectIdToSync, stateId, responseData = null) {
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
            const stateNameElement = row.querySelector('.project-task-state-name');
            if (stateNameElement !== null) {
                stateNameElement.textContent = membership.stateName;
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
        };
    }

    async function applyActionTaskResponse(data) {
        const preserved = captureEditState();
        if (isTaskDetailResponse(data)) {
            applyTask(data, preserved);
            return;
        }
        await loadTask(preserved);
    }

    async function loadTask(preserved = null) {
        if (closed) {
            return;
        }
        const currentRequest = ++requestId;
        const keepState = preserved !== null && typeof preserved === 'object';
        if (!keepState) {
            hideConflict();
            showStatus('Loading task…');
        }
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT_TASK, {taskId}));
            if (closed || currentRequest !== requestId) {
                return;
            }
            applyTask(data, keepState ? preserved : null);
        } catch (error) {
            if (closed || currentRequest !== requestId) {
                return;
            }
            if (handleError(error) && !keepState) {
                showStatus('Could not load this task.');
            }
        }
    }

    function applyTask(data, preserved = null) {
        currentTask = normalizeTaskDetail(data, projectId);
        const membership = membershipForProject(currentTask, projectId);
        title.textContent = membership?.projectIdValue
            ? `Task ${membership.projectIdValue}`
            : 'Task';
        renderTask(preserved);
    }

    function renderTask(preserved = null) {
        const task = currentTask;
        if (task === null) {
            return;
        }
        const keepState = preserved !== null && typeof preserved === 'object';
        const draft = keepState ? preserved.draft : null;
        const editForm = createEditForm(task, draft);
        currentEditForm = editForm;
        if (!keepState || !preserved.conflictVisible) {
            hideConflict();
        }
        body.replaceChildren(
            editForm.element,
            createMembershipsSection(task),
            createDependenciesSection(task),
            createDependentsSection(task),
            createCommentsSection(),
            el('section', {
                className: 'project-task-danger-zone',
                children: createDeleteButton(task),
            }),
        );
        resizeDescription(editForm.descriptionControl);
        void loadComments();
    }

    function createEditForm(task, draft = null) {
        const draftValues = draft !== null && typeof draft === 'object' ? draft : null;
        const titleField = createField({
            label: 'Title',
            name: 'title',
            value: draftValues === null ? task.title : (draftValues.title ?? task.title),
        });
        const descriptionControl = el('textarea', {
            className: 'field-input project-task-description',
            attributes: {name: 'description', rows: '1'},
        });
        descriptionControl.value = draftValues === null
            ? task.description
            : (draftValues.description ?? task.description);
        descriptionControl.addEventListener('input', () => resizeDescription(descriptionControl));
        const descriptionField = createControlField({
            label: 'Description',
            name: 'description',
            control: descriptionControl,
        });
        const priorityControl = el('input', {
            className: 'field-input project-task-field-control',
            attributes: {name: 'priority', id: 'field-priority', type: 'number', min: '1', max: '10', step: '1'},
        });
        priorityControl.value = draftValues === null
            ? String(task.priority)
            : String(draftValues.priority ?? task.priority);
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
        const fieldsTable = createFieldsTable(
            task,
            priorityControl,
            priorityError,
            dynamicEntries,
            membershipForProject(task, projectId),
        );
        const submit = el('button', {
            className: 'button button--primary project-task-save',
            attributes: {type: 'submit'},
            children: 'Save changes',
        });
        const form = el('form', {
            className: 'form project-task-edit-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                fieldsTable,
                titleField.wrapper,
                descriptionField.wrapper,
                submit,
            ],
        });
        const fields = {
            title: titleField,
            priority: {input: priorityControl, errorElement: priorityError},
        };
        const loadedRevision = positiveInteger(draftValues?.revision) ?? task.revision;

        function captureDraft() {
            return {
                title: titleField.input.value,
                description: descriptionControl.value,
                priority: priorityControl.value,
                fieldValues: Object.fromEntries(dynamicEntries.map((entry) => [
                    String(entry.field.id),
                    readDynamicValue(entry.field, entry.control),
                ])),
                revision: loadedRevision,
            };
        }

        function readDraft() {
            const titleValue = titleField.input.value.trim();
            const priority = Number(priorityControl.value);
            const errors = {
                title: titleValue === '' ? 'Enter a title.' : null,
                priority: Number.isInteger(priority) && priority >= 1 && priority <= 10
                    ? null
                    : 'Priority must be between 1 (highest) and 10 (lowest).',
            };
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

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            clearMessage(message);
            if (submit.disabled) {
                return;
            }
            const values = readDraft();
            if (values === null) {
                return;
            }
            void saveChanges(values, submit, loadedRevision);
        });

        return {
            element: form,
            descriptionControl,
            readDraft,
            captureDraft,
            submit,
        };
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
        return {
            field,
            row: createControlFieldRow(field.name, control, null, field.id),
            control,
        };
    }

    async function saveChanges(values, submit, revision) {
        submit.disabled = true;
        try {
            await request(projectApiPath(RoutePath.API_PROJECT_TASK_UPDATE, {taskId}), {
                method: 'PATCH',
                body: {...values, revision},
            });
            hideConflict();
            showMessage(message, 'Task updated.', 'success');
            onChanged();
            await loadTask();
        } catch (error) {
            if (error?.status === 409) {
                clearMessage(message);
                showConflict();
            } else {
                handleError(error);
            }
        } finally {
            if (submit.isConnected) {
                submit.disabled = false;
            }
        }
    }

    async function overwriteWithDraft() {
        const editForm = currentEditForm;
        if (closed || conflictBusy || editForm === null) {
            return;
        }
        const currentRequest = requestId;
        conflictBusy = true;
        setConflictBusy(true);
        editForm.submit.disabled = true;
        clearMessage(message);
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT_TASK, {taskId}));
            if (closed || currentRequest !== requestId || currentEditForm !== editForm) {
                return;
            }
            const latest = normalizeTaskDetail(data, projectId);
            const values = editForm.readDraft();
            if (values === null) {
                showConflict();
                return;
            }
            await request(projectApiPath(RoutePath.API_PROJECT_TASK_UPDATE, {taskId}), {
                method: 'PATCH',
                body: {...values, revision: latest.revision},
            });
            if (closed || currentRequest !== requestId || currentEditForm !== editForm) {
                return;
            }
            hideConflict();
            showMessage(message, 'Task updated.', 'success');
            onChanged();
            await loadTask();
        } catch (error) {
            if (closed || currentRequest !== requestId) {
                return;
            }
            if (error?.status === 409) {
                clearMessage(message);
                showConflict();
            } else {
                handleError(error);
            }
        } finally {
            conflictBusy = false;
            if (conflictBanner.isConnected) {
                setConflictBusy(false);
            }
            if (editForm.submit.isConnected) {
                editForm.submit.disabled = false;
            }
        }
    }

    async function loadLatestAfterDiscard() {
        if (closed || conflictBusy) {
            return;
        }
        const currentRequest = requestId;
        conflictBusy = true;
        setConflictBusy(true);
        clearMessage(message);
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT_TASK, {taskId}));
            if (closed || currentRequest !== requestId) {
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

    function createMembershipsSection(task) {
        const list = el('ul', {
            className: 'project-task-memberships',
            children: task.memberships.length === 0
                ? el('li', {className: 'project-task-empty', children: 'No project memberships.'})
                : task.memberships.map((membership) => createMembership(task, membership)),
        });
        const projectInput = el('input', {
            className: 'field-input',
            attributes: {type: 'number', name: 'projectId', min: '1', placeholder: 'Project ID'},
        });
        const addProjectForm = el('form', {
            className: 'project-task-inline-form project-task-project-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                el('label', {
                    className: 'field-label',
                    attributes: {for: 'project-task-add-project'},
                    children: 'Add to project',
                }),
                projectInput,
                el('button', {
                    className: 'button',
                    attributes: {type: 'submit'},
                    children: 'Add project',
                }),
            ],
        });
        projectInput.id = 'project-task-add-project';
        addProjectForm.addEventListener('submit', (event) => {
            event.preventDefault();
            const targetProjectId = positiveInteger(projectInput.value);
            if (targetProjectId === null) {
                showMessage(message, 'Enter a valid project ID.');
                return;
            }
            void changeProject(
                projectApiPath(RoutePath.API_PROJECT_TASK_ADD_PROJECT, {taskId}),
                {projectId: targetProjectId},
                'Task added to project.',
                'The task is already in that project.',
            );
        });
        return el('section', {
            className: 'project-task-section project-task-projects',
            children: [
                el('h3', {className: 'project-task-section-title', children: 'Project memberships'}),
                list,
                addProjectForm,
            ],
        });
    }

    function createMembership(task, membership) {
        const stateSelect = el('select', {
            className: 'field-input project-task-state-select',
            attributes: {'aria-label': `State in ${membership.projectName || `project ${membership.projectId}`}`},
            children: membership.states.map((state) => el('option', {
                attributes: {value: state.id ?? ''},
                children: state.name || `State ${state.id}`,
            })),
        });
        if (membership.stateId !== undefined) {
            stateSelect.value = String(membership.stateId);
        }
        const updateState = el('button', {
            className: 'button project-task-state-button',
            attributes: {type: 'button'},
            children: 'Update state',
        });
        updateState.addEventListener('click', () => {
            const stateId = positiveInteger(stateSelect.value);
            if (stateId === null) {
                showMessage(message, 'Choose a state.');
                return;
            }
            void changeState(membership, stateId, updateState);
        });
        const removeProject = el('button', {
            className: 'button button--link project-task-project-remove',
            attributes: {type: 'button', 'data-project-id': membership.projectId ?? ''},
            children: 'Remove from project',
        });
        removeProject.addEventListener('click', () => {
            void removeMembership(task, membership, removeProject);
        });

        return el('li', {
            className: 'project-task-membership',
            attributes: {'data-project-id': membership.projectId ?? ''},
            children: [
                el('div', {
                    className: 'project-task-membership-header',
                    children: [
                        el('span', {
                            className: 'project-task-project-name',
                            children: membership.projectName || `Project #${membership.projectId}`,
                        }),
                        el('span', {
                            className: 'project-task-project-id',
                            children: membership.projectIdValue,
                        }),
                        el('span', {
                            className: 'project-task-state-name',
                            children: membership.stateName,
                        }),
                    ],
                }),
                el('div', {
                    className: 'project-task-state-controls',
                    children: [stateSelect, updateState],
                }),
                removeProject,
            ],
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
                projectApiPath(RoutePath.API_PROJECT_TASK_REMOVE_PROJECT, {taskId}),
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
        if (button.disabled) {
            return;
        }
        button.disabled = true;
        try {
            const data = await postJson(projectApiPath(RoutePath.API_PROJECT_TASK_STATE, {
                projectId: membership.projectId,
                taskId,
            }), {stateId});
            showMessage(message, 'Task state updated.', 'success');
            onChanged();
            syncState(taskId, membership.projectId, stateId, data);
        } catch (error) {
            handleError(
                error,
                (currentTask?.hiddenDependencyCount ?? 0) > 0
                    ? 'This transition is blocked by dependencies you cannot see.'
                    : 'This transition is blocked by unfinished dependencies.',
            );
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function changeProject(url, body, successMessage, conflictMessage) {
        try {
            const data = await postJson(url, body);
            showMessage(message, successMessage, 'success');
            onChanged();
            await applyActionTaskResponse(data);
        } catch (error) {
            handleError(error, conflictMessage);
        }
    }

    function createDependenciesSection(task) {
        const content = task.dependencies.length === 0
            ? el('p', {
                className: 'project-task-empty',
                children: task.hiddenDependencyCount > 0
                    ? 'No dependencies are visible to you.'
                    : 'No dependencies.',
            })
            : el('table', {
                className: 'project-task-dependencies-table',
                attributes: {'aria-label': 'Dependencies'},
                children: [
                    el('thead', {
                        children: el('tr', {
                            children: [
                                el('th', {attributes: {scope: 'col'}, children: 'Project ID'}),
                                el('th', {attributes: {scope: 'col'}, children: 'Title'}),
                                el('th', {attributes: {scope: 'col'}, children: 'State'}),
                                el('th', {attributes: {scope: 'col'}, children: 'Actions'}),
                            ],
                        }),
                    }),
                    el('tbody', {
                        children: task.dependencies.map((dependency) => createDependency(task, dependency)),
                    }),
                ],
            });
        const dependencyInput = el('input', {
            className: 'field-input',
            attributes: {type: 'number', name: 'taskId', min: '1', placeholder: 'Task ID'},
        });
        const addDependencyForm = el('form', {
            className: 'project-task-inline-form project-task-dependency-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                el('label', {
                    className: 'field-label',
                    attributes: {for: 'project-task-add-dependency'},
                    children: 'Add dependency',
                }),
                dependencyInput,
                el('button', {
                    className: 'button',
                    attributes: {type: 'submit'},
                    children: 'Add dependency',
                }),
            ],
        });
        dependencyInput.id = 'project-task-add-dependency';
        addDependencyForm.addEventListener('submit', (event) => {
            event.preventDefault();
            const dependencyTaskId = positiveInteger(dependencyInput.value);
            if (dependencyTaskId === null) {
                showMessage(message, 'Enter a valid task ID.');
                return;
            }
            void changeDependency(
                projectApiPath(RoutePath.API_PROJECT_TASK_ADD_DEPENDENCY, {taskId}),
                dependencyTaskId,
                'Dependency added.',
                'That dependency already exists.',
            );
        });
        const hiddenDependencies = task.hiddenDependencyCount === 0
            ? null
            : el('p', {
                className: 'project-task-hidden-dependencies',
                children: task.hiddenDependencyCount === 1
                    ? '1 dependency is not visible to you and blocks transitions into WIP or later states.'
                    : `${task.hiddenDependencyCount} dependencies are not visible to you and block transitions into WIP or later states.`,
            });
        return el('section', {
            className: 'project-task-section project-task-dependency-section',
            children: [
                el('h3', {className: 'project-task-section-title', children: 'Dependencies'}),
                content,
                ...(hiddenDependencies === null ? [] : [hiddenDependencies]),
                addDependencyForm,
            ],
        });
    }

    function createDependency(task, dependency) {
        const reference = dependency.projectIdValue === ''
            ? `Task #${dependency.taskId}`
            : dependency.projectIdValue;
        const remove = el('button', {
            className: 'button button--link project-task-dependency-remove',
            attributes: {
                type: 'button',
                'data-task-id': dependency.taskId ?? '',
                'aria-label': `Remove dependency ${reference}`,
            },
            children: 'Remove',
        });
        remove.addEventListener('click', () => {
            void removeDependency(task, dependency, remove);
        });
        const projectIdLink = dependency.projectIdValue === ''
            ? null
            : relatedTaskLink(dependency, dependency.projectIdValue, 'project-task-dependency-link');
        return el('tr', {
            className: 'project-task-dependency',
            attributes: {'data-task-id': dependency.taskId ?? ''},
            children: [
                el('th', {
                    attributes: {scope: 'row'},
                    children: projectIdLink ?? (dependency.projectIdValue === '' ? '—' : dependency.projectIdValue),
                }),
                el('td', {
                    className: 'project-task-dependency-title',
                    children: dependencyTitle(dependency),
                }),
                el('td', {
                    className: 'project-task-dependency-state',
                    children: dependency.stateName === '' ? '—' : dependency.stateName,
                }),
                el('td', {
                    className: 'project-task-dependency-actions',
                    children: remove,
                }),
            ],
        });
    }

    function createDependentsSection(task) {
        return el('section', {
            className: 'project-task-section project-task-dependent-section',
            children: [
                el('h3', {className: 'project-task-section-title', children: 'Blocked tasks'}),
                el('ul', {
                    className: 'project-task-dependents',
                    children: task.dependents.length === 0
                        ? el('li', {className: 'project-task-empty', children: 'No blocked tasks.'})
                        : task.dependents.map((dependent) => el('li', {
                            className: 'project-task-dependent',
                            attributes: {'data-task-id': dependent.taskId ?? ''},
                            children: el('span', {
                                className: 'project-task-dependent-label',
                                children: relatedTaskTitle(dependent, 'project-task-dependent-link'),
                            }),
                        })),
                }),
            ],
        });
    }

    function relatedTaskTitle(taskReference, linkClassName) {
        const title = dependencyTitle(taskReference);
        const link = relatedTaskLink(taskReference, title, linkClassName) ?? title;
        return [
            taskReference.projectIdValue === '' ? null : `${taskReference.projectIdValue} `,
            link,
        ];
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

    async function removeDependency(task, dependency, button) {
        if (closed || button.disabled) {
            return;
        }
        button.disabled = true;
        const reference = dependency.projectIdValue === ''
            ? `Task #${dependency.taskId}`
            : dependency.projectIdValue;
        const dependencyName = dependency.title === ''
            ? reference
            : `${dependencyTitle(dependency)} (${reference})`;
        const taskName = task.title || `Task #${task.id ?? taskId}`;
        try {
            const dialog = createConfirmDialog({
                message: `Remove dependency "${dependencyName}" from task "${taskName}"? `
                    + 'This deletes the dependency and removes its block on this task\'s state transitions.',
                confirmLabel: 'Remove dependency',
                cancelLabel: 'Keep dependency',
            });
            if (!(await dialog.result) || closed) {
                return;
            }
            clearMessage(message);
            await changeDependency(
                projectApiPath(RoutePath.API_PROJECT_TASK_REMOVE_DEPENDENCY, {taskId}),
                dependency.taskId,
                'Dependency removed.',
                'The dependency could not be removed.',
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

    async function changeDependency(url, dependencyTaskId, successMessage, conflictMessage) {
        try {
            const data = await postJson(url, {dependsOnTaskId: dependencyTaskId});
            showMessage(message, successMessage, 'success');
            onChanged();
            await applyActionTaskResponse(data);
        } catch (error) {
            handleError(error, conflictMessage);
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

    function createDeleteButton(task) {
        const button = el('button', {
            className: 'button button--danger project-task-delete',
            attributes: {type: 'button'},
            children: 'Delete task',
        });
        button.addEventListener('click', () => void deleteTask(task, button));
        return button;
    }

    async function deleteTask(task, button) {
        if (button.disabled) {
            return;
        }
        button.disabled = true;
        try {
            const dialog = createConfirmDialog({
                message: `Delete the task "${task.title || `#${task.id}`}"? This cannot be undone.`,
                confirmLabel: 'Delete task',
                cancelLabel: 'Keep task',
            });
            if (!(await dialog.result)) {
                return;
            }
            clearMessage(message);
            await request(projectApiPath(RoutePath.API_PROJECT_TASK_DELETE, {taskId}), {method: 'DELETE'});
            onChanged();
            close();
        } catch (error) {
            handleError(error);
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }
}
