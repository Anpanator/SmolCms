<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\RouteEnum;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Image\ImagePathLayout;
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
        );
        $newerThumb = ImageTestUtils::storedFileName('newer-thumb');
        $newer = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 11:00:00'),
            thumbFilename: $newerThumb,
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
                ['id' => $newer->getId(), 'thumbSrc' => '/public/img/thumb/' . ImagePathLayout::relativePathForFileName($newerThumb), 'status' => 'accepted'],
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
        $thumbFilename = ImageTestUtils::storedFileName('detail-thumb');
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
        );
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);
        $tagName = 'image-detail-tag-' . bin2hex(random_bytes(3));
        $this->tagAssociationService->attachTagToImage($image->getId(), $tagName);

        self::assertSame(
            [
                'status' => 'accepted',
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
            '/public/img/thumb/' . ImagePathLayout::relativePathForFileName($thumbFilename),
            $this->imageQueryService->getThumbSrc($image),
        );
        self::assertNull($this->imageQueryService->getImageDetail(PHP_INT_MAX));
        self::assertNull($this->imageQueryService->getThumbSrc($this->imageWithoutThumb()));
    }

    public function testThumbSrcTrustsTheStoredFilenameEvenWhenTheFileIsMissing(): void
    {
        $thumbFilename = ImageTestUtils::storedFileName('missing-thumb');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            thumbFilename: $thumbFilename,
        );

        self::assertSame(
            '/public/img/thumb/' . ImagePathLayout::relativePathForFileName($thumbFilename),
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
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: PHP_INT_MAX,
            status: ImageStatus::ACCEPTED,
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
