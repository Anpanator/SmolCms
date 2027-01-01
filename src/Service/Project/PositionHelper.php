<?php

declare(strict_types=1);

namespace SmolCms\Service\Project;

use SmolCms\Data\Persistence\ProjectStateEntity;
use SmolCms\Data\Persistence\ProjectTaskFieldEntity;
use SmolCms\Data\Persistence\TaskCommentDecisionOptionEntity;

/**
 * Next-position calculation shared by ordered project records: states,
 * dynamic fields, and decision options.
 */
final class PositionHelper
{
    private function __construct()
    {
    }

    /**
     * @param iterable<ProjectStateEntity|ProjectTaskFieldEntity|TaskCommentDecisionOptionEntity> $items
     */
    public static function next(iterable $items, int $minimumPosition = 0): int
    {
        $nextPosition = $minimumPosition;
        foreach ($items as $item) {
            $nextPosition = max($nextPosition, $item->getPosition() + 1);
        }
        return $nextPosition;
    }
}
