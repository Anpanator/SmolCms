<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SmolCms\Service\File\FileSystemAccessService;

/**
 * FileSystemAccessService with a hook immediately before unlinking a file, so
 * tests can prove the unlink also runs inside the cleanup write transaction.
 */
readonly class CleanupRaceFileSystemAccessService extends FileSystemAccessService
{
    public function __construct(
        private CleanupRaceHook $hook,
        string ...$allowedDirectories,
    )
    {
        parent::__construct(...$allowedDirectories);
    }

    public function deleteFile(string $path): void
    {
        $this->hook->beforeDeleteFile($path);
        parent::deleteFile($path);
    }
}
