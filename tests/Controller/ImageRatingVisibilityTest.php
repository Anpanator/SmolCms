<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class ImageRatingVisibilityTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private SessionService $sessionService;

    protected function setUp(): void
    {
        parent::setUp();
        ImageTestUtils::cleanImageDirs();
        $this->createUserFixture('rating-visibility-default-' . bin2hex(random_bytes(4)), 'Rating Visibility Uploader');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ImageTestUtils::cleanImageDirs();
    }

    public function testAnonymousListTotalAndTagCloudOnlyIncludeSafeAndQuestionableAcceptedImages(): void
    {
        $prefix = 'rating-visibility-' . bin2hex(random_bytes(4));
        $alpha = $prefix . '-alpha';
        $zeta = $prefix . '-zeta';
        $restrictedOnly = $prefix . '-restricted';
        foreach ([$alpha, $zeta, $restrictedOnly, $prefix . '-all'] as $tagName) {
            $this->tagService->createTag($tagName);
        }

        $images = [];
        foreach ([
            'safe' => [ImageRating::SAFE, '2026-12-31 10:00:00'],
            'questionable' => [ImageRating::QUESTIONABLE, '2026-12-31 11:00:00'],
            'nudity' => [ImageRating::NUDITY, '2026-12-31 12:00:00'],
            'hardcore' => [ImageRating::HARDCORE, '2026-12-31 13:00:00'],
            'unrated' => [null, '2026-12-31 14:00:00'],
        ] as $label => [$rating, $uploadDate]) {
            $image = ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: 1,
                status: ImageStatus::ACCEPTED,
                uploadDate: new DateTime($uploadDate),
                rating: $rating,
            );
            $images[$label] = $image;
            $this->tagAssociationService->attachTagToImage($image->getId(), $alpha);
            $this->tagAssociationService->attachTagToImage($image->getId(), $zeta);
            $this->tagAssociationService->attachTagToImage($image->getId(), $prefix . '-all');
        }
        $this->tagAssociationService->attachTagToImage($images['nudity']->getId(), $restrictedOnly);

        $anonymous = $this->simulateListRequest(['tags' => $prefix . '-all']);
        self::assertSame(HttpStatus::OK, $anonymous->getStatus());
        $body = json_decode((string)$anonymous->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(2, $body['total']);
        self::assertSame(
            [$images['questionable']->getId(), $images['safe']->getId()],
            array_column($body['images'], 'id'),
        );
        self::assertSame(
            [
                ['name' => $prefix . '-all', 'imageCount' => 2],
                ['name' => $alpha, 'imageCount' => 2],
                ['name' => $zeta, 'imageCount' => 2],
            ],
            $body['tags'],
        );

        $this->loginUser('rating-visibility-list-' . bin2hex(random_bytes(4)), 'Rating Visibility List');
        $authenticated = $this->simulateListRequest(['tags' => $prefix . '-all']);
        self::assertSame(HttpStatus::OK, $authenticated->getStatus());
        $authenticatedBody = json_decode((string)$authenticated->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(5, $authenticatedBody['total']);
        self::assertSame(
            [
                $images['unrated']->getId(),
                $images['hardcore']->getId(),
                $images['nudity']->getId(),
                $images['questionable']->getId(),
                $images['safe']->getId(),
            ],
            array_column($authenticatedBody['images'], 'id'),
        );
        self::assertSame(
            [
                ['name' => $prefix . '-all', 'imageCount' => 5],
                ['name' => $alpha, 'imageCount' => 5],
                ['name' => $zeta, 'imageCount' => 5],
                ['name' => $restrictedOnly, 'imageCount' => 1],
            ],
            $authenticatedBody['tags'],
        );
    }

    public function testAnonymousListPaginationAndTagCloudExcludeRestrictedImages(): void
    {
        $marker = 'rating-pagination-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($marker);
        $visibleIds = [];
        $base = new DateTime('2026-12-31 00:00:00');
        for ($index = 0; $index < 21; $index++) {
            $image = ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: 1,
                status: ImageStatus::ACCEPTED,
                uploadDate: (clone $base)->modify('+' . $index . ' minutes'),
                rating: $index % 2 === 0 ? ImageRating::SAFE : ImageRating::QUESTIONABLE,
            );
            $visibleIds[] = $image->getId();
            $this->tagAssociationService->attachTagToImage($image->getId(), $marker);
        }
        $restrictedIds = [];
        foreach ([ImageRating::NUDITY, ImageRating::HARDCORE, null] as $index => $rating) {
            $image = ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: 1,
                status: ImageStatus::ACCEPTED,
                uploadDate: (clone $base)->modify('+' . (60 + $index) . ' minutes'),
                rating: $rating,
            );
            $restrictedIds[] = $image->getId();
            $this->tagAssociationService->attachTagToImage($image->getId(), $marker);
        }

        $firstPage = json_decode(
            (string)$this->simulateListRequest(['tags' => $marker])->getContent(),
            true,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame(21, $firstPage['total']);
        self::assertCount(20, $firstPage['images']);
        self::assertSame(array_reverse(array_slice($visibleIds, 1)), array_column($firstPage['images'], 'id'));
        self::assertSame([['name' => $marker, 'imageCount' => 20]], $firstPage['tags']);
        foreach ($restrictedIds as $restrictedId) {
            self::assertNotContains($restrictedId, array_column($firstPage['images'], 'id'));
        }

        $secondPage = json_decode(
            (string)$this->simulateListRequest(['page' => '2', 'tags' => $marker])->getContent(),
            true,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame(21, $secondPage['total']);
        self::assertSame([$visibleIds[0]], array_column($secondPage['images'], 'id'));
        self::assertSame([['name' => $marker, 'imageCount' => 1]], $secondPage['tags']);
    }

    public function testAnonymousDetailNeighborAndSampleExcludeRestrictedOrUnratedImages(): void
    {
        $ratings = [
            'safe' => ImageRating::SAFE,
            'nudity' => ImageRating::NUDITY,
            'hardcore' => ImageRating::HARDCORE,
            'unrated' => null,
            'questionable' => ImageRating::QUESTIONABLE,
        ];
        $images = [];
        $sampleFiles = [];
        $downloadFiles = [];
        foreach ($ratings as $label => $rating) {
            $sampleFilename = ImageTestUtils::storedFileName('rating-sample-' . $label, 'webp');
            $downloadFilename = ImageTestUtils::storedFileName('rating-download-' . $label, 'jpeg');
            $image = ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: 1,
                status: ImageStatus::ACCEPTED,
                sampleFilename: $sampleFilename,
                downloadFilename: $downloadFilename,
                rating: $rating,
            );
            $images[$label] = $image;
            $sampleFiles[$label] = $sampleFilename;
            $downloadFiles[$label] = $downloadFilename;
            ImageTestUtils::writeImageFile(IMAGE_SAMPLE_DIR, $sampleFilename);
            ImageTestUtils::writeImageFile(IMAGE_DOWNLOAD_DIR, $downloadFilename);
        }

        foreach (['safe', 'questionable'] as $label) {
            $detail = $this->simulateDetailRequest($images[$label]->getId());
            self::assertSame(HttpStatus::OK, $detail->getStatus(), $label);
            self::assertSame(
                $ratings[$label]->value,
                json_decode((string)$detail->getContent(), true, JSON_THROW_ON_ERROR)['image']['rating'],
            );
            self::assertSame(
                HttpStatus::OK,
                $this->simulateSampleRequest($sampleFiles[$label])->getStatus(),
                $label,
            );
        }
        foreach (['nudity', 'hardcore', 'unrated'] as $label) {
            $detail = $this->simulateDetailRequest($images[$label]->getId());
            self::assertSame(HttpStatus::FORBIDDEN, $detail->getStatus(), $label);
            self::assertNull($detail->getContent(), $label);
            self::assertSame(
                HttpStatus::FORBIDDEN,
                $this->simulateSampleRequest($sampleFiles[$label])->getStatus(),
                $label,
            );
            self::assertSame(
                HttpStatus::UNAUTHORIZED,
                $this->simulateDownloadRequest($downloadFiles[$label])->getStatus(),
                $label,
            );
        }

        $anonymousNext = $this->simulateNeighborRequest($images['safe']->getId(), 'next');
        self::assertSame(HttpStatus::OK, $anonymousNext->getStatus());
        self::assertSame(
            ['id' => $images['questionable']->getId()],
            json_decode((string)$anonymousNext->getContent(), true, JSON_THROW_ON_ERROR),
        );
        $anonymousPrevious = $this->simulateNeighborRequest($images['questionable']->getId(), 'previous');
        self::assertSame(HttpStatus::OK, $anonymousPrevious->getStatus());
        self::assertSame(
            ['id' => $images['safe']->getId()],
            json_decode((string)$anonymousPrevious->getContent(), true, JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateNeighborRequest($images['nudity']->getId(), 'next')->getStatus(),
        );

        $this->loginUser('rating-visibility-auth-' . bin2hex(random_bytes(4)), 'Rating Visibility Auth');
        foreach ($ratings as $label => $rating) {
            $detail = $this->simulateDetailRequest($images[$label]->getId());
            self::assertSame(HttpStatus::OK, $detail->getStatus(), $label);
            self::assertSame(
                $rating?->value,
                json_decode((string)$detail->getContent(), true, JSON_THROW_ON_ERROR)['image']['rating'],
                $label,
            );
            self::assertSame(
                HttpStatus::OK,
                $this->simulateSampleRequest($sampleFiles[$label])->getStatus(),
                $label,
            );
            self::assertSame(
                HttpStatus::OK,
                $this->simulateDownloadRequest($downloadFiles[$label])->getStatus(),
                $label,
            );
        }
        $authenticatedNext = $this->simulateNeighborRequest($images['safe']->getId(), 'next');
        self::assertSame(HttpStatus::OK, $authenticatedNext->getStatus());
        self::assertSame(
            ['id' => $images['nudity']->getId()],
            json_decode((string)$authenticatedNext->getContent(), true, JSON_THROW_ON_ERROR),
        );
    }

    public function testAnonymousPublicProfileHidesRestrictedAndUnratedAcceptedUploads(): void
    {
        $target = $this->createUserFixture(
            'rating-profile-target-' . bin2hex(random_bytes(4)),
            'Rating Profile Target',
        );
        $targetId = IdTestUtils::requireId($target->getId());
        $uploads = [];
        $base = new DateTime('2026-12-31 00:00:00');
        foreach ([
            'safe' => [ImageRating::SAFE, 0],
            'questionable' => [ImageRating::QUESTIONABLE, 1],
            'nudity' => [ImageRating::NUDITY, 2],
            'hardcore' => [ImageRating::HARDCORE, 3],
            'unrated' => [null, 4],
        ] as $label => [$rating, $minutes]) {
            $uploads[$label] = ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: $targetId,
                status: ImageStatus::ACCEPTED,
                uploadDate: (clone $base)->modify('+' . $minutes . ' minutes'),
                thumbFilename: ImageTestUtils::storedFileName('rating-profile-' . $label, 'avif'),
                rating: $rating,
            );
        }
        ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $targetId,
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: (clone $base)->modify('+10 minutes'),
            thumbFilename: ImageTestUtils::storedFileName('rating-profile-pending', 'avif'),
            rating: ImageRating::SAFE,
        );

        $anonymous = $this->simulateUserProfileRequest($targetId);
        self::assertSame(HttpStatus::OK, $anonymous->getStatus());
        $anonymousBody = json_decode((string)$anonymous->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(
            [$uploads['questionable']->getId(), $uploads['safe']->getId()],
            array_column($anonymousBody['recentUploads'], 'id'),
        );

        $this->loginUser('rating-profile-viewer-' . bin2hex(random_bytes(4)), 'Rating Profile Viewer');
        $authenticated = $this->simulateUserProfileRequest($targetId);
        self::assertSame(HttpStatus::OK, $authenticated->getStatus());
        $authenticatedBody = json_decode((string)$authenticated->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(
            [
                $uploads['unrated']->getId(),
                $uploads['hardcore']->getId(),
                $uploads['nudity']->getId(),
                $uploads['questionable']->getId(),
                $uploads['safe']->getId(),
            ],
            array_column($authenticatedBody['recentUploads'], 'id'),
        );
    }

    private function simulateListRequest(array $params): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/images'),
            method: HttpMethod::GET,
            getParams: $params,
        ));
    }

    private function simulateDetailRequest(int $id): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/detail'),
            method: HttpMethod::GET,
            getParams: ['id' => (string)$id],
        ));
    }

    private function simulateNeighborRequest(int $id, string $direction): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/neighbor'),
            method: HttpMethod::GET,
            getParams: ['id' => (string)$id, 'direction' => $direction],
        ));
    }

    private function simulateSampleRequest(string $name): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/sample'),
            method: HttpMethod::GET,
            getParams: ['name' => $name],
        ));
    }

    private function simulateDownloadRequest(string $name): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/download'),
            method: HttpMethod::GET,
            getParams: ['name' => $name],
        ));
    }

    private function simulateUserProfileRequest(int $userId): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/user/profile'),
            method: HttpMethod::GET,
            getParams: ['id' => (string)$userId],
        ));
    }
}
