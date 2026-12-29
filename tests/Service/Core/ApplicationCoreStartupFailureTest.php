<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Exception\ClientVersionMismatchException;
use SmolCms\Service\Core\Action\PreControllerActionFacade;
use SmolCms\Service\Core\ApplicationCore;
use SmolCms\Service\Core\ApplicationStartupHandler;
use SmolCms\Service\Core\CliCommandHandler;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\Core\ExceptionResponseService;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\Core\Router;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Startup\CheckClientVersionStartupAction;
use SmolCms\Service\Core\Startup\StartupAction;
use SmolCms\Service\Factory\RequestFactory;
use SmolCms\Service\Url\PathParamMappingService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestLogFiles;
use SmolCms\TestUtils\TestServices\TestContextService;
use Throwable;

class ApplicationCoreStartupFailureTest extends SimpleTestCase
{
    #[Mock(ServiceBuilder::class)]
    private ServiceBuilder|MockObject $serviceBuilder;

    #[Stub(RoutingConfiguration::class)]
    private RoutingConfiguration|MockObject $routingConfiguration;

    public function testHttpExceptionStartupFailureLogsOnceAndReturnsEmpty426Response(): void
    {
        $context = $this->createContextService(cliMode: false);
        $infoLogPath = TestLogFiles::createLogFilePath('startup-426-info');
        $errorLogPath = TestLogFiles::createLogFilePath('startup-426-error');
        $loggingService = new LoggingService($infoLogPath, $errorLogPath, $context);
        $startupHandler = $this->throwingStartupHandler(new ClientVersionMismatchException());

        $this->configureEmptyRoutes();
        $this->serviceBuilder->expects(self::once())->method('warmUp')->with([]);

        $response = $this->createCore($context, $loggingService, $startupHandler)->init();

        self::assertNotNull($response);
        self::assertSame(HttpStatus::UPGRADE_REQUIRED, $response->getStatus());
        self::assertNull($response->getContent());
        $requestId = $context->getContext(ContextKey::REQUEST_ID);
        self::assertIsString($requestId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $requestId);

        $infoLog = file_get_contents($infoLogPath);
        self::assertIsString($infoLog);
        $lines = $this->readLogLines($infoLog);
        self::assertCount(1, $lines);
        self::assertStringContainsString('[INFO]', $lines[0]);
        self::assertStringContainsString("request_id=$requestId", $lines[0]);
        self::assertStringContainsString('HTTP 426', $lines[0]);
        self::assertStringContainsString(ClientVersionMismatchException::class, $lines[0]);
        self::assertStringNotContainsString('Trace:', $infoLog);
        self::assertFileDoesNotExistOrIsEmpty($errorLogPath);
    }

    public function testNonHttpExceptionStartupFailureLogsTraceAndReturnsEmpty500Response(): void
    {
        $context = $this->createContextService(cliMode: false);
        $infoLogPath = TestLogFiles::createLogFilePath('startup-500-info');
        $errorLogPath = TestLogFiles::createLogFilePath('startup-500-error');
        $loggingService = new LoggingService($infoLogPath, $errorLogPath, $context);
        $startupHandler = $this->throwingStartupHandler(new RuntimeException('startup exploded'));

        $this->configureEmptyRoutes();
        $this->serviceBuilder->expects(self::once())->method('warmUp')->with([]);

        $response = $this->createCore($context, $loggingService, $startupHandler)->init();

        self::assertNotNull($response);
        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
        $requestId = $context->getContext(ContextKey::REQUEST_ID);
        self::assertIsString($requestId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $requestId);

        $errorLog = file_get_contents($errorLogPath);
        self::assertIsString($errorLog);
        self::assertStringContainsString("request_id=$requestId", $errorLog);
        self::assertSame(1, substr_count($errorLog, 'HTTP 500'));
        self::assertStringContainsString(RuntimeException::class, $errorLog);
        self::assertStringContainsString('startup exploded', $errorLog);
        self::assertStringContainsString('Trace:', $errorLog);
        self::assertFileDoesNotExistOrIsEmpty($infoLogPath);
    }

    public function testCliStartupFailureUsesCliLogCorrelationAndNonZeroStatusWithoutCommand(): void
    {
        $context = $this->createContextService(cliMode: true);
        $context->resetRequestIdAssignments();
        $infoLogPath = TestLogFiles::createLogFilePath('startup-cli-info');
        $errorLogPath = TestLogFiles::createLogFilePath('startup-cli-error');
        $loggingService = new LoggingService($infoLogPath, $errorLogPath, $context);
        $startupHandler = $this->throwingStartupHandler(new RuntimeException('cli startup exploded'));

        $this->configureEmptyRoutes();
        $this->serviceBuilder->expects(self::once())->method('warmUp')->with([]);

        $core = $this->createCore($context, $loggingService, $startupHandler);
        $response = $core->init();

        self::assertNotNull($response);
        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($context->getContext(ContextKey::REQUEST_ID));
        self::assertSame(0, $context->getRequestIdAssignments());
        $errorLog = file_get_contents($errorLogPath);
        self::assertIsString($errorLog);
        self::assertStringContainsString('request_id=-', $errorLog);
        self::assertStringContainsString('cli startup exploded', $errorLog);
        self::assertStringContainsString('Trace:', $errorLog);

        ob_start();
        try {
            $exitCode = $core->completeStartupFailure($response);
            $output = ob_get_clean();
        } catch (Throwable $exception) {
            ob_end_clean();
            throw $exception;
        }

        self::assertSame(1, $exitCode);
        self::assertSame('', $output);
    }

    public function testOtherStartupFailuresAreCaughtAndLogged(): void
    {
        $context = $this->createContextService(cliMode: false);
        $infoLogPath = TestLogFiles::createLogFilePath('startup-validation-info');
        $errorLogPath = TestLogFiles::createLogFilePath('startup-validation-error');
        $loggingService = new LoggingService($infoLogPath, $errorLogPath, $context);
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn([
                'BROKEN_ROUTE' => new Route(
                    path: '/broken',
                    method: HttpMethod::GET,
                    controller: ApplicationCoreStartupFailureTest_Controller::class,
                    handler: 'missingAction',
                ),
            ])
            ->seal();
        $this->serviceBuilder->expects(self::never())->method('warmUp');

        $response = $this->createCore($context, $loggingService, new ApplicationStartupHandler())->init();

        self::assertNotNull($response);
        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
        $errorLog = file_get_contents($errorLogPath);
        self::assertIsString($errorLog);
        self::assertStringContainsString('HTTP 500', $errorLog);
        self::assertStringContainsString('InvalidStateException', $errorLog);
        self::assertStringContainsString('Trace:', $errorLog);
        self::assertStringContainsString('request_id=', $errorLog);
        self::assertFileDoesNotExistOrIsEmpty($infoLogPath);
    }

    public function testMalformedVersionHeaderIsRejectedWithoutLoggingTheRawValue(): void
    {
        $context = $this->createContextService(cliMode: false);
        $infoLogPath = TestLogFiles::createLogFilePath('startup-header-info');
        $errorLogPath = TestLogFiles::createLogFilePath('startup-header-error');
        $loggingService = new LoggingService($infoLogPath, $errorLogPath, $context);
        $rawHeader = "attacker-secret-value\x01";
        $startupHandler = new ApplicationStartupHandler(
            new CheckClientVersionStartupAction(
                new DeployedCommitHash('abc1234'),
                $context,
                ['HTTP_X_SMOLCMS_COMMIT_HASH' => $rawHeader],
            ),
        );

        $this->configureEmptyRoutes();
        $this->serviceBuilder->expects(self::once())->method('warmUp')->with([]);

        $response = $this->createCore($context, $loggingService, $startupHandler)->init();

        self::assertNotNull($response);
        self::assertSame(HttpStatus::UPGRADE_REQUIRED, $response->getStatus());
        self::assertNull($response->getContent());
        $infoLog = file_get_contents($infoLogPath);
        self::assertIsString($infoLog);
        self::assertCount(1, $this->readLogLines($infoLog));
        self::assertStringContainsString('HTTP 426', $infoLog);
        self::assertStringNotContainsString('attacker-secret-value', $infoLog);
        self::assertFileDoesNotExistOrIsEmpty($errorLogPath);
    }

    public function testMissingVersionHeaderAllowsStartupToContinue(): void
    {
        $context = $this->createContextService(cliMode: false);
        $infoLogPath = TestLogFiles::createLogFilePath('startup-no-header-info');
        $errorLogPath = TestLogFiles::createLogFilePath('startup-no-header-error');
        $loggingService = new LoggingService($infoLogPath, $errorLogPath, $context);
        $startupHandler = new ApplicationStartupHandler(
            new CheckClientVersionStartupAction(
                new DeployedCommitHash('abc1234'),
                $context,
                [],
            ),
        );

        $this->configureEmptyRoutes();
        $this->serviceBuilder->expects(self::once())->method('warmUp')->with([]);

        $response = $this->createCore($context, $loggingService, $startupHandler)->init();

        self::assertNull($response);
        self::assertFileDoesNotExistOrIsEmpty($infoLogPath);
        self::assertFileDoesNotExistOrIsEmpty($errorLogPath);
    }

    private function configureEmptyRoutes(): void
    {
        $this->routingConfiguration
            ->method('getRoutes')
            ->willReturn([])
            ->seal();
    }

    private function createContextService(bool $cliMode): TestContextService
    {
        $context = new TestContextService();
        $context->setIsCliMode($cliMode);
        return $context;
    }

    private function throwingStartupHandler(Throwable $exception): ApplicationStartupHandler
    {
        return new ApplicationStartupHandler(new class($exception) implements StartupAction {
            public function __construct(private readonly Throwable $exception)
            {
            }

            public function runAction(): void
            {
                throw $this->exception;
            }
        });
    }

    private function createCore(
        ContextService $contextService,
        LoggingService $loggingService,
        ApplicationStartupHandler $startupHandler,
    ): ApplicationCore {
        $handlerMetadata = new HandlerMetadata();

        return new ApplicationCore(
            $this->serviceBuilder,
            $startupHandler,
            new Router($this->routingConfiguration),
            $handlerMetadata,
            $this->createStub(RequestFactory::class),
            new PathParamMappingService(),
            new PreControllerActionFacade(),
            new ExceptionResponseService($loggingService),
            new CliCommandHandler($contextService),
            new CorsService($handlerMetadata, []),
            $contextService,
        );
    }

    /** @return list<string> */
    private function readLogLines(string $log): array
    {
        self::assertStringEndsWith(PHP_EOL, $log);
        return $log
            |> substr(?, 0, -strlen(PHP_EOL))
            |> explode(PHP_EOL, ?);
    }

    private function assertFileDoesNotExistOrIsEmpty(string $path): void
    {
        self::assertTrue(!is_file($path) || filesize($path) === 0, "Expected {$path} to be absent or empty.");
    }
}

class ApplicationCoreStartupFailureTest_Controller
{
    public function getAction(): void
    {
    }
}
