<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use DateTime;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Service\Core\ApplicationCore;
use SmolCms\Service\Core\CliCommand\CleanupImageVariantsExecutor;
use SmolCms\Service\Core\CliCommandHandler;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageFileCleanupService;
use SmolCms\Service\Image\ImagePathLayout;
use SmolCms\Service\Image\ImageStorageService;
use SmolCms\Service\Image\ImageVariantCleanupService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FileSystemTestUtils;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\TestLogFiles;
use SmolCms\TestUtils\TestServices\FailableImageVariantCleanupService;
use SmolCms\TestUtils\TestServices\ImageVariantCleanupFailureControl;
use SmolCms\TestUtils\UserFixtureTrait;

class CleanupImageVariantsCliTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    private const string TEST_BASE_DIR = '/private/upload/test-cleanup-image-variants';
    private const string LOCK_BASE_DIR = '/private/img/test-cleanup-image-variants';

    private static ImageVariantCleanupFailureControl $failureControl;

    #[Autowire]
    private ApplicationCore $applicationCore;

    #[Autowire]
    private CliCommandHandler $cliCommandHandler;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$failureControl = new ImageVariantCleanupFailureControl();
        self::registerTestServices(
            new Service(
                identifier: ImageStorageService::class . '.thumb',
                class: ImageStorageService::class,
                parameters: [ROOT_DIR . self::TEST_BASE_DIR . '/thumb', FileSystemAccessService::class],
            ),
            new Service(
                identifier: ImageStorageService::class . '.sample',
                class: ImageStorageService::class,
                parameters: [ROOT_DIR . self::TEST_BASE_DIR . '/sample', FileSystemAccessService::class],
            ),
            new Service(
                identifier: ImageStorageService::class . '.download',
                class: ImageStorageService::class,
                parameters: [ROOT_DIR . self::TEST_BASE_DIR . '/download', FileSystemAccessService::class],
            ),
            new Service(
                identifier: ImageVariantCleanupService::class,
                class: FailableImageVariantCleanupService::class,
                parameters: [
                    'thumbStorage' => ImageStorageService::class . '.thumb',
                    'sampleStorage' => ImageStorageService::class . '.sample',
                    'downloadStorage' => ImageStorageService::class . '.download',
                    'imageEntityService' => ImageEntityService::class,
                    'fileSystemAccessService' => FileSystemAccessService::class,
                    'loggingService' => LoggingService::class,
                    'imageFileCleanupService' => ImageFileCleanupService::class,
                    'failureControl' => self::$failureControl,
                ],
            ),
            new Service(
                identifier: CleanupImageVariantsExecutor::class,
                parameters: [
                    ImageVariantCleanupService::class,
                    self::lockFilePath(),
                    LoggingService::class,
                    Service::identifierFor(FileSystemAccessService::class, 'cli'),
                ],
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$failureControl->shouldFail = false;
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::TEST_BASE_DIR);
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::LOCK_BASE_DIR);
        foreach (['thumb', 'sample', 'download'] as $store) {
            self::createDirectory(ROOT_DIR . self::TEST_BASE_DIR . '/' . $store);
        }
        self::createDirectory(ROOT_DIR . self::LOCK_BASE_DIR);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::$failureControl->shouldFail = false;
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::TEST_BASE_DIR);
        FileSystemTestUtils::removeDirectoryRecursive(ROOT_DIR . self::LOCK_BASE_DIR);
    }

    public function testHelpListsTheCleanupImageVariantsCommand(): void
    {
        $result = $this->runCli(['app.php']);

        self::assertSame(0, $result['code']);
        self::assertSame([], $result['errors']);
        self::assertStringContainsString('--cleanup-image-variants', $result['output']);
        self::assertStringContainsString(
            'Delete stale temporary and unreferenced image variant files.',
            $result['output'],
        );
        self::assertStringContainsString(
            'Usage: --cleanup-image-variants [batch-size]',
            $result['output'],
        );
    }

    public function testCommandDeletesStaleAndOrphanedVariantsAcrossStoresKeepsReferencesAndIsIdempotent(): void
    {
        $wizard = $this->createUserFixture(
            'variant-cleanup-' . bin2hex(random_bytes(8)),
            'Variant Cleanup Test User',
            AccessLevel::WIZARD,
        );
        $referencedThumb = ImagePathLayout::fileName(hash('sha256', 'referenced-thumb'), 'avif');
        $sharedSample = ImagePathLayout::fileName(hash('sha256', 'shared-sample'), 'webp');
        $referencedDownload = ImagePathLayout::fileName(hash('sha256', 'referenced-download'), 'webp');
        $queuedThumb = ImagePathLayout::fileName(hash('sha256', 'queued-thumb'), 'avif');
        $queuedSample = ImagePathLayout::fileName(hash('sha256', 'queued-sample'), 'webp');
        $queuedDownload = ImagePathLayout::fileName(hash('sha256', 'queued-download'), 'webp');

        ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: (int)$wizard->getId(),
            status: ImageStatus::ACCEPTED,
            thumbFilename: $referencedThumb,
            sampleFilename: $sharedSample,
            downloadFilename: $referencedDownload,
        );
        ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: (int)$wizard->getId(),
            status: ImageStatus::PENDING_REVIEW,
            sampleFilename: $sharedSample,
        );
        ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: (int)$wizard->getId(),
            status: ImageStatus::ACCEPTED,
            thumbFilename: $queuedThumb,
            sampleFilename: $queuedSample,
            downloadFilename: $queuedDownload,
            deletedAt: new DateTime(),
        );

        $keptPaths = [
            self::createVariantFile('thumb', ImagePathLayout::relativePathForFileName($referencedThumb)),
            self::createVariantFile('sample', ImagePathLayout::relativePathForFileName($sharedSample)),
            self::createVariantFile('download', ImagePathLayout::relativePathForFileName($referencedDownload)),
            self::createVariantFile('thumb', ImagePathLayout::relativePathForFileName($queuedThumb)),
            self::createVariantFile('sample', ImagePathLayout::relativePathForFileName($queuedSample)),
            self::createVariantFile('download', ImagePathLayout::relativePathForFileName($queuedDownload)),
            self::createVariantFile('thumb', 'aa/unrelated.txt'),
            self::createVariantFile('sample', 'aa/.gitkeep'),
            self::createVariantFile(
                'thumb',
                'not-a-shard/' . ImagePathLayout::fileName(hash('sha256', 'ignored-non-shard'), 'avif')
                    . '.tmp-ignored',
            ),
        ];

        $deletedPaths = [
            self::createVariantFile(
                'thumb',
                ImagePathLayout::relativePath(hash('sha256', 'stale-thumb'), 'avif') . '.tmp-0123456789abcdef',
            ),
            self::createVariantFile(
                'sample',
                ImagePathLayout::relativePath(hash('sha256', 'stale-sample'), 'webp') . '.tmp-AbC123',
            ),
            self::createVariantFile(
                'download',
                ImagePathLayout::relativePath(hash('sha256', 'stale-download'), 'webp') . '.tmp-0000',
            ),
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

        $first = $this->runCli(['app.php', '--cleanup-image-variants']);

        self::assertSame(0, $first['code']);
        self::assertSame([], $first['errors']);
        self::assertSame(
            "Cleaned up 6 image variant file(s) (6 cleanup candidate(s) processed).\n",
            $first['output'],
        );
        foreach ($deletedPaths as $deletedPath) {
            self::assertFileDoesNotExist($deletedPath);
        }
        foreach ($keptPaths as $keptPath) {
            self::assertFileExists($keptPath);
        }
        $infoLog = file_get_contents(TestLogFiles::getInfoLogFilePath());
        self::assertIsString($infoLog);
        self::assertStringContainsString(
            'Image variant cleanup: Cleaned up 6 image variant file(s) (6 cleanup candidate(s) processed).',
            $infoLog,
        );

        $second = $this->runCli(['app.php', '--cleanup-image-variants']);

        self::assertSame(0, $second['code']);
        self::assertSame([], $second['errors']);
        self::assertSame(
            "Cleaned up 0 image variant file(s) (0 cleanup candidate(s) processed).\n",
            $second['output'],
        );
        foreach ($keptPaths as $keptPath) {
            self::assertFileExists($keptPath);
        }
        foreach ($deletedPaths as $deletedPath) {
            self::assertFileDoesNotExist($deletedPath);
        }
    }

    public function testInvalidBatchSizePrintsUsageWithoutChangingFiles(): void
    {
        $stalePath = self::createVariantFile(
            'thumb',
            ImagePathLayout::relativePath(hash('sha256', 'untouched-thumb'), 'avif') . '.tmp-token',
        );

        $result = $this->runCli(['app.php', '--cleanup-image-variants', '0']);

        self::assertSame(0, $result['code']);
        self::assertSame([], $result['errors']);
        self::assertSame(
            "Usage: --cleanup-image-variants [batch-size]\n"
            . "Batch size must be a positive integer; default is 100.\n",
            $result['output'],
        );
        self::assertFileExists($stalePath);
    }

    public function testLockContentionReturnsZeroWithoutMakingChanges(): void
    {
        $stalePath = self::createVariantFile(
            'thumb',
            ImagePathLayout::relativePath(hash('sha256', 'locked-thumb'), 'avif') . '.tmp-token',
        );
        $lockService = new FileSystemAccessService(ROOT_DIR . self::LOCK_BASE_DIR);
        $lock = $lockService->acquireLock(self::lockFilePath());
        self::assertNotNull($lock);

        try {
            $result = $this->runCli(['app.php', '--cleanup-image-variants']);
        } finally {
            $lock->release();
        }

        self::assertSame(0, $result['code']);
        self::assertSame([], $result['errors']);
        self::assertSame('', $result['output']);
        self::assertFileExists($stalePath);
    }

    public function testUnexpectedFailureReturnsNonZeroLogsErrorAndReleasesLock(): void
    {
        self::$failureControl->shouldFail = true;

        $result = $this->runCli(['app.php', '--cleanup-image-variants']);

        self::assertSame(1, $result['code']);
        self::assertSame('', $result['output']);
        self::assertCount(1, $result['errors']);
        self::assertStringContainsString('--cleanup-image-variants failed:', $result['errors'][0]);
        self::assertStringContainsString('simulated variant cleanup failure', $result['errors'][0]);
        $errorLog = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($errorLog);
        self::assertStringContainsString(
            'Image variant cleanup failed with RuntimeException: simulated variant cleanup failure',
            $errorLog,
        );

        self::$failureControl->shouldFail = false;
        $retry = $this->runCli(['app.php', '--cleanup-image-variants']);

        self::assertSame(0, $retry['code']);
        self::assertSame([], $retry['errors']);
        self::assertSame(
            "Cleaned up 0 image variant file(s) (0 cleanup candidate(s) processed).\n",
            $retry['output'],
        );
    }

    private static function lockFilePath(): string
    {
        return ROOT_DIR . self::LOCK_BASE_DIR . '/processing.lock';
    }

    private static function createVariantFile(string $store, string $relativePath): string
    {
        $path = ROOT_DIR . self::TEST_BASE_DIR . '/' . $store . '/' . $relativePath;
        self::createDirectory(dirname($path));
        file_put_contents($path, 'variant bytes');
        return $path;
    }

    private static function createDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            self::fail("Could not create test directory $path.");
        }
    }

    /**
     * @param list<string> $argv
     * @return array{code: int|null, output: string, errors: list<string>}
     */
    private function runCli(array $argv): array
    {
        $hadArgv = array_key_exists('argv', $GLOBALS);
        $originalArgv = $GLOBALS['argv'] ?? null;
        $GLOBALS['argv'] = $argv;
        self::setCliModeTest(true);
        $errors = [];
        $this->cliCommandHandler->setErrorWriter(static function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        ob_start();
        try {
            $code = $this->applicationCore->runCli();
        } finally {
            $output = ob_get_clean();
            self::setCliModeTest(false);
            if ($hadArgv) {
                $GLOBALS['argv'] = $originalArgv;
            } else {
                unset($GLOBALS['argv']);
            }
        }

        self::assertIsString($output);
        return ['code' => $code, 'output' => $output, 'errors' => $errors];
    }
}
