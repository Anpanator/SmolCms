-- Migration: add atomic WebAuthn challenge and assertion replay claims
CREATE TABLE IF NOT EXISTS webauthn_challenge_claim
(
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    session_row_id INTEGER      NOT NULL,
    challenge_hash CHAR(64)     NOT NULL,
    ceremony       VARCHAR(16)  NOT NULL CHECK (ceremony IN ('login', 'reauth')),
    expires_at     INTEGER      NOT NULL,
    claimed_at     DATETIME     NOT NULL,
    FOREIGN KEY (session_row_id) REFERENCES session (id) ON DELETE CASCADE,
    UNIQUE (session_row_id, challenge_hash)
);

CREATE TABLE IF NOT EXISTS webauthn_assertion_claim
(
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    credential_id  INTEGER   NOT NULL,
    assertion_hash CHAR(64)  NOT NULL,
    claimed_at     DATETIME  NOT NULL,
    FOREIGN KEY (credential_id) REFERENCES user_webauthn_credential (id) ON DELETE CASCADE,
    UNIQUE (credential_id, assertion_hash)
);
