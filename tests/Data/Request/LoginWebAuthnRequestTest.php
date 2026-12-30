<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\LoginWebAuthnRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Validation\Validator;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

class LoginWebAuthnRequestTest extends SimpleTestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new Validator(new TestServiceResolver());
    }

    public function testNestedAndFlatAssertionBodiesAreValid(): void
    {
        $id = Base64Url::encode('credential');
        $response = [
            'clientDataJSON' => Base64Url::encode('client'),
            'authenticatorData' => Base64Url::encode('auth'),
            'signature' => Base64Url::encode('signature'),
        ];

        self::assertTrue($this->validator->validate(new LoginWebAuthnRequest(
            $this->rawRequest(),
            [
                'id' => $id,
                'rawId' => $id,
                'type' => 'public-key',
                'response' => $response,
            ],
        ))->isValid());

        self::assertTrue($this->validator->validate(new LoginWebAuthnRequest(
            $this->rawRequest(),
            [
                'rawId' => $id,
                'type' => 'public-key',
                ...$response,
                'userHandle' => Base64Url::encode('handle'),
            ],
        ))->isValid());
    }

    public function testMissingAndMalformedAssertionBodiesFailValidation(): void
    {
        $id = Base64Url::encode('credential');
        $valid = [
            'id' => $id,
            'rawId' => $id,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64Url::encode('client'),
                'authenticatorData' => Base64Url::encode('auth'),
                'signature' => Base64Url::encode('signature'),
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
            [...$valid, 'response' => [...$valid['response'], 'signature' => str_repeat('a', 2000)]],
            [...$valid, 'response' => [
                ...$valid['response'],
                'clientDataJSON' => Base64Url::encode(
                    str_repeat('c', WebAuthnLimits::MAX_CLIENT_DATA_BYTES + 1),
                ),
            ]],
            [...$valid, 'response' => [...$valid['response'], 'userHandle' => 'not base64url!']],
        ] as $payload) {
            self::assertFalse(
                $this->validator->validate(new LoginWebAuthnRequest($this->rawRequest(), $payload))->isValid(),
                var_export($payload, true),
            );
        }
    }

    private function rawRequest(): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/login/webauthn'),
            method: HttpMethod::POST,
        );
    }
}
