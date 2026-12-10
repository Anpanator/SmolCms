<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class NginxConfigurationTest extends SimpleTestCase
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
            $active = $this->activeConfiguration($configuration);
            self::assertStringContainsString('client_max_body_size 105m;', $active, $name);
            self::assertStringContainsString('location ~ /\\. {', $active, $name);
            self::assertStringContainsString('location ~ \\.php(?:/|$) {', $active, $name);
            self::assertStringContainsString('internal;', $active, $name);
            self::assertStringContainsString('/internal/img/sample/', $active, $name);
            self::assertStringContainsString('/internal/img/dl/', $active, $name);
        }
    }

    public function testPublicPrefixDoesNotBypassDotfileAndPhpDenials(): void
    {
        foreach ($this->configurations() as $name => $configuration) {
            $active = $this->activeConfiguration($configuration);
            self::assertStringContainsString('location /public/ {', $active, $name);
            self::assertStringNotContainsString(
                'location ^~ /public/ {',
                $active,
                "$name: ^~ would skip the dotfile and PHP regex denials under /public/",
            );
        }
    }

    public function testHstsIsLeftToTheTlsTerminatingProxy(): void
    {
        $securityDocumentation = file_get_contents(dirname(__DIR__, 2) . '/docs/security-considerations.adoc');
        self::assertIsString($securityDocumentation);
        self::assertStringContainsString('add HSTS there', $securityDocumentation);

        foreach ($this->configurations() as $name => $configuration) {
            $active = $this->activeConfiguration($configuration);
            self::assertStringNotContainsString(
                'add_header Strict-Transport-Security',
                $active,
                "$name must not send HSTS on its plain-HTTP listener.",
            );
            self::assertDoesNotMatchRegularExpression(
                '~^\s*return\s+30[1278]\s+https://~m',
                $active,
                "$name must not redirect to HTTPS; the TLS-terminating proxy does that.",
            );
            self::assertStringNotContainsString(
                'fastcgi_hide_header Strict-Transport-Security;',
                $active,
                "$name must let the PHP HSTS header through when a proxy forwards HTTPS.",
            );

            self::assertStringContainsString('add_header Strict-Transport-Security', $configuration, $name);
            self::assertStringContainsString('TLS-terminating', $configuration, $name);
            self::assertStringContainsString('redirects HTTP to HTTPS', $configuration, $name);
            self::assertStringContainsString('HSTS', $configuration, $name);
        }
    }

    private function activeConfiguration(string $configuration): string
    {
        $lines = preg_split('/\R/', $configuration);
        self::assertIsArray($lines);

        return implode("\n", array_filter(
            $lines,
            static fn(string $line): bool => !str_starts_with(ltrim($line), '#'),
        ));
    }

    public function testReferenceDocumentsItsDocumentRootAndSocketDifference(): void
    {
        $reference = $this->configurations()['reference'];
        self::assertStringContainsString('/usr/share/nginx/html', $reference);
        self::assertStringContainsString('unix:/var/run/php-fpm/php-fpm.sock', $reference);
        self::assertStringContainsString('docker/nginx.conf', $reference);
    }
}
