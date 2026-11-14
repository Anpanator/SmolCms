<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use ReflectionMethod;
use SmolCms\Controller\ImageApiController;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\Attribute\AuthorizedResource;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImageDetailResourcePolicy;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\LoginWithAccessLevel;

class ImageResourceAuthorizationTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private SessionService $sessionService;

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

    public function testImageDetailAndNeighborHandlersDeclareTheResourcePolicy(): void
    {
        foreach (['getImageDetailAction', 'getImageNeighborAction'] as $handler) {
            $attributes = (new ReflectionMethod(ImageApiController::class, $handler))
                ->getAttributes(AuthorizedResource::class);
            self::assertCount(1, $attributes, "$handler must declare #[AuthorizedResource].");

            $authorizedResource = $attributes[0]->newInstance();
            self::assertSame('id', $authorizedResource->resourceIdParam);
            self::assertSame(ImageDetailResourcePolicy::class, $authorizedResource->policy);
        }
    }

    public function testAcceptedImageDetailRemainsPubliclyAccessible(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1000,
            status: ImageStatus::ACCEPTED,
        );

        $response = $this->simulateDetailRequest((string)$image->getId());

        self::assertSame(HttpStatus::OK, $response->getStatus());
    }

    public function testOwnerMayAccessOwnPendingReviewImageDetail(): void
    {
        $this->loginUser('resource-policy-owner', 'Resource Policy Owner');
        $owner = $this->sessionService->getUserData();
        self::assertNotNull($owner);
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $owner->id,
            status: ImageStatus::PENDING_REVIEW,
        );

        $response = $this->simulateDetailRequest((string)$image->getId());

        self::assertSame(HttpStatus::OK, $response->getStatus());
    }

    public function testOtherUserIsForbiddenOnPendingReviewDetailAndNeighborRoutes(): void
    {
        $this->loginUserWithAccessLevel(
            'resource-policy-viewer',
            'Resource Policy Viewer',
            AccessLevel::FELLOW,
        );
        $viewer = $this->sessionService->getUserData();
        self::assertNotNull($viewer);
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $viewer->id + 1000,
            status: ImageStatus::PENDING_REVIEW,
        );

        $detailResponse = $this->simulateDetailRequest((string)$image->getId());
        $neighborResponse = $this->simulateNeighborRequest((string)$image->getId(), 'next');

        self::assertSame(HttpStatus::FORBIDDEN, $detailResponse->getStatus());
        self::assertSame(HttpStatus::FORBIDDEN, $neighborResponse->getStatus());
    }

    public function testUnknownImageStillReturnsNotFound(): void
    {
        $response = $this->simulateDetailRequest('99999');

        self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
    }

    private function simulateDetailRequest(string $id): \SmolCms\Data\Response\Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/detail'),
            method: HttpMethod::GET,
            getParams: ['id' => $id],
        ));
    }

    private function simulateNeighborRequest(string $id, string $direction): \SmolCms\Data\Response\Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/neighbor'),
            method: HttpMethod::GET,
            getParams: ['id' => $id, 'direction' => $direction],
        ));
    }
}
