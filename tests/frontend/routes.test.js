import {assertDeepEqual, assertEqual, assertTrue} from './assert.js';
import {
    projectApiPath,
    projectBoardHref,
    projectEditHref,
    projectTaskHref,
    RoutePath,
    userProfileHref,
} from '../../public/js/routes.js';

async function readSource(relativeUrl) {
    const response = await fetch(new URL(relativeUrl, import.meta.url));
    if (!response.ok) {
        throw new Error(`Could not read ${relativeUrl}: ${response.status}`);
    }
    return response.text();
}

function sortEntries(record) {
    return Object.fromEntries(Object.entries(record).sort(([left], [right]) => left.localeCompare(right)));
}

export async function testRoutePathsMirrorTheBackendEnum() {
    const source = await readSource('../../src/Data/Constant/RouteEnum.php');
    const canonical = {};
    // RouteEnum is a pure enum; path() groups method-specific cases before one
    // string literal, e.g. `self::LOGIN, self::LOGIN_POST => '/login'`.
    for (const match of source.matchAll(/((?:self::[A-Z0-9_]+\s*,\s*)*self::[A-Z0-9_]+)\s*=>\s*'([^']+)'/g)) {
        const path = match[2];
        for (const nameMatch of match[1].matchAll(/self::([A-Z0-9_]+)/g)) {
            canonical[nameMatch[1]] = path;
        }
    }

    assertTrue(Object.keys(canonical).length > 0, 'RouteEnum.php should declare routes');
    assertDeepEqual(sortEntries(RoutePath), sortEntries(canonical));
}

export function testThemeEndpointUsesTheSharedRouteConstant() {
    assertEqual(RoutePath.API_PROFILE_THEME, '/api/profile/theme');
}

export function testWebAuthnLoginRoutesUseSharedRouteConstants() {
    assertEqual(RoutePath.API_LOGIN_WEBAUTHN_OPTIONS, '/api/login/webauthn/options');
    assertEqual(RoutePath.API_LOGIN_WEBAUTHN, '/api/login/webauthn');
}

export function testProfilePasswordRouteUsesSharedRouteConstant() {
    assertEqual(RoutePath.API_PROFILE_PASSWORD, '/api/profile/password');
}

export function testProfileWebAuthnRoutesUseSharedRouteConstants() {
    assertEqual(RoutePath.API_PROFILE_WEBAUTHN, '/api/profile/webauthn');
    assertEqual(RoutePath.API_PROFILE_WEBAUTHN_OPTIONS, '/api/profile/webauthn/options');
    assertEqual(RoutePath.API_PROFILE_WEBAUTHN_POST, '/api/profile/webauthn');
    assertEqual(RoutePath.API_PROFILE_WEBAUTHN_DELETE, '/api/profile/webauthn/{credentialId}');
}

export function testUserManagementWebAuthnResetRouteUsesSharedRouteConstant() {
    assertEqual(RoutePath.API_USERS_WEBAUTHN_RESET, '/api/users/webauthn/reset');
}

export function testImageRatingRouteUsesSharedRouteConstant() {
    assertEqual(RoutePath.API_IMAGE_RATING, '/api/image/rating');
}

export function testGlobalSettingsRoutesUseDistinctInternalPaths() {
    assertEqual(RoutePath.GLOBAL_SETTINGS, '/internal/settings');
    assertEqual(RoutePath.API_GLOBAL_SETTINGS, '/api/global-settings');
    assertEqual(RoutePath.API_GLOBAL_SETTINGS_POST, '/api/global-settings');
    assertTrue(RoutePath.GLOBAL_SETTINGS !== RoutePath.SETTINGS);
}

export function testClientIpEndpointUsesTheSharedRouteConstant() {
    assertEqual(RoutePath.CLIENT_IP, '/client-ip');
}

export function testThumbnailsUseStaticPathsWithoutAnApiRoute() {
    assertTrue(!('API_IMAGE_THUMB' in RoutePath), 'thumbnails must not have a protected API route');
    assertTrue(
        !Object.values(RoutePath).includes('/api/image/thumb'),
        'no client route should target /api/image/thumb',
    );
    assertTrue(
        Object.values(RoutePath).every((path) => !path.startsWith('/public/img/thumb/')),
        'static thumbnails are not routed SPA paths',
    );
}

export function testRoutePathsAreImmutableAndWellFormed() {
    assertTrue(Object.isFrozen(RoutePath));
    assertTrue(Object.keys(RoutePath).every((name) => /^[A-Z][A-Z0-9_]*$/.test(name)));
    const paths = Object.values(RoutePath);
    assertTrue(paths.every((path) => typeof path === 'string' && path.startsWith('/')));
    assertTrue(paths.every((path) => path === '/' || !path.endsWith('/')), 'routes must not have trailing slashes');
    assertEqual(Object.keys(RoutePath).length, paths.length);
}

export async function testQuickTagsUsesSharedRouteConstants() {
    const source = await readSource('../../public/js/quickTags.js');

    assertTrue(source.includes("from './routes.js'"), 'quickTags must import the shared route table');
    for (const routeName of ['API_TAGS_QUICK', 'API_SESSION_QUICK_TAGS', 'API_IMAGE_TAGS', 'API_IMAGE_TAGS_REMOVE']) {
        assertTrue(
            source.includes(`RoutePath.${routeName}`),
            `quickTags must reference RoutePath.${routeName} instead of a URL literal`,
        );
    }

    const urlLiterals = [...source.matchAll(/(['"])(\/(?:api|login)[^'"]*)\1/g)].map((match) => match[2]);
    assertDeepEqual(urlLiterals, [], 'quickTags must not contain hard-coded client URLs');
}

export async function testTouchedFrontendSourcesUseSharedRouteConstants() {
    const sources = [
        'session.js',
        'nav.js',
        'search.js',
        'quickTags.js',
        'tagList.js',
        'imageTaggingWorkspace.js',
        'reviewQueueLayout.js',
        'views/auditLog.js',
        'views/deleteQueue.js',
        'views/expenseCalculator.js',
        'views/globalSettings.js',
        'views/home.js',
        'views/image.js',
        'views/login.js',
        'views/profile.js',
        'views/projectBoard.js',
        'views/projectEdit.js',
        'views/projectSearch.js',
        'views/projects.js',
        'views/register.js',
        'views/review.js',
        'views/tagQueue.js',
        'views/tagme.js',
        'views/tags.js',
        'views/upload.js',
        'views/users.js',
        'projects/taskPanel.js',
        'expenseCalculator/transactionModal.js',
        'shareLinks.js',
    ];
    const routeFreeSources = [
        'expenseCalculator/dates.js',
        'expenseCalculator/model.js',
        'expenseCalculator/money.js',
        'expenseCalculator/shareLinkModal.js',
        'expenseCalculator/workspace.js',
    ];
    const urlLiteralPattern = /(['"`])(\/(?:api|login|logout|register|settings|user|upload-image|image|review|tags|tag-queue|delete-queue|tagme|users|audit-log|internal|projects|expense-calculator)(?:[^'"`]*))\1/g;

    for (const relativePath of sources) {
        const source = await readSource(`../../public/js/${relativePath}`);
        assertTrue(
            source.includes("from './routes.js'") || source.includes("from '../routes.js'"),
            `${relativePath} must import the shared route table`,
        );
        assertDeepEqual(
            [...source.matchAll(urlLiteralPattern)].map((match) => match[2]),
            [],
            `${relativePath} must not contain hard-coded route strings`,
        );
    }
    for (const relativePath of routeFreeSources) {
        const source = await readSource(`../../public/js/${relativePath}`);
        assertDeepEqual(
            [...source.matchAll(urlLiteralPattern)].map((match) => match[2]),
            [],
            `${relativePath} must not contain hard-coded route strings`,
        );
    }
}

export function testExpenseCalculatorRoutesUseSharedConstants() {
    assertEqual(RoutePath.EXPENSE_CALCULATOR, '/expense-calculator');
    assertEqual(RoutePath.API_EXPENSE_CALCULATIONS, '/api/expense-calculator/calculations');
    assertEqual(RoutePath.API_EXPENSE_CALCULATIONS_POST, '/api/expense-calculator/calculations');
    assertEqual(RoutePath.API_EXPENSE_CALCULATION, '/api/expense-calculator/calculations/{calculationId}');
    assertEqual(
        RoutePath.API_EXPENSE_CALCULATION_TRANSACTIONS_POST,
        '/api/expense-calculator/calculations/{calculationId}/transactions',
    );
    assertEqual(
        RoutePath.API_EXPENSE_CALCULATION_TRANSACTION_UPDATE,
        '/api/expense-calculator/calculations/{calculationId}/transactions/{transactionId}',
    );
    assertEqual(
        RoutePath.API_EXPENSE_CALCULATION_TRANSACTION_DELETE,
        '/api/expense-calculator/calculations/{calculationId}/transactions/{transactionId}',
    );
    assertEqual(
        RoutePath.API_EXPENSE_CALCULATION_SUMMARY,
        '/api/expense-calculator/calculations/{calculationId}/summary',
    );
    assertEqual(
        RoutePath.API_SHARED_EXPENSE_CALCULATION,
        '/api/shared/expense-calculator/calculation',
    );
    assertEqual(
        RoutePath.API_SHARED_EXPENSE_CALCULATION_SUMMARY,
        '/api/shared/expense-calculator/summary',
    );
}

export function testProjectTaskHrefTargetsTheBoardAndTask() {
    assertEqual(projectTaskHref(1, 2), '/projects/board?project=1&task=2');
    assertEqual(projectTaskHref('3', '4'), '/projects/board?project=3&task=4');

    for (const invalidId of [0, -1, 1.5, Number.NaN, Number.POSITIVE_INFINITY, 'x', null]) {
        assertEqual(projectTaskHref(invalidId, 2), null, `${String(invalidId)} should not form a task URL`);
        assertEqual(projectTaskHref(1, invalidId), null, `${String(invalidId)} should not form a task URL`);
    }
}

export async function testUserProfileHrefRequiresPositiveSafeInteger() {
    assertEqual(userProfileHref(1), '/user?id=1');
    assertEqual(userProfileHref(Number.MAX_SAFE_INTEGER), `/user?id=${Number.MAX_SAFE_INTEGER}`);

    for (const invalidId of [0, -1, 1.5, Number.NaN, Number.POSITIVE_INFINITY, Number.MAX_SAFE_INTEGER + 1, '1', null]) {
        assertEqual(userProfileHref(invalidId), null, `${String(invalidId)} should not form a profile URL`);
    }
}

export function testProjectLinksEncodeHostileIds() {
    const hostileId = '7"><svg/onload="window.__hostileRoute = 1">';
    const encoded = encodeURIComponent(hostileId);
    assertEqual(projectBoardHref(hostileId), `/projects/board?project=${encoded}`);
    assertEqual(projectEditHref(hostileId), `/projects/edit?project=${encoded}`);
    assertEqual(projectApiPath(RoutePath.API_PROJECT, {projectId: hostileId}), `/api/projects/${encoded}`);
    assertTrue(!projectBoardHref(hostileId).includes('<'));
    assertTrue(!projectEditHref(hostileId).includes('<'));
    assertTrue(!projectApiPath(RoutePath.API_PROJECT, {projectId: hostileId}).includes('<'));
}
