<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\WebAuthn;

use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\CborDecoder;
use SmolCms\Service\WebAuthn\CoseKeyParser;
use SmolCms\Service\WebAuthn\RegistrationResponse;
use SmolCms\Service\WebAuthn\WebAuthnException;
use SmolCms\Service\WebAuthn\WebAuthnVerifier;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\WebAuthnTestUtils;
use Throwable;

class WebAuthnRedactionTest extends SimpleTestCase
{
    public function testMalformedCborTraceArgumentsAreRedacted(): void
    {
        $secret = 'TRACE_SECRET_CBOR_MATERIAL_1234567890';
        $encoded = "\x58\xFF" . $secret;

        try {
            (new CborDecoder())->decode($encoded);
            self::fail('Expected malformed CBOR to be rejected.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(WebAuthnException::class, $exception);
            $this->assertTraceRedacted($exception, $secret);
        }
    }

    public function testCoseKeyParserTraceArgumentsAreRedacted(): void
    {
        $secret = 'TRACE_SECRET_COSE_KEY_MATERIAL_1234567890';
        $encoded = WebAuthnTestUtils::encodeCborMap([
            [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborInt(2)],
            [WebAuthnTestUtils::encodeCborInt(3), WebAuthnTestUtils::encodeCborInt(-7)],
            [WebAuthnTestUtils::encodeCborInt(-1), WebAuthnTestUtils::encodeCborInt(1)],
            [WebAuthnTestUtils::encodeCborInt(-2), WebAuthnTestUtils::encodeCborText($secret)],
            [
                WebAuthnTestUtils::encodeCborInt(-3),
                WebAuthnTestUtils::encodeCborBytes(str_repeat("\x00", 32)),
            ],
        ]);

        try {
            (new CoseKeyParser())->parse($encoded);
            self::fail('Expected malformed COSE key to be rejected.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(WebAuthnException::class, $exception);
            $this->assertTraceRedacted($exception, $secret);
        }
    }

    public function testExpectedChallengeTraceArgumentsAreRedacted(): void
    {
        $secret = 'TRACE_SECRET_EXPECTED_CHALLENGE_MATERIAL';
        $verifier = new WebAuthnVerifier();

        try {
            $verifier->verifyRegistration(
                $secret . '!',
                WebAuthnTestUtils::ORIGIN,
                WebAuthnTestUtils::RP_ID,
                new RegistrationResponse('', '', ''),
            );
            self::fail('Expected invalid expected challenge to be rejected.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(WebAuthnException::class, $exception);
            $this->assertTraceRedacted($exception, $secret);
        }
    }

    public function testRegistrationResponseTraceArgumentsAreRedacted(): void
    {
        $secret = 'TRACE_SECRET_CLIENT_DATA_MATERIAL';
        $challenge = Base64Url::encode(str_repeat("\x22", 32));
        $response = new RegistrationResponse(
            Base64Url::encode('credential'),
            $secret . '!',
            Base64Url::encode('attestation'),
        );

        try {
            (new WebAuthnVerifier())->verifyRegistration(
                $challenge,
                WebAuthnTestUtils::ORIGIN,
                WebAuthnTestUtils::RP_ID,
                $response,
            );
            self::fail('Expected malformed client data field to be rejected.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(WebAuthnException::class, $exception);
            $this->assertTraceRedacted($exception, $secret);
        }
    }

    private function assertTraceRedacted(Throwable $exception, string $secret): void
    {
        self::assertStringNotContainsString($secret, $exception->getMessage());
        self::assertStringNotContainsString($secret, $exception->getTraceAsString());

        $seenObjects = [];
        $this->assertValueDoesNotContainSecret($exception->getTrace(), $secret, $seenObjects);
    }

    /**
     * @param array<int, true> $seenObjects
     */
    private function assertValueDoesNotContainSecret(
        mixed $value,
        string $secret,
        array &$seenObjects,
    ): void {
        if (is_string($value)) {
            self::assertStringNotContainsString($secret, $value);
            return;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    self::assertStringNotContainsString($secret, $key);
                }
                $this->assertValueDoesNotContainSecret($item, $secret, $seenObjects);
            }
            return;
        }
        if (!is_object($value) || $value instanceof \SensitiveParameterValue) {
            return;
        }
        if (!str_starts_with($value::class, 'SmolCms\\Service\\WebAuthn\\')) {
            return;
        }
        $objectId = spl_object_id($value);
        if (array_key_exists($objectId, $seenObjects)) {
            return;
        }
        $seenObjects[$objectId] = true;
        foreach ((new \ReflectionObject($value))->getProperties() as $property) {
            if ($property->isInitialized($value)) {
                $this->assertValueDoesNotContainSecret(
                    $property->getValue($value),
                    $secret,
                    $seenObjects,
                );
            }
        }
    }
}
