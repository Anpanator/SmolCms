<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Persistence\ImageTagEntity;
use SmolCms\Data\Persistence\TagCategoryEntity;
use SmolCms\Data\Persistence\TagEntity;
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
use SmolCms\TestUtils\UserFixtureTrait;

final class ImageTagSearchControllerTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;
    use UserFixtureTrait;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private SessionService $sessionService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUserFixture('image-tag-search-default-' . bin2hex(random_bytes(4)), 'Image Tag Search Uploader');
    }

    public function testAuthenticatedMetaFiltersCoverEveryMetaTagModifierSpacesAndNegation(): void
    {
        $this->loginUser('meta-search-viewer-' . bin2hex(random_bytes(4)), 'Meta Search Viewer');
        $safeLandscape = $this->createImage('2026-01-31 23:59:59', ImageRating::SAFE, 120, 40);
        $questionablePortrait = $this->createImage('2026-02-01 00:00:00', ImageRating::QUESTIONABLE, 40, 120);
        $nudityLandscape = $this->createImage('2026-02-01 12:00:00', ImageRating::NUDITY, 200, 100);
        $hardcoreDayAfter = $this->createImage('2026-02-02 00:00:00', ImageRating::HARDCORE, 100, 50);
        $unratedNullDimensions = $this->createImage('2026-02-01 23:59:59', null, null, null);

        $this->assertSearch($safeLandscape, ['tags' => 'rating: safe'], 'rating equality');
        $this->assertSearch(
            $questionablePortrait,
            ['tags' => '  RATING :   QUESTIONABLE  '],
            'meta names and values are case-insensitive with spaces',
        );
        $this->assertSearch($nudityLandscape, ['tags' => 'rating: nudity'], 'rating nudity');
        $this->assertSearch($hardcoreDayAfter, ['tags' => 'rating: hardcore'], 'rating hardcore');
        $this->assertSearch([], ['tags' => 'rating: bogus'], 'unknown rating is empty', expectEmpty: true);
        $this->assertSearch(
            [],
            ['tags' => 'rating: >safe'],
            'rating rejects comparison modifiers',
            expectEmpty: true,
        );
        $this->assertSearch(
            [$safeLandscape, $questionablePortrait, $nudityLandscape, $unratedNullDimensions],
            ['tags' => '-rating: hardcore'],
            'negated rating excludes matching rows',
        );

        $this->assertSearch($nudityLandscape, ['tags' => 'id: ' . $nudityLandscape->getId()], 'id equality');
        $this->assertSearch(
            [$safeLandscape, $questionablePortrait],
            ['tags' => 'id: < ' . $nudityLandscape->getId()],
            'id less than',
        );
        $this->assertSearch(
            [$nudityLandscape, $hardcoreDayAfter, $unratedNullDimensions],
            ['tags' => 'id: > ' . $questionablePortrait->getId()],
            'id greater than',
        );
        $this->assertSearch(
            [$safeLandscape, $questionablePortrait, $hardcoreDayAfter, $unratedNullDimensions],
            ['tags' => '-id: ' . $nudityLandscape->getId()],
            'negated id',
        );

        $this->assertSearch(
            [$questionablePortrait, $nudityLandscape, $unratedNullDimensions],
            ['tags' => 'date: 2026-02-01'],
            'date equality covers the whole calendar day',
        );
        $this->assertSearch(
            [$nudityLandscape, $hardcoreDayAfter, $unratedNullDimensions],
            ['tags' => 'date: >2026-02-01'],
            'date greater than compares against midnight',
        );
        $this->assertSearch(
            [$nudityLandscape, $hardcoreDayAfter, $unratedNullDimensions],
            ['tags' => 'date:   >   2026-02-01'],
            'date modifier allows spaces',
        );
        $this->assertSearch(
            $safeLandscape,
            ['tags' => 'date: <2026-02-01'],
            'date less than compares against midnight',
        );
        $this->assertSearch(
            [$safeLandscape, $hardcoreDayAfter],
            ['tags' => '-date: 2026-02-01'],
            'negated date equality inverts the whole-day range',
        );
        $this->assertSearch(
            [$safeLandscape, $questionablePortrait],
            ['tags' => '-date: >2026-02-01'],
            'negated greater-than date includes the boundary',
        );
        $this->assertSearch(
            [$hardcoreDayAfter],
            ['tags' => '-date: <2026-02-02'],
            'negated less-than date inverts the boundary',
        );
        $this->assertSearch(
            [],
            ['tags' => 'date: 2026-02-30'],
            'invalid calendar date yields an empty result',
            expectEmpty: true,
        );

        $this->assertSearch(
            [$safeLandscape, $nudityLandscape, $hardcoreDayAfter],
            ['tags' => 'orientation: landscape'],
            'orientation landscape',
        );
        $this->assertSearch($questionablePortrait, ['tags' => 'orientation: PORTRAIT'], 'orientation portrait');
        $this->assertSearch(
            [$questionablePortrait, $unratedNullDimensions],
            ['tags' => '-orientation: landscape'],
            'negated orientation includes equal and null dimensions',
        );
        $this->assertSearch(
            [$safeLandscape, $nudityLandscape, $hardcoreDayAfter, $unratedNullDimensions],
            ['tags' => '-orientation: portrait'],
            'negated portrait includes equal and null dimensions',
        );
        $this->assertSearch(
            [],
            ['tags' => 'orientation: >landscape'],
            'orientation rejects comparison modifiers',
            expectEmpty: true,
        );

        $this->assertSearch($hardcoreDayAfter, ['tags' => 'width: 100'], 'width equality');
        $this->assertSearch(
            [$safeLandscape, $nudityLandscape],
            ['tags' => 'width: > 100'],
            'width greater than',
        );
        $this->assertSearch($questionablePortrait, ['tags' => 'width: <100'], 'width less than');
        $this->assertSearch(
            [$safeLandscape, $questionablePortrait, $nudityLandscape, $unratedNullDimensions],
            ['tags' => '-width: 100'],
            'negated width includes null dimensions',
        );
        $this->assertSearch(
            [$questionablePortrait, $hardcoreDayAfter, $unratedNullDimensions],
            ['tags' => '-width: > 100'],
            'negated width comparison includes null dimensions',
        );

        $this->assertSearch($hardcoreDayAfter, ['tags' => 'height: 50'], 'height equality');
        $this->assertSearch(
            [$questionablePortrait, $nudityLandscape],
            ['tags' => 'height: > 50'],
            'height greater than',
        );
        $this->assertSearch($safeLandscape, ['tags' => 'height: <50'], 'height less than');
        $this->assertSearch(
            [$safeLandscape, $questionablePortrait, $nudityLandscape, $unratedNullDimensions],
            ['tags' => '-height: 50'],
            'negated height includes null dimensions',
        );
        $this->assertSearch(
            [$safeLandscape, $nudityLandscape, $hardcoreDayAfter, $unratedNullDimensions],
            ['tags' => '-height: > 100'],
            'negated height comparison includes null dimensions',
        );

        $this->assertSearch(
            [],
            ['tags' => 'width: > 0, height: > 0, rating: <safe'],
            'one nonsense condition empties the whole filter',
            expectEmpty: true,
        );
    }

    public function testRegularNegationAndMetaTermsCombineWithAndSemantics(): void
    {
        $marker = 'meta-combine-marker-' . bin2hex(random_bytes(4));
        $alpha = 'meta-combine-alpha-' . bin2hex(random_bytes(4));
        $beta = 'meta-combine-beta-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($marker);
        $this->tagService->createTag($alpha);
        $this->tagService->createTag($beta);

        $first = $this->createImage('2026-03-01 10:00:00', ImageRating::SAFE, 120, 60);
        $second = $this->createImage('2026-03-01 11:00:00', ImageRating::SAFE, 40, 120);
        $third = $this->createImage('2026-03-01 12:00:00', ImageRating::NUDITY, 120, 60);
        foreach ([$first, $second, $third] as $image) {
            $this->tagAssociationService->attachTagToImage($image->getId(), $marker);
        }
        $this->tagAssociationService->attachTagToImage($first->getId(), $alpha);
        $this->tagAssociationService->attachTagToImage($second->getId(), $alpha);
        $this->tagAssociationService->attachTagToImage($second->getId(), $beta);

        $this->assertSearch(
            [$first],
            ['tags' => "$marker, -$beta, rating: safe"],
            'regular negation and meta filter combine with AND',
        );
        $this->assertSearch(
            [$first],
            ['tags' => "$marker, -" . mb_strtoupper($beta, 'UTF-8') . ', rating: safe'],
            'regular negation is case-insensitive',
        );
        $this->assertSearch(
            [$first],
            ['tags' => "$marker, width: > 50, height: > 50, -rating: nudity"],
            'all term kinds combine with AND',
        );
        $this->assertSearch(
            [],
            ['tags' => "$marker, rating: safe, rating: nudity"],
            'contradictory filters yield an empty result',
            expectEmpty: true,
        );
    }

    public function testNonsenseFiltersReturnEmptyResultsWhileValidationLimitsRemain(): void
    {
        $image = $this->createImage('2026-04-01 10:00:00', ImageRating::SAFE, 100, 50);
        $marker = 'meta-nonsense-' . bin2hex(random_bytes(4));
        $this->tagAssociationService->attachTagToImage($image->getId(), $marker);

        $nonsenseFilters = [
            'unknown meta' => 'unknown: value',
            'unknown rating' => 'rating: explicit',
            'bad id' => 'id: 0',
            'bad date' => 'date: 2026-02-30',
            'bad orientation' => 'orientation: square',
            'bad width' => 'width: wide',
            'bad height' => 'height: -1',
            'bad modifier' => 'date: >=2026-04-01',
            'missing value' => 'rating:',
            'valid plus nonsense' => "$marker, rating: bogus",
            'dash only' => '-',
            'unknown colon tag' => 'some:tag',
        ];
        foreach ($nonsenseFilters as $label => $tags) {
            $this->assertSearch([], ['tags' => $tags], $label, expectEmpty: true);
        }

        foreach (
            [
                'malformed UTF-8' => "\xFF",
                'tag list too long' => str_repeat('x', TagInputLimits::MAX_TAG_LIST_LENGTH + 1),
                'too many tags' => implode(',', array_fill(0, TagInputLimits::MAX_TAG_COUNT + 1, 'tag')),
                'empty tag list' => ' , ',
                'overlong entry' => 'valid, ' . str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1),
            ] as $label => $tags
        ) {
            $response = $this->simulateListRequest(['tags' => $tags]);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
    }

    public function testAnonymousVisibilityInteractionsAndPendingReviewTotalsAndTagClouds(): void
    {
        $marker = 'meta-visibility-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($marker);
        $base = new DateTime('2026-05-01 00:00:00');
        $images = [];
        foreach ([
            'safe' => [ImageRating::SAFE, 0],
            'questionable' => [ImageRating::QUESTIONABLE, 1],
            'nudity' => [ImageRating::NUDITY, 2],
            'hardcore' => [ImageRating::HARDCORE, 3],
            'unrated' => [null, 4],
        ] as $label => [$rating, $minutes]) {
            $images[$label] = ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: 1,
                status: ImageStatus::ACCEPTED,
                uploadDate: (clone $base)->modify('+' . $minutes . ' minutes'),
                rating: $rating,
            );
            $this->tagAssociationService->attachTagToImage($images[$label]->getId(), $marker);
        }

        $this->assertSearch(
            [$images['safe'], $images['questionable']],
            ['tags' => $marker],
            'anonymous sees only safe and questionable accepted images',
        );
        $this->assertSearch(
            $images['safe'],
            ['tags' => "$marker, rating: safe"],
            'anonymous positive rating filter intersects visibility',
        );
        $this->assertSearch(
            [],
            ['tags' => "$marker, rating: hardcore"],
            'anonymous cannot request restricted ratings',
            expectEmpty: true,
        );
        $this->assertSearch(
            $images['questionable'],
            ['tags' => "$marker, -rating: safe"],
            'anonymous negation cannot include hidden ratings or unrated rows',
        );
        $this->assertSearch(
            [$images['safe'], $images['questionable']],
            ['tags' => "$marker, -rating: hardcore"],
            'anonymous negation keeps only visible ratings',
        );
        $this->assertSearch(
            [$images['safe'], $images['questionable']],
            ['tags' => "$marker, orientation: landscape"],
            'anonymous orientation filter keeps visibility',
        );

        $this->loginUser('meta-visibility-viewer-' . bin2hex(random_bytes(4)), 'Meta Visibility Viewer');
        $this->assertSearch(
            [$images['safe'], $images['questionable'], $images['nudity'], $images['unrated']],
            ['tags' => "$marker, -rating: hardcore"],
            'authenticated negation includes restricted and unrated non-matching rows',
        );
        $this->assertSearch(
            [$images['questionable'], $images['nudity'], $images['hardcore'], $images['unrated']],
            ['tags' => "$marker, -rating: safe"],
            'authenticated negation includes null and other ratings',
        );
    }

    public function testMetaFilterPaginationTotalsAndTagCloudUseTheFilteredVisiblePage(): void
    {
        $prefix = 'meta-page-' . bin2hex(random_bytes(4));
        $marker = $prefix . '-marker';
        $alpha = $prefix . '-alpha';
        $beta = $prefix . '-beta';
        $zeta = $prefix . '-zeta';
        foreach ([$marker, $alpha, $beta, $zeta] as $tagName) {
            $this->tagService->createTag($tagName);
        }

        $base = new DateTime('2026-06-01 00:00:00');
        $oldest = null;
        for ($index = 0; $index < 21; $index++) {
            $image = ImageTestUtils::createImageEntity(
                $this->imageEntityService,
                userId: 1,
                status: ImageStatus::ACCEPTED,
                uploadDate: (clone $base)->modify('+' . $index . ' minutes'),
                rating: ImageRating::SAFE,
            );
            if ($index === 0) {
                $oldest = $image;
            }
            $this->tagAssociationService->attachTagToImage($image->getId(), $marker);
            $this->tagAssociationService->attachTagToImage($image->getId(), $alpha);
            if ($index > 0) {
                $this->tagAssociationService->attachTagToImage($image->getId(), $beta);
            } else {
                $this->tagAssociationService->attachTagToImage($image->getId(), $zeta);
            }
        }
        $restricted = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: (clone $base)->modify('+30 minutes'),
            rating: ImageRating::NUDITY,
        );
        $this->tagAssociationService->attachTagToImage($restricted->getId(), $marker);
        $this->tagAssociationService->attachTagToImage($restricted->getId(), $alpha);

        $firstPage = $this->decodeResponse($this->simulateListRequest([
            'tags' => "$marker, rating: safe",
        ]));
        self::assertSame(21, $firstPage['total']);
        self::assertSame(1, $firstPage['page']);
        self::assertSame(20, $firstPage['perPage']);
        self::assertCount(20, $firstPage['images']);
        self::assertNotContains($oldest?->getId(), array_column($firstPage['images'], 'id'));
        self::assertNotContains($restricted->getId(), array_column($firstPage['images'], 'id'));
        self::assertSame(
            [
                ['name' => $alpha, 'imageCount' => 20],
                ['name' => $beta, 'imageCount' => 20],
                ['name' => $marker, 'imageCount' => 20],
            ],
            $firstPage['tags'],
        );

        $secondPage = $this->decodeResponse($this->simulateListRequest([
            'page' => '2',
            'tags' => "$marker, rating: safe",
        ]));
        self::assertSame(21, $secondPage['total']);
        self::assertSame(2, $secondPage['page']);
        self::assertSame([$oldest?->getId()], array_column($secondPage['images'], 'id'));
        self::assertSame(
            [
                ['name' => $alpha, 'imageCount' => 1],
                ['name' => $marker, 'imageCount' => 1],
                ['name' => $zeta, 'imageCount' => 1],
            ],
            $secondPage['tags'],
        );
    }

    public function testMetaFiltersRespectPendingReviewVisibility(): void
    {
        $loginName = 'meta-pending-viewer-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Meta Pending Viewer');
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);
        $otherUserId = $user->id === 1 ? 2 : 1;
        $marker = 'meta-pending-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($marker);

        $accepted = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $otherUserId,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime('2026-07-01 10:00:00'),
            rating: ImageRating::SAFE,
        );
        $ownPending = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->id,
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-07-01 11:00:00'),
            rating: ImageRating::SAFE,
        );
        $foreignPending = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $otherUserId,
            status: ImageStatus::PENDING_REVIEW,
            uploadDate: new DateTime('2026-07-01 12:00:00'),
            rating: ImageRating::SAFE,
        );
        foreach ([$accepted, $ownPending, $foreignPending] as $image) {
            $this->tagAssociationService->attachTagToImage($image->getId(), $marker);
        }

        $this->assertSearch(
            [$accepted, $ownPending],
            ['tags' => "$marker, rating: safe"],
            'regular viewer sees accepted and own pending-review matches',
        );

        $this->loginUserWithAccessLevel(
            'meta-pending-mod-' . bin2hex(random_bytes(4)),
            'Meta Pending Moderator',
            AccessLevel::MOD,
        );
        $this->assertSearch(
            [$accepted, $ownPending, $foreignPending],
            ['tags' => "$marker, rating: safe"],
            'moderator sees all pending-review matches',
        );
    }

    public function testLegacyReservedTagCollisionSearchAndSuggestionBehavior(): void
    {
        $legacyTag = $this->createLegacyTag('rating');
        $this->loginUser('meta-collision-viewer-' . bin2hex(random_bytes(4)), 'Meta Collision Viewer');

        $withLegacyTag = $this->createImage('2026-08-01 10:00:00', ImageRating::SAFE, 100, 50);
        $safeWithoutLegacyTag = $this->createImage('2026-08-01 11:00:00', ImageRating::SAFE, 100, 50);
        $hardcore = $this->createImage('2026-08-01 12:00:00', ImageRating::HARDCORE, 100, 50);
        $this->tagAssociationService->saveAsNew(new ImageTagEntity(
            $withLegacyTag->getId(),
            $legacyTag->getId(),
        ));

        $this->assertSearch(
            $withLegacyTag,
            ['tags' => 'rating'],
            'a bare reserved name searches a legacy tag as a regular tag',
        );
        $this->assertSearch(
            [$safeWithoutLegacyTag, $hardcore],
            ['tags' => '-rating'],
            'negated bare reserved name excludes the legacy tag',
        );
        $this->assertSearch(
            [$withLegacyTag, $safeWithoutLegacyTag],
            ['tags' => 'rating: safe'],
            'colon syntax always uses meta semantics',
        );
        $this->assertSearch(
            $hardcore,
            ['tags' => 'rating: hardcore'],
            'meta syntax ignores a colliding legacy tag',
        );

        $suggestions = $this->decodeResponse($this->simulateSuggestRequest(['q' => 'rating']));
        self::assertSame(['tags' => [], 'metaTags' => ['rating']], $suggestions);
    }

    /**
     * @param list<ImageEntity>|ImageEntity $expected
     * @param array<string, string> $params
     */
    private function assertSearch(
        array|ImageEntity $expected,
        array             $params,
        string            $message,
        bool              $expectEmpty = false,
    ): void {
        $expectedImages = is_array($expected) ? $expected : [$expected];
        $response = $this->simulateListRequest($params);
        self::assertSame(HttpStatus::OK, $response->getStatus(), $message);
        $body = $this->decodeResponse($response);
        self::assertSame(count($expectedImages), $body['total'], $message);
        $expectedIds = array_map(static fn(ImageEntity $image): ?int => $image->getId(), $expectedImages);
        self::assertEqualsCanonicalizing($expectedIds, array_column($body['images'], 'id'), $message);
        if ($expectEmpty) {
            self::assertSame([], $body['images'], $message);
            self::assertSame([], $body['tags'], $message);
        }
    }

    private function createImage(
        string       $uploadDate,
        ?ImageRating $rating,
        ?int         $width,
        ?int         $height,
    ): ImageEntity {
        return ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
            uploadDate: new DateTime($uploadDate),
            rating: $rating,
            width: $width,
            height: $height,
        );
    }

    private function createLegacyTag(string $name): TagEntity
    {
        $category = new TagCategoryEntity(null, 'legacy-collision-' . bin2hex(random_bytes(4)));
        $this->tagService->saveAsNew($category);
        $tag = new TagEntity(null, $name, (int)$category->getId());
        $this->tagService->saveAsNew($tag);
        return $tag;
    }

    /** @return array<string, mixed> */
    private function decodeResponse(Response $response): array
    {
        self::assertIsString($response->getContent());
        $decoded = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    private function simulateListRequest(?array $params = null): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/images'),
            method: HttpMethod::GET,
            getParams: $params,
        ));
    }

    /** @param array<string, mixed> $params */
    private function simulateSuggestRequest(array $params): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/tags/suggest'),
            method: HttpMethod::GET,
            getParams: $params,
        ));
    }
}
