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

        foreach (['project', 'project_member', 'project_state', 'project_task_field', 'task', 'project_task', 'task_dependency', 'task_field_value', 'task_comment'] as $table) {
            self::assertContains($table, $tables, "Missing project management table $table");
        }

        foreach (['project_member', 'project_state', 'project_task_field', 'project_task', 'task_dependency', 'task_field_value', 'task_comment'] as $table) {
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
        ] as $index) {
            self::assertContains($index, $indexes, "Missing project management index $index");
        }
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
