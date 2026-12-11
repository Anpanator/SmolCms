<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Service\Core\ClientAddressResolver;
use SmolCms\TestUtils\SimpleTestCase;

class ClientAddressResolverTest extends SimpleTestCase
{
    public function testUntrustedRemoteAddressIgnoresTheForwardedHeader(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.1']);

        self::assertSame(
            '198.51.100.10',
            $resolver->resolve('198.51.100.10', '203.0.113.9'),
        );
    }

    public function testTrustedProxyUsesTheRightmostForwardedEntry(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.1']);

        self::assertSame(
            '203.0.113.9',
            $resolver->resolve('10.0.0.1', '198.51.100.7, 203.0.113.9'),
            'left-most entries are client-controlled and must not win',
        );
        self::assertSame(
            '203.0.113.9',
            $resolver->resolve('10.0.0.1', ' 203.0.113.9 '),
        );
    }

    public function testTrustedIpv6ProxyUsesAnIpv6ForwardedEntry(): void
    {
        $resolver = new ClientAddressResolver(['2001:db8::1']);

        self::assertSame(
            '2001:db8:ffff::42',
            $resolver->resolve('2001:db8::1', '2001:db8:aaaa::1, 2001:db8:ffff::42'),
        );
    }

    public function testIpv4CidrRangesMatchOnlyTheConfiguredNetwork(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.0/24']);

        self::assertSame('203.0.113.1', $resolver->resolve('10.0.0.0', '203.0.113.1'));
        self::assertSame('203.0.113.2', $resolver->resolve('10.0.0.255', '203.0.113.2'));
        self::assertSame('10.0.1.0', $resolver->resolve('10.0.1.0', '203.0.113.3'));
    }

    public function testIpv4CidrMasksPartialBytes(): void
    {
        $resolver = new ClientAddressResolver(['192.0.2.0/25']);

        self::assertSame('203.0.113.1', $resolver->resolve('192.0.2.127', '203.0.113.1'));
        self::assertSame('192.0.2.128', $resolver->resolve('192.0.2.128', '203.0.113.2'));
    }

    public function testIpv6CidrRangesMatchOnlyTheConfiguredNetwork(): void
    {
        $resolver = new ClientAddressResolver(['2001:db8::/32']);

        self::assertSame('203.0.113.1', $resolver->resolve('2001:db8:ffff::1', '203.0.113.1'));
        self::assertSame('2001:db9::1', $resolver->resolve('2001:db9::1', '203.0.113.2'));
    }

    public function testCommaSeparatedEntriesAndExactAddressesAreSupported(): void
    {
        $resolver = new ClientAddressResolver('10.0.0.0/8, 2001:db8::/32,192.0.2.1');

        self::assertSame('203.0.113.1', $resolver->resolve('10.1.2.3', '203.0.113.1'));
        self::assertSame('203.0.113.2', $resolver->resolve('2001:db8::99', '203.0.113.2'));
        self::assertSame('203.0.113.3', $resolver->resolve('192.0.2.1', '203.0.113.3'));
        self::assertSame('192.0.2.2', $resolver->resolve('192.0.2.2', '203.0.113.4'));
    }

    public function testArrayEntriesMayContainCommaSeparatedValues(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.0/8, 2001:db8::/32', '192.0.2.1']);

        self::assertSame('203.0.113.1', $resolver->resolve('10.1.2.3', '203.0.113.1'));
        self::assertSame('203.0.113.2', $resolver->resolve('192.0.2.1', '203.0.113.2'));
    }

    public function testInvalidTrustedProxyEntriesAreIgnored(): void
    {
        $resolver = new ClientAddressResolver([
            'not-an-ip',
            '10.0.0.0/33',
            '10.0.0.0/',
            '10.0.0.0/-1',
            '2001:db8::/129',
            '10.0.0.0/8/8',
            42,
        ]);

        self::assertSame('10.0.0.1', $resolver->resolve('10.0.0.1', '203.0.113.9'));
        self::assertSame('2001:db8::1', $resolver->resolve('2001:db8::1', '203.0.113.9'));
    }

    public function testMissingEmptyOrMalformedForwardedHeaderFallsBackToRemoteAddress(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.1']);

        foreach ([null, '', '   ', ',', 'unknown', '198.51.100.7, not-an-ip', '[2001:db8::1]:443'] as $forwardedFor) {
            self::assertSame(
                '10.0.0.1',
                $resolver->resolve('10.0.0.1', $forwardedFor),
                'forwarded value: ' . var_export($forwardedFor, true),
            );
        }
    }

    public function testMissingOrEmptyRemoteAddressReturnsNull(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.1']);

        self::assertNull($resolver->resolve(null, '203.0.113.9'));
        self::assertNull($resolver->resolve('', '203.0.113.9'));
    }

    public function testUnparseableRemoteAddressIsPreservedInsteadOfTrusted(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.1']);

        self::assertSame('not-an-ip', $resolver->resolve('not-an-ip', '203.0.113.9'));
    }
}
