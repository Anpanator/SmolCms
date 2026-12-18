<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use Closure;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Project\ProjectCleanupService;

/** Operator-only whole-project cleanup; the caller must verify a backup first. */
final class ProjectCleanupExecutor implements CliCommandExecutor
{
    private Closure $confirmationInputReader;

    public function __construct(private ProjectCleanupService $projectCleanupService)
    {
        $this->confirmationInputReader = static fn(): string|false => fgets(STDIN);
    }

    /** Injects confirmation input for tests. */
    public function setConfirmationInputReader(Closure $confirmationInputReader): void
    {
        $this->confirmationInputReader = $confirmationInputReader;
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::DELETE_PROJECTS;
    }

    public function helptext(): string
    {
        return 'Delete whole project units after verifying a backup. Usage: --delete-projects <id>[,<id>...]';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $projectIds = $this->parseProjectIds($arguments);
        if ($projectIds === null) {
            echo "Usage: --delete-projects <id>[,<id>...]\n";
            return;
        }

        if (!$noconfirm) {
            echo 'Delete whole project units: ' . implode(', ', $projectIds) . "\n";
            echo "This removes their tasks and dependent rows. Proceed? [y/N] ";
            $input = trim((string)($this->confirmationInputReader)());
            if (strtolower($input) !== 'y') {
                echo "Aborted.\n";
                return;
            }
        }

        $result = $this->projectCleanupService->deleteWholeProjects($projectIds);
        echo sprintf(
            "Deleted %d project unit(s), %d task(s), and %d membership(s).\n",
            $result['projects'],
            $result['tasks'],
            $result['memberships'],
        );
    }

    /** @return list<int>|null */
    private function parseProjectIds(array $arguments): ?array
    {
        $projectIds = [];
        foreach ($arguments as $argument) {
            foreach (explode(',', (string)$argument) as $value) {
                $value = trim($value);
                if ($value === '' || !ctype_digit($value) || (int)$value < 1) {
                    return null;
                }
                $projectIds[] = (int)$value;
            }
        }
        if ($projectIds === []) {
            return null;
        }

        return array_values(array_unique($projectIds));
    }
}
