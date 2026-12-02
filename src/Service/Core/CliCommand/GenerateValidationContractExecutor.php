<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Validation\ValidationContract;

final readonly class GenerateValidationContractExecutor implements CliCommandExecutor
{
    private const string MODULE_PATH = ROOT_DIR . '/public/js/validationContract.js';

    public function __construct(
        private FileSystemAccessService $fileSystemAccessService,
        private ValidationContract      $validationContract,
    )
    {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::GENERATE_VALIDATION_CONTRACT;
    }

    public function helptext(): string
    {
        return 'Regenerate public/js/validationContract.js from the request validation attributes.';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $this->fileSystemAccessService->writeFile(self::MODULE_PATH, $this->validationContract->toModuleSource());
        echo "Wrote " . self::MODULE_PATH . "\n";
    }
}
