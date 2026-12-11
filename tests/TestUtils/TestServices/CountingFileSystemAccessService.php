<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SmolCms\Service\File\FileSystemAccessService;

/**
 * FileSystemAccessService that records the calls image listings must not make.
 */
readonly class CountingFileSystemAccessService extends FileSystemAccessService
{
    public function __construct(
        private FileSystemCallCounter $counter,
        string ...$allowedDirectories,
    )
    {
        parent::__construct(...$allowedDirectories);
    }

    public function fileExists(string $path): bool
    {
        $this->counter->fileExistsCalls++;
        return parent::fileExists($path);
    }

    public function readFile(string $path): string
    {
        $this->counter->readFileCalls++;
        return parent::readFile($path);
    }

    public function listFiles(string $path): array
    {
        $this->counter->listFilesCalls++;
        return parent::listFiles($path);
    }
}
