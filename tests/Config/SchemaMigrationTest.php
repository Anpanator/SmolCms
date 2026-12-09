<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use PDO;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * Replays every shipped migration against the flat schema. This is the
 * consistency seam that A19 was hiding: the deployed order is --init-db (flat
 * schema) followed by every migration file.
 */
class SchemaMigrationTest extends SimpleTestCase
{
    public function testEveryMigrationAppliesCleanlyToTheFlatSchema(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec((string)file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql'));

        $files = glob(MIGRATION_DIR . '/*.sql');
        self::assertIsArray($files);
        sort($files);
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $sql = file_get_contents($file);
            self::assertIsString($sql, $file);
            self::assertNotSame('', trim($sql), $file);
            $pdo->exec($sql);
        }

        $tables = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('user_tag_usage', $tables);
        self::assertNotContains('article', $tables);

        $columns = $pdo->query('PRAGMA table_info(image)')->fetchAll(PDO::FETCH_ASSOC);
        self::assertContains('deleted_at', array_column($columns, 'name'));

        $indexes = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%'"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('idx_session_created', $indexes);
        self::assertContains('idx_image_status_upload_date', $indexes);
        self::assertContains('idx_image_user_upload_date', $indexes);

        foreach (['image_tag', 'user_tag_usage', 'tag_suggestion', 'tag_approval', 'audit_log', 'api_key'] as $table) {
            $foreignKeys = $pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);
            self::assertNotEmpty($foreignKeys, "Missing foreign keys on $table");
        }

        foreach (['project', 'project_member', 'project_state', 'project_task_field', 'task', 'project_task', 'task_dependency', 'task_field_value', 'task_comment', 'task_comment_decision', 'task_comment_decision_option'] as $table) {
            self::assertContains($table, $tables, "Missing project management table $table");
        }

        foreach (['project_member', 'project_state', 'project_task_field', 'project_task', 'task_dependency', 'task_field_value', 'task_comment', 'task_comment_decision', 'task_comment_decision_option'] as $table) {
            $foreignKeys = $pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);
            self::assertNotEmpty($foreignKeys, "Missing foreign keys on $table");
        }

        foreach ([
            'idx_project_member_user',
            'idx_project_state_mandatory_kind',
            'idx_project_task_project_id_value',
            'idx_project_task_project_state_changed',
            'idx_project_task_project_state_priority',
            'idx_task_dependency_depends_on',
            'idx_task_field_value_field',
            'idx_task_comment_task',
            'idx_task_comment_decision_option_decision',
        ] as $index) {
            self::assertContains($index, $indexes, "Missing project management index $index");
        }
    }

    public function testDecisionMigrationAddsTablesToOlderSchemas(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec((string)file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql'));
        $pdo->exec('DROP TABLE task_comment_decision_option');
        $pdo->exec('DROP TABLE task_comment_decision');

        $files = glob(MIGRATION_DIR . '/*__add_task_comment_decisions.sql');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $migration = file_get_contents($files[0]);
        self::assertIsString($migration);
        $pdo->exec($migration);

        $tables = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'task_comment_decision%'"
        )->fetchAll(PDO::FETCH_COLUMN);
        sort($tables);
        self::assertSame(['task_comment_decision', 'task_comment_decision_option'], $tables);

        $indexes = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%'"
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('idx_task_comment_decision_option_decision', $indexes);

        foreach (['task_comment_decision', 'task_comment_decision_option'] as $table) {
            $foreignKeys = $pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);
            self::assertNotEmpty($foreignKeys, "Missing foreign keys on $table");
        }
    }

    public function testRejectedStateMigrationBackfillsAndPreservesExistingStates(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $oldSchema = file_get_contents(
            ROOT_DIR . '/private/sql/2026-12-06_00-00-00__create_project_management_tables.sql'
        );
        self::assertIsString($oldSchema);
        $pdo->exec($oldSchema);

        $insertProject = $pdo->prepare(
            'INSERT INTO project (id, name, slug, task_short, owner_id, next_task_number, created) '
            . 'VALUES (?, ?, ?, ?, 1, 1, ?)'
        );
        self::assertNotFalse($insertProject);
        $insertProject->execute([1, 'Trailing state', 'trailing-state', 'TR', '2026-12-06 10:00:00']);
        $insertProject->execute([2, 'Custom rejected', 'custom-rejected', 'CR', '2026-12-06 10:00:00']);

        $insertState = $pdo->prepare(
            'INSERT INTO project_state (id, project_id, name, kind, position) VALUES (?, ?, ?, ?, ?)'
        );
        self::assertNotFalse($insertState);
        $trailingStates = [
            [1, 'Refinement', 'custom', 1],
            [2, 'TODO', 'todo', 2],
            [3, 'WIP', 'wip', 3],
            [4, 'QA', 'custom', 4],
            [5, 'Done', 'done', 5],
            [6, 'Audit', 'custom', 6],
        ];
        foreach ($trailingStates as [$id, $name, $kind, $position]) {
            $insertState->execute([$id, 1, $name, $kind, $position]);
        }
        $customRejectedStates = [
            [7, 'Refinement', 'custom', 1],
            [8, 'TODO', 'todo', 2],
            [9, 'WIP', 'wip', 3],
            [10, 'QA', 'custom', 4],
            [11, 'Done', 'done', 5],
            [12, 'Rejected', 'custom', 6],
        ];
        foreach ($customRejectedStates as [$id, $name, $kind, $position]) {
            $insertState->execute([$id, 2, $name, $kind, $position]);
        }

        $files = glob(MIGRATION_DIR . '/*__add_rejected_project_state.sql');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $migration = file_get_contents($files[0]);
        self::assertIsString($migration);
        $pdo->exec($migration);
        $pdo->exec($migration);

        $firstProjectStates = $pdo->query(
            'SELECT id, name, kind, position FROM project_state WHERE project_id = 1 ORDER BY position, id'
        )->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(
            ['Refinement', 'TODO', 'WIP', 'QA', 'Done', 'Rejected', 'Audit'],
            array_column($firstProjectStates, 'name'),
        );
        self::assertSame(
            ['custom', 'todo', 'wip', 'custom', 'done', 'rejected', 'custom'],
            array_column($firstProjectStates, 'kind'),
        );
        self::assertSame([1, 2, 3, 4, 5, 6, 7], array_column($firstProjectStates, 'position'));
        self::assertSame([1, 2, 3, 4, 5], array_slice(array_column($firstProjectStates, 'id'), 0, 5));
        self::assertGreaterThan(12, $firstProjectStates[5]['id']);
        self::assertSame(6, $firstProjectStates[6]['id']);

        $secondProjectStates = $pdo->query(
            'SELECT id, name, kind, position FROM project_state WHERE project_id = 2 ORDER BY position, id'
        )->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(
            ['Refinement', 'TODO', 'WIP', 'QA', 'Done', 'Rejected'],
            array_column($secondProjectStates, 'name'),
        );
        self::assertSame('rejected', $secondProjectStates[5]['kind']);
        self::assertSame(12, $secondProjectStates[5]['id']);
        self::assertSame(6, $secondProjectStates[5]['position']);

        $rejectedCounts = $pdo->query(
            "SELECT project_id, COUNT(*) AS total FROM project_state WHERE kind = 'rejected' GROUP BY project_id"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame([1 => 1, 2 => 1], $rejectedCounts);

        $insertProject->execute([3, 'Post-migration', 'post-migration', 'PM', '2026-12-06 10:00:00']);
        $insertState->execute([99, 3, 'Rejected', 'rejected', 1]);
        self::assertSame(
            1,
            (int)$pdo->query("SELECT COUNT(*) FROM project_state WHERE id = 99 AND kind = 'rejected'")
                ->fetchColumn(),
        );
    }

    public function testProjectTaskLookupsUseIndexesWithoutTemporarySort(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec((string)file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql'));

        $plans = [
            'SELECT id FROM project_task WHERE project_id_value = \'ABC-1\'',
            'SELECT id FROM project_task WHERE project_id = 1 AND state_id = 2',
            'SELECT id FROM project_member WHERE user_id = 1 ORDER BY project_id',
            'SELECT id FROM project_task WHERE task_id = 1',
            'SELECT id FROM task_comment WHERE task_id = 1 ORDER BY id',
            'SELECT id FROM task_comment_decision WHERE comment_id = 1',
            'SELECT id FROM task_comment_decision_option WHERE decision_id = 1 ORDER BY position',
        ];
        foreach ($plans as $sql) {
            $plan = $pdo->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(PDO::FETCH_ASSOC);
            $planText = implode("\n", array_column($plan, 'detail'));
            self::assertStringContainsString('INDEX', $planText, "Expected an index for: $sql\n$planText");
        }
    }

    public function testGalleryQueryPlansUseTheNewIndexesWithoutTemporarySort(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec((string)file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql'));

        $acceptedPlan = $pdo->query(
            "EXPLAIN QUERY PLAN SELECT id, user_id FROM image "
            . "WHERE status = 'accepted' AND deleted_at IS NULL "
            . 'ORDER BY upload_date DESC, id DESC LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);
        $acceptedPlanText = implode("\n", array_column($acceptedPlan, 'detail'));
        self::assertStringContainsString('idx_image_status_upload_date', $acceptedPlanText);
        self::assertStringNotContainsString('TEMP B-TREE', $acceptedPlanText);

        foreach ([
            "SELECT id, user_id FROM image WHERE status = 'accepted' AND deleted_at IS NULL "
            . 'ORDER BY upload_date DESC, id DESC LIMIT 20',
            "SELECT id, user_id FROM image WHERE status = 'pending_review' AND user_id = 5 "
            . 'AND deleted_at IS NULL ORDER BY upload_date DESC, id DESC LIMIT 20',
        ] as $sql) {
            $plan = $pdo->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(PDO::FETCH_ASSOC);
            self::assertStringNotContainsString('TEMP B-TREE', implode("\n", array_column($plan, 'detail')));
        }
    }
}
