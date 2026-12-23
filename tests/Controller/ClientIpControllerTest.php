<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\RouteEnum;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Factory\RequestFactory;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class ClientIpControllerTest extends FunctionalTestCase
{
    #[Autowire]
    private RequestFactory $requestFactory;

    /** @var array<string, mixed> */
    private array $originalServer;

    /** @var array<string, mixed> */
    private array $originalGet;

    /** @var array<string, mixed> */
    private array $originalPost;

    /** @var array<string, mixed> */
    private array $originalFiles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalServer = $_SERVER;
        $this->originalGet = $_GET;
        $this->originalPost = $_POST;
        $this->originalFiles = $_FILES;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        $_GET = $this->originalGet;
        $_POST = $this->originalPost;
        $_FILES = $this->originalFiles;
        $this->requestFactory->setTrustedProxies([]);
        $this->requestFactory->setHeaderReader(static fn(): array => []);
        parent::tearDown();
    }

    public function testRouteReflectsClientIpAsPlainTextWithoutAuthentication(): void
    {
        $response = $this->simulateRequest($this->createRequest('203.0.113.42'));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(
            HttpContentType::TEXT_PLAIN_UTF_8->value,
            $response->getHeaders()[HttpHeader::CONTENT_TYPE->value],
        );
        self::assertSame('203.0.113.42', $response->getContent());
    }

    public function testRouteReflectsIpv6ClientAddress(): void
    {
        $response = $this->simulateRequest($this->createRequest('2001:db8::42'));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame('2001:db8::42', $response->getContent());
    }

    public function testTrustedProxyForwardedClientAddressIsReflected(): void
    {
        $response = $this->requestThroughFactory(
            remoteAddress: '10.0.0.1',
            forwardedFor: '198.51.100.7, 203.0.113.9',
            trustedProxies: ['10.0.0.1'],
        );

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame('203.0.113.9', $response->getContent());
    }

    public function testUntrustedPeerCannotSpoofTheForwardedClientAddress(): void
    {
        $response = $this->requestThroughFactory(
            remoteAddress: '198.51.100.20',
            forwardedFor: '203.0.113.99',
            trustedProxies: ['10.0.0.1'],
        );

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame('198.51.100.20', $response->getContent());
    }

    public function testMissingClientAddressReturnsInternalServerError(): void
    {
        $response = $this->simulateRequest($this->createRequest(null));

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
    }

    public function testMalformedClientAddressReturnsInternalServerError(): void
    {
        $response = $this->simulateRequest($this->createRequest('not-an-ip'));

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
    }

    private function createRequest(?string $clientAddress): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: RouteEnum::CLIENT_IP->path()),
            method: HttpMethod::GET,
            clientAddress: $clientAddress,
        );
    }

    /**
     * @param list<string> $trustedProxies
     */
    private function requestThroughFactory(
        string $remoteAddress,
        string $forwardedFor,
        array $trustedProxies,
    ): Response {
        $this->requestFactory->setTrustedProxies($trustedProxies);
        $headers = ['X-Forwarded-For' => $forwardedFor];
        $this->requestFactory->setHeaderReader(static fn(): array => $headers);

        $_SERVER = [
            'HTTP_HOST' => 'localhost',
            'REQUEST_URI' => RouteEnum::CLIENT_IP->path(),
            'REQUEST_METHOD' => HttpMethod::GET->value,
            'REMOTE_ADDR' => $remoteAddress,
        ];
        $_GET = [];
        $_POST = [];
        $_FILES = [];

        $request = $this->requestFactory->buildRequestFromGlobals();

        return $this->simulateRequest($request);
    }
}
