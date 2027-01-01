<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Request\Project\Attribute\ValidateSearchFieldFilters;

class ValidateSearchFieldFiltersTest extends PropertyValidationAttributeTestCase
{
    private ValidateSearchFieldFilters $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateSearchFieldFilters();
        $this->propertyValidationAttribute = $this->attribute;
    }

    public function testAcceptsNullEmptyAndValidMapsWithValidProjectId(): void
    {
        self::assertTrue($this->validate($this->attribute, null, self::searchRequest(null)));
        self::assertTrue($this->validate($this->attribute, [], self::searchRequest(null)));
        self::assertTrue($this->validate($this->attribute, [7 => 'needle'], self::searchRequest('5')));
        self::assertTrue($this->validate($this->attribute, [7 => 'needle'], self::searchRequest('0005')));
    }

    public function testRejectsMalformedMaps(): void
    {
        foreach ([
            'not-a-map',
            [0 => 'value'],
            ['abc' => 'value'],
            [7 => ['nested']],
            [7 => "\xFF"],
        ] as $value) {
            self::assertFalse(
                $this->validate($this->attribute, $value, self::searchRequest('5')),
                var_export($value, true),
            );
        }
    }

    public function testNonEmptyFiltersRequireAValidProjectId(): void
    {
        $overflow = str_repeat('9', strlen((string)PHP_INT_MAX) + 1);
        foreach ([null, '', 'abc', '0', $overflow] as $projectId) {
            self::assertFalse(
                $this->validate($this->attribute, [7 => 'needle'], self::searchRequest($projectId)),
                var_export($projectId, true),
            );
        }
        self::assertFalse($this->validate(
            $this->attribute,
            [7 => 'needle'],
            new class {
            },
        ));
    }

    public function testErrorMessage(): void
    {
        self::assertSame(
            'Field filters require a projectId and a valid map of field IDs to values.',
            $this->attribute->getErrorMessage(),
        );
    }

    private static function searchRequest(mixed $projectId): object
    {
        return new class($projectId) {
            public function __construct(public mixed $projectId)
            {
            }
        };
    }
}
