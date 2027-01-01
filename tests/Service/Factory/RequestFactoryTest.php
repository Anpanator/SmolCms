<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use InvalidArgumentException;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\PayloadTooLargeException;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Factory\RequestFactory;
use SmolCms\Service\Factory\UrlFactory;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

class RequestFactoryTest extends SimpleTestCase
{
#[Mock(UrlFactory::class)]
private UrlFactory|MockObject $urlFactory;

private RequestFactory $requestFactory;
private RequestInput $requestInput;

/** @var array<string, mixed> */
private array $headers = [];

protected function setUp(): void
{
    parent::setUp();
    $this->headers = [];
    $this->requestInput = new RequestInput(server: [], cookies: []);
    $this->requestFactory = new RequestFactory($this->urlFactory, requestInput: $this->requestInput);
    $this->requestFactory->setAllowedHosts(['example.com']);
    $this->requestFactory->setHeaderReader(fn(): array => $this->headers);
}

    public function testBuildRequestFromGlobals_usesHttpWhenHttpsIsAbsent(): void
    {
        $this->setRequestGlobals();
        $url = $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_usesHttpsWhenHttpsIsOn(): void
    {
        $this->setRequestGlobals(https: 'on');
        $url = $this->expectUrl('https://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_usesHttpWhenHttpsIsOff(): void
    {
        $this->setRequestGlobals(https: 'off');
        $url = $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_usesForwardedProtoWhenTlsTerminatesAtATrustedProxy(): void
    {
        $this->requestFactory->setTrustedProxies(['10.0.0.1']);
        $this->setRequestGlobals(
            clientAddress: '10.0.0.1',
            extraServer: ['HTTP_X_FORWARDED_PROTO' => 'https'],
        );
        $url = $this->expectUrl('https://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_usesTheRightmostForwardedProtoValue(): void
    {
        $this->requestFactory->setTrustedProxies(['10.0.0.1']);
        $this->setRequestGlobals(
            clientAddress: '10.0.0.1',
            extraServer: ['HTTP_X_FORWARDED_PROTO' => 'http, https'],
        );
        $url = $this->expectUrl('https://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_ignoresForwardedProtoFromAnUntrustedPeer(): void
    {
        $this->setRequestGlobals(
            clientAddress: '198.51.100.10',
            extraServer: ['HTTP_X_FORWARDED_PROTO' => 'https'],
        );
        $url = $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_ignoresTheClientControlledLeftmostForwardedProto(): void
    {
        $this->requestFactory->setTrustedProxies(['10.0.0.1']);
        $this->setRequestGlobals(
            clientAddress: '10.0.0.1',
            extraServer: ['HTTP_X_FORWARDED_PROTO' => 'https, http'],
        );
        $url = $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_fallsBackToTheConnectionSchemeForMalformedForwardedProto(): void
    {
        $this->requestFactory->setTrustedProxies(['10.0.0.1']);
        $this->setRequestGlobals(
            https: 'on',
            clientAddress: '10.0.0.1',
            extraServer: ['HTTP_X_FORWARDED_PROTO' => 'ftp'],
        );
        $url = $this->expectUrl('https://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_usesHttpsWhenTheServerPortIs443(): void
    {
        $this->setRequestGlobals(extraServer: ['SERVER_PORT' => '443']);
        $url = $this->expectUrl('https://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_keepsDefaultPortsImplicitWhenHostOmitsThem(): void
    {
        $this->setRequestGlobals(extraServer: ['SERVER_PORT' => '8080']);
        $url = $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame(
            $url,
            $request->url,
            'the internal server port must not leak into the public request URL',
        );
    }

    public function testBuildRequestFromGlobals_rejectsHostOutsideTheAllowlist(): void
    {
        $this->requestFactory->setAllowedHosts(['allowed.example']);
        $this->setRequestGlobals();
        $this->urlFactory->expects(self::never())->method('createUrlFromUrlString')->seal();

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Host is not allowed.');

        $this->requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_acceptsBareHostForAnyPort(): void
    {
        $this->requestFactory->setAllowedHosts(['example.com']);
        $this->setRequestGlobals(host: 'example.com:8443');
        $url = $this->expectUrl('http://example.com:8443/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_acceptsAllowedHostWithMatchingPort(): void
    {
        $this->requestFactory->setAllowedHosts(['example.com:8443']);
        $this->setRequestGlobals(host: 'example.com:8443');
        $url = $this->expectUrl('http://example.com:8443/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_rejectsAllowedHostWithAnotherPort(): void
    {
        $this->requestFactory->setAllowedHosts(['example.com:8443']);
        $this->setRequestGlobals(host: 'example.com:8080');
        $this->urlFactory->expects(self::never())->method('createUrlFromUrlString')->seal();

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Host is not allowed.');

        $this->requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_matchesTheDefaultPortForTheScheme(): void
    {
        $this->requestFactory->setAllowedHosts(['example.com:443']);
        $this->setRequestGlobals(https: 'on');
        $url = $this->expectUrl('https://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_rejectsMalformedHostHeader(): void
    {
        $this->requestFactory->setAllowedHosts(['example.com']);
        $this->setRequestGlobals(host: 'evil.example@example.com');
        $this->urlFactory->expects(self::never())->method('createUrlFromUrlString')->seal();

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Invalid Host header.');

        $this->requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_rejectsAnEmptyAllowlistInsteadOfDisablingValidation(): void
    {
        $this->urlFactory->expects(self::never())->method('createUrlFromUrlString')->seal();

        $this->expectException(InvalidArgumentException::class);

        $this->requestFactory->setAllowedHosts([]);
    }

    public function testBuildRequestFromGlobals_acceptsTheDefaultLoopbackHosts(): void
    {
        $requestFactory = new RequestFactory($this->urlFactory, requestInput: $this->requestInput);
        $requestFactory->setHeaderReader(fn(): array => $this->headers);
        $this->setRequestGlobals(host: 'localhost:8080');
        $url = new Url(
            protocol: 'https',
            host: 'localhost',
            path: '/resource',
            query: 'from=uri',
        );
        $this->urlFactory
            ->expects(self::once())
            ->method('createUrlFromUrlString')
            ->with('http://localhost:8080/resource?from=uri')
            ->willReturn($url)
            ->seal();

        $request = $requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
    }

    public function testBuildRequestFromGlobals_rejectsAnArbitraryHostWithTheDefaultAllowlist(): void
    {
        $requestFactory = new RequestFactory($this->urlFactory, requestInput: $this->requestInput);
        $requestFactory->setHeaderReader(fn(): array => $this->headers);
        $this->setRequestGlobals(host: 'attacker.example');
        $this->urlFactory->expects(self::never())->method('createUrlFromUrlString')->seal();

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Host is not allowed.');

        $requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_acceptsBracketedIpv6LoopbackHostEndToEnd(): void
    {
        $this->urlFactory->expects(self::never())->method('createUrlFromUrlString')->seal();
        $requestFactory = new RequestFactory(
            new UrlFactory(new Validator(new TestServiceResolver())),
            requestInput: $this->requestInput,
        );
        $requestFactory->setHeaderReader(fn(): array => $this->headers);
        $this->setRequestGlobals(host: '[::1]:8080', uri: '/healthz');

        $request = $requestFactory->buildRequestFromGlobals();

        self::assertSame('[::1]', $request->url->host);
        self::assertSame(8080, $request->url->port);
        self::assertSame('http://[::1]:8080/healthz', (string)$request->url);
    }

    /**
     * nginx normalizes the Host header before PHP sees it, so these values
     * exercise the raw application-level check directly.
     *
     * @return array<string, array{string, string}>
     */
    public static function hostileHostHeaderProvider(): array
    {
        return [
            'port suffix' => ['localhost:8080.evil.example', 'Invalid Host header.'],
            'slash' => ['localhost:8080/evil', 'Invalid Host header.'],
            'percent-encoded colon' => ['localhost%3A8080', 'Invalid Host header.'],
            'empty' => ['', 'Invalid Host header.'],
            'duplicate comma' => ['localhost,localhost', 'Invalid Host header.'],
            'comma suffix' => ['localhost:8080, evil.example', 'Invalid Host header.'],
            'extra colon' => ['localhost:8080:90', 'Invalid Host header.'],
            'query' => ['localhost:8080?x=1', 'Invalid Host header.'],
            'fragment' => ['localhost#frag', 'Invalid Host header.'],
            'unbracketed ipv6' => ['::1', 'Invalid Host header.'],
            'open bracket' => ['[::1', 'Invalid Host header.'],
            'subdomain suffix' => ['example.com.evil.example', 'Host is not allowed.'],
            'hyphen suffix' => ['evil-example.com', 'Host is not allowed.'],
        ];
    }

    #[DataProvider('hostileHostHeaderProvider')]
    public function testBuildRequestFromGlobals_rejectsHostileHostValues(
        string $hostHeader,
        string $expectedMessage,
    ): void {
        $this->setRequestGlobals(host: $hostHeader);
        $this->urlFactory->expects(self::never())->method('createUrlFromUrlString')->seal();

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_mapsQueryPostHeadersAndFiles(): void
    {
        $getParams = ['page' => '2', 'filter' => 'recent'];
        $postParams = ['title' => 'A title'];
        $headers = ['X-Correlation-ID' => 'request-123'];
        $files = [
            'attachment' => [
                'name' => 'document.txt',
                'type' => 'text/plain',
                'tmp_name' => '/tmp/document.txt',
                'error' => UPLOAD_ERR_OK,
                'size' => 12,
            ],
        ];
        $this->setRequestGlobals(
            https: 'on',
            method: 'POST',
            getParams: $getParams,
            postParams: $postParams,
            headers: $headers,
            files: $files,
            clientAddress: '203.0.113.77',
        );
        $url = $this->expectUrl('https://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($url, $request->url);
        self::assertSame(HttpMethod::POST, $request->method);
        self::assertSame($headers, $request->headers);
        self::assertSame($postParams, $request->postParams);
        self::assertSame($getParams, $request->getParams);
        self::assertSame($files, $request->files);
        self::assertSame('203.0.113.77', $request->clientAddress);
    }

    public function testBuildRequestFromGlobals_leavesClientAddressNullWithoutRemoteAddress(): void
    {
        $this->setRequestGlobals();
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertNull($request->clientAddress);
    }

    public function testBuildRequestFromGlobals_ignoresForwardedAddressFromAnUntrustedPeer(): void
    {
        $this->setRequestGlobals(headers: ['X-Forwarded-For' => '203.0.113.9'], clientAddress: '198.51.100.10');
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame('198.51.100.10', $request->clientAddress);
    }

    public function testBuildRequestFromGlobals_usesTheRightmostForwardedAddressBehindATrustedProxy(): void
    {
        $this->requestFactory->setTrustedProxies(['10.0.0.1']);
        $this->setRequestGlobals(
            headers: ['X-Forwarded-For' => '198.51.100.7, 203.0.113.9'],
            clientAddress: '10.0.0.1',
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame('203.0.113.9', $request->clientAddress);
    }

    public function testBuildRequestFromGlobals_matchesIpv4TrustedProxyCidrRanges(): void
    {
        $this->requestFactory->setTrustedProxies('10.0.0.0/8, 2001:db8::/32');
        $this->setRequestGlobals(headers: ['X-Forwarded-For' => '203.0.113.9'], clientAddress: '10.1.2.3');
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame('203.0.113.9', $request->clientAddress);
    }

    public function testBuildRequestFromGlobals_matchesIpv6TrustedProxyCidrRanges(): void
    {
        $this->requestFactory->setTrustedProxies('10.0.0.0/8, 2001:db8::/32');
        $this->setRequestGlobals(
            headers: ['X-Forwarded-For' => '2001:db8:aaaa::1, 2001:db8:ffff::42'],
            clientAddress: '2001:db8::1',
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame('2001:db8:ffff::42', $request->clientAddress);
    }

    public function testBuildRequestFromGlobals_fallsBackToTheTrustedProxyForMalformedForwardedValues(): void
    {
        $this->requestFactory->setTrustedProxies(['10.0.0.1']);
        $this->setRequestGlobals(headers: ['X-Forwarded-For' => '198.51.100.7, not-an-ip'], clientAddress: '10.0.0.1');
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame('10.0.0.1', $request->clientAddress);
    }

    public function testBuildRequestFromGlobals_readsForwardedAddressFromTheServerVariableWhenHeadersOmitIt(): void
    {
        $this->requestFactory->setTrustedProxies(['10.0.0.1']);
        $this->setRequestGlobals(
            headers: [],
            clientAddress: '10.0.0.1',
            extraServer: ['HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame('203.0.113.9', $request->clientAddress);
    }

    public function testBuildRequestFromGlobals_mapsAuthorizationWithoutInventingCookieHeader(): void
    {
        $this->requestInput->setCookie(
            SessionService::SESSION_NAME,
            'cookie-that-must-not-become-a-header',
        );
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . str_repeat('a', 64)];
        $this->setRequestGlobals(method: 'POST', headers: $headers);
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($headers, $request->headers);
        self::assertFalse(
            array_any(
                array_keys($request->headers),
                static fn(string|int $name): bool => is_string($name) && strcasecmp($name, 'Cookie') === 0,
            ),
            'RequestFactory must not turn the session cookie into a Cookie request header.',
        );
    }

    public function testBuildRequestFromGlobals_rejectsUnsupportedHttpMethodAsBadRequest(): void
    {
        $this->setRequestGlobals(method: 'TRACE');
        $this->expectUrl('http://example.com/resource?from=uri');

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage("Unsupported HTTP method 'TRACE'.");

        $this->requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_mapsPatchMethod(): void
    {
        $this->setRequestGlobals(method: 'PATCH');
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame(HttpMethod::PATCH, $request->method);
    }

    public function testBuildRequestFromGlobals_mapsHeadMethod(): void
    {
        $this->setRequestGlobals(method: 'HEAD');
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame(HttpMethod::HEAD, $request->method);
    }

    public function testBuildRequestFromGlobals_ignoresPostInputForJsonContentType(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: ['form' => 'data'],
            headers: [HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value],
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        // No JSON body is available, so downstream validation must receive null instead of form input
        self::assertNull($request->postParams);
    }

    public function testBuildRequestFromGlobals_decodesJsonObjectBody(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value . '; charset=UTF-8'],
        );
        $this->requestFactory->setBodyReader(
            static fn(string $stream): string => '{"name":"Ada","count":3}',
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame(['name' => 'Ada', 'count' => 3], $request->postParams);
    }

    public function testBuildRequestFromGlobals_decodesJsonNulEscapeAsANulByte(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value],
        );
        $this->requestFactory->setBodyReader(
            static fn(string $stream): string => '{"password":"abcdefghi\\u0000"}',
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame(['password' => "abcdefghi\0"], $request->postParams);
    }

    public static function invalidJsonBodyProvider(): array
    {
        return [
            'malformed JSON' => ['{malformed'],
            'string scalar' => ['"scalar"'],
            'integer scalar' => ['42'],
            'boolean scalar' => ['true'],
            'null scalar' => ['null'],
        ];
    }

    #[DataProvider('invalidJsonBodyProvider')]
    public function testBuildRequestFromGlobals_returnsNullForMalformedOrNonArrayJson(string $body): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value],
        );
        $this->requestFactory->setBodyReader(static fn(string $stream): string => $body);
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertNull($request->postParams);
    }

    public function testBuildRequestFromGlobals_rejectsJsonBodyDeclaredOverTheLimitWithoutReadingIt(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [
                HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value,
                HttpHeader::CONTENT_LENGTH->value => (string)(JSON_REQUEST_MAX_BYTES + 1),
            ],
        );
        $this->requestFactory->setBodyReader(
            static function (string $stream, int $maxBytes): string {
                self::fail('An oversized declared JSON body must be rejected before reading.');
            },
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $this->expectException(PayloadTooLargeException::class);

        $this->requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_usesServerContentLengthForTheJsonLimit(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value],
            extraServer: ['CONTENT_LENGTH' => (string)(JSON_REQUEST_MAX_BYTES + 1)],
        );
        $this->requestFactory->setBodyReader(
            static function (string $stream, int $maxBytes): string {
                self::fail('An oversized declared JSON body must be rejected before reading.');
            },
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $this->expectException(PayloadTooLargeException::class);

        $this->requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_rejectsChunkedJsonBodyThatExceedsTheLimitWhileReading(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [
                HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value,
                'Transfer-Encoding' => 'chunked',
            ],
        );
        $this->requestFactory->setBodyReader(
            static function (string $stream, int $maxBytes): string {
                self::assertSame('php://input', $stream);
                self::assertSame(JSON_REQUEST_MAX_BYTES + 1, $maxBytes);
                return str_repeat('a', $maxBytes);
            },
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $this->expectException(PayloadTooLargeException::class);

        $this->requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_boundsTheReadWhenContentLengthUnderstatesTheBody(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [
                HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value,
                HttpHeader::CONTENT_LENGTH->value => '16',
            ],
        );
        $this->requestFactory->setBodyReader(
            static fn(string $stream, int $maxBytes): string => str_repeat('a', $maxBytes),
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $this->expectException(PayloadTooLargeException::class);

        $this->requestFactory->buildRequestFromGlobals();
    }

    public function testBuildRequestFromGlobals_acceptsJsonBodyAtTheLimit(): void
    {
        $padding = str_repeat('a', JSON_REQUEST_MAX_BYTES - strlen('{"pad":""}'));
        $body = '{"pad":"' . $padding . '"}';
        self::assertSame(JSON_REQUEST_MAX_BYTES, strlen($body));
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [
                HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value,
                HttpHeader::CONTENT_LENGTH->value => (string)strlen($body),
            ],
        );
        $this->requestFactory->setBodyReader(
            static fn(string $stream, int $maxBytes): string => $body,
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame(['pad' => $padding], $request->postParams);
    }

    public function testBuildRequestFromGlobals_acceptsJsonBodyBelowTheLimitWithoutContentLength(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [
                HttpHeader::CONTENT_TYPE->value => HttpContentType::JSON->value,
                'Transfer-Encoding' => 'chunked',
            ],
        );
        $this->requestFactory->setBodyReader(
            static fn(string $stream, int $maxBytes): string => '{"name":"Ada"}',
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame(['name' => 'Ada'], $request->postParams);
        self::assertTrue($request->bodyPresent);
    }

    public function testBuildRequestFromGlobals_doesNotApplyTheJsonLimitToMultipartUploads(): void
    {
        $postParams = ['caption' => 'a large multipart upload'];
        $files = [
            'image' => [
                'name' => 'large.png',
                'type' => 'image/png',
                'tmp_name' => '/tmp/large.png',
                'error' => UPLOAD_ERR_OK,
                'size' => 50 * 1024 * 1024,
            ],
        ];
        $this->setRequestGlobals(
            method: 'POST',
            postParams: $postParams,
            headers: [
                HttpHeader::CONTENT_TYPE->value => HttpContentType::MULTIPART_FORM_DATA->value . '; boundary=test',
                HttpHeader::CONTENT_LENGTH->value => (string)(JSON_REQUEST_MAX_BYTES * 2),
            ],
            files: $files,
        );
        $this->requestFactory->setBodyReader(
            static function (string $stream, int $maxBytes): string {
                self::fail('Multipart bodies must not be read as JSON.');
            },
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($postParams, $request->postParams);
        self::assertSame($files, $request->files);
        self::assertTrue($request->bodyPresent);
    }

    public function testBuildRequestFromGlobals_keepsPostSuperGlobalForFormContentType(): void
    {
        $postParams = ['loginName' => 'admin', 'password' => 'hunter2'];
        $this->setRequestGlobals(
            method: 'POST',
            postParams: $postParams,
            headers: [HttpHeader::CONTENT_TYPE->value => HttpContentType::FORM_URL_ENCODED->value],
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame($postParams, $request->postParams);
        self::assertSame(HttpContentType::FORM_URL_ENCODED->value, $request->contentType);
        self::assertTrue($request->bodyPresent);
    }

    public function testBuildRequestFromGlobals_recordsTextPlainBodyWithoutParsingItAsFormData(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: ['name' => 'form-fallback'],
            headers: [HttpHeader::CONTENT_TYPE->value => 'text/plain'],
        );
        $this->requestFactory->setBodyReader(
            static fn(string $stream): string => '{"name":"json-body"}',
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame('text/plain', $request->contentType);
        self::assertTrue($request->bodyPresent);
        self::assertFalse($request->isJsonContentType());
        self::assertSame(['name' => 'form-fallback'], $request->postParams);
    }

    public function testBuildRequestFromGlobals_treatsEmptyBodyAsAbsent(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [
                HttpHeader::CONTENT_TYPE->value => 'text/plain',
                'Content-Length' => '0',
            ],
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertFalse($request->bodyPresent);
        self::assertNull($request->postParams);
    }

    public function testBuildRequestFromGlobals_acceptsVendorJsonMediaType(): void
    {
        $this->setRequestGlobals(
            method: 'POST',
            postParams: [],
            headers: [HttpHeader::CONTENT_TYPE->value => 'application/ld+json; charset=UTF-8'],
        );
        $this->requestFactory->setBodyReader(
            static fn(string $stream): string => '{"name":"Ada"}',
        );
        $this->expectUrl('http://example.com/resource?from=uri');

        $request = $this->requestFactory->buildRequestFromGlobals();

        self::assertSame(['name' => 'Ada'], $request->postParams);
        self::assertTrue($request->isJsonContentType());
    }

    /**
     * @param array<string, mixed> $getParams
     * @param array<string, mixed> $postParams
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $files
     * @param array<string, mixed> $extraServer
     */
    private function setRequestGlobals(
        ?string $https = null,
        string  $method = 'GET',
        array   $getParams = [],
        array   $postParams = [],
        array   $headers = ['X-Test-Header' => 'test-value'],
        array   $files = [],
        ?string $clientAddress = null,
        string  $host = 'example.com',
        string  $uri = '/resource?from=uri',
        array   $extraServer = [],
    ): void
    {
        $server = [
            'HTTP_HOST' => $host,
            'REQUEST_URI' => $uri,
            'REQUEST_METHOD' => $method,
        ];
        if ($https !== null) {
            $server['HTTPS'] = $https;
        }
        if ($clientAddress !== null) {
            $server['REMOTE_ADDR'] = $clientAddress;
        }
        $server = [...$server, ...$extraServer];
        $this->requestInput->replace(
            server: $server,
            cookies: $this->requestInput->getCookies(),
            queryParameters: $getParams,
            postParameters: $postParams,
            files: $files,
        );
        $this->headers = $headers;
    }

    private function expectUrl(string $urlString): Url
    {
        $url = new Url(
            protocol: 'https',
            host: 'example.com',
            path: '/resource',
            query: 'from=uri',
        );
        $this->urlFactory
            ->expects(self::once())
            ->method('createUrlFromUrlString')
            ->with($urlString)
            ->willReturn($url)
            ->seal();
        return $url;
    }
}
