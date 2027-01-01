<?php
declare(strict_types=1);

namespace SmolCms\Service\Core;

use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;
use SmolCms\Data\Request\Attribute\FromBody;
use SmolCms\Data\Request\Attribute\FromFiles;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Exception\BadRequestException;
use TypeError;

readonly class RequestMapper
{
    const string RAW_REQUEST_PARAM_NAME = 'rawRequest';

    public function __construct()
    {
    }

    /**
     * @param Request $request
     * @param object $controller
     * @param string $handlerMethodName
     * @return ValidatedRequest|Request
     * @throws ReflectionException
     *
     * Maps POST and GET params into a custom data object and validates it.
     * Scans the passed handler method for parameters extending the ValidatedRequest class and maps request parameters
     * of the same name into it.
     *
     * Present POST keys have priority over GET keys unless a constructor parameter uses #[FromQuery];
     * an explicit null POST value still takes priority over a GET value. Absent optional constructor
     * parameters keep their class defaults. Uploaded files are mapped only to constructor parameters
     * marked #[FromFiles].
     *
     * If the handler method has a parameter of the type Request (which contains raw data), it will not map anything
     * and instead return the unmapped request object that was passed to it.
     */
    public function mapRequest(Request $request, object $controller, string $handlerMethodName): ValidatedRequest|Request
    {
        $refController = new ReflectionClass($controller);
        $refParams = $refController->getMethod($handlerMethodName)?->getParameters() ?? [];
        $paramTypeToMapRequest = null;
        $refClassOfClassToMap = null;
        foreach ($refParams as $refParam) {
            $paramType = $refParam->getType();
            // Path parameters and other builtin values are supplied separately by the router.
            if (!$paramType instanceof ReflectionNamedType || $paramType->isBuiltin()) {
                continue;
            }
            // If a plain Request parameter is found, no mapping needs to be done
            if ($paramType->getName() === Request::class) {
                return $request;
            }
            $refClassOfClassToMap = new ReflectionClass($paramType->getName());
            $topAncestor = $this->getTopAncestor($refClassOfClassToMap);
            if ($topAncestor->getName() !== ValidatedRequest::class) {
                continue;
            }
            $paramTypeToMapRequest = $paramType;
        }
        if (!$paramTypeToMapRequest) {
            throw new RuntimeException("No Request parameter found for {$refController->getName()}::{$handlerMethodName}");
        }

        if (!$refClassOfClassToMap->isReadOnly()) {
            throw new RuntimeException("Request class {$paramTypeToMapRequest->getName()} to be mapped must be declared readonly");
        }

        $paramsToMap = $refClassOfClassToMap->getConstructor()?->getParameters();
        $mappedParams = [self::RAW_REQUEST_PARAM_NAME => $request];
        foreach ($paramsToMap as $paramToMap) {
            $name = $paramToMap->getName();
            if ($name === self::RAW_REQUEST_PARAM_NAME) {
                continue;
            }
            [$hasValue, $value] = $this->resolveParameterValue($request, $paramToMap, $name);
            if (!$hasValue) {
                if ($paramToMap->isOptional()) {
                    continue;
                }
                $value = null;
            }
            $mappedParams[$name] = $value;
        }

        $class = $refClassOfClassToMap->getName();
        try {
            $mappedRequest = new $class(...$mappedParams);
        } catch (TypeError $e) {
            throw new BadRequestException(
                "Could not map request parameters to {$class} for {$refController->getName()}::{$handlerMethodName}",
                0,
                $e
            );
        }
        return $mappedRequest;
    }

    /**
     * Resolves a constructor parameter from the request and reports whether a
     * source supplied a value. Key presence selects the source, so an explicit
     * null body value is not replaced by a query value.
     *
     * @return array{bool, mixed}
     */
    private function resolveParameterValue(
        Request $request,
        ReflectionParameter $parameter,
        string $name,
    ): array {
        if ($parameter->getAttributes(FromFiles::class) !== []) {
            return $request->files === null
                ? [false, null]
                : [true, $request->files];
        }
        if ($parameter->getAttributes(FromBody::class) !== []) {
            return $request->postParams === null
                ? [false, null]
                : [true, $request->postParams];
        }
        if ($parameter->getAttributes(FromQuery::class) !== []) {
            return self::findParameter($request->getParams, $name);
        }
        // POST params have higher priority in case of name conflicts, unless the FromQuery attribute was set.
        $postValue = self::findParameter($request->postParams, $name);
        return $postValue[0]
            ? $postValue
            : self::findParameter($request->getParams, $name);
    }

    /**
     * @param array<array-key, mixed>|null $params
     * @return array{bool, mixed}
     */
    private static function findParameter(?array $params, string $name): array
    {
        if ($params !== null && array_key_exists($name, $params)) {
            return [true, $params[$name]];
        }

        return [false, null];
    }

    private function getTopAncestor(ReflectionClass $reflectionClass): ReflectionClass
    {
        $parentClass = $reflectionClass->getParentClass();
        return $parentClass
            ? $this->getTopAncestor($parentClass)
            : $reflectionClass;
    }
}
