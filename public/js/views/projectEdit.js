/**
 * Project edit page: rename, immutable identifiers, members, ownership
 * transfer, states, and dynamic field definitions.
 * Importing this module has no side effects.
 */
import {get, postJson, request} from '../api.js';
import {el} from '../dom.js';
import {
    clearMessage,
    createControlField,
    createField,
    createMessageBox,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {parsePositiveId} from '../ids.js';
import {createConfirmDialog} from '../modal.js';
import {createProjectsSidebar} from '../projects/sidebar.js';
import {
    fieldOptionsOf,
    fieldTypeOf,
    handleApiError,
    memberLabel,
    memberUserId,
    normalizeProjectDetail,
    normalizeProjectList,
    projectIdOf,
    splitOptions,
    stateIsMandatory,
} from '../projects/adminProjects.js';
import {projectApiPath, projectBoardHref, RoutePath} from '../routes.js';

const FIELD_TYPES = ['text', 'number', 'date', 'select', 'checkbox'];
const FIELD_TYPE_LABELS = Object.freeze({
    text: 'Text',
    number: 'Number',
    date: 'Date',
    select: 'Select',
    checkbox: 'Checkbox',
});

/**
 * @param {{
 *   session?: *,
 *   query?: URLSearchParams|string,
 * }} [context]
 */
export function createProjectEditView({
    session,
    query = new URLSearchParams(window.location.search),
    signal = null,
} = {}) {
    const isStale = () => signal?.aborted === true;
    const params = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const projectId = parsePositiveId(params.get('project') ?? params.get('projectId'));
    const currentUserId = parsePositiveId(session?.getUser?.()?.id);
    const sidebar = createProjectsSidebar({
        owned: [],
        assigned: [],
        activeProjectId: projectId,
    });

    const pageMessage = createMessageBox();
    const loadingStatus = el('p', {
        className: 'projects-status project-edit-status',
        attributes: {role: 'status'},
    });
    const title = el('h1', {className: 'page-title projects-page-title project-edit-title', children: 'Edit project'});
    const boardLink = el('a', {
        className: 'projects-area-link',
        attributes: {
            href: projectId === null ? RoutePath.PROJECTS : projectBoardHref(projectId),
        },
        children: 'Open board',
    });

    const nameField = createField({label: 'Project name', name: 'projectName'});
    const renameMessage = createMessageBox();
    const renameButton = el('button', {
        className: 'button button--primary project-rename-submit',
        attributes: {type: 'submit'},
        children: 'Save name',
    });
    const renameForm = el('form', {
        className: 'form project-edit-section project-rename-form',
        attributes: {novalidate: 'novalidate', 'aria-label': 'Rename project'},
        children: [
            el('h2', {className: 'projects-section-title', children: 'Project name'}),
            nameField.wrapper,
            renameMessage,
            renameButton,
        ],
    });

    const slugField = createReadOnlyField('Slug', 'projectSlug');
    const taskShortField = createReadOnlyField('Task short', 'projectTaskShort');
    const identitySection = el('section', {
        className: 'project-edit-section project-identity-section',
        attributes: {'aria-label': 'Immutable project identifiers'},
        children: [
            el('h2', {className: 'projects-section-title', children: 'Identifiers'}),
            el('p', {
                className: 'project-edit-note',
                children: 'The slug and task short are fixed after creation.',
            }),
            el('div', {
                className: 'project-identity-grid',
                children: [slugField.wrapper, taskShortField.wrapper],
            }),
        ],
    });

    const ownerField = createField({label: 'New owner user ID', name: 'ownerId', type: 'number'});
    ownerField.input.min = '1';
    ownerField.input.step = '1';
    const transferMessage = createMessageBox();
    const transferButton = el('button', {
        className: 'button button--primary project-transfer-submit',
        attributes: {type: 'submit'},
        children: 'Transfer ownership',
    });
    const transferForm = el('form', {
        className: 'form project-transfer-form',
        attributes: {novalidate: 'novalidate'},
        children: [ownerField.wrapper, transferMessage, transferButton],
    });
    const transferSection = el('section', {
        className: 'project-edit-section project-transfer-section',
        attributes: {'aria-label': 'Transfer ownership'},
        children: [
            el('h2', {className: 'projects-section-title', children: 'Transfer ownership'}),
            el('p', {
                className: 'project-edit-note',
                children: 'The new owner controls the project. You remain an assigned member.',
            }),
            transferForm,
        ],
    });
    transferSection.hidden = true;

    const membersList = el('ul', {className: 'project-members-list'});
    const memberField = createField({label: 'User ID', name: 'memberUserId', type: 'number'});
    memberField.input.min = '1';
    memberField.input.step = '1';
    const memberMessage = createMessageBox();
    const memberButton = el('button', {
        className: 'button button--primary project-member-add',
        attributes: {type: 'submit'},
        children: 'Add member',
    });
    const memberForm = el('form', {
        className: 'form project-member-form',
        attributes: {novalidate: 'novalidate', 'aria-label': 'Add project member'},
        children: [
            el('h3', {className: 'project-edit-subtitle', children: 'Add member'}),
            memberField.wrapper,
            memberButton,
        ],
    });
    const membersSection = el('section', {
        className: 'project-edit-section project-members-section',
        attributes: {'aria-label': 'Members'},
        children: [
            el('h2', {className: 'projects-section-title', children: 'Members'}),
            membersList,
            memberMessage,
            memberForm,
        ],
    });

    const statesList = el('ul', {className: 'project-states-list'});
    const stateField = createField({label: 'State name', name: 'stateName'});
    const stateMessage = createMessageBox();
    const stateButton = el('button', {
        className: 'button button--primary project-state-add',
        attributes: {type: 'submit'},
        children: 'Add state',
    });
    const stateForm = el('form', {
        className: 'form project-state-form',
        attributes: {novalidate: 'novalidate', 'aria-label': 'Add project state'},
        children: [
            el('h3', {className: 'project-edit-subtitle', children: 'Add state'}),
            stateField.wrapper,
            stateButton,
        ],
    });
    const statesSection = el('section', {
        className: 'project-edit-section project-states-section',
        attributes: {'aria-label': 'States'},
        children: [
            el('h2', {className: 'projects-section-title', children: 'States'}),
            statesList,
            stateMessage,
            stateForm,
        ],
    });

    const fieldNameField = createField({label: 'Field name', name: 'fieldName'});
    const fieldTypeField = createSelectField('Type', 'fieldType', FIELD_TYPES, FIELD_TYPE_LABELS);
    const fieldOptionsField = createField({
        label: 'Options (comma-separated)',
        name: 'fieldOptions',
    });
    fieldOptionsField.input.setAttribute('placeholder', 'One, Two, Three');
    fieldOptionsField.input.disabled = true;
    const fieldRequiredInput = el('input', {
        className: 'project-checkbox-input',
        attributes: {type: 'checkbox', name: 'fieldRequired', id: 'field-required'},
    });
    const fieldRequiredLabel = el('label', {
        className: 'project-checkbox-field',
        attributes: {for: 'field-required'},
        children: [fieldRequiredInput, ' Required'],
    });
    const fieldsMessage = createMessageBox();
    const fieldButton = el('button', {
        className: 'button button--primary project-field-add',
        attributes: {type: 'submit'},
        children: 'Add field',
    });
    const fieldCreateForm = el('form', {
        className: 'form project-field-create-form',
        attributes: {novalidate: 'novalidate', 'aria-label': 'Create dynamic field'},
        children: [
            el('h3', {className: 'project-edit-subtitle', children: 'Add field'}),
            el('div', {
                className: 'project-field-create-grid',
                children: [
                    fieldNameField.wrapper,
                    fieldTypeField.wrapper,
                    fieldOptionsField.wrapper,
                    fieldRequiredLabel,
                ],
            }),
            fieldsMessage,
            fieldButton,
        ],
    });
    const fieldsList = el('ul', {className: 'project-fields-list'});
    const fieldsSection = el('section', {
        className: 'project-edit-section project-fields-section',
        attributes: {'aria-label': 'Dynamic fields'},
        children: [
            el('h2', {className: 'projects-section-title', children: 'Dynamic fields'}),
            fieldsList,
            fieldCreateForm,
        ],
    });

    const content = el('div', {
        className: 'project-edit-content',
        children: [
            renameForm,
            identitySection,
            transferSection,
            membersSection,
            statesSection,
            fieldsSection,
        ],
    });
    content.hidden = true;

    const page = el('section', {
        className: 'page projects-page project-edit-page',
        attributes: {'aria-label': 'Edit project'},
        children: el('div', {
            className: 'projects-workspace',
            children: [
                el('div', {className: 'projects-sidebar-slot', children: sidebar.element}),
                el('div', {
                    className: 'projects-main',
                    children: [
                        el('header', {
                            className: 'projects-page-header',
                            children: [
                                title,
                                el('nav', {
                                    className: 'projects-area-links',
                                    attributes: {'aria-label': 'Project shortcuts'},
                                    children: [
                                        boardLink,
                                        el('a', {
                                            className: 'projects-area-link',
                                            attributes: {href: RoutePath.PROJECT_SEARCH},
                                            children: 'Search tasks',
                                        }),
                                    ],
                                }),
                            ],
                        }),
                        pageMessage,
                        loadingStatus,
                        content,
                    ],
                }),
            ],
        }),
    });

    let detail = null;
    let transferPending = false;

    fieldTypeField.input.addEventListener('change', () => {
        fieldOptionsField.input.disabled = fieldTypeField.input.value !== 'select';
    });
    renameForm.addEventListener('submit', renameProject);
    memberForm.addEventListener('submit', addMember);
    stateForm.addEventListener('submit', addState);
    transferForm.addEventListener('submit', transferOwnership);
    fieldCreateForm.addEventListener('submit', addField);

    loadProjects();
    loadDetail({initial: true});
    return page;

    async function loadProjects() {
        try {
            const data = await get(RoutePath.API_PROJECTS, {signal});
            if (isStale()) {
                return;
            }
            const {owned, assigned} = normalizeProjectList(data);
            sidebar.setProjects(owned, assigned);
            sidebar.setActive(projectId);
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(error, pageMessage);
        }
    }

    async function loadDetail({initial = false} = {}) {
        if (projectId === null) {
            loadingStatus.replaceChildren(
                'Choose a project to edit. ',
                el('a', {
                    className: 'projects-area-link',
                    attributes: {href: RoutePath.PROJECTS},
                    children: 'Back to projects',
                }),
            );
            loadingStatus.hidden = false;
            content.hidden = true;
            return;
        }
        if (initial) {
            loadingStatus.textContent = 'Loading project…';
            loadingStatus.hidden = false;
        }
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT, {projectId}), {signal});
            if (isStale()) {
                return;
            }
            detail = normalizeProjectDetail(data);
            renderDetail();
            clearMessage(pageMessage);
            loadingStatus.hidden = true;
            content.hidden = false;
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(error, pageMessage);
            if (initial || detail === null) {
                loadingStatus.textContent = 'Could not load this project.';
                loadingStatus.hidden = false;
                content.hidden = true;
            }
        }
    }

    function renderDetail() {
        const project = detail.project;
        const projectName = typeof project?.name === 'string' ? project.name : '';
        const ownerId = parsePositiveId(project?.ownerId ?? project?.owner_id);
        const isOwner = detail.isOwner === true
            || (detail.isOwner === null && currentUserId !== null && ownerId === currentUserId);

        title.textContent = projectName === '' ? 'Edit project' : `Edit ${projectName}`;
        nameField.input.value = projectName;
        slugField.input.value = typeof project?.slug === 'string' ? project.slug : '';
        taskShortField.input.value = typeof project?.taskShort === 'string'
            ? project.taskShort
            : typeof project?.task_short === 'string' ? project.task_short : '';
        transferSection.hidden = !isOwner;
        sidebar.setActive(projectId);
        renderMembers();
        renderStates();
        renderFields();
    }

    async function refreshAfterChange() {
        await Promise.all([loadDetail(), loadProjects()]);
    }

    function projectDisplayName() {
        const name = detail?.project?.name;
        return typeof name === 'string' && name !== '' ? name : `Project #${projectId}`;
    }

    async function renameProject(event) {
        event.preventDefault();
        clearMessage(renameMessage);
        const name = nameField.input.value.trim();
        const nameError = name === '' ? 'Enter a project name.' : null;
        setFieldErrors({projectName: nameField}, {projectName: nameError});
        if (nameError !== null) {
            showMessage(renameMessage, nameError);
            return;
        }
        if (renameButton.disabled) {
            return;
        }

        renameButton.disabled = true;
        try {
            await request(projectApiPath(RoutePath.API_PROJECT_UPDATE, {projectId}), {
                method: 'PATCH',
                body: {name},
            });
            if (isStale()) {
                return;
            }
            await refreshAfterChange();
            if (isStale()) {
                return;
            }
            showMessage(renameMessage, `Project renamed to "${name}".`, 'success');
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(error, renameMessage);
        } finally {
            if (!isStale()) {
                renameButton.disabled = false;
            }
        }
    }

    function renderMembers() {
        if (detail.members.length === 0) {
            membersList.replaceChildren(
                el('li', {className: 'projects-empty project-members-empty', children: 'No members yet.'}),
            );
            return;
        }
        membersList.replaceChildren(...detail.members.map((member) => {
            const userId = memberUserId(member);
            const removeButton = el('button', {
                className: 'button button--danger project-member-remove',
                attributes: {
                    type: 'button',
                    'aria-label': `Remove ${memberLabel(member)}`,
                },
                children: 'Remove',
            });
            removeButton.addEventListener('click', () => removeMember(member, removeButton));
            return el('li', {
                className: 'project-member',
                attributes: {'data-user-id': userId ?? ''},
                children: [
                    el('span', {className: 'project-member-name', children: memberLabel(member)}),
                    userId === null
                        ? null
                        : el('span', {className: 'project-member-id', children: `#${userId}`}),
                    removeButton,
                ],
            });
        }));
    }

    async function addMember(event) {
        event.preventDefault();
        clearMessage(memberMessage);
        clearMessage(pageMessage);
        const userId = parsePositiveId(memberField.input.value);
        setFieldErrors(
            {memberUserId: memberField},
            {memberUserId: userId === null ? 'Enter a numeric user ID.' : null},
        );
        if (userId === null) {
            showMessage(memberMessage, 'Enter a numeric user ID.');
            return;
        }
        if (memberButton.disabled) {
            return;
        }

        memberButton.disabled = true;
        try {
            await postJson(
                projectApiPath(RoutePath.API_PROJECT_MEMBERS, {projectId}),
                {userId},
            );
            if (isStale()) {
                return;
            }
            memberField.input.value = '';
            await refreshAfterChange();
            if (isStale()) {
                return;
            }
            showMessage(memberMessage, `User #${userId} added to the project.`, 'success');
        } catch (error) {
            if (isStale()) {
                return;
            }
            if (error?.status === 404) {
                showMessage(memberMessage, 'No user with that ID exists.');
            } else {
                handleApiError(error, memberMessage, 'That user is already a member.');
            }
        } finally {
            if (!isStale()) {
                memberButton.disabled = false;
            }
        }
    }

    async function removeMember(member, button) {
        const userId = memberUserId(member);
        if (userId === null || button.disabled) {
            return;
        }
        clearMessage(memberMessage);
        button.disabled = true;
        try {
            const dialog = createConfirmDialog({
                message: `Remove ${memberLabel(member)} from project "${projectDisplayName()}"? `
                    + `This revokes user #${userId}'s assigned access to the project.`,
                confirmLabel: 'Remove member',
                cancelLabel: 'Keep member',
            });
            if (!(await dialog.result) || isStale()) {
                return;
            }
            await postJson(
                projectApiPath(RoutePath.API_PROJECT_MEMBER_REMOVE, {projectId}),
                {userId},
            );
            if (isStale()) {
                return;
            }
            await refreshAfterChange();
            if (isStale()) {
                return;
            }
            showMessage(memberMessage, `User #${userId} removed from the project.`, 'success');
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(error, memberMessage);
        } finally {
            if (!isStale()) {
                button.disabled = false;
            }
        }
    }

    async function transferOwnership(event) {
        event.preventDefault();
        clearMessage(transferMessage);
        clearMessage(pageMessage);
        const ownerId = parsePositiveId(ownerField.input.value);
        setFieldErrors(
            {ownerId: ownerField},
            {ownerId: ownerId === null ? 'Enter a numeric user ID.' : null},
        );
        if (ownerId === null) {
            showMessage(transferMessage, 'Enter a numeric user ID.');
            return;
        }
        if (transferPending) {
            return;
        }

        transferPending = true;
        try {
            const dialog = createConfirmDialog({
                message: `Transfer ownership of this project to user #${ownerId}?`,
                confirmLabel: 'Transfer ownership',
                cancelLabel: 'Cancel',
            });
            if (!(await dialog.result) || isStale()) {
                return;
            }
            transferButton.disabled = true;
            await postJson(
                projectApiPath(RoutePath.API_PROJECT_TRANSFER, {projectId}),
                {userId: ownerId},
            );
            if (isStale()) {
                return;
            }
            ownerField.input.value = '';
            await refreshAfterChange();
            if (isStale()) {
                return;
            }
            showMessage(pageMessage, `Ownership transferred to user #${ownerId}.`, 'success');
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(error, transferMessage, 'That user cannot become the owner.');
        } finally {
            transferPending = false;
            if (!isStale()) {
                transferButton.disabled = false;
            }
        }
    }

    function renderStates() {
        const states = detail.states;
        if (states.length === 0) {
            statesList.replaceChildren(
                el('li', {className: 'projects-empty', children: 'No states configured.'}),
            );
            return;
        }
        statesList.replaceChildren(...states.map((state) => {
            const stateId = parsePositiveId(state?.id);
            const mandatory = stateIsMandatory(state);
            const name = typeof state?.name === 'string' ? state.name : '';
            const kind = typeof state?.kind === 'string' ? state.kind : 'custom';
            const heading = el('div', {
                className: 'project-state-heading',
                children: [
                    el('span', {className: 'project-state-name', children: name}),
                    el('span', {className: 'project-state-kind', children: kind}),
                    mandatory
                        ? el('span', {className: 'project-state-mandatory', children: 'Required'})
                        : null,
                ],
            });
            if (mandatory || stateId === null) {
                return el('li', {
                    className: 'project-state-row',
                    attributes: {'data-state-id': stateId ?? '', 'data-state-kind': kind},
                    children: heading,
                });
            }

            const replacementSelect = el('select', {
                className: 'field-input project-state-replacement',
                attributes: {
                    name: `replacementState-${stateId}`,
                    'aria-label': `Replacement for ${name}`,
                },
                children: [
                    el('option', {attributes: {value: ''}, children: 'Choose replacement'}),
                    ...states
                        .filter((candidate) => String(candidate?.id) !== String(stateId))
                        .map((candidate) => el('option', {
                            attributes: {value: String(candidate?.id ?? '')},
                            children: typeof candidate?.name === 'string' ? candidate.name : '',
                        })),
                ],
            });
            const removeButton = el('button', {
                className: 'button button--danger project-state-remove',
                attributes: {type: 'button', 'aria-label': `Remove state ${name}`},
                children: 'Remove',
            });
            removeButton.addEventListener('click', () => removeState(state, replacementSelect, removeButton));
            return el('li', {
                className: 'project-state-row',
                attributes: {'data-state-id': stateId, 'data-state-kind': kind},
                children: [
                    heading,
                    el('div', {
                        className: 'project-state-actions',
                        children: [
                            el('label', {
                                className: 'project-state-replacement-label',
                                children: 'Move tasks to',
                            }),
                            replacementSelect,
                            removeButton,
                        ],
                    }),
                ],
            });
        }));
    }

    async function addState(event) {
        event.preventDefault();
        clearMessage(stateMessage);
        const name = stateField.input.value.trim();
        const nameError = name === '' ? 'Enter a state name.' : null;
        setFieldErrors({stateName: stateField}, {stateName: nameError});
        if (nameError !== null) {
            showMessage(stateMessage, nameError);
            return;
        }
        if (stateButton.disabled) {
            return;
        }

        stateButton.disabled = true;
        try {
            const data = await postJson(
                projectApiPath(RoutePath.API_PROJECT_STATES_POST, {projectId}),
                {name},
            );
            if (isStale()) {
                return;
            }
            stateField.input.value = '';
            if (!applyStatesResponse(data)) {
                await loadDetail();
            }
            if (isStale()) {
                return;
            }
            showMessage(stateMessage, `State "${name}" added.`, 'success');
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(error, stateMessage, 'A state with that name already exists.');
        } finally {
            if (!isStale()) {
                stateButton.disabled = false;
            }
        }
    }

    async function removeState(state, replacementSelect, button) {
        const stateId = parsePositiveId(state?.id);
        const replacementStateId = parsePositiveId(replacementSelect.value);
        clearMessage(stateMessage);
        if (stateId === null || replacementStateId === null) {
            showMessage(stateMessage, 'Choose a replacement state.');
            return;
        }
        if (button.disabled) {
            return;
        }

        button.disabled = true;
        const stateName = typeof state?.name === 'string' ? state.name : `#${stateId}`;
        const replacement = detail.states.find(
            (candidate) => parsePositiveId(candidate?.id) === replacementStateId,
        );
        const replacementName = typeof replacement?.name === 'string' && replacement.name !== ''
            ? replacement.name
            : `#${replacementStateId}`;
        try {
            const dialog = createConfirmDialog({
                message: `Remove state "${stateName}" from project "${projectDisplayName()}" and move its tasks `
                    + `to "${replacementName}"? This deletes the state and reassigns all of its tasks `
                    + 'to the replacement state.',
                confirmLabel: 'Remove state',
                cancelLabel: 'Keep state',
            });
            if (!(await dialog.result) || isStale()) {
                return;
            }
            const data = await postJson(
                projectApiPath(RoutePath.API_PROJECT_STATE_REMOVE, {projectId}),
                {stateId, replacementStateId},
            );
            if (isStale()) {
                return;
            }
            if (!applyStatesResponse(data)) {
                await loadDetail();
            }
            if (isStale()) {
                return;
            }
            showMessage(stateMessage, `State "${stateName}" removed.`, 'success');
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(
                error,
                stateMessage,
                'That state cannot be removed. Choose another replacement state.',
            );
        } finally {
            if (!isStale()) {
                button.disabled = false;
            }
        }
    }

    function applyStatesResponse(data) {
        const states = data?.states ?? data?.project?.states;
        if (!Array.isArray(states)) {
            return false;
        }
        detail = {...detail, states: normalizeProjectDetail({states}).states};
        renderStates();
        return true;
    }

    function renderFields() {
        const fields = detail.fields;
        if (fields.length === 0) {
            fieldsList.replaceChildren(
                el('li', {className: 'projects-empty', children: 'No dynamic fields yet.'}),
            );
            return;
        }
        fieldsList.replaceChildren(...fields.map(createFieldRow));
    }

    function createFieldRow(field) {
        const fieldId = parsePositiveId(field?.id);
        const nameInput = el('input', {
            className: 'field-input project-field-name',
            attributes: {type: 'text', name: 'fieldName', 'aria-label': 'Field name'},
        });
        nameInput.value = typeof field?.name === 'string' ? field.name : '';
        const typeSelect = el('select', {
            className: 'field-input project-field-type',
            attributes: {name: 'fieldType', 'aria-label': 'Field type'},
            children: FIELD_TYPES.map((type) => el('option', {
                attributes: {value: type},
                children: FIELD_TYPE_LABELS[type],
            })),
        });
        typeSelect.value = fieldTypeOf(field);
        const optionsInput = el('input', {
            className: 'field-input project-field-options',
            attributes: {type: 'text', name: 'fieldOptions', 'aria-label': 'Field options'},
        });
        optionsInput.value = fieldOptionsOf(field).join(', ');
        optionsInput.disabled = typeSelect.value !== 'select';
        const requiredInput = el('input', {
            className: 'project-checkbox-input',
            attributes: {type: 'checkbox', name: 'fieldRequired'},
        });
        requiredInput.checked = field?.required === true || Number(field?.required) === 1;
        const saveButton = el('button', {
            className: 'button project-field-save',
            attributes: {type: 'submit'},
            children: 'Save',
        });
        const removeButton = el('button', {
            className: 'button button--danger project-field-remove',
            attributes: {type: 'button'},
            children: 'Remove',
        });
        const fieldForm = el('form', {
            className: 'project-field-form',
            attributes: {novalidate: 'novalidate', 'aria-label': 'Edit dynamic field'},
            children: [
                el('div', {
                    className: 'project-field-grid',
                    children: [
                        el('label', {
                            className: 'project-field-label',
                            children: ['Name', nameInput],
                        }),
                        el('label', {
                            className: 'project-field-label',
                            children: ['Type', typeSelect],
                        }),
                        el('label', {
                            className: 'project-field-label',
                            children: ['Options', optionsInput],
                        }),
                        el('label', {
                            className: 'project-checkbox-field',
                            children: [requiredInput, ' Required'],
                        }),
                    ],
                }),
                el('div', {
                    className: 'project-field-actions',
                    children: [saveButton, removeButton],
                }),
            ],
        });
        typeSelect.addEventListener('change', () => {
            optionsInput.disabled = typeSelect.value !== 'select';
        });
        fieldForm.addEventListener('submit', (event) => updateField(
            event,
            field,
            fieldId,
            nameInput,
            typeSelect,
            optionsInput,
            requiredInput,
            saveButton,
        ));
        removeButton.addEventListener('click', () => removeField(field, fieldId, removeButton));
        return el('li', {
            className: 'project-field-row',
            attributes: {'data-field-id': fieldId ?? ''},
            children: fieldForm,
        });
    }

    async function addField(event) {
        event.preventDefault();
        clearMessage(fieldsMessage);
        const name = fieldNameField.input.value.trim();
        const type = fieldTypeField.input.value;
        const options = type === 'select' ? splitOptions(fieldOptionsField.input.value) : [];
        const errors = {
            fieldName: name === '' ? 'Enter a field name.' : null,
            fieldOptions: type === 'select' && options.length === 0
                ? 'Enter at least one option for a select field.'
                : null,
        };
        setFieldErrors(
            {fieldName: fieldNameField, fieldOptions: fieldOptionsField},
            errors,
        );
        if (Object.values(errors).some(Boolean)) {
            showMessage(fieldsMessage, Object.values(errors).find(Boolean));
            return;
        }
        if (fieldButton.disabled) {
            return;
        }

        fieldButton.disabled = true;
        try {
            const data = await postJson(
                projectApiPath(RoutePath.API_PROJECT_FIELDS, {projectId}),
                {
                    name,
                    fieldType: type,
                    options: type === 'select' ? options : null,
                    required: fieldRequiredInput.checked,
                },
            );
            if (isStale()) {
                return;
            }
            fieldNameField.input.value = '';
            fieldOptionsField.input.value = '';
            fieldRequiredInput.checked = false;
            if (!applyFieldsResponse(data)) {
                await loadDetail();
            }
            if (isStale()) {
                return;
            }
            showMessage(fieldsMessage, `Field "${name}" added.`, 'success');
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(error, fieldsMessage, 'A field with that name already exists.');
        } finally {
            if (!isStale()) {
                fieldButton.disabled = false;
            }
        }
    }

    async function updateField(event, field, fieldId, nameInput, typeSelect, optionsInput,
                                requiredInput, button) {
        event.preventDefault();
        clearMessage(fieldsMessage);
        const name = nameInput.value.trim();
        const type = typeSelect.value;
        const options = type === 'select' ? splitOptions(optionsInput.value) : [];
        if (name === '') {
            showMessage(fieldsMessage, 'Enter a field name.');
            return;
        }
        if (type === 'select' && options.length === 0) {
            showMessage(fieldsMessage, 'Enter at least one option for a select field.');
            return;
        }
        if (fieldId === null || button.disabled) {
            return;
        }

        button.disabled = true;
        try {
            const data = await request(
                projectApiPath(RoutePath.API_PROJECT_FIELD_UPDATE, {projectId, fieldId}),
                {
                    method: 'PATCH',
                    body: {
                        name,
                        fieldType: type,
                        options: type === 'select' ? options : null,
                        required: requiredInput.checked,
                    },
                },
            );
            if (isStale()) {
                return;
            }
            if (!applyFieldsResponse(data)) {
                await loadDetail();
            }
            if (isStale()) {
                return;
            }
            showMessage(
                fieldsMessage,
                `Field "${typeof field?.name === 'string' ? field.name : name}" updated.`,
                'success',
            );
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(
                error,
                fieldsMessage,
                'The field was not changed because its name is already taken or the stored task values do not match the new definition.',
            );
        } finally {
            if (!isStale()) {
                button.disabled = false;
            }
        }
    }

    async function removeField(field, fieldId, button) {
        clearMessage(fieldsMessage);
        if (fieldId === null || button.disabled) {
            return;
        }
        button.disabled = true;
        const fieldName = typeof field?.name === 'string' ? field.name : `#${fieldId}`;
        try {
            const dialog = createConfirmDialog({
                message: `Remove field "${fieldName}" from project "${projectDisplayName()}"? `
                    + 'This deletes the field definition and all stored task values for this field.',
                confirmLabel: 'Remove field',
                cancelLabel: 'Keep field',
            });
            if (!(await dialog.result) || isStale()) {
                return;
            }
            const data = await postJson(
                projectApiPath(RoutePath.API_PROJECT_FIELD_REMOVE, {projectId}),
                {fieldId},
            );
            if (isStale()) {
                return;
            }
            if (!applyFieldsResponse(data)) {
                await loadDetail();
            }
            if (isStale()) {
                return;
            }
            showMessage(fieldsMessage, `Field "${fieldName}" removed.`, 'success');
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(error, fieldsMessage);
        } finally {
            if (!isStale()) {
                button.disabled = false;
            }
        }
    }

    function applyFieldsResponse(data) {
        const fields = data?.fields ?? data?.project?.fields;
        if (!Array.isArray(fields)) {
            return false;
        }
        detail = {...detail, fields: normalizeProjectDetail({fields}).fields};
        renderFields();
        return true;
    }
}

function createReadOnlyField(label, name) {
    const input = el('input', {
        className: 'field-input',
        attributes: {
            type: 'text',
            name,
            readonly: 'readonly',
            'aria-readonly': 'true',
        },
    });
    return createControlField({
        label,
        name,
        control: input,
        className: 'field project-readonly-field',
    });
}

function createSelectField(label, name, options, labels) {
    const input = el('select', {
        className: 'field-input',
        attributes: {name},
        children: options.map((option) => el('option', {
            attributes: {value: option},
            children: labels[option] ?? option,
        })),
    });
    return createControlField({label, name, control: input});
}
