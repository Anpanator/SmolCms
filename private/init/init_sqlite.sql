CREATE TABLE user
(
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    login_name      VARCHAR(255) NOT NULL UNIQUE,
    password        VARCHAR(128) NOT NULL,
    display_name    VARCHAR(255) NOT NULL,
    state           TEXT         NOT NULL CHECK (state IN ('active', 'disabled', 'banned')),
    register_date   DATETIME     NOT NULL,
    last_login_date DATETIME NULL,
    access_level    INTEGER  NOT NULL,
    logout_generation INTEGER NOT NULL DEFAULT 0,
    theme           TEXT     NOT NULL DEFAULT 'light'
        CHECK (theme IN ('light', 'dark'))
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
    rating             TEXT         NULL
        CHECK (rating IS NULL OR rating IN ('safe', 'questionable', 'nudity', 'hardcore')),
    checksum           VARCHAR(64)  NOT NULL,
    original_extension VARCHAR(16)  NOT NULL,
    thumb_filename     VARCHAR(255) NULL,
    sample_filename    VARCHAR(255) NULL,
    download_filename  VARCHAR(255) NULL,
    width              INTEGER      NULL,
    height             INTEGER      NULL,
    format             VARCHAR(16)  NULL,
    file_size          INTEGER      NULL,
    processing_attempts INTEGER      NOT NULL DEFAULT 0,
    processing_next_attempt_at DATETIME NULL,
    processing_quarantined_at DATETIME NULL,
    deleted_at         DATETIME     NULL,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_image_deleted_at ON image (deleted_at);
CREATE INDEX IF NOT EXISTS idx_image_processing_retry
    ON image (processing_quarantined_at, processing_next_attempt_at);
CREATE INDEX IF NOT EXISTS idx_image_original_checksum_extension
    ON image (checksum, original_extension);
CREATE INDEX IF NOT EXISTS idx_image_status_upload_date
    ON image (status, upload_date DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_image_user_upload_date
    ON image (user_id, upload_date DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_image_visible_upload_date
    ON image (deleted_at, upload_date DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_image_rating_upload_date
    ON image (rating, upload_date DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_image_sample_filename ON image (sample_filename);
CREATE INDEX IF NOT EXISTS idx_image_download_filename ON image (download_filename);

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
    usage_count INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY (category_id) REFERENCES tag_category (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_tag_name ON tag (name);
CREATE INDEX IF NOT EXISTS idx_tag_usage ON tag (usage_count DESC, name);
CREATE INDEX IF NOT EXISTS idx_tag_category ON tag (category_id);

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

CREATE TABLE user_blacklisted_tag
(
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id  INTEGER      NOT NULL,
    tag_name VARCHAR(100) NOT NULL COLLATE NOCASE,
    position INTEGER      NOT NULL CHECK (position >= 0 AND position < 6),
    UNIQUE (user_id, tag_name),
    UNIQUE (user_id, position),
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_user_blacklisted_tag_user
    ON user_blacklisted_tag (user_id, position);

INSERT OR IGNORE INTO tag (name, category_id)
SELECT 'tagme', id FROM tag_category WHERE name = 'General';

-- Imported reference tags are kept in import_tags.sql and loaded by --init-db.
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
    user_id     INTEGER      NULL,
    action_type INTEGER      NOT NULL,
    context     VARCHAR(255) NOT NULL DEFAULT '',
    created     DATETIME     NOT NULL,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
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

CREATE TABLE global_setting
(
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    setting_key   VARCHAR(100) NOT NULL UNIQUE,
    setting_value TEXT         NOT NULL
);

CREATE TABLE project
(
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    name             TEXT    NOT NULL,
    slug             TEXT    NOT NULL UNIQUE COLLATE NOCASE,
    task_short       TEXT    NOT NULL COLLATE NOCASE,
    owner_id         INTEGER NOT NULL,
    next_task_number INTEGER NOT NULL DEFAULT 1,
    created          DATETIME NOT NULL,
    FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_project_task_short
    ON project (task_short);

CREATE TABLE project_member
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER  NOT NULL,
    user_id    INTEGER  NOT NULL,
    added      DATETIME NOT NULL,
    UNIQUE (project_id, user_id),
    FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_project_member_user ON project_member (user_id, project_id);

CREATE TABLE project_state
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    name       TEXT    NOT NULL COLLATE NOCASE,
    kind       TEXT    NOT NULL CHECK (kind IN ('todo', 'wip', 'done', 'rejected', 'custom')),
    position   INTEGER NOT NULL,
    UNIQUE (project_id, name),
    FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_project_state_mandatory_kind
    ON project_state (project_id, kind) WHERE kind <> 'custom';
CREATE INDEX IF NOT EXISTS idx_project_state_project_position
    ON project_state (project_id, position, id);
CREATE INDEX IF NOT EXISTS idx_project_state_name ON project_state (name COLLATE NOCASE);

CREATE TABLE project_task_field
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    name       TEXT    NOT NULL COLLATE NOCASE,
    field_type TEXT    NOT NULL CHECK (field_type IN ('text', 'number', 'date', 'select', 'checkbox')),
    options    TEXT    NULL,
    required   INTEGER NOT NULL DEFAULT 0 CHECK (required IN (0, 1)),
    position   INTEGER NOT NULL DEFAULT 0,
    UNIQUE (project_id, name),
    FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_project_task_field_project
    ON project_task_field (project_id, position, id);

CREATE TABLE task
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    title       TEXT     NOT NULL,
    description TEXT     NOT NULL DEFAULT '',
    priority    INTEGER  NOT NULL CHECK (priority BETWEEN 1 AND 10),
    created     DATETIME NOT NULL,
    updated     DATETIME NOT NULL,
    revision    INTEGER  NOT NULL DEFAULT 1
);

CREATE INDEX IF NOT EXISTS idx_task_title ON task (title COLLATE NOCASE);
CREATE INDEX IF NOT EXISTS idx_task_created ON task (created DESC, id DESC);

CREATE TABLE project_task
(
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id       INTEGER  NOT NULL,
    task_id          INTEGER  NOT NULL,
    state_id         INTEGER  NOT NULL,
    project_id_value TEXT     NOT NULL COLLATE NOCASE,
    sequence         INTEGER  NOT NULL,
    added            DATETIME NOT NULL,
    state_changed_at DATETIME NOT NULL,
    UNIQUE (project_id, task_id),
    UNIQUE (project_id, sequence),
    UNIQUE (project_id, project_id_value),
    FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE,
    FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
    FOREIGN KEY (state_id) REFERENCES project_state (id) ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_project_task_project_id_value
    ON project_task (project_id_value);
CREATE INDEX IF NOT EXISTS idx_project_task_project_state_changed
    ON project_task (project_id, state_id, state_changed_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_project_task_project_state_priority
    ON project_task (project_id, state_id, sequence ASC, id ASC);
CREATE INDEX IF NOT EXISTS idx_project_task_task ON project_task (task_id);
CREATE INDEX IF NOT EXISTS idx_project_task_state ON project_task (state_id, task_id);

CREATE TABLE task_dependency
(
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id            INTEGER  NOT NULL,
    depends_on_task_id INTEGER  NOT NULL,
    created            DATETIME NOT NULL,
    UNIQUE (task_id, depends_on_task_id),
    CHECK (task_id <> depends_on_task_id),
    FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
    FOREIGN KEY (depends_on_task_id) REFERENCES task (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_task_dependency_depends_on
    ON task_dependency (depends_on_task_id, task_id);

CREATE TABLE task_field_value
(
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id  INTEGER NOT NULL,
    field_id INTEGER NOT NULL,
    value    TEXT    NULL,
    UNIQUE (task_id, field_id),
    FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
    FOREIGN KEY (field_id) REFERENCES project_task_field (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_task_field_value_field
    ON task_field_value (field_id, value);

CREATE TABLE task_comment
(
    id        INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id   INTEGER  NOT NULL,
    author_id INTEGER  NOT NULL,
    body      TEXT     NOT NULL,
    created   DATETIME NOT NULL,
    updated   DATETIME NOT NULL,
    FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
    FOREIGN KEY (author_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_task_comment_task
    ON task_comment (task_id, id);

CREATE TABLE task_comment_decision
(
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    comment_id       INTEGER  NOT NULL UNIQUE,
    type             TEXT     NOT NULL CHECK (type IN ('simple', 'options')),
    chosen_option_id INTEGER  NULL,
    decided_by_id    INTEGER  NULL,
    decided_at       DATETIME NULL,
    created          DATETIME NOT NULL,
    FOREIGN KEY (comment_id) REFERENCES task_comment (id) ON DELETE CASCADE,
    FOREIGN KEY (decided_by_id) REFERENCES user (id) ON DELETE SET NULL
);

CREATE TABLE task_comment_decision_option
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    decision_id INTEGER NOT NULL,
    label       TEXT    NOT NULL,
    text        TEXT    NULL,
    position    INTEGER NOT NULL,
    UNIQUE (decision_id, position),
    FOREIGN KEY (decision_id) REFERENCES task_comment_decision (id) ON DELETE CASCADE
);

CREATE INDEX idx_task_comment_decision_option_decision
    ON task_comment_decision_option (decision_id, position, id);

CREATE TABLE expense_calculation
(
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_id INTEGER  NOT NULL,
    title    TEXT     NOT NULL,
    currency TEXT     NOT NULL DEFAULT 'EUR' CHECK (currency IN ('EUR')),
    created  DATETIME NOT NULL,
    FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_expense_calculation_owner ON expense_calculation (owner_id);

CREATE TABLE expense_transaction
(
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    calculation_id INTEGER  NOT NULL,
    type           TEXT     NOT NULL CHECK (type IN ('expense', 'income')),
    amount_cents   INTEGER  NOT NULL CHECK (amount_cents > 0),
    interval       TEXT     NOT NULL CHECK (interval IN ('once', 'weekly', 'monthly', 'annually')),
    frequency      INTEGER  NOT NULL CHECK (frequency >= 1),
    day_of_week    INTEGER  NULL CHECK (day_of_week BETWEEN 1 AND 7),
    day_of_month   INTEGER  NULL CHECK (day_of_month BETWEEN 1 AND 31),
    month          INTEGER  NULL CHECK (month BETWEEN 1 AND 12),
    start_date     TEXT     NOT NULL,
    end_date       TEXT     NOT NULL,
    created        DATETIME NOT NULL,
    updated        DATETIME NOT NULL,
    CHECK (end_date >= start_date),
    CHECK (
        (interval = 'once' AND frequency = 1
            AND day_of_week IS NULL AND day_of_month IS NULL AND month IS NULL)
        OR (interval = 'weekly' AND day_of_week IS NOT NULL
            AND day_of_month IS NULL AND month IS NULL)
        OR (interval = 'monthly' AND day_of_month IS NOT NULL
            AND day_of_week IS NULL AND month IS NULL)
        OR (interval = 'annually' AND month IS NOT NULL
            AND day_of_month IS NOT NULL AND day_of_week IS NULL)
    ),
    FOREIGN KEY (calculation_id) REFERENCES expense_calculation (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_expense_transaction_calculation ON expense_transaction (calculation_id);

CREATE TABLE share_link
(
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    public_id    VARCHAR(32) NOT NULL UNIQUE,
    owner_id     INTEGER     NOT NULL,
    page_key     VARCHAR(64) NOT NULL,
    parameters   TEXT        NOT NULL,
    secret       VARCHAR(64) NOT NULL,
    name         VARCHAR(100) NULL,
    created_at   DATETIME    NOT NULL,
    expires_at   DATETIME    NULL,
    last_used_at DATETIME    NULL,
    use_count    INTEGER     NOT NULL DEFAULT 0 CHECK (use_count >= 0),
    FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_share_link_owner ON share_link (owner_id);
CREATE INDEX IF NOT EXISTS idx_share_link_owner_page ON share_link (owner_id, page_key);

CREATE TABLE user_webauthn_credential
(
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id            INTEGER     NOT NULL,
    credential_id      TEXT        NOT NULL,
    credential_id_hash CHAR(64)    NOT NULL UNIQUE,
    public_key         TEXT        NOT NULL,
    algorithm          INTEGER     NOT NULL CHECK (algorithm IN (-7, -257)),
    sign_count         INTEGER     NOT NULL DEFAULT 0 CHECK (sign_count >= 0),
    name               VARCHAR(100) NOT NULL,
    transports         VARCHAR(255) NULL,
    created_at         DATETIME    NOT NULL,
    last_used_at       DATETIME    NULL,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_user_webauthn_credential_user ON user_webauthn_credential (user_id);

CREATE TABLE webauthn_challenge_claim
(
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    session_row_id INTEGER      NOT NULL,
    challenge_hash CHAR(64)     NOT NULL,
    ceremony       VARCHAR(16)  NOT NULL CHECK (ceremony IN ('login', 'reauth')),
    expires_at     INTEGER      NOT NULL,
    claimed_at     DATETIME     NOT NULL,
    FOREIGN KEY (session_row_id) REFERENCES session (id) ON DELETE CASCADE,
    UNIQUE (session_row_id, challenge_hash)
);

CREATE TABLE webauthn_assertion_claim
(
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    credential_id  INTEGER   NOT NULL,
    assertion_hash CHAR(64)  NOT NULL,
    claimed_at     DATETIME  NOT NULL,
    FOREIGN KEY (credential_id) REFERENCES user_webauthn_credential (id) ON DELETE CASCADE,
    UNIQUE (credential_id, assertion_hash)
);
