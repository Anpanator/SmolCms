/**
 * Minimal JSON/fetch and multipart/XHR wrappers.
 *
 * All functions resolve with the decoded response body (or null for empty
 * bodies such as 204) and reject with an ApiError for non-2xx responses and
 * network failures. No work happens at import time.
 */
import {HttpContentType, HttpHeader} from './httpConstants.js';

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);

/**
 * The synchronizer token is stored here instead of importing session.js, which
 * imports this module. session.js keeps this value in sync with GET /api/session.
 *
 * @type {string|null}
 */
let csrfToken = null;

/**
 * Called with the request URL whenever the backend answers 401. The session
 * store uses it to drop a cached user that the server no longer recognizes.
 *
 * @type {((url: string) => void)|null}
 */
let unauthorizedHandler = null;

/**
 * Sets the token attached to unsafe requests. Pass null (or an empty value) to
 * stop sending a token, for example for an anonymous session.
 *
 * @param {string|null|undefined} token
 */
export function setCsrfToken(token) {
    csrfToken = typeof token === 'string' && token !== '' ? token : null;
}

/**
 * Registers the callback invoked for 401 responses.
 *
 * @param {((url: string) => void)|null} handler
 */
export function setUnauthorizedHandler(handler) {
    unauthorizedHandler = typeof handler === 'function' ? handler : null;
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
export async function request(url, { method = 'GET', body = null, headers = {}, keepalive = false, signal = null } = {}) {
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
export const get = (url, options = {}) => request(url, options);

/** POST a JSON body. */
export const postJson = (url, body) => request(url, { method: 'POST', body });

/** PATCH a JSON body. */
export const patchJson = (url, body) => request(url, { method: 'PATCH', body });

/** POST a multipart FormData body. */
export const postForm = (url, body) => request(url, { method: 'POST', body });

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
export function postFormWithProgress(url, body, onUploadProgress = () => {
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
