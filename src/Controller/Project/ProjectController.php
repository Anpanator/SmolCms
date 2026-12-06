<?php
declare(strict_types=1);

namespace SmolCms\Controller\Project;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Response\Response;

/**
 * Project management endpoints. Implemented by the project-domain work package.
 */
readonly class ProjectController
{
    public function getListAction(EmptyRequest $request): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function createAction(EmptyRequest $request): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function getAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function updateAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function addMemberAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function removeMemberAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function transferAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function getStatesAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function createStateAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function removeStateAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function createFieldAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function updateFieldAction(EmptyRequest $request, string $projectId, string $fieldId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function removeFieldAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }

    public function getBoardAction(EmptyRequest $request, string $projectId): Response
    {
        return new Response(HttpStatus::NO_CONTENT);
    }
}
