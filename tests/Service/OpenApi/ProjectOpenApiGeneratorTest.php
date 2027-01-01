<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\OpenApi;

require_once __DIR__ . '/Fixture/OpenApiFixtureController.php';

use LogicException;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Controller\Project\OpenApiFixtureController;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Service\OpenApi\ProjectOpenApiGenerator;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Validation\CalendarDate;
use SmolCms\Test\Service\OpenApi\Fixture\OpenApiFixtureRequest;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class ProjectOpenApiGeneratorTest extends SimpleTestCase
{
    private const string PROJECT_CONTROLLER_NAMESPACE = 'SmolCms\\Controller\\Project\\';

    #[Stub(RoutingConfiguration::class)]
    private RoutingConfiguration|MockObject $customRoutingConfiguration;

    private RoutingConfiguration $routingConfiguration;
    private ProjectOpenApiGenerator $generator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->routingConfiguration = new RoutingConfiguration();
        $this->generator = new ProjectOpenApiGenerator($this->routingConfiguration);
    }

    public function testDocumentContainsExactlyTheProjectRoutes(): void
    {
        $spec = $this->generator->generate();

        self::assertSame('3.0.3', $spec['openapi']);
        self::assertSame('SmolCms Project Management API', $spec['info']['title']);
        self::assertSame('1.0.0', $spec['info']['version']);
        self::assertSame([['url' => '/']], $spec['servers']);

        $expected = $this->expectedProjectRoutes();
        self::assertNotEmpty($expected);
        self::assertCount(count($expected), $spec['paths']);
        foreach ($expected as $path => $methods) {
            self::assertArrayHasKey($path, $spec['paths']);
            foreach (array_keys($methods) as $method) {
                self::assertArrayHasKey(strtolower($method), $spec['paths'][$path]);
            }
        }

        self::assertArrayNotHasKey('/upload-image', $spec['paths']);
        self::assertArrayNotHasKey('/api/images', $spec['paths']);
        self::assertArrayNotHasKey('/login', $spec['paths']);
        foreach (array_keys($spec['paths']) as $path) {
            self::assertStringStartsWith('/api/projects', $path);
        }
    }

    public function testPathParametersAreRequiredStrings(): void
    {
        $spec = $this->generator->generate();
        foreach ($this->expectedProjectRoutes() as $path => $methods) {
            preg_match_all('/\{([^}]+)}/', $path, $matches);
            foreach (array_keys($methods) as $method) {
                $operation = $spec['paths'][$path][strtolower($method)];
                $pathParameters = ($operation['parameters'] ?? [])
                    |> array_filter(?, static fn(array $parameter): bool => $parameter['in'] === 'path')
                    |> array_values(...);
                self::assertCount(count($matches[1]), $pathParameters);
                foreach ($matches[1] as $name) {
                    $parameter = $pathParameters
                        |> array_filter(?, static fn(array $candidate): bool => $candidate['name'] === $name)
                        |> array_values(...);
                    self::assertCount(1, $parameter);
                    self::assertTrue($parameter[0]['required']);
                    self::assertSame(['type' => 'string'], $parameter[0]['schema']);
                }
            }
        }
    }

    public function testBoardFilterQueryParametersAreDocumented(): void
    {
        $spec = $this->generator->generate();
        $parameters = $spec['paths']['/api/projects/{projectId}/board']['get']['parameters'];
        $byName = array_column($parameters, null, 'name');

        self::assertSame('query', $byName['q']['in']);
        self::assertSame(
            [
                'type' => 'string',
                'nullable' => true,
                'maxLength' => 255,
                'description' => 'Partial, case-insensitive task title or Project ID search.',
            ],
            $byName['q']['schema'],
        );
        self::assertSame(
            'Number of Done and Rejected tasks to return (default 10, maximum 50).',
            $byName['doneLimit']['schema']['description'],
        );
        self::assertSame(
            'Number of Done and Rejected tasks to skip.',
            $byName['doneOffset']['schema']['description'],
        );
        self::assertSame('query', $byName['fieldValues']['in']);
        self::assertSame('deepObject', $byName['fieldValues']['style']);
        self::assertTrue($byName['fieldValues']['explode']);
        self::assertSame(
            [
                'type' => 'object',
                'additionalProperties' => ['type' => 'string'],
                'nullable' => true,
                'description' => 'Map of custom field ID to filter value.',
            ],
            $byName['fieldValues']['schema'],
        );
    }

    public function testSuggestionQueryParametersAreDocumented(): void
    {
        $spec = $this->generator->generate();
        $projectParameters = $spec['paths']['/api/projects']['get']['parameters'];
        $projectQuery = array_column($projectParameters, null, 'name')['q'];
        self::assertFalse($projectQuery['required']);
        self::assertSame(3, $projectQuery['schema']['minLength']);
        self::assertSame(100, $projectQuery['schema']['maxLength']);

        $suggest = $spec['paths']['/api/projects/tasks/suggest']['get'];
        self::assertSame('taskSuggestAction', $suggest['operationId']);
        $taskQuery = array_column($suggest['parameters'], null, 'name')['q'];
        self::assertTrue($taskQuery['required']);
        self::assertSame(3, $taskQuery['schema']['minLength']);
        self::assertSame(255, $taskQuery['schema']['maxLength']);
    }

    public function testTaskSearchFieldFilterQueryParameterIsDocumented(): void
    {
        $spec = $this->generator->generate();
        $parameters = $spec['paths']['/api/projects/tasks/search']['get']['parameters'];
        $byName = array_column($parameters, null, 'name');

        self::assertSame('query', $byName['fieldValues']['in']);
        self::assertSame('deepObject', $byName['fieldValues']['style']);
        self::assertTrue($byName['fieldValues']['explode']);
        self::assertSame(
            [
                'type' => 'object',
                'additionalProperties' => ['type' => 'string'],
                'nullable' => true,
                'description' => 'Map of custom field ID to filter value. Requires projectId.',
            ],
            $byName['fieldValues']['schema'],
        );
    }

    public function testTaskSearchDateFiltersAreDocumentedAsCalendarDates(): void
    {
        $spec = $this->generator->generate();
        $parameters = $spec['paths']['/api/projects/tasks/search']['get']['parameters'];
        $byName = array_column($parameters, null, 'name');

        foreach (['createdFrom', 'createdTo'] as $name) {
            self::assertSame('string', $byName[$name]['schema']['type']);
            self::assertTrue($byName[$name]['schema']['nullable']);
            self::assertSame(CalendarDate::PATTERN, $byName[$name]['schema']['pattern']);
        }
    }

    public function testTaskCommentEndpointsAreDocumented(): void    {
        $spec = $this->generator->generate();
        $collection = $spec['paths']['/api/projects/tasks/{taskId}/comments'];
        self::assertSame('taskGetCommentsAction', $collection['get']['operationId']);
        self::assertSame('Get comments', $collection['get']['summary']);
        self::assertSame('taskCreateCommentAction', $collection['post']['operationId']);
        self::assertSame('Create comment', $collection['post']['summary']);
        self::assertSame('Created', $collection['post']['responses']['201']['description']);
        self::assertSame(
            ['$ref' => '#/components/schemas/TaskCommentRequest'],
            $collection['post']['requestBody']['content']['application/json']['schema'],
        );

        $schema = $spec['components']['schemas']['TaskCommentRequest'];
        self::assertSame(['body', 'decision'], array_keys($schema['properties']));
        self::assertSame(['body'], $schema['required']);
        self::assertSame(
            [
                'type' => 'string',
                'nullable' => true,
                'minLength' => 1,
                'maxLength' => TaskCommentService::MAX_BODY_LENGTH,
                'description' => 'Comment text. Supports Discord-style Markdown.',
            ],
            $schema['properties']['body'],
        );
        $decision = $schema['properties']['decision'];
        self::assertSame('object', $decision['type']);
        self::assertTrue($decision['nullable']);
        self::assertSame(['type', 'options'], array_keys($decision['properties']));
        self::assertSame(['simple', 'options'], $decision['properties']['type']['enum']);
        self::assertSame(20, $decision['properties']['options']['maxItems']);
        self::assertSame(['label', 'text'], array_keys($decision['properties']['options']['items']['properties']));

        $item = $spec['paths']['/api/projects/tasks/{taskId}/comments/{commentId}'];
        self::assertSame('taskUpdateCommentAction', $item['patch']['operationId']);
        self::assertSame('Update comment', $item['patch']['summary']);
        self::assertSame(['description' => 'No content'], $item['delete']['responses']['204']);
        self::assertSame('taskDeleteCommentAction', $item['delete']['operationId']);
        self::assertSame('Delete comment', $item['delete']['summary']);

        $resolve = $spec['paths']['/api/projects/tasks/{taskId}/comments/{commentId}/decision']['post'];
        self::assertSame('taskResolveDecisionAction', $resolve['operationId']);
        self::assertSame('Resolve decision', $resolve['summary']);
        self::assertSame(
            ['$ref' => '#/components/schemas/TaskCommentDecisionResolveRequest'],
            $resolve['requestBody']['content']['application/json']['schema'],
        );
        self::assertSame(
            ['optionId', 'customText'],
            array_keys($spec['components']['schemas']['TaskCommentDecisionResolveRequest']['properties']),
        );
    }

    public function testOperationsUseControllerNamesForIdsTagsAndSummaries(): void
    {
        $spec = $this->generator->generate();

        $board = $spec['paths']['/api/projects/{projectId}/board']['get'];
        self::assertSame('projectGetBoardAction', $board['operationId']);
        self::assertSame(['Projects'], $board['tags']);
        self::assertSame('Get board', $board['summary']);

        $task = $spec['paths']['/api/projects/tasks/{taskId}']['get'];
        self::assertSame('taskGetAction', $task['operationId']);
        self::assertSame(['Tasks'], $task['tags']);
        self::assertSame('Get', $task['summary']);

        self::assertSame(
            ['name' => 'Projects', 'description' => 'Projects, members, states, fields, and boards.'],
            $spec['tags'][0],
        );
        self::assertSame(
            ['name' => 'Tasks', 'description' => 'Tasks, project membership, dependencies, comments, and state transitions.'],
            $spec['tags'][1],
        );
    }

    public function testTaskDetailDocumentsNumericAndProjectIdIdentifiers(): void
    {
        $spec = $this->generator->generate();
        $operation = $spec['paths']['/api/projects/tasks/{taskId}']['get'];
        $parameter = $operation['parameters'][0];

        self::assertSame('taskId', $parameter['name']);
        self::assertSame(['type' => 'string'], $parameter['schema']);
        self::assertSame(
            'Positive numeric task ID or canonical globally unique Project ID.',
            $parameter['description'],
        );
        self::assertSame(
            'object',
            $operation['responses']['200']['content']['application/json']['schema']['type'],
        );
        self::assertArrayHasKey('404', $operation['responses']);
    }

    public function testTaskCommentsDocumentNumericAndProjectIdIdentifiers(): void
    {
        $spec = $this->generator->generate();
        $operation = $spec['paths']['/api/projects/tasks/{taskId}/comments']['get'];
        $parameter = $operation['parameters'][0];

        self::assertSame('taskId', $parameter['name']);
        self::assertSame('path', $parameter['in']);
        self::assertTrue($parameter['required']);
        self::assertSame(['type' => 'string'], $parameter['schema']);
        self::assertSame(
            'Positive numeric task ID or canonical globally unique Project ID.',
            $parameter['description'],
        );
        self::assertArrayHasKey('404', $operation['responses']);
    }

    public function testAllTaskScopedOperationsDocumentNumericAndProjectIdIdentifiers(): void
    {
        $spec = $this->generator->generate();
        $description = 'Positive numeric task ID or canonical globally unique Project ID.';
        $operations = [
            '/api/projects/tasks/{taskId}' => ['get', 'patch', 'delete'],
            '/api/projects/tasks/{taskId}/projects' => ['post'],
            '/api/projects/tasks/{taskId}/projects/remove' => ['post'],
            '/api/projects/tasks/{taskId}/dependencies' => ['post'],
            '/api/projects/tasks/{taskId}/dependencies/remove' => ['post'],
            '/api/projects/{projectId}/tasks/{taskId}/state' => ['post'],
            '/api/projects/tasks/{taskId}/comments' => ['get', 'post'],
            '/api/projects/tasks/{taskId}/comments/{commentId}' => ['patch', 'delete'],
            '/api/projects/tasks/{taskId}/comments/{commentId}/decision' => ['post'],
        ];
        foreach ($operations as $path => $methods) {
            foreach ($methods as $method) {
                $operation = $spec['paths'][$path][$method];
                $taskParameters = array_values(array_filter(
                    $operation['parameters'] ?? [],
                    static fn(array $parameter): bool => $parameter['name'] === 'taskId',
                ));
                self::assertCount(1, $taskParameters, "$method $path");
                self::assertSame('path', $taskParameters[0]['in'], "$method $path");
                self::assertSame($description, $taskParameters[0]['description'] ?? null, "$method $path");
            }
        }

        $dependency = $spec['components']['schemas']['TaskDependencyRequest']['properties']['dependsOnTaskId'];
        self::assertSame($description, $dependency['description']);
        self::assertSame('oneOf', array_key_first($dependency));
        self::assertSame(
            [
                ['type' => 'integer', 'minimum' => 1],
                ['type' => 'string'],
            ],
            $dependency['oneOf'],
        );
        self::assertSame(
            ['dependsOnTaskId'],
            $spec['components']['schemas']['TaskDependencyRequest']['required'],
        );

        $dependencyIds = $spec['components']['schemas']['TaskCreateRequest']['properties']['dependencyIds'];
        self::assertSame(
            'Optional task IDs; each may be a positive numeric task ID or canonical globally unique Project ID.',
            $dependencyIds['description'],
        );
        self::assertSame('array', $dependencyIds['type']);
        self::assertSame(
            [
                ['type' => 'integer', 'minimum' => 1],
                ['type' => 'string'],
            ],
            $dependencyIds['items']['oneOf'],
        );
    }

    public function testResponsesCoverSuccessAndErrorCases(): void
    {
        $spec = $this->generator->generate();

        $list = $spec['paths']['/api/projects']['get'];
        self::assertSame('Success', $list['responses']['200']['description']);
        self::assertSame('array', $list['responses']['200']['content']['application/json']['schema']['type']);

        $create = $spec['paths']['/api/projects']['post'];
        self::assertSame('Created', $create['responses']['201']['description']);

        $delete = $spec['paths']['/api/projects/tasks/{taskId}']['delete'];
        self::assertSame(['description' => 'No content'], $delete['responses']['204']);
        self::assertArrayNotHasKey('200', $delete['responses']);

        foreach ($spec['paths'] as $operations) {
            foreach ($operations as $operation) {
                foreach (['400', '401', '403', '404', '409'] as $status) {
                    self::assertArrayHasKey($status, $operation['responses']);
                }
            }
        }
    }

    public function testSecuritySchemesTargetBearerTokens(): void
    {
        $spec = $this->generator->generate();

        self::assertSame(
            [
                ['bearerAuth' => []],
            ],
            $spec['security'],
        );
        self::assertArrayNotHasKey('sessionCookie', $spec['components']['securitySchemes']);
        self::assertSame(
            [
                'type' => 'http',
                'scheme' => 'bearer',
                'bearerFormat' => 'API key',
                'description' => '`Authorization: Bearer <apiKey>`',
            ],
            $spec['components']['securitySchemes']['bearerAuth'],
        );
        self::assertSame(
            "JSON API for projects, tasks, project members, states, fields, dependencies, boards, and comments.\n\n"
            . "## Authentication\n\n"
            . '`Authorization: Bearer <apiKey>`',
            $spec['info']['description'],
        );
    }

    public function testTaskPriorityDirectionIsDocumented(): void
    {
        $spec = $this->generator->generate();
        $description = 'Priority from 1 (highest, most important) to 10 (lowest).';

        foreach (['TaskCreateRequest', 'TaskUpdateRequest'] as $schemaName) {
            $priority = $spec['components']['schemas'][$schemaName]['properties']['priority'];
            self::assertSame($description, $priority['description']);
            self::assertSame(1.0, $priority['minimum']);
            self::assertSame(10.0, $priority['maximum']);
        }

        $parameters = $spec['paths']['/api/projects/tasks/search']['get']['parameters'];
        $byName = array_column($parameters, null, 'name');
        self::assertSame(
            'Minimum priority filter (1 is highest, 10 is lowest).',
            $byName['priorityMin']['schema']['description'],
        );
        self::assertSame(
            'Maximum priority filter (1 is highest, 10 is lowest).',
            $byName['priorityMax']['schema']['description'],
        );
    }

    public function testMarkdownSupportIsDocumentedForTaskDescriptionsAndComments(): void
    {
        $spec = $this->generator->generate();
        $schemas = $spec['components']['schemas'];
        $taskDescription = 'Task description. Supports Discord-style Markdown.';
        $commentText = 'Comment text. Supports Discord-style Markdown.';

        self::assertSame($taskDescription, $schemas['TaskCreateRequest']['properties']['description']['description']);
        self::assertSame($taskDescription, $schemas['TaskUpdateRequest']['properties']['description']['description']);
        self::assertSame($commentText, $schemas['TaskCommentRequest']['properties']['body']['description']);
        self::assertSame($commentText, $schemas['TaskCommentUpdateRequest']['properties']['body']['description']);

        $markdownFields = [];
        foreach ($schemas as $schemaName => $schema) {
            foreach ($schema['properties'] as $propertyName => $property) {
                if (str_contains($property['description'] ?? '', 'Markdown')) {
                    $markdownFields[] = $schemaName . '.' . $propertyName;
                }
            }
        }
        sort($markdownFields);
        self::assertSame(
            [
                'TaskCommentRequest.body',
                'TaskCommentUpdateRequest.body',
                'TaskCreateRequest.description',
                'TaskUpdateRequest.description',
            ],
            $markdownFields,
        );
    }

    public function testTaskUpdateRequiresARevision(): void
    {
        $spec = $this->generator->generate();
        $schema = $spec['components']['schemas']['TaskUpdateRequest'];

        self::assertContains('revision', $schema['required']);
        self::assertSame('integer', $schema['properties']['revision']['type']);
        self::assertSame(1.0, $schema['properties']['revision']['minimum']);
        self::assertSame(
            'Task revision from detail/search; a stale revision is rejected with 409.',
            $schema['properties']['revision']['description'],
        );
    }

    public function testProjectStateKindEnumIncludesRejected(): void
    {
        $spec = $this->generator->generate();

        self::assertSame(
            ProjectStateKind::cases() |> array_column(?, 'value'),
            $spec['components']['schemas']['ProjectStateCreateRequest']['properties']['kind']['enum'],
        );
        self::assertContains(
            'rejected',
            $spec['components']['schemas']['ProjectStateCreateRequest']['properties']['kind']['enum'],
        );
    }

    public function testRequestSchemaInfersTypesAndValidationAttributes(): void
    {
        $schema = $this->generator->schemaForRequestClass(OpenApiFixtureRequest::class);

        self::assertSame('object', $schema['type']);
        self::assertSame(['title', 'priority'], $schema['required']);
        self::assertArrayNotHasKey('rawRequest', $schema['properties']);
        self::assertArrayNotHasKey('files', $schema['properties']);
        self::assertArrayNotHasKey('search', $schema['properties']);

        self::assertSame(
            [
                'type' => 'string',
                'minLength' => 1,
                'maxLength' => 120,
                'description' => 'Task title',
            ],
            $schema['properties']['title'],
        );
        self::assertSame(
            [
                'type' => 'integer',
                'minimum' => 1.0,
                'maximum' => 10.0,
            ],
            $schema['properties']['priority'],
        );
        self::assertSame(
            [
                'type' => 'number',
                'nullable' => true,
                'minimum' => 0.5,
                'maximum' => 9.5,
            ],
            $schema['properties']['weight'],
        );
        self::assertSame(
            [
                'type' => 'string',
                'nullable' => true,
                'enum' => ProjectStateKind::cases() |> array_column(?, 'value'),
            ],
            $schema['properties']['kind'],
        );
        self::assertSame(
            [
                'type' => 'string',
                'nullable' => true,
                'pattern' => '/^[a-z][a-z0-9-]*$/',
            ],
            $schema['properties']['slug'],
        );
        self::assertSame(
            [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'nullable' => true,
            ],
            $schema['properties']['labels'],
        );
        self::assertSame(
            [
                'type' => 'boolean',
                'nullable' => true,
            ],
            $schema['properties']['archived'],
        );
    }

    public function testFixtureControllerProducesQueryParametersAndARequestBodySchema(): void
    {
        $this->customRoutingConfiguration
            ->method('getRoutes')
            ->willReturn([
                'FIXTURE' => new Route(
                    path: '/api/projects/{projectId}/fixture',
                    method: HttpMethod::POST,
                    controller: OpenApiFixtureController::class,
                    handler: 'createAction',
                ),
            ]);
        $generator = new ProjectOpenApiGenerator($this->customRoutingConfiguration);
        $spec = $generator->generate();
        $operation = $spec['paths']['/api/projects/{projectId}/fixture']['post'];

        self::assertCount(2, $operation['parameters']);
        self::assertSame('projectId', $operation['parameters'][0]['name']);
        self::assertSame('path', $operation['parameters'][0]['in']);
        self::assertSame('search', $operation['parameters'][1]['name']);
        self::assertSame('query', $operation['parameters'][1]['in']);
        self::assertFalse($operation['parameters'][1]['required']);
        self::assertSame(
            [
                'type' => 'string',
                'nullable' => true,
                'minLength' => 1,
                'maxLength' => 50,
            ],
            $operation['parameters'][1]['schema'],
        );

        self::assertSame(
            ['$ref' => '#/components/schemas/OpenApiFixtureRequest'],
            $operation['requestBody']['content']['application/json']['schema'],
        );
        self::assertTrue($operation['requestBody']['required']);
        self::assertSame(
            $generator->schemaForRequestClass(OpenApiFixtureRequest::class),
            $spec['components']['schemas']['OpenApiFixtureRequest'],
        );
        self::assertSame('Created', $operation['responses']['201']['description']);
    }

    public function testPathsAreSorted(): void
    {
        $this->customRoutingConfiguration
            ->method('getRoutes')
            ->willReturn([
                'Z' => new Route('/api/projects/z', HttpMethod::POST, OpenApiFixtureController::class, 'createAction'),
                'A' => new Route('/api/projects/a', HttpMethod::GET, OpenApiFixtureController::class, 'createAction'),
                'M' => new Route('/api/projects/m', HttpMethod::DELETE, OpenApiFixtureController::class, 'createAction'),
            ]);
        $generator = new ProjectOpenApiGenerator($this->customRoutingConfiguration);
        $spec = $generator->generate();

        self::assertSame(
            ['/api/projects/a', '/api/projects/m', '/api/projects/z'],
            array_keys($spec['paths']),
        );
    }

    public function testConflictingRequestSchemasWithTheSameShortNameAreRejected(): void
    {
        $this->customRoutingConfiguration
            ->method('getRoutes')
            ->willReturn([
                'FIRST' => new Route(
                    path: '/api/projects/{projectId}/fixture',
                    method: HttpMethod::POST,
                    controller: OpenApiFixtureController::class,
                    handler: 'createAction',
                ),
                'SECOND' => new Route(
                    path: '/api/projects/{projectId}/conflict',
                    method: HttpMethod::POST,
                    controller: OpenApiFixtureController::class,
                    handler: 'createConflictingAction',
                ),
            ]);
        $generator = new ProjectOpenApiGenerator($this->customRoutingConfiguration);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            "Request DTOs with the short name 'OpenApiFixtureRequest' produce conflicting schemas."
        );
        $generator->generate();
    }

    public function testJsonOutputIsValidAndDeterministic(): void
    {
        $json = $this->generator->toJson();
        self::assertStringEndsWith("\n", $json);
        self::assertSame($json, $this->generator->toJson());
        self::assertSame($json, (new ProjectOpenApiGenerator(new RoutingConfiguration()))->toJson());

        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('3.0.3', $decoded['openapi']);
    }

    /**
     * @return array<string, array<string, true>>
     */
    private function expectedProjectRoutes(): array
    {
        $routes = [];
        foreach ($this->routingConfiguration->getRoutes() as $route) {
            if (str_starts_with($route->controller, self::PROJECT_CONTROLLER_NAMESPACE)) {
                $routes[$route->path][$route->method->value] = true;
            }
        }
        return $routes;
    }
}
