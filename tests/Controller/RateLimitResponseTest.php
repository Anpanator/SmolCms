<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Controller\RateLimitResponse;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\TestUtils\SimpleTestCase;

class RateLimitResponseTest extends SimpleTestCase
{
    public function testTooManyRequestsReturnsAnEmpty429WithRetryAfter(): void
    {
        $response = RateLimitResponse::tooManyRequests(42);

        self::assertSame(HttpStatus::TOO_MANY_REQUESTS, $response->getStatus());
        self::assertNull($response->getContent());
        self::assertSame(
            [HttpHeader::RETRY_AFTER->value => '42'],
            $response->getHeaders(),
        );
    }

    public function testRetryAfterIsAtLeastOneSecond(): void
    {
        foreach ([0, -5] as $retryAfterSeconds) {
            $response = RateLimitResponse::tooManyRequests($retryAfterSeconds);

            self::assertSame(
                [HttpHeader::RETRY_AFTER->value => '1'],
                $response->getHeaders(),
            );
        }
    }
}
