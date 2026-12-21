<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\TestUtils\Attributes\Autowire;

trait TaskControllerTestTrait
{
    #[Autowire]
    private SessionService $sessionService;

    private function loginTaskUser(string $prefix): int
    {
        $this->loginUser($prefix . '-' . bin2hex(random_bytes(4)), 'Task Controller User');
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);
        return $user->id;
    }

    /** @param list<int> $projectIds @param array<string, mixed> $overrides */
    private function createTaskViaApi(
        string $title,
        array  $projectIds,
        array  $overrides = [],
    ): array
    {
        $response = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => $title,
            'description' => '',
            'priority' => 5,
            'projectIds' => $projectIds,
            ...$overrides,
        ]);
        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        return $this->decode($response);
    }

    private function transitionState(int $projectId, int $taskId, ?int $stateId): Response
    {
        return $this->transitionStateBetween(
            HttpMethod::POST,
            $projectId,
            $taskId,
            $stateId,
        );
    }

    private function transitionStateBetween(
        HttpMethod $method,
        int        $projectId,
        int        $taskId,
        ?int       $stateId,
    ): Response
    {
        return $this->simulateApiRequest(
            $method,
            '/api/projects/' . $projectId . '/tasks/' . $taskId . '/state',
            ['stateId' => $stateId],
        );
    }

    /** @param array<string, string> $query @return array<string, mixed> */
    private function searchTasks(array $query): array
    {
        $response = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/search', $query);
        self::assertSame(HttpStatus::OK, $response->getStatus());
        return $this->decode($response);
    }

    /** @param array<string, mixed> $params @param array<string, string> $headers */
    private function simulateApiRequest(
        HttpMethod $method,
        string     $path,
        array      $params = [],
        array      $headers = [],
    ): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: $method,
            headers: $headers,
            postParams: in_array($method, [HttpMethod::POST, HttpMethod::PATCH], true) ? $params : null,
            getParams: $method === HttpMethod::GET ? $params : null,
        ));
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $decoded = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private function findField(array $fields, ?int $fieldId): array
    {
        foreach ($fields as $field) {
            if ($field['id'] === $fieldId) {
                return $field;
            }
        }
        self::fail('Field not found in available fields.');
    }
}
