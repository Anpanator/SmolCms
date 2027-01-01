<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\Validation\PositiveInteger;
use SmolCms\TestUtils\SimpleTestCase;

class PositiveIntegerTest extends SimpleTestCase
{
    public function testTryParseAcceptsPositiveIntegersAndLeadingZeroStrings(): void
    {
        $maximum = (string)PHP_INT_MAX;

        self::assertSame(1, PositiveInteger::tryParse(1));
        self::assertSame(PHP_INT_MAX, PositiveInteger::tryParse(PHP_INT_MAX));
        self::assertSame(1, PositiveInteger::tryParse('1'));
        self::assertSame(7, PositiveInteger::tryParse('0007'));
        self::assertSame(PHP_INT_MAX, PositiveInteger::tryParse('000' . $maximum));
        self::assertSame(PHP_INT_MAX, PositiveInteger::tryParse($maximum));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidPositiveProvider(): array
    {
        $maximum = (string)PHP_INT_MAX;

        return [
            'zero integer' => [0],
            'negative integer' => [-1],
            'float integer' => [1.0],
            'fraction' => [1.5],
            'true' => [true],
            'false' => [false],
            'null' => [null],
            'array' => [[]],
            'empty' => [''],
            'zero string' => ['0'],
            'leading zero zero string' => ['000'],
            'negative string' => ['-1'],
            'plus sign' => ['+1'],
            'decimal string' => ['1.5'],
            'exponent string' => ['1e2'],
            'leading whitespace' => [' 1'],
            'trailing whitespace' => ['1 '],
            'trailing newline' => ["1\n"],
            'non-digit text' => ['abc'],
            'maximum plus one' => [substr($maximum, 0, -1) . '8'],
            'beyond maximum digits' => [str_repeat('9', strlen($maximum) + 1)],
            'leading zeros beyond maximum' => ['000' . $maximum . '0'],
        ];
    }

    #[DataProvider('invalidPositiveProvider')]
    public function testTryParseRejectsZeroNegativeMalformedWhitespaceAndOverflow(mixed $value): void
    {
        self::assertNull(PositiveInteger::tryParse($value));
    }

    public function testTryParseWithTrimAcceptsSurroundingWhitespace(): void
    {
        self::assertSame(5, PositiveInteger::tryParse(" \t5\n ", trim: true));
        self::assertSame(7, PositiveInteger::tryParse(' 0007 ', trim: true));
        self::assertNull(PositiveInteger::tryParse(' 0 ', trim: true));
        self::assertNull(PositiveInteger::tryParse(' ' . (string)PHP_INT_MAX . '0 ', trim: true));
        self::assertNull(PositiveInteger::tryParse('   ', trim: true));
    }

    public function testTryParseNonNegativeAcceptsZeroAndPositiveValues(): void
    {
        $maximum = (string)PHP_INT_MAX;

        self::assertSame(0, PositiveInteger::tryParseNonNegative(0));
        self::assertSame(1, PositiveInteger::tryParseNonNegative(1));
        self::assertSame(PHP_INT_MAX, PositiveInteger::tryParseNonNegative(PHP_INT_MAX));
        self::assertSame(0, PositiveInteger::tryParseNonNegative('0'));
        self::assertSame(0, PositiveInteger::tryParseNonNegative('000'));
        self::assertSame(7, PositiveInteger::tryParseNonNegative('0007'));
        self::assertSame(PHP_INT_MAX, PositiveInteger::tryParseNonNegative('000' . $maximum));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidNonNegativeProvider(): array
    {
        $maximum = (string)PHP_INT_MAX;

        return [
            'negative integer' => [-1],
            'float integer' => [1.0],
            'fraction' => [1.5],
            'true' => [true],
            'false' => [false],
            'null' => [null],
            'array' => [[]],
            'empty' => [''],
            'negative string' => ['-1'],
            'negative zero string' => ['-0'],
            'plus sign' => ['+0'],
            'decimal string' => ['1.5'],
            'leading whitespace' => [' 1'],
            'trailing whitespace' => ['1 '],
            'non-digit text' => ['abc'],
            'maximum plus one' => [substr($maximum, 0, -1) . '8'],
            'beyond maximum digits' => [str_repeat('9', strlen($maximum) + 1)],
            'leading zeros beyond maximum' => ['000' . $maximum . '0'],
        ];
    }

    #[DataProvider('invalidNonNegativeProvider')]
    public function testTryParseNonNegativeRejectsNegativeMalformedWhitespaceAndOverflow(mixed $value): void
    {
        self::assertNull(PositiveInteger::tryParseNonNegative($value));
    }

    public function testTryParseNonNegativeWithTrimAcceptsSurroundingWhitespace(): void
    {
        self::assertSame(0, PositiveInteger::tryParseNonNegative(" \t000\n ", trim: true));
        self::assertSame(42, PositiveInteger::tryParseNonNegative(' 42 ', trim: true));
        self::assertNull(PositiveInteger::tryParseNonNegative(' -1 ', trim: true));
        self::assertNull(PositiveInteger::tryParseNonNegative('   ', trim: true));
    }
}
