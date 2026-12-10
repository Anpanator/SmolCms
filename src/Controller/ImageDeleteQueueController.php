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
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Image\ImageReviewService;

/**
 * Delete queue: images that moderators removed from the regular collection.
 * They stay hidden until restored or deleted for real from this queue.
 */
readonly class ImageDeleteQueueController
{
    public function __construct(
        private ImageReviewService $imageReviewService,
        private SessionService     $sessionService,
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
        return $this->processAction(
            (int)$request->id,
            fn(int $id): bool => $this->imageReviewService->restore(
                $id,
                $this->sessionService->getUserData()?->id,
            ),
        );
    }

    #[Authenticated(AccessLevel::MOD)]
    public function deleteAction(IdRequest $request): Response
    {
        return $this->processAction(
            (int)$request->id,
            fn(int $id): bool => $this->imageReviewService->deleteQueued(
                $id,
                $this->sessionService->getUserData()?->id,
            ),
        );
    }

    #[Authenticated(AccessLevel::MOD)]
    public function deleteAllAction(EmptyRequest $request): Response
    {
        $deletedIds = $this->imageReviewService->deleteAllQueued(
            $this->sessionService->getUserData()?->id,
        );

        return new JsonResponse(['deletedCount' => count($deletedIds)]);
    }

    private function processAction(int $id, callable $action): Response
    {
        if (!$action($id)) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return new JsonResponse(status: HttpStatus::NO_CONTENT);
    }
}
