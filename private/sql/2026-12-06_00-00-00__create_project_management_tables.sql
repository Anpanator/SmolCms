-- Migration: create project management tables.
-- effect: table:project
--
-- SQLite has no CREATE TABLE IF NOT EXISTS with constraints issues; IF NOT EXISTS
-- keeps the file safe when the flat schema already contains these tables.

CREATE TABLE IF NOT EXISTS project
(
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    name             TEXT    NOT NULL,
    slug             TEXT    NOT NULL UNIQUE COLLATE NOCASE,
    task_short       TEXT    NOT NULL,
    owner_id         INTEGER NOT NULL,
    next_task_number INTEGER NOT NULL DEFAULT 1,
    created          DATETIME NOT NULL,
    FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS project_member
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER  NOT NULL,
    user_id    INTEGER  NOT NULL,
    added      DATETIME NOT NULL,
    UNIQUE (project_id, user_id),
    FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_project_member_user ON project_member (user_id, project_id);

CREATE TABLE IF NOT EXISTS project_state
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    name       TEXT    NOT NULL COLLATE NOCASE,
    kind       TEXT    NOT NULL CHECK (kind IN ('todo', 'wip', 'done', 'custom')),
    position   INTEGER NOT NULL,
    UNIQUE (project_id, name),
    FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_project_state_mandatory_kind
    ON project_state (project_id, kind) WHERE kind <> 'custom';
CREATE INDEX IF NOT EXISTS idx_project_state_project_position
    ON project_state (project_id, position, id);
CREATE INDEX IF NOT EXISTS idx_project_state_name ON project_state (name COLLATE NOCASE);

CREATE TABLE IF NOT EXISTS project_task_field
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    name       TEXT    NOT NULL COLLATE NOCASE,
    field_type TEXT    NOT NULL CHECK (field_type IN ('text', 'number', 'date', 'select', 'checkbox')),
    options    TEXT    NULL,
    required   INTEGER NOT NULL DEFAULT 0 CHECK (required IN (0, 1)),
    position   INTEGER NOT NULL DEFAULT 0,
    UNIQUE (project_id, name),
    FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_project_task_field_project
    ON project_task_field (project_id, position, id);

CREATE TABLE IF NOT EXISTS task
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    title       TEXT     NOT NULL,
    description TEXT     NOT NULL DEFAULT '',
    priority    INTEGER  NOT NULL CHECK (priority BETWEEN 1 AND 10),
    created     DATETIME NOT NULL,
    updated     DATETIME NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_task_title ON task (title COLLATE NOCASE);
CREATE INDEX IF NOT EXISTS idx_task_created ON task (created DESC, id DESC);

CREATE TABLE IF NOT EXISTS project_task
(
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id       INTEGER  NOT NULL,
    task_id          INTEGER  NOT NULL,
    state_id         INTEGER  NOT NULL,
    project_id_value TEXT     NOT NULL COLLATE NOCASE,
    sequence         INTEGER  NOT NULL,
    added            DATETIME NOT NULL,
    state_changed_at DATETIME NOT NULL,
    UNIQUE (project_id, task_id),
    UNIQUE (project_id, sequence),
    UNIQUE (project_id, project_id_value),
    FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE,
    FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
    FOREIGN KEY (state_id) REFERENCES project_state (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_project_task_project_id_value
    ON project_task (project_id_value);
CREATE INDEX IF NOT EXISTS idx_project_task_project_state_changed
    ON project_task (project_id, state_id, state_changed_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_project_task_project_state_priority
    ON project_task (project_id, state_id, sequence ASC, id ASC);
CREATE INDEX IF NOT EXISTS idx_project_task_task ON project_task (task_id);
CREATE INDEX IF NOT EXISTS idx_project_task_state ON project_task (state_id, task_id);

CREATE TABLE IF NOT EXISTS task_dependency
(
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id            INTEGER  NOT NULL,
    depends_on_task_id INTEGER  NOT NULL,
    created            DATETIME NOT NULL,
    UNIQUE (task_id, depends_on_task_id),
    CHECK (task_id <> depends_on_task_id),
    FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
    FOREIGN KEY (depends_on_task_id) REFERENCES task (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_task_dependency_depends_on
    ON task_dependency (depends_on_task_id, task_id);

CREATE TABLE IF NOT EXISTS task_field_value
(
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id  INTEGER NOT NULL,
    field_id INTEGER NOT NULL,
    value    TEXT    NULL,
    UNIQUE (task_id, field_id),
    FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
    FOREIGN KEY (field_id) REFERENCES project_task_field (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_task_field_value_field
    ON task_field_value (field_id, value);
