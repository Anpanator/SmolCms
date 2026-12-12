/**
 * Login view: validates credentials client-side, POSTs JSON to the login
 * endpoint, refreshes the session and navigates home on success.
 * Importing this module has no side effects.
 */
import { postJson } from '../api.js';
import { el } from '../dom.js';
import { clearMessage, createField, createMessageBox, messageForStatus, setFieldErrors, showMessage } from '../forms.js';
import { RoutePath } from '../routes.js';
import { validateLoginName, validatePassword } from '../validation.js';

const INVALID_CREDENTIALS_MESSAGE = 'Incorrect login name or password.';

export function createLoginView({
    session,
    navigate,
    query = new URLSearchParams(window.location.search),
    signal = null,
}) {
    const noticeText = query.get('registered');
    const notice = noticeText
        ? el('p', { className: 'notice notice--success', children: 'Registration successful. Please log in.' })
        : null;

    const fields = {
        loginName: createField({ label: 'Login name', name: 'loginName' }),
        password: createField({ label: 'Password', name: 'password', type: 'password' }),
    };
    const message = createMessageBox();
    const submit = el('button', { className: 'button button--primary', attributes: { type: 'submit' }, children: 'Log in' });

    const form = el('form', {
        className: 'form',
        attributes: { action: RoutePath.LOGIN_POST, method: 'post', novalidate: 'novalidate' },
        children: [
            fields.loginName.wrapper,
            fields.password.wrapper,
            message,
            submit,
        ],
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        clearMessage(message);
        const errors = {
            loginName: validateLoginName(fields.loginName.input.value),
            password: validatePassword(fields.password.input.value),
        };
        setFieldErrors(fields, errors);
        if (Object.values(errors).some(Boolean)) {
            return;
        }

        try {
            await postJson(RoutePath.LOGIN_POST, {
                loginName: fields.loginName.input.value.trim(),
                password: fields.password.input.value,
            });
            if (signal?.aborted) {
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
            showMessage(message, error?.status === 401
                ? INVALID_CREDENTIALS_MESSAGE
                : messageForStatus(error?.status ?? 0));
        }
    });

    return el('section', {
        className: 'page auth-page',
        children: [
            el('h1', { className: 'page-title', children: 'Log in' }),
            notice,
            form,
        ],
    });
}
