<?php

declare(strict_types=1);

namespace SmolCms\Controller\ExpenseCalculator;

use SmolCms\Controller\ActionResultResponse;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ExpenseCurrency;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\ExpenseCalculator\CalculationCreateRequest;
use SmolCms\Data\Request\ExpenseCalculator\SummaryRequest;
use SmolCms\Data\Request\ExpenseCalculator\TransactionInputRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\ExpenseCalculator\ExpenseCalculatorService;

/**
 * Session-authenticated expense calculator endpoints. Path IDs are untyped
 * strings from the router and are validated here; malformed, overflow,
 * unknown, or foreign IDs return an empty 404.
 */
readonly class ExpenseCalculatorController
{
    public function __construct(
        private ExpenseCalculatorService $expenseCalculatorService,
        private RequestIdentityService $requestIdentityService,
    ) {
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function getCalculationsAction(EmptyRequest $request): Response
    {
        $actor = $this->requestIdentityService->requireUserData();

        return new JsonResponse([
            'calculations' => $this->expenseCalculatorService->listCalculations($actor->id),
        ]);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function createCalculationAction(CalculationCreateRequest $request): Response
    {
        $actor = $this->requestIdentityService->requireUserData();

        return new JsonResponse(
            $this->expenseCalculatorService->createCalculation(
                $actor->id,
                (string)$request->title,
                $request->currency ?? ExpenseCurrency::EUR,
            ),
            HttpStatus::CREATED,
        );
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function getCalculationAction(EmptyRequest $request, $calculationId): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $calculationId = self::parsePositiveId((string)$calculationId);
        if ($calculationId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $detail = $this->expenseCalculatorService->getCalculation($actor->id, $calculationId);
        return $detail === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($detail);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function createTransactionAction(TransactionInputRequest $request, $calculationId): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $calculationId = self::parsePositiveId((string)$calculationId);
        if ($calculationId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $transaction = $this->expenseCalculatorService->createTransaction(
            $actor->id,
            $calculationId,
            self::transactionInput($request),
        );
        return $transaction === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($transaction, HttpStatus::CREATED);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function updateTransactionAction(
        TransactionInputRequest $request,
        $calculationId,
        $transactionId,
    ): Response {
        $actor = $this->requestIdentityService->requireUserData();
        $calculationId = self::parsePositiveId((string)$calculationId);
        $transactionId = self::parsePositiveId((string)$transactionId);
        if ($calculationId === null || $transactionId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $transaction = $this->expenseCalculatorService->updateTransaction(
            $actor->id,
            $calculationId,
            $transactionId,
            self::transactionInput($request),
        );
        return $transaction === null
            ? new Response(HttpStatus::NOT_FOUND)
            : new JsonResponse($transaction);
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function deleteTransactionAction(EmptyRequest $request, $calculationId, $transactionId): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $calculationId = self::parsePositiveId((string)$calculationId);
        $transactionId = self::parsePositiveId((string)$transactionId);
        if ($calculationId === null || $transactionId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }

        return ActionResultResponse::fromResult(
            $this->expenseCalculatorService->deleteTransaction(
                $actor->id,
                $calculationId,
                $transactionId,
            ),
        );
    }

    #[Authenticated(AccessLevel::NOVICE)]
    public function getSummaryAction(SummaryRequest $request, $calculationId): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $calculationId = self::parsePositiveId((string)$calculationId);
        if ($calculationId === null) {
            return new Response(HttpStatus::NOT_FOUND);
        }
        $summary = $this->expenseCalculatorService->getSummary(
            $actor->id,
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

    /**
     * @return array<string, mixed>
     */
    private static function transactionInput(TransactionInputRequest $request): array
    {
        return [
            'type' => $request->type,
            'amountCents' => $request->amountCents,
            'interval' => $request->interval,
            'frequency' => $request->frequency,
            'dayOfWeek' => $request->dayOfWeek,
            'dayOfMonth' => $request->dayOfMonth,
            'month' => $request->month,
            'startDate' => $request->startDate,
            'endDate' => $request->endDate,
        ];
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
