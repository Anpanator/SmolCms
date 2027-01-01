<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

/**
 * Controls when DuplicateOnRecheckImageEntityService reports a checksum as
 * already stored. Defaults to never matching so tests see the real lookup.
 */
final class DuplicateOnRecheckHook
{
    public int $calls = 0;
    public int $duplicateOnCall = 0;

    public function reset(): void
    {
        $this->calls = 0;
        $this->duplicateOnCall = 0;
    }

    public function shouldReportDuplicate(): bool
    {
        $this->calls++;
        return $this->calls === $this->duplicateOnCall;
    }
}
