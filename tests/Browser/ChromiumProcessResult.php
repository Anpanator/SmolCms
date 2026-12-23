<?php

declare(strict_types=1);

namespace SmolCms\Test\Browser;

final readonly class ChromiumProcessResult
{
    public function __construct(
        public string $stdout,
        public string $stderr,
        public ?int $exitCode,
        public bool $timedOut = false,
        public int $termSignal = 0,
        public ?string $startError = null,
    ) {
    }
}
