<?php

declare(strict_types=1);

namespace SmolCms\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;

class FileAccessException extends RuntimeException implements HttpException
{
    public function getStatus(): HttpStatus
    {
        return HttpStatus::NOT_FOUND;
    }
}
