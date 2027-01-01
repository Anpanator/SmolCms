/**
 * Dependencies section: current dependencies/blocked tasks, inline draft row
 * with relation selector and combobox, inverse endpoint handling, and
 * confirmed removal.
 */
import {attachAutoSuggest} from '../../autoSuggest.js';
import {el} from '../../dom.js';
import {clearMessage, showMessage} from '../../forms.js';
import {createConfirmDialog} from '../../modal.js';
import {asObject} from '../../normalize.js';
import {projectTaskHref} from '../../routes.js';
import {
    dependencyTitle,
    isTaskDetailResponse,
    supportsTextSelection,
} from './normalize.js';
import {loadTaskSuggestions} from './suggestions.js';

let nextDependencyRelationId = 1;

function createDependencyStateBadge(dependency, direction = 'dependsOn', draft = false) {
    if (draft) {
        return el('span', {
            className: 'project-task-dependency-state project-task-dependency-state--unavailable',
            attributes: {role: 'note', 'aria-label': 'Dependency state unavailable until saved'},
            children: '—',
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
        children: stateName === '' ? '—' : stateName,
    });
}

export function createDependenciesController(ctx) {
    return {createSection};

    function createSection(task, restoredDraft = null) {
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
            String(task.id ?? ctx.taskId),
            ...task.dependencies.map((dependency) => String(dependency.taskId)),
            ...task.dependents.map((dependency) => String(dependency.taskId)),
        ]);

        function updateEmptyState() {
            empty.hidden = tbody.children.length > 0;
        }

        function updateAddState() {
            const open = ctx.drafts.dependency !== null;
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
            const deferredSuccess = ctx.drafts.dependency === draft && ctx.taskDetail.renderDeferred
                && draft.completed === true && draft.succeeded === true;
            const disabled = pending || deferredSuccess;
            draft.pending = pending;
            draft.row?.setAttribute('aria-busy', String(pending));
            for (const control of [draft.relationSelect, draft.input, draft.cancelButton]) {
                if (control !== null && control !== undefined) {
                    control.disabled = disabled;
                }
            }
            updateAddState();
        }

        function removeDraftRow(draft, {focusAdd = true} = {}) {
            if (draft.autoSuggest !== null && draft.autoSuggest !== undefined) {
                draft.autoSuggest.destroy();
                ctx.unregisterAutoSuggest(draft.autoSuggest);
            }
            draft.row?.remove();
            if (ctx.drafts.dependency === draft) {
                ctx.drafts.dependency = null;
            }
            updateAddState();
            updateEmptyState();
            if (focusAdd && !ctx.lifecycle.closed && addButton.isConnected) {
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
            const projectCell = el('td', {
                className: 'project-task-dependency-project project-task-dependency-draft-project',
                attributes: {'aria-label': 'Selected Project ID: none'},
            });
            const cancelButton = el('button', {
                className: 'button button--link project-task-dependency-cancel project-task-remove-icon',
                attributes: {type: 'button', 'aria-label': 'Cancel unsaved dependency'},
                children: '−',
            });
            const dependencyForm = el('form', {
                className: 'project-task-dependency-form',
                attributes: {novalidate: 'novalidate'},
                children: [dependencySuggestContainer, cancelButton],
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
            const autoSuggest = ctx.registerAutoSuggest(attachAutoSuggest({
                input: dependencyInput,
                container: dependencySuggestContainer,
                setTimeoutFn: ctx.setTimeoutFn,
                clearTimeoutFn: ctx.clearTimeoutFn,
                loadSuggestions: (query, options) => loadTaskSuggestions(
                    query,
                    options,
                    ctx.projectId,
                    excludedTaskIds,
                ),
                onInvalid: () => showMessage(ctx.message, 'Enter a valid task ID.'),
                onSubmit: async (selectedId, rawSuggestion) => {
                    if (ctx.drafts.dependency !== draft || draft.pending
                        || (draft.completed && draft.succeeded)) {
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
                    const currentId = task.id ?? ctx.taskId;
                    const endpointId = draft.relation === 'blocks' ? selectedId : currentId;
                    const dependsOnId = draft.relation === 'blocks' ? currentId : selectedId;
                    const succeeded = await changeDependency(
                        ctx.api.addDependency(endpointId),
                        dependsOnId,
                        'Dependency added.',
                        'That dependency already exists.',
                        {refreshCurrent: true, draft},
                    );
                    if (ctx.drafts.dependency === draft && draft.row?.isConnected) {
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
                    ctx.taskDetail.flushDeferredActionRender();
                    // Do not let the combobox clear a consumed submission while
                    // another pending draft still owns the deferred render.
                    return succeeded && !ctx.taskDetail.renderDeferred;
                },
                onSubmitError: (error) => ctx.handleError(error, 'The dependency could not be added.'),
            }));
            draft.autoSuggest = autoSuggest;
            dependencyInput.addEventListener('input', () => {
                if (draft.pending
                    || (ctx.taskDetail.renderDeferred && draft.completed && draft.succeeded)) {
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
            ctx.drafts.dependency = draft;
            updateDraftProject(draft);
            updateAddState();
            updateEmptyState();
            return row;
        }

        addButton.addEventListener('click', () => {
            if (ctx.lifecycle.closed) {
                return;
            }
            if (ctx.drafts.dependency !== null) {
                ctx.drafts.dependency.input?.focus({preventScroll: true});
                return;
            }
            createDraftRow({relation: 'dependsOn', value: '', selected: null, pending: false});
            ctx.drafts.dependency.input.focus({preventScroll: true});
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
        const tooltipText = blocked ? 'Blocked' : 'Depends on';
        const tooltipId = `project-task-dependency-tooltip-${nextDependencyRelationId++}`;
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
                            className: 'project-task-dependency-relation-anchor',
                            children: [
                                el('span', {
                                    className: 'project-task-dependency-relation-icon',
                                    attributes: {
                                        tabindex: '0',
                                        role: 'img',
                                        'aria-label': relationLabel,
                                        'aria-describedby': tooltipId,
                                    },
                                    children: blocked ? '⛔' : '⏳',
                                }),
                                el('span', {
                                    className: 'project-task-tooltip',
                                    attributes: {id: tooltipId, role: 'tooltip'},
                                    children: tooltipText,
                                }),
                            ],
                        }),
                        el('span', {
                            className: 'project-task-sr-only project-task-dependency-relation-text',
                            attributes: {'aria-hidden': 'true'},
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
        if (typeof ctx.onOpenTask === 'function') {
            link.addEventListener('click', (event) => {
                if (event.defaultPrevented || event.button !== 0
                    || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                event.preventDefault();
                ctx.onOpenTask(taskReference);
            });
        }
        return link;
    }

    async function removeDependency(task, dependency, button, direction = 'dependsOn') {
        if (ctx.lifecycle.closed || button.disabled) {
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
        const taskName = task.title || `Task #${task.id ?? ctx.taskId}`;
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
            if (!(await dialog.result) || ctx.lifecycle.closed) {
                return;
            }
            clearMessage(ctx.message);
            const currentId = task.id ?? ctx.taskId;
            const endpointId = blocked ? dependency.taskId : currentId;
            const dependsOnId = blocked ? currentId : dependency.taskId;
            await changeDependency(
                ctx.api.removeDependency(endpointId),
                dependsOnId,
                'Dependency removed.',
                'The dependency could not be removed.',
                {refreshCurrent: true},
            );
        } catch (error) {
            if (!ctx.lifecycle.closed) {
                ctx.handleError(error, 'The dependency could not be removed.');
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
        if (ctx.lifecycle.closed) {
            return false;
        }
        const operation = ctx.mutations.beginMutation();
        try {
            if (!(await ctx.save.flushForMutation()) || ctx.lifecycle.closed
                || ctx.mutations.isSupersededMutation(operation)) {
                return false;
            }
            const data = await ctx.mutations.postMutation(operation, url, {dependsOnTaskId: dependencyTaskId});
            if (ctx.lifecycle.closed) {
                return false;
            }
            if (!ctx.mutations.isSupersededMutation(operation)) {
                showMessage(ctx.message, successMessage, 'success');
                ctx.lifecycle.notifyChanged();
            }
            if (refreshCurrent) {
                if (draft !== null && ctx.drafts.dependency === draft) {
                    draft.focusAddAfterRefresh = draft.focusControl !== null;
                }
                const responseId = asObject(data).id;
                const currentId = ctx.taskDetail.currentTask?.id ?? ctx.taskId;
                if (isTaskDetailResponse(data)
                    && String(responseId) === String(currentId)) {
                    // Depends On (and its removal) returns the current detail,
                    // so the established no-extra-GET refresh remains valid.
                    return await ctx.mutations.applyActionTaskResponse(data, {
                        discardDependencyDraft: draft,
                        operation,
                    }) !== false;
                }
                // A Blocks mutation returns the selected task, not the task in
                // this panel. Re-read the current task instead of applying that
                // response to the wrong detail view.
                if (ctx.mutations.needsReconciliation(operation)) {
                    return await ctx.mutations.reconcileTask(draft) !== false;
                }
                const preserved = ctx.taskDetail.captureEditState();
                if (draft !== null && ctx.drafts.dependency === draft) {
                    preserved.dependencyDraft = null;
                    preserved.discardDependencyDraft = true;
                }
                return await ctx.taskDetail.loadTask(preserved, {operation, discardDraft: draft}) !== false;
            }
            return await ctx.mutations.applyActionTaskResponse(data, {operation}) !== false;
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
