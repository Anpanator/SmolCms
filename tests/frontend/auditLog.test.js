import {assertDeepEqual, assertEqual, assertTrue, settle} from './assert.js';
import {assertNoMarkup, mockFetch, sessionResponse, submitForm, testUser, useFetch} from './mocks.js';
import {createSession} from '../../public/js/session.js';
import {AUDIT_ACTION_LABELS} from '../../public/js/auditActionLabels.js';
import {
    auditActionLabel,
    createAuditLogView,
} from '../../public/js/views/auditLog.js';

const ENTRIES = [
    {
        id: 80,
        user: {id: 3, loginName: 'alice', displayName: 'Alice Smith'},
        actionType: 1,
        context: 'Added tag "landscape" to image #12',
        time: '2026-10-20 12:30:00',
    },
    {
        id: 79,
        user: {id: 7, loginName: 'bob', displayName: 'Bob Jones'},
        actionType: 2,
        context: 'Removed tag "portrait" from image #15',
        time: '2026-10-20 12:10:00',
    },
    {
        id: 78,
        user: {id: 3, loginName: 'alice', displayName: 'Alice Smith'},
        actionType: 99,
        context: 'Unrecognized action context',
        time: '2026-10-20 11:50:00',
    },
    {
        id: 77,
        user: {id: 3, loginName: 'alice', displayName: 'Alice Smith'},
        actionType: 5,
        context: 'image_id=41;via=api',
        time: '2026-10-20 11:40:00',
    },
    {
        id: 76,
        user: {id: 3, loginName: 'alice', displayName: 'Alice Smith'},
        actionType: 3,
        context: 'Deleted tag "landscape"',
        time: '2026-10-20 11:30:00',
    },
];

async function createLoadedView(handler = () => undefined, {accessLevel = 500, query = ''} = {}) {
    const fetchMock = mockFetch(async (url, options) => {
        if (url === '/api/session') {
            return sessionResponse(accessLevel === null ? null : testUser({accessLevel}));
        }
        const response = await handler(url, options);
        return response === undefined ? defaultResponse(url, options) : response;
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    const view = createAuditLogView({
        session,
        query: new URLSearchParams(query),
    });
    await settle();
    return {
        view,
        fetchMock,
        restore() {
            session.dispose();
            restoreFetch();
        },
    };
}

function defaultResponse(url, options = {}) {
    const parsed = new URL(url, 'http://localhost');
    if (parsed.pathname === '/api/audit-log' && (options.method ?? 'GET') === 'GET') {
        return {
            status: 200,
            body: {
                entries: ENTRIES,
                page: Number(parsed.searchParams.get('page') ?? 1),
                perPage: 30,
                total: 61,
            },
        };
    }
    return {status: 200, body: null};
}

function auditLogCalls(fetchMock) {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/audit-log'
        && (call.options.method ?? 'GET') === 'GET'
    ));
}

function queryParams(call) {
    return new URL(call.url, 'http://localhost').searchParams;
}

export async function testAuditLogIsDeniedBelowModeratorAccess() {
    for (const accessLevel of [null, 100, 400]) {
        const {view, fetchMock, restore} = await createLoadedView((url) => {
            if (url.startsWith('/api/audit-log')) {
                throw new Error('the audit log endpoint must not be fetched without moderator access');
            }
            return undefined;
        }, {accessLevel});
        try {
            const denied = view.querySelector('.audit-log-denied-page .internal-admin-denied');
            assertTrue(denied !== null, 'lower access should show a denied notice');
            assertTrue(denied.textContent.includes('permission'));
            assertEqual(view.querySelector('.page-title'), null, 'the internal page should have no page title');
            assertEqual(auditLogCalls(fetchMock).length, 0, 'denied audit pages must not call the API');
        } finally {
            restore();
        }
    }
}

export async function testAuditLogTableShowsUsersAndMapsActionNames() {
    const {view, fetchMock, restore} = await createLoadedView();
    try {
        assertEqual(view.querySelector('.page-title'), null, 'the audit log page has no title');
        assertTrue(view.querySelector('.audit-log-table')?.classList.contains('data-table'), 'admin tables should use the shared table component');
        assertTrue(view.querySelector('.internal-admin-table-wrap')?.classList.contains('data-table-wrap'));
        assertEqual(
            [...view.querySelectorAll('.audit-log-table thead th')].map((cell) => cell.textContent).join('|'),
            'ID|User|Action|Context|Time',
        );
        assertEqual(view.querySelectorAll('.audit-log-table-row').length, 5);

        const added = view.querySelector('.audit-log-table-row[data-audit-log-id="80"]');
        assertEqual(added.querySelector('.audit-log-id-cell').textContent, '80');
        assertEqual(added.querySelector('.audit-log-user-cell').textContent, '#3 — alice (Alice Smith)');
        assertEqual(added.querySelector('.audit-log-user-cell a')?.getAttribute('href'), '/user?id=3');
        assertEqual(added.querySelector('.audit-log-action-cell').textContent, 'Tag added');
        assertEqual(added.querySelector('.audit-log-context-cell').textContent, ENTRIES[0].context);
        assertEqual(added.querySelector('.audit-log-time-cell').textContent, ENTRIES[0].time);
        assertEqual(
            view.querySelector('.audit-log-table-row[data-audit-log-id="79"] .audit-log-action-cell').textContent,
            'Tag removed',
        );
        assertEqual(
            view.querySelector('.audit-log-table-row[data-audit-log-id="78"] .audit-log-action-cell').textContent,
            'Unrecognized action type 99',
        );
        const uploaded = view.querySelector('.audit-log-table-row[data-audit-log-id="77"]');
        assertEqual(uploaded.querySelector('.audit-log-action-cell').textContent, 'Image uploaded');
        assertEqual(uploaded.querySelector('.audit-log-context-cell').textContent, 'image_id=41;via=api');
        assertEqual(
            view.querySelector('.audit-log-table-row[data-audit-log-id="76"] .audit-log-action-cell').textContent,
            'Tag deleted',
        );
        assertEqual(auditLogCalls(fetchMock).length, 1);
    } finally {
        restore();
    }
}

export async function testAuditLogLabelsEveryActionTypeAndShowsAnonymousUsers() {
    const expectedLabels = [
        [1, 'Tag added'],
        [2, 'Tag removed'],
        [3, 'Tag deleted'],
        [4, 'Image deleted'],
        [5, 'Image uploaded'],
        [6, 'Image restored'],
        [7, 'Image queued for deletion'],
        [8, 'User state changed'],
        [9, 'Login succeeded'],
        [10, 'Login failed'],
        [11, 'Logout'],
        [12, 'Rate limited'],
        [13, 'Image approved'],
        [14, 'Image rejected'],
        [15, 'Tag suggestion approved'],
        [16, 'Tag suggestion rejected'],
        [17, 'Access level changed'],
        [18, 'Login name changed'],
        [19, 'Display name changed'],
        [20, 'API key generated'],
        [21, 'API key deleted'],
        [22, 'User registered'],
        [23, 'Duplicate image deleted'],
        [24, 'Global setting updated'],
        [25, 'Global setting reset'],
        [26, 'Share link created'],
        [27, 'Share link deleted'],
        [28, 'WebAuthn credential registered'],
        [29, 'WebAuthn credential removed'],
        [30, 'WebAuthn credentials reset'],
        [31, 'Password changed'],
        [32, 'Image rating changed'],
    ];
    assertTrue(AUDIT_ACTION_LABELS instanceof Map, 'the generated module should export a label Map');
    assertDeepEqual(
        [...AUDIT_ACTION_LABELS.entries()].sort(([left], [right]) => left - right),
        expectedLabels,
        'the generated audit action labels should keep every current label',
    );
    for (const [type, label] of expectedLabels) {
        assertTrue(label !== '', `action type ${type} needs a label`);
        assertTrue(!label.startsWith('Unrecognized'), `action type ${type} must not use the fallback label`);
        assertEqual(auditActionLabel(type), label, `auditActionLabel(${type}) should use the generated label`);
    }
    assertEqual(auditActionLabel(99), 'Unrecognized action type 99');
    assertEqual(auditActionLabel(undefined), 'Unrecognized action type unknown');

    const entries = [
        {
            id: 91,
            user: null,
            anonymous: true,
            actionType: 10,
            context: 'login_name=unknown;client=203.0.113.9',
            time: '2026-10-20 13:00:00',
        },
        {
            id: 90,
            user: null,
            actionType: 12,
            context: 'endpoint=login;client=203.0.113.9;retry_after=60',
            time: '2026-10-20 12:59:00',
        },
        {
            id: 89,
            user: {id: 3, loginName: 'alice', displayName: 'Alice Smith'},
            anonymous: false,
            actionType: 23,
            context: 'image_id=42;duplicate_of=41',
            time: '2026-10-20 12:58:00',
        },
    ];
    const {view, restore} = await createLoadedView((url) => (
        url.startsWith('/api/audit-log')
            ? {status: 200, body: {entries, page: 1, perPage: 30, total: 3}}
            : undefined
    ));
    try {
        const firstAnonymous = view.querySelector('.audit-log-table-row[data-audit-log-id="91"]');
        assertEqual(firstAnonymous.querySelector('.audit-log-user-cell').textContent, 'Anonymous');
        assertEqual(firstAnonymous.querySelector('.audit-log-user-cell a'), null);
        assertEqual(firstAnonymous.querySelector('.audit-log-action-cell').textContent, 'Login failed');
        const secondAnonymous = view.querySelector('.audit-log-table-row[data-audit-log-id="90"]');
        assertEqual(secondAnonymous.querySelector('.audit-log-user-cell').textContent, 'Anonymous');
        assertEqual(secondAnonymous.querySelector('.audit-log-action-cell').textContent, 'Rate limited');
        const authenticated = view.querySelector('.audit-log-table-row[data-audit-log-id="89"]');
        assertEqual(authenticated.querySelector('.audit-log-user-cell').textContent, '#3 — alice (Alice Smith)');
        assertEqual(authenticated.querySelector('.audit-log-action-cell').textContent, 'Duplicate image deleted');
        assertEqual(authenticated.querySelector('.audit-log-user-cell a').getAttribute('href'), '/user?id=3');
    } finally {
        restore();
    }
}

export async function testHostileAuditLogValuesRenderAsText() {
    const displayName = '<img src=x onerror="window.__hostileAudit = 1">';
    const loginName = '"<script>window.__hostileAudit = 1</script>"';
    const context = '<script>window.__hostileAudit = 1</script> & "quoted" <b>bold</b>';
    const time = '"2026-01-01" <script>window.__hostileAudit = 1</script>';
    const entry = {
        id: 900,
        user: {id: 3, loginName, displayName},
        actionType: 1,
        context,
        time,
    };
    const {view, restore} = await createLoadedView((url) => (
        url.startsWith('/api/audit-log')
            ? {status: 200, body: {entries: [entry], page: 1, perPage: 30, total: 1}}
            : undefined
    ));
    try {
        const row = view.querySelector('.audit-log-table-row[data-audit-log-id="900"]');
        assertTrue(row !== null, 'the hostile entry should render');
        assertEqual(row.querySelector('.audit-log-user-cell').textContent, `#3 — ${loginName} (${displayName})`);
        assertEqual(row.querySelector('.audit-log-context-cell').textContent, context);
        assertEqual(row.querySelector('.audit-log-time-cell').textContent, time);
        assertNoMarkup(view);
        assertEqual(window.__hostileAudit, undefined, 'hostile audit values must not execute scripts or handlers');
    } finally {
        restore();
    }
}

export async function testAuditLogPaginationIsInSidebarBelowSearch() {
    const {view, restore} = await createLoadedView();
    try {
        const sidebar = view.querySelector('.audit-log-sidebar');
        const listPanel = view.querySelector('.audit-log-list-panel');
        const search = sidebar.querySelector(':scope > .search-box');
        const pagination = sidebar.querySelector(':scope > .pagination');
        assertTrue(search !== null, 'the audit log search should be in the sidebar');
        assertTrue(pagination !== null, 'audit log pagination should be directly inside the sidebar');
        assertEqual(pagination.getAttribute('aria-label'), 'Audit log pages');
        assertEqual(pagination.previousElementSibling, search, 'pagination should sit directly after the search box');
        assertEqual(sidebar.children[sidebar.children.length - 1], pagination, 'pagination should be the last sidebar item');
        assertEqual(listPanel.querySelector('.pagination'), null, 'pagination should not stay beneath the audit table');
    } finally {
        restore();
    }
}

export async function testAuditLogSearchResetAndPaginationKeepTheExpectedQuery() {
    const pageTwoEntry = {
        id: 70,
        user: {id: 3, loginName: 'alice', displayName: 'Alice Smith'},
        actionType: 4,
        context: 'Deleted image #70',
        time: '2026-10-20 10:00:00',
    };
    const {view, fetchMock, restore} = await createLoadedView((url) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname !== '/api/audit-log') {
            return undefined;
        }
        const page = Number(parsed.searchParams.get('page') ?? 1);
        return {
            status: 200,
            body: {entries: page === 2 ? [pageTwoEntry] : ENTRIES, page, perPage: 30, total: 61},
        };
    });
    try {
        const sidebar = view.querySelector('.audit-log-sidebar');
        const pagination = sidebar.querySelector(':scope > .pagination');
        assertTrue(pagination !== null, 'pagination should be available in the audit log sidebar');
        const searchForm = view.querySelector('.search-box');
        const searchInput = view.querySelector('.search-box-input');
        searchInput.value = 'alice';
        await submitForm(searchForm);

        const filteredCall = auditLogCalls(fetchMock).at(-1);
        assertEqual(queryParams(filteredCall).get('q'), 'alice');
        assertEqual(queryParams(filteredCall).get('page'), '1');

        pagination.querySelector('.pagination-button--next').click();
        await settle();
        const paginatedCall = auditLogCalls(fetchMock).at(-1);
        assertEqual(queryParams(paginatedCall).get('page'), '2');
        assertEqual(queryParams(paginatedCall).get('q'), 'alice', 'pagination should preserve the current search');
        assertEqual(pagination.querySelector('.pagination-label').textContent, 'Page 2 of 3');
        assertTrue(
            view.querySelector('.audit-log-table-row[data-audit-log-id="70"]') !== null,
            'pagination should update the audit table rows',
        );
        assertEqual(view.querySelector('.audit-log-table-row[data-audit-log-id="80"]'), null);

        view.querySelector('.search-box-reset').click();
        await settle();
        const resetCall = auditLogCalls(fetchMock).at(-1);
        assertEqual(queryParams(resetCall).get('page'), '1');
        assertEqual(queryParams(resetCall).get('q'), null, 'reset should reload without a q filter');
        assertEqual(searchInput.value, '', 'reset should clear the search field');
        assertTrue(
            view.querySelector('.audit-log-table-row[data-audit-log-id="80"]') !== null,
            'reset should reload the first page rows',
        );
    } finally {
        restore();
    }
}
