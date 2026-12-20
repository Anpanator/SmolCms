<?php

declare(strict_types=1);

namespace SmolCms\Service\Core;

use Closure;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Core\CliCommand\CliCommandExecutor;
use Throwable;

final class CliCommandHandler
{
    /** @var array<string, list<string>> */
    private array $flags = [];

    /** @var array<string, CliCommandExecutor> */
    private array $executors = [];

    private ContextService $contextService;

    /** @var Closure(string): void */
    private Closure $errorWriter;

    public function __construct(ContextService $contextService, CliCommandExecutor ...$executors)
    {
        $this->contextService = $contextService;
        $this->errorWriter = static function (string $message): void {
            fwrite(STDERR, $message);
        };
        foreach ($executors as $executor) {
            $this->executors[$executor->handles()->name] = $executor;
        }
    }

    /** Injects the operator-facing error sink for tests. */
    public function setErrorWriter(Closure $errorWriter): void
    {
        $this->errorWriter = $errorWriter;
    }

    public function runCommand(): bool
    {
        if (!$this->contextService->isCliMode()) {
            return false;
        }

        $this->flags = $this->parseGlobalArgs();

        $noconfirm = isset($this->flags[CliCommandFlag::NOCONFIRM->name]);
        $reset = isset($this->flags[CliCommandFlag::RESET->name]);
        $noImportTags = isset($this->flags[CliCommandFlag::NO_IMPORT_TAGS->name]);

        $executed = false;
        foreach ($this->flags as $flag => $arguments) {
            if (isset($this->executors[$flag])) {
                if ($flag === CliCommandFlag::INIT_DB->name) {
                    if ($reset) {
                        $arguments[] = '--reset';
                    }
                    if ($noImportTags) {
                        $arguments[] = '--no-import-tags';
                    }
                }
                try {
                    $this->executors[$flag]->execute($arguments, $noconfirm);
                } catch (Throwable $exception) {
                    // display_errors is disabled in normal CLI operation, so print
                    // the failure for the operator before rethrowing to keep the
                    // non-zero exit status.
                    ($this->errorWriter)(sprintf(
                        "--%s failed: %s\n",
                        $this->executors[$flag]->handles()->value,
                        $exception->getMessage(),
                    ));
                    throw $exception;
                }
                $executed = true;
            }
        }

        if (!$executed) {
            echo "Available commands:\n";
            foreach ($this->executors as $executor) {
                $flag = $executor->handles()->value;
                echo "  --$flag  {$executor->helptext()}\n";
            }
            echo "  --noconfirm  Skip confirmation prompts.\n";
        }
        return true;
    }

    private function parseGlobalArgs(): array
    {
        global $argv;
        $flags = [];
        if (!isset($argv)) {
            return $flags;
        }
        $result = [];

        $args = array_slice($argv, 1);
        $currentFlag = null;
        foreach ($args as $arg) {
            $isNewFlag = str_starts_with($arg, '--');
            if (isset($currentFlag) && !$isNewFlag) {
                $result[$currentFlag->name][] = $arg;
                continue;
            }

            if ($isNewFlag && $currentFlag = CliCommandFlag::tryFrom(substr($arg, 2))) {
                $result[$currentFlag->name] = [];
                continue;
            }
        }
        return $result;
    }
}
