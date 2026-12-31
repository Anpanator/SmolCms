<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\IdRequest;
use SmolCms\Data\Request\ImageListRequest;
use SmolCms\Data\Request\ImageNeighborRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Image\ImageTagFilterParser;

readonly class ImageApiController
{
    public function __construct(
        private ImageQueryService       $imageQueryService,
        private ImageAccessPolicy       $imageAccessPolicy,
        private RequestIdentityService  $requestIdentityService,
        private ImageTagFilterParser    $tagFilterParser,
    )
    {
    }

    public function getImageListAction(ImageListRequest $request): Response
    {
        $page = $request->page === null ? 1 : (int)$request->page;
        $tagFilter = $this->tagFilterParser->parse($request->tags);

        $user = $this->requestIdentityService->getUserData();
        $canViewAllPending = $user !== null
            && $this->imageAccessPolicy->canViewAllPending($user->accessLevel);
        return new JsonResponse($this->imageQueryService->getImagePage(
            $page,
            [],
            $user?->id,
            $canViewAllPending,
            null,
            $tagFilter,
        ));
    }

    public function getImageDetailAction(IdRequest $request): Response
    {
        $image = $this->imageAccessPolicy->findImage((int)$request->id);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $user = $this->requestIdentityService->getUserData();
        if (!$this->imageAccessPolicy->canViewDetail(
            $image,
            $user?->accessLevel ?? AccessLevel::NOVICE,
            $user?->id,
        )) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        return new JsonResponse(['image' => $this->imageQueryService->getImageDetailForEntity($image)]);
    }

    public function getImageNeighborAction(ImageNeighborRequest $request): Response
    {
        $id = (int)$request->id;
        $direction = $request->direction;

        $image = $this->imageAccessPolicy->findImage($id);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $user = $this->requestIdentityService->getUserData();
        if (!$this->imageAccessPolicy->canViewDetail(
            $image,
            $user?->accessLevel ?? AccessLevel::NOVICE,
            $user?->id,
        )) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        return new JsonResponse(['id' => $this->imageQueryService->getNeighborId(
            $id,
            $direction === 'next',
            $user?->id,
            $user !== null && $this->imageAccessPolicy->canViewAllPending($user->accessLevel),
        )]);
    }
}
