/**
 * Internal audit log for moderators and administrators.
 * Importing this module has no side effects.
 */
import {get} from '../api.js';
import {AccessLevel, hasAccessLevel} from '../accessLevel.js';
import {el} from '../dom.js';
import {createPagination} from '../pagination.js';
import {createPaginatedTable, parsePositiveInteger} from '../paginatedTable.js';
import {createSearchBox} from '../searchBox.js';
import {createMessageBox} from '../forms.js';
import {RoutePath, userProfileHref} from '../routes.js';

const AUDIT_LOG_URL = RoutePath.API_AUDIT_LOG;
const PER_PAGE = 30;

// Keep in sync with src/Data/Constant/AuditActionType.php. The PHP contract
// test fails when a new action type is not added here.
export const AUDIT_ACTION_LABELS = new Map([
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
]);

export function auditActionLabel(actionType) {
    return AUDIT_ACTION_LABELS.get(actionType) ?? `Unrecognized action type ${actionType ?? 'unknown'}`;
}

/**
 * @param {{
 *   session: *,
 *   query?: URLSearchParams|string,
 *   signal?: AbortSignal|null,
 *   onCleanup?: (cleanup: () => void) => void,
 * }} [context]
 */
export function createAuditLogView({
    session,
    query = new URLSearchParams(window.location.search),
    signal = null,
} = {}) {
    if (!hasAccessLevel(session?.getUser?.(), AccessLevel.MOD)) {
        return el('section', {
            className: 'internal-admin-denied-page audit-log-denied-page',
            attributes: {tabindex: '-1', 'aria-label': 'Audit log'},
            children: el('p', {
                className: 'notice notice--warning internal-admin-denied',
                children: 'You do not have permission to view the audit log.',
            }),
        });
    }

    const params = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const initialPage = parsePositiveInteger(params.get('page'), 1);
    const initialQuery = (params.get('q') ?? '').trim();

    const listMessage = createMessageBox();
    const tableBody = el('tbody', {
        children: createTableStatusRow('Loading audit log…'),
    });
    const table = el('table', {
        className: 'data-table internal-admin-table audit-log-table',
        attributes: {'aria-label': 'Audit log entries'},
        children: [
            el('thead', {
                children: el('tr', {
                    children: ['ID', 'User', 'Action', 'Context', 'Time'].map((label) => el('th', {
                        attributes: {scope: 'col'},
                        children: label,
                    })),
                }),
            }),
            tableBody,
        ],
    });
    let paginatedTable;
    const pagination = createPagination(initialPage, (pageNumber) => paginatedTable.setPage(pageNumber));
    pagination.element.setAttribute('aria-label', 'Audit log pages');

    const search = createSearchBox({
        placeholder: 'Search audit log users',
        buttonText: 'Search',
        onSearch(queryText) {
            const currentQuery = String(queryText ?? '').trim();
            search.setValue(currentQuery);
            paginatedTable.setQuery(currentQuery);
        },
        onReset() {
            paginatedTable.setQuery('');
        },
    });
    search.setValue(initialQuery);

    const page = el('section', {
        className: 'internal-admin-page audit-log-page',
        attributes: {'aria-label': 'Audit log'},
        children: el('div', {
            className: 'internal-admin-workspace',
            children: [
                el('section', {
                    className: 'internal-admin-list-panel audit-log-list-panel',
                    attributes: {'aria-label': 'Audit log entries'},
                    children: [
                        listMessage,
                        el('div', {className: 'data-table-wrap internal-admin-table-wrap', children: table}),
                        pagination.element,
                    ],
                }),
                el('aside', {
                    className: 'internal-admin-sidebar audit-log-sidebar',
                    attributes: {'aria-label': 'Search audit log'},
                    children: search.element,
                }),
            ],
        }),
    });

    paginatedTable = createPaginatedTable({
        tableBody,
        listMessage,
        pagination,
        fetchPage({page: pageNumber, query: queryText}) {
            const queryParams = new URLSearchParams();
            queryParams.set('page', String(pageNumber));
            if (queryText !== '') {
                queryParams.set('q', queryText);
            }
            return get(`${AUDIT_LOG_URL}?${queryParams}`);
        },
        getItems: (data) => data?.entries,
        renderRow: createAuditLogRow,
        renderStatusRow: createTableStatusRow,
        messages: {
            loading: 'Loading audit log…',
            empty: 'No audit log entries found.',
            emptySearch: 'No audit log entries match your search.',
            error: 'Could not load the audit log.',
        },
        defaultPerPage: PER_PAGE,
        initialPage,
        initialQuery,
        signal,
    });
    paginatedTable.load();
    return page;
}

function createAuditLogRow(entry) {
    const user = entry?.user ?? null;
    const anonymous = entry?.anonymous === true || user === null;
    const displayName = user?.displayName ?? '';
    const profileHref = anonymous ? null : userProfileHref(user.id);
    return el('tr', {
        className: 'internal-admin-table-row audit-log-table-row',
        attributes: {'data-audit-log-id': entry?.id ?? ''},
        children: [
            el('td', {className: 'audit-log-id-cell', children: entry?.id ?? ''}),
            el('td', {
                className: 'audit-log-user-cell',
                children: anonymous
                    ? el('span', {className: 'audit-log-anonymous', children: 'Anonymous'})
                    : [
                        `#${user.id ?? ''} — ${user.loginName ?? ''} (`,
                        profileHref === null
                            ? displayName
                            : el('a', {
                                className: 'user-profile-link',
                                attributes: {href: profileHref},
                                children: displayName,
                            }),
                        ')',
                    ],
            }),
            el('td', {
                className: 'audit-log-action-cell',
                children: auditActionLabel(entry?.actionType),
            }),
            el('td', {className: 'audit-log-context-cell', children: entry?.context ?? ''}),
            el('td', {className: 'audit-log-time-cell', children: entry?.time ?? ''}),
        ],
    });
}

function createTableStatusRow(text) {
    return el('tr', {
        className: 'internal-admin-table-status data-table-status',
        children: el('td', {attributes: {colspan: '5'}, children: text}),
    });
}
