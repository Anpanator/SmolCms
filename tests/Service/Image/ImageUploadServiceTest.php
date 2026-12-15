<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use GdImage;
use PDO;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Exception\DuplicateImageException;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Tag\TagService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;

class ImageUploadServiceTest extends FunctionalTestCase
{
    #[Autowire]
    private ImageUploadService $imageUploadService;
    #[Autowire]
    private ImageEntityService $imageEntityService;
    #[Autowire]
    private SessionService $sessionService;
    #[Autowire]
    private PDO $pdo;
    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;
    #[Autowire]
    private TagService $tagService;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loginUser('image-uploader', 'Image Uploader');
        $userData = $this->sessionService->getUserData();
        self::assertNotNull($userData);
        $this->userId = $userData->id;
        ImageTestUtils::cleanImageDirs();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ImageTestUtils::cleanImageDirs();
    }

    public function testUpload_storesOriginalBytesAndCreatesPendingRecord(): void
    {
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');

        $entity = $this->imageUploadService->upload($imageData, ImageType::PNG, $this->userId);

        self::assertNotNull($entity->getId());
        self::assertSame(ImageStatus::PENDING, $entity->getStatus());
        self::assertSame('png', $entity->getOriginalExtension());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $entity->getChecksum());
        self::assertSame('png', $entity->getFormat());
        self::assertNull($entity->getThumbFilename());
        self::assertNull($entity->getSampleFilename());
        self::assertNull($entity->getDownloadFilename());
        [$expectedWidth, $expectedHeight] = getimagesize(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        self::assertSame($expectedWidth, $entity->getWidth());
        self::assertSame($expectedHeight, $entity->getHeight());

        // Stored originals are flat: <IMAGE_STORAGE_DIR>/<checksum>.png
        $filePath = IMAGE_STORAGE_DIR . '/' . $entity->getChecksum() . '.png';
        self::assertFileExists($filePath);
        $storedContent = file_get_contents($filePath);
        self::assertSame($imageData, $storedContent);
        self::assertSame(hash('sha256', $imageData), $entity->getChecksum());
        self::assertSame(strlen($imageData), $entity->getFileSize());
        self::assertInstanceOf(GdImage::class, imagecreatefromstring($storedContent));
    }

    public function testUpload_assignsTheLoggedInUser(): void
    {
        $userData = $this->sessionService->getUserData();
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.jpg');

        $entity = $this->imageUploadService->upload($imageData, ImageType::JPEG, $this->userId);

        self::assertSame($userData->id, $entity->getUserId());
    }

    public function testUpload_withoutAuthenticatedUser_throwsException(): void
    {
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Cannot upload an image without an authenticated user.');

        $this->imageUploadService->upload($imageData, ImageType::PNG, 0);
    }

    public function testUpload_roundTripsThroughTheDatabase(): void
    {
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');

        $entity = $this->imageUploadService->upload($imageData, ImageType::PNG, $this->userId);

        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);
        self::assertSame($entity->getChecksum(), $reloaded->getChecksum());
        self::assertSame($entity->getUserId(), $reloaded->getUserId());
        self::assertSame(ImageStatus::PENDING, $reloaded->getStatus());
        self::assertSame(
            $entity->getUploadDate()->format('Y-m-d H:i:s'),
            $reloaded->getUploadDate()->format('Y-m-d H:i:s')
        );
        $pending = $this->imageEntityService->findByStatus(ImageStatus::PENDING);
        self::assertContains($entity->getId(), array_map(
            static fn(ImageEntity $pendingEntity) => $pendingEntity->getId(),
            $pending
        ));
    }

    public function testUpload_sameImageTwice_throwsDuplicateImageExceptionWithoutStoringIt(): void
    {
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $first = $this->imageUploadService->upload($imageData, ImageType::PNG, $this->userId);

        $this->expectException(DuplicateImageException::class);
        $this->expectExceptionMessageIsOrContains('already been uploaded');
        try {
            $this->imageUploadService->upload($imageData, ImageType::PNG, $this->userId);
        } finally {
            self::assertCount(1, $this->imageEntityService->findByStatus(ImageStatus::PENDING));
            self::assertSame(
                hash('sha256', $imageData),
                $this->imageEntityService->findOneById($first->getId())?->getChecksum()
            );
            self::assertFileExists(IMAGE_STORAGE_DIR . '/' . $first->getChecksum() . '.png');
        }
    }

    public function testHasDuplicateChecksum_isTrueForAnyExistingImageWithTheSameBytes(): void
    {
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.jpg');
        $checksum = hash('sha256', $imageData);

        self::assertFalse($this->imageUploadService->hasDuplicateChecksum($checksum));
        $this->imageUploadService->upload($imageData, ImageType::JPEG, $this->userId);
        self::assertTrue($this->imageUploadService->hasDuplicateChecksum($checksum));
    }

    public function testUpload_recordsImageUploadedAuditForDirectServiceCall(): void
    {
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');

        $entity = $this->imageUploadService->upload($imageData, ImageType::PNG, $this->userId);

        $entries = $this->auditLogQueryService->getRecentEntriesForUser($this->userId, 20)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === AuditActionType::IMAGE_UPLOADED->value
                    && $entry['context'] === 'image_id=' . $entity->getId(),
            )
            |> array_values(...);
        self::assertCount(1, $entries);
    }

    public function testUpload_rollsBackImageAndAuditWhenAuditWriteFails(): void
    {
        $imageData = file_get_contents(ROOT_DIR . '/tests/TestUtils/TestFiles/image.png');
        $storedPath = IMAGE_STORAGE_DIR . '/' . hash('sha256', $imageData) . '.png';
        self::assertFileDoesNotExist($storedPath);
        $this->failAuditWrites();

        try {
            $this->imageUploadService->upload($imageData, ImageType::PNG, $this->userId);
            self::fail('The upload must fail when its audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the upload transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
        self::assertSame(0, $this->tagService->getUsageCount('tagme'));
        self::assertFileDoesNotExist($storedPath, 'A failed upload must not leave its stored original behind.');
        $entries = $this->auditLogQueryService->getRecentEntriesForUser($this->userId, 20)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::IMAGE_UPLOADED->value)
            |> array_values(...);
        self::assertSame([], $entries);
    }

    private function failAuditWrites(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );
    }
}
