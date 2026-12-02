<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\UserState;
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
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\DB\UserService;

readonly class AuthController
{
    private const string ACTIVE_USER_STATE = UserState::ACTIVE->value;

    public function __construct(
        private AuthenticationService $authenticationService,
        private SessionService        $sessionService,
        private UserService           $userService,
        private AuditLogService       $auditLogService,
        private RateLimitService      $rateLimitService,
    )
    {
    }

    public function postAction(LoginRequest $request): Response
    {
        $loginName = $request->loginName;
        $clientAddress = $request->rawRequest->clientAddress;
        $auditContext = $this->buildLoginAuditContext($loginName, $clientAddress);
        $rateLimitKeys = $this->loginRateLimitKeys($loginName, $clientAddress);

        $retryAfter = $this->getRetryAfterSeconds($rateLimitKeys);
        if ($retryAfter !== null) {
            $this->auditLogService->record(
                null,
                AuditActionType::RATE_LIMITED,
                $auditContext . ';limit=login;retry_after=' . $retryAfter,
            );
            return $this->tooManyRequests($retryAfter);
        }

        $user = $this->userService->findOneByLoginName($loginName);
        if ($user === null) {
            // Keep the unknown-user path as expensive as a real failed password check.
            $this->authenticationService->authenticateUnknownUser($request->password);
            $this->recordLoginFailure($rateLimitKeys);
            $this->auditLogService->record(null, AuditActionType::LOGIN_FAILED, $auditContext);
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        $authenticated = $this->authenticationService->authenticate($request->password, $user);
        if ($authenticated === false || $user->getState() !== self::ACTIVE_USER_STATE) {
            $this->recordLoginFailure($rateLimitKeys);
            $this->auditLogService->record(
                (int)$user->getId(),
                AuditActionType::LOGIN_FAILED,
                $auditContext,
            );
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        foreach ($rateLimitKeys as $rateLimitKey) {
            $this->rateLimitService->reset($rateLimitKey);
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
                'csrfToken' => $userData === null ? null : $this->sessionService->getCsrfToken(),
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

    /** @return list<string> */
    private function loginRateLimitKeys(string $loginName, ?string $clientAddress): array
    {
        return [
            'login:name:' . $loginName,
            'login:client:' . ($clientAddress ?? 'unknown'),
        ];
    }

    /** @param list<string> $rateLimitKeys */
    private function getRetryAfterSeconds(array $rateLimitKeys): ?int
    {
        $retryAfter = null;
        foreach ($rateLimitKeys as $rateLimitKey) {
            $keyRetryAfter = $this->rateLimitService->getRetryAfterSeconds($rateLimitKey);
            if ($keyRetryAfter !== null) {
                $retryAfter = max($retryAfter ?? 0, $keyRetryAfter);
            }
        }
        return $retryAfter;
    }

    /** @param list<string> $rateLimitKeys */
    private function recordLoginFailure(array $rateLimitKeys): void
    {
        foreach ($rateLimitKeys as $rateLimitKey) {
            $this->rateLimitService->recordFailure(
                $rateLimitKey,
                RATE_LIMIT_LOGIN_MAX_FAILURES,
                RATE_LIMIT_WINDOW_SECONDS,
                RATE_LIMIT_LOGIN_COOLDOWN_SECONDS,
                RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS,
            );
        }
    }

    private function tooManyRequests(int $retryAfterSeconds): Response
    {
        return new Response(
            HttpStatus::TOO_MANY_REQUESTS,
            headers: [HttpHeader::RETRY_AFTER->value => (string)max(1, $retryAfterSeconds)],
        );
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
