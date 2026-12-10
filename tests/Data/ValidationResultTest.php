<?php

declare(strict_types=1);

namespace SmolCms\Test\Data;

use SmolCms\Data\ValidationResult;
use SmolCms\TestUtils\SimpleTestCase;

class ValidationResultTest extends SimpleTestCase
{
    public function testGetMessagesAsString_RendersAnEmptyResultAsOneLine(): void
    {
        $result = new ValidationResult(false);

        self::assertSame('Validation failed without messages.', $result->getMessagesAsString());
    }

    public function testGetMessagesAsString_RendersOneMessageWithItsFieldAndNoArrayDump(): void
    {
        $result = new ValidationResult(false, ['name' => 'Invalid name']);

        self::assertSame('1 validation error: name: Invalid name', $result->getMessagesAsString());
    }

    public function testGetMessagesAsString_RendersMultipleMessagesAsASingleLine(): void
    {
        $result = new ValidationResult(false, [
            'loginName' => 'Value cannot be null',
            'password' => 'Value is too short',
        ]);

        $rendered = $result->getMessagesAsString();

        self::assertSame(
            '2 validation errors: loginName: Value cannot be null; password: Value is too short',
            $rendered,
        );
        self::assertStringNotContainsString('Array', $rendered);
        self::assertStringNotContainsString("\n", $rendered);
    }

    public function testGetMessagesAsString_FlattensNestedObjectMessages(): void
    {
        $result = new ValidationResult(false, [
            'profile' => [
                'name' => 'Value cannot be null',
                'address' => ['city' => 'Value is too long'],
            ],
        ]);

        self::assertSame(
            '2 validation errors: profile.name: Value cannot be null; profile.address.city: Value is too long',
            $result->getMessagesAsString(),
        );
    }

    public function testGetMessagesAsString_KeepsListEntriesReadable(): void
    {
        $result = new ValidationResult(false, ['First problem', 'Second problem']);

        self::assertSame(
            '2 validation errors: First problem; Second problem',
            $result->getMessagesAsString(),
        );
    }

    public function testGetMessagesAsString_CollapsesLineBreaksAndCapsTheSummary(): void
    {
        $result = new ValidationResult(false, ['body' => "first line\r\nsecond line"]);
        self::assertSame(
            '1 validation error: body: first line second line',
            $result->getMessagesAsString(),
        );

        $longResult = new ValidationResult(false, ['body' => str_repeat('a', 5000)]);
        $rendered = $longResult->getMessagesAsString();

        self::assertStringEndsWith('... [truncated]', $rendered);
        self::assertLessThan(1100, strlen($rendered));
        self::assertStringNotContainsString("\n", $rendered);
    }
}
