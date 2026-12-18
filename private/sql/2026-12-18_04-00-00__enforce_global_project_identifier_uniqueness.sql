-- Migration: enforce case-insensitive global Project Short and Project ID uniqueness.
-- Existing rows are never renamed, renumbered, or otherwise rewritten. The
-- temporary guards stop before any index change when an operator must audit data.

CREATE TEMP TABLE smc120_guard_shorts (id INTEGER);
CREATE TEMP TRIGGER smc120_guard_shorts_abort
BEFORE INSERT ON smc120_guard_shorts
WHEN EXISTS (
    SELECT 1
    FROM project
    GROUP BY task_short COLLATE NOCASE
    HAVING COUNT(*) > 1
)
BEGIN
    SELECT RAISE(ABORT, 'Global Project Short uniqueness migration aborted: duplicate task_short values, including case variants; audit and resolve them before retrying.');
END;
INSERT INTO smc120_guard_shorts (id) VALUES (1);
DROP TRIGGER smc120_guard_shorts_abort;
DROP TABLE smc120_guard_shorts;

CREATE TEMP TABLE smc120_guard_project_ids (id INTEGER);
CREATE TEMP TRIGGER smc120_guard_project_ids_abort
BEFORE INSERT ON smc120_guard_project_ids
WHEN EXISTS (
    SELECT 1
    FROM project_task
    GROUP BY project_id_value COLLATE NOCASE
    HAVING COUNT(*) > 1
)
BEGIN
    SELECT RAISE(ABORT, 'Global Project ID uniqueness migration aborted: duplicate project_id_value values, including case variants; audit and resolve them before retrying.');
END;
INSERT INTO smc120_guard_project_ids (id) VALUES (1);
DROP TRIGGER smc120_guard_project_ids_abort;
DROP TABLE smc120_guard_project_ids;

CREATE TEMP TABLE smc120_guard_memberships (id INTEGER);
CREATE TEMP TRIGGER smc120_guard_memberships_abort
BEFORE INSERT ON smc120_guard_memberships
WHEN EXISTS (
    SELECT 1
    FROM project_task AS pt
    LEFT JOIN project AS p ON p.id = pt.project_id
    WHERE p.id IS NULL
       OR pt.project_id_value COLLATE NOCASE <>
          (p.task_short || '-' || pt.sequence) COLLATE NOCASE
)
BEGIN
    SELECT RAISE(ABORT, 'Global Project ID uniqueness migration aborted: a membership Project ID does not match its current project Short and sequence (or its project is missing); audit and resolve it before retrying.');
END;
INSERT INTO smc120_guard_memberships (id) VALUES (1);
DROP TRIGGER smc120_guard_memberships_abort;
DROP TABLE smc120_guard_memberships;

DROP INDEX IF EXISTS idx_project_task_project_id_value;
DROP INDEX IF EXISTS idx_project_task_short;
CREATE UNIQUE INDEX idx_project_task_short
    ON project (task_short COLLATE NOCASE);
CREATE UNIQUE INDEX idx_project_task_project_id_value
    ON project_task (project_id_value COLLATE NOCASE);
