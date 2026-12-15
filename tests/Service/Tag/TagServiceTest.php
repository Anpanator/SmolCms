<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Tag;

use DateTime;
use FilesystemIterator;
use InvalidArgumentException;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class TagServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    public function testDeleteTagRollsBackWhenAuditWriteFails(): void
    {
        $actor = $this->createUserFixture('tag-delete-rollback-' . bin2hex(random_bytes(4)), 'Tag Delete Rollback');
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

    public function testDeletedTagRecordsAuditForDirectServiceCalls(): void
    {
        $actor = $this->createUserFixture('tag-audit-actor-' . bin2hex(random_bytes(4)), 'Tag Audit Actor');
        $tagName = 'tag-delete-audit-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);

        self::assertTrue($this->tagService->deleteTag($tagName, $actor->getId()));
        $deleted = $this->auditEntriesFor($actor->getId(), AuditActionType::TAG_DELETED);
        self::assertCount(1, $deleted);
        self::assertSame("tag=$tagName", $deleted[0]['context']);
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

    public function testTagmeCannotBeDeletedByNameOrId(): void
    {
        $tagmeId = $this->tagService->findOrCreateTagId('TAGME');

        self::assertFalse($this->tagService->deleteTag('TaGmE'));
        self::assertFalse($this->tagService->deleteTagById($tagmeId));
        self::assertSame(0, $this->tagService->getUsageCount('tagme'));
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
        $this->tagAssociationService->attachTagToImage($image->getId(), $tagName);

        self::assertTrue($this->tagService->deleteTag($tagName));
        self::assertNull($this->tagService->getUsageCount($tagName));
        self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));
    }

    public function testFindTagByNameNormalizesTheLookupAndReturnsThePersistedEntity(): void
    {
        $tagName = 'Find-Tag-' . bin2hex(random_bytes(4));

        self::assertNull($this->tagService->findTagByName($tagName));
        self::assertNotNull($this->tagService->createTag($tagName, 'Artist'));

        $tag = $this->tagService->findTagByName(mb_strtoupper($tagName, 'UTF-8'));

        self::assertNotNull($tag);
        self::assertSame(mb_strtolower($tagName, 'UTF-8'), $tag->getName());
        self::assertSame(0, $tag->getUsageCount());
    }

    public function testUnicodeTagNamesAreNormalizedForWrites(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $tagName = 'Ätag-' . $suffix;
        $normalizedTagName = mb_strtolower($tagName, 'UTF-8');

        $created = $this->tagService->createTag($tagName);
        self::assertNotNull($created);
        self::assertSame($normalizedTagName, $created['name']);
        self::assertNull($this->tagService->createTag('ätag-' . $suffix));
        self::assertNull($this->tagService->createTag('ÄTAG-' . $suffix));
    }

    public function testUnicodeFullCaseFoldingIsConsistentForTagCreation(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $sharpSName = 'Straße-' . $suffix;
        $greekName = 'Σος-' . $suffix;

        self::assertNotNull($this->tagService->createTag($sharpSName));
        self::assertNull($this->tagService->createTag('STRASSE-' . $suffix));
        self::assertNotNull($this->tagService->createTag($greekName));
        self::assertNull($this->tagService->createTag('ΣΟΣ-' . $suffix));
        self::assertNull($this->tagService->createTag('σος-' . $suffix));
    }

    public function testRemovedAliasesAndNormalizationWrappersAreAbsentAndUnreferenced(): void
    {
        $reflection = new ReflectionClass(TagService::class);
        $removedMethods = [
            'normalizeName',
            'normalizeTagName',
            'normalizeCategoryName',
            'addTagsToImage',
            'deleteTagByName',
            'attachTagToImage',
            'detachTagFromImage',
            'addTagsToImageWithChanges',
            'removeTagFromImage',
            'countTagsForImage',
            'detachAllFromImage',
            'getTagsForImage',
            'suggestTags',
            'suggestTagNames',
            'browseTags',
            'getMostUsedTags',
            'getTagSummariesByIds',
            'getTopTagsForImages',
        ];
        foreach ($removedMethods as $method) {
            self::assertFalse($reflection->hasMethod($method), "TagService::$method must not exist.");
        }

        $forbiddenReferences = [
            'TagService::normalizeName',
            'TagService::normalizeTagName',
            'TagService::normalizeCategoryName',
            'TagService::BROWSE_PER_PAGE',
            '->addTagsToImage(',
            '->deleteTagByName(',
            '->suggestTags(',
        ];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            ROOT_DIR . '/src',
            FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            foreach ($forbiddenReferences as $reference) {
                self::assertStringNotContainsString(
                    $reference,
                    $source,
                    "{$file->getPathname()} still references removed TagService API $reference.",
                );
            }
        }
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
