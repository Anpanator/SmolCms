<?php

declare(strict_types=1);

namespace SmolCms\Service\Factory;


use Closure;
use JsonException;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\Request;
use SmolCms\Exception\BadRequestException;
use ValueError;

class RequestFactory
{
    private Closure $bodyReader;


    /**
     * RequestFactory constructor.
     */
    public function __construct(
        private UrlFactory $urlFactory
    )
    {
        $this->bodyReader = static fn(string $stream): string|false => file_get_contents($stream);
    }

    /** Injects a body reader, primarily for request-body parsing tests. */
    public function setBodyReader(Closure $bodyReader): void
    {
        $this->bodyReader = $bodyReader;
    }

    public function buildRequestFromGlobals(): Request
    {
        $isHttps = ($_SERVER['HTTPS'] ?? '') === 'on';
        $urlString = $this->getRequestUrl($_SERVER['HTTP_HOST'] ?? '', $_SERVER['REQUEST_URI'] ?? '', $isHttps);
        $url = $this->urlFactory->createUrlFromUrlString($urlString);
        $headers = getallheaders() ?: null;
        $contentType = $this->getHeaderValue($headers, HttpHeader::CONTENT_TYPE->value);
        $isJsonContentType = $this->isJsonContentType($contentType);
        $rawBody = null;
        $postParams = $isJsonContentType
            ? $this->decodeJsonBody($rawBody)
            : ($_POST ?: null);
        $files = $_FILES ?: null;
        $clientAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        return new Request(
            url: $url,
            method: $this->resolveMethod($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            headers: $headers,
            postParams: $postParams,
            getParams: $_GET ?: null,
            files: $files,
            contentType: $contentType,
            bodyPresent: $this->hasRequestBody($headers, $postParams, $files)
                || ($rawBody !== null && $rawBody !== ''),
            clientAddress: is_string($clientAddress) && $clientAddress !== '' ? $clientAddress : null,
        );
    }


    /**
     * @param string $host
     * @param string $uri
     * @param bool $isHttps
     * @return string
     */
    private function getRequestUrl(string $host, string $uri, bool $isHttps): string
    {
        return ($isHttps ? "https" : "http") . "://$host$uri";
    }

    private function resolveMethod(string $method): HttpMethod
    {
        try {
            return HttpMethod::from($method);
        } catch (ValueError $e) {
            throw new BadRequestException("Unsupported HTTP method '$method'.", 0, $e);
        }
    }

    /**
     * Decodes the JSON request body. Unusable JSON bodies (invalid JSON,
     * non-array results) yield null, so downstream validation produces 400.
     *
     * @param string|null $rawBody Receives the raw body so the caller can detect
     *                             a present body even when it is malformed.
     * @return array<string, mixed>|null
     */
    private function decodeJsonBody(?string &$rawBody): ?array
    {
        $requestBody = ($this->bodyReader)('php://input');
        if ($requestBody === false) {
            return null;
        }
        $rawBody = $requestBody;
        try {
            $decoded = json_decode($requestBody, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * A body is present when the transport declares one or parsed form/upload
     * data exists. Empty bodies must remain valid for every route.
     *
     * @param array<string, mixed>|null $postParams
     * @param array<string, mixed>|null $files
     */
    private function hasRequestBody(?array $headers, ?array $postParams, ?array $files): bool
    {
        $contentLength = $this->getHeaderValue($headers, 'Content-Length')
            ?? (isset($_SERVER['CONTENT_LENGTH']) ? (string)$_SERVER['CONTENT_LENGTH'] : null);
        if ($contentLength !== null && ctype_digit(trim($contentLength)) && (int)trim($contentLength) > 0) {
            return true;
        }

        if ($this->getHeaderValue($headers, 'Transfer-Encoding') !== null) {
            return true;
        }

        return ($postParams !== null && $postParams !== [])
            || ($files !== null && $files !== []);
    }

    /** @param array<string, mixed>|null $headers */
    private function getHeaderValue(?array $headers, string $headerName): ?string
    {
        foreach ($headers ?? [] as $name => $value) {
            if (is_string($name) && strcasecmp($name, $headerName) === 0 && is_string($value)) {
                return $value;
            }
        }
        return null;
    }

    private function isJsonContentType(?string $contentType): bool
    {
        if ($contentType === null) {
            return false;
        }
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
        return $mediaType === HttpContentType::JSON->value || str_ends_with($mediaType, '+json');
    }
}
