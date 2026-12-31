/** Static project API description served from public/. */
export const PROJECT_API_SPEC_HREF = '/public/openapi/projects.json';

/** Client-side mirror of the paths in src/Data/Constant/RouteEnum.php. */
export const RoutePath = Object.freeze({
    START_PAGE: '/',
    HEALTHZ: '/healthz',
    CLIENT_IP: '/client-ip',
    LOGIN: '/login',
    LOGIN_POST: '/login',
    LOGOUT: '/logout',
    REGISTER: '/register',
    REGISTER_POST: '/register',
    SETTINGS: '/settings',
    SETTINGS_POST: '/settings',
    USER_PROFILE: '/user',
    UPLOAD_IMAGE: '/upload-image',
    UPLOAD_IMAGE_POST: '/upload-image',
    UPLOAD_IMAGE_OPTIONS: '/upload-image',
    IMAGE_DISPLAY: '/image',
    IMAGE_REVIEW: '/review',
    TAGS_PAGE: '/tags',
    TAG_QUEUE: '/tag-queue',
    DELETE_QUEUE: '/delete-queue',
    TAGME_QUEUE: '/tagme',
    USER_MANAGEMENT: '/users',
    AUDIT_LOG: '/audit-log',
    GLOBAL_SETTINGS: '/internal/settings',
    API_SESSION: '/api/session',
    API_SESSION_QUICK_TAGS: '/api/session/quick-tags',
    API_LOGIN_WEBAUTHN_OPTIONS: '/api/login/webauthn/options',
    API_LOGIN_WEBAUTHN: '/api/login/webauthn',
    API_REAUTH_OPTIONS: '/api/reauth/options',
    API_REAUTH: '/api/reauth',
    API_IMAGES: '/api/images',
    API_IMAGE_DETAIL: '/api/image/detail',
    API_IMAGE_NEIGHBOR: '/api/image/neighbor',
    API_TAGS: '/api/tags',
    API_TAGS_POST: '/api/tags',
    API_TAGS_QUICK: '/api/tags/quick',
    API_TAG_SUGGEST: '/api/tags/suggest',
    API_TAG_CATEGORIES: '/api/tag-categories',
    API_TAG_CATEGORIES_POST: '/api/tag-categories',
    API_TAG_DELETE: '/api/tags/delete',
    API_IMAGE_SAMPLE: '/api/image/sample',
    API_IMAGE_DOWNLOAD: '/api/image/download',
    API_REVIEW_QUEUE: '/api/review/queue',
    API_REVIEW_APPROVE: '/api/review/approve',
    API_REVIEW_REJECT: '/api/review/reject',
    API_IMAGE_DELETE: '/api/image/delete',
    API_DELETE_QUEUE: '/api/delete-queue',
    API_DELETE_QUEUE_DELETE: '/api/delete-queue/delete',
    API_DELETE_QUEUE_DELETE_ALL: '/api/delete-queue/delete-all',
    API_DELETE_QUEUE_RESTORE: '/api/delete-queue/restore',
    API_IMAGE_TAGS: '/api/image/tags',
    API_IMAGE_TAGS_REMOVE: '/api/image/tags/remove',
    API_IMAGE_RATING: '/api/image/rating',
    API_TAG_SUGGESTIONS: '/api/tag-suggestions',
    API_TAG_SUGGESTION_QUEUE: '/api/tag-suggestions/queue',
    API_TAG_SUGGESTION_APPROVE: '/api/tag-suggestions/approve',
    API_TAG_SUGGESTION_REJECT: '/api/tag-suggestions/reject',
    API_AUDIT_LOG: '/api/audit-log',
    API_GLOBAL_SETTINGS: '/api/global-settings',
    API_GLOBAL_SETTINGS_POST: '/api/global-settings',
    API_USERS: '/api/users',
    API_USERS_UPDATE: '/api/users/update',
    API_USERS_WEBAUTHN_RESET: '/api/users/webauthn/reset',
    API_PROFILE: '/api/profile',
    API_PROFILE_THEME: '/api/profile/theme',
    API_PROFILE_BLACKLISTED_TAGS: '/api/profile/blacklisted-tags',
    API_PROFILE_API_KEY_POST: '/api/profile/api-key',
    API_PROFILE_API_KEY_DELETE: '/api/profile/api-key',
    API_PROFILE_PASSWORD: '/api/profile/password',
    API_PROFILE_WEBAUTHN: '/api/profile/webauthn',
    API_PROFILE_WEBAUTHN_OPTIONS: '/api/profile/webauthn/options',
    API_PROFILE_WEBAUTHN_POST: '/api/profile/webauthn',
    API_PROFILE_WEBAUTHN_DELETE: '/api/profile/webauthn/{credentialId}',
    API_USER_PROFILE: '/api/user/profile',
    API_TAGME_RANDOM: '/api/tagme/random',
    PROJECTS: '/projects',
    PROJECT_BOARD: '/projects/board',
    PROJECT_EDIT: '/projects/edit',
    PROJECT_SEARCH: '/projects/search',
    API_PROJECTS: '/api/projects',
    API_PROJECTS_POST: '/api/projects',
    API_PROJECT: '/api/projects/{projectId}',
    API_PROJECT_UPDATE: '/api/projects/{projectId}',
    API_PROJECT_MEMBERS: '/api/projects/{projectId}/members',
    API_PROJECT_MEMBER_REMOVE: '/api/projects/{projectId}/members/remove',
    API_PROJECT_TRANSFER: '/api/projects/{projectId}/transfer',
    API_PROJECT_STATES: '/api/projects/{projectId}/states',
    API_PROJECT_STATES_POST: '/api/projects/{projectId}/states',
    API_PROJECT_STATE_REMOVE: '/api/projects/{projectId}/states/remove',
    API_PROJECT_FIELDS: '/api/projects/{projectId}/fields',
    API_PROJECT_FIELD_UPDATE: '/api/projects/{projectId}/fields/{fieldId}',
    API_PROJECT_FIELD_REMOVE: '/api/projects/{projectId}/fields/remove',
    API_PROJECT_BOARD: '/api/projects/{projectId}/board',
    API_PROJECT_TASKS: '/api/projects/tasks',
    API_PROJECT_TASK_SEARCH: '/api/projects/tasks/search',
    API_PROJECT_TASK_SUGGEST: '/api/projects/tasks/suggest',
    API_PROJECT_TASK: '/api/projects/tasks/{taskId}',
    API_PROJECT_TASK_UPDATE: '/api/projects/tasks/{taskId}',
    API_PROJECT_TASK_DELETE: '/api/projects/tasks/{taskId}',
    API_PROJECT_TASK_ADD_PROJECT: '/api/projects/tasks/{taskId}/projects',
    API_PROJECT_TASK_REMOVE_PROJECT: '/api/projects/tasks/{taskId}/projects/remove',
    API_PROJECT_TASK_ADD_DEPENDENCY: '/api/projects/tasks/{taskId}/dependencies',
    API_PROJECT_TASK_REMOVE_DEPENDENCY: '/api/projects/tasks/{taskId}/dependencies/remove',
    API_PROJECT_TASK_STATE: '/api/projects/{projectId}/tasks/{taskId}/state',
    API_PROJECT_TASK_COMMENTS: '/api/projects/tasks/{taskId}/comments',
    API_PROJECT_TASK_COMMENTS_POST: '/api/projects/tasks/{taskId}/comments',
    API_PROJECT_TASK_COMMENT_UPDATE: '/api/projects/tasks/{taskId}/comments/{commentId}',
    API_PROJECT_TASK_COMMENT_DELETE: '/api/projects/tasks/{taskId}/comments/{commentId}',
    API_PROJECT_TASK_COMMENT_DECISION: '/api/projects/tasks/{taskId}/comments/{commentId}/decision',
    EXPENSE_CALCULATOR: '/expense-calculator',
    API_EXPENSE_CALCULATIONS: '/api/expense-calculator/calculations',
    API_EXPENSE_CALCULATIONS_POST: '/api/expense-calculator/calculations',
    API_EXPENSE_CALCULATION: '/api/expense-calculator/calculations/{calculationId}',
    API_EXPENSE_CALCULATION_TRANSACTIONS_POST: '/api/expense-calculator/calculations/{calculationId}/transactions',
    API_EXPENSE_CALCULATION_TRANSACTION_UPDATE: '/api/expense-calculator/calculations/{calculationId}/transactions/{transactionId}',
    API_EXPENSE_CALCULATION_TRANSACTION_DELETE: '/api/expense-calculator/calculations/{calculationId}/transactions/{transactionId}',
    API_EXPENSE_CALCULATION_SUMMARY: '/api/expense-calculator/calculations/{calculationId}/summary',
    API_SHARE_LINKS: '/api/share-links',
    API_SHARE_LINKS_POST: '/api/share-links',
    API_SHARE_LINK_DELETE: '/api/share-links/{shareLinkId}',
    API_SHARED_EXPENSE_CALCULATION: '/api/shared/expense-calculator/calculation',
    API_SHARED_EXPENSE_CALCULATION_SUMMARY: '/api/shared/expense-calculator/summary',
});

/** Build the public profile URL for a valid positive user ID. */
export function userProfileHref(userId) {
    return Number.isSafeInteger(userId) && userId > 0
        ? `${RoutePath.USER_PROFILE}?id=${userId}`
        : null;
}

/** Project page links used by the Projects area. */
export function projectBoardHref(projectId) {
    return `${RoutePath.PROJECT_BOARD}?project=${encodeURIComponent(String(projectId))}`;
}

export function projectEditHref(projectId) {
    return `${RoutePath.PROJECT_EDIT}?project=${encodeURIComponent(String(projectId))}`;
}

/** Board URL that opens one task in the task panel. */
export function projectTaskHref(projectId, taskId) {
    const project = positiveId(projectId);
    const task = positiveId(taskId);
    return project === null || task === null
        ? null
        : `${projectBoardHref(project)}&task=${task}`;
}

function positiveId(value) {
    const id = Number(value);
    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

/** Fill `{placeholders}` in one of the project API route constants. */
export function projectApiPath(template, parameters) {
    return String(template).replace(/\{([a-zA-Z][a-zA-Z0-9]*)\}/g, (match, name) => {
        const value = parameters?.[name];
        return value === undefined || value === null
            ? match
            : encodeURIComponent(String(value));
    });
}
