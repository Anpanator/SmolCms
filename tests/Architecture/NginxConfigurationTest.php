<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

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
            self::assertStringNotContainsString('/internal/img/thumb/', $active, $name);
        }
    }

    public function testStaticThumbnailsServeOnlyGeneratedAvifFilesWithSafeHeaders(): void
    {
        foreach ($this->configurations() as $name => $configuration) {
            $active = $this->activeConfiguration($configuration);
            self::assertStringContainsString(
                'location ~ "^/public/img/thumb/[0-9a-f]{2}/[0-9a-f]{64}[.]avif$" {',
                $active,
                $name,
            );
            self::assertStringNotContainsString('location ^~ /public/img/thumb/', $active, $name);

            $thumbnailLocation = $this->locationBlock($active, 'location ~ "^/public/img/thumb/');
            self::assertStringNotContainsString('internal;', $thumbnailLocation, $name);
            self::assertStringContainsString('gzip off;', $thumbnailLocation, $name);
            self::assertStringContainsString('autoindex off;', $thumbnailLocation, $name);
            self::assertStringContainsString('types {', $thumbnailLocation, $name);
            self::assertStringContainsString('image/avif avif;', $thumbnailLocation, $name);
            self::assertStringContainsString(
                'add_header Cache-Control "public, max-age=31536000, immutable";',
                $thumbnailLocation,
                $name,
            );
            self::assertStringContainsString('include nginx-security-headers.conf;', $thumbnailLocation, $name);
            self::assertStringContainsString('try_files $uri =404;', $thumbnailLocation, $name);

            $denyMarker = 'location ~ "^/public/img/thumb(?:/|$)"';
            $denyLine = $denyMarker . ' {';
            $denyLocation = $this->locationBlock($active, $denyMarker);
            self::assertStringContainsString('return 404;', $denyLocation, $name);
            self::assertStringNotContainsString('deny all;', $denyLocation, $name);
            self::assertStringNotContainsString('internal;', $denyLocation, $name);

            $safePosition = strpos(
                $active,
                'location ~ "^/public/img/thumb/[0-9a-f]{2}/[0-9a-f]{64}[.]avif$" {',
            );
            $denyPosition = strpos($active, $denyLine);
            $phpPosition = strpos($active, 'location ~ \\.php(?:/|$) {');
            $dotfilePosition = strpos($active, 'location ~ /\\. {');
            self::assertIsInt($safePosition, $name);
            self::assertIsInt($denyPosition, $name);
            self::assertIsInt($phpPosition, $name);
            self::assertIsInt($dotfilePosition, $name);
            self::assertTrue(
                $safePosition < $denyPosition
                && $denyPosition < $phpPosition
                && $denyPosition < $dotfilePosition,
                "$name: the thumbnail 404 regex must follow the safe AVIF regex and precede the PHP and dotfile denials",
            );
        }
    }

    public function testDocumentationRecordsTheIntentionalPublicThumbnailPolicy(): void
    {
        foreach (['docs/image-uploads.adoc', 'docs/security-considerations.adoc'] as $path) {
            $documentation = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
            self::assertIsString($documentation);
            self::assertStringContainsString('intentionally public', $documentation, $path);
            self::assertStringContainsString('/public/img/thumb/', $documentation, $path);
        }
        foreach (['docs/image-uploads.adoc', 'docs/security-considerations.adoc', 'docs/running-the-application.adoc'] as $path) {
            $documentation = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
            self::assertIsString($documentation);
            self::assertStringNotContainsString('/api/image/thumb', $documentation, $path);
            self::assertStringNotContainsString('/internal/img/thumb/', $documentation, $path);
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

    public function testVersionedJavascriptAndCssUseSafeImmutableCaching(): void
    {
        foreach ($this->configurations() as $name => $configuration) {
            $active = $this->activeConfiguration($configuration);
            $http = $this->httpDirectives($active, $name);
            self::assertStringContainsString('map $arg_v $asset_cache_control {', $http, $name);
            self::assertStringContainsString(
                '"~^[0-9a-f]{7,40}$" "public, max-age=31536000, immutable";',
                $http,
                $name,
            );
            self::assertStringContainsString('default "public, max-age=86400";', $http, $name);
            self::assertStringNotContainsString('max-age=3600', $http, $name);

            $assetLocation = $this->locationBlock($active, 'location ~ "^/public/(?:js|css)/');
            self::assertStringContainsString('try_files $uri =404;', $assetLocation, $name);
            self::assertStringContainsString('add_header Cache-Control $asset_cache_control;', $assetLocation, $name);
            self::assertStringContainsString('include nginx-security-headers.conf;', $assetLocation, $name);

            $publicLocation = $this->locationBlock($active, 'location /public/');
            self::assertStringContainsString('expires 24h;', $publicLocation, $name);
            self::assertStringNotContainsString('expires 1h;', $publicLocation, $name);
            self::assertStringContainsString('add_header Cache-Control "public";', $publicLocation, $name);

            $phpPosition = strpos($active, 'location ~ \\.php(?:/|$) {');
            $dotfilePosition = strpos($active, 'location ~ /\\. {');
            $assetPosition = strpos($active, 'location ~ "^/public/(?:js|css)/');
            self::assertIsInt($phpPosition, $name);
            self::assertIsInt($dotfilePosition, $name);
            self::assertIsInt($assetPosition, $name);
            self::assertTrue(
                $phpPosition < $assetPosition && $dotfilePosition < $assetPosition,
                "$name: the versioned asset cache location must follow the PHP and dotfile denials",
            );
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

            foreach (['sample', 'dl'] as $kind) {
                self::assertMatchesRegularExpression(
                    '#location \^~ /internal/img/' . $kind . '/\s*\{[^}]*^\s*gzip off;#m',
                    $active,
                    "$name must explicitly disable gzip for the internal $kind image location",
                );
            }
            $thumbnailBlock = $this->locationBlock($active, 'location ~ "^/public/img/thumb/');
            self::assertMatchesRegularExpression(
                '/^\s*gzip off;$/m',
                $thumbnailBlock,
                "$name must explicitly disable gzip for static thumbnails",
            );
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

    private function locationBlock(string $activeConfiguration, string $locationPrefix): string
    {
        $pattern = '~' . preg_quote($locationPrefix, '~') . '[^\n]*\{~';
        self::assertSame(
            1,
            preg_match($pattern, $activeConfiguration, $match, PREG_OFFSET_CAPTURE),
            "Missing location: $locationPrefix",
        );
        $open = $match[0][1] + strlen($match[0][0]) - 1;
        return substr($activeConfiguration, $open + 1, $this->closingBrace($activeConfiguration, $open) - $open - 1);
    }

    private function closingBrace(string $configuration, int $open): int
    {
        $depth = 0;
        $length = strlen($configuration);
        for ($position = $open; $position < $length; $position++) {
            if ($configuration[$position] === '{') {
                $depth++;
            } elseif ($configuration[$position] === '}' && --$depth === 0) {
                return $position;
            }
        }
        self::fail('Unbalanced braces in configuration');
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
