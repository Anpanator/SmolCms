<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use DateTime;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Persistence\AuditLogEntity;
use SmolCms\Data\Persistence\GlobalSettingEntity;
use SmolCms\Service\Core\ApplicationCore;
use SmolCms\Service\Core\CliCommandHandler;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\GlobalSettingsService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\TestLogFiles;

class AuditLogCleanupCliTest extends FunctionalTestCase
{
    #[Autowire]
    private ApplicationCore $applicationCore;

    #[Autowire]
    private CliCommandHandler $cliCommandHandler;

    #[Autowire]
    private AuditLogService $auditLogService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private GlobalSettingsService $globalSettingsService;

    public function testHelpListsTheCleanupCommand(): void
    {
        $result = $this->runCli(['app.php']);

        self::assertSame(0, $result['code']);
        self::assertSame([], $result['errors']);
        self::assertStringContainsString('--cleanup-audit-log', $result['output']);
        self::assertStringContainsString(
            'Delete audit log entries older than the configured retention.',
            $result['output'],
        );
    }

    public function testCommandDeletesOldEntriesReportsCountAndIsIdempotent(): void
    {
        $this->seedEntry('2000-01-01 00:00:00', 'old-entry');
        $this->seedEntry('2026-12-24 11:59:59', 'recent-entry');

        $first = $this->runCli(['app.php', '--cleanup-audit-log']);

        self::assertSame(0, $first['code']);
        self::assertSame([], $first['errors']);
        self::assertMatchesRegularExpression(
            '/^Deleted 1 audit log entry\(s\) older than \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} '
            . '\(retention: 3 month\(s\)\)\.\n$/',
            $first['output'],
        );
        self::assertSame(['recent-entry'], $this->entryContexts());
        $infoLog = file_get_contents(TestLogFiles::getInfoLogFilePath());
        self::assertIsString($infoLog);
        self::assertStringContainsString(
            'Audit log cleanup: Deleted 1 audit log entry(s) older than',
            $infoLog,
        );

        $second = $this->runCli(['app.php', '--cleanup-audit-log']);

        self::assertSame(0, $second['code']);
        self::assertStringStartsWith('Deleted 0 audit log entry(s) older than ', $second['output']);
        self::assertSame(['recent-entry'], $this->entryContexts());
    }

    public function testCommandFailureReturnsNonZeroLogsAndKeepsEntries(): void
    {
        $this->seedEntry('2000-01-01 00:00:00', 'must-remain');
        $this->globalSettingsService->saveAsNew(new GlobalSettingEntity(
            id: null,
            settingKey: 'audit_log_retention_months',
            settingValue: 'not-a-number',
        ));

        $result = $this->runCli(['app.php', '--cleanup-audit-log']);

        self::assertSame(1, $result['code']);
        self::assertSame('', $result['output']);
        self::assertCount(1, $result['errors']);
        self::assertStringContainsString('--cleanup-audit-log failed:', $result['errors'][0]);
        self::assertStringContainsString('Invalid audit log retention setting:', $result['errors'][0]);
        self::assertSame(['must-remain'], $this->entryContexts());
        $errorLog = file_get_contents(TestLogFiles::getErrorLogFilePath());
        self::assertIsString($errorLog);
        self::assertStringContainsString(
            'Audit log cleanup failed with InvalidArgumentException:',
            $errorLog,
        );
    }

    private function seedEntry(string $created, string $context): void
    {
        $this->auditLogService->saveAsNew(new AuditLogEntity(
            id: null,
            userId: null,
            actionType: AuditActionType::LOGIN_FAILED,
            context: $context,
            created: new DateTime($created),
        ));
    }

    /** @return list<string> */
    private function entryContexts(): array
    {
        return array_column($this->auditLogQueryService->getEntries(1, '')['entries'], 'context');
    }

    /**
     * @param list<string> $argv
     * @return array{code: int|null, output: string, errors: list<string>}
     */
    private function runCli(array $argv): array
    {
        $hadArgv = array_key_exists('argv', $GLOBALS);
        $originalArgv = $GLOBALS['argv'] ?? null;
        $GLOBALS['argv'] = $argv;
        self::setCliModeTest(true);
        $errors = [];
        $this->cliCommandHandler->setErrorWriter(static function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        ob_start();
        try {
            $code = $this->applicationCore->runCli();
        } finally {
            $output = ob_get_clean();
            self::setCliModeTest(false);
            if ($hadArgv) {
                $GLOBALS['argv'] = $originalArgv;
            } else {
                unset($GLOBALS['argv']);
            }
        }

        self::assertIsString($output);
        return ['code' => $code, 'output' => $output, 'errors' => $errors];
    }
}
