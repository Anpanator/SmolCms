<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use InvalidArgumentException;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\AutowireException;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\Action\PreControllerAction;
use SmolCms\Service\Core\Action\PreControllerActionFacade;
use SmolCms\Service\Core\ApplicationCore;
use SmolCms\Service\Core\ApplicationStartupHandler;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\ExceptionResponseService;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\Core\Router;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Factory\RequestFactory;
use SmolCms\Service\Url\PathParamMappingService;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestLogFiles;
use SmolCms\TestUtils\TestServices\TestContextService;

class ApplicationCoreHandlerValidationTest extends SimpleTestCase
{
    public function testInitRunsStartupActionsWithoutValidatingRoutesOrBuildingTheGraph(): void
    {
        $routingConfiguration = $this->createMock(RoutingConfiguration::class);
        $routingConfiguration->expects(self::never())->method('getRoutes');
        $serviceBuilder = $this->createMock(ServiceBuilder::class);
        $serviceBuilder->expects(self::never())->method('getService');
        $exceptionResponseService = $this->createMock(ExceptionResponseService::class);
        $exceptionResponseService->expects(self::never())->method('createResponseFromException');
        $context = $this->createContextService();

        $response = $this->createApplicationCore(
            $routingConfiguration,
            $context,
            $exceptionResponseService,
            $serviceBuilder,
        )->init();

        self::assertNull($response);
        $requestId = $context->getContext(ContextKey::REQUEST_ID);
        self::assertIsString($requestId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $requestId);
    }

    public function testRequestWithMissingControllerReturnsLoggedEmpty500WithRequestId(): void
    {
        $context = $this->createContextService();
        $infoLogPath = TestLogFiles::createLogFilePath('missing-controller-info');
        $errorLogPath = TestLogFiles::createLogFilePath('missing-controller-error');
        $loggingService = new LoggingService($infoLogPath, $errorLogPath, $context);
        $missingController = 'SmolCms\\Test\\Service\\Core\\MissingApplicationCoreController';
        $routingConfiguration = $this->createMock(RoutingConfiguration::class);
        $routingConfiguration
            ->expects(self::once())
            ->method('getRoutes')
            ->willReturn([
                'BROKEN_ROUTE' => new Route(
                    path: '/broken',
                    method: HttpMethod::GET,
                    controller: $missingController,
                ),
            ])
            ->seal();
        $serviceBuilder = $this->createMock(ServiceBuilder::class);
        $serviceBuilder
            ->expects(self::once())
            ->method('getService')
            ->with($missingController)
            ->willThrowException(new InvalidArgumentException("Cannot find class to build: $missingController"))
            ->seal();

        $response = $this->createApplicationCore(
            $routingConfiguration,
            $context,
            new ExceptionResponseService($loggingService),
            $serviceBuilder,
        )->simulateRequest($this->createRequest('/broken'));

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
        $this->assertLogged500($context, $infoLogPath, $errorLogPath, InvalidArgumentException::class, $missingController);
    }

    public function testRequestWithUnresolvableControllerDependencyReturnsLoggedEmpty500WithRequestId(): void
    {
        $context = $this->createContextService();
        $infoLogPath = TestLogFiles::createLogFilePath('unresolvable-dependency-info');
        $errorLogPath = TestLogFiles::createLogFilePath('unresolvable-dependency-error');
        $loggingService = new LoggingService($infoLogPath, $errorLogPath, $context);
        $routingConfiguration = $this->createMock(RoutingConfiguration::class);
        $routingConfiguration
            ->expects(self::once())
            ->method('getRoutes')
            ->willReturn([
                'BROKEN_ROUTE' => new Route(
                    path: '/broken',
                    method: HttpMethod::GET,
                    controller: ApplicationCoreHandlerValidationTest_UnbuildableController::class,
                ),
            ])
            ->seal();
        $serviceBuilder = new ServiceBuilder(new CoreServiceConfiguration(), new ServiceRegistry());

        $response = $this->createApplicationCore(
            $routingConfiguration,
            $context,
            new ExceptionResponseService($loggingService),
            $serviceBuilder,
        )->simulateRequest($this->createRequest('/broken'));

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
        $this->assertLogged500(
            $context,
            $infoLogPath,
            $errorLogPath,
            AutowireException::class,
            ApplicationCoreHandlerValidationTest_UnbuildableController::class,
        );
    }

    public function testRequestWithInvalidHandlerMetadataReturnsLoggedEmpty500WithRequestId(): void
    {
        $context = $this->createContextService();
        $infoLogPath = TestLogFiles::createLogFilePath('invalid-handler-info');
        $errorLogPath = TestLogFiles::createLogFilePath('invalid-handler-error');
        $loggingService = new LoggingService($infoLogPath, $errorLogPath, $context);
        $controllerClass = ApplicationCoreHandlerValidationTest_Controller::class;
        $routingConfiguration = $this->createMock(RoutingConfiguration::class);
        $routingConfiguration
            ->expects(self::once())
            ->method('getRoutes')
            ->willReturn([
                'BROKEN_ROUTE' => new Route(
                    path: '/broken',
                    method: HttpMethod::GET,
                    controller: $controllerClass,
                    handler: 'missingAction',
                ),
            ])
            ->seal();
        $serviceBuilder = $this->createMock(ServiceBuilder::class);
        $serviceBuilder
            ->expects(self::once())
            ->method('getService')
            ->with($controllerClass)
            ->willReturn(new ApplicationCoreHandlerValidationTest_Controller())
            ->seal();
        $handlerMetadata = new HandlerMetadata();
        $preControllerActionFacade = new PreControllerActionFacade(
            new ApplicationCoreHandlerValidationTest_MetadataAction($handlerMetadata),
        );

        $response = $this->createApplicationCore(
            $routingConfiguration,
            $context,
            new ExceptionResponseService($loggingService),
            $serviceBuilder,
            $handlerMetadata,
            $preControllerActionFacade,
        )->simulateRequest($this->createRequest('/broken'));

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
        $this->assertLogged500($context, $infoLogPath, $errorLogPath, InvalidStateException::class, 'missingAction()');
    }

    private function createContextService(): TestContextService
    {
        $context = new TestContextService();
        $context->setIsCliMode(false);
        $context->setContext(ContextKey::REQUEST_ID, null);
        return $context;
    }

    private function assertLogged500(
        TestContextService $context,
        string $infoLogPath,
        string $errorLogPath,
        string $exceptionClass,
        string $messageFragment,
    ): void {
        $requestId = $context->getContext(ContextKey::REQUEST_ID);
        self::assertIsString($requestId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $requestId);
        $errorLog = file_get_contents($errorLogPath);
        self::assertIsString($errorLog);
        self::assertStringContainsString("request_id=$requestId", $errorLog);
        self::assertSame(1, substr_count($errorLog, 'HTTP 500'));
        self::assertStringContainsString($exceptionClass, $errorLog);
        self::assertStringContainsString($messageFragment, $errorLog);
        self::assertStringContainsString('Trace:', $errorLog);
        self::assertTrue(!is_file($infoLogPath) || filesize($infoLogPath) === 0);
    }

    private function createRequest(string $path): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: HttpMethod::GET,
        );
    }

    private function createApplicationCore(
        RoutingConfiguration $routingConfiguration,
        ContextService $contextService,
        ExceptionResponseService $exceptionResponseService,
        ServiceBuilder $serviceBuilder,
        ?HandlerMetadata $handlerMetadata = null,
        ?PreControllerActionFacade $preControllerActionFacade = null,
    ): ApplicationCore {
        $handlerMetadata ??= new HandlerMetadata();
        return new ApplicationCore(
            $serviceBuilder,
            new ApplicationStartupHandler(),
            new Router($routingConfiguration),
            $this->createStub(RequestFactory::class),
            new PathParamMappingService(),
            $preControllerActionFacade ?? new PreControllerActionFacade(),
            $exceptionResponseService,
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

class ApplicationCoreHandlerValidationTest_UnbuildableController
{
    public function __construct(private string $missingDependency)
    {
    }

    public function getAction(): void
    {
    }
}

final readonly class ApplicationCoreHandlerValidationTest_MetadataAction implements PreControllerAction
{
    public function __construct(private HandlerMetadata $handlerMetadata)
    {
    }

    public function appliesTo(Request $request, object $controller, string $handler): bool
    {
        return true;
    }

    public function process(Request $request, object $controller, string $handler, array &$handlerArguments): ?Response
    {
        $this->handlerMetadata->getAuthenticated($controller, $handler);
        return null;
    }
}
