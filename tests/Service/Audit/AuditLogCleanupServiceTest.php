<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Audit;

use DateTime;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Persistence\AuditLogEntity;
use SmolCms\Data\Persistence\GlobalSettingEntity;
use SmolCms\Service\Audit\AuditLogCleanupService;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\TestServices\ControllableClock;
use Throwable;

class AuditLogCleanupServiceTest extends FunctionalTestCase
{
    #[Autowire]
    private AuditLogCleanupService $cleanupService;

    #[Autowire]
    private AuditLogService $auditLogService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private GlobalSettingsService $globalSettingsService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private Clock $clock;

    private ControllableClock $controllableClock;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: Clock::class,
                class: ControllableClock::class,
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertInstanceOf(ControllableClock::class, $this->clock);
        $this->controllableClock = $this->clock;
    }

    public function testDeletesOnlyEntriesStrictlyOlderThanTheDefaultRetentionCutoff(): void
    {
        $this->controllableClock->setNow(new DateTime('2026-12-24 12:00:00'));
        $this->seedEntry('2026-09-24 11:59:59', 'older');
        $this->seedEntry('2026-09-24 12:00:00', 'equal-to-cutoff');
        $this->seedEntry('2026-09-24 12:00:01', 'newer');
        $this->seedEntry('2026-12-24 11:59:59', 'recent');

        $result = $this->cleanupService->cleanup();

        self::assertSame(
            [
                'deleted' => 1,
                'retentionMonths' => 3,
                'cutoff' => '2026-09-24 12:00:00',
            ],
            $result,
        );
        self::assertEqualsCanonicalizing(
            ['equal-to-cutoff', 'newer', 'recent'],
            $this->entryContexts(),
        );

        $secondRun = $this->cleanupService->cleanup();
        self::assertSame(0, $secondRun['deleted']);
        self::assertSame('2026-09-24 12:00:00', $secondRun['cutoff']);
        self::assertEqualsCanonicalizing(
            ['equal-to-cutoff', 'newer', 'recent'],
            $this->entryContexts(),
            'Cleanup must be idempotent and must not write a new audit entry.',
        );
    }

    public function testDatabaseRetentionOverrideReplacesTheConfiguredDefault(): void
    {
        $this->controllableClock->setNow(new DateTime('2026-12-24 12:00:00'));
        $this->globalSettingsService->saveAsNew(new GlobalSettingEntity(
            id: null,
            settingKey: 'audit_log_retention_months',
            settingValue: '6',
        ));
        $this->seedEntry('2026-06-24 11:59:59', 'older-than-six-months');
        $this->seedEntry('2026-06-24 12:00:00', 'six-month-cutoff');
        $this->seedEntry('2026-09-24 11:59:59', 'older-than-default-but-kept-by-override');
        $this->seedEntry('2026-12-24 11:59:59', 'recent');

        $result = $this->cleanupService->cleanup();

        self::assertSame(
            [
                'deleted' => 1,
                'retentionMonths' => 6,
                'cutoff' => '2026-06-24 12:00:00',
            ],
            $result,
        );
        self::assertEqualsCanonicalizing(
            [
                'six-month-cutoff',
                'older-than-default-but-kept-by-override',
                'recent',
            ],
            $this->entryContexts(),
        );
    }

    public function testFailedBatchKeepsItsRowsAndARetryFinishesTheRemainingCleanup(): void
    {
        $this->controllableClock->setNow(new DateTime('2026-12-24 12:00:00'));
        for ($index = 0; $index < 5; $index++) {
            $this->seedEntry('2026-01-01 00:00:00', 'old-' . $index);
        }
        $this->seedEntry('2026-12-24 11:59:59', 'new-entry');

        $this->pdo->exec(
            'CREATE TRIGGER fail_audit_cleanup BEFORE DELETE ON audit_log '
            . "WHEN OLD.context = 'old-2' "
            . "BEGIN SELECT RAISE(ABORT, 'cleanup failure'); END"
        );
        try {
            try {
                $this->cleanupService->cleanup(2);
                self::fail('Expected cleanup to fail on the injected delete error.');
            } catch (Throwable $thrown) {
                self::assertStringContainsString('cleanup failure', $thrown->getMessage());
            }

            self::assertEqualsCanonicalizing(
                ['old-2', 'old-3', 'old-4', 'new-entry'],
                $this->entryContexts(),
                'The first batch must commit while the failing batch rolls back.',
            );
        } finally {
            $this->pdo->exec('DROP TRIGGER fail_audit_cleanup');
        }

        $retry = $this->cleanupService->cleanup(2);

        self::assertSame(3, $retry['deleted']);
        self::assertSame(['new-entry'], $this->entryContexts());
    }

    public static function monthEndCutoffProvider(): array
    {
        return [
            'three months from May 31' => [
                '2026-05-31 12:00:00',
                3,
                '2026-02-28 12:00:00',
            ],
            'one month from March 31' => [
                '2026-03-31 12:00:00',
                1,
                '2026-02-28 12:00:00',
            ],
            'one month from leap-year March 31' => [
                '2024-03-31 12:00:00',
                1,
                '2024-02-29 12:00:00',
            ],
            'one month from May 31' => [
                '2026-05-31 12:00:00',
                1,
                '2026-04-30 12:00:00',
            ],
        ];
    }

    #[DataProvider('monthEndCutoffProvider')]
    public function testMonthEndCutoffClampsToLastDayOfTargetMonth(
        string $now,
        int $retentionMonths,
        string $expectedCutoff,
    ): void {
        $this->controllableClock->setNow(new DateTime($now));
        if ($retentionMonths !== AUDIT_LOG_RETENTION_MONTHS) {
            $this->globalSettingsService->saveAsNew(new GlobalSettingEntity(
                id: null,
                settingKey: 'audit_log_retention_months',
                settingValue: (string)$retentionMonths,
            ));
        }
        $cutoff = new DateTime($expectedCutoff);
        $older = clone $cutoff;
        $older->setTimestamp($cutoff->getTimestamp() - 1);
        $newer = clone $cutoff;
        $newer->setTimestamp($cutoff->getTimestamp() + 1);
        $this->seedEntry($older->format('Y-m-d H:i:s'), 'older-than-cutoff');
        $this->seedEntry($expectedCutoff, 'at-cutoff');
        $this->seedEntry($newer->format('Y-m-d H:i:s'), 'newer-than-cutoff');

        $result = $this->cleanupService->cleanup();

        self::assertSame(
            [
                'deleted' => 1,
                'retentionMonths' => $retentionMonths,
                'cutoff' => $expectedCutoff,
            ],
            $result,
        );
        self::assertEqualsCanonicalizing(
            ['at-cutoff', 'newer-than-cutoff'],
            $this->entryContexts(),
        );
    }

    public static function invalidRetentionOverrideProvider(): array
    {
        return [
            'non-numeric' => ['not-a-number'],
            'zero' => ['0'],
            'negative' => ['-2'],
            'too large' => ['121'],
        ];
    }

    #[DataProvider('invalidRetentionOverrideProvider')]
    public function testInvalidRetentionAbortsWithoutDeleting(string $storedValue): void
    {
        $this->controllableClock->setNow(new DateTime('2026-12-24 12:00:00'));
        $this->seedEntry('2020-01-01 00:00:00', 'must-remain');
        $this->globalSettingsService->saveAsNew(new GlobalSettingEntity(
            id: null,
            settingKey: 'audit_log_retention_months',
            settingValue: $storedValue,
        ));

        try {
            $this->cleanupService->cleanup();
            self::fail('Expected invalid retention to abort cleanup.');
        } catch (InvalidArgumentException) {
        }

        self::assertSame(['must-remain'], $this->entryContexts());
    }

    public function testNonPositiveBatchSizeIsRejectedWithoutDeleting(): void
    {
        $this->controllableClock->setNow(new DateTime('2026-12-24 12:00:00'));
        $this->seedEntry('2020-01-01 00:00:00', 'must-remain');

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->cleanupService->cleanup(0);
        } finally {
            self::assertSame(['must-remain'], $this->entryContexts());
        }
    }

    private function seedEntry(string $created, string $context): int
    {
        $entity = new AuditLogEntity(
            id: null,
            userId: null,
            actionType: AuditActionType::LOGIN_FAILED,
            context: $context,
            created: new DateTime($created),
        );
        $this->auditLogService->saveAsNew($entity);

        return IdTestUtils::requireId($entity->getId());
    }

    /** @return list<string> */
    private function entryContexts(): array
    {
        $entries = $this->auditLogQueryService->getEntries(1, '')['entries'];

        return array_column($entries, 'context');
    }
}
