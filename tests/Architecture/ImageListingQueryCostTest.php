<?php
declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use DateTime;
use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\TestServices\CountingFileSystemAccessService;
use SmolCms\TestUtils\UserFixtureTrait;
use SmolCms\TestUtils\TestServices\FileSystemCallCounter;
use SmolCms\TestUtils\TestServices\QueryCountingPdo;

/**
 * Proves the listing cost is bounded by the page, not by the number of images:
 * one ordered page query, no PHP merge of limit+offset rows, and no per-image
 * filesystem checks.
 */
class ImageListingQueryCostTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    private const int IMAGE_COUNT = 500;
    private const int PAGE_SIZE = 20;
    private const int DEEP_PAGE_OFFSET = 400;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private ImageQueryService $imageQueryService;

    #[Autowire]
    private FileSystemAccessService $fileSystemAccessService;

    #[Autowire]
    private FileSystemCallCounter $fileSystemCallCounter;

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
                identifier: FileSystemCallCounter::class,
            ),
            new Service(
                identifier: FileSystemAccessService::class,
                class: CountingFileSystemAccessService::class,
                parameters: [FileSystemCallCounter::class, ...FS_APP_LEVEL_WHITELIST],
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        ImageTestUtils::cleanImageDirs();
        $this->createUserFixture('listing-default-one-' . bin2hex(random_bytes(4)), 'Listing Uploader One');
        $this->createUserFixture('listing-default-two-' . bin2hex(random_bytes(4)), 'Listing Uploader Two');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ImageTestUtils::cleanImageDirs();
    }

    public function testDeepVisiblePageUsesOneOrderedQueryAndReturnsOnlyThatPage(): void
    {
        $images = $this->seedImages();

        $expected = $this->expectedVisibleIds($images, viewerId: 1, includeAllPending: false);
        self::assertArrayHasKey(self::DEEP_PAGE_OFFSET, $expected);
        $expectedPage = array_slice($expected, self::DEEP_PAGE_OFFSET, self::PAGE_SIZE);

        $this->queryCountingPdo()->resetQueries();
        $page = $this->imageEntityService->findVisiblePage(
            self::PAGE_SIZE,
            self::DEEP_PAGE_OFFSET,
            [],
            1,
            false,
        );

        self::assertSame($expectedPage, $this->ids($page));
        self::assertSame(1, $this->countImagePageQueries(), $this->formatQueries());
        self::assertSame(0, $this->fileSystemCallCounter->fileExistsCalls);
    }

    public function testModeratorDeepPageAlsoUsesOneOrderedQuery(): void
    {
        $images = $this->seedImages();

        $expected = $this->expectedVisibleIds($images, viewerId: 1, includeAllPending: true);
        $expectedPage = array_slice($expected, self::DEEP_PAGE_OFFSET, self::PAGE_SIZE);

        $this->queryCountingPdo()->resetQueries();
        $page = $this->imageEntityService->findVisiblePage(
            self::PAGE_SIZE,
            self::DEEP_PAGE_OFFSET,
            [],
            1,
            true,
        );

        self::assertSame($expectedPage, $this->ids($page));
        self::assertSame(1, $this->countImagePageQueries(), $this->formatQueries());
    }

    public function testImagePagePerformsNoFilesystemChecksForStoredThumbnails(): void
    {
        for ($index = 0; $index < 25; $index++) {
            $uploadDate = new DateTime('2026-11-01 00:00:00');
            $uploadDate->modify('+' . $index . ' minutes');
            ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: 1,
                status: ImageStatus::ACCEPTED,
                uploadDate: $uploadDate,
                thumbFilename: ImageTestUtils::storedFileName('listing-' . $index, 'avif'),
                rating: ImageRating::SAFE,
            );
        }

        $this->queryCountingPdo()->resetQueries();
        $this->fileSystemCallCounter->reset();
        $page = $this->imageQueryService->getImagePage(1);

        self::assertCount(20, $page['images']);
        self::assertSame(25, $page['total']);
        foreach ($page['images'] as $image) {
            self::assertNotNull($image['thumbSrc']);
            self::assertMatchesRegularExpression(
                '/^\/public\/img\/thumb\/[0-9a-f]{2}\/[0-9a-f]{64}\.avif$/',
                $image['thumbSrc'],
            );
        }
        self::assertSame(0, $this->fileSystemCallCounter->fileExistsCalls);
        self::assertSame(0, $this->fileSystemCallCounter->readFileCalls);
        self::assertSame(0, $this->fileSystemCallCounter->listFilesCalls);
        self::assertSame(1, $this->countImagePageQueries(), $this->formatQueries());
        self::assertSame(2, $this->countImageSelectQueries(), $this->formatQueries());
    }

    /**
     * @return list<ImageEntity> Insertion order, so id order.
     */
    private function seedImages(): array
    {
        $images = [];
        $base = new DateTime('2026-10-01 00:00:00');
        for ($index = 1; $index <= self::IMAGE_COUNT; $index++) {
            $status = match (true) {
                $index % 17 === 0 => ImageStatus::PENDING,
                $index % 5 === 0 => ImageStatus::PENDING_REVIEW,
                default => ImageStatus::ACCEPTED,
            };
            $uploadDate = clone $base;
            $uploadDate->modify('+' . $index . ' minutes');
            $images[] = ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: $status === ImageStatus::PENDING_REVIEW && $index % 10 !== 0 ? 2 : 1,
                status: $status,
                uploadDate: $uploadDate,
                thumbFilename: $status === ImageStatus::PENDING
                    ? null
                    : ImageTestUtils::storedFileName('page-' . $index, 'avif'),
            );
        }

        return $images;
    }

    /**
     * @param list<ImageEntity> $images
     * @return list<int>
     */
    private function expectedVisibleIds(array $images, ?int $viewerId, bool $includeAllPending): array
    {
        $visible = $images
            |> array_filter(
                ?,
                static function (ImageEntity $image) use ($viewerId, $includeAllPending): bool {
                    if ($image->getStatus() === ImageStatus::ACCEPTED) {
                        return true;
                    }
                    if ($image->getStatus() !== ImageStatus::PENDING_REVIEW) {
                        return false;
                    }
                    return $includeAllPending || $image->getUserId() === $viewerId;
                },
            )
            |> array_values(...);
        usort($visible, static function (ImageEntity $left, ImageEntity $right): int {
            $dateOrder = $right->getUploadDate() <=> $left->getUploadDate();
            return $dateOrder !== 0 ? $dateOrder : ($right->getId() <=> $left->getId());
        });

        return $this->ids($visible);
    }

    /**
     * @param list<ImageEntity> $images
     * @return list<int>
     */
    private function ids(array $images): array
    {
        return array_map(
            static fn(ImageEntity $image): int => (int)$image->getId(),
            $images,
        );
    }

    private function queryCountingPdo(): QueryCountingPdo
    {
        self::assertInstanceOf(QueryCountingPdo::class, $this->pdo);
        return $this->pdo;
    }

    private function countImagePageQueries(): int
    {
        return $this->queryCountingPdo()->countQueries(
            '/^\s*SELECT\b.*\bFROM\s+image\b.*\bORDER BY\b.*\bLIMIT\b/is',
        );
    }

    private function countImageSelectQueries(): int
    {
        return $this->queryCountingPdo()->countQueries('/^\s*SELECT\b.*\bFROM\s+image\b/is');
    }

    private function formatQueries(): string
    {
        return implode("\n", $this->queryCountingPdo()->getQueries());
    }
}
