<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use Pdo\Sqlite;
use PDO;
use stdClass;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Config\RoutingConfiguration;
use SmolCms\Controller\HealthController;
use SmolCms\Controller\IndexController;
use SmolCms\Data\Business\Route;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\ApplicationCore;
use SmolCms\Service\Core\CliCommand\BackupDatabaseExecutor;
use SmolCms\Service\Core\CliCommand\GenerateMigrationExecutor;
use SmolCms\Service\Core\CliCommand\ProjectCleanupExecutor;
use SmolCms\Service\Core\CliCommand\VersionAssetsExecutor;
use SmolCms\Service\Core\CliCommandHandler;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\HealthService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\Core\Router;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Startup\RegisterSessionHandlerStartupAction;
use SmolCms\Service\Core\Startup\RestrictDirectoryAccessStartupAction;
use SmolCms\Service\Core\Startup\StartupAction;
use SmolCms\Service\Image\ImageProcessingService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Validation\ValidationContext;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestLogFiles;
use SmolCms\TestUtils\TestServices\TestContextService;

class ApplicationLazyStartupTest extends SimpleTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        foreach (FS_APP_LEVEL_WHITELIST as $allowedDir) {
            if (!is_dir($allowedDir)) {
                mkdir($allowedDir, 0777, true);
            }
        }
    }

    public function testWebStartupDoesNotBuildUnusedServicesOrResolveCliHandler(): void
    {
        [$core, $registry] = $this->createApplication(cliMode: false);

        self::assertNull($core->init());

        $resolved = $registry->getServiceIdentifiers();
        self::assertNotContains(CliCommandHandler::class, $resolved);
        self::assertNotContains(GenerateMigrationExecutor::class, $resolved);
        self::assertNotContains(BackupDatabaseExecutor::class, $resolved);
        self::assertNotContains(ProjectCleanupExecutor::class, $resolved);
        self::assertNotContains(VersionAssetsExecutor::class, $resolved);
        self::assertNotContains(ImageProcessingService::class, $resolved);
        self::assertNotContains(HealthController::class, $resolved);
        self::assertNotContains(IndexController::class, $resolved);
        // The registry remains open to lazy additions after startup.
        $registry->addService('lazy-probe', new stdClass());
        self::assertNotNull($registry->getService('lazy-probe'));
    }

    public function testRequestResolvesOnlyTheRoutedControllerGraph(): void
    {
        [$core, $registry] = $this->createApplication(cliMode: false);
        self::assertNull($core->init());
        self::assertNotContains(HealthController::class, $registry->getServiceIdentifiers());
        self::assertNotContains(IndexController::class, $registry->getServiceIdentifiers());

        $response = $core->simulateRequest($this->createRequest('/healthz'));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $resolved = $registry->getServiceIdentifiers();
        self::assertContains(HealthController::class, $resolved);
        self::assertContains(HealthService::class, $resolved);
        self::assertNotContains(IndexController::class, $resolved);
        self::assertNotContains(CliCommandHandler::class, $resolved);
    }

    public function testValidationContextResolvesServicesLazilyAfterStartup(): void
    {
        [$core, $registry, $context, $builder] = $this->createApplication(cliMode: false);
        self::assertNull($core->init());
        self::assertNotContains(TagService::class, $registry->getServiceIdentifiers());

        $validationContext = new ValidationContext(new stdClass(), $builder);
        $tagService = $validationContext->service(TagService::class);

        self::assertInstanceOf(TagService::class, $tagService);
        self::assertSame($tagService, $builder->getService(TagService::class));
        self::assertContains(TagService::class, $registry->getServiceIdentifiers());
        self::assertNotContains(CliCommandHandler::class, $registry->getServiceIdentifiers());
    }

    public function testWebRunCliReturnsNullWithoutResolvingCliHandler(): void
    {
        [$core, $registry] = $this->createApplication(cliMode: false);
        self::assertNull($core->init());

        self::assertNull($core->runCli());

        self::assertNotContains(CliCommandHandler::class, $registry->getServiceIdentifiers());
        self::assertNotContains(GenerateMigrationExecutor::class, $registry->getServiceIdentifiers());
    }

    public function testCliModeResolvesCliHandlerAndRunsCommands(): void
    {
        [$core, $registry] = $this->createApplication(cliMode: true);
        self::assertNull($core->init());
        self::assertNotContains(CliCommandHandler::class, $registry->getServiceIdentifiers());

        [$exitCode, $output] = $this->runCli($core, ['app.php', '--generate-migration']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Usage: --generate-migration', $output);
        self::assertContains(CliCommandHandler::class, $registry->getServiceIdentifiers());
        self::assertContains(GenerateMigrationExecutor::class, $registry->getServiceIdentifiers());
    }

    public function testValidationCommandBuildsEveryConfiguredServiceAndRouteController(): void
    {
        [$core, $registry, $context, $builder, $config] = $this->createApplication(cliMode: true);
        self::assertNull($core->init());

        [$exitCode, $output] = $this->runCli($core, ['app.php', '--validate-application']);

        self::assertSame(0, $exitCode);
        self::assertSame("Application validation passed.\n", $output);
        $resolved = $registry->getServiceIdentifiers();
        foreach ($config->getServiceIdentifiers() as $serviceIdentifier) {
            self::assertContains($serviceIdentifier, $resolved);
        }
        $router = $builder->getService(Router::class);
        foreach ($router->getControllerIdentifiers() as $controllerIdentifier) {
            self::assertContains($controllerIdentifier, $resolved);
        }
    }

    public function testValidationCommandFailsOnBrokenServiceWiring(): void
    {
        $missingClass = 'SmolCms\\Test\\Service\\Core\\MissingValidationService';
        [$core, $registry, $context, $builder] = $this->createApplication(
            cliMode: true,
            configure: static function (CoreServiceConfiguration $config) use ($missingClass): void {
                $config->addService(new Service(identifier: $missingClass, class: $missingClass));
            },
        );
        self::assertNull($core->init());
        $stderr = [];
        $this->captureCliErrors($builder, $stderr);

        [$exitCode, $output] = $this->runCli($core, ['app.php', '--validate-application']);

        self::assertSame(1, $exitCode);
        self::assertSame('', $output);
        self::assertCount(1, $stderr);
        self::assertStringContainsString('--validate-application failed:', $stderr[0]);
        self::assertStringContainsString("Cannot find class to build: $missingClass", $stderr[0]);
    }

    public function testValidationCommandFailsOnBrokenRouteWiring(): void
    {
        [$core, $registry, $context, $builder] = $this->createApplication(
            cliMode: true,
            configure: static function (CoreServiceConfiguration $config): void {
                $config->addService(
                    new Service(
                        identifier: RoutingConfiguration::class,
                        class: ApplicationLazyStartupTest_BrokenRoutingConfiguration::class,
                    ),
                    true,
                );
            },
        );
        self::assertNull($core->init());
        $stderr = [];
        $this->captureCliErrors($builder, $stderr);

        [$exitCode, $output] = $this->runCli($core, ['app.php', '--validate-application']);

        self::assertSame(1, $exitCode);
        self::assertSame('', $output);
        self::assertCount(1, $stderr);
        self::assertStringContainsString('--validate-application failed:', $stderr[0]);
        self::assertStringContainsString("Route 'BROKEN_ROUTE': handler", $stderr[0]);
        self::assertStringContainsString('missingAction()', $stderr[0]);
    }

    /**
     * @return array{ApplicationCore, ServiceRegistry, TestContextService, ServiceBuilder, CoreServiceConfiguration}
     */
    private function createApplication(
        bool $cliMode,
        ?callable $configure = null,
    ): array {
        $config = new CoreServiceConfiguration();
        $config->addService(
            new Service(
                identifier: PDO::class,
                class: Sqlite::class,
                parameters: ['sqlite::memory:'],
            ),
            true,
        );
        $config->addService(
            new Service(
                identifier: LoggingService::class,
                parameters: [
                    'infoLogFilePath' => TestLogFiles::createLogFilePath('lazy-startup-info'),
                    'errorLogFilePath' => TestLogFiles::createLogFilePath('lazy-startup-error'),
                    'contextService' => ContextService::class,
                ],
            ),
            true,
        );
        $config->addService(
            new Service(
                identifier: ContextService::class,
                class: TestContextService::class,
                parameters: [],
            ),
            true,
        );
        $config->addService(
            new Service(
                identifier: RestrictDirectoryAccessStartupAction::class,
                class: null,
                parameters: ['/'],
            ),
            true,
        );
        // Avoid installing a process-global session handler backed by this
        // test's schema-less in-memory database.
        $config->addService(
            new Service(
                identifier: RegisterSessionHandlerStartupAction::class,
                class: ApplicationLazyStartupTest_NoOpStartupAction::class,
                parameters: [],
            ),
            true,
        );
        if ($configure !== null) {
            $configure($config);
        }
        $registry = new ServiceRegistry();
        $builder = new ServiceBuilder($config, $registry);
        $core = $builder->getService(ApplicationCore::class);
        $context = $builder->getService(ContextService::class);
        self::assertInstanceOf(TestContextService::class, $context);
        $context->setIsCliMode($cliMode);

        return [$core, $registry, $context, $builder, $config];
    }

    /**
     * @param list<string> $errors
     */
    private function captureCliErrors(ServiceBuilder $builder, array &$errors): void
    {
        $errors = [];
        $handler = $builder->getService(CliCommandHandler::class);
        self::assertInstanceOf(CliCommandHandler::class, $handler);
        $handler->setErrorWriter(static function (string $message) use (&$errors): void {
            $errors[] = $message;
        });
    }

    /**
     * @param list<string> $argv
     * @return array{int|null, string}
     */
    private function runCli(ApplicationCore $core, array $argv): array
    {
        $hadArgv = array_key_exists('argv', $GLOBALS);
        $originalArgv = $GLOBALS['argv'] ?? null;
        $GLOBALS['argv'] = $argv;
        ob_start();
        try {
            $exitCode = $core->runCli();
        } finally {
            $output = ob_get_clean();
            if ($hadArgv) {
                $GLOBALS['argv'] = $originalArgv;
            } else {
                unset($GLOBALS['argv']);
            }
        }
        self::assertIsString($output);
        return [$exitCode, $output];
    }

    private function createRequest(string $path): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: HttpMethod::GET,
        );
    }
}

class ApplicationLazyStartupTest_BrokenRoutingConfiguration extends RoutingConfiguration
{
    public function getRoutes(): array
    {
        return [
            'BROKEN_ROUTE' => new Route(
                path: '/broken',
                method: HttpMethod::GET,
                controller: HealthController::class,
                handler: 'missingAction',
            ),
        ];
    }
}

final readonly class ApplicationLazyStartupTest_NoOpStartupAction implements StartupAction
{
    public function runAction(): void
    {
    }
}
