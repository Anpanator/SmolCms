<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\WebAuthn;

use InvalidArgumentException;
use SensitiveParameter;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\RegistrationResponse;
use SmolCms\Service\WebAuthn\WebAuthnException;
use SmolCms\Service\WebAuthn\WebAuthnLimits;

/**
 * Parses WebAuthn registration credential JSON accepted by the profile
 * registration endpoint. Both the browser helper's nested shape
 * ({id, rawId, type, response: {...}}) and the equivalent flat shape are
 * accepted. Unknown fields, wrong types, unsupported transports, and
 * oversized or non-canonical base64url values are rejected without echoing
 * input values.
 */
final class WebAuthnRegistrationPayload
{
    private const array NESTED_FIELDS = ['id', 'rawId', 'type', 'response'];
    private const array FLAT_FIELDS = [
        'id',
        'rawId',
        'type',
        'clientDataJSON',
        'attestationObject',
        'transports',
    ];
    private const array RESPONSE_FIELDS = ['clientDataJSON', 'attestationObject', 'transports'];

    private function __construct()
    {
    }

    /** @throws InvalidArgumentException */
    public static function parse(#[SensitiveParameter] mixed $payload): ?RegistrationResponse
    {
        if ($payload === null) {
            return null;
        }
        if (!is_array($payload) || array_is_list($payload)) {
            self::fail();
        }
        if (array_key_exists('response', $payload)) {
            return self::parseNested($payload);
        }
        return self::parseFlat($payload);
    }

    /** @param array<array-key, mixed> $payload */
    private static function parseNested(#[SensitiveParameter] array $payload): RegistrationResponse
    {
        self::assertOnlyFields($payload, self::NESTED_FIELDS);
        foreach (self::NESTED_FIELDS as $requiredField) {
            if (!array_key_exists($requiredField, $payload)) {
                self::fail();
            }
        }

        $id = self::credentialId($payload['id']);
        $rawId = self::credentialId($payload['rawId']);
        if (!hash_equals($id, $rawId)) {
            self::fail();
        }
        self::assertType($payload['type']);

        $response = $payload['response'];
        if (!is_array($response) || array_is_list($response)) {
            self::fail();
        }
        return self::parseResponseFields($response, $rawId);
    }

    /** @param array<array-key, mixed> $payload */
    private static function parseFlat(#[SensitiveParameter] array $payload): RegistrationResponse
    {
        self::assertOnlyFields($payload, self::FLAT_FIELDS);
        foreach (['rawId', 'type', 'clientDataJSON', 'attestationObject'] as $requiredField) {
            if (!array_key_exists($requiredField, $payload)) {
                self::fail();
            }
        }

        $rawId = self::credentialId($payload['rawId']);
        if (array_key_exists('id', $payload)) {
            $id = self::credentialId($payload['id']);
            if (!hash_equals($id, $rawId)) {
                self::fail();
            }
        }
        self::assertType($payload['type']);

        return new RegistrationResponse(
            credentialId: $rawId,
            clientDataJson: self::base64UrlField(
                $payload['clientDataJSON'],
                WebAuthnLimits::MAX_CLIENT_DATA_BYTES,
            ),
            attestationObject: self::base64UrlField(
                $payload['attestationObject'],
                WebAuthnLimits::MAX_ATTESTATION_OBJECT_BYTES,
            ),
            transports: self::optionalTransports($payload),
        );
    }

    /**
     * @param array<array-key, mixed> $response
     */
    private static function parseResponseFields(#[SensitiveParameter] array $response, #[SensitiveParameter] string $credentialId): RegistrationResponse
    {
        self::assertOnlyFields($response, self::RESPONSE_FIELDS);
        foreach (['clientDataJSON', 'attestationObject'] as $requiredField) {
            if (!array_key_exists($requiredField, $response)) {
                self::fail();
            }
        }

        return new RegistrationResponse(
            credentialId: $credentialId,
            clientDataJson: self::base64UrlField(
                $response['clientDataJSON'],
                WebAuthnLimits::MAX_CLIENT_DATA_BYTES,
            ),
            attestationObject: self::base64UrlField(
                $response['attestationObject'],
                WebAuthnLimits::MAX_ATTESTATION_OBJECT_BYTES,
            ),
            transports: self::optionalTransports($response),
        );
    }

    private static function credentialId(#[SensitiveParameter] mixed $value): string
    {
        return self::base64UrlField($value, WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES);
    }

    private static function base64UrlField(#[SensitiveParameter] mixed $value, int $maxBytes): string
    {
        if (!is_string($value) || $value === '') {
            self::fail();
        }
        if (strlen($value) > Base64Url::maxEncodedLength($maxBytes)) {
            self::fail();
        }
        try {
            $decoded = Base64Url::decode($value);
        } catch (WebAuthnException) {
            self::fail();
        }
        if ($decoded === '' || strlen($decoded) > $maxBytes) {
            self::fail();
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return list<string>|null
     */
    private static function optionalTransports(#[SensitiveParameter] array $payload): ?array
    {
        if (!array_key_exists('transports', $payload) || $payload['transports'] === null) {
            return null;
        }
        $transports = $payload['transports'];
        if (!is_array($transports)
            || !array_is_list($transports)
            || count($transports) > WebAuthnLimits::MAX_TRANSPORTS) {
            self::fail();
        }
        $seen = [];
        $normalized = [];
        foreach ($transports as $transport) {
            if (!is_string($transport)
                || !in_array($transport, WebAuthnLimits::ALLOWED_TRANSPORTS, true)
                || array_key_exists($transport, $seen)) {
                self::fail();
            }
            $seen[$transport] = true;
            $normalized[] = $transport;
        }
        return $normalized === [] ? null : $normalized;
    }

    /** @param array<array-key, mixed> $payload */
    private static function assertType(mixed $type): void
    {
        if ($type !== 'public-key') {
            self::fail();
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     * @param list<string> $allowedFields
     */
    private static function assertOnlyFields(#[SensitiveParameter] array $payload, array $allowedFields): void
    {
        foreach (array_keys($payload) as $field) {
            if (!is_string($field) || !in_array($field, $allowedFields, true)) {
                self::fail();
            }
        }
    }

    private static function fail(): never
    {
        throw new InvalidArgumentException('WebAuthn registration payload is invalid.');
    }
}
