<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\RegisterRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Validation\Attribute\ValidateSameAs;
use SmolCms\Service\Validation\ValidationContext;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;
use stdClass;

class ValidateSameAsTest extends PropertyValidationAttributeTestCase
{
    private ValidateSameAs $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateSameAs('password');
        $this->attribute = new ValidateSameAs('password');
    }

    public function testAcceptsAValueIdenticalToTheSiblingProperty(): void
    {
        self::assertTrue($this->validateAgainst('long-enough-pass', 'long-enough-pass'));
    }

    public function testRejectsADifferentSiblingValue(): void
    {
        self::assertFalse($this->validateAgainst('long-enough-pass', 'different-pass'));
        self::assertFalse($this->validateAgainst('long-enough-pass', 'long-enough-pass '));
    }

    public function testRejectsValuesWhenTheSiblingIsMissing(): void
    {
        self::assertFalse($this->validateAgainst(null, 'long-enough-pass'));
        self::assertFalse(
            $this->attribute->validate('x', new ValidationContext(new stdClass(), new TestServiceResolver())),
            'the referenced property must exist on the validated object',
        );
    }

    public function testErrorMessageNamesTheSibling(): void
    {
        self::assertSame('Value must be identical to password.', $this->attribute->getErrorMessage());
    }

    private function validateAgainst(?string $password, ?string $passwordRepeat): bool
    {
        $request = new RegisterRequest(
            new Request(url: new Url(protocol: 'https', host: 'localhost', path: '/register'), method: HttpMethod::POST),
            password: $password,
            passwordRepeat: $passwordRepeat,
            displayName: 'Amy',
            loginName: 'amy',
        );
        return $this->validate($this->attribute, $passwordRepeat, $request);
    }
}
