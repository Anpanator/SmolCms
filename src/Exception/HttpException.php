<?php

declare(strict_types=1);

namespace SmolCms\Exception;

use SmolCms\Data\Constant\HttpStatus;
use Throwable;

/**
 * Marks a domain exception as a client-facing HTTP error. ExceptionResponseService
 * maps it to the status returned by getStatus() instead of a generic 500.
 */
interface HttpException extends Throwable
{
    public function getStatus(): HttpStatus;
}
