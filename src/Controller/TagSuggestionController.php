<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\IdRequest;
use SmolCms\Data\Request\TagSuggestionCreateRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Tag\TagName;
use SmolCms\Service\Tag\TagSuggestionService;

readonly class TagSuggestionController
{
    public function __construct(
        private TagSuggestionService    $tagSuggestionService,
        private ImageAccessPolicy       $imageAccessPolicy,
        private RequestIdentityService  $requestIdentityService,
    )
    {
    }

    #[Authenticated(AccessLevel::FELLOW)]
    public function createAction(TagSuggestionCreateRequest $request): Response
    {
        $imageId = $request->imageId;
        $tagNames = TagName::split($request->tags);
        $user = $this->requestIdentityService->getUserData();
        if ($user === null) {
            return new Response(HttpStatus::UNAUTHORIZED);
        }
        $image = $this->imageAccessPolicy->findImage($imageId);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        if (!$this->imageAccessPolicy->canSuggest($image, $user->accessLevel, $user->id)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        $suggested = $this->tagSuggestionService->createSuggestions($imageId, $user->id, $tagNames);

        return new JsonResponse(['suggested' => $suggested], HttpStatus::CREATED);
    }

    #[Authenticated(AccessLevel::MOD)]
    public function queueAction(EmptyRequest $request): Response
    {
        return new JsonResponse(['suggestions' => $this->tagSuggestionService->getQueue()]);
    }

    #[Authenticated(AccessLevel::MOD)]
    public function approveAction(IdRequest $request): Response
    {
        return ActionResultResponse::fromResult($this->tagSuggestionService->approve(
            (int)$request->id,
            $this->requestIdentityService->getUserId(),
        ));
    }

    #[Authenticated(AccessLevel::MOD)]
    public function rejectAction(IdRequest $request): Response
    {
        return ActionResultResponse::fromResult($this->tagSuggestionService->reject(
            (int)$request->id,
            $this->requestIdentityService->getUserId(),
        ));
    }
}
