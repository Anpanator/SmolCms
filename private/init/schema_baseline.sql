-- Historical baseline for SchemaMigrationTest only; runtime --init-db uses
-- init_sqlite.sql. Reconstructed from the pre-migration schema at commit
-- 080c062 ("Add DB migration cli functionality") and frozen from there.
--
-- Replaying every checked-in migration over this file must produce the current
-- init_sqlite.sql. The checksum column is included here because MigrationsExecutor
-- adds it before applying files to a legacy ledger.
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

CREATE TABLE session
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id VARCHAR(64) NOT NULL UNIQUE,
    created    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    data       TEXT        NOT NULL
);

CREATE TABLE article
(
    id      INTEGER PRIMARY KEY AUTOINCREMENT,
    slug    VARCHAR(255) NOT NULL UNIQUE,
    title   VARCHAR(255) NOT NULL,
    state   TEXT         NOT NULL CHECK (state IN ('online', 'draft')),
    content TEXT         NOT NULL,
    created DATETIME     NOT NULL,
    updated DATETIME     NOT NULL
);

CREATE TABLE migration
(
    filename    VARCHAR(255) NOT NULL PRIMARY KEY,
    executed_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    checksum    VARCHAR(64)  NULL
);
