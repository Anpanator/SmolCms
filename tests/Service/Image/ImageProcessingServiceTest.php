<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use GdImage;
use InvalidArgumentException;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageDimensions;
use SmolCms\Service\Image\ImagePathLayout;
use SmolCms\Service\Image\ImageProcessingPolicy;
use SmolCms\Service\Image\ImageProcessingService;
use SmolCms\Service\Image\ImageReviewService;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\TestLogFiles;
use SmolCms\TestUtils\UserFixtureTrait;

class ImageProcessingServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    private const string TEST_BASE_DIR = '/private/upload/test-image-processing';

    #[Autowire]
    private ImageProcessingService $testee;
    #[Autowire]
    private ImageEntityService $imageEntityService;
    #[Autowire]
    private UserService $userService;
    #[Autowire]
    private ImageStorageService $originalStorage;
    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;
    #[Autowire]
    private ImageReviewService $imageReviewService;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: ImageStorageService::class . '.thumb',
                class: ImageStorageService::class,
                parameters: [ROOT_DIR . self::TEST_BASE_DIR . '/thumb', FileSystemAccessService::class]
            ),
            new Service(
                identifier: ImageStorageService::class . '.sample',
                class: ImageStorageService::class,
                parameters: [ROOT_DIR . self::TEST_BASE_DIR . '/sample', FileSystemAccessService::class]
            ),
            new Service(
                identifier: ImageStorageService::class . '.download',
                class: ImageStorageService::class,
                parameters: [ROOT_DIR . self::TEST_BASE_DIR . '/download', FileSystemAccessService::class]
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        FileSystemTestUtils::removeDirectoryContents(IMAGE_STORAGE_DIR, preserveHidden: true);
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::TEST_BASE_DIR);
        foreach (['thumb', 'sample', 'download'] as $variantDirectory) {
            self::createDirectory(ROOT_DIR . self::TEST_BASE_DIR . '/' . $variantDirectory);
        }
    }

    private static function createDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            self::fail("Could not create test directory $path.");
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        FileSystemTestUtils::removeDirectoryContents(IMAGE_STORAGE_DIR, preserveHidden: true);
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::TEST_BASE_DIR);
    }

    private function createPendingImage(
        GdImage $image,
        ImageType $type,
        int $userId,
        DateTime $uploadDate = new DateTime(),
    ): ImageEntity {
        $content = self::encodeImage($image, $type);
        $stored = $this->originalStorage->storeOriginal(
            $content,
            $type,
            imagesx($image),
            imagesy($image),
            hash('sha256', $content),
        );
        $entity = new ImageEntity(
            id: null,
            userId: $userId,
            uploadDate: $uploadDate,
            status: ImageStatus::PENDING,
            checksum: $stored->getChecksum(),
            originalExtension: $type->getFileExtension(),
        );
        $this->imageEntityService->saveAsNew($entity);
        return $entity;
    }

    private function createPendingImageFromContent(
        string    $content,
        ImageType $type,
        int       $userId,
        DateTime  $uploadDate = new DateTime(),
    ): ImageEntity
    {
        $checksum = hash('sha256', $content);
        $this->originalStorage->storeBytes($content, ImagePathLayout::originalRelativePath($checksum, $type->getFileExtension()));
        $entity = new ImageEntity(
            id: null,
            userId: $userId,
            uploadDate: $uploadDate,
            status: ImageStatus::PENDING,
            checksum: $checksum,
            originalExtension: $type->getFileExtension(),
        );
        $this->imageEntityService->saveAsNew($entity);
        return $entity;
    }

    private static function createTestImage(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        // Fill with varying colors so lossless comparisons have something to bite on.
        imagefill($image, 0, 0, 0xFF0000);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, 0x00FF00);
        imagefilledrectangle($image, intdiv($width, 4), intdiv($height, 4), intdiv($width, 2), intdiv($height, 2), 0x0000FF);
        return $image;
    }

    private static function variantPath(string $baseDir, string $filename): string
    {
        $checksum = pathinfo($filename, PATHINFO_FILENAME);
        return "$baseDir/" . substr($checksum, 0, 2) . "/$filename";
    }

    private function originalPath(ImageEntity $entity): string
    {
        return $this->originalStorage->getStoragePath() . '/'
            . ImagePathLayout::originalRelativePath($entity->getChecksum(), $entity->getOriginalExtension());
    }

    private static function assertChecksumFilename(string $baseDir, string $filename): string
    {
        $path = self::variantPath($baseDir, $filename);
        self::assertFileExists($path);
        $content = file_get_contents($path);
        self::assertSame(pathinfo($filename, PATHINFO_FILENAME), hash('sha256', $content));
        return $content;
    }

    public function testProcessBatch_pngImage_generatesVariantsAndAcceptsForWizard(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $entity = $this->createPendingImage(self::createTestImage(640, 320), ImageType::PNG, $wizard->getId());

        $processed = $this->testee->processBatch(10);

        self::assertSame(1, $processed);
        self::assertFileDoesNotExist($this->originalPath($entity));

        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);
        self::assertSame(ImageStatus::ACCEPTED, $reloaded->getStatus());

        // Thumbnail: AVIF (magic "ftyp" at offset 4), resized to fit 512x512, aspect kept
        $thumbContent = self::assertChecksumFilename(ROOT_DIR . self::TEST_BASE_DIR . '/thumb', $reloaded->getThumbFilename());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\.avif$/', $reloaded->getThumbFilename());
        self::assertSame('ftyp', substr($thumbContent, 4, 4));
        $thumbImage = imagecreatefromstring($thumbContent);
        self::assertSame(512, imagesx($thumbImage));
        self::assertSame(256, imagesy($thumbImage));

        // Sample: WebP (RIFF/WEBP magic), fits 2048x2048, never upscaled
        $sampleContent = self::assertChecksumFilename(ROOT_DIR . self::TEST_BASE_DIR . '/sample', $reloaded->getSampleFilename());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\.webp$/', $reloaded->getSampleFilename());
        self::assertSame('RIFF', substr($sampleContent, 0, 4));
        self::assertSame('WEBP', substr($sampleContent, 8, 4));
        $sampleImage = imagecreatefromstring($sampleContent);
        self::assertSame(640, imagesx($sampleImage));
        self::assertSame(320, imagesy($sampleImage));

        // Download: PNG source is transcoded to lossless WebP; metadata mirrors the download
        $downloadContent = self::assertChecksumFilename(ROOT_DIR . self::TEST_BASE_DIR . '/download', $reloaded->getDownloadFilename());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\.webp$/', $reloaded->getDownloadFilename());
        self::assertSame('RIFF', substr($downloadContent, 0, 4));
        self::assertSame('WEBP', substr($downloadContent, 8, 4));
        self::assertSame(640, $reloaded->getWidth());
        self::assertSame(320, $reloaded->getHeight());
        self::assertSame('webp', $reloaded->getFormat());
        self::assertSame(strlen($downloadContent), $reloaded->getFileSize());
    }

    public function testProcessBatch_palettePngGeneratesAllVariants(): void
    {
        $wizard = $this->createUserFixture('img-proc-palette-' . bin2hex(random_bytes(8)), 'Palette Test User', AccessLevel::WIZARD);
        $palette = imagecreate(2, 2);
        self::assertInstanceOf(GdImage::class, $palette);
        $color = imagecolorallocate($palette, 255, 0, 0);
        imagefill($palette, 0, 0, $color);
        $entity = $this->createPendingImage($palette, ImageType::PNG, $wizard->getId());

        self::assertSame(1, $this->testee->processBatch(10));

        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);
        self::assertSame(ImageStatus::ACCEPTED, $reloaded->getStatus());
        $thumbContent = self::assertChecksumFilename(
            ROOT_DIR . self::TEST_BASE_DIR . '/thumb',
            $reloaded->getThumbFilename(),
        );
        $sampleContent = self::assertChecksumFilename(
            ROOT_DIR . self::TEST_BASE_DIR . '/sample',
            $reloaded->getSampleFilename(),
        );
        $downloadContent = self::assertChecksumFilename(
            ROOT_DIR . self::TEST_BASE_DIR . '/download',
            $reloaded->getDownloadFilename(),
        );
        self::assertSame('ftyp', substr($thumbContent, 4, 4));
        self::assertSame('RIFF', substr($sampleContent, 0, 4));
        self::assertSame('WEBP', substr($sampleContent, 8, 4));
        self::assertSame('RIFF', substr($downloadContent, 0, 4));
        self::assertSame('WEBP', substr($downloadContent, 8, 4));
    }

    public function testProcessBatch_pngDownload_isPixelLossless(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $original = self::createTestImage(300, 200);
        $entity = $this->createPendingImage($original, ImageType::PNG, $wizard->getId());

        $this->testee->processBatch(10);

        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        $downloadImage = imagecreatefromstring(
            file_get_contents(self::variantPath(ROOT_DIR . self::TEST_BASE_DIR . '/download', $reloaded->getDownloadFilename()))
        );
        self::assertInstanceOf(GdImage::class, $downloadImage);
        foreach ([[0, 0], [299, 199], [150, 100], [0, 199], [299, 0], [75, 50]] as [$x, $y]) {
            self::assertSame(
                imagecolorat($original, $x, $y),
                imagecolorat($downloadImage, $x, $y),
                "Pixel ($x, $y) differs after lossless WebP transcoding"
            );
        }
    }

    public function testProcessBatch_jpegImage_reencodesAtHighQualityAndSetsPendingReviewForNovice(): void
    {
        $novice = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::NOVICE);
        $injectedPayload = "\nSMOLCMS-UNSAFE-TRAILING-PAYLOAD";
        $originalContent = self::jpegWithExifApp1Segment(
                self::encodeImage(self::createTestImage(300, 200), ImageType::JPEG, 75)
            ) . $injectedPayload;
        $entity = $this->createPendingImageFromContent($originalContent, ImageType::JPEG, $novice->getId());

        $processed = $this->testee->processBatch(10);

        self::assertSame(1, $processed);
        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);

        self::assertNotNull($reloaded->getThumbFilename());
        self::assertNotNull($reloaded->getSampleFilename());

        // Download: JPEG is rewritten at quality 90; EXIF metadata is stripped.
        $downloadContent = self::assertChecksumFilename(ROOT_DIR . self::TEST_BASE_DIR . '/download', $reloaded->getDownloadFilename());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\.jpeg$/', $reloaded->getDownloadFilename());
        self::assertNotSame($originalContent, $downloadContent);
        self::assertStringNotContainsString("Exif\x00\x00", $downloadContent);
        self::assertStringNotContainsString($injectedPayload, $downloadContent);
        $decodedOriginal = imagecreatefromstring($originalContent);
        self::assertInstanceOf(GdImage::class, $decodedOriginal);
        self::assertSame(self::encodeImage($decodedOriginal, ImageType::JPEG, 90), $downloadContent);
        self::assertSame(300, $reloaded->getWidth());
        self::assertSame(200, $reloaded->getHeight());
        self::assertSame('jpeg', $reloaded->getFormat());
        self::assertSame(strlen($downloadContent), $reloaded->getFileSize());

        // NOVICE uploader does not skip the moderation queue
        self::assertSame(ImageStatus::PENDING_REVIEW, $reloaded->getStatus());
        self::assertFileDoesNotExist($this->originalPath($entity));
    }

    public function testProcessBatch_webpImage_reencodesLosslessly(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $originalContent = self::encodeImage(self::createTestImage(300, 200), ImageType::WEBP, 66);
        $entity = $this->createPendingImageFromContent($originalContent, ImageType::WEBP, $wizard->getId());

        self::assertSame(1, $this->testee->processBatch(10));

        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);
        $downloadContent = self::assertChecksumFilename(
            ROOT_DIR . self::TEST_BASE_DIR . '/download',
            $reloaded->getDownloadFilename()
        );
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\.webp$/', $reloaded->getDownloadFilename());
        self::assertNotSame($originalContent, $downloadContent);

        $decodedOriginal = imagecreatefromstring($originalContent);
        self::assertInstanceOf(GdImage::class, $decodedOriginal);
        self::assertSame(
            self::encodeImage($decodedOriginal, ImageType::WEBP, IMG_WEBP_LOSSLESS),
            $downloadContent
        );
    }

    public function testProcessBatch_avifImage_reencodesAtQuality75(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $originalContent = self::encodeImage(self::createTestImage(300, 200), ImageType::AVIF, 100);
        $entity = $this->createPendingImageFromContent($originalContent, ImageType::AVIF, $wizard->getId());

        self::assertSame(1, $this->testee->processBatch(10));

        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);
        $downloadContent = self::assertChecksumFilename(
            ROOT_DIR . self::TEST_BASE_DIR . '/download',
            $reloaded->getDownloadFilename()
        );
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\.avif$/', $reloaded->getDownloadFilename());
        self::assertNotSame($originalContent, $downloadContent);

        $decodedOriginal = imagecreatefromstring($originalContent);
        self::assertInstanceOf(GdImage::class, $decodedOriginal);
        self::assertSame(self::encodeImage($decodedOriginal, ImageType::AVIF, 75), $downloadContent);
    }

    public function testProcessBatch_duplicatePendingImagesKeepsOldestAndDiscardsNewer(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $image = self::createTestImage(24, 16);
        $first = $this->createPendingImage(
            $image,
            ImageType::PNG,
            $wizard->getId(),
            new DateTime('2026-01-01 00:00:00'),
        );
        $second = $this->createPendingImage(
            $image,
            ImageType::PNG,
            $wizard->getId(),
            new DateTime('2026-01-02 00:00:00'),
        );

        self::assertSame($first->getChecksum(), $second->getChecksum());
        self::assertFileExists($this->originalPath($first));
        $logBefore = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logBefore);

        self::assertSame(1, $this->testee->processBatch(10));

        self::assertFileDoesNotExist($this->originalPath($first));
        self::assertSame(ImageStatus::ACCEPTED, $this->imageEntityService->findOneById($first->getId())->getStatus());
        self::assertNull($this->imageEntityService->findOneById($second->getId()));
        $logAfter = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logAfter);
        $newLogEntries = $logAfter
            |> substr(?, strlen($logBefore));
        self::assertStringContainsString('[WARNING]', $newLogEntries);
        self::assertStringContainsString('duplicate image records', $newLogEntries);
        self::assertStringContainsString('discarding image(s) ' . $second->getId(), $newLogEntries);

        $auditEntries = $this->auditLogQueryService->getRecentEntriesForUser(null, 10)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::IMAGE_DUPLICATE_DELETED->value)
            |> array_values(...);
        self::assertCount(1, $auditEntries);
        self::assertSame(
            sprintf('image_id=%d;duplicate_of=%d', $second->getId(), $first->getId()),
            $auditEntries[0]['context'],
        );
    }

    public function testProcessBatch_pendingDuplicateOfProcessedImageIsDiscardedWithoutReprocessing(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $image = self::createTestImage(24, 16);
        $first = $this->createPendingImage(
            $image,
            ImageType::PNG,
            $wizard->getId(),
            new DateTime('2026-01-01 00:00:00'),
        );
        self::assertSame(1, $this->testee->processBatch(10));
        self::assertSame(ImageStatus::ACCEPTED, $this->imageEntityService->findOneById($first->getId())->getStatus());
        self::assertFileDoesNotExist($this->originalPath($first));

        $second = $this->createPendingImage(
            $image,
            ImageType::PNG,
            $wizard->getId(),
            new DateTime('2026-01-02 00:00:00'),
        );
        self::assertFileExists($this->originalPath($second));

        self::assertSame(0, $this->testee->processBatch(10));

        self::assertFileDoesNotExist($this->originalPath($second));
        self::assertSame(ImageStatus::ACCEPTED, $this->imageEntityService->findOneById($first->getId())->getStatus());
        self::assertNull($this->imageEntityService->findOneById($second->getId()));
    }

    public function testProcessBatch_leavesVariantFilesUntouchedWhileCleaningOriginals(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $referencedThumbFilename = ImagePathLayout::fileName(hash('sha256', 'referenced-thumb'), 'avif');
        $referencedSampleFilename = ImagePathLayout::fileName(hash('sha256', 'referenced-sample'), 'webp');
        $referencedDownloadFilename = ImagePathLayout::fileName(hash('sha256', 'referenced-download'), 'webp');
        $referencedThumbPath = self::createVariantFile(
            'thumb',
            ImagePathLayout::relativePathForFileName($referencedThumbFilename),
        );
        $referencedSamplePath = self::createVariantFile(
            'sample',
            ImagePathLayout::relativePathForFileName($referencedSampleFilename),
        );
        $referencedDownloadPath = self::createVariantFile(
            'download',
            ImagePathLayout::relativePathForFileName($referencedDownloadFilename),
        );
        $accepted = new ImageEntity(
            id: null,
            userId: $wizard->getId(),
            uploadDate: new DateTime(),
            status: ImageStatus::ACCEPTED,
            checksum: hash('sha256', 'accepted-original'),
            originalExtension: 'png',
            thumbFilename: $referencedThumbFilename,
            sampleFilename: $referencedSampleFilename,
            downloadFilename: $referencedDownloadFilename,
            width: 100,
            height: 50,
            format: 'webp',
            fileSize: 1234,
        );
        $this->imageEntityService->saveAsNew($accepted);

        $queuedSampleFilename = ImagePathLayout::fileName(hash('sha256', 'queued-sample'), 'webp');
        $queuedSamplePath = self::createVariantFile(
            'sample',
            ImagePathLayout::relativePathForFileName($queuedSampleFilename),
        );
        $queued = new ImageEntity(
            id: null,
            userId: $wizard->getId(),
            uploadDate: new DateTime(),
            status: ImageStatus::ACCEPTED,
            checksum: hash('sha256', 'queued-original'),
            originalExtension: 'png',
            sampleFilename: $queuedSampleFilename,
            deletedAt: new DateTime(),
        );
        $this->imageEntityService->saveAsNew($queued);

        $thumbChecksum = hash('sha256', 'stale-thumb');
        $sampleChecksum = hash('sha256', 'stale-sample');
        $downloadChecksum = hash('sha256', 'stale-download');
        $staleTempPaths = [
            self::createVariantFile(
                'thumb',
                ImagePathLayout::relativePath($thumbChecksum, 'avif') . '.tmp-0123456789abcdef',
            ),
            self::createVariantFile(
                'sample',
                ImagePathLayout::relativePath($sampleChecksum, 'webp') . '.tmp-AbC123',
            ),
            self::createVariantFile(
                'download',
                ImagePathLayout::relativePath($downloadChecksum, 'webp') . '.tmp-0000',
            ),
        ];
        $orphanFinalPaths = [
            self::createVariantFile(
                'thumb',
                ImagePathLayout::relativePath(hash('sha256', 'orphan-thumb'), 'avif'),
            ),
            self::createVariantFile(
                'sample',
                ImagePathLayout::relativePath(hash('sha256', 'orphan-sample'), 'webp'),
            ),
            self::createVariantFile(
                'download',
                ImagePathLayout::relativePath(hash('sha256', 'orphan-download'), 'webp'),
            ),
        ];
        $unrelatedPath = self::createVariantFile('thumb', 'aa/unrelated.txt');
        $orphanOriginalContent = self::encodeImage(self::createTestImage(24, 16), ImageType::PNG);
        $orphanOriginalChecksum = hash('sha256', $orphanOriginalContent);
        $orphanOriginalName = ImagePathLayout::fileName($orphanOriginalChecksum, 'png');
        $orphanOriginalPath = $this->originalStorage->getStoragePath() . '/' . $orphanOriginalName;
        $this->originalStorage->storeBytes(
            $orphanOriginalContent,
            ImagePathLayout::originalRelativePath($orphanOriginalChecksum, 'png'),
        );
        $logBefore = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logBefore);

        self::assertSame(0, $this->testee->processBatch(20));

        foreach ([...$staleTempPaths, ...$orphanFinalPaths] as $variantPath) {
            self::assertFileExists($variantPath, 'Processing passes must not clean variant files.');
        }
        self::assertFileExists($referencedThumbPath);
        self::assertFileExists($referencedSamplePath);
        self::assertFileExists($referencedDownloadPath);
        self::assertFileExists($queuedSamplePath, 'Queued images keep their variant files for restore.');
        self::assertFileExists($unrelatedPath);
        self::assertFileDoesNotExist($orphanOriginalPath, 'Original cleanup must still run during processing passes.');
        $logAfter = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logAfter);
        $newLogEntries = $logAfter
            |> substr(?, strlen($logBefore));
        self::assertStringContainsString('[WARNING]', $newLogEntries);
        self::assertStringContainsString('no matching database image', $newLogEntries);
        self::assertStringContainsString($orphanOriginalName, $newLogEntries);
        self::assertStringNotContainsString('Stale temporary image variant', $newLogEntries);
        self::assertStringNotContainsString('deleting the orphaned variant', $newLogEntries);
    }

    private static function createVariantFile(string $store, string $relativePath): string
    {
        $path = ROOT_DIR . self::TEST_BASE_DIR . '/' . $store . '/' . $relativePath;
        self::createDirectory(dirname($path));
        file_put_contents($path, 'variant bytes');
        return $path;
    }

    public function testProcessBatch_orphanedOriginalLogsWarningAndDeletesIt(): void
    {
        $content = self::encodeImage(self::createTestImage(24, 16), ImageType::PNG);
        $checksum = hash('sha256', $content);
        $fileName = ImagePathLayout::fileName($checksum, ImageType::PNG->getFileExtension());
        $originalPath = $this->originalStorage->getStoragePath() . '/' . $fileName;
        $this->originalStorage->storeBytes($content, $fileName);
        $logBefore = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logBefore);

        self::assertSame(0, $this->testee->processBatch(10));

        self::assertFileDoesNotExist($originalPath);
        $logAfter = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logAfter);
        $newLogEntries = $logAfter
            |> substr(?, strlen($logBefore));
        self::assertStringContainsString('[WARNING]', $newLogEntries);
        self::assertStringContainsString('no matching database image', $newLogEntries);
        self::assertStringContainsString($fileName, $newLogEntries);
    }

    public function testProcessBatch_reprocessingIsIdempotentAndRetriesCompletedOriginalCleanup(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $entity = $this->createPendingImage(self::createTestImage(48, 32), ImageType::PNG, $wizard->getId());
        $originalPath = $this->originalPath($entity);
        $originalContent = file_get_contents($originalPath);
        self::assertIsString($originalContent);

        self::assertSame(1, $this->testee->processBatch(10));
        $firstResult = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($firstResult);
        $firstFilenames = [
            $firstResult->getThumbFilename(),
            $firstResult->getSampleFilename(),
            $firstResult->getDownloadFilename(),
        ];

        // Simulate an interrupted, partial database state after variants were written.
        $this->originalStorage->storeBytes(
            $originalContent,
            ImagePathLayout::originalRelativePath($entity->getChecksum(), $entity->getOriginalExtension())
        );
        $firstResult->setStatus(ImageStatus::PENDING);
        $this->imageEntityService->saveOrUpdate($firstResult);

        self::assertSame(1, $this->testee->processBatch(10));
        $secondResult = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($secondResult);
        self::assertSame($firstFilenames, [
            $secondResult->getThumbFilename(),
            $secondResult->getSampleFilename(),
            $secondResult->getDownloadFilename(),
        ]);
        self::assertFileDoesNotExist($originalPath);

        // Simulate an interruption after the entity update but before original deletion.
        $this->originalStorage->storeBytes(
            $originalContent,
            ImagePathLayout::originalRelativePath($entity->getChecksum(), $entity->getOriginalExtension())
        );
        self::assertFileExists($originalPath);

        $logBefore = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logBefore);
        self::assertSame(0, $this->testee->processBatch(10));
        self::assertFileDoesNotExist($originalPath);
        $logAfter = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logAfter);
        $newLogEntries = $logAfter
            |> substr(?, strlen($logBefore));
        self::assertStringContainsString('[WARNING]', $newLogEntries);
        self::assertStringContainsString('already fully processed', $newLogEntries);
    }

    public function testProcessBatch_cleansOrphanWhenFailingPendingOriginalSortsFirst(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $contents = ['this is not decodable image data', 'orphan original bytes'];
        usort($contents, static fn(string $left, string $right): int => strcmp(
            hash('sha256', $left),
            hash('sha256', $right),
        ));
        $corruptContent = $contents[0];
        $orphanContent = $contents[1];
        $corruptChecksum = hash('sha256', $corruptContent);
        $orphanChecksum = hash('sha256', $orphanContent);
        self::assertLessThan(0, strcmp($corruptChecksum, $orphanChecksum));
        $corruptPath = $this->originalStorage->getStoragePath() . '/'
            . ImagePathLayout::fileName($corruptChecksum, 'png');
        $orphanPath = $this->originalStorage->getStoragePath() . '/'
            . ImagePathLayout::fileName($orphanChecksum, 'png');
        $this->originalStorage->storeBytes(
            $corruptContent,
            ImagePathLayout::originalRelativePath($corruptChecksum, 'png'),
        );
        $this->originalStorage->storeBytes(
            $orphanContent,
            ImagePathLayout::originalRelativePath($orphanChecksum, 'png'),
        );
        $corruptEntity = new ImageEntity(
            id: null,
            userId: $wizard->getId(),
            uploadDate: new DateTime('2026-01-01 00:00:00'),
            status: ImageStatus::PENDING,
            checksum: $corruptChecksum,
            originalExtension: 'png',
        );
        $this->imageEntityService->saveAsNew($corruptEntity);

        self::assertSame(0, $this->testee->processBatch(1));

        self::assertFileExists($corruptPath, 'A pending row keeps its original for retry.');
        self::assertFileDoesNotExist($orphanPath, 'Cleanup must progress past the retained original.');
        $reloaded = $this->imageEntityService->findOneById($corruptEntity->getId());
        self::assertNotNull($reloaded);
        self::assertSame(ImageStatus::PENDING, $reloaded->getStatus());
    }

    public function testProcessBatch_cleansOrphanWhileBacklogHasRetainedOriginalFirst(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $contents = ['retained pending original', 'orphan original bytes'];
        usort($contents, static fn(string $left, string $right): int => strcmp(
            hash('sha256', $left),
            hash('sha256', $right),
        ));
        $retainedContent = $contents[0];
        $orphanContent = $contents[1];
        $processedImage = $this->createPendingImage(
            self::createTestImage(8, 8),
            ImageType::PNG,
            $wizard->getId(),
            new DateTime('2026-01-01 00:00:00'),
        );
        $retainedImage = $this->createPendingImageFromContent(
            $retainedContent,
            ImageType::PNG,
            $wizard->getId(),
            new DateTime('2026-01-02 00:00:00'),
        );
        $orphanChecksum = hash('sha256', $orphanContent);
        self::assertLessThan(0, strcmp((string)$retainedImage->getChecksum(), $orphanChecksum));
        $orphanPath = $this->originalStorage->getStoragePath() . '/'
            . ImagePathLayout::fileName($orphanChecksum, 'png');
        $this->originalStorage->storeBytes(
            $orphanContent,
            ImagePathLayout::originalRelativePath($orphanChecksum, 'png'),
        );

        self::assertSame(1, $this->testee->processBatch(1));

        self::assertFileDoesNotExist($this->originalPath($processedImage));
        self::assertFileExists(
            $this->originalPath($retainedImage),
            'A still-pending backlog row keeps its original.',
        );
        self::assertFileDoesNotExist(
            $orphanPath,
            'Cleanup must run during a busy processing pass and progress past retained originals.',
        );
        $reloaded = $this->imageEntityService->findOneById($retainedImage->getId());
        self::assertNotNull($reloaded);
        self::assertSame(ImageStatus::PENDING, $reloaded->getStatus());
    }

    public function testProcessBatch_corruptOriginal_staysPendingAndBatchContinues(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $corruptContent = 'this is not decodable image data';
        $corruptChecksum = hash('sha256', $corruptContent);
        $this->originalStorage->storeBytes($corruptContent, ImagePathLayout::originalRelativePath($corruptChecksum, 'png'));
        $corruptEntity = new ImageEntity(
            id: null,
            userId: $wizard->getId(),
            uploadDate: new DateTime('2026-01-01 00:00:00'),
            status: ImageStatus::PENDING,
            checksum: $corruptChecksum,
            originalExtension: 'png',
        );
        $this->imageEntityService->saveAsNew($corruptEntity);
        $goodEntity = $this->createPendingImage(
            self::createTestImage(10, 10),
            ImageType::PNG,
            $wizard->getId(),
            new DateTime('2026-01-02 00:00:00')
        );

        // The failed decode raises a PHP warning deep inside GD; processBatch catches it.
        $processed = $this->testee->processBatch(10);

        self::assertSame(1, $processed);
        $corruptReloaded = $this->imageEntityService->findOneById($corruptEntity->getId());
        self::assertNotNull($corruptReloaded);
        self::assertSame(ImageStatus::PENDING, $corruptReloaded->getStatus());
        self::assertNull($corruptReloaded->getThumbFilename());
        self::assertNull($corruptReloaded->getSampleFilename());
        self::assertNull($corruptReloaded->getDownloadFilename());
        self::assertFileExists($this->originalPath($corruptEntity));
        $goodReloaded = $this->imageEntityService->findOneById($goodEntity->getId());
        self::assertNotNull($goodReloaded);
        self::assertSame(ImageStatus::ACCEPTED, $goodReloaded->getStatus());
    }

    public function testProcessBatch_permanentlyFailingRowIsBackedOffQuarantinedAndCleanedUp(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $corruptContent = 'this is not decodable image data';
        $corruptChecksum = hash('sha256', $corruptContent);
        $this->originalStorage->storeBytes(
            $corruptContent,
            ImagePathLayout::originalRelativePath($corruptChecksum, 'png'),
        );
        $corruptEntity = new ImageEntity(
            id: null,
            userId: $wizard->getId(),
            uploadDate: new DateTime('2026-01-01 00:00:00'),
            status: ImageStatus::PENDING,
            checksum: $corruptChecksum,
            originalExtension: 'png',
        );
        $this->imageEntityService->saveAsNew($corruptEntity);
        $corruptEntityId = $corruptEntity->getId();
        self::assertNotNull($corruptEntityId);
        $goodEntity = $this->createPendingImage(
            self::createTestImage(10, 10),
            ImageType::PNG,
            $wizard->getId(),
            new DateTime('2026-01-02 00:00:00'),
        );
        $logBefore = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logBefore);

        self::assertSame(1, $this->testee->processBatch(2));
        $logAfterFirstPass = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logAfterFirstPass);
        self::assertStringContainsString(
            "Failed to process original {$corruptChecksum}.png",
            $logAfterFirstPass |> substr(?, strlen($logBefore)),
        );
        self::assertSame(
            ImageStatus::ACCEPTED,
            $this->imageEntityService->findOneById($goodEntity->getId())?->getStatus(),
        );
        $firstFailure = $this->imageEntityService->findOneById($corruptEntityId);
        self::assertNotNull($firstFailure);
        self::assertSame(1, $firstFailure->getProcessingAttempts());
        self::assertNotNull($firstFailure->getProcessingNextAttemptAt());
        self::assertNull($firstFailure->getProcessingQuarantinedAt());
        self::assertFileExists($this->originalPath($corruptEntity));

        // Pin a future retry time so this immediate-pass assertion is deterministic.
        $firstFailure->setProcessingNextAttemptAt(new DateTime('+1 hour'));
        $this->imageEntityService->saveOrUpdate($firstFailure);
        self::assertSame(0, $this->testee->processBatch(2));
        $logAfterBackoff = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logAfterBackoff);
        self::assertStringNotContainsString(
            "Failed to process original {$corruptChecksum}.png",
            $logAfterBackoff |> substr(?, strlen($logAfterFirstPass)),
        );

        for ($expectedAttempt = 2; $expectedAttempt <= ImageProcessingPolicy::MAX_PROCESSING_ATTEMPTS; $expectedAttempt++) {
            $retry = $this->imageEntityService->findOneById($corruptEntityId);
            self::assertNotNull($retry);
            $retry->setProcessingNextAttemptAt(new DateTime('-1 second'));
            $this->imageEntityService->saveOrUpdate($retry);
            $logBeforeAttempt = file_get_contents(TestLogFiles::getErrorLogFilePath());
            self::assertIsString($logBeforeAttempt);

            self::assertSame(0, $this->testee->processBatch(2));

            $logAfterAttempt = file_get_contents(TestLogFiles::getErrorLogFilePath());
            self::assertIsString($logAfterAttempt);
            self::assertStringContainsString(
                "Failed to process original {$corruptChecksum}.png",
                $logAfterAttempt |> substr(?, strlen($logBeforeAttempt)),
            );
            $failed = $this->imageEntityService->findOneById($corruptEntityId);
            self::assertNotNull($failed);
            self::assertSame($expectedAttempt, $failed->getProcessingAttempts());
            self::assertSame(ImageStatus::PENDING, $failed->getStatus());
            self::assertFileExists($this->originalPath($corruptEntity));
            if ($expectedAttempt === ImageProcessingPolicy::MAX_PROCESSING_ATTEMPTS) {
                self::assertNotNull($failed->getProcessingQuarantinedAt());
                self::assertNull($failed->getProcessingNextAttemptAt());
            } else {
                self::assertNull($failed->getProcessingQuarantinedAt());
                self::assertNotNull($failed->getProcessingNextAttemptAt());
            }
        }

        $logAfterQuarantine = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logAfterQuarantine);
        self::assertSame(0, $this->testee->processBatch(2));
        $logAfterExcludedPass = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($logAfterExcludedPass);
        self::assertStringNotContainsString(
            "Failed to process original {$corruptChecksum}.png",
            $logAfterExcludedPass |> substr(?, strlen($logAfterQuarantine)),
        );

        self::assertTrue($this->imageReviewService->queueForDeletion($corruptEntityId, $wizard->getId()));
        self::assertTrue($this->imageReviewService->deleteQueued($corruptEntityId, $wizard->getId()));
        self::assertNull($this->imageEntityService->findOneById($corruptEntityId));
        self::assertFileDoesNotExist($this->originalPath($corruptEntity));
        self::assertSame(0, $this->testee->processBatch(2));
    }

    public function testProcessBatch_oversizedImageStaysPendingWithoutDecoding(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $oversizedImage = self::createTestImage(ImageDimensions::MAX_DIMENSION + 1, 1);
        $originalContent = self::encodeImage($oversizedImage, ImageType::PNG);
        $entity = $this->createPendingImageFromContent($originalContent, ImageType::PNG, $wizard->getId());

        self::assertSame(0, $this->testee->processBatch(10));

        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);
        self::assertSame(ImageStatus::PENDING, $reloaded->getStatus());
        self::assertNull($reloaded->getThumbFilename());
        self::assertNull($reloaded->getSampleFilename());
        self::assertNull($reloaded->getDownloadFilename());
        self::assertFileExists($this->originalPath($entity));
    }

    public function testProcessBatch_missingOriginalFile_staysPendingWithoutException(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $missingChecksum = hash('sha256', 'never-stored-original-' . bin2hex(random_bytes(8)));
        $entity = new ImageEntity(
            id: null,
            userId: $wizard->getId(),
            uploadDate: new DateTime(),
            status: ImageStatus::PENDING,
            checksum: $missingChecksum,
            originalExtension: 'png',
        );
        $this->imageEntityService->saveAsNew($entity);

        $processed = $this->testee->processBatch(10);

        self::assertSame(0, $processed);
        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);
        self::assertSame(ImageStatus::PENDING, $reloaded->getStatus());
        self::assertNull($reloaded->getThumbFilename());
    }

    public function testProcessBatch_deletedUploader_keepsImageInReviewQueue(): void
    {
        // A legacy orphaned uploader row can only be created and updated while
        // foreign-key enforcement is disabled.
        [$entity, $processed] = $this->withForeignKeysDisabled(function (): array {
            $entity = $this->createPendingImage(self::createTestImage(10, 10), ImageType::PNG, 987654321);
            return [$entity, $this->testee->processBatch(10)];
        });

        self::assertSame(1, $processed);
        $reloaded = $this->imageEntityService->findOneById($entity->getId());
        self::assertNotNull($reloaded);
        self::assertSame(987654321, $reloaded->getUserId());
        self::assertSame(ImageStatus::PENDING_REVIEW, $reloaded->getStatus());
        self::assertNotNull($reloaded->getThumbFilename());
    }

    public function testProcessBatch_respectsBatchLimitAndOldestFirstOrder(): void
    {
        $wizard = $this->createUserFixture('img-proc-' . bin2hex(random_bytes(8)), 'Image Processing Test User', AccessLevel::WIZARD);
        $oldest = $this->createPendingImage(self::createTestImage(8, 8), ImageType::PNG, $wizard->getId(), new DateTime('2026-01-01 00:00:00'));
        $middle = $this->createPendingImage(self::createTestImage(9, 8), ImageType::PNG, $wizard->getId(), new DateTime('2026-01-02 00:00:00'));
        $newest = $this->createPendingImage(self::createTestImage(10, 8), ImageType::PNG, $wizard->getId(), new DateTime('2026-01-03 00:00:00'));

        $processed = $this->testee->processBatch(2);

        self::assertSame(2, $processed);
        self::assertSame(ImageStatus::ACCEPTED, $this->imageEntityService->findOneById($oldest->getId())->getStatus());
        self::assertSame(ImageStatus::ACCEPTED, $this->imageEntityService->findOneById($middle->getId())->getStatus());
        self::assertSame(ImageStatus::PENDING, $this->imageEntityService->findOneById($newest->getId())->getStatus());

        $this->testee->processBatch(2);

        self::assertSame(ImageStatus::ACCEPTED, $this->imageEntityService->findOneById($newest->getId())->getStatus());
    }

    public function testProcessBatch_noPendingImages_returnsZero(): void
    {
        self::assertSame(0, $this->testee->processBatch(10));
    }

    public function testProcessBatch_nonPositiveBatchSize_throwsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Batch size must be a positive integer.');

        $this->testee->processBatch(0);
    }

    private static function encodeImage(GdImage $image, ImageType $imageType, ?int $quality = null): string
    {
        $obLevel = ob_get_level();
        ob_start();
        try {
            $success = match ($imageType) {
                ImageType::PNG => imagepng($image),
                ImageType::JPEG => $quality === null ? imagejpeg($image) : imagejpeg($image, null, $quality),
                ImageType::AVIF => $quality === null ? imageavif($image) : imageavif($image, null, $quality),
                ImageType::WEBP => $quality === null ? imagewebp($image) : imagewebp($image, null, $quality),
            };
            $content = ob_get_clean();
        } finally {
            if (ob_get_level() > $obLevel) {
                ob_end_clean();
            }
        }
        if (!$success || $content === false || $content === '') {
            self::fail('Failed to encode test image as ' . $imageType->value);
        }
        return $content;
    }

    private static function jpegWithExifApp1Segment(string $jpeg): string
    {
        $exifPayload = "Exif\x00\x00" . "MM\x00\x2A\x00\x00\x00\x08\x00\x00";
        $app1Segment = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
        return "\xFF\xD8" . $app1Segment . substr($jpeg, 2);
    }
}
