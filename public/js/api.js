/**
 * Minimal JSON/fetch and multipart/XHR wrappers.
 *
 * All functions resolve with the decoded response body (or null for empty
 * bodies such as 204) and reject with an ApiError for non-2xx responses and
 * network failures. Importing this module performs no requests and has no
 * external side effects.
 */
import {HttpContentType, HttpHeader} from './httpConstants.js';

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);

function normalizeCsrfToken(token) {
    return typeof token === 'string' && token !== '' ? token : null;
}

function normalizeUnauthorizedHandler(handler) {
    return typeof handler === 'function' ? handler : null;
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

/**
 * Creates an isolated request transport with its own CSRF token and 401
 * callback. The token is attached only to unsafe requests; a 401 reports the
 * request URL to the registered callback.
 *
 * @returns {{
 *   request: (url: string, options?: object) => Promise<*>,
 *   get: (url: string, options?: object) => Promise<*>,
 *   postJson: (url: string, body: *) => Promise<*>,
 *   patchJson: (url: string, body: *) => Promise<*>,
 *   postForm: (url: string, body: *) => Promise<*>,
 *   postFormWithProgress: (url: string, body: FormData, onUploadProgress?: (event: ProgressEvent) => void) => Promise<*>,
 *   setCsrfToken: (token: string|null|undefined) => void,
 *   setUnauthorizedHandler: (handler: ((url: string) => void)|null) => void,
 *   acquireAuthOwnership: () => {
 *     setCsrfToken: (token: string|null|undefined) => void,
 *     setUnauthorizedHandler: (handler: ((url: string) => void)|null) => void,
 *     dispose: () => void,
 *   },
 * }}
 */
export function createApiClient() {
    /** @type {string|null} */
    let csrfToken = null;

    /** @type {((url: string) => void)|null} */
    let unauthorizedHandler = null;

    /** @type {object|null} */
    let authOwner = null;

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

    /**
     * Perform a request against the backend.
     *
     * @param {string} url
     * @param {{ method?: string, body?: *|FormData, headers?: Record<string, string>, keepalive?: boolean, signal?: AbortSignal|null }} [options]
     * - JSON objects are serialized and sent with the standard JSON content type.
     * - FormData instances are passed through untouched (multipart handling,
     *   including the multipart boundary, is left to the browser).
     * - `keepalive` is forwarded to fetch for best-effort page-dismissal requests.
     * - `signal` is forwarded to fetch so suggestion loaders can abort stale work.
     * @returns {Promise<*>} decoded JSON body, raw text for non-JSON bodies, null for empty bodies
     * @throws {ApiError} on non-2xx status and network failure
     */
    async function request(url, {
        method = 'GET',
        body = null,
        headers = {},
        keepalive = false,
        signal = null,
    } = {}) {
        let payload = null;
        const requestHeaders = addCsrfHeader(method, { ...headers });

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
        } catch {
            throw networkError();
        }

        // Reading the body belongs to the failure-conversion boundary too: a
        // stream/network failure while reading must reject with ApiError instead of
        // escaping as an unhandled rejection.
        let decoded;
        try {
            decoded = decodeResponseBody(await response.text());
        } catch {
            if (!response.ok) {
                notifyUnauthorized(response.status, url);
                throw new ApiError(response.status, null);
            }
            throw networkError();
        }

        if (!response.ok) {
            notifyUnauthorized(response.status, url);
            throw new ApiError(response.status, decoded);
        }
        return decoded;
    }

    /** GET a JSON resource, optionally with request options such as an AbortSignal. */
    const get = (url, options = {}) => request(url, options);

    /** POST a JSON body. */
    const postJson = (url, body) => request(url, { method: 'POST', body });

    /** PATCH a JSON body. */
    const patchJson = (url, body) => request(url, { method: 'PATCH', body });

    /** POST a multipart FormData body. */
    const postForm = (url, body) => request(url, { method: 'POST', body });

    /**
     * POST a multipart body through XMLHttpRequest so callers can observe upload
     * progress. The browser supplies the multipart Content-Type and boundary.
     *
     * @param {string} url
     * @param {FormData} body
     * @param {(event: ProgressEvent) => void} [onUploadProgress]
     * @returns {Promise<*>} decoded response body, raw text, or null for an empty body
     * @throws {ApiError} on non-2xx status and network failure
     */
    function postFormWithProgress(url, body, onUploadProgress = () => {
    }) {
        return new Promise((resolve, reject) => {
            try {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', url);
                if (csrfToken !== null) {
                    xhr.setRequestHeader(HttpHeader.X_CSRF_TOKEN, csrfToken);
                }
                xhr.upload.addEventListener('progress', onUploadProgress);
                xhr.addEventListener('load', () => {
                    if (xhr.status === 0) {
                        reject(networkError());
                        return;
                    }

                    const decoded = decodeResponseBody(xhr.responseText);
                    if (xhr.status < 200 || xhr.status >= 300) {
                        notifyUnauthorized(xhr.status, url);
                        reject(new ApiError(xhr.status, decoded));
                        return;
                    }
                    resolve(decoded);
                });
                xhr.addEventListener('error', () => reject(networkError()));
                xhr.addEventListener('abort', () => reject(networkError()));
                xhr.send(body);
            } catch {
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
