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
    isAuthError,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {createConfirmDialog} from '../modal.js';
import {projectApiPath, projectTaskHref, RoutePath} from '../routes.js';

const MAX_COMMENT_BODY_LENGTH = 10000;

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
            projectIdValue: asText(firstValue(
                targetProject?.projectIdValue,
                source.projectIdValue,
                source.project_id_value,
                dependencyTask.projectIdValue,
                dependencyTask.project_id_value,
            ), ''),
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
    };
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
    const taskIdParts = [];
    if (task.id !== undefined && task.id !== null && task.id !== '') {
        taskIdParts.push(String(task.id));
    }
    if (membership?.projectIdValue) {
        taskIdParts.push(`(${membership.projectIdValue})`);
    }
    return el('table', {
        className: 'project-task-fields-table',
        attributes: {'aria-label': 'Task fields'},
        children: el('tbody', {
            children: [
                createReadonlyFieldRow('Task ID', taskIdParts.join(' ')),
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
 *   navigate?: (path: string) => void,
 *   onOpenTask?: ((task: {taskId: *, projectId: *}) => void)|null,
 *   onClose?: () => void,
 *   onChanged?: () => void,
 * }} [options]
 * @returns {{element: HTMLElement, close: () => void}}
 */
export function createTaskPanel({
    taskId = null,
    projectId = null,
    navigate = () => {},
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
            body,
        ],
    });
    let currentTask = null;
    let comments = [];
    let commentsElements = null;
    let commentsRequestId = 0;
    let closed = false;
    let requestId = 0;

    closeButton.addEventListener('click', () => close());
    void loadTask();

    return {element, close, reload: loadTask};

    function close() {
        if (closed) {
            return;
        }
        closed = true;
        element.remove();
        onClose();
    }

    function handleError(error, conflictMessage = undefined) {
        if (isAuthError(error)) {
            navigate(RoutePath.LOGIN);
            return false;
        }
        showMessage(message, messageForStatus(error?.status ?? 0, conflictMessage));
        return true;
    }

    function showStatus(text) {
        body.replaceChildren(el('p', {className: 'project-task-status', children: text}));
    }

    async function loadTask() {
        if (closed) {
            return;
        }
        const currentRequest = ++requestId;
        showStatus('Loading task…');
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT_TASK, {taskId}));
            if (closed || currentRequest !== requestId) {
                return;
            }
            currentTask = normalizeTaskDetail(data, projectId);
            const membership = membershipForProject(currentTask, projectId);
            title.textContent = membership?.projectIdValue
                ? `Task ${membership.projectIdValue}`
                : 'Task';
            renderTask();
        } catch (error) {
            if (closed || currentRequest !== requestId) {
                return;
            }
            if (handleError(error)) {
                showStatus('Could not load this task.');
            }
        }
    }

    function renderTask() {
        const task = currentTask;
        if (task === null) {
            return;
        }
        const editForm = createEditForm(task);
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

    function createEditForm(task) {
        const titleField = createField({label: 'Title', name: 'title', value: task.title});
        const descriptionControl = el('textarea', {
            className: 'field-input project-task-description',
            attributes: {name: 'description', rows: '1'},
        });
        descriptionControl.value = task.description;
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
        priorityControl.value = String(task.priority);
        const priorityError = el('p', {
            className: 'field-error',
            attributes: {hidden: 'hidden'},
        });
        const dynamicEntries = task.fields.map((field) => createDynamicField(field, task.fieldValues));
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

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            clearMessage(message);
            const titleValue = titleField.input.value.trim();
            const priority = Number(priorityControl.value);
            const errors = {
                title: titleValue === '' ? 'Enter a title.' : null,
                priority: Number.isInteger(priority) && priority >= 1 && priority <= 10
                    ? null
                    : 'Priority must be between 1 (highest) and 10 (lowest).',
            };
            setFieldErrors(fields, errors);
            if (Object.values(errors).some(Boolean) || submit.disabled) {
                return;
            }
            void saveChanges({
                title: titleValue,
                description: descriptionControl.value,
                priority,
                fieldValues: Object.fromEntries(dynamicEntries.map((entry) => [
                    String(entry.field.id),
                    readDynamicValue(entry.field, entry.control),
                ])),
            }, submit);
        });

        return {element: form, descriptionControl};
    }

    function createDynamicField(field, values) {
        const value = values.get(String(field.id));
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

    async function saveChanges(values, submit) {
        submit.disabled = true;
        try {
            await request(projectApiPath(RoutePath.API_PROJECT_TASK_UPDATE, {taskId}), {
                method: 'PATCH',
                body: values,
            });
            showMessage(message, 'Task updated.', 'success');
            onChanged();
            await loadTask();
        } catch (error) {
            handleError(error);
        } finally {
            if (submit.isConnected) {
                submit.disabled = false;
            }
        }
    }

    function createMembershipsSection(task) {
        const list = el('ul', {
            className: 'project-task-memberships',
            children: task.memberships.length === 0
                ? el('li', {className: 'project-task-empty', children: 'No project memberships.'})
                : task.memberships.map((membership) => createMembership(membership)),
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

    function createMembership(membership) {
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
            void changeProject(
                projectApiPath(RoutePath.API_PROJECT_TASK_REMOVE_PROJECT, {taskId}),
                {projectId: membership.projectId},
                'Task removed from project.',
                'A task must belong to at least one project.',
            );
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

    async function changeState(membership, stateId, button) {
        if (button.disabled) {
            return;
        }
        button.disabled = true;
        try {
            await postJson(projectApiPath(RoutePath.API_PROJECT_TASK_STATE, {
                projectId: membership.projectId,
                taskId,
            }), {stateId});
            showMessage(message, 'Task state updated.', 'success');
            onChanged();
            await loadTask();
        } catch (error) {
            handleError(error, 'This transition is blocked by unfinished dependencies.');
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function changeProject(url, body, successMessage, conflictMessage) {
        try {
            await postJson(url, body);
            showMessage(message, successMessage, 'success');
            onChanged();
            await loadTask();
        } catch (error) {
            handleError(error, conflictMessage);
        }
    }

    function createDependenciesSection(task) {
        const list = el('ul', {
            className: 'project-task-dependencies',
            children: task.dependencies.length === 0
                ? el('li', {className: 'project-task-empty', children: 'No dependencies.'})
                : task.dependencies.map((dependency) => createDependency(dependency)),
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
        return el('section', {
            className: 'project-task-section project-task-dependency-section',
            children: [
                el('h3', {className: 'project-task-section-title', children: 'Dependencies'}),
                list,
                addDependencyForm,
            ],
        });
    }

    function createDependency(dependency) {
        const remove = el('button', {
            className: 'button button--link project-task-dependency-remove',
            attributes: {type: 'button', 'data-task-id': dependency.taskId ?? ''},
            children: 'Remove',
        });
        remove.addEventListener('click', () => {
            void changeDependency(
                projectApiPath(RoutePath.API_PROJECT_TASK_REMOVE_DEPENDENCY, {taskId}),
                dependency.taskId,
                'Dependency removed.',
                'The dependency could not be removed.',
            );
        });
        return el('li', {
            className: 'project-task-dependency',
            attributes: {'data-task-id': dependency.taskId ?? ''},
            children: [
                el('span', {
                    className: 'project-task-dependency-label',
                    children: relatedTaskTitle(dependency, 'project-task-dependency-link'),
                }),
                remove,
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
        const href = projectTaskHref(taskReference.projectId, taskReference.taskId);
        const title = dependencyTitle(taskReference);
        const link = href === null
            ? title
            : el('a', {
                className: linkClassName,
                attributes: {href},
                children: title,
            });
        if (link instanceof Element && typeof onOpenTask === 'function') {
            link.addEventListener('click', (event) => {
                if (event.defaultPrevented || event.button !== 0
                    || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                event.preventDefault();
                onOpenTask(taskReference);
            });
        }
        return [
            taskReference.projectIdValue === '' ? null : `${taskReference.projectIdValue} `,
            link,
        ];
    }

    async function changeDependency(url, dependencyTaskId, successMessage, conflictMessage) {
        try {
            await postJson(url, {dependsOnTaskId: dependencyTaskId});
            showMessage(message, successMessage, 'success');
            onChanged();
            await loadTask();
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
                submit,
            ],
        });
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            void addComment(bodyInput.value, submit);
        });
        commentsElements = {status, list, form, bodyInput, submit};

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
            if (isAuthError(error)) {
                navigate(RoutePath.LOGIN);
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
                        className: 'project-task-comment-author',
                        children: comment.authorDisplayName,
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
            ...(actions.length === 0 ? [] : [el('div', {
                className: 'project-task-comment-actions',
                children: actions,
            })]),
        );
        return item;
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
        if (body === '') {
            showMessage(message, 'Enter a comment.');
            return;
        }
        clearMessage(message);
        button.disabled = true;
        try {
            await postJson(projectApiPath(RoutePath.API_PROJECT_TASK_COMMENTS, {taskId}), {body});
            if (commentsElements?.bodyInput?.isConnected) {
                commentsElements.bodyInput.value = '';
            }
            showMessage(message, 'Comment added.', 'success');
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
