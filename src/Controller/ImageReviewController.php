<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\IdRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Image\ImageReviewService;

readonly class ImageReviewController
{
    public function __construct(
        private ImageReviewService      $imageReviewService,
        private RequestIdentityService  $requestIdentityService,
    )
    {
    }

    #[Authenticated(AccessLevel::MOD)]
    public function queueAction(EmptyRequest $request): Response
    {
        return new JsonResponse(
            ['images' => $this->imageReviewService->getReviewQueue()]
        );
    }

    #[Authenticated(AccessLevel::MOD)]
    public function approveAction(IdRequest $request): Response
    {
        return ActionResultResponse::fromResult($this->imageReviewService->approve(
            (int)$request->id,
            $this->requestIdentityService->getUserId(),
        ));
    }

    #[Authenticated(AccessLevel::MOD)]
    public function rejectAction(IdRequest $request): Response
    {
        return ActionResultResponse::fromResult($this->imageReviewService->reject(
            (int)$request->id,
            $this->requestIdentityService->getUserId(),
        ));
    }

    #[Authenticated(AccessLevel::MOD)]
    public function deleteAction(IdRequest $request): Response
    {
        return ActionResultResponse::fromResult($this->imageReviewService->queueForDeletion(
            (int)$request->id,
            $this->requestIdentityService->getUserId(),
        ));
    }
}
