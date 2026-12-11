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
use SmolCms\Service\Image\AvifImageTypeDetector;
use SmolCms\Service\Image\GdImageProcessor;
use SmolCms\Service\Image\ImageProcessorFacade;
use SmolCms\Service\Image\ImageTypeDetectionFacade;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Image\JpegImageTypeDetector;
use SmolCms\Service\Image\PngImageTypeDetector;
use SmolCms\Service\Image\WebpImageTypeDetector;
use SmolCms\Service\Validation\ImageUploadValidator;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\TestServices\CountingFileSystemAccessService;
use SmolCms\TestUtils\TestServices\CountingImageProcessorFacade;
use SmolCms\TestUtils\TestServices\CountingImageTypeDetectionFacade;
use SmolCms\TestUtils\TestServices\FileSystemCallCounter;
use SmolCms\TestUtils\TestServices\ImagePipelineCallCounter;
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

    #[Autowire]
    private FileSystemCallCounter $fileSystemCallCounter;

    #[Autowire]
    private ImagePipelineCallCounter $imagePipelineCallCounter;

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
                identifier: FileSystemCallCounter::class,
            ),
            new Service(
                identifier: FileSystemAccessService::class,
                class: CountingFileSystemAccessService::class,
                parameters: [FileSystemCallCounter::class, ...FS_APP_LEVEL_WHITELIST, self::TEST_FILES],
            ),
            new Service(
                identifier: ImagePipelineCallCounter::class,
            ),
            new Service(
                identifier: ImageTypeDetectionFacade::class,
                class: CountingImageTypeDetectionFacade::class,
                parameters: [
                    ImagePipelineCallCounter::class,
                    PngImageTypeDetector::class,
                    JpegImageTypeDetector::class,
                    AvifImageTypeDetector::class,
                    WebpImageTypeDetector::class,
                ],
            ),
            new Service(
                identifier: ImageProcessorFacade::class,
                class: CountingImageProcessorFacade::class,
                parameters: [
                    ImagePipelineCallCounter::class,
                    GdImageProcessor::class . '.png',
                    GdImageProcessor::class . '.jpeg',
                    GdImageProcessor::class . '.avif',
                    GdImageProcessor::class . '.webp',
                ],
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
        $this->fileSystemCallCounter->reset();
        $this->imagePipelineCallCounter->reset();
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
        self::assertSame(1, $this->fileSystemCallCounter->readFileCalls);
        self::assertSame(0, $this->imagePipelineCallCounter->typeDetections);
        self::assertSame(0, $this->imagePipelineCallCounter->decodes);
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
        self::assertSame(1, $this->fileSystemCallCounter->readFileCalls);
        self::assertSame(0, $this->imagePipelineCallCounter->typeDetections);
        self::assertSame(0, $this->imagePipelineCallCounter->decodes);
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
    }
}
