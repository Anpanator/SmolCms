<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\WebAuthn;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Service\WebAuthn\Base64Url;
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
            $this->parser->fromMap(WebAuthnTestUtils::coseKeyMap('ES256'))->spkiBase64Url,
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
            $this->parser->fromMap(WebAuthnTestUtils::coseKeyMap('RS256'))->spkiBase64Url,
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

    public function testRejectsDuplicateCoseLabels(): void
    {
        $encoded = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborInt(1)],
            [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborInt(2)],
        ]);

        $this->expectException(WebAuthnException::class);
        $this->parser->parse($encoded);
    }

    #[DataProvider('invalidMapProvider')]
    public function testRejectsUnsupportedOrMalformedKeyMaps(array $map): void
    {
        $this->expectException(WebAuthnException::class);
        $this->parser->fromMap($map);
    }

    /**
     * @return array<string, array{0: array<array-key, mixed>}>
     */
    public static function invalidMapProvider(): array
    {
        $ec = WebAuthnTestUtils::coseKeyMap('ES256');
        $rsa = WebAuthnTestUtils::coseKeyMap('RS256');
        $x = $ec[-2];
        $y = $ec[-3];

        return [
            'unsupported key type' => [[1 => 1, 3 => -7]],
            'missing key type' => [[3 => -7, -1 => 1, -2 => $x, -3 => $y]],
            'string key type' => [[1 => '2', 3 => -7, -1 => 1, -2 => $x, -3 => $y]],
            'unsupported ec algorithm' => [[1 => 2, 3 => -35, -1 => 1, -2 => $x, -3 => $y]],
            'mismatched rsa algorithm on ec key' => [[1 => 2, 3 => -257, -1 => 1, -2 => $x, -3 => $y]],
            'unsupported curve' => [[1 => 2, 3 => -7, -1 => 2, -2 => $x, -3 => $y]],
            'missing x and y' => [[1 => 2, 3 => -7, -1 => 1]],
            'missing y' => [[1 => 2, 3 => -7, -1 => 1, -2 => $x]],
            'extra parameter' => [[1 => 2, 3 => -7, -1 => 1, -2 => $x, -3 => $y, 2 => 'kid']],
            'string label' => [['kty' => 2, 3 => -7, -1 => 1, -2 => $x, -3 => $y]],
            'x wrong length' => [[1 => 2, 3 => -7, -1 => 1, -2 => substr($x, 1), -3 => $y]],
            'y wrong length' => [[1 => 2, 3 => -7, -1 => 1, -2 => $x, -3 => $y . "\x00"]],
            'x not bytes' => [[1 => 2, 3 => -7, -1 => 1, -2 => 5, -3 => $y]],
            'ec invalid point' => [[
                1 => 2,
                3 => -7,
                -1 => 1,
                -2 => str_repeat("\x00", 32),
                -3 => str_repeat("\x00", 32),
            ]],
            'unsupported rsa algorithm on rsa key' => [[1 => 3, 3 => -35, -1 => $rsa[-1], -2 => $rsa[-2]]],
            'mismatched ec algorithm on rsa key' => [[1 => 3, 3 => -7, -1 => $rsa[-1], -2 => $rsa[-2]]],
            'rsa missing exponent' => [[1 => 3, 3 => -257, -1 => $rsa[-1]]],
            'rsa extra parameter' => [[1 => 3, 3 => -257, -1 => $rsa[-1], -2 => $rsa[-2], 4 => 'ops']],
            'rsa modulus too small' => [[
                1 => 3,
                3 => -257,
                -1 => "\x80" . str_repeat("\x00", 127) . "\x01",
                -2 => $rsa[-2],
            ]],
            'rsa modulus too large' => [[
                1 => 3,
                3 => -257,
                -1 => "\x80" . str_repeat("\x00", 511) . "\x01",
                -2 => $rsa[-2],
            ]],
            'rsa modulus even' => [[
                1 => 3,
                3 => -257,
                -1 => substr($rsa[-1], 0, -1) . "\x02",
                -2 => $rsa[-2],
            ]],
            'rsa modulus empty' => [[1 => 3, 3 => -257, -1 => '', -2 => $rsa[-2]]],
            'rsa modulus zero' => [[1 => 3, 3 => -257, -1 => "\x00\x00", -2 => $rsa[-2]]],
            'rsa exponent one' => [[1 => 3, 3 => -257, -1 => $rsa[-1], -2 => "\x01"]],
            'rsa exponent even' => [[1 => 3, 3 => -257, -1 => $rsa[-1], -2 => "\x02"]],
            'rsa exponent empty' => [[1 => 3, 3 => -257, -1 => $rsa[-1], -2 => '']],
            'rsa exponent too long' => [[1 => 3, 3 => -257, -1 => $rsa[-1], -2 => "\x01\x00\x00\x00\x01"]],
            'rsa exponent above bound' => [[1 => 3, 3 => -257, -1 => $rsa[-1], -2 => "\x80\x00\x00\x00"]],
        ];
    }

    public function testRejectionMessageDoesNotExposeKeyMaterial(): void
    {
        $ec = WebAuthnTestUtils::coseKeyMap('ES256');
        $x = $ec[-2];
        $ec[-2] = str_repeat("\x00", 32);
        $ec[-3] = str_repeat("\x00", 32);

        try {
            $this->parser->fromMap($ec);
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
