<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImageQueryService;

readonly class TagmeController
{
    public function __construct(
        private ImageEntityService      $imageEntityService,
        private ImageQueryService       $imageQueryService,
        private ImageAccessPolicy       $imageAccessPolicy,
        private RequestIdentityService  $requestIdentityService,
    )
    {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function getRandomAction(EmptyRequest $request): Response
    {
        $image = $this->imageEntityService->findRandomTagmeImage();
        if ($image === null || $image->getId() === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $user = $this->requestIdentityService->requireUserData();
        if (!$this->imageAccessPolicy->canViewSampleForTagme($image, $user->accessLevel, $user->id)) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        $canViewDetail = $this->imageAccessPolicy->canViewDetail(
            $image,
            $user->accessLevel,
            $user->id,
        );
        $imageData = $canViewDetail
            ? $this->imageQueryService->getImageDetailForEntity($image)
            : $this->imageQueryService->getTagmeGameForEntity($image);

        return new JsonResponse(['image' => $imageData]);
    }
}
