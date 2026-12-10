<?php
declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\IdRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Image\ImageReviewService;

/**
 * Delete queue: images that moderators removed from the regular collection.
 * They stay hidden until restored or deleted for real from this queue.
 */
readonly class ImageDeleteQueueController
{
    public function __construct(
        private ImageReviewService       $imageReviewService,
        private RequestIdentityService   $requestIdentityService,
    )
    {
    }

    #[Authenticated(AccessLevel::MOD)]
    public function queueAction(EmptyRequest $request): Response
    {
        return new JsonResponse(['images' => $this->imageReviewService->getDeletionQueue()]);
    }

    #[Authenticated(AccessLevel::MOD)]
    public function restoreAction(IdRequest $request): Response
    {
        return ActionResultResponse::fromResult($this->imageReviewService->restore(
            (int)$request->id,
            $this->requestIdentityService->getUserId(),
        ));
    }

    #[Authenticated(AccessLevel::MOD)]
    public function deleteAction(IdRequest $request): Response
    {
        return ActionResultResponse::fromResult($this->imageReviewService->deleteQueued(
            (int)$request->id,
            $this->requestIdentityService->getUserId(),
        ));
    }

    #[Authenticated(AccessLevel::MOD)]
    public function deleteAllAction(EmptyRequest $request): Response
    {
        $deletedIds = $this->imageReviewService->deleteAllQueued(
            $this->requestIdentityService->getUserId(),
        );

        return new JsonResponse(['deletedCount' => count($deletedIds)]);
    }
}
