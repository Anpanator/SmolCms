<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\ContextKey;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\ApplicationCore;
use SmolCms\Service\Core\CliCommandHandler;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\RequestInput;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\TestLogFiles;

class ApplicationCoreTest extends FunctionalTestCase
{
    #[Autowire]
    private ApplicationCore $applicationCore;

    #[Autowire]
    private CliCommandHandler $cliCommandHandler;

    #[Autowire]
    private ContextService $contextService;

    #[Autowire]
    private RequestInput $requestInput;

    public function testSimulateRequest_returnsNotFoundForUnknownPath(): void
    {
        $response = $this->simulateRequest($this->createRequest('/does-not-exist', HttpMethod::GET));

        self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
    }

    public function testSimulateRequest_returnsMethodNotAllowedWithAllowHeaderForKnownPath(): void
    {
        $response = $this->simulateRequest($this->createRequest('/login', HttpMethod::PUT));

        self::assertSame(HttpStatus::METHOD_NOT_ALLOWED, $response->getStatus());
        self::assertSame('GET, POST', $response->getHeaders()[HttpHeader::ALLOW->value]);
        self::assertNull($response->getContent());
    }

    public function testSimulateRequest_returnsMethodNotAllowedForPatch(): void
    {
        $response = $this->simulateRequest($this->createRequest('/login', HttpMethod::PATCH));

        self::assertSame(HttpStatus::METHOD_NOT_ALLOWED, $response->getStatus());
        self::assertSame('GET, POST', $response->getHeaders()[HttpHeader::ALLOW->value]);
    }

    public function testSimulateRequest_generatesANewRequestIdForEveryRequest(): void
    {
        $testContextService = self::testContextService();
        $testContextService->resetRequestIdAssignments();

        $this->simulateRequest($this->createRequest('/healthz', HttpMethod::GET));
        $firstRequestId = $this->contextService->getContext(ContextKey::REQUEST_ID);
        self::assertSame(1, $testContextService->getRequestIdAssignments());

        $this->simulateRequest($this->createRequest('/healthz', HttpMethod::GET));
        $secondRequestId = $this->contextService->getContext(ContextKey::REQUEST_ID);
        self::assertSame(2, $testContextService->getRequestIdAssignments());

        self::assertIsString($firstRequestId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $firstRequestId);
        self::assertIsString($secondRequestId);
        self::assertNotSame($firstRequestId, $secondRequestId);
    }

    public function testSimulateRequestReusesAnExistingRequestId(): void
    {
        $requestId = str_repeat('a', 32);
        $this->contextService->setContext(ContextKey::REQUEST_ID, $requestId);
        $testContextService = self::testContextService();
        $testContextService->resetRequestIdAssignments();

        $response = $this->applicationCore->simulateRequest(
            $this->createRequest('/does-not-exist', HttpMethod::GET),
        );

        self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
        self::assertSame(0, $testContextService->getRequestIdAssignments());
        self::assertSame($requestId, $this->contextService->getContext(ContextKey::REQUEST_ID));
        $errorLog = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($errorLog);
        self::assertSame(1, substr_count($errorLog, "request_id=$requestId"));
    }

    public function testRunCgiGeneratesOneRequestIdAndUsesItInTheLog(): void
    {
        $this->contextService->setContext(ContextKey::REQUEST_ID, null);
        $testContextService = self::testContextService();
        $testContextService->resetRequestIdAssignments();

        $output = $this->runCgi('/does-not-exist');

        self::assertSame('', $output);
        self::assertSame(1, $testContextService->getRequestIdAssignments());
        $requestId = $this->contextService->getContext(ContextKey::REQUEST_ID);
        self::assertIsString($requestId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $requestId);
        $errorLog = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($errorLog);
        self::assertSame(1, substr_count($errorLog, "request_id=$requestId"));
        self::assertStringContainsString('HTTP 404 GET /does-not-exist', $errorLog);
    }

    public function testRunCgiGeneratesARequestIdForRequestConstructionFailures(): void
    {
        $this->contextService->setContext(ContextKey::REQUEST_ID, null);
        $testContextService = self::testContextService();
        $testContextService->resetRequestIdAssignments();

        $output = $this->runCgi('/does-not-exist', host: 'evil.example');

        self::assertSame('', $output);
        self::assertSame(1, $testContextService->getRequestIdAssignments());
        $requestId = $this->contextService->getContext(ContextKey::REQUEST_ID);
        self::assertIsString($requestId);
        $infoLog = file_get_contents(TestLogFiles::getInfoLogFilePath());
        self::assertIsString($infoLog);
        self::assertSame(1, substr_count($infoLog, "request_id=$requestId"));
        self::assertStringContainsString('Host is not allowed.', $infoLog);
    }

    public function testRunCgiKeepsTheStartupRequestIdWhileHandling(): void
    {
        $requestId = str_repeat('b', 32);
        $this->contextService->setContext(ContextKey::REQUEST_ID, $requestId);
        $testContextService = self::testContextService();
        $testContextService->resetRequestIdAssignments();

        $this->runCgi('/does-not-exist');

        self::assertSame(0, $testContextService->getRequestIdAssignments());
        self::assertSame($requestId, $this->contextService->getContext(ContextKey::REQUEST_ID));
        $errorLog = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($errorLog);
        self::assertSame(1, substr_count($errorLog, "request_id=$requestId"));
    }

    public function testRunCliReturnsZeroForASuccessfulCommandWithoutExiting(): void
    {
        self::setCliModeTest(true);
        $this->withArgv(['app.php', '--generate-migration'], function (): void {
            $this->expectOutputString(
                "Usage: --generate-migration \"<description>\"\n"
                . "The description will be used as part of the migration filename.\n"
            );
            self::assertSame(0, $this->applicationCore->runCli());
        });
    }

    public function testRunCliReturnsNonZeroForAFailingCommandWithoutExiting(): void
    {
        self::setCliModeTest(true);
        $messages = [];
        $this->cliCommandHandler->setErrorWriter(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });
        $missingBackup = ROOT_DIR . '/private/init/missing-restore-' . bin2hex(random_bytes(4)) . '.sq3';

        $this->withArgv(['app.php', '--restore', $missingBackup], function (): void {
            self::assertSame(1, $this->applicationCore->runCli());
        });

        self::assertCount(1, $messages);
        self::assertStringContainsString('--restore failed:', $messages[0]);
    }

    public function testRunCliReturnsNullOutsideCliMode(): void
    {
        self::setCliModeTest(false);

        $this->withArgv(['app.php', '--generate-migration'], function (): void {
            self::assertNull($this->applicationCore->runCli());
        });
    }

    private function runCgi(
        string $path,
        string $method = HttpMethod::GET->value,
        string $host = 'localhost',
    ): string {
        $requestInput = $this->requestInput;
        $originalServer = $requestInput->getServer();
        $originalCookies = $requestInput->getCookies();
        $originalQuery = $requestInput->getQueryParameters();
        $originalPost = $requestInput->getPostParameters();
        $originalFiles = $requestInput->getFiles();
        try {
            $requestInput->replace(
                server: [
                    'HTTP_HOST' => $host,
                    'REQUEST_URI' => $path,
                    'REQUEST_METHOD' => $method,
                ],
                cookies: [],
                queryParameters: [],
                postParameters: [],
                files: [],
            );

            ob_start();
            try {
                $this->applicationCore->runCgi();
            } finally {
                $output = ob_get_clean();
            }
        } finally {
            $requestInput->replace(
                server: $originalServer,
                cookies: $originalCookies,
                queryParameters: $originalQuery,
                postParameters: $originalPost,
                files: $originalFiles,
            );
        }

        self::assertIsString($output);
        return $output;
    }

    /**
     * @param list<string> $argv
     */
    private function withArgv(array $argv, callable $callback): void
    {
        $hadArgv = array_key_exists('argv', $GLOBALS);
        $originalArgv = $GLOBALS['argv'] ?? null;
        $GLOBALS['argv'] = $argv;
        try {
            $callback();
        } finally {
            if ($hadArgv) {
                $GLOBALS['argv'] = $originalArgv;
            } else {
                unset($GLOBALS['argv']);
            }
        }
    }

    private function createRequest(string $path, HttpMethod $method): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: $path),
            method: $method,
        );
    }
}
