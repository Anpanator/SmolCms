<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use ReflectionProperty;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;

class TaskApiAuthTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

    #[Autowire]
    private RequestIdentityService $requestIdentityService;

    public function testAllTaskEndpointsRequireAuthentication(): void
    {
        $routes = [
            [HttpMethod::POST, '/api/projects/tasks'],
            [HttpMethod::GET, '/api/projects/tasks/search'],
            [HttpMethod::GET, '/api/projects/tasks/suggest'],
            [HttpMethod::GET, '/api/projects/tasks/1'],
            [HttpMethod::PATCH, '/api/projects/tasks/1'],
            [HttpMethod::DELETE, '/api/projects/tasks/1'],
            [HttpMethod::POST, '/api/projects/tasks/1/projects'],
            [HttpMethod::POST, '/api/projects/tasks/1/projects/remove'],
            [HttpMethod::POST, '/api/projects/tasks/1/dependencies'],
            [HttpMethod::POST, '/api/projects/tasks/1/dependencies/remove'],
            [HttpMethod::POST, '/api/projects/1/tasks/1/state'],
            [HttpMethod::GET, '/api/projects/tasks/1/comments'],
            [HttpMethod::POST, '/api/projects/tasks/1/comments'],
            [HttpMethod::PATCH, '/api/projects/tasks/1/comments/1'],
            [HttpMethod::DELETE, '/api/projects/tasks/1/comments/1'],
            [HttpMethod::POST, '/api/projects/tasks/1/comments/1/decision'],
        ];

        foreach ($routes as [$method, $path]) {
            $response = $this->simulateApiRequest($method, $path, []);
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus(), $path);
            self::assertNull($response->getContent(), $path);
        }
    }

    public function testApiKeyAuthenticationWorksWithoutASession(): void
    {
        $ownerId = $this->loginTaskUser('api-key');
        $fixture = $this->createProjectFixture($ownerId, 'KEY');
        $projectId = $fixture['project']->getId();
        $apiKey = $this->apiKeyService->generateForUser($ownerId);
        $this->sessionService->destroySession();
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];

        $created = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks',
            [
                'title' => 'API key task',
                'priority' => 5,
                'projectIds' => [$projectId],
            ],
            $headers,
        );
        self::assertSame(HttpStatus::CREATED, $created->getStatus());
        $task = $this->decode($created);

        $fetched = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/' . $task['id'],
            headers: $headers,
        );
        self::assertSame(HttpStatus::OK, $fetched->getStatus());
        self::assertSame('API key task', $this->decode($fetched)['title']);

        $comment = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $task['id'] . '/comments',
            ['body' => 'API key decision', 'decision' => ['type' => 'simple']],
            $headers,
        );
        self::assertSame(HttpStatus::CREATED, $comment->getStatus());
        $commentData = $this->decode($comment);
        $resolved = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $task['id'] . '/comments/' . $commentData['id'] . '/decision',
            ['optionId' => $commentData['decision']['options'][0]['id']],
            $headers,
        );
        self::assertSame(HttpStatus::OK, $resolved->getStatus());
        self::assertSame('decided', $this->decode($resolved)['decision']['status']);

        $searched = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/tasks/search',
            [],
            $headers,
        );
        self::assertSame(HttpStatus::OK, $searched->getStatus());
        self::assertSame(1, $this->decode($searched)['total']);
    }

    public function testApiKeyTaskRequestUsesRequestIdentityWithoutWritingSessionOrEmittingCookie(): void
    {
        $ownerId = $this->loginTaskUser('api-key-isolation');
        $fixture = $this->createProjectFixture($ownerId, 'ISO');
        $projectId = $fixture['project']->getId();
        $apiKey = $this->apiKeyService->generateForUser($ownerId);
        $this->sessionService->destroySession();
        self::assertSame(PHP_SESSION_NONE, session_status());

        $sentinelSessionId = 'sentinel-' . bin2hex(random_bytes(8));
        $sentinelCreated = new DateTime('2026-01-02 03:04:05');
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sentinelSessionId,
            created: $sentinelCreated,
            data: 'sentinel-data',
        ));
        $sessionBefore = $_SESSION;
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];

        $cookieEmitterProperty = new ReflectionProperty(SessionService::class, 'cookieEmitter');
        $previousCookieEmitter = $cookieEmitterProperty->getValue($this->sessionService);
        $emittedCookies = [];
        $this->sessionService->setCookieEmitter(
            static function (string $name, string $value, array $options) use (&$emittedCookies): void {
                $emittedCookies[] = ['name' => $name, 'value' => $value, 'options' => $options];
            },
        );
        try {
            $created = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/tasks',
                [
                    'title' => 'Isolated API task',
                    'priority' => 5,
                    'projectIds' => [$projectId],
                ],
                $headers,
            );
            $suggested = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/suggest',
                ['q' => 'Isolated'],
                $headers,
            );
        } finally {
            $cookieEmitterProperty->setValue($this->sessionService, $previousCookieEmitter);
        }

        self::assertSame(HttpStatus::CREATED, $created->getStatus());
        self::assertSame(HttpStatus::OK, $suggested->getStatus());
        self::assertSame('Isolated API task', $this->decode($suggested)['tasks'][0]['title']);
        self::assertSame([], $emittedCookies, 'API key authentication must not emit a session cookie.');
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertArrayNotHasKey(SessionService::SESSION_NAME, $_COOKIE);
        self::assertSame($sessionBefore, $_SESSION, 'API key authentication must not write session data.');
        self::assertSame($ownerId, $this->requestIdentityService->getUserId());
        self::assertTrue($this->requestIdentityService->isAuthenticatedViaApi());
        $sentinelSession = $this->sessionEntityService->findOneBySessionId($sentinelSessionId);
        self::assertNotNull($sentinelSession);
        self::assertSame('sentinel-data', $sentinelSession->getData());
        self::assertSame(
            $sentinelCreated->format('Y-m-d H:i:s'),
            $sentinelSession->getCreated()?->format('Y-m-d H:i:s'),
            'API key authentication must not update a session row.',
        );

        $anonymous = $this->simulateApiRequest(HttpMethod::GET, '/api/projects');
        self::assertSame(HttpStatus::UNAUTHORIZED, $anonymous->getStatus());
        self::assertNull($this->requestIdentityService->getUserData());

        $this->loginUser('api-key-session-parity-' . bin2hex(random_bytes(4)), 'Session Parity User');
        $sessionUserId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($sessionUserId);
        $sessionResponse = $this->simulateApiRequest(HttpMethod::GET, '/api/projects');
        self::assertSame(HttpStatus::OK, $sessionResponse->getStatus());
        self::assertSame($sessionUserId, $this->requestIdentityService->getUserId());
        self::assertFalse($this->requestIdentityService->isAuthenticatedViaApi());
    }
}
