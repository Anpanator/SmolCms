<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateWebAuthnRegistration;
use SmolCms\Service\WebAuthn\Base64Url;

class ValidateWebAuthnRegistrationTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateWebAuthnRegistration();
    }

    public function testValidateAcceptsNestedAndFlatRegistrationShapes(): void
    {
        $id = Base64Url::encode('credential');
        $response = [
            'clientDataJSON' => Base64Url::encode('client'),
            'attestationObject' => Base64Url::encode('attestation'),
            'transports' => ['usb', 'internal'],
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
                'attestationObject' => Base64Url::encode('attestation'),
                'transports' => ['usb'],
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
            [...$valid, 'response' => [...$valid['response'], 'attestationObject' => 'not+base64url/']],
            [...$valid, 'response' => [...$valid['response'], 'transports' => ['unknown']]],
        ] as $value) {
            self::assertFalse($this->validate($this->propertyValidationAttribute, $value), var_export($value, true));
        }
    }

    public function testGetErrorMessageIsGeneric(): void
    {
        self::assertSame(
            'WebAuthn registration payload is invalid.',
            $this->propertyValidationAttribute->getErrorMessage(),
        );
    }
}
