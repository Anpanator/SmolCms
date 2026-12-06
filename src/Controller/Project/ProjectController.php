<?php
declare(strict_types=1);

namespace SmolCms\Controller\Project;

use LogicException;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\Project\ProjectBoardRequest;
use SmolCms\Data\Request\Project\ProjectCreateRequest;
use SmolCms\Data\Request\Project\ProjectFieldCreateRequest;
use SmolCms\Data\Request\Project\ProjectFieldRemoveRequest;
use SmolCms\Data\Request\Project\ProjectFieldUpdateRequest;
use SmolCms\Data\Request\Project\ProjectMemberRequest;
use SmolCms\Data\Request\Project\ProjectRenameRequest;
use SmolCms\Data\Request\Project\ProjectStateCreateRequest;
use SmolCms\Data\Request\Project\ProjectStateRemoveRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Project\ProjectService;

/**
 * Project management endpoints. Every action requires an authenticated NOVICE
 * (or higher) user; `apiEnabled` additionally accepts an API key.
 *
 * Path parameters are deliberately untyped: RequestMapper reflects every
 * handler parameter type and cannot handle builtin types. They always receive
 * strings from PathParamMappingService and are validated in the action.
 */
readonly class ProjectController
{
    public function __construct(
        private ProjectService $projectService,
        private SessionService $sessionService,
    )
    {
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function getListAction(EmptyRequest $request): Response
    {
        return new JsonResponse($this->projectService->listVisibleProjects($this->actorId()));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function createAction(ProjectCreateRequest $request): Response
    {
        return new JsonResponse(
            $this->projectService->createProject(
                $this->actorId(),
                (string)$request->name,
                (string)$request->slug,
                (string)$request->taskShort,
            ),
            HttpStatus::CREATED,
        );
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function getAction(EmptyRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $detail = $this->projectService->getProjectDetail($this->actorId(), $id);
        if ($detail === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse($detail);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function updateAction(ProjectRenameRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $detail = $this->projectService->renameProject($this->actorId(), $id, (string)$request->name);
        if ($detail === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse($detail);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function addMemberAction(ProjectMemberRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse($this->projectService->addMember(
            $this->actorId(),
            $id,
            (int)$request->userId,
        ));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function removeMemberAction(ProjectMemberRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $removed = $this->projectService->removeMember(
            $this->actorId(),
            $id,
            (int)$request->userId,
        );
        if (!$removed) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function transferAction(ProjectMemberRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse($this->projectService->transferOwnership(
            $this->actorId(),
            $id,
            (int)$request->userId,
        ));
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function getStatesAction(EmptyRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $states = $this->projectService->getStates($this->actorId(), $id);
        if ($states === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse(['states' => $states]);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function createStateAction(ProjectStateCreateRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $kind = $request->kind === null
            ? ProjectStateKind::CUSTOM
            : ProjectStateKind::from($request->kind);

        return new JsonResponse([
            'states' => $this->projectService->createState(
                $this->actorId(),
                $id,
                (string)$request->name,
                $kind,
            ),
        ]);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function removeStateAction(ProjectStateRemoveRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse([
            'states' => $this->projectService->removeState(
                $this->actorId(),
                $id,
                (int)$request->stateId,
                (int)$request->replacementStateId,
            ),
        ]);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function createFieldAction(ProjectFieldCreateRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse([
            'fields' => $this->projectService->createField(
                $this->actorId(),
                $id,
                (string)$request->name,
                ProjectFieldType::from((string)$request->fieldType),
                $request->options,
                self::toBoolean($request->required, false),
            ),
        ]);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function updateFieldAction(
        ProjectFieldUpdateRequest $request,
        $projectId,
        $fieldId,
    ): Response {
        $id = self::parseId((string)$projectId);
        $parsedFieldId = self::parseId((string)$fieldId);
        if ($id === null || $parsedFieldId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse([
            'fields' => $this->projectService->updateField(
                $this->actorId(),
                $id,
                $parsedFieldId,
                $request->name,
                $request->fieldType === null ? null : ProjectFieldType::from($request->fieldType),
                $request->options,
                $request->required === null ? null : self::toBoolean($request->required),
            ),
        ]);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function removeFieldAction(ProjectFieldRemoveRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse([
            'fields' => $this->projectService->removeField(
                $this->actorId(),
                $id,
                (int)$request->fieldId,
            ),
        ]);
    }

    #[Authenticated(AccessLevel::NOVICE, apiEnabled: true)]
    public function getBoardAction(ProjectBoardRequest $request, $projectId): Response
    {
        $id = self::parseId((string)$projectId);
        if ($id === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $board = $this->projectService->getBoard(
            $this->actorId(),
            $id,
            $request->doneLimit === null
                ? ProjectService::DEFAULT_DONE_LIMIT
                : (int)$request->doneLimit,
            $request->doneOffset === null ? 0 : (int)$request->doneOffset,
            $request->q,
            $request->fieldValues,
        );
        if ($board === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse($board);
    }

    private function actorId(): int
    {
        return $this->sessionService->getUserData()?->id
            ?? throw new LogicException('An authenticated project handler ran without a session user.');
    }

    private static function parseId(string $value): ?int
    {
        $value = trim($value);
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

    private static function toBoolean(bool|int|string|null $value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }

        return in_array($value, [true, 1, '1', 'true'], true);
    }
}
