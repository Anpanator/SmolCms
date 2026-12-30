<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;

/**
 * Parses authenticator data: RP ID hash, flags, sign count, optional attested
 * credential data with a COSE public key, and optional bounded extension data.
 */
final readonly class AuthenticatorDataParser
{
    private const int MIN_LENGTH = 37;
    private const int FLAG_RESERVED_MASK = 0x30;
    private const int FLAG_ATTESTED_CREDENTIAL_DATA = 0x40;
    private const int FLAG_EXTENSIONS = 0x80;

    public function __construct(
        private CborDecoder $cborDecoder = new CborDecoder(),
        private CoseKeyParser $coseKeyParser = new CoseKeyParser(),
    ) {
    }

    public function parse(#[SensitiveParameter] string $authenticatorData): AuthenticatorData
    {
        $length = strlen($authenticatorData);
        if ($length < self::MIN_LENGTH) {
            throw new WebAuthnException('Authenticator data is truncated.');
        }
        if ($length > WebAuthnLimits::MAX_AUTHENTICATOR_DATA_BYTES) {
            throw new WebAuthnException('Authenticator data exceeds the maximum size.');
        }

        $rpIdHash = substr($authenticatorData, 0, 32);
        $flags = ord($authenticatorData[32]);
        if (($flags & self::FLAG_RESERVED_MASK) !== 0) {
            throw new WebAuthnException('Authenticator data contains reserved flags.');
        }
        $signCount = self::readUint32($authenticatorData, 33);
        $offset = self::MIN_LENGTH;
        $attestedCredentialData = null;

        if (($flags & self::FLAG_ATTESTED_CREDENTIAL_DATA) !== 0) {
            if ($length - $offset < 18) {
                throw new WebAuthnException('Attested credential data is truncated.');
            }
            $aaguid = substr($authenticatorData, $offset, 16);
            $offset += 16;
            $credentialIdLength = self::readUint16($authenticatorData, $offset);
            $offset += 2;
            if ($credentialIdLength < 1
                || $credentialIdLength > WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES) {
                throw new WebAuthnException('Invalid credential ID length.');
            }
            if ($credentialIdLength > $length - $offset) {
                throw new WebAuthnException('Credential ID is truncated.');
            }
            $credentialId = substr($authenticatorData, $offset, $credentialIdLength);
            $offset += $credentialIdLength;
            if ($offset >= $length) {
                throw new WebAuthnException('Credential public key is missing.');
            }

            $coseKeyMap = $this->cborDecoder->decodeMapPrefix($authenticatorData, $offset);
            $publicKey = $this->coseKeyParser->parseMap($coseKeyMap);
            $attestedCredentialData = new AttestedCredentialData(
                $aaguid,
                $credentialId,
                $publicKey,
            );
        }

        if (($flags & self::FLAG_EXTENSIONS) !== 0) {
            if ($offset >= $length) {
                throw new WebAuthnException('Authenticator extension data is missing.');
            }
            $extensions = $authenticatorData
                |> substr(?, $offset)
                |> $this->cborDecoder->decodeMap(...);
            foreach ($extensions->mapEntries() as $entry) {
                if (!$entry->key->isTextString()) {
                    throw new WebAuthnException('Authenticator extension keys must be text strings.');
                }
            }
            $offset = $length;
        }

        if ($offset !== $length) {
            throw new WebAuthnException('Trailing data after authenticator data.');
        }
        return new AuthenticatorData($rpIdHash, $flags, $signCount, $attestedCredentialData);
    }

    private static function readUint16(#[SensitiveParameter] string $data, int $offset): int
    {
        return (ord($data[$offset]) << 8) | ord($data[$offset + 1]);
    }

    private static function readUint32(#[SensitiveParameter] string $data, int $offset): int
    {
        return (ord($data[$offset]) << 24)
            | (ord($data[$offset + 1]) << 16)
            | (ord($data[$offset + 2]) << 8)
            | ord($data[$offset + 3]);
    }
}
