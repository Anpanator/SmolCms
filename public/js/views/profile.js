/**
 * Profile view: prefills the current display name from the session and
 * POSTs JSON to the settings endpoint. The global session handler owns the
 * 401 redirect. Importing this module has no side effects.
 */
import {get, isAbortError, postJson, request} from '../api.js';
import {el} from '../dom.js';
import {createConfirmDialog} from '../modal.js';
import {AccessLevel, accessLevelName, hasAccessLevel} from '../accessLevel.js';
import {
    clearMessage,
    createControlField,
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
import {validateDisplayName} from '../validation.js';
import {RoutePath} from '../routes.js';

const RECENT_UPLOADS_LIMIT = 15;
const API_KEY_STATE_UNKNOWN = 'unknown';
const API_KEY_STATE_NONE = 'none';
const API_KEY_STATE_PRESENT = 'present';
const SHARE_LINK_COLUMNS = ['Name', 'Target', 'Created', 'Validity', 'Last used', 'Use count', 'Actions'];
let nextShareLinksTitleId = 1;

export function createProfileView({session, signal = null}) {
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
    const accessLevelField = user
        ? createReadOnlyField('Access level', 'accessLevel', accessLevelName(user.accessLevel))
        : null;
    const approvedTagSuggestionsField = user
        ? createReadOnlyField('Approved tag suggestions', 'approvedTagSuggestions', 'Loading…')
        : null;
    const recentUploadsSection = user ? createRecentUploadsSection() : null;
    const shareLinksSection = user ? createShareLinksSection({signal}) : null;
    const apiKeySection = hasAccessLevel(user, AccessLevel.WIZARD)
        ? createApiKeySection({signal})
        : null;

    const form = el('form', {
        className: 'form',
        attributes: {action: RoutePath.SETTINGS_POST, method: 'post', novalidate: 'novalidate'},
        children: [fields.displayName.wrapper, accessLevelField, approvedTagSuggestionsField, message, submit],
    });

    const children = [el('h1', {className: 'page-title', children: 'Profile'})];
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
    children.push(form);
    if (apiKeySection !== null) {
        children.push(apiKeySection.element);
    }
    if (recentUploadsSection !== null) {
        children.push(recentUploadsSection.element);
    }
    if (shareLinksSection !== null) {
        children.push(shareLinksSection.element);
    }

    const approvedTagSuggestionsInput = approvedTagSuggestionsField?.querySelector('input') ?? null;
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
                const count = data?.approvedTagSuggestions;
                if (approvedTagSuggestionsInput !== null) {
                    approvedTagSuggestionsInput.value = Number.isSafeInteger(count) && count >= 0
                        ? String(count)
                        : 'Unavailable';
                }
                if (recentUploadsSection !== null) {
                    renderRecentUploads(recentUploadsSection.grid, data?.recentUploads);
                }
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
                if (approvedTagSuggestionsInput !== null) {
                    approvedTagSuggestionsInput.value = 'Unavailable';
                }
                if (recentUploadsSection !== null) {
                    recentUploadsSection.grid.replaceChildren(
                        createRecentUploadsStatus('Recent uploads are unavailable.'),
                    );
                }
                apiKeySection?.setApiKeyUnavailable();
            })
            .finally(() => {
                profileLoadPromise = null;
            });
        return profileLoadPromise;
    }

    if (user !== null) {
        loadProfileData();
        shareLinksSection.load();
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

function createApiKeySection({signal}) {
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
            const data = await postJson(RoutePath.API_PROFILE_API_KEY_POST, {});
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
            await request(RoutePath.API_PROFILE_API_KEY_DELETE, {method: 'DELETE'});
            if (signal?.aborted) {
                return;
            }
            resetApiKey();
            showMessage(message, 'API key deleted.', 'success');
        } catch (error) {
            if (signal?.aborted) {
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

function createShareLinkCell(field, value, className = '') {
    return el('td', {
        className,
        attributes: {'data-field': field},
        children: value,
    });
}

function createReadOnlyField(label, name, value) {
    const input = el('input', {
        className: 'field-input',
        attributes: {name, type: 'text', readonly: 'readonly', 'aria-readonly': 'true'},
    });
    input.value = value;
    return createControlField({label, name, control: input}).wrapper;
}

export function createRecentUploadsSection() {
    const grid = el('div', {
        className: 'profile-recent-uploads-grid',
        attributes: {'aria-live': 'polite'},
        children: [createRecentUploadsStatus('Loading recent uploads…')],
    });
    return {
        element: el('section', {
            className: 'profile-recent-uploads',
            children: [
                el('h2', {className: 'profile-recent-uploads-title', children: 'Recent Uploads'}),
                grid,
            ],
        }),
        grid,
    };
}

export function renderRecentUploads(grid, recentUploads) {
    const uploads = Array.isArray(recentUploads)
        ? recentUploads.filter((image) => Number.isSafeInteger(image?.id)
            && image.id > 0
            && typeof image.thumbSrc === 'string'
            && image.thumbSrc !== '').slice(0, RECENT_UPLOADS_LIMIT)
        : [];

    if (uploads.length === 0) {
        grid.replaceChildren(createRecentUploadsStatus('No uploads yet.'));
        return;
    }

    grid.replaceChildren(...uploads.map(createRecentUploadTile));
}

function createRecentUploadTile(image) {
    return el('a', {
        className: `tile tile--link${image.status === 'pending_review' ? ' tile-unapproved' : ''}`,
        attributes: {
            href: `${RoutePath.IMAGE_DISPLAY}?id=${encodeURIComponent(String(image.id))}`,
            'data-image-id': image.id,
            'aria-label': `View image ${image.id}`,
        },
        children: el('img', {
            className: 'tile-image',
            attributes: {src: image.thumbSrc, alt: '', loading: 'lazy'},
        }),
    });
}

function createRecentUploadsStatus(text) {
    return el('p', {className: 'profile-recent-uploads-status', children: text});
}
