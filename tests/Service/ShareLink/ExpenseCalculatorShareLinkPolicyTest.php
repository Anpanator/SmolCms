<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\ShareLink;

use DateTime;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Data\Persistence\ExpenseCalculationEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\ShareLink\ExpenseCalculatorShareLinkPolicy;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class ExpenseCalculatorShareLinkPolicyTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private ExpenseCalculatorShareLinkPolicy $policy;

    #[Autowire]
    private ExpenseCalculationEntityService $calculationService;

    public function testPageKeyIsExpenseCalculator(): void
    {
        self::assertSame(ShareLinkPage::EXPENSE_CALCULATOR, $this->policy->pageKey());
    }

    /**
     * @param array<string, string>|null $expected
     */
    #[DataProvider('parameterProvider')]
    public function testNormalizeParameters(mixed $parameters, ?array $expected): void
    {
        self::assertSame($expected, $this->policy->normalizeParameters($parameters));
    }

    /**
     * @return array<string, array{0: mixed, 1: array<string, string>|null}>
     */
    public static function parameterProvider(): array
    {
        return [
            'canonical string' => [['calculation' => '5'], ['calculation' => '5']],
            'integer value' => [['calculation' => 5], ['calculation' => '5']],
            'leading zeros' => [['calculation' => '0005'], ['calculation' => '5']],
            'leading zeros at max' => [
                ['calculation' => '000' . PHP_INT_MAX],
                ['calculation' => (string)PHP_INT_MAX],
            ],
            'php int max string' => [
                ['calculation' => (string)PHP_INT_MAX],
                ['calculation' => (string)PHP_INT_MAX],
            ],
            'php int max integer' => [['calculation' => PHP_INT_MAX], ['calculation' => (string)PHP_INT_MAX]],
            'missing parameters' => [null, null],
            'scalar parameters' => ['5', null],
            'empty array' => [[], null],
            'list instead of map' => [[5], null],
            'null calculation' => [['calculation' => null], null],
            'empty calculation' => [['calculation' => ''], null],
            'zero integer' => [['calculation' => 0], null],
            'zero string' => [['calculation' => '0'], null],
            'zero with leading zeros' => [['calculation' => '000'], null],
            'negative integer' => [['calculation' => -1], null],
            'negative string' => [['calculation' => '-1'], null],
            'plus sign' => [['calculation' => '+5'], null],
            'decimal string' => [['calculation' => '5.0'], null],
            'trailing characters' => [['calculation' => '5abc'], null],
            'surrounding whitespace' => [['calculation' => ' 5'], null],
            'float value' => [['calculation' => 5.0], null],
            'boolean value' => [['calculation' => true], null],
            'integer overflow string' => [['calculation' => '9223372036854775808'], null],
            'very long digits' => [['calculation' => str_repeat('9', 30)], null],
            'wrong parameter key' => [['other' => '5'], null],
            'extra parameter key' => [['calculation' => '5', 'extra' => '1'], null],
            'extra numeric key' => [['calculation' => '5', 0 => 'x'], null],
        ];
    }

    public function testBuildPagePath(): void
    {
        self::assertSame(
            '/expense-calculator?calculation=5',
            $this->policy->buildPagePath(['calculation' => '5']),
        );
        self::assertSame(
            '/expense-calculator?calculation=42',
            $this->policy->buildPagePath(['calculation' => '0042']),
        );
    }

    public function testBuildPagePathRejectsInvalidParameters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->policy->buildPagePath(['calculation' => '0']);
    }

    public function testOwnerCanAccessTargetUsesOwnerScopedCalculationLookup(): void
    {
        $owner = $this->createPolicyUser('owner');
        $other = $this->createPolicyUser('other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $ownedCalculation = $this->createCalculation($ownerId, 'Owned calculation');
        $foreignCalculation = $this->createCalculation($otherId, 'Foreign calculation');
        $ownedId = IdTestUtils::requireId($ownedCalculation->getId());
        $foreignId = IdTestUtils::requireId($foreignCalculation->getId());

        self::assertTrue($this->policy->ownerCanAccessTarget($ownerId, ['calculation' => (string)$ownedId]));
        self::assertFalse($this->policy->ownerCanAccessTarget($otherId, ['calculation' => (string)$ownedId]));
        self::assertFalse($this->policy->ownerCanAccessTarget($ownerId, ['calculation' => (string)$foreignId]));
        self::assertFalse($this->policy->ownerCanAccessTarget($ownerId, ['calculation' => '999999']));
        self::assertFalse($this->policy->ownerCanAccessTarget($ownerId, ['calculation' => '0']));
        self::assertFalse($this->policy->ownerCanAccessTarget($ownerId, ['calculation' => 'not-a-number']));
        self::assertFalse($this->policy->ownerCanAccessTarget($ownerId, ['calculation' => (string)$ownedId, 'extra' => '1']));
        self::assertFalse($this->policy->ownerCanAccessTarget(0, ['calculation' => (string)$ownedId]));
    }

    private function createPolicyUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'policy-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Policy ' . $suffix,
        );
    }

    private function createCalculation(int $ownerId, string $title): ExpenseCalculationEntity
    {
        $calculation = new ExpenseCalculationEntity(
            id: null,
            ownerId: $ownerId,
            title: $title,
            currency: ExpenseCurrency::EUR,
            created: new DateTime('2026-12-28 10:00:00'),
        );
        $this->calculationService->saveAsNew($calculation);
        return $calculation;
    }
}
