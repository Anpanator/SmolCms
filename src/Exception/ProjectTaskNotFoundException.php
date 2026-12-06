<?php

declare(strict_types=1);

namespace SmolCms\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;

/**
 * A referenced project, task, state, or dependency is missing or outside the
 * actor's visible projects.
 */
final class ProjectTaskNotFoundException extends RuntimeException implements HttpException
{
    public function getStatus(): HttpStatus
    {
        return HttpStatus::NOT_FOUND;
    }
}
