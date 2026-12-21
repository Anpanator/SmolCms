/**
 * Runtime wiring for one task panel: shared panel context, explicit state
 * controllers, static listener binding, and the public panel API.
 */
import {isAbortError} from '../../api.js';
import {el} from '../../dom.js';
import {messageForStatus, showMessage} from '../../forms.js';
import {createActionsMenuController} from './actionsMenu.js';
import {createCommentsController} from './comments.js';
import {createDependenciesController} from './dependencies.js';
import {createDraftStore} from './drafts.js';
import {createLifecycleController} from './lifecycle.js';
import {createMembershipsController} from './memberships.js';
import {createMutationController} from './mutations.js';
import {createSaveController} from './saveController.js';
import {TASK_AUTO_SAVE_DELAY_MS} from './savePolicy.js';
import {createTaskDetailController} from './taskDetail.js';

export function createTaskPanelRuntime({options, elements, api}) {
    const {
        taskId = null,
        projectId = null,
        onOpenTask = null,
        onClose = () => {},
        onTeardown = () => {},
        onChanged = () => {},
        onDeleteStart = () => {},
        autoSaveDelayMs = TASK_AUTO_SAVE_DELAY_MS,
        setTimeoutFn = (callback, delay) => window.setTimeout(callback, delay),
        clearTimeoutFn = (timerId) => window.clearTimeout(timerId),
        nowFn = () => Date.now(),
        eventTarget = window,
        signal: externalSignal = null,
    } = options;

    const readController = new AbortController();
    let detachExternalSignal = () => {};
    const abortReads = () => {
        detachExternalSignal();
        detachExternalSignal = () => {};
        if (!readController.signal.aborted) {
            readController.abort();
        }
    };
    const autoSuggestInstances = new Set();
    const ctx = {
        taskId,
        projectId,
        signal: readController.signal,
        abortReads,
        onOpenTask,
        onClose,
        onTeardown,
        onChanged,
        onDeleteStart,
        autoSaveDelayMs,
        setTimeoutFn,
        clearTimeoutFn,
        nowFn,
        eventTarget,
        api,
        elements,
        element: elements.element,
        body: elements.body,
        message: elements.message,
        registerAutoSuggest(autoSuggest) {
            autoSuggestInstances.add(autoSuggest);
            return autoSuggest;
        },
        unregisterAutoSuggest(autoSuggest) {
            autoSuggestInstances.delete(autoSuggest);
        },
        destroyAutoSuggests() {
            for (const autoSuggest of autoSuggestInstances) {
                autoSuggest.destroy();
            }
            autoSuggestInstances.clear();
        },
        handleError(error, conflictMessage = 'This change conflicts with the task\u2019s current state.') {
            if (ctx.lifecycle.closed || ctx.signal.aborted || isAbortError(error)) {
                return false;
            }
            showMessage(elements.message, messageForStatus(error?.status ?? 0, conflictMessage));
            return true;
        },
        showStatus(text) {
            elements.body.replaceChildren(el('p', {className: 'project-task-status', children: text}));
        },
        handleDetailReadError(error) {
            if (ctx.lifecycle.closed || ctx.signal.aborted || isAbortError(error)) {
                return false;
            }
            const handled = ctx.handleError(error);
            // Reconciliation can take over after loadTask() displayed a loading
            // read. Terminal rendering belongs to that visible read state, not to
            // whichever function happened to start the request.
            if (handled && elements.body.querySelector('.project-task-status') !== null) {
                ctx.showStatus('Could not load this task.');
            }
            return handled;
        },
    };

    ctx.drafts = createDraftStore();
    ctx.lifecycle = createLifecycleController(ctx);
    ctx.save = createSaveController(ctx);
    ctx.mutations = createMutationController(ctx);
    ctx.taskDetail = createTaskDetailController(ctx);
    ctx.comments = createCommentsController(ctx);
    ctx.memberships = createMembershipsController(ctx);
    ctx.dependencies = createDependenciesController(ctx);
    ctx.actions = createActionsMenuController(ctx);

    ctx.actions.bind();
    elements.closeButton.addEventListener('click', () => void ctx.lifecycle.close());
    elements.loadLatestButton.addEventListener('click', () => {
        if (ctx.save.conflictBusy) {
            return;
        }
        elements.conflictActions.hidden = true;
        elements.conflictConfirm.hidden = false;
        elements.discardButton.focus();
    });
    elements.keepEditingButton.addEventListener('click', () => {
        if (ctx.save.conflictBusy) {
            return;
        }
        elements.conflictConfirm.hidden = true;
        elements.conflictActions.hidden = false;
        elements.loadLatestButton.focus();
    });
    elements.overwriteButton.addEventListener('click', () => void ctx.save.overwriteWithDraft());
    elements.discardButton.addEventListener('click', () => void ctx.save.loadLatestAfterDiscard());
    elements.keepPanelButton.addEventListener('click', () => {
        ctx.lifecycle.clearPendingDiscard();
        elements.closeFailureBanner.hidden = true;
    });
    elements.closeDiscardButton.addEventListener('click', () => void ctx.lifecycle.confirmDiscardChanges());
    ctx.save.attachUnloadListeners();
    if (externalSignal !== null && externalSignal !== undefined) {
        const onExternalAbort = () => {
            ctx.abortReads();
            ctx.lifecycle.cancel();
        };
        if (externalSignal.aborted) {
            onExternalAbort();
        } else {
            externalSignal.addEventListener('abort', onExternalAbort, {once: true});
            detachExternalSignal = () => externalSignal.removeEventListener('abort', onExternalAbort);
        }
    }
    void ctx.taskDetail.loadTask();

    return {
        element: elements.element,
        close: ctx.lifecycle.close,
        keepOpen: ctx.lifecycle.keepOpen,
        cancel: ctx.lifecycle.cancel,
        flush: ctx.save.flush,
        flushForMutation: ctx.save.flushForMutation,
        reload: ctx.taskDetail.loadTask,
        syncState: ctx.taskDetail.syncState,
        beginExternalMutation: ctx.mutations.beginExternalMutation,
    };
}
