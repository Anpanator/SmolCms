/**
 * Project task search page. Replaced by the projects admin work package.
 */
import {el} from '../dom.js';

export function createProjectSearchView() {
    return el('section', {
        className: 'page project-search-page',
        children: el('h1', {className: 'page-title', children: 'Search tasks'}),
    });
}
