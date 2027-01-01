/**
 * Content revision state, auto-save timer/queue, serialized PATCH delivery,
 * explicit flush/keepalive lifecycle, conflict resolution, and delete state
 * coordination for one task panel.
 */
import {get, request} from '../../api.js';
import {clearMessage} from '../../forms.js';
import {parsePositiveId} from '../../ids.js';
import {
    isTaskDetailResponse,
    membershipForProject,
    normalizeTaskDetail,
} from './normalize.js';
import {
    automaticSaveSchedule,
    canSaveAutomatically as canSaveAutomaticallyDecision,
    coalescePendingSave,
    isDuplicateExplicitSave,
    queuedAutomaticSaveDeadline,
    shouldPreventUnload,
    shouldQueueExplicitSave,
    shouldStartKeepaliveSave,
} from './savePolicy.js';

export function createSaveController(ctx) {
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

    // Content saves have one queue per panel. A generation identifies the
    // newest edit, while the revision is the server's optimistic-lock token.
    let editGeneration = 0;
    let currentRevision = 1;
    let dirty = false;
    let saveFailure = false;
    let conflictBlocked = false;
    let conflictBusy = false;
    let deferredContentAdvance = false;
    let deferredContentGeneration = 0;
    let deleteInProgress = false;
    let deleteSucceeded = false;
    let deleteWaiters = [];

    return {
        get editGeneration() {
            return editGeneration;
        },
        set editGeneration(value) {
            editGeneration = value;
        },
        get revision() {
            return currentRevision;
        },
        set revision(value) {
            currentRevision = value;
        },
        get dirty() {
            return dirty;
        },
        set dirty(value) {
            dirty = value;
        },
        get saveFailure() {
            return saveFailure;
        },
        set saveFailure(value) {
            saveFailure = value;
        },
        get conflictBlocked() {
            return conflictBlocked;
        },
        set conflictBlocked(value) {
            conflictBlocked = value;
        },
        get conflictBusy() {
            return conflictBusy;
        },
        get deferredContentAdvance() {
            return deferredContentAdvance;
        },
        set deferredContentAdvance(value) {
            deferredContentAdvance = value;
        },
        get deferredContentGeneration() {
            return deferredContentGeneration;
        },
        set deferredContentGeneration(value) {
            deferredContentGeneration = value;
        },
        get lifecycleId() {
            return lifecycleId;
        },
        get deleteInProgress() {
            return deleteInProgress;
        },
        resetContentState,
        markEdited,
        clearSaveTimer,
        canSaveAutomatically,
        scheduleAutomaticSave,
        requestImmediateSave,
        pumpSaveQueue,
        startContentSave,
        handleContentSaveSuccess,
        handleContentSaveError,
        notifySaveQueueIdle,
        waitForSaveQueueIdle,
        waitForDelete,
        notifyDeleteFinished,
        flush,
        performFlush,
        flushForMutation,
        invalidateContentWork,
        handleBeforeUnload,
        handlePageHide,
        overwriteWithDraft,
        loadLatestAfterDiscard,
        showConflict,
        hideConflict,
        setConflictBusy,
        attachUnloadListeners,
        detachUnloadListeners,
        finalizeForClose,
        startDelete,
        markDeleteSucceeded,
        markDeleteFailed,
    };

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
        currentRevision = parsePositiveId(revision) ?? 1;
        dirty = false;
        saveFailure = false;
        ctx.elements.closeFailureBanner.hidden = true;
        ctx.lifecycle.clearPendingDiscard();
        attemptedRevisions.clear();
        idleWaiters.splice(0).forEach((resolve) => resolve());
    }

    function markEdited(immediate) {
        if (ctx.lifecycle.closed || ctx.taskDetail.currentEditForm === null || !ctx.element.isConnected) {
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
        ctx.elements.closeFailureBanner.hidden = true;
        ctx.lifecycle.clearPendingDiscard();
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
            automaticDueAt = ctx.nowFn() + ctx.autoSaveDelayMs;
        }
        scheduleAutomaticSave();
    }

    function clearSaveTimer() {
        if (saveTimer !== null) {
            ctx.clearTimeoutFn(saveTimer);
            saveTimer = null;
        }
    }

    function canSaveAutomatically() {
        return canSaveAutomaticallyDecision({
            closed: ctx.lifecycle.closed,
            deleteInProgress,
            conflictBlocked,
            saveFailure,
            dirty,
            hasForm: ctx.taskDetail.currentEditForm !== null,
            connected: ctx.element.isConnected,
        });
    }

    function scheduleAutomaticSave() {
        if (saveTimer !== null || !canSaveAutomatically() || pendingSave?.explicit === true) {
            return;
        }
        const schedule = automaticSaveSchedule({
            automaticDueAt,
            lastAutomaticStart,
            now: ctx.nowFn(),
            autoSaveDelayMs: ctx.autoSaveDelayMs,
        });
        automaticDueAt = schedule.automaticDueAt;
        saveTimer = ctx.setTimeoutFn(() => {
            saveTimer = null;
            if (!canSaveAutomatically()) {
                return;
            }
            pendingSave = coalescePendingSave(pendingSave, false, automaticDueAt);
            pumpSaveQueue();
        }, schedule.delay);
    }

    function requestImmediateSave() {
        if (ctx.lifecycle.closed || deleteInProgress || conflictBlocked) {
            return;
        }
        saveFailure = false;
        clearSaveTimer();
        automaticDueAt = null;
        // An explicit close during an already-current request only waits for
        // that request; it must not create a duplicate trailing PATCH.
        if (isDuplicateExplicitSave({
            inFlightGeneration: inFlightSave === null ? null : inFlightSave.generation,
            editGeneration,
            pendingSave,
        })) {
            return;
        }
        if (shouldQueueExplicitSave({
            dirty,
            hasInFlight: inFlightSave !== null,
            hasPending: pendingSave !== null,
        })) {
            pendingSave = coalescePendingSave(pendingSave, true);
        }
        pumpSaveQueue();
    }

    function pumpSaveQueue() {
        if (ctx.lifecycle.closed || deleteInProgress || !ctx.element.isConnected) {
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
            const deadline = queuedAutomaticSaveDeadline({
                pendingDue: pendingSave.due,
                automaticDueAt,
                lastAutomaticStart,
                now: ctx.nowFn(),
                autoSaveDelayMs: ctx.autoSaveDelayMs,
            });
            if (!deadline.ready) {
                automaticDueAt = deadline.due;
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
        const form = ctx.taskDetail.currentEditForm;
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
            lastAutomaticStart = ctx.nowFn();
        }
        attemptedRevisions.add(entry.revision);
        inFlightSave = entry;
        entry.promise = (async () => {
            let data;
            try {
                data = await request(ctx.api.updateTask(ctx.taskId), {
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
        return !ctx.lifecycle.closed && !ctx.signal.aborted && ctx.element.isConnected
            && entry.id === saveRequestId
            && entry.lifecycle === lifecycleId
            && ctx.taskDetail.currentEditForm === entry.form;
    }

    function handleContentSaveSuccess(entry, data) {
        if (!isCurrentContentSave(entry) || entry.revision !== currentRevision) {
            return;
        }
        const returned = isTaskDetailResponse(data) ? normalizeTaskDetail(data, ctx.projectId) : null;
        const returnedRevision = returned?.revision ?? entry.revision + 1;
        if (returnedRevision < entry.revision) {
            return;
        }
        currentRevision = returnedRevision;
        if (returned !== null) {
            ctx.taskDetail.currentTask = {...ctx.taskDetail.currentTask, ...returned};
            const membership = membershipForProject(ctx.taskDetail.currentTask, ctx.projectId);
            ctx.elements.title.textContent = membership?.projectIdValue
                ? `Task ${membership.projectIdValue}`
                : 'Task';
        } else if (ctx.taskDetail.currentTask !== null) {
            ctx.taskDetail.currentTask = {
                ...ctx.taskDetail.currentTask,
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
        ctx.elements.closeFailureBanner.hidden = true;
        ctx.lifecycle.clearPendingDiscard();
        // No renderTask(), comment reload, success message, or follow-up GET:
        // the current controls, selection, scroll and composers stay untouched.
        ctx.lifecycle.notifyChanged({contentSave: true});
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
            clearMessage(ctx.message);
            showConflict();
        } else {
            // Failed automatic saves stay idle until another edit or an
            // explicit flush; there is no tight retry loop.
            saveFailure = true;
            ctx.handleError(error);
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

    function startDelete() {
        deleteInProgress = true;
        invalidateContentWork({preserveInFlight: true});
        saveFailure = true;
    }

    function markDeleteSucceeded() {
        deleteSucceeded = true;
    }

    function markDeleteFailed() {
        saveFailure = true;
    }

    function flush({discardAction = null} = {}) {
        if (ctx.lifecycle.closed) {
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
                ctx.lifecycle.offerDiscard(discardAction);
            }
            return saved;
        });
    }

    async function performFlush() {
        // An explicit flush is the retry path after a network/validation error.
        saveFailure = false;
        while (!ctx.lifecycle.closed) {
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
            if (ctx.lifecycle.closed) {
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
        if (ctx.lifecycle.closed) {
            return false;
        }
        if (!deleteInProgress && conflictBlocked && inFlightSave === null && pendingSave === null) {
            return true;
        }
        const saved = await flush();
        if (ctx.lifecycle.closed) {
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
        if (!shouldPreventUnload({
            closed: ctx.lifecycle.closed,
            dirty,
            conflictBlocked,
            inFlightSave,
            pendingSave,
        })) {
            return;
        }
        event.preventDefault();
        event.returnValue = '';
    }

    function handlePageHide() {
        if (!shouldStartKeepaliveSave({
            closed: ctx.lifecycle.closed,
            deleteInProgress,
            dirty,
            conflictBlocked,
            saveFailure,
            inFlightSave,
            pendingSave,
            currentRevision,
            attemptedRevisions,
            hasForm: ctx.taskDetail.currentEditForm !== null,
        })) {
            return;
        }
        // Capture synchronously and represent the keepalive as the panel's one
        // in-flight save. A flush during page dismissal therefore waits instead
        // of issuing a duplicate PATCH with the same revision. Browser
        // termination can still prevent the best-effort request from finishing.
        startContentSave(true, true);
    }

    function attachUnloadListeners() {
        ctx.eventTarget.addEventListener('beforeunload', handleBeforeUnload);
        ctx.eventTarget.addEventListener('pagehide', handlePageHide);
    }

    function detachUnloadListeners() {
        ctx.eventTarget.removeEventListener('beforeunload', handleBeforeUnload);
        ctx.eventTarget.removeEventListener('pagehide', handlePageHide);
    }

    function finalizeForClose() {
        lifecycleId++;
        saveRequestId++;
        clearSaveTimer();
        pendingSave = null;
        automaticDueAt = null;
        idleWaiters.splice(0).forEach((resolve) => resolve());
        detachUnloadListeners();
        deferredContentAdvance = false;
        deferredContentGeneration = 0;
    }

    function showConflict() {
        conflictBlocked = true;
        ctx.elements.conflictMessage.textContent = 'This task changed while you were editing. Your draft is still here. '
            + 'Load the latest version or overwrite it with your draft.';
        ctx.elements.conflictBanner.hidden = false;
        ctx.elements.conflictActions.hidden = false;
        ctx.elements.conflictConfirm.hidden = true;
    }

    function hideConflict() {
        conflictBlocked = false;
        ctx.elements.conflictBanner.hidden = true;
        ctx.elements.conflictActions.hidden = false;
        ctx.elements.conflictConfirm.hidden = true;
        conflictBusy = false;
        setConflictBusy(false);
    }

    function setConflictBusy(busy) {
        for (const button of [
            ctx.elements.loadLatestButton,
            ctx.elements.overwriteButton,
            ctx.elements.discardButton,
            ctx.elements.keepEditingButton,
        ]) {
            button.disabled = busy;
        }
    }

    async function overwriteWithDraft() {
        const editForm = ctx.taskDetail.currentEditForm;
        if (ctx.lifecycle.closed || ctx.signal.aborted || conflictBusy || editForm === null) {
            return;
        }
        const currentRequest = ++ctx.mutations.requestId;
        conflictBusy = true;
        setConflictBusy(true);
        clearMessage(ctx.message);
        let succeeded = false;
        let latestFetched = false;
        try {
            const data = await get(ctx.api.task(ctx.taskId), {signal: ctx.signal});
            if (ctx.lifecycle.closed || ctx.signal.aborted || currentRequest !== ctx.mutations.requestId
                || ctx.taskDetail.currentEditForm !== editForm) {
                return;
            }
            const latest = normalizeTaskDetail(data, ctx.projectId);
            currentRevision = latest.revision;
            ctx.taskDetail.currentTask = {...ctx.taskDetail.currentTask, ...latest};
            latestFetched = true;
            // Only this explicit action lifts the conflict suspension. The
            // draft still goes through the same serialized queue as every
            // other content save, including edits made during the GET.
            conflictBlocked = false;
            ctx.elements.conflictBanner.hidden = true;
            dirty = true;
            saveFailure = false;
            succeeded = await flush();
            if (!succeeded && !saveFailure) {
                showConflict();
            }
        } catch (error) {
            if (ctx.lifecycle.closed || ctx.signal.aborted
                || currentRequest !== ctx.mutations.requestId) {
                return;
            }
            if (error?.status === 409) {
                clearMessage(ctx.message);
            } else {
                ctx.handleError(error);
            }
            showConflict();
        } finally {
            conflictBusy = false;
            if (ctx.elements.conflictBanner.isConnected) {
                setConflictBusy(false);
            }
            if (!succeeded && !ctx.lifecycle.closed && currentRequest === ctx.mutations.requestId
                && (!latestFetched || !saveFailure)) {
                conflictBlocked = true;
                ctx.elements.conflictBanner.hidden = false;
            }
        }
    }

    async function loadLatestAfterDiscard() {
        if (ctx.lifecycle.closed || ctx.signal.aborted || conflictBusy) {
            return;
        }
        const currentRequest = ++ctx.mutations.requestId;
        const generation = editGeneration;
        conflictBusy = true;
        setConflictBusy(true);
        invalidateContentWork();
        clearMessage(ctx.message);
        try {
            const data = await get(ctx.api.task(ctx.taskId), {signal: ctx.signal});
            if (ctx.lifecycle.closed || ctx.signal.aborted
                || currentRequest !== ctx.mutations.requestId) {
                return;
            }
            if (generation !== editGeneration) {
                // The user confirmed discarding the old draft, not edits made
                // while the GET was pending. Keep those edits and require a new
                // explicit Load latest confirmation.
                showConflict();
                return;
            }
            ctx.taskDetail.applyTask(data);
        } catch (error) {
            if (ctx.lifecycle.closed || ctx.signal.aborted
                || currentRequest !== ctx.mutations.requestId) {
                return;
            }
            ctx.handleError(error);
            showConflict();
        } finally {
            conflictBusy = false;
            if (ctx.elements.conflictBanner.isConnected) {
                setConflictBusy(false);
            }
        }
    }
}
