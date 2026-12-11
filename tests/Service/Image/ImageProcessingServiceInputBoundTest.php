<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Exception\FileAccessException;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImagePathLayout;
use SmolCms\Service\Image\ImageProcessingService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageProcessingServiceInputBoundTest extends SimpleTestCase
{
    private const string STORAGE_PATH = '/private/upload/test-input-bound';

    #[Mock(ImageEntityService::class)]
    private ImageEntityService|MockObject $imageEntityService;

    #[StubAttribute(UserService::class)]
    private UserService|Stub $userService;

    #[StubAttribute(ImageStorageService::class)]
    private ImageStorageService|Stub $thumbStorage;

    #[StubAttribute(ImageStorageService::class)]
    private ImageStorageService|Stub $sampleStorage;

    #[StubAttribute(ImageStorageService::class)]
    private ImageStorageService|Stub $downloadStorage;

    #[StubAttribute(LoggingService::class)]
    private LoggingService|Stub $loggingService;

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    #[StubAttribute(AuditLogService::class)]
    private AuditLogService|Stub $auditLogService;

    private ImageProcessingService $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testee = new ImageProcessingService(
            $this->imageEntityService,
            $this->userService,
            $this->thumbStorage,
            $this->sampleStorage,
            $this->downloadStorage,
            self::STORAGE_PATH,
            $this->loggingService,
            $this->fileSystemAccessService,
            $this->auditLogService,
        );
    }

    public function testProcessBatchLooksUpOnlyTheRowsReturnedForTheBatch(): void
    {
        $backlog = [];
        for ($index = 0; $index < 100; $index++) {
            $backlog[] = $this->createPendingImage($index + 1, 'backlog-' . $index);
        }
        $batch = array_slice($backlog, 0, 3);
        $lookedUpChecksums = [];

        $this->imageEntityService->expects(self::once())
            ->method('findProcessableImages')
            ->with(3)
            ->willReturn($batch);
        $this->imageEntityService->expects(self::exactly(3))
            ->method('findByOriginalChecksum')
            ->willReturnCallback(
                static function (string $checksum, string $extension) use (&$lookedUpChecksums, $backlog): array {
                    $lookedUpChecksums[] = $checksum . '.' . $extension;
                    return array_values(array_filter(
                        $backlog,
                        static fn(ImageEntity $entity): bool => $entity->getChecksum() === $checksum
                            && $entity->getOriginalExtension() === $extension,
                    ));
                }
            );
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('readFile')
            ->willThrowException(new FileAccessException('Original is missing.'));
        $this->fileSystemAccessService->expects(self::never())->method('listFiles');

        $processed = $this->testee->processBatch(3);

        self::assertSame(0, $processed);
        self::assertSame(
            array_map(
                static fn(ImageEntity $entity): string => $entity->getChecksum() . '.png',
                $batch,
            ),
            $lookedUpChecksums,
        );
        self::assertNotContains($backlog[3]->getChecksum() . '.png', $lookedUpChecksums);
    }

    public function testProcessBatchCleansAtMostOneBatchOfOrphanedOriginals(): void
    {
        $fileNames = [];
        for ($index = 0; $index < 5; $index++) {
            $fileNames[] = ImagePathLayout::fileName(hash('sha256', 'orphan-' . $index), 'png');
        }
        $deletedPaths = [];

        $this->imageEntityService->expects(self::once())
            ->method('findProcessableImages')
            ->with(2)
            ->willReturn([]);
        $this->imageEntityService->expects(self::exactly(2))
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->fileSystemAccessService->expects(self::once())
            ->method('listFiles')
            ->with(self::STORAGE_PATH)
            ->willReturn($fileNames);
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

        $processed = $this->testee->processBatch(2);

        self::assertSame(0, $processed);
        self::assertSame(
            [
                self::STORAGE_PATH . '/' . $fileNames[0],
                self::STORAGE_PATH . '/' . $fileNames[1],
            ],
            $deletedPaths,
        );
    }

    private function createPendingImage(int $id, string $seed): ImageEntity
    {
        return new ImageEntity(
            id: $id,
            userId: 1,
            uploadDate: new DateTime('2026-01-01 00:00:00'),
            status: ImageStatus::PENDING,
            checksum: hash('sha256', $seed),
            originalExtension: 'png',
        );
    }
}
