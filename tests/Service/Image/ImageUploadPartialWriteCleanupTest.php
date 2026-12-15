<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use RuntimeException;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Upload\UploadedFile;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Validation\ImageUploadValidator;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\TestServices\OriginalWriteFailureHook;
use SmolCms\TestUtils\TestServices\ThrowingAfterWriteImageStorageService;
use SmolCms\TestUtils\TestServices\UploadAllowingImageUploadValidator;

/**
 * Storage can complete a content-addressed original write and then fail. The
 * upload transaction rolls back the row, tag link, and audit entry, and the
 * cleanup must also remove the file written by the failed call.
 */
class ImageUploadPartialWriteCleanupTest extends FunctionalTestCase
{
    use AssertThrowsTrait;

    private const string TEST_FILES = ROOT_DIR . '/tests/TestUtils/TestFiles';

    #[Autowire]
    private ImageUploadService $imageUploadService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private OriginalWriteFailureHook $originalWriteFailureHook;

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
            new Service(
                identifier: OriginalWriteFailureHook::class,
            ),
            new Service(
                identifier: ImageStorageService::class,
                class: ThrowingAfterWriteImageStorageService::class,
                parameters: [
                    IMAGE_STORAGE_DIR,
                    FileSystemAccessService::class,
                    OriginalWriteFailureHook::class,
                ],
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loginUser('partial-write-uploader', 'Partial Write Uploader');
        $userData = $this->sessionService->getUserData();
        self::assertNotNull($userData);
        $this->userId = $userData->id;
        ImageTestUtils::cleanImageDirs();
        $this->originalWriteFailureHook->calls = 0;
        $this->originalWriteFailureHook->throwOnCall = 0;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ImageTestUtils::cleanImageDirs();
    }

    public function testSingleUploadRemovesAnOriginalWrittenBeforeStorageThrew(): void
    {
        $content = (string)file_get_contents(self::TEST_FILES . '/image.png');
        $checksum = hash('sha256', $content);
        $this->originalWriteFailureHook->throwOnCall = 1;

        $this->assertThrows(
            RuntimeException::class,
            fn() => $this->imageUploadService->upload($content, ImageType::PNG, $this->userId),
        );

        self::assertSame(1, $this->originalWriteFailureHook->calls);
        self::assertFileDoesNotExist(IMAGE_STORAGE_DIR . '/' . $checksum . '.png');
        $this->assertNoUploadedStateLeftBehind();
    }

    public function testBatchRemovesEveryOriginalWhenALaterStorageWriteThrows(): void
    {
        $pngContent = (string)file_get_contents(self::TEST_FILES . '/image.png');
        $jpegContent = (string)file_get_contents(self::TEST_FILES . '/image.jpg');
        $pngChecksum = hash('sha256', $pngContent);
        $jpegChecksum = hash('sha256', $jpegContent);
        $this->originalWriteFailureHook->throwOnCall = 2;

        $files = [
            $this->uploadedFile('first.png', 'image.png'),
            $this->uploadedFile('second.jpg', 'image.jpg'),
        ];
        $this->assertThrows(
            RuntimeException::class,
            fn() => $this->imageUploadService->uploadBatch($files, $this->userId),
        );

        self::assertSame(2, $this->originalWriteFailureHook->calls);
        // The first write completed and the second wrote before throwing; both
        // rows roll back, so both originals must be gone.
        self::assertFileDoesNotExist(IMAGE_STORAGE_DIR . '/' . $pngChecksum . '.png');
        self::assertFileDoesNotExist(IMAGE_STORAGE_DIR . '/' . $jpegChecksum . '.jpeg');
        $this->assertNoUploadedStateLeftBehind();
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

    private function assertNoUploadedStateLeftBehind(): void
    {
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
        self::assertSame(0, $this->tagService->getUsageCount('tagme'));
        $uploadAuditContexts = $this->auditLogQueryService->getRecentEntriesForUser($this->userId, 20)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::IMAGE_UPLOADED->value)
            |> array_values(...);
        self::assertSame([], $uploadAuditContexts);
    }
}
