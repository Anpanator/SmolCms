<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImageDetailResourcePolicy;
use SmolCms\Service\Tag\TagService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageDetailResourcePolicyTest extends SimpleTestCase
{
    private const int IMAGE_ID = 42;

    #[StubAttribute(ImageEntityService::class)]
    private ImageEntityService|Stub $imageEntityService;

    #[Mock(TagService::class)]
    private TagService|MockObject $tagService;

    private ImageDetailResourcePolicy $policy;

    private Request $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ImageDetailResourcePolicy(
            new ImageAccessPolicy($this->imageEntityService, $this->tagService),
        );
        // Detail visibility has no tagme exemption, so it never looks up tags.
        $this->tagService->expects(self::never())->method('getTagsForImage');
        $this->request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/detail'),
            method: HttpMethod::GET,
        );
    }

    public function testAnonymousCallerMayAccessAnAcceptedImage(): void
    {
        $this->imageEntityService
            ->method('findOneById')
            ->willReturn($this->createImage(ImageStatus::ACCEPTED));

        self::assertTrue($this->policy->canAccess(self::IMAGE_ID, null, $this->request));
    }

    public function testAnonymousCallerMayNotAccessAPendingReviewImage(): void
    {
        $this->imageEntityService
            ->method('findOneById')
            ->willReturn($this->createImage(ImageStatus::PENDING_REVIEW));

        self::assertFalse($this->policy->canAccess(self::IMAGE_ID, null, $this->request));
    }

    public function testUploaderMayAccessTheirOwnPendingReviewImage(): void
    {
        $this->imageEntityService
            ->method('findOneById')
            ->willReturn($this->createImage(ImageStatus::PENDING_REVIEW));

        self::assertTrue($this->policy->canAccess(
            self::IMAGE_ID,
            new SessionUserData(10, 'Owner', AccessLevel::NOVICE),
            $this->request,
        ));
    }

    public function testOtherUserMayNotAccessAForeignPendingReviewImage(): void
    {
        $this->imageEntityService
            ->method('findOneById')
            ->willReturn($this->createImage(ImageStatus::PENDING_REVIEW));

        self::assertFalse($this->policy->canAccess(
            self::IMAGE_ID,
            new SessionUserData(20, 'Other', AccessLevel::FELLOW),
            $this->request,
        ));
    }

    public function testModeratorMayAccessAForeignPendingReviewImage(): void
    {
        $this->imageEntityService
            ->method('findOneById')
            ->willReturn($this->createImage(ImageStatus::PENDING_REVIEW));

        self::assertTrue($this->policy->canAccess(
            self::IMAGE_ID,
            new SessionUserData(20, 'Moderator', AccessLevel::MOD),
            $this->request,
        ));
    }

    public function testUnknownImageIsLeftToTheHandlerForANotFoundResponse(): void
    {
        $this->imageEntityService
            ->method('findOneById')
            ->willReturn(null);

        self::assertTrue($this->policy->canAccess(999, null, $this->request));
    }

    private function createImage(ImageStatus $status): ImageEntity
    {
        return new ImageEntity(
            id: self::IMAGE_ID,
            userId: 10,
            uploadDate: new DateTime('2026-01-02 03:04:05'),
            status: $status,
            checksum: str_repeat('a', 64),
            originalExtension: 'jpeg',
        );
    }
}
