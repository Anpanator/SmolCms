-- Migration: add per-user logout generation for session revocation
ALTER TABLE user ADD COLUMN logout_generation INTEGER NOT NULL DEFAULT 0;
