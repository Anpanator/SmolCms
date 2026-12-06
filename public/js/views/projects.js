/**
 * Projects landing page. Replaced by the projects admin work package.
 */
import {el} from '../dom.js';

export function createProjectsView() {
    return el('section', {
        className: 'page projects-page',
        children: el('h1', {className: 'page-title', children: 'Projects'}),
    });
}
