<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use SmolCms\TestUtils\SimpleTestCase;

class WebAuthnConfigurationTest extends SimpleTestCase
{
    public function testComposerRequiresOpenSslExtension(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode(
            $this->readFile($root . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($composer);
        self::assertSame('*', $composer['require']['ext-openssl'] ?? null);

        $lock = json_decode(
            $this->readFile($root . '/composer.lock'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($lock);
        self::assertSame('*', $lock['platform']['ext-openssl'] ?? null);
    }

    public function testDockerBuildVerifiesOpenSslExtension(): void
    {
        $dockerfile = $this->readFile(dirname(__DIR__, 2) . '/docker/Dockerfile');
        self::assertStringContainsString(
            'foreach (["mbstring", "pdo_sqlite", "openssl"] as $extension)',
            $dockerfile,
        );
    }

    public function testReadmeListsOpenSslExtension(): void
    {
        self::assertMatchesRegularExpression(
            '/`pdo`,\s+`mbstring`, `pdo_sqlite`, `gd`, `ctype`, `openssl`/',
            $this->readFile(dirname(__DIR__, 2) . '/README.adoc'),
        );
    }

    private function readFile(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        return $contents;
    }
}
