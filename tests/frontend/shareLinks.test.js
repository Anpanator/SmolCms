import {
    assertDeepEqual,
    assertEqual,
    assertFalse,
    assertRejects,
    assertTrue,
} from './assert.js';
import {mockFetch, useFetch} from './mocks.js';
import {RoutePath} from '../../public/js/routes.js';
import {
    absoluteShareLinkUrl,
    copyToClipboard,
    createShareLink,
    deleteShareLink,
    fetchShareLinks,
    formatShareLinkTimestamp,
    normalizeShareLink,
    normalizeShareLinksResponse,
    SHARE_LINK_LABELS,
    shareLinkDisplayName,
    shareLinkLastUsedLabel,
    shareLinkTargetLabel,
    shareLinkValidityLabel,
} from '../../public/js/shareLinks.js';

const TOKEN = `${'a'.repeat(32)}.${'b'.repeat(64)}`;

function makePayload(overrides = {}) {
    return {
        id: 11,
        publicId: 'a'.repeat(32),
        page: 'expense_calculator',
        parameters: {calculation: '1'},
        name: 'Family budget',
        createdAt: '2026-12-29 10:00:00',
        expiresAt: '2026-12-30 10:00:00',
        permanent: false,
        lastUsedAt: null,
        useCount: 0,
        url: `/expense-calculator?calculation=1&share=${TOKEN}`,
        ...overrides,
    };
}

function requestPath(call) {
    return new URL(call.url, 'http://localhost').pathname;
}

function shareLinkUrl(id) {
    return RoutePath.API_SHARE_LINK_DELETE.replace('{shareLinkId}', String(id));
}

export async function testNormalizeShareLinkIsStrictAndDropsUnknownFields() {
    const payload = makePayload({
        ownerId: 7,
        secret: 'signing-secret-must-not-leak',
    });
    const normalized = normalizeShareLink(payload);
    assertDeepEqual(normalized, makePayload());
    assertEqual('ownerId' in normalized, false, 'owner fields must be dropped');
    assertEqual('secret' in normalized, false, 'signing fields must be dropped');

    const permanent = normalizeShareLink(makePayload({
        permanent: true,
        expiresAt: null,
        name: null,
        lastUsedAt: '2026-12-29 11:30:00',
        useCount: 4,
    }));
    assertEqual(permanent.permanent, true);
    assertEqual(permanent.expiresAt, null);
    assertEqual(permanent.name, null);
    assertEqual(permanent.lastUsedAt, '2026-12-29 11:30:00');
    assertEqual(permanent.useCount, 4);

    const invalidCases = [
        ['null input', null],
        ['array', []],
        ['zero id', makePayload({id: 0})],
        ['string id', makePayload({id: '11'})],
        ['fractional id', makePayload({id: 1.5})],
        ['empty publicId', makePayload({publicId: ''})],
        ['non-string publicId', makePayload({publicId: 5})],
        ['empty page', makePayload({page: ''})],
        ['missing parameters', makePayload({parameters: null})],
        ['array parameters', makePayload({parameters: []})],
        ['non-string parameter', makePayload({parameters: {calculation: 1}})],
        ['empty parameter', makePayload({parameters: {calculation: ''}})],
        ['too many parameters', makePayload({
            parameters: Object.fromEntries(Array.from({length: 11}, (_, index) => [`p${index}`, 'v'])),
        })],
        ['numeric name', makePayload({name: 3})],
        ['empty createdAt', makePayload({createdAt: ''})],
        ['numeric expiresAt', makePayload({expiresAt: 12})],
        ['empty expiresAt', makePayload({expiresAt: ''})],
        ['non-boolean permanent', makePayload({permanent: 'false'})],
        ['permanent with expiry', makePayload({permanent: true, expiresAt: '2026-12-30 10:00:00'})],
        ['temporary without expiry', makePayload({permanent: false, expiresAt: null})],
        ['numeric lastUsedAt', makePayload({lastUsedAt: 12})],
        ['negative useCount', makePayload({useCount: -1})],
        ['fractional useCount', makePayload({useCount: 1.5})],
        ['absolute url', makePayload({url: 'https://example.test/expense-calculator?share=x'})],
        ['protocol-relative url', makePayload({url: '//example.test/expense-calculator'})],
        ['single-backslash url', makePayload({url: '/\\evil.example/path'})],
        ['double-backslash url', makePayload({url: '/\\\\evil.example/path'})],
        ['backslash in query', makePayload({url: '/expense-calculator?share=a\\b'})],
        ['empty url', makePayload({url: ''})],
    ];
    for (const [label, value] of invalidCases) {
        assertEqual(normalizeShareLink(value), null, `${label} should be rejected`);
    }
}

export function testNormalizeShareLinksResponseEnvelopeAndEntries() {
    assertEqual(normalizeShareLinksResponse(null), null);
    assertEqual(normalizeShareLinksResponse([]), null);
    assertEqual(normalizeShareLinksResponse({}), null);
    assertEqual(normalizeShareLinksResponse({shareLinks: 'no'}), null);

    const normalized = normalizeShareLinksResponse({
        shareLinks: [
            makePayload({id: 1}),
            {id: 0},
            makePayload({id: 2, url: 'https://wrong.test/x'}),
            makePayload({id: 3, page: 'another_page', parameters: {key: 'value'}}),
        ],
    });
    assertEqual(Array.isArray(normalized), true);
    assertDeepEqual(normalized.map((link) => link.id), [1, 3]);
}

export async function testFetchShareLinksUsesRouteAndForwardsSignal() {
    const controller = new AbortController();
    const fetchMock = mockFetch((url, options) => {
        assertEqual(url, RoutePath.API_SHARE_LINKS);
        assertEqual(options.method, 'GET');
        assertEqual(options.signal, controller.signal);
        return {
            status: 200,
            body: {shareLinks: [makePayload({id: 5}), {id: 0}]},
        };
    });
    const restore = useFetch(fetchMock);
    try {
        const links = await fetchShareLinks(controller.signal);
        assertDeepEqual(links.map((link) => link.id), [5]);
        assertEqual(fetchMock.calls.length, 1);
        assertEqual(requestPath(fetchMock.calls[0]), RoutePath.API_SHARE_LINKS);
    } finally {
        restore();
    }

    const malformedMock = mockFetch(() => ({status: 200, body: {shareLinks: 'broken'}}));
    const restoreMalformed = useFetch(malformedMock);
    try {
        await assertRejects(
            () => fetchShareLinks(),
            /invalid share links response/i,
            'malformed GET response should reject',
        );
    } finally {
        restoreMalformed();
    }
}

export async function testCreateAndDeleteShareLinkWrappers() {
    const createdPayload = {
        page: 'expense_calculator',
        parameters: {calculation: '1'},
        name: 'Budget',
        permanent: true,
    };
    const fetchMock = mockFetch((url, options) => {
        if (url === RoutePath.API_SHARE_LINKS_POST) {
            assertEqual(options.method, 'POST');
            assertDeepEqual(JSON.parse(options.body), createdPayload);
            return {
                status: 201,
                body: {shareLink: makePayload({id: 21, name: 'Budget', permanent: true, expiresAt: null})},
            };
        }
        if (url === shareLinkUrl(9)) {
            assertEqual(options.method, 'DELETE');
            return {status: 204, body: null};
        }
        return {status: 500, body: null};
    });
    const restore = useFetch(fetchMock);
    try {
        const created = await createShareLink(createdPayload);
        assertEqual(created.id, 21);
        assertEqual(created.permanent, true);
        assertEqual(fetchMock.calls[0].options.signal, undefined);

        const deleted = await deleteShareLink(9);
        assertEqual(deleted, undefined);
        assertEqual(fetchMock.calls[1].options.signal, undefined);
        assertEqual(requestPath(fetchMock.calls[1]), shareLinkUrl(9));
    } finally {
        restore();
    }

    const invalidMock = mockFetch(() => ({status: 201, body: {shareLink: {id: 1}}}));
    const restoreInvalid = useFetch(invalidMock);
    try {
        await assertRejects(
            () => createShareLink(createdPayload),
            /invalid share link response/i,
            'malformed create response should reject',
        );
    } finally {
        restoreInvalid();
    }

    const idMock = mockFetch(() => ({status: 204, body: null}));
    const restoreId = useFetch(idMock);
    try {
        await assertRejects(
            () => deleteShareLink(0),
            (error) => error instanceof TypeError,
            'invalid IDs should be rejected',
        );
        assertEqual(idMock.calls.length, 0);
    } finally {
        restoreId();
    }
}

export function testAbsoluteShareLinkUrlUsesCurrentOriginAndFallback() {
    const relative = `/expense-calculator?calculation=1&share=${TOKEN}`;
    const origin = window.location.origin;
    const expectedBase = typeof origin === 'string' && origin !== '' && origin !== 'null'
        ? origin
        : window.location.href;
    assertEqual(absoluteShareLinkUrl(relative), new URL(relative, expectedBase).href);
    assertTrue(
        /^[a-z][a-z0-9+.-]*:\/\//i.test(absoluteShareLinkUrl(relative)),
        'the display URL must be absolute',
    );
}

export function testShareLinkTargetLabelAndTimestampFormatting() {
    assertEqual(
        shareLinkTargetLabel({page: 'expense_calculator', parameters: {calculation: '42'}}),
        'Expense Calculator / Calculation #42',
    );
    assertEqual(
        shareLinkTargetLabel({page: 'expense_calculator', parameters: {}}),
        'Expense Calculator',
    );
    assertEqual(
        shareLinkTargetLabel({page: 'other_page', parameters: {b: '2', a: '1'}}),
        'other_page (a=1, b=2)',
    );
    assertEqual(shareLinkTargetLabel({page: 'other_page', parameters: {}}), 'other_page');
    assertEqual(shareLinkTargetLabel(null), 'Unknown target');
    assertEqual(formatShareLinkTimestamp(' 2026-12-30 10:00:00 '), '2026-12-30 10:00:00');
    assertEqual(formatShareLinkTimestamp(null), '');
}

export function testShareLinkDisplayLabels() {
    assertTrue(Object.isFrozen(SHARE_LINK_LABELS));
    assertEqual(SHARE_LINK_LABELS.created, 'Created');
    assertEqual(SHARE_LINK_LABELS.validity, 'Validity');
    assertEqual(SHARE_LINK_LABELS.lastUsed, 'Last used');
    assertEqual(SHARE_LINK_LABELS.useCount, 'Use count');
    assertEqual(shareLinkDisplayName({name: 'Family budget'}), 'Family budget');
    assertEqual(shareLinkDisplayName({name: null}), 'Unnamed');
    assertEqual(shareLinkDisplayName({}), 'Unnamed');
    assertEqual(
        shareLinkValidityLabel({permanent: false, expiresAt: ' 2026-12-30 10:00:00 '}),
        '2026-12-30 10:00:00',
    );
    assertEqual(shareLinkValidityLabel({permanent: true, expiresAt: null}), 'Permanent');
    assertEqual(shareLinkValidityLabel({permanent: false, expiresAt: null}), 'Permanent');
    assertEqual(shareLinkValidityLabel({permanent: true, expiresAt: '2026-12-30 10:00:00'}), 'Permanent');
    assertEqual(shareLinkLastUsedLabel({lastUsedAt: ' 2026-12-29 08:30:00 '}), '2026-12-29 08:30:00');
    assertEqual(shareLinkLastUsedLabel({lastUsedAt: null}), 'Never');
    assertEqual(shareLinkLastUsedLabel({}), 'Never');
}

export async function testCopyToClipboardHandlesSuccessFailureAndMissingApi() {
    const originalDescriptor = Object.getOwnPropertyDescriptor(navigator, 'clipboard');
    const setClipboard = (value) => {
        Object.defineProperty(navigator, 'clipboard', {configurable: true, value});
    };
    try {
        let copiedText = null;
        setClipboard({
            async writeText(text) {
                copiedText = text;
            },
        });
        assertEqual(await copyToClipboard('https://example.test/link'), true);
        assertEqual(copiedText, 'https://example.test/link');

        setClipboard({
            async writeText() {
                throw new Error('permission denied');
            },
        });
        assertEqual(await copyToClipboard('https://example.test/link'), false);

        setClipboard(null);
        assertEqual(await copyToClipboard('https://example.test/link'), false);

        setClipboard({});
        assertEqual(await copyToClipboard('https://example.test/link'), false);

        setClipboard(undefined);
        assertFalse(await copyToClipboard('https://example.test/link'));
    } finally {
        if (originalDescriptor === undefined) {
            delete navigator.clipboard;
        } else {
            Object.defineProperty(navigator, 'clipboard', originalDescriptor);
        }
    }
}
