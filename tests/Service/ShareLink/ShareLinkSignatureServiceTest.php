<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\ShareLink;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Data\Constant\ShareLinkLimits;
use SmolCms\Service\ShareLink\ShareLinkSignatureService;
use SmolCms\TestUtils\SimpleTestCase;

class ShareLinkSignatureServiceTest extends SimpleTestCase
{
    private const string FIXED_SECRET = 'abababababababababababababababababababababababababababababababab';
    private const string FIXED_SIGNATURE = '5733f0515727f5e49ad25a219c5678f917037869bce43a18cc4d9f75897c4087';
    private const string SEQUENCE_SECRET = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    public function testGeneratePublicIdAndSecretUseExpectedLowercaseHexLengths(): void
    {
        $service = new ShareLinkSignatureService();

        $publicId = $service->generatePublicId();
        self::assertSame(ShareLinkLimits::PUBLIC_ID_LENGTH, strlen($publicId));
        self::assertSame(1, preg_match('/^[0-9a-f]{32}$/', $publicId));

        $secret = $service->generateSecret();
        self::assertSame(ShareLinkLimits::SECRET_LENGTH, strlen($secret));
        self::assertSame(1, preg_match('/^[0-9a-f]{64}$/', $secret));
        self::assertNotSame($publicId, $service->generatePublicId());
    }

    public function testCanonicalizeSortsKeysAndEncodesPairsUsingPinnedFormat(): void
    {
        $service = new ShareLinkSignatureService();

        self::assertSame(
            "expense_calculator\ncalculation=5",
            $service->canonicalize('expense_calculator', ['calculation' => '5']),
        );
        self::assertSame(
            "demo_page\na=1&b=hello%20world",
            $service->canonicalize('demo_page', ['b' => 'hello world', 'a' => '1']),
        );
        self::assertSame(
            $service->canonicalize('demo_page', ['a' => '1', 'b' => '2']),
            $service->canonicalize('demo_page', ['b' => '2', 'a' => '1']),
        );
    }

    /**
     * @param array<array-key, mixed> $parameters
     */
    #[DataProvider('malformedParameterProvider')]
    public function testCanonicalizeRejectsMalformedParameters(array $parameters): void
    {
        $service = new ShareLinkSignatureService();

        $this->expectException(InvalidArgumentException::class);
        $service->canonicalize('expense_calculator', $parameters);
    }

    /**
     * @return array<string, array{0: array<array-key, mixed>}>
     */
    public static function malformedParameterProvider(): array
    {
        return [
            'integer key' => [[0 => 'value']],
            'empty key' => [['' => 'value']],
            'empty value' => [['calculation' => '']],
            'non-string value' => [['calculation' => 5]],
            'null value' => [['calculation' => null]],
            'boolean value' => [['calculation' => true]],
            'invalid UTF-8 key' => [["\xFF" => 'value']],
            'invalid UTF-8 value' => [['calculation' => "\xFF"]],
            'overlong key' => [[str_repeat('k', ShareLinkLimits::MAX_PARAMETER_KEY_LENGTH + 1) => 'value']],
            'overlong value' => [['calculation' => str_repeat('v', ShareLinkLimits::MAX_PARAMETER_VALUE_LENGTH + 1)]],
            'too many entries' => [
                array_combine(
                    array_map(static fn(int $index): string => 'key' . $index, range(1, ShareLinkLimits::MAX_PARAMETERS + 1)),
                    array_fill(0, ShareLinkLimits::MAX_PARAMETERS + 1, 'value'),
                ),
            ],
        ];
    }

    public function testCanonicalizeRejectsEmptyPageKey(): void
    {
        $service = new ShareLinkSignatureService();

        $this->expectException(InvalidArgumentException::class);
        $service->canonicalize('', ['calculation' => '5']);
    }

    public function testSignMatchesFixedHmacVectors(): void
    {
        $service = new ShareLinkSignatureService();

        self::assertSame(
            self::FIXED_SIGNATURE,
            $service->sign('expense_calculator', ['calculation' => '5'], self::FIXED_SECRET),
        );
        self::assertSame(
            'd128c86bf67112ccbb765c6c9b32f10947dc0a23be17e61a21f73d7c90f04a42',
            $service->sign('demo_page', ['b' => 'hello world', 'a' => '1'], self::SEQUENCE_SECRET),
        );
        self::assertSame(
            $service->sign('demo_page', ['a' => '1', 'b' => 'hello world'], self::SEQUENCE_SECRET),
            $service->sign('demo_page', ['b' => 'hello world', 'a' => '1'], self::SEQUENCE_SECRET),
        );
    }

    public function testVerifyAcceptsValidSignatureAndRejectsTampering(): void
    {
        $service = new ShareLinkSignatureService();

        self::assertTrue(
            $service->verify(
                'expense_calculator',
                ['calculation' => '5'],
                self::FIXED_SECRET,
                self::FIXED_SIGNATURE,
            ),
        );
        self::assertFalse(
            $service->verify(
                'expense_calculator',
                ['calculation' => '6'],
                self::FIXED_SECRET,
                self::FIXED_SIGNATURE,
            ),
        );
        self::assertFalse(
            $service->verify(
                'expense_calculator',
                ['calculation_id' => '5'],
                self::FIXED_SECRET,
                self::FIXED_SIGNATURE,
            ),
        );
        self::assertFalse(
            $service->verify(
                'expense_calculator',
                ['other' => '5'],
                self::FIXED_SECRET,
                self::FIXED_SIGNATURE,
            ),
        );
        self::assertFalse(
            $service->verify(
                'expense_calculator_other',
                ['calculation' => '5'],
                self::FIXED_SECRET,
                self::FIXED_SIGNATURE,
            ),
        );
        self::assertFalse(
            $service->verify(
                'expense_calculator',
                ['calculation' => '5'],
                self::FIXED_SECRET,
                '5733f0515727f5e49ad25a219c5678f917037869bce43a18cc4d9f75897c4088',
            ),
        );
        self::assertFalse(
            $service->verify(
                'expense_calculator',
                ['calculation' => '5'],
                str_repeat('cd', 32),
                self::FIXED_SIGNATURE,
            ),
        );
    }

    #[DataProvider('malformedSecretProvider')]
    public function testVerifyRejectsMalformedSecrets(string $secret): void
    {
        $service = new ShareLinkSignatureService();

        self::assertFalse(
            $service->verify('expense_calculator', ['calculation' => '5'], $secret, self::FIXED_SIGNATURE),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedSecretProvider(): array
    {
        return [
            'empty' => [''],
            'short' => [str_repeat('a', ShareLinkLimits::SECRET_LENGTH - 1)],
            'long' => [str_repeat('a', ShareLinkLimits::SECRET_LENGTH + 1)],
            'uppercase' => [strtoupper(self::FIXED_SECRET)],
            'non-hex' => [str_repeat('g', ShareLinkLimits::SECRET_LENGTH)],
        ];
    }

    #[DataProvider('malformedSignatureProvider')]
    public function testVerifyRejectsMalformedSignatures(string $signature): void
    {
        $service = new ShareLinkSignatureService();

        self::assertFalse(
            $service->verify('expense_calculator', ['calculation' => '5'], self::FIXED_SECRET, $signature),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedSignatureProvider(): array
    {
        return [
            'empty' => [''],
            'short' => [str_repeat('a', ShareLinkLimits::SIGNATURE_LENGTH - 1)],
            'long' => [str_repeat('a', ShareLinkLimits::SIGNATURE_LENGTH + 1)],
            'uppercase' => [strtoupper(self::FIXED_SIGNATURE)],
            'non-hex' => [str_repeat('z', ShareLinkLimits::SIGNATURE_LENGTH)],
        ];
    }

    public function testVerifyReturnsFalseForMalformedParametersInsteadOfThrowing(): void
    {
        $service = new ShareLinkSignatureService();

        self::assertFalse(
            $service->verify('expense_calculator', ['calculation' => ''], self::FIXED_SECRET, self::FIXED_SIGNATURE),
        );
    }

    public function testSignRejectsMalformedSecret(): void
    {
        $service = new ShareLinkSignatureService();

        $this->expectException(InvalidArgumentException::class);
        $service->sign('expense_calculator', ['calculation' => '5'], 'not-a-secret');
    }

    public function testBuildTokenAndParseTokenRoundTrip(): void
    {
        $service = new ShareLinkSignatureService();
        $publicId = str_repeat('a', ShareLinkLimits::PUBLIC_ID_LENGTH);

        $token = $service->buildToken($publicId, self::FIXED_SIGNATURE);

        self::assertSame($publicId . '.' . self::FIXED_SIGNATURE, $token);
        self::assertSame(
            ['publicId' => $publicId, 'signature' => self::FIXED_SIGNATURE],
            $service->parseToken($token),
        );
    }

    #[DataProvider('malformedTokenProvider')]
    public function testParseTokenRejectsMalformedTokens(string $token): void
    {
        $service = new ShareLinkSignatureService();

        self::assertNull($service->parseToken($token));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedTokenProvider(): array
    {
        $validPublicId = str_repeat('a', ShareLinkLimits::PUBLIC_ID_LENGTH);
        $validSignature = str_repeat('b', ShareLinkLimits::SIGNATURE_LENGTH);

        return [
            'empty' => [''],
            'missing signature' => [$validPublicId . '.'],
            'missing public id' => ['.' . $validSignature],
            'missing separator' => [$validPublicId . $validSignature],
            'extra separator' => [$validPublicId . '.' . $validSignature . '.'],
            'short public id' => [str_repeat('a', ShareLinkLimits::PUBLIC_ID_LENGTH - 1) . '.' . $validSignature],
            'long public id' => [$validPublicId . 'a.' . $validSignature],
            'short signature' => [$validPublicId . '.' . str_repeat('b', ShareLinkLimits::SIGNATURE_LENGTH - 1)],
            'long signature' => [$validPublicId . '.' . $validSignature . 'b'],
            'uppercase public id' => [strtoupper($validPublicId) . '.' . $validSignature],
            'uppercase signature' => [$validPublicId . '.' . strtoupper($validSignature)],
            'non-hex' => [$validPublicId . '.' . str_repeat('z', ShareLinkLimits::SIGNATURE_LENGTH)],
            'trailing newline' => [$validPublicId . '.' . $validSignature . "\n"],
        ];
    }
}
