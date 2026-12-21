/**
 * Task actions menu keyboard/pointer behavior and the confirmed delete flow.
 */
import {request} from '../../api.js';
import {clearMessage} from '../../forms.js';
import {createConfirmDialog} from '../../modal.js';

function isActionsActivationKey(key) {
    return key === 'Enter' || key === ' ' || key === 'Space' || key === 'Spacebar';
}

export function createActionsMenuController(ctx) {
    let actionsMenuOpen = false;
    let deleteActivationPending = false;
    let deleteRequestStarted = false;

    return {
        bind,
        close,
        open,
    };

    function bind() {
        ctx.elements.actionsTrigger.addEventListener('click', () => {
            if (ctx.lifecycle.closed || deleteActivationPending || deleteRequestStarted) {
                return;
            }
            if (actionsMenuOpen) {
                close();
            } else {
                open();
            }
        });
        ctx.elements.actionsTrigger.addEventListener('keydown', handleActionsTriggerKeydown);
        ctx.elements.deleteButton.addEventListener('click', () => {
            void deleteTask(ctx.taskDetail.currentTask, ctx.elements.deleteButton);
        });
    }

    function actionsMenuItems() {
        return [...ctx.elements.actionsMenu.querySelectorAll('[role="menuitem"]')]
            .filter((item) => !item.disabled);
    }

    function focusActionsMenuItem(index) {
        const items = actionsMenuItems();
        if (items.length === 0) {
            return;
        }
        items[(index + items.length) % items.length].focus({preventScroll: true});
    }

    function open({focusItem = false} = {}) {
        if (ctx.lifecycle.closed || deleteActivationPending || deleteRequestStarted) {
            return;
        }
        if (!actionsMenuOpen) {
            actionsMenuOpen = true;
            ctx.elements.actionsMenu.hidden = false;
            ctx.elements.actionsTrigger.setAttribute('aria-expanded', 'true');
            const ownerDocument = ctx.element.ownerDocument;
            ownerDocument.addEventListener('pointerdown', handleOutsideActionsActivation, true);
            ownerDocument.addEventListener('click', handleOutsideActionsActivation);
            ownerDocument.addEventListener('keydown', handleOpenActionsKeydown);
        }
        if (focusItem) {
            focusActionsMenuItem(0);
        }
    }

    function close({restoreFocus = false} = {}) {
        const wasOpen = actionsMenuOpen;
        actionsMenuOpen = false;
        ctx.elements.actionsMenu.hidden = true;
        ctx.elements.actionsTrigger.setAttribute('aria-expanded', 'false');
        const ownerDocument = ctx.element.ownerDocument;
        ownerDocument.removeEventListener('pointerdown', handleOutsideActionsActivation, true);
        ownerDocument.removeEventListener('click', handleOutsideActionsActivation);
        ownerDocument.removeEventListener('keydown', handleOpenActionsKeydown);
        if (restoreFocus && wasOpen && !ctx.lifecycle.closed && ctx.elements.actionsTrigger.isConnected) {
            ctx.elements.actionsTrigger.focus({preventScroll: true});
        }
    }

    function handleActionsTriggerKeydown(event) {
        if (event.defaultPrevented || event.isComposing || actionsMenuOpen) {
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            open({focusItem: true});
            return;
        }
        if (isActionsActivationKey(event.key)) {
            // Prevent the native click as well: the keyboard path toggles once,
            // while pointer activation continues to use the native click below.
            event.preventDefault();
            if (!event.repeat) {
                open();
            }
        }
    }

    function handleOpenActionsKeydown(event) {
        if (!actionsMenuOpen || event.defaultPrevented || event.isComposing) {
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            close({restoreFocus: true});
            return;
        }
        if (event.key === 'Tab') {
            // Do not cancel Tab: the browser continues through the panel's
            // ordinary sequential focus order after the popup is hidden.
            close();
            return;
        }
        const target = event.target;
        if (!(target instanceof Node)
            || (target !== ctx.elements.actionsTrigger && !ctx.elements.actionsMenu.contains(target))) {
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const items = actionsMenuItems();
            if (items.length === 0) {
                return;
            }
            const currentIndex = items.indexOf(ctx.element.ownerDocument.activeElement);
            const direction = event.key === 'ArrowDown' ? 1 : -1;
            const nextIndex = currentIndex < 0
                ? (direction > 0 ? 0 : items.length - 1)
                : (currentIndex + direction + items.length) % items.length;
            items[nextIndex].focus({preventScroll: true});
            return;
        }
        if (event.key === 'Home' || event.key === 'End') {
            event.preventDefault();
            focusActionsMenuItem(event.key === 'Home' ? 0 : -1);
            return;
        }
        if (!isActionsActivationKey(event.key)) {
            return;
        }
        const item = target === ctx.elements.actionsTrigger || !(target instanceof Element)
            ? null
            : target.closest('[role="menuitem"]');
        if (target !== ctx.elements.actionsTrigger && item === null) {
            return;
        }
        event.preventDefault();
        if (event.repeat) {
            return;
        }
        if (target === ctx.elements.actionsTrigger) {
            close();
            return;
        }
        if (item !== null && ctx.elements.actionsMenu.contains(item) && !item.disabled) {
            // Activate the native button once; preventDefault suppresses its
            // additional native keyboard click.
            item.click();
        }
    }

    function handleOutsideActionsActivation(event) {
        if (!actionsMenuOpen) {
            return;
        }
        const target = event.target;
        if (target instanceof Node && ctx.elements.panelActions.contains(target)) {
            return;
        }
        // Outside dismissal is deliberately focus-neutral. In particular, do
        // not focus the trigger before the outside target receives its event.
        close();
    }

    async function deleteTask(task, button) {
        if (ctx.lifecycle.closed || task === null || task === undefined || button.disabled
            || deleteActivationPending || deleteRequestStarted || ctx.save.deleteInProgress) {
            return;
        }
        deleteActivationPending = true;
        button.disabled = true;
        try {
            close();
            // The modal remembers this connected trigger, so every dismissal
            // path can restore focus without focusing removed content.
            if (ctx.elements.actionsTrigger.isConnected) {
                ctx.elements.actionsTrigger.focus({preventScroll: true});
            }
            const dialog = createConfirmDialog({
                message: `Delete the task "${task.title || `#${task.id}`}"? This cannot be undone.`,
                confirmLabel: 'Delete task',
                cancelLabel: 'Keep task',
            });
            const confirmed = await dialog.result;
            if (!confirmed || ctx.lifecycle.closed) {
                if (!ctx.lifecycle.closed && ctx.elements.actionsTrigger.isConnected) {
                    ctx.elements.actionsTrigger.focus({preventScroll: true});
                }
                return;
            }
            if (deleteRequestStarted || ctx.save.deleteInProgress) {
                return;
            }
            deleteRequestStarted = true;
            ctx.onDeleteStart();
            clearMessage(ctx.message);
            ctx.save.startDelete();
            await request(ctx.api.deleteTask(ctx.taskId), {method: 'DELETE'});
            if (ctx.lifecycle.closed || ctx.signal.aborted) {
                return;
            }
            ctx.lifecycle.notifyChanged();
            ctx.save.markDeleteSucceeded();
            ctx.lifecycle.finalizeClose(true);
        } catch (error) {
            if (!ctx.lifecycle.closed && !ctx.signal.aborted) {
                ctx.save.markDeleteFailed();
                ctx.handleError(error);
            }
        } finally {
            ctx.save.notifyDeleteFinished();
            deleteActivationPending = false;
            deleteRequestStarted = false;
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }
}
