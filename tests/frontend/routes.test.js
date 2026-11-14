import {assertDeepEqual, assertEqual, assertTrue} from './assert.js';
import {RoutePath, userProfileHref} from '../../public/js/routes.js';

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
    for (const match of source.matchAll(/case ([A-Z0-9_]+) = '([^']+)';/g)) {
        canonical[match[1]] = match[2];
    }

    assertTrue(Object.keys(canonical).length > 0, 'RouteEnum.php should declare routes');
    assertDeepEqual(sortEntries(RoutePath), sortEntries(canonical));
}

export async function testRoutePathsAreImmutableAndUnique() {
    assertTrue(Object.isFrozen(RoutePath));
    assertTrue(Object.keys(RoutePath).every((name) => /^[A-Z][A-Z0-9_]*$/.test(name)));
    const paths = Object.values(RoutePath);
    assertTrue(paths.every((path) => typeof path === 'string' && path.startsWith('/')));
    assertTrue(paths.every((path) => path === '/' || !path.endsWith('/')), 'routes must not have trailing slashes');
    assertEqualUnique(paths);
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

export async function testUserProfileHrefRequiresPositiveSafeInteger() {
    assertEqual(userProfileHref(1), '/user?id=1');
    assertEqual(userProfileHref(Number.MAX_SAFE_INTEGER), `/user?id=${Number.MAX_SAFE_INTEGER}`);

    for (const invalidId of [0, -1, 1.5, Number.NaN, Number.POSITIVE_INFINITY, Number.MAX_SAFE_INTEGER + 1, '1', null]) {
        assertEqual(userProfileHref(invalidId), null, `${String(invalidId)} should not form a profile URL`);
    }
}

function assertEqualUnique(values) {
    if (new Set(values).size !== values.length) {
        throw new Error('route paths should be unique');
    }
}
