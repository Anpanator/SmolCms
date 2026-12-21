/**
 * Detail read application, action-owned rendering, deferred render flushing,
 * view/draft capture, and state-sync display updates for one task panel.
 */
import {get} from '../../api.js';
import {createEditForm} from './editForm.js';
import {resizeDescription} from './fieldControls.js';
import {membershipForProject, normalizeTaskDetail} from './normalize.js';

export function createTaskDetailController(ctx) {
    let currentTask = null;
    let currentEditForm = null;
    let renderDeferred = false;
    let deferredRenderState = null;

    return {
        get currentTask() {
            return currentTask;
        },
        set currentTask(task) {
            currentTask = task;
        },
        get currentEditForm() {
            return currentEditForm;
        },
        set currentEditForm(form) {
            currentEditForm = form;
        },
        get renderDeferred() {
            return renderDeferred;
        },
        captureEditState,
        applyTask,
        renderTask,
        loadTask,
        flushDeferredActionRender,
        syncState,
        applyStateSync,
        resetForClose,
    };

    function resetForClose() {
        renderDeferred = false;
        deferredRenderState = null;
    }

    function captureEditState() {
        return {
            draft: currentEditForm?.captureDraft() ?? null,
            conflictVisible: !ctx.elements.conflictBanner.hidden,
            dependencyDraft: ctx.drafts.captureDependency(),
            projectDraft: ctx.drafts.captureProject(),
        };
    }

    async function loadTask(preserved = null, {operation = null, discardDraft = null, discardProject = null} = {}) {
        if (ctx.lifecycle.closed) {
            return false;
        }
        const currentRequest = ++ctx.mutations.requestId;
        const keepState = preserved !== null && typeof preserved === 'object';
        const discardDependencyDraft = keepState && preserved.discardDependencyDraft === true;
        const discardProjectDraft = keepState && preserved.discardProjectDraft === true;
        const supersededReadResult = () => ctx.mutations.appliedDetailRequestId > currentRequest
            && (operation !== null || (keepState && (discardDependencyDraft || discardProjectDraft)));
        const finishSupersededRead = async (failed = false) => {
            if (currentTask === null && !keepState) {
                // An entry-time mutation can invalidate the initial read before
                // any form exists. Returning false here would leave the panel
                // permanently at Loading, so always replace that first read.
                return await ctx.mutations.reconcileTask(discardDraft, discardProject);
            }
            if (ctx.mutations.needsReconciliation(operation)
                && ctx.mutations.appliedDetailRequestId <= currentRequest) {
                // Failed mutations and partial syncs do not replace a successful
                // action's refresh with a complete, fresh detail read.
                return await ctx.mutations.reconcileTask(discardDraft, discardProject);
            }
            return failed ? false : supersededReadResult();
        };
        const isStale = () => ctx.lifecycle.closed || ctx.signal.aborted;
        if (!keepState) {
            ctx.save.hideConflict();
            ctx.showStatus('Loading task…');
        }
        try {
            const data = await get(ctx.api.task(ctx.taskId), {signal: ctx.signal});
            if (isStale() || !ctx.element.isConnected) {
                return false;
            }
            if (currentRequest !== ctx.mutations.requestId) {
                return await finishSupersededRead();
            }
            if (keepState) {
                // The action fallback started with an older snapshot. Drain and
                // recapture edits made while its GET was pending before rendering.
                if (!(await ctx.save.flushForMutation()) || isStale() || !ctx.element.isConnected) {
                    return false;
                }
                if (currentRequest !== ctx.mutations.requestId) {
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
            if (ctx.mutations.needsReconciliation(operation)) {
                return await finishSupersededRead();
            }
            return applyTask(data, keepState ? preserved : null, currentRequest);
        } catch (error) {
            if (isStale() || !ctx.element.isConnected) {
                return false;
            }
            if (currentRequest !== ctx.mutations.requestId) {
                return await finishSupersededRead(true);
            }
            ctx.handleDetailReadError(error);
            return false;
        }
    }

    function applyTask(data, preserved = null, operationId = ctx.mutations.requestId) {
        if (ctx.lifecycle.closed || ctx.signal.aborted || operationId !== ctx.mutations.requestId) {
            return false;
        }
        const keepState = preserved !== null && typeof preserved === 'object';
        const previousTask = currentTask;
        const normalized = normalizeTaskDetail(data, ctx.projectId);
        let conflictWithNewerRevision = false;
        if (!keepState) {
            ctx.save.resetContentState(normalized.revision);
        } else if (normalized.revision > ctx.save.revision) {
            if (!ctx.save.dirty && !ctx.save.conflictBlocked) {
                // A clean form can advance only together with its content.
                // Keep action-owned sections and view state, but render the new
                // core values instead of pairing an old draft with a new token.
                ctx.save.revision = normalized.revision;
                preserved = {...preserved, draft: null};
                if (ctx.drafts.hasPendingActionDraft()) {
                    // The old controls remain visible until the pending draft is
                    // finished. Any edit to those stale controls must conflict
                    // rather than write them under the advanced revision.
                    ctx.save.deferredContentAdvance = true;
                    ctx.save.deferredContentGeneration = ctx.save.editGeneration;
                }
            } else {
                conflictWithNewerRevision = true;
            }
        } else if (!ctx.save.dirty && !ctx.save.conflictBlocked) {
            ctx.save.revision = Math.max(ctx.save.revision, normalized.revision);
        }
        if (keepState && previousTask !== null
            && (normalized.revision < ctx.save.revision || conflictWithNewerRevision)) {
            // Membership/dependency responses do not bump revisions. If a
            // content save finished while one was in flight, retain the newer
            // content metadata but still apply the action's section changes.
            normalized.revision = ctx.save.revision;
            normalized.title = previousTask.title;
            normalized.description = previousTask.description;
            normalized.priority = previousTask.priority;
            normalized.fieldValues = previousTask.fieldValues;
        }
        currentTask = normalized;
        ctx.mutations.appliedDetailRequestId = operationId;
        const membership = membershipForProject(currentTask, ctx.projectId);
        ctx.elements.title.textContent = membership?.projectIdValue
            ? `Task ${membership.projectIdValue}`
            : 'Task';
        renderTask(preserved, operationId);
        if (conflictWithNewerRevision) {
            ctx.save.showConflict();
        }
        return true;
    }

    function renderTask(preserved = null, operationId = ctx.mutations.requestId) {
        const task = currentTask;
        if (task === null || ctx.signal.aborted || operationId !== ctx.mutations.requestId) {
            return;
        }
        if (ctx.drafts.hasPendingActionDraft()) {
            // Do not replace a disabled draft out from under its own mutation.
            // The submission callback renders the newest captured state once
            // every overlapping request/refresh has finished. An older operation
            // must never replace a newer deferred snapshot.
            renderDeferred = true;
            if (deferredRenderState === null || operationId >= deferredRenderState.operationId) {
                deferredRenderState = {
                    operationId,
                    preserved,
                    generation: ctx.save.editGeneration,
                    revision: ctx.save.revision,
                    dirty: ctx.save.dirty,
                    conflictBlocked: ctx.save.conflictBlocked,
                };
            }
            return;
        }
        const keepState = preserved !== null && typeof preserved === 'object';
        const viewState = keepState ? ctx.lifecycle.captureViewState() : null;
        const draft = keepState ? preserved.draft : null;
        const restoredDependencyDraft = keepState
            ? (Object.prototype.hasOwnProperty.call(preserved, 'dependencyDraft')
                ? preserved.dependencyDraft
                : ctx.drafts.captureDependency())
            : null;
        const restoredProjectDraft = keepState
            ? (Object.prototype.hasOwnProperty.call(preserved, 'projectDraft')
                ? preserved.projectDraft
                : ctx.drafts.captureProject())
            : null;
        // The old controls and their comboboxes are replaced together. The
        // serialized draft data is restored by the section factories.
        ctx.drafts.dependency = null;
        ctx.drafts.project = null;
        ctx.destroyAutoSuggests();
        const editForm = createEditForm({
            task,
            draft,
            projectId: ctx.projectId,
            getRevision: () => ctx.save.revision,
            markEdited: (immediate) => ctx.save.markEdited(immediate),
        });
        currentEditForm = editForm;
        if (!keepState || !preserved.conflictVisible) {
            ctx.save.hideConflict();
        } else {
            ctx.elements.conflictBanner.hidden = false;
        }
        const commentsSection = keepState
            ? ctx.elements.body.querySelector('.project-task-comment-section') ?? ctx.comments.createSection()
            : ctx.comments.createSection();
        const commentsWereRendered = commentsSection.isConnected;
        ctx.elements.body.replaceChildren(
            editForm.element,
            ctx.memberships.createSection(task, restoredProjectDraft),
            ctx.dependencies.createSection(task, restoredDependencyDraft),
            editForm.titleElement,
            editForm.descriptionElement,
            commentsSection,
        );
        resizeDescription(editForm.descriptionControl);
        if (!commentsWereRendered) {
            void ctx.comments.load();
        }
        if (viewState !== null) {
            ctx.lifecycle.restoreViewState(viewState);
        }
    }

    function flushDeferredActionRender() {
        if (!renderDeferred || ctx.lifecycle.closed || ctx.drafts.hasPendingActionDraft()) {
            return false;
        }
        renderDeferred = false;
        const deferred = deferredRenderState;
        deferredRenderState = null;
        const latestEditState = captureEditState();
        const hadDeferredContentAdvance = ctx.save.deferredContentAdvance;
        const contentAdvancedWithoutEdits = hadDeferredContentAdvance
            && ctx.save.deferredContentGeneration === ctx.save.editGeneration;
        ctx.save.deferredContentAdvance = false;
        if (hadDeferredContentAdvance && !contentAdvancedWithoutEdits && !ctx.save.conflictBlocked) {
            ctx.save.showConflict();
        }
        const useDeferred = deferred !== null
            && deferred.operationId === ctx.mutations.requestId
            && deferred.preserved !== null
            && typeof deferred.preserved === 'object'
            && deferred.generation === ctx.save.editGeneration
            && deferred.conflictBlocked === ctx.save.conflictBlocked
            && (deferred.preserved.draft === null
                || (deferred.revision === ctx.save.revision && deferred.dirty === ctx.save.dirty));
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
        const dependencyDraft = ctx.drafts.dependency;
        const projectDraft = ctx.drafts.project;
        if (dependencyDraft?.completed === true && dependencyDraft.succeeded === true) {
            preserved.dependencyDraft = null;
        }
        if (projectDraft?.completed === true && projectDraft.succeeded === true) {
            preserved.projectDraft = null;
        }
        renderTask(preserved);
        return true;
    }

    function syncState(taskIdToSync, projectIdToSync, stateId, responseData = null, externalMutation = null) {
        if (ctx.lifecycle.closed || currentTask === null || String(currentTask.id) !== String(taskIdToSync)) {
            return;
        }
        const operation = externalMutation?.operation ?? null;
        // Response processing invalidates reads that began while the external
        // POST and board refreshes were pending, without assigning a new action
        // ID. A panel opened during the drag has no token; its complete read is
        // reconciled without cancelling any action that started in that panel.
        ctx.mutations.requestId++;
        if (operation === null || ctx.mutations.isSupersededMutation(operation)) {
            void ctx.mutations.reconcileTask();
            return;
        }
        const reconcile = ctx.mutations.needsReconciliation(operation);
        applyStateSync(taskIdToSync, projectIdToSync, stateId, responseData);
        if (reconcile && !ctx.mutations.isReconciling()) {
            void ctx.mutations.reconcileTask();
        }
    }

    function applyStateSync(taskIdToSync, projectIdToSync, stateId, responseData = null) {
        if (ctx.lifecycle.closed || currentTask === null || String(currentTask.id) !== String(taskIdToSync)) {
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
            const updatedTask = normalizeTaskDetail(responseData, ctx.projectId);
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

        for (const row of ctx.element.querySelectorAll('.project-task-membership')) {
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
}
