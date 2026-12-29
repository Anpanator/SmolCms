import {
    ApiAbortError,
    ApiError,
    createApiClient,
    get,
    isAbortError,
    patchJson,
    postForm,
    postFormWithProgress,
    postJson,
    request,
    setCsrfToken,
    setUnauthorizedHandler,
} from '../../public/js/api.js';
import {HttpContentType, HttpHeader} from '../../public/js/httpConstants.js';
import {createSession} from '../../public/js/session.js';
import {assertDeepEqual, assertEqual, assertRejects, assertTrue} from './assert.js';
import {mockFetch, mockXhr, sessionResponse, useFetch, useXhr} from './mocks.js';

export async function testSuccessJsonRoundTrip() {
    const fetchMock = mockFetch((url) => {
        assertEqual(url, '/api/session', 'should request the session url');
        return { status: 200, body: { user: { id: 1 } } };
    });
    const restore = useFetch(fetchMock);
    try {
        const data = await get('/api/session');
        assertDeepEqual(data, { user: { id: 1 } });
        assertEqual(fetchMock.calls.length, 1, 'fetch should be called once');
        assertEqual(fetchMock.calls[0].options.method, 'GET');
    } finally {
        restore();
    }
}

export async function testJsonBodyGetsJsonContentType() {
    const fetchMock = mockFetch(() => ({ status: 200, body: { ok: true } }));
    const restore = useFetch(fetchMock);
    try {
        await postJson('/login', { loginName: 'amy', password: 'long-enough-pass' });
        const { options } = fetchMock.calls[0];
        assertEqual(options.method, 'POST');
        assertEqual(options.headers[HttpHeader.CONTENT_TYPE], HttpContentType.JSON);
        assertDeepEqual(JSON.parse(options.body), { loginName: 'amy', password: 'long-enough-pass' });
    } finally {
        restore();
    }
}

export async function testPatchJsonUsesPatchAndJsonContentType() {
    const fetchMock = mockFetch(() => ({status: 200, body: {theme: 'dark'}}));
    const restore = useFetch(fetchMock);
    try {
        await patchJson('/api/profile/theme', {theme: 'dark'});
        const {options} = fetchMock.calls[0];
        assertEqual(options.method, 'PATCH');
        assertEqual(options.headers[HttpHeader.CONTENT_TYPE], HttpContentType.JSON);
        assertDeepEqual(JSON.parse(options.body), {theme: 'dark'});
    } finally {
        restore();
    }
}

export async function testKeepaliveIsForwardedToFetch() {
    const fetchMock = mockFetch(() => ({status: 200, body: {ok: true}}));
    const restore = useFetch(fetchMock);
    try {
        await request('/anything', {method: 'PATCH', body: {value: 1}, keepalive: true});
        await request('/anything');
        assertEqual(fetchMock.calls[0].options.keepalive, true);
        assertEqual(fetchMock.calls[1].options.keepalive, undefined,
            'ordinary requests should keep their original fetch options');
    } finally {
        restore();
    }
}

export async function testAbortSignalIsForwardedOnlyWhenProvided() {
    const fetchMock = mockFetch(() => ({status: 200, body: {tasks: []}}));
    const restore = useFetch(fetchMock);
    try {
        const controller = new AbortController();
        await get('/api/projects/tasks/suggest?q=abc', {signal: controller.signal});
        await get('/api/projects/tasks/suggest?q=def');
        assertEqual(fetchMock.calls[0].options.signal, controller.signal);
        assertEqual(fetchMock.calls[1].options.signal, undefined);
    } finally {
        restore();
    }
}

export async function testMutationHelpersForwardOptionsAndAbortSignal() {
    const fetchMock = mockFetch(() => ({status: 200, body: {ok: true}}));
    const restore = useFetch(fetchMock);
    try {
        const controller = new AbortController();
        await postJson('/api/a', {value: 1}, {signal: controller.signal, keepalive: true});
        await patchJson('/api/b', {value: 2}, {signal: controller.signal});
        await postForm('/api/c', new FormData(), {signal: controller.signal});

        assertEqual(fetchMock.calls[0].options.method, 'POST');
        assertEqual(fetchMock.calls[0].options.signal, controller.signal);
        assertEqual(fetchMock.calls[0].options.keepalive, true);
        assertEqual(fetchMock.calls[1].options.method, 'PATCH');
        assertEqual(fetchMock.calls[1].options.signal, controller.signal);
        assertEqual(fetchMock.calls[2].options.method, 'POST');
        assertEqual(fetchMock.calls[2].options.signal, controller.signal);
    } finally {
        restore();
    }
}

export async function testAbortedRequestsRejectWithApiAbortError() {
    const unauthorized = [];
    setUnauthorizedHandler((url) => unauthorized.push(url));
    let fetchCalls = 0;
    const fetchMock = mockFetch((_url, options = {}) => {
        fetchCalls++;
        return new Promise((_resolve, reject) => {
            options.signal?.addEventListener('abort', () => {
                reject(new DOMException('The operation was aborted.', 'AbortError'));
            });
        });
    });
    const restore = useFetch(fetchMock);
    try {
        const preAborted = new AbortController();
        preAborted.abort();
        const preError = await assertRejects(() => get('/api/pre-aborted', {signal: preAborted.signal}));
        assertTrue(preError instanceof ApiAbortError, 'a pre-aborted request should reject with ApiAbortError');
        assertTrue(preError instanceof ApiError, 'ApiAbortError should remain an ApiError');
        assertTrue(isAbortError(preError), 'isAbortError should recognize ApiAbortError');
        assertEqual(preError.status, 0);
        assertEqual(preError.name, 'AbortError');
        assertEqual(fetchCalls, 0, 'an already aborted signal must not call fetch');

        const controller = new AbortController();
        const pending = get('/api/in-flight', {signal: controller.signal});
        assertEqual(fetchMock.calls[0].options.signal, controller.signal);
        controller.abort();
        const error = await assertRejects(() => pending);
        assertTrue(error instanceof ApiAbortError, 'an in-flight abort should reject with ApiAbortError');
        assertEqual(error.status, 0);
        assertEqual(error.body, null);
        assertEqual(fetchCalls, 1);
        assertDeepEqual(unauthorized, [], 'an intentional abort must not trigger the unauthorized handler');
    } finally {
        setUnauthorizedHandler(null);
        restore();
    }
}

export async function testAbortedBodyReadRejectsWithApiAbortError() {
    const controller = new AbortController();
    const restore = useFetch(() => ({
        ok: true,
        status: 200,
        text: async () => {
            controller.abort();
            throw new DOMException('The operation was aborted.', 'AbortError');
        },
    }));
    try {
        const error = await assertRejects(() => get('/api/body', {signal: controller.signal}));
        assertTrue(error instanceof ApiAbortError, 'an aborted response body read should reject with ApiAbortError');
        assertTrue(isAbortError(error));
    } finally {
        restore();
    }
}

export async function testMultipartProgressSupportsAbortSignal() {
    const xhrMock = mockXhr(() => new Promise(() => {}));
    const restore = useXhr(xhrMock);
    try {
        const controller = new AbortController();
        const pending = postFormWithProgress(
            '/upload-image',
            new FormData(),
            () => {},
            {signal: controller.signal},
        );
        assertEqual(xhrMock.calls.length, 1);
        controller.abort();
        const error = await assertRejects(() => pending);
        assertTrue(error instanceof ApiAbortError, 'aborting an XHR upload should reject with ApiAbortError');
        assertEqual(error.status, 0);
        assertEqual(xhrMock.calls[0].aborted, true, 'the signal should abort the underlying XMLHttpRequest');
    } finally {
        restore();
    }
}

export async function testMultipartProgressAcceptsOptionsObjectAsThirdArgument() {
    const xhrMock = mockXhr(() => ({status: 201, body: {ok: true}}));
    const restore = useXhr(xhrMock);
    try {
        const controller = new AbortController();
        const progressEvents = [];
        await postFormWithProgress('/upload-image', new FormData(), {
            signal: controller.signal,
            onUploadProgress: (event) => progressEvents.push(event.loaded),
        });
        assertEqual(xhrMock.calls.length, 1);
        assertEqual(progressEvents.length, 0);
    } finally {
        restore();
    }
}

export async function testNon2xxThrowsApiErrorWithStatus() {
    const fetchMock = mockFetch(() => ({ status: 409, body: null }));
    const restore = useFetch(fetchMock);
    try {
        const error = await assertRejects(() => postJson('/register', {}));
        assertTrue(error instanceof ApiError, 'should throw an ApiError');
        assertEqual(error.status, 409);
        assertEqual(error.body, null);
    } finally {
        restore();
    }
}

export async function testNetworkFailureThrowsApiError() {
    const restore = useFetch(() => Promise.reject(new TypeError('Failed to fetch')));
    try {
        const error = await assertRejects(() => get('/api/session'));
        assertTrue(error instanceof ApiError, 'network failure should throw an ApiError');
        assertEqual(error.status, 0);
        assertEqual(error.body, null);
    } finally {
        restore();
    }
}

export async function testResponseBodyReadFailureThrowsApiError() {
    const restore = useFetch(() => ({
        ok: true,
        status: 200,
        text: async () => {
            throw new TypeError('body stream failed');
        },
    }));
    try {
        const error = await assertRejects(() => get('/api/images'));
        assertTrue(error instanceof ApiError, 'a body read failure must reject with an ApiError');
        assertEqual(error.status, 0);
        assertEqual(error.body, null);
    } finally {
        restore();
    }
}

export async function testErrorBodyReadFailurePreservesTheStatusCode() {
    const seen = [];
    setUnauthorizedHandler((url) => seen.push(url));
    const restore = useFetch(() => ({
        ok: false,
        status: 401,
        text: async () => {
            throw new TypeError('body stream failed');
        },
    }));
    try {
        const error = await assertRejects(() => get('/api/images'));
        assertTrue(error instanceof ApiError, 'a failed error-body read must reject with an ApiError');
        assertEqual(error.status, 401);
        assertEqual(error.body, null);
        assertDeepEqual(seen, ['/api/images'], 'the 401 handler should still run when its body cannot be read');
    } finally {
        setUnauthorizedHandler(null);
        restore();
    }
}

export async function testEmptyBody204ResolvesToNull() {
    const fetchMock = mockFetch(() => ({ status: 204, body: null }));
    const restore = useFetch(fetchMock);
    try {
        const data = await postJson('/logout');
        assertEqual(data, null, '204 response should decode to null');
        assertEqual(fetchMock.calls[0].options.method, 'POST');
    } finally {
        restore();
    }
}

export async function testFormDataPassesThroughUntouched() {
    const fetchMock = mockFetch(() => ({ status: 201, body: { filename: 'a.png' } }));
    const restore = useFetch(fetchMock);
    try {
        const formData = new FormData();
        formData.append('image', new File(['x'], 'a.png', { type: 'image/png' }));
        await postForm('/upload-image', formData);

        const { options } = fetchMock.calls[0];
        assertEqual(options.method, 'POST');
        assertEqual(options.body, formData, 'FormData instance should be passed through untouched');
        assertTrue(!(HttpHeader.CONTENT_TYPE in options.headers), 'multipart must not get a JSON content-type header');
    } finally {
        restore();
    }
}

export async function testMultipartProgressUsesXhrAndDoesNotSetContentType() {
    const xhrMock = mockXhr(() => ({
        status: 201,
        body: {filename: 'a.png'},
        progressEvents: [{loaded: 3, total: 10, lengthComputable: true}],
    }));
    const restore = useXhr(xhrMock);
    try {
        const formData = new FormData();
        formData.append('image[]', new File(['x'], 'a.png', {type: 'image/png'}));
        const progressEvents = [];
        const data = await postFormWithProgress('/upload-image', formData, (event) => {
            progressEvents.push({loaded: event.loaded, total: event.total, lengthComputable: event.lengthComputable});
        });

        assertDeepEqual(data, {filename: 'a.png'});
        assertEqual(xhrMock.calls.length, 1);
        assertEqual(xhrMock.calls[0].method, 'POST');
        assertEqual(xhrMock.calls[0].url, '/upload-image');
        assertEqual(xhrMock.calls[0].body, formData, 'FormData should be passed through untouched');
        assertEqual(xhrMock.calls[0].headers.length, 0, 'multipart Content-Type should be set by the browser');
        assertDeepEqual(progressEvents, [{loaded: 3, total: 10, lengthComputable: true}]);
    } finally {
        restore();
    }
}

export async function testMultipartApiErrorPreservesDecodedBody() {
    const xhrMock = mockXhr(() => ({status: 422, body: {error: 'bad image'}}));
    const restore = useXhr(xhrMock);
    try {
        const error = await assertRejects(() => postFormWithProgress('/upload-image', new FormData()));
        assertTrue(error instanceof ApiError, 'multipart errors should be ApiError instances');
        assertEqual(error.status, 422);
        assertDeepEqual(error.body, {error: 'bad image'});
    } finally {
        restore();
    }
}

export async function testMultipartNetworkFailureUsesApiError() {
    const xhrMock = mockXhr(() => Promise.reject(new TypeError('Network error')));
    const restore = useXhr(xhrMock);
    try {
        const error = await assertRejects(() => postFormWithProgress('/upload-image', new FormData()));
        assertTrue(error instanceof ApiError, 'multipart network failures should be ApiError instances');
        assertEqual(error.status, 0);
        assertEqual(error.body, null);
    } finally {
        restore();
    }
}

export async function testCsrfTokenIsAttachedToUnsafeRequestsOnly() {
    const fetchMock = mockFetch(() => ({ status: 200, body: { ok: true } }));
    const restore = useFetch(fetchMock);
    try {
        setCsrfToken('csrf-token-value');
        await get('/api/session');
        assertEqual(
            HttpHeader.X_CSRF_TOKEN in fetchMock.calls[0].options.headers,
            false,
            'GET requests must not send the CSRF token',
        );

        await postJson('/anything', { value: 1 });
        assertEqual(
            fetchMock.calls[1].options.headers[HttpHeader.X_CSRF_TOKEN],
            'csrf-token-value',
            'unsafe requests must send the CSRF token',
        );

        await request('/anything', { method: 'DELETE' });
        assertEqual(fetchMock.calls[2].options.headers[HttpHeader.X_CSRF_TOKEN], 'csrf-token-value');
    } finally {
        setCsrfToken(null);
        restore();
    }
}

export async function testNoCsrfHeaderWithoutASessionToken() {
    const fetchMock = mockFetch(() => ({ status: 200, body: { ok: true } }));
    const restore = useFetch(fetchMock);
    try {
        setCsrfToken(null);
        await postJson('/login', { loginName: 'amy', password: 'long-enough-pass' });
        assertEqual(
            HttpHeader.X_CSRF_TOKEN in fetchMock.calls[0].options.headers,
            false,
            'anonymous requests must not invent a CSRF token',
        );
    } finally {
        restore();
    }
}

export async function testMultipartUploadCarriesTheCsrfToken() {
    const xhrMock = mockXhr(() => ({ status: 201, body: { ok: true } }));
    const restore = useXhr(xhrMock);
    try {
        setCsrfToken('csrf-token-value');
        await postFormWithProgress('/upload-image', new FormData());
        assertDeepEqual(
            xhrMock.calls[0].headers,
            [{ name: HttpHeader.X_CSRF_TOKEN, value: 'csrf-token-value' }],
            'multipart uploads must carry the session CSRF token',
        );
    } finally {
        setCsrfToken(null);
        restore();
    }
}

export async function testNonJsonBodyResolvesAsText() {
    const fetchMock = mockFetch(() => ({ status: 200, body: 'plain-text-ok' }));
    const restore = useFetch(fetchMock);
    try {
        assertEqual(await get('/anything'), 'plain-text-ok');
    } finally {
        restore();
    }
}

export async function testErrorBodyIsPreservedOnApiError() {
    const fetchMock = mockFetch(() => ({ status: 400, body: { error: 'bad' } }));
    const restore = useFetch(fetchMock);
    try {
        const error = await assertRejects(() => request('/anything'));
        assertDeepEqual(error.body, { error: 'bad' });
    } finally {
        restore();
    }
}

export async function testUnauthorizedResponsesNotifyTheSessionLayer() {
    const seen = [];
    setUnauthorizedHandler((url) => seen.push(url));
    const fetchMock = mockFetch((url) => ({ status: url === '/api/session' ? 200 : 401, body: null }));
    const restore = useFetch(fetchMock);
    try {
        await get('/api/session');
        await assertRejects(() => get('/api/images'));
        assertDeepEqual(seen, ['/api/images'], '401 must report the request URL');

        const forbidden = mockFetch(() => ({ status: 403, body: null }));
        restore();
        const restoreForbidden = useFetch(forbidden);
        try {
            await assertRejects(() => get('/api/images'));
            assertEqual(seen.length, 1, '403 must not be treated as a stale session');
        } finally {
            restoreForbidden();
        }
    } finally {
        setUnauthorizedHandler(null);
        restore();
    }
}

export async function testApiClientsIsolateTokensAndUnauthorizedHandlers() {
    const first = createApiClient();
    const second = createApiClient();
    const firstUnauthorized = [];
    const secondUnauthorized = [];
    first.setCsrfToken('first-token');
    second.setCsrfToken('second-token');
    first.setUnauthorizedHandler((url) => firstUnauthorized.push(url));
    second.setUnauthorizedHandler((url) => secondUnauthorized.push(url));
    const fetchMock = mockFetch((url) => url === '/api/unauthorized'
        ? { status: 401, body: null }
        : { status: 200, body: { ok: true } });
    const restore = useFetch(fetchMock);
    try {
        await first.postJson('/api/first', { value: 1 });
        await second.postJson('/api/second', { value: 2 });
        assertEqual(fetchMock.calls[0].options.headers[HttpHeader.X_CSRF_TOKEN], 'first-token');
        assertEqual(fetchMock.calls[1].options.headers[HttpHeader.X_CSRF_TOKEN], 'second-token');

        await assertRejects(() => first.get('/api/unauthorized'));
        assertDeepEqual(firstUnauthorized, ['/api/unauthorized']);
        assertDeepEqual(secondUnauthorized, [], 'the other client must not receive the 401');

        await assertRejects(() => second.get('/api/unauthorized'));
        assertDeepEqual(secondUnauthorized, ['/api/unauthorized']);
    } finally {
        restore();
    }
}

export async function testShellCommitHashMetaTagIsSentOnSessionLoadFetchAndXhr() {
    const meta = document.createElement('meta');
    meta.setAttribute('name', 'smolcms-commit-hash');
    meta.setAttribute('content', '  abc1234  ');
    document.head.append(meta);
    const fetchMock = mockFetch((url) => url === '/api/session'
        ? sessionResponse(null)
        : {status: 200, body: {ok: true}});
    const xhrMock = mockXhr(() => ({status: 201, body: {ok: true}}));
    const restoreFetch = useFetch(fetchMock);
    const restoreXhr = useXhr(xhrMock);
    const client = createApiClient();
    const session = createSession({api: client});
    try {
        await session.load();
        await client.get('/api/one');
        await client.postFormWithProgress('/upload-image', new FormData());

        assertEqual(
            fetchMock.calls[0].options.headers[HttpHeader.X_SMOLCMS_COMMIT_HASH],
            'abc1234',
            'session load must send the shell commit hash',
        );
        assertEqual(fetchMock.calls[1].options.headers[HttpHeader.X_SMOLCMS_COMMIT_HASH], 'abc1234');
        const xhrHeaders = Object.fromEntries(
            xhrMock.calls[0].headers.map((header) => [header.name, header.value]),
        );
        assertEqual(xhrHeaders[HttpHeader.X_SMOLCMS_COMMIT_HASH], 'abc1234');
    } finally {
        session.dispose();
        restoreXhr();
        restoreFetch();
        meta.remove();
    }
}

export async function testCommitHashHeaderIsOmittedWhenMetaTagIsMissingOrInvalid() {
    document.querySelector('meta[name="smolcms-commit-hash"]')?.remove();
    const fetchMock = mockFetch(() => ({status: 200, body: {ok: true}}));
    const restore = useFetch(fetchMock);
    const client = createApiClient();
    const meta = document.createElement('meta');
    meta.setAttribute('name', 'smolcms-commit-hash');
    try {
        await client.get('/api/no-meta');
        assertEqual(
            HttpHeader.X_SMOLCMS_COMMIT_HASH in fetchMock.calls[0].options.headers,
            false,
            'a missing meta tag must omit the commit hash header',
        );

        meta.setAttribute('content', 'not-a-valid-hash');
        document.head.append(meta);
        await client.get('/api/invalid-meta');
        assertEqual(
            HttpHeader.X_SMOLCMS_COMMIT_HASH in fetchMock.calls[1].options.headers,
            false,
            'an invalid meta tag must omit the commit hash header',
        );
    } finally {
        meta.remove();
        restore();
    }
}

export async function testCustomApiClientSendsInjectedCommitHashOnFetchAndXhr() {
    const client = createApiClient({getCommitHash: () => 'deadbeef'});
    const fetchMock = mockFetch(() => ({status: 200, body: {ok: true}}));
    const xhrMock = mockXhr(() => ({status: 201, body: {ok: true}}));
    const restoreFetch = useFetch(fetchMock);
    const restoreXhr = useXhr(xhrMock);
    try {
        await client.get('/api/custom');
        await client.postFormWithProgress('/upload-image', new FormData());

        assertEqual(fetchMock.calls[0].options.headers[HttpHeader.X_SMOLCMS_COMMIT_HASH], 'deadbeef');
        const xhrHeaders = Object.fromEntries(
            xhrMock.calls[0].headers.map((header) => [header.name, header.value]),
        );
        assertEqual(xhrHeaders[HttpHeader.X_SMOLCMS_COMMIT_HASH], 'deadbeef');
    } finally {
        restoreXhr();
        restoreFetch();
    }
}

export async function testUpgradeRequiredRejectsApiErrorAndReloadsCurrentPageOnce() {
    let reloads = 0;
    const client = createApiClient({reload: () => { reloads++; }});
    const unauthorized = [];
    client.setUnauthorizedHandler((url) => unauthorized.push(url));
    const restore = useFetch(mockFetch(() => ({status: 426, body: null})));
    try {
        const error = await assertRejects(() => client.get('/projects/board?id=7#comments'));

        assertTrue(error instanceof ApiError, '426 must still reject with an ApiError');
        assertEqual(error.status, 426);
        assertEqual(error.body, null);
        assertEqual(reloads, 1, '426 must request a reload of the current page once');
        assertDeepEqual(unauthorized, [], '426 must not trigger the 401 login redirect');
    } finally {
        restore();
    }
}

export async function testConcurrentUpgradeRequiredResponsesCoalesceIntoOneReload() {
    let reloads = 0;
    const client = createApiClient({reload: () => { reloads++; }});
    const restoreFetch = useFetch(mockFetch(() => ({status: 426, body: null})));
    const restoreXhr = useXhr(mockXhr(() => ({status: 426, body: null})));
    try {
        const [fetchError, xhrError] = await Promise.all([
            assertRejects(() => client.get('/api/first')),
            assertRejects(() => client.postFormWithProgress('/upload-image', new FormData())),
        ]);

        assertTrue(fetchError instanceof ApiError, 'the fetch 426 must reject with ApiError');
        assertTrue(xhrError instanceof ApiError, 'the XHR 426 must reject with ApiError');
        assertEqual(fetchError.status, 426);
        assertEqual(xhrError.status, 426);
        assertEqual(reloads, 1, 'concurrent 426 responses must request only one reload');
    } finally {
        restoreXhr();
        restoreFetch();
    }
}

export async function testNonUpgradeRequiredFailuresDoNotReload() {
    let reloads = 0;
    const client = createApiClient({reload: () => { reloads++; }});
    const statuses = [400, 401, 403, 404, 409, 422, 429, 500, 503];
    let nextStatus = 0;
    const restoreFetch = useFetch(mockFetch(() => ({
        status: statuses[nextStatus++],
        body: null,
    })));
    const restoreXhr = useXhr(mockXhr(() => ({status: 409, body: null})));
    try {
        for (const status of statuses) {
            const error = await assertRejects(() => client.get('/api/status'));
            assertEqual(error.status, status);
        }
        const xhrError = await assertRejects(
            () => client.postFormWithProgress('/upload-image', new FormData()),
        );
        assertEqual(xhrError.status, 409);
        assertEqual(reloads, 0, 'other client and server errors must not trigger a reload');
    } finally {
        restoreXhr();
        restoreFetch();
    }
}
