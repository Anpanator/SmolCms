<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use SmolCms\Config\CoreServiceConfiguration;

/**
 * Explicit validation entry point for build, CLI, and tests. Requests resolve
 * only the services and controller they use; this validates every route
 * handler and builds the complete configured service and controller graph.
 */
final readonly class ApplicationValidator
{
    public function __construct(
        private ServiceBuilder          $serviceBuilder,
        private CoreServiceConfiguration $serviceConfiguration,
        private Router                  $router,
        private HandlerMetadata         $handlerMetadata,
    ) {
    }

    public function validate(): void
    {
        foreach ($this->router->getRoutes() as $routeName => $route) {
            $this->handlerMetadata->validateRoute(
                $routeName,
                $route->controller,
                $route->getHandlerOrDefault(),
            );
        }
        foreach ($this->serviceConfiguration->getServiceIdentifiers() as $serviceIdentifier) {
            $this->serviceBuilder->getService($serviceIdentifier);
        }
        foreach ($this->router->getControllerIdentifiers() as $controllerIdentifier) {
            $this->serviceBuilder->getService($controllerIdentifier);
        }
    }
}
