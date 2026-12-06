/**
 * Project edit page. Replaced by the projects admin work package.
 */
import {el} from '../dom.js';

export function createProjectEditView() {
    return el('section', {
        className: 'page project-edit-page',
        children: el('h1', {className: 'page-title', children: 'Edit project'}),
    });
}
