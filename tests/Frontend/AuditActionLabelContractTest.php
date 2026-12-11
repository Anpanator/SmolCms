<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use SmolCms\Data\Constant\AuditActionType;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * The audit log is an internal view, so an unmapped action type shows an
 * unrecognized fallback instead of a readable label. This contract keeps the
 * frontend map complete whenever AuditActionType gains a case.
 */
final class AuditActionLabelContractTest extends SimpleTestCase
{
    public function testEveryAuditActionTypeHasAFrontendLabel(): void
    {
        $source = file_get_contents(ROOT_DIR . '/public/js/views/auditLog.js');
        self::assertIsString($source);

        preg_match_all("/\\[(\\d+), '((?:[^'\\\\]|\\\\.)*)'\\]/", $source, $matches, PREG_SET_ORDER);
        self::assertNotSame([], $matches, 'No audit action label map was found in auditLog.js.');

        $labels = [];
        foreach ($matches as [, $value, $label]) {
            $actionType = (int)$value;
            self::assertArrayNotHasKey($actionType, $labels, "Duplicate frontend label for action type $actionType.");
            self::assertNotSame('', $label);
            $labels[$actionType] = $label;
        }

        $backendValues = array_map(
            static fn(AuditActionType $actionType): int => $actionType->value,
            AuditActionType::cases(),
        );
        sort($backendValues);
        $frontendValues = array_keys($labels);
        sort($frontendValues);

        self::assertSame(
            $backendValues,
            $frontendValues,
            'public/js/views/auditLog.js must label every AuditActionType case.',
        );
    }
}
