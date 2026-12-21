<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;

class TaskCommentControllerTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;

    public function testTaskCommentsSupportCrudAndAuthorPermissions(): void
    {
        $ownerId = $this->loginTaskUser('comment-owner');
        $fixture = $this->createProjectFixture($ownerId, 'COM');
        $projectId = $fixture['project']->getId();
        $task = $this->createTaskViaApi('Commented task', [$projectId]);
        $taskId = $task['id'];
        $commentsPath = '/api/projects/tasks/' . $taskId . '/comments';

        $empty = $this->simulateApiRequest(HttpMethod::GET, $commentsPath);
        self::assertSame(HttpStatus::OK, $empty->getStatus());
        self::assertSame(['comments' => []], $this->decode($empty));

        $invalid = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, ['body' => '   ']);
        self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
        $tooLong = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, [
            'body' => str_repeat('x', TaskCommentService::MAX_BODY_LENGTH + 1),
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $tooLong->getStatus());
        $missingBody = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, []);
        self::assertSame(HttpStatus::BAD_REQUEST, $missingBody->getStatus());

        $created = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, [
            'body' => '  First comment  ',
        ]);
        self::assertSame(HttpStatus::CREATED, $created->getStatus());
        $comment = $this->decode($created);
        self::assertSame($taskId, $comment['taskId']);
        self::assertSame($ownerId, $comment['authorId']);
        self::assertSame('First comment', $comment['body']);
        self::assertTrue($comment['canEdit']);
        self::assertTrue($comment['canDelete']);
        self::assertFalse($comment['edited']);
        $commentId = $comment['id'];

        $listed = $this->decode($this->simulateApiRequest(HttpMethod::GET, $commentsPath));
        self::assertCount(1, $listed['comments']);
        self::assertSame($commentId, $listed['comments'][0]['id']);

        $updated = $this->simulateApiRequest(
            HttpMethod::PATCH,
            $commentsPath . '/' . $commentId,
            ['body' => 'Updated comment'],
        );
        self::assertSame(HttpStatus::OK, $updated->getStatus());
        $updatedComment = $this->decode($updated);
        self::assertSame('Updated comment', $updatedComment['body']);
        $reloadedComments = $this->decode($this->simulateApiRequest(HttpMethod::GET, $commentsPath));
        self::assertSame($updatedComment, $reloadedComments['comments'][0]);

        $deleted = $this->simulateApiRequest(
            HttpMethod::DELETE,
            $commentsPath . '/' . $commentId,
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        self::assertSame(
            [],
            $this->decode($this->simulateApiRequest(HttpMethod::GET, $commentsPath))['comments'],
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::DELETE,
                $commentsPath . '/' . $commentId,
            )->getStatus(),
        );

        $shared = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Shared comment'],
        ));
        $sharedId = $shared['id'];

        $memberId = $this->loginTaskUser('comment-member');
        $this->addProjectMemberFixture($projectId, $memberId);
        $memberView = $this->decode($this->simulateApiRequest(HttpMethod::GET, $commentsPath));
        self::assertFalse($memberView['comments'][0]['canEdit']);
        self::assertFalse($memberView['comments'][0]['canDelete']);
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateApiRequest(
                HttpMethod::PATCH,
                $commentsPath . '/' . $sharedId,
                ['body' => 'Hijacked'],
            )->getStatus(),
        );
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateApiRequest(
                HttpMethod::DELETE,
                $commentsPath . '/' . $sharedId,
            )->getStatus(),
        );

        $this->loginTaskUser('comment-stranger');
        foreach ([
            [HttpMethod::GET, $commentsPath, null],
            [HttpMethod::POST, $commentsPath, ['body' => 'Nope']],
            [HttpMethod::PATCH, $commentsPath . '/' . $sharedId, ['body' => 'Nope']],
            [HttpMethod::DELETE, $commentsPath . '/' . $sharedId, null],
        ] as [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params ?? []);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $path);
            self::assertNull($response->getContent(), $path);
        }

        foreach (['abc', '0', '-1'] as $malformedId) {
            self::assertSame(
                HttpStatus::NOT_FOUND,
                $this->simulateApiRequest(
                    HttpMethod::GET,
                    '/api/projects/tasks/' . $malformedId . '/comments',
                )->getStatus(),
            );
            self::assertSame(
                HttpStatus::NOT_FOUND,
                $this->simulateApiRequest(
                    HttpMethod::PATCH,
                    $commentsPath . '/' . $malformedId,
                    ['body' => 'Nope'],
                )->getStatus(),
            );
        }
    }

    public function testGetCommentsAcceptsNumericAndProjectIdLikeTaskLookup(): void
    {
        $ownerId = $this->loginTaskUser('comment-id-owner');
        $fixture = $this->createProjectFixture($ownerId, 'CID', nextTaskNumber: 7);
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $task = $this->createTaskViaApi('Project ID comments task', [$projectId]);
        $taskId = $task['id'];
        $commentsPath = '/api/projects/tasks/' . $taskId . '/comments';

        $created = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Lookup by project ID'],
        ));

        $numeric = $this->simulateApiRequest(HttpMethod::GET, $commentsPath);
        $byProjectId = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/CID-7/comments',
        );
        $caseVariant = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/cid-7/comments',
        );
        self::assertSame(HttpStatus::OK, $numeric->getStatus());
        self::assertSame(HttpStatus::OK, $byProjectId->getStatus());
        self::assertSame(HttpStatus::OK, $caseVariant->getStatus());
        $expected = ['comments' => [$created]];
        self::assertSame($expected, $this->decode($numeric));
        self::assertSame($expected, $this->decode($byProjectId));
        self::assertSame($expected, $this->decode($caseVariant));
    }

    public function testProjectIdCommentsLookupRequiresRequestedMembershipVisibility(): void
    {
        $this->loginUser('comment-id-owner', 'Comment Project Owner');
        $owner = $this->sessionService->getUserData();
        self::assertNotNull($owner);
        $ownerId = $owner->id;
        $this->loginUser('comment-id-member', 'Comment Project Member');
        $member = $this->sessionService->getUserData();
        self::assertNotNull($member);
        $memberId = $member->id;
        $this->loginUser('comment-id-other-owner', 'Other Comment Project Owner');
        $otherOwner = $this->sessionService->getUserData();
        self::assertNotNull($otherOwner);
        $otherOwnerId = $otherOwner->id;

        $visibleFixture = $this->createProjectFixture($ownerId, 'CVI');
        $hiddenFixture = $this->createProjectFixture($otherOwnerId, 'CHI');
        $visibleProjectId = IdTestUtils::requireId($visibleFixture['project']->getId());
        $hiddenProjectId = IdTestUtils::requireId($hiddenFixture['project']->getId());
        $task = $this->createTaskFixture('Shared comments task', 5);
        $taskId = IdTestUtils::requireId($task->getId());
        $this->addTaskToProjectFixture(
            $visibleProjectId,
            $taskId,
            $visibleFixture['states']['TODO']->getId(),
            'CVI-1',
        );
        $this->addTaskToProjectFixture(
            $hiddenProjectId,
            $taskId,
            $hiddenFixture['states']['TODO']->getId(),
            'CHI-1',
        );
        $this->addProjectMemberFixture($visibleProjectId, $memberId);

        $this->loginUser('comment-id-owner', 'Comment Project Owner');
        $createdResponse = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $taskId . '/comments',
            ['body' => 'Shared comment'],
        );
        self::assertSame(HttpStatus::CREATED, $createdResponse->getStatus());
        $created = $this->decode($createdResponse);
        $expected = ['comments' => [$created]];

        $ownerNumeric = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $taskId . '/comments',
        );
        $ownerByProjectId = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/CVI-1/comments',
        );
        self::assertSame(HttpStatus::OK, $ownerNumeric->getStatus());
        self::assertSame(HttpStatus::OK, $ownerByProjectId->getStatus());
        self::assertSame($expected, $this->decode($ownerNumeric));
        self::assertSame($expected, $this->decode($ownerByProjectId));
        $ownerHidden = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/CHI-1/comments',
        );
        self::assertSame(HttpStatus::NOT_FOUND, $ownerHidden->getStatus());
        self::assertNull($ownerHidden->getContent());

        $this->loginUser('comment-id-member', 'Comment Project Member');
        $memberByProjectId = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/CVI-1/comments',
        );
        self::assertSame(HttpStatus::OK, $memberByProjectId->getStatus());
        $memberComments = $this->decode($memberByProjectId);
        self::assertSame($created['id'], $memberComments['comments'][0]['id']);
        self::assertFalse($memberComments['comments'][0]['canEdit']);
        self::assertFalse($memberComments['comments'][0]['canDelete']);
        self::assertSame(
            HttpStatus::OK,
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $taskId . '/comments',
            )->getStatus(),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/CHI-1/comments',
            )->getStatus(),
        );

        $this->loginUser('comment-id-other-owner', 'Other Comment Project Owner');
        $otherByProjectId = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/CHI-1/comments',
        );
        self::assertSame(HttpStatus::OK, $otherByProjectId->getStatus());
        self::assertSame($created['id'], $this->decode($otherByProjectId)['comments'][0]['id']);
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/CVI-1/comments',
            )->getStatus(),
        );

        $this->loginTaskUser('comment-id-stranger');
        foreach (['CVI-1', 'CHI-1', (string)$taskId] as $identifier) {
            $response = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $identifier . '/comments',
            );
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $identifier);
            self::assertNull($response->getContent(), $identifier);
        }
    }

    public function testGetCommentsRejectsUnknownMalformedAndOverflowIdentifiers(): void
    {
        $ownerId = $this->loginTaskUser('comment-id-invalid');
        $fixture = $this->createProjectFixture($ownerId, 'CIN', nextTaskNumber: 7);
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $this->createTaskViaApi('Known comments task', [$projectId]);

        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);
        foreach ([
            '999999',
            'CIN-999',
            'abc',
            '0',
            '-1',
            '1.2',
            'CIN-',
            'CIN-0',
            'CIN-01',
            'CIN-1.2',
            'CIN-' . $overflow,
            $overflow,
        ] as $identifier) {
            $response = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/' . $identifier . '/comments',
            );
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $identifier);
            self::assertNull($response->getContent(), $identifier);
        }
    }

    public function testDecisionCommentsSupportCreationResolutionAndConflicts(): void
    {
        $ownerId = $this->loginTaskUser('decision-http-owner');
        $fixture = $this->createProjectFixture($ownerId, 'DCN');
        $projectId = $fixture['project']->getId();
        $task = $this->createTaskViaApi('Decision HTTP task', [$projectId]);
        $taskId = $task['id'];
        $commentsPath = '/api/projects/tasks/' . $taskId . '/comments';

        $invalidDecisions = [
            ['decision' => []],
            ['decision' => ['type' => 'unknown']],
            ['decision' => ['type' => 'simple', 'options' => [['label' => 'A', 'text' => 'B']]]],
            ['decision' => ['type' => 'options']],
            ['decision' => ['type' => 'options', 'options' => []]],
            ['decision' => ['type' => 'options', 'options' => [['label' => 'A', 'text' => 'B'], ['label' => 'a', 'text' => 'C']]]],
            ['decision' => ['type' => 'options', 'options' => [['label' => str_repeat('x', 129), 'text' => 'B']]]],
            ['decision' => ['type' => 'options', 'options' => [['label' => 'A', 'text' => str_repeat('x', 129)]]]],
            ['decision' => ['type' => 'options', 'options' => array_map(
                static fn(int $index): array => ['label' => 'Label ' . $index, 'text' => 'Text ' . $index],
                range(1, 21),
            )]],
        ];
        foreach ($invalidDecisions as $payload) {
            $response = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, ['body' => 'Invalid'] + $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
        }

        $simple = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Simple decision', 'decision' => ['type' => 'simple']],
        ));
        self::assertSame('simple', $simple['decision']['type']);
        self::assertSame('undecided', $simple['decision']['status']);
        self::assertTrue($simple['decision']['canDecide']);
        self::assertSame(
            ['Approve', 'Reject'],
            array_column($simple['decision']['options'], 'label'),
        );
        self::assertSame([null, null], array_column($simple['decision']['options'], 'text'));

        $options = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            [
                'body' => 'Options decision',
                'decision' => [
                    'type' => 'options',
                    'options' => [
                        ['label' => ' Alpha ', 'text' => ' First '],
                        ['label' => 'Beta', 'text' => 'Second'],
                    ],
                ],
            ],
        ));
        self::assertSame(['Alpha', 'Beta'], array_column($options['decision']['options'], 'label'));
        self::assertSame(['First', 'Second'], array_column($options['decision']['options'], 'text'));

        $patchWithDecision = $this->simulateApiRequest(
            HttpMethod::PATCH,
            $commentsPath . '/' . $simple['id'],
            ['body' => 'Changed', 'decision' => ['type' => 'simple']],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $patchWithDecision->getStatus());
        $patchWithNullDecision = $this->simulateApiRequest(
            HttpMethod::PATCH,
            $commentsPath . '/' . $simple['id'],
            ['body' => 'Changed', 'decision' => null],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $patchWithNullDecision->getStatus());

        $memberId = $this->loginTaskUser('decision-http-member');
        $this->addProjectMemberFixture($projectId, $memberId);
        $firstOptionId = $simple['decision']['options'][0]['id'];
        $resolved = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $simple['id'] . '/decision',
            ['optionId' => $firstOptionId],
        );
        self::assertSame(HttpStatus::OK, $resolved->getStatus());
        $resolvedComment = $this->decode($resolved);
        self::assertSame('decided', $resolvedComment['decision']['status']);
        self::assertSame($firstOptionId, $resolvedComment['decision']['chosenOptionId']);
        self::assertSame($memberId, $resolvedComment['decision']['decidedById']);
        self::assertFalse($resolvedComment['decision']['canDecide']);

        $again = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $simple['id'] . '/decision',
            ['optionId' => $simple['decision']['options'][1]['id']],
        );
        self::assertSame(HttpStatus::CONFLICT, $again->getStatus());

        $customComment = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Custom decision', 'decision' => ['type' => 'simple']],
        ));
        $custom = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $customComment['id'] . '/decision',
            ['customText' => '  Needs more work  '],
        ));
        self::assertCount(3, $custom['decision']['options']);
        self::assertSame('Custom decision', $custom['decision']['options'][2]['label']);
        self::assertSame('Needs more work', $custom['decision']['options'][2]['text']);
        self::assertSame($custom['decision']['options'][2]['id'], $custom['decision']['chosenOptionId']);

        $other = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            [
                'body' => 'Other decision',
                'decision' => [
                    'type' => 'options',
                    'options' => [['label' => 'Other', 'text' => 'Other text']],
                ],
            ],
        ));
        $conflictPayload = ['optionId' => $other['decision']['options'][0]['id']];
        $conflict = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $simple['id'] . '/decision',
            $conflictPayload,
        );
        self::assertSame(HttpStatus::CONFLICT, $conflict->getStatus());
        foreach ([
            ['optionId' => $other['decision']['options'][0]['id'], 'customText' => 'Both'],
            [],
            ['customText' => '   '],
            ['customText' => str_repeat('x', 129)],
        ] as $payload) {
            $response = $this->simulateApiRequest(
                HttpMethod::POST,
                $commentsPath . '/' . $simple['id'] . '/decision',
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
        }

        $ordinary = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Ordinary comment'],
        ));
        $invalidChoice = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $ordinary['id'] . '/decision',
            ['customText' => 'Not a decision'],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $invalidChoice->getStatus());

        $unresolved = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath,
            ['body' => 'Unresolved', 'decision' => ['type' => 'simple']],
        ));
        $wrongOption = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $unresolved['id'] . '/decision',
            ['optionId' => $other['decision']['options'][0]['id']],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $wrongOption->getStatus());
        $bothChoices = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $unresolved['id'] . '/decision',
            ['optionId' => $unresolved['decision']['options'][0]['id'], 'customText' => 'Both'],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $bothChoices->getStatus());
        $neitherChoice = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $unresolved['id'] . '/decision',
            [],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $neitherChoice->getStatus());
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::POST,
                $commentsPath . '/999999/decision',
                ['customText' => 'Missing'],
            )->getStatus(),
        );
        foreach (['abc', '0', '-1'] as $malformedId) {
            self::assertSame(
                HttpStatus::NOT_FOUND,
                $this->simulateApiRequest(
                    HttpMethod::POST,
                    $commentsPath . '/' . $malformedId . '/decision',
                    ['customText' => 'Missing'],
                )->getStatus(),
            );
        }

        $this->loginTaskUser('decision-http-stranger');
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::POST,
                $commentsPath . '/' . $unresolved['id'] . '/decision',
                ['customText' => 'Hidden'],
            )->getStatus(),
        );
    }
}
