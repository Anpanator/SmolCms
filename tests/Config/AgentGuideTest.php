<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class AgentGuideTest extends SimpleTestCase
{
    public function testWorkTrackingNotesThatTaskCommentsCanBeDecisionComments(): void
    {
        $guidePath = dirname(__DIR__, 2) . '/AGENTS.md';
        if (!is_file($guidePath)) {
            // The guide is supplied externally and is not required in a clean checkout.
            self::assertFileDoesNotExist($guidePath);
            return;
        }

        $guide = file_get_contents($guidePath);
        self::assertIsString($guide);
        self::assertStringContainsString(
            'SmolCms task comments can be decision comments; see the smolcms comment tools for details.',
            $guide,
        );
    }
}
