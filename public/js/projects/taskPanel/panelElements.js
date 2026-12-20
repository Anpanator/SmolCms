/**
 * Static DOM shell for one task panel instance. All dynamic sections replace
 * only the contents of `body`; conflict and close-failure banners stay fixed
 * siblings so their state survives action-owned renders.
 */
import {el} from '../../dom.js';
import {createMessageBox} from '../../forms.js';

let nextTaskPanelActionsId = 1;

export function createPanelElements() {
    const closeButton = el('button', {
        className: 'button project-task-close',
        attributes: {type: 'button', 'aria-label': 'Close task'},
        children: 'Close',
    });
    const title = el('h2', {className: 'project-task-panel-title', children: 'Task'});
    const actionsId = nextTaskPanelActionsId++;
    const actionsTriggerId = `project-task-actions-trigger-${actionsId}`;
    const actionsMenuId = `project-task-actions-menu-${actionsId}`;
    const projectAddButtonId = `project-task-project-add-${actionsId}`;
    const projectFormId = `project-task-project-form-${actionsId}`;
    const projectInputId = `project-task-add-project-${actionsId}`;
    const actionsTrigger = el('button', {
        className: 'button project-task-actions-trigger',
        attributes: {
            type: 'button',
            id: actionsTriggerId,
            'aria-label': 'Task actions',
            'aria-haspopup': 'menu',
            'aria-expanded': 'false',
            'aria-controls': actionsMenuId,
        },
        children: el('span', {attributes: {'aria-hidden': 'true'}, children: '☰'}),
    });
    const deleteButton = el('button', {
        className: 'button button--danger project-task-delete',
        attributes: {type: 'button', role: 'menuitem', tabindex: '-1'},
        children: 'Delete task',
    });
    const actionsMenu = el('div', {
        className: 'project-task-actions-menu',
        attributes: {
            id: actionsMenuId,
            role: 'menu',
            'aria-labelledby': actionsTriggerId,
            hidden: 'hidden',
        },
        children: deleteButton,
    });
    const panelActions = el('div', {
        className: 'project-task-panel-actions',
        children: [closeButton, actionsTrigger, actionsMenu],
    });
    const message = createMessageBox();
    const conflictMessage = el('p', {className: 'project-task-conflict-message'});
    const loadLatestButton = el('button', {
        className: 'button project-task-conflict-load',
        attributes: {type: 'button'},
        children: 'Load latest',
    });
    const overwriteButton = el('button', {
        className: 'button button--primary project-task-conflict-overwrite',
        attributes: {type: 'button'},
        children: 'Overwrite with my draft',
    });
    const conflictActions = el('div', {
        className: 'project-task-conflict-actions',
        children: [loadLatestButton, overwriteButton],
    });
    const discardButton = el('button', {
        className: 'button button--danger project-task-conflict-discard',
        attributes: {type: 'button'},
        children: 'Discard and load',
    });
    const keepEditingButton = el('button', {
        className: 'button project-task-conflict-cancel',
        attributes: {type: 'button'},
        children: 'Keep editing',
    });
    const conflictConfirm = el('div', {
        className: 'project-task-conflict-confirm',
        attributes: {hidden: 'hidden'},
        children: [
            el('p', {
                className: 'project-task-conflict-message',
                children: 'Discard your draft and load the latest task?',
            }),
            el('div', {
                className: 'project-task-conflict-actions',
                children: [discardButton, keepEditingButton],
            }),
        ],
    });
    const conflictBanner = el('section', {
        className: 'project-task-conflict',
        attributes: {role: 'alert', hidden: 'hidden'},
        children: [conflictMessage, conflictActions, conflictConfirm],
    });
    const closeDiscardButton = el('button', {
        className: 'button button--danger project-task-close-discard',
        attributes: {type: 'button'},
        children: 'Discard changes…',
    });
    const keepPanelButton = el('button', {
        className: 'button project-task-close-keep',
        attributes: {type: 'button'},
        children: 'Keep editing',
    });
    const closeFailureBanner = el('section', {
        className: 'project-task-conflict project-task-close-failure',
        attributes: {role: 'alert', hidden: 'hidden'},
        children: [
            el('p', {
                className: 'project-task-conflict-message',
                children: 'Your changes could not be saved. Keep this panel open, or explicitly discard them.',
            }),
            el('div', {
                className: 'project-task-conflict-actions',
                children: [closeDiscardButton, keepPanelButton],
            }),
        ],
    });
    const body = el('div', {className: 'project-task-panel-body'});
    const element = el('aside', {
        className: 'project-task-panel',
        attributes: {tabindex: '-1', 'aria-label': 'Task details'},
        children: [
            el('div', {
                className: 'project-task-panel-header',
                children: [title, panelActions],
            }),
            message,
            conflictBanner,
            closeFailureBanner,
            body,
        ],
    });
    // Action-owned sections are rebuilt without changing the reader's place.
    // Explicit scroll restoration must win over browser scroll anchoring.
    element.style.overflowAnchor = 'none';
    return {
        closeButton,
        title,
        actionsTrigger,
        actionsMenu,
        deleteButton,
        panelActions,
        message,
        conflictBanner,
        conflictMessage,
        conflictActions,
        conflictConfirm,
        loadLatestButton,
        overwriteButton,
        discardButton,
        keepEditingButton,
        closeFailureBanner,
        closeDiscardButton,
        keepPanelButton,
        body,
        element,
        ids: {
            actionsId,
            actionsTriggerId,
            actionsMenuId,
            projectAddButtonId,
            projectFormId,
            projectInputId,
        },
    };
}
