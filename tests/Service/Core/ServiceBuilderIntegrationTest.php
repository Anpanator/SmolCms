<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use ArgumentCountError;
use InvalidArgumentException;
use PDO;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Service\Core\AllowedHosts;
use SmolCms\Service\Core\ApplicationStartupHandler;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\CliCommandHandler;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\CorsService;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\Service\Core\Router;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Session\SessionHandler;
use SmolCms\Service\Core\Session\SessionSecurityService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Core\Startup\CheckClientVersionStartupAction;
use SmolCms\Service\Core\Startup\RegisterSessionHandlerStartupAction;
use SmolCms\Service\Core\Startup\ResumeSessionStartupAction;
use SmolCms\Service\Core\Startup\RestrictDirectoryAccessStartupAction;
use SmolCms\Service\Core\TrustedProxyMatcher;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\Core\Startup\SetSecurityHeadersStartupAction;
use SmolCms\Service\Image\ImageProcessingService;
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

    public function testGetServiceResolvesOnlyTheRequestedService(): void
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

        $sessionService = $serviceBuilder->getService(SessionService::class);

        self::assertSame($sessionService, $serviceBuilder->getService(SessionService::class));
        self::assertNotNull($serviceRegistry->getService(SessionService::class));
        self::assertNull($serviceRegistry->getService(CliCommandHandler::class));
        self::assertNull($serviceRegistry->getService(ImageProcessingService::class));
    }

    public function testEveryConfiguredServiceCanBeResolved(): void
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

        foreach ($serviceConfiguration->getServiceIdentifiers() as $serviceIdentifier) {
            self::assertNotNull($serviceBuilder->getService($serviceIdentifier), $serviceIdentifier);
            self::assertSame(
                $serviceBuilder->getService($serviceIdentifier),
                $serviceBuilder->getService($serviceIdentifier),
            );
        }
        self::assertNotNull($serviceRegistry->getService(CliCommandHandler::class));
    }

    public function testEveryRouteControllerCanBeResolved(): void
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
        $router = new Router(new RoutingConfiguration());

        foreach ($router->getControllerIdentifiers() as $controllerIdentifier) {
            self::assertSame(
                $serviceBuilder->getService($controllerIdentifier),
                $serviceBuilder->getService($controllerIdentifier),
            );
        }
    }

    public function testResolvingAConfiguredServiceFailsWhenARequiredDependencyIsNotConfigured(): void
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
        // CorsService needs the ALLOWED_ORIGINS array, which cannot be
        // autowired. Dropping that wiring must fail during explicit validation
        // instead of silently falling back to an implicit origin list.
        $serviceConfiguration->addService(
            new Service(identifier: CorsService::class),
            true,
        );
        $serviceBuilder = new ServiceBuilder($serviceConfiguration, new ServiceRegistry());

        $this->expectException(ArgumentCountError::class);
        $serviceBuilder->getService(CorsService::class);
    }

    public function testResolvingAConfiguredServiceFailsClearlyForAMissingClass(): void
    {
        $missingClass = 'SmolCms\\Test\\Service\\Core\\MissingConfiguredService';
        $serviceConfiguration = new CoreServiceConfiguration();
        $serviceConfiguration->addService(
            new Service(identifier: $missingClass, class: $missingClass),
        );
        $serviceBuilder = new ServiceBuilder($serviceConfiguration, new ServiceRegistry());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Cannot find class to build: $missingClass");
        $serviceBuilder->getService($missingClass);
    }

    public function testCoreConfigurationRegistersSecurityHeadersAndSessionCookiePolicy(): void
    {
        $serviceConfiguration = new CoreServiceConfiguration();
        $headersService = $serviceConfiguration->getServiceByIdentifier(SetSecurityHeadersStartupAction::class);
        self::assertNotNull($headersService);
        self::assertSame(
            ['schemeResolver' => RequestSchemeResolver::class],
            $headersService->getParameters(),
        );

        $sessionService = $serviceConfiguration->getServiceByIdentifier(SessionService::class);
        self::assertNotNull($sessionService);
        self::assertSame(
            [
                'cookieSecure' => SESSION_COOKIE_SECURE,
                'auditLogService' => AuditLogService::class,
                'sessionEntityService' => SessionEntityService::class,
                'schemeResolver' => RequestSchemeResolver::class,
                'securityService' => SessionSecurityService::class,
                'clock' => Clock::class,
                'sessionHandler' => SessionHandler::class,
                'requestInput' => RequestInput::class,
            ],
            $sessionService->getParameters(),
        );

        self::assertSame(
            [TrustedProxyMatcher::class, RequestInput::class],
            $serviceConfiguration->getServiceByIdentifier(RequestSchemeResolver::class)?->getParameters(),
        );
        self::assertSame(
            [TRUSTED_PROXIES],
            $serviceConfiguration->getServiceByIdentifier(TrustedProxyMatcher::class)?->getParameters(),
        );
        self::assertSame(
            [ALLOWED_HOSTS],
            $serviceConfiguration->getServiceByIdentifier(AllowedHosts::class)?->getParameters(),
        );
    }

    public function testCoreConfigurationOrdersVersionCheckBeforeSessionStartup(): void
    {
        $serviceConfiguration = new CoreServiceConfiguration();

        self::assertSame(
            [
                RestrictDirectoryAccessStartupAction::class,
                CheckClientVersionStartupAction::class,
                RegisterSessionHandlerStartupAction::class,
                ResumeSessionStartupAction::class,
                SetSecurityHeadersStartupAction::class,
            ],
            $serviceConfiguration->getServiceByIdentifier(ApplicationStartupHandler::class)?->getParameters(),
        );
        self::assertSame(
            [DeployedCommitHash::class, ContextService::class, RequestInput::class],
            $serviceConfiguration->getServiceByIdentifier(CheckClientVersionStartupAction::class)?->getParameters(),
        );
        self::assertNotNull($serviceConfiguration->getServiceByIdentifier(DeployedCommitHash::class));
        self::assertNotNull($serviceConfiguration->getServiceByIdentifier(RequestInput::class));
    }
}
