<?php

declare(strict_types=1);

namespace SmolCms\Controller\ShareLink;

use SmolCms\Controller\ActionResultResponse;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\ShareLink\CreateShareLinkRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\ShareLink\ShareLinkService;

/**
 * Session-authenticated management of the current user's share links. Path IDs
 * are untyped strings from the router; malformed, overflow, unknown, or
 * foreign IDs return an empty 404.
 */
readonly class ShareLinkController
{
    public function __construct(
        private ShareLinkService $shareLinkService,
        private RequestIdentityService $requestIdentityService,
    ) {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function getListAction(EmptyRequest $request): Response
    {
        $actor = $this->requestIdentityService->requireUserData();

        return new JsonResponse([
            'shareLinks' => $this->shareLinkService->listActiveForOwner($actor->id),
        ]);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function createAction(CreateShareLinkRequest $request): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $shareLink = $this->shareLinkService->createForOwner(
            $actor->id,
            ShareLinkPage::from((string)$request->page),
            $request->parameters,
            $request->name,
            $request->permanent ?? false,
        );

        return $shareLink === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse(['shareLink' => $shareLink], HttpStatus::CREATED);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function deleteAction(EmptyRequest $request, $shareLinkId): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $shareLinkId = self::parsePositiveId((string)$shareLinkId);
        if ($shareLinkId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return ActionResultResponse::fromResult(
            $this->shareLinkService->deleteForOwner($actor->id, $shareLinkId),
        );
    }

    private static function parsePositiveId(string $value): ?int
    {
        if ($value === '' || !ctype_digit($value)) {
            return null;
        }
        $digits = ltrim($value, '0');
        if ($digits === '') {
            return null;
        }
        $maximum = (string)PHP_INT_MAX;
        $comparison = strlen($digits) <=> strlen($maximum);
        if ($comparison > 0 || ($comparison === 0 && strcmp($digits, $maximum) > 0)) {
            return null;
        }

        return (int)$digits;
    }
}
