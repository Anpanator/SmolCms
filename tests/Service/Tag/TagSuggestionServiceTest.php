<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Tag;

use PDO;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\TagApprovalService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\TagSuggestionService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class TagSuggestionServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private TagSuggestionService $tagSuggestionService;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private TagApprovalService $tagApprovalService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    public function testCreateSuggestionsNormalizesDuplicatesAndMapsQueueEntries(): void
    {
        $user = $this->createUserFixture('suggestion-queue-' . bin2hex(random_bytes(4)), 'Suggestion Author');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $tagName = 'queue-' . bin2hex(random_bytes(4));

        self::assertSame(
            [$tagName],
            $this->tagSuggestionService->createSuggestions($image->getId(), $user->getId(), [
                '  ' . $tagName . '  ',
                mb_strtoupper($tagName, 'UTF-8'),
            ]),
        );

        $queue = $this->tagSuggestionService->getQueue();
        $matchingQueueEntries = $queue
            |> array_filter(?, static fn(array $entry): bool => $entry['imageId'] === $image->getId())
            |> array_values(...);
        self::assertCount(1, $matchingQueueEntries);
        self::assertSame($tagName, $matchingQueueEntries[0]['tagName']);
        self::assertSame($image->getId(), $matchingQueueEntries[0]['imageId']);
        self::assertTrue($matchingQueueEntries[0]['imageExists']);
        self::assertSame(
            ['id' => $user->getId(), 'displayName' => 'Suggestion Author'],
            $matchingQueueEntries[0]['suggestedBy'],
        );
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $matchingQueueEntries[0]['created']);
    }

    public function testCreateSuggestionsRejectsMissingImageAndUserInsideTransaction(): void
    {
        self::assertSame(1, (int)$this->pdo->query('PRAGMA foreign_keys')->fetchColumn());
        $user = $this->createUserFixture('suggestion-missing-parent-' . bin2hex(random_bytes(4)), 'Missing Parent');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $tagName = 'missing-parent-' . bin2hex(random_bytes(4));

        try {
            $this->tagSuggestionService->createSuggestions(999999, $user->getId(), [$tagName]);
            self::fail('Suggestions for a missing image must be rejected.');
        } catch (PersistenceException $exception) {
            self::assertStringContainsString('missing image: 999999', $exception->getMessage());
        }

        try {
            $this->tagSuggestionService->createSuggestions($image->getId(), 999999, [$tagName]);
            self::fail('Suggestions for a missing user must be rejected.');
        } catch (PersistenceException $exception) {
            self::assertStringContainsString('missing user: 999999', $exception->getMessage());
        }

        self::assertNotContains($tagName, array_column($this->tagSuggestionService->getQueue(), 'tagName'));
    }

    public function testQueueAndModerationHandleSuggestionsWhoseImageIsMissing(): void
    {
        $user = $this->createUserFixture('suggestion-missing-image-' . bin2hex(random_bytes(4)), 'Missing Image Author');
        $existingImage = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $missingImage = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $existingName = 'existing-image-' . bin2hex(random_bytes(4));
        $missingName = 'missing-image-' . bin2hex(random_bytes(4));
        $this->tagSuggestionService->createSuggestions($existingImage->getId(), $user->getId(), [$existingName]);
        $this->tagSuggestionService->createSuggestions($missingImage->getId(), $user->getId(), [$missingName]);

        // Simulate an orphaned row left by a legacy database or a foreign-key-disabled import.
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            $this->imageEntityService->deleteById($missingImage->getId());
        } finally {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }

        $queue = $this->tagSuggestionService->getQueue();
        $entries = $queue
            |> array_filter(?, static fn(array $entry): bool => in_array($entry['tagName'], [$existingName, $missingName], true))
            |> array_values(...);
        self::assertCount(2, $entries);
        $entriesByName = array_column($entries, null, 'tagName');
        self::assertTrue($entriesByName[$existingName]['imageExists']);
        self::assertFalse($entriesByName[$missingName]['imageExists']);

        $missingSuggestionId = $this->findSuggestionId($missingName);
        self::assertFalse($this->tagSuggestionService->approve($missingSuggestionId));
        self::assertNull($this->tagService->getUsageCount($missingName));
        self::assertSame(0, $this->tagApprovalService->countForUser($user->getId()));
        self::assertContains($missingName, array_column($this->tagSuggestionService->getQueue(), 'tagName'));

        self::assertTrue($this->tagSuggestionService->reject($missingSuggestionId));
        self::assertNotContains($missingName, array_column($this->tagSuggestionService->getQueue(), 'tagName'));
        self::assertContains($existingName, array_column($this->tagSuggestionService->getQueue(), 'tagName'));
    }

    public function testCreateSuggestionsPropagatesNonUniqueDatabaseFailures(): void
    {
        $user = $this->createUserFixture('suggestion-fk-' . bin2hex(random_bytes(4)), 'FK Author');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $tagName = 'fk-failure-' . bin2hex(random_bytes(4));
        $triggerName = 'fail_tag_suggestion_' . bin2hex(random_bytes(4));
        $this->pdo->exec(
            "CREATE TRIGGER $triggerName BEFORE INSERT ON tag_suggestion "
            . "WHEN NEW.tag_name = '$tagName' "
            . "BEGIN SELECT RAISE(ABORT, 'FOREIGN KEY constraint failed'); END",
        );

        try {
            $this->tagSuggestionService->createSuggestions($image->getId(), $user->getId(), [$tagName]);
            self::fail('A non-unique constraint failure must propagate.');
        } catch (PersistenceException $exception) {
            self::assertStringContainsString('Failed to save new entity', $exception->getMessage());
        } finally {
            $this->pdo->exec("DROP TRIGGER IF EXISTS $triggerName");
        }

        self::assertNotContains($tagName, array_column($this->tagSuggestionService->getQueue(), 'tagName'));
    }

    public function testApproveRollsBackTagAttachmentAndSuggestionWhenApprovalInsertFails(): void
    {
        $user = $this->createUserFixture('suggestion-rollback-' . bin2hex(random_bytes(4)), 'Rollback Author');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $tagName = 'rollback-' . bin2hex(random_bytes(4));
        $this->tagSuggestionService->createSuggestions($image->getId(), $user->getId(), [$tagName]);
        $suggestionId = $this->findSuggestionId($tagName);
        $triggerName = 'fail_tag_approval_' . bin2hex(random_bytes(4));
        $this->pdo->exec(
            "CREATE TRIGGER $triggerName BEFORE INSERT ON tag_approval "
            . "BEGIN SELECT RAISE(ABORT, 'forced approval insert failure'); END",
        );

        try {
            try {
                $this->tagSuggestionService->approve($suggestionId);
                self::fail('The approval insert failure should abort the approval transaction.');
            } catch (PersistenceException $exception) {
                self::assertStringContainsString('Failed to save new entity', $exception->getMessage());
            }

            self::assertNull($this->tagService->getUsageCount($tagName));
            self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));
            self::assertContains($tagName, array_column($this->tagSuggestionService->getQueue(), 'tagName'));
            self::assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM tag_approval')->fetchColumn());
        } finally {
            $this->pdo->exec("DROP TRIGGER IF EXISTS $triggerName");
        }
    }

    public function testCreateSuggestionsSkipsDuplicateConstraintRaceAndContinues(): void
    {
        $user = $this->createUserFixture('suggestion-race-' . bin2hex(random_bytes(4)), 'Race Author');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $racedName = 'race-' . bin2hex(random_bytes(4));
        $storedName = 'stored-' . bin2hex(random_bytes(4));
        $triggerName = 'race_tag_suggestion_' . bin2hex(random_bytes(4));
        $this->pdo->exec(
            "CREATE TRIGGER $triggerName BEFORE INSERT ON tag_suggestion "
            . "WHEN NEW.tag_name = '$racedName' "
            . "BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: tag_suggestion.image_id, tag_suggestion.tag_name'); END",
        );

        try {
            self::assertSame(
                [$storedName],
                $this->tagSuggestionService->createSuggestions(
                    $image->getId(),
                    $user->getId(),
                    [$racedName, $storedName],
                ),
            );
            $queuedNames = array_column($this->tagSuggestionService->getQueue(), 'tagName');
            self::assertContains($storedName, $queuedNames);
            self::assertNotContains($racedName, $queuedNames);
            self::assertNull($this->tagService->getUsageCount($racedName));
        } finally {
            $this->pdo->exec("DROP TRIGGER IF EXISTS $triggerName");
        }
    }

    public function testRejectRemovesOnlyTheSuggestionAndIsFalseForUnknownIds(): void
    {
        $user = $this->createUserFixture('suggestion-reject-' . bin2hex(random_bytes(4)), 'Reject Author');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $user->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $tagName = 'reject-' . bin2hex(random_bytes(4));
        $this->tagSuggestionService->createSuggestions($image->getId(), $user->getId(), [$tagName]);
        $suggestionId = $this->findSuggestionId($tagName);

        self::assertTrue($this->tagSuggestionService->reject($suggestionId));
        self::assertFalse($this->tagSuggestionService->reject($suggestionId));
        self::assertNotContains($tagName, array_column($this->tagSuggestionService->getQueue(), 'tagName'));
        self::assertNull($this->tagService->getUsageCount($tagName));
        self::assertSame([], $this->tagAssociationService->getTagsForImage($image->getId()));
    }

    public function testApproveRecordsExactlyOneAuditEntryForTheModerator(): void
    {
        $suggester = $this->createUserFixture('suggestion-approve-audit-' . bin2hex(random_bytes(4)), 'Approve Suggester');
        $moderator = $this->createUserFixture(
            'suggestion-approve-mod-' . bin2hex(random_bytes(4)),
            'Approve Moderator',
            AccessLevel::MOD,
        );
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $suggester->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $tagName = 'approve-audit-' . bin2hex(random_bytes(4));
        $this->tagSuggestionService->createSuggestions($image->getId(), $suggester->getId(), [$tagName]);
        $suggestionId = $this->findSuggestionId($tagName);

        self::assertTrue($this->tagSuggestionService->approve($suggestionId, $moderator->getId()));
        self::assertFalse($this->tagSuggestionService->approve($suggestionId, $moderator->getId()));

        $entries = $this->auditEntriesFor($moderator->getId(), AuditActionType::TAG_SUGGESTION_APPROVED);
        self::assertCount(1, $entries);
        self::assertSame(
            sprintf('suggestion_id=%d;image_id=%d;tag=%s', $suggestionId, $image->getId(), $tagName),
            $entries[0]['context'],
        );
    }

    public function testRejectRecordsExactlyOneAuditEntryForTheModerator(): void
    {
        $suggester = $this->createUserFixture('suggestion-reject-audit-' . bin2hex(random_bytes(4)), 'Reject Suggester');
        $moderator = $this->createUserFixture(
            'suggestion-reject-mod-' . bin2hex(random_bytes(4)),
            'Reject Moderator',
            AccessLevel::MOD,
        );
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $suggester->getId(),
            status: ImageStatus::PENDING_REVIEW,
        );
        $tagName = 'reject-audit-' . bin2hex(random_bytes(4));
        $this->tagSuggestionService->createSuggestions($image->getId(), $suggester->getId(), [$tagName]);
        $suggestionId = $this->findSuggestionId($tagName);

        self::assertTrue($this->tagSuggestionService->reject($suggestionId, $moderator->getId()));
        self::assertFalse($this->tagSuggestionService->reject($suggestionId, $moderator->getId()));

        $entries = $this->auditEntriesFor($moderator->getId(), AuditActionType::TAG_SUGGESTION_REJECTED);
        self::assertCount(1, $entries);
        self::assertSame(
            sprintf('suggestion_id=%d;image_id=%d;tag=%s', $suggestionId, $image->getId(), $tagName),
            $entries[0]['context'],
        );
    }

    private function auditEntriesFor(int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($userId, 50)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === $actionType->value)
            |> array_values(...);
    }

    private function findSuggestionId(string $tagName): int
    {
        foreach ($this->tagSuggestionService->getQueue() as $suggestion) {
            if ($suggestion['tagName'] === $tagName) {
                return $suggestion['id'];
            }
        }
        self::fail("Missing suggestion for tag '$tagName'.");
    }
}
