<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use PDO;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\QueryBuilder;

readonly class RacingProjectTaskEntityService extends ProjectTaskEntityService
{
    public function __construct(
        PDO                      $pdo,
        CaseConverter            $caseConverter,
        QueryBuilder             $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private TaskMembershipRaceHook $hook,
    ) {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    public function countForTask(int $taskId): int
    {
        $count = parent::countForTask($taskId);
        $this->hook->runAfterCountForTask($taskId);
        return $count;
    }
}
