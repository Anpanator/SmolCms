<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request\WebAuthn;

use InvalidArgumentException;
use SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload;
use SmolCms\Service\WebAuthn\AssertionResponse;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\TestUtils\SimpleTestCase;

class WebAuthnAssertionPayloadTest extends SimpleTestCase
{
    private const string CREDENTIAL_ID = 'credential-id';
    private const string CLIENT_DATA = '{"type":"webauthn.get"}';
    private const string AUTHENTICATOR_DATA = 'authenticator-data';
    private const string SIGNATURE = 'signature-bytes';
    private const string USER_HANDLE = 'user-handle';

    public function testNullPayloadIsAbsent(): void
    {
        self::assertNull(WebAuthnAssertionPayload::parse(null));
    }

    public function testNestedBrowserShapeParsesIntoAssertionResponse(): void
    {
        $response = WebAuthnAssertionPayload::parse(self::nestedPayload());

        self::assertInstanceOf(AssertionResponse::class, $response);
        self::assertSame(Base64Url::encode(self::CREDENTIAL_ID), $response->credentialId);
        self::assertSame(Base64Url::encode(self::CLIENT_DATA), $response->clientDataJson);
        self::assertSame(Base64Url::encode(self::AUTHENTICATOR_DATA), $response->authenticatorData);
        self::assertSame(Base64Url::encode(self::SIGNATURE), $response->signature);
    }

    public function testFlatShapeParsesWithAndWithoutOptionalFields(): void
    {
        $flat = self::responseFields();
        $flat['id'] = Base64Url::encode(self::CREDENTIAL_ID);
        $flat['rawId'] = Base64Url::encode(self::CREDENTIAL_ID);
        $flat['type'] = 'public-key';

        $response = WebAuthnAssertionPayload::parse($flat);
        self::assertInstanceOf(AssertionResponse::class, $response);
        self::assertSame(Base64Url::encode(self::CREDENTIAL_ID), $response->credentialId);
        self::assertSame(Base64Url::encode(self::SIGNATURE), $response->signature);

        unset($flat['id'], $flat['userHandle']);
        $withoutOptional = WebAuthnAssertionPayload::parse($flat);
        self::assertInstanceOf(AssertionResponse::class, $withoutOptional);
        self::assertSame(Base64Url::encode(self::CLIENT_DATA), $withoutOptional->clientDataJson);
    }

    public function testOptionalUserHandleMayBeNullEmptyOrBounded(): void
    {
        $nested = self::nestedPayload();
        $nested['response']['userHandle'] = null;
        self::assertInstanceOf(AssertionResponse::class, WebAuthnAssertionPayload::parse($nested));

        $nested['response']['userHandle'] = '';
        self::assertInstanceOf(AssertionResponse::class, WebAuthnAssertionPayload::parse($nested));

        $nested['response']['userHandle'] = Base64Url::encode(
            str_repeat('u', WebAuthnLimits::MAX_USER_HANDLE_BYTES),
        );
        self::assertInstanceOf(AssertionResponse::class, WebAuthnAssertionPayload::parse($nested));

        $nested['response']['userHandle'] = Base64Url::encode(
            str_repeat('u', WebAuthnLimits::MAX_USER_HANDLE_BYTES + 1),
        );
        $this->assertInvalid($nested);
    }

    public function testMaximumSizedBase64UrlFieldsAreAccepted(): void
    {
        $payload = self::nestedPayload(
            responseOverrides: [
                'clientDataJSON' => Base64Url::encode(
                    str_repeat('c', WebAuthnLimits::MAX_CLIENT_DATA_BYTES),
                ),
                'authenticatorData' => Base64Url::encode(
                    str_repeat('a', WebAuthnLimits::MAX_AUTHENTICATOR_DATA_BYTES),
                ),
                'signature' => Base64Url::encode(
                    str_repeat('s', WebAuthnLimits::MAX_SIGNATURE_BYTES),
                ),
            ],
            credentialId: Base64Url::encode(
                str_repeat('i', WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES),
            ),
        );

        self::assertInstanceOf(AssertionResponse::class, WebAuthnAssertionPayload::parse($payload));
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
                'authenticatorData' => Base64Url::encode(
                    str_repeat('a', WebAuthnLimits::MAX_AUTHENTICATOR_DATA_BYTES + 1),
                ),
            ]),
            self::nestedPayload(responseOverrides: [
                'signature' => Base64Url::encode(
                    str_repeat('s', WebAuthnLimits::MAX_SIGNATURE_BYTES + 1),
                ),
            ]),
        ];

        foreach ($cases as $payload) {
            $this->assertInvalid($payload);
        }
    }

    public function testMalformedShapesAndFieldsAreRejected(): void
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
            [...$nested, 'response' => 'not-an-object'],
            [...$nested, 'response' => []],
            [...$nested, 'response' => [...$nested['response'], 'extra' => true]],
            [...$nested, 'response' => array_diff_key($nested['response'], ['clientDataJSON' => true])],
            [...$nested, 'response' => array_diff_key($nested['response'], ['authenticatorData' => true])],
            [...$nested, 'response' => array_diff_key($nested['response'], ['signature' => true])],
            [...$nested, 'response' => [...$nested['response'], 'clientDataJSON' => 42]],
            [...$nested, 'response' => [...$nested['response'], 'signature' => 'not+base64url/']],
            [...$nested, 'response' => [...$nested['response'], 'signature' => 'A']],
            [...$nested, 'response' => [...$nested['response'], 'signature' => 'AB']],
            [...$nested, 'response' => [...$nested['response'], 'signature' => Base64Url::encode('x') . '=']],
            [...$nested, 'response' => [...$nested['response'], 'signature' => ' ' . Base64Url::encode('x')]],
            [...$nested, 'response' => [...$nested['response'], 'userHandle' => 42]],
            [...$flat, 'extra' => true],
            array_diff_key($flat, ['rawId' => true]),
            array_diff_key($flat, ['type' => true]),
            array_diff_key($flat, ['clientDataJSON' => true]),
            array_diff_key($flat, ['authenticatorData' => true]),
            array_diff_key($flat, ['signature' => true]),
            [...$flat, 'type' => 'other'],
            [...$flat, 'id' => Base64Url::encode('other-id')],
            [...$flat, 'signature' => ''],
            [...$flat, 'clientDataJSON' => 'not_base64url!'],
            [...$flat, 'authenticatorData' => ['not-a-string']],
            [...$flat, 'response' => self::responseFields()],
        ];

        foreach ($cases as $index => $payload) {
            $this->assertInvalid($payload, "case $index");
        }
    }

    public function testInvalidPayloadMessageDoesNotEchoInput(): void
    {
        $secret = 'secret-assertion-value+/';
        try {
            WebAuthnAssertionPayload::parse([
                ...self::nestedPayload(),
                'signature' => $secret,
            ]);
            self::fail('Invalid payload must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('WebAuthn assertion payload is invalid.', $exception->getMessage());
            self::assertStringNotContainsString($secret, $exception->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private static function nestedPayload(
        array $responseOverrides = [],
        ?string $credentialId = null,
    ): array {
        $credentialId ??= Base64Url::encode(self::CREDENTIAL_ID);
        return [
            'id' => $credentialId,
            'rawId' => $credentialId,
            'type' => 'public-key',
            'response' => [
                ...self::responseFields(),
                ...$responseOverrides,
            ],
        ];
    }

    /** @return array<string, string> */
    private static function responseFields(): array
    {
        return [
            'clientDataJSON' => Base64Url::encode(self::CLIENT_DATA),
            'authenticatorData' => Base64Url::encode(self::AUTHENTICATOR_DATA),
            'signature' => Base64Url::encode(self::SIGNATURE),
            'userHandle' => Base64Url::encode(self::USER_HANDLE),
        ];
    }

    private function assertInvalid(mixed $payload, string $message = ''): void
    {
        try {
            WebAuthnAssertionPayload::parse($payload);
            self::fail('Expected invalid WebAuthn assertion payload ' . $message);
        } catch (InvalidArgumentException $exception) {
            self::assertSame('WebAuthn assertion payload is invalid.', $exception->getMessage());
        }
    }
}
