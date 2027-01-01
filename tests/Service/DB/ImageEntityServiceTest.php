<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use InvalidArgumentException;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\MetaTag;
use SmolCms\Data\Constant\MetaTagComparison;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImageProcessingPolicy;
use SmolCms\Service\Image\ImageTagFilter;
use SmolCms\Service\Image\MetaTagCondition;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class ImageEntityServiceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use UserFixtureTrait;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUploader('default');
    }

    private function createUploader(string $suffix): int
    {
        return IdTestUtils::requireId($this->createUserFixture(
            'image-entity-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Image Entity ' . ucfirst($suffix),
        )->getId());
    }

    private function makeEntity(
        ImageStatus $status = ImageStatus::PENDING,
        ?string $checksum = null,
        ?DateTime $uploadDate = null,
        int $userId = 1,
        ?string $thumbFilename = null,
        ?DateTime $deletedAt = null,
        string $originalExtension = 'png',
        ?ImageRating $rating = null,
    ): ImageEntity
    {
        return new ImageEntity(
            id: null,
            userId: $userId,
            uploadDate: $uploadDate ?? new DateTime(),
            status: $status,
            checksum: $checksum ?? hash('sha256', uniqid('image-entity-test', true)),
            originalExtension: $originalExtension,
            thumbFilename: $thumbFilename,
            sampleFilename: null,
            downloadFilename: null,
            width: 100,
            height: 50,
            format: 'png',
            fileSize: 1234,
            deletedAt: $deletedAt,
            rating: $rating,
        );
    }

    public function testSaveAsNew_andFindOneById_roundTripsAllFields(): void
    {
        $uploadDate = new DateTime('2026-01-02 03:04:05');
        $entity = $this->makeEntity(uploadDate: $uploadDate);

        $this->imageEntityService->saveAsNew($entity);

        self::assertNotNull($entity->getId());
        $reloaded = $this->imageEntityService->findOneById($entity->getId());

        self::assertNotNull($reloaded);
        self::assertSame($entity->getId(), $reloaded->getId());
        self::assertSame(1, $reloaded->getUserId());
        self::assertSame('2026-01-02 03:04:05', $reloaded->getUploadDate()->format('Y-m-d H:i:s'));
        self::assertSame(ImageStatus::PENDING, $reloaded->getStatus());
        self::assertSame($entity->getChecksum(), $reloaded->getChecksum());
        self::assertSame('png', $reloaded->getOriginalExtension());
        self::assertNull($reloaded->getThumbFilename());
        self::assertNull($reloaded->getSampleFilename());
        self::assertNull($reloaded->getDownloadFilename());
        self::assertSame(100, $reloaded->getWidth());
        self::assertSame(50, $reloaded->getHeight());
        self::assertSame('png', $reloaded->getFormat());
        self::assertSame(1234, $reloaded->getFileSize());
        self::assertNull($reloaded->getRating());
    }

    public function testRatingRoundTripsAndDefaultsToNull(): void
    {
        $unrated = $this->makeEntity();
        $this->imageEntityService->saveAsNew($unrated);
        $reloadedUnrated = $this->imageEntityService->findOneById($unrated->getId());
        self::assertNotNull($reloadedUnrated);
        self::assertNull($reloadedUnrated->getRating());

        $rated = $this->makeEntity(rating: ImageRating::QUESTIONABLE);
        $this->imageEntityService->saveAsNew($rated);
        $reloadedRated = $this->imageEntityService->findOneById($rated->getId());
        self::assertNotNull($reloadedRated);
        self::assertSame(ImageRating::QUESTIONABLE, $reloadedRated->getRating());

        $rated->setRating(ImageRating::HARDCORE);
        $this->imageEntityService->update($rated);
        $updated = $this->imageEntityService->findOneById($rated->getId());
        self::assertNotNull($updated);
        self::assertSame(ImageRating::HARDCORE, $updated->getRating());

        $rated->setRating(null);
        $this->imageEntityService->update($rated);
        $cleared = $this->imageEntityService->findOneById($rated->getId());
        self::assertNotNull($cleared);
        self::assertNull($cleared->getRating());
    }

    public function testProcessingRetryFieldsRoundTrip(): void
    {
        $entity = $this->makeEntity();
        $entity->setProcessingAttempts(2);
        $entity->setProcessingNextAttemptAt(new DateTime('2026-01-02 03:04:05'));
        $entity->setProcessingQuarantinedAt(new DateTime('2026-01-03 04:05:06'));
        $this->imageEntityService->saveAsNew($entity);

        $reloaded = $this->imageEntityService->findOneById($entity->getId());

        self::assertNotNull($reloaded);
        self::assertSame(2, $reloaded->getProcessingAttempts());
        self::assertSame('2026-01-02 03:04:05', $reloaded->getProcessingNextAttemptAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-03 04:05:06', $reloaded->getProcessingQuarantinedAt()?->format('Y-m-d H:i:s'));
    }

    public function testEnumMapping_imageStatusIsPersistedAndHydrated(): void
    {
        $entity = $this->makeEntity(status: ImageStatus::PENDING_REVIEW);

        $this->imageEntityService->saveAsNew($entity);
        $reloaded = $this->imageEntityService->findOneById($entity->getId());

        self::assertNotNull($reloaded);
        self::assertSame(ImageStatus::PENDING_REVIEW, $reloaded->getStatus());
    }

    public function testSaveOrUpdate_updatesExistingRow(): void
    {
        $entity = $this->makeEntity();
        $this->imageEntityService->saveAsNew($entity);

        $entity->setStatus(ImageStatus::ACCEPTED);
        $entity->setThumbFilename($entity->getChecksum() . '.avif');
        $this->imageEntityService->saveOrUpdate($entity);

        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);
        self::assertSame(ImageStatus::ACCEPTED, $reloaded->getStatus());
        self::assertSame($entity->getChecksum() . '.avif', $reloaded->getThumbFilename());
    }

    public function testFindByStatus_ordersByUploadDateAscending(): void
    {
        $status = ImageStatus::REJECTED;
        $late = $this->makeEntity(status: $status, uploadDate: new DateTime('2026-03-01 12:00:00'));
        $early = $this->makeEntity(status: $status, uploadDate: new DateTime('2026-01-01 12:00:00'));
        $middle = $this->makeEntity(status: $status, uploadDate: new DateTime('2026-02-01 12:00:00'));
        // Different status, must not be returned by findByStatus below
        $otherStatus = $this->makeEntity(status: ImageStatus::ACCEPTED, uploadDate: new DateTime('2026-01-15 12:00:00'));
        foreach ([$late, $early, $middle, $otherStatus] as $entity) {
            $this->imageEntityService->saveAsNew($entity);
        }

        $result = $this->imageEntityService->findByStatus($status);

        self::assertSame([$early->getId(), $middle->getId(), $late->getId()], array_map(
            static fn(ImageEntity $entity) => $entity->getId(),
            $result
        ));
    }

    public function testFindByStatus_appliesLimit(): void
    {
        $status = ImageStatus::PENDING_REVIEW;
        $first = $this->makeEntity(status: $status, uploadDate: new DateTime('2026-01-01 00:00:00'));
        $second = $this->makeEntity(status: $status, uploadDate: new DateTime('2026-01-02 00:00:00'));
        foreach ([$second, $first] as $entity) {
            $this->imageEntityService->saveAsNew($entity);
        }

        $result = $this->imageEntityService->findByStatus($status, 1);

        self::assertSame([$first->getId()], array_map(
            static fn(ImageEntity $entity) => $entity->getId(),
            $result
        ));
    }

    public function testFindProcessableImagesReturnsPendingAndPartialRowsOldestFirstAndAppliesLimit(): void
    {
        $pending = $this->makeEntity(
            status: ImageStatus::PENDING,
            uploadDate: new DateTime('2026-01-03 00:00:00'),
        );
        $partial = $this->makeEntity(
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-01-01 00:00:00'),
            thumbFilename: 'partial.avif',
        );
        $complete = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-02 00:00:00'),
            thumbFilename: 'complete.avif',
        );
        $complete->setSampleFilename('complete.webp');
        $complete->setDownloadFilename('complete.webp');
        $deleted = $this->makeEntity(
            status: ImageStatus::PENDING,
            uploadDate: new DateTime('2025-12-01 00:00:00'),
            deletedAt: new DateTime('2025-12-02 00:00:00'),
        );
        foreach ([$pending, $partial, $complete, $deleted] as $entity) {
            $this->imageEntityService->saveAsNew($entity);
        }

        $result = $this->imageEntityService->findProcessableImages(10);

        self::assertSame(
            [$partial->getId(), $pending->getId()],
            array_map(static fn(ImageEntity $entity): ?int => $entity->getId(), $result),
        );
        self::assertSame(
            [$partial->getId()],
            array_map(
                static fn(ImageEntity $entity): ?int => $entity->getId(),
                $this->imageEntityService->findProcessableImages(1),
            ),
        );
        self::assertSame([], $this->imageEntityService->findProcessableImages(0));
    }

    public function testFindProcessableImagesExcludesBackoffAndQuarantinedRows(): void
    {
        $eligible = $this->makeEntity(uploadDate: new DateTime('2026-01-01 00:00:00'));
        $backoff = $this->makeEntity(uploadDate: new DateTime('2026-01-02 00:00:00'));
        $backoff->setProcessingAttempts(1);
        $backoff->setProcessingNextAttemptAt(new DateTime('+1 hour'));
        $quarantined = $this->makeEntity(uploadDate: new DateTime('2026-01-03 00:00:00'));
        $quarantined->setProcessingQuarantinedAt(new DateTime());
        $exhausted = $this->makeEntity(uploadDate: new DateTime('2026-01-04 00:00:00'));
        $exhausted->setProcessingAttempts(ImageProcessingPolicy::MAX_PROCESSING_ATTEMPTS);
        foreach ([$eligible, $backoff, $quarantined, $exhausted] as $entity) {
            $this->imageEntityService->saveAsNew($entity);
        }

        $result = $this->imageEntityService->findProcessableImages(10);

        self::assertSame(
            [$eligible->getId()],
            array_map(static fn(ImageEntity $entity): ?int => $entity->getId(), $result),
        );
    }

    public function testFindAllBySampleAndDownloadFilenameReturnsEveryReferenceOrderedById(): void
    {
        $sharedSample = hash('sha256', 'shared-sample-' . bin2hex(random_bytes(8))) . '.webp';
        $sharedDownload = hash('sha256', 'shared-download-' . bin2hex(random_bytes(8))) . '.jpeg';
        $first = $this->makeEntity(status: ImageStatus::ACCEPTED, uploadDate: new DateTime('2026-03-03 00:00:00'));
        $first->setSampleFilename($sharedSample);
        $first->setDownloadFilename($sharedDownload);
        $second = $this->makeEntity(status: ImageStatus::PENDING_REVIEW, uploadDate: new DateTime('2026-01-01 00:00:00'));
        $second->setSampleFilename($sharedSample);
        $second->setDownloadFilename($sharedDownload);
        $third = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-02-02 00:00:00'),
            deletedAt: new DateTime('2026-02-03 00:00:00'),
        );
        $third->setSampleFilename($sharedSample);
        $third->setDownloadFilename($sharedDownload);
        $unrelated = $this->makeEntity();
        $unrelated->setSampleFilename(hash('sha256', 'other-sample') . '.webp');
        $unrelated->setDownloadFilename(hash('sha256', 'other-download') . '.jpeg');
        foreach ([$second, $third, $unrelated, $first] as $entity) {
            $this->imageEntityService->saveAsNew($entity);
        }

        $expectedIds = [$second->getId(), $third->getId(), $first->getId()];
        self::assertSame(
            $expectedIds,
            array_map(
                static fn(ImageEntity $entity): ?int => $entity->getId(),
                $this->imageEntityService->findAllBySampleFilename($sharedSample),
            ),
        );
        self::assertSame(
            $expectedIds,
            array_map(
                static fn(ImageEntity $entity): ?int => $entity->getId(),
                $this->imageEntityService->findAllByDownloadFilename($sharedDownload),
            ),
        );
        self::assertSame([], $this->imageEntityService->findAllBySampleFilename('unknown.webp'));
        self::assertSame([], $this->imageEntityService->findAllByDownloadFilename('unknown.jpeg'));
    }

    public function testFindReferencedVariantFileNamesReturnsReferencedNamesPerVariantIncludingQueuedRows(): void
    {
        $sharedThumb = hash('sha256', 'referenced-thumb') . '.avif';
        $sample = hash('sha256', 'referenced-sample') . '.webp';
        $queuedDownload = hash('sha256', 'queued-download') . '.webp';
        $first = $this->makeEntity(status: ImageStatus::ACCEPTED, thumbFilename: $sharedThumb);
        $second = $this->makeEntity(
            status: ImageStatus::PENDING_REVIEW,
            thumbFilename: $sharedThumb,
            deletedAt: new DateTime('2026-01-02 00:00:00'),
        );
        $second->setSampleFilename($sample);
        $second->setDownloadFilename($queuedDownload);
        $noVariants = $this->makeEntity(status: ImageStatus::PENDING);
        foreach ([$first, $second, $noVariants] as $entity) {
            $this->imageEntityService->saveAsNew($entity);
        }

        self::assertSame([$sharedThumb], $this->imageEntityService->findReferencedVariantFileNames(ImageFileVariant::THUMB));
        self::assertSame([$sample], $this->imageEntityService->findReferencedVariantFileNames(ImageFileVariant::SAMPLE));
        self::assertSame(
            [$queuedDownload],
            $this->imageEntityService->findReferencedVariantFileNames(ImageFileVariant::DOWNLOAD),
        );
    }

    public function testFindByOriginalChecksumReturnsAllRowsForChecksumAndExtension(): void
    {
        $checksum = hash('sha256', 'shared-original');
        $first = $this->makeEntity(checksum: $checksum);
        $second = $this->makeEntity(checksum: $checksum);
        $otherExtension = $this->makeEntity(checksum: $checksum, originalExtension: 'jpeg');
        foreach ([$first, $second, $otherExtension] as $entity) {
            $this->imageEntityService->saveAsNew($entity);
        }

        $matching = $this->imageEntityService->findByOriginalChecksum($checksum, 'png');

        self::assertEqualsCanonicalizing(
            [$first->getId(), $second->getId()],
            array_map(static fn(ImageEntity $entity) => $entity->getId(), $matching),
        );
        self::assertSame([], $this->imageEntityService->findByOriginalChecksum($checksum, 'avif'));
    }

    public function testFindRetainedOriginalFileNamesReturnsOnlyQueuedPendingOrPartialOriginals(): void
    {
        $pendingChecksum = hash('sha256', 'retained-pending');
        $pending = $this->makeEntity(status: ImageStatus::PENDING, checksum: $pendingChecksum, originalExtension: 'png');
        $duplicatePending = $this->makeEntity(
            status: ImageStatus::PENDING,
            checksum: $pendingChecksum,
            originalExtension: 'png',
        );
        $partial = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            checksum: hash('sha256', 'retained-partial'),
            originalExtension: 'jpeg',
            thumbFilename: 'partial.avif',
        );
        $queued = $this->makeEntity(
            status: ImageStatus::PENDING,
            checksum: hash('sha256', 'retained-queued'),
            originalExtension: 'jpeg',
            deletedAt: new DateTime('2026-01-02 00:00:00'),
        );
        $complete = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            checksum: hash('sha256', 'complete'),
            originalExtension: 'webp',
            thumbFilename: 'complete.avif',
        );
        $complete->setSampleFilename('complete-sample.webp');
        $complete->setDownloadFilename('complete-download.webp');
        foreach ([$pending, $duplicatePending, $partial, $queued, $complete] as $entity) {
            $this->imageEntityService->saveAsNew($entity);
        }

        $retainedFileNames = $this->imageEntityService->findRetainedOriginalFileNames();

        self::assertEqualsCanonicalizing(
            [
                $pendingChecksum . '.png',
                $partial->getChecksum() . '.jpeg',
                $queued->getChecksum() . '.jpeg',
            ],
            $retainedFileNames,
        );
    }

    public function testFindOneByChecksumMatchesContentRegardlessOfExtension(): void
    {
        $checksum = hash('sha256', 'find-one-by-checksum-' . bin2hex(random_bytes(8)));
        $entity = $this->makeEntity(checksum: $checksum, originalExtension: 'jpeg');
        $this->imageEntityService->saveAsNew($entity);

        $found = $this->imageEntityService->findOneByChecksum($checksum);

        self::assertNotNull($found);
        self::assertSame($entity->getId(), $found->getId());
        self::assertNull($this->imageEntityService->findOneByChecksum(hash('sha256', 'unknown')));
    }

    public function testFindExistingChecksumsReturnsOnlyStoredChecksumsForOneBatch(): void
    {
        $storedChecksum = hash('sha256', 'stored-batch-checksum-' . bin2hex(random_bytes(8)));
        $otherChecksum = hash('sha256', 'other-batch-checksum-' . bin2hex(random_bytes(8)));
        $unknownChecksum = hash('sha256', 'unknown-batch-checksum-' . bin2hex(random_bytes(8)));
        $this->imageEntityService->saveAsNew($this->makeEntity(checksum: $storedChecksum));
        $this->imageEntityService->saveAsNew($this->makeEntity(checksum: $otherChecksum));

        self::assertEqualsCanonicalizing(
            [$storedChecksum, $otherChecksum],
            $this->imageEntityService->findExistingChecksums([
                $storedChecksum,
                $unknownChecksum,
                $otherChecksum,
                $storedChecksum,
            ]),
        );
        self::assertSame([], $this->imageEntityService->findExistingChecksums([]));
    }

    public function testVisibleImagePageAndCountMatchViewerStatusFilterAndPagination(): void
    {
        $viewerId = $this->createUploader('viewer');
        $otherUserId = $this->createUploader('other');
        $markerTag = 'visible-page-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($markerTag);
        $olderAccepted = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-01 10:00:00'),
            userId: $otherUserId,
            rating: ImageRating::SAFE,
        );
        $ownPending = $this->makeEntity(
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-01-01 12:00:00'),
            userId: $viewerId,
        );
        $otherPending = $this->makeEntity(
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-01-01 13:00:00'),
            userId: $otherUserId,
        );
        $unprocessed = $this->makeEntity(
            status: ImageStatus::PENDING,
            uploadDate: new DateTime('2026-01-01 14:00:00'),
            userId: $viewerId,
        );
        $rejected = $this->makeEntity(
            status: ImageStatus::REJECTED,
            uploadDate: new DateTime('2026-01-01 15:00:00'),
            userId: $otherUserId,
        );
        foreach ([$olderAccepted, $ownPending, $otherPending, $unprocessed, $rejected] as $image) {
            $this->imageEntityService->saveAsNew($image);
            $this->tagAssociationService->attachTagToImage($image->getId(), $markerTag);
        }

        self::assertSame(1, $this->imageEntityService->countVisible([$markerTag]));
        self::assertSame(
            [$olderAccepted->getId()],
            array_map(
                static fn(ImageEntity $image) => $image->getId(),
                $this->imageEntityService->findVisiblePage(10, 0, [$markerTag]),
            ),
        );

        self::assertSame(2, $this->imageEntityService->countVisible([$markerTag], $viewerId));
        self::assertSame(
            [$ownPending->getId(), $olderAccepted->getId()],
            array_map(
                static fn(ImageEntity $image) => $image->getId(),
                $this->imageEntityService->findVisiblePage(10, 0, [$markerTag], $viewerId),
            ),
        );

        self::assertSame(3, $this->imageEntityService->countVisible([$markerTag], $viewerId, true));
        self::assertSame(
            [$otherPending->getId(), $ownPending->getId()],
            array_map(
                static fn(ImageEntity $image) => $image->getId(),
                $this->imageEntityService->findVisiblePage(2, 0, [$markerTag], $viewerId, true),
            ),
        );
        self::assertSame(
            [$olderAccepted->getId()],
            array_map(
                static fn(ImageEntity $image) => $image->getId(),
                $this->imageEntityService->findVisiblePage(2, 2, [$markerTag], $viewerId, true),
            ),
        );
    }

    public function testFindRecentByUserFiltersStatusThumbnailAndUserOrdersNewestFirstAndAppliesLimit(): void
    {
        $userId = $this->createUploader('recent');
        $otherUserId = $this->createUploader('recent-other');
        $olderAccepted = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-01 12:00:00'),
            userId: $userId,
            thumbFilename: 'older.avif',
        );
        $sameDateAccepted = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-02 12:00:00'),
            userId: $userId,
            thumbFilename: 'same-date-accepted.avif',
        );
        $sameDatePendingReview = $this->makeEntity(
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-01-02 12:00:00'),
            userId: $userId,
            thumbFilename: 'same-date-pending-review.avif',
        );
        $newestAccepted = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-03 12:00:00'),
            userId: $userId,
            thumbFilename: 'newest.avif',
        );
        $otherUserImage = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-04 12:00:00'),
            userId: $otherUserId,
            thumbFilename: 'other-user.avif',
        );
        $pendingWithThumb = $this->makeEntity(
            status: ImageStatus::PENDING,
            uploadDate: new DateTime('2026-01-05 12:00:00'),
            userId: $userId,
            thumbFilename: 'pending.avif',
        );
        $pendingReviewWithoutThumb = $this->makeEntity(
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-01-06 12:00:00'),
            userId: $userId,
        );
        $rejected = $this->makeEntity(
            status: ImageStatus::REJECTED,
            uploadDate: new DateTime('2026-01-07 12:00:00'),
            userId: $userId,
            thumbFilename: 'rejected.avif',
        );
        foreach ([
            $olderAccepted,
            $sameDateAccepted,
            $sameDatePendingReview,
            $newestAccepted,
            $otherUserImage,
            $pendingWithThumb,
            $pendingReviewWithoutThumb,
            $rejected,
        ] as $image) {
            $this->imageEntityService->saveAsNew($image);
        }

        $result = $this->imageEntityService->findRecentByUser(
            $userId,
            3,
            [ImageStatus::PENDING_REVIEW, ImageStatus::ACCEPTED],
        );

        self::assertSame(
            [$newestAccepted->getId(), $sameDatePendingReview->getId(), $sameDateAccepted->getId()],
            array_map(static fn(ImageEntity $image) => $image->getId(), $result),
        );
        self::assertSame([], $this->imageEntityService->findRecentByUser(
            $userId,
            10,
            [],
        ));
        self::assertSame([], $this->imageEntityService->findRecentByUser(
            $userId,
            0,
            [ImageStatus::ACCEPTED],
        ));
    }

    public function testDeletedAtRoundTripsAndFindByStatusExcludesQueuedImagesByDefault(): void
    {
        $deletedAt = new DateTime('2026-02-03 04:05:06');
        $queued = $this->makeEntity(status: ImageStatus::ACCEPTED, deletedAt: $deletedAt);
        $active = $this->makeEntity(status: ImageStatus::ACCEPTED);
        $this->imageEntityService->saveAsNew($queued);
        $this->imageEntityService->saveAsNew($active);

        $reloaded = $this->imageEntityService->findOneById($queued->getId());
        self::assertNotNull($reloaded);
        self::assertSame('2026-02-03 04:05:06', $reloaded->getDeletedAt()?->format('Y-m-d H:i:s'));

        $visibleIds = array_map(
            static fn(ImageEntity $image) => $image->getId(),
            $this->imageEntityService->findByStatus(ImageStatus::ACCEPTED),
        );
        self::assertContains($active->getId(), $visibleIds);
        self::assertNotContains($queued->getId(), $visibleIds);

        $allIds = array_map(
            static fn(ImageEntity $image) => $image->getId(),
            $this->imageEntityService->findByStatus(ImageStatus::ACCEPTED, includeDeleted: true),
        );
        self::assertContains($queued->getId(), $allIds);
        self::assertContains($active->getId(), $allIds);
    }

    public function testDeletionQueueOrdersQueuedImagesByDeletionDateNewestFirst(): void
    {
        $older = $this->makeEntity(status: ImageStatus::ACCEPTED, deletedAt: new DateTime('2026-01-01 10:00:00'));
        $newer = $this->makeEntity(status: ImageStatus::PENDING_REVIEW, deletedAt: new DateTime('2026-02-01 10:00:00'));
        $active = $this->makeEntity(status: ImageStatus::ACCEPTED);
        foreach ([$older, $newer, $active] as $image) {
            $this->imageEntityService->saveAsNew($image);
        }

        $queuedIds = array_map(
            static fn(ImageEntity $image) => $image->getId(),
            $this->imageEntityService->findDeletionQueue(200),
        );
        self::assertSame(
            [$newer->getId(), $older->getId()],
            $queuedIds
                |> array_filter(?, static fn(?int $id): bool => in_array($id, [$older->getId(), $newer->getId()], true))
                |> array_values(...),
        );
        self::assertNotContains($active->getId(), $queuedIds);
    }

    public function testVisibleAcceptedAndRecentQueriesExcludeQueuedImages(): void
    {
        $viewerId = $this->createUploader('queued-viewer');
        $markerTag = 'queued-images-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($markerTag);
        $active = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-01 10:00:00'),
            userId: $viewerId,
            thumbFilename: 'active-thumb.avif',
            rating: ImageRating::SAFE,
        );
        $queued = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-02 10:00:00'),
            userId: $viewerId,
            thumbFilename: 'queued-thumb.avif',
            deletedAt: new DateTime('2026-01-03 10:00:00'),
        );
        $ownQueuedPendingReview = $this->makeEntity(
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-01-04 10:00:00'),
            userId: $viewerId,
            thumbFilename: 'queued-pending-thumb.avif',
            deletedAt: new DateTime('2026-01-05 10:00:00'),
        );
        foreach ([$active, $queued, $ownQueuedPendingReview] as $image) {
            $this->imageEntityService->saveAsNew($image);
            $this->tagAssociationService->attachTagToImage($image->getId(), $markerTag);
        }
        $this->tagAssociationService->attachTagToImage($queued->getId(), 'tagme');
        $this->tagAssociationService->attachTagToImage($ownQueuedPendingReview->getId(), 'tagme');

        self::assertSame(1, $this->imageEntityService->countVisible([$markerTag]));
        self::assertSame(
            [$active->getId()],
            array_map(
                static fn(ImageEntity $image) => $image->getId(),
                $this->imageEntityService->findVisiblePage(10, 0, [$markerTag], $viewerId, true),
            ),
        );
        self::assertSame(1, $this->imageEntityService->countAccepted([$markerTag]));
        self::assertSame(
            [$active->getId()],
            array_map(
                static fn(ImageEntity $image) => $image->getId(),
                $this->imageEntityService->findAcceptedPage(10, 0, [$markerTag]),
            ),
        );
        self::assertSame(
            [$active->getId()],
            array_map(
                static fn(ImageEntity $image) => $image->getId(),
                $this->imageEntityService->findRecentByUser(
                    $viewerId,
                    10,
                    [ImageStatus::PENDING_REVIEW, ImageStatus::ACCEPTED],
                ),
            ),
        );
        self::assertNull($this->imageEntityService->findRandomTagmeImage());
    }

    public function testAccessibleNeighborIdsSkipQueuedImagesForEveryViewer(): void
    {
        $first = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-02-01 10:00:00'),
            rating: ImageRating::SAFE,
        );
        $queued = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-02-01 11:00:00'),
            deletedAt: new DateTime('2026-02-02 10:00:00'),
            rating: ImageRating::SAFE,
        );
        $last = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-02-01 12:00:00'),
            rating: ImageRating::SAFE,
        );
        foreach ([$first, $queued, $last] as $image) {
            $this->imageEntityService->saveAsNew($image);
        }

        self::assertSame(
            $last->getId(),
            $this->imageEntityService->findNextAccessibleId($first->getId(), null, true),
        );
        self::assertSame(
            $first->getId(),
            $this->imageEntityService->findPreviousAccessibleId($last->getId(), null, true),
        );
    }

    public function testAccessibleNeighborIds_followIdOrderSkipInvisibleImagesAndRespectBoundaries(): void
    {
        $viewerId = $this->createUploader('neighbor-viewer');
        $otherUserId = $this->createUploader('neighbor-other');
        $acceptedFirst = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-02-01 10:00:00'),
            userId: $otherUserId,
            rating: ImageRating::SAFE,
        );
        $foreignPendingReview = $this->makeEntity(status: ImageStatus::PENDING_REVIEW, uploadDate: new DateTime('2026-02-01 11:00:00'), userId: $otherUserId);
        $acceptedSecond = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-02-01 12:00:00'),
            userId: $otherUserId,
            rating: ImageRating::QUESTIONABLE,
        );
        $ownUnprocessed = $this->makeEntity(status: ImageStatus::PENDING, uploadDate: new DateTime('2026-02-01 13:00:00'), userId: $viewerId);
        $ownRejected = $this->makeEntity(status: ImageStatus::REJECTED, uploadDate: new DateTime('2026-02-01 14:00:00'), userId: $viewerId);
        $ownPendingReview = $this->makeEntity(status: ImageStatus::PENDING_REVIEW, uploadDate: new DateTime('2026-02-01 15:00:00'), userId: $viewerId);
        $acceptedLast = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-02-01 16:00:00'),
            userId: $otherUserId,
            rating: ImageRating::SAFE,
        );
        foreach ([$acceptedFirst, $foreignPendingReview, $acceptedSecond, $ownUnprocessed, $ownRejected, $ownPendingReview, $acceptedLast] as $image) {
            $this->imageEntityService->saveAsNew($image);
        }

        // Anonymous viewer: accepted images only, ordered by id in both directions.
        self::assertSame($acceptedSecond->getId(), $this->imageEntityService->findNextAccessibleId($acceptedFirst->getId(), null, false));
        self::assertSame($acceptedLast->getId(), $this->imageEntityService->findNextAccessibleId($acceptedSecond->getId(), null, false));
        self::assertSame($acceptedFirst->getId(), $this->imageEntityService->findPreviousAccessibleId($acceptedSecond->getId(), null, false));
        self::assertNull($this->imageEntityService->findNextAccessibleId(PHP_INT_MAX, null, false));
        self::assertNull($this->imageEntityService->findPreviousAccessibleId(0, null, false));

        // Regular viewer: own pending-review uploads are visible, everything else is skipped.
        self::assertSame($acceptedSecond->getId(), $this->imageEntityService->findNextAccessibleId($acceptedFirst->getId(), $viewerId, false));
        self::assertSame($ownPendingReview->getId(), $this->imageEntityService->findNextAccessibleId($acceptedSecond->getId(), $viewerId, false));
        self::assertSame($acceptedLast->getId(), $this->imageEntityService->findNextAccessibleId($ownPendingReview->getId(), $viewerId, false));
        self::assertSame($ownPendingReview->getId(), $this->imageEntityService->findPreviousAccessibleId($acceptedLast->getId(), $viewerId, false));
        self::assertSame($acceptedSecond->getId(), $this->imageEntityService->findPreviousAccessibleId($ownPendingReview->getId(), $viewerId, false));
        self::assertNull($this->imageEntityService->findNextAccessibleId(PHP_INT_MAX, $viewerId, false));

        // Full-access viewer: every image is reachable, including pending and rejected ones.
        self::assertSame($foreignPendingReview->getId(), $this->imageEntityService->findNextAccessibleId($acceptedFirst->getId(), $viewerId, true));
        self::assertSame($ownUnprocessed->getId(), $this->imageEntityService->findNextAccessibleId($acceptedSecond->getId(), $viewerId, true));
        self::assertSame($ownRejected->getId(), $this->imageEntityService->findNextAccessibleId($ownUnprocessed->getId(), $viewerId, true));
        self::assertSame($ownPendingReview->getId(), $this->imageEntityService->findNextAccessibleId($ownRejected->getId(), $viewerId, true));
        self::assertSame($acceptedLast->getId(), $this->imageEntityService->findNextAccessibleId($ownPendingReview->getId(), $viewerId, true));
        self::assertSame($ownPendingReview->getId(), $this->imageEntityService->findPreviousAccessibleId($acceptedLast->getId(), $viewerId, true));
        self::assertSame($acceptedFirst->getId(), $this->imageEntityService->findPreviousAccessibleId($foreignPendingReview->getId(), $viewerId, true));
        self::assertNull($this->imageEntityService->findPreviousAccessibleId(0, $viewerId, true));
    }

    public function testModerationQueueQueriesRespectTheResultCap(): void
    {
        $reviewImages = [];
        foreach (['1999-01-01 10:00:00', '1999-01-02 10:00:00', '1999-01-03 10:00:00'] as $uploadDate) {
            $reviewImages[] = $this->makeEntity(
                status: ImageStatus::PENDING_REVIEW,
                uploadDate: new DateTime($uploadDate),
            );
        }
        $deletionImages = [];
        foreach (['2099-01-01 10:00:00', '2099-01-02 10:00:00', '2099-01-03 10:00:00'] as $deletionDate) {
            $deletionImages[] = $this->makeEntity(
                status: ImageStatus::ACCEPTED,
                deletedAt: new DateTime($deletionDate),
            );
        }
        foreach ([...$reviewImages, ...$deletionImages] as $image) {
            $this->imageEntityService->saveAsNew($image);
        }

        $reviewQueue = $this->imageEntityService->findReviewQueue(2);
        self::assertCount(2, $reviewQueue);
        self::assertSame(
            [$reviewImages[0]->getId(), $reviewImages[1]->getId()],
            array_map(static fn(ImageEntity $image): ?int => $image->getId(), $reviewQueue),
        );

        $deletionQueue = $this->imageEntityService->findDeletionQueue(2);
        self::assertCount(2, $deletionQueue);
        self::assertSame(
            [$deletionImages[2]->getId(), $deletionImages[1]->getId()],
            array_map(static fn(ImageEntity $image): ?int => $image->getId(), $deletionQueue),
        );

        self::assertSame([], $this->imageEntityService->findReviewQueue(0));
        self::assertSame([], $this->imageEntityService->findDeletionQueue(0));
    }

    public function testRatingFilterSupportsExactEqualityForVisiblePagesAndCounts(): void
    {
        $viewerId = $this->createUploader('rating-viewer');
        $safe = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-01 01:00:00'),
            rating: ImageRating::SAFE,
        );
        $questionable = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-01 02:00:00'),
            rating: ImageRating::QUESTIONABLE,
        );
        $nudity = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-01 03:00:00'),
            rating: ImageRating::NUDITY,
        );
        $hardcore = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-01 04:00:00'),
            rating: ImageRating::HARDCORE,
        );
        $unrated = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-01-01 05:00:00'),
            rating: null,
        );
        $ownPendingNudity = $this->makeEntity(
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-01-01 06:00:00'),
            userId: $viewerId,
            rating: ImageRating::NUDITY,
        );
        foreach ([$safe, $questionable, $nudity, $hardcore, $unrated, $ownPendingNudity] as $image) {
            $this->imageEntityService->saveAsNew($image);
        }

        self::assertSame(
            [$questionable->getId()],
            self::imageIds($this->imageEntityService->findAcceptedPage(10, 0, [], ImageRating::QUESTIONABLE)),
        );
        self::assertSame(1, $this->imageEntityService->countAccepted([], ImageRating::QUESTIONABLE));
        self::assertSame(
            [$ownPendingNudity->getId(), $nudity->getId()],
            self::imageIds($this->imageEntityService->findVisiblePage(10, 0, [], $viewerId, false, ImageRating::NUDITY)),
        );
        self::assertSame(2, $this->imageEntityService->countVisible([], $viewerId, false, ImageRating::NUDITY));

        // Anonymous viewers intersect the explicit filter with safe/questionable.
        self::assertSame([], $this->imageEntityService->findVisiblePage(10, 0, [], null, false, ImageRating::NUDITY));
        self::assertSame(0, $this->imageEntityService->countVisible([], null, false, ImageRating::NUDITY));
        self::assertSame(
            [$questionable->getId()],
            self::imageIds($this->imageEntityService->findVisiblePage(10, 0, [], null, false, ImageRating::QUESTIONABLE)),
        );
        self::assertSame(
            [$questionable->getId(), $safe->getId()],
            self::imageIds($this->imageEntityService->findVisiblePage(10, 0, [], null, false)),
        );
        self::assertSame(2, $this->imageEntityService->countVisible([], null, false));
        self::assertSame(6, $this->imageEntityService->countVisible([], $viewerId, false));
    }

    public function testMetaDateFilterAcceptsLeapDayAndRejectsImpossibleDate(): void
    {
        $uploaderId = $this->createUploader('meta-date');
        $leapDay = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2024-02-29 12:00:00'),
            userId: $uploaderId,
        );
        $nextDay = $this->makeEntity(
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2024-03-01 12:00:00'),
            userId: $uploaderId,
        );
        $this->imageEntityService->saveAsNew($leapDay);
        $this->imageEntityService->saveAsNew($nextDay);

        $leapFilter = ImageTagFilter::fromParts([], [], [
            new MetaTagCondition(MetaTag::DATE, MetaTagComparison::EQUALS, false, '2024-02-29'),
        ]);
        self::assertSame(
            [$leapDay->getId()],
            self::imageIds($this->imageEntityService->findAcceptedPage(10, 0, [], null, $leapFilter)),
        );

        $impossibleFilter = ImageTagFilter::fromParts([], [], [
            new MetaTagCondition(MetaTag::DATE, MetaTagComparison::EQUALS, false, '2024-02-30'),
        ]);
        $this->assertThrows(
            InvalidArgumentException::class,
            fn() => $this->imageEntityService->findAcceptedPage(10, 0, [], null, $impossibleFilter),
        );
    }

    /** @param list<ImageEntity> $images @return list<int|null> */
    private static function imageIds(array $images): array
    {
        $ids = [];
        foreach ($images as $image) {
            $ids[] = $image->getId();
        }
        return $ids;
    }
}
