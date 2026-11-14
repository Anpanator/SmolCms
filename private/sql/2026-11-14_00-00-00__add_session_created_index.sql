-- Migration: index session creation time for garbage collection.
-- effect: index:idx_session_created
CREATE INDEX IF NOT EXISTS idx_session_created ON session (created);
