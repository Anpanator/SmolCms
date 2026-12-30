<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\IdRequest;
use SmolCms\Data\Request\UserListRequest;
use SmolCms\Data\Request\UserManagementUpdateRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\UserUpdateForbiddenException;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\ReauthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\User\UserManagementPolicy;
use SmolCms\Service\WebAuthn\WebAuthnCeremonyService;

readonly class UserManagementController
{
    public function __construct(
        private UserService               $userService,
        private RequestIdentityService    $requestIdentityService,
        private UserManagementPolicy      $userManagementPolicy,
        private ReauthenticationService   $reauthenticationService,
        private WebAuthnCeremonyService   $webAuthnCeremonyService,
    )
    {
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
        $displayName = mb_trim($request->displayName);
        $requestedAccessLevel = AccessLevel::from($request->accessLevel);

        // Fast-fail before related lookups; UserService::updateUser repeats the
        // same policy check inside its transaction for direct service callers.
        $target = $this->userService->findOneById($id);
        if ($target === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $actor = $this->requestIdentityService->requireUserData();
        if (!$this->userManagementPolicy->canUpdate(
            $actor->id,
            $actor->accessLevel,
            $id,
            $target->getAccessLevel(),
            $requestedAccessLevel,
        )) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        $loginName = $request->loginName === null ? null : mb_trim($request->loginName);
        if ($loginName !== null) {
            $existingUser = $this->userService->findOneByLoginName($loginName);
            if ($existingUser !== null && $existingUser->getId() !== $id) {
                return new Response(HttpStatus::CONFLICT);
            }
        }
        $loginNameChanged = $loginName !== null && $loginName !== $target->getLoginName();
        if ($loginNameChanged) {
            $confirmationRequired = $this->reauthenticationService->requireFreshConfirmation();
            if ($confirmationRequired !== null) {
                return $confirmationRequired;
            }
        }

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
        if ($loginNameChanged) {
            $this->reauthenticationService->consumeConfirmation();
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

    #[Authenticated(AccessLevel::MOD)]
    public function resetWebAuthnAction(IdRequest $request): Response
    {
        $id = (int)$request->id;
        $target = $this->userService->findOneById($id);
        if ($target === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $actor = $this->requestIdentityService->requireUserData();
        if (!$this->userManagementPolicy->canReset(
            $actor->id,
            $actor->accessLevel,
            $id,
            $target->getAccessLevel(),
        )) {
            return new Response(HttpStatus::FORBIDDEN);
        }
        $confirmationRequired = $this->reauthenticationService->requireFreshConfirmation();
        if ($confirmationRequired !== null) {
            return $confirmationRequired;
        }
        $this->webAuthnCeremonyService->resetCredentialsForUser($actor->id, $id);
        $this->reauthenticationService->consumeConfirmation();
        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }

}
