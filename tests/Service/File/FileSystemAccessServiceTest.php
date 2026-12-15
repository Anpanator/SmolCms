<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\File;

use InvalidArgumentException;
use RuntimeException;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\FileSystemTestUtils;

class FileSystemAccessServiceTest extends SimpleTestCase
{
    private const string TEST_DIR = '/private/test-fs-access';
    private const string EMPTY_DIR = '/private/test-fs-access/empty';
    private const string TEST_FILE = '/private/test-fs-access/test.txt';
    private const string FORBIDDEN_PATH = '/etc/passwd';
    private const string FORBIDDEN_FILE_THAT_EXISTS = ROOT_DIR . '/tests/TestUtils/TestFiles/forbidden.txt';
    private const string SIBLING_DIR = '/private_test_sibling';
    private const string SIBLING_FILE = '/private_test_sibling/secret.txt';

    private FileSystemAccessService $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testee = new FileSystemAccessService(ROOT_DIR . '/private');
        self::ensureDirectory(ROOT_DIR . self::EMPTY_DIR);
        file_put_contents(ROOT_DIR . self::TEST_FILE, 'hello world');
        file_put_contents(self::FORBIDDEN_FILE_THAT_EXISTS, 'I exist');
        self::ensureDirectory(ROOT_DIR . self::SIBLING_DIR);
        file_put_contents(ROOT_DIR . self::SIBLING_FILE, 'sibling secret');
    }

    protected function tearDown(): void
    {
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::TEST_DIR);
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::SIBLING_DIR);
        parent::tearDown();
    }

    private static function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException("Could not create test directory: $path");
        }
    }


    public function testReadFile_success(): void
    {
        $result = $this->testee->readFile(ROOT_DIR . self::TEST_FILE);
        self::assertSame('hello world', $result);
    }

    public function testReadFile_throwsWhenFileDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->readFile(ROOT_DIR . self::TEST_DIR . '/nonexistent.txt');
    }

    public function testReadFile_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->readFile(self::FORBIDDEN_PATH);
    }

    public function testReadFile_returnsEmptyStringForEmptyFile(): void
    {
        $file = ROOT_DIR . self::TEST_DIR . '/empty.txt';
        file_put_contents($file, '');

        self::assertSame('', $this->testee->readFile($file));
    }

    public function testReadFile_throwsWhenPathIsDirectory(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->readFile(ROOT_DIR . self::EMPTY_DIR);
    }

    public function testReadFile_throwsWhenContentsCannotBeRead(): void
    {
        $testee = new FailingReadFileContentsFileSystemAccessService(ROOT_DIR . '/private');

        $this->expectException(FileAccessException::class);
        $this->expectExceptionMessage('Could not read file');
        $testee->readFile(ROOT_DIR . self::TEST_FILE);
    }

    public function testHashFile_returnsHashForAllowedFile(): void
    {
        self::assertSame(
            hash('sha256', 'hello world'),
            $this->testee->hashFile(ROOT_DIR . self::TEST_FILE),
        );
    }

    public function testHashFile_throwsWhenFileDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->hashFile(ROOT_DIR . self::TEST_DIR . '/nonexistent.txt');
    }

    public function testHashFile_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->hashFile(self::FORBIDDEN_PATH);
    }

    public function testHashFile_rejectsUnknownAlgorithm(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->testee->hashFile(ROOT_DIR . self::TEST_FILE, 'not-a-hash');
    }

    public function testIsReadableFile_returnsTrueForReadableFile(): void
    {
        self::assertTrue($this->testee->isReadableFile(ROOT_DIR . self::TEST_FILE));
    }

    public function testIsReadableFile_returnsFalseForMissingFile(): void
    {
        self::assertFalse($this->testee->isReadableFile(ROOT_DIR . self::TEST_DIR . '/missing.txt'));
    }

    public function testIsReadableFile_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->isReadableFile(self::FORBIDDEN_PATH);
    }

    public function testDirectoryExists_returnsTrueForExistingDirectory(): void
    {
        self::assertTrue($this->testee->directoryExists(ROOT_DIR . self::EMPTY_DIR));
    }

    public function testDirectoryExists_returnsFalseForMissingDirectory(): void
    {
        self::assertFalse($this->testee->directoryExists(ROOT_DIR . self::TEST_DIR . '/missing-dir'));
    }

    public function testDirectoryExists_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->directoryExists('/etc');
    }

    public function testIsSameFile_comparesResolvedPaths(): void
    {
        self::assertTrue($this->testee->isSameFile(ROOT_DIR . self::TEST_FILE, ROOT_DIR . self::TEST_FILE));
        self::assertFalse($this->testee->isSameFile(
            ROOT_DIR . self::TEST_FILE,
            ROOT_DIR . self::TEST_DIR . '/nonexistent.txt',
        ));
    }

    public function testIsSameFile_detectsHardLinks(): void
    {
        $hardLink = ROOT_DIR . self::TEST_DIR . '/hardlink.txt';
        self::assertTrue(link(ROOT_DIR . self::TEST_FILE, $hardLink));

        self::assertTrue($this->testee->isSameFile(ROOT_DIR . self::TEST_FILE, $hardLink));
    }

    public function testIsSamePath_comparesCanonicalLocations(): void
    {
        self::assertTrue($this->testee->isSamePath(
            ROOT_DIR . self::TEST_DIR . '/not-created.txt',
            ROOT_DIR . self::TEST_DIR . '/./not-created.txt',
        ));
        self::assertFalse($this->testee->isSamePath(
            ROOT_DIR . self::TEST_DIR . '/first.txt',
            ROOT_DIR . self::TEST_DIR . '/second.txt',
        ));
    }

    public function testFileExists_returnsTrueForExistingFile(): void
    {
        $result = $this->testee->fileExists(ROOT_DIR . self::TEST_FILE);
        self::assertTrue($result);
    }

    public function testFileExists_returnsFalseForMissingFile(): void
    {
        $result = $this->testee->fileExists(ROOT_DIR . self::TEST_DIR . '/nonexistent.txt');
        self::assertFalse($result);
    }

    public function testFileExists_throwsWhenParentDirectoryNotResolvable(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->fileExists('/nonexistent-parent-dir-12345/file.txt');
    }

    public function testFileExists_rejectsTrailingSeparator(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->fileExists(ROOT_DIR . self::TEST_FILE . '/');
    }

    public function testPathExists_detectsFilesDirectoriesAndSymlinks(): void
    {
        $file = ROOT_DIR . self::TEST_DIR . '/entry-file.txt';
        $directory = ROOT_DIR . self::TEST_DIR . '/entry-dir';
        $symlink = ROOT_DIR . self::TEST_DIR . '/entry.link';
        $danglingSymlink = ROOT_DIR . self::TEST_DIR . '/dangling-entry.link';
        file_put_contents($file, 'entry');
        self::ensureDirectory($directory);
        self::assertTrue(symlink($file, $symlink));
        self::assertTrue(symlink('/nonexistent-entry-target-12345', $danglingSymlink));

        self::assertTrue($this->testee->pathExists($file));
        self::assertTrue($this->testee->pathExists($directory));
        self::assertTrue($this->testee->pathExists($symlink));
        self::assertTrue($this->testee->pathExists($danglingSymlink));
        self::assertFalse($this->testee->pathExists(ROOT_DIR . self::TEST_DIR . '/missing-entry.txt'));
    }

    public function testPathExists_rejectsTrailingSeparator(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->pathExists(ROOT_DIR . self::TEST_FILE . '/');
    }

    public function testIsDirectoryEntry_detectsRealDirectoriesWithoutFollowingSymlinks(): void
    {
        $directorySymlink = ROOT_DIR . self::TEST_DIR . '/directory-entry.link';
        self::assertTrue(symlink(ROOT_DIR . self::EMPTY_DIR, $directorySymlink));

        self::assertTrue($this->testee->isDirectoryEntry(ROOT_DIR . self::EMPTY_DIR));
        self::assertFalse($this->testee->isDirectoryEntry(ROOT_DIR . self::TEST_FILE));
        self::assertFalse($this->testee->isDirectoryEntry($directorySymlink));
        self::assertFalse($this->testee->isDirectoryEntry(
            ROOT_DIR . self::TEST_DIR . '/missing-directory-entry',
        ));
    }

    public function testLinkFile_createsANewEntryWithoutCopying(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/link-source.txt';
        $destination = ROOT_DIR . self::TEST_DIR . '/link-destination.txt';
        file_put_contents($source, 'linked content');

        $this->testee->linkFile($source, $destination);

        self::assertStringEqualsFile($destination, 'linked content');
        self::assertTrue($this->testee->isSameFile($source, $destination));
    }

    public function testLinkFile_rejectsExistingRegularFileWithoutReplacingIt(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/link-replace-source.txt';
        $destination = ROOT_DIR . self::TEST_DIR . '/link-replace-destination.txt';
        file_put_contents($source, 'new content');
        file_put_contents($destination, 'existing content');

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->linkFile($source, $destination);
        } finally {
            self::assertStringEqualsFile($destination, 'existing content');
        }
    }

    public function testLinkFile_rejectsExistingDirectory(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/link-directory-source.txt';
        $destination = ROOT_DIR . self::TEST_DIR . '/link-directory-destination';
        file_put_contents($source, 'new content');
        self::ensureDirectory($destination);

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->linkFile($source, $destination);
        } finally {
            self::assertDirectoryExists($destination);
        }
    }

    public function testLinkFile_rejectsSymlinkWithoutReplacingIt(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/link-symlink-source.txt';
        $symlinkTarget = ROOT_DIR . self::TEST_DIR . '/link-symlink-target.txt';
        $destination = ROOT_DIR . self::TEST_DIR . '/link-symlink-destination.link';
        file_put_contents($source, 'new content');
        file_put_contents($symlinkTarget, 'target content');
        self::assertTrue(symlink($symlinkTarget, $destination));

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->linkFile($source, $destination);
        } finally {
            self::assertTrue(is_link($destination));
            self::assertStringEqualsFile($symlinkTarget, 'target content');
        }
    }

    public function testMoveFile_success(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/move-source.txt';
        $destination = ROOT_DIR . self::TEST_DIR . '/move-destination.txt';
        file_put_contents($source, 'move me');

        $this->testee->moveFile($source, $destination);

        self::assertFileDoesNotExist($source);
        self::assertStringEqualsFile($destination, 'move me');
    }

    public function testMoveFile_replacesExistingDestination(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/replace-source.txt';
        $destination = ROOT_DIR . self::TEST_DIR . '/replace-destination.txt';
        file_put_contents($source, 'new content');
        file_put_contents($destination, 'old content');

        $this->testee->moveFile($source, $destination);

        self::assertFileDoesNotExist($source);
        self::assertStringEqualsFile($destination, 'new content');
    }

    public function testMoveFile_throwsWhenSourceDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);

        $this->testee->moveFile(
            ROOT_DIR . self::TEST_DIR . '/missing-source.txt',
            ROOT_DIR . self::TEST_DIR . '/move-destination.txt',
        );
    }

    public function testMoveFile_throwsWhenRenameFailsAndKeepsSource(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/rename-failure-source.txt';
        $destinationDirectory = ROOT_DIR . self::TEST_DIR . '/rename-failure-destination';
        file_put_contents($source, 'move me');
        self::ensureDirectory($destinationDirectory);

        try {
            $this->testee->moveFile($source, $destinationDirectory);
            self::fail('Moving a file over a directory must fail.');
        } catch (FileAccessException) {
            self::assertFileExists($source);
            self::assertDirectoryExists($destinationDirectory);
        }
    }

    public function testMoveFile_rejectsTrailingSeparatorDestination(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/move-trailing-source.txt';
        $destination = ROOT_DIR . self::TEST_DIR . '/move-trailing-destination.txt';
        file_put_contents($source, 'move me');

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->moveFile($source, $destination . '/');
        } finally {
            self::assertFileExists($source);
            self::assertFileDoesNotExist($destination);
        }
    }

    public function testAcquireLock_createsAndReleasesTheLockFile(): void
    {
        $lockPath = ROOT_DIR . self::TEST_DIR . '/service.lock';

        $lock = $this->testee->acquireLock($lockPath);
        self::assertNotNull($lock);
        self::assertTrue($lock->isHeld());
        self::assertFileExists($lockPath);
        $lock->release();
        self::assertFalse($lock->isHeld());

        $reacquired = $this->testee->acquireLock($lockPath);
        self::assertNotNull($reacquired);
        $reacquired->release();
    }

    public function testAcquireLock_returnsNullWhileAnotherHandleHoldsIt(): void
    {
        $lockPath = ROOT_DIR . self::TEST_DIR . '/contended.lock';

        $firstLock = $this->testee->acquireLock($lockPath);
        self::assertNotNull($firstLock);
        try {
            self::assertNull($this->testee->acquireLock($lockPath));
        } finally {
            $firstLock->release();
        }

        $availableLock = $this->testee->acquireLock($lockPath);
        self::assertNotNull($availableLock);
        $availableLock->release();
    }

    public function testAcquireLock_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->acquireLock('/etc/smolcms-test.lock');
    }

    public function testAcquireLock_rejectsTrailingSeparator(): void
    {
        $lockPath = ROOT_DIR . self::TEST_DIR . '/trailing.lock';

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->acquireLock($lockPath . '/');
        } finally {
            self::assertFileDoesNotExist($lockPath);
        }
    }

    public function testAcquireLock_rejectsSymlinkWithTrailingSeparator(): void
    {
        $outsideTarget = ROOT_DIR . self::SIBLING_DIR . '/escaped.lock';
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/escaping-lock.link';
        self::assertTrue(symlink($outsideTarget, $symlinkPath));

        try {
            $this->testee->acquireLock($symlinkPath . '/');
            self::fail('Opening a lock through a symlink with a trailing separator must fail.');
        } catch (FileAccessException) {
            self::assertFileDoesNotExist($outsideTarget);
        }
    }

    public function testMoveFile_throwsWhenDestinationIsNotAllowed(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/move-source-allowed.txt';
        file_put_contents($source, 'move me');

        try {
            $this->testee->moveFile($source, '/etc/smolcms-move-destination.txt');
            self::fail('Moving to a directory outside the allowlist must fail.');
        } catch (FileAccessException) {
            self::assertFileExists($source);
        }
    }

    public function testMoveFile_rejectsSymlinkDestination(): void
    {
        $source = ROOT_DIR . self::TEST_DIR . '/symlink-source.txt';
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/symlink-destination.link';
        file_put_contents($source, 'source content');
        self::assertTrue(symlink(self::FORBIDDEN_FILE_THAT_EXISTS, $symlinkPath));

        try {
            $this->testee->moveFile($source, $symlinkPath);
            self::fail('Moving over a symlink must fail.');
        } catch (FileAccessException) {
            self::assertFileExists($source);
            self::assertStringEqualsFile(self::FORBIDDEN_FILE_THAT_EXISTS, 'I exist');
        } finally {
            if (is_link($symlinkPath)) {
                self::assertTrue(unlink($symlinkPath));
            }
        }
    }

    public function testMoveFile_rejectsSymlinkSource(): void
    {
        $target = ROOT_DIR . self::TEST_DIR . '/symlink-source-target.txt';
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/symlink-source.link';
        $destination = ROOT_DIR . self::TEST_DIR . '/symlink-source-destination.txt';
        file_put_contents($target, 'target content');
        self::assertTrue(symlink($target, $symlinkPath));

        try {
            $this->testee->moveFile($symlinkPath, $destination);
            self::fail('Moving a symlink must fail.');
        } catch (FileAccessException) {
            self::assertFileExists($symlinkPath);
            self::assertFileExists($target);
        }
    }

    public function testDeleteFile_success(): void
    {
        $file = ROOT_DIR . self::TEST_DIR . '/to-delete.txt';
        file_put_contents($file, 'delete me');

        $this->testee->deleteFile($file);

        self::assertFileDoesNotExist($file);
    }

    public function testDeleteFile_throwsWhenFileDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFile(ROOT_DIR . self::TEST_DIR . '/nonexistent.txt');
    }

    public function testDeleteFile_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFile(self::FORBIDDEN_FILE_THAT_EXISTS);
    }

    public function testDeleteFile_throwsWhenThePathIsADirectory(): void
    {
        $this->expectException(FileAccessException::class);
        try {
            $this->testee->deleteFile(ROOT_DIR . self::EMPTY_DIR);
        } finally {
            self::assertDirectoryExists(ROOT_DIR . self::EMPTY_DIR);
        }
    }

    public function testDeleteFile_rejectsSymlinkWithoutDeletingItsTarget(): void
    {
        $target = ROOT_DIR . self::TEST_DIR . '/delete-symlink-target.txt';
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/delete-symlink.link';
        file_put_contents($target, 'keep me');
        self::assertTrue(symlink($target, $symlinkPath));

        try {
            $this->testee->deleteFile($symlinkPath);
            self::fail('Deleting through a symlink must fail.');
        } catch (FileAccessException) {
            self::assertFileExists($symlinkPath);
            self::assertStringEqualsFile($target, 'keep me');
        }
    }

    public function testDeleteFileEntryIfExists_deletesRegularFileAndSymlinkEntry(): void
    {
        $file = ROOT_DIR . self::TEST_DIR . '/delete-entry.txt';
        $symlinkTarget = ROOT_DIR . self::TEST_DIR . '/delete-entry-target.txt';
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/delete-entry.link';
        file_put_contents($file, 'delete me');
        file_put_contents($symlinkTarget, 'keep me');
        self::assertTrue(symlink($symlinkTarget, $symlinkPath));

        self::assertTrue($this->testee->deleteFileEntryIfExists($file));
        self::assertFileDoesNotExist($file);
        self::assertTrue($this->testee->deleteFileEntryIfExists($symlinkPath));
        self::assertFalse(is_link($symlinkPath));
        self::assertStringEqualsFile($symlinkTarget, 'keep me');
    }

    public function testDeleteFileEntryIfExists_returnsFalseForMissingFile(): void
    {
        self::assertFalse($this->testee->deleteFileEntryIfExists(
            ROOT_DIR . self::TEST_DIR . '/missing-delete-entry.txt',
        ));
    }

    public function testDeleteFileEntryIfExists_refusesDirectory(): void
    {
        $this->expectException(FileAccessException::class);
        try {
            $this->testee->deleteFileEntryIfExists(ROOT_DIR . self::EMPTY_DIR);
        } finally {
            self::assertDirectoryExists(ROOT_DIR . self::EMPTY_DIR);
        }
    }

    public function testDeleteFileEntryIfExists_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileEntryIfExists(self::FORBIDDEN_FILE_THAT_EXISTS);
    }

    public function testDeleteFileEntryIfExists_rejectsTrailingSeparator(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileEntryIfExists(ROOT_DIR . self::TEST_FILE . '/');
    }

    public function testDeleteFileIfExists_deletesAnExistingFile(): void
    {
        $file = ROOT_DIR . self::TEST_DIR . '/delete-if-exists.txt';
        file_put_contents($file, 'delete me');

        self::assertTrue($this->testee->deleteFileIfExists($file));
        self::assertFileDoesNotExist($file);
    }

    public function testDeleteFileIfExists_returnsFalseForMissingFile(): void
    {
        self::assertFalse($this->testee->deleteFileIfExists(
            ROOT_DIR . self::TEST_DIR . '/missing-delete-if-exists.txt',
        ));
    }

    public function testDeleteFileIfExists_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileIfExists(self::FORBIDDEN_FILE_THAT_EXISTS);
    }

    public function testDeleteFileIfExists_returnsFalseForSymlinkWithoutDeletingItsTarget(): void
    {
        $target = ROOT_DIR . self::TEST_DIR . '/delete-if-exists-symlink-target.txt';
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/delete-if-exists-symlink.link';
        file_put_contents($target, 'keep me');
        self::assertTrue(symlink($target, $symlinkPath));

        self::assertFalse($this->testee->deleteFileIfExists($symlinkPath));
        self::assertTrue(is_link($symlinkPath));
        self::assertStringEqualsFile($target, 'keep me');
    }

    public function testDeleteFileIfExists_rejectsTrailingSeparator(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileIfExists(ROOT_DIR . self::TEST_FILE . '/');
    }

    public function testDeleteFileIfExists_throwsForSymlinkPathOutsideAllowlist(): void
    {
        $symlinkPath = ROOT_DIR . self::SIBLING_DIR . '/outside-delete.link';
        self::assertTrue(symlink(ROOT_DIR . self::TEST_FILE, $symlinkPath));

        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileIfExists($symlinkPath);
    }

    public function testListFiles_returnsEmptyArrayForEmptyDirectory(): void
    {
        $result = $this->testee->listFiles(ROOT_DIR . self::EMPTY_DIR);
        self::assertSame([], $result);
    }

    public function testListFiles_throwsWhenNotADirectory(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listFiles(ROOT_DIR . self::TEST_FILE);
    }

    public function testListFiles_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listFiles(self::FORBIDDEN_PATH);
    }

    public function testListFiles_throwsWhenPathDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listFiles(ROOT_DIR . '/nonexistent-dir-12345');
    }

    public function testListFiles_returnsFiles(): void
    {
        file_put_contents(ROOT_DIR . self::TEST_DIR . '/a.txt', 'a');
        file_put_contents(ROOT_DIR . self::TEST_DIR . '/b.txt', 'b');

        $result = $this->testee->listFiles(ROOT_DIR . self::TEST_DIR);

        self::assertSame(['a.txt', 'b.txt', 'test.txt'], $result);
    }

    public function testListFiles_skipsBrokenSymlinks(): void
    {
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/broken.link';
        symlink('/nonexistent-target-12345', $symlinkPath);

        file_put_contents(ROOT_DIR . self::TEST_DIR . '/real.txt', 'real');

        $result = $this->testee->listFiles(ROOT_DIR . self::TEST_DIR);

        self::assertSame(['real.txt', 'test.txt'], $result);
    }

    public function testListFiles_skipsSymlinksToAllowedFiles(): void
    {
        $targetPath = ROOT_DIR . self::TEST_DIR . '/target.txt';
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/linked.txt';
        file_put_contents($targetPath, 'target');
        symlink($targetPath, $symlinkPath);

        self::assertSame(['target.txt', 'test.txt'], $this->testee->listFiles(ROOT_DIR . self::TEST_DIR));
    }

    public function testListDirectories_returnsSubdirectoriesOnlyInSortedOrder(): void
    {
        self::ensureDirectory(ROOT_DIR . self::TEST_DIR . '/sub-b');
        self::ensureDirectory(ROOT_DIR . self::TEST_DIR . '/sub-a');

        $result = $this->testee->listDirectories(ROOT_DIR . self::TEST_DIR);

        self::assertSame(['empty', 'sub-a', 'sub-b'], $result);
    }

    public function testListDirectories_skipsSymlinks(): void
    {
        self::ensureDirectory(ROOT_DIR . self::TEST_DIR . '/real');
        symlink(ROOT_DIR . self::EMPTY_DIR, ROOT_DIR . self::TEST_DIR . '/allowed-link');
        symlink(self::FORBIDDEN_FILE_THAT_EXISTS, ROOT_DIR . self::TEST_DIR . '/outside-link');

        $result = $this->testee->listDirectories(ROOT_DIR . self::TEST_DIR);

        self::assertSame(['empty', 'real'], $result);
    }

    public function testListDirectories_throwsWhenNotADirectory(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listDirectories(ROOT_DIR . self::TEST_FILE);
    }

    public function testListDirectories_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listDirectories(self::FORBIDDEN_PATH);
    }

    public function testListDirectories_throwsWhenPathDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listDirectories(ROOT_DIR . '/nonexistent-dir-12345');
    }

    public function testFileExists_throwsWhenResolvedPathNotAllowed(): void
    {
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/escape.link';
        symlink(self::FORBIDDEN_PATH, $symlinkPath);

        $this->expectException(FileAccessException::class);
        $this->testee->fileExists($symlinkPath);
    }

    public function testWriteFile_success(): void
    {
        $file = ROOT_DIR . self::TEST_DIR . '/written.txt';

        $this->testee->writeFile($file, 'hello write');

        self::assertFileExists($file);
        self::assertStringEqualsFile($file, 'hello write');
    }

    public function testWriteFile_throwsWhenDirectoryNotResolvable(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->writeFile('/nonexistent-parent-dir-12345/file.txt', 'content');
    }

    public function testWriteFile_throwsWhenDirectoryNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->writeFile('/etc/test-write.txt', 'content');
    }

    public function testReadFile_rejectsSiblingWithSharedPrefix(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->readFile(ROOT_DIR . self::SIBLING_FILE);
    }

    public function testFileExists_rejectsSiblingWithSharedPrefix(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->fileExists(ROOT_DIR . self::SIBLING_FILE);
    }

    public function testDeleteFile_rejectsSiblingWithSharedPrefix(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFile(ROOT_DIR . self::SIBLING_FILE);
    }

    public function testListFiles_rejectsSiblingWithSharedPrefix(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listFiles(ROOT_DIR . self::SIBLING_DIR);
    }

    public function testWriteFile_throwsWhenWritingThroughSymlinkToDisallowedTarget(): void
    {
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/escape-write.link';
        symlink(self::FORBIDDEN_FILE_THAT_EXISTS, $symlinkPath);

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->writeFile($symlinkPath, 'overwritten');
        } finally {
            self::assertStringEqualsFile(self::FORBIDDEN_FILE_THAT_EXISTS, 'I exist');
            if (is_link($symlinkPath)) {
                self::assertTrue(unlink($symlinkPath));
            }
        }
    }

    public function testWriteFile_throwsWhenWritingThroughDanglingSymlink(): void
    {
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/dangling-write.link';
        symlink('/nonexistent-target-12345', $symlinkPath);

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->writeFile($symlinkPath, 'content');
        } finally {
            if (is_link($symlinkPath)) {
                self::assertTrue(unlink($symlinkPath));
            }
        }
    }

    public function testWriteFile_canOverwriteExistingRegularFileInAllowedDir(): void
    {
        $file = ROOT_DIR . self::TEST_DIR . '/overwrite.txt';
        file_put_contents($file, 'original');

        $this->testee->writeFile($file, 'updated');

        self::assertStringEqualsFile($file, 'updated');
    }

    public function testWriteFile_rejectsTrailingSeparator(): void
    {
        $file = ROOT_DIR . self::TEST_DIR . '/trailing-write.txt';

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->writeFile($file . '/', 'content');
        } finally {
            self::assertFileDoesNotExist($file);
        }
    }

    public function testWriteFile_rejectsSymlinkWithTrailingSeparator(): void
    {
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/trailing-write.link';
        self::assertTrue(symlink(self::FORBIDDEN_FILE_THAT_EXISTS, $symlinkPath));

        try {
            $this->testee->writeFile($symlinkPath . '/', 'overwritten');
            self::fail('Writing through a symlink with a trailing separator must fail.');
        } catch (FileAccessException) {
            self::assertStringEqualsFile(self::FORBIDDEN_FILE_THAT_EXISTS, 'I exist');
        }
    }

    public function testEnsureDirectory_createsDirectoryUnderAllowedPath(): void
    {
        $directory = ROOT_DIR . self::TEST_DIR . '/created/nested';

        $this->testee->ensureDirectory($directory);

        self::assertDirectoryExists($directory);
    }

    public function testEnsureDirectory_isIdempotentForExistingDirectory(): void
    {
        $this->testee->ensureDirectory(ROOT_DIR . self::EMPTY_DIR);

        self::assertDirectoryExists(ROOT_DIR . self::EMPTY_DIR);
    }

    public function testEnsureDirectory_rejectsDisallowedParent(): void
    {
        $this->expectException(FileAccessException::class);

        $this->testee->ensureDirectory('/etc/smolcms-test-dir');
    }

    public function testEnsureDirectory_rejectsSymlinks(): void
    {
        $symlinkPath = ROOT_DIR . self::TEST_DIR . '/linked-dir';
        self::assertTrue(symlink(ROOT_DIR . self::EMPTY_DIR, $symlinkPath));

        try {
            $this->expectException(FileAccessException::class);
            $this->expectExceptionMessage('Refusing to follow symlink');
            $this->testee->ensureDirectory($symlinkPath);
        } finally {
            self::assertTrue(unlink($symlinkPath));
        }
    }

    public function testIsPathAllowed_rejectsSiblingWithSharedPrefix(): void
    {
        self::assertFalse($this->testee->isPathAllowed(ROOT_DIR . self::SIBLING_FILE));
    }

    public function testIsPathAllowed_acceptsExactAllowedDirectory(): void
    {
        self::assertTrue($this->testee->isPathAllowed(ROOT_DIR . '/private'));
    }
}

readonly class FailingReadFileContentsFileSystemAccessService extends FileSystemAccessService
{
    protected function readFileContents(string $resolvedPath): string|false
    {
        return false;
    }
}
