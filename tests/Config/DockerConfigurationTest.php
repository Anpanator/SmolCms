<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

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
}
