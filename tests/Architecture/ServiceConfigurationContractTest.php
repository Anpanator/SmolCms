<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Controller\UserManagementController;
use SmolCms\Data\Business\Service;
use SmolCms\Service\Core\Action\AuthorizationPreControllerAction;
use SmolCms\Service\Core\Action\SameOriginPreControllerAction;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * Guards the positional/named parameter binding between CoreServiceConfiguration
 * and the constructors it wires. A missing or shifted parameter fails here
 * instead of producing a valid-but-wrong object graph at runtime.
 */
class ServiceConfigurationContractTest extends SimpleTestCase
{
    public function testContainerSuppliedDependenciesHaveNoOptionalFallbacks(): void
    {
        $classes = [
            AuthorizationPreControllerAction::class,
            SameOriginPreControllerAction::class,
            CorsService::class,
            LoggingService::class,
            UserManagementController::class,
            UserService::class,
        ];

        foreach ($classes as $class) {
            $constructor = (new ReflectionClass($class))->getConstructor();
            self::assertNotNull($constructor, "$class needs a constructor.");
            foreach ($constructor->getParameters() as $parameter) {
                self::assertFalse(
                    $parameter->isOptional(),
                    "$class::\${$parameter->getName()} must be required; the container always supplies it.",
                );
                self::assertFalse(
                    $parameter->getType()?->allowsNull() ?? true,
                    "$class::\${$parameter->getName()} must not accept null.",
                );
            }
        }
    }

    public function testEveryConfiguredServiceMatchesItsConstructor(): void
    {
        $configuration = new CoreServiceConfiguration();
        $services = $configuration->getServices();
        self::assertNotEmpty($services);

        foreach ($services as $identifier => $service) {
            self::assertSame($identifier, $service->getIdentifier());
            $this->assertServiceParametersMatchConstructor($service, $configuration);
        }
    }

    public function testBuildingConfigurationDoesNotAutoloadConfiguredClasses(): void
    {
        $bootstrap = <<<'PHP'
        declare(strict_types=1);
        require $argv[1] . '/constants.php';
        require_once $argv[1] . '/src/Config/ConfigLoader.php';
        require_once $argv[1] . '/config.php';
        require $argv[1] . '/vendor/autoload.php';
        new SmolCms\Config\CoreServiceConfiguration();
        echo json_encode([
            'image_processing_service_loaded' => class_exists(
                SmolCms\Service\Image\ImageProcessingService::class,
                false,
            ),
        ], JSON_THROW_ON_ERROR);
        PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $bootstrap, ROOT_DIR],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stderr);
        self::assertIsString($stdout);
        $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertFalse($result['image_processing_service_loaded']);
    }

    private function assertServiceParametersMatchConstructor(
        Service $service,
        CoreServiceConfiguration $configuration,
    ): void {
        $context = "service '{$service->getIdentifier()}' ({$service->getClass()})";
        $constructor = (new ReflectionClass($service->getClass()))->getConstructor();
        $parameters = $service->getParameters();

        if ($constructor === null || $constructor->getNumberOfParameters() === 0) {
            self::assertSame([], $parameters, "$context must not configure constructor parameters.");
            return;
        }

        $constructorParameters = $constructor->getParameters();
        $constructorParameterNames = array_map(
            static fn(ReflectionParameter $parameter): string => $parameter->getName(),
            $constructorParameters,
        );
        $lastConstructorParameter = $constructorParameters[array_key_last($constructorParameters)];

        $positionalParameters = [];
        $namedParameters = [];
        foreach ($parameters as $key => $value) {
            if (is_string($key)) {
                $namedParameters[$key] = $value;
            } else {
                $positionalParameters[$key] = $value;
            }
        }

        if (!$lastConstructorParameter->isVariadic()) {
            self::assertLessThanOrEqual(
                count($constructorParameters),
                count($positionalParameters) + count($namedParameters),
                "$context configures more parameters than the constructor accepts.",
            );
        }

        foreach ($namedParameters as $name => $value) {
            self::assertContains($name, $constructorParameterNames, "$context has an unknown named parameter '$name'.");
            $position = array_search($name, $constructorParameterNames, true);
            $this->assertValueMatchesType(
                $constructorParameters[$position],
                $value,
                $configuration,
                "$context named parameter '$name'",
            );
        }

        foreach ($positionalParameters as $position => $value) {
            if ($lastConstructorParameter->isVariadic() && $position >= $lastConstructorParameter->getPosition()) {
                self::assertGreaterThanOrEqual(0, $position, "$context has a negative parameter position.");
                $constructorParameter = $lastConstructorParameter;
            } else {
                self::assertArrayHasKey(
                    $position,
                    $constructorParameters,
                    "$context has a parameter position $position outside the constructor.",
                );
                $constructorParameter = $constructorParameters[$position];
            }

            self::assertArrayNotHasKey(
                $constructorParameter->getName(),
                $namedParameters,
                "$context configures '{$constructorParameter->getName()}' twice.",
            );
            $this->assertValueMatchesType(
                $constructorParameter,
                $value,
                $configuration,
                "$context parameter '{$constructorParameter->getName()}'",
            );
        }
    }

    private function assertValueMatchesType(
        ReflectionParameter $parameter,
        mixed $value,
        CoreServiceConfiguration $configuration,
        string $context,
    ): void {
        $type = $parameter->getType();
        if ($type === null) {
            return;
        }

        if ($value === null) {
            self::assertTrue($type->allowsNull(), "$context does not accept null.");
            return;
        }

        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $namedType) {
            if (!$namedType instanceof ReflectionNamedType) {
                continue;
            }

            if ($namedType->isBuiltin()) {
                $matches = match ($namedType->getName()) {
                    'string' => is_string($value),
                    'int' => is_int($value),
                    'float' => is_float($value) || is_int($value),
                    'bool' => is_bool($value),
                    'array' => is_array($value),
                    'iterable' => is_iterable($value),
                    'callable' => is_callable($value),
                    'object' => is_object($value),
                    'mixed' => true,
                    default => false,
                };
                if ($matches) {
                    return;
                }
                continue;
            }

            $className = $namedType->getName();
            if (is_object($value) && $value instanceof $className) {
                return;
            }
            if (is_string($value)
                && (is_a($value, $className, true)
                    || str_starts_with($value, $className . '.')
                    || $configuration->getServiceByIdentifier($value) !== null)
            ) {
                return;
            }
        }

        self::fail(sprintf(
            '%s expects %s but configures %s.',
            $context,
            (string)$type,
            get_debug_type($value),
        ));
    }
}
