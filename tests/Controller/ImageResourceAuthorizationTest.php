<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\LoginWithAccessLevel;
use SmolCms\TestUtils\TestServices\QueryCountingPdo;
use SmolCms\TestUtils\UserFixtureTrait;

/**
 * Locks the non-moderation image route-to-policy matrix documented in
 * docs/security-considerations.adoc. Each addressed route loads the resource
 * once and applies its named ImageAccessPolicy capability:
 * 401 for the authentication gate, 403 for a denied resource, 404 for an
 * unknown resource (and for tagme/random when no eligible image exists), and
 * 400 for malformed input.
 */
class ImageResourceAuthorizationTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;
    use UserFixtureTrait;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: PDO::class,
                class: QueryCountingPdo::class,
                parameters: ['sqlite::memory:'],
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        ImageTestUtils::cleanImageDirs();
        $this->createUserFixture('resource-default-one-' . bin2hex(random_bytes(4)), 'Resource Uploader One');
        $this->createUserFixture('resource-default-two-' . bin2hex(random_bytes(4)), 'Resource Uploader Two');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ImageTestUtils::cleanImageDirs();
    }

    public function testAnonymousImageRouteMatrix(): void
    {
        $acceptedSample = ImageTestUtils::randomChecksum() . '.webp';
        $acceptedDownload = ImageTestUtils::randomChecksum() . '.jpeg';
        $accepted = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            sampleFilename: $acceptedSample,
            downloadFilename: $acceptedDownload,
            rating: ImageRating::SAFE,
        );
        ImageTestUtils::writeImageFile(IMAGE_SAMPLE_DIR, $acceptedSample);
        ImageTestUtils::writeImageFile(IMAGE_DOWNLOAD_DIR, $acceptedDownload);

        $pendingSample = ImageTestUtils::randomChecksum() . '.webp';
        $pendingDownload = ImageTestUtils::randomChecksum() . '.jpeg';
        $pending = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 2,
            status: ImageStatus::PENDING_REVIEW,
            sampleFilename: $pendingSample,
            downloadFilename: $pendingDownload,
        );
        ImageTestUtils::writeImageFile(IMAGE_SAMPLE_DIR, $pendingSample);
        ImageTestUtils::writeImageFile(IMAGE_DOWNLOAD_DIR, $pendingDownload);

        $markerTag = 'resource-matrix-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($markerTag);
        $this->tagAssociationService->attachTagToImage($accepted->getId(), $markerTag);
        $this->tagAssociationService->attachTagToImage($pending->getId(), $markerTag);

        self::assertSame(HttpStatus::OK, $this->simulateDetailRequest($accepted)->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateDetailRequest($pending)->getStatus());
        self::assertSame(HttpStatus::OK, $this->simulateNeighborRequest($accepted, 'next')->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateNeighborRequest($pending, 'next')->getStatus());
        self::assertSame(HttpStatus::OK, $this->simulateSampleRequest($acceptedSample)->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateSampleRequest($pendingSample)->getStatus());
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateDownloadRequest($acceptedDownload)->getStatus());
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateDownloadRequest($pendingDownload)->getStatus());
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateAddTagsRequest($pending->getId())->getStatus());
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateRemoveTagRequest($pending->getId())->getStatus());
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateSuggestionRequest($pending->getId())->getStatus());
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateTagmeRandomRequest()->getStatus());

        $list = $this->simulateListRequest(['tags' => $markerTag]);
        self::assertSame(HttpStatus::OK, $list->getStatus());
        $body = json_decode((string)$list->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(1, $body['total'], 'the filtered list exposes only accepted images to anonymous visitors.');
        self::assertSame([$accepted->getId()], array_column($body['images'], 'id'));
    }

    public function testAuthenticatedImageRouteMatrixRejectsForeignPendingReviewImage(): void
    {
        $this->loginUserWithAccessLevel(
            'resource-matrix-viewer',
            'Resource Matrix Viewer',
            AccessLevel::FELLOW,
        );
        $viewer = $this->sessionService->getUserData();
        self::assertNotNull($viewer);

        $sampleFilename = ImageTestUtils::randomChecksum() . '.webp';
        $downloadFilename = ImageTestUtils::randomChecksum() . '.jpeg';
        $foreignPending = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
            sampleFilename: $sampleFilename,
            downloadFilename: $downloadFilename,
        );
        ImageTestUtils::writeImageFile(IMAGE_SAMPLE_DIR, $sampleFilename);
        ImageTestUtils::writeImageFile(IMAGE_DOWNLOAD_DIR, $downloadFilename);

        $markerTag = 'resource-matrix-viewer-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($markerTag);
        $this->tagAssociationService->attachTagToImage($foreignPending->getId(), $markerTag);

        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateDetailRequest($foreignPending)->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateNeighborRequest($foreignPending, 'next')->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateSampleRequest($sampleFilename)->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateDownloadRequest($downloadFilename)->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateAddTagsRequest($foreignPending->getId())->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateRemoveTagRequest($foreignPending->getId())->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateSuggestionRequest($foreignPending->getId())->getStatus());
        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateTagmeRandomRequest()->getStatus());

        $list = $this->simulateListRequest(['tags' => $markerTag]);
        self::assertSame(HttpStatus::OK, $list->getStatus());
        $body = json_decode((string)$list->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(0, $body['total'], 'a regular viewer cannot list another user\'s pending-review image.');
    }

    public function testTagmeTagExtendsSampleDownloadTaggingAndSuggestionsButNotDetail(): void
    {
        $this->loginUserWithAccessLevel(
            'resource-matrix-tagme',
            'Resource Matrix Tagme',
            AccessLevel::FELLOW,
        );
        $viewer = $this->sessionService->getUserData();
        self::assertNotNull($viewer);

        $sampleFilename = ImageTestUtils::randomChecksum() . '.webp';
        $downloadFilename = ImageTestUtils::randomChecksum() . '.jpeg';
        $pending = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
            sampleFilename: $sampleFilename,
            downloadFilename: $downloadFilename,
        );
        ImageTestUtils::writeImageFile(IMAGE_SAMPLE_DIR, $sampleFilename);
        ImageTestUtils::writeImageFile(IMAGE_DOWNLOAD_DIR, $downloadFilename);
        $this->tagAssociationService->attachTagToImage($pending->getId(), 'tagme');
        $this->tagService->createTag('matrix-tag');

        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateDetailRequest($pending)->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateNeighborRequest($pending, 'next')->getStatus());
        self::assertSame(HttpStatus::OK, $this->simulateSampleRequest($sampleFilename)->getStatus());
        self::assertSame(HttpStatus::OK, $this->simulateDownloadRequest($downloadFilename)->getStatus());
        self::assertSame(HttpStatus::OK, $this->simulateAddTagsRequest($pending->getId())->getStatus());
        self::assertSame(HttpStatus::NO_CONTENT, $this->simulateRemoveTagRequest($pending->getId())->getStatus());
        self::assertSame(
            HttpStatus::CREATED,
            $this->simulateSuggestionRequest($pending->getId())->getStatus(),
        );
        self::assertSame(HttpStatus::OK, $this->simulateTagmeRandomRequest()->getStatus());
    }

    public function testUnknownResourcesReturnNotFound(): void
    {
        $this->loginUserWithAccessLevel(
            'resource-matrix-unknown',
            'Resource Matrix Unknown',
            AccessLevel::FELLOW,
        );
        $unknownFilename = ImageTestUtils::randomChecksum() . '.webp';

        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateDetailRequest(99999)->getStatus());
        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateNeighborRequest(99999, 'next')->getStatus());
        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateSampleRequest($unknownFilename)->getStatus());
        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateDownloadRequest($unknownFilename)->getStatus());
        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateAddTagsRequest(99999)->getStatus());
        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateRemoveTagRequest(99999)->getStatus());
        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateSuggestionRequest(99999)->getStatus());
        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateTagmeRandomRequest()->getStatus());
    }

    public function testMalformedResourcesReturnBadRequestBeforeAuthorization(): void
    {
        $this->loginUserWithAccessLevel(
            'resource-matrix-malformed',
            'Resource Matrix Malformed',
            AccessLevel::FELLOW,
        );

        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateDetailRequest(0)->getStatus());
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateNeighborRequest(0, 'next')->getStatus());
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateSampleRequest('not-a-file')->getStatus());
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateDownloadRequest('not-a-file')->getStatus());
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateAddTagsRequest(0)->getStatus());
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateRemoveTagRequest(0)->getStatus());
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateSuggestionRequest(0)->getStatus());
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateListRequest(['page' => '0'])->getStatus());
    }

    public function testDetailAndNeighborLoadTheAddressedImageOnce(): void
    {
        $accepted = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            rating: ImageRating::SAFE,
        );
        $neighbor = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            rating: ImageRating::SAFE,
        );

        $queryCountingPdo = $this->queryCountingPdo();
        $queryCountingPdo->resetQueries();
        self::assertSame(HttpStatus::OK, $this->simulateDetailRequest($accepted)->getStatus());
        self::assertSame(
            1,
            $this->countAddressedImageLookups(),
            "detail must load image {$accepted->getId()} once.\n" . $this->formatQueries(),
        );

        $queryCountingPdo->resetQueries();
        self::assertSame(HttpStatus::OK, $this->simulateNeighborRequest($accepted, 'next')->getStatus());
        self::assertSame(
            1,
            $this->countAddressedImageLookups(),
            "neighbor must load image {$accepted->getId()} once before querying {$neighbor->getId()}.\n"
            . $this->formatQueries(),
        );

        $this->loginUser('resource-matrix-load-owner', 'Resource Matrix Load Owner');
        $owner = $this->sessionService->getUserData();
        self::assertNotNull($owner);
        $foreignPending = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::PENDING_REVIEW,
        );
        $queryCountingPdo->resetQueries();
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateDetailRequest($foreignPending)->getStatus());
        self::assertSame(
            1,
            $this->countAddressedImageLookups(),
            'a denied detail request must reuse its single loaded image.',
        );
    }

    private function queryCountingPdo(): QueryCountingPdo
    {
        self::assertInstanceOf(QueryCountingPdo::class, $this->pdo);
        return $this->pdo;
    }

    private function countAddressedImageLookups(): int
    {
        return $this->queryCountingPdo()->countQueries(
            '/^\s*SELECT\b.*\bFROM\s+image\b.*\bid\s*=\s*:id\b/is',
        );
    }

    private function formatQueries(): string
    {
        return implode("\n", $this->queryCountingPdo()->getQueries());
    }

    private function simulateDetailRequest(ImageEntity|int $resource): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/detail'),
            method: HttpMethod::GET,
            getParams: ['id' => (string)$this->resourceId($resource)],
        ));
    }

    private function simulateNeighborRequest(ImageEntity|int $resource, string $direction): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/neighbor'),
            method: HttpMethod::GET,
            getParams: ['id' => (string)$this->resourceId($resource), 'direction' => $direction],
        ));
    }

    private function resourceId(ImageEntity|int $resource): int
    {
        return $resource instanceof ImageEntity ? (int)$resource->getId() : $resource;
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

    private function simulateAddTagsRequest(int $imageId): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/tags'),
            method: HttpMethod::POST,
            postParams: ['imageId' => $imageId, 'tags' => 'matrix-tag'],
        ));
    }

    private function simulateRemoveTagRequest(int $imageId): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/tags/remove'),
            method: HttpMethod::POST,
            postParams: ['imageId' => $imageId, 'tag' => 'matrix-tag'],
        ));
    }

    private function simulateSuggestionRequest(int $imageId): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/tag-suggestions'),
            method: HttpMethod::POST,
            postParams: ['imageId' => $imageId, 'tags' => 'matrix-suggestion'],
        ));
    }

    private function simulateTagmeRandomRequest(): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/tagme/random'),
            method: HttpMethod::GET,
        ));
    }

    private function simulateListRequest(array $params): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/images'),
            method: HttpMethod::GET,
            getParams: $params,
        ));
    }
}
