<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImageTagMutationPolicy;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub as StubAttribute;
use SmolCms\TestUtils\SimpleTestCase;

class ImageAccessPolicyTest extends SimpleTestCase
{
    private const int IMAGE_ID = 42;
    private const int OWNER_ID = 10;
    private const int OTHER_USER_ID = 20;

    #[StubAttribute(ImageEntityService::class)]
    private ImageEntityService|Stub $imageEntityService;

    #[Mock(TagAssociationService::class)]
    private TagAssociationService|MockObject $tagAssociationService;

    private ImageAccessPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ImageAccessPolicy(
            $this->imageEntityService,
            $this->tagAssociationService,
            new ImageTagMutationPolicy(),
        );
    }

    /**
     * Truth table over status x deleted x viewer x tagme for every scoped policy.
     *
     * @return iterable<string, array{string, ImageStatus, bool, AccessLevel, ?int, bool, bool}>
     */
    public static function policyProvider(): iterable
    {
        $viewers = [
            'anonymous' => [AccessLevel::NOVICE, null],
            'owner' => [AccessLevel::NOVICE, self::OWNER_ID],
            'other novice' => [AccessLevel::NOVICE, self::OTHER_USER_ID],
            'other fellow' => [AccessLevel::FELLOW, self::OTHER_USER_ID],
            'other moderator' => [AccessLevel::MOD, self::OTHER_USER_ID],
        ];
        $methods = [
            'canViewDetail',
            'canViewSampleForTagme',
            'canDownload',
            'canMutateTags',
            'canRate',
            'canSuggest',
        ];

        foreach ($methods as $method) {
            foreach (ImageStatus::cases() as $status) {
                foreach ([false, true] as $deleted) {
                    foreach ($viewers as $viewerName => [$accessLevel, $userId]) {
                        foreach ([false, true] as $tagme) {
                            yield sprintf(
                                '%s: %s, %s, %s, tagme=%s',
                                $method,
                                $status->value,
                                $deleted ? 'deleted' : 'active',
                                $viewerName,
                                $tagme ? 'yes' : 'no',
                            ) => [
                                $method,
                                $status,
                                $deleted,
                                $accessLevel,
                                $userId,
                                $tagme,
                                self::expected(
                                    $method,
                                    $status,
                                    $deleted,
                                    $accessLevel,
                                    $userId,
                                    $tagme,
                                ),
                            ];
                        }
                    }
                }
            }
        }
    }

    #[DataProvider('policyProvider')]
    public function testPolicyTruthTable(
        string $method,
        ImageStatus $status,
        bool $deleted,
        AccessLevel $accessLevel,
        ?int $userId,
        bool $tagme,
        bool $expected,
    ): void {
        $moderator = $accessLevel->value >= AccessLevel::MOD->value;
        $owner = $userId === self::OWNER_ID;
        $tagLookups = $method !== 'canViewDetail'
            && !($method === 'canSuggest' && $accessLevel->value < AccessLevel::FELLOW->value)
            && $status === ImageStatus::PENDING_REVIEW
            && !$deleted
            && $userId !== null
            && !$moderator
            && !$owner
            ? 1
            : 0;
        $this->tagAssociationService
            ->expects(self::exactly($tagLookups))
            ->method('getTagsForImage')
            ->willReturn($tagme ? ['tagme'] : ['other']);

        $image = new ImageEntity(
            id: self::IMAGE_ID,
            userId: self::OWNER_ID,
            uploadDate: new DateTime('2026-01-02 03:04:05'),
            status: $status,
            checksum: str_repeat('a', 64),
            originalExtension: 'jpeg',
            deletedAt: $deleted ? new DateTime('2026-02-03 04:05:06') : null,
            rating: ImageRating::SAFE,
        );

        self::assertSame(
            $expected,
            $this->policy->{$method}($image, $accessLevel, $userId),
        );
    }

    public function testCanViewAllPendingRequiresModerator(): void
    {
        $this->tagAssociationService->expects(self::never())->method('getTagsForImage');
        self::assertFalse($this->policy->canViewAllPending(AccessLevel::NOVICE));
        self::assertFalse($this->policy->canViewAllPending(AccessLevel::FELLOW));
        self::assertFalse($this->policy->canViewAllPending(AccessLevel::WIZARD));
        self::assertTrue($this->policy->canViewAllPending(AccessLevel::MOD));
        self::assertTrue($this->policy->canViewAllPending(AccessLevel::ADMIN));
    }

    public function testPublicAndOwnedImagesDoNotNeedATagLookup(): void
    {
        $accepted = new ImageEntity(
            id: self::IMAGE_ID,
            userId: self::OWNER_ID,
            uploadDate: new DateTime(),
            status: ImageStatus::ACCEPTED,
            checksum: str_repeat('b', 64),
            originalExtension: 'jpeg',
            rating: ImageRating::SAFE,
        );
        $this->tagAssociationService->expects(self::never())->method('getTagsForImage');
        self::assertTrue($this->policy->canViewDetail($accepted, AccessLevel::NOVICE));

        $ownPending = new ImageEntity(
            id: self::IMAGE_ID,
            userId: self::OWNER_ID,
            uploadDate: new DateTime(),
            status: ImageStatus::PENDING_REVIEW,
            checksum: str_repeat('c', 64),
            originalExtension: 'jpeg',
        );
        self::assertTrue($this->policy->canMutateTags($ownPending, AccessLevel::NOVICE, self::OWNER_ID));
    }

    public function testFindVisibleHelpersResolveSharedFilesAgainstAllReferencingRows(): void
    {
        $pending = new ImageEntity(
            id: 42,
            userId: self::OWNER_ID,
            uploadDate: new DateTime(),
            status: ImageStatus::PENDING_REVIEW,
            checksum: str_repeat('e', 64),
            originalExtension: 'webp',
        );
        $accepted = new ImageEntity(
            id: 43,
            userId: self::OWNER_ID,
            uploadDate: new DateTime(),
            status: ImageStatus::ACCEPTED,
            checksum: str_repeat('f', 64),
            originalExtension: 'webp',
            rating: ImageRating::SAFE,
        );
        $queued = new ImageEntity(
            id: 44,
            userId: self::OWNER_ID,
            uploadDate: new DateTime(),
            status: ImageStatus::ACCEPTED,
            checksum: str_repeat('1', 64),
            originalExtension: 'jpeg',
            deletedAt: new DateTime(),
        );
        $this->tagAssociationService->expects(self::exactly(2))
            ->method('getTagsForImage')
            ->with(42)
            ->willReturn([]);

        self::assertSame(
            $accepted,
            $this->policy->findVisibleSampleForTagme(
                [$pending, $accepted, $queued],
                AccessLevel::NOVICE,
                self::OTHER_USER_ID,
            ),
        );
        self::assertSame(
            $accepted,
            $this->policy->findVisibleDownload(
                [$pending, $queued, $accepted],
                AccessLevel::NOVICE,
                self::OTHER_USER_ID,
            ),
        );
        self::assertNull(
            $this->policy->findVisibleDownload(
                [$queued, $pending],
                AccessLevel::NOVICE,
                null,
            ),
        );
        self::assertSame(
            $queued,
            $this->policy->findVisibleDownload(
                [$queued, $pending],
                AccessLevel::MOD,
                self::OTHER_USER_ID,
            ),
        );
    }

    public function testForeignPendingReviewTagmeLookupLoadsTheTagsOnce(): void
    {
        $foreignPending = new ImageEntity(
            id: self::IMAGE_ID,
            userId: self::OWNER_ID,
            uploadDate: new DateTime(),
            status: ImageStatus::PENDING_REVIEW,
            checksum: str_repeat('d', 64),
            originalExtension: 'jpeg',
        );
        $this->tagAssociationService->expects(self::once())
            ->method('getTagsForImage')
            ->with(self::IMAGE_ID)
            ->willReturn([]);
        self::assertFalse($this->policy->canMutateTags($foreignPending, AccessLevel::NOVICE, self::OTHER_USER_ID));
    }

    public function testAnonymousAcceptedVisibilityRequiresSafeOrQuestionableRating(): void
    {
        $this->tagAssociationService->expects(self::never())->method('getTagsForImage');
        foreach (ImageRating::cases() as $rating) {
            $image = new ImageEntity(
                id: self::IMAGE_ID,
                userId: self::OWNER_ID,
                uploadDate: new DateTime(),
                status: ImageStatus::ACCEPTED,
                checksum: str_repeat('9', 64),
                originalExtension: 'jpeg',
                rating: $rating,
            );
            $public = in_array($rating, [ImageRating::SAFE, ImageRating::QUESTIONABLE], true);
            self::assertSame(
                $public,
                $this->policy->canViewDetail($image, AccessLevel::NOVICE),
                "anonymous detail visibility for {$rating->value}",
            );
            self::assertSame(
                $public,
                $this->policy->canViewSampleForTagme($image, AccessLevel::NOVICE),
                "anonymous sample visibility for {$rating->value}",
            );
            self::assertTrue(
                $this->policy->canViewDetail($image, AccessLevel::NOVICE, self::OTHER_USER_ID),
                "authenticated detail visibility for {$rating->value}",
            );
            self::assertTrue(
                $this->policy->canViewSampleForTagme($image, AccessLevel::NOVICE, self::OTHER_USER_ID),
                "authenticated sample visibility for {$rating->value}",
            );
        }

        $unrated = new ImageEntity(
            id: self::IMAGE_ID,
            userId: self::OWNER_ID,
            uploadDate: new DateTime(),
            status: ImageStatus::ACCEPTED,
            checksum: str_repeat('8', 64),
            originalExtension: 'jpeg',
        );
        self::assertFalse($this->policy->canViewDetail($unrated, AccessLevel::NOVICE));
        self::assertFalse($this->policy->canViewSampleForTagme($unrated, AccessLevel::NOVICE));
        self::assertTrue($this->policy->canViewDetail($unrated, AccessLevel::NOVICE, self::OTHER_USER_ID));
        self::assertTrue($this->policy->canViewSampleForTagme($unrated, AccessLevel::NOVICE, self::OTHER_USER_ID));
        self::assertFalse($this->policy->canDownload($unrated, AccessLevel::NOVICE));
        self::assertTrue($this->policy->canDownload($unrated, AccessLevel::NOVICE, self::OTHER_USER_ID));
    }

    private static function expected(
        string $method,
        ImageStatus $status,
        bool $deleted,
        AccessLevel $accessLevel,
        ?int $userId,
        bool $tagme,
    ): bool {
        $authenticated = $userId !== null;
        $moderator = $accessLevel->value >= AccessLevel::MOD->value;
        $owner = $userId === self::OWNER_ID;
        $pendingReviewAccess = $authenticated && ($moderator || $owner || $tagme);

        if ($deleted) {
            return $moderator && $authenticated;
        }

        return match ($method) {
            'canViewDetail' => match ($status) {
                ImageStatus::ACCEPTED => true,
                ImageStatus::PENDING_REVIEW => $moderator || $owner,
                ImageStatus::PENDING, ImageStatus::REJECTED => $moderator,
            },
            'canViewSampleForTagme' => match ($status) {
                ImageStatus::ACCEPTED => true,
                ImageStatus::PENDING_REVIEW => $pendingReviewAccess,
                ImageStatus::PENDING, ImageStatus::REJECTED => $moderator,
            },
            'canDownload', 'canMutateTags', 'canRate' => match ($status) {
                ImageStatus::ACCEPTED => $authenticated,
                ImageStatus::PENDING_REVIEW => $pendingReviewAccess,
                ImageStatus::PENDING, ImageStatus::REJECTED => $moderator && $authenticated,
            },
            'canSuggest' => match ($status) {
                ImageStatus::ACCEPTED => $authenticated
                    && $accessLevel->value >= AccessLevel::FELLOW->value,
                ImageStatus::PENDING_REVIEW => $pendingReviewAccess
                    && $accessLevel->value >= AccessLevel::FELLOW->value,
                ImageStatus::PENDING, ImageStatus::REJECTED => $moderator && $authenticated,
            },
            default => throw new \LogicException("Unknown policy method: $method"),
        };
    }
}
