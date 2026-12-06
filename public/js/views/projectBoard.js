/**
 * Project board page. Replaced by the projects board work package.
 */
import {el} from '../dom.js';

export function createProjectBoardView() {
    return el('section', {
        className: 'page project-board-page',
        children: el('h1', {className: 'page-title', children: 'Project board'}),
    });
}
