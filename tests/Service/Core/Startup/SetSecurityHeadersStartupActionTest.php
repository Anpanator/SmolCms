<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Startup;

use SmolCms\Service\Core\Startup\SetSecurityHeadersStartupAction;
use SmolCms\TestUtils\SimpleTestCase;

class SetSecurityHeadersStartupActionTest extends SimpleTestCase
{
    /** @var array<string, mixed> */
    private array $originalServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalServer = $_SERVER;
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['SERVER_PORT']);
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
            static function (string $header) use (&$emittedHeaders): void {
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
            $this->emitHeadersForServer(['HTTP_X_FORWARDED_PROTO' => 'https']),
        );

        self::assertContains(
            'Strict-Transport-Security: max-age=31536000',
            $this->emitHeadersForServer(['SERVER_PORT' => '443']),
        );
    }

    /**
     * @param array<string, string> $serverValues
     * @return list<string>
     */
    private function emitHeadersForServer(array $serverValues): array
    {
        $_SERVER = [...$this->originalServer, ...$serverValues];
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['SERVER_PORT']);
        $_SERVER = [...$_SERVER, ...$serverValues];

        $emittedHeaders = [];
        $action = new SetSecurityHeadersStartupAction(
            static function (string $header) use (&$emittedHeaders): void {
                $emittedHeaders[] = $header;
            },
        );
        $action->runAction();

        return $emittedHeaders;
    }
}
