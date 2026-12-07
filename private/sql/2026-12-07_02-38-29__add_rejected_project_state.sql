-- Migration: add rejected project state.
-- effect: table:project_state
-- effect: data:project_state.rejected
--
-- SQLite cannot extend a CHECK constraint in place, so the table is rebuilt.
-- The migration is safe to replay against the updated flat schema: existing
-- Rejected states are preserved and no duplicate is inserted.

DROP TABLE IF EXISTS project_state_rejected_migration;
CREATE TABLE project_state_rejected_migration
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    name       TEXT    NOT NULL COLLATE NOCASE,
    kind       TEXT    NOT NULL CHECK (kind IN ('todo', 'wip', 'done', 'rejected', 'custom')),
    position   INTEGER NOT NULL,
    UNIQUE (project_id, name),
    FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE
);
INSERT INTO project_state_rejected_migration (id, project_id, name, kind, position)
SELECT id, project_id, name, kind, position FROM project_state;
DROP TABLE project_state;
ALTER TABLE project_state_rejected_migration RENAME TO project_state;

CREATE UNIQUE INDEX IF NOT EXISTS idx_project_state_mandatory_kind
    ON project_state (project_id, kind) WHERE kind <> 'custom';
CREATE INDEX IF NOT EXISTS idx_project_state_project_position
    ON project_state (project_id, position, id);
CREATE INDEX IF NOT EXISTS idx_project_state_name ON project_state (name COLLATE NOCASE);

-- Reuse a custom state named Rejected instead of inserting a duplicate name.
UPDATE project_state AS state
SET kind = 'rejected'
WHERE state.kind = 'custom'
  AND lower(state.name) = 'rejected'
  AND EXISTS (
      SELECT 1 FROM project_state AS done
      WHERE done.project_id = state.project_id AND done.kind = 'done'
  )
  AND NOT EXISTS (
      SELECT 1 FROM project_state AS rejected
      WHERE rejected.project_id = state.project_id AND rejected.kind = 'rejected'
  );

-- Make room directly after Done when a Rejected state exists but is misplaced.
UPDATE project_state AS state
SET position = state.position + 1
WHERE state.kind NOT IN ('done', 'rejected')
  AND state.position > (
      SELECT done.position FROM project_state AS done
      WHERE done.project_id = state.project_id AND done.kind = 'done'
  )
  AND EXISTS (
      SELECT 1 FROM project_state AS rejected
      WHERE rejected.project_id = state.project_id
        AND rejected.kind = 'rejected'
        AND rejected.position <> (
            SELECT done.position + 1 FROM project_state AS done
            WHERE done.project_id = state.project_id AND done.kind = 'done'
        )
  );

-- Place every existing Rejected state immediately after Done.
UPDATE project_state AS state
SET position = (
    SELECT done.position + 1 FROM project_state AS done
    WHERE done.project_id = state.project_id AND done.kind = 'done'
)
WHERE state.kind = 'rejected'
  AND state.position <> (
      SELECT done.position + 1 FROM project_state AS done
      WHERE done.project_id = state.project_id AND done.kind = 'done'
  );

-- Shift trailing states for projects that have no Rejected state yet.
UPDATE project_state AS state
SET position = state.position + 1
WHERE state.kind <> 'done'
  AND state.position > (
      SELECT done.position FROM project_state AS done
      WHERE done.project_id = state.project_id AND done.kind = 'done'
  )
  AND NOT EXISTS (
      SELECT 1 FROM project_state AS rejected
      WHERE rejected.project_id = state.project_id AND rejected.kind = 'rejected'
  );

-- Backfill exactly one Rejected state immediately after Done per project.
INSERT INTO project_state (project_id, name, kind, position)
SELECT done.project_id, 'Rejected', 'rejected', done.position + 1
FROM project_state AS done
WHERE done.kind = 'done'
  AND NOT EXISTS (
      SELECT 1 FROM project_state AS rejected
      WHERE rejected.project_id = done.project_id AND rejected.kind = 'rejected'
  )
  AND NOT EXISTS (
      SELECT 1 FROM project_state AS named
      WHERE named.project_id = done.project_id AND lower(named.name) = 'rejected'
  );
