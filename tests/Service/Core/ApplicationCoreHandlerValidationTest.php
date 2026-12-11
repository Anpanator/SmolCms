<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\Action\PreControllerActionFacade;
use SmolCms\Service\Core\ApplicationCore;
use SmolCms\Service\Core\ApplicationStartupHandler;
use SmolCms\Service\Core\CliCommandHandler;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\ExceptionResponseService;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\Router;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Factory\RequestFactory;
use SmolCms\Service\Url\PathParamMappingService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class ApplicationCoreHandlerValidationTest extends SimpleTestCase
{
    #[Mock(ServiceBuilder::class)]
    private ServiceBuilder|MockObject $serviceBuilder;

    #[Stub(RoutingConfiguration::class)]
    private RoutingConfiguration|MockObject $routingConfiguration;

    public function testInitRejectsARouteThatPointsToAMissingHandler(): void
    {
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn([
                'BROKEN_ROUTE' => new Route(
                    path: '/broken',
                    method: HttpMethod::GET,
                    controller: ApplicationCoreHandlerValidationTest_Controller::class,
                    handler: 'missingAction',
                ),
            ])
            ->seal();

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage("Route 'BROKEN_ROUTE': handler");
        $this->expectExceptionMessage('missingAction()');
        $this->serviceBuilder->expects(self::never())->method('warmUp');
        $this->createApplicationCore()->init();
    }

    public function testInitRejectsARouteThatPointsToAnUnknownController(): void
    {
        $missingController = 'SmolCms\\Test\\Service\\Core\\UnknownApplicationCoreController';
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn([
                'UNKNOWN_CONTROLLER_ROUTE' => new Route(
                    path: '/unknown-controller',
                    method: HttpMethod::GET,
                    controller: $missingController,
                ),
            ])
            ->seal();

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage("Route 'UNKNOWN_CONTROLLER_ROUTE': handler");
        $this->expectExceptionMessage($missingController . '::getAction()');
        $this->serviceBuilder->expects(self::never())->method('warmUp');
        $this->createApplicationCore()->init();
    }

    public function testInitValidatesEveryRouteAndThenWarmsUpTheGraph(): void
    {
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn([
                'VALID_ROUTE' => new Route(
                    path: '/valid',
                    method: HttpMethod::GET,
                    controller: ApplicationCoreHandlerValidationTest_Controller::class,
                ),
            ])
            ->seal();
        $this->serviceBuilder
            ->expects(self::once())
            ->method('warmUp')
            ->with([ApplicationCoreHandlerValidationTest_Controller::class]);

        $this->createApplicationCore()->init();
    }

    private function createApplicationCore(): ApplicationCore
    {
        $handlerMetadata = new HandlerMetadata();
        $contextService = new ContextService();

        return new ApplicationCore(
            $this->serviceBuilder,
            new ApplicationStartupHandler(),
            new Router($this->routingConfiguration),
            $handlerMetadata,
            $this->createStub(RequestFactory::class),
            new PathParamMappingService(),
            new PreControllerActionFacade(),
            $this->createStub(ExceptionResponseService::class),
            new CliCommandHandler($contextService),
            new CorsService($handlerMetadata, []),
            $contextService,
        );
    }
}

class ApplicationCoreHandlerValidationTest_Controller
{
    public function getAction(): void
    {
    }
}
