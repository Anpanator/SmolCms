<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Core\CliCommand\CliCommandExecutor;
use SmolCms\Service\Core\CliCommandHandler;
use SmolCms\Service\Core\ContextService;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class CliCommandHandlerIntegrityTest extends SimpleTestCase
{
    #[Stub(ContextService::class)]
    private ContextService|MockObject $contextService;

    private CliCommandHandler $handler;

    private RecordingCliCommandExecutor $generateJsIntegrityExecutor;

    private RecordingCliCommandExecutor $unusedExecutor;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['argv'] = ['script.php', '--generate-js-integrity'];
        $this->contextService
            ->method('isCliMode')
            ->willReturn(true);

        $this->generateJsIntegrityExecutor = new RecordingCliCommandExecutor(
            CliCommandFlag::GENERATE_JS_INTEGRITY,
            'Generate JS integrity attributes.',
            'integrity-generated',
        );
        $this->unusedExecutor = new RecordingCliCommandExecutor(
            CliCommandFlag::MIGRATIONS,
            'Execute pending database migrations.',
        );

        $this->handler = new CliCommandHandler(
            $this->contextService,
            $this->unusedExecutor,
            $this->generateJsIntegrityExecutor,
        );
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['argv']);
        parent::tearDown();
    }

    public function testRunCommandExecutesTheMatchingExecutorAndReportsSuccess(): void
    {
        $this->expectOutputString('integrity-generated');

        self::assertTrue($this->handler->runCommand());
        self::assertSame(
            [['arguments' => [], 'noconfirm' => false]],
            $this->generateJsIntegrityExecutor->executions,
        );
        self::assertSame([], $this->unusedExecutor->executions);
    }
}

final class RecordingCliCommandExecutor implements CliCommandExecutor
{
    /** @var list<array{arguments: array<int, string>, noconfirm: bool}> */
    public array $executions = [];

    public function __construct(
        private readonly CliCommandFlag $flag,
        private readonly string $helpText,
        private readonly string $output = '',
    )
    {
    }

    public function handles(): CliCommandFlag
    {
        return $this->flag;
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $this->executions[] = ['arguments' => $arguments, 'noconfirm' => $noconfirm];
        echo $this->output;
    }

    public function helptext(): string
    {
        return $this->helpText;
    }
}
