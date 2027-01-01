<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use DateTime;
use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\RouteEnum;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Core\Startup\ResumeSessionStartupAction;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\TestServices\QueryCountingPdo;

class SessionRequestQueryCountTest extends FunctionalTestCase
{
    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private ResumeSessionStartupAction $resumeSessionStartupAction;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private Clock $clock;

    private ControllableClock $controllableClock;

    /** @var array<string, mixed> */
    private array $originalCookie;

    private string|false $originalGcProbability;

    private string|false $originalGcDivisor;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: PDO::class,
                class: QueryCountingPdo::class,
                parameters: ['sqlite::memory:'],
            ),
            new Service(
                identifier: Clock::class,
                class: ControllableClock::class,
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertInstanceOf(ControllableClock::class, $this->clock);
        $this->controllableClock = $this->clock;
        $this->controllableClock->setNow(new DateTime());
        $this->originalCookie = $_COOKIE;
        $this->originalGcProbability = ini_get('session.gc_probability');
        $this->originalGcDivisor = ini_get('session.gc_divisor');
        // Exact query counts must not depend on PHP's probabilistic GC. Tests
        // that exercise GC force it explicitly.
        ini_set('session.gc_probability', '0');
        $_COOKIE = [];
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        if ($this->originalGcProbability !== false) {
            ini_set('session.gc_probability', $this->originalGcProbability);
        }
        if ($this->originalGcDivisor !== false) {
            ini_set('session.gc_divisor', $this->originalGcDivisor);
        }
        $_COOKIE = $this->originalCookie;
        parent::tearDown();
    }

    public function testNormalAuthenticatedRequestUsesOneSessionSelectOneUserLookupAndNoSessionWrite(): void
    {
        $this->loginUser('query-count-normal', 'Query Count Normal');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);
        $sessionId = $this->persistSessionForNextRequest();
        $this->queryCountingPdo()->resetQueries();

        $this->resumeSessionStartupAction->runAction();
        $response = $this->simulateGet(RouteEnum::API_SESSION);
        self::assertTrue(session_write_close());

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame($userId, $body['user']['id']);
        self::assertSame('light', $body['theme'], 'the session theme must come from the cached user row');
        self::assertSame(1, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(1, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(1, $this->countLogoutGenerationSelects(), $this->formatQueries());
        self::assertSame(0, $this->countSessionWrites(), $this->formatQueries());
        self::assertSame($sessionId, $_COOKIE[SessionService::SESSION_NAME] ?? null);
    }

    public function testDarkThemeSessionDeliveryAddsNoUserQueryOrSessionWrite(): void
    {
        $this->loginUser('query-count-theme', 'Query Count Theme');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);
        self::assertTrue($this->userService->updateTheme($userId, 'dark'));
        $this->persistSessionForNextRequest();
        $this->queryCountingPdo()->resetQueries();

        $this->resumeSessionStartupAction->runAction();
        $response = $this->simulateGet(RouteEnum::API_SESSION);
        self::assertTrue(session_write_close());

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame('dark', $body['theme']);
        self::assertSame(1, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(1, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(1, $this->countLogoutGenerationSelects(), $this->formatQueries());
        self::assertSame(0, $this->countSessionWrites(), $this->formatQueries());
    }

    public function testSelfProfileReusesTheCachedAuthorizationUserRow(): void
    {
        $this->loginUser('query-count-self-profile', 'Query Count Self Profile');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);
        $this->persistSessionForNextRequest();
        $this->queryCountingPdo()->resetQueries();

        $this->resumeSessionStartupAction->runAction();
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: RouteEnum::API_USER_PROFILE->path()),
            method: HttpMethod::GET,
            getParams: ['id' => (string)$userId],
        ));
        self::assertTrue(session_write_close());

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame($userId, $body['user']['id']);
        self::assertSame(1, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(1, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(1, $this->countLogoutGenerationSelects(), $this->formatQueries());
        self::assertSame(0, $this->countSessionWrites(), $this->formatQueries());
    }

    public function testSettingsUpdateUsesTheCachedAuthorizationRowAndOnlyUpdatesTheDisplayNameQuery(): void
    {
        $this->loginUser('query-count-settings', 'Query Count Settings');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);
        $this->persistSessionForNextRequest();
        $this->queryCountingPdo()->resetQueries();

        $this->resumeSessionStartupAction->runAction();
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: RouteEnum::SETTINGS_POST->path()),
            method: HttpMethod::POST,
            postParams: ['displayName' => 'Updated Query Count'],
        ));
        self::assertTrue(session_write_close());

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame('Updated Query Count', $body['user']['displayName']);
        self::assertSame(1, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(1, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(1, $this->countLogoutGenerationSelects(), $this->formatQueries());
        self::assertSame(1, $this->queryCountingPdo()->countQueries(
            '/^\s*UPDATE\s+user\s+SET\s+display_name\s*=\s*:display_name\s+WHERE\s+id\s*=\s*:id\s*$/is',
        ), $this->formatQueries());
        self::assertSame(0, $this->queryCountingPdo()->countQueries(
            '/^\s*UPDATE\s+user\s+SET\s+id\s*=/is',
        ), $this->formatQueries());
        self::assertSame('Updated Query Count', $this->sessionService->getUserData()?->displayName);
    }

    public function testThemePatchUsesOnlyTheTargetedUserUpdateAndNoSessionWrite(): void
    {
        $this->loginUser('query-count-theme-patch', 'Query Count Theme Patch');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);
        $this->persistSessionForNextRequest();
        $this->queryCountingPdo()->resetQueries();

        $this->resumeSessionStartupAction->runAction();
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: RouteEnum::API_PROFILE_THEME->path()),
            method: HttpMethod::PATCH,
            postParams: ['theme' => 'dark'],
        ));
        self::assertTrue(session_write_close());

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame('dark', json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR)['theme']);
        self::assertSame(1, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(1, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(1, $this->countLogoutGenerationSelects(), $this->formatQueries());
        self::assertSame(0, $this->countSessionWrites(), $this->formatQueries());
        self::assertSame(1, $this->queryCountingPdo()->countQueries(
            '/^\s*UPDATE\s+user\s+SET\s+theme\s*=\s*:theme\s+WHERE\s+1\s+AND\s+id\s*=\s*:id\s*$/is',
        ), $this->formatQueries());
        self::assertSame(0, $this->queryCountingPdo()->countQueries(
            '/^\s*UPDATE\s+user\s+SET\s+id\s*=/is',
        ), $this->formatQueries());
    }

    public function testApiKeyRequestDoesNotReadOrWriteTheBrowserSession(): void
    {
        $this->loginUser('query-count-api-key', 'Query Count API Key');
        $userId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($userId);
        $apiKey = $this->apiKeyService->generateForUser($userId);
        $this->sessionService->destroySession();
        $this->queryCountingPdo()->resetQueries();

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: RouteEnum::API_PROJECTS->path()),
            method: HttpMethod::GET,
            headers: ['Authorization' => 'Bearer ' . $apiKey],
        ));

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(0, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(0, $this->countSessionWrites(), $this->formatQueries());
    }

    public function testGcRunDuringResumeKeepsTheCachedActiveSessionToOneSelect(): void
    {
        $this->loginUser('query-count-gc', 'Query Count Gc');
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: 'query-count-gc-expired',
            created: new DateTime('-2 days'),
            data: 'expired',
        ));
        $this->persistSessionForNextRequest();
        $previousProbability = ini_get('session.gc_probability');
        $previousDivisor = ini_get('session.gc_divisor');
        $this->queryCountingPdo()->resetQueries();

        try {
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '1');
            $this->resumeSessionStartupAction->runAction();
            $response = $this->simulateGet(RouteEnum::API_SESSION);
            self::assertTrue(session_write_close());
        } finally {
            if ($previousProbability !== false) {
                ini_set('session.gc_probability', $previousProbability);
            }
            if ($previousDivisor !== false) {
                ini_set('session.gc_divisor', $previousDivisor);
            }
        }

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(1, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(1, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(1, $this->countLogoutGenerationSelects(), $this->formatQueries());
        self::assertSame(1, $this->countSessionDeletes(), $this->formatQueries());
        self::assertNull($this->sessionEntityService->findOneBySessionId('query-count-gc-expired'));
    }

    public function testMissingSessionIsRejectedWithOneLookupAndNoUserLookup(): void
    {
        $_COOKIE[SessionService::SESSION_NAME] = 'query-count-missing';
        $this->queryCountingPdo()->resetQueries();

        $this->resumeSessionStartupAction->runAction();

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertArrayNotHasKey(SessionService::SESSION_NAME, $_COOKIE);
        self::assertSame(1, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(0, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(0, $this->countSessionWrites(), $this->formatQueries());
    }

    public function testExpiredSessionIsDestroyedWithoutLoadingItsUser(): void
    {
        $this->loginUser('query-count-expired', 'Query Count Expired');
        $this->controllableClock->setNow(new DateTime('+31 days'));
        $sessionId = $this->persistSessionForNextRequest();
        $this->queryCountingPdo()->resetQueries();

        $this->resumeSessionStartupAction->runAction();
        $response = $this->simulateGet(RouteEnum::API_SESSION);

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertNull($body['user']);
        // The expired row is checked once, then the anonymous pre-session
        // token receives a fresh session identifier and checks that new row.
        self::assertSame(2, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(0, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(1, $this->countSessionDeletes(), $this->formatQueries());
        self::assertNull($this->sessionEntityService->findOneBySessionId($sessionId));
    }

    public function testStaleRoleSessionIsRefreshedAndKeepsItsCsrfToken(): void
    {
        $loginName = 'query-count-stale-role';
        $this->loginUser($loginName, 'Query Count Stale Role');
        $sessionId = session_id();
        $csrfToken = $this->sessionService->getCsrfToken();
        self::assertIsString($csrfToken);
        $this->persistSessionForNextRequest();

        $user = $this->userService->findOneByLoginName($loginName);
        self::assertNotNull($user);
        $user->setAccessLevel(AccessLevel::FELLOW);
        $this->userService->update($user);
        $this->queryCountingPdo()->resetQueries();

        $this->resumeSessionStartupAction->runAction();
        $response = $this->simulateGet(RouteEnum::API_SESSION);

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $sessionUser = $this->sessionService->getUserData();
        self::assertNotNull($sessionUser);
        self::assertSame(AccessLevel::FELLOW, $sessionUser->accessLevel);
        self::assertSame($csrfToken, $this->sessionService->getCsrfToken());
        self::assertNotSame($sessionId, session_id());
        self::assertSame(1, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(1, $this->countLogoutGenerationSelects(), $this->formatQueries());
        self::assertTrue(session_write_close());
    }

    public function testStaleActivityTimestampIsRefreshedWithOneTargetedUpdate(): void
    {
        $this->loginUser('query-count-activity', 'Query Count Activity');
        $sessionId = $this->persistSessionForNextRequest();
        $session = $this->sessionEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($session);
        $oldActivity = new DateTime('-10 minutes');
        $session->setCreated($oldActivity);
        $this->sessionEntityService->update($session);
        $this->queryCountingPdo()->resetQueries();

        $this->resumeSessionStartupAction->runAction();
        $response = $this->simulateGet(RouteEnum::API_SESSION);
        self::assertTrue(session_write_close());

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(1, $this->countSessionSelects(), $this->formatQueries());
        self::assertSame(1, $this->countAuthorizationUserSelects(), $this->formatQueries());
        self::assertSame(1, $this->countLogoutGenerationSelects(), $this->formatQueries());
        self::assertSame(1, $this->queryCountingPdo()->countQueries(
            '/^\s*UPDATE\s+session\s+SET\s+created\s*=\s*:created\s+WHERE\s+session_id\s*=\s*:session_id\s*$/is',
        ), $this->formatQueries());
        self::assertSame(0, $this->countSessionUpserts(), $this->formatQueries());

        $refreshed = $this->sessionEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($refreshed);
        self::assertGreaterThan($oldActivity->getTimestamp(), $refreshed->getCreated()?->getTimestamp() ?? 0);
        self::assertSame($session->getData(), $refreshed->getData());
    }

    private function persistSessionForNextRequest(): string
    {
        $sessionId = session_id();
        self::assertNotSame('', $sessionId);
        self::assertTrue(session_write_close());
        $_SESSION = [];
        $_COOKIE[SessionService::SESSION_NAME] = $sessionId;

        return $sessionId;
    }

    private function simulateGet(RouteEnum $route): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $route->path()),
            method: HttpMethod::GET,
        ));
    }

    private function queryCountingPdo(): QueryCountingPdo
    {
        self::assertInstanceOf(QueryCountingPdo::class, $this->pdo);

        return $this->pdo;
    }

    private function countSessionSelects(): int
    {
        return $this->queryCountingPdo()->countQueries('/^\s*SELECT\b.*\bFROM\s+session\b/is');
    }

    private function countAuthorizationUserSelects(): int
    {
        return $this->queryCountingPdo()->countQueries(
            '/^\s*SELECT\s+id,\s+login_name,\s+password,\s+display_name,\s+state,\s+register_date,\s+last_login_date,\s+access_level,\s+theme\s+FROM\s+user\b/is',
        );
    }

    private function countLogoutGenerationSelects(): int
    {
        return $this->queryCountingPdo()->countQueries(
            '/^\s*SELECT\s+id,\s+logout_generation\s+FROM\s+user\b/is',
        );
    }

    private function countSessionWrites(): int
    {
        return $this->queryCountingPdo()->countQueries('/^\s*(?:INSERT|UPDATE|DELETE)\b.*\bsession\b/is');
    }

    private function countSessionDeletes(): int
    {
        return $this->queryCountingPdo()->countQueries('/^\s*DELETE\b.*\bFROM\s+session\b/is');
    }

    private function countSessionUpserts(): int
    {
        return $this->queryCountingPdo()->countQueries(
            '/^\s*(?:INSERT\s+INTO\s+session\b|UPDATE\s+session\s+SET\s+id\s*=)/is',
        );
    }

    private function formatQueries(): string
    {
        return "Queries:\n" . implode("\n", $this->queryCountingPdo()->getQueries());
    }
}
