-- Migration: add image.user_id and tag.category_id foreign keys and filename lookup indexes.
-- effect: foreign-keys:image,tag
-- effect: index:idx_image_sample_filename
-- effect: index:idx_image_download_filename
-- effect: index:idx_tag_category
--
-- SQLite cannot add a foreign key constraint to an existing table, so both
-- tables are rebuilt. The migration runner disables foreign_keys while a
-- migration runs, otherwise dropping a referenced table could cascade through
-- the child tables that point at it.
--
-- Preflight: foreign_key_check can only report violations for constraints that
-- already exist, so the two constraints this migration adds are checked with
-- explicit orphan queries before either table is touched. The guard table's
-- named CHECK aborts the transaction; the migration runner rolls everything
-- back and reports the constraint name.
--
-- ON DELETE policy:
-- * image.user_id is NOT NULL, so SET NULL is not possible. CASCADE matches the
--   other user-owned rows: deleting a user removes their image rows. SQLite
--   cannot remove the image files; the application's image deletion path owns
--   file cleanup when a user is removed.
-- * tag.category_id is NOT NULL and a tag without a category is invalid, so
--   CASCADE is the only non-null-preserving policy. Deleting a category removes
--   its tags, and the existing child foreign keys cascade to image_tag,
--   user_tag_usage and tag_approval. The current API does not delete
--   categories; a future delete command must deliberately run that cleanup.
--   idx_tag_category supports that cascade lookup.
--
-- AUTOINCREMENT high-water marks are copied out of sqlite_sequence before the
-- rebuilds and restored afterwards, so deleting the highest row does not make
-- its id reusable.

DROP TABLE IF EXISTS schema_migration_orphan_guard;
CREATE TABLE schema_migration_orphan_guard
(
    violations INTEGER NOT NULL
        CONSTRAINT no_orphaned_image_or_tag_rows CHECK (violations = 0)
);
INSERT INTO schema_migration_orphan_guard (violations)
SELECT (SELECT COUNT(*) FROM image AS i
        WHERE NOT EXISTS (SELECT 1 FROM user AS u WHERE u.id = i.user_id))
     + (SELECT COUNT(*) FROM tag AS t
        WHERE NOT EXISTS (SELECT 1 FROM tag_category AS c WHERE c.id = t.category_id));
DROP TABLE schema_migration_orphan_guard;

DROP TABLE IF EXISTS schema_migration_sequence;
CREATE TABLE schema_migration_sequence
(
    table_name TEXT    NOT NULL PRIMARY KEY,
    seq        INTEGER NOT NULL
);
INSERT INTO schema_migration_sequence (table_name, seq)
SELECT 'image', COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'image'), 0)
UNION ALL
SELECT 'tag', COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'tag'), 0);

DROP TABLE IF EXISTS image_schema_migration;
CREATE TABLE image_schema_migration
(
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id            INTEGER      NOT NULL,
    upload_date        DATETIME     NOT NULL,
    status             TEXT         NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'pending_review', 'accepted', 'rejected')),
    checksum           VARCHAR(64)  NOT NULL,
    original_extension VARCHAR(16)  NOT NULL,
    thumb_filename     VARCHAR(255) NULL,
    sample_filename    VARCHAR(255) NULL,
    download_filename  VARCHAR(255) NULL,
    width              INTEGER      NULL,
    height             INTEGER      NULL,
    format             VARCHAR(16)  NULL,
    file_size          INTEGER      NULL,
    deleted_at         DATETIME     NULL,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);
INSERT INTO image_schema_migration
    (id, user_id, upload_date, status, checksum, original_extension, thumb_filename, sample_filename, download_filename, width, height, format, file_size, deleted_at)
SELECT id,
       user_id,
       upload_date,
       status,
       checksum,
       original_extension,
       thumb_filename,
       sample_filename,
       download_filename,
       width,
       height,
       format,
       file_size,
       deleted_at
FROM image;
DROP TABLE image;
ALTER TABLE image_schema_migration RENAME TO image;

INSERT INTO sqlite_sequence (name, seq)
SELECT 'image', seq
FROM schema_migration_sequence
WHERE table_name = 'image'
  AND NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = 'image');
UPDATE sqlite_sequence
SET seq = max(seq, (SELECT seq FROM schema_migration_sequence WHERE table_name = 'image'))
WHERE name = 'image';

CREATE INDEX IF NOT EXISTS idx_image_deleted_at ON image (deleted_at);
CREATE INDEX IF NOT EXISTS idx_image_original_checksum_extension
    ON image (checksum, original_extension);
CREATE INDEX IF NOT EXISTS idx_image_status_upload_date
    ON image (status, upload_date DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_image_user_upload_date
    ON image (user_id, upload_date DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_image_sample_filename ON image (sample_filename);
CREATE INDEX IF NOT EXISTS idx_image_download_filename ON image (download_filename);

-- tag-rebuild-start
DROP TABLE IF EXISTS tag_schema_migration;
CREATE TABLE tag_schema_migration
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    name        VARCHAR(100) NOT NULL UNIQUE COLLATE NOCASE,
    category_id INTEGER NOT NULL,
    usage_count INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY (category_id) REFERENCES tag_category (id) ON DELETE CASCADE
);
INSERT INTO tag_schema_migration (id, name, category_id, usage_count)
SELECT id, name, category_id, usage_count FROM tag;
DROP TABLE tag;
ALTER TABLE tag_schema_migration RENAME TO tag;

INSERT INTO sqlite_sequence (name, seq)
SELECT 'tag', seq
FROM schema_migration_sequence
WHERE table_name = 'tag'
  AND NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = 'tag');
UPDATE sqlite_sequence
SET seq = max(seq, (SELECT seq FROM schema_migration_sequence WHERE table_name = 'tag'))
WHERE name = 'tag';

CREATE INDEX IF NOT EXISTS idx_tag_name ON tag (name);
CREATE INDEX IF NOT EXISTS idx_tag_usage ON tag (usage_count DESC, name);
CREATE INDEX IF NOT EXISTS idx_tag_category ON tag (category_id);
-- tag-rebuild-end

DROP TABLE schema_migration_sequence;
