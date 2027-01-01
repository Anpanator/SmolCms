<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\Project\ProjectFieldValueRules;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\SimpleTestCase;

class ProjectFieldValueRulesTest extends SimpleTestCase
{
    use AssertThrowsTrait;

    public function testDecodeOptionsAcceptsJsonArraysNumericValuesAndLegacyCommaLists(): void
    {
        foreach ([null, '', '   '] as $emptyOptions) {
            self::assertSame([], ProjectFieldValueRules::decodeOptions($emptyOptions));
        }
        self::assertSame(['Low', 'High'], ProjectFieldValueRules::decodeOptions('["Low","High"]'));
        self::assertSame(
            ['High', '2', '3.5'],
            ProjectFieldValueRules::decodeOptions('["High", 2, 3.5, true, false, null, []]'),
        );
        self::assertSame(
            ['High', 'Low', 'Extra'],
            ProjectFieldValueRules::decodeOptions('High, Low,  , Extra '),
        );
        self::assertSame(['Single option'], ProjectFieldValueRules::decodeOptions('Single option'));
    }

    public function testEncodeOptionsTrimsAndDeduplicatesSelectOptions(): void
    {
        self::assertNull(ProjectFieldValueRules::encodeOptions(['High'], ProjectFieldType::TEXT));
        self::assertNull(ProjectFieldValueRules::encodeOptions(null, ProjectFieldType::NUMBER));
        self::assertSame(
            '["High","Low"]',
            ProjectFieldValueRules::encodeOptions([' High ', 'Low', 'High'], ProjectFieldType::SELECT),
        );
        self::assertSame(
            '["' . str_repeat('x', ProjectFieldValueRules::FIELD_OPTION_MAX_LENGTH) . '"]',
            ProjectFieldValueRules::encodeOptions(
                [str_repeat('x', ProjectFieldValueRules::FIELD_OPTION_MAX_LENGTH)],
                ProjectFieldType::SELECT,
            ),
        );
    }

    public function testEncodeOptionsRejectsInvalidSelectOptions(): void
    {
        foreach ([
            [],
            ['   '],
            [123],
            ["\xFF"],
            [str_repeat('x', ProjectFieldValueRules::FIELD_OPTION_MAX_LENGTH + 1)],
        ] as $options) {
            $this->assertThrows(
                BadRequestException::class,
                fn() => ProjectFieldValueRules::encodeOptions($options, ProjectFieldType::SELECT),
            );
        }
    }
}
