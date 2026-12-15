<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;


use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;

readonly class Request
{

    public function __construct(
        public Url        $url,
        public HttpMethod $method,
        public array      $headers = [],
        public ?array     $postParams = null,
        public ?array     $getParams = null,
        public ?array $files = null,
        public ?string $contentType = null,
        public bool $bodyPresent = false,
        public ?string $clientAddress = null,
    )
    {
    }

    /**
     * Returns a header value regardless of the header name's casing.
     */
    public function getHeader(string $headerName): ?string
    {
        return self::findHeader($this->headers, $headerName);
    }

    /**
     * Header lookup for raw header arrays, used by RequestFactory before the
     * Request exists. Non-string names and values are ignored.
     *
     * @param array<array-key, mixed> $headers
     */
    public static function findHeader(array $headers, string $headerName): ?string
    {
        foreach ($headers as $name => $value) {
            if (is_string($name) && strcasecmp($name, $headerName) === 0 && is_string($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Returns the request's media type, preferring the value recorded by
     * RequestFactory and falling back to the raw header for synthesized requests.
     */
    public function getContentType(): ?string
    {
        if ($this->contentType !== null && trim($this->contentType) !== '') {
            return $this->contentType;
        }

        return $this->getHeader(HttpHeader::CONTENT_TYPE->value);
    }

    public function isJsonContentType(): bool
    {
        return self::isJsonMediaType($this->getContentType());
    }

    /**
     * Whether a Content-Type value declares JSON, including vendor types such as
     * application/ld+json. Parameters such as the charset are ignored.
     */
    public static function isJsonMediaType(?string $contentType): bool
    {
        if ($contentType === null) {
            return false;
        }

        $mediaType = explode(';', $contentType, 2)[0]
            |> trim(...)
            |> strtolower(...);
        return $mediaType === HttpContentType::JSON->value || str_ends_with($mediaType, '+json');
    }
}
