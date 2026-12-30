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
 *
 * Typed decoding methods preserve CBOR major types so callers can enforce
 * WebAuthn's exact map, text, and byte-string requirements.
 */
final class CborDecoder
{
    private const int ADDITIONAL_INFO_INDEFINITE = 31;
    private const int BREAK_BYTE = 0xFF;
    private const int MAJOR_TYPE_MAP = 5;

    public function decode(#[SensitiveParameter] string $data): mixed
    {
        $value = $this->decodeValue($data);
        return $value->toNative();
    }

    public function decodeValue(#[SensitiveParameter] string $data): CborValue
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

    public function decodeMap(#[SensitiveParameter] string $data): CborValue
    {
        $this->assertInputSize($data);
        if ($data === '' || (ord($data[0]) >> 5) !== self::MAJOR_TYPE_MAP) {
            throw new WebAuthnException('CBOR value must be a map.');
        }
        $value = $this->decodeValue($data);
        if (!$value->isMap()) {
            throw new WebAuthnException('CBOR value must be a map.');
        }
        return $value;
    }

    public function decodePrefix(
        #[SensitiveParameter] string $data,
        int &$offset = 0,
    ): mixed {
        $value = $this->decodePrefixValue($data, $offset);
        return $value->toNative();
    }

    /**
     * Decodes one CBOR value starting at $offset and advances $offset past it.
     * Callers that decode embedded values validate any remaining bytes.
     */
    public function decodePrefixValue(
        #[SensitiveParameter] string $data,
        int &$offset = 0,
    ): CborValue {
        $this->assertInputSize($data);
        if ($offset < 0 || $offset >= strlen($data)) {
            throw new WebAuthnException('Unexpected end of CBOR input.');
        }
        $items = 0;
        return $this->decodeItem($data, $offset, 0, $items);
    }

    /**
     * Decodes one CBOR map starting at $offset and advances $offset past it.
     */
    public function decodeMapPrefix(
        #[SensitiveParameter] string $data,
        int &$offset = 0,
    ): CborValue {
        $this->assertInputSize($data);
        if ($offset < 0 || $offset >= strlen($data)) {
            throw new WebAuthnException('Unexpected end of CBOR input.');
        }
        if ((ord($data[$offset]) >> 5) !== self::MAJOR_TYPE_MAP) {
            throw new WebAuthnException('CBOR value must be a map.');
        }
        $value = $this->decodePrefixValue($data, $offset);
        if (!$value->isMap()) {
            throw new WebAuthnException('CBOR value must be a map.');
        }
        return $value;
    }

    private function assertInputSize(#[SensitiveParameter] string $data): void
    {
        if (strlen($data) > WebAuthnLimits::MAX_CBOR_BYTES) {
            throw new WebAuthnException('CBOR input exceeds the maximum size.');
        }
    }

    private function decodeItem(
        #[SensitiveParameter] string $data,
        int &$offset,
        int $depth,
        int &$items,
    ): CborValue {
        $this->countItem($items);
        if ($offset >= strlen($data)) {
            throw new WebAuthnException('Unexpected end of CBOR input.');
        }

        $initial = ord($data[$offset]);
        $offset++;
        $majorType = $initial >> 5;
        $additional = $initial & 0x1F;

        return match ($majorType) {
            0 => CborValue::unsignedInteger(
                $this->readUnsignedArgument($data, $offset, $additional),
            ),
            1 => CborValue::negativeInteger(
                -$this->readUnsignedArgument($data, $offset, $additional) - 1,
            ),
            2, 3 => $this->decodeString($data, $offset, $majorType, $additional, $items),
            4 => $this->decodeArray($data, $offset, $additional, $depth, $items),
            5 => $this->decodeMapItem($data, $offset, $additional, $depth, $items),
            6 => throw new WebAuthnException('CBOR tags are not supported.'),
            7 => $this->decodeSimpleValue($additional),
        };
    }

    private function readUnsignedArgument(
        #[SensitiveParameter] string $data,
        int &$offset,
        int $additional,
    ): int {
        return match (true) {
            $additional < 24 => $additional,
            $additional === 24 => $this->readUnsignedBytes($data, $offset, 1),
            $additional === 25 => $this->readUnsignedBytes($data, $offset, 2),
            $additional === 26 => $this->readUnsignedBytes($data, $offset, 4),
            $additional === 27 => $this->readUnsignedBytes($data, $offset, 8),
            default => throw new WebAuthnException('Invalid CBOR additional information.'),
        };
    }

    private function readUnsignedBytes(
        #[SensitiveParameter] string $data,
        int &$offset,
        int $byteCount,
    ): int {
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
        #[SensitiveParameter] string $data,
        int &$offset,
        int $majorType,
        int $additional,
        int &$items,
    ): CborValue {
        if ($additional === self::ADDITIONAL_INFO_INDEFINITE) {
            return $this->decodeIndefiniteString($data, $offset, $majorType, $items);
        }

        $length = $this->readUnsignedArgument($data, $offset, $additional);
        if ($length > strlen($data) - $offset) {
            throw new WebAuthnException('Unexpected end of CBOR string.');
        }
        $value = substr($data, $offset, $length);
        $offset += $length;
        if ($majorType === 3) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new WebAuthnException('CBOR text string is not valid UTF-8.');
            }
            return CborValue::textString($value);
        }
        return CborValue::byteString($value);
    }

    private function decodeIndefiniteString(
        #[SensitiveParameter] string $data,
        int &$offset,
        int $majorType,
        int &$items,
    ): CborValue {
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

        if ($majorType === 3) {
            if (!mb_check_encoding($result, 'UTF-8')) {
                throw new WebAuthnException('CBOR text string is not valid UTF-8.');
            }
            return CborValue::textString($result);
        }
        return CborValue::byteString($result);
    }

    private function decodeArray(
        #[SensitiveParameter] string $data,
        int &$offset,
        int $additional,
        int $depth,
        int &$items,
    ): CborValue {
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
            return CborValue::array($result);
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
        return CborValue::array($result);
    }

    private function decodeMapItem(
        #[SensitiveParameter] string $data,
        int &$offset,
        int $additional,
        int $depth,
        int &$items,
    ): CborValue {
        if ($depth >= WebAuthnLimits::MAX_CBOR_DEPTH) {
            throw new WebAuthnException('CBOR nesting depth exceeds the maximum.');
        }

        $entries = [];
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
                $this->insertMapEntry($entries, $seenKeys, $key, $value);
            }
            return CborValue::map($entries);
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
            $this->insertMapEntry($entries, $seenKeys, $key, $value);
        }
        return CborValue::map($entries);
    }

    /**
     * @param list<CborMapEntry> $entries
     * @param array<string, true> $seenKeys
     */
    private function insertMapEntry(
        #[SensitiveParameter] array &$entries,
        #[SensitiveParameter] array &$seenKeys,
        #[SensitiveParameter] CborValue $key,
        #[SensitiveParameter] CborValue $value,
    ): void {
        $signature = $this->mapKeySignature($key);
        if (array_key_exists($signature, $seenKeys)) {
            throw new WebAuthnException('Duplicate CBOR map key.');
        }
        $seenKeys[$signature] = true;
        $entries[] = new CborMapEntry($key, $value);
    }

    private function mapKeySignature(#[SensitiveParameter] CborValue $key): string
    {
        if ($key->isInteger()) {
            return 'i:' . $key->intValue();
        }
        if ($key->isByteString()) {
            return 'b:' . base64_encode($key->stringValue());
        }
        if ($key->isTextString()) {
            return 't:' . $key->stringValue();
        }
        throw new WebAuthnException('Unsupported CBOR map key type.');
    }

    private function decodeSimpleValue(int $additional): CborValue
    {
        return match ($additional) {
            20 => CborValue::simple(false),
            21 => CborValue::simple(true),
            22 => CborValue::simple(null),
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
