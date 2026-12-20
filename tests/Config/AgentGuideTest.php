<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class AgentGuideTest extends SimpleTestCase
{
    public function testWorkTrackingNotesThatTaskCommentsCanBeDecisionComments(): void
    {
        $guide = file_get_contents(dirname(__DIR__, 2) . '/AGENTS.md');
        self::assertIsString($guide);
        self::assertStringContainsString(
            'SmolCms task comments can be decision comments; see the smolcms comment tools for details.',
            $guide,
        );
    }
}
