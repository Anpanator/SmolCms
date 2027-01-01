<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\ReauthRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Validation\Validator;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

class ReauthRequestTest extends SimpleTestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new Validator(new TestServiceResolver());
    }

    public function testPasswordRulesMatchLoginRequestAndCredentialIsOptional(): void
    {
        $raw = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/reauth'),
            method: HttpMethod::POST,
        );
        $password = 'a-valid-password';

        self::assertTrue($this->validator->validate(new ReauthRequest($raw, $password))->isValid());

        $id = Base64Url::encode('credential');
        $request = new ReauthRequest($raw, $password, [
            'id' => $id,
            'rawId' => $id,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64Url::encode('client'),
                'authenticatorData' => Base64Url::encode('auth'),
                'signature' => Base64Url::encode('signature'),
            ],
        ]);
        self::assertTrue($this->validator->validate($request)->isValid());
    }

    public function testInvalidPasswordAndCredentialFailValidation(): void
    {
        $raw = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/reauth'),
            method: HttpMethod::POST,
        );

        foreach ([
            null,
            'short',
            str_repeat('a', 73),
            str_repeat('😀', 19),
            "abcdefghi\0",
        ] as $password) {
            self::assertFalse(
                $this->validator->validate(new ReauthRequest($raw, $password))->isValid(),
                var_export($password, true),
            );
        }

        foreach ([
            ['type' => 'public-key'],
            ['id' => 'not valid', 'rawId' => 'not valid', 'type' => 'public-key', 'response' => []],
        ] as $credential) {
            self::assertFalse(
                $this->validator->validate(new ReauthRequest($raw, 'a-valid-password', $credential))->isValid(),
                var_export($credential, true),
            );
        }
    }
}
