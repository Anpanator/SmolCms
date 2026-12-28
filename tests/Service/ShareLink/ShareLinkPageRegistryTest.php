<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\ShareLink;

use DateTime;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Data\Persistence\ExpenseCalculationEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\ShareLink\ExpenseCalculatorShareLinkPolicy;
use SmolCms\Service\ShareLink\ShareLinkPageRegistry;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

class ShareLinkPageRegistryTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private ShareLinkPageRegistry $registry;

    #[Autowire]
    private ExpenseCalculatorShareLinkPolicy $policy;

    #[Autowire]
    private ExpenseCalculationEntityService $calculationService;

    public function testResolvesRegisteredPolicyByEnumOrStringAndUnknownPageReturnsNothing(): void
    {
        self::assertSame($this->policy, $this->registry->getPolicy(ShareLinkPage::EXPENSE_CALCULATOR));
        self::assertSame($this->policy, $this->registry->getPolicy('expense_calculator'));
        self::assertNull($this->registry->getPolicy('unknown_page'));
        self::assertNull($this->registry->getPolicy(''));

        $emptyRegistry = new ShareLinkPageRegistry();
        self::assertNull($emptyRegistry->getPolicy(ShareLinkPage::EXPENSE_CALCULATOR));
    }

    public function testDelegatesNormalizeAccessAndPathOperations(): void
    {
        $owner = $this->createRegistryUser('owner');
        $other = $this->createRegistryUser('other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $calculation = new ExpenseCalculationEntity(
            id: null,
            ownerId: $ownerId,
            title: 'Registry calculation',
            currency: ExpenseCurrency::EUR,
            created: new DateTime('2026-12-28 10:00:00'),
        );
        $this->calculationService->saveAsNew($calculation);
        $calculationId = IdTestUtils::requireId($calculation->getId());
        $parameters = ['calculation' => (string)$calculationId];

        self::assertSame($parameters, $this->registry->normalizeParameters(ShareLinkPage::EXPENSE_CALCULATOR, $parameters));
        self::assertSame($parameters, $this->registry->normalizeParameters('expense_calculator', $parameters));
        self::assertNull($this->registry->normalizeParameters('unknown_page', $parameters));
        self::assertNull($this->registry->normalizeParameters(ShareLinkPage::EXPENSE_CALCULATOR, ['calculation' => '0']));

        self::assertTrue($this->registry->ownerCanAccessTarget(ShareLinkPage::EXPENSE_CALCULATOR, $ownerId, $parameters));
        self::assertTrue($this->registry->ownerCanAccessTarget('expense_calculator', $ownerId, $parameters));
        self::assertFalse($this->registry->ownerCanAccessTarget(ShareLinkPage::EXPENSE_CALCULATOR, $otherId, $parameters));
        self::assertFalse($this->registry->ownerCanAccessTarget('unknown_page', $ownerId, $parameters));

        self::assertSame(
            '/expense-calculator?calculation=' . $calculationId,
            $this->registry->buildPagePath(ShareLinkPage::EXPENSE_CALCULATOR, $parameters),
        );
        self::assertSame(
            '/expense-calculator?calculation=' . $calculationId,
            $this->registry->buildPagePath('expense_calculator', $parameters),
        );
        self::assertNull($this->registry->buildPagePath('unknown_page', $parameters));
    }

    private function createRegistryUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'registry-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Registry ' . $suffix,
        );
    }
}
