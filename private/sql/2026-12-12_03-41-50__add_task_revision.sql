-- Migration: add task revision for optimistic concurrency.
-- effect: column:task.revision
--
-- Every task content PATCH compares this revision inside the same immediate
-- transaction as its write. The table is rebuilt because SQLite cannot add a
-- NOT NULL column in place while keeping the flat init schema's table
-- definition identical; the migration runner disables foreign keys, so child
-- rows survive the drop. The AUTOINCREMENT high-water mark is preserved.

DROP TABLE IF EXISTS task_revision_sequence;
CREATE TABLE task_revision_sequence
(
    table_name TEXT    NOT NULL PRIMARY KEY,
    seq        INTEGER NOT NULL
);
INSERT INTO task_revision_sequence (table_name, seq)
SELECT 'task', seq FROM sqlite_sequence WHERE name = 'task';

DROP TABLE IF EXISTS task_revision_migration;
CREATE TABLE task_revision_migration
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    title       TEXT     NOT NULL,
    description TEXT     NOT NULL DEFAULT '',
    priority    INTEGER  NOT NULL CHECK (priority BETWEEN 1 AND 10),
    created     DATETIME NOT NULL,
    updated     DATETIME NOT NULL,
    revision    INTEGER  NOT NULL DEFAULT 1
);
INSERT INTO task_revision_migration (id, title, description, priority, created, updated)
SELECT id, title, description, priority, created, updated FROM task;
DROP TABLE task;
ALTER TABLE task_revision_migration RENAME TO task;

INSERT INTO sqlite_sequence (name, seq)
SELECT 'task', seq
FROM task_revision_sequence
WHERE table_name = 'task'
  AND NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = 'task');
UPDATE sqlite_sequence
SET seq = max(seq, COALESCE(
    (SELECT seq FROM task_revision_sequence WHERE table_name = 'task'),
    0
))
WHERE name = 'task';

CREATE INDEX IF NOT EXISTS idx_task_title ON task (title COLLATE NOCASE);
CREATE INDEX IF NOT EXISTS idx_task_created ON task (created DESC, id DESC);

DROP TABLE task_revision_sequence;
