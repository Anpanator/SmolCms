<?php
declare(strict_types=1);

namespace SmolCms\Service\Project\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Exception\HttpException;

/**
 * The authenticated user is not the owner or an assigned member of the project.
 */
final class ProjectForbiddenException extends RuntimeException implements HttpException
{
    public function getStatus(): HttpStatus
    {
        return HttpStatus::FORBIDDEN;
    }
}
