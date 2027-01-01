/**
 * Projects/membership section: membership rows, inline state transitions,
 * add-project combobox draft, and confirmed membership removal.
 */
import {attachAutoSuggest} from '../../autoSuggest.js';
import {el} from '../../dom.js';
import {clearMessage, showMessage} from '../../forms.js';
import {parsePositiveId} from '../../ids.js';
import {createConfirmDialog} from '../../modal.js';
import {asObject} from '../../normalize.js';
import {isTaskDetailResponse, supportsTextSelection} from './normalize.js';
import {loadProjectSuggestions} from './suggestions.js';

export function createMembershipsController(ctx) {
    return {createSection};

    function createSection(task, restoredDraft = null) {
        const {projectAddButtonId, projectFormId, projectInputId} = ctx.elements.ids;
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
            const open = ctx.drafts.project === draft;
            const deferredSuccess = open && ctx.taskDetail.renderDeferred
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
            if (ctx.drafts.project !== draft) {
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
            if (ctx.lifecycle.closed) {
                return;
            }
            if (ctx.drafts.project !== null) {
                ctx.drafts.project.input?.focus({preventScroll: true});
                return;
            }
            projectSuggest.clear();
            ctx.mutations.forgetDiscard(draft);
            draft.value = '';
            draft.selected = null;
            draft.pending = false;
            draft.completed = false;
            draft.succeeded = false;
            draft.focusControl = null;
            draft.focusSelection = null;
            draft.focusAddAfterRefresh = false;
            ctx.drafts.project = draft;
            updateAddState();
            projectInput.focus({preventScroll: true});
        }

        function cancelProjectDraft() {
            if (ctx.drafts.project !== draft || draft.pending) {
                return;
            }
            projectSuggest.clear();
            ctx.mutations.forgetDiscard(draft);
            draft.value = '';
            draft.selected = null;
            draft.completed = false;
            draft.succeeded = false;
            draft.focusControl = null;
            draft.focusSelection = null;
            draft.focusAddAfterRefresh = false;
            ctx.drafts.project = null;
            updateAddState();
            if (!ctx.lifecycle.closed && addButton.isConnected) {
                addButton.focus({preventScroll: true});
            }
        }

        const projectSuggest = ctx.registerAutoSuggest(attachAutoSuggest({
            input: projectInput,
            container: projectSuggestContainer,
            submitButton: projectSubmit,
            setTimeoutFn: ctx.setTimeoutFn,
            clearTimeoutFn: ctx.clearTimeoutFn,
            loadSuggestions: (query, options) => loadProjectSuggestions(
                query,
                options,
                excludedProjectIds,
            ),
            onInvalid: () => showMessage(ctx.message, 'Enter a valid project ID.'),
            onSubmit: async (targetProjectId, rawSuggestion) => {
                if (ctx.drafts.project !== draft || draft.pending || (draft.completed && draft.succeeded)) {
                    return false;
                }
                ctx.mutations.forgetDiscard(draft);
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
                    ctx.api.addProject(task.id ?? ctx.taskId),
                    {projectId: targetProjectId},
                    'Task added to project.',
                    'The task is already in that project.',
                    {draft},
                );
                if (ctx.drafts.project === draft && addProjectForm.isConnected) {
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
                ctx.taskDetail.flushDeferredActionRender();
                if (succeeded && !ctx.taskDetail.renderDeferred && ctx.drafts.project === draft
                    && addProjectForm.isConnected) {
                    projectSuggest.clear();
                    ctx.mutations.forgetDiscard(draft);
                    ctx.drafts.project = null;
                    draft.value = '';
                    draft.selected = null;
                    updateAddState();
                    if (draft.focusAddAfterRefresh && addButton.isConnected) {
                        addButton.focus({preventScroll: true});
                    }
                }
                // A completed request must not be cleared or submitted again
                // while another relationship mutation still owns the deferred render.
                return succeeded && !ctx.taskDetail.renderDeferred;
            },
            onSubmitError: (error) => ctx.handleError(error, 'The task could not be added to that project.'),
        }));
        draft.autoSuggest = projectSuggest;
        if (draft.selected !== null) {
            projectSuggest.restoreSelection?.(draft.selected, draft.value);
        }
        projectInput.addEventListener('input', () => {
            if (draft.pending || (ctx.taskDetail.renderDeferred && draft.completed && draft.succeeded)) {
                return;
            }
            ctx.mutations.forgetDiscard(draft);
            draft.selected = null;
            draft.value = projectInput.value;
            draft.completed = false;
            draft.succeeded = false;
        });
        projectCancel.addEventListener('click', cancelProjectDraft);
        addProjectForm.addEventListener('submit', (event) => {
            event.preventDefault();
            if (ctx.drafts.project === draft && !draft.pending && !(draft.completed && draft.succeeded)) {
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
            ctx.drafts.project = draft;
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
            const stateId = parsePositiveId(stateSelect.value);
            if (stateId === null) {
                showMessage(ctx.message, 'Choose a state.');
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
        if (ctx.lifecycle.closed || button.disabled) {
            return;
        }
        button.disabled = true;
        const projectName = membership.projectName || `Project #${membership.projectId}`;
        const taskName = task.title || `Task #${task.id ?? ctx.taskId}`;
        try {
            const dialog = createConfirmDialog({
                message: `Remove task "${taskName}" from project "${projectName}"? `
                    + `This removes the task's membership and state in ${projectName}; the task itself is not deleted.`,
                confirmLabel: 'Remove from project',
                cancelLabel: 'Keep in project',
            });
            if (!(await dialog.result) || ctx.lifecycle.closed) {
                return;
            }
            clearMessage(ctx.message);
            await changeProject(
                ctx.api.removeProject(task.id ?? ctx.taskId),
                {projectId: membership.projectId},
                'Task removed from project.',
                'A task must belong to at least one project.',
            );
        } catch (error) {
            if (!ctx.lifecycle.closed) {
                ctx.handleError(error, 'A task must belong to at least one project.');
            }
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function changeState(membership, stateId, button) {
        if (ctx.lifecycle.closed || button.disabled) {
            return;
        }
        const operation = ctx.mutations.beginMutation();
        let succeeded = false;
        button.disabled = true;
        try {
            if (!(await ctx.save.flushForMutation()) || ctx.lifecycle.closed
                || ctx.mutations.isSupersededMutation(operation)) {
                return;
            }
            const currentId = ctx.taskDetail.currentTask?.id ?? ctx.taskId;
            const data = await ctx.mutations.postMutation(
                operation,
                ctx.api.taskState(membership.projectId, currentId),
                {stateId},
            );
            if (ctx.lifecycle.closed) {
                return;
            }
            if (ctx.mutations.needsReconciliation(operation)) {
                await ctx.mutations.reconcileTask();
                return;
            }
            const responseId = asObject(data).id;
            const completeDetail = isTaskDetailResponse(data)
                && String(responseId) === String(currentId);
            if (completeDetail && ctx.mutations.hasPendingMutations()) {
                // An overlapping full response must update every action-owned
                // section, not just the membership named by this POST.
                succeeded = await ctx.mutations.applyActionTaskResponse(data, {operation});
                return;
            }
            const currentRequest = ++ctx.mutations.requestId;
            showMessage(ctx.message, 'Task state updated.', 'success');
            ctx.lifecycle.notifyChanged();
            if (ctx.mutations.needsReconciliation(operation)) {
                await ctx.mutations.reconcileTask();
                return;
            }
            if (currentRequest !== ctx.mutations.requestId) {
                return;
            }
            // The ordinary isolated transition keeps its no-GET, same-form
            // behavior; only overlapping responses need complete reconciliation.
            ctx.taskDetail.applyStateSync(currentId, membership.projectId, stateId, data);
            if (ctx.drafts.hasPendingActionDraft()) {
                ctx.taskDetail.renderTask(ctx.taskDetail.captureEditState(), currentRequest);
            }
            succeeded = true;
        } catch (error) {
            if (!ctx.lifecycle.closed && !ctx.mutations.isSupersededMutation(operation)) {
                ctx.handleError(
                    error,
                    (ctx.taskDetail.currentTask?.hiddenDependencyCount ?? 0) > 0
                        ? 'This transition is blocked by dependencies you cannot see.'
                        : 'This transition is blocked by unfinished dependencies.',
                );
            }
        } finally {
            ctx.mutations.settleMutation(operation);
            if (button.isConnected) {
                if (!succeeded) {
                    // Restore the newest persisted value so selecting the same
                    // state again emits a change and retries the transition.
                    const appliedMembership = ctx.taskDetail.currentTask?.memberships.find(
                        (entry) => String(entry.projectId) === String(membership.projectId),
                    ) ?? membership;
                    button.value = String(appliedMembership.stateId ?? '');
                }
                button.disabled = false;
            }
        }
    }

    async function changeProject(url, body, successMessage, conflictMessage, {draft = null} = {}) {
        if (ctx.lifecycle.closed) {
            return false;
        }
        const operation = ctx.mutations.beginMutation();
        try {
            if (!(await ctx.save.flushForMutation()) || ctx.lifecycle.closed
                || ctx.mutations.isSupersededMutation(operation)) {
                return false;
            }
            const data = await ctx.mutations.postMutation(operation, url, body);
            if (ctx.lifecycle.closed) {
                return false;
            }
            if (!ctx.mutations.isSupersededMutation(operation)) {
                showMessage(ctx.message, successMessage, 'success');
                ctx.lifecycle.notifyChanged();
            }
            if (draft !== null && ctx.drafts.project === draft) {
                draft.focusAddAfterRefresh = draft.focusControl !== null;
            }
            return await ctx.mutations.applyActionTaskResponse(data, {
                discardProjectDraft: draft,
                operation,
            }) !== false;
        } catch (error) {
            if (!ctx.lifecycle.closed && !ctx.mutations.isSupersededMutation(operation)) {
                ctx.handleError(error, conflictMessage);
            }
            return false;
        } finally {
            ctx.mutations.settleMutation(operation);
        }
    }
}
