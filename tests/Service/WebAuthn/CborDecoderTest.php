<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\WebAuthn;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\WebAuthn\CborDecoder;
use SmolCms\Service\WebAuthn\WebAuthnException;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\WebAuthnTestUtils;

class CborDecoderTest extends SimpleTestCase
{
    use AssertThrowsTrait;

    private CborDecoder $decoder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->decoder = new CborDecoder();
    }

    public function testDecodesDefiniteScalarsAndContainers(): void
    {
        self::assertSame(0, $this->decoder->decode(hex2bin('00')));
        self::assertSame(23, $this->decoder->decode(hex2bin('17')));
        self::assertSame(24, $this->decoder->decode(hex2bin('1818')));
        self::assertSame(256, $this->decoder->decode(hex2bin('190100')));
        self::assertSame(65536, $this->decoder->decode(hex2bin('1a00010000')));
        self::assertSame(4294967296, $this->decoder->decode(hex2bin('1b0000000100000000')));
        self::assertSame(PHP_INT_MAX, $this->decoder->decode(hex2bin('1b7fffffffffffffff')));
        self::assertSame(-1, $this->decoder->decode(hex2bin('20')));
        self::assertSame(-24, $this->decoder->decode(hex2bin('37')));
        self::assertSame(-25, $this->decoder->decode(hex2bin('3818')));
        self::assertSame(-1000, $this->decoder->decode(hex2bin('3903e7')));
        self::assertSame(PHP_INT_MIN, $this->decoder->decode(hex2bin('3b7fffffffffffffff')));
        self::assertSame("\x01\x02\x03", $this->decoder->decode(hex2bin('43010203')));
        self::assertSame('foo', $this->decoder->decode(hex2bin('63666f6f')));
        self::assertFalse($this->decoder->decode(hex2bin('f4')));
        self::assertTrue($this->decoder->decode(hex2bin('f5')));
        self::assertNull($this->decoder->decode(hex2bin('f6')));
        self::assertSame(
            [1, 'hi', true],
            $this->decoder->decode(hex2bin('8301626869f5')),
        );
        self::assertSame(
            ['a' => 1, 'b' => null],
            $this->decoder->decode(hex2bin('a26161016162f6')),
        );
        self::assertSame(
            [1 => [2, 3], 'x' => ['y' => 4]],
            $this->decoder->decode(hex2bin('a2018202036178a1617904')),
        );
    }

    public function testDecodesValidIndefiniteLengthValues(): void
    {
        self::assertSame('', $this->decoder->decode(hex2bin('5fff')));
        self::assertSame("\x01\x02\x03", $this->decoder->decode(hex2bin('5f4201024103ff')));
        self::assertSame('', $this->decoder->decode(hex2bin('7fff')));
        self::assertSame('hi!', $this->decoder->decode(hex2bin('7f6268696121ff')));
        self::assertSame([], $this->decoder->decode(hex2bin('9fff')));
        self::assertSame([1, 2], $this->decoder->decode(hex2bin('9f0102ff')));
        self::assertSame([], $this->decoder->decode(hex2bin('bfff')));
        self::assertSame(
            ['a' => 1, 'b' => 2],
            $this->decoder->decode(hex2bin('bf616101616202ff')),
        );
        self::assertSame(
            [1, ['a' => [2]]],
            $this->decoder->decode(hex2bin('9f01a161619f02ffff')),
        );
    }

    public function testDecodePrefixAdvancesPastOneValue(): void
    {
        $data = hex2bin('01a1616102');
        $offset = 0;
        self::assertSame(1, $this->decoder->decodePrefix($data, $offset));
        self::assertSame(1, $offset);
        self::assertSame(['a' => 2], $this->decoder->decodePrefix($data, $offset));
        self::assertSame(strlen($data), $offset);
    }

    public function testDecodeMapRequiresATopLevelMap(): void
    {
        $map = $this->decoder->decodeMap(hex2bin('a1616101'));
        self::assertTrue($map->isMap());
        self::assertSame(['a' => 1], $map->toNative());

        foreach (['80', '9fff', '01'] as $hex) {
            $this->assertThrows(WebAuthnException::class, fn() => $this->decoder->decodeMap(hex2bin($hex)));
        }

        $data = hex2bin('a161610180');
        $offset = 0;
        $prefixMap = $this->decoder->decodeMapPrefix($data, $offset);
        self::assertTrue($prefixMap->isMap());
        self::assertSame(['a' => 1], $prefixMap->toNative());
        self::assertSame(4, $offset);
        $this->assertThrows(WebAuthnException::class, fn() => $this->decoder->decodeMapPrefix($data, $offset));
    }

    public function testTypedDecodingPreservesByteAndTextStringsAndContainerKinds(): void
    {
        $byteString = $this->decoder->decodeValue(WebAuthnTestUtils::encodeCborBytes("\x01"));
        self::assertTrue($byteString->isByteString());
        self::assertFalse($byteString->isTextString());
        self::assertSame("\x01", $byteString->stringValue());

        $textString = $this->decoder->decodeValue(WebAuthnTestUtils::encodeCborText('1'));
        self::assertTrue($textString->isTextString());
        self::assertFalse($textString->isByteString());
        self::assertSame('1', $textString->stringValue());

        $unsigned = $this->decoder->decodeValue(hex2bin('01'));
        self::assertTrue($unsigned->isUnsignedInteger());
        self::assertTrue($unsigned->isInteger());
        self::assertSame(1, $unsigned->intValue());

        $negative = $this->decoder->decodeValue(hex2bin('20'));
        self::assertTrue($negative->isNegativeInteger());
        self::assertSame(-1, $negative->intValue());

        $array = $this->decoder->decodeValue(hex2bin('80'));
        self::assertTrue($array->isArray());
        self::assertFalse($array->isMap());
        self::assertSame([], $array->toNative());

        $map = $this->decoder->decodeValue(hex2bin('a0'));
        self::assertTrue($map->isMap());
        self::assertFalse($map->isArray());
        self::assertSame([], $map->toNative());

        $simple = $this->decoder->decodeValue(hex2bin('f6'));
        self::assertTrue($simple->isSimple());
        self::assertNull($simple->simpleValue());
    }

    public function testTypedMapPreservesIntegerAndTextLabelsSeparately(): void
    {
        $encoded = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborText('int-key')],
            [WebAuthnTestUtils::encodeCborText('1'), WebAuthnTestUtils::encodeCborText('text-key')],
        ]);

        $map = $this->decoder->decodeMap($encoded);
        $entries = $map->mapEntries();
        self::assertCount(2, $entries);
        self::assertTrue($entries[0]->key->isInteger());
        self::assertSame(1, $entries[0]->key->intValue());
        self::assertTrue($entries[1]->key->isTextString());
        self::assertSame('1', $entries[1]->key->stringValue());
        $this->assertThrows(WebAuthnException::class, fn() => $map->toNative());
    }

    #[DataProvider('malformedProvider')]
    public function testRejectsMalformedInputWithoutWarnings(string $hex): void
    {
        $this->expectException(WebAuthnException::class);
        $this->decoder->decode(hex2bin($hex));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedProvider(): array
    {
        return [
            'empty input' => [''],
            'break alone' => ['ff'],
            'trailing data' => ['0000'],
            'truncated one-byte argument' => ['18'],
            'truncated two-byte argument' => ['1901'],
            'truncated four-byte argument' => ['1a0001'],
            'truncated eight-byte argument' => ['1b0001'],
            'integer above signed range' => ['1b8000000000000000'],
            'negative integer below signed range' => ['3b8000000000000000'],
            'truncated byte string' => ['430102'],
            'truncated text string' => ['63666f'],
            'invalid utf-8 text' => ['62c328'],
            'tag' => ['c060'],
            'tag with nested value' => ['d82000'],
            'half float' => ['f93c00'],
            'single float' => ['fa3f800000'],
            'double float' => ['fb3ff0000000000000'],
            'undefined' => ['f7'],
            'unassigned simple' => ['e0'],
            'simple with extended value' => ['f800'],
            'reserved additional 28' => ['1c'],
            'reserved additional 29' => ['1d'],
            'reserved additional 30' => ['1e'],
            'indefinite unsigned integer' => ['1f'],
            'indefinite negative integer' => ['3f'],
            'array key map key' => ['a18000'],
            'map key boolean' => ['a1f500'],
            'duplicate map key' => ['a2616101616102'],
            'duplicate integer map key' => ['a201010102'],
            'unclosed indefinite string' => ['5f420102'],
            'malformed string chunk major' => ['5f6161ff'],
            'nested indefinite string chunk' => ['5f5fffff'],
            'unclosed indefinite array' => ['9f01'],
            'unclosed indefinite map' => ['bf616101'],
            'odd indefinite map' => ['bf6161ff'],
            'break as indefinite map value' => ['bf6161ff'],
            'break outside container' => ['01ff'],
        ];
    }

    public function testRejectsOversizedInput(): void
    {
        $this->expectException(WebAuthnException::class);
        $this->decoder->decode(str_repeat("\x00", WebAuthnLimits::MAX_CBOR_BYTES + 1));
    }

    public function testRejectsExcessiveNestingDepth(): void
    {
        $allowed = str_repeat("\x81", WebAuthnLimits::MAX_CBOR_DEPTH) . "\x00";
        $decoded = $this->decoder->decode($allowed);
        for ($depth = 0; $depth < WebAuthnLimits::MAX_CBOR_DEPTH; $depth++) {
            self::assertIsArray($decoded);
            $decoded = $decoded[0];
        }
        self::assertSame(0, $decoded);

        $this->expectException(WebAuthnException::class);
        $this->decoder->decode(str_repeat("\x81", WebAuthnLimits::MAX_CBOR_DEPTH + 1) . "\x00");
    }

    public function testRejectsExcessiveItemCount(): void
    {
        $encoded = hex2bin('991001') . str_repeat("\x00", 4097);

        $this->expectException(WebAuthnException::class);
        $this->decoder->decode($encoded);
    }
}
