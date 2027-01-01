/**
 * Client-side validation rules for faster feedback. The limits come from the
 * generated validationContract.js (see `php src/app.php --generate-validation-contract`),
 * so they cannot drift from the backend request attributes. Server validation
 * is authoritative.
 * - loginName: 1..loginNameMax characters, measured without surrounding whitespace
 * - password: passwordMin..passwordMax characters, at most passwordMaxBytes UTF-8 bytes, no NUL bytes
 * - displayName: 1..displayNameMax characters, measured without surrounding whitespace
 * - tag/category names: 1..tagNameMax characters after whitespace normalization, no commas
 * - blacklisted tags: at most blacklistedTagsMax entries of 1..tagNameMax characters
 * - share link names: 0..shareLinkNameMax characters, measured without surrounding whitespace
 * - WebAuthn credential names: 1..webauthnCredentialNameMax characters, measured without surrounding whitespace
 */
import {VALIDATION_CONTRACT} from './validationContract.js';

export const LIMITS = VALIDATION_CONTRACT.limits;

/** Min/max integer ranges for global settings, derived from request attributes. */
export const SETTING_LIMITS = VALIDATION_CONTRACT.settings;

/** @returns {string|null} error message or null when valid */
export function validateGlobalSettingValue(key, value, label = 'Value') {
    const limits = SETTING_LIMITS[key];
    if (!limits) {
        return `${label} is not a recognized setting.`;
    }
    const text = String(value ?? '').trim();
    if (!/^[0-9]+$/.test(text)) {
        return `${label} must be a whole number.`;
    }
    const number = Number(text);
    if (!Number.isSafeInteger(number) || number < limits.min || number > limits.max) {
        return `${label} must be between ${limits.min} and ${limits.max}.`;
    }
    return null;
}

/** @returns {string|null} error message or null when valid */
export function validateLoginName(loginName) {
    const value = loginName.trim();
    if (codePointLength(value) < 1) {
        return 'Login name is required.';
    }
    if (codePointLength(value) > LIMITS.loginNameMax) {
        return `Login name must be at most ${LIMITS.loginNameMax} characters.`;
    }
    return null;
}

/** @returns {string|null} error message or null when valid */
export function validatePassword(password) {
    if (codePointLength(password) < LIMITS.passwordMin) {
        return `Password must be at least ${LIMITS.passwordMin} characters.`;
    }
    if (codePointLength(password) > LIMITS.passwordMax) {
        return `Password must be at most ${LIMITS.passwordMax} characters.`;
    }
    const bytes = new TextEncoder().encode(password).length;
    if (bytes > LIMITS.passwordMaxBytes) {
        return `Password must be at most ${LIMITS.passwordMaxBytes} bytes.`;
    }
    if (password.includes('\0')) {
        return 'Password must not contain NUL bytes.';
    }
    return null;
}

/** @returns {string|null} error message or null when valid */
export function validateDisplayName(displayName) {
    const value = displayName.trim();
    if (codePointLength(value) < 1) {
        return 'Display name is required.';
    }
    if (codePointLength(value) > LIMITS.displayNameMax) {
        return `Display name must be at most ${LIMITS.displayNameMax} characters.`;
    }
    return null;
}

/** Trims a tag/category name and collapses whitespace runs like the backend. */
export function normalizeTagName(name) {
    return String(name ?? '').replace(/[\s\p{Z}]+/gu, ' ').trim();
}

/** @returns {string|null} error message or null when valid */
export function validateShareLinkName(name) {
    const value = String(name ?? '').trim();
    if (codePointLength(value) > LIMITS.shareLinkNameMax) {
        return `Name must be at most ${LIMITS.shareLinkNameMax} characters.`;
    }
    return null;
}

/** @returns {string|null} error message or null when valid */
export function validateWebAuthnCredentialName(name) {
    const value = String(name ?? '').trim();
    if (codePointLength(value) < 1) {
        return 'Security key name is required.';
    }
    if (codePointLength(value) > LIMITS.webauthnCredentialNameMax) {
        return `Security key name must be at most ${LIMITS.webauthnCredentialNameMax} characters.`;
    }
    return null;
}

/** @returns {string|null} error message or null when valid */
export function validateTagName(name) {
    return validateNormalizedName(name, 'Tag name');
}

/** Splits and normalizes a comma-separated blacklist, keeping first spelling of duplicates. */
export function normalizeBlacklistedTags(value) {
    const tags = [];
    const seen = new Set();
    for (const raw of String(value ?? '').split(',')) {
        const tag = normalizeTagName(raw);
        if (tag === '') {
            continue;
        }
        const key = tag.toLowerCase();
        if (seen.has(key)) {
            continue;
        }
        seen.add(key);
        tags.push(tag);
    }
    return tags;
}

/** @returns {string|null} error message or null when valid */
export function validateBlacklistedTags(value) {
    const tags = String(value ?? '')
        .split(',')
        .map(normalizeTagName)
        .filter((tag) => tag !== '');
    if (tags.length > LIMITS.blacklistedTagsMax) {
        return `At most ${LIMITS.blacklistedTagsMax} blacklisted tags are allowed.`;
    }
    if (tags.some((tag) => codePointLength(tag) > LIMITS.tagNameMax)) {
        return `Each blacklisted tag must be at most ${LIMITS.tagNameMax} characters.`;
    }
    return null;
}

/** @returns {string|null} error message or null when valid */
export function validateTagCategoryName(name) {
    return validateNormalizedName(name, 'Category name');
}

/** @returns {string|null} error message or null when valid */
export function validateCalculationTitle(title) {
    const value = String(title ?? '').trim();
    if (codePointLength(value) < 1) {
        return 'Title is required.';
    }
    if (codePointLength(value) > LIMITS.calculationTitleMax) {
        return `Title must be at most ${LIMITS.calculationTitleMax} characters.`;
    }
    return null;
}

function validateNormalizedName(name, label) {
    const value = normalizeTagName(name);
    if (codePointLength(value) === 0) {
        return `${label} is required.`;
    }
    if (codePointLength(value) > LIMITS.tagNameMax) {
        return `${label} must be at most ${LIMITS.tagNameMax} characters.`;
    }
    if (value.includes(',')) {
        return `${label} must not contain a comma.`;
    }
    return null;
}

function codePointLength(value) {
    return Array.from(value).length;
}

/** @returns {string|null} error message or null when valid */
export function validatePasswordMatch(password, passwordRepeat) {
    if (password !== passwordRepeat) {
        return 'Passwords do not match.';
    }
    return null;
}
