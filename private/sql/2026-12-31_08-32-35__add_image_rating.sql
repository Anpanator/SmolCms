-- Migration: add image rating
ALTER TABLE image
    ADD COLUMN rating TEXT NULL
    CHECK (rating IS NULL OR rating IN ('safe', 'questionable', 'nudity', 'hardcore'));
CREATE INDEX IF NOT EXISTS idx_image_rating_upload_date
    ON image (rating, upload_date DESC, id DESC);
