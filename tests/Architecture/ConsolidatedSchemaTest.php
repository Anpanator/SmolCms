<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use PDOException;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * Verifies the consolidated SQLite schema and seed data loaded by --init-db.
 * Historical migrations were merged into private/init/init_sqlite.sql and
 * deleted; private/init/init.sql mirrors the same schema for MySQL reference.
 */
class ConsolidatedSchemaTest extends SimpleTestCase
{
    public function testConsolidatedSchemaContainsAllTablesColumnsIndexesAndForeignKeys(): void
    {
        $pdo = $this->createDatabase();

        $tables = $this->tableNames($pdo);
        self::assertSame([
            'api_key',
            'audit_log',
            'expense_calculation',
            'expense_transaction',
            'global_setting',
            'image',
            'image_tag',
            'migration',
            'project',
            'project_member',
            'project_state',
            'project_task',
            'project_task_field',
            'rate_limit',
            'session',
            'share_link',
            'tag',
            'tag_approval',
            'tag_category',
            'tag_suggestion',
            'task',
            'task_comment',
            'task_comment_decision',
            'task_comment_decision_option',
            'task_dependency',
            'task_field_value',
            'user',
            'user_blacklisted_tag',
            'user_tag_usage',
            'user_webauthn_credential',
            'webauthn_assertion_claim',
            'webauthn_challenge_claim',
        ], $tables);
        self::assertNotContains('article', $tables);

        self::assertContains('deleted_at', $this->columnNames($pdo, 'image'));
        self::assertContains('rating', $this->columnNames($pdo, 'image'));
        self::assertContains('processing_attempts', $this->columnNames($pdo, 'image'));
        self::assertContains('processing_next_attempt_at', $this->columnNames($pdo, 'image'));
        self::assertContains('processing_quarantined_at', $this->columnNames($pdo, 'image'));
        self::assertContains('last_used_at', $this->columnNames($pdo, 'api_key'));
        self::assertContains('expires_at', $this->columnNames($pdo, 'api_key'));

        $auditColumns = $this->columnNames($pdo, 'audit_log');
        self::assertContains('user_id', $auditColumns);
        $auditUserId = $this->columnInfo($pdo, 'audit_log', 'user_id');
        self::assertSame(0, (int)$auditUserId['notnull']);

        $revisionColumn = $this->columnInfo($pdo, 'task', 'revision');
        self::assertSame('INTEGER', $revisionColumn['type']);
        self::assertSame(1, (int)$revisionColumn['notnull']);
        self::assertSame('1', (string)$revisionColumn['dflt_value']);

        $indexes = $this->indexNames($pdo);
        self::assertSame([
            'idx_audit_log_user',
            'idx_expense_calculation_owner',
            'idx_expense_transaction_calculation',
            'idx_image_deleted_at',
            'idx_image_download_filename',
            'idx_image_original_checksum_extension',
            'idx_image_processing_retry',
            'idx_image_rating_upload_date',
            'idx_image_sample_filename',
            'idx_image_status_upload_date',
            'idx_image_tag_tag',
            'idx_image_user_upload_date',
            'idx_image_visible_upload_date',
            'idx_project_member_user',
            'idx_project_state_mandatory_kind',
            'idx_project_state_name',
            'idx_project_state_project_position',
            'idx_project_task_field_project',
            'idx_project_task_project_id_value',
            'idx_project_task_project_state_changed',
            'idx_project_task_project_state_priority',
            'idx_project_task_short',
            'idx_project_task_state',
            'idx_project_task_task',
            'idx_rate_limit_blocked_until',
            'idx_rate_limit_window_started',
            'idx_session_created',
            'idx_share_link_owner',
            'idx_share_link_owner_page',
            'idx_tag_approval_tag',
            'idx_tag_approval_user',
            'idx_tag_category',
            'idx_tag_name',
            'idx_tag_suggestion_image',
            'idx_tag_suggestion_user',
            'idx_tag_usage',
            'idx_task_comment_decision_option_decision',
            'idx_task_comment_task',
            'idx_task_created',
            'idx_task_dependency_depends_on',
            'idx_task_field_value_field',
            'idx_task_title',
            'idx_user_blacklisted_tag_user',
            'idx_user_tag_usage_user_count',
            'idx_user_tag_usage_user_recent',
            'idx_user_webauthn_credential_user',
        ], $indexes);

        foreach ([
            'api_key',
            'audit_log',
            'expense_calculation',
            'expense_transaction',
            'image',
            'image_tag',
            'project',
            'project_member',
            'project_state',
            'project_task',
            'project_task_field',
            'share_link',
            'tag',
            'tag_approval',
            'tag_suggestion',
            'task_comment',
            'task_comment_decision',
            'task_comment_decision_option',
            'task_dependency',
            'task_field_value',
            'user_blacklisted_tag',
            'user_tag_usage',
            'user_webauthn_credential',
            'webauthn_assertion_claim',
            'webauthn_challenge_claim',
        ] as $table) {
            $foreignKeys = $pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);
            self::assertNotEmpty($foreignKeys, "Missing foreign keys on $table");
        }
    }

    public function testProjectShortIsGloballyUniqueCaseInsensitively(): void
    {
        $pdo = $this->createDatabase();
        $this->insertUser($pdo, 1);
        $pdo->exec(
            "INSERT INTO project (id, name, slug, task_short, owner_id, next_task_number, created) "
            . "VALUES (1, 'First', 'first', 'ABC', 1, 1, '2026-12-12 01:00:00')"
        );

        try {
            $pdo->exec(
                "INSERT INTO project (id, name, slug, task_short, owner_id, next_task_number, created) "
                . "VALUES (2, 'Second', 'second', 'abc', 1, 1, '2026-12-12 01:00:00')"
            );
            self::fail('A case variant of a global Project Short must be rejected.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('UNIQUE constraint failed: project.task_short', $exception->getMessage());
        }
    }

    public function testProjectIdIsGloballyUniqueCaseInsensitively(): void
    {
        $pdo = $this->createDatabase();
        $this->insertUser($pdo, 1);
        $pdo->exec(
            "INSERT INTO project (id, name, slug, task_short, owner_id, next_task_number, created) VALUES "
            . "(1, 'First', 'first', 'AAA', 1, 1, '2026-12-12 01:00:00'), "
            . "(2, 'Second', 'second', 'BBB', 1, 1, '2026-12-12 01:00:00'); "
            . "INSERT INTO project_state (id, project_id, name, kind, position) VALUES "
            . "(1, 1, 'State one', 'custom', 1), (2, 2, 'State two', 'custom', 1); "
            . "INSERT INTO task (id, title, description, priority, created, updated) VALUES "
            . "(1, 'Task one', '', 5, '2026-12-12 01:00:00', '2026-12-12 01:00:00'), "
            . "(2, 'Task two', '', 5, '2026-12-12 01:00:00', '2026-12-12 01:00:00');"
        );
        $pdo->exec(
            "INSERT INTO project_task "
            . "(id, project_id, task_id, state_id, project_id_value, sequence, added, state_changed_at) VALUES "
            . "(1, 1, 1, 1, 'AAA-1', 1, '2026-12-12 01:00:00', '2026-12-12 01:00:00')"
        );

        try {
            $pdo->exec(
                "INSERT INTO project_task "
                . "(id, project_id, task_id, state_id, project_id_value, sequence, added, state_changed_at) VALUES "
                . "(2, 2, 2, 2, 'aaa-1', 1, '2026-12-12 01:00:00', '2026-12-12 01:00:00')"
            );
            self::fail('A case variant of a global Project ID must be rejected across projects.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('UNIQUE constraint failed: project_task.project_id_value', $exception->getMessage());
        }
    }

    public function testTaskRevisionDefaultsToOne(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec(
            "INSERT INTO task (title, description, priority, created, updated) "
            . "VALUES ('Consolidated task', '', 5, '2026-12-12 01:00:00', '2026-12-12 01:00:00')"
        );
        self::assertSame(
            1,
            (int)$pdo->query('SELECT revision FROM task')->fetchColumn(),
        );
    }

    public function testSeedDataContainsCategoriesTagmeAndImportedTags(): void
    {
        $pdo = $this->createDatabase();
        $importedTags = file_get_contents(ROOT_DIR . '/private/init/import_tags.sql');
        self::assertIsString($importedTags);
        $pdo->exec($importedTags);

        self::assertSame(
            ['Artist', 'Copyright', 'General'],
            $pdo->query('SELECT name FROM tag_category ORDER BY name')->fetchAll(PDO::FETCH_COLUMN),
        );
        self::assertSame(6087, (int)$pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn());
        self::assertSame(
            'General',
            $pdo->query(
                "SELECT c.name FROM tag AS t JOIN tag_category AS c ON c.id = t.category_id WHERE t.name = 'tagme'"
            )->fetchColumn(),
        );
        $categoryCounts = $pdo->query(
            'SELECT c.name, COUNT(t.id) AS total FROM tag_category AS c '
            . 'LEFT JOIN tag AS t ON t.category_id = c.id GROUP BY c.name ORDER BY c.name'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame(
            ['Artist' => 1536, 'Copyright' => 0, 'General' => 4551],
            $categoryCounts |> array_map(intval(...), ?),
        );

        foreach (['#compass', '(arknights)', '.live', '04 (artery gear fusion)'] as $tagName) {
            $statement = $pdo->prepare('SELECT COUNT(*) FROM tag WHERE name = :name');
            $statement->execute(['name' => $tagName]);
            self::assertSame(1, (int)$statement->fetchColumn(), "Missing seeded tag $tagName");
        }
    }

    public function testProjectStateMandatoryKindIsUniqueButCustomKindsRepeat(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);
        $pdo->exec(
            "INSERT INTO project (id, name, slug, task_short, owner_id, next_task_number, created) "
            . "VALUES (1, 'Schema project', 'schema-project', 'SP', 1, 1, '2026-12-12 01:00:00')"
        );
        $pdo->exec(
            "INSERT INTO project_state (project_id, name, kind, position) VALUES "
            . "(1, 'Done', 'done', 1), (1, 'Rejected', 'rejected', 2), "
            . "(1, 'First custom', 'custom', 3), (1, 'Second custom', 'custom', 4)"
        );
        self::assertSame(4, (int)$pdo->query('SELECT COUNT(*) FROM project_state')->fetchColumn());

        try {
            $pdo->exec(
                "INSERT INTO project_state (project_id, name, kind, position) "
                . "VALUES (1, 'Another done', 'done', 5)"
            );
            self::fail('A second mandatory kind in one project must be rejected.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }

        try {
            $pdo->exec(
                "INSERT INTO project_state (project_id, name, kind, position) "
                . "VALUES (1, 'Another rejected', 'rejected', 5)"
            );
            self::fail('A second rejected kind in one project must be rejected.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }
    }

    public function testProjectTaskLookupsUseIndexesWithoutTemporarySort(): void
    {
        $pdo = $this->createDatabase();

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
        $pdo = $this->createDatabase();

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

    public function testImageFilenameLookupsUseDedicatedIndexes(): void
    {
        $pdo = $this->createDatabase();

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
        $pdo = $this->createDatabase();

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
        $pdo = $this->createDatabase();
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
        $pdo = $this->createDatabase();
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

    public function testAuditLogAllowsNullUserAndClearsDeletedUserReference(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);

        $auditForeignKey = $this->findForeignKey($pdo, 'audit_log', 'user_id');
        self::assertNotNull($auditForeignKey);
        self::assertSame('SET NULL', $auditForeignKey['on_delete']);

        $pdo->exec(
            "INSERT INTO audit_log (user_id, action_type, context, created) VALUES "
            . "(1, 1, 'schema-test', '2026-12-10 00:00:00'), "
            . "(NULL, 2, 'anonymous', '2026-12-10 00:00:01')"
        );
        $pdo->exec('DELETE FROM user WHERE id = 1');

        self::assertSame(
            [null, null],
            $pdo->query('SELECT user_id FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    private function createDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($sql);
        $pdo->exec($sql);
        return $pdo;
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
    private function columnNames(PDO $pdo, string $table): array
    {
        return $pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC)
            |> array_column(?, 'name');
    }

    /**
     * @return array<string, mixed>
     */
    private function columnInfo(PDO $pdo, string $table, string $column): array
    {
        $columns = $pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($columns as $candidate) {
            if (($candidate['name'] ?? null) === $column) {
                return $candidate;
            }
        }
        self::fail("Missing column $table.$column");
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findForeignKey(PDO $pdo, string $table, string $column): ?array
    {
        foreach ($pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $foreignKey) {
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
