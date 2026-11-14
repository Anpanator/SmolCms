<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\ContextService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class ApplicationCoreTest extends FunctionalTestCase
{
    #[Autowire]
    private ContextService $contextService;

    public function testSimulateRequest_returnsNotFoundForUnknownPath(): void
    {
        $response = $this->simulateRequest($this->createRequest('/does-not-exist', HttpMethod::GET));

        self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
    }

    public function testSimulateRequest_returnsMethodNotAllowedWithAllowHeaderForKnownPath(): void
    {
        $response = $this->simulateRequest($this->createRequest('/login', HttpMethod::PUT));

        self::assertSame(HttpStatus::METHOD_NOT_ALLOWED, $response->getStatus());
        self::assertSame('GET, POST', $response->getHeaders()[HttpHeader::ALLOW->value]);
        self::assertNull($response->getContent());
    }

    public function testSimulateRequest_returnsMethodNotAllowedForPatch(): void
    {
        $response = $this->simulateRequest($this->createRequest('/login', HttpMethod::PATCH));

        self::assertSame(HttpStatus::METHOD_NOT_ALLOWED, $response->getStatus());
        self::assertSame('GET, POST', $response->getHeaders()[HttpHeader::ALLOW->value]);
    }

    public function testSimulateRequest_generatesANewRequestIdForEveryRequest(): void
    {
        $this->simulateRequest($this->createRequest('/healthz', HttpMethod::GET));
        $firstRequestId = $this->contextService->getContext(ContextKey::REQUEST_ID);

        $this->simulateRequest($this->createRequest('/healthz', HttpMethod::GET));
        $secondRequestId = $this->contextService->getContext(ContextKey::REQUEST_ID);

        self::assertIsString($firstRequestId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $firstRequestId);
        self::assertIsString($secondRequestId);
        self::assertNotSame($firstRequestId, $secondRequestId);
    }

    private function createRequest(string $path, HttpMethod $method): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: $method,
        );
    }
}
