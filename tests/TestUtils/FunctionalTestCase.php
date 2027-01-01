<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;


use DateTime;
use PDO;
use ReflectionObject;
use SmolCms\Config\CoreServiceConfiguration;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\PasswordService;
use SmolCms\Service\Core\ApplicationCore;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Startup\RestrictDirectoryAccessStartupAction;
use SmolCms\Service\DB\SqlHelper;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\TestServices\TestContextService;
use SmolCms\TestUtils\TestServices\TestPasswordService;

class FunctionalTestCase extends SimpleTestCase
{
    private static ApplicationCore $applicationCore;
    private static ServiceBuilder $serviceBuilder;
    private static CoreServiceConfiguration $serviceConfiguration;
    private static TestContextService $contextService;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Whitelisted directories are runtime directories (untracked); in a fresh checkout
        // they may be absent, and FileSystemAccessService refuses to be constructed when
        // an allowed directory does not exist.
        foreach (FS_APP_LEVEL_WHITELIST as $allowedDir) {
            if (!is_dir($allowedDir)) {
                mkdir($allowedDir, 0777, true);
            }
        }

        self::$serviceConfiguration = new CoreServiceConfiguration();

        self::registerTestServices(
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: [
                    'sqlite::memory:',
                ]
            ),
            // Keep test output out of the production files from config.php. The
            // per-run scratch directory is reset before every test method.
            new Service(
                identifier: LoggingService::class,
                parameters: [
                    'infoLogFilePath' => TestLogFiles::getInfoLogFilePath(),
                    'errorLogFilePath' => TestLogFiles::getErrorLogFilePath(),
                    'contextService' => ContextService::class,
                ]
            ),
            new Service(
                identifier: ContextService::class,
                class: TestContextService::class,
                parameters: []
            ),
            new Service(
                identifier: PasswordService::class,
                class: TestPasswordService::class,
                parameters: [UserService::class]
            ),
            new Service(
                identifier: RestrictDirectoryAccessStartupAction::class,
                class: null,
                parameters: [
                    '/'
                ]
            )
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        TestLogFiles::resetLogFiles();
        $this->destroySessions();
        /** @var RequestInput $requestInput */
        $requestInput = self::$serviceBuilder->getService(RequestInput::class);
        $requestInput->replace(
            server: $requestInput->getServer(),
            cookies: [],
            queryParameters: [],
            postParameters: [],
            files: [],
        );
        // Rebuild the schema for every test method. The in-memory database is
        // cheap to recreate, and executionOrder="defects" means rows must not
        // leak across methods in a class. The reset uses the fast schema
        // without the bulk imported tag seed; tests opt in when needed.
        self::resetDatabaseSchema();
        $this->initAutowires();
    }

    /**
     * Runs a fixture mutation with SQLite foreign keys disabled, restoring the
     * production default even when the callback throws. Use only for tests that
     * deliberately construct legacy orphaned rows.
     */
    protected function withForeignKeysDisabled(callable $callback): mixed
    {
        $pdo = self::$serviceBuilder->getService(PDO::class);
        $foreignKeysEnabled = (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
        if ($foreignKeysEnabled) {
            $pdo->exec('PRAGMA foreign_keys = OFF');
        }
        try {
            return $callback();
        } finally {
            if ($foreignKeysEnabled) {
                $pdo->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    protected static function resetDatabaseSchema(): void
    {
        $pdo = self::$serviceBuilder->getService(PDO::class);
        // Foreign keys are enforced by default, matching production, but SQLite
        // rejects dropping a referenced table while enforcement is active.
        $pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            $tableNames = $pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tableNames as $tableName) {
                $quoted = '"' . str_replace('"', '""', $tableName) . '"';
                $pdo->exec("DROP TABLE IF EXISTS $quoted");
            }
            $pdo->exec(TestSchema::schemaSql());
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    /**
     * Loads the imported reference tags that the fast per-test reset skips.
     *
     * `--init-db` imports private/init/import_tags.sql after the schema script.
     * Executing those 6,086 inserts for every test method costs roughly five
     * times the rest of the suite, so tests that need the imported tags opt in
     * here. The seed file itself remains covered by the schema and tag import
     * tests.
     */
    protected static function loadImportedTagSeed(): void
    {
        $pdo = self::$serviceBuilder->getService(PDO::class);
        $pdo->exec(TestSchema::importedTagSeedSql());
    }

    protected function initAutowires(): void
    {
        $reflector = new ReflectionObject($this);
        foreach ($reflector->getProperties() as $reflectionProperty) {
            $attributes = $reflectionProperty->getAttributes(Autowire::class);
            if (!$attributes) {
                continue;
            }
            $propertyTypeName = $reflectionProperty->getType()->getName();
            $service = self::$serviceBuilder->getService($propertyTypeName);
            $reflectionProperty->setValue($this, $service);
        }
    }

    private static function destroySessions(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
    }

    protected static function registerTestServices(Service ...$services): void
    {
        foreach ($services as $service) {
            self::$serviceConfiguration->addService($service, true);
        }

        // Application core needs to be reset after services are updated
        self::initCore();
    }

    /**
     * Creates a fresh graph configuration whose LoggingService writes to the
     * shared scratch files instead of the production log paths. Tests adding
     * a second graph apply their PDO and hook overrides on top of this.
     */
    protected static function createTestServiceConfiguration(): CoreServiceConfiguration
    {
        $configuration = new CoreServiceConfiguration();
        $configuration->addService(
            new Service(
                identifier: LoggingService::class,
                parameters: [
                    'infoLogFilePath' => TestLogFiles::getInfoLogFilePath(),
                    'errorLogFilePath' => TestLogFiles::getErrorLogFilePath(),
                    'contextService' => ContextService::class,
                ],
            ),
            true,
        );
        return $configuration;
    }

    protected static function setCliModeTest(bool $isCliMode): void
    {
        self::$contextService->setIsCliMode($isCliMode);
    }

    protected static function testContextService(): TestContextService
    {
        return self::$contextService;
    }

    /**
     * Dispatches an already-parsed request through ApplicationCore.
     *
     * This does not invoke RequestFactory::buildRequestFromGlobals() or read
     * php://input. Tests must provide postParams as parsed values; Content-Type
     * headers may exercise controller/pre-controller behavior but do not select
     * request-body parsing here. Raw JSON/form decoding belongs in RequestFactory
     * seam tests, since php://input cannot be supplied by this in-process helper.
     *
     * Unsafe requests receive a synthetic `Sec-Fetch-Site: same-origin` header so
     * they behave like browser requests. Pass $withBrowserSignals = false to test
     * the CSRF fail-closed path.
     */
    protected function simulateRequest(Request $request, bool $withBrowserSignals = true): Response
    {
        $request = $this->addBrowserSignals($request, $withBrowserSignals);
        self::setCliModeTest(false);
        // A simulated request starts a new request boundary. Production gets an
        // empty context per CGI request; in-process tests reuse one context, so
        // clear the previous ID to let the core generate exactly one new ID.
        self::$contextService->setContext(ContextKey::REQUEST_ID, null);
        $response = self::$applicationCore->simulateRequest($request);
        if (in_array($response->getStatus(), [
            HttpStatus::BAD_REQUEST,
            HttpStatus::UNAUTHORIZED,
            HttpStatus::FORBIDDEN,
            HttpStatus::NOT_FOUND,
            HttpStatus::CONFLICT,
            HttpStatus::PRECONDITION_REQUIRED,
            HttpStatus::INTERNAL_SERVER_ERROR,
        ], true)) {
            self::assertNull(
                $response->getContent(),
                sprintf('HTTP %d framework error responses must have an empty body.', $response->getStatus()->value),
            );
        }
        return $response;
    }

    private function addBrowserSignals(Request $request, bool $withBrowserSignals): Request
    {
        if (!$withBrowserSignals
            || in_array($request->method, [HttpMethod::GET, HttpMethod::HEAD, HttpMethod::OPTIONS], true)
            || self::hasHeader($request->headers, HttpHeader::ORIGIN->value)
            || self::hasHeader($request->headers, HttpHeader::SEC_FETCH_SITE->value)
            || self::hasHeader($request->headers, HttpHeader::REFERER->value)) {
            return $request;
        }

        $headers = $request->headers;
        $headers[HttpHeader::SEC_FETCH_SITE->value] = 'same-origin';

        return new Request(
            url: $request->url,
            method: $request->method,
            headers: $headers,
            postParams: $request->postParams,
            getParams: $request->getParams,
            files: $request->files,
            contentType: $request->contentType,
            bodyPresent: $request->bodyPresent,
            clientAddress: $request->clientAddress,
        );
    }

    /** @param array<string, mixed> $headers */
    private static function hasHeader(array $headers, string $name): bool
    {
        foreach ($headers as $headerName => $value) {
            if (is_string($headerName) && strcasecmp($headerName, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    protected function loginUser(string $loginName, string $displayName): void
    {
        $password = 'secure-password-123';
        $userService = self::$serviceBuilder->getService(UserService::class);

        $existingUser = $userService->findOneByLoginName($loginName);
        if ($existingUser !== null) {
            $user = $existingUser;
        } else {
            $user = new UserEntity(
                id: null,
                loginName: $loginName,
                password: $this->hashTestPassword($password),
                displayName: $displayName,
                state: 'active',
                registerDate: new DateTime(),
                lastLoginDate: null,
                accessLevel: AccessLevel::NOVICE,
            );
            $userService->saveAsNew($user);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }

        $loginUrl = new Url(protocol: 'https', host: 'localhost', path: '/login');
        $loginRequest = new Request(
            url: $loginUrl,
            method: HttpMethod::POST,
            postParams: [
                'loginName' => $loginName,
                'password' => $password,
            ]
        );
        $this->simulateRequest($loginRequest);
    }

    protected function hashTestPassword(string $password): string
    {
        /** @var PasswordService $passwordService */
        $passwordService = self::$serviceBuilder->getService(PasswordService::class);
        return $passwordService->hash($password);
    }

    private static function initCore(): void
    {
        self::destroySessions();
        self::$serviceBuilder = new ServiceBuilder(
            self::$serviceConfiguration,
            new ServiceRegistry()
        );
        self::$contextService = self::$serviceBuilder->getService(ContextService::class);
        self::$applicationCore = self::$serviceBuilder->getService(ApplicationCore::class);
        // Startup only runs startup actions; request-time and test service
        // resolution is lazy. Full graph validation is a separate explicit
        // check covered by ApplicationValidator and the validation CLI tests.
        self::$applicationCore->init();
        $pdo = self::$serviceBuilder->getService(PDO::class);
        SqlHelper::registerSqliteFunctions($pdo);
        $pdo->exec(TestSchema::schemaSql());
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
}
