<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use LogicException;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\ChangePasswordRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\PasswordService;
use SmolCms\Service\Core\Authentication\ReauthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\DB\UserService;

/**
 * Session-only password change for the current user. Sensitive mutations require
 * a fresh re-authentication confirmation (including a WebAuthn assertion when
 * the user has registered keys) before hashing and persisting the new password.
 */
readonly class ProfilePasswordController
{
    public function __construct(
        private RequestIdentityService $requestIdentityService,
        private PasswordService $passwordService,
        private ReauthenticationService $reauthenticationService,
        private UserService $userService,
    ) {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function postAction(ChangePasswordRequest $request): Response
    {
        $confirmationRequired = $this->reauthenticationService->requireFreshConfirmation();
        if ($confirmationRequired !== null) {
            return $confirmationRequired;
        }

        $actor = $this->requestIdentityService->requireUserData();
        $user = $this->requestIdentityService->getUserEntity()
            ?? $this->userService->findOneById($actor->id)
            ?? throw new LogicException('The authenticated user row is missing during a password change.');
        $passwordHash = $this->passwordService->hash((string)$request->newPassword);
        if (!$this->userService->changePassword(
            $actor->id,
            $passwordHash,
            $user->getPassword(),
            $actor->id,
        )) {
            return new Response(HttpStatus::CONFLICT);
        }
        $this->reauthenticationService->consumeConfirmation();

        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }
}
