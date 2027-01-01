<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\Service\Image\ImageOriginalCleanupService;
use SmolCms\Service\Image\ImagePathLayout;
use SmolCms\Service\Image\ImageProcessingPolicy;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageOriginalCleanupServiceTest extends SimpleTestCase
{
    private const string STORAGE_PATH = '/private/upload/test-original-cleanup';

    #[Mock(ImageEntityService::class)]
    private ImageEntityService|MockObject $imageEntityService;

    #[StubAttribute(ImageProcessingPolicy::class)]
    private ImageProcessingPolicy|Stub $processingPolicy;

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    #[StubAttribute(LoggingService::class)]
    private LoggingService|Stub $loggingService;

    private ImageOriginalCleanupService $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $imageFileCleanupService = new ImageFileCleanupService(
            $this->imageEntityService,
            $this->fileSystemAccessService,
            $this->loggingService,
        );
        $this->testee = new ImageOriginalCleanupService(
            $this->imageEntityService,
            $this->processingPolicy,
            $this->fileSystemAccessService,
            $this->loggingService,
            self::STORAGE_PATH,
            $imageFileCleanupService,
        );
    }

    public function testCleanupOriginalsCleansAtMostOneBatchOfOrphanedOriginals(): void
    {
        $fileNames = [];
        for ($index = 0; $index < 5; $index++) {
            $fileNames[] = ImagePathLayout::fileName(hash('sha256', 'orphan-' . $index), 'png');
        }
        $deletedPaths = [];

        $this->imageEntityService->expects(self::exactly(2))
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->with(self::STORAGE_PATH)
            ->willReturn($fileNames);
        $this->imageEntityService->method('findRetainedOriginalFileNames')->willReturn([]);
        $this->imageEntityService->expects(self::exactly(2))
            ->method('findByOriginalChecksum')
            ->willReturn([]);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('fileExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(2))
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });

        $this->testee->cleanupOriginals(2);

        self::assertSame(
            [
                self::STORAGE_PATH . '/' . $fileNames[0],
                self::STORAGE_PATH . '/' . $fileNames[1],
            ],
            $deletedPaths,
        );
    }

    public function testCleanupOriginalsSkipsInvalidFileNamesWhenBoundingTheBatch(): void
    {
        $orphan = ImagePathLayout::fileName(hash('sha256', 'orphan'), 'png');
        $deletedPaths = [];

        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->willReturn(['not-an-image.txt', $orphan]);
        $this->imageEntityService->method('findRetainedOriginalFileNames')->willReturn([]);
        $this->imageEntityService->expects(self::once())
            ->method('findByOriginalChecksum')
            ->willReturn([]);
        $this->fileSystemAccessService->method('fileExists')->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });

        $this->testee->cleanupOriginals(1);

        self::assertSame([self::STORAGE_PATH . '/' . $orphan], $deletedPaths);
    }

    public function testCleanupOriginalsSkipsRetainedOriginalsWithoutConsumingTheBatch(): void
    {
        $checksums = [];
        for ($index = 0; $index < 5; $index++) {
            $checksums[] = hash('sha256', 'cleanup-order-' . $index);
        }
        sort($checksums);
        $retainedChecksums = array_slice($checksums, 0, 3);
        $orphanChecksums = array_slice($checksums, 3);
        $fileNames = $checksums
            |> array_map(ImagePathLayout::fileName(?, 'png'), ?);
        $retainedFileNames = $retainedChecksums
            |> array_map(ImagePathLayout::fileName(?, 'png'), ?);
        $deletedPaths = [];

        $this->imageEntityService->expects(self::once())
            ->method('findRetainedOriginalFileNames')
            ->willReturn($retainedFileNames);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->with(self::STORAGE_PATH)
            ->willReturn($fileNames);
        $this->imageEntityService->expects(self::once())
            ->method('findByOriginalChecksum')
            ->with($orphanChecksums[0], 'png')
            ->willReturn([]);
        $this->fileSystemAccessService->method('fileExists')->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });

        $this->testee->cleanupOriginals(1);

        self::assertSame(
            [self::STORAGE_PATH . '/' . ImagePathLayout::fileName($orphanChecksums[0], 'png')],
            $deletedPaths,
        );
    }

    public function testCleanupOriginalsDeletesCompletedLeftoverAfterRetainedOriginal(): void
    {
        $checksums = [
            hash('sha256', 'retained-before-leftover'),
            hash('sha256', 'completed-leftover'),
        ];
        sort($checksums);
        $retainedName = ImagePathLayout::fileName($checksums[0], 'png');
        $leftoverName = ImagePathLayout::fileName($checksums[1], 'png');
        $accepted = $this->createImage(1, ImageStatus::ACCEPTED);
        $accepted->setChecksum($checksums[1]);
        $deletedPaths = [];

        $this->imageEntityService->expects(self::once())
            ->method('findRetainedOriginalFileNames')
            ->willReturn([$retainedName]);
        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->with(self::STORAGE_PATH)
            ->willReturn([$retainedName, $leftoverName]);
        $this->imageEntityService->expects(self::once())
            ->method('findByOriginalChecksum')
            ->with($checksums[1], 'png')
            ->willReturn([$accepted]);
        $this->processingPolicy->method('isFullyProcessed')->willReturn(true);
        $this->fileSystemAccessService->method('fileExists')->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });

        $this->testee->cleanupOriginals(1);

        self::assertSame([self::STORAGE_PATH . '/' . $leftoverName], $deletedPaths);
    }

    public function testCleanupOriginalSkipsWhileOuterTransactionIsOpen(): void
    {
        $this->imageEntityService->method('isInTransaction')->willReturn(true);
        $this->imageEntityService->expects(self::never())->method('runInTransaction');
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');

        $this->testee->cleanupOriginal('orphan.png', hash('sha256', 'orphan'), 'png');
    }

    public function testCleanupOriginalKeepsOriginalForPendingRow(): void
    {
        $pending = $this->createImage(1, ImageStatus::PENDING);

        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->method('findByOriginalChecksum')->willReturn([$pending]);
        $this->processingPolicy->method('isFullyProcessed')->willReturn(false);
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');

        $this->testee->cleanupOriginal('original.png', 'checksum', 'png');
    }

    public function testCleanupOriginalDeletesCompletedOriginal(): void
    {
        $accepted = $this->createImage(1, ImageStatus::ACCEPTED);
        $fileName = ImagePathLayout::fileName(hash('sha256', 'complete'), 'png');

        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->method('findByOriginalChecksum')->willReturn([$accepted]);
        $this->processingPolicy->method('isFullyProcessed')->willReturn(true);
        $this->fileSystemAccessService->method('fileExists')->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->with(self::STORAGE_PATH . '/' . $fileName);

        $this->testee->cleanupOriginal($fileName, $accepted->getChecksum(), 'png');
    }

    public function testCleanupProcessedOriginalKeepsQueuedRowAndDeletesAfterItIsGone(): void
    {
        $queued = $this->createImage(1, ImageStatus::PENDING, deletedAt: new DateTime('2026-01-01 00:00:00'));
        $accepted = $this->createImage(1, ImageStatus::ACCEPTED);
        $fileName = ImagePathLayout::fileName($accepted->getChecksum(), 'png');

        $this->imageEntityService->expects(self::exactly(2))
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::exactly(2))
            ->method('findByOriginalChecksum')
            ->willReturnOnConsecutiveCalls([$queued], [$accepted]);
        $this->processingPolicy->method('isFullyProcessed')
            ->willReturnCallback(static fn(ImageEntity $entity): bool => $entity->getStatus() === ImageStatus::ACCEPTED);
        $this->fileSystemAccessService->method('fileExists')->willReturn(true);
        $this->fileSystemAccessService->expects(self::once())
            ->method('deleteFile')
            ->with(self::STORAGE_PATH . '/' . $fileName);

        $this->testee->cleanupProcessedOriginal($fileName, $accepted->getChecksum(), 'png');
        $this->testee->cleanupProcessedOriginal($fileName, $accepted->getChecksum(), 'png');
    }

    private function createImage(
        int $id,
        ImageStatus $status,
        ?DateTime $deletedAt = null,
    ): ImageEntity {
        return new ImageEntity(
            id: $id,
            userId: 1,
            uploadDate: new DateTime('2026-01-01 00:00:00'),
            status: $status,
            checksum: hash('sha256', 'complete'),
            originalExtension: 'png',
            thumbFilename: $status === ImageStatus::ACCEPTED ? 'thumb.avif' : null,
            sampleFilename: $status === ImageStatus::ACCEPTED ? 'sample.webp' : null,
            downloadFilename: $status === ImageStatus::ACCEPTED ? 'download.webp' : null,
            width: $status === ImageStatus::ACCEPTED ? 10 : null,
            height: $status === ImageStatus::ACCEPTED ? 10 : null,
            format: $status === ImageStatus::ACCEPTED ? 'webp' : null,
            fileSize: $status === ImageStatus::ACCEPTED ? 100 : null,
            deletedAt: $deletedAt,
        );
    }
}
