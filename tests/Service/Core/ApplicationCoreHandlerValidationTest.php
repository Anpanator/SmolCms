<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Response\Response;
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

    #[Mock(ExceptionResponseService::class)]
    private ExceptionResponseService|MockObject $exceptionResponseService;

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
        $this->exceptionResponseService
            ->expects(self::once())
            ->method('createResponseFromException')
            ->with(self::callback(static function (InvalidStateException $exception): bool {
                return str_contains($exception->getMessage(), "Route 'BROKEN_ROUTE': handler")
                    && str_contains($exception->getMessage(), 'missingAction()');
            }))
            ->willReturn(new Response(HttpStatus::INTERNAL_SERVER_ERROR))
            ->seal();
        $this->serviceBuilder->expects(self::never())->method('warmUp');

        $response = $this->createApplicationCore()->init();

        self::assertNotNull($response);
        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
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
        $this->exceptionResponseService
            ->expects(self::once())
            ->method('createResponseFromException')
            ->with(self::callback(static function (InvalidStateException $exception) use ($missingController): bool {
                return str_contains($exception->getMessage(), "Route 'UNKNOWN_CONTROLLER_ROUTE': handler")
                    && str_contains($exception->getMessage(), $missingController . '::getAction()');
            }))
            ->willReturn(new Response(HttpStatus::INTERNAL_SERVER_ERROR))
            ->seal();
        $this->serviceBuilder->expects(self::never())->method('warmUp');

        $response = $this->createApplicationCore()->init();

        self::assertNotNull($response);
        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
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
        $this->exceptionResponseService
            ->expects(self::never())
            ->method('createResponseFromException');

        self::assertNull($this->createApplicationCore()->init());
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
            $this->exceptionResponseService,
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
