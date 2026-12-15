<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;


use SmolCms\Config\RoutingConfiguration;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;

class Router
{
    private const TRAILING_URL_CHARS_TO_REMOVE = ' /';

    /** @var array<string, array<int, string>> */
    private array $routePartsByPath = [];

    /**
     * Router constructor.
     * @param RoutingConfiguration $routingConfiguration
     */
    public function __construct(private RoutingConfiguration $routingConfiguration)
    {
    }

    /**
     * Returns every controller class used by the route table exactly once, so
     * the service graph can build them during warm-up.
     *
     * @return list<string>
     */
    public function getControllerIdentifiers(): array
    {
        $controllerIdentifiers = [];
        foreach ($this->routingConfiguration->getRoutes() as $route) {
            $controllerIdentifiers[$route->controller] = $route->controller;
        }

        return array_values($controllerIdentifiers);
    }

    /**
     * @return array<string, Route>
     */
    public function getRoutes(): array
    {
        return $this->routingConfiguration->getRoutes();
    }

    public function getRouteByUrlAndMethod(Url $url, HttpMethod $method): ?Route
    {
        if (!$url->path) {
            return null;
        }
        $actualUrlParts = $this->splitPath($url->path);
        if (!$actualUrlParts) {
            return null;
        }
        $actualUrlPartsCnt = count($actualUrlParts);
        /** @var Route $route */
        foreach ($this->routingConfiguration->getRoutes() as $route) {
            if ($route->method !== $method) {
                continue;
            }

            $routeParts = $this->splitPath($route->path);
            if (!$routeParts || $actualUrlPartsCnt !== count($routeParts)) {
                continue;
            }

            if ($this->urlPartsMatch($actualUrlParts, $routeParts)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * Returns every HTTP method registered for the URL path, ignoring the method
     * itself. Used to answer 405 Method Not Allowed with an Allow header.
     *
     * @return array<HttpMethod>
     */
    public function getAllowedMethods(Url $url): array
    {
        if (!$url->path) {
            return [];
        }
        $actualUrlParts = $this->splitPath($url->path);
        if (!$actualUrlParts) {
            return [];
        }
        $actualUrlPartsCnt = count($actualUrlParts);
        $methods = [];
        foreach ($this->routingConfiguration->getRoutes() as $route) {
            $routeParts = $this->splitPath($route->path);
            if (!$routeParts || $actualUrlPartsCnt !== count($routeParts)) {
                continue;
            }
            if ($this->urlPartsMatch($actualUrlParts, $routeParts)) {
                $methods[$route->method->value] = $route->method;
            }
        }

        return array_values($methods);
    }

    /** @return array<int, string> */
    private function splitPath(string $path): array
    {
        return $this->routePartsByPath[$path]
            ??= $path
                |> rtrim(?, self::TRAILING_URL_CHARS_TO_REMOVE)
                |> explode('/', ?);
    }

    /**
     * Array indices MUST be numeric and in the same order
     *
     * @param array $actualUrlParts
     * @param array $routeParts
     * @return bool
     */
    private function urlPartsMatch(array $actualUrlParts, array $routeParts): bool
    {
        foreach ($routeParts as $i => $routePart) {
            if ($routePart === '' || $routePart[0] === '{' || $routePart === $actualUrlParts[$i]) {
                continue;
            }
            return false;
        }
        // All parts were either empty, a placeholder or matched exactly, so this is the correct route
        return true;
    }
}
