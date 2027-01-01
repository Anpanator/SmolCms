<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use Closure;

/**
 * Shared interactive confirmation prompt with an injectable input seam for tests.
 */
trait ConfirmationPromptTrait
{
    /** @var (Closure(): (string|false))|null */
    private ?Closure $confirmationInputReader = null;

    /** Injects confirmation input for tests. */
    public function setConfirmationInputReader(Closure $confirmationInputReader): void
    {
        $this->confirmationInputReader = $confirmationInputReader;
    }

    /**
     * Prints the prompt and reports whether the operator confirmed with "y".
     */
    private function confirm(string $prompt): bool
    {
        echo $prompt;
        $reader = $this->confirmationInputReader ?? static fn(): string|false => fgets(STDIN);
        $input = $reader();

        return is_string($input) && ($input |> trim(...) |> strtolower(...)) === 'y';
    }
}
