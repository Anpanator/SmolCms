<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use LogicException;
use SensitiveParameter;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload;
use SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\ReauthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\WebAuthn\Exception\WebAuthnCeremonyException;
use SmolCms\Service\WebAuthn\Exception\WebAuthnDuplicateCredentialException;
use SmolCms\Service\WebAuthn\Exception\WebAuthnValidationException;
use SmolCms\Service\WebAuthn\WebAuthnCeremonyService;

/**
 * Session-only management of the current user's WebAuthn credentials. Sensitive
 * mutations require a fresh re-authentication confirmation before consuming a
 * registration challenge or deleting a credential.
 */
readonly class ProfileWebAuthnController
{
    public function __construct(
        private RequestIdentityService $requestIdentityService,
        private WebAuthnCeremonyService $webAuthnCeremonyService,
        private ReauthenticationService $reauthenticationService,
    ) {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function getAction(EmptyRequest $request): Response
    {
        $actor = $this->requestIdentityService->requireUserData();

        return new JsonResponse([
            'credentials' => $this->webAuthnCeremonyService->listCredentials($actor->id),
        ]);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function optionsAction(EmptyRequest $request): Response
    {
        return new JsonResponse($this->webAuthnCeremonyService->createRegistrationOptions(
            $request->rawRequest->url,
            $this->requireUserEntity(),
        ));
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function registerAction(WebAuthnRegistrationRequest $request): Response
    {
        $confirmationRequired = $this->reauthenticationService->requireFreshConfirmation();
        if ($confirmationRequired !== null) {
            return $confirmationRequired;
        }
        $actor = $this->requestIdentityService->requireUserData();
        $response = WebAuthnRegistrationPayload::parse($request->credential)
            ?? throw new LogicException('A validated WebAuthn registration payload cannot be absent.');
        try {
            $credential = $this->webAuthnCeremonyService->completeRegistration(
                $request->rawRequest->url,
                $actor->id,
                (string)$request->name,
                $response,
            );
        } catch (WebAuthnDuplicateCredentialException) {
            return new Response(HttpStatus::CONFLICT);
        } catch (WebAuthnCeremonyException|WebAuthnValidationException) {
            return new Response(HttpStatus::BAD_REQUEST);
        }
        $this->reauthenticationService->consumeConfirmation();

        return new JsonResponse(['credential' => $credential], HttpStatus::CREATED);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function deleteAction(EmptyRequest $request, #[SensitiveParameter] $credentialId): Response
    {
        $confirmationRequired = $this->reauthenticationService->requireFreshConfirmation();
        if ($confirmationRequired !== null) {
            return $confirmationRequired;
        }
        $actor = $this->requestIdentityService->requireUserData();
        if (!$this->webAuthnCeremonyService->removeCredential($actor->id, (string)$credentialId)) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $this->reauthenticationService->consumeConfirmation();

        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }

    private function requireUserEntity(): UserEntity
    {
        $userData = $this->requestIdentityService->requireUserData();
        $user = $this->requestIdentityService->getUserEntity();
        if ($user === null || $user->getId() !== $userData->id) {
            throw new LogicException('The authenticated user row is missing for WebAuthn registration.');
        }
        return $user;
    }
}
