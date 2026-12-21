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
    fieldOptionsOf,
    fieldTypeOf,
    handleApiError,
    normalizeProjectDetail,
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
 *   query?: URLSearchParams|string,
 *   navigate?: (path: string) => *,
 *   signal?: AbortSignal|null,
 *   onCleanup?: (cleanup: () => void) => void,
 *   onBeforeNavigate?: (guard: Function) => void,
 * }} [context]
 */
export function createProjectSearchView({
    session,
    query = new URLSearchParams(window.location.search),
    navigate = () => {},
    signal = null,
    onCleanup = () => {},
    onBeforeNavigate = () => {},
} = {}) {
    const isStale = () => signal?.aborted === true;
    const params = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const initialPage = parsePositiveInteger(params.get('page'), 1);
    const initialProjectId = parseEntityId(params.get('project') ?? params.get('projectId'));
    const initialFieldValues = readFieldValuesFromParams(params);
    const sidebar = createProjectsSidebar({owned: [], assigned: [], activeProjectId: null});

    const projectSelect = el('select', {
        className: 'field-input',
        attributes: {name: 'projectId'},
        children: el('option', {attributes: {value: ''}, children: 'Any project'}),
    });
    const projectField = createControlField({label: 'Project', name: 'projectId', control: projectSelect});
    const customFieldsGrid = el('div', {className: 'project-search-custom-fields-grid'});
    const customFieldsFieldset = el('fieldset', {
        className: 'project-search-custom-fields',
        attributes: {hidden: 'hidden'},
        children: [
            el('legend', {className: 'project-search-custom-fields-title', children: 'Project fields'}),
            customFieldsGrid,
        ],
    });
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
        priorityField.input.title = '1 is the highest priority, 10 the lowest.';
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
            customFieldsFieldset,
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
            void runSearch(page);
        }
    });
    pagination.element.hidden = true;
    pagination.element.setAttribute('aria-label', 'Task result pages');

    const panelSlot = el('aside', {
        className: 'projects-search-panel-slot',
        attributes: {'aria-label': 'Task details'},
    });
    panelSlot.hidden = true;
    panelSlot.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('.project-task-close') !== null) {
            panelActionId++;
        }
    });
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
    let customFieldEntries = [];
    let customFieldsRequestId = 0;
    let panel = null;
    let panelRow = null;
    let panelActionId = 0;

    filterForm.addEventListener('submit', (event) => {
        event.preventDefault();
        void submitSearch();
    });
    projectSelect.addEventListener('change', () => {
        void loadCustomFields(parseEntityId(projectSelect.value));
    });
    resetButton.addEventListener('click', () => void resetSearch());

    onCleanup(cleanupView);
    onBeforeNavigate(guardNavigation);
    void loadProjects();
    return page;

    function cleanupView() {
        panelActionId++;
        requestId++;
        customFieldsRequestId++;
        panel?.cancel();
        panel = null;
        panelRow = null;
    }

    function guardNavigation(target) {
        const currentPanel = panel;
        if (currentPanel === null) {
            return true;
        }
        const operation = panelActionId;
        return currentPanel.flush({discardAction: () => navigate(target)}).then((saved) => {
            // DELETE and other panel actions invalidate navigations that were
            // already pending when they started, just as they invalidate selections.
            return saved && operation === panelActionId;
        });
    }

    async function submitSearch() {
        const filters = readFilters();
        if (filters !== null) {
            await runSearch(1, filters);
        }
    }

    async function loadProjects() {
        try {
            const data = await get(RoutePath.API_PROJECTS, {signal});
            if (isStale()) {
                return;
            }
            const {owned, assigned} = normalizeProjectList(data);
            sidebar.setProjects(owned, assigned);
            populateProjectOptions([...owned, ...assigned], initialProjectId);
            const selectedProjectId = parseEntityId(projectSelect.value);
            if (selectedProjectId !== null) {
                await loadCustomFields(selectedProjectId, initialFieldValues);
                if (isStale()) {
                    return;
                }
            }
            if (hasInitialFilters()) {
                const filters = readFilters();
                if (filters !== null) {
                    await runSearch(initialPage, filters);
                }
            }
        } catch (error) {
            if (isStale()) {
                return;
            }
            handleApiError(error, searchMessage);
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
        return parseEntityId(projectSelect.value) !== null
            || FILTER_KEYS.some((key) => (params.get(key) ?? '').trim() !== '')
            || Object.keys(initialFieldValues).length > 0;
    }

    async function loadCustomFields(projectId, values = {}) {
        const request = ++customFieldsRequestId;
        clearCustomFields();
        if (projectId === null) {
            return;
        }
        customFieldsFieldset.hidden = false;
        customFieldsGrid.replaceChildren(el('p', {
            className: 'project-search-custom-fields-status',
            children: 'Loading project fields…',
        }));
        try {
            const data = await get(projectApiPath(RoutePath.API_PROJECT, {projectId}), {signal});
            if (isStale() || request !== customFieldsRequestId) {
                return;
            }
            renderCustomFields(normalizeProjectDetail(data).fields, values);
        } catch (error) {
            if (isStale() || request !== customFieldsRequestId) {
                return;
            }
            clearCustomFields();
            handleApiError(error, searchMessage);
        }
    }

    function renderCustomFields(fields, values) {
        customFieldEntries = fields.map((field, index) => createCustomFieldFilter(
            field,
            index,
            values?.[String(field.id)],
        ));
        customFieldsGrid.replaceChildren(...customFieldEntries.map((entry) => entry.wrapper));
        customFieldsFieldset.hidden = customFieldEntries.length === 0;
    }

    function createCustomFieldFilter(field, index, value) {
        const fieldType = fieldTypeOf(field);
        let control;
        if (fieldType === 'select') {
            control = el('select', {
                className: 'field-input',
                children: [
                    el('option', {attributes: {value: ''}, children: 'Any'}),
                    ...fieldOptionsOf(field).map((option) => el('option', {
                        attributes: {value: option},
                        children: option,
                    })),
                ],
            });
        } else if (fieldType === 'checkbox') {
            control = el('select', {
                className: 'field-input',
                children: [
                    el('option', {attributes: {value: ''}, children: 'Any'}),
                    el('option', {attributes: {value: '1'}, children: 'Checked'}),
                    el('option', {attributes: {value: '0'}, children: 'Unchecked'}),
                ],
            });
        } else {
            const type = fieldType === 'number' || fieldType === 'date' ? fieldType : 'search';
            control = el('input', {className: 'field-input', attributes: {type}});
        }
        control.value = value === undefined || value === null ? '' : String(value);
        const name = `fieldFilter-${field.id ?? index}`;
        const fieldControl = createControlField({
            label: String(field.name ?? `Field ${index + 1}`),
            name,
            control,
            className: 'field project-search-custom-field',
        });
        fieldControl.wrapper.setAttribute('data-field-id', field.id ?? '');
        return {
            fieldId: field.id,
            wrapper: fieldControl.wrapper,
            control: fieldControl.control,
        };
    }

    function clearCustomFields() {
        customFieldEntries = [];
        customFieldsGrid.replaceChildren();
        customFieldsFieldset.hidden = true;
    }

    function readCustomFieldValues() {
        const fieldValues = {};
        for (const entry of customFieldEntries) {
            const value = String(entry.control.value ?? '').trim();
            if (entry.fieldId !== undefined && entry.fieldId !== null && value !== '') {
                fieldValues[entry.fieldId] = value;
            }
        }
        return fieldValues;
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
            fieldValues: readCustomFieldValues(),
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
        for (const [fieldId, value] of Object.entries(filters.fieldValues)) {
            queryParams.set(`fieldValues[${fieldId}]`, value);
        }
        const path = projectApiPath(RoutePath.API_PROJECT_TASK_SEARCH);
        return `${path}?${queryParams.toString()}`;
    }

    async function runSearch(pageNumber, filters = currentFilters) {
        if (filters === null) {
            return;
        }
        const focusTarget = document.activeElement;
        const operation = ++panelActionId;
        const closed = await closePanel({
            notify: false,
            discardAction: () => runSearch(pageNumber, filters),
        });
        if (!closed || operation !== panelActionId || isStale()) {
            return;
        }
        currentFilters = filters;
        const request = ++requestId;
        clearMessage(searchMessage);
        tableBody.replaceChildren(createStatusRow('Loading tasks…'));
        pagination.loading(pageNumber);
        pagination.element.hidden = false;
        searchButton.disabled = true;

        let requestedPage = pageNumber;
        try {
            while (true) {
                const data = await get(buildSearchUrl(filters, requestedPage), {signal});
                if (isStale() || request !== requestId) {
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
                const responsePage = parsePositiveInteger(data?.page, requestedPage);
                if (total > 0
                    && tasks.length === 0
                    && (requestedPage > pageCount || responsePage > pageCount)
                    && requestedPage !== pageCount) {
                    requestedPage = pageCount;
                    pagination.loading(requestedPage);
                    continue;
                }
                pagination.update({
                    page: Math.min(responsePage, pageCount),
                    total,
                    perPage,
                });
                if (tasks.length === 0) {
                    tableBody.replaceChildren(createStatusRow(
                        total === 0
                            ? 'No tasks match these filters.'
                            : 'No tasks on this page.',
                    ));
                    return;
                }
                tableBody.replaceChildren(...tasks.map(createTaskRow));
                return;
            }
        } catch (error) {
            if (isStale() || request !== requestId) {
                return;
            }
            handleApiError(error, searchMessage);
            tableBody.replaceChildren(createStatusRow('Could not search tasks.'));
            pagination.element.hidden = true;
        } finally {
            if (!isStale() && request === requestId) {
                searchButton.disabled = false;
                if (focusTarget instanceof HTMLElement
                    && focusTarget !== document.body && focusTarget !== document.documentElement) {
                    const target = focusTarget.isConnected ? focusTarget : searchButton;
                    target.focus({preventScroll: true});
                }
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
        row.addEventListener('click', () => void openTaskPanel(task, row));
        row.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                void openTaskPanel(task, row);
            }
        });
        return row;
    }

    async function openTaskPanel(task, row) {
        const operation = ++panelActionId;
        if (task.id === null) {
            return false;
        }
        if (panel !== null && panel.element.isConnected && panelRow === row) {
            panel.keepOpen();
            panel.element.focus({preventScroll: true});
            return true;
        }
        const previousPanel = panel;
        if (previousPanel !== null) {
            const closed = await previousPanel.close({
                notify: false,
                discardAction: () => {
                    if (panel === previousPanel) {
                        panel = null;
                        panelRow = null;
                    }
                    return openTaskPanel(task, row);
                },
            });
            if (!closed || operation !== panelActionId || isStale()) {
                return false;
            }
            if (panel === previousPanel) {
                panel = null;
                panelRow = null;
            }
        }
        if (operation !== panelActionId || isStale()) {
            return false;
        }
        const newPanel = createTaskPanel({
            taskId: task.id,
            projectId: currentFilters?.projectId ?? null,
            signal,
            onDeleteStart: () => {
                if (panel === newPanel) {
                    panelActionId++;
                }
            },
            onClose: () => {
                if (panel === newPanel && row.isConnected) {
                    row.focus({preventScroll: true});
                }
            },
            onTeardown: () => {
                if (panel !== newPanel) {
                    return;
                }
                panel = null;
                panelRow = null;
                clearPanelSlot();
            },
        });
        panel = newPanel;
        panelRow = row;
        panelSlot.replaceChildren(newPanel.element);
        panelSlot.hidden = false;
        workspace.classList.add('projects-search-workspace--with-panel');
        newPanel.element.focus({preventScroll: true});
        return true;
    }

    function clearPanelSlot() {
        panelSlot.replaceChildren();
        panelSlot.hidden = true;
        workspace.classList.remove('projects-search-workspace--with-panel');
    }

    async function closePanel({notify = true, discardAction = null} = {}) {
        const currentPanel = panel;
        if (currentPanel === null) {
            clearPanelSlot();
            return true;
        }
        const closed = await currentPanel.close({notify, discardAction});
        if (!closed) {
            return false;
        }
        if (panel === currentPanel) {
            panel = null;
            panelRow = null;
            clearPanelSlot();
        }
        return true;
    }

    async function resetSearch() {
        const focusTarget = document.activeElement;
        const operation = ++panelActionId;
        const closed = await closePanel({
            notify: false,
            discardAction: () => resetSearch(),
        });
        if (!closed || operation !== panelActionId || isStale()) {
            return;
        }
        projectSelect.value = '';
        customFieldsRequestId++;
        clearCustomFields();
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
        if (focusTarget instanceof HTMLElement
            && focusTarget !== document.body && focusTarget !== document.documentElement) {
            const target = focusTarget.isConnected ? focusTarget : resetButton;
            target.focus({preventScroll: true});
        }
    }
}

function readFieldValuesFromParams(params) {
    const fieldValues = {};
    for (const [key, value] of params) {
        const match = /^fieldValues\[(\d+)\]$/.exec(key);
        if (match !== null && value.trim() !== '') {
            fieldValues[match[1]] = value;
        }
    }
    return fieldValues;
}

function createStatusRow(text) {
    return el('tr', {
        className: 'project-search-status data-table-status',
        children: el('td', {attributes: {colspan: '6'}, children: text}),
    });
}
