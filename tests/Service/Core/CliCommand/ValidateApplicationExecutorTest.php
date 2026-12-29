<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Controller\HealthController;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\ApplicationValidator;
use SmolCms\Service\Core\CliCommand\ValidateApplicationExecutor;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\Router;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\TestUtils\SimpleTestCase;

class ValidateApplicationExecutorTest extends SimpleTestCase
{
    public function testHandlesTheValidateApplicationFlagAndDescribesIt(): void
    {
        $executor = $this->createExecutor(
            $this->createStub(ServiceBuilder::class),
            $this->createStub(CoreServiceConfiguration::class),
            $this->createStub(Router::class),
            $this->createStub(HandlerMetadata::class),
        );

        self::assertSame(CliCommandFlag::VALIDATE_APPLICATION, $executor->handles());
        self::assertStringContainsString('Validate every route handler', $executor->helptext());
    }

    public function testExecuteRunsValidationAndReportsSuccess(): void
    {
        $serviceBuilder = $this->createStub(ServiceBuilder::class);
        $serviceConfiguration = $this->createMock(CoreServiceConfiguration::class);
        $router = $this->createMock(Router::class);
        $handlerMetadata = $this->createStub(HandlerMetadata::class);
        $serviceConfiguration
            ->expects(self::once())
            ->method('getServiceIdentifiers')
            ->willReturn([]);
        $router
            ->expects(self::once())
            ->method('getRoutes')
            ->willReturn([]);
        $router
            ->expects(self::once())
            ->method('getControllerIdentifiers')
            ->willReturn([]);

        $this->expectOutputString("Application validation passed.\n");
        $this->createExecutor($serviceBuilder, $serviceConfiguration, $router, $handlerMetadata)->execute([]);
    }

    public function testExecutePropagatesValidationFailures(): void
    {
        $serviceBuilder = $this->createMock(ServiceBuilder::class);
        $serviceConfiguration = $this->createMock(CoreServiceConfiguration::class);
        $router = $this->createMock(Router::class);
        $handlerMetadata = $this->createMock(HandlerMetadata::class);
        $router->expects(self::once())->method('getRoutes')->willReturn([
            'BROKEN_ROUTE' => new Route(
                path: '/broken',
                method: HttpMethod::GET,
                controller: HealthController::class,
                handler: 'missingAction',
            ),
        ]);
        $handlerMetadata
            ->expects(self::once())
            ->method('validateRoute')
            ->willThrowException(new InvalidStateException('broken handler'))
            ->seal();
        $serviceConfiguration
            ->expects(self::never())
            ->method('getServiceIdentifiers');
        $serviceBuilder
            ->expects(self::never())
            ->method('getService');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage('broken handler');
        $this->createExecutor($serviceBuilder, $serviceConfiguration, $router, $handlerMetadata)->execute([]);
    }

    private function createExecutor(
        ServiceBuilder $serviceBuilder,
        CoreServiceConfiguration $serviceConfiguration,
        Router $router,
        HandlerMetadata $handlerMetadata,
    ): ValidateApplicationExecutor {
        return new ValidateApplicationExecutor(
            new ApplicationValidator($serviceBuilder, $serviceConfiguration, $router, $handlerMetadata)
        );
    }
}
