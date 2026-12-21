<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Audit\AuditActionLabelContract;
use SmolCms\Service\File\FileSystemAccessService;

final readonly class GenerateAuditActionLabelsExecutor implements CliCommandExecutor
{
    private const string MODULE_PATH = ROOT_DIR . '/public/js/auditActionLabels.js';

    public function __construct(
        private FileSystemAccessService $fileSystemAccessService,
        private AuditActionLabelContract $auditActionLabelContract,
    )
    {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::GENERATE_AUDIT_ACTION_LABELS;
    }

    public function helptext(): string
    {
        return 'Regenerate public/js/auditActionLabels.js from the AuditActionType labels.';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $this->fileSystemAccessService->writeFile(self::MODULE_PATH, $this->auditActionLabelContract->toModuleSource());
        echo "Wrote " . self::MODULE_PATH . "\n";
    }
}
