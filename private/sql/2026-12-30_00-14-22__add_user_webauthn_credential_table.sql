-- Migration: add user webauthn credential table
CREATE TABLE IF NOT EXISTS user_webauthn_credential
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
