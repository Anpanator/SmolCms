<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use Closure;

/** One-shot hook invoked after project visibility is loaded. */
final class ProjectAccessRaceHook
{
    private ?Closure $afterListVisibleProjects = null;

    public function setAfterListVisibleProjects(?Closure $callback): void
    {
        $this->afterListVisibleProjects = $callback;
    }

    public function runAfterListVisibleProjects(): void
    {
        $callback = $this->afterListVisibleProjects;
        $this->afterListVisibleProjects = null;
        if ($callback !== null) {
            $callback();
        }
    }
}
