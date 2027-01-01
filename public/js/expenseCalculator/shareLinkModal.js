/**
 * Owner-side share-link management modal for one expense calculation.
 * Importing this module has no side effects.
 */
import {isAbortError} from '../api.js';
import {el} from '../dom.js';
import {parsePositiveIdNumber} from '../ids.js';
import {
    clearMessage,
    createControlField,
    createField,
    createMessageBox,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {createModal} from '../modal.js';
import {
    createShareLinkActionButtons,
    createShareLinkListManager,
    createShareLinkUrlInput,
    SHARE_LINK_LOADING_MESSAGE,
} from '../shareLinkList.js';
import {
    createShareLink,
    formatShareLinkTimestamp,
    SHARE_LINK_LABELS,
    shareLinkDisplayName,
    shareLinkLastUsedLabel,
    shareLinkValidityLabel,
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
    const calculationId = parsePositiveIdNumber(calculation?.id);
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
        children: SHARE_LINK_LOADING_MESSAGE,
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
    let submitting = false;

    const manager = createShareLinkListManager({
        signal,
        isStale,
        filter: (link) => link.page === PAGE_KEY && link.parameters.calculation === calculationKey,
        isExternallyBusy: () => submitting,
        onLoading(text) {
            clearMessage(listMessage);
            listStatus.hidden = false;
            listStatus.textContent = text;
            listEmpty.hidden = true;
            linkList.hidden = true;
            linkList.replaceChildren();
        },
        onLinks(links) {
            clearMessage(listMessage);
            listStatus.hidden = true;
            listEmpty.hidden = true;
            linkList.hidden = false;
            linkList.replaceChildren(...links.map(buildLinkItem));
        },
        onEmpty() {
            listStatus.hidden = true;
            linkList.hidden = true;
            linkList.replaceChildren();
            listEmpty.hidden = false;
        },
        onLoadError(errorText) {
            listStatus.hidden = true;
            listEmpty.hidden = true;
            linkList.hidden = true;
            linkList.replaceChildren();
            showMessage(listMessage, errorText);
        },
        onFeedback(text, kind) {
            showMessage(feedbackMessage, text, kind);
        },
        onClearFeedback() {
            clearMessage(feedbackMessage);
        },
        onBusyChange({busy}) {
            generateButton.disabled = busy;
            for (const button of linkList.querySelectorAll('.expense-calculator-share-link-delete')) {
                button.disabled = busy;
            }
        },
    });

    function handleAbort() {
        modal.close();
    }

    modal.element.addEventListener('modalclose', () => {
        closed = true;
        manager.dispose();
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
        void manager.load();
    }

    return {element: modal.element, close: modal.close};

    function buildLinkItem(link) {
        const displayName = shareLinkDisplayName(link);
        const {copyButton, deleteButton} = createShareLinkActionButtons(link, manager, {
            copyClassName: 'button expense-calculator-share-link-copy',
            deleteClassName: 'button button--danger expense-calculator-share-link-delete',
        });
        const meta = el('dl', {
            className: 'expense-calculator-share-link-meta',
            children: [
                createMetaItem('created', SHARE_LINK_LABELS.created, formatShareLinkTimestamp(link.createdAt)),
                createMetaItem('validity', SHARE_LINK_LABELS.validity, shareLinkValidityLabel(link)),
                createMetaItem('lastUsed', SHARE_LINK_LABELS.lastUsed, shareLinkLastUsedLabel(link)),
                createMetaItem('useCount', SHARE_LINK_LABELS.useCount, String(link.useCount)),
            ],
        });
        const urlInput = createShareLinkUrlInput(link, 'field-input expense-calculator-share-link-url');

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
        if (closed || isStale() || signal?.aborted === true || manager.isBusy()) {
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
        manager.refreshBusyState();
        try {
            const created = await createShareLink(payload);
            if (closed || isStale() || signal?.aborted === true) {
                return;
            }
            if (!manager.addLink(created)) {
                await manager.load({force: true});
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
                manager.refreshBusyState();
            }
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
