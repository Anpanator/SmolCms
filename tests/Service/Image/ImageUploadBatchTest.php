<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Upload\ImageUploadFailure;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageUploadService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Validation\ImageUploadValidator;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\TestServices\DuplicateOnRecheckHook;
use SmolCms\TestUtils\TestServices\DuplicateOnRecheckImageEntityService;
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

    #[Autowire]
    private DuplicateOnRecheckHook $duplicateOnRecheckHook;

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
                identifier: DuplicateOnRecheckHook::class,
            ),
            new Service(
                identifier: ImageEntityService::class,
                class: DuplicateOnRecheckImageEntityService::class,
                parameters: [
                    PDO::class,
                    CaseConverter::class,
                    QueryBuilder::class,
                    EntityAttributeProcessor::class,
                    TagAssociationService::class,
                    DuplicateOnRecheckHook::class,
                ],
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
        $this->duplicateOnRecheckHook->reset();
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
            ImageTestUtils::createUploadedFile('first.png', 'image.png'),
            ImageTestUtils::createUploadedFile('second.jpg', 'image.jpg'),
        ];

        $result = $this->imageUploadService->uploadBatch($files, $this->userId);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->failure);
        self::assertCount(2, $result->images);
        $extensions = $result->images
            |> array_map(static fn($image) => $image->getOriginalExtension(), ?);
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
            [ImageTestUtils::createUploadedFile('single.png', 'image.png')],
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
        $file = ImageTestUtils::createUploadedFile('first.png', 'image.png');
        self::assertTrue($this->imageUploadService->uploadBatch([$file], $this->userId)->isSuccess());

        $duplicate = $this->imageUploadService->uploadBatch([$file], $this->userId);

        self::assertSame(ImageUploadFailure::DUPLICATE, $duplicate->failure);
        self::assertSame([], $duplicate->images);
        self::assertCount(1, $this->imageEntityService->findByStatus(ImageStatus::PENDING));
    }

    public function testUploadBatchRejectsTheSameFileTwiceInOneBatch(): void
    {
        $file = ImageTestUtils::createUploadedFile('same.png', 'image.png');

        $result = $this->imageUploadService->uploadBatch([$file, $file], $this->userId);

        self::assertSame(ImageUploadFailure::DUPLICATE, $result->failure);
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
        self::assertFileDoesNotExist(
            IMAGE_STORAGE_DIR . '/' . hash('sha256', (string)file_get_contents($file->tempPath)) . '.png',
        );
    }

    public function testUploadBatchRejectsADuplicateFoundByTheTransactionRecheck(): void
    {
        $file = ImageTestUtils::createUploadedFile('race.png', 'image.png');
        $content = (string)file_get_contents(self::TEST_FILES . '/image.png');
        $checksum = hash('sha256', $content);
        $this->duplicateOnRecheckHook->duplicateOnCall = 2;

        $result = $this->imageUploadService->uploadBatch([$file], $this->userId);

        self::assertSame(ImageUploadFailure::DUPLICATE, $result->failure);
        self::assertSame([], $result->images);
        self::assertSame(2, $this->duplicateOnRecheckHook->calls);
        self::assertSame([], $this->imageEntityService->findByStatus(ImageStatus::PENDING));
        self::assertFileDoesNotExist(IMAGE_STORAGE_DIR . '/' . $checksum . '.png');
        self::assertSame([], $this->imageUploadAuditContexts());
    }

    public function testUploadBatchRejectsAnUnknownImageType(): void
    {
        $file = ImageTestUtils::createUploadedFile('notes.txt', 'forbidden.txt');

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
            [ImageTestUtils::createUploadedFile('single.png', 'image.png')],
            0,
        );
    }

    /** @return list<string> */
    private function imageUploadAuditContexts(): array
    {
        $entries = $this->auditLogQueryService->getRecentEntriesForUser($this->userId, 20)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::IMAGE_UPLOADED->value)
            |> array_values(...);

        return $entries
            |> array_map(static fn(array $entry): string => $entry['context'], ?);
    }
}
