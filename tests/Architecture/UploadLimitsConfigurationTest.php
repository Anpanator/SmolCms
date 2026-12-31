<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use SmolCms\TestUtils\SimpleTestCase;

class UploadLimitsConfigurationTest extends SimpleTestCase
{
    public function testPhpUploadLimitsMatchTheTenFileRequestBudget(): void
    {
        $filename = 'php-dev.ini';
        $configuration = file_get_contents(dirname(__DIR__, 2) . '/docker/' . $filename);
        self::assertIsString($configuration);

        self::assertStringContainsString('upload_max_filesize = 100M', $configuration, $filename);
        self::assertStringContainsString('post_max_size = 105M', $configuration, $filename);
        self::assertStringContainsString('memory_limit = 1G', $configuration, $filename);
        self::assertStringContainsString('MAX_FILES = 10', $configuration, $filename);
        self::assertStringContainsString('100 MiB', $configuration, $filename);
    }

    public function testDocumentedUploadLimitsMatchShippedConfiguration(): void
    {
        $documents = [
            'docs/image-uploads.adoc' => dirname(__DIR__, 2) . '/docs/image-uploads.adoc',
            'docs/api/index.adoc' => dirname(__DIR__, 2) . '/docs/api/index.adoc',
        ];

        foreach ($documents as $filename => $path) {
            $document = file_get_contents($path);
            self::assertIsString($document);
            self::assertStringContainsString('upload_max_filesize = 100M', $document, $filename);
            self::assertStringContainsString('post_max_size = 105M', $document, $filename);
            self::assertStringContainsString('client_max_body_size 105m', $document, $filename);
            self::assertStringNotContainsString('upload_max_filesize = 25M', $document, $filename);
            self::assertStringNotContainsString('25M per file', $document, $filename);
        }
    }

    public function testDocumentedUploadBudgetAndRollbackBehaviorMatchImplementation(): void
    {
        $documents = [
            'docs/api/index.adoc' => file_get_contents(dirname(__DIR__, 2) . '/docs/api/index.adoc'),
            'docs/image-uploads.adoc' => file_get_contents(dirname(__DIR__, 2) . '/docs/image-uploads.adoc'),
        ];

        foreach ($documents as $filename => $document) {
            self::assertIsString($document, $filename);
            self::assertStringContainsString('IMAGE_UPLOAD_MAX_TOTAL_BYTES', $document, $filename);
            self::assertStringContainsString('all-or-nothing', $document, $filename);
            self::assertStringContainsString('immediate transaction', $document, $filename);
            self::assertStringNotContainsString('no application-level byte-size limit', $document, $filename);
        }

        $apiDocument = $documents['docs/api/index.adoc'];
        self::assertIsString($apiDocument);
        self::assertStringNotContainsString('storage pass is sequential and not', $apiDocument);
        self::assertStringNotContainsString('possibly partially applied', $apiDocument);
    }

    public function testNginxBodyLimitLeavesRoomForMultipartOverhead(): void
    {
        foreach (['docker/nginx.conf', 'private/references/nginx.conf'] as $filename) {
            $configuration = file_get_contents(dirname(__DIR__, 2) . '/' . $filename);
            self::assertIsString($configuration);

            self::assertStringContainsString('client_max_body_size 105m;', $configuration, $filename);
            self::assertStringContainsString('upload_max_filesize = 100M', $configuration, $filename);
            self::assertStringContainsString('MAX_FILES = 10', $configuration, $filename);
            self::assertStringNotContainsString('25M', $configuration, $filename);
        }
    }
}
