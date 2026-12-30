<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use LogicException;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\ReauthRequest;
use SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\ReauthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;

readonly class ReauthController
{
    public function __construct(
        private RequestIdentityService $requestIdentityService,
        private ReauthenticationService $reauthenticationService,
    ) {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function optionsAction(EmptyRequest $request): Response
    {
        return new JsonResponse(
            $this->reauthenticationService->createOptions(
                $request->rawRequest->url,
                $this->requireUserEntity(),
            ),
        );
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function postAction(ReauthRequest $request): Response
    {
        $result = $this->reauthenticationService->verify(
            $request->rawRequest->url,
            $this->requireUserEntity(),
            (string)$request->password,
            WebAuthnAssertionPayload::parse($request->credential),
            $request->rawRequest->clientAddress,
        );
        if ($result->isRateLimited()) {
            return new Response(
                HttpStatus::TOO_MANY_REQUESTS,
                headers: [
                    HttpHeader::RETRY_AFTER->value => (string)max(1, (int)$result->retryAfterSeconds),
                ],
            );
        }
        if (!$result->succeeded) {
            return new Response(HttpStatus::FORBIDDEN);
        }
        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }

    private function requireUserEntity(): UserEntity
    {
        $userData = $this->requestIdentityService->requireUserData();
        $user = $this->requestIdentityService->getUserEntity();
        if ($user === null || $user->getId() !== $userData->id) {
            throw new LogicException('The authenticated user row is missing during re-authentication.');
        }
        return $user;
    }
}
