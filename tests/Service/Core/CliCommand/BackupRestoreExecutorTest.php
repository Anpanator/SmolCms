<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PDO;
use RuntimeException;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\Core\CliCommand\BackupDatabaseExecutor;
use SmolCms\Service\Core\CliCommand\RestoreDatabaseExecutor;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\FileSystemTestUtils;

class BackupRestoreExecutorTest extends SimpleTestCase
{
    private const string TEST_DIR = '/private/upload/test-backup-restore';

    private FileSystemAccessService $fileSystemAccessService;

    protected function setUp(): void
    {
        parent::setUp();
        $directory = ROOT_DIR . self::TEST_DIR;
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create test directory: $directory");
        }
        $this->fileSystemAccessService = new FileSystemAccessService($directory);
    }

    protected function tearDown(): void
    {
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::TEST_DIR);
        parent::tearDown();
    }


    private function temporaryPath(string $suffix = ''): string
    {
        return ROOT_DIR . self::TEST_DIR . '/smolcms-backup-test-' . bin2hex(random_bytes(8)) . $suffix;
    }

    private function shortTemporaryPath(string $suffix = ''): string
    {
        return ROOT_DIR . self::TEST_DIR . '/t-' . bin2hex(random_bytes(4)) . $suffix;
    }

    private function liveDatabasePath(): string
    {
        return ROOT_DIR . self::TEST_DIR . '/live.sq3';
    }

    private function createDatabase(string $path, string $marker): PDO
    {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->exec('CREATE TABLE marker (value TEXT NOT NULL)');
        $pdo->exec("INSERT INTO marker (value) VALUES ('$marker')");
        return $pdo;
    }

    private function createUnixSocket(string $path): void
    {
        $directory = dirname($path);
        $previousDirectory = getcwd();
        if ($previousDirectory === false) {
            throw new RuntimeException('Could not determine the current working directory.');
        }
        if (!chdir($directory)) {
            throw new RuntimeException("Could not change to socket directory: $directory");
        }
        try {
            // Bind through a short relative name so the fixture works in
            // arbitrarily deep checkouts where the absolute path exceeds the
            // Unix socket address length limit.
            $server = stream_socket_server('unix://' . basename($path));
            if ($server === false) {
                throw new RuntimeException("Could not create Unix socket: $path");
            }
            fclose($server);
        } finally {
            if (!chdir($previousDirectory)) {
                throw new RuntimeException("Could not restore the working directory: $previousDirectory");
            }
        }
        clearstatcache(true, $path);
        $stat = lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0140000) {
            throw new RuntimeException("Unix socket file was not created: $path");
        }
    }

    private function createBackupExecutor(
        PDO $source,
        ?FileSystemAccessService $fileSystemAccessService = null,
    ): BackupDatabaseExecutor {
        return new BackupDatabaseExecutor(
            $source,
            $this->liveDatabasePath(),
            $fileSystemAccessService ?? $this->fileSystemAccessService,
        );
    }

    private function createRestoreExecutor(string $targetPath): RestoreDatabaseExecutor
    {
        return new RestoreDatabaseExecutor($targetPath, $this->fileSystemAccessService);
    }

    public function testBackupWritesConsistentSnapshot(): void
    {
        $source = new PDO('sqlite::memory:');
        $source->exec('CREATE TABLE marker (value TEXT NOT NULL)');
        $source->exec("INSERT INTO marker (value) VALUES ('backup')");
        $backupPath = $this->temporaryPath('.sq3');

        ob_start();
        $this->createBackupExecutor($source)->execute([$backupPath], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Backup written to: $backupPath", $output);
        self::assertFileExists($backupPath);

        $backup = new PDO('sqlite:' . $backupPath);
        self::assertSame('backup', $backup->query('SELECT value FROM marker')->fetchColumn());
    }

    public function testBackupRefusesExistingTargetWithoutReplacingIt(): void
    {
        $target = $this->temporaryPath('.sq3');
        file_put_contents($target, 'existing content');

        try {
            $this->createBackupExecutor(new PDO('sqlite::memory:'))->execute([$target], true);
            self::fail('An existing backup target must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Backup target already exists', $exception->getMessage());
            self::assertStringEqualsFile($target, 'existing content');
        }
    }

    public function testBackupRefusesTargetWithTrailingSeparatorWithoutReplacingIt(): void
    {
        $target = $this->temporaryPath('.sq3');
        file_put_contents($target, 'existing content');

        try {
            $this->createBackupExecutor(new PDO('sqlite::memory:'))->execute([$target . '/'], true);
            self::fail('A trailing separator must not bypass the existing-target guard.');
        } catch (FileAccessException $exception) {
            self::assertStringContainsString('Invalid file path', $exception->getMessage());
            self::assertStringEqualsFile($target, 'existing content');
        }
    }

    public function testBackupRefusesExistingDirectoryTarget(): void
    {
        $target = $this->temporaryPath('.sq3');
        self::assertTrue(mkdir($target));

        try {
            $this->createBackupExecutor(new PDO('sqlite::memory:'))->execute([$target], true);
            self::fail('An existing directory target must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Backup target already exists', $exception->getMessage());
            self::assertDirectoryExists($target);
        }
    }

    public function testBackupRefusesExistingSymlinkTargetWithoutReplacingItsTarget(): void
    {
        $target = $this->temporaryPath('.sq3');
        $linkTarget = $this->temporaryPath('.link-target.sq3');
        file_put_contents($linkTarget, 'existing content');
        self::assertTrue(symlink($linkTarget, $target));

        try {
            $this->createBackupExecutor(new PDO('sqlite::memory:'))->execute([$target], true);
            self::fail('An existing symlink target must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Backup target already exists', $exception->getMessage());
            self::assertTrue(is_link($target));
            self::assertStringEqualsFile($linkTarget, 'existing content');
        }
    }

    public function testBackupRefusesTheLiveDatabaseAndItsSidecars(): void
    {
        $liveDatabase = $this->liveDatabasePath();
        $this->createDatabase($liveDatabase, 'live');

        foreach ([$liveDatabase, $liveDatabase . '-wal', $liveDatabase . '-shm'] as $target) {
            try {
                $this->createBackupExecutor(new PDO('sqlite::memory:'))->execute([$target], true);
                self::fail("Backup target $target must be refused.");
            } catch (RuntimeException $exception) {
                self::assertStringContainsString(
                    'Backup target must not be the live database or a sidecar',
                    $exception->getMessage(),
                );
            }
        }

        $live = new PDO('sqlite:' . $liveDatabase);
        self::assertSame('live', $live->query('SELECT value FROM marker')->fetchColumn());
    }

    public function testBackupRaceWithATargetCreatedAfterTheGuardDoesNotReplaceIt(): void
    {
        $target = $this->temporaryPath('.sq3');
        file_put_contents($target, 'created by a concurrent process');
        $service = new MissingPathExistsFileSystemAccessService(ROOT_DIR . self::TEST_DIR);

        try {
            $this->createBackupExecutor(new PDO('sqlite::memory:'), $service)->execute([$target], true);
            self::fail('The atomic final create must refuse a target that appeared after the guard.');
        } catch (FileAccessException $exception) {
            self::assertStringContainsString('no-replace hard link', $exception->getMessage());
            self::assertStringEqualsFile($target, 'created by a concurrent process');
        }
    }

    public function testBackupRejectsTargetOutsideWhitelist(): void
    {
        $target = ROOT_DIR . '/private/img/smolcms-backup-' . bin2hex(random_bytes(8)) . '.sq3';

        $this->expectException(FileAccessException::class);
        $this->createBackupExecutor(new PDO('sqlite::memory:'))->execute([$target], true);
    }

    public function testRestoreReplacesTargetWithValidatedBackup(): void
    {
        $backupPath = $this->temporaryPath('.backup.sq3');
        $this->createDatabase($backupPath, 'restored');

        $targetPath = $this->temporaryPath('.target.sq3');
        $this->createDatabase($targetPath, 'old');

        ob_start();
        $this->createRestoreExecutor($targetPath)->execute([$backupPath], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString("Restored database from: $backupPath", $output);
        $target = new PDO('sqlite:' . $targetPath);
        self::assertSame('restored', $target->query('SELECT value FROM marker')->fetchColumn());
    }

    public function testRestoreRemovesSymlinkedSidecarsAndLeavesUsableDatabase(): void
    {
        $backupPath = $this->temporaryPath('.backup.sq3');
        $this->createDatabase($backupPath, 'restored');
        $targetPath = $this->shortTemporaryPath('.sq3');
        $this->createDatabase($targetPath, 'old');
        $missingWal = $this->shortTemporaryPath('.missing-wal');
        $missingShm = $this->shortTemporaryPath('.missing-shm');
        self::assertTrue(symlink($missingWal, $targetPath . '-wal'));
        self::assertTrue(symlink($missingShm, $targetPath . '-shm'));

        ob_start();
        $this->createRestoreExecutor($targetPath)->execute([$backupPath], true);
        ob_end_clean();

        self::assertFalse(is_link($targetPath . '-wal'));
        self::assertFalse(is_link($targetPath . '-shm'));
        self::assertFileDoesNotExist($missingWal);
        self::assertFileDoesNotExist($missingShm);
        $target = new PDO('sqlite:' . $targetPath);
        self::assertSame('restored', $target->query('SELECT value FROM marker')->fetchColumn());
    }

    public function testRestoreRemovesSpecialFileSidecarsAndLeavesUsableDatabase(): void
    {
        $backupPath = $this->temporaryPath('.backup.sq3');
        $this->createDatabase($backupPath, 'restored');
        $targetPath = $this->shortTemporaryPath('.sq3');
        $this->createDatabase($targetPath, 'old');
        $this->createUnixSocket($targetPath . '-wal');
        file_put_contents($targetPath . '-shm', 'stale sidecar');

        ob_start();
        $this->createRestoreExecutor($targetPath)->execute([$backupPath], true);
        ob_end_clean();

        self::assertFileDoesNotExist($targetPath . '-wal');
        self::assertFileDoesNotExist($targetPath . '-shm');
        $target = new PDO('sqlite:' . $targetPath);
        self::assertSame('restored', $target->query('SELECT value FROM marker')->fetchColumn());
    }

    public function testRestoreRefusesDirectoryShmBeforeDeletingWalWithCommittedData(): void
    {
        $backupPath = $this->temporaryPath('.backup.sq3');
        $this->createDatabase($backupPath, 'restored');
        $targetPath = $this->shortTemporaryPath('.sq3');
        $writer = new PDO('sqlite:' . $targetPath);
        $writer->exec('PRAGMA journal_mode=WAL');
        $writer->exec('PRAGMA wal_autocheckpoint=0');
        $writer->exec('CREATE TABLE marker (value TEXT NOT NULL)');
        $writer->exec("INSERT INTO marker (value) VALUES ('base')");
        $writer->exec("INSERT INTO marker (value) VALUES ('committed')");
        clearstatcache(true, $targetPath . '-wal');
        clearstatcache(true, $targetPath . '-shm');
        self::assertFileExists($targetPath . '-wal');
        self::assertFileExists($targetPath . '-shm');

        self::assertTrue(unlink($targetPath . '-shm'));
        self::assertTrue(mkdir($targetPath . '-shm'));

        try {
            $this->createRestoreExecutor($targetPath)->execute([$backupPath], true);
            self::fail('A directory -shm sidecar must fail the restore.');
        } catch (FileAccessException $exception) {
            self::assertStringContainsString('Refusing to delete directory', $exception->getMessage());
        }

        self::assertFileExists($targetPath . '-wal');
        self::assertDirectoryExists($targetPath . '-shm');
        self::assertTrue(rmdir($targetPath . '-shm'));

        $reader = new PDO('sqlite:' . $targetPath);
        self::assertSame(
            ['base', 'committed'],
            $reader->query('SELECT value FROM marker ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    public function testRestoreRefusesDirectorySidecarWithoutReplacingLiveDatabase(): void
    {
        $backupPath = $this->temporaryPath('.backup.sq3');
        $this->createDatabase($backupPath, 'restored');
        $targetPath = $this->shortTemporaryPath('.sq3');
        $this->createDatabase($targetPath, 'old');
        self::assertTrue(mkdir($targetPath . '-wal'));

        try {
            $this->createRestoreExecutor($targetPath)->execute([$backupPath], true);
            self::fail('A directory sidecar must fail the restore.');
        } catch (FileAccessException $exception) {
            self::assertStringContainsString('Refusing to delete directory', $exception->getMessage());
        }

        self::assertDirectoryExists($targetPath . '-wal');
        self::assertTrue(rmdir($targetPath . '-wal'));
        $target = new PDO('sqlite:' . $targetPath);
        self::assertSame('old', $target->query('SELECT value FROM marker')->fetchColumn());
    }

    public function testRestoreFailureLeavesTheLiveDatabaseUnchanged(): void
    {
        $targetPath = $this->temporaryPath('.target.sq3');
        $this->createDatabase($targetPath, 'old');
        $invalidBackup = $this->temporaryPath('.invalid.sq3');
        file_put_contents($invalidBackup, 'not a database');

        try {
            $this->createRestoreExecutor($targetPath)->execute([$invalidBackup], true);
            self::fail('An invalid backup must fail the restore.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Backup is not a valid SQLite database', $exception->getMessage());
        }

        $target = new PDO('sqlite:' . $targetPath);
        self::assertSame('old', $target->query('SELECT value FROM marker')->fetchColumn());
    }

    public function testRestoreRejectsHardLinkToTheLiveDatabase(): void
    {
        $targetPath = $this->temporaryPath('.target.sq3');
        $this->createDatabase($targetPath, 'old');
        $hardLinkPath = $this->temporaryPath('.hardlink.sq3');
        self::assertTrue(link($targetPath, $hardLinkPath));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('same file');
        $this->createRestoreExecutor($targetPath)->execute([$hardLinkPath], true);
    }

    public function testRestoreRejectsMissingArgument(): void
    {
        $this->expectOutputString("Usage: --restore <file>\n");
        $this->createRestoreExecutor($this->temporaryPath('.target.sq3'))->execute([], true);
    }

    public function testRestoreRejectsInvalidSqliteFile(): void
    {
        $invalid = $this->temporaryPath('.txt');
        file_put_contents($invalid, 'not a database');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup is not a valid SQLite database');
        $this->createRestoreExecutor($this->temporaryPath('.target.sq3'))->execute([$invalid], true);
    }

    public function testRestoreRejectsUnreadableFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup file is not readable');
        $this->createRestoreExecutor($this->temporaryPath('.target.sq3'))
            ->execute([$this->temporaryPath('.missing.sq3')], true);
    }

    public function testRestoreRejectsBackupOutsideWhitelist(): void
    {
        $source = ROOT_DIR . '/tests/TestUtils/TestFiles/forbidden.txt';
        self::assertFileExists($source);

        $this->expectException(FileAccessException::class);
        $this->createRestoreExecutor($this->temporaryPath('.target.sq3'))->execute([$source], true);
    }

    public function testRestoreRejectsDatabaseOutsideWhitelist(): void
    {
        $backupPath = $this->temporaryPath('.backup.sq3');
        $this->createDatabase($backupPath, 'restored');
        $outsideTarget = ROOT_DIR . '/private/img/smolcms-restore-' . bin2hex(random_bytes(8)) . '.sq3';

        $this->expectException(FileAccessException::class);
        $this->createRestoreExecutor($outsideTarget)->execute([$backupPath], true);
    }
}

readonly class MissingPathExistsFileSystemAccessService extends FileSystemAccessService
{
    public function pathExists(string $path): bool
    {
        return false;
    }
}
