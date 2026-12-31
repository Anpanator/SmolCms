<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use SmolCms\TestUtils\SimpleTestCase;

class DockerConfigurationTest extends SimpleTestCase
{
    private function compose(): string
    {
        $compose = file_get_contents(dirname(__DIR__, 2) . '/docker/compose.yaml');
        self::assertIsString($compose);
        return $compose;
    }

    private function deployScript(): string
    {
        $script = file_get_contents(dirname(__DIR__, 2) . '/deploy.sh');
        self::assertIsString($script);
        return $script;
    }

    private function dockerfile(): string
    {
        $dockerfile = file_get_contents(dirname(__DIR__, 2) . '/docker/Dockerfile');
        self::assertIsString($dockerfile);
        return $dockerfile;
    }

    public function testComposeUsesDedicatedHostGroupInsteadOfGidZero(): void
    {
        $compose = $this->compose();
        self::assertStringContainsString('${SMOLCMS_DEV_GID:-0}', $compose);
        self::assertStringNotContainsString('- "0"', $compose);
        self::assertStringNotContainsString("group_add:\n      - 0", $compose);
    }

    public function testDeployExportsTheHostGroupId(): void
    {
        $script = $this->deployScript();
        self::assertStringContainsString('export SMOLCMS_DEV_GID=0', $script);
        self::assertStringContainsString("grep -q 'rootless'", $script);
        self::assertStringContainsString('rootless Docker daemon', $script);
        self::assertMatchesRegularExpression('/HOST_GID=\$\(id -g\)/', $script);
    }

    public function testDeployExportsCommitHashBeforeRunningCompose(): void
    {
        $script = $this->deployScript();
        self::assertMatchesRegularExpression(
            '/SMOLCMS_COMMIT_HASH=\$\(git -C "\$PROJECT_DIR" rev-parse --short HEAD\)/',
            $script,
        );
        self::assertStringContainsString('export SMOLCMS_COMMIT_HASH', $script);
        self::assertMatchesRegularExpression('/if \[ -z "\$SMOLCMS_COMMIT_HASH" \]/', $script);
        $exportPosition = strpos($script, 'export SMOLCMS_COMMIT_HASH');
        $composePosition = strpos($script, 'up --build --detach');
        self::assertIsInt($exportPosition);
        self::assertIsInt($composePosition);
        self::assertLessThan($composePosition, $exportPosition);
    }

    public function testComposePassesCommitHashIntoServiceEnvironment(): void
    {
        $compose = $this->compose();
        self::assertMatchesRegularExpression(
            '/environment:\n(?:[ \t]+#[^\n]*\n)*[ \t]+SMOLCMS_COMMIT_HASH: "\$\{SMOLCMS_COMMIT_HASH:-\}"/',
            $compose,
        );
    }

    public function testComposePassesCommitHashAsBuildArgAndKeepsRuntimeEnvironment(): void
    {
        $compose = $this->compose();
        self::assertMatchesRegularExpression(
            '/build:\n(?:[ \t]+[^\n]*\n)*?[ \t]+args:\n(?:[ \t]+#[^\n]*\n)*[ \t]+SMOLCMS_COMMIT_HASH: "\$\{SMOLCMS_COMMIT_HASH:-\}"/',
            $compose,
        );
        self::assertSame(
            2,
            substr_count($compose, 'SMOLCMS_COMMIT_HASH: "${SMOLCMS_COMMIT_HASH:-}"'),
            'Compose must pass the commit hash as both a build arg and a runtime environment value.',
        );
    }

    public function testDockerfileVersionsAssetsWithCommitHashBuildArgBeforeIntegrity(): void
    {
        $dockerfile = $this->dockerfile();
        self::assertMatchesRegularExpression('/^ARG SMOLCMS_COMMIT_HASH=$/m', $dockerfile);
        self::assertStringContainsString(
            'RUN SMOLCMS_COMMIT_HASH="${SMOLCMS_COMMIT_HASH}" php src/app.php --version-assets',
            $dockerfile,
        );

        $privateAssetsCopy = strpos(
            $dockerfile,
            'COPY --chown=${APP_UID}:${APP_GID} private/assets/ ./private/assets/',
        );
        $publicCopy = strpos($dockerfile, 'COPY --chown=${APP_UID}:${APP_GID} public/ ./public/');
        $versionAssetsPosition = strpos($dockerfile, 'php src/app.php --version-assets');
        $integrityPosition = strpos($dockerfile, 'php src/app.php --generate-js-integrity');
        self::assertIsInt($privateAssetsCopy);
        self::assertIsInt($publicCopy);
        self::assertIsInt($versionAssetsPosition);
        self::assertIsInt($integrityPosition);
        self::assertLessThan($versionAssetsPosition, $privateAssetsCopy);
        self::assertLessThan($versionAssetsPosition, $publicCopy);
        self::assertLessThan($integrityPosition, $versionAssetsPosition);
    }

    public function testDockerfileValidatesApplicationWiringDuringTheBuild(): void
    {
        $dockerfile = $this->dockerfile();
        $validatePosition = strpos($dockerfile, 'php src/app.php --validate-application');
        $removeDatabasePosition = strpos($dockerfile, 'rm -f private/db/smolcms.sq3');
        self::assertIsInt($validatePosition);
        self::assertIsInt($removeDatabasePosition);
        self::assertLessThan($removeDatabasePosition, $validatePosition);
    }

    public function testDockerfileGeneratesTheOpenApiSpecBeforeCompleting(): void
    {
        $dockerfile = $this->dockerfile();
        self::assertStringContainsString('php src/app.php --generate-openapi', $dockerfile);
        self::assertStringContainsString('COPY --chown=${APP_UID}:${APP_GID} public/ ./public/', $dockerfile);
    }

    public function testDeployCommitHashFeedsComposeBuildArgAndRuntimeEnvironment(): void
    {
        $script = $this->deployScript();
        $exportPosition = strpos($script, 'export SMOLCMS_COMMIT_HASH');
        $composePosition = strpos($script, 'up --build --detach');
        self::assertIsInt($exportPosition);
        self::assertIsInt($composePosition);
        self::assertLessThan($composePosition, $exportPosition);
        self::assertStringContainsString('SMOLCMS_COMMIT_HASH: "${SMOLCMS_COMMIT_HASH:-}"', $this->compose());
    }

    public function testComposeHasHealthcheckForHealthz(): void
    {
        $compose = $this->compose();
        self::assertStringContainsString('healthcheck:', $compose);
        self::assertStringContainsString('/healthz', $compose);
        self::assertStringContainsString('start_period:', $compose);
        self::assertStringContainsString('retries:', $compose);
    }

    public function testDeployTagsPreviousImageBeforeRebuilding(): void
    {
        $script = $this->deployScript();
        $tagPosition = strpos($script, 'docker tag smolcms:dev smolcms:dev-previous');
        $buildPosition = strpos($script, 'up --build --detach');
        self::assertIsInt($tagPosition);
        self::assertIsInt($buildPosition);
        self::assertLessThan($buildPosition, $tagPosition);
    }

    public function testNginxDoesNotForwardTheRawHostHeader(): void
    {
        $nginx = file_get_contents(dirname(__DIR__, 2) . '/docker/nginx.conf');
        self::assertIsString($nginx);
        self::assertStringNotContainsString(
            'fastcgi_param HTTP_HOST $http_host',
            $nginx,
            'the application must not trust the client-supplied Host header',
        );
    }

    public function testNginxServesGeneratedThumbnailsStaticallyAndKeepsProtectedImagesInternal(): void
    {
        foreach (['docker/nginx.conf', 'private/references/nginx.conf'] as $path) {
            $configuration = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
            self::assertIsString($configuration);
            self::assertStringContainsString(
                'location ~ "^/public/img/thumb/[0-9a-f]{2}/[0-9a-f]{64}[.]avif$" {',
                $configuration,
                $path,
            );
            self::assertStringNotContainsString('/internal/img/thumb/', $configuration, $path);
            self::assertStringNotContainsString('location ^~ /public/img/thumb/', $configuration, $path);
            self::assertMatchesRegularExpression(
                '#location ~ "\^/public/img/thumb\(\?:/\|\$\)" \{\s*return 404;#',
                $configuration,
                $path,
            );
            self::assertStringContainsString('location ^~ /internal/img/sample/', $configuration, $path);
            self::assertStringContainsString('location ^~ /internal/img/dl/', $configuration, $path);
        }
    }

    public function testImageShipsTheNginxSecurityHeaderSnippet(): void
    {
        $root = dirname(__DIR__, 2);
        $dockerfile = file_get_contents($root . '/docker/Dockerfile');
        $dockerignore = file_get_contents($root . '/docker/Dockerfile.dockerignore');
        self::assertIsString($dockerfile);
        self::assertIsString($dockerignore);
        self::assertStringContainsString(
            'COPY docker/nginx-security-headers.conf /etc/nginx/nginx-security-headers.conf',
            $dockerfile,
        );
        self::assertStringContainsString('!docker/nginx-security-headers.conf', $dockerignore);
    }

    public function testComposerDependenciesArePinnedInsideTheImageBuild(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertStringContainsString(
            'COPY composer.json composer.lock ./',
            $this->dockerfile(),
        );

        foreach (['/docker/Dockerfile.dockerignore', '/.dockerignore'] as $ignoreFile) {
            $dockerignore = file_get_contents($root . $ignoreFile);
            self::assertIsString($dockerignore);
            self::assertStringNotContainsString(
                'composer.lock',
                $dockerignore,
                "$ignoreFile must not exclude the tracked lock file.",
            );
        }
    }

    public function testOnlyTheDevelopmentImageTargetIsShipped(): void
    {
        $root = dirname(__DIR__, 2);
        $dockerfile = $this->dockerfile();
        self::assertStringContainsString('FROM app-base AS dev', $dockerfile);
        self::assertStringNotContainsString('AS prod', $dockerfile);
        self::assertStringContainsString('target: dev', $this->compose());
        self::assertFileDoesNotExist($root . '/docker/php-prod.ini');

        $dockerignore = file_get_contents($root . '/docker/Dockerfile.dockerignore');
        self::assertIsString($dockerignore);
        self::assertStringNotContainsString('php-prod.ini', $dockerignore);
    }

    public function testShippedDocsDoNotReferenceTheRemovedProdImageTarget(): void
    {
        $root = dirname(__DIR__, 2);
        $documents = [
            $root . '/README.adoc',
            $root . '/docker/README.md',
            ...(glob($root . '/docs/*.adoc') ?: []),
            ...(glob($root . '/docs/api/*.adoc') ?: []),
        ];

        foreach (array_unique($documents) as $document) {
            $contents = file_get_contents($document);
            self::assertIsString($contents);
            self::assertDoesNotMatchRegularExpression(
                '/`prod`(?:\s+image)?\s+target/i',
                $contents,
                "$document still references the removed prod image target.",
            );
        }
    }

    public function testDockerIgnoreHasNoStaleEntrypointReference(): void
    {
        $dockerignore = file_get_contents(dirname(__DIR__, 2) . '/.dockerignore');
        self::assertIsString($dockerignore);
        self::assertStringNotContainsString('docker/init-db.php', $dockerignore);
        self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/docker/init-db.php');
    }

    public function testPhpIniLeavesDisplayErrorsToTheApplicationDebugFlag(): void
    {
        $ini = file_get_contents(dirname(__DIR__, 2) . '/docker/php-dev.ini');
        self::assertIsString($ini);
        self::assertDoesNotMatchRegularExpression(
            '/^display_errors\s*=/m',
            $ini,
            'display_errors is derived from APP_DEBUG in src/app.php, not from the ini file.',
        );

        $entrypoint = file_get_contents(dirname(__DIR__, 2) . '/src/app.php');
        self::assertIsString($entrypoint);
        self::assertStringContainsString("ini_set('display_errors', APP_DEBUG ? '1' : '0');", $entrypoint);
    }
}
