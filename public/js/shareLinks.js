/**
 * Shared owner-side share-link API helpers, strict normalizers, and display
 * utilities. Importing this module has no side effects. Share links are always
 * stored and exchanged as relative page paths; absolute URLs are built from
 * the current browser origin only when displaying or copying them.
 */
import {get, postJson, request} from './api.js';
import {parsePositiveIdNumber} from './ids.js';
import {projectApiPath, RoutePath} from './routes.js';

const EXPENSE_CALCULATOR_PAGE = 'expense_calculator';
const MAX_PARAMETERS = 10;
const MAX_PARAMETER_KEY_LENGTH = 100;
const MAX_PARAMETER_VALUE_LENGTH = 1000;

/**
 * Strictly normalizes one share-link payload. Unknown fields (such as owner or
 * signing data) are dropped. Returns null when any expected field is invalid.
 */
export function normalizeShareLink(value) {
    if (!isPlainObject(value)) {
        return null;
    }
    const id = parsePositiveIdNumber(value.id);
    if (id === null) {
        return null;
    }
    if (typeof value.publicId !== 'string' || value.publicId === '') {
        return null;
    }
    if (typeof value.page !== 'string' || value.page === '') {
        return null;
    }
    const parameters = normalizeParameters(value.parameters);
    if (parameters === null) {
        return null;
    }
    if (value.name !== null && typeof value.name !== 'string') {
        return null;
    }
    if (typeof value.createdAt !== 'string' || value.createdAt === '') {
        return null;
    }
    if (value.expiresAt !== null && (typeof value.expiresAt !== 'string' || value.expiresAt === '')) {
        return null;
    }
    if (typeof value.permanent !== 'boolean') {
        return null;
    }
    if (value.permanent !== (value.expiresAt === null)) {
        return null;
    }
    if (value.lastUsedAt !== null && (typeof value.lastUsedAt !== 'string' || value.lastUsedAt === '')) {
        return null;
    }
    if (!Number.isSafeInteger(value.useCount) || value.useCount < 0) {
        return null;
    }
    if (!isRelativePageUrl(value.url)) {
        return null;
    }

    const name = typeof value.name === 'string' && value.name.trim() === '' ? null : value.name;
    return {
        id,
        publicId: value.publicId,
        page: value.page,
        parameters,
        name,
        createdAt: value.createdAt,
        expiresAt: value.expiresAt,
        permanent: value.permanent,
        lastUsedAt: value.lastUsedAt,
        useCount: value.useCount,
        url: value.url,
    };
}

/**
 * Normalizes the list envelope returned by GET /api/share-links. Returns null
 * for a malformed envelope and ignores individual invalid entries.
 */
export function normalizeShareLinksResponse(data) {
    if (!isPlainObject(data) || !Array.isArray(data.shareLinks)) {
        return null;
    }
    return data.shareLinks
        .map(normalizeShareLink)
        .filter((link) => link !== null);
}

/** Fetches all active share links for the current user. */
export async function fetchShareLinks(signal = null) {
    const data = await get(RoutePath.API_SHARE_LINKS, {signal});
    const links = normalizeShareLinksResponse(data);
    if (links === null) {
        throw new Error('The server returned an invalid share links response.');
    }
    return links;
}

/** Creates one share link and returns its strict normalized payload. */
export async function createShareLink(payload, options = {}) {
    const data = await postJson(RoutePath.API_SHARE_LINKS_POST, payload, options);
    const link = normalizeShareLink(data?.shareLink);
    if (link === null) {
        throw new Error('The server returned an invalid share link response.');
    }
    return link;
}

/** Deletes one owner-scoped share link. */
export async function deleteShareLink(shareLinkId, options = {}) {
    const id = parsePositiveIdNumber(shareLinkId);
    if (id === null) {
        throw new TypeError('Share link ID must be a positive integer.');
    }
    await request(projectApiPath(RoutePath.API_SHARE_LINK_DELETE, {shareLinkId: id}), {
        ...options,
        method: 'DELETE',
    });
}

/**
 * Builds the display/copy absolute URL from the current browser origin. The
 * stored and returned URL stays relative so links survive domain changes.
 */
export function absoluteShareLinkUrl(url) {
    const relative = typeof url === 'string' ? url : '';
    try {
        return new URL(relative, window.location.origin).href;
    } catch {
        // Opaque origins such as file:// serialize location.origin as "null".
        return new URL(relative, window.location.href).href;
    }
}

/** Human-readable page/target label for a share-link entry. */
export function shareLinkTargetLabel(link) {
    const page = typeof link?.page === 'string' ? link.page : '';
    const parameters = isPlainObject(link?.parameters) ? link.parameters : {};
    const entries = Object.entries(parameters)
        .filter(([, value]) => typeof value === 'string')
        .sort(([left], [right]) => left.localeCompare(right));

    if (page === EXPENSE_CALCULATOR_PAGE) {
        const calculation = parameters.calculation;
        return typeof calculation === 'string' && calculation !== ''
            ? `Expense Calculator / Calculation #${calculation}`
            : 'Expense Calculator';
    }
    if (page === '') {
        return entries.length === 0
            ? 'Unknown target'
            : entries.map(([key, value]) => `${key}=${value}`).join(', ');
    }
    if (entries.length === 0) {
        return page;
    }
    return `${page} (${entries.map(([key, value]) => `${key}=${value}`).join(', ')})`;
}

/** Formats a stored SQL timestamp for display; invalid/missing values are blank. */
export function formatShareLinkTimestamp(value) {
    return typeof value === 'string' ? value.trim() : '';
}

/** Shared display labels for owner-side share-link lists. */
export const SHARE_LINK_LABELS = Object.freeze({
    unnamed: 'Unnamed',
    permanent: 'Permanent',
    never: 'Never',
    created: 'Created',
    validity: 'Validity',
    lastUsed: 'Last used',
    useCount: 'Use count',
});

/** Display name for a share link, falling back to `Unnamed`. */
export function shareLinkDisplayName(link) {
    return link?.name ?? SHARE_LINK_LABELS.unnamed;
}

/** Validity display text for a share link. */
export function shareLinkValidityLabel(link) {
    if (link?.permanent === true || link?.expiresAt === null) {
        return SHARE_LINK_LABELS.permanent;
    }
    return formatShareLinkTimestamp(link?.expiresAt);
}

/** Last-used display text for a share link. */
export function shareLinkLastUsedLabel(link) {
    if (link?.lastUsedAt === null || link?.lastUsedAt === undefined) {
        return SHARE_LINK_LABELS.never;
    }
    return formatShareLinkTimestamp(link.lastUsedAt);
}

/**
 * Copies text through the Clipboard API. Resolves to true on success and false
 * when the API is unavailable or rejects, never rejecting itself.
 */
export async function copyToClipboard(text) {
    try {
        const clipboard = globalThis.navigator?.clipboard;
        if (clipboard === null || clipboard === undefined
            || typeof clipboard.writeText !== 'function') {
            return false;
        }
        await clipboard.writeText(String(text ?? ''));
        return true;
    } catch {
        return false;
    }
}

function normalizeParameters(value) {
    if (!isPlainObject(value)) {
        return null;
    }
    const entries = Object.entries(value);
    if (entries.length > MAX_PARAMETERS) {
        return null;
    }
    const normalized = {};
    for (const [key, item] of entries) {
        if (key === ''
            || Array.from(key).length > MAX_PARAMETER_KEY_LENGTH
            || typeof item !== 'string'
            || item === ''
            || Array.from(item).length > MAX_PARAMETER_VALUE_LENGTH) {
            return null;
        }
        normalized[key] = item;
    }
    return normalized;
}

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isRelativePageUrl(value) {
    return typeof value === 'string'
        && value.startsWith('/')
        && !value.startsWith('//')
        && !value.includes('\\')
        && !/[\u0000-\u001f\u007f]/.test(value);
}
