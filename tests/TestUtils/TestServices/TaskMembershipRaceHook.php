<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use Closure;

/** One-shot hook invoked after a task's membership count is read. */
final class TaskMembershipRaceHook
{
    private ?Closure $afterCountForTask = null;

    public function setAfterCountForTask(?Closure $callback): void
    {
        $this->afterCountForTask = $callback;
    }

    public function runAfterCountForTask(int $taskId): void
    {
        $callback = $this->afterCountForTask;
        $this->afterCountForTask = null;
        if ($callback !== null) {
            $callback($taskId);
        }
    }
}
