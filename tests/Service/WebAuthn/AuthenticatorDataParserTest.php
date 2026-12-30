<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\WebAuthn;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\WebAuthn\AuthenticatorDataParser;
use SmolCms\Service\WebAuthn\WebAuthnAlgorithm;
use SmolCms\Service\WebAuthn\WebAuthnException;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\WebAuthnTestUtils;

class AuthenticatorDataParserTest extends SimpleTestCase
{
    private AuthenticatorDataParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new AuthenticatorDataParser();
    }

    public function testParsesMinimumAuthenticatorData(): void
    {
        $authData = WebAuthnTestUtils::assertionAuthenticatorData(42, 0x01);

        $parsed = $this->parser->parse($authData);

        self::assertSame(hash('sha256', WebAuthnTestUtils::RP_ID, true), $parsed->rpIdHash);
        self::assertSame(0x01, $parsed->flags);
        self::assertSame(42, $parsed->signCount);
        self::assertNull($parsed->attestedCredentialData);
        self::assertTrue($parsed->isUserPresent());
        self::assertFalse($parsed->isUserVerified());
        self::assertFalse($parsed->isBackupEligible());
        self::assertFalse($parsed->isBackedUp());
        self::assertFalse($parsed->hasAttestedCredentialData());
        self::assertFalse($parsed->hasExtensions());
    }

    public function testParsesAttestedCredentialDataAndPublicKey(): void
    {
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('ES256'),
            123,
            0x02,
        );

        $parsed = $this->parser->parse($authData);

        self::assertSame(123, $parsed->signCount);
        self::assertTrue($parsed->isUserPresent());
        self::assertTrue($parsed->isUserVerified());
        self::assertTrue($parsed->hasAttestedCredentialData());
        self::assertNotNull($parsed->attestedCredentialData);
        self::assertSame(WebAuthnTestUtils::AAGUID, bin2hex($parsed->attestedCredentialData->aaguid));
        self::assertSame(
            WebAuthnTestUtils::CREDENTIAL_ID,
            $parsed->attestedCredentialData->credentialId,
        );
        self::assertSame(
            WebAuthnAlgorithm::ES256,
            $parsed->attestedCredentialData->publicKey->algorithm,
        );
        self::assertSame(
            WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            $parsed->attestedCredentialData->publicKey->spkiBase64Url,
        );
    }

    public function testParsesValidExtensionMap(): void
    {
        $extensions = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborText('hmac-secret'), WebAuthnTestUtils::encodeCborInt(1)],
        ]);
        $authData = WebAuthnTestUtils::assertionAuthenticatorData(
            0,
            0x01,
            $extensions,
        );

        $parsed = $this->parser->parse($authData);

        self::assertTrue($parsed->hasExtensions());
        self::assertSame(0x81, $parsed->flags);
    }

    public function testParsesExtensionMapAfterAttestedCredentialData(): void
    {
        $extensions = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborText('credProps'), WebAuthnTestUtils::encodeCborInt(1)],
        ]);
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('RS256'),
            0,
            0x02,
            $extensions,
        );

        $parsed = $this->parser->parse($authData);

        self::assertTrue($parsed->hasAttestedCredentialData());
        self::assertTrue($parsed->hasExtensions());
        self::assertSame(
            WebAuthnAlgorithm::RS256,
            $parsed->attestedCredentialData?->publicKey->algorithm,
        );
    }

    #[DataProvider('invalidAuthDataProvider')]
    public function testRejectsMalformedAuthData(string $authData): void
    {
        $this->expectException(WebAuthnException::class);
        $this->parser->parse($authData);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidAuthDataProvider(): array
    {
        $rpHash = hash('sha256', WebAuthnTestUtils::RP_ID, true);
        $credentialId = WebAuthnTestUtils::CREDENTIAL_ID;
        $coseKey = WebAuthnTestUtils::coseKeyBytes('ES256');
        $base = $rpHash . chr(0x01) . pack('N', 0);
        $validAttested = WebAuthnTestUtils::registrationAuthenticatorData($credentialId, $coseKey);

        return [
            'too short' => [substr($base, 0, 36)],
            'reserved flag 0x10' => [$rpHash . chr(0x11) . pack('N', 0)],
            'reserved flag 0x20' => [$rpHash . chr(0x21) . pack('N', 0)],
            'trailing bytes without extension flag' => [$base . "\x00"],
            'attested flag with missing data' => [$rpHash . chr(0x41) . pack('N', 0)],
            'attested data truncated in aaguid' => [$rpHash . chr(0x41) . pack('N', 0) . 'short'],
            'zero credential id length' => [
                $rpHash . chr(0x41) . pack('N', 0) . str_repeat("\x00", 16) . pack('n', 0) . $coseKey,
            ],
            'credential id length above bound' => [
                $rpHash . chr(0x41) . pack('N', 0)
                . str_repeat("\x00", 16) . pack('n', WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES + 1),
            ],
            'credential id truncated' => [
                $rpHash . chr(0x41) . pack('N', 0)
                . str_repeat("\x00", 16) . pack('n', 10) . 'short',
            ],
            'missing credential public key' => [
                $rpHash . chr(0x41) . pack('N', 0)
                . str_repeat("\x00", 16) . pack('n', 1) . 'x',
            ],
            'malformed credential public key CBOR' => [
                $rpHash . chr(0x41) . pack('N', 0)
                . str_repeat("\x00", 16) . pack('n', 1) . 'x' . "\xFF",
            ],
            'credential public key not a map' => [
                $rpHash . chr(0x41) . pack('N', 0)
                . str_repeat("\x00", 16) . pack('n', 1) . 'x'
                . WebAuthnTestUtils::encodeCborInt(1),
            ],
            'trailing bytes after attested credential data' => [$validAttested . "\x00"],
            'extension flag without extension data' => [
                $rpHash . chr(0x81) . pack('N', 0),
            ],
            'malformed extension CBOR' => [
                $rpHash . chr(0x81) . pack('N', 0) . "\xFF",
            ],
            'extension data not a map' => [
                $rpHash . chr(0x81) . pack('N', 0) . WebAuthnTestUtils::encodeCborText('text'),
            ],
            'extension data array' => [
                $rpHash . chr(0x81) . pack('N', 0) . WebAuthnTestUtils::encodeCborArray([
                    WebAuthnTestUtils::encodeCborInt(1),
                ]),
            ],
            'extension data empty array' => [
                $rpHash . chr(0x81) . pack('N', 0) . WebAuthnTestUtils::encodeCborArray([]),
            ],
            'extension byte-string key' => [
                $rpHash . chr(0x81) . pack('N', 0) . WebAuthnTestUtils::encodeCborMap([
                    [
                        WebAuthnTestUtils::encodeCborBytes('hmac-secret'),
                        WebAuthnTestUtils::encodeCborInt(1),
                    ],
                ]),
            ],
            'extension integer key' => [
                $rpHash . chr(0x81) . pack('N', 0) . WebAuthnTestUtils::encodeCborMap([
                    [
                        WebAuthnTestUtils::encodeCborInt(1),
                        WebAuthnTestUtils::encodeCborInt(1),
                    ],
                ]),
            ],
            'extension data with trailing bytes' => [
                $rpHash . chr(0x81) . pack('N', 0) . "\xA0\x00",
            ],
            'oversized authenticator data' => [
                $base . str_repeat("\x00", WebAuthnLimits::MAX_AUTHENTICATOR_DATA_BYTES),
            ],
        ];
    }
}
