<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\Request;
use SmolCms\TestUtils\SimpleTestCase;

class RequestTest extends SimpleTestCase
{
    public function testGetHeaderMatchesTheNameCaseInsensitively(): void
    {
        $request = $this->createRequest(['authorization' => 'Bearer token']);

        self::assertSame('Bearer token', $request->getHeader(HttpHeader::AUTHORIZATION->value));
        self::assertSame('Bearer token', $request->getHeader('authorization'));
        self::assertNull($request->getHeader(HttpHeader::CONTENT_TYPE->value));
    }

    public function testGetHeaderIgnoresNonStringNamesAndValues(): void
    {
        $request = $this->createRequest([
            0 => 'numeric name',
            HttpHeader::CONTENT_TYPE->value => ['not-a-string'],
        ]);

        self::assertNull($request->getHeader('0'));
        self::assertNull($request->getHeader(HttpHeader::CONTENT_TYPE->value));
    }

    public function testFindHeaderWorksOnRawHeaderArrays(): void
    {
        $headers = ['CONTENT-TYPE' => 'application/json', 'Content-Length' => '0'];

        self::assertSame(
            'application/json',
            Request::findHeader($headers, HttpHeader::CONTENT_TYPE->value),
        );
        self::assertSame('0', Request::findHeader($headers, 'content-length'));
        self::assertNull(Request::findHeader($headers, 'transfer-encoding'));
    }

    public function testGetContentTypePrefersTheRecordedValueAndFallsBackToTheHeader(): void
    {
        $recorded = $this->createRequest(
            [HttpHeader::CONTENT_TYPE->value => 'text/plain'],
            contentType: 'application/json',
        );
        $headerOnly = $this->createRequest([HttpHeader::CONTENT_TYPE->value => 'text/plain']);
        $blank = $this->createRequest(
            [HttpHeader::CONTENT_TYPE->value => 'text/plain'],
            contentType: '   ',
        );

        self::assertSame('application/json', $recorded->getContentType());
        self::assertSame('text/plain', $headerOnly->getContentType());
        self::assertSame('text/plain', $blank->getContentType());
        self::assertNull($this->createRequest([])->getContentType());
    }

    public function testIsJsonContentTypeAcceptsJsonAndVendorJsonMediaTypes(): void
    {
        foreach (['application/json', 'APPLICATION/JSON; charset=UTF-8', 'application/ld+json'] as $contentType) {
            self::assertTrue(
                $this->createRequest([], contentType: $contentType)->isJsonContentType(),
                "Expected $contentType to be JSON.",
            );
        }

        foreach ([null, '', '   ', 'text/plain', 'application/jsonp'] as $contentType) {
            self::assertFalse(
                $this->createRequest([], contentType: $contentType)->isJsonContentType(),
                'Expected a non-JSON content type.',
            );
        }
    }

    public function testIsJsonMediaTypeHandlesRawValues(): void
    {
        self::assertTrue(Request::isJsonMediaType('application/json'));
        self::assertTrue(Request::isJsonMediaType('application/problem+json; charset=UTF-8'));
        self::assertFalse(Request::isJsonMediaType(null));
        self::assertFalse(Request::isJsonMediaType('text/plain'));
    }

    /** @param array<array-key, mixed> $headers */
    private function createRequest(array $headers, ?string $contentType = null): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/'),
            method: HttpMethod::GET,
            headers: $headers,
            contentType: $contentType,
        );
    }
}
