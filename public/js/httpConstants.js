// Frozen enum-style constants mirror the backend HTTP enums.
export const HttpHeader = Object.freeze({
    CONTENT_TYPE: 'Content-Type',
    X_CSRF_TOKEN: 'X-CSRF-Token',
    X_SMOLCMS_COMMIT_HASH: 'X-SmolCms-Commit-Hash',
});

export const HttpContentType = Object.freeze({
    JSON: 'application/json',
});
