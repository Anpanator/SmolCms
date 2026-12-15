<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use PDO;
use SmolCms\Data\Persistence\TaskCommentDecisionEntity;
use SmolCms\Data\Persistence\TaskCommentDecisionOptionEntity;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\TaskCommentEntityService;

readonly class RacingTaskCommentEntityService extends TaskCommentEntityService
{
    public function __construct(
        PDO                              $pdo,
        CaseConverter                    $caseConverter,
        QueryBuilder                     $queryBuilder,
        EntityAttributeProcessor         $entityAttributeProcessor,
        private TaskCommentDecisionRaceHook $hook,
    ) {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    public function findDecisionForComment(int $commentId): ?TaskCommentDecisionEntity
    {
        $decision = parent::findDecisionForComment($commentId);
        $this->hook->runAfterRead('decision');
        return $decision;
    }

    /** @return list<TaskCommentDecisionOptionEntity> */
    public function findOptionsForDecision(int $decisionId): array
    {
        $options = parent::findOptionsForDecision($decisionId);
        $this->hook->runAfterRead('options');
        return $options;
    }
}
