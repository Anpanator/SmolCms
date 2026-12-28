/**
 * Shared test helpers: request mocks, history stubbing and navigation guard.
 * Importing this module has no side effects.
 */
import {assertEqual, assertTrue, settle} from './assert.js';
import {createHotkeyHandler} from '../../public/js/hotkeys.js';

const NULL_BODY_STATUSES = new Set([204, 205, 304]);

/**
 * Creates an externally settled promise, useful for holding a mock response
 * open while a test navigates away from the view that requested it.
 *
 * @returns {{promise: Promise<*>, resolve: (value: *) => void, reject: (reason: *) => void}}
 */
export function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((resolvePromise, rejectPromise) => {
        resolve = resolvePromise;
        reject = rejectPromise;
    });
    return {promise, resolve, reject};
}

/**
 * Creates a recordable fetch mock.
 *
 * @param {(url: string, options: object) => object|Response|Promise<*>|null} handler
 *   receives each request and returns either a Response, a descriptor
 *   ({ status, body, headers }) or a promise thereof. Returning null/undefined
 *   yields an empty 200 response.
 * @returns {Function & { calls: Array<{url: string, options: object}> }}
 */
export function mockFetch(handler) {
    const calls = [];
    const impl = (url, options = {}) => {
        calls.push({ url, options });
        return Promise.resolve(handler(url, options))
            .then((response) => {
                if (response instanceof Response) {
                    return response;
                }
                const { status = 200, body = null, headers = {} } = response ?? {};
                const hasNullBody = NULL_BODY_STATUSES.has(status);
                const payload = hasNullBody || body === null
                    ? null
                    : typeof body === 'string' ? body : JSON.stringify(body);
                return new Response(payload, { status, headers });
            });
    };
    impl.calls = calls;
    return impl;
}

class MockEventTarget {
    constructor() {
        this.listeners = new Map();
    }

    addEventListener(type, listener) {
        const listeners = this.listeners.get(type) ?? [];
        listeners.push(listener);
        this.listeners.set(type, listeners);
    }

    emit(type, details = {}) {
        const event = {type, ...details};
        for (const listener of this.listeners.get(type) ?? []) {
            listener(event);
        }
    }
}

/**
 * Creates a recordable XMLHttpRequest mock. Handlers receive the request and
 * return a response descriptor or promise; requests can also be completed
 * manually with request.respond() while testing progress updates.
 *
 * @param {(url: string, request: object) => object|Promise<*>} handler
 * @returns {Function & { calls: Array<object> }}
 */
export function mockXhr(handler) {
    const calls = [];

    class MockXMLHttpRequest {
        constructor() {
            this.upload = new MockEventTarget();
            this.events = new MockEventTarget();
            this.headers = [];
            this.status = 0;
            this.responseText = '';
        }

        open(method, url) {
            this.method = method;
            this.url = url;
        }

        setRequestHeader(name, value) {
            this.headers.push({name, value});
        }

        addEventListener(type, listener) {
            this.events.addEventListener(type, listener);
        }

        send(body) {
            this.body = body;
            calls.push(this);

            let response;
            try {
                response = handler(this.url, this);
            } catch {
                this.events.emit('error');
                return;
            }

            Promise.resolve(response).then(
                (value) => this.respond(value),
                () => this.events.emit('error'),
            );
        }

        respond(response = {}) {
            for (const progress of response.progressEvents ?? []) {
                this.upload.emit('progress', progress);
            }
            this.status = response.status ?? 200;
            const body = response.body ?? null;
            this.responseText = body === null ? '' : typeof body === 'string' ? body : JSON.stringify(body);
            this.events.emit('load');
        }

        abort() {
            if (this.aborted === true) {
                return;
            }
            this.aborted = true;
            this.events.emit('abort');
        }
    }

    MockXMLHttpRequest.calls = calls;
    return MockXMLHttpRequest;
}

/**
 * Temporarily replaces globalThis.XMLHttpRequest with the given implementation.
 *
 * @returns {Function} restore function
 */
export function useXhr(implementation) {
    const original = globalThis.XMLHttpRequest;
    globalThis.XMLHttpRequest = implementation;
    return () => {
        globalThis.XMLHttpRequest = original;
    };
}

/**
 * Temporarily replaces globalThis.fetch with the given implementation.
 *
 * @returns {Function} restore function
 */
export function useFetch(implementation) {
    const original = globalThis.fetch;
    globalThis.fetch = implementation;
    return () => {
        globalThis.fetch = original;
    };
}

/** Wrap a view in the same delegated-hotkey boundary used by the app shell. */
export function attachHotkeyHandler(view) {
    const container = document.createElement('div');
    container.append(view);
    const handler = createHotkeyHandler(container, () => view);
    return {
        container,
        destroy() {
            handler.destroy();
            container.remove();
        },
    };
}

/**
 * Submits a form programmatically and waits for the async handler.
 *
 * @param {HTMLFormElement} form
 */
export async function submitForm(form) {
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await settle();
}

/**
 * Mutes/unmutes the runner's navigation guard for tests that intentionally
 * let the default action of a click proceed (e.g. external links).
 *
 * @param {boolean} muted
 */
export function muteNavigation(muted) {
    window.__navigationMuted = muted;
}

/**
 * Creates a session user descriptor for the mocked /api/session endpoint.
 */
export function sessionResponse(user, quickTagsEnabled = false, csrfToken = null, theme = 'light') {
    return { status: 200, body: { user, quickTagsEnabled, csrfToken, theme } };
}

/** Creates a successful GET /api/share-links response descriptor. */
export function shareLinksResponse(shareLinks = []) {
    return { status: 200, body: { shareLinks } };
}

export function testUser(overrides = {}) {
    return { id: 1, displayName: 'Test User', accessLevel: 100, ...overrides };
}

/**
 * Asserts that a rendered tree contains none of the elements a hostile string
 * would create if it were parsed as markup. Views that legitimately render
 * images may pass selectors for those expected elements.
 *
 * @param {Element} root
 * @param {string} message
 * @param {string[]} allowedSelectors
 */
export function assertNoMarkup(
    root,
    message = 'hostile markup must render as text',
    allowedSelectors = [],
) {
    const injected = [...root.querySelectorAll('script, img, svg, iframe, object, embed, b, math')]
        .find((element) => !allowedSelectors.some((selector) => element.matches(selector))) ?? null;
    assertEqual(
        injected,
        null,
        `${message}${injected === null ? '' : ` (created <${injected.tagName.toLowerCase()}>)`}`,
    );
}

/** Asserts every element attribute stays inert: no handlers or active URL schemes. */
export function assertInertAttributes(root, message = 'rendered attributes must stay inert') {
    const urlAttributes = new Set(['href', 'src', 'action', 'formaction', 'xlink:href', 'srcdoc']);
    const elements = root instanceof Element ? [root, ...root.querySelectorAll('*')] : [...root.querySelectorAll('*')];
    for (const element of elements) {
        for (const attribute of element.attributes) {
            const name = attribute.name.toLowerCase();
            assertTrue(!name.startsWith('on'), `${message}: unexpected event handler ${name}`);
            if (urlAttributes.has(name)) {
                const value = attribute.value.trim().toLowerCase();
                assertTrue(
                    !/^(?:javascript|data|vbscript):/.test(value),
                    `${message}: unsafe ${name}=${attribute.value}`,
                );
            }
        }
    }
}

/**
 * Stubs History.prototype.pushState/replaceState (the real ones throw
 * SecurityError on file:// origins) and records the calls.
 *
 * @param {(history: {push: Array, replace: Array}) => (void|Promise<void>) } callback
 */
export async function withHistoryStub(callback) {
    const originalPush = History.prototype.pushState;
    const originalReplace = History.prototype.replaceState;
    const calls = { push: [], replace: [], back: 0, forward: 0 };
    const originalBack = History.prototype.back;
    const originalForward = History.prototype.forward;
    History.prototype.pushState = function (data, title, url) {
        calls.push.push({ data, title, url });
    };
    History.prototype.replaceState = function (data, title, url) {
        calls.replace.push({ data, title, url });
    };
    History.prototype.back = function () {
        calls.back++;
    };
    History.prototype.forward = function () {
        calls.forward++;
    };
    try {
        await callback(calls);
    } finally {
        History.prototype.pushState = originalPush;
        History.prototype.replaceState = originalReplace;
        History.prototype.back = originalBack;
        History.prototype.forward = originalForward;
    }
}
