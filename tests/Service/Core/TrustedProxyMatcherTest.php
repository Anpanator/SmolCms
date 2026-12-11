<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Service\Core\TrustedProxyMatcher;
use SmolCms\TestUtils\SimpleTestCase;

class TrustedProxyMatcherTest extends SimpleTestCase
{
    public function testExactAndCidrEntriesMatchIpv4AndIpv6Peers(): void
    {
        $matcher = new TrustedProxyMatcher('10.0.0.0/8, 192.0.2.1, 2001:db8::/32, 2001:db8:ffff::1');

        self::assertTrue($matcher->isTrusted('10.1.2.3'));
        self::assertTrue($matcher->isTrusted('192.0.2.1'));
        self::assertTrue($matcher->isTrusted('2001:db8:aaaa::1'));
        self::assertTrue($matcher->isTrusted('2001:db8:ffff::1'));
        self::assertFalse($matcher->isTrusted('192.0.2.2'));
        self::assertFalse($matcher->isTrusted('2001:db9::1'));
    }

    public function testArrayEntriesMayContainCommaSeparatedValues(): void
    {
        $matcher = new TrustedProxyMatcher(['10.0.0.0/8, 2001:db8::/32', '192.0.2.1']);

        self::assertTrue($matcher->isTrusted('10.1.2.3'));
        self::assertTrue($matcher->isTrusted('2001:db8::99'));
        self::assertTrue($matcher->isTrusted('192.0.2.1'));
    }

    public function testInvalidEntriesAndAddressesAreNeverTrusted(): void
    {
        $matcher = new TrustedProxyMatcher([
            'not-an-ip',
            '10.0.0.0/33',
            '10.0.0.0/',
            '10.0.0.0/-1',
            '2001:db8::/129',
            '10.0.0.0/8/8',
            42,
        ]);

        self::assertFalse($matcher->isTrusted('10.0.0.1'));
        self::assertFalse($matcher->isTrusted('not-an-ip'));
        self::assertFalse($matcher->isTrusted(''));
        self::assertFalse($matcher->isTrusted(null));
    }

    public function testEmptyConfigurationTrustsNobody(): void
    {
        $matcher = new TrustedProxyMatcher([]);

        self::assertFalse($matcher->isTrusted('127.0.0.1'));
        self::assertFalse($matcher->isTrusted('10.0.0.1'));
    }
}
