<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use ReflectionParameter;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Exception\AutowireException;

class ServiceBuilder implements ServiceResolver
{
    /**
     * Constructor metadata is cached per class: autowiring and configured
     * services share it, and repeated resolutions never reflect again.
     *
     * @var array<class-string, list<ReflectionParameter>>
     */
    private array $reflectionMetadata = [];

    /**
     * ServiceBuilder constructor.
     * @param CoreServiceConfiguration $serviceConfiguration
     * @param ServiceRegistry $serviceRegistry
     */
    public function __construct(
        private CoreServiceConfiguration $serviceConfiguration,
        private ServiceRegistry          $serviceRegistry
    ) {
        $this->serviceRegistry->addService($this::class, $this);
        $this->serviceRegistry->addService($this->serviceRegistry::class, $this->serviceRegistry);
        $this->serviceRegistry->addService($this->serviceConfiguration::class, $this->serviceConfiguration);
    }

    /**
     * @param string $serviceName
     * @return object
     * @throws ReflectionException
     * @throws InvalidArgumentException
     * @throws AutowireException
     */
    public function getService(string $serviceName): object
    {
        if ($service = $this->serviceRegistry->getService($serviceName)) {
            return $service;
        }
        if ($serviceConfig = $this->serviceConfiguration->getServiceByIdentifier($serviceName)) {
            $service = $this->buildServiceFromConfiguration($serviceConfig);
        } else {
            $service = $this->autowireService($serviceName);
        }
        $this->serviceRegistry->addService($serviceName, $service);
        return $service;
    }

    /**
     * @param Service $service
     * @return object
     * @throws ReflectionException
     */
    private function buildServiceFromConfiguration(Service $service): object
    {
        $class = $service->getClass();
        $constructorParameters = $this->requireConstructorParameters($class);
        if ($constructorParameters === []) {
            return new $class();
        }

        [$positionalParameters, $namedParameters] = $this->splitConfiguredParameters($service->getParameters());
        $this->validateNamedParameters($namedParameters, $constructorParameters, $service);
        $this->validatePositionalParameters($positionalParameters, $constructorParameters, $service);

        $builtParameters = $this->buildConstructorParameters(
            $constructorParameters,
            $namedParameters,
            $positionalParameters,
            $service,
        );
        return new $class(...$builtParameters);
    }

    /**
     * @param array<int|string, mixed> $parameters
     * @return array{array<int, mixed>, array<string, mixed>}
     */
    private function splitConfiguredParameters(array $parameters): array
    {
        $positionalParameters = [];
        $namedParameters = [];
        foreach ($parameters as $key => $value) {
            if (is_string($key)) {
                $namedParameters[$key] = $value;
            } else {
                $positionalParameters[$key] = $value;
            }
        }
        return [$positionalParameters, $namedParameters];
    }

    /**
     * @param array<string, mixed> $namedParameters
     * @param list<ReflectionParameter> $constructorParameters
     */
    private function validateNamedParameters(
        array   $namedParameters,
        array   $constructorParameters,
        Service $service,
    ): void {
        $constructorParameterNames = array_map(
            static fn(ReflectionParameter $parameter): string => $parameter->getName(),
            $constructorParameters,
        );
        foreach (array_keys($namedParameters) as $name) {
            if (!in_array($name, $constructorParameterNames, true)) {
                throw new InvalidArgumentException(
                    "Unknown named parameter '$name' for service '{$service->getIdentifier()}' "
                    . "({$service->getClass()})."
                );
            }
        }
    }

    /**
     * @param array<int, mixed> $positionalParameters
     * @param list<ReflectionParameter> $constructorParameters
     */
    private function validatePositionalParameters(
        array   $positionalParameters,
        array   $constructorParameters,
        Service $service,
    ): void {
        $lastConstructorParameter = $constructorParameters[array_key_last($constructorParameters)];
        foreach (array_keys($positionalParameters) as $position) {
            if ($position < 0 || ($position >= count($constructorParameters) && !$lastConstructorParameter->isVariadic())) {
                throw new InvalidArgumentException(
                    "Parameter position $position is out of range for service "
                    . "'{$service->getIdentifier()}' ({$service->getClass()})."
                );
            }
        }
    }

    /**
     * @param list<ReflectionParameter> $constructorParameters
     * @param array<string, mixed> $namedParameters
     * @param array<int, mixed> $positionalParameters
     * @return array<int, mixed>
     * @throws ReflectionException
     */
    private function buildConstructorParameters(
        array   $constructorParameters,
        array   $namedParameters,
        array   $positionalParameters,
        Service $service,
    ): array {
        $builtParameters = [];
        foreach ($constructorParameters as $refParam) {
            $this->assertParameterNotConfiguredTwice($refParam, $namedParameters, $positionalParameters, $service);
            if ($refParam->isVariadic()) {
                $builtParameters += $this->resolveVariadicParameter(
                    $refParam,
                    $namedParameters,
                    $positionalParameters,
                    $service,
                );
                continue;
            }
            $builtParameters += $this->resolveConstructorParameter(
                $refParam,
                $namedParameters,
                $positionalParameters,
                $service,
            );
        }
        ksort($builtParameters);
        return $builtParameters;
    }

    /**
     * @param array<string, mixed> $namedParameters
     * @param array<int, mixed> $positionalParameters
     */
    private function assertParameterNotConfiguredTwice(
        ReflectionParameter $refParam,
        array               $namedParameters,
        array               $positionalParameters,
        Service             $service,
    ): void {
        if (array_key_exists($refParam->getName(), $namedParameters)
            && array_key_exists($refParam->getPosition(), $positionalParameters)
        ) {
            throw new InvalidArgumentException(
                "Parameter '{$refParam->getName()}' is configured twice for service "
                . "'{$service->getIdentifier()}' ({$service->getClass()})."
            );
        }
    }

    /**
     * @param array<string, mixed> $namedParameters
     * @param array<int, mixed> $positionalParameters
     * @return array<int, mixed> Resolved values keyed by constructor position.
     * @throws ReflectionException
     */
    private function resolveVariadicParameter(
        ReflectionParameter $refParam,
        array               $namedParameters,
        array               $positionalParameters,
        Service             $service,
    ): array {
        $position = $refParam->getPosition();
        $parameterName = $refParam->getName();
        $variadicPositionalValues = $positionalParameters
            |> array_filter(
                ?,
                static fn(int|string $key): bool => is_int($key) && $key >= $position,
                ARRAY_FILTER_USE_KEY,
            )
            |> array_values(...);
        $hasNamedValue = array_key_exists($parameterName, $namedParameters);
        if ($hasNamedValue && $variadicPositionalValues !== []) {
            throw new InvalidArgumentException(
                "Variadic parameter '$parameterName' is configured both by name and position "
                . "for service '{$service->getIdentifier()}' ({$service->getClass()})."
            );
        }
        $variadicValues = $hasNamedValue
            ? $this->normalizeVariadicValues($namedParameters[$parameterName])
            : $variadicPositionalValues;
        $resolvedValues = [];
        foreach ($variadicValues as $value) {
            $resolvedValues[$position++] = $this->resolveConfiguredParameterValue(
                $refParam,
                $value,
                $service->getIdentifier(),
            );
        }
        return $resolvedValues;
    }

    /**
     * @return list<mixed>
     */
    private function normalizeVariadicValues(mixed $configuration): array
    {
        return is_array($configuration) ? array_values($configuration) : [$configuration];
    }

    /**
     * @param array<string, mixed> $namedParameters
     * @param array<int, mixed> $positionalParameters
     * @return array<int, mixed> Resolved value keyed by constructor position, or empty when omitted.
     * @throws ReflectionException
     */
    private function resolveConstructorParameter(
        ReflectionParameter $refParam,
        array               $namedParameters,
        array               $positionalParameters,
        Service             $service,
    ): array {
        $position = $refParam->getPosition();
        $parameterName = $refParam->getName();
        $hasNamedValue = array_key_exists($parameterName, $namedParameters);
        $hasPositionalValue = array_key_exists($position, $positionalParameters);

        if (!$hasNamedValue && !$hasPositionalValue) {
            $paramType = $refParam->getType();
            if ($paramType instanceof ReflectionNamedType
                && !$paramType->isBuiltin()
                && !$refParam->isDefaultValueAvailable()
            ) {
                // A class-typed dependency that is not configured is autowired.
                return [$position => $this->getService($paramType->getName())];
            }
            return [];
        }

        $configuredValue = $hasNamedValue
            ? $namedParameters[$parameterName]
            : $positionalParameters[$position];
        return [
            $position => $this->resolveConfiguredParameterValue(
                $refParam,
                $configuredValue,
                $service->getIdentifier(),
            ),
        ];
    }

    private function resolveConfiguredParameterValue(
        ReflectionParameter $refParam,
        mixed               $value,
        string              $serviceIdentifier,
    ): mixed
    {
        $paramType = $refParam->getType();
        if (!($paramType instanceof ReflectionNamedType) || $paramType->isBuiltin()) {
            return $value;
        }
        if (is_object($value)) {
            return $value;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException(
                "Parameter '{$refParam->getName()}' of service '$serviceIdentifier' expects a service identifier."
            );
        }
        return $this->getService($value);
    }

    /**
     * @param string $class
     * @return list<ReflectionParameter>
     * @throws ReflectionException
     */
    private function requireConstructorParameters(string $class): array
    {
        if (!class_exists($class)) {
            throw new InvalidArgumentException("Cannot find class to build: $class");
        }
        return $this->getConstructorParameters($class);
    }

    /**
     * @param string $class
     * @return object
     * @throws ReflectionException
     * @throws InvalidArgumentException
     * @throws AutowireException
     */
    private function autowireService(string $class): object
    {
        $constructorParameters = $this->requireConstructorParameters($class);
        if ($constructorParameters === []) {
            return new $class();
        }

        $builtParameters = [];
        foreach ($constructorParameters as $refParam) {
            $paramType = $refParam->getType();
            if (!($paramType instanceof ReflectionNamedType)) {
                throw new AutowireException("Cannot autowire untyped parameter on class: $class");
            }
            if ($paramType->isBuiltin()) {
                throw new AutowireException(
                    "Cannot autowire builtin type: {$paramType->getName()} on class: $class"
                );
            }
            $builtParameters[$refParam->getPosition()] = $this->getService($paramType->getName());
        }
        ksort($builtParameters);
        return new $class(...$builtParameters);
    }

    /**
     * @param class-string $class
     * @return list<ReflectionParameter>
     * @throws ReflectionException
     */
    private function getConstructorParameters(string $class): array
    {
        if (!isset($this->reflectionMetadata[$class])) {
            $constructor = (new ReflectionClass($class))->getConstructor();
            $this->reflectionMetadata[$class] = $constructor?->getParameters() ?? [];
        }
        return $this->reflectionMetadata[$class];
    }
}
