<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use PDO;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\ImageTagRemoveRequest;
use SmolCms\Data\Request\ImageTagsRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Controller\ImageTagController;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Image\ImageAccessPolicy;
use SmolCms\Service\Image\ImageTagMutationPolicy;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\UserTagUsageService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\LoginWithAccessLevel;
use SmolCms\TestUtils\UserFixtureTrait;

class ImageTagControllerTest extends FunctionalTestCase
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
    private AuditLogQueryService $auditLogService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private UserTagUsageService $userTagUsageService;

    #[Autowire]
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUserFixture('image-tag-default-' . bin2hex(random_bytes(4)), 'Image Tag Uploader');
    }

    public function testAddActionRequiresAuthenticationAppliesOnlyExistingTagsAndAuditsNewAssociations(): void
    {
        $unauthorized = $this->simulateImageTagsPost('/api/image/tags', ['imageId' => 1, 'tags' => 'cat']);
        self::assertSame(HttpStatus::UNAUTHORIZED, $unauthorized->getStatus());

        $loginName = 'image-tag-add-' . bin2hex(random_bytes(5));
        $this->loginUser($loginName, 'Image Tag Add');
        $userId = $this->sessionService->getUserData()->id;
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $userId,
            status: ImageStatus::ACCEPTED,
        );
        $tagName = 'known-' . bin2hex(random_bytes(4));
        $unknownName = 'unknown-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);

        $response = $this->simulateImageTagsPost('/api/image/tags', [
            'imageId' => $image->getId(),
            'tags' => mb_strtoupper($tagName, 'UTF-8') . ', ' . $unknownName,
        ]);

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame(
            ['applied' => [$tagName], 'unknown' => [$unknownName]],
            json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR),
        );
        self::assertSame([$tagName], $this->tagAssociationService->getTagsForImage($image->getId()));
        $usage = $this->userTagUsageService->findUsageForUserAndTag($userId, $tagName);
        self::assertNotNull($usage, 'a newly attached tag should be tracked for the active user');
        self::assertSame(1, $usage->getUsageCount());
        self::assertNotNull($usage->getLastUsedAt());
        $entries = $this->tagAddAuditEntries($loginName);
        self::assertCount(1, $entries);
        self::assertSame(AuditActionType::TAG_ADDED->value, $entries[0]['actionType']);
        self::assertSame("image_id={$image->getId()};tag=$tagName", $entries[0]['context']);

        $reattached = $this->simulateImageTagsPost('/api/image/tags', [
            'imageId' => $image->getId(),
            'tags' => $tagName,
        ]);
        self::assertSame(
            ['applied' => [$tagName], 'unknown' => []],
            json_decode((string)$reattached->getContent(), true, JSON_THROW_ON_ERROR),
        );
        self::assertCount(1, $this->tagAddAuditEntries($loginName));
        $reattachedUsage = $this->userTagUsageService->findUsageForUserAndTag($userId, $tagName);
        self::assertNotNull($reattachedUsage);
        self::assertSame(1, $reattachedUsage->getUsageCount());

        $this->simulateImageTagsPost('/api/image/tags', [
            'imageId' => $image->getId(),
            'tags' => 'tagme',
        ]);
        self::assertNull($this->userTagUsageService->findUsageForUserAndTag($userId, 'tagme'), 'system tagme usage must not be tracked');
    }

    public function testAddedTagsAppearInTheUsersRecentQuickTags(): void
    {
        $this->loginUser('image-tag-recent-' . bin2hex(random_bytes(5)), 'Image Tag Recent');
        $userId = $this->sessionService->getUserData()->id;
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $userId,
            status: ImageStatus::ACCEPTED,
        );
        $tagName = 'recent-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);

        $added = $this->simulateImageTagsPost('/api/image/tags', [
            'imageId' => $image->getId(),
            'tags' => $tagName,
        ]);
        self::assertSame(HttpStatus::OK, $added->getStatus());

        $quickTags = $this->simulateQuickTagsGet();
        self::assertSame(HttpStatus::OK, $quickTags->getStatus());
        $body = json_decode((string)$quickTags->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertContains($tagName, array_column($body['userRecent'], 'name'));
    }

    public function testAddActionReturnsBadRequestForInvalidFieldsAndNotFoundForUnknownImage(): void
    {
        $this->loginUser('image-tag-invalid-' . bin2hex(random_bytes(5)), 'Image Tag Invalid');

        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateImageTagsPost('/api/image/tags', ['imageId' => 0, 'tags' => 'valid'])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateImageTagsPost('/api/image/tags', ['imageId' => 1])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateImageTagsPost('/api/image/tags', ['imageId' => 1, 'tags' => ' , '])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateImageTagsPost('/api/image/tags', [
                'imageId' => 1,
                'tags' => str_repeat('x', TagInputLimits::MAX_TAG_LIST_LENGTH + 1),
            ])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateImageTagsPost('/api/image/tags', [
                'imageId' => 1,
                'tags' => (TagInputLimits::MAX_TAG_COUNT + 1)
                    |> array_fill(0, ?, 'tag')
                    |> implode(',', ?),
            ])->getStatus(),
        );
        // A single malformed entry makes the whole list invalid instead of being reported as unknown.
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateImageTagsPost('/api/image/tags', [
                'imageId' => 1,
                'tags' => 'valid, ' . str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1),
            ])->getStatus(),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateImageTagsPost('/api/image/tags', ['imageId' => 999999, 'tags' => 'valid'])->getStatus(),
        );
    }

    public function testTagActionsRejectMissingImageId(): void
    {
        $this->loginUser('image-tag-missing-image-id-' . bin2hex(random_bytes(5)), 'Image Tag Missing Image ID');

        $addResponse = $this->simulateImageTagsPost('/api/image/tags', ['tags' => 'valid']);
        self::assertSame(HttpStatus::BAD_REQUEST, $addResponse->getStatus());

        $removeResponse = $this->simulateImageTagsPost('/api/image/tags/remove', ['tag' => 'valid']);
        self::assertSame(HttpStatus::BAD_REQUEST, $removeResponse->getStatus());
    }

    public function testStaleForeignReaddIsDeniedWhenTagmeIsRemovedBeforeWrite(): void
    {
        $owner = $this->createUserFixture('tag-race-owner-' . bin2hex(random_bytes(4)), 'Tag Race Owner');
        $foreign = $this->createUserFixture('tag-race-foreign-' . bin2hex(random_bytes(4)), 'Tag Race Foreign');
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
                'tag-race-ordinary-' . $index . '-' . bin2hex(random_bytes(2)),
            );
        }

        $identity = new RequestIdentityService(new ContextService());
        $identity->setSessionUser(
            new SessionUserData($foreign->getId(), 'Tag Race Foreign', AccessLevel::NOVICE),
            $foreign,
        );
        $policy = new ImageAccessPolicy(
            $this->imageEntityService,
            $this->tagAssociationService,
            new ImageTagMutationPolicy(),
        );
        $pausingService = $this->getMockBuilder(TagAssociationService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addTagsToImageWithChanges'])
            ->getMock();
        $pauseRan = false;
        $transactionAtPause = null;
        $pausingService->expects(self::once())
            ->method('addTagsToImageWithChanges')
            ->willReturnCallback(
                function (int $imageId, array $tagNames, ?int $actorId) use (
                    $owner,
                    &$pauseRan,
                    &$transactionAtPause,
                ): array {
                    $pauseRan = true;
                    $transactionAtPause = $this->pdo->inTransaction();
                    self::assertTrue(
                        $this->tagAssociationService->removeTagFromImage($imageId, 'tagme', $owner->getId()),
                    );
                    return $this->tagAssociationService->addTagsToImageWithChanges($imageId, $tagNames, $actorId);
                },
            );
        $controller = new ImageTagController(
            $pausingService,
            $policy,
            $identity,
        );
        $rawRequest = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/tags'),
            method: HttpMethod::POST,
            postParams: ['imageId' => $imageId, 'tags' => 'tagme'],
        );

        $response = $controller->addAction(new ImageTagsRequest($rawRequest, $imageId, 'tagme'));

        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
        self::assertTrue($pauseRan, 'The competing removal must run at the paused service entry.');
        self::assertFalse($transactionAtPause, 'The pause must precede the stale write transaction.');
        self::assertNotContains('tagme', $this->tagAssociationService->getTagsForImage($imageId));
        self::assertSame(10, $this->tagAssociationService->countTagsForImage($imageId));
        self::assertSame(0, $this->tagService->getUsageCount('tagme'));
        $currentImage = $this->imageEntityService->findOneById($imageId);
        self::assertNotNull($currentImage);
        self::assertFalse($policy->canMutateTags($currentImage, AccessLevel::NOVICE, $foreign->getId()));
        self::assertFalse($policy->canViewSampleForTagme($currentImage, AccessLevel::NOVICE, $foreign->getId()));
        self::assertFalse($policy->canDownload($currentImage, AccessLevel::NOVICE, $foreign->getId()));
        self::assertFalse($policy->canViewDetail($currentImage, AccessLevel::NOVICE, $foreign->getId()));
    }

    public function testStaleOrdinaryRemovalIsDeniedAfterTagmeIsRemoved(): void
    {
        $owner = $this->createUserFixture('tag-remove-race-owner-' . bin2hex(random_bytes(4)), 'Tag Remove Race Owner');
        $foreign = $this->createUserFixture('tag-remove-race-foreign-' . bin2hex(random_bytes(4)), 'Tag Remove Race Foreign');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $owner->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $imageId = $image->getId();
        $prefix = 'tag-remove-race-' . bin2hex(random_bytes(4));
        $ordinaryTags = [];
        for ($index = 1; $index <= 10; $index++) {
            $ordinaryTags[] = $prefix . '-' . $index;
        }
        $this->tagAssociationService->attachTagToImage($imageId, 'tagme');
        foreach ($ordinaryTags as $ordinaryTag) {
            $this->tagAssociationService->attachTagToImage($imageId, $ordinaryTag);
        }

        $identity = new RequestIdentityService(new ContextService());
        $identity->setSessionUser(
            new SessionUserData($foreign->getId(), 'Tag Remove Race Foreign', AccessLevel::NOVICE),
            $foreign,
        );
        $policy = new ImageAccessPolicy(
            $this->imageEntityService,
            $this->tagAssociationService,
            new ImageTagMutationPolicy(),
        );
        $pausingService = $this->getMockBuilder(TagAssociationService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['removeTagFromImage'])
            ->getMock();
        $pauseRan = false;
        $transactionAtPause = null;
        $pausingService->expects(self::once())
            ->method('removeTagFromImage')
            ->willReturnCallback(
                function (int $imageId, string $tagName, ?int $actorId) use (
                    $owner,
                    &$pauseRan,
                    &$transactionAtPause,
                ): bool {
                    $pauseRan = true;
                    $transactionAtPause = $this->pdo->inTransaction();
                    self::assertTrue(
                        $this->tagAssociationService->removeTagFromImage($imageId, 'tagme', $owner->getId()),
                    );
                    return $this->tagAssociationService->removeTagFromImage($imageId, $tagName, $actorId);
                },
            );
        $controller = new ImageTagController(
            $pausingService,
            $policy,
            $identity,
        );
        $rawRequest = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/tags/remove'),
            method: HttpMethod::POST,
            postParams: ['imageId' => $imageId, 'tag' => $ordinaryTags[0]],
        );

        $response = $controller->removeAction(new ImageTagRemoveRequest($rawRequest, $imageId, $ordinaryTags[0]));

        self::assertSame(HttpStatus::FORBIDDEN, $response->getStatus());
        self::assertTrue($pauseRan, 'The competing tagme removal must run at the paused service entry.');
        self::assertFalse($transactionAtPause, 'The pause must precede the stale removal transaction.');
        $remainingTags = $this->tagAssociationService->getTagsForImage($imageId);
        self::assertEqualsCanonicalizing($ordinaryTags, $remainingTags);
        self::assertNotContains('tagme', $remainingTags);
        self::assertContains($ordinaryTags[0], $remainingTags);
        self::assertSame(0, $this->tagService->getUsageCount('tagme'));
        self::assertSame(1, $this->tagService->getUsageCount($ordinaryTags[0]));
        $foreignRemovals = $this->auditLogService->getRecentEntriesForUser($foreign->getId(), 50)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::TAG_REMOVED->value)
            |> array_values(...);
        self::assertSame([], $foreignRemovals);
    }

    public function testPendingReviewImagesAreForbiddenUnlessTaggedTagmeOrOwned(): void
    {
        $loginName = 'image-tag-pending-' . bin2hex(random_bytes(5));
        $this->loginUser($loginName, 'Image Tag Pending');
        $userId = $this->sessionService->getUserData()->id;
        $otherUserId = $userId === 1 ? 2 : 1;
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $otherUserId,
            status: ImageStatus::PENDING_REVIEW,
        );

        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateImageTagsPost('/api/image/tags', ['imageId' => $image->getId(), 'tags' => 'tag'])->getStatus(),
        );
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateImageTagsPost('/api/image/tags/remove', ['imageId' => $image->getId(), 'tag' => 'tag'])->getStatus(),
        );

        $gameTag = 'game-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($gameTag);
        $this->tagAssociationService->attachTagToImage($image->getId(), 'tagme');

        $addResponse = $this->simulateImageTagsPost('/api/image/tags', [
            'imageId' => $image->getId(),
            'tags' => $gameTag,
        ]);
        self::assertSame(HttpStatus::OK, $addResponse->getStatus());
        $tags = $this->tagAssociationService->getTagsForImage($image->getId());
        self::assertContains($gameTag, $tags);
        self::assertContains('tagme', $tags);

        $removeResponse = $this->simulateImageTagsPost('/api/image/tags/remove', [
            'imageId' => $image->getId(),
            'tag' => $gameTag,
        ]);
        self::assertSame(HttpStatus::NO_CONTENT, $removeResponse->getStatus());
    }

    public function testUploaderCanAddAndRemoveTagsOnOwnPendingReviewImage(): void
    {
        $this->loginUser('image-tag-owner-' . bin2hex(random_bytes(5)), 'Image Tag Owner');
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->id,
            status: ImageStatus::PENDING_REVIEW,
        );
        $tagName = 'pending-owner-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);

        $added = $this->simulateImageTagsPost('/api/image/tags', [
            'imageId' => $image->getId(),
            'tags' => $tagName,
        ]);
        self::assertSame(HttpStatus::OK, $added->getStatus());
        self::assertSame([$tagName], $this->tagAssociationService->getTagsForImage($image->getId()));

        $removed = $this->simulateImageTagsPost('/api/image/tags/remove', [
            'imageId' => $image->getId(),
            'tag' => $tagName,
        ]);
        self::assertSame(HttpStatus::NO_CONTENT, $removed->getStatus());
        self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));
    }

    public function testRemoveActionEnforcesTagmeMinimumAuditsRemovalAndMapsMissingRows(): void
    {
        self::assertSame(
            HttpStatus::UNAUTHORIZED,
            $this->simulateImageTagsPost('/api/image/tags/remove', ['imageId' => 1, 'tag' => 'tagme'])->getStatus(),
        );

        $loginName = 'image-tag-remove-' . bin2hex(random_bytes(5));
        $this->loginUser($loginName, 'Image Tag Remove');
        $userId = $this->sessionService->getUserData()->id;

        $image = ImageTestUtils::createImageEntity($this->imageEntityService, $userId);
        $ordinaryTag = 'remove-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($ordinaryTag);
        $this->simulateImageTagsPost('/api/image/tags', [
            'imageId' => $image->getId(),
            'tags' => $ordinaryTag,
        ]);
        $usageBeforeRemoval = $this->userTagUsageService->findUsageForUserAndTag($userId, $ordinaryTag);
        self::assertNotNull($usageBeforeRemoval);
        self::assertSame(1, $usageBeforeRemoval->getUsageCount());
        $removed = $this->simulateImageTagsPost('/api/image/tags/remove', [
            'imageId' => $image->getId(),
            'tag' => ' ' . mb_strtoupper($ordinaryTag, 'UTF-8') . ' ',
        ]);
        self::assertSame(HttpStatus::NO_CONTENT, $removed->getStatus());
        self::assertNull($removed->getContent());
        self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));
        $usageAfterRemoval = $this->userTagUsageService->findUsageForUserAndTag($userId, $ordinaryTag);
        self::assertNotNull($usageAfterRemoval);
        self::assertSame(0, $usageAfterRemoval->getUsageCount());
        self::assertSame(
            $usageBeforeRemoval->getLastUsedAt()?->format('Y-m-d H:i:s'),
            $usageAfterRemoval->getLastUsedAt()?->format('Y-m-d H:i:s'),
        );

        $entries = $this->auditLogService->getEntries(1, $loginName)['entries'];
        self::assertCount(
            2,
            $entries
                |> array_filter(
                    ?,
                    static fn(array $entry): bool => in_array($entry['actionType'], [
                        AuditActionType::TAG_ADDED->value,
                        AuditActionType::TAG_REMOVED->value,
                    ], true),
                ),
        );
        $removedEntry = ($entries
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::TAG_REMOVED->value)
            |> array_values(...))[0] ?? null;
        self::assertNotNull($removedEntry);
        self::assertSame("image_id={$image->getId()};tag=$ordinaryTag", $removedEntry['context']);

        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateImageTagsPost('/api/image/tags/remove', [
                'imageId' => $image->getId(),
                'tag' => 'missing-' . bin2hex(random_bytes(4)),
            ])->getStatus(),
        );
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateImageTagsPost('/api/image/tags/remove', [
                'imageId' => 999999,
                'tag' => 'tagme',
            ])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateImageTagsPost('/api/image/tags/remove', ['imageId' => 0, 'tag' => 'tagme'])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateImageTagsPost('/api/image/tags/remove', ['imageId' => $image->getId()])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateImageTagsPost('/api/image/tags/remove', [
                'imageId' => $image->getId(),
                'tag' => str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1),
            ])->getStatus(),
        );

        $blockedImage = ImageTestUtils::createImageEntity($this->imageEntityService, $userId);
        $this->tagAssociationService->attachTagToImage($blockedImage->getId(), 'tagme');
        $blocked = $this->simulateImageTagsPost('/api/image/tags/remove', [
            'imageId' => $blockedImage->getId(),
            'tag' => 'TAGME',
        ]);
        self::assertSame(HttpStatus::CONFLICT, $blocked->getStatus());
        self::assertContains('tagme', $this->tagAssociationService->getTagsForImage($blockedImage->getId()));

        $allowedImage = ImageTestUtils::createImageEntity($this->imageEntityService, $userId);
        $this->tagAssociationService->attachTagToImage($allowedImage->getId(), 'tagme');
        for ($index = 0; $index < 10; $index++) {
            $this->tagAssociationService->attachTagToImage($allowedImage->getId(), 'other-' . $index . '-' . bin2hex(random_bytes(2)));
        }
        self::assertSame(11, $this->tagAssociationService->countTagsForImage($allowedImage->getId()));
        $allowed = $this->simulateImageTagsPost('/api/image/tags/remove', [
            'imageId' => $allowedImage->getId(),
            'tag' => 'tagme',
        ]);
        self::assertSame(HttpStatus::NO_CONTENT, $allowed->getStatus());
        self::assertSame(10, $this->tagAssociationService->countTagsForImage($allowedImage->getId()));
        self::assertNull($this->userTagUsageService->findUsageForUserAndTag($userId, 'tagme'));
    }

    /** @return list<array{actionType: int, context: string}> */
    private function tagAddAuditEntries(string $loginName): array
    {
        return $this->auditLogService->getEntries(1, $loginName)['entries']
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::TAG_ADDED->value)
            |> array_values(...);
    }


    private function simulateQuickTagsGet(): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/tags/quick'),
            method: HttpMethod::GET,
        ));
    }

    private function simulateImageTagsPost(string $path, array $postParams): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: HttpMethod::POST,
            postParams: $postParams,
        ));
    }
}
