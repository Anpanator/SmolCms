<?php

declare(strict_types=1);

namespace SmolCms\TestUtils;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\WebAuthn\RegistrationResponse;
use SmolCms\TestUtils\Attributes\Autowire;

/**
 * Shared WebAuthn, re-authentication, and session test helpers: fixture users
 * and credentials, signed-in sessions, browser payloads, response decoding,
 * and audit filtering. Tests that call dispatch() must define the using
 * class's PORT and CLIENT_ADDRESS constants.
 */
trait WebAuthnTestTrait
{
    use UserFixtureTrait;
    use WebAuthnCredentialFixtureTrait;

    #[Autowire]
    private SessionService $webAuthnTestSessionService;

    #[Autowire]
    private AuditLogQueryService $webAuthnTestAuditLogQueryService;

    #[Autowire]
    private RequestInput $webAuthnTestRequestInput;

    /**
     * Creates a fixture user with a random login-name suffix. A null password
     * keeps the user fixture's default unhashed placeholder; a string password
     * is hashed through the test password service.
     */
    protected function createWebAuthnTestUser(
        string  $loginPrefix,
        string  $displayPrefix,
        string  $suffix,
        ?string $password = null,
    ): UserEntity
    {
        return $this->createUserFixture(
            $loginPrefix . '-' . $suffix . '-' . bin2hex(random_bytes(4)),
            $displayPrefix . ' ' . $suffix,
            password: $password === null
                ? 'hashed-password'
                : $this->hashTestPassword($password),
        );
    }

    protected function signIn(UserEntity $user): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->webAuthnTestSessionService->startSession();
        }
        $this->webAuthnTestSessionService->setAuthenticatedUserData(new SessionUserData(
            IdTestUtils::requireId($user->getId()),
            $user->getDisplayName(),
            $user->getAccessLevel(),
        ));
    }

    protected function signInFresh(UserEntity $user): void
    {
        $this->resetSession();
        $this->webAuthnTestSessionService->startSessionForLogin();
        $this->webAuthnTestSessionService->setAuthenticatedUserData(new SessionUserData(
            IdTestUtils::requireId($user->getId()),
            $user->getDisplayName(),
            $user->getAccessLevel(),
        ));
    }

    protected function resetSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $this->webAuthnTestRequestInput->setCookies([]);
        $_SESSION = [];
    }

    /**
     * @param array<string, mixed>|null $postParams
     * @param array<string, string> $headers
     */
    protected function dispatch(
        HttpMethod $method,
        string $path,
        ?array $postParams = null,
        array $headers = [],
        bool $withBrowserSignals = true,
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(
                protocol: 'https',
                host: 'localhost',
                port: self::PORT,
                path: $path,
            ),
            method: $method,
            headers: $headers,
            postParams: $postParams,
            contentType: $postParams !== null ? 'application/json' : null,
            bodyPresent: $postParams !== null,
            clientAddress: self::CLIENT_ADDRESS,
        ), $withBrowserSignals);
    }

    /** @return array<string, mixed> */
    protected function assertionPayload(
        string $challenge,
        string $rawCredentialId,
        string $algorithm = 'ES256',
        int $signCount = 1,
        bool $flat = false,
        ?string $signature = null,
    ): array {
        $authData = WebAuthnTestUtils::assertionAuthenticatorData($signCount, 0x01);
        $clientDataJson = WebAuthnTestUtils::clientDataJson('webauthn.get', $challenge);
        $response = WebAuthnTestUtils::assertionResponse(
            $challenge,
            $algorithm,
            $authData,
            $clientDataJson,
            $rawCredentialId,
            $signature,
        );
        if ($flat) {
            return [
                'id' => $response->credentialId,
                'rawId' => $response->credentialId,
                'type' => 'public-key',
                'clientDataJSON' => $response->clientDataJson,
                'authenticatorData' => $response->authenticatorData,
                'signature' => $response->signature,
            ];
        }
        return [
            'id' => $response->credentialId,
            'rawId' => $response->credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $response->clientDataJson,
                'authenticatorData' => $response->authenticatorData,
                'signature' => $response->signature,
            ],
        ];
    }

    /**
     * @param list<string>|null $transports
     * @return array<string, mixed>
     */
    protected function registrationPayload(
        string $challenge,
        string $rawCredentialId,
        string $algorithm = 'ES256',
        ?array $transports = ['usb'],
        int $signCount = 0,
    ): array {
        return $this->credentialPayload(WebAuthnTestUtils::registrationResponse(
            $challenge,
            $algorithm,
            $rawCredentialId,
            $transports,
            $signCount,
        ));
    }

    /** @return array<string, mixed> */
    protected function credentialPayload(RegistrationResponse $response): array
    {
        $payload = [
            'id' => $response->credentialId,
            'rawId' => $response->credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $response->clientDataJson,
                'attestationObject' => $response->attestationObject,
            ],
        ];
        if ($response->transports !== null) {
            $payload['response']['transports'] = $response->transports;
        }
        return $payload;
    }

    /** @return array<string, mixed> */
    protected function jsonBody(Response $response): array
    {
        $content = $response->getContent();
        self::assertIsString($content);
        $body = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        return $body;
    }

    protected function assertEmptyError(
        HttpStatus $status,
        Response $response,
        string $message = '',
    ): void {
        self::assertSame($status, $response->getStatus(), $message);
        self::assertNull($response->getContent(), $message);
    }

    /**
     * @return list<array{id: int, actionType: int, context: string, time: string}>
     */
    protected function auditEntries(
        ?int $userId,
        AuditActionType $actionType,
        int $limit = 100,
    ): array {
        return $this->webAuthnTestAuditLogQueryService->getRecentEntriesForUser($userId, $limit)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === $actionType->value,
            )
            |> array_values(...);
    }
}
