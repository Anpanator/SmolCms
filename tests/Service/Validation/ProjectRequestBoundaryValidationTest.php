<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\Project\ProjectStateRemoveRequest;
use SmolCms\Data\Request\Project\TaskCreateRequest;
use SmolCms\Data\Request\Project\TaskSearchRequest;
use SmolCms\Data\Request\Project\TaskUpdateRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\Core\Action\ValidationPreControllerAction;
use SmolCms\Service\Core\RequestMapper;
use SmolCms\Service\Core\ServiceResolver;
use SmolCms\Service\Project\ProjectTaskFieldFilterService;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

/**
 * Maps and validates the project task and state-removal request classes
 * through the same mapper and validation action the request pipeline runs,
 * without a database.
 */
class ProjectRequestBoundaryValidationTest extends SimpleTestCase
{
    #[Stub(ServiceResolver::class)]
    private ServiceResolver|\PHPUnit\Framework\MockObject\Stub $serviceResolver;

    #[Stub(ProjectTaskFieldFilterService::class)]
    private ProjectTaskFieldFilterService|\PHPUnit\Framework\MockObject\Stub $fieldFilterService;

    private RequestMapper $requestMapper;
    private RequestBoundaryProjectController $controller;
    private ValidationPreControllerAction $validationAction;
    private ValidationPreControllerAction $validationActionWithoutServices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requestMapper = new RequestMapper();
        $this->controller = new RequestBoundaryProjectController();
        $this->validationAction = new ValidationPreControllerAction(new Validator($this->serviceResolver));
        $this->validationActionWithoutServices = new ValidationPreControllerAction(
            new Validator(new TestServiceResolver()),
        );
        $this->serviceResolver
            ->method('getService')
            ->willReturnCallback(function (string $identifier): object {
                self::assertSame(ProjectTaskFieldFilterService::class, $identifier);
                return $this->fieldFilterService;
            });
    }

    public function testSearchValidatesDatesPriorityOrderAndFilters(): void
    {
        $filters = [7 => 'needle'];
        $normalizeCalls = [];
        $this->fieldFilterService
            ->method('normalize')
            ->willReturnCallback(function (int $projectId, ?array $fieldValues) use (&$normalizeCalls): array {
                $normalizeCalls[] = [$projectId, $fieldValues];
                return [['fieldId' => 7, 'fieldType' => 'text', 'value' => 'needle']];
            });

        $mapped = $this->mapAndValidate(
            $this->createRequest(getParams: [
                'createdFrom' => '2024-02-29',
                'createdTo' => '2024-02-29',
                'priorityMin' => '3',
                'priorityMax' => '3',
                'projectId' => '0005',
                'fieldValues' => $filters,
            ]),
            'searchTasksAction',
        );
        self::assertInstanceOf(TaskSearchRequest::class, $mapped);
        self::assertSame($filters, $mapped->fieldValues);
        self::assertSame([[5, $filters]], $normalizeCalls);

        foreach ([
            ['createdFrom' => '2026-02-30'],
            ['createdTo' => '2026-02-29'],
            ['createdFrom' => '2026-2-3'],
        ] as $invalidDate) {
            $this->assertBadRequest(
                'searchTasksAction',
                [],
                $invalidDate,
                withoutServices: true,
            );
        }
        $this->assertBadRequest(
            'searchTasksAction',
            [],
            ['priorityMin' => '8', 'priorityMax' => '3'],
            withoutServices: true,
        );
        $this->assertBadRequest(
            'searchTasksAction',
            [],
            ['fieldValues' => [7 => 'needle']],
            withoutServices: true,
        );
        $this->assertBadRequest(
            'searchTasksAction',
            [],
            ['projectId' => '5', 'fieldValues' => [0 => 'needle']],
            withoutServices: true,
        );
        $this->assertBadRequest(
            'searchTasksAction',
            [],
            ['projectId' => '5', 'fieldValues' => [7 => ['nested']]],
            withoutServices: true,
        );
        $emptyFilters = $this->mapAndValidate(
            $this->createRequest(getParams: ['fieldValues' => []]),
            'searchTasksAction',
            withoutServices: true,
        );
        self::assertSame([], $emptyFilters->fieldValues);
    }

    public function testSearchFilterRulesRejectFiltersTheFilterServiceRejects(): void
    {
        $this->fieldFilterService
            ->method('normalize')
            ->willThrowException(new BadRequestException('A field filter does not belong to this project.'));

        $this->assertBadRequest(
            'searchTasksAction',
            [],
            ['projectId' => '5', 'fieldValues' => [7 => 'needle']],
        );
    }

    public function testTaskCreateValidatesListMapAndInitialStateShapes(): void
    {
        $mapped = $this->mapAndValidate(
            $this->createRequest([
                'title' => 'Task',
                'priority' => 5,
                'projectIds' => ['0005', 7],
                'dependencyIds' => [9, 'ABC-2'],
                'fieldValues' => ['0010' => 'value', 11 => null, 12 => true],
                'initialStates' => ['0005' => 3, 7 => null],
            ]),
            'createTaskAction',
            withoutServices: true,
        );
        self::assertInstanceOf(TaskCreateRequest::class, $mapped);
        self::assertSame(['0005', 7], $mapped->projectIds);
        self::assertSame(['0005' => 3, 7 => null], $mapped->initialStates);

        $minimal = $this->mapAndValidate(
            $this->createRequest([
                'title' => 'Task',
                'priority' => 5,
                'projectIds' => [5],
            ]),
            'createTaskAction',
            withoutServices: true,
        );
        self::assertInstanceOf(TaskCreateRequest::class, $minimal);
        self::assertNull($minimal->dependencyIds);
        self::assertNull($minimal->fieldValues);
        self::assertNull($minimal->initialStates);

        $base = [
            'title' => 'Task',
            'priority' => 5,
            'projectIds' => [5],
        ];
        $this->assertBadRequest(
            'createTaskAction',
            ['title' => 'Task', 'priority' => 5],
            withoutServices: true,
        );
        foreach ([
            ['projectIds' => []],
            ['projectIds' => 'not-a-list'],
            ['projectIds' => ['abc']],
            ['projectIds' => [0]],
            ['projectIds' => [' 5']],
            ['projectIds' => [true]],
            ['projectIds' => [['nested']]],
            ['projectIds' => ['id' => 5]],
            ['dependencyIds' => 'not-a-list'],
            ['dependencyIds' => ['abc']],
            ['dependencyIds' => ['SMC-0']],
            ['dependencyIds' => [0]],
            ['dependencyIds' => [['nested']]],
            ['dependencyIds' => ['id' => 1]],
            ['fieldValues' => 'not-a-map'],
            ['fieldValues' => [0 => 'value']],
            ['fieldValues' => ['abc' => 'value']],
            ['fieldValues' => [5 => ['nested']]],
            ['fieldValues' => [5 => "\xFF"]],
            ['initialStates' => 'not-a-map'],
            ['initialStates' => ['abc' => 1]],
            ['initialStates' => [0 => 1]],
            ['initialStates' => [8 => 1]],
            ['initialStates' => [5 => 'abc']],
            ['initialStates' => [5 => 0]],
            ['initialStates' => [5 => []]],
        ] as $overrides) {
            $this->assertBadRequest(
                'createTaskAction',
                [...$base, ...$overrides],
                withoutServices: true,
            );
        }
    }

    public function testTaskUpdateValidatesFieldValueMap(): void
    {
        $mapped = $this->mapAndValidate(
            $this->createRequest([
                'revision' => 1,
                'fieldValues' => ['0007' => 'value', 8 => null],
            ]),
            'updateTaskAction',
            withoutServices: true,
        );
        self::assertInstanceOf(TaskUpdateRequest::class, $mapped);
        self::assertSame(['0007' => 'value', 8 => null], $mapped->fieldValues);

        foreach ([
            'not-a-map',
            [0 => 'value'],
            ['abc' => 'value'],
            [5 => ['nested']],
            [5 => "\xFF"],
        ] as $fieldValues) {
            $this->assertBadRequest(
                'updateTaskAction',
                ['revision' => 1, 'fieldValues' => $fieldValues],
                withoutServices: true,
            );
        }
    }

    public function testStateRemovalRequiresDistinctPositiveStateIds(): void
    {
        foreach ([
            ['stateId' => 5, 'replacementStateId' => 6],
            ['stateId' => '005', 'replacementStateId' => '0006'],
            ['stateId' => 5, 'replacementStateId' => '6'],
        ] as $params) {
            $mapped = $this->mapAndValidate(
                $this->createRequest($params),
                'removeStateAction',
                withoutServices: true,
            );
            self::assertInstanceOf(ProjectStateRemoveRequest::class, $mapped);
        }

        foreach ([
            ['stateId' => 5, 'replacementStateId' => 5],
            ['stateId' => 5, 'replacementStateId' => '5'],
            ['stateId' => '05', 'replacementStateId' => 5],
            ['stateId' => '0005', 'replacementStateId' => '05'],
            ['stateId' => 5],
            ['stateId' => 'abc', 'replacementStateId' => 6],
        ] as $params) {
            $this->assertBadRequest(
                'removeStateAction',
                $params,
                withoutServices: true,
            );
        }
    }

    private function assertBadRequest(
        string $handler,
        array $postParams = [],
        ?array $getParams = null,
        bool $withoutServices = false,
    ): void {
        try {
            $this->mapAndValidate(
                $this->createRequest($postParams, $getParams),
                $handler,
                $withoutServices,
            );
        } catch (BadRequestException $exception) {
            self::assertStringContainsString(
                RequestBoundaryProjectController::class . "::$handler",
                $exception->getMessage(),
            );
            return;
        }
        self::fail(
            "Expected a validation failure for $handler with "
            . json_encode(['post' => $postParams, 'get' => $getParams], JSON_THROW_ON_ERROR),
        );
    }

    private function mapAndValidate(Request $request, string $handler, bool $withoutServices = false): ValidatedRequest
    {
        $mappedRequest = $this->requestMapper->mapRequest($request, $this->controller, $handler);
        self::assertInstanceOf(ValidatedRequest::class, $mappedRequest);
        $handlerArguments = ['request' => $mappedRequest];
        $action = $withoutServices ? $this->validationActionWithoutServices : $this->validationAction;
        $action->process($request, $this->controller, $handler, $handlerArguments);
        return $mappedRequest;
    }

    private function createRequest(array $postParams = [], ?array $getParams = null): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'example.test', path: '/api/test'),
            method: HttpMethod::POST,
            postParams: $postParams,
            getParams: $getParams,
        );
    }
}

final class RequestBoundaryProjectController
{
    public function createTaskAction(TaskCreateRequest $request): void
    {
    }

    public function updateTaskAction(TaskUpdateRequest $request): void
    {
    }

    public function searchTasksAction(TaskSearchRequest $request): void
    {
    }

    public function removeStateAction(ProjectStateRemoveRequest $request): void
    {
    }
}
