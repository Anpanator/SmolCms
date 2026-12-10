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
use SmolCms\Exception\PayloadTooLargeException;
use ValueError;

class RequestFactory
{
    /** @var Closure(string, int): (string|false) */
    private Closure $bodyReader;

    /** @var list<string> */
    private array $allowedHosts;

    private int $jsonRequestMaxBytes;


    /**
     * RequestFactory constructor.
     */
    public function __construct(
        private UrlFactory $urlFactory
    )
    {
        $this->bodyReader = static fn(string $stream, int $length): string|false =>
            file_get_contents($stream, length: $length);
        $configuredHosts = defined('ALLOWED_HOSTS') ? constant('ALLOWED_HOSTS') : [];
        $this->allowedHosts = is_array($configuredHosts)
            ? array_values(array_filter($configuredHosts, 'is_string'))
            : [];
        $this->jsonRequestMaxBytes = JSON_REQUEST_MAX_BYTES;
    }

    /**
     * Injects a body reader, primarily for request-body parsing tests. The
     * reader receives the stream name and a byte limit.
     */
    public function setBodyReader(Closure $bodyReader): void
    {
        $this->bodyReader = $bodyReader;
    }

    /**
     * Overrides the configured host allowlist. An empty list disables Host
     * validation; this exists so tests can exercise the allowlist without
     * redefining the application constants.
     *
     * @param list<string> $allowedHosts
     */
    public function setAllowedHosts(array $allowedHosts): void
    {
        $this->allowedHosts = array_values(array_filter($allowedHosts, 'is_string'));
    }

    public function buildRequestFromGlobals(): Request
    {
        $isHttps = $this->isHttpsRequest();
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $this->validateHostHeader($host, $isHttps);
        $urlString = $this->getRequestUrl($host, $_SERVER['REQUEST_URI'] ?? '', $isHttps);
        $url = $this->urlFactory->createUrlFromUrlString($urlString);
        $headers = getallheaders() ?: null;
        $contentType = $this->getHeaderValue($headers, HttpHeader::CONTENT_TYPE->value);
        $isJsonContentType = $this->isJsonContentType($contentType);
        $rawBody = null;
        $postParams = $isJsonContentType
            ? $this->decodeJsonBody($headers, $rawBody)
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
     * Detects the original request scheme. TLS is normally terminated by a
     * reverse proxy, so a forwarded scheme wins over the plain HTTP hop to
     * PHP-FPM. The scheme is used to rebuild the request URL.
     */
    private function isHttpsRequest(): bool
    {
        $https = $_SERVER['HTTPS'] ?? null;
        if (is_string($https) && in_array(strtolower($https), ['on', '1', 'true'], true)) {
            return true;
        }

        $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
        if (is_string($forwardedProto)) {
            $scheme = strtolower(trim(explode(',', $forwardedProto)[0]));
            if ($scheme === 'https') {
                return true;
            }
        }

        return false;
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

    /**
     * Validates the client-supplied Host header against ALLOWED_HOSTS. The
     * allowlist accepts hostnames or IP addresses, optionally with an explicit
     * port; a bare host entry matches any port. The parsed request URL is then
     * built from the validated value. Same-origin decisions do not trust that
     * URL's host: CorsService uses Fetch Metadata or the configured
     * ALLOWED_ORIGINS instead.
     */
    private function validateHostHeader(string $host, bool $isHttps): void
    {
        if ($this->allowedHosts === []) {
            return;
        }

        $requestHost = $this->parseHostValue($host, $isHttps);
        if ($requestHost === null) {
            throw new BadRequestException('Invalid Host header.');
        }

        foreach ($this->allowedHosts as $allowedHost) {
            $parsedAllowedHost = $this->parseHostValue($allowedHost, $isHttps);
            if ($parsedAllowedHost === null || $parsedAllowedHost['host'] !== $requestHost['host']) {
                continue;
            }
            if ($parsedAllowedHost['explicitPort'] && $parsedAllowedHost['port'] !== $requestHost['port']) {
                continue;
            }
            return;
        }

        throw new BadRequestException('Host is not allowed.');
    }

    /**
     * @return array{host: string, port: int, explicitPort: bool}|null
     */
    private function parseHostValue(string $value, bool $isHttps): ?array
    {
        $value = trim($value);
        if ($value === '' || preg_match('/[\s\/\\\\@?#]/', $value) === 1) {
            return null;
        }

        try {
            $parts = parse_url(($isHttps ? 'https' : 'http') . '://' . $value);
        } catch (ValueError) {
            return null;
        }
        if ($parts === false
            || !isset($parts['host'])
            || $parts['host'] === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['path'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $hostForValidation = $host;
        if (str_starts_with($hostForValidation, '[') && str_ends_with($hostForValidation, ']')) {
            $hostForValidation = substr($hostForValidation, 1, -1);
        }
        $isValidHost = filter_var($hostForValidation, FILTER_VALIDATE_IP) !== false
            || filter_var($hostForValidation, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
        if (!$isValidHost) {
            return null;
        }

        $explicitPort = $parts['port'] ?? null;
        if ($explicitPort !== null && ($explicitPort < 1 || $explicitPort > 65535)) {
            return null;
        }
        return [
            'host' => $host,
            'port' => $explicitPort ?? ($isHttps ? 443 : 80),
            'explicitPort' => $explicitPort !== null,
        ];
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
     * Decodes the JSON request body. The declared length rejects an oversized
     * body before it is read; a body without a usable Content-Length (including
     * chunked requests) is bounded during the read. Exceeding the limit throws
     * PayloadTooLargeException (413) before JSON decoding.
     *
     * @param array<string, mixed>|null $headers
     * @param string|null $rawBody Receives the raw body so the caller can detect
     *                             a present body even when it is malformed.
     * @return array<string, mixed>|null
     */
    private function decodeJsonBody(?array $headers, ?string &$rawBody): ?array
    {
        $declaredLength = $this->getContentLength($headers);
        if ($declaredLength !== null && $declaredLength > $this->jsonRequestMaxBytes) {
            throw $this->createPayloadTooLargeException();
        }

        $requestBody = ($this->bodyReader)('php://input', $this->jsonRequestMaxBytes + 1);
        if ($requestBody === false) {
            return null;
        }
        if (strlen($requestBody) > $this->jsonRequestMaxBytes) {
            throw $this->createPayloadTooLargeException();
        }
        $rawBody = $requestBody;
        try {
            $decoded = json_decode($requestBody, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($decoded) ? $decoded : null;
    }

    private function createPayloadTooLargeException(): PayloadTooLargeException
    {
        return new PayloadTooLargeException(sprintf(
            'JSON request body exceeds the %d byte limit.',
            $this->jsonRequestMaxBytes,
        ));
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
        $contentLength = $this->getContentLength($headers);
        if ($contentLength !== null && $contentLength > 0) {
            return true;
        }

        if ($this->getHeaderValue($headers, 'Transfer-Encoding') !== null) {
            return true;
        }

        return ($postParams !== null && $postParams !== [])
            || ($files !== null && $files !== []);
    }

    /**
     * Returns the largest valid Content-Length declared by the header or the
     * FastCGI server variable, or null when neither is a non-negative decimal
     * integer.
     *
     * @param array<string, mixed>|null $headers
     */
    private function getContentLength(?array $headers): ?int
    {
        $candidates = [
            $this->getHeaderValue($headers, HttpHeader::CONTENT_LENGTH->value),
            isset($_SERVER['CONTENT_LENGTH']) ? (string)$_SERVER['CONTENT_LENGTH'] : null,
        ];
        $contentLength = null;
        foreach ($candidates as $candidate) {
            if ($candidate === null) {
                continue;
            }
            $candidate = trim($candidate);
            if (!ctype_digit($candidate)) {
                continue;
            }
            $contentLength = max($contentLength ?? 0, (int)$candidate);
        }
        return $contentLength;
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
