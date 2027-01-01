<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\Service\Core\TrustedProxyMatcher;
use SmolCms\TestUtils\SimpleTestCase;

class RequestSchemeResolverTest extends SimpleTestCase
{
    private RequestSchemeResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new RequestSchemeResolver(requestInput: new RequestInput(server: []));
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

    public function testUntrustedPeerCannotSpoofTheForwardedScheme(): void
    {
        $resolver = $this->trusting(['10.0.0.1']);

        self::assertFalse($resolver->isHttps([
            'REMOTE_ADDR' => '198.51.100.10',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
        self::assertSame('http', $resolver->getScheme([
            'REMOTE_ADDR' => '198.51.100.10',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        self::assertTrue($resolver->isHttps([
            'REMOTE_ADDR' => '198.51.100.10',
            'HTTP_X_FORWARDED_PROTO' => 'http',
            'HTTPS' => 'on',
        ]), 'an untrusted forwarded value neither enables nor disables HTTPS');
        self::assertTrue($resolver->isHttps([
            'REMOTE_ADDR' => '198.51.100.10',
            'HTTP_X_FORWARDED_PROTO' => 'http',
            'SERVER_PORT' => '443',
        ]), 'the actual connection scheme wins for an untrusted peer');
    }

    public function testTrustedProxyUsesTheRightmostForwardedScheme(): void
    {
        $resolver = $this->trusting(['10.0.0.1']);

        self::assertTrue($resolver->isHttps([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'http, https',
        ]), 'the nearest trusted proxy appends the right-most value');
        self::assertFalse($resolver->isHttps([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'https, http',
        ]), 'left-most entries are client-controlled and must not win');
        self::assertTrue($resolver->isHttps([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => ' HTTPS ',
        ]), 'values are trimmed and compared case-insensitively');
        self::assertFalse($resolver->isHttps([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'HTTP',
        ]));
    }

    public function testMalformedOrEmptyForwardedSchemeFallsBackToTheActualConnection(): void
    {
        $resolver = $this->trusting(['10.0.0.1']);

        foreach (['', '   ', ',', 'ftp', 'httpsx', 'https,', 'http, unknown'] as $forwardedProto) {
            $server = [
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_PROTO' => $forwardedProto,
            ];
            self::assertFalse($resolver->isHttps($server), 'forwarded value: ' . var_export($forwardedProto, true));
            self::assertTrue(
                $resolver->isHttps([...$server, 'HTTPS' => 'on']),
                'HTTPS must win when the forwarded value is unusable: ' . var_export($forwardedProto, true),
            );
            self::assertTrue(
                $resolver->isHttps([...$server, 'SERVER_PORT' => '443']),
                'port 443 must win when the forwarded value is unusable: ' . var_export($forwardedProto, true),
            );
        }
    }

    public function testIpv4AndIpv6TrustedProxiesUseTheSameAddressMatchingAsClientAddresses(): void
    {
        $ipv4CidrResolver = $this->trusting(['10.0.0.0/8']);
        self::assertTrue($ipv4CidrResolver->isHttps([
            'REMOTE_ADDR' => '10.1.2.3',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
        self::assertFalse($ipv4CidrResolver->isHttps([
            'REMOTE_ADDR' => '192.0.2.1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        $ipv6CidrResolver = $this->trusting(['2001:db8::/32']);
        self::assertTrue($ipv6CidrResolver->isHttps([
            'REMOTE_ADDR' => '2001:db8::1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
        self::assertFalse($ipv6CidrResolver->isHttps([
            'REMOTE_ADDR' => '2001:db9::1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        $exactIpv6Resolver = $this->trusting(['2001:db8::1']);
        self::assertTrue($exactIpv6Resolver->isHttps([
            'REMOTE_ADDR' => '2001:db8::1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
    }

    public function testMultipleTrustedProxyHopsUseTheNearestProxyValue(): void
    {
        $resolver = $this->trusting(['10.0.0.0/8', '2001:db8::/32']);

        self::assertTrue($resolver->isHttps([
            'REMOTE_ADDR' => '10.0.0.3',
            'HTTP_X_FORWARDED_PROTO' => 'http, https',
        ]));
        self::assertFalse($resolver->isHttps([
            'REMOTE_ADDR' => '10.0.0.3',
            'HTTP_X_FORWARDED_PROTO' => 'https, http',
        ]));
        self::assertTrue($resolver->isHttps([
            'REMOTE_ADDR' => '2001:db8::5',
            'HTTP_X_FORWARDED_PROTO' => 'http, HTTPS',
        ]));
    }

    public function testServerPort443EnablesHttpsForDirectTlsRequests(): void
    {
        self::assertTrue($this->resolver->isHttps(['SERVER_PORT' => '443']));
        self::assertTrue($this->resolver->isHttps(['SERVER_PORT' => 443]));
        self::assertFalse($this->resolver->isHttps(['SERVER_PORT' => '80']));
        self::assertFalse($this->resolver->isHttps(['SERVER_PORT' => 8080]));
    }

    public function testInjectedRequestInputServerSnapshotIsUsedAndMissingRemoteAddressIsNeverTrusted(): void
    {
        $httpsResolver = new RequestSchemeResolver(requestInput: new RequestInput(server: [
            'HTTPS' => 'on',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]));
        self::assertTrue($httpsResolver->isHttps());
        self::assertSame('https', $httpsResolver->getScheme());

        $forwardedResolver = new RequestSchemeResolver(requestInput: new RequestInput(server: [
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
        self::assertFalse(
            $forwardedResolver->isHttps(),
            'a forwarded scheme without REMOTE_ADDR must not be trusted',
        );
    }

    public function testDefaultsToHttpWithoutSchemeHints(): void
    {
        self::assertFalse($this->resolver->isHttps([]));
        self::assertSame('http', $this->resolver->getScheme([]));
    }

    /**
     * @param list<string> $trustedProxies
     */
    private function trusting(array $trustedProxies): RequestSchemeResolver
    {
        return new RequestSchemeResolver(
            new TrustedProxyMatcher($trustedProxies),
            new RequestInput(server: []),
        );
    }
}
