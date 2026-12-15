<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateStringSize;
use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertTrue;


class ValidateStringSizeTest extends PropertyValidationAttributeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateStringSize(0, 0);
    }

    public function testValidate_successWithMultiByteCharacter()
    {
        $testee = new ValidateStringSize(minLength: 2, maxLength: 2);
        $testString = "热茶";
        $result = $this->validate($testee, $testString);
        assertTrue($result);
    }

    public function testValidate_success()
    {
        $testee = new ValidateStringSize(maxLength: 10);
        $testString = "1234567890";
        $result = $this->validate($testee, $testString);
        assertTrue($result);
    }

    public function testValidate_successMaxLengthNull()
    {
        $testee = new ValidateStringSize(maxLength: null);
        $testString = "1234567890";
        $result = $this->validate($testee, $testString);
        assertTrue($result);
    }

    public function testValidate_successEmptyString()
    {
        $testee = new ValidateStringSize(minLength: 0, maxLength: 0);
        $testString = "";
        $result = $this->validate($testee, $testString);
        assertTrue($result);
    }

    public function testValidate_failureStringTooLong()
    {
        $testee = new ValidateStringSize(minLength: 0, maxLength: 5);
        $testString = "123456";
        $result = $this->validate($testee, $testString);
        assertFalse($result);
    }

    public function testValidate_failureStringTooShort()
    {
        $testee = new ValidateStringSize(minLength: 2, maxLength: 5);
        $testString = "1";
        $result = $this->validate($testee, $testString);
        assertFalse($result);
    }

    public function testValidate_trimMeasuresTheValueWithoutSurroundingWhitespace()
    {
        $testee = new ValidateStringSize(minLength: 1, maxLength: 3, trim: true);

        assertTrue($this->validate($testee, '  a  '));
        assertTrue($this->validate($testee, " \t abc \n "));
        assertTrue($this->validate($testee, " \u{00A0}a\u{00A0} "), 'Unicode whitespace is trimmed like in the browser');
        assertFalse($this->validate($testee, '   '), 'whitespace-only values are empty');
        assertFalse($this->validate($testee, ' abcd '));
    }

    public function testValidate_withoutTrimWhitespaceCounts()
    {
        $testee = new ValidateStringSize(minLength: 1, maxLength: 3);

        assertTrue($this->validate($testee, '   '), 'a password may consist of spaces');
        assertFalse($this->validate($testee, '  a  '));
    }

    public function testValidate_rejectsInvalidUtf8()
    {
        $testee = new ValidateStringSize(maxLength: 10, trim: true);

        assertFalse($this->validate($testee, "\xC3\x28"), 'invalid UTF-8 is not a valid string');
        assertFalse($this->validate($testee, str_repeat('a', 9) . "\xFF"));
    }

    public function testGettersExposeTheConfiguredLimits()
    {
        $testee = new ValidateStringSize(minLength: 2, maxLength: 5, trim: true);

        self::assertSame(2, $testee->minLength());
        self::assertSame(5, $testee->maxLength());
        self::assertSame('String value must have at least 2 characters and no more than 5 characters', $testee->getErrorMessage());
    }
}
