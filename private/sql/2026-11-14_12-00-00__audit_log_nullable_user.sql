-- Migration: allow authentication audit entries without a user account
-- effect: table:audit_log
--
-- Failed logins for unknown names have no user row to reference. Keep the
-- entry (with a NULL user_id) instead of dropping the audit trail or violating
-- the foreign key. Existing rows are preserved; deleting a user clears the
-- reference rather than deleting their audit history.
DROP TABLE IF EXISTS audit_log_nullable_user_migration;
CREATE TABLE audit_log_nullable_user_migration
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id     INTEGER      NULL,
    action_type INTEGER      NOT NULL,
    context     VARCHAR(255) NOT NULL DEFAULT '',
    created     DATETIME     NOT NULL,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
);
INSERT INTO audit_log_nullable_user_migration (id, user_id, action_type, context, created)
SELECT id, user_id, action_type, context, created FROM audit_log;
DROP TABLE audit_log;
ALTER TABLE audit_log_nullable_user_migration RENAME TO audit_log;
CREATE INDEX IF NOT EXISTS idx_audit_log_user ON audit_log (user_id);
