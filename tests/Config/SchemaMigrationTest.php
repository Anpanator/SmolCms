<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use PDO;
use PDOException;
use RuntimeException;
use SmolCms\Service\Core\CliCommand\MigrationsExecutor;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * Replays every shipped migration over the frozen historical schema in
 * private/init/schema_baseline.sql and compares the result with a fresh
 * --init-db schema. --init-db records every shipped migration, so a fresh
 * install has no migration history left to replay; migrations are the upgrade
 * path for databases initialized from an older schema.
 */
class SchemaMigrationTest extends SimpleTestCase
{
    private const string NEW_FOREIGN_KEY_MIGRATION =
        '2026-12-10_17-17-36__add_image_and_tag_foreign_keys_and_filename_indexes.sql';
    private const string TASK_REVISION_MIGRATION =
        '2026-12-12_03-41-50__add_task_revision.sql';

    public function testEveryMigrationAppliesCleanlyToTheHistoricalBaseline(): void
    {
        $pdo = $this->createMigratedDatabase();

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
        self::assertContains('idx_image_visible_upload_date', $indexes);
        self::assertContains('idx_image_sample_filename', $indexes);
        self::assertContains('idx_image_download_filename', $indexes);
        self::assertContains('idx_tag_category', $indexes);

        foreach (['image', 'tag', 'image_tag', 'user_tag_usage', 'tag_suggestion', 'tag_approval', 'audit_log', 'api_key'] as $table) {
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

        $taskColumns = $pdo->query('PRAGMA table_info(task)')->fetchAll(PDO::FETCH_ASSOC);
        $revisionColumn = $taskColumns
            |> array_filter(?, static fn(array $column): bool => $column['name'] === 'revision')
            |> array_values(...);
        self::assertCount(1, $revisionColumn);
        self::assertSame('INTEGER', $revisionColumn[0]['type']);
        self::assertSame(1, (int)$revisionColumn[0]['notnull']);
        self::assertSame('1', (string)$revisionColumn[0]['dflt_value']);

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
        $pdo = $this->createFlatDatabase();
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

    public function testTaskRevisionMigrationDefaultsExistingTasksAndPreservesSequence(): void
    {
        $pdo = $this->createBaselineDatabase();
        $this->applyMigrations($pdo, self::TASK_REVISION_MIGRATION);

        $pdo->exec(
            "INSERT INTO task (id, title, description, priority, created, updated) "
            . "VALUES (40, 'Existing task', '', 5, '2026-12-12 01:00:00', '2026-12-12 01:00:00')"
        );
        $pdo->exec(
            "INSERT INTO task (id, title, description, priority, created, updated) "
            . "VALUES (50, 'Deleted high-water task', '', 5, '2026-12-12 01:00:00', '2026-12-12 01:00:00')"
        );
        $pdo->exec('DELETE FROM task WHERE id = 50');

        $migration = file_get_contents(MIGRATION_DIR . '/' . self::TASK_REVISION_MIGRATION);
        self::assertIsString($migration);
        $pdo->exec($migration);

        self::assertSame(
            1,
            (int)$pdo->query('SELECT revision FROM task WHERE id = 40')->fetchColumn(),
        );
        $pdo->exec(
            "INSERT INTO task (title, description, priority, created, updated) "
            . "VALUES ('New task', '', 5, '2026-12-12 01:00:00', '2026-12-12 01:00:00')"
        );
        self::assertSame(51, (int)$pdo->lastInsertId());
        self::assertSame(
            1,
            (int)$pdo->query('SELECT revision FROM task WHERE id = 51')->fetchColumn(),
        );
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
        self::assertSame(
            [1, 2, 3, 4, 5],
            array_column($firstProjectStates, 'id')
                |> array_slice(?, 0, 5),
        );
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
        $pdo = $this->createFlatDatabase();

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
            $planText = $plan
                |> array_column(?, 'detail')
                |> implode("\n", ?);
            self::assertStringContainsString('INDEX', $planText, "Expected an index for: $sql\n$planText");
        }
    }

    public function testGalleryQueryPlansUseTheNewIndexesWithoutTemporarySort(): void
    {
        $pdo = $this->createFlatDatabase();

        $acceptedPlan = $pdo->query(
            "EXPLAIN QUERY PLAN SELECT id, user_id FROM image "
            . "WHERE status = 'accepted' AND deleted_at IS NULL "
            . 'ORDER BY upload_date DESC, id DESC LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);
        $acceptedPlanText = $acceptedPlan
            |> array_column(?, 'detail')
            |> implode("\n", ?);
        self::assertStringContainsString('idx_image_status_upload_date', $acceptedPlanText);
        self::assertStringNotContainsString('TEMP B-TREE', $acceptedPlanText);

        // Merged accepted/pending page: one ordered index scan, no PHP merge and
        // no temporary sort for either the per-viewer or the moderator variant.
        $mergedPlans = [
            "SELECT id, user_id FROM image WHERE deleted_at IS NULL "
            . "AND (status = 'accepted' OR (status = 'pending_review' AND user_id = 5)) "
            . 'ORDER BY upload_date DESC, id DESC LIMIT 20 OFFSET 400',
            "SELECT id, user_id FROM image WHERE deleted_at IS NULL "
            . "AND status IN ('accepted', 'pending_review') "
            . 'ORDER BY upload_date DESC, id DESC LIMIT 20 OFFSET 400',
        ];
        foreach ($mergedPlans as $sql) {
            $plan = $pdo->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(PDO::FETCH_ASSOC);
            $planText = $plan
                |> array_column(?, 'detail')
                |> implode("\n", ?);
            self::assertStringContainsString(
                'idx_image_visible_upload_date',
                $planText,
                "Expected the merged page query to use its index:\n$sql\n$planText",
            );
            self::assertStringNotContainsString(
                'TEMP B-TREE',
                $planText,
                "Merged page query must not sort in PHP or a temporary B-tree:\n$sql\n$planText",
            );
        }

        foreach ([
            "SELECT id, user_id FROM image WHERE status = 'accepted' AND deleted_at IS NULL "
            . 'ORDER BY upload_date DESC, id DESC LIMIT 20',
            "SELECT id, user_id FROM image WHERE status = 'pending_review' AND user_id = 5 "
            . 'AND deleted_at IS NULL ORDER BY upload_date DESC, id DESC LIMIT 20',
        ] as $sql) {
            $plan = $pdo->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(PDO::FETCH_ASSOC);
            self::assertStringNotContainsString(
                'TEMP B-TREE',
                $plan
                    |> array_column(?, 'detail')
                    |> implode("\n", ?),
            );
        }
    }

    public function testMigratedSchemaMatchesFlatSchemaTableByTable(): void
    {
        $differences = $this->schemaDifferences(
            $this->describeSchema($this->createFlatDatabase()),
            $this->describeSchema($this->createMigratedDatabase()),
        );

        self::assertSame(
            [],
            $differences,
            "Schema drift between init_sqlite.sql and init_sqlite.sql + migrations:\n"
            . implode("\n", $differences),
        );
    }

    public function testSchemaParityDetectsChangesAppliedToOneSourceOnly(): void
    {
        $flatDatabase = $this->createFlatDatabase();
        $migratedDatabase = $this->createMigratedDatabase();
        $flatSchema = $this->describeSchema($flatDatabase);
        $migratedSchema = $this->describeSchema($migratedDatabase);
        self::assertSame([], $this->schemaDifferences($flatSchema, $migratedSchema));

        // Simulate an index added only to init_sqlite.sql.
        $flatWithIndex = $this->createFlatDatabase();
        $flatWithIndex->exec('CREATE INDEX idx_init_only_drift ON image (checksum)');
        self::assertNotSame([], $this->schemaDifferences($flatSchema, $this->describeSchema($flatWithIndex)));

        // Simulate a table added only to init_sqlite.sql. Baseline+migrations
        // cannot contain it because schema_baseline.sql is frozen.
        $flatWithTable = $this->createFlatDatabase();
        $flatWithTable->exec('CREATE TABLE init_only_drift (id INTEGER PRIMARY KEY)');
        self::assertNotSame([], $this->schemaDifferences($flatSchema, $this->describeSchema($flatWithTable)));

        // Simulate a column added only by a migration.
        $migratedDatabase->exec('ALTER TABLE image ADD COLUMN migration_only_drift TEXT NULL');
        self::assertNotSame([], $this->schemaDifferences($migratedSchema, $this->describeSchema($migratedDatabase)));
    }

    public function testSchemaParityDetectsMissingTagRebuildInNewMigration(): void
    {
        $migration = $this->newMigrationSql();
        $withoutTagRebuild = preg_replace('/-- tag-rebuild-start\b.*?-- tag-rebuild-end\b/s', '', $migration);
        self::assertIsString($withoutTagRebuild);
        self::assertNotSame($migration, $withoutTagRebuild);

        $pdo = $this->createBaselineDatabase();
        $this->applyMigrations($pdo, self::NEW_FOREIGN_KEY_MIGRATION);
        $pdo->exec($withoutTagRebuild);

        $differences = $this->schemaDifferences(
            $this->describeSchema($this->createFlatDatabase()),
            $this->describeSchema($pdo),
        );
        self::assertNotSame([], $differences);
        $diffText = implode("\n", $differences);
        self::assertStringContainsString('Table tag differs', $diffText);
        self::assertStringContainsString('foreignKeys', $diffText);
    }

    public function testImageFilenameLookupsUseDedicatedIndexes(): void
    {
        $pdo = $this->createMigratedDatabase();

        $lookups = [
            'sample_filename' => 'idx_image_sample_filename',
            'download_filename' => 'idx_image_download_filename',
        ];
        foreach ($lookups as $column => $index) {
            // Matches ImageEntityService::findOneByColumn(), which backs
            // findOneBySampleFilename() and findOneByDownloadFilename().
            $sql = "SELECT * FROM image WHERE $column = 'lookup.webp' LIMIT 1";
            $plan = $pdo->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(PDO::FETCH_ASSOC);
            $planText = $plan
                |> array_column(?, 'detail')
                |> implode("\n", ?);
            self::assertStringContainsString(
                'SEARCH image USING INDEX ' . $index,
                $planText,
                "Expected the filename lookup to use $index:\n$sql\n$planText",
            );
            self::assertStringNotContainsString('SCAN image', $planText, "Filename lookup still scans image:\n$sql\n$planText");
        }
    }

    public function testTagCategoryLookupUsesTheCascadeIndex(): void
    {
        $pdo = $this->createMigratedDatabase();

        $sql = 'SELECT id FROM tag WHERE category_id = 1';
        $plan = $pdo->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(PDO::FETCH_ASSOC);
        $planText = $plan
            |> array_column(?, 'detail')
            |> implode("\n", ?);
        self::assertStringContainsString('idx_tag_category', $planText, "Expected the category lookup to use idx_tag_category:\n$planText");
        self::assertStringNotContainsString('SCAN tag', $planText, "Category lookup still scans tag:\n$planText");
    }

    public function testImageUserForeignKeyCascadesAndRejectsOrphanRows(): void
    {
        $pdo = $this->createMigratedDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');

        $userForeignKey = $this->findForeignKey($pdo, 'image', 'user_id');
        self::assertNotNull($userForeignKey);
        self::assertSame('user', $userForeignKey['table']);
        self::assertSame('id', $userForeignKey['to']);
        self::assertSame('CASCADE', $userForeignKey['on_delete']);

        $this->insertUser($pdo, 1);
        $this->insertImage($pdo, 10, 1);

        $this->assertForeignKeyRejected(
            $pdo,
            "INSERT INTO image (user_id, upload_date, checksum, original_extension) "
            . "VALUES (999, '2026-12-10 00:00:00', '" . str_repeat('f', 64) . "', 'png')",
        );

        $pdo->exec('DELETE FROM user WHERE id = 1');
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM image')->fetchColumn());
    }

    public function testTagCategoryForeignKeyCascadesAndRejectsOrphanRows(): void
    {
        $pdo = $this->createMigratedDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');

        $categoryForeignKey = $this->findForeignKey($pdo, 'tag', 'category_id');
        self::assertNotNull($categoryForeignKey);
        self::assertSame('tag_category', $categoryForeignKey['table']);
        self::assertSame('id', $categoryForeignKey['to']);
        self::assertSame('CASCADE', $categoryForeignKey['on_delete']);

        $this->insertUser($pdo, 1);
        $this->insertImage($pdo, 10, 1);
        $pdo->exec("INSERT INTO tag_category (id, name) VALUES (9999, 'Schema test category')");
        $pdo->exec(
            "INSERT INTO tag (name, category_id, usage_count) VALUES ('schema-test-tag', 9999, 1)"
        );
        $tagId = (int)$pdo->lastInsertId();
        self::assertGreaterThan(0, $tagId);
        $pdo->exec("INSERT INTO image_tag (image_id, tag_id) VALUES (10, $tagId)");
        $pdo->exec("INSERT INTO user_tag_usage (user_id, tag_id, usage_count) VALUES (1, $tagId, 1)");
        $pdo->exec(
            "INSERT INTO tag_approval (tag_id, user_id, created) VALUES ($tagId, 1, '2026-12-10 00:00:00')"
        );

        $this->assertForeignKeyRejected(
            $pdo,
            "INSERT INTO tag (name, category_id) VALUES ('orphan-category-tag', 999)",
        );

        $pdo->exec('DELETE FROM tag_category WHERE id = 9999');

        self::assertSame(
            0,
            (int)$pdo->query('SELECT COUNT(*) FROM tag WHERE id = ' . $tagId)->fetchColumn(),
            'Deleting the category must cascade to tag',
        );
        foreach (['image_tag', 'user_tag_usage', 'tag_approval'] as $table) {
            self::assertSame(
                0,
                (int)$pdo->query('SELECT COUNT(*) FROM ' . $table . ' WHERE tag_id = ' . $tagId)->fetchColumn(),
                "Deleting the category must cascade to $table",
            );
        }
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM image')->fetchColumn());
    }

    public function testNewMigrationUpgradesPreChangeSchemaAndPreservesAllRows(): void
    {
        $pdo = $this->createPreChangeDatabase();
        self::assertNull($this->findForeignKey($pdo, 'image', 'user_id'));
        self::assertNull($this->findForeignKey($pdo, 'tag', 'category_id'));
        $preChangeIndexes = $this->indexNames($pdo);
        self::assertNotContains('idx_image_sample_filename', $preChangeIndexes);
        self::assertNotContains('idx_image_download_filename', $preChangeIndexes);
        self::assertNotContains('idx_tag_category', $preChangeIndexes);

        $this->seedUpgradeFixture($pdo);
        $before = $this->snapshotDataTables($pdo);
        foreach ($before as $table => $rows) {
            self::assertNotEmpty($rows, "Upgrade fixture left $table empty");
        }

        $pdo->exec($this->newMigrationSql());

        $this->assertNewForeignKeysAndIndexes($pdo);
        self::assertSame(
            $before,
            $this->snapshotDataTables($pdo),
            'The image/tag rebuild must preserve every row and column',
        );
        self::assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testNewMigrationAbortsAndRollsBackWhenOrphanRowsExist(): void
    {
        $pdo = $this->createPreChangeDatabase();
        $this->recordPreChangeMigrations($pdo);
        $this->insertUser($pdo, 1);
        $this->insertImage($pdo, 10, 1);
        $this->insertImage($pdo, 11, 999);
        $pdo->exec(
            "INSERT INTO tag (id, name, category_id, usage_count) VALUES (10000, 'orphan-tag', 999, 0)"
        );

        $schemaBefore = $this->describeSchema($pdo);
        $rowsBefore = $this->snapshotDataTables($pdo);
        $migrationRowsBefore = $this->migrationLedger($pdo);

        $executor = new MigrationsExecutor(
            MIGRATION_DIR,
            $pdo,
            new FileSystemAccessService(MIGRATION_DIR, dirname(MIGRATION_BASELINE_FILE)),
            MIGRATION_BASELINE_FILE,
        );
        ob_start();
        try {
            $executor->execute([], true);
            self::fail('The migration must abort when image or tag rows reference missing parents.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString(
                'no_orphaned_image_or_tag_rows',
                $exception->getMessage(),
            );
        } finally {
            ob_end_clean();
        }

        self::assertSame($schemaBefore, $this->describeSchema($pdo));
        self::assertSame($rowsBefore, $this->snapshotDataTables($pdo));
        self::assertSame($migrationRowsBefore, $this->migrationLedger($pdo));
        self::assertNotContains('schema_migration_orphan_guard', $this->tableNames($pdo));
    }

    public function testNewMigrationPreservesAutoincrementHighWaterMarks(): void
    {
        $pdo = $this->createPreChangeDatabase();
        $this->insertUser($pdo, 1);
        $this->insertImage($pdo, 50, 1);
        $this->insertImage($pdo, 100, 1);
        $pdo->exec('DELETE FROM image WHERE id = 100');
        // Remove the imported tag rows and their AUTOINCREMENT high-water mark
        // so the fixture uses the same 50/100 ids as the image case below.
        $pdo->exec('DELETE FROM tag');
        $pdo->exec("DELETE FROM sqlite_sequence WHERE name = 'tag'");
        $pdo->exec(
            "INSERT INTO tag (id, name, category_id, usage_count) VALUES (50, 'sequence-tag-50', 1, 0)"
        );
        $pdo->exec(
            "INSERT INTO tag (id, name, category_id, usage_count) VALUES (100, 'sequence-tag-100', 1, 0)"
        );
        $pdo->exec('DELETE FROM tag WHERE id = 100');

        self::assertSame(100, $this->sequenceValue($pdo, 'image'));
        self::assertSame(100, $this->sequenceValue($pdo, 'tag'));

        $pdo->exec($this->newMigrationSql());

        self::assertSame(100, $this->sequenceValue($pdo, 'image'));
        self::assertSame(100, $this->sequenceValue($pdo, 'tag'));

        $pdo->exec(
            "INSERT INTO image (user_id, upload_date, checksum, original_extension) "
            . "VALUES (1, '2026-12-10 00:00:00', '" . str_repeat('c', 64) . "', 'png')"
        );
        self::assertSame(101, (int)$pdo->lastInsertId());
        $pdo->exec(
            "INSERT INTO tag (name, category_id, usage_count) VALUES ('sequence-tag-new', 1, 0)"
        );
        self::assertSame(101, (int)$pdo->lastInsertId());
    }

    private function createFlatDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($sql);
        $pdo->exec($sql);
        return $pdo;
    }

    private function createBaselineDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = file_get_contents(ROOT_DIR . '/private/init/schema_baseline.sql');
        self::assertIsString($sql);
        $pdo->exec($sql);
        // The migration runner disables foreign keys while applying files so
        // table rebuilds do not cascade through child rows.
        $pdo->exec('PRAGMA foreign_keys = OFF');
        return $pdo;
    }

    private function createMigratedDatabase(): PDO
    {
        $pdo = $this->createBaselineDatabase();
        $this->applyMigrations($pdo);
        return $pdo;
    }

    /**
     * Builds the schema that existed before this task's migration. This is a
     * real upgrade path: the historical baseline plus every older migration.
     */
    private function createPreChangeDatabase(): PDO
    {
        $pdo = $this->createBaselineDatabase();
        $this->applyMigrations($pdo, self::NEW_FOREIGN_KEY_MIGRATION);
        return $pdo;
    }

    /**
     * @param string|null $excludeFilename Migration to skip, for pre-change schemas.
     */
    private function applyMigrations(PDO $pdo, ?string $excludeFilename = null): void
    {
        foreach ($this->migrationFiles() as $file) {
            if ($excludeFilename !== null && basename($file) === $excludeFilename) {
                continue;
            }
            $sql = file_get_contents($file);
            self::assertIsString($sql, $file);
            self::assertNotSame('', trim($sql), $file);
            $pdo->exec($sql);
        }
    }

    /**
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        $files = glob(MIGRATION_DIR . '/*.sql');
        self::assertIsArray($files);
        sort($files);
        self::assertNotEmpty($files);
        return $files;
    }

    private function newMigrationSql(): string
    {
        $path = MIGRATION_DIR . '/' . self::NEW_FOREIGN_KEY_MIGRATION;
        $sql = file_get_contents($path);
        self::assertIsString($sql, $path);
        return $sql;
    }

    private function recordPreChangeMigrations(PDO $pdo): void
    {
        $insert = $pdo->prepare(
            'INSERT INTO migration (filename, checksum) VALUES (:filename, :checksum)'
        );
        self::assertNotFalse($insert);
        foreach ($this->migrationFiles() as $file) {
            if (basename($file) === self::NEW_FOREIGN_KEY_MIGRATION) {
                continue;
            }
            $sql = file_get_contents($file);
            self::assertIsString($sql, $file);
            $insert->execute([
                'filename' => basename($file),
                'checksum' => hash('sha256', $sql),
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function migrationLedger(PDO $pdo): array
    {
        return $pdo->query('SELECT filename FROM migration ORDER BY filename')->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function describeSchema(PDO $pdo): array
    {
        $tables = $pdo->query(
            "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )->fetchAll(PDO::FETCH_ASSOC);
        $schema = [];
        foreach ($tables as $tableRow) {
            $table = (string)$tableRow['name'];
            $schema[$table] = $this->describeTable(
                $pdo,
                $table,
                is_string($tableRow['sql']) ? $tableRow['sql'] : null,
            );
        }
        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function describeTable(PDO $pdo, string $table, ?string $sql): array
    {
        $columns = [];
        foreach ($this->pragma($pdo, 'table_info', $table) as $column) {
            $columns[] = [
                'name' => (string)$column['name'],
                'type' => (string)$column['type'],
                'notNull' => (int)$column['notnull'],
                'default' => $column['dflt_value'] === null ? null : (string)$column['dflt_value'],
                'primaryKey' => (int)$column['pk'],
            ];
        }

        $indexes = [];
        foreach ($this->pragma($pdo, 'index_list', $table) as $index) {
            $indexName = (string)$index['name'];
            $indexColumns = [];
            foreach ($this->pragma($pdo, 'index_xinfo', $indexName) as $indexColumn) {
                if ((int)$indexColumn['key'] !== 1) {
                    continue;
                }
                $indexColumns[] = [
                    'name' => $indexColumn['name'] === null ? null : (string)$indexColumn['name'],
                    'descending' => (int)$indexColumn['desc'],
                    'collation' => $indexColumn['coll'] === null ? null : (string)$indexColumn['coll'],
                ];
            }
            $indexSql = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'index' AND name = :name");
            self::assertNotFalse($indexSql);
            $indexSql->execute(['name' => $indexName]);
            $indexSqlText = $indexSql->fetchColumn();
            $indexes[$indexName] = [
                'unique' => (int)$index['unique'],
                'partial' => (int)($index['partial'] ?? 0),
                'where' => is_string($indexSqlText) ? $this->indexWhere($indexSqlText) : null,
                'columns' => $indexColumns,
            ];
        }
        ksort($indexes);

        $foreignKeys = [];
        foreach ($this->pragma($pdo, 'foreign_key_list', $table) as $foreignKey) {
            $foreignKeys[] = [
                'sequence' => (int)$foreignKey['seq'],
                'table' => (string)$foreignKey['table'],
                'from' => (string)$foreignKey['from'],
                'to' => (string)$foreignKey['to'],
                'onUpdate' => (string)$foreignKey['on_update'],
                'onDelete' => (string)$foreignKey['on_delete'],
                'match' => (string)$foreignKey['match'],
            ];
        }
        usort(
            $foreignKeys,
            static fn(array $left, array $right): int => [$left['table'], $left['from'], $left['sequence']]
                <=> [$right['table'], $right['from'], $right['sequence']],
        );

        return [
            'sql' => $sql === null ? null : $this->normalizeTableSql($sql),
            'columns' => $columns,
            'indexes' => $indexes,
            'foreignKeys' => $foreignKeys,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pragma(PDO $pdo, string $pragma, string $identifier): array
    {
        $statement = $pdo->query(
            'PRAGMA ' . $pragma . '(' . $this->quoteIdentifier($identifier) . ')'
        );
        self::assertNotFalse($statement);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, array<string, mixed>> $flat
     * @param array<string, array<string, mixed>> $migrated
     * @return list<string>
     */
    private function schemaDifferences(array $flat, array $migrated): array
    {
        $differences = [];
        $tables = array_keys($flat)
            |> array_merge(?, array_keys($migrated))
            |> array_unique(...);
        sort($tables);
        foreach ($tables as $table) {
            if (!isset($flat[$table])) {
                $differences[] = "Table only in migrated schema: $table";
                continue;
            }
            if (!isset($migrated[$table])) {
                $differences[] = "Table only in flat schema: $table";
                continue;
            }
            foreach (['sql', 'columns', 'indexes', 'foreignKeys'] as $part) {
                if ($flat[$table][$part] === $migrated[$table][$part]) {
                    continue;
                }
                $differences[] = sprintf(
                    "Table %s differs in %s\n  flat: %s\n  migrated: %s",
                    $table,
                    $part,
                    $this->renderSchemaValue($flat[$table][$part]),
                    $this->renderSchemaValue($migrated[$table][$part]),
                );
            }
        }
        return $differences;
    }

    private function renderSchemaValue(mixed $value): string
    {
        $rendered = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $rendered === false ? var_export($value, true) : $rendered;
    }

    private function normalizeTableSql(string $sql): string
    {
        $withoutComments = preg_replace('/--[^\r\n]*/', '', $sql) ?? $sql;
        $unquoted = preg_replace('/"([A-Za-z_][A-Za-z0-9_]*)"/', '$1', $withoutComments);
        return $this->normalizeWhitespace($unquoted ?? $withoutComments);
    }

    private function indexWhere(string $sql): ?string
    {
        if (preg_match('/\bWHERE\b(.*)$/is', $sql, $matches) !== 1) {
            return null;
        }
        return $this->normalizeWhitespace($matches[1]);
    }

    private function normalizeWhitespace(string $sql): string
    {
        return ($sql |> preg_replace('/\s+/', ' ', ?) ?? $sql)
            |> trim(...);
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findForeignKey(PDO $pdo, string $table, string $column): ?array
    {
        foreach ($this->pragma($pdo, 'foreign_key_list', $table) as $foreignKey) {
            if (($foreignKey['from'] ?? null) === $column) {
                return $foreignKey;
            }
        }
        return null;
    }

    private function insertUser(PDO $pdo, int $id): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO user (id, login_name, password, display_name, state, register_date, access_level) '
            . 'VALUES (:id, :login_name, :password, :display_name, :state, :register_date, :access_level)'
        );
        self::assertNotFalse($statement);
        $statement->execute([
            'id' => $id,
            'login_name' => 'schema-test-user-' . $id,
            'password' => 'hash',
            'display_name' => 'Schema Test User ' . $id,
            'state' => 'active',
            'register_date' => '2026-12-10 00:00:00',
            'access_level' => 10,
        ]);
    }

    private function insertImage(PDO $pdo, int $id, int $userId): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO image (id, user_id, upload_date, checksum, original_extension) '
            . 'VALUES (:id, :user_id, :upload_date, :checksum, :original_extension)'
        );
        self::assertNotFalse($statement);
        $statement->execute([
            'id' => $id,
            'user_id' => $userId,
            'upload_date' => '2026-12-10 00:00:00',
            'checksum' => hash('sha256', 'schema-test-image-' . $id),
            'original_extension' => 'png',
        ]);
    }

    private function seedUpgradeFixture(PDO $pdo): void
    {
        $this->insertUser($pdo, 1);
        $this->insertUser($pdo, 2);
        $pdo->exec(
            "INSERT INTO image "
            . "(id, user_id, upload_date, status, checksum, original_extension, thumb_filename, sample_filename, download_filename, width, height, format, file_size, deleted_at) "
            . "VALUES "
            . "(10, 1, '2026-01-02 03:04:05', 'accepted', '" . str_repeat('a', 64) . "', 'png', "
            . "'thumb-a.avif', 'sample-a.webp', 'download-a.png', 640, 480, 'webp', 12345, NULL), "
            . "(11, 2, '2026-01-03 04:05:06', 'pending_review', '" . str_repeat('b', 64) . "', 'jpeg', "
            . "NULL, 'sample-b.webp', NULL, NULL, 1080, 'jpeg', 0, '2026-01-04 05:06:07')"
        );
        $pdo->exec(
            "INSERT INTO tag (id, name, category_id, usage_count) VALUES "
            . "(10000, 'upgrade-tag-one', 1, 7), (10001, 'upgrade-tag-two', 2, 0)"
        );
        $pdo->exec(
            'INSERT INTO image_tag (image_id, tag_id) VALUES (10, 10000), (10, 10001), (11, 10000)'
        );
        $pdo->exec(
            'INSERT INTO user_tag_usage (user_id, tag_id, usage_count, last_used_at) VALUES '
            . "(1, 10000, 3, '2026-01-05 00:00:00'), (2, 10000, 1, NULL), (1, 10001, 0, '2026-01-06 00:00:00')"
        );
        $pdo->exec(
            'INSERT INTO tag_suggestion (image_id, tag_name, user_id, created) VALUES '
            . "(10, 'suggested-one', 1, '2026-01-07 00:00:00'), "
            . "(11, 'suggested-two', 2, '2026-01-08 00:00:00')"
        );
        $pdo->exec(
            'INSERT INTO tag_approval (tag_id, user_id, created) VALUES '
            . "(10000, 1, '2026-01-09 00:00:00'), (10001, 2, '2026-01-10 00:00:00')"
        );
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshotDataTables(PDO $pdo): array
    {
        $orderBy = [
            'image' => 'id',
            'tag' => 'id',
            'image_tag' => 'image_id, tag_id',
            'user_tag_usage' => 'user_id, tag_id',
            'tag_suggestion' => 'id',
            'tag_approval' => 'id',
        ];
        $snapshot = [];
        foreach ($orderBy as $table => $columns) {
            $snapshot[$table] = $pdo->query(
                'SELECT * FROM ' . $this->quoteIdentifier($table) . ' ORDER BY ' . $columns
            )->fetchAll(PDO::FETCH_ASSOC);
        }
        return $snapshot;
    }

    private function assertNewForeignKeysAndIndexes(PDO $pdo): void
    {
        $imageForeignKey = $this->findForeignKey($pdo, 'image', 'user_id');
        self::assertNotNull($imageForeignKey);
        self::assertSame('user', $imageForeignKey['table']);
        self::assertSame('id', $imageForeignKey['to']);
        self::assertSame('CASCADE', $imageForeignKey['on_delete']);

        $tagForeignKey = $this->findForeignKey($pdo, 'tag', 'category_id');
        self::assertNotNull($tagForeignKey);
        self::assertSame('tag_category', $tagForeignKey['table']);
        self::assertSame('id', $tagForeignKey['to']);
        self::assertSame('CASCADE', $tagForeignKey['on_delete']);

        $indexes = $this->indexNames($pdo);
        foreach (['idx_image_sample_filename', 'idx_image_download_filename', 'idx_tag_category'] as $index) {
            self::assertContains($index, $indexes, "Missing index $index");
        }
    }

    /**
     * @return list<string>
     */
    private function indexNames(PDO $pdo): array
    {
        return $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * @return list<string>
     */
    private function tableNames(PDO $pdo): array
    {
        return $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    private function sequenceValue(PDO $pdo, string $table): int
    {
        $statement = $pdo->prepare('SELECT seq FROM sqlite_sequence WHERE name = :name');
        self::assertNotFalse($statement);
        $statement->execute(['name' => $table]);
        $value = $statement->fetchColumn();
        self::assertNotFalse($value, "Missing sqlite_sequence entry for $table");
        return (int)$value;
    }

    private function assertForeignKeyRejected(PDO $pdo, string $sql): void
    {
        try {
            $pdo->exec($sql);
        } catch (PDOException $exception) {
            self::assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
            return;
        }
        self::fail('Expected a foreign key violation for: ' . $sql);
    }
}
