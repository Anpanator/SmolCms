-- Migration: add bounded image-processing retry metadata
ALTER TABLE image ADD COLUMN processing_attempts INTEGER NOT NULL DEFAULT 0;
ALTER TABLE image ADD COLUMN processing_next_attempt_at DATETIME NULL;
ALTER TABLE image ADD COLUMN processing_quarantined_at DATETIME NULL;
CREATE INDEX IF NOT EXISTS idx_image_processing_retry
    ON image (processing_quarantined_at, processing_next_attempt_at);
