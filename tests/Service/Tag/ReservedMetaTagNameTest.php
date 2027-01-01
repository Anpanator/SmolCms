<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Tag;

use DateTime;
use InvalidArgumentException;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\MetaTag;
use SmolCms\Data\Persistence\ImageTagEntity;
use SmolCms\Data\Persistence\TagCategoryEntity;
use SmolCms\Data\Persistence\TagEntity;
use SmolCms\Data\Persistence\TagSuggestionEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\TagSuggestionService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

final class ReservedMetaTagNameTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private TagSuggestionService $tagSuggestionService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUserFixture('reserved-meta-default-' . bin2hex(random_bytes(4)), 'Reserved Meta Uploader');
    }

    public function testTagCreationAndAutoCreateRejectReservedMetaNames(): void
    {
        foreach ([...MetaTag::names(), 'Rating', '  HEIGHT  '] as $reservedName) {
            $this->assertThrowsInvalidArgument(
                fn() => $this->tagService->createTag($reservedName),
                "createTag($reservedName)",
            );
            $this->assertThrowsInvalidArgument(
                fn() => $this->tagService->findOrCreateTagId($reservedName),
                "findOrCreateTagId($reservedName)",
            );
        }

        foreach (MetaTag::names() as $metaName) {
            self::assertNull($this->tagService->findTagByName($metaName));
            self::assertNull($this->tagService->getUsageCount($metaName));
        }
        self::assertNotNull($this->tagService->createTag('ratings'));
        self::assertNotNull($this->tagService->createTag('orientation-info'));
    }

    public function testTagAssociationPathsRejectReservedMetaNamesWithoutWriting(): void
    {
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        $imageId = $image->getId();

        foreach ([...MetaTag::names(), 'DATE', '  Width  '] as $reservedName) {
            $this->assertThrowsInvalidArgument(
                fn() => $this->tagAssociationService->attachTagToImage($imageId, $reservedName),
                "attachTagToImage($reservedName)",
            );
        }
        self::assertSame([], $this->tagAssociationService->getTagsForImage($imageId));

        $validName = 'reserved-rollback-valid-' . bin2hex(random_bytes(4));
        $this->assertThrowsInvalidArgument(
            fn() => $this->tagAssociationService->addTagsToImageWithChanges(
                $imageId,
                [$validName, 'Rating'],
            ),
            'mixed add list containing a reserved name',
        );
        self::assertSame([], $this->tagAssociationService->getTagsForImage($imageId));
        self::assertNull($this->tagService->getUsageCount($validName));
        self::assertNull($this->tagService->getUsageCount('rating'));
    }

    public function testSuggestionsRejectReservedMetaNamesAndLegacySuggestionsCannotBeApproved(): void
    {
        $user = $this->createUserFixture(
            'reserved-suggest-user-' . bin2hex(random_bytes(4)),
            'Reserved Suggest User',
        );
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: (int)$user->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $imageId = $image->getId();

        foreach ([...MetaTag::names(), 'Rating', '  DATE  '] as $reservedName) {
            $this->assertThrowsInvalidArgument(
                fn() => $this->tagSuggestionService->createSuggestions(
                    $imageId,
                    (int)$user->getId(),
                    [$reservedName],
                ),
                "createSuggestions($reservedName)",
            );
        }

        $validName = 'reserved-suggestion-valid-' . bin2hex(random_bytes(4));
        $this->assertThrowsInvalidArgument(
            fn() => $this->tagSuggestionService->createSuggestions(
                $imageId,
                (int)$user->getId(),
                [$validName, 'rating'],
            ),
            'mixed suggestion list containing a reserved name',
        );
        self::assertNotContains($validName, array_column($this->tagSuggestionService->getQueue(), 'tagName'));
        self::assertNotContains('rating', array_column($this->tagSuggestionService->getQueue(), 'tagName'));

        $legacySuggestion = new TagSuggestionEntity(
            id: null,
            imageId: $imageId,
            tagName: 'rating',
            userId: (int)$user->getId(),
            created: new DateTime(),
        );
        $this->tagSuggestionService->saveAsNew($legacySuggestion);

        self::assertFalse($this->tagSuggestionService->approve((int)$legacySuggestion->getId()));
        self::assertNull($this->tagService->findTagByName('rating'));
        self::assertSame([], $this->tagAssociationService->getTagsForImage($imageId));
        self::assertContains('rating', array_column($this->tagSuggestionService->getQueue(), 'tagName'));
    }

    public function testLegacyReservedTagCanBeRemovedAndDeletedForCleanup(): void
    {
        $category = new TagCategoryEntity(null, 'legacy-cleanup-' . bin2hex(random_bytes(4)));
        $this->tagService->saveAsNew($category);
        $legacyTag = new TagEntity(null, 'rating', (int)$category->getId());
        $this->tagService->saveAsNew($legacyTag);
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        $this->tagAssociationService->saveAsNew(new ImageTagEntity($image->getId(), $legacyTag->getId()));

        self::assertTrue($this->tagAssociationService->removeTagFromImage($image->getId(), 'RATING'));
        self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));
        self::assertTrue($this->tagService->deleteTag('Rating'));
        self::assertNull($this->tagService->findTagByName('rating'));
    }

    private function assertThrowsInvalidArgument(callable $operation, string $label): void
    {
        try {
            $operation();
            self::fail("Expected InvalidArgumentException for $label.");
        } catch (InvalidArgumentException) {
            // Expected: reserved meta-tag names are not writable tag names.
        }
    }
}
