/**
 * Shared Projects sidebar. Project pages own the data loading; this module only
 * renders owned and assigned projects, the edit affordances, and area links.
 * Importing this module has no side effects.
 */
import {el} from '../dom.js';
import {projectBoardHref, projectEditHref, RoutePath} from '../routes.js';

function projectLink(project, activeProjectId) {
    const projectId = project?.id;
    const isActive = activeProjectId !== null && String(activeProjectId) === String(projectId);
    const name = typeof project?.name === 'string' ? project.name : '';
    const linkAttributes = {href: projectBoardHref(projectId)};
    if (isActive) {
        linkAttributes['aria-current'] = 'page';
    }
    return el('li', {
        className: `projects-sidebar-item${isActive ? ' projects-sidebar-item--active' : ''}`,
        attributes: {'data-project-id': projectId ?? ''},
        children: [
            el('a', {
                className: 'projects-sidebar-edit',
                attributes: {
                    href: projectEditHref(projectId),
                    'aria-label': `Edit project ${name}`,
                    title: `Edit project ${name}`,
                },
                children: '✎',
            }),
            el('a', {
                className: 'projects-sidebar-link',
                attributes: linkAttributes,
                children: name,
            }),
        ],
    });
}

function projectSection(title, projects, activeProjectId, className) {
    if (!Array.isArray(projects) || projects.length === 0) {
        return el('section', {
            className: `projects-sidebar-section ${className}`,
            children: [
                el('h2', {className: 'projects-sidebar-title', children: title}),
                el('p', {className: 'projects-sidebar-empty', children: 'None yet.'}),
            ],
        });
    }
    return el('section', {
        className: `projects-sidebar-section ${className}`,
        children: [
            el('h2', {className: 'projects-sidebar-title', children: title}),
            el('ul', {
                className: 'projects-sidebar-list',
                children: projects.map((project) => projectLink(project, activeProjectId)),
            }),
        ],
    });
}

/**
 * @param {{
 *   owned?: Array<*>,
 *   assigned?: Array<*>,
 *   activeProjectId?: number|string|null,
 *   search?: null|{
 *     label?: string,
 *     placeholder?: string,
 *     value?: string,
 *     onSubmit?: (query: string) => void,
 *   },
 *   autoRefresh?: null|{
 *     enabled?: boolean,
 *     label?: string,
 *     hint?: string,
 *     onChange?: (enabled: boolean) => void,
 *   },
 * }} options
 * @returns {{
 *   element: HTMLElement,
 *   setProjects: (owned: Array<*>, assigned: Array<*>) => void,
 *   setActive: (projectId: number|string|null) => void,
 * }}
 */
export function createProjectsSidebar({
    owned = [],
    assigned = [],
    activeProjectId = null,
    search = null,
    autoRefresh = null,
} = {}) {
    let ownedProjects = Array.isArray(owned) ? owned : [];
    let assignedProjects = Array.isArray(assigned) ? assigned : [];
    let active = activeProjectId;

    const searchForm = search === null ? null : createSearchForm(search);
    const autoRefreshToggle = autoRefresh === null ? null : createAutoRefreshToggle(autoRefresh);
    const ownedSection = el('div', {className: 'projects-sidebar-owned'});
    const assignedSection = el('div', {className: 'projects-sidebar-assigned'});
    const element = el('aside', {
        className: 'projects-sidebar',
        attributes: {'aria-label': 'Projects'},
        children: [
            el('nav', {
                className: 'projects-sidebar-nav',
                attributes: {'aria-label': 'Projects navigation'},
                children: [
                    el('a', {
                        className: 'projects-sidebar-area-link',
                        attributes: {href: RoutePath.PROJECTS},
                        children: 'All projects',
                    }),
                    el('a', {
                        className: 'projects-sidebar-area-link',
                        attributes: {href: RoutePath.PROJECT_SEARCH},
                        children: 'Search tasks',
                    }),
                ],
            }),
            ...(searchForm === null ? [] : [searchForm]),
            ...(autoRefreshToggle === null ? [] : [autoRefreshToggle]),
            ownedSection,
            assignedSection,
        ],
    });

    function createAutoRefreshToggle({
        enabled = false,
        label = 'Auto-refresh board',
        hint = 'Every 10 seconds',
        onChange = () => {},
    } = {}) {
        const input = el('input', {
            className: 'projects-sidebar-auto-refresh-toggle',
            attributes: {type: 'checkbox'},
        });
        input.checked = enabled === true;
        const hintId = 'projects-sidebar-auto-refresh-hint';
        input.setAttribute('aria-describedby', hintId);
        input.addEventListener('change', () => onChange(input.checked));
        return el('div', {
            className: 'projects-sidebar-auto-refresh',
            children: [
                el('label', {
                    className: 'projects-sidebar-auto-refresh-label',
                    children: [input, label],
                }),
                el('p', {
                    className: 'projects-sidebar-auto-refresh-hint',
                    attributes: {id: hintId},
                    children: hint,
                }),
            ],
        });
    }

    function createSearchForm({label = 'Search board', placeholder = 'Title or Project ID', value = '', onSubmit = () => {}} = {}) {
        const input = el('input', {
            className: 'field-input projects-sidebar-search-input',
            attributes: {
                id: 'projects-sidebar-search',
                name: 'q',
                type: 'search',
                placeholder,
            },
        });
        input.value = value;
        const form = el('form', {
            className: 'projects-sidebar-search',
            attributes: {novalidate: 'novalidate', 'aria-label': 'Board task search'},
            children: [
                el('label', {
                    className: 'field-label',
                    attributes: {for: input.id},
                    children: label,
                }),
                input,
                el('div', {
                    className: 'projects-sidebar-search-actions',
                    children: [
                        el('button', {
                            className: 'button projects-sidebar-search-clear',
                            attributes: {type: 'button'},
                            children: 'Clear',
                        }),
                        el('button', {
                            className: 'button button--primary projects-sidebar-search-submit',
                            attributes: {type: 'submit'},
                            children: 'Filter',
                        }),
                    ],
                }),
            ],
        });
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            onSubmit(input.value.trim());
        });
        form.querySelector('.projects-sidebar-search-clear').addEventListener('click', () => {
            input.value = '';
            onSubmit('');
        });
        return form;
    }

    function render() {
        const activeElement = document.activeElement;
        const item = activeElement instanceof HTMLElement
            ? activeElement.closest('.projects-sidebar-item[data-project-id]')
            : null;
        const link = item !== null && element.contains(activeElement)
            ? activeElement.closest('a')
            : null;
        const focus = link !== null && element.contains(link)
            ? {
                projectId: item.getAttribute('data-project-id'),
                selector: link.classList.contains('projects-sidebar-edit')
                    ? '.projects-sidebar-edit'
                    : '.projects-sidebar-link',
            }
            : null;
        ownedSection.replaceChildren(
            projectSection('Owned by you', ownedProjects, active, 'projects-sidebar-section--owned'),
        );
        assignedSection.replaceChildren(
            projectSection('Shared with you', assignedProjects, active, 'projects-sidebar-section--assigned'),
        );
        if (focus !== null) {
            const restoredItem = [...element.querySelectorAll('.projects-sidebar-item[data-project-id]')]
                .find((entry) => entry.getAttribute('data-project-id') === focus.projectId);
            restoredItem?.querySelector(focus.selector)?.focus({preventScroll: true});
        }
    }

    render();

    return {
        element,
        setProjects(nextOwned = [], nextAssigned = []) {
            ownedProjects = Array.isArray(nextOwned) ? nextOwned : [];
            assignedProjects = Array.isArray(nextAssigned) ? nextAssigned : [];
            render();
        },
        setActive(projectId) {
            active = projectId;
            render();
        },
    };
}
