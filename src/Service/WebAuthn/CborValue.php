<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/**
 * Typed CBOR value that preserves the distinction between integers, byte
 * strings, text strings, arrays, maps, and simple values. This prevents PHP
 * string and array coercion from hiding malformed WebAuthn structures.
 */
final readonly class CborValue
{
    private const int TYPE_UNSIGNED_INTEGER = 0;
    private const int TYPE_NEGATIVE_INTEGER = 1;
    private const int TYPE_BYTE_STRING = 2;
    private const int TYPE_TEXT_STRING = 3;
    private const int TYPE_ARRAY = 4;
    private const int TYPE_MAP = 5;
    private const int TYPE_SIMPLE = 7;

    private function __construct(
        private int $type,
        #[SensitiveParameter] private mixed $value,
    ) {
    }

    public static function unsignedInteger(int $value): self
    {
        return new self(self::TYPE_UNSIGNED_INTEGER, $value);
    }

    public static function negativeInteger(int $value): self
    {
        return new self(self::TYPE_NEGATIVE_INTEGER, $value);
    }

    public static function integer(int $value): self
    {
        return $value >= 0 ? self::unsignedInteger($value) : self::negativeInteger($value);
    }

    public static function byteString(#[SensitiveParameter] string $value): self
    {
        return new self(self::TYPE_BYTE_STRING, $value);
    }

    public static function textString(#[SensitiveParameter] string $value): self
    {
        return new self(self::TYPE_TEXT_STRING, $value);
    }

    /**
     * @param list<CborValue> $items
     */
    public static function array(#[SensitiveParameter] array $items): self
    {
        return new self(self::TYPE_ARRAY, $items);
    }

    /**
     * @param list<CborMapEntry> $entries
     */
    public static function map(#[SensitiveParameter] array $entries): self
    {
        return new self(self::TYPE_MAP, $entries);
    }

    public static function simple(bool|null $value): self
    {
        return new self(self::TYPE_SIMPLE, $value);
    }

    public function isUnsignedInteger(): bool
    {
        return $this->type === self::TYPE_UNSIGNED_INTEGER;
    }

    public function isNegativeInteger(): bool
    {
        return $this->type === self::TYPE_NEGATIVE_INTEGER;
    }

    public function isInteger(): bool
    {
        return $this->type === self::TYPE_UNSIGNED_INTEGER
            || $this->type === self::TYPE_NEGATIVE_INTEGER;
    }

    public function intValue(): int
    {
        if (!$this->isInteger()) {
            throw new WebAuthnException('CBOR value is not an integer.');
        }
        return $this->value;
    }

    public function isByteString(): bool
    {
        return $this->type === self::TYPE_BYTE_STRING;
    }

    public function isTextString(): bool
    {
        return $this->type === self::TYPE_TEXT_STRING;
    }

    public function isString(): bool
    {
        return $this->isByteString() || $this->isTextString();
    }

    public function stringValue(): string
    {
        if (!$this->isString()) {
            throw new WebAuthnException('CBOR value is not a string.');
        }
        return $this->value;
    }

    public function isArray(): bool
    {
        return $this->type === self::TYPE_ARRAY;
    }

    /**
     * @return list<CborValue>
     */
    public function arrayItems(): array
    {
        if (!$this->isArray()) {
            throw new WebAuthnException('CBOR value is not an array.');
        }
        return $this->value;
    }

    public function isMap(): bool
    {
        return $this->type === self::TYPE_MAP;
    }

    /**
     * @return list<CborMapEntry>
     */
    public function mapEntries(): array
    {
        if (!$this->isMap()) {
            throw new WebAuthnException('CBOR value is not a map.');
        }
        return $this->value;
    }

    public function isSimple(): bool
    {
        return $this->type === self::TYPE_SIMPLE;
    }

    public function simpleValue(): bool|null
    {
        if (!$this->isSimple()) {
            throw new WebAuthnException('CBOR value is not a simple value.');
        }
        return $this->value;
    }

    public function toNative(): mixed
    {
        if ($this->isArray()) {
            $result = [];
            foreach ($this->value as $item) {
                $result[] = $item->toNative();
            }
            return $result;
        }
        if ($this->isMap()) {
            $result = [];
            foreach ($this->value as $entry) {
                $key = $entry->key->toNative();
                if (!is_int($key) && !is_string($key)) {
                    throw new WebAuthnException('Unsupported CBOR map key type.');
                }
                if (array_key_exists($key, $result)) {
                    throw new WebAuthnException('Duplicate CBOR map key.');
                }
                $result[$key] = $entry->value->toNative();
            }
            return $result;
        }
        return $this->value;
    }
}
