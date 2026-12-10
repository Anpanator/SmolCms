<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\IdRequest;
use SmolCms\Data\Request\ImageListRequest;
use SmolCms\Data\Request\ImageNeighborRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\AuthorizedResource;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImageDetailResourcePolicy;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Tag\TagName;

readonly class ImageApiController
{
    public function __construct(
        private ImageQueryService       $imageQueryService,
        private ImageAccessPolicy       $imageAccessPolicy,
        private RequestIdentityService  $requestIdentityService,
    )
    {
    }

    public function getImageListAction(ImageListRequest $request): Response
    {
        $page = $request->page === null ? 1 : (int)$request->page;
        $tags = $request->tags === null ? [] : TagName::splitUnique($request->tags);

        $user = $this->requestIdentityService->getUserData();
        $canViewAllPending = $user !== null
            && $this->imageAccessPolicy->canViewAllPending($user->accessLevel);
        return new JsonResponse($this->imageQueryService->getImagePage(
            $page,
            $tags,
            $user?->id,
            $canViewAllPending,
        ));
    }

    #[AuthorizedResource(resourceIdParam: 'id', policy: ImageDetailResourcePolicy::class)]
    public function getImageDetailAction(IdRequest $request): Response
    {
        $id = (int)$request->id;

        $image = $this->imageAccessPolicy->findImage($id);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse(['image' => $this->imageQueryService->getImageDetailForEntity($image)]);
    }

    #[AuthorizedResource(resourceIdParam: 'id', policy: ImageDetailResourcePolicy::class)]
    public function getImageNeighborAction(ImageNeighborRequest $request): Response
    {
        $id = (int)$request->id;
        $direction = $request->direction;

        $user = $this->requestIdentityService->getUserData();
        $image = $this->imageAccessPolicy->findImage($id);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse(['id' => $this->imageQueryService->getNeighborId(
            $id,
            $direction === 'next',
            $user?->id,
            $user !== null && $this->imageAccessPolicy->canViewAllPending($user->accessLevel),
        )]);
    }
}
