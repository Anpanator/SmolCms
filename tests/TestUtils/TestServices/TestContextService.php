<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SmolCms\Data\Constant\ContextKey;
use SmolCms\Service\Core\ContextService;

class TestContextService extends ContextService
{
    private bool $cliMode = true;
    private int $requestIdAssignments = 0;

    public function setIsCliMode(bool $cliMode): void
    {
        $this->cliMode = $cliMode;
    }

    public function setContext(ContextKey $key, mixed $value): void
    {
        if ($key === ContextKey::REQUEST_ID && $value !== null) {
            $this->requestIdAssignments++;
        }
        parent::setContext($key, $value);
    }

    public function resetRequestIdAssignments(): void
    {
        $this->requestIdAssignments = 0;
    }

    public function getRequestIdAssignments(): int
    {
        return $this->requestIdAssignments;
    }

    public function isCliMode(): bool
    {
        return $this->cliMode;
    }
}
