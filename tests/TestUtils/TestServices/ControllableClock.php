<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use DateTime;
use SmolCms\Service\Core\Clock;

final class ControllableClock extends Clock
{
    private ?DateTime $now = null;

    public function setNow(DateTime $now): void
    {
        $this->now = clone $now;
    }

    public function now(): DateTime
    {
        return $this->now === null ? parent::now() : clone $this->now;
    }
}
