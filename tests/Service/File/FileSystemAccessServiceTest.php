<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\File;

use InvalidArgumentException;
use RuntimeException;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestLogFiles;

class FileSystemAccessServiceTest extends SimpleTestCase
{
    private const string FORBIDDEN_PATH = '/etc/passwd';

    private FileSystemAccessService $testee;
    private string $testRoot;
    private string $allowedDirectory;
    private string $testDirectory;
    private string $emptyDirectory;
    private string $testFile;
    private string $forbiddenFileThatExists;
    private string $siblingDirectory;
    private string $siblingFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testRoot = TestLogFiles::createScratchDirectory('fs-access');
        $this->allowedDirectory = $this->testRoot . '/private';
        $this->testDirectory = $this->allowedDirectory . '/test-fs-access';
        $this->emptyDirectory = $this->testDirectory . '/empty';
        $this->testFile = $this->testDirectory . '/test.txt';
        $this->forbiddenFileThatExists = $this->testRoot . '/forbidden.txt';
        $this->siblingDirectory = $this->testRoot . '/private_test_sibling';
        $this->siblingFile = $this->siblingDirectory . '/secret.txt';
        self::ensureDirectory($this->emptyDirectory);
        $this->testee = new FileSystemAccessService($this->allowedDirectory);
        file_put_contents($this->testFile, 'hello world');
        file_put_contents($this->forbiddenFileThatExists, 'I exist');
        self::ensureDirectory($this->siblingDirectory);
        file_put_contents($this->siblingFile, 'sibling secret');
    }

    protected function tearDown(): void
    {
        FileSystemTestUtils::removeDirectoryRecursive($this->testRoot);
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
        $result = $this->testee->readFile($this->testFile);
        self::assertSame('hello world', $result);
    }

    public function testReadFile_throwsWhenFileDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->readFile($this->testDirectory . '/nonexistent.txt');
    }

    public function testReadFile_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->readFile(self::FORBIDDEN_PATH);
    }

    public function testReadFile_returnsEmptyStringForEmptyFile(): void
    {
        $file = $this->testDirectory . '/empty.txt';
        file_put_contents($file, '');

        self::assertSame('', $this->testee->readFile($file));
    }

    public function testReadFile_throwsWhenPathIsDirectory(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->readFile($this->emptyDirectory);
    }

    public function testReadFile_throwsWhenContentsCannotBeRead(): void
    {
        $testee = new FailingReadFileContentsFileSystemAccessService($this->allowedDirectory);

        $this->expectException(FileAccessException::class);
        $this->expectExceptionMessage('Could not read file');
        $testee->readFile($this->testFile);
    }

    public function testHashFile_returnsHashForAllowedFile(): void
    {
        self::assertSame(
            hash('sha256', 'hello world'),
            $this->testee->hashFile($this->testFile),
        );
    }

    public function testHashFile_throwsWhenFileDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->hashFile($this->testDirectory . '/nonexistent.txt');
    }

    public function testHashFile_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->hashFile(self::FORBIDDEN_PATH);
    }

    public function testHashFile_rejectsUnknownAlgorithm(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->testee->hashFile($this->testFile, 'not-a-hash');
    }

    public function testIsReadableFile_returnsTrueForReadableFile(): void
    {
        self::assertTrue($this->testee->isReadableFile($this->testFile));
    }

    public function testIsReadableFile_returnsFalseForMissingFile(): void
    {
        self::assertFalse($this->testee->isReadableFile($this->testDirectory . '/missing.txt'));
    }

    public function testIsReadableFile_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->isReadableFile(self::FORBIDDEN_PATH);
    }

    public function testDirectoryExists_returnsTrueForExistingDirectory(): void
    {
        self::assertTrue($this->testee->directoryExists($this->emptyDirectory));
    }

    public function testDirectoryExists_returnsFalseForMissingDirectory(): void
    {
        self::assertFalse($this->testee->directoryExists($this->testDirectory . '/missing-dir'));
    }

    public function testDirectoryExists_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->directoryExists('/etc');
    }

    public function testIsSameFile_comparesResolvedPaths(): void
    {
        self::assertTrue($this->testee->isSameFile($this->testFile, $this->testFile));
        self::assertFalse($this->testee->isSameFile(
            $this->testFile,
            $this->testDirectory . '/nonexistent.txt',
        ));
    }

    public function testIsSameFile_detectsHardLinks(): void
    {
        $hardLink = $this->testDirectory . '/hardlink.txt';
        self::assertTrue(link($this->testFile, $hardLink));

        self::assertTrue($this->testee->isSameFile($this->testFile, $hardLink));
    }

    public function testIsSamePath_comparesCanonicalLocations(): void
    {
        self::assertTrue($this->testee->isSamePath(
            $this->testDirectory . '/not-created.txt',
            $this->testDirectory . '/./not-created.txt',
        ));
        self::assertFalse($this->testee->isSamePath(
            $this->testDirectory . '/first.txt',
            $this->testDirectory . '/second.txt',
        ));
    }

    public function testFileExists_returnsTrueForExistingFile(): void
    {
        $result = $this->testee->fileExists($this->testFile);
        self::assertTrue($result);
    }

    public function testFileExists_returnsFalseForMissingFile(): void
    {
        $result = $this->testee->fileExists($this->testDirectory . '/nonexistent.txt');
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
        $this->testee->fileExists($this->testFile . '/');
    }

    public function testPathExists_detectsFilesDirectoriesAndSymlinks(): void
    {
        $file = $this->testDirectory . '/entry-file.txt';
        $directory = $this->testDirectory . '/entry-dir';
        $symlink = $this->testDirectory . '/entry.link';
        $danglingSymlink = $this->testDirectory . '/dangling-entry.link';
        file_put_contents($file, 'entry');
        self::ensureDirectory($directory);
        self::assertTrue(symlink($file, $symlink));
        self::assertTrue(symlink('/nonexistent-entry-target-12345', $danglingSymlink));

        self::assertTrue($this->testee->pathExists($file));
        self::assertTrue($this->testee->pathExists($directory));
        self::assertTrue($this->testee->pathExists($symlink));
        self::assertTrue($this->testee->pathExists($danglingSymlink));
        self::assertFalse($this->testee->pathExists($this->testDirectory . '/missing-entry.txt'));
    }

    public function testPathExists_rejectsTrailingSeparator(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->pathExists($this->testFile . '/');
    }

    public function testIsDirectoryEntry_detectsRealDirectoriesWithoutFollowingSymlinks(): void
    {
        $directorySymlink = $this->testDirectory . '/directory-entry.link';
        self::assertTrue(symlink($this->emptyDirectory, $directorySymlink));

        self::assertTrue($this->testee->isDirectoryEntry($this->emptyDirectory));
        self::assertFalse($this->testee->isDirectoryEntry($this->testFile));
        self::assertFalse($this->testee->isDirectoryEntry($directorySymlink));
        self::assertFalse($this->testee->isDirectoryEntry(
            $this->testDirectory . '/missing-directory-entry',
        ));
    }

    public function testLinkFile_createsANewEntryWithoutCopying(): void
    {
        $source = $this->testDirectory . '/link-source.txt';
        $destination = $this->testDirectory . '/link-destination.txt';
        file_put_contents($source, 'linked content');

        $this->testee->linkFile($source, $destination);

        self::assertStringEqualsFile($destination, 'linked content');
        self::assertTrue($this->testee->isSameFile($source, $destination));
    }

    public function testLinkFile_rejectsExistingRegularFileWithoutReplacingIt(): void
    {
        $source = $this->testDirectory . '/link-replace-source.txt';
        $destination = $this->testDirectory . '/link-replace-destination.txt';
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
        $source = $this->testDirectory . '/link-directory-source.txt';
        $destination = $this->testDirectory . '/link-directory-destination';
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
        $source = $this->testDirectory . '/link-symlink-source.txt';
        $symlinkTarget = $this->testDirectory . '/link-symlink-target.txt';
        $destination = $this->testDirectory . '/link-symlink-destination.link';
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
        $source = $this->testDirectory . '/move-source.txt';
        $destination = $this->testDirectory . '/move-destination.txt';
        file_put_contents($source, 'move me');

        $this->testee->moveFile($source, $destination);

        self::assertFileDoesNotExist($source);
        self::assertStringEqualsFile($destination, 'move me');
    }

    public function testMoveFile_replacesExistingDestination(): void
    {
        $source = $this->testDirectory . '/replace-source.txt';
        $destination = $this->testDirectory . '/replace-destination.txt';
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
            $this->testDirectory . '/missing-source.txt',
            $this->testDirectory . '/move-destination.txt',
        );
    }

    public function testMoveFile_throwsWhenRenameFailsAndKeepsSource(): void
    {
        $source = $this->testDirectory . '/rename-failure-source.txt';
        $destinationDirectory = $this->testDirectory . '/rename-failure-destination';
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
        $source = $this->testDirectory . '/move-trailing-source.txt';
        $destination = $this->testDirectory . '/move-trailing-destination.txt';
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
        $lockPath = $this->testDirectory . '/service.lock';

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
        $lockPath = $this->testDirectory . '/contended.lock';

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
        $lockPath = $this->testDirectory . '/trailing.lock';

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->acquireLock($lockPath . '/');
        } finally {
            self::assertFileDoesNotExist($lockPath);
        }
    }

    public function testAcquireLock_rejectsSymlinkWithTrailingSeparator(): void
    {
        $outsideTarget = $this->siblingDirectory . '/escaped.lock';
        $symlinkPath = $this->testDirectory . '/escaping-lock.link';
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
        $source = $this->testDirectory . '/move-source-allowed.txt';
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
        $source = $this->testDirectory . '/symlink-source.txt';
        $symlinkPath = $this->testDirectory . '/symlink-destination.link';
        file_put_contents($source, 'source content');
        self::assertTrue(symlink($this->forbiddenFileThatExists, $symlinkPath));

        try {
            $this->testee->moveFile($source, $symlinkPath);
            self::fail('Moving over a symlink must fail.');
        } catch (FileAccessException) {
            self::assertFileExists($source);
            self::assertStringEqualsFile($this->forbiddenFileThatExists, 'I exist');
        } finally {
            if (is_link($symlinkPath)) {
                self::assertTrue(unlink($symlinkPath));
            }
        }
    }

    public function testMoveFile_rejectsSymlinkSource(): void
    {
        $target = $this->testDirectory . '/symlink-source-target.txt';
        $symlinkPath = $this->testDirectory . '/symlink-source.link';
        $destination = $this->testDirectory . '/symlink-source-destination.txt';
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
        $file = $this->testDirectory . '/to-delete.txt';
        file_put_contents($file, 'delete me');

        $this->testee->deleteFile($file);

        self::assertFileDoesNotExist($file);
    }

    public function testDeleteFile_throwsWhenFileDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFile($this->testDirectory . '/nonexistent.txt');
    }

    public function testDeleteFile_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFile($this->forbiddenFileThatExists);
    }

    public function testDeleteFile_throwsWhenThePathIsADirectory(): void
    {
        $this->expectException(FileAccessException::class);
        try {
            $this->testee->deleteFile($this->emptyDirectory);
        } finally {
            self::assertDirectoryExists($this->emptyDirectory);
        }
    }

    public function testDeleteFile_rejectsSymlinkWithoutDeletingItsTarget(): void
    {
        $target = $this->testDirectory . '/delete-symlink-target.txt';
        $symlinkPath = $this->testDirectory . '/delete-symlink.link';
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
        $file = $this->testDirectory . '/delete-entry.txt';
        $symlinkTarget = $this->testDirectory . '/delete-entry-target.txt';
        $symlinkPath = $this->testDirectory . '/delete-entry.link';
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
            $this->testDirectory . '/missing-delete-entry.txt',
        ));
    }

    public function testDeleteFileEntryIfExists_refusesDirectory(): void
    {
        $this->expectException(FileAccessException::class);
        try {
            $this->testee->deleteFileEntryIfExists($this->emptyDirectory);
        } finally {
            self::assertDirectoryExists($this->emptyDirectory);
        }
    }

    public function testDeleteFileEntryIfExists_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileEntryIfExists($this->forbiddenFileThatExists);
    }

    public function testDeleteFileEntryIfExists_rejectsTrailingSeparator(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileEntryIfExists($this->testFile . '/');
    }

    public function testDeleteFileIfExists_deletesAnExistingFile(): void
    {
        $file = $this->testDirectory . '/delete-if-exists.txt';
        file_put_contents($file, 'delete me');

        self::assertTrue($this->testee->deleteFileIfExists($file));
        self::assertFileDoesNotExist($file);
    }

    public function testDeleteFileIfExists_returnsFalseForMissingFile(): void
    {
        self::assertFalse($this->testee->deleteFileIfExists(
            $this->testDirectory . '/missing-delete-if-exists.txt',
        ));
    }

    public function testDeleteFileIfExists_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileIfExists($this->forbiddenFileThatExists);
    }

    public function testDeleteFileIfExists_returnsFalseForSymlinkWithoutDeletingItsTarget(): void
    {
        $target = $this->testDirectory . '/delete-if-exists-symlink-target.txt';
        $symlinkPath = $this->testDirectory . '/delete-if-exists-symlink.link';
        file_put_contents($target, 'keep me');
        self::assertTrue(symlink($target, $symlinkPath));

        self::assertFalse($this->testee->deleteFileIfExists($symlinkPath));
        self::assertTrue(is_link($symlinkPath));
        self::assertStringEqualsFile($target, 'keep me');
    }

    public function testDeleteFileIfExists_rejectsTrailingSeparator(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileIfExists($this->testFile . '/');
    }

    public function testDeleteFileIfExists_throwsForSymlinkPathOutsideAllowlist(): void
    {
        $symlinkPath = $this->siblingDirectory . '/outside-delete.link';
        self::assertTrue(symlink($this->testFile, $symlinkPath));

        $this->expectException(FileAccessException::class);
        $this->testee->deleteFileIfExists($symlinkPath);
    }

    public function testListFiles_returnsEmptyArrayForEmptyDirectory(): void
    {
        $result = $this->testee->listFiles($this->emptyDirectory);
        self::assertSame([], $result);
    }

    public function testListFiles_throwsWhenNotADirectory(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listFiles($this->testFile);
    }

    public function testListFiles_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listFiles(self::FORBIDDEN_PATH);
    }

    public function testListFiles_throwsWhenPathDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listFiles($this->testRoot . '/nonexistent-dir-12345');
    }

    public function testListFiles_returnsFiles(): void
    {
        file_put_contents($this->testDirectory . '/a.txt', 'a');
        file_put_contents($this->testDirectory . '/b.txt', 'b');

        $result = $this->testee->listFiles($this->testDirectory);

        self::assertSame(['a.txt', 'b.txt', 'test.txt'], $result);
    }

    public function testListFiles_skipsBrokenSymlinks(): void
    {
        $symlinkPath = $this->testDirectory . '/broken.link';
        symlink('/nonexistent-target-12345', $symlinkPath);

        file_put_contents($this->testDirectory . '/real.txt', 'real');

        $result = $this->testee->listFiles($this->testDirectory);

        self::assertSame(['real.txt', 'test.txt'], $result);
    }

    public function testListFiles_skipsSymlinksToAllowedFiles(): void
    {
        $targetPath = $this->testDirectory . '/target.txt';
        $symlinkPath = $this->testDirectory . '/linked.txt';
        file_put_contents($targetPath, 'target');
        symlink($targetPath, $symlinkPath);

        self::assertSame(['target.txt', 'test.txt'], $this->testee->listFiles($this->testDirectory));
    }

    public function testListDirectories_returnsSubdirectoriesOnlyInSortedOrder(): void
    {
        self::ensureDirectory($this->testDirectory . '/sub-b');
        self::ensureDirectory($this->testDirectory . '/sub-a');

        $result = $this->testee->listDirectories($this->testDirectory);

        self::assertSame(['empty', 'sub-a', 'sub-b'], $result);
    }

    public function testListDirectories_skipsSymlinks(): void
    {
        self::ensureDirectory($this->testDirectory . '/real');
        symlink($this->emptyDirectory, $this->testDirectory . '/allowed-link');
        symlink($this->forbiddenFileThatExists, $this->testDirectory . '/outside-link');

        $result = $this->testee->listDirectories($this->testDirectory);

        self::assertSame(['empty', 'real'], $result);
    }

    public function testListDirectories_throwsWhenNotADirectory(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listDirectories($this->testFile);
    }

    public function testListDirectories_throwsWhenPathNotAllowed(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listDirectories(self::FORBIDDEN_PATH);
    }

    public function testListDirectories_throwsWhenPathDoesNotExist(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listDirectories($this->testRoot . '/nonexistent-dir-12345');
    }

    public function testFileExists_throwsWhenResolvedPathNotAllowed(): void
    {
        $symlinkPath = $this->testDirectory . '/escape.link';
        symlink(self::FORBIDDEN_PATH, $symlinkPath);

        $this->expectException(FileAccessException::class);
        $this->testee->fileExists($symlinkPath);
    }

    public function testWriteFile_success(): void
    {
        $file = $this->testDirectory . '/written.txt';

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
        $this->testee->readFile($this->siblingFile);
    }

    public function testFileExists_rejectsSiblingWithSharedPrefix(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->fileExists($this->siblingFile);
    }

    public function testDeleteFile_rejectsSiblingWithSharedPrefix(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->deleteFile($this->siblingFile);
    }

    public function testListFiles_rejectsSiblingWithSharedPrefix(): void
    {
        $this->expectException(FileAccessException::class);
        $this->testee->listFiles($this->siblingDirectory);
    }

    public function testWriteFile_throwsWhenWritingThroughSymlinkToDisallowedTarget(): void
    {
        $symlinkPath = $this->testDirectory . '/escape-write.link';
        symlink($this->forbiddenFileThatExists, $symlinkPath);

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->writeFile($symlinkPath, 'overwritten');
        } finally {
            self::assertStringEqualsFile($this->forbiddenFileThatExists, 'I exist');
            if (is_link($symlinkPath)) {
                self::assertTrue(unlink($symlinkPath));
            }
        }
    }

    public function testWriteFile_throwsWhenWritingThroughDanglingSymlink(): void
    {
        $symlinkPath = $this->testDirectory . '/dangling-write.link';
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
        $file = $this->testDirectory . '/overwrite.txt';
        file_put_contents($file, 'original');

        $this->testee->writeFile($file, 'updated');

        self::assertStringEqualsFile($file, 'updated');
    }

    public function testWriteFile_rejectsTrailingSeparator(): void
    {
        $file = $this->testDirectory . '/trailing-write.txt';

        $this->expectException(FileAccessException::class);
        try {
            $this->testee->writeFile($file . '/', 'content');
        } finally {
            self::assertFileDoesNotExist($file);
        }
    }

    public function testWriteFile_rejectsSymlinkWithTrailingSeparator(): void
    {
        $symlinkPath = $this->testDirectory . '/trailing-write.link';
        self::assertTrue(symlink($this->forbiddenFileThatExists, $symlinkPath));

        try {
            $this->testee->writeFile($symlinkPath . '/', 'overwritten');
            self::fail('Writing through a symlink with a trailing separator must fail.');
        } catch (FileAccessException) {
            self::assertStringEqualsFile($this->forbiddenFileThatExists, 'I exist');
        }
    }

    public function testEnsureDirectory_createsDirectoryUnderAllowedPath(): void
    {
        $directory = $this->testDirectory . '/created/nested';

        $this->testee->ensureDirectory($directory);

        self::assertDirectoryExists($directory);
    }

    public function testEnsureDirectory_isIdempotentForExistingDirectory(): void
    {
        $this->testee->ensureDirectory($this->emptyDirectory);

        self::assertDirectoryExists($this->emptyDirectory);
    }

    public function testEnsureDirectory_rejectsDisallowedParent(): void
    {
        $this->expectException(FileAccessException::class);

        $this->testee->ensureDirectory('/etc/smolcms-test-dir');
    }

    public function testEnsureDirectory_rejectsSymlinks(): void
    {
        $symlinkPath = $this->testDirectory . '/linked-dir';
        self::assertTrue(symlink($this->emptyDirectory, $symlinkPath));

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
        self::assertFalse($this->testee->isPathAllowed($this->siblingFile));
    }

    public function testIsPathAllowed_acceptsExactAllowedDirectory(): void
    {
        self::assertTrue($this->testee->isPathAllowed($this->allowedDirectory));
    }
}

readonly class FailingReadFileContentsFileSystemAccessService extends FileSystemAccessService
{
    protected function readFileContents(string $resolvedPath): string|false
    {
        return false;
    }
}
