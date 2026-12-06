<?php
declare(strict_types=1);

namespace SmolCms\Service\Project\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Exception\HttpException;

/**
 * A project, state, field, or referenced user does not exist.
 */
final class ProjectNotFoundException extends RuntimeException implements HttpException
{
    public function getStatus(): HttpStatus
    {
        return HttpStatus::NOT_FOUND;
    }
}
