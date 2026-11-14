<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Controller\IndexController;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Service\Core\Router;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class RouterTest extends SimpleTestCase
{
    private Router $router;
    #[Stub(RoutingConfiguration::class)]
    private RoutingConfiguration|MockObject $routingConfiguration;

    public function testGetRouteByUrlAndMethod_successSimpleUrl()
    {
        $path = '/example';
        $url = new Url(
            protocol: 'https',
            host: 'example.com',
            path: $path,
        );
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn(
                [
                    new Route(path: $path, method: HttpMethod::GET, controller: IndexController::class),
                    $postRoute = new Route(path: $path, method: HttpMethod::POST, controller: IndexController::class),
                    new Route(path: $path, method: HttpMethod::PUT, controller: IndexController::class),
                ]
            )
            ->seal();
        $result = $this->router->getRouteByUrlAndMethod($url, HttpMethod::POST);
        self::assertNotNull($result);
        self::assertSame($postRoute, $result);
    }

    public function testGetRouteByUrlAndMethod_successUrlWithPathParams()
    {
        $simplePath = '/example';
        $pathWithParams = '/{coolParam}/{fancyParam}/';

        $url = new Url(
            protocol: 'https',
            host: 'example.com',
            path: '/coolParamValue/fancyParamValue',
        );
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn(
                [
                    new Route(path: $simplePath, method: HttpMethod::GET, controller: IndexController::class),
                    new Route(path: $simplePath, method: HttpMethod::POST, controller: IndexController::class),
                    new Route(path: $simplePath, method: HttpMethod::PUT, controller: IndexController::class),
                    $complexRoute = new Route(
                        path: $pathWithParams,
                        method: HttpMethod::POST,
                        controller: IndexController::class,
                        handler: 'pathParamAction'
                    )
                ]
            )
            ->seal();
        $result = $this->router->getRouteByUrlAndMethod($url, HttpMethod::POST);
        self::assertNotNull($result);
        self::assertSame($complexRoute, $result);
    }

    public function testGetAllowedMethods_returnsEveryMethodForMatchingPath(): void
    {
        $url = new Url(protocol: 'https', host: 'example.com', path: '/resource/');
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn(
                [
                    new Route(path: '/resource', method: HttpMethod::GET, controller: IndexController::class),
                    new Route(path: '/resource', method: HttpMethod::POST, controller: IndexController::class),
                    new Route(path: '/resource', method: HttpMethod::GET, controller: IndexController::class),
                    new Route(path: '/other', method: HttpMethod::DELETE, controller: IndexController::class),
                ]
            )
            ->seal();

        $result = $this->router->getAllowedMethods($url);

        self::assertSame([HttpMethod::GET, HttpMethod::POST], $result);
    }

    public function testGetAllowedMethods_returnsEmptyListForUnknownPath(): void
    {
        $url = new Url(protocol: 'https', host: 'example.com', path: '/unknown');
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn([
                new Route(path: '/resource', method: HttpMethod::GET, controller: IndexController::class),
            ])
            ->seal();

        self::assertSame([], $this->router->getAllowedMethods($url));
    }

    public function testGetControllerIdentifiers_returnsEachControllerOnce(): void
    {
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn([
                new Route(path: '/a', method: HttpMethod::GET, controller: IndexController::class),
                new Route(path: '/b', method: HttpMethod::POST, controller: IndexController::class),
                new Route(path: '/c', method: HttpMethod::GET, controller: \SmolCms\Controller\HealthController::class),
            ])
            ->seal();

        self::assertSame(
            [IndexController::class, \SmolCms\Controller\HealthController::class],
            $this->router->getControllerIdentifiers(),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->router = new Router($this->routingConfiguration);
    }
}
