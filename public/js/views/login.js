/**
 * Login view: validates credentials client-side, POSTs JSON to the login
 * endpoint, handles an optional WebAuthn second-factor step, refreshes the
 * session and navigates home on success. Importing this module has no side
 * effects.
 */
import { postJson } from '../api.js';
import { el } from '../dom.js';
import { clearMessage, createField, createMessageBox, messageForStatus, setFieldErrors, showMessage } from '../forms.js';
import { RoutePath } from '../routes.js';
import { validateLoginName, validatePassword } from '../validation.js';
import {
    WebAuthnError,
    WebAuthnErrorCode,
    defaultCredentialProvider,
    getWebAuthnAssertion,
    getWebAuthnSupport,
} from '../webauthn.js';

const INVALID_CREDENTIALS_MESSAGE = 'Incorrect login name or password.';
const SECURITY_KEY_FAILED_MESSAGE = 'Security key verification failed. Please try again.';
const SECURITY_KEY_CANCELLED_MESSAGE = 'Security key request was cancelled. Try again or go back to password.';
const SECURITY_KEY_UNSUPPORTED_MESSAGE = 'Security keys are not supported in this browser. Use your password instead.';
const LOGIN_EXPIRED_MESSAGE = 'Your login attempt has expired. Please go back and enter your password again.';

function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function twoFactorPublicKey(data) {
    if (!isObject(data) || data.twoFactorRequired !== true || !isObject(data.publicKey)) {
        return null;
    }
    return data.publicKey;
}

function credentialProviderAvailable(provider) {
    if (provider === defaultCredentialProvider) {
        const support = getWebAuthnSupport();
        return support.hasPublicKeyCredential && support.hasGet;
    }
    return provider !== null
        && (typeof provider === 'object' || typeof provider === 'function')
        && typeof provider.get === 'function';
}

function messageForPasswordLoginError(error) {
    if (error?.status === 401) {
        return INVALID_CREDENTIALS_MESSAGE;
    }
    return messageForStatus(error?.status ?? 0);
}

function messageForVerificationError(error, phase) {
    const status = error?.status ?? 0;
    if (status === 401) {
        return phase === 'options' ? LOGIN_EXPIRED_MESSAGE : SECURITY_KEY_FAILED_MESSAGE;
    }
    return messageForStatus(status);
}

function messageForWebAuthnError(error) {
    if (!(error instanceof WebAuthnError)) {
        return SECURITY_KEY_FAILED_MESSAGE;
    }
    switch (error.code) {
        case WebAuthnErrorCode.CANCELLED:
            return SECURITY_KEY_CANCELLED_MESSAGE;
        case WebAuthnErrorCode.UNSUPPORTED:
            return SECURITY_KEY_UNSUPPORTED_MESSAGE;
        default:
            return SECURITY_KEY_FAILED_MESSAGE;
    }
}

export function createLoginView({
    session,
    navigate,
    query = new URLSearchParams(window.location.search),
    signal = null,
    credentialProvider = defaultCredentialProvider,
}) {
    const noticeText = query.get('registered');
    const notice = noticeText
        ? el('p', { className: 'notice notice--success', children: 'Registration successful. Please log in.' })
        : null;

    const fields = {
        loginName: createField({ label: 'Login name', name: 'loginName' }),
        password: createField({ label: 'Password', name: 'password', type: 'password' }),
    };
    const passwordMessage = createMessageBox();
    const submit = el('button', { className: 'button button--primary', attributes: { type: 'submit' }, children: 'Log in' });

    const passwordForm = el('form', {
        className: 'form login-password-form',
        attributes: { action: RoutePath.LOGIN_POST, method: 'post', novalidate: 'novalidate' },
        children: [
            fields.loginName.wrapper,
            fields.password.wrapper,
            passwordMessage,
            submit,
        ],
    });

    const secondFactorMessage = createMessageBox();
    const useSecurityKey = el('button', {
        className: 'button button--primary login-use-security-key',
        attributes: { type: 'button' },
        children: 'Use security key',
    });
    const backToPassword = el('button', {
        className: 'button login-back-to-password',
        attributes: { type: 'button' },
        children: 'Back to password',
    });
    const secondFactor = el('section', {
        className: 'login-second-factor',
        attributes: { 'aria-label': 'Two-factor authentication' },
        children: [
            el('h2', { className: 'login-second-factor-title', children: 'Two-factor authentication' }),
            el('p', {
                className: 'login-second-factor-text',
                children: 'Use your registered security key to finish logging in.',
            }),
            secondFactorMessage,
            el('div', {
                className: 'login-second-factor-actions',
                children: [useSecurityKey, backToPassword],
            }),
        ],
    });
    secondFactor.hidden = true;

    let pending = false;
    let securityKeySupported = credentialProviderAvailable(credentialProvider);
    let publicKeyOptions = null;
    let optionsStale = false;

    function setPending(nextPending) {
        pending = nextPending;
        submit.disabled = nextPending;
        fields.loginName.input.disabled = nextPending;
        fields.password.input.disabled = nextPending;
        useSecurityKey.disabled = nextPending || !securityKeySupported;
        backToPassword.disabled = nextPending;
        passwordForm.setAttribute('aria-busy', nextPending ? 'true' : 'false');
        secondFactor.setAttribute('aria-busy', nextPending ? 'true' : 'false');
    }

    function showSecondFactor(publicKey) {
        publicKeyOptions = publicKey;
        optionsStale = false;
        securityKeySupported = credentialProviderAvailable(credentialProvider);
        clearMessage(passwordMessage);
        clearMessage(secondFactorMessage);
        setFieldErrors(fields, { loginName: null, password: null });
        fields.password.input.value = '';
        passwordForm.hidden = true;
        secondFactor.hidden = false;
        if (!securityKeySupported) {
            showMessage(secondFactorMessage, SECURITY_KEY_UNSUPPORTED_MESSAGE);
        }
        setPending(false);
        if (securityKeySupported) {
            useSecurityKey.focus();
        } else {
            backToPassword.focus();
        }
    }

    function returnToPassword() {
        if (pending || signal?.aborted) {
            return;
        }
        publicKeyOptions = null;
        optionsStale = false;
        clearMessage(secondFactorMessage);
        clearMessage(passwordMessage);
        setFieldErrors(fields, { loginName: null, password: null });
        fields.password.input.value = '';
        secondFactor.hidden = true;
        passwordForm.hidden = false;
        setPending(false);
        fields.password.input.focus();
    }

    async function handlePasswordSubmit(event) {
        event.preventDefault();
        if (pending || signal?.aborted) {
            return;
        }
        clearMessage(passwordMessage);
        const errors = {
            loginName: validateLoginName(fields.loginName.input.value),
            password: validatePassword(fields.password.input.value),
        };
        setFieldErrors(fields, errors);
        if (Object.values(errors).some(Boolean)) {
            return;
        }

        setPending(true);
        try {
            const response = await postJson(RoutePath.LOGIN_POST, {
                loginName: fields.loginName.input.value.trim(),
                password: fields.password.input.value,
            });
            if (signal?.aborted) {
                return;
            }
            if (isObject(response) && response.twoFactorRequired === true) {
                const publicKey = twoFactorPublicKey(response);
                if (publicKey === null) {
                    showMessage(passwordMessage, messageForStatus(0));
                    return;
                }
                showSecondFactor(publicKey);
                return;
            }
            await session.refresh();
            if (signal?.aborted) {
                return;
            }
            navigate(RoutePath.START_PAGE);
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showMessage(passwordMessage, messageForPasswordLoginError(error));
        } finally {
            if (!signal?.aborted) {
                setPending(false);
            }
        }
    }

    async function handleUseSecurityKey() {
        if (pending || !securityKeySupported || signal?.aborted) {
            return;
        }
        clearMessage(secondFactorMessage);
        setPending(true);
        let phase = optionsStale || publicKeyOptions === null ? 'options' : 'assertion';
        try {
            if (phase === 'options') {
                const optionsResponse = await postJson(RoutePath.API_LOGIN_WEBAUTHN_OPTIONS, {});
                if (signal?.aborted) {
                    return;
                }
                const freshPublicKey = twoFactorPublicKey(optionsResponse);
                if (freshPublicKey === null) {
                    throw new Error('Invalid WebAuthn login options.');
                }
                publicKeyOptions = freshPublicKey;
                optionsStale = false;
                phase = 'assertion';
            }

            let assertion;
            try {
                assertion = await getWebAuthnAssertion(publicKeyOptions, {
                    provider: credentialProvider,
                    signal,
                });
            } catch (error) {
                if (signal?.aborted) {
                    return;
                }
                if (error instanceof WebAuthnError && error.code === WebAuthnErrorCode.UNSUPPORTED) {
                    securityKeySupported = false;
                }
                showMessage(secondFactorMessage, messageForWebAuthnError(error));
                return;
            }
            if (signal?.aborted) {
                return;
            }

            optionsStale = true;
            phase = 'assertion';
            await postJson(RoutePath.API_LOGIN_WEBAUTHN, assertion);
            if (signal?.aborted) {
                return;
            }
            phase = 'refresh';
            await session.refresh();
            if (signal?.aborted) {
                return;
            }
            navigate(RoutePath.START_PAGE);
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showMessage(secondFactorMessage, messageForVerificationError(error, phase));
        } finally {
            if (!signal?.aborted) {
                setPending(false);
            }
        }
    }

    passwordForm.addEventListener('submit', (event) => {
        void handlePasswordSubmit(event);
    });
    useSecurityKey.addEventListener('click', () => {
        void handleUseSecurityKey();
    });
    backToPassword.addEventListener('click', () => {
        returnToPassword();
    });

    return el('section', {
        className: 'page auth-page',
        children: [
            el('h1', { className: 'page-title', children: 'Log in' }),
            notice,
            passwordForm,
            secondFactor,
        ],
    });
}
