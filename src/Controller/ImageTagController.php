<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\ImageTagRemoveRequest;
use SmolCms\Data\Request\ImageTagsRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\TagmeRemovalBlockedException;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\UserTagUsageService;

readonly class ImageTagController
{
    public function __construct(
        private TagService $tagService,
        private ImageAccessPolicy $imageAccessPolicy,
        private SessionService $sessionService,
        private UserTagUsageService $userTagUsageService,
    )
    {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function addAction(ImageTagsRequest $request): Response
    {
        $imageId = $request->imageId;
        $tagNames = self::parseTagNames($request->tags);
        $user = $this->sessionService->getUserData();
        if ($user === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        $image = $this->imageAccessPolicy->findImage($imageId);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        if (!$this->imageAccessPolicy->canMutateTags($image, $user->accessLevel, $user->id)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        $result = $this->tagService->addTagsToImageWithChanges($imageId, $tagNames, $user->id);
        foreach ($result['newlyAttached'] as $tagName) {
            $this->userTagUsageService->recordTagAdded($user->id, $tagName);
        }

        return new JsonResponse([
            'applied' => $result['applied'],
            'unknown' => $result['unknown'],
        ]);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function removeAction(ImageTagRemoveRequest $request): Response
    {
        $imageId = $request->imageId;
        $tagName = $request->tag;
        $user = $this->sessionService->getUserData();
        if ($user === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        $image = $this->imageAccessPolicy->findImage($imageId);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        if (!$this->imageAccessPolicy->canMutateTags($image, $user->accessLevel, $user->id)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        $normalizedTagName = TagService::normalizeName($tagName);
        try {
            $removed = $this->tagService->removeTagFromImage($imageId, $normalizedTagName, $user->id);
        } catch (TagmeRemovalBlockedException) {
            return new Response(HttpStatus::CONFLICT);
        }
        if (!$removed) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $this->userTagUsageService->recordTagRemoved($user->id, $normalizedTagName);

        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }

    /** @return list<string> */
    private static function parseTagNames(string $tags): array
    {
        $tagNames = [];
        foreach (explode(',', $tags) as $tagName) {
            $tagName = trim($tagName);
            if ($tagName !== '') {
                $tagNames[] = $tagName;
            }
        }
        return $tagNames;
    }
}
