<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Request\Project\Attribute\ValidateInitialStates;
use stdClass;

class ValidateInitialStatesTest extends PropertyValidationAttributeTestCase
{
    private ValidateInitialStates $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateInitialStates();
        $this->propertyValidationAttribute = $this->attribute;
    }

    public function testAcceptsMapsReferencingTaskProjects(): void
    {
        $object = self::request([5, '0007']);
        self::assertTrue($this->validate($this->attribute, [
            5 => 10,
            '0007' => null,
            '0005' => '0010',
        ], $object));
        self::assertTrue($this->validate($this->attribute, [], new stdClass()));
    }

    public function testRejectsInvalidKeysValuesAndForeignProjects(): void
    {
        $object = self::request([5]);
        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);
        foreach ([
            'scalar',
            ['abc' => 1],
            [0 => 1],
            [6 => 1],
            [5 => 'abc'],
            [5 => 0],
            [5 => false],
            [5 => []],
            [5 => $overflow],
        ] as $value) {
            self::assertFalse(
                $this->validate($this->attribute, $value, $object),
                var_export($value, true),
            );
        }
    }

    public function testRejectsNonEmptyMapWhenProjectIdsAreMissingOrNotAnArray(): void
    {
        self::assertFalse($this->validate($this->attribute, [5 => 10], new stdClass()));
        self::assertFalse($this->validate($this->attribute, [5 => 10], self::request(null)));
        self::assertFalse($this->validate($this->attribute, [5 => 10], self::request('5')));
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'Initial states must map task project IDs to positive state IDs or null.',
            $this->attribute->getErrorMessage(),
        );
    }

    private static function request(mixed $projectIds): object
    {
        return new class($projectIds) {
            public function __construct(public mixed $projectIds)
            {
            }
        };
    }
}
