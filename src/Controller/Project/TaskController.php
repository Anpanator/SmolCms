<?php

declare(strict_types=1);

namespace SmolCms\Controller\Project;

use SmolCms\Controller\ActionResultResponse;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\Project\TaskCommentDecisionResolveRequest;
use SmolCms\Data\Request\Project\TaskCommentRequest;
use SmolCms\Data\Request\Project\TaskCommentUpdateRequest;
use SmolCms\Data\Request\Project\TaskCreateRequest;
use SmolCms\Data\Request\Project\TaskDependencyRequest;
use SmolCms\Data\Request\Project\TaskProjectRequest;
use SmolCms\Data\Request\Project\TaskSearchRequest;
use SmolCms\Data\Request\Project\TaskStateRequest;
use SmolCms\Data\Request\Project\TaskSuggestRequest;
use SmolCms\Data\Request\Project\TaskUpdateRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Project\TaskService;

readonly class TaskController
{
    private const string TASK_IDENTIFIER_DESCRIPTION =
        'Positive numeric task ID or canonical globally unique Project ID.';

    public function __construct(
        private TaskService             $taskService,
        private TaskCommentService      $taskCommentService,
        private RequestIdentityService  $requestIdentityService,
    )
    {
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function createAction(TaskCreateRequest $request): Response
    {
        $actor = $this->requestIdentityService->requireUserData();

        $task = $this->taskService->createTask(
            $actor->id,
            (string)$request->title,
            $request->description ?? '',
            (int)$request->priority,
            $request->projectIds ?? [],
            $request->dependencyIds ?? [],
            $request->fieldValues ?? [],
            $request->initialStates ?? [],
        );

        return new JsonResponse($task, HttpStatus::CREATED);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function searchAction(TaskSearchRequest $request): Response
    {
        $actor = $this->requestIdentityService->requireUserData();

        return new JsonResponse($this->taskService->search($actor->id, [
            'q' => $request->q,
            'projectId' => $request->projectId,
            'projectIdValue' => $request->projectIdValue,
            'stateId' => $request->stateId,
            'state' => $request->state,
            'priorityMin' => $request->priorityMin,
            'priorityMax' => $request->priorityMax,
            'createdFrom' => $request->createdFrom,
            'createdTo' => $request->createdTo,
            'fieldValues' => $request->fieldValues,
            'page' => $request->page,
            'perPage' => $request->perPage,
        ]));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function suggestAction(TaskSuggestRequest $request): Response
    {
        $actor = $this->requestIdentityService->requireUserData();

        return new JsonResponse($this->taskService->suggest(
            $actor->id,
            (string)$request->q,
        ));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function getAction(
        EmptyRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string       $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($taskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $task = $this->taskService->getTask($actor->id, $taskId);
        return $task === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($task);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function updateAction(
        TaskUpdateRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string            $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($taskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $task = $this->taskService->updateTask(
            $actor->id,
            $taskId,
            (int)$request->revision,
            $request->title,
            $request->description,
            $request->priority,
            $request->fieldValues,
        );
        return $task === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($task);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function deleteAction(
        EmptyRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string       $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($taskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return ActionResultResponse::fromResult($this->taskService->deleteTask($actor->id, $taskId));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function addProjectAction(
        TaskProjectRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string             $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($taskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse($this->taskService->addProject(
            $actor->id,
            $taskId,
            (int)$request->projectId,
        ));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function removeProjectAction(
        TaskProjectRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string             $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($taskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse($this->taskService->removeProject(
            $actor->id,
            $taskId,
            (int)$request->projectId,
        ));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function addDependencyAction(
        TaskDependencyRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string                $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($taskId === null || $request->dependsOnTaskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $dependsOnTaskId = $this->taskService->resolveTaskId($actor->id, $request->dependsOnTaskId);
        if ($dependsOnTaskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse($this->taskService->addDependency(
            $actor->id,
            $taskId,
            $dependsOnTaskId,
        ));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function removeDependencyAction(
        TaskDependencyRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string                $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($taskId === null || $request->dependsOnTaskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $dependsOnTaskId = $this->taskService->resolveTaskId($actor->id, $request->dependsOnTaskId);
        if ($dependsOnTaskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse($this->taskService->removeDependency(
            $actor->id,
            $taskId,
            $dependsOnTaskId,
        ));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function updateStateAction(
        TaskStateRequest $request,
        string           $projectId,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string           $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $projectId = self::parsePositiveInt($projectId);
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($projectId === null || $taskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $task = $this->taskService->updateState(
            $actor->id,
            $projectId,
            $taskId,
            (int)$request->stateId,
        );
        return $task === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($task);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function getCommentsAction(
        EmptyRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string       $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($taskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $comments = $this->taskCommentService->listComments($actor->id, $taskId);
        return $comments === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse(['comments' => $comments]);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function createCommentAction(
        TaskCommentRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string             $taskId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        if ($taskId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $comment = $this->taskCommentService->createComment(
            $actor->id,
            $taskId,
            (string)$request->body,
            $request->decision,
        );
        return $comment === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($comment, HttpStatus::CREATED);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function resolveDecisionAction(
        TaskCommentDecisionResolveRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string                            $taskId,
        string                            $commentId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        $commentId = self::parsePositiveInt($commentId);
        if ($taskId === null || $commentId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $comment = $this->taskCommentService->resolveDecision(
            $actor->id,
            $taskId,
            $commentId,
            $request->optionId,
            $request->customText,
        );
        return $comment === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($comment);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function updateCommentAction(
        TaskCommentUpdateRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string                   $taskId,
        string                   $commentId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        $commentId = self::parsePositiveInt($commentId);
        if ($taskId === null || $commentId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $comment = $this->taskCommentService->updateComment(
            $actor->id,
            $taskId,
            $commentId,
            (string)$request->body,
        );
        return $comment === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($comment);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function deleteCommentAction(
        EmptyRequest $request,
        #[OpenApiProperty(description: self::TASK_IDENTIFIER_DESCRIPTION)]
        string       $taskId,
        string       $commentId,
    ): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $taskId = $this->taskService->resolveTaskId($actor->id, $taskId);
        $commentId = self::parsePositiveInt($commentId);
        if ($taskId === null || $commentId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return ActionResultResponse::fromResult(
            $this->taskCommentService->deleteComment($actor->id, $taskId, $commentId),
        );
    }

    private static function parsePositiveInt(string $value): ?int
    {
        if ($value === '' || !ctype_digit($value)) {
            return null;
        }
        $digits = ltrim($value, '0');
        if ($digits === '') {
            return null;
        }
        $maximum = (string)PHP_INT_MAX;
        $lengthComparison = strlen($digits) <=> strlen($maximum);
        if ($lengthComparison > 0 || ($lengthComparison === 0 && strcmp($digits, $maximum) > 0)) {
            return null;
        }

        return (int)$digits;
    }
}
