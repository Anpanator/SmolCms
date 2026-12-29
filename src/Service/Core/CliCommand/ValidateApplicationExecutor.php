<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Core\ApplicationValidator;

final readonly class ValidateApplicationExecutor implements CliCommandExecutor
{
    public function __construct(
        private ApplicationValidator $applicationValidator,
    ) {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::VALIDATE_APPLICATION;
    }

    public function helptext(): string
    {
        return 'Validate every route handler and build the complete configured service and controller graph.';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $this->applicationValidator->validate();
        echo "Application validation passed.\n";
    }
}
