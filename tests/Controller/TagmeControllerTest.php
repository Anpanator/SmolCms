<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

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
use SmolCms\Service\Image\ImageQueryService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\LoginWithAccessLevel;

class TagmeControllerTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private ImageQueryService $imageQueryService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    public function testRandomTagmeImageRequiresAuthenticationAndReturnsAnEligibleImageDetail(): void
    {
        $this->clearTagmeImages();
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateRandomRequest()->getStatus());

        $this->loginUser('tagme-user-' . bin2hex(random_bytes(5)), 'Tagme User');
        $userId = $this->sessionService->getUserData()->id;
        $acceptedTagged = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            $userId,
            status: ImageStatus::ACCEPTED,
        );
        $this->tagAssociationService->attachTagToImage($acceptedTagged->getId(), 'tagme');

        $acceptedUntagged = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            $userId,
            status: ImageStatus::ACCEPTED,
        );
        $this->tagAssociationService->attachTagToImage($acceptedUntagged->getId(), 'not-tagme-' . bin2hex(random_bytes(3)));

        $pendingTagged = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            $userId,
            status: ImageStatus::PENDING_REVIEW,
        );
        $this->tagAssociationService->attachTagToImage($pendingTagged->getId(), 'tagme');

        $response = $this->simulateRandomRequest();

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $returnedImage = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR)['image'];
        self::assertContains($returnedImage['id'], [$acceptedTagged->getId(), $pendingTagged->getId()]);
        self::assertSame($this->imageQueryService->getImageDetail($returnedImage['id']), $returnedImage);
    }

    public function testRandomTagmeImageReturnsPendingTagmeImageForTheGame(): void
    {
        $this->clearTagmeImages();
        $this->loginUser('tagme-empty-user-' . bin2hex(random_bytes(5)), 'Tagme Empty User');
        $userId = $this->sessionService->getUserData()->id;
        $pendingTagged = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            $userId,
            status: ImageStatus::PENDING_REVIEW,
        );
        $this->tagAssociationService->attachTagToImage($pendingTagged->getId(), 'tagme');

        $response = $this->simulateRandomRequest();

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(
            ['image' => $this->imageQueryService->getImageDetail($pendingTagged->getId())],
            json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR),
        );
    }

    public function testForeignPendingReviewTargetUsesMinimalGameDtoAfterDecoyRemoval(): void
    {
        $this->clearTagmeImages();
        $ownerLogin = 'tagme-owner-' . bin2hex(random_bytes(5));
        $this->loginUser($ownerLogin, 'Tagme Owner');
        $ownerId = $this->sessionService->getUserData()->id;
        $this->loginUser('tagme-attacker-' . bin2hex(random_bytes(5)), 'Tagme Attacker');
        $target = $this->createGameImage($ownerId, ImageStatus::PENDING_REVIEW, 'tagme-target');
        $decoy = $this->createGameImage($ownerId, ImageStatus::PENDING_REVIEW, 'tagme-decoy');

        $removed = $this->simulateTagRemove($decoy->getId(), 'tagme');
        self::assertSame(HttpStatus::NO_CONTENT, $removed->getStatus());

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $response = $this->simulateRandomRequest();
            self::assertSame(HttpStatus::OK, $response->getStatus());
            $returnedImage = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR)['image'];
            self::assertSame($target->getId(), $returnedImage['id']);
            self::assertSame(['id', 'rating', 'sampleSrc', 'downloadSrc', 'tags'], array_keys($returnedImage));
            self::assertNotSame(
                $this->imageQueryService->getImageDetail($target->getId()),
                $returnedImage,
                'The random game response must not be the regular detail DTO.',
            );
        }

        $directDetail = $this->simulateImageDetail($target->getId());
        self::assertSame(HttpStatus::FORBIDDEN, $directDetail->getStatus());

        $this->loginUser($ownerLogin, 'Tagme Owner');
        $ownerResponse = $this->simulateRandomRequest();
        self::assertSame(HttpStatus::OK, $ownerResponse->getStatus());
        self::assertSame(
            $this->imageQueryService->getImageDetail($target->getId()),
            json_decode((string)$ownerResponse->getContent(), true, JSON_THROW_ON_ERROR)['image'],
            'The owner must retain the regular detail DTO.',
        );

        $this->loginUserWithAccessLevel('tagme-mod-' . bin2hex(random_bytes(5)), 'Tagme Mod', AccessLevel::MOD);
        $moderatorResponse = $this->simulateRandomRequest();
        self::assertSame(HttpStatus::OK, $moderatorResponse->getStatus());
        self::assertSame(
            $this->imageQueryService->getImageDetail($target->getId()),
            json_decode((string)$moderatorResponse->getContent(), true, JSON_THROW_ON_ERROR)['image'],
            'Moderators must retain the regular detail DTO.',
        );
    }

    public function testForeignAcceptedRandomImageRetainsFullDetail(): void
    {
        $this->clearTagmeImages();
        $this->loginUser('tagme-accepted-owner-' . bin2hex(random_bytes(5)), 'Accepted Owner');
        $ownerId = $this->sessionService->getUserData()->id;
        $accepted = $this->createGameImage($ownerId, ImageStatus::ACCEPTED, 'tagme-accepted');
        $this->loginUser('tagme-accepted-foreign-' . bin2hex(random_bytes(5)), 'Accepted Foreign');

        $response = $this->simulateRandomRequest();

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(
            $this->imageQueryService->getImageDetail($accepted->getId()),
            json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR)['image'],
        );
    }

    public function testRandomTagmeImageIncludesRatingInFullAndMinimalResponses(): void
    {
        $this->clearTagmeImages();
        $this->loginUser('tagme-rating-owner-' . bin2hex(random_bytes(5)), 'Tagme Rating Owner');
        $ownerId = $this->sessionService->getUserData()->id;
        $accepted = $this->createGameImage(
            $ownerId,
            ImageStatus::ACCEPTED,
            'tagme-rating-accepted',
            ImageRating::NUDITY,
        );
        $this->loginUser('tagme-rating-viewer-' . bin2hex(random_bytes(5)), 'Tagme Rating Viewer');

        $acceptedResponse = $this->simulateRandomRequest();
        self::assertSame(HttpStatus::OK, $acceptedResponse->getStatus());
        $acceptedBody = json_decode((string)$acceptedResponse->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame($accepted->getId(), $acceptedBody['image']['id']);
        self::assertSame('nudity', $acceptedBody['image']['rating']);

        $this->sessionService->destroySession();
        $this->tagAssociationService->detachTagFromImage($accepted->getId(), 'tagme');
        $this->loginUser('tagme-rating-owner2-' . bin2hex(random_bytes(5)), 'Tagme Rating Owner 2');
        $owner2Id = $this->sessionService->getUserData()->id;
        $pending = $this->createGameImage(
            $owner2Id,
            ImageStatus::PENDING_REVIEW,
            'tagme-rating-pending',
            ImageRating::HARDCORE,
        );
        $this->loginUser('tagme-rating-viewer2-' . bin2hex(random_bytes(5)), 'Tagme Rating Viewer 2');

        $pendingResponse = $this->simulateRandomRequest();
        self::assertSame(HttpStatus::OK, $pendingResponse->getStatus());
        $pendingBody = json_decode((string)$pendingResponse->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame($pending->getId(), $pendingBody['image']['id']);
        self::assertSame('hardcore', $pendingBody['image']['rating']);
        self::assertSame(['id', 'rating', 'sampleSrc', 'downloadSrc', 'tags'], array_keys($pendingBody['image']));
    }

    public function testRandomTagmeImageReturnsNotFoundWhenNoEligibleImageHasTagme(): void
    {
        $this->clearTagmeImages();
        $this->loginUser('tagme-no-image-user-' . bin2hex(random_bytes(5)), 'Tagme No Image User');
        ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            $this->sessionService->getUserData()->id,
            status: ImageStatus::PENDING_REVIEW,
        );

        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateRandomRequest()->getStatus());
    }

    public function testRandomTagmeImageSkipsQueuedImages(): void
    {
        $this->clearTagmeImages();
        $this->loginUser('tagme-queued-user-' . bin2hex(random_bytes(5)), 'Tagme Queued User');
        $userId = $this->sessionService->getUserData()->id;
        $queued = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            $userId,
            status: ImageStatus::ACCEPTED,
            deletedAt: new \DateTime('2026-10-20 09:00:00'),
        );
        $this->tagAssociationService->attachTagToImage($queued->getId(), 'tagme');

        self::assertSame(HttpStatus::NOT_FOUND, $this->simulateRandomRequest()->getStatus());
    }

    private function createGameImage(
        int          $userId,
        ImageStatus  $status,
        string       $prefix,
        ?ImageRating $rating = null,
    ): ImageEntity
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            $userId,
            status: $status,
            sampleFilename: hash('sha256', $prefix . '-sample') . '.webp',
            downloadFilename: hash('sha256', $prefix . '-download') . '.webp',
            rating: $rating,
        );
        $this->tagAssociationService->attachTagToImage($image->getId(), 'tagme');
        for ($index = 0; $index < 10; $index++) {
            $this->tagAssociationService->attachTagToImage($image->getId(), $prefix . '-tag-' . $index);
        }
        return $image;
    }

    private function simulateImageDetail(int $imageId): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/detail'),
            method: HttpMethod::GET,
            getParams: ['id' => (string)$imageId],
        ));
    }

    private function simulateTagRemove(int $imageId, string $tagName): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/tags/remove'),
            method: HttpMethod::POST,
            postParams: ['imageId' => $imageId, 'tag' => $tagName],
        ));
    }

    private function simulateRandomRequest(): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/tagme/random'),
            method: HttpMethod::GET,
        ));
    }

    private function clearTagmeImages(): void
    {
        foreach (ImageStatus::cases() as $status) {
            foreach ($this->imageEntityService->findByStatus($status, includeDeleted: true) as $image) {
                if ($image->getId() !== null) {
                    $this->tagAssociationService->detachTagFromImage($image->getId(), 'tagme');
                }
            }
        }
    }
}
