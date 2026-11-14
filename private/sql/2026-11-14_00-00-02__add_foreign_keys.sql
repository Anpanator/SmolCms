-- Migration: add foreign keys to child tables.
-- effect: foreign-keys:image_tag,user_tag_usage,tag_suggestion,tag_approval,audit_log,api_key
--
-- SQLite cannot add a constraint to an existing table, so each table is
-- rebuilt. The migration runner disables foreign_keys for the duration of a
-- migration; otherwise dropping a parent-referenced table would cascade.
DROP TABLE IF EXISTS image_tag_fk_migration;
CREATE TABLE image_tag_fk_migration
(
    image_id INTEGER NOT NULL,
    tag_id   INTEGER NOT NULL,
    PRIMARY KEY (image_id, tag_id),
    FOREIGN KEY (image_id) REFERENCES image (id) ON DELETE CASCADE,
    FOREIGN KEY (tag_id) REFERENCES tag (id) ON DELETE CASCADE
);
INSERT INTO image_tag_fk_migration (image_id, tag_id)
SELECT image_id, tag_id FROM image_tag;
DROP TABLE image_tag;
ALTER TABLE image_tag_fk_migration RENAME TO image_tag;
CREATE INDEX IF NOT EXISTS idx_image_tag_tag ON image_tag (tag_id);

DROP TABLE IF EXISTS user_tag_usage_fk_migration;
CREATE TABLE user_tag_usage_fk_migration
(
    user_id      INTEGER      NOT NULL,
    tag_id       INTEGER      NOT NULL,
    usage_count  INTEGER      NOT NULL DEFAULT 0,
    last_used_at DATETIME     NULL,
    PRIMARY KEY (user_id, tag_id),
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
    FOREIGN KEY (tag_id) REFERENCES tag (id) ON DELETE CASCADE
);
INSERT INTO user_tag_usage_fk_migration (user_id, tag_id, usage_count, last_used_at)
SELECT user_id, tag_id, usage_count, last_used_at FROM user_tag_usage;
DROP TABLE user_tag_usage;
ALTER TABLE user_tag_usage_fk_migration RENAME TO user_tag_usage;
CREATE INDEX IF NOT EXISTS idx_user_tag_usage_user_count
    ON user_tag_usage (user_id, usage_count DESC, tag_id);
CREATE INDEX IF NOT EXISTS idx_user_tag_usage_user_recent
    ON user_tag_usage (user_id, last_used_at DESC, tag_id);

DROP TABLE IF EXISTS tag_suggestion_fk_migration;
CREATE TABLE tag_suggestion_fk_migration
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
INSERT INTO tag_suggestion_fk_migration (id, image_id, tag_name, user_id, created)
SELECT id, image_id, tag_name, user_id, created FROM tag_suggestion;
DROP TABLE tag_suggestion;
ALTER TABLE tag_suggestion_fk_migration RENAME TO tag_suggestion;
CREATE INDEX IF NOT EXISTS idx_tag_suggestion_image ON tag_suggestion (image_id);
CREATE INDEX IF NOT EXISTS idx_tag_suggestion_user ON tag_suggestion (user_id);

DROP TABLE IF EXISTS tag_approval_fk_migration;
CREATE TABLE tag_approval_fk_migration
(
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    tag_id   INTEGER  NOT NULL,
    user_id  INTEGER  NOT NULL,
    created  DATETIME NOT NULL,
    FOREIGN KEY (tag_id) REFERENCES tag (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);
INSERT INTO tag_approval_fk_migration (id, tag_id, user_id, created)
SELECT id, tag_id, user_id, created FROM tag_approval;
DROP TABLE tag_approval;
ALTER TABLE tag_approval_fk_migration RENAME TO tag_approval;
CREATE INDEX IF NOT EXISTS idx_tag_approval_tag ON tag_approval (tag_id);
CREATE INDEX IF NOT EXISTS idx_tag_approval_user ON tag_approval (user_id);

DROP TABLE IF EXISTS audit_log_fk_migration;
CREATE TABLE audit_log_fk_migration
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id     INTEGER      NOT NULL,
    action_type INTEGER      NOT NULL,
    context     VARCHAR(255) NOT NULL DEFAULT '',
    created     DATETIME     NOT NULL,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);
INSERT INTO audit_log_fk_migration (id, user_id, action_type, context, created)
SELECT id, user_id, action_type, context, created FROM audit_log;
DROP TABLE audit_log;
ALTER TABLE audit_log_fk_migration RENAME TO audit_log;
CREATE INDEX IF NOT EXISTS idx_audit_log_user ON audit_log (user_id);

DROP TABLE IF EXISTS api_key_fk_migration;
CREATE TABLE api_key_fk_migration
(
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id  INTEGER      NOT NULL UNIQUE,
    key_hash VARCHAR(64)  NOT NULL UNIQUE,
    created  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);
INSERT INTO api_key_fk_migration (id, user_id, key_hash, created)
SELECT id, user_id, key_hash, created FROM api_key;
DROP TABLE api_key;
ALTER TABLE api_key_fk_migration RENAME TO api_key;
