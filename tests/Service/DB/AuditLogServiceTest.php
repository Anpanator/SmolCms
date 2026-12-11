<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Persistence\AuditLogEntity;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\UserFixtureTrait;

class AuditLogServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private AuditLogService $auditLogService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private UserService $userService;

    public function testRecordAndGetEntriesMapPersistedLogData(): void
    {
        $user = $this->createUserFixture('audit-record-' . bin2hex(random_bytes(4)), 'Audit Record User');
        $context = 'image_id=17;tag=recorded';

        $this->auditLogService->record($user->getId(), AuditActionType::TAG_ADDED, $context);
        $result = $this->auditLogQueryService->getEntries(1, $user->getLoginName());

        self::assertSame(1, $result['total']);
        self::assertSame(1, $result['page']);
        self::assertSame(30, $result['perPage']);
        self::assertCount(1, $result['entries']);
        $entry = $result['entries'][0];
        self::assertGreaterThan(0, $entry['id']);
        self::assertSame(
            [
                'id' => $user->getId(),
                'loginName' => $user->getLoginName(),
                'displayName' => $user->getDisplayName(),
            ],
            $entry['user'],
        );
        self::assertSame(AuditActionType::TAG_ADDED->value, $entry['actionType']);
        self::assertSame($context, $entry['context']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $entry['time']);
    }

    public function testRecordTruncatesContextToTheColumnLimit(): void
    {
        $user = $this->createUserFixture('audit-truncate-' . bin2hex(random_bytes(4)), 'Audit Truncate User');
        $context = str_repeat('x', 300);

        $this->auditLogService->record($user->getId(), AuditActionType::TAG_ADDED, $context);

        $entries = $this->auditLogQueryService->getRecentEntriesForUser($user->getId(), 1);
        self::assertCount(1, $entries);
        self::assertSame(255, mb_strlen($entries[0]['context']));
        self::assertSame(str_repeat('x', 255), $entries[0]['context']);
    }

    public function testAnonymousEntriesAreListedWithANullUserAndMarker(): void
    {
        $this->auditLogService->record(
            null,
            AuditActionType::LOGIN_FAILED,
            'login_name=brute-force;client=203.0.113.7',
        );
        $this->auditLogService->record(
            null,
            AuditActionType::RATE_LIMITED,
            'endpoint=login;client=203.0.113.7;retry_after=60',
        );

        $result = $this->auditLogQueryService->getEntries(1, '');

        self::assertSame(2, $result['total']);
        self::assertCount(2, $result['entries']);
        self::assertSame(
            [AuditActionType::RATE_LIMITED->value, AuditActionType::LOGIN_FAILED->value],
            array_column($result['entries'], 'actionType'),
        );
        foreach ($result['entries'] as $entry) {
            self::assertNull($entry['user']);
            self::assertTrue($entry['anonymous']);
        }
        self::assertSame('endpoint=login;client=203.0.113.7;retry_after=60', $result['entries'][0]['context']);
        self::assertSame('login_name=brute-force;client=203.0.113.7', $result['entries'][1]['context']);
    }

    public function testAuthenticatedEntriesRemainLinkedWhenAnonymousEntriesShareThePage(): void
    {
        $user = $this->createUserFixture('audit-mixed-' . bin2hex(random_bytes(4)), 'Mixed Audit User');
        $this->auditLogService->record(null, AuditActionType::LOGIN_FAILED, 'login_name=unknown');
        $this->auditLogService->record($user->getId(), AuditActionType::LOGIN_SUCCEEDED, 'login_name=' . $user->getLoginName());

        $result = $this->auditLogQueryService->getEntries(1, $user->getLoginName());

        self::assertSame(1, $result['total']);
        self::assertCount(1, $result['entries']);
        self::assertFalse($result['entries'][0]['anonymous']);
        self::assertSame(
            [
                'id' => $user->getId(),
                'loginName' => $user->getLoginName(),
                'displayName' => $user->getDisplayName(),
            ],
            $result['entries'][0]['user'],
        );
    }

    public function testAnonymousEntriesParticipateInPaginationAndCounts(): void
    {
        for ($index = 0; $index < 31; $index++) {
            $this->auditLogService->record(null, AuditActionType::LOGIN_FAILED, 'anonymous-page-' . $index);
        }

        $firstPage = $this->auditLogQueryService->getEntries(1, '');
        $secondPage = $this->auditLogQueryService->getEntries(2, '');

        self::assertSame(31, $firstPage['total']);
        self::assertSame(31, $secondPage['total']);
        self::assertCount(30, $firstPage['entries']);
        self::assertCount(1, $secondPage['entries']);
        self::assertSame('anonymous-page-30', $firstPage['entries'][0]['context']);
        self::assertSame('anonymous-page-0', $secondPage['entries'][0]['context']);
        foreach ([...$firstPage['entries'], ...$secondPage['entries']] as $entry) {
            self::assertTrue($entry['anonymous']);
            self::assertNull($entry['user']);
        }
    }

    public function testGetRecentEntriesForUserReturnsNewestEntriesFirstAndHonorsLimit(): void
    {
        $user = $this->createUserFixture('audit-recent-' . bin2hex(random_bytes(4)), 'Audit Recent User');
        $actionTypes = [
            AuditActionType::TAG_ADDED,
            AuditActionType::TAG_REMOVED,
            AuditActionType::TAG_DELETED,
            AuditActionType::TAG_ADDED,
            AuditActionType::TAG_REMOVED,
        ];
        foreach ($actionTypes as $index => $actionType) {
            $this->auditLogService->saveAsNew(new AuditLogEntity(
                id: null,
                userId: $user->getId(),
                actionType: $actionType,
                context: 'recent-' . $index,
                created: new DateTime('2026-10-' . (25 - $index) . ' 12:00:00'),
            ));
        }

        $entries = $this->auditLogQueryService->getRecentEntriesForUser($user->getId(), 3);

        self::assertSame(['recent-0', 'recent-1', 'recent-2'], array_column($entries, 'context'));
        self::assertSame([
            AuditActionType::TAG_ADDED->value,
            AuditActionType::TAG_REMOVED->value,
            AuditActionType::TAG_DELETED->value,
        ], array_column($entries, 'actionType'));
        self::assertSame(
            ['2026-10-25 12:00:00', '2026-10-24 12:00:00', '2026-10-23 12:00:00'],
            array_column($entries, 'time'),
        );
        foreach ($entries as $entry) {
            self::assertSame(['id', 'actionType', 'context', 'time'], array_keys($entry));
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $entry['time']);
        }
    }

    public function testGetRecentEntriesForUserReturnsEmptyWhenUserHasNoEntries(): void
    {
        $user = $this->createUserFixture('audit-recent-empty-' . bin2hex(random_bytes(4)), 'Audit Empty User');

        self::assertSame([], $this->auditLogQueryService->getRecentEntriesForUser($user->getId(), 15));
    }

    public static function invalidRecentEntryLimitProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
        ];
    }

    #[DataProvider('invalidRecentEntryLimitProvider')]
    public function testGetRecentEntriesForUserRejectsNonPositiveLimits(int $limit): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->auditLogQueryService->getRecentEntriesForUser(1, $limit);
    }

    public function testSearchEscapesLikeMetacharactersInLoginAndDisplayNames(): void
    {
        $marker = 'audit-search-' . bin2hex(random_bytes(4)) . '-';
        $cases = [
            'percent' => [$marker . '%tail', $marker . 'Xtail'],
            'underscore' => [$marker . '_tail', $marker . 'Xtail'],
            'backslash' => [$marker . '\\tail', $marker . 'tail'],
        ];
        $decoyUsers = [];

        foreach ($cases as $label => [$literalQuery, $wildcardDecoy]) {
            $matchingUser = $this->createUserFixture('audit-' . $literalQuery, 'Matching ' . $label);
            $this->auditLogService->record($matchingUser->getId(), AuditActionType::TAG_ADDED, 'matching');
            if (!isset($decoyUsers[$wildcardDecoy])) {
                $decoyUser = $this->createUserFixture('audit-' . $wildcardDecoy, 'Decoy ' . $label);
                $this->auditLogService->record($decoyUser->getId(), AuditActionType::TAG_REMOVED, 'decoy');
                $decoyUsers[$wildcardDecoy] = true;
            }

            $result = $this->auditLogQueryService->getEntries(1, $literalQuery);

            self::assertSame(1, $result['total'], "The $label search metacharacter must be literal.");
            self::assertSame([$matchingUser->getId()], self::entryUserIds($result['entries']));
        }
    }

    public function testNumericSearchMatchesUserIdsAndNamesWithLeadingZeroAndOverflowInputs(): void
    {
        $numericName = '74821963';
        $loginMatch = $this->createUserFixture('audit-login-' . $numericName, 'Login Numeric Match');
        $displayMatch = $this->createUserFixture('audit-display-numeric', 'Display Numeric ' . $numericName);
        $this->auditLogService->record($loginMatch->getId(), AuditActionType::TAG_ADDED, 'login match');
        $this->auditLogService->record($displayMatch->getId(), AuditActionType::TAG_REMOVED, 'display match');

        $nameResults = $this->auditLogQueryService->getEntries(1, $numericName);
        self::assertSame(2, $nameResults['total']);
        self::assertEqualsCanonicalizing(
            [$loginMatch->getId(), $displayMatch->getId()],
            self::entryUserIds($nameResults['entries']),
        );

        $idResults = $this->auditLogQueryService->getEntries(1, (string)$loginMatch->getId());
        self::assertContains($loginMatch->getId(), self::entryUserIds($idResults['entries']));
        $leadingZeroResults = $this->auditLogQueryService->getEntries(1, '000000' . $loginMatch->getId());
        self::assertSame([$loginMatch->getId()], self::entryUserIds($leadingZeroResults['entries']));

        $zeroName = $this->createUserFixture('audit-zero-000', 'Zero Numeric Search');
        $this->auditLogService->record($zeroName->getId(), AuditActionType::TAG_ADDED, 'zero name');
        $zeroResults = $this->auditLogQueryService->getEntries(1, '000');
        self::assertContains($zeroName->getId(), self::entryUserIds($zeroResults['entries']));

        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 5);
        $overflowUser = $this->createUserFixture('audit-overflow-' . $overflow, 'Overflow Numeric Search');
        $this->auditLogService->record($overflowUser->getId(), AuditActionType::TAG_ADDED, 'overflow name');
        $overflowResults = $this->auditLogQueryService->getEntries(1, $overflow);
        self::assertSame([$overflowUser->getId()], self::entryUserIds($overflowResults['entries']));
    }

    public function testEmptySearchAndPagination(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createUserFixture('audit-page-' . $suffix, 'Audit Page ' . $suffix);
        for ($index = 0; $index < 35; $index++) {
            $this->auditLogService->record(
                $user->getId(),
                $index % 2 === 0 ? AuditActionType::TAG_ADDED : AuditActionType::TAG_REMOVED,
                'page-' . $index,
            );
        }

        $firstPage = $this->auditLogQueryService->getEntries(1, $suffix);
        $secondPage = $this->auditLogQueryService->getEntries(2, $suffix);

        self::assertSame(35, $firstPage['total']);
        self::assertSame(30, $firstPage['perPage']);
        self::assertCount(30, $firstPage['entries']);
        self::assertSame(2, $secondPage['page']);
        self::assertCount(5, $secondPage['entries']);
        self::assertGreaterThan(
            $secondPage['entries'][0]['id'],
            $firstPage['entries'][array_key_last($firstPage['entries'])]['id'],
        );

        $unfiltered = $this->auditLogQueryService->getEntries(1, '');
        self::assertSame(35, $unfiltered['total']);
    }

    /** @param list<array{user: array{id: int}}> $entries @return list<int> */
    private static function entryUserIds(array $entries): array
    {
        return array_map(static fn(array $entry): int => $entry['user']['id'], $entries);
    }
}
