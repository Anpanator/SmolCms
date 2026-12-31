<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use LogicException;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\UpdateBlacklistedTagsRequest;
use SmolCms\Data\Request\UpdateThemeRequest;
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
    public function patchThemeAction(UpdateThemeRequest $request): Response
    {
        $userData = $this->requestIdentityService->requireUserData();
        $theme = (string)$request->theme;
        if (!$this->userService->updateTheme($userData->id, $theme)) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        // Keep the request-scoped row coherent without writing the session or
        // re-reading the user. The next session request gets a fresh cached row.
        $this->requestIdentityService->getUserEntity()?->setTheme($theme);

        return new JsonResponse(['theme' => $theme]);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function postAction(UserSettingsUpdateRequest $request): Response
    {
        $userData = $this->requestIdentityService->requireUserData();
        $user = $this->requestIdentityService->getUserEntity()
            ?? $this->userService->findOneById($userData->id)
            ?? throw new LogicException('The authenticated user row disappeared during the request.');
        $userId = $user->getId() ?? $userData->id;
        $displayName = mb_trim((string)$request->displayName);
        if (!$this->userService->updateDisplayName(
            $userId,
            $displayName,
            $userId,
            $user->getDisplayName(),
        )) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        $user->setDisplayName($displayName);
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

    #[Authenticated(AccessLevel::NOVICE)]
    public function updateBlacklistedTagsAction(UpdateBlacklistedTagsRequest $request): Response
    {
        $userId = $this->requestIdentityService->requireUserData()->id;
        $tags = $this->userService->updateBlacklistedTags($userId, (string)$request->blacklistedTags);
        if ($tags === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        return new JsonResponse(['blacklistedTags' => $tags]);
    }
}
