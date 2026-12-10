<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\TestUtils\SimpleTestCase;

class RequestSchemeResolverTest extends SimpleTestCase
{
    private RequestSchemeResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new RequestSchemeResolver();
    }

    public function testHttpsServerVariableEnablesHttps(): void
    {
        foreach (['on', 'ON', '1', 'true', 'TRUE'] as $value) {
            self::assertTrue($this->resolver->isHttps(['HTTPS' => $value]), "HTTPS=$value");
            self::assertSame('https', $this->resolver->getScheme(['HTTPS' => $value]), "HTTPS=$value");
        }

        foreach (['off', '0', 'false', ''] as $value) {
            self::assertFalse($this->resolver->isHttps(['HTTPS' => $value]), "HTTPS=$value");
            self::assertSame('http', $this->resolver->getScheme(['HTTPS' => $value]), "HTTPS=$value");
        }
    }

    public function testFirstForwardedProtoValueWins(): void
    {
        self::assertTrue($this->resolver->isHttps(['HTTP_X_FORWARDED_PROTO' => 'https']));
        self::assertTrue($this->resolver->isHttps(['HTTP_X_FORWARDED_PROTO' => ' HTTPS , http']));
        self::assertFalse($this->resolver->isHttps(['HTTP_X_FORWARDED_PROTO' => 'http, https']));
        self::assertFalse($this->resolver->isHttps(['HTTP_X_FORWARDED_PROTO' => 'httpsx']));
    }

    public function testServerPort443EnablesHttpsForDirectTlsRequests(): void
    {
        self::assertTrue($this->resolver->isHttps(['SERVER_PORT' => '443']));
        self::assertTrue($this->resolver->isHttps(['SERVER_PORT' => 443]));
        self::assertFalse($this->resolver->isHttps(['SERVER_PORT' => '80']));
        self::assertFalse($this->resolver->isHttps(['SERVER_PORT' => 8080]));
    }

    public function testHttpsWinsOverAFalseHttpsValueAndTheDefaultServerArrayIsUsed(): void
    {
        self::assertTrue($this->resolver->isHttps([
            'HTTPS' => 'off',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        $originalServer = $_SERVER;
        try {
            $_SERVER['HTTPS'] = 'on';
            unset($_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['SERVER_PORT']);
            self::assertTrue($this->resolver->isHttps());
            self::assertSame('https', $this->resolver->getScheme());
        } finally {
            $_SERVER = $originalServer;
        }
    }

    public function testDefaultsToHttpWithoutSchemeHints(): void
    {
        self::assertFalse($this->resolver->isHttps([]));
        self::assertSame('http', $this->resolver->getScheme([]));
    }
}
