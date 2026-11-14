<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use DateTime;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\RegisterRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\PasswordService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\DB\UserService;

readonly class RegisterController
{
    public function __construct(
        private UserService      $userService,
        private PasswordService  $passwordService,
        private RateLimitService $rateLimitService,
        private AuditLogService  $auditLogService,
    )
    {
    }

    public function postAction(RegisterRequest $request): Response
    {
        $clientAddress = $request->rawRequest->clientAddress ?? 'unknown';
        $retryAfter = $this->rateLimitService->consume(
            'register:client:' . $clientAddress,
            RATE_LIMIT_REGISTER_MAX_ATTEMPTS,
            RATE_LIMIT_REGISTER_WINDOW_SECONDS,
            RATE_LIMIT_REGISTER_COOLDOWN_SECONDS,
        );
        if ($retryAfter !== null) {
            $this->auditLogService->record(
                null,
                AuditActionType::RATE_LIMITED,
                'endpoint=register;client=' . $clientAddress . ';retry_after=' . $retryAfter,
            );
            return new Response(
                HttpStatus::TOO_MANY_REQUESTS,
                headers: [HttpHeader::RETRY_AFTER->value => (string)$retryAfter],
            );
        }

        if ($request->password !== $request->passwordRepeat) {
            return new Response(HttpStatus::BAD_REQUEST);
        }

        $existingUser = $this->userService->findOneByLoginName($request->loginName);
        if ($existingUser !== null) {
            return new Response(HttpStatus::CONFLICT);
        }

        $user = new UserEntity(
            id: null,
            loginName: $request->loginName,
            password: $this->passwordService->hash($request->password),
            displayName: $request->displayName,
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );

        $this->userService->saveOrUpdate($user);

        return new JsonResponse(['created' => true], HttpStatus::CREATED);
    }
}
