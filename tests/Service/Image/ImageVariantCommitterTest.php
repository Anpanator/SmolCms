<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use RuntimeException;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Image\GeneratedImageVariants;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\Service\Image\ImageProcessingPolicy;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\ImageVariantCommitter;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageVariantCommitterTest extends SimpleTestCase
{
    private const string STORAGE_PATH = '/private/upload/test-variant-committer';

    #[Mock(ImageEntityService::class)]
    private ImageEntityService|MockObject $imageEntityService;

    #[Mock(ImageProcessingPolicy::class)]
    private ImageProcessingPolicy|MockObject $processingPolicy;

    #[Mock(ImageStorageService::class)]
    private ImageStorageService|MockObject $thumbStorage;

    #[Mock(ImageStorageService::class)]
    private ImageStorageService|MockObject $sampleStorage;

    #[Mock(ImageStorageService::class)]
    private ImageStorageService|MockObject $downloadStorage;

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    #[StubAttribute(LoggingService::class)]
    private LoggingService|Stub $loggingService;

    private ImageVariantCommitter $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $imageFileCleanupService = new ImageFileCleanupService(
            $this->imageEntityService,
            $this->fileSystemAccessService,
            $this->loggingService,
        );
        $this->testee = new ImageVariantCommitter(
            $this->imageEntityService,
            $this->processingPolicy,
            $this->thumbStorage,
            $this->sampleStorage,
            $this->downloadStorage,
            $imageFileCleanupService,
        );
    }

    public function testPersistVariantsReReadsRowsMovesFilesAndAppliesMetadataInOneTransaction(): void
    {
        $entity = $this->createImage(1, ImageStatus::PENDING);
        $variants = $this->createVariants();
        $totalMoves = 0;

        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn($entity);
        $this->imageEntityService->expects(self::once())
            ->method('saveOrUpdate')
            ->with($entity);
        $this->processingPolicy->expects(self::once())
            ->method('resolvePostProcessingStatus')
            ->with($entity)
            ->willReturn(ImageStatus::ACCEPTED);
        $this->thumbStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->with($variants->thumbTemporaryPath, $variants->thumbRelativePath)
            ->willReturnCallback(static function () use (&$totalMoves): string {
                $totalMoves++;
                return self::STORAGE_PATH . '/thumb/final.avif';
            });
        $this->sampleStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->with($variants->sampleTemporaryPath, $variants->sampleRelativePath)
            ->willReturnCallback(static function () use (&$totalMoves): string {
                $totalMoves++;
                return self::STORAGE_PATH . '/sample/final.webp';
            });
        $this->downloadStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->with($variants->downloadTemporaryPath, $variants->downloadRelativePath)
            ->willReturnCallback(static function () use (&$totalMoves): string {
                $totalMoves++;
                return self::STORAGE_PATH . '/download/final.webp';
            });
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('fileExists')
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');

        self::assertSame(1, $this->testee->persistVariants([$entity], $variants));

        self::assertSame(3, $totalMoves);
        self::assertSame(ImageStatus::ACCEPTED, $entity->getStatus());
        self::assertSame($variants->thumbFilename, $entity->getThumbFilename());
        self::assertSame($variants->sampleFilename, $entity->getSampleFilename());
        self::assertSame($variants->downloadFilename, $entity->getDownloadFilename());
        self::assertSame($variants->width, $entity->getWidth());
        self::assertSame($variants->height, $entity->getHeight());
        self::assertSame($variants->format, $entity->getFormat());
        self::assertSame($variants->fileSize, $entity->getFileSize());
    }

    public function testPersistVariantsKeepsNonPendingStatus(): void
    {
        $entity = $this->createImage(1, ImageStatus::ACCEPTED);
        $variants = $this->createVariants();

        $this->imageEntityService->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->method('findOneById')->willReturn($entity);
        $this->imageEntityService->expects(self::once())->method('saveOrUpdate');
        $this->processingPolicy->expects(self::never())->method('resolvePostProcessingStatus');
        $this->thumbStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->willReturn(self::STORAGE_PATH . '/thumb/final.avif');
        $this->sampleStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->willReturn(self::STORAGE_PATH . '/sample/final.webp');
        $this->downloadStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->willReturn(self::STORAGE_PATH . '/download/final.webp');
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('fileExists')
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');

        $this->testee->persistVariants([$entity], $variants);

        self::assertSame(ImageStatus::ACCEPTED, $entity->getStatus());
    }

    public function testPersistVariantsSkipsDeletedRowsAndDeletesUnmovedTemporaryFiles(): void
    {
        $entity = $this->createImage(1, ImageStatus::PENDING, deletedAt: new DateTime('2026-01-02 00:00:00'));
        $variants = $this->createVariants();
        $deletedPaths = [];

        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('findOneById')
            ->with(1)
            ->willReturn($entity);
        $this->imageEntityService->expects(self::never())->method('saveOrUpdate');
        $this->processingPolicy->expects(self::never())->method('resolvePostProcessingStatus');
        $this->thumbStorage->expects(self::never())->method('moveTemporaryFile');
        $this->sampleStorage->expects(self::never())->method('moveTemporaryFile');
        $this->downloadStorage->expects(self::never())->method('moveTemporaryFile');
        $this->fileSystemAccessService->method('fileExists')->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });

        self::assertSame(0, $this->testee->persistVariants([$entity], $variants));

        self::assertSame($variants->getTemporaryPaths(), $deletedPaths);
    }

    public function testPersistVariantsSkipsNullDeletedAndMissingRowsAndSavesOnlyActiveOnes(): void
    {
        $unsaved = $this->createImage(null, ImageStatus::PENDING);
        $deleted = $this->createImage(2, ImageStatus::PENDING, deletedAt: new DateTime('2026-01-02 00:00:00'));
        $missing = $this->createImage(3, ImageStatus::PENDING);
        $active = $this->createImage(4, ImageStatus::PENDING);
        $variants = $this->createVariants();

        $this->imageEntityService->expects(self::once())
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::exactly(3))
            ->method('findOneById')
            ->willReturnCallback(static fn(int $id): ?ImageEntity => match ($id) {
                2 => $deleted,
                3 => null,
                4 => $active,
                default => self::fail('Entities without an id must not be re-read.'),
            });
        $this->imageEntityService->expects(self::once())
            ->method('saveOrUpdate')
            ->with($active);
        $this->processingPolicy->expects(self::once())
            ->method('resolvePostProcessingStatus')
            ->with($active)
            ->willReturn(ImageStatus::ACCEPTED);
        $this->thumbStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->willReturn(self::STORAGE_PATH . '/thumb/final.avif');
        $this->sampleStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->willReturn(self::STORAGE_PATH . '/sample/final.webp');
        $this->downloadStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->willReturn(self::STORAGE_PATH . '/download/final.webp');
        $this->fileSystemAccessService->expects(self::exactly(3))
            ->method('fileExists')
            ->willReturn(false);
        $this->fileSystemAccessService->expects(self::never())->method('deleteFile');

        self::assertSame(1, $this->testee->persistVariants([$unsaved, $deleted, $missing, $active], $variants));

        self::assertSame(ImageStatus::ACCEPTED, $active->getStatus());
        self::assertSame($variants->thumbFilename, $active->getThumbFilename());
        self::assertNull($unsaved->getThumbFilename());
        self::assertNull($deleted->getThumbFilename());
        self::assertNull($missing->getThumbFilename());
    }

    public function testPersistVariantsRollsBackMovedAndTemporaryVariantsWhenALaterMoveFails(): void
    {
        $entity = $this->createImage(1, ImageStatus::PENDING);
        $variants = $this->createVariants();
        $deletedPaths = [];
        $movedThumbPath = self::STORAGE_PATH . '/thumb/final.avif';

        $this->imageEntityService->expects(self::exactly(2))
            ->method('runInTransaction')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->imageEntityService->expects(self::once())
            ->method('findOneById')
            ->willReturn($entity);
        $this->imageEntityService->expects(self::once())
            ->method('isInTransaction')
            ->willReturn(false);
        $this->imageEntityService->expects(self::never())->method('saveOrUpdate');
        $this->processingPolicy->expects(self::never())->method('resolvePostProcessingStatus');
        $this->thumbStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->willReturn($movedThumbPath);
        $this->sampleStorage->expects(self::once())
            ->method('moveTemporaryFile')
            ->willThrowException(new RuntimeException('Simulated sample move failure.'));
        $this->downloadStorage->expects(self::never())->method('moveTemporaryFile');
        $this->fileSystemAccessService->expects(self::exactly(4))
            ->method('fileExists')
            ->willReturn(true);
        $this->fileSystemAccessService->expects(self::exactly(4))
            ->method('deleteFile')
            ->willReturnCallback(static function (string $path) use (&$deletedPaths): void {
                $deletedPaths[] = $path;
            });

        try {
            $this->testee->persistVariants([$entity], $variants);
            self::fail('A move failure must be rethrown after cleanup.');
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated sample move failure.', $exception->getMessage());
        }

        self::assertContains($movedThumbPath, $deletedPaths);
        foreach ($variants->getTemporaryPaths() as $temporaryPath) {
            self::assertContains($temporaryPath, $deletedPaths);
        }
    }

    private function createImage(
        ?int $id,
        ImageStatus $status,
        ?DateTime $deletedAt = null,
    ): ImageEntity {
        return new ImageEntity(
            id: $id,
            userId: 1,
            uploadDate: new DateTime('2026-01-01 00:00:00'),
            status: $status,
            checksum: hash('sha256', 'image'),
            originalExtension: 'png',
            deletedAt: $deletedAt,
        );
    }

    private function createVariants(): GeneratedImageVariants
    {
        $thumbFilename = str_repeat('a', 64) . '.avif';
        $sampleFilename = str_repeat('b', 64) . '.webp';
        $downloadFilename = str_repeat('c', 64) . '.webp';

        return new GeneratedImageVariants(
            thumbFilename: $thumbFilename,
            sampleFilename: $sampleFilename,
            downloadFilename: $downloadFilename,
            thumbRelativePath: 'aa/' . $thumbFilename,
            sampleRelativePath: 'bb/' . $sampleFilename,
            downloadRelativePath: 'cc/' . $downloadFilename,
            thumbTemporaryPath: self::STORAGE_PATH . '/thumb/' . $thumbFilename . '.tmp-token',
            sampleTemporaryPath: self::STORAGE_PATH . '/sample/' . $sampleFilename . '.tmp-token',
            downloadTemporaryPath: self::STORAGE_PATH . '/download/' . $downloadFilename . '.tmp-token',
            width: 24,
            height: 16,
            format: 'webp',
            fileSize: 1234,
        );
    }
}
