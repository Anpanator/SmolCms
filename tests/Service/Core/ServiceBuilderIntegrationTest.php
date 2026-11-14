<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PDO;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Exception\ServiceConflictException;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Core\Startup\SetCrossOriginResourcePolicyStartupAction;
use SmolCms\Service\Core\Startup\SetSecurityHeadersStartupAction;
use SmolCms\TestUtils\SimpleTestCase;

class ServiceBuilderIntegrationTest extends SimpleTestCase
{

    public function test__construct_willRegisterOwnServiceRegistryAndConfig()
    {
        $serviceConfiguration = new CoreServiceConfiguration();
        $serviceRegistry = new ServiceRegistry();
        $serviceBuilder = new ServiceBuilder($serviceConfiguration, $serviceRegistry);

        self::assertSame($serviceRegistry, $serviceBuilder->getService(ServiceRegistry::class));
        self::assertSame($serviceConfiguration, $serviceBuilder->getService(CoreServiceConfiguration::class));
    }

    public function testCoreConfigurationRegistersCrossOriginResourcePolicyActionWithoutArguments(): void
    {
        $serviceConfiguration = new CoreServiceConfiguration();
        $service = $serviceConfiguration->getServiceByIdentifier(SetCrossOriginResourcePolicyStartupAction::class);
        self::assertNotNull($service);
        self::assertSame([], $service->getParameters());

        $serviceBuilder = new ServiceBuilder($serviceConfiguration, new ServiceRegistry());

        self::assertInstanceOf(
            SetCrossOriginResourcePolicyStartupAction::class,
            $serviceBuilder->getService(SetCrossOriginResourcePolicyStartupAction::class),
        );
    }

    public function testWarmUpBuildsEveryConfiguredServiceAndFreezesTheRegistry(): void
    {
        $serviceConfiguration = new CoreServiceConfiguration();
        $serviceConfiguration->addService(
            new Service(
                identifier: PDO::class,
                class: null,
                parameters: ['dsn' => 'sqlite::memory:'],
            ),
            true,
        );
        $serviceRegistry = new ServiceRegistry();
        $serviceBuilder = new ServiceBuilder($serviceConfiguration, $serviceRegistry);

        $serviceBuilder->warmUp();

        self::assertTrue($serviceRegistry->isFrozen());
        self::assertSame(
            $serviceBuilder->getService(SessionService::class),
            $serviceBuilder->getService(SessionService::class),
        );

        $this->expectException(ServiceConflictException::class);
        $serviceRegistry->addService('late-service', new \stdClass());
    }

    public function testCoreConfigurationRegistersSecurityHeadersAndSessionCookiePolicy(): void
    {
        $serviceConfiguration = new CoreServiceConfiguration();
        $headersService = $serviceConfiguration->getServiceByIdentifier(SetSecurityHeadersStartupAction::class);
        self::assertNotNull($headersService);
        self::assertSame([], $headersService->getParameters());

        $sessionService = $serviceConfiguration->getServiceByIdentifier(SessionService::class);
        self::assertNotNull($sessionService);
        self::assertSame(['cookieSecure' => SESSION_COOKIE_SECURE], $sessionService->getParameters());
    }
}
