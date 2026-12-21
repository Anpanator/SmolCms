/**
 * Projects landing page: visible projects, project creation, and links into
 * the board, edit, search, and generated API documentation.
 * Importing this module has no side effects.
 */
import {get, postJson} from '../api.js';
import {el} from '../dom.js';
import {
    clearMessage,
    createField,
    createMessageBox,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {createProjectsSidebar} from '../projects/sidebar.js';
import {
    handleApiError,
    normalizeProjectList,
    projectIdOf,
} from '../projects/adminProjects.js';
import {PROJECT_API_SPEC_HREF, projectBoardHref, projectEditHref, RoutePath} from '../routes.js';

/**
 * @param {{
 *   session?: *,
 *   navigate?: (path: string) => void,
 *   signal?: AbortSignal|null,
 *   onCleanup?: (cleanup: () => void) => void,
 * }} [context]
 */
export function createProjectsView({navigate = () => {}, signal = null} = {}) {
    const sidebar = createProjectsSidebar({owned: [], assigned: [], activeProjectId: null});
    const listMessage = createMessageBox();
    const loadingStatus = el('p', {
        className: 'projects-status',
        attributes: {role: 'status'},
        children: 'Loading projects…',
    });
    const groups = el('div', {className: 'projects-groups'});
    const listPanel = el('section', {
        className: 'projects-list-panel',
        attributes: {'aria-label': 'Your projects'},
        children: [listMessage, loadingStatus, groups],
    });

    const nameField = createField({label: 'Name', name: 'projectName'});
    const slugField = createField({label: 'Slug', name: 'projectSlug'});
    const taskShortField = createField({label: 'Task short', name: 'projectTaskShort'});
    nameField.input.required = true;
    slugField.input.required = true;
    taskShortField.input.required = true;
    slugField.input.setAttribute('placeholder', 'project-slug');
    taskShortField.input.setAttribute('placeholder', 'PRJ');
    const createMessage = createMessageBox();
    const createButton = el('button', {
        className: 'button button--primary projects-create-submit',
        attributes: {type: 'submit'},
        children: 'Create project',
    });
    const createForm = el('form', {
        className: 'form projects-create-form',
        attributes: {novalidate: 'novalidate'},
        children: [
            el('h2', {className: 'projects-section-title', children: 'Create a project'}),
            nameField.wrapper,
            slugField.wrapper,
            taskShortField.wrapper,
            createMessage,
            createButton,
        ],
    });

    const page = el('section', {
        className: 'page projects-page projects-landing-page',
        attributes: {'aria-label': 'Projects'},
        children: el('div', {
            className: 'projects-workspace',
            children: [
                el('div', {className: 'projects-sidebar-slot', children: sidebar.element}),
                el('div', {
                    className: 'projects-main',
                    children: [
                        el('header', {
                            className: 'projects-page-header',
                            children: [
                                el('h1', {className: 'page-title projects-page-title', children: 'Projects'}),
                                el('nav', {
                                    className: 'projects-area-links',
                                    attributes: {'aria-label': 'Projects shortcuts'},
                                    children: [
                                        el('a', {
                                            className: 'projects-area-link',
                                            attributes: {href: RoutePath.PROJECT_SEARCH},
                                            children: 'Search tasks',
                                        }),
                                        el('a', {
                                            className: 'projects-area-link',
                                            attributes: {href: PROJECT_API_SPEC_HREF},
                                            children: 'Project API (OpenAPI)',
                                        }),
                                    ],
                                }),
                            ],
                        }),
                        listPanel,
                        el('section', {
                            className: 'projects-create-panel',
                            attributes: {'aria-label': 'Create a project'},
                            children: createForm,
                        }),
                    ],
                }),
            ],
        }),
    });

    createForm.addEventListener('submit', createProject);
    loadProjects();
    return page;

    async function loadProjects() {
        loadingStatus.hidden = false;
        clearMessage(listMessage);
        groups.hidden = true;
        try {
            const data = await get(RoutePath.API_PROJECTS, {signal});
            if (signal?.aborted) {
                return;
            }
            const {owned, assigned} = normalizeProjectList(data);
            sidebar.setProjects(owned, assigned);
            groups.replaceChildren(
                projectGroup('Owned by you', owned, 'projects-group--owned'),
                projectGroup('Shared with you', assigned, 'projects-group--shared'),
            );
            groups.hidden = false;
            loadingStatus.hidden = true;
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            loadingStatus.hidden = true;
            handleApiError(error, listMessage);
            groups.hidden = true;
        }
    }

    function projectGroup(title, projects, className) {
        const items = projects.length === 0
            ? el('p', {className: 'projects-empty', children: 'None yet.'})
            : el('ul', {
                className: 'projects-card-grid',
                children: projects.map(createProjectCard),
            });
        return el('section', {
            className: `projects-group ${className}`,
            attributes: {'aria-label': title},
            children: [
                el('h2', {className: 'projects-section-title', children: title}),
                items,
            ],
        });
    }

    function createProjectCard(project) {
        const projectId = projectIdOf(project);
        const name = typeof project?.name === 'string' ? project.name : '';
        const heading = projectId === null
            ? el('span', {className: 'projects-card-name', children: name})
            : el('a', {
                className: 'projects-card-name',
                attributes: {href: projectBoardHref(projectId)},
                children: name,
            });
        const metaParts = [];
        if (typeof project?.slug === 'string' && project.slug !== '') {
            metaParts.push(`Slug ${project.slug}`);
        }
        if (typeof project?.taskShort === 'string' && project.taskShort !== '') {
            metaParts.push(`Task short ${project.taskShort}`);
        }
        return el('li', {
            className: 'projects-card',
            attributes: {'data-project-id': projectId ?? ''},
            children: [
                el('h3', {className: 'projects-card-title', children: heading}),
                metaParts.length === 0
                    ? null
                    : el('p', {className: 'projects-card-meta', children: metaParts.join(' · ')}),
                projectId === null
                    ? null
                    : el('div', {
                        className: 'projects-card-actions',
                        children: [
                            el('a', {
                                className: 'projects-card-link',
                                attributes: {href: projectBoardHref(projectId)},
                                children: 'Open board',
                            }),
                            el('a', {
                                className: 'projects-card-link',
                                attributes: {href: projectEditHref(projectId)},
                                children: 'Edit project',
                            }),
                        ],
                    }),
            ],
        });
    }

    async function createProject(event) {
        event.preventDefault();
        clearMessage(createMessage);

        const name = nameField.input.value.trim();
        const slug = slugField.input.value.trim();
        const taskShort = taskShortField.input.value.trim();
        const errors = {
            projectName: name === '' ? 'Enter a project name.' : null,
            projectSlug: slug === '' ? 'Enter a slug.' : null,
            projectTaskShort: taskShort === '' ? 'Enter a task short name.' : null,
        };
        setFieldErrors(
            {projectName: nameField, projectSlug: slugField, projectTaskShort: taskShortField},
            errors,
        );
        if (Object.values(errors).some(Boolean)) {
            showMessage(createMessage, 'All project fields are required.');
            return;
        }
        if (createButton.disabled) {
            return;
        }

        createButton.disabled = true;
        try {
            const data = await postJson(RoutePath.API_PROJECTS_POST, {name, slug, taskShort});
            if (signal?.aborted) {
                return;
            }
            const createdId = projectIdOf(data?.project) ?? projectIdOf(data);
            showMessage(createMessage, 'Project created.', 'success');
            if (createdId !== null) {
                navigate(projectBoardHref(createdId));
                return;
            }
            nameField.input.value = '';
            slugField.input.value = '';
            taskShortField.input.value = '';
            await loadProjects();
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            handleApiError(
                error,
                createMessage,
                'That slug is already taken. Choose another slug.',
            );
        } finally {
            if (!signal?.aborted) {
                createButton.disabled = false;
            }
        }
    }
}
