<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Tag;

use DateTime;
use SmolCms\Data\Persistence\UserTagUsageEntity;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\UserTagUsageService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class UserTagUsageServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private UserTagUsageService $userTagUsageService;

    #[Autowire]
    private TagService $tagService;

    private function createUser(string $suffix): int
    {
        return IdTestUtils::requireId($this->createUserFixture(
            'user-usage-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'User Usage ' . ucfirst($suffix),
        )->getId());
    }

    public function testAddIncrementsAndRemoveFloorsUsageWithoutChangingLastUsedAt(): void
    {
        $tagName = 'user-usage-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);
        $userId = $this->createUser('add');

        $this->userTagUsageService->recordTagAdded($userId, $tagName);
        $this->userTagUsageService->recordTagAdded($userId, $tagName);
        $afterAdds = $this->userTagUsageService->findUsageForUserAndTag($userId, $tagName);
        self::assertNotNull($afterAdds);
        self::assertSame(2, $afterAdds->getUsageCount());
        self::assertNotNull($afterAdds->getLastUsedAt());

        $this->userTagUsageService->recordTagRemoved($userId, $tagName);
        $afterFirstRemoval = $this->userTagUsageService->findUsageForUserAndTag($userId, $tagName);
        self::assertNotNull($afterFirstRemoval);
        self::assertSame(1, $afterFirstRemoval->getUsageCount());
        self::assertSame(
            $afterAdds->getLastUsedAt()?->format('Y-m-d H:i:s'),
            $afterFirstRemoval->getLastUsedAt()?->format('Y-m-d H:i:s'),
        );

        $this->userTagUsageService->recordTagRemoved($userId, $tagName);
        $this->userTagUsageService->recordTagRemoved($userId, $tagName);
        $afterFloor = $this->userTagUsageService->findUsageForUserAndTag($userId, $tagName);
        self::assertNotNull($afterFloor);
        self::assertSame(0, $afterFloor->getUsageCount());
        self::assertSame(
            $afterAdds->getLastUsedAt()?->format('Y-m-d H:i:s'),
            $afterFloor->getLastUsedAt()?->format('Y-m-d H:i:s'),
        );
    }

    public function testRecentListExcludesRemovedTagsAndIncludesAttachedTags(): void
    {
        $userId = $this->createUser('recent');
        $prefix = 'user-usage-recent-' . bin2hex(random_bytes(4)) . '-';
        $attachedTagNames = [];
        for ($index = 0; $index < 11; $index++) {
            $tagName = $prefix . 'attached-' . sprintf('%02d', $index);
            $attachedTagNames[] = $tagName;
            self::assertNotNull($this->tagService->createTag($tagName));
            $this->userTagUsageService->recordTagAdded($userId, $tagName);
        }

        $removedTagName = $prefix . 'removed';
        self::assertNotNull($this->tagService->createTag($removedTagName));
        $this->userTagUsageService->recordTagAdded($userId, $removedTagName);
        $this->userTagUsageService->recordTagRemoved($userId, $removedTagName);

        $recentTagNames = array_column(
            $this->userTagUsageService->getQuickTags($userId)['userRecent'],
            'name',
        );

        self::assertCount(10, $recentTagNames);
        self::assertNotContains($removedTagName, $recentTagNames);
        foreach ($recentTagNames as $recentTagName) {
            self::assertContains($recentTagName, $attachedTagNames);
        }
    }

    public function testRecentListIsOrderedByRecencyMayOverlapMostUsedAndExcludesRemovedTags(): void
    {
        $userId = $this->createUser('recency');
        $prefix = 'user-usage-recency-' . bin2hex(random_bytes(4)) . '-';
        $overlapTagName = $prefix . 'overlap';
        $middleTagName = $prefix . 'middle';
        $newestTagName = $prefix . 'newest';
        $removedTagName = $prefix . 'removed';
        foreach ([$overlapTagName, $middleTagName, $newestTagName, $removedTagName] as $tagName) {
            self::assertNotNull($this->tagService->createTag($tagName));
        }

        $this->insertUserTagUsage($userId, $overlapTagName, 5, '2026-10-22 12:00:00');
        $this->insertUserTagUsage($userId, $middleTagName, 2, '2026-10-22 12:05:00');
        $this->insertUserTagUsage($userId, $newestTagName, 1, '2026-10-22 12:10:00');
        $this->insertUserTagUsage($userId, $removedTagName, 0, '2026-10-22 13:00:00');

        $quickTags = $this->userTagUsageService->getQuickTags($userId);

        self::assertSame(
            [$overlapTagName, $middleTagName, $newestTagName],
            array_column($quickTags['userMostUsed'], 'name'),
        );
        self::assertSame(
            [$newestTagName, $middleTagName, $overlapTagName],
            array_column($quickTags['userRecent'], 'name'),
        );
        self::assertContains($overlapTagName, array_column($quickTags['userRecent'], 'name'));
    }

    public function testRemovingWithoutPriorUsageCreatesZeroRowAndTagmeIsNeverTracked(): void
    {
        $tagName = 'user-usage-removed-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);
        $userId = $this->createUser('removed');

        $this->userTagUsageService->recordTagRemoved($userId, $tagName);
        $usage = $this->userTagUsageService->findUsageForUserAndTag($userId, $tagName);
        self::assertNotNull($usage);
        self::assertSame(0, $usage->getUsageCount());
        self::assertNull($usage->getLastUsedAt());

        $this->userTagUsageService->recordTagAdded($userId, 'TAGME');
        $this->userTagUsageService->recordTagRemoved($userId, 'tagme');
        self::assertNull($this->userTagUsageService->findUsageForUserAndTag($userId, 'tagme'));
    }

    public function testQuickTagsExcludeTagmeEvenWhenAUsageRowExists(): void
    {
        $userId = $this->createUser('tagme');
        $tagName = 'user-usage-tagme-exclusion-' . bin2hex(random_bytes(4));
        $this->tagService->createTag($tagName);
        $tagmeId = $this->tagService->findOrCreateTagId('tagme');
        $tagId = $this->tagService->findOrCreateTagId($tagName);

        $this->userTagUsageService->saveAsNew(new UserTagUsageEntity(
            userId: $userId,
            tagId: $tagmeId,
            usageCount: 100,
            lastUsedAt: new DateTime(),
        ));
        $this->userTagUsageService->saveAsNew(new UserTagUsageEntity(
            userId: $userId,
            tagId: $tagId,
            usageCount: 1,
            lastUsedAt: new DateTime(),
        ));

        $quickTags = $this->userTagUsageService->getQuickTags($userId);

        self::assertNotContains('tagme', array_column($quickTags['userMostUsed'], 'name'));
        self::assertNotContains('tagme', array_column($quickTags['userRecent'], 'name'));
        self::assertContains($tagName, array_column($quickTags['userMostUsed'], 'name'));
        self::assertContains($tagName, array_column($quickTags['userRecent'], 'name'));
    }

    private function insertUserTagUsage(int $userId, string $tagName, int $usageCount, string $lastUsedAt): void
    {
        $this->userTagUsageService->saveAsNew(new UserTagUsageEntity(
            userId: $userId,
            tagId: IdTestUtils::requireId($this->tagService->findTagIdByName($tagName)),
            usageCount: $usageCount,
            lastUsedAt: new DateTime($lastUsedAt),
        ));
    }
}
