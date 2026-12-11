<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use InvalidArgumentException;
use SmolCms\Service\Core\AllowedHosts;
use SmolCms\TestUtils\SimpleTestCase;

class AllowedHostsTest extends SimpleTestCase
{
    public function testTrackedDefaultsAllowLoopbackHostsForLocalDevelopment(): void
    {
        $allowedHosts = new AllowedHosts(ALLOWED_HOSTS);

        self::assertTrue($allowedHosts->allows(self::parse('localhost:8080')));
        self::assertTrue($allowedHosts->allows(self::parse('127.0.0.1:8080')));
        self::assertTrue($allowedHosts->allows(self::parse('[::1]:8080')));
        self::assertFalse($allowedHosts->allows(self::parse('example.com')));
        self::assertFalse($allowedHosts->allows(self::parse('192.0.2.10:8080')));
    }

    public function testBareEntryMatchesAnyPortAndExplicitPortMustMatch(): void
    {
        $allowedHosts = new AllowedHosts(['example.com', 'example.org:8443']);

        self::assertTrue($allowedHosts->allows(self::parse('example.com')));
        self::assertTrue($allowedHosts->allows(self::parse('example.com:8080')));
        self::assertTrue($allowedHosts->allows(self::parse('EXAMPLE.COM:8080')));
        self::assertTrue($allowedHosts->allows(self::parse('example.org:8443')));
        self::assertFalse($allowedHosts->allows(self::parse('example.org:8080')));
        self::assertFalse($allowedHosts->allows(self::parse('other.example')));
    }

    public function testExplicitDefaultPortMatchesAnImplicitRequestPort(): void
    {
        $allowedHosts = new AllowedHosts(['example.com:443']);

        self::assertTrue($allowedHosts->allows(self::parse('example.com', isHttps: true)));
        self::assertFalse($allowedHosts->allows(self::parse('example.com', isHttps: false)));
    }

    public function testCommaSeparatedStringConfigurationAndIpv6LiteralsAreAccepted(): void
    {
        $allowedHosts = new AllowedHosts('example.org, [2001:db8::1]:8080');

        self::assertTrue($allowedHosts->allows(self::parse('example.org')));
        self::assertTrue($allowedHosts->allows(self::parse('[2001:db8::1]:8080')));
        self::assertFalse($allowedHosts->allows(self::parse('[2001:db8::1]:8081')));
    }

    public function testEmptyConfigurationFailsFast(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ALLOWED_HOSTS must contain at least one hostname or IP address');

        new AllowedHosts([]);
    }

    public function testMissingConfigurationFailsFast(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AllowedHosts(null);
    }

    public function testInvalidEntriesFailFast(): void
    {
        $invalidConfigurations = [
            [''],
            ['http://example.com'],
            ['example.com/path'],
            ['example.com?query'],
            ['user@example.com'],
            ['example.com:0'],
            ['example.com:65536'],
            ['not a host'],
            [42],
        ];

        foreach ($invalidConfigurations as $configuration) {
            try {
                new AllowedHosts($configuration);
                self::fail('Expected an invalid ALLOWED_HOSTS entry to be rejected: '
                    . var_export($configuration, true));
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('ALLOWED_HOSTS', $exception->getMessage());
            }
        }
    }

    public function testParseHostValueRejectsMalformedHeaders(): void
    {
        foreach (['', '   ', 'evil.example@example.com', 'example.com/path', 'example.com?query'] as $value) {
            self::assertNull(AllowedHosts::parseHostValue($value, isHttps: false), var_export($value, true));
        }

        $parsed = AllowedHosts::parseHostValue('Example.COM:8443', isHttps: false);
        self::assertSame(['host' => 'example.com', 'port' => 8443, 'explicitPort' => true], $parsed);
    }

    /**
     * @return array{host: string, port: int, explicitPort: bool}
     */
    private static function parse(string $hostHeader, bool $isHttps = false): array
    {
        $parsed = AllowedHosts::parseHostValue($hostHeader, $isHttps);
        self::assertIsArray($parsed, $hostHeader);
        return $parsed;
    }
}
