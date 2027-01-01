<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Image\ImageReviewService;

/**
 * ImageReviewService with a test hook between the committed row deletion and
 * the post-commit file cleanup.
 */
readonly class CleanupRaceImageReviewService extends ImageReviewService
{
    public function __construct(
        ImageEntityService      $imageEntityService,
        ImageQueryService       $imageQueryService,
        UserService             $userService,
        LoggingService          $loggingService,
        AuditLogService         $auditLogService,
        ImageFileCleanupService $imageFileCleanupService,
        private CleanupRaceHook $hook,
    )
    {
        parent::__construct(
            $imageEntityService,
            $imageQueryService,
            $userService,
            $loggingService,
            $auditLogService,
            $imageFileCleanupService,
        );
    }

    protected function deleteImageFilesAfterCommit(array $files): void
    {
        $this->hook->afterDeleteCommit();
        parent::deleteImageFilesAfterCommit($files);
    }
}
