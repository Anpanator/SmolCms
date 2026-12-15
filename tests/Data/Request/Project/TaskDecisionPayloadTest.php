<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request\Project;

use InvalidArgumentException;
use SmolCms\Data\Constant\TaskCommentDecisionType;
use SmolCms\Data\Request\Project\TaskDecisionPayload;
use SmolCms\TestUtils\SimpleTestCase;

class TaskDecisionPayloadTest extends SimpleTestCase
{
    public function testParseRejectsLabelsEqualUnderUnicodeFullCaseFolding(): void
    {
        $duplicatePairs = [
            ['Straße', 'STRASSE'],
            ['  straße  ', ' Strasse '],
            ['ﬃ', 'ffi'],
            ['Σος', 'σος'],
            ['ΣΟΣ', 'Σος'],
            ['ẞ', 'ss'],
        ];
        foreach ($duplicatePairs as [$first, $second]) {
            try {
                TaskDecisionPayload::parse([
                    'type' => 'options',
                    'options' => [
                        ['label' => $first, 'text' => 'First text'],
                        ['label' => $second, 'text' => 'Second text'],
                    ],
                ]);
                self::fail("Expected '$first' and '$second' to conflict.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Decision option labels must be unique.', $exception->getMessage());
            }
        }
    }

    public function testParseTrimsLabelsAndKeepsTheirSpellingWhileCaseFoldingUniqueness(): void
    {
        $parsed = TaskDecisionPayload::parse([
            'type' => 'options',
            'options' => [
                ['label' => '  Straße  ', 'text' => 'First text'],
                ['label' => 'Strasse!', 'text' => 'Second text'],
                ['label' => str_repeat('ß', 128), 'text' => 'Long folded label'],
            ],
        ]);

        self::assertNotNull($parsed);
        self::assertSame(TaskCommentDecisionType::OPTIONS, $parsed['type']);
        self::assertSame(
            ['Straße', 'Strasse!', str_repeat('ß', 128)],
            array_column($parsed['options'], 'label'),
        );
        self::assertSame(
            ['First text', 'Second text', 'Long folded label'],
            array_column($parsed['options'], 'text'),
        );
    }
}
