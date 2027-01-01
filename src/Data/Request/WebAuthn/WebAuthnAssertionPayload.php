<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\WebAuthn;

use InvalidArgumentException;
use SensitiveParameter;
use SmolCms\Service\WebAuthn\AssertionResponse;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\WebAuthnException;
use SmolCms\Service\WebAuthn\WebAuthnLimits;

/**
 * Parses WebAuthn assertion JSON accepted by assertion endpoints. Both the
 * browser helper's nested shape ({id, rawId, type, response: {...}}) and the
 * equivalent flat shape are accepted. Unknown fields, wrong types, and
 * oversized or non-canonical base64url values are rejected without echoing
 * input values.
 */
final class WebAuthnAssertionPayload
{
    private const array NESTED_FIELDS = ['id', 'rawId', 'type', 'response'];
    private const array FLAT_FIELDS = [
        'id',
        'rawId',
        'type',
        'clientDataJSON',
        'authenticatorData',
        'signature',
        'userHandle',
    ];
    private const array RESPONSE_FIELDS = [
        'clientDataJSON',
        'authenticatorData',
        'signature',
        'userHandle',
    ];

    private function __construct()
    {
    }

    /** @throws InvalidArgumentException */
    public static function parse(#[SensitiveParameter] mixed $payload): ?AssertionResponse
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
    private static function parseNested(#[SensitiveParameter] array $payload): AssertionResponse
    {
        self::assertOnlyFields($payload, self::NESTED_FIELDS);
        foreach (['id', 'rawId', 'type', 'response'] as $requiredField) {
            if (!array_key_exists($requiredField, $payload)) {
                self::fail();
            }
        }

        $id = self::base64UrlField(
            $payload['id'],
            WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES,
            allowEmpty: false,
        );
        $rawId = self::base64UrlField(
            $payload['rawId'],
            WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES,
            allowEmpty: false,
        );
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
    private static function parseFlat(#[SensitiveParameter] array $payload): AssertionResponse
    {
        self::assertOnlyFields($payload, self::FLAT_FIELDS);
        foreach (['rawId', 'type', 'clientDataJSON', 'authenticatorData', 'signature'] as $requiredField) {
            if (!array_key_exists($requiredField, $payload)) {
                self::fail();
            }
        }

        $rawId = self::base64UrlField(
            $payload['rawId'],
            WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES,
            allowEmpty: false,
        );
        if (array_key_exists('id', $payload)) {
            $id = self::base64UrlField(
                $payload['id'],
                WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES,
                allowEmpty: false,
            );
            if (!hash_equals($id, $rawId)) {
                self::fail();
            }
        }
        self::assertType($payload['type']);
        self::optionalUserHandle($payload);

        return self::assertionResponse(
            $rawId,
            $payload['clientDataJSON'],
            $payload['authenticatorData'],
            $payload['signature'],
        );
    }

    /**
     * @param array<array-key, mixed> $response
     */
    private static function parseResponseFields(#[SensitiveParameter] array $response, #[SensitiveParameter] string $credentialId): AssertionResponse
    {
        self::assertOnlyFields($response, self::RESPONSE_FIELDS);
        foreach (['clientDataJSON', 'authenticatorData', 'signature'] as $requiredField) {
            if (!array_key_exists($requiredField, $response)) {
                self::fail();
            }
        }
        self::optionalUserHandle($response);

        return self::assertionResponse(
            $credentialId,
            $response['clientDataJSON'],
            $response['authenticatorData'],
            $response['signature'],
        );
    }

    private static function assertionResponse(
        #[SensitiveParameter] string $credentialId,
        #[SensitiveParameter] mixed $clientDataJson,
        #[SensitiveParameter] mixed $authenticatorData,
        #[SensitiveParameter] mixed $signature,
    ): AssertionResponse {
        return new AssertionResponse(
            credentialId: $credentialId,
            clientDataJson: self::base64UrlField(
                $clientDataJson,
                WebAuthnLimits::MAX_CLIENT_DATA_BYTES,
                allowEmpty: false,
            ),
            authenticatorData: self::base64UrlField(
                $authenticatorData,
                WebAuthnLimits::MAX_AUTHENTICATOR_DATA_BYTES,
                allowEmpty: false,
            ),
            signature: self::base64UrlField(
                $signature,
                WebAuthnLimits::MAX_SIGNATURE_BYTES,
                allowEmpty: false,
            ),
        );
    }

    /** @param array<array-key, mixed> $payload */
    private static function optionalUserHandle(#[SensitiveParameter] array $payload): void
    {
        if (!array_key_exists('userHandle', $payload) || $payload['userHandle'] === null) {
            return;
        }
        self::base64UrlField(
            $payload['userHandle'],
            WebAuthnLimits::MAX_USER_HANDLE_BYTES,
            allowEmpty: true,
        );
    }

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

    private static function base64UrlField(#[SensitiveParameter] mixed $value, int $maxBytes, bool $allowEmpty): string
    {
        if (!is_string($value)) {
            self::fail();
        }
        if ($value === '') {
            if ($allowEmpty) {
                return '';
            }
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
        if (strlen($decoded) > $maxBytes || (!$allowEmpty && $decoded === '')) {
            self::fail();
        }
        return $value;
    }

    private static function fail(): never
    {
        throw new InvalidArgumentException('WebAuthn assertion payload is invalid.');
    }
}
