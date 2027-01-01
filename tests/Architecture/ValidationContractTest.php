<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use ReflectionClass;
use ReflectionProperty;
use SmolCms\Data\Constant\BlacklistedTagLimits;
use SmolCms\Data\Constant\ExpenseCalculatorLimits;
use SmolCms\Data\Constant\ShareLinkLimits;
use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Data\Constant\TaskCommentDecisionLimits;
use SmolCms\Data\Request\ChangePasswordRequest;
use SmolCms\Data\Request\ExpenseCalculator\CalculationCreateRequest;
use SmolCms\Data\Request\ExpenseCalculator\TransactionInputRequest;
use SmolCms\Data\Request\GlobalSettingsUpdateRequest;
use SmolCms\Data\Request\LoginRequest;
use SmolCms\Data\Request\Project\TaskCommentRequest;
use SmolCms\Data\Request\Project\TaskCommentUpdateRequest;
use SmolCms\Data\Request\Project\TaskCreateRequest;
use SmolCms\Data\Request\Project\TaskUpdateRequest;
use SmolCms\Data\Request\ReauthRequest;
use SmolCms\Data\Request\RegisterRequest;
use SmolCms\Data\Request\ShareLink\CreateShareLinkRequest;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationRequest;
use SmolCms\Service\Project\ProjectFieldValueRules;
use SmolCms\Service\Validation\Attribute\ValidateNoNullBytes;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;
use SmolCms\Service\Validation\Attribute\ValidateStringSizeBytes;
use SmolCms\Service\Validation\ValidationContract;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * The browser enforces the limits in public/js/validationContract.js, which is
 * generated from the request attributes. These tests fail when a request rule
 * changed without regenerating the module, and when request classes disagree
 * about a field they share.
 */
final class ValidationContractTest extends SimpleTestCase
{
    private const string MODULE_PATH = ROOT_DIR . '/public/js/validationContract.js';
    private const string REGENERATE = 'Run `php src/app.php --generate-validation-contract` and commit the result.';

    public function testGeneratedModuleIsUpToDate(): void
    {
        self::assertFileExists(self::MODULE_PATH);
        self::assertSame(
            (new ValidationContract())->toModuleSource(),
            file_get_contents(self::MODULE_PATH),
            'public/js/validationContract.js does not match the request attributes. ' . self::REGENERATE,
        );
    }

    public function testLimitsAreDerivedFromTheRequestAttributes(): void
    {
        $limits = (new ValidationContract())->limits();

        self::assertSame(255, $limits['loginNameMax']);
        self::assertSame(self::stringSize(LoginRequest::class, 'loginName')->maxLength(), $limits['loginNameMax']);
        self::assertSame(self::stringSize(RegisterRequest::class, 'displayName')->maxLength(), $limits['displayNameMax']);
        self::assertSame(TagInputLimits::MAX_TAG_LENGTH, $limits['tagNameMax']);
        self::assertSame(BlacklistedTagLimits::MAX_COUNT, $limits['blacklistedTagsMax']);
        self::assertSame(self::stringSize(LoginRequest::class, 'password')->minLength(), $limits['passwordMin']);
        self::assertSame(self::stringSize(LoginRequest::class, 'password')->maxLength(), $limits['passwordMax']);
        self::assertSame(
            (new ReflectionProperty(LoginRequest::class, 'password'))->getAttributes(ValidateStringSizeBytes::class)[0]->newInstance()->max(),
            $limits['passwordMaxBytes'],
        );
        self::assertSame(self::stringSize(TaskCreateRequest::class, 'title')->maxLength(), $limits['taskTitleMax']);
        self::assertSame(self::stringSize(TaskCreateRequest::class, 'description')->maxLength(), $limits['taskDescriptionMax']);
        self::assertSame(ProjectFieldValueRules::TEXT_MAX_LENGTH, $limits['taskTextFieldMax']);
        self::assertSame(self::stringSize(TaskCommentRequest::class, 'body')->maxLength(), $limits['taskCommentBodyMax']);
        self::assertSame(TaskCommentDecisionLimits::MAX_OPTIONS, $limits['decisionOptionMax']);
        self::assertSame(TaskCommentDecisionLimits::MAX_LABEL_LENGTH, $limits['decisionLabelMax']);
        self::assertSame(TaskCommentDecisionLimits::MAX_TEXT_LENGTH, $limits['decisionTextMax']);
        self::assertSame(TaskCommentDecisionLimits::MAX_CUSTOM_TEXT_LENGTH, $limits['decisionCustomTextMax']);
        self::assertSame(
            self::stringSize(CalculationCreateRequest::class, 'title')->maxLength(),
            $limits['calculationTitleMax'],
        );
        self::assertSame(ExpenseCalculatorLimits::MAX_AMOUNT_CENTS, $limits['expenseAmountMaxCents']);
        self::assertSame(ExpenseCalculatorLimits::MAX_FREQUENCY, $limits['expenseFrequencyMax']);
        self::assertSame(ShareLinkLimits::MAX_NAME_LENGTH, $limits['shareLinkNameMax']);
        self::assertSame(
            self::stringSize(CreateShareLinkRequest::class, 'name')->maxLength(),
            $limits['shareLinkNameMax'],
        );
        self::assertSame(WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH, $limits['webauthnCredentialNameMax']);
        self::assertSame(
            self::stringSize(WebAuthnRegistrationRequest::class, 'name')->maxLength(),
            $limits['webauthnCredentialNameMax'],
        );
        self::assertSame(
            (int)(new ReflectionProperty(TransactionInputRequest::class, 'amountCents'))
                ->getAttributes(ValidateRange::class)[0]
                ->newInstance()
                ->max(),
            $limits['expenseAmountMaxCents'],
        );
        self::assertSame(
            (int)(new ReflectionProperty(TransactionInputRequest::class, 'frequency'))
                ->getAttributes(ValidateRange::class)[0]
                ->newInstance()
                ->max(),
            $limits['expenseFrequencyMax'],
        );
        self::assertSame(
            [
                'loginNameMax',
                'displayNameMax',
                'tagNameMax',
                'blacklistedTagsMax',
                'passwordMin',
                'passwordMax',
                'passwordMaxBytes',
                'taskTitleMax',
                'taskDescriptionMax',
                'taskTextFieldMax',
                'taskCommentBodyMax',
                'decisionOptionMax',
                'decisionLabelMax',
                'decisionTextMax',
                'decisionCustomTextMax',
                'calculationTitleMax',
                'expenseAmountMaxCents',
                'expenseFrequencyMax',
                'shareLinkNameMax',
                'webauthnCredentialNameMax',
            ],
            array_keys($limits),
            'The key names are part of the client contract; validation.js reads them.',
        );
    }

    public function testGlobalSettingRangesAreDerivedFromTheRequestAttributes(): void
    {
        $ranges = (new ValidationContract())->settingRanges();
        self::assertSame([
            'auditLogRetentionMonths',
            'rateLimitWindowSeconds',
            'rateLimitLoginMaxFailures',
            'rateLimitLoginCooldownSeconds',
            'rateLimitLoginCooldownCapSeconds',
            'rateLimitRegisterWindowSeconds',
            'rateLimitRegisterMaxAttempts',
            'rateLimitRegisterCooldownSeconds',
            'rateLimitUploadMaxAttempts',
            'rateLimitUploadCooldownSeconds',
            'rateLimitApiKeyMaxAttempts',
            'rateLimitApiKeyCooldownSeconds',
        ], array_keys($ranges));
        foreach ($ranges as $field => $range) {
            $attribute = (new ReflectionProperty(GlobalSettingsUpdateRequest::class, $field))
                ->getAttributes(ValidateRange::class)[0]
                ->newInstance();
            self::assertSame((int)$attribute->min(), $range['min'], "$field min drifted from its request attribute");
            self::assertSame((int)$attribute->max(), $range['max'], "$field max drifted from its request attribute");
        }
    }

    public function testTaskRequestClassesAgreeOnSharedFieldLimits(): void
    {
        self::assertSame(
            self::stringSize(TaskCreateRequest::class, 'title')->maxLength(),
            self::stringSize(TaskUpdateRequest::class, 'title')->maxLength(),
        );
        self::assertSame(
            self::stringSize(TaskCreateRequest::class, 'description')->maxLength(),
            self::stringSize(TaskUpdateRequest::class, 'description')->maxLength(),
        );
        self::assertSame(
            self::stringSize(TaskCommentRequest::class, 'body')->maxLength(),
            self::stringSize(TaskCommentUpdateRequest::class, 'body')->maxLength(),
        );
    }

    public function testEveryRequestClassAppliesTheSameStringRulesToAField(): void
    {
        $signaturesByFieldAndRule = [];
        foreach ($this->requestClasses() as $requestClass) {
            foreach ((new ReflectionClass($requestClass))->getProperties() as $property) {
                $field = $property->getName();
                foreach ($property->getAttributes(ValidateStringSize::class) as $attribute) {
                    $size = $attribute->newInstance();
                    $signaturesByFieldAndRule[$field]['size'][] = "({$size->minLength()}, {$size->maxLength()}, trim: "
                        . ($size->trim() ? 'yes' : 'no') . ')';
                }
                foreach ($property->getAttributes(ValidateStringSizeBytes::class) as $attribute) {
                    $signaturesByFieldAndRule[$field]['bytes'][] = "({$attribute->newInstance()->max()})";
                }
            }
        }

        self::assertNotEmpty($signaturesByFieldAndRule);
        foreach ($signaturesByFieldAndRule as $field => $rules) {
            foreach ($rules as $rule => $signatures) {
                self::assertCount(
                    1,
                    array_unique($signatures),
                    "Request classes disagree about the $rule rule for \$$field: "
                    . ($signatures |> array_unique(...) |> implode(' vs ', ?)),
                );
            }
        }
    }

    public function testWebAuthnCredentialNameRuleMatchesTheSharedLimit(): void
    {
        $size = self::stringSize(WebAuthnRegistrationRequest::class, 'name');

        self::assertSame(1, $size->minLength());
        self::assertSame(WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH, $size->maxLength());
        self::assertTrue($size->trim());
    }

    public function testPasswordFieldsAreNeverTrimmed(): void
    {
        foreach (['password', 'passwordRepeat'] as $field) {
            self::assertFalse(
                self::stringSize(RegisterRequest::class, $field)->trim(),
                "Whitespace is significant in $field.",
            );
        }
        foreach (['newPassword', 'newPasswordRepeat'] as $field) {
            self::assertFalse(
                self::stringSize(ChangePasswordRequest::class, $field)->trim(),
                "Whitespace is significant in $field.",
            );
        }
        self::assertFalse(self::stringSize(LoginRequest::class, 'password')->trim());
        self::assertFalse(self::stringSize(ReauthRequest::class, 'password')->trim());
    }

    public function testPasswordFieldsRejectNulBytes(): void
    {
        foreach ([
            [LoginRequest::class, 'password'],
            [ReauthRequest::class, 'password'],
            [RegisterRequest::class, 'password'],
            [RegisterRequest::class, 'passwordRepeat'],
            [ChangePasswordRequest::class, 'newPassword'],
            [ChangePasswordRequest::class, 'newPasswordRepeat'],
        ] as [$requestClass, $field]) {
            self::assertNotEmpty(
                (new ReflectionProperty($requestClass, $field))->getAttributes(ValidateNoNullBytes::class),
                "$requestClass::$field must reject NUL bytes.",
            );
        }
    }

    /** @return list<class-string<ValidatedRequest>> */
    private function requestClasses(): array
    {
        $classes = [];
        foreach (glob(ROOT_DIR . '/src/Data/Request/*.php') ?: [] as $file) {
            $class = 'SmolCms\\Data\\Request\\' . basename($file, '.php');
            if (is_subclass_of($class, ValidatedRequest::class)) {
                $classes[] = $class;
            }
        }
        self::assertNotEmpty($classes);
        return $classes;
    }

    private static function stringSize(string $class, string $property): ValidateStringSize
    {
        return (new ReflectionProperty($class, $property))->getAttributes(ValidateStringSize::class)[0]->newInstance();
    }
}
