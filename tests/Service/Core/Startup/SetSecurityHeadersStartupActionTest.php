<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Startup;

use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\Service\Core\Startup\SetSecurityHeadersStartupAction;
use SmolCms\Service\Core\TrustedProxyMatcher;
use SmolCms\TestUtils\SimpleTestCase;

class SetSecurityHeadersStartupActionTest extends SimpleTestCase
{
    public function testRunAction_EmitsTheStaticSecurityHeaders(): void
    {
        $emittedHeaders = [];
        $action = new SetSecurityHeadersStartupAction(
            schemeResolver: new RequestSchemeResolver(requestInput: new RequestInput(server: [])),
            headerEmitter: static function (string $header) use (&$emittedHeaders): void {
                $emittedHeaders[] = $header;
            },
        );

        ob_start();
        $action->runAction();
        $output = ob_get_clean();

        self::assertSame([
            'Cross-Origin-Resource-Policy: same-site',
            "Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; "
            . "img-src 'self' data:; object-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'",
            'X-Content-Type-Options: nosniff',
            'Referrer-Policy: same-origin',
            'X-Frame-Options: DENY',
        ], $emittedHeaders);
        self::assertSame('', $output);
    }

    public function testRunAction_AddsHstsOnlyForHttpsRequests(): void
    {
        self::assertNotContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([]),
        );

        self::assertContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer(['HTTPS' => 'on']),
        );

        self::assertContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer(['SERVER_PORT' => '443']),
        );
    }

    public function testRunAction_IgnoresForwardedProtoFromAnUntrustedPeer(): void
    {
        self::assertNotContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '198.51.100.10',
                'HTTP_X_FORWARDED_PROTO' => 'https',
            ]),
        );

        self::assertContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '198.51.100.10',
                'HTTP_X_FORWARDED_PROTO' => 'http',
                'HTTPS' => 'on',
            ]),
            'the actual scheme must win when the forwarded value is untrusted',
        );
    }

    public function testRunAction_HonoursTheRightmostForwardedProtoFromATrustedProxy(): void
    {
        self::assertContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PROTO' => 'http, https',
            ], ['10.0.0.1']),
        );

        self::assertNotContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PROTO' => 'https, http',
            ], ['10.0.0.1']),
            'the left-most value is client-controlled',
        );
    }

    public function testRunAction_FallsBackToTheActualSchemeForMalformedForwardedValues(): void
    {
        self::assertNotContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PROTO' => 'ftp',
            ], ['10.0.0.1']),
        );

        self::assertContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PROTO' => 'ftp',
                'HTTPS' => 'on',
            ], ['10.0.0.1']),
        );
    }

    /**
     * @param array<string, mixed> $serverValues
     * @param list<string> $trustedProxies
     * @return list<string>
     */
    private function emitHeadersForServer(
        array $serverValues,
        array $trustedProxies = [],
    ): array {
        $requestInput = new RequestInput(server: $serverValues);
        $schemeResolver = new RequestSchemeResolver(
            new TrustedProxyMatcher($trustedProxies),
            $requestInput,
        );
        $emittedHeaders = [];
        $action = new SetSecurityHeadersStartupAction(
            schemeResolver: $schemeResolver,
            headerEmitter: static function (string $header) use (&$emittedHeaders): void {
                $emittedHeaders[] = $header;
            },
        );
        $action->runAction();

        return $emittedHeaders;
    }
}
