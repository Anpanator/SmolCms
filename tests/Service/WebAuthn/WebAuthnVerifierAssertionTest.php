<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\WebAuthn;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\WebAuthn\AssertionResponse;
use SmolCms\Service\WebAuthn\AssertionResult;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\CoseKeyParser;
use SmolCms\Service\WebAuthn\StoredWebAuthnCredential;
use SmolCms\Service\WebAuthn\WebAuthnAlgorithm;
use SmolCms\Service\WebAuthn\WebAuthnException;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\Service\WebAuthn\WebAuthnPublicKey;
use SmolCms\Service\WebAuthn\WebAuthnVerifier;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\WebAuthnTestUtils;

class WebAuthnVerifierAssertionTest extends SimpleTestCase
{
    use AssertThrowsTrait;

    private WebAuthnVerifier $verifier;
    private CoseKeyParser $keyParser;
    private string $challenge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->verifier = new WebAuthnVerifier();
        $this->keyParser = new CoseKeyParser();
        $this->challenge = Base64Url::encode(hash('sha256', 'test-challenge', true));
    }

    public function testVerifiesEs256AssertionWithUserVerification(): void
    {
        $response = $this->makeResponse('ES256', 5, 0x03);

        $result = $this->verify($response, $this->storedCredential('ES256', 0));

        self::assertSame(5, $result->newSignCount);
        self::assertTrue($result->userVerified);
    }

    public function testVerifiesRs256AssertionWithoutUserVerification(): void
    {
        $response = $this->makeResponse('RS256', 1, 0x01);

        $result = $this->verify($response, $this->storedCredential('RS256', 0));

        self::assertSame(1, $result->newSignCount);
        self::assertFalse($result->userVerified);
    }

    public function testAcceptsBothZeroCounters(): void
    {
        $result = $this->verify(
            $this->makeResponse('ES256', 0),
            $this->storedCredential('ES256', 0),
        );

        self::assertSame(0, $result->newSignCount);
    }

    #[DataProvider('acceptedCounterProvider')]
    public function testAcceptsIncreasingStoredCounters(int $stored, int $asserted, int $expected): void
    {
        $result = $this->verify(
            $this->makeResponse('ES256', $asserted),
            $this->storedCredential('ES256', $stored),
        );

        self::assertSame($expected, $result->newSignCount);
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    public static function acceptedCounterProvider(): array
    {
        return [
            'zero to one' => [0, 1, 1],
            'one to two' => [1, 2, 2],
            'five to six' => [5, 6, 6],
            'maximum' => [4294967294, 4294967295, 4294967295],
        ];
    }

    #[DataProvider('rejectedCounterProvider')]
    public function testRejectsReplayedOrClonedCounters(int $stored, int $asserted): void
    {
        $this->expectException(WebAuthnException::class);
        $this->verify(
            $this->makeResponse('ES256', $asserted),
            $this->storedCredential('ES256', $stored),
        );
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function rejectedCounterProvider(): array
    {
        return [
            'equal positive counters' => [5, 5],
            'lower asserted counter' => [5, 4],
            'zero asserted with stored counter' => [5, 0],
            'zero asserted with stored one' => [1, 0],
            'equal maximum counters' => [4294967295, 4294967295],
        ];
    }

    public function testRejectsInvalidStoredSignCount(): void
    {
        $response = $this->makeResponse('ES256', 1);

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            $response,
            $this->storedCredential('ES256', -1),
        ));
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            $response,
            $this->storedCredential('ES256', 4294967296),
        ));
    }

    public function testRejectsWrongClientDataType(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.create',
            $this->challenge,
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($this->makeResponse(clientDataJson: $clientDataJson), $this->storedCredential('ES256'));
    }

    public function testRejectsWrongChallenge(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.get',
            Base64Url::encode(str_repeat("\x99", 32)),
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($this->makeResponse(clientDataJson: $clientDataJson), $this->storedCredential('ES256'));
    }

    public function testRejectsMalformedChallengeInClientData(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.get',
            'not*base64url',
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($this->makeResponse(clientDataJson: $clientDataJson), $this->storedCredential('ES256'));
    }

    public function testRejectsWrongOrigin(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.get',
            $this->challenge,
            ['origin' => 'https://evil.example'],
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($this->makeResponse(clientDataJson: $clientDataJson), $this->storedCredential('ES256'));
    }

    public function testRejectsCrossOriginTrue(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.get',
            $this->challenge,
            [],
            true,
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($this->makeResponse(clientDataJson: $clientDataJson), $this->storedCredential('ES256'));
    }

    public function testRejectsInvalidExpectedContext(): void
    {
        $response = $this->makeResponse('ES256', 1);
        $credential = $this->storedCredential('ES256');

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($response, $credential, challenge: 'bad*value'));
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($response, $credential, origin: ''));
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($response, $credential, rpId: ''));
    }

    public function testRejectsWrongRpIdHash(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson('webauthn.get', $this->challenge);
        $authData = WebAuthnTestUtils::assertionAuthenticatorData(
            1,
            0x01,
            null,
            'example.com',
        );
        $response = WebAuthnTestUtils::assertionResponse(
            $this->challenge,
            'ES256',
            $authData,
            $clientDataJson,
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($response, $this->storedCredential('ES256'));
    }

    public function testRejectsMissingUserPresenceFlag(): void
    {
        $this->expectException(WebAuthnException::class);
        $this->verify(
            $this->makeResponse('ES256', 1, 0x00),
            $this->storedCredential('ES256'),
        );
    }

    public function testUserVerificationIsOptional(): void
    {
        $withoutUv = $this->verify(
            $this->makeResponse('ES256', 1, 0x01),
            $this->storedCredential('ES256'),
        );
        $withUv = $this->verify(
            $this->makeResponse('ES256', 1, 0x03),
            $this->storedCredential('ES256'),
        );

        self::assertFalse($withoutUv->userVerified);
        self::assertTrue($withUv->userVerified);
    }

    public function testRejectsAttestedCredentialDataInAssertion(): void
    {
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('ES256'),
            1,
        );
        $clientDataJson = WebAuthnTestUtils::clientDataJson('webauthn.get', $this->challenge);
        $response = WebAuthnTestUtils::assertionResponse(
            $this->challenge,
            'ES256',
            $authData,
            $clientDataJson,
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($response, $this->storedCredential('ES256'));
    }

    public function testRejectsCredentialIdMismatch(): void
    {
        $response = $this->makeResponse('ES256', 1, credentialId: 'other-credential');

        $this->expectException(WebAuthnException::class);
        $this->verify($response, $this->storedCredential('ES256'));
    }

    public function testRejectsTamperedAuthenticatorData(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson('webauthn.get', $this->challenge);
        $authData = WebAuthnTestUtils::assertionAuthenticatorData(1);
        $signature = WebAuthnTestUtils::sign(
            $authData . hash('sha256', $clientDataJson, true),
            'ES256',
        );
        $tamperedAuthData = $authData;
        $tamperedAuthData[36] = chr(ord($tamperedAuthData[36]) ^ 0x01);
        $response = new AssertionResponse(
            Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
            Base64Url::encode($clientDataJson),
            Base64Url::encode($tamperedAuthData),
            Base64Url::encode($signature),
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($response, $this->storedCredential('ES256'));
    }

    public function testRejectsTamperedClientData(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson('webauthn.get', $this->challenge);
        $authData = WebAuthnTestUtils::assertionAuthenticatorData(1);
        $signature = WebAuthnTestUtils::sign(
            $authData . hash('sha256', $clientDataJson, true),
            'ES256',
        );
        $tamperedClientData = $clientDataJson . ' ';
        $response = new AssertionResponse(
            Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
            Base64Url::encode($tamperedClientData),
            Base64Url::encode($authData),
            Base64Url::encode($signature),
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($response, $this->storedCredential('ES256'));
    }

    public function testRejectsWrongSignatureForBothAlgorithms(): void
    {
        foreach (['ES256' => str_repeat("\x00", 72), 'RS256' => str_repeat("\x00", 256)] as $algorithm => $signature) {
            $response = $this->makeResponse($algorithm, 1, signature: $signature);
            $this->assertThrows(
                WebAuthnException::class,
                fn() => $this->verify($response, $this->storedCredential($algorithm)),
            );
        }
    }

    public function testRejectsMalformedDerEcdsaSignatures(): void
    {
        $baseResponse = $this->makeResponse('ES256', 1);
        $validSignature = Base64Url::decode($baseResponse->signature);
        $malformed = [
            "\x30\x00",
            "{$validSignature}\x00",
            "\x30\x08\x02\x02\x00\x01\x02\x02\x00\x01",
            "\x30\x81\x06\x02\x01\x01\x02\x01\x01",
        ];

        foreach ($malformed as $bytes) {
            $response = new AssertionResponse(
                $baseResponse->credentialId,
                $baseResponse->clientDataJson,
                $baseResponse->authenticatorData,
                Base64Url::encode($bytes),
            );
            $this->assertThrows(
                WebAuthnException::class,
                fn() => $this->verify($response, $this->storedCredential('ES256')),
            );
        }
    }

    public function testRejectsRsaSignatureWithWrongLength(): void
    {
        $baseResponse = $this->makeResponse('RS256', 1);
        $validSignature = Base64Url::decode($baseResponse->signature);
        $response = new AssertionResponse(
            $baseResponse->credentialId,
            $baseResponse->clientDataJson,
            $baseResponse->authenticatorData,
            Base64Url::encode($validSignature . "\x00"),
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($response, $this->storedCredential('RS256'));
    }

    public function testRejectsInvalidStoredPublicKey(): void
    {
        $response = $this->makeResponse('ES256', 1);
        $invalidCredential = new StoredWebAuthnCredential(
            Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
            new WebAuthnPublicKey(
                WebAuthnAlgorithm::ES256,
                Base64Url::encode('not a public key'),
            ),
            0,
        );

        $this->expectException(WebAuthnException::class);
        $this->verify($response, $invalidCredential);
    }

    public function testRejectsStoredKeyAlgorithmMismatch(): void
    {
        $response = $this->makeResponse('ES256', 1);
        $mismatchedCredential = new StoredWebAuthnCredential(
            Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
            new WebAuthnPublicKey(
                WebAuthnAlgorithm::ES256,
                WebAuthnTestUtils::expectedSpkiBase64Url('RS256'),
            ),
            0,
        );

        $this->assertThrows(
            WebAuthnException::class,
            fn() => $this->verify($response, $mismatchedCredential),
        );

        $rsaResponse = $this->makeResponse('RS256', 1);
        $mismatchedRsaCredential = new StoredWebAuthnCredential(
            Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
            new WebAuthnPublicKey(
                WebAuthnAlgorithm::RS256,
                WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            ),
            0,
        );
        $this->assertThrows(
            WebAuthnException::class,
            fn() => $this->verify($rsaResponse, $mismatchedRsaCredential),
        );
    }

    public function testRejectsMalformedBase64UrlFields(): void
    {
        $validResponse = $this->makeResponse('ES256', 1);
        $credential = $this->storedCredential('ES256', 0);

        $malformedResponses = [
            new AssertionResponse(
                'bad*id',
                $validResponse->clientDataJson,
                $validResponse->authenticatorData,
                $validResponse->signature,
            ),
            new AssertionResponse(
                $validResponse->credentialId,
                'not*json',
                $validResponse->authenticatorData,
                $validResponse->signature,
            ),
            new AssertionResponse(
                $validResponse->credentialId,
                $validResponse->clientDataJson,
                'aGVsbG8=',
                $validResponse->signature,
            ),
            new AssertionResponse(
                $validResponse->credentialId,
                $validResponse->clientDataJson,
                $validResponse->authenticatorData,
                'aGVsbG8=',
            ),
        ];

        foreach ($malformedResponses as $response) {
            $this->assertThrows(
                WebAuthnException::class,
                fn() => $this->verify($response, $credential),
            );
        }

        $badStored = new StoredWebAuthnCredential(
            'bad*id',
            $credential->publicKey,
            0,
        );
        $this->assertThrows(
            WebAuthnException::class,
            fn() => $this->verify($validResponse, $badStored),
        );
    }

    public function testRejectsOversizedFields(): void
    {
        $validResponse = $this->makeResponse('ES256', 1);
        $credential = $this->storedCredential('ES256', 0);

        $oversizedAuthenticatorData = new AssertionResponse(
            $validResponse->credentialId,
            $validResponse->clientDataJson,
            Base64Url::encode(str_repeat("\x00", WebAuthnLimits::MAX_AUTHENTICATOR_DATA_BYTES + 1)),
            $validResponse->signature,
        );
        $this->assertThrows(
            WebAuthnException::class,
            fn() => $this->verify($oversizedAuthenticatorData, $credential),
        );

        $oversizedSignature = new AssertionResponse(
            $validResponse->credentialId,
            $validResponse->clientDataJson,
            $validResponse->authenticatorData,
            Base64Url::encode(str_repeat("\x00", WebAuthnLimits::MAX_SIGNATURE_BYTES + 1)),
        );
        $this->assertThrows(
            WebAuthnException::class,
            fn() => $this->verify($oversizedSignature, $credential),
        );

        $oversizedClientData = WebAuthnTestUtils::clientDataJson(
            'webauthn.get',
            $this->challenge,
            ['padding' => str_repeat('a', WebAuthnLimits::MAX_CLIENT_DATA_BYTES)],
        );
        $oversizedClientDataResponse = new AssertionResponse(
            $validResponse->credentialId,
            Base64Url::encode($oversizedClientData),
            $validResponse->authenticatorData,
            $validResponse->signature,
        );
        $this->assertThrows(
            WebAuthnException::class,
            fn() => $this->verify($oversizedClientDataResponse, $credential),
        );

        $oversizedCredentialId = new AssertionResponse(
            Base64Url::encode(str_repeat('c', WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES + 1)),
            $validResponse->clientDataJson,
            $validResponse->authenticatorData,
            $validResponse->signature,
        );
        $this->assertThrows(
            WebAuthnException::class,
            fn() => $this->verify($oversizedCredentialId, $credential),
        );
    }

    public function testAcceptsValidExtensionData(): void
    {
        $extensions = WebAuthnTestUtils::encodeCborMap([
            [
                WebAuthnTestUtils::encodeCborText('appid'),
                WebAuthnTestUtils::encodeCborInt(1),
            ],
        ]);
        $response = $this->makeResponse('ES256', 1, extensions: $extensions);

        $result = $this->verify($response, $this->storedCredential('ES256', 0));

        self::assertSame(1, $result->newSignCount);
    }

    public function testRejectsMalformedExtensionData(): void
    {
        $response = $this->makeResponse('ES256', 1, extensions: "\xFF");

        $this->expectException(WebAuthnException::class);
        $this->verify($response, $this->storedCredential('ES256', 0));
    }

    public function testRejectionMessageDoesNotExposeKeyOrSignatureMaterial(): void
    {
        $credential = $this->storedCredential('ES256', 0);
        $response = $this->makeResponse('ES256', 1, signature: str_repeat("\x00", 72));

        try {
            $this->verify($response, $credential);
            self::fail('Expected a WebAuthn assertion failure.');
        } catch (WebAuthnException $exception) {
            self::assertStringNotContainsString(
                $credential->publicKey->spkiBase64Url,
                $exception->getMessage(),
            );
            self::assertStringNotContainsString($response->signature, $exception->getMessage());
            self::assertStringNotContainsString($response->credentialId, $exception->getMessage());
        }
    }

    private function storedCredential(string $algorithm, int $signCount = 0): StoredWebAuthnCredential
    {
        $publicKey = $this->keyParser->parse(WebAuthnTestUtils::coseKeyBytes($algorithm));
        return new StoredWebAuthnCredential(
            Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
            $publicKey,
            $signCount,
        );
    }

    private function makeResponse(
        string $algorithm = 'ES256',
        int $signCount = 1,
        int $flags = 0x01,
        ?string $extensions = null,
        ?string $clientDataJson = null,
        ?string $authData = null,
        ?string $signature = null,
        string $credentialId = WebAuthnTestUtils::CREDENTIAL_ID,
    ): AssertionResponse {
        $clientDataJson ??= WebAuthnTestUtils::clientDataJson('webauthn.get', $this->challenge);
        $authData ??= WebAuthnTestUtils::assertionAuthenticatorData($signCount, $flags, $extensions);
        return WebAuthnTestUtils::assertionResponse(
            $this->challenge,
            $algorithm,
            $authData,
            $clientDataJson,
            $credentialId,
            $signature,
        );
    }

    private function verify(
        AssertionResponse $response,
        StoredWebAuthnCredential $credential,
        ?string $challenge = null,
        string $origin = WebAuthnTestUtils::ORIGIN,
        string $rpId = WebAuthnTestUtils::RP_ID,
    ): AssertionResult {
        return $this->verifier->verifyAssertion(
            $challenge ?? $this->challenge,
            $origin,
            $rpId,
            $response,
            $credential,
        );
    }
}
