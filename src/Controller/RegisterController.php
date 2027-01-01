<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use DateTime;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\RegisterRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\PasswordService;
use SmolCms\Service\Core\RateLimitPolicyService;
use SmolCms\Service\DB\UserService;

readonly class RegisterController
{
    public function __construct(
        private UserService            $userService,
        private PasswordService        $passwordService,
        private RateLimitPolicyService $rateLimitPolicyService,
    )
    {
    }

    public function postAction(RegisterRequest $request): Response
    {
        $retryAfter = $this->rateLimitPolicyService->consumeRegistrationAttempt(
            $request->rawRequest->clientAddress,
        );
        if ($retryAfter !== null) {
            return RateLimitResponse::tooManyRequests($retryAfter);
        }

        $loginName = mb_trim($request->loginName);
        $displayName = mb_trim($request->displayName);
        $existingUser = $this->userService->findOneByLoginName($loginName);
        if ($existingUser !== null) {
            return new Response(HttpStatus::CONFLICT);
        }

        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: $this->passwordService->hash($request->password),
            displayName: $displayName,
            state: UserState::ACTIVE->value,
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );

        $this->userService->register($user);

        return new JsonResponse(['created' => true], HttpStatus::CREATED);
    }
}
