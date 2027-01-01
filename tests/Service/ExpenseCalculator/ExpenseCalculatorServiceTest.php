<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\ExpenseCalculator;

use DateTime;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\Data\Persistence\ExpenseCalculationEntity;
use SmolCms\Data\Persistence\ExpenseTransactionEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\DB\ExpenseTransactionEntityService;
use SmolCms\Service\ExpenseCalculator\ExpenseCalculatorService;
use SmolCms\Service\ExpenseCalculator\ExpenseRecurrenceService;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\UserFixtureTrait;

class ExpenseCalculatorServiceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use UserFixtureTrait;

    #[Autowire]
    private ExpenseCalculatorService $service;

    #[Autowire]
    private ExpenseCalculationEntityService $calculationEntityService;

    #[Autowire]
    private ExpenseTransactionEntityService $transactionEntityService;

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
        $this->controllableClock->setNow(new DateTime('2026-01-01 12:00:00'));
    }

    public function testCreateListAndDetailAreScopedToOwner(): void
    {
        $owner = $this->createExpenseUser('owner');
        $other = $this->createExpenseUser('other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());

        $first = $this->service->createCalculation($ownerId, "  Household budget \t");
        $second = $this->service->createCalculation($ownerId, 'Travel');
        $foreign = $this->createCalculationFixture($otherId, 'Foreign budget', '2026-01-01 09:00:00');
        $firstId = $first['id'];
        $secondId = $second['id'];
        $foreignId = IdTestUtils::requireId($foreign->getId());

        self::assertSame(
            [
                'id' => $firstId,
                'title' => 'Household budget',
                'currency' => 'EUR',
                'created' => '2026-01-01 12:00:00',
            ],
            $first,
        );
        self::assertSame(['id', 'title', 'currency', 'created'], array_keys($first));
        self::assertSame(
            [
                [
                    'id' => $firstId,
                    'title' => 'Household budget',
                    'currency' => 'EUR',
                    'created' => '2026-01-01 12:00:00',
                ],
                [
                    'id' => $secondId,
                    'title' => 'Travel',
                    'currency' => 'EUR',
                    'created' => '2026-01-01 12:00:00',
                ],
            ],
            $this->service->listCalculations($ownerId),
        );
        self::assertSame(
            [
                [
                    'id' => $foreignId,
                    'title' => 'Foreign budget',
                    'currency' => 'EUR',
                    'created' => '2026-01-01 09:00:00',
                ],
            ],
            $this->service->listCalculations($otherId),
        );
        self::assertSame([], $this->service->listCalculations(999_999));

        $lateTransaction = $this->createTransactionFixture(
            $firstId,
            interval: ExpenseRecurrenceInterval::ONCE,
            startDate: '2026-01-15',
            endDate: '2026-01-15',
        );
        $tieFirst = $this->createTransactionFixture(
            $firstId,
            amountCents: 2500,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            dayOfMonth: 5,
            startDate: '2026-01-10',
            endDate: '2026-12-31',
            created: '2026-01-02 09:00:00',
            updated: '2026-01-03 10:11:12',
        );
        $tieSecond = $this->createTransactionFixture(
            $firstId,
            type: ExpenseTransactionType::INCOME,
            amountCents: 4000,
            interval: ExpenseRecurrenceInterval::WEEKLY,
            frequency: 2,
            dayOfWeek: 2,
            startDate: '2026-01-10',
            endDate: '2026-12-31',
        );
        $secondTransaction = $this->createTransactionFixture($secondId);

        $detail = $this->service->getCalculation($ownerId, $firstId);
        self::assertNotNull($detail);
        self::assertSame(['calculation', 'transactions'], array_keys($detail));
        self::assertSame($first, $detail['calculation']);
        self::assertSame(
            [
                IdTestUtils::requireId($tieFirst->getId()),
                IdTestUtils::requireId($tieSecond->getId()),
                IdTestUtils::requireId($lateTransaction->getId()),
            ],
            array_column($detail['transactions'], 'id'),
        );
        self::assertSame(
            [
                'id' => IdTestUtils::requireId($tieFirst->getId()),
                'calculationId' => $firstId,
                'type' => 'expense',
                'amountCents' => 2500,
                'interval' => 'monthly',
                'frequency' => 1,
                'dayOfWeek' => null,
                'dayOfMonth' => 5,
                'month' => null,
                'startDate' => '2026-01-10',
                'endDate' => '2026-12-31',
                'created' => '2026-01-02 09:00:00',
                'updated' => '2026-01-03 10:11:12',
            ],
            $detail['transactions'][0],
        );
        self::assertSame(
            [
                'id',
                'calculationId',
                'type',
                'amountCents',
                'interval',
                'frequency',
                'dayOfWeek',
                'dayOfMonth',
                'month',
                'startDate',
                'endDate',
                'created',
                'updated',
            ],
            array_keys($detail['transactions'][0]),
        );

        $secondDetail = $this->service->getCalculation($ownerId, $secondId);
        self::assertNotNull($secondDetail);
        self::assertSame($second['id'], $secondDetail['calculation']['id']);
        self::assertSame(
            [IdTestUtils::requireId($secondTransaction->getId())],
            array_column($secondDetail['transactions'], 'id'),
        );

        self::assertNull($this->service->getCalculation($ownerId, $foreignId));
        self::assertNull($this->service->getCalculation($otherId, $firstId));
        self::assertNull($this->service->getCalculation($ownerId, 999_999));
        self::assertNull($this->service->getCalculation($ownerId, 0));
        self::assertNull($this->service->getCalculation($ownerId, -1));
    }

    public function testCreateCalculationTrimsTitleAndValidatesLengthAndCurrency(): void
    {
        $owner = $this->createExpenseUser('validation');
        $ownerId = IdTestUtils::requireId($owner->getId());

        $longestTitle = str_repeat('ä', ExpenseCalculatorLimits::MAX_TITLE_LENGTH);
        $longest = $this->service->createCalculation($ownerId, " $longestTitle ");
        self::assertSame($longestTitle, $longest['title']);
        self::assertSame('EUR', $this->service->createCalculation($ownerId, 'Euro', 'EUR')['currency']);
        self::assertSame(
            'EUR',
            $this->service->createCalculation($ownerId, 'Enum euro', ExpenseCurrency::EUR)['currency'],
        );
        self::assertCount(3, $this->service->listCalculations($ownerId));

        $invalidTitles = [
            '',
            " \t\n ",
            str_repeat('a', ExpenseCalculatorLimits::MAX_TITLE_LENGTH + 1),
        ];
        foreach ($invalidTitles as $title) {
            $this->assertThrows(
                InvalidArgumentException::class,
                fn(): array => $this->service->createCalculation($ownerId, $title),
            );
        }

        foreach (['USD', 'usd', 'EURO', ''] as $currency) {
            $this->assertThrows(
                InvalidArgumentException::class,
                fn(): array => $this->service->createCalculation($ownerId, 'Invalid currency', $currency),
            );
        }
        self::assertCount(3, $this->service->listCalculations($ownerId));
    }

    public function testCreateTransactionDefaultsTypeFrequencyAndTimestamps(): void
    {
        $owner = $this->createExpenseUser('defaults');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculation = $this->createCalculationFixture($ownerId, 'Defaults');
        $calculationId = IdTestUtils::requireId($calculation->getId());

        $this->controllableClock->setNow(new DateTime('2026-03-04 05:06:07'));
        $transaction = $this->service->createTransaction($ownerId, $calculationId, [
            'amountCents' => 1234,
            'interval' => 'once',
            'startDate' => '2026-03-04',
            'endDate' => '2026-03-04',
        ]);

        self::assertNotNull($transaction);
        self::assertSame(
            [
                'id' => $transaction['id'],
                'calculationId' => $calculationId,
                'type' => 'expense',
                'amountCents' => 1234,
                'interval' => 'once',
                'frequency' => 1,
                'dayOfWeek' => null,
                'dayOfMonth' => null,
                'month' => null,
                'startDate' => '2026-03-04',
                'endDate' => '2026-03-04',
                'created' => '2026-03-04 05:06:07',
                'updated' => '2026-03-04 05:06:07',
            ],
            $transaction,
        );
        self::assertSame(
            [
                'id',
                'calculationId',
                'type',
                'amountCents',
                'interval',
                'frequency',
                'dayOfWeek',
                'dayOfMonth',
                'month',
                'startDate',
                'endDate',
                'created',
                'updated',
            ],
            array_keys($transaction),
        );

        $second = $this->service->createTransaction($ownerId, $calculationId, [
            'type' => null,
            'amountCents' => 2000,
            'interval' => 'once',
            'frequency' => null,
            'startDate' => '2026-03-05',
            'endDate' => '2026-03-05',
        ]);
        self::assertNotNull($second);
        self::assertSame('expense', $second['type']);
        self::assertSame(1, $second['frequency']);
    }

    public function testCreateTransactionPersistsAllRecurrenceShapesAndBoundaries(): void
    {
        $owner = $this->createExpenseUser('shapes');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculation = $this->createCalculationFixture($ownerId, 'Shapes');
        $calculationId = IdTestUtils::requireId($calculation->getId());

        $weekly = $this->service->createTransaction($ownerId, $calculationId, [
            'type' => 'income',
            'amountCents' => ExpenseCalculatorLimits::MAX_AMOUNT_CENTS,
            'interval' => 'weekly',
            'frequency' => ExpenseCalculatorLimits::MAX_FREQUENCY,
            'dayOfWeek' => ExpenseCalculatorLimits::MAX_DAY_OF_WEEK,
            'startDate' => '2026-01-01',
            'endDate' => '2026-12-31',
        ]);
        self::assertNotNull($weekly);
        self::assertSame('income', $weekly['type']);
        self::assertSame(ExpenseCalculatorLimits::MAX_AMOUNT_CENTS, $weekly['amountCents']);
        self::assertSame('weekly', $weekly['interval']);
        self::assertSame(ExpenseCalculatorLimits::MAX_FREQUENCY, $weekly['frequency']);
        self::assertSame(ExpenseCalculatorLimits::MAX_DAY_OF_WEEK, $weekly['dayOfWeek']);
        self::assertNull($weekly['dayOfMonth']);
        self::assertNull($weekly['month']);

        $monthly = $this->service->createTransaction($ownerId, $calculationId, [
            'type' => ExpenseTransactionType::INCOME,
            'amountCents' => ExpenseCalculatorLimits::MIN_AMOUNT_CENTS,
            'interval' => ExpenseRecurrenceInterval::MONTHLY,
            'dayOfMonth' => ExpenseCalculatorLimits::MAX_DAY_OF_MONTH,
            'startDate' => '2026-01-31',
            'endDate' => '2026-12-31',
        ]);
        self::assertNotNull($monthly);
        self::assertSame('income', $monthly['type']);
        self::assertSame(ExpenseCalculatorLimits::MIN_AMOUNT_CENTS, $monthly['amountCents']);
        self::assertSame('monthly', $monthly['interval']);
        self::assertSame(1, $monthly['frequency']);
        self::assertSame(ExpenseCalculatorLimits::MAX_DAY_OF_MONTH, $monthly['dayOfMonth']);
        self::assertNull($monthly['dayOfWeek']);
        self::assertNull($monthly['month']);

        $annual = $this->service->createTransaction($ownerId, $calculationId, [
            'amountCents' => 999,
            'interval' => 'annually',
            'frequency' => 2,
            'dayOfMonth' => 29,
            'month' => 2,
            'startDate' => '2024-02-29',
            'endDate' => '2028-02-29',
        ]);
        self::assertNotNull($annual);
        self::assertSame('expense', $annual['type']);
        self::assertSame('annually', $annual['interval']);
        self::assertSame(2, $annual['frequency']);
        self::assertSame(29, $annual['dayOfMonth']);
        self::assertSame(2, $annual['month']);
        self::assertNull($annual['dayOfWeek']);

        $once = $this->service->createTransaction($ownerId, $calculationId, $this->validTransactionInput([
            'type' => 'expense',
            'startDate' => '2026-02-28',
            'endDate' => '2026-02-28',
        ]));
        self::assertNotNull($once);
        self::assertSame('once', $once['interval']);
        self::assertSame(1, $once['frequency']);
        self::assertNull($once['dayOfWeek']);
        self::assertNull($once['dayOfMonth']);
        self::assertNull($once['month']);

        self::assertCount(4, $this->transactionEntityService->findByCalculationId($calculationId));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('invalidTransactionInputProvider')]
    public function testCreateTransactionRejectsInvalidInputWithoutPersisting(array $overrides): void
    {
        $owner = $this->createExpenseUser('invalid');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculation = $this->createCalculationFixture($ownerId, 'Invalid input');
        $calculationId = IdTestUtils::requireId($calculation->getId());
        $input = $this->validTransactionInput($overrides);

        $this->assertThrows(
            InvalidArgumentException::class,
            fn(): ?array => $this->service->createTransaction($ownerId, $calculationId, $input),
        );
        self::assertSame([], $this->transactionEntityService->findByCalculationId($calculationId));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidTransactionInputProvider(): array
    {
        return [
            'amount zero' => [['amountCents' => 0]],
            'amount negative' => [['amountCents' => -1]],
            'amount above maximum' => [['amountCents' => ExpenseCalculatorLimits::MAX_AMOUNT_CENTS + 1]],
            'amount string' => [['amountCents' => '1500']],
            'amount float' => [['amountCents' => 1500.0]],
            'amount bool' => [['amountCents' => true]],
            'amount missing' => [['amountCents' => null]],
            'type invalid' => [['type' => 'transfer']],
            'type integer' => [['type' => 1]],
            'interval missing' => [['interval' => null]],
            'interval invalid' => [['interval' => 'daily']],
            'interval integer' => [['interval' => 1]],
            'frequency zero' => [['frequency' => 0]],
            'frequency above maximum' => [['frequency' => ExpenseCalculatorLimits::MAX_FREQUENCY + 1]],
            'frequency string' => [['frequency' => '2']],
            'frequency float' => [['frequency' => 1.5]],
            'once frequency two' => [['frequency' => 2]],
            'once with day of week' => [['dayOfWeek' => 1]],
            'once with day of month' => [['dayOfMonth' => 1]],
            'once with month' => [['month' => 1]],
            'weekly missing day of week' => [['interval' => 'weekly', 'dayOfWeek' => null]],
            'weekly day of week zero' => [['interval' => 'weekly', 'dayOfWeek' => 0]],
            'weekly day of week above range' => [['interval' => 'weekly', 'dayOfWeek' => 8]],
            'weekly day of week string' => [['interval' => 'weekly', 'dayOfWeek' => '1']],
            'weekly with day of month' => [
                ['interval' => 'weekly', 'dayOfWeek' => 1, 'dayOfMonth' => 1],
            ],
            'weekly with month' => [
                ['interval' => 'weekly', 'dayOfWeek' => 1, 'month' => 1],
            ],
            'monthly missing day of month' => [['interval' => 'monthly', 'dayOfMonth' => null]],
            'monthly day zero' => [['interval' => 'monthly', 'dayOfMonth' => 0]],
            'monthly day above range' => [['interval' => 'monthly', 'dayOfMonth' => 32]],
            'monthly day string' => [['interval' => 'monthly', 'dayOfMonth' => '15']],
            'monthly with day of week' => [
                ['interval' => 'monthly', 'dayOfMonth' => 1, 'dayOfWeek' => 1],
            ],
            'monthly with month' => [
                ['interval' => 'monthly', 'dayOfMonth' => 1, 'month' => 1],
            ],
            'annual missing month' => [
                ['interval' => 'annually', 'dayOfMonth' => 15, 'month' => null],
            ],
            'annual missing day of month' => [
                ['interval' => 'annually', 'month' => 6, 'dayOfMonth' => null],
            ],
            'annual month zero' => [
                ['interval' => 'annually', 'month' => 0, 'dayOfMonth' => 15],
            ],
            'annual month above range' => [
                ['interval' => 'annually', 'month' => 13, 'dayOfMonth' => 15],
            ],
            'annual day zero' => [
                ['interval' => 'annually', 'month' => 6, 'dayOfMonth' => 0],
            ],
            'annual day above range' => [
                ['interval' => 'annually', 'month' => 6, 'dayOfMonth' => 32],
            ],
            'annual February 30' => [
                ['interval' => 'annually', 'month' => 2, 'dayOfMonth' => 30],
            ],
            'annual April 31' => [
                ['interval' => 'annually', 'month' => 4, 'dayOfMonth' => 31],
            ],
            'annual with day of week' => [
                ['interval' => 'annually', 'month' => 6, 'dayOfMonth' => 15, 'dayOfWeek' => 1],
            ],
            'start date missing' => [['startDate' => null]],
            'start date malformed' => [['startDate' => '2026-1-1']],
            'start date impossible' => [['startDate' => '2026-02-29']],
            'start date month 13' => [['startDate' => '2026-13-01']],
            'start date integer' => [['startDate' => 20260101]],
            'end date missing' => [['endDate' => null]],
            'end date malformed' => [['endDate' => '2026/01/01']],
            'end date impossible' => [['endDate' => '2026-04-31']],
            'end date before start date' => [
                ['startDate' => '2026-02-01', 'endDate' => '2026-01-31'],
            ],
        ];
    }

    public function testCreateTransactionRejectsEmptyInput(): void
    {
        $owner = $this->createExpenseUser('empty-input');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculation = $this->createCalculationFixture($ownerId, 'Empty input');
        $calculationId = IdTestUtils::requireId($calculation->getId());

        $this->assertThrows(
            InvalidArgumentException::class,
            fn(): ?array => $this->service->createTransaction($ownerId, $calculationId, []),
        );
        self::assertSame([], $this->transactionEntityService->findByCalculationId($calculationId));
    }

    public function testUpdateAndDeleteTransactionRoundTrip(): void
    {
        $owner = $this->createExpenseUser('roundtrip');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculation = $this->createCalculationFixture($ownerId, 'Round trip');
        $calculationId = IdTestUtils::requireId($calculation->getId());

        $this->controllableClock->setNow(new DateTime('2026-02-01 10:00:00'));
        $created = $this->service->createTransaction($ownerId, $calculationId, [
            'type' => 'income',
            'amountCents' => 5000,
            'interval' => 'weekly',
            'frequency' => 2,
            'dayOfWeek' => 1,
            'startDate' => '2026-02-02',
            'endDate' => '2026-06-30',
        ]);
        self::assertNotNull($created);
        $transactionId = $created['id'];
        self::assertSame('income', $created['type']);
        self::assertSame('2026-02-01 10:00:00', $created['created']);
        self::assertSame('2026-02-01 10:00:00', $created['updated']);

        $this->controllableClock->setNow(new DateTime('2026-02-01 10:05:00'));
        $updated = $this->service->updateTransaction($ownerId, $calculationId, $transactionId, [
            'amountCents' => 2500,
            'interval' => 'monthly',
            'frequency' => 3,
            'dayOfMonth' => 15,
            'startDate' => '2026-03-15',
            'endDate' => '2026-09-30',
        ]);
        self::assertNotNull($updated);
        self::assertSame(
            [
                'id' => $transactionId,
                'calculationId' => $calculationId,
                'type' => 'expense',
                'amountCents' => 2500,
                'interval' => 'monthly',
                'frequency' => 3,
                'dayOfWeek' => null,
                'dayOfMonth' => 15,
                'month' => null,
                'startDate' => '2026-03-15',
                'endDate' => '2026-09-30',
                'created' => '2026-02-01 10:00:00',
                'updated' => '2026-02-01 10:05:00',
            ],
            $updated,
        );

        $stored = $this->transactionEntityService->findOneById($transactionId);
        self::assertNotNull($stored);
        self::assertSame(ExpenseTransactionType::EXPENSE, $stored->getType());
        self::assertSame(2500, $stored->getAmountCents());
        self::assertSame(ExpenseRecurrenceInterval::MONTHLY, $stored->getInterval());
        self::assertSame(3, $stored->getFrequency());
        self::assertNull($stored->getDayOfWeek());
        self::assertSame(15, $stored->getDayOfMonth());
        self::assertNull($stored->getMonth());
        self::assertSame('2026-03-15', $stored->getStartDate());
        self::assertSame('2026-09-30', $stored->getEndDate());
        self::assertSame('2026-02-01 10:00:00', $stored->getCreated()->format(DateTimeFormat::SQL));
        self::assertSame('2026-02-01 10:05:00', $stored->getUpdated()->format(DateTimeFormat::SQL));

        $detail = $this->service->getCalculation($ownerId, $calculationId);
        self::assertNotNull($detail);
        self::assertSame([$updated], $detail['transactions']);

        self::assertTrue($this->service->deleteTransaction($ownerId, $calculationId, $transactionId));
        self::assertNull($this->transactionEntityService->findOneById($transactionId));
        self::assertFalse($this->service->deleteTransaction($ownerId, $calculationId, $transactionId));

        $detailAfterDelete = $this->service->getCalculation($ownerId, $calculationId);
        self::assertNotNull($detailAfterDelete);
        self::assertSame([], $detailAfterDelete['transactions']);
    }

    public function testUpdateTransactionRejectsInvalidInputWithoutChangingStoredRow(): void
    {
        $owner = $this->createExpenseUser('update-invalid');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculation = $this->createCalculationFixture($ownerId, 'Update invalid');
        $calculationId = IdTestUtils::requireId($calculation->getId());
        $transaction = $this->service->createTransaction($ownerId, $calculationId, $this->validTransactionInput());
        self::assertNotNull($transaction);

        $this->assertThrows(
            InvalidArgumentException::class,
            fn(): ?array => $this->service->updateTransaction(
                $ownerId,
                $calculationId,
                $transaction['id'],
                $this->validTransactionInput(['amountCents' => 0]),
            ),
        );
        $this->assertThrows(
            InvalidArgumentException::class,
            fn(): ?array => $this->service->updateTransaction(
                $ownerId,
                $calculationId,
                $transaction['id'],
                $this->validTransactionInput([
                    'interval' => 'weekly',
                    'dayOfWeek' => null,
                ]),
            ),
        );

        $detail = $this->service->getCalculation($ownerId, $calculationId);
        self::assertNotNull($detail);
        self::assertSame([$transaction], $detail['transactions']);
        $stored = $this->transactionEntityService->findOneById($transaction['id']);
        self::assertNotNull($stored);
        self::assertSame(1500, $stored->getAmountCents());
        self::assertSame(ExpenseRecurrenceInterval::ONCE, $stored->getInterval());
        self::assertSame('2026-01-01 12:00:00', $stored->getUpdated()->format(DateTimeFormat::SQL));
    }

    public function testTransactionOperationsEnforceOwnershipAndCalculationMembership(): void
    {
        $owner = $this->createExpenseUser('ownership');
        $other = $this->createExpenseUser('foreign');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $firstCalculation = $this->createCalculationFixture($ownerId, 'First');
        $secondCalculation = $this->createCalculationFixture($ownerId, 'Second');
        $foreignCalculation = $this->createCalculationFixture($otherId, 'Foreign');
        $firstCalculationId = IdTestUtils::requireId($firstCalculation->getId());
        $secondCalculationId = IdTestUtils::requireId($secondCalculation->getId());
        $foreignCalculationId = IdTestUtils::requireId($foreignCalculation->getId());

        $firstTransaction = $this->service->createTransaction(
            $ownerId,
            $firstCalculationId,
            $this->validTransactionInput(),
        );
        $secondTransaction = $this->service->createTransaction(
            $ownerId,
            $secondCalculationId,
            $this->validTransactionInput(['amountCents' => 2500]),
        );
        $foreignTransaction = $this->createTransactionFixture($foreignCalculationId);
        self::assertNotNull($firstTransaction);
        self::assertNotNull($secondTransaction);
        $firstTransactionId = $firstTransaction['id'];
        $secondTransactionId = $secondTransaction['id'];
        $foreignTransactionId = IdTestUtils::requireId($foreignTransaction->getId());

        $validReplacement = $this->validTransactionInput([
            'amountCents' => 9999,
            'startDate' => '2026-05-01',
            'endDate' => '2026-05-01',
        ]);

        self::assertNull($this->service->createTransaction(
            $ownerId,
            $foreignCalculationId,
            $this->validTransactionInput(),
        ));
        self::assertNull($this->service->createTransaction(
            $ownerId,
            $foreignCalculationId,
            ['amountCents' => 0],
        ));
        self::assertNull($this->service->createTransaction(
            $ownerId,
            999_999,
            $this->validTransactionInput(),
        ));
        self::assertNull($this->service->createTransaction(
            $ownerId,
            0,
            $this->validTransactionInput(),
        ));
        self::assertNull($this->service->createTransaction(
            $ownerId,
            -1,
            $this->validTransactionInput(),
        ));
        self::assertNull($this->service->createTransaction(
            $otherId,
            $firstCalculationId,
            $this->validTransactionInput(),
        ));
        self::assertNull($this->service->createTransaction(
            $otherId,
            $secondCalculationId,
            $this->validTransactionInput(),
        ));
        self::assertCount(1, $this->transactionEntityService->findByCalculationId($foreignCalculationId));
        self::assertCount(1, $this->transactionEntityService->findByCalculationId($firstCalculationId));
        self::assertCount(1, $this->transactionEntityService->findByCalculationId($secondCalculationId));

        $updateAttempts = [
            [$ownerId, $secondCalculationId, $firstTransactionId],
            [$ownerId, $firstCalculationId, $secondTransactionId],
            [$ownerId, $firstCalculationId, $foreignTransactionId],
            [$ownerId, $foreignCalculationId, $foreignTransactionId],
            [$otherId, $firstCalculationId, $firstTransactionId],
            [$ownerId, $firstCalculationId, 999_999],
            [$ownerId, $firstCalculationId, 0],
            [$ownerId, $firstCalculationId, -1],
            [$ownerId, 0, $firstTransactionId],
            [$ownerId, 999_999, $firstTransactionId],
        ];
        foreach ($updateAttempts as [$actorId, $calculationId, $transactionId]) {
            self::assertNull($this->service->updateTransaction(
                $actorId,
                $calculationId,
                $transactionId,
                $validReplacement,
            ));
        }
        self::assertNull($this->service->updateTransaction(
            $ownerId,
            $foreignCalculationId,
            $foreignTransactionId,
            ['amountCents' => 0],
        ));

        $deleteAttempts = [
            [$ownerId, $secondCalculationId, $firstTransactionId],
            [$ownerId, $firstCalculationId, $secondTransactionId],
            [$ownerId, $firstCalculationId, $foreignTransactionId],
            [$ownerId, $foreignCalculationId, $foreignTransactionId],
            [$otherId, $firstCalculationId, $firstTransactionId],
            [$ownerId, $firstCalculationId, 999_999],
            [$ownerId, $firstCalculationId, 0],
            [$ownerId, $firstCalculationId, -1],
            [$ownerId, 0, $firstTransactionId],
            [$ownerId, 999_999, $firstTransactionId],
        ];
        foreach ($deleteAttempts as [$actorId, $calculationId, $transactionId]) {
            self::assertFalse($this->service->deleteTransaction($actorId, $calculationId, $transactionId));
        }

        $firstDetail = $this->service->getCalculation($ownerId, $firstCalculationId);
        self::assertNotNull($firstDetail);
        self::assertSame([$firstTransaction], $firstDetail['transactions']);
        $secondDetail = $this->service->getCalculation($ownerId, $secondCalculationId);
        self::assertNotNull($secondDetail);
        self::assertSame([$secondTransaction], $secondDetail['transactions']);
        self::assertNotNull($this->transactionEntityService->findOneById($foreignTransactionId));
    }

    public function testNonOwnerActorCannotReadOrMutateOwnedCalculationOrTransactions(): void
    {
        $owner = $this->createExpenseUser('direct-owner');
        $other = $this->createExpenseUser('direct-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());

        $ownerCalculation = $this->createCalculationFixture($ownerId, 'Owner calculation');
        $otherCalculation = $this->createCalculationFixture($otherId, 'Other calculation');
        $ownerCalculationId = IdTestUtils::requireId($ownerCalculation->getId());
        $otherCalculationId = IdTestUtils::requireId($otherCalculation->getId());
        $ownerTransaction = $this->createTransactionFixture($ownerCalculationId, amountCents: 1234);
        $otherTransaction = $this->createTransactionFixture($otherCalculationId, amountCents: 5678);
        $ownerTransactionId = IdTestUtils::requireId($ownerTransaction->getId());
        $otherTransactionId = IdTestUtils::requireId($otherTransaction->getId());
        $replacement = $this->validTransactionInput(['amountCents' => 9999]);

        self::assertNull(
            $this->calculationEntityService->findOneByIdAndOwnerId($ownerCalculationId, $otherId),
        );
        self::assertSame(
            [
                [
                    'id' => $otherCalculationId,
                    'title' => 'Other calculation',
                    'currency' => 'EUR',
                    'created' => '2026-01-01 00:00:00',
                ],
            ],
            $this->service->listCalculations($otherId),
        );
        self::assertNull($this->service->getCalculation($otherId, $ownerCalculationId));
        self::assertNull($this->service->getSummary(
            $otherId,
            $ownerCalculationId,
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2026,
            month: 1,
        ));
        self::assertNull($this->service->createTransaction($otherId, $ownerCalculationId, $replacement));
        self::assertNull($this->service->updateTransaction(
            $otherId,
            $ownerCalculationId,
            $ownerTransactionId,
            $replacement,
        ));
        self::assertFalse(
            $this->service->deleteTransaction($otherId, $ownerCalculationId, $ownerTransactionId),
        );
        self::assertNull($this->service->updateTransaction(
            $ownerId,
            $ownerCalculationId,
            $otherTransactionId,
            $replacement,
        ));
        self::assertFalse(
            $this->service->deleteTransaction($ownerId, $ownerCalculationId, $otherTransactionId),
        );

        $storedOwnerTransaction = $this->transactionEntityService->findOneById($ownerTransactionId);
        self::assertNotNull($storedOwnerTransaction);
        self::assertSame(1234, $storedOwnerTransaction->getAmountCents());
        self::assertSame(ExpenseRecurrenceInterval::ONCE, $storedOwnerTransaction->getInterval());
        self::assertSame(
            '2026-01-01 08:00:00',
            $storedOwnerTransaction->getUpdated()->format(DateTimeFormat::SQL),
        );
        self::assertSame(
            [$ownerTransactionId],
            array_map(
                static fn(ExpenseTransactionEntity $entity): ?int => $entity->getId(),
                $this->transactionEntityService->findByCalculationId($ownerCalculationId),
            ),
        );
        $storedOtherTransaction = $this->transactionEntityService->findOneById($otherTransactionId);
        self::assertNotNull($storedOtherTransaction);
        self::assertSame(5678, $storedOtherTransaction->getAmountCents());
    }

    public function testSummaryUsesRecurrenceServiceAndDoesNotPersistComputedRows(): void
    {
        $owner = $this->createExpenseUser('summary');
        $other = $this->createExpenseUser('summary-foreign');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $calculation = $this->createCalculationFixture($ownerId, 'Summary');
        $foreignCalculation = $this->createCalculationFixture($otherId, 'Foreign summary');
        $calculationId = IdTestUtils::requireId($calculation->getId());
        $foreignCalculationId = IdTestUtils::requireId($foreignCalculation->getId());

        $income = $this->createTransactionFixture(
            $calculationId,
            type: ExpenseTransactionType::INCOME,
            amountCents: 5000,
            interval: ExpenseRecurrenceInterval::ONCE,
            startDate: '2026-01-01',
            endDate: '2026-01-01',
            created: '2026-01-01 00:00:00',
            updated: '2026-01-01 00:00:00',
        );
        $weeklyExpense = $this->createTransactionFixture(
            $calculationId,
            amountCents: 1500,
            interval: ExpenseRecurrenceInterval::WEEKLY,
            frequency: 1,
            dayOfWeek: 1,
            startDate: '2026-01-05',
            endDate: '2026-01-26',
        );
        $monthlyExpense = $this->createTransactionFixture(
            $calculationId,
            amountCents: 2000,
            interval: ExpenseRecurrenceInterval::MONTHLY,
            frequency: 1,
            dayOfMonth: 31,
            startDate: '2026-01-31',
            endDate: '2026-01-31',
        );
        $foreignTransaction = $this->createTransactionFixture(
            $foreignCalculationId,
            amountCents: 700,
            interval: ExpenseRecurrenceInterval::ONCE,
            startDate: '2026-01-01',
            endDate: '2026-01-01',
        );
        $incomeId = IdTestUtils::requireId($income->getId());
        $weeklyExpenseId = IdTestUtils::requireId($weeklyExpense->getId());
        $monthlyExpenseId = IdTestUtils::requireId($monthlyExpense->getId());
        $foreignTransactionId = IdTestUtils::requireId($foreignTransaction->getId());

        $detailBefore = $this->service->getCalculation($ownerId, $calculationId);
        self::assertNotNull($detailBefore);
        $calculationCountBefore = count($this->calculationEntityService->findByOwnerId($ownerId));
        $transactionCountBefore = count($this->transactionEntityService->findByCalculationId($calculationId));

        $monthlySummary = $this->service->getSummary(
            $ownerId,
            $calculationId,
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2026,
            month: 1,
        );
        self::assertNotNull($monthlySummary);
        $monthlyOccurrenceIds = [];
        foreach ($monthlySummary['periods'] as $period) {
            $monthlyOccurrenceIds = [
                ...$monthlyOccurrenceIds,
                ...array_column($period['occurrences'], 'transactionId'),
            ];
        }
        self::assertNotContains($foreignTransactionId, $monthlyOccurrenceIds);
        self::assertSame(
            [
                'view' => 'monthly',
                'periods' => [
                    [
                        'year' => 2026,
                        'month' => 1,
                        'startDate' => '2026-01-01',
                        'endDate' => '2026-01-31',
                        'occurrences' => [
                            [
                                'transactionId' => $incomeId,
                                'date' => '2026-01-01',
                                'type' => 'income',
                                'amountCents' => 5000,
                            ],
                            [
                                'transactionId' => $weeklyExpenseId,
                                'date' => '2026-01-05',
                                'type' => 'expense',
                                'amountCents' => 1500,
                            ],
                            [
                                'transactionId' => $weeklyExpenseId,
                                'date' => '2026-01-12',
                                'type' => 'expense',
                                'amountCents' => 1500,
                            ],
                            [
                                'transactionId' => $weeklyExpenseId,
                                'date' => '2026-01-19',
                                'type' => 'expense',
                                'amountCents' => 1500,
                            ],
                            [
                                'transactionId' => $weeklyExpenseId,
                                'date' => '2026-01-26',
                                'type' => 'expense',
                                'amountCents' => 1500,
                            ],
                            [
                                'transactionId' => $monthlyExpenseId,
                                'date' => '2026-01-31',
                                'type' => 'expense',
                                'amountCents' => 2000,
                            ],
                        ],
                        'totals' => [
                            'incomeCents' => 5000,
                            'expenseCents' => 8000,
                            'netCents' => -3000,
                        ],
                    ],
                ],
                'total' => [
                    'incomeCents' => 5000,
                    'expenseCents' => 8000,
                    'netCents' => -3000,
                ],
            ],
            $monthlySummary,
        );

        $weeklySummary = $this->service->getSummary(
            $ownerId,
            $calculationId,
            ExpenseRecurrenceService::VIEW_WEEKLY,
            2026,
            week: 2,
        );
        self::assertSame(
            [
                'view' => 'weekly',
                'periods' => [
                    [
                        'isoYear' => 2026,
                        'weekNumber' => 2,
                        'startDate' => '2026-01-05',
                        'endDate' => '2026-01-11',
                        'occurrences' => [
                            [
                                'transactionId' => $weeklyExpenseId,
                                'date' => '2026-01-05',
                                'type' => 'expense',
                                'amountCents' => 1500,
                            ],
                        ],
                        'totals' => [
                            'incomeCents' => 0,
                            'expenseCents' => 1500,
                            'netCents' => -1500,
                        ],
                    ],
                ],
                'total' => [
                    'incomeCents' => 0,
                    'expenseCents' => 1500,
                    'netCents' => -1500,
                ],
            ],
            $weeklySummary,
        );

        $annualSummary = $this->service->getSummary(
            $ownerId,
            $calculationId,
            ExpenseRecurrenceService::VIEW_ANNUAL,
            2026,
        );
        self::assertNotNull($annualSummary);
        self::assertSame('annual', $annualSummary['view']);
        self::assertCount(53, $annualSummary['periods']);
        self::assertSame(
            [
                'incomeCents' => 5000,
                'expenseCents' => 8000,
                'netCents' => -3000,
            ],
            $annualSummary['total'],
        );

        self::assertSame(
            $monthlySummary,
            $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_MONTHLY,
                2026,
                month: 1,
            ),
        );
        self::assertSame(
            $weeklySummary,
            $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_WEEKLY,
                2026,
                week: 2,
            ),
        );
        self::assertSame(
            $annualSummary,
            $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_ANNUAL,
                2026,
            ),
        );

        self::assertSame(
            $calculationCountBefore,
            count($this->calculationEntityService->findByOwnerId($ownerId)),
        );
        self::assertSame(
            $transactionCountBefore,
            count($this->transactionEntityService->findByCalculationId($calculationId)),
        );
        self::assertSame($detailBefore, $this->service->getCalculation($ownerId, $calculationId));
        self::assertCount(1, $this->transactionEntityService->findByCalculationId($foreignCalculationId));

        $foreignSummary = $this->service->getSummary(
            $otherId,
            $foreignCalculationId,
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2026,
            month: 1,
        );
        self::assertNotNull($foreignSummary);
        self::assertSame(
            [$foreignTransactionId],
            array_column($foreignSummary['periods'][0]['occurrences'], 'transactionId'),
        );
        self::assertSame(
            [
                'incomeCents' => 0,
                'expenseCents' => 700,
                'netCents' => -700,
            ],
            $foreignSummary['total'],
        );
        self::assertNull($this->service->getSummary(
            $ownerId,
            $foreignCalculationId,
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2026,
            month: 1,
        ));
        self::assertNull($this->service->getSummary(
            $otherId,
            $calculationId,
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2026,
            month: 1,
        ));
        self::assertNull($this->service->getSummary(
            $ownerId,
            999_999,
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2026,
            month: 1,
        ));
        self::assertNull($this->service->getSummary(
            $ownerId,
            0,
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2026,
            month: 1,
        ));
        self::assertNull($this->service->getSummary(
            $ownerId,
            -1,
            ExpenseRecurrenceService::VIEW_MONTHLY,
            2026,
            month: 1,
        ));
        self::assertNull($this->service->getSummary(
            $ownerId,
            $foreignCalculationId,
            'quarterly',
            0,
        ));
    }

    public function testSummaryRejectsInvalidPeriodInputAsGuard(): void
    {
        $owner = $this->createExpenseUser('summary-invalid');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $calculation = $this->createCalculationFixture($ownerId, 'Invalid summary');
        $calculationId = IdTestUtils::requireId($calculation->getId());

        $invalidCalls = [
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                'quarterly',
                2026,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_MONTHLY,
                2026,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_MONTHLY,
                2026,
                month: 13,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_WEEKLY,
                2026,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_WEEKLY,
                2025,
                week: 53,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_WEEKLY,
                2026,
                week: 54,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_ANNUAL,
                0,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_ANNUAL,
                10_000,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_ANNUAL,
                2026,
                month: 1,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_ANNUAL,
                2026,
                week: 1,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_MONTHLY,
                2026,
                month: 1,
                week: 1,
            ),
            fn(): ?array => $this->service->getSummary(
                $ownerId,
                $calculationId,
                ExpenseRecurrenceService::VIEW_WEEKLY,
                2026,
                month: 1,
                week: 1,
            ),
        ];
        foreach ($invalidCalls as $call) {
            $this->assertThrows(InvalidArgumentException::class, $call);
        }
    }

    private function createExpenseUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'expense-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Expense ' . $suffix,
        );
    }

    private function createCalculationFixture(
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
        $this->calculationEntityService->saveAsNew($entity);
        return $entity;
    }

    private function createTransactionFixture(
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
        $entity = new ExpenseTransactionEntity(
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
        $this->transactionEntityService->saveAsNew($entity);
        return $entity;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function validTransactionInput(array $overrides = []): array
    {
        return [
            'type' => 'expense',
            'amountCents' => 1500,
            'interval' => 'once',
            'frequency' => 1,
            'dayOfWeek' => null,
            'dayOfMonth' => null,
            'month' => null,
            'startDate' => '2026-01-01',
            'endDate' => '2026-01-01',
            ...$overrides,
        ];
    }
}
