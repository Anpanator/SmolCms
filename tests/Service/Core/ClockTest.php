<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use DateTime;
use SmolCms\Service\Core\Clock;
use SmolCms\TestUtils\SimpleTestCase;

class ClockTest extends SimpleTestCase
{
    public function testNowDefaultsToSystemTime(): void
    {
        $now = (new Clock())->now();

        self::assertLessThanOrEqual(5, abs($now->getTimestamp() - time()));
    }

    public function testNowReturnsANewInstancePerCall(): void
    {
        $clock = new Clock();

        self::assertNotSame($clock->now(), $clock->now());
    }
}
