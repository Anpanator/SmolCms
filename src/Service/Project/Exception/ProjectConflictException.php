<?php
declare(strict_types=1);

namespace SmolCms\Service\Project\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Exception\HttpException;

/**
 * A project-domain operation conflicts with the persisted state, e.g. a
 * duplicate slug, an existing member, or a mandatory state removal.
 */
final class ProjectConflictException extends RuntimeException implements HttpException
{
    public function getStatus(): HttpStatus
    {
        return HttpStatus::CONFLICT;
    }
}
