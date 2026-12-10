<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use Throwable;

/** Asserts that an operation throws a specific exception without ending the test method. */
trait AssertThrowsTrait
{
    /** @param class-string<Throwable> $exceptionClass */
    protected function assertThrows(string $exceptionClass, callable $operation): void
    {
        try {
            $operation();
        } catch (Throwable $throwable) {
            self::assertInstanceOf($exceptionClass, $throwable);
            return;
        }
        self::fail("Expected $exceptionClass to be thrown.");
    }
}
