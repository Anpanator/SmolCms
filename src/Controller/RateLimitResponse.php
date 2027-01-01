<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Response\Response;

/**
 * The empty 429 response shared by rate-limited controller actions.
 */
final class RateLimitResponse
{
    private function __construct()
    {
    }

    public static function tooManyRequests(int $retryAfterSeconds): Response
    {
        return new Response(
            HttpStatus::TOO_MANY_REQUESTS,
            headers: [
                HttpHeader::RETRY_AFTER->value => (string)max(1, $retryAfterSeconds),
            ],
        );
    }
}
