<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Data\Persistence\ExpenseCalculationEntity;
use SmolCms\Data\Persistence\ExpenseTransactionEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\DB\ExpenseTransactionEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class ExpenseCalculatorEntityServicesTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private ExpenseCalculationEntityService $calculationService;

    #[Autowire]
    private ExpenseTransactionEntityService $transactionService;

    #[Autowire]
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    public function testCalculationRoundTripUpdateAndDelete(): void
    {
        $user = $this->createExpenseUser('owner');
        $calculation = $this->createCalculation($user->getId(), 'Household budget', '2026-01-10 09:30:00');
        $calculationId = IdTestUtils::requireId($calculation->getId());

        $loaded = $this->calculationService->findOneById($calculationId);
        self::assertNotNull($loaded);
        self::assertSame($calculationId, $loaded->getId());
        self::assertSame($user->getId(), $loaded->getOwnerId());
        self::assertSame('Household budget', $loaded->getTitle());
        self::assertSame(ExpenseCurrency::EUR, $loaded->getCurrency());
        self::assertSame('2026-01-10 09:30:00', $loaded->getCreated()->format(DateTimeFormat::SQL));

        $loaded->setTitle('Updated budget');
        $this->calculationService->update($loaded);

        $reloaded = $this->calculationService->findOneById($calculationId);
        self::assertNotNull($reloaded);
        self::assertSame('Updated budget', $reloaded->getTitle());
        self::assertNull($this->calculationService->findOneById($calculationId + 1000));

        self::assertTrue($this->calculationService->deleteById($calculationId));
        self::assertFalse($this->calculationService->deleteById($calculationId));
        self::assertNull($this->calculationService->findOneById($calculationId));
    }

    public function testFindByOwnerIdReturnsOnlyOwnedCalculationsInIdOrder(): void
    {
        $firstOwner = $this->createExpenseUser('first-owner');
        $secondOwner = $this->createExpenseUser('second-owner');

        $first = $this->createCalculation($firstOwner->getId(), 'First');
        $other = $this->createCalculation($secondOwner->getId(), 'Other owner');
        $second = $this->createCalculation($firstOwner->getId(), 'Second');

        $owned = $this->calculationService->findByOwnerId($firstOwner->getId());
        self::assertSame(
            [$first->getId(), $second->getId()],
            array_map(static fn(ExpenseCalculationEntity $entity): ?int => $entity->getId(), $owned),
        );
        self::assertSame(
            ['First', 'Second'],
            array_map(static fn(ExpenseCalculationEntity $entity): string => $entity->getTitle(), $owned),
        );
        self::assertSame(
            [$other->getId()],
            array_map(
                static fn(ExpenseCalculationEntity $entity): ?int => $entity->getId(),
                $this->calculationService->findByOwnerId($secondOwner->getId()),
            ),
        );
        self::assertSame([], $this->calculationService->findByOwnerId(999_999));
    }

    public function testFindOneByIdAndOwnerIdReturnsOnlyOwnedCalculation(): void
    {
        $owner = $this->createExpenseUser('scoped-owner');
        $other = $this->createExpenseUser('scoped-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $calculation = $this->createCalculation($ownerId, 'Owned calculation');
        $otherCalculation = $this->createCalculation($otherId, 'Foreign calculation');
        $calculationId = IdTestUtils::requireId($calculation->getId());
        $otherCalculationId = IdTestUtils::requireId($otherCalculation->getId());

        $loaded = $this->calculationService->findOneByIdAndOwnerId($calculationId, $ownerId);
        self::assertNotNull($loaded);
        self::assertSame($calculationId, $loaded->getId());
        self::assertSame($ownerId, $loaded->getOwnerId());
        self::assertSame('Owned calculation', $loaded->getTitle());

        $otherLoaded = $this->calculationService->findOneByIdAndOwnerId($otherCalculationId, $otherId);
        self::assertNotNull($otherLoaded);
        self::assertSame($otherCalculationId, $otherLoaded->getId());

        self::assertNull($this->calculationService->findOneByIdAndOwnerId($calculationId, $otherId));
        self::assertNull($this->calculationService->findOneByIdAndOwnerId($otherCalculationId, $ownerId));
        self::assertNull($this->calculationService->findOneByIdAndOwnerId(999_999, $ownerId));
        self::assertNull($this->calculationService->findOneByIdAndOwnerId($calculationId, 999_999));
        self::assertNotNull($this->calculationService->findOneById($calculationId));
    }

    public function testTransactionRoundTripUpdateLookupOrderAndDelete(): void
    {
        $user = $this->createExpenseUser('transactions');
        $calculation = $this->createCalculation($user->getId(), 'Transactions');
        $calculationId = IdTestUtils::requireId($calculation->getId());
        $otherCalculation = $this->createCalculation($user->getId(), 'Other calculation');
        $otherCalculationId = IdTestUtils::requireId($otherCalculation->getId());

        $earlyIncome = $this->makeTransaction(
            $calculationId,
            type: ExpenseTransactionType::INCOME,
            amountCents: 250_000,
            interval: ExpenseRecurrenceInterval::WEEKLY,
            frequency: 2,
            dayOfWeek: 1,
            startDate: '2026-01-15',
            endDate: '2026-12-31',
            created: '2026-01-01 08:00:00',
            updated: '2026-01-01 08:00:00',
        );
        $this->transactionService->saveAsNew($earlyIncome);

        $tieFirst = $this->makeTransaction(
            $calculationId,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            frequency: 3,
            dayOfMonth: 31,
            startDate: '2026-01-15',
            endDate: '2026-06-30',
        );
        $this->transactionService->saveAsNew($tieFirst);

        $lateAnnually = $this->makeTransaction(
            $calculationId,
            interval: ExpenseRecurrenceInterval::ANNUALLY,
            frequency: 1,
            dayOfMonth: 25,
            month: 12,
            startDate: '2026-03-01',
            endDate: '2027-12-31',
        );
        $this->transactionService->saveAsNew($lateAnnually);

        $other = $this->makeTransaction(
            $otherCalculationId,
            startDate: '2025-01-01',
            endDate: '2025-12-31',
        );
        $this->transactionService->saveAsNew($other);

        $earlyId = IdTestUtils::requireId($earlyIncome->getId());
        $loaded = $this->transactionService->findOneById($earlyId);
        self::assertNotNull($loaded);
        self::assertSame($earlyId, $loaded->getId());
        self::assertSame($calculationId, $loaded->getCalculationId());
        self::assertSame(ExpenseTransactionType::INCOME, $loaded->getType());
        self::assertSame(250_000, $loaded->getAmountCents());
        self::assertSame(ExpenseRecurrenceInterval::WEEKLY, $loaded->getInterval());
        self::assertSame(2, $loaded->getFrequency());
        self::assertSame(1, $loaded->getDayOfWeek());
        self::assertNull($loaded->getDayOfMonth());
        self::assertNull($loaded->getMonth());
        self::assertSame('2026-01-15', $loaded->getStartDate());
        self::assertSame('2026-12-31', $loaded->getEndDate());
        self::assertSame('2026-01-01 08:00:00', $loaded->getCreated()->format(DateTimeFormat::SQL));
        self::assertSame('2026-01-01 08:00:00', $loaded->getUpdated()->format(DateTimeFormat::SQL));

        $loaded->setAmountCents(300_000);
        $loaded->setDayOfWeek(7);
        $loaded->setUpdated(new DateTime('2026-02-01 12:00:00'));
        $this->transactionService->update($loaded);

        $updated = $this->transactionService->findOneById($earlyId);
        self::assertNotNull($updated);
        self::assertSame(300_000, $updated->getAmountCents());
        self::assertSame(7, $updated->getDayOfWeek());
        self::assertSame('2026-02-01 12:00:00', $updated->getUpdated()->format(DateTimeFormat::SQL));

        self::assertSame(
            [$earlyIncome->getId(), $tieFirst->getId(), $lateAnnually->getId()],
            array_map(
                static fn(ExpenseTransactionEntity $entity): ?int => $entity->getId(),
                $this->transactionService->findByCalculationId($calculationId),
            ),
        );
        self::assertSame(
            [$other->getId()],
            array_map(
                static fn(ExpenseTransactionEntity $entity): ?int => $entity->getId(),
                $this->transactionService->findByCalculationId($otherCalculationId),
            ),
        );
        self::assertSame([], $this->transactionService->findByCalculationId(999_999));

        $otherId = IdTestUtils::requireId($other->getId());
        self::assertTrue($this->transactionService->deleteById($otherId));
        self::assertFalse($this->transactionService->deleteById($otherId));
        self::assertNull($this->transactionService->findOneById($otherId));
        self::assertSame([], $this->transactionService->findByCalculationId($otherCalculationId));
    }

    public function testValidRecurrenceShapesPersistAndHydrate(): void
    {
        $user = $this->createExpenseUser('shapes');
        $calculationId = IdTestUtils::requireId($this->createCalculation($user->getId(), 'Shapes')->getId());

        $shapes = [
            [
                'type' => ExpenseTransactionType::EXPENSE,
                'interval' => ExpenseRecurrenceInterval::ONCE,
                'frequency' => 1,
                'dayOfWeek' => null,
                'dayOfMonth' => null,
                'month' => null,
                'startDate' => '2026-05-05',
                'endDate' => '2026-05-05',
            ],
            [
                'type' => ExpenseTransactionType::INCOME,
                'interval' => ExpenseRecurrenceInterval::WEEKLY,
                'frequency' => 2,
                'dayOfWeek' => 1,
                'dayOfMonth' => null,
                'month' => null,
                'startDate' => '2026-01-01',
                'endDate' => '2026-12-31',
            ],
            [
                'type' => ExpenseTransactionType::EXPENSE,
                'interval' => ExpenseRecurrenceInterval::MONTHLY,
                'frequency' => 3,
                'dayOfWeek' => null,
                'dayOfMonth' => 31,
                'month' => null,
                'startDate' => '2026-01-31',
                'endDate' => '2026-12-31',
            ],
            [
                'type' => ExpenseTransactionType::EXPENSE,
                'interval' => ExpenseRecurrenceInterval::ANNUALLY,
                'frequency' => 4,
                'dayOfWeek' => null,
                'dayOfMonth' => 29,
                'month' => 2,
                'startDate' => '2026-02-28',
                'endDate' => '2030-02-28',
            ],
        ];

        foreach ($shapes as $shape) {
            $transaction = $this->makeTransaction($calculationId, ...$shape);
            $this->transactionService->saveAsNew($transaction);

            $reloaded = $this->transactionService->findOneById(IdTestUtils::requireId($transaction->getId()));
            self::assertNotNull($reloaded);
            self::assertSame($shape['type'], $reloaded->getType());
            self::assertSame($shape['interval'], $reloaded->getInterval());
            self::assertSame($shape['frequency'], $reloaded->getFrequency());
            self::assertSame($shape['dayOfWeek'], $reloaded->getDayOfWeek());
            self::assertSame($shape['dayOfMonth'], $reloaded->getDayOfMonth());
            self::assertSame($shape['month'], $reloaded->getMonth());
            self::assertSame($shape['startDate'], $reloaded->getStartDate());
            self::assertSame($shape['endDate'], $reloaded->getEndDate());
        }
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('invalidTransactionProvider')]
    public function testInvalidTransactionConstraintsAreRejectedThroughEntityService(array $overrides): void
    {
        $user = $this->createExpenseUser('invalid');
        $calculationId = IdTestUtils::requireId($this->createCalculation($user->getId(), 'Invalid')->getId());

        try {
            $this->transactionService->saveAsNew($this->makeTransaction($calculationId, ...$overrides));
            self::fail('Expected the transaction schema CHECK constraint to reject the entity.');
        } catch (PersistenceException $exception) {
            $previous = $exception->getPrevious();
            self::assertInstanceOf(PDOException::class, $previous);
            self::assertStringContainsString('CHECK constraint failed', $previous->getMessage());
        }
        self::assertSame([], $this->transactionService->findByCalculationId($calculationId));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidTransactionProvider(): array
    {
        return [
            'zero amount' => [['amountCents' => 0]],
            'negative amount' => [['amountCents' => -1]],
            'zero frequency' => [['frequency' => 0]],
            'once with frequency two' => [['frequency' => 2]],
            'once with day of week' => [['dayOfWeek' => 1]],
            'once with day of month' => [['dayOfMonth' => 1]],
            'once with month' => [['month' => 1]],
            'weekly missing day of week' => [['interval' => ExpenseRecurrenceInterval::WEEKLY, 'frequency' => 2]],
            'weekly day of week below range' => [['interval' => ExpenseRecurrenceInterval::WEEKLY, 'dayOfWeek' => 0]],
            'weekly day of week above range' => [['interval' => ExpenseRecurrenceInterval::WEEKLY, 'dayOfWeek' => 8]],
            'weekly with day of month' => [
                ['interval' => ExpenseRecurrenceInterval::WEEKLY, 'dayOfWeek' => 1, 'dayOfMonth' => 1],
            ],
            'weekly with month' => [
                ['interval' => ExpenseRecurrenceInterval::WEEKLY, 'dayOfWeek' => 1, 'month' => 1],
            ],
            'monthly missing day of month' => [['interval' => ExpenseRecurrenceInterval::MONTHLY]],
            'monthly with day of week' => [
                ['interval' => ExpenseRecurrenceInterval::MONTHLY, 'dayOfMonth' => 1, 'dayOfWeek' => 1],
            ],
            'monthly with month' => [
                ['interval' => ExpenseRecurrenceInterval::MONTHLY, 'dayOfMonth' => 1, 'month' => 1],
            ],
            'monthly day of month below range' => [
                ['interval' => ExpenseRecurrenceInterval::MONTHLY, 'dayOfMonth' => 0],
            ],
            'monthly day of month above range' => [
                ['interval' => ExpenseRecurrenceInterval::MONTHLY, 'dayOfMonth' => 32],
            ],
            'annually missing month' => [
                ['interval' => ExpenseRecurrenceInterval::ANNUALLY, 'dayOfMonth' => 15],
            ],
            'annually missing day of month' => [
                ['interval' => ExpenseRecurrenceInterval::ANNUALLY, 'month' => 6],
            ],
            'annually with day of week' => [
                [
                    'interval' => ExpenseRecurrenceInterval::ANNUALLY,
                    'month' => 6,
                    'dayOfMonth' => 15,
                    'dayOfWeek' => 1,
                ],
            ],
            'annually month below range' => [
                ['interval' => ExpenseRecurrenceInterval::ANNUALLY, 'month' => 0, 'dayOfMonth' => 15],
            ],
            'annually month above range' => [
                ['interval' => ExpenseRecurrenceInterval::ANNUALLY, 'month' => 13, 'dayOfMonth' => 15],
            ],
            'end date before start date' => [['startDate' => '2026-02-01', 'endDate' => '2026-01-31']],
        ];
    }

    public function testInvalidForeignKeysAreRejectedThroughEntityService(): void
    {
        try {
            $this->createCalculation(999_999, 'Missing owner');
            self::fail('Expected a missing owner to be rejected by the foreign key.');
        } catch (PersistenceException $exception) {
            $previous = $exception->getPrevious();
            self::assertInstanceOf(PDOException::class, $previous);
            self::assertStringContainsString('FOREIGN KEY constraint failed', $previous->getMessage());
        }

        $user = $this->createExpenseUser('foreign-key');
        $calculationId = IdTestUtils::requireId($this->createCalculation($user->getId(), 'Foreign key')->getId());
        try {
            $this->transactionService->saveAsNew($this->makeTransaction(999_999));
            self::fail('Expected a missing calculation to be rejected by the foreign key.');
        } catch (PersistenceException $exception) {
            $previous = $exception->getPrevious();
            self::assertInstanceOf(PDOException::class, $previous);
            self::assertStringContainsString('FOREIGN KEY constraint failed', $previous->getMessage());
        }
        self::assertSame([], $this->transactionService->findByCalculationId($calculationId));
    }

    public function testDeletingCalculationCascadesToItsTransactions(): void
    {
        $user = $this->createExpenseUser('calculation-cascade');
        $calculation = $this->createCalculation($user->getId(), 'Cascade');
        $calculationId = IdTestUtils::requireId($calculation->getId());
        $first = $this->makeTransaction($calculationId);
        $second = $this->makeTransaction($calculationId, amountCents: 2500);
        $this->transactionService->saveAsNew($first);
        $this->transactionService->saveAsNew($second);

        $otherCalculation = $this->createCalculation($user->getId(), 'Unaffected');
        $otherCalculationId = IdTestUtils::requireId($otherCalculation->getId());
        $otherTransaction = $this->makeTransaction($otherCalculationId);
        $this->transactionService->saveAsNew($otherTransaction);

        self::assertTrue($this->calculationService->deleteById($calculationId));

        self::assertNull($this->calculationService->findOneById($calculationId));
        self::assertNull($this->transactionService->findOneById(IdTestUtils::requireId($first->getId())));
        self::assertNull($this->transactionService->findOneById(IdTestUtils::requireId($second->getId())));
        self::assertSame([], $this->transactionService->findByCalculationId($calculationId));

        self::assertNotNull($this->calculationService->findOneById($otherCalculationId));
        self::assertNotNull($this->transactionService->findOneById(IdTestUtils::requireId($otherTransaction->getId())));
    }

    public function testDeletingUserCascadesToCalculationsAndTransactions(): void
    {
        $user = $this->createExpenseUser('user-cascade');
        $otherUser = $this->createExpenseUser('other-user');
        $calculation = $this->createCalculation($user->getId(), 'User cascade');
        $calculationId = IdTestUtils::requireId($calculation->getId());
        $transaction = $this->makeTransaction($calculationId);
        $this->transactionService->saveAsNew($transaction);

        $otherCalculation = $this->createCalculation($otherUser->getId(), 'Other user');
        $otherCalculationId = IdTestUtils::requireId($otherCalculation->getId());
        $otherTransaction = $this->makeTransaction($otherCalculationId);
        $this->transactionService->saveAsNew($otherTransaction);

        self::assertTrue($this->fixtureUserService->deleteById(IdTestUtils::requireId($user->getId())));

        self::assertNull($this->calculationService->findOneById($calculationId));
        self::assertSame([], $this->calculationService->findByOwnerId(IdTestUtils::requireId($user->getId())));
        self::assertNull($this->transactionService->findOneById(IdTestUtils::requireId($transaction->getId())));
        self::assertSame([], $this->transactionService->findByCalculationId($calculationId));

        self::assertNotNull($this->calculationService->findOneById($otherCalculationId));
        self::assertNotNull($this->transactionService->findOneById(IdTestUtils::requireId($otherTransaction->getId())));
    }

    private function createExpenseUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'expense-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Expense ' . $suffix,
        );
    }

    private function createCalculation(
        int $ownerId,
        string $title,
        string $created = '2026-01-01 00:00:00',
    ): ExpenseCalculationEntity {
        $entity = new ExpenseCalculationEntity(
            id: null,
            ownerId: $ownerId,
            title: $title,
            currency: ExpenseCurrency::EUR,
            created: new DateTime($created),
        );
        $this->calculationService->saveAsNew($entity);
        return $entity;
    }

    private function makeTransaction(
        int $calculationId,
        ExpenseTransactionType $type = ExpenseTransactionType::EXPENSE,
        int $amountCents = 1500,
        ExpenseRecurrenceInterval $interval = ExpenseRecurrenceInterval::ONCE,
        int $frequency = 1,
        ?int $dayOfWeek = null,
        ?int $dayOfMonth = null,
        ?int $month = null,
        string $startDate = '2026-01-01',
        string $endDate = '2026-12-31',
        string $created = '2026-01-01 08:00:00',
        string $updated = '2026-01-01 08:00:00',
    ): ExpenseTransactionEntity {
        return new ExpenseTransactionEntity(
            id: null,
            calculationId: $calculationId,
            type: $type,
            amountCents: $amountCents,
            interval: $interval,
            frequency: $frequency,
            dayOfWeek: $dayOfWeek,
            dayOfMonth: $dayOfMonth,
            month: $month,
            startDate: $startDate,
            endDate: $endDate,
            created: new DateTime($created),
            updated: new DateTime($updated),
        );
    }
}
