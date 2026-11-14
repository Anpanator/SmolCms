<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use ReflectionException;
use ReflectionMethod;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Attribute\CorsEnabled;

/**
 * Resolves controller::handler attributes once per process and memoises them so
 * authorization, CORS handling, and route introspection do not each reflect on
 * the same method.
 */
class HandlerMetadata
{
    /**
     * @var array<string, array{authenticated: ?Authenticated, corsEnabled: bool}>
     */
    private array $metadata = [];

    public function getAuthenticated(object $controller, string $handler): ?Authenticated
    {
        return $this->resolve($controller, $handler)['authenticated'];
    }

    public function getRequiredAccessLevel(object $controller, string $handler): ?AccessLevel
    {
        return $this->getAuthenticated($controller, $handler)?->accessLevel;
    }

    public function isApiEnabled(object $controller, string $handler): bool
    {
        return $this->getAuthenticated($controller, $handler)?->apiEnabled ?? false;
    }

    public function isCorsEnabled(object $controller, string $handler): bool
    {
        return $this->resolve($controller, $handler)['corsEnabled'];
    }

    /**
     * @return array{authenticated: ?Authenticated, corsEnabled: bool}
     */
    private function resolve(object $controller, string $handler): array
    {
        $cacheKey = $controller::class . '::' . $handler;
        if (isset($this->metadata[$cacheKey])) {
            return $this->metadata[$cacheKey];
        }

        try {
            $method = new ReflectionMethod($controller, $handler);
        } catch (ReflectionException) {
            return $this->metadata[$cacheKey] = [
                'authenticated' => null,
                'corsEnabled' => false,
            ];
        }

        $authenticatedAttributes = $method->getAttributes(Authenticated::class);
        $authenticated = $authenticatedAttributes === []
            ? null
            : $authenticatedAttributes[0]->newInstance();

        return $this->metadata[$cacheKey] = [
            'authenticated' => $authenticated,
            'corsEnabled' => $method->getAttributes(CorsEnabled::class) !== [],
        ];
    }
}
