<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/**
 * Bounded CBOR decoder for the WebAuthn subset: unsigned and negative
 * integers, byte and text strings, arrays, maps, booleans, and null.
 * Tags and floating-point values are rejected. Indefinite lengths are
 * supported where CBOR allows them. Malformed input throws WebAuthnException
 * without PHP warnings or notices.
 */
final class CborDecoder
{
    private const int ADDITIONAL_INFO_INDEFINITE = 31;
    private const int BREAK_BYTE = 0xFF;

    public function decode(#[SensitiveParameter] string $data): mixed
    {
        $this->assertInputSize($data);
        $offset = 0;
        $items = 0;
        $value = $this->decodeItem($data, $offset, 0, $items);
        if ($offset !== strlen($data)) {
            throw new WebAuthnException('Trailing data after CBOR value.');
        }
        return $value;
    }

    /**
     * Decodes exactly one top-level CBOR map.
     *
     * @return array<array-key, mixed>
     */
    public function decodeMap(#[SensitiveParameter] string $data): array
    {
        $this->assertInputSize($data);
        if ($data === '' || (ord($data[0]) >> 5) !== 5) {
            throw new WebAuthnException('CBOR value must be a map.');
        }
        $value = $this->decode($data);
        if (!is_array($value)) {
            throw new WebAuthnException('CBOR value must be a map.');
        }
        return $value;
    }

    /**
     * Decodes one CBOR value starting at $offset and advances $offset past it.
     * Callers that decode embedded values validate any remaining bytes.
     */
    public function decodePrefix(#[SensitiveParameter] string $data, int &$offset = 0): mixed
    {
        $this->assertInputSize($data);
        if ($offset < 0 || $offset >= strlen($data)) {
            throw new WebAuthnException('Unexpected end of CBOR input.');
        }
        $items = 0;
        return $this->decodeItem($data, $offset, 0, $items);
    }

    /**
     * Decodes one CBOR map starting at $offset and advances $offset past it.
     *
     * @return array<array-key, mixed>
     */
    public function decodeMapPrefix(#[SensitiveParameter] string $data, int &$offset = 0): array
    {
        $this->assertInputSize($data);
        if ($offset < 0 || $offset >= strlen($data)) {
            throw new WebAuthnException('Unexpected end of CBOR input.');
        }
        if ((ord($data[$offset]) >> 5) !== 5) {
            throw new WebAuthnException('CBOR value must be a map.');
        }
        $value = $this->decodePrefix($data, $offset);
        if (!is_array($value)) {
            throw new WebAuthnException('CBOR value must be a map.');
        }
        return $value;
    }

    private function assertInputSize(string $data): void
    {
        if (strlen($data) > WebAuthnLimits::MAX_CBOR_BYTES) {
            throw new WebAuthnException('CBOR input exceeds the maximum size.');
        }
    }

    private function decodeItem(string $data, int &$offset, int $depth, int &$items): mixed
    {
        $this->countItem($items);
        if ($offset >= strlen($data)) {
            throw new WebAuthnException('Unexpected end of CBOR input.');
        }

        $initial = ord($data[$offset]);
        $offset++;
        $majorType = $initial >> 5;
        $additional = $initial & 0x1F;

        return match ($majorType) {
            0 => $this->readUnsignedArgument($data, $offset, $additional),
            1 => -$this->readUnsignedArgument($data, $offset, $additional) - 1,
            2, 3 => $this->decodeString($data, $offset, $majorType, $additional, $items),
            4 => $this->decodeArray($data, $offset, $additional, $depth, $items),
            5 => $this->decodeMapValue($data, $offset, $additional, $depth, $items),
            6 => throw new WebAuthnException('CBOR tags are not supported.'),
            7 => $this->decodeSimpleValue($additional),
        };
    }

    private function readUnsignedArgument(string $data, int &$offset, int $additional): int
    {
        return match (true) {
            $additional < 24 => $additional,
            $additional === 24 => $this->readUnsignedBytes($data, $offset, 1),
            $additional === 25 => $this->readUnsignedBytes($data, $offset, 2),
            $additional === 26 => $this->readUnsignedBytes($data, $offset, 4),
            $additional === 27 => $this->readUnsignedBytes($data, $offset, 8),
            default => throw new WebAuthnException('Invalid CBOR additional information.'),
        };
    }

    private function readUnsignedBytes(string $data, int &$offset, int $byteCount): int
    {
        if (strlen($data) - $offset < $byteCount) {
            throw new WebAuthnException('Unexpected end of CBOR input.');
        }
        if ($byteCount === 8 && ord($data[$offset]) > 0x7F) {
            throw new WebAuthnException('CBOR integer exceeds the supported range.');
        }

        $value = 0;
        for ($index = 0; $index < $byteCount; $index++) {
            $value = ($value << 8) | ord($data[$offset + $index]);
        }
        $offset += $byteCount;
        return $value;
    }

    private function decodeString(
        string $data,
        int &$offset,
        int $majorType,
        int $additional,
        int &$items,
    ): string {
        if ($additional === self::ADDITIONAL_INFO_INDEFINITE) {
            return $this->decodeIndefiniteString($data, $offset, $majorType, $items);
        }

        $length = $this->readUnsignedArgument($data, $offset, $additional);
        if ($length > strlen($data) - $offset) {
            throw new WebAuthnException('Unexpected end of CBOR string.');
        }
        $value = substr($data, $offset, $length);
        $offset += $length;
        if ($majorType === 3 && !mb_check_encoding($value, 'UTF-8')) {
            throw new WebAuthnException('CBOR text string is not valid UTF-8.');
        }
        return $value;
    }

    private function decodeIndefiniteString(
        string $data,
        int &$offset,
        int $majorType,
        int &$items,
    ): string {
        $result = '';
        while (true) {
            if ($offset >= strlen($data)) {
                throw new WebAuthnException('Unterminated indefinite-length CBOR string.');
            }
            if (ord($data[$offset]) === self::BREAK_BYTE) {
                $offset++;
                break;
            }

            $this->countItem($items);
            $initial = ord($data[$offset]);
            $offset++;
            $chunkMajorType = $initial >> 5;
            $chunkAdditional = $initial & 0x1F;
            if ($chunkMajorType !== $majorType || $chunkAdditional === self::ADDITIONAL_INFO_INDEFINITE) {
                throw new WebAuthnException('Invalid indefinite-length CBOR string chunk.');
            }

            $chunkLength = $this->readUnsignedArgument($data, $offset, $chunkAdditional);
            if ($chunkLength > strlen($data) - $offset) {
                throw new WebAuthnException('Unexpected end of CBOR string chunk.');
            }
            $chunk = substr($data, $offset, $chunkLength);
            $offset += $chunkLength;
            if ($majorType === 3 && !mb_check_encoding($chunk, 'UTF-8')) {
                throw new WebAuthnException('CBOR text string is not valid UTF-8.');
            }
            $result .= $chunk;
        }

        if ($majorType === 3 && !mb_check_encoding($result, 'UTF-8')) {
            throw new WebAuthnException('CBOR text string is not valid UTF-8.');
        }
        return $result;
    }

    private function decodeArray(
        string $data,
        int &$offset,
        int $additional,
        int $depth,
        int &$items,
    ): array {
        if ($depth >= WebAuthnLimits::MAX_CBOR_DEPTH) {
            throw new WebAuthnException('CBOR nesting depth exceeds the maximum.');
        }

        $result = [];
        if ($additional === self::ADDITIONAL_INFO_INDEFINITE) {
            while (true) {
                if ($offset >= strlen($data)) {
                    throw new WebAuthnException('Unterminated indefinite-length CBOR array.');
                }
                if (ord($data[$offset]) === self::BREAK_BYTE) {
                    $offset++;
                    break;
                }
                $result[] = $this->decodeItem($data, $offset, $depth + 1, $items);
            }
            return $result;
        }

        $length = $this->readUnsignedArgument($data, $offset, $additional);
        if ($length > strlen($data) - $offset) {
            throw new WebAuthnException('Unexpected end of CBOR array.');
        }
        if ($length > WebAuthnLimits::MAX_CBOR_ITEMS - $items) {
            throw new WebAuthnException('CBOR item limit exceeded.');
        }
        for ($index = 0; $index < $length; $index++) {
            $result[] = $this->decodeItem($data, $offset, $depth + 1, $items);
        }
        return $result;
    }

    private function decodeMapValue(
        string $data,
        int &$offset,
        int $additional,
        int $depth,
        int &$items,
    ): array {
        if ($depth >= WebAuthnLimits::MAX_CBOR_DEPTH) {
            throw new WebAuthnException('CBOR nesting depth exceeds the maximum.');
        }

        $result = [];
        $seenKeys = [];
        if ($additional === self::ADDITIONAL_INFO_INDEFINITE) {
            while (true) {
                if ($offset >= strlen($data)) {
                    throw new WebAuthnException('Unterminated indefinite-length CBOR map.');
                }
                if (ord($data[$offset]) === self::BREAK_BYTE) {
                    $offset++;
                    break;
                }
                $key = $this->decodeItem($data, $offset, $depth + 1, $items);
                $value = $this->decodeItem($data, $offset, $depth + 1, $items);
                $this->insertMapEntry($result, $seenKeys, $key, $value);
            }
            return $result;
        }

        $length = $this->readUnsignedArgument($data, $offset, $additional);
        if ($length > intdiv(strlen($data) - $offset, 2)) {
            throw new WebAuthnException('Unexpected end of CBOR map.');
        }
        if ($length > intdiv(WebAuthnLimits::MAX_CBOR_ITEMS - $items, 2)) {
            throw new WebAuthnException('CBOR item limit exceeded.');
        }
        for ($index = 0; $index < $length; $index++) {
            $key = $this->decodeItem($data, $offset, $depth + 1, $items);
            $value = $this->decodeItem($data, $offset, $depth + 1, $items);
            $this->insertMapEntry($result, $seenKeys, $key, $value);
        }
        return $result;
    }

    /**
     * @param array<array-key, mixed> $map
     * @param array<string, true> $seenKeys
     */
    private function insertMapEntry(array &$map, array &$seenKeys, mixed $key, mixed $value): void
    {
        if (!is_int($key) && !is_string($key)) {
            throw new WebAuthnException('Unsupported CBOR map key type.');
        }
        $seenKey = (is_int($key) ? 'i:' : 's:') . $key;
        if (array_key_exists($seenKey, $seenKeys) || array_key_exists($key, $map)) {
            throw new WebAuthnException('Duplicate CBOR map key.');
        }
        $seenKeys[$seenKey] = true;
        $map[$key] = $value;
    }

    private function decodeSimpleValue(int $additional): bool|null
    {
        return match ($additional) {
            20 => false,
            21 => true,
            22 => null,
            31 => throw new WebAuthnException('Unexpected CBOR break code.'),
            default => throw new WebAuthnException('Unsupported CBOR simple or floating-point value.'),
        };
    }

    private function countItem(int &$items): void
    {
        $items++;
        if ($items > WebAuthnLimits::MAX_CBOR_ITEMS) {
            throw new WebAuthnException('CBOR item limit exceeded.');
        }
    }
}
