<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use RuntimeException;

/**
 * Makes ImageStorageService::storeOriginal() throw after the original file was
 * written, to exercise cleanup of partially completed upload batches.
 */
final class OriginalWriteFailureHook
{
    public int $calls = 0;
    public int $throwOnCall = 0;

    public function afterOriginalWritten(): void
    {
        $this->calls++;
        if ($this->calls === $this->throwOnCall) {
            throw new RuntimeException('Simulated storage failure after the original was written.');
        }
    }
}
