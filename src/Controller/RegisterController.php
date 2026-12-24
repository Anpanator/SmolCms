<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use DateTime;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\RegisterRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\PasswordService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\DB\UserService;

readonly class RegisterController
{
    public function __construct(
        private UserService      $userService,
        private PasswordService  $passwordService,
        private RateLimitService $rateLimitService,
        private GlobalSettingsService $globalSettingsService,
    )
    {
    }

    public function postAction(RegisterRequest $request): Response
    {
        $clientAddress = $request->rawRequest->clientAddress ?? 'unknown';
        $retryAfter = $this->rateLimitService->consume(
            'register:client:' . $clientAddress,
            $this->globalSettingsService->getRateLimitRegisterMaxAttempts(),
            $this->globalSettingsService->getRateLimitRegisterWindowSeconds(),
            $this->globalSettingsService->getRateLimitRegisterCooldownSeconds(),
            null,
            'register',
            $clientAddress,
        );
        if ($retryAfter !== null) {
            return new Response(
                HttpStatus::TOO_MANY_REQUESTS,
                headers: [HttpHeader::RETRY_AFTER->value => (string)$retryAfter],
            );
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
