<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\WebAuthn;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\WebAuthnException;
use SmolCms\TestUtils\SimpleTestCase;

class Base64UrlTest extends SimpleTestCase
{
    public function testEncodeProducesUnpaddedUrlSafeOutput(): void
    {
        self::assertSame('', Base64Url::encode(''));
        self::assertSame('aGVsbG8', Base64Url::encode('hello'));
        self::assertSame('AP8', Base64Url::encode("\x00\xFF"));
        self::assertSame('-_8', Base64Url::encode("\xFB\xFF"));
        self::assertStringNotContainsString('=', Base64Url::encode("\xFB\xFF\xFE"));
    }

    public function testDecodeAcceptsCanonicalUnpaddedValues(): void
    {
        self::assertSame('', Base64Url::decode(''));
        self::assertSame('hello', Base64Url::decode('aGVsbG8'));
        self::assertSame("\x00\xFF", Base64Url::decode('AP8'));
        self::assertSame("\xFB\xFF", Base64Url::decode('-_8'));
        for ($length = 0; $length <= 32; $length++) {
            $bytes = str_repeat("\xA5", $length);
            self::assertSame($bytes, Base64Url::decode(Base64Url::encode($bytes)));
        }
    }

    #[DataProvider('malformedProvider')]
    public function testDecodeRejectsMalformedOrNonCanonicalValues(string $encoded): void
    {
        $this->expectException(WebAuthnException::class);
        Base64Url::decode($encoded);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedProvider(): array
    {
        return [
            'single character' => ['A'],
            'five characters' => ['AAAAA'],
            'padding one' => ['aGVsbG8='],
            'padding two' => ['AP8='],
            'standard plus alphabet' => ['a+b'],
            'standard slash alphabet' => ['a/b'],
            'space' => ['aGVs bG8'],
            'newline' => ["aGVs\nbG8"],
            'tab' => ["aGVs\tbG8"],
            'unicode' => ["aGVsbG\u{00E9}"],
            'non-canonical two char trailing bits' => ['AB'],
            'non-canonical three char trailing bits' => ['AAB'],
        ];
    }

    public function testMaxEncodedLengthMatchesUnpaddedEncoding(): void
    {
        self::assertSame(0, Base64Url::maxEncodedLength(0));
        self::assertSame(2, Base64Url::maxEncodedLength(1));
        self::assertSame(3, Base64Url::maxEncodedLength(2));
        self::assertSame(4, Base64Url::maxEncodedLength(3));
        self::assertSame(strlen(Base64Url::encode(str_repeat('x', 32))), Base64Url::maxEncodedLength(32));
    }
}
