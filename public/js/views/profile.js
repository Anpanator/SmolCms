/**
 * Settings view: prefills the current display name from the session, POSTs
 * profile changes to the settings endpoint, and offers session-only password,
 * API key, WebAuthn, and share-link management. The global session handler owns
 * the 401 redirect. Importing this module has no side effects.
 */
import {get, isAbortError, postJson, request} from '../api.js';
import {el} from '../dom.js';
import {createConfirmDialog} from '../modal.js';
import {AccessLevel, hasAccessLevel} from '../accessLevel.js';
import {
    clearMessage,
    createField,
    createMessageBox,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {
    absoluteShareLinkUrl,
    copyToClipboard,
    deleteShareLink,
    fetchShareLinks,
    formatShareLinkTimestamp,
    shareLinkTargetLabel,
} from '../shareLinks.js';
import {executeWithReauth, ReauthError} from '../reauth.js';
import {projectApiPath, RoutePath} from '../routes.js';
import {attachTagSuggestions} from '../search.js';
import {
    LIMITS,
    normalizeBlacklistedTags,
    validateBlacklistedTags,
    validateDisplayName,
    validatePassword,
    validatePasswordMatch,
    validateWebAuthnCredentialName,
} from '../validation.js';
import {
    WebAuthnError,
    WebAuthnErrorCode,
    createWebAuthnCredential,
    defaultCredentialProvider,
} from '../webauthn.js';

const API_KEY_STATE_UNKNOWN = 'unknown';
const API_KEY_STATE_NONE = 'none';
const API_KEY_STATE_PRESENT = 'present';
const SHARE_LINK_COLUMNS = ['Name', 'Target', 'Created', 'Validity', 'Last used', 'Use count', 'Actions'];
const WEBAUTHN_COLUMNS = ['Name', 'Created', 'Last used', 'Actions'];
let nextShareLinksTitleId = 1;
let nextWebAuthnTitleId = 1;
let nextPasswordTitleId = 1;
let nextBlacklistedTagsTitleId = 1;

export function createProfileView({
    session,
    signal = null,
    credentialProvider = defaultCredentialProvider,
    onCleanup = () => {},
}) {
    const user = session.getUser();
    const fields = {
        displayName: createField({
            label: 'Display name',
            name: 'displayName',
            value: user?.displayName ?? '',
        }),
    };
    const message = createMessageBox();
    const submit = el('button', {className: 'button button--primary', attributes: {type: 'submit'}, children: 'Save'});
    const passwordSection = user
        ? createPasswordSection({session, signal, credentialProvider})
        : null;
    const blacklistedTagsSection = user
        ? createBlacklistedTagsSection({signal})
        : null;
    const shareLinksSection = user ? createShareLinksSection({signal}) : null;
    const webauthnSection = user
        ? createWebAuthnSection({session, signal, credentialProvider})
        : null;
    const apiKeySection = hasAccessLevel(user, AccessLevel.WIZARD)
        ? createApiKeySection({session, signal, credentialProvider})
        : null;

    const form = el('form', {
        className: 'form',
        attributes: {action: RoutePath.SETTINGS_POST, method: 'post', novalidate: 'novalidate'},
        children: [fields.displayName.wrapper, message, submit],
    });

    const profileColumnChildren = [form];
    if (passwordSection !== null) {
        profileColumnChildren.push(passwordSection.element);
    }
    if (blacklistedTagsSection !== null) {
        profileColumnChildren.push(blacklistedTagsSection.element);
        onCleanup(() => blacklistedTagsSection.destroy());
    }
    const columns = [
        el('div', {
            className: 'profile-column profile-column--profile',
            children: profileColumnChildren,
        }),
    ];
    const authenticationSections = [];
    if (apiKeySection !== null) {
        authenticationSections.push(apiKeySection.element);
    }
    if (webauthnSection !== null) {
        authenticationSections.push(webauthnSection.element);
    }
    if (authenticationSections.length > 0) {
        columns.push(el('div', {
            className: 'profile-column profile-column--authentication',
            children: authenticationSections,
        }));
    }
    if (shareLinksSection !== null) {
        columns.push(el('div', {
            className: 'profile-column profile-column--share-links',
            children: [shareLinksSection.element],
        }));
    }

    const children = [];
    if (!user) {
        children.push(el('p', {
            className: 'notice notice--warning',
            children: [
                'You are not logged in. ',
                el('a', {className: 'notice-link', attributes: {href: RoutePath.LOGIN}, children: 'Log in'}),
                ' to view your profile.',
            ],
        }));
    }
    children.push(el('div', {
        className: columns.length === 1 ? 'profile-layout profile-layout--single' : 'profile-layout',
        children: columns,
    }));

    let profileLoadPromise = null;
    let profileDataFailed = false;
    let savePending = false;

    function loadProfileData() {
        if (profileLoadPromise !== null) {
            return profileLoadPromise;
        }
        profileLoadPromise = get(RoutePath.API_PROFILE, {signal})
            .then((data) => {
                if (signal?.aborted) {
                    return;
                }
                profileDataFailed = false;
                blacklistedTagsSection?.setTags(data?.blacklistedTags);
                if (apiKeySection !== null) {
                    if (typeof data?.hasApiKey === 'boolean') {
                        apiKeySection.setHasApiKey(data.hasApiKey, true);
                    } else {
                        profileDataFailed = true;
                        apiKeySection.setApiKeyUnavailable();
                    }
                }
            })
            .catch(() => {
                if (signal?.aborted) {
                    return;
                }
                profileDataFailed = true;
                apiKeySection?.setApiKeyUnavailable();
                blacklistedTagsSection?.setLoadFailed();
            })
            .finally(() => {
                profileLoadPromise = null;
            });
        return profileLoadPromise;
    }

    if (user !== null) {
        loadProfileData();
        shareLinksSection.load();
        webauthnSection.load();
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (savePending) {
            return;
        }
        clearMessage(message);
        const displayName = fields.displayName.input.value.trim();
        const errors = {displayName: validateDisplayName(displayName)};
        setFieldErrors(fields, errors);
        if (Object.values(errors).some(Boolean)) {
            return;
        }

        savePending = true;
        submit.disabled = true;
        const reloadProfile = profileDataFailed || apiKeySection?.isApiKeyUnavailable() === true;
        if (reloadProfile) {
            apiKeySection?.beginApiKeyRetry();
        }
        const reloadPromise = reloadProfile ? loadProfileData() : Promise.resolve();
        try {
            const [data] = await Promise.all([postJson(RoutePath.SETTINGS_POST, {displayName}), reloadPromise]);
            if (signal?.aborted) {
                return;
            }
            session.setUser(data?.user ?? user);
            showMessage(message, 'Display name updated.', 'success');
        } catch (error) {
            await reloadPromise;
            if (signal?.aborted) {
                return;
            }
            showMessage(message, messageForStatus(error?.status ?? 0));
        } finally {
            savePending = false;
            if (!signal?.aborted) {
                submit.disabled = false;
            }
        }
    });

    return el('section', {className: 'page profile-page', children});
}

function createPasswordSection({session, signal, credentialProvider}) {
    const titleId = `profile-password-title-${nextPasswordTitleId++}`;
    const message = createMessageBox();
    message.classList.add('profile-password-message');
    message.dataset.passwordFeedback = 'action';
    const fields = {
        newPassword: createField({label: 'New password', name: 'newPassword', type: 'password'}),
        newPasswordRepeat: createField({label: 'Repeat new password', name: 'newPasswordRepeat', type: 'password'}),
    };
    fields.newPassword.input.setAttribute('autocomplete', 'new-password');
    fields.newPasswordRepeat.input.setAttribute('autocomplete', 'new-password');
    const submit = el('button', {
        className: 'button button--primary profile-password-submit',
        attributes: {type: 'submit'},
        children: 'Change password',
    });
    const form = el('form', {
        className: 'profile-password-form',
        attributes: {
            action: RoutePath.API_PROFILE_PASSWORD,
            method: 'post',
            novalidate: 'novalidate',
        },
        children: [
            fields.newPassword.wrapper,
            fields.newPasswordRepeat.wrapper,
            message,
            submit,
        ],
    });
    const element = el('section', {
        className: 'profile-password',
        attributes: {'aria-labelledby': titleId},
        children: [
            el('h2', {
                className: 'profile-password-title',
                attributes: {id: titleId},
                children: 'Change password',
            }),
            form,
        ],
    });

    let pending = false;

    function setPending(nextPending) {
        pending = nextPending;
        fields.newPassword.input.disabled = nextPending;
        fields.newPasswordRepeat.input.disabled = nextPending;
        submit.disabled = nextPending;
        form.setAttribute('aria-busy', nextPending ? 'true' : 'false');
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (pending) {
            return;
        }
        clearMessage(message);
        const newPassword = fields.newPassword.input.value;
        const newPasswordRepeat = fields.newPasswordRepeat.input.value;
        const errors = {
            newPassword: validatePassword(newPassword),
            newPasswordRepeat: validatePasswordMatch(newPassword, newPasswordRepeat),
        };
        setFieldErrors(fields, errors);
        if (Object.values(errors).some(Boolean)) {
            return;
        }

        setPending(true);
        try {
            await executeWithReauth(
                () => postJson(RoutePath.API_PROFILE_PASSWORD, {newPassword, newPasswordRepeat}),
                {session, credentialProvider, signal},
            );
            if (signal?.aborted) {
                return;
            }
            fields.newPassword.input.value = '';
            fields.newPasswordRepeat.input.value = '';
            setFieldErrors(fields, {newPassword: null, newPasswordRepeat: null});
            showMessage(message, 'Password changed.', 'success');
        } catch (error) {
            if (signal?.aborted || isAbortError(error)) {
                return;
            }
            if (error instanceof ReauthError) {
                showMessage(message, error.message);
                return;
            }
            showMessage(message, messageForStatus(error?.status ?? 0));
        } finally {
            pending = false;
            if (signal?.aborted !== true) {
                setPending(false);
            }
        }
    });

    return {element};
}

function createBlacklistedTagsSection({signal}) {
    const titleId = `profile-blacklisted-tags-title-${nextBlacklistedTagsTitleId++}`;
    const message = createMessageBox();
    message.dataset.blacklistedTagsFeedback = 'action';
    const field = createField({label: 'Blacklisted tags', name: 'blacklistedTags'});
    field.input.setAttribute('autocomplete', 'off');
    field.input.setAttribute('placeholder', 'Add tags');
    field.input.setAttribute('role', 'combobox');
    field.input.setAttribute('aria-autocomplete', 'list');
    field.input.setAttribute('aria-expanded', 'false');
    const suggestions = el('ul', {
        className: 'search-suggestions profile-blacklisted-tags-suggestions',
        attributes: {role: 'listbox', hidden: 'hidden'},
    });
    const fieldContainer = el('div', {
        className: 'profile-blacklisted-tags-field',
        children: [field.wrapper, suggestions],
    });
    const autocomplete = attachTagSuggestions({
        input: field.input,
        suggestions,
        container: fieldContainer,
        signal,
        allowMetaTags: true,
    });
    const submit = el('button', {
        className: 'button button--primary profile-blacklisted-tags-submit',
        attributes: {type: 'submit'},
        children: 'Save blacklisted tags',
    });
    const form = el('form', {
        className: 'profile-blacklisted-tags-form',
        attributes: {novalidate: 'novalidate'},
        children: [fieldContainer, message, submit],
    });
    const element = el('section', {
        className: 'profile-blacklisted-tags',
        attributes: {'aria-labelledby': titleId},
        children: [
            el('h2', {
                className: 'profile-blacklisted-tags-title',
                attributes: {id: titleId},
                children: 'Blacklisted Tags',
            }),
            el('p', {
                className: 'profile-blacklisted-tags-note',
                children: `Up to ${LIMITS.blacklistedTagsMax} tags, separated by commas. `
                    + 'Meta tags such as "rating: hardcore" are allowed.',
            }),
            form,
        ],
    });

    let loaded = false;
    let pending = false;
    setBusy(false);

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!loaded || pending) {
            return;
        }
        clearMessage(message);
        autocomplete.close();
        const rawValue = field.input.value;
        const validationError = validateBlacklistedTags(rawValue);
        setFieldErrors({blacklistedTags: field}, {blacklistedTags: validationError});
        if (validationError !== null) {
            field.input.focus();
            return;
        }

        const normalized = normalizeBlacklistedTags(rawValue).join(', ');
        pending = true;
        setBusy(true);
        try {
            const data = await postJson(RoutePath.API_PROFILE_BLACKLISTED_TAGS, {blacklistedTags: normalized});
            if (signal?.aborted) {
                return;
            }
            const saved = Array.isArray(data?.blacklistedTags)
                ? data.blacklistedTags.filter((tag) => typeof tag === 'string')
                : normalizeBlacklistedTags(normalized);
            field.input.value = saved.join(', ');
            setFieldErrors({blacklistedTags: field}, {blacklistedTags: null});
            showMessage(message, 'Blacklisted tags updated.', 'success');
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showMessage(message, messageForStatus(error?.status ?? 0));
        } finally {
            pending = false;
            if (signal?.aborted !== true) {
                setBusy(false);
            }
        }
    });

    function setTags(tags) {
        loaded = true;
        const values = Array.isArray(tags)
            ? tags.filter((tag) => typeof tag === 'string')
            : [];
        field.input.value = values.join(', ');
        clearMessage(message);
        setFieldErrors({blacklistedTags: field}, {blacklistedTags: null});
        setBusy(false);
    }

    function setLoadFailed() {
        loaded = false;
        showMessage(message, 'Could not load blacklisted tags. Save to try again before changing them.');
        setBusy(false);
    }

    function setBusy(nextPending) {
        pending = nextPending;
        field.input.disabled = !loaded || nextPending;
        submit.disabled = !loaded || nextPending;
        form.setAttribute('aria-busy', nextPending ? 'true' : 'false');
    }

    return {element, setTags, setLoadFailed, destroy: () => autocomplete.close()};
}

function createApiKeySection({session, signal, credentialProvider}) {
    const message = createMessageBox();
    const key = el('code', {className: 'profile-api-key-value'});
    const keyOutput = el('p', {
        className: 'profile-api-key-output',
        attributes: {hidden: 'hidden', 'aria-live': 'polite'},
        children: key,
    });
    const generateButton = el('button', {
        className: 'button button--primary profile-api-key-generate-button',
        attributes: {type: 'button'},
        children: 'Checking API key…',
    });
    const deleteButton = el('button', {
        className: 'button button--danger profile-api-key-delete-button',
        attributes: {type: 'button', hidden: 'hidden'},
        children: 'Delete API key',
    });
    const actions = el('div', {
        className: 'profile-api-key-actions',
        children: [generateButton, deleteButton],
    });
    let localKeyStateChanged = false;
    let apiKeyState = API_KEY_STATE_UNKNOWN;
    let apiKeyStateFailed = false;

    function renderApiKeyState() {
        if (apiKeyState === API_KEY_STATE_UNKNOWN) {
            generateButton.textContent = apiKeyStateFailed ? 'API key status unavailable' : 'Checking API key…';
            generateButton.disabled = true;
            deleteButton.hidden = true;
            return;
        }

        const hasApiKey = apiKeyState === API_KEY_STATE_PRESENT;
        generateButton.textContent = hasApiKey ? 'Rotate API key' : 'Generate API key';
        generateButton.disabled = false;
        deleteButton.hidden = !hasApiKey;
    }

    function setHasApiKey(nextHasApiKey, fromProfile = false) {
        if (fromProfile && localKeyStateChanged) {
            return;
        }
        if (!fromProfile) {
            localKeyStateChanged = true;
        }
        apiKeyState = nextHasApiKey ? API_KEY_STATE_PRESENT : API_KEY_STATE_NONE;
        apiKeyStateFailed = false;
        renderApiKeyState();
    }

    function setApiKeyUnavailable() {
        if (localKeyStateChanged) {
            return;
        }
        apiKeyState = API_KEY_STATE_UNKNOWN;
        apiKeyStateFailed = true;
        renderApiKeyState();
        showMessage(message, 'Could not check whether an API key exists. Save to try again before changing the key.');
    }

    function isApiKeyUnavailable() {
        return apiKeyState === API_KEY_STATE_UNKNOWN && apiKeyStateFailed;
    }

    function beginApiKeyRetry() {
        if (localKeyStateChanged || !isApiKeyUnavailable()) {
            return;
        }
        clearMessage(message);
        apiKeyStateFailed = false;
        renderApiKeyState();
    }

    generateButton.addEventListener('click', async (event) => {
        event.preventDefault();
        if (generateButton.disabled || apiKeyState === API_KEY_STATE_UNKNOWN) {
            return;
        }
        const isRotation = apiKeyState === API_KEY_STATE_PRESENT;
        generateButton.disabled = true;
        try {
            if (isRotation) {
                const dialog = createConfirmDialog({
                    message: 'Rotate your API key? The current key stops working immediately and cannot be recovered; '
                        + 'applications using it will need the new key.',
                    confirmLabel: 'Rotate API key',
                    cancelLabel: 'Keep current key',
                });
                if (!(await dialog.result) || signal?.aborted) {
                    return;
                }
            }
            if (signal?.aborted) {
                return;
            }

            clearMessage(message);
            key.textContent = '';
            keyOutput.hidden = true;
            const data = await executeWithReauth(
                () => postJson(RoutePath.API_PROFILE_API_KEY_POST, {}),
                {session, credentialProvider, signal},
            );
            if (signal?.aborted) {
                return;
            }
            if (typeof data?.apiKey !== 'string' || data.apiKey === '') {
                showMessage(message, isRotation
                    ? 'Could not rotate the API key.'
                    : 'Could not generate an API key.');
                return;
            }
            key.textContent = data.apiKey;
            keyOutput.hidden = false;
            setHasApiKey(true);
            showMessage(message, isRotation
                ? 'API key rotated. Copy the new key now; it will only be shown once.'
                : 'API key generated. Copy it now; it will only be shown once.', 'success');
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            if (error instanceof ReauthError) {
                showMessage(message, error.message);
                return;
            }
            showMessage(message, messageForStatus(error?.status ?? 0));
        } finally {
            if (!signal?.aborted) {
                renderApiKeyState();
            }
        }
    });

    deleteButton.addEventListener('click', async (event) => {
        event.preventDefault();
        if (deleteButton.disabled || apiKeyState !== API_KEY_STATE_PRESENT) {
            return;
        }
        deleteButton.disabled = true;
        try {
            const dialog = createConfirmDialog({
                message: 'Delete your API key? Any application using it will no longer be able to authenticate.',
                confirmLabel: 'Delete API key',
                cancelLabel: 'Keep API key',
            });
            if (!(await dialog.result) || signal?.aborted) {
                return;
            }

            clearMessage(message);
            await executeWithReauth(
                () => request(RoutePath.API_PROFILE_API_KEY_DELETE, {method: 'DELETE'}),
                {session, credentialProvider, signal},
            );
            if (signal?.aborted) {
                return;
            }
            resetApiKey();
            showMessage(message, 'API key deleted.', 'success');
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            if (error instanceof ReauthError) {
                showMessage(message, error.message);
                return;
            }
            if (error?.status === 404) {
                resetApiKey();
                showMessage(message, 'API key deleted.', 'success');
                return;
            }
            showMessage(message, messageForStatus(error?.status ?? 0));
        } finally {
            if (!signal?.aborted) {
                deleteButton.disabled = false;
            }
        }
    });

    function resetApiKey() {
        key.textContent = '';
        keyOutput.hidden = true;
        setHasApiKey(false);
    }

    renderApiKeyState();

    const element = el('section', {
        className: 'profile-api-key',
        children: [
            el('h2', {className: 'profile-api-key-title', children: 'API key'}),
            el('p', {
                className: 'profile-api-key-note',
                children: 'The key is shown only once and grants API access to endpoints enabled for API keys.',
            }),
            actions,
            message,
            keyOutput,
        ],
    });
    return {element, setHasApiKey, setApiKeyUnavailable, isApiKeyUnavailable, beginApiKeyRetry};
}

function createShareLinksSection({signal}) {
    const titleId = `profile-share-links-title-${nextShareLinksTitleId++}`;
    const message = createMessageBox();
    message.dataset.shareLinksFeedback = 'action';
    const status = el('p', {
        className: 'profile-share-links-status',
        attributes: {role: 'status'},
        children: 'Loading share links…',
    });
    const loadErrorText = el('p', {
        className: 'form-message form-message--error profile-share-links-load-error-text',
        attributes: {role: 'alert'},
    });
    const retryButton = el('button', {
        className: 'button profile-share-links-retry',
        attributes: {type: 'button'},
        children: 'Retry',
    });
    const loadError = el('div', {
        className: 'profile-share-links-load-error',
        attributes: {hidden: 'hidden'},
        children: [loadErrorText, retryButton],
    });
    const empty = el('p', {
        className: 'profile-share-links-empty',
        attributes: {hidden: 'hidden'},
        children: 'No active share links.',
    });
    const tbody = el('tbody');
    const table = el('table', {
        className: 'data-table profile-share-links-table',
        attributes: {'aria-label': 'Active share links'},
        children: [
            el('thead', {
                children: el('tr', {
                    children: SHARE_LINK_COLUMNS.map((label) => el('th', {
                        attributes: {scope: 'col'},
                        children: label,
                    })),
                }),
            }),
            tbody,
        ],
    });
    const tableWrap = el('div', {
        className: 'data-table-wrap profile-share-links-table-wrap',
        attributes: {hidden: 'hidden'},
        children: table,
    });
    const element = el('section', {
        className: 'profile-share-links',
        attributes: {'aria-labelledby': titleId},
        children: [
            el('h2', {
                className: 'profile-share-links-title',
                attributes: {id: titleId},
                children: 'Share links',
            }),
            el('p', {
                className: 'profile-share-links-note',
                children: 'Links you share from other pages appear here. Anyone with a link can open it until it expires or you delete it.',
            }),
            message,
            status,
            loadError,
            empty,
            tableWrap,
        ],
    });

    let links = [];
    let loadVersion = 0;
    let loading = false;
    let confirmingDelete = false;
    let activeConfirmDialog = null;
    let deletingId = null;

    function isStale() {
        return signal?.aborted === true;
    }

    function closeActiveConfirmDialog() {
        if (activeConfirmDialog === null) {
            return;
        }
        const dialog = activeConfirmDialog;
        activeConfirmDialog = null;
        dialog.close();
    }

    function handleAbort() {
        loadVersion++;
        closeActiveConfirmDialog();
    }

    if (signal !== null) {
        if (!signal.aborted) {
            signal.addEventListener('abort', handleAbort, {once: true});
        }
    }

    function syncBusyState() {
        const busy = confirmingDelete || deletingId !== null;
        for (const row of tbody.querySelectorAll('tr[data-share-link-id]')) {
            const pending = deletingId !== null
                && row.getAttribute('data-share-link-id') === String(deletingId);
            const deleteButton = row.querySelector('.profile-share-links-delete');
            if (deleteButton !== null) {
                deleteButton.disabled = busy;
            }
            const copyButton = row.querySelector('.profile-share-links-copy');
            if (copyButton !== null) {
                copyButton.disabled = pending;
            }
            row.classList.toggle('profile-share-links-row--pending', pending);
            if (pending) {
                row.setAttribute('aria-busy', 'true');
            } else {
                row.removeAttribute('aria-busy');
            }
        }
    }

    function renderLinks() {
        if (links.length === 0) {
            tbody.replaceChildren();
            tableWrap.hidden = true;
            empty.hidden = false;
            return;
        }
        empty.hidden = true;
        tableWrap.hidden = false;
        tbody.replaceChildren(...links.map(buildShareLinkRow));
        syncBusyState();
    }

    function buildShareLinkRow(link) {
        const displayName = link.name === null ? 'Unnamed' : link.name;
        const validity = link.permanent || link.expiresAt === null
            ? 'Permanent'
            : formatShareLinkTimestamp(link.expiresAt);
        const lastUsed = link.lastUsedAt === null
            ? 'Never'
            : formatShareLinkTimestamp(link.lastUsedAt);
        const urlInput = el('input', {
            className: 'field-input profile-share-links-url',
            attributes: {
                type: 'text',
                readonly: 'readonly',
                spellcheck: 'false',
                'aria-label': `Share link URL for ${displayName}`,
                'data-share-link-id': String(link.id),
            },
        });
        urlInput.value = absoluteShareLinkUrl(link.url);
        const copyButton = el('button', {
            className: 'button profile-share-links-copy',
            attributes: {type: 'button', 'data-share-link-id': String(link.id)},
            children: 'Copy',
        });
        const deleteButton = el('button', {
            className: 'button button--danger profile-share-links-delete',
            attributes: {type: 'button', 'data-share-link-id': String(link.id)},
            children: 'Delete',
        });
        copyButton.addEventListener('click', () => {
            void copyLink(link);
        });
        deleteButton.addEventListener('click', () => {
            void confirmAndDelete(link);
        });

        return el('tr', {
            attributes: {'data-share-link-id': String(link.id)},
            children: [
                createShareLinkCell('name', displayName, 'profile-share-links-name'),
                createShareLinkCell('target', shareLinkTargetLabel(link), 'profile-share-links-target'),
                createShareLinkCell('created', formatShareLinkTimestamp(link.createdAt), 'profile-share-links-nowrap'),
                createShareLinkCell('validity', validity, 'profile-share-links-nowrap'),
                createShareLinkCell('lastUsed', lastUsed, 'profile-share-links-nowrap'),
                createShareLinkCell(
                    'useCount',
                    String(link.useCount),
                    'profile-share-links-nowrap profile-share-links-count',
                ),
                el('td', {
                    attributes: {'data-field': 'actions'},
                    children: el('div', {
                        className: 'profile-share-links-actions',
                        children: [urlInput, copyButton, deleteButton],
                    }),
                }),
            ],
        });
    }

    async function loadShareLinks() {
        if (isStale() || loading) {
            return;
        }
        loading = true;
        const requestVersion = ++loadVersion;
        clearMessage(message);
        loadError.hidden = true;
        loadErrorText.textContent = '';
        retryButton.disabled = true;
        empty.hidden = true;
        tableWrap.hidden = true;
        tbody.replaceChildren();
        status.hidden = false;
        status.textContent = 'Loading share links…';
        try {
            const loaded = await fetchShareLinks(signal);
            if (isStale() || requestVersion !== loadVersion) {
                return;
            }
            links = loaded;
            status.hidden = true;
            renderLinks();
        } catch (error) {
            if (isStale() || isAbortError(error) || requestVersion !== loadVersion) {
                return;
            }
            links = [];
            status.hidden = true;
            empty.hidden = true;
            tableWrap.hidden = true;
            tbody.replaceChildren();
            loadErrorText.textContent = messageForStatus(error?.status ?? 0);
            loadError.hidden = false;
            retryButton.disabled = false;
        } finally {
            loading = false;
        }
    }

    async function copyLink(link) {
        if (isStale() || (deletingId !== null && deletingId === link.id)) {
            return;
        }
        let copied = false;
        try {
            copied = await copyToClipboard(absoluteShareLinkUrl(link.url));
        } catch {
            copied = false;
        }
        if (isStale()) {
            return;
        }
        if (copied) {
            showMessage(message, 'Link copied.', 'success');
        } else {
            showMessage(message, 'Could not copy link.', 'error');
        }
    }

    async function confirmAndDelete(link) {
        if (isStale() || loading || confirmingDelete || deletingId !== null) {
            return;
        }
        confirmingDelete = true;
        syncBusyState();
        let dialog = null;
        let confirmed = false;
        try {
            dialog = createConfirmDialog({
                message: 'Delete this share link? Anyone using it will lose access immediately.',
                confirmLabel: 'Delete',
                cancelLabel: 'Keep link',
            });
            activeConfirmDialog = dialog;
            confirmed = await dialog.result;
        } finally {
            if (dialog !== null && activeConfirmDialog === dialog) {
                activeConfirmDialog = null;
            }
            confirmingDelete = false;
            if (!isStale()) {
                syncBusyState();
            }
        }
        if (!confirmed || isStale()) {
            return;
        }

        clearMessage(message);
        const requestVersion = loadVersion;
        deletingId = link.id;
        syncBusyState();
        let removed = false;
        try {
            await deleteShareLink(link.id, {signal});
            removed = true;
        } catch (error) {
            if (error?.status === 404) {
                removed = true;
            } else if (!isStale() && !isAbortError(error)) {
                showMessage(message, messageForStatus(error?.status ?? 0));
            }
        } finally {
            deletingId = null;
            if (!isStale() && requestVersion === loadVersion) {
                syncBusyState();
            }
        }
        if (!removed || isStale() || requestVersion !== loadVersion) {
            return;
        }
        links = links.filter((entry) => entry.id !== link.id);
        renderLinks();
        showMessage(message, 'Share link deleted.', 'success');
    }

    retryButton.addEventListener('click', () => {
        void loadShareLinks();
    });

    return {element, load: loadShareLinks};
}

function createWebAuthnSection({session, signal, credentialProvider}) {
    const titleId = `profile-webauthn-title-${nextWebAuthnTitleId++}`;
    const message = createMessageBox();
    message.dataset.webauthnFeedback = 'action';
    const field = createField({label: 'Security key name', name: 'webauthnKeyName'});
    const addButton = el('button', {
        className: 'button button--primary profile-webauthn-add',
        attributes: {type: 'submit'},
        children: 'Add security key',
    });
    const addForm = el('form', {
        className: 'profile-webauthn-add-form',
        attributes: {
            action: RoutePath.API_PROFILE_WEBAUTHN_POST,
            method: 'post',
            novalidate: 'novalidate',
        },
        children: [field.wrapper, addButton],
    });
    const status = el('p', {
        className: 'profile-webauthn-status',
        attributes: {role: 'status'},
        children: 'Loading security keys…',
    });
    const loadErrorText = el('p', {
        className: 'form-message form-message--error profile-webauthn-load-error-text',
        attributes: {role: 'alert'},
    });
    const retryButton = el('button', {
        className: 'button profile-webauthn-retry',
        attributes: {type: 'button'},
        children: 'Retry',
    });
    const loadError = el('div', {
        className: 'profile-webauthn-load-error',
        attributes: {hidden: 'hidden'},
        children: [loadErrorText, retryButton],
    });
    const empty = el('p', {
        className: 'profile-webauthn-empty',
        attributes: {hidden: 'hidden'},
        children: 'No security keys registered.',
    });
    const tbody = el('tbody');
    const table = el('table', {
        className: 'data-table profile-webauthn-table',
        attributes: {'aria-label': 'Registered security keys'},
        children: [
            el('thead', {
                children: el('tr', {
                    children: WEBAUTHN_COLUMNS.map((label) => el('th', {
                        attributes: {scope: 'col'},
                        children: label,
                    })),
                }),
            }),
            tbody,
        ],
    });
    const tableWrap = el('div', {
        className: 'data-table-wrap profile-webauthn-table-wrap',
        attributes: {hidden: 'hidden'},
        children: table,
    });
    const element = el('section', {
        className: 'profile-webauthn',
        attributes: {'aria-labelledby': titleId},
        children: [
            el('h2', {
                className: 'profile-webauthn-title',
                attributes: {id: titleId},
                children: 'Two-factor authentication',
            }),
            el('p', {
                className: 'profile-webauthn-note',
                children: 'Registered security keys can be used to log in and confirm sensitive changes. '
                    + 'Removing your last key disables two-factor authentication for future logins.',
            }),
            addForm,
            message,
            status,
            loadError,
            empty,
            tableWrap,
        ],
    });

    let credentials = [];
    let loadVersion = 0;
    let loading = false;
    let adding = false;
    let confirmingDelete = false;
    let deletingId = null;
    let activeConfirmDialog = null;

    function isStale() {
        return signal?.aborted === true;
    }

    function closeActiveConfirmDialog() {
        if (activeConfirmDialog === null) {
            return;
        }
        const dialog = activeConfirmDialog;
        activeConfirmDialog = null;
        dialog.close();
    }

    function handleAbort() {
        loadVersion++;
        closeActiveConfirmDialog();
    }

    if (signal !== null) {
        if (!signal.aborted) {
            signal.addEventListener('abort', handleAbort, {once: true});
        }
    }

    function isBusy() {
        return loading || adding || confirmingDelete || deletingId !== null;
    }

    function syncBusyState() {
        const busy = isBusy();
        addButton.disabled = busy;
        field.input.disabled = busy;
        retryButton.disabled = busy;
        for (const row of tbody.querySelectorAll('tr[data-credential-id]')) {
            const pending = deletingId !== null
                && row.getAttribute('data-credential-id') === deletingId;
            const deleteButton = row.querySelector('.profile-webauthn-delete');
            if (deleteButton !== null) {
                deleteButton.disabled = busy;
            }
            row.classList.toggle('profile-webauthn-row--pending', pending);
            if (pending) {
                row.setAttribute('aria-busy', 'true');
            } else {
                row.removeAttribute('aria-busy');
            }
        }
    }

    function renderCredentials() {
        if (credentials.length === 0) {
            tbody.replaceChildren();
            tableWrap.hidden = true;
            empty.hidden = false;
            syncBusyState();
            return;
        }
        empty.hidden = true;
        tableWrap.hidden = false;
        tbody.replaceChildren(...credentials.map(buildCredentialRow));
        syncBusyState();
    }

    function buildCredentialRow(credential) {
        const deleteButton = el('button', {
            className: 'button button--danger profile-webauthn-delete',
            attributes: {
                type: 'button',
                'data-credential-id': credential.id,
                'aria-label': `Delete security key ${credential.name}`,
            },
            children: 'Delete',
        });
        deleteButton.addEventListener('click', () => {
            void confirmAndDelete(credential);
        });
        return el('tr', {
            attributes: {'data-credential-id': credential.id},
            children: [
                createCredentialCell('name', credential.name, 'profile-webauthn-name'),
                createCredentialCell('created', formatCredentialTimestamp(credential.createdAt), 'profile-webauthn-nowrap'),
                createCredentialCell(
                    'lastUsed',
                    credential.lastUsedAt === null ? 'Never' : formatCredentialTimestamp(credential.lastUsedAt),
                    'profile-webauthn-nowrap',
                ),
                el('td', {
                    attributes: {'data-field': 'actions'},
                    children: el('div', {
                        className: 'profile-webauthn-actions',
                        children: deleteButton,
                    }),
                }),
            ],
        });
    }

    async function loadCredentials() {
        if (isStale() || loading) {
            return;
        }
        loading = true;
        const requestVersion = ++loadVersion;
        clearMessage(message);
        loadError.hidden = true;
        loadErrorText.textContent = '';
        empty.hidden = true;
        tableWrap.hidden = true;
        tbody.replaceChildren();
        status.hidden = false;
        status.textContent = 'Loading security keys…';
        syncBusyState();
        try {
            const loaded = await fetchWebAuthnCredentials(signal);
            if (isStale() || requestVersion !== loadVersion) {
                return;
            }
            credentials = loaded;
            status.hidden = true;
            renderCredentials();
        } catch (error) {
            if (isStale() || isAbortError(error) || requestVersion !== loadVersion) {
                return;
            }
            credentials = [];
            status.hidden = true;
            empty.hidden = true;
            tableWrap.hidden = true;
            tbody.replaceChildren();
            loadErrorText.textContent = messageForStatus(error?.status ?? 0);
            loadError.hidden = false;
        } finally {
            loading = false;
            if (!isStale() && requestVersion === loadVersion) {
                syncBusyState();
            }
        }
    }

    async function addCredential() {
        if (isStale() || isBusy()) {
            return;
        }
        clearMessage(message);
        const rawName = field.input.value;
        const validationError = validateWebAuthnCredentialName(rawName);
        setFieldErrors({webauthnKeyName: field}, {webauthnKeyName: validationError});
        if (validationError !== null) {
            field.input.focus();
            return;
        }
        const name = rawName.trim();
        adding = true;
        syncBusyState();
        try {
            const options = await postJson(RoutePath.API_PROFILE_WEBAUTHN_OPTIONS, {});
            if (isStale()) {
                return;
            }
            const credential = await createWebAuthnCredential(options, {
                provider: credentialProvider,
                signal,
            });
            if (isStale()) {
                return;
            }
            const result = await executeWithReauth(
                () => postJson(RoutePath.API_PROFILE_WEBAUTHN_POST, {name, credential}),
                {session, credentialProvider, signal},
            );
            if (isStale()) {
                return;
            }
            const created = normalizeWebAuthnCredential(result?.credential);
            if (created === null) {
                const loaded = await fetchWebAuthnCredentials(signal);
                if (isStale()) {
                    return;
                }
                credentials = loaded;
            } else {
                credentials = [created, ...credentials.filter((entry) => entry.id !== created.id)];
            }
            loadError.hidden = true;
            loadErrorText.textContent = '';
            status.hidden = true;
            renderCredentials();
            field.input.value = '';
            setFieldErrors({webauthnKeyName: field}, {webauthnKeyName: null});
            showMessage(message, 'Security key added.', 'success');
        } catch (error) {
            if (isStale() || isAbortError(error)) {
                return;
            }
            showMessage(message, registrationErrorMessage(error));
        } finally {
            adding = false;
            if (!isStale()) {
                syncBusyState();
            }
        }
    }

    async function confirmAndDelete(credential) {
        if (isStale() || isBusy()) {
            return;
        }
        confirmingDelete = true;
        syncBusyState();
        let dialog = null;
        let confirmed = false;
        const isLastKey = credentials.length === 1;
        try {
            dialog = createConfirmDialog({
                message: isLastKey
                    ? `Delete the security key "${credential.name}"? This is your last security key; `
                        + 'removing it disables two-factor authentication for future logins.'
                    : `Delete the security key "${credential.name}"? It can no longer be used to sign in.`,
                confirmLabel: 'Delete security key',
                cancelLabel: 'Keep security key',
            });
            activeConfirmDialog = dialog;
            confirmed = await dialog.result;
        } finally {
            if (dialog !== null && activeConfirmDialog === dialog) {
                activeConfirmDialog = null;
            }
            confirmingDelete = false;
            if (!isStale()) {
                syncBusyState();
            }
        }
        if (!confirmed || isStale()) {
            return;
        }

        clearMessage(message);
        const requestVersion = loadVersion;
        deletingId = credential.id;
        syncBusyState();
        let removed = false;
        try {
            await executeWithReauth(
                () => request(credentialDeletePath(credential.id), {method: 'DELETE'}),
                {session, credentialProvider, signal},
            );
            removed = true;
        } catch (error) {
            if (error?.status === 404) {
                removed = true;
            } else if (!isStale() && !isAbortError(error)) {
                showMessage(message, deletionErrorMessage(error));
            }
        } finally {
            deletingId = null;
            if (!isStale() && requestVersion === loadVersion) {
                syncBusyState();
            }
        }
        if (!removed || isStale() || requestVersion !== loadVersion) {
            return;
        }
        credentials = credentials.filter((entry) => entry.id !== credential.id);
        renderCredentials();
        showMessage(message, 'Security key deleted.', 'success');
    }

    retryButton.addEventListener('click', () => {
        void loadCredentials();
    });
    addForm.addEventListener('submit', (event) => {
        event.preventDefault();
        void addCredential();
    });

    syncBusyState();

    return {element, load: loadCredentials};
}

function createCredentialCell(field, value, className = '') {
    return el('td', {
        className,
        attributes: {'data-field': field},
        children: value,
    });
}

function credentialDeletePath(credentialId) {
    return projectApiPath(RoutePath.API_PROFILE_WEBAUTHN_DELETE, {credentialId});
}

function formatCredentialTimestamp(value) {
    return typeof value === 'string' ? value.trim() : '';
}

function normalizeWebAuthnCredential(value) {
    if (!isPlainObject(value)
        || typeof value.id !== 'string'
        || value.id === ''
        || typeof value.name !== 'string'
        || value.name.trim() === ''
        || typeof value.createdAt !== 'string'
        || value.createdAt.trim() === ''
        || (value.lastUsedAt !== null
            && (typeof value.lastUsedAt !== 'string' || value.lastUsedAt.trim() === ''))) {
        return null;
    }
    return {
        id: value.id,
        name: value.name,
        createdAt: value.createdAt,
        lastUsedAt: value.lastUsedAt,
    };
}

function normalizeWebAuthnCredentialsResponse(data) {
    if (!isPlainObject(data) || !Array.isArray(data.credentials)) {
        return null;
    }
    return data.credentials
        .map(normalizeWebAuthnCredential)
        .filter((credential) => credential !== null);
}

async function fetchWebAuthnCredentials(signal = null) {
    const data = await get(RoutePath.API_PROFILE_WEBAUTHN, {signal});
    const credentials = normalizeWebAuthnCredentialsResponse(data);
    if (credentials === null) {
        throw new Error('The server returned an invalid security keys response.');
    }
    return credentials;
}

function registrationErrorMessage(error) {
    if (error instanceof ReauthError) {
        return error.message;
    }
    if (error instanceof WebAuthnError) {
        switch (error.code) {
            case WebAuthnErrorCode.CANCELLED:
                return 'Security key registration was cancelled.';
            case WebAuthnErrorCode.UNSUPPORTED:
                return 'Security keys are not supported in this browser.';
            default:
                return 'Security key registration failed. Please try again.';
        }
    }
    switch (error?.status) {
        case 400:
            return 'The security key registration expired or was invalid. Please try again.';
        case 409:
            return 'This security key is already registered.';
        default:
            return messageForStatus(error?.status ?? 0);
    }
}

function deletionErrorMessage(error) {
    if (error instanceof ReauthError) {
        return error.message;
    }
    return messageForStatus(error?.status ?? 0);
}

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function createShareLinkCell(field, value, className = '') {
    return el('td', {
        className,
        attributes: {'data-field': field},
        children: value,
    });
}
