import {assertEqual, assertTrue, settle} from './assert.js';
import {mockFetch, submitForm, useFetch} from './mocks.js';
import {createTaskPanel} from '../../public/js/projects/taskPanel.js';

const STATES = [
    {id: 11, name: 'TODO', kind: 'todo', position: 2},
    {id: 12, name: 'WIP', kind: 'wip', position: 3},
    {id: 15, name: 'Done', kind: 'done', position: 5},
];

function taskDetail({stateId = 11, stateName = 'TODO', dependencies = null} = {}) {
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
            dependencies: dependencies ?? [
                {taskId: 102, title: 'Blocker', projectIdValue: 'ALP-2'},
            ],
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

async function mountPanel(handler, {onChanged = () => {}, onClose = () => {}, navigate = () => {}} = {}) {
    const fetchMock = mockFetch(handler);
    const restore = useFetch(fetchMock);
    const panel = createTaskPanel({
        taskId: 101,
        projectId: 1,
        navigate,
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
        assertEqual(panel.element.querySelector('input[name="title"]').value, 'Ship the board');
        assertEqual(panel.element.querySelector('textarea[name="description"]').value, 'Build the board and panel.');
        assertEqual(panel.element.querySelector('input[name="priority"]').value, '7');
        assertEqual(
            panel.element.querySelector('.project-task-meta-item .project-task-meta-value').textContent,
            '101',
        );
        assertTrue(
            panel.element.textContent.includes('2026-12-01T10:00:00Z'),
            'the created date should be displayed',
        );

        const membership = panel.element.querySelector('.project-task-membership[data-project-id="1"]');
        assertEqual(membership.querySelector('.project-task-project-id').textContent, 'ALP-101');
        assertEqual(membership.querySelector('.project-task-state-name').textContent, 'TODO');
        const stateSelect = membership.querySelector('.project-task-state-select');
        assertEqual(stateSelect.value, '11');
        assertEqual(
            [...stateSelect.options].map((option) => option.textContent).join('|'),
            'TODO|WIP|Done',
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
        assertEqual(taskCalls(fetchMock).length, 1, 'the panel should fetch the task detail exactly once');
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
        const values = Object.fromEntries(body.fieldValues.map((entry) => [String(entry.fieldId), entry.value]));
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
        assertEqual(JSON.parse(call.options.body).taskId, 103);

        panel.element.querySelector('.project-task-dependency[data-task-id="102"] .project-task-dependency-remove')
            .click();
        await settle();
        call = fetchMock.calls.find((item) => (
            new URL(item.url, 'http://localhost').pathname === '/api/projects/tasks/101/dependencies/remove'
        ));
        assertTrue(call !== undefined, 'removing a dependency should use the remove endpoint');
        assertEqual(JSON.parse(call.options.body).taskId, 102);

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
