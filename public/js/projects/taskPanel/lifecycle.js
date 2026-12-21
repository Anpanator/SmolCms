/**
 * Task panel lifecycle: close/keep-open/cancel, confirmed discard flow,
 * change notification, and view-state capture/restoration.
 */
import {createConfirmDialog} from '../../modal.js';
import {supportsTextSelection} from './normalize.js';

const CONTENT_EDITABLE_SENTINEL = '\u200b';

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

    function isIgnorableContentEditableText(node) {
        if (!(node instanceof Text)) {
            return false;
        }
        const value = node.nodeValue ?? '';
        if (value === '') {
            return true;
        }
        return value.includes(CONTENT_EDITABLE_SENTINEL)
            && value.replaceAll(CONTENT_EDITABLE_SENTINEL, '') === '';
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
            let index = 0;
            for (const sibling of parent.childNodes) {
                if (sibling === current) {
                    break;
                }
                if (!isIgnorableContentEditableText(sibling)) {
                    index++;
                }
            }
            path.unshift(index);
            current = parent;
        }
        return current === surface ? path : null;
    }

    function countNormalizedContentEditableChildren(parent, endIndex) {
        let count = 0;
        for (let index = 0; index < endIndex && index < parent.childNodes.length; index++) {
            if (!isIgnorableContentEditableText(parent.childNodes[index])) {
                count++;
            }
        }
        return count;
    }

    function captureContentEditablePoint(surface, node, offset) {
        if (node.nodeType === Node.TEXT_NODE) {
            if (isIgnorableContentEditableText(node)) {
                let next = node.nextSibling;
                while (next !== null && isIgnorableContentEditableText(next)) {
                    next = next.nextSibling;
                }
                if (next instanceof Text) {
                    return {path: contentEditableNodePath(surface, next), offset: 0};
                }
                if (next instanceof Element) {
                    const nextPath = contentEditableNodePath(surface, next);
                    if (nextPath !== null) {
                        return {path: nextPath, offset: 0};
                    }
                }
                let previous = node.previousSibling;
                while (previous !== null && isIgnorableContentEditableText(previous)) {
                    previous = previous.previousSibling;
                }
                if (previous instanceof Text) {
                    const visible = (previous.nodeValue ?? '').replaceAll(CONTENT_EDITABLE_SENTINEL, '');
                    if (visible !== '') {
                        return {
                            path: contentEditableNodePath(surface, previous),
                            offset: visible.length,
                        };
                    }
                }
                const parent = node.parentNode;
                if (parent === null) {
                    return {path: [], offset: 0};
                }
                const actualIndex = [...parent.childNodes].indexOf(node);
                return {
                    path: contentEditableNodePath(surface, parent),
                    offset: countNormalizedContentEditableChildren(parent, actualIndex),
                };
            }
            const before = (node.nodeValue ?? '').slice(0, offset);
            return {
                path: contentEditableNodePath(surface, node),
                offset: before.replaceAll(CONTENT_EDITABLE_SENTINEL, '').length,
            };
        }
        if (node.nodeType === Node.ELEMENT_NODE) {
            return {
                path: contentEditableNodePath(surface, node),
                offset: countNormalizedContentEditableChildren(node, offset),
            };
        }
        return {path: contentEditableNodePath(surface, node), offset};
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
        const startPoint = captureContentEditablePoint(surface, range.startContainer, range.startOffset);
        const endPoint = captureContentEditablePoint(surface, range.endContainer, range.endOffset);
        return {
            kind: 'contenteditable',
            start: startRange.toString().replaceAll(CONTENT_EDITABLE_SENTINEL, '').length,
            end: endRange.toString().replaceAll(CONTENT_EDITABLE_SENTINEL, '').length,
            startPath: startPoint.path,
            startOffset: startPoint.offset,
            endPath: endPoint.path,
            endOffset: endPoint.offset,
            collapsed: range.collapsed,
            direction: selection.direction ?? 'none',
        };
    }

    function resolveContentEditablePath(surface, path) {
        if (!Array.isArray(path)) {
            return null;
        }
        let current = surface;
        for (const targetIndex of path) {
            if (!(current instanceof Node) || !Number.isInteger(targetIndex) || targetIndex < 0) {
                return null;
            }
            const children = [...current.childNodes]
                .filter((child) => !isIgnorableContentEditableText(child));
            if (targetIndex >= children.length) {
                return null;
            }
            current = children[targetIndex];
        }
        return current;
    }

    function actualContentEditableTextOffset(node, visibleOffset) {
        const value = node.nodeValue ?? '';
        if (!value.includes(CONTENT_EDITABLE_SENTINEL)) {
            return Math.max(0, Math.min(value.length, visibleOffset));
        }
        let visible = 0;
        let actual = 0;
        while (actual < value.length && visible < visibleOffset) {
            if (value[actual] !== CONTENT_EDITABLE_SENTINEL) {
                visible++;
            }
            actual++;
        }
        return actual;
    }

    function actualContentEditableChildOffset(element, normalizedOffset) {
        const children = [...element.childNodes];
        let count = 0;
        for (let index = 0; index < children.length; index++) {
            if (isIgnorableContentEditableText(children[index])) {
                continue;
            }
            if (count === normalizedOffset) {
                return index;
            }
            count++;
        }
        return children.length;
    }

    function isContentEditableInlineFormat(node) {
        if (!(node instanceof Element)) {
            return false;
        }
        return node.tagName === 'STRONG' || node.tagName === 'B'
            || node.tagName === 'EM' || node.tagName === 'I'
            || node.tagName === 'U' || node.tagName === 'S'
            || node.tagName === 'DEL' || node.tagName === 'STRIKE'
            || node.tagName === 'CODE' || node.tagName === 'A'
            || node.classList.contains('wysiwyg-spoiler')
            || node.classList.contains('wysiwyg-inline-code');
    }

    function resolveContentEditablePoint(surface, path, offset) {
        const node = resolveContentEditablePath(surface, path);
        if (!(node instanceof Node)) {
            return null;
        }
        if (node.nodeType === Node.TEXT_NODE) {
            const visibleOffset = Math.max(0, Number(offset) || 0);
            return {node, offset: actualContentEditableTextOffset(node, visibleOffset)};
        }
        if (node.nodeType === Node.ELEMENT_NODE) {
            const normalizedOffset = Math.max(0, Number(offset) || 0);
            const actualIndex = actualContentEditableChildOffset(node, normalizedOffset);
            const children = [...node.childNodes];
            const previousIndex = actualIndex - 1;
            let resolvedPreviousIndex = previousIndex;
            while (resolvedPreviousIndex >= 0 && isIgnorableContentEditableText(children[resolvedPreviousIndex])) {
                resolvedPreviousIndex--;
            }
            const previous = resolvedPreviousIndex >= 0 ? children[resolvedPreviousIndex] : null;
            if (previous !== null && isContentEditableInlineFormat(previous)) {
                let candidate = previous.nextSibling;
                while (candidate !== null && isIgnorableContentEditableText(candidate)) {
                    if (candidate instanceof Text
                        && (candidate.nodeValue ?? '').includes(CONTENT_EDITABLE_SENTINEL)) {
                        return {node: candidate, offset: candidate.nodeValue.length};
                    }
                    candidate = candidate.nextSibling;
                }
                if (candidate instanceof Text) {
                    return {node: candidate, offset: 0};
                }
                const sentinel = document.createTextNode(CONTENT_EDITABLE_SENTINEL);
                if (candidate !== null && candidate.parentNode === node) {
                    node.insertBefore(sentinel, candidate);
                } else {
                    node.insertBefore(sentinel, previous.nextSibling);
                }
                return {node: sentinel, offset: 1};
            }
            return {node, offset: actualIndex};
        }
        return null;
    }

    function restoreContentEditableSelection(surface, selection) {
        const locateFallback = (offset) => {
            const target = Math.max(0, Number.isFinite(offset) ? offset : 0);
            const walker = document.createTreeWalker(surface, NodeFilter.SHOW_TEXT);
            let consumed = 0;
            let lastVisible = null;
            while (walker.nextNode()) {
                const node = walker.currentNode;
                const visible = (node.nodeValue ?? '').replaceAll(CONTENT_EDITABLE_SENTINEL, '');
                if (visible === '') {
                    continue;
                }
                lastVisible = node;
                if (target < consumed + visible.length) {
                    return {
                        node,
                        offset: actualContentEditableTextOffset(node, target - consumed),
                    };
                }
                if (target === consumed + visible.length) {
                    return {
                        node,
                        offset: actualContentEditableTextOffset(node, visible.length),
                    };
                }
                consumed += visible.length;
            }
            if (lastVisible !== null) {
                const visible = (lastVisible.nodeValue ?? '')
                    .replaceAll(CONTENT_EDITABLE_SENTINEL, '');
                return {
                    node: lastVisible,
                    offset: actualContentEditableTextOffset(lastVisible, visible.length),
                };
            }
            return {node: surface, offset: 0};
        };
        let start = resolveContentEditablePoint(surface, selection.startPath, selection.startOffset);
        let end = resolveContentEditablePoint(surface, selection.endPath, selection.endOffset);
        if (start === null) {
            start = locateFallback(selection.start);
        }
        if (end === null) {
            end = locateFallback(selection.end);
        }
        if (selection.collapsed === true
            || (Array.isArray(selection.startPath)
                && Array.isArray(selection.endPath)
                && selection.startPath.length === selection.endPath.length
                && selection.startPath.every((value, index) => value === selection.endPath[index])
                && selection.startOffset === selection.endOffset)) {
            end = start;
        }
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
