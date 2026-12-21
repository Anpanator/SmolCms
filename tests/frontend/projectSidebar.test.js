import {assertEqual, assertTrue} from './assert.js';
import {assertInertAttributes, assertNoMarkup} from './mocks.js';
import {createProjectsSidebar} from '../../public/js/projects/sidebar.js';
import {projectBoardHref, projectEditHref} from '../../public/js/routes.js';

const OWNED = [
    {id: 1, name: 'Alpha'},
    {id: 2, name: 'Beta'},
];
const ASSIGNED = [
    {id: 3, name: 'Gamma'},
];

function sidebarWithProjectData(activeProjectId = null) {
    return createProjectsSidebar({
        owned: OWNED,
        assigned: ASSIGNED,
        activeProjectId,
    });
}

export function testSidebarRendersOwnedAndAssignedSectionsWithEditLinks() {
    const sidebar = sidebarWithProjectData(1);
    const ownedSection = sidebar.element.querySelector('.projects-sidebar-section--owned');
    const assignedSection = sidebar.element.querySelector('.projects-sidebar-section--assigned');

    assertEqual(ownedSection.querySelector('.projects-sidebar-title').textContent, 'Owned by you');
    assertEqual(assignedSection.querySelector('.projects-sidebar-title').textContent, 'Shared with you');
    assertEqual(
        [...sidebar.element.querySelectorAll('.projects-sidebar-area-link')].map((link) => link.textContent).join('|'),
        'All projects|Search tasks',
        'the sidebar should link to both Projects areas',
    );

    const ownedItems = ownedSection.querySelectorAll('.projects-sidebar-item');
    assertEqual(ownedItems.length, 2, 'all owned projects should be listed');
    assertEqual(ownedItems[0].getAttribute('data-project-id'), '1');
    assertEqual(ownedItems[0].querySelector('.projects-sidebar-link').textContent, 'Alpha');
    assertEqual(ownedItems[0].querySelector('.projects-sidebar-link').getAttribute('href'), projectBoardHref(1));
    assertEqual(ownedItems[0].querySelector('.projects-sidebar-edit').getAttribute('href'), projectEditHref(1));
    assertEqual(
        ownedItems[0].querySelector('.projects-sidebar-edit').textContent,
        '✎',
        'the edit affordance should be a pencil before the project link',
    );
    assertEqual(
        ownedItems[0].querySelector('.projects-sidebar-edit').getAttribute('aria-label'),
        'Edit project Alpha',
    );
    assertTrue(
        ownedItems[0].querySelector('.projects-sidebar-edit').nextElementSibling
            .classList.contains('projects-sidebar-link'),
        'the edit affordance should precede the project link',
    );

    const assignedItems = assignedSection.querySelectorAll('.projects-sidebar-item');
    assertEqual(assignedItems.length, 1);
    assertEqual(assignedItems[0].querySelector('.projects-sidebar-link').textContent, 'Gamma');
    assertEqual(assignedItems[0].querySelector('.projects-sidebar-edit').getAttribute('href'), projectEditHref(3));
}

export function testSidebarMarksTheActiveProjectAndUpdatesInPlace() {
    const sidebar = sidebarWithProjectData(2);
    const activeItem = sidebar.element.querySelector('.projects-sidebar-item--active');
    assertEqual(activeItem.getAttribute('data-project-id'), '2');
    assertEqual(
        activeItem.querySelector('.projects-sidebar-link').getAttribute('aria-current'),
        'page',
        'the active board link should be announced as the current page',
    );
    assertEqual(
        sidebar.element.querySelectorAll('.projects-sidebar-item--active').length,
        1,
        'only the active project should be highlighted',
    );

    sidebar.setActive(1);
    assertEqual(
        sidebar.element.querySelector('.projects-sidebar-item--active').getAttribute('data-project-id'),
        '1',
    );
    assertEqual(
        sidebar.element.querySelector('[data-project-id="2"] .projects-sidebar-link').getAttribute('aria-current'),
        null,
    );

    sidebar.setProjects([{id: 9, name: 'New project'}], []);
    assertEqual(
        sidebar.element.querySelector('.projects-sidebar-section--owned .projects-sidebar-link').textContent,
        'New project',
    );
    assertEqual(
        sidebar.element.querySelectorAll('.projects-sidebar-section--assigned .projects-sidebar-item').length,
        0,
    );
    assertEqual(
        sidebar.element.querySelector('.projects-sidebar-section--assigned .projects-sidebar-empty')?.textContent,
        'None yet.',
    );
}

export function testSidebarHandlesMissingProjectCollections() {
    const sidebar = createProjectsSidebar({owned: null, assigned: undefined});
    assertEqual(sidebar.element.querySelectorAll('.projects-sidebar-item').length, 0);
    assertEqual(
        sidebar.element.querySelectorAll('.projects-sidebar-empty').length,
        2,
        'both empty sections should explain that no projects exist',
    );
}

export function testSidebarRendersOptionalTaskSearchAndReportsQueries() {
    const submitted = [];
    const sidebar = createProjectsSidebar({
        owned: OWNED,
        assigned: ASSIGNED,
        search: {
            value: 'ALP',
            onSubmit: (query) => submitted.push(query),
        },
    });
    const form = sidebar.element.querySelector('.projects-sidebar-search');
    assertTrue(form !== null, 'the board sidebar should render a task search form');
    assertEqual(form.querySelector('.projects-sidebar-search-input').value, 'ALP');
    assertEqual(
        form.querySelector('.projects-sidebar-search-input').getAttribute('placeholder'),
        'Title or Project ID',
    );
    assertEqual(form.querySelector('.field-label').textContent, 'Search board');

    const input = form.querySelector('.projects-sidebar-search-input');
    input.value = ' docs ';
    form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
    assertEqual(submitted.at(-1), 'docs', 'submitting should report the trimmed query');

    form.querySelector('.projects-sidebar-search-clear').click();
    assertEqual(input.value, '', 'clearing should empty the search input');
    assertEqual(submitted.at(-1), '', 'clearing should reload without a query');
}

export function testSidebarOmitsTaskSearchByDefault() {
    const sidebar = createProjectsSidebar({owned: OWNED, assigned: ASSIGNED});
    assertEqual(
        sidebar.element.querySelector('.projects-sidebar-search'),
        null,
        'pages without board search should not render a dead search form',
    );
}

export function testSidebarRendersAutoRefreshToggleAndReportsChanges() {
    const changes = [];
    const sidebar = createProjectsSidebar({
        owned: OWNED,
        assigned: ASSIGNED,
        autoRefresh: {
            enabled: true,
            onChange: (enabled) => changes.push(enabled),
        },
    });
    const toggle = sidebar.element.querySelector('.projects-sidebar-auto-refresh-toggle');
    assertTrue(toggle !== null, 'the board sidebar should render the auto-refresh toggle');
    assertEqual(toggle.checked, true, 'the toggle should reflect the initial state');
    assertEqual(
        sidebar.element.querySelector('.projects-sidebar-auto-refresh-label').textContent,
        'Auto-refresh board',
    );
    assertEqual(
        sidebar.element.querySelector('.projects-sidebar-auto-refresh-hint').textContent,
        'Every 10 seconds',
    );
    assertEqual(
        toggle.getAttribute('aria-describedby'),
        'projects-sidebar-auto-refresh-hint',
        'the toggle should point at its refresh hint',
    );

    toggle.checked = false;
    toggle.dispatchEvent(new Event('change', {bubbles: true}));
    assertEqual(changes.join(','), 'false', 'changing the toggle should report the new state');

    const plain = createProjectsSidebar({owned: OWNED, assigned: ASSIGNED});
    assertEqual(
        plain.element.querySelector('.projects-sidebar-auto-refresh'),
        null,
        'project areas without board auto-refresh should not render the toggle',
    );
}

export function testHostileProjectLinksAndLabelsStayInert() {
    const name = '<script>window.__hostileSidebar = 1</script><img src=x onerror="window.__hostileSidebar = 1"> & "quoted"';
    const projectId = '7"><svg/onload="window.__hostileSidebar = 1">';
    const sidebar = createProjectsSidebar({
        owned: [{id: projectId, name}],
        assigned: [],
        activeProjectId: projectId,
    });
    const item = sidebar.element.querySelector('.projects-sidebar-item');
    const link = item.querySelector('.projects-sidebar-link');
    const edit = item.querySelector('.projects-sidebar-edit');

    assertEqual(link.textContent, name, 'hostile project names must render as exact text');
    assertEqual(edit.getAttribute('aria-label'), `Edit project ${name}`);
    assertEqual(edit.getAttribute('title'), `Edit project ${name}`);
    assertEqual(link.getAttribute('href'), projectBoardHref(projectId));
    assertEqual(edit.getAttribute('href'), projectEditHref(projectId));
    assertEqual(link.getAttribute('href'), `/projects/board?project=${encodeURIComponent(projectId)}`);
    assertEqual(edit.getAttribute('href'), `/projects/edit?project=${encodeURIComponent(projectId)}`);
    assertTrue(!link.getAttribute('href').includes('<'), 'project links must encode hostile IDs');
    assertTrue(!edit.getAttribute('href').includes('<'), 'edit links must encode hostile IDs');
    assertEqual(link.getAttribute('aria-current'), 'page');
    assertNoMarkup(sidebar.element);
    assertInertAttributes(sidebar.element);
    assertEqual(window.__hostileSidebar, undefined, 'hostile project names must not execute');
}
