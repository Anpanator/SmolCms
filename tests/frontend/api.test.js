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
import {assertDeepEqual, assertEqual, assertRejects, assertTrue} from './assert.js';
import {mockFetch, mockXhr, useFetch, useXhr} from './mocks.js';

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
