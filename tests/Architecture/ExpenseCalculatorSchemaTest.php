<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Constant\ExpenseRecurrenceInterval;
use SmolCms\Data\Constant\ExpenseTransactionType;
use SmolCms\TestUtils\SimpleTestCase;

class ExpenseCalculatorSchemaTest extends SimpleTestCase
{
    private const string MIGRATION = '2026-12-28_21-10-00__add_expense_calculator_tables.sql';

    public function testConsolidatedInitDefinesExpenseTablesConstraintsAndIndexes(): void
    {
        $pdo = $this->createDatabase();

        self::assertSame(
            ['id', 'owner_id', 'title', 'currency', 'created'],
            $this->columnNames($pdo, 'expense_calculation'),
        );
        self::assertSame(
            [
                'id',
                'calculation_id',
                'type',
                'amount_cents',
                'interval',
                'frequency',
                'day_of_week',
                'day_of_month',
                'month',
                'start_date',
                'end_date',
                'created',
                'updated',
            ],
            $this->columnNames($pdo, 'expense_transaction'),
        );

        $currency = $this->columnInfo($pdo, 'expense_calculation', 'currency');
        self::assertSame(1, (int)$currency['notnull']);
        self::assertSame("'EUR'", (string)$currency['dflt_value']);

        $indexes = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'index' "
            . "AND name IN ('idx_expense_calculation_owner', 'idx_expense_transaction_calculation') "
            . 'ORDER BY name'
        )->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(
            [
                'idx_expense_calculation_owner',
                'idx_expense_transaction_calculation',
            ],
            $indexes,
        );

        $ownerForeignKey = $this->findForeignKey($pdo, 'expense_calculation', 'owner_id');
        self::assertNotNull($ownerForeignKey);
        self::assertSame('user', $ownerForeignKey['table']);
        self::assertSame('id', $ownerForeignKey['to']);
        self::assertSame('CASCADE', $ownerForeignKey['on_delete']);

        $calculationForeignKey = $this->findForeignKey($pdo, 'expense_transaction', 'calculation_id');
        self::assertNotNull($calculationForeignKey);
        self::assertSame('expense_calculation', $calculationForeignKey['table']);
        self::assertSame('id', $calculationForeignKey['to']);
        self::assertSame('CASCADE', $calculationForeignKey['on_delete']);

        $mysql = file_get_contents(ROOT_DIR . '/private/init/init.sql');
        self::assertIsString($mysql);
        self::assertStringContainsString('CREATE TABLE expense_calculation', $mysql);
        self::assertStringContainsString('CREATE TABLE expense_transaction', $mysql);
        self::assertStringContainsString("currency ENUM ('EUR') NOT NULL DEFAULT 'EUR'", $mysql);
        self::assertStringContainsString(
            "`interval`     ENUM ('once', 'weekly', 'monthly', 'annually') NOT NULL",
            $mysql,
        );
        self::assertStringContainsString(
            'CONSTRAINT fk_expense_calculation_owner FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE CASCADE',
            $mysql,
        );
        self::assertStringContainsString(
            'CONSTRAINT fk_expense_transaction_calculation FOREIGN KEY (calculation_id) '
            . 'REFERENCES expense_calculation (id) ON DELETE CASCADE',
            $mysql,
        );
        self::assertStringContainsString('KEY idx_expense_calculation_owner (owner_id)', $mysql);
        self::assertStringContainsString('KEY idx_expense_transaction_calculation (calculation_id)', $mysql);
        self::assertStringContainsString('CHECK (end_date >= start_date)', $mysql);
        self::assertStringContainsString("(`interval` = 'annually' AND month IS NOT NULL", $mysql);
    }

    public function testEnumValuesAndLimitsMatchSqlChecks(): void
    {
        self::assertSame(
            ['expense', 'income'],
            array_map(static fn(ExpenseTransactionType $type): string => $type->value, ExpenseTransactionType::cases()),
        );
        self::assertSame(
            ['once', 'weekly', 'monthly', 'annually'],
            array_map(
                static fn(ExpenseRecurrenceInterval $interval): string => $interval->value,
                ExpenseRecurrenceInterval::cases(),
            ),
        );
        self::assertSame(
            ['EUR'],
            array_map(static fn(ExpenseCurrency $currency): string => $currency->value, ExpenseCurrency::cases()),
        );
        self::assertSame(1, ExpenseCalculatorLimits::MIN_TITLE_LENGTH);
        self::assertSame(255, ExpenseCalculatorLimits::MAX_TITLE_LENGTH);
        self::assertSame(1, ExpenseCalculatorLimits::MIN_AMOUNT_CENTS);
        self::assertSame(999_999_999, ExpenseCalculatorLimits::MAX_AMOUNT_CENTS);
        self::assertSame(1, ExpenseCalculatorLimits::MIN_FREQUENCY);
        self::assertSame(1000, ExpenseCalculatorLimits::MAX_FREQUENCY);
        self::assertSame(1, ExpenseCalculatorLimits::MIN_DAY_OF_WEEK);
        self::assertSame(7, ExpenseCalculatorLimits::MAX_DAY_OF_WEEK);
        self::assertSame(1, ExpenseCalculatorLimits::MIN_DAY_OF_MONTH);
        self::assertSame(31, ExpenseCalculatorLimits::MAX_DAY_OF_MONTH);
        self::assertSame(1, ExpenseCalculatorLimits::MIN_MONTH);
        self::assertSame(12, ExpenseCalculatorLimits::MAX_MONTH);
        self::assertSame('Y-m-d', ExpenseCalculatorLimits::DATE_FORMAT);
        self::assertSame(1, preg_match(ExpenseCalculatorLimits::DATE_PATTERN, '2026-12-28'));
        self::assertSame(0, preg_match(ExpenseCalculatorLimits::DATE_PATTERN, '2026-2-8'));
    }

    public function testCurrencyDefaultsToEurAndRejectsUnsupportedCurrencies(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);

        $this->insertCalculation($pdo, 1);
        self::assertSame('EUR', $pdo->query('SELECT currency FROM expense_calculation WHERE id = 1')->fetchColumn());

        $this->insertCalculation($pdo, 2, 'EUR');
        self::assertSame(2, (int)$pdo->query('SELECT COUNT(*) FROM expense_calculation')->fetchColumn());

        try {
            $this->insertCalculation($pdo, 3, 'USD');
            self::fail('An unsupported expense currency must be rejected.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('invalidTransactionProvider')]
    public function testCheckConstraintsRejectInvalidTransactions(array $overrides): void
    {
        $pdo = $this->createTransactionTestDatabase();

        try {
            $this->insertTransaction($pdo, $overrides);
            self::fail('Expected the transaction schema CHECK constraint to reject the row.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM expense_transaction')->fetchColumn());
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('validTransactionProvider')]
    public function testCheckConstraintsAllowValidTransactions(array $overrides): void
    {
        $pdo = $this->createTransactionTestDatabase();
        $this->insertTransaction($pdo, $overrides);

        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM expense_transaction')->fetchColumn());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidTransactionProvider(): array
    {
        return [
            'invalid type' => [['type' => 'transfer']],
            'zero amount' => [['amount_cents' => 0]],
            'negative amount' => [['amount_cents' => -100]],
            'invalid interval' => [['interval' => 'daily']],
            'zero frequency' => [['frequency' => 0]],
            'weekly missing day of week' => [['interval' => 'weekly', 'frequency' => 2]],
            'weekly day of week below range' => [['interval' => 'weekly', 'day_of_week' => 0]],
            'weekly day of week above range' => [['interval' => 'weekly', 'day_of_week' => 8]],
            'weekly with day of month' => [['interval' => 'weekly', 'day_of_week' => 1, 'day_of_month' => 2]],
            'weekly with month' => [['interval' => 'weekly', 'day_of_week' => 1, 'month' => 2]],
            'monthly missing day of month' => [['interval' => 'monthly']],
            'monthly day of month below range' => [['interval' => 'monthly', 'day_of_month' => 0]],
            'monthly day of month above range' => [['interval' => 'monthly', 'day_of_month' => 32]],
            'monthly with day of week' => [['interval' => 'monthly', 'day_of_month' => 1, 'day_of_week' => 1]],
            'monthly with month' => [['interval' => 'monthly', 'day_of_month' => 1, 'month' => 1]],
            'annually missing month' => [['interval' => 'annually', 'day_of_month' => 15]],
            'annually missing day of month' => [['interval' => 'annually', 'month' => 6]],
            'annually with day of week' => [
                ['interval' => 'annually', 'month' => 6, 'day_of_month' => 15, 'day_of_week' => 1],
            ],
            'annually month below range' => [['interval' => 'annually', 'month' => 0, 'day_of_month' => 15]],
            'annually month above range' => [['interval' => 'annually', 'month' => 13, 'day_of_month' => 15]],
            'once with frequency two' => [['frequency' => 2]],
            'once with day of week' => [['day_of_week' => 1]],
            'once with day of month' => [['day_of_month' => 1]],
            'once with month' => [['month' => 1]],
            'end date before start date' => [['start_date' => '2026-02-01', 'end_date' => '2026-01-31']],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function validTransactionProvider(): array
    {
        return [
            'once' => [[]],
            'once with equal end date' => [['start_date' => '2026-05-05', 'end_date' => '2026-05-05']],
            'weekly' => [['interval' => 'weekly', 'frequency' => 2, 'day_of_week' => 7]],
            'monthly' => [['interval' => 'monthly', 'frequency' => 3, 'day_of_month' => 31]],
            'annually' => [['interval' => 'annually', 'frequency' => 4, 'month' => 2, 'day_of_month' => 29]],
            'income at the supported maximum' => [['type' => 'income', 'amount_cents' => 999_999_999]],
        ];
    }

    public function testForwardMigrationCreatesTheExpenseTablesAndIndexesIdempotently(): void
    {
        $pdo = $this->createDatabase();
        $pdo->exec('DROP TABLE expense_transaction');
        $pdo->exec('DROP TABLE expense_calculation');

        $migration = file_get_contents(ROOT_DIR . '/private/sql/' . self::MIGRATION);
        self::assertIsString($migration);
        $pdo->exec($migration);
        $pdo->exec($migration);

        self::assertSame(
            ['id', 'owner_id', 'title', 'currency', 'created'],
            $this->columnNames($pdo, 'expense_calculation'),
        );
        self::assertSame(
            [
                'id',
                'calculation_id',
                'type',
                'amount_cents',
                'interval',
                'frequency',
                'day_of_week',
                'day_of_month',
                'month',
                'start_date',
                'end_date',
                'created',
                'updated',
            ],
            $this->columnNames($pdo, 'expense_transaction'),
        );
        self::assertSame(
            [
                'idx_expense_calculation_owner',
                'idx_expense_transaction_calculation',
            ],
            $pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'index' "
                . "AND name IN ('idx_expense_calculation_owner', 'idx_expense_transaction_calculation') "
                . 'ORDER BY name'
            )->fetchAll(PDO::FETCH_COLUMN),
        );

        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);
        $this->insertCalculation($pdo, 1);
        $this->insertTransaction($pdo);
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM expense_transaction')->fetchColumn());

        try {
            $this->insertCalculation($pdo, 2, 'USD');
            self::fail('The migrated schema must enforce the currency CHECK constraint.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('CHECK constraint failed', $exception->getMessage());
        }
    }

    private function createDatabase(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = file_get_contents(ROOT_DIR . '/private/init/init_sqlite.sql');
        self::assertIsString($sql);
        $pdo->exec($sql);
        return $pdo;
    }

    private function createTransactionTestDatabase(): PDO
    {
        $pdo = $this->createDatabase();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $this->insertUser($pdo, 1);
        $this->insertCalculation($pdo, 1);
        return $pdo;
    }

    /**
     * @return list<string>
     */
    private function columnNames(PDO $pdo, string $table): array
    {
        return $pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC)
            |> array_column(?, 'name');
    }

    /**
     * @return array<string, mixed>
     */
    private function columnInfo(PDO $pdo, string $table, string $column): array
    {
        foreach ($pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $info) {
            if (($info['name'] ?? null) === $column) {
                return $info;
            }
        }
        self::fail("Missing column $table.$column");
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findForeignKey(PDO $pdo, string $table, string $column): ?array
    {
        foreach ($pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $foreignKey) {
            if (($foreignKey['from'] ?? null) === $column) {
                return $foreignKey;
            }
        }
        return null;
    }

    private function insertUser(PDO $pdo, int $id): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO user (id, login_name, password, display_name, state, register_date, access_level) '
            . 'VALUES (:id, :login_name, :password, :display_name, :state, :register_date, :access_level)'
        );
        self::assertNotFalse($statement);
        $statement->execute([
            'id' => $id,
            'login_name' => 'expense-schema-user-' . $id,
            'password' => 'hash',
            'display_name' => 'Expense Schema User ' . $id,
            'state' => 'active',
            'register_date' => '2026-12-28 00:00:00',
            'access_level' => 10,
        ]);
    }

    private function insertCalculation(PDO $pdo, int $id, ?string $currency = null): void
    {
        if ($currency === null) {
            $statement = $pdo->prepare(
                'INSERT INTO expense_calculation (id, owner_id, title, created) '
                . 'VALUES (:id, :owner_id, :title, :created)'
            );
            self::assertNotFalse($statement);
            $statement->execute([
                'id' => $id,
                'owner_id' => 1,
                'title' => 'Expense schema calculation ' . $id,
                'created' => '2026-12-28 00:00:00',
            ]);
            return;
        }

        $statement = $pdo->prepare(
            'INSERT INTO expense_calculation (id, owner_id, title, currency, created) '
            . 'VALUES (:id, :owner_id, :title, :currency, :created)'
        );
        self::assertNotFalse($statement);
        $statement->execute([
            'id' => $id,
            'owner_id' => 1,
            'title' => 'Expense schema calculation ' . $id,
            'currency' => $currency,
            'created' => '2026-12-28 00:00:00',
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertTransaction(PDO $pdo, array $overrides = []): void
    {
        $row = array_merge([
            'calculation_id' => 1,
            'type' => 'expense',
            'amount_cents' => 1000,
            'interval' => 'once',
            'frequency' => 1,
            'day_of_week' => null,
            'day_of_month' => null,
            'month' => null,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'created' => '2026-01-01 00:00:00',
            'updated' => '2026-01-01 00:00:00',
        ], $overrides);
        $statement = $pdo->prepare(
            'INSERT INTO expense_transaction '
            . '(calculation_id, type, amount_cents, interval, frequency, day_of_week, day_of_month, month, '
            . 'start_date, end_date, created, updated) VALUES '
            . '(:calculation_id, :type, :amount_cents, :interval, :frequency, :day_of_week, :day_of_month, '
            . ':month, :start_date, :end_date, :created, :updated)'
        );
        self::assertNotFalse($statement);
        foreach ($row as $name => $value) {
            $statement->bindValue(
                ':' . $name,
                $value,
                match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_int($value) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                },
            );
        }
        $statement->execute();
    }
}
