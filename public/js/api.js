/**
 * Minimal JSON/fetch and multipart/XHR wrappers.
 *
 * All functions resolve with the decoded response body (or null for empty
 * bodies such as 204) and reject with an ApiError for non-2xx responses and
 * network failures. Requests cancelled through an AbortSignal reject with an
 * ApiAbortError (an ApiError with status 0 and name "AbortError") so callers
 * can distinguish intentional teardown from a real failure. An HTTP 426
 * response requests one page reload of the current URL and still rejects with
 * an ApiError so callers do not leave unhandled rejections. Importing this
 * module performs no requests and has no external side effects.
 */
import {HttpContentType, HttpHeader} from './httpConstants.js';

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);
const COMMIT_HASH_META_NAME = 'smolcms-commit-hash';
const COMMIT_HASH_PATTERN = /^[0-9a-f]{7,40}$/;
const reloadRequests = new WeakMap();

function normalizeCsrfToken(token) {
    return typeof token === 'string' && token !== '' ? token : null;
}

function normalizeUnauthorizedHandler(handler) {
    return typeof handler === 'function' ? handler : null;
}

function normalizeCommitHash(value) {
    if (typeof value !== 'string') {
        return null;
    }
    const trimmed = value.trim();
    return COMMIT_HASH_PATTERN.test(trimmed) ? trimmed : null;
}

/**
 * Reads the deployed commit hash injected into the HTML shell. A missing meta
 * tag (for example file:// fixtures) or an empty/invalid value disables the
 * version header for this client.
 *
 * @param {Document|null} [documentObject]
 * @returns {string|null}
 */
export function readCommitHashFromDocument(documentObject = globalThis.document) {
    const meta = documentObject?.querySelector?.(`meta[name="${COMMIT_HASH_META_NAME}"]`);
    return normalizeCommitHash(meta?.getAttribute('content') ?? null);
}

function defaultReloadPage() {
    window.location.reload();
}

function requestPageReload(reload) {
    let state = reloadRequests.get(reload);
    if (state === undefined) {
        state = {requested: false};
        reloadRequests.set(reload, state);
    }
    if (state.requested) {
        return;
    }
    state.requested = true;
    try {
        reload();
    } catch {
        // Reload is best effort; the failing request still rejects with ApiError.
    }
}

export class ApiError extends Error {
    /**
     * @param {number} status HTTP status code, 0 for network failures
     * @param {*} body decoded response body, null when empty
     * @param {string} [message]
     */
    constructor(status, body, message = `API error (status ${status})`) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.body = body;
    }
}

/** Raised when an in-flight request is cancelled through its AbortSignal. */
export class ApiAbortError extends ApiError {
    constructor(message = 'Request aborted.') {
        super(0, null, message);
        this.name = 'AbortError';
        this.aborted = true;
    }
}

/** True for an intentional abort, including a native DOMException AbortError. */
export function isAbortError(error) {
    return error instanceof ApiAbortError
        || error?.name === 'AbortError'
        || error?.aborted === true;
}

/**
 * Creates an isolated request transport with its own CSRF token and 401
 * callback. The token is attached only to unsafe requests; a 401 reports the
 * request URL to the registered callback. Every client reads the shell commit
 * hash meta tag unless a getCommitHash seam is injected, and all clients share
 * one 426 reload request per page unless a reload seam is injected.
 *
 * @param {{getCommitHash?: (() => (string|null|undefined))|string|null,
 *   reload?: (() => void)|null}} [options]
 * @returns {{
 *   request: (url: string, options?: object) => Promise<*>,
 *   get: (url: string, options?: object) => Promise<*>,
 *   postJson: (url: string, body: *, options?: object) => Promise<*>,
 *   patchJson: (url: string, body: *, options?: object) => Promise<*>,
 *   postForm: (url: string, body: *, options?: object) => Promise<*>,
 *   postFormWithProgress: (url: string, body: FormData, onUploadProgress?: (event: ProgressEvent) => void, options?: object) => Promise<*>,
 *   setCsrfToken: (token: string|null|undefined) => void,
 *   setUnauthorizedHandler: (handler: ((url: string) => void)|null) => void,
 *   acquireAuthOwnership: () => {
 *     setCsrfToken: (token: string|null|undefined) => void,
 *     setUnauthorizedHandler: (handler: ((url: string) => void)|null) => void,
 *     dispose: () => void,
 *   },
 * }}
 */
export function createApiClient({
    getCommitHash = readCommitHashFromDocument,
    reload = defaultReloadPage,
} = {}) {
    /** @type {string|null} */
    let csrfToken = null;

    /** @type {((url: string) => void)|null} */
    let unauthorizedHandler = null;

    /** @type {object|null} */
    let authOwner = null;
    const reloadPage = typeof reload === 'function' ? reload : defaultReloadPage;

    function resolveCommitHash() {
        const value = typeof getCommitHash === 'function' ? getCommitHash() : getCommitHash;
        return normalizeCommitHash(value);
    }

    /**
     * Sets the token attached to unsafe requests. Pass null (or an empty value)
     * to stop sending a token, for example for an anonymous session.
     *
     * @param {string|null|undefined} token
     */
    function setCsrfToken(token) {
        csrfToken = normalizeCsrfToken(token);
    }

    /**
     * Registers the callback invoked for 401 responses.
     *
     * @param {((url: string) => void)|null} handler
     */
    function setUnauthorizedHandler(handler) {
        unauthorizedHandler = normalizeUnauthorizedHandler(handler);
    }

    /**
     * Lets the session layer react when a request proves the cached user is stale.
     *
     * @param {number} status
     * @param {string} url
     */
    function notifyUnauthorized(status, url) {
        if (status === 401) {
            unauthorizedHandler?.(url);
        }
    }

    /**
     * @param {string} method
     * @param {Record<string, string>} headers
     * @returns {Record<string, string>}
     */
    function addCsrfHeader(method, headers) {
        if (csrfToken !== null
            && !SAFE_METHODS.has(String(method).toUpperCase())
            && !(HttpHeader.X_CSRF_TOKEN in headers)) {
            headers[HttpHeader.X_CSRF_TOKEN] = csrfToken;
        }
        return headers;
    }

    /**
     * @param {Record<string, string>} headers
     * @returns {Record<string, string>}
     */
    function addCommitHashHeader(headers) {
        const commitHash = resolveCommitHash();
        if (commitHash !== null && !(HttpHeader.X_SMOLCMS_COMMIT_HASH in headers)) {
            headers[HttpHeader.X_SMOLCMS_COMMIT_HASH] = commitHash;
        }
        return headers;
    }

    /**
     * Handles failure status side effects: 426 requests a page reload and 401
     * reports the stale session. Other statuses only reject with ApiError.
     *
     * @param {number} status
     * @param {string} url
     */
    function notifyFailureStatus(status, url) {
        if (status === 426) {
            requestPageReload(reloadPage);
            return;
        }
        notifyUnauthorized(status, url);
    }

    function decodeResponseBody(text) {
        if (!text) {
            return null;
        }
        try {
            return JSON.parse(text);
        } catch {
            return text;
        }
    }

    function networkError() {
        return new ApiError(0, null, 'Network error: could not reach the server.');
    }

    function abortError() {
        return new ApiAbortError();
    }

    function wasAborted(error, signal) {
        return signal?.aborted === true || error?.name === 'AbortError';
    }

    /**
     * Perform a request against the backend.
     *
     * @param {string} url
     * @param {{ method?: string, body?: *|FormData, headers?: Record<string, string>, keepalive?: boolean, signal?: AbortSignal|null }} [options]
     * - JSON objects are serialized and sent with the standard JSON content type.
     * - FormData instances are passed through untouched (multipart handling,
     *   including the multipart boundary, is left to the browser).
     * - `keepalive` is forwarded to fetch for best-effort page-dismissal requests.
     * - `signal` is forwarded to fetch so view/panel teardown can cancel reads;
     *   an intentional abort rejects with ApiAbortError.
     * @returns {Promise<*>} decoded JSON body, raw text for non-JSON bodies, null for empty bodies
     * @throws {ApiError} on non-2xx status, network failure, and aborted requests
     */
    async function request(url, {
        method = 'GET',
        body = null,
        headers = {},
        keepalive = false,
        signal = null,
    } = {}) {
        if (signal?.aborted) {
            throw abortError();
        }
        let payload = null;
        const requestHeaders = addCommitHashHeader(addCsrfHeader(method, { ...headers }));

        if (body instanceof FormData) {
            payload = body;
        } else if (body !== null && body !== undefined) {
            payload = JSON.stringify(body);
            requestHeaders[HttpHeader.CONTENT_TYPE] = HttpContentType.JSON;
        }

        let response;
        try {
            response = await fetch(url, {
                method,
                headers: requestHeaders,
                body: payload,
                ...(keepalive ? {keepalive: true} : {}),
                ...(signal !== null ? {signal} : {}),
            });
        } catch (error) {
            if (wasAborted(error, signal)) {
                throw abortError();
            }
            throw networkError();
        }

        // Reading the body belongs to the failure-conversion boundary too: a
        // stream/network failure while reading must reject with ApiError instead of
        // escaping as an unhandled rejection.
        let decoded;
        try {
            decoded = decodeResponseBody(await response.text());
        } catch (error) {
            if (wasAborted(error, signal)) {
                throw abortError();
            }
            if (!response.ok) {
                notifyFailureStatus(response.status, url);
                throw new ApiError(response.status, null);
            }
            throw networkError();
        }

        if (!response.ok) {
            notifyFailureStatus(response.status, url);
            throw new ApiError(response.status, decoded);
        }
        return decoded;
    }

    /** GET a JSON resource, optionally with request options such as an AbortSignal. */
    const get = (url, options = {}) => request(url, options);

    /** POST a JSON body, optionally with request options such as an AbortSignal. */
    const postJson = (url, body, options = {}) => request(url, {...options, method: 'POST', body});

    /** PATCH a JSON body, optionally with request options such as an AbortSignal. */
    const patchJson = (url, body, options = {}) => request(url, {...options, method: 'PATCH', body});

    /** POST a multipart FormData body, optionally with request options. */
    const postForm = (url, body, options = {}) => request(url, {...options, method: 'POST', body});

    /**
     * POST a multipart body through XMLHttpRequest so callers can observe upload
     * progress. The browser supplies the multipart Content-Type and boundary.
     * Options may be passed as the fourth argument or as an object in the
     * third argument (with an optional onUploadProgress callback).
     *
     * @param {string} url
     * @param {FormData} body
     * @param {(event: ProgressEvent) => void|{signal?: AbortSignal|null, onUploadProgress?: (event: ProgressEvent) => void}} [onUploadProgress]
     * @param {{signal?: AbortSignal|null}} [options]
     * @returns {Promise<*>} decoded response body, raw text, or null for an empty body
     * @throws {ApiError} on non-2xx status, network failure, and aborted requests
     */
    function postFormWithProgress(url, body, onUploadProgress = () => {}, options = {}) {
        if (onUploadProgress !== null && typeof onUploadProgress === 'object') {
            options = onUploadProgress;
            onUploadProgress = options.onUploadProgress ?? (() => {});
        }
        if (typeof onUploadProgress !== 'function') {
            onUploadProgress = () => {};
        }
        const signal = options?.signal ?? null;
        return new Promise((resolve, reject) => {
            if (signal?.aborted) {
                reject(abortError());
                return;
            }
            let xhr;
            let abortListener = null;
            const cleanup = () => {
                if (signal !== null && abortListener !== null) {
                    signal.removeEventListener('abort', abortListener);
                    abortListener = null;
                }
            };
            try {
                xhr = new XMLHttpRequest();
                xhr.open('POST', url);
                if (csrfToken !== null) {
                    xhr.setRequestHeader(HttpHeader.X_CSRF_TOKEN, csrfToken);
                }
                const commitHash = resolveCommitHash();
                if (commitHash !== null) {
                    xhr.setRequestHeader(HttpHeader.X_SMOLCMS_COMMIT_HASH, commitHash);
                }
                xhr.upload.addEventListener('progress', onUploadProgress);
                xhr.addEventListener('load', () => {
                    cleanup();
                    if (xhr.status === 0) {
                        reject(networkError());
                        return;
                    }

                    const decoded = decodeResponseBody(xhr.responseText);
                    if (xhr.status < 200 || xhr.status >= 300) {
                        notifyFailureStatus(xhr.status, url);
                        reject(new ApiError(xhr.status, decoded));
                        return;
                    }
                    resolve(decoded);
                });
                xhr.addEventListener('error', () => {
                    cleanup();
                    reject(networkError());
                });
                xhr.addEventListener('abort', () => {
                    cleanup();
                    reject(signal?.aborted ? abortError() : networkError());
                });
                if (signal !== null) {
                    abortListener = () => xhr.abort();
                    signal.addEventListener('abort', abortListener, {once: true});
                }
                xhr.send(body);
            } catch {
                cleanup();
                reject(networkError());
            }
        });
    }

    /**
     * Claims ownership of this client's authentication transport for one
     * session. A newer claim supersedes the previous owner and starts clean.
     * The returned controller may change or clear transport state only while
     * it still owns it, so a disposed or superseded session cannot affect its
     * replacement.
     *
     * @returns {{
     *   setCsrfToken: (token: string|null|undefined) => void,
     *   setUnauthorizedHandler: (handler: ((url: string) => void)|null) => void,
     *   dispose: () => void,
     * }}
     */
    function acquireAuthOwnership() {
        const owner = {};
        authOwner = owner;
        csrfToken = null;
        unauthorizedHandler = null;
        return {
            setCsrfToken(token) {
                if (authOwner === owner) {
                    setCsrfToken(token);
                }
            },
            setUnauthorizedHandler(handler) {
                if (authOwner === owner) {
                    setUnauthorizedHandler(handler);
                }
            },
            dispose() {
                if (authOwner !== owner) {
                    return;
                }
                authOwner = null;
                csrfToken = null;
                unauthorizedHandler = null;
            },
        };
    }

    return {
        request,
        get,
        postJson,
        patchJson,
        postForm,
        postFormWithProgress,
        setCsrfToken,
        setUnauthorizedHandler,
        acquireAuthOwnership,
    };
}

/**
 * The shared application client. Named exports below delegate to it for
 * modules that do not receive a client directly.
 */
export const defaultApi = createApiClient();

export const request = defaultApi.request;
export const get = defaultApi.get;
export const postJson = defaultApi.postJson;
export const patchJson = defaultApi.patchJson;
export const postForm = defaultApi.postForm;
export const postFormWithProgress = defaultApi.postFormWithProgress;
export const setCsrfToken = defaultApi.setCsrfToken;
export const setUnauthorizedHandler = defaultApi.setUnauthorizedHandler;
