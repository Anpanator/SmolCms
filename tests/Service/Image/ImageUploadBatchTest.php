<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Upload\ImageUploadFailure;
use SmolCms\Data\Upload\UploadedFile;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Validation\ImageUploadValidator;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\TestServices\UploadAllowingImageUploadValidator;

class ImageUploadBatchTest extends FunctionalTestCase
{
    private const string TEST_FILES = ROOT_DIR . '/tests/TestUtils/TestFiles';

    #[Autowire]
    private ImageUploadService $imageUploadService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    private int $userId;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: ImageUploadValidator::class,
                class: UploadAllowingImageUploadValidator::class,
            ),
            new Service(
                identifier: FileSystemAccessService::class,
                parameters: [...FS_APP_LEVEL_WHITELIST, self::TEST_FILES],
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loginUser('batch-uploader', 'Batch Uploader');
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

    public function testUploadBatchStoresEveryFileAndWritesOneAuditEntryPerImage(): void
    {
        $files = [
            $this->uploadedFile('first.png', 'image.png'),
            $this->uploadedFile('second.jpg', 'image.jpg'),
        ];

        $result = $this->imageUploadService->uploadBatch($files, $this->userId);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->failure);
        self::assertCount(2, $result->images);
        $extensions = array_map(
            static fn($image) => $image->getOriginalExtension(),
            $result->images,
        );
        sort($extensions);
        self::assertSame(['jpeg', 'png'], $extensions);
        self::assertCount(2, $this->imageEntityService->findByStatus(ImageStatus::PENDING));

        $uploadedAuditContexts = [];
        foreach ($result->images as $image) {
            $storedPath = IMAGE_STORAGE_DIR . '/' . $image->getChecksum() . '.' . $image->getOriginalExtension();
            self::assertFileExists($storedPath);
            self::assertSame($image->getChecksum(), hash('sha256', (string)file_get_contents($storedPath)));
            $uploadedAuditContexts[] = 'image_id=' . $image->getId();
        }
        $actualContexts = $this->imageUploadAuditContexts();
        sort($uploadedAuditContexts);
        sort($actualContexts);
        self::assertSame($uploadedAuditContexts, $actualContexts);
    }

    public function testUploadBatchWritesTheSameAuditEntryAsTheHttpPathWithoutAController(): void
    {
        $result = $this->imageUploadService->uploadBatch(
            [$this->uploadedFile('single.png', 'image.png')],
            $this->userId,
        );

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $result->images);
        self::assertSame(
            ['image_id=' . $result->images[0]->getId()],
            $this->imageUploadAuditContexts(),
        );
    }

    public function testUploadBatchRejectsADuplicateBeforeStoringAnything(): void
    {
        $file = $this->uploadedFile('first.png', 'image.png');
        self::assertTrue($this->imageUploadService->uploadBatch([$file], $this->userId)->isSuccess());

        $duplicate = $this->imageUploadService->uploadBatch([$file], $this->userId);

        self::assertSame(ImageUploadFailure::DUPLICATE, $duplicate->failure);
        self::assertSame([], $duplicate->images);
        self::assertCount(1, $this->imageEntityService->findByStatus(ImageStatus::PENDING));
    }

    public function testUploadBatchRejectsTheSameFileTwiceInOneBatch(): void
    {
        $file = $this->uploadedFile('same.png', 'image.png');

        $result = $this->imageUploadService->uploadBatch([$file, $file], $this->userId);

        self::assertSame(ImageUploadFailure::DUPLICATE, $result->failure);
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
        self::assertFileDoesNotExist(
            IMAGE_STORAGE_DIR . '/' . hash('sha256', (string)file_get_contents($file->tempPath)) . '.png',
        );
    }

    public function testUploadBatchRejectsAnUnknownImageType(): void
    {
        $file = $this->uploadedFile('notes.txt', 'forbidden.txt');

        $result = $this->imageUploadService->uploadBatch([$file], $this->userId);

        self::assertSame(ImageUploadFailure::INVALID_FILE, $result->failure);
        self::assertSame([], $result->images);
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
    }

    public function testUploadBatchWithoutAnAuthenticatedUserThrows(): void
    {
        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessageIsOrContains('Cannot upload an image without an authenticated user.');

        $this->imageUploadService->uploadBatch(
            [$this->uploadedFile('single.png', 'image.png')],
            0,
        );
    }

    private function uploadedFile(string $clientName, string $fixture): UploadedFile
    {
        $path = self::TEST_FILES . '/' . $fixture;

        return new UploadedFile(
            clientName: $clientName,
            tempPath: $path,
            size: (int)filesize($path),
            errorCode: UPLOAD_ERR_OK,
        );
    }

    /** @return list<string> */
    private function imageUploadAuditContexts(): array
    {
        $entries = array_values(array_filter(
            $this->auditLogQueryService->getRecentEntriesForUser($this->userId, 20),
            static fn(array $entry): bool => $entry['actionType'] === AuditActionType::IMAGE_UPLOADED->value,
        ));

        return array_map(static fn(array $entry): string => $entry['context'], $entries);
    }
}
