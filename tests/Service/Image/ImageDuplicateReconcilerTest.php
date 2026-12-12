<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImageDuplicateReconciler;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ImageDuplicateReconcilerTest extends SimpleTestCase
{
    #[Mock(ImageEntityService::class)]
    private ImageEntityService|MockObject $imageEntityService;

    #[Mock(AuditLogService::class)]
    private AuditLogService|MockObject $auditLogService;

    #[Mock(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    private ImageDuplicateReconciler $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testee = new ImageDuplicateReconciler(
            $this->imageEntityService,
            $this->auditLogService,
            $this->loggingService,
        );
    }

    public function testDiscardDuplicateEntitiesKeepsOldestAndDeletesNewerInsideOneTransaction(): void
    {
        $canonical = $this->createImage(1, new DateTime('2026-01-01 00:00:00'));
        $duplicate = $this->createImage(2, new DateTime('2026-01-02 00:00:00'));

        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('deleteById')
            ->with(2);
        $this->auditLogService->expects(self::once())
            ->method('recordMany')
            ->with(
                null,
                AuditActionType::IMAGE_DUPLICATE_DELETED,
                ['image_id=2;duplicate_of=1'],
            );
        $this->loggingService->expects(self::once())
            ->method('log')
            ->with(
                LogLevel::WARNING,
                self::callback(
                    static fn(string $message): bool => str_contains($message, 'duplicate image records')
                        && str_contains($message, 'discarding image(s) 2')
                ),
            );

        $entities = $this->testee->discardDuplicateEntities(
            [$canonical, $duplicate],
            'original.png',
        );

        self::assertSame([$canonical], $entities);
    }

    public function testDiscardDuplicateEntitiesLeavesQueuedDuplicatesForRestore(): void
    {
        $canonical = $this->createImage(1, new DateTime('2026-01-01 00:00:00'));
        $queued = $this->createImage(
            2,
            new DateTime('2026-01-02 00:00:00'),
            deletedAt: new DateTime('2026-01-03 00:00:00'),
        );

        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->imageEntityService->expects(self::never())->method('deleteById');
        $this->auditLogService->expects(self::never())->method('recordMany');
        $this->loggingService->expects(self::never())->method('log');

        $entities = $this->testee->discardDuplicateEntities([$canonical, $queued], 'original.png');

        self::assertSame([$canonical, $queued], $entities);
    }

    public function testDiscardDuplicateEntitiesSkipsTransactionWhenNoActiveDuplicateExists(): void
    {
        $queued = $this->createImage(
            2,
            new DateTime('2026-01-02 00:00:00'),
            deletedAt: new DateTime('2026-01-03 00:00:00'),
        );

        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->imageEntityService->expects(self::never())->method('deleteById');
        $this->auditLogService->expects(self::never())->method('recordMany');
        $this->loggingService->expects(self::never())->method('log');

        self::assertSame([$queued], $this->testee->discardDuplicateEntities([$queued], 'original.png'));
    }

    private function createImage(
        int $id,
        DateTime $uploadDate,
        ?DateTime $deletedAt = null,
    ): ImageEntity {
        return new ImageEntity(
            id: $id,
            userId: 1,
            uploadDate: $uploadDate,
            status: ImageStatus::PENDING,
            checksum: hash('sha256', 'duplicate'),
            originalExtension: 'png',
            deletedAt: $deletedAt,
        );
    }
}
