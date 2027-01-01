<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\MockObject\MockObject;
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
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ValidateApplicationExecutorTest extends SimpleTestCase
{
    #[Mock(ServiceBuilder::class)]
    private ServiceBuilder|MockObject $serviceBuilder;

    #[Mock(CoreServiceConfiguration::class)]
    private CoreServiceConfiguration|MockObject $serviceConfiguration;

    #[Mock(Router::class)]
    private Router|MockObject $router;

    #[Mock(HandlerMetadata::class)]
    private HandlerMetadata|MockObject $handlerMetadata;

    public function testHandlesTheValidateApplicationFlagAndDescribesIt(): void
    {
        $this->serviceBuilder->expects(self::never())->method('getService');
        $this->serviceConfiguration->expects(self::never())->method('getServiceIdentifiers');
        $this->router->expects(self::never())->method('getRoutes');
        $this->router->expects(self::never())->method('getControllerIdentifiers');
        $this->handlerMetadata->expects(self::never())->method('validateRoute');
        $executor = $this->createExecutor();

        self::assertSame(CliCommandFlag::VALIDATE_APPLICATION, $executor->handles());
        self::assertStringContainsString('Validate every route handler', $executor->helptext());
    }

    public function testExecuteRunsValidationAndReportsSuccess(): void
    {
        $this->serviceBuilder->expects(self::never())->method('getService');
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceIdentifiers')
            ->willReturn([]);
        $this->router
            ->expects(self::once())
            ->method('getRoutes')
            ->willReturn([]);
        $this->router
            ->expects(self::once())
            ->method('getControllerIdentifiers')
            ->willReturn([]);
        $this->handlerMetadata->expects(self::never())->method('validateRoute');

        $this->expectOutputString("Application validation passed.\n");
        $this->createExecutor()->execute([]);
    }

    public function testExecutePropagatesValidationFailures(): void
    {
        $this->serviceBuilder
            ->expects(self::never())
            ->method('getService');
        $this->serviceConfiguration
            ->expects(self::never())
            ->method('getServiceIdentifiers');
        $this->router
            ->expects(self::once())
            ->method('getRoutes')
            ->willReturn([
                'BROKEN_ROUTE' => new Route(
                    path: '/broken',
                    method: HttpMethod::GET,
                    controller: HealthController::class,
                    handler: 'missingAction',
                ),
            ]);
        $this->router->expects(self::never())->method('getControllerIdentifiers');
        $this->handlerMetadata
            ->expects(self::once())
            ->method('validateRoute')
            ->willThrowException(new InvalidStateException('broken handler'))
            ->seal();

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage('broken handler');
        $this->createExecutor()->execute([]);
    }

    private function createExecutor(): ValidateApplicationExecutor
    {
        return new ValidateApplicationExecutor(
            new ApplicationValidator(
                $this->serviceBuilder,
                $this->serviceConfiguration,
                $this->router,
                $this->handlerMetadata,
            )
        );
    }
}
