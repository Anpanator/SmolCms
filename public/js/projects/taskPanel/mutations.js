/**
 * Mutation sequencing and reconciliation barrier for action-owned task panel
 * updates. A newer mutation supersedes older responses; overlapping reads join
 * one fresh-read barrier that waits for already-sent mutations to settle.
 */
import {get, postJson} from '../../api.js';
import {isTaskDetailResponse} from './normalize.js';

export function createMutationController(ctx) {
    let requestId = 0;
    let appliedDetailRequestId = 0;
    let mutationId = 0;
    let reconciliationGeneration = 0;
    let reconciliationPromise = null;
    const reconciliationDiscards = new Set();
    const pendingMutations = new Set();
    const mutationWaiters = [];

    return {
        get requestId() {
            return requestId;
        },
        set requestId(value) {
            requestId = value;
        },
        get appliedDetailRequestId() {
            return appliedDetailRequestId;
        },
        set appliedDetailRequestId(value) {
            appliedDetailRequestId = value;
        },
        hasPendingMutations,
        isReconciling,
        forgetDiscard,
        beginMutation,
        beginExternalMutation,
        settleMutation,
        isSupersededMutation,
        postMutation,
        needsReconciliation,
        reconcileTask,
        applyActionTaskResponse,
        invalidateForClose,
    };

    function hasPendingMutations() {
        return pendingMutations.size > 0;
    }

    function isReconciling() {
        return reconciliationPromise !== null;
    }

    function forgetDiscard(draft) {
        reconciliationDiscards.delete(draft);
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
            isSuperseded: () => ctx.lifecycle.closed || isSupersededMutation(operation),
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
        while (!ctx.lifecycle.closed && !ctx.signal.aborted) {
            // Start the read only after every already-sent mutation has
            // settled. A response snapshot cannot establish commit freshness.
            await waitForMutations();
            if (ctx.lifecycle.closed || ctx.signal.aborted) {
                return false;
            }
            const mutationAtStart = mutationId;
            const currentRequest = ++requestId;
            let data;
            try {
                data = await get(ctx.api.task(ctx.taskId), {signal: ctx.signal});
            } catch (error) {
                if (ctx.lifecycle.closed || ctx.signal.aborted) {
                    return false;
                }
                if (currentRequest !== requestId || mutationAtStart !== mutationId
                    || pendingMutations.size > 0) {
                    continue;
                }
                ctx.handleDetailReadError(error);
                return false;
            }
            if (ctx.lifecycle.closed || ctx.signal.aborted) {
                return false;
            }
            if (currentRequest !== requestId || mutationAtStart !== mutationId
                || pendingMutations.size > 0) {
                // A new mutation or read started during the GET. Wait for the
                // mutation and read again rather than applying a stale snapshot.
                continue;
            }
            if (!(await ctx.save.flushForMutation()) || ctx.lifecycle.closed || ctx.signal.aborted) {
                return false;
            }
            if (currentRequest !== requestId || mutationAtStart !== mutationId
                || pendingMutations.size > 0) {
                continue;
            }
            const preserved = ctx.taskDetail.captureEditState();
            if (ctx.drafts.dependency !== null && reconciliationDiscards.has(ctx.drafts.dependency)) {
                preserved.dependencyDraft = null;
                preserved.discardDependencyDraft = true;
            }
            if (ctx.drafts.project !== null && reconciliationDiscards.has(ctx.drafts.project)) {
                preserved.projectDraft = null;
                preserved.discardProjectDraft = true;
            }
            return ctx.taskDetail.applyTask(data, preserved, currentRequest);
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
        if (!(await ctx.save.flushForMutation()) || ctx.lifecycle.closed || ctx.signal.aborted) {
            return false;
        }
        if (needsReconciliation(operation, generationAtStart)) {
            // Already-sent responses join the same fresh-read barrier instead
            // of cancelling it with an older direct snapshot.
            return await reconcileTask(discardDependencyDraft, discardProjectDraft);
        }
        const preserved = ctx.taskDetail.captureEditState();
        if (discardDependencyDraft !== null && ctx.drafts.dependency === discardDependencyDraft) {
            preserved.dependencyDraft = null;
            preserved.discardDependencyDraft = true;
        }
        if (discardProjectDraft !== null && ctx.drafts.project === discardProjectDraft) {
            preserved.projectDraft = null;
            preserved.discardProjectDraft = true;
        }
        if (isTaskDetailResponse(data)) {
            // With no reconciliation needed, a direct action response advances
            // the generation so an older detail GET cannot replace it.
            const currentRequest = ++requestId;
            return ctx.taskDetail.applyTask(data, preserved, currentRequest);
        }
        return await ctx.taskDetail.loadTask(preserved, {
            operation,
            discardDraft: discardDependencyDraft,
            discardProject: discardProjectDraft,
        });
    }

    function invalidateForClose() {
        requestId++;
        pendingMutations.clear();
        mutationWaiters.splice(0).forEach((resolve) => resolve());
        reconciliationDiscards.clear();
    }
}
