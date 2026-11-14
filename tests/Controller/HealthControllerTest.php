<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Controller\HealthController;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\HealthService;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\FunctionalTestCase;

class HealthControllerTest extends FunctionalTestCase
{
    #[Stub(HealthService::class)]
    private HealthService|MockObject $healthService;

    public function testHealthRouteReturnsOkWhenDatabaseIsReachable(): void
    {
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/healthz'),
            method: HttpMethod::GET,
        ));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testControllerReturnsServiceUnavailableWhenDatabaseCheckFails(): void
    {
        $this->healthService
            ->method('isDatabaseReachable')
            ->willReturn(false)
            ->seal();
        $controller = new HealthController($this->healthService);

        $response = $controller->getAction($this->createEmptyRequest());

        self::assertSame(HttpStatus::SERVICE_UNAVAILABLE, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testControllerReturnsOkWhenDatabaseCheckSucceeds(): void
    {
        $this->healthService
            ->method('isDatabaseReachable')
            ->willReturn(true)
            ->seal();
        $controller = new HealthController($this->healthService);

        $response = $controller->getAction($this->createEmptyRequest());

        self::assertSame(HttpStatus::OK, $response->getStatus());
    }

    private function createEmptyRequest(): EmptyRequest
    {
        return new EmptyRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/healthz'),
            method: HttpMethod::GET,
        ));
    }
}
