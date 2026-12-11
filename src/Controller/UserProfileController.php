<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\UserSettingsUpdateRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;

readonly class UserProfileController
{
    public function __construct(
        private SessionService          $sessionService,
        private RequestIdentityService  $requestIdentityService,
        private UserService             $userService,
    )
    {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function postAction(UserSettingsUpdateRequest $request): Response
    {
        $userData = $this->requestIdentityService->getUserData();
        if ($userData === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        $user = $this->requestIdentityService->getUserEntity()
            ?? $this->userService->findOneById($userData->id);
        if ($user === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        $userId = $user->getId() ?? $userData->id;
        if (!$this->userService->updateDisplayName(
            $userId,
            (string)$request->displayName,
            $userId,
            $user->getDisplayName(),
        )) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        $user->setDisplayName((string)$request->displayName);
        $updatedUserData = new SessionUserData($userId, $user->getDisplayName(), $user->getAccessLevel());
        if (!$this->requestIdentityService->isAuthenticatedViaApi()) {
            $this->sessionService->setUserData($updatedUserData);
        }

        return new JsonResponse(
            [
                'user' => [
                    'id' => $updatedUserData->id,
                    'displayName' => $updatedUserData->displayName,
                    'accessLevel' => $updatedUserData->accessLevel->value,
                ],
            ]
        );
    }
}
