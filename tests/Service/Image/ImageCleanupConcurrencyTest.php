<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PDO;
use PDOException;
use RuntimeException;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\ServiceRegistry;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\DatabaseConnection;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\Core\ServiceBuilder;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\Service\Image\ImageProcessingService;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Image\ImageResizer;
use SmolCms\Service\Image\ImageReviewService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Image\ImageVariantCleanupService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\TestServices\CleanupRaceFileSystemAccessService;
use SmolCms\TestUtils\TestServices\CleanupRaceHook;
use SmolCms\TestUtils\TestServices\CleanupRaceImageEntityService;
use SmolCms\TestUtils\TestServices\CleanupRaceImageReviewService;
use SmolCms\TestUtils\TestServices\CleanupRaceImageStorageService;
use Throwable;

/**
 * Deterministic interleavings for the post-commit image cleanup paths. The
 * application and the simulated concurrent upload use separate connections to
 * the same file-backed SQLite database; test hooks replace sleeps.
 */
class ImageCleanupConcurrencyTest extends FunctionalTestCase
{
    private static string $databaseFile;
    private static CleanupRaceHook $hook;

    #[Autowire]
    private ImageReviewService $imageReviewService;

    #[Autowire]
    private ImageUploadService $imageUploadService;

    #[Autowire]
    private ImageProcessingService $imageProcessingService;

    #[Autowire]
    private ImageVariantCleanupService $imageVariantCleanupService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private PDO $pdo;

    private DatabaseConnection $writer;
    private ServiceBuilder $secondBuilder;
    private int $userId;

    public static function setUpBeforeClass(): void
    {
        $databaseFile = FileSystemTestUtils::createTemporaryDatabaseFile('smolcms-image-cleanup-race-');
        self::$databaseFile = $databaseFile;
        self::$hook = new CleanupRaceHook();

        parent::setUpBeforeClass();

        self::registerTestServices(
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: ['dsn' => 'sqlite:' . $databaseFile],
            ),
            new Service(
                identifier: FileSystemAccessService::class,
                class: CleanupRaceFileSystemAccessService::class,
                parameters: [
                    self::$hook,
                    ...FS_APP_LEVEL_WHITELIST,
                ],
            ),
            new Service(
                identifier: ImageEntityService::class,
                class: CleanupRaceImageEntityService::class,
                parameters: [
                    PDO::class,
                    CaseConverter::class,
                    QueryBuilder::class,
                    EntityAttributeProcessor::class,
                    TagAssociationService::class,
                    self::$hook,
                ],
            ),
            new Service(
                identifier: ImageReviewService::class,
                class: CleanupRaceImageReviewService::class,
                parameters: [
                    ImageEntityService::class,
                    ImageQueryService::class,
                    UserService::class,
                    LoggingService::class,
                    AuditLogService::class,
                    ImageFileCleanupService::class,
                    self::$hook,
                ],
            ),
            new Service(
                identifier: ImageStorageService::class,
                class: CleanupRaceImageStorageService::class,
                parameters: [
                    IMAGE_STORAGE_DIR,
                    FileSystemAccessService::class,
                    self::$hook,
                ],
            ),
            new Service(
                identifier: Service::identifierFor(ImageStorageService::class, 'thumb'),
                class: CleanupRaceImageStorageService::class,
                parameters: [
                    IMAGE_THUMB_DIR,
                    FileSystemAccessService::class,
                    self::$hook,
                ],
            ),
            new Service(
                identifier: Service::identifierFor(ImageStorageService::class, 'sample'),
                class: CleanupRaceImageStorageService::class,
                parameters: [
                    IMAGE_SAMPLE_DIR,
                    FileSystemAccessService::class,
                    self::$hook,
                ],
            ),
            new Service(
                identifier: Service::identifierFor(ImageStorageService::class, 'download'),
                class: CleanupRaceImageStorageService::class,
                parameters: [
                    IMAGE_DOWNLOAD_DIR,
                    FileSystemAccessService::class,
                    self::$hook,
                ],
            ),
        );
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        self::$hook->reset();
        FileSystemTestUtils::removeDatabaseFiles(self::$databaseFile);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$hook->reset();
        ImageTestUtils::cleanImageDirs();
        $this->writer = new DatabaseConnection('sqlite:' . self::$databaseFile);
        $this->writer->exec('PRAGMA busy_timeout = 0');
        $this->secondBuilder = $this->createSecondServiceBuilder();

        $this->loginUser('cleanup-race-' . bin2hex(random_bytes(4)), 'Cleanup Race User');
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);
        $this->userId = $user->id;
    }

    protected function tearDown(): void
    {
        if (isset($this->writer) && $this->writer->inTransaction()) {
            $this->writer->rollBack();
        }
        unset($this->writer, $this->secondBuilder);
        self::$hook->reset();
        ImageTestUtils::cleanImageDirs();
        parent::tearDown();
    }

    public function testDeleteQueuedKeepsOriginalButRemovesUnreferencedVariants(): void
    {
        $image = $this->createImageWithFiles();
        self::assertTrue($this->imageReviewService->queueForDeletion($image->getId(), $this->userId));

        $concurrentId = null;
        self::$hook->setAfterDeleteCommit(function () use ($image, &$concurrentId): void {
            $concurrentId = $this->insertConcurrentImage($image, includeVariants: false);
        });

        self::assertTrue($this->imageReviewService->deleteQueued($image->getId(), $this->userId));

        self::assertNotNull($concurrentId);
        $concurrent = $this->imageEntityService->findOneById($concurrentId);
        self::assertNotNull($concurrent);
        self::assertNull(
            $concurrent->getThumbFilename(),
            'The worker writes variant files before recording their filenames on the new row.',
        );
        self::assertNull($this->imageEntityService->findOneById($image->getId()));

        $files = $this->imageFiles($image);
        self::assertFileExists(
            array_shift($files),
            'A concurrent same-original upload keeps the original by checksum.',
        );
        foreach ($files as $file) {
            self::assertFileDoesNotExist(
                $file,
                'Unreferenced variants must not leak when a same-original row exists.',
            );
        }
    }

    public function testDeleteQueuedKeepsVariantReferencedByConcurrentRow(): void
    {
        $image = $this->createImageWithFiles();
        self::assertTrue($this->imageReviewService->queueForDeletion($image->getId(), $this->userId));

        $concurrentId = null;
        self::$hook->setAfterDeleteCommit(function () use ($image, &$concurrentId): void {
            $concurrentId = $this->insertConcurrentImage($image, includeVariants: true);
        });

        self::assertTrue($this->imageReviewService->deleteQueued($image->getId(), $this->userId));

        self::assertNotNull($concurrentId);
        self::assertNotNull($this->imageEntityService->findOneById($concurrentId));
        foreach ($this->imageFiles($image) as $file) {
            self::assertFileExists($file, 'Every recorded variant filename must protect its file.');
        }
    }

    public function testDeleteAllQueuedKeepsFilesReferencedByConcurrentUpload(): void
    {
        $referenced = $this->createImageWithFiles();
        $unreferenced = $this->createImageWithFiles();
        self::assertTrue($this->imageReviewService->queueForDeletion($referenced->getId(), $this->userId));
        self::assertTrue($this->imageReviewService->queueForDeletion($unreferenced->getId(), $this->userId));

        $concurrentId = null;
        self::$hook->setAfterDeleteCommit(function () use ($referenced, &$concurrentId): void {
            $concurrentId = $this->insertConcurrentImage($referenced, includeVariants: false);
        });

        $deletedIds = $this->imageReviewService->deleteAllQueued($this->userId);

        self::assertEqualsCanonicalizing([$referenced->getId(), $unreferenced->getId()], $deletedIds);
        self::assertNotNull($concurrentId);
        self::assertNotNull($this->imageEntityService->findOneById($concurrentId));

        $referencedFiles = $this->imageFiles($referenced);
        self::assertFileExists(
            array_shift($referencedFiles),
            'The batch cleanup must keep an original referenced by a concurrent upload.',
        );
        foreach ($referencedFiles as $file) {
            self::assertFileDoesNotExist($file, 'Unreferenced variants must not leak in the batch path.');
        }
        foreach ($this->imageFiles($unreferenced) as $file) {
            self::assertFileDoesNotExist($file, 'Unreferenced files must still be removed after commit.');
        }
    }

    public function testRejectKeepsFilesReferencedByConcurrentUpload(): void
    {
        $image = $this->createImageWithFiles(ImageStatus::PENDING_REVIEW);

        $concurrentId = null;
        self::$hook->setAfterDeleteCommit(function () use ($image, &$concurrentId): void {
            $concurrentId = $this->insertConcurrentImage($image, includeVariants: false);
        });

        self::assertTrue($this->imageReviewService->reject($image->getId()));

        self::assertNotNull($concurrentId);
        self::assertNotNull($this->imageEntityService->findOneById($concurrentId));
        self::assertNull($this->imageEntityService->findOneById($image->getId()));

        $files = $this->imageFiles($image);
        self::assertFileExists(
            array_shift($files),
            'Reject must keep an original referenced by a concurrent upload.',
        );
        foreach ($files as $file) {
            self::assertFileDoesNotExist($file, 'Reject must not leak unreferenced variants.');
        }
    }

    public function testDeleteReferenceCheckAndUnlinkShareTheWriteTransaction(): void
    {
        $image = $this->createImageWithFiles();
        self::assertTrue($this->imageReviewService->queueForDeletion($image->getId(), $this->userId));

        $checkBlocked = false;
        $unlinkBlocked = false;
        self::$hook->setAfterOriginalReferenceCheck(function () use ($image, &$checkBlocked): void {
            $this->assertConcurrentInsertBlocked($image, $checkBlocked);
        });
        self::$hook->setBeforeDeleteFile(function () use ($image, &$unlinkBlocked): void {
            $this->assertConcurrentInsertBlocked($image, $unlinkBlocked);
        });

        self::assertTrue($this->imageReviewService->deleteQueued($image->getId(), $this->userId));

        self::assertTrue($checkBlocked, 'The reference check must run inside the cleanup write transaction.');
        self::assertTrue($unlinkBlocked, 'The unlink must run inside the same write transaction.');
    }

    public function testNestedDeleteCleanupDoesNotUnlinkBeforeOuterCommit(): void
    {
        $image = $this->createImageWithFiles();
        self::assertTrue($this->imageReviewService->queueForDeletion($image->getId(), $this->userId));
        $files = $this->imageFiles($image);

        $this->pdo->beginTransaction();
        try {
            self::assertTrue($this->imageReviewService->deleteQueued($image->getId(), $this->userId));
            self::assertNull($this->imageEntityService->findOneById($image->getId()));
            foreach ($files as $file) {
                self::assertFileExists($file, 'Nested cleanup must not unlink before the outer commit.');
            }
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        self::assertNotNull($this->imageEntityService->findOneById($image->getId()));
        foreach ($files as $file) {
            self::assertFileExists($file, 'An outer rollback must restore the row with all its files.');
        }
    }

    public function testWorkerCommitFailureKeepsOriginalForLaterPass(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');
        $originalPath = IMAGE_STORAGE_DIR . '/' . $image->getChecksum() . '.png';

        $commitFailed = false;
        self::$hook->setAfterTransactionBody(function () use (&$commitFailed): void {
            $commitFailed = true;
            throw new PersistenceException('Simulated worker commit failure.');
        });

        self::assertSame(0, $this->imageProcessingService->processBatch(10));
        self::assertTrue($commitFailed, 'The worker transaction body must run before its commit.');

        $pending = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($pending);
        self::assertSame(ImageStatus::PENDING, $pending->getStatus());
        self::assertNull($pending->getThumbFilename());
        self::assertFileExists(
            $originalPath,
            'The original must survive when the row/variant transaction does not commit.',
        );

        // The failed attempt is backed off; make this deterministic later pass due.
        $pending->setProcessingNextAttemptAt(new DateTime('-1 second'));
        $this->imageEntityService->saveOrUpdate($pending);
        self::assertSame(1, $this->imageProcessingService->processBatch(10));

        $processed = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($processed);
        self::assertSame(ImageStatus::PENDING_REVIEW, $processed->getStatus());
        self::assertNotNull($processed->getThumbFilename());
        self::assertSame(0, $processed->getProcessingAttempts());
        self::assertNull($processed->getProcessingNextAttemptAt());
        self::assertNull($processed->getProcessingQuarantinedAt());
        self::assertFileDoesNotExist($originalPath, 'A later worker pass must clean the original.');
    }

    public function testWorkerNestedCleanupDoesNotUnlinkBeforeOuterCommit(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');
        $originalPath = IMAGE_STORAGE_DIR . '/' . $image->getChecksum() . '.png';

        $this->pdo->beginTransaction();
        try {
            self::assertSame(1, $this->imageProcessingService->processBatch(10));
            self::assertFileExists(
                $originalPath,
                'Nested worker cleanup must not unlink before the outer transaction commits.',
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        $pending = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($pending);
        self::assertSame(ImageStatus::PENDING, $pending->getStatus());
        self::assertFileExists($originalPath, 'An outer rollback restores the row and keeps its original.');

        self::assertSame(1, $this->imageProcessingService->processBatch(10));
        $processed = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($processed);
        self::assertSame(ImageStatus::PENDING_REVIEW, $processed->getStatus());
        self::assertFileDoesNotExist($originalPath, 'A later non-nested pass cleans the original.');
    }

    public function testWorkerQueueDuringEncodingKeepsRowQueued(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');
        $originalPath = IMAGE_STORAGE_DIR . '/' . $image->getChecksum() . '.png';

        $queued = false;
        self::$hook->setAfterTemporaryVariantStored(function () use ($image, &$queued): void {
            $queued = true;
            $this->queueConcurrentImage((int)$image->getId());
        });

        $processed = $this->imageProcessingService->processBatch(10);
        self::assertTrue($queued, 'The queue action must run while the worker is still encoding.');

        $queuedImage = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($queuedImage);
        self::assertNotNull($queuedImage->getDeletedAt(), 'A concurrent queue action must survive the worker save.');
        self::assertSame(ImageStatus::PENDING, $queuedImage->getStatus());
        self::assertNull($queuedImage->getThumbFilename());
        self::assertFileExists($originalPath, 'A queued image keeps its original for a possible restore.');
        self::assertSame(0, $processed, 'A queued row must not be counted as processed.');
    }

    public function testWorkerRowSaveHoldsWriteLockAgainstConcurrentQueue(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');

        $saved = false;
        $blocked = false;
        self::$hook->setAfterImageSaved(function () use ($image, &$saved, &$blocked): void {
            $saved = true;
            try {
                $this->queueConcurrentImage((int)$image->getId());
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $blocked = true;
            }
        });

        self::assertSame(1, $this->imageProcessingService->processBatch(10));
        self::assertTrue($saved);
        self::assertTrue($blocked, 'The worker row save must run inside the write transaction.');

        $savedImage = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($savedImage);
        self::assertNull($savedImage->getDeletedAt());
        self::assertSame(ImageStatus::PENDING_REVIEW, $savedImage->getStatus());
    }

    public function testWorkerProcessedCleanupReferenceCheckHoldsWriteLock(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');
        $extension = 'png';
        $originalPath = IMAGE_STORAGE_DIR . '/' . $image->getChecksum() . '.' . $extension;

        $checked = false;
        $blocked = false;
        self::$hook->setAfterOriginalReferenceCheck(function () use (
            $image,
            $extension,
            &$checked,
            &$blocked,
        ): void {
            $checked = true;
            try {
                $this->insertConcurrentImageByChecksum((string)$image->getChecksum(), $extension);
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $blocked = true;
            }
        });

        self::assertSame(1, $this->imageProcessingService->processBatch(10));
        self::assertTrue($checked, 'The post-processing original check must run inside a transaction.');
        self::assertTrue($blocked, 'The post-processing original check must hold the write lock.');
        self::assertFileDoesNotExist($originalPath);

        $concurrentId = $this->insertConcurrentImageByChecksum((string)$image->getChecksum(), $extension);
        self::assertNotNull($this->imageEntityService->findOneById($concurrentId));
        self::assertFileExists($originalPath, 'The concurrent row writes the original after cleanup.');
    }

    public function testWorkerOrphanCleanupReferenceCheckHoldsWriteLock(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $checksum = hash('sha256', $content);
        $extension = 'png';
        $originalPath = IMAGE_STORAGE_DIR . '/' . $checksum . '.' . $extension;
        ImageTestUtils::writeImageFile(IMAGE_STORAGE_DIR, $checksum . '.' . $extension, $content);

        $checked = false;
        $blocked = false;
        self::$hook->setAfterOriginalReferenceCheck(function () use (
            $checksum,
            $extension,
            &$checked,
            &$blocked,
        ): void {
            $checked = true;
            try {
                $this->insertConcurrentImageByChecksum($checksum, $extension);
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $blocked = true;
            }
        });

        self::assertSame(0, $this->imageProcessingService->processBatch(1));
        self::assertTrue($checked, 'The orphan cleanup check must run inside a transaction.');
        self::assertTrue($blocked, 'The orphan cleanup check must hold the write lock.');
        self::assertFileDoesNotExist($originalPath);

        $concurrentId = $this->insertConcurrentImageByChecksum($checksum, $extension);
        self::assertNotNull($this->imageEntityService->findOneById($concurrentId));
        self::assertFileExists($originalPath, 'A row committed after cleanup writes the original again.');
    }

    public function testVariantCleanupReferenceCheckAndUnlinkHoldWriteLock(): void
    {
        $thumbFilename = ImageTestUtils::storedFileName('orphan-variant');
        $thumbPath = ImageTestUtils::imageFilePath(IMAGE_THUMB_DIR, $thumbFilename);
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);
        $checksum = hash('sha256', 'concurrent-variant-row');

        $checked = false;
        $checkBlocked = false;
        self::$hook->setAfterVariantReferenceCheck(function () use (
            $checksum,
            $thumbFilename,
            &$checked,
            &$checkBlocked,
        ): void {
            $checked = true;
            try {
                $this->insertConcurrentImageByChecksum($checksum, 'png', $thumbFilename);
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $checkBlocked = true;
            }
        });

        $unlinkStarted = false;
        $unlinkBlocked = false;
        self::$hook->setBeforeDeleteFile(function (string $path) use (
            $thumbPath,
            $checksum,
            $thumbFilename,
            &$unlinkStarted,
            &$unlinkBlocked,
        ): void {
            if ($path !== $thumbPath) {
                return;
            }
            $unlinkStarted = true;
            try {
                $this->insertConcurrentImageByChecksum($checksum, 'png', $thumbFilename);
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $unlinkBlocked = true;
            }
        });

        $result = $this->imageVariantCleanupService->cleanupVariants(1);
        self::assertSame(['candidates' => 1, 'deleted' => 1], $result);
        self::assertTrue($checked, 'The variant reference check must run inside a transaction.');
        self::assertTrue($checkBlocked, 'The variant reference check must hold the write lock.');
        self::assertTrue($unlinkStarted, 'The orphaned variant must be unlinked.');
        self::assertTrue($unlinkBlocked, 'The variant unlink must hold the write lock.');
        self::assertFileDoesNotExist($thumbPath);
    }

    public function testVariantCleanupSkipsWhileOuterTransactionOpen(): void
    {
        $thumbFilename = ImageTestUtils::storedFileName('outer-transaction-variant');
        $thumbPath = ImageTestUtils::imageFilePath(IMAGE_THUMB_DIR, $thumbFilename);
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);

        $this->pdo->beginTransaction();
        try {
            $nestedResult = $this->imageVariantCleanupService->cleanupVariants(1);
            self::assertSame(['candidates' => 1, 'deleted' => 0], $nestedResult);
            self::assertFileExists(
                $thumbPath,
                'Variant cleanup must not unlink before the outer transaction commits.',
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        self::assertFileExists($thumbPath);
        $result = $this->imageVariantCleanupService->cleanupVariants(1);
        self::assertSame(['candidates' => 1, 'deleted' => 1], $result);
        self::assertFileDoesNotExist($thumbPath, 'A later non-nested cleanup run removes the orphaned variant.');
    }

    public function testWorkerProcessBatchDoesNotCleanVariantFiles(): void
    {
        $finalFilename = ImageTestUtils::storedFileName('worker-untouched-final');
        $finalPath = ImageTestUtils::imageFilePath(IMAGE_THUMB_DIR, $finalFilename);
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $finalFilename);
        $tempStoredFilename = ImageTestUtils::storedFileName('worker-untouched-temp', 'avif');
        $tempPath = IMAGE_THUMB_DIR . '/' . substr($tempStoredFilename, 0, 2) . '/'
            . $tempStoredFilename . '.tmp-token';
        if (!is_dir(dirname($tempPath))) {
            mkdir(dirname($tempPath), 0777, true);
        }
        file_put_contents($tempPath, 'temporary variant bytes');

        self::assertSame(0, $this->imageProcessingService->processBatch(1));

        self::assertFileExists($finalPath, 'Worker passes must not scan or clean variant stores.');
        self::assertFileExists($tempPath, 'Worker passes must leave stale temporary variants untouched.');
    }

    public function testWorkerProcessedCleanupUnlinkHoldsWriteLockAgainstSameChecksumRow(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');
        $checksum = (string)$image->getChecksum();
        $extension = 'png';
        $originalPath = IMAGE_STORAGE_DIR . '/' . $checksum . '.' . $extension;

        $variantCommitted = false;
        $variantId = null;
        $blocked = false;
        self::$hook->setBeforeDeleteFile(function (string $path) use (
            $checksum,
            $extension,
            $originalPath,
            &$variantCommitted,
            &$variantId,
            &$blocked,
        ): void {
            if ($path !== $originalPath) {
                return;
            }
            try {
                $variantId = $this->insertConcurrentImageByChecksum($checksum, $extension);
                $variantCommitted = true;
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $blocked = true;
            }
        });

        self::assertSame(1, $this->imageProcessingService->processBatch(10));
        if (!$blocked) {
            self::assertNotNull($variantId);
            self::assertFileExists(
                $originalPath,
                'A same-checksum row committed during the unlink must keep its original.',
            );
        }
        self::assertTrue($blocked, 'The unlink must hold the write lock against a same-checksum row.');
        self::assertFalse($variantCommitted);

        $variantId = $this->insertConcurrentImageByChecksum($checksum, $extension);
        self::assertNotNull($this->imageEntityService->findOneById($variantId));
        self::assertFileExists(
            $originalPath,
            'A same-checksum row inserted after the unlink must write the original again.',
        );
    }

    public function testWorkerOrphanCleanupUnlinkHoldsWriteLockAgainstSameChecksumRow(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $checksum = hash('sha256', $content);
        $extension = 'png';
        $originalPath = IMAGE_STORAGE_DIR . '/' . $checksum . '.' . $extension;
        ImageTestUtils::writeImageFile(IMAGE_STORAGE_DIR, $checksum . '.' . $extension, $content);

        $variantCommitted = false;
        $variantId = null;
        $blocked = false;
        self::$hook->setBeforeDeleteFile(function (string $path) use (
            $checksum,
            $extension,
            $originalPath,
            &$variantCommitted,
            &$variantId,
            &$blocked,
        ): void {
            if ($path !== $originalPath) {
                return;
            }
            try {
                $variantId = $this->insertConcurrentImageByChecksum($checksum, $extension);
                $variantCommitted = true;
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $blocked = true;
            }
        });

        self::assertSame(0, $this->imageProcessingService->processBatch(1));
        if (!$blocked) {
            self::assertNotNull($variantId);
            self::assertFileExists(
                $originalPath,
                'A same-checksum row committed during the orphan unlink must keep its original.',
            );
        }
        self::assertTrue($blocked, 'The orphan unlink must hold the write lock against a same-checksum row.');
        self::assertFalse($variantCommitted);

        $variantId = $this->insertConcurrentImageByChecksum($checksum, $extension);
        self::assertNotNull($this->imageEntityService->findOneById($variantId));
        self::assertFileExists(
            $originalPath,
            'The same-checksum row must write the original after orphan cleanup.',
        );
    }

    public function testWorkerMoveFailureRemovesAlreadyMovedVariants(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');
        $originalPath = IMAGE_STORAGE_DIR . '/' . $image->getChecksum() . '.png';

        $thumbPath = null;
        self::$hook->setAfterVariantStored(function (string $relativePath) use (&$thumbPath): void {
            $thumbPath = IMAGE_THUMB_DIR . '/' . $relativePath;
        });
        self::$hook->setBeforeVariantMove(static function (string $relativePath): void {
            if (str_ends_with($relativePath, '.webp')) {
                throw new RuntimeException('Simulated sample move failure.');
            }
        });

        self::assertSame(0, $this->imageProcessingService->processBatch(10));
        self::assertNotNull($thumbPath);
        self::assertFileDoesNotExist(
            $thumbPath,
            'A later move failure must remove the unreferenced variant moved before it.',
        );
        self::assertFileExists($originalPath, 'The original remains available for a retry.');

        $pending = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($pending);
        self::assertSame(ImageStatus::PENDING, $pending->getStatus());
        self::assertNull($pending->getThumbFilename());
    }

    public function testWorkerMoveFailureKeepsVariantReferencedByAnotherRow(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');
        $thumbFilename = $this->thumbnailName($content);
        $thumbPath = ImageTestUtils::imageFilePath(IMAGE_THUMB_DIR, $thumbFilename);
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);
        ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $this->userId,
            status: ImageStatus::ACCEPTED,
            thumbFilename: $thumbFilename,
        );

        self::$hook->setBeforeVariantMove(static function (string $relativePath): void {
            if (str_ends_with($relativePath, '.webp')) {
                throw new RuntimeException('Simulated sample move failure.');
            }
        });

        self::assertSame(0, $this->imageProcessingService->processBatch(10));
        self::assertFileExists(
            $thumbPath,
            'A failed move must not delete a variant already referenced by another row.',
        );
    }

    public function testWorkerSaveFailureRemovesMovedVariants(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');
        $originalPath = IMAGE_STORAGE_DIR . '/' . $image->getChecksum() . '.png';

        $thumbPath = null;
        self::$hook->setAfterVariantStored(function (string $relativePath) use (&$thumbPath): void {
            $thumbPath = IMAGE_THUMB_DIR . '/' . $relativePath;
        });
        self::$hook->setAfterImageSaved(static function (): void {
            throw new PersistenceException('Simulated row save failure.');
        });

        self::assertSame(0, $this->imageProcessingService->processBatch(10));
        self::assertNotNull($thumbPath);
        self::assertFileDoesNotExist($thumbPath, 'A rolled-back row save must clean its moved variants.');
        self::assertFileExists($originalPath, 'The original remains available for a retry.');

        $pending = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($pending);
        self::assertSame(ImageStatus::PENDING, $pending->getStatus());
        self::assertNull($pending->getThumbFilename());
    }

    public function testWorkerMovesAndRowsCommitInOneTransaction(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');

        $transactionCount = 0;
        $secondTransactionSawUnsavedRow = false;
        self::$hook->setBeforeTransaction(function () use (
            $image,
            &$transactionCount,
            &$secondTransactionSawUnsavedRow,
        ): void {
            $transactionCount++;
            if ($transactionCount !== 2) {
                return;
            }
            $row = $this->imageEntityService->findOneById((int)$image->getId());
            $secondTransactionSawUnsavedRow = $row !== null && $row->getThumbFilename() === null;
        });

        self::assertSame(1, $this->imageProcessingService->processBatch(10));
        self::assertGreaterThanOrEqual(2, $transactionCount);
        self::assertFalse(
            $secondTransactionSawUnsavedRow,
            'The second transaction must not start before the moved variants and row filenames commit.',
        );
    }

    public function testWorkerCleanupTransactionFailureKeepsOriginalForLaterPass(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');
        $originalPath = IMAGE_STORAGE_DIR . '/' . $image->getChecksum() . '.png';

        $transactionCount = 0;
        self::$hook->setBeforeTransaction(function () use (&$transactionCount): void {
            $transactionCount++;
            if ($transactionCount === 2) {
                throw new PersistenceException('Simulated cleanup transaction failure.');
            }
        });

        self::assertSame(1, $this->imageProcessingService->processBatch(10));
        self::assertFileExists(
            $originalPath,
            'A cleanup transaction failure must leave the committed original for a later pass.',
        );

        $processed = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($processed);
        self::assertSame(ImageStatus::PENDING_REVIEW, $processed->getStatus());
        self::assertNotNull($processed->getThumbFilename());

        self::$hook->setBeforeTransaction(null);
        self::assertSame(0, $this->imageProcessingService->processBatch(10));
        self::assertFileDoesNotExist($originalPath, 'A later worker pass must clean the original.');
    }

    public function testWorkerOrphanCleanupSkipsWhileOuterTransactionOpen(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $checksum = hash('sha256', $content);
        $originalPath = IMAGE_STORAGE_DIR . '/' . $checksum . '.png';
        ImageTestUtils::writeImageFile(IMAGE_STORAGE_DIR, $checksum . '.png', $content);

        $this->pdo->beginTransaction();
        try {
            self::assertSame(0, $this->imageProcessingService->processBatch(1));
            self::assertFileExists(
                $originalPath,
                'Orphan cleanup must not unlink before the outer transaction commits.',
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        self::assertFileExists($originalPath);
        self::assertSame(0, $this->imageProcessingService->processBatch(1));
        self::assertFileDoesNotExist($originalPath, 'A later non-nested pass cleans the orphan original.');
    }

    public function testWorkerMoveCleanupSkipsWhileOuterTransactionOpen(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');

        $thumbPath = null;
        self::$hook->setAfterVariantStored(function (string $relativePath) use (&$thumbPath): void {
            $thumbPath = IMAGE_THUMB_DIR . '/' . $relativePath;
        });
        self::$hook->setBeforeVariantMove(static function (string $relativePath): void {
            if (str_ends_with($relativePath, '.webp')) {
                throw new RuntimeException('Simulated sample move failure.');
            }
        });

        $this->pdo->beginTransaction();
        try {
            self::assertSame(0, $this->imageProcessingService->processBatch(10));
            self::assertNotNull($thumbPath);
            self::assertFileExists(
                $thumbPath,
                'Moved-variant cleanup must not unlink before the outer transaction commits.',
            );
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        self::assertFileExists($thumbPath, 'An outer rollback must leave the moved variant in place.');
    }

    public function testWorkerUsesCurrentUploaderAccessLevelAtSaveTime(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $uploader = new UserEntity(
            id: null,
            loginName: 'worker-uploader-' . bin2hex(random_bytes(6)),
            password: 'unused',
            displayName: 'Worker Uploader',
            state: 'active',
            registerDate: new DateTime(),
            lastLoginDate: null,
            accessLevel: AccessLevel::WIZARD,
        );
        $this->userService->saveAsNew($uploader);
        $image = $this->createPendingImageFromContent($content, 'png', (int)$uploader->getId());

        $demoted = false;
        self::$hook->setAfterTemporaryVariantStored(function () use ($uploader, &$demoted): void {
            $current = $this->userService->findOneById((int)$uploader->getId());
            self::assertNotNull($current);
            $current->setAccessLevel(AccessLevel::NOVICE);
            $this->userService->update($current);
            $demoted = true;
        });

        self::assertSame(1, $this->imageProcessingService->processBatch(10));
        self::assertTrue($demoted);
        $processed = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($processed);
        self::assertSame(
            ImageStatus::PENDING_REVIEW,
            $processed->getStatus(),
            'The worker must use the uploader access level current at save time.',
        );
    }

    public function testWorkerPreservesConcurrentStatusChangeDuringEncoding(): void
    {
        $content = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $image = $this->createPendingImageFromContent($content, 'png');

        $statusChanged = false;
        self::$hook->setAfterTemporaryVariantStored(function () use ($image, &$statusChanged): void {
            $this->pdo->exec(
                "UPDATE image SET status = '" . ImageStatus::ACCEPTED->value . "' WHERE id = " . (int)$image->getId()
            );
            $statusChanged = true;
        });

        self::assertSame(1, $this->imageProcessingService->processBatch(10));
        self::assertTrue($statusChanged);
        $processed = $this->imageEntityService->findOneById($image->getId());
        self::assertNotNull($processed);
        self::assertSame(
            ImageStatus::ACCEPTED,
            $processed->getStatus(),
            'A status change committed during encoding must survive the worker save.',
        );
    }

    /**
     * The beforeImageDelete hook fires inside deleteById(), while the delete
     * transaction already holds the write lock, so a second-connection variant
     * commit must be blocked there. The race between file collection and the
     * start of that transaction is covered by
     * testRejectCollectsVariantCommittedBeforeDeleteTransaction().
     */
    public function testRejectBlocksVariantCommitBetweenCollectionAndDelete(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $this->userId,
            status: ImageStatus::PENDING_REVIEW,
        );
        $imageId = (int)$image->getId();
        $originalPath = ImageTestUtils::imageFilePath(
            IMAGE_STORAGE_DIR,
            $image->getChecksum() . '.' . $image->getOriginalExtension(),
        );
        ImageTestUtils::writeImageFile(
            IMAGE_STORAGE_DIR,
            $image->getChecksum() . '.' . $image->getOriginalExtension(),
        );
        $thumbFilename = ImageTestUtils::storedFileName('concurrency-thumb');
        $thumbPath = ImageTestUtils::imageFilePath(IMAGE_THUMB_DIR, $thumbFilename);

        $variantCommitBlocked = false;
        self::$hook->setBeforeImageDelete(function (int $deletedId) use (
            $imageId,
            $thumbFilename,
            &$variantCommitBlocked,
        ): void {
            if ($deletedId !== $imageId) {
                return;
            }
            try {
                $this->writer->beginTransaction();
                $statement = $this->writer->prepare(
                    'UPDATE image SET thumb_filename = :thumb WHERE id = :id'
                );
                try {
                    $statement->execute(['thumb' => $thumbFilename, 'id' => $imageId]);
                } finally {
                    $statement->closeCursor();
                }
                $this->writer->commit();
                ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);
            } catch (PDOException $exception) {
                if ($this->writer->inTransaction()) {
                    $this->writer->rollBack();
                }
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $variantCommitBlocked = true;
            }
        });

        self::assertTrue($this->imageReviewService->reject($imageId));
        self::assertTrue(
            $variantCommitBlocked,
            'The reject transaction must block a worker variant commit between file collection and row deletion.',
        );
        $secondEntityService = $this->secondBuilder->getService(ImageEntityService::class);
        self::assertInstanceOf(ImageEntityService::class, $secondEntityService);
        self::assertNull(
            $secondEntityService->findOneById($imageId),
            'After the reject commits, a waiting worker must re-read the row as missing.',
        );
        self::assertNull($this->imageEntityService->findOneById($imageId));
        self::assertFileDoesNotExist($originalPath);
        self::assertFileDoesNotExist(
            $thumbPath,
            'A variant commit that lost the race must not leave an orphaned thumb.',
        );
    }

    /**
     * Runs before the delete transaction begins, so a second connection can
     * commit a variant between a pre-transaction collection and the row
     * deletion. The real implementation collects inside the transaction and
     * removes that variant; a collect-outside-transaction mutation leaves it
     * orphaned.
     */
    public function testRejectCollectsVariantCommittedBeforeDeleteTransaction(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $this->userId,
            status: ImageStatus::PENDING_REVIEW,
        );
        $imageId = (int)$image->getId();
        $originalPath = ImageTestUtils::imageFilePath(
            IMAGE_STORAGE_DIR,
            $image->getChecksum() . '.' . $image->getOriginalExtension(),
        );
        ImageTestUtils::writeImageFile(
            IMAGE_STORAGE_DIR,
            $image->getChecksum() . '.' . $image->getOriginalExtension(),
        );
        $thumbFilename = ImageTestUtils::storedFileName('concurrency-thumb');
        $thumbPath = ImageTestUtils::imageFilePath(IMAGE_THUMB_DIR, $thumbFilename);

        $variantCommitted = false;
        self::$hook->setBeforeTransaction(function () use (
            $imageId,
            $thumbFilename,
            &$variantCommitted,
        ): void {
            if ($variantCommitted) {
                return;
            }
            self::$hook->setBeforeTransaction(null);
            $this->writer->beginTransaction();
            try {
                $statement = $this->writer->prepare(
                    'UPDATE image SET thumb_filename = :thumb WHERE id = :id'
                );
                try {
                    $statement->execute(['thumb' => $thumbFilename, 'id' => $imageId]);
                } finally {
                    $statement->closeCursor();
                }
                $this->writer->commit();
            } catch (Throwable $throwable) {
                if ($this->writer->inTransaction()) {
                    $this->writer->rollBack();
                }
                throw $throwable;
            }
            ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);
            $variantCommitted = true;
        });

        self::assertTrue($this->imageReviewService->reject($imageId));
        self::assertTrue($variantCommitted);
        self::assertNull($this->imageEntityService->findOneById($imageId));
        self::assertFileDoesNotExist($originalPath);
        self::assertFileDoesNotExist(
            $thumbPath,
            'A variant committed before the delete transaction must be collected and removed.',
        );
    }

    public function testWorkerVariantMoveAndRowSaveShareWriteLockWithDeleteCleanup(): void
    {
        $victim = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $this->userId,
            status: ImageStatus::ACCEPTED,
            deletedAt: new DateTime('2026-01-01 00:00:00'),
        );
        $workerImage = $this->createPendingImageFromContent(
            file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png'),
            'png',
        );
        $secondPdo = $this->secondBuilder->getService(PDO::class);
        $secondReview = $this->secondBuilder->getService(ImageReviewService::class);
        self::assertInstanceOf(PDO::class, $secondPdo);
        self::assertInstanceOf(ImageReviewService::class, $secondReview);

        $blocked = false;
        $thumbPath = null;
        self::$hook->setAfterVariantStored(function (string $relativePath) use (
            &$blocked,
            &$thumbPath,
            $victim,
            $secondPdo,
            $secondReview,
        ): void {
            $thumbFilename = basename($relativePath);
            $thumbPath = IMAGE_THUMB_DIR . '/' . $relativePath;
            try {
                $this->setImageThumbFilename($secondPdo, $victim->getId(), $thumbFilename);
                $secondReview->deleteQueued($victim->getId(), $this->userId);
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $blocked = true;
            }
        });

        self::assertSame(1, $this->imageProcessingService->processBatch(10));
        self::assertTrue(
            $blocked,
            'The worker must hold the write lock while moving variants and saving filenames.',
        );

        $this->setImageThumbFilename($secondPdo, $victim->getId(), basename((string)$thumbPath));
        self::assertTrue($secondReview->deleteQueued($victim->getId(), $this->userId));
        self::assertNull($this->imageEntityService->findOneById($victim->getId()));
        self::assertNotNull($thumbPath);
        self::assertFileExists($thumbPath);

        $processed = $this->imageEntityService->findOneById($workerImage->getId());
        self::assertNotNull($processed);
        self::assertSame(basename((string)$thumbPath), $processed->getThumbFilename());
    }

    public function testWorkerOriginalCleanupDoesNotUnlinkInFlightUpload(): void
    {
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $checksum = hash('sha256', $imageData);
        $originalPath = IMAGE_STORAGE_DIR . '/' . $checksum . '.png';
        $secondWorker = $this->secondBuilder->getService(ImageProcessingService::class);
        self::assertInstanceOf(ImageProcessingService::class, $secondWorker);

        $workerRan = false;
        self::$hook->setAfterOriginalStored(function () use ($secondWorker, &$workerRan): void {
            $workerRan = true;
            $secondWorker->processBatch(1);
        });

        $entity = $this->imageUploadService->upload($imageData, ImageType::PNG, $this->userId);

        self::assertTrue($workerRan);
        self::assertNotNull($this->imageEntityService->findOneById($entity->getId()));
        self::assertFileExists($originalPath, 'Worker cleanup must not unlink an in-flight upload original.');
    }

    public function testFailedUploadCleanupDoesNotUnlinkConcurrentUploadOriginal(): void
    {
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $checksum = hash('sha256', $imageData);
        $extension = ImageType::PNG->getFileExtension();
        $originalPath = IMAGE_STORAGE_DIR . '/' . $checksum . '.' . $extension;
        self::assertFileDoesNotExist($originalPath);

        $referenceCheckRan = false;
        $referenceCheckHeldWriteLock = false;
        self::$hook->setAfterOriginalReferenceCheck(function () use (
            $checksum,
            $extension,
            &$referenceCheckRan,
            &$referenceCheckHeldWriteLock,
        ): void {
            $referenceCheckRan = true;
            try {
                $this->insertConcurrentImageByChecksum($checksum, $extension);
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $referenceCheckHeldWriteLock = true;
            }
        });

        $cleanupHeldWriteLock = false;
        self::$hook->setBeforeDeleteFile(function (string $path) use (
            $checksum,
            $extension,
            $originalPath,
            &$cleanupHeldWriteLock,
        ): void {
            if ($path !== $originalPath) {
                return;
            }
            try {
                $this->insertConcurrentImageByChecksum($checksum, $extension);
            } catch (PDOException $exception) {
                if (!str_contains($exception->getMessage(), 'database is locked')) {
                    throw $exception;
                }
                $cleanupHeldWriteLock = true;
            }
        });

        $this->failAuditWrites();
        try {
            $this->imageUploadService->upload($imageData, ImageType::PNG, $this->userId);
            self::fail('The upload must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the upload transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertTrue(
            $referenceCheckRan,
            'Failed-upload cleanup must run its reference check inside the cleanup transaction.',
        );
        self::assertTrue(
            $referenceCheckHeldWriteLock,
            'The failed-upload reference check must hold the SQLite write lock.',
        );
        self::assertTrue(
            $cleanupHeldWriteLock,
            'Failed-upload cleanup must hold the SQLite write lock through the unlink.',
        );

        // The cleanup acquired the lock first, so the concurrent upload commits
        // its row and writes the original again after cleanup releases the lock.
        $concurrentId = $this->insertConcurrentImageByChecksum($checksum, $extension);

        self::assertNotNull($this->imageEntityService->findOneById($concurrentId));
        self::assertFileExists($originalPath, 'Cleanup must not remove an original written by the concurrent upload.');
    }

    private function queueConcurrentImage(int $imageId): void
    {
        $this->writer->exec(
            'UPDATE image SET deleted_at = ' . $this->writer->quote(date('Y-m-d H:i:s'))
            . ' WHERE id = ' . $imageId
        );
    }

    private function setImageThumbFilename(PDO $pdo, int $imageId, string $thumbFilename): void
    {
        $pdo->exec(
            'UPDATE image SET thumb_filename = ' . $pdo->quote($thumbFilename)
            . ' WHERE id = ' . $imageId
        );
    }

    private function assertConcurrentInsertBlocked(ImageEntity $image, bool &$blocked): void
    {
        try {
            $this->insertConcurrentImage($image, includeVariants: false);
        } catch (PDOException $exception) {
            if (!str_contains($exception->getMessage(), 'database is locked')) {
                throw $exception;
            }
            $blocked = true;
        }
    }

    private function createSecondServiceBuilder(): ServiceBuilder
    {
        $configuration = self::createTestServiceConfiguration();
        $configuration->addService(
            new Service(
                identifier: PDO::class,
                class: DatabaseConnection::class,
                parameters: ['dsn' => 'sqlite:' . self::$databaseFile],
            ),
            true,
        );
        $builder = new ServiceBuilder($configuration, new ServiceRegistry());
        $pdo = $builder->getService(PDO::class);
        self::assertInstanceOf(PDO::class, $pdo);
        $pdo->exec('PRAGMA busy_timeout = 0');
        return $builder;
    }

    private function createPendingImageFromContent(
        string $content,
        string $extension,
        ?int $userId = null,
    ): ImageEntity
    {
        $checksum = hash('sha256', $content);
        ImageTestUtils::writeImageFile(IMAGE_STORAGE_DIR, $checksum . '.' . $extension, $content);
        $entity = new ImageEntity(
            id: null,
            userId: $userId ?? $this->userId,
            uploadDate: new DateTime(),
            status: ImageStatus::PENDING,
            checksum: $checksum,
            originalExtension: $extension,
        );
        $this->imageEntityService->saveAsNew($entity);
        return $entity;
    }

    private function thumbnailName(string $originalContent): string
    {
        $image = imagecreatefromstring($originalContent);
        self::assertNotFalse($image);
        $thumb = ImageResizer::resizeToFit($image, 512, 512);
        ob_start();
        $encoded = imageavif($thumb, null, 66);
        $content = (string)ob_get_clean();
        self::assertTrue($encoded);
        self::assertNotSame('', $content);
        return hash('sha256', $content) . '.avif';
    }

    private function createImageWithFiles(ImageStatus $status = ImageStatus::ACCEPTED): ImageEntity
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $this->userId,
            status: $status,
            thumbFilename: ImageTestUtils::storedFileName('concurrency-image-thumb'),
            sampleFilename: ImageTestUtils::storedFileName('concurrency-image-sample'),
            downloadFilename: ImageTestUtils::storedFileName('concurrency-image-download'),
        );
        foreach ($this->imageFileDescriptors($image) as [$baseDir, $fileName]) {
            ImageTestUtils::writeImageFile($baseDir, $fileName);
        }
        return $image;
    }

    /** @return list<string> */
    private function imageFiles(ImageEntity $image): array
    {
        $files = [];
        foreach ($this->imageFileDescriptors($image) as [$baseDir, $fileName]) {
            $files[] = ImageTestUtils::imageFilePath($baseDir, $fileName);
        }
        return $files;
    }

    /** @return list<array{0: string, 1: string}> */
    private function imageFileDescriptors(ImageEntity $image): array
    {
        $files = [
            [IMAGE_STORAGE_DIR, $image->getChecksum() . '.' . $image->getOriginalExtension()],
        ];
        foreach ([
            IMAGE_THUMB_DIR => $image->getThumbFilename(),
            IMAGE_SAMPLE_DIR => $image->getSampleFilename(),
            IMAGE_DOWNLOAD_DIR => $image->getDownloadFilename(),
        ] as $baseDir => $fileName) {
            if ($fileName !== null) {
                $files[] = [$baseDir, $fileName];
            }
        }
        return $files;
    }

    private function insertConcurrentImage(ImageEntity $image, bool $includeVariants = true): int
    {
        return $this->insertConcurrentImageByChecksum(
            $image->getChecksum(),
            $image->getOriginalExtension(),
            $includeVariants ? $image->getThumbFilename() : null,
            $includeVariants ? $image->getSampleFilename() : null,
            $includeVariants ? $image->getDownloadFilename() : null,
        );
    }

    private function insertConcurrentImageByChecksum(
        string  $checksum,
        string  $extension,
        ?string $thumbFilename = null,
        ?string $sampleFilename = null,
        ?string $downloadFilename = null,
    ): int {
        $this->writer->beginTransaction();
        try {
            $statement = $this->writer->prepare(
                'INSERT INTO image (
                    user_id, upload_date, status, checksum, original_extension,
                    thumb_filename, sample_filename, download_filename,
                    width, height, format, file_size, deleted_at
                 ) VALUES (
                    :user_id, :upload_date, :status, :checksum, :original_extension,
                    :thumb_filename, :sample_filename, :download_filename,
                    100, 50, :format, 1234, NULL
                 )'
            );
            try {
                $statement->execute([
                    'user_id' => $this->userId,
                    'upload_date' => date('Y-m-d H:i:s'),
                    'status' => ImageStatus::PENDING->value,
                    'checksum' => $checksum,
                    'original_extension' => $extension,
                    'thumb_filename' => $thumbFilename,
                    'sample_filename' => $sampleFilename,
                    'download_filename' => $downloadFilename,
                    'format' => $extension,
                ]);
            } finally {
                $statement->closeCursor();
            }
            $id = (int)$this->writer->lastInsertId();

            ImageTestUtils::writeImageFile(IMAGE_STORAGE_DIR, $checksum . '.' . $extension);
            foreach ([
                IMAGE_THUMB_DIR => $thumbFilename,
                IMAGE_SAMPLE_DIR => $sampleFilename,
                IMAGE_DOWNLOAD_DIR => $downloadFilename,
            ] as $baseDir => $fileName) {
                if ($fileName !== null) {
                    ImageTestUtils::writeImageFile($baseDir, $fileName);
                }
            }

            $this->writer->commit();
            return $id;
        } catch (Throwable $throwable) {
            if ($this->writer->inTransaction()) {
                $this->writer->rollBack();
            }
            throw $throwable;
        }
    }

    private function failAuditWrites(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );
    }
}
