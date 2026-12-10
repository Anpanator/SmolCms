/**
 * Helpers for tag-name lists returned by the API. Importing this module has
 * no side effects.
 */

/**
 * Keeps the order of the input and removes empty and duplicate names.
 *
 * @param {unknown} values
 * @returns {string[]}
 */
export function uniqueTagNames(values) {
    if (!Array.isArray(values)) {
        return [];
    }
    return [...new Set(values.filter((tag) => typeof tag === 'string' && tag.trim() !== ''))];
}

/**
 * Deduplicates tag names and sorts them for stable display.
 *
 * @param {unknown} values
 * @returns {string[]}
 */
export function sortedUniqueTags(values) {
    return uniqueTagNames(values).sort((left, right) => left.localeCompare(right));
}
