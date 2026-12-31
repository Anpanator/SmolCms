<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Request\ImageRatingRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\ImageRatingMutationForbiddenException;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImageRatingService;

readonly class ImageRatingController
{
    public function __construct(
        private ImageRatingService      $imageRatingService,
        private ImageAccessPolicy       $imageAccessPolicy,
        private RequestIdentityService  $requestIdentityService,
    )
    {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function updateAction(ImageRatingRequest $request): Response
    {
        $imageId = (int)$request->imageId;
        $rating = ImageRating::from((string)$request->rating);
        $user = $this->requestIdentityService->requireUserData();
        $image = $this->imageAccessPolicy->findImage($imageId);
        if ($image === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        if (!$this->imageAccessPolicy->canRate($image, $user->accessLevel, $user->id)) {
            return new Response(HttpStatus::FORBIDDEN);
        }

        try {
            $updated = $this->imageRatingService->updateRating($imageId, $rating, $user->id);
        } catch (ImageRatingMutationForbiddenException) {
            return new Response(HttpStatus::FORBIDDEN);
        }
        if ($updated === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse(['rating' => $rating->value]);
    }
}
