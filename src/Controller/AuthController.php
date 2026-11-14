<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\LoginRequest;
use SmolCms\Data\Request\SetQuickTagsRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\AuthenticationService;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\UserService;

readonly class AuthController
{
    public function __construct(
        private AuthenticationService $authenticationService,
        private SessionService        $sessionService,
        private UserService           $userService,
        private AuditLogService       $auditLogService,
    )
    {
    }

    public function postAction(LoginRequest $request): Response
    {
        $loginName = $request->loginName ?? '';
        $password = $request->password ?? '';
        $auditContext = $this->buildLoginAuditContext($loginName, $request->rawRequest->clientAddress);

        $user = $this->userService->findOneByLoginName($loginName);
        if ($user === null) {
            // Keep the unknown-user path as expensive as a real failed password check.
            $this->authenticationService->authenticateUnknownUser($password);
            $this->auditLogService->record(0, AuditActionType::LOGIN_FAILED, $auditContext);
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        $authenticated = $this->authenticationService->authenticate($password, $user);
        if ($authenticated === false) {
            $this->auditLogService->record(
                (int)$user->getId(),
                AuditActionType::LOGIN_FAILED,
                $auditContext,
            );
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        $this->sessionService->startSession();
        $this->sessionService->regenerateId();
        $this->sessionService->setQuickTagsEnabled(false);
        $user = $this->userService->recordSuccessfulLogin((int)$user->getId()) ?? $user;
        $sessionUserData = new SessionUserData(
            $user->getId(),
            $user->getDisplayName(),
            $user->getAccessLevel(),
        );
        $this->sessionService->setUserData($sessionUserData);
        $this->auditLogService->record(
            (int)$user->getId(),
            AuditActionType::LOGIN_SUCCEEDED,
            $auditContext,
        );

        return new JsonResponse(['user' => $this->serializeUser($sessionUserData)]);
    }

    public function getSessionAction(EmptyRequest $request): Response
    {
        $userData = $this->sessionService->getUserData();

        return new JsonResponse(
            [
                'user' => $userData === null ? null : $this->serializeUser($userData),
                'quickTagsEnabled' => $userData !== null && $this->sessionService->getQuickTagsEnabled(),
            ]
        );
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function setQuickTagsAction(SetQuickTagsRequest $request): Response
    {
        $enabled = $request->enabled ?? false;
        $this->sessionService->setQuickTagsEnabled($enabled);

        return new JsonResponse(['quickTagsEnabled' => $this->sessionService->getQuickTagsEnabled()]);
    }

    public function logoutAction(EmptyRequest $request): Response
    {
        $userData = $this->sessionService->getUserData();
        $this->sessionService->destroySession();
        if ($userData !== null) {
            $this->auditLogService->record(
                $userData->id,
                AuditActionType::LOGOUT,
                'client=' . ($request->rawRequest->clientAddress ?? 'unknown'),
            );
        }
        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }

    private function buildLoginAuditContext(string $loginName, ?string $clientAddress): string
    {
        return 'login_name=' . $loginName . ';client=' . ($clientAddress ?? 'unknown');
    }

    private function serializeUser(SessionUserData $userData): array
    {
        return [
            'id' => $userData->id,
            'displayName' => $userData->displayName,
            'accessLevel' => $userData->accessLevel->value,
        ];
    }
}
