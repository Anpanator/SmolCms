import {assertEqual, assertTrue, settle} from './assert.js';
import {assertNoMarkup, deferred, mockFetch, submitForm, useFetch} from './mocks.js';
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
    revision = 1,
    hiddenDependencyCount = 0,
} = {}) {
    return {
        task: {
            id: 101,
            title: 'Ship the board',
            description: 'Build the board and panel.',
            priority: 7,
            revision,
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
                projects: [{
                    projectId: 2,
                    projectName: 'Beta',
                    projectIdValue: 'ALP-2',
                    stateId: 21,
                    stateName: 'WIP',
                    stateKind: 'wip',
                }],
            }],
            dependents: dependents ?? [],
            hiddenDependencyCount,
        },
    };
}

function taskCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
    ));
}

function patchCalls(fetchMock) {
    return taskCalls(fetchMock).filter((call) => call.options.method === 'PATCH');
}

function pathCalls(fetchMock, path, method = null) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === path
        && (method === null || call.options.method === method)
    ));
}

function fillDraft(form, {
    title = 'Draft title',
    description = 'Draft description',
    priority = '3',
    note = 'draft note',
} = {}) {
    form.querySelector('input[name="title"]').value = title;
    form.querySelector('textarea[name="description"]').value = description;
    form.querySelector('input[name="priority"]').value = priority;
    form.querySelector('[data-field-id="21"] input').value = note;
    return form;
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


function simpleDecision(overrides = {}) {
    return {
        type: 'simple',
        status: 'undecided',
        canDecide: true,
        options: [
            {id: 301, label: 'Approve', text: null, position: 0},
            {id: 302, label: 'Reject', text: null, position: 1},
        ],
        chosenOptionId: null,
        decidedById: null,
        decidedByDisplayName: null,
        decidedAt: null,
        ...overrides,
    };
}

function optionsDecision(overrides = {}) {
    return {
        type: 'options',
        status: 'undecided',
        canDecide: true,
        options: [
            {id: 311, label: 'Alpha', text: 'First plan', position: 0},
            {id: 312, label: 'Beta', text: 'Second plan', position: 1},
        ],
        chosenOptionId: null,
        decidedById: null,
        decidedByDisplayName: null,
        decidedAt: null,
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

function openConfirmDialog(button) {
    button.click();
    const dialog = document.querySelector('.modal-backdrop');
    assertTrue(dialog !== null, 'the destructive action should open a confirmation dialog');
    return dialog;
}

function assertConfirmDialog(dialog, messageParts, confirmLabel, cancelLabel) {
    const message = dialog.querySelector('.modal-message').textContent;
    for (const part of messageParts) {
        assertTrue(message.includes(part), `the confirmation should mention ${part}`);
    }
    assertEqual(dialog.querySelector('.modal-actions .button--primary').textContent, confirmLabel);
    assertEqual(dialog.querySelector('.modal-cancel').textContent, cancelLabel);
}

async function confirmOpenDialog(dialog) {
    dialog.querySelector('.modal-actions .button--primary').click();
    await settle();
}

async function dismissOpenDialog(dialog, method) {
    if (method === 'cancel') {
        dialog.querySelector('.modal-cancel').click();
    } else if (method === 'escape') {
        document.dispatchEvent(new KeyboardEvent('keydown', {
            key: 'Escape',
            bubbles: true,
            cancelable: true,
        }));
    } else {
        dialog.click();
    }
    await settle();
    assertEqual(document.querySelector('.modal-backdrop'), null, `${method} should close the dialog`);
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

        const dependencyTable = panel.element.querySelector('.project-task-dependencies-table');
        assertTrue(dependencyTable !== null, 'dependencies should be rendered as a table');
        assertEqual(dependencyTable.getAttribute('aria-label'), 'Dependencies');
        const dependencyHeaders = [...dependencyTable.querySelectorAll('thead th')];
        assertEqual(
            dependencyHeaders.map((cell) => cell.textContent).join('|'),
            'Project ID|Title|State|Actions',
        );
        assertEqual(
            dependencyHeaders.map((cell) => cell.getAttribute('scope')).join('|'),
            'col|col|col|col',
        );
        const dependencyRow = dependencyTable.querySelector(
            'tbody tr.project-task-dependency[data-task-id="102"]',
        );
        assertTrue(dependencyRow !== null, 'each dependency should be a table row');
        assertEqual(dependencyRow.querySelector('th').getAttribute('scope'), 'row');
        assertEqual(dependencyRow.querySelector('th').textContent, 'ALP-2');
        const dependencyLink = dependencyRow.querySelector('.project-task-dependency-link');
        assertTrue(dependencyLink !== null, 'the Project ID should be the task link');
        assertEqual(dependencyLink.textContent, 'ALP-2');
        assertEqual(dependencyLink.getAttribute('href'), '/projects/board?project=2&task=102');
        assertEqual(dependencyRow.querySelector('.project-task-dependency-title').textContent, 'Blocker');
        assertEqual(
            dependencyRow.querySelector('.project-task-dependency-title a'),
            null,
            'the dependency title should not be a link',
        );
        assertEqual(dependencyRow.querySelector('.project-task-dependency-state').textContent, 'WIP');
        assertEqual(taskCalls(fetchMock).length, 1, 'the panel should fetch the task detail exactly once');
    } finally {
        restore();
    }
}

export async function testHostileTaskAndCommentValuesRenderAsText() {
    const hostileTitle = '<script>window.__hostileTask = 1</script> "title"';
    const hostileDescription = '<img src=x onerror="window.__hostileTask = 1"> description';
    const hostileAuthor = '<img src=x onerror="window.__hostileTask = 1"> Alice';
    const hostileBody = '<script>window.__hostileTask = 1</script> & "quoted" <b>bold</b>';
    const hostileDependency = '<script>window.__hostileTask = 1</script> dependency';
    const detail = taskDetail();
    detail.task.title = hostileTitle;
    detail.task.description = hostileDescription;
    detail.task.dependencies[0].title = hostileDependency;
    const {panel, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {
                status: 200,
                body: {comments: [taskComment({authorDisplayName: hostileAuthor, body: hostileBody})]},
            };
        }
        return {status: 200, body: detail};
    });
    try {
        assertEqual(panel.element.querySelector('input[name="title"]').value, hostileTitle);
        assertEqual(panel.element.querySelector('textarea[name="description"]').value, hostileDescription);
        assertEqual(
            panel.element.querySelector('.project-task-dependency-title').textContent,
            hostileDependency,
        );
        assertEqual(
            panel.element.querySelector('.project-task-dependency-title a'),
            null,
            'a hostile dependency title must stay inert text',
        );
        assertEqual(panel.element.querySelector('.project-task-comment-author').textContent, hostileAuthor);
        assertEqual(panel.element.querySelector('.project-task-comment-body').textContent, hostileBody);
        assertNoMarkup(panel.element);
        assertEqual(window.__hostileTask, undefined, 'hostile task values must not execute scripts or handlers');
    } finally {
        restore();
    }
}

export async function testDependencyLinkAndStatePreferTheActiveProject() {
    const dependencies = [{
        taskId: 104,
        title: 'Shared blocker',
        projectIdValue: 'BET-4',
        projects: [
            {
                projectId: 2,
                projectName: 'Beta',
                projectIdValue: 'BET-4',
                stateId: 21,
                stateName: 'Done',
                stateKind: 'done',
            },
            {
                projectId: 1,
                projectName: 'Alpha',
                projectIdValue: 'ALP-4',
                stateId: 14,
                stateName: 'TODO',
                stateKind: 'todo',
            },
        ],
    }];
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependencies}),
    }));
    try {
        const row = panel.element.querySelector('.project-task-dependency[data-task-id="104"]');
        assertEqual(
            row.querySelector('.project-task-dependency-link').textContent,
            'ALP-4',
            'the active project ID should be shown',
        );
        assertEqual(
            row.querySelector('.project-task-dependency-link').getAttribute('href'),
            '/projects/board?project=1&task=104',
        );
        assertEqual(
            row.querySelector('.project-task-dependency-state').textContent,
            'TODO',
            'the state should follow the active project',
        );
    } finally {
        restore();
    }
}

export async function testDependencyStateFallsBackToTheLinkedProject() {
    const dependencies = [{
        taskId: 106,
        title: 'Other project blocker',
        projectIdValue: 'BET-6',
        projects: [{
            projectId: 2,
            projectName: 'Beta',
            projectIdValue: 'BET-6',
            stateId: 22,
            stateName: 'QA',
            stateKind: 'custom',
        }],
    }];
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependencies}),
    }));
    try {
        const row = panel.element.querySelector('.project-task-dependency[data-task-id="106"]');
        assertEqual(row.querySelector('.project-task-dependency-link').textContent, 'BET-6');
        assertEqual(
            row.querySelector('.project-task-dependency-link').getAttribute('href'),
            '/projects/board?project=2&task=106',
        );
        assertEqual(
            row.querySelector('.project-task-dependency-state').textContent,
            'QA',
            'a dependency outside the active project should show its own project state',
        );
    } finally {
        restore();
    }
}

export async function testDependencyUnknownProjectAndStateRenderPlaceholders() {
    const dependencies = [
        {
            taskId: 107,
            title: 'Missing state',
            projectIdValue: 'ALP-7',
            projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-7'}],
        },
        {taskId: 108, title: 'No project', projects: []},
    ];
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependencies}),
    }));
    try {
        const missingState = panel.element.querySelector('.project-task-dependency[data-task-id="107"]');
        assertEqual(missingState.querySelector('th').textContent, 'ALP-7');
        assertTrue(missingState.querySelector('.project-task-dependency-link') !== null);
        assertEqual(missingState.querySelector('.project-task-dependency-state').textContent, '—');

        const noProject = panel.element.querySelector('.project-task-dependency[data-task-id="108"]');
        assertEqual(noProject.querySelector('th').textContent, '—');
        assertEqual(
            noProject.querySelector('.project-task-dependency-link'),
            null,
            'a missing Project ID must not render an empty anchor',
        );
        assertEqual(noProject.querySelector('.project-task-dependency-title').textContent, 'No project');
        assertEqual(noProject.querySelector('.project-task-dependency-state').textContent, '—');
    } finally {
        restore();
    }
}

export async function testDependenciesEmptyStateOmitsTheTable() {
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependencies: []}),
    }));
    try {
        const section = panel.element.querySelector('.project-task-dependency-section');
        assertEqual(section.querySelector('.project-task-dependencies-table'), null);
        assertEqual(section.querySelector('.project-task-empty').textContent, 'No dependencies.');
        assertTrue(section.querySelector('.project-task-dependency-form') !== null);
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

export async function testPanelExplainsDependenciesHiddenFromTheViewer() {
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 409};
        }
        return {status: 200, body: taskDetail({dependencies: [], hiddenDependencyCount: 1})};
    });
    try {
        const note = panel.element.querySelector('.project-task-hidden-dependencies');
        assertTrue(note !== null, 'hidden dependencies should be explained');
        assertEqual(
            note.textContent,
            '1 dependency is not visible to you and blocks transitions into WIP or later states.',
        );
        assertEqual(
            panel.element.querySelector('.project-task-dependency-section .project-task-empty').textContent,
            'No dependencies are visible to you.',
        );
        assertEqual(
            panel.element.querySelectorAll('.project-task-dependencies-table').length,
            0,
            'hidden dependencies must not reveal a related task row',
        );

        panel.element.querySelector('.project-task-state-select').value = '12';
        panel.element.querySelector('.project-task-state-button').click();
        await settle();

        assertEqual(stateCalls(fetchMock).length, 1);
        assertEqual(
            panel.element.querySelector('.form-message').textContent,
            'This transition is blocked by dependencies you cannot see.',
        );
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

        const removeDependency = panel.element.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-remove',
        );
        assertEqual(removeDependency.textContent, 'Remove');
        assertEqual(removeDependency.getAttribute('aria-label'), 'Remove dependency ALP-2');
        let dialog = openConfirmDialog(removeDependency);
        assertConfirmDialog(
            dialog,
            ['Blocker', 'ALP-2', 'Ship the board', 'deletes the dependency'],
            'Remove dependency',
            'Keep dependency',
        );
        assertTrue(removeDependency.disabled, 'the dependency control should be guarded while confirmation is pending');
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101/dependencies/remove', 'POST').length, 0);
        await confirmOpenDialog(dialog);
        call = fetchMock.calls.find((item) => (
            new URL(item.url, 'http://localhost').pathname === '/api/projects/tasks/101/dependencies/remove'
        ));
        assertTrue(call !== undefined, 'removing a dependency should use the remove endpoint');
        assertEqual(JSON.parse(call.options.body).dependsOnTaskId, 102);

        const removeProject = panel.element.querySelector('.project-task-project-remove');
        dialog = openConfirmDialog(removeProject);
        assertConfirmDialog(
            dialog,
            ['Ship the board', 'Alpha', 'membership and state', 'task itself is not deleted'],
            'Remove from project',
            'Keep in project',
        );
        assertTrue(removeProject.disabled, 'the membership control should be guarded while confirmation is pending');
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101/projects/remove', 'POST').length, 0);
        await confirmOpenDialog(dialog);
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

export async function testDecisionComposerRevealsTypesAndSendsSimpleAndOptionsPayloads() {
    const posts = [];
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            if (options.method === 'POST') {
                posts.push(JSON.parse(options.body));
                return {status: 201, body: taskComment({id: 250 + posts.length})};
            }
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const form = panel.element.querySelector('.project-task-comment-form');
        const toggle = form.querySelector('.project-task-decision-toggle');
        const fields = form.querySelector('.project-task-decision-fields');
        const optionsArea = form.querySelector('.project-task-decision-options');
        assertTrue(fields.hidden, 'decision fields should start hidden');
        assertEqual(toggle.checked, false);

        toggle.checked = true;
        toggle.dispatchEvent(new Event('change', {bubbles: true}));
        assertTrue(!fields.hidden, 'checking Decision should reveal the controls');
        assertTrue(optionsArea.hidden, 'the simple decision type should hide the option rows');

        const optionsRadio = form.querySelector('#project-task-comment-decision-options');
        optionsRadio.checked = true;
        optionsRadio.dispatchEvent(new Event('change', {bubbles: true}));
        assertTrue(!optionsArea.hidden, 'choosing Options should reveal the option rows');
        const labelInput = form.querySelector('.project-task-decision-option-label');
        const textInput = form.querySelector('.project-task-decision-option-text');
        assertEqual(labelInput.getAttribute('maxlength'), '128');
        assertEqual(textInput.getAttribute('maxlength'), '128');

        form.querySelector('textarea[name="body"]').value = 'Simple question';
        // Switch back to simple and submit.
        const simpleRadio = form.querySelector('#project-task-comment-decision-simple');
        simpleRadio.checked = true;
        simpleRadio.dispatchEvent(new Event('change', {bubbles: true}));
        await submitForm(form);
        assertEqual(posts.length, 1, 'a simple decision comment should POST once');
        assertEqual(posts[0].body, 'Simple question');
        assertEqual(JSON.stringify(posts[0].decision), JSON.stringify({type: 'simple'}));
        assertEqual(toggle.checked, false, 'the composer should reset after a successful add');
        assertTrue(fields.hidden, 'decision fields should hide again after a successful add');

        // Options decision with validation.
        toggle.checked = true;
        toggle.dispatchEvent(new Event('change', {bubbles: true}));
        optionsRadio.checked = true;
        optionsRadio.dispatchEvent(new Event('change', {bubbles: true}));
        form.querySelector('textarea[name="body"]').value = 'Pick an option';
        let rows = form.querySelectorAll('.project-task-decision-option-row');
        assertEqual(rows.length, 1, 'options start with one row');
        rows[0].querySelector('.project-task-decision-option-label').value = 'Same';
        rows[0].querySelector('.project-task-decision-option-text').value = 'First text';
        form.querySelector('.project-task-decision-option-add').click();
        rows = form.querySelectorAll('.project-task-decision-option-row');
        assertEqual(rows.length, 2, 'Add option should append a row');
        rows[1].querySelector('.project-task-decision-option-label').value = 'same';
        rows[1].querySelector('.project-task-decision-option-text').value = 'Second text';
        await submitForm(form);
        assertEqual(posts.length, 1, 'duplicate labels should not be posted');
        assertEqual(
            panel.element.querySelector('.form-message').textContent,
            'Decision option labels must be unique.',
        );

        rows[1].querySelector('.project-task-decision-option-label').value = 'Other';
        await submitForm(form);
        assertEqual(posts.length, 2, 'a valid options decision should POST once');
        assertEqual(posts[1].body, 'Pick an option');
        assertEqual(posts[1].decision.type, 'options');
        assertEqual(JSON.stringify(posts[1].decision.options), JSON.stringify([
            {label: 'Same', text: 'First text'},
            {label: 'Other', text: 'Second text'},
        ]));

        form.querySelector('.project-task-decision-option-add').click();
        rows = form.querySelectorAll('.project-task-decision-option-row');
        rows[1].querySelector('.project-task-decision-option-remove').click();
        assertEqual(form.querySelectorAll('.project-task-decision-option-row').length, 1);
        assertTrue(
            form.querySelector('.project-task-decision-option-remove').disabled,
            'the last remaining option row cannot be removed',
        );
        for (let index = 1; index < 20; index++) {
            form.querySelector('.project-task-decision-option-add').click();
        }
        assertEqual(form.querySelectorAll('.project-task-decision-option-row').length, 20);
        assertTrue(
            form.querySelector('.project-task-decision-option-add').disabled,
            'the add control should stop at 20 options',
        );
    } finally {
        restore();
    }
}

export async function testDecisionCommentRendersTableAndChoosesAnOption() {
    let comment = taskComment({decision: simpleDecision()});
    let decisionBody = null;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: [comment]}};
        }
        if (path === '/api/projects/tasks/101/comments/201/decision') {
            decisionBody = JSON.parse(options.body);
            const chosen = comment.decision.options.find((option) => option.id === decisionBody.optionId);
            comment = taskComment({
                decision: {
                    ...comment.decision,
                    status: 'decided',
                    canDecide: false,
                    chosenOptionId: chosen.id,
                    decidedById: 9,
                    decidedByDisplayName: 'Bob',
                    decidedAt: '2026-12-06 12:00:00',
                },
            });
            return {status: 200, body: comment};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const badge = panel.element.querySelector('.project-task-decision-badge');
        assertTrue(badge !== null, 'decision comments should show a badge');
        assertEqual(badge.textContent, 'Decision');
        const table = panel.element.querySelector('.project-task-decision-table');
        assertTrue(table !== null, 'an undecided decision should render its options');
        const rows = table.querySelectorAll('.project-task-decision-choice');
        assertEqual(rows.length, 2, 'simple decisions should show Approve and Reject');
        assertEqual(rows[0].querySelector('.project-task-decision-option-label').textContent, 'Approve');
        assertEqual(rows[1].querySelector('.project-task-decision-option-label').textContent, 'Reject');
        assertEqual(table.querySelectorAll('.project-task-decision-choose').length, 2);
        assertTrue(table.querySelector('.project-task-decision-custom') !== null, 'the custom row should be present');

        table.querySelector('.project-task-decision-choose[data-option-id="301"]').click();
        await settle();

        assertEqual(decisionBody.optionId, 301);
        const decisionCalls = fetchMock.calls.filter((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/comments/201/decision'
        ));
        assertEqual(decisionCalls.length, 1, 'choosing an option should POST once');
        assertEqual(decisionCalls[0].options.method, 'POST');

        const resolvedTable = panel.element.querySelector('.project-task-decision-table');
        const chosenRow = resolvedTable.querySelector(
            '.project-task-decision-choice--chosen[data-option-id="301"]',
        );
        const loserRow = resolvedTable.querySelector(
            '.project-task-decision-choice--loser[data-option-id="302"]',
        );
        assertTrue(chosenRow !== null, 'the chosen option should be marked');
        assertTrue(loserRow !== null, 'losing options should be marked');
        assertTrue(
            chosenRow.querySelector('.project-task-decision-check') !== null,
            'the chosen option should show a checkmark',
        );
        assertEqual(resolvedTable.querySelectorAll('.project-task-decision-choose').length, 0);
        assertTrue(
            resolvedTable.querySelector('.project-task-decision-custom') === null,
            'resolved decisions should hide the custom controls',
        );
        assertEqual(
            panel.element.querySelector('.project-task-decision-summary').textContent,
            'Decided: Approve by Bob on 2026-12-06 12:00:00',
        );
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Decision saved.');
    } finally {
        restore();
    }
}

export async function testCustomDecisionFlowRendersExplanation() {
    let comment = taskComment({decision: optionsDecision()});
    let decisionBody = null;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: [comment]}};
        }
        if (path === '/api/projects/tasks/101/comments/201/decision') {
            decisionBody = JSON.parse(options.body);
            const customOption = {
                id: 313,
                label: 'Custom decision',
                text: decisionBody.customText,
                position: 2,
            };
            comment = taskComment({
                decision: {
                    ...comment.decision,
                    status: 'decided',
                    canDecide: false,
                    options: [...comment.decision.options, customOption],
                    chosenOptionId: customOption.id,
                    decidedById: 9,
                    decidedByDisplayName: 'Bob',
                    decidedAt: '2026-12-06 12:00:00',
                },
            });
            return {status: 200, body: comment};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        panel.element.querySelector('.project-task-decision-custom-choose').click();
        const input = panel.element.querySelector('.project-task-decision-custom-input');
        assertTrue(!input.hidden, 'choosing custom should reveal the explanation input');
        input.value = '  Our own path  ';
        panel.element.querySelector('.project-task-decision-custom-confirm').click();
        await settle();

        assertEqual(decisionBody.customText, 'Our own path');
        const chosenRow = panel.element.querySelector(
            '.project-task-decision-choice--chosen[data-option-id="313"]',
        );
        assertTrue(chosenRow !== null, 'the custom option should be chosen');
        assertTrue(
            chosenRow.querySelector('.project-task-decision-option-label').textContent.includes('Custom decision'),
            'the custom option label should be shown',
        );
        assertEqual(
            chosenRow.querySelector('.project-task-decision-option-text').textContent,
            'Our own path',
            'the custom explanation should render in the option table',
        );
        assertEqual(
            panel.element.querySelector('.project-task-decision-summary').textContent,
            'Decided: Custom decision by Bob on 2026-12-06 12:00:00',
        );
        assertEqual(panel.element.querySelectorAll('.project-task-decision-choose').length, 0);
    } finally {
        restore();
    }
}

export async function testCustomDecisionControlsHideUntilRevealed() {
    const {panel, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: [taskComment({decision: optionsDecision()})]}};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const reveal = panel.element.querySelector('.project-task-decision-custom-choose');
        const confirm = panel.element.querySelector('.project-task-decision-custom-confirm');
        const cancel = panel.element.querySelector('.project-task-decision-custom-cancel');
        const input = panel.element.querySelector('.project-task-decision-custom-input');
        const display = (element) => getComputedStyle(element).display;

        assertEqual(display(reveal), 'inline-block', 'only the reveal button should be visible at first');
        assertEqual(display(confirm), 'none', 'the confirm button must not render before revealing');
        assertEqual(display(cancel), 'none', 'the cancel button must not render before revealing');
        assertEqual(display(input), 'none', 'the explanation input must not render before revealing');

        reveal.click();
        assertEqual(display(reveal), 'none', 'the reveal button should hide once editing starts');
        assertTrue(display(confirm) !== 'none', 'revealing should show the confirm button');
        assertTrue(display(cancel) !== 'none', 'revealing should show the cancel button');
        assertTrue(display(input) !== 'none', 'revealing should show the explanation input');

        cancel.click();
        assertEqual(display(reveal), 'inline-block', 'cancelling should bring the reveal button back');
        assertEqual(display(confirm), 'none', 'cancelling should hide the confirm button');
        assertEqual(display(cancel), 'none', 'cancelling should hide the cancel button');
        assertEqual(display(input), 'none', 'cancelling should hide the explanation input');
    } finally {
        restore();
    }
}

export async function testDecisionConflictKeepsControlsAndShowsMessage() {
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: [taskComment({decision: simpleDecision()})]}};
        }
        if (path === '/api/projects/tasks/101/comments/201/decision') {
            return {status: 409};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const choose = panel.element.querySelector('.project-task-decision-choose');
        choose.click();
        await settle();

        assertEqual(
            panel.element.querySelector('.form-message').textContent,
            'This decision has already been resolved.',
        );
        const chooseAfter = panel.element.querySelector('.project-task-decision-choose');
        assertEqual(chooseAfter.disabled, false, 'controls should be re-enabled after an error');
    } finally {
        restore();
    }
}

export async function testDecisionResolutionMapsMissingCommentError() {
    const {panel, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: [taskComment({decision: simpleDecision()})]}};
        }
        if (path === '/api/projects/tasks/101/comments/201/decision') {
            return {status: 404};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        panel.element.querySelector('.project-task-decision-choose').click();
        await settle();
        assertEqual(
            panel.element.querySelector('.form-message').textContent,
            'This item no longer exists.',
        );
    } finally {
        restore();
    }
}

export async function testPanelShowsAuthMessageWithoutCompetingNavigation() {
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
        assertEqual(navigateCalls.join('|'), '', 'the panel must not compete with the global 401 redirect');
        assertEqual(
            panel.element.querySelector('.form-message')?.textContent,
            'Please log in to continue.',
            'the panel should keep its context-specific authentication message',
        );
    } finally {
        restore();
    }
}

export async function testPanelCapturesRevisionWhenTheEditFormLoads() {
    const detail = taskDetail({revision: 4});
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 204};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const form = panel.element.querySelector('.project-task-edit-form');
        // Another user changes the task after this form was loaded.
        detail.task.revision = 9;
        detail.task.title = 'Remote title';
        fillDraft(form);
        assertEqual(
            taskCalls(fetchMock).filter((call) => call.options.method === 'GET').length,
            1,
            'saving should not fetch the revision again',
        );
        await submitForm(form);

        const patches = patchCalls(fetchMock);
        assertEqual(patches.length, 1, 'saving should PATCH once');
        assertEqual(
            JSON.parse(patches[0].options.body).revision,
            4,
            'the save should carry the revision captured when the form loaded',
        );
    } finally {
        restore();
    }
}

export async function testTaskSaveConflictKeepsTheDraftAndShowsTheBanner() {
    const conflictResponse = deferred();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return conflictResponse.promise;
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);

        assertEqual(
            form.querySelector('input[name="title"]').value,
            'Draft title',
            'the draft should stay in the form while the save is pending',
        );
        assertEqual(
            panel.element.querySelector('.project-task-conflict').hidden,
            true,
            'the banner should wait for the conflict response',
        );
        assertEqual(form.querySelector('.project-task-save').disabled, true);

        conflictResponse.resolve({status: 409});
        await settle();

        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'a stale save should show the inline conflict banner');
        assertTrue(banner.textContent.includes('This task changed while you were editing.'));
        assertTrue(
            panel.element.querySelector('.project-task-edit-form') === form,
            'the edit form should stay in place after a conflict',
        );
        assertEqual(form.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(form.querySelector('textarea[name="description"]').value, 'Draft description');
        assertEqual(form.querySelector('input[name="priority"]').value, '3');
        assertEqual(form.querySelector('[data-field-id="21"] input').value, 'draft note');
        assertEqual(
            form.querySelector('.project-task-save').disabled,
            false,
            'the save control should be usable again after the conflict',
        );
        assertEqual(
            taskCalls(fetchMock).filter((call) => call.options.method === 'GET').length,
            1,
            'the panel should not reload the task before the user chooses an action',
        );
        assertEqual(
            panel.element.querySelector('.form-message').hidden,
            true,
            'the conflict should use the banner rather than the generic message box',
        );
    } finally {
        restore();
    }
}

export async function testConflictLoadLatestRequiresConfirmationAndKeepsDraftUntilLoaded() {
    const latestResponse = deferred();
    let taskGets = 0;
    const latest = taskDetail({revision: 6});
    latest.task.title = 'Latest title';
    latest.task.description = 'Latest description';
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/tasks/101') {
            taskGets++;
            return taskGets === 1 ? {status: 200, body: taskDetail()} : latestResponse.promise;
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);

        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false);

        panel.element.querySelector('.project-task-conflict-load').click();
        assertEqual(
            panel.element.querySelector('.project-task-conflict-confirm').hidden,
            false,
            'Load latest should reveal an inline discard confirmation',
        );
        assertEqual(panel.element.querySelector('.project-task-conflict-actions').hidden, true);
        assertEqual(taskGets, 1, 'showing the discard confirmation should not fetch yet');
        assertEqual(form.querySelector('input[name="title"]').value, 'Draft title');

        panel.element.querySelector('.project-task-conflict-cancel').click();
        assertEqual(panel.element.querySelector('.project-task-conflict-confirm').hidden, true);
        assertEqual(panel.element.querySelector('.project-task-conflict-actions').hidden, false);
        assertEqual(banner.hidden, false, 'cancelling the discard should keep the banner');
        assertEqual(form.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(taskGets, 1, 'cancelling the discard should not fetch');

        panel.element.querySelector('.project-task-conflict-load').click();
        panel.element.querySelector('.project-task-conflict-discard').click();
        await settle();
        assertEqual(taskGets, 2, 'confirming the discard should fetch the latest task');
        assertTrue(
            panel.element.querySelector('.project-task-edit-form') === form,
            'the draft should remain until the latest task arrives',
        );
        assertEqual(form.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(
            panel.element.querySelector('.project-task-conflict-load').disabled,
            true,
            'the conflict actions should be disabled while loading the latest task',
        );

        latestResponse.resolve({status: 200, body: latest});
        await settle();

        const latestForm = panel.element.querySelector('.project-task-edit-form');
        assertTrue(latestForm !== form, 'loading the latest task should rerender the form');
        assertEqual(latestForm.querySelector('input[name="title"]').value, 'Latest title');
        assertEqual(latestForm.querySelector('textarea[name="description"]').value, 'Latest description');
        assertEqual(banner.hidden, true, 'the banner should hide after loading the latest task');
        assertEqual(taskGets, 2, 'loading the latest task should fetch once');
    } finally {
        restore();
    }
}

export async function testConflictOverwriteFetchesLatestRevisionAndResubmitsTheDraft() {
    const latestResponse = deferred();
    let current = taskDetail({revision: 2});
    let taskGets = 0;
    let changes = 0;
    const latest = taskDetail({revision: 8});
    latest.task.title = 'Remote title';
    const patches = [];
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            patches.push(body);
            if (patches.length === 1) {
                return {status: 409};
            }
            current = taskDetail({revision: body.revision + 1});
            current.task.title = body.title;
            current.task.description = body.description;
            current.task.priority = body.priority;
            current.task.fieldValues = [{fieldId: 21, value: body.fieldValues['21']}];
            return {status: 200, body: current};
        }
        if (path === '/api/projects/tasks/101') {
            taskGets++;
            if (taskGets === 1) {
                return {status: 200, body: current};
            }
            return taskGets === 2 ? latestResponse.promise : {status: 200, body: current};
        }
        return {status: 204};
    }, {onChanged: () => {
        changes++;
    }});
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);
        assertEqual(patches.length, 1);
        assertEqual(patches[0].revision, 2, 'the initial save should use the loaded revision');

        panel.element.querySelector('.project-task-conflict-overwrite').click();
        await settle();
        assertEqual(patches.length, 1, 'overwrite should wait for the latest revision');
        assertEqual(taskGets, 2);
        assertEqual(
            form.querySelector('input[name="title"]').value,
            'Draft title',
            'the draft should stay visible while the latest revision is fetched',
        );
        assertEqual(form.querySelector('.project-task-save').disabled, true);

        latestResponse.resolve({status: 200, body: latest});
        await settle();

        assertEqual(patches.length, 2, 'overwrite should resubmit the draft once');
        assertEqual(patches[1].revision, 8, 'overwrite should use the freshly fetched revision');
        assertEqual(patches[1].title, 'Draft title');
        assertEqual(patches[1].description, 'Draft description');
        assertEqual(patches[1].priority, 3);
        assertEqual(patches[1].fieldValues['21'], 'draft note');
        assertEqual(changes, 1, 'a successful overwrite should notify the board once');

        const rendered = panel.element.querySelector('.project-task-edit-form');
        assertTrue(rendered !== form, 'a successful overwrite should reload the task');
        assertEqual(rendered.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, true);
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Task updated.');
    } finally {
        restore();
    }
}

export async function testConflictOverwriteHandlesRepeatConflictWithoutLosingTheDraft() {
    let current = taskDetail({revision: 3});
    let taskGets = 0;
    let nextRevision = 4;
    const patches = [];
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            patches.push(body);
            if (patches.length < 3) {
                return {status: 409};
            }
            current = taskDetail({revision: body.revision + 1});
            current.task.title = body.title;
            return {status: 200, body: current};
        }
        if (path === '/api/projects/tasks/101') {
            taskGets++;
            if (taskGets === 1) {
                return {status: 200, body: current};
            }
            current = taskDetail({revision: nextRevision});
            nextRevision++;
            current.task.title = `Remote title ${current.task.revision}`;
            return {status: 200, body: current};
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);
        assertEqual(patches[0].revision, 3);

        panel.element.querySelector('.project-task-conflict-overwrite').click();
        await settle();
        assertEqual(patches.length, 2);
        assertEqual(patches[1].revision, 4, 'overwrite should use the fetched latest revision');

        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'a repeat conflict should keep the same banner');
        assertTrue(
            panel.element.querySelector('.project-task-edit-form') === form,
            'a repeat conflict should keep the same form',
        );
        assertEqual(form.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(form.querySelector('textarea[name="description"]').value, 'Draft description');
        assertEqual(form.querySelector('.project-task-save').disabled, false);
        assertEqual(panel.element.querySelector('.project-task-conflict-overwrite').disabled, false);
        assertEqual(panel.element.querySelector('.form-message').hidden, true);

        panel.element.querySelector('.project-task-conflict-overwrite').click();
        await settle();
        assertEqual(patches.length, 3, 'a retried overwrite should resubmit once');
        assertEqual(patches[2].revision, 5, 'a retried overwrite should refetch the revision');
        assertEqual(patches[2].title, 'Draft title');
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, true);
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Task updated.');
    } finally {
        restore();
    }
}

export async function testPanelStateActionKeepsDraftAndConflictBanner() {
    let gets = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 200, body: taskDetail({stateId: 12, stateName: 'WIP'})};
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);
        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'the stale save should show the conflict banner');

        panel.element.querySelector('.project-task-state-select').value = '12';
        panel.element.querySelector('.project-task-state-button').click();
        await settle();

        assertEqual(stateCalls(fetchMock).length, 1, 'the state action should post once');
        assertEqual(gets, 1, 'the state action must not reload the task detail');
        assertTrue(
            panel.element.querySelector('.project-task-edit-form') === form,
            'the state action should keep the edit form in place',
        );
        assertEqual(form.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(form.querySelector('textarea[name="description"]').value, 'Draft description');
        assertEqual(form.querySelector('input[name="priority"]').value, '3');
        assertEqual(form.querySelector('[data-field-id="21"] input').value, 'draft note');
        assertEqual(banner.hidden, false, 'the state action should keep the conflict banner visible');
        const membership = panel.element.querySelector('.project-task-membership[data-project-id="1"]');
        assertEqual(membership.querySelector('.project-task-state-name').textContent, 'WIP');
        assertEqual(membership.querySelector('.project-task-state-select').value, '12');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Task state updated.');
    } finally {
        restore();
    }
}

export async function testPanelAddProjectKeepsDraftAndConflictBanner() {
    let gets = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            const updated = taskDetail();
            updated.task.memberships.push({
                projectId: 2,
                projectName: 'Beta',
                projectIdValue: 'BET-101',
                stateId: 21,
                stateName: 'TODO',
                states: [
                    {id: 20, name: 'Refinement', kind: 'custom', position: 1},
                    {id: 21, name: 'TODO', kind: 'todo', position: 2},
                ],
            });
            updated.task.availableFields.push({
                id: 31,
                projectId: 2,
                name: 'Beta note',
                fieldType: 'text',
                options: null,
                required: 0,
                position: 5,
            });
            return {status: 200, body: updated};
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);
        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'the stale save should show the conflict banner');

        const projectForm = panel.element.querySelector('.project-task-project-form');
        projectForm.querySelector('input[name="projectId"]').value = '2';
        await submitForm(projectForm);

        assertEqual(
            fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/projects'
            )).length,
            1,
            'adding a project should post once',
        );
        assertEqual(gets, 1, 'adding a project should use the returned detail instead of reloading');
        assertTrue(
            panel.element.querySelector('.project-task-membership[data-project-id="2"]') !== null,
            'the added membership should render',
        );
        const rendered = panel.element.querySelector('.project-task-edit-form');
        assertEqual(rendered.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(rendered.querySelector('textarea[name="description"]').value, 'Draft description');
        assertEqual(rendered.querySelector('input[name="priority"]').value, '3');
        assertEqual(rendered.querySelector('[data-field-id="21"] input').value, 'draft note');
        assertEqual(rendered.querySelector('[data-field-id="31"] input').value, '');
        assertEqual(banner.hidden, false, 'adding a project should keep the conflict banner visible');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Task added to project.');
    } finally {
        restore();
    }
}

export async function testPanelRemoveProjectKeepsDraftAndConflictBanner() {
    let gets = 0;
    const initial = taskDetail();
    initial.task.memberships.push({
        projectId: 2,
        projectName: 'Beta',
        projectIdValue: 'BET-101',
        stateId: 21,
        stateName: 'TODO',
        states: [
            {id: 20, name: 'Refinement', kind: 'custom', position: 1},
            {id: 21, name: 'TODO', kind: 'todo', position: 2},
        ],
    });
    initial.task.availableFields.push({
        id: 31,
        projectId: 2,
        name: 'Beta note',
        fieldType: 'text',
        options: null,
        required: 0,
        position: 5,
    });
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: initial};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/tasks/101/projects/remove' && options.method === 'POST') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);
        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'the stale save should show the conflict banner');

        const removeButton = panel.element.querySelector(
            '.project-task-membership[data-project-id="2"] .project-task-project-remove',
        );
        await confirmOpenDialog(openConfirmDialog(removeButton));

        assertEqual(
            fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/projects/remove'
            )).length,
            1,
            'removing a project should post once',
        );
        assertEqual(gets, 1, 'removing a project should use the returned detail instead of reloading');
        assertEqual(
            panel.element.querySelector('.project-task-membership[data-project-id="2"]'),
            null,
            'the removed membership should disappear',
        );
        assertEqual(panel.element.querySelector('[data-field-id="31"]'), null);
        const rendered = panel.element.querySelector('.project-task-edit-form');
        assertEqual(rendered.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(rendered.querySelector('textarea[name="description"]').value, 'Draft description');
        assertEqual(rendered.querySelector('input[name="priority"]').value, '3');
        assertEqual(rendered.querySelector('[data-field-id="21"] input').value, 'draft note');
        assertEqual(banner.hidden, false, 'removing a project should keep the conflict banner visible');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Task removed from project.');
    } finally {
        restore();
    }
}

export async function testPanelAddDependencyKeepsDraftAndConflictBanner() {
    let gets = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            const dependencies = taskDetail().task.dependencies;
            dependencies.push({
                taskId: 103,
                title: 'New blocker',
                projects: [{
                    projectId: 2,
                    projectName: 'Beta',
                    projectIdValue: 'ALP-3',
                    stateId: 21,
                    stateName: 'WIP',
                    stateKind: 'wip',
                }],
            });
            return {status: 200, body: taskDetail({dependencies})};
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);
        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'the stale save should show the conflict banner');

        const dependencyForm = panel.element.querySelector('.project-task-dependency-form');
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        await submitForm(dependencyForm);

        assertEqual(
            fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/dependencies'
            )).length,
            1,
            'adding a dependency should post once',
        );
        assertEqual(gets, 1, 'adding a dependency should use the returned detail instead of reloading');
        assertTrue(
            panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null,
            'the added dependency should render',
        );
        const rendered = panel.element.querySelector('.project-task-edit-form');
        assertEqual(rendered.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(rendered.querySelector('textarea[name="description"]').value, 'Draft description');
        assertEqual(rendered.querySelector('input[name="priority"]').value, '3');
        assertEqual(rendered.querySelector('[data-field-id="21"] input').value, 'draft note');
        assertEqual(banner.hidden, false, 'adding a dependency should keep the conflict banner visible');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Dependency added.');
    } finally {
        restore();
    }
}

export async function testPanelRemoveDependencyKeepsDraftAndConflictBanner() {
    let gets = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/tasks/101/dependencies/remove' && options.method === 'POST') {
            return {status: 200, body: taskDetail({dependencies: []})};
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);
        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'the stale save should show the conflict banner');

        const removeButton = panel.element.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-remove',
        );
        await confirmOpenDialog(openConfirmDialog(removeButton));

        assertEqual(
            fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/dependencies/remove'
            )).length,
            1,
            'removing a dependency should post once',
        );
        assertEqual(gets, 1, 'removing a dependency should use the returned detail instead of reloading');
        assertEqual(
            panel.element.querySelector('.project-task-dependency[data-task-id="102"]'),
            null,
            'the removed dependency should disappear',
        );
        const rendered = panel.element.querySelector('.project-task-edit-form');
        assertEqual(rendered.querySelector('input[name="title"]').value, 'Draft title');
        assertEqual(rendered.querySelector('textarea[name="description"]').value, 'Draft description');
        assertEqual(rendered.querySelector('input[name="priority"]').value, '3');
        assertEqual(rendered.querySelector('[data-field-id="21"] input').value, 'draft note');
        assertEqual(banner.hidden, false, 'removing a dependency should keep the conflict banner visible');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Dependency removed.');
    } finally {
        restore();
    }
}

export async function testMembershipAndDependencyRemovalDismissalsSendNoRequest() {
    const {panel, fetchMock, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const cases = [
            {
                button: panel.element.querySelector('.project-task-project-remove'),
                path: '/api/projects/tasks/101/projects/remove',
            },
            {
                button: panel.element.querySelector(
                    '.project-task-dependency[data-task-id="102"] .project-task-dependency-remove',
                ),
                path: '/api/projects/tasks/101/dependencies/remove',
            },
        ];
        for (const testCase of cases) {
            for (const method of ['cancel', 'escape', 'backdrop']) {
                const dialog = openConfirmDialog(testCase.button);
                assertEqual(document.querySelectorAll('.modal-backdrop').length, 1);
                await dismissOpenDialog(dialog, method);
                assertEqual(
                    pathCalls(fetchMock, testCase.path, 'POST').length,
                    0,
                    `${method} must not send ${testCase.path}`,
                );
                assertTrue(!testCase.button.disabled, `${method} should re-enable the source control`);
            }
        }
    } finally {
        document.querySelectorAll('.modal-backdrop .modal-cancel').forEach((cancel) => cancel.click());
        restore();
    }
}

export async function testRemovalConfirmationGuardsDoubleActivationAndShowsPanelErrors() {
    const cases = [
        {
            selector: '.project-task-project-remove',
            path: '/api/projects/tasks/101/projects/remove',
            error: 'A task must belong to at least one project.',
        },
        {
            selector: '.project-task-dependency[data-task-id="102"] .project-task-dependency-remove',
            path: '/api/projects/tasks/101/dependencies/remove',
            error: 'The dependency could not be removed.',
        },
    ];
    for (const testCase of cases) {
        const response = deferred();
        const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === testCase.path && options.method === 'POST') {
                return response.promise;
            }
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            return {status: 200, body: taskDetail()};
        });
        try {
            const button = panel.element.querySelector(testCase.selector);
            button.click();
            button.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
            const dialogs = document.querySelectorAll('.modal-backdrop');
            assertEqual(dialogs.length, 1, 'double activation should open only one dialog');
            const confirm = dialogs[0].querySelector('.modal-actions .button--primary');
            confirm.click();
            confirm.click();
            await settle();

            assertEqual(pathCalls(fetchMock, testCase.path, 'POST').length, 1, 'confirmation should POST exactly once');
            assertTrue(button.disabled, 'the source control should stay disabled while the request is pending');
            button.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
            assertEqual(pathCalls(fetchMock, testCase.path, 'POST').length, 1, 'a pending request should not be duplicated');

            response.resolve({status: 409, body: null});
            await settle();
            assertEqual(panel.element.querySelector('.form-message').textContent, testCase.error);
            assertTrue(!button.disabled, 'the source control should be re-enabled after an error');
            assertEqual(pathCalls(fetchMock, testCase.path, 'POST').length, 1);
            assertEqual(
                taskCalls(fetchMock).filter((call) => call.options.method === 'GET').length,
                1,
                'an error should not refresh the task',
            );
        } finally {
            response.resolve({status: 409, body: null});
            document.querySelectorAll('.modal-backdrop .modal-cancel').forEach((cancel) => cancel.click());
            await settle();
            restore();
        }
    }
}
