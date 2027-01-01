/**
 * Normalizers and small shared helpers for the project administration pages.
 * The API returns entity-shaped JSON; these helpers keep the views tolerant of
 * the exact field casing and of flat versus nested detail payloads.
 * Importing this module has no side effects.
 */
import {messageForStatus, showMessage} from '../forms.js';
import {parsePositiveId} from '../ids.js';
import {asArray, asString} from '../normalize.js';

/** Operation-specific fallback for project conflicts, which have no typed body. */
export const PROJECT_CONFLICT_MESSAGE = 'This change conflicts with the current project data.';

const MANDATORY_STATE_KINDS = new Set(['todo', 'wip', 'done', 'rejected']);

/** @returns {{owned: Array<*>, assigned: Array<*>}} */
export function normalizeProjectList(data) {
    return {
        owned: asArray(data?.owned),
        assigned: asArray(data?.assigned),
    };
}

/**
 * Normalizes `GET /api/projects/{id}`. Accepts `{project, members, states,
 * fields, isOwner}` as well as a flat project object with those arrays on it.
 */
export function normalizeProjectDetail(data) {
    const body = data !== null && typeof data === 'object' ? data : {};
    const project = body.project !== null && typeof body.project === 'object'
        ? body.project
        : body;
    const members = asArray(body.members ?? project.members);
    const states = [...asArray(body.states ?? project.states)].sort(comparePosition);
    const fields = [...asArray(body.fields ?? project.fields)].sort(comparePosition);
    const isOwner = typeof body.isOwner === 'boolean'
        ? body.isOwner
        : typeof body.is_owner === 'boolean'
            ? body.is_owner
            : typeof project.isOwner === 'boolean' ? project.isOwner : null;

    return {project, members, states, fields, isOwner};
}

function comparePosition(a, b) {
    const first = Number(a?.position ?? 0);
    const second = Number(b?.position ?? 0);
    return (Number.isFinite(first) ? first : 0) - (Number.isFinite(second) ? second : 0);
}

/** Extract the numeric project ID from a project-shaped object. */
export function projectIdOf(project) {
    return parsePositiveId(project?.id ?? project?.projectId ?? project?.project_id);
}

/** Mandatory states come from their kind; a `mandatory` flag is also honoured. */
export function stateIsMandatory(state) {
    return state?.mandatory === true
        || MANDATORY_STATE_KINDS.has(String(state?.kind ?? '').toLowerCase());
}

export function fieldTypeOf(field) {
    const type = String(field?.type ?? field?.fieldType ?? field?.field_type ?? 'text').toLowerCase();
    return ['text', 'number', 'date', 'select', 'checkbox'].includes(type) ? type : 'text';
}

/** Field options may arrive as a comma-separated string or as a list. */
export function fieldOptionsOf(field) {
    return splitOptions(field?.options ?? field?.fieldOptions ?? field?.field_options);
}

export function splitOptions(value) {
    if (Array.isArray(value)) {
        return value.map((option) => asString(option).trim()).filter((option) => option !== '');
    }
    return asString(value).split(',').map((option) => option.trim()).filter((option) => option !== '');
}

/** Numeric user ID of a member: user objects expose `id`, membership rows `userId`. */
export function memberUserId(member) {
    if (typeof member === 'number' || typeof member === 'string') {
        return parsePositiveId(member);
    }
    return parsePositiveId(member?.userId ?? member?.user?.id ?? member?.id);
}

/** Human label for a member (display name preferred, then login name). */
export function memberLabel(member) {
    if (typeof member === 'number' || typeof member === 'string') {
        const userId = parsePositiveId(member);
        return userId === null ? 'Unknown user' : `User #${userId}`;
    }
    const label = asString(
        member?.displayName
        ?? member?.loginName
        ?? member?.user?.displayName
        ?? member?.user?.loginName,
    ).trim();
    if (label !== '') {
        return label;
    }
    const userId = memberUserId(member);
    return userId === null ? 'Unknown user' : `User #${userId}`;
}

/**
 * Normalizes a task search result. Project IDs are the per-project
 * `{taskShort}-{sequence}` values; states are the task's state names.
 */
export function normalizeTask(task) {
    const body = task !== null && typeof task === 'object' ? task : {};
    const memberships = asArray(body.projects ?? body.memberships ?? body.projectMemberships);
    const projectIds = unique([
        ...toTextList(body.projectIds ?? body.projectIdValues ?? body.project_ids),
        ...toTextList(body.projectIdValue === undefined ? [] : [body.projectIdValue]),
        ...memberships.map(membershipProjectId),
    ]);
    const states = unique([
        ...toTextList(body.states ?? body.stateNames ?? body.state_names),
        ...toTextList(body.stateName === undefined ? [] : [body.stateName]),
        ...memberships.map(membershipStateName),
        ...(typeof body.state === 'string' ? [body.state] : []),
    ]).filter((state) => state !== '');

    return {
        id: parsePositiveId(body.id ?? body.taskId),
        title: asString(body.title),
        description: asString(body.description),
        priority: asString(body.priority),
        created: asString(body.created ?? body.createdAt ?? body.created_at),
        projectIds,
        states,
    };
}

function membershipProjectId(membership) {
    if (membership === null || typeof membership !== 'object') {
        return asString(membership).trim();
    }
    return asString(
        membership.projectIdValue
        ?? membership.project_id_value
        ?? membership.projectId
        ?? membership.project_id
        ?? membership.project?.projectIdValue
        ?? membership.project?.id
        ?? membership.id,
    ).trim();
}

function membershipStateName(membership) {
    if (membership === null || typeof membership !== 'object') {
        return '';
    }
    const state = membership.state;
    if (state !== null && typeof state === 'object') {
        return asString(state.name ?? state.stateName ?? state.state_name).trim();
    }
    return asString(state ?? membership.stateName ?? membership.state_name).trim();
}

function toTextList(value) {
    if (!Array.isArray(value)) {
        return [];
    }
    return value.map((entry) => {
        if (entry !== null && typeof entry === 'object') {
            return asString(entry.name ?? entry.value ?? entry.projectIdValue ?? entry.project_id_value).trim();
        }
        return asString(entry).trim();
    });
}

function unique(values) {
    return [...new Set(values.filter((value) => value !== ''))];
}

/**
 * Shows an API failure in `messageBox`. The session layer owns 401 redirects;
 * project callers pass an operation-specific conflict message for 409s.
 */
export function handleApiError(error, messageBox, conflictMessage = PROJECT_CONFLICT_MESSAGE) {
    showMessage(messageBox, messageForStatus(error?.status ?? 0, conflictMessage));
}
