-- Migration: create task comment table.
-- effect: table:task_comment
-- effect: index:idx_task_comment_task

CREATE TABLE IF NOT EXISTS task_comment
(
    id        INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id   INTEGER  NOT NULL,
    author_id INTEGER  NOT NULL,
    body      TEXT     NOT NULL,
    created   DATETIME NOT NULL,
    updated   DATETIME NOT NULL,
    FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
    FOREIGN KEY (author_id) REFERENCES user (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_task_comment_task
    ON task_comment (task_id, id);
