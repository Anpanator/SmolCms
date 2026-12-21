<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Audit\AuditActionLabelContract;
use SmolCms\Service\Core\CliCommand\GenerateAuditActionLabelsExecutor;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class GenerateAuditActionLabelsExecutorTest extends SimpleTestCase
{
    private const string MODULE_PATH = ROOT_DIR . '/public/js/auditActionLabels.js';

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    private GenerateAuditActionLabelsExecutor $executor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->executor = new GenerateAuditActionLabelsExecutor(
            $this->fileSystemAccessService,
            new AuditActionLabelContract(),
        );
    }

    public function testHandlesTheGenerateAuditActionLabelsFlag(): void
    {
        $this->fileSystemAccessService
            ->expects($this->never())
            ->method('writeFile');

        self::assertSame(CliCommandFlag::GENERATE_AUDIT_ACTION_LABELS, $this->executor->handles());
        self::assertStringContainsString('auditActionLabels.js', $this->executor->helptext());
    }

    public function testExecuteWritesTheGeneratedModuleOverTheExistingOne(): void
    {
        $this->fileSystemAccessService
            ->expects($this->once())
            ->method('writeFile')
            ->with(self::MODULE_PATH, (new AuditActionLabelContract())->toModuleSource())
            ->seal();

        $this->expectOutputString('Wrote ' . self::MODULE_PATH . "\n");
        $this->executor->execute([]);
    }
}
