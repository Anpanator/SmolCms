<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use LogicException;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\Constant\UserTheme;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\LoginRequest;
use SmolCms\Data\Request\LoginWebAuthnRequest;
use SmolCms\Data\Request\SetQuickTagsRequest;
use SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\AuthenticationService;
use SmolCms\Service\Core\Authentication\LoginSessionCompletionService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Authentication\WebAuthnLoginService;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\RateLimitPolicyService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\UserService;

readonly class AuthController
{
    public function __construct(
        private AuthenticationService         $authenticationService,
        private SessionService                $sessionService,
        private UserService                   $userService,
        private RequestIdentityService        $requestIdentityService,
        private WebAuthnLoginService          $webAuthnLoginService,
        private RateLimitPolicyService        $rateLimitPolicyService,
        private LoginSessionCompletionService $loginSessionCompletionService,
    )
    {
    }

    public function postAction(LoginRequest $request): Response
    {
        $loginName = mb_trim($request->loginName);
        $clientAddress = $request->rawRequest->clientAddress;

        $retryAfter = $this->rateLimitPolicyService->checkLoginAttempt($loginName, $clientAddress);
        if ($retryAfter !== null) {
            return RateLimitResponse::tooManyRequests($retryAfter);
        }

        $user = $this->userService->findOneByLoginName($loginName);
        if ($user === null) {
            // Keep the unknown-user path as expensive as a real failed password check.
            $this->authenticationService->authenticateUnknownUser($request->password);
            return $this->loginFailure($loginName, $clientAddress, null);
        }

        $authenticated = $this->authenticationService->authenticate($request->password, $user);
        if ($authenticated === false || !UserState::isActive($user->getState())) {
            return $this->loginFailure($loginName, $clientAddress, (int)$user->getId());
        }

        $userId = (int)$user->getId();
        $publicKey = $this->webAuthnLoginService->beginSecondFactor(
            $request->rawRequest->url,
            $user,
            $clientAddress,
        );
        if ($publicKey !== null) {
            return new JsonResponse([
                'twoFactorRequired' => true,
                'publicKey' => $publicKey,
            ]);
        }

        // Reload and validate the current account before creating a session. The
        // service returns that same fresh row after its targeted last-login write;
        // never fall back to the stale entity loaded before authentication.
        $user = $this->userService->recordSuccessfulLogin($userId, $clientAddress);
        if ($user === null || !UserState::isActive($user->getState())) {
            return $this->loginFailure($loginName, $clientAddress, $userId);
        }

        $sessionUserData = $this->loginSessionCompletionService->complete($user, $loginName);
        if ($sessionUserData === null) {
            return $this->loginFailure($loginName, $clientAddress, $userId);
        }

        return new JsonResponse([
            'user' => $this->serializeUser($sessionUserData),
            'theme' => $user->getTheme(),
        ]);
    }

    public function webAuthnOptionsAction(EmptyRequest $request): Response
    {
        $options = $this->webAuthnLoginService->refreshOptions($request->rawRequest->url);
        if ($options === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        return new JsonResponse([
            'twoFactorRequired' => true,
            'publicKey' => $options,
        ]);
    }

    public function webAuthnLoginAction(LoginWebAuthnRequest $request): Response
    {
        $assertion = WebAuthnAssertionPayload::parse($request->assertion)
            ?? throw new LogicException('A validated WebAuthn assertion payload cannot be absent.');
        $result = $this->webAuthnLoginService->verify($request->rawRequest->url, $assertion);
        if ($result->isRateLimited()) {
            return RateLimitResponse::tooManyRequests((int)$result->retryAfterSeconds);
        }
        if (!$result->succeeded || $result->user === null || $result->theme === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        return new JsonResponse([
            'user' => $this->serializeUser($result->user),
            'theme' => $result->theme,
        ]);
    }

    public function getSessionAction(EmptyRequest $request): Response
    {
        $userData = $this->sessionService->getUserData();
        $csrfToken = $userData === null
            ? $this->sessionService->getPreSessionCsrfToken()
            : $this->sessionService->getCsrfToken();

        return new JsonResponse(
            [
                'user' => $userData === null ? null : $this->serializeUser($userData),
                'quickTagsEnabled' => $userData !== null && $this->sessionService->getQuickTagsEnabled(),
                'csrfToken' => $csrfToken,
                'theme' => $this->requestIdentityService->getUserEntity()?->getTheme()
                    ?? UserTheme::LIGHT->value,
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
        $this->sessionService->logout($userData?->id, $request->rawRequest->clientAddress);
        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }

    private function loginFailure(string $loginName, ?string $clientAddress, ?int $userId): Response
    {
        $this->rateLimitPolicyService->recordLoginFailure($loginName, $clientAddress, $userId);
        return new Response(HttpStatus::UNAUTHORIZED);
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
