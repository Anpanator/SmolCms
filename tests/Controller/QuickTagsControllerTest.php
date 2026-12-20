<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Persistence\UserTagUsageEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\UserTagUsageService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;

class QuickTagsControllerTest extends FunctionalTestCase
{
    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private UserTagUsageService $userTagUsageService;

    #[Autowire]
    private SessionService $sessionService;

    public function testQuickTagsRequiresLoginAndReturnsSeededGlobalWithEmptyUserListsForANewUser(): void
    {
        self::loadImportedTagSeed();
        $anonymous = $this->simulateQuickTagsGet();
        self::assertSame(HttpStatus::UNAUTHORIZED, $anonymous->getStatus());
        self::assertNull($anonymous->getContent());

        $this->loginUser('quick-tags-empty-' . bin2hex(random_bytes(4)), 'Quick Tags Empty');
        $response = $this->simulateQuickTagsGet();

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(['global', 'userMostUsed', 'userRecent'], array_keys($body));
        self::assertNotEmpty($body['global']);
        self::assertNotContains('tagme', array_column($body['global'], 'name'));
        self::assertSame([], $body['userMostUsed']);
        self::assertSame([], $body['userRecent']);
    }

    public function testQuickTagsReturnsOrderedLimitedAndOverlappingRecentLists(): void
    {
        $this->loginUser('quick-tags-order-' . bin2hex(random_bytes(4)), 'Quick Tags Order');
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);

        $prefix = 'quick-' . bin2hex(random_bytes(4)) . '-';
        $tagNames = [];

        for ($index = 0; $index < 25; $index++) {
            $tagName = $prefix . sprintf('%02d', $index);
            $tagNames[] = $tagName;
            $category = $index === 0 ? 'Artist' : 'General';
            self::assertNotNull($this->tagService->createTag($tagName, $category));
            $tag = $this->tagService->findTagByName($tagName);
            self::assertNotNull($tag);
            $tag->setUsageCount(50 - $index);
            $this->tagService->update($tag);

            $this->userTagUsageService->saveAsNew(new UserTagUsageEntity(
                userId: $user->id,
                tagId: IdTestUtils::requireId($tag->getId()),
                usageCount: $index < 12 ? 12 - $index : 1,
                // The most-used tag is also the most recently used, so the
                // two user lists are allowed to overlap.
                lastUsedAt: $index === 0
                    ? new DateTime('2026-10-22 12:30:00')
                    : new DateTime(sprintf('2026-10-22 12:%02d:00', $index)),
            ));
        }

        $response = $this->simulateQuickTagsGet();

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(['global', 'userMostUsed', 'userRecent'], array_keys($body));
        self::assertCount(20, $body['global']);
        self::assertCount(10, $body['userMostUsed']);
        self::assertCount(10, $body['userRecent']);
        self::assertSame(array_slice($tagNames, 0, 20), array_column($body['global'], 'name'));
        self::assertSame('Artist', $body['global'][0]['category']);
        self::assertSame(array_slice($tagNames, 0, 10), array_column($body['userMostUsed'], 'name'));
        $expectedRecentTagNames = [$tagNames[0]];
        for ($index = 24; $index >= 16; $index--) {
            $expectedRecentTagNames[] = $tagNames[$index];
        }
        self::assertSame($expectedRecentTagNames, array_column($body['userRecent'], 'name'));
        self::assertSame(
            [$tagNames[0]],
            array_column($body['userMostUsed'], 'name')
                |> array_intersect(?, array_column($body['userRecent'], 'name'))
                |> array_values(...),
        );
        self::assertNotContains('tagme', array_column($body['global'], 'name'));
        self::assertNotContains('tagme', array_column($body['userMostUsed'], 'name'));
        self::assertNotContains('tagme', array_column($body['userRecent'], 'name'));
    }

    private function simulateQuickTagsGet(): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/tags/quick'),
            method: HttpMethod::GET,
        ));
    }
}
