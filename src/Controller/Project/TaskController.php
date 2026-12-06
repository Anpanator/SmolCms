<?php
declare(strict_types=1);

namespace SmolCms\Controller\Project;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Response\Response;

/**
 * Task management endpoints. Implemented by the task-domain work package.
 */
readonly class TaskController
{
    public function createAction(EmptyRequest $request): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function searchAction(EmptyRequest $request): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function getAction(EmptyRequest $request, string $taskId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function updateAction(EmptyRequest $request, string $taskId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function deleteAction(EmptyRequest $request, string $taskId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function addProjectAction(EmptyRequest $request, string $taskId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function removeProjectAction(EmptyRequest $request, string $taskId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function addDependencyAction(EmptyRequest $request, string $taskId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function removeDependencyAction(EmptyRequest $request, string $taskId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function updateStateAction(EmptyRequest $request, string $projectId, string $taskId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }
}
