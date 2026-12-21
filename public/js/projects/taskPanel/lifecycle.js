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

    function contentEditableNodePath(surface, node) {
        if (node === surface) {
            return [];
        }
        const path = [];
        let current = node;
        while (current !== null && current !== surface) {
            const parent = current.parentNode;
            if (parent === null) {
                return null;
            }
            path.unshift([...parent.childNodes].indexOf(current));
            current = parent;
        }
        return current === surface ? path : null;
    }

    function resolveContentEditablePath(surface, path) {
        if (!Array.isArray(path)) {
            return null;
        }
        let current = surface;
        for (const index of path) {
            if (!(current instanceof Node) || index < 0 || index >= current.childNodes.length) {
                return null;
            }
            current = current.childNodes[index];
        }
        return current;
    }

    function captureContentEditableSelection(surface) {
        const selection = window.getSelection();
        if (selection === null || selection.rangeCount === 0) {
            return null;
        }
        const range = selection.getRangeAt(0);
        if ((!surface.contains(range.startContainer) && range.startContainer !== surface)
            || (!surface.contains(range.endContainer) && range.endContainer !== surface)) {
            return null;
        }
        const startRange = document.createRange();
        startRange.setStart(surface, 0);
        startRange.setEnd(range.startContainer, range.startOffset);
        const endRange = document.createRange();
        endRange.setStart(surface, 0);
        endRange.setEnd(range.endContainer, range.endOffset);
        return {
            kind: 'contenteditable',
            start: startRange.toString().length,
            end: endRange.toString().length,
            startPath: contentEditableNodePath(surface, range.startContainer),
            startOffset: range.startOffset,
            endPath: contentEditableNodePath(surface, range.endContainer),
            endOffset: range.endOffset,
            direction: selection.direction ?? 'none',
        };
    }

    function restoreContentEditableSelection(surface, selection) {
        const textNodes = [];
        let total = 0;
        const walker = document.createTreeWalker(surface, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const node = walker.currentNode;
            const length = node.nodeValue?.length ?? 0;
            textNodes.push({node, start: total, end: total + length});
            total += length;
        }
        const locate = (offset) => {
            const target = Math.max(0, Number.isFinite(offset) ? offset : 0);
            if (textNodes.length === 0) {
                return {node: surface, offset: 0};
            }
            for (const entry of textNodes) {
                if (target < entry.end) {
                    return {
                        node: entry.node,
                        offset: Math.max(0, Math.min(entry.node.nodeValue.length, target - entry.start)),
                    };
                }
                if (target === entry.end) {
                    return {node: entry.node, offset: entry.node.nodeValue.length};
                }
            }
            const last = textNodes[textNodes.length - 1];
            return {node: last.node, offset: last.node.nodeValue.length};
        };
        const locatePath = (path, offset) => {
            const node = resolveContentEditablePath(surface, path);
            if (!(node instanceof Node) || (!surface.contains(node) && node !== surface)) {
                return null;
            }
            const maxOffset = node.nodeType === Node.TEXT_NODE
                ? (node.nodeValue?.length ?? 0)
                : node.childNodes.length;
            return {node, offset: Math.max(0, Math.min(maxOffset, Number(offset) || 0))};
        };
        const start = locatePath(selection.startPath, selection.startOffset)
            ?? locate(selection.start);
        const end = locatePath(selection.endPath, selection.endOffset)
            ?? locate(selection.end);
        const range = document.createRange();
        range.setStart(start.node, start.offset);
        range.setEnd(end.node, end.offset);
        const nativeSelection = window.getSelection();
        if (nativeSelection === null) {
            return;
        }
        if (selection.direction === 'backward' && typeof nativeSelection.setBaseAndExtent === 'function') {
            nativeSelection.setBaseAndExtent(end.node, end.offset, start.node, start.offset);
        } else {
            nativeSelection.removeAllRanges();
            nativeSelection.addRange(range);
        }
    }

    function captureViewState() {
        const documentedActive = document.activeElement;
        const active = documentedActive instanceof HTMLElement && ctx.element.contains(documentedActive)
            ? documentedActive
            : null;
        const editableSurface = active !== null && active.isContentEditable;
        const selection = active !== null && supportsTextSelection(active)
            ? (editableSurface
                ? captureContentEditableSelection(active)
                : {
                    start: active.selectionStart,
                    end: active.selectionEnd,
                    direction: active.selectionDirection,
                })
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
                if (target.isContentEditable) {
                    restoreContentEditableSelection(target, state.selection);
                } else {
                    target.setSelectionRange(
                        state.selection.start,
                        state.selection.end,
                        state.selection.direction,
                    );
                }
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
