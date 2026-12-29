<?php

declare(strict_types=1);

namespace SmolCms\Exception;

use RuntimeException;
use SmolCms\Data\Constant\HttpStatus;

/**
 * Raised when a browser client presents a missing, malformed, or stale
 * deployed commit hash. The SPA reloads the current page on 426.
 */
final class ClientVersionMismatchException extends RuntimeException implements HttpException
{
    public function __construct()
    {
        parent::__construct('The client build does not match the deployed build.');
    }

    public function getStatus(): HttpStatus
    {
        return HttpStatus::UPGRADE_REQUIRED;
    }
}
