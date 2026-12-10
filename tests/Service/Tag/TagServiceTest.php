<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Tag;

use DateTime;
use InvalidArgumentException;
use PDO;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Exception\TagmeRemovalBlockedException;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Tag\TagService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;

class TagServiceTest extends FunctionalTestCase
{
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

    public function testAddTagsToImageDoesNotCreateUnknownTagsAndReportsNewAssociations(): void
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
            $this->tagService->addTagsToImageWithChanges(
                $image->getId(),
                [mb_strtoupper($knownName, 'UTF-8'), $unknownName],
            ),
        );
        self::assertSame(
            ['applied' => [$knownName], 'unknown' => [$unknownName]],
            $this->tagService->addTagsToImage($image->getId(), [$knownName, $unknownName]),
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
        $this->tagService->addTagsToImageWithChanges($image->getId(), ['valid-tag', str_repeat('x', 101)]);
    }

    public function testRemoveTagFromImageRequiresTenOtherTagsBeforeRemovingTagme(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        $this->tagService->attachTagToImage($image->getId(), 'tagme');
        for ($index = 0; $index < 9; $index++) {
            $this->tagService->attachTagToImage($image->getId(), 'tagme-rule-' . $index . '-' . bin2hex(random_bytes(2)));
        }
        self::assertSame(10, $this->tagService->countTagsForImage($image->getId()));
        try {
            $this->tagService->removeTagFromImage($image->getId(), 'TAGME');
            self::fail('Removing tagme with fewer than ten other tags must be blocked.');
        } catch (TagmeRemovalBlockedException) {
            self::assertContains('tagme', $this->tagService->getTagsForImage($image->getId()));
        }

        $this->tagService->attachTagToImage($image->getId(), 'tagme-rule-extra-' . bin2hex(random_bytes(3)));
        self::assertSame(11, $this->tagService->countTagsForImage($image->getId()));
        self::assertTrue($this->tagService->removeTagFromImage($image->getId(), 'TAGME'));
        self::assertSame(10, $this->tagService->countTagsForImage($image->getId()));
        self::assertNotContains('tagme', $this->tagService->getTagsForImage($image->getId()));
        self::assertFalse($this->tagService->removeTagFromImage($image->getId(), 'tagme'));
    }

    public function testTagChangesRecordAuditForDirectServiceCalls(): void
    {
        $actor = $this->createUser('tag-audit-actor-' . bin2hex(random_bytes(4)), 'Tag Audit Actor');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
        );
        $tagName = 'tag-audit-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);

        $this->tagService->addTagsToImageWithChanges($image->getId(), [$tagName], $actor->getId());
        $added = $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_ADDED);
        self::assertCount(1, $added);
        self::assertSame("image_id={$image->getId()};tag=$tagName", $added[0]['context']);

        self::assertTrue($this->tagService->removeTagFromImage($image->getId(), $tagName, $actor->getId()));
        $removed = $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_REMOVED);
        self::assertCount(1, $removed);
        self::assertSame("image_id={$image->getId()};tag=$tagName", $removed[0]['context']);

        self::assertTrue($this->tagService->deleteTag($tagName, $actor->getId()));
        $deleted = $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_DELETED);
        self::assertCount(1, $deleted);
        self::assertSame("tag=$tagName", $deleted[0]['context']);
    }

    public function testAddTagsRollsBackWhenAuditWriteFails(): void
    {
        $actor = $this->createUser('tag-add-rollback-' . bin2hex(random_bytes(4)), 'Tag Add Rollback');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->getId(),
            status: ImageStatus::ACCEPTED,
        );
        $tagName = 'tag-add-rollback-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);
        $this->failAuditWrites();

        try {
            $this->tagService->addTagsToImageWithChanges($image->getId(), [$tagName], $actor->getId());
            self::fail('Tagging must fail when the audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the tagging transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertSame([], $this->tagService->getTagsForImage($image->getId()));
        self::assertSame(0, $this->tagService->getUsageCount($tagName));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_ADDED));
    }

    public function testDeleteTagRollsBackWhenAuditWriteFails(): void
    {
        $actor = $this->createUser('tag-delete-rollback-' . bin2hex(random_bytes(4)), 'Tag Delete Rollback');
        $tagName = 'tag-delete-rollback-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);
        $this->failAuditWrites();

        try {
            $this->tagService->deleteTag($tagName, $actor->getId());
            self::fail('Deleting a tag must fail when the audit entry cannot be written.');
        } catch (PersistenceException) {
            // Expected: the audit failure aborts the delete transaction.
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_insert');
        }

        self::assertNotNull($this->tagService->getUsageCount($tagName));
        self::assertSame([], $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_DELETED));
    }

    public function testNormalizeName_collapsesWhitespaceAndRejectsInvalidNames(): void
    {
        self::assertSame('multi word tag', TagService::normalizeName("  multi\tword\n tag  "));
        self::assertSame('ätag', TagService::normalizeName(' ÄTAG '));

        $rejectedNames = 0;
        foreach (['', '  ', 'not,a,tag', str_repeat('x', 101)] as $invalidName) {
            try {
                TagService::normalizeName($invalidName);
                self::fail('Expected an invalid tag name to be rejected.');
            } catch (InvalidArgumentException) {
                $rejectedNames++;
            }
        }
        self::assertSame(4, $rejectedNames);
    }

    public function testCreateTag_normalizesNamesUsesDefaultCategoryAndDetectsCaseInsensitiveDuplicates(): void
    {
        $name = 'service-' . bin2hex(random_bytes(5));

        $created = $this->tagService->createTag("  $name   with   spaces ");
        $duplicate = $this->tagService->createTag(mb_strtoupper($name . ' with spaces', 'UTF-8'));

        self::assertNotNull($created);
        self::assertSame($name . ' with spaces', $created['name']);
        self::assertSame('General', $created['category']);
        self::assertSame(0, $created['usageCount']);
        self::assertNull($duplicate);
    }

    public function testCreateTag_rejectsUnknownCategory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->tagService->createTag('unknown-category-' . bin2hex(random_bytes(4)), 'Unknown Category');
    }

    public function testCreateCategory_normalizesAndDetectsCaseInsensitiveDuplicates(): void
    {
        $name = 'service-category-' . bin2hex(random_bytes(5));

        self::assertSame($name . ' name', $this->tagService->createCategory(" $name   name "));
        self::assertNull($this->tagService->createCategory(mb_strtoupper($name . ' name', 'UTF-8')));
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

        self::assertTrue($this->tagService->attachTagToImage($firstImage->getId(), $tagName));
        self::assertFalse($this->tagService->attachTagToImage($firstImage->getId(), mb_strtoupper($tagName, 'UTF-8')));
        self::assertTrue($this->tagService->attachTagToImage($secondImage->getId(), $tagName));
        self::assertSame(2, $this->tagService->getUsageCount($tagName));
        self::assertSame([$tagName], $this->tagService->getTagsForImage($firstImage->getId()));

        self::assertTrue($this->tagService->detachTagFromImage($firstImage->getId(), mb_strtoupper($tagName, 'UTF-8')));
        self::assertFalse($this->tagService->detachTagFromImage($firstImage->getId(), $tagName));
        self::assertSame(1, $this->tagService->getUsageCount($tagName));
    }

    public function testTagmeCannotBeDeletedByNameOrId(): void
    {
        $tagmeId = $this->tagService->findOrCreateTagId('TAGME');

        self::assertFalse($this->tagService->deleteTag('TaGmE'));
        self::assertFalse($this->tagService->deleteTagByName('tagme'));
        self::assertFalse($this->tagService->deleteTagById($tagmeId));
        self::assertSame(0, $this->tagService->getUsageCount('tagme'));
        self::assertContains('tagme', $this->tagService->suggestTags('tag'));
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
        $this->tagService->attachTagToImage($firstImage->getId(), $sharedTag);
        $this->tagService->attachTagToImage($secondImage->getId(), $sharedTag);
        $this->tagService->attachTagToImage($firstImage->getId(), $uniqueTag);

        self::assertSame(2, $this->tagService->detachAllFromImage($firstImage->getId()));
        self::assertSame(0, $this->tagService->detachAllFromImage($firstImage->getId()));
        self::assertSame(1, $this->tagService->getUsageCount($sharedTag));
        self::assertSame(0, $this->tagService->getUsageCount($uniqueTag));
        self::assertSame([$sharedTag], $this->tagService->getTagsForImage($secondImage->getId()));
        self::assertSame([], $this->tagService->getTagsForImage($firstImage->getId()));
    }

    public function testDeletingAnOrdinaryTagRemovesItsAssociations(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-01 15:00:00'),
        );
        $tagName = 'deletable-' . bin2hex(random_bytes(4));
        $this->tagService->attachTagToImage($image->getId(), $tagName);

        self::assertTrue($this->tagService->deleteTag($tagName));
        self::assertNull($this->tagService->getUsageCount($tagName));
        self::assertSame([], $this->tagService->getTagsForImage($image->getId()));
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
        $this->tagService->attachTagToImage($image->getId(), $firstTag);
        $this->tagService->attachTagToImage($image->getId(), $secondTag);

        $this->imageEntityService->deleteById($image->getId());

        self::assertSame(0, $this->tagService->getUsageCount($firstTag));
        self::assertSame(0, $this->tagService->getUsageCount($secondTag));
        self::assertSame([], $this->tagService->getTagsForImage($image->getId()));
    }

    public function testSuggestionsAndBrowseOrderByUsageAndApplyCaseInsensitivePartialMatch(): void
    {
        $image1 = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-02 10:00:00'),
        );
        $image2 = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-02 11:00:00'),
        );
        $prefix = 'browse-' . bin2hex(random_bytes(4)) . '-';
        $mostUsed = $prefix . 'zeta';
        $lessUsed = $prefix . 'alpha';
        $unused = $prefix . 'beta';
        $this->tagService->createTag($mostUsed, 'Artist');
        $this->tagService->createTag($lessUsed, 'Copyright');
        $this->tagService->createTag($unused);
        $this->tagService->attachTagToImage($image1->getId(), $mostUsed);
        $this->tagService->attachTagToImage($image2->getId(), $mostUsed);
        $this->tagService->attachTagToImage($image1->getId(), $lessUsed);

        self::assertSame(
            [$mostUsed, $lessUsed, $unused],
            $this->tagService->suggestTags(mb_strtoupper($prefix, 'UTF-8'))
        );
        self::assertSame(
            [
                ['name' => $mostUsed, 'category' => 'Artist', 'usageCount' => 2],
                ['name' => $lessUsed, 'category' => 'Copyright', 'usageCount' => 1],
                ['name' => $unused, 'category' => 'General', 'usageCount' => 0],
            ],
            $this->tagService->browseTags(1, mb_strtoupper(substr($prefix, 1, -1), 'UTF-8'))['tags']
        );
        self::assertSame(3, $this->tagService->browseTags(1, substr($prefix, 1, -1))['total']);
        self::assertSame([], $this->tagService->suggestTags(''));
    }

    public function testUnicodeTagNamesAreNormalizedForWritesSuggestionsBrowseAndImageAttachments(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $tagName = 'Ätag-' . $suffix;
        $normalizedTagName = mb_strtolower($tagName, 'UTF-8');

        $created = $this->tagService->createTag($tagName);
        self::assertNotNull($created);
        self::assertSame($normalizedTagName, $created['name']);
        self::assertNull($this->tagService->createTag('ätag-' . $suffix));
        self::assertNull($this->tagService->createTag('ÄTAG-' . $suffix));

        $countStatement = $this->pdo->prepare('SELECT COUNT(*) FROM tag WHERE name = :name');
        $countStatement->execute(['name' => $normalizedTagName]);
        self::assertSame(1, (int)$countStatement->fetchColumn(), 'Unicode case variants should persist only one tag');
        $countStatement->closeCursor();

        self::assertSame(
            $this->tagService->suggestTags('Ä'),
            $this->tagService->suggestTags('ä'),
            'Unicode case variants of a suggestion prefix should return the same results',
        );
        self::assertContains($normalizedTagName, $this->tagService->suggestTags('Ä'));
        self::assertSame(
            [['name' => $normalizedTagName, 'category' => 'General', 'usageCount' => 0]],
            $this->tagService->browseTags(1, 'ÄTAG-' . $suffix)['tags'],
            'Unicode mixed-case browse terms should match lowercased stored names',
        );

        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-02 12:00:00'),
        );
        $attachedTag = 'Äupload-' . $suffix;
        self::assertTrue($this->tagService->attachTagToImage($image->getId(), $attachedTag));
        self::assertFalse($this->tagService->attachTagToImage($image->getId(), 'ÄUPLOAD-' . $suffix));
        self::assertSame([mb_strtolower($attachedTag, 'UTF-8')], $this->tagService->getTagsForImage($image->getId()));
    }

    public function testUnicodeFullCaseFoldingIsConsistentAcrossTagOperations(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $sharpSName = 'Straße-' . $suffix;
        $sharpSNormalized = 'strasse-' . $suffix;
        $greekName = 'Σος-' . $suffix;
        $greekNormalized = 'σοσ-' . $suffix;

        self::assertSame($sharpSNormalized, TagService::normalizeName($sharpSName));
        self::assertSame($sharpSNormalized, TagService::normalizeName('STRASSE-' . $suffix));
        self::assertSame($greekNormalized, TagService::normalizeName($greekName));
        self::assertSame($greekNormalized, TagService::normalizeName('ΣΟΣ-' . $suffix));
        self::assertSame($greekNormalized, TagService::normalizeName('σος-' . $suffix));

        self::assertNotNull($this->tagService->createTag($sharpSName));
        self::assertNull($this->tagService->createTag('STRASSE-' . $suffix));
        self::assertNotNull($this->tagService->createTag($greekName));
        self::assertNull($this->tagService->createTag('ΣΟΣ-' . $suffix));
        self::assertNull($this->tagService->createTag('σος-' . $suffix));

        self::assertSame([$sharpSNormalized], $this->tagService->suggestTags('Straße-' . $suffix));
        self::assertSame([$sharpSNormalized], $this->tagService->suggestTags('STRASSE-' . $suffix));
        foreach (['Σ', 'ς', 'σ'] as $sigmaVariant) {
            self::assertSame([$greekNormalized], $this->tagService->suggestTags($sigmaVariant . 'ος-' . $suffix));
        }
        self::assertSame(
            [$sharpSNormalized],
            array_column($this->tagService->browseTags(1, 'STRASSE-' . $suffix)['tags'], 'name'),
        );
        self::assertSame(
            [$greekNormalized],
            array_column($this->tagService->browseTags(1, 'ΣΟΣ-' . $suffix)['tags'], 'name'),
        );

        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        self::assertTrue($this->tagService->attachTagToImage($image->getId(), $sharpSName));
        self::assertFalse($this->tagService->attachTagToImage($image->getId(), 'STRASSE-' . $suffix));
        self::assertTrue($this->tagService->attachTagToImage($image->getId(), $greekName));
        self::assertFalse($this->tagService->attachTagToImage($image->getId(), 'ΣΟΣ-' . $suffix));
        self::assertEqualsCanonicalizing(
            [$sharpSNormalized, $greekNormalized],
            $this->tagService->getTagsForImage($image->getId()),
        );
    }

    public function testSearchEscapesLikeMetacharactersAndEmptyBrowseIncludesAllTags(): void
    {
        $marker = 'literal-' . bin2hex(random_bytes(4)) . '-';
        $cases = [
            'percent' => [$marker . '%tail', $marker . 'Xtail', $marker . '%'],
            'underscore' => [$marker . '_tail', $marker . 'Xtail', $marker . '_'],
            'backslash' => [$marker . '\\tail', $marker . 'tail', $marker . '\\t'],
        ];

        foreach ($cases as $label => [$literalName, $wildcardDecoy, $suggestionPrefix]) {
            $this->tagService->createTag($literalName);
            $this->tagService->createTag($wildcardDecoy);

            self::assertSame(
                [$literalName],
                array_column($this->tagService->browseTags(1, $literalName)['tags'], 'name'),
                "Browse must treat the $label LIKE character literally.",
            );
            self::assertSame(
                [$literalName],
                $this->tagService->suggestTags($suggestionPrefix),
                "Suggestions must treat the $label LIKE character literally.",
            );
        }

        self::assertSame([], $this->tagService->suggestTags(''));
        $tagCount = (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn();
        $emptyBrowse = $this->tagService->browseTags();
        self::assertSame($tagCount, $emptyBrowse['total']);
        self::assertSame(25, $emptyBrowse['perPage']);
        self::assertCount(min(25, $tagCount), $emptyBrowse['tags']);
    }

    public function testBrowseTagsPaginatesAtTwentyFiveResults(): void
    {
        $prefix = 'browse-page-' . bin2hex(random_bytes(4)) . '-';
        for ($index = 0; $index < 26; $index++) {
            $this->tagService->createTag($prefix . sprintf('%03d', $index));
        }

        $firstPage = $this->tagService->browseTags(1, $prefix);
        $secondPage = $this->tagService->browseTags(2, $prefix);

        self::assertSame(26, $firstPage['total']);
        self::assertSame(25, $firstPage['perPage']);
        self::assertCount(25, $firstPage['tags']);
        self::assertSame(2, $secondPage['page']);
        self::assertCount(1, $secondPage['tags']);
    }

    /** @return list<array{id: int, actionType: int, context: string, time: string}> */
    private function auditEntriesFor(int $userId, AuditActionType $actionType): array
    {
        return array_values(array_filter(
            $this->auditLogQueryService->getRecentEntriesForUser($userId, 50),
            static fn(array $entry): bool => $entry['actionType'] === $actionType->value,
        ));
    }

    private function failAuditWrites(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER fail_audit_insert BEFORE INSERT ON audit_log
             BEGIN SELECT RAISE(ABORT, 'audit write failure'); END"
        );
    }

    private function createUser(string $loginName, string $displayName): UserEntity
    {
        $user = new UserEntity(
            id: null,
            loginName: $loginName,
            password: 'hashed-password',
            displayName: $displayName,
            state: 'active',
            registerDate: new DateTime('2026-10-20 12:00:00'),
            lastLoginDate: null,
            accessLevel: AccessLevel::NOVICE,
        );
        $this->userService->saveAsNew($user);
        return $user;
    }
}
