<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class PhpVersionConfigurationTest extends SimpleTestCase
{
    public function testComposerRequiresPhp86(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode($this->readFile($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertSame('>=8.6', $composer['require']['php']);

        $lock = json_decode($this->readFile($root . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($lock);
        self::assertSame('>=8.6', $lock['platform']['php']);
    }

    public function testDockerBaseImageUsesPhp86(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertStringStartsWith(
            "FROM php:8.6-fpm AS app-base\n",
            $this->readFile($root . '/docker/Dockerfile'),
        );
        self::assertStringContainsString(
            '`php:8.6-fpm`',
            $this->readFile($root . '/docker/README.md'),
        );

        $dockerfile = $this->readFile($root . '/docker/Dockerfile');
        self::assertStringContainsString('libonig-dev', $dockerfile);
        self::assertStringContainsString('docker-php-ext-install -j"$(nproc)" gd mbstring', $dockerfile);
    }

    public function testDocumentationRequiresPhp86(): void
    {
        $root = dirname(__DIR__, 2);
        $agentGuidePath = $root . '/AGENTS.md';
        if (is_file($agentGuidePath)) {
            self::assertStringContainsString(
                'PHP requires `>=8.6`',
                $this->readFile($agentGuidePath),
            );
        } else {
            // The external guide is optional; tracked documentation covers the requirement.
            self::assertFileDoesNotExist($agentGuidePath);
        }
        self::assertStringContainsString(
            'It requires PHP 8.6 or newer',
            $this->readFile($root . '/README.adoc'),
        );
        self::assertStringContainsString(
            'Require PHP 8.6 or newer',
            $this->readFile($root . '/docs/development-rules.adoc'),
        );
    }

    private function readFile(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        return $contents;
    }
}
