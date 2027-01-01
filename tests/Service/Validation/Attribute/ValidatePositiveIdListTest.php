<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Request\Project\Attribute\ValidatePositiveIdList;

class ValidatePositiveIdListTest extends PropertyValidationAttributeTestCase
{
    private ValidatePositiveIdList $allowEmpty;
    private ValidatePositiveIdList $requireNonEmpty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowEmpty = new ValidatePositiveIdList();
        $this->requireNonEmpty = new ValidatePositiveIdList(allowEmpty: false);
        $this->propertyValidationAttribute = $this->allowEmpty;
    }

    public function testAcceptsPositiveIntegerIdsAndStrings(): void
    {
        self::assertTrue($this->validate($this->allowEmpty, [1, '2', '0003', PHP_INT_MAX]));
        self::assertTrue($this->validate($this->allowEmpty, []));
    }

    public function testRejectsNonListsAndInvalidItems(): void
    {
        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);
        foreach ([
            'scalar',
            ['id' => 1],
            [0],
            [-1],
            ['000'],
            [' 5'],
            ['5 '],
            [$overflow],
            [true],
            [1.5],
            [null],
            [['nested']],
        ] as $value) {
            self::assertFalse(
                $this->validate($this->allowEmpty, $value),
                var_export($value, true),
            );
        }
    }

    public function testRequireNonEmptyRejectsAnEmptyList(): void
    {
        self::assertFalse($this->validate($this->requireNonEmpty, []));
        self::assertTrue($this->validate($this->requireNonEmpty, [1]));
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'Value must be a list of positive integer IDs.',
            $this->allowEmpty->getErrorMessage(),
        );
        self::assertSame(
            'Value must be a non-empty list of positive integer IDs.',
            $this->requireNonEmpty->getErrorMessage(),
        );
    }
}
