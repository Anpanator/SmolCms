import {assertEqual, assertTrue, settle} from './assert.js';
import {mockFetch, submitForm, useFetch} from './mocks.js';
import {createTaskPanel} from '../../public/js/projects/taskPanel.js';

const STATES = [
    {id: 11, name: 'TODO', kind: 'todo', position: 2},
    {id: 12, name: 'WIP', kind: 'wip', position: 3},
    {id: 15, name: 'Done', kind: 'done', position: 5},
    {id: 16, name: 'Rejected', kind: 'rejected', position: 6},
];

function taskDetail({
    stateId = 11,
    stateName = 'TODO',
    dependencies = null,
    dependents = null,
} = {}) {
    return {
        task: {
            id: 101,
            title: 'Ship the board',
            description: 'Build the board and panel.',
            priority: 7,
            created: '2026-12-01T10:00:00Z',
            memberships: [{
                projectId: 1,
                projectName: 'Alpha',
                projectIdValue: 'ALP-101',
                stateId,
                stateName,
                states: STATES,
            }],
            availableFields: [
                {id: 21, projectId: 1, name: 'Notes', fieldType: 'text', options: null, required: 0, position: 0},
                {id: 22, projectId: 1, name: 'Estimate', fieldType: 'number', options: null, required: 0, position: 1},
                {id: 23, projectId: 1, name: 'Due', fieldType: 'date', options: null, required: 0, position: 2},
                {
                    id: 24,
                    projectId: 1,
                    name: 'Kind',
                    fieldType: 'select',
                    options: 'bug,feature',
                    required: 0,
                    position: 3,
                },
                {id: 25, projectId: 1, name: 'Blocked', fieldType: 'checkbox', options: null, required: 0, position: 4},
            ],
            fieldValues: [
                {fieldId: 21, value: 'note value'},
                {fieldId: 22, value: '5'},
                {fieldId: 23, value: '2026-12-31'},
                {fieldId: 24, value: 'bug'},
                {fieldId: 25, value: '1'},
            ],
            dependencies: dependencies ?? [{
                taskId: 102,
                title: 'Blocker',
                projectIdValue: 'ALP-2',
                projects: [{projectId: 2, projectName: 'Beta', projectIdValue: 'ALP-2'}],
            }],
            dependents: dependents ?? [],
        },
    };
}

function taskCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
    ));
}

function stateCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/projects/1/tasks/101/state'
    ));
}

function commentCalls(fetchMock, method = null) {
    return fetchMock.calls.filter((call) => {
        if (new URL(call.url, 'http://localhost').pathname !== '/api/projects/tasks/101/comments') {
            return false;
        }
        return method === null || call.options.method === method;
    });
}

function commentItemCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        /^\/api\/projects\/tasks\/101\/comments\/\d+$/.test(new URL(call.url, 'http://localhost').pathname)
    ));
}

function taskComment(overrides = {}) {
    return {
        id: 201,
        taskId: 101,
        authorId: 7,
        authorDisplayName: 'Alice',
        body: 'First comment',
        created: '2026-12-06 10:00:00',
        updated: '2026-12-06 10:00:00',
        edited: false,
        canEdit: true,
        canDelete: true,
        ...overrides,
    };
}

async function mountPanel(handler, {
    onChanged = () => {},
    onClose = () => {},
    navigate = () => {},
    onOpenTask = null,
} = {}) {
    const fetchMock = mockFetch(handler);
    const restore = useFetch(fetchMock);
    const panel = createTaskPanel({
        taskId: 101,
        projectId: 1,
        navigate,
        onOpenTask,
        onChanged,
        onClose,
    });
    document.getElementById('test-fixture').append(panel.element);
    await settle();
    return {
        panel,
        fetchMock,
        restore() {
            if (panel.element.isConnected) {
                panel.element.remove();
            }
            document.querySelectorAll('.modal-backdrop').forEach((modal) => modal.remove());
            restore();
        },
    };
}

export async function testPanelRendersCoreDetailsAndDynamicFields() {
    const {panel, fetchMock, restore} = await mountPanel(() => ({status: 200, body: taskDetail()}));
    try {
        assertEqual(panel.element.querySelector('.project-task-panel-title').textContent, 'Task ALP-101');
        const fieldsTable = panel.element.querySelector('.project-task-fields-table');
        assertTrue(fieldsTable !== null, 'task fields should be rendered as a table');
        assertTrue(
            panel.element.querySelector('.project-task-edit-form').firstElementChild === fieldsTable,
            'the fields table should appear above the title',
        );
        assertEqual(
            [...fieldsTable.querySelectorAll('th')].map((cell) => cell.textContent).join('|'),
            'Task ID|Project ID|Created|Priority (1 = highest)|Notes|Estimate|Due|Kind|Blocked',
        );
        const fieldRows = fieldsTable.querySelectorAll('.project-task-field-row');
        assertEqual(
            fieldRows[0].querySelector('.project-task-field-value').textContent,
            '101',
            'the Task ID row should keep only the numeric task ID',
        );
        assertEqual(
            fieldRows[1].querySelector('.project-task-field-value').textContent,
            'ALP-101',
            'the Project ID should have its own field-table row',
        );
        assertEqual(
            fieldRows[2].querySelector('.project-task-field-value').textContent,
            '2026-12-01T10:00:00Z',
        );
        assertEqual(fieldsTable.querySelector('input[name="priority"]').value, '7');
        assertEqual(panel.element.querySelector('input[name="title"]').value, 'Ship the board');
        assertEqual(panel.element.querySelector('textarea[name="description"]').value, 'Build the board and panel.');

        const membership = panel.element.querySelector('.project-task-membership[data-project-id="1"]');
        assertEqual(membership.querySelector('.project-task-project-id').textContent, 'ALP-101');
        assertEqual(membership.querySelector('.project-task-state-name').textContent, 'TODO');
        const stateSelect = membership.querySelector('.project-task-state-select');
        assertEqual(stateSelect.value, '11');
        assertEqual(
            [...stateSelect.options].map((option) => option.textContent).join('|'),
            'TODO|WIP|Done|Rejected',
            'the state control should offer the project states',
        );

        assertEqual(panel.element.querySelector('[data-field-id="21"] input').value, 'note value');
        assertEqual(panel.element.querySelector('[data-field-id="22"] input').type, 'number');
        assertEqual(panel.element.querySelector('[data-field-id="22"] input').value, '5');
        assertEqual(panel.element.querySelector('[data-field-id="23"] input').type, 'date');
        assertEqual(panel.element.querySelector('[data-field-id="23"] input').value, '2026-12-31');
        const select = panel.element.querySelector('[data-field-id="24"] select');
        assertEqual(select.value, 'bug');
        assertEqual([...select.options].map((option) => option.value).join('|'), '|bug|feature');
        const checkbox = panel.element.querySelector('[data-field-id="25"] input');
        assertEqual(checkbox.type, 'checkbox');
        assertEqual(checkbox.checked, true);

        assertTrue(
            panel.element.querySelector('.project-task-dependency').textContent.includes('ALP-2 Blocker'),
            'dependencies should show the task and project ID',
        );
        const dependencyLink = panel.element.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-link',
        );
        assertTrue(dependencyLink !== null, 'the dependency title should be a link');
        assertEqual(dependencyLink.textContent, 'Blocker');
        assertEqual(dependencyLink.getAttribute('href'), '/projects/board?project=2&task=102');
        assertEqual(taskCalls(fetchMock).length, 1, 'the panel should fetch the task detail exactly once');
    } finally {
        restore();
    }
}

export async function testDependencyLinkPrefersTheActiveProject() {
    const dependencies = [{
        taskId: 104,
        title: 'Shared blocker',
        projectIdValue: 'BET-4',
        projects: [
            {projectId: 2, projectName: 'Beta', projectIdValue: 'BET-4'},
            {projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-4'},
        ],
    }];
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependencies}),
    }));
    try {
        const label = panel.element.querySelector('.project-task-dependency[data-task-id="104"]');
        assertTrue(label.textContent.includes('ALP-4 Shared blocker'), 'the active project ID should be shown');
        assertEqual(
            label.querySelector('.project-task-dependency-link').getAttribute('href'),
            '/projects/board?project=1&task=104',
        );
    } finally {
        restore();
    }
}

export async function testDependentsRenderAsLinksAndTaskLinksUseTheCallback() {
    const dependents = [{
        taskId: 103,
        title: 'Blocked task',
        projectIdValue: 'ALP-3',
        projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-3'}],
    }];
    const opened = [];
    const {panel, restore} = await mountPanel((url) => {
        if (new URL(url, 'http://localhost').pathname === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail({dependents})};
        }
        return {status: 204};
    }, {onOpenTask: (task) => opened.push(task)});
    try {
        const section = panel.element.querySelector('.project-task-dependent-section');
        assertTrue(section !== null, 'the panel should render blocked tasks');
        assertEqual(section.querySelector('.project-task-section-title').textContent, 'Blocked tasks');
        const item = section.querySelector('.project-task-dependent[data-task-id="103"]');
        assertTrue(
            item.textContent.includes('ALP-3 Blocked task'),
            'blocked tasks should show the project ID and title',
        );
        const link = item.querySelector('.project-task-dependent-link');
        assertEqual(link.getAttribute('href'), '/projects/board?project=1&task=103');

        let event = new MouseEvent('click', {bubbles: true, cancelable: true, button: 0});
        link.dispatchEvent(event);
        assertTrue(event.defaultPrevented, 'a task link should stay inside the task panel');
        assertEqual(opened.length, 1, 'a blocked-task link should open through the callback');
        assertEqual(opened[0].taskId, 103);
        assertEqual(opened[0].projectId, 1);

        const dependencyLink = panel.element.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-link',
        );
        event = new MouseEvent('click', {bubbles: true, cancelable: true, button: 0});
        dependencyLink.dispatchEvent(event);
        assertTrue(event.defaultPrevented, 'a dependency link should stay inside the task panel');
        assertEqual(opened.length, 2, 'a dependency link should open through the callback');
        assertEqual(opened[1].taskId, 102);
    } finally {
        restore();
    }
}

export async function testDescriptionIsNotResizableAndGrowsWithContent() {
    const {panel, restore} = await mountPanel(() => ({status: 200, body: taskDetail()}));
    try {
        const description = panel.element.querySelector('textarea[name="description"]');
        assertEqual(getComputedStyle(description).resize, 'none', 'the description should not be resizable');
        const initialHeight = Number.parseFloat(description.style.height);
        assertTrue(Number.isFinite(initialHeight) && initialHeight > 0, 'the description should start with a height');

        description.value = 'Long description.\n'.repeat(20);
        description.dispatchEvent(new Event('input', {bubbles: true}));
        const grownHeight = Number.parseFloat(description.style.height);
        assertTrue(grownHeight > initialHeight, 'the description should grow with its content');

        description.value = 'Short.';
        description.dispatchEvent(new Event('input', {bubbles: true}));
        assertTrue(
            Number.parseFloat(description.style.height) < grownHeight,
            'the description should shrink when content is removed',
        );
    } finally {
        restore();
    }
}


export async function testPanelUpdatesStateAndRefreshesTheTask() {
    let stateId = 11;
    let changed = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            stateId = JSON.parse(options.body).stateId;
            return {status: 204};
        }
        if (parsed.pathname === '/api/projects/tasks/101') {
            const stateName = STATES.find((state) => state.id === stateId)?.name ?? 'TODO';
            return {status: 200, body: taskDetail({stateId, stateName})};
        }
        return {status: 204};
    }, {onChanged: () => {
        changed++;
    }});
    try {
        const select = panel.element.querySelector('.project-task-state-select');
        select.value = '12';
        panel.element.querySelector('.project-task-state-button').click();
        await settle();

        const calls = stateCalls(fetchMock);
        assertEqual(calls.length, 1, 'the state control should post once');
        assertEqual(calls[0].options.method, 'POST');
        assertEqual(JSON.parse(calls[0].options.body).stateId, 12);
        assertEqual(changed, 1, 'a state change should notify the board');
        assertEqual(
            panel.element.querySelector('.project-task-state-name').textContent,
            'WIP',
            'the panel should reload after the state change',
        );
        assertEqual(panel.element.querySelector('.project-task-state-select').value, '12');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Task state updated.');
        assertTrue(panel.element.querySelector('.form-message').classList.contains('form-message--success'));
    } finally {
        restore();
    }
}

export async function testPanelShowsBlockedStateTransitions() {
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 409};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        panel.element.querySelector('.project-task-state-select').value = '12';
        panel.element.querySelector('.project-task-state-button').click();
        await settle();

        assertEqual(stateCalls(fetchMock).length, 1);
        const message = panel.element.querySelector('.form-message');
        assertEqual(
            message.textContent,
            'This transition is blocked by unfinished dependencies.',
            'a blocked transition should explain the dependency gate',
        );
        assertTrue(message.classList.contains('form-message--error'));
    } finally {
        restore();
    }
}

export async function testPanelEditSavesCoreAndDynamicFieldValues() {
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 204};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const form = panel.element.querySelector('.project-task-edit-form');
        form.querySelector('input[name="title"]').value = 'Updated title';
        form.querySelector('textarea[name="description"]').value = 'Updated description';
        form.querySelector('input[name="priority"]').value = '8';
        form.querySelector('[data-field-id="21"] input').value = 'updated note';
        form.querySelector('[data-field-id="22"] input').value = '8';
        form.querySelector('[data-field-id="23"] input').value = '2027-01-01';
        form.querySelector('[data-field-id="24"] select').value = 'feature';
        form.querySelector('[data-field-id="25"] input').checked = false;

        await submitForm(form);

        const patch = taskCalls(fetchMock).find((call) => call.options.method === 'PATCH');
        assertTrue(patch !== undefined, 'saving should PATCH the task endpoint');
        const body = JSON.parse(patch.options.body);
        assertEqual(body.title, 'Updated title');
        assertEqual(body.description, 'Updated description');
        assertEqual(body.priority, 8);
        const values = body.fieldValues;
        assertEqual(values['21'], 'updated note');
        assertEqual(values['22'], '8');
        assertEqual(values['23'], '2027-01-01');
        assertEqual(values['24'], 'feature');
        assertEqual(values['25'], '0');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Task updated.');
    } finally {
        restore();
    }
}

export async function testPanelDependencyAndProjectControlsCallTheRightEndpoints() {
    const {panel, fetchMock, restore} = await mountPanel((url) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const dependencyForm = panel.element.querySelector('.project-task-dependency-form');
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        await submitForm(dependencyForm);
        let call = fetchMock.calls.find((item) => (
            new URL(item.url, 'http://localhost').pathname === '/api/projects/tasks/101/dependencies'
        ));
        assertTrue(call !== undefined, 'adding a dependency should use the dependencies endpoint');
        assertEqual(call.options.method, 'POST');
        assertEqual(JSON.parse(call.options.body).dependsOnTaskId, 103);

        panel.element.querySelector('.project-task-dependency[data-task-id="102"] .project-task-dependency-remove')
            .click();
        await settle();
        call = fetchMock.calls.find((item) => (
            new URL(item.url, 'http://localhost').pathname === '/api/projects/tasks/101/dependencies/remove'
        ));
        assertTrue(call !== undefined, 'removing a dependency should use the remove endpoint');
        assertEqual(JSON.parse(call.options.body).dependsOnTaskId, 102);

        panel.element.querySelector('.project-task-project-remove').click();
        await settle();
        call = fetchMock.calls.find((item) => (
            new URL(item.url, 'http://localhost').pathname === '/api/projects/tasks/101/projects/remove'
        ));
        assertTrue(call !== undefined, 'removing a project should use the project remove endpoint');
        assertEqual(JSON.parse(call.options.body).projectId, 1);

        const projectForm = panel.element.querySelector('.project-task-project-form');
        projectForm.querySelector('input[name="projectId"]').value = '2';
        await submitForm(projectForm);
        call = fetchMock.calls.find((item) => (
            new URL(item.url, 'http://localhost').pathname === '/api/projects/tasks/101/projects'
        ));
        assertTrue(call !== undefined, 'adding a project should use the projects endpoint');
        assertEqual(JSON.parse(call.options.body).projectId, 2);
    } finally {
        restore();
    }
}

export async function testPanelDeletesAfterConfirmationAndCloses() {
    let closes = 0;
    let changes = 0;
    const {panel, fetchMock, restore} = await mountPanel((url) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    }, {
        onClose: () => {
            closes++;
        },
        onChanged: () => {
            changes++;
        },
    });
    try {
        panel.element.querySelector('.project-task-delete').click();
        assertTrue(document.querySelector('.confirm-dialog') !== null, 'deleting should ask for confirmation');
        document.querySelector('.confirm-dialog .button--primary').click();
        await settle();

        const call = fetchMock.calls.find((item) => item.options.method === 'DELETE');
        assertTrue(call !== undefined, 'confirming should delete the task');
        assertEqual(new URL(call.url, 'http://localhost').pathname, '/api/projects/tasks/101');
        assertEqual(changes, 1, 'deleting should refresh the board');
        assertEqual(closes, 1, 'deleting should close the panel');
        assertEqual(panel.element.isConnected, false);
    } finally {
        restore();
    }
}

export async function testPanelRendersCommentsAndAddsOne() {
    let comments = [taskComment()];
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            if (options.method === 'POST') {
                const body = JSON.parse(options.body).body;
                const created = taskComment({
                    id: 202,
                    authorId: 8,
                    authorDisplayName: 'Bob',
                    body,
                    created: '2026-12-06 11:00:00',
                    updated: '2026-12-06 11:00:00',
                });
                comments = [...comments, created];
                return {status: 201, body: created};
            }
            return {status: 200, body: {comments}};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        assertEqual(commentCalls(fetchMock, 'GET').length, 1, 'the panel should load comments');
        const items = panel.element.querySelectorAll('.project-task-comment');
        assertEqual(items.length, 1, 'the existing comment should be rendered');
        assertEqual(items[0].querySelector('.project-task-comment-author').textContent, 'Alice');
        assertEqual(items[0].querySelector('.project-task-comment-body').textContent, 'First comment');
        assertTrue(items[0].querySelector('.project-task-comment-edit') !== null);
        assertTrue(items[0].querySelector('.project-task-comment-delete') !== null);

        const form = panel.element.querySelector('.project-task-comment-form');
        form.querySelector('textarea[name="body"]').value = 'Second comment';
        await submitForm(form);

        const posts = commentCalls(fetchMock, 'POST');
        assertEqual(posts.length, 1, 'adding a comment should POST once');
        assertEqual(JSON.parse(posts[0].options.body).body, 'Second comment');
        assertEqual(
            panel.element.querySelector('.project-task-comment-form textarea').value,
            '',
            'the input should be cleared after a successful add',
        );
        const rendered = panel.element.querySelectorAll('.project-task-comment');
        assertEqual(rendered.length, 2, 'the list should reload with the new comment');
        assertEqual(rendered[1].querySelector('.project-task-comment-body').textContent, 'Second comment');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Comment added.');
    } finally {
        restore();
    }
}

export async function testPanelEditsAndDeletesOwnComment() {
    let comments = [taskComment()];
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments}};
        }
        if (path === '/api/projects/tasks/101/comments/201') {
            if (options.method === 'PATCH') {
                comments = [taskComment({
                    body: JSON.parse(options.body).body,
                    updated: '2026-12-06 12:00:00',
                    edited: true,
                })];
                return {status: 200, body: comments[0]};
            }
            if (options.method === 'DELETE') {
                comments = [];
                return {status: 204};
            }
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        panel.element.querySelector('.project-task-comment-edit').click();
        await settle();

        const editForm = panel.element.querySelector('.project-task-comment-edit-form');
        assertTrue(editForm !== null, 'editing should replace the comment with a form');
        const textarea = editForm.querySelector('textarea');
        assertEqual(textarea.value, 'First comment');
        textarea.value = 'Edited comment';
        await submitForm(editForm);

        const patches = commentItemCalls(fetchMock).filter((call) => call.options.method === 'PATCH');
        assertEqual(patches.length, 1, 'saving an edit should PATCH once');
        assertEqual(
            new URL(patches[0].url, 'http://localhost').pathname,
            '/api/projects/tasks/101/comments/201',
        );
        assertEqual(JSON.parse(patches[0].options.body).body, 'Edited comment');
        assertEqual(
            panel.element.querySelector('.project-task-comment-body').textContent,
            'Edited comment',
            'the list should reload with the edited body',
        );
        assertTrue(
            panel.element.querySelector('.project-task-comment-date').textContent.includes('edited'),
            'an edited comment should show its update time',
        );

        panel.element.querySelector('.project-task-comment-delete').click();
        assertTrue(document.querySelector('.confirm-dialog') !== null, 'deleting should ask for confirmation');
        document.querySelector('.confirm-dialog .button--primary').click();
        await settle();

        const deletes = commentItemCalls(fetchMock).filter((call) => call.options.method === 'DELETE');
        assertEqual(deletes.length, 1, 'confirming should delete the comment');
        assertEqual(panel.element.querySelectorAll('.project-task-comment').length, 0);
        assertEqual(
            panel.element.querySelector('.project-task-comments-status').textContent,
            'No comments yet.',
        );
    } finally {
        restore();
    }
}

export async function testPanelHidesCommentActionsForOtherAuthors() {
    const {panel, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {
                status: 200,
                body: {comments: [taskComment({canEdit: false, canDelete: false})]},
            };
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        assertTrue(panel.element.querySelector('.project-task-comment-body') !== null);
        assertEqual(panel.element.querySelector('.project-task-comment-edit'), null);
        assertEqual(panel.element.querySelector('.project-task-comment-delete'), null);
    } finally {
        restore();
    }
}

export async function testPanelRedirectsOnUnauthorizedMutations() {
    const navigateCalls = [];
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 401};
        }
        return {status: 200, body: taskDetail()};
    }, {navigate: (path) => navigateCalls.push(path)});
    try {
        const form = panel.element.querySelector('.project-task-edit-form');
        await submitForm(form);
        assertEqual(navigateCalls.join('|'), '/login', 'a 401 on a mutation should navigate to login');
    } finally {
        restore();
    }
}
