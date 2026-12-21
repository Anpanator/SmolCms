<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;

class TaskProjectIdentifierControllerTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;

    public function testTaskCrudMembershipDependenciesAndStateAcceptProjectIds(): void
    {
        $ownerId = $this->loginTaskUser('project-id-crud');
        $projectA = $this->createProjectFixture($ownerId, 'PJA', nextTaskNumber: 7);
        $projectB = $this->createProjectFixture($ownerId, 'PJB', nextTaskNumber: 4);
        $projectAId = IdTestUtils::requireId($projectA['project']->getId());
        $projectBId = IdTestUtils::requireId($projectB['project']->getId());

        $blocker = $this->createTaskViaApi('Blocker task', [$projectAId]);
        $main = $this->createTaskViaApi('Main task', [$projectAId]);
        $blockerId = $blocker['id'];
        $mainId = $main['id'];
        $blockerProjectId = $blocker['projects'][0]['projectIdValue'];
        $mainProjectId = $main['projects'][0]['projectIdValue'];
        self::assertSame('PJA-7', $blockerProjectId);
        self::assertSame('PJA-8', $mainProjectId);

        $numericGet = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $mainId);
        $projectGet = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $mainProjectId);
        $caseVariantGet = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . strtolower($mainProjectId),
        );
        self::assertSame(HttpStatus::OK, $numericGet->getStatus());
        self::assertSame(HttpStatus::OK, $projectGet->getStatus());
        self::assertSame(HttpStatus::OK, $caseVariantGet->getStatus());
        self::assertSame($this->decode($numericGet), $this->decode($projectGet));
        self::assertSame($this->decode($numericGet), $this->decode($caseVariantGet));

        $patchedByProjectId = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . strtolower($mainProjectId),
            [
                'revision' => 1,
                'title' => 'Updated via Project ID',
                'priority' => 4,
            ],
        );
        self::assertSame(HttpStatus::OK, $patchedByProjectId->getStatus());
        $patchedDetail = $this->decode($patchedByProjectId);
        self::assertSame('Updated via Project ID', $patchedDetail['title']);
        self::assertSame(4, $patchedDetail['priority']);
        self::assertSame(2, $patchedDetail['revision']);

        $patchedNumerically = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $mainId,
            ['revision' => 2, 'title' => 'Updated via numeric ID'],
        );
        self::assertSame(HttpStatus::OK, $patchedNumerically->getStatus());
        self::assertSame(3, $this->decode($patchedNumerically)['revision']);
        self::assertSame(
            $this->decode($patchedNumerically),
            $this->decode($this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $mainProjectId,
            )),
        );

        $addedProject = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $mainProjectId . '/projects',
            ['projectId' => $projectBId],
        );
        self::assertSame(HttpStatus::OK, $addedProject->getStatus());
        $addedDetail = $this->decode($addedProject);
        self::assertCount(2, $addedDetail['projects']);
        $membershipsByProject = array_column($addedDetail['projects'], null, 'projectId');
        self::assertSame('PJB-4', $membershipsByProject[$projectBId]['projectIdValue']);

        $removedProject = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . strtolower($mainProjectId) . '/projects/remove',
            ['projectId' => $projectBId],
        );
        self::assertSame(HttpStatus::OK, $removedProject->getStatus());
        $removedDetail = $this->decode($removedProject);
        self::assertCount(1, $removedDetail['projects']);
        self::assertSame($projectAId, $removedDetail['projects'][0]['projectId']);

        $numericPathDependency = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $mainId . '/dependencies',
            ['dependsOnTaskId' => strtolower($blockerProjectId)],
        );
        self::assertSame(HttpStatus::OK, $numericPathDependency->getStatus());
        self::assertSame(
            [$blockerId],
            array_column($this->decode($numericPathDependency)['dependencies'], 'id'),
        );

        $projectPathNumericBodyRemoval = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $mainProjectId . '/dependencies/remove',
            ['dependsOnTaskId' => $blockerId],
        );
        self::assertSame(HttpStatus::OK, $projectPathNumericBodyRemoval->getStatus());
        self::assertSame([], $this->decode($projectPathNumericBodyRemoval)['dependencies']);

        $projectPathProjectBodyDependency = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $mainProjectId . '/dependencies',
            ['dependsOnTaskId' => $blockerProjectId],
        );
        self::assertSame(HttpStatus::OK, $projectPathProjectBodyDependency->getStatus());
        self::assertSame(
            [$blockerId],
            array_column($this->decode($projectPathProjectBodyDependency)['dependencies'], 'id'),
        );

        $projectPathProjectBodyRemoval = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . strtolower($mainProjectId) . '/dependencies/remove',
            ['dependsOnTaskId' => $blockerProjectId],
        );
        self::assertSame(HttpStatus::OK, $projectPathProjectBodyRemoval->getStatus());
        self::assertSame([], $this->decode($projectPathProjectBodyRemoval)['dependencies']);

        $wipStateId = IdTestUtils::requireId($projectA['states']['WIP']->getId());
        $transitioned = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectAId . '/tasks/' . strtolower($mainProjectId) . '/state',
            ['stateId' => $wipStateId],
        );
        self::assertSame(HttpStatus::OK, $transitioned->getStatus());
        $transitionedDetail = $this->decode($transitioned);
        self::assertSame($mainId, $transitionedDetail['id']);
        self::assertSame($wipStateId, $transitionedDetail['projects'][0]['stateId']);
        self::assertSame('WIP', $transitionedDetail['projects'][0]['stateName']);

        $dependent = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => 'Created with Project ID dependency',
            'priority' => 5,
            'projectIds' => [$projectAId],
            'dependencyIds' => [strtolower($mainProjectId)],
        ]);
        self::assertSame(HttpStatus::CREATED, $dependent->getStatus());
        $dependentDetail = $this->decode($dependent);
        $dependentProjectId = $dependentDetail['projects'][0]['projectIdValue'];
        self::assertSame('PJA-9', $dependentProjectId);
        self::assertSame(
            [$mainId],
            array_column($dependentDetail['dependencies'], 'id'),
        );

        $deleted = $this->simulateApiRequest(
            HttpMethod::DELETE,
            '/api/projects/tasks/' . strtolower($dependentProjectId),
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        foreach ([$dependentDetail['id'], $dependentProjectId] as $identifier) {
            $missing = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $identifier,
            );
            self::assertSame(HttpStatus::NOT_FOUND, $missing->getStatus());
            self::assertNull($missing->getContent());
        }
    }

    public function testCommentAndDecisionRoutesAcceptProjectIds(): void
    {
        $ownerId = $this->loginTaskUser('project-id-comments');
        $fixture = $this->createProjectFixture($ownerId, 'CMP', nextTaskNumber: 1);
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $task = $this->createTaskViaApi('Commented Project ID task', [$projectId]);
        $taskId = $task['id'];
        $projectIdValue = $task['projects'][0]['projectIdValue'];
        self::assertSame('CMP-1', $projectIdValue);

        $created = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . strtolower($projectIdValue) . '/comments',
            [
                'body' => 'Decision comment via Project ID',
                'decision' => ['type' => 'simple'],
            ],
        );
        self::assertSame(HttpStatus::CREATED, $created->getStatus());
        $comment = $this->decode($created);
        self::assertSame($taskId, $comment['taskId']);
        $commentId = $comment['id'];

        $numericList = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $taskId . '/comments',
        );
        $projectList = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $projectIdValue . '/comments',
        );
        self::assertSame(HttpStatus::OK, $numericList->getStatus());
        self::assertSame(HttpStatus::OK, $projectList->getStatus());
        self::assertSame(['comments' => [$comment]], $this->decode($numericList));
        self::assertSame($this->decode($numericList), $this->decode($projectList));

        $updated = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $projectIdValue . '/comments/' . $commentId,
            ['body' => 'Edited via Project ID'],
        );
        self::assertSame(HttpStatus::OK, $updated->getStatus());
        $updatedComment = $this->decode($updated);
        self::assertSame('Edited via Project ID', $updatedComment['body']);
        self::assertSame(
            $updatedComment,
            $this->decode($this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $projectIdValue . '/comments',
            ))['comments'][0],
        );

        $optionId = $comment['decision']['options'][0]['id'];
        $resolved = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . strtolower($projectIdValue)
                . '/comments/' . $commentId . '/decision',
            ['optionId' => $optionId],
        );
        self::assertSame(HttpStatus::OK, $resolved->getStatus());
        $resolvedComment = $this->decode($resolved);
        self::assertSame('decided', $resolvedComment['decision']['status']);
        self::assertSame($optionId, $resolvedComment['decision']['chosenOptionId']);

        $secondComment = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $taskId . '/comments',
            ['body' => 'Delete via Project ID'],
        );
        self::assertSame(HttpStatus::CREATED, $secondComment->getStatus());
        $secondCommentId = $this->decode($secondComment)['id'];

        $deleted = $this->simulateApiRequest(
            HttpMethod::DELETE,
            '/api/projects/tasks/' . $projectIdValue . '/comments/' . $secondCommentId,
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        $afterDelete = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $taskId . '/comments',
        ));
        self::assertCount(1, $afterDelete['comments']);
        self::assertSame($commentId, $afterDelete['comments'][0]['id']);
    }

    public function testProjectIdMutationsRequireRequestedMembershipVisibility(): void
    {
        $this->loginUser('visibility-owner', 'Visibility Owner');
        $owner = $this->sessionService->getUserData();
        self::assertNotNull($owner);
        $ownerId = $owner->id;
        $this->loginUser('visibility-member', 'Visibility Member');
        $member = $this->sessionService->getUserData();
        self::assertNotNull($member);
        $memberId = $member->id;
        $this->loginUser('visibility-stranger', 'Visibility Stranger');
        $stranger = $this->sessionService->getUserData();
        self::assertNotNull($stranger);
        $strangerId = $stranger->id;

        $visible = $this->createProjectFixture($ownerId, 'PVI', nextTaskNumber: 3);
        $hidden = $this->createProjectFixture($ownerId, 'PHI', nextTaskNumber: 5);
        $strangerProject = $this->createProjectFixture($strangerId, 'STG', nextTaskNumber: 1);
        $visibleProjectId = IdTestUtils::requireId($visible['project']->getId());
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());
        $strangerProjectId = IdTestUtils::requireId($strangerProject['project']->getId());
        $this->addProjectMemberFixture($visibleProjectId, $memberId);

        $this->loginUser('visibility-owner', 'Visibility Owner');
        $task = $this->createTaskViaApi('Shared visibility task', [$visibleProjectId]);
        $taskId = $task['id'];
        $visibleProjectValue = $task['projects'][0]['projectIdValue'];
        self::assertSame('PVI-3', $visibleProjectValue);
        $addedProject = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $visibleProjectValue . '/projects',
            ['projectId' => $hiddenProjectId],
        );
        self::assertSame(HttpStatus::OK, $addedProject->getStatus());
        $membershipsByProject = array_column(
            $this->decode($addedProject)['projects'],
            null,
            'projectId',
        );
        $hiddenProjectValue = $membershipsByProject[$hiddenProjectId]['projectIdValue'];
        self::assertSame('PHI-5', $hiddenProjectValue);

        $blocker = $this->createTaskViaApi('Member visible blocker', [$visibleProjectId]);
        $blockerId = $blocker['id'];
        $blockerProjectValue = $blocker['projects'][0]['projectIdValue'];
        self::assertSame('PVI-4', $blockerProjectValue);

        $decisionComment = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $visibleProjectValue . '/comments',
            [
                'body' => 'Owner decision',
                'decision' => ['type' => 'simple'],
            ],
        ));
        $decisionCommentId = $decisionComment['id'];
        $ordinaryComment = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $visibleProjectValue . '/comments',
            ['body' => 'Owner comment'],
        ));
        $ordinaryCommentId = $ordinaryComment['id'];

        $this->loginUser('visibility-member', 'Visibility Member');
        $memberNumeric = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $taskId,
        );
        $memberVisible = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $visibleProjectValue,
        );
        self::assertSame(HttpStatus::OK, $memberNumeric->getStatus());
        self::assertSame(HttpStatus::OK, $memberVisible->getStatus());
        self::assertSame($this->decode($memberNumeric), $this->decode($memberVisible));
        self::assertCount(1, $this->decode($memberNumeric)['projects']);
        self::assertSame(
            HttpStatus::OK,
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $visibleProjectValue . '/comments',
            )->getStatus(),
        );

        $hiddenRequests = [
            [HttpMethod::GET, '/api/projects/tasks/' . $hiddenProjectValue, []],
            [
                HttpMethod::PATCH,
                '/api/projects/tasks/' . $hiddenProjectValue,
                ['revision' => 1, 'title' => 'Hidden edit'],
            ],
            [HttpMethod::DELETE, '/api/projects/tasks/' . $hiddenProjectValue, []],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $hiddenProjectValue . '/projects',
                ['projectId' => $visibleProjectId],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $hiddenProjectValue . '/projects/remove',
                ['projectId' => $visibleProjectId],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $hiddenProjectValue . '/dependencies',
                ['dependsOnTaskId' => $blockerProjectValue],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $hiddenProjectValue . '/dependencies/remove',
                ['dependsOnTaskId' => $blockerProjectValue],
            ],
            [
                HttpMethod::POST,
                '/api/projects/' . $visibleProjectId . '/tasks/' . $hiddenProjectValue . '/state',
                ['stateId' => $visible['states']['WIP']->getId()],
            ],
            [HttpMethod::GET, '/api/projects/tasks/' . $hiddenProjectValue . '/comments', []],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $hiddenProjectValue . '/comments',
                ['body' => 'Hidden comment'],
            ],
            [
                HttpMethod::PATCH,
                '/api/projects/tasks/' . $hiddenProjectValue
                    . '/comments/' . $ordinaryCommentId,
                ['body' => 'Hidden edit'],
            ],
            [
                HttpMethod::DELETE,
                '/api/projects/tasks/' . $hiddenProjectValue
                    . '/comments/' . $ordinaryCommentId,
                [],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $hiddenProjectValue
                    . '/comments/' . $decisionCommentId . '/decision',
                ['customText' => 'Hidden decision'],
            ],
        ];
        foreach ($hiddenRequests as [$method, $path, $body]) {
            $response = $this->simulateApiRequest($method, $path, $body);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $method->value . ' ' . $path);
            self::assertNull($response->getContent(), $method->value . ' ' . $path);
        }
        $hiddenDependencyCreate = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => 'Hidden dependency create',
            'priority' => 5,
            'projectIds' => [$visibleProjectId],
            'dependencyIds' => [$hiddenProjectValue],
        ]);
        self::assertSame(HttpStatus::NOT_FOUND, $hiddenDependencyCreate->getStatus());
        self::assertNull($hiddenDependencyCreate->getContent());

        $this->loginUser('visibility-owner', 'Visibility Owner');
        $ownerDetail = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $hiddenProjectValue,
        ));
        self::assertSame('Shared visibility task', $ownerDetail['title']);
        self::assertSame(1, $ownerDetail['revision']);
        self::assertCount(2, $ownerDetail['projects']);
        self::assertSame([], $ownerDetail['dependencies']);
        $comments = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $visibleProjectValue . '/comments',
        ));
        self::assertCount(2, $comments['comments']);
        $commentsById = array_column($comments['comments'], null, 'id');
        self::assertSame('Owner comment', $commentsById[$ordinaryCommentId]['body']);
        self::assertSame('undecided', $commentsById[$decisionCommentId]['decision']['status']);
        self::assertSame(2, $this->searchTasks([])['total']);

        $this->loginUser('visibility-stranger', 'Visibility Stranger');
        $strangerBlocker = $this->createTaskViaApi('Stranger blocker', [$strangerProjectId]);
        self::assertSame('STG-1', $strangerBlocker['projects'][0]['projectIdValue']);
        $strangerRequests = [
            [HttpMethod::GET, '/api/projects/tasks/' . $visibleProjectValue, []],
            [
                HttpMethod::PATCH,
                '/api/projects/tasks/' . $visibleProjectValue,
                ['revision' => 1, 'title' => 'Stranger edit'],
            ],
            [HttpMethod::DELETE, '/api/projects/tasks/' . $visibleProjectValue, []],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $visibleProjectValue . '/projects',
                ['projectId' => $strangerProjectId],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $visibleProjectValue . '/projects/remove',
                ['projectId' => $strangerProjectId],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $visibleProjectValue . '/dependencies',
                ['dependsOnTaskId' => $blockerProjectValue],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $visibleProjectValue . '/dependencies/remove',
                ['dependsOnTaskId' => $blockerProjectValue],
            ],
            [
                HttpMethod::POST,
                '/api/projects/' . $strangerProjectId . '/tasks/' . $visibleProjectValue . '/state',
                ['stateId' => $strangerBlocker['projects'][0]['stateId']],
            ],
            [HttpMethod::GET, '/api/projects/tasks/' . $visibleProjectValue . '/comments', []],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $visibleProjectValue . '/comments',
                ['body' => 'Stranger comment'],
            ],
            [
                HttpMethod::PATCH,
                '/api/projects/tasks/' . $visibleProjectValue
                    . '/comments/' . $ordinaryCommentId,
                ['body' => 'Stranger edit'],
            ],
            [
                HttpMethod::DELETE,
                '/api/projects/tasks/' . $visibleProjectValue
                    . '/comments/' . $ordinaryCommentId,
                [],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/' . $visibleProjectValue
                    . '/comments/' . $decisionCommentId . '/decision',
                ['customText' => 'Stranger decision'],
            ],
        ];
        foreach ($strangerRequests as [$method, $path, $body]) {
            $response = $this->simulateApiRequest($method, $path, $body);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $method->value . ' ' . $path);
            self::assertNull($response->getContent(), $method->value . ' ' . $path);
        }
        $strangerDependencyCreate = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => 'Stranger dependency create',
            'priority' => 5,
            'projectIds' => [$strangerProjectId],
            'dependencyIds' => [$visibleProjectValue],
        ]);
        self::assertSame(HttpStatus::NOT_FOUND, $strangerDependencyCreate->getStatus());
        self::assertNull($strangerDependencyCreate->getContent());
        self::assertSame(1, $this->searchTasks([])['total']);
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $taskId,
            )->getStatus(),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $blockerId,
            )->getStatus(),
        );
    }

    public function testMalformedAndOverflowProjectIdsReturnEmptyNotFoundForAllTaskRoutes(): void
    {
        $ownerId = $this->loginTaskUser('project-id-malformed');
        $fixture = $this->createProjectFixture($ownerId, 'MAL', nextTaskNumber: 1);
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $task = $this->createTaskViaApi('Malformed identifier task', [$projectId]);
        $taskId = $task['id'];
        $todoStateId = IdTestUtils::requireId($fixture['states']['TODO']->getId());
        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);
        $routes = [
            [HttpMethod::GET, '/api/projects/tasks/%s', []],
            [HttpMethod::PATCH, '/api/projects/tasks/%s', ['revision' => 1, 'title' => 'x']],
            [HttpMethod::DELETE, '/api/projects/tasks/%s', []],
            [
                HttpMethod::POST,
                '/api/projects/tasks/%s/projects',
                ['projectId' => $projectId],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/%s/projects/remove',
                ['projectId' => $projectId],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/%s/dependencies',
                ['dependsOnTaskId' => $taskId],
            ],
            [
                HttpMethod::POST,
                '/api/projects/tasks/%s/dependencies/remove',
                ['dependsOnTaskId' => $taskId],
            ],
            [
                HttpMethod::POST,
                '/api/projects/' . $projectId . '/tasks/%s/state',
                ['stateId' => $todoStateId],
            ],
            [HttpMethod::GET, '/api/projects/tasks/%s/comments', []],
            [HttpMethod::POST, '/api/projects/tasks/%s/comments', ['body' => 'x']],
            [
                HttpMethod::PATCH,
                '/api/projects/tasks/%s/comments/1',
                ['body' => 'x'],
            ],
            [HttpMethod::DELETE, '/api/projects/tasks/%s/comments/1', []],
            [
                HttpMethod::POST,
                '/api/projects/tasks/%s/comments/1/decision',
                ['customText' => 'x'],
            ],
        ];
        foreach ([
            'abc',
            '0',
            '-1',
            '1.2',
            'MAL-',
            'MAL-0',
            'MAL-01',
            'MAL-1.2',
            'MAL-' . $overflow,
            $overflow,
            '999999',
            'MAL-999',
        ] as $identifier) {
            foreach ($routes as [$method, $pathPattern, $body]) {
                $path = sprintf($pathPattern, $identifier);
                $response = $this->simulateApiRequest($method, $path, $body);
                self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $method->value . ' ' . $path);
                self::assertNull($response->getContent(), $method->value . ' ' . $path);
            }
        }
    }

    public function testBodyTaskIdentifierValidationAndLookupErrors(): void
    {
        $ownerId = $this->loginTaskUser('project-id-body');
        $fixture = $this->createProjectFixture($ownerId, 'BOD', nextTaskNumber: 2);
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $blocker = $this->createTaskViaApi('Body blocker', [$projectId]);
        $target = $this->createTaskViaApi('Body target', [$projectId]);
        $blockerProjectId = $blocker['projects'][0]['projectIdValue'];
        $targetProjectId = $target['projects'][0]['projectIdValue'];
        self::assertSame('BOD-2', $blockerProjectId);
        self::assertSame('BOD-3', $targetProjectId);
        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);

        $dependencyPaths = [
            '/api/projects/tasks/' . $targetProjectId . '/dependencies',
            '/api/projects/tasks/' . $targetProjectId . '/dependencies/remove',
        ];
        foreach ($dependencyPaths as $path) {
            foreach ([
                null,
                '',
                'abc',
                'BOD-',
                'BOD-0',
                'BOD-02',
                'BOD-1.2',
                '0',
                '-1',
                '000',
                $overflow,
                'BOD-' . $overflow,
                0,
                -1,
            ] as $invalid) {
                $response = $this->simulateApiRequest(
                    HttpMethod::POST,
                    $path,
                    ['dependsOnTaskId' => $invalid],
                );
                self::assertSame(
                    HttpStatus::BAD_REQUEST,
                    $response->getStatus(),
                    $path . ' ' . var_export($invalid, true),
                );
                self::assertNull($response->getContent());
            }
            foreach (['BOD-999', '999999'] as $unknown) {
                $response = $this->simulateApiRequest(
                    HttpMethod::POST,
                    $path,
                    ['dependsOnTaskId' => $unknown],
                );
                self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $path . ' ' . $unknown);
                self::assertNull($response->getContent());
            }
        }

        $selfDependency = $this->simulateApiRequest(
            HttpMethod::POST,
            $dependencyPaths[0],
            ['dependsOnTaskId' => $targetProjectId],
        );
        self::assertSame(HttpStatus::CONFLICT, $selfDependency->getStatus());
        self::assertNull($selfDependency->getContent());
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::POST,
                $dependencyPaths[1],
                ['dependsOnTaskId' => $blockerProjectId],
            )->getStatus(),
        );

        foreach ([
            'abc',
            'BOD-',
            'BOD-0',
            'BOD-02',
            '0',
            '-1',
            '000',
            $overflow,
            'BOD-' . $overflow,
            0,
            -1,
        ] as $invalid) {
            $response = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
                'title' => 'Malformed dependency',
                'priority' => 5,
                'projectIds' => [$projectId],
                'dependencyIds' => [$invalid],
            ]);
            self::assertSame(
                HttpStatus::BAD_REQUEST,
                $response->getStatus(),
                var_export($invalid, true),
            );
            self::assertNull($response->getContent());
        }
        foreach (['BOD-999', '999999'] as $unknown) {
            $response = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
                'title' => 'Unknown dependency',
                'priority' => 5,
                'projectIds' => [$projectId],
                'dependencyIds' => [$unknown],
            ]);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $unknown);
            self::assertNull($response->getContent());
        }
        self::assertSame(2, $this->searchTasks([])['total']);
    }

    public function testTaskProjectIdRoutesRequireAuthentication(): void
    {
        $routes = [
            [HttpMethod::POST, '/api/projects/tasks'],
            [HttpMethod::GET, '/api/projects/tasks/search'],
            [HttpMethod::GET, '/api/projects/tasks/suggest'],
            [HttpMethod::GET, '/api/projects/tasks/AUTH-1'],
            [HttpMethod::PATCH, '/api/projects/tasks/AUTH-1'],
            [HttpMethod::DELETE, '/api/projects/tasks/AUTH-1'],
            [HttpMethod::POST, '/api/projects/tasks/AUTH-1/projects'],
            [HttpMethod::POST, '/api/projects/tasks/AUTH-1/projects/remove'],
            [HttpMethod::POST, '/api/projects/tasks/AUTH-1/dependencies'],
            [HttpMethod::POST, '/api/projects/tasks/AUTH-1/dependencies/remove'],
            [HttpMethod::POST, '/api/projects/1/tasks/AUTH-1/state'],
            [HttpMethod::GET, '/api/projects/tasks/AUTH-1/comments'],
            [HttpMethod::POST, '/api/projects/tasks/AUTH-1/comments'],
            [HttpMethod::PATCH, '/api/projects/tasks/AUTH-1/comments/1'],
            [HttpMethod::DELETE, '/api/projects/tasks/AUTH-1/comments/1'],
            [HttpMethod::POST, '/api/projects/tasks/AUTH-1/comments/1/decision'],
        ];

        foreach ($routes as [$method, $path]) {
            $response = $this->simulateApiRequest($method, $path, []);
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus(), $method->value . ' ' . $path);
            self::assertNull($response->getContent(), $method->value . ' ' . $path);
        }
    }
}
