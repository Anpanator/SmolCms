-- Migration: add user blacklisted tags
CREATE TABLE IF NOT EXISTS user_blacklisted_tag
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
