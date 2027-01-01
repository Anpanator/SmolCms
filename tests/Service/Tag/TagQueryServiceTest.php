<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Tag;

use DateTime;
use PDO;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Persistence\TagCategoryEntity;
use SmolCms\Data\Persistence\TagEntity;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagQueryService;
use SmolCms\Service\Tag\TagService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class TagQueryServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private TagQueryService $tagQueryService;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private PDO $pdo;

    public function testSuggestionsAndBrowseOrderByUsageAndApplyCaseInsensitivePartialMatch(): void
    {
        $uploader = $this->createUserFixture('tag-query-uploader-' . bin2hex(random_bytes(4)), 'Tag Query Uploader');
        $image1 = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $uploader->getId(),
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-10-02 10:00:00'),
        );
        $image2 = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $uploader->getId(),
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
        $this->tagAssociationService->attachTagToImage($image1->getId(), $mostUsed);
        $this->tagAssociationService->attachTagToImage($image2->getId(), $mostUsed);
        $this->tagAssociationService->attachTagToImage($image1->getId(), $lessUsed);

        self::assertSame(
            [$mostUsed, $lessUsed, $unused],
            $this->tagQueryService->suggestTagNames(mb_strtoupper($prefix, 'UTF-8'))
        );
        self::assertSame(
            [
                ['name' => $mostUsed, 'category' => 'Artist', 'usageCount' => 2],
                ['name' => $lessUsed, 'category' => 'Copyright', 'usageCount' => 1],
                ['name' => $unused, 'category' => 'General', 'usageCount' => 0],
            ],
            $this->tagQueryService->browseTags(
                1,
                $prefix
                    |> substr(?, 1, -1)
                    |> mb_strtoupper(?, 'UTF-8'),
            )['tags']
        );
        self::assertSame(3, $this->tagQueryService->browseTags(1, substr($prefix, 1, -1))['total']);
        self::assertSame([], $this->tagQueryService->suggestTagNames(''));
    }

    public function testSuggestionsIncludeUndeletableTagme(): void
    {
        $this->tagService->findOrCreateTagId('TAGME');

        self::assertContains('tagme', $this->tagQueryService->suggestTagNames('tag'));
    }

    public function testSuggestionsUseSubstringMatchingStripLeadingDashAndSuggestMetaTags(): void
    {
        $prefix = 'substring-' . bin2hex(random_bytes(4));
        $middle = $prefix . '-middle-target';
        $other = $prefix . '-other';
        $this->tagService->createTag($middle);
        $this->tagService->createTag($other);

        self::assertSame([$middle], $this->tagQueryService->suggestTagNames('middle'));
        self::assertSame([$middle], $this->tagQueryService->suggestTagNames('MIDDLE'));
        self::assertSame([$middle], $this->tagQueryService->suggestTagNames('-' . $prefix . '-middle'));
        self::assertSame(
            ['tags' => [$middle], 'metaTags' => []],
            $this->tagQueryService->suggest('-' . $prefix . '-middle'),
        );
        $suggestion = $this->tagQueryService->suggest('a');
        self::assertSame(['date', 'orientation', 'rating'], $suggestion['metaTags']);
        self::assertArrayHasKey('tags', $suggestion);
        self::assertSame([], $this->tagQueryService->suggestMetaTagNames(''));
        self::assertSame(['height', 'width'], $this->tagQueryService->suggestMetaTagNames('h'));
        self::assertSame(['width'], $this->tagQueryService->suggestMetaTagNames('th'));
        self::assertSame(['rating'], $this->tagQueryService->suggestMetaTagNames('-rat'));
    }

    public function testLegacyReservedTagDoesNotAppearInRegularSuggestions(): void
    {
        $category = new TagCategoryEntity(null, 'legacy-suggest-' . bin2hex(random_bytes(4)));
        $this->tagService->saveAsNew($category);
        $legacy = new TagEntity(null, 'rating', (int)$category->getId());
        $this->tagService->saveAsNew($legacy);
        $ordinary = 'rating-ordinary-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($ordinary);

        self::assertSame([$ordinary], $this->tagQueryService->suggestTagNames('rating'));
        self::assertSame(['rating'], $this->tagQueryService->suggestMetaTagNames('rating'));
    }

    public function testUnicodeTagNamesAreNormalizedForSuggestionsAndBrowse(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $tagName = 'Ätag-' . $suffix;
        $normalizedTagName = mb_strtolower($tagName, 'UTF-8');

        self::assertNotNull($this->tagService->createTag($tagName));
        self::assertSame(
            1,
            $this->tagQueryService->browseTags(1, $normalizedTagName)['total'],
            'Unicode case variants should persist only one tag',
        );

        self::assertSame(
            $this->tagQueryService->suggestTagNames('Ä'),
            $this->tagQueryService->suggestTagNames('ä'),
            'Unicode case variants of a suggestion prefix should return the same results',
        );
        self::assertContains($normalizedTagName, $this->tagQueryService->suggestTagNames('Ä'));
        self::assertSame(
            [['name' => $normalizedTagName, 'category' => 'General', 'usageCount' => 0]],
            $this->tagQueryService->browseTags(1, 'ÄTAG-' . $suffix)['tags'],
            'Unicode mixed-case browse terms should match lowercased stored names',
        );
    }

    public function testUnicodeFullCaseFoldingIsConsistentForSuggestionsAndBrowse(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $sharpSName = 'Straße-' . $suffix;
        $sharpSNormalized = 'strasse-' . $suffix;
        $greekName = 'Σος-' . $suffix;
        $greekNormalized = 'σοσ-' . $suffix;
        self::assertNotNull($this->tagService->createTag($sharpSName));
        self::assertNotNull($this->tagService->createTag($greekName));

        self::assertSame([$sharpSNormalized], $this->tagQueryService->suggestTagNames('Straße-' . $suffix));
        self::assertSame([$sharpSNormalized], $this->tagQueryService->suggestTagNames('STRASSE-' . $suffix));
        foreach (['Σ', 'ς', 'σ'] as $sigmaVariant) {
            self::assertSame([$greekNormalized], $this->tagQueryService->suggestTagNames($sigmaVariant . 'ος-' . $suffix));
        }
        self::assertSame(
            [$sharpSNormalized],
            array_column($this->tagQueryService->browseTags(1, 'STRASSE-' . $suffix)['tags'], 'name'),
        );
        self::assertSame(
            [$greekNormalized],
            array_column($this->tagQueryService->browseTags(1, 'ΣΟΣ-' . $suffix)['tags'], 'name'),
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
                array_column($this->tagQueryService->browseTags(1, $literalName)['tags'], 'name'),
                "Browse must treat the $label LIKE character literally.",
            );
            self::assertSame(
                [$literalName],
                $this->tagQueryService->suggestTagNames($suggestionPrefix),
                "Suggestions must treat the $label LIKE character literally.",
            );
        }

        self::assertSame([], $this->tagQueryService->suggestTagNames(''));
        $tagCount = (int)$this->pdo->query('SELECT COUNT(*) FROM tag')->fetchColumn();
        $emptyBrowse = $this->tagQueryService->browseTags();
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

        $firstPage = $this->tagQueryService->browseTags(1, $prefix);
        $secondPage = $this->tagQueryService->browseTags(2, $prefix);

        self::assertSame(26, $firstPage['total']);
        self::assertSame(25, $firstPage['perPage']);
        self::assertCount(25, $firstPage['tags']);
        self::assertSame(2, $secondPage['page']);
        self::assertCount(1, $secondPage['tags']);
    }
}
