<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\Startup;

use Closure;
use SmolCms\Service\Core\RequestSchemeResolver;

/**
 * Emits the security headers for responses PHP delivers itself.
 *
 * The shipped nginx configuration sends the same headers from
 * docker/nginx-security-headers.conf for responses that never reach PHP and
 * hides these upstream copies, so every delivery path carries exactly one
 * instance. Keep both lists identical; SecurityHeaderParityTest compares them.
 */
readonly class SetSecurityHeadersStartupAction implements StartupAction
{
    private const string CONTENT_SECURITY_POLICY = "Content-Security-Policy: default-src 'self'; "
        . "base-uri 'none'; form-action 'self'; frame-ancestors 'none'; "
        . "img-src 'self' data:; object-src 'none'; script-src 'self'; "
        . "style-src 'self'; connect-src 'self'";
    private const string STRICT_TRANSPORT_SECURITY = 'Strict-Transport-Security: max-age=31536000';
    private const array STATIC_HEADERS = [
        'Cross-Origin-Resource-Policy: same-site',
        self::CONTENT_SECURITY_POLICY,
        'X-Content-Type-Options: nosniff',
        'Referrer-Policy: same-origin',
        'X-Frame-Options: DENY',
    ];

    public function __construct(
        private ?Closure $headerEmitter = null,
        private ?RequestSchemeResolver $schemeResolver = null,
    )
    {
    }

    public function runAction(): void
    {
        $headers = self::STATIC_HEADERS;
        if (($this->schemeResolver ?? new RequestSchemeResolver())->isHttps()) {
            $headers[] = self::STRICT_TRANSPORT_SECURITY;
        }

        foreach ($headers as $header) {
            $this->emitHeader($header);
        }
    }

    private function emitHeader(string $header): void
    {
        if ($this->headerEmitter !== null) {
            ($this->headerEmitter)($header);
            return;
        }

        if (!headers_sent()) {
            header($header);
        }
    }
}
