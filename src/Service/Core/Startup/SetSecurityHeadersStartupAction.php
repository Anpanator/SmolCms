<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\Startup;

use Closure;

readonly class SetSecurityHeadersStartupAction implements StartupAction
{
    private const string CONTENT_SECURITY_POLICY = "Content-Security-Policy: default-src 'self'; "
        . "img-src 'self' data:; object-src 'none'; base-uri 'none'; "
        . "frame-ancestors 'none'; form-action 'self'";
    private const string STRICT_TRANSPORT_SECURITY = 'Strict-Transport-Security: max-age=31536000';
    private const array STATIC_HEADERS = [
        self::CONTENT_SECURITY_POLICY,
        'X-Content-Type-Options: nosniff',
        'Referrer-Policy: same-origin',
        'X-Frame-Options: DENY',
    ];

    public function __construct(
        private ?Closure $headerEmitter = null,
    )
    {
    }

    public function runAction(): void
    {
        $headers = self::STATIC_HEADERS;
        if ($this->isHttpsRequest()) {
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

    protected function isHttpsRequest(): bool
    {
        $https = $_SERVER['HTTPS'] ?? null;
        if (is_string($https) && in_array(strtolower($https), ['on', '1', 'true'], true)) {
            return true;
        }

        $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
        if (is_string($forwardedProto)) {
            if (strtolower(trim(explode(',', $forwardedProto)[0])) === 'https') {
                return true;
            }
        }

        return ($_SERVER['SERVER_PORT'] ?? null) === '443';
    }
}
