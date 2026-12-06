<?php

declare(strict_types=1);

namespace SmolCms\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;

/**
 * A task operation conflicts with the current persisted state, such as a
 * duplicate membership/dependency, a dependency cycle, or a blocked WIP
 * transition.
 */
final class ProjectTaskConflictException extends RuntimeException implements HttpException
{
    public function getStatus(): HttpStatus
    {
        return HttpStatus::CONFLICT;
    }
}
