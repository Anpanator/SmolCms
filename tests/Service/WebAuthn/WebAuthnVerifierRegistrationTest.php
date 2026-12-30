<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\WebAuthn;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\RegistrationResponse;
use SmolCms\Service\WebAuthn\RegistrationResult;
use SmolCms\Service\WebAuthn\WebAuthnAlgorithm;
use SmolCms\Service\WebAuthn\WebAuthnException;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\Service\WebAuthn\WebAuthnVerifier;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\WebAuthnTestUtils;

class WebAuthnVerifierRegistrationTest extends SimpleTestCase
{
    use AssertThrowsTrait;

    private WebAuthnVerifier $verifier;
    private string $challenge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->verifier = new WebAuthnVerifier();
        $this->challenge = Base64Url::encode(hash('sha256', 'test-challenge', true));
    }

    public function testVerifiesEs256RegistrationAndExtractsCredentialData(): void
    {
        $response = WebAuthnTestUtils::registrationResponse(
            $this->challenge,
            'ES256',
            WebAuthnTestUtils::CREDENTIAL_ID,
            ['usb', 'internal'],
            7,
        );

        $result = $this->verify($response);

        self::assertSame(
            Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
            $result->credentialId,
        );
        self::assertSame(WebAuthnAlgorithm::ES256, $result->algorithm());
        self::assertSame(WebAuthnAlgorithm::ES256, $result->publicKey->algorithm);
        self::assertSame(WebAuthnTestUtils::expectedSpkiBase64Url('ES256'), $result->spkiBase64Url());
        self::assertSame(7, $result->signCount);
        self::assertSame(['usb', 'internal'], $result->transports);
    }

    public function testVerifiesRs256RegistrationWithoutTransports(): void
    {
        $response = WebAuthnTestUtils::registrationResponse(
            $this->challenge,
            'RS256',
            WebAuthnTestUtils::CREDENTIAL_ID,
            null,
            0,
        );

        $result = $this->verify($response);

        self::assertSame(WebAuthnAlgorithm::RS256, $result->publicKey->algorithm);
        self::assertSame(WebAuthnTestUtils::expectedSpkiBase64Url('RS256'), $result->spkiBase64Url());
        self::assertSame(0, $result->signCount);
        self::assertNull($result->transports);
    }

    public function testEmptyTransportsNormalizeToNull(): void
    {
        $result = $this->verify(
            WebAuthnTestUtils::registrationResponse(
                $this->challenge,
                'ES256',
                WebAuthnTestUtils::CREDENTIAL_ID,
                [],
            ),
        );

        self::assertNull($result->transports);
    }

    public function testAcceptsMissingCrossOriginFieldAndUserVerifiedFlag(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.create',
            $this->challenge,
            [],
            null,
        );
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('ES256'),
            0,
            0x02,
        );

        $result = $this->verify(WebAuthnTestUtils::registrationResponse(
            $this->challenge,
            clientDataJson: $clientDataJson,
            authData: $authData,
        ));

        self::assertSame(WebAuthnTestUtils::CREDENTIAL_ID, Base64Url::decode($result->credentialId));
    }

    public function testAcceptsOtherAttestationFormatsWithoutValidatingStatements(): void
    {
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('ES256'),
        );
        $statement = WebAuthnTestUtils::encodeCborMap([
            [
                WebAuthnTestUtils::encodeCborText('alg'),
                WebAuthnTestUtils::encodeCborInt(-7),
            ],
            [
                WebAuthnTestUtils::encodeCborText('sig'),
                WebAuthnTestUtils::encodeCborBytes("\x01\x02"),
            ],
        ]);
        $attestationObject = WebAuthnTestUtils::attestationObject($authData, 'packed', $statement);

        $result = $this->verify(WebAuthnTestUtils::registrationResponse(
            $this->challenge,
            attestationObject: $attestationObject,
        ));

        self::assertSame(
            WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            $result->spkiBase64Url(),
        );
    }

    public function testAcceptsValidExtensionData(): void
    {
        $extensions = WebAuthnTestUtils::encodeCborMap([
            [
                WebAuthnTestUtils::encodeCborText('credProps'),
                WebAuthnTestUtils::encodeCborMap([
                    [
                        WebAuthnTestUtils::encodeCborText('rk'),
                        WebAuthnTestUtils::encodeCborInt(1),
                    ],
                ]),
            ],
        ]);
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('ES256'),
            0,
            0,
            $extensions,
        );

        $result = $this->verify(WebAuthnTestUtils::registrationResponse(
            $this->challenge,
            authData: $authData,
        ));

        self::assertSame(WebAuthnAlgorithm::ES256, $result->algorithm());
    }

    public function testRejectsWrongClientDataType(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.get',
            $this->challenge,
        );

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            WebAuthnTestUtils::registrationResponse(
                $this->challenge,
                clientDataJson: $clientDataJson,
            ),
        ));
    }

    public function testRejectsWrongChallenge(): void
    {
        $otherChallenge = Base64Url::encode(str_repeat("\x99", 32));
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.create',
            $otherChallenge,
        );

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            WebAuthnTestUtils::registrationResponse(
                $this->challenge,
                clientDataJson: $clientDataJson,
            ),
        ));
    }

    public function testRejectsMalformedChallengeInClientData(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.create',
            'not*base64url',
        );

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            WebAuthnTestUtils::registrationResponse(
                $this->challenge,
                clientDataJson: $clientDataJson,
            ),
        ));
    }

    public function testRejectsInvalidExpectedContext(): void
    {
        $response = WebAuthnTestUtils::registrationResponse($this->challenge);

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($response, challenge: 'bad*value'));
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($response, origin: ''));
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($response, rpId: ''));
    }

    public function testRejectsWrongOrigin(): void
    {
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.create',
            $this->challenge,
            ['origin' => 'https://evil.example'],
        );

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            WebAuthnTestUtils::registrationResponse(
                $this->challenge,
                clientDataJson: $clientDataJson,
            ),
        ));
    }

    public function testRejectsCrossOriginTrueOrNonBoolean(): void
    {
        $crossOriginTrue = WebAuthnTestUtils::clientDataJson(
            'webauthn.create',
            $this->challenge,
            [],
            true,
        );
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            WebAuthnTestUtils::registrationResponse(
                $this->challenge,
                clientDataJson: $crossOriginTrue,
            ),
        ));

        $crossOriginString = WebAuthnTestUtils::clientDataJson(
            'webauthn.create',
            $this->challenge,
            ['crossOrigin' => 'false'],
            null,
        );
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            WebAuthnTestUtils::registrationResponse(
                $this->challenge,
                clientDataJson: $crossOriginString,
            ),
        ));
    }

    #[DataProvider('invalidClientDataJsonProvider')]
    public function testRejectsInvalidClientDataJson(string $clientDataJson): void
    {
        $this->expectException(WebAuthnException::class);
        $this->verify(WebAuthnTestUtils::registrationResponse(
            $this->challenge,
            clientDataJson: $clientDataJson,
        ));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidClientDataJsonProvider(): array
    {
        return [
            'malformed json' => ['{'],
            'json array' => ['[]'],
            'json string' => ['"text"'],
            'missing type' => ['{"challenge":"YQ","origin":"https://localhost:8443"}'],
            'non-string type' => ['{"type":1,"challenge":"YQ","origin":"https://localhost:8443"}'],
            'non-string challenge' => ['{"type":"webauthn.create","challenge":1,"origin":"https://localhost:8443"}'],
            'non-string origin' => ['{"type":"webauthn.create","challenge":"YQ","origin":1}'],
        ];
    }

    public function testRejectsWrongRpIdHash(): void
    {
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('ES256'),
            rpId: 'example.com',
        );

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            WebAuthnTestUtils::registrationResponse(
                $this->challenge,
                authData: $authData,
            ),
        ));
    }

    public function testRejectsMissingUserPresenceFlag(): void
    {
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('ES256'),
        );
        $authData[32] = chr(ord($authData[32]) & ~0x01);
        $attestationObject = WebAuthnTestUtils::attestationObject($authData);

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            new RegistrationResponse(
                Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
                Base64Url::encode(WebAuthnTestUtils::clientDataJson('webauthn.create', $this->challenge)),
                Base64Url::encode($attestationObject),
            ),
        ));
    }

    public function testRejectsMissingAttestedCredentialFlag(): void
    {
        $authData = WebAuthnTestUtils::assertionAuthenticatorData(0, 0x01);
        $attestationObject = WebAuthnTestUtils::attestationObject($authData);

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            new RegistrationResponse(
                Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
                Base64Url::encode(WebAuthnTestUtils::clientDataJson('webauthn.create', $this->challenge)),
                Base64Url::encode($attestationObject),
            ),
        ));
    }

    public function testRejectsCredentialIdMismatch(): void
    {
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('ES256'),
        );
        $attestationObject = WebAuthnTestUtils::attestationObject($authData);

        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            new RegistrationResponse(
                Base64Url::encode('different-credential'),
                Base64Url::encode(WebAuthnTestUtils::clientDataJson('webauthn.create', $this->challenge)),
                Base64Url::encode($attestationObject),
            ),
        ));
    }

    #[DataProvider('invalidAttestationObjectProvider')]
    public function testRejectsInvalidAttestationObjects(string $attestationObject): void
    {
        $this->expectException(WebAuthnException::class);
        $this->verify(new RegistrationResponse(
            Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID),
            Base64Url::encode(WebAuthnTestUtils::clientDataJson('webauthn.create', $this->challenge)),
            Base64Url::encode($attestationObject),
        ));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidAttestationObjectProvider(): array
    {
        $authData = WebAuthnTestUtils::registrationAuthenticatorData(
            WebAuthnTestUtils::CREDENTIAL_ID,
            WebAuthnTestUtils::coseKeyBytes('ES256'),
        );
        $valid = WebAuthnTestUtils::attestationObject($authData);
        $statement = WebAuthnTestUtils::encodeCborMap([]);
        $ecKey = WebAuthnTestUtils::coseKeyMap('ES256');
        $unsupportedAlgorithmKey = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborInt(2)],
            [WebAuthnTestUtils::encodeCborInt(3), WebAuthnTestUtils::encodeCborInt(-35)],
            [WebAuthnTestUtils::encodeCborInt(-1), WebAuthnTestUtils::encodeCborInt(1)],
            [WebAuthnTestUtils::encodeCborInt(-2), WebAuthnTestUtils::encodeCborBytes($ecKey[-2])],
            [WebAuthnTestUtils::encodeCborInt(-3), WebAuthnTestUtils::encodeCborBytes($ecKey[-3])],
        ]);
        $textLabeledKey = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborText('1'), WebAuthnTestUtils::encodeCborInt(2)],
            [WebAuthnTestUtils::encodeCborText('3'), WebAuthnTestUtils::encodeCborInt(-7)],
            [WebAuthnTestUtils::encodeCborText('-1'), WebAuthnTestUtils::encodeCborInt(1)],
            [WebAuthnTestUtils::encodeCborText('-2'), WebAuthnTestUtils::encodeCborBytes($ecKey[-2])],
            [WebAuthnTestUtils::encodeCborText('-3'), WebAuthnTestUtils::encodeCborBytes($ecKey[-3])],
        ]);

        return [
            'not cbor map' => [WebAuthnTestUtils::encodeCborInt(1)],
            'empty cbor array' => [WebAuthnTestUtils::encodeCborArray([])],
            'empty map' => [WebAuthnTestUtils::encodeCborMap([])],
            'missing fmt' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'extra field' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
                [WebAuthnTestUtils::encodeCborText('extra'), WebAuthnTestUtils::encodeCborInt(1)],
            ])],
            'byte-string fmt' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborBytes('none')],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'byte-string attestation key' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborBytes('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'empty-array attStmt' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [
                    WebAuthnTestUtils::encodeCborText('attStmt'),
                    WebAuthnTestUtils::encodeCborArray([]),
                ],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'integer-key attestation statement' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [
                    WebAuthnTestUtils::encodeCborText('attStmt'),
                    WebAuthnTestUtils::encodeCborMap([
                        [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborInt(2)],
                    ]),
                ],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'byte-string-key attestation statement' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [
                    WebAuthnTestUtils::encodeCborText('attStmt'),
                    WebAuthnTestUtils::encodeCborMap([
                        [
                            WebAuthnTestUtils::encodeCborBytes('alg'),
                            WebAuthnTestUtils::encodeCborInt(-7),
                        ],
                    ]),
                ],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'text-string authData field' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborText($authData)],
            ])],
            'text-label credential public key' => [WebAuthnTestUtils::attestationObject(
                WebAuthnTestUtils::registrationAuthenticatorData(
                    WebAuthnTestUtils::CREDENTIAL_ID,
                    $textLabeledKey,
                ),
            )],
            'empty fmt' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('')],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'long fmt' => [WebAuthnTestUtils::encodeCborMap([
                [
                    WebAuthnTestUtils::encodeCborText('fmt'),
                    WebAuthnTestUtils::encodeCborText(
                        str_repeat('a', WebAuthnLimits::MAX_ATTESTATION_FORMAT_BYTES + 1),
                    ),
                ],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'fmt not text' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborInt(1)],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'attStmt array' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [
                    WebAuthnTestUtils::encodeCborText('attStmt'),
                    WebAuthnTestUtils::encodeCborArray([WebAuthnTestUtils::encodeCborInt(1)]),
                ],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'attStmt not map' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [
                    WebAuthnTestUtils::encodeCborText('attStmt'),
                    WebAuthnTestUtils::encodeCborText('not a map'),
                ],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'authData not bytes' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborInt(1)],
            ])],
            'empty authData' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes('')],
            ])],
            'duplicate map key' => [WebAuthnTestUtils::encodeCborMap([
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [WebAuthnTestUtils::encodeCborText('fmt'), WebAuthnTestUtils::encodeCborText('none')],
                [WebAuthnTestUtils::encodeCborText('attStmt'), $statement],
                [WebAuthnTestUtils::encodeCborText('authData'), WebAuthnTestUtils::encodeCborBytes($authData)],
            ])],
            'trailing cbor data' => [$valid . "\x00"],
            'malformed cbor' => ["\xFF"],
            'trailing authenticator data' => [WebAuthnTestUtils::attestationObject($authData . "\x00")],
            'malformed extension cb' => [WebAuthnTestUtils::attestationObject(
                WebAuthnTestUtils::registrationAuthenticatorData(
                    WebAuthnTestUtils::CREDENTIAL_ID,
                    WebAuthnTestUtils::coseKeyBytes('ES256'),
                    0,
                    0,
                    "\xFF",
                ),
            )],
            'invalid credential public key' => [WebAuthnTestUtils::attestationObject(
                WebAuthnTestUtils::registrationAuthenticatorData(
                    WebAuthnTestUtils::CREDENTIAL_ID,
                    WebAuthnTestUtils::coseKeyBytes('ES256') . "\x00",
                ),
            )],
            'unsupported credential algorithm' => [WebAuthnTestUtils::attestationObject(
                WebAuthnTestUtils::registrationAuthenticatorData(
                    WebAuthnTestUtils::CREDENTIAL_ID,
                    $unsupportedAlgorithmKey,
                ),
            )],
        ];
    }

    public function testRejectsMalformedBase64UrlFields(): void
    {
        $validResponse = WebAuthnTestUtils::registrationResponse($this->challenge);

        $badCredentialId = new RegistrationResponse(
            'YQ==',
            $validResponse->clientDataJson,
            $validResponse->attestationObject,
        );
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($badCredentialId));

        $badClientData = new RegistrationResponse(
            $validResponse->credentialId,
            'not*base64',
            $validResponse->attestationObject,
        );
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($badClientData));

        $badAttestation = new RegistrationResponse(
            $validResponse->credentialId,
            $validResponse->clientDataJson,
            'aGVsbG8=',
        );
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($badAttestation));

        $emptyCredentialId = new RegistrationResponse(
            '',
            $validResponse->clientDataJson,
            $validResponse->attestationObject,
        );
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($emptyCredentialId));
    }

    public function testRejectsOversizedFields(): void
    {
        $validResponse = WebAuthnTestUtils::registrationResponse($this->challenge);

        $oversizedCredentialId = new RegistrationResponse(
            Base64Url::encode(str_repeat('c', WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES + 1)),
            $validResponse->clientDataJson,
            $validResponse->attestationObject,
        );
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($oversizedCredentialId));

        $oversizedClientData = WebAuthnTestUtils::clientDataJson(
            'webauthn.create',
            $this->challenge,
            ['padding' => str_repeat('a', WebAuthnLimits::MAX_CLIENT_DATA_BYTES)],
        );
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify(
            WebAuthnTestUtils::registrationResponse(
                $this->challenge,
                clientDataJson: $oversizedClientData,
            ),
        ));

        $oversizedAttestation = new RegistrationResponse(
            $validResponse->credentialId,
            $validResponse->clientDataJson,
            Base64Url::encode(str_repeat("\x00", WebAuthnLimits::MAX_ATTESTATION_OBJECT_BYTES + 1)),
        );
        $this->assertThrows(WebAuthnException::class, fn() => $this->verify($oversizedAttestation));
    }

    #[DataProvider('invalidTransportsProvider')]
    public function testRejectsInvalidTransports(?array $transports): void
    {
        $this->expectException(WebAuthnException::class);
        $this->verify(WebAuthnTestUtils::registrationResponse(
            $this->challenge,
            transports: $transports,
        ));
    }

    /**
     * @return array<string, array{0: array<array-key, mixed>}>
     */
    public static function invalidTransportsProvider(): array
    {
        return [
            'duplicate' => [['usb', 'usb']],
            'unknown' => [['serial']],
            'non-string' => [[1]],
            'associative' => [['first' => 'usb']],
            'too many' => [['usb', 'nfc', 'ble', 'smart-card', 'hybrid', 'internal', 'usb']],
        ];
    }

    private function verify(
        RegistrationResponse $response,
        ?string $challenge = null,
        string $origin = WebAuthnTestUtils::ORIGIN,
        string $rpId = WebAuthnTestUtils::RP_ID,
    ): RegistrationResult {
        return $this->verifier->verifyRegistration(
            $challenge ?? $this->challenge,
            $origin,
            $rpId,
            $response,
        );
    }
}
