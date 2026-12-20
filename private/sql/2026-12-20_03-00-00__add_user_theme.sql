-- Migration: add the per-user light/dark theme preference with a safe legacy default.
ALTER TABLE user
    ADD COLUMN theme TEXT NOT NULL DEFAULT 'light'
    CHECK (theme IN ('light', 'dark'));
