-- Migration: database-backed rate limiting shared by all application workers
CREATE TABLE IF NOT EXISTS rate_limit
(
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    rate_key       TEXT      NOT NULL UNIQUE,
    window_started DATETIME  NOT NULL,
    counter        INTEGER   NOT NULL DEFAULT 0,
    blocked_until  DATETIME  NULL
);

CREATE INDEX IF NOT EXISTS idx_rate_limit_window_started ON rate_limit (window_started);
CREATE INDEX IF NOT EXISTS idx_rate_limit_blocked_until ON rate_limit (blocked_until);
