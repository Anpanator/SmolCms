<?php

declare(strict_types=1);

namespace SmolCms\Service\ShareLink;

use InvalidArgumentException;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Service\DB\ExpenseCalculationEntityService;

readonly class ExpenseCalculatorShareLinkPolicy implements ShareLinkPagePolicy
{
    public function __construct(
        private ExpenseCalculationEntityService $calculationEntityService,
    ) {
    }

    public function pageKey(): ShareLinkPage
    {
        return ShareLinkPage::EXPENSE_CALCULATOR;
    }

    /**
     * @return array{calculation: string}|null
     */
    public function normalizeParameters(mixed $parameters): ?array
    {
        if (!is_array($parameters)
            || count($parameters) !== 1
            || !array_key_exists('calculation', $parameters)) {
            return null;
        }

        $value = $parameters['calculation'];
        if (is_int($value)) {
            return $value > 0 ? ['calculation' => (string)$value] : null;
        }
        if (!is_string($value) || $value === '' || !ctype_digit($value)) {
            return null;
        }

        $digits = ltrim($value, '0');
        if ($digits === '') {
            return null;
        }
        $maximum = (string)PHP_INT_MAX;
        if (strlen($digits) > strlen($maximum)
            || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            return null;
        }

        return ['calculation' => $digits];
    }

    public function ownerCanAccessTarget(int $ownerId, array $normalizedParameters): bool
    {
        if ($ownerId <= 0) {
            return false;
        }
        $normalized = $this->normalizeParameters($normalizedParameters);
        if ($normalized === null) {
            return false;
        }

        return $this->calculationEntityService->findOneByIdAndOwnerId(
            (int)$normalized['calculation'],
            $ownerId,
        ) !== null;
    }

    public function buildPagePath(array $normalizedParameters): string
    {
        $normalized = $this->normalizeParameters($normalizedParameters);
        if ($normalized === null) {
            throw new InvalidArgumentException('Invalid expense calculator share link parameters.');
        }

        return '/expense-calculator?calculation=' . rawurlencode($normalized['calculation']);
    }
}
