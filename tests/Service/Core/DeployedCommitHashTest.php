<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\TestUtils\SimpleTestCase;

class DeployedCommitHashTest extends SimpleTestCase
{
    public function testGetHashReadsTrimmedEnvironmentValueFromInjectedReader(): void
    {
        $seenName = null;
        $hash = new DeployedCommitHash(
            static function (string $name) use (&$seenName): string {
                $seenName = $name;
                return "  abc1234\n";
            },
        );

        self::assertSame('abc1234', $hash->getHash());
        self::assertSame('SMOLCMS_COMMIT_HASH', $seenName);
        self::assertTrue($hash->isEnabled());
    }

    public function testGetHashAcceptsAFullFortyCharacterHash(): void
    {
        $fullHash = str_repeat('a', 40);
        $hash = new DeployedCommitHash($fullHash);

        self::assertSame($fullHash, $hash->getHash());
        self::assertTrue($hash->isEnabled());
    }

    public function testGetHashReturnsNullForEmptyOrUnsetValue(): void
    {
        self::assertNull((new DeployedCommitHash(''))->getHash());
        self::assertFalse((new DeployedCommitHash('   '))->isEnabled());
        self::assertNull((new DeployedCommitHash(static fn(): bool => false))->getHash());
    }

    public function testGetHashCachesTheResolvedValue(): void
    {
        $calls = 0;
        $hash = new DeployedCommitHash(
            static function (string $name) use (&$calls): string {
                $calls++;
                return 'abc1234';
            },
        );

        self::assertSame('abc1234', $hash->getHash());
        self::assertSame('abc1234', $hash->getHash());
        self::assertSame(1, $calls);
    }

    public static function invalidDeployedHashProvider(): array
    {
        return [
            'too short' => ['abc123'],
            'too long' => [str_repeat('a', 41)],
            'non-hex' => ['abc12g7'],
            'uppercase' => ['ABC1234'],
            'embedded whitespace' => ['abc 1234'],
            'control character' => ["abc\n1234"],
            'embedded null' => ["abc\x001234"],
        ];
    }

    #[DataProvider('invalidDeployedHashProvider')]
    public function testGetHashRejectsMalformedValuesWithoutEchoingThem(string $value): void
    {
        $hash = new DeployedCommitHash($value);

        try {
            $hash->getHash();
            self::fail('A malformed deployed commit hash must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('SMOLCMS_COMMIT_HASH', $exception->getMessage());
            self::assertStringNotContainsString(trim($value), $exception->getMessage());
        }
    }
}
