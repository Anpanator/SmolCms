<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Controller\ActionResultResponse;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\TestUtils\SimpleTestCase;

class ActionResultResponseTest extends SimpleTestCase
{
    public function testSuccessfulResultReturnsAnEmptyNoContentResponse(): void
    {
        $response = ActionResultResponse::fromResult(true);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(HttpStatus::NO_CONTENT, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testMissingResultReturnsNotFound(): void
    {
        $response = ActionResultResponse::fromResult(false);

        self::assertSame(Response::class, $response::class);
        self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
        self::assertNull($response->getContent());
    }
}
