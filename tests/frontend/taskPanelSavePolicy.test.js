import {assertDeepEqual, assertEqual, assertFalse, assertTrue} from './assert.js';
import {
    automaticSaveSchedule,
    canSaveAutomatically,
    coalescePendingSave,
    isDuplicateExplicitSave,
    queuedAutomaticSaveDeadline,
    shouldPreventUnload,
    shouldQueueExplicitSave,
    shouldStartKeepaliveSave,
    TASK_AUTO_SAVE_DELAY_MS,
} from '../../public/js/projects/taskPanel/savePolicy.js';

export function testAutoSaveDelayConstantRemainsFiveSeconds() {
    assertEqual(TASK_AUTO_SAVE_DELAY_MS, 5000);
}

export function testCanSaveAutomaticallyRequiresEveryEligibilityFlag() {
    const eligible = {
        closed: false,
        deleteInProgress: false,
        conflictBlocked: false,
        saveFailure: false,
        dirty: true,
        hasForm: true,
        connected: true,
    };
    assertTrue(canSaveAutomatically(eligible));
    for (const [key, value] of Object.entries({
        closed: true,
        deleteInProgress: true,
        conflictBlocked: true,
        saveFailure: true,
        dirty: false,
        hasForm: false,
        connected: false,
    })) {
        assertFalse(
            canSaveAutomatically({...eligible, [key]: value}),
            `${key} should make automatic saving ineligible`,
        );
    }
}

export function testPendingSaveCoalescingKeepsExplicitPriorityAndEarliestDue() {
    assertDeepEqual(coalescePendingSave(null, false, 2000), {explicit: false, due: 2000});
    assertDeepEqual(coalescePendingSave(null, false), {explicit: false, due: 0});
    assertDeepEqual(
        coalescePendingSave({explicit: false, due: 4000}, false, 2000),
        {explicit: false, due: 2000},
    );
    assertDeepEqual(
        coalescePendingSave({explicit: false, due: 2000}, false, 4000),
        {explicit: false, due: 2000},
    );
    assertDeepEqual(
        coalescePendingSave({explicit: false, due: 4000}, true, 2000),
        {explicit: true, due: 0},
    );
    assertDeepEqual(
        coalescePendingSave({explicit: true, due: 0}, false, 5000),
        {explicit: true, due: 0},
    );
}

export function testAutomaticSaveScheduleRespectsFirstDueAndStartInterval() {
    assertDeepEqual(automaticSaveSchedule({
        automaticDueAt: null,
        lastAutomaticStart: null,
        now: 1000,
        autoSaveDelayMs: 5000,
    }), {automaticDueAt: 6000, delay: 5000});
    assertDeepEqual(automaticSaveSchedule({
        automaticDueAt: 3000,
        lastAutomaticStart: null,
        now: 1000,
        autoSaveDelayMs: 5000,
    }), {automaticDueAt: 3000, delay: 2000});
    assertDeepEqual(automaticSaveSchedule({
        automaticDueAt: 6000,
        lastAutomaticStart: 2000,
        now: 3000,
        autoSaveDelayMs: 5000,
    }), {automaticDueAt: 7000, delay: 4000});
    assertDeepEqual(automaticSaveSchedule({
        automaticDueAt: 1000,
        lastAutomaticStart: null,
        now: 2000,
        autoSaveDelayMs: 5000,
    }), {automaticDueAt: 1000, delay: 0});
}

export function testQueuedAutomaticSaveDeadlineWaitsUntilDue() {
    assertDeepEqual(queuedAutomaticSaveDeadline({
        pendingDue: 1000,
        automaticDueAt: null,
        lastAutomaticStart: null,
        now: 1000,
        autoSaveDelayMs: 5000,
    }), {due: 1000, ready: true});
    assertDeepEqual(queuedAutomaticSaveDeadline({
        pendingDue: 1000,
        automaticDueAt: null,
        lastAutomaticStart: null,
        now: 999,
        autoSaveDelayMs: 5000,
    }), {due: 1000, ready: false});
    assertDeepEqual(queuedAutomaticSaveDeadline({
        pendingDue: 500,
        automaticDueAt: 3000,
        lastAutomaticStart: null,
        now: 1000,
        autoSaveDelayMs: 5000,
    }), {due: 3000, ready: false});
    assertDeepEqual(queuedAutomaticSaveDeadline({
        pendingDue: 1000,
        automaticDueAt: 2000,
        lastAutomaticStart: 1000,
        now: 2000,
        autoSaveDelayMs: 5000,
    }), {due: 6000, ready: false});
    assertDeepEqual(queuedAutomaticSaveDeadline({
        pendingDue: 5000,
        automaticDueAt: 1000,
        lastAutomaticStart: null,
        now: 7000,
        autoSaveDelayMs: 5000,
    }), {due: 7000, ready: true});
}

export function testExplicitSaveDecisionAvoidsDuplicateInFlightPatch() {
    assertTrue(isDuplicateExplicitSave({
        inFlightGeneration: 3,
        editGeneration: 3,
        pendingSave: null,
    }));
    assertFalse(isDuplicateExplicitSave({
        inFlightGeneration: 3,
        editGeneration: 3,
        pendingSave: {explicit: false, due: 1000},
    }));
    assertFalse(isDuplicateExplicitSave({
        inFlightGeneration: 2,
        editGeneration: 3,
        pendingSave: null,
    }));
    assertFalse(isDuplicateExplicitSave({
        inFlightGeneration: null,
        editGeneration: 3,
        pendingSave: null,
    }));
    assertTrue(shouldQueueExplicitSave({dirty: true, hasInFlight: false, hasPending: false}));
    assertTrue(shouldQueueExplicitSave({dirty: false, hasInFlight: true, hasPending: false}));
    assertTrue(shouldQueueExplicitSave({dirty: false, hasInFlight: false, hasPending: true}));
    assertFalse(shouldQueueExplicitSave({dirty: false, hasInFlight: false, hasPending: false}));
}

export function testUnloadWarningCoversDirtyConflictAndPendingSaves() {
    const clean = {
        closed: false,
        dirty: false,
        conflictBlocked: false,
        inFlightSave: null,
        pendingSave: null,
    };
    assertFalse(shouldPreventUnload(clean));
    assertFalse(shouldPreventUnload({...clean, closed: true, dirty: true}));
    assertTrue(shouldPreventUnload({...clean, dirty: true}));
    assertTrue(shouldPreventUnload({...clean, conflictBlocked: true}));
    assertTrue(shouldPreventUnload({...clean, inFlightSave: {id: 1}}));
    assertTrue(shouldPreventUnload({...clean, pendingSave: {explicit: false}}));
}

export function testKeepaliveRequiresLatestIdleDirtyFormWithoutConflict() {
    const eligible = {
        closed: false,
        deleteInProgress: false,
        dirty: true,
        conflictBlocked: false,
        saveFailure: false,
        inFlightSave: null,
        pendingSave: null,
        currentRevision: 4,
        attemptedRevisions: new Set([1, 2]),
        hasForm: true,
    };
    assertTrue(shouldStartKeepaliveSave(eligible));
    assertFalse(shouldStartKeepaliveSave({...eligible, currentRevision: 2}));
    assertTrue(shouldStartKeepaliveSave({
        ...eligible,
        currentRevision: 3,
        attemptedRevisions: new Set([1, 2]),
    }));
    for (const [key, value] of Object.entries({
        closed: true,
        deleteInProgress: true,
        dirty: false,
        conflictBlocked: true,
        saveFailure: true,
        inFlightSave: {id: 1},
        pendingSave: {explicit: true},
        hasForm: false,
    })) {
        assertFalse(
            shouldStartKeepaliveSave({...eligible, [key]: value}),
            `${key} should block keepalive capture`,
        );
    }
}
