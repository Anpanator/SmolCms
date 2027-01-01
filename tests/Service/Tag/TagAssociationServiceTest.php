<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Tag;

use DateTime;
use InvalidArgumentException;
use PDO;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Exception\ImageTagMutationForbiddenException;
use SmolCms\Exception\PersistenceException;
use SmolCms\Exception\TagmeRemovalBlockedException;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\UserTagUsageService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class TagAssociationServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private UserTagUsageService $userTagUsageService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUserFixture('tag-association-default-' . bin2hex(random_bytes(4)), 'Tag Association Uploader');
    }

    public function testAddTagsToImageWithChangesDoesNotCreateUnknownTagsAndReportsNewAssociations(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        $knownName = 'add-existing-' . bin2hex(random_bytes(4));
        $unknownName = 'add-unknown-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($knownName);

        self::assertSame(
            [
                'applied' => [$knownName],
                'unknown' => [$unknownName],
                'newlyAttached' => [$knownName],
            ],
            $this->tagAssociationService->addTagsToImageWithChanges(
                $image->getId(),
                [mb_strtoupper($knownName, 'UTF-8'), $unknownName],
            ),
        );
        self::assertSame(1, $this->tagService->getUsageCount($knownName));
        self::assertNull($this->tagService->getUsageCount($unknownName));
    }

    public function testAddTagsRejectsMalformedNamesInsteadOfClassifyingThemAsUnknown(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );

        $this->expectException(InvalidArgumentException::class);
        $this->tagAssociationService->addTagsToImageWithChanges($image->getId(), ['valid-tag', str_repeat('x', 101)]);
    }

    public function testRemoveTagFromImageRequiresTenOtherTagsBeforeRemovingTagme(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        $this->tagAssociationService->attachTagToImage($image->getId(), 'tagme');
        for ($index = 0; $index < 9; $index++) {
            $this->tagAssociationService->attachTagToImage($image->getId(), 'tagme-rule-' . $index . '-' . bin2hex(random_bytes(2)));
        }
        self::assertSame(10, $this->tagAssociationService->countTagsForImage($image->getId()));
        try {
            $this->tagAssociationService->removeTagFromImage($image->getId(), 'TAGME');
            self::fail('Removing tagme with fewer than ten other tags must be blocked.');
        } catch (TagmeRemovalBlockedException) {
            self::assertContains('tagme', $this->tagAssociationService->getTagsForImage($image->getId()));
        }

        $this->tagAssociationService->attachTagToImage($image->getId(), 'tagme-rule-extra-' . bin2hex(random_bytes(3)));
        self::assertSame(11, $this->tagAssociationService->countTagsForImage($image->getId()));
        self::assertTrue($this->tagAssociationService->removeTagFromImage($image->getId(), 'TAGME'));
        self::assertSame(10, $this->tagAssociationService->countTagsForImage($image->getId()));
        self::assertNotContains('tagme', $this->tagAssociationService->getTagsForImage($image->getId()));
        self::assertFalse($this->tagAssociationService->removeTagFromImage($image->getId(), 'tagme'));
    }

    public function testForeignPendingReviewReaddIsDeniedAfterTagmeIsRemoved(): void
    {
        $owner = $this->createUserFixture('tag-readd-owner-' . bin2hex(random_bytes(4)), 'Tag Readd Owner');
        $foreign = $this->createUserFixture('tag-readd-foreign-' . bin2hex(random_bytes(4)), 'Tag Readd Foreign');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $owner->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $imageId = $image->getId();
        $this->tagAssociationService->attachTagToImage($imageId, 'tagme');
        for ($index = 0; $index < 10; $index++) {
            $this->tagAssociationService->attachTagToImage(
                $imageId,
                'tag-readd-ordinary-' . $index . '-' . bin2hex(random_bytes(2)),
            );
        }

        self::assertTrue($this->tagAssociationService->removeTagFromImage($imageId, 'tagme', $owner->getId()));
        self::assertNotContains('tagme', $this->tagAssociationService->getTagsForImage($imageId));

        try {
            $this->tagAssociationService->addTagsToImageWithChanges($imageId, ['tagme'], $foreign->getId());
            self::fail('A stale foreign re-add must not restore tagme after eligibility was revoked.');
        } catch (ImageTagMutationForbiddenException) {
            // Expected: the fresh in-transaction policy denies the write.
        }

        self::assertNotContains('tagme', $this->tagAssociationService->getTagsForImage($imageId));
        self::assertSame(10, $this->tagAssociationService->countTagsForImage($imageId));
        self::assertSame(0, $this->tagService->getUsageCount('tagme'));
        self::assertCount(1, $this->auditEntriesFor($owner->getId(), AuditActionType::TAG_REMOVED));
        self::assertSame([], $this->auditEntriesFor($foreign->getId(), AuditActionType::TAG_ADDED));
    }

    public function testOrdinaryRemovalSerialControlsPreserveMinimumAndFreshEligibility(): void
    {
        $owner = $this->createUserFixture('tag-serial-owner-' . bin2hex(random_bytes(4)), 'Tag Serial Owner');
        $foreign = $this->createUserFixture('tag-serial-foreign-' . bin2hex(random_bytes(4)), 'Tag Serial Foreign');
        $otherForeign = $this->createUserFixture('tag-serial-other-' . bin2hex(random_bytes(4)), 'Tag Serial Other');
        $prefix = 'tag-serial-' . bin2hex(random_bytes(4));
        $ordinaryTags = [];
        for ($index = 1; $index <= 10; $index++) {
            $ordinaryTags[] = $prefix . '-' . $index;
        }

        $firstImage = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $owner->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $this->tagAssociationService->attachTagToImage($firstImage->getId(), 'tagme');
        foreach ($ordinaryTags as $ordinaryTag) {
            $this->tagAssociationService->attachTagToImage($firstImage->getId(), $ordinaryTag);
        }

        self::assertTrue(
            $this->tagAssociationService->removeTagFromImage($firstImage->getId(), $ordinaryTags[0], $foreign->getId()),
        );
        try {
            $this->tagAssociationService->removeTagFromImage($firstImage->getId(), 'tagme', $foreign->getId());
            self::fail('The minimum-tag guard must still block tagme removal.');
        } catch (TagmeRemovalBlockedException) {
            // Expected: ordinary removal left only nine other tags.
        }
        self::assertContains('tagme', $this->tagAssociationService->getTagsForImage($firstImage->getId()));
        self::assertCount(10, $this->tagAssociationService->getTagsForImage($firstImage->getId()));

        $secondImage = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $owner->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $this->tagAssociationService->attachTagToImage($secondImage->getId(), 'tagme');
        foreach ($ordinaryTags as $ordinaryTag) {
            $this->tagAssociationService->attachTagToImage($secondImage->getId(), $ordinaryTag);
        }
        self::assertTrue(
            $this->tagAssociationService->removeTagFromImage($secondImage->getId(), 'tagme', $otherForeign->getId()),
        );

        try {
            $this->tagAssociationService->removeTagFromImage(
                $secondImage->getId(),
                $ordinaryTags[0],
                $foreign->getId(),
            );
            self::fail('A fresh foreign ordinary removal must be denied after tagme removal.');
        } catch (ImageTagMutationForbiddenException) {
            // Expected: the fresh transaction policy denies the stale serial order.
        }
        $remainingTags = $this->tagAssociationService->getTagsForImage($secondImage->getId());
        self::assertContains($ordinaryTags[0], $remainingTags);
        self::assertNotContains('tagme', $remainingTags);
        self::assertCount(10, $remainingTags);
    }

    public function testImageTagChangesRecordAuditForDirectServiceCalls(): void
    {
        $actor = $this->createUserFixture('tag-audit-actor-' . bin2hex(random_bytes(4)), 'Tag Audit Actor');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
        );
        $tagName = 'tag-audit-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);

        $this->tagAssociationService->addTagsToImageWithChanges($image->getId(), [$tagName], $actor->getId());
        $added = $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_ADDED);
        self::assertCount(1, $added);
        self::assertSame("image_id={$image->getId()};tag=$tagName", $added[0]['context']);

        self::assertTrue($this->tagAssociationService->removeTagFromImage($image->getId(), $tagName, $actor->getId()));
        $removed = $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_REMOVED);
        self::assertCount(1, $removed);
        self::assertSame("image_id={$image->getId()};tag=$tagName", $removed[0]['context']);
    }

    public function testAddTagsRollsBackWhenAuditWriteFails(): void
    {
        $actor = $this->createUserFixture('tag-add-rollback-' . bin2hex(random_bytes(4)), 'Tag Add Rollback');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
        );
        $tagName = 'tag-add-rollback-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);
        $this->failAuditWrites();

        try {
            $this->tagAssociationService->addTagsToImageWithChanges($image->getId(), [$tagName], $actor->getId());
            self::fail('Tagging must fail when the audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the tagging transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));
        self::assertSame(0, $this->tagService->getUsageCount($tagName));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_ADDED));
    }

    public function testAddTagsRollsBackAssociationAndUserUsageWhenUsageWriteFails(): void
    {
        $actor = $this->createUserFixture('tag-add-usage-rollback-' . bin2hex(random_bytes(4)), 'Tag Add Usage Rollback');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
        );
        $tagName = 'tag-add-usage-rollback-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);
        $this->pdo->exec(
            "CREATE TRIGGER fail_user_tag_usage_insert BEFORE INSERT ON user_tag_usage
             BEGIN SELECT RAISE(ABORT, 'user usage write failure'); END"
        );

        try {
            $this->tagAssociationService->addTagsToImageWithChanges(
                $image->getId(),
                [$tagName],
                $actor->getId(),
            );
            self::fail('Tagging must fail when the per-user usage write fails.');
        } catch (PersistenceException) {
            // Expected: the nested usage write aborts the outer association transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_user_tag_usage_insert');
        }

        self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));
        self::assertSame(0, $this->tagService->getUsageCount($tagName));
        self::assertNull($this->userTagUsageService->findUsageForUserAndTag($actor->getId(), $tagName));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_ADDED));
    }

    public function testRemoveTagRollsBackAssociationAndUserUsageWhenUsageWriteFails(): void
    {
        $actor = $this->createUserFixture('tag-remove-usage-rollback-' . bin2hex(random_bytes(4)), 'Tag Remove Usage Rollback');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
        );
        $tagName = 'tag-remove-usage-rollback-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);
        self::assertTrue($this->tagAssociationService->attachTagToImage($image->getId(), $tagName));
        $this->pdo->exec(
            "CREATE TRIGGER fail_user_tag_usage_insert BEFORE INSERT ON user_tag_usage
             BEGIN SELECT RAISE(ABORT, 'user usage write failure'); END"
        );

        try {
            $this->tagAssociationService->removeTagFromImage($image->getId(), $tagName, $actor->getId());
            self::fail('Tag removal must fail when the per-user usage write fails.');
        } catch (PersistenceException) {
            // Expected: the nested usage write aborts the outer removal transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_user_tag_usage_insert');
        }

        self::assertSame([$tagName], $this->tagAssociationService->getTagsForImage($image->getId()));
        self::assertSame(1, $this->tagService->getUsageCount($tagName));
        self::assertNull($this->userTagUsageService->findUsageForUserAndTag($actor->getId(), $tagName));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_REMOVED));
    }

    public function testAttachAndDetachMaintainUsageCountIdempotentlyAndCaseInsensitively(): void
    {
        $firstImage = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 10:00:00'),
        );
        $secondImage = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 11:00:00'),
        );
        $tagName = 'usage-' . bin2hex(random_bytes(5));

        self::assertTrue($this->tagAssociationService->attachTagToImage($firstImage->getId(), $tagName));
        self::assertFalse($this->tagAssociationService->attachTagToImage($firstImage->getId(), mb_strtoupper($tagName, 'UTF-8')));
        self::assertTrue($this->tagAssociationService->attachTagToImage($secondImage->getId(), $tagName));
        self::assertSame(2, $this->tagService->getUsageCount($tagName));
        self::assertSame([$tagName], $this->tagAssociationService->getTagsForImage($firstImage->getId()));

        self::assertTrue($this->tagAssociationService->detachTagFromImage($firstImage->getId(), mb_strtoupper($tagName, 'UTF-8')));
        self::assertFalse($this->tagAssociationService->detachTagFromImage($firstImage->getId(), $tagName));
        self::assertSame(1, $this->tagService->getUsageCount($tagName));
    }

    public function testDetachAllFromImageDecrementsEachAttachedTagOnce(): void
    {
        $firstImage = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 13:00:00'),
        );
        $secondImage = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 14:00:00'),
        );
        $sharedTag = 'detach-shared-' . bin2hex(random_bytes(4));
        $uniqueTag = 'detach-unique-' . bin2hex(random_bytes(4));
        $this->tagAssociationService->attachTagToImage($firstImage->getId(), $sharedTag);
        $this->tagAssociationService->attachTagToImage($secondImage->getId(), $sharedTag);
        $this->tagAssociationService->attachTagToImage($firstImage->getId(), $uniqueTag);

        self::assertSame(2, $this->tagAssociationService->detachAllFromImage($firstImage->getId()));
        self::assertSame(0, $this->tagAssociationService->detachAllFromImage($firstImage->getId()));
        self::assertSame(1, $this->tagService->getUsageCount($sharedTag));
        self::assertSame(0, $this->tagService->getUsageCount($uniqueTag));
        self::assertSame([$sharedTag], $this->tagAssociationService->getTagsForImage($secondImage->getId()));
        self::assertSame([], $this->tagAssociationService->getTagsForImage($firstImage->getId()));
    }

    public function testDeleteImageRemovesTagAssociationsAndDecrementsUsageCounts(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 12:00:00'),
        );
        $firstTag = 'delete-first-' . bin2hex(random_bytes(4));
        $secondTag = 'delete-second-' . bin2hex(random_bytes(4));
        $this->tagAssociationService->attachTagToImage($image->getId(), $firstTag);
        $this->tagAssociationService->attachTagToImage($image->getId(), $secondTag);

        $this->imageEntityService->deleteById($image->getId());

        self::assertSame(0, $this->tagService->getUsageCount($firstTag));
        self::assertSame(0, $this->tagService->getUsageCount($secondTag));
        self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));
    }

    public function testUnicodeTagNamesAreNormalizedForImageAttachments(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-02 12:00:00'),
        );
        $attachedTag = 'Äupload-' . $suffix;
        self::assertTrue($this->tagAssociationService->attachTagToImage($image->getId(), $attachedTag));
        self::assertFalse($this->tagAssociationService->attachTagToImage($image->getId(), 'ÄUPLOAD-' . $suffix));
        self::assertSame([mb_strtolower($attachedTag, 'UTF-8')], $this->tagAssociationService->getTagsForImage($image->getId()));
    }

    public function testUnicodeFullCaseFoldingIsConsistentForImageAttachments(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $sharpSName = 'Straße-' . $suffix;
        $sharpSNormalized = 'strasse-' . $suffix;
        $greekName = 'Σος-' . $suffix;
        $greekNormalized = 'σοσ-' . $suffix;

        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        self::assertTrue($this->tagAssociationService->attachTagToImage($image->getId(), $sharpSName));
        self::assertFalse($this->tagAssociationService->attachTagToImage($image->getId(), 'STRASSE-' . $suffix));
        self::assertTrue($this->tagAssociationService->attachTagToImage($image->getId(), $greekName));
        self::assertFalse($this->tagAssociationService->attachTagToImage($image->getId(), 'ΣΟΣ-' . $suffix));
        self::assertEqualsCanonicalizing(
            [$sharpSNormalized, $greekNormalized],
            $this->tagAssociationService->getTagsForImage($image->getId()),
        );
    }

    /** @return list<array{id: int, actionType: int, context: string, time: string}> */
    private function auditEntriesFor(int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($userId, 50)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === $actionType->value)
            |> array_values(...);
    }

    private function failAuditWrites(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );
    }
}
