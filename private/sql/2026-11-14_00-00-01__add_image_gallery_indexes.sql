-- Migration: indexes for the gallery and per-user upload listings.
-- effect: index:idx_image_status_upload_date
-- effect: index:idx_image_user_upload_date
--
-- EXPLAIN QUERY PLAN findings (SQLite 3.53):
--
-- Accepted-only gallery query:
--   SELECT id, user_id FROM image
--    WHERE status = 'accepted' AND deleted_at IS NULL
--    ORDER BY upload_date DESC, id DESC LIMIT 20;
--   SEARCH image USING INDEX idx_image_status_upload_date (status=?)
--
-- The original findVisiblePage() OR query still temp-sorted because SQLite
-- preferred the near-useless deleted_at index:
--   SELECT id, user_id FROM image
--    WHERE (status = 'accepted'
--           OR (status = 'pending_review' AND user_id = :viewer))
--      AND deleted_at IS NULL
--    ORDER BY upload_date DESC, id DESC LIMIT 20;
--   SEARCH image USING INDEX idx_image_deleted_at (deleted_at=?)
--   USE TEMP B-TREE FOR ORDER BY
--
-- ImageEntityService::findVisiblePage() therefore executes the two mutually
-- exclusive status branches separately and merges their already-ordered rows in
-- PHP. Neither branch sorts in a temporary B-tree:
--   SEARCH image USING INDEX idx_image_status_upload_date (status=?)
--   SEARCH image USING INDEX idx_image_user_upload_date (user_id=?)
CREATE INDEX IF NOT EXISTS idx_image_status_upload_date
    ON image (status, upload_date DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_image_user_upload_date
    ON image (user_id, upload_date DESC, id DESC);
