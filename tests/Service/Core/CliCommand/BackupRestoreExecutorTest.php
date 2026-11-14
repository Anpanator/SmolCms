<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PDO;
use RuntimeException;
use SmolCms\Service\Core\CliCommand\BackupDatabaseExecutor;
use SmolCms\Service\Core\CliCommand\RestoreDatabaseExecutor;
use SmolCms\TestUtils\SimpleTestCase;

class BackupRestoreExecutorTest extends SimpleTestCase
{
    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryPaths as $path) {
            foreach ([$path, $path . '-wal', $path . '-shm'] as $candidate) {
                if (is_file($candidate)) {
                    unlink($candidate);
                }
            }
        }
        parent::tearDown();
    }

    private function temporaryPath(string $suffix = ''): string
    {
        $path = sys_get_temp_dir() . '/smolcms-backup-test-' . bin2hex(random_bytes(8)) . $suffix;
        $this->temporaryPaths[] = $path;
        return $path;
    }

    private function createDatabase(string $path, string $marker): PDO
    {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->exec('CREATE TABLE marker (value TEXT NOT NULL)');
        $pdo->exec("INSERT INTO marker (value) VALUES ('$marker')");
        return $pdo;
    }

    public function testBackupWritesConsistentSnapshot(): void
    {
        $source = new PDO('sqlite::memory:');
        $source->exec('CREATE TABLE marker (value TEXT NOT NULL)');
        $source->exec("INSERT INTO marker (value) VALUES ('backup')");
        $backupPath = $this->temporaryPath('.sq3');

        $executor = new BackupDatabaseExecutor($source, $this->temporaryPath('.live.sq3'));
        ob_start();
        $executor->execute([$backupPath], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Backup written to: $backupPath", $output);
        self::assertFileExists($backupPath);

        $backup = new PDO('sqlite:' . $backupPath);
        self::assertSame('backup', $backup->query('SELECT value FROM marker')->fetchColumn());
    }

    public function testBackupRefusesExistingTarget(): void
    {
        $target = $this->temporaryPath('.sq3');
        touch($target);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup target already exists');
        (new BackupDatabaseExecutor(new PDO('sqlite::memory:'), $this->temporaryPath('.live.sq3')))
            ->execute([$target], true);
    }

    public function testRestoreReplacesTargetWithValidatedBackup(): void
    {
        $backupPath = $this->temporaryPath('.backup.sq3');
        $this->createDatabase($backupPath, 'restored');

        $targetPath = $this->temporaryPath('.target.sq3');
        $this->createDatabase($targetPath, 'old');

        ob_start();
        (new RestoreDatabaseExecutor($targetPath))->execute([$backupPath], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Restored database from: $backupPath", $output);
        $target = new PDO('sqlite:' . $targetPath);
        self::assertSame('restored', $target->query('SELECT value FROM marker')->fetchColumn());
    }

    public function testRestoreRejectsMissingArgument(): void
    {
        $this->expectOutputString("Usage: --restore <file>\n");
        (new RestoreDatabaseExecutor($this->temporaryPath('.target.sq3')))->execute([], true);
    }

    public function testRestoreRejectsInvalidSqliteFile(): void
    {
        $invalid = $this->temporaryPath('.txt');
        file_put_contents($invalid, 'not a database');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup is not a valid SQLite database');
        (new RestoreDatabaseExecutor($this->temporaryPath('.target.sq3')))->execute([$invalid], true);
    }

    public function testRestoreRejectsUnreadableFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup file is not readable');
        (new RestoreDatabaseExecutor($this->temporaryPath('.target.sq3')))
            ->execute([$this->temporaryPath('.missing.sq3')], true);
    }
}
