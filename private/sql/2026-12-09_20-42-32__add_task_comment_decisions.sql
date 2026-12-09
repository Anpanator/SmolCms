-- Migration: add task comment decisions.
-- effect: table:task_comment_decision
-- effect: table:task_comment_decision_option
-- effect: index:idx_task_comment_decision_option_decision
--
-- The flat schema already contains these tables, so IF NOT EXISTS keeps this
-- migration replay-safe there while still creating them on older databases.

CREATE TABLE IF NOT EXISTS task_comment_decision
(
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    comment_id       INTEGER  NOT NULL UNIQUE,
    type             TEXT     NOT NULL CHECK (type IN ('simple', 'options')),
    chosen_option_id INTEGER  NULL,
    decided_by_id    INTEGER  NULL,
    decided_at       DATETIME NULL,
    created          DATETIME NOT NULL,
    FOREIGN KEY (comment_id) REFERENCES task_comment (id) ON DELETE CASCADE,
    FOREIGN KEY (decided_by_id) REFERENCES user (id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS task_comment_decision_option
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    decision_id INTEGER NOT NULL,
    label       TEXT    NOT NULL,
    text        TEXT    NULL,
    position    INTEGER NOT NULL,
    UNIQUE (decision_id, position),
    FOREIGN KEY (decision_id) REFERENCES task_comment_decision (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_task_comment_decision_option_decision
    ON task_comment_decision_option (decision_id, position, id);
