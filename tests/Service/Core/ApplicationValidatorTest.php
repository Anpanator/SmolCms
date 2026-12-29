<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use ArgumentCountError;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Controller\HealthController;
use SmolCms\Controller\IndexController;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\ApplicationValidator;
use SmolCms\Service\Core\HandlerMetadata;
use SmolCms\Service\Core\Router;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;
use stdClass;

class ApplicationValidatorTest extends SimpleTestCase
{
    #[Mock(ServiceBuilder::class)]
    private ServiceBuilder|MockObject $serviceBuilder;

    #[Mock(CoreServiceConfiguration::class)]
    private CoreServiceConfiguration|MockObject $serviceConfiguration;

    #[Mock(Router::class)]
    private Router|MockObject $router;

    #[Mock(HandlerMetadata::class)]
    private HandlerMetadata|MockObject $handlerMetadata;

    public function testValidateValidatesEveryRouteThenBuildsConfiguredServicesAndControllers(): void
    {
        $this->router
            ->expects(self::once())
            ->method('getRoutes')
            ->willReturn([
                'HEALTH_ROUTE' => new Route(
                    path: '/healthz',
                    method: HttpMethod::GET,
                    controller: HealthController::class,
                    handler: 'getAction',
                ),
                'INDEX_ROUTE' => new Route(
                    path: '/',
                    method: HttpMethod::POST,
                    controller: IndexController::class,
                ),
            ]);
        $this->router
            ->expects(self::once())
            ->method('getControllerIdentifiers')
            ->willReturn([HealthController::class, IndexController::class]);
        $events = [];
        $this->handlerMetadata
            ->expects(self::exactly(2))
            ->method('validateRoute')
            ->willReturnCallback(
                static function (string $routeName, string $controller, string $handler) use (&$events): void {
                    $events[] = "validate:$routeName:$controller:$handler";
                }
            );
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceIdentifiers')
            ->willReturn(['configured-a', 'configured-b']);
        $this->serviceBuilder
            ->expects(self::exactly(4))
            ->method('getService')
            ->willReturnCallback(static function (string $identifier) use (&$events): object {
                $events[] = "get:$identifier";
                return new stdClass();
            });

        $this->createValidator()->validate();

        self::assertSame([
            'validate:HEALTH_ROUTE:' . HealthController::class . ':getAction',
            'validate:INDEX_ROUTE:' . IndexController::class . ':postAction',
            'get:configured-a',
            'get:configured-b',
            'get:' . HealthController::class,
            'get:' . IndexController::class,
        ], $events);
    }

    public function testValidateStopsWhenARouteHandlerIsInvalid(): void
    {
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
            ])
            ->seal();
        $this->handlerMetadata
            ->expects(self::once())
            ->method('validateRoute')
            ->with('BROKEN_ROUTE', HealthController::class, 'missingAction')
            ->willThrowException(new InvalidStateException('broken handler'))
            ->seal();
        $this->serviceConfiguration
            ->expects(self::never())
            ->method('getServiceIdentifiers');
        $this->serviceBuilder
            ->expects(self::never())
            ->method('getService');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage('broken handler');
        $this->createValidator()->validate();
    }

    public function testValidatePropagatesServiceGraphFailures(): void
    {
        $this->router
            ->expects(self::once())
            ->method('getRoutes')
            ->willReturn([])
            ->seal();
        $this->handlerMetadata
            ->expects(self::never())
            ->method('validateRoute');
        $this->serviceConfiguration
            ->expects(self::once())
            ->method('getServiceIdentifiers')
            ->willReturn(['broken-service'])
            ->seal();
        $this->serviceBuilder
            ->expects(self::once())
            ->method('getService')
            ->with('broken-service')
            ->willThrowException(new ArgumentCountError('broken service wiring'))
            ->seal();

        $this->expectException(ArgumentCountError::class);
        $this->expectExceptionMessage('broken service wiring');
        $this->createValidator()->validate();
    }

    private function createValidator(): ApplicationValidator
    {
        return new ApplicationValidator(
            $this->serviceBuilder,
            $this->serviceConfiguration,
            $this->router,
            $this->handlerMetadata,
        );
    }
}
