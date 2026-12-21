import {assertEqual, assertTrue, settle} from './assert.js';
import {assertInertAttributes, assertNoMarkup, deferred, mockFetch, sessionResponse, testUser, useFetch} from './mocks.js';
import {createSession} from '../../public/js/session.js';
import {createProjectEditView} from '../../public/js/views/projectEdit.js';

const flush = () => settle(4);

async function submit(form) {
    form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
    await flush();
}

const PROJECT = {
    id: 7,
    name: 'Alpha',
    slug: 'alpha',
    taskShort: 'ALP',
    ownerId: 1,
};
const MEMBERS = [
    {id: 2, displayName: 'Amy'},
    {userId: 3, displayName: 'Bob'},
];
const STATES = [
    {id: 20, name: 'Refinement', kind: 'custom', position: 1},
    {id: 21, name: 'TODO', kind: 'todo', position: 2},
    {id: 22, name: 'WIP', kind: 'wip', position: 3},
    {id: 23, name: 'Done', kind: 'done', position: 4},
    {id: 25, name: 'Rejected', kind: 'rejected', position: 5},
];
const FIELDS = [
    {id: 30, name: 'Estimate', fieldType: 'number', options: null, required: true, position: 1},
    {id: 31, name: 'Platform', fieldType: 'select', options: 'Web, iOS', required: false, position: 2},
];

function defaultDetail(overrides = {}) {
    return {
        status: 200,
        body: {
            project: {...PROJECT, ...overrides.project},
            isOwner: overrides.isOwner ?? true,
            members: overrides.members ?? MEMBERS,
            states: overrides.states ?? STATES,
            fields: overrides.fields ?? FIELDS,
        },
    };
}

async function createView(handler = () => undefined, detail = defaultDetail()) {
    const fetchMock = mockFetch(async (url, options) => {
        if (url === '/api/session') {
            return sessionResponse(testUser({id: 1}));
        }
        const custom = await handler(url, options);
        if (custom !== undefined) {
            return custom;
        }
        if (url === '/api/projects' && (options.method ?? 'GET') === 'GET') {
            return {status: 200, body: {owned: [PROJECT], assigned: []}};
        }
        if (url === '/api/projects/7' && (options.method ?? 'GET') === 'GET') {
            return typeof detail === 'function' ? detail() : detail;
        }
        return {status: 200, body: null};
    });
    const restoreFetch = useFetch(fetchMock);
    const navigateCalls = [];
    const session = createSession({onUnauthorized: () => navigateCalls.push('/login')});
    await session.load();
    const view = createProjectEditView({
        session,
        query: new URLSearchParams('project=7'),
    });
    await flush();
    return {
        view,
        fetchMock,
        navigateCalls,
        session,
        restore() {
            session.dispose();
            restoreFetch();
        },
    };
}

function detailCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/projects/7'
        && (call.options.method ?? 'GET') === 'GET'
    ));
}

function requests(fetchMock, method, pathname) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === pathname
        && (call.options.method ?? 'GET') === method
    ));
}

function jsonBody(call) {
    return JSON.parse(call.options.body);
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
    await flush();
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
    await flush();
    assertEqual(document.querySelector('.modal-backdrop'), null, `${method} should close the dialog`);
}

export async function testEditLoadsProjectMembersStatesAndFields() {
    const {view, fetchMock, restore} = await createView();
    try {
        assertEqual(detailCalls(fetchMock).length, 1);
        assertEqual(view.querySelector('.project-edit-title').textContent, 'Edit Alpha');
        assertEqual(view.querySelector('input[name="projectName"]').value, 'Alpha');

        const slug = view.querySelector('input[name="projectSlug"]');
        const taskShort = view.querySelector('input[name="projectTaskShort"]');
        assertEqual(slug.value, 'alpha');
        assertTrue(slug.readOnly, 'the slug must be read-only');
        assertEqual(taskShort.value, 'ALP');
        assertTrue(taskShort.readOnly, 'the task short must be read-only');

        assertEqual(view.querySelectorAll('.project-member').length, 2);
        assertEqual(
            [...view.querySelectorAll('.project-member-name')].map((name) => name.textContent).join(','),
            'Amy,Bob',
        );
        assertTrue(view.querySelector('.project-member[data-user-id="2"] .project-member-remove') !== null);
        assertTrue(view.querySelector('.projects-sidebar-item--active') !== null, 'the sidebar marks the active project');

        const stateRows = view.querySelectorAll('.project-state-row');
        assertEqual(stateRows.length, 5);
        assertEqual(view.querySelectorAll('.project-state-mandatory').length, 4);
        assertEqual(view.querySelector('.project-state-row[data-state-id="20"] .project-state-name').textContent, 'Refinement');
        assertTrue(view.querySelector('.project-state-row[data-state-id="20"] .project-state-remove') !== null);
        assertEqual(view.querySelector('.project-state-row[data-state-id="21"] .project-state-remove'), null);
        assertEqual(
            [...view.querySelectorAll('.project-state-row[data-state-id="20"] .project-state-replacement option')]
                .map((option) => option.textContent).join('|'),
            'Choose replacement|TODO|WIP|Done|Rejected',
        );

        const fieldRows = view.querySelectorAll('.project-field-row');
        assertEqual(fieldRows.length, 2);
        const estimate = view.querySelector('.project-field-row[data-field-id="30"]');
        assertEqual(estimate.querySelector('.project-field-name').value, 'Estimate');
        assertEqual(estimate.querySelector('.project-field-type').value, 'number');
        assertTrue(estimate.querySelector('.project-field-options').disabled, 'options only apply to select fields');
        assertTrue(estimate.querySelector('input[name="fieldRequired"]').checked);
        const platform = view.querySelector('.project-field-row[data-field-id="31"]');
        assertEqual(platform.querySelector('.project-field-type').value, 'select');
        assertEqual(platform.querySelector('.project-field-options').value, 'Web, iOS');
        assertTrue(!platform.querySelector('.project-field-options').disabled);

        assertTrue(!view.querySelector('.project-transfer-section').hidden, 'owners see the transfer section');
    } finally {
        restore();
    }
}

export async function testRenameUsesPatchAndRefreshesTheProject() {
    let name = 'Alpha';
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/projects/7' && options.method === 'PATCH') {
            name = JSON.parse(options.body).name;
            return {status: 200, body: {project: {...PROJECT, name}}};
        }
        return undefined;
    }, () => defaultDetail({project: {name}}));
    try {
        const form = view.querySelector('.project-rename-form');
        const input = form.querySelector('input[name="projectName"]');
        input.value = '  Renamed  ';
        await submit(form);

        const calls = requests(fetchMock, 'PATCH', '/api/projects/7');
        assertEqual(calls.length, 1);
        assertEqual(JSON.stringify(jsonBody(calls[0])), JSON.stringify({name: 'Renamed'}));
        assertEqual(view.querySelector('.project-edit-title').textContent, 'Edit Renamed');
        assertEqual(input.value, 'Renamed');
        assertTrue(detailCalls(fetchMock).length >= 2, 'the project should be refreshed after renaming');
        const message = form.querySelector('.form-message');
        assertTrue(!message.hidden);
        assertTrue(message.textContent.includes('Renamed'));
    } finally {
        restore();
    }
}

export async function testMemberAddAndRemovePayloads() {
    let members = [...MEMBERS];
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/projects/7/members' && options.method === 'POST') {
            const {userId} = JSON.parse(options.body);
            members = [...members, {userId, displayName: 'New User'}];
            return {status: 200, body: null};
        }
        if (url === '/api/projects/7/members/remove' && options.method === 'POST') {
            const {userId} = JSON.parse(options.body);
            members = members.filter((member) => String(member.userId ?? member.id) !== String(userId));
            return {status: 200, body: null};
        }
        return undefined;
    }, () => defaultDetail({members}));
    try {
        const addForm = view.querySelector('.project-member-form');
        addForm.querySelector('input[name="memberUserId"]').value = '5';
        await submit(addForm);

        const addCalls = requests(fetchMock, 'POST', '/api/projects/7/members');
        assertEqual(addCalls.length, 1);
        assertEqual(JSON.stringify(jsonBody(addCalls[0])), JSON.stringify({userId: 5}));
        const newMember = view.querySelector('.project-member[data-user-id="5"]');
        assertTrue(newMember !== null, 'the added member should appear after refresh');
        assertEqual(newMember.querySelector('.project-member-name').textContent, 'New User');
        assertEqual(addForm.querySelector('input[name="memberUserId"]').value, '');

        const removeButton = newMember.querySelector('.project-member-remove');
        const dialog = openConfirmDialog(removeButton);
        assertConfirmDialog(
            dialog,
            ['New User', 'user #5', 'Alpha', 'assigned access'],
            'Remove member',
            'Keep member',
        );
        assertTrue(removeButton.disabled, 'the member control should be guarded while confirmation is pending');
        assertEqual(requests(fetchMock, 'POST', '/api/projects/7/members/remove').length, 0);
        await confirmOpenDialog(dialog);
        const removeCalls = requests(fetchMock, 'POST', '/api/projects/7/members/remove');
        assertEqual(removeCalls.length, 1);
        assertEqual(JSON.stringify(jsonBody(removeCalls[0])), JSON.stringify({userId: 5}));
        assertEqual(view.querySelector('.project-member[data-user-id="5"]'), null);
        assertEqual(view.querySelectorAll('.project-member').length, 2);
    } finally {
        restore();
    }
}

export async function testTransferIsOwnerOnlyAndRequiresConfirmation() {
    const nonOwner = await createView(() => undefined, defaultDetail({isOwner: false}));
    try {
        assertTrue(
            nonOwner.view.querySelector('.project-transfer-section').hidden,
            'non-owners must not see ownership transfer',
        );
    } finally {
        nonOwner.restore();
    }

    let isOwner = true;
    const {view, fetchMock, navigateCalls, restore} = await createView((url, options) => {
        if (url === '/api/projects/7/transfer' && options.method === 'POST') {
            isOwner = false;
            return {status: 200, body: null};
        }
        return undefined;
    }, () => defaultDetail({isOwner}));
    try {
        const section = view.querySelector('.project-transfer-section');
        assertTrue(!section.hidden, 'owners see the transfer section');
        const form = section.querySelector('.project-transfer-form');
        form.querySelector('input[name="ownerId"]').value = '2';

        await submit(form);
        let dialog = document.querySelector('.modal-backdrop');
        assertTrue(dialog !== null, 'transferring should ask for confirmation');
        assertTrue(dialog.querySelector('.modal-message').textContent.includes('user #2'));
        dialog.querySelector('.modal-cancel').click();
        await flush();
        assertEqual(requests(fetchMock, 'POST', '/api/projects/7/transfer').length, 0, 'cancel must not transfer');

        await submit(form);
        dialog = document.querySelector('.modal-backdrop');
        dialog.querySelector('.button--primary').click();
        await flush();

        const calls = requests(fetchMock, 'POST', '/api/projects/7/transfer');
        assertEqual(calls.length, 1);
        assertEqual(JSON.stringify(jsonBody(calls[0])), JSON.stringify({userId: 2}));
        assertTrue(view.querySelector('.project-transfer-section').hidden, 'the previous owner loses the controls');
        const message = view.querySelector('.projects-main > .form-message:not([hidden])');
        assertTrue(message !== null);
        assertTrue(message.textContent.includes('user #2'));
        assertEqual(navigateCalls.length, 0);
    } finally {
        document.querySelectorAll('.modal-backdrop .modal-cancel').forEach((cancel) => cancel.click());
        restore();
    }
}

export async function testStateAddAndRemoveWithReplacementPayload() {
    let states = [...STATES];
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/projects/7/states' && options.method === 'POST') {
            const {name} = JSON.parse(options.body);
            states = [...states, {id: 24, name, kind: 'custom', position: states.length + 1}];
            return {status: 200, body: {states}};
        }
        if (url === '/api/projects/7/states/remove' && options.method === 'POST') {
            const {stateId} = JSON.parse(options.body);
            states = states.filter((state) => String(state.id) !== String(stateId));
            return {status: 200, body: {states}};
        }
        return undefined;
    }, () => defaultDetail({states}));
    try {
        const addForm = view.querySelector('.project-state-form');
        addForm.querySelector('input[name="stateName"]').value = 'QA';
        await submit(addForm);

        const addCalls = requests(fetchMock, 'POST', '/api/projects/7/states');
        assertEqual(addCalls.length, 1);
        assertEqual(JSON.stringify(jsonBody(addCalls[0])), JSON.stringify({name: 'QA'}));
        assertEqual(detailCalls(fetchMock).length, 1, 'the response states are applied without a detail reload');
        assertEqual(view.querySelector('.project-state-row[data-state-id="24"] .project-state-name').textContent, 'QA');
        assertEqual(addForm.querySelector('input[name="stateName"]').value, '');

        const refinement = view.querySelector('.project-state-row[data-state-id="20"]');
        refinement.querySelector('.project-state-replacement').value = '21';
        const removeButton = refinement.querySelector('.project-state-remove');
        const dialog = openConfirmDialog(removeButton);
        assertConfirmDialog(
            dialog,
            ['Refinement', 'Alpha', 'TODO', 'reassigns all of its tasks'],
            'Remove state',
            'Keep state',
        );
        assertTrue(removeButton.disabled, 'the state control should be guarded while confirmation is pending');
        assertEqual(requests(fetchMock, 'POST', '/api/projects/7/states/remove').length, 0);
        await confirmOpenDialog(dialog);

        const removeCalls = requests(fetchMock, 'POST', '/api/projects/7/states/remove');
        assertEqual(removeCalls.length, 1);
        assertEqual(
            JSON.stringify(jsonBody(removeCalls[0])),
            JSON.stringify({stateId: 20, replacementStateId: 21}),
        );
        assertEqual(view.querySelector('.project-state-row[data-state-id="20"]'), null);
        assertTrue(view.querySelector('.project-state-row[data-state-id="21"] .project-state-mandatory') !== null);
    } finally {
        restore();
    }
}

export async function testStateRemovalRequiresAReplacement() {
    const {view, fetchMock, restore} = await createView();
    try {
        const refinement = view.querySelector('.project-state-row[data-state-id="20"]');
        refinement.querySelector('.project-state-remove').click();
        await flush();
        assertEqual(requests(fetchMock, 'POST', '/api/projects/7/states/remove').length, 0);
        assertEqual(document.querySelector('.modal-backdrop'), null, 'validation should run before confirmation');
        assertTrue(!refinement.querySelector('.project-state-remove').disabled);
        const message = view.querySelector('.project-states-section .form-message');
        assertTrue(!message.hidden);
        assertTrue(message.textContent.includes('replacement'));
    } finally {
        restore();
    }
}

export async function testFieldCreateUpdateRemovePayloads() {
    let fields = [...FIELDS];
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/projects/7/fields' && options.method === 'POST') {
            const {name, fieldType, options: fieldOptions, required} = JSON.parse(options.body);
            fields = [...fields, {
                id: 32,
                name,
                fieldType,
                options: Array.isArray(fieldOptions) ? fieldOptions.join(',') : fieldOptions,
                required,
                position: fields.length + 1,
            }];
            return {status: 200, body: {fields}};
        }
        if (url === '/api/projects/7/fields/30' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            fields = fields.map((field) => (field.id === 30 ? {...field, ...body} : field));
            return {status: 200, body: {fields}};
        }
        if (url === '/api/projects/7/fields/remove' && options.method === 'POST') {
            const {fieldId} = JSON.parse(options.body);
            fields = fields.filter((field) => String(field.id) !== String(fieldId));
            return {status: 200, body: {fields}};
        }
        return undefined;
    }, () => defaultDetail({fields}));
    try {
        const createForm = view.querySelector('.project-field-create-form');
        createForm.querySelector('input[name="fieldName"]').value = 'Severity';
        const typeSelect = createForm.querySelector('select[name="fieldType"]');
        typeSelect.value = 'select';
        typeSelect.dispatchEvent(new Event('change', {bubbles: true}));
        assertTrue(!createForm.querySelector('input[name="fieldOptions"]').disabled);
        createForm.querySelector('input[name="fieldOptions"]').value = 'Low, High';
        createForm.querySelector('input[name="fieldRequired"]').checked = true;
        await submit(createForm);

        const createCalls = requests(fetchMock, 'POST', '/api/projects/7/fields');
        assertEqual(createCalls.length, 1);
        assertEqual(
            JSON.stringify(jsonBody(createCalls[0])),
            JSON.stringify({
                name: 'Severity',
                fieldType: 'select',
                options: ['Low', 'High'],
                required: true,
            }),
        );
        assertEqual(detailCalls(fetchMock).length, 1, 'the field list response is applied directly');
        const created = view.querySelector('.project-field-row[data-field-id="32"]');
        assertTrue(created !== null);
        assertEqual(created.querySelector('.project-field-options').value, 'Low, High');

        const estimate = view.querySelector('.project-field-row[data-field-id="30"]');
        estimate.querySelector('.project-field-name').value = 'Story points';
        const estimateType = estimate.querySelector('.project-field-type');
        estimateType.value = 'select';
        estimateType.dispatchEvent(new Event('change', {bubbles: true}));
        estimate.querySelector('.project-field-options').value = '1, 2, 3';
        await submit(estimate.querySelector('.project-field-form'));

        const updateCalls = requests(fetchMock, 'PATCH', '/api/projects/7/fields/30');
        assertEqual(updateCalls.length, 1);
        assertEqual(
            JSON.stringify(jsonBody(updateCalls[0])),
            JSON.stringify({
                name: 'Story points',
                fieldType: 'select',
                options: ['1', '2', '3'],
                required: true,
            }),
        );
        assertEqual(
            view.querySelector('.project-field-row[data-field-id="30"] .project-field-name').value,
            'Story points',
        );

        const platform = view.querySelector('.project-field-row[data-field-id="31"]');
        const removeButton = platform.querySelector('.project-field-remove');
        const dialog = openConfirmDialog(removeButton);
        assertConfirmDialog(
            dialog,
            ['Platform', 'Alpha', 'deletes the field definition', 'stored task values'],
            'Remove field',
            'Keep field',
        );
        assertTrue(removeButton.disabled, 'the field control should be guarded while confirmation is pending');
        assertEqual(requests(fetchMock, 'POST', '/api/projects/7/fields/remove').length, 0);
        await confirmOpenDialog(dialog);
        const removeCalls = requests(fetchMock, 'POST', '/api/projects/7/fields/remove');
        assertEqual(removeCalls.length, 1);
        assertEqual(JSON.stringify(jsonBody(removeCalls[0])), JSON.stringify({fieldId: 31}));
        assertEqual(view.querySelector('.project-field-row[data-field-id="31"]'), null);
    } finally {
        restore();
    }
}

export async function testFieldUpdateConflictShowsStoredValueMessage() {
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/projects/7/fields/31' && options.method === 'PATCH') {
            return {status: 409, body: null};
        }
        return undefined;
    });
    try {
        const platform = view.querySelector('.project-field-row[data-field-id="31"]');
        platform.querySelector('.project-field-options').value = 'Web';
        await submit(platform.querySelector('.project-field-form'));

        const updateCalls = requests(fetchMock, 'PATCH', '/api/projects/7/fields/31');
        assertEqual(updateCalls.length, 1);
        assertEqual(
            JSON.stringify(jsonBody(updateCalls[0])),
            JSON.stringify({
                name: 'Platform',
                fieldType: 'select',
                options: ['Web'],
                required: false,
            }),
        );
        const message = view.querySelector('.project-fields-section .form-message');
        assertTrue(!message.hidden);
        assertTrue(
            message.textContent.includes('stored task values'),
            'the conflict should explain that stored task values do not match the new definition',
        );
        assertTrue(!platform.querySelector('.project-field-save').disabled);
        assertEqual(platform.querySelector('.project-field-options').value, 'Web');
    } finally {
        restore();
    }
}

export async function testFieldCreatePayloadUsesFieldTypeForEveryType() {
    const {view, fetchMock, restore} = await createView((url, options) => {
        if (url === '/api/projects/7/fields' && options.method === 'POST') {
            const body = JSON.parse(options.body);
            return {
                status: 200,
                body: {
                    fields: [{
                        id: 32,
                        name: body.name,
                        fieldType: body.fieldType,
                        options: body.options ?? null,
                        required: body.required,
                        position: 1,
                    }],
                },
            };
        }
        return undefined;
    });
    try {
        const createForm = view.querySelector('.project-field-create-form');
        for (const fieldType of ['text', 'number', 'date', 'select', 'checkbox']) {
            createForm.querySelector('input[name="fieldName"]').value = 'Field ' + fieldType;
            const typeSelect = createForm.querySelector('select[name="fieldType"]');
            typeSelect.value = fieldType;
            typeSelect.dispatchEvent(new Event('change', {bubbles: true}));
            if (fieldType === 'select') {
                createForm.querySelector('input[name="fieldOptions"]').value = 'One, Two';
            }
            await submit(createForm);
        }

        const createCalls = requests(fetchMock, 'POST', '/api/projects/7/fields');
        assertEqual(createCalls.length, 5);
        assertEqual(
            createCalls.map((call) => jsonBody(call).fieldType).join(','),
            'text,number,date,select,checkbox',
        );
        assertTrue(createCalls.every((call) => !Object.hasOwn(jsonBody(call), 'type')));
        assertEqual(
            JSON.stringify(jsonBody(createCalls[3]).options),
            JSON.stringify(['One', 'Two']),
        );
    } finally {
        restore();
    }
}

export async function testMemberStateAndFieldRemovalDismissalsSendNoRequest() {
    const {view, fetchMock, restore} = await createView();
    try {
        const state = view.querySelector('.project-state-row[data-state-id="20"]');
        state.querySelector('.project-state-replacement').value = '21';
        const cases = [
            {
                button: view.querySelector('.project-member[data-user-id="2"] .project-member-remove'),
                path: '/api/projects/7/members/remove',
            },
            {
                button: state.querySelector('.project-state-remove'),
                path: '/api/projects/7/states/remove',
            },
            {
                button: view.querySelector('.project-field-row[data-field-id="31"] .project-field-remove'),
                path: '/api/projects/7/fields/remove',
            },
        ];
        for (const testCase of cases) {
            for (const method of ['cancel', 'escape', 'backdrop']) {
                const dialog = openConfirmDialog(testCase.button);
                assertEqual(document.querySelectorAll('.modal-backdrop').length, 1);
                await dismissOpenDialog(dialog, method);
                assertEqual(
                    requests(fetchMock, 'POST', testCase.path).length,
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

export async function testRemovalConfirmationGuardsDoubleActivationAndShowsErrors() {
    const cases = [
        {
            selector: '.project-member[data-user-id="2"] .project-member-remove',
            path: '/api/projects/7/members/remove',
            messageSelector: '.project-members-section .form-message',
        },
        {
            selector: '.project-state-row[data-state-id="20"] .project-state-remove',
            path: '/api/projects/7/states/remove',
            messageSelector: '.project-states-section .form-message',
            prepare(view) {
                view.querySelector('.project-state-row[data-state-id="20"] .project-state-replacement').value = '21';
            },
        },
        {
            selector: '.project-field-row[data-field-id="31"] .project-field-remove',
            path: '/api/projects/7/fields/remove',
            messageSelector: '.project-fields-section .form-message',
        },
    ];
    for (const testCase of cases) {
        const response = deferred();
        const {view, fetchMock, restore} = await createView((url, options) => {
            if (new URL(url, 'http://localhost').pathname === testCase.path && options.method === 'POST') {
                return response.promise;
            }
            return undefined;
        });
        try {
            testCase.prepare?.(view);
            const button = view.querySelector(testCase.selector);
            button.click();
            button.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
            const dialogs = document.querySelectorAll('.modal-backdrop');
            assertEqual(dialogs.length, 1, 'double activation should open only one dialog');
            const confirm = dialogs[0].querySelector('.modal-actions .button--primary');
            confirm.click();
            confirm.click();
            await flush();

            assertEqual(requests(fetchMock, 'POST', testCase.path).length, 1, 'confirmation should POST exactly once');
            assertTrue(button.disabled, 'the source control should stay disabled while the request is pending');
            button.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
            assertEqual(requests(fetchMock, 'POST', testCase.path).length, 1, 'a pending request should not be duplicated');

            response.resolve({status: 500, body: null});
            await flush();
            const message = view.querySelector(testCase.messageSelector);
            assertTrue(!message.hidden, 'the failure should appear in the existing section message box');
            assertTrue(message.textContent.includes('Something went wrong on the server'));
            assertTrue(!button.disabled, 'the source control should be re-enabled after an error');
            assertEqual(requests(fetchMock, 'POST', testCase.path).length, 1);
        } finally {
            response.resolve({status: 500, body: null});
            document.querySelectorAll('.modal-backdrop .modal-cancel').forEach((cancel) => cancel.click());
            await flush();
            restore();
        }
    }
}

export async function testEditRedirectsToLoginWhenUnauthorized() {
    const {navigateCalls, restore} = await createView((url) => {
        if (url === '/api/projects/7') {
            return {status: 401, body: null};
        }
        return undefined;
    });
    try {
        assertEqual(navigateCalls.join(','), '/login');
    } finally {
        restore();
    }
}

export async function testHostileProjectEditValuesRenderAsText() {
    const hostileProjectName = '<script>window.__hostileProjectEdit = 1</script><img src=x onerror="window.__hostileProjectEdit = 1">Project';
    const hostileSlug = '"><svg/onload="window.__hostileProjectEdit = 1">slug';
    const hostileTaskShort = '<script>window.__hostileProjectEdit = 1</script>ALP';
    const hostileMember = '<img src=x onerror="window.__hostileProjectEdit = 1">Member';
    const hostileState = '<script>window.__hostileProjectEdit = 1</script><svg/onload="window.__hostileProjectEdit = 1">State';
    const hostileFieldName = '"><script>window.__hostileProjectEdit = 1</script>Field';
    const hostileOptionOne = '<img src=x onerror="window.__hostileProjectEdit = 1">One';
    const hostileOptionTwo = '"><svg/onload="window.__hostileProjectEdit = 1">Two';
    const hostileProject = {
        id: 7,
        name: hostileProjectName,
        slug: hostileSlug,
        taskShort: hostileTaskShort,
        ownerId: 1,
    };
    const detail = defaultDetail({
        project: {id: 7, name: hostileProjectName, slug: hostileSlug, taskShort: hostileTaskShort, ownerId: 1},
        members: [{id: 2, displayName: hostileMember}],
        states: [
            {id: 20, name: hostileState, kind: 'custom', position: 1},
            {id: 21, name: 'TODO', kind: 'todo', position: 2},
        ],
        fields: [
            {
                id: 30,
                name: hostileFieldName,
                fieldType: 'select',
                options: [hostileOptionOne, hostileOptionTwo],
                required: true,
                position: 1,
            },
        ],
    });
    const {view, restore} = await createView((url) => (
        url === '/api/projects'
            ? {status: 200, body: {owned: [hostileProject], assigned: []}}
            : undefined
    ), detail);
    try {
        assertEqual(view.querySelector('.project-edit-title')?.textContent, `Edit ${hostileProjectName}`);
        assertEqual(view.querySelector('input[name="projectName"]')?.value, hostileProjectName);
        assertEqual(view.querySelector('input[name="projectSlug"]')?.value, hostileSlug);
        assertEqual(view.querySelector('input[name="projectTaskShort"]')?.value, hostileTaskShort);
        const sidebarLink = view.querySelector('.projects-sidebar-link');
        assertEqual(sidebarLink?.textContent, hostileProjectName);
        assertEqual(sidebarLink?.getAttribute('href'), '/projects/board?project=7');

        const member = view.querySelector('.project-member');
        assertEqual(member?.querySelector('.project-member-name')?.textContent, hostileMember);
        assertEqual(member?.querySelector('.project-member-remove')?.getAttribute('aria-label'), `Remove ${hostileMember}`);
        assertEqual(member?.querySelector('.project-member-id')?.textContent, '#2');

        const stateRow = view.querySelector('.project-state-row[data-state-id="20"]');
        assertEqual(stateRow?.querySelector('.project-state-name')?.textContent, hostileState);
        assertEqual(stateRow?.querySelector('.project-state-remove')?.getAttribute('aria-label'), `Remove state ${hostileState}`);
        const stateOptions = [...(stateRow?.querySelectorAll('select option') ?? [])].map((option) => option.textContent);
        assertTrue(stateOptions.includes('TODO'), 'replacement state options should stay inert');

        const fieldRow = view.querySelector('.project-field-row[data-field-id="30"]');
        assertEqual(fieldRow?.querySelector('.project-field-name')?.value, hostileFieldName);
        assertEqual(fieldRow?.querySelector('.project-field-options')?.value, `${hostileOptionOne}, ${hostileOptionTwo}`);
        assertEqual(fieldRow?.querySelector('.project-field-name')?.getAttribute('aria-label'), 'Field name');

        assertNoMarkup(view);
        assertInertAttributes(view);
        assertEqual(window.__hostileProjectEdit, undefined, 'hostile project edit values must not execute');
    } finally {
        restore();
    }
}
