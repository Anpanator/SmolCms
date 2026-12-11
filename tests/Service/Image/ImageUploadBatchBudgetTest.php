<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Upload\ImageUploadFailure;
use SmolCms\Data\Upload\UploadedFile;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Validation\ImageUploadValidator;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\TestServices\UploadAllowingImageUploadValidator;

/**
 * The validator only sees reported sizes; the upload service must also enforce
 * the budget from the bytes actually read. This class registers the validator
 * stub with a one-byte budget so a normal image fixture exceeds it.
 */
class ImageUploadBatchBudgetTest extends FunctionalTestCase
{
    private const string TEST_FILES = ROOT_DIR . '/tests/TestUtils/TestFiles';

    #[Autowire]
    private ImageUploadService $imageUploadService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private SessionService $sessionService;

    private int $userId;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: ImageUploadValidator::class,
                class: UploadAllowingImageUploadValidator::class,
                parameters: [1],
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
        $this->loginUser('batch-budget-uploader', 'Batch Budget Uploader');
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

    public function testUploadBatchRejectsActualBytesOverTheBudget(): void
    {
        $path = self::TEST_FILES . '/image.jpg';
        $file = new UploadedFile('test.jpg', $path, 1, UPLOAD_ERR_OK);
        self::assertGreaterThan(1, filesize($path));

        $result = $this->imageUploadService->uploadBatch([$file], $this->userId);

        self::assertSame(ImageUploadFailure::TOO_LARGE, $result->failure);
        self::assertSame([], $result->images);
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
        self::assertFileDoesNotExist(
            IMAGE_STORAGE_DIR . '/' . hash('sha256', (string)file_get_contents($path)) . '.jpeg',
        );
    }

    public function testUploadBatchRejectsAnUnreadableTempFile(): void
    {
        $file = new UploadedFile(
            'missing.jpg',
            self::TEST_FILES . '/does-not-exist.jpg',
            1024,
            UPLOAD_ERR_OK,
        );

        $result = $this->imageUploadService->uploadBatch([$file], $this->userId);

        self::assertSame(ImageUploadFailure::UNREADABLE, $result->failure);
        self::assertSame([], $result->images);
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
    }
}
