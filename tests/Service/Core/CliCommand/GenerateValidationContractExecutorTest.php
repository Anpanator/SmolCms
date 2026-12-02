<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Core\CliCommand\GenerateValidationContractExecutor;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\Service\Validation\ValidationContract;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class GenerateValidationContractExecutorTest extends SimpleTestCase
{
    private const string MODULE_PATH = ROOT_DIR . '/public/js/validationContract.js';

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    private GenerateValidationContractExecutor $executor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->executor = new GenerateValidationContractExecutor($this->fileSystemAccessService, new ValidationContract());
    }

    public function testHandlesTheGenerateValidationContractFlag(): void
    {
        $this->fileSystemAccessService
            ->expects($this->never())
            ->method('writeFile');

        self::assertSame(CliCommandFlag::GENERATE_VALIDATION_CONTRACT, $this->executor->handles());
        self::assertStringContainsString('validationContract.js', $this->executor->helptext());
    }

    public function testExecuteWritesTheGeneratedModuleOverTheExistingOne(): void
    {
        $this->fileSystemAccessService
            ->expects($this->once())
            ->method('writeFile')
            ->with(self::MODULE_PATH, (new ValidationContract())->toModuleSource())
            ->seal();

        $this->expectOutputString('Wrote ' . self::MODULE_PATH . "\n");
        $this->executor->execute([]);
    }
}
