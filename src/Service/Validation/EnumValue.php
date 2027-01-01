<?php

declare(strict_types=1);

namespace SmolCms\Service\Validation;

/**
 * Shared strict parser for backed enum values. Request validation and domain
 * rules use it so wrong scalar types and unknown values are rejected
 * identically everywhere.
 */
final class EnumValue
{
    private function __construct()
    {
    }

    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enumClass
     * @return ?T
     */
    public static function tryParse(string $enumClass, mixed $value): ?\BackedEnum
    {
        $cases = $enumClass::cases();
        // tryFrom() rejects a wrong scalar type with a TypeError, so compare the backing type first.
        if ($cases === [] || gettype($value) !== gettype($cases[0]->value)) {
            return null;
        }
        return $enumClass::tryFrom($value);
    }

    /**
     * @param class-string<\BackedEnum> $enumClass
     * @return list<int|string>
     */
    public static function values(string $enumClass): array
    {
        return $enumClass::cases()
            |> array_column(?, 'value')
            |> array_values(?);
    }
}
