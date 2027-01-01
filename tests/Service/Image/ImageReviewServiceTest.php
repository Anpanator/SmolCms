<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Image\ImagePathLayout;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Image\ImageReviewService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\TestLogFiles;
use SmolCms\TestUtils\UserFixtureTrait;

class ImageReviewServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private ImageReviewService $imageReviewService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private ImageQueryService $imageQueryService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        ImageTestUtils::cleanImageDirs();
        $this->createUserFixture('image-review-default-' . bin2hex(random_bytes(4)), 'Review Default Uploader');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ImageTestUtils::cleanImageDirs();
    }

    public function testReviewQueueMapsPendingReviewImagesAndUploader(): void
    {
        $user = $this->createUserFixture('image-review-queue-' . bin2hex(random_bytes(4)), 'Review Queue Uploader');
        $thumbFilename = ImageTestUtils::storedFileName('review-thumb', 'avif');
        $sampleFilename = ImageTestUtils::storedFileName('review-sample');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-10-05 06:07:08'),
            thumbFilename: $thumbFilename,
            sampleFilename: $sampleFilename,
        );
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);

        $matchingQueueEntry = $this->imageReviewService->getReviewQueue()
            |> array_filter(?, static fn(array $entry): bool => $entry['id'] === $image->getId())
            |> array_values(...);

        self::assertCount(1, $matchingQueueEntry);
        self::assertSame(
            [
                'id' => $image->getId(),
                'thumbSrc' => $this->imageQueryService->getThumbSrc($image),
                'sampleSrc' => $this->imageQueryService->getSampleSrc($image),
                'uploadDate' => '2026-10-05 06:07:08',
                'uploaderId' => $user->getId(),
                'uploader' => 'Review Queue Uploader',
            ],
            $matchingQueueEntry[0],
        );
    }

    public function testDeletionQueueMapsQueuedImagesAndExcludesActiveOnes(): void
    {
        $user = $this->createUserFixture('image-delete-queue-' . bin2hex(random_bytes(4)), 'Delete Queue Uploader');
        $thumbFilename = ImageTestUtils::storedFileName('delete-thumb', 'avif');
        $sampleFilename = ImageTestUtils::storedFileName('delete-sample');
        $queued = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-05 06:07:08'),
            thumbFilename: $thumbFilename,
            sampleFilename: $sampleFilename,
            deletedAt: new DateTime('2026-10-06 06:07:08'),
        );
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);
        ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::ACCEPTED,
        );

        $entries = $this->imageReviewService->getDeletionQueue()
            |> array_filter(?, static fn(array $entry): bool => $entry['id'] === $queued->getId())
            |> array_values(...);

        self::assertCount(1, $entries);
        self::assertSame(
            [
                'id' => $queued->getId(),
                'thumbSrc' => $this->imageQueryService->getThumbSrc($queued),
                'sampleSrc' => $this->imageQueryService->getSampleSrc($queued),
                'uploadDate' => '2026-10-05 06:07:08',
                'uploaderId' => $user->getId(),
                'uploader' => 'Delete Queue Uploader',
            ],
            $entries[0],
        );
    }

    public function testQueueForDeletionAndRestoreToggleTheDeletionMarker(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        self::assertFalse($image->isDeleted());

        self::assertFalse($this->imageReviewService->queueForDeletion(PHP_INT_MAX));
        self::assertTrue($this->imageReviewService->queueForDeletion($image->getId()));
        $queued = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($queued);
        self::assertTrue($queued->isDeleted());

        // Queueing an already queued image is a no-op success and keeps its timestamp.
        $deletedAt = $queued->getDeletedAt()?->format('Y-m-d H:i:s');
        self::assertTrue($this->imageReviewService->queueForDeletion($image->getId()));
        self::assertSame(
            $deletedAt,
            $this->imageEntityService->findOneById($image->getId())?->getDeletedAt()?->format('Y-m-d H:i:s'),
        );

        self::assertFalse($this->imageReviewService->restore(PHP_INT_MAX));
        self::assertTrue($this->imageReviewService->restore($image->getId()));
        self::assertFalse($this->imageEntityService->findOneById($image->getId())?->isDeleted());

        // Restoring an image that is not queued is a no-op success.
        self::assertTrue($this->imageReviewService->restore($image->getId()));
    }

    public function testReviewQueueExcludesImagesQueuedForDeletion(): void
    {
        $visible = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
        );
        $queued = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
            deletedAt: new DateTime('2026-10-20 09:00:00'),
        );

        $ids = array_column($this->imageReviewService->getReviewQueue(), 'id');

        self::assertContains($visible->getId(), $ids);
        self::assertNotContains($queued->getId(), $ids);
    }

    public function testDeleteQueuedRequiresTheImageToBeInTheDeleteQueue(): void
    {
        $active = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            checksum: ImageTestUtils::randomChecksum(),
            thumbFilename: ImageTestUtils::randomChecksum() . '.avif',
        );
        $activeFiles = $this->writeImageFiles($active);
        $queued = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            deletedAt: new DateTime('2026-10-20 09:00:00'),
        );

        self::assertFalse($this->imageReviewService->deleteQueued($active->getId()));
        self::assertNotNull($this->imageEntityService->findOneById($active->getId()));
        foreach ($activeFiles as $file) {
            self::assertFileExists($file, 'The delete queue must not remove files of a non-queued image.');
        }

        self::assertFalse($this->imageReviewService->deleteQueued(PHP_INT_MAX));
        self::assertTrue($this->imageReviewService->deleteQueued($queued->getId()));
        self::assertNull($this->imageEntityService->findOneById($queued->getId()));
    }

    public function testDeleteQueuedSkipsMalformedStoredVariantName(): void
    {
        $logBefore = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logBefore);
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            thumbFilename: '..escape.avif',
            deletedAt: new DateTime('2026-10-20 09:00:00'),
        );

        self::assertTrue($this->imageReviewService->deleteQueued($image->getId()));
        self::assertNull($this->imageEntityService->findOneById($image->getId()));

        $logAfter = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logAfter);
        $newLogEntries = $logAfter
            |> substr(?, strlen($logBefore));
        self::assertStringContainsString('[WARNING]', $newLogEntries);
        self::assertStringContainsString(
            'variant THUMB because its stored filename is not a valid content-addressed name.',
            $newLogEntries,
        );
    }

    /** @return iterable<string, array{ImageStatus, bool}> */
    public static function nonRejectableImageProvider(): iterable
    {
        yield 'pending' => [ImageStatus::PENDING, false];
        yield 'accepted' => [ImageStatus::ACCEPTED, false];
        yield 'rejected' => [ImageStatus::REJECTED, false];
        yield 'queued pending review' => [ImageStatus::PENDING_REVIEW, true];
    }

    #[DataProvider('nonRejectableImageProvider')]
    public function testRejectLeavesNonRejectableImagesUntouched(ImageStatus $status, bool $queued): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: $status,
            checksum: ImageTestUtils::randomChecksum(),
            thumbFilename: ImageTestUtils::randomChecksum() . '.avif',
            sampleFilename: ImageTestUtils::randomChecksum() . '.webp',
            downloadFilename: ImageTestUtils::randomChecksum() . '.jpeg',
            deletedAt: $queued ? new DateTime('2026-10-20 09:00:00') : null,
        );
        $files = $this->writeImageFiles($image);

        self::assertFalse($this->imageReviewService->reject($image->getId()));

        $stored = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($stored);
        self::assertSame($status, $stored->getStatus());
        self::assertSame($queued, $stored->isDeleted());
        foreach ($files as $file) {
            self::assertFileExists($file, 'A rejected non-pending image must keep its files.');
        }
    }

    public function testRejectDeletesOnlyPendingReviewImageAndItsFiles(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
            checksum: ImageTestUtils::randomChecksum(),
            thumbFilename: ImageTestUtils::randomChecksum() . '.avif',
            sampleFilename: ImageTestUtils::randomChecksum() . '.webp',
            downloadFilename: ImageTestUtils::randomChecksum() . '.jpeg',
        );
        $files = $this->writeImageFiles($image);

        self::assertTrue($this->imageReviewService->reject($image->getId()));
        self::assertNull($this->imageEntityService->findOneById($image->getId()));
        self::assertFalse($this->imageReviewService->reject($image->getId()));
        self::assertFalse($this->imageReviewService->reject(PHP_INT_MAX));
        foreach ($files as $file) {
            self::assertFileDoesNotExist($file);
        }
    }

    public function testDeleteAllQueuedOnlyRemovesImagesInTheDeleteQueue(): void
    {
        $queuedOne = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            deletedAt: new DateTime('2026-10-20 09:00:00'),
        );
        $queuedTwo = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
            deletedAt: new DateTime('2026-10-21 09:00:00'),
        );
        $active = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );

        $deletedIds = $this->imageReviewService->deleteAllQueued();

        self::assertContains($queuedOne->getId(), $deletedIds);
        self::assertContains($queuedTwo->getId(), $deletedIds);
        self::assertNotContains($active->getId(), $deletedIds);
        self::assertNull($this->imageEntityService->findOneById($queuedOne->getId()));
        self::assertNull($this->imageEntityService->findOneById($queuedTwo->getId()));
        self::assertNotNull($this->imageEntityService->findOneById($active->getId()));
    }

    public function testApproveTransitionsPendingReviewAndIsIdempotentForAcceptedImages(): void
    {
        $pending = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
        );
        $accepted = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );

        self::assertFalse($this->imageReviewService->approve(PHP_INT_MAX));
        self::assertTrue($this->imageReviewService->approve($pending->getId()));
        self::assertSame(ImageStatus::ACCEPTED, $this->imageEntityService->findOneById($pending->getId())?->getStatus());
        self::assertTrue($this->imageReviewService->approve($accepted->getId()));
        self::assertSame(ImageStatus::ACCEPTED, $this->imageEntityService->findOneById($accepted->getId())?->getStatus());
    }

    public function testRejectLogsFileDeletionFailureAndStillDeletesDatabaseRow(): void
    {
        $checksum = ImageTestUtils::randomChecksum();
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
            checksum: $checksum,
        );
        $originalPath = IMAGE_STORAGE_DIR . '/' . ImagePathLayout::originalRelativePath($checksum, 'jpeg');
        $targetPath = FileSystemTestUtils::createTemporaryFile('smolcms-review-file-target-');
        $logBefore = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logBefore);

        try {
            if (!is_dir(dirname($originalPath))
                && !mkdir(dirname($originalPath), 0777, true)
                && !is_dir(dirname($originalPath))) {
                self::fail('Could not create the image-storage shard for the rejection test.');
            }
            self::assertNotFalse(file_put_contents($targetPath, 'outside the app-level whitelist'));
            self::assertTrue(symlink($targetPath, $originalPath));
            self::assertTrue($this->imageReviewService->reject($image->getId()));
            self::assertNull($this->imageEntityService->findOneById($image->getId()));
            self::assertTrue(is_link($originalPath));

            $logAfter = file_get_contents(TestLogFiles::getErrorLogFilePath());
            self::assertIsString($logAfter);
            $newLogEntries = $logAfter
            |> substr(?, strlen($logBefore));
            self::assertStringContainsString('[WARNING]', $newLogEntries);
            self::assertStringContainsString('Could not delete image file', $newLogEntries);
            self::assertStringContainsString($originalPath, $newLogEntries);
        } finally {
            if (is_link($originalPath)) {
                self::assertTrue(unlink($originalPath));
            }
            if (is_file($targetPath)) {
                self::assertTrue(unlink($targetPath));
            }
            if (is_dir(dirname($originalPath)) && count(scandir(dirname($originalPath)) ?: []) === 2) {
                self::assertTrue(rmdir(dirname($originalPath)));
            }
        }
    }

    public function testRejectKeepsFilesWhenDatabaseDeleteFails(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
            thumbFilename: ImageTestUtils::storedFileName('stored-variant'),
            sampleFilename: ImageTestUtils::storedFileName('stored-variant'),
            downloadFilename: ImageTestUtils::storedFileName('stored-variant'),
        );
        $files = $this->writeImageFiles($image);
        $this->pdo->exec(
            "CREATE TRIGGER fail_image_delete BEFORE DELETE ON image
             BEGIN SELECT RAISE(ABORT, 'image delete failure'); END"
        );

        try {
            $this->imageReviewService->reject($image->getId());
            self::fail('Rejection must fail when the image row cannot be deleted.');
        } catch (PDOException) {
            // Expected: the failed row deletion aborts the transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_image_delete');
        }

        self::assertNotNull($this->imageEntityService->findOneById($image->getId()));
        foreach ($files as $file) {
            self::assertFileExists($file, 'A failed rejection must not remove image files.');
        }
    }

    public function testQueueForDeletionRecordsSingleAuditEntryForRepeatedCalls(): void
    {
        $actor = $this->createUserFixture('image-review-audit-' . bin2hex(random_bytes(4)), 'Audit Moderator');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
        );

        self::assertTrue($this->imageReviewService->queueForDeletion($image->getId(), $actor->getId()));
        self::assertTrue($this->imageReviewService->queueForDeletion($image->getId(), $actor->getId()));

        self::assertTrue($this->imageEntityService->findOneById($image->getId())?->isDeleted());
        $entries = $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_QUEUED_FOR_DELETION);
        self::assertCount(1, $entries);
        self::assertSame('image_id=' . $image->getId(), $entries[0]['context']);
    }

    public function testRestoreRecordsSingleAuditEntryForRepeatedCalls(): void
    {
        $actor = $this->createUserFixture('image-restore-audit-' . bin2hex(random_bytes(4)), 'Restore Moderator');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
            deletedAt: new DateTime('2026-10-20 09:00:00'),
        );

        self::assertTrue($this->imageReviewService->restore($image->getId(), $actor->getId()));
        self::assertTrue($this->imageReviewService->restore($image->getId(), $actor->getId()));

        self::assertFalse($this->imageEntityService->findOneById($image->getId())?->isDeleted());
        $entries = $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_RESTORED);
        self::assertCount(1, $entries);
        self::assertSame('image_id=' . $image->getId(), $entries[0]['context']);
    }

    public function testQueueForDeletionRollsBackWhenAuditWriteFails(): void
    {
        $actor = $this->createUserFixture('image-review-rollback-' . bin2hex(random_bytes(4)), 'Rollback Moderator');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
        );
        $this->failAuditWrites();

        try {
            $this->imageReviewService->queueForDeletion($image->getId(), $actor->getId());
            self::fail('Queueing must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the queue transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        $stored = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($stored);
        self::assertFalse($stored->isDeleted());
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_QUEUED_FOR_DELETION));
    }

    public function testDeleteQueuedRecordsAuditForDirectServiceCall(): void
    {
        $actor = $this->createUserFixture('image-delete-audit-' . bin2hex(random_bytes(4)), 'Delete Moderator');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
            deletedAt: new DateTime('2026-10-20 09:00:00'),
        );

        self::assertTrue($this->imageReviewService->deleteQueued($image->getId(), $actor->getId()));
        self::assertNull($this->imageEntityService->findOneById($image->getId()));

        $entries = $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_DELETED);
        self::assertCount(1, $entries);
        self::assertSame('image_id=' . $image->getId(), $entries[0]['context']);
    }

    public function testDeleteQueuedRollsBackRowAndFilesWhenAuditWriteFails(): void
    {
        $actor = $this->createUserFixture('image-delete-rollback-' . bin2hex(random_bytes(4)), 'Delete Rollback Mod');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
            thumbFilename: ImageTestUtils::storedFileName('stored-variant'),
            sampleFilename: ImageTestUtils::storedFileName('stored-variant'),
            downloadFilename: ImageTestUtils::storedFileName('stored-variant'),
            deletedAt: new DateTime('2026-10-20 09:00:00'),
        );
        $files = $this->writeImageFiles($image);
        $this->failAuditWrites();

        try {
            $this->imageReviewService->deleteQueued($image->getId(), $actor->getId());
            self::fail('Deletion must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the delete transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertNotNull($this->imageEntityService->findOneById($image->getId()));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_DELETED));
        foreach ($files as $file) {
            self::assertFileExists($file, 'A failed delete must not remove image files.');
        }
    }

    public function testDeleteAllQueuedRollsBackRowsAndFilesWhenAuditWriteFails(): void
    {
        $actor = $this->createUserFixture('image-delete-all-rollback-' . bin2hex(random_bytes(4)), 'Delete All Rollback');
        $first = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
            thumbFilename: ImageTestUtils::storedFileName('stored-variant'),
            deletedAt: new DateTime('2026-10-20 09:00:00'),
        );
        $second = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::PENDING_REVIEW,
            deletedAt: new DateTime('2026-10-21 09:00:00'),
        );
        $files = [...$this->writeImageFiles($first), ...$this->writeImageFiles($second)];
        $this->failAuditWrites();

        try {
            $this->imageReviewService->deleteAllQueued($actor->getId());
            self::fail('Batch deletion must fail when the audit entries cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the whole batch transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertNotNull($this->imageEntityService->findOneById($first->getId()));
        self::assertNotNull($this->imageEntityService->findOneById($second->getId()));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_DELETED));
        foreach ($files as $file) {
            self::assertFileExists($file, 'A failed batch delete must not remove image files.');
        }
    }

    public function testApproveRecordsExactlyOneAuditEntryForTheModerator(): void
    {
        $actor = $this->createUserFixture('image-approve-audit-' . bin2hex(random_bytes(4)), 'Approve Moderator');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );

        self::assertTrue($this->imageReviewService->approve($image->getId(), $actor->getId()));
        self::assertTrue($this->imageReviewService->approve($image->getId(), $actor->getId()));

        $entries = $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_APPROVED);
        self::assertCount(1, $entries);
        self::assertSame('image_id=' . $image->getId(), $entries[0]['context']);
    }

    public function testApproveRollsBackTheStatusWhenAuditWriteFails(): void
    {
        $actor = $this->createUserFixture('image-approve-rollback-' . bin2hex(random_bytes(4)), 'Approve Rollback');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $this->failAuditWrites();

        try {
            $this->imageReviewService->approve($image->getId(), $actor->getId());
            self::fail('Approval must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the approval transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertSame(ImageStatus::PENDING_REVIEW, $this->imageEntityService->findOneById($image->getId())?->getStatus());
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_APPROVED));
    }

    public function testRejectRecordsExactlyOneAuditEntryForTheModerator(): void
    {
        $actor = $this->createUserFixture('image-reject-audit-' . bin2hex(random_bytes(4)), 'Reject Moderator');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );

        self::assertTrue($this->imageReviewService->reject($image->getId(), $actor->getId()));
        self::assertFalse($this->imageReviewService->reject($image->getId(), $actor->getId()));

        $entries = $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_REJECTED);
        self::assertCount(1, $entries);
        self::assertSame('image_id=' . $image->getId(), $entries[0]['context']);
    }

    public function testRejectRollsBackTheRowWhenAuditWriteFails(): void
    {
        $actor = $this->createUserFixture('image-reject-rollback-' . bin2hex(random_bytes(4)), 'Reject Rollback');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $files = $this->writeImageFiles($image);
        $this->failAuditWrites();

        try {
            $this->imageReviewService->reject($image->getId(), $actor->getId());
            self::fail('Rejection must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the delete transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertNotNull($this->imageEntityService->findOneById($image->getId()));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_REJECTED));
        foreach ($files as $file) {
            self::assertFileExists($file, 'A failed rejection must not remove image files.');
        }
    }

    public function testDeleteAllQueuedRecordsOneAuditEntryPerDeletedImage(): void
    {
        $actor = $this->createUserFixture('image-delete-all-audit-' . bin2hex(random_bytes(4)), 'Delete All Moderator');
        $first = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
            deletedAt: new DateTime('2026-10-20 09:00:00'),
        );
        $second = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::PENDING_REVIEW,
            deletedAt: new DateTime('2026-10-21 09:00:00'),
        );
        $files = [...$this->writeImageFiles($first), ...$this->writeImageFiles($second)];

        self::assertEqualsCanonicalizing(
            [$first->getId(), $second->getId()],
            $this->imageReviewService->deleteAllQueued($actor->getId()),
        );

        $contexts = array_column(
            $this->auditEntriesFor($actor->getId(), AuditActionType::IMAGE_DELETED),
            'context',
        );
        self::assertCount(2, $contexts);
        self::assertContains('image_id=' . $first->getId(), $contexts);
        self::assertContains('image_id=' . $second->getId(), $contexts);
        foreach ($files as $file) {
            self::assertFileDoesNotExist($file, 'A committed batch delete removes the unreferenced files.');
        }
    }

    /** @return list<string> */
    private function writeImageFiles(ImageEntity $image): array
    {
        $files = [
            IMAGE_STORAGE_DIR => $image->getChecksum() . '.jpeg',
            IMAGE_THUMB_DIR => $image->getThumbFilename(),
            IMAGE_SAMPLE_DIR => $image->getSampleFilename(),
            IMAGE_DOWNLOAD_DIR => $image->getDownloadFilename(),
        ];
        $paths = [];
        foreach ($files as $baseDir => $fileName) {
            if ($fileName === null) {
                continue;
            }
            ImageTestUtils::writeImageFile($baseDir, $fileName);
            $paths[] = ImageTestUtils::imageFilePath($baseDir, $fileName);
        }
        return $paths;
    }

    /** @return list<array{id: int, actionType: int, context: string, time: string}> */
    private function auditEntriesFor(int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($userId, 50)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === $actionType->value)
            |> array_values(...);
    }

    private function failAuditWrites(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );
    }

}
