<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use ReflectionException;
use ReflectionMethod;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Attribute\AuthorizedResource;
use SmolCms\Service\Core\Attribute\CorsEnabled;
use Throwable;

/**
 * Resolves controller::handler attributes once per process and memoises them so
 * authorization, CORS handling, and route introspection do not each reflect on
 * the same method. A handler that cannot be reflected or whose attributes
 * cannot be read is a configuration error, never public metadata.
 */
class HandlerMetadata
{
    /**
     * @var array<string, array{
     *     authenticated: ?Authenticated,
     *     authorizedResource: ?AuthorizedResource,
     *     corsEnabled: bool
     * }>
     */
    private array $metadata = [];

    public function getAuthenticated(object|string $controller, string $handler): ?Authenticated
    {
        return $this->resolve($controller, $handler)['authenticated'];
    }

    public function getRequiredAccessLevel(object|string $controller, string $handler): ?AccessLevel
    {
        return $this->getAuthenticated($controller, $handler)?->accessLevel;
    }

    public function isApiEnabled(object|string $controller, string $handler): bool
    {
        return $this->getAuthenticated($controller, $handler)?->apiEnabled ?? false;
    }

    public function isCorsEnabled(object|string $controller, string $handler): bool
    {
        return $this->resolve($controller, $handler)['corsEnabled'];
    }

    public function getAuthorizedResource(object|string $controller, string $handler): ?AuthorizedResource
    {
        return $this->resolve($controller, $handler)['authorizedResource'];
    }

    /**
     * Resolves a configured route handler so the whole route table can be
     * validated during startup. Reflection failures are configuration errors,
     * never a public fallback.
     */
    public function validateRoute(string $routeName, string $controllerClass, string $handler): void
    {
        $this->resolve($controllerClass, $handler, $routeName);
    }

    /**
     * @return array{
     *     authenticated: ?Authenticated,
     *     authorizedResource: ?AuthorizedResource,
     *     corsEnabled: bool
     * }
     */
    private function resolve(object|string $controller, string $handler, ?string $routeName = null): array
    {
        $controllerClass = is_string($controller) ? $controller : $controller::class;
        $cacheKey = $controllerClass . '::' . $handler;
        if (isset($this->metadata[$cacheKey])) {
            return $this->metadata[$cacheKey];
        }

        try {
            $method = new ReflectionMethod($controllerClass, $handler);
        } catch (ReflectionException $exception) {
            throw $this->invalidHandlerException(
                $routeName,
                $controllerClass,
                $handler,
                $exception->getMessage(),
                $exception,
            );
        }

        if (!$method->isPublic()) {
            throw $this->invalidHandlerException(
                $routeName,
                $controllerClass,
                $handler,
                'the handler must be public',
            );
        }

        try {
            $authenticatedAttributes = $method->getAttributes(Authenticated::class);
            $authenticated = $authenticatedAttributes === []
                ? null
                : $authenticatedAttributes[0]->newInstance();

            $authorizedResourceAttributes = $method->getAttributes(AuthorizedResource::class);
            $authorizedResource = $authorizedResourceAttributes === []
                ? null
                : $authorizedResourceAttributes[0]->newInstance();
        } catch (Throwable $exception) {
            throw $this->invalidHandlerException(
                $routeName,
                $controllerClass,
                $handler,
                'the handler metadata cannot be read: ' . $exception->getMessage(),
                $exception,
            );
        }

        return $this->metadata[$cacheKey] = [
            'authenticated' => $authenticated,
            'authorizedResource' => $authorizedResource,
            'corsEnabled' => $method->getAttributes(CorsEnabled::class) !== [],
        ];
    }

    private function invalidHandlerException(
        ?string $routeName,
        string $controllerClass,
        string $handler,
        string $reason,
        ?Throwable $previous = null,
    ): InvalidStateException
    {
        $routeContext = $routeName === null ? '' : "Route '$routeName': ";
        return new InvalidStateException(
            sprintf(
                "%shandler %s::%s() is invalid: %s",
                $routeContext,
                $controllerClass,
                $handler,
                rtrim($reason, '.') . '.',
            ),
            previous: $previous,
        );
    }
}
