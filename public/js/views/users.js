/**
 * Internal user management for moderators and administrators.
 * Importing this module has no side effects.
 */
import {get, postJson} from '../api.js';
import {AccessLevel, accessLevelName, hasAccessLevel} from '../accessLevel.js';
import {el} from '../dom.js';
import {createConfirmDialog, createModal} from '../modal.js';
import {parsePositiveInteger} from '../ids.js';
import {createPagination} from '../pagination.js';
import {createPaginatedTable} from '../paginatedTable.js';
import {executeWithReauth, ReauthError} from '../reauth.js';
import {createSearchBox} from '../searchBox.js';
import {
    clearMessage,
    createControlField,
    createField,
    createMessageBox,
    LOGIN_NAME_TAKEN_MESSAGE,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {validateDisplayName, validateLoginName} from '../validation.js';
import {defaultCredentialProvider} from '../webauthn.js';
import {RoutePath, userProfileHref} from '../routes.js';

const USERS_URL = RoutePath.API_USERS;
const UPDATE_USER_URL = RoutePath.API_USERS_UPDATE;
const RESET_WEBAUTHN_URL = RoutePath.API_USERS_WEBAUTHN_RESET;
const PER_PAGE = 30;
const ACCESS_LEVELS = [
    AccessLevel.NOVICE,
    AccessLevel.FELLOW,
    AccessLevel.MASTER,
    AccessLevel.WIZARD,
    AccessLevel.MOD,
    AccessLevel.ADMIN,
];

/**
 * @param {{
 *   session: *,
 *   query?: URLSearchParams|string,
 *   signal?: AbortSignal|null,
 *   credentialProvider?: *,
 *   onCleanup?: (cleanup: () => void) => void,
 * }} [context]
 */
export function createUsersView({
    session,
    query = new URLSearchParams(window.location.search),
    signal = null,
    credentialProvider = defaultCredentialProvider,
} = {}) {
    const currentUser = session?.getUser?.() ?? null;
    if (!hasAccessLevel(currentUser, AccessLevel.MOD)) {
        return el('section', {
            className: 'internal-admin-denied-page users-denied-page',
            attributes: {tabindex: '-1', 'aria-label': 'User management'},
            children: el('p', {
                className: 'notice notice--warning internal-admin-denied',
                children: 'You do not have permission to manage users.',
            }),
        });
    }

    const params = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const initialPage = parsePositiveInteger(params.get('page'), 1);
    const initialQuery = (params.get('q') ?? '').trim();
    let users = [];

    const listMessage = createMessageBox();
    const tableBody = el('tbody', {
        children: createTableStatusRow('Loading users…'),
    });
    const table = el('table', {
        className: 'data-table internal-admin-table users-table',
        attributes: {'aria-label': 'Users'},
        children: [
            el('thead', {
                children: el('tr', {
                    children: [
                        'ID',
                        'Login name',
                        'Display name',
                        'Access level',
                        'Register date',
                        'Actions',
                    ].map((label) => el('th', {attributes: {scope: 'col'}, children: label})),
                }),
            }),
            tableBody,
        ],
    });
    let paginatedTable;
    const pagination = createPagination(initialPage, (pageNumber) => paginatedTable.setPage(pageNumber));
    pagination.element.setAttribute('aria-label', 'User pages');

    const search = createSearchBox({
        placeholder: 'Search users',
        buttonText: 'Search',
        onSearch(queryText) {
            const currentQuery = String(queryText ?? '').trim();
            search.setValue(currentQuery);
            paginatedTable.setQuery(currentQuery);
        },
        onReset() {
            paginatedTable.setQuery('');
        },
    });
    search.setValue(initialQuery);

    const page = el('section', {
        className: 'internal-admin-page users-page',
        attributes: {'aria-label': 'User management'},
        children: el('div', {
            className: 'internal-admin-workspace',
            children: [
                el('section', {
                    className: 'internal-admin-list-panel users-list-panel',
                    attributes: {'aria-label': 'User accounts'},
                    children: [
                        listMessage,
                        el('div', {className: 'data-table-wrap internal-admin-table-wrap', children: table}),
                        pagination.element,
                    ],
                }),
                el('aside', {
                    className: 'internal-admin-sidebar users-sidebar',
                    attributes: {'aria-label': 'Search users'},
                    children: search.element,
                }),
            ],
        }),
    });

    paginatedTable = createPaginatedTable({
        tableBody,
        listMessage,
        pagination,
        fetchPage({page: pageNumber, query: queryText, signal: requestSignal}) {
            const queryParams = new URLSearchParams();
            queryParams.set('page', String(pageNumber));
            if (queryText !== '') {
                queryParams.set('q', queryText);
            }
            return get(`${USERS_URL}?${queryParams}`, {signal: requestSignal ?? signal});
        },
        getItems: (data) => data?.users,
        renderRow: createUserRow,
        renderStatusRow: createTableStatusRow,
        messages: {
            loading: 'Loading users…',
            empty: 'No users found.',
            emptySearch: 'No users match your search.',
            error: 'Could not load users.',
        },
        defaultPerPage: PER_PAGE,
        initialPage,
        initialQuery,
        onItems: (loadedUsers) => {
            users = loadedUsers;
        },
        signal,
    });
    paginatedTable.load();
    return page;

    function renderUsers() {
        tableBody.replaceChildren(...users.map(createUserRow));
    }

    function createUserRow(user) {
        const displayName = user?.displayName ?? '';
        const profileHref = userProfileHref(user?.id);
        const row = el('tr', {
            className: 'internal-admin-table-row users-table-row',
            attributes: {'data-user-id': user?.id ?? ''},
            children: [
                el('td', {className: 'users-id-cell', children: user?.id ?? ''}),
                el('td', {className: 'users-login-cell', children: user?.loginName ?? ''}),
                el('td', {
                    className: 'users-display-name-cell',
                    children: profileHref === null
                        ? displayName
                        : el('a', {
                            className: 'user-profile-link',
                            attributes: {href: profileHref},
                            children: displayName,
                        }),
                }),
                el('td', {className: 'users-access-level-cell', children: accessLevelName(user?.accessLevel)}),
                el('td', {className: 'users-register-date-cell', children: user?.registerDate ?? ''}),
            ],
        });
        const actions = el('td', {className: 'users-actions-cell'});
        if (canEditUser(currentUser, user)) {
            const editButton = el('button', {
                className: 'button users-edit-button',
                attributes: {
                    type: 'button',
                    'aria-label': `Edit user #${user.id}`,
                    title: `Edit user #${user.id}`,
                },
                children: '✎',
            });
            editButton.addEventListener('click', () => openEditModal(user));
            actions.append(editButton);
        }
        row.append(actions);
        return row;
    }

    function openEditModal(user) {
        if (!canEditUser(currentUser, user)) {
            return;
        }
        const titleId = `edit-user-title-${user.id}`;
        const originalLoginName = String(user.loginName ?? '');
        const loginNameField = createField({
            label: 'Login name',
            name: 'loginName',
            value: originalLoginName,
        });
        const displayNameField = createField({
            label: 'Display name',
            name: 'displayName',
            value: user.displayName ?? '',
        });
        const accessLevelField = createAccessLevelField(user.accessLevel, currentUser?.accessLevel);
        const securityTitleId = `user-edit-security-title-${user.id}`;
        const resetButton = el('button', {
            className: 'button button--danger user-edit-reset-keys-button',
            attributes: {type: 'button'},
            children: 'Reset security keys',
        });
        const securitySection = el('section', {
            className: 'user-edit-security',
            attributes: {'aria-labelledby': securityTitleId},
            children: [
                el('h3', {
                    className: 'user-edit-security-title',
                    attributes: {id: securityTitleId},
                    children: 'Security keys',
                }),
                el('p', {
                    className: 'user-edit-security-note',
                    children: 'Resetting removes all registered security keys for this user and disables '
                        + 'two-factor authentication for future logins.',
                }),
                resetButton,
            ],
        });
        const modalMessage = createMessageBox();
        const saveButton = el('button', {
            className: 'button button--primary',
            attributes: {type: 'submit'},
            children: 'Save',
        });
        const cancelButton = el('button', {
            className: 'button modal-cancel',
            attributes: {type: 'button'},
            children: 'Cancel',
        });
        const form = el('form', {
            className: 'form user-edit-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                createReadOnlyField('ID', 'id', user.id),
                loginNameField.wrapper,
                createReadOnlyField('Register date', 'registerDate', user.registerDate),
                displayNameField.wrapper,
                accessLevelField.wrapper,
                securitySection,
                modalMessage,
                el('div', {className: 'modal-actions', children: [cancelButton, saveButton]}),
            ],
        });
        const modal = createModal({
            content: el('div', {
                className: 'user-edit-panel',
                children: [
                    el('h2', {
                        className: 'modal-title',
                        attributes: {id: titleId},
                        children: `Edit user #${user.id}`,
                    }),
                    form,
                ],
            }),
            labelledBy: titleId,
        });
        let savePending = false;
        let resetConfirming = false;
        let resetPending = false;
        let activeConfirmDialog = null;

        function syncPendingState() {
            const pending = savePending || resetConfirming || resetPending;
            saveButton.disabled = pending;
            resetButton.disabled = pending;
            resetButton.setAttribute('aria-busy', resetPending ? 'true' : 'false');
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
            closeActiveConfirmDialog();
        }

        if (signal !== null) {
            if (!signal.aborted) {
                signal.addEventListener('abort', handleAbort, {once: true});
            }
        }
        modal.element.addEventListener('modalclose', () => {
            if (signal !== null) {
                signal.removeEventListener('abort', handleAbort);
            }
            closeActiveConfirmDialog();
        }, {once: true});

        async function handleResetSecurityKeys() {
            if (signal?.aborted || savePending || resetConfirming || resetPending) {
                return;
            }
            clearMessage(modalMessage);
            resetConfirming = true;
            syncPendingState();
            let dialog = null;
            let confirmed = false;
            try {
                dialog = createConfirmDialog({
                    message: `Reset all registered security keys for user #${user.id} (${originalLoginName})? `
                        + 'Every registered security key will be removed and the user will no longer be able '
                        + 'to use one to sign in or confirm sensitive changes. This cannot be undone.',
                    confirmLabel: 'Reset security keys',
                    cancelLabel: 'Cancel',
                });
                activeConfirmDialog = dialog;
                confirmed = await dialog.result;
            } finally {
                if (dialog !== null && activeConfirmDialog === dialog) {
                    activeConfirmDialog = null;
                }
                resetConfirming = false;
                if (!signal?.aborted) {
                    syncPendingState();
                }
            }
            if (!confirmed || signal?.aborted) {
                return;
            }
            resetPending = true;
            syncPendingState();
            try {
                await executeWithReauth(
                    () => postJson(`${RESET_WEBAUTHN_URL}?id=${user.id}`),
                    {session, credentialProvider, signal},
                );
                if (signal?.aborted) {
                    return;
                }
                showMessage(listMessage, `Security keys reset for user #${user.id}.`, 'success');
                modal.close();
            } catch (error) {
                if (signal?.aborted) {
                    return;
                }
                showMessage(modalMessage, resetErrorMessage(error));
            } finally {
                resetPending = false;
                if (!signal?.aborted) {
                    syncPendingState();
                }
            }
        }

        resetButton.addEventListener('click', () => {
            void handleResetSecurityKeys();
        });
        loginNameField.input.focus();
        cancelButton.addEventListener('click', () => modal.close());
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (savePending || resetConfirming || resetPending) {
                return;
            }
            clearMessage(modalMessage);
            const loginName = loginNameField.input.value.trim();
            const displayName = displayNameField.input.value.trim();
            const errors = {
                loginName: validateLoginName(loginName),
                displayName: validateDisplayName(displayName),
            };
            setFieldErrors({loginName: loginNameField, displayName: displayNameField}, errors);
            const validationError = errors.loginName ?? errors.displayName;
            if (validationError) {
                showMessage(modalMessage, validationError);
                return;
            }

            const accessLevel = Number(accessLevelField.input.value);
            if (!ACCESS_LEVELS.includes(accessLevel)) {
                showMessage(modalMessage, messageForStatus(400));
                return;
            }

            savePending = true;
            syncPendingState();
            try {
                const updateUser = () => postJson(
                    `${UPDATE_USER_URL}?id=${user.id}`,
                    {loginName, displayName, accessLevel},
                );
                const data = loginName !== originalLoginName
                    ? await executeWithReauth(updateUser, {session, credentialProvider, signal})
                    : await updateUser();
                if (signal?.aborted) {
                    return;
                }
                const savedUser = data?.user ?? {};
                const updatedUser = {
                    ...user,
                    ...savedUser,
                    id: user.id,
                    loginName: savedUser.loginName ?? loginName,
                    displayName: savedUser.displayName ?? displayName,
                    accessLevel: savedUser.accessLevel ?? accessLevel,
                };
                const userIndex = users.findIndex((item) => String(item.id) === String(user.id));
                if (userIndex >= 0) {
                    users[userIndex] = updatedUser;
                    renderUsers();
                }
                showMessage(listMessage, `User #${user.id} updated.`, 'success');
                modal.close();
            } catch (error) {
                if (signal?.aborted) {
                    return;
                }
                if (error instanceof ReauthError) {
                    showMessage(modalMessage, error.message);
                    return;
                }
                if (error?.status === 409) {
                    showMessage(modalMessage, messageForStatus(409, LOGIN_NAME_TAKEN_MESSAGE));
                    return;
                }
                if (error?.status === 400) {
                    const currentLoginNameError = validateLoginName(loginNameField.input.value.trim());
                    const currentDisplayNameError = validateDisplayName(displayNameField.input.value.trim());
                    const currentErrors = {
                        loginName: currentLoginNameError,
                        displayName: currentDisplayNameError,
                    };
                    setFieldErrors({loginName: loginNameField, displayName: displayNameField}, currentErrors);
                    showMessage(modalMessage, currentLoginNameError ?? currentDisplayNameError ?? messageForStatus(400));
                    return;
                }
                showMessage(modalMessage, messageForStatus(error?.status ?? 0));
            } finally {
                savePending = false;
                if (!signal?.aborted) {
                    syncPendingState();
                }
            }
        });
    }
}

function canEditUser(currentUser, user) {
    const currentUserId = currentUser?.id ?? currentUser?.userId;
    const isSelf = currentUserId !== undefined
        && user?.id !== undefined
        && String(user.id) === String(currentUserId);
    return !isSelf && Number(user?.accessLevel ?? 0) < Number(currentUser?.accessLevel ?? 0);
}

function resetErrorMessage(error) {
    if (error instanceof ReauthError) {
        return error.message;
    }
    return messageForStatus(error?.status ?? 0);
}

function createReadOnlyField(label, name, value) {
    const input = el('input', {
        className: 'field-input',
        attributes: {name, type: 'text', readonly: 'readonly', 'aria-readonly': 'true'},
    });
    input.value = String(value ?? '');
    return createControlField({
        label,
        name,
        control: input,
        className: 'field user-edit-readonly-field',
    }).wrapper;
}

function createAccessLevelField(value, actorAccessLevel) {
    const actorLevel = Number(actorAccessLevel ?? 0);
    const offeredLevels = ACCESS_LEVELS.filter((accessLevel) => accessLevel < actorLevel);
    const targetLevel = Number(value);
    if (Number.isFinite(targetLevel) && !offeredLevels.includes(targetLevel)) {
        offeredLevels.push(targetLevel);
        offeredLevels.sort((left, right) => left - right);
    }
    const input = el('select', {
        className: 'field-input',
        attributes: {name: 'accessLevel'},
        children: offeredLevels.map((accessLevel) => el('option', {
            attributes: {value: String(accessLevel)},
            children: accessLevelName(accessLevel),
        })),
    });
    input.value = String(value);
    return createControlField({label: 'Access level', name: 'accessLevel', control: input});
}

function createTableStatusRow(text) {
    return el('tr', {
        className: 'internal-admin-table-status data-table-status',
        children: el('td', {attributes: {colspan: '6'}, children: text}),
    });
}
