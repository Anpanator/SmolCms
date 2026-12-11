<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

/**
 * Mutable call counters shared by filesystem and image-pipeline test doubles.
 */
final class FileSystemCallCounter
{
    public int $fileExistsCalls = 0;
    public int $readFileCalls = 0;
    public int $listFilesCalls = 0;

    public function reset(): void
    {
        $this->fileExistsCalls = 0;
        $this->readFileCalls = 0;
        $this->listFilesCalls = 0;
    }
}
