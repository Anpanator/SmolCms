<?php
declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Data\Persistence\TaskFieldValueEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\ProjectTaskEntityService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\TaskFieldValueEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\SessionCookieCaptureTrait;

class ProjectControllerTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use SessionCookieCaptureTrait;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

    #[Autowire]
    private RequestIdentityService $requestIdentityService;

    #[Autowire]
    private ProjectTaskEntityService $projectTaskEntityService;

    #[Autowire]
    private TaskFieldValueEntityService $taskFieldValueEntityService;

    #[Autowire]
    private TaskCommentService $taskCommentService;

    public function testEveryProjectEndpointRequiresNoviceAuthentication(): void
    {
        $requests = [
            [HttpMethod::GET, '/api/projects', null],
            [HttpMethod::POST, '/api/projects', ['name' => 'P', 'slug' => 'p', 'taskShort' => 'P1']],
            [HttpMethod::GET, '/api/projects/1', null],
            [HttpMethod::PATCH, '/api/projects/1', ['name' => 'P']],
            [HttpMethod::POST, '/api/projects/1/members', ['userId' => 1]],
            [HttpMethod::POST, '/api/projects/1/members/remove', ['userId' => 1]],
            [HttpMethod::POST, '/api/projects/1/transfer', ['userId' => 1]],
            [HttpMethod::GET, '/api/projects/1/states', null],
            [HttpMethod::POST, '/api/projects/1/states', ['name' => 'Review']],
            [HttpMethod::POST, '/api/projects/1/states/remove', ['stateId' => 1, 'replacementStateId' => 2]],
            [HttpMethod::POST, '/api/projects/1/fields', ['name' => 'F', 'fieldType' => 'text']],
            [HttpMethod::PATCH, '/api/projects/1/fields/1', ['name' => 'F']],
            [HttpMethod::POST, '/api/projects/1/fields/remove', ['fieldId' => 1]],
            [HttpMethod::GET, '/api/projects/1/board', null],
        ];

        foreach ($requests as [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params);
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus(), $method->value . ' ' . $path);
            self::assertNull($response->getContent());
        }

        $this->loginUser('project-controller-auth', 'Project Auth');
        $response = $this->simulateApiRequest(HttpMethod::GET, '/api/projects');
        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(
            ['owned' => [], 'assigned' => []],
            $this->decode($response),
        );
    }

    public function testCreateProjectReturnsProjectDetailWithDefaults(): void
    {
        $this->loginUser('project-controller-create', 'Project Creator');

        $response = $this->simulateApiRequest(HttpMethod::POST, '/api/projects', [
            'name' => '  My Project  ',
            'slug' => 'My-Project',
            'taskShort' => 'mp',
        ]);

        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        self::assertSame(
            HttpContentType::JSON->value,
            $response->getHeaders()[HttpHeader::CONTENT_TYPE->value],
        );
        $detail = $this->decode($response);
        self::assertSame(['project', 'isOwner'], array_keys($detail));
        self::assertTrue($detail['isOwner']);
        $project = $detail['project'];
        self::assertSame(
            ['id', 'name', 'slug', 'taskShort', 'owner', 'created', 'states', 'fields', 'members'],
            array_keys($project),
        );
        self::assertSame('My Project', $project['name']);
        self::assertSame('my-project', $project['slug']);
        self::assertSame('MP', $project['taskShort']);
        self::assertSame('Project Creator', $project['owner']['displayName']);
        self::assertSame([], $project['members']);
        self::assertSame([], $project['fields']);
        self::assertSame(
            ['Refinement', 'TODO', 'WIP', 'QA', 'Done', 'Rejected'],
            array_column($project['states'], 'name'),
        );
        self::assertSame(
            ['custom', 'todo', 'wip', 'custom', 'done', 'rejected'],
            array_column($project['states'], 'kind'),
        );
        self::assertSame([1, 2, 3, 4, 5, 6], array_column($project['states'], 'position'));
    }

    public function testCreateProjectRejectsDuplicatesAndInvalidBodies(): void
    {
        $this->loginUser('project-controller-duplicate', 'Project Duplicates');
        $this->createProject('duplicate-project', 'DP');

        $duplicate = $this->simulateApiRequest(HttpMethod::POST, '/api/projects', [
            'name' => 'Other',
            'slug' => 'DUPLICATE-PROJECT',
            'taskShort' => 'OP',
        ]);
        self::assertSame(HttpStatus::CONFLICT, $duplicate->getStatus());
        self::assertNull($duplicate->getContent());

        $invalidBodies = [
            [],
            ['name' => '', 'slug' => 'valid-slug', 'taskShort' => 'VS'],
            ['name' => 'Name', 'slug' => 'Invalid Slug', 'taskShort' => 'VS'],
            ['name' => 'Name', 'slug' => 'valid-slug', 'taskShort' => '1'],
            ['name' => str_repeat('x', 101), 'slug' => 'valid-slug', 'taskShort' => 'VS'],
            ['name' => 'Name', 'slug' => 'valid-slug', 'taskShort' => 'TOO-LONG'],
        ];
        foreach ($invalidBodies as $body) {
            $response = $this->simulateApiRequest(HttpMethod::POST, '/api/projects', $body);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
            self::assertNull($response->getContent());
        }
    }

    public function testProjectListSeparatesOwnedAndAssignedProjects(): void
    {
        $this->loginUser('project-controller-owner', 'Project Owner');
        $first = $this->createProject('list-owned', 'LO');
        $shared = $this->createProject('list-shared', 'LS');

        $memberLogin = 'project-controller-member';
        $this->loginUser($memberLogin, 'Project Member');
        $memberId = IdTestUtils::requireId($this->userService->findOneByLoginName($memberLogin)?->getId());

        $this->loginUser('project-controller-owner', 'Project Owner');
        $addResponse = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $shared['project']['id'] . '/members',
            ['userId' => $memberId],
        );
        self::assertSame(HttpStatus::OK, $addResponse->getStatus());

        $this->loginUser($memberLogin, 'Project Member');
        $memberList = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/projects'));
        self::assertSame([], $memberList['owned']);
        self::assertCount(1, $memberList['assigned']);
        self::assertSame($shared['project']['id'], $memberList['assigned'][0]['id']);
        self::assertSame('list-shared', $memberList['assigned'][0]['slug']);
        self::assertSame(
            ['id', 'name', 'slug', 'taskShort', 'ownerId', 'isOwner'],
            array_keys($memberList['assigned'][0]),
        );
        self::assertFalse($memberList['assigned'][0]['isOwner']);

        $this->loginUser('project-controller-owner', 'Project Owner');
        $ownerList = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/projects'));
        self::assertSame(
            [$first['project']['id'], $shared['project']['id']],
            array_column($ownerList['owned'], 'id'),
        );
        self::assertSame([], $ownerList['assigned']);
        self::assertTrue($ownerList['owned'][0]['isOwner']);
    }

    public function testProjectDetailRequiresVisibilityAndReturnsMemberShape(): void
    {
        $this->loginUser('project-controller-detail-owner', 'Detail Owner');
        $created = $this->createProject('detail-project', 'DT');
        $projectId = $created['project']['id'];

        $memberLogin = 'project-controller-detail-member';
        $this->loginUser($memberLogin, 'Detail Member');
        $memberId = IdTestUtils::requireId($this->userService->findOneByLoginName($memberLogin)?->getId());
        $this->loginUser('project-controller-detail-owner', 'Detail Owner');
        $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members',
            ['userId' => $memberId],
        );

        $this->loginUser($memberLogin, 'Detail Member');
        $detail = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/projects/' . $projectId));
        self::assertFalse($detail['isOwner']);
        self::assertSame(
            ['id' => $memberId, 'displayName' => 'Detail Member'],
            $detail['project']['members'][0],
        );
        self::assertSame('Detail Owner', $detail['project']['owner']['displayName']);
        self::assertNotSame(
            $detail['project']['owner']['id'],
            $detail['project']['members'][0]['id'],
        );

        $outsiderLogin = 'project-controller-detail-outsider';
        $this->loginUser($outsiderLogin, 'Detail Outsider');
        $forbidden = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/' . $projectId);
        self::assertSame(HttpStatus::FORBIDDEN, $forbidden->getStatus());
        self::assertNull($forbidden->getContent());

        foreach (['abc', '0', '-1', '1.5', (string)PHP_INT_MAX . '0', '999999'] as $unknownId) {
            $response = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/' . $unknownId);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $unknownId);
            self::assertNull($response->getContent());
        }
    }

    public function testWhitespacePaddedIdsAreRejectedAndLeadingZerosAreAccepted(): void
    {
        $this->loginUser('project-controller-id-shape', 'ID Shape');
        $created = $this->createProject('id-shape-project', 'IDS');
        $projectId = $created['project']['id'];

        self::assertSame(
            HttpStatus::OK,
            $this->simulateApiRequest(HttpMethod::GET, '/api/projects/000' . $projectId)->getStatus(),
        );
        foreach ([' ' . $projectId, ' ' . $projectId . '/board'] as $path) {
            $response = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/' . $path);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $path);
            self::assertNull($response->getContent(), $path);
        }
    }

    public function testRenameChangesOnlyTheName(): void
    {
        $this->loginUser('project-controller-rename', 'Project Renamer');
        $created = $this->createProject('rename-project', 'RN');
        $projectId = $created['project']['id'];

        $response = $this->simulateApiRequest(HttpMethod::PATCH, '/api/projects/' . $projectId, [
            'name' => '  Renamed  ',
            'slug' => 'ignored-slug',
            'taskShort' => 'IGN',
        ]);

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $renamed = $this->decode($response);
        self::assertSame('Renamed', $renamed['project']['name']);
        self::assertSame('rename-project', $renamed['project']['slug']);
        self::assertSame('RN', $renamed['project']['taskShort']);

        foreach (['abc', '0', '999999'] as $unknownId) {
            $missing = $this->simulateApiRequest(HttpMethod::PATCH, '/api/projects/' . $unknownId, [
                'name' => 'Missing',
            ]);
            self::assertSame(HttpStatus::NOT_FOUND, $missing->getStatus(), $unknownId);
        }
        $invalid = $this->simulateApiRequest(HttpMethod::PATCH, '/api/projects/' . $projectId, [
            'name' => '   ',
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
    }

    public function testMemberMutationsAndOwnerOnlyTransfer(): void
    {
        $this->loginUser('project-controller-member-owner', 'Member Owner');
        $created = $this->createProject('member-project', 'MB');
        $projectId = $created['project']['id'];
        $ownerId = $created['project']['owner']['id'];

        $memberLogin = 'project-controller-member-user';
        $this->loginUser($memberLogin, 'Member User');
        $memberId = IdTestUtils::requireId($this->userService->findOneByLoginName($memberLogin)?->getId());
        $this->loginUser('project-controller-member-owner', 'Member Owner');

        $added = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members',
            ['userId' => $memberId],
        ));
        self::assertSame([$memberId], array_column($added['project']['members'], 'id'));

        $duplicate = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members',
            ['userId' => $memberId],
        );
        self::assertSame(HttpStatus::CONFLICT, $duplicate->getStatus());
        $ownerAsMember = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members',
            ['userId' => $ownerId],
        );
        self::assertSame(HttpStatus::CONFLICT, $ownerAsMember->getStatus());
        $missingUser = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members',
            ['userId' => 999_999],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $missingUser->getStatus());
        $invalidUser = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members',
            ['userId' => 'not-a-number'],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $invalidUser->getStatus());

        $remove = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members/remove',
            ['userId' => $memberId],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $remove->getStatus());
        self::assertNull($remove->getContent());
        $removeAgain = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members/remove',
            ['userId' => $memberId],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $removeAgain->getStatus());

        $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members',
            ['userId' => $memberId],
        );

        $this->loginUser($memberLogin, 'Member User');
        $forbiddenTransfer = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/transfer',
            ['userId' => $memberId],
        );
        self::assertSame(HttpStatus::FORBIDDEN, $forbiddenTransfer->getStatus());

        $this->loginUser('project-controller-member-owner', 'Member Owner');
        $transferred = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/transfer',
            ['userId' => $memberId],
        ));
        self::assertSame($memberId, $transferred['project']['owner']['id']);
        self::assertFalse($transferred['isOwner']);
        self::assertSame([$ownerId], array_column($transferred['project']['members'], 'id'));

        $selfTransfer = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/transfer',
            ['userId' => $ownerId],
        );
        self::assertSame(HttpStatus::FORBIDDEN, $selfTransfer->getStatus());
    }

    public function testStateEndpointsProtectMandatoryStatesAndReassignTasks(): void
    {
        $this->loginUser('project-controller-state-owner', 'State Owner');
        $created = $this->createProject('state-endpoint-project', 'ST');
        $projectId = $created['project']['id'];
        $states = $this->stateIds($created['project']['states']);

        $list = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/projects/' . $projectId . '/states'));
        self::assertCount(6, $list['states']);

        $createdState = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states',
            ['name' => '  Review  '],
        ));
        self::assertCount(7, $createdState['states']);
        self::assertSame('Review', $createdState['states'][6]['name']);
        self::assertSame('custom', $createdState['states'][6]['kind']);
        $reviewId = $createdState['states'][6]['id'];
        $sameReplacement = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states/remove',
            ['stateId' => $reviewId, 'replacementStateId' => $reviewId],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $sameReplacement->getStatus());

        $duplicate = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states',
            ['name' => 'review'],
        );
        self::assertSame(HttpStatus::CONFLICT, $duplicate->getStatus());
        $duplicateKind = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states',
            ['name' => 'Second WIP', 'kind' => 'wip'],
        );
        self::assertSame(HttpStatus::CONFLICT, $duplicateKind->getStatus());
        $duplicateRejected = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states',
            ['name' => 'Second rejected', 'kind' => 'rejected'],
        );
        self::assertSame(HttpStatus::CONFLICT, $duplicateRejected->getStatus());
        $invalidKind = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states',
            ['name' => 'Bogus', 'kind' => 'bogus'],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $invalidKind->getStatus());

        foreach (['TODO', 'Rejected'] as $mandatoryState) {
            $mandatoryRemoval = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/' . $projectId . '/states/remove',
                ['stateId' => $states[$mandatoryState], 'replacementStateId' => $states['WIP']],
            );
            self::assertSame(HttpStatus::CONFLICT, $mandatoryRemoval->getStatus());
        }

        $task = $this->createTaskFixture('State reassignment', 6);
        $this->addTaskToProjectFixture($projectId, $task->getId(), $reviewId, 'ST-1');

        $removed = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states/remove',
            ['stateId' => $reviewId, 'replacementStateId' => $states['QA']],
        ));
        self::assertNotContains($reviewId, array_column($removed['states'], 'id'));
        self::assertSame(
            $states['QA'],
            $this->projectTaskEntityService->findOne($projectId, IdTestUtils::requireId($task->getId()))?->getStateId(),
        );

        $missingReplacement = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states/remove',
            ['stateId' => $reviewId],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $missingReplacement->getStatus());
        $unknown = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states/remove',
            ['stateId' => 999_999, 'replacementStateId' => $states['QA']],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $unknown->getStatus());
    }

    public function testFieldEndpointsValidateSelectOptionsAndSupportCrud(): void
    {
        $this->loginUser('project-controller-field-owner', 'Field Owner');
        $created = $this->createProject('field-endpoint-project', 'FD');
        $projectId = $created['project']['id'];

        $createdField = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields',
            ['name' => '  Severity  ', 'fieldType' => 'select', 'options' => ['High', 'Low'], 'required' => true],
        ));
        self::assertCount(1, $createdField['fields']);
        self::assertSame(
            ['id', 'name', 'fieldType', 'options', 'required', 'position'],
            array_keys($createdField['fields'][0]),
        );
        self::assertSame('Severity', $createdField['fields'][0]['name']);
        self::assertSame('select', $createdField['fields'][0]['fieldType']);
        self::assertSame(['High', 'Low'], $createdField['fields'][0]['options']);
        self::assertTrue($createdField['fields'][0]['required']);
        $fieldId = $createdField['fields'][0]['id'];

        $duplicate = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields',
            ['name' => 'severity', 'fieldType' => 'text'],
        );
        self::assertSame(HttpStatus::CONFLICT, $duplicate->getStatus());

        foreach ([
            ['name' => 'No options', 'fieldType' => 'select'],
            ['name' => 'Empty options', 'fieldType' => 'select', 'options' => []],
            ['name' => 'Bad option', 'fieldType' => 'select', 'options' => [1, 2]],
            ['name' => 'Bad type', 'fieldType' => 'bogus'],
            [],
        ] as $body) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/' . $projectId . '/fields',
                $body,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
        }

        $textField = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields',
            ['name' => 'Notes', 'fieldType' => 'text'],
        ));
        self::assertSame([], $textField['fields'][1]['options']);
        self::assertFalse($textField['fields'][1]['required']);
        $notesId = $textField['fields'][1]['id'];

        $updated = $this->decode($this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/' . $projectId . '/fields/' . $fieldId,
            ['name' => 'Impact', 'fieldType' => 'number', 'required' => false],
        ));
        self::assertSame('Impact', $updated['fields'][0]['name']);
        self::assertSame('number', $updated['fields'][0]['fieldType']);
        self::assertSame([], $updated['fields'][0]['options']);
        self::assertFalse($updated['fields'][0]['required']);

        foreach (['abc', '0', '999999'] as $fieldIdPath) {
            $missing = $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/projects/' . $projectId . '/fields/' . $fieldIdPath,
                ['name' => 'Missing'],
            );
            self::assertSame(HttpStatus::NOT_FOUND, $missing->getStatus(), $fieldIdPath);
        }

        $remaining = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields/remove',
            ['fieldId' => $notesId],
        ));
        self::assertSame([$fieldId], array_column($remaining['fields'], 'id'));

        $missingBody = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields/remove',
            [],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $missingBody->getStatus());
        $unknownField = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields/remove',
            ['fieldId' => 999_999],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $unknownField->getStatus());
    }

    public function testFieldUpdateReturnsConflictWhenStoredValuesWouldBecomeInvalid(): void
    {
        $this->loginUser('project-controller-field-change', 'Field Change');
        $created = $this->createProject('field-change-conflict', 'FC');
        $projectId = $created['project']['id'];
        $todoStateId = self::stateIds($created['project']['states'])['TODO'];
        $task = $this->createTaskFixture('Stored value task', 5);
        $taskId = IdTestUtils::requireId($task->getId());
        $this->addTaskToProjectFixture($projectId, $taskId, $todoStateId, 'FC-1');

        $field = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields',
            ['name' => 'Estimate', 'fieldType' => 'text'],
        ))['fields'][0];
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $taskId,
            fieldId: $field['id'],
            value: 'not-a-number',
        ));

        $conflict = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/' . $projectId . '/fields/' . $field['id'],
            ['name' => 'Renamed', 'fieldType' => 'number'],
        );
        self::assertSame(HttpStatus::CONFLICT, $conflict->getStatus());
        self::assertNull($conflict->getContent());

        $detail = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/' . $projectId,
        ));
        self::assertSame('Estimate', $detail['project']['fields'][0]['name']);
        self::assertSame('text', $detail['project']['fields'][0]['fieldType']);
        self::assertSame(
            'not-a-number',
            $this->taskFieldValueEntityService->findOne($taskId, $field['id'])?->getValue(),
        );

        $select = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields',
            ['name' => 'Platform', 'fieldType' => 'select', 'options' => ['Web', 'iOS']],
        ))['fields'][1];
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $taskId,
            fieldId: $select['id'],
            value: 'iOS',
        ));
        $optionConflict = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/' . $projectId . '/fields/' . $select['id'],
            ['options' => ['Web']],
        );
        self::assertSame(HttpStatus::CONFLICT, $optionConflict->getStatus());
        self::assertNull($optionConflict->getContent());
        self::assertSame(
            'iOS',
            $this->taskFieldValueEntityService->findOne($taskId, $select['id'])?->getValue(),
        );
    }

    public function testBoardReturnsOrderedColumnsAndPaginatesDoneTasks(): void
    {
        $this->loginUser('project-controller-board-owner', 'Board Owner');
        $ownerId = IdTestUtils::requireId(
            $this->userService->findOneByLoginName('project-controller-board-owner')?->getId(),
        );
        $created = $this->createProject('board-endpoint-project', 'BD');
        $projectId = $created['project']['id'];
        $states = $this->stateIds($created['project']['states']);

        $sequence = 1;
        $todoTaskIds = [];
        foreach ([3, 9, 5, 1, 10] as $priority) {
            $task = $this->createTaskFixture('Todo ' . $priority, $priority);
            $todoTaskIds[$priority] = IdTestUtils::requireId($task->getId());
            $this->addTaskToProjectFixture($projectId, $task->getId(), $states['TODO'], 'BD-' . $sequence++);
        }

        $base = new DateTime('2026-02-01 08:00:00');
        $doneTaskIds = [];
        for ($index = 0; $index < 11; $index++) {
            $task = $this->createTaskFixture('Done ' . $index, 4);
            $doneTaskIds[$index] = IdTestUtils::requireId($task->getId());
            $this->addTaskToProjectFixture(
                $projectId,
                $task->getId(),
                $states['Done'],
                'BD-' . $sequence++,
                $base->modify('+' . $index . ' seconds'),
            );
        }

        $rejectedBase = new DateTime('2026-02-02 08:00:00');
        $rejectedTaskIds = [];
        for ($index = 0; $index < 11; $index++) {
            $task = $this->createTaskFixture('Rejected ' . $index, 4);
            $rejectedTaskIds[$index] = IdTestUtils::requireId($task->getId());
            $this->addTaskToProjectFixture(
                $projectId,
                $task->getId(),
                $states['Rejected'],
                'BD-' . $sequence++,
                $rejectedBase->modify('+' . $index . ' seconds'),
            );
        }

        self::assertNotNull($this->taskCommentService->createComment(
            $ownerId,
            $todoTaskIds[9],
            'Todo decision',
            ['type' => 'simple'],
        ));
        self::assertNotNull($this->taskCommentService->createComment(
            $ownerId,
            $doneTaskIds[10],
            'Done decision',
            ['type' => 'simple'],
        ));

        $response = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/' . $projectId . '/board',
            null,
            ['doneLimit' => '10', 'doneOffset' => '0'],
        );
        self::assertSame(HttpStatus::OK, $response->getStatus());
        $board = $this->decode($response);
        self::assertSame(
            ['project', 'states', 'columns'],
            array_keys($board),
        );
        self::assertSame($projectId, $board['project']['id']);
        self::assertCount(6, $board['columns']);
        self::assertSame(
            ['state', 'tasks', 'total', 'hasMore'],
            array_keys($board['columns'][0]),
        );
        self::assertSame(
            ['id', 'title', 'priority', 'projectIdValue', 'stateId', 'created', 'hiddenDependencyCount', 'hasUnresolvedDecision'],
            array_keys($board['columns'][1]['tasks'][0]),
        );
        self::assertSame([1, 3, 5, 9, 10], array_column($board['columns'][1]['tasks'], 'priority'));
        self::assertSame(5, $board['columns'][1]['total']);
        self::assertFalse($board['columns'][1]['hasMore']);
        $todoTasksById = array_column($board['columns'][1]['tasks'], null, 'id');
        self::assertTrue($todoTasksById[$todoTaskIds[9]]['hasUnresolvedDecision']);
        self::assertFalse($todoTasksById[$todoTaskIds[5]]['hasUnresolvedDecision']);

        $doneColumn = $board['columns'][4];
        self::assertSame(11, $doneColumn['total']);
        self::assertTrue($doneColumn['hasMore']);
        self::assertCount(10, $doneColumn['tasks']);
        self::assertSame($doneTaskIds[10], $doneColumn['tasks'][0]['id']);
        self::assertTrue($doneColumn['tasks'][0]['hasUnresolvedDecision']);
        self::assertFalse($doneColumn['tasks'][1]['hasUnresolvedDecision']);

        $rejectedColumn = $board['columns'][5];
        self::assertSame(11, $rejectedColumn['total']);
        self::assertTrue($rejectedColumn['hasMore']);
        self::assertCount(10, $rejectedColumn['tasks']);
        self::assertSame($rejectedTaskIds[10], $rejectedColumn['tasks'][0]['id']);

        $secondPage = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/' . $projectId . '/board',
            null,
            ['doneLimit' => '10', 'doneOffset' => '10'],
        ));
        self::assertCount(1, $secondPage['columns'][4]['tasks']);
        self::assertFalse($secondPage['columns'][4]['hasMore']);
        self::assertFalse($secondPage['columns'][4]['tasks'][0]['hasUnresolvedDecision']);
        self::assertCount(1, $secondPage['columns'][5]['tasks']);
        self::assertFalse($secondPage['columns'][5]['hasMore']);
        self::assertFalse($secondPage['columns'][5]['tasks'][0]['hasUnresolvedDecision']);

        $defaultLimit = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/' . $projectId . '/board',
        ));
        self::assertCount(10, $defaultLimit['columns'][4]['tasks']);
        self::assertSame([], $defaultLimit['project']['fields']);

        $summaryField = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields',
            ['name' => 'Summary', 'fieldType' => 'text'],
        ));
        $summaryFieldId = $summaryField['fields'][0]['id'];
        $severityField = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/fields',
            ['name' => 'Severity', 'fieldType' => 'select', 'options' => ['High', 'Low']],
        ));
        $severityFieldId = $severityField['fields'][1]['id'];
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $todoTaskIds[9],
            fieldId: $summaryFieldId,
            value: 'Login problem',
        ));
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $todoTaskIds[9],
            fieldId: $severityFieldId,
            value: 'High',
        ));
        $this->taskFieldValueEntityService->saveAsNew(new TaskFieldValueEntity(
            id: null,
            taskId: $todoTaskIds[5],
            fieldId: $summaryFieldId,
            value: 'Docs draft',
        ));

        $filtered = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/' . $projectId . '/board',
            null,
            [
                'q' => 'todo 9',
                'fieldValues' => [
                    $summaryFieldId => 'problem',
                    $severityFieldId => 'High',
                ],
            ],
        ));
        self::assertSame(
            ['Summary', 'Severity'],
            array_column($filtered['project']['fields'], 'name'),
        );
        self::assertSame(1, $filtered['columns'][1]['total']);
        self::assertSame([$todoTaskIds[9]], array_column($filtered['columns'][1]['tasks'], 'id'));

        $projectIdFiltered = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/' . $projectId . '/board',
            null,
            ['q' => 'bd-2'],
        ));
        self::assertSame([$todoTaskIds[9]], array_column($projectIdFiltered['columns'][1]['tasks'], 'id'));

        foreach ([
            ['fieldValues' => [999_999 => 'anything']],
            ['fieldValues' => [$severityFieldId => 'Medium']],
            ['q' => str_repeat('x', 256)],
            ['fieldValues' => 'not-an-object'],
        ] as $query) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/' . $projectId . '/board',
                null,
                $query,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), json_encode($query));
        }

        foreach ([
            ['doneLimit' => '0'],
            ['doneLimit' => '51'],
            ['doneLimit' => 'abc'],
            ['doneOffset' => '-1'],
        ] as $query) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/' . $projectId . '/board',
                null,
                $query,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
        }

        $this->loginUser('project-controller-board-outsider', 'Board Outsider');
        $forbidden = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/' . $projectId . '/board');
        self::assertSame(HttpStatus::FORBIDDEN, $forbidden->getStatus());
        $this->loginUser('project-controller-board-owner', 'Board Owner');
        $missing = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/999999/board');
        self::assertSame(HttpStatus::NOT_FOUND, $missing->getStatus());
    }

    public function testApiKeyAuthenticationWorksWithoutASession(): void
    {
        $this->loginUser('project-controller-api-key', 'Project API Key');
        $userId = IdTestUtils::requireId($this->userService->findOneByLoginName('project-controller-api-key')?->getId());
        $apiKey = $this->apiKeyService->generateForUser($userId);
        $this->sessionService->destroySession();
        self::assertNull($this->sessionService->getUserData());

        $sentinelSessionId = 'sentinel-' . bin2hex(random_bytes(8));
        $sentinelCreated = new DateTime('2026-01-02 03:04:05');
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sentinelSessionId,
            created: $sentinelCreated,
            data: 'sentinel-data',
        ));
        $sessionBefore = $_SESSION;
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];
        [$listResponse, $createResponse, $filteredListResponse] = $this->withCapturedSessionCookies(
            $this->sessionService,
            function () use ($headers): array {
                return [
                    $this->simulateApiRequest(
                        HttpMethod::GET,
                        '/api/projects',
                        null,
                        null,
                        $headers,
                    ),
                    $this->simulateApiRequest(
                        HttpMethod::POST,
                        '/api/projects',
                        ['name' => 'API Key Project', 'slug' => 'api-key-project', 'taskShort' => 'AK'],
                        null,
                        $headers,
                    ),
                    $this->simulateApiRequest(
                        HttpMethod::GET,
                        '/api/projects',
                        null,
                        ['q' => 'API Key'],
                        $headers,
                    ),
                ];
            },
        );
        self::assertSame(HttpStatus::OK, $listResponse->getStatus());
        self::assertSame(HttpStatus::CREATED, $createResponse->getStatus());
        self::assertSame(HttpStatus::OK, $filteredListResponse->getStatus());
        self::assertCount(1, $this->decode($filteredListResponse)['owned']);
        self::assertTrue($this->decode($createResponse)['isOwner']);
        self::assertSame([], $this->capturedSessionCookies(), 'API key authentication must not emit a session cookie.');
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame($sessionBefore, $_SESSION, 'API key authentication must not write session data.');
        self::assertSame($userId, $this->requestIdentityService->getUserId());
        self::assertTrue($this->requestIdentityService->isAuthenticatedViaApi());
        $sentinelSession = $this->sessionEntityService->findOneBySessionId($sentinelSessionId);
        self::assertNotNull($sentinelSession);
        self::assertSame('sentinel-data', $sentinelSession->getData());
        self::assertSame(
            $sentinelCreated->format('Y-m-d H:i:s'),
            $sentinelSession->getCreated()?->format('Y-m-d H:i:s'),
            'API key authentication must not update a session row.',
        );

        $invalidKey = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects',
            null,
            null,
            [HttpHeader::AUTHORIZATION->value => 'Bearer ' . str_repeat('0', 64)],
        );
        self::assertSame(HttpStatus::UNAUTHORIZED, $invalidKey->getStatus());
    }

    /** @param array<string, mixed>|null $body @param array<string, mixed>|null $query @param array<string, string> $headers */
    private function simulateApiRequest(
        HttpMethod $method,
        string $path,
        ?array $body = null,
        ?array $query = null,
        array $headers = [],
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: $method,
            headers: $headers,
            postParams: in_array($method, [HttpMethod::POST, HttpMethod::PATCH], true) ? $body : null,
            getParams: $method === HttpMethod::GET ? $query : null,
        ));
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        self::assertIsString($response->getContent());

        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{project: array<string, mixed>, isOwner: bool} */
    private function createProject(string $slug, string $taskShort): array
    {
        $response = $this->simulateApiRequest(HttpMethod::POST, '/api/projects', [
            'name' => 'Project ' . $slug,
            'slug' => $slug,
            'taskShort' => $taskShort,
        ]);
        self::assertSame(HttpStatus::CREATED, $response->getStatus());

        return $this->decode($response);
    }

}
