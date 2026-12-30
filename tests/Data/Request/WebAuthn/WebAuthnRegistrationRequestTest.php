<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request\WebAuthn;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationRequest;
use SmolCms\Service\Validation\Validator;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

class WebAuthnRegistrationRequestTest extends SimpleTestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new Validator(new TestServiceResolver());
    }

    public function testNameAndNestedOrFlatCredentialAreValid(): void
    {
        $id = Base64Url::encode('credential');
        $response = [
            'clientDataJSON' => Base64Url::encode('client'),
            'attestationObject' => Base64Url::encode('attestation'),
        ];

        self::assertTrue($this->validator->validate(new WebAuthnRegistrationRequest(
            $this->rawRequest(),
            'Home Key',
            [
                'id' => $id,
                'rawId' => $id,
                'type' => 'public-key',
                'response' => [...$response, 'transports' => ['usb']],
            ],
        ))->isValid());

        self::assertTrue($this->validator->validate(new WebAuthnRegistrationRequest(
            $this->rawRequest(),
            '  ' . str_repeat('K', WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH) . '  ',
            [
                'rawId' => $id,
                'type' => 'public-key',
                ...$response,
            ],
        ))->isValid());
    }

    public function testNameLengthAndWhitespaceRulesRejectInvalidNames(): void
    {
        $credential = [
            'id' => Base64Url::encode('credential'),
            'rawId' => Base64Url::encode('credential'),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64Url::encode('client'),
                'attestationObject' => Base64Url::encode('attestation'),
            ],
        ];

        foreach ([
            null,
            '',
            '   ',
            str_repeat('K', WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH + 1),
            str_repeat('😀', WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH + 1),
            "\xFF",
        ] as $name) {
            self::assertFalse(
                $this->validator->validate(
                    new WebAuthnRegistrationRequest($this->rawRequest(), $name, $credential),
                )->isValid(),
                var_export($name, true),
            );
        }
    }

    public function testMissingAndMalformedCredentialPayloadsFailValidation(): void
    {
        $id = Base64Url::encode('credential');
        $valid = [
            'id' => $id,
            'rawId' => $id,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64Url::encode('client'),
                'attestationObject' => Base64Url::encode('attestation'),
            ],
        ];

        foreach ([
            null,
            [],
            ['type' => 'public-key'],
            ['id' => $id, 'rawId' => $id, 'type' => 'other', 'response' => $valid['response']],
            [...$valid, 'extra' => true],
            [...$valid, 'rawId' => 'not base64url'],
            [...$valid, 'id' => Base64Url::encode('different')],
            [...$valid, 'response' => ['clientDataJSON' => Base64Url::encode('client')]],
            [...$valid, 'response' => [...$valid['response'], 'transports' => ['unknown']]],
            [...$valid, 'response' => [
                ...$valid['response'],
                'attestationObject' => Base64Url::encode(
                    str_repeat('a', WebAuthnLimits::MAX_ATTESTATION_OBJECT_BYTES + 1),
                ),
            ]],
        ] as $credential) {
            self::assertFalse(
                $this->validator->validate(
                    new WebAuthnRegistrationRequest($this->rawRequest(), 'Home Key', $credential),
                )->isValid(),
                var_export($credential, true),
            );
        }
    }

    private function rawRequest(): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/profile/webauthn'),
            method: HttpMethod::POST,
        );
    }
}
