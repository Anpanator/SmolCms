import {assertEqual, assertTrue} from './assert.js';
import {ApiError} from '../../public/js/api.js';
import {createMessageBox} from '../../public/js/forms.js';
import {
    fieldOptionsOf,
    fieldTypeOf,
    handleApiError,
    memberLabel,
    memberUserId,
    normalizeProjectDetail,
    normalizeProjectList,
    normalizeTask,
    parseEntityId,
    projectIdOf,
    stateIsMandatory,
} from '../../public/js/projects/adminProjects.js';

export async function testNormalizeProjectListDefaultsToEmptyArrays() {
    assertEqual(JSON.stringify(normalizeProjectList(null)), JSON.stringify({owned: [], assigned: []}));
    const project = {id: 3, name: 'Alpha'};
    const normalized = normalizeProjectList({owned: [project], assigned: 'not-a-list'});
    assertEqual(normalized.owned.length, 1);
    assertEqual(normalized.owned[0].name, 'Alpha');
    assertEqual(normalized.assigned.length, 0);
}

export async function testNormalizeProjectDetailHandlesNestedAndFlatPayloads() {
    const nested = normalizeProjectDetail({
        project: {id: 7, name: 'Alpha', slug: 'alpha', taskShort: 'ALP', ownerId: 1},
        isOwner: true,
        members: [{id: 2, displayName: 'Amy'}],
        states: [
            {id: 2, name: 'WIP', kind: 'wip', position: 2},
            {id: 1, name: 'TODO', kind: 'todo', position: 1},
        ],
        fields: [
            {id: 4, name: 'Second', position: 2},
            {id: 3, name: 'First', position: 1},
        ],
    });
    assertEqual(nested.project.id, 7);
    assertTrue(nested.isOwner === true);
    assertEqual(nested.members.length, 1);
    assertEqual(nested.states.map((state) => state.name).join(','), 'TODO,WIP');
    assertEqual(nested.fields.map((field) => field.name).join(','), 'First,Second');

    const flat = normalizeProjectDetail({
        id: 9,
        name: 'Beta',
        members: [],
        states: [],
        fields: [],
    });
    assertEqual(flat.project.id, 9);
    assertEqual(flat.isOwner, null, 'a flat payload has no owner flag');
    assertEqual(flat.members.length, 0);
}

export async function testProjectHelpersDeriveMandatoryStatesAndFieldOptions() {
    assertTrue(stateIsMandatory({kind: 'todo'}));
    assertTrue(stateIsMandatory({kind: 'done'}));
    assertTrue(stateIsMandatory({kind: 'rejected'}));
    assertTrue(stateIsMandatory({kind: 'custom', mandatory: true}));
    assertTrue(!stateIsMandatory({kind: 'custom'}));
    assertEqual(fieldTypeOf({type: 'select'}), 'select');
    assertEqual(fieldTypeOf({fieldType: 'CHECKBOX'}), 'checkbox');
    assertEqual(fieldTypeOf({type: 'nonsense'}), 'text');
    assertEqual(fieldOptionsOf({options: ' One, Two ,, Three '}).join('|'), 'One|Two|Three');
    assertEqual(fieldOptionsOf({options: ['A', ' B ', '']}).join('|'), 'A|B');
    assertEqual(fieldOptionsOf({field_options: 'X,Y'}).join('|'), 'X|Y');
    assertEqual(fieldTypeOf({field_type: 'date'}), 'date');
    assertEqual(projectIdOf({id: '12'}), 12);
    assertEqual(projectIdOf({projectId: 0}), null);
}

export async function testNormalizeTaskCollectsProjectIdsAndStates() {
    const task = normalizeTask({
        id: '5',
        title: 'Fix board',
        description: 'Drag and drop',
        priority: 8,
        created: '2026-12-01 10:00:00',
        projects: [
            {projectId: 1, projectIdValue: 'ALP-1', state: {name: 'WIP'}},
            {projectId: 2, projectIdValue: 'BET-4', stateName: 'Done'},
        ],
    });
    assertEqual(task.id, 5);
    assertEqual(task.title, 'Fix board');
    assertEqual(task.projectIds.join(','), 'ALP-1,BET-4');
    assertEqual(task.states.join(','), 'WIP,Done');

    const direct = normalizeTask({
        id: 6,
        projectIdValues: ['ALP-2'],
        states: ['TODO', {name: 'QA'}],
        state: 'WIP',
    });
    assertEqual(direct.projectIds.join(','), 'ALP-2');
    assertEqual(direct.states.join(','), 'TODO,QA,WIP');

    const flat = normalizeTask({
        taskId: 7,
        projectIdValue: 'ALP-7',
        stateName: 'Done',
    });
    assertEqual(flat.id, 7);
    assertEqual(flat.projectIds.join(','), 'ALP-7');
    assertEqual(flat.states.join(','), 'Done');
}

export async function testMemberHelpersAndIdParsing() {
    assertEqual(memberUserId({userId: '4'}), 4);
    assertEqual(memberUserId({id: 6}), 6);
    assertEqual(memberUserId({user: {id: 7}}), 7);
    assertEqual(memberUserId(8), 8);
    assertEqual(memberUserId({id: 0}), null);
    assertEqual(memberLabel({displayName: 'Amy'}), 'Amy');
    assertEqual(memberLabel({loginName: 'amy'}), 'amy');
    assertEqual(memberLabel({user: {displayName: 'Nested'}}), 'Nested');
    assertEqual(memberLabel(9), 'User #9');
    assertEqual(memberLabel({userId: 8}), 'User #8');
    assertEqual(parseEntityId(' 42 '), 42);
    assertEqual(parseEntityId('0'), null);
    assertEqual(parseEntityId('4.5'), null);
    assertEqual(parseEntityId(-1), null);
}

export async function testHandleApiErrorMapsStatusesWithoutOwningNavigation() {
    const box = createMessageBox();
    handleApiError(new ApiError(401, null), box);
    assertEqual(box.textContent, 'Please log in to continue.');

    handleApiError(new ApiError(409, null), box, 'Slug taken.');
    assertEqual(box.textContent, 'Slug taken.');
    assertEqual(box.className.includes('form-message--error'), true);

    handleApiError(new ApiError(409, null), box);
    assertTrue(box.textContent.includes('conflicts'), 'the project fallback should not assume a login-name conflict');
}
