<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Startup;

use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\Service\Core\Startup\SetSecurityHeadersStartupAction;
use SmolCms\Service\Core\TrustedProxyMatcher;
use SmolCms\TestUtils\SimpleTestCase;

class SetSecurityHeadersStartupActionTest extends SimpleTestCase
{
    /** @var array<string, mixed> */
    private array $originalServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalServer = $_SERVER;
        unset(
            $_SERVER['HTTPS'],
            $_SERVER['HTTP_X_FORWARDED_PROTO'],
            $_SERVER['REMOTE_ADDR'],
            $_SERVER['SERVER_PORT'],
        );
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        parent::tearDown();
    }

    public function testRunAction_EmitsTheStaticSecurityHeaders(): void
    {
        $emittedHeaders = [];
        $action = new SetSecurityHeadersStartupAction(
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
        $resolver = $this->trustingProxyResolver();

        self::assertContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PROTO' => 'http, https',
            ], $resolver),
        );

        self::assertNotContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PROTO' => 'https, http',
            ], $resolver),
            'the left-most value is client-controlled',
        );
    }

    public function testRunAction_FallsBackToTheActualSchemeForMalformedForwardedValues(): void
    {
        $resolver = $this->trustingProxyResolver();

        self::assertNotContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PROTO' => 'ftp',
            ], $resolver),
        );

        self::assertContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer([
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PROTO' => 'ftp',
                'HTTPS' => 'on',
            ], $resolver),
        );
    }

    /**
     * @param array<string, string> $serverValues
     * @return list<string>
     */
    private function emitHeadersForServer(
        array $serverValues,
        ?RequestSchemeResolver $schemeResolver = null,
    ): array {
        $_SERVER = [...$this->originalServer, ...$serverValues];
        unset(
            $_SERVER['HTTPS'],
            $_SERVER['HTTP_X_FORWARDED_PROTO'],
            $_SERVER['REMOTE_ADDR'],
            $_SERVER['SERVER_PORT'],
        );
        $_SERVER = [...$_SERVER, ...$serverValues];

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

    private function trustingProxyResolver(): RequestSchemeResolver
    {
        return new RequestSchemeResolver(new TrustedProxyMatcher(['10.0.0.1']));
    }
}
