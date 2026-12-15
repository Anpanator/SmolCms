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
     * Resolves every configured service and the optional additional identifiers,
     * then freezes the registry so the graph cannot change at request time.
     *
     * @param iterable<string> $additionalServiceIdentifiers
     * @throws ReflectionException
     * @throws InvalidArgumentException
     * @throws AutowireException
     */
    public function warmUp(iterable $additionalServiceIdentifiers = []): void
    {
        $this->buildConfiguredServices();
        foreach ($additionalServiceIdentifiers as $serviceIdentifier) {
            $this->getService($serviceIdentifier);
        }
        $this->serviceRegistry->freeze();
    }

    /**
     * Resolves every service declared in CoreServiceConfiguration.
     *
     * @throws ReflectionException
     * @throws InvalidArgumentException
     * @throws AutowireException
     */
    public function buildConfiguredServices(): void
    {
        foreach ($this->serviceConfiguration->getServiceIdentifiers() as $serviceIdentifier) {
            $this->getService($serviceIdentifier);
        }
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
        $constructorParameters = $this->getConstructorParameters($class);
        if ($constructorParameters === []) {
            return new $class();
        }

        $parameters = $service->getParameters();
        $positionalParameters = [];
        $namedParameters = [];
        foreach ($parameters as $key => $value) {
            if (is_string($key)) {
                $namedParameters[$key] = $value;
            } else {
                $positionalParameters[$key] = $value;
            }
        }

        $constructorParameterNames = array_map(
            static fn(ReflectionParameter $parameter): string => $parameter->getName(),
            $constructorParameters,
        );
        foreach (array_keys($namedParameters) as $name) {
            if (!in_array($name, $constructorParameterNames, true)) {
                throw new InvalidArgumentException(
                    "Unknown named parameter '$name' for service '{$service->getIdentifier()}' ({$class})."
                );
            }
        }

        $lastConstructorParameter = $constructorParameters[array_key_last($constructorParameters)];
        foreach (array_keys($positionalParameters) as $position) {
            if ($position < 0 || ($position >= count($constructorParameters) && !$lastConstructorParameter->isVariadic())) {
                throw new InvalidArgumentException(
                    "Parameter position $position is out of range for service '{$service->getIdentifier()}' ({$class})."
                );
            }
        }

        $builtParameters = [];
        foreach ($constructorParameters as $refParam) {
            $position = $refParam->getPosition();
            $hasNamedValue = array_key_exists($refParam->getName(), $namedParameters);
            $hasPositionalValue = array_key_exists($position, $positionalParameters);
            if ($hasNamedValue && $hasPositionalValue) {
                throw new InvalidArgumentException(
                    "Parameter '{$refParam->getName()}' is configured twice for service "
                    . "'{$service->getIdentifier()}' ({$class})."
                );
            }

            if ($refParam->isVariadic()) {
                $variadicPositionalValues = $positionalParameters
                    |> array_filter(
                        ?,
                        static fn(int|string $key): bool => is_int($key) && $key >= $position,
                        ARRAY_FILTER_USE_KEY,
                    )
                    |> array_values(...);
                if ($hasNamedValue && $variadicPositionalValues !== []) {
                    throw new InvalidArgumentException(
                        "Variadic parameter '{$refParam->getName()}' is configured both by name and position "
                        . "for service '{$service->getIdentifier()}' ({$class})."
                    );
                }
                $variadicValues = $hasNamedValue
                    ? (is_array($namedParameters[$refParam->getName()])
                        ? array_values($namedParameters[$refParam->getName()])
                        : [$namedParameters[$refParam->getName()]])
                    : $variadicPositionalValues;
                foreach ($variadicValues as $value) {
                    $builtParameters[$position++] = $this->resolveConfiguredParameterValue(
                        $refParam,
                        $value,
                        $service->getIdentifier(),
                    );
                }
                continue;
            }

            if (!$hasNamedValue && !$hasPositionalValue) {
                $paramType = $refParam->getType();
                if ($paramType instanceof ReflectionNamedType
                    && !$paramType->isBuiltin()
                    && !$refParam->isDefaultValueAvailable()
                ) {
                    // A class-typed dependency that is not configured is autowired.
                    $builtParameters[$position] = $this->getService($paramType->getName());
                }
                continue;
            }

            $configuredValue = $hasNamedValue
                ? $namedParameters[$refParam->getName()]
                : $positionalParameters[$position];
            $builtParameters[$position] = $this->resolveConfiguredParameterValue(
                $refParam,
                $configuredValue,
                $service->getIdentifier(),
            );
        }
        ksort($builtParameters);
        return new $class(...$builtParameters);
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
     * @return object
     * @throws ReflectionException
     * @throws InvalidArgumentException
     * @throws AutowireException
     */
    private function autowireService(string $class): object
    {
        if (!class_exists($class)) {
            throw new InvalidArgumentException("Cannot find class to build: $class");
        }

        $constructorParameters = $this->getConstructorParameters($class);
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
