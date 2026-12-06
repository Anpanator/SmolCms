/**
 * Task side panel contract. The board work package replaces this module with the
 * full task view; other Projects pages only depend on this factory shape.
 */
import {el} from '../dom.js';

export function createTaskPanel({taskId = null, onClose = () => {}} = {}) {
    const closeButton = el('button', {
        className: 'button project-task-close',
        attributes: {type: 'button', 'aria-label': 'Close task'},
        children: 'Close',
    });
    const element = el('aside', {
        className: 'project-task-panel',
        attributes: {tabindex: '-1', 'aria-label': 'Task details'},
        children: [
            closeButton,
            el('p', {className: 'project-task-placeholder', children: `Task #${taskId ?? ''}`}),
        ],
    });

    closeButton.addEventListener('click', () => onClose());

    return {
        element,
        close: () => closeButton.click(),
    };
}
