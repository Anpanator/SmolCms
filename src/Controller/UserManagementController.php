<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\UserListRequest;
use SmolCms\Data\Request\UserManagementUpdateRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\UserUpdateForbiddenException;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\User\UserManagementPolicy;

readonly class UserManagementController
{
    private UserManagementPolicy $userManagementPolicy;

    public function __construct(
        private UserService         $userService,
        private SessionService      $sessionService,
        private AuditLogService     $auditLogService,
        ?UserManagementPolicy       $userManagementPolicy = null,
    )
    {
        $this->userManagementPolicy = $userManagementPolicy ?? new UserManagementPolicy();
    }

    #[Authenticated(AccessLevel::MOD)]
    public function getListAction(UserListRequest $request): Response
    {
        $page = $request->page === null ? 1 : (int)$request->page;
        $query = $request->q ?? '';
        $result = $this->userService->searchUsers($page, $query);
        $result['users'] = array_map(
            static fn(array $user): array => [
                'id' => $user['id'],
                'loginName' => $user['loginName'],
                'displayName' => $user['displayName'],
                'accessLevel' => $user['accessLevel']->value,
                'registerDate' => $user['registerDate'],
            ],
            $result['users'],
        );
        return new JsonResponse($result);
    }

    #[Authenticated(AccessLevel::MOD)]
    public function updateAction(UserManagementUpdateRequest $request): Response
    {
        $id = (int)$request->id;
        $displayName = $request->displayName;
        $requestedAccessLevel = AccessLevel::from($request->accessLevel);

        $target = $this->userService->findOneById($id);
        if ($target === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $actor = $this->sessionService->getUserData();
        if ($actor === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        if (!$this->userManagementPolicy->canUpdate(
            $actor->id,
            $actor->accessLevel,
            $id,
            $target->getAccessLevel(),
            $requestedAccessLevel,
        )) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        $loginName = $request->loginName;
        if ($loginName !== null) {
            $existingUser = $this->userService->findOneByLoginName($loginName);
            if ($existingUser !== null && $existingUser->getId() !== $id) {
                return new Response(HttpStatus::CONFLICT);
            }
        }

        $previousState = $target->getState();
        try {
            $updated = $this->userService->updateUser(
                $id,
                $displayName,
                $requestedAccessLevel,
                $actor->id,
                $loginName,
                $request->state,
            );
        } catch (UserUpdateForbiddenException) {
            return new Response(HttpStatus::FORBIDDEN);
        }
        if ($updated === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        if ($request->state !== null && $request->state !== $previousState) {
            $this->auditLogService->record(
                $actor->id,
                AuditActionType::USER_STATE_CHANGED,
                sprintf('target_user_id=%d;state=%s->%s', $id, $previousState, $request->state),
            );
        }
        return new JsonResponse([
            'user' => [
                'id' => $updated->getId(),
                'loginName' => $updated->getLoginName(),
                'displayName' => $updated->getDisplayName(),
                'accessLevel' => $updated->getAccessLevel()->value,
            ],
        ]);
    }

}
