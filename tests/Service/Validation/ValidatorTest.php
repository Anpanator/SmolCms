<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation;

use Attribute;
use SmolCms\Service\Core\ServiceResolver;
use SmolCms\Service\Validation\Attribute\ValidateAllowList;
use SmolCms\Service\Validation\Attribute\ValidateDenyList;
use SmolCms\Service\Validation\Attribute\ValidateObject;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\PropertyValidationAttribute;
use SmolCms\Service\Validation\ValidationContext;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;
use stdClass;

class ValidatorTest extends SimpleTestCase
{
    #[Stub(ServiceResolver::class)]
    private ServiceResolver|\PHPUnit\Framework\MockObject\Stub $serviceResolver;

    private Validator $validator;

    public function testValidate_success()
    {
        $testHelper = new TestHelper(float: 10.0, int: 0, mixedAllow: 'ALLOWED', stringDeny: 'NOT_DENIED');
        $validationResult = $this->validator->validate($testHelper);
        self::assertSame(true, $validationResult->isValid());
        self::assertEmpty($validationResult->getMessages());
    }

    public function testValidate_failureWithSingleValueOutOfRange()
    {
        $testHelper = new TestHelper(float: -9999.1, int: 0, mixedAllow: 'ALLOWED', stringDeny: 'NOT_DENIED');
        $validationResult = $this->validator->validate($testHelper);
        self::assertSame(false, $validationResult->isValid());
        $messages = $validationResult->getMessages();
        self::assertCount(1, $messages);
        self::assertArrayHasKey('float', $messages);
        self::assertStringContainsString('ValidateRange', $messages['float']);
    }

    public function testValidate_successWithNestedObjectValidation()
    {
        $testHelperNestedValidation = new TestHelperNestedValidation(
            new TestHelper(float: 10.0, int: 0, mixedAllow: 'ALLOWED', stringDeny: 'NOT_DENIED')
        );
        $validationResult = $this->validator->validate($testHelperNestedValidation);
        self::assertSame(true, $validationResult->isValid());
        self::assertEmpty($validationResult->getMessages());
    }

    public function testValidate_failureWithNestedObjectInvalid()
    {
        $testHelperNestedValidation = new TestHelperNestedValidation(
            new TestHelper(float: -99999.9, int: 0, mixedAllow: 'ALLOWED', stringDeny: 'NOT_DENIED')
        );
        $validationResult = $this->validator->validate($testHelperNestedValidation);
        self::assertSame(false, $validationResult->isValid());
        self::assertCount(1, $validationResult->getMessages());
    }

    public function testValidate_failureWithMultipleValuesOutOfRange()
    {
        $floatValue = -9999.3;
        $intValue = 9999;
        $mixedAllowValue = 'NOT_ALLOWED';
        $stringDenyValue = 'DENIED';
        $testHelper = new TestHelper(
            float: $floatValue,
            int: $intValue,
            mixedAllow: $mixedAllowValue,
            stringDeny: $stringDenyValue
        );
        $validationResult = $this->validator->validate($testHelper);
        self::assertSame(false, $validationResult->isValid());
        $messages = $validationResult->getMessages();
        self::assertCount(4, $messages);

        self::assertArrayHasKey('float', $messages);
        self::assertArrayHasKey('int', $messages);
        self::assertArrayHasKey('mixedAllow', $messages);
        self::assertArrayHasKey('stringDeny', $messages);
    }

    public function testValidate_handsTheResolverAndTheValidatedObjectToAttributes(): void
    {
        $service = new stdClass();
        $this->serviceResolver
            ->method('getService')
            ->willReturnCallback(static function (string $identifier) use ($service): object {
                self::assertSame(stdClass::class, $identifier);
                return $service;
            });
        $validator = new Validator($this->serviceResolver);

        $validationResult = $validator->validate(new TestHelperServiceRule($service));

        self::assertTrue($validationResult->isValid());
        self::assertSame([], $validationResult->getMessages());
    }

    public function testValidate_reportsAServiceRuleThatRejectsItsValue(): void
    {
        $this->serviceResolver
            ->method('getService')
            ->willReturn(new stdClass());
        $validator = new Validator($this->serviceResolver);

        $validationResult = $validator->validate(new TestHelperServiceRule(new stdClass()));

        self::assertFalse($validationResult->isValid());
        self::assertSame(
            ['expectedService' => 'Failed validation: ResolvesService - The resolved service must match the property value.'],
            $validationResult->getMessages(),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new Validator(new TestServiceResolver());
    }
}

class TestHelper
{
    /**
     * TestHelper constructor.
     * @param float $float
     * @param int $int
     * @param mixed $mixedAllow
     * @param string $stringDeny
     */
    public function __construct(
        #[ValidateRange(min: 10, max: 100)]
        private float $float,
        #[ValidateRange(min: -10, max: 0)]
        private int $int,
        #[ValidateAllowList(['ALLOWED', 1, true])]
        private mixed $mixedAllow,
        #[ValidateDenyList(['DENIED', 'ALSO_DENIED'])]
        private string $stringDeny,
    ) {
    }
}

class TestHelperNestedValidation {
    /**
     * TestHelperNestedValidation constructor.
     * @param TestHelper $testHelper
     */
    public function __construct(
        #[ValidateObject]
        private TestHelper $testHelper
    ){
    }
}

/** The property holds the service the rule expects the context to resolve. */
class TestHelperServiceRule
{
    public function __construct(
        #[ResolvesService]
        public object $expectedService,
    ) {
    }
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ResolvesService implements PropertyValidationAttribute
{
    public function validate(mixed $value, ValidationContext $context): bool
    {
        return $context->object instanceof TestHelperServiceRule
            && $context->object->expectedService === $value
            && $context->service(stdClass::class) === $value;
    }

    public function getErrorMessage(): string
    {
        return 'The resolved service must match the property value.';
    }
}
