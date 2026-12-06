/**
 * Project task search: filter form, result table, pagination, and the shared
 * task side panel. Results stay visible while the panel is open.
 * Importing this module has no side effects.
 */
import {get} from '../api.js';
import {el} from '../dom.js';
import {
    clearMessage,
    createControlField,
    createField,
    createMessageBox,
    showMessage,
} from '../forms.js';
import {createPagination} from '../pagination.js';
import {parsePositiveInteger} from '../paginatedTable.js';
import {
    handleApiError,
    normalizeProjectList,
    normalizeTask,
    parseEntityId,
    projectIdOf,
} from '../projects/adminProjects.js';
import {createProjectsSidebar} from '../projects/sidebar.js';
import {createTaskPanel} from '../projects/taskPanel.js';
import {projectApiPath, RoutePath} from '../routes.js';

const PER_PAGE = 25;
const NO_SEARCH_TEXT = 'Set filters and choose Search.';
const FILTER_KEYS = [
    'projectIdValue',
    'q',
    'state',
    'priorityMin',
    'priorityMax',
    'createdFrom',
    'createdTo',
];

/**
 * @param {{
 *   session?: *,
 *   navigate?: (path: string) => void,
 *   query?: URLSearchParams|string,
 * }} [context]
 */
export function createProjectSearchView({
    session,
    navigate = () => {},
    query = new URLSearchParams(window.location.search),
} = {}) {
    const params = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const initialPage = parsePositiveInteger(params.get('page'), 1);
    const initialProjectId = parseEntityId(params.get('project') ?? params.get('projectId'));
    const sidebar = createProjectsSidebar({owned: [], assigned: [], activeProjectId: null});

    const projectSelect = el('select', {
        className: 'field-input',
        attributes: {name: 'projectId'},
        children: el('option', {attributes: {value: ''}, children: 'Any project'}),
    });
    const projectField = createControlField({label: 'Project', name: 'projectId', control: projectSelect});
    const projectIdValueField = createField({
        label: 'Project ID',
        name: 'projectIdValue',
    });
    projectIdValueField.input.setAttribute('placeholder', 'PRJ-12');
    const titleField = createField({label: 'Title contains', name: 'title'});
    const stateField = createField({label: 'State', name: 'state'});
    stateField.input.setAttribute('placeholder', 'WIP');
    const priorityMinField = createField({label: 'Priority min', name: 'priorityMin', type: 'number'});
    const priorityMaxField = createField({label: 'Priority max', name: 'priorityMax', type: 'number'});
    for (const priorityField of [priorityMinField, priorityMaxField]) {
        priorityField.input.min = '1';
        priorityField.input.max = '10';
        priorityField.input.step = '1';
    }
    const createdFromField = createField({label: 'Created from', name: 'createdFrom', type: 'date'});
    const createdToField = createField({label: 'Created to', name: 'createdTo', type: 'date'});

    projectIdValueField.input.value = params.get('projectIdValue') ?? '';
    titleField.input.value = params.get('q') ?? params.get('title') ?? '';
    stateField.input.value = params.get('state') ?? '';
    priorityMinField.input.value = params.get('priorityMin') ?? '';
    priorityMaxField.input.value = params.get('priorityMax') ?? '';
    createdFromField.input.value = params.get('createdFrom') ?? '';
    createdToField.input.value = params.get('createdTo') ?? '';

    const searchMessage = createMessageBox();
    const searchButton = el('button', {
        className: 'button button--primary project-search-submit',
        attributes: {type: 'submit'},
        children: 'Search',
    });
    const resetButton = el('button', {
        className: 'button project-search-reset',
        attributes: {type: 'button'},
        children: 'Reset',
    });
    const filterForm = el('form', {
        className: 'form project-search-filters',
        attributes: {novalidate: 'novalidate', 'aria-label': 'Task search filters'},
        children: [
            el('div', {
                className: 'project-search-filter-grid',
                children: [
                    projectField.wrapper,
                    projectIdValueField.wrapper,
                    titleField.wrapper,
                    stateField.wrapper,
                    priorityMinField.wrapper,
                    priorityMaxField.wrapper,
                    createdFromField.wrapper,
                    createdToField.wrapper,
                ],
            }),
            el('div', {
                className: 'project-search-actions',
                children: [resetButton, searchButton],
            }),
        ],
    });

    const tableBody = el('tbody', {
        children: createStatusRow(NO_SEARCH_TEXT),
    });
    const table = el('table', {
        className: 'data-table project-search-table',
        attributes: {'aria-label': 'Task search results'},
        children: [
            el('thead', {
                children: el('tr', {
                    children: [
                        'Title',
                        'Description',
                        'Priority',
                        'Created',
                        'Project IDs',
                        'States',
                    ].map((label) => el('th', {attributes: {scope: 'col'}, children: label})),
                }),
            }),
            tableBody,
        ],
    });

    const pagination = createPagination(initialPage, (page) => {
        if (currentFilters !== null) {
            runSearch(page);
        }
    });
    pagination.element.hidden = true;
    pagination.element.setAttribute('aria-label', 'Task result pages');

    const panelSlot = el('aside', {
        className: 'projects-search-panel-slot',
        attributes: {'aria-label': 'Task details'},
    });
    panelSlot.hidden = true;
    const workspace = el('div', {
        className: 'projects-search-workspace',
        children: [
            el('section', {
                className: 'projects-search-results-panel',
                attributes: {'aria-label': 'Task results'},
                children: [
                    searchMessage,
                    el('div', {
                        className: 'data-table-wrap project-search-table-wrap',
                        children: table,
                    }),
                    pagination.element,
                ],
            }),
            panelSlot,
        ],
    });

    const page = el('section', {
        className: 'page projects-page project-search-page',
        attributes: {'aria-label': 'Task search'},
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
                                el('h1', {
                                    className: 'page-title projects-page-title project-search-title',
                                    children: 'Search tasks',
                                }),
                                el('nav', {
                                    className: 'projects-area-links',
                                    attributes: {'aria-label': 'Projects shortcuts'},
                                    children: el('a', {
                                        className: 'projects-area-link',
                                        attributes: {href: RoutePath.PROJECTS},
                                        children: 'All projects',
                                    }),
                                }),
                            ],
                        }),
                        filterForm,
                        workspace,
                    ],
                }),
            ],
        }),
    });

    let currentFilters = null;
    let requestId = 0;

    filterForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const filters = readFilters();
        if (filters === null) {
            return;
        }
        currentFilters = filters;
        runSearch(1);
    });
    resetButton.addEventListener('click', resetSearch);

    loadProjects();
    return page;

    async function loadProjects() {
        try {
            const data = await get(RoutePath.API_PROJECTS);
            const {owned, assigned} = normalizeProjectList(data);
            sidebar.setProjects(owned, assigned);
            populateProjectOptions([...owned, ...assigned], initialProjectId);
            if (hasInitialFilters()) {
                const filters = readFilters();
                if (filters !== null) {
                    currentFilters = filters;
                    runSearch(initialPage);
                }
            }
        } catch (error) {
            handleApiError(error, searchMessage, navigate);
        }
    }

    function populateProjectOptions(projects, preferredProjectId) {
        const seen = new Set();
        const options = [el('option', {attributes: {value: ''}, children: 'Any project'})];
        for (const project of projects) {
            const projectId = projectIdOf(project);
            if (projectId === null || seen.has(projectId)) {
                continue;
            }
            seen.add(projectId);
            options.push(el('option', {
                attributes: {value: String(projectId)},
                children: typeof project?.name === 'string' ? project.name : `Project #${projectId}`,
            }));
        }
        projectSelect.replaceChildren(...options);
        projectSelect.value = preferredProjectId !== null && seen.has(preferredProjectId)
            ? String(preferredProjectId)
            : '';
    }

    function hasInitialFilters() {
        return initialProjectId !== null
            || FILTER_KEYS.some((key) => (params.get(key) ?? '').trim() !== '');
    }

    function readFilters() {
        const filters = {
            projectId: parseEntityId(projectSelect.value),
            projectIdValue: projectIdValueField.input.value.trim(),
            title: titleField.input.value.trim(),
            state: stateField.input.value.trim(),
            priorityMin: priorityMinField.input.value.trim(),
            priorityMax: priorityMaxField.input.value.trim(),
            createdFrom: createdFromField.input.value.trim(),
            createdTo: createdToField.input.value.trim(),
        };
        if (filters.priorityMin !== '' && filters.priorityMax !== ''
            && Number(filters.priorityMin) > Number(filters.priorityMax)) {
            showMessage(searchMessage, 'Minimum priority cannot be greater than maximum priority.');
            return null;
        }
        clearMessage(searchMessage);
        return filters;
    }

    function buildSearchUrl(filters, pageNumber) {
        const queryParams = new URLSearchParams();
        queryParams.set('page', String(pageNumber));
        queryParams.set('perPage', String(PER_PAGE));
        if (filters.projectId !== null) {
            queryParams.set('projectId', String(filters.projectId));
        }
        if (filters.projectIdValue !== '') {
            queryParams.set('projectIdValue', filters.projectIdValue);
        }
        if (filters.title !== '') {
            queryParams.set('q', filters.title);
        }
        if (filters.state !== '') {
            queryParams.set('state', filters.state);
        }
        if (filters.priorityMin !== '') {
            queryParams.set('priorityMin', filters.priorityMin);
        }
        if (filters.priorityMax !== '') {
            queryParams.set('priorityMax', filters.priorityMax);
        }
        if (filters.createdFrom !== '') {
            queryParams.set('createdFrom', filters.createdFrom);
        }
        if (filters.createdTo !== '') {
            queryParams.set('createdTo', filters.createdTo);
        }
        const path = projectApiPath(RoutePath.API_PROJECT_TASK_SEARCH);
        return `${path}?${queryParams.toString()}`;
    }

    async function runSearch(pageNumber) {
        const filters = currentFilters;
        if (filters === null) {
            return;
        }
        const request = ++requestId;
        closePanel();
        clearMessage(searchMessage);
        tableBody.replaceChildren(createStatusRow('Loading tasks…'));
        pagination.loading(pageNumber);
        pagination.element.hidden = false;
        searchButton.disabled = true;

        try {
            const data = await get(buildSearchUrl(filters, pageNumber));
            if (request !== requestId) {
                return;
            }
            const rawTasks = Array.isArray(data?.tasks)
                ? data.tasks
                : Array.isArray(data?.results)
                    ? data.results
                    : Array.isArray(data?.items) ? data.items : [];
            const tasks = rawTasks.map(normalizeTask);
            const total = Number.isSafeInteger(data?.total) && data.total >= 0
                ? data.total
                : tasks.length;
            const perPage = parsePositiveInteger(data?.perPage, PER_PAGE);
            const pageCount = Math.max(1, Math.ceil(total / perPage));
            const responsePage = Math.min(
                parsePositiveInteger(data?.page, pageNumber),
                pageCount,
            );
            pagination.update({page: responsePage, total, perPage});
            if (tasks.length === 0) {
                tableBody.replaceChildren(createStatusRow('No tasks match these filters.'));
                return;
            }
            tableBody.replaceChildren(...tasks.map(createTaskRow));
        } catch (error) {
            if (request !== requestId) {
                return;
            }
            handleApiError(error, searchMessage, navigate);
            tableBody.replaceChildren(createStatusRow('Could not search tasks.'));
            pagination.element.hidden = true;
        } finally {
            if (request === requestId) {
                searchButton.disabled = false;
            }
        }
    }

    function createTaskRow(task) {
        const row = el('tr', {
            className: 'project-search-row',
            attributes: {
                'data-task-id': task.id ?? '',
                tabindex: '0',
            },
            children: [
                el('td', {className: 'project-search-title-cell', children: task.title}),
                el('td', {className: 'project-search-description-cell', children: task.description}),
                el('td', {className: 'project-search-priority-cell', children: task.priority}),
                el('td', {className: 'project-search-created-cell', children: task.created}),
                el('td', {
                    className: 'project-search-project-ids-cell',
                    children: task.projectIds.join(', '),
                }),
                el('td', {className: 'project-search-states-cell', children: task.states.join(', ')}),
            ],
        });
        row.addEventListener('click', () => openTaskPanel(task, row));
        row.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                openTaskPanel(task, row);
            }
        });
        return row;
    }

    function openTaskPanel(task, row) {
        if (task.id === null) {
            return;
        }
        closePanel();
        const panel = createTaskPanel({
            taskId: task.id,
            projectId: currentFilters?.projectId ?? null,
            navigate,
            onClose: () => {
                closePanel();
                if (row.isConnected) {
                    row.focus();
                }
            },
        });
        panelSlot.replaceChildren(panel.element);
        panelSlot.hidden = false;
        workspace.classList.add('projects-search-workspace--with-panel');
    }

    function closePanel() {
        panelSlot.replaceChildren();
        panelSlot.hidden = true;
        workspace.classList.remove('projects-search-workspace--with-panel');
    }

    function resetSearch() {
        projectSelect.value = '';
        for (const field of [
            projectIdValueField,
            titleField,
            stateField,
            priorityMinField,
            priorityMaxField,
            createdFromField,
            createdToField,
        ]) {
            field.input.value = '';
        }
        currentFilters = null;
        requestId++;
        clearMessage(searchMessage);
        tableBody.replaceChildren(createStatusRow(NO_SEARCH_TEXT));
        pagination.element.hidden = true;
        searchButton.disabled = false;
        closePanel();
    }
}

function createStatusRow(text) {
    return el('tr', {
        className: 'project-search-status data-table-status',
        children: el('td', {attributes: {colspan: '6'}, children: text}),
    });
}
