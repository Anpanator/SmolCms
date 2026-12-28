<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\ExpenseCalculationEntityService;
use SmolCms\Service\DB\ExpenseTransactionEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class ExpenseCalculatorControllerTest extends FunctionalTestCase
{
    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private ExpenseCalculationEntityService $calculationEntityService;

    #[Autowire]
    private ExpenseTransactionEntityService $transactionEntityService;

    public function testAllApiEndpointsRequireSessionAndRejectApiKeys(): void
    {
        $anonymousRoutes = [
            [HttpMethod::GET, '/api/expense-calculator/calculations', []],
            [HttpMethod::POST, '/api/expense-calculator/calculations', ['title' => 'Anonymous']],
            [HttpMethod::GET, '/api/expense-calculator/calculations/1', []],
            [
                HttpMethod::POST,
                '/api/expense-calculator/calculations/1/transactions',
                $this->validTransaction(),
            ],
            [
                HttpMethod::PATCH,
                '/api/expense-calculator/calculations/1/transactions/1',
                $this->validTransaction(),
            ],
            [HttpMethod::DELETE, '/api/expense-calculator/calculations/1/transactions/1', []],
            [
                HttpMethod::GET,
                '/api/expense-calculator/calculations/1/summary',
                ['view' => 'annual', 'year' => '2026'],
            ],
        ];

        foreach ($anonymousRoutes as [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params);
            self::assertSame(
                HttpStatus::UNAUTHORIZED,
                $response->getStatus(),
                $method->value . ' ' . $path,
            );
            self::assertNull($response->getContent(), $method->value . ' ' . $path);
        }

        $ownerId = $this->loginExpenseUser('expense-auth');
        $calculation = $this->createCalculation(['title' => 'Auth budget']);
        $transaction = $this->createTransaction($calculation['id']);

        $calcPath = '/api/expense-calculator/calculations/' . $calculation['id'];
        $txPath = $calcPath . '/transactions/' . $transaction['id'];

        $responses = [
            'list' => $this->simulateApiRequest(HttpMethod::GET, '/api/expense-calculator/calculations'),
            'create calculation' => $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/expense-calculator/calculations',
                ['title' => 'Second budget'],
            ),
            'get calculation' => $this->simulateApiRequest(HttpMethod::GET, $calcPath),
            'create transaction' => $this->simulateApiRequest(
                HttpMethod::POST,
                $calcPath . '/transactions',
                $this->validTransaction(['amountCents' => 2000]),
            ),
            'update transaction' => $this->simulateApiRequest(
                HttpMethod::PATCH,
                $txPath,
                $this->validTransaction(['amountCents' => 2500]),
            ),
            'summary' => $this->simulateApiRequest(
                HttpMethod::GET,
                $calcPath . '/summary',
                ['view' => 'annual', 'year' => '2026'],
            ),
        ];
        foreach ($responses as $label => $response) {
            self::assertContains(
                $response->getStatus(),
                [HttpStatus::OK, HttpStatus::CREATED],
                $label,
            );
        }

        $deleted = $this->simulateApiRequest(HttpMethod::DELETE, $txPath);
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());

        $apiKey = $this->apiKeyService->generateForUser($ownerId);
        $this->sessionService->destroySession();
        $headers = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];
        foreach ($anonymousRoutes as [$method, $path, $params]) {
            $response = $this->simulateApiRequest($method, $path, $params, $headers);
            self::assertSame(
                HttpStatus::UNAUTHORIZED,
                $response->getStatus(),
                $method->value . ' ' . $path,
            );
            self::assertNull($response->getContent(), $method->value . ' ' . $path);
        }
    }

    public function testCalculationAndTransactionCrudShapesAndDefaults(): void
    {
        $this->loginExpenseUser('expense-crud');

        $initialList = $this->simulateApiRequest(HttpMethod::GET, '/api/expense-calculator/calculations');
        self::assertSame(HttpStatus::OK, $initialList->getStatus());
        self::assertSame(['calculations' => []], $this->decode($initialList));

        $createdCalculation = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/expense-calculator/calculations',
            ['title' => "  Household budget \t"],
        );
        self::assertSame(HttpStatus::CREATED, $createdCalculation->getStatus());
        self::assertSame(
            HttpContentType::JSON->value,
            $createdCalculation->getHeaders()[HttpHeader::CONTENT_TYPE->value],
        );
        $household = $this->decode($createdCalculation);
        self::assertSame(['id', 'title', 'currency', 'created'], array_keys($household));
        self::assertIsInt($household['id']);
        self::assertSame('Household budget', $household['title']);
        self::assertSame('EUR', $household['currency']);
        self::assertIsString($household['created']);

        $travel = $this->createCalculation(['title' => 'Travel', 'currency' => 'EUR']);

        $list = $this->simulateApiRequest(HttpMethod::GET, '/api/expense-calculator/calculations');
        self::assertSame(HttpStatus::OK, $list->getStatus());
        self::assertSame(['calculations' => [$household, $travel]], $this->decode($list));

        $detail = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $household['id'],
        );
        self::assertSame(HttpStatus::OK, $detail->getStatus());
        self::assertSame(
            ['calculation' => $household, 'transactions' => []],
            $this->decode($detail),
        );

        $once = $this->createTransaction($household['id'], [
            'amountCents' => 1234,
            'startDate' => '2026-03-04',
            'endDate' => '2026-03-04',
        ]);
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
            array_keys($once),
        );
        self::assertSame($household['id'], $once['calculationId']);
        self::assertSame('expense', $once['type']);
        self::assertSame(1234, $once['amountCents']);
        self::assertSame('once', $once['interval']);
        self::assertSame(1, $once['frequency']);
        self::assertNull($once['dayOfWeek']);
        self::assertNull($once['dayOfMonth']);
        self::assertNull($once['month']);
        self::assertSame('2026-03-04', $once['startDate']);
        self::assertSame('2026-03-04', $once['endDate']);
        self::assertIsString($once['created']);
        self::assertSame($once['created'], $once['updated']);

        $weekly = $this->createTransaction($household['id'], [
            'type' => 'income',
            'amountCents' => ExpenseCalculatorLimits::MAX_AMOUNT_CENTS,
            'interval' => 'weekly',
            'frequency' => ExpenseCalculatorLimits::MAX_FREQUENCY,
            'dayOfWeek' => 7,
            'startDate' => '2026-01-05',
            'endDate' => '2026-12-31',
        ]);
        self::assertSame('income', $weekly['type']);
        self::assertSame(ExpenseCalculatorLimits::MAX_AMOUNT_CENTS, $weekly['amountCents']);
        self::assertSame('weekly', $weekly['interval']);
        self::assertSame(ExpenseCalculatorLimits::MAX_FREQUENCY, $weekly['frequency']);
        self::assertSame(7, $weekly['dayOfWeek']);
        self::assertNull($weekly['dayOfMonth']);
        self::assertNull($weekly['month']);

        $annual = $this->createTransaction($household['id'], [
            'amountCents' => 100,
            'interval' => 'annually',
            'frequency' => 2,
            'dayOfMonth' => 29,
            'month' => 2,
            'startDate' => '2024-02-29',
            'endDate' => '2028-02-29',
        ]);
        self::assertSame('annually', $annual['interval']);
        self::assertSame(2, $annual['frequency']);
        self::assertSame(29, $annual['dayOfMonth']);
        self::assertSame(2, $annual['month']);
        self::assertNull($annual['dayOfWeek']);

        $detail = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $household['id'],
        ));
        self::assertSame($household, $detail['calculation']);
        self::assertSame([$annual, $weekly, $once], $detail['transactions']);

        $updatedResponse = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/expense-calculator/calculations/' . $household['id']
            . '/transactions/' . $weekly['id'],
            [
                'amountCents' => 2500,
                'interval' => 'once',
                'startDate' => '2026-05-05',
                'endDate' => '2026-05-06',
            ],
        );
        self::assertSame(HttpStatus::OK, $updatedResponse->getStatus());
        $updated = $this->decode($updatedResponse);
        self::assertSame($weekly['id'], $updated['id']);
        self::assertSame($household['id'], $updated['calculationId']);
        self::assertSame('expense', $updated['type']);
        self::assertSame(2500, $updated['amountCents']);
        self::assertSame('once', $updated['interval']);
        self::assertSame(1, $updated['frequency']);
        self::assertNull($updated['dayOfWeek']);
        self::assertNull($updated['dayOfMonth']);
        self::assertNull($updated['month']);
        self::assertSame('2026-05-05', $updated['startDate']);
        self::assertSame('2026-05-06', $updated['endDate']);

        $detailAfterUpdate = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $household['id'],
        ));
        self::assertSame([$annual, $once, $updated], $detailAfterUpdate['transactions']);

        $deleted = $this->simulateApiRequest(
            HttpMethod::DELETE,
            '/api/expense-calculator/calculations/' . $household['id']
            . '/transactions/' . $once['id'],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        self::assertNull($this->transactionEntityService->findOneById($once['id']));

        $detailAfterDelete = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $household['id'],
        ));
        self::assertSame([$annual, $updated], $detailAfterDelete['transactions']);

        $repeatDelete = $this->simulateApiRequest(
            HttpMethod::DELETE,
            '/api/expense-calculator/calculations/' . $household['id']
            . '/transactions/' . $once['id'],
        );
        self::assertSame(HttpStatus::NOT_FOUND, $repeatDelete->getStatus());
        self::assertNull($repeatDelete->getContent());
    }

    public function testCalculationValidationRejectsInvalidTitlesAndCurrencies(): void
    {
        $this->loginExpenseUser('expense-calculation-validation');

        $invalidPayloads = [
            'missing title' => [],
            'empty title' => ['title' => ''],
            'whitespace title' => ['title' => " \t\n "],
            'title too long' => ['title' => str_repeat('a', ExpenseCalculatorLimits::MAX_TITLE_LENGTH + 1)],
            'unicode title too long' => [
                'title' => str_repeat('ä', ExpenseCalculatorLimits::MAX_TITLE_LENGTH + 1),
            ],
            'non-string title' => ['title' => 123],
            'unsupported currency' => ['title' => 'Budget', 'currency' => 'USD'],
            'lowercase currency' => ['title' => 'Budget', 'currency' => 'eur'],
            'empty currency' => ['title' => 'Budget', 'currency' => ''],
            'non-string currency' => ['title' => 'Budget', 'currency' => 1],
        ];
        foreach ($invalidPayloads as $label => $payload) {
            $response = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/expense-calculator/calculations',
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        self::assertSame([], $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations',
        ))['calculations']);

        $maxTitle = str_repeat('ä', ExpenseCalculatorLimits::MAX_TITLE_LENGTH);
        $response = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/expense-calculator/calculations',
            ['title' => "  $maxTitle  "],
        );
        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        $calculation = $this->decode($response);
        self::assertSame($maxTitle, $calculation['title']);
        self::assertSame('EUR', $calculation['currency']);
    }

    public function testTransactionValidationRejectsMalformedFieldsAndDates(): void
    {
        $this->loginExpenseUser('expense-transaction-validation');
        $calculation = $this->createCalculation(['title' => 'Validation']);

        $without = static function (string $key): array {
            $payload = [
                'amountCents' => 1500,
                'interval' => 'once',
                'startDate' => '2026-01-01',
                'endDate' => '2026-01-01',
            ];
            unset($payload[$key]);
            return $payload;
        };

        $invalidPayloads = [
            'missing amount' => $without('amountCents'),
            'amount zero' => $this->validTransaction(['amountCents' => 0]),
            'amount negative' => $this->validTransaction(['amountCents' => -1]),
            'amount above maximum' => $this->validTransaction([
                'amountCents' => ExpenseCalculatorLimits::MAX_AMOUNT_CENTS + 1,
            ]),
            'amount string' => $this->validTransaction(['amountCents' => '1500']),
            'amount float' => $this->validTransaction(['amountCents' => 1500.0]),
            'amount bool' => $this->validTransaction(['amountCents' => true]),
            'invalid type' => $this->validTransaction(['type' => 'transfer']),
            'empty type' => $this->validTransaction(['type' => '']),
            'non-string type' => $this->validTransaction(['type' => 1]),
            'missing interval' => $without('interval'),
            'invalid interval' => $this->validTransaction(['interval' => 'daily']),
            'empty interval' => $this->validTransaction(['interval' => '']),
            'frequency zero' => $this->validTransaction([
                'interval' => 'weekly',
                'dayOfWeek' => 1,
                'frequency' => 0,
            ]),
            'frequency above maximum' => $this->validTransaction([
                'interval' => 'weekly',
                'dayOfWeek' => 1,
                'frequency' => ExpenseCalculatorLimits::MAX_FREQUENCY + 1,
            ]),
            'frequency string' => $this->validTransaction([
                'interval' => 'weekly',
                'dayOfWeek' => 1,
                'frequency' => '2',
            ]),
            'frequency float' => $this->validTransaction([
                'interval' => 'weekly',
                'dayOfWeek' => 1,
                'frequency' => 1.5,
            ]),
            'weekly day of week zero' => $this->validTransaction([
                'interval' => 'weekly',
                'dayOfWeek' => 0,
            ]),
            'weekly day of week above maximum' => $this->validTransaction([
                'interval' => 'weekly',
                'dayOfWeek' => ExpenseCalculatorLimits::MAX_DAY_OF_WEEK + 1,
            ]),
            'weekly day of week string' => $this->validTransaction([
                'interval' => 'weekly',
                'dayOfWeek' => '1',
            ]),
            'monthly day of month zero' => $this->validTransaction([
                'interval' => 'monthly',
                'dayOfMonth' => 0,
            ]),
            'monthly day of month above maximum' => $this->validTransaction([
                'interval' => 'monthly',
                'dayOfMonth' => ExpenseCalculatorLimits::MAX_DAY_OF_MONTH + 1,
            ]),
            'annual month zero' => $this->validTransaction([
                'interval' => 'annually',
                'month' => 0,
                'dayOfMonth' => 15,
            ]),
            'annual month above maximum' => $this->validTransaction([
                'interval' => 'annually',
                'month' => ExpenseCalculatorLimits::MAX_MONTH + 1,
                'dayOfMonth' => 15,
            ]),
            'missing start date' => $without('startDate'),
            'start date impossible' => $this->validTransaction(['startDate' => '2026-02-29']),
            'start date malformed' => $this->validTransaction(['startDate' => '2026-1-1']),
            'start date slash separated' => $this->validTransaction(['startDate' => '2026/01/01']),
            'start date month thirteen' => $this->validTransaction(['startDate' => '2026-13-01']),
            'start date integer' => $this->validTransaction(['startDate' => 20260101]),
            'missing end date' => $without('endDate'),
            'end date impossible' => $this->validTransaction(['endDate' => '2026-04-31']),
            'end date malformed' => $this->validTransaction(['endDate' => '2026-1-1']),
            'end date before start date' => $this->validTransaction([
                'startDate' => '2026-02-01',
                'endDate' => '2026-01-31',
            ]),
        ];

        foreach ($invalidPayloads as $label => $payload) {
            $response = $this->createTransactionResponse($calculation['id'], $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        self::assertSame([], $this->transactionEntityService->findByCalculationId($calculation['id']));
    }

    public function testTransactionValidationRejectsInvalidRecurrenceCombinations(): void
    {
        $this->loginExpenseUser('expense-recurrence-validation');
        $calculation = $this->createCalculation(['title' => 'Recurrence validation']);

        $invalidPayloads = [
            'once frequency two' => $this->validTransaction(['frequency' => 2]),
            'once with day of week' => $this->validTransaction(['dayOfWeek' => 1]),
            'once with day of month' => $this->validTransaction(['dayOfMonth' => 1]),
            'once with month' => $this->validTransaction(['month' => 1]),
            'weekly missing day of week' => $this->validTransaction(['interval' => 'weekly']),
            'weekly with day of month' => $this->validTransaction([
                'interval' => 'weekly',
                'dayOfWeek' => 1,
                'dayOfMonth' => 1,
            ]),
            'weekly with month' => $this->validTransaction([
                'interval' => 'weekly',
                'dayOfWeek' => 1,
                'month' => 1,
            ]),
            'monthly missing day of month' => $this->validTransaction(['interval' => 'monthly']),
            'monthly with day of week' => $this->validTransaction([
                'interval' => 'monthly',
                'dayOfMonth' => 15,
                'dayOfWeek' => 1,
            ]),
            'monthly with month' => $this->validTransaction([
                'interval' => 'monthly',
                'dayOfMonth' => 15,
                'month' => 1,
            ]),
            'annual missing month' => $this->validTransaction([
                'interval' => 'annually',
                'dayOfMonth' => 15,
            ]),
            'annual missing day of month' => $this->validTransaction([
                'interval' => 'annually',
                'month' => 6,
            ]),
            'annual with day of week' => $this->validTransaction([
                'interval' => 'annually',
                'month' => 6,
                'dayOfMonth' => 15,
                'dayOfWeek' => 1,
            ]),
            'annual February 30' => $this->validTransaction([
                'interval' => 'annually',
                'month' => 2,
                'dayOfMonth' => 30,
            ]),
            'annual April 31' => $this->validTransaction([
                'interval' => 'annually',
                'month' => 4,
                'dayOfMonth' => 31,
            ]),
        ];

        foreach ($invalidPayloads as $label => $payload) {
            $response = $this->createTransactionResponse($calculation['id'], $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
        self::assertSame([], $this->transactionEntityService->findByCalculationId($calculation['id']));
    }

    public function testInvalidPatchReturnsBadRequestAndLeavesStoredTransactionUnchanged(): void
    {
        $this->loginExpenseUser('expense-invalid-patch');
        $calculation = $this->createCalculation(['title' => 'Invalid patch']);
        $transaction = $this->createTransaction($calculation['id'], [
            'amountCents' => 1500,
            'startDate' => '2026-01-10',
            'endDate' => '2026-01-20',
        ]);

        $path = '/api/expense-calculator/calculations/' . $calculation['id']
            . '/transactions/' . $transaction['id'];
        foreach ([
            $this->validTransaction([
                'amountCents' => 0,
            ]),
            $this->validTransaction([
                'interval' => 'weekly',
                'frequency' => 2,
                'dayOfWeek' => 1,
                'startDate' => '2026-02-01',
                'endDate' => '2026-01-31',
            ]),
        ] as $payload) {
            $response = $this->simulateApiRequest(HttpMethod::PATCH, $path, $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
            self::assertNull($response->getContent());
        }

        $detail = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $calculation['id'],
        ));
        self::assertSame([$transaction], $detail['transactions']);
    }

    public function testSummaryValidationRejectsInvalidAndIrrelevantPeriodParameters(): void
    {
        $this->loginExpenseUser('expense-summary-validation');
        $calculation = $this->createCalculation(['title' => 'Summary validation']);
        $path = '/api/expense-calculator/calculations/' . $calculation['id'] . '/summary';

        $invalidQueries = [
            'missing view' => ['year' => '2026'],
            'invalid view' => ['view' => 'quarterly', 'year' => '2026'],
            'empty view' => ['view' => '', 'year' => '2026'],
            'missing year' => ['view' => 'annual'],
            'year zero' => ['view' => 'annual', 'year' => '0'],
            'year above maximum' => ['view' => 'annual', 'year' => '10000'],
            'year nonnumeric' => ['view' => 'annual', 'year' => 'abc'],
            'year decimal' => ['view' => 'annual', 'year' => '2026.5'],
            'monthly missing month' => ['view' => 'monthly', 'year' => '2026'],
            'monthly month zero' => ['view' => 'monthly', 'year' => '2026', 'month' => '0'],
            'monthly month above maximum' => [
                'view' => 'monthly',
                'year' => '2026',
                'month' => '13',
            ],
            'monthly month nonnumeric' => [
                'view' => 'monthly',
                'year' => '2026',
                'month' => 'jan',
            ],
            'monthly with week' => [
                'view' => 'monthly',
                'year' => '2026',
                'month' => '1',
                'week' => '1',
            ],
            'weekly missing week' => ['view' => 'weekly', 'year' => '2026'],
            'weekly week zero' => ['view' => 'weekly', 'year' => '2026', 'week' => '0'],
            'weekly week above maximum' => ['view' => 'weekly', 'year' => '2026', 'week' => '54'],
            'weekly week nonnumeric' => ['view' => 'weekly', 'year' => '2026', 'week' => 'x'],
            'weekly CW53 in fifty-two week year' => [
                'view' => 'weekly',
                'year' => '2025',
                'week' => '53',
            ],
            'weekly with month' => [
                'view' => 'weekly',
                'year' => '2026',
                'week' => '1',
                'month' => '1',
            ],
            'annual with month' => ['view' => 'annual', 'year' => '2026', 'month' => '1'],
            'annual with week' => ['view' => 'annual', 'year' => '2026', 'week' => '1'],
            'annual with month and week' => [
                'view' => 'annual',
                'year' => '2026',
                'month' => '1',
                'week' => '1',
            ],
        ];
        foreach ($invalidQueries as $label => $query) {
            $response = $this->simulateApiRequest(HttpMethod::GET, $path, $query);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }

        $weekly53 = $this->simulateApiRequest(
            HttpMethod::GET,
            $path,
            ['view' => 'weekly', 'year' => '2026', 'week' => '53'],
        );
        self::assertSame(HttpStatus::OK, $weekly53->getStatus());
        $weeklySummary = $this->decode($weekly53);
        self::assertSame('weekly', $weeklySummary['view']);
        self::assertSame(2026, $weeklySummary['periods'][0]['isoYear']);
        self::assertSame(53, $weeklySummary['periods'][0]['weekNumber']);
        self::assertSame('2026-12-28', $weeklySummary['periods'][0]['startDate']);
        self::assertSame('2027-01-03', $weeklySummary['periods'][0]['endDate']);

        $monthlyLeap = $this->simulateApiRequest(
            HttpMethod::GET,
            $path,
            ['view' => 'monthly', 'year' => '2024', 'month' => '2'],
        );
        self::assertSame(HttpStatus::OK, $monthlyLeap->getStatus());
        self::assertSame('2024-02-29', $this->decode($monthlyLeap)['periods'][0]['endDate']);

        $annual52 = $this->simulateApiRequest(
            HttpMethod::GET,
            $path,
            ['view' => 'annual', 'year' => '2025'],
        );
        self::assertSame(HttpStatus::OK, $annual52->getStatus());
        self::assertCount(52, $this->decode($annual52)['periods']);
    }

    public function testSummaryComputesOccurrencesAndTotalsWithoutPersistingRows(): void
    {
        $ownerId = $this->loginExpenseUser('expense-summary');
        $calculation = $this->createCalculation(['title' => 'Summary budget']);
        $calculationId = $calculation['id'];

        $income = $this->createTransaction($calculationId, [
            'type' => 'income',
            'amountCents' => 5000,
            'interval' => 'once',
            'startDate' => '2026-01-01',
            'endDate' => '2026-01-01',
        ]);
        $weekly = $this->createTransaction($calculationId, [
            'amountCents' => 1500,
            'interval' => 'weekly',
            'frequency' => 1,
            'dayOfWeek' => 1,
            'startDate' => '2026-01-05',
            'endDate' => '2026-01-26',
        ]);
        $monthly = $this->createTransaction($calculationId, [
            'amountCents' => 2000,
            'interval' => 'monthly',
            'frequency' => 1,
            'dayOfMonth' => 31,
            'startDate' => '2026-01-31',
            'endDate' => '2026-01-31',
        ]);

        $calculationCountBefore = count($this->calculationEntityService->findByOwnerId($ownerId));
        $transactionCountBefore = count($this->transactionEntityService->findByCalculationId($calculationId));
        self::assertSame(1, $calculationCountBefore);
        self::assertSame(3, $transactionCountBefore);

        $summaryPath = '/api/expense-calculator/calculations/' . $calculationId . '/summary';

        $monthlyResponse = $this->simulateApiRequest(
            HttpMethod::GET,
            $summaryPath,
            ['view' => 'monthly', 'year' => '2026', 'month' => '1'],
        );
        self::assertSame(HttpStatus::OK, $monthlyResponse->getStatus());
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
                                'transactionId' => $income['id'],
                                'date' => '2026-01-01',
                                'type' => 'income',
                                'amountCents' => 5000,
                            ],
                            [
                                'transactionId' => $weekly['id'],
                                'date' => '2026-01-05',
                                'type' => 'expense',
                                'amountCents' => 1500,
                            ],
                            [
                                'transactionId' => $weekly['id'],
                                'date' => '2026-01-12',
                                'type' => 'expense',
                                'amountCents' => 1500,
                            ],
                            [
                                'transactionId' => $weekly['id'],
                                'date' => '2026-01-19',
                                'type' => 'expense',
                                'amountCents' => 1500,
                            ],
                            [
                                'transactionId' => $weekly['id'],
                                'date' => '2026-01-26',
                                'type' => 'expense',
                                'amountCents' => 1500,
                            ],
                            [
                                'transactionId' => $monthly['id'],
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
            $this->decode($monthlyResponse),
        );

        $weeklyResponse = $this->simulateApiRequest(
            HttpMethod::GET,
            $summaryPath,
            ['view' => 'weekly', 'year' => '2026', 'week' => '2'],
        );
        self::assertSame(HttpStatus::OK, $weeklyResponse->getStatus());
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
                                'transactionId' => $weekly['id'],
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
            $this->decode($weeklyResponse),
        );

        $annualResponse = $this->simulateApiRequest(
            HttpMethod::GET,
            $summaryPath,
            ['view' => 'annual', 'year' => '2026'],
        );
        self::assertSame(HttpStatus::OK, $annualResponse->getStatus());
        $annual = $this->decode($annualResponse);
        self::assertSame('annual', $annual['view']);
        self::assertCount(53, $annual['periods']);
        self::assertSame(
            ['isoYear', 'weekNumber', 'startDate', 'endDate', 'occurrences'],
            array_keys($annual['periods'][0]),
        );
        self::assertSame(6, array_sum(array_map(
            static fn(array $period): int => count($period['occurrences']),
            $annual['periods'],
        )));
        self::assertSame(
            ['incomeCents' => 5000, 'expenseCents' => 8000, 'netCents' => -3000],
            $annual['total'],
        );

        self::assertSame(
            $calculationCountBefore,
            count($this->calculationEntityService->findByOwnerId($ownerId)),
        );
        self::assertSame(
            $transactionCountBefore,
            count($this->transactionEntityService->findByCalculationId($calculationId)),
        );
        $detail = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $calculationId,
        ));
        self::assertSame([$income, $weekly, $monthly], $detail['transactions']);
    }

    public function testMalformedUnknownForeignAndMismatchedIdsReturnEmptyNotFound(): void
    {
        $ownerId = $this->loginExpenseUser('expense-ids-owner');
        $firstCalculation = $this->createCalculation(['title' => 'First']);
        $secondCalculation = $this->createCalculation(['title' => 'Second']);
        $firstTransaction = $this->createTransaction($firstCalculation['id']);
        $secondTransaction = $this->createTransaction($secondCalculation['id'], ['amountCents' => 2500]);

        $malformedIds = ['abc', '0', '000', '-1', '1.5', str_repeat('9', 20)];
        $validSummary = ['view' => 'annual', 'year' => '2026'];
        $validReplacement = $this->validTransaction(['amountCents' => 9999]);

        foreach ($malformedIds as $badId) {
            $responses = [
                'get calculation' => $this->simulateApiRequest(
                    HttpMethod::GET,
                    '/api/expense-calculator/calculations/' . $badId,
                ),
                'get summary' => $this->simulateApiRequest(
                    HttpMethod::GET,
                    '/api/expense-calculator/calculations/' . $badId . '/summary',
                    $validSummary,
                ),
                'create transaction' => $this->simulateApiRequest(
                    HttpMethod::POST,
                    '/api/expense-calculator/calculations/' . $badId . '/transactions',
                    $validReplacement,
                ),
                'update transaction with bad calculation' => $this->simulateApiRequest(
                    HttpMethod::PATCH,
                    '/api/expense-calculator/calculations/' . $badId
                    . '/transactions/' . $firstTransaction['id'],
                    $validReplacement,
                ),
                'delete transaction with bad calculation' => $this->simulateApiRequest(
                    HttpMethod::DELETE,
                    '/api/expense-calculator/calculations/' . $badId
                    . '/transactions/' . $firstTransaction['id'],
                ),
                'update transaction with bad transaction' => $this->simulateApiRequest(
                    HttpMethod::PATCH,
                    '/api/expense-calculator/calculations/' . $firstCalculation['id']
                    . '/transactions/' . $badId,
                    $validReplacement,
                ),
                'delete transaction with bad transaction' => $this->simulateApiRequest(
                    HttpMethod::DELETE,
                    '/api/expense-calculator/calculations/' . $firstCalculation['id']
                    . '/transactions/' . $badId,
                ),
            ];
            foreach ($responses as $label => $response) {
                self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus(), "$label ($badId)");
                self::assertNull($response->getContent(), "$label ($badId)");
            }
        }

        $unknownId = 999_999;
        foreach ([
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/expense-calculator/calculations/' . $unknownId,
            ),
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/expense-calculator/calculations/' . $unknownId . '/summary',
                $validSummary,
            ),
            $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/expense-calculator/calculations/' . $unknownId . '/transactions',
                $validReplacement,
            ),
            $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/expense-calculator/calculations/' . $unknownId
                . '/transactions/' . $firstTransaction['id'],
                $validReplacement,
            ),
            $this->simulateApiRequest(
                HttpMethod::DELETE,
                '/api/expense-calculator/calculations/' . $unknownId
                . '/transactions/' . $firstTransaction['id'],
            ),
            $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/expense-calculator/calculations/' . $firstCalculation['id']
                . '/transactions/' . $unknownId,
                $validReplacement,
            ),
            $this->simulateApiRequest(
                HttpMethod::DELETE,
                '/api/expense-calculator/calculations/' . $firstCalculation['id']
                . '/transactions/' . $unknownId,
            ),
        ] as $response) {
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
            self::assertNull($response->getContent());
        }

        $mismatches = [
            $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/expense-calculator/calculations/' . $secondCalculation['id']
                . '/transactions/' . $firstTransaction['id'],
                $validReplacement,
            ),
            $this->simulateApiRequest(
                HttpMethod::DELETE,
                '/api/expense-calculator/calculations/' . $secondCalculation['id']
                . '/transactions/' . $firstTransaction['id'],
            ),
            $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/expense-calculator/calculations/' . $firstCalculation['id']
                . '/transactions/' . $secondTransaction['id'],
                $validReplacement,
            ),
            $this->simulateApiRequest(
                HttpMethod::DELETE,
                '/api/expense-calculator/calculations/' . $firstCalculation['id']
                . '/transactions/' . $secondTransaction['id'],
            ),
        ];
        foreach ($mismatches as $response) {
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
            self::assertNull($response->getContent());
        }

        $this->loginExpenseUser('expense-ids-foreign');
        $foreignCalculation = $this->createCalculation(['title' => 'Foreign']);
        $foreignTransaction = $this->createTransaction($foreignCalculation['id'], ['amountCents' => 3000]);

        $foreignAttempts = [
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/expense-calculator/calculations/' . $firstCalculation['id'],
            ),
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/expense-calculator/calculations/' . $firstCalculation['id'] . '/summary',
                $validSummary,
            ),
            $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/expense-calculator/calculations/' . $firstCalculation['id'] . '/transactions',
                $validReplacement,
            ),
            $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/expense-calculator/calculations/' . $firstCalculation['id']
                . '/transactions/' . $firstTransaction['id'],
                $validReplacement,
            ),
            $this->simulateApiRequest(
                HttpMethod::DELETE,
                '/api/expense-calculator/calculations/' . $firstCalculation['id']
                . '/transactions/' . $firstTransaction['id'],
            ),
        ];
        foreach ($foreignAttempts as $response) {
            self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
            self::assertNull($response->getContent());
        }

        self::assertSame($foreignTransaction, $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/expense-calculator/calculations/' . $foreignCalculation['id'],
        ))['transactions'][0]);
        self::assertNotNull($this->transactionEntityService->findOneById($firstTransaction['id']));
        self::assertNotNull($this->transactionEntityService->findOneById($secondTransaction['id']));
        self::assertNotNull($this->transactionEntityService->findOneById($foreignTransaction['id']));
        self::assertSame(1500, $this->transactionEntityService->findOneById($firstTransaction['id'])?->getAmountCents());
    }

    private function loginExpenseUser(string $prefix): int
    {
        $this->loginUser($prefix . '-' . bin2hex(random_bytes(4)), 'Expense Calculator User');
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
        $response = $this->createTransactionResponse($calculationId, $this->validTransaction($overrides));
        self::assertSame(HttpStatus::CREATED, $response->getStatus());
        return $this->decode($response);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createTransactionResponse(int $calculationId, array $payload): Response
    {
        return $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/expense-calculator/calculations/' . $calculationId . '/transactions',
            $payload,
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
