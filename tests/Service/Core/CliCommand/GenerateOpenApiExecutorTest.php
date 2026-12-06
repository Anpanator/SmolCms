<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Core\CliCommand\GenerateOpenApiExecutor;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\OpenApi\ProjectOpenApiGenerator;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class GenerateOpenApiExecutorTest extends SimpleTestCase
{
    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    private ProjectOpenApiGenerator $generator;
    private GenerateOpenApiExecutor $executor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->generator = new ProjectOpenApiGenerator(new RoutingConfiguration());
        $this->executor = new GenerateOpenApiExecutor($this->fileSystemAccessService, $this->generator);
    }

    public function testHandlesTheGenerateOpenApiFlag(): void
    {
        $this->fileSystemAccessService
            ->expects($this->never())
            ->method('writeFile');

        self::assertSame(CliCommandFlag::GENERATE_OPENAPI, $this->executor->handles());
        self::assertStringContainsString('public/openapi/projects.json', $this->executor->helptext());
    }

    public function testExecuteWritesTheGeneratedSpec(): void
    {
        $this->fileSystemAccessService
            ->expects($this->once())
            ->method('writeFile')
            ->with(GenerateOpenApiExecutor::SPEC_PATH, $this->generator->toJson());
        $this->fileSystemAccessService
            ->expects($this->once())
            ->method('ensureDirectory')
            ->with(dirname(GenerateOpenApiExecutor::SPEC_PATH))
            ->seal();

        $this->expectOutputString('Wrote ' . GenerateOpenApiExecutor::SPEC_PATH . "\n");
        $this->executor->execute([]);
    }

    public function testExecuteWritesAReadableSpecAndLeavesTheWorkspaceClean(): void
    {
        $path = GenerateOpenApiExecutor::SPEC_PATH;
        $original = is_file($path) ? file_get_contents($path) : null;
        self::assertTrue($original !== false);
        $this->fileSystemAccessService
            ->expects($this->never())
            ->method('writeFile');

        $executor = new GenerateOpenApiExecutor(
            new FileSystemAccessService(dirname($path)),
            $this->generator,
        );

        try {
            $this->expectOutputString('Wrote ' . $path . "\n");
            $executor->execute([]);

            self::assertFileExists($path);
            $written = file_get_contents($path);
            self::assertIsString($written);
            self::assertSame($this->generator->toJson(), $written);
            $decoded = json_decode($written, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('3.0.3', $decoded['openapi']);
        } finally {
            if (is_string($original)) {
                file_put_contents($path, $original);
            } elseif (is_file($path)) {
                unlink($path);
            }
        }

        if (is_string($original)) {
            self::assertSame($original, file_get_contents($path));
        } else {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testDockerBuildGeneratesTheSpecBeforeCompleting(): void
    {
        $this->fileSystemAccessService
            ->expects($this->never())
            ->method('writeFile');
        $dockerfile = file_get_contents(ROOT_DIR . '/docker/Dockerfile');
        self::assertIsString($dockerfile);
        self::assertStringContainsString('php src/app.php --generate-openapi', $dockerfile);
        self::assertStringContainsString('COPY --chown=${APP_UID}:${APP_GID} public/ ./public/', $dockerfile);
    }
}
