-- Migration: add instance-wide global setting overrides keyed by setting name.
CREATE TABLE IF NOT EXISTS global_setting
(
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    setting_key   VARCHAR(100) NOT NULL UNIQUE,
    setting_value TEXT         NOT NULL
);
