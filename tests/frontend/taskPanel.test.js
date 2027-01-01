import {assertDeepEqual, assertEqual, assertFalse, assertRejects, assertThrows, assertTrue, settle} from './assert.js';
import {assertInertAttributes, assertNoMarkup, deferred, mockFetch, submitForm, useFetch} from './mocks.js';
import {
    createTaskPanel,
    normalizeComments,
    normalizeTaskDetail,
    TASK_AUTO_SAVE_DELAY_MS,
} from '../../public/js/projects/taskPanel.js';
import {VALIDATION_CONTRACT} from '../../public/js/validationContract.js';
import {closeAllModals} from '../../public/js/modal.js';
import {
    assertPostDependenciesTypography,
} from './fixtures/postDependenciesTypography.js';
import {
    TASK_STATES as STATES,
    optionsDecision,
    simpleDecision,
    taskComment,
    taskDetail,
    taskProject,
    taskRelatedTask,
} from './fixtures/taskFixtures.js';
import {
    attachBoardLayout,
    createMeasuredLayoutCache,
    openMeasuredFrame,
    THEMES,
    VIEWPORT_WIDTHS,
} from './fixtures/layoutFrame.js';

function withSecondMembership(detail) {
    detail.projects.push(taskProject({
        projectId: 2,
        projectName: 'Beta',
        slug: 'beta',
        projectIdValue: 'BET-101',
        stateId: 11,
        stateName: 'TODO',
        stateKind: 'todo',
        position: 2,
        states: STATES,
    }));
    return detail;
}

function taskCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101'
    ));
}

function patchCalls(fetchMock) {
    return taskCalls(fetchMock).filter((call) => call.options.method === 'PATCH');
}

function successfulPatch(body) {
    const detail = taskDetail({revision: body.revision + 1});
    detail.title = body.title;
    detail.description = body.description;
    detail.priority = body.priority;
    detail.fieldValues = body.fieldValues;
    return {status: 200, body: detail};
}

function autoSaveHandler(onPatch = null) {
    return (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            return onPatch === null ? successfulPatch(body) : onPatch(body, options);
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    };
}

function pathCalls(fetchMock, path, method = null) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === path
        && (method === null || call.options.method === method)
    ));
}

function contentQuery(form, selector) {
    const panel = form.closest?.('.project-task-panel');
    return (panel ?? form).querySelector(selector);
}

function fillDraft(form, {
    title = 'Draft title',
    description = 'Draft description',
    priority = '3',
    note = 'draft note',
} = {}) {
    contentQuery(form, 'input[name="title"]').value = title;
    contentQuery(form, 'textarea[name="description"]').value = description;
    form.querySelector('input[name="priority"]').value = priority;
    form.querySelector('[data-field-id="21"] input').value = note;
    return form;
}

function openDependencyDraft(panel) {
    const root = panel.element ?? panel;
    const add = root.querySelector('.project-task-dependency-add');
    assertTrue(add !== null, 'the dependency section should have an add button');
    add.click();
    const form = root.querySelector('.project-task-dependency-form');
    assertTrue(form !== null, 'the add button should open one unsaved dependency row');
    return form;
}

function openProjectForm(panel) {
    const root = panel.element ?? panel;
    const add = root.querySelector('.project-task-project-add');
    assertTrue(add !== null, 'the Projects section should have an add button');
    if (add.getAttribute('aria-expanded') !== 'true') {
        add.click();
    }
    const form = root.querySelector('.project-task-project-form');
    assertTrue(form !== null && !form.hidden, 'the add button should reveal the project form');
    return form;
}

function inputValue(control, value) {
    control.value = value;
    control.dispatchEvent(new Event('input', {bubbles: true}));
}

function keyDown(control, key) {
    control.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
}

function keyEvent(control, key, options = {}) {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
        ...options,
    });
    control.dispatchEvent(event);
    return event;
}

function changeValue(control, value) {
    if (control.type === 'checkbox' || control.type === 'radio') {
        control.checked = value;
    } else {
        control.value = value;
    }
    control.dispatchEvent(new Event('change', {bubbles: true}));
}

function assertSoleStateDisplay(row, stateId, stateName) {
    assertTrue(row !== null, 'the membership row should exist');
    const controls = row.querySelector('.project-task-state-controls');
    const selects = row.querySelectorAll('.project-task-state-select');
    assertEqual(selects.length, 1, 'the editable select should be the only current-state control');
    assertEqual(row.querySelector('.project-task-state-name'), null,
        'the duplicate read-only state badge must not be rendered');
    assertEqual(controls.children.length, 1, 'the state cell should contain only the select');
    assertTrue(controls.children[0] === selects[0]);
    assertEqual(selects[0].value, String(stateId));
    assertEqual(selects[0].selectedOptions[0]?.textContent, stateName,
        'the selected option should be the sole visible current-state value');
}

function assertDependencyColumnOrder(row) {
    assertTrue(row !== null, 'the dependency row should exist');
    assertEqual(row.children.length, 5,
        'dependency rows must use relation/Project-ID/title/state/action columns');
    const expectedClasses = [
        'project-task-dependency-relation',
        'project-task-dependency-project',
        'project-task-dependency-title',
        'project-task-dependency-state-cell',
        'project-task-dependency-actions',
    ];
    expectedClasses.forEach((className, index) => {
        assertTrue(row.children[index].classList.contains(className),
            `dependency cell ${index + 1} must be ${className}`);
    });
    assertTrue(row.children[4].classList.contains('project-task-remove-column'),
        'the action must remain the fifth and final cell');
}

function assertDependencyStateBadge(row, visibleText, accessibleName) {
    assertDependencyColumnOrder(row);
    const badges = row.querySelectorAll('.project-task-dependency-state');
    assertEqual(badges.length, 1, 'each related-task row should have exactly one state badge');
    const badge = badges[0];
    assertTrue(!badge.textContent.startsWith('State:'),
        'visible state badges and placeholders must not have a State: prefix');
    assertEqual(badge.textContent, visibleText,
        'visible text must contain only the state name or unavailable placeholder');
    assertEqual(badge.getAttribute('role'), 'note');
    assertEqual(badge.getAttribute('aria-label'), accessibleName,
        'the programmatic accessible name must retain its existing context');
    const titleCell = row.children[2];
    const stateCell = row.children[3];
    assertTrue(stateCell.contains(badge), 'the state badge must occupy its own state cell');
    assertTrue(stateCell.firstElementChild === badge && stateCell.children.length === 1,
        'the state cell must contain only its badge');
    assertEqual(titleCell.querySelector('.project-task-dependency-state'), null,
        'the old above-title badge placement is forbidden');
    return badge;
}

function assertDraftStatePlaceholder(row) {
    return assertDependencyStateBadge(
        row,
        '—',
        'Dependency state unavailable until saved',
    );
}

function styleFor(element) {
    return element.ownerDocument.defaultView.getComputedStyle(element);
}

function widthOf(element) {
    return element.getBoundingClientRect().width;
}

function cellPaddingWidth(cell) {
    const style = styleFor(cell);
    return Number.parseFloat(style.paddingLeft) + Number.parseFloat(style.paddingRight);
}

function dependencyQueryWidth(panel) {
    const style = styleFor(panel);
    return widthOf(panel)
        - Number.parseFloat(style.borderLeftWidth) - Number.parseFloat(style.borderRightWidth)
        - Number.parseFloat(style.paddingLeft) - Number.parseFloat(style.paddingRight);
}

function intrinsicWidth(element, sizing = 'max-content') {
    const probe = element.cloneNode(true);
    probe.removeAttribute('id');
    probe.style.setProperty('position', 'absolute', 'important');
    probe.style.setProperty('width', sizing, 'important');
    probe.style.setProperty('max-width', 'none', 'important');
    probe.style.setProperty('visibility', 'hidden', 'important');
    element.parentElement.append(probe);
    const width = widthOf(probe);
    probe.remove();
    return width;
}

function intrinsicWidths(elements, sizing = 'max-content') {
    const probes = elements.map((element) => {
        if (element === null) {
            return null;
        }
        const probe = element.cloneNode(true);
        probe.removeAttribute('id');
        probe.style.setProperty('position', 'absolute', 'important');
        probe.style.setProperty('width', sizing, 'important');
        probe.style.setProperty('max-width', 'none', 'important');
        probe.style.setProperty('visibility', 'hidden', 'important');
        element.parentElement.append(probe);
        return probe;
    });
    try {
        return probes.map((probe) => probe === null ? null : widthOf(probe));
    } finally {
        for (const probe of probes) {
            probe?.remove();
        }
    }
}

function assertWidthClose(actual, expected, message) {
    assertTrue(
        Math.abs(actual - expected) <= 2,
        `${message}: expected ${expected}px, got ${actual}px`,
    );
}

function assertNoBreakStyle(element, label) {
    assertTrue(element !== null, `${label}: expected an element`);
    const style = styleFor(element);
    assertEqual(style.whiteSpace, 'nowrap', `${label}: white-space must prevent breaks`);
    assertEqual(style.overflowWrap, 'normal', `${label}: overflow-wrap must remain normal`);
    assertEqual(style.wordBreak, 'normal', `${label}: word-break must remain normal`);
}

function assertStateWrapStyle(element, label) {
    assertTrue(element !== null, `${label}: expected a state badge`);
    const style = styleFor(element);
    assertEqual(style.whiteSpace, 'normal', `${label}: state text must wrap at word boundaries`);
    assertEqual(style.overflowWrap, 'anywhere', `${label}: unbroken state tokens need a wrapping fallback`);
    assertEqual(style.wordBreak, 'normal', `${label}: state word-break must remain normal`);
}

function assertSingleLine(element, label) {
    const lines = textLineCount(element);
    assertEqual(lines, 1, `${label}: expected exactly one line`);
    return lines;
}

function assertDependencyContentColumns(table) {
    const rows = [...table.querySelectorAll('tr.project-task-dependency')];
    assertTrue(rows.length > 0, 'the dependency layout fixture should contain rows');
    const relationContents = rows.map((row) => {
        const cell = row.children[0];
        return cell.querySelector('.project-task-dependency-relation-select')
            ?? cell.querySelector('.project-task-dependency-relation-icon');
    });
    const relationIntrinsicWidths = intrinsicWidths(relationContents);
    const relationWidth = Math.max(...rows.map((row, index) => {
        const cell = row.children[0];
        const select = cell.querySelector('.project-task-dependency-relation-select');
        const content = relationContents[index];
        const margin = select === null ? Number.parseFloat(styleFor(content).marginRight) : 0;
        return relationIntrinsicWidths[index] + margin + cellPaddingWidth(cell);
    }));
    const projectContents = rows.map((row) => {
        const content = row.children[1].querySelector(
            '.project-task-dependency-link, .project-task-dependency-draft-project',
        );
        assertTrue(content !== null, 'each layout fixture row should have visible Project ID content');
        return content;
    });
    const projectIntrinsicWidths = intrinsicWidths(projectContents);
    const projectWidth = Math.max(...rows.map((row, index) => (
        projectIntrinsicWidths[index] + cellPaddingWidth(row.children[1])
    )));
    const stateContents = rows.map((row) => {
        const badge = row.children[3].querySelector('.project-task-dependency-state');
        assertTrue(badge !== null, 'each layout fixture row should have a state badge');
        return badge;
    });
    const stateIntrinsicWidths = intrinsicWidths(stateContents);
    const stateWidth = Math.max(...rows.map((row, index) => {
        const cell = row.children[3];
        const naturalWidth = stateIntrinsicWidths[index] + cellPaddingWidth(cell);
        const cap = Number.parseFloat(styleFor(cell).maxWidth) || Number.POSITIVE_INFINITY;
        return Math.min(naturalWidth, cap);
    }));
    const actionContents = rows.map((row) => (
        row.children[4].querySelector('.project-task-dependency-actions .button')
    ));
    const actionIntrinsicWidths = intrinsicWidths(actionContents);
    const actionWidth = Math.max(...rows.map((row, index) => {
        const cell = row.children[4];
        const contentWidth = actionContents[index] === null
            ? 0
            : actionIntrinsicWidths[index] + cellPaddingWidth(cell);
        const minimumWidth = Number.parseFloat(styleFor(cell).minWidth) || 0;
        return Math.max(contentWidth, minimumWidth);
    }));
    const tableWidth = widthOf(rows[0]);
    for (const row of rows) {
        assertDependencyColumnOrder(row);
        for (const index of [0, 1, 4]) {
            assertNoBreakStyle(row.children[index], `dependency cell ${index + 1}`);
        }
        const titleStyle = styleFor(row.children[2]);
        assertEqual(titleStyle.whiteSpace, 'normal', 'the title cell must wrap long content');
        assertEqual(titleStyle.overflowWrap, 'anywhere', 'the title cell must wrap long content');
        assertEqual(titleStyle.wordBreak, 'normal', 'the title cell must retain normal word-break');
        const titleMinimum = Number.parseFloat(titleStyle.minWidth) || 0;
        assertTrue(titleMinimum === 0 || titleMinimum === 40,
            'the title cell may have only the scoped 2.5rem minimum');

        const relation = row.children[0].querySelector(
            '.project-task-dependency-relation-select, .project-task-dependency-relation-icon',
        );
        assertNoBreakStyle(relation, 'dependency relation content');
        const project = row.children[1].querySelector(
            '.project-task-dependency-link, .project-task-dependency-draft-project',
        );
        assertNoBreakStyle(project, 'dependency Project ID content');
        const badge = row.children[3].querySelector('.project-task-dependency-state');
        assertStateWrapStyle(badge, 'dependency state badge');
        assertStateWrapStyle(row.children[3], 'dependency state cell');
        assertEqual(styleFor(badge).maxWidth, '100%', 'the badge must fit inside its capped state cell');
        assertTrue(!badge.textContent.startsWith('State:'),
            'dependency state text must remain prefix-free');
        const stateStyle = styleFor(row.children[3]);
        assertEqual(stateStyle.minWidth, '0px', 'the state cell must not have a fixed minimum');
        assertTrue(Number.parseFloat(stateStyle.maxWidth) > 0,
            'the state cell must have a measured maximum width');
        const action = row.children[4].querySelector('.project-task-dependency-actions .button');
        if (action !== null) {
            assertNoBreakStyle(action, 'dependency action button');
            assertSingleLine(action, 'dependency action button');
        }

        const rowRelationWidth = widthOf(row.children[0]);
        const rowProjectWidth = widthOf(row.children[1]);
        const rowStateWidth = widthOf(row.children[3]);
        const rowActionWidth = widthOf(row.children[4]);
        assertWidthClose(rowRelationWidth, relationWidth,
            'the relation column should be content-sized');
        assertWidthClose(rowProjectWidth, projectWidth,
            'the Project ID column should be content-sized');
        assertWidthClose(rowStateWidth, stateWidth,
            'the state column should size to its content up to the measured cap');
        assertWidthClose(rowActionWidth, actionWidth,
            'the action column should size to its unbroken content');
        assertWidthClose(
            widthOf(row.children[2]),
            tableWidth - rowRelationWidth - rowProjectWidth - rowStateWidth - rowActionWidth,
            'the title column should receive all remaining table space',
        );
        assertTrue(widthOf(row.children[2]) > 0, 'the title column must retain positive space');
    }
    return {rows, relationWidth, projectWidth, stateWidth, actionWidth, tableWidth};
}

function textLineCount(element) {
    const range = element.ownerDocument.createRange();
    range.selectNodeContents(element);
    const lineTops = [...range.getClientRects()].map((rect) => rect.top.toFixed(2));
    return new Set(lineTops).size;
}

function assertNoHorizontalScrollAncestors(table, label, pageScrollExpected = false) {
    const panel = table.closest('.project-task-panel');
    assertTrue(panel !== null, `${label}: the dependency table needs its panel`);
    const doc = panel.ownerDocument;
    const view = doc.defaultView;
    for (let element = table.parentElement; element !== null; element = element.parentElement) {
        const style = styleFor(element);
        assertTrue(!['hidden', 'clip'].includes(style.overflowX),
            `${label}: ${element.tagName}.${element.className} must not clip horizontal content`);
        if (['auto', 'scroll'].includes(style.overflowX)) {
            assertTrue(element.scrollWidth <= element.clientWidth + 1,
                `${label}: ${element.tagName}.${element.className} has an internal horizontal scroll range`);
        }
        if (element === doc.documentElement) {
            break;
        }
    }
    assertEqual(styleFor(panel).overflowY, 'auto',
        `${label}: vertical panel scrolling must be preserved`);
    const root = doc.documentElement;
    if (pageScrollExpected) {
        assertTrue(root.scrollWidth > root.clientWidth + 1,
            `${label}: the sub-430 page must have a horizontal scroll range`);
        assertTrue(root.scrollWidth > view.innerWidth,
            `${label}: the sub-430 page must scroll beyond the viewport`);
    } else {
        assertTrue(root.scrollWidth <= view.innerWidth,
            `${label}: root delta must not be positive at 430+`);
        assertTrue(root.scrollWidth <= root.clientWidth,
            `${label}: the 430+ page must not have a horizontal scrollbar`);
    }
}

function assertDraftControlsContained(row, label) {
    const titleCell = row.children[2];
    const titleRect = titleCell.getBoundingClientRect();
    const titleStyle = styleFor(titleCell);
    const contentLeft = titleRect.left + Number.parseFloat(titleStyle.borderLeftWidth)
        + Number.parseFloat(titleStyle.paddingLeft);
    const contentRight = titleRect.right - Number.parseFloat(titleStyle.borderRightWidth)
        - Number.parseFloat(titleStyle.paddingRight);
    for (const control of row.querySelectorAll(
        '.project-task-dependency-suggest, .project-task-dependency-form .field-input, '
        + '.project-task-dependency-cancel',
    )) {
        const rect = control.getBoundingClientRect();
        assertTrue(
            rect.left >= contentLeft - 1 && rect.right <= contentRight + 1,
            `${label}: ${control.className} must stay inside the title cell content box `
                + `(control ${rect.left}..${rect.right}, title ${contentLeft}..${contentRight})`,
        );
    }
    assertEqual(row.querySelector('.project-task-dependency-submit'), null,
        `${label}: the draft must not contain an Add dependency button`);
    assertEqual(row.querySelector('.project-task-dependency-form [type="submit"]'), null,
        `${label}: the draft must rely on Enter or suggestion selection`);
    const cancel = row.querySelector('.project-task-dependency-cancel');
    assertTrue(titleCell.contains(cancel), `${label}: cancel must be in the title cell`);
    assertTrue(cancel.scrollWidth <= cancel.clientWidth + 1,
        `${label}: ${cancel.className} must not overflow horizontally`);
    assertNoBreakStyle(cancel, `${label}: draft cancel`);
    assertSingleLine(cancel, `${label}: draft cancel`);
}

function assertDependencyResponsiveColumns(table, expectedContentWidths = null) {
    const rows = [...table.querySelectorAll('tr.project-task-dependency')];
    assertTrue(rows.length > 0, 'the responsive layout fixture should contain rows');
    const tableWidth = widthOf(rows[0]);
    for (const row of rows) {
        assertDependencyColumnOrder(row);
        for (const index of [0, 1, 4]) {
            assertNoBreakStyle(row.children[index], `responsive dependency cell ${index + 1}`);
        }
        const titleStyle = styleFor(row.children[2]);
        assertEqual(titleStyle.whiteSpace, 'normal', 'the responsive title cell must wrap');
        assertEqual(titleStyle.overflowWrap, 'anywhere', 'the responsive title cell must wrap anywhere');
        assertEqual(titleStyle.wordBreak, 'normal', 'the responsive title cell must retain normal word-break');
        const relation = row.children[0].querySelector(
            '.project-task-dependency-relation-select, .project-task-dependency-relation-icon',
        );
        assertNoBreakStyle(relation, 'responsive dependency relation');
        const project = row.children[1].querySelector(
            '.project-task-dependency-link, .project-task-dependency-draft-project',
        );
        assertNoBreakStyle(project, 'responsive dependency Project ID');
        const badge = row.children[3].querySelector('.project-task-dependency-state');
        assertStateWrapStyle(badge, 'responsive dependency state badge');
        assertStateWrapStyle(row.children[3], 'responsive dependency state cell');
        assertEqual(styleFor(badge).maxWidth, '100%', 'the responsive state badge must fit its cell');
        const stateStyle = styleFor(row.children[3]);
        assertEqual(stateStyle.minWidth, '0px', 'the responsive state cell must not have a fixed minimum');
        assertTrue(Number.parseFloat(stateStyle.maxWidth) > 0,
            'the responsive state cell must have a measured cap');
        const action = row.children[4].querySelector('.project-task-dependency-actions .button');
        if (action !== null) {
            assertNoBreakStyle(action, 'responsive dependency action');
            assertSingleLine(action, 'responsive dependency action');
        }
        const columnWidths = [...row.children].map((cell) => widthOf(cell));
        if (expectedContentWidths !== null) {
            assertWidthClose(columnWidths[0], expectedContentWidths.relationWidth,
                'the relation column should be content-sized');
            assertWidthClose(columnWidths[1], expectedContentWidths.projectWidth,
                'the Project ID column should be content-sized');
            assertWidthClose(columnWidths[3], expectedContentWidths.stateWidth,
                'the state column should size to its content up to the measured cap');
            assertWidthClose(columnWidths[4], expectedContentWidths.actionWidth,
                'the action column should size to its unbroken content');
        }
        assertWidthClose(
            columnWidths[2],
            tableWidth - columnWidths[0] - columnWidths[1] - columnWidths[3] - columnWidths[4],
            'the responsive title column should receive the remaining table space',
        );
        assertTrue(columnWidths[2] > 0, 'the responsive title column must retain positive space');
    }
    return {
        rows,
        relationWidth: expectedContentWidths?.relationWidth ?? widthOf(rows[0].children[0]),
        projectWidth: expectedContentWidths?.projectWidth ?? widthOf(rows[0].children[1]),
        stateWidth: expectedContentWidths?.stateWidth ?? widthOf(rows[0].children[3]),
        actionWidth: expectedContentWidths?.actionWidth ?? widthOf(rows[0].children[4]),
        tableWidth,
    };
}

function assertDependencyPanelLayout(
    table,
    label,
    minimumTitleWidth = 0,
    pageScrollExpected = false,
    minimumPanelWidth = 0,
    checkIntrinsicSizing = true,
    expectedContentWidths = null,
) {
    const panel = table.closest('.project-task-panel');
    assertTrue(panel !== null, `${label}: the dependency table needs its panel`);
    const doc = panel.ownerDocument;
    const view = doc.defaultView;
    assertTrue(view !== null, `${label}: a window is required for layout measurements`);
    const section = table.closest('.project-task-dependency-section');
    assertEqual(panel.scrollWidth, panel.clientWidth, `${label}: panel scrollWidth must equal clientWidth`);
    assertEqual(section.scrollWidth, section.clientWidth,
        `${label}: section scrollWidth must equal clientWidth`);
    assertEqual(table.scrollWidth, table.clientWidth, `${label}: table scrollWidth must equal clientWidth`);
    // Measure natural widths on a sizing-cache miss, then compare those
    // expectations with actual cells on lightweight repeats.
    const layout = checkIntrinsicSizing
        ? assertDependencyContentColumns(table)
        : assertDependencyResponsiveColumns(table, expectedContentWidths);
    const panelRect = panel.getBoundingClientRect();
    const tableRect = table.getBoundingClientRect();
    const sectionRect = section.getBoundingClientRect();
    assertTrue(panelRect.width >= minimumPanelWidth,
        `${label}: panel width ${panelRect.width} must be at least ${minimumPanelWidth}px`);
    if (minimumPanelWidth > 0) {
        assertEqual(styleFor(panel).minWidth, `${minimumPanelWidth}px`,
            `${label}: computed panel min-width`);
    }
    if (!(tableRect.left >= panelRect.left - 1 && tableRect.right <= panelRect.right + 1)) {
        const containment = {
            panel: {
                left: panelRect.left,
                right: panelRect.right,
                width: panelRect.width,
                clientWidth: panel.clientWidth,
                scrollWidth: panel.scrollWidth,
            },
            table: {
                left: tableRect.left,
                right: tableRect.right,
                width: tableRect.width,
                clientWidth: table.clientWidth,
                scrollWidth: table.scrollWidth,
            },
            section: {
                left: sectionRect.left,
                right: sectionRect.right,
                width: sectionRect.width,
                clientWidth: section.clientWidth,
                scrollWidth: section.scrollWidth,
            },
            rows: layout.rows.map((row) => [...row.children].map((cell) => widthOf(cell))),
            root: {
                innerWidth: view.innerWidth,
                clientWidth: doc.documentElement.clientWidth,
                scrollWidth: doc.documentElement.scrollWidth,
            },
        };
        assertTrue(false, `${label}: the table must stay inside the panel: ${JSON.stringify(containment)}`);
    }
    assertNoHorizontalScrollAncestors(table, label, pageScrollExpected);

    const rowMetrics = [];
    for (const row of layout.rows) {
        const titleWidth = widthOf(row.children[2]);
        assertTrue(titleWidth >= minimumTitleWidth,
            `${label}: title width ${titleWidth} must be at least ${minimumTitleWidth}px`);
        const project = row.children[1].querySelector(
            '.project-task-dependency-link, .project-task-dependency-draft-project',
        );
        const projectLines = assertSingleLine(project, `${label}: Project ID`);
        const projectStyle = styleFor(project);
        const lineHeight = Number.parseFloat(projectStyle.lineHeight);
        if (Number.isFinite(lineHeight)) {
            assertTrue(Math.abs(project.getBoundingClientRect().height - lineHeight) <= 2.5,
                `${label}: Project ID height must equal one line`);
        }
        const badge = row.children[3].querySelector('.project-task-dependency-state');
        const action = row.children[4].querySelector('.project-task-dependency-actions .button');
        const actionCellRect = row.children[4].getBoundingClientRect();
        assertEqual(panel.scrollLeft, 0, `${label}: action visibility requires scrollLeft 0`);
        assertTrue(actionCellRect.left >= panelRect.left - 1 && actionCellRect.right <= panelRect.right + 1,
            `${label}: the action cell must be visible without horizontal scrolling`);
        rowMetrics.push({
            relation: row.getAttribute('data-relation'),
            widths: [...row.children].map((cell) => widthOf(cell)),
            projectLines,
            projectHeight: project.getBoundingClientRect().height,
            stateLines: textLineCount(badge),
            actionLines: action === null ? 0 : textLineCount(action),
        });
        if (row.classList.contains('project-task-dependency-draft')) {
            assertDraftControlsContained(row, label);
        }
    }

    const projectsTable = panel.querySelector('.project-task-projects-table');
    assertEqual(styleFor(projectsTable).tableLayout, 'fixed',
        `${label}: the separate Projects table must retain fixed layout`);
    for (const projectId of panel.querySelectorAll('.project-task-project-id')) {
        assertEqual(styleFor(projectId).whiteSpace, 'normal',
            `${label}: Projects Project ID wrapping must remain unchanged`);
        assertEqual(styleFor(projectId).overflowWrap, 'anywhere',
            `${label}: Projects Project ID must retain its existing wrapping`);
    }

    return {
        tableWidth: layout.tableWidth,
        relationWidth: layout.relationWidth,
        projectWidth: layout.projectWidth,
        stateWidth: layout.stateWidth,
        actionWidth: layout.actionWidth,
        rows: rowMetrics,
        panelWidth: panelRect.width,
        panelMinWidth: styleFor(panel).minWidth,
        panelOverflow: panel.scrollWidth - panel.clientWidth,
        rootClientWidth: doc.documentElement.clientWidth,
        rootHorizontalScrollbar: doc.documentElement.scrollWidth > doc.documentElement.clientWidth + 1,
        rootOverflow: doc.documentElement.scrollWidth - view.innerWidth,
    };
}

function measureDependencyLayout(
    cache,
    table,
    panel,
    label,
    keyParts,
    {
        minimumTitleWidth = 24,
        pageScrollExpected = false,
        minimumPanelWidth = 430,
        forceIntrinsic = false,
    } = {},
) {
    const cacheKey = cache.key(panel, keyParts);
    const expectedContentWidths = forceIntrinsic ? null : cache.get(cacheKey);
    const signature = assertDependencyPanelLayout(
        table,
        label,
        minimumTitleWidth,
        pageScrollExpected,
        minimumPanelWidth,
        expectedContentWidths === null,
        expectedContentWidths,
    );
    if (expectedContentWidths === null && !forceIntrinsic) {
        cache.set(cacheKey, {
            relationWidth: signature.relationWidth,
            projectWidth: signature.projectWidth,
            stateWidth: signature.stateWidth,
            actionWidth: signature.actionWidth,
        });
    }
    return signature;
}

function variableColor(name, property = 'color') {
    const probe = document.createElement('span');
    probe.style.setProperty(property, `var(${name})`);
    document.getElementById('test-fixture').append(probe);
    const value = getComputedStyle(probe).getPropertyValue(property);
    probe.remove();
    return value;
}

function fakeClock() {
    let now = 0;
    let nextId = 1;
    const timers = new Map();
    return {
        nowFn: () => now,
        setTimeoutFn(callback, delay) {
            const id = nextId++;
            timers.set(id, {id, callback, at: now + Math.max(0, Number(delay) || 0)});
            return id;
        },
        clearTimeoutFn(id) {
            timers.delete(id);
        },
        advance(milliseconds) {
            const target = now + milliseconds;
            let runs = 0;
            while (true) {
                const due = [...timers.values()]
                    .filter((timer) => timer.at <= target)
                    .sort((left, right) => left.at - right.at || left.id - right.id)[0];
                if (due === undefined) {
                    break;
                }
                if (++runs > 1000) {
                    throw new Error('fake clock detected a tight timer loop');
                }
                now = due.at;
                timers.delete(due.id);
                due.callback();
            }
            now = target;
        },
        get pending() {
            return timers.size;
        },
    };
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

function setCommentBody(form, value) {
    const input = form.querySelector('textarea[name="body"]');
    input.value = value;
    input.dispatchEvent(new Event('input', {bubbles: true}));
    return input;
}

function commentItemCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        /^\/api\/projects\/tasks\/101\/comments\/\d+$/.test(new URL(call.url, 'http://localhost').pathname)
    ));
}

async function mountPanel(handler, {
    onChanged = () => {},
    onClose = () => {},
    navigate = () => {},
    onOpenTask = null,
    panelOptions = {},
    settleTurns = 12,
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
        ...panelOptions,
    });
    document.getElementById('test-fixture').append(panel.element);
    await settle(settleTurns);
    return {
        panel,
        fetchMock,
        restore() {
            panel.cancel();
            document.querySelectorAll('.modal-backdrop').forEach((modal) => modal.remove());
            restore();
        },
    };
}

function mountMenuPanel(handler, options = {}) {
    return mountPanel(handler, {...options, settleTurns: 2});
}

function openTaskActions(root) {
    const panel = root.element ?? root;
    const trigger = panel.querySelector('.project-task-actions-trigger');
    assertTrue(trigger !== null, 'the task panel should have a Task actions trigger');
    if (trigger.getAttribute('aria-expanded') !== 'true') {
        trigger.click();
    }
    const menu = panel.querySelector('.project-task-actions-menu');
    assertTrue(menu !== null && !menu.hidden, 'Task actions should open its popup');
    return menu;
}

function openConfirmDialog(button) {
    if (button.classList.contains('project-task-delete')) {
        openTaskActions(button.closest('.project-task-panel'));
    }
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

async function dismissOpenDialog(dialog, method, turns = 12) {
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
    await settle(turns);
    assertEqual(document.querySelector('.modal-backdrop'), null, `${method} should close the dialog`);
}

export async function testPanelRendersCoreDetailsAndDynamicFields() {
    const {panel, fetchMock, restore} = await mountPanel(() => ({status: 200, body: taskDetail()}));
    try {
        assertEqual(panel.element.querySelector('.project-task-panel-title').textContent, 'Task ALP-101');
        const body = panel.element.querySelector('.project-task-panel-body');
        assertDeepEqual(
            [...body.children].map((section) => section.getAttribute('data-task-section')),
            ['core', 'projects', 'dependencies', 'title', 'description', 'comments'],
            'the visual and DOM section order should match the task-panel contract',
        );
        const coreForm = panel.element.querySelector('.project-task-edit-form');
        const fieldsTable = panel.element.querySelector('.project-task-fields-table');
        assertEqual(coreForm.tagName, 'FORM');
        assertTrue(coreForm.firstElementChild === fieldsTable, 'the core table should be first');
        assertEqual(coreForm.querySelector('.project-task-project-form'), null);
        assertEqual(coreForm.querySelector('.project-task-dependency-form'), null);
        assertEqual(panel.element.querySelectorAll('form form').length, 0, 'forms must not be nested');
        assertEqual(coreForm.querySelector('input[name="title"]'), null);
        assertEqual(coreForm.querySelector('textarea[name="description"]'), null);
        assertEqual(
            [...fieldsTable.querySelectorAll('th')].map((cell) => cell.textContent).join('|'),
            'Task ID|Project ID|Created|Priority (1 = highest)|Notes|Estimate|Due|Kind|Blocked',
        );
        const fieldRows = fieldsTable.querySelectorAll('.project-task-field-row');
        assertEqual(fieldRows[0].querySelector('.project-task-field-value').textContent, '101');
        assertEqual(fieldRows[1].querySelector('.project-task-field-value').textContent, 'ALP-101');
        assertEqual(fieldRows[2].querySelector('.project-task-field-value').textContent, '2026-12-01 10:00:00');
        assertEqual(fieldsTable.querySelector('input[name="priority"]').value, '7');
        assertEqual(panel.element.querySelector('input[name="title"]').value, 'Ship the board');
        assertEqual(panel.element.querySelector('textarea[name="description"]').value, 'Build the board and panel.');

        const projects = panel.element.querySelector('.project-task-projects');
        assertEqual(projects.querySelector('.project-task-section-title').textContent, 'Projects');
        const membership = projects.querySelector('.project-task-membership[data-project-id="1"]');
        assertEqual(membership.children.length, 3, 'one membership has name, Project ID, and state cells');
        assertDeepEqual(
            [...membership.children].map((cell) => cell.className),
            ['project-task-membership-header', 'project-task-project-id-cell', 'project-task-state-controls'],
            'Project name, Project ID, and editable state should be separate columns in that order',
        );
        assertEqual(membership.children[0].tagName, 'TH');
        assertEqual(membership.children[0].querySelector('.project-task-project-name').textContent, 'Alpha');
        assertEqual(membership.children[0].querySelector('.project-task-project-id'), null);
        assertEqual(membership.children[1].tagName, 'TD');
        assertEqual(membership.children[1].querySelector('.project-task-project-id').textContent, 'ALP-101');
        assertEqual(membership.children[1].querySelector('.project-task-project-name'), null);
        assertEqual(membership.querySelector('.project-task-project-remove'), null);
        const stateSelect = membership.querySelector('.project-task-state-select');
        assertEqual(stateSelect.getAttribute('aria-label'), 'State in Alpha');
        assertSoleStateDisplay(membership, 11, 'TODO');
        assertEqual(
            [...stateSelect.options].map((option) => option.textContent).join('|'),
            'TODO|WIP|Done|Rejected',
        );
        assertEqual(projects.querySelector('.project-task-state-button'), null);
        assertTrue(projects.querySelector('.project-task-projects-table + .project-task-project-form') !== null,
            'Add to project should be directly below the table');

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
        assertTrue(dependencyTable !== null, 'dependencies should be rendered as one table');
        assertEqual(dependencyTable.getAttribute('aria-label'), 'Dependencies');
        assertEqual(dependencyTable.querySelector('thead'), null, 'dependency columns have no visual headings');
        const dependencyRow = dependencyTable.querySelector(
            'tbody tr.project-task-dependency[data-task-id="102"]',
        );
        assertTrue(dependencyRow !== null, 'each dependency should be a table row');
        assertEqual(dependencyRow.children.length, 5);
        assertTrue(dependencyRow.children[0].textContent.includes('⏳'));
        assertTrue(dependencyRow.children[0].textContent.includes('Depends On'));
        const dependencyLink = dependencyRow.querySelector('.project-task-dependency-link');
        assertTrue(dependencyLink !== null, 'the Project ID should be the task link');
        assertEqual(dependencyLink.textContent, '🏷️ ALP-2');
        assertEqual(dependencyLink.getAttribute('href'), '/projects/board?project=2&task=102');
        assertEqual(
            dependencyRow.querySelector('.project-task-dependency-title-text').textContent,
            'Blocker',
        );
        assertDependencyStateBadge(dependencyRow, 'WIP', 'Dependency state for ALP-2: WIP');
        assertEqual(dependencyRow.querySelector('.project-task-dependency-title a'), null);
        const remove = dependencyRow.querySelector('.project-task-dependency-remove');
        assertEqual(remove.textContent, '−');
        assertEqual(remove.getAttribute('aria-label'), 'Remove dependency ALP-2');
        assertEqual(taskCalls(fetchMock).length, 1, 'the panel should fetch the task detail exactly once');
    } finally {
        restore();
    }
}

export async function testDependencyStateUsesDedicatedCellAfterTitle() {
    const {panel, restore} = await mountPanel(() => ({status: 200, body: taskDetail()}));
    try {
        const existing = panel.element.querySelector('.project-task-dependency[data-task-id="102"]');
        assertDependencyStateBadge(existing, 'WIP', 'Dependency state for ALP-2: WIP');
        assertEqual(existing.children[2].textContent, 'Blocker',
            'the title cell must contain only the related-task title');
        assertEqual(existing.children[3].textContent, 'WIP',
            'the state must be immediately after the title');
        assertTrue(existing.children[4].querySelector('.project-task-dependency-remove') !== null,
            'the action must follow the state cell');

        const form = openDependencyDraft(panel);
        const draft = form.closest('tr');
        assertDraftStatePlaceholder(draft);
        assertTrue(draft.children[2].contains(form),
            'the autocomplete form must remain in the title cell');
        assertEqual(draft.children[3].contains(form), false,
            'the draft form must not move into the state cell');
        assertEqual(draft.children[2].querySelector('.project-task-dependency-state'), null,
            'the draft placeholder must not remain above the form in the title cell');
        assertTrue(draft.children[2].contains(draft.querySelector('.project-task-dependency-cancel')),
            'draft cancel must remain inside the title cell');
        assertEqual(draft.children[4].querySelector('.project-task-dependency-cancel'), null,
            'draft cancel must not remain in the fifth action cell');
    } finally {
        restore();
    }
}

export async function testTaskActionsHeaderAriaAndUniqueIds() {
    const first = await mountMenuPanel(() => ({status: 200, body: taskDetail()}));
    let second = null;
    try {
        second = await mountMenuPanel(() => ({status: 200, body: taskDetail()}));
        const panels = [first.panel.element, second.panel.element];
        const triggers = panels.map((panel) => panel.querySelector('.project-task-actions-trigger'));
        const menus = panels.map((panel) => panel.querySelector('.project-task-actions-menu'));
        assertTrue(triggers[0].id !== triggers[1].id, 'each panel needs a unique trigger ID');
        assertTrue(menus[0].id !== menus[1].id, 'each panel needs a unique popup ID');

        panels.forEach((panel, index) => {
            const header = panel.querySelector('.project-task-panel-header');
            const actions = panel.querySelector('.project-task-panel-actions');
            const trigger = triggers[index];
            const menu = menus[index];
            const item = panel.querySelector('.project-task-delete');
            assertTrue(header.children[0] === panel.querySelector('.project-task-panel-title'));
            assertTrue(header.children[1] === actions, 'the title should precede the header actions');
            assertTrue(actions.children[0] === panel.querySelector('.project-task-close'));
            assertTrue(actions.children[1] === trigger, 'Close should precede Task actions');
            assertTrue(actions.children[2] === menu, 'the popup should belong to the header actions');
            assertEqual(trigger.type, 'button');
            assertEqual(trigger.getAttribute('aria-label'), 'Task actions');
            assertEqual(trigger.getAttribute('aria-haspopup'), 'menu');
            assertEqual(trigger.getAttribute('aria-expanded'), 'false');
            assertEqual(trigger.getAttribute('aria-controls'), menu.id);
            assertEqual(trigger.querySelector('span').textContent, '☰');
            assertEqual(trigger.querySelector('span').getAttribute('aria-hidden'), 'true');
            assertEqual(menu.getAttribute('role'), 'menu');
            assertEqual(menu.getAttribute('aria-labelledby'), trigger.id);
            assertTrue(menu.hidden, 'the popup should start hidden');
            assertEqual(item.type, 'button');
            assertEqual(item.getAttribute('role'), 'menuitem');
            assertEqual(item.getAttribute('tabindex'), '-1');
            assertEqual(item.textContent, 'Delete task');
            assertEqual(panel.querySelectorAll('.project-task-delete').length, 1,
                'there should be exactly one task-delete control');
            assertEqual(panel.querySelector('.project-task-danger-zone'), null,
                'the obsolete bottom danger section should be removed');
            assertDeepEqual(
                [...panel.querySelector('.project-task-panel-body').children]
                    .map((section) => section.getAttribute('data-task-section')),
                ['core', 'projects', 'dependencies', 'title', 'description', 'comments'],
            );

            trigger.click();
            assertEqual(trigger.getAttribute('aria-expanded'), 'true');
            assertTrue(!menu.hidden, 'clicking the trigger should open the popup');
            trigger.click();
            assertEqual(trigger.getAttribute('aria-expanded'), 'false');
            assertTrue(menu.hidden, 'clicking the trigger again should close the popup');
        });
    } finally {
        second?.restore();
        first.restore();
    }
}

export async function testTaskActionsKeyboardNavigationAndEscapeFocus() {
    const {panel, restore} = await mountMenuPanel(() => ({status: 200, body: taskDetail()}));
    try {
        const trigger = panel.element.querySelector('.project-task-actions-trigger');
        const menu = panel.element.querySelector('.project-task-actions-menu');
        const item = panel.element.querySelector('.project-task-delete');
        trigger.focus();
        let event = keyEvent(trigger, 'ArrowDown');
        assertTrue(event.defaultPrevented);
        assertTrue(!menu.hidden);
        assertEqual(document.activeElement, item, 'ArrowDown should focus the menu item');

        for (const key of ['ArrowDown', 'ArrowUp', 'Home', 'End']) {
            event = keyEvent(item, key);
            assertTrue(event.defaultPrevented, `${key} should be handled while the menu is open`);
            assertEqual(document.activeElement, item, `${key} should keep the single item focused`);
        }

        const originalFocus = trigger.focus;
        let focusOptions = null;
        trigger.focus = function (options) {
            focusOptions = options;
            return originalFocus.call(this, options);
        };
        try {
            event = keyEvent(item, 'Escape');
            assertTrue(event.defaultPrevented);
            assertTrue(menu.hidden);
            assertEqual(trigger.getAttribute('aria-expanded'), 'false');
            assertEqual(document.activeElement, trigger, 'Escape should restore trigger focus');
            assertDeepEqual(focusOptions, {preventScroll: true}, 'Escape focus should prevent scrolling');
        } finally {
            trigger.focus = originalFocus;
        }

        keyEvent(trigger, 'ArrowUp');
        assertTrue(!menu.hidden, 'ArrowUp should open a closed menu');
        assertEqual(document.activeElement, item);
        event = keyEvent(trigger, 'Enter');
        assertTrue(event.defaultPrevented);
        assertTrue(menu.hidden, 'Enter on the open trigger should toggle it closed');
        event = keyEvent(trigger, ' ');
        assertTrue(event.defaultPrevented);
        assertTrue(!menu.hidden, 'Space on the closed trigger should open it');
        trigger.click();
        assertTrue(menu.hidden, 'pointer activation should toggle the menu closed');

        keyEvent(trigger, 'ArrowDown');
        event = keyEvent(item, 'Tab');
        assertTrue(!event.defaultPrevented, 'Tab should retain its native sequential-focus behavior');
        assertTrue(menu.hidden, 'Tab should close the menu without trapping focus');
        keyEvent(trigger, 'ArrowDown');
        event = keyEvent(item, 'Tab', {shiftKey: true});
        assertTrue(!event.defaultPrevented, 'Shift+Tab should retain its native behavior');
        assertTrue(menu.hidden, 'Shift+Tab should close the menu');
    } finally {
        restore();
    }
}

export async function testTaskActionsOutsideDismissalAndListenerCleanup() {
    const {panel, fetchMock, restore} = await mountMenuPanel(() => ({status: 200, body: taskDetail()}));
    const activeListeners = new Set();
    const originalAdd = document.addEventListener;
    const originalRemove = document.removeEventListener;
    const trackedNames = new Set(['handleOutsideActionsActivation', 'handleOpenActionsKeydown']);
    const keyFor = (type, listener) => `${type}:${listener.name}`;
    document.addEventListener = function (type, listener, options) {
        if (trackedNames.has(listener.name)) {
            activeListeners.add(keyFor(type, listener));
        }
        return originalAdd.call(this, type, listener, options);
    };
    document.removeEventListener = function (type, listener, options) {
        if (trackedNames.has(listener.name)) {
            activeListeners.delete(keyFor(type, listener));
        }
        return originalRemove.call(this, type, listener, options);
    };
    try {
        const outside = document.createElement('button');
        outside.type = 'button';
        outside.textContent = 'Outside';
        document.getElementById('test-fixture').append(outside);
        const trigger = panel.element.querySelector('.project-task-actions-trigger');
        const menu = panel.element.querySelector('.project-task-actions-menu');

        openTaskActions(panel.element);
        assertEqual(activeListeners.size, 3, 'opening should install pointer, click, and keyboard listeners');
        outside.focus();
        outside.dispatchEvent(new Event('pointerdown', {bubbles: true}));
        assertTrue(menu.hidden, 'outside pointerdown should close the menu');
        assertEqual(document.activeElement, outside, 'outside dismissal must not steal focus');
        assertEqual(activeListeners.size, 0, 'outside dismissal should remove document listeners');

        openTaskActions(panel.element);
        outside.dispatchEvent(new MouseEvent('click', {bubbles: true}));
        assertTrue(menu.hidden, 'outside click should also dismiss the menu');
        assertEqual(activeListeners.size, 0);
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101', 'DELETE').length, 0,
            'outside dismissal must not activate Delete');

        openTaskActions(panel.element);
        panel.keepOpen();
        assertTrue(menu.hidden, 'a task selection should close the menu');
        assertEqual(activeListeners.size, 0, 'task selection should remove document listeners');
        assertTrue(panel.element.isConnected, 'keepOpen should not tear down the panel');

        openTaskActions(panel.element);
        await panel.close();
        assertTrue(menu.hidden, 'Close should close the menu');
        assertEqual(activeListeners.size, 0, 'Close and teardown should remove document listeners');
        assertTrue(!panel.element.isConnected);
        assertEqual(trigger.getAttribute('aria-expanded'), 'false');
    } finally {
        restore();
        document.addEventListener = originalAdd;
        document.removeEventListener = originalRemove;
    }
}

export async function testTaskActionsCancelPreservesCurrentDraftConflictAndComposers() {
    const clock = fakeClock();
    const detail = taskDetail();
    detail.title = 'Latest server title';
    const baseHandler = autoSaveHandler(() => ({status: 409}));
    const {panel, fetchMock, restore} = await mountMenuPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            return {status: 200, body: detail};
        }
        return baseHandler(url, options);
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const header = panel.element.querySelector('.project-task-panel-header');
        await panel.reload();
        assertTrue(panel.element.querySelector('.project-task-panel-header') === header,
            'a detail refresh should not rebuild the header menu');
        const form = panel.element.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        inputValue(title, 'Unsaved draft');
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle(2);
        assertEqual(patchCalls(fetchMock).length, 1);
        const conflict = panel.element.querySelector('.project-task-conflict');
        assertTrue(!conflict.hidden, 'the fixture should have a real conflict draft');
        const commentInput = panel.element.querySelector('.project-task-comment-input');
        commentInput.value = 'Unsent comment';
        const commentSection = panel.element.querySelector('.project-task-comment-section');
        const trigger = panel.element.querySelector('.project-task-actions-trigger');
        const menu = panel.element.querySelector('.project-task-actions-menu');
        const requestCount = fetchMock.calls.length;

        for (const method of ['cancel', 'escape', 'backdrop']) {
            openTaskActions(panel.element);
            const item = panel.element.querySelector('.project-task-delete');
            item.click();
            const dialog = document.querySelector('.modal-backdrop');
            assertTrue(dialog !== null);
            assertConfirmDialog(dialog, ['Latest server title', 'This cannot be undone.'], 'Delete task', 'Keep task');
            assertTrue(menu.hidden, 'Delete activation should close the popup before confirmation');
            assertEqual(fetchMock.calls.length, requestCount,
                'opening confirmation must not flush or send a request');
            await dismissOpenDialog(dialog, method, 2);
            assertEqual(fetchMock.calls.length, requestCount, `${method} should send no DELETE or PATCH`);
            assertEqual(document.activeElement, trigger, `${method} should restore trigger focus`);
            assertEqual(title.value, 'Unsaved draft', `${method} should preserve the content draft`);
            assertTrue(!conflict.hidden, `${method} should preserve conflict state`);
            assertEqual(commentInput.value, 'Unsent comment', `${method} should preserve the comment composer`);
            assertTrue(panel.element.querySelector('.project-task-edit-form') === form,
                `${method} should not render the form`);
            assertTrue(panel.element.querySelector('.project-task-comment-section') === commentSection,
                `${method} should not render comments`);
            assertTrue(menu.hidden);
        }
    } finally {
        restore();
    }
}

export async function testTaskActionsDeleteGuardsDoubleActivationAndRetriesFailure() {
    const clock = fakeClock();
    let deleteCount = 0;
    const baseHandler = autoSaveHandler();
    const {panel, fetchMock, restore} = await mountMenuPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            deleteCount++;
            return deleteCount === 1 ? {status: 500} : {status: 204};
        }
        return baseHandler(url, options);
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'Draft survives retry');
        const trigger = panel.element.querySelector('.project-task-actions-trigger');
        const menu = panel.element.querySelector('.project-task-actions-menu');
        openTaskActions(panel.element);
        const item = panel.element.querySelector('.project-task-delete');
        keyEvent(item, 'Enter');
        item.click();
        assertEqual(document.querySelectorAll('.modal-backdrop').length, 1,
            'double Delete activation should open only one confirmation');
        const confirm = document.querySelector('.confirm-dialog .button--primary');
        confirm.click();
        confirm.click();
        await settle(2);

        assertEqual(deleteCount, 1, 'double confirmation should send exactly one DELETE');
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101', 'DELETE').length, 1);
        assertTrue(panel.element.isConnected, 'a failed DELETE should leave the panel open');
        assertEqual(title.value, 'Draft survives retry', 'a failed DELETE should retain the draft');
        assertTrue(!panel.element.querySelector('.form-message').hidden,
            'a failed DELETE should show the existing panel alert');
        assertEqual(panel.element.querySelector('.form-message').getAttribute('role'), 'alert');
        assertTrue(menu.hidden, 'failure should leave the popup closed for an explicit retry');
        assertTrue(!item.disabled, 'failure should re-enable the menu action');
        assertEqual(patchCalls(fetchMock).length, 0, 'DELETE must not invent a content flush');

        openTaskActions(panel.element);
        keyEvent(item, ' ');
        const retry = document.querySelector('.confirm-dialog .button--primary');
        assertTrue(retry !== null, 'the retry should open a fresh confirmation');
        retry.click();
        await settle(2);
        assertEqual(deleteCount, 2, 'the re-enabled action should retry the same endpoint');
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101', 'DELETE').length, 2);
        assertTrue(!panel.element.isConnected, 'successful retry should follow normal teardown');
        assertEqual(patchCalls(fetchMock).length, 0, 'no content PATCH should follow successful deletion');
        assertEqual(trigger.getAttribute('aria-expanded'), 'false');
    } finally {
        restore();
    }
}

export async function testTaskActionsContentSavePreservesOpenMenuFocusAndDrafts() {
    const clock = fakeClock();
    const patchResponse = deferred();
    const refreshResponse = deferred();
    const baseHandler = autoSaveHandler(() => patchResponse.promise);
    let changes = 0;
    const {panel, fetchMock, restore} = await mountMenuPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        return baseHandler(url, options);
    }, {
        onChanged: () => {
            changes++;
            return refreshResponse.promise;
        },
        panelOptions: {
            autoSaveDelayMs: 1,
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const header = panel.element.querySelector('.project-task-panel-header');
        const trigger = panel.element.querySelector('.project-task-actions-trigger');
        const menu = panel.element.querySelector('.project-task-actions-menu');
        const item = panel.element.querySelector('.project-task-delete');
        const form = panel.element.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        const commentInput = panel.element.querySelector('.project-task-comment-input');
        commentInput.value = 'Keep this unsent comment';
        inputValue(title, 'Automatic draft');
        trigger.focus();
        keyEvent(trigger, 'ArrowDown');
        assertEqual(document.activeElement, item);
        assertEqual(patchCalls(fetchMock).length, 0, 'opening the menu must not flush the draft');

        clock.advance(1);
        assertEqual(patchCalls(fetchMock).length, 1, 'ordinary independent auto-save should still run');
        patchResponse.resolve(successfulPatch(JSON.parse(patchCalls(fetchMock)[0].options.body)));
        await settle(2);
        assertEqual(changes, 1);
        assertTrue(!menu.hidden, 'content save should not close the menu');
        assertEqual(document.activeElement, item, 'content save should not move menu focus');
        assertTrue(panel.element.querySelector('.project-task-panel-header') === header);
        assertTrue(panel.element.querySelector('.project-task-actions-trigger') === trigger);
        assertTrue(panel.element.querySelector('.project-task-actions-menu') === menu);
        assertTrue(panel.element.querySelector('.project-task-delete') === item);
        assertTrue(panel.element.querySelector('.project-task-edit-form') === form);
        assertEqual(title.value, 'Automatic draft');
        assertEqual(commentInput.value, 'Keep this unsent comment');
        assertEqual(taskCalls(fetchMock).filter((call) => call.options.method === 'GET').length, 1,
            'content save should not issue a detail GET');
        assertEqual(commentCalls(fetchMock, 'GET').length, 1,
            'content save should not reload comments');

        refreshResponse.resolve({status: 204});
        await settle(2);
        assertTrue(!menu.hidden, 'a delayed board refresh should not close the menu');
        assertEqual(document.activeElement, item, 'a delayed board refresh should not move menu focus');
        assertTrue(panel.element.querySelector('.project-task-panel-header') === header);
        assertEqual(title.value, 'Automatic draft');
        assertEqual(commentInput.value, 'Keep this unsent comment');
    } finally {
        patchResponse.resolve(successfulPatch({revision: 1}));
        refreshResponse.resolve({status: 500});
        restore();
    }
}

export async function testHostileTaskAndCommentValuesRenderAsText() {
    const hostileTitle = '<script>window.__hostileTask = 1</script> "title"';
    const hostileDescription = '<img src=x onerror="window.__hostileTask = 1"> description';
    const hostileAuthor = '<img src=x onerror="window.__hostileTask = 1"> Alice';
    const hostileBody = '<script>window.__hostileTask = 1</script> & "quoted" <b>bold</b>';
    const hostileDependency = '<script>window.__hostileTask = 1</script> dependency';
    const hostileState = '<img src=x onerror="window.__hostileTask = 1"> state & "quoted"';
    const detail = taskDetail();
    detail.title = hostileTitle;
    detail.description = hostileDescription;
    detail.dependencies[0].title = hostileDependency;
    detail.dependencies[0].projects[0].stateName = hostileState;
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
        const dependencyRow = panel.element.querySelector('.project-task-dependency[data-task-id="102"]');
        assertEqual(
            dependencyRow.querySelector('.project-task-dependency-title-text').textContent,
            hostileDependency,
        );
        assertDependencyStateBadge(
            dependencyRow,
            hostileState,
            `Dependency state for ALP-2: ${hostileState}`,
        );
        assertEqual(
            dependencyRow.querySelector('.project-task-dependency-title a'),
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

export async function testDependencyLinkPrefersTheActiveProject() {
    const dependencies = [taskRelatedTask({
        id: 104,
        title: 'Shared blocker',
        projects: [
            taskProject({
                projectId: 2,
                projectName: 'Beta',
                slug: 'beta',
                projectIdValue: 'BET-4',
                stateId: 21,
                stateName: 'Done',
                stateKind: 'done',
                position: 5,
            }),
            taskProject({
                projectId: 1,
                projectName: 'Alpha',
                slug: 'alpha',
                projectIdValue: 'ALP-4',
                stateId: 14,
                stateName: 'TODO',
                stateKind: 'todo',
                position: 2,
            }),
        ],
    })];
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependencies}),
    }));
    try {
        const row = panel.element.querySelector('.project-task-dependency[data-task-id="104"]');
        assertEqual(
            row.querySelector('.project-task-dependency-link').textContent,
            '🏷️ ALP-4',
            'the active project ID should be shown',
        );
        assertEqual(
            row.querySelector('.project-task-dependency-link').getAttribute('href'),
            '/projects/board?project=1&task=104',
        );
        assertDependencyStateBadge(row, 'TODO', 'Dependency state for ALP-4: TODO');
        assertTrue(row.querySelector('.project-task-dependency-state').textContent !== 'Done',
            'the inactive membership state must not render beside the active Project ID');
        assertTrue(row.children[0].textContent.includes('⏳'));
        assertTrue(row.children[0].textContent.includes('Depends On'));
    } finally {
        restore();
    }
}

export async function testDependencyLinkFallsBackToTheLinkedProject() {
    const dependencies = [taskRelatedTask({
        id: 106,
        title: 'Other project blocker',
        projects: [
            taskProject({
                projectId: 2,
                projectName: 'Beta',
                slug: 'beta',
                projectIdValue: 'BET-6',
                stateId: 22,
                stateName: 'QA',
                stateKind: 'custom',
                position: 4,
            }),
            taskProject({
                projectId: 3,
                projectName: 'Gamma',
                slug: 'gamma',
                projectIdValue: 'GAM-6',
                stateId: 23,
                stateName: 'Done',
                stateKind: 'done',
                position: 5,
            }),
        ],
    })];
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependencies}),
    }));
    try {
        const row = panel.element.querySelector('.project-task-dependency[data-task-id="106"]');
        assertEqual(row.querySelector('.project-task-dependency-link').textContent, '🏷️ BET-6');
        assertEqual(
            row.querySelector('.project-task-dependency-link').getAttribute('href'),
            '/projects/board?project=2&task=106',
        );
        assertDependencyStateBadge(row, 'QA', 'Dependency state for BET-6: QA');
        assertTrue(row.querySelector('.project-task-dependency-state').textContent !== 'Done',
            'the first-visible fallback must not render a later membership state');
        assertEqual(row.children.length, 5);
        assertTrue(row.children[0].textContent.includes('⏳'));
    } finally {
        restore();
    }
}

export async function testDependencyUnknownProjectRendersPlaceholders() {
    const dependencies = [
        taskRelatedTask({
            id: 107,
            title: 'Missing state',
            projects: [
                {
                    projectId: 1,
                    projectName: 'Alpha',
                    slug: 'alpha',
                    projectIdValue: 'ALP-7',
                    position: 2,
                },
                taskProject({
                    projectId: 2,
                    projectName: 'Beta',
                    slug: 'beta',
                    projectIdValue: 'BET-7',
                    stateId: 15,
                    stateName: 'Done',
                    stateKind: 'done',
                    position: 5,
                }),
            ],
        }),
        taskRelatedTask({id: 108, title: 'No project', projects: []}),
    ];
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependencies}),
    }));
    try {
        const missingState = panel.element.querySelector('.project-task-dependency[data-task-id="107"]');
        assertEqual(missingState.querySelector('.project-task-dependency-project').textContent, '🏷️ ALP-7');
        assertTrue(missingState.querySelector('.project-task-dependency-link') !== null);
        assertDependencyStateBadge(
            missingState,
            '—',
            'Dependency state for ALP-7: state unavailable',
        );
        assertTrue(missingState.querySelector('.project-task-dependency-state').textContent !== 'Done',
            'a missing active-membership state must not fall back to another project state');
        assertEqual(missingState.children.length, 5);

        const noProject = panel.element.querySelector('.project-task-dependency[data-task-id="108"]');
        assertEqual(noProject.querySelector('.project-task-dependency-project').textContent, '—');
        assertEqual(
            noProject.querySelector('.project-task-dependency-link'),
            null,
            'a missing Project ID must not render an empty anchor',
        );
        assertEqual(noProject.querySelector('.project-task-dependency-title-text').textContent, 'No project');
        assertDependencyStateBadge(
            noProject,
            '—',
            'Dependency state for Task #108 (Project ID unavailable): state unavailable',
        );
        assertEqual(noProject.children.length, 5);
    } finally {
        restore();
    }
}

export async function testDependenciesEmptyStateAndSingleDraftRow() {
    const {panel, fetchMock, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependencies: []}),
    }));
    try {
        const section = panel.element.querySelector('.project-task-dependency-section');
        assertTrue(section.querySelector('.project-task-dependencies-table') !== null);
        assertEqual(section.querySelector('.project-task-empty').textContent, 'No dependencies.');
        assertEqual(section.querySelector('.project-task-dependency-form'), null);
        const requestCount = fetchMock.calls.length;
        const form = openDependencyDraft(panel);
        const row = form.closest('tr');
        assertDraftStatePlaceholder(row);
        assertEqual(row.querySelector('.project-task-dependency-submit'), null,
            'the draft should not have an Add dependency button');
        assertEqual(row.querySelectorAll('button').length, 1,
            'the local cancel minus should be the only draft button');
        assertEqual(fetchMock.calls.length, requestCount, 'a blank draft must not fetch related-task state');
        assertEqual(row.children.length, 5);
        assertEqual(row.querySelector('.project-task-dependency-relation-select').value, 'dependsOn');
        assertEqual(row.querySelector('.project-task-dependency-relation-select').getAttribute('aria-label'), 'Dependency relation');
        assertEqual(row.querySelector('input[name="taskId"]').getAttribute('aria-label'), 'Task to depend on');
        assertEqual(row.querySelector('.project-task-dependency-cancel').getAttribute('aria-label'), 'Cancel unsaved dependency');
        assertEqual(row.querySelector('.project-task-dependency-draft-project').textContent, '—');
        assertEqual(panel.element.querySelectorAll('.project-task-dependency-draft').length, 1);
        panel.element.querySelector('.project-task-dependency-add').click();
        assertEqual(panel.element.querySelectorAll('.project-task-dependency-draft').length, 1,
            'the plus must never create a second draft row');
        row.querySelector('.project-task-dependency-cancel').click();
        await settle();
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null);
        assertEqual(document.querySelector('.modal-backdrop'), null, 'cancel is local and needs no confirmation');
        assertEqual(fetchMock.calls.length, requestCount, 'opening and cancelling a draft must remain local');
        assertEqual(fetchMock.calls.filter((call) => call.options.method === 'POST').length, 0);
    } finally {
        restore();
    }
}

export async function testDependentsRenderAsLinksAndTaskLinksUseTheCallback() {
    const dependents = [taskRelatedTask({
        id: 103,
        title: 'Blocked task',
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-3',
            stateId: 15,
            stateName: 'Done',
            stateKind: 'done',
            position: 5,
        })],
    })];
    const opened = [];
    const {panel, restore} = await mountPanel((url) => {
        if (new URL(url, 'http://localhost').pathname === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail({dependents})};
        }
        return {status: 204};
    }, {onOpenTask: (task) => opened.push(task)});
    try {
        const section = panel.element.querySelector('.project-task-dependency-section');
        assertTrue(section !== null, 'the panel should render blocked tasks in the dependency table');
        assertEqual(section.querySelector('.project-task-section-title').textContent, 'Dependencies');
        assertDeepEqual(
            [...section.querySelectorAll('tbody .project-task-dependency')].map((row) => row.getAttribute('data-task-id')),
            ['102', '103'],
            'current dependencies must precede blocked tasks without changing API order',
        );
        const item = section.querySelector('.project-task-dependent[data-task-id="103"]');
        assertTrue(item.textContent.includes('🏷️ ALP-3'));
        assertTrue(item.textContent.includes('Blocked task'));
        assertTrue(item.children[0].textContent.includes('⛔'));
        assertTrue(item.children[0].textContent.includes('Blocks'));
        assertDependencyStateBadge(item, 'Done', 'Blocked task state for ALP-3: Done');
        assertDependencyStateBadge(
            section.querySelector('.project-task-dependency[data-task-id="102"]'),
            'WIP',
            'Dependency state for ALP-2: WIP',
        );
        assertEqual(item.querySelector('.project-task-dependency-remove').getAttribute('data-relation'), 'blocks');
        assertEqual(item.querySelector('.project-task-dependency-title a'), null,
            'the title cell stays text; the Project ID is the task link');
        const link = item.querySelector('.project-task-dependency-link');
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

export async function testDependencyRelationIconsExposeAccessibleTooltips() {
    const dependents = [taskRelatedTask({
        id: 103,
        title: 'Blocked task',
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-3',
            stateId: 15,
            stateName: 'Done',
            stateKind: 'done',
            position: 5,
        })],
    })];
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: taskDetail({dependents}),
    }));
    try {
        const cases = [
            [
                panel.element.querySelector('.project-task-dependency[data-task-id="102"]'),
                '⏳',
                'Depends on',
                'Depends On — current task depends on this task',
            ],
            [
                panel.element.querySelector('.project-task-dependency[data-task-id="103"]'),
                '⛔',
                'Blocked',
                'Blocks — row task is blocked by the current task',
            ],
        ];
        const tooltipIds = new Set();
        for (const [row, glyph, tooltipText, relationLabel] of cases) {
            assertTrue(row !== null, 'each related task row should render');
            const icon = row.querySelector('.project-task-dependency-relation-icon');
            assertTrue(icon !== null, 'each related task should expose a relation icon');
            assertEqual(icon.textContent, glyph);
            assertEqual(icon.getAttribute('tabindex'), '0',
                'the relation icon should be keyboard focusable');
            assertEqual(icon.getAttribute('role'), 'img');
            const relationText = row.querySelector('.project-task-dependency-relation-text');
            assertTrue(relationText !== null, 'the relation text should retain its accessible description');
            assertEqual(relationText.textContent, relationLabel);
            assertEqual(relationText.getAttribute('aria-hidden'), 'true');
            assertEqual(icon.getAttribute('aria-label'), relationLabel);
            const tooltip = row.querySelector('.project-task-tooltip');
            assertTrue(tooltip !== null, 'each relation icon should have a tooltip');
            assertEqual(tooltip.getAttribute('role'), 'tooltip');
            assertEqual(tooltip.textContent, tooltipText);
            assertEqual(icon.getAttribute('aria-describedby'), tooltip.id);
            assertTrue(!tooltipIds.has(tooltip.id), 'tooltip IDs must be unique');
            tooltipIds.add(tooltip.id);
            assertEqual(styleFor(tooltip).display, 'none', 'the tooltip should start hidden');

            icon.focus();
            assertEqual(styleFor(tooltip).display, 'block',
                'focusing the relation icon should reveal its tooltip');
            icon.blur();
            assertEqual(styleFor(tooltip).display, 'none',
                'blurring the relation icon should hide its tooltip');
        }
    } finally {
        panel.element.querySelectorAll('.project-task-dependency-relation-icon')
            .forEach((icon) => icon.blur());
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


export async function testPanelUpdatesStateImmediatelyOnChange() {
    let stateId = 11;
    let changed = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            stateId = JSON.parse(options.body).stateId;
            return {status: 204};
        }
        if (parsed.pathname === '/api/projects/tasks/101') {
            const state = STATES.find((entry) => entry.id === stateId) ?? STATES[0];
            return {
                status: 200,
                body: taskDetail({
                    projects: [taskProject({
                        stateId,
                        stateName: state.name,
                        stateKind: state.kind,
                        position: state.position,
                        states: STATES,
                    })],
                }),
            };
        }
        return {status: 204};
    }, {onChanged: () => {
        changed++;
    }});
    try {
        const select = panel.element.querySelector('.project-task-state-select');
        changeValue(select, '12');
        await settle();

        const calls = stateCalls(fetchMock);
        assertEqual(calls.length, 1, 'the state control should post once');
        assertEqual(calls[0].options.method, 'POST');
        assertEqual(JSON.parse(calls[0].options.body).stateId, 12);
        assertEqual(changed, 1, 'a state change should notify the board');
        assertSoleStateDisplay(
            panel.element.querySelector('.project-task-membership[data-project-id="1"]'),
            12,
            'WIP',
        );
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
        const select = panel.element.querySelector('.project-task-state-select');
        changeValue(select, '12');
        await settle();

        assertEqual(stateCalls(fetchMock).length, 1);
        const message = panel.element.querySelector('.form-message');
        assertEqual(
            message.textContent,
            'This transition is blocked by unfinished dependencies.',
            'a blocked transition should explain the dependency gate',
        );
        assertTrue(message.classList.contains('form-message--error'));
        assertEqual(select.value, '11', 'a failed POST must restore the applied state');
        assertSoleStateDisplay(select.closest('.project-task-membership'), 11, 'TODO');

        changeValue(select, '12');
        await settle();
        assertEqual(stateCalls(fetchMock).length, 2, 'the restored select must allow the same transition to be retried');
        assertEqual(select.value, '11', 'a repeated failure must restore the applied state again');
        assertSoleStateDisplay(select.closest('.project-task-membership'), 11, 'TODO');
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
            panel.element.querySelectorAll('.project-task-dependencies-table tbody .project-task-dependency').length,
            0,
            'hidden dependencies must not reveal a related task row',
        );

        changeValue(panel.element.querySelector('.project-task-state-select'), '12');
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
        contentQuery(form, 'input[name="title"]').value = 'Updated title';
        contentQuery(form, 'textarea[name="description"]').value = 'Updated description';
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
        assertEqual(panel.element.querySelector('.project-task-save'), null,
            'manual content saving should have no Save changes button');
        assertTrue(panel.element.querySelector('.project-task-edit-form') === form,
            'content-save success should not rebuild the form');
        assertEqual(panel.element.querySelector('.form-message').hidden, true,
            'content-save success should not show the removed Task updated feedback');
    } finally {
        restore();
    }
}

export async function testTaskPanelLimitsComeFromTheValidationContract() {
    const clock = fakeClock();
    const {panel, fetchMock, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: [taskComment()]}};
        }
        return {status: 200, body: taskDetail()};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const title = panel.element.querySelector('input[name="title"]');
        const description = panel.element.querySelector('textarea[name="description"]');
        const textField = panel.element.querySelector('[data-field-id="21"] input');
        const commentInput = panel.element.querySelector('.project-task-comment-input');
        assertEqual(title.getAttribute('maxlength'), String(VALIDATION_CONTRACT.limits.taskTitleMax));
        assertEqual(description.getAttribute('maxlength'), String(VALIDATION_CONTRACT.limits.taskDescriptionMax));
        assertEqual(textField.getAttribute('maxlength'), String(VALIDATION_CONTRACT.limits.taskTextFieldMax));
        assertEqual(commentInput.getAttribute('maxlength'), String(VALIDATION_CONTRACT.limits.taskCommentBodyMax));

        panel.element.querySelector('.project-task-comment-edit').click();
        await settle();
        assertEqual(
            panel.element.querySelector('.project-task-comment-edit-body').getAttribute('maxlength'),
            String(VALIDATION_CONTRACT.limits.taskCommentBodyMax),
        );

        inputValue(title, 'x'.repeat(VALIDATION_CONTRACT.limits.taskTitleMax + 1));
        inputValue(description, 'x'.repeat(VALIDATION_CONTRACT.limits.taskDescriptionMax + 1));
        inputValue(textField, 'x'.repeat(VALIDATION_CONTRACT.limits.taskTextFieldMax + 1));
        clock.advance(TASK_AUTO_SAVE_DELAY_MS);
        assertEqual(patchCalls(fetchMock).length, 0, 'over-limit values must not be sent');
        assertEqual(
            title.closest('.field').querySelector('.field-error').textContent,
            `Title must be at most ${VALIDATION_CONTRACT.limits.taskTitleMax} characters.`,
        );
        assertEqual(
            description.closest('.field').querySelector('.field-error').textContent,
            `Description must be at most ${VALIDATION_CONTRACT.limits.taskDescriptionMax} characters.`,
        );
        assertEqual(
            panel.element.querySelector('[data-field-id="21"] .field-error').textContent,
            `Text must be at most ${VALIDATION_CONTRACT.limits.taskTextFieldMax} characters.`,
        );
    } finally {
        restore();
    }
}

export async function testPanelDependencyAndProjectControlsCallTheRightEndpoints() {
    const {panel, fetchMock, restore} = await mountPanel((url) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/tasks/101') {
            return {status: 200, body: withSecondMembership(taskDetail())};
        }
        return {status: 204};
    });
    try {
        const dependencyForm = openDependencyDraft(panel);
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
        assertEqual(removeDependency.textContent, '−');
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

        const projectForm = openProjectForm(panel);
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

export async function testProjectAddDisclosureKeyboardCancelAndListboxEscape() {
    const clock = fakeClock();
    const suggestionResponse = deferred();
    let suggestionSignal = null;
    let suggestionGets = 0;
    let detailGets = 0;
    let changes = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            detailGets++;
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects' && new URL(url, 'http://localhost').searchParams.has('q')) {
            suggestionGets++;
            suggestionSignal = options.signal;
            return suggestionResponse.promise;
        }
        return {status: 204};
    }, {
        onChanged: () => {
            changes++;
        },
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const section = panel.element.querySelector('.project-task-projects');
        const header = section.querySelector('.project-task-section-header');
        const title = header.querySelector('.project-task-section-title');
        const add = header.querySelector('.project-task-project-add');
        const table = section.querySelector('.project-task-projects-table');
        const form = section.querySelector('.project-task-project-form');
        const input = form.querySelector('input[name="projectId"]');
        const submit = form.querySelector('.project-task-project-submit');
        const cancel = form.querySelector('.project-task-project-cancel');
        const listbox = form.querySelector('[role="listbox"]');
        assertEqual(title.textContent, 'Projects');
        assertEqual(add.textContent, '+');
        assertEqual(add.type, 'button');
        assertEqual(add.getAttribute('aria-label'), 'Add to project');
        assertEqual(add.getAttribute('aria-expanded'), 'false');
        assertEqual(add.getAttribute('aria-controls'), form.id);
        assertTrue(add.id !== '' && form.id !== '' && input.id !== '');
        assertTrue(header.nextElementSibling === table && table.nextElementSibling === form,
            'the Projects table and disclosure form should directly follow their shared header');
        assertTrue(form.hidden && listbox.hidden, 'the complete project form starts collapsed');
        assertEqual(styleFor(form).display, 'none', 'the author flex rule must not override hidden');
        for (const control of [input, submit, cancel, listbox]) {
            assertEqual(control.getClientRects().length, 0,
                `${control.className} must not be visible or focusable while collapsed`);
        }
        assertEqual(form.querySelector('label'), null, 'the visible Add to project label is removed');
        assertEqual(input.getAttribute('aria-label'), 'Add to project');
        assertEqual(input.placeholder, 'Search projects or enter numeric ID');
        assertEqual(submit.textContent, 'Add project');
        assertEqual(cancel.type, 'button');
        assertEqual(cancel.getAttribute('aria-label'), 'Cancel unsaved project');

        const initialCallCount = fetchMock.calls.length;
        const originalInputFocus = input.focus;
        let inputFocusOptions = null;
        input.focus = function (options) {
            inputFocusOptions = options;
            return originalInputFocus.call(this, options);
        };
        add.click();
        assertDeepEqual(inputFocusOptions, {preventScroll: true});
        assertEqual(document.activeElement, input);
        assertTrue(!form.hidden && add.disabled);
        assertEqual(add.getAttribute('aria-expanded'), 'true');
        assertEqual(fetchMock.calls.length, initialCallCount,
            'activation alone must not flush, query suggestions, mutate, or refresh');
        input.focus = originalInputFocus;

        inputValue(input, 'beta');
        assertTrue(!listbox.hidden, 'the raw row should open for a query');
        let event = keyEvent(input, 'Escape');
        assertTrue(event.defaultPrevented);
        assertTrue(listbox.hidden && !form.hidden, 'Escape closes only the suggestion listbox');
        assertEqual(input.value, 'beta', 'Escape must retain the project draft');
        inputValue(input, 'beta');
        event = keyEvent(input, 'Tab');
        assertTrue(!event.defaultPrevented, 'Tab must retain normal panel focus order');
        assertTrue(listbox.hidden && !form.hidden, 'Tab closes only the listbox, not the draft');

        inputValue(input, 'beta');
        clock.advance(250);
        await settle();
        assertEqual(suggestionGets, 1);
        const originalAddFocus = add.focus;
        let addFocusOptions = null;
        add.focus = function (options) {
            addFocusOptions = options;
            return originalAddFocus.call(this, options);
        };
        cancel.click();
        assertTrue(suggestionSignal?.aborted === true, 'cancel must abort the pending suggestion lookup');
        assertDeepEqual(addFocusOptions, {preventScroll: true});
        add.focus = originalAddFocus;
        assertTrue(form.hidden && listbox.hidden);
        assertEqual(input.value, '');
        assertTrue(!add.disabled);
        assertEqual(add.getAttribute('aria-expanded'), 'false');
        assertEqual(document.activeElement, add);
        assertEqual(document.querySelector('.modal-backdrop'), null, 'local cancel needs no confirmation');
        suggestionResponse.resolve({status: 200, body: {owned: [{id: 2, name: 'Beta', taskShort: 'BET'}], assigned: []}});
        await settle();
        assertTrue(form.hidden && listbox.hidden, 'a stale suggestion response must not reopen the draft');

        event = keyEvent(add, 'Enter');
        assertTrue(event.defaultPrevented && !form.hidden, 'Enter should reveal the form once');
        assertEqual(document.activeElement, input);
        inputValue(input, 'draft');
        add.click();
        keyEvent(add, 'Enter');
        assertEqual(input.value, 'draft', 'the one-way trigger must not duplicate or clear an open draft');
        assertTrue(panel.element.querySelector('.project-task-project-form') === form);
        cancel.click();
        event = keyEvent(add, ' ');
        assertTrue(event.defaultPrevented && !form.hidden, 'Space should reveal the form once');
        assertEqual(input.value, '', 'a fresh activation starts empty');
        cancel.click();
        assertEqual(detailGets, 1, 'open, cancel, and keyboard interactions must not reload detail');
        assertEqual(changes, 0, 'local disclosure interactions must not refresh the board or sidebar');
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101/projects', 'POST').length, 0);
    } finally {
        suggestionResponse.resolve({status: 200, body: {owned: [], assigned: []}});
        await settle();
        restore();
    }
}

export async function testProjectDisclosureIdsAreUniquePerPanel() {
    const handler = (url) => {
        if (new URL(url, 'http://localhost').pathname === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: taskDetail()};
    };
    const first = await mountPanel(handler);
    const second = await mountPanel(handler);
    try {
        const firstAdd = first.panel.element.querySelector('.project-task-project-add');
        const secondAdd = second.panel.element.querySelector('.project-task-project-add');
        const firstForm = first.panel.element.querySelector('.project-task-project-form');
        const secondForm = second.panel.element.querySelector('.project-task-project-form');
        assertTrue(firstAdd.id !== secondAdd.id, 'each panel needs a unique trigger ID');
        assertTrue(firstForm.id !== secondForm.id, 'each panel needs a unique controlled-form ID');
        assertEqual(firstAdd.getAttribute('aria-controls'), firstForm.id);
        assertEqual(secondAdd.getAttribute('aria-controls'), secondForm.id);
        assertTrue(first.panel.element.querySelector('input[name="projectId"]').id
            !== second.panel.element.querySelector('input[name="projectId"]').id);
    } finally {
        second.restore();
        first.restore();
    }
}

export async function testPanelProjectSuggestionUsesNumericIdExcludesMembershipsAndRefreshes() {
    const clock = fakeClock();
    let detail = taskDetail();
    let detailGets = 0;
    const mutations = [];
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            detailGets++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects') {
            return {
                status: 200,
                body: {
                    owned: [
                        {id: 1, name: 'Alpha', taskShort: 'ALP'},
                        {id: 2, name: 'Beta', taskShort: 'BET'},
                    ],
                    assigned: [{id: 3, name: 'Gamma', taskShort: 'GAM'}],
                },
            };
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            mutations.push(JSON.parse(options.body));
            detail = taskDetail();
            detail.projects.push(taskProject({
                projectId: 2,
                projectName: 'Beta',
                slug: 'beta',
                projectIdValue: 'BET-101',
                stateId: 11,
                stateName: 'TODO',
                stateKind: 'todo',
                position: 2,
                states: STATES,
            }));
            return {status: 200, body: detail};
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const input = openProjectForm(panel).querySelector('input[name="projectId"]');
        inputValue(input, 'pro');
        clock.advance(250);
        await settle();
        const options = [...panel.element.querySelectorAll('.project-task-project-suggest [role="option"]')];
        assertEqual(options.length, 3, 'raw, Beta, and Gamma rows should remain');
        assertEqual(options[1].textContent, 'Beta (BET)');
        assertEqual(options[2].textContent, 'Gamma (GAM)');
        assertTrue(!panel.element.querySelector('.project-task-project-suggest').textContent.includes('Alpha (ALP)'));

        keyDown(input, 'ArrowDown');
        keyDown(input, 'Enter');
        await settle();
        assertDeepEqual(mutations, [{projectId: 2}]);
        assertEqual(typeof mutations[0].projectId, 'number');
        assertTrue(panel.element.querySelector('.project-task-membership[data-project-id="2"]') !== null);
        assertEqual(panel.element.querySelector('input[name="projectId"]').value, '');
        assertEqual(detailGets, 1, 'the returned detail refreshes without a redundant GET');
    } finally {
        restore();
    }
}

export async function testPanelDependencySuggestionPrefersActiveProjectAndExcludesLinkedTasks() {
    const clock = fakeClock();
    let detail = taskDetail({
        dependents: [taskRelatedTask({id: 104, title: 'Already blocking', projects: []})],
    });
    let detailGets = 0;
    const mutations = [];
    const newTaskProjects = [
        {projectId: 2, projectName: 'Beta', projectIdValue: 'BET-7'},
        {projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-9'},
    ];
    const newTaskDetailProjects = [
        taskProject({
            projectId: 2,
            projectName: 'Beta',
            slug: 'beta',
            projectIdValue: 'BET-7',
            stateId: 15,
            stateName: 'Done',
            stateKind: 'done',
            position: 5,
        }),
        taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-9',
            stateId: 12,
            stateName: 'WIP',
            stateKind: 'wip',
            position: 3,
        }),
    ];
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            detailGets++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/suggest') {
            return {
                status: 200,
                body: {
                    tasks: [
                        {id: 101, title: 'Current task', projects: newTaskProjects},
                        {id: 102, title: 'Existing dependency', projects: newTaskProjects},
                        {id: 104, title: 'Existing dependent', projects: newTaskProjects},
                        {id: 103, title: 'New blocker', projects: newTaskProjects},
                    ],
                },
            };
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            mutations.push(JSON.parse(options.body));
            detail = taskDetail({
                dependents: [taskRelatedTask({id: 104, title: 'Already blocking', projects: []})],
            });
            detail.dependencies.push(taskRelatedTask({
                id: 103,
                title: 'New blocker',
                projects: newTaskDetailProjects,
            }));
            return {status: 200, body: detail};
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const draftForm = openDependencyDraft(panel);
        assertDraftStatePlaceholder(draftForm.closest('tr'));
        const input = panel.element.querySelector('input[name="taskId"]');
        inputValue(input, 'block');
        clock.advance(250);
        await settle();
        const options = [...panel.element.querySelectorAll('.project-task-dependency-suggest [role="option"]')];
        assertEqual(options.length, 2, 'current, dependency, and dependent targets are excluded');
        assertEqual(options[1].textContent, 'ALP-9 / New blocker');
        assertEqual(options[1].getAttribute('data-suggestion-id'), '103');
        assertDraftStatePlaceholder(draftForm.closest('tr'));
        assertEqual(detailGets, 1, 'suggestions must not fetch full related-task state');

        keyDown(input, 'ArrowDown');
        assertDraftStatePlaceholder(draftForm.closest('tr'));
        keyDown(input, 'Enter');
        await settle();
        assertDeepEqual(mutations, [{dependsOnTaskId: 103}]);
        assertEqual(typeof mutations[0].dependsOnTaskId, 'number');
        const addedRow = panel.element.querySelector('.project-task-dependency[data-task-id="103"]');
        assertTrue(addedRow !== null);
        assertDependencyStateBadge(addedRow, 'WIP', 'Dependency state for ALP-9: WIP');
        assertTrue(addedRow.querySelector('.project-task-dependency-state').textContent !== 'Done',
            'the successful detail must render only the displayed Project ID membership state');
        assertEqual(panel.element.querySelector('input[name="taskId"]'), null,
            'a successful dependency submission closes its draft row');
        assertEqual(detailGets, 1, 'the current detail response refreshes without a redundant GET');
    } finally {
        restore();
    }
}

export async function testPanelSuggestionErrorRetainsSelectionForRetryAndShowsPanelError() {
    const clock = fakeClock();
    const mutations = [];
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects') {
            return {
                status: 200,
                body: {owned: [{id: 2, name: 'Beta', taskShort: 'BET'}], assigned: []},
            };
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            mutations.push(JSON.parse(options.body));
            return {status: 409};
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = openProjectForm(panel);
        const input = form.querySelector('input[name="projectId"]');
        inputValue(input, 'bet');
        clock.advance(250);
        await settle();
        keyDown(input, 'ArrowDown');
        keyDown(input, 'Enter');
        await settle();

        assertDeepEqual(mutations, [{projectId: 2}]);
        assertEqual(input.value, 'Beta (BET)', 'the selected label remains after an error');
        assertTrue(form.isConnected, 'an error must not rebuild the panel');
        assertTrue(form.querySelector('[role="listbox"]').hidden);
        assertEqual(panel.element.querySelector('.form-message').textContent, 'The task is already in that project.');

        await submitForm(form);
        assertDeepEqual(mutations, [{projectId: 2}, {projectId: 2}], 'Add retries the retained numeric ID');
        inputValue(input, 'Beta (BET) edited');
        await submitForm(form);
        assertEqual(mutations.length, 2, 'editing clears the selected ID and invalid raw text sends nothing');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Enter a valid project ID.');
    } finally {
        restore();
    }
}

export async function testProjectDraftSurvivesUnrelatedRefreshWithSelectionFocusAndConflict() {
    const clock = fakeClock();
    let detail = taskDetail();
    let detailGets = 0;
    let suggestionGets = 0;
    let projectPosts = 0;
    let dependencyPosts = 0;
    let changes = 0;
    const addMembership = (projectId, projectName, projectIdValue) => {
        if (detail.projects.some((project) => project.projectId === projectId)) {
            return;
        }
        detail.projects.push(taskProject({
            projectId,
            projectName,
            slug: projectName.toLowerCase(),
            projectIdValue,
            stateId: 11,
            stateName: 'TODO',
            stateKind: 'todo',
            position: 2,
            states: STATES,
        }));
    };
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        const path = parsed.pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            detailGets++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects' && parsed.searchParams.has('q')) {
            suggestionGets++;
            return {
                status: 200,
                body: {
                    owned: [
                        {id: 2, name: 'Beta', taskShort: 'BET'},
                        {id: 3, name: 'Gamma', taskShort: 'GAM'},
                    ],
                    assigned: [],
                },
            };
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            projectPosts++;
            if (projectPosts === 1) {
                return {status: 409};
            }
            addMembership(2, 'Beta', 'BET-101');
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            dependencyPosts++;
            addMembership(3, 'Gamma', 'GAM-101');
            detail.dependencies.push(taskRelatedTask({
                id: 103,
                title: 'New blocker',
                projects: [taskProject({
                    projectId: 1,
                    projectName: 'Alpha',
                    slug: 'alpha',
                    projectIdValue: 'ALP-103',
                })],
            }));
            return {status: 200, body: detail};
        }
        return {status: 204};
    }, {
        onChanged: () => {
            changes++;
        },
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        panel.element.style.maxHeight = '160px';
        panel.element.style.overflowY = 'auto';
        const coreForm = panel.element.querySelector('.project-task-edit-form');
        inputValue(panel.element.querySelector('input[name="title"]'), 'Core conflict draft');
        await submitForm(coreForm);
        const conflict = panel.element.querySelector('.project-task-conflict');
        assertTrue(!conflict.hidden, 'the fixture needs a real suspended core conflict');

        const form = openProjectForm(panel);
        const input = form.querySelector('input[name="projectId"]');
        inputValue(input, 'bet');
        clock.advance(250);
        await settle();
        keyDown(input, 'ArrowDown');
        keyDown(input, 'Enter');
        await settle();
        assertEqual(projectPosts, 1);
        assertEqual(input.value, 'Beta (BET)', 'the failed suggestion remains selected for retry');
        assertTrue(!form.hidden);
        const commentInput = panel.element.querySelector('.project-task-comment-form textarea');
        commentInput.value = 'Keep comment through relationship refreshes';

        const dependencyForm = openDependencyDraft(panel);
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        input.focus({preventScroll: true});
        input.setSelectionRange(1, 4);
        panel.element.scrollTop = 80;
        const expectedScroll = panel.element.scrollTop;
        assertTrue(expectedScroll > 0);
        await submitForm(dependencyForm);

        assertEqual(dependencyPosts, 1);
        assertEqual(detailGets, 1, 'the unrelated action should use its returned detail without a GET');
        const restoredForm = panel.element.querySelector('.project-task-project-form');
        const restoredInput = restoredForm.querySelector('input[name="projectId"]');
        assertTrue(restoredForm !== form && !restoredForm.hidden,
            'an action-owned refresh may rebuild but must restore the open project draft');
        assertEqual(restoredInput.value, 'Beta (BET)');
        assertEqual(document.activeElement, restoredInput, 'project focus should survive the unrelated refresh');
        assertEqual(restoredInput.selectionStart, 1);
        assertEqual(restoredInput.selectionEnd, 4);
        assertEqual(panel.element.scrollTop, expectedScroll);
        assertEqual(commentInput.value, 'Keep comment through relationship refreshes');
        assertEqual(panel.element.querySelector('input[name="title"]').value, 'Core conflict draft');
        assertTrue(!conflict.hidden, 'the unrelated refresh must retain the core conflict banner');
        assertTrue(panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null);
        assertTrue(panel.element.querySelector('.project-task-membership[data-project-id="3"]') !== null);

        await submitForm(restoredForm);
        assertEqual(projectPosts, 2, 'retry should submit the retained numeric suggestion ID once');
        assertEqual(changes, 2, 'only the two successful structural actions notify board/sidebar listeners');
        assertEqual(detailGets, 1, 'neither structural success needs a redundant detail GET');
        const closedForm = panel.element.querySelector('.project-task-project-form');
        const closedInput = closedForm.querySelector('input[name="projectId"]');
        const restoredAdd = panel.element.querySelector('.project-task-project-add');
        assertTrue(closedForm.hidden && closedInput.value === '');
        assertTrue(!restoredAdd.disabled);
        assertEqual(restoredAdd.getAttribute('aria-expanded'), 'false');
        assertEqual(document.activeElement, restoredAdd,
            'successful submission should restore focus from the form to its trigger');
        assertTrue(panel.element.querySelector('.project-task-membership[data-project-id="2"]') !== null);
        assertEqual(panel.element.querySelector('input[name="title"]').value, 'Core conflict draft');
        assertTrue(!conflict.hidden);
        assertEqual(commentInput.value, 'Keep comment through relationship refreshes');
        assertEqual(panel.element.scrollTop, expectedScroll);

        const freshForm = openProjectForm(panel);
        const freshInput = freshForm.querySelector('input[name="projectId"]');
        inputValue(freshInput, 'gam');
        clock.advance(250);
        await settle();
        const options = [...freshForm.querySelectorAll('[role="option"]')];
        assertEqual(suggestionGets, 2);
        assertEqual(options.length, 1, 'latest Alpha, Beta, and Gamma memberships must all be excluded');
        assertEqual(options[0].getAttribute('data-row-kind'), 'raw');
        assertTrue(!freshForm.textContent.includes('Gamma (GAM)'));
        freshForm.querySelector('.project-task-project-cancel').click();
        assertEqual(projectPosts, 2);
        assertEqual(detailGets, 1);
        assertEqual(changes, 2);
    } finally {
        restore();
    }
}

export async function testPendingProjectDraftSurvivesOverlappingRefreshAndErrorRetry() {
    const projectResponse = deferred();
    let detail = taskDetail();
    let projectPosts = 0;
    let dependencyPosts = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            projectPosts++;
            if (projectPosts === 1) {
                return projectResponse.promise;
            }
            detail.projects.push(taskProject({
                projectId: 2,
                projectName: 'Beta',
                slug: 'beta',
                projectIdValue: 'BET-101',
                stateId: 11,
                stateName: 'TODO',
                stateKind: 'todo',
                position: 2,
                states: STATES,
            }));
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            dependencyPosts++;
            detail.dependencies.push(taskRelatedTask({
                id: 103,
                title: 'New blocker',
                projects: [taskProject({
                    projectId: 1,
                    projectName: 'Alpha',
                    slug: 'alpha',
                    projectIdValue: 'ALP-103',
                })],
            }));
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const form = openProjectForm(panel);
        const input = form.querySelector('input[name="projectId"]');
        const cancel = form.querySelector('.project-task-project-cancel');
        const add = panel.element.querySelector('.project-task-project-add');
        input.value = '2';
        input.focus({preventScroll: true});
        input.setSelectionRange(1, 1);
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(projectPosts, 1);
        assertTrue(input.disabled && cancel.disabled && add.disabled);
        assertEqual(form.getAttribute('aria-busy'), 'true');
        assertEqual(add.getAttribute('aria-expanded'), 'true');
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        keyDown(input, 'Enter');
        await settle();
        assertEqual(projectPosts, 1, 'pending guards must prevent duplicate POSTs');

        const dependencyForm = openDependencyDraft(panel);
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        await submitForm(dependencyForm);
        assertEqual(dependencyPosts, 1);
        assertTrue(panel.element.querySelector('.project-task-project-form') === form,
            'an overlapping refresh must not replace the pending project form');
        assertTrue(input.disabled && cancel.disabled);
        assertEqual(input.value, '2');

        projectResponse.resolve({status: 500});
        await settle();
        const restoredForm = panel.element.querySelector('.project-task-project-form');
        const restoredInput = restoredForm.querySelector('input[name="projectId"]');
        const restoredCancel = restoredForm.querySelector('.project-task-project-cancel');
        assertTrue(restoredForm !== form && !restoredForm.hidden,
            'the deferred error render should restore the same open draft');
        assertEqual(restoredInput.value, '2');
        assertTrue(!restoredInput.disabled && !restoredCancel.disabled,
            'an error must re-enable correction and retry controls');
        assertEqual(document.activeElement, restoredInput);
        assertEqual(restoredInput.selectionStart, 1);
        assertEqual(projectPosts, 1, 'an error must never automatically repeat the consumed POST');
        assertTrue(panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null);
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null);

        await submitForm(restoredForm);
        assertEqual(projectPosts, 2, 'only the explicit retry may submit again');
        const closedForm = panel.element.querySelector('.project-task-project-form');
        assertTrue(closedForm.hidden);
        assertEqual(closedForm.querySelector('input[name="projectId"]').value, '');
        assertTrue(panel.element.querySelector('.project-task-membership[data-project-id="2"]') !== null);
        assertEqual(document.activeElement, panel.element.querySelector('.project-task-project-add'));
    } finally {
        projectResponse.resolve({status: 500});
        await settle();
        restore();
    }
}

export async function testProjectDraftSurvivesFailedCloseFlushAndTeardownAbortsSuggestions() {
    const clock = fakeClock();
    const patchResponse = deferred();
    const suggestionResponse = deferred();
    let suggestionSignal = null;
    let detailGets = 0;
    let changes = 0;
    let teardowns = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        const path = parsed.pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            detailGets++;
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return patchResponse.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects' && parsed.searchParams.has('q')) {
            suggestionSignal = options.signal;
            return suggestionResponse.promise;
        }
        return {status: 204};
    }, {
        onChanged: () => {
            changes++;
        },
        panelOptions: {
            onTeardown: () => {
                teardowns++;
            },
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = openProjectForm(panel);
        const input = form.querySelector('input[name="projectId"]');
        inputValue(input, 'beta');
        clock.advance(250);
        await settle();
        assertTrue(suggestionSignal instanceof AbortSignal);
        inputValue(panel.element.querySelector('input[name="title"]'), 'Unsaveable core draft');
        const coreForm = panel.element.querySelector('.project-task-edit-form');
        coreForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(patchCalls(fetchMock).length, 1);

        const closing = panel.close();
        patchResponse.resolve({status: 500});
        assertEqual(await closing, false, 'the failed content flush must keep the panel open');
        assertTrue(panel.element.isConnected && !form.hidden);
        assertEqual(input.value, 'beta', 'the local project draft must survive the failed close flush');
        assertTrue(!panel.element.querySelector('.project-task-close-failure').hidden);

        panel.cancel();
        assertEqual(teardowns, 1);
        assertTrue(suggestionSignal.aborted, 'teardown must abort the outstanding suggestion lookup');
        assertEqual(panel.element.isConnected, false);
        suggestionResponse.resolve({status: 200, body: {owned: [{id: 2, name: 'Beta', taskShort: 'BET'}], assigned: []}});
        await settle();
        assertEqual(panel.element.isConnected, false, 'stale responses must not resurrect a torn-down panel');
        assertEqual(detailGets, 1);
        assertEqual(changes, 0);
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101/projects', 'POST').length, 0);
    } finally {
        patchResponse.resolve({status: 500});
        suggestionResponse.resolve({status: 200, body: {owned: [], assigned: []}});
        await settle();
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
        openTaskActions(panel.element);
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

export async function testCommentCtrlEnterOpensConfirmationFromBothEditorSurfaces() {
    const {panel, fetchMock, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const form = panel.element.querySelector('.project-task-comment-form');
        const input = form.querySelector('textarea[name="body"]');
        const surface = form.querySelector('[data-wysiwyg-surface]');
        setCommentBody(form, 'Plain enter');
        surface.focus();
        keyEvent(surface, 'Enter');
        assertEqual(document.querySelector('.modal-backdrop'), null, 'plain Enter must not open a dialog');
        assertEqual(commentCalls(fetchMock, 'POST').length, 0, 'plain Enter must not POST');

        setCommentBody(form, '  Keyboard comment  ');
        surface.focus();
        const shortcut = keyEvent(surface, 'Enter', {ctrlKey: true});
        assertTrue(shortcut.defaultPrevented, 'Ctrl+Enter must prevent the editor default action');
        const dialog = document.querySelector('.modal-backdrop');
        assertTrue(dialog !== null, 'Ctrl+Enter from the WYSIWYG surface should open a dialog');
        assertEqual(document.querySelectorAll('.modal-backdrop').length, 1);
        assertConfirmDialog(dialog, ['Add this comment?'], 'Add comment', 'Cancel');
        assertEqual(dialog.querySelector('.modal-message').textContent, 'Add this comment?');
        assertEqual(document.activeElement, dialog, 'the confirmation dialog should receive focus');
        assertEqual(commentCalls(fetchMock, 'POST').length, 0, 'opening must not POST');
        assertEqual(input.value, '  Keyboard comment  ', 'opening must preserve the draft');

        keyEvent(surface, 'Enter', {ctrlKey: true, repeat: true});
        assertEqual(document.querySelectorAll('.modal-backdrop').length, 1,
            'held-key repeats must not open another dialog');
        assertEqual(commentCalls(fetchMock, 'POST').length, 0);
        await dismissOpenDialog(dialog, 'cancel');
        assertEqual(input.value, '  Keyboard comment  ', 'Cancel must preserve the draft');
        assertEqual(document.activeElement, surface, 'Cancel must restore editor focus');

        input.focus();
        const sourceShortcut = keyEvent(input, 'Enter', {ctrlKey: true});
        assertTrue(sourceShortcut.defaultPrevented, 'the source textarea shortcut must be prevented');
        const sourceDialog = document.querySelector('.modal-backdrop');
        assertTrue(sourceDialog !== null, 'Ctrl+Enter from the source textarea should open a dialog');
        assertEqual(commentCalls(fetchMock, 'POST').length, 0);
        await dismissOpenDialog(sourceDialog, 'escape');
        assertEqual(input.value, '  Keyboard comment  ');
        assertEqual(document.activeElement, input, 'Escape must restore source textarea focus');
    } finally {
        restore();
    }
}

export async function testCommentCtrlEnterConfirmationSendsDecisionPayloadOnce() {
    const posts = [];
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            if (options.method === 'POST') {
                const payload = JSON.parse(options.body);
                posts.push(payload);
                return {status: 201, body: taskComment({body: payload.body})};
            }
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const form = panel.element.querySelector('.project-task-comment-form');
        const input = setCommentBody(form, '  Decision question  ');
        const surface = form.querySelector('[data-wysiwyg-surface]');
        const toggle = form.querySelector('.project-task-decision-toggle');
        toggle.checked = true;
        toggle.dispatchEvent(new Event('change', {bubbles: true}));
        const optionsRadio = form.querySelector('#project-task-comment-decision-options');
        optionsRadio.checked = true;
        optionsRadio.dispatchEvent(new Event('change', {bubbles: true}));
        const rows = form.querySelectorAll('.project-task-decision-option-row');
        rows[0].querySelector('.project-task-decision-option-label').value = 'Same';
        rows[0].querySelector('.project-task-decision-option-text').value = 'First text';
        form.querySelector('.project-task-decision-option-add').click();
        const updatedRows = form.querySelectorAll('.project-task-decision-option-row');
        updatedRows[1].querySelector('.project-task-decision-option-label').value = 'Other';
        updatedRows[1].querySelector('.project-task-decision-option-text').value = 'Second text';
        surface.focus();
        keyEvent(surface, 'Enter', {ctrlKey: true});
        const dialog = document.querySelector('.modal-backdrop');
        assertTrue(dialog !== null);
        assertEqual(posts.length, 0, 'the decision payload must wait for confirmation');

        const repeated = keyEvent(dialog, 'Enter', {repeat: true});
        assertFalse(repeated.defaultPrevented, 'repeat Enter must be ignored by the dialog');
        assertTrue(document.body.contains(dialog), 'repeat Enter must not confirm');
        assertEqual(posts.length, 0);
        const confirmed = keyEvent(dialog, 'Enter', {ctrlKey: true});
        assertTrue(confirmed.defaultPrevented, 'a fresh Enter should confirm even with Ctrl held');
        await settle();

        assertEqual(document.querySelector('.modal-backdrop'), null, 'confirmation should close the dialog');
        assertEqual(posts.length, 1, 'one confirmation should send exactly one POST');
        assertDeepEqual(posts[0], {
            body: 'Decision question',
            decision: {
                type: 'options',
                options: [
                    {label: 'Same', text: 'First text'},
                    {label: 'Other', text: 'Second text'},
                ],
            },
        });
        assertEqual(input.value, '', 'a confirmed success should clear the body');
        assertFalse(toggle.checked, 'a confirmed success should reset the decision composer');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Decision comment added.');
        assertEqual(commentCalls(fetchMock, 'GET').length, 2, 'a confirmed success should reload comments');
        assertEqual(document.activeElement, surface, 'closing should restore composer focus');

        keyEvent(dialog, 'Enter');
        dialog.querySelector('.button--primary').click();
        await settle();
        assertEqual(posts.length, 1, 'late or repeated confirmation must not send another POST');

        setCommentBody(form, '  Second comment  ');
        surface.focus();
        keyEvent(surface, 'Enter', {ctrlKey: true});
        const secondDialog = document.querySelector('.modal-backdrop');
        assertTrue(secondDialog !== null);
        const confirm = secondDialog.querySelector('.button--primary');
        confirm.click();
        confirm.click();
        await settle();
        assertEqual(posts.length, 2, 'double-clicking confirmation must send only one additional POST');
        assertDeepEqual(posts[1], {body: 'Second comment'});
        assertEqual(document.querySelector('.modal-backdrop'), null);
    } finally {
        restore();
    }
}

export async function testCommentConfirmationCancellationPreservesDraftAndFocus() {
    const {panel, fetchMock, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const form = panel.element.querySelector('.project-task-comment-form');
        const surface = form.querySelector('[data-wysiwyg-surface]');
        const toggle = form.querySelector('.project-task-decision-toggle');
        for (const method of ['cancel', 'escape', 'backdrop', 'modal teardown']) {
            const draft = `  Keep ${method}  `;
            const input = setCommentBody(form, draft);
            toggle.checked = true;
            toggle.dispatchEvent(new Event('change', {bubbles: true}));
            surface.focus();
            keyEvent(surface, 'Enter', {ctrlKey: true});
            const dialog = document.querySelector('.modal-backdrop');
            assertTrue(dialog !== null, `${method} should have a dialog to dismiss`);
            if (method === 'modal teardown') {
                closeAllModals();
                await settle();
            } else {
                await dismissOpenDialog(dialog, method);
            }
            assertEqual(commentCalls(fetchMock, 'POST').length, 0, `${method} must not POST`);
            assertEqual(input.value, draft, `${method} must preserve the body draft`);
            assertTrue(toggle.checked, `${method} must preserve the decision draft`);
            assertEqual(document.activeElement, surface, `${method} must restore composer focus`);
        }

        const input = setCommentBody(form, '  Close the panel  ');
        surface.focus();
        keyEvent(surface, 'Enter', {ctrlKey: true});
        const dialog = document.querySelector('.modal-backdrop');
        assertTrue(dialog !== null);
        const confirm = dialog.querySelector('.button--primary');
        panel.cancel();
        await settle();
        assertEqual(document.querySelector('.modal-backdrop'), null, 'panel teardown should close its dialog');
        assertEqual(commentCalls(fetchMock, 'POST').length, 0, 'panel teardown must not POST');
        confirm.click();
        await settle();
        assertEqual(commentCalls(fetchMock, 'POST').length, 0, 'a torn-down confirmation must stay cancelled');
        assertEqual(input.value, '  Close the panel  ', 'teardown must not clear the composer value');
    } finally {
        restore();
    }
}

export async function testCommentShortcutValidatesAndDirectButtonSubmits() {
    const posts = [];
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            if (options.method === 'POST') {
                const payload = JSON.parse(options.body);
                posts.push(payload);
                return {status: 201, body: taskComment({body: payload.body})};
            }
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const form = panel.element.querySelector('.project-task-comment-form');
        const input = form.querySelector('textarea[name="body"]');
        const surface = form.querySelector('[data-wysiwyg-surface]');
        surface.focus();
        const invalidBody = keyEvent(surface, 'Enter', {ctrlKey: true});
        assertTrue(invalidBody.defaultPrevented);
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Enter a comment.');
        assertEqual(document.querySelector('.modal-backdrop'), null, 'invalid input must not open a dialog');
        assertEqual(commentCalls(fetchMock, 'POST').length, 0);

        setCommentBody(form, '  Pick an option  ');
        const toggle = form.querySelector('.project-task-decision-toggle');
        toggle.checked = true;
        toggle.dispatchEvent(new Event('change', {bubbles: true}));
        const optionsRadio = form.querySelector('#project-task-comment-decision-options');
        optionsRadio.checked = true;
        optionsRadio.dispatchEvent(new Event('change', {bubbles: true}));
        let rows = form.querySelectorAll('.project-task-decision-option-row');
        rows[0].querySelector('.project-task-decision-option-label').value = 'Same';
        rows[0].querySelector('.project-task-decision-option-text').value = 'First text';
        form.querySelector('.project-task-decision-option-add').click();
        rows = form.querySelectorAll('.project-task-decision-option-row');
        rows[1].querySelector('.project-task-decision-option-label').value = 'same';
        rows[1].querySelector('.project-task-decision-option-text').value = 'Second text';
        surface.focus();
        keyEvent(surface, 'Enter', {ctrlKey: true});
        assertEqual(panel.element.querySelector('.form-message').textContent,
            'Decision option labels must be unique.');
        assertEqual(document.querySelector('.modal-backdrop'), null,
            'invalid decision fields must not open a dialog');
        assertEqual(commentCalls(fetchMock, 'POST').length, 0);
        assertEqual(input.value, '  Pick an option  ', 'validation must preserve the draft');

        rows[1].querySelector('.project-task-decision-option-label').value = 'Other';
        const submit = form.querySelector('.project-task-comment-submit');
        submit.focus();
        const nativeEnter = keyEvent(submit, 'Enter');
        assertFalse(nativeEnter.defaultPrevented, 'the composer button must retain native Enter behavior');
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertEqual(commentCalls(fetchMock, 'POST').length, 0,
            'a synthetic keydown alone must not submit the button');
        submit.click();
        await settle();

        assertEqual(document.querySelector('.modal-backdrop'), null,
            'the direct composer button must not open a confirmation');
        assertEqual(posts.length, 1, 'the direct composer button should POST once');
        assertDeepEqual(posts[0], {
            body: 'Pick an option',
            decision: {
                type: 'options',
                options: [
                    {label: 'Same', text: 'First text'},
                    {label: 'Other', text: 'Second text'},
                ],
            },
        });
        assertEqual(input.value, '', 'direct success should clear the composer');
        assertFalse(toggle.checked, 'direct success should reset decision fields');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Decision comment added.');
        assertEqual(commentCalls(fetchMock, 'GET').length, 2, 'direct success should reload comments');
    } finally {
        restore();
    }
}

export async function testCommentConfirmedErrorPreservesDraft() {
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            if (options.method === 'POST') {
                return {status: 500};
            }
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: taskDetail()};
    });
    try {
        const form = panel.element.querySelector('.project-task-comment-form');
        const input = setCommentBody(form, '  Retry this comment  ');
        const surface = form.querySelector('[data-wysiwyg-surface]');
        const toggle = form.querySelector('.project-task-decision-toggle');
        toggle.checked = true;
        toggle.dispatchEvent(new Event('change', {bubbles: true}));
        surface.focus();
        keyEvent(surface, 'Enter', {ctrlKey: true});
        const dialog = document.querySelector('.modal-backdrop');
        assertTrue(dialog !== null);
        dialog.querySelector('.button--primary').click();
        await settle();

        assertEqual(commentCalls(fetchMock, 'POST').length, 1);
        assertEqual(document.querySelector('.modal-backdrop'), null);
        assertEqual(input.value, '  Retry this comment  ', 'an error must preserve the body draft');
        assertTrue(toggle.checked, 'an error must preserve the decision draft');
        assertEqual(panel.element.querySelector('.form-message').textContent,
            'Something went wrong on the server. Please try again later.');
        assertFalse(form.querySelector('.project-task-comment-submit').disabled,
            'the composer should be retryable after an error');
        assertEqual(commentCalls(fetchMock, 'GET').length, 1, 'an error must not reload comments');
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
        detail.revision = 9;
        detail.title = 'Remote title';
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
            contentQuery(form, 'input[name="title"]').value,
            'Draft title',
            'the draft should stay in the form while the save is pending',
        );
        assertEqual(
            panel.element.querySelector('.project-task-conflict').hidden,
            true,
            'the banner should wait for the conflict response',
        );
        assertEqual(patchCalls(fetchMock).length, 1,
            'the explicit form flush should have one request in flight');

        conflictResponse.resolve({status: 409});
        await settle();

        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'a stale save should show the inline conflict banner');
        assertTrue(banner.textContent.includes('This task changed while you were editing.'));
        assertTrue(
            panel.element.querySelector('.project-task-edit-form') === form,
            'the edit form should stay in place after a conflict',
        );
        assertEqual(contentQuery(form, 'input[name="title"]').value, 'Draft title');
        assertEqual(contentQuery(form, 'textarea[name="description"]').value, 'Draft description');
        assertEqual(form.querySelector('input[name="priority"]').value, '3');
        assertEqual(form.querySelector('[data-field-id="21"] input').value, 'draft note');
        assertEqual(
            panel.element.querySelector('.project-task-conflict-overwrite').disabled,
            false,
            'the explicit conflict actions should be usable after the conflict',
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
    latest.title = 'Latest title';
    latest.description = 'Latest description';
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
        assertEqual(contentQuery(form, 'input[name="title"]').value, 'Draft title');

        panel.element.querySelector('.project-task-conflict-cancel').click();
        assertEqual(panel.element.querySelector('.project-task-conflict-confirm').hidden, true);
        assertEqual(panel.element.querySelector('.project-task-conflict-actions').hidden, false);
        assertEqual(banner.hidden, false, 'cancelling the discard should keep the banner');
        assertEqual(contentQuery(form, 'input[name="title"]').value, 'Draft title');
        assertEqual(taskGets, 1, 'cancelling the discard should not fetch');

        panel.element.querySelector('.project-task-conflict-load').click();
        panel.element.querySelector('.project-task-conflict-discard').click();
        await settle();
        assertEqual(taskGets, 2, 'confirming the discard should fetch the latest task');
        assertTrue(
            panel.element.querySelector('.project-task-edit-form') === form,
            'the draft should remain until the latest task arrives',
        );
        assertEqual(contentQuery(form, 'input[name="title"]').value, 'Draft title');
        assertEqual(
            panel.element.querySelector('.project-task-conflict-load').disabled,
            true,
            'the conflict actions should be disabled while loading the latest task',
        );

        latestResponse.resolve({status: 200, body: latest});
        await settle();

        const latestForm = panel.element.querySelector('.project-task-edit-form');
        assertTrue(latestForm !== form, 'loading the latest task should rerender the form');
        assertEqual(contentQuery(latestForm, 'input[name="title"]').value, 'Latest title');
        assertEqual(contentQuery(latestForm, 'textarea[name="description"]').value, 'Latest description');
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
    latest.title = 'Remote title';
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
            current.title = body.title;
            current.description = body.description;
            current.priority = body.priority;
            current.fieldValues = {21: body.fieldValues['21']};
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
            contentQuery(form, 'input[name="title"]').value,
            'Draft title',
            'the draft should stay visible while the latest revision is fetched',
        );
        assertEqual(panel.element.querySelector('.project-task-conflict-overwrite').disabled, true,
            'conflict actions should be busy while the latest revision is fetched');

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
        assertTrue(rendered === form, 'a successful overwrite should not rebuild the draft form');
        assertEqual(contentQuery(rendered, 'input[name="title"]').value, 'Draft title');
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, true);
        assertEqual(panel.element.querySelector('.form-message').hidden, true,
            'overwrite success should not restore the removed content-save feedback');
        assertEqual(taskGets, 2, 'overwrite should not follow the PATCH with another detail GET');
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
            current.title = body.title;
            return {status: 200, body: current};
        }
        if (path === '/api/projects/tasks/101') {
            taskGets++;
            if (taskGets === 1) {
                return {status: 200, body: current};
            }
            current = taskDetail({revision: nextRevision});
            nextRevision++;
            current.title = `Remote title ${current.revision}`;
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
        assertEqual(contentQuery(form, 'input[name="title"]').value, 'Draft title');
        assertEqual(contentQuery(form, 'textarea[name="description"]').value, 'Draft description');
        assertEqual(form.querySelector('.project-task-save'), null,
            'repeat conflicts should not reintroduce manual content saving');
        assertEqual(panel.element.querySelector('.project-task-conflict-overwrite').disabled, false);
        assertEqual(panel.element.querySelector('.form-message').hidden, true);

        panel.element.querySelector('.project-task-conflict-overwrite').click();
        await settle();
        assertEqual(patches.length, 3, 'a retried overwrite should resubmit once');
        assertEqual(patches[2].revision, 5, 'a retried overwrite should refetch the revision');
        assertEqual(patches[2].title, 'Draft title');
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, true);
        assertTrue(panel.element.querySelector('.project-task-edit-form') === form,
            'the successful retry should preserve the same draft form');
        assertEqual(panel.element.querySelector('.form-message').hidden, true,
            'the successful retry should not show content-save success feedback');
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
            return {
                status: 200,
                body: taskDetail({
                    projects: [taskProject({
                        stateId: 12,
                        stateName: 'WIP',
                        stateKind: 'wip',
                        position: 3,
                        states: STATES,
                    })],
                }),
            };
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);
        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'the stale save should show the conflict banner');

        changeValue(panel.element.querySelector('.project-task-state-select'), '12');
        await settle();

        assertEqual(stateCalls(fetchMock).length, 1, 'the state action should post once');
        assertEqual(gets, 1, 'the state action must not reload the task detail');
        assertTrue(
            panel.element.querySelector('.project-task-edit-form') === form,
            'the state action should keep the edit form in place',
        );
        assertEqual(contentQuery(form, 'input[name="title"]').value, 'Draft title');
        assertEqual(contentQuery(form, 'textarea[name="description"]').value, 'Draft description');
        assertEqual(form.querySelector('input[name="priority"]').value, '3');
        assertEqual(form.querySelector('[data-field-id="21"] input').value, 'draft note');
        assertEqual(banner.hidden, false, 'the state action should keep the conflict banner visible');
        const membership = panel.element.querySelector('.project-task-membership[data-project-id="1"]');
        assertSoleStateDisplay(membership, 12, 'WIP');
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
            updated.projects.push(taskProject({
                projectId: 2,
                projectName: 'Beta',
                slug: 'beta',
                projectIdValue: 'BET-101',
                stateId: 21,
                stateName: 'TODO',
                stateKind: 'todo',
                position: 2,
                states: [
                    {id: 20, name: 'Refinement', kind: 'custom', position: 1},
                    {id: 21, name: 'TODO', kind: 'todo', position: 2},
                ],
            }));
            updated.availableFields.push({
                id: 31,
                projectId: 2,
                name: 'Beta note',
                fieldType: 'text',
                options: [],
                required: false,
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

        const projectForm = openProjectForm(panel);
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
        assertEqual(contentQuery(rendered, 'input[name="title"]').value, 'Draft title');
        assertEqual(contentQuery(rendered, 'textarea[name="description"]').value, 'Draft description');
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
    initial.projects.push(taskProject({
        projectId: 2,
        projectName: 'Beta',
        slug: 'beta',
        projectIdValue: 'BET-101',
        stateId: 21,
        stateName: 'TODO',
        stateKind: 'todo',
        position: 2,
        states: [
            {id: 20, name: 'Refinement', kind: 'custom', position: 1},
            {id: 21, name: 'TODO', kind: 'todo', position: 2},
        ],
    }));
    initial.availableFields.push({
        id: 31,
        projectId: 2,
        name: 'Beta note',
        fieldType: 'text',
        options: [],
        required: false,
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
        assertEqual(contentQuery(rendered, 'input[name="title"]').value, 'Draft title');
        assertEqual(contentQuery(rendered, 'textarea[name="description"]').value, 'Draft description');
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
    let detail = taskDetail();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            const dependencies = taskDetail().dependencies;
            dependencies.push(taskRelatedTask({
                id: 103,
                title: 'New blocker',
                projects: [taskProject({
                    projectId: 2,
                    projectName: 'Beta',
                    slug: 'beta',
                    projectIdValue: 'ALP-3',
                    stateId: 21,
                    stateName: 'WIP',
                    stateKind: 'wip',
                    position: 3,
                })],
            }));
            detail = taskDetail({dependencies});
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const form = fillDraft(panel.element.querySelector('.project-task-edit-form'));
        await submitForm(form);
        const banner = panel.element.querySelector('.project-task-conflict');
        assertEqual(banner.hidden, false, 'the stale save should show the conflict banner');

        const dependencyForm = openDependencyDraft(panel);
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        await submitForm(dependencyForm);

        assertEqual(
            fetchMock.calls.filter((call) => (
                new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/dependencies'
            )).length,
            1,
            'adding a dependency should post once',
        );
        assertEqual(gets, 1, 'adding a dependency should use the returned current detail');
        assertTrue(
            panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null,
            'the added dependency should render',
        );
        const rendered = panel.element.querySelector('.project-task-edit-form');
        assertEqual(contentQuery(rendered, 'input[name="title"]').value, 'Draft title');
        assertEqual(contentQuery(rendered, 'textarea[name="description"]').value, 'Draft description');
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
    let detail = taskDetail();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/tasks/101/dependencies/remove' && options.method === 'POST') {
            detail = taskDetail({dependencies: []});
            return {status: 200, body: detail};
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
        assertEqual(gets, 1, 'removing a dependency should use the returned current detail');
        assertEqual(
            panel.element.querySelector('.project-task-dependency[data-task-id="102"]'),
            null,
            'the removed dependency should disappear',
        );
        const rendered = panel.element.querySelector('.project-task-edit-form');
        assertEqual(contentQuery(rendered, 'input[name="title"]').value, 'Draft title');
        assertEqual(contentQuery(rendered, 'textarea[name="description"]').value, 'Draft description');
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
        return {status: 200, body: withSecondMembership(taskDetail())};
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
            return {status: 200, body: withSecondMembership(taskDetail())};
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

export async function testAutoSaveFiveSecondBoundaryAndContinuousTyping() {
    const clock = fakeClock();
    const eventTarget = new EventTarget();
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler(), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget,
        },
    });
    try {
        assertEqual(TASK_AUTO_SAVE_DELAY_MS, 5000);
        const form = panel.element.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        inputValue(title, 'D');
        assertEqual(clock.pending, 1, 'the first dirty input should start one timer');
        clock.advance(2000);
        inputValue(title, 'Dr');
        inputValue(contentQuery(form, 'textarea[name="description"]'), 'Latest description');
        inputValue(title, 'Draft');
        clock.advance(2999);
        assertEqual(patchCalls(fetchMock).length, 0, 'no PATCH should occur before five seconds');
        assertEqual(clock.pending, 1, 'continuous typing should not add or restart timers');

        clock.advance(1);
        assertEqual(patchCalls(fetchMock).length, 1, 'the original five-second boundary should fire once');
        const body = JSON.parse(patchCalls(fetchMock)[0].options.body);
        assertEqual(body.title, 'Draft', 'the timer should capture the latest complete form');
        assertEqual(body.description, 'Latest description');
        assertEqual(body.revision, 1);
        await settle();
        assertEqual(clock.pending, 0);
        assertTrue(panel.element.querySelector('.project-task-edit-form') === form);
        assertEqual(taskCalls(fetchMock).filter((call) => call.options.method === 'GET').length, 1,
            'auto-save should not follow the PATCH with a detail GET');
        clock.advance(10000);
        assertEqual(patchCalls(fetchMock).length, 1, 'a clean form should not save again');
    } finally {
        restore();
    }
}

export async function testContentSaveNotificationIsDistinctFromStructuralMutations() {
    const clock = fakeClock();
    const notifications = [];
    const baseHandler = autoSaveHandler();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 204};
        }
        return baseHandler(url, options);
    }, {
        onChanged: (...args) => notifications.push(args),
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        inputValue(panel.element.querySelector('input[name="title"]'), 'Content notification');
        clock.advance(5000);
        await settle();
        assertEqual(patchCalls(fetchMock).length, 1);
        assertDeepEqual(notifications, [[{contentSave: true}]],
            'only content success should identify itself as a non-blanking board refresh');

        changeValue(panel.element.querySelector('.project-task-state-select'), '12');
        await settle();
        assertEqual(notifications.length, 2);
        assertEqual(notifications[1].length, 0,
            'structural mutations must retain their original notification and loading feedback contract');
    } finally {
        restore();
    }
}

export async function testAutoSaveSerializesEditsDuringFlightAndChainsRevisions() {
    const clock = fakeClock();
    const firstResponse = deferred();
    const secondResponse = deferred();
    const bodies = [];
    const starts = [];
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler((body) => {
        bodies.push(body);
        starts.push(clock.nowFn());
        if (bodies.length === 1) {
            return firstResponse.promise;
        }
        if (bodies.length === 2) {
            return secondResponse.promise;
        }
        return successfulPatch(body);
    }), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'First');
        clock.advance(5000);
        assertEqual(patchCalls(fetchMock).length, 1);
        assertEqual(bodies[0].revision, 1);

        clock.advance(1000);
        inputValue(title, 'Second');
        clock.advance(4000);
        inputValue(title, 'Latest while first is pending');
        clock.advance(500);
        assertEqual(patchCalls(fetchMock).length, 1,
            'an edit during flight must not start a concurrent PATCH');

        firstResponse.resolve(successfulPatch(bodies[0]));
        await settle();
        assertEqual(patchCalls(fetchMock).length, 1,
            'the first success should preserve the remaining automatic delay');
        clock.advance(499);
        assertEqual(patchCalls(fetchMock).length, 1);
        clock.advance(1);
        assertEqual(patchCalls(fetchMock).length, 2,
            'the first success should release exactly one trailing snapshot at the original due time');
        assertEqual(bodies[1].revision, 2, 'the trailing save should use the returned revision');
        assertEqual(bodies[1].title, 'Latest while first is pending');

        inputValue(title, 'Third');
        secondResponse.resolve(successfulPatch(bodies[1]));
        await settle();
        assertEqual(patchCalls(fetchMock).length, 2,
            'a newer edit should remain dirty rather than being marked clean by the old response');
        clock.advance(4999);
        assertEqual(patchCalls(fetchMock).length, 2);
        clock.advance(1);
        assertEqual(patchCalls(fetchMock).length, 3);
        assertEqual(bodies[2].revision, 3, 'revision chaining should continue through later saves');
        assertEqual(bodies[2].title, 'Third');
        await settle();
        assertDeepEqual(starts, [5000, 11000, 16000],
            'automatic request starts should remain at least five seconds apart');
        clock.advance(10000);
        assertEqual(patchCalls(fetchMock).length, 3, 'the queue should become idle after the latest save');
    } finally {
        firstResponse.resolve(successfulPatch(bodies[0] ?? {revision: 1}));
        secondResponse.resolve(successfulPatch(bodies[1] ?? {revision: 2}));
        restore();
    }
}

export async function testImmediateControlsAndSubmitCancelTheAutomaticTimer() {
    const clock = fakeClock();
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler(), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = panel.element.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        inputValue(title, 'Select title');
        clock.advance(1000);
        changeValue(form.querySelector('[data-field-id="24"] select'), 'feature');
        assertEqual(patchCalls(fetchMock).length, 1, 'a select change should save immediately');
        assertEqual(clock.pending, 0, 'an immediate save should cancel the text timer');
        await settle();

        inputValue(title, 'Checkbox title');
        changeValue(form.querySelector('[data-field-id="25"] input'), false);
        assertEqual(patchCalls(fetchMock).length, 2, 'a checkbox change should save immediately');
        await settle();

        inputValue(title, 'Date title');
        changeValue(form.querySelector('[data-field-id="23"] input'), '2027-02-03');
        assertEqual(patchCalls(fetchMock).length, 3, 'a date change should save immediately');
        await settle();

        const priority = form.querySelector('input[name="priority"]');
        inputValue(priority, '4');
        assertEqual(patchCalls(fetchMock).length, 3,
            'uncommitted priority editing should remain on the automatic path');
        assertEqual(clock.pending, 1);
        changeValue(priority, '4');
        assertEqual(patchCalls(fetchMock).length, 4, 'committed priority should save immediately');
        assertEqual(clock.pending, 0);
        await settle();

        const estimate = form.querySelector('[data-field-id="22"] input');
        inputValue(estimate, '9');
        assertEqual(patchCalls(fetchMock).length, 4,
            'uncommitted dynamic number editing should not save yet');
        changeValue(estimate, '9');
        assertEqual(patchCalls(fetchMock).length, 5, 'a committed dynamic number should save immediately');
        await settle();

        inputValue(contentQuery(form, 'textarea[name="description"]'), 'Submitted description');
        await submitForm(form);
        assertEqual(patchCalls(fetchMock).length, 6, 'form submit should explicitly flush immediately');
        assertDeepEqual(patchCalls(fetchMock).map((call) => JSON.parse(call.options.body).revision),
            [1, 2, 3, 4, 5, 6], 'each immediate save should consume the latest returned revision');
        assertEqual(clock.pending, 0);
    } finally {
        restore();
    }
}

export async function testInvalidAutoSaveSendsNothingAndFailedCloseKeepsThePanel() {
    const clock = fakeClock();
    const eventTarget = new EventTarget();
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler(), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget,
        },
    });
    try {
        const cleanUnload = new Event('beforeunload', {cancelable: true});
        eventTarget.dispatchEvent(cleanUnload);
        assertEqual(cleanUnload.defaultPrevented, false, 'a clean panel should not warn before unload');
        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'x'.repeat(VALIDATION_CONTRACT.limits.taskTitleMax + 1));
        clock.advance(5000);
        assertEqual(patchCalls(fetchMock).length, 0, 'invalid client input must not send a PATCH');
        const error = title.closest('.field').querySelector('.field-error');
        assertEqual(error.hidden, false);
        assertEqual(error.textContent, `Title must be at most ${VALIDATION_CONTRACT.limits.taskTitleMax} characters.`);
        clock.advance(10000);
        assertEqual(patchCalls(fetchMock).length, 0, 'invalid input should not tightly retry');

        assertEqual(await panel.close(), false, 'close should fail while the draft is invalid');
        assertTrue(panel.element.isConnected, 'failed close must keep the panel open');
        assertEqual(panel.element.querySelector('.project-task-close-failure').hidden, false,
            'failed close should offer an explicit discard path');
        eventTarget.dispatchEvent(new Event('pagehide'));
        assertEqual(patchCalls(fetchMock).length, 0, 'pagehide should not send an invalid snapshot');

        inputValue(title, 'Recovered title');
        assertEqual(panel.element.querySelector('.project-task-close-failure').hidden, true);
        clock.advance(4999);
        assertEqual(patchCalls(fetchMock).length, 0);
        clock.advance(1);
        assertEqual(patchCalls(fetchMock).length, 1, 'a corrected edit should start a fresh automatic save');
        await settle();
        assertEqual(error.hidden, true, 'valid input should clear the inline error');
        assertEqual(await panel.close(), true, 'close should succeed after the corrected draft is saved');
        assertEqual(panel.element.isConnected, false);
    } finally {
        restore();
    }
}

export async function testEmptyTitleIsAllowedAndAutoSaves() {
    const clock = fakeClock();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            return {
                status: 200,
                body: taskDetail({
                    title: body.title,
                    description: body.description,
                    priority: body.priority,
                    revision: body.revision + 1,
                }),
            };
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail({title: '', description: ''})};
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const title = panel.element.querySelector('input[name="title"]');
        const description = panel.element.querySelector('textarea[name="description"]');
        const error = title.closest('.field').querySelector('.field-error');
        assertEqual(title.value, '', 'an empty task title should render as empty');
        assertEqual(error.hidden, true, 'an empty title should not show a required-field error');

        inputValue(description, 'Description without a title');
        clock.advance(TASK_AUTO_SAVE_DELAY_MS);
        await settle();
        assertEqual(patchCalls(fetchMock).length, 1, 'editing another field should auto-save an empty title');
        assertEqual(JSON.parse(patchCalls(fetchMock)[0].options.body).title, '');
        assertEqual(error.hidden, true, 'saving an empty title must not add a validation error');

        inputValue(title, '   ');
        clock.advance(TASK_AUTO_SAVE_DELAY_MS);
        await settle();
        assertEqual(patchCalls(fetchMock).length, 2, 'clearing the title should auto-save');
        assertEqual(JSON.parse(patchCalls(fetchMock)[1].options.body).title, '',
            'a whitespace-only title should be saved trimmed and empty');
        assertEqual(error.hidden, true, 'clearing a title must not show a required-field error');
        assertEqual(await panel.close(), true, 'close should succeed with a saved empty title');
    } finally {
        restore();
    }
}

export async function testNetworkFailureRetainsDraftAndOnlyExplicitFlushRetries() {
    const clock = fakeClock();
    let attempts = 0;
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler((body) => {
        attempts++;
        return attempts === 1 ? {status: 500} : successfulPatch(body);
    }), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'Network draft');
        clock.advance(5000);
        await settle();
        assertEqual(patchCalls(fetchMock).length, 1);
        assertEqual(title.value, 'Network draft', 'a network failure must retain the draft');
        assertEqual(panel.element.querySelector('.form-message').textContent,
            'Something went wrong on the server. Please try again later.');
        clock.advance(20000);
        assertEqual(patchCalls(fetchMock).length, 1, 'a failed automatic save must not tightly retry');
        assertEqual(clock.pending, 0);

        assertEqual(await panel.flush(), true, 'an explicit flush should retry the failed save');
        assertEqual(patchCalls(fetchMock).length, 2);
        assertEqual(JSON.parse(patchCalls(fetchMock)[1].options.body).revision, 1,
            'a failed request must not consume the revision');
        assertEqual(JSON.parse(patchCalls(fetchMock)[1].options.body).title, 'Network draft');
    } finally {
        restore();
    }
}

export async function testConflictSuspendsAutomaticAndUnloadSaves() {
    const clock = fakeClock();
    const eventTarget = new EventTarget();
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler(() => ({status: 409})), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget,
        },
    });
    try {
        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'Conflict draft');
        clock.advance(5000);
        await settle();
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, false);
        clock.advance(20000);
        assertEqual(patchCalls(fetchMock).length, 1, 'a conflict should suspend automatic saves');

        inputValue(title, 'Still my draft');
        assertEqual(clock.pending, 0, 'editing during a conflict should not restart automatic saves');
        clock.advance(5000);
        assertEqual(patchCalls(fetchMock).length, 1);
        assertEqual(await panel.flush(), false, 'ordinary flushes must not overwrite a conflict');
        assertEqual(patchCalls(fetchMock).length, 1);
        assertEqual(title.value, 'Still my draft');

        const unload = new Event('beforeunload', {cancelable: true});
        eventTarget.dispatchEvent(unload);
        assertEqual(unload.defaultPrevented, true, 'a conflicted draft should warn before unload');
        eventTarget.dispatchEvent(new Event('pagehide'));
        assertEqual(patchCalls(fetchMock).length, 1, 'pagehide must not automatically overwrite a conflict');
    } finally {
        restore();
    }
}

export async function testCloseWaitsForInflightSaveWithoutADuplicatePatch() {
    const clock = fakeClock();
    const response = deferred();
    let changes = 0;
    let closes = 0;
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler(() => response.promise), {
        onChanged: () => {
            changes++;
        },
        onClose: () => {
            closes++;
        },
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        inputValue(panel.element.querySelector('input[name="title"]'), 'Close after save');
        clock.advance(5000);
        assertEqual(patchCalls(fetchMock).length, 1);
        let closeSettled = false;
        const closing = panel.close().then((result) => {
            closeSettled = true;
            return result;
        });
        await settle();
        assertEqual(closeSettled, false, 'close should wait for the in-flight request');
        assertTrue(panel.element.isConnected);

        response.resolve(successfulPatch(JSON.parse(patchCalls(fetchMock)[0].options.body)));
        assertEqual(await closing, true);
        assertEqual(patchCalls(fetchMock).length, 1,
            'close should wait for the current request rather than duplicate its revision');
        assertEqual(changes, 1);
        assertEqual(closes, 1);
        assertEqual(panel.element.isConnected, false);
        clock.advance(10000);
        assertEqual(patchCalls(fetchMock).length, 1, 'no content save should occur after close');
    } finally {
        response.resolve(successfulPatch({revision: 1}));
        restore();
    }
}

export async function testFailedCloseRequiresConfirmedDiscardBeforeRunningTheAction() {
    const clock = fakeClock();
    let closes = 0;
    let discards = 0;
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler(() => ({status: 500})), {
        onClose: () => {
            closes++;
        },
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        inputValue(panel.element.querySelector('input[name="title"]'), 'Do not silently discard');
        assertEqual(await panel.close({discardAction: () => {
            discards++;
        }}), false);
        assertEqual(patchCalls(fetchMock).length, 1);
        assertTrue(panel.element.isConnected);
        assertEqual(closes, 0);
        assertEqual(discards, 0);
        const discard = panel.element.querySelector('.project-task-close-discard');
        assertEqual(panel.element.querySelector('.project-task-close-failure').hidden, false);

        let dialog = openConfirmDialog(discard);
        await dismissOpenDialog(dialog, 'cancel');
        assertTrue(panel.element.isConnected, 'cancelling discard should keep the panel and draft');
        assertEqual(panel.element.querySelector('input[name="title"]').value, 'Do not silently discard');
        assertEqual(discards, 0);
        assertEqual(closes, 0);

        dialog = openConfirmDialog(discard);
        await confirmOpenDialog(dialog);
        assertEqual(discards, 1, 'only confirmed discard should run the pending navigation action');
        assertEqual(closes, 1);
        assertEqual(panel.element.isConnected, false);
        assertEqual(patchCalls(fetchMock).length, 1, 'discard should not retry the failed PATCH');
    } finally {
        document.querySelectorAll('.modal-backdrop .modal-cancel').forEach((cancel) => cancel.click());
        restore();
    }
}

export async function testStaleResponseAfterPanelTeardownIsIgnored() {
    const clock = fakeClock();
    const response = deferred();
    let changes = 0;
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler(() => response.promise), {
        onChanged: () => {
            changes++;
        },
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        inputValue(panel.element.querySelector('input[name="title"]'), 'Stale response');
        clock.advance(5000);
        assertEqual(patchCalls(fetchMock).length, 1);
        panel.cancel();
        response.resolve(successfulPatch(JSON.parse(patchCalls(fetchMock)[0].options.body)));
        await settle();
        clock.advance(10000);
        assertEqual(changes, 0, 'a stale response must not refresh the old view');
        assertEqual(patchCalls(fetchMock).length, 1, 'a stale response must not release queued work');
        assertEqual(taskCalls(fetchMock).filter((call) => call.options.method === 'GET').length, 1);
    } finally {
        response.resolve(successfulPatch({revision: 1}));
        restore();
    }
}

export async function testDeleteCancelsPendingContentAutoSave() {
    const clock = fakeClock();
    const baseHandler = autoSaveHandler();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return {status: 204};
        }
        return baseHandler(url, options);
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        inputValue(panel.element.querySelector('input[name="title"]'), 'Delete instead of saving');
        assertEqual(clock.pending, 1);
        const dialog = openConfirmDialog(panel.element.querySelector('.project-task-delete'));
        await confirmOpenDialog(dialog);
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101', 'DELETE').length, 1);
        assertEqual(patchCalls(fetchMock).length, 0, 'delete should invalidate the pending content save');
        assertEqual(clock.pending, 0);
        clock.advance(10000);
        assertEqual(patchCalls(fetchMock).length, 0, 'no content PATCH should occur after deletion');
    } finally {
        restore();
    }
}

export async function testPageHideUsesOneLatestKeepaliveAndNeverDuplicatesRevision() {
    const clock = fakeClock();
    const eventTarget = new EventTarget();
    const firstResponse = deferred();
    const bodies = [];
    const requestOptions = [];
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler((body, options) => {
        bodies.push(body);
        requestOptions.push(options);
        return bodies.length === 1 ? firstResponse.promise : successfulPatch(body);
    }), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget,
        },
    });
    try {
        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'Normal request');
        clock.advance(5000);
        assertEqual(patchCalls(fetchMock).length, 1);
        inputValue(title, 'Latest unload snapshot');

        const unload = new Event('beforeunload', {cancelable: true});
        eventTarget.dispatchEvent(unload);
        assertEqual(unload.defaultPrevented, true, 'dirty and saving panels should warn before unload');
        eventTarget.dispatchEvent(new Event('pagehide'));
        assertEqual(patchCalls(fetchMock).length, 1,
            'pagehide must not issue a keepalive while another request is in flight');

        firstResponse.resolve(successfulPatch(bodies[0]));
        await settle();
        eventTarget.dispatchEvent(new Event('pagehide'));
        assertEqual(patchCalls(fetchMock).length, 2,
            'pagehide should make one best-effort request after the in-flight save finishes');
        assertEqual(requestOptions[0].keepalive, undefined);
        assertEqual(requestOptions[1].keepalive, true);
        assertEqual(bodies[1].revision, 2, 'keepalive should use the latest returned revision');
        assertEqual(bodies[1].title, 'Latest unload snapshot');
        assertEqual(clock.pending, 0, 'pagehide should cancel the pending automatic timer');

        eventTarget.dispatchEvent(new Event('pagehide'));
        clock.advance(10000);
        assertEqual(patchCalls(fetchMock).length, 2,
            'repeated pagehide events must not duplicate a PATCH with the same revision');
    } finally {
        firstResponse.resolve(successfulPatch(bodies[0] ?? {revision: 1}));
        restore();
    }
}

export async function testContentSavePreservesScrollFocusSelectionAndCommentDrafts() {
    const clock = fakeClock();
    const previousPageX = window.scrollX;
    const previousPageY = window.scrollY;
    const baseHandler = autoSaveHandler();
    let panelElement = null;
    let columns = null;
    let changes = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments' && (options.method ?? 'GET') === 'GET') {
            return {
                status: 200,
                body: {comments: [
                    taskComment(),
                    taskComment({id: 202, canEdit: false, canDelete: false, decision: simpleDecision()}),
                ]},
            };
        }
        return baseHandler(url, options);
    }, {
        onChanged: () => {
            changes++;
            panelElement.scrollTop = 0;
            columns.scrollLeft = 0;
            panelElement.querySelector('.project-task-close').focus();
            window.scrollTo(0, 0);
            return Promise.resolve();
        },
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const fixture = document.getElementById('test-fixture');
        const tall = document.createElement('div');
        tall.style.height = '2000px';
        fixture.prepend(tall);
        const layout = document.createElement('div');
        layout.className = 'project-board-layout';
        columns = document.createElement('div');
        columns.className = 'project-board-columns';
        columns.style.display = 'block';
        columns.style.width = '100px';
        columns.style.maxWidth = '100px';
        columns.style.overflowX = 'auto';
        const wide = document.createElement('div');
        wide.style.width = '2000px';
        wide.style.height = '1px';
        columns.append(wide);
        layout.append(columns, panel.element);
        fixture.append(layout);
        panelElement = panel.element;
        panelElement.style.maxHeight = '160px';
        panelElement.style.overflowY = 'auto';

        const commentSection = panelElement.querySelector('.project-task-comment-section');
        const projectsSection = panelElement.querySelector('.project-task-projects');
        const dependenciesSection = panelElement.querySelector('.project-task-dependency-section');
        const dependencyBadge = dependenciesSection.querySelector('.project-task-dependency-state');
        const commentInput = commentSection.querySelector('.project-task-comment-form textarea[name="body"]');
        commentInput.value = 'Unsent comment body';
        const decisionToggle = commentSection.querySelector('.project-task-decision-toggle');
        decisionToggle.checked = true;
        decisionToggle.dispatchEvent(new Event('change', {bubbles: true}));
        const optionsType = commentSection.querySelector('#project-task-comment-decision-options');
        optionsType.checked = true;
        optionsType.dispatchEvent(new Event('change', {bubbles: true}));
        const optionLabel = commentSection.querySelector('.project-task-decision-option-label');
        const optionText = commentSection.querySelector('.project-task-decision-option-text');
        optionLabel.value = 'Draft label';
        optionText.value = 'Draft option text';

        panelElement.querySelector('.project-task-comment[data-comment-id="201"] .project-task-comment-edit').click();
        const editInput = panelElement.querySelector('.project-task-comment-edit-body');
        editInput.value = 'Unsent comment edit';
        const customReveal = panelElement.querySelector(
            '.project-task-comment[data-comment-id="202"] .project-task-decision-custom-choose',
        );
        customReveal.click();
        const customInput = panelElement.querySelector(
            '.project-task-comment[data-comment-id="202"] .project-task-decision-custom-input',
        );
        customInput.value = 'Unsent custom decision';
        clock.advance(5000);
        assertEqual(patchCalls(fetchMock).length, 0,
            'comment and decision composers must never trigger content auto-save');
        assertEqual(changes, 0);

        const form = panelElement.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        inputValue(title, 'Focus and scroll draft');
        title.focus();
        title.setSelectionRange(1, 5);
        panelElement.scrollTop = 90;
        columns.scrollLeft = 140;
        window.scrollTo(0, 120);
        const expectedPanelScroll = panelElement.scrollTop;
        const expectedBoardScroll = columns.scrollLeft;
        const expectedPageY = window.scrollY;
        assertTrue(expectedPanelScroll > 0, 'the panel should have a real vertical scroll position');
        assertTrue(expectedBoardScroll > 0, 'the board should have a real horizontal scroll position');
        assertTrue(expectedPageY > 0, 'the page should have a real vertical scroll position');
        const commentGets = commentCalls(fetchMock, 'GET').length;

        clock.advance(5000);
        await settle();

        assertEqual(changes, 1);
        assertTrue(panelElement.querySelector('.project-task-edit-form') === form,
            'content success should not rebuild the edit form');
        assertTrue(panelElement.querySelector('.project-task-comment-section') === commentSection,
            'content success should not rebuild the comments section');
        assertTrue(panelElement.querySelector('.project-task-projects') === projectsSection,
            'content success should not rebuild the Projects table');
        assertTrue(panelElement.querySelector('.project-task-dependency-section') === dependenciesSection,
            'content success should not rebuild the Dependencies table');
        assertTrue(dependenciesSection.querySelector('.project-task-dependency-state') === dependencyBadge,
            'content auto-save should not rerender the related-state badge');
        assertEqual(dependencyBadge.textContent, 'WIP');
        assertEqual(commentCalls(fetchMock, 'GET').length, commentGets,
            'content success should not reload comments');
        assertEqual(commentInput.value, 'Unsent comment body');
        assertEqual(editInput.value, 'Unsent comment edit');
        assertEqual(decisionToggle.checked, true);
        assertEqual(optionsType.checked, true);
        assertEqual(optionLabel.value, 'Draft label');
        assertEqual(optionText.value, 'Draft option text');
        assertEqual(customInput.value, 'Unsent custom decision');
        assertEqual(document.activeElement, title, 'content success and board refresh should restore focus');
        assertEqual(title.selectionStart, 1);
        assertEqual(title.selectionEnd, 5);
        assertEqual(panelElement.scrollTop, expectedPanelScroll);
        assertEqual(columns.scrollLeft, expectedBoardScroll);
        assertEqual(window.scrollY, expectedPageY);
    } finally {
        restore();
        window.scrollTo(previousPageX, previousPageY);
    }
}

export async function testMembershipRefreshRestoresFocusScrollAndCommentDrafts() {
    const clock = fakeClock();
    const contentResponse = deferred();
    let contentBody = null;
    let detail = taskDetail();
    let commentGets = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            commentGets++;
            return {status: 200, body: {comments: [taskComment()]}};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            contentBody = JSON.parse(options.body);
            return contentResponse.promise;
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            detail.projects.push(taskProject({
                projectId: 2,
                projectName: 'Beta',
                slug: 'beta',
                projectIdValue: 'BET-101',
                stateId: 21,
                stateName: 'TODO',
                stateKind: 'todo',
                position: 2,
                states: [{id: 21, name: 'TODO', kind: 'todo', position: 2}],
            }));
            detail.availableFields.push({
                id: 31,
                projectId: 2,
                name: 'Beta note',
                fieldType: 'text',
                options: [],
                required: false,
                position: 5,
            });
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        panel.element.style.maxHeight = '160px';
        panel.element.style.overflowY = 'auto';
        const projectForm = openProjectForm(panel);
        const oldForm = panel.element.querySelector('.project-task-edit-form');
        const oldTitle = contentQuery(oldForm, 'input[name="title"]');
        inputValue(oldTitle, 'Action draft');
        oldTitle.focus();
        oldTitle.setSelectionRange(2, 6);
        const commentInput = panel.element.querySelector('.project-task-comment-form textarea[name="body"]');
        commentInput.value = 'Comment draft across membership refresh';
        panel.element.scrollTop = 80;
        const expectedScroll = panel.element.scrollTop;
        assertTrue(expectedScroll > 0);

        projectForm.querySelector('input[name="projectId"]').value = '2';
        projectForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();

        assertEqual(patchCalls(fetchMock).length, 1,
            'membership mutation should flush content before its own POST');
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101/projects', 'POST').length, 0,
            'the membership POST must wait for the deferred content PATCH');
        detail = successfulPatch(contentBody).body;
        contentResponse.resolve({status: 200, body: detail});
        await settle();
        const patchIndex = fetchMock.calls.findIndex((call) => call.options.method === 'PATCH');
        const postIndex = fetchMock.calls.findIndex((call) => (
            new URL(call.url, 'http://localhost').pathname === '/api/projects/tasks/101/projects'
            && call.options.method === 'POST'
        ));
        assertTrue(postIndex > patchIndex && patchIndex >= 0,
            'the content PATCH should complete before the membership POST');
        const newForm = panel.element.querySelector('.project-task-edit-form');
        const newTitle = contentQuery(newForm, 'input[name="title"]');
        assertTrue(newForm !== oldForm, 'the membership refresh may rebuild action-owned sections');
        assertEqual(newTitle.value, 'Action draft');
        assertEqual(document.activeElement, newTitle,
            'the rebuilt form should restore focus to the equivalent control');
        assertEqual(newTitle.selectionStart, 2);
        assertEqual(newTitle.selectionEnd, 6);
        assertEqual(panel.element.scrollTop, expectedScroll);
        assertEqual(commentInput.value, 'Comment draft across membership refresh');
        assertEqual(commentGets, 1, 'membership refresh should not reload comments');
        assertTrue(panel.element.querySelector('[data-field-id="31"]') !== null);
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Task added to project.');

        const dependencyForm = openDependencyDraft(panel);
        const dependencyInput = dependencyForm.querySelector('input[name="taskId"]');
        dependencyInput.focus();
        dependencyInput.value = '103';
        await submitForm(dependencyForm);
        const restoredAdd = panel.element.querySelector('.project-task-dependency-add');
        assertEqual(document.activeElement, restoredAdd,
            'a successful draft refresh should move focus to its add button');
        assertEqual(commentInput.value, 'Comment draft across membership refresh');
        assertEqual(commentGets, 1);
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Dependency added.');
    } finally {
        contentResponse.resolve({status: 500});
        restore();
    }
}

export async function testFocusedNonTextControlsSaveWithoutSelectionErrors() {
    const clock = fakeClock();
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler(), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = panel.element.querySelector('.project-task-edit-form');
        const cases = [
            [form.querySelector('[data-field-id="24"] select'), 'feature'],
            [form.querySelector('[data-field-id="25"] input'), false],
            [form.querySelector('[data-field-id="23"] input'), '2027-02-03'],
            [form.querySelector('input[name="priority"]'), '4'],
            [form.querySelector('[data-field-id="22"] input'), '9'],
        ];
        for (const [index, [control, value]] of cases.entries()) {
            control.focus();
            changeValue(control, value);
            await settle();
            assertEqual(patchCalls(fetchMock).length, index + 1);
            assertEqual(document.activeElement, control,
                `${control.type} should retain focus after its successful PATCH`);
            assertEqual(panel.element.querySelector('.form-message').hidden, true,
                `${control.type} must not turn callback selection into a save error`);
        }
    } finally {
        restore();
    }
}

export async function testDelayedRefreshCannotRestoreStaleFocusCaretOrScroll() {
    const clock = fakeClock();
    const refresh = deferred();
    const {panel, restore} = await mountPanel(autoSaveHandler(), {
        onChanged: () => refresh.promise,
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        panel.element.style.maxHeight = '160px';
        panel.element.style.overflowY = 'auto';
        const form = panel.element.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        inputValue(title, 'First saved value');
        title.focus();
        title.setSelectionRange(0, 5);
        panel.element.scrollTop = 20;
        await submitForm(form);

        const description = contentQuery(form, 'textarea[name="description"]');
        inputValue(description, 'Newer draft while refresh is pending');
        description.focus();
        description.setSelectionRange(3, 8);
        panel.element.scrollTop = 75;
        const expectedScroll = panel.element.scrollTop;
        refresh.resolve();
        await settle();

        assertEqual(description.value, 'Newer draft while refresh is pending');
        assertEqual(document.activeElement, description,
            'a late refresh must not move focus back to the old control');
        assertEqual(description.selectionStart, 3);
        assertEqual(description.selectionEnd, 8);
        assertEqual(panel.element.scrollTop, expectedScroll,
            'a late refresh must not restore an older scroll position');
    } finally {
        refresh.resolve();
        restore();
    }
}

export async function testFallbackDetailGetFlushesAndRecapturesNewerEdits() {
    const clock = fakeClock();
    const detailResponse = deferred();
    let taskGets = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return successfulPatch(JSON.parse(options.body));
        }
        if (path === '/api/projects/tasks/101') {
            taskGets++;
            return taskGets === 1
                ? {status: 200, body: taskDetail()}
                : detailResponse.promise;
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const commentInput = panel.element.querySelector('.project-task-comment-form textarea');
        commentInput.value = 'Comment draft during fallback GET';
        const dependencyForm = openDependencyDraft(panel);
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        dependencyForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(taskGets, 2, 'the non-detail action response should fall back to a detail GET');

        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'Newer edit during fallback GET');
        const stale = taskDetail({revision: 1});
        stale.title = 'Stale action response';
        detailResponse.resolve({status: 200, body: stale});
        await settle();

        assertEqual(patchCalls(fetchMock).length, 1,
            'the fallback response should flush edits made during its GET');
        assertEqual(JSON.parse(patchCalls(fetchMock)[0].options.body).title,
            'Newer edit during fallback GET');
        assertEqual(panel.element.querySelector('input[name="title"]').value,
            'Newer edit during fallback GET',
            'the stale GET must not replace the newer draft');
        assertEqual(commentInput.value, 'Comment draft during fallback GET');

        inputValue(title, 'Next revision');
        await submitForm(panel.element.querySelector('.project-task-edit-form'));
        assertEqual(JSON.parse(patchCalls(fetchMock)[1].options.body).revision, 2,
            'the recaptured form should retain the content-save revision');
    } finally {
        detailResponse.resolve({status: 500});
        restore();
    }
}

export async function testLoadLatestDoesNotDiscardEditsMadeDuringItsGet() {
    const clock = fakeClock();
    const latestResponse = deferred();
    let taskGets = 0;
    const latest = taskDetail({revision: 5});
    latest.title = 'Remote latest title';
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return {status: 409};
        }
        if (path === '/api/projects/tasks/101') {
            taskGets++;
            if (taskGets === 1) {
                return {status: 200, body: taskDetail()};
            }
            return taskGets === 2 ? latestResponse.promise : {status: 200, body: latest};
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = panel.element.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        inputValue(title, 'Original conflict draft');
        await submitForm(form);
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, false);

        panel.element.querySelector('.project-task-conflict-load').click();
        panel.element.querySelector('.project-task-conflict-discard').click();
        await settle();
        assertEqual(taskGets, 2);
        inputValue(title, 'Newer edit after discard confirmation');
        latestResponse.resolve({status: 200, body: latest});
        await settle();

        assertTrue(panel.element.querySelector('.project-task-edit-form') === form,
            'a newer edit should prevent the pending Load latest render');
        assertEqual(title.value, 'Newer edit after discard confirmation');
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, false,
            'the user should be asked to confirm Load latest again');
        assertEqual(patchCalls(fetchMock).length, 1,
            'loading latest must not trigger a content PATCH');

        panel.element.querySelector('.project-task-conflict-load').click();
        panel.element.querySelector('.project-task-conflict-discard').click();
        await settle();
        const latestForm = panel.element.querySelector('.project-task-edit-form');
        assertTrue(latestForm !== form, 'a fresh confirmation may load the latest detail');
        assertEqual(contentQuery(latestForm, 'input[name="title"]').value, 'Remote latest title');
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, true);
    } finally {
        latestResponse.resolve({status: 500});
        restore();
    }
}

export async function testImmediateEditsAndExplicitFlushQueueExactlyOneTrailingSnapshot() {
    const clock = fakeClock();
    const firstResponse = deferred();
    const secondResponse = deferred();
    const bodies = [];
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler((body) => {
        bodies.push(body);
        if (bodies.length === 1) {
            return firstResponse.promise;
        }
        if (bodies.length === 2) {
            return secondResponse.promise;
        }
        return successfulPatch(body);
    }), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = panel.element.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        inputValue(title, 'First');
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(patchCalls(fetchMock).length, 1);

        inputValue(title, 'Second');
        changeValue(form.querySelector('[data-field-id="24"] select'), 'feature');
        const flushing = panel.flush();
        assertEqual(patchCalls(fetchMock).length, 1,
            'immediate edits during flight must not start a concurrent PATCH');
        firstResponse.resolve(successfulPatch(bodies[0]));
        await settle();
        assertEqual(patchCalls(fetchMock).length, 2);
        assertEqual(bodies[1].revision, 2);
        assertEqual(bodies[1].title, 'Second');

        inputValue(title, 'Third');
        secondResponse.resolve(successfulPatch(bodies[1]));
        await settle();
        assertEqual(patchCalls(fetchMock).length, 3,
            'an explicit flush should release one latest trailing snapshot');
        assertEqual(bodies[2].revision, 3);
        assertEqual(bodies[2].title, 'Third');
        assertEqual(await flushing, true);
        assertEqual(patchCalls(fetchMock).length, 3);
        assertDeepEqual(bodies.map((body) => body.revision), [1, 2, 3]);
        assertEqual(clock.pending, 0);
    } finally {
        firstResponse.resolve(successfulPatch(bodies[0] ?? {revision: 1}));
        secondResponse.resolve(successfulPatch(bodies[1] ?? {revision: 2}));
        restore();
    }
}

export async function testCleanActionResponseAdvancesFormAndRevisionTogether() {
    const actionResponse = deferred();
    const initial = taskDetail({revision: 1});
    initial.title = 'Local';
    const remote = taskDetail({revision: 2});
    remote.title = 'Remote';
    let detail = initial;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            detail = remote;
            return actionResponse.promise;
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            return successfulPatch(JSON.parse(options.body));
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const commentInput = panel.element.querySelector('.project-task-comment-form textarea');
        commentInput.value = 'Keep this composer';
        const dependencyForm = openDependencyDraft(panel);
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        dependencyForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        actionResponse.resolve({status: 200, body: remote});
        await settle();

        const title = panel.element.querySelector('input[name="title"]');
        assertEqual(title.value, 'Remote',
            'a clean form must render the newer content with its newer revision');
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, true);
        assertEqual(commentInput.value, 'Keep this composer');
        assertEqual(taskCalls(fetchMock).filter((call) => call.options.method === 'GET').length, 1,
            'a current-task action response should not cause a redundant GET');

        inputValue(title, 'Edit after seeing Remote');
        await submitForm(panel.element.querySelector('.project-task-edit-form'));
        const patch = patchCalls(fetchMock)[0];
        assertEqual(JSON.parse(patch.options.body).revision, 2,
            'the next edit must use the revision whose content is visible');
        assertEqual(JSON.parse(patch.options.body).title, 'Edit after seeing Remote');
    } finally {
        actionResponse.resolve({status: 500});
        restore();
    }
}

export async function testActionResponseDoesNotRenderAfterFailedPostActionFlush() {
    const clock = fakeClock();
    const actionResponse = deferred();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            return actionResponse.promise;
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: taskDetail()};
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = panel.element.querySelector('.project-task-edit-form');
        const dependencyForm = openDependencyDraft(panel);
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        dependencyForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        const title = contentQuery(form, 'input[name="title"]');
        const invalidTitle = 'x'.repeat(VALIDATION_CONTRACT.limits.taskTitleMax + 1);
        inputValue(title, invalidTitle);
        actionResponse.resolve({status: 200, body: taskDetail()});
        await settle();

        assertTrue(panel.element.querySelector('.project-task-edit-form') === form,
            'a failed post-action flush must not rebuild the form');
        assertEqual(title.value, invalidTitle);
        const error = title.closest('.field').querySelector('.field-error');
        assertEqual(error.hidden, false, 'the validation feedback must remain visible');
        assertEqual(error.textContent, `Title must be at most ${VALIDATION_CONTRACT.limits.taskTitleMax} characters.`);
        assertEqual(patchCalls(fetchMock).length, 0, 'invalid input must not send a PATCH');
    } finally {
        actionResponse.resolve({status: 500});
        restore();
    }
}

export async function testFlushDuringKeepaliveWaitsInsteadOfDuplicatingRevision() {
    const clock = fakeClock();
    const eventTarget = new EventTarget();
    const keepaliveResponse = deferred();
    const {panel, fetchMock, restore} = await mountPanel(autoSaveHandler(() => keepaliveResponse.promise), {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget,
        },
    });
    try {
        inputValue(panel.element.querySelector('input[name="title"]'), 'Unload draft');
        eventTarget.dispatchEvent(new Event('pagehide'));
        assertEqual(patchCalls(fetchMock).length, 1);
        assertEqual(patchCalls(fetchMock)[0].options.keepalive, true);

        let settled = false;
        const flushing = panel.flush().then((result) => {
            settled = true;
            return result;
        });
        await settle();
        assertEqual(settled, false, 'flush should wait for the keepalive request');
        assertEqual(patchCalls(fetchMock).length, 1,
            'flush must not issue an ordinary duplicate while keepalive is pending');

        keepaliveResponse.resolve(successfulPatch(JSON.parse(patchCalls(fetchMock)[0].options.body)));
        assertEqual(await flushing, true);
        assertEqual(patchCalls(fetchMock).length, 1);
    } finally {
        keepaliveResponse.resolve(successfulPatch({revision: 1}));
        restore();
    }
}

export async function testFlushWaitsForPendingDeleteInsteadOfSpinning() {
    const clock = fakeClock();
    const deleteResponse = deferred();
    const baseHandler = autoSaveHandler();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return baseHandler(url, options);
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        inputValue(panel.element.querySelector('input[name="title"]'), 'Dirty before DELETE');
        const dialog = openConfirmDialog(panel.element.querySelector('.project-task-delete'));
        await confirmOpenDialog(dialog);
        let settled = false;
        const flushing = panel.flush().then((result) => {
            settled = true;
            return result;
        });
        await settle();
        assertEqual(settled, false, 'flush should yield while DELETE is pending');
        assertEqual(patchCalls(fetchMock).length, 0);

        deleteResponse.resolve({status: 500});
        assertEqual(await flushing, true, 'a failed DELETE should release the flush to save the draft');
        assertEqual(patchCalls(fetchMock).length, 1);
        assertEqual(JSON.parse(patchCalls(fetchMock)[0].options.body).title, 'Dirty before DELETE');
        assertTrue(panel.element.isConnected);
    } finally {
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testEditsDuringFailedDeleteAreWarnableAndFlushed() {
    const clock = fakeClock();
    const eventTarget = new EventTarget();
    const deleteResponse = deferred();
    const baseHandler = autoSaveHandler();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return baseHandler(url, options);
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget,
        },
    });
    try {
        const dialog = openConfirmDialog(panel.element.querySelector('.project-task-delete'));
        await confirmOpenDialog(dialog);
        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'Typed during DELETE');
        assertEqual(clock.pending, 0, 'DELETE pending should not start a content timer');
        const unload = new Event('beforeunload', {cancelable: true});
        eventTarget.dispatchEvent(unload);
        assertEqual(unload.defaultPrevented, true,
            'edits made during DELETE must participate in unload warning');

        deleteResponse.resolve({status: 500});
        await settle();
        assertEqual(await panel.close(), true, 'close should flush the tracked edit after DELETE fails');
        assertEqual(patchCalls(fetchMock).length, 1);
        assertEqual(JSON.parse(patchCalls(fetchMock)[0].options.body).title, 'Typed during DELETE');
        assertEqual(JSON.parse(patchCalls(fetchMock)[0].options.body).revision, 1);
        assertEqual(panel.element.isConnected, false);
    } finally {
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testFailedDeletePreservesCompletedInflightPatchRevision() {
    const clock = fakeClock();
    const patchResponse = deferred();
    const deleteResponse = deferred();
    const bodies = [];
    let rejectConsumedRetry = true;
    const baseHandler = autoSaveHandler();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            bodies.push(body);
            if (bodies.length === 1) {
                return patchResponse.promise;
            }
            return rejectConsumedRetry ? {status: 409} : successfulPatch(body);
        }
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return baseHandler(url, options);
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = panel.element.querySelector('.project-task-edit-form');
        const title = contentQuery(form, 'input[name="title"]');
        inputValue(title, 'Saved before DELETE');
        await submitForm(form);
        assertEqual(bodies.length, 1);
        assertEqual(bodies[0].revision, 1);

        const dialog = openConfirmDialog(panel.element.querySelector('.project-task-delete'));
        await confirmOpenDialog(dialog);
        assertEqual(pathCalls(fetchMock, '/api/projects/tasks/101', 'DELETE').length, 1);

        patchResponse.resolve(successfulPatch(bodies[0]));
        await settle();
        assertEqual(bodies.length, 1, 'DELETE must not release a trailing PATCH while it is pending');
        deleteResponse.resolve({status: 500});
        await settle();

        assertEqual(await panel.flush(), true,
            'a clean completed PATCH must not be retried with its consumed revision');
        assertEqual(bodies.length, 1);
        assertTrue(panel.element.querySelector('.project-task-conflict').hidden,
            'the panel must not manufacture a conflict after its own successful PATCH');

        rejectConsumedRetry = false;
        inputValue(title, 'Edit after failed DELETE');
        await submitForm(form);
        assertEqual(bodies.length, 2);
        assertEqual(bodies[1].revision, 2,
            'the next edit must chain from the completed PATCH revision');
        assertEqual(bodies[1].title, 'Edit after failed DELETE');
        assertEqual(await panel.flush(), true);
        assertDeepEqual(bodies.map((body) => body.revision), [1, 2]);
    } finally {
        patchResponse.resolve(successfulPatch(bodies[0] ?? {revision: 1}));
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testFailedDeleteReconcilesKeepaliveRevisionWithoutDuplicate() {
    const clock = fakeClock();
    const eventTarget = new EventTarget();
    const patchResponse = deferred();
    const deleteResponse = deferred();
    const bodies = [];
    const requestOptions = [];
    const baseHandler = autoSaveHandler();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            const body = JSON.parse(options.body);
            bodies.push(body);
            requestOptions.push(options);
            if (bodies.length === 1) {
                return patchResponse.promise;
            }
            return body.revision === 1 ? {status: 409} : successfulPatch(body);
        }
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return baseHandler(url, options);
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget,
        },
    });
    try {
        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'Keepalive before DELETE');
        eventTarget.dispatchEvent(new Event('pagehide'));
        assertEqual(bodies.length, 1);
        assertEqual(bodies[0].revision, 1);
        assertEqual(requestOptions[0].keepalive, true);

        const dialog = openConfirmDialog(panel.element.querySelector('.project-task-delete'));
        await confirmOpenDialog(dialog);
        inputValue(title, 'Typed during pending DELETE');
        assertEqual(clock.pending, 0, 'DELETE pending should not start a content timer');

        patchResponse.resolve(successfulPatch(bodies[0]));
        await settle();
        assertEqual(bodies.length, 1,
            'the completed keepalive must not be duplicated while DELETE is pending');
        deleteResponse.resolve({status: 500});
        await settle();

        assertEqual(await panel.flush(), true);
        assertEqual(bodies.length, 2);
        assertDeepEqual(bodies.map((body) => body.revision), [1, 2],
            'the trailing save must use the keepalive returned revision');
        assertEqual(bodies[1].title, 'Typed during pending DELETE');
        assertEqual(requestOptions[1].keepalive, undefined);
        assertTrue(panel.element.querySelector('.project-task-conflict').hidden);
    } finally {
        patchResponse.resolve(successfulPatch(bodies[0] ?? {revision: 1}));
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testFlushSucceedsWhenSuccessfulDeleteTearsDownPanel() {
    const deleteResponse = deferred();
    const baseHandler = autoSaveHandler();
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return baseHandler(url, options);
    }, {
        panelOptions: {eventTarget: new EventTarget()},
    });
    try {
        const dialog = openConfirmDialog(panel.element.querySelector('.project-task-delete'));
        await confirmOpenDialog(dialog);
        let settled = false;
        const flushing = panel.flush().then((result) => {
            settled = true;
            return result;
        });
        await settle();
        assertEqual(settled, false, 'the flush should wait for the pending DELETE');

        deleteResponse.resolve({status: 204});
        assertEqual(await flushing, true,
            'successful DELETE teardown leaves no content that could block a newer navigation');
        assertEqual(panel.element.isConnected, false);
    } finally {
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testSuccessfulDeleteDoesNotApprovePendingMutationFlush() {
    const deleteResponse = deferred();
    const baseHandler = autoSaveHandler();
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'DELETE') {
            return deleteResponse.promise;
        }
        return baseHandler(url, options);
    }, {
        panelOptions: {eventTarget: new EventTarget()},
    });
    try {
        const dialog = openConfirmDialog(panel.element.querySelector('.project-task-delete'));
        await confirmOpenDialog(dialog);
        const navigationFlush = panel.flush();
        const mutationFlush = panel.flushForMutation();
        await settle();

        deleteResponse.resolve({status: 204});
        assertEqual(await navigationFlush, true,
            'the ordinary flush remains available to a newer navigation');
        assertEqual(await mutationFlush, false,
            'successful DELETE teardown must not approve an older content mutation');
    } finally {
        deleteResponse.resolve({status: 500});
        restore();
    }
}

export async function testMultipleMembershipsHaveAccessibleRemoveColumns() {
    const {panel, restore} = await mountPanel(() => ({
        status: 200,
        body: withSecondMembership(taskDetail()),
    }));
    try {
        const rows = [...panel.element.querySelectorAll('.project-task-membership')];
        assertEqual(rows.length, 2);
        for (const row of rows) {
            assertEqual(row.children.length, 4);
            assertDeepEqual(
                [...row.children].map((cell) => cell.className),
                [
                    'project-task-membership-header',
                    'project-task-project-id-cell',
                    'project-task-state-controls',
                    'project-task-membership-actions project-task-remove-column',
                ],
                'the conditional remove action should follow name, Project ID, and state',
            );
            const remove = row.querySelector('.project-task-project-remove');
            assertTrue(remove !== null);
            assertEqual(remove.textContent, '−');
            assertTrue(remove.getAttribute('aria-label').startsWith('Remove from project '));
            assertEqual(remove.type, 'button');
        }
        assertEqual(panel.element.querySelector('.project-task-state-button'), null);
        assertEqual(
            getComputedStyle(panel.element.querySelector('.project-task-dependency-add')).color,
            variableColor('--color-success'),
            'the dependency plus should remain green after the shared button styles',
        );
        assertEqual(
            getComputedStyle(rows[0].querySelector('.project-task-project-remove')).color,
            variableColor('--color-danger'),
            'membership minus controls should remain red after the shared button styles',
        );
    } finally {
        restore();
    }
}

export async function testBlocksSuggestionUsesInverseEndpointPendingStateAndCurrentRefresh() {
    const clock = fakeClock();
    const mutation = deferred();
    let detail = taskDetail();
    let gets = 0;
    const posts = [];
    const selectedResponse = taskDetail();
    selectedResponse.id = 103;
    selectedResponse.title = 'Selected task response must not replace the panel';
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/suggest') {
            return {
                status: 200,
                body: {tasks: [{
                    id: 103,
                    title: 'New blocked task',
                    projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-103'}],
                }]},
            };
        }
        if (path === '/api/projects/tasks/103/dependencies' && options.method === 'POST') {
            posts.push({path, body: JSON.parse(options.body)});
            detail = taskDetail({
                dependents: [taskRelatedTask({
                    id: 103,
                    title: 'New blocked task',
                    projects: [taskProject({
                        projectId: 1,
                        projectName: 'Alpha',
                        slug: 'alpha',
                        projectIdValue: 'ALP-103',
                        stateId: 15,
                        stateName: 'Done',
                        stateKind: 'done',
                        position: 5,
                    })],
                })],
            });
            return mutation.promise;
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = openDependencyDraft(panel);
        const row = form.closest('tr');
        assertDraftStatePlaceholder(row);
        changeValue(row.querySelector('.project-task-dependency-relation-select'), 'blocks');
        assertDraftStatePlaceholder(row);
        const input = form.querySelector('input[name="taskId"]');
        inputValue(input, 'new');
        clock.advance(250);
        await settle();
        const suggestion = form.querySelector('[data-suggestion-id="103"]');
        assertTrue(suggestion !== null);
        suggestion.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, button: 0}));
        await settle();

        assertEqual(posts.length, 1);
        assertDeepEqual(posts[0], {path: '/api/projects/tasks/103/dependencies', body: {dependsOnTaskId: 101}});
        assertEqual(row.getAttribute('aria-busy'), 'true');
        assertTrue(input.disabled);
        assertTrue(row.querySelector('.project-task-dependency-relation-select').disabled);
        assertTrue(row.querySelector('.project-task-dependency-cancel').disabled);
        assertEqual(row.querySelector('.project-task-dependency-submit'), null);
        assertEqual(row.querySelector('.project-task-dependency-draft-project').textContent, '🏷️ ALP-103');
        assertDraftStatePlaceholder(row);
        assertEqual(gets, 1, 'a suggestion-selected pending draft must not fetch state');

        mutation.resolve({status: 200, body: selectedResponse});
        await settle();
        assertEqual(gets, 2, 'Blocks must refresh the current task rather than apply the selected response');
        assertEqual(panel.element.querySelector('input[name="title"]').value, 'Ship the board');
        const addedRow = panel.element.querySelector('.project-task-dependent[data-task-id="103"]');
        assertTrue(addedRow !== null);
        assertDependencyStateBadge(addedRow, 'Done', 'Blocked task state for ALP-103: Done');
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null);
        assertEqual(gets, 2, 'Blocks success needs only its established current-task refresh');
    } finally {
        mutation.resolve({status: 500});
        restore();
    }
}

export async function testBlockedTaskRemovalUsesInversePayloadAndConfirmation() {
    let detail = taskDetail({
        dependents: [taskRelatedTask({
            id: 103,
            title: 'Blocked task',
            projects: [taskProject({
                projectId: 1,
                projectName: 'Alpha',
                slug: 'alpha',
                projectIdValue: 'ALP-103',
            })],
        })],
    });
    let gets = 0;
    const posts = [];
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/103/dependencies/remove' && options.method === 'POST') {
            posts.push({path, body: JSON.parse(options.body)});
            detail = taskDetail({dependents: []});
            const selectedResponse = taskDetail();
            selectedResponse.id = 103;
            return {status: 200, body: selectedResponse};
        }
        return {status: 204};
    });
    try {
        const remove = panel.element.querySelector(
            '.project-task-dependent[data-task-id="103"] .project-task-dependency-remove',
        );
        let dialog = openConfirmDialog(remove);
        assertConfirmDialog(
            dialog,
            ['Blocked task', 'ALP-103', 'Ship the board'],
            'Remove blocked task',
            'Keep blocked task',
        );
        await dismissOpenDialog(dialog, 'cancel');
        assertEqual(posts.length, 0);

        dialog = openConfirmDialog(remove);
        await confirmOpenDialog(dialog);
        assertDeepEqual(posts, [{
            path: '/api/projects/tasks/103/dependencies/remove',
            body: {dependsOnTaskId: 101},
        }]);
        assertEqual(gets, 2);
        assertEqual(panel.element.querySelector('.project-task-dependent[data-task-id="103"]'), null);
    } finally {
        restore();
    }
}

export async function testDependencyRawIdErrorKeepsDraftAndDoesNotRefresh() {
    let gets = 0;
    const posts = [];
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            posts.push(JSON.parse(options.body));
            return {status: 409};
        }
        return {status: 204};
    });
    try {
        const form = openDependencyDraft(panel);
        assertDraftStatePlaceholder(form.closest('tr'));
        assertEqual(form.querySelector('.project-task-dependency-submit'), null,
            'the raw-ID flow must not depend on an Add dependency button');
        const input = form.querySelector('input[name="taskId"]');
        input.value = '00103';
        keyDown(input, 'Enter');
        await settle();
        assertDeepEqual(posts, [{dependsOnTaskId: 103}]);
        assertEqual(gets, 1, 'an error must not refresh the task');
        assertTrue(form.isConnected, 'the unsaved row must remain after an error');
        assertEqual(input.value, '00103');
        assertTrue(!input.disabled);
        assertTrue(!form.closest('tr').querySelector('.project-task-dependency-relation-select').disabled);
        assertDraftStatePlaceholder(form.closest('tr'));
        assertEqual(panel.element.querySelector('.form-message').textContent, 'That dependency already exists.');

        inputValue(input, 'not-a-number');
        keyDown(input, 'Enter');
        await settle();
        assertEqual(posts.length, 1, 'invalid raw input must not send another mutation');
        assertDraftStatePlaceholder(form.closest('tr'));
        assertEqual(gets, 1, 'raw and failed drafts must not issue a related-task detail GET');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Enter a valid task ID.');
    } finally {
        restore();
    }
}

export async function testDependencyMutationFlushesContentBeforePost() {
    const contentResponse = deferred();
    let detail = taskDetail();
    let patchBody = null;
    let posts = 0;
    let gets = 0;
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            gets++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            patchBody = JSON.parse(options.body);
            return contentResponse.promise;
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            posts++;
            detail.dependencies.push({
                id: 103,
                title: 'New blocker',
                projects: [taskProject({projectId: 1, projectName: 'Alpha', slug: 'alpha', projectIdValue: 'ALP-103'})],
            });
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const title = panel.element.querySelector('input[name="title"]');
        inputValue(title, 'Flush before dependency');
        const form = openDependencyDraft(panel);
        form.querySelector('input[name="taskId"]').value = '103';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(patchCalls(fetchMock).length, 1);
        assertEqual(posts, 0, 'the dependency POST must wait for the content PATCH');

        detail = successfulPatch(patchBody).body;
        contentResponse.resolve({status: 200, body: detail});
        await settle();
        assertEqual(posts, 1);
        assertEqual(gets, 1);
        assertEqual(patchBody.title, 'Flush before dependency');
        assertTrue(panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null);
    } finally {
        contentResponse.resolve({status: 500});
        restore();
    }
}

export async function testUnrelatedRefreshPreservesDependencyDraftAndCommentComposer() {
    let detail = taskDetail();
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            detail = withSecondMembership(taskDetail());
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        const dependencyForm = openDependencyDraft(panel);
        const projectForm = openProjectForm(panel);
        const row = dependencyForm.closest('tr');
        changeValue(row.querySelector('.project-task-dependency-relation-select'), 'blocks');
        const dependencyInput = dependencyForm.querySelector('input[name="taskId"]');
        inputValue(dependencyInput, 'draft query');
        dependencyInput.focus();
        const commentInput = panel.element.querySelector('.project-task-comment-form textarea');
        commentInput.value = 'Keep comment draft';

        projectForm.querySelector('input[name="projectId"]').value = '2';
        await submitForm(projectForm);

        const restoredRow = panel.element.querySelector('.project-task-dependency-draft');
        assertTrue(restoredRow !== null);
        assertEqual(panel.element.querySelectorAll('.project-task-dependency-draft').length, 1);
        assertEqual(restoredRow.querySelector('.project-task-dependency-relation-select').value, 'blocks');
        assertEqual(restoredRow.querySelector('input[name="taskId"]').value, 'draft query');
        assertEqual(commentInput.value, 'Keep comment draft');
        assertEqual(document.activeElement, restoredRow.querySelector('input[name="taskId"]'));
    } finally {
        restore();
    }
}

export async function testActionDetailRefreshUpdatesStateBadgeAndPreservesDraftFocusScrollComments() {
    let detail = taskDetail();
    let detailGets = 0;
    let commentGets = 0;
    let projectPosts = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            detailGets++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/comments') {
            commentGets++;
            return {status: 200, body: {comments: [taskComment()]}};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            projectPosts++;
            detail = withSecondMembership(taskDetail());
            detail.dependencies[0].projects[0].stateId = 15;
            detail.dependencies[0].projects[0].stateName = 'Done';
            detail.dependencies[0].projects[0].stateKind = 'done';
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        panel.element.style.maxHeight = '160px';
        panel.element.style.overflowY = 'auto';
        assertDependencyStateBadge(
            panel.element.querySelector('.project-task-dependency[data-task-id="102"]'),
            'WIP',
            'Dependency state for ALP-2: WIP',
        );

        const dependencyForm = openDependencyDraft(panel);
        const dependencyRow = dependencyForm.closest('tr');
        changeValue(dependencyRow.querySelector('.project-task-dependency-relation-select'), 'blocks');
        const dependencyInput = dependencyForm.querySelector('input[name="taskId"]');
        const projectForm = openProjectForm(panel);
        inputValue(dependencyInput, 'draft query');
        dependencyInput.focus({preventScroll: true});
        const commentInput = panel.element.querySelector('.project-task-comment-form textarea');
        commentInput.value = 'Keep comment draft';
        panel.element.scrollTop = 70;
        const expectedScroll = panel.element.scrollTop;
        assertTrue(expectedScroll > 0, 'the action-refresh fixture needs a real panel scroll position');

        projectForm.querySelector('input[name="projectId"]').value = '2';
        await submitForm(projectForm);

        assertEqual(projectPosts, 1);
        assertEqual(detailGets, 1, 'the complete action response must refresh state without a redundant GET');
        assertEqual(commentGets, 1, 'the action response must not reload comments');
        assertDependencyStateBadge(
            panel.element.querySelector('.project-task-dependency[data-task-id="102"]'),
            'Done',
            'Dependency state for ALP-2: Done',
        );
        const restoredRow = panel.element.querySelector('.project-task-dependency-draft');
        assertTrue(restoredRow !== null);
        assertDraftStatePlaceholder(restoredRow);
        assertEqual(restoredRow.querySelector('.project-task-dependency-relation-select').value, 'blocks');
        const restoredInput = restoredRow.querySelector('input[name="taskId"]');
        assertEqual(restoredInput.value, 'draft query');
        assertEqual(document.activeElement, restoredInput, 'the action refresh should restore dependency-draft focus');
        assertEqual(panel.element.querySelector('.project-task-comment-form textarea').value, 'Keep comment draft');
        assertEqual(panel.element.scrollTop, expectedScroll, 'the action refresh should preserve panel scroll');
    } finally {
        restore();
    }
}

export async function testDependencySuggestionErrorRetainsSelectionAndClearsMetadataOnEdit() {
    const clock = fakeClock();
    const posts = [];
    let detailGets = 0;
    let suggestionGets = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            detailGets++;
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/suggest') {
            suggestionGets++;
            return {
                status: 200,
                body: {tasks: [{
                    id: 103,
                    title: 'New blocker',
                    projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-103'}],
                }]},
            };
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            posts.push(JSON.parse(options.body));
            return {status: 409};
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const form = openDependencyDraft(panel);
        assertDraftStatePlaceholder(form.closest('tr'));
        const input = form.querySelector('input[name="taskId"]');
        inputValue(input, 'new');
        clock.advance(250);
        await settle();
        keyDown(input, 'ArrowDown');
        keyDown(input, 'Enter');
        await settle();
        assertDeepEqual(posts, [{dependsOnTaskId: 103}]);
        assertEqual(input.value, 'ALP-103 / New blocker');
        assertEqual(form.closest('tr').querySelector('.project-task-dependency-draft-project').textContent, '🏷️ ALP-103');
        assertDraftStatePlaceholder(form.closest('tr'));
        assertTrue(form.isConnected);
        assertEqual(detailGets, 1, 'a failed suggestion draft must not fetch related-task state');
        await submitForm(form);
        assertDeepEqual(posts, [{dependsOnTaskId: 103}, {dependsOnTaskId: 103}],
            'the retained suggestion should retry its numeric ID exactly once');
        assertDraftStatePlaceholder(form.closest('tr'));

        inputValue(input, 'edited query');
        assertEqual(form.closest('tr').querySelector('.project-task-dependency-draft-project').textContent, '—');
        assertDraftStatePlaceholder(form.closest('tr'));
        assertEqual(detailGets, 1, 'editing a suggestion must not fetch or retain stale state');
        assertEqual(suggestionGets, 1, 'editing and retrying must not issue another suggestion request');
        await submitForm(form);
        assertEqual(posts.length, 2, 'editing a retained suggestion must clear its internal ID');
        assertEqual(panel.element.querySelector('.form-message').textContent, 'Enter a valid task ID.');
    } finally {
        restore();
    }
}

export async function testPendingDependencyDraftIsNotReplacedByAnOverlappingRefresh() {
    const dependencyResponse = deferred();
    let detail = taskDetail();
    let dependencyPosts = 0;
    let projectPosts = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            projectPosts++;
            detail = withSecondMembership(detail);
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            dependencyPosts++;
            detail.dependencies.push({
                id: 103,
                title: 'New blocker',
                projects: [taskProject({projectId: 1, projectName: 'Alpha', slug: 'alpha', projectIdValue: 'ALP-103'})],
            });
            return dependencyResponse.promise;
        }
        return {status: 204};
    });
    try {
        const dependencyForm = openDependencyDraft(panel);
        const pendingRow = dependencyForm.closest('tr');
        const pendingBadge = assertDraftStatePlaceholder(pendingRow);
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        dependencyForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(dependencyPosts, 1);
        assertTrue(pendingRow.querySelector('input[name="taskId"]').disabled);
        assertTrue(pendingRow.querySelector('.project-task-dependency-state') === pendingBadge);

        const projectForm = openProjectForm(panel);
        projectForm.querySelector('input[name="projectId"]').value = '2';
        await submitForm(projectForm);
        assertEqual(projectPosts, 1);
        projectForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        keyDown(projectForm.querySelector('input[name="projectId"]'), 'Enter');
        await settle();
        assertEqual(projectPosts, 1,
            'a consumed project POST must not repeat while the older dependency is pending');
        assertEqual(panel.element.querySelectorAll('.project-task-dependency-draft').length, 1);
        assertTrue(panel.element.querySelector('.project-task-dependency-draft') === pendingRow,
            'an overlapping refresh must not replace the pending row');
        assertTrue(pendingRow.querySelector('input[name="taskId"]').disabled);
        assertTrue(pendingRow.querySelector('.project-task-dependency-state') === pendingBadge);
        assertDraftStatePlaceholder(pendingRow);

        dependencyResponse.resolve({status: 200, body: detail});
        await settle();
        assertEqual(dependencyPosts, 1);
        assertEqual(projectPosts, 1);
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null);
        assertTrue(panel.element.querySelector('.project-task-membership[data-project-id="2"]') !== null);
        assertTrue(panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null);
    } finally {
        dependencyResponse.resolve({status: 500});
        restore();
    }
}

export async function testDeferredCleanAdvanceCannotOverwriteRemoteWithStaleControls() {
    const clock = fakeClock();
    const dependencyResponse = deferred();
    let detail = taskDetail({revision: 1});
    detail.title = 'Local';
    let patches = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && options.method === 'GET') {
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            patches++;
            return successfulPatch(JSON.parse(options.body));
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            detail = withSecondMembership(taskDetail({revision: 2}));
            detail.title = 'Remote';
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            return dependencyResponse.promise;
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        const dependencyForm = openDependencyDraft(panel);
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        dependencyForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();

        const projectForm = openProjectForm(panel);
        projectForm.querySelector('input[name="projectId"]').value = '2';
        await submitForm(projectForm);
        const staleTitle = panel.element.querySelector('input[name="title"]');
        assertEqual(staleTitle.value, 'Local', 'the pending row temporarily keeps the old controls');
        inputValue(staleTitle, 'Stale edit');
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, false,
            'editing stale controls must suspend saving against the advanced revision');

        detail.dependencies.push({
            id: 103,
            title: 'New blocker',
            projects: [taskProject({projectId: 1, projectName: 'Alpha', slug: 'alpha', projectIdValue: 'ALP-103'})],
        });
        dependencyResponse.resolve({status: 200, body: detail});
        await settle();
        assertEqual(patches, 0, 'the stale controls must never PATCH the remote revision');
        assertEqual(panel.element.querySelector('input[name="title"]').value, 'Stale edit');
        assertEqual(panel.element.querySelector('.project-task-conflict').hidden, false);
        assertTrue(panel.element.querySelector('.project-task-membership[data-project-id="2"]') !== null,
            'the overlapping membership refresh should render after the dependency finishes');
        assertTrue(panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null,
            'the completed dependency should render after the deferred refresh');
    } finally {
        dependencyResponse.resolve({status: 500});
        restore();
    }
}

export async function testOlderBlocksGetCannotResurrectNewerRemovedDependency() {
    const blocksGet = deferred();
    const blocked = {
        id: 103,
        title: 'Blocked by current task',
        projects: [taskProject({projectId: 1, projectName: 'Alpha', slug: 'alpha', projectIdValue: 'ALP-103'})],
    };
    const initial = taskDetail();
    const stale = taskDetail({dependents: [blocked]});
    const newer = taskDetail({dependencies: [], dependents: [blocked]});
    const selectedResponse = taskDetail();
    selectedResponse.id = 103;
    let gets = 0;
    let removalBody = null;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            return gets === 1 ? {status: 200, body: initial} : blocksGet.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/103/dependencies' && options.method === 'POST') {
            return {status: 200, body: selectedResponse};
        }
        if (path === '/api/projects/tasks/101/dependencies/remove' && options.method === 'POST') {
            removalBody = JSON.parse(options.body);
            return {status: 200, body: newer};
        }
        return {status: 204};
    });
    try {
        const form = openDependencyDraft(panel);
        changeValue(form.closest('tr').querySelector('.project-task-dependency-relation-select'), 'blocks');
        form.querySelector('input[name="taskId"]').value = '103';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(gets, 2, 'the Blocks add should be holding its current-task GET');

        const remove = panel.element.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-remove',
        );
        await confirmOpenDialog(openConfirmDialog(remove));
        assertDeepEqual(removalBody, {dependsOnTaskId: 102});

        blocksGet.resolve({status: 200, body: stale});
        await settle();
        assertEqual(panel.element.querySelector('.project-task-dependency[data-task-id="102"]'), null,
            'the older GET must not resurrect the row removed by the newer action');
        assertTrue(panel.element.querySelector('.project-task-dependent[data-task-id="103"]') !== null,
            'the newer action state must remain rendered');
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null);
    } finally {
        blocksGet.resolve({status: 500});
        restore();
    }
}

export async function testNewerActionDuringFlushCancelsOlderMutationPost() {
    const contentResponse = deferred();
    let detail = taskDetail();
    let contentBody = null;
    let dependencyPosts = 0;
    let projectPosts = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            contentBody = JSON.parse(options.body);
            return contentResponse.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            dependencyPosts++;
            return {status: 200, body: detail};
        }
        if (path === '/api/projects/tasks/101/projects' && options.method === 'POST') {
            projectPosts++;
            detail = withSecondMembership(detail);
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        inputValue(panel.element.querySelector('input[name="title"]'), 'Draft during overlapping flushes');
        const dependencyForm = openDependencyDraft(panel);
        dependencyForm.querySelector('input[name="taskId"]').value = '103';
        dependencyForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(dependencyPosts, 0, 'the older dependency POST should wait for content');

        const projectForm = openProjectForm(panel);
        projectForm.querySelector('input[name="projectId"]').value = '2';
        projectForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(projectPosts, 0, 'the newer project POST should share the content flush');

        detail = successfulPatch(contentBody).body;
        contentResponse.resolve({status: 200, body: detail});
        await settle();
        assertEqual(dependencyPosts, 0,
            'the older action must not send its POST after the newer action starts');
        assertEqual(projectPosts, 1, 'the newest action should proceed after the shared flush');
    } finally {
        contentResponse.resolve({status: 500});
        restore();
    }
}

export async function testOutOfOrderStateResponsesReconcileTheLatestDetail() {
    const olderState = deferred();
    const initial = withSecondMembership(taskDetail());
    initial.projects[1].stateId = 11;
    initial.projects[1].stateName = 'TODO';
    const final = withSecondMembership(taskDetail({
        projects: [taskProject({
            stateId: 12,
            stateName: 'WIP',
            stateKind: 'wip',
            position: 3,
            states: STATES,
        })],
    }));
    final.projects[1].stateId = 12;
    final.projects[1].stateName = 'WIP';
    let gets = 0;
    let olderPosts = 0;
    let newerPosts = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            return {status: 200, body: gets === 1 ? initial : final};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            olderPosts++;
            return olderState.promise;
        }
        if (path === '/api/projects/2/tasks/101/state' && options.method === 'POST') {
            newerPosts++;
            return {status: 204};
        }
        return {status: 204};
    });
    try {
        const firstSelect = panel.element.querySelector(
            '.project-task-membership[data-project-id="1"] .project-task-state-select',
        );
        changeValue(firstSelect, '12');
        await settle();
        assertEqual(olderPosts, 1);

        const secondSelect = panel.element.querySelector(
            '.project-task-membership[data-project-id="2"] .project-task-state-select',
        );
        changeValue(secondSelect, '12');
        await settle();
        assertEqual(newerPosts, 1);
        assertEqual(secondSelect.value, '12');

        olderState.resolve({status: 204});
        await settle();
        assertEqual(gets, 2, 'the superseded state response should reconcile through a detail read');
        for (const projectId of [1, 2]) {
            const row = panel.element.querySelector(`.project-task-membership[data-project-id="${projectId}"]`);
            assertSoleStateDisplay(row, 12, 'WIP');
        }
    } finally {
        olderState.resolve({status: 500});
        restore();
    }
}

export async function testOlderDirectResponseCannotOverwriteNewerMutationWhileDraftIsDeferred() {
    const addResponse = deferred();
    const removeResponse = deferred();
    const initial = taskDetail();
    const added = {
        id: 103,
        title: 'New blocker',
        projects: [taskProject({projectId: 1, projectName: 'Alpha', slug: 'alpha', projectIdValue: 'ALP-103'})],
    };
    const older = taskDetail({dependencies: [initial.dependencies[0], added]});
    const newer = taskDetail({dependencies: [added]});
    let addPosts = 0;
    let removePosts = 0;
    let gets = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            return {status: 200, body: gets === 1 ? initial : newer};
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            addPosts++;
            return addResponse.promise;
        }
        if (path === '/api/projects/tasks/101/dependencies/remove' && options.method === 'POST') {
            removePosts++;
            return removeResponse.promise;
        }
        return {status: 204};
    });
    try {
        // The first detail response is the initial [102] state; subsequent
        // detail reads represent the final server state after both mutations.
        const form = openDependencyDraft(panel);
        form.querySelector('input[name="taskId"]').value = '103';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(addPosts, 1);
        assertTrue(form.closest('tr').querySelector('input').disabled);

        const remove = panel.element.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-remove',
        );
        const dialog = openConfirmDialog(remove);
        dialog.querySelector('.modal-actions .button--primary').click();
        await settle();
        assertEqual(removePosts, 1);

        removeResponse.resolve({status: 200, body: newer});
        await settle();
        assertTrue(panel.element.querySelector('.project-task-dependency-draft') !== null,
            'the newer response should be deferred behind the older pending draft');

        addResponse.resolve({status: 200, body: older});
        await settle();
        assertEqual(panel.element.querySelector('.project-task-dependency[data-task-id="102"]'), null,
            'the late older add response must not resurrect the removed dependency');
        assertTrue(panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null,
            'the final server dependency must remain rendered');
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null,
            'the superseded draft should finish against the newest state');
    } finally {
        addResponse.resolve({status: 500});
        removeResponse.resolve({status: 500});
        restore();
    }
}

export async function testNewerFailedMutationDoesNotStrandSuccessfulBlocksRefresh() {
    const blocksGet = deferred();
    const reconciliationRead = deferred();
    const blocked = {
        id: 103,
        title: 'Blocked by current task',
        projects: [taskProject({projectId: 1, projectName: 'Alpha', slug: 'alpha', projectIdValue: 'ALP-103'})],
    };
    const initial = taskDetail();
    const latest = taskDetail({dependents: [blocked]});
    const selectedResponse = taskDetail();
    selectedResponse.id = 103;
    let gets = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            if (gets === 1) {
                return {status: 200, body: initial};
            }
            return gets === 2 ? blocksGet.promise : reconciliationRead.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/103/dependencies' && options.method === 'POST') {
            return {status: 200, body: selectedResponse};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return {status: 409};
        }
        return {status: 204};
    });
    try {
        const form = openDependencyDraft(panel);
        changeValue(form.closest('tr').querySelector('.project-task-dependency-relation-select'), 'blocks');
        form.querySelector('input[name="taskId"]').value = '103';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(gets, 2, 'the successful Blocks POST should be holding its current-task GET');

        const select = panel.element.querySelector('.project-task-state-select');
        changeValue(select, '12');
        await settle();
        assertEqual(select.value, '11', 'the newer failed state action should restore its applied value');

        blocksGet.resolve({status: 200, body: latest});
        await settle();
        assertEqual(gets, 3,
            'a newer failed mutation must not strand the already-successful Blocks refresh');
        reconciliationRead.resolve({status: 200, body: latest});
        await settle();
        assertTrue(panel.element.querySelector('.project-task-dependent[data-task-id="103"]') !== null,
            'the fresh detail should render the dependent created by Blocks');
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null,
            'the successful Blocks draft should finish after reconciliation');
    } finally {
        blocksGet.resolve({status: 500});
        reconciliationRead.resolve({status: 500});
        restore();
    }
}

export async function testDirectSnapshotCannotCancelNewerReconciliationRead() {
    const removeResponse = deferred();
    const addResponse = deferred();
    const reconciliationRead = deferred();
    const initial = taskDetail();
    const added = {
        id: 103,
        title: 'New blocker',
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-103',
            stateId: 11,
            stateName: 'TODO',
            stateKind: 'todo',
            position: 2,
        })],
    };
    const finalAdded = {
        ...added,
        projects: [{
            ...added.projects[0],
            stateId: 15,
            stateName: 'Done',
            stateKind: 'done',
            position: 5,
        }],
    };
    const olderSnapshot = taskDetail({dependencies: [initial.dependencies[0], added]});
    const final = taskDetail({dependencies: [finalAdded]});
    let gets = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            return gets === 1
                ? {status: 200, body: initial}
                : reconciliationRead.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/dependencies/remove' && options.method === 'POST') {
            return removeResponse.promise;
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            return addResponse.promise;
        }
        return {status: 204};
    });
    try {
        const remove = panel.element.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-remove',
        );
        const dialog = openConfirmDialog(remove);
        dialog.querySelector('.modal-actions .button--primary').click();
        await settle();

        const form = openDependencyDraft(panel);
        form.querySelector('input[name="taskId"]').value = '103';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();

        // A committed second and has the final [103] snapshot, but its response
        // arrives first. B committed first and carries the older [102,103].
        removeResponse.resolve({status: 200, body: final});
        await settle();
        addResponse.resolve({status: 200, body: olderSnapshot});
        await settle();
        assertEqual(gets, 2, 'a fresh reconciliation read should be pending');

        reconciliationRead.resolve({status: 200, body: final});
        await settle();
        assertEqual(panel.element.querySelector('.project-task-dependency[data-task-id="102"]'), null,
            'an older direct snapshot must not cancel the fresher reconciliation read');
        const reconciledRow = panel.element.querySelector('.project-task-dependency[data-task-id="103"]');
        assertTrue(reconciledRow !== null);
        assertDependencyStateBadge(
            reconciledRow,
            'Done',
            'Dependency state for ALP-103: Done',
        );
        assertTrue(reconciledRow.querySelector('.project-task-dependency-state').textContent !== 'TODO',
            'the older direct snapshot must not restore its stale related-state badge');
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null);
    } finally {
        removeResponse.resolve({status: 500});
        addResponse.resolve({status: 500});
        reconciliationRead.resolve({status: 500});
        restore();
    }
}

export async function testMutationDuringReconciliationRestartsTheFreshRead() {
    const removeResponse = deferred();
    const addResponse = deferred();
    const stateResponse = deferred();
    const firstRead = deferred();
    const secondRead = deferred();
    const initial = taskDetail();
    const added = {
        id: 103,
        title: 'New blocker',
        projects: [taskProject({projectId: 1, projectName: 'Alpha', slug: 'alpha', projectIdValue: 'ALP-103'})],
    };
    const olderSnapshot = taskDetail({dependencies: [initial.dependencies[0], added]});
    const final = taskDetail({
        dependencies: [added],
        projects: [taskProject({
            stateId: 12,
            stateName: 'WIP',
            stateKind: 'wip',
            position: 3,
            states: STATES,
        })],
    });
    let gets = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            if (gets === 1) {
                return {status: 200, body: initial};
            }
            return gets === 2 ? firstRead.promise : secondRead.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/dependencies/remove' && options.method === 'POST') {
            return removeResponse.promise;
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            return addResponse.promise;
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return stateResponse.promise;
        }
        return {status: 204};
    });
    try {
        const remove = panel.element.querySelector(
            '.project-task-dependency[data-task-id="102"] .project-task-dependency-remove',
        );
        const dialog = openConfirmDialog(remove);
        dialog.querySelector('.modal-actions .button--primary').click();
        await settle();
        const form = openDependencyDraft(panel);
        form.querySelector('input[name="taskId"]').value = '103';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();

        removeResponse.resolve({status: 200, body: taskDetail({dependencies: [added]})});
        await settle();
        addResponse.resolve({status: 200, body: olderSnapshot});
        await settle();
        assertEqual(gets, 2, 'the first reconciliation read should be pending');

        changeValue(panel.element.querySelector('.project-task-state-select'), '12');
        await settle();
        firstRead.resolve({status: 200, body: olderSnapshot});
        await settle();
        stateResponse.resolve({status: 200, body: final});
        await settle();
        assertEqual(gets, 3, 'a mutation during the read must cause a fresh second read');

        secondRead.resolve({status: 200, body: final});
        await settle();
        assertEqual(panel.element.querySelector('.project-task-dependency[data-task-id="102"]'), null);
        assertTrue(panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null);
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null);
        assertSoleStateDisplay(
            panel.element.querySelector('.project-task-membership[data-project-id="1"]'),
            12,
            'WIP',
        );
    } finally {
        removeResponse.resolve({status: 500});
        addResponse.resolve({status: 500});
        stateResponse.resolve({status: 500});
        firstRead.resolve({status: 500});
        secondRead.resolve({status: 500});
        restore();
    }
}

export async function testStateResponseCannotCancelCompleteReconciliation() {
    const firstState = deferred();
    const secondState = deferred();
    const reconciliationRead = deferred();
    const initial = withSecondMembership(taskDetail());
    initial.projects[1].stateId = 11;
    initial.projects[1].stateName = 'TODO';
    const final = withSecondMembership(taskDetail({
        projects: [taskProject({
            stateId: 12,
            stateName: 'WIP',
            stateKind: 'wip',
            position: 3,
            states: STATES,
        })],
    }));
    final.projects[1].stateId = 12;
    final.projects[1].stateName = 'WIP';
    let gets = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            return gets === 1
                ? {status: 200, body: initial}
                : reconciliationRead.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            return firstState.promise;
        }
        if (path === '/api/projects/2/tasks/101/state' && options.method === 'POST') {
            return secondState.promise;
        }
        return {status: 204};
    });
    try {
        changeValue(panel.element.querySelector(
            '.project-task-membership[data-project-id="1"] .project-task-state-select',
        ), '12');
        await settle();
        changeValue(panel.element.querySelector(
            '.project-task-membership[data-project-id="2"] .project-task-state-select',
        ), '12');
        await settle();

        firstState.resolve({status: 204});
        await settle();
        secondState.resolve({status: 200, body: final});
        await settle();
        assertEqual(gets, 2, 'the complete reconciliation read should remain pending');

        reconciliationRead.resolve({status: 200, body: final});
        await settle();
        for (const projectId of [1, 2]) {
            const row = panel.element.querySelector(`.project-task-membership[data-project-id="${projectId}"]`);
            assertEqual(row.querySelector('.project-task-state-select').value, '12',
                `project ${projectId} should retain the complete reconciled state`);
            assertSoleStateDisplay(row, 12, 'WIP');
        }
    } finally {
        firstState.resolve({status: 500});
        secondState.resolve({status: 500});
        reconciliationRead.resolve({status: 500});
        restore();
    }
}

export async function testFullStateResponseCannotCancelDependencyReconciliation() {
    const addResponse = deferred();
    const stateResponse = deferred();
    const reconciliationRead = deferred();
    const initial = withSecondMembership(taskDetail({dependencies: []}));
    initial.projects[1].stateId = 11;
    initial.projects[1].stateName = 'TODO';
    const added = {
        id: 103,
        title: 'New blocker',
        projects: [taskProject({projectId: 1, projectName: 'Alpha', slug: 'alpha', projectIdValue: 'ALP-103'})],
    };
    const final = withSecondMembership(taskDetail({dependencies: [added]}));
    final.projects[1].stateId = 12;
    final.projects[1].stateName = 'WIP';
    let gets = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            gets++;
            return gets === 1
                ? {status: 200, body: initial}
                : reconciliationRead.promise;
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            return addResponse.promise;
        }
        if (path === '/api/projects/2/tasks/101/state' && options.method === 'POST') {
            return stateResponse.promise;
        }
        return {status: 204};
    });
    try {
        const form = openDependencyDraft(panel);
        form.querySelector('input[name="taskId"]').value = '103';
        form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        changeValue(panel.element.querySelector(
            '.project-task-membership[data-project-id="2"] .project-task-state-select',
        ), '12');
        await settle();

        addResponse.resolve({status: 200, body: taskDetail({dependencies: [added]})});
        await settle();
        stateResponse.resolve({status: 200, body: final});
        await settle();
        assertEqual(gets, 2, 'the dependency reconciliation read should remain pending');

        reconciliationRead.resolve({status: 200, body: final});
        await settle();
        assertTrue(panel.element.querySelector('.project-task-dependency[data-task-id="103"]') !== null,
            'the complete state detail and reconciliation must retain the added dependency');
        assertEqual(panel.element.querySelector('.project-task-dependency-draft'), null);
        const secondRow = panel.element.querySelector('.project-task-membership[data-project-id="2"]');
        assertSoleStateDisplay(secondRow, 12, 'WIP');
    } finally {
        addResponse.resolve({status: 500});
        stateResponse.resolve({status: 500});
        reconciliationRead.resolve({status: 500});
        restore();
    }
}

export async function testStateChangeRestoresSelectAfterContentFlushFailureAndRetries() {
    const clock = fakeClock();
    let patches = 0;
    let statePosts = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            return {status: 200, body: taskDetail()};
        }
        if (path === '/api/projects/tasks/101' && options.method === 'PATCH') {
            patches++;
            return patches === 1 ? {status: 500} : successfulPatch(JSON.parse(options.body));
        }
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/1/tasks/101/state' && options.method === 'POST') {
            statePosts++;
            return {
                status: 200,
                body: taskDetail({
                    projects: [taskProject({
                        stateId: 12,
                        stateName: 'WIP',
                        stateKind: 'wip',
                        position: 3,
                        states: STATES,
                    })],
                }),
            };
        }
        return {status: 204};
    }, {
        panelOptions: {
            setTimeoutFn: clock.setTimeoutFn,
            clearTimeoutFn: clock.clearTimeoutFn,
            nowFn: clock.nowFn,
            eventTarget: new EventTarget(),
        },
    });
    try {
        inputValue(panel.element.querySelector('input[name="title"]'), 'Draft before state change');
        const select = panel.element.querySelector('.project-task-state-select');
        changeValue(select, '12');
        await settle();
        assertEqual(patches, 1);
        assertEqual(statePosts, 0, 'a failed content flush must prevent the state POST');
        assertEqual(select.value, '11', 'a failed content flush must restore the applied state');
        assertSoleStateDisplay(select.closest('.project-task-membership'), 11, 'TODO');
        assertTrue(!select.disabled);

        changeValue(select, '12');
        await settle();
        assertEqual(patches, 2, 'the next attempt should retry the failed content flush');
        assertEqual(statePosts, 1);
        assertEqual(select.value, '12');
        assertSoleStateDisplay(select.closest('.project-task-membership'), 12, 'WIP');
    } finally {
        restore();
    }
}

async function mountPostDependenciesTypographyPanel() {
    const detail = withSecondMembership(taskDetail());
    detail.projects[0].projectIdValue = 'WWWWWWWW-1';
    detail.projects[1].projectIdValue = 'WWWWWWWWWW-1';
    detail.dependencies[0].title = 'A long related-task title that must wrap without sizing the other columns '.repeat(4);
    detail.dependencies[0].projects[0].projectIdValue = 'WWWWWWWW-2';
    detail.dependencies[0].projects[0].stateName = 'WIP';
    const decided = optionsDecision({
        status: 'decided',
        canDecide: false,
        chosenOptionId: 311,
        decidedById: 9,
        decidedByDisplayName: 'Bob',
        decidedAt: '2026-12-06 12:00:00',
    });
    const mounted = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {
                status: 200,
                body: {comments: [
                    taskComment(),
                    taskComment({id: 202, decision: optionsDecision()}),
                    taskComment({id: 203, decision: decided}),
                ]},
            };
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        openDependencyDraft(mounted.panel);
        openProjectForm(mounted.panel);
        changeValue(mounted.panel.element.querySelector('.project-task-decision-toggle'), true);
        changeValue(mounted.panel.element.querySelector('#project-task-comment-decision-options'), true);
        mounted.panel.element.querySelector('[data-comment-id="202"] .project-task-decision-custom-choose').click();
        mounted.panel.element.querySelector('[data-comment-id="201"] .project-task-comment-edit').click();
        assertTrue(!mounted.panel.element.querySelector('.project-task-decision-fields').hidden,
            'the decision composer should be open for computed-style coverage');
        assertTrue(!mounted.panel.element.querySelector('.project-task-decision-options').hidden,
            'the decision options composer should be open for computed-style coverage');
        assertTrue(!mounted.panel.element.querySelector(
            '[data-comment-id="202"] .project-task-decision-custom-input',
        ).hidden, 'the custom decision input should be visible for computed-style coverage');
        assertTrue(mounted.panel.element.querySelector('[data-comment-id="201"] .project-task-comment-edit-body') !== null,
            'the comment editor should be open for computed-style coverage');
        return mounted;
    } catch (error) {
        mounted.restore();
        throw error;
    }
}

function wrapWithTestWrapper(element, className = 'test-typography-wrapper') {
    const wrapper = element.ownerDocument.createElement('div');
    wrapper.className = className;
    element.replaceWith(wrapper);
    wrapper.append(element);
    return wrapper;
}

export async function testPanelTypographyTargetsOnlyCoreProjectsAndDependencies() {
    const {panel, restore} = await mountPostDependenciesTypographyPanel();
    const previousTheme = document.documentElement.getAttribute('data-theme');
    let frame = null;

    try {
        const rootFontSize = Number.parseFloat(styleFor(document.documentElement).fontSize);
        const expectedSize = (rem) => `${Number((rootFontSize * rem).toFixed(4))}px`;
        const compactSize = expectedSize(0.75);
        const assertTargeted = (root, label) => {
            for (const sectionName of ['core', 'projects', 'dependencies']) {
                const section = root.querySelector(`[data-task-section="${sectionName}"]`);
                assertTrue(section !== null, `${label}: the ${sectionName} section should exist`);
                const controls = [...section.querySelectorAll('label, input, select, textarea')]
                    .filter((control) => control.tagName === 'LABEL'
                        || control.tagName === 'SELECT'
                        || ((control.tagName === 'INPUT' || control.tagName === 'TEXTAREA')
                            && !control.readOnly
                            && !['hidden', 'submit', 'button', 'reset'].includes(control.type)));
                assertTrue(controls.length > 0, `${label}: ${sectionName} should contribute typography coverage`);
                for (const control of controls) {
                    const compactedRelation = label.startsWith('mobile')
                        && control.classList.contains('project-task-dependency-relation-select');
                    assertEqual(
                        styleFor(control).fontSize,
                        compactedRelation ? expectedSize(0.65) : compactSize,
                        compactedRelation
                            ? `${label}: the Dependencies relation select may use the narrow 0.65rem floor`
                            : `${label}: targeted ${sectionName} labels/editable controls should be 0.75rem: `
                                + `${control.tagName}.${control.className}`,
                    );
                }
            }
        };

        const snapshotDependencies = (root) => {
            const table = root.querySelector('.project-task-dependencies-table');
            assertTrue(table !== null, 'the dependency geometry snapshot needs its table');
            const metric = (element) => {
                const rect = element.getBoundingClientRect();
                const style = styleFor(element);
                return {
                    width: rect.width,
                    height: rect.height,
                    fontSize: style.fontSize,
                    lineHeight: style.lineHeight,
                    padding: [style.paddingTop, style.paddingRight, style.paddingBottom, style.paddingLeft],
                    whiteSpace: style.whiteSpace,
                    overflowWrap: style.overflowWrap,
                };
            };
            const draft = table.querySelector('.project-task-dependency-draft');
            return {
                tableLayout: styleFor(table).tableLayout,
                table: metric(table),
                rows: [...table.querySelectorAll('tr.project-task-dependency')].map((row) => ({
                    relation: row.getAttribute('data-relation'),
                    cells: [...row.children].map(metric),
                })),
                draftControls: draft === null ? [] : [...draft.querySelectorAll('select, input, button')].map(metric),
                stateBadges: [...table.querySelectorAll('.project-task-dependency-state')].map(metric),
                panelOverflow: root.scrollWidth - root.clientWidth,
                rootOverflow: root.ownerDocument.documentElement.scrollWidth
                    - root.ownerDocument.defaultView.innerWidth,
            };
        };

        const assertProjectMetrics = (root, label) => {
            const doc = root.ownerDocument;
            const view = doc.defaultView;
            assertTrue(view !== null);
            const rootSize = Number.parseFloat(view.getComputedStyle(doc.documentElement).fontSize);
            assertEqual(rootSize, 16, `${label}: metric coverage requires the default 16px root`);
            const size = (rem) => `${Number((rootSize * rem).toFixed(4))}px`;
            const nameHeader = root.querySelector('.project-task-membership-header');
            const nameSpan = root.querySelector('.project-task-project-name');
            const idSpan = root.querySelector('.project-task-project-id');
            const stateSelect = root.querySelector('.project-task-state-select');
            const fieldsHeader = root.querySelector('.project-task-core-form .project-task-field-label');
            const fieldsValue = root.querySelector('.project-task-core-form .project-task-field-value');
            const fieldsSelect = root.querySelector('[data-field-id="24"] select');
            for (const [element, role] of [
                [nameHeader, 'Projects name th'],
                [nameSpan, 'Projects name span'],
                [idSpan, 'Projects ID span'],
                [stateSelect, 'Projects state select'],
                [fieldsHeader, 'Fields th'],
                [fieldsValue, 'Fields read-only value'],
                [fieldsSelect, 'Fields dynamic select'],
            ]) {
                assertTrue(element !== null, `${label}: missing ${role}`);
            }

            for (const [element, role] of [[nameHeader, 'th'], [nameSpan, 'span']]) {
                assertEqual(styleFor(element).fontSize, size(0.75),
                    `${label}: Projects name ${role} must be 0.75rem`);
                assertEqual(styleFor(element).lineHeight, size(1.125),
                    `${label}: Projects name ${role} must have an 18px line height at the default root`);
            }
            assertEqual(styleFor(nameHeader).fontSize, styleFor(fieldsHeader).fontSize,
                `${label}: Projects name th must match Fields th`);
            assertEqual(styleFor(nameSpan).fontSize, styleFor(fieldsHeader).fontSize,
                `${label}: Projects name span must match Fields th`);
            assertEqual(styleFor(idSpan).fontSize, size(1),
                `${label}: the visible Project ID must be 1rem, not metadata-sized`);
            assertEqual(styleFor(idSpan).lineHeight, size(1.5),
                `${label}: the visible Project ID must have a 24px line height at the default root`);
            assertEqual(styleFor(idSpan).fontSize, styleFor(fieldsValue).fontSize,
                `${label}: the visible Project ID must match Fields read-only values`);
            assertEqual(styleFor(idSpan).lineHeight, styleFor(fieldsValue).lineHeight,
                `${label}: the visible Project ID line height must match Fields read-only values`);

            const stateStyle = styleFor(stateSelect);
            assertEqual(stateStyle.fontSize, size(0.75), `${label}: the state select must remain 0.75rem`);
            assertEqual(stateStyle.lineHeight, 'normal',
                `${label}: the native state select must retain its normal line height`);
            assertEqual(stateStyle.boxSizing, 'border-box',
                `${label}: the state select must retain border-box sizing`);
            for (const property of ['borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth']) {
                assertEqual(stateStyle[property], '1px', `${label}: the state select border must remain 1px`);
            }
            const expectedPadding = {
                paddingTop: size(0.2),
                paddingRight: size(0.45),
                paddingBottom: size(0.2),
                paddingLeft: size(0.45),
            };
            for (const [property, expected] of Object.entries(expectedPadding)) {
                assertEqual(stateStyle[property], expected,
                    `${label}: the state select must use 0.2rem 0.45rem padding`);
                assertEqual(styleFor(fieldsSelect)[property], expected,
                    `${label}: the Fields dynamic select reference must use the same padding`);
            }
            assertEqual(stateSelect.getBoundingClientRect().height, 27.375,
                `${label}: the state select must be exactly 27.375px high`);
            assertEqual(stateSelect.getBoundingClientRect().height, fieldsSelect.getBoundingClientRect().height,
                `${label}: the state select height must match the Fields dynamic select`);

            const cells = root.querySelectorAll('.project-task-memberships th, .project-task-memberships td');
            assertTrue(cells.length > 0, `${label}: Projects cells must exist`);
            for (const cell of cells) {
                const style = styleFor(cell);
                for (const [property, expected] of Object.entries(expectedPadding)) {
                    assertEqual(style[property], expected,
                        `${label}: Projects-only cell padding must be 0.2rem 0.45rem`);
                }
            }
            const dependencyTable = root.querySelector('.project-task-dependencies-table');
            assertDependencyContentColumns(dependencyTable);
            for (const badge of dependencyTable.querySelectorAll('.project-task-dependency-state')) {
                const stateCell = badge.closest('.project-task-dependency-state-cell');
                assertTrue(stateCell !== null, `${label}: every badge needs its own state cell`);
                assertEqual(badge.closest('.project-task-dependency-title'), null,
                    `${label}: badges must not remain in the title cell`);
                const badgeRect = badge.getBoundingClientRect();
                const cellRect = stateCell.getBoundingClientRect();
                assertTrue(badgeRect.left >= cellRect.left - 1 && badgeRect.right <= cellRect.right + 1,
                    `${label}: state badges must stay inside their own state cell`);
                assertTrue(badge.scrollWidth <= badge.clientWidth + 1,
                    `${label}: state names must not overflow their badge`);
                assertStateWrapStyle(badge, `${label}: state badge`);
                assertSingleLine(badge, `${label}: short state badge`);
            }
            const existingTitle = dependencyTable.querySelector(
                '.project-task-dependency:not(.project-task-dependency-draft) .project-task-dependency-title-text',
            );
            assertTrue(textLineCount(existingTitle) > 1,
                `${label}: the long related-task title should wrap in the remaining title space`);
            const existingBadge = dependencyTable.querySelector(
                '.project-task-dependency:not(.project-task-dependency-draft) .project-task-dependency-state',
            );
            assertSingleLine(existingBadge, `${label}: the state name must stay on one line`);

            if (label.startsWith('mobile')) {
                const panelRect = root.getBoundingClientRect();
                const projectsRect = root.querySelector('.project-task-memberships').getBoundingClientRect();
                assertTrue(projectsRect.left >= panelRect.left - 1 && projectsRect.right <= panelRect.right + 1,
                    `${label}: wide Project IDs must not widen the Projects table beyond the panel`);
                assertTrue(panelRect.width >= 430,
                    `${label}: the task view must remain at least 430px wide at every viewport`);
                assertEqual(styleFor(root).minWidth, '430px',
                    `${label}: computed task-view minimum width`);
                assertTrue(root.scrollWidth <= root.clientWidth + 1,
                    `${label}: wide Project IDs must not create panel overflow`);
                assertTrue(doc.documentElement.scrollWidth > view.innerWidth,
                    `${label}: the sub-430 page may scroll horizontally`);
                assertTrue(doc.documentElement.scrollWidth > doc.documentElement.clientWidth + 1,
                    `${label}: the sub-430 page must have a horizontal scroll range`);
                assertNoHorizontalScrollAncestors(dependencyTable, label, true);
                for (const id of root.querySelectorAll('.project-task-project-id')) {
                    assertEqual(styleFor(id).overflowWrap, 'anywhere',
                        `${label}: visible Project IDs must retain narrow wrapping`);
                }
            }
        };

        assertTrue(window.innerWidth > 768, 'desktop metric coverage requires a desktop viewport');
        const desktopDependencySnapshots = [];
        for (const theme of ['light', 'dark']) {
            document.documentElement.dataset.theme = theme;
            assertTargeted(panel.element, theme);
            assertProjectMetrics(panel.element, theme);
            desktopDependencySnapshots.push(snapshotDependencies(panel.element));
            assertPostDependenciesTypography(panel.element, theme);
            for (const control of [
                panel.element.querySelector('input[name="projectId"]'),
                panel.element.querySelector('input[name="title"]'),
            ]) {
                assertEqual(styleFor(control).color, variableColor('--color-text'),
                    `${theme} targeted and later controls should retain the semantic text color`);
                assertEqual(
                    styleFor(control).backgroundColor,
                    variableColor('--color-bg', 'background-color'),
                    `${theme} targeted and later controls should retain the semantic input background`,
                );
            }
        }
        assertDeepEqual(desktopDependencySnapshots[1], desktopDependencySnapshots[0],
            'desktop light/dark Dependencies geometry and draft metrics must remain identical');

        for (const label of panel.element.querySelectorAll('.project-task-core-form .project-task-field-label')) {
            assertEqual(styleFor(label).fontSize, compactSize,
                'every core table label, including read-only row headings, should remain 0.75rem');
        }
        const dependencyIdSize = dependencyQueryWidth(panel.element) <= 768 ? 0.75 : 1;
        const intentionalStyles = [
            ['.project-task-panel-title', 1.15],
            ['.project-task-section-title', 0.95],
            ['.project-task-project-id', 1],
            ['.project-task-core-form .project-task-field-row:first-child .project-task-field-value', 1],
            ['.project-task-core-form .field-error', 0.7],
            ['.project-task-project-submit', 1],
            ['.project-task-dependency-add', 1.1],
            ['.project-task-project-remove', 1],
            ['.project-task-dependency-title', 1],
            ['.project-task-dependency-link', dependencyIdSize],
            ['.project-task-dependency-draft-project', dependencyIdSize],
            ['.project-task-dependency-section .project-task-empty', 0.9],
        ];
        for (const [selector, rem] of intentionalStyles) {
            const elements = panel.element.querySelectorAll(selector);
            assertTrue(elements.length > 0, `the intentional-style fixture should include ${selector}`);
            for (const element of elements) {
                assertEqual(styleFor(element).fontSize, expectedSize(rem),
                    `${selector} should keep its intentional ${rem}rem typography`);
            }
        }

        const originalPanelWidth = panel.element.style.width;
        const originalPanelMaxWidth = panel.element.style.maxWidth;
        try {
            panel.element.style.width = '900px';
            panel.element.style.maxWidth = 'none';
            assertTrue(dependencyQueryWidth(panel.element) > 768,
                'the wide typography control must exceed the compact container range');
            for (const selector of [
                '.project-task-dependency-link',
                '.project-task-dependency-draft-project',
            ]) {
                assertEqual(styleFor(panel.element.querySelector(selector)).fontSize, expectedSize(1),
                    `${selector} must retain 1rem typography above the compact container range`);
            }
            assertEqual(
                styleFor(panel.element.querySelector('.project-task-dependency-state-cell')).maxWidth,
                '93px',
                'wide panels must retain the measured 93px state cap',
            );
        } finally {
            panel.element.style.width = originalPanelWidth;
            panel.element.style.maxWidth = originalPanelMaxWidth;
        }

        frame = await openMeasuredFrame({width: 320, height: 640});
        const {doc, view} = frame;
        const narrowPanel = frame.mount(panel.element, (clone) => {
            clone.style.position = 'static';
            clone.style.width = '100%';
            clone.style.maxWidth = '100%';
            clone.style.maxHeight = 'none';
        });
        assertEqual(view.innerWidth, 320);
        assertEqual(view.getComputedStyle(narrowPanel).paddingTop, expectedSize(1),
            'mobile must retain the db7aeb7 panel padding');
        assertEqual(view.getComputedStyle(narrowPanel).paddingLeft, expectedSize(1),
            'mobile must retain the db7aeb7 panel padding on both inline sides');
        const bodyWidth = widthOf(narrowPanel.querySelector('.project-task-panel-body'));
        for (const sectionName of ['title', 'description', 'comments']) {
            const section = narrowPanel.querySelector(`[data-task-section="${sectionName}"]`);
            assertTrue(Math.abs(widthOf(section) - bodyWidth) <= 1,
                `mobile ${sectionName} must retain its baseline width outside Dependencies`);
        }
        const narrowDependencySnapshots = [];
        for (const theme of ['light', 'dark']) {
            doc.documentElement.dataset.theme = theme;
            assertTargeted(narrowPanel, `mobile ${theme}`);
            assertProjectMetrics(narrowPanel, `mobile ${theme}`);
            narrowDependencySnapshots.push(snapshotDependencies(narrowPanel));
            assertPostDependenciesTypography(narrowPanel, `mobile ${theme}`);
        }
        assertDeepEqual(narrowDependencySnapshots[1], narrowDependencySnapshots[0],
            'mobile light/dark Dependencies geometry and draft metrics must remain identical');
    } finally {
        frame?.close();
        if (previousTheme === null) {
            document.documentElement.removeAttribute('data-theme');
        } else {
            document.documentElement.setAttribute('data-theme', previousTheme);
        }
        restore();
    }
}

export async function testPostDependenciesTypographyAllowsNewWrappers() {
    const {panel, restore} = await mountPostDependenciesTypographyPanel();
    try {
        assertPostDependenciesTypography(panel.element, 'unwrapped');

        const description = panel.element.querySelector('[data-task-section="description"]');
        const comments = panel.element.querySelector('[data-task-section="comments"]');
        assertTrue(description !== null && comments !== null,
            'the typography wrapper fixture needs description and comments sections');
        const postDependenciesWrapper = document.createElement('div');
        postDependenciesWrapper.className = 'task-post-dependencies-wrapper';
        description.before(postDependenciesWrapper);
        postDependenciesWrapper.append(description, comments);

        wrapWithTestWrapper(description.querySelector('.project-task-description-form'), 'task-description-form-wrapper');
        const descriptionField = description.querySelector('.project-task-description-field');
        assertTrue(descriptionField !== null, 'the description field should exist');
        for (const child of [...descriptionField.children]) {
            wrapWithTestWrapper(child, 'task-description-field-child-wrapper');
        }

        wrapWithTestWrapper(comments.querySelector('.project-task-comments'), 'task-comments-list-wrapper');
        const commentForm = comments.querySelector('.project-task-comment-form');
        assertTrue(commentForm !== null, 'the comment composer should exist');
        for (const child of [...commentForm.children]) {
            wrapWithTestWrapper(child, 'task-comment-form-child-wrapper');
        }
        for (const comment of comments.querySelectorAll('.project-task-comment')) {
            for (const child of [...comment.children]) {
                wrapWithTestWrapper(child, 'task-comment-child-wrapper');
            }
        }

        assertPostDependenciesTypography(panel.element, 'wrapped');

        const date = panel.element.querySelector('.project-task-comment-date');
        assertTrue(date !== null, 'the wrapper regression check needs a comment date');
        date.style.fontSize = '0.5rem';
        assertThrows(
            () => assertPostDependenciesTypography(panel.element, 'regressed'),
            'wrapped post-Dependencies typography assertions must still detect a real regression',
        );
    } finally {
        restore();
    }
}

export async function testProjectsEmptyRowSpansTheThreeDataColumns() {
    const detail = taskDetail();
    detail.projects = [];
    const {panel, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: detail};
    });
    try {
        const table = panel.element.querySelector('.project-task-projects-table');
        const rows = table.querySelectorAll('tbody tr');
        assertEqual(rows.length, 1);
        assertEqual(rows[0].children.length, 1);
        const empty = rows[0].querySelector('.project-task-empty');
        assertEqual(empty.getAttribute('colspan'), '3',
            'the empty row should span Project name, Project ID, and state');
        assertEqual(empty.colSpan, 3);
        assertEqual(table.querySelector('.project-task-state-select'), null);
        assertEqual(table.querySelector('.project-task-project-remove'), null);
    } finally {
        restore();
    }
}

export async function testDependencyLongTitlesReceiveSpaceAfterContentSizedColumns() {
    const longTitle = 'Long dependency title with enough words to wrap across several lines '.repeat(5);
    const related = (taskId, title) => taskRelatedTask({
        id: taskId,
        title,
        projects: [taskProject({
            projectId: 2,
            projectName: 'Beta',
            slug: 'beta',
            projectIdValue: `ALP-${taskId}`,
            stateId: 21,
            stateName: 'WIP',
            stateKind: 'wip',
            position: 3,
        })],
    });
    const detail = taskDetail({
        dependencies: [related(102, longTitle)],
        dependents: [related(103, `${longTitle} blocked task`)],
    });
    const {panel, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: detail};
    });
    try {
        panel.element.style.position = 'static';
        panel.element.style.width = '640px';
        panel.element.style.maxHeight = 'none';
        const table = panel.element.querySelector('.project-task-dependencies-table');
        const layout = assertDependencyContentColumns(table);
        assertDeepEqual(
            layout.rows.map((row) => row.getAttribute('data-relation')),
            ['dependsOn', 'blocks'],
            'both dependency directions should retain the same sizing contract',
        );
        assertTrue(layout.relationWidth < layout.tableWidth * 0.15,
            `the relation column should shrink below its old 28% share: ${layout.relationWidth}/${layout.tableWidth}`);
        assertTrue(layout.projectWidth < layout.tableWidth * 0.2,
            `the Project ID column should shrink below its old 24% share: ${layout.projectWidth}/${layout.tableWidth}`);
        assertTrue(layout.actionWidth < layout.tableWidth * 0.12,
            'the remove/action column should remain compact');
        for (const row of layout.rows) {
            const title = row.querySelector('.project-task-dependency-title');
            assertWidthClose(
                widthOf(title),
                layout.tableWidth - layout.relationWidth - layout.projectWidth
                    - layout.stateWidth - layout.actionWidth,
                'the long-title column should receive all space left by the compact columns',
            );
            assertTrue(textLineCount(title) > 1, 'a long dependency title should wrap instead of widening the table');
            assertTrue(title.scrollWidth <= title.clientWidth + 1,
                'wrapped title content should not create horizontal cell overflow');
            assertTrue(row.querySelector('.project-task-dependency-link') !== null,
                'the content-sized Project ID should remain a link');
        }
    } finally {
        restore();
    }
}

export async function testDependencyDraftAndLongTitlesFitMinimumWidthViewport() {
    const longTitle = 'A draft beside an exceptionally long dependency title that must wrap safely '.repeat(5);
    const stateName = 'WIP';
    const wideProjectId = 'WWWWWWWWWW-1220';
    const detail = taskDetail({
        dependencies: [taskRelatedTask({
            id: 102,
            title: longTitle,
            projects: [taskProject({
                projectId: 2,
                projectName: 'Beta',
                slug: 'beta',
                projectIdValue: wideProjectId,
                stateId: 21,
                stateName,
                stateKind: 'custom',
                position: 2,
            })],
        })],
        dependents: [],
    });
    const {panel, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        return {status: 200, body: detail};
    });
    let frame = null;
    try {
        panel.element.style.position = 'static';
        panel.element.style.width = '640px';
        panel.element.style.maxHeight = 'none';
        const form = openDependencyDraft(panel);
        const draft = form.closest('tr');
        assertEqual(draft.children.length, 5);
        assertEqual(draft.querySelector('.project-task-dependency-relation-select').value, 'dependsOn');
        assertEqual(draft.querySelector('.project-task-dependency-draft-project').textContent, '—');

        const table = panel.element.querySelector('.project-task-dependencies-table');
        const wideLayout = assertDependencyContentColumns(table);
        assertEqual(wideLayout.rows.length, 2, 'existing and draft rows should share the sizing contract');
        assertTrue(wideLayout.relationWidth < wideLayout.tableWidth * 0.25,
            'the draft relation selector should remain content-sized');
        const wideLink = table.querySelector('.project-task-dependency-link');
        assertWidthClose(
            wideLayout.projectWidth,
            intrinsicWidth(wideLink, 'max-content') + cellPaddingWidth(wideLink.closest('td')),
            'the wide Project ID must size to its unbroken content, not a fixed percentage',
        );
        assertWidthClose(
            widthOf(draft.children[2]),
            wideLayout.tableWidth - wideLayout.relationWidth - wideLayout.projectWidth
                - wideLayout.stateWidth - wideLayout.actionWidth,
            'the draft autocomplete should receive all space left by the compact columns',
        );
        assertDraftControlsContained(draft, 'desktop wide-ID draft');
        assertTrue(panel.element.scrollWidth <= panel.element.clientWidth + 1,
            'desktop wide IDs and unbroken state text must not overflow the panel');

        assertTrue(window.innerWidth > 768, 'the compact-panel fixture should use a wide viewport');
        panel.element.style.width = '480px';
        const compactLayout = assertDependencyContentColumns(table);
        const compactPanelRect = panel.element.getBoundingClientRect();
        const compactTableRect = table.getBoundingClientRect();
        assertTrue(compactTableRect.left >= compactPanelRect.left - 1
            && compactTableRect.right <= compactPanelRect.right + 1,
            'a narrow panel in a wide viewport should contain its dependency table');
        assertTrue(panel.element.scrollWidth <= panel.element.clientWidth + 1,
            'a narrow panel in a wide viewport should not gain horizontal overflow');
        for (const row of compactLayout.rows) {
            assertTrue(widthOf(row.children[2]) > 0,
                'the compact panel should retain positive title/draft space');
        }
        assertDraftControlsContained(draft, 'compact-panel draft');
        panel.element.style.width = '640px';

        frame = await openMeasuredFrame({width: 320, height: 640});
        const {doc, view} = frame;
        const narrowPanel = frame.mount(panel.element, (clone) => {
            clone.style.position = 'static';
            clone.style.width = '100%';
            clone.style.maxWidth = '100%';
            clone.style.maxHeight = 'none';
        });

        assertEqual(view.innerWidth, 320);
        const narrowTable = narrowPanel.querySelector('.project-task-dependencies-table');
        const narrowLayout = assertDependencyContentColumns(narrowTable);
        assertEqual(narrowLayout.rows.length, 2);
        for (const row of narrowLayout.rows) {
            const draft = row.classList.contains('project-task-dependency-draft');
            assertTrue(widthOf(row.children[2]) >= (draft ? 24 : 40),
                'the title/draft column should retain usable space at narrow width');
            assertTrue(widthOf(row.children[4]) >= 43.99,
                'the narrow action cell must remain at least 2.75rem');
            assertEqual(styleFor(row.querySelector('.project-task-dependency-state')).fontSize, '12px',
                'narrow state text must remain 0.75rem');
            const project = row.querySelector(
                '.project-task-dependency-link, .project-task-dependency-draft-project',
            );
            assertEqual(styleFor(project).fontSize, '12px',
                'existing and draft Project ID text must share the 0.75rem narrow size');
        }
        const existingTitle = narrowTable.querySelector(
            '.project-task-dependency:not(.project-task-dependency-draft) .project-task-dependency-title',
        );
        assertTrue(textLineCount(existingTitle) > 1,
            'the existing long title should wrap in the narrow title column');
        assertTrue(existingTitle.scrollWidth <= existingTitle.clientWidth + 1);

        const narrowDraft = narrowTable.querySelector('.project-task-dependency-draft');
        assertDraftControlsContained(narrowDraft, 'sub-430 draft');
        const panelRect = narrowPanel.getBoundingClientRect();
        const tableRect = narrowTable.getBoundingClientRect();
        assertTrue(tableRect.left >= panelRect.left - 1 && tableRect.right <= panelRect.right + 1,
            'the dependency table should stay inside the narrow panel');
        assertTrue(narrowPanel.scrollWidth <= narrowPanel.clientWidth + 1,
            `the narrow panel should not gain horizontal overflow: ${narrowPanel.scrollWidth}/${narrowPanel.clientWidth}`);
        assertTrue(panelRect.width >= 430,
            'the task view must remain at least 430px wide at every viewport');
        assertEqual(styleFor(narrowPanel).minWidth, '430px',
            'the computed panel min-width must be 430px at every viewport');
        assertTrue(doc.documentElement.scrollWidth > view.innerWidth,
            'the sub-430 page must be allowed to scroll horizontally');
        assertTrue(doc.documentElement.scrollWidth > doc.documentElement.clientWidth + 1,
            'the sub-430 page must have a horizontal scroll range');
        assertNoHorizontalScrollAncestors(narrowTable, 'sub-430 draft', true);

        const rootFontSize = Number.parseFloat(view.getComputedStyle(doc.documentElement).fontSize);
        const expectedSize = (rem) => `${Number((rootFontSize * rem).toFixed(4))}px`;
        for (const theme of ['light', 'dark']) {
            doc.documentElement.dataset.theme = theme;
            for (const [selector, rem] of [
                ['.project-task-state-select', 0.75],
                ['.project-task-dependency-relation-select', 0.65],
                ['.project-task-dependency-form .field-input', 0.75],
            ]) {
                assertEqual(view.getComputedStyle(narrowPanel.querySelector(selector)).fontSize, expectedSize(rem),
                    `${theme} narrow ${selector} should retain its required typography`);
            }
        }
        const probe = doc.createElement('span');
        probe.style.color = 'var(--color-text)';
        doc.body.append(probe);
        const expectedColor = view.getComputedStyle(probe).color;
        probe.remove();
        assertEqual(
            view.getComputedStyle(narrowPanel.querySelector('input[name="title"]')).color,
            expectedColor,
            'the narrow dark theme should retain semantic control colors',
        );
    } finally {
        frame?.close();
        restore();
    }
}

export async function testDependencyWideProjectIdsFitMinimumWidthBoardLayout() {
    const longTitle = 'Long dependency title with enough words to wrap across several lines '.repeat(5);
    const related = (taskId, stateName, stateKind) => taskRelatedTask({
        id: taskId,
        title: longTitle,
        projects: [taskProject({
            projectId: 1,
            projectName: 'Alpha',
            slug: 'alpha',
            projectIdValue: 'ALP-102',
            stateId: stateKind === 'done' ? 15 : 12,
            stateName,
            stateKind,
            position: stateKind === 'done' ? 5 : 3,
        })],
    });
    const detail = taskDetail({
        dependencies: [related(102, 'WIP', 'wip')],
        dependents: [related(103, 'Done', 'done')],
    });
    const mutation = deferred();
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments: []}};
        }
        if (path === '/api/projects/tasks/suggest') {
            return {status: 200, body: {tasks: [{
                id: 999,
                title: 'Draft target',
                projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: 'ALP-102'}],
            }]}};
        }
        if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
            return mutation.promise;
        }
        return {status: 200, body: detail};
    });
    let layout = null;
    let frame = null;
    try {
        assertDependencyStateBadge(
            panel.element.querySelector('.project-task-dependency[data-task-id="102"]'),
            'WIP',
            'Dependency state for ALP-102: WIP',
        );
        assertDependencyStateBadge(
            panel.element.querySelector('.project-task-dependent[data-task-id="103"]'),
            'Done',
            'Blocked task state for ALP-102: Done',
        );
        layout = attachBoardLayout(panel.element);
        frame = await openMeasuredFrame({width: VIEWPORT_WIDTHS[0], height: 800});
        const {doc, view} = frame;
        const layoutCache = createMeasuredLayoutCache();

        const measureStage = (stage) => {
            const board = frame.mount(layout);
            const boardPanel = board.querySelector('.project-task-panel');
            const table = boardPanel.querySelector('.project-task-dependencies-table');
            const links = [...boardPanel.querySelectorAll('.project-task-dependency-link')];
            const draftProject = boardPanel.querySelector('.project-task-dependency-draft-project span');
            assertEqual(links.length, 2, 'the real grid fixture needs both dependency directions');
            if (stage === 'existing') {
                assertEqual(draftProject, null, 'the existing stage must not contain a draft');
            } else {
                assertEqual(draftProject.textContent, stage === 'blank-draft' ? '—' : '🏷️ ALP-102');
            }
            for (const viewportWidth of VIEWPORT_WIDTHS) {
                frame.setViewport(viewportWidth);
                assertEqual(view.innerWidth, viewportWidth);
                const panelStyle = styleFor(boardPanel);
                const queryWidth = boardPanel.getBoundingClientRect().width
                    - Number.parseFloat(panelStyle.borderLeftWidth) - Number.parseFloat(panelStyle.borderRightWidth)
                    - Number.parseFloat(panelStyle.paddingLeft) - Number.parseFloat(panelStyle.paddingRight);
                const expectedProjectSize = queryWidth <= 768 ? '12px' : '16px';
                const expectedDraftRelationSize = queryWidth <= 480 ? 10.4 : 12;
                const minimumActionWidth = 44;
                const sub430 = viewportWidth < 430;
                const rootFontSize = Number.parseFloat(view.getComputedStyle(doc.documentElement).fontSize);
                const expectedSize = (rem) => `${Number((rootFontSize * rem).toFixed(4))}px`;

                for (const theme of THEMES) {
                    doc.documentElement.dataset.theme = theme;
                    for (const projectId of ['ALP-102', 'SMC-138', 'WWWWWWWW-1', 'WWWWWWWWWW-1220']) {
                        for (const link of links) {
                            link.textContent = `🏷️ ${projectId}`;
                        }
                        if (draftProject !== null) {
                            draftProject.textContent = stage === 'blank-draft' ? '—' : `🏷️ ${projectId}`;
                        }
                        const label = `${stage}/${theme}/${viewportWidth}/${projectId}`;
                        measureDependencyLayout(
                            layoutCache,
                            table,
                            boardPanel,
                            label,
                            [stage, projectId],
                            {pageScrollExpected: sub430},
                        );
                        for (const row of table.querySelectorAll('tr.project-task-dependency')) {
                            const draft = row.classList.contains('project-task-dependency-draft');
                            assertTrue(widthOf(row.children[2]) >= (draft ? 24 : 40),
                                `${label}: usable title width`);
                            assertTrue(widthOf(row.children[4]) + 0.01 >= minimumActionWidth,
                                `${label}: action cell must remain usable`);
                            assertEqual(styleFor(row.querySelector('.project-task-dependency-state')).fontSize, '12px',
                                `${label}: state text must remain 0.75rem`);
                            const relation = row.querySelector(
                                '.project-task-dependency-relation-select, .project-task-dependency-relation-icon',
                            );
                            const expectedRelationSize = draft ? expectedDraftRelationSize : 16;
                            assertTrue(
                                Math.abs(Number.parseFloat(styleFor(relation).fontSize) - expectedRelationSize) < 0.01,
                                `${label}: relation text must remain readable`,
                            );
                            const project = row.querySelector(
                                '.project-task-dependency-link, .project-task-dependency-draft-project',
                            );
                            assertEqual(styleFor(project).fontSize, expectedProjectSize,
                                `${label}: existing and draft Project ID sizing must match the container`);
                        }
                    }
                    for (const [selector, rem] of [
                        ['.project-task-title-section .field-label', 0.9],
                        ['.project-task-title-section input', 1],
                        ['.project-task-description-section .field-label', 0.9],
                        ['.project-task-description-section textarea', 1],
                        ['.project-task-comment-form > .field-label', 0.9],
                        ['.project-task-comment-input', 1],
                    ]) {
                        assertEqual(styleFor(boardPanel.querySelector(selector)).fontSize, expectedSize(rem),
                            `${stage}/${theme}/${viewportWidth}: post-Dependencies ${selector} baseline`);
                    }
                }
            }
        };

        measureStage('existing');
        const form = openDependencyDraft(panel);
        assertDraftStatePlaceholder(form.closest('tr'));
        measureStage('blank-draft');
        inputValue(form.querySelector('input[name="taskId"]'), 'draft');
        await new Promise((resolve) => setTimeout(resolve, 300));
        await settle(12);
        const option = panel.element.querySelector('[data-suggestion-id="999"]');
        assertTrue(option !== null, 'the real grid fixture needs a selected draft suggestion');
        option.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, button: 0}));
        await settle(12);
        const selectedDraft = panel.element.querySelector('.project-task-dependency-draft');
        assertTrue(selectedDraft !== null, 'suggestion selection must retain the pending draft');
        assertEqual(selectedDraft.children[1].textContent, '🏷️ ALP-102');
        assertDraftStatePlaceholder(selectedDraft);
        measureStage('selected-draft');
    } finally {
        mutation.resolve({status: 500});
        await settle(12);
        restore();
        frame?.close();
        layout?.remove();
    }
}

export async function testDependencyLongStateWrapsWithinMeasuredCapsInRealGrid() {
    const longState = 'Pending dependency review with extended context';
    const longTitle = 'Long related-task title that must retain usable space beside a wrapped state '.repeat(4);
    let frame = null;
    try {
        frame = await openMeasuredFrame({width: VIEWPORT_WIDTHS[0], height: 800});
        const {doc, view} = frame;
        const layoutCache = createMeasuredLayoutCache();
        for (const id of ['ALP-102', 'WWWWWWWWWW-1220']) {
            const related = (taskId) => taskRelatedTask({
                id: taskId,
                title: longTitle,
                projects: [taskProject({
                    projectId: 1,
                    projectName: 'Alpha',
                    slug: 'alpha',
                    projectIdValue: id,
                    stateId: 21,
                    stateName: longState,
                    stateKind: 'custom',
                    position: 2,
                })],
            });
            const detail = taskDetail({dependencies: [related(102)], dependents: [related(103)]});
            const mutation = deferred();
            const {panel, restore} = await mountPanel((url, options = {}) => {
                const path = new URL(url, 'http://localhost').pathname;
                if (path === '/api/projects/tasks/101/comments') {
                    return {status: 200, body: {comments: []}};
                }
                if (path === '/api/projects/tasks/suggest') {
                    return {status: 200, body: {tasks: [{
                        id: 999,
                        title: 'Draft target',
                        projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: id}],
                    }]}};
                }
                if (path === '/api/projects/tasks/101/dependencies' && options.method === 'POST') {
                    return mutation.promise;
                }
                return {status: 200, body: detail};
            });
            let layout = null;
            try {
                openProjectForm(panel);
                layout = attachBoardLayout(panel.element);

                const measureStage = (stage) => {
                    const board = frame.mount(layout);
                    const boardPanel = board.querySelector('.project-task-panel');
                    const table = boardPanel.querySelector('.project-task-dependencies-table');
                    for (const viewportWidth of VIEWPORT_WIDTHS) {
                        frame.setViewport(viewportWidth);
                        assertEqual(view.innerWidth, viewportWidth);
                        const panelStyle = styleFor(boardPanel);
                        const queryWidth = boardPanel.getBoundingClientRect().width
                            - Number.parseFloat(panelStyle.borderLeftWidth)
                            - Number.parseFloat(panelStyle.borderRightWidth)
                            - Number.parseFloat(panelStyle.paddingLeft) - Number.parseFloat(panelStyle.paddingRight);
                        const stateCap = queryWidth <= 768 ? 73 : 93;
                        const sub430 = viewportWidth < 430;
                        let lightSignature = null;
                        let lightRefinementSignature = null;
                        for (const theme of THEMES) {
                            doc.documentElement.dataset.theme = theme;
                            const existingRows = [...table.querySelectorAll(
                                'tr.project-task-dependency:not(.project-task-dependency-draft)',
                            )];
                            assertDeepEqual(existingRows.map((row) => row.getAttribute('data-relation')),
                                ['dependsOn', 'blocks'], `${id}/${stage}: both directions must be present`);
                            for (const row of existingRows) {
                                const badge = row.querySelector('.project-task-dependency-state');
                                const direction = row.getAttribute('data-relation') === 'blocks'
                                    ? 'Blocked task'
                                    : 'Dependency';
                                badge.textContent = longState;
                                badge.setAttribute('aria-label', `${direction} state for ${id}: ${longState}`);
                            }
                            const label = `${id}/${stage}/${theme}/${viewportWidth}`;
                            const signature = measureDependencyLayout(
                                layoutCache,
                                table,
                                boardPanel,
                                label,
                                [id, stage, longState],
                                {pageScrollExpected: sub430},
                            );
                            assertTrue(boardPanel.querySelector('.project-task-project-form').hidden === false,
                                `${label}: SMC-137 disclosure must remain open`);
                            for (const row of table.querySelectorAll('tr.project-task-dependency')) {
                                const draft = row.classList.contains('project-task-dependency-draft');
                                const badge = row.querySelector('.project-task-dependency-state');
                                assertTrue(widthOf(row.children[2]) >= (draft ? 24 : 40),
                                    `${label}: title must remain usable`);
                                assertTrue(Math.abs(widthOf(row.children[4]) - 44) < 0.01,
                                    `${label}: action cell must remain 44px`);
                                assertEqual(styleFor(badge).fontSize, '12px', `${label}: state font must remain 12px`);
                                assertTrue(widthOf(row.children[3]) <= stateCap + 0.001,
                                    `${label}: state cell must not exceed ${stateCap}px`);
                                assertEqual(styleFor(row.children[3]).maxWidth, `${stateCap}px`);
                                const project = row.querySelector(
                                    '.project-task-dependency-link, .project-task-dependency-draft-project',
                                );
                                assertEqual(styleFor(project).fontSize, queryWidth <= 768 ? '12px' : '16px');
                                assertSingleLine(project, `${label}: Project ID`);
                                if (draft) {
                                    assertDraftStatePlaceholder(row);
                                    assertSingleLine(badge, `${label}: draft placeholder`);
                                    assertEqual(row.querySelector('.project-task-dependency-submit'), null,
                                        `${label}: draft must not have an Add dependency button`);
                                    assertDraftControlsContained(row, label);
                                } else {
                                    const direction = row.getAttribute('data-relation') === 'blocks'
                                        ? 'Blocked task'
                                        : 'Dependency';
                                    assertDependencyStateBadge(row, longState,
                                        `${direction} state for ${id}: ${longState}`);
                                    assertTrue(textLineCount(badge) > 1,
                                        `${label}: the 47-character state must wrap`);
                                    assertEqual(badge.textContent, longState,
                                        `${label}: wrapping must preserve the full visible state`);
                                }
                            }
                            if (theme === 'light') {
                                lightSignature = signature;
                            } else {
                                assertDeepEqual(signature, lightSignature, `${label}: light/dark geometry must match`);
                            }

                            for (const row of existingRows) {
                                const badge = row.querySelector('.project-task-dependency-state');
                                const direction = row.getAttribute('data-relation') === 'blocks'
                                    ? 'Blocked task'
                                    : 'Dependency';
                                badge.textContent = 'Refinement';
                                badge.setAttribute('aria-label', `${direction} state for ${id}: Refinement`);
                            }
                            const refinementLabel = `${label}/Refinement`;
                            const refinementSignature = measureDependencyLayout(
                                layoutCache,
                                table,
                                boardPanel,
                                refinementLabel,
                                [id, stage, 'Refinement'],
                                {pageScrollExpected: sub430},
                            );
                            for (const row of existingRows) {
                                const badge = row.querySelector('.project-task-dependency-state');
                                assertEqual(badge.textContent, 'Refinement');
                                assertSingleLine(badge, `${refinementLabel}: Refinement must fit on one line`);
                                assertTrue(widthOf(row.children[3]) <= stateCap + 0.001,
                                    `${refinementLabel}: Refinement exceeds the measured cap`);
                            }
                            if (theme === 'light') {
                                lightRefinementSignature = refinementSignature;
                            } else {
                                assertDeepEqual(refinementSignature, lightRefinementSignature,
                                    `${refinementLabel}: light/dark geometry must match`);
                            }
                        }
                    }
                };

                measureStage('existing');
                const form = openDependencyDraft(panel);
                inputValue(form.querySelector('input[name="taskId"]'), 'draft');
                await new Promise((resolve) => setTimeout(resolve, 300));
                await settle(12);
                const option = panel.element.querySelector('[data-suggestion-id="999"]');
                assertTrue(option !== null, `${id}: the selected-draft suggestion must be available`);
                option.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, button: 0}));
                await settle(12);
                const selectedDraft = panel.element.querySelector('.project-task-dependency-draft');
                assertTrue(selectedDraft !== null, `${id}: suggestion selection must retain the draft`);
                assertEqual(selectedDraft.children[1].textContent, `🏷️ ${id}`);
                assertDraftStatePlaceholder(selectedDraft);
                measureStage('selected-draft');
            } finally {
                mutation.resolve({status: 500});
                await settle(12);
                restore();
                layout?.remove();
            }
        }
    } finally {
        frame?.close();
    }
}

export async function testDependencyResponsiveBreakpointSweepKeepsRealGridGeometry() {
    const wideId = 'WWWWWWWWWW-1220';
    const longState = 'Pending dependency review with extended context';
    const unbrokenState = 'UnbrokenStateTokenUnbrokenStateTokenUnbrokenStateTokenUnbrokenStateTokenUnbrokenStateToken';
    const stateFixtures = ['Refinement', longState, 'WIP', unbrokenState];
    const criticalWidths = new Set([
        320, 430, 431, 450, 451, 452, 480, 514, 515, 516, 640, 674, 675, 676, 704, 705, 768, 1024,
    ]);
    const darkRepeatMutations = new Map([
        [675, {queryWidth: 641, cellWidth: 167.390625, naturalWidth: 187.415625}],
        [451, {queryWidth: 417, cellWidth: 161.015625, naturalWidth: 181.015625}],
    ]);
    const widths = [...criticalWidths];
    for (let width = 430; width <= 768; width += 48) {
        widths.push(width);
    }
    widths.push(768);
    const orderedWidths = [...new Set(widths)].sort((left, right) => left - right);
    const longTitle = 'A long related-task title that must wrap without sizing the other columns '.repeat(4);

    const buildTemplate = async (draftDirection) => {
        const related = (taskId) => taskRelatedTask({
            id: taskId,
            title: longTitle,
            projects: [taskProject({
                projectId: 1,
                projectName: 'Alpha',
                slug: 'alpha',
                projectIdValue: wideId,
                stateId: 21,
                stateName: longState,
                stateKind: 'custom',
                position: 2,
            })],
        });
        const detail = taskDetail({dependencies: [related(102)], dependents: [related(103)]});
        const mutation = deferred();
        const {panel, restore} = await mountPanel((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
                return {status: 200, body: detail};
            }
            if (path === '/api/projects/tasks/suggest') {
                return {status: 200, body: {tasks: [{
                    id: 999,
                    title: 'Draft target',
                    projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: wideId}],
                }]}};
            }
            if (path.endsWith('/dependencies') && options.method === 'POST') {
                return mutation.promise;
            }
            return {status: 204};
        });
        let layout = null;
        try {
            openProjectForm(panel);
            const form = openDependencyDraft(panel);
            if (draftDirection === 'blocks') {
                changeValue(form.closest('tr').querySelector('.project-task-dependency-relation-select'), 'blocks');
            }
            inputValue(form.querySelector('input[name="taskId"]'), 'draft');
            await new Promise((resolve) => setTimeout(resolve, 300));
            await settle(12);
            const option = panel.element.querySelector('[data-suggestion-id="999"]');
            assertTrue(option !== null, `${draftDirection}: the sweep needs a selected draft suggestion`);
            option.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, button: 0}));
            await settle(12);
            const selected = panel.element.querySelector('.project-task-dependency-draft');
            assertTrue(selected !== null, `${draftDirection}: the sweep needs a pending selected draft`);
            assertEqual(selected.getAttribute('data-relation'), draftDirection);
            assertEqual(selected.children[1].textContent, `🏷️ ${wideId}`);

            layout = attachBoardLayout(panel.element);
            return layout.cloneNode(true);
        } finally {
            mutation.resolve({status: 500});
            await settle(12);
            restore();
            layout?.remove();
            panel.element.remove();
        }
    };

    const dependsOnTemplate = await buildTemplate('dependsOn');
    const blocksTemplate = await buildTemplate('blocks');
    const variants = [
        {template: dependsOnTemplate, stage: 'selected-draft', direction: 'dependsOn'},
        {template: blocksTemplate, stage: 'selected-draft', direction: 'blocks'},
        {template: dependsOnTemplate, stage: 'existing', direction: null},
    ];

    const frame = await openMeasuredFrame({width: 1024, height: 800});
    const {doc, view} = frame;
    const layoutCache = createMeasuredLayoutCache();
    try {
        for (const variant of variants) {
            const board = frame.mount(variant.template, variant.stage === 'existing'
                ? (element) => element.querySelector('.project-task-dependency-draft')?.remove()
                : null);
            const boardPanel = board.querySelector('.project-task-panel');
            const table = boardPanel.querySelector('.project-task-dependencies-table');
            const dependencyRows = [...table.querySelectorAll('tr.project-task-dependency')];
            const rowInfo = dependencyRows.map((row) => ({
                row,
                isDraft: row.classList.contains('project-task-dependency-draft'),
                badge: row.querySelector('.project-task-dependency-state'),
                project: row.querySelector(
                    '.project-task-dependency-link, .project-task-dependency-draft-project',
                ),
                direction: row.getAttribute('data-relation') === 'blocks' ? 'Blocked task' : 'Dependency',
            }));
            const existingRows = rowInfo.filter((info) => !info.isDraft).map((info) => info.row);
            const existingBadges = rowInfo.filter((info) => !info.isDraft);
            const draft = table.querySelector('.project-task-dependency-draft');
            if (variant.stage === 'existing') {
                assertEqual(draft, null, 'the existing stage must not contain a draft');
            } else {
                assertTrue(draft !== null, `${variant.stage}: the selected stage needs its draft`);
                assertEqual(draft.getAttribute('data-relation'), variant.direction);
            }
            assertTrue(boardPanel.querySelector('.project-task-project-form').hidden === false,
                `${variant.stage}: SMC-137 disclosure must remain open`);

            for (const viewportWidth of orderedWidths) {
                frame.setViewport(viewportWidth);
                assertEqual(view.innerWidth, viewportWidth, `sweep iframe viewport ${viewportWidth}`);
                assertDeepEqual(existingRows.map((row) => row.getAttribute('data-relation')),
                    ['dependsOn', 'blocks'], `${variant.stage}/${viewportWidth}: both existing directions`);
                const queryWidth = dependencyQueryWidth(boardPanel);
                assertTrue(queryWidth <= 768,
                    `${variant.stage}/${viewportWidth}: the real-grid sweep must exercise the compact range`);

                const measureSizedPanel = (theme, state, forceIntrinsic = false) => {
                    doc.documentElement.dataset.theme = theme;
                    const label = `${variant.stage}/${variant.direction ?? 'both'}/${theme}/${viewportWidth}/${state}`;
                    const signature = measureDependencyLayout(
                        layoutCache,
                        table,
                        boardPanel,
                        label,
                        [variant.stage, variant.direction, state],
                        {pageScrollExpected: viewportWidth < 430, forceIntrinsic},
                    );
                    return {signature, label};
                };

                const measuredStates = stateFixtures.filter((state) => (
                    criticalWidths.has(viewportWidth) || ['Refinement', longState].includes(state)
                ));
                const lightSignatures = new Map();
                for (const theme of THEMES) {
                    for (const state of measuredStates) {
                        for (const {badge, direction} of existingBadges) {
                            badge.textContent = state;
                            badge.setAttribute('aria-label', `${direction} state for ${wideId}: ${state}`);
                        }
                        const mutation = theme === 'dark' && variant.stage === 'existing' && state === 'Refinement'
                            ? darkRepeatMutations.get(viewportWidth) ?? null
                            : null;
                        if (mutation !== null) {
                            const mutationStyle = doc.createElement('style');
                            mutationStyle.textContent = `
                                @container task-panel (min-width: ${mutation.queryWidth}px) and (max-width: ${mutation.queryWidth}px) {
                                    .project-task-dependencies-table td:nth-child(2) {
                                        min-width: ${mutation.cellWidth}px;
                                        max-width: ${mutation.cellWidth}px;
                                    }
                                    .project-task-dependencies-table .project-task-dependency-link {
                                        word-spacing: 20px;
                                    }
                                }
                            `;
                            doc.head.append(mutationStyle);
                            try {
                                const error = await assertRejects(
                                    () => measureSizedPanel(theme, state, true),
                                    `the ${viewportWidth}px dark-repeat mutation must fail the content-sizing guard`,
                                );
                                assertTrue(error.message.includes('the Project ID column should be content-sized'),
                                    `the dark mutation must fail with the content-sizing message: ${error.message}`);
                                assertTrue(error.message.includes(`expected ${mutation.naturalWidth}px`),
                                    `the dark mutation must measure natural width ${mutation.naturalWidth}px: ${error.message}`);
                                assertTrue(error.message.includes(`got ${mutation.cellWidth}px`),
                                    `the dark mutation must report fixed cell width ${mutation.cellWidth}px: ${error.message}`);
                            } finally {
                                mutationStyle.remove();
                            }
                        }
                        const {signature, label} = measureSizedPanel(theme, state);
                        for (const {
                            row, isDraft, badge, project, direction,
                        } of rowInfo) {
                            assertTrue(widthOf(row.children[2]) >= (isDraft ? 24 : 40),
                                `${label}: usable title width`);
                            assertTrue(Math.abs(widthOf(row.children[4]) - 44) < 0.01,
                                `${label}: action cell must remain 44px`);
                            assertEqual(styleFor(project).fontSize, '12px', `${label}: Project ID font`);
                            assertSingleLine(project, `${label}: Project ID must remain one line`);
                            assertEqual(styleFor(badge).fontSize, '12px', `${label}: state font`);
                            assertEqual(styleFor(row.children[3]).maxWidth, '73px',
                                `${label}: compact state cap`);
                            assertTrue(widthOf(row.children[3]) <= 73.001,
                                `${label}: state cell must stay within 73px`);
                            if (isDraft) {
                                assertDraftStatePlaceholder(row);
                                assertSingleLine(badge, `${label}: draft placeholder`);
                                assertEqual(row.querySelector('.project-task-dependency-submit'), null,
                                    `${label}: draft must not have an Add dependency button`);
                            } else {
                                assertDependencyStateBadge(row, state, `${direction} state for ${wideId}: ${state}`);
                                assertEqual(badge.textContent, state, `${label}: full state text`);
                                if (state === 'Refinement' || state === 'WIP') {
                                    assertSingleLine(badge, `${label}: short state must remain one line`);
                                } else {
                                    assertTrue(textLineCount(badge) > 1, `${label}: long state must wrap`);
                                }
                            }
                        }
                        if (theme === 'light') {
                            lightSignatures.set(state, signature);
                        } else {
                            assertDeepEqual(signature, lightSignatures.get(state), `${label}: light/dark geometry must match`);
                        }
                    }
                }
            }
        }

        // Mutation regression at the exact 641px container query used by the
        // registered 675px viewport. The override is local to this clone.
        frame.setViewport(675);
        const mutationBoard = frame.mount(dependsOnTemplate);
        doc.documentElement.dataset.theme = 'light';
        const mutationPanel = mutationBoard.querySelector('.project-task-panel');
        const mutationTable = mutationPanel.querySelector('.project-task-dependencies-table');
        for (const row of mutationTable.querySelectorAll(
            'tr.project-task-dependency:not(.project-task-dependency-draft)',
        )) {
            const badge = row.querySelector('.project-task-dependency-state');
            const direction = row.getAttribute('data-relation') === 'blocks' ? 'Blocked task' : 'Dependency';
            badge.textContent = 'Refinement';
            badge.setAttribute('aria-label', `${direction} state for ${wideId}: Refinement`);
        }
        assertEqual(view.innerWidth, 675, 'the mutation control must use the registered 675px viewport');
        assertEqual(dependencyQueryWidth(mutationPanel), 641,
            'the mutation control must hit the exact 641px container query');
        const mutationStyle = doc.createElement('style');
        mutationStyle.textContent = `
            @container task-panel (min-width: 641px) and (max-width: 641px) {
                .project-task-dependencies-table td:nth-child(2) {
                    min-width: 180px;
                }
            }
        `;
        doc.head.append(mutationStyle);
        try {
            const error = assertThrows(
                () => assertDependencyContentColumns(mutationTable),
                'the 675px Project ID minimum-width mutation must fail the content-sizing guard',
            );
            assertTrue(error.message.includes('the Project ID column should be content-sized'),
                `the mutation must fail with the content-sizing message: ${error.message}`);
            assertTrue(error.message.includes('got 180px'),
                `the mutation must report the forced 180px cell: ${error.message}`);
        } finally {
            mutationStyle.remove();
        }
    } finally {
        frame.close();
    }
}

export async function testDependencyNoBreakColumnsFitMinimumWidthContract() {
    const projectIds = ['ALP-102', 'SMC-138', 'WWWWWWWW-1', 'WWWWWWWWWW-1220'];
    const scenarios = VIEWPORT_WIDTHS.map((width) => ({
        width,
        label: width === 1024 ? 'desktop-1024'
            : width === 640 ? 'desktop-640' : `viewport-${width}`,
    }));
    let frame = null;
    const layoutCache = createMeasuredLayoutCache();

    const measureScenario = (clone, table, id, stage, scenario) => {
        const viewportWidth = scenario.width;
        frame.setViewport(viewportWidth);
        assertEqual(frame.view.innerWidth, viewportWidth, `${id}/${stage}: iframe viewport`);
        const {doc, view} = frame;
        const panelStyle = styleFor(clone);
        const queryWidth = clone.getBoundingClientRect().width
            - Number.parseFloat(panelStyle.borderLeftWidth) - Number.parseFloat(panelStyle.borderRightWidth)
            - Number.parseFloat(panelStyle.paddingLeft) - Number.parseFloat(panelStyle.paddingRight);
        const narrow = queryWidth <= 768;
        let lightSignature = null;
        for (const theme of THEMES) {
            doc.documentElement.dataset.theme = theme;
            const label = `${id}/${stage}/${theme}/${scenario.label}`;
            const sub430 = viewportWidth < 430;
            const signature = measureDependencyLayout(
                layoutCache,
                table,
                clone,
                label,
                [id, stage],
                {pageScrollExpected: sub430},
            );
            const projectFonts = new Set();
            for (const row of table.querySelectorAll('tr.project-task-dependency')) {
                const draft = row.classList.contains('project-task-dependency-draft');
                assertTrue(widthOf(row.children[2]) >= (draft ? 24 : 40),
                    `${label}: usable title width for ${draft ? 'draft' : 'existing'} row`);
                const minimumActionWidth = 44;
                assertTrue(widthOf(row.children[4]) + 0.01 >= minimumActionWidth,
                    `${label}: action cell must remain at least ${minimumActionWidth}px`);
                const badge = row.querySelector('.project-task-dependency-state');
                assertEqual(styleFor(badge).fontSize, '12px',
                    `${label}: state text must remain 0.75rem`);
                const relation = row.querySelector(
                    '.project-task-dependency-relation-select, .project-task-dependency-relation-icon',
                );
                const expectedRelationSize = draft ? (queryWidth <= 480 ? 10.4 : 12) : 16;
                assertTrue(Math.abs(Number.parseFloat(styleFor(relation).fontSize) - expectedRelationSize) < 0.01,
                    `${label}: relation size must remain readable`);
                const project = row.querySelector(
                    '.project-task-dependency-link, .project-task-dependency-draft-project',
                );
                const expectedProjectSize = narrow ? '12px' : '16px';
                assertEqual(styleFor(project).fontSize, expectedProjectSize,
                    `${label}: Dependencies Project ID sizing`);
                projectFonts.add(styleFor(project).fontSize);
                if (draft) {
                    assertEqual(row.querySelector('.project-task-dependency-submit'), null,
                        `${label}: draft must not have an Add dependency button`);
                }
            }
            assertEqual(projectFonts.size, 1,
                `${label}: existing and draft Project ID text must share narrow sizing`);
            assertTrue(clone.querySelector('.project-task-project-form').hidden === false,
                `${label}: SMC-137 Projects disclosure must remain open`);
            if (scenario.width <= 430) {
                for (const title of clone.querySelectorAll(
                    '.project-task-dependency:not(.project-task-dependency-draft) '
                    + '.project-task-dependency-title-text',
                )) {
                    assertTrue(textLineCount(title) > 1,
                        `${label}: only the long title should wrap`);
                }
            }
            if (theme === 'light') {
                lightSignature = signature;
            } else {
                assertDeepEqual(signature, lightSignature,
                    `${id}/${stage}/${scenario.label}: light/dark geometry must match`);
            }
        }
    };

    const verifyId = async (id) => {
        const prefix = id.replace(/-[0-9]+$/, '');
        const longTitle = 'A long related-task title that must wrap without sizing the other columns '.repeat(4);
        const related = (taskId, stateName, stateKind) => taskRelatedTask({
            id: taskId,
            title: longTitle,
            projects: [
                taskProject({
                    projectId: 1,
                    projectName: 'Alpha',
                    slug: 'alpha',
                    projectIdValue: id,
                    stateId: 12,
                    stateName,
                    stateKind,
                    position: 3,
                }),
                taskProject({
                    projectId: 2,
                    projectName: 'Beta',
                    slug: 'beta',
                    projectIdValue: `BET-${taskId}`,
                    stateId: 16,
                    stateName: 'Rejected',
                    stateKind: 'rejected',
                    position: 6,
                }),
            ],
        });
        const detail = taskDetail({
            dependencies: [related(102, 'WIP', 'wip')],
            dependents: [related(103, 'Done', 'done')],
        });
        detail.projects[0].projectIdValue = `${prefix}-101`;
        const mutation = deferred();
        const {panel, restore} = await mountPanel((url, options = {}) => {
            const path = new URL(url, 'http://localhost').pathname;
            if (path === '/api/projects/tasks/101/comments') {
                return {status: 200, body: {comments: []}};
            }
            if (path === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
                return {status: 200, body: detail};
            }
            if (path === '/api/projects/tasks/suggest') {
                return {status: 200, body: {tasks: [{
                    id: 999,
                    title: 'Draft target',
                    projects: [{projectId: 1, projectName: 'Alpha', projectIdValue: id}],
                }]}};
            }
            if (path.endsWith('/dependencies') && options.method === 'POST') {
                return mutation.promise;
            }
            return {status: 204};
        });

        const assertBadges = (stage) => {
            assertDependencyStateBadge(
                panel.element.querySelector('.project-task-dependency[data-task-id="102"]'),
                'WIP',
                `Dependency state for ${id}: WIP`,
            );
            assertDependencyStateBadge(
                panel.element.querySelector('.project-task-dependent[data-task-id="103"]'),
                'Done',
                `Blocked task state for ${id}: Done`,
            );
            if (stage !== 'existing') {
                assertDraftStatePlaceholder(panel.element.querySelector('.project-task-dependency-draft'));
            }
        };
        const measureStage = (stage) => {
            assertBadges(stage);
            const clone = frame.mount(panel.element, (element) => {
                element.style.position = 'sticky';
                element.style.width = '100%';
                element.style.maxWidth = '100%';
                element.style.maxHeight = '160px';
                element.style.margin = '0';
            });
            const table = clone.querySelector('.project-task-dependencies-table');
            for (const scenario of scenarios) {
                measureScenario(clone, table, id, stage, scenario);
            }
        };

        try {
            panel.element.style.position = 'static';
            panel.element.style.maxHeight = 'none';
            panel.element.style.margin = '0';
            openProjectForm(panel);

            measureStage('existing');

            const form = openDependencyDraft(panel);
            measureStage('blank-draft');

            changeValue(form.closest('tr').querySelector('.project-task-dependency-relation-select'), 'blocks');
            inputValue(form.querySelector('input[name="taskId"]'), 'draft');
            await new Promise((resolve) => setTimeout(resolve, 300));
            await settle(12);
            const option = panel.element.querySelector('[data-suggestion-id="999"]');
            assertTrue(option !== null, `${id}: the mocked draft suggestion should be available`);
            option.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, button: 0}));
            await settle(12);
            const selectedDraft = panel.element.querySelector('.project-task-dependency-draft');
            assertTrue(selectedDraft !== null, `${id}: suggestion selection must retain the pending draft row`);
            assertEqual(selectedDraft.getAttribute('data-relation'), 'blocks',
                `${id}: the selected pending draft must cover the Blocks direction`);
            assertEqual(selectedDraft.getAttribute('aria-busy'), 'true',
                `${id}: the selected draft must remain pending during measurement`);
            assertEqual(
                selectedDraft.children[1].textContent,
                `🏷️ ${id}`,
                `${id}: suggestion selection must update the real draft Project ID`,
            );
            measureStage('selected-draft');
        } finally {
            mutation.resolve({status: 500});
            await settle(12);
            restore();
        }
    };

    try {
        frame = await openMeasuredFrame({width: VIEWPORT_WIDTHS[0], height: 800});
        for (const id of projectIds) {
            await verifyId(id);
        }
    } finally {
        frame?.close();
    }
}

export async function testNormalizeTaskDetailUsesCanonicalResponseContract() {
    const detail = taskDetail({
        id: 101,
        title: 'Ship the board',
        description: 'Build the board and panel.',
        priority: 7,
        revision: 4,
        created: '2026-12-01 10:00:00',
        projects: [
            taskProject({
                projectId: 1,
                projectName: 'Alpha',
                slug: 'alpha',
                projectIdValue: 'ALP-101',
                stateId: 12,
                stateName: 'WIP',
                stateKind: 'wip',
                position: 3,
                states: STATES,
            }),
            taskProject({
                projectId: 2,
                projectName: 'Beta',
                slug: 'beta',
                projectIdValue: 'BET-202',
                stateId: 11,
                stateName: 'TODO',
                stateKind: 'todo',
                position: 2,
                states: STATES,
            }),
        ],
        availableFields: [
            {
                id: 22,
                projectId: 1,
                name: 'Estimate',
                fieldType: 'number',
                options: [],
                required: true,
                position: 2,
            },
            {
                id: 21,
                projectId: 1,
                name: 'Kind',
                fieldType: 'select',
                options: ['bug', 'feature'],
                required: false,
                position: 0,
            },
        ],
        fieldValues: {21: 'bug', 22: '5'},
        dependencies: [
            taskRelatedTask({
                id: 102,
                title: 'Blocker',
                projects: [
                    taskProject({
                        projectId: 2,
                        projectName: 'Beta',
                        slug: 'beta',
                        projectIdValue: 'BET-102',
                        stateId: 21,
                        stateName: 'QA',
                        stateKind: 'custom',
                        position: 4,
                    }),
                    taskProject({
                        projectId: 1,
                        projectName: 'Alpha',
                        slug: 'alpha',
                        projectIdValue: 'ALP-102',
                        stateId: 15,
                        stateName: 'Done',
                        stateKind: 'done',
                        position: 5,
                    }),
                ],
            }),
        ],
        dependents: [
            taskRelatedTask({
                id: 103,
                title: 'Blocked task',
                projects: [taskProject({
                    projectId: 2,
                    projectName: 'Beta',
                    slug: 'beta',
                    projectIdValue: 'BET-103',
                    stateId: 12,
                    stateName: 'WIP',
                    stateKind: 'wip',
                    position: 3,
                })],
            }),
        ],
        hiddenDependencyCount: 3,
    });

    const normalized = normalizeTaskDetail(detail, 1);
    assertDeepEqual(normalized, {
        id: 101,
        title: 'Ship the board',
        description: 'Build the board and panel.',
        priority: 7,
        revision: 4,
        created: '2026-12-01 10:00:00',
        memberships: [
            {
                projectId: 1,
                projectName: 'Alpha',
                projectIdValue: 'ALP-101',
                stateId: 12,
                stateName: 'WIP',
                states: STATES.map((state) => ({...state})),
            },
            {
                projectId: 2,
                projectName: 'Beta',
                projectIdValue: 'BET-202',
                stateId: 11,
                stateName: 'TODO',
                states: STATES.map((state) => ({...state})),
            },
        ],
        fields: [
            {
                id: 21,
                projectId: 1,
                name: 'Kind',
                type: 'select',
                options: ['bug', 'feature'],
                required: false,
                position: 0,
            },
            {
                id: 22,
                projectId: 1,
                name: 'Estimate',
                type: 'number',
                options: [],
                required: true,
                position: 2,
            },
        ],
        fieldValues: new Map([['21', 'bug'], ['22', '5']]),
        dependencies: [{
            taskId: 102,
            title: 'Blocker',
            projectId: 1,
            projectIdValue: 'ALP-102',
            stateId: 15,
            stateName: 'Done',
            stateKind: 'done',
        }],
        dependents: [{
            taskId: 103,
            title: 'Blocked task',
            projectId: 2,
            projectIdValue: 'BET-103',
            stateId: 12,
            stateName: 'WIP',
            stateKind: 'wip',
        }],
        hiddenDependencyCount: 3,
    }, 'canonical task detail fields, memberships, field values, and related tasks should normalize');

    assertTrue(normalized.fieldValues instanceof Map);
    assertEqual(normalized.fieldValues.get('21'), 'bug');
    assertEqual(normalized.fieldValues.get('22'), '5');
    assertEqual(normalizeTaskDetail(detail, 99).dependencies[0].projectIdValue, 'BET-102',
        'related tasks should fall back to the first project when the active project is not a member');
}

export async function testNormalizeTaskDetailRejectsLegacyWrappersAndAliases() {
    const wrapped = normalizeTaskDetail({
        task: taskDetail(),
        revision: 9,
        available_fields: [{
            id: 21,
            project_id: 1,
            field_name: 'Legacy field',
            field_type: 'text',
            option_values: 'a,b',
            required: true,
            position: 0,
        }],
        field_values: [{fieldId: 21, value: 'legacy value'}],
        states: STATES,
    }, 1);
    assertEqual(wrapped.id, undefined, 'a response.task wrapper must not be accepted');
    assertEqual(wrapped.title, '');
    assertEqual(wrapped.memberships.length, 0);
    assertEqual(wrapped.fields.length, 0);
    assertEqual(wrapped.fieldValues.size, 0);
    assertEqual(wrapped.dependencies.length, 0);
    assertEqual(wrapped.dependents.length, 0);

    const aliased = normalizeTaskDetail({
        id: 101,
        title: 'Legacy detail',
        revision: 2,
        created_at: '2026-12-01 10:00:00',
        available_fields: [{
            id: 21,
            project_id: 1,
            field_name: 'Legacy field',
            field_type: 'text',
            option_values: 'a,b',
            required: '1',
            position: 0,
        }],
        field_values: [{fieldId: 21, value: 'legacy value'}],
        memberships: [{
            project_id: 1,
            project_name: 'Alpha',
            project_id_value: 'ALP-101',
            state_id: 11,
            state_name: 'TODO',
            available_states: STATES,
        }],
        dependsOn: [{task_id: 102, title: 'Legacy dependency'}],
        dependent_tasks: [{task_id: 103, title: 'Legacy dependent'}],
        hidden_dependency_count: 4,
        values: {21: 'legacy value'},
    }, 1);
    assertEqual(aliased.id, 101);
    assertEqual(aliased.title, 'Legacy detail');
    assertEqual(aliased.created, '', 'created_at must not populate created');
    assertEqual(aliased.revision, 2);
    assertEqual(aliased.memberships.length, 0, 'memberships must not replace projects');
    assertEqual(aliased.fields.length, 0, 'available_fields must not replace availableFields');
    assertEqual(aliased.fieldValues.size, 0, 'array field_values must not populate the field value map');
    assertEqual(aliased.dependencies.length, 0, 'dependsOn must not replace dependencies');
    assertEqual(aliased.dependents.length, 0, 'dependent_tasks must not replace dependents');
    assertEqual(aliased.hiddenDependencyCount, 0, 'hidden_dependency_count must not populate the count');
}

export async function testNormalizeCommentsUsesCanonicalCommentAndDecisionShapes() {
    const undecided = optionsDecision({
        options: [
            {id: 302, label: 'Reject', text: 'Second plan', position: 1},
            {id: 301, label: 'Approve', text: 'First plan', position: 0},
        ],
    });
    const resolved = simpleDecision({
        status: 'decided',
        canDecide: false,
        chosenOptionId: 302,
        decidedById: 9,
        decidedByDisplayName: 'Bob',
        decidedAt: '2026-12-06 12:00:00',
    });
    const normalized = normalizeComments({
        comments: [
            taskComment({
                id: 201,
                authorId: 7,
                authorDisplayName: 'Alice',
                body: 'Decision comment',
                created: '2026-12-06 10:00:00',
                updated: '2026-12-06 11:00:00',
                edited: true,
                canEdit: false,
                canDelete: true,
                decision: undecided,
            }),
            taskComment({
                id: 202,
                authorId: 8,
                authorDisplayName: 'Bob',
                body: 'Resolved comment',
                decision: resolved,
            }),
            taskComment({
                id: 203,
                authorId: 8,
                authorDisplayName: 'Bob',
                body: 'Plain comment',
                canEdit: false,
                canDelete: false,
                decision: null,
            }),
        ],
    });

    assertDeepEqual(normalized, [
        {
            id: 201,
            authorId: 7,
            authorDisplayName: 'Alice',
            body: 'Decision comment',
            created: '2026-12-06 10:00:00',
            updated: '2026-12-06 11:00:00',
            edited: true,
            canEdit: false,
            canDelete: true,
            decision: {
                type: 'options',
                status: 'undecided',
                canDecide: true,
                options: [
                    {id: 301, label: 'Approve', text: 'First plan', position: 0},
                    {id: 302, label: 'Reject', text: 'Second plan', position: 1},
                ],
                chosenOptionId: null,
                decidedById: null,
                decidedByDisplayName: '',
                decidedAt: '',
            },
        },
        {
            id: 202,
            authorId: 8,
            authorDisplayName: 'Bob',
            body: 'Resolved comment',
            created: '2026-12-06 10:00:00',
            updated: '2026-12-06 10:00:00',
            edited: false,
            canEdit: true,
            canDelete: true,
            decision: {
                type: 'simple',
                status: 'decided',
                canDecide: false,
                options: [
                    {id: 301, label: 'Approve', text: null, position: 0},
                    {id: 302, label: 'Reject', text: null, position: 1},
                ],
                chosenOptionId: 302,
                decidedById: 9,
                decidedByDisplayName: 'Bob',
                decidedAt: '2026-12-06 12:00:00',
            },
        },
        {
            id: 203,
            authorId: 8,
            authorDisplayName: 'Bob',
            body: 'Plain comment',
            created: '2026-12-06 10:00:00',
            updated: '2026-12-06 10:00:00',
            edited: false,
            canEdit: false,
            canDelete: false,
            decision: null,
        },
    ], 'canonical comments, options, and decisions should normalize');

    assertDeepEqual(normalizeComments([taskComment()]), [],
        'a bare comment array must not be accepted without the comments response wrapper');
    const legacy = normalizeComments({
        comments: [{
            id: 301,
            comment_id: 999,
            author: {id: 7, displayName: 'Nested author'},
            author_id: 7,
            author_display_name: 'Alice',
            text: 'Legacy body',
            created_at: '2026-12-01 00:00:00',
            updated_at: '2026-12-01 00:00:00',
            decision: {
                type: 'options',
                status: 'undecided',
                can_decide: true,
                options: [{optionId: 401, name: 'Legacy', option_text: 'Legacy text'}],
                chosen_option_id: 401,
                decided_by_id: 9,
                decided_by_display_name: 'Bob',
                decided_at: '2026-12-01 00:00:00',
            },
        }],
    });
    assertEqual(legacy.length, 1);
    assertEqual(legacy[0].id, 301);
    assertEqual(legacy[0].authorId, undefined, 'author_id and nested author must not populate authorId');
    assertEqual(legacy[0].authorDisplayName, 'Unknown',
        'nested author names must not populate authorDisplayName');
    assertEqual(legacy[0].body, '', 'comment.text must not populate body');
    assertEqual(legacy[0].created, '');
    assertEqual(legacy[0].updated, '');
    assertFalse(legacy[0].decision.canDecide);
    assertDeepEqual(legacy[0].decision.options.map((option) => [
        option.id,
        option.label,
        option.text,
    ]), [[undefined, '', null]]);
    assertEqual(legacy[0].decision.chosenOptionId, null);
    assertEqual(legacy[0].decision.decidedById, null);
    assertEqual(legacy[0].decision.decidedByDisplayName, '');
    assertEqual(legacy[0].decision.decidedAt, '');
}

export async function testPanelReadsReceivePanelSignalAndTeardownAbortsThem() {
    let detailSignal = null;
    let commentsSignal = null;
    const commentsResponse = deferred();
    const {panel, fetchMock, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            detailSignal = options.signal;
            return {status: 200, body: taskDetail()};
        }
        if (parsed.pathname === '/api/projects/tasks/101/comments') {
            commentsSignal = options.signal;
            return commentsResponse.promise;
        }
        return {status: 204};
    }, {settleTurns: 2});
    try {
        assertTrue(detailSignal instanceof AbortSignal, 'the task detail GET should receive an AbortSignal');
        assertEqual(commentsSignal, detailSignal, 'comments and detail reads should share the panel signal');
        assertEqual(detailSignal.aborted, false);
        const commentsCall = pathCalls(fetchMock, '/api/projects/tasks/101/comments')[0];
        assertEqual(commentsCall.options.signal, commentsSignal,
            'the comments GET should forward the panel signal to fetch');

        panel.cancel();
        assertEqual(detailSignal.aborted, true, 'panel teardown should abort its outstanding reads');
        commentsResponse.resolve({status: 200, body: {comments: [taskComment({body: 'Late comment'})]}});
        await settle();

        assertEqual(panel.element.isConnected, false, 'a late read must not resurrect a closed panel');
        assertEqual(panel.element.querySelector('.project-task-comment')?.textContent, undefined);
    } finally {
        commentsResponse.resolve({status: 200, body: {comments: []}});
        await settle();
        restore();
    }
}

export async function testExternalViewSignalAbortsPanelReadsAndClosesThePanel() {
    const controller = new AbortController();
    const detailResponse = deferred();
    let detailSignal = null;
    let teardowns = 0;
    const {panel, restore} = await mountPanel((url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/api/projects/tasks/101' && (options.method ?? 'GET') === 'GET') {
            detailSignal = options.signal;
            return detailResponse.promise;
        }
        return {status: 204};
    }, {
        settleTurns: 2,
        panelOptions: {
            signal: controller.signal,
            onTeardown: () => {
                teardowns++;
            },
        },
    });
    try {
        assertTrue(detailSignal instanceof AbortSignal, 'panel detail GET should receive a panel signal');
        assertEqual(detailSignal.aborted, false);
        controller.abort();
        assertEqual(detailSignal.aborted, true, 'an external view abort should abort panel reads');
        assertEqual(teardowns, 1, 'an external view abort should tear down the panel');
        assertEqual(panel.element.isConnected, false);

        detailResponse.resolve({status: 500, body: null});
        await settle();
        assertEqual(panel.element.querySelector('.form-message')?.hidden, true,
            'a late failed panel read must not show an error banner');
    } finally {
        detailResponse.resolve({status: 200, body: taskDetail()});
        await settle();
        restore();
    }
}

export async function testHostileDynamicFieldsMembershipsAndDecisionsRenderAsText() {
    const hostileProjectName = '<script>window.__hostilePanelDetails = 1</script><img src=x onerror="window.__hostilePanelDetails = 1">Project';
    const hostileSecondProjectName = '"><svg/onload="window.__hostilePanelDetails = 1">Second';
    const hostileProjectIdValue = '<img src=x onerror="window.__hostilePanelDetails = 1">ALP-101';
    const hostileStateName = '"><svg/onload="window.__hostilePanelDetails = 1">State';
    const hostileOtherStateName = '<script>window.__hostilePanelDetails = 1</script>Other';
    const hostileFieldName = '<script>window.__hostilePanelDetails = 1</script>Field';
    const hostileFieldValue = '"><svg/onload="window.__hostilePanelDetails = 1">Value';
    const hostileSelectFieldName = '<img src=x onerror="window.__hostilePanelDetails = 1">Select';
    const hostileOption = '"><script>window.__hostilePanelDetails = 1</script>Option';
    const hostileAuthor = '<img src=x onerror="window.__hostilePanelDetails = 1">Author';
    const hostileBody = '<script>window.__hostilePanelDetails = 1</script> & "quoted" <b>bold</b>';
    const hostileDecisionLabel = '<img src=x onerror="window.__hostilePanelDetails = 1">Label';
    const hostileDecisionText = '<script>window.__hostilePanelDetails = 1</script>Decision text';
    const hostileDecider = '"><svg/onload="window.__hostilePanelDetails = 1">Decider';
    const detail = taskDetail({
        projects: [
            taskProject({
                projectId: 1,
                projectName: hostileProjectName,
                slug: 'alpha',
                projectIdValue: hostileProjectIdValue,
                stateId: 11,
                stateName: hostileStateName,
                stateKind: 'custom',
                position: 1,
                states: [
                    {id: 11, name: hostileStateName, kind: 'custom', position: 1},
                    {id: 12, name: hostileOtherStateName, kind: 'wip', position: 2},
                ],
            }),
            taskProject({
                projectId: 2,
                projectName: hostileSecondProjectName,
                slug: 'beta',
                projectIdValue: 'BET-101',
                stateId: 11,
                stateName: hostileStateName,
                stateKind: 'custom',
                position: 2,
                states: [
                    {id: 11, name: hostileStateName, kind: 'custom', position: 1},
                ],
            }),
        ],
        availableFields: [
            {
                id: 21,
                projectId: 1,
                name: hostileFieldName,
                fieldType: 'text',
                options: [],
                required: false,
                position: 0,
            },
            {
                id: 24,
                projectId: 1,
                name: hostileSelectFieldName,
                fieldType: 'select',
                options: [hostileOption, 'feature'],
                required: false,
                position: 1,
            },
        ],
        fieldValues: {
            21: hostileFieldValue,
            24: hostileOption,
        },
    });
    const comments = [
        taskComment({
            id: 201,
            authorDisplayName: hostileAuthor,
            body: hostileBody,
            decision: optionsDecision({
                status: 'undecided',
                canDecide: true,
                options: [
                    {id: 301, label: hostileDecisionLabel, text: hostileDecisionText, position: 0},
                    {id: 302, label: 'Second', text: 'Second text', position: 1},
                ],
                chosenOptionId: null,
                decidedById: null,
                decidedByDisplayName: null,
                decidedAt: null,
            }),
        }),
        taskComment({
            id: 202,
            authorDisplayName: hostileAuthor,
            body: 'Decided comment',
            decision: optionsDecision({
                status: 'decided',
                canDecide: false,
                options: [
                    {id: 401, label: 'Custom decision', text: hostileDecisionText, position: 0},
                    {id: 402, label: 'Other', text: 'Other text', position: 1},
                ],
                chosenOptionId: 401,
                decidedById: 9,
                decidedByDisplayName: hostileDecider,
                decidedAt: '2026-12-06 12:00:00',
            }),
        }),
    ];
    const {panel, restore} = await mountPanel((url) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path === '/api/projects/tasks/101/comments') {
            return {status: 200, body: {comments}};
        }
        if (path === '/api/projects/tasks/101') {
            return {status: 200, body: detail};
        }
        return {status: 204};
    });
    try {
        assertEqual(panel.element.querySelector('.project-task-panel-title')?.textContent,
            `Task ${hostileProjectIdValue}`);

        const fieldsTable = panel.element.querySelector('.project-task-fields-table');
        const textFieldRow = fieldsTable.querySelector('.project-task-field-row[data-field-id="21"]');
        assertEqual(textFieldRow.querySelector('.project-task-field-label')?.textContent, hostileFieldName);
        assertEqual(textFieldRow.querySelector('input')?.value, hostileFieldValue);
        const selectFieldRow = fieldsTable.querySelector('.project-task-field-row[data-field-id="24"]');
        assertEqual(selectFieldRow.querySelector('.project-task-field-label')?.textContent, hostileSelectFieldName);
        const select = selectFieldRow.querySelector('select');
        assertEqual([...select.options].map((option) => option.textContent).join('|'),
            `—|${hostileOption}|feature`);
        assertEqual(select.value, hostileOption);
        assertEqual(
            fieldsTable.querySelectorAll('.project-task-field-row')[1].querySelector('.project-task-field-value')?.textContent,
            hostileProjectIdValue,
        );

        const membership = panel.element.querySelector('.project-task-membership[data-project-id="1"]');
        assertEqual(membership?.querySelector('.project-task-project-name')?.textContent, hostileProjectName);
        assertEqual(membership?.querySelector('.project-task-project-id')?.textContent, hostileProjectIdValue);
        const stateSelect = membership?.querySelector('.project-task-state-select');
        assertEqual(stateSelect?.getAttribute('aria-label'), `State in ${hostileProjectName}`);
        assertEqual(stateSelect?.selectedOptions[0]?.textContent, hostileStateName);
        assertEqual([...stateSelect.options].map((option) => option.textContent).join('|'),
            `${hostileStateName}|${hostileOtherStateName}`);
        const secondMembership = panel.element.querySelector('.project-task-membership[data-project-id="2"]');
        assertEqual(secondMembership?.querySelector('.project-task-project-name')?.textContent, hostileSecondProjectName);
        assertEqual(
            secondMembership?.querySelector('.project-task-project-remove')?.getAttribute('aria-label'),
            `Remove from project ${hostileSecondProjectName}`,
        );

        const commentItems = [...panel.element.querySelectorAll('.project-task-comment')];
        assertEqual(commentItems.length, 2);
        assertEqual(commentItems[0].querySelector('.project-task-comment-author')?.textContent, hostileAuthor);
        assertTrue(commentItems[0].querySelector('.project-task-comment-body')?.textContent.includes(hostileBody));
        const firstDecisionRow = commentItems[0].querySelector(
            '.project-task-decision-choice[data-option-id="301"]',
        );
        assertEqual(firstDecisionRow?.querySelector('.project-task-decision-option-label')?.textContent,
            hostileDecisionLabel);
        assertEqual(firstDecisionRow?.querySelector('.project-task-decision-option-text')?.textContent,
            hostileDecisionText);
        const chosenRow = commentItems[1].querySelector(
            '.project-task-decision-choice--chosen[data-option-id="401"]',
        );
        assertEqual(chosenRow?.querySelector('.project-task-decision-option-text')?.textContent,
            hostileDecisionText);
        assertEqual(
            commentItems[1].querySelector('.project-task-decision-summary')?.textContent,
            `Decided: Custom decision by ${hostileDecider} on 2026-12-06 12:00:00`,
        );

        assertNoMarkup(panel.element);
        assertInertAttributes(panel.element);
        assertEqual(window.__hostilePanelDetails, undefined,
            'hostile task panel values must not execute scripts or handlers');
    } finally {
        restore();
    }
}
