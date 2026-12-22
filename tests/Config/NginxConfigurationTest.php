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

    public function testGlobalGzipCompressesTextResponses(): void
    {
        foreach ($this->configurations() as $name => $configuration) {
            $http = $this->httpDirectives($this->activeConfiguration($configuration), $name);
            self::assertMatchesRegularExpression('/^\s*gzip on;$/m', $http, $name);
            self::assertMatchesRegularExpression('/^\s*gzip_vary on;$/m', $http, $name);
            self::assertMatchesRegularExpression('/^\s*gzip_proxied any;$/m', $http, $name);
            self::assertMatchesRegularExpression('/^\s*gzip_comp_level [1-9];$/m', $http, $name);
            self::assertMatchesRegularExpression('/^\s*gzip_min_length [1-9][0-9]*;$/m', $http, $name);

            $types = $this->gzipTypes($http, $name);
            foreach ([
                'text/plain',
                'text/css',
                'text/javascript',
                'application/javascript',
                'application/json',
                'application/xml',
                'text/xml',
                'application/xhtml+xml',
                'image/svg+xml',
            ] as $expectedType) {
                self::assertContains($expectedType, $types, "$name gzip_types must include $expectedType");
            }
            self::assertNotContains(
                'text/html',
                $types,
                "$name must rely on nginx's implicit text/html compression instead of listing it twice",
            );
        }
    }

    public function testBinaryImageResponsesAreExplicitlyNotGzipped(): void
    {
        foreach ($this->configurations() as $name => $configuration) {
            $active = $this->activeConfiguration($configuration);
            $types = $this->gzipTypes($this->httpDirectives($active, $name), $name);
            foreach ($types as $type) {
                if (str_starts_with($type, 'image/')) {
                    self::assertSame(
                        'image/svg+xml',
                        $type,
                        "$name may gzip text-based SVG but no binary image type",
                    );
                }
            }
            foreach (['image/png', 'image/jpeg', 'image/webp', 'image/avif', 'image/gif'] as $binaryType) {
                self::assertNotContains($binaryType, $types, "$name must not gzip $binaryType");
            }

            foreach (['thumb', 'sample', 'dl'] as $kind) {
                self::assertMatchesRegularExpression(
                    '#location \^~ /internal/img/' . $kind . '/\s*\{[^}]*^\s*gzip off;#m',
                    $active,
                    "$name must explicitly disable gzip for the internal $kind image location",
                );
            }
        }
    }

    private function httpDirectives(string $activeConfiguration, string $name): string
    {
        $httpPosition = strpos($activeConfiguration, 'http {');
        $serverPosition = strpos($activeConfiguration, '    server {');
        self::assertIsInt($httpPosition, $name);
        self::assertIsInt($serverPosition, $name);
        self::assertLessThan($serverPosition, $httpPosition, $name);

        return substr($activeConfiguration, $httpPosition, $serverPosition - $httpPosition);
    }

    /** @return list<string> */
    private function gzipTypes(string $httpDirectives, string $name): array
    {
        $matches = [];
        $result = preg_match('/^\s*gzip_types\s+([^;]+);/m', $httpDirectives, $matches);
        self::assertSame(1, $result, "$name must declare gzip_types in the http block");
        self::assertArrayHasKey(1, $matches);
        $types = preg_split('/\s+/', trim($matches[1]));
        self::assertIsArray($types);

        return array_values($types);
    }

    private function activeConfiguration(string $configuration): string
    {
        $lines = preg_split('/\R/', $configuration);
        self::assertIsArray($lines);

        return $lines
            |> array_filter(?, static fn(string $line): bool => !str_starts_with(ltrim($line), '#'))
            |> implode("\n", ?);
    }

    public function testReferenceDocumentsItsDocumentRootAndSocketDifference(): void
    {
        $reference = $this->configurations()['reference'];
        self::assertStringContainsString('/usr/share/nginx/html', $reference);
        self::assertStringContainsString('unix:/var/run/php-fpm/php-fpm.sock', $reference);
        self::assertStringContainsString('docker/nginx.conf', $reference);
    }
}
