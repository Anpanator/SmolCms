<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\Project\TaskProjectId;
use SmolCms\TestUtils\SimpleTestCase;

class TaskProjectIdTest extends SimpleTestCase
{
    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function validProvider(): array
    {
        return [
            'canonical' => ['SMC-170', 170],
            'first sequence' => ['SMC-1', 1],
            'lowercase task short' => ['smc-170', 170],
            'mixed case with digit' => ['A1-10', 10],
            'maximum task short length' => ['ABCDEFGHIJ-9', 9],
            'maximum integer sequence' => ['SMC-' . PHP_INT_MAX, PHP_INT_MAX],
        ];
    }

    #[DataProvider('validProvider')]
    public function testParsesCanonicalProjectIdsCaseInsensitively(string $value, int $expected): void
    {
        self::assertSame($expected, TaskProjectId::tryParseSequence($value));
        self::assertTrue(TaskProjectId::isValid($value));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidProvider(): array
    {
        $maximum = (string)PHP_INT_MAX;

        return [
            'empty' => [''],
            'missing sequence' => ['SMC-'],
            'zero sequence' => ['SMC-0'],
            'leading zero sequence' => ['SMC-01'],
            'leading zero only' => ['SMC-000'],
            'decimal sequence' => ['SMC-1.2'],
            'prefix text' => ['1SMC-1'],
            'task short too long' => ['ABCDEFGHIJK-1'],
            'extra segment' => ['SMC-1-1'],
            'double hyphen' => ['SMC--1'],
            'space before sequence' => ['SMC- 1'],
            'trailing space' => ['SMC-1 '],
            'trailing newline' => ["SMC-1\n"],
            'overflow sequence' => ['SMC-' . $maximum . '0'],
            'beyond maximum sequence' => ['SMC-' . str_repeat('9', strlen($maximum) + 1)],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testRejectsMalformedLeadingZeroAndOverflowProjectIds(string $value): void
    {
        self::assertNull(TaskProjectId::tryParseSequence($value));
        self::assertFalse(TaskProjectId::isValid($value));
    }
}
