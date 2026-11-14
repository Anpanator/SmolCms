<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SmolCms\Service\Core\CliCommand\InitializeDatabaseExecutor;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class InitializeDatabaseExecutorUnsupportedDriverTest extends SimpleTestCase
{
    #[Mock(PDO::class)]
    private PDO|MockObject $pdo;

    #[Stub(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    public function testExecute_rejectsNonSqliteDrivers(): void
    {
        $this->pdo
            ->expects($this->once())
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn('mysql');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported database driver: mysql');
        (new InitializeDatabaseExecutor($this->pdo, $this->fileSystemAccessService))->execute([], true);
    }
}
