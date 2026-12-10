<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Image\ImageReviewService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageReviewServiceBatchTest extends SimpleTestCase
{
    #[Mock(ImageEntityService::class)]
    private ImageEntityService|MockObject $imageEntityService;

    #[StubAttribute(ImageQueryService::class)]
    private ImageQueryService|Stub $imageQueryService;

    #[Mock(UserService::class)]
    private UserService|MockObject $userService;

    #[StubAttribute(LoggingService::class)]
    private LoggingService|Stub $loggingService;

    #[StubAttribute(FileSystemAccessService::class)]
    private FileSystemAccessService|Stub $fileSystemAccessService;

    #[StubAttribute(AuditLogService::class)]
    private AuditLogService|Stub $auditLogService;

    private ImageReviewService $imageReviewService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageReviewService = new ImageReviewService(
            $this->imageEntityService,
            $this->imageQueryService,
            $this->userService,
            $this->loggingService,
            $this->fileSystemAccessService,
            $this->auditLogService,
        );
    }

    public function testReviewQueueLoadsUploadersInOneBatchAndCapsTheQuery(): void
    {
        $first = $this->createImage(1, 5, ImageStatus::PENDING_REVIEW, null);
        $second = $this->createImage(2, 6, ImageStatus::PENDING_REVIEW, null);
        $third = $this->createImage(3, 5, ImageStatus::PENDING_REVIEW, null);

        $this->imageEntityService->expects(self::once())
            ->method('findReviewQueue')
            ->with(ImageReviewService::QUEUE_LIMIT)
            ->willReturn([$first, $second, $third]);
        $this->imageQueryService->method('getThumbSrc')->willReturn(null);
        $this->imageQueryService->method('getSampleSrc')->willReturn(null);
        $this->userService->expects(self::once())
            ->method('findByIds')
            ->with([5, 6])
            ->willReturn([
                5 => $this->createUser(5, 'First Uploader'),
                6 => $this->createUser(6, 'Second Uploader'),
            ]);
        $this->userService->expects(self::never())->method('findOneById');

        $queue = $this->imageReviewService->getReviewQueue();

        self::assertSame([1, 2, 3], array_column($queue, 'id'));
        self::assertSame([5, 6, 5], array_column($queue, 'uploaderId'));
        self::assertSame(
            ['First Uploader', 'Second Uploader', 'First Uploader'],
            array_column($queue, 'uploader'),
        );
    }

    public function testDeletionQueueAlsoLoadsUploadersInOneBatch(): void
    {
        $image = $this->createImage(4, 9, ImageStatus::ACCEPTED, new DateTime('2026-01-02 03:04:05'));

        $this->imageEntityService->expects(self::once())
            ->method('findDeletionQueue')
            ->with(ImageReviewService::QUEUE_LIMIT)
            ->willReturn([$image]);
        $this->imageQueryService->method('getThumbSrc')->willReturn(null);
        $this->imageQueryService->method('getSampleSrc')->willReturn(null);
        $this->userService->expects(self::once())
            ->method('findByIds')
            ->with([9])
            ->willReturn([9 => $this->createUser(9, 'Queued Uploader')]);
        $this->userService->expects(self::never())->method('findOneById');

        $queue = $this->imageReviewService->getDeletionQueue();

        self::assertSame([['id' => 4, 'uploaderId' => 9, 'uploader' => 'Queued Uploader']], array_map(
            static fn(array $entry): array => [
                'id' => $entry['id'],
                'uploaderId' => $entry['uploaderId'],
                'uploader' => $entry['uploader'],
            ],
            $queue,
        ));
    }

    public function testMissingUploaderIsMappedToNull(): void
    {
        $image = $this->createImage(5, 12, ImageStatus::PENDING_REVIEW, null);

        $this->imageEntityService->expects(self::once())
            ->method('findReviewQueue')
            ->willReturn([$image]);
        $this->imageQueryService->method('getThumbSrc')->willReturn(null);
        $this->imageQueryService->method('getSampleSrc')->willReturn(null);
        $this->userService->expects(self::once())
            ->method('findByIds')
            ->with([12])
            ->willReturn([]);

        $queue = $this->imageReviewService->getReviewQueue();

        self::assertNull($queue[0]['uploaderId']);
        self::assertNull($queue[0]['uploader']);
    }

    private function createImage(
        int $id,
        int $userId,
        ImageStatus $status,
        ?DateTime $uploadDate,
    ): ImageEntity {
        return new ImageEntity(
            id: $id,
            userId: $userId,
            uploadDate: $uploadDate ?? new DateTime('2026-01-01 00:00:00'),
            status: $status,
            checksum: str_repeat('a', 64),
            originalExtension: 'jpeg',
        );
    }

    private function createUser(int $id, string $displayName): UserEntity
    {
        return new UserEntity(
            id: $id,
            loginName: 'user-' . $id,
            password: 'hashed-password',
            displayName: $displayName,
            state: 'active',
            registerDate: new DateTime('2026-01-01 00:00:00'),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
    }
}
