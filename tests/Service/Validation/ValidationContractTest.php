<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Data\Request\LoginRequest;
use SmolCms\Data\Request\RegisterRequest;
use SmolCms\Data\Request\UserManagementUpdateRequest;
use SmolCms\Data\Request\UserSettingsUpdateRequest;
use SmolCms\Service\Validation\Attribute\ValidateEmail;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;
use SmolCms\Service\Validation\Attribute\ValidateStringSizeBytes;
use SmolCms\TestUtils\SimpleTestCase;

final class ValidationContractTest extends SimpleTestCase
{
    private const string CLIENT_VALIDATION_PATH = ROOT_DIR . '/public/js/validation.js';
    private const string CONTRACT_PATH = ROOT_DIR . '/tests/frontend/validation-contract.json';

    public function testClientLimitsMatchTheSharedContract(): void
    {
        $clientLimits = $this->parseClientLimits();
        $contract = $this->readContract();

        self::assertSame(
            $this->sortByKey($contract['limits']),
            $this->sortByKey($clientLimits),
            'public/js/validation.js LIMITS must match the shared validation contract',
        );
    }

    public function testClientLimitsMatchBackendValidationAttributes(): void
    {
        $limits = $this->parseClientLimits();

        $loginName = $this->getStringSizeLimits(LoginRequest::class, 'loginName');
        self::assertSame(1, $loginName['minLength']);
        self::assertSame($limits['loginNameMax'], $loginName['maxLength']);

        $registerLoginName = $this->getStringSizeLimits(RegisterRequest::class, 'loginName');
        self::assertSame($limits['loginNameMax'], $registerLoginName['maxLength']);
        $managementLoginName = $this->getStringSizeLimits(UserManagementUpdateRequest::class, 'loginName');
        self::assertSame($limits['loginNameMax'], $managementLoginName['maxLength']);

        $email = $this->getStringSizeLimits(RegisterRequest::class, 'email');
        self::assertSame($limits['emailMax'], $email['maxLength']);
        self::assertCount(
            1,
            (new ReflectionProperty(RegisterRequest::class, 'email'))->getAttributes(ValidateEmail::class),
            'RegisterRequest::$email must retain the backend email rule',
        );

        foreach ([
            [RegisterRequest::class, 'displayName'],
            [UserSettingsUpdateRequest::class, 'displayName'],
            [UserManagementUpdateRequest::class, 'displayName'],
        ] as [$class, $property]) {
            self::assertSame($limits['displayNameMax'], $this->getStringSizeLimits($class, $property)['maxLength']);
        }

        foreach ([
            [LoginRequest::class, 'password'],
            [RegisterRequest::class, 'password'],
            [RegisterRequest::class, 'passwordRepeat'],
        ] as [$class, $property]) {
            $size = $this->getStringSizeLimits($class, $property);
            self::assertSame($limits['passwordMin'], $size['minLength']);
            self::assertSame($limits['passwordMax'], $size['maxLength']);
        }

        self::assertSame(
            $limits['passwordMaxBytes'],
            $this->getStringSizeBytesMax(LoginRequest::class, 'password'),
        );
        self::assertSame(
            $limits['passwordMaxBytes'],
            $this->getStringSizeBytesMax(RegisterRequest::class, 'password'),
        );

        self::assertSame(TagInputLimits::MAX_TAG_LENGTH, $limits['tagNameMax']);
    }

    public function testSharedEmailContractContainsBothOutcomes(): void
    {
        $cases = $this->readContract()['emailCases'];

        self::assertNotEmpty($cases);
        self::assertTrue(array_any($cases, static fn(array $case): bool => $case['valid'] === true));
        self::assertTrue(array_any($cases, static fn(array $case): bool => $case['valid'] === false));
    }

    /** @return array<string, array{string, bool}> */
    public static function sharedEmailProvider(): array
    {
        $cases = json_decode(
            (string)file_get_contents(self::CONTRACT_PATH),
            true,
            512,
            JSON_THROW_ON_ERROR,
        )['emailCases'];

        $provided = [];
        foreach ($cases as $case) {
            $provided[json_encode($case['input'])] = [$case['input'], $case['valid']];
        }
        return $provided;
    }

    #[DataProvider('sharedEmailProvider')]
    public function testSharedEmailCasesMatchFilterValidateEmail(string $input, bool $valid): void
    {
        self::assertSame(
            $valid,
            filter_var($input, FILTER_VALIDATE_EMAIL) !== false,
            'FILTER_VALIDATE_EMAIL disagrees with the shared validation contract',
        );
    }

    /** @return array<string, int> */
    private function parseClientLimits(): array
    {
        $source = file_get_contents(self::CLIENT_VALIDATION_PATH);
        self::assertIsString($source);
        self::assertSame(
            1,
            preg_match('/export const LIMITS = \{(?<body>.*?)\};/s', $source, $matches),
            'Could not find the LIMITS block in public/js/validation.js',
        );
        self::assertGreaterThan(
            0,
            preg_match_all(
                '/(?<key>[A-Za-z][A-Za-z0-9]*)\s*:\s*(?<value>\d+)/',
                $matches['body'],
                $entries,
                PREG_SET_ORDER,
            ),
            'Could not parse any limits from public/js/validation.js',
        );

        $limits = [];
        foreach ($entries as $entry) {
            $limits[$entry['key']] = (int)$entry['value'];
        }
        self::assertNotEmpty($limits);
        return $limits;
    }

    /** @return array{limits: array<string, int>, emailCases: list<array{input: string, valid: bool}>} */
    private function readContract(): array
    {
        $contents = file_get_contents(self::CONTRACT_PATH);
        self::assertIsString($contents);
        $contract = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($contract);
        self::assertArrayHasKey('limits', $contract);
        self::assertArrayHasKey('emailCases', $contract);
        self::assertIsArray($contract['limits']);
        self::assertIsArray($contract['emailCases']);
        return $contract;
    }

    /** @return array{minLength: int, maxLength: int} */
    private function getStringSizeLimits(string $class, string $property): array
    {
        $attributes = (new ReflectionProperty($class, $property))->getAttributes(ValidateStringSize::class);
        self::assertCount(1, $attributes, "$class::$property must have exactly one ValidateStringSize attribute");

        $arguments = $attributes[0]->getArguments();
        self::assertArrayHasKey('minLength', $arguments);
        self::assertArrayHasKey('maxLength', $arguments);
        return $arguments;
    }

    private function getStringSizeBytesMax(string $class, string $property): int
    {
        $attributes = (new ReflectionProperty($class, $property))->getAttributes(ValidateStringSizeBytes::class);
        self::assertCount(1, $attributes, "$class::$property must have exactly one ValidateStringSizeBytes attribute");

        $arguments = $attributes[0]->getArguments();
        self::assertArrayHasKey('max', $arguments);
        return $arguments['max'];
    }

    /**
     * @param array<string, int> $values
     * @return array<string, int>
     */
    private function sortByKey(array $values): array
    {
        ksort($values);
        return $values;
    }
}
