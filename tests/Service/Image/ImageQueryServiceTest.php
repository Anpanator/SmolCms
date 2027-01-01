<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\RouteEnum;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class ImageQueryServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private ImageQueryService $imageQueryService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    protected function setUp(): void
    {
        parent::setUp();
        ImageTestUtils::cleanImageDirs();
        $this->createUserFixture('image-query-default-' . bin2hex(random_bytes(4)), 'Query Default Uploader');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ImageTestUtils::cleanImageDirs();
    }

    public function testImagePageMapsImageSummariesAndPageTagCloud(): void
    {
        $tagName = 'query-page-' . bin2hex(random_bytes(4));
        $older = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 10:00:00'),
            rating: ImageRating::SAFE,
        );
        $newerThumb = ImageTestUtils::storedFileName('newer-thumb', 'avif');
        $newer = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 11:00:00'),
            thumbFilename: $newerThumb,
            rating: ImageRating::QUESTIONABLE,
        );
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $newerThumb);
        $pending = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-10-01 12:00:00'),
        );
        foreach ([$older, $newer, $pending] as $image) {
            $this->tagAssociationService->attachTagToImage($image->getId(), $tagName);
        }

        $result = $this->imageQueryService->getImagePage(1, [$tagName, strtoupper($tagName), '']);

        self::assertSame(
            [
                ['id' => $newer->getId(), 'thumbSrc' => ImageTestUtils::expectedThumbSrc($newerThumb), 'status' => 'accepted'],
                ['id' => $older->getId(), 'thumbSrc' => null, 'status' => 'accepted'],
            ],
            $result['images'],
        );
        self::assertSame(1, $result['page']);
        self::assertSame(20, $result['perPage']);
        self::assertSame(2, $result['total']);
        self::assertSame([['name' => $tagName, 'imageCount' => 2]], $result['tags']);
    }

    public function testImageDetailMapsUploaderVariantUrlsAndTags(): void
    {
        $user = $this->createUserFixture('image-detail-' . bin2hex(random_bytes(4)), 'Image Detail Uploader');
        $thumbFilename = ImageTestUtils::storedFileName('detail-thumb', 'avif');
        $sampleFilename = ImageTestUtils::storedFileName('detail-sample');
        $downloadFilename = ImageTestUtils::storedFileName('detail-download');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-03 14:15:16'),
            thumbFilename: $thumbFilename,
            sampleFilename: $sampleFilename,
            downloadFilename: $downloadFilename,
            rating: ImageRating::SAFE,
        );
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);
        $tagName = 'image-detail-tag-' . bin2hex(random_bytes(3));
        $this->tagAssociationService->attachTagToImage($image->getId(), $tagName);

        self::assertSame(
            [
                'status' => 'accepted',
                'rating' => 'safe',
                'id' => $image->getId(),
                'uploadDate' => '2026-10-03 14:15:16',
                'uploaderId' => $user->getId(),
                'uploader' => 'Image Detail Uploader',
                'width' => 100,
                'height' => 50,
                'format' => 'jpeg',
                'fileSize' => 1234,
                'sampleSrc' => RouteEnum::API_IMAGE_SAMPLE->path() . '?name=' . rawurlencode($sampleFilename),
                'downloadSrc' => RouteEnum::API_IMAGE_DOWNLOAD->path() . '?name=' . rawurlencode($downloadFilename),
                'tags' => [$tagName],
            ],
            $this->imageQueryService->getImageDetail($image->getId()),
        );
        self::assertSame(
            ImageTestUtils::expectedThumbSrc($thumbFilename),
            $this->imageQueryService->getThumbSrc($image),
        );
        self::assertSame(
            [
                'id' => $image->getId(),
                'rating' => 'safe',
                'sampleSrc' => RouteEnum::API_IMAGE_SAMPLE->path() . '?name=' . rawurlencode($sampleFilename),
                'downloadSrc' => RouteEnum::API_IMAGE_DOWNLOAD->path() . '?name=' . rawurlencode($downloadFilename),
                'tags' => [$tagName],
            ],
            $this->imageQueryService->getTagmeGameForEntity($image),
        );
        self::assertNull($this->imageQueryService->getImageDetail(PHP_INT_MAX));
        self::assertNull($this->imageQueryService->getThumbSrc($this->imageWithoutThumb()));
    }

    public function testImagePageSupportsRatingFilterForAnonymousAndAuthenticatedViewers(): void
    {
        $safe = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 10:00:00'),
            rating: ImageRating::SAFE,
        );
        $nudity = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 11:00:00'),
            rating: ImageRating::NUDITY,
        );

        $anonymousSafe = $this->imageQueryService->getImagePage(1, [], null, false, ImageRating::SAFE);
        self::assertSame(1, $anonymousSafe['total']);
        self::assertSame([$safe->getId()], array_column($anonymousSafe['images'], 'id'));

        $anonymousNudity = $this->imageQueryService->getImagePage(1, [], null, false, ImageRating::NUDITY);
        self::assertSame(0, $anonymousNudity['total']);
        self::assertSame([], $anonymousNudity['images']);

        $authenticatedNudity = $this->imageQueryService->getImagePage(1, [], 42, false, ImageRating::NUDITY);
        self::assertSame(1, $authenticatedNudity['total']);
        self::assertSame([$nudity->getId()], array_column($authenticatedNudity['images'], 'id'));
    }

    public function testImageDetailAndTagmeGameReportNullForUnratedImages(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            rating: null,
        );

        $detail = $this->imageQueryService->getImageDetail($image->getId());
        $game = $this->imageQueryService->getTagmeGameForEntity($image);

        self::assertNotNull($detail);
        self::assertNull($detail['rating']);
        self::assertNull($game['rating']);
    }

    public function testThumbSrcTrustsTheStoredFilenameEvenWhenTheFileIsMissing(): void
    {
        $thumbFilename = ImageTestUtils::storedFileName('missing-thumb', 'avif');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            thumbFilename: $thumbFilename,
        );

        self::assertSame(
            ImageTestUtils::expectedThumbSrc($thumbFilename),
            $this->imageQueryService->getThumbSrc($image),
        );
    }

    public static function malformedThumbFilenameProvider(): array
    {
        return [
            'path traversal' => ['../escape.avif'],
            'dot-prefixed basename' => ['..escape.avif'],
            'leading dot' => ['.hidden.avif'],
            'unsupported extension' => [str_repeat('a', 64) . '.gif'],
            'non-avif thumbnail extension' => [str_repeat('a', 64) . '.webp'],
        ];
    }

    #[DataProvider('malformedThumbFilenameProvider')]
    public function testThumbSrcIsNullWhenTheStoredFilenameIsMalformed(string $thumbFilename): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            thumbFilename: $thumbFilename,
        );

        self::assertNull($this->imageQueryService->getThumbSrc($image));
    }

    public function testImageDetailUsesNullUploaderFieldsWhenUploaderIsMissing(): void
    {
        $image = $this->withForeignKeysDisabled(
            fn(): ImageEntity => ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: PHP_INT_MAX,
                status: ImageStatus::ACCEPTED,
            ),
        );

        $detail = $this->imageQueryService->getImageDetail($image->getId());

        self::assertNotNull($detail);
        self::assertNull($detail['uploaderId']);
        self::assertNull($detail['uploader']);
    }

    private function imageWithoutThumb(): ImageEntity
    {
        return new ImageEntity(
            id: 0,
            userId: 1,
            uploadDate: new DateTime('2026-10-03 14:15:16'),
            status: ImageStatus::ACCEPTED,
            checksum: ImageTestUtils::randomChecksum(),
            originalExtension: 'jpeg',
        );
    }
}
