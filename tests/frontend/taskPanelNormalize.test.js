import {assertDeepEqual, assertEqual, assertFalse, assertTrue} from './assert.js';
import {
    asArray,
    asObject,
    asText,
    buildProjectSuggestions,
    buildTaskSuggestions,
    captureDependencyDraft,
    captureProjectDraft,
    dependencyTitle,
    displayDate,
    isChecked,
    isTaskDetailResponse,
    isValidDateValue,
    membershipForProject,
    normalizeComments,
    normalizeTaskDetail,
    positiveInteger,
    readDynamicValue,
    supportsTextSelection,
    taskSuggestionDetails,
    taskSuggestionLabel,
} from '../../public/js/projects/taskPanel/normalize.js';

export function testShapeHelpersNormalizeOnlyCanonicalValues() {
    assertDeepEqual(asArray([1, 2]), [1, 2]);
    assertDeepEqual(asArray({0: 1}), []);
    assertDeepEqual(asArray(null), []);
    assertDeepEqual(asObject({id: 1}), {id: 1});
    assertDeepEqual(asObject([1]), {});
    assertDeepEqual(asObject(null), {});
    assertEqual(asText('value'), 'value');
    assertEqual(asText(5, 'fallback'), 'fallback');
    assertEqual(asText(null, ''), '');
    assertEqual(positiveInteger('07'), 7);
    assertEqual(positiveInteger(0), null);
    assertEqual(positiveInteger(-1), null);
    assertEqual(positiveInteger(1.5), null);
    assertEqual(positiveInteger('x'), null);
}

export function testProjectSuggestionsSortExcludeAndLimitDeterministically() {
    const payload = {
        owned: [
            {id: 5, name: 'Beta', taskShort: 'BET'},
            {id: '6', name: 'alpha', taskShort: 'ALP'},
            {id: 7, name: 'Alpha', taskShort: 'ALP'},
            {id: 0, name: 'Ignored', taskShort: 'IGN'},
            {id: 8, name: 'Excluded', taskShort: 'EXC'},
        ],
        assigned: [
            {id: 2, name: 'gamma', taskShort: 'GAM'},
            {id: 3, name: 'Delta', taskShort: 'DEL'},
            {id: 4, name: 'Alpha', taskShort: 'ALP'},
            {id: 'not-id', name: 'Bad', taskShort: 'BAD'},
        ],
    };
    const suggestions = buildProjectSuggestions(payload, new Set(['8']));
    assertDeepEqual(suggestions, [
        {id: 4, name: 'Alpha', label: 'Alpha (ALP)'},
        {id: 6, name: 'alpha', label: 'alpha (ALP)'},
        {id: 7, name: 'Alpha', label: 'Alpha (ALP)'},
        {id: 5, name: 'Beta', label: 'Beta (BET)'},
        {id: 3, name: 'Delta', label: 'Delta (DEL)'},
    ]);
    assertDeepEqual(buildProjectSuggestions(null, new Set()), []);
    assertDeepEqual(buildProjectSuggestions({owned: 'nope'}, new Set()), []);
}

export function testTaskSuggestionDetailsPreferActiveProjectAndFallbackByName() {
    const task = {
        id: '12',
        title: 'Ship it',
        projects: [
            {projectId: 3, projectName: 'Zeta', projectIdValue: 'ZET-3'},
            {projectId: 2, projectName: 'beta', projectIdValue: 'BET-2'},
            {projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-1'},
            {projectId: 0, projectName: 'Bad'},
        ],
    };
    assertDeepEqual(taskSuggestionDetails(task, 2), {
        id: 12,
        title: 'Ship it',
        projectId: 2,
        projectIdValue: 'BET-2',
    });
    assertDeepEqual(taskSuggestionDetails(task, 99), {
        id: 12,
        title: 'Ship it',
        projectId: 1,
        projectIdValue: 'ALP-1',
    });
    assertEqual(taskSuggestionLabel(task, 2), 'BET-2 / Ship it');
    assertEqual(taskSuggestionLabel({id: null, title: 'Detached'}, 1), 'Task #? / Detached');
    assertDeepEqual(taskSuggestionDetails({id: 4, title: 'No projects'}, 1), {
        id: 4,
        title: 'No projects',
        projectId: null,
        projectIdValue: '',
    });
}

export function testTaskSuggestionsExcludeAndLimitWithProjectLabels() {
    const payload = {
        tasks: [
            {id: 10, title: 'Ten', projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-10'}]},
            {id: 11, title: 'Eleven', projects: [{projectId: 2, projectName: 'Beta', projectIdValue: 'BET-11'}]},
            {id: 12, title: 'Twelve', projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-12'}]},
            {id: 13, title: 'Thirteen', projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-13'}]},
            {id: 14, title: 'Fourteen', projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-14'}]},
            {id: 15, title: 'Fifteen', projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-15'}]},
            {id: 0, title: 'Invalid'},
            {id: 16, title: 'Excluded'},
        ],
    };
    const suggestions = buildTaskSuggestions(payload, 2, new Set(['16']));
    assertEqual(suggestions.length, 5);
    assertDeepEqual(suggestions.map((entry) => entry.id), [10, 11, 12, 13, 14]);
    assertEqual(suggestions[1].label, 'BET-11 / Eleven');
    assertEqual(suggestions[0].projectId, 1);
    assertEqual(suggestions[0].projectIdValue, 'ALP-10');
    assertDeepEqual(buildTaskSuggestions({}, 1, new Set()), []);
}

export function testNormalizeTaskDetailCanonicalFieldsMembershipsAndRelations() {
    const normalized = normalizeTaskDetail({
        id: 7,
        title: 9,
        description: null,
        priority: 'not-number',
        revision: 0,
        created: 5,
        hiddenDependencyCount: -4,
        projects: [
            {
                projectId: 1,
                projectName: 'Alpha',
                projectIdValue: 'ALP-1',
                stateId: 2,
                stateName: 'TODO',
                states: [
                    {id: 2, name: 'TODO', kind: 'TODO', position: 2},
                    {id: 1, name: 'Refinement', kind: 'custom', position: 1},
                    {name: '', kind: null},
                ],
            },
        ],
        availableFields: [
            {id: 5, name: 'Later', fieldType: 'SELECT', options: ['A', '', 3], required: true, position: 2},
            {id: 3, fieldType: 'TEXT', options: 'bad', position: 1},
        ],
        fieldValues: {5: 'A', '03': 4},
        dependencies: [
            {
                id: 8,
                title: 'Dep',
                projects: [
                    {projectId: 1, projectIdValue: 'ALP-8', stateId: 2, stateName: 'TODO', stateKind: 'TODO'},
                    {projectId: 2, projectIdValue: 'BET-8', stateId: 5, stateName: 'WIP', stateKind: 'wip'},
                ],
            },
            {id: null, title: 'Dropped'},
        ],
        dependents: [
            {
                id: 9,
                title: 'Blocked',
                projects: [{projectId: 2, projectIdValue: 'BET-9', stateId: 6, stateName: 'QA', stateKind: 'custom'}],
            },
        ],
    }, 2);

    assertEqual(normalized.id, 7);
    assertEqual(normalized.title, '');
    assertEqual(normalized.description, '');
    assertEqual(normalized.priority, 10);
    assertEqual(normalized.revision, 1);
    assertEqual(normalized.created, '');
    assertEqual(normalized.hiddenDependencyCount, 0);
    assertEqual(normalized.memberships.length, 1);
    assertEqual(normalized.memberships[0].states.length, 2);
    assertDeepEqual(normalized.memberships[0].states.map((state) => state.id), [2, 1]);
    assertEqual(normalized.memberships[0].states[0].kind, 'todo');
    assertDeepEqual(normalized.fields.map((field) => field.id), [3, 5]);
    assertEqual(normalized.fields[0].name, 'Field 2');
    assertEqual(normalized.fields[1].type, 'select');
    assertDeepEqual(normalized.fields[1].options, ['A']);
    assertEqual(normalized.fields[1].required, true);
    assertEqual(normalized.fieldValues.get('5'), 'A');
    assertEqual(normalized.fieldValues.get('03'), 4);
    assertEqual(normalized.dependencies.length, 2);
    assertEqual(normalized.dependencies[0].taskId, 8);
    assertEqual(normalized.dependencies[0].projectIdValue, 'BET-8');
    assertEqual(normalized.dependencies[0].stateName, 'WIP');
    assertEqual(normalized.dependencies[0].stateKind, 'wip');
    assertEqual(normalized.dependents.length, 1);
    assertEqual(normalized.dependents[0].projectId, 2);
    assertEqual(normalized.dependents[0].stateName, 'QA');
    assertTrue(isTaskDetailResponse({id: 1}));
    assertFalse(isTaskDetailResponse({id: null}));
    assertFalse(isTaskDetailResponse([]));
    assertFalse(isTaskDetailResponse(null));
}

export function testNormalizeCommentsDecisionShapesAndOrdering() {
    const comments = normalizeComments({
        comments: [
            {
                id: 1,
                authorDisplayName: 4,
                body: 'Hello',
                created: '2026-01-01',
                edited: true,
                canEdit: true,
                decision: {
                    type: 'options',
                    status: 'undecided',
                    canDecide: true,
                    options: [
                        {id: 2, label: 'B', text: null, position: 2},
                        {id: 1, label: 'A', text: 'Alpha', position: 1},
                    ],
                },
            },
            {id: 2, decision: {type: 'simple', status: 'decided', canDecide: true}},
            {id: undefined, body: 'Dropped'},
            {id: 3, decision: 'invalid'},
        ],
    });
    assertEqual(comments.length, 3);
    assertEqual(comments[0].authorDisplayName, 'Unknown');
    assertEqual(comments[0].body, 'Hello');
    assertEqual(comments[0].edited, true);
    assertEqual(comments[0].canEdit, true);
    assertEqual(comments[0].canDelete, false);
    assertEqual(comments[0].decision.status, 'undecided');
    assertEqual(comments[0].decision.canDecide, true);
    assertDeepEqual(comments[0].decision.options.map((option) => option.id), [1, 2]);
    assertEqual(comments[0].decision.options[1].text, null);
    assertEqual(comments[1].decision.type, 'simple');
    assertEqual(comments[1].decision.status, 'decided');
    assertEqual(comments[1].decision.canDecide, false);
    assertEqual(comments[2].decision, null);
    assertDeepEqual(normalizeComments(null), []);
}

export function testFormattersAndFieldValueHelpers() {
    assertEqual(displayDate(null), 'Unknown');
    assertEqual(displayDate(''), 'Unknown');
    assertEqual(displayDate(0), '0');
    assertEqual(displayDate('2026-01-02'), '2026-01-02');
    assertEqual(dependencyTitle({taskId: 5, title: ''}), 'Task #5');
    assertEqual(dependencyTitle({taskId: 5, title: 'Title'}), 'Title');
    const task = {memberships: [{projectId: 1}, {projectId: 2}]};
    assertEqual(membershipForProject(task, 2), task.memberships[1]);
    assertEqual(membershipForProject(task, 9), task.memberships[0]);
    assertEqual(membershipForProject(task, null), task.memberships[0]);
    assertEqual(isChecked(true), true);
    assertEqual(isChecked(1), true);
    assertEqual(isChecked('1'), true);
    assertEqual(isChecked('true'), true);
    assertEqual(isChecked('on'), true);
    assertEqual(isChecked('0'), false);
    assertEqual(isChecked(0), false);
    assertEqual(readDynamicValue({type: 'checkbox'}, {checked: true, value: 'ignored'}), '1');
    assertEqual(readDynamicValue({type: 'checkbox'}, {checked: false, value: 'ignored'}), '0');
    assertEqual(readDynamicValue({type: 'text'}, {checked: true, value: 'value'}), 'value');
    assertTrue(isValidDateValue('2024-02-29'));
    assertFalse(isValidDateValue('2023-02-29'));
    assertFalse(isValidDateValue('2024-2-9'));
    assertFalse(isValidDateValue('not-a-date'));
}

export function testTextSelectionAndDraftCaptureHelpers() {
    const textarea = document.createElement('textarea');
    const textInput = document.createElement('input');
    textInput.type = 'text';
    const numberInput = document.createElement('input');
    numberInput.type = 'number';
    const div = document.createElement('div');
    assertTrue(supportsTextSelection(textarea));
    assertTrue(supportsTextSelection(textInput));
    assertFalse(supportsTextSelection(numberInput));
    assertFalse(supportsTextSelection(div));

    assertEqual(captureDependencyDraft(null), null);
    assertDeepEqual(captureDependencyDraft({
        relation: 'blocks',
        input: {value: 'input value'},
        value: 'stored',
        selected: {id: 2},
    }), {relation: 'blocks', value: 'input value', selected: {id: 2}});
    assertDeepEqual(captureDependencyDraft({
        relation: 'dependsOn',
        value: 'stored',
        selected: null,
    }), {relation: 'dependsOn', value: 'stored', selected: null});
    assertEqual(captureProjectDraft(null), null);
    assertDeepEqual(captureProjectDraft({
        input: {value: 'query'},
        value: 'stored',
        selected: {id: 3},
    }), {value: 'query', selected: {id: 3}});
    assertDeepEqual(captureProjectDraft({value: 'fallback'}), {value: 'fallback', selected: null});
}
