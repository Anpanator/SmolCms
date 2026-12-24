<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use ReflectionMethod;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Controller\ClientIpController;
use SmolCms\Controller\GlobalSettingsController;
use SmolCms\Controller\HealthController;
use SmolCms\Controller\IndexController;
use SmolCms\Controller\UserProfileController;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\RouteEnum;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\HealthService;
use SmolCms\TestUtils\SimpleTestCase;

class RoutingConfigurationTest extends SimpleTestCase
{
    private RoutingConfiguration $routingConfiguration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->routingConfiguration = new RoutingConfiguration();
    }

    public function testEveryRouteIsKeyedByARouteEnumCaseName(): void
    {
        $routeEnumNames = array_map(
            static fn(RouteEnum $route): string => $route->name,
            RouteEnum::cases(),
        );

        foreach (array_keys($this->routingConfiguration->getRoutes()) as $routeKey) {
            self::assertContains($routeKey, $routeEnumNames, "Route key '$routeKey' is not a RouteEnum case.");
        }
    }

    public function testEveryRouteEnumCaseIsRegistered(): void
    {
        $routeKeys = array_keys($this->routingConfiguration->getRoutes());

        foreach (RouteEnum::cases() as $route) {
            self::assertContains(
                $route->name,
                $routeKeys,
                "RouteEnum::{$route->name} has no RoutingConfiguration entry.",
            );
        }
    }

    public function testRouteTableHasNoDuplicateMethodAndPathPairs(): void
    {
        $pairs = [];
        foreach ($this->routingConfiguration->getRoutes() as $routeKey => $route) {
            $pair = $route->method->value . ' ' . $route->path;
            if (isset($pairs[$pair])) {
                self::fail("Duplicate route $pair (keys: {$pairs[$pair]} and $routeKey).");
            }
            $pairs[$pair] = $routeKey;
            self::assertStringStartsWith('/', $route->path);
        }
    }

    public function testEveryRouteHandlerMethodExists(): void
    {
        foreach ($this->routingConfiguration->getRoutes() as $routeKey => $route) {
            self::assertTrue(class_exists($route->controller), "Route $routeKey has an unknown controller.");
            $handler = $route->getHandlerOrDefault();
            self::assertTrue(
                method_exists($route->controller, $handler),
                "Route $routeKey points to missing handler {$route->controller}::{$handler}().",
            );
            $reflectionMethod = new ReflectionMethod($route->controller, $handler);
            self::assertTrue($reflectionMethod->isPublic(), "Route $routeKey handler must be public.");
        }
    }

    public function testEveryRouteEnumCaseHasTheSameValueInTheClientRouteMap(): void
    {
        $routesJs = file_get_contents(ROOT_DIR . '/public/js/routes.js');
        self::assertIsString($routesJs);
        preg_match_all(
            "/^\\s*([A-Z][A-Z0-9_]*):\\s*'([^']*)',?\\s*$/m",
            $routesJs,
            $matches,
            PREG_SET_ORDER,
        );
        $clientRoutes = [];
        foreach ($matches as [, $name, $value]) {
            $clientRoutes[$name] = $value;
        }

        foreach (RouteEnum::cases() as $route) {
            self::assertArrayHasKey(
                $route->name,
                $clientRoutes,
                "RouteEnum::{$route->name} is missing from public/js/routes.js.",
            );
            self::assertSame(
                $route->path(),
                $clientRoutes[$route->name],
                "RouteEnum::{$route->name} and public/js/routes.js disagree.",
            );
        }
    }

    public function testRetiredThumbnailRouteIsNotRegistered(): void
    {
        $paths = array_map(
            static fn($route): string => $route->path,
            $this->routingConfiguration->getRoutes(),
        );

        self::assertNotContains('/api/image/thumb', $paths);
        self::assertNotContains('/internal/img/thumb/', $paths);
    }

    public function testTaskSuggestRoutePrecedesTaskIdAndAllowsApiKeys(): void
    {
        $routes = $this->routingConfiguration->getRoutes();
        $routeKeys = array_keys($routes);
        $suggestPosition = array_search(RouteEnum::API_PROJECT_TASK_SUGGEST->name, $routeKeys, true);
        $taskPosition = array_search(RouteEnum::API_PROJECT_TASK->name, $routeKeys, true);
        self::assertIsInt($suggestPosition);
        self::assertIsInt($taskPosition);
        self::assertTrue($suggestPosition < $taskPosition);

        $route = $routes[RouteEnum::API_PROJECT_TASK_SUGGEST->name];
        self::assertSame('/api/projects/tasks/suggest', $route->path);
        self::assertSame(HttpMethod::GET, $route->method);
        self::assertSame('suggestAction', $route->getHandlerOrDefault());
        $metadata = new HandlerMetadata();
        self::assertSame(
            AccessLevel::NOVICE,
            $metadata->getRequiredAccessLevel($route->controller, $route->getHandlerOrDefault()),
        );
        self::assertTrue($metadata->isApiEnabled($route->controller, $route->getHandlerOrDefault()));
    }

    public function testThemeRouteIsACookieAuthenticatedPatchEndpoint(): void
    {
        $routes = $this->routingConfiguration->getRoutes();
        self::assertArrayHasKey(RouteEnum::API_PROFILE_THEME->name, $routes);
        $route = $routes[RouteEnum::API_PROFILE_THEME->name];
        self::assertSame('/api/profile/theme', $route->path);
        self::assertSame(HttpMethod::PATCH, $route->method);
        self::assertSame(UserProfileController::class, $route->controller);
        self::assertSame('patchThemeAction', $route->getHandlerOrDefault());

        $metadata = new HandlerMetadata();
        self::assertSame(
            AccessLevel::NOVICE,
            $metadata->getRequiredAccessLevel($route->controller, $route->getHandlerOrDefault()),
        );
        self::assertFalse($metadata->isApiEnabled($route->controller, $route->getHandlerOrDefault()));
    }

    public function testGlobalSettingsRoutesUseInternalPageAndModApi(): void
    {
        $routes = $this->routingConfiguration->getRoutes();
        $pageRoute = $routes[RouteEnum::GLOBAL_SETTINGS->name] ?? null;
        self::assertNotNull($pageRoute);
        self::assertSame('/internal/settings', $pageRoute->path);
        self::assertSame(HttpMethod::GET, $pageRoute->method);
        self::assertSame(IndexController::class, $pageRoute->controller);

        $getRoute = $routes[RouteEnum::API_GLOBAL_SETTINGS->name] ?? null;
        self::assertNotNull($getRoute);
        self::assertSame('/api/global-settings', $getRoute->path);
        self::assertSame(HttpMethod::GET, $getRoute->method);
        self::assertSame(GlobalSettingsController::class, $getRoute->controller);
        self::assertSame('getAction', $getRoute->getHandlerOrDefault());

        $postRoute = $routes[RouteEnum::API_GLOBAL_SETTINGS_POST->name] ?? null;
        self::assertNotNull($postRoute);
        self::assertSame('/api/global-settings', $postRoute->path);
        self::assertSame(HttpMethod::POST, $postRoute->method);
        self::assertSame(GlobalSettingsController::class, $postRoute->controller);
        self::assertSame('postAction', $postRoute->getHandlerOrDefault());

        $metadata = new HandlerMetadata();
        foreach ([$getRoute, $postRoute] as $route) {
            self::assertSame(
                AccessLevel::MOD,
                $metadata->getRequiredAccessLevel($route->controller, $route->getHandlerOrDefault()),
            );
            self::assertFalse($metadata->isApiEnabled($route->controller, $route->getHandlerOrDefault()));
        }
    }

    public function testClientIpRouteIsPublicAndHandledByTheClientIpController(): void
    {
        $routes = $this->routingConfiguration->getRoutes();
        self::assertArrayHasKey(RouteEnum::CLIENT_IP->name, $routes);
        $route = $routes[RouteEnum::CLIENT_IP->name];

        self::assertSame('/client-ip', $route->path);
        self::assertSame(HttpMethod::GET, $route->method);
        self::assertSame(ClientIpController::class, $route->controller);
        $handler = $route->getHandlerOrDefault();
        self::assertSame('getAction', $handler);

        $controller = new ClientIpController();
        $metadata = new HandlerMetadata();
        self::assertNull(
            $metadata->getAuthenticated($controller, $handler),
            'The client IP endpoint must stay reachable without a session or API key.',
        );
        self::assertNull($metadata->getRequiredAccessLevel($controller, $handler));
        self::assertFalse($metadata->isApiEnabled($controller, $handler));
        self::assertFalse($metadata->isCorsEnabled($controller, $handler));
    }

    public function testHealthRouteIsPublicAndHandledByTheHealthController(): void
    {
        $routes = $this->routingConfiguration->getRoutes();
        self::assertArrayHasKey(RouteEnum::HEALTHZ->name, $routes);
        $route = $routes[RouteEnum::HEALTHZ->name];

        self::assertSame(RouteEnum::HEALTHZ->path(), $route->path);
        self::assertSame(HttpMethod::GET, $route->method);
        self::assertSame(HealthController::class, $route->controller);
        $handler = $route->getHandlerOrDefault();
        self::assertSame('getAction', $handler);

        $controller = new HealthController($this->createStub(HealthService::class));
        $metadata = new HandlerMetadata();
        self::assertNull(
            $metadata->getAuthenticated($controller, $handler),
            'The health endpoint must stay reachable without a session or API key.',
        );
        self::assertNull($metadata->getRequiredAccessLevel($controller, $handler));
        self::assertFalse($metadata->isApiEnabled($controller, $handler));
    }
}
