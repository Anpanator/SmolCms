<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Service\Core\CliCommand\ProjectCleanupExecutor;
use SmolCms\Service\Project\ProjectCleanupService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ProjectCleanupExecutorTest extends SimpleTestCase
{
    #[Mock(ProjectCleanupService::class)]
    private ProjectCleanupService|MockObject $cleanupService;

    private ProjectCleanupExecutor $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testee = new ProjectCleanupExecutor($this->cleanupService);
    }

    public function testExecuteDeletesRequestedWholeUnitsWithoutConfirmation(): void
    {
        $this->cleanupService
            ->expects(self::once())
            ->method('deleteWholeProjects')
            ->with([1, 2, 3])
            ->willReturn(['projects' => 3, 'tasks' => 4, 'memberships' => 5]);

        ob_start();
        $this->testee->execute(['1,2', '3'], true);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertSame("Deleted 3 project unit(s), 4 task(s), and 5 membership(s).\n", $output);
    }

    public function testExecuteRejectsInvalidIdsWithoutCallingService(): void
    {
        $this->cleanupService
            ->expects(self::never())
            ->method('deleteWholeProjects');

        ob_start();
        $this->testee->execute(['1,invalid'], true);
        $output = ob_get_clean();

        self::assertSame("Usage: --delete-projects <id>[,<id>...]\n", $output);
    }

    public function testExecuteRejectsOverflowingIdsWithoutCallingService(): void
    {
        $this->cleanupService
            ->expects(self::never())
            ->method('deleteWholeProjects');

        ob_start();
        $this->testee->execute([(string)PHP_INT_MAX . '0'], true);
        $output = ob_get_clean();

        self::assertSame("Usage: --delete-projects <id>[,<id>...]\n", $output);
    }

    public function testExecuteCanAbortAtConfirmation(): void
    {
        $this->cleanupService
            ->expects(self::never())
            ->method('deleteWholeProjects');
        $this->testee->setConfirmationInputReader(static fn(): string => 'n');

        ob_start();
        $this->testee->execute(['7'], false);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString('Delete whole project units: 7', $output);
        self::assertStringContainsString("Aborted.\n", $output);
    }
}
