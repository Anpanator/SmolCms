<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Image\ImageType;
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
use SmolCms\TestUtils\TestServices\QueryCountingPdo;
use SmolCms\TestUtils\TestServices\UploadAllowingImageUploadValidator;

/**
 * Proves the upload pipeline reads, hashes, type-detects, and decodes each file
 * at most once across success, duplicate, unreadable, and mixed batches.
 */
class ImageUploadSinglePassTest extends FunctionalTestCase
{
    private const string TEST_FILES = ROOT_DIR . '/tests/TestUtils/TestFiles';

    #[Autowire]
    private ImageUploadService $imageUploadService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private PDO $pdo;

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
                identifier: PDO::class,
                class: QueryCountingPdo::class,
                parameters: ['sqlite::memory:'],
            ),
            new Service(
                identifier: ImageUploadValidator::class,
                class: UploadAllowingImageUploadValidator::class,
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
        $this->loginUser('single-pass-uploader', 'Single Pass Uploader');
        $userData = $this->sessionService->getUserData();
        self::assertNotNull($userData);
        $this->userId = $userData->id;
        ImageTestUtils::cleanImageDirs();
        $this->resetCounters();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ImageTestUtils::cleanImageDirs();
    }

    public function testSuccessfulBatchProcessesEveryFileOnce(): void
    {
        $files = [
            $this->uploadedFile('first.png', 'image.png'),
            $this->uploadedFile('second.jpg', 'image.jpg'),
        ];

        $result = $this->imageUploadService->uploadBatch($files, $this->userId);

        self::assertTrue($result->isSuccess());
        self::assertCount(2, $result->images);
        $this->assertPipelineCounts(reads: 2, detections: 2, decodes: 2);
        self::assertSame(2, $this->countChecksumLookups());
        self::assertCount(2, $this->imageEntityService->findByStatus(ImageStatus::PENDING));
    }

    public function testDuplicateAgainstStoredImageIsRejectedBeforeDecoding(): void
    {
        $file = $this->uploadedFile('first.png', 'image.png');
        self::assertTrue($this->imageUploadService->uploadBatch([$file], $this->userId)->isSuccess());
        $this->resetCounters();

        $result = $this->imageUploadService->uploadBatch([$file], $this->userId);

        self::assertSame(ImageUploadFailure::DUPLICATE, $result->failure);
        self::assertSame([], $result->images);
        $this->assertPipelineCounts(reads: 1, detections: 1, decodes: 0);
        self::assertSame(1, $this->countChecksumLookups());
        self::assertCount(1, $this->imageEntityService->findByStatus(ImageStatus::PENDING));
    }

    public function testBatchWithOneStoredDuplicateWritesNothingAndDecodesNothing(): void
    {
        $storedFile = $this->uploadedFile('stored.png', 'image.png');
        self::assertTrue($this->imageUploadService->uploadBatch([$storedFile], $this->userId)->isSuccess());
        $this->resetCounters();

        $newFile = $this->uploadedFile('new.jpg', 'image.jpg');
        $result = $this->imageUploadService->uploadBatch([$newFile, $storedFile], $this->userId);

        self::assertSame(ImageUploadFailure::DUPLICATE, $result->failure);
        self::assertSame([], $result->images);
        $this->assertPipelineCounts(reads: 2, detections: 2, decodes: 0);
        self::assertCount(1, $this->imageEntityService->findByStatus(ImageStatus::PENDING));
        self::assertFileDoesNotExist(
            IMAGE_STORAGE_DIR . '/' . hash(
                'sha256',
                (string)file_get_contents(self::TEST_FILES . '/image.jpg'),
            ) . '.jpeg',
        );
    }

    public function testSameFileTwiceInOneBatchIsRejectedBeforeDecoding(): void
    {
        $file = $this->uploadedFile('same.png', 'image.png');

        $result = $this->imageUploadService->uploadBatch([$file, $file], $this->userId);

        self::assertSame(ImageUploadFailure::DUPLICATE, $result->failure);
        self::assertSame([], $result->images);
        // The second copy must be read to hash it; type detection and decoding
        // stop at the within-batch duplicate.
        $this->assertPipelineCounts(reads: 2, detections: 1, decodes: 0);
        self::assertSame(0, $this->countChecksumLookups());
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
    }

    public function testUnreadableFileIsRejectedWithoutDetectingOrDecoding(): void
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
        $this->assertPipelineCounts(reads: 1, detections: 0, decodes: 0);
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
    }

    public function testMixedBatchWithUnreadableFileWritesNothingAndDoesNotDecodeTheValidFile(): void
    {
        $files = [
            $this->uploadedFile('valid.png', 'image.png'),
            new UploadedFile('missing.jpg', self::TEST_FILES . '/does-not-exist.jpg', 1024, UPLOAD_ERR_OK),
        ];

        $result = $this->imageUploadService->uploadBatch($files, $this->userId);

        self::assertSame(ImageUploadFailure::UNREADABLE, $result->failure);
        self::assertSame([], $result->images);
        // Prevalidation reads and detects the valid file, but decoding starts
        // only after the whole batch passed the byte/type checks.
        $this->assertPipelineCounts(reads: 2, detections: 1, decodes: 0);
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
        self::assertFileDoesNotExist(
            IMAGE_STORAGE_DIR . '/' . hash(
                'sha256',
                (string)file_get_contents(self::TEST_FILES . '/image.png'),
            ) . '.png',
        );
    }

    public function testSingleUploadHashesAndDecodesOnce(): void
    {
        $content = (string)file_get_contents(self::TEST_FILES . '/image.png');

        $entity = $this->imageUploadService->upload($content, ImageType::PNG, $this->userId);

        self::assertSame(hash('sha256', $content), $entity->getChecksum());
        $this->assertPipelineCounts(reads: 0, detections: 0, decodes: 1);
        self::assertSame(2, $this->countChecksumLookups());
        self::assertFileExists(IMAGE_STORAGE_DIR . '/' . $entity->getChecksum() . '.png');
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

    private function resetCounters(): void
    {
        $this->fileSystemCallCounter->reset();
        $this->imagePipelineCallCounter->reset();
        self::assertInstanceOf(QueryCountingPdo::class, $this->pdo);
        $this->pdo->resetQueries();
    }

    private function countChecksumLookups(): int
    {
        self::assertInstanceOf(QueryCountingPdo::class, $this->pdo);
        return $this->pdo->countQueries('/checksum IN \(/');
    }

    private function assertPipelineCounts(int $reads, int $detections, int $decodes): void
    {
        self::assertSame($reads, $this->fileSystemCallCounter->readFileCalls, 'upload content reads');
        self::assertSame($detections, $this->imagePipelineCallCounter->typeDetections, 'type detections');
        self::assertSame($decodes, $this->imagePipelineCallCounter->decodes, 'image decodes');
    }
}
