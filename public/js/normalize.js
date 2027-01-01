/**
 * Shared response-shape coercion and project-state normalization helpers.
 * Importing this module has no side effects.
 */

export function asArray(value) {
    return Array.isArray(value) ? value : [];
}

export function asObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value) ? value : {};
}

export function asText(value, fallback = '') {
    return typeof value === 'string' ? value : fallback;
}

/** Coerce a scalar response value to text, with nullish values as ''. */
export function asString(value) {
    return value === null || value === undefined ? '' : String(value);
}

/**
 * Normalize one state entry from a project, board, or task payload.
 *
 * @param {*} source
 * @param {number} index
 * @returns {{id: *, name: string, kind: string, position: number}}
 */
export function normalizeState(source, index) {
    const state = asObject(source);
    return {
        id: state.id,
        name: asText(state.name),
        kind: asText(state.kind).toLowerCase(),
        position: Number.isFinite(state.position) ? state.position : index,
    };
}
