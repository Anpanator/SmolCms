<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Image\ImageProcessingCandidate;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImageProcessingCandidateFinder;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ImageProcessingCandidateFinderTest extends SimpleTestCase
{
    #[Mock(ImageEntityService::class)]
    private ImageEntityService|MockObject $imageEntityService;

    private ImageProcessingCandidateFinder $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testee = new ImageProcessingCandidateFinder($this->imageEntityService);
    }

    public function testFindOriginalCandidatesLooksUpOnlyTheRowsReturnedForTheBatch(): void
    {
        $backlog = [];
        for ($index = 0; $index < 100; $index++) {
            $backlog[] = $this->createPendingImage(
                $index + 1,
                'backlog-' . $index,
                new DateTime('2026-01-01 00:00:00 +' . $index . ' seconds'),
            );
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
                    return $backlog
                        |> array_filter(
                            ?,
                            static fn(ImageEntity $entity): bool => $entity->getChecksum() === $checksum
                                && $entity->getOriginalExtension() === $extension,
                        )
                        |> array_values(...);
                }
            );

        $candidates = $this->testee->findOriginalCandidates(3);

        self::assertCount(3, $candidates);
        self::assertSame(
            array_map(
                static fn(ImageEntity $entity): string => $entity->getChecksum() . '.png',
                $batch,
            ),
            $lookedUpChecksums,
        );
        self::assertNotContains($backlog[3]->getChecksum() . '.png', $lookedUpChecksums);
        self::assertSame(
            array_map(static fn(ImageEntity $entity): string => $entity->getChecksum(), $batch),
            array_map(static fn(ImageProcessingCandidate $candidate): string => $candidate->checksum, $candidates),
        );
    }

    public function testFindOriginalCandidatesGroupsByChecksumAndSortsEntitiesOldestFirst(): void
    {
        $newer = $this->createPendingImage(7, 'same-original', new DateTime('2026-01-02 00:00:00'));
        $older = $this->createPendingImage(6, 'same-original', new DateTime('2026-01-01 00:00:00'));

        $this->imageEntityService->expects(self::once())
            ->method('findProcessableImages')
            ->with(10)
            ->willReturn([$newer, $older]);
        $this->imageEntityService->expects(self::once())
            ->method('findByOriginalChecksum')
            ->with($older->getChecksum(), 'png')
            ->willReturn([$newer, $older]);

        $candidates = $this->testee->findOriginalCandidates(10);

        self::assertCount(1, $candidates);
        self::assertSame($older->getChecksum(), $candidates[0]->checksum);
        self::assertSame(
            [$older->getId(), $newer->getId()],
            array_map(
                static fn(ImageEntity $entity): ?int => $entity->getId(),
                $candidates[0]->entities,
            ),
        );
        self::assertSame($older->getUploadDate(), $candidates[0]->uploadDate);
    }

    public function testFindOriginalCandidatesSkipsUnknownExtensionsAndSortsCandidatesByUploadDate(): void
    {
        $unknown = $this->createPendingImage(1, 'unknown', new DateTime('2026-01-01 00:00:00'), 'gif');
        $later = $this->createPendingImage(2, 'later', new DateTime('2026-01-03 00:00:00'));
        $earlier = $this->createPendingImage(3, 'earlier', new DateTime('2026-01-01 00:00:00'));

        $this->imageEntityService->expects(self::once())
            ->method('findProcessableImages')
            ->willReturn([$unknown, $later, $earlier]);
        $this->imageEntityService->expects(self::exactly(2))
            ->method('findByOriginalChecksum')
            ->willReturnCallback(
                static function (string $checksum, string $extension) use ($later, $earlier): array {
                    self::assertSame('png', $extension);
                    return $checksum === $later->getChecksum() ? [$later] : [$earlier];
                }
            );

        $candidates = $this->testee->findOriginalCandidates(10);

        self::assertSame(
            [$earlier->getChecksum(), $later->getChecksum()],
            array_map(static fn(ImageProcessingCandidate $candidate): string => $candidate->checksum, $candidates),
        );
    }

    private function createPendingImage(
        int $id,
        string $seed,
        ?DateTime $uploadDate = null,
        string $extension = 'png',
    ): ImageEntity {
        return new ImageEntity(
            id: $id,
            userId: 1,
            uploadDate: $uploadDate ?? new DateTime('2026-01-01 00:00:00'),
            status: ImageStatus::PENDING,
            checksum: hash('sha256', $seed),
            originalExtension: $extension,
        );
    }
}
