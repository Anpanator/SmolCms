<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\Core\CliCommand\CliArgumentParser;
use SmolCms\TestUtils\SimpleTestCase;

class CliArgumentParserTest extends SimpleTestCase
{
    public function testOptionalPositiveInteger_returnsDefaultWhenArgumentAbsent(): void
    {
        self::assertSame(500, CliArgumentParser::optionalPositiveInteger([], 500));
    }

    public function testOptionalPositiveInteger_parsesFirstArgument(): void
    {
        self::assertSame(25, CliArgumentParser::optionalPositiveInteger(['25', 'ignored'], 500));
    }

    public function testOptionalPositiveInteger_returnsNullForInvalidFirstArgument(): void
    {
        self::assertNull(CliArgumentParser::optionalPositiveInteger(['0'], 500));
    }

    public function testPositiveInteger_acceptsPositiveLiteralsAndMaximumInt(): void
    {
        self::assertSame(1, CliArgumentParser::positiveInteger('1'));
        self::assertSame(42, CliArgumentParser::positiveInteger('0042'));
        self::assertSame(PHP_INT_MAX, CliArgumentParser::positiveInteger((string)PHP_INT_MAX));
    }

    public static function invalidPositiveIntegerProvider(): array
    {
        return [
            'empty' => [''],
            'non-numeric' => ['abc'],
            'zero' => ['0'],
            'all zeros' => ['000'],
            'negative' => ['-5'],
            'fractional' => ['1.5'],
            'whitespace' => [' 5'],
            'non-string' => [5],
            'array' => [['5']],
            'max-plus-one' => [substr((string)PHP_INT_MAX, 0, -1) . '8'],
            'beyond-max-length' => [(string)PHP_INT_MAX . '0'],
            'leading-zeros-beyond-max' => ['000' . (string)PHP_INT_MAX . '0'],
        ];
    }

    #[DataProvider('invalidPositiveIntegerProvider')]
    public function testPositiveInteger_rejectsInvalidAndOverflowingValues(mixed $raw): void
    {
        self::assertNull(CliArgumentParser::positiveInteger($raw));
    }

    public function testBatchSizeUsageMessage_containsFlagAndDefault(): void
    {
        self::assertSame(
            "Usage: --process-images [batch-size]\n"
            . "Batch size must be a positive integer; default is 100.\n",
            CliArgumentParser::batchSizeUsageMessage('--process-images', 100),
        );
    }
}
