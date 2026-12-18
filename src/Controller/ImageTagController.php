<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\ImageTagRemoveRequest;
use SmolCms\Data\Request\ImageTagsRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\ImageTagMutationForbiddenException;
use SmolCms\Exception\TagmeRemovalBlockedException;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\Tag\UserTagUsageService;

readonly class ImageTagController
{
    public function __construct(
        private TagAssociationService     $tagAssociationService,
        private ImageAccessPolicy         $imageAccessPolicy,
        private RequestIdentityService    $requestIdentityService,
        private UserTagUsageService       $userTagUsageService,
    )
    {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function addAction(ImageTagsRequest $request): Response
    {
        $imageId = $request->imageId;
        $tagNames = TagName::split($request->tags);
        $user = $this->requestIdentityService->requireUserData();
        $image = $this->imageAccessPolicy->findImage($imageId);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        if (!$this->imageAccessPolicy->canMutateTags($image, $user->accessLevel, $user->id)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        try {
            $result = $this->tagAssociationService->addTagsToImageWithChanges($imageId, $tagNames, $user->id);
        } catch (ImageTagMutationForbiddenException) {
            return new Response(HttpStatus::FORBIDDEN);
        }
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
        $user = $this->requestIdentityService->requireUserData();
        $image = $this->imageAccessPolicy->findImage($imageId);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        if (!$this->imageAccessPolicy->canMutateTags($image, $user->accessLevel, $user->id)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        $normalizedTagName = TagName::normalizeTag($tagName);
        try {
            $removed = $this->tagAssociationService->removeTagFromImage($imageId, $normalizedTagName, $user->id);
        } catch (ImageTagMutationForbiddenException) {
            return new Response(HttpStatus::FORBIDDEN);
        } catch (TagmeRemovalBlockedException) {
            return new Response(HttpStatus::CONFLICT);
        }
        if (!$removed) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $this->userTagUsageService->recordTagRemoved($user->id, $normalizedTagName);

        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }
}
