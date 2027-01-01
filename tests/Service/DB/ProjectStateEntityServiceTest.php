<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use SmolCms\Service\DB\ProjectStateEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\UserFixtureTrait;

class ProjectStateEntityServiceTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    #[Autowire]
    private ProjectStateEntityService $projectStateEntityService;

    public function testFindByIdsReturnsStatesKeyedByIdAndOmitsMissingIds(): void
    {
        $owner = $this->createUserFixture('state-batch-owner', 'State Owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $firstProject = $this->createProjectFixture($ownerId, 'ST1');
        $secondProject = $this->createProjectFixture($ownerId, 'ST2');
        $todoId = IdTestUtils::requireId($firstProject['states']['TODO']->getId());
        $wipId = IdTestUtils::requireId($secondProject['states']['WIP']->getId());

        $states = $this->projectStateEntityService->findByIds([$wipId, $todoId, $todoId, 999_999]);

        self::assertCount(2, $states);
        self::assertArrayHasKey($todoId, $states);
        self::assertArrayHasKey($wipId, $states);
        self::assertSame($firstProject['project']->getId(), $states[$todoId]->getProjectId());
        self::assertSame($secondProject['project']->getId(), $states[$wipId]->getProjectId());
        self::assertSame([], $this->projectStateEntityService->findByIds([]));
    }
}
