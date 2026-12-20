<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Project\TaskService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;

final class SuggestServiceTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;

    #[Autowire]
    private ProjectService $projectService;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private UserService $userService;

    public function testProjectQueryPreservesNoQueryBehaviorAndFoldsUnicodeAndLiteralWildcards(): void
    {
        $ownerId = $this->login('project-owner');
        $memberId = $this->login('project-member');
        $strangerId = $this->login('project-stranger');
        $esszett = $this->createProjectFixture($ownerId, 'PLA', name: 'Straße 100%_ Alpha');
        $plainS = $this->createProjectFixture($ownerId, 'PLB', name: 'Strasse 100x_ Beta');
        $nameOnly = $this->createProjectFixture($ownerId, 'STRAS', name: 'Other');
        $shared = $this->createProjectFixture($ownerId, 'PLS', name: 'Shared Straße');
        $this->addProjectMemberFixture(IdTestUtils::requireId($shared['project']->getId()), $memberId);

        $ownerList = $this->projectService->listVisibleProjects($ownerId);
        self::assertSame($ownerList, $this->projectService->listVisibleProjects($ownerId, null));
        self::assertCount(4, $ownerList['owned']);
        self::assertSame([], $ownerList['assigned']);

        $folded = $this->projectService->listVisibleProjects($ownerId, '  STRASSE  ');
        $foldedIds = array_column($folded['owned'], 'id');
        sort($foldedIds);
        $expectedIds = [
            IdTestUtils::requireId($esszett['project']->getId()),
            IdTestUtils::requireId($plainS['project']->getId()),
            IdTestUtils::requireId($shared['project']->getId()),
        ];
        sort($expectedIds);
        self::assertSame($expectedIds, $foldedIds);
        self::assertNotContains(IdTestUtils::requireId($nameOnly['project']->getId()), $foldedIds);

        $literal = $this->projectService->listVisibleProjects($ownerId, '100%_');
        self::assertSame(
            [IdTestUtils::requireId($esszett['project']->getId())],
            array_column($literal['owned'], 'id'),
            'LIKE wildcards in the query must remain literal.',
        );

        $memberList = $this->projectService->listVisibleProjects($memberId, 'strasse');
        self::assertSame([], $memberList['owned']);
        self::assertSame(
            [IdTestUtils::requireId($shared['project']->getId())],
            array_column($memberList['assigned'], 'id'),
        );
        self::assertSame(
            ['owned' => [], 'assigned' => []],
            $this->projectService->listVisibleProjects($strangerId, 'strasse'),
        );

        foreach (['', ' ', 'ab', str_repeat('x', 101)] as $invalidQuery) {
            try {
                $this->projectService->listVisibleProjects($ownerId, $invalidQuery);
                self::fail('An invalid project query was accepted: ' . $invalidQuery);
            } catch (BadRequestException) {
                self::assertTrue(true);
            }
        }
    }

    public function testProjectQueryLimitsFiveGloballyBeforeSplittingOwnedAndAssigned(): void
    {
        $actorId = $this->login('limit-actor');
        $otherOwnerId = $this->login('limit-other-owner');
        foreach ([2, 4, 6] as $number) {
            $this->createProjectFixture(
                $actorId,
                'OWN' . $number,
                name: sprintf('Match %02d', $number),
            );
        }
        foreach ([1, 3, 5, 7] as $number) {
            $project = $this->createProjectFixture(
                $otherOwnerId,
                'ASH' . $number,
                name: sprintf('Match %02d', $number),
            );
            $this->addProjectMemberFixture(IdTestUtils::requireId($project['project']->getId()), $actorId);
        }

        $unfiltered = $this->projectService->listVisibleProjects($actorId);
        self::assertCount(3, $unfiltered['owned']);
        self::assertCount(4, $unfiltered['assigned']);

        $limited = $this->projectService->listVisibleProjects($actorId, 'match');
        self::assertSame(
            ['Match 02', 'Match 04'],
            array_column($limited['owned'], 'name'),
        );
        self::assertSame(
            ['Match 01', 'Match 03', 'Match 05'],
            array_column($limited['assigned'], 'name'),
            'The five-row limit applies across both shapes, not independently to each.',
        );
        self::assertCount(5, [...$limited['owned'], ...$limited['assigned']]);
    }

    public function testTaskSuggestUsesOnlyVisibleMembershipsAndReturnsSafeOrderedLabels(): void
    {
        $ownerId = $this->login('task-owner');
        $memberId = $this->login('task-member');
        $strangerId = $this->login('task-stranger');
        $hidden = $this->createProjectFixture($ownerId, 'HID', name: 'Alpha Hidden');
        $visible = $this->createProjectFixture($ownerId, 'VIS', name: 'Zulu Visible');
        $alphaVisible = $this->createProjectFixture($ownerId, 'ALP', name: 'Alpha Visible');
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());
        $visibleProjectId = IdTestUtils::requireId($visible['project']->getId());
        $alphaProjectId = IdTestUtils::requireId($alphaVisible['project']->getId());
        $this->addProjectMemberFixture($visibleProjectId, $memberId);
        $this->addProjectMemberFixture($alphaProjectId, $memberId);

        $shared = $this->createTaskFixture('Straße 100%_', 5);
        $sharedId = IdTestUtils::requireId($shared->getId());
        $this->addTaskToProjectFixture($hiddenProjectId, $sharedId, $hidden['states']['TODO']->getId(), 'HID-1');
        $this->addTaskToProjectFixture($visibleProjectId, $sharedId, $visible['states']['TODO']->getId(), 'VIS-1');
        $this->addTaskToProjectFixture($alphaProjectId, $sharedId, $alphaVisible['states']['TODO']->getId(), 'ALP-1');
        $other = $this->createTaskFixture('Strasse 100x_ other', 5);
        $otherId = IdTestUtils::requireId($other->getId());
        $this->addTaskToProjectFixture($visibleProjectId, $otherId, $visible['states']['TODO']->getId(), 'VIS-2');
        $hiddenOnly = $this->createTaskFixture('Hidden secret', 5);
        $this->addTaskToProjectFixture(
            $hiddenProjectId,
            IdTestUtils::requireId($hiddenOnly->getId()),
            $hidden['states']['TODO']->getId(),
            'HID-2',
        );

        $memberResult = $this->taskService->suggest($memberId, 'STRASSE');
        $memberIds = array_column($memberResult['tasks'], 'id');
        sort($memberIds);
        self::assertSame([$sharedId, $otherId], $memberIds);
        $sharedResult = $memberResult['tasks'][0];
        self::assertSame(['id', 'title', 'projects'], array_keys($sharedResult));
        self::assertSame(
            ['projectId', 'projectName', 'projectIdValue'],
            array_keys($sharedResult['projects'][0]),
        );
        self::assertSame(
            [
                ['projectId' => $alphaProjectId, 'projectName' => 'Alpha Visible', 'projectIdValue' => 'ALP-1'],
                ['projectId' => $visibleProjectId, 'projectName' => 'Zulu Visible', 'projectIdValue' => 'VIS-1'],
            ],
            $sharedResult['projects'],
            'Hidden memberships and all non-label task data must stay out of the projection.',
        );

        self::assertSame(
            [$sharedId],
            array_column($this->taskService->suggest($memberId, '100%_')['tasks'], 'id'),
        );
        self::assertSame(
            [$otherId],
            array_column($this->taskService->suggest($memberId, '100x_')['tasks'], 'id'),
        );
        self::assertSame(
            [$sharedId],
            array_column($this->taskService->suggest($memberId, 'vis-1')['tasks'], 'id'),
        );
        self::assertSame(
            [$sharedId],
            array_column($this->taskService->suggest($memberId, 'alp-1')['tasks'], 'id'),
            'Alternative visible Project IDs still produce one row per task.',
        );
        self::assertSame(
            [],
            $this->taskService->suggest($memberId, 'hid-1')['tasks'],
            'A hidden membership must not make its Project ID searchable.',
        );
        self::assertSame([], $this->taskService->suggest($memberId, 'hidden')['tasks']);
        self::assertSame([], $this->taskService->suggest($strangerId, 'strasse')['tasks']);

        $ownerResult = $this->taskService->suggest($ownerId, 'hid-1');
        self::assertSame([$sharedId], array_column($ownerResult['tasks'], 'id'));
        self::assertSame(
            ['Alpha Hidden', 'Alpha Visible', 'Zulu Visible'],
            array_column($ownerResult['tasks'][0]['projects'], 'projectName'),
        );
    }

    public function testTaskSuggestLimitsFiveAndUsesTitleThenIdOrder(): void
    {
        $ownerId = $this->login('task-limit-owner');
        $project = $this->createProjectFixture($ownerId, 'LMT', name: 'Limit');
        $second = $this->createProjectFixture($ownerId, 'LLT', name: 'A Second');
        $projectId = IdTestUtils::requireId($project['project']->getId());
        $secondProjectId = IdTestUtils::requireId($second['project']->getId());
        $titles = [
            'Zulu needle',
            'Alpha needle',
            'Echo needle',
            'Beta needle',
            'Delta needle',
            'Charlie needle',
            'Foxtrot needle',
        ];
        $idsByTitle = [];
        foreach ($titles as $index => $title) {
            $task = $this->createTaskFixture($title, 5);
            $taskId = IdTestUtils::requireId($task->getId());
            $idsByTitle[$title] = $taskId;
            $sequence = $index + 1;
            $this->addTaskToProjectFixture(
                $projectId,
                $taskId,
                $project['states']['TODO']->getId(),
                'LMT-' . $sequence,
            );
            $this->addTaskToProjectFixture(
                $secondProjectId,
                $taskId,
                $second['states']['TODO']->getId(),
                'LLT-' . $sequence,
            );
        }

        $expectedTitles = ['Alpha needle', 'Beta needle', 'Charlie needle', 'Delta needle', 'Echo needle'];
        $expectedIds = array_map(static fn(string $title): int => $idsByTitle[$title], $expectedTitles);
        foreach (['needle', 'lmt'] as $query) {
            $result = $this->taskService->suggest($ownerId, $query);
            self::assertSame($expectedIds, array_column($result['tasks'], 'id'), $query);
            self::assertCount(5, $result['tasks']);
            foreach ($result['tasks'] as $suggestion) {
                self::assertCount(2, $suggestion['projects'], 'A shared task must still appear only once.');
            }
        }

        $firstDuplicate = $this->createTaskFixture('Same needle', 5);
        $secondDuplicate = $this->createTaskFixture('Same needle', 5);
        foreach ([$firstDuplicate, $secondDuplicate] as $index => $task) {
            $this->addTaskToProjectFixture(
                $projectId,
                IdTestUtils::requireId($task->getId()),
                $project['states']['TODO']->getId(),
                'LMT-' . ($index + 8),
            );
        }
        self::assertSame(
            [IdTestUtils::requireId($firstDuplicate->getId()), IdTestUtils::requireId($secondDuplicate->getId())],
            array_column($this->taskService->suggest($ownerId, 'same')['tasks'], 'id'),
            'Equal folded titles use numeric task ID as the deterministic tie-breaker.',
        );

        foreach (['', ' ', 'ab', str_repeat('x', 256)] as $invalidQuery) {
            try {
                $this->taskService->suggest($ownerId, $invalidQuery);
                self::fail('An invalid task suggestion query was accepted.');
            } catch (ProjectTaskValidationException) {
                self::assertTrue(true);
            }
        }
    }

    private function login(string $suffix): int
    {
        $loginName = 'suggest-service-' . $suffix . '-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Suggest Service User');
        return IdTestUtils::requireId($this->userService->findOneByLoginName($loginName)?->getId());
    }
}
