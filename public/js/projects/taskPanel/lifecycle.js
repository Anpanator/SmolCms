/**
 * Task panel lifecycle: close/keep-open/cancel, confirmed discard flow,
 * change notification, and view-state capture/restoration.
 */
import {createConfirmDialog} from '../../modal.js';
import {supportsTextSelection} from './normalize.js';

export function createLifecycleController(ctx) {
    let closed = false;
    let closeGeneration = 0;
    let pendingDiscardAction = null;
    let pendingDiscardNotify = true;
    let closeDiscardBusy = false;

    return {
        get closed() {
            return closed;
        },
        clearPendingDiscard,
        close,
        keepOpen,
        cancel,
        finalizeClose,
        confirmDiscardChanges,
        offerDiscard,
        captureViewState,
        restoreViewState,
        focusSelector,
        notifyChanged,
    };

    async function close({notify = true, discardAction = null} = {}) {
        if (closed) {
            return true;
        }
        ctx.actions.close();
        const generation = ++closeGeneration;
        const saved = await ctx.save.flush();
        if (closed) {
            // Successful deletion can finalize the panel while this flush is
            // waiting. Teardown already completed; view operation IDs still
            // prevent an older caller from continuing after a newer action.
            return true;
        }
        if (generation !== closeGeneration) {
            return false;
        }
        if (!saved) {
            offerDiscard(discardAction, notify);
            return false;
        }
        finalizeClose(notify);
        return true;
    }

    function keepOpen() {
        if (closed) {
            return false;
        }
        ctx.actions.close();
        // A newer selection of the same task/row cancels only teardown. The
        // shared flush may finish and clean the form, but must not close it.
        closeGeneration++;
        pendingDiscardAction = null;
        ctx.elements.closeFailureBanner.hidden = true;
        return true;
    }

    function cancel() {
        finalizeClose(false);
    }

    function finalizeClose(notify) {
        if (closed) {
            return;
        }
        closeGeneration++;
        closed = true;
        ctx.abortReads();
        ctx.actions.close();
        ctx.save.notifyDeleteFinished();
        ctx.save.finalizeForClose();
        ctx.mutations.invalidateForClose();
        ctx.comments.invalidateForClose();
        ctx.drafts.clear();
        ctx.taskDetail.resetForClose();
        ctx.destroyAutoSuggests();
        ctx.element.remove();
        try {
            if (notify) {
                ctx.onClose();
            }
        } finally {
            ctx.onTeardown();
        }
    }

    async function confirmDiscardChanges() {
        if (closed || closeDiscardBusy) {
            return;
        }
        const button = ctx.elements.closeDiscardButton;
        closeDiscardBusy = true;
        button.disabled = true;
        try {
            const dialog = createConfirmDialog({
                message: 'Discard the unsaved task changes? This cannot be undone.',
                confirmLabel: 'Discard changes',
                cancelLabel: 'Keep editing',
            });
            if (!(await dialog.result) || closed) {
                return;
            }
            const action = pendingDiscardAction;
            const notify = pendingDiscardNotify;
            pendingDiscardAction = null;
            ctx.elements.closeFailureBanner.hidden = true;
            finalizeClose(notify);
            if (typeof action === 'function') {
                await action();
            }
        } finally {
            closeDiscardBusy = false;
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    function offerDiscard(action = null, notify = false) {
        if (closed) {
            return;
        }
        pendingDiscardAction = action;
        pendingDiscardNotify = notify;
        ctx.elements.closeFailureBanner.hidden = false;
    }

    function clearPendingDiscard() {
        pendingDiscardAction = null;
    }

    function captureViewState() {
        const documentedActive = document.activeElement;
        const active = documentedActive instanceof HTMLElement && ctx.element.contains(documentedActive)
            ? documentedActive
            : null;
        const selection = active !== null && supportsTextSelection(active)
            ? {
                start: active.selectionStart,
                end: active.selectionEnd,
                direction: active.selectionDirection,
            }
            : null;
        const projectDraft = ctx.drafts.project;
        const dependencyDraft = ctx.drafts.dependency;
        const restoreProjectAdd = projectDraft?.focusAddAfterRefresh === true
            && (active === null || (projectDraft.form?.contains(active) ?? false));
        const restoreDependencyAdd = !restoreProjectAdd && dependencyDraft?.focusAddAfterRefresh === true
            && (active === null || (dependencyDraft.row?.contains(active) ?? false));
        return {
            panelScroll: ctx.element.scrollTop,
            pageX: window.scrollX,
            pageY: window.scrollY,
            boardScroll: ctx.element.closest('.project-board-layout')
                ?.querySelector('.project-board-columns')?.scrollLeft ?? null,
            active,
            activeSelector: restoreProjectAdd
                ? '.project-task-project-add'
                : (restoreDependencyAdd
                    ? '.project-task-dependency-add'
                    : (active === null ? null : focusSelector(active))),
            selection,
        };
    }

    function focusSelector(active) {
        if (active.id !== '') {
            return `#${CSS.escape(active.id)}`;
        }
        const name = active.getAttribute('name');
        const form = active.closest('form');
        if (name !== null && form !== null) {
            const formClass = [...form.classList].find((entry) => entry.startsWith('project-task-'));
            const formSelector = formClass === undefined ? 'form' : `form.${CSS.escape(formClass)}`;
            return `${formSelector} [name="${CSS.escape(name)}"]`;
        }
        const controlClass = [...active.classList].find((entry) => entry.startsWith('project-task-'));
        if (controlClass === undefined) {
            return null;
        }
        const row = active.closest('[data-project-id], [data-task-id], [data-field-id]');
        if (row !== null) {
            const attribute = ['data-project-id', 'data-task-id', 'data-field-id']
                .find((entry) => row.hasAttribute(entry));
            if (attribute !== undefined) {
                const rowSelector = `${row.tagName.toLowerCase()}[${attribute}="${CSS.escape(row.getAttribute(attribute))}"]`;
                return row === active
                    ? `${rowSelector}.${CSS.escape(controlClass)}`
                    : `${rowSelector} .${CSS.escape(controlClass)}`;
            }
        }
        return `.${CSS.escape(controlClass)}`;
    }

    function restoreViewState(state) {
        ctx.element.scrollTop = state.panelScroll;
        const boardColumns = ctx.element.closest('.project-board-layout')
            ?.querySelector('.project-board-columns');
        if (boardColumns !== null && boardColumns !== undefined && state.boardScroll !== null) {
            boardColumns.scrollLeft = state.boardScroll;
        }
        window.scrollTo(state.pageX, state.pageY);
        const target = state.active?.isConnected
            ? state.active
            : state.activeSelector === null
                ? null
                : ctx.element.querySelector(state.activeSelector);
        if (target instanceof HTMLElement) {
            target.focus({preventScroll: true});
            if (state.selection !== null && supportsTextSelection(target)) {
                target.setSelectionRange(
                    state.selection.start,
                    state.selection.end,
                    state.selection.direction,
                );
            }
        }
        ctx.element.scrollTop = state.panelScroll;
    }

    function notifyChanged(details = null) {
        const viewState = captureViewState();
        const generation = ctx.save.editGeneration;
        const lifecycle = ctx.save.lifecycleId;
        const restore = () => {
            if (!closed && generation === ctx.save.editGeneration && lifecycle === ctx.save.lifecycleId) {
                restoreViewState(viewState);
            }
        };
        let result;
        try {
            result = details === null ? ctx.onChanged() : ctx.onChanged(details);
        } finally {
            restore();
        }
        if (result !== null && typeof result?.then === 'function') {
            // The board preserves its own state at the actual render. Never
            // reapply this older snapshot after a delayed refresh: the user may
            // have typed, moved focus, scrolled, or closed the panel meanwhile.
            void Promise.resolve(result).then(() => {}, () => {});
        }
    }
}
