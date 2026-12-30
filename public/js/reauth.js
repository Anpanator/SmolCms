/**
 * Shared step-up re-authentication prompt and mutation retry helper.
 *
 * Importing this module has no side effects. Callers that perform a sensitive
 * mutation wrap it with executeWithReauth(); a 428 response opens the modal
 * prompt once, verifies the password (and a WebAuthn assertion when required),
 * and retries the mutation once. Re-authentication failures stay inside the
 * prompt with a user-safe message; cancelling rejects with ReauthError and
 * aborting the supplied signal rejects with ApiAbortError.
 */
import {ApiAbortError, defaultApi, isAbortError} from './api.js';
import {el} from './dom.js';
import {
    clearMessage,
    createField,
    createMessageBox,
    setFieldErrors,
    showMessage,
} from './forms.js';
import {createModal} from './modal.js';
import {RoutePath} from './routes.js';
import {validatePassword} from './validation.js';
import {
    WebAuthnError,
    WebAuthnErrorCode,
    defaultCredentialProvider,
    getWebAuthnAssertion,
} from './webauthn.js';

const CANCEL_MESSAGE = 'Re-authentication was cancelled.';
const UNAUTHENTICATED_MESSAGE = 'Please log in to continue.';
const NETWORK_MESSAGE = 'Could not reach the server. Please check your connection and try again.';
const RATE_LIMIT_MESSAGE = 'Too many re-authentication attempts. Please wait and try again.';

export const ReauthErrorCode = Object.freeze({
    CANCELLED: 'cancelled',
    UNAUTHENTICATED: 'unauthenticated',
});

/** User-safe re-authentication failure with a stable machine-readable code. */
export class ReauthError extends Error {
    /**
     * @param {string} code One of ReauthErrorCode.
     * @param {string} message User-safe description.
     */
    constructor(code, message) {
        super(message);
        this.name = 'ReauthError';
        this.code = code;
    }
}

let nextReauthTitleId = 1;

function requireAuthenticatedSession(session) {
    if (session === null || session === undefined || typeof session.getUser !== 'function') {
        return;
    }
    if (session.getUser() === null || session.getUser() === undefined) {
        throw new ReauthError(ReauthErrorCode.UNAUTHENTICATED, UNAUTHENTICATED_MESSAGE);
    }
}

function isPreconditionRequired(error) {
    return error?.status === 428;
}

function messageForOptionsError(error) {
    switch (error?.status) {
        case 401:
            return UNAUTHENTICATED_MESSAGE;
        case 403:
            return 'Re-authentication is not available for this session.';
        case 429:
            return RATE_LIMIT_MESSAGE;
        case 0:
            return NETWORK_MESSAGE;
        default:
            return 'Could not start re-authentication. Please try again.';
    }
}

function messageForVerificationError(error, secondFactorRequired) {
    switch (error?.status) {
        case 400:
            return 'Please check your password and try again.';
        case 401:
            return UNAUTHENTICATED_MESSAGE;
        case 403:
            return secondFactorRequired
                ? 'Incorrect password or security key.'
                : 'Incorrect password.';
        case 429:
            return RATE_LIMIT_MESSAGE;
        case 0:
            return NETWORK_MESSAGE;
        default:
            return 'Could not complete re-authentication. Please try again.';
    }
}

function messageForWebAuthnError(error) {
    if (!(error instanceof WebAuthnError)) {
        return 'Security key verification failed. Please try again.';
    }
    switch (error.code) {
        case WebAuthnErrorCode.CANCELLED:
            return 'Security key verification was cancelled. Try again.';
        case WebAuthnErrorCode.UNSUPPORTED:
            return 'Security key verification is not supported in this browser.';
        default:
            return 'Security key verification failed. Please try again.';
    }
}

function validOptionsPayload(data) {
    if (data === null || typeof data !== 'object' || typeof data.secondFactorRequired !== 'boolean') {
        return false;
    }
    return !data.secondFactorRequired
        || (data.publicKey !== null && typeof data.publicKey === 'object' && !Array.isArray(data.publicKey));
}

/**
 * Runs a sensitive mutation and retries it once after a 428 response once
 * re-authentication succeeds.
 *
 * The mutation is a zero-argument function returning a promise. A non-428
 * rejection propagates unchanged. When the first call rejects with status 428,
 * the prompt runs; user cancellation rejects with ReauthError, signal abort
 * rejects with ApiAbortError, and a second 428 is returned to the caller
 * unchanged without looping.
 *
 * @param {() => Promise<*>} mutation
 * @param {{
 *   api?: *,
 *   session?: *,
 *   credentialProvider?: *,
 *   signal?: AbortSignal|null,
 * }} [options]
 * @returns {Promise<*>}
 */
export async function executeWithReauth(mutation, {
    api = defaultApi,
    session = null,
    credentialProvider = defaultCredentialProvider,
    signal = null,
} = {}) {
    if (typeof mutation !== 'function') {
        throw new TypeError('executeWithReauth requires a mutation function.');
    }
    if (signal?.aborted) {
        throw new ApiAbortError();
    }

    try {
        return await mutation();
    } catch (error) {
        if (!isPreconditionRequired(error)) {
            throw error;
        }
    }

    if (signal?.aborted) {
        throw new ApiAbortError();
    }
    await promptReauthentication({api, session, credentialProvider, signal});
    if (signal?.aborted) {
        throw new ApiAbortError();
    }
    return mutation();
}

/**
 * Opens the shared re-authentication modal and resolves true after
 * POST /api/reauth succeeds. The modal first loads POST /api/reauth/options;
 * when secondFactorRequired is true, submitting asks for a WebAuthn assertion
 * through public/js/webauthn.js before posting the password and credential.
 *
 * @param {{
 *   api?: *,
 *   session?: *,
 *   credentialProvider?: *,
 *   signal?: AbortSignal|null,
 * }} [options]
 * @returns {Promise<true>}
 */
export async function promptReauthentication({
    api = defaultApi,
    session = null,
    credentialProvider = defaultCredentialProvider,
    signal = null,
} = {}) {
    requireAuthenticatedSession(session);
    if (signal?.aborted) {
        throw new ApiAbortError();
    }

    return new Promise((resolve, reject) => {
        const titleId = `reauth-title-${nextReauthTitleId++}`;
        const controller = new AbortController();
        let settled = false;
        let pending = false;
        let secondFactorRequired = false;
        let assertionOptions = null;
        let optionsLoaded = false;
        let optionsStale = false;
        let abortListener = null;

        const intro = el('p', {
            className: 'modal-message reauth-intro',
            children: 'Confirm your password to continue.',
        });
        const status = el('p', {
            className: 'reauth-status',
            attributes: {role: 'status'},
            children: 'Checking re-authentication options…',
        });
        const message = createMessageBox();
        const passwordField = createField({
            label: 'Password',
            name: 'password',
            type: 'password',
            className: 'field reauth-field',
        });
        passwordField.input.setAttribute('autocomplete', 'current-password');
        passwordField.wrapper.hidden = true;
        const cancelButton = el('button', {
            className: 'button modal-cancel',
            attributes: {type: 'button'},
            children: 'Cancel',
        });
        const retryOptionsButton = el('button', {
            className: 'button reauth-retry-options',
            attributes: {type: 'button', hidden: 'hidden'},
            children: 'Try again',
        });
        const submitButton = el('button', {
            className: 'button button--primary reauth-submit',
            attributes: {type: 'submit', hidden: 'hidden'},
            children: 'Verify password',
        });
        const form = el('form', {
            className: 'reauth-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                passwordField.wrapper,
                message,
                el('div', {
                    className: 'modal-actions reauth-actions',
                    children: [cancelButton, retryOptionsButton, submitButton],
                }),
            ],
        });
        const content = el('div', {
            className: 'reauth-panel',
            children: [
                el('h2', {
                    className: 'modal-title',
                    attributes: {id: titleId},
                    children: 'Re-authenticate',
                }),
                intro,
                status,
                form,
            ],
        });
        const modal = createModal({content, labelledBy: titleId});
        const passwordInput = passwordField.input;

        function cleanup() {
            if (signal !== null && abortListener !== null) {
                signal.removeEventListener('abort', abortListener);
                abortListener = null;
            }
            passwordInput.value = '';
        }

        function finishSuccess() {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            modal.close();
            resolve(true);
        }

        function finishError(error) {
            if (settled) {
                return;
            }
            settled = true;
            controller.abort();
            cleanup();
            modal.close();
            reject(error);
        }

        function cancelPrompt() {
            finishError(new ReauthError(ReauthErrorCode.CANCELLED, CANCEL_MESSAGE));
        }

        function handleExternalAbort() {
            finishError(new ApiAbortError());
        }

        function setPending(nextPending) {
            pending = nextPending;
            submitButton.disabled = nextPending;
            passwordInput.disabled = nextPending;
            form.setAttribute('aria-busy', nextPending ? 'true' : 'false');
        }

        function setOptionsLoading() {
            status.hidden = false;
            status.textContent = 'Checking re-authentication options…';
            passwordField.wrapper.hidden = true;
            submitButton.hidden = true;
            retryOptionsButton.hidden = true;
        }

        function applyOptions(data) {
            secondFactorRequired = data.secondFactorRequired;
            assertionOptions = secondFactorRequired ? data.publicKey : null;
            optionsLoaded = true;
            optionsStale = false;
            intro.textContent = secondFactorRequired
                ? 'Confirm your password and use your registered security key to continue.'
                : 'Confirm your password to continue.';
            submitButton.textContent = secondFactorRequired ? 'Use security key' : 'Verify password';
        }

        function showOptionsReady() {
            status.hidden = true;
            clearMessage(message);
            passwordField.wrapper.hidden = false;
            retryOptionsButton.hidden = true;
            submitButton.hidden = false;
            passwordInput.focus();
        }

        function showOptionsFailure(error) {
            optionsLoaded = false;
            status.hidden = true;
            passwordField.wrapper.hidden = true;
            submitButton.hidden = true;
            retryOptionsButton.hidden = false;
            showMessage(message, messageForOptionsError(error));
            retryOptionsButton.focus();
        }

        async function fetchOptions() {
            const data = await api.postJson(RoutePath.API_REAUTH_OPTIONS, {}, {signal: controller.signal});
            if (!validOptionsPayload(data)) {
                throw new Error('Invalid re-authentication options.');
            }
            return data;
        }

        async function loadOptions() {
            if (settled) {
                return;
            }
            setOptionsLoading();
            clearMessage(message);
            clearPasswordError();
            try {
                const data = await fetchOptions();
                if (settled || controller.signal.aborted) {
                    return;
                }
                applyOptions(data);
                showOptionsReady();
            } catch (error) {
                if (settled || controller.signal.aborted || isAbortError(error)) {
                    return;
                }
                showOptionsFailure(error);
            }
        }

        function clearPasswordError() {
            setFieldErrors({password: passwordField}, {password: null});
        }

        async function handleSubmit(event) {
            event.preventDefault();
            if (pending || settled || !optionsLoaded) {
                return;
            }
            clearMessage(message);
            clearPasswordError();
            const password = passwordInput.value;
            const validationError = validatePassword(password);
            if (validationError !== null) {
                setFieldErrors({password: passwordField}, {password: validationError});
                passwordInput.focus();
                return;
            }

            setPending(true);
            try {
                if (optionsStale) {
                    try {
                        const data = await fetchOptions();
                        if (settled || controller.signal.aborted) {
                            return;
                        }
                        applyOptions(data);
                    } catch (error) {
                        if (settled || controller.signal.aborted || isAbortError(error)) {
                            return;
                        }
                        showMessage(message, messageForOptionsError(error));
                        return;
                    }
                }

                let payload = {password};
                if (secondFactorRequired) {
                    let credential;
                    try {
                        credential = await getWebAuthnAssertion(assertionOptions, {
                            provider: credentialProvider,
                            signal: controller.signal,
                        });
                    } catch (error) {
                        if (settled || controller.signal.aborted || isAbortError(error)) {
                            return;
                        }
                        showMessage(message, messageForWebAuthnError(error));
                        return;
                    }
                    if (settled || controller.signal.aborted) {
                        return;
                    }
                    payload = {password, credential};
                }

                await api.postJson(RoutePath.API_REAUTH, payload, {signal: controller.signal});
                if (settled || controller.signal.aborted) {
                    return;
                }
                finishSuccess();
            } catch (error) {
                if (settled || controller.signal.aborted || isAbortError(error)) {
                    return;
                }
                if (secondFactorRequired) {
                    optionsStale = true;
                }
                showMessage(message, messageForVerificationError(error, secondFactorRequired));
            } finally {
                if (!settled) {
                    setPending(false);
                }
            }
        }

        const modalCloseListener = () => {
            if (!settled) {
                cancelPrompt();
            }
        };
        modal.element.addEventListener('modalclose', modalCloseListener);
        cancelButton.addEventListener('click', cancelPrompt);
        retryOptionsButton.addEventListener('click', () => {
            void loadOptions();
        });
        form.addEventListener('submit', (event) => {
            void handleSubmit(event);
        });

        if (signal !== null) {
            abortListener = handleExternalAbort;
            signal.addEventListener('abort', abortListener, {once: true});
        }

        passwordInput.focus();
        void loadOptions();
    });
}
