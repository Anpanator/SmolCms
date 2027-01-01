<?php

declare(strict_types=1);

namespace SmolCms\Service\OpenApi;

use BackedEnum;
use JsonException;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Validation\Attribute\ValidateCalendarDate;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\ValidateRegex;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;
use SmolCms\Service\Validation\CalendarDate;
use stdClass;

/**
 * Builds the project management OpenAPI document from the routing table and
 * the request DTOs used by the project controllers. Only handlers in the
 * SmolCms\Controller\Project namespace are included; adding a route there and
 * regenerating the document is enough to publish the endpoint.
 */
final readonly class ProjectOpenApiGenerator
{
    private const string PROJECT_CONTROLLER_NAMESPACE = 'SmolCms\\Controller\\Project\\';
    private const string SCHEMA_REFERENCE_PREFIX = '#/components/schemas/';
    private const array METHOD_ORDER = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];
    private const array REQUEST_BODY_METHODS = [
        HttpMethod::POST,
        HttpMethod::PUT,
        HttpMethod::PATCH,
        HttpMethod::DELETE,
    ];
    private const array IGNORED_REQUEST_PROPERTIES = ['rawRequest', 'files'];

    public function __construct(
        private RoutingConfiguration $routingConfiguration,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function generate(): array
    {
        $schemas = [];
        $tags = [];
        $paths = $this->collectPaths($schemas, $tags);

        return $this->buildDocument($this->sortPaths($paths), $schemas, $tags);
    }

    /**
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, true> $tags
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function collectPaths(array &$schemas, array &$tags): array
    {
        $paths = [];
        foreach ($this->routingConfiguration->getRoutes() as $route) {
            if (!$this->isProjectController($route->controller)) {
                continue;
            }

            $controller = new ReflectionClass($route->controller);
            $handler = $route->getHandlerOrDefault();
            if (!$controller->hasMethod($handler)) {
                continue;
            }

            $operation = $this->buildOperation($controller->getMethod($handler), $route, $schemas);
            $tags[$operation['tags'][0]] = true;
            $paths[$route->path][strtolower($route->method->value)] = $operation;
        }
        return $paths;
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $paths
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function sortPaths(array $paths): array
    {
        ksort($paths);
        $methodOrder = array_flip(self::METHOD_ORDER);
        foreach ($paths as $path => $operations) {
            uksort(
                $operations,
                static fn(string $left, string $right): int =>
                    ($methodOrder[$left] ?? PHP_INT_MAX) <=> ($methodOrder[$right] ?? PHP_INT_MAX),
            );
            $paths[$path] = $operations;
        }
        return $paths;
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $paths
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, true> $tags
     * @return array<string, mixed>
     */
    private function buildDocument(array $paths, array $schemas, array $tags): array
    {
        ksort($schemas);
        ksort($tags);

        $components = [
            'securitySchemes' => [
                'bearerAuth' => [
                    'type' => 'http',
                    'scheme' => 'bearer',
                    'bearerFormat' => 'API key',
                    'description' => '`Authorization: Bearer <apiKey>`',
                ],
            ],
        ];
        if ($schemas !== []) {
            $components['schemas'] = $schemas;
        }

        return [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'SmolCms Project Management API',
                'version' => '1.0.0',
                'description' => "JSON API for projects, tasks, project members, states, fields, "
                    . "dependencies, boards, and comments.\n\n"
                    . "## Authentication\n\n"
                    . "`Authorization: Bearer <apiKey>`",
            ],
            'servers' => [
                ['url' => '/'],
            ],
            'security' => [
                ['bearerAuth' => []],
            ],
            'tags' => array_keys($tags)
                |> array_map(
                    static fn(string $name): array => [
                        'name' => $name,
                        'description' => $name === 'Tasks'
                            ? 'Tasks, project membership, dependencies, comments, and state transitions.'
                            : 'Projects, members, states, fields, and boards.',
                    ],
                    ?,
                ),
            'paths' => $paths === [] ? new stdClass() : $paths,
            'components' => $components,
        ];
    }

    /**
     * @throws JsonException
     */
    public function toJson(): string
    {
        return json_encode(
            $this->generate(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    /**
     * Derives the request-body schema for a request DTO. Exposed for tests and
     * for tooling that needs to inspect a single DTO without a route.
     *
     * @return array<string, mixed>
     */
    public function schemaForRequestClass(string $requestClass): array
    {
        return $this->requestSchema($requestClass, []);
    }

    private function isProjectController(string $controller): bool
    {
        if (!str_starts_with($controller, self::PROJECT_CONTROLLER_NAMESPACE) || !class_exists($controller)) {
            return false;
        }

        $reflection = new ReflectionClass($controller);
        return !$reflection->isAbstract() && !$reflection->isInterface();
    }

    /**
     * @param array<string, array<string, mixed>> $schemas
     * @return array<string, mixed>
     */
    private function buildOperation(ReflectionMethod $handler, Route $route, array &$schemas): array
    {
        $pathParameters = $this->pathParameterNames($route->path);
        $requestClass = $this->requestClass($handler);
        $parameters = $this->operationParameters($handler, $requestClass, $pathParameters);
        $operation = $this->operationMetadata($handler, $route);

        if ($requestClass !== null) {
            $requestBody = $this->requestBody($requestClass, $route->method, $pathParameters, $schemas);
            if ($requestBody !== null) {
                $operation['requestBody'] = $requestBody;
            }
        }

        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        return $operation;
    }

    /**
     * @return array<string, mixed>
     */
    private function operationMetadata(ReflectionMethod $handler, Route $route): array
    {
        return [
            'tags' => [$this->tag($route->controller)],
            'operationId' => $this->operationId($route->controller, $handler->getName()),
            'summary' => $this->summary($handler->getName()),
            'responses' => $this->responses($handler->getName(), $route->method),
        ];
    }

    /**
     * @param list<string> $pathParameters
     * @return list<array<string, mixed>>
     */
    private function operationParameters(
        ReflectionMethod $handler,
        ?string $requestClass,
        array $pathParameters,
    ): array {
        $parameters = array_map($this->pathParameter($handler, ?), $pathParameters);
        if ($requestClass === null) {
            return $parameters;
        }
        return array_merge($parameters, $this->queryParameters($requestClass, $pathParameters));
    }

    /**
     * @param list<string> $pathParameters
     * @param array<string, array<string, mixed>> $schemas
     * @return array<string, mixed>|null
     */
    private function requestBody(
        string $requestClass,
        HttpMethod $method,
        array $pathParameters,
        array &$schemas,
    ): ?array {
        if (!in_array($method, self::REQUEST_BODY_METHODS, true)) {
            return null;
        }

        $schema = $this->requestSchema($requestClass, $pathParameters);
        if ($schema['properties'] === []) {
            return null;
        }

        $shortName = $this->registerSchema($schemas, $requestClass, $schema);
        return [
            'required' => true,
            'content' => [
                'application/json' => [
                    'schema' => ['$ref' => self::SCHEMA_REFERENCE_PREFIX . $shortName],
                ],
            ],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, mixed> $schema
     */
    private function registerSchema(array &$schemas, string $requestClass, array $schema): string
    {
        $shortName = (new ReflectionClass($requestClass))->getShortName();
        if (isset($schemas[$shortName]) && $schemas[$shortName] !== $schema) {
            throw new LogicException(
                "Request DTOs with the short name '$shortName' produce conflicting schemas."
            );
        }
        $schemas[$shortName] = $schema;
        return $shortName;
    }

    /**
     * @param list<string> $pathParameters
     * @return array<string, mixed>
     */
    private function requestSchema(string $requestClass, array $pathParameters): array
    {
        [$properties, $required] = $this->requestBodyProperties($requestClass, $pathParameters);
        $schema = [
            'type' => 'object',
            'properties' => $properties,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }
        return $schema;
    }

    private function operationId(string $controller, string $handler): string
    {
        return lcfirst($this->controllerBaseName($controller)) . ucfirst($handler);
    }

    private function tag(string $controller): string
    {
        return $this->controllerBaseName($controller) . 's';
    }

    private function controllerBaseName(string $controller): string
    {
        $controllerName = (new ReflectionClass($controller))->getShortName();
        return str_ends_with($controllerName, 'Controller')
            ? substr($controllerName, 0, -strlen('Controller'))
            : $controllerName;
    }

    private function summary(string $handler): string
    {
        $name = str_ends_with($handler, 'Action')
            ? substr($handler, 0, -strlen('Action'))
            : $handler;
        $words = preg_split(
            '/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/',
            $name,
            -1,
            PREG_SPLIT_NO_EMPTY,
        ) ?: [$name];

        $summary = $words[0]
            |> strtolower(...)
            |> ucfirst(...);
        foreach (array_slice($words, 1) as $word) {
            $summary .= ' ' . (strlen($word) > 1 && strtoupper($word) === $word ? $word : strtolower($word));
        }
        return $summary;
    }

    /** @return array<string, mixed> */
    private function pathParameter(ReflectionMethod $handler, string $name): array
    {
        $parameter = [
            'name' => $name,
            'in' => 'path',
            'required' => true,
            'schema' => ['type' => 'string'],
        ];
        foreach ($handler->getParameters() as $candidate) {
            if ($candidate->getName() !== $name) {
                continue;
            }
            $openApiProperty = $this->firstAttribute(null, $candidate, OpenApiProperty::class);
            if ($openApiProperty instanceof OpenApiProperty) {
                if ($openApiProperty->description !== null) {
                    $parameter['description'] = $openApiProperty->description;
                }
                if ($openApiProperty->schema !== null) {
                    $parameter['schema'] = $openApiProperty->schema;
                }
                if ($openApiProperty->format !== null) {
                    $parameter['schema']['format'] = $openApiProperty->format;
                }
            }
            break;
        }
        return $parameter;
    }

    /**
     * @return list<string>
     */
    private function pathParameterNames(string $path): array
    {
        preg_match_all('/\{([^}]+)}/', $path, $matches);
        return $matches[1]
            |> array_unique(...)
            |> array_values(...);
    }

    private function requestClass(ReflectionMethod $handler): ?string
    {
        foreach ($handler->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }
            if (is_a($type->getName(), ValidatedRequest::class, true)) {
                return $type->getName();
            }
        }
        return null;
    }

    /**
     * @param list<string> $pathParameters
     * @return list<array<string, mixed>>
     */
    private function queryParameters(string $requestClass, array $pathParameters): array
    {
        $parameters = [];
        foreach ($this->constructorParameters($requestClass) as $parameter) {
            $name = $parameter->getName();
            if ($this->isIgnoredProperty($name, $pathParameters)) {
                continue;
            }

            $property = $this->property($requestClass, $name);
            if ($parameter->getAttributes(FromQuery::class) === []) {
                continue;
            }

            $queryParameter = [
                'name' => $name,
                'in' => 'query',
                'required' => $this->hasAttribute($property, $parameter, ValidateNotNull::class),
                'schema' => $this->schemaForParameter($parameter, $property),
            ];
            $openApiProperty = $this->firstAttribute($property, $parameter, OpenApiProperty::class);
            if ($openApiProperty instanceof OpenApiProperty && $openApiProperty->style !== null) {
                $queryParameter['style'] = $openApiProperty->style;
                $queryParameter['explode'] = true;
            }
            $parameters[] = $queryParameter;
        }
        return $parameters;
    }

    /**
     * @param list<string> $pathParameters
     * @return array{0: array<string, array<string, mixed>>, 1: list<string>}
     */
    private function requestBodyProperties(string $requestClass, array $pathParameters): array
    {
        $properties = [];
        $required = [];
        foreach ($this->constructorParameters($requestClass) as $parameter) {
            $name = $parameter->getName();
            if ($this->isIgnoredProperty($name, $pathParameters)) {
                continue;
            }

            $property = $this->property($requestClass, $name);
            if ($parameter->getAttributes(FromQuery::class) !== []) {
                continue;
            }

            $properties[$name] = $this->schemaForParameter($parameter, $property);
            if ($this->hasAttribute($property, $parameter, ValidateNotNull::class)) {
                $required[] = $name;
            }
        }
        return [$properties, $required];
    }

    /**
     * @param list<string> $pathParameters
     */
    private function isIgnoredProperty(string $name, array $pathParameters): bool
    {
        return in_array($name, self::IGNORED_REQUEST_PROPERTIES, true)
            || in_array($name, $pathParameters, true);
    }

    /**
     * @return list<ReflectionParameter>
     */
    private function constructorParameters(string $requestClass): array
    {
        return (new ReflectionClass($requestClass))->getConstructor()?->getParameters() ?? [];
    }

    private function property(string $requestClass, string $name): ?ReflectionProperty
    {
        $class = new ReflectionClass($requestClass);
        return $class->hasProperty($name) ? $class->getProperty($name) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function schemaForParameter(ReflectionParameter $parameter, ?ReflectionProperty $property): array
    {
        $schema = $this->typeSchema($parameter);
        $openApiProperty = $this->firstAttribute($property, $parameter, OpenApiProperty::class);
        if ($openApiProperty instanceof OpenApiProperty && $openApiProperty->schema !== null) {
            $schema = $openApiProperty->schema;
        }
        if ($openApiProperty instanceof OpenApiProperty && $openApiProperty->additionalPropertiesType !== null) {
            $nullable = $schema['nullable'] ?? false;
            $schema = [
                'type' => 'object',
                'additionalProperties' => ['type' => $openApiProperty->additionalPropertiesType],
            ];
            if ($nullable) {
                $schema['nullable'] = true;
            }
        }

        $stringSize = $this->firstAttribute($property, $parameter, ValidateStringSize::class);
        if ($stringSize instanceof ValidateStringSize) {
            if ($stringSize->minLength() > 0) {
                $schema['minLength'] = $stringSize->minLength();
            }
            if ($stringSize->maxLength() !== null) {
                $schema['maxLength'] = $stringSize->maxLength();
            }
        }

        $range = $this->firstAttribute($property, $parameter, ValidateRange::class);
        if ($range instanceof ValidateRange) {
            $schema['minimum'] = (new ReflectionProperty(ValidateRange::class, 'min'))->getValue($range);
            $schema['maximum'] = (new ReflectionProperty(ValidateRange::class, 'max'))->getValue($range);
        }

        $regex = $this->firstAttribute($property, $parameter, ValidateRegex::class);
        if ($regex instanceof ValidateRegex) {
            $schema['pattern'] = (new ReflectionProperty(ValidateRegex::class, 'pattern'))->getValue($regex);
        }

        $calendarDate = $this->firstAttribute($property, $parameter, ValidateCalendarDate::class);
        if ($calendarDate instanceof ValidateCalendarDate) {
            $schema['pattern'] = CalendarDate::PATTERN;
        }

        $enumValue = $this->firstAttribute($property, $parameter, ValidateEnumValue::class);
        if ($enumValue instanceof ValidateEnumValue) {
            $enumClass = (new ReflectionProperty(ValidateEnumValue::class, 'enumClass'))->getValue($enumValue);
            if (is_string($enumClass) && enum_exists($enumClass) && is_subclass_of($enumClass, BackedEnum::class)) {
                $schema = array_replace($schema, $this->enumSchema($enumClass));
            }
        }

        if ($openApiProperty instanceof OpenApiProperty) {
            if ($openApiProperty->description !== null) {
                $schema['description'] = $openApiProperty->description;
            }
            if ($openApiProperty->format !== null) {
                $schema['format'] = $openApiProperty->format;
            }
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function typeSchema(ReflectionParameter $parameter): array
    {
        $type = $parameter->getType();
        if (!$type instanceof ReflectionNamedType) {
            return [];
        }

        $typeName = $type->getName();
        if (!$type->isBuiltin() && enum_exists($typeName) && is_subclass_of($typeName, BackedEnum::class)) {
            $schema = $this->enumSchema($typeName);
        } else {
            $schema = match ($typeName) {
                'string' => ['type' => 'string'],
                'int' => ['type' => 'integer'],
                'float' => ['type' => 'number'],
                'bool' => ['type' => 'boolean'],
                'array', 'iterable' => ['type' => 'array', 'items' => ['type' => 'string']],
                default => [],
            };
        }

        if ($schema !== [] && $type->allowsNull()) {
            $schema['nullable'] = true;
        }
        return $schema;
    }

    /**
     * @param class-string<BackedEnum> $enumClass
     * @return array<string, mixed>
     */
    private function enumSchema(string $enumClass): array
    {
        $cases = $enumClass::cases();
        $values = array_map(static fn(BackedEnum $case): int|string => $case->value, $cases);
        return [
            'type' => $values !== [] && is_int($values[0]) ? 'integer' : 'string',
            'enum' => $values,
        ];
    }

    private function firstAttribute(
        ?ReflectionProperty $property,
        ReflectionParameter $parameter,
        string $attributeClass,
    ): ?object
    {
        foreach ([$property, $parameter] as $reflection) {
            if ($reflection === null) {
                continue;
            }
            $attributes = $reflection->getAttributes($attributeClass);
            if ($attributes !== []) {
                return $attributes[0]->newInstance();
            }
        }
        return null;
    }

    private function hasAttribute(
        ?ReflectionProperty $property,
        ReflectionParameter $parameter,
        string $attributeClass,
    ): bool
    {
        return $this->firstAttribute($property, $parameter, $attributeClass) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    private function responses(string $handler, HttpMethod $method): array
    {
        $responses = [];
        if ($method === HttpMethod::DELETE || str_starts_with($handler, 'delete')) {
            $responses['204'] = ['description' => 'No content'];
        } else {
            $isCreate = str_starts_with($handler, 'create');
            $status = $isCreate ? '201' : '200';
            $responses[$status] = [
                'description' => $isCreate ? 'Created' : 'Success',
                'content' => [
                    'application/json' => [
                        'schema' => $this->successSchema($handler),
                    ],
                ],
            ];
        }

        $responses['400'] = ['description' => 'Invalid request'];
        $responses['401'] = ['description' => 'Authentication required'];
        $responses['403'] = ['description' => 'Access denied'];
        $responses['404'] = ['description' => 'Resource not found'];
        $responses['409'] = ['description' => 'Request conflicts with the current state'];
        ksort($responses);
        return $responses;
    }

    /**
     * @return array<string, mixed>
     */
    private function successSchema(string $handler): array
    {
        if (str_starts_with($handler, 'getList')
            || str_starts_with($handler, 'search')
            || str_starts_with($handler, 'getStates')
        ) {
            return [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                ],
            ];
        }

        return [
            'type' => 'object',
            'additionalProperties' => true,
        ];
    }
}
