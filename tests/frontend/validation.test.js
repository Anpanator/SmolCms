import {
    LIMITS,
    SETTING_LIMITS,
    normalizeBlacklistedTags,
    validateBlacklistedTags,
    validateCalculationTitle,
    validateDisplayName,
    validateGlobalSettingValue,
    validateLoginName,
    validatePassword,
    validatePasswordMatch,
    validateShareLinkName,
    normalizeTagName,
    validateTagCategoryName,
    validateTagName,
    validateWebAuthnCredentialName,
} from '../../public/js/validation.js';
import {VALIDATION_CONTRACT} from '../../public/js/validationContract.js';
import {assertDeepEqual, assertEqual, assertTrue} from './assert.js';

export function testLoginNameValidation() {
    assertEqual(validateLoginName(''), 'Login name is required.');
    assertEqual(validateLoginName('   '), 'Login name is required.');
    assertEqual(validateLoginName('a'.repeat(LIMITS.loginNameMax + 1)), `Login name must be at most ${LIMITS.loginNameMax} characters.`);
    assertEqual(validateLoginName('amy'), null);
    assertEqual(validateLoginName('a'.repeat(LIMITS.loginNameMax)), null);
    assertEqual(validateLoginName('😀'.repeat(LIMITS.loginNameMax)), null, 'supplementary characters count once each');
    assertEqual(
        validateLoginName('😀'.repeat(LIMITS.loginNameMax + 1)),
        `Login name must be at most ${LIMITS.loginNameMax} characters.`,
    );
    assertEqual(validateLoginName(`  ${'a'.repeat(LIMITS.loginNameMax)}  `), null, 'surrounding whitespace is not measured');
}

export function testPasswordValidation() {
    assertEqual(validatePassword('short'), `Password must be at least ${LIMITS.passwordMin} characters.`);
    assertEqual(validatePassword('a'.repeat(LIMITS.passwordMax + 1)), `Password must be at most ${LIMITS.passwordMax} characters.`);
    // 37 two-byte characters = 74 bytes, exceeding the byte limit.
    assertEqual(validatePassword('ä'.repeat(37)), `Password must be at most ${LIMITS.passwordMaxBytes} bytes.`);
    assertEqual(validatePassword('ä'.repeat(36)), null, '72 bytes must be accepted');
    assertEqual(validatePassword('a'.repeat(LIMITS.passwordMin)), null);
    assertEqual(validatePassword('a'.repeat(LIMITS.passwordMax)), null);
    assertEqual(validatePassword('abcdefghi\u0000'), 'Password must not contain NUL bytes.');
    assertEqual(validatePassword('abc\u0000defghi'), 'Password must not contain NUL bytes.');
    assertEqual(validatePassword('😀'.repeat(LIMITS.passwordMin)), null, 'password length counts Unicode code points');
    assertEqual(
        validatePassword('😀'.repeat(LIMITS.passwordMax + 1)),
        `Password must be at most ${LIMITS.passwordMax} characters.`,
    );
    assertEqual(
        validatePassword(` ${'a'.repeat(LIMITS.passwordMin - 2)} `),
        null,
        'passwords are measured raw; whitespace is significant and counts toward the minimum',
    );
}

export function testDisplayNameValidation() {
    assertEqual(validateDisplayName(''), 'Display name is required.');
    assertEqual(validateDisplayName('a'.repeat(LIMITS.displayNameMax + 1)), `Display name must be at most ${LIMITS.displayNameMax} characters.`);
    assertEqual(validateDisplayName('Amy'), null);
    assertEqual(validateDisplayName('a'.repeat(LIMITS.displayNameMax)), null);
    assertEqual(validateDisplayName('😀'.repeat(LIMITS.displayNameMax)), null);
    assertEqual(
        validateDisplayName('😀'.repeat(LIMITS.displayNameMax + 1)),
        `Display name must be at most ${LIMITS.displayNameMax} characters.`,
    );
    assertEqual(validateDisplayName(`  ${'a'.repeat(LIMITS.displayNameMax)}  `), null, 'surrounding whitespace is not measured');
}

export function testShareLinkNameValidationUsesTheGeneratedLimit() {
    const max = LIMITS.shareLinkNameMax;
    assertEqual(validateShareLinkName(''), null);
    assertEqual(validateShareLinkName('   '), null);
    assertEqual(validateShareLinkName('a'.repeat(max)), null);
    assertEqual(validateShareLinkName(`  ${'a'.repeat(max)}  `), null, 'surrounding whitespace is not measured');
    assertEqual(validateShareLinkName('😀'.repeat(max)), null, 'Unicode code points count once each');
    assertEqual(validateShareLinkName('a'.repeat(max + 1)), `Name must be at most ${max} characters.`);
    assertEqual(validateShareLinkName('😀'.repeat(max + 1)), `Name must be at most ${max} characters.`);
}

export function testWebAuthnCredentialNameValidationUsesTheGeneratedLimit() {
    const max = LIMITS.webauthnCredentialNameMax;
    assertEqual(validateWebAuthnCredentialName(''), 'Security key name is required.');
    assertEqual(validateWebAuthnCredentialName('   '), 'Security key name is required.');
    assertEqual(validateWebAuthnCredentialName('Home key'), null);
    assertEqual(validateWebAuthnCredentialName('a'.repeat(max)), null);
    assertEqual(validateWebAuthnCredentialName(`  ${'a'.repeat(max)}  `), null, 'surrounding whitespace is not measured');
    assertEqual(validateWebAuthnCredentialName('😀'.repeat(max)), null, 'Unicode code points count once each');
    assertEqual(
        validateWebAuthnCredentialName('a'.repeat(max + 1)),
        `Security key name must be at most ${max} characters.`,
    );
    assertEqual(
        validateWebAuthnCredentialName('😀'.repeat(max + 1)),
        `Security key name must be at most ${max} characters.`,
    );
}

export function testTagNameValidationMatchesBackendNormalization() {
    assertEqual(validateTagName(''), 'Tag name is required.');
    assertEqual(validateTagName(' \t\n '), 'Tag name is required.');
    assertEqual(validateTagName('a'.repeat(LIMITS.tagNameMax + 1)), `Tag name must be at most ${LIMITS.tagNameMax} characters.`);
    assertEqual(validateTagName('a'.repeat(LIMITS.tagNameMax)), null);
    assertEqual(validateTagName(' black   thighhighs '), null);
    assertEqual(normalizeTagName(' black\t\n thighhighs '), 'black thighhighs');
    assertEqual(validateTagName('black, thighhighs'), 'Tag name must not contain a comma.');
    assertEqual(validateTagName('😀'.repeat(LIMITS.tagNameMax)), null, 'Unicode code points should count as characters');
    assertEqual(validateTagName('😀'.repeat(LIMITS.tagNameMax + 1)), `Tag name must be at most ${LIMITS.tagNameMax} characters.`);
}

export function testBlacklistedTagsValidationAndNormalization() {
    assertEqual(validateBlacklistedTags(''), null);
    assertEqual(validateBlacklistedTags(' , '), null);
    assertEqual(validateBlacklistedTags('rating: hardcore, ai generated'), null);
    assertEqual(validateBlacklistedTags('a, b, c, d, e, f'), null);
    assertEqual(
        validateBlacklistedTags('a, b, c, d, e, f, g'),
        `At most ${LIMITS.blacklistedTagsMax} blacklisted tags are allowed.`,
    );
    assertEqual(
        validateBlacklistedTags('x'.repeat(LIMITS.tagNameMax + 1)),
        `Each blacklisted tag must be at most ${LIMITS.tagNameMax} characters.`,
    );
    assertDeepEqual(
        normalizeBlacklistedTags(' AI   Generated , rating: hardcore, AI Generated, '),
        ['AI Generated', 'rating: hardcore'],
    );
    assertDeepEqual(normalizeBlacklistedTags(''), []);
}

export function testCalculationTitleValidationUsesTheGeneratedLimit() {
    const max = LIMITS.calculationTitleMax;
    assertEqual(validateCalculationTitle(''), 'Title is required.');
    assertEqual(validateCalculationTitle('   '), 'Title is required.');
    assertEqual(validateCalculationTitle('a'.repeat(max + 1)), `Title must be at most ${max} characters.`);
    assertEqual(validateCalculationTitle('Budget'), null);
    assertEqual(validateCalculationTitle(`  ${'a'.repeat(max)}  `), null, 'surrounding whitespace is not measured');
    assertEqual(validateCalculationTitle('😀'.repeat(max)), null, 'Unicode code points count once each');
    assertEqual(
        validateCalculationTitle('😀'.repeat(max + 1)),
        `Title must be at most ${max} characters.`,
    );
}

export function testTagCategoryNameUsesTheSameRules() {
    assertEqual(validateTagCategoryName(''), 'Category name is required.');
    assertEqual(validateTagCategoryName('Characters'), null);
    assertEqual(validateTagCategoryName('a,b'), 'Category name must not contain a comma.');
    assertEqual(validateTagCategoryName('x'.repeat(LIMITS.tagNameMax + 1)), `Category name must be at most ${LIMITS.tagNameMax} characters.`);
}

export function testPasswordMatchValidation() {
    assertEqual(validatePasswordMatch('long-enough-pass', 'different-pass'), 'Passwords do not match.');
    assertEqual(validatePasswordMatch('long-enough-pass', 'long-enough-pass'), null);
}

export function testLimitsComeFromTheGeneratedContract() {
    assertDeepEqual(LIMITS, VALIDATION_CONTRACT.limits);
    assertDeepEqual(Object.keys(LIMITS).sort(), [
        'blacklistedTagsMax',
        'calculationTitleMax',
        'decisionCustomTextMax',
        'decisionLabelMax',
        'decisionOptionMax',
        'decisionTextMax',
        'displayNameMax',
        'expenseAmountMaxCents',
        'expenseFrequencyMax',
        'loginNameMax',
        'passwordMax',
        'passwordMaxBytes',
        'passwordMin',
        'shareLinkNameMax',
        'tagNameMax',
        'taskCommentBodyMax',
        'taskDescriptionMax',
        'taskTextFieldMax',
        'taskTitleMax',
        'webauthnCredentialNameMax',
    ]);
    for (const [name, limit] of Object.entries(LIMITS)) {
        assertTrue(Number.isSafeInteger(limit) && limit > 0, `${name} must be a positive integer`);
    }
    assertTrue(Object.isFrozen(VALIDATION_CONTRACT), 'the contract must be read-only');
}

export function testGlobalSettingValidationUsesTheGeneratedRanges() {
    assertDeepEqual(SETTING_LIMITS, VALIDATION_CONTRACT.settings);
    assertEqual(Object.keys(SETTING_LIMITS).length, 12);
    for (const [name, range] of Object.entries(SETTING_LIMITS)) {
        assertTrue(Number.isSafeInteger(range.min) && range.min > 0, `${name} min must be positive`);
        assertTrue(Number.isSafeInteger(range.max) && range.max >= range.min, `${name} max must be at least min`);
    }
    assertEqual(validateGlobalSettingValue('auditLogRetentionMonths', '3', 'Audit log retention'), null);
    assertEqual(validateGlobalSettingValue('auditLogRetentionMonths', '0', 'Audit log retention'),
        'Audit log retention must be between 1 and 120.');
    assertEqual(validateGlobalSettingValue('auditLogRetentionMonths', '121', 'Audit log retention'),
        'Audit log retention must be between 1 and 120.');
    assertEqual(validateGlobalSettingValue('auditLogRetentionMonths', '1.5', 'Audit log retention'),
        'Audit log retention must be a whole number.');
    assertEqual(validateGlobalSettingValue('unknownSetting', '1', 'Unknown'), 'Unknown is not a recognized setting.');
}
