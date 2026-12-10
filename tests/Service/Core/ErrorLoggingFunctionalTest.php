<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\LoggingService;
use SmolCms\TestUtils\FunctionalTestCase;

class ErrorLoggingFunctionalTest extends FunctionalTestCase
{
    private static string $infoLogPath;
    private static string $errorLogPath;

    public static function setUpBeforeClass(): void
    {
        self::$infoLogPath = ROOT_DIR . '/private/init/functional-logging-info-' . bin2hex(random_bytes(8)) . '.log';
        self::$errorLogPath = ROOT_DIR . '/private/init/functional-logging-error-' . bin2hex(random_bytes(8)) . '.log';
        parent::setUpBeforeClass();
        self::registerTestServices(new Service(
            identifier: LoggingService::class,
            parameters: [
                'infoLogFilePath' => self::$infoLogPath,
                'errorLogFilePath' => self::$errorLogPath,
                'contextService' => ContextService::class,
            ],
        ));
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$infoLogPath, self::$errorLogPath] as $logPath) {
            if (is_file($logPath)) {
                unlink($logPath);
            }
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        file_put_contents(self::$infoLogPath, '');
        file_put_contents(self::$errorLogPath, '');
    }

    public function testFailedLoginValidationProducesOneInfoLogLineWithoutATrace(): void
    {
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: [],
        ));

        self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus());
        self::assertNull($response->getContent());

        $infoLog = file_get_contents(self::$infoLogPath);
        self::assertIsString($infoLog);
        $lines = $this->readLogLines($infoLog);
        self::assertCount(1, $lines);
        self::assertStringContainsString('[INFO]', $lines[0]);
        self::assertStringContainsString('HTTP 400', $lines[0]);
        self::assertStringContainsString('BadRequestException', $lines[0]);
        self::assertStringContainsString('2 validation errors', $lines[0]);
        self::assertStringContainsString('loginName', $lines[0]);
        self::assertStringContainsString('password', $lines[0]);
        self::assertStringNotContainsString('Trace:', $lines[0]);
        self::assertStringNotContainsString('Array', $lines[0]);
        self::assertSame('', file_get_contents(self::$errorLogPath));
    }

    public function testUnmatchedRouteLogsOneWarningLineWithoutATrace(): void
    {
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/does-not-exist'),
            method: HttpMethod::GET,
        ));

        self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
        self::assertSame('', file_get_contents(self::$infoLogPath));
        $errorLog = file_get_contents(self::$errorLogPath);
        self::assertIsString($errorLog);
        $lines = $this->readLogLines($errorLog);
        self::assertCount(1, $lines);
        self::assertStringContainsString('[WARNING]', $lines[0]);
        self::assertStringContainsString('HTTP 404 GET /does-not-exist', $lines[0]);
        self::assertStringNotContainsString('Trace:', $lines[0]);
    }

    public function testMethodNotAllowedLogsOneWarningLineWithoutATrace(): void
    {
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::PUT,
        ));

        self::assertSame(HttpStatus::METHOD_NOT_ALLOWED, $response->getStatus());
        self::assertSame('', file_get_contents(self::$infoLogPath));
        $errorLog = file_get_contents(self::$errorLogPath);
        self::assertIsString($errorLog);
        $lines = $this->readLogLines($errorLog);
        self::assertCount(1, $lines);
        self::assertStringContainsString('[WARNING]', $lines[0]);
        self::assertStringContainsString('HTTP 405 PUT /login', $lines[0]);
        self::assertStringNotContainsString('Trace:', $lines[0]);
    }

    public function testFailedAuthenticationLogsOneInfoLineWithoutATrace(): void
    {
        $loginName = 'failed-login-logging-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Failed Login Logging');

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
            method: HttpMethod::POST,
            postParams: ['loginName' => $loginName, 'password' => 'wrong-password-123'],
            clientAddress: '198.51.100.30',
        ));

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        self::assertSame('', file_get_contents(self::$errorLogPath));
        $infoLog = file_get_contents(self::$infoLogPath);
        self::assertIsString($infoLog);
        $lines = $this->readLogLines($infoLog);
        self::assertCount(1, $lines);
        self::assertStringContainsString('[INFO]', $lines[0]);
        self::assertStringContainsString('HTTP 401 POST /login', $lines[0]);
        self::assertStringNotContainsString('Trace:', $lines[0]);
    }

    /** @return list<string> */
    private function readLogLines(string $log): array
    {
        self::assertStringEndsWith(PHP_EOL, $log);
        return explode(PHP_EOL, substr($log, 0, -strlen(PHP_EOL)));
    }
}
