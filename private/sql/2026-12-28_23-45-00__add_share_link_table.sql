-- Migration: add page-scoped share links with HMAC-signed public tokens.
CREATE TABLE IF NOT EXISTS share_link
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
