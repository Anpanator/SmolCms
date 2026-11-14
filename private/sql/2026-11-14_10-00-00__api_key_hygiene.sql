-- Migration: API key hygiene
-- Track successful API-key authentication and allow an optional expiry date.
ALTER TABLE api_key ADD COLUMN last_used_at DATETIME NULL;
ALTER TABLE api_key ADD COLUMN expires_at DATETIME NULL;
