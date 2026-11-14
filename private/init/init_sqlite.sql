CREATE TABLE user
(
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    login_name      VARCHAR(255) NOT NULL UNIQUE,
    password        VARCHAR(128) NOT NULL,
    display_name    VARCHAR(255) NOT NULL,
    state           TEXT         NOT NULL CHECK (state IN ('active', 'disabled', 'banned')),
    register_date   DATETIME     NOT NULL,
    last_login_date DATETIME NULL,
    access_level    INTEGER  NOT NULL
);

CREATE TABLE api_key
(
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id      INTEGER      NOT NULL UNIQUE,
    key_hash     VARCHAR(64)  NOT NULL UNIQUE,
    created      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME     NULL,
    expires_at   DATETIME     NULL,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE TABLE session
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id VARCHAR(64) NOT NULL UNIQUE,
    created    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    data       TEXT        NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_session_created ON session (created);

CREATE TABLE migration
(
    filename    VARCHAR(255) NOT NULL PRIMARY KEY,
    executed_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Nullable for ledgers written before checksums were introduced.
    checksum    VARCHAR(64)  NULL
);

CREATE TABLE image
(
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id            INTEGER      NOT NULL,
    upload_date        DATETIME     NOT NULL,
    status             TEXT         NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'pending_review', 'accepted', 'rejected')),
    checksum           VARCHAR(64)  NOT NULL,
    original_extension VARCHAR(16)  NOT NULL,
    thumb_filename     VARCHAR(255) NULL,
    sample_filename    VARCHAR(255) NULL,
    download_filename  VARCHAR(255) NULL,
    width              INTEGER      NULL,
    height             INTEGER      NULL,
    format             VARCHAR(16)  NULL,
    file_size          INTEGER      NULL,
    deleted_at         DATETIME     NULL
);

CREATE INDEX IF NOT EXISTS idx_image_deleted_at ON image (deleted_at);
CREATE INDEX IF NOT EXISTS idx_image_original_checksum_extension
    ON image (checksum, original_extension);
CREATE INDEX IF NOT EXISTS idx_image_status_upload_date
    ON image (status, upload_date DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_image_user_upload_date
    ON image (user_id, upload_date DESC, id DESC);

CREATE TABLE tag_category
(
    id   INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(64) NOT NULL UNIQUE COLLATE NOCASE
);

INSERT OR IGNORE INTO tag_category (name) VALUES ('General'), ('Artist'), ('Copyright');

CREATE TABLE tag
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    name        VARCHAR(100) NOT NULL UNIQUE COLLATE NOCASE,
    category_id INTEGER NOT NULL,
    usage_count INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS idx_tag_name ON tag (name);
CREATE INDEX IF NOT EXISTS idx_tag_usage ON tag (usage_count DESC, name);

CREATE TABLE image_tag
(
    image_id INTEGER NOT NULL,
    tag_id   INTEGER NOT NULL,
    PRIMARY KEY (image_id, tag_id),
    FOREIGN KEY (image_id) REFERENCES image (id) ON DELETE CASCADE,
    FOREIGN KEY (tag_id) REFERENCES tag (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_image_tag_tag ON image_tag (tag_id);

CREATE TABLE user_tag_usage
(
    user_id      INTEGER      NOT NULL,
    tag_id       INTEGER      NOT NULL,
    usage_count  INTEGER      NOT NULL DEFAULT 0,
    last_used_at DATETIME     NULL,
    PRIMARY KEY (user_id, tag_id),
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
    FOREIGN KEY (tag_id) REFERENCES tag (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_user_tag_usage_user_count
    ON user_tag_usage (user_id, usage_count DESC, tag_id);

CREATE INDEX IF NOT EXISTS idx_user_tag_usage_user_recent
    ON user_tag_usage (user_id, last_used_at DESC, tag_id);

INSERT OR IGNORE INTO tag (name, category_id)
SELECT 'tagme', id FROM tag_category WHERE name = 'General';

CREATE TABLE tag_suggestion
(
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    image_id INTEGER      NOT NULL,
    tag_name VARCHAR(100) NOT NULL COLLATE NOCASE,
    user_id  INTEGER      NOT NULL,
    created  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (image_id, tag_name),
    FOREIGN KEY (image_id) REFERENCES image (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_tag_suggestion_image ON tag_suggestion (image_id);
CREATE INDEX IF NOT EXISTS idx_tag_suggestion_user ON tag_suggestion (user_id);

CREATE TABLE tag_approval
(
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    tag_id   INTEGER  NOT NULL,
    user_id  INTEGER  NOT NULL,
    created  DATETIME NOT NULL,
    FOREIGN KEY (tag_id) REFERENCES tag (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_tag_approval_tag ON tag_approval (tag_id);
CREATE INDEX IF NOT EXISTS idx_tag_approval_user ON tag_approval (user_id);

CREATE TABLE audit_log
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id     INTEGER      NOT NULL,
    action_type INTEGER      NOT NULL,
    context     VARCHAR(255) NOT NULL DEFAULT '',
    created     DATETIME     NOT NULL,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_audit_log_user ON audit_log (user_id);

CREATE TABLE rate_limit
(
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    rate_key       TEXT      NOT NULL UNIQUE,
    window_started DATETIME  NOT NULL,
    counter        INTEGER   NOT NULL DEFAULT 0,
    blocked_until  DATETIME  NULL
);

CREATE INDEX IF NOT EXISTS idx_rate_limit_window_started ON rate_limit (window_started);
CREATE INDEX IF NOT EXISTS idx_rate_limit_blocked_until ON rate_limit (blocked_until);
