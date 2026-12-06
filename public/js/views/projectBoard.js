/**
 * Project board page: the shared Projects sidebar plus the state board. A card
 * opens the task panel in a third grid column; closing the panel releases the
 * space again. Importing this module has no side effects.
 */
import {get, postJson} from '../api.js';
import {el} from '../dom.js';
import {
    clearMessage,
    createControlField,
    createField,
    createMessageBox,
    isAuthError,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {projectApiPath, RoutePath} from '../routes.js';
import {createProjectBoard, DONE_PAGE_SIZE} from '../projects/board.js';
import {createProjectsSidebar} from '../projects/sidebar.js';
import {createTaskPanel} from '../projects/taskPanel.js';

function parseProjectId(value) {
    const projectId = Number(value);
    return Number.isSafeInteger(projectId) && projectId > 0 ? projectId : null;
}

function boardUrl(projectId, doneOffset = 0) {
    const path = projectApiPath(RoutePath.API_PROJECT_BOARD, {projectId});
    const params = new URLSearchParams({
        doneLimit: String(DONE_PAGE_SIZE),
        doneOffset: String(doneOffset),
    });
    return `${path}?${params}`;
}

/**
 * @param {{
 *   session?: *,
 *   navigate?: (path: string) => void,
 *   query?: URLSearchParams|string,
 * }} [context]
 * @returns {HTMLElement}
 */
export function createProjectBoardView({
    navigate = () => {},
    query = new URLSearchParams(window.location.search),
} = {}) {
    const params = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const projectId = parseProjectId(params.get('project'));
    const sidebar = createProjectsSidebar({activeProjectId: projectId});
    let panel = null;
    let authRedirected = false;

    const board = createProjectBoard({
        onOpenTask: (taskId) => openTask(taskId),
        loadDonePage: (offset) => loadDonePage(offset),
        createTaskForm: projectId === null ? null : createTaskForm(),
    });
    const layout = el('div', {
        className: 'layout project-board-layout',
        attributes: {tabindex: '-1', 'aria-label': 'Project board'},
        children: [sidebar.element, board.element],
    });
    const page = el('section', {
        className: 'page project-board-page',
        children: layout,
    });

    void loadSidebar();
    if (projectId === null) {
        board.setMessage('Choose a project to view its board.');
    } else {
        void loadBoard();
    }

    return page;

    function createTaskForm() {
        const message = createMessageBox();
        const titleField = createField({label: 'Title', name: 'taskTitle'});
        const priorityField = createField({
            label: 'Priority',
            name: 'taskPriority',
            type: 'number',
            value: '5',
        });
        priorityField.input.min = '1';
        priorityField.input.max = '10';
        priorityField.input.step = '1';
        const descriptionControl = el('textarea', {
            className: 'field-input',
            attributes: {name: 'taskDescription', rows: '2'},
        });
        const descriptionField = createControlField({
            label: 'Description',
            name: 'taskDescription',
            control: descriptionControl,
        });
        const submit = el('button', {
            className: 'button button--primary project-board-create-submit',
            attributes: {type: 'submit'},
            children: 'Create task',
        });
        const form = el('form', {
            className: 'form project-board-create-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                el('h2', {className: 'project-board-create-title', children: 'New task'}),
                el('div', {
                    className: 'project-board-create-fields',
                    children: [titleField.wrapper, priorityField.wrapper, descriptionField.wrapper],
                }),
                message,
                submit,
            ],
        });

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            clearMessage(message);
            const title = titleField.input.value.trim();
            const priority = Number(priorityField.input.value);
            const errors = {
                title: title === '' ? 'Enter a title.' : null,
                priority: Number.isInteger(priority) && priority >= 1 && priority <= 10
                    ? null
                    : 'Priority must be between 1 and 10.',
            };
            setFieldErrors({title: titleField, priority: priorityField}, errors);
            if (Object.values(errors).some(Boolean) || submit.disabled) {
                return;
            }
            void createTask({
                title,
                description: descriptionControl.value,
                priority,
                projectIds: [projectId],
            }, form, priorityField, message, submit);
        });

        return form;
    }

    async function createTask(body, form, priorityField, message, submit) {
        submit.disabled = true;
        try {
            await postJson(RoutePath.API_PROJECT_TASKS, body);
            form.reset();
            priorityField.input.value = '5';
            showMessage(message, 'Task created.', 'success');
            await loadBoard();
            await loadSidebar();
        } catch (error) {
            if (isAuthError(error)) {
                redirectToLogin();
            } else {
                showMessage(message, messageForStatus(error?.status ?? 0));
            }
        } finally {
            submit.disabled = false;
        }
    }

    function redirectToLogin() {
        if (authRedirected) {
            return;
        }
        authRedirected = true;
        navigate(RoutePath.LOGIN);
    }

    function showError(error, conflictMessage = undefined) {
        if (isAuthError(error)) {
            redirectToLogin();
            return;
        }
        board.setMessage(messageForStatus(error?.status ?? 0, conflictMessage));
    }

    async function loadSidebar() {
        try {
            const data = await get(RoutePath.API_PROJECTS);
            sidebar.setProjects(data?.owned, data?.assigned);
        } catch (error) {
            showError(error);
        }
    }

    async function loadBoard() {
        if (projectId === null) {
            return;
        }
        board.setLoading();
        try {
            const data = await get(boardUrl(projectId, 0));
            board.render(data);
        } catch (error) {
            showError(error);
        }
    }

    async function loadDonePage(offset) {
        try {
            return await get(boardUrl(projectId, offset));
        } catch (error) {
            showError(error);
            return null;
        }
    }

    function openTask(taskId) {
        const parsedTaskId = parseProjectId(taskId);
        if (parsedTaskId === null) {
            return;
        }
        if (panel !== null) {
            panel.close();
        }
        panel = createTaskPanel({
            taskId: parsedTaskId,
            projectId,
            navigate,
            onClose: () => {
                panel = null;
                layout.classList.remove('project-board-layout--panel-open');
            },
            onChanged: () => {
                void loadBoard();
                void loadSidebar();
            },
        });
        layout.append(panel.element);
        layout.classList.add('project-board-layout--panel-open');
        panel.element.focus({preventScroll: true});
    }
}
