<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use LogicException;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpHeader;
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
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\Authentication\WebAuthnLoginService;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\DB\UserService;

readonly class AuthController
{
    private const string ACTIVE_USER_STATE = UserState::ACTIVE->value;

    public function __construct(
        private AuthenticationService $authenticationService,
        private SessionService        $sessionService,
        private UserService           $userService,
        private RateLimitService      $rateLimitService,
        private RequestIdentityService $requestIdentityService,
        private GlobalSettingsService $globalSettingsService,
        private WebAuthnLoginService $webAuthnLoginService,
    )
    {
    }

    public function postAction(LoginRequest $request): Response
    {
        $loginName = mb_trim($request->loginName);
        $clientAddress = $request->rawRequest->clientAddress;
        $rateLimitKeys = $this->loginRateLimitKeys($loginName, $clientAddress);

        $retryAfter = $this->rateLimitService->recordLoginRateLimitIfBlocked(
            $rateLimitKeys,
            $loginName,
            $clientAddress,
        );
        if ($retryAfter !== null) {
            return $this->tooManyRequests($retryAfter);
        }

        $user = $this->userService->findOneByLoginName($loginName);
        if ($user === null) {
            // Keep the unknown-user path as expensive as a real failed password check.
            $this->authenticationService->authenticateUnknownUser($request->password);
            $this->recordLoginFailure($rateLimitKeys, null, $loginName, $clientAddress);
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        $authenticated = $this->authenticationService->authenticate($request->password, $user);
        if ($authenticated === false || $user->getState() !== self::ACTIVE_USER_STATE) {
            $this->recordLoginFailure(
                $rateLimitKeys,
                (int)$user->getId(),
                $loginName,
                $clientAddress,
            );
            return new Response(HttpStatus::UNAUTHORIZED);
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
        if ($user === null || $user->getState() !== self::ACTIVE_USER_STATE) {
            $this->recordLoginFailure(
                $rateLimitKeys,
                $userId,
                $loginName,
                $clientAddress,
            );
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        $sessionUserData = new SessionUserData(
            $user->getId(),
            $user->getDisplayName(),
            $user->getAccessLevel(),
        );
        $this->sessionService->startSessionForLogin();
        $this->sessionService->setAuthenticatedUserData($sessionUserData);
        $this->sessionService->regenerateId();
        if (!$this->sessionService->isSessionSecurityContextValid(fresh: true)
            || $this->sessionService->getUserData() === null
        ) {
            $this->recordLoginFailure(
                $rateLimitKeys,
                $userId,
                $loginName,
                $clientAddress,
            );
            return new Response(HttpStatus::UNAUTHORIZED);
        }

        $this->rateLimitService->reset($this->loginNameRateLimitKey($loginName));
        $this->sessionService->setQuickTagsEnabled(false);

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
            return $this->tooManyRequests((int)$result->retryAfterSeconds);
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

    /** @return list<string> */
    private function loginRateLimitKeys(string $loginName, ?string $clientAddress): array
    {
        return [
            $this->loginNameRateLimitKey($loginName),
            $this->loginClientRateLimitKey($clientAddress),
        ];
    }

    private function loginNameRateLimitKey(string $loginName): string
    {
        return 'login:name:' . $loginName;
    }

    private function loginClientRateLimitKey(?string $clientAddress): string
    {
        return 'login:client:' . ($clientAddress ?? 'unknown');
    }

    /** @param list<string> $rateLimitKeys */
    private function recordLoginFailure(
        array $rateLimitKeys,
        ?int $userId,
        string $loginName,
        ?string $clientAddress,
    ): void {
        $this->rateLimitService->recordLoginFailures(
            $rateLimitKeys,
            $this->globalSettingsService->getRateLimitLoginMaxFailures(),
            $this->globalSettingsService->getRateLimitWindowSeconds(),
            $this->globalSettingsService->getRateLimitLoginCooldownSeconds(),
            $this->globalSettingsService->getRateLimitLoginCooldownCapSeconds(),
            $userId,
            $loginName,
            $clientAddress,
        );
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
