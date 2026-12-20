/**
 * Shared light/dark theme values and root-element application.
 * Importing this module has no side effects.
 */
export const LIGHT_THEME = 'light';
export const DARK_THEME = 'dark';
export const THEMES = Object.freeze([LIGHT_THEME, DARK_THEME]);

export function isTheme(value) {
    return value === LIGHT_THEME || value === DARK_THEME;
}

/** Missing, legacy, and unknown values always use the unchanged light theme. */
export function normalizeTheme(value) {
    return isTheme(value) ? value : LIGHT_THEME;
}

/**
 * Apply a theme to the document root. The light value intentionally has no
 * palette override of its own; it selects the original `:root` declarations.
 *
 * @param {*} theme
 * @param {HTMLElement} [root]
 * @returns {string} the normalized theme that was applied
 */
export function applyTheme(theme, root = document.documentElement) {
    const normalized = normalizeTheme(theme);
    root.dataset.theme = normalized;
    root.style.colorScheme = normalized;
    return normalized;
}

/** Reset the root to the anonymous/default light presentation. */
export function resetTheme(root = document.documentElement) {
    return applyTheme(LIGHT_THEME, root);
}
