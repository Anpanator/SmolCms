<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\OpenApi\ProjectOpenApiGenerator;

final readonly class GenerateOpenApiExecutor implements CliCommandExecutor
{
    public const string SPEC_PATH = ROOT_DIR . '/public/openapi/projects.json';

    public function __construct(
        private FileSystemAccessService $fileSystemAccessService,
        private ProjectOpenApiGenerator $projectOpenApiGenerator,
    )
    {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::GENERATE_OPENAPI;
    }

    public function helptext(): string
    {
        return 'Regenerate public/openapi/projects.json from the project route table and request classes.';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $this->fileSystemAccessService->ensureDirectory(dirname(self::SPEC_PATH));
        $this->fileSystemAccessService->writeFile(
            self::SPEC_PATH,
            $this->projectOpenApiGenerator->toJson(),
        );
        echo 'Wrote ' . self::SPEC_PATH . "\n";
    }
}
