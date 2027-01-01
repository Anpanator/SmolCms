<?php

declare(strict_types=1);

namespace SmolCms\Service\WebAuthn;

use SensitiveParameter;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Exception\WebAuthnAssertionUpdateException;
use SmolCms\Service\Core\AllowedHosts;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
use SmolCms\Service\WebAuthn\Exception\WebAuthnCeremonyException;
use SmolCms\Service\WebAuthn\Exception\WebAuthnDuplicateCredentialException;
use SmolCms\Service\WebAuthn\Exception\WebAuthnValidationException;

/**
 * WebAuthn ceremony state, options, verification outcomes, and credential
 * management. Relying-party context is derived only from the request URL;
 * challenges live in the server-side session and every attempt consumes them.
 */
readonly class WebAuthnCeremonyService
{
    public const string RELYING_PARTY_NAME = 'SmolCms';

    public function __construct(
        private SessionService $sessionService,
        private WebAuthnCredentialEntityService $credentialEntityService,
        private AuditLogService $auditLogService,
        private AllowedHosts $allowedHosts,
        private Clock $clock,
        private WebAuthnVerifier $verifier = new WebAuthnVerifier(),
    ) {
    }

    /**
     * Derives the relying party ID (host without port) and exact expected
     * origin from a request URL whose Host is allowed and whose scheme is HTTPS
     * (HTTP is accepted only for localhost development).
     */
    public function deriveRelyingParty(Url $url): WebAuthnRelyingParty
    {
        $scheme = strtolower($url->protocol);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new WebAuthnValidationException('Unsupported WebAuthn request scheme.');
        }
        if ($url->host === '') {
            throw new WebAuthnValidationException('Invalid WebAuthn relying party host.');
        }
        if ($url->port !== null && ($url->port < 1 || $url->port > 65535)) {
            throw new WebAuthnValidationException('Invalid WebAuthn relying party port.');
        }
        $isHttps = $scheme === 'https';
        $hostValue = $url->port === null ? $url->host : $url->host . ':' . $url->port;
        $parsedHost = AllowedHosts::parseHostValue($hostValue, $isHttps);
        if ($parsedHost === null || !$this->allowedHosts->allows($parsedHost)) {
            throw new WebAuthnValidationException('Host is not allowed for WebAuthn.');
        }
        if (!$isHttps && $parsedHost['host'] !== 'localhost') {
            throw new WebAuthnValidationException('WebAuthn requires HTTPS except on localhost.');
        }

        $rpId = $parsedHost['host'];
        $defaultPort = $isHttps ? 443 : 80;
        $authority = $rpId . ($parsedHost['port'] !== $defaultPort ? ':' . $parsedHost['port'] : '');
        $origin = $scheme . '://' . $authority;
        if (strlen($rpId) > WebAuthnLimits::MAX_RP_ID_BYTES
            || strlen($origin) > WebAuthnLimits::MAX_ORIGIN_BYTES) {
            throw new WebAuthnValidationException('WebAuthn relying party context exceeds the maximum size.');
        }
        return new WebAuthnRelyingParty($rpId, $origin);
    }

    /**
     * @return array<string, mixed>
     */
    public function createRegistrationOptions(Url $url, UserEntity $user): array
    {
        $relyingParty = $this->deriveRelyingParty($url);
        $userId = self::requireUserId($user);
        $challenge = $this->sessionService->beginWebAuthnRegistration($userId);
        $existingCredentials = $this->credentialEntityService->findByUserId($userId);

        return [
            'challenge' => $challenge,
            'rp' => [
                'name' => self::RELYING_PARTY_NAME,
                'id' => $relyingParty->rpId,
            ],
            'user' => [
                'id' => self::userHandle($userId),
                'name' => $user->getLoginName(),
                'displayName' => $user->getDisplayName(),
            ],
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => WebAuthnCredentialEntity::ALGORITHM_ES256],
                ['type' => 'public-key', 'alg' => WebAuthnCredentialEntity::ALGORITHM_RS256],
            ],
            'timeout' => WebAuthnLimits::CEREMONY_TIMEOUT_MS,
            'attestation' => 'none',
            'authenticatorSelection' => [
                'residentKey' => 'discouraged',
                'requireResidentKey' => false,
                'userVerification' => 'preferred',
            ],
            'excludeCredentials' => $existingCredentials
                |> array_map($this->credentialDescriptor(...), ?),
        ];
    }

    /**
     * Completes registration against the session challenge and inserts the
     * credential and its audit entry in one transaction.
     *
     * @return array{id: string, name: string, createdAt: string, lastUsedAt: null, transports: ?list<string>}
     */
    public function completeRegistration(
        Url $url,
        int $userId,
        string $name,
        #[SensitiveParameter] RegistrationResponse $response,
    ): array {
        $normalizedName = self::normalizeCredentialName($name);
        if ($userId < 1) {
            throw new WebAuthnValidationException('User ID must be a positive integer.');
        }
        $relyingParty = $this->deriveRelyingParty($url);
        $challenge = $this->sessionService->consumeWebAuthnRegistrationChallenge($userId);
        if ($challenge === null) {
            throw new WebAuthnCeremonyException('WebAuthn registration challenge is missing or expired.');
        }
        try {
            $result = $this->verifier->verifyRegistration(
                $challenge,
                $relyingParty->origin,
                $relyingParty->rpId,
                $response,
            );
        } catch (WebAuthnException $exception) {
            throw new WebAuthnCeremonyException($exception->getMessage(), $exception);
        }

        $credentialId = $result->credentialId;
        $credential = new WebAuthnCredentialEntity(
            id: null,
            userId: $userId,
            credentialId: $credentialId,
            credentialIdHash: hash('sha256', $credentialId),
            publicKey: $result->publicKey->spkiBase64Url,
            algorithm: $result->publicKey->algorithm->value,
            signCount: $result->signCount,
            name: $normalizedName,
            transports: self::encodeTransports($result->transports),
            createdAt: $this->clock->now(),
            lastUsedAt: null,
        );

        return $this->credentialEntityService->runInTransaction(function () use (
            $credential,
            $userId,
            $normalizedName,
        ): array {
            if (!$this->credentialEntityService->saveAsNewIfUnique($credential)) {
                throw new WebAuthnDuplicateCredentialException();
            }
            $this->auditLogService->record(
                $userId,
                AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED,
                sprintf(
                    'credential_id=%s;name=%s',
                    $credential->getCredentialId(),
                    $normalizedName,
                ),
            );
            return self::serializeCredential($credential);
        });
    }

    /**
     * Starts a pending second-factor login and returns assertion options.
     *
     * @return array<string, mixed>
     */
    public function beginLogin(Url $url, UserEntity $user, ?string $clientAddress = null): array
    {
        $relyingParty = $this->deriveRelyingParty($url);
        $userId = self::requireUserId($user);
        $challenge = $this->sessionService->beginWebAuthnLogin(
            $userId,
            $user->getLoginName(),
            $clientAddress,
        );
        $credentials = $this->credentialEntityService->findByUserId($userId);
        return $this->assertionOptions($relyingParty, $challenge, $credentials);
    }

    /**
     * Replaces the pending login challenge with fresh assertion options.
     *
     * @return array<string, mixed>|null
     */
    public function refreshLoginOptions(Url $url): ?array
    {
        $relyingParty = $this->deriveRelyingParty($url);
        $pending = $this->sessionService->getPendingWebAuthnLogin();
        if ($pending === null) {
            return null;
        }
        $challenge = $this->sessionService->refreshWebAuthnLoginChallenge();
        if ($challenge === null) {
            return null;
        }
        $credentials = $this->credentialEntityService->findByUserId($pending->userId);
        return $this->assertionOptions($relyingParty, $challenge, $credentials);
    }

    /**
     * Creates re-authentication assertion options for a user with credentials,
     * or returns null without storing a challenge when the user has no keys.
     *
     * @return array<string, mixed>|null
     */
    public function createReauthOptions(Url $url, UserEntity $user): ?array
    {
        $relyingParty = $this->deriveRelyingParty($url);
        $userId = self::requireUserId($user);
        $credentials = $this->credentialEntityService->findByUserId($userId);
        if ($credentials === []) {
            $this->sessionService->clearWebAuthnReauthChallenge();
            return null;
        }
        $challenge = $this->sessionService->beginWebAuthnReauth($userId);
        return $this->assertionOptions($relyingParty, $challenge, $credentials);
    }

    /** Verifies a login assertion, updates the counter, and returns the result. */
    public function verifyLoginAssertion(
        Url $url,
        int $userId,
        #[SensitiveParameter] AssertionResponse $response,
        #[SensitiveParameter] ?string $claimedChallenge = null,
    ): WebAuthnAssertionVerification {
        if ($claimedChallenge === null && $this->credentialEntityService->isInTransaction()) {
            throw new WebAuthnCeremonyException('WebAuthn login challenge must be claimed before verification.');
        }
        $relyingParty = $this->deriveRelyingParty($url);
        $challenge = $claimedChallenge ?? $this->sessionService->consumeWebAuthnLoginChallenge($userId);
        if ($challenge === null) {
            throw new WebAuthnCeremonyException('WebAuthn login challenge is missing or expired.');
        }
        return $this->verifyAssertionForUser($relyingParty, $userId, $challenge, $response);
    }

    /** Verifies a re-authentication assertion, updates the counter, and returns the result. */
    public function verifyReauthAssertion(
        Url $url,
        int $userId,
        #[SensitiveParameter] AssertionResponse $response,
        #[SensitiveParameter] ?string $claimedChallenge = null,
    ): WebAuthnAssertionVerification {
        if ($claimedChallenge === null && $this->credentialEntityService->isInTransaction()) {
            throw new WebAuthnCeremonyException('WebAuthn re-authentication challenge must be claimed before verification.');
        }
        $relyingParty = $this->deriveRelyingParty($url);
        $challenge = $claimedChallenge ?? $this->sessionService->consumeWebAuthnReauthChallenge($userId);
        if ($challenge === null) {
            throw new WebAuthnCeremonyException('WebAuthn re-authentication challenge is missing or expired.');
        }
        return $this->verifyAssertionForUser($relyingParty, $userId, $challenge, $response);
    }

    /**
     * @return list<array{id: string, name: string, createdAt: string, lastUsedAt: ?string, transports: ?list<string>}>
     */
    public function listCredentials(int $userId): array
    {
        return $this->credentialEntityService->findByUserId($userId)
            |> array_map(self::serializeCredential(...), ?);
    }

    public function hasCredentials(int $userId): bool
    {
        return $this->credentialEntityService->hasByUserId($userId);
    }

    /**
     * Removes one owner-scoped credential and records its audit entry in the
     * same transaction. Missing, malformed, or foreign IDs return false.
     */
    public function removeCredential(int $userId, #[SensitiveParameter] string $credentialId): bool
    {
        if ($userId < 1
            || $credentialId === ''
            || strlen($credentialId) > Base64Url::maxEncodedLength(WebAuthnLimits::MAX_CREDENTIAL_ID_BYTES)) {
            return false;
        }
        return $this->credentialEntityService->runInTransaction(function () use (
            $userId,
            $credentialId,
        ): bool {
            $credential = $this->credentialEntityService->findOneByCredentialIdHash(
                hash('sha256', $credentialId),
            );
            if ($credential === null || $credential->getUserId() !== $userId) {
                return false;
            }
            $id = $credential->getId();
            if ($id === null || !$this->credentialEntityService->deleteByIdAndUserId($id, $userId)) {
                return false;
            }
            $this->auditLogService->record(
                $userId,
                AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED,
                sprintf(
                    'credential_id=%s;name=%s',
                    $credential->getCredentialId(),
                    $credential->getName(),
                ),
            );
            return true;
        });
    }

    /**
     * Removes all credentials for a target user and records the reset audit
     * entry for the acting administrator in the same transaction.
     */
    public function resetCredentialsForUser(int $actorId, int $userId): int
    {
        if ($actorId < 1 || $userId < 1) {
            throw new WebAuthnValidationException('User IDs must be positive integers.');
        }
        return $this->credentialEntityService->runInTransaction(function () use (
            $actorId,
            $userId,
        ): int {
            $deleted = $this->credentialEntityService->deleteAllByUserId($userId);
            $this->auditLogService->record(
                $actorId,
                AuditActionType::WEBAUTHN_CREDENTIAL_RESET,
                sprintf('target_user_id=%d;removed=%d', $userId, $deleted),
            );
            return $deleted;
        });
    }

    private function verifyAssertionForUser(
        WebAuthnRelyingParty $relyingParty,
        int $userId,
        #[SensitiveParameter] string $challenge,
        #[SensitiveParameter] AssertionResponse $response,
    ): WebAuthnAssertionVerification {
        if ($userId < 1) {
            throw new WebAuthnCeremonyException('WebAuthn credential is not registered for this user.');
        }
        $credential = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $response->credentialId),
        );
        if ($credential === null || $credential->getUserId() !== $userId) {
            throw new WebAuthnCeremonyException('WebAuthn credential is not registered for this user.');
        }
        try {
            $storedCredential = new StoredWebAuthnCredential(
                credentialId: $credential->getCredentialId(),
                publicKey: WebAuthnPublicKey::fromStored(
                    $credential->getAlgorithm(),
                    $credential->getPublicKey(),
                ),
                signCount: $credential->getSignCount(),
            );
            $result = $this->verifier->verifyAssertion(
                $challenge,
                $relyingParty->origin,
                $relyingParty->rpId,
                $response,
                $storedCredential,
            );
        } catch (WebAuthnException $exception) {
            throw new WebAuthnCeremonyException($exception->getMessage(), $exception);
        }

        $credentialId = $credential->getId()
            ?? throw new InvalidStateException('Stored WebAuthn credential has no ID.');
        $assertionHash = self::assertionHash($response);

        return $this->credentialEntityService->runInTransaction(function () use (
            $credential,
            $credentialId,
            $userId,
            $result,
            $assertionHash,
        ): WebAuthnAssertionVerification {
            $lastUsedAt = $this->clock->now();
            try {
                $updated = $this->credentialEntityService->updateSignCount(
                    $credentialId,
                    $userId,
                    $credential->getSignCount(),
                    $result->newSignCount,
                    $lastUsedAt,
                    $assertionHash,
                );
            } catch (WebAuthnAssertionUpdateException) {
                $updated = false;
            }
            if (!$updated) {
                throw new WebAuthnCeremonyException('WebAuthn assertion replay or counter change detected.');
            }
            $credential->setSignCount($result->newSignCount);
            $credential->setLastUsedAt($lastUsedAt);

            return new WebAuthnAssertionVerification(
                credential: $credential,
                newSignCount: $result->newSignCount,
                userVerified: $result->userVerified,
                lastUsedAt: $lastUsedAt,
            );
        });
    }

    private static function assertionHash(#[SensitiveParameter] AssertionResponse $response): string
    {
        return hash('sha256', implode("\0", [
            $response->credentialId,
            $response->clientDataJson,
            $response->authenticatorData,
            $response->signature,
        ]));
    }

    /**
     * @param list<WebAuthnCredentialEntity> $credentials
     * @return array<string, mixed>
     */
    private function assertionOptions(
        WebAuthnRelyingParty $relyingParty,
        #[SensitiveParameter] string $challenge,
        array $credentials,
    ): array {
        return [
            'challenge' => $challenge,
            'rpId' => $relyingParty->rpId,
            'timeout' => WebAuthnLimits::CEREMONY_TIMEOUT_MS,
            'allowCredentials' => $credentials
                |> array_map($this->credentialDescriptor(...), ?),
            'userVerification' => 'preferred',
        ];
    }

    /**
     * @return array{id: string, type: string, transports?: list<string>}
     */
    private function credentialDescriptor(WebAuthnCredentialEntity $credential): array
    {
        $descriptor = [
            'id' => $credential->getCredentialId(),
            'type' => 'public-key',
        ];
        $transports = self::decodeTransports($credential->getTransports());
        if ($transports !== null) {
            $descriptor['transports'] = $transports;
        }
        return $descriptor;
    }

    /**
     * @return array{id: string, name: string, createdAt: string, lastUsedAt: ?string, transports: ?list<string>}
     */
    private static function serializeCredential(WebAuthnCredentialEntity $credential): array
    {
        return [
            'id' => $credential->getCredentialId(),
            'name' => $credential->getName(),
            'createdAt' => $credential->getCreatedAt()->format(DateTimeFormat::SQL),
            'lastUsedAt' => $credential->getLastUsedAt()?->format(DateTimeFormat::SQL),
            'transports' => self::decodeTransports($credential->getTransports()),
        ];
    }

    /** @return list<string>|null */
    private static function decodeTransports(?string $stored): ?array
    {
        if ($stored === null) {
            return null;
        }
        $transports = $stored
            |> explode(',', ?)
            |> array_map(trim(...), ?)
            |> array_filter(?, static fn(string $transport): bool => $transport !== '')
            |> array_values(...);
        return $transports === [] ? null : $transports;
    }

    /** @param list<string>|null $transports */
    private static function encodeTransports(?array $transports): ?string
    {
        if ($transports === null || $transports === []) {
            return null;
        }
        return implode(',', $transports);
    }

    private static function normalizeCredentialName(string $name): string
    {
        if (!mb_check_encoding($name, 'UTF-8')) {
            throw new WebAuthnValidationException('WebAuthn credential name must be valid UTF-8.');
        }
        $normalized = mb_trim($name);
        if ($normalized === ''
            || mb_strlen($normalized, 'UTF-8') > WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH) {
            throw new WebAuthnValidationException(sprintf(
                'WebAuthn credential name must contain between 1 and %d characters.',
                WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH,
            ));
        }
        return $normalized;
    }

    private static function requireUserId(UserEntity $user): int
    {
        $userId = $user->getId();
        if ($userId === null || $userId < 1) {
            throw new WebAuthnValidationException('User must be persisted before a WebAuthn ceremony.');
        }
        return $userId;
    }

    private static function userHandle(int $userId): string
    {
        return Base64Url::encode(
            hash('sha256', 'smolcms-webauthn-user:' . $userId, true),
        );
    }
}
