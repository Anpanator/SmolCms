<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Persistence\ProjectStateEntity;
use SmolCms\Data\Persistence\TaskCommentDecisionOptionEntity;
use SmolCms\Service\Project\PositionHelper;
use SmolCms\TestUtils\SimpleTestCase;

class PositionHelperTest extends SimpleTestCase
{
    public function testReturnsMinimumPositionWhenNoItemExceedsIt(): void
    {
        self::assertSame(0, PositionHelper::next([]));
        self::assertSame(1, PositionHelper::next([], 1));
        self::assertSame(5, PositionHelper::next([
            new ProjectStateEntity(null, 1, 'First', ProjectStateKind::CUSTOM, 2),
        ], 5));
    }

    public function testReturnsOnePastHighestExistingPosition(): void
    {
        self::assertSame(8, PositionHelper::next([
            new ProjectStateEntity(null, 1, 'First', ProjectStateKind::CUSTOM, 3),
            new ProjectStateEntity(null, 1, 'Second', ProjectStateKind::CUSTOM, 7),
            new ProjectStateEntity(null, 1, 'Third', ProjectStateKind::CUSTOM, 5),
        ], 1));
    }

    public function testSupportsZeroBasedDecisionOptionPositions(): void
    {
        self::assertSame(6, PositionHelper::next([
            new TaskCommentDecisionOptionEntity(null, 1, 'First', null, 0),
            new TaskCommentDecisionOptionEntity(null, 1, 'Later', 'Text', 5),
        ]));
    }
}
