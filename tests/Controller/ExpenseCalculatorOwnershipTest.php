<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\ExpenseTransactionEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class ExpenseCalculatorOwnershipTest extends FunctionalTestCase
{
    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private ExpenseTransactionEntityService $transactionEntityService;

    public function testEveryEndpointReturnsEmptyUnauthorizedForAnonymousAndApiKeyRequests(): void
    {
        foreach ($this->allRoutes(1, 1) as $label => [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params);
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }

        $ownerId = $this->loginExpenseUser(
            'expense-ownership-auth-' . bin2hex(random_bytes(4)),
        );
        $calculation = $this->createCalculation(['title' => 'Owned budget']);
        $transaction = $this->createTransaction($calculation['id']);
        $apiKey = $this->apiKeyService->generateForUser($ownerId);
        $this->sessionService->destroySession();
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];

        foreach ($this->allRoutes($calculation['id'], $transaction['id']) as $label => [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params, $headers);
            self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
    }

    public function testTwoUserOwnershipMatrixReturnsEmptyNotFoundAndLeavesOwnerDataUnchanged(): void
    {
        $ownerLogin = 'expense-ownership-owner-' . bin2hex(random_bytes(4));
        $ownerId = $this->loginExpenseUser($ownerLogin);
        $ownedCalculation = $this->createCalculation(['title' => 'Owner budget']);
        $ownedTransaction = $this->createTransaction($ownedCalculation['id'], ['amountCents' => 1500]);
        $secondOwnedCalculation = $this->createCalculation(['title' => 'Owner second']);
        $secondOwnedTransaction = $this->createTransaction(
            $secondOwnedCalculation['id'],
            ['amountCents' => 2500],
        );
        $ownerDetailBefore = $this->detail($ownedCalculation['id']);
        self::assertSame([$ownedTransaction], $ownerDetailBefore['transactions']);
        $secondOwnerDetailBefore = $this->detail($secondOwnedCalculation['id']);
        self::assertSame([$secondOwnedTransaction], $secondOwnerDetailBefore['transactions']);

        $intruderLogin = 'expense-ownership-intruder-' . bin2hex(random_bytes(4));
        $this->loginExpenseUser($intruderLogin);
        $intruderCalculation = $this->createCalculation(['title' => 'Intruder budget']);
        $intruderTransaction = $this->createTransaction(
            $intruderCalculation['id'],
            ['amountCents' => 3000],
        );
        $injectedResponse = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/expense-calculator/calculations',
            [
                'title' => 'Injected owner',
                'ownerId' => $ownerId,
                'owner_id' => $ownerId,
            ],
        );
        self::assertSame(HttpStatus::CREATED, $injectedResponse->getStatus());
        $injectedCalculation = $this->decode($injectedResponse);
        self::assertSame(['id', 'title', 'currency', 'created'], array_keys($injectedCalculation));
        self::assertSame(
            [$intruderCalculation, $injectedCalculation],
            $this->decode($this->simulateApiRequest(
                HttpMethod::GET,
                '/api/expense-calculator/calculations',
            ))['calculations'],
        );

        $replacement = $this->validTransaction(['amountCents' => 9999]);
        $foreignRoutes = [
            'get foreign calculation detail' => [
                HttpMethod::GET,
                $this->calculationPath($ownedCalculation['id']),
                [],
            ],
            'get foreign calculation summary' => [
                HttpMethod::GET,
                $this->calculationPath($ownedCalculation['id']) . '/summary',
                ['view' => 'annual', 'year' => '2026'],
            ],
            'create transaction on foreign calculation' => [
                HttpMethod::POST,
                $this->calculationPath($ownedCalculation['id']) . '/transactions',
                $replacement,
            ],
            'update foreign transaction' => [
                HttpMethod::PATCH,
                $this->transactionPath($ownedCalculation['id'], $ownedTransaction['id']),
                $replacement,
            ],
            'delete foreign transaction' => [
                HttpMethod::DELETE,
                $this->transactionPath($ownedCalculation['id'], $ownedTransaction['id']),
                [],
            ],
            'update intruder transaction under foreign calculation' => [
                HttpMethod::PATCH,
                $this->transactionPath($ownedCalculation['id'], $intruderTransaction['id']),
                $replacement,
            ],
            'delete intruder transaction under foreign calculation' => [
                HttpMethod::DELETE,
                $this->transactionPath($ownedCalculation['id'], $intruderTransaction['id']),
                [],
            ],
            'update foreign transaction under intruder calculation' => [
                HttpMethod::PATCH,
                $this->transactionPath($intruderCalculation['id'], $ownedTransaction['id']),
                $replacement,
            ],
            'delete foreign transaction under intruder calculation' => [
                HttpMethod::DELETE,
                $this->transactionPath($intruderCalculation['id'], $ownedTransaction['id']),
                [],
            ],
        ];
        foreach ($foreignRoutes as $label => [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        $this->assertStoredTransactionEquals($ownedTransaction);
        $this->assertStoredTransactionEquals($secondOwnedTransaction);
        $this->assertStoredTransactionEquals($intruderTransaction);

        $this->loginExpenseUser($ownerLogin);
        $ownerList = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations',
        ));
        self::assertSame(
            [$ownedCalculation, $secondOwnedCalculation],
            $ownerList['calculations'],
        );
        self::assertSame($ownerDetailBefore, $this->detail($ownedCalculation['id']));
        self::assertSame($secondOwnerDetailBefore, $this->detail($secondOwnedCalculation['id']));

        $summaryResponse = $this->simulateApiRequest(
            HttpMethod::GET,
            $this->calculationPath($ownedCalculation['id']) . '/summary',
            ['view' => 'annual', 'year' => '2026'],
        );
        self::assertSame(HttpStatus::OK, $summaryResponse->getStatus());
        $summary = $this->decode($summaryResponse);
        self::assertSame('annual', $summary['view']);
        self::assertSame(
            ['incomeCents' => 0, 'expenseCents' => 1500, 'netCents' => -1500],
            $summary['total'],
        );
        $summaryTransactionIds = [];
        foreach ($summary['periods'] as $period) {
            $summaryTransactionIds = [
                ...$summaryTransactionIds,
                ...array_column($period['occurrences'], 'transactionId'),
            ];
        }
        self::assertSame(
            [$ownedTransaction['id']],
            array_values(array_unique($summaryTransactionIds)),
        );

        $ownMismatches = [
            'update second transaction under first calculation' => [
                HttpMethod::PATCH,
                $this->transactionPath($ownedCalculation['id'], $secondOwnedTransaction['id']),
                $replacement,
            ],
            'delete second transaction under first calculation' => [
                HttpMethod::DELETE,
                $this->transactionPath($ownedCalculation['id'], $secondOwnedTransaction['id']),
                [],
            ],
            'update first transaction under second calculation' => [
                HttpMethod::PATCH,
                $this->transactionPath($secondOwnedCalculation['id'], $ownedTransaction['id']),
                $replacement,
            ],
            'delete first transaction under second calculation' => [
                HttpMethod::DELETE,
                $this->transactionPath($secondOwnedCalculation['id'], $ownedTransaction['id']),
                [],
            ],
            'update intruder transaction under owner calculation' => [
                HttpMethod::PATCH,
                $this->transactionPath($ownedCalculation['id'], $intruderTransaction['id']),
                $replacement,
            ],
            'delete intruder transaction under owner calculation' => [
                HttpMethod::DELETE,
                $this->transactionPath($ownedCalculation['id'], $intruderTransaction['id']),
                [],
            ],
        ];
        foreach ($ownMismatches as $label => [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params);
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        $this->assertStoredTransactionEquals($ownedTransaction);
        $this->assertStoredTransactionEquals($secondOwnedTransaction);
        $this->assertStoredTransactionEquals($intruderTransaction);

        $newCalculation = $this->createCalculation(['title' => 'After hardening']);
        self::assertSame(['id', 'title', 'currency', 'created'], array_keys($newCalculation));
        $newTransaction = $this->createTransaction($newCalculation['id'], [
            'amountCents' => 4200,
            'startDate' => '2026-06-01',
            'endDate' => '2026-06-01',
        ]);
        self::assertSame($newCalculation['id'], $newTransaction['calculationId']);
        $updatedResponse = $this->simulateApiRequest(
            HttpMethod::PATCH,
            $this->transactionPath($newCalculation['id'], $newTransaction['id']),
            $this->validTransaction([
                'type' => 'income',
                'amountCents' => 4300,
                'startDate' => '2026-06-01',
                'endDate' => '2026-06-01',
            ]),
        );
        self::assertSame(HttpStatus::OK, $updatedResponse->getStatus());
        $updatedTransaction = $this->decode($updatedResponse);
        self::assertSame($newTransaction['id'], $updatedTransaction['id']);
        self::assertSame($newCalculation['id'], $updatedTransaction['calculationId']);
        self::assertSame('income', $updatedTransaction['type']);
        self::assertSame(4300, $updatedTransaction['amountCents']);
        $newDetail = $this->detail($newCalculation['id']);
        self::assertSame([$updatedTransaction], $newDetail['transactions']);
        $newSummaryResponse = $this->simulateApiRequest(
            HttpMethod::GET,
            $this->calculationPath($newCalculation['id']) . '/summary',
            ['view' => 'annual', 'year' => '2026'],
        );
        self::assertSame(HttpStatus::OK, $newSummaryResponse->getStatus());
        self::assertSame(
            ['incomeCents' => 4300, 'expenseCents' => 0, 'netCents' => 4300],
            $this->decode($newSummaryResponse)['total'],
        );
        $deletedResponse = $this->simulateApiRequest(
            HttpMethod::DELETE,
            $this->transactionPath($newCalculation['id'], $newTransaction['id']),
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deletedResponse->getStatus());
        self::assertNull($deletedResponse->getContent());
        self::assertNull($this->transactionEntityService->findOneById($newTransaction['id']));
    }

    public function testMalformedOverflowLeadingZeroAndMismatchedIdsReturnEmptyNotFound(): void
    {
        $this->loginExpenseUser(
            'expense-ownership-ids-' . bin2hex(random_bytes(4)),
        );
        $calculation = $this->createCalculation(['title' => 'First']);
        $transaction = $this->createTransaction($calculation['id'], ['amountCents' => 1500]);
        $secondCalculation = $this->createCalculation(['title' => 'Second']);
        $secondTransaction = $this->createTransaction(
            $secondCalculation['id'],
            ['amountCents' => 2500],
        );

        $maximumInteger = (string)PHP_INT_MAX;
        $aboveMaximum = substr($maximumInteger, 0, -1)
            . (string)((int)substr($maximumInteger, -1) + 1);
        $malformedIds = [
            'abc',
            '%20',
            ' 1',
            '1 2',
            '1.5',
            '+1',
            '1e2',
            '0',
            '00',
            '-1',
            $aboveMaximum,
            str_repeat('9', strlen($aboveMaximum) + 2),
        ];
        $validSummary = ['view' => 'annual', 'year' => '2026'];
        $replacement = $this->validTransaction(['amountCents' => 9999]);
        foreach ($malformedIds as $badId) {
            $responses = [
                'detail with malformed calculation' => $this->simulateApiRequest(
                    HttpMethod::GET,
                    $this->calculationPath($badId),
                ),
                'summary with malformed calculation' => $this->simulateApiRequest(
                    HttpMethod::GET,
                    $this->calculationPath($badId) . '/summary',
                    $validSummary,
                ),
                'create transaction with malformed calculation' => $this->simulateApiRequest(
                    HttpMethod::POST,
                    $this->calculationPath($badId) . '/transactions',
                    $replacement,
                ),
                'update transaction with malformed calculation' => $this->simulateApiRequest(
                    HttpMethod::PATCH,
                    $this->transactionPath($badId, $transaction['id']),
                    $replacement,
                ),
                'delete transaction with malformed calculation' => $this->simulateApiRequest(
                    HttpMethod::DELETE,
                    $this->transactionPath($badId, $transaction['id']),
                ),
                'update transaction with malformed transaction' => $this->simulateApiRequest(
                    HttpMethod::PATCH,
                    $this->transactionPath($calculation['id'], $badId),
                    $replacement,
                ),
                'delete transaction with malformed transaction' => $this->simulateApiRequest(
                    HttpMethod::DELETE,
                    $this->transactionPath($calculation['id'], $badId),
                ),
            ];
            foreach ($responses as $label => $response) {
                self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), "$label ($badId)");
                self::assertNull($response->getContent(), "$label ($badId)");
            }
        }

        $emptySegmentResponses = [
            'summary with empty calculation id' => $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/expense-calculator/calculations//summary',
                $validSummary,
            ),
            'summary with blank calculation id' => $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/expense-calculator/calculations/ /summary',
                $validSummary,
            ),
            'create transaction with empty calculation id' => $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/expense-calculator/calculations//transactions',
                $replacement,
            ),
            'update transaction with empty calculation id' => $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/expense-calculator/calculations//transactions/' . $transaction['id'],
                $replacement,
            ),
            'delete transaction with empty calculation id' => $this->simulateApiRequest(
                HttpMethod::DELETE,
                '/api/expense-calculator/calculations//transactions/' . $transaction['id'],
            ),
        ];
        foreach ($emptySegmentResponses as $label => $response) {
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        self::assertSame([$transaction], $this->detail($calculation['id'])['transactions']);

        $paddedCalculationId = '000' . $secondCalculation['id'];
        $paddedTransactionId = '0000' . $secondTransaction['id'];
        $paddedDetail = $this->simulateApiRequest(
            HttpMethod::GET,
            $this->calculationPath($paddedCalculationId),
        );
        self::assertSame(HttpStatus::OK, $paddedDetail->getStatus());
        self::assertSame(
            $secondCalculation,
            $this->decode($paddedDetail)['calculation'],
        );
        $paddedSummary = $this->simulateApiRequest(
            HttpMethod::GET,
            $this->calculationPath($paddedCalculationId) . '/summary',
            $validSummary,
        );
        self::assertSame(HttpStatus::OK, $paddedSummary->getStatus());
        $paddedPatch = $this->simulateApiRequest(
            HttpMethod::PATCH,
            $this->transactionPath($paddedCalculationId, $paddedTransactionId),
            $this->validTransaction(['amountCents' => 4321]),
        );
        self::assertSame(HttpStatus::OK, $paddedPatch->getStatus());
        $paddedUpdated = $this->decode($paddedPatch);
        self::assertSame($secondTransaction['id'], $paddedUpdated['id']);
        self::assertSame($secondCalculation['id'], $paddedUpdated['calculationId']);
        self::assertSame(4321, $paddedUpdated['amountCents']);
        $paddedDelete = $this->simulateApiRequest(
            HttpMethod::DELETE,
            $this->transactionPath($paddedCalculationId, $paddedTransactionId),
        );
        self::assertSame(HttpStatus::NO_CONTENT, $paddedDelete->getStatus());
        self::assertNull($paddedDelete->getContent());
        self::assertNull($this->transactionEntityService->findOneById($secondTransaction['id']));
        self::assertSame([$transaction], $this->detail($calculation['id'])['transactions']);
    }

    /**
     * @return array<string, array{0: HttpMethod, 1: string, 2: array<string, mixed>}>
     */
    private function allRoutes(int $calculationId, int $transactionId): array
    {
        return [
            'list calculations' => [
                HttpMethod::GET,
                '/api/expense-calculator/calculations',
                [],
            ],
            'create calculation' => [
                HttpMethod::POST,
                '/api/expense-calculator/calculations',
                ['title' => 'New budget'],
            ],
            'get calculation' => [
                HttpMethod::GET,
                $this->calculationPath($calculationId),
                [],
            ],
            'create transaction' => [
                HttpMethod::POST,
                $this->calculationPath($calculationId) . '/transactions',
                $this->validTransaction(),
            ],
            'update transaction' => [
                HttpMethod::PATCH,
                $this->transactionPath($calculationId, $transactionId),
                $this->validTransaction(),
            ],
            'delete transaction' => [
                HttpMethod::DELETE,
                $this->transactionPath($calculationId, $transactionId),
                [],
            ],
            'get summary' => [
                HttpMethod::GET,
                $this->calculationPath($calculationId) . '/summary',
                ['view' => 'annual', 'year' => '2026'],
            ],
        ];
    }

    private function calculationPath(int|string $calculationId): string
    {
        return '/api/expense-calculator/calculations/' . $calculationId;
    }

    private function transactionPath(int|string $calculationId, int|string $transactionId): string
    {
        return $this->calculationPath($calculationId) . '/transactions/' . $transactionId;
    }

    private function loginExpenseUser(string $loginName): int
    {
        $this->loginUser($loginName, 'Expense Calculator User');
        $user = $this->sessionService->getUserData();
        self::assertNotNull($user);
        return $user->id;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function createCalculation(array $payload = ['title' => 'Budget']): array
    {
        $response = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/expense-calculator/calculations',
            $payload,
        );
        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        return $this->decode($response);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function createTransaction(int $calculationId, array $overrides = []): array
    {
        $response = $this->simulateApiRequest(
            HttpMethod::POST,
            $this->calculationPath($calculationId) . '/transactions',
            $this->validTransaction($overrides),
        );
        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        return $this->decode($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(int $calculationId): array
    {
        $response = $this->simulateApiRequest(
            HttpMethod::GET,
            $this->calculationPath($calculationId),
        );
        self::assertSame(HttpStatus::OK, $response->getStatus());
        return $this->decode($response);
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function assertStoredTransactionEquals(array $transaction): void
    {
        $stored = $this->transactionEntityService->findOneById($transaction['id']);
        self::assertNotNull($stored);
        self::assertSame($transaction['id'], $stored->getId());
        self::assertSame($transaction['calculationId'], $stored->getCalculationId());
        self::assertSame($transaction['type'], $stored->getType()->value);
        self::assertSame($transaction['amountCents'], $stored->getAmountCents());
        self::assertSame($transaction['interval'], $stored->getInterval()->value);
        self::assertSame($transaction['frequency'], $stored->getFrequency());
        self::assertSame($transaction['dayOfWeek'], $stored->getDayOfWeek());
        self::assertSame($transaction['dayOfMonth'], $stored->getDayOfMonth());
        self::assertSame($transaction['month'], $stored->getMonth());
        self::assertSame($transaction['startDate'], $stored->getStartDate());
        self::assertSame($transaction['endDate'], $stored->getEndDate());
        self::assertSame(
            $transaction['created'],
            $stored->getCreated()->format(DateTimeFormat::SQL),
        );
        self::assertSame(
            $transaction['updated'],
            $stored->getUpdated()->format(DateTimeFormat::SQL),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function validTransaction(array $overrides = []): array
    {
        return [
            'amountCents' => 1500,
            'interval' => 'once',
            'startDate' => '2026-01-01',
            'endDate' => '2026-01-01',
            ...$overrides,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    private function simulateApiRequest(
        HttpMethod $method,
        string $path,
        array $params = [],
        array $headers = [],
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: $method,
            headers: $headers,
            postParams: in_array($method, [HttpMethod::POST, HttpMethod::PATCH], true) ? $params : null,
            getParams: $method === HttpMethod::GET ? $params : null,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $decoded = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }
}
