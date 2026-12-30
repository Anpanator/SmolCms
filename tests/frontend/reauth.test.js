import {
    assertDeepEqual,
    assertEqual,
    assertFalse,
    assertRejects,
    assertTrue,
    settle,
} from './assert.js';
import {ApiAbortError, ApiError, isAbortError} from '../../public/js/api.js';
import {
    ReauthError,
    ReauthErrorCode,
    executeWithReauth,
    promptReauthentication,
} from '../../public/js/reauth.js';
import {RoutePath} from '../../public/js/routes.js';
import {submitForm} from './mocks.js';

const VALID_PASSWORD = 'correct-password-123';

function buffer(...values) {
    return Uint8Array.from(values).buffer;
}

function publicKeyOptions(challenge = 'AQIDBA') {
    return {
        challenge,
        rpId: 'localhost',
        timeout: 60000,
        userVerification: 'preferred',
        allowCredentials: [
            {id: 'CgsM', type: 'public-key', transports: ['usb']},
            {id: 'DQ4P', type: 'public-key'},
        ],
    };
}

function assertionCredential() {
    return {
        id: 'credential-id',
        rawId: buffer(1, 2, 3),
        type: 'public-key',
        response: {
            clientDataJSON: buffer(4, 5, 6),
            authenticatorData: buffer(7, 8),
            signature: buffer(9, 10),
            userHandle: null,
        },
    };
}

function expectedSerializedCredential() {
    return {
        id: 'credential-id',
        rawId: 'AQID',
        type: 'public-key',
        response: {
            clientDataJSON: 'BAUG',
            authenticatorData: 'Bwg',
            signature: 'CQo',
        },
    };
}

function waitForSignal(promise, signal) {
    return new Promise((resolve, reject) => {
        let done = false;
        const onAbort = () => {
            if (done) {
                return;
            }
            done = true;
            cleanup();
            reject(new ApiAbortError());
        };
        const cleanup = () => {
            if (signal !== null) {
                signal.removeEventListener('abort', onAbort);
            }
        };
        if (signal !== null) {
            if (signal.aborted) {
                onAbort();
                return;
            }
            signal.addEventListener('abort', onAbort, {once: true});
        }
        promise.then(
            (value) => {
                if (done) {
                    return;
                }
                done = true;
                cleanup();
                resolve(value);
            },
            (error) => {
                if (done) {
                    return;
                }
                done = true;
                cleanup();
                reject(error);
            },
        );
    });
}

/**
 * Fake API client seam. Responders receive {url, body, options, calls} and
 * may return a value, throw, or return a promise.
 */
function createFakeApi(responders) {
    const calls = [];
    return {
        calls,
        postJson(url, body, options = {}) {
            calls.push({url, body, options});
            const responder = responders[url];
            if (responder === undefined) {
                return Promise.reject(new Error(`Unexpected POST ${url}`));
            }
            let result;
            try {
                result = typeof responder === 'function'
                    ? responder({url, body, options, calls})
                    : responder;
            } catch (error) {
                return Promise.reject(error);
            }
            return waitForSignal(Promise.resolve(result), options.signal ?? null);
        },
    };
}

function createSession(user = {id: 1, displayName: 'Test User'}) {
    return {getUser: () => user};
}

async function waitForModal() {
    for (let attempt = 0; attempt < 20; attempt++) {
        const modal = document.querySelector('.modal-backdrop');
        if (modal !== null) {
            return modal;
        }
        await settle(1);
    }
    throw new Error('re-authentication modal was not opened');
}

function passwordInput(modal) {
    return modal.querySelector('input[name="password"]');
}

function submitButton(modal) {
    return modal.querySelector('button[type="submit"]');
}

function formMessage(modal) {
    return modal.querySelector('.form-message');
}

async function submitPassword(modal, password) {
    passwordInput(modal).value = password;
    await submitForm(modal.querySelector('form.reauth-form'));
}

export async function testImportingReauthModuleHasNoSideEffects() {
    const beforeGlobals = new Set(Object.getOwnPropertyNames(window));
    const beforeTitle = document.title;
    const beforeBodyChildren = document.body.childNodes.length;
    const moduleUrl = new URL('../../public/js/reauth.js?import-side-effects-check', import.meta.url).href;
    const imported = await import(moduleUrl);
    const addedGlobals = Object.getOwnPropertyNames(window).filter((name) => !beforeGlobals.has(name));
    assertDeepEqual(addedGlobals, []);
    assertEqual(document.title, beforeTitle);
    assertEqual(document.body.childNodes.length, beforeBodyChildren);
    assertEqual(typeof imported.executeWithReauth, 'function');
    assertEqual(typeof imported.promptReauthentication, 'function');
}

export async function testMutationSuccessSkipsPrompt() {
    const api = createFakeApi({});
    let mutationCalls = 0;
    const result = await executeWithReauth(async () => {
        mutationCalls++;
        return {saved: true};
    }, {api, session: createSession(), signal: new AbortController().signal});

    assertDeepEqual(result, {saved: true});
    assertEqual(mutationCalls, 1, 'mutation should run once without re-authentication');
    assertEqual(api.calls.length, 0, 'successful mutations must not call reauth endpoints');
    assertEqual(document.querySelector('.modal-backdrop'), null, 'no prompt should open');
}

export async function testPasswordOnlyFlowRetriesMutationOnce(fixture) {
    const opener = document.createElement('button');
    opener.textContent = 'Sensitive action';
    fixture.append(opener);
    opener.focus();

    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {secondFactorRequired: false},
        [RoutePath.API_REAUTH]: null,
    });
    let mutationCalls = 0;
    const mutation = async () => {
        mutationCalls++;
        if (mutationCalls === 1) {
            throw new ApiError(428, null);
        }
        return {saved: true};
    };

    const promptPromise = executeWithReauth(mutation, {api, session: createSession()});
    await settle();
    const modal = await waitForModal();
    const input = passwordInput(modal);
    const submit = submitButton(modal);

    assertEqual(modal.getAttribute('role'), 'dialog');
    assertEqual(modal.getAttribute('aria-modal'), 'true');
    assertEqual(
        modal.querySelector('.modal-title').textContent,
        'Re-authenticate',
    );
    assertEqual(modal.getAttribute('aria-labelledby'), modal.querySelector('.modal-title').id);
    assertEqual(input.type, 'password');
    assertEqual(input.autocomplete, 'current-password');
    const label = modal.querySelector(`label[for="${input.id}"]`);
    assertTrue(label !== null, 'password field needs a label');
    assertEqual(label.textContent, 'Password');
    assertTrue(submit.textContent.includes('Verify password'));
    assertEqual(modal.querySelector('.reauth-status').hidden, true);
    assertEqual(formMessage(modal).getAttribute('role'), 'alert');
    assertTrue(formMessage(modal).hidden, 'the error alert starts hidden');

    input.value = 'short';
    await submitForm(modal.querySelector('form.reauth-form'));
    const fieldError = modal.querySelector('.field-error');
    assertFalse(fieldError.hidden, 'invalid passwords should show a field error');
    assertEqual(api.calls.length, 1, 'client validation must not post re-authentication');

    passwordInput(modal).value = VALID_PASSWORD;
    await submitForm(modal.querySelector('form.reauth-form'));
    const result = await promptPromise;

    assertDeepEqual(result, {saved: true});
    assertEqual(mutationCalls, 2, 'the mutation should be retried once');
    assertDeepEqual(
        api.calls.map((call) => call.url),
        [RoutePath.API_REAUTH_OPTIONS, RoutePath.API_REAUTH],
    );
    assertDeepEqual(api.calls[0].body, {});
    assertDeepEqual(api.calls[1].body, {password: VALID_PASSWORD});
    assertEqual(modal.isConnected, false, 'the prompt should close after success');
    assertEqual(document.activeElement, opener, 'focus should return to the opener');
}

export async function testSecondFactorFlowUsesWebAuthnAndPostsCredential() {
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {
            secondFactorRequired: true,
            publicKey: publicKeyOptions(),
        },
        [RoutePath.API_REAUTH]: null,
    });
    const providerCalls = [];
    const credentialProvider = {
        get(options) {
            providerCalls.push(options);
            return Promise.resolve(assertionCredential());
        },
        create() {
            throw new Error('unexpected create call');
        },
    };
    let mutationCalls = 0;
    const mutation = async () => {
        mutationCalls++;
        if (mutationCalls === 1) {
            throw new ApiError(428, null);
        }
        return {saved: true};
    };

    const promptPromise = executeWithReauth(mutation, {
        api,
        credentialProvider,
        session: createSession(),
    });
    await settle();
    const modal = await waitForModal();
    assertTrue(submitButton(modal).textContent.includes('Use security key'));
    await submitPassword(modal, VALID_PASSWORD);
    const result = await promptPromise;

    assertDeepEqual(result, {saved: true});
    assertEqual(mutationCalls, 2);
    assertEqual(providerCalls.length, 1);
    const publicKey = providerCalls[0].publicKey;
    assertTrue(publicKey.challenge instanceof ArrayBuffer);
    assertDeepEqual([...new Uint8Array(publicKey.challenge)], [1, 2, 3, 4]);
    assertTrue(publicKey.allowCredentials[0].id instanceof ArrayBuffer);
    assertDeepEqual([...new Uint8Array(publicKey.allowCredentials[0].id)], [10, 11, 12]);
    assertTrue(providerCalls[0].signal instanceof AbortSignal);

    assertDeepEqual(
        api.calls.map((call) => call.url),
        [RoutePath.API_REAUTH_OPTIONS, RoutePath.API_REAUTH],
    );
    assertDeepEqual(api.calls[1].body, {
        password: VALID_PASSWORD,
        credential: expectedSerializedCredential(),
    });
}

export async function testFormAccessibilityAndPendingState(fixture) {
    const opener = document.createElement('button');
    fixture.append(opener);
    opener.focus();
    let resolveVerify;
    const verifyPromise = new Promise((resolve) => {
        resolveVerify = resolve;
    });
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {secondFactorRequired: false},
        [RoutePath.API_REAUTH]: () => verifyPromise,
    });
    const promptPromise = promptReauthentication({api});
    await settle();
    const modal = await waitForModal();
    const form = modal.querySelector('form.reauth-form');
    const input = passwordInput(modal);
    const submit = submitButton(modal);
    const cancel = modal.querySelector('.modal-cancel');

    assertEqual(cancel.getAttribute('type'), 'button');
    assertEqual(submit.getAttribute('type'), 'submit');
    assertEqual(document.activeElement, input, 'the password field should receive focus');

    await submitPassword(modal, VALID_PASSWORD);
    assertEqual(submit.disabled, true, 'submit must be disabled while pending');
    assertEqual(input.disabled, true, 'password input should be disabled while pending');
    assertEqual(form.getAttribute('aria-busy'), 'true');
    await submitForm(form);
    assertEqual(
        api.calls.filter((call) => call.url === RoutePath.API_REAUTH).length,
        1,
        'a second submit while pending must not send another request',
    );

    resolveVerify(null);
    assertEqual(await promptPromise, true);
    assertFalse(modal.isConnected);
    assertEqual(document.activeElement, opener, 'closing should restore focus');
}

export async function testCancelAndModalDismissRejectWithCancelled() {
    for (const action of ['button', 'escape', 'backdrop']) {
        const api = createFakeApi({
            [RoutePath.API_REAUTH_OPTIONS]: {secondFactorRequired: false},
            [RoutePath.API_REAUTH]: null,
        });
        const promptPromise = promptReauthentication({api});
        const rejection = assertRejects(
            promptPromise,
            (error) => error instanceof ReauthError && error.code === ReauthErrorCode.CANCELLED,
        );
        await settle();
        const modal = await waitForModal();
        if (action === 'button') {
            passwordInput(modal).value = 'secret-password-value';
            modal.querySelector('.modal-cancel').click();
        } else if (action === 'escape') {
            document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        } else {
            modal.click();
        }
        await rejection;
        assertFalse(modal.isConnected, `${action} should close the prompt`);
        assertEqual(api.calls.length, 1, 'dismissing must not post re-authentication');
        assertEqual(api.calls[0].url, RoutePath.API_REAUTH_OPTIONS);
    }
}

export async function testSecondFactorCancellationShowsMessageAndRetries() {
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {
            secondFactorRequired: true,
            publicKey: publicKeyOptions(),
        },
        [RoutePath.API_REAUTH]: null,
    });
    let providerCalls = 0;
    const credentialProvider = {
        get() {
            providerCalls++;
            if (providerCalls === 1) {
                return Promise.reject(new DOMException('cancelled', 'NotAllowedError'));
            }
            return Promise.resolve(assertionCredential());
        },
    };
    let mutationCalls = 0;
    const promptPromise = executeWithReauth(async () => {
        mutationCalls++;
        if (mutationCalls === 1) {
            throw new ApiError(428, null);
        }
        return {saved: true};
    }, {api, credentialProvider});
    await settle();
    const modal = await waitForModal();
    await submitPassword(modal, VALID_PASSWORD);

    const message = formMessage(modal);
    assertFalse(message.hidden);
    assertTrue(message.textContent.includes('cancelled'));
    assertFalse(message.textContent.includes(VALID_PASSWORD), 'messages must not leak the password');
    assertFalse(submitButton(modal).disabled, 'cancelled assertions should allow retrying');
    assertEqual(api.calls.filter((call) => call.url === RoutePath.API_REAUTH).length, 0);

    await submitPassword(modal, VALID_PASSWORD);
    assertDeepEqual(await promptPromise, {saved: true});
    assertEqual(providerCalls, 2);
    assertEqual(mutationCalls, 2);
    assertEqual(api.calls.filter((call) => call.url === RoutePath.API_REAUTH).length, 1);
}

export async function testUnsupportedBrowserWhenKeyRequiredShowsMessage() {
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {
            secondFactorRequired: true,
            publicKey: publicKeyOptions(),
        },
        [RoutePath.API_REAUTH]: null,
    });
    const promptPromise = promptReauthentication({
        api,
        credentialProvider: {},
    });
    await settle();
    const modal = await waitForModal();
    await submitPassword(modal, VALID_PASSWORD);

    const message = formMessage(modal);
    assertFalse(message.hidden);
    assertTrue(message.textContent.includes('not supported'));
    assertFalse(message.textContent.includes(VALID_PASSWORD), 'messages must not leak the password');
    assertFalse(submitButton(modal).disabled, 'the form should remain interactive');
    assertEqual(api.calls.filter((call) => call.url === RoutePath.API_REAUTH).length, 0);

    const rejection = assertRejects(
        promptPromise,
        (error) => error instanceof ReauthError && error.code === ReauthErrorCode.CANCELLED,
    );
    modal.querySelector('.modal-cancel').click();
    await rejection;
}

export async function testForbiddenPasswordShowsMessageAndAllowsRetry() {
    let verifyCalls = 0;
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {secondFactorRequired: false},
        [RoutePath.API_REAUTH]: () => {
            verifyCalls++;
            if (verifyCalls === 1) {
                throw new ApiError(403, null);
            }
            return null;
        },
    });
    let mutationCalls = 0;
    const promptPromise = executeWithReauth(async () => {
        mutationCalls++;
        if (mutationCalls === 1) {
            throw new ApiError(428, null);
        }
        return {saved: true};
    }, {api});
    await settle();
    const modal = await waitForModal();
    await submitPassword(modal, 'wrong-password-123');

    const message = formMessage(modal);
    assertFalse(message.hidden);
    assertEqual(message.textContent, 'Incorrect password.');
    assertFalse(message.textContent.includes('wrong-password-123'));
    assertFalse(submitButton(modal).disabled);
    assertEqual(mutationCalls, 1, 'failed re-authentication must not retry the mutation');
    assertTrue(modal.isConnected, 'the prompt should stay open for another attempt');

    await submitPassword(modal, VALID_PASSWORD);
    assertDeepEqual(await promptPromise, {saved: true});
    assertEqual(verifyCalls, 2);
    assertEqual(mutationCalls, 2);
    assertDeepEqual(api.calls[1].body, {password: 'wrong-password-123'});
    assertDeepEqual(api.calls[2].body, {password: VALID_PASSWORD});
}

export async function testSecondFactorForbiddenRefreshesOptionsBeforeRetry() {
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: ({calls}) => {
            const optionsCalls = calls.filter((call) => call.url === RoutePath.API_REAUTH_OPTIONS).length;
            return {
                secondFactorRequired: true,
                publicKey: publicKeyOptions(optionsCalls === 1 ? 'AQIDBA' : 'BQYHCA'),
            };
        },
        [RoutePath.API_REAUTH]: ({calls}) => {
            const verifyCalls = calls.filter((call) => call.url === RoutePath.API_REAUTH).length;
            if (verifyCalls === 1) {
                throw new ApiError(403, null);
            }
            return null;
        },
    });
    const challenges = [];
    const credentialProvider = {
        get(options) {
            challenges.push([...new Uint8Array(options.publicKey.challenge)]);
            return Promise.resolve(assertionCredential());
        },
    };
    let mutationCalls = 0;
    const promptPromise = executeWithReauth(async () => {
        mutationCalls++;
        if (mutationCalls === 1) {
            throw new ApiError(428, null);
        }
        return {saved: true};
    }, {api, credentialProvider});
    await settle();
    const modal = await waitForModal();
    await submitPassword(modal, VALID_PASSWORD);
    assertEqual(formMessage(modal).textContent, 'Incorrect password or security key.');

    await submitPassword(modal, VALID_PASSWORD);
    assertDeepEqual(await promptPromise, {saved: true});
    assertDeepEqual(challenges, [[1, 2, 3, 4], [5, 6, 7, 8]]);
    assertDeepEqual(
        api.calls.map((call) => call.url),
        [
            RoutePath.API_REAUTH_OPTIONS,
            RoutePath.API_REAUTH,
            RoutePath.API_REAUTH_OPTIONS,
            RoutePath.API_REAUTH,
        ],
    );
    assertEqual(mutationCalls, 2);
}

export async function testRateLimitedShowsMessageWithoutRetryingMutation() {
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {secondFactorRequired: false},
        [RoutePath.API_REAUTH]: () => {
            throw new ApiError(429, null);
        },
    });
    let mutationCalls = 0;
    const promptPromise = executeWithReauth(async () => {
        mutationCalls++;
        throw new ApiError(428, null);
    }, {api});
    await settle();
    const modal = await waitForModal();
    await submitPassword(modal, VALID_PASSWORD);

    const message = formMessage(modal);
    assertFalse(message.hidden);
    assertTrue(message.textContent.includes('Too many re-authentication attempts'));
    assertFalse(submitButton(modal).disabled);
    assertEqual(mutationCalls, 1);
    assertTrue(modal.isConnected);

    const rejection = assertRejects(
        promptPromise,
        (error) => error instanceof ReauthError && error.code === ReauthErrorCode.CANCELLED,
    );
    modal.querySelector('.modal-cancel').click();
    await rejection;
}

export async function testOptionsNetworkErrorShowsRetry() {
    let optionsCalls = 0;
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: () => {
            optionsCalls++;
            if (optionsCalls === 1) {
                throw new ApiError(0, null);
            }
            return {secondFactorRequired: false};
        },
        [RoutePath.API_REAUTH]: null,
    });
    const promptPromise = promptReauthentication({api});
    await settle();
    const modal = await waitForModal();
    const message = formMessage(modal);
    assertFalse(message.hidden);
    assertTrue(message.textContent.includes('Could not reach the server'));
    const retry = modal.querySelector('.reauth-retry-options');
    assertFalse(retry.hidden);
    assertTrue(passwordInput(modal).closest('.field').hidden);
    assertTrue(submitButton(modal).hidden);

    retry.click();
    await settle();
    assertTrue(message.hidden);
    assertTrue(retry.hidden);
    assertFalse(passwordInput(modal).closest('.field').hidden);
    assertFalse(submitButton(modal).hidden);
    assertEqual(optionsCalls, 2);

    const rejection = assertRejects(
        promptPromise,
        (error) => error instanceof ReauthError && error.code === ReauthErrorCode.CANCELLED,
    );
    modal.querySelector('.modal-cancel').click();
    await rejection;
}

export async function testVerificationNetworkErrorShowsMessageAndAllowsRetry() {
    let verifyCalls = 0;
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {secondFactorRequired: false},
        [RoutePath.API_REAUTH]: () => {
            verifyCalls++;
            if (verifyCalls === 1) {
                throw new ApiError(0, null);
            }
            return null;
        },
    });
    let mutationCalls = 0;
    const promptPromise = executeWithReauth(async () => {
        mutationCalls++;
        if (mutationCalls === 1) {
            throw new ApiError(428, null);
        }
        return {saved: true};
    }, {api});
    await settle();
    const modal = await waitForModal();
    await submitPassword(modal, VALID_PASSWORD);

    const message = formMessage(modal);
    assertFalse(message.hidden);
    assertTrue(message.textContent.includes('Could not reach the server'));
    assertFalse(submitButton(modal).disabled);
    assertEqual(mutationCalls, 1);

    await submitPassword(modal, VALID_PASSWORD);
    assertDeepEqual(await promptPromise, {saved: true});
    assertEqual(verifyCalls, 2);
    assertEqual(mutationCalls, 2);
}

export async function testSecond428ReturnsErrorWithoutLoop() {
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {secondFactorRequired: false},
        [RoutePath.API_REAUTH]: null,
    });
    let mutationCalls = 0;
    const promptPromise = executeWithReauth(async () => {
        mutationCalls++;
        throw new ApiError(428, null);
    }, {api});
    await settle();
    const modal = await waitForModal();
    const rejection = assertRejects(
        promptPromise,
        (error) => error instanceof ApiError && error.status === 428,
    );
    await submitPassword(modal, VALID_PASSWORD);
    const error = await rejection;

    assertEqual(error.status, 428);
    assertEqual(mutationCalls, 2, 'the mutation retries exactly once');
    assertEqual(
        api.calls.filter((call) => call.url === RoutePath.API_REAUTH_OPTIONS).length,
        1,
        'a second 428 must not reopen the prompt',
    );
    assertEqual(document.querySelector('.modal-backdrop'), null);
}

export async function testAbortClosesPromptAndAbortsRequests() {
    const optionsDeferred = new Promise(() => {});
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: () => optionsDeferred,
    });
    const controller = new AbortController();
    const promptPromise = promptReauthentication({api, signal: controller.signal});
    const rejection = assertRejects(promptPromise, (error) => error instanceof ApiAbortError);
    await settle();
    const modal = await waitForModal();
    controller.abort();

    await rejection;
    assertFalse(modal.isConnected, 'aborting should close the prompt');
    assertEqual(api.calls[0].options.signal.aborted, true, 'the pending options request should abort');
    assertEqual(document.querySelector('.modal-backdrop'), null);
}

export async function testAbortDuringAssertionAbortsProviderAndClosesModal() {
    let providerSignal = null;
    const credentialProvider = {
        get(options) {
            providerSignal = options.signal;
            return new Promise((_resolve, reject) => {
                options.signal.addEventListener('abort', () => {
                    reject(new DOMException('aborted', 'AbortError'));
                }, {once: true});
            });
        },
    };
    const api = createFakeApi({
        [RoutePath.API_REAUTH_OPTIONS]: {
            secondFactorRequired: true,
            publicKey: publicKeyOptions(),
        },
        [RoutePath.API_REAUTH]: null,
    });
    const controller = new AbortController();
    const promptPromise = promptReauthentication({
        api,
        credentialProvider,
        signal: controller.signal,
    });
    await settle();
    const modal = await waitForModal();
    const rejection = assertRejects(promptPromise, (error) => isAbortError(error));
    await submitPassword(modal, VALID_PASSWORD);
    assertTrue(providerSignal !== null, 'the WebAuthn provider should be invoked');
    assertFalse(providerSignal.aborted);

    controller.abort();
    await rejection;
    assertEqual(providerSignal.aborted, true, 'aborting should cancel the WebAuthn request');
    assertFalse(modal.isConnected);
    assertEqual(api.calls.filter((call) => call.url === RoutePath.API_REAUTH).length, 0);
}

export async function testPreAbortedSignalRejectsBeforePromptOrMutation() {
    const controller = new AbortController();
    controller.abort();
    const api = createFakeApi({});
    let mutationCalls = 0;
    const abortError = await assertRejects(
        () => executeWithReauth(async () => {
            mutationCalls++;
        }, {api, signal: controller.signal}),
        (error) => error instanceof ApiAbortError,
    );
    assertTrue(isAbortError(abortError));
    assertEqual(mutationCalls, 0);
    assertEqual(api.calls.length, 0);
    assertEqual(document.querySelector('.modal-backdrop'), null);

    await assertRejects(
        () => promptReauthentication({api, signal: controller.signal}),
        (error) => error instanceof ApiAbortError,
    );
}

export async function testUnauthenticatedSessionRejectsWithoutOpeningPrompt() {
    const api = createFakeApi({});
    const error = await assertRejects(
        () => promptReauthentication({
            api,
            session: {getUser: () => null},
        }),
        (rejection) => rejection instanceof ReauthError
            && rejection.code === ReauthErrorCode.UNAUTHENTICATED,
    );
    assertEqual(error.message, 'Please log in to continue.');
    assertEqual(api.calls.length, 0);
    assertEqual(document.querySelector('.modal-backdrop'), null);
}

export function testReauthStylesUseThemeVariablesAndRespectHidden(fixture) {
    const rules = [];
    for (const sheet of document.styleSheets) {
        if (!(sheet.href ?? '').endsWith('/public/css/main.css')) {
            continue;
        }
        for (const rule of sheet.cssRules) {
            if (rule instanceof CSSStyleRule) {
                rules.push({
                    selector: rule.selectorText.replace(/\s+/g, ' '),
                    text: rule.cssText.replace(/\s+/g, '').toLowerCase(),
                });
            }
        }
    }
    const findRule = (selectorPart, textPart = '') => rules.find(
        (rule) => rule.selector.includes(selectorPart) && rule.text.includes(textPart),
    );
    const panelRule = findRule('.reauth-panel', 'display:flex');
    assertTrue(panelRule !== undefined, 'the re-auth panel should stack its contents');
    assertTrue(panelRule.text.includes('gap:var(--space-3)'));
    assertTrue(findRule('.reauth-intro', 'color:var(--color-muted)') !== undefined,
        're-auth helper text should use the theme muted color');
    assertTrue(findRule('.reauth-form [hidden]', 'display:none') !== undefined,
        'hidden re-auth fields and buttons must not be displayed');
    assertTrue(findRule('.modal-actions.reauth-actions', 'margin-top:var(--space-2)') !== undefined,
        're-auth actions should use compact modal spacing');

    const panel = document.createElement('div');
    panel.className = 'reauth-panel';
    const form = document.createElement('form');
    form.className = 'reauth-form';
    const field = document.createElement('div');
    field.className = 'field reauth-field';
    field.hidden = true;
    const status = document.createElement('p');
    status.className = 'reauth-status';
    status.hidden = true;
    form.append(field);
    panel.append(form, status);
    fixture.append(panel);
    try {
        assertEqual(getComputedStyle(panel).display, 'flex');
        assertEqual(getComputedStyle(field).display, 'none');
        assertEqual(getComputedStyle(status).display, 'none');
    } finally {
        panel.remove();
    }
}
