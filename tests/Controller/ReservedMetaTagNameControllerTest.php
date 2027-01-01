<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\MetaTag;
use SmolCms\Data\Persistence\ImageTagEntity;
use SmolCms\Data\Persistence\TagCategoryEntity;
use SmolCms\Data\Persistence\TagEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\TagSuggestionService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\LoginWithAccessLevel;
use SmolCms\TestUtils\UserFixtureTrait;

final class ReservedMetaTagNameControllerTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;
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
        $this->createUserFixture('reserved-meta-controller-default-' . bin2hex(random_bytes(4)), 'Reserved Meta Controller Uploader');
    }

    public function testAllApiWritePathsRejectReservedMetaTagNames(): void
    {
        $this->loginUserWithAccessLevel(
            'reserved-meta-writer-' . bin2hex(random_bytes(4)),
            'Reserved Meta Writer',
            AccessLevel::MOD,
        );
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        $imageId = $image->getId();

        foreach ([...MetaTag::names(), 'Rating', '  HEIGHT  '] as $reservedName) {
            $tagResponse = $this->simulatePost('/api/tags', ['name' => $reservedName]);
            self::assertSame(HttpStatus::BAD_REQUEST, $tagResponse->getStatus(), $reservedName);
            self::assertNull($tagResponse->getContent(), $reservedName);

            $associationResponse = $this->simulatePost('/api/image/tags', [
                'imageId' => $imageId,
                'tags' => $reservedName,
            ]);
            self::assertSame(HttpStatus::BAD_REQUEST, $associationResponse->getStatus(), $reservedName);
            self::assertNull($associationResponse->getContent(), $reservedName);

            $suggestionResponse = $this->simulatePost('/api/tag-suggestions', [
                'imageId' => $imageId,
                'tags' => $reservedName,
            ]);
            self::assertSame(HttpStatus::BAD_REQUEST, $suggestionResponse->getStatus(), $reservedName);
            self::assertNull($suggestionResponse->getContent(), $reservedName);
        }

        self::assertSame([], $this->tagAssociationService->getTagsForImage($imageId));
        self::assertSame([], $this->tagSuggestionService->getQueue());
        foreach (MetaTag::names() as $metaName) {
            self::assertNull($this->tagService->findTagByName($metaName));
        }

        $validName = 'reserved-controller-valid-' . bin2hex(random_bytes(4));
        $mixedAssociation = $this->simulatePost('/api/image/tags', [
            'imageId' => $imageId,
            'tags' => "$validName, rating",
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $mixedAssociation->getStatus());
        self::assertSame([], $this->tagAssociationService->getTagsForImage($imageId));

        $mixedSuggestion = $this->simulatePost('/api/tag-suggestions', [
            'imageId' => $imageId,
            'tags' => "$validName, rating",
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $mixedSuggestion->getStatus());
        self::assertSame([], $this->tagSuggestionService->getQueue());
    }

    public function testLegacyReservedTagCanStillBeRemovedAndDeletedByApi(): void
    {
        $category = new TagCategoryEntity(null, 'legacy-api-cleanup-' . bin2hex(random_bytes(4)));
        $this->tagService->saveAsNew($category);
        $legacyTag = new TagEntity(null, 'rating', (int)$category->getId());
        $this->tagService->saveAsNew($legacyTag);
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: 1,
            status: ImageStatus::ACCEPTED,
        );
        $this->tagAssociationService->saveAsNew(new ImageTagEntity($image->getId(), $legacyTag->getId()));

        $this->loginUserWithAccessLevel(
            'legacy-reserved-admin-' . bin2hex(random_bytes(4)),
            'Legacy Reserved Admin',
            AccessLevel::ADMIN,
        );
        $removeResponse = $this->simulatePost('/api/image/tags/remove', [
            'imageId' => $image->getId(),
            'tag' => 'RATING',
        ]);
        self::assertSame(HttpStatus::NO_CONTENT, $removeResponse->getStatus());
        self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));

        $deleteResponse = $this->simulatePost('/api/tags/delete', ['name' => ' Rating ']);
        self::assertSame(HttpStatus::NO_CONTENT, $deleteResponse->getStatus());
        self::assertNull($this->tagService->findTagByName('rating'));
    }

    /** @param array<string, mixed> $params */
    private function simulatePost(string $path, array $params): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: HttpMethod::POST,
            postParams: $params,
        ));
    }
}
