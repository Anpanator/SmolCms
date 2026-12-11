<?php

declare(strict_types=1);

namespace SmolCms\Service\Factory;


use Closure;
use JsonException;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\Request;
use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\PayloadTooLargeException;
use SmolCms\Service\Core\ClientAddressResolver;
use SmolCms\Service\Core\RequestSchemeResolver;
use ValueError;

class RequestFactory
{
    /** @var Closure(string, int): (string|false) */
    private Closure $bodyReader;

    /** @var Closure(): array<string, mixed> */
    private Closure $headerReader;

    /** @var list<string> */
    private array $allowedHosts;

    private int $jsonRequestMaxBytes;

    private RequestSchemeResolver $schemeResolver;

    private ClientAddressResolver $clientAddressResolver;


    /**
     * RequestFactory constructor.
     */
    public function __construct(
        private UrlFactory $urlFactory,
        ?RequestSchemeResolver $schemeResolver = null,
    )
    {
        $this->schemeResolver = $schemeResolver ?? new RequestSchemeResolver();
        $configuredTrustedProxies = defined('TRUSTED_PROXIES') ? constant('TRUSTED_PROXIES') : [];
        $this->clientAddressResolver = new ClientAddressResolver(
            is_array($configuredTrustedProxies) || is_string($configuredTrustedProxies)
                ? $configuredTrustedProxies
                : [],
        );
        // php://input is a request stream, not a filesystem path, so the file
        // access whitelist does not apply here.
        $this->bodyReader = static fn(string $stream, int $length): string|false =>
            file_get_contents($stream, length: $length);
        $this->headerReader = static fn(): array =>
            function_exists('getallheaders') ? (getallheaders() ?: []) : [];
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
     * Injects the incoming-header source. Production reads getallheaders();
     * tests supply their headers directly instead of defining a namespaced
     * function shim that would leak into the rest of the test run.
     *
     * @param Closure(): array<string, mixed> $headerReader
     */
    public function setHeaderReader(Closure $headerReader): void
    {
        $this->headerReader = $headerReader;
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

    /**
     * Overrides the configured trusted proxies, primarily for tests that must
     * exercise forwarded-address handling without redefining the configuration
     * constant. Entries are IP addresses or CIDR ranges, comma-separated when
     * passed as a string.
     *
     * @param list<string>|string $trustedProxies
     */
    public function setTrustedProxies(array|string $trustedProxies): void
    {
        $this->clientAddressResolver = new ClientAddressResolver($trustedProxies);
    }

    public function buildRequestFromGlobals(): Request
    {
        $scheme = $this->schemeResolver->getScheme();
        $isHttps = $scheme === 'https';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $this->validateHostHeader($host, $isHttps);
        $urlString = $this->getRequestUrl($host, $_SERVER['REQUEST_URI'] ?? '', $scheme);
        $url = $this->urlFactory->createUrlFromUrlString($urlString);
        $headers = ($this->headerReader)() ?: null;
        $contentType = Request::findHeader($headers ?? [], HttpHeader::CONTENT_TYPE->value);
        $isJsonContentType = Request::isJsonMediaType($contentType);
        $rawBody = null;
        $postParams = $isJsonContentType
            ? $this->decodeJsonBody($headers, $rawBody)
            : ($_POST ?: null);
        $files = $_FILES ?: null;
        $remoteAddress = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
            ? $_SERVER['REMOTE_ADDR']
            : null;
        $forwardedFor = Request::findHeader($headers ?? [], 'X-Forwarded-For');
        if ($forwardedFor === null && isset($_SERVER['HTTP_X_FORWARDED_FOR'])
            && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $forwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'];
        }
        $clientAddress = $this->clientAddressResolver->resolve($remoteAddress, $forwardedFor);
        return new Request(
            url: $url,
            method: $this->resolveMethod($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            headers: $headers ?? [],
            postParams: $postParams,
            getParams: $_GET ?: null,
            files: $files,
            contentType: $contentType,
            bodyPresent: $this->hasRequestBody($headers, $postParams, $files)
                || ($rawBody !== null && $rawBody !== ''),
            clientAddress: $clientAddress,
        );
    }


    private function getRequestUrl(string $host, string $uri, string $scheme): string
    {
        return "$scheme://$host$uri";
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

        if (Request::findHeader($headers ?? [], 'Transfer-Encoding') !== null) {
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
            Request::findHeader($headers ?? [], HttpHeader::CONTENT_LENGTH->value),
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
}
