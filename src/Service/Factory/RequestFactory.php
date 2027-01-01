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
use SmolCms\Service\Core\AllowedHosts;
use SmolCms\Service\Core\ClientAddressResolver;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\Service\Core\TrustedProxyMatcher;
use ValueError;

class RequestFactory
{
    /** @var Closure(string, int): (string|false) */
    private Closure $bodyReader;

    /** @var Closure(): array<string, mixed> */
    private Closure $headerReader;

    private AllowedHosts $allowedHosts;

    private int $jsonRequestMaxBytes;

    private RequestSchemeResolver $schemeResolver;

    private ClientAddressResolver $clientAddressResolver;

    private RequestInput $requestInput;


    /**
     * RequestFactory constructor. The container injects the shared scheme
     * resolver, trusted-proxy matcher, request input snapshot, and parsed host
     * allowlist; direct constructions fall back to the configured constants.
     */
    public function __construct(
        private UrlFactory $urlFactory,
        ?RequestSchemeResolver $schemeResolver = null,
        ?AllowedHosts $allowedHosts = null,
        ?TrustedProxyMatcher $trustedProxyMatcher = null,
        ?RequestInput $requestInput = null,
    )
    {
        $this->requestInput = $requestInput ?? new RequestInput();
        $trustedProxyMatcher ??= new TrustedProxyMatcher(
            defined('TRUSTED_PROXIES') ? constant('TRUSTED_PROXIES') : [],
        );
        $this->schemeResolver = $schemeResolver
            ?? new RequestSchemeResolver($trustedProxyMatcher, $this->requestInput);
        $this->clientAddressResolver = new ClientAddressResolver($trustedProxyMatcher);
        // php://input is a request stream, not a filesystem path, so the file
        // access whitelist does not apply here.
        $this->bodyReader = static fn(string $stream, int $length): string|false =>
            file_get_contents($stream, length: $length);
        $this->headerReader = static fn(): array =>
            function_exists('getallheaders') ? (getallheaders() ?: []) : [];
        $this->allowedHosts = $allowedHosts ?? new AllowedHosts(
            defined('ALLOWED_HOSTS') ? constant('ALLOWED_HOSTS') : null,
        );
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
     * Overrides the configured host allowlist, primarily for tests that must
     * exercise forwarded-address handling without redefining the configuration
     * constant. The list must not be empty: an empty allowlist is a startup
     * error, not a way to disable Host validation.
     *
     * @param list<string> $allowedHosts
     */
    public function setAllowedHosts(array $allowedHosts): void
    {
        $this->allowedHosts = new AllowedHosts($allowedHosts);
    }

    /**
     * Overrides the configured trusted proxies, primarily for tests that must
     * exercise forwarded-address and forwarded-scheme handling without
     * redefining the configuration constant. Entries are IP addresses or CIDR
     * ranges, comma-separated when passed as a string. The same matcher feeds
     * both the client-address and scheme resolvers.
     *
     * @param list<string>|string $trustedProxies
     */
    public function setTrustedProxies(array|string $trustedProxies): void
    {
        $trustedProxyMatcher = new TrustedProxyMatcher($trustedProxies);
        $this->clientAddressResolver = new ClientAddressResolver($trustedProxyMatcher);
        $this->schemeResolver = new RequestSchemeResolver($trustedProxyMatcher, $this->requestInput);
    }

    public function buildRequestFromGlobals(): Request
    {
        $server = $this->requestInput->getServer();
        $scheme = $this->schemeResolver->getScheme($server);
        $isHttps = $scheme === 'https';
        $host = $server['HTTP_HOST'] ?? '';
        $this->validateHostHeader($host, $isHttps);
        $urlString = $this->getRequestUrl($host, $server['REQUEST_URI'] ?? '', $scheme);
        $url = $this->urlFactory->createUrlFromUrlString($urlString);
        $headers = ($this->headerReader)() ?: null;
        $contentType = Request::findHeader($headers ?? [], HttpHeader::CONTENT_TYPE->value);
        $isJsonContentType = Request::isJsonMediaType($contentType);
        $rawBody = null;
        $postParams = $isJsonContentType
            ? $this->decodeJsonBody($headers, $rawBody)
            : ($this->requestInput->getPostParameters() ?: null);
        $files = $this->requestInput->getFiles() ?: null;
        $remoteAddress = isset($server['REMOTE_ADDR']) && is_string($server['REMOTE_ADDR'])
            ? $server['REMOTE_ADDR']
            : null;
        $forwardedFor = Request::findHeader($headers ?? [], 'X-Forwarded-For');
        if ($forwardedFor === null && isset($server['HTTP_X_FORWARDED_FOR'])
            && is_string($server['HTTP_X_FORWARDED_FOR'])) {
            $forwardedFor = $server['HTTP_X_FORWARDED_FOR'];
        }
        $clientAddress = $this->clientAddressResolver->resolve($remoteAddress, $forwardedFor);
        return new Request(
            url: $url,
            method: $this->resolveMethod($server['REQUEST_METHOD'] ?? 'GET'),
            headers: $headers ?? [],
            postParams: $postParams,
            getParams: $this->requestInput->getQueryParameters() ?: null,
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
        $requestHost = AllowedHosts::parseHostValue($host, $isHttps);
        if ($requestHost === null) {
            throw new BadRequestException('Invalid Host header.');
        }

        if (!$this->allowedHosts->allows($requestHost)) {
            throw new BadRequestException('Host is not allowed.');
        }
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
        $server = $this->requestInput->getServer();
        $candidates = [
            Request::findHeader($headers ?? [], HttpHeader::CONTENT_LENGTH->value),
            isset($server['CONTENT_LENGTH']) ? (string)$server['CONTENT_LENGTH'] : null,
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
