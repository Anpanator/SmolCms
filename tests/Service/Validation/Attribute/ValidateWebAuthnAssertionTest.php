<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateWebAuthnAssertion;
use SmolCms\Service\WebAuthn\Base64Url;

class ValidateWebAuthnAssertionTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateWebAuthnAssertion();
    }

    public function testValidateAcceptsNestedAndFlatAssertionShapes(): void
    {
        $id = Base64Url::encode('credential');
        $response = [
            'clientDataJSON' => Base64Url::encode('client'),
            'authenticatorData' => Base64Url::encode('auth'),
            'signature' => Base64Url::encode('signature'),
        ];

        self::assertTrue($this->validate($this->propertyValidationAttribute, [
            'id' => $id,
            'rawId' => $id,
            'type' => 'public-key',
            'response' => $response,
        ]));
        self::assertTrue($this->validate($this->propertyValidationAttribute, [
            'rawId' => $id,
            'type' => 'public-key',
            ...$response,
        ]));
    }

    public function testValidateRejectsMalformedShapesSizesAndBase64Url(): void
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
            'string',
            [],
            ['id' => $id],
            [...$valid, 'type' => 'other'],
            [...$valid, 'extra' => true],
            [...$valid, 'rawId' => 'invalid+value'],
            [...$valid, 'response' => ['clientDataJSON' => 'not base64url']],
            [...$valid, 'response' => [...$valid['response'], 'signature' => str_repeat('a', 2000)]],
        ] as $value) {
            self::assertFalse($this->validate($this->propertyValidationAttribute, $value), var_export($value, true));
        }
    }

    public function testGetErrorMessageIsGeneric(): void
    {
        self::assertSame('WebAuthn assertion payload is invalid.', $this->propertyValidationAttribute->getErrorMessage());
    }
}
