/**
 * Owner-side share-link management modal for one expense calculation.
 * Importing this module has no side effects.
 */
import {isAbortError} from '../api.js';
import {el} from '../dom.js';
import {
    clearMessage,
    createControlField,
    createField,
    createMessageBox,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {createConfirmDialog, createModal} from '../modal.js';
import {
    absoluteShareLinkUrl,
    copyToClipboard,
    createShareLink,
    deleteShareLink,
    fetchShareLinks,
    formatShareLinkTimestamp,
} from '../shareLinks.js';
import {LIMITS, validateShareLinkName} from '../validation.js';

const PAGE_KEY = 'expense_calculator';
let nextShareLinkModalTitleId = 1;

/**
 * Opens the share-link management dialog for one calculation.
 *
 * @param {{
 *   calculation: {id: number, title: string},
 *   signal?: AbortSignal|null,
 *   isStale?: () => boolean,
 *   onClose?: () => void,
 * }} options
 * @returns {{element: HTMLDivElement, close: () => void}}
 */
export function openShareLinkModal({
    calculation,
    signal = null,
    isStale = () => false,
    onClose = () => {},
} = {}) {
    const calculationId = positiveId(calculation?.id);
    const calculationKey = calculationId === null ? '' : String(calculationId);
    const titleId = `share-link-modal-title-${nextShareLinkModalTitleId++}`;
    const titleText = `Share calculation – ${String(calculation?.title ?? '')}`;

    const feedbackMessage = createMessageBox();
    feedbackMessage.dataset.shareLinkFeedback = 'action';
    const listMessage = createMessageBox();
    listMessage.dataset.shareLinkFeedback = 'list';

    const listStatus = el('p', {
        className: 'expense-calculator-share-link-status',
        attributes: {role: 'status'},
        children: 'Loading share links…',
    });
    const listEmpty = el('p', {
        className: 'expense-calculator-share-link-empty',
        attributes: {hidden: 'hidden'},
        children: 'No active share links for this calculation.',
    });
    const linkList = el('ul', {
        className: 'expense-calculator-share-link-list',
        attributes: {hidden: 'hidden'},
    });
    const linksSection = el('section', {
        className: 'expense-calculator-share-link-section expense-calculator-share-link-existing',
        attributes: {'aria-label': 'Active share links'},
        children: [
            el('h3', {
                className: 'expense-calculator-share-link-section-title',
                children: 'Active links',
            }),
            listMessage,
            listStatus,
            listEmpty,
            linkList,
        ],
    });

    const nameField = createField({label: 'Name (optional)', name: 'shareLinkName'});
    nameField.input.maxLength = LIMITS.shareLinkNameMax;
    nameField.input.setAttribute('autocomplete', 'off');

    const validitySelect = el('select', {
        className: 'field-input',
        attributes: {name: 'validity'},
        children: [
            el('option', {attributes: {value: 'day'}, children: '1 day'}),
            el('option', {attributes: {value: 'permanent'}, children: 'Permanent'}),
        ],
    });
    validitySelect.value = 'day';
    const validityField = createControlField({
        label: 'Validity',
        name: 'validity',
        control: validitySelect,
    });

    const cancelButton = el('button', {
        className: 'button modal-cancel expense-calculator-share-link-cancel',
        attributes: {type: 'button'},
        children: 'Cancel',
    });
    const generateButton = el('button', {
        className: 'button button--primary expense-calculator-share-link-generate',
        attributes: {type: 'submit'},
        children: 'Generate share link',
    });
    const form = el('form', {
        className: 'form expense-calculator-share-link-form',
        attributes: {novalidate: 'novalidate', 'aria-label': 'Generate share link'},
        children: [
            el('h3', {
                className: 'expense-calculator-share-link-section-title',
                children: 'Generate a new link',
            }),
            nameField.wrapper,
            validityField.wrapper,
            el('div', {
                className: 'modal-actions expense-calculator-share-link-actions',
                children: [cancelButton, generateButton],
            }),
        ],
    });
    const panel = el('div', {
        className: 'expense-calculator-share-link-panel',
        children: [
            el('h2', {
                className: 'modal-title expense-calculator-share-link-title',
                attributes: {id: titleId},
                children: titleText,
            }),
            feedbackMessage,
            linksSection,
            form,
        ],
    });
    const modal = createModal({content: panel, labelledBy: titleId});

    let closed = false;
    let links = [];
    let listVersion = 0;
    let submitting = false;
    let deletingId = null;
    let confirmingDelete = false;
    let activeConfirmDialog = null;

    function handleAbort() {
        modal.close();
    }

    function closeActiveConfirmDialog() {
        if (activeConfirmDialog === null) {
            return;
        }
        const dialog = activeConfirmDialog;
        activeConfirmDialog = null;
        dialog.close();
    }

    modal.element.addEventListener('modalclose', () => {
        closed = true;
        listVersion++;
        closeActiveConfirmDialog();
        if (signal !== null) {
            signal.removeEventListener('abort', handleAbort);
        }
        onClose();
    }, {once: true});

    cancelButton.addEventListener('click', () => modal.close());
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        void submitGenerate();
    });

    if (signal !== null) {
        if (signal.aborted) {
            modal.close();
        } else {
            signal.addEventListener('abort', handleAbort, {once: true});
        }
    }
    if (!closed) {
        void loadLinks();
    }

    return {element: modal.element, close: modal.close};

    function syncBusyState() {
        const busy = submitting || deletingId !== null || confirmingDelete;
        generateButton.disabled = busy;
        for (const button of linkList.querySelectorAll('.expense-calculator-share-link-delete')) {
            button.disabled = busy;
        }
    }

    async function loadLinks() {
        if (closed || isStale() || signal?.aborted === true) {
            return;
        }
        const requestVersion = ++listVersion;
        clearMessage(listMessage);
        listStatus.hidden = false;
        listStatus.textContent = 'Loading share links…';
        listEmpty.hidden = true;
        linkList.hidden = true;
        linkList.replaceChildren();
        try {
            const loaded = await fetchShareLinks(signal);
            if (closed
                || isStale()
                || signal?.aborted === true
                || requestVersion !== listVersion) {
                return;
            }
            links = loaded.filter((link) => (
                link.page === PAGE_KEY
                && link.parameters.calculation === calculationKey
            ));
            listStatus.hidden = true;
            renderLinks();
        } catch (error) {
            if (closed
                || isStale()
                || signal?.aborted === true
                || requestVersion !== listVersion
                || isAbortError(error)) {
                return;
            }
            listStatus.hidden = true;
            listEmpty.hidden = true;
            linkList.hidden = true;
            linkList.replaceChildren();
            showMessage(listMessage, messageForStatus(error?.status ?? 0));
        }
    }

    function renderLinks() {
        if (links.length === 0) {
            linkList.hidden = true;
            linkList.replaceChildren();
            listEmpty.hidden = false;
            syncBusyState();
            return;
        }
        listEmpty.hidden = true;
        linkList.hidden = false;
        linkList.replaceChildren(...links.map(buildLinkItem));
        syncBusyState();
    }

    function buildLinkItem(link) {
        const displayName = link.name === null ? 'Unnamed' : link.name;
        const absoluteUrl = absoluteShareLinkUrl(link.url);
        const copyButton = el('button', {
            className: 'button expense-calculator-share-link-copy',
            attributes: {type: 'button', 'data-share-link-id': String(link.id)},
            children: 'Copy',
        });
        const deleteButton = el('button', {
            className: 'button button--danger expense-calculator-share-link-delete',
            attributes: {type: 'button', 'data-share-link-id': String(link.id)},
            children: 'Delete',
        });
        copyButton.addEventListener('click', () => {
            void copyLink(link);
        });
        deleteButton.addEventListener('click', () => {
            void confirmAndDelete(link);
        });

        const validity = link.permanent
            ? 'Permanent'
            : formatShareLinkTimestamp(link.expiresAt);
        const lastUsed = link.lastUsedAt === null
            ? 'Never'
            : formatShareLinkTimestamp(link.lastUsedAt);
        const meta = el('dl', {
            className: 'expense-calculator-share-link-meta',
            children: [
                createMetaItem('created', 'Created', formatShareLinkTimestamp(link.createdAt)),
                createMetaItem('validity', 'Validity', validity),
                createMetaItem('lastUsed', 'Last used', lastUsed),
                createMetaItem('useCount', 'Use count', String(link.useCount)),
            ],
        });
        const urlInput = el('input', {
            className: 'field-input expense-calculator-share-link-url',
            attributes: {
                type: 'text',
                readonly: 'readonly',
                spellcheck: 'false',
                'aria-label': `Share link URL for ${displayName}`,
                'data-share-link-id': String(link.id),
            },
        });
        urlInput.value = absoluteUrl;

        return el('li', {
            className: 'expense-calculator-share-link-item',
            attributes: {'data-share-link-id': String(link.id)},
            children: [
                el('div', {
                    className: 'expense-calculator-share-link-item-header',
                    children: [
                        el('h4', {
                            className: 'expense-calculator-share-link-name',
                            children: displayName,
                        }),
                        el('div', {
                            className: 'expense-calculator-share-link-row-actions',
                            children: [copyButton, deleteButton],
                        }),
                    ],
                }),
                meta,
                urlInput,
            ],
        });
    }

    async function submitGenerate() {
        if (closed
            || isStale()
            || signal?.aborted === true
            || submitting
            || deletingId !== null
            || confirmingDelete) {
            return;
        }
        clearMessage(feedbackMessage);
        const rawName = nameField.input.value;
        const nameError = validateShareLinkName(rawName);
        setFieldErrors({shareLinkName: nameField}, {shareLinkName: nameError});
        if (nameError !== null) {
            return;
        }

        const trimmedName = rawName.trim();
        const payload = {
            page: PAGE_KEY,
            parameters: {calculation: calculationKey},
            permanent: validitySelect.value === 'permanent',
        };
        if (trimmedName !== '') {
            payload.name = trimmedName;
        }

        submitting = true;
        syncBusyState();
        try {
            const created = await createShareLink(payload);
            if (closed || isStale() || signal?.aborted === true) {
                return;
            }
            if (created.page === PAGE_KEY && created.parameters.calculation === calculationKey) {
                listVersion++;
                clearMessage(listMessage);
                listStatus.hidden = true;
                links = [created, ...links.filter((link) => link.id !== created.id)];
                renderLinks();
            } else {
                await loadLinks();
            }
            nameField.input.value = '';
            setFieldErrors({shareLinkName: nameField}, {shareLinkName: null});
            validitySelect.value = 'day';
            showMessage(feedbackMessage, 'Share link created.', 'success');
        } catch (error) {
            if (closed || isStale() || signal?.aborted === true || isAbortError(error)) {
                return;
            }
            showMessage(feedbackMessage, messageForStatus(error?.status ?? 0));
        } finally {
            submitting = false;
            if (!closed && !isStale()) {
                syncBusyState();
            }
        }
    }

    async function confirmAndDelete(link) {
        if (closed
            || isStale()
            || signal?.aborted === true
            || submitting
            || deletingId !== null
            || confirmingDelete) {
            return;
        }
        confirmingDelete = true;
        syncBusyState();
        let confirmed = false;
        let dialog = null;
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
            if (!closed && !isStale()) {
                syncBusyState();
            }
        }
        if (!confirmed || closed || isStale() || signal?.aborted === true) {
            return;
        }

        clearMessage(feedbackMessage);
        deletingId = link.id;
        syncBusyState();
        let removed = false;
        try {
            await deleteShareLink(link.id);
            removed = true;
        } catch (error) {
            if (error?.status === 404) {
                removed = true;
            } else if (!closed
                && !isStale()
                && signal?.aborted !== true
                && !isAbortError(error)) {
                showMessage(feedbackMessage, messageForStatus(error?.status ?? 0));
            }
        } finally {
            deletingId = null;
            if (!closed && !isStale()) {
                syncBusyState();
            }
        }
        if (!removed || closed || isStale() || signal?.aborted === true) {
            return;
        }
        links = links.filter((entry) => entry.id !== link.id);
        renderLinks();
        showMessage(feedbackMessage, 'Share link deleted.', 'success');
    }

    async function copyLink(link) {
        let copied = false;
        try {
            copied = await copyToClipboard(absoluteShareLinkUrl(link.url));
        } catch {
            copied = false;
        }
        if (closed || isStale() || signal?.aborted === true) {
            return;
        }
        if (copied) {
            showMessage(feedbackMessage, 'Link copied.', 'success');
        } else {
            showMessage(feedbackMessage, 'Could not copy link.', 'error');
        }
    }
}

function createMetaItem(field, label, value) {
    return el('div', {
        className: 'expense-calculator-share-link-field',
        attributes: {'data-field': field},
        children: [
            el('dt', {children: label}),
            el('dd', {children: value}),
        ],
    });
}

function positiveId(value) {
    return Number.isSafeInteger(value) && value > 0 ? value : null;
}
