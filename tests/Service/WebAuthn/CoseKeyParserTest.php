<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\WebAuthn;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\CborMapEntry;
use SmolCms\Service\WebAuthn\CborValue;
use SmolCms\Service\WebAuthn\CoseKeyParser;
use SmolCms\Service\WebAuthn\WebAuthnAlgorithm;
use SmolCms\Service\WebAuthn\WebAuthnException;
use SmolCms\Service\WebAuthn\WebAuthnPublicKey;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\WebAuthnTestUtils;

class CoseKeyParserTest extends SimpleTestCase
{
    private CoseKeyParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new CoseKeyParser();
    }

    public function testParsesEs256KeyIntoCanonicalSpki(): void
    {
        $key = $this->parser->parse(WebAuthnTestUtils::coseKeyBytes('ES256'));

        self::assertSame(WebAuthnAlgorithm::ES256, $key->algorithm);
        self::assertSame(WebAuthnTestUtils::expectedSpkiBase64Url('ES256'), $key->spkiBase64Url);
        self::assertSame(WebAuthnTestUtils::expectedSpkiDer('ES256'), $key->spkiDer());
        self::assertSame(
            WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            $this->parser->parseMap(WebAuthnTestUtils::coseKeyValue('ES256'))->spkiBase64Url,
        );
    }

    public function testParsesRs256KeyIntoCanonicalSpki(): void
    {
        $key = $this->parser->parse(WebAuthnTestUtils::coseKeyBytes('RS256'));

        self::assertSame(WebAuthnAlgorithm::RS256, $key->algorithm);
        self::assertSame(WebAuthnTestUtils::expectedSpkiBase64Url('RS256'), $key->spkiBase64Url);
        self::assertSame(WebAuthnTestUtils::expectedSpkiDer('RS256'), $key->spkiDer());
        self::assertSame(
            WebAuthnTestUtils::expectedSpkiBase64Url('RS256'),
            $this->parser->parseMap(WebAuthnTestUtils::coseKeyValue('RS256'))->spkiBase64Url,
        );
    }

    public function testRejectsMalformedCborStructures(): void
    {
        $this->expectException(WebAuthnException::class);
        $this->parser->parse(WebAuthnTestUtils::coseKeyBytes('ES256') . "\x00");
    }

    public function testRejectsNonMapCbor(): void
    {
        $this->expectException(WebAuthnException::class);
        $this->parser->parse(WebAuthnTestUtils::encodeCborInt(2));
    }

    public function testRejectsEmptyArrayCbor(): void
    {
        $this->expectException(WebAuthnException::class);
        $this->parser->parse(WebAuthnTestUtils::encodeCborArray([]));
    }

    public function testRejectsDuplicateCoseLabels(): void
    {
        $encoded = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborInt(1)],
            [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborInt(2)],
        ]);

        $this->expectException(WebAuthnException::class);
        $this->parser->parse($encoded);
    }

    public function testRejectsRawCborNumericTextLabels(): void
    {
        $ec = WebAuthnTestUtils::coseKeyMap('ES256');
        $encoded = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborText('1'), WebAuthnTestUtils::encodeCborInt(2)],
            [WebAuthnTestUtils::encodeCborText('3'), WebAuthnTestUtils::encodeCborInt(-7)],
            [WebAuthnTestUtils::encodeCborText('-1'), WebAuthnTestUtils::encodeCborInt(1)],
            [WebAuthnTestUtils::encodeCborText('-2'), WebAuthnTestUtils::encodeCborBytes($ec[-2])],
            [WebAuthnTestUtils::encodeCborText('-3'), WebAuthnTestUtils::encodeCborBytes($ec[-3])],
        ]);

        $this->expectException(WebAuthnException::class);
        $this->parser->parse($encoded);
    }

    public function testRejectsRawCborByteStringLabels(): void
    {
        $ec = WebAuthnTestUtils::coseKeyMap('ES256');
        $encoded = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborBytes('1'), WebAuthnTestUtils::encodeCborInt(2)],
            [WebAuthnTestUtils::encodeCborBytes('3'), WebAuthnTestUtils::encodeCborInt(-7)],
            [WebAuthnTestUtils::encodeCborBytes('-1'), WebAuthnTestUtils::encodeCborInt(1)],
            [WebAuthnTestUtils::encodeCborBytes('-2'), WebAuthnTestUtils::encodeCborBytes($ec[-2])],
            [WebAuthnTestUtils::encodeCborBytes('-3'), WebAuthnTestUtils::encodeCborBytes($ec[-3])],
        ]);

        $this->expectException(WebAuthnException::class);
        $this->parser->parse($encoded);
    }

    public function testRejectsRawCborTextStringRsaExponent(): void
    {
        $rsa = WebAuthnTestUtils::coseKeyMap('RS256');
        $encoded = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborInt(3)],
            [WebAuthnTestUtils::encodeCborInt(3), WebAuthnTestUtils::encodeCborInt(-257)],
            [WebAuthnTestUtils::encodeCborInt(-1), WebAuthnTestUtils::encodeCborBytes($rsa[-1])],
            [WebAuthnTestUtils::encodeCborInt(-2), WebAuthnTestUtils::encodeCborText("\x01\x00\x01")],
        ]);

        $this->expectException(WebAuthnException::class);
        $this->parser->parse($encoded);
    }

    #[DataProvider('invalidMapProvider')]
    public function testRejectsUnsupportedOrMalformedKeyMaps(CborValue $map): void
    {
        $this->expectException(WebAuthnException::class);
        $this->parser->parseMap($map);
    }

    /**
     * @return array<string, array{0: CborValue}>
     */
    public static function invalidMapProvider(): array
    {
        $ec = WebAuthnTestUtils::coseKeyMap('ES256');
        $rsa = WebAuthnTestUtils::coseKeyMap('RS256');
        $x = $ec[-2];
        $y = $ec[-3];

        $numericStringLabels = CborValue::map([
            new CborMapEntry(CborValue::textString('1'), CborValue::integer(2)),
            new CborMapEntry(CborValue::textString('3'), CborValue::integer(-7)),
            new CborMapEntry(CborValue::textString('-1'), CborValue::integer(1)),
            new CborMapEntry(CborValue::textString('-2'), CborValue::byteString($x)),
            new CborMapEntry(CborValue::textString('-3'), CborValue::byteString($y)),
        ]);
        $byteStringLabels = CborValue::map([
            new CborMapEntry(CborValue::byteString('1'), CborValue::integer(2)),
            new CborMapEntry(CborValue::byteString('3'), CborValue::integer(-7)),
            new CborMapEntry(CborValue::byteString('-1'), CborValue::integer(1)),
            new CborMapEntry(CborValue::byteString('-2'), CborValue::byteString($x)),
            new CborMapEntry(CborValue::byteString('-3'), CborValue::byteString($y)),
        ]);

        return [
            'unsupported key type' => [WebAuthnTestUtils::cborMapFromArray([1 => 1, 3 => -7])],
            'missing key type' => [WebAuthnTestUtils::cborMapFromArray([
                3 => -7,
                -1 => 1,
                -2 => $x,
                -3 => $y,
            ])],
            'text key type' => [WebAuthnTestUtils::cborMapFromArray([
                1 => CborValue::textString('2'),
                3 => -7,
                -1 => 1,
                -2 => $x,
                -3 => $y,
            ])],
            'numeric text labels' => [$numericStringLabels],
            'byte string labels' => [$byteStringLabels],
            'unsupported ec algorithm' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -35,
                -1 => 1,
                -2 => $x,
                -3 => $y,
            ])],
            'mismatched rsa algorithm on ec key' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -257,
                -1 => 1,
                -2 => $x,
                -3 => $y,
            ])],
            'unsupported curve' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -7,
                -1 => 2,
                -2 => $x,
                -3 => $y,
            ])],
            'missing x and y' => [WebAuthnTestUtils::cborMapFromArray([1 => 2, 3 => -7, -1 => 1])],
            'missing y' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => $x,
            ])],
            'extra parameter' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => $x,
                -3 => $y,
                2 => 'kid',
            ])],
            'text label' => [WebAuthnTestUtils::cborMapFromArray([
                'kty' => 2,
                3 => -7,
                -1 => 1,
                -2 => $x,
                -3 => $y,
            ])],
            'x wrong length' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => substr($x, 1),
                -3 => $y,
            ])],
            'y wrong length' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => $x,
                -3 => $y . "\x00",
            ])],
            'x integer instead of bytes' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => 5,
                -3 => $y,
            ])],
            'x text string instead of bytes' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => CborValue::textString($x),
                -3 => $y,
            ])],
            'y text string instead of bytes' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => $x,
                -3 => CborValue::textString($y),
            ])],
            'ec invalid point' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => str_repeat("\x00", 32),
                -3 => str_repeat("\x00", 32),
            ])],
            'unsupported rsa algorithm on rsa key' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -35,
                -1 => $rsa[-1],
                -2 => $rsa[-2],
            ])],
            'mismatched ec algorithm on rsa key' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -7,
                -1 => $rsa[-1],
                -2 => $rsa[-2],
            ])],
            'rsa missing exponent' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => $rsa[-1],
            ])],
            'rsa extra parameter' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => $rsa[-1],
                -2 => $rsa[-2],
                4 => 'ops',
            ])],
            'rsa modulus text string' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => CborValue::textString($rsa[-1]),
                -2 => $rsa[-2],
            ])],
            'rsa exponent text string' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => $rsa[-1],
                -2 => CborValue::textString("\x01\x00\x01"),
            ])],
            'rsa modulus too small' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => "\x80" . str_repeat("\x00", 127) . "\x01",
                -2 => $rsa[-2],
            ])],
            'rsa modulus too large' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => "\x80" . str_repeat("\x00", 511) . "\x01",
                -2 => $rsa[-2],
            ])],
            'rsa modulus even' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => substr($rsa[-1], 0, -1) . "\x02",
                -2 => $rsa[-2],
            ])],
            'rsa modulus empty' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => '',
                -2 => $rsa[-2],
            ])],
            'rsa modulus zero' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => "\x00\x00",
                -2 => $rsa[-2],
            ])],
            'rsa exponent one' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => $rsa[-1],
                -2 => "\x01",
            ])],
            'rsa exponent even' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => $rsa[-1],
                -2 => "\x02",
            ])],
            'rsa exponent empty' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => $rsa[-1],
                -2 => '',
            ])],
            'rsa exponent too long' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => $rsa[-1],
                -2 => "\x01\x00\x00\x00\x01",
            ])],
            'rsa exponent above bound' => [WebAuthnTestUtils::cborMapFromArray([
                1 => 3,
                3 => -257,
                -1 => $rsa[-1],
                -2 => "\x80\x00\x00\x00",
            ])],
        ];
    }

    public function testRejectionMessageDoesNotExposeKeyMaterial(): void
    {
        $ec = WebAuthnTestUtils::coseKeyMap('ES256');
        $x = $ec[-2];
        $map = WebAuthnTestUtils::cborMapFromArray([
            1 => 2,
            3 => -7,
            -1 => 2,
            -2 => $x,
            -3 => $ec[-3],
        ]);

        try {
            $this->parser->parseMap($map);
            self::fail('Expected a WebAuthn key parsing failure.');
        } catch (WebAuthnException $exception) {
            self::assertStringNotContainsString(bin2hex($x), $exception->getMessage());
            self::assertStringNotContainsString(Base64Url::encode($x), $exception->getMessage());
        }
    }

    public function testPublicKeyRejectsUnsupportedStoredAlgorithm(): void
    {
        $this->expectException(WebAuthnException::class);
        WebAuthnPublicKey::fromStored(
            -35,
            WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
        );
    }

    public function testPublicKeyRejectsInvalidBase64Url(): void
    {
        $this->expectException(WebAuthnException::class);
        new WebAuthnPublicKey(WebAuthnAlgorithm::ES256, 'not base64url');
    }
}
