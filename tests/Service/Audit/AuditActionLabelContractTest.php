<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Audit;

use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Service\Audit\AuditActionLabelContract;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * The browser map in public/js/auditActionLabels.js is generated from the
 * AuditActionType labels. These tests fail when an action label is added,
 * removed, or changed without regenerating the module.
 */
final class AuditActionLabelContractTest extends SimpleTestCase
{
    private const string MODULE_PATH = ROOT_DIR . '/public/js/auditActionLabels.js';
    private const string REGENERATE = 'Run `php src/app.php --generate-audit-action-labels` and commit the result.';

    public function testGeneratedModuleIsUpToDate(): void
    {
        self::assertFileExists(self::MODULE_PATH);
        self::assertSame(
            (new AuditActionLabelContract())->toModuleSource(),
            file_get_contents(self::MODULE_PATH),
            'public/js/auditActionLabels.js does not match the AuditActionType labels. ' . self::REGENERATE,
        );
    }

    public function testShareLinkActionValuesAndLabels(): void
    {
        self::assertSame(26, AuditActionType::SHARE_LINK_CREATED->value);
        self::assertSame(27, AuditActionType::SHARE_LINK_DELETED->value);
        self::assertSame('Share link created', AuditActionType::SHARE_LINK_CREATED->label());
        self::assertSame('Share link deleted', AuditActionType::SHARE_LINK_DELETED->label());
    }

    public function testWebAuthnActionValuesAndLabels(): void
    {
        self::assertSame(28, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED->value);
        self::assertSame(29, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED->value);
        self::assertSame(30, AuditActionType::WEBAUTHN_CREDENTIAL_RESET->value);
        self::assertSame('WebAuthn credential registered', AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED->label());
        self::assertSame('WebAuthn credential removed', AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED->label());
        self::assertSame('WebAuthn credentials reset', AuditActionType::WEBAUTHN_CREDENTIAL_RESET->label());
    }

    public function testPasswordChangeActionValueAndLabel(): void
    {
        self::assertSame(31, AuditActionType::USER_PASSWORD_CHANGED->value);
        self::assertSame('Password changed', AuditActionType::USER_PASSWORD_CHANGED->label());
    }

    public function testImageRatingChangeActionValueAndLabel(): void
    {
        self::assertSame(32, AuditActionType::IMAGE_RATING_CHANGED->value);
        self::assertSame('Image rating changed', AuditActionType::IMAGE_RATING_CHANGED->label());
    }

    public function testLabelsCoverEveryAuditActionType(): void
    {
        $labels = (new AuditActionLabelContract())->labels();

        $expectedValues = [];
        foreach (AuditActionType::cases() as $actionType) {
            $expectedValues[] = $actionType->value;
        }
        sort($expectedValues);
        $actualValues = array_keys($labels);
        sort($actualValues);

        self::assertSame($expectedValues, $actualValues);
        foreach (AuditActionType::cases() as $actionType) {
            self::assertNotSame('', $actionType->label(), "Audit action type {$actionType->name} needs a label.");
            self::assertSame($actionType->label(), $labels[$actionType->value]);
        }
    }
}
