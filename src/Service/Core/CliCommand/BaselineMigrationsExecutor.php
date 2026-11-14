<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use SmolCms\Data\Constant\CliCommandFlag;

/**
 * Explicit repair for a deployed database whose migration ledger predates the
 * flattened schema baseline. Delegates to MigrationsExecutor so both commands
 * share the ledger and checksum rules.
 */
final readonly class BaselineMigrationsExecutor implements CliCommandExecutor
{
    public function __construct(
        private MigrationsExecutor $migrationsExecutor,
    ) {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::BASELINE_MIGRATIONS;
    }

    public function helptext(): string
    {
        return 'Record baseline migrations for a legacy database without executing their DDL.';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $this->migrationsExecutor->baseline();
    }
}
