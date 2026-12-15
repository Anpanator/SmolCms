<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use Closure;

/** Hook invoked after a decision or its options are read. */
final class TaskCommentDecisionRaceHook
{
    private ?Closure $afterRead = null;

    public function setAfterRead(?Closure $callback): void
    {
        $this->afterRead = $callback;
    }

    public function reset(): void
    {
        $this->afterRead = null;
    }

    public function runAfterRead(string $read): void
    {
        $callback = $this->afterRead;
        if ($callback !== null) {
            $callback($read);
        }
    }
}
