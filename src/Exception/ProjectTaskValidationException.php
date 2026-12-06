<?php

declare(strict_types=1);

namespace SmolCms\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;

/**
 * A task request is syntactically valid but references invalid domain data,
 * such as a field outside the task's projects or a value that does not match
 * its field type.
 */
final class ProjectTaskValidationException extends RuntimeException implements HttpException
{
    public function getStatus(): HttpStatus
    {
        return HttpStatus::BAD_REQUEST;
    }
}
