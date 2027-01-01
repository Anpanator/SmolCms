/**
 * Shared owner-side share-link list controller and item helpers for the
 * Settings share-links table and the Expense Calculator share-link modal.
 * The controller owns loading, client-side filtering, copy feedback, delete
 * confirmation, 404-as-deleted handling, and busy-state transitions; each
 * surface supplies its own row or item layout through callbacks. Importing
 * this module has no side effects.
 */
import {isAbortError} from './api.js';
import {el} from './dom.js';
import {messageForStatus} from './forms.js';
import {createConfirmDialog} from './modal.js';
import {
    absoluteShareLinkUrl,
    copyToClipboard,
    deleteShareLink,
    fetchShareLinks,
    shareLinkDisplayName,
} from './shareLinks.js';

export const SHARE_LINK_LOADING_MESSAGE = 'Loading share links…';

const DELETE_CONFIRM_MESSAGE = 'Delete this share link? Anyone using it will lose access immediately.';

/**
 * Creates a controller for one owner-side share-link list.
 *
 * @param {{
 *   signal?: AbortSignal|null,
 *   isStale?: () => boolean,
 *   filter?: (link: object) => boolean,
 *   isExternallyBusy?: () => boolean,
 *   onLoading?: (text: string) => void,
 *   onLinks?: (links: Array<object>) => void,
 *   onEmpty?: () => void,
 *   onLoadError?: (message: string) => void,
 *   onFeedback?: (message: string, kind: 'success'|'error') => void,
 *   onClearFeedback?: () => void,
 *   onBusyChange?: (state: {busy: boolean, confirmingDelete: boolean, deletingId: number|null}) => void,
 * }} [options]
 * @returns {{
 *   load: (loadOptions?: {force?: boolean}) => Promise<void>,
 *   addLink: (link: object) => boolean,
 *   copyLink: (link: object) => Promise<void>,
 *   confirmAndDelete: (link: object) => Promise<void>,
 *   dispose: () => void,
 *   isInactive: () => boolean,
 *   isBusy: () => boolean,
 *   refreshBusyState: () => void,
 * }}
 */
export function createShareLinkListManager({
    signal = null,
    isStale = () => false,
    filter = () => true,
    isExternallyBusy = () => false,
    onLoading = () => {},
    onLinks = () => {},
    onEmpty = () => {},
    onLoadError = () => {},
    onFeedback = () => {},
    onClearFeedback = () => {},
    onBusyChange = () => {},
} = {}) {
    let links = [];
    let loadVersion = 0;
    let loading = false;
    let confirmingDelete = false;
    let deletingId = null;
    let activeConfirmDialog = null;
    let disposed = false;

    if (signal !== null && !signal.aborted) {
        signal.addEventListener('abort', handleAbort, {once: true});
    }

    function handleAbort() {
        loadVersion++;
        loading = false;
        closeActiveConfirmDialog();
    }

    function closeActiveConfirmDialog() {
        if (activeConfirmDialog === null) {
            return;
        }
        const dialog = activeConfirmDialog;
        activeConfirmDialog = null;
        dialog.close();
    }

    function isInactive() {
        return disposed || isStale() || signal?.aborted === true;
    }

    function isBusy() {
        return confirmingDelete || deletingId !== null || isExternallyBusy();
    }

    function syncBusyState() {
        onBusyChange({
            busy: isBusy(),
            confirmingDelete,
            deletingId,
        });
    }

    function renderCurrent() {
        if (links.length === 0) {
            onEmpty();
        } else {
            onLinks([...links]);
        }
        syncBusyState();
    }

    async function load({force = false} = {}) {
        if (isInactive() || (loading && !force)) {
            return;
        }
        loading = true;
        const requestVersion = ++loadVersion;
        onLoading(SHARE_LINK_LOADING_MESSAGE);
        try {
            const loaded = await fetchShareLinks(signal);
            if (isInactive() || requestVersion !== loadVersion) {
                return;
            }
            links = loaded.filter(filter);
            renderCurrent();
        } catch (error) {
            if (isInactive() || isAbortError(error) || requestVersion !== loadVersion) {
                return;
            }
            links = [];
            onLoadError(messageForStatus(error?.status ?? 0));
        } finally {
            if (isInactive() || requestVersion === loadVersion) {
                loading = false;
            }
        }
    }

    function addLink(link) {
        if (isInactive() || !filter(link)) {
            return false;
        }
        loadVersion++;
        loading = false;
        links = [link, ...links.filter((entry) => entry.id !== link.id)];
        renderCurrent();
        return true;
    }

    async function copyLink(link) {
        if (isInactive() || (deletingId !== null && deletingId === link.id)) {
            return;
        }
        const copied = await copyToClipboard(absoluteShareLinkUrl(link.url));
        if (isInactive()) {
            return;
        }
        if (copied) {
            onFeedback('Link copied.', 'success');
        } else {
            onFeedback('Could not copy link.', 'error');
        }
    }

    async function confirmAndDelete(link) {
        if (isInactive()
            || loading
            || confirmingDelete
            || deletingId !== null
            || isExternallyBusy()) {
            return;
        }
        confirmingDelete = true;
        syncBusyState();
        let confirmed = false;
        let dialog = null;
        try {
            dialog = createConfirmDialog({
                message: DELETE_CONFIRM_MESSAGE,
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
            if (!isInactive()) {
                syncBusyState();
            }
        }
        if (!confirmed || isInactive()) {
            return;
        }

        onClearFeedback();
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
            } else if (!isInactive() && !isAbortError(error)) {
                onFeedback(messageForStatus(error?.status ?? 0), 'error');
            }
        } finally {
            deletingId = null;
            if (!isInactive() && requestVersion === loadVersion) {
                syncBusyState();
            }
        }
        if (!removed || isInactive() || requestVersion !== loadVersion) {
            return;
        }
        links = links.filter((entry) => entry.id !== link.id);
        renderCurrent();
        onFeedback('Share link deleted.', 'success');
    }

    function dispose() {
        if (disposed) {
            return;
        }
        disposed = true;
        loadVersion++;
        loading = false;
        closeActiveConfirmDialog();
        if (signal !== null) {
            signal.removeEventListener('abort', handleAbort);
        }
    }

    return {
        load,
        addLink,
        copyLink,
        confirmAndDelete,
        dispose,
        isInactive,
        isBusy,
        refreshBusyState: syncBusyState,
    };
}

/** Read-only absolute URL input shared by owner-side share-link items. */
export function createShareLinkUrlInput(link, className) {
    const displayName = shareLinkDisplayName(link);
    const urlInput = el('input', {
        className,
        attributes: {
            type: 'text',
            readonly: 'readonly',
            spellcheck: 'false',
            'aria-label': `Share link URL for ${displayName}`,
            'data-share-link-id': String(link.id),
        },
    });
    urlInput.value = absoluteShareLinkUrl(link.url);
    return urlInput;
}

/** Copy and Delete buttons wired to the shared share-link controller. */
export function createShareLinkActionButtons(link, manager, {copyClassName, deleteClassName}) {
    const copyButton = el('button', {
        className: copyClassName,
        attributes: {type: 'button', 'data-share-link-id': String(link.id)},
        children: 'Copy',
    });
    const deleteButton = el('button', {
        className: deleteClassName,
        attributes: {type: 'button', 'data-share-link-id': String(link.id)},
        children: 'Delete',
    });
    copyButton.addEventListener('click', () => {
        void manager.copyLink(link);
    });
    deleteButton.addEventListener('click', () => {
        void manager.confirmAndDelete(link);
    });
    return {copyButton, deleteButton};
}
