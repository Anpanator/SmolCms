<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use PHPUnit\Framework\TestCase;

class NginxConfigurationTest extends TestCase
{
    /** @return array<string, string> */
    private function configurations(): array
    {
        $root = dirname(__DIR__, 2);
        $docker = file_get_contents($root . '/docker/nginx.conf');
        $reference = file_get_contents($root . '/private/references/nginx.conf');
        self::assertIsString($docker);
        self::assertIsString($reference);
        return ['docker' => $docker, 'reference' => $reference];
    }

    public function testBothConfigurationsIncludeTheReferenceHardening(): void
    {
        foreach ($this->configurations() as $name => $configuration) {
            self::assertStringContainsString('client_max_body_size 105m;', $configuration, $name);
            self::assertStringContainsString('location ~ /\\. {', $configuration, $name);
            self::assertStringContainsString('location ~ \\.php(?:/|$) {', $configuration, $name);
            self::assertStringContainsString('internal;', $configuration, $name);
            self::assertStringContainsString('/internal/img/sample/', $configuration, $name);
            self::assertStringContainsString('/internal/img/dl/', $configuration, $name);
        }
    }

    public function testPublicPrefixDoesNotBypassDotfileAndPhpDenials(): void
    {
        foreach ($this->configurations() as $name => $configuration) {
            self::assertStringContainsString('location /public/ {', $configuration, $name);
            self::assertStringNotContainsString(
                'location ^~ /public/ {',
                $configuration,
                "$name: ^~ would skip the dotfile and PHP regex denials under /public/",
            );
        }
    }

    public function testTlsIsDocumentedAsAReverseProxyRequirement(): void
    {
        foreach ($this->configurations() as $name => $configuration) {
            self::assertStringContainsString('TLS', $configuration, $name);
            self::assertStringContainsString('Strict-Transport-Security', $configuration, $name);
            self::assertStringContainsString('redirects HTTP to HTTPS', $configuration, $name);
        }
    }

    public function testReferenceDocumentsItsDocumentRootAndSocketDifference(): void
    {
        $reference = $this->configurations()['reference'];
        self::assertStringContainsString('/usr/share/nginx/html', $reference);
        self::assertStringContainsString('unix:/var/run/php-fpm/php-fpm.sock', $reference);
        self::assertStringContainsString('docker/nginx.conf', $reference);
    }
}
