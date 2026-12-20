/**
 * Pure decisions for the task panel's auto-save timer, queue coalescing,
 * unload warning, and keepalive eligibility. Importing this module has no
 * side effects.
 */

export const TASK_AUTO_SAVE_DELAY_MS = 5000;

export function canSaveAutomatically({
    closed,
    deleteInProgress,
    conflictBlocked,
    saveFailure,
    dirty,
    hasForm,
    connected,
}) {
    return !closed && !deleteInProgress && !conflictBlocked && !saveFailure
        && dirty && hasForm && connected;
}

export function coalescePendingSave(previous, explicit, due = 0) {
    const keepExplicit = explicit || previous?.explicit === true;
    return {
        explicit: keepExplicit,
        due: keepExplicit
            ? 0
            : Math.min(previous?.due ?? Number.POSITIVE_INFINITY, due),
    };
}

/**
 * Computes the next auto-save timer deadline once an edit marks the form dirty.
 */
export function automaticSaveSchedule({
    automaticDueAt,
    lastAutomaticStart,
    now,
    autoSaveDelayMs,
}) {
    const pendingDueAt = automaticDueAt ?? now + autoSaveDelayMs;
    const intervalDue = lastAutomaticStart === null ? 0 : lastAutomaticStart + autoSaveDelayMs;
    const due = Math.max(pendingDueAt, intervalDue);
    return {
        automaticDueAt: due,
        delay: Math.max(0, due - now),
    };
}

/**
 * Decides whether an automatic queued save becomes ready now or must wait
 * until its throttled deadline.
 */
export function queuedAutomaticSaveDeadline({
    pendingDue,
    automaticDueAt,
    lastAutomaticStart,
    now,
    autoSaveDelayMs,
}) {
    const intervalDue = lastAutomaticStart === null ? 0 : lastAutomaticStart + autoSaveDelayMs;
    const due = Math.max(pendingDue, automaticDueAt ?? 0, intervalDue, now);
    return {due, ready: due <= now};
}

/**
 * An explicit flush joins an already-current in-flight request instead of
 * scheduling a duplicate trailing PATCH for the same revision.
 */
export function isDuplicateExplicitSave({
    inFlightGeneration,
    editGeneration,
    pendingSave,
}) {
    return inFlightGeneration !== null
        && inFlightGeneration === editGeneration
        && pendingSave === null;
}

export function shouldQueueExplicitSave({dirty, hasInFlight, hasPending}) {
    return dirty || hasInFlight || hasPending;
}

export function shouldPreventUnload({
    closed,
    dirty,
    conflictBlocked,
    inFlightSave,
    pendingSave,
}) {
    if (closed) {
        return false;
    }
    return Boolean(dirty || conflictBlocked || inFlightSave || pendingSave);
}

export function shouldStartKeepaliveSave({
    closed,
    deleteInProgress,
    dirty,
    conflictBlocked,
    saveFailure,
    inFlightSave,
    pendingSave,
    currentRevision,
    attemptedRevisions,
    hasForm,
}) {
    return !closed
        && !deleteInProgress
        && dirty
        && !conflictBlocked
        && !saveFailure
        && inFlightSave === null
        && pendingSave === null
        && !attemptedRevisions.has(currentRevision)
        && hasForm;
}
