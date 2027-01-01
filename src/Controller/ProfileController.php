<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\IdRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\ReauthenticationService;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\Service\DB\RateLimitService;
use SmolCms\Service\DB\TagApprovalService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\WebAuthn\WebAuthnCeremonyService;

readonly class ProfileController
{
    private const int RECENT_UPLOADS_LIMIT = 15;

    public function __construct(
        private RequestIdentityService  $requestIdentityService,
        private TagApprovalService      $tagApprovalService,
        private ImageQueryService       $imageQueryService,
        private UserService             $userService,
        private AuditLogQueryService    $auditLogQueryService,
        private ApiKeyService           $apiKeyService,
        private RateLimitService        $rateLimitService,
        private GlobalSettingsService   $globalSettingsService,
        private ReauthenticationService $reauthenticationService,
        private WebAuthnCeremonyService $webAuthnCeremonyService,
    )
    {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function getAction(EmptyRequest $request): Response
    {
        $user = $this->requestIdentityService->requireUserData();
        return new JsonResponse([
            'approvedTagSuggestions' => $this->tagApprovalService->countForUser($user->id),
            'recentUploads' => $this->imageQueryService->getRecentUploadsForUser(
                $user->id,
                self::RECENT_UPLOADS_LIMIT,
                viewerId: $user->id,
            ),
            'hasApiKey' => $this->apiKeyService->hasForUser($user->id),
            'blacklistedTags' => $this->userService->getBlacklistedTags($user->id),
        ]);
    }

    #[Authenticated(AccessLevel::WIZARD)]
    public function generateApiKeyAction(EmptyRequest $request): Response
    {
        $user = $this->requestIdentityService->requireUserData();
        $reauthenticationRequired = $this->webAuthnCeremonyService->hasCredentials($user->id);
        if ($reauthenticationRequired) {
            $confirmationRequired = $this->reauthenticationService->requireFreshConfirmation();
            if ($confirmationRequired !== null) {
                return $confirmationRequired;
            }
        }

        $retryAfter = $this->rateLimitService->consume(
            'api-key:user:' . $user->id,
            $this->globalSettingsService->getRateLimitApiKeyMaxAttempts(),
            $this->globalSettingsService->getRateLimitWindowSeconds(),
            $this->globalSettingsService->getRateLimitApiKeyCooldownSeconds(),
            $user->id,
            'api-key',
        );
        if ($retryAfter !== null) {
            return new Response(
                HttpStatus::TOO_MANY_REQUESTS,
                headers: [HttpHeader::RETRY_AFTER->value => (string)$retryAfter],
            );
        }
        $apiKey = $this->apiKeyService->generateForUser($user->id);
        if ($reauthenticationRequired) {
            $this->reauthenticationService->consumeConfirmation();
        }

        return new JsonResponse(['apiKey' => $apiKey], HttpStatus::CREATED);
    }

    #[Authenticated(AccessLevel::WIZARD)]
    public function deleteApiKeyAction(EmptyRequest $request): Response
    {
        $user = $this->requestIdentityService->requireUserData();
        $reauthenticationRequired = $this->webAuthnCeremonyService->hasCredentials($user->id);
        if ($reauthenticationRequired) {
            $confirmationRequired = $this->reauthenticationService->requireFreshConfirmation();
            if ($confirmationRequired !== null) {
                return $confirmationRequired;
            }
        }

        $deleted = $this->apiKeyService->deleteForUser($user->id);
        if ($deleted && $reauthenticationRequired) {
            $this->reauthenticationService->consumeConfirmation();
        }
        return ActionResultResponse::fromResult($deleted);
    }

    public function getUserAction(IdRequest $request): Response
    {
        $sessionUser = $this->requestIdentityService->getUserData();
        $viewer = $this->requestIdentityService->getUserEntity();
        if ($viewer === null && $sessionUser !== null) {
            $viewer = $this->userService->findOneById($sessionUser->id);
        }

        $userId = (int)$request->id;

        $user = $viewer !== null && $viewer->getId() === $userId
            ? $viewer
            : $this->userService->findOneById($userId);
        if ($user === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $targetId = $user->getId() ?? $userId;
        $viewerIsTarget = $viewer !== null && $viewer->getId() === $targetId;
        // Response-field shaping, not route-resource authorization: this decides
        // whether the public profile includes moderation entries, not who may
        // read the profile.
        $canSeeModActions = $viewer !== null
            && !$viewerIsTarget
            && $viewer->getAccessLevel()->value >= AccessLevel::MOD->value
            && $user->getAccessLevel()->value < $viewer->getAccessLevel()->value;

        return new JsonResponse([
            'user' => [
                'id' => $targetId,
                'displayName' => $user->getDisplayName(),
                'accessLevel' => $user->getAccessLevel()->value,
                'registerDate' => $user->getRegisterDate()->format(DateTimeFormat::SQL),
            ],
            'approvedTagSuggestions' => $this->tagApprovalService->countForUser($targetId),
            'recentUploads' => $this->imageQueryService->getRecentUploadsForUser(
                $targetId,
                self::RECENT_UPLOADS_LIMIT,
                $viewerIsTarget,
                $viewer?->getId(),
            ),
            'modActions' => $canSeeModActions
                ? $this->auditLogQueryService->getRecentEntriesForUser($targetId, self::RECENT_UPLOADS_LIMIT)
                : [],
        ]);
    }
}
