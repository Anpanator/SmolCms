<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request\WebAuthn;

use InvalidArgumentException;
use SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\RegistrationResponse;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\TestUtils\SimpleTestCase;

class WebAuthnRegistrationPayloadTest extends SimpleTestCase
{
    private const string CREDENTIAL_ID = 'credential-id';
    private const string CLIENT_DATA = '{"type":"webauthn.create"}';
    private const string ATTESTATION_OBJECT = 'attestation-object';

    public function testNullPayloadIsAbsent(): void
    {
        self::assertNull(WebAuthnRegistrationPayload::parse(null));
    }

    public function testNestedBrowserShapeParsesIntoRegistrationResponse(): void
    {
        $response = WebAuthnRegistrationPayload::parse(self::nestedPayload(
            transports: ['usb', 'internal'],
        ));

        self::assertInstanceOf(RegistrationResponse::class, $response);
        self::assertSame(Base64Url::encode(self::CREDENTIAL_ID), $response->credentialId);
        self::assertSame(Base64Url::encode(self::CLIENT_DATA), $response->clientDataJson);
        self::assertSame(Base64Url::encode(self::ATTESTATION_OBJECT), $response->attestationObject);
        self::assertSame(['usb', 'internal'], $response->transports);
    }

    public function testFlatShapeParsesWithAndWithoutOptionalFields(): void
    {
        $flat = self::responseFields();
        $flat['id'] = Base64Url::encode(self::CREDENTIAL_ID);
        $flat['rawId'] = Base64Url::encode(self::CREDENTIAL_ID);
        $flat['type'] = 'public-key';

        $response = WebAuthnRegistrationPayload::parse($flat);
        self::assertInstanceOf(RegistrationResponse::class, $response);
        self::assertSame(Base64Url::encode(self::CREDENTIAL_ID), $response->credentialId);
        self::assertSame(Base64Url::encode(self::ATTESTATION_OBJECT), $response->attestationObject);
        self::assertNull($response->transports);

        unset($flat['id']);
        $flat['transports'] = ['usb'];
        $withoutId = WebAuthnRegistrationPayload::parse($flat);
        self::assertInstanceOf(RegistrationResponse::class, $withoutId);
        self::assertSame(['usb'], $withoutId->transports);
    }

    public function testOptionalTransportsMayBeAbsentNullEmptyOrBounded(): void
    {
        $nested = self::nestedPayload();
        unset($nested['response']['transports']);
        self::assertNull(WebAuthnRegistrationPayload::parse($nested)?->transports);

        $nullTransports = self::nestedPayload();
        $nullTransports['response']['transports'] = null;
        self::assertNull(WebAuthnRegistrationPayload::parse($nullTransports)?->transports);

        $emptyTransports = self::nestedPayload();
        $emptyTransports['response']['transports'] = [];
        self::assertNull(WebAuthnRegistrationPayload::parse($emptyTransports)?->transports);

        $allTransports = self::nestedPayload();
        $allTransports['response']['transports'] = WebAuthnLimits::ALLOWED_TRANSPORTS;
        self::assertSame(
            WebAuthnLimits::ALLOWED_TRANSPORTS,
            WebAuthnRegistrationPayload::parse($allTransports)?->transports,
        );
    }

    public function testMaximumSizedBase64UrlFieldsAreAccepted(): void
    {
        $payload = self::nestedPayload(
            responseOverrides: [
                'clientDataJSON' => Base64Url::encode(
                    str_repeat('c', WebAuthnLimits::MAX_CLIENT_DATA_BYTES),
                ),
                'attestationObject' => Base64Url::encode(
                    str_repeat('a', WebAuthnLimits::MAX_ATTESTATION_OBJECT_BYTES),
                ),
            ],
            credentialId: Base64Url::encode(
                str_repeat('i', WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES),
            ),
        );

        self::assertInstanceOf(RegistrationResponse::class, WebAuthnRegistrationPayload::parse($payload));
    }

    public function testOversizedFieldsAreRejected(): void
    {
        $cases = [
            self::nestedPayload(
                credentialId: Base64Url::encode(
                    str_repeat('i', WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES + 1),
                ),
            ),
            self::nestedPayload(responseOverrides: [
                'clientDataJSON' => Base64Url::encode(
                    str_repeat('c', WebAuthnLimits::MAX_CLIENT_DATA_BYTES + 1),
                ),
            ]),
            self::nestedPayload(responseOverrides: [
                'attestationObject' => Base64Url::encode(
                    str_repeat('a', WebAuthnLimits::MAX_ATTESTATION_OBJECT_BYTES + 1),
                ),
            ]),
        ];

        foreach ($cases as $payload) {
            $this->assertInvalid($payload);
        }
    }

    public function testMalformedShapesFieldsAndTransportsAreRejected(): void
    {
        $nested = self::nestedPayload();
        $flat = self::responseFields();
        $flat['type'] = 'public-key';
        $flat['rawId'] = Base64Url::encode(self::CREDENTIAL_ID);

        $cases = [
            [],
            'not-an-object',
            123,
            ['unexpected' => 'value'],
            [...$nested, 'extra' => true],
            array_diff_key($nested, ['id' => true]),
            array_diff_key($nested, ['rawId' => true]),
            array_diff_key($nested, ['type' => true]),
            array_diff_key($nested, ['response' => true]),
            [...$nested, 'type' => 'public-key-other'],
            [...$nested, 'type' => null],
            [...$nested, 'id' => Base64Url::encode('other-id')],
            [...$nested, 'id' => 'not base64url'],
            [...$nested, 'response' => 'not-an-object'],
            [...$nested, 'response' => []],
            [...$nested, 'response' => [...$nested['response'], 'extra' => true]],
            [...$nested, 'response' => array_diff_key($nested['response'], ['clientDataJSON' => true])],
            [...$nested, 'response' => array_diff_key($nested['response'], ['attestationObject' => true])],
            [...$nested, 'response' => [...$nested['response'], 'clientDataJSON' => 42]],
            [...$nested, 'response' => [...$nested['response'], 'attestationObject' => '']],
            [...$nested, 'response' => [...$nested['response'], 'attestationObject' => 'not+base64url/']],
            [...$nested, 'response' => [...$nested['response'], 'attestationObject' => 'A']],
            [...$nested, 'response' => [...$nested['response'], 'attestationObject' => 'AB']],
            [...$nested, 'response' => [...$nested['response'], 'attestationObject' => Base64Url::encode('x') . '=']],
            [...$nested, 'response' => [...$nested['response'], 'attestationObject' => ' ' . Base64Url::encode('x')]],
            [...$nested, 'response' => [...$nested['response'], 'transports' => 'usb']],
            [...$nested, 'response' => [...$nested['response'], 'transports' => ['usb', 'usb']]],
            [...$nested, 'response' => [...$nested['response'], 'transports' => ['unknown']]],
            [...$nested, 'response' => [...$nested['response'], 'transports' => [42]]],
            [...$nested, 'response' => [...$nested['response'], 'transports' => ['usb' => 'usb']]],
            [...$nested, 'response' => [
                ...$nested['response'],
                'transports' => array_fill(0, WebAuthnLimits::MAX_TRANSPORTS + 1, 'usb'),
            ]],
            [...$flat, 'extra' => true],
            array_diff_key($flat, ['rawId' => true]),
            array_diff_key($flat, ['type' => true]),
            array_diff_key($flat, ['clientDataJSON' => true]),
            array_diff_key($flat, ['attestationObject' => true]),
            [...$flat, 'type' => 'other'],
            [...$flat, 'id' => Base64Url::encode('other-id')],
            [...$flat, 'clientDataJSON' => ''],
            [...$flat, 'clientDataJSON' => 'not_base64url!'],
            [...$flat, 'attestationObject' => ['not-a-string']],
            [...$flat, 'response' => self::responseFields()],
        ];

        foreach ($cases as $index => $payload) {
            $this->assertInvalid($payload, "case $index");
        }
    }

    public function testInvalidPayloadMessageDoesNotEchoInput(): void
    {
        $secret = 'secret-registration-value+/';
        try {
            WebAuthnRegistrationPayload::parse([
                ...self::nestedPayload(),
                'attestationObject' => $secret,
            ]);
            self::fail('Invalid payload must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('WebAuthn registration payload is invalid.', $exception->getMessage());
            self::assertStringNotContainsString($secret, $exception->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $responseOverrides
     * @return array<string, mixed>
     */
    private static function nestedPayload(
        array $responseOverrides = [],
        ?string $credentialId = null,
        ?array $transports = null,
    ): array {
        $credentialId ??= Base64Url::encode(self::CREDENTIAL_ID);
        $response = [...self::responseFields(), ...$responseOverrides];
        if ($transports !== null) {
            $response['transports'] = $transports;
        }
        return [
            'id' => $credentialId,
            'rawId' => $credentialId,
            'type' => 'public-key',
            'response' => $response,
        ];
    }

    /** @return array<string, string> */
    private static function responseFields(): array
    {
        return [
            'clientDataJSON' => Base64Url::encode(self::CLIENT_DATA),
            'attestationObject' => Base64Url::encode(self::ATTESTATION_OBJECT),
        ];
    }

    private function assertInvalid(mixed $payload, string $message = ''): void
    {
        try {
            WebAuthnRegistrationPayload::parse($payload);
            self::fail('Expected invalid WebAuthn registration payload ' . $message);
        } catch (InvalidArgumentException $exception) {
            self::assertSame('WebAuthn registration payload is invalid.', $exception->getMessage());
        }
    }
}
