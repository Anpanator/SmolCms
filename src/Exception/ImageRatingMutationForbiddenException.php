<?php

declare(strict_types=1);

namespace SmolCms\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;

final class ImageRatingMutationForbiddenException extends RuntimeException implements HttpException
{
    public function getStatus(): HttpStatus
    {
        return HttpStatus::FORBIDDEN;
    }
}
