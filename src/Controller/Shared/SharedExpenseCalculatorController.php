<?php

declare(strict_types=1);

namespace SmolCms\Controller\Shared;

use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Data\Request\ShareLink\SharedExpenseCalculationRequest;
use SmolCms\Data\Request\ShareLink\SharedExpenseSummaryRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\ExpenseCalculator\ExpenseCalculatorService;
use SmolCms\Service\ShareLink\ShareLinkAccessService;

/**
 * Public, read-only Expense Calculator endpoints reached through signed share
 * links. Access failures return an empty 404 without distinguishing unknown,
 * tampered, expired, deleted, or foreign links, and payloads contain only the
 * same calculation or summary data as the owner endpoints.
 */
readonly class SharedExpenseCalculatorController
{
    public function __construct(
        private ShareLinkAccessService $shareLinkAccessService,
        private ExpenseCalculatorService $expenseCalculatorService,
    ) {
    }

    public function getCalculationAction(SharedExpenseCalculationRequest $request): Response
    {
        if (!is_string($request->share)) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $pageParameters = $request->rawRequest->getParams ?? [];
        unset($pageParameters['share']);
        $resolved = $this->shareLinkAccessService->resolve(
            ShareLinkPage::EXPENSE_CALCULATOR->value,
            $pageParameters,
            $request->share,
            true,
        );
        if ($resolved === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $calculationId = self::parsePositiveId($resolved->parameters['calculation'] ?? '');
        if ($calculationId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $detail = $this->expenseCalculatorService->getCalculation(
            $resolved->ownerId,
            $calculationId,
        );

        return $detail === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($detail);
    }

    public function getSummaryAction(SharedExpenseSummaryRequest $request): Response
    {
        if (!is_string($request->share)) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $pageParameters = $request->rawRequest->getParams ?? [];
        unset(
            $pageParameters['share'],
            $pageParameters['view'],
            $pageParameters['year'],
            $pageParameters['month'],
            $pageParameters['week'],
        );
        $resolved = $this->shareLinkAccessService->resolve(
            ShareLinkPage::EXPENSE_CALCULATOR->value,
            $pageParameters,
            $request->share,
            false,
        );
        if ($resolved === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $calculationId = self::parsePositiveId($resolved->parameters['calculation'] ?? '');
        if ($calculationId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $summary = $this->expenseCalculatorService->getSummary(
            $resolved->ownerId,
            $calculationId,
            (string)$request->view,
            (int)$request->year,
            $request->month === null ? null : (int)$request->month,
            $request->week === null ? null : (int)$request->week,
        );

        return $summary === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($summary);
    }

    private static function parsePositiveId(string $value): ?int
    {
        if ($value === '' || !ctype_digit($value)) {
            return null;
        }
        $digits = ltrim($value, '0');
        if ($digits === '') {
            return null;
        }
        $maximum = (string)PHP_INT_MAX;
        $comparison = strlen($digits) <=> strlen($maximum);
        if ($comparison > 0 || ($comparison === 0 && strcmp($digits, $maximum) > 0)) {
            return null;
        }

        return (int)$digits;
    }
}
